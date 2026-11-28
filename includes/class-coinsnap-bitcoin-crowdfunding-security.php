<?php
if (!defined('ABSPATH')){ exit; }

/**
 * Server-side payment security for Coinsnap Bitcoin Crowdfunding.
 *
 * Follows the Coinsnap Plugin Security Guide: secrets stay on the server, a
 * payment counts only after the Coinsnap or BTCPay API confirms it, and each
 * invoice is acted on once.
 */
class Coinsnap_Bitcoin_Crowdfunding_Security {

    const OPTIONS        = 'coinsnap_bitcoin_crowdfunding_options';
    const SECRETS_OPTION = 'coinsnap_bitcoin_crowdfunding_webhook_secrets';
    const STATE_KEY      = 'coinsnap_bitcoin_crowdfunding_btcpay_state';
    const UPGRADED_AT    = 'coinsnap_bitcoin_crowdfunding_security_upgraded_at';
    const WEBHOOK_ERROR  = 'coinsnap_bitcoin_crowdfunding_webhook_error';
    const LEGACY_WINDOW  = DAY_IN_SECONDS;

    const BTCPAY_PERMISSIONS = [
        'btcpay.store.cancreateinvoice',
        'btcpay.store.canviewinvoices',
        'btcpay.store.canviewstoresettings',
        'btcpay.store.webhooks.canmodifywebhooks',
    ];

    /* ---------------------------------------------------------------------
     * Configuration
     * ------------------------------------------------------------------- */

    public static function config(): array {
        $o = (array) get_option(self::OPTIONS, []);
        $provider = (($o['provider'] ?? '') === 'btcpay') ? 'btcpay' : 'coinsnap';
        if ($provider === 'btcpay') {
            return [
                'provider' => 'btcpay',
                'url'      => rtrim((string) ($o['btcpay_url'] ?? ''), '/'),
                'store_id' => (string) ($o['btcpay_store_id'] ?? ''),
                'api_key'  => (string) ($o['btcpay_api_key'] ?? ''),
            ];
        }
        return [
            'provider' => 'coinsnap',
            'url'      => rtrim(COINSNAP_SERVER_URL, '/'),
            'store_id' => (string) ($o['coinsnap_store_id'] ?? ''),
            'api_key'  => (string) ($o['coinsnap_api_key'] ?? ''),
        ];
    }

    public static function is_configured(array $cfg): bool {
        return $cfg['url'] !== '' && $cfg['store_id'] !== '' && $cfg['api_key'] !== '';
    }

    /** The webhook URL comes from the saved site address, never from the request (6.3). */
    public static function webhook_url(): string {
        $o = (array) get_option(self::OPTIONS, []);
        $ngrok = (string) ($o['ngrok_url'] ?? '');
        $path = 'wp-json/coinsnap-bitcoin-crowdfunding/v1/webhook';
        if ($ngrok !== '' && strpos(get_site_url(), 'localhost') !== false) {
            return rtrim($ngrok, '/') . '/' . $path;
        }
        return rtrim(home_url('/'), '/') . '/' . $path;
    }

    /* ---------------------------------------------------------------------
     * Webhook secrets: one per provider and store, under this plugin's own name (1, 6.4)
     * ------------------------------------------------------------------- */

    private static function secret_key(string $provider, string $storeId): string {
        return $provider . ':' . $storeId;
    }

    public static function get_secret(array $cfg): string {
        $all = get_option(self::SECRETS_OPTION, []);
        $key = self::secret_key($cfg['provider'], $cfg['store_id']);
        return (is_array($all) && isset($all[$key]['secret']) && is_string($all[$key]['secret'])) ? $all[$key]['secret'] : '';
    }

    private static function save_secret(array $cfg, string $secret, string $webhookId): void {
        $all = get_option(self::SECRETS_OPTION, []);
        if (!is_array($all)) {
            $all = [];
        }
        $all[self::secret_key($cfg['provider'], $cfg['store_id'])] = ['secret' => $secret, 'webhook_id' => $webhookId];
        update_option(self::SECRETS_OPTION, $all, false);
    }

