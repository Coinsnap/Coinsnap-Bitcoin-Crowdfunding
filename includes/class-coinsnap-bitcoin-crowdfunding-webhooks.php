<?php
if (!defined('ABSPATH')){ exit; }

use CoinsnapCore\Admin\SettingsPage;
use CoinsnapCore\Database\PaymentTable;
use CoinsnapCore\Rest\WebhookHelper;
use CoinsnapCore\Util\ProviderFactory;

/**
 * The plugin's REST routes: start a donation, its payment status, and the webhooks.
 *
 * Talking to Coinsnap and BTCPay Server, checking webhook signatures, deciding "paid" from the API and the amount
 * record come from coinsnap-core. The plugin keeps its own checks on top: the invoice must belong to the row's
 * campaign (metadata.crowdfunding_id) and pay exactly the sats the row asked for, and the donation table
 * {prefix}crowdfunding_payments stays the ledger (totals, donor posts, shoutouts).
 */
class Coinsnap_Bitcoin_Crowdfunding_Webhooks {

    public function __construct()
    {
        add_action('rest_api_init', [$this, 'register_webhook_endpoint']);
        add_action('rest_api_init', [$this, 'register_invoice_endpoint']);
        add_action('rest_api_init', [$this, 'register_check_payment_endpoint']);
    }

