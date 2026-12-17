<?php
/*
 * Plugin Name:        Coinsnap Bitcoin Crowdfunding
 * Plugin URI:         https://coinsnap.io/wp-plugins/wp-bitcoin-crowdfunding/
 * Description:        Easy Bitcoin crowdfundings on a WordPress website
 * Version:            1.2.1
 * Author:             Coinsnap
 * Author URI:         https://coinsnap.io/
 * Text Domain:        coinsnap-bitcoin-crowdfunding
 * Domain Path:         /languages
 * License:             GPL2
 * License URI:         https://www.gnu.org/licenses/gpl-2.0.html
 *
 * Network:             true
 */

defined( 'ABSPATH' ) || exit;

// coinsnap-core, installed with Composer (coinsnap/coinsnap-core) and committed in vendor/. Only the core's own
// bootstrap is included, never Composer's autoloader: when several plugins bundle the core, the bootstrap runs the
// newest copy. Core classes and coinsnap_core_*() are used on plugins_loaded or later only, so that every plugin
// has registered its copy before the choice is made.
require_once __DIR__ . '/vendor/coinsnap/coinsnap-core/coinsnap-core.php';

if ( ! defined( 'COINSNAP_BITCOIN_CROWDFUNDING_REFERRAL_CODE' ) ) {
    define( 'COINSNAP_BITCOIN_CROWDFUNDING_REFERRAL_CODE', 'D2SXIW' );
}
if ( ! defined( 'COINSNAP_BITCOIN_CROWDFUNDING_VERSION' ) ) {
    define( 'COINSNAP_BITCOIN_CROWDFUNDING_VERSION', '1.2.1' );
}
if ( ! defined( 'COINSNAP_BITCOIN_CROWDFUNDING_PHP_VERSION' ) ) {
    define( 'COINSNAP_BITCOIN_CROWDFUNDING_PHP_VERSION', '8.0' );
}
if( ! defined( 'COINSNAP_BITCOIN_CROWDFUNDING_PLUGIN_DIR' ) ){
    define('COINSNAP_BITCOIN_CROWDFUNDING_PLUGIN_DIR',plugin_dir_url(__FILE__));
}
if ( ! defined( 'COINSNAP_BITCOIN_CROWDFUNDING_FILE' ) ) {
    define( 'COINSNAP_BITCOIN_CROWDFUNDING_FILE', __FILE__ );
}

if(!defined('COINSNAP_CURRENCIES')){define( 'COINSNAP_CURRENCIES', array("EUR","USD","SATS","BTC","CAD","JPY","GBP","CHF","RUB") );}
if(!defined('COINSNAP_SERVER_URL')){define( 'COINSNAP_SERVER_URL', 'https://app.coinsnap.io' );}
if(!defined('COINSNAP_API_PATH')){define( 'COINSNAP_API_PATH', '/api/v1/');}
if(!defined('COINSNAP_SERVER_PATH')){define( 'COINSNAP_SERVER_PATH', 'stores' );}

// coinsnap_bitcoin_crowdfunding_core(), _core_ok(), _settings(), _logger(), _log(): plugins_loaded or later only.
require_once plugin_dir_path(__FILE__) . 'includes/core-functions.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-coinsnap-bitcoin-crowdfunding-upgrade.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-coinsnap-bitcoin-crowdfunding-list.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-coinsnap-bitcoin-crowdfunding-public-donors.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-coinsnap-bitcoin-crowdfunding-settings.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-coinsnap-bitcoin-crowdfunding-shortcode.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-coinsnap-bitcoin-crowdfunding-webhooks.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-coinsnap-bitcoin-crowdfunding-shoutouts-list.php';

// Activation creates the donation table only; the move to coinsnap-core runs on the next request (plugins_loaded),
// on the core copy that then runs (activation may run on an older copy of another plugin).
register_activation_hook(__FILE__, 'coinsnap_bitcoin_crowdfunding_create_crowdfunding_payments_table');
register_deactivation_hook(__FILE__, 'coinsnap_bitcoin_crowdfunding_deactivate');

// Permalink structure fix
add_filter('rest_url_prefix', 'coinsnap_bitcoin_crowdfunding_rest_url_prefix');

function coinsnap_bitcoin_crowdfunding_rest_url_prefix($prefix){
    return 'wp-json';
}