    /* ---------------------------------------------------------------------
     * API calls
     * ------------------------------------------------------------------- */

    private static function headers(array $cfg): array {
        $h = ['Accept' => 'application/json', 'Content-Type' => 'application/json'];
        if ($cfg['provider'] === 'btcpay') {
            $h['Authorization'] = 'token ' . $cfg['api_key'];
        } else {
            $h['x-api-key'] = $cfg['api_key'];
        }
        return $h;
    }

    /**
     * @return array{code:int, body:mixed} code 0 = network error
     */
    private static function api(array $cfg, string $method, string $path, ?array $body = null): array {
        $args = ['method' => $method, 'timeout' => 15, 'headers' => self::headers($cfg)];
        if ($body !== null) {
            $args['body'] = wp_json_encode($body);
        }
        $response = wp_remote_request($cfg['url'] . '/api/v1/stores/' . rawurlencode($cfg['store_id']) . $path, $args);
        if (is_wp_error($response)) {
            return ['code' => 0, 'body' => null, 'error' => $response->get_error_message()];
        }
        return [
            'code' => (int) wp_remote_retrieve_response_code($response),
            'body' => json_decode((string) wp_remote_retrieve_body($response), true),
        ];
    }

    /**
     * Why the API refused a call, in its own words: plain text, at most 200 characters.
     * Falls back to the HTTP status. Shown to the admin and logged, never to visitors.
     */
    public static function api_reason(array $r): string {
        $b = $r['body'] ?? null;
        $candidates = is_array($b)
            ? [$b['message'] ?? null, $b['error'] ?? null, $b['errors'][0]['message'] ?? null, $b[0]['message'] ?? null]
            : [];
        $candidates[] = $r['error'] ?? null;
        foreach ($candidates as $c) {
            if (is_string($c) && trim($c) !== '') {
                return mb_substr(sanitize_text_field($c), 0, 200);
            }
        }
        return ((int) ($r['code'] ?? 0)) > 0 ? 'HTTP ' . (int) $r['code'] : '';
    }

    /** The reason the last webhook registration failed, '' after a success. */
    public static function webhook_error(): string {
        $reason = get_transient(self::WEBHOOK_ERROR);
        return is_string($reason) ? $reason : '';
    }

    private static function webhook_failed(string $what, array $r): bool {
        $reason = self::api_reason($r);
        self::log('info', $what, '', sprintf('status=%d message=%s', (int) ($r['code'] ?? 0), $reason !== '' ? $reason : '-'));
        set_transient(self::WEBHOOK_ERROR, $reason, DAY_IN_SECONDS);
        return false;
    }

    /**
     * Fetch an invoice. Returns the invoice, null if it doesn't exist, or throws
     * so the webhook replies 503 and the provider retries.
     */
    public static function fetch_invoice(array $cfg, string $invoiceId): ?array {
        $r = self::api($cfg, 'GET', '/invoices/' . rawurlencode($invoiceId));
        if ($r['code'] === 0 || $r['code'] >= 500) {
            throw new RuntimeException('API unavailable');
        }
        if ($r['code'] !== 200) {
            return null; // Coinsnap 400 / BTCPay 404: unknown invoice, e.g. a dashboard test webhook
        }
        return is_array($r['body']) ? $r['body'] : null;
    }