    private function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'crowdfunding_payments';
    }

    /* ---------------------------------------------------------------------
     * Public: payment status. Open on purpose, returns paid yes/no only.
     * ------------------------------------------------------------------- */

    public function register_check_payment_endpoint()
    {
        register_rest_route('crowdfunding/v1', '/check-payment-status/(?P<payment_id>[A-Za-z0-9_-]{1,64})', [
            'methods' => 'GET',
            'callback' => [$this, 'get_check_payment_status'],
            'permission_callback' => '__return_true', // public: returns only the status of one invoice
        ]);
    }

    function get_check_payment_status($request)
    {
        global $wpdb;
        $payment_id = (string) $request['payment_id'];
        $start_time = time();
        $timeout = 5;

        $status = $wpdb->get_var($wpdb->prepare("SELECT status FROM %i WHERE payment_id = %s", $this->table(), $payment_id));
        if ($status === 'completed') {
            return ['status' => 'completed'];
        }
        // Without a webhook the row never changes, so ask the API about invoices this plugin created.
        if ($status === 'pending' && $this->confirm_from_api($payment_id)) {
            return ['status' => 'completed'];
        }

        while (time() - $start_time < $timeout) {
            $status = $wpdb->get_var($wpdb->prepare(
                "SELECT status FROM %i WHERE payment_id = %s",
                $this->table(), $payment_id
            ));
            if ($status === 'completed') {
                return ['status' => 'completed'];
            }
            sleep(1);
        }
        return ['status' => 'pending'];
    }

    /**
     * Webhook fallback for the status check: ask the provider about a pending invoice that has a
     * row (so this plugin created it) and apply it as the webhook would. At most one API call per
     * invoice every 10 seconds, however often the page polls.
     */
    private function confirm_from_api(string $invoiceId): bool
    {
        $throttle = 'coinsnap_bitcoin_crowdfunding_poll_' . md5($invoiceId);
        if (get_transient($throttle) !== false) {
            return false;
        }
        set_transient($throttle, 1, 10);
        return $this->apply_invoice($invoiceId, false) === 'paid';
    }
    /* ---------------------------------------------------------------------
     * Public: start a donation. The browser sends the crowdfunding ID, the
     * amount in sats and the donor's form fields; the server creates the invoice.
     * ------------------------------------------------------------------- */

    public function register_invoice_endpoint()
    {
        register_rest_route('coinsnap-bitcoin-crowdfunding/v1', '/invoice', [
            'methods' => 'POST',
            'callback' => [$this, 'create_invoice'],
            'permission_callback' => '__return_true', // public: visitors donate without an account
        ]);
    }

    private function field(array $data, string $key, int $max = 255): string
    {
        $value = $data[$key] ?? '';
        if (!is_scalar($value)) {
            return '';
        }
        return mb_substr(sanitize_text_field((string) $value), 0, $max);
    }

    public function create_invoice(WP_REST_Request $request)
    {
        $data = $request->get_json_params();
        if (!is_array($data)) {
            return new WP_Error('bad_request', 'Bad request', ['status' => 400]);
        }

        $crowdfunding_id = (int) ($data['crowdfunding_id'] ?? 0);
        if ($crowdfunding_id <= 0 || get_post_type($crowdfunding_id) !== 'coinsnap-cfs' || get_post_status($crowdfunding_id) !== 'publish'
            || !get_post_meta($crowdfunding_id, '_coinsnap_bitcoin_crowdfunding_active', true)) {
            return new WP_Error('not_found', 'Not found', ['status' => 404]);
        }

        $amount = $data['amount'] ?? null;
        $sats = (is_int($amount) || (is_string($amount) && ctype_digit($amount))) ? (int) $amount : 0;
        if (is_float($amount) && floor($amount) === $amount) {
            $sats = (int) $amount;
        }
        if ($sats < 1 || $sats > 2100000000000000) {
            return new WP_Error('invalid_amount', __('Invalid amount', 'coinsnap-bitcoin-crowdfunding'), ['status' => 400]);
        }

        // No payment with a core copy that is too old, or without credentials: nothing is sent anywhere.
        if (!coinsnap_bitcoin_crowdfunding_core_ok() || !SettingsPage::is_configured(coinsnap_bitcoin_crowdfunding_core())) {
            return new WP_Error('unavailable', 'Unavailable', ['status' => 503]);
        }
        $core = coinsnap_bitcoin_crowdfunding_core();
        $provider = coinsnap_bitcoin_crowdfunding_settings()['payment_provider'];

        $min = $this->minimum_sats($provider);
        if ($min === null) {
            return new WP_Error('unavailable', 'Unavailable', ['status' => 503]);
        }
        if ($sats < $min) {
            return new WP_Error('invalid_amount', sprintf(
                /* translators: 1: minimum amount in sats */
                __('Invoice amount cannot be less than %1$s SATS', 'coinsnap-bitcoin-crowdfunding'), $min), ['status' => 400]);
        }

        // Donor fields are accepted only when this crowdfunding collects them.
        $collect = (bool) get_post_meta($crowdfunding_id, '_coinsnap_bitcoin_crowdfunding_collect_donor_info', true);
        $shoutout = (bool) get_post_meta($crowdfunding_id, '_coinsnap_bitcoin_crowdfunding_shoutout', true);
        $donor = [];
        if ($collect) {
            $visibility = [
                'first_name' => 'first_name', 'last_name' => 'last_name', 'email' => 'email',
                'street' => 'address', 'house_number' => 'address', 'postal' => 'address', 'town' => 'address', 'country' => 'address',
                'custom' => 'custom_field',
            ];
            foreach ($visibility as $key => $metaKey) {
                $mode = (string) get_post_meta($crowdfunding_id, '_coinsnap_bitcoin_crowdfunding_' . $metaKey . '_visibility', true);
                if ($mode === '' || $mode === 'hidden') {
                    continue;
                }
                $value = $key === 'email' ? sanitize_email((string) ($data['email'] ?? '')) : $this->field($data, $key);
                if ($mode === 'mandatory' && $value === '') {
                    return new WP_Error('missing_field', __('Please fill in the required fields', 'coinsnap-bitcoin-crowdfunding'), ['status' => 400]);
                }
                $donor[$key] = $value;
            }
        }
        $public_name = $shoutout ? $this->field($data, 'public_name') : '';
        $public_message = $shoutout ? $this->field($data, 'public_message', 511) : '';

        $title = get_the_title($crowdfunding_id);
        $metadata = [
            'type'            => 'Bitcoin Crowdfunding',
            'crowdfunding_id' => (string) $crowdfunding_id,
            'crowdfundName'   => $title,
            'orderNumber'     => 'Donated for Crowdfunding',
        ];
        // Standard invoice fields (BTCPay/Coinsnap names) next to the keys above, which stay as they are.
        $metadata += $this->standard_metadata($crowdfunding_id, $sats, $donor, $public_name, $public_message);
        // Core adds metadata.form_id (the campaign ID again, as a number); 1.2.1 never sent it. An empty value is
        // dropped by core, so the metadata stays what 1.2.1 sent (crowdfunding_id and campaignId carry the campaign).
        $metadata['form_id'] = null;

        // Core sends orderId (Coinsnap: top level and metadata.orderId; BTCPay: metadata.orderId), the buyer's email
        // as top-level buyerEmail on Coinsnap when there is one, drops empty metadata values, records the amount
        // for the payment check, and returns the payment details (BTCPay: one more request for them).
        $orderId = 'CRFN_' . bin2hex(random_bytes(8));
        $invoice = ProviderFactory::create($core, $provider)->create_invoice($crowdfunding_id, $sats, 'SATS', [
            'order_id'               => $orderId,
            'redirect_automatically' => true,
            'with_details'           => true,
            'metadata'               => $metadata,
        ]);

        if (($invoice['error'] ?? '') === 'invoice_refused') {
            $refusal = (string) ($invoice['message'] ?? '');
            coinsnap_bitcoin_crowdfunding_log('error', 'invoice create failed', '', sprintf('status=%d message=%s', (int) ($invoice['status'] ?? 0), $refusal !== '' ? $refusal : '-'));
            if ($refusal !== '') {
                // The provider's own reason, e.g. the amount is too small for an on-chain payment.
                return new WP_Error('invoice_refused', esc_html(sprintf(
                    /* translators: %s: reason given by the payment provider */
                    __('The payment provider did not accept this donation: %s', 'coinsnap-bitcoin-crowdfunding'), $refusal)), ['status' => 400]);
            }
        }
        $invoiceId = (string) ($invoice['invoice_id'] ?? '');
        if ($invoiceId === '' || !preg_match('/^[A-Za-z0-9_-]{1,64}$/', $invoiceId)) {
            if (($invoice['error'] ?? '') !== 'invoice_refused') {
                coinsnap_bitcoin_crowdfunding_log('error', 'invoice create failed', '', 'status=0 message=-');
            }
            return new WP_Error('unavailable', esc_html__('The payment could not be started. Please try again later.', 'coinsnap-bitcoin-crowdfunding'), ['status' => 503]);
        }

        global $wpdb;
        $ledger = $wpdb->insert($this->table(), [
            'payment_id'      => $invoiceId,
            'crowdfunding_id' => (string) $crowdfunding_id,
            'amount'          => $sats,
            'currency'        => 'SATS',
            'name'            => $public_name,
            'message'         => $public_message,
            'donor_data'      => wp_json_encode(['public_donor' => ($collect || $shoutout) ? 1 : 0, 'donor' => $donor]),
            'status'          => 'pending',
        ], ['%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s']);
        // Core's row: only an invoice with a row there counts as created by this plugin, and core's donations
        // screen lists it.
        $name = trim(($donor['first_name'] ?? '') . ' ' . ($donor['last_name'] ?? ''));
        $coreRow = $wpdb->insert(PaymentTable::table_name($core), [
            'source_id'          => $crowdfunding_id,
            'transaction_id'     => $invoiceId,
            'invoice_number'     => $orderId,
            'customer_name'      => mb_substr($name !== '' ? $name : $public_name, 0, 190),
            'customer_email'     => mb_substr((string) ($donor['email'] ?? ''), 0, 190),
            'amount'             => $sats,
            'currency'           => 'SATS',
            'description'        => trim((string) get_post_field('post_title', $crowdfunding_id, 'raw')),
            'payment_provider'   => $provider,
            'payment_invoice_id' => $invoiceId,
            'payment_status'     => 'unpaid',
            'payment_url'        => Coinsnap_Bitcoin_Crowdfunding_Upgrade::merchant_invoice_url($provider, $invoiceId),
        ], ['%d', '%s', '%s', '%s', '%s', '%f', '%s', '%s', '%s', '%s', '%s', '%s']);
        if ($ledger === false || $coreRow === false) {
            // Without both rows the payment could never be counted: tell the visitor now, not after paying.
            coinsnap_bitcoin_crowdfunding_log('error', 'donation not stored', $invoiceId);
            return new WP_Error('unavailable', esc_html__('The payment could not be started. Please try again later.', 'coinsnap-bitcoin-crowdfunding'), ['status' => 503]);
        }

        return $this->browser_answer($invoiceId, $sats, $provider, (array) ($invoice['details'] ?? []), (string) ($invoice['payment_url'] ?? ''));
    }

    /**
     * What the popup gets: the keys 1.2.1 returned, each a string ('' when the provider sent nothing usable).
     * The values come from core, which keeps only those of the expected form (no quotes, spaces or angle brackets;
     * links only http(s), lightning: or bitcoin:; QR codes only data:image/ or https://). They go to the browser as
     * JSON, and the popup puts them into the page only as text, href or src after checking the scheme again.
     */
    private function browser_answer(string $invoiceId, int $sats, string $provider, array $details, string $paymentUrl): array
    {
        $qr = is_array($details['qrCodes'] ?? null) ? $details['qrCodes'] : [];
        return [
            'id'               => $invoiceId,
            'amount'           => $sats,
            'checkoutLink'     => (string) ($details['checkoutLink'] ?? $paymentUrl),
            'lightningInvoice' => (string) ($details['lightningInvoice'] ?? ''),
            'onchainAddress'   => (string) ($details['onchainAddress'] ?? ''),
            // BIP21 URI with the amount, for stores without Lightning (a bare address has no amount).
            'bip21'            => (string) ($details['bip21'] ?? ''),
            'qrCodes'          => [
                'lightningQR' => (string) ($qr['lightningQR'] ?? ''),
                'bip21QR'     => (string) ($qr['bip21QR'] ?? ($qr['bitcoinQR'] ?? '')),
            ],
            // A wallet link only from BTCPay's payment methods, as in 1.2.1.
            'paymentLink'      => $provider === 'btcpay' ? (string) ($details['paymentLink'] ?? '') : '',
        ];
    }

    /**
     * What the pledge is for and the donor's fields, under the BTCPay/Coinsnap names. Plain values;
     * empty ones are left out when the invoice is created.
     */
    private function standard_metadata(int $crowdfunding_id, int $sats, array $donor, string $public_name, string $public_message): array
    {
        $title = trim((string) get_post_field('post_title', $crowdfunding_id, 'raw'));
        $itemDesc = $title !== '' ? sprintf('Crowdfunding: %s', $title) : 'Crowdfunding';
        $itemCode = 'crowdfunding-' . $crowdfunding_id;
        $name = trim(($donor['first_name'] ?? '') . ' ' . ($donor['last_name'] ?? ''));
        $formFields = [];
        if (($donor['custom'] ?? '') !== '') {
            $label = (string) get_post_meta($crowdfunding_id, '_coinsnap_bitcoin_crowdfunding_custom_field_name', true);
            $formFields[$label !== '' ? $label : 'custom'] = $donor['custom'];
        }

        return [
            'campaignId'    => (string) $crowdfunding_id,
            'itemDesc'      => $itemDesc,
            'itemCode'      => $itemCode,
            'lineItems'     => [[
                'name'     => $itemDesc,
                'sku'      => $itemCode,
                'quantity' => 1,
                'price'    => $sats,
                'total'    => $sats,
                'currency' => 'SATS',
            ]],
            'customerName'  => $name,
            'buyerName'     => $name,
            'buyerEmail'    => (string) ($donor['email'] ?? ''),
            'buyerAddress1' => trim(($donor['street'] ?? '') . ' ' . ($donor['house_number'] ?? '')),
            'buyerZip'      => (string) ($donor['postal'] ?? ''),
            'buyerCity'     => (string) ($donor['town'] ?? ''),
            'buyerCountry'  => (string) ($donor['country'] ?? ''),
            'buyerMessage'  => $public_message,
            'shoutoutName'  => $public_name,
            'formFields'    => $formFields,
            'platform'      => 'wordpress',
            'plugin'        => 'coinsnap-bitcoin-crowdfunding',
            'pluginVersion' => COINSNAP_BITCOIN_CROWDFUNDING_VERSION,
            'language'      => (string) get_locale(),
        ];
    }

    /**
     * Minimum donation in sats for the provider, or null if it can't be checked. BTCPay: the store's payment
     * methods decide (Lightning: 10 sats; on-chain only: 0.50 EUR, which needs the exchange rate). Coinsnap decides
     * itself and refuses a too small invoice with its own message.
     */
    private function minimum_sats(string $provider): ?int
    {
        if ($provider !== 'btcpay') {
            return 1;
        }
        $s = coinsnap_bitcoin_crowdfunding_settings();
        $client = new Coinsnap_Bitcoin_Crowdfunding_Client();
        $methods = $client->getStorePaymentMethods(rtrim((string) ($s['btcpay_host'] ?? ''), '/'), (string) ($s['btcpay_api_key'] ?? ''), (string) ($s['btcpay_store_id'] ?? ''));
        if (($methods['code'] ?? 0) !== 200) {
            return null;
        }
        $kind = !empty($methods['result']['lightning']) ? 'lightning' : (!empty($methods['result']['onchain']) ? 'bitcoin' : '');
        if ($kind === '') {
            return null;
        }
        $check = $client->checkPaymentData(0, 'SATS', $kind, 'calculation');
        if (empty($check['result'])) {
            return null;
        }
        return max(1, (int) ceil((float) $check['min_value']));
    }

    /* ---------------------------------------------------------------------
     * Webhooks
     * ------------------------------------------------------------------- */

    /**
     * POST coinsnap-bitcoin-crowdfunding/v1/webhook/coinsnap and /webhook/btcpay (where core's Registrar points the
     * webhook), and the URL of 1.2.1, /webhook, for webhooks already on their way and until the old webhook is
     * moved (its provider is the one whose signature header the request carries). Each route checks the signature
     * with core before anything runs; with a core copy that is too old every webhook gets 503, so the provider
     * sends it again later.
     */
    public function register_webhook_endpoint()
    {
        foreach (['/webhook' => '', '/webhook/coinsnap' => 'coinsnap', '/webhook/btcpay' => 'btcpay'] as $path => $provider) {
            register_rest_route('coinsnap-bitcoin-crowdfunding/v1', $path, [
                'methods'  => ['POST'],
                'callback' => function (WP_REST_Request $request) use ($provider) {
                    return $this->handle_webhook($request, '' !== $provider ? $provider : self::provider_of($request));
                },
                'permission_callback' => function (WP_REST_Request $request) use ($provider) {
                    if (!coinsnap_bitcoin_crowdfunding_core_ok()) {
                        return new WP_Error('unavailable', 'Unavailable', ['status' => 503]);
                    }
                    return WebhookHelper::check_request(coinsnap_bitcoin_crowdfunding_core(), '' !== $provider ? $provider : self::provider_of($request), $request);
                },
            ]);
        }
    }

    /** The old URL serves both providers: BTCPay signs with BTCPay-Sig, Coinsnap with X-Coinsnap-Signature. */
    private static function provider_of(WP_REST_Request $request): string
    {
        return ('' !== (string) $request->get_header('BTCPay-Sig')) ? 'btcpay' : 'coinsnap';
    }

    public function handle_webhook(WP_REST_Request $request, string $provider = 'coinsnap')
    {
        $data = json_decode($request->get_body(), true);
        $invoiceId = (is_array($data) && is_string($data['invoiceId'] ?? null)) ? $data['invoiceId'] : '';
        if ($invoiceId === '' || !preg_match('/^[A-Za-z0-9_-]{1,64}$/', $invoiceId)) {
            return new WP_REST_Response(null, 200);
        }
        $claimsPaid = in_array($data['type'] ?? '', ['Settled', 'InvoiceSettled'], true);

        $result = $this->apply_invoice($invoiceId, $claimsPaid, true, $provider);
        return new WP_REST_Response(null, $result === 'retry' ? 503 : 200);
    }

    /** Whether the settings have address, store and key for this provider. */
    private static function configured(string $provider): bool
    {
        $s = SettingsPage::get_settings_for(coinsnap_bitcoin_crowdfunding_core());
        if ($provider === 'btcpay') {
            return '' !== (string) $s['btcpay_host'] && '' !== (string) $s['btcpay_store_id'] && '' !== (string) $s['btcpay_api_key'];
        }
        return '' !== (string) $s['coinsnap_store_id'] && '' !== (string) $s['coinsnap_api_key'];
    }

    /**
     * Ask core about the invoice and, if it pays the stored row, count the donation once and create the donor
     * post. Used by the webhook and by the status check.
     *
     * Paid = core says paid (Settled, not marked by hand on BTCPay, created by this plugin, the amount and currency
     * of its amount record) AND the invoice's metadata.crowdfunding_id is the row's campaign AND the invoice pays
     * exactly the row's sats (the check of 1.2.1, kept) AND core's row moves from unpaid to paid in this call (or
     * is already paid while the donation row is still pending) AND the donation row moves from pending to completed
     * in this call. Only then is the donor post created.
     *
     * @param bool   $claimsPaid  The webhook said Settled (only for the forged-status log).
     * @param bool   $fromWebhook Webhook call: also accepts invoices from before the upgrade that have
     *                            no row, and logs. The status check only acts on existing rows, quietly.
     * @param string $provider    'coinsnap' or 'btcpay'; '' for the provider the donation was started with.
     * @return string 'paid', 'retry' (API unavailable) or 'ignored'
     */
    private function apply_invoice(string $invoiceId, bool $claimsPaid, bool $fromWebhook = false, string $provider = ''): string
    {
        $log = static function (string $level, string $reason) use ($fromWebhook, $invoiceId): void {
            if ($fromWebhook) {
                coinsnap_bitcoin_crowdfunding_log($level, $reason, $invoiceId);
            }
        };
        if (!coinsnap_bitcoin_crowdfunding_core_ok()) {
            return 'retry';
        }
        global $wpdb;
        $core = coinsnap_bitcoin_crowdfunding_core();
        $coreTable = PaymentTable::table_name($core);
        if ($provider === '') {
            $provider = (string) $wpdb->get_var($wpdb->prepare('SELECT payment_provider FROM %i WHERE payment_invoice_id = %s', $coreTable, $invoiceId));
            $provider = in_array($provider, ['coinsnap', 'btcpay'], true) ? $provider : coinsnap_bitcoin_crowdfunding_settings()['payment_provider'];
        }
        if (!self::configured($provider)) {
            return 'retry';
        }

        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE payment_id = %s", $this->table(), $invoiceId), ARRAY_A);
        // A donation the upgrade has not copied to core's table yet: copy it now (with its amount record).
        if ($row && !Coinsnap_Bitcoin_Crowdfunding_Upgrade::ensure_core_row($row, $provider)) {
            return 'retry';
        }

        $client = ProviderFactory::create($core, $provider);
        $status = $client->check_invoice_status($invoiceId);
        if (!empty($status['retry'])) {
            $log('info', 'retry: API unavailable');
            return 'retry';
        }
        $invoice = is_array($status['metadata'] ?? null) ? $status['metadata'] : [];
        if (($status['status'] ?? '') === 'error' || ($invoice['id'] ?? '') !== $invoiceId) {
            $log('info', 'unknown invoice');
            return 'ignored';
        }

        if (!$row && $fromWebhook) {
            $row = $this->legacy_row($invoice, $provider);
            if ($row) {
                $status = $client->check_invoice_status($invoiceId); // now with this plugin's rows and amount record
                if (!empty($status['retry'])) {
                    $log('info', 'retry: API unavailable');
                    return 'retry';
                }
            }
        }
        $metaId = (string) ($invoice['metadata']['crowdfunding_id'] ?? '');
        if (!$row || $metaId !== (string) $row['crowdfunding_id']) {
            $log('info', 'not ours');
            return 'ignored';
        }

        // Already counted (a replay, a retry, or a donation completed before the update whose amount record is gone):
        // nothing to do, and not a forged status.
        if ((string) $row['status'] === 'completed') {
            $log('info', 'already processed');
            return 'paid';
        }

        if (empty($status['paid']) || !self::invoice_pays($invoice, (int) $row['amount'], (string) $row['currency'], $provider === 'btcpay')) {
            $forged = $claimsPaid && ($invoice['additionalStatus'] ?? '') !== 'Marked';
            $log($forged ? 'security' : 'info',
                $forged ? 'forged status' : 'status ' . preg_replace('/[^A-Za-z]/', '', (string) ($invoice['status'] ?? '?')));
            return 'ignored';
        }

        // Act once. Core's row: unpaid (or failed) -> paid, in one statement. A paid core row with a pending
        // donation row (a request that stopped between the two updates) is finished below. Any other core status
        // (refunded) is not counted and not reported as paid: 1.2.1 had no such state, and its status route
        // answered "completed" only for a completed donation.
        if (!PaymentTable::mark_paid_once($core, $invoiceId)) {
            $coreStatus = (string) $wpdb->get_var($wpdb->prepare('SELECT payment_status FROM %i WHERE payment_invoice_id = %s', $coreTable, $invoiceId));
            if ('paid' !== $coreStatus) {
                $log('info', 'not counted: payment ' . preg_replace('/[^a-z]/', '', $coreStatus));
                return 'ignored';
            }
        }
        // The donation row only moves pending -> completed, in one statement: a webhook and a status check racing
        // on the same invoice can't both get through.
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE %i SET status = 'completed' WHERE payment_id = %s AND status = 'pending'",
            $this->table(), $invoiceId
        ));
        if ($updated !== 1) {
            $log('info', 'already processed');
            return 'paid';
        }

        $this->create_donor_post($row, $invoiceId);
        return 'paid';
    }

    /**
     * Paid only if Settled, not marked by hand, the same currency, and the amount the plugin recorded when it
     * created the invoice. Invoices are in SATS. (The check of 1.2.1, kept next to core's: core compares Coinsnap's
     * invoiceAmount, this one the sats in `amount`; both must agree.)
     */
    public static function invoice_pays(array $invoice, int $expectedSats, string $currency, bool $isBtcpay): bool
    {
        if ($expectedSats <= 0 || ($invoice['status'] ?? '') !== 'Settled') {
            return false;
        }
        if ($isBtcpay && ($invoice['additionalStatus'] ?? '') === 'Marked') {
            return false;
        }
        if (strtoupper((string) ($invoice['currency'] ?? '')) !== strtoupper($currency) || strtoupper($currency) !== 'SATS') {
            return false;
        }
        $paid = (string) ($invoice['amount'] ?? '');
        if (!preg_match('/^\d+(?:\.0+)?$/', $paid)) {
            return false;
        }
        return (int) $paid === $expectedSats;
    }

    /**
     * Invoices created by the browser before version 1.2.0 have no row. They are accepted only during a short
     * window after the upgrade (6.7), with values read from the API's answer; the row, core's row and core's
     * amount record are made from that answer.
     */
    private function legacy_row(array $invoice, string $provider): ?array
    {
        $upgradedAt = (int) get_option(Coinsnap_Bitcoin_Crowdfunding_Upgrade::UPGRADED_AT, 0);
        if ($upgradedAt <= 0 || time() > $upgradedAt + Coinsnap_Bitcoin_Crowdfunding_Upgrade::LEGACY_WINDOW) {
            return null;
        }
        $meta = is_array($invoice['metadata'] ?? null) ? $invoice['metadata'] : [];
        $created = (int) ($invoice['createdAt'] ?? $invoice['createdTime'] ?? 0);
        $cfId = (int) ($meta['crowdfunding_id'] ?? 0);
        if (($meta['type'] ?? '') !== 'Bitcoin Crowdfunding' || $cfId <= 0 || get_post_type($cfId) !== 'coinsnap-cfs'
            || $created <= 0 || $created > $upgradedAt) {
            return null;
        }
        $paid = (string) ($invoice['amount'] ?? '');
        if (strtoupper((string) ($invoice['currency'] ?? '')) !== 'SATS' || !preg_match('/^\d+(?:\.0+)?$/', $paid) || (int) $paid <= 0) {
            return null;
        }

        $donor = [];
        if (!empty($meta['publicDonor']) && (string) $meta['publicDonor'] === '1') {
            $donor = [
                'legacy_name'    => (string) ($meta['donorName'] ?? ''),
                'email'          => (string) ($meta['donorEmail'] ?? ''),
                'legacy_address' => (string) ($meta['donorAddress'] ?? ''),
                'legacy_custom'  => (string) ($meta['donorCustom'] ?? ''),
            ];
        }

        global $wpdb;
        $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO %i (payment_id, crowdfunding_id, amount, currency, name, message, donor_data, status) VALUES (%s, %s, %d, 'SATS', %s, %s, %s, 'pending')",
            $this->table(), (string) $invoice['id'], (string) $cfId, (int) $paid,
            mb_substr(sanitize_text_field((string) ($meta['name'] ?? '')), 0, 255),
            mb_substr(sanitize_text_field((string) ($meta['message'] ?? '')), 0, 511),
            wp_json_encode(['public_donor' => $donor ? 1 : 0, 'donor' => $donor])
        ));
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE payment_id = %s", $this->table(), (string) $invoice['id']), ARRAY_A);
        if (!$row || !Coinsnap_Bitcoin_Crowdfunding_Upgrade::ensure_core_row($row, $provider)) {
            return null;
        }
        return $row;
    }

    /** Donor details come from the row the server stored, never from the webhook body. */
    private function create_donor_post(array $row, string $invoiceId): void
    {
        $stored = json_decode((string) ($row['donor_data'] ?? ''), true);
        if (!is_array($stored) || empty($stored['public_donor'])) {
            return;
        }
        $d = is_array($stored['donor'] ?? null) ? $stored['donor'] : [];

        $name = trim(($d['first_name'] ?? '') . ' ' . ($d['last_name'] ?? ''));
        if ($name === '') {
            $name = (string) ($d['legacy_name'] ?? '');
        }
        $shoutoutName = (string) ($row['name'] ?? '');
        $message = (string) ($row['message'] ?? '');
        if (trim($name) === '') {
            $name = ($shoutoutName !== '' || $message !== '')
                ? ($shoutoutName === '' ? 'Shoutout from Anonymous' : 'Shoutout from ' . $shoutoutName)
                : 'Anonymous';
        }

        $address = (string) ($d['legacy_address'] ?? '');
        if ($address === '' && (($d['street'] ?? '') . ($d['town'] ?? '') . ($d['country'] ?? '')) !== '') {
            $address = sprintf('%s %s, %s %s, %s', $d['street'] ?? '', $d['house_number'] ?? '', $d['postal'] ?? '', $d['town'] ?? '', $d['country'] ?? '');
        }
        $custom = (string) ($d['legacy_custom'] ?? '');
        if ($custom === '' && ($d['custom'] ?? '') !== '') {
            $customName = (string) get_post_meta((int) $row['crowdfunding_id'], '_coinsnap_bitcoin_crowdfunding_custom_field_name', true);
            $custom = $customName !== '' ? $customName . ': ' . $d['custom'] : $d['custom'];
        }

        $post_id = wp_insert_post([
            'post_title'   => sanitize_text_field($name),
            'post_status'  => 'publish',
            'post_type'    => 'coinsnap-cf-donors',
            'post_content' => sanitize_textarea_field($message),
        ]);
        if (!$post_id || is_wp_error($post_id)) {
            return;
        }
        update_post_meta($post_id, '_coinsnap_bitcoin_crowdfunding_donor_name', sanitize_text_field($name));
        update_post_meta($post_id, '_coinsnap_bitcoin_crowdfunding_amount', (string) (int) $row['amount']);
        update_post_meta($post_id, '_coinsnap_bitcoin_crowdfunding_message', sanitize_text_field($message));
        update_post_meta($post_id, '_coinsnap_bitcoin_crowdfunding_form_type', 'Bitcoin Crowdfunding');
        update_post_meta($post_id, '_coinsnap_bitcoin_crowdfunding_dont_show', '0');
        update_post_meta($post_id, '_coinsnap_bitcoin_crowdfunding_email', sanitize_email((string) ($d['email'] ?? '')));
        update_post_meta($post_id, '_coinsnap_bitcoin_crowdfunding_address', sanitize_text_field($address));
        update_post_meta($post_id, '_coinsnap_bitcoin_crowdfunding_payment_id', sanitize_text_field($invoiceId));
        update_post_meta($post_id, '_coinsnap_bitcoin_crowdfunding_custom_field', sanitize_text_field($custom));
    }
}
new Coinsnap_Bitcoin_Crowdfunding_Webhooks();