function coinsnap_bitcoin_crowdfunding_deactivate(){
    wp_clear_scheduled_hook('coinsnap_bitcoin_crowdfunding_purge');
    flush_rewrite_rules();
}

// Once a day: core's clean-up of old amount records (core runs it only inside Registrar::ensure(), which this
// plugin calls on administrators' actions only). Unpaid donations keep their record for a year (core's rule).
add_action('coinsnap_bitcoin_crowdfunding_purge', function () {
    if (coinsnap_bitcoin_crowdfunding_core_ok()) {
        \CoinsnapCore\Webhook\InvoiceCheck::purge(coinsnap_bitcoin_crowdfunding_core());
    }
});
add_action('init', function () {
    if (!wp_next_scheduled('coinsnap_bitcoin_crowdfunding_purge') && coinsnap_bitcoin_crowdfunding_core_ok()) {
        wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', 'coinsnap_bitcoin_crowdfunding_purge');
    }
});

// '2': the donation table with its unique key (1.2.0); '3': moved to coinsnap-core (Coinsnap_Bitcoin_Crowdfunding_Upgrade).
define('COINSNAP_BITCOIN_CROWDFUNDING_DB_VERSION', '3');

function coinsnap_bitcoin_crowdfunding_create_crowdfunding_payments_table(){
    global $wpdb;
    $table_name = $wpdb->prefix . 'crowdfunding_payments';
    $charset_collate = $wpdb->get_charset_collate();

    // Webhook retries used to insert the same invoice more than once. Keep the
    // first row so the unique key below can be added.
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table_name)) === $table_name) {
        $wpdb->query($wpdb->prepare(
            'DELETE t1 FROM %i t1 INNER JOIN %i t2 ON t1.payment_id = t2.payment_id AND t1.id > t2.id',
            $table_name, $table_name
        ));
    }

    // One row per invoice, created by the server when it creates the invoice.
    $sql = "CREATE TABLE $table_name (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  payment_id varchar(191) NOT NULL,
  crowdfunding_id varchar(255) NOT NULL,
  amount bigint(20) NOT NULL,
  currency varchar(10) NOT NULL DEFAULT 'SATS',
  name varchar(255),
  message varchar(511),
  donor_data longtext,
  status varchar(50) NOT NULL,
  created_at datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY  (id),
  UNIQUE KEY payment_id (payment_id)
) $charset_collate;";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta($sql);

    if (!get_option(Coinsnap_Bitcoin_Crowdfunding_Upgrade::UPGRADED_AT)) {
        update_option(Coinsnap_Bitcoin_Crowdfunding_Upgrade::UPGRADED_AT, time(), false);
    }
    // Never lowers the version: a site already moved to coinsnap-core ('3') stays there.
    $version = (string) get_option('coinsnap_bitcoin_crowdfunding_db_version', '');
    if ($version === '' || version_compare($version, '2', '<')) {
        update_option('coinsnap_bitcoin_crowdfunding_db_version', '2', false);
    }
}

// Before the plugin's other plugins_loaded work: the donation table, then the move to coinsnap-core.
add_action('plugins_loaded', array('Coinsnap_Bitcoin_Crowdfunding_Upgrade', 'maybe_run'), 5);

class Coinsnap_Bitcoin_Crowdfunding
{
    public function __construct()
    {
        add_action('wp_enqueue_scripts', [$this, 'coinsnap_bitcoin_crowdfunding_enqueue_scripts']);
        add_action('admin_enqueue_scripts', [$this, 'coinsnap_bitcoin_crowdfunding_enqueue_admin_styles']);
        add_action('wp_ajax_coinsnap_bitcoin_crowdfunding_btcpay_apiurl_handler', [$this, 'btcpayApiUrlHandler']);
        add_action('wp_ajax_coinsnap_bitcoin_crowdfunding_connection_handler', [$this, 'coinsnapConnectionHandler']);
        add_action('wp_ajax_coinsnap_bitcoin_crowdfunding_reregister_webhook', [$this, 'reregisterWebhookAjax']);
        // Public on purpose: returns only whether an amount is above the minimum.
        add_action('wp_ajax_coinsnap_bitcoin_crowdfunding_amount_check', [$this, 'coinsnapAmountCheck']);
        add_action('wp_ajax_nopriv_coinsnap_bitcoin_crowdfunding_amount_check', [$this, 'coinsnapAmountCheck']);
        add_action('admin_post_coinsnap_bitcoin_crowdfunding_register_webhook', [$this, 'registerWebhookAction']);
        add_action('add_option_coinsnap_bitcoin_crowdfunding_options', [$this, 'credentialsAdded'], 10, 2);
        add_action('update_option_coinsnap_bitcoin_crowdfunding_options', [$this, 'credentialsChanged'], 10, 2);
        add_action('admin_notices', [$this, 'webhookNotice']);
    }

