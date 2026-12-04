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
 * Tested up to:        6.9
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

if(!defined('COINSNAP_CURRENCIES')){define( 'COINSNAP_CURRENCIES', array("EUR","USD","SATS","BTC","CAD","JPY","GBP","CHF","RUB") );}
if(!defined('COINSNAP_SERVER_URL')){define( 'COINSNAP_SERVER_URL', 'https://app.coinsnap.io' );}
if(!defined('COINSNAP_API_PATH')){define( 'COINSNAP_API_PATH', '/api/v1/');}
if(!defined('COINSNAP_SERVER_PATH')){define( 'COINSNAP_SERVER_PATH', 'stores' );}

if (!defined('ABSPATH')) {
    exit;
}

// Plugin settings
require_once plugin_dir_path(__FILE__) . 'includes/class-coinsnap-bitcoin-crowdfunding-security.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-coinsnap-bitcoin-crowdfunding-client.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-coinsnap-bitcoin-crowdfunding-list.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-coinsnap-bitcoin-crowdfunding-public-donors.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-coinsnap-bitcoin-crowdfunding-settings.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-coinsnap-bitcoin-crowdfunding-shortcode.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-coinsnap-bitcoin-crowdfunding-webhooks.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-coinsnap-bitcoin-crowdfunding-shoutouts-list.php';

register_activation_hook(__FILE__, 'coinsnap_bitcoin_crowdfunding_create_crowdfunding_payments_table');
register_deactivation_hook(__FILE__, 'coinsnap_bitcoin_crowdfunding_deactivate');

// Permalink structure fix
add_filter('rest_url_prefix', 'coinsnap_bitcoin_crowdfunding_rest_url_prefix');

function coinsnap_bitcoin_crowdfunding_rest_url_prefix($prefix){
    return 'wp-json';
}

function coinsnap_bitcoin_crowdfunding_deactivate(){
    flush_rewrite_rules();
}

define('COINSNAP_BITCOIN_CROWDFUNDING_DB_VERSION', '2');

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

    if (!get_option(Coinsnap_Bitcoin_Crowdfunding_Security::UPGRADED_AT)) {
        update_option(Coinsnap_Bitcoin_Crowdfunding_Security::UPGRADED_AT, time(), false);
    }
    update_option('coinsnap_bitcoin_crowdfunding_db_version', COINSNAP_BITCOIN_CROWDFUNDING_DB_VERSION, false);
}

add_action('plugins_loaded', function () {
    if (get_option('coinsnap_bitcoin_crowdfunding_db_version') !== COINSNAP_BITCOIN_CROWDFUNDING_DB_VERSION) {
        coinsnap_bitcoin_crowdfunding_create_crowdfunding_payments_table();
    }
});

class Coinsnap_Bitcoin_Crowdfunding
{
    public function __construct()
    {
        add_action('wp_enqueue_scripts', [$this, 'coinsnap_bitcoin_crowdfunding_enqueue_scripts']);
        add_action('admin_enqueue_scripts', [$this, 'coinsnap_bitcoin_crowdfunding_enqueue_admin_styles']);
        add_action('wp_ajax_coinsnap_bitcoin_crowdfunding_btcpay_apiurl_handler', [$this, 'btcpayApiUrlHandler']);
        add_action('wp_ajax_coinsnap_bitcoin_crowdfunding_connection_handler', [$this, 'coinsnapConnectionHandler']);
        // Public on purpose: returns only whether an amount is above the minimum.
        add_action('wp_ajax_coinsnap_bitcoin_crowdfunding_amount_check', [$this, 'coinsnapAmountCheck']);
        add_action('wp_ajax_nopriv_coinsnap_bitcoin_crowdfunding_amount_check', [$this, 'coinsnapAmountCheck']);
        add_action('admin_post_coinsnap_bitcoin_crowdfunding_register_webhook', [$this, 'registerWebhookAction']);
        add_action('add_option_coinsnap_bitcoin_crowdfunding_options', [$this, 'credentialsAdded'], 10, 2);
        add_action('update_option_coinsnap_bitcoin_crowdfunding_options', [$this, 'credentialsChanged'], 10, 2);
        add_action('admin_notices', [$this, 'webhookNotice']);
    }