    /**
     * Create an invoice from server-side data only.
     * Returns the fields the browser may see, or null on failure. When the provider refuses
     * the invoice (4xx, e.g. an amount below the on-chain dust limit), $refusal gets its message.
     */
    public static function create_invoice(array $cfg, int $sats, array $metadata, string $buyerEmail, ?string &$refusal = null): ?array {
        $orderId = 'CRFN_' . bin2hex(random_bytes(8));
        $fields = [
            'amount'                => $sats,
            'currency'              => 'SATS',
            'orderId'               => $orderId,
            'redirectAutomatically' => true,
            'metadata'              => array_merge(self::without_empty($metadata), ['orderId' => $orderId]),
            'checkout'              => ['redirectAutomatically' => true],
        ];
        if ($buyerEmail !== '') {
            $fields['buyerEmail'] = $buyerEmail;
        }
        if ($cfg['provider'] === 'coinsnap') {
            $fields['referralCode'] = COINSNAP_BITCOIN_CROWDFUNDING_REFERRAL_CODE;
        }

        $r = self::api($cfg, 'POST', '/invoices', $fields);
        $inv = $r['body'];
        if ($r['code'] !== 200 || !is_array($inv) || !is_string($inv['id'] ?? null)) {
            self::log('info', 'invoice create failed', '', sprintf('status=%d message=%s', $r['code'], self::api_reason($r) ?: '-'));
            if (in_array($r['code'], [400, 422], true) && is_array($inv) && is_string($inv['message'] ?? null)) {
                $refusal = mb_substr(sanitize_text_field($inv['message']), 0, 300);
            }
            return null;
        }

        $out = [
            'id'               => $inv['id'],
            'amount'           => $sats,
            'checkoutLink'     => (string) ($inv['checkoutLink'] ?? ''),
            'lightningInvoice' => (string) ($inv['lightningInvoice'] ?? ''),
            'onchainAddress'   => (string) ($inv['onchainAddress'] ?? ''),
            // BIP21 URI with the amount, for stores without Lightning (a bare address has no amount).
            'bip21'            => (string) ($inv['bip21'] ?? ''),
            'qrCodes'          => [
                'lightningQR' => (string) ($inv['qrCodes']['lightningQR'] ?? ''),
                'bip21QR'     => (string) ($inv['qrCodes']['bip21QR'] ?? ($inv['qrCodes']['bitcoinQR'] ?? '')),
            ],
            'paymentLink'      => '',
        ];

        if ($cfg['provider'] === 'btcpay') {
            $pm = self::api($cfg, 'GET', '/invoices/' . rawurlencode($inv['id']) . '/payment-methods');
            if ($pm['code'] === 200 && is_array($pm['body'])) {
                foreach ($pm['body'] as $method) {
                    $link = (string) ($method['paymentLink'] ?? '');
                    if ($link !== '' && stripos($link, 'lightning:') === 0) {
                        $out['paymentLink'] = $link;
                        $out['lightningInvoice'] = substr($link, strlen('lightning:'));
                        break;
                    }
                    if ($out['bip21'] === '' && stripos($link, 'bitcoin:') === 0) {
                        $out['bip21'] = $link;
                        if ($out['onchainAddress'] === '') {
                            $out['onchainAddress'] = (string) ($method['destination'] ?? '');
                        }
                    }
                    if ($out['paymentLink'] === '' && $link !== '') {
                        $out['paymentLink'] = $link;
                    }
                }
            }
        }
        return $out;
    }