    /**
     * Connect the webhook with core's Registrar (not forced). Callers check capability and nonce (6.5).
     * A 1.2.1 webhook that still points to the old URL is moved first; while that move is pending the Registrar
     * is not asked (it would create a second webhook), and the old URL keeps receiving with the saved secret.
     *
     * @param bool $now An administrator asked for it: try at once, even within core's 5-minute wait after a refusal.
     * @return array Registrar::ensure() result.
     */
    public static function connect_webhook(bool $now = false): array {
        if (!coinsnap_bitcoin_crowdfunding_core_ok()) {
            return ['ok' => false, 'changed' => false, 'reason' => 'not available', 'status' => 0];
        }
        $core = coinsnap_bitcoin_crowdfunding_core();
        $provider = coinsnap_bitcoin_crowdfunding_settings()['payment_provider'];
        if ($now) {
            delete_transient(Coinsnap_Bitcoin_Crowdfunding_Upgrade::MOVE_WAIT);
        }
        Coinsnap_Bitcoin_Crowdfunding_Upgrade::move_old_webhooks();
        if (Coinsnap_Bitcoin_Crowdfunding_Upgrade::move_pending($provider)) {
            // Not "connected": the provider still sends to the 1.2.1 address (which keeps working) and refused the move.
            $why = Coinsnap_Bitcoin_Crowdfunding_Upgrade::move_error();
            return ['ok' => false, 'changed' => false, 'reason' => 'the webhook of version 1.2.1 could not be moved to the new address yet' . ($why !== '' ? ': ' . $why : ''), 'status' => 0];
        }
        if ($now) {
            delete_transient(\CoinsnapCore\Webhook\Registrar::backoff_key($core));
        }
        return \CoinsnapCore\Webhook\Registrar::ensure($core);
    }

