<?php
if (!defined('ABSPATH')){ exit; }
if (!defined('WP_UNINSTALL_PLUGIN')) { exit; }

// Remove only what this plugin created: its tables, options and transients, its coinsnap-core amount records and
// log folder. Never a name another Coinsnap plugin may use, such as the shared coinsnap_webhook_secret (6.4) or
// coinsnap-core's site-wide coinsnap_core_records_since. Campaigns and donor posts are content and stay.
global $wpdb;

$coinsnap_bitcoin_crowdfunding_option_key = 'coinsnap_bitcoin_crowdfunding_options';
$coinsnap_bitcoin_crowdfunding_ledger     = $wpdb->prefix . 'crowdfunding_payments';
$coinsnap_bitcoin_crowdfunding_core_table = $wpdb->prefix . 'coinsnap_crowdfunding_payments';

// coinsnap-core's amount records of this plugin's invoices. uninstall.php runs on whatever core copy the site runs
// (possibly another plugin's older one), so the records are also deleted by name: they are keyed by this plugin's
// option name, so no other plugin's record is touched.
require_once __DIR__ . '/vendor/coinsnap/coinsnap-core/coinsnap-core.php';
if (function_exists('coinsnap_core_usable') && coinsnap_core_usable()
    && method_exists('\CoinsnapCore\Webhook\InvoiceCheck', 'delete_all')) {
    \CoinsnapCore\Webhook\InvoiceCheck::delete_all(new \CoinsnapCore\PluginInstance([
        'option_key'   => $coinsnap_bitcoin_crowdfunding_option_key,
        'table_suffix' => 'coinsnap_crowdfunding_payments',
    ]));
}
$coinsnap_bitcoin_crowdfunding_ids = [];
foreach ([[$coinsnap_bitcoin_crowdfunding_core_table, 'payment_invoice_id'], [$coinsnap_bitcoin_crowdfunding_ledger, 'payment_id']] as $coinsnap_bitcoin_crowdfunding_t) {
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $coinsnap_bitcoin_crowdfunding_t[0])) === $coinsnap_bitcoin_crowdfunding_t[0]) {
        $coinsnap_bitcoin_crowdfunding_ids = array_merge($coinsnap_bitcoin_crowdfunding_ids, (array) $wpdb->get_col($wpdb->prepare('SELECT %i FROM %i', $coinsnap_bitcoin_crowdfunding_t[1], $coinsnap_bitcoin_crowdfunding_t[0])));
    }
}
foreach (array_unique($coinsnap_bitcoin_crowdfunding_ids) as $coinsnap_bitcoin_crowdfunding_id) {
    delete_option('coinsnap_core_inv_' . md5($coinsnap_bitcoin_crowdfunding_option_key . '|' . $coinsnap_bitcoin_crowdfunding_id));
}
delete_option('coinsnap_core_inv_index_' . md5($coinsnap_bitcoin_crowdfunding_option_key));
delete_option('coinsnap_core_inv_legacy_' . md5($coinsnap_bitcoin_crowdfunding_option_key));

$wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $coinsnap_bitcoin_crowdfunding_ledger));
$wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $coinsnap_bitcoin_crowdfunding_core_table));

foreach ([
    $coinsnap_bitcoin_crowdfunding_option_key,
    'coinsnap_bitcoin_crowdfunding_webhook_secrets', // 1.2.1
    'coinsnap_bitcoin_crowdfunding_webhook',
    'coinsnap_bitcoin_crowdfunding_webhook_move',
    'coinsnap_bitcoin_crowdfunding_webhook_move_error',
    'coinsnap_bitcoin_crowdfunding_upgrade_lock',
    'coinsnap_bitcoin_crowdfunding_webhook_checked',
    'coinsnap_bitcoin_crowdfunding_upgrade_cursor',
    'coinsnap_bitcoin_crowdfunding_db_version',
    'coinsnap_bitcoin_crowdfunding_security_upgraded_at',
    'coinsnap_bitcoin_crowdfunding_rates_last',
] as $coinsnap_bitcoin_crowdfunding_option) {
    delete_option($coinsnap_bitcoin_crowdfunding_option);
}
foreach ([
    'coinsnap_bitcoin_crowdfunding_btcpay_state',
    'coinsnap_bitcoin_crowdfunding_rates',
    'coinsnap_bitcoin_crowdfunding_rates_failed',
    'coinsnap_bitcoin_crowdfunding_webhook_error', // 1.2.1
    'coinsnap_bitcoin_crowdfunding_webhook_move_wait',
    // coinsnap-core's transients of this plugin (named after its menu slug).
    'coinsnap-bitcoin-crowdfunding_webhook_error',
    'coinsnap-bitcoin-crowdfunding_webhook_backoff',
    'coinsnap-bitcoin-crowdfunding_inv_purged',
] as $coinsnap_bitcoin_crowdfunding_transient) {
    delete_transient($coinsnap_bitcoin_crowdfunding_transient);
}

wp_clear_scheduled_hook('coinsnap_bitcoin_crowdfunding_purge');

// The log folder coinsnap-core wrote for this plugin (wp-content/uploads/crowdfunding-logs): only its own files.
$coinsnap_bitcoin_crowdfunding_logs = wp_upload_dir()['basedir'] . '/crowdfunding-logs';
if (is_dir($coinsnap_bitcoin_crowdfunding_logs) && !is_link($coinsnap_bitcoin_crowdfunding_logs)) {
    // No GLOB_BRACE: it does not exist on every system (musl-based PHP, e.g. Alpine).
    $coinsnap_bitcoin_crowdfunding_files = (array) glob($coinsnap_bitcoin_crowdfunding_logs . '/crowdfunding*.log*');
    foreach (['.htaccess', 'index.php', 'index.html'] as $coinsnap_bitcoin_crowdfunding_name) {
        $coinsnap_bitcoin_crowdfunding_files[] = $coinsnap_bitcoin_crowdfunding_logs . '/' . $coinsnap_bitcoin_crowdfunding_name;
    }
    foreach ($coinsnap_bitcoin_crowdfunding_files as $coinsnap_bitcoin_crowdfunding_file) {
        if (is_file($coinsnap_bitcoin_crowdfunding_file)) {
            wp_delete_file($coinsnap_bitcoin_crowdfunding_file);
        }
    }
    // Not recursive: the folder is left when it still holds other files.
    require_once ABSPATH . 'wp-admin/includes/file.php';
    if (WP_Filesystem() && isset($GLOBALS['wp_filesystem'])) {
        $GLOBALS['wp_filesystem']->rmdir($coinsnap_bitcoin_crowdfunding_logs);
    }
}