    /** Admin action: check capability and nonce before any API call (6.5). */
    public function registerWebhookAction(){
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Forbidden', 'coinsnap-bitcoin-crowdfunding'), '', ['response' => 403]);
        }
        check_admin_referer('coinsnap_bitcoin_crowdfunding_register_webhook');
        $ok = Coinsnap_Bitcoin_Crowdfunding_Security::register_webhook();
        wp_safe_redirect(add_query_arg('cf_webhook', $ok ? 'ok' : 'failed', admin_url('admin.php?page=coinsnap-bitcoin-crowdfunding')));
        exit;
    }

    /** Settings were saved through options.php (capability and nonce checked by WordPress) or the connect callback. */
    public function credentialsAdded($option, $value){
        $this->credentialsChanged([], $value);
    }

    public function credentialsChanged($old, $new){
        if (!current_user_can('manage_options')) {
            return;
        }
        $keys = ['provider', 'coinsnap_store_id', 'coinsnap_api_key', 'btcpay_url', 'btcpay_store_id', 'btcpay_api_key', 'ngrok_url'];
        $old = (array) $old;
        $new = (array) $new;
        foreach ($keys as $k) {
            if (($old[$k] ?? '') !== ($new[$k] ?? '')) {
                Coinsnap_Bitcoin_Crowdfunding_Security::register_webhook();
                return;
            }
        }
    }

    public function webhookNotice(){
        if (!current_user_can('manage_options')) {
            return;
        }
        $cfg = Coinsnap_Bitcoin_Crowdfunding_Security::config();
        if (!Coinsnap_Bitcoin_Crowdfunding_Security::is_configured($cfg) || Coinsnap_Bitcoin_Crowdfunding_Security::get_secret($cfg) !== '') {
            return;
        }
        $url = wp_nonce_url(admin_url('admin-post.php?action=coinsnap_bitcoin_crowdfunding_register_webhook'), 'coinsnap_bitcoin_crowdfunding_register_webhook');
        $reason = Coinsnap_Bitcoin_Crowdfunding_Security::webhook_error();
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
        
        $client = new Coinsnap_Bitcoin_Crowdfunding_Client();
        $amount = $this->postString('apiAmount');
        $currency = strtoupper($this->postString('apiCurrency'));
        
        try {
            $_provider = $this->getPaymentProvider();
            if($_provider === 'btcpay'){
                try {
                    $storePaymentMethods = $client->getStorePaymentMethods($this->getApiUrl(), $this->getApiKey(), $this->getStoreId());

                    if (($storePaymentMethods['code'] ?? 0) !== 200) {
                        $errorMessage = __( 'Error store loading. Wrong or empty Store ID', 'coinsnap-bitcoin-crowdfunding' );
                        $checkInvoice = array('result' => false,'error' => esc_html($errorMessage));
                    }
                    elseif(!empty($storePaymentMethods['result']['lightning'])){
                        $checkInvoice = $client->checkPaymentData((float)$amount, $currency,'lightning');
                    }
                    elseif(!empty($storePaymentMethods['result']['onchain'])){
                        $checkInvoice = $client->checkPaymentData((float)$amount, $currency,'bitcoin');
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
                $checkInvoice = $client->checkPaymentData((float)$amount, $currency);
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
    
    public function coinsnapConnectionHandler(){
        if ( !current_user_can( 'manage_options' ) ) {
            wp_die('Unauthorized!', '', ['response' => 403]);
        }
        $_nonce = $this->postString('apiNonce');
        if ( !wp_verify_nonce( $_nonce, 'coinsnap-ajax-nonce' ) ) {
            wp_die('Unauthorized!', '', ['response' => 401]);
        }
        
        $response = [
            'result' => false,
            'message' => __('Empty gateway URL or API Key', 'coinsnap-bitcoin-crowdfunding')
        ];
        
        
        $coinsnap_bitcoin_crowdfunding_data = get_option('coinsnap_bitcoin_crowdfunding_options', []);
        
        $_provider = $this->getPaymentProvider();
        $currency = ('' !== $this->postString('apiPost'))? get_post_meta($this->postString('apiPost'), '_coinsnap_bitcoin_crowdfunding_default_currency', true) : 'EUR';
        $client = new Coinsnap_Bitcoin_Crowdfunding_Client();
        
        if($_provider === 'btcpay'){
            try {
                
                $storePaymentMethods = $client->getStorePaymentMethods($this->getApiUrl(), $this->getApiKey(), $this->getStoreId());

                if ($storePaymentMethods['code'] === 200) {
                    if($storePaymentMethods['result']['onchain'] && !$storePaymentMethods['result']['lightning']){
                        $checkInvoice = $client->checkPaymentData(0,$currency,'bitcoin','calculation');
                    }
                    elseif($storePaymentMethods['result']['lightning']){
                        $checkInvoice = $client->checkPaymentData(0,$currency,'lightning','calculation');
                    }
                }
            }
            catch (\Throwable $e) {
                $response = [
                        'result' => false,
                        'message' => __('Coinsnap Bitcoin Crowdfunding: API connection is not established', 'coinsnap-bitcoin-crowdfunding')
                ];
                $this->sendJsonResponse($response);
            }
        }
        else {
            $checkInvoice = $client->checkPaymentData(0,$currency,'coinsnap','calculation');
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
        
        if( wp_verify_nonce($_nonce,'coinsnap-ajax-nonce') ){
            $response = ['result' => false,'message' => $_message_disconnected];

            try {
                $this_store = $client->getStore($this->getApiUrl(), $this->getApiKey(), $this->getStoreId());
                
                if ($this_store['code'] !== 200) {
                    $this->sendJsonResponse($response);
                }
                
                else {
                    $hasWebhook = Coinsnap_Bitcoin_Crowdfunding_Security::get_secret(Coinsnap_Bitcoin_Crowdfunding_Security::config()) !== '';
                    $webhookText = $hasWebhook
                        ? __('Webhook: connected', 'coinsnap-bitcoin-crowdfunding')
                        : __('Webhook: not connected', 'coinsnap-bitcoin-crowdfunding');
                    $webhookError = $hasWebhook ? '' : Coinsnap_Bitcoin_Crowdfunding_Security::webhook_error();
                    if ($webhookError !== '') {
                        $webhookText .= ' (' . esc_html($webhookError) . ')';
                    }
                    $response = ['result' => $hasWebhook,'message' => $_message_connected.' ('.$connectionData.'). '.$webhookText];
                    $this->sendJsonResponse($response);
                }
            }
            catch (\Throwable $e) {
                $response['message'] =  __('Coinsnap Bitcoin Crowdfunding: API connection is not established', 'coinsnap-bitcoin-crowdfunding');
            }

            $this->sendJsonResponse($response);
        }            
    }
    
    public function sendJsonResponse(array $response): void {
        echo wp_json_encode($response);
        exit();
    }
    
    private function getPaymentProvider() {
        $coinsnap_bitcoin_crowdfunding_data = get_option('coinsnap_bitcoin_crowdfunding_options', []);
        return (($coinsnap_bitcoin_crowdfunding_data['provider'] ?? '') === 'btcpay')? 'btcpay' : 'coinsnap';
    }

    private function getApiKey() {
        $coinsnap_bitcoin_crowdfunding_data = get_option('coinsnap_bitcoin_crowdfunding_options', []);
        return ($this->getPaymentProvider() === 'btcpay')? ($coinsnap_bitcoin_crowdfunding_data['btcpay_api_key'] ?? '') : ($coinsnap_bitcoin_crowdfunding_data['coinsnap_api_key'] ?? '');
    }
    
    private function getStoreId() {
	$coinsnap_bitcoin_crowdfunding_data = get_option('coinsnap_bitcoin_crowdfunding_options', []);
        return ($this->getPaymentProvider() === 'btcpay')? ($coinsnap_bitcoin_crowdfunding_data['btcpay_store_id'] ?? '') : ($coinsnap_bitcoin_crowdfunding_data['coinsnap_store_id'] ?? '');
    }
    
    public function getApiUrl() {
        $coinsnap_bitcoin_crowdfunding_data = get_option('coinsnap_bitcoin_crowdfunding_options', []);
        return ($this->getPaymentProvider() === 'btcpay')? ($coinsnap_bitcoin_crowdfunding_data['btcpay_url'] ?? '') : COINSNAP_SERVER_URL;
    }
    
    function btcpayApiUrlHandler(){
            if ( !current_user_can( 'manage_options' ) ) {
                wp_die('Unauthorized!', '', ['response' => 403]);
            }
            $_nonce = $this->postString('apiNonce');
            if ( !wp_verify_nonce( $_nonce, 'coinsnap-ajax-nonce' ) ) {
                wp_die('Unauthorized!', '', ['response' => 401]);
            }

            $host = filter_var($this->postString('host'), FILTER_VALIDATE_URL);
            if ($host === false || (substr( $host, 0, 7 ) !== "http://" && substr( $host, 0, 8 ) !== "https://")) {
                wp_send_json_error("Error validating BTCPayServer URL.");
            }
            $host = rtrim($host, '/');

            try {
                $state = Coinsnap_Bitcoin_Crowdfunding_Security::btcpay_start_state();
                $url = $this->getAuthorizeUrl(
                    $host,
                    Coinsnap_Bitcoin_Crowdfunding_Security::BTCPAY_PERMISSIONS,
                    'CoinsnapBitcoinCrowdfunding',
                    true,
                    true,
                    add_query_arg(['crowdfunding-btcpay-settings-callback' => '1', 'state' => $state], home_url('/')),
                    'coinsnap-bitcoin-crowdfunding'
                );

                // A key belongs to one server: a new server URL drops the stored key (6.14).
                $stored = (array) get_option('coinsnap_bitcoin_crowdfunding_options', []);
                $update = ['btcpay_url' => $host];
                if (rtrim((string) ($stored['btcpay_url'] ?? ''), '/') !== $host) {
                    $update['btcpay_api_key'] = '';
                    $update['btcpay_store_id'] = '';
                }
                coinsnap_settings_update('coinsnap_bitcoin_crowdfunding_options', $update);

                wp_send_json_success(['url' => $url]);
            }
            catch (\Throwable $e) {
                wp_send_json_error("Error processing Ajax request.");
            }
    }

    function coinsnap_bitcoin_crowdfunding_enqueue_scripts(){
        
        global $post;
    
        if ( is_a($post, 'WP_Post') && has_shortcode($post->post_content, 'coinsnap_bitcoin_crowdfunding') ) {
        
            $coinsnap_bitcoin_crowdfunding_data = get_option('coinsnap_bitcoin_crowdfunding_options', []);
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
                'provider' => (($coinsnap_bitcoin_crowdfunding_data['provider'] ?? '') === 'btcpay') ? 'btcpay' : 'coinsnap',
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

    function coinsnap_bitcoin_crowdfunding_enqueue_admin_styles($hook){
        $post_id = (filter_input(INPUT_GET,'post',FILTER_SANITIZE_FULL_SPECIAL_CHARS ))? filter_input(INPUT_GET,'post',FILTER_SANITIZE_FULL_SPECIAL_CHARS ) : '';
        $post_type = (filter_input(INPUT_GET,'post_type',FILTER_SANITIZE_FULL_SPECIAL_CHARS ))? filter_input(INPUT_GET,'post_type',FILTER_SANITIZE_FULL_SPECIAL_CHARS ) : 
            ((!empty($post_id))? get_post_type($post_id) : '');
        $page = (filter_input(INPUT_GET,'page',FILTER_SANITIZE_FULL_SPECIAL_CHARS ))? filter_input(INPUT_GET,'page',FILTER_SANITIZE_FULL_SPECIAL_CHARS ) : '';
        
        wp_enqueue_style('coinsnap-bitcoin-crowdfunding-admin-style', plugin_dir_url(__FILE__) . 'assets/css/admin-style.css', [], COINSNAP_BITCOIN_CROWDFUNDING_VERSION);
        
        if($page === 'coinsnap-bitcoin-crowdfunding' || $post_type === 'coinsnap-cfs'){            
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
    
    public function getAuthorizeUrl(string $baseUrl, array $permissions, ?string $applicationName, ?bool $strict, ?bool $selectiveStores, ?string $redirectToUrlAfterCreation, ?string $applicationIdentifier): string
    {
        $url = rtrim($baseUrl, '/') . '/api-keys/authorize';

        $params = [];
        $params['permissions'] = $permissions;
        $params['applicationName'] = $applicationName;
        $params['strict'] = $strict;
        $params['selectiveStores'] = $selectiveStores;
        $params['redirect'] = $redirectToUrlAfterCreation;
        $params['applicationIdentifier'] = $applicationIdentifier;

        // Take out NULL values
        $params = array_filter($params, function ($value) {
            return $value !== null;
        });

        $queryParams = [];

        foreach ($params as $param => $value) {
            if ($value === true) {
                $value = 'true';
            }
            if ($value === false) {
                $value = 'false';
            }

            if (is_array($value)) {
                foreach ($value as $item) {
                    if ($item === true) {
                        $item = 'true';
                    }
                    if ($item === false) {
                        $item = 'false';
                    }
                    $queryParams[] = $param . '=' . urlencode((string)$item);
                }
            } else {
                $queryParams[] = $param . '=' . urlencode((string)$value);
            }
        }

        $queryParams = implode("&", $queryParams);
        $url .= '?' . $queryParams;
        return $url;
    }
}
new Coinsnap_Bitcoin_Crowdfunding();

add_action('init', function() {
    // Setting up and handling custom endpoint for api key redirect from BTCPay Server.
    add_rewrite_endpoint('crowdfunding-btcpay-settings-callback', EP_ROOT);
});

// To be able to use the endpoint without appended url segments we need to do this.
add_filter('request', function($vars) {
    if (isset($vars['crowdfunding-btcpay-settings-callback'])) {
        $vars['crowdfunding-btcpay-settings-callback'] = true;
    }
    return $vars;
});

if(!function_exists('coinsnap_settings_update')){
    function coinsnap_settings_update($option,$data){
        
        $form_data = get_option($option, []);
        
        foreach($data as $key => $value){
            $form_data[$key] = $value;
        }
        
        update_option($option,$form_data);
    }
}

// BTCPay posts the new API key here from its own site. The URL is public and the
// admin's login cookie is usually not sent, so the proof is the one-time state
// created when the admin clicked "Generate API key".
add_action( 'template_redirect', function(){

    global $wp_query;
    if (!isset($wp_query->query_vars['crowdfunding-btcpay-settings-callback'])
        && !isset($_GET['crowdfunding-btcpay-settings-callback'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        return;
    }

    $settingsUrl = admin_url('admin.php?page=coinsnap-bitcoin-crowdfunding');

    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the one-time state is the token
    $state = isset($_GET['state']) ? sanitize_text_field(wp_unslash($_GET['state'])) : '';
    if (!Coinsnap_Bitcoin_Crowdfunding_Security::btcpay_consume_state($state)) {
        wp_safe_redirect($settingsUrl);
        exit;
    }

    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked by the state above
    $apiKey = isset($_POST['apiKey']) ? sanitize_text_field(wp_unslash($_POST['apiKey'])) : '';
    $options = (array) get_option('coinsnap_bitcoin_crowdfunding_options', []);
    $btcpayUrl = (string) ($options['btcpay_url'] ?? ''); // from settings, never from the request

    $permissions = Coinsnap_Bitcoin_Crowdfunding_Security::btcpay_key_permissions($btcpayUrl, $apiKey);
    if ($permissions === null) {
        wp_safe_redirect($settingsUrl);
        exit;
    }
    $storeId = Coinsnap_Bitcoin_Crowdfunding_Security::btcpay_key_store($permissions);
    if (!Coinsnap_Bitcoin_Crowdfunding_Security::btcpay_key_is_acceptable($permissions, $storeId)) {
        wp_safe_redirect($settingsUrl);
        exit;
    }

    coinsnap_settings_update('coinsnap_bitcoin_crowdfunding_options', [
        'btcpay_api_key'  => $apiKey,
        'btcpay_store_id' => $storeId,
        'provider'        => 'btcpay',
    ]);
    // The callback has no admin session, so register the webhook here.
    Coinsnap_Bitcoin_Crowdfunding_Security::register_webhook();

    wp_safe_redirect($settingsUrl);
    exit;
});