    /** Admin action "Connect webhook": capability and nonce before any API call (6.5). */
    public function registerWebhookAction(){
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Forbidden', 'coinsnap-bitcoin-crowdfunding'), '', ['response' => 403]);
        }
        check_admin_referer('coinsnap_bitcoin_crowdfunding_register_webhook');
        $ok = !empty(self::connect_webhook(true)['ok']);
        wp_safe_redirect(add_query_arg('cf_webhook', $ok ? 'ok' : 'failed', admin_url('admin.php?page=coinsnap-bitcoin-crowdfunding')));
        exit;
    }

    /** Core's "Re-register Webhook" button (settings page, log level debug): forced, a new webhook and secret. */
    public function reregisterWebhookAjax(){
        $nonce = filter_input(INPUT_POST, 'apiNonce', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        if (!current_user_can('manage_options') || !wp_verify_nonce((string) $nonce, 'coinsnap-ajax-nonce')) {
            wp_die('Unauthorized!', '', ['response' => 403]);
        }
        if (!coinsnap_bitcoin_crowdfunding_core_ok()) {
            wp_send_json_error(__('The Coinsnap payment library on this site is too old.', 'coinsnap-bitcoin-crowdfunding'));
        }
        $core = coinsnap_bitcoin_crowdfunding_core();
        $provider = coinsnap_bitcoin_crowdfunding_settings()['payment_provider'];
        Coinsnap_Bitcoin_Crowdfunding_Upgrade::move_old_webhooks();
        if (Coinsnap_Bitcoin_Crowdfunding_Upgrade::move_pending($provider)) {
            wp_send_json_error(__('The webhook of the previous version could not be moved yet. Try again in an hour.', 'coinsnap-bitcoin-crowdfunding'));
        }
        $result = \CoinsnapCore\Webhook\Registrar::ensure($core, true);
        if (empty($result['ok'])) {
            wp_send_json_error((string) $result['reason']);
        }
        $record = get_option($core->webhook_key(), []);
        wp_send_json_success(['message' => __('Webhook registered', 'coinsnap-bitcoin-crowdfunding'), 'id' => (string) ($record[$provider]['id'] ?? '')]);
    }

    /** Settings were saved through options.php (capability and nonce checked by WordPress). */
    public function credentialsAdded($option, $value){
        $this->credentialsChanged([], $value);
    }

    public function credentialsChanged($old, $new){
        if (Coinsnap_Bitcoin_Crowdfunding_Upgrade::$running || !current_user_can('manage_options') || !coinsnap_bitcoin_crowdfunding_core_ok()) {
            return;
        }
        $keys = ['payment_provider', 'coinsnap_store_id', 'coinsnap_api_key', 'btcpay_host', 'btcpay_store_id', 'btcpay_api_key', 'ngrok_url'];
        $old = (array) $old;
        $new = (array) $new;
        foreach ($keys as $k) {
            if ((string) ($old[$k] ?? '') !== (string) ($new[$k] ?? '')) {
                self::connect_webhook();
                return;
            }
        }
    }

    public function webhookNotice(){
        if (!current_user_can('manage_options')) {
            return;
        }
        if (!coinsnap_bitcoin_crowdfunding_core_ok()) {
            $running = function_exists('coinsnap_core_active') ? (string) coinsnap_core_active()['version'] : '';
            echo '<div class="notice notice-error"><p>' . esc_html(sprintf(
                /* translators: %s: version of the Coinsnap payment library that runs on the site */
                __('Bitcoin Crowdfunding takes no donations: the Coinsnap payment library running on this site (version %s) is too old. Another Coinsnap plugin loaded it first; update that plugin (see the notice naming it) or deactivate it.', 'coinsnap-bitcoin-crowdfunding'),
                $running !== '' ? $running : '?')) . '</p></div>';
            return;
        }
        $core = coinsnap_bitcoin_crowdfunding_core();
        if (!\CoinsnapCore\Admin\SettingsPage::is_configured($core) || \CoinsnapCore\Webhook\Registrar::is_connected($core)) {
            return;
        }
        $url = wp_nonce_url(admin_url('admin-post.php?action=coinsnap_bitcoin_crowdfunding_register_webhook'), 'coinsnap_bitcoin_crowdfunding_register_webhook');
        $reason = \CoinsnapCore\Webhook\Registrar::last_error($core);
        printf('<div class="notice notice-warning"><p>%s <a class="button" href="%s">%s</a></p>%s</div>',
            esc_html__('Bitcoin Crowdfunding: donations are not confirmed until the webhook is connected.', 'coinsnap-bitcoin-crowdfunding'),
            esc_url($url),
            esc_html__('Connect webhook', 'coinsnap-bitcoin-crowdfunding'),
            $reason === '' ? '' : '<p>' . esc_html(sprintf(
                /* translators: %s: reason given by the payment provider */
                __('The payment provider refused the webhook: %s', 'coinsnap-bitcoin-crowdfunding'), $reason)) . '</p>');
    }

    /** A text field from the POST body. FILTER_SANITIZE_STRING is deprecated since PHP 8.1. */
    private function postString(string $key): string {
        $value = filter_input(INPUT_POST, $key, FILTER_UNSAFE_RAW);
        return is_string($value) ? sanitize_text_field($value) : '';
    }

    public function coinsnapAmountCheck(){

        $_nonce = $this->postString('apiNonce');
        if ( !wp_verify_nonce( $_nonce, 'coinsnap-bitcoin-crowdfunding-public' ) ) {
            wp_die('Unauthorized!', '', ['response' => 401]);
        }

        $amount = $this->postString('apiAmount');
        $currency = strtoupper($this->postString('apiCurrency'));

        try {
            $_provider = $this->getPaymentProvider();
            if($_provider === 'btcpay'){
                try {
                    $storePaymentMethods = \CoinsnapCore\Admin\AjaxHandlers::get_store_payment_methods((string) $this->getApiUrl(), (string) $this->getApiKey(), (string) $this->getStoreId());

                    if (($storePaymentMethods['code'] ?? 0) !== 200) {
                        $errorMessage = __( 'Error store loading. Wrong or empty Store ID', 'coinsnap-bitcoin-crowdfunding' );
                        $checkInvoice = array('result' => false,'error' => esc_html($errorMessage));
                    }
                    elseif(!empty($storePaymentMethods['result']['lightning'])){
                        $checkInvoice = coinsnap_bitcoin_crowdfunding_check_payment((float) $amount, $currency, 'lightning');
                    }
                    elseif(!empty($storePaymentMethods['result']['onchain'])){
                        $checkInvoice = coinsnap_bitcoin_crowdfunding_check_payment((float) $amount, $currency, 'bitcoin');
                    }
                    else {
                        $errorMessage = __( 'No payment method is configured on BTCPay server', 'coinsnap-bitcoin-crowdfunding' );
                        $checkInvoice = array('result' => false,'error' => esc_html($errorMessage));
                    }
                }
                catch (\Throwable $e){
                    $errorMessage = __( 'API connection is not established', 'coinsnap-bitcoin-crowdfunding' );
                    $checkInvoice = array('result' => false,'error' => esc_html($errorMessage));
                }
            }
            else {
                $checkInvoice = coinsnap_bitcoin_crowdfunding_check_payment((float) $amount, $currency);
            }
            $checkInvoice['error'] = $this->amountCheckMessage($checkInvoice, $currency);
        }
        catch (\Throwable $e){
            $errorMessage = __( 'API connection is not established', 'coinsnap-bitcoin-crowdfunding' );
            $checkInvoice = array('result' => false,'error' => esc_html($errorMessage));
        }
        return $this->sendJsonResponse($checkInvoice);
    }

    /** A readable message for the error keys the client returns; other messages pass through. */
    private function amountCheckMessage(array $check, string $currency): string {
        if (!empty($check['result'])) {
            return '';
        }
        $error = (string) ($check['error'] ?? '');
        switch ($error) {
            case 'currencyError':
                /* translators: 1: Currency */
                return sprintf(__( 'Currency %1$s is not supported by Coinsnap', 'coinsnap-bitcoin-crowdfunding' ), $currency);
            case 'amountError':
                if (($check['min_value'] ?? '') === '') {
                    return __( 'Please enter an amount', 'coinsnap-bitcoin-crowdfunding' );
                }
                /* translators: 1: Amount, 2: Currency */
                return sprintf(__( 'Invoice amount cannot be less than %1$s %2$s', 'coinsnap-bitcoin-crowdfunding' ), $check['min_value'], $currency);
            case 'ratesLoadingError':
            case 'ratesListError':
                return __( 'Exchange rates are not available right now. Please try again in a few minutes or donate in SATS.', 'coinsnap-bitcoin-crowdfunding' );
            case 'currenciesError':
            case '':
                return __( 'The payment could not be started. Please try again later.', 'coinsnap-bitcoin-crowdfunding' );
        }
        return $error;
    }

    /**
     * Connection status for the settings page badge and the campaign edit screen (the campaign's currency gives
     * the minimum shown). Capability and nonce first; every provider call inside a \Throwable catch (6.6).
     */
    public function coinsnapConnectionHandler(){
        if ( !current_user_can( 'manage_options' ) ) {
            wp_die('Unauthorized!', '', ['response' => 403]);
        }
        $_nonce = $this->postString('apiNonce');
        if ( !wp_verify_nonce( $_nonce, 'coinsnap-ajax-nonce' ) ) {
            wp_die('Unauthorized!', '', ['response' => 401]);
        }
        if (!coinsnap_bitcoin_crowdfunding_core_ok()) {
            $this->sendJsonResponse([
                'result' => false,
                'message' => __('Coinsnap Bitcoin Crowdfunding: the Coinsnap payment library on this site is too old; no donations are taken.', 'coinsnap-bitcoin-crowdfunding'),
            ]);
        }

        $response = [
            'result' => false,
            'message' => __('Empty gateway URL or API Key', 'coinsnap-bitcoin-crowdfunding')
        ];

        $_provider = $this->getPaymentProvider();
        $currency = ('' !== $this->postString('apiPost'))? get_post_meta($this->postString('apiPost'), '_coinsnap_bitcoin_crowdfunding_default_currency', true) : 'EUR';

        try {
            if($_provider === 'btcpay'){
                $storePaymentMethods = \CoinsnapCore\Admin\AjaxHandlers::get_store_payment_methods((string) $this->getApiUrl(), (string) $this->getApiKey(), (string) $this->getStoreId());

                if (($storePaymentMethods['code'] ?? 0) === 200) {
                    if($storePaymentMethods['result']['onchain'] && !$storePaymentMethods['result']['lightning']){
                        $checkInvoice = coinsnap_bitcoin_crowdfunding_check_payment(0.0, (string) $currency, 'bitcoin', 'calculation');
                    }
                    elseif($storePaymentMethods['result']['lightning']){
                        $checkInvoice = coinsnap_bitcoin_crowdfunding_check_payment(0.0, (string) $currency, 'lightning', 'calculation');
                    }
                }
            }
            else {
                $checkInvoice = coinsnap_bitcoin_crowdfunding_check_payment(0.0, (string) $currency, 'coinsnap', 'calculation');
            }
        }
        catch (\Throwable $e) {
            $this->sendJsonResponse([
                'result' => false,
                'message' => __('Coinsnap Bitcoin Crowdfunding: API connection is not established', 'coinsnap-bitcoin-crowdfunding')
            ]);
        }

        if(isset($checkInvoice) && $checkInvoice['result']){
            $connectionData = __('Min donation amount is', 'coinsnap-bitcoin-crowdfunding') .' '. $checkInvoice['min_value'].' '.$currency;
        }
        else {
            $connectionData = __('No payment method is configured', 'coinsnap-bitcoin-crowdfunding');
        }

        $_message_disconnected = ($_provider !== 'btcpay')?
            __('Coinsnap Bitcoin Crowdfunding: Coinsnap server is disconnected', 'coinsnap-bitcoin-crowdfunding') :
            __('Coinsnap Bitcoin Crowdfunding: BTCPay server is disconnected', 'coinsnap-bitcoin-crowdfunding');
        $_message_connected = ($_provider !== 'btcpay')?
            __('Coinsnap Bitcoin Crowdfunding: Coinsnap server is connected', 'coinsnap-bitcoin-crowdfunding') :
            __('Coinsnap Bitcoin Crowdfunding: BTCPay server is connected', 'coinsnap-bitcoin-crowdfunding');

        $response = ['result' => false,'message' => $_message_disconnected];

        try {
            $core = coinsnap_bitcoin_crowdfunding_core();
            $store = \CoinsnapCore\Util\ProviderFactory::create($core, $_provider)->get_store();
            if (($store['code'] ?? 0) !== 200) {
                $this->sendJsonResponse($response);
            }
            // Report only; the webhook is connected by an admin action, not on page views.
            $hasWebhook = \CoinsnapCore\Webhook\Registrar::is_connected($core);
            $webhookText = $hasWebhook
                ? __('Webhook: connected', 'coinsnap-bitcoin-crowdfunding')
                : __('Webhook: not connected', 'coinsnap-bitcoin-crowdfunding');
            $webhookError = $hasWebhook ? '' : \CoinsnapCore\Webhook\Registrar::last_error($core);
            if ($webhookError !== '') {
                $webhookText .= ' (' . esc_html($webhookError) . ')';
            }
            $response = ['result' => $hasWebhook,'message' => $_message_connected.' ('.$connectionData.'). '.$webhookText];
        }
        catch (\Throwable $e) {
            $response['message'] =  __('Coinsnap Bitcoin Crowdfunding: API connection is not established', 'coinsnap-bitcoin-crowdfunding');
        }

        $this->sendJsonResponse($response);
    }

    public function sendJsonResponse(array $response): void {
        echo wp_json_encode($response);
        exit();
    }

    private function getPaymentProvider() {
        return coinsnap_bitcoin_crowdfunding_settings()['payment_provider'];
    }

    private function getApiKey() {
        $s = coinsnap_bitcoin_crowdfunding_settings();
        return ($this->getPaymentProvider() === 'btcpay')? ($s['btcpay_api_key'] ?? '') : ($s['coinsnap_api_key'] ?? '');
    }

    private function getStoreId() {
        $s = coinsnap_bitcoin_crowdfunding_settings();
        return ($this->getPaymentProvider() === 'btcpay')? ($s['btcpay_store_id'] ?? '') : ($s['coinsnap_store_id'] ?? '');
    }

    public function getApiUrl() {
        $s = coinsnap_bitcoin_crowdfunding_settings();
        return ($this->getPaymentProvider() === 'btcpay')? rtrim((string) ($s['btcpay_host'] ?? ''), '/') : COINSNAP_SERVER_URL;
    }

    /**
     * AJAX: BTCPay "Generate API key". Capability first; core checks the nonce, hands out a one-time state for
     * this host and asks BTCPay for exactly the four store permissions. The host is saved only by the callback,
     * together with a key BTCPay confirmed for it (6.14).
     */
    function btcpayApiUrlHandler(){
        if ( !current_user_can( 'manage_options' ) ) {
            wp_die('Unauthorized!', '', ['response' => 403]);
        }
        if (!coinsnap_bitcoin_crowdfunding_core_ok()) {
            wp_send_json_error('The Coinsnap payment library on this site is too old.');
        }
        \CoinsnapCore\Admin\AjaxHandlers::handle_btcpay_url(coinsnap_bitcoin_crowdfunding_core());
    }

    function coinsnap_bitcoin_crowdfunding_enqueue_scripts(){

        global $post;

        if ( is_a($post, 'WP_Post') && has_shortcode($post->post_content, 'coinsnap_bitcoin_crowdfunding') ) {

            wp_enqueue_style('coinsnap-bitcoin-crowdfunding-style', plugin_dir_url(__FILE__) . 'assets/css/style.css', [], COINSNAP_BITCOIN_CROWDFUNDING_VERSION);
            wp_enqueue_style('coinsnap-bitcoin-crowdfunding-style-wide', plugin_dir_url(__FILE__) . 'assets/css/style-wide.css', [], COINSNAP_BITCOIN_CROWDFUNDING_VERSION);
            wp_enqueue_style('coinsnap-bitcoin-crowdfunding-shoutouts', plugin_dir_url(__FILE__) . 'assets/css/shoutouts.css', [], COINSNAP_BITCOIN_CROWDFUNDING_VERSION);

            wp_enqueue_script('coinsnap-bitcoin-crowdfunding-script', plugin_dir_url(__FILE__) . 'assets/js/crowdfunding.js', ['jquery'], COINSNAP_BITCOIN_CROWDFUNDING_VERSION, true);

            wp_localize_script('coinsnap-bitcoin-crowdfunding-script', 'coinsnap_bitcoin_crowdfunding_ajax', array(
                    'ajax_url' => admin_url('admin-ajax.php'),
                    'nonce'  => wp_create_nonce( 'coinsnap-bitcoin-crowdfunding-public' ),
                    'post' => $post->ID
                ));

            // Only public data goes to the browser: no API key, store ID or server URL.
            wp_enqueue_script('coinsnap-bitcoin-crowdfunding-shared-script', plugin_dir_url(__FILE__) . 'assets/js/shared.js', ['jquery'], COINSNAP_BITCOIN_CROWDFUNDING_VERSION, true);
            wp_localize_script('coinsnap-bitcoin-crowdfunding-shared-script', 'Coinsnap_Bitcoin_Crowdfunding_sharedData', [
                'provider' => coinsnap_bitcoin_crowdfunding_settings()['payment_provider'],
                'invoiceUrl' => rest_url('coinsnap-bitcoin-crowdfunding/v1/invoice'),
                'statusUrl' => rest_url('crowdfunding/v1/check-payment-status/'),
                'i18n' => [
                    'paymentError' => __('The payment could not be started. Please try again later.', 'coinsnap-bitcoin-crowdfunding'),
                    /* translators: %s: amount in sats */
                    'amountLabel' => __('Amount: %s sats', 'coinsnap-bitcoin-crowdfunding'),
                ],
            ]);

            wp_enqueue_script('coinsnap-bitcoin-crowdfunding-popup-script', plugin_dir_url(__FILE__) . 'assets/js/popup.js', ['jquery'], COINSNAP_BITCOIN_CROWDFUNDING_VERSION, true);
        }
    }

    /**
     * Admin assets: the plugin's style everywhere in wp-admin (as before), its script on the campaign screens,
     * and coinsnap-core's style and script (from the running core copy) on the settings, donations and logs pages.
     */
    function coinsnap_bitcoin_crowdfunding_enqueue_admin_styles($hook){
        $post_id = (filter_input(INPUT_GET,'post',FILTER_SANITIZE_FULL_SPECIAL_CHARS ))? filter_input(INPUT_GET,'post',FILTER_SANITIZE_FULL_SPECIAL_CHARS ) : '';
        $post_type = (filter_input(INPUT_GET,'post_type',FILTER_SANITIZE_FULL_SPECIAL_CHARS ))? filter_input(INPUT_GET,'post_type',FILTER_SANITIZE_FULL_SPECIAL_CHARS ) :
            ((!empty($post_id))? get_post_type($post_id) : '');
        $page = (filter_input(INPUT_GET,'page',FILTER_SANITIZE_FULL_SPECIAL_CHARS ))? filter_input(INPUT_GET,'page',FILTER_SANITIZE_FULL_SPECIAL_CHARS ) : '';

        wp_enqueue_style('coinsnap-bitcoin-crowdfunding-admin-style', plugin_dir_url(__FILE__) . 'assets/css/admin-style.css', [], COINSNAP_BITCOIN_CROWDFUNDING_VERSION);

        if (in_array($page, Coinsnap_Bitcoin_Crowdfunding_Settings::PAGES, true)) {
            if (!coinsnap_bitcoin_crowdfunding_core_ok()) {
                return;
            }
            $active = coinsnap_core_active();
            wp_enqueue_style('coinsnap-core-admin', $active['url'] . 'assets/css/admin.css', [], $active['version']);
            wp_enqueue_script('coinsnap-core-admin', $active['url'] . 'assets/js/admin.js', ['jquery'], $active['version'], true);
            wp_localize_script('coinsnap-core-admin', 'CoinsnapCoreAdmin', [
                'ajax_url'          => admin_url('admin-ajax.php'),
                'nonce'             => wp_create_nonce('coinsnap-ajax-nonce'),
                'option_key'        => 'coinsnap_bitcoin_crowdfunding_options',
                'connection_action' => 'coinsnap_bitcoin_crowdfunding_connection_handler',
                'btcpay_action'     => 'coinsnap_bitcoin_crowdfunding_btcpay_apiurl_handler',
                'webhook_action'    => 'coinsnap_bitcoin_crowdfunding_reregister_webhook',
                'post'              => 0,
            ]);
            return;
        }

        if($post_type === 'coinsnap-cfs'){
            wp_enqueue_script('coinsnap-bitcoin-crowdfunding-admin-script', plugin_dir_url(__FILE__) . 'assets/js/admin.js', ['jquery'], COINSNAP_BITCOIN_CROWDFUNDING_VERSION, true);
            wp_localize_script('coinsnap-bitcoin-crowdfunding-admin-script', 'coinsnap_bitcoin_crowdfunding_ajax', array(
                'ajax_url' => admin_url('admin-ajax.php'),
                'nonce'  => wp_create_nonce( 'coinsnap-ajax-nonce' ),
                'post' => $post_id
            ));
        }
    }

    function coinsnap_bitcoin_crowdfunding_verify_nonce($nonce, $action)
    {
        if (!wp_verify_nonce($nonce, $action)) {
            wp_die(esc_html__('Security check failed', 'coinsnap-bitcoin-crowdfunding'));
        }
    }
}
new Coinsnap_Bitcoin_Crowdfunding();