    /** Metadata without '' / null / empty arrays (also nested); a list stays a list. */
    public static function without_empty(array $data): array {
        $isList = $data === [] || array_keys($data) === range(0, count($data) - 1);
        $out = [];
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $value = self::without_empty($value);
                if ($value === []) {
                    continue;
                }
            } elseif ($value === null || (is_string($value) && trim($value) === '') || is_object($value)) {
                continue;
            }
            $out[$key] = $value;
        }
        return $isList ? array_values($out) : $out;
    }

    /* ---------------------------------------------------------------------
     * Webhook registration, on the server only (1, 6.5)
     * ------------------------------------------------------------------- */

    /**
     * Create or update this plugin's webhook with a new secret.
     * Callers check capability and nonce first.
     */
    public static function register_webhook(): bool {
        $cfg = self::config();
        if (!self::is_configured($cfg)) {
            return false;
        }
        $url = self::webhook_url();

        $list = self::api($cfg, 'GET', '/webhooks');
        if ($cfg['provider'] === 'coinsnap' && $list['code'] === 400
            && is_array($list['body']) && ($list['body']['message'] ?? '') === 'No webhooks found.') {
            // Coinsnap's answer for a store without webhooks: an empty list.
            $list = ['code' => 200, 'body' => []];
        }
        if ($list['code'] !== 200 || !is_array($list['body'])) {
            // An API error is never "no webhook": don't create a second one.
            return self::webhook_failed('webhook list failed', $list);
        }
        $existingId = '';
        foreach ($list['body'] as $wh) {
            if (is_array($wh) && ($wh['url'] ?? '') === $url) {
                $existingId = (string) ($wh['id'] ?? '');
                break;
            }
        }

        $secret = bin2hex(random_bytes(32));
        $body = ($cfg['provider'] === 'btcpay')
            ? [
                'url' => $url,
                'enabled' => true,
                'automaticRedelivery' => true,
                'authorizedEvents' => ['everything' => false, 'specificEvents' => ['InvoiceSettled']],
                'secret' => $secret,
            ]
            : ['url' => $url, 'events' => ['Settled'], 'secret' => $secret];

        $r = ($existingId !== '')
            ? self::api($cfg, 'PUT', '/webhooks/' . rawurlencode($existingId), $body)
            : self::api($cfg, 'POST', '/webhooks', $body);

        if ($r['code'] !== 200) {
            return self::webhook_failed('webhook register failed', $r);
        }
        $id = $existingId !== '' ? $existingId : (string) ($r['body']['id'] ?? '');
        self::save_secret($cfg, $secret, $id);
        delete_transient(self::WEBHOOK_ERROR);
        return true;
    }

    /* ---------------------------------------------------------------------
     * Webhook signature (handler step 1)
     * ------------------------------------------------------------------- */

    /**
     * Use as the webhook route's permission_callback. Logs why it failed.
     * WordPress calls it again for the Allow header, so the result is kept per request.
     */
    public static function check_webhook_signature(WP_REST_Request $request): bool {
        static $checked = null;
        $checked = $checked ?? new WeakMap();
        if (!isset($checked[$request])) {
            $checked[$request] = self::verify_signature($request);
        }
        return $checked[$request];
    }

    private static function verify_signature(WP_REST_Request $request): bool {
        $cfg = self::config();
        $secret = self::get_secret($cfg);
        $body = $request->get_body();

        if ($cfg['provider'] === 'btcpay') {
            $header = (string) $request->get_header('BTCPay-Sig');
            $expected = 'sha256=' . hash_hmac('sha256', $body, $secret);
            if ($secret === '' || $header === '' || !hash_equals($expected, $header)) {
                self::log('security', 'bad signature');
                return false;
            }
            return true;
        }

        $header = (string) $request->get_header('X-Coinsnap-Signature');
        parse_str(str_replace(',', '&', $header), $p);
        $t = (int) ($p['t'] ?? 0);
        $expected = hash_hmac('sha256', $t . '.' . $body, $secret);
        if ($secret === '' || $t <= 0 || !hash_equals($expected, (string) ($p['v1'] ?? ''))) {
            self::log('security', 'bad signature');
            return false;
        }
        if (abs(time() - $t) > 300) {
            self::log('security', 'stale timestamp');
            return false;
        }
        return true;
    }

    /* ---------------------------------------------------------------------
     * When is a donation paid (3)
     * ------------------------------------------------------------------- */

    /**
     * Paid only if Settled, not marked by hand, the same currency, and the amount
     * the plugin recorded when it created the invoice. Invoices are in SATS.
     */
    public static function invoice_pays(array $invoice, int $expectedSats, string $currency, bool $isBtcpay): bool {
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

    /* ---------------------------------------------------------------------
     * BTCPay connect callback and key permissions
     * ------------------------------------------------------------------- */

    /** Called on the admin page (capability and nonce checked there). */
    public static function btcpay_start_state(): string {
        $state = bin2hex(random_bytes(32));
        set_transient(self::STATE_KEY, hash('sha256', $state), 10 * MINUTE_IN_SECONDS);
        return $state;
    }

    /** One use, even if the check fails. */
    public static function btcpay_consume_state(string $state): bool {
        $expected = get_transient(self::STATE_KEY);
        delete_transient(self::STATE_KEY);
        return is_string($expected) && $state !== '' && hash_equals($expected, hash('sha256', $state));
    }

    /** Ask BTCPay what the key can do; never trust permissions from the POST. */
    public static function btcpay_key_permissions(string $btcpayUrl, string $apiKey): ?array {
        if ($btcpayUrl === '' || $apiKey === '') {
            return null;
        }
        $response = wp_remote_get(rtrim($btcpayUrl, '/') . '/api/v1/api-keys/current', [
            'timeout' => 15,
            'headers' => ['Authorization' => 'token ' . $apiKey, 'Accept' => 'application/json'],
        ]);
        if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
            return null;
        }
        $key = json_decode((string) wp_remote_retrieve_body($response), true);
        return (is_array($key) && is_array($key['permissions'] ?? null)) ? array_values($key['permissions']) : null;
    }

    /** The single store this key is limited to, or '' if it isn't. */
    public static function btcpay_key_store(array $permissions): string {
        $first = explode(':', (string) ($permissions[0] ?? ''), 2);
        return $first[1] ?? '';
    }

    /** Every permission is a store permission for this store, and the needed ones are there. */
    public static function btcpay_key_is_acceptable(array $permissions, string $storeId): bool {
        if ($permissions === [] || $storeId === '') {
            return false;
        }
        foreach ($permissions as $permission) {
            [$policy, $scope] = array_pad(explode(':', (string) $permission, 2), 2, '');
            if (strpos($policy, 'btcpay.store.') !== 0 || $scope !== $storeId) {
                return false;
            }
        }
        foreach (['btcpay.store.cancreateinvoice', 'btcpay.store.canviewinvoices', 'btcpay.store.webhooks.canmodifywebhooks'] as $needed) {
            if (!in_array($needed . ':' . $storeId, $permissions, true)) {
                return false;
            }
        }
        return true;
    }

    /* ---------------------------------------------------------------------
     * Settings display
     * ------------------------------------------------------------------- */

    public static function secret_hint(string $value): string {
        return $value === '' ? '' : '••••••••' . substr($value, -4);
    }

    /* ---------------------------------------------------------------------
     * Logs: a fixed reason and the invoice ID, nothing else (5, 6.13)
     * ------------------------------------------------------------------- */

    public static function log(string $level, string $reason, string $invoiceId = '', string $detail = ''): void {
        if ($level === 'security' && !self::security_log_allowed()) {
            return;
        }
        $id = substr((string) preg_replace('/[^A-Za-z0-9_-]/', '', $invoiceId), 0, 64);
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        error_log(sprintf('[coinsnap-bitcoin-crowdfunding] %s webhook reason=%s invoice=%s', strtoupper($level), $reason, $id !== '' ? $id : '-')
            . ($detail !== '' ? ' ' . $detail : ''));
    }

    private static function security_log_allowed(): bool {
        $key = 'coinsnap_bitcoin_crowdfunding_seclog_' . gmdate('YmdHi');
        $count = (int) get_transient($key) + 1;
        set_transient($key, $count, 2 * MINUTE_IN_SECONDS);
        if ($count === 11) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            error_log('[coinsnap-bitcoin-crowdfunding] SECURITY webhook more rejections this minute, not logged');
        }
        return $count <= 10;
    }
}