// BTCPay posts the new API key to ?crowdfunding-btcpay-settings-callback (the endpoint name of 1.2.1). Core's
// handler accepts it only with the one-time state handed out to an administrator, reads the key's rights from
// BTCPay, saves host, key and store together and connects the webhook.
add_action('plugins_loaded', function () {
    if (coinsnap_bitcoin_crowdfunding_core_ok()) {
        \CoinsnapCore\Auth\BTCPayAuthorizer::register_callback(coinsnap_bitcoin_crowdfunding_core());
    }
});

// Core's callback connects the webhook with the Registrar, which does not know the 1.2.1 address: a 1.2.1 webhook
// still to be moved is handed over first (only for a callback core will accept: its one-time state exists), so
// the site ends with one webhook. If the move is refused now, the next try deletes the 1.2.1 webhook instead.
add_action('template_redirect', function () {
    global $wp_query;
    if (!isset($wp_query->query_vars['crowdfunding-btcpay-settings-callback']) || !coinsnap_bitcoin_crowdfunding_core_ok()
        || array() === Coinsnap_Bitcoin_Crowdfunding_Upgrade::moves()) {
        return;
    }
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the one-time state is the token; core checks and uses it.
    $state = isset($_GET['state']) ? preg_replace('/[^A-Za-z0-9]/', '', (string) wp_unslash($_GET['state'])) : '';
    if ($state === '' || false === get_transient(\CoinsnapCore\Auth\BTCPayAuthorizer::state_key($state))) {
        return;
    }
    delete_transient(Coinsnap_Bitcoin_Crowdfunding_Upgrade::MOVE_WAIT);
    Coinsnap_Bitcoin_Crowdfunding_Upgrade::move_old_webhooks();
}, 1);
