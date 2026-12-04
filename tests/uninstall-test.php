<?php
/**
 * Uninstall test, run inside a THROWAWAY WordPress with the plugin active:
 *   wp eval-file wp-content/plugins/coinsnap-bitcoin-crowdfunding/tests/uninstall-test.php
 *
 * Runs the plugin's uninstall.php (as WordPress does, with WP_UNINSTALL_PLUGIN defined) and checks that it removes
 * this plugin's data and nothing of other plugins (guide 6.4, ledger rows 3.6b, 5.13). Works on version 1.2.1 and
 * after the move to coinsnap-core: what only exists after the move (coinsnap-core's payment table, amount records,
 * webhook record, log folder) is checked where it exists. Settings, the webhook record and the tables are put back
 * at the end, so the site keeps working for the next test.
 */
// Run from the command line only (php or wp eval-file); a request over HTTP stops here.
if ( 'cli' !== PHP_SAPI ) {
	exit;
}
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$GLOBALS['u_pass'] = 0;
$GLOBALS['u_fail'] = 0;
function u_ok( string $name, bool $cond, string $detail = '' ): void {
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $name . ( $cond || '' === $detail ? '' : ' -- ' . $detail ) . "\n";
	$GLOBALS[ $cond ? 'u_pass' : 'u_fail' ]++;
}

global $wpdb;
$ledger = $wpdb->prefix . 'crowdfunding_payments';
$core   = $wpdb->prefix . 'coinsnap_crowdfunding_payments';
$table_exists = function ( string $t ) use ( $wpdb ): bool {
	return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) === $t;
};
$ours = array(
	'coinsnap_bitcoin_crowdfunding_options', 'coinsnap_bitcoin_crowdfunding_webhook_secrets', 'coinsnap_bitcoin_crowdfunding_webhook',
	'coinsnap_bitcoin_crowdfunding_db_version', 'coinsnap_bitcoin_crowdfunding_security_upgraded_at', 'coinsnap_bitcoin_crowdfunding_rates_last',
	// Since the move to coinsnap-core: markers of the update (absent on 1.2.1, so nothing to check there).
	'coinsnap_bitcoin_crowdfunding_webhook_move', 'coinsnap_bitcoin_crowdfunding_webhook_checked', 'coinsnap_bitcoin_crowdfunding_upgrade_cursor',
);
$saved = array();
foreach ( $ours as $o ) {
	$saved[ $o ] = get_option( $o, null );
}

// This plugin's data, as a site has it.
update_option( 'coinsnap_bitcoin_crowdfunding_rates_last', array( 'eur' => array( 'value' => 1 ) ), false );
set_transient( 'coinsnap_bitcoin_crowdfunding_rates', array( 'eur' => array( 'value' => 1 ) ), 600 );
set_transient( 'coinsnap_bitcoin_crowdfunding_rates_failed', 'ratesLoadingError', 60 );
set_transient( 'coinsnap_bitcoin_crowdfunding_btcpay_state', 'x', 600 );
$wpdb->insert( $ledger, array( 'payment_id' => 'uninstInv1', 'crowdfunding_id' => '1', 'amount' => 10, 'currency' => 'SATS', 'status' => 'pending' ) );
$own_record = 'coinsnap_core_inv_' . md5( 'coinsnap_bitcoin_crowdfunding_options|uninstInv1' );
$had_core   = $table_exists( $core );
if ( $had_core ) {
	$wpdb->insert( $core, array( 'source_id' => 1, 'transaction_id' => 'uninstInv1', 'customer_name' => '', 'customer_email' => '', 'amount' => 10, 'currency' => 'SATS', 'payment_provider' => 'coinsnap', 'payment_invoice_id' => 'uninstInv1', 'payment_status' => 'unpaid' ) );
	update_option( $own_record, array( 'amount' => '10.00000000', 'currency' => 'SATS', 't' => time() ), false );
}
$log_dir = wp_upload_dir()['basedir'] . '/crowdfunding-logs';
$had_log = is_dir( $log_dir );

// Other plugins' data that must stay (another Coinsnap plugin on the same site, and core's shared option).
$other_record = 'coinsnap_core_inv_' . md5( 'bif_settings|otherInv1' );
update_option( 'coinsnap_bitcoin_donation_options', array( 'provider' => 'coinsnap' ) );
update_option( 'bif_settings', array( 'payment_provider' => 'coinsnap', 'coinsnap_store_id' => 'OTHER' ) );
update_option( 'coinsnapbif_webhook', array( 'coinsnap' => array( 'id' => 'o1', 'secret' => 'other-secret' ) ), false );
update_option( $other_record, array( 'amount' => '1.00000000', 'currency' => 'EUR', 't' => time() ), false );
update_option( 'coinsnap_webhook_secret', 'shared-legacy-secret' );
$records_since = get_option( 'coinsnap_core_records_since' );

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	define( 'WP_UNINSTALL_PLUGIN', 'coinsnap-bitcoin-crowdfunding/coinsnap-bitcoin-crowdfunding.php' );
}
include dirname( __DIR__ ) . '/uninstall.php';
wp_cache_flush();

u_ok( '[3.6b] the donation table {prefix}crowdfunding_payments is dropped', ! $table_exists( $ledger ) );
$left = array_filter( $ours, function ( $o ) {
	return false !== get_option( $o );
} );
u_ok( '[3.6b, 5.13] this plugin\'s options are deleted (settings, webhook secret/record, versions, rates)', array() === $left, implode( ', ', $left ) );
u_ok( '[5.13] the rate transients and the BTCPay state are deleted',
	false === get_transient( 'coinsnap_bitcoin_crowdfunding_rates' ) && false === get_transient( 'coinsnap_bitcoin_crowdfunding_rates_failed' ) && false === get_transient( 'coinsnap_bitcoin_crowdfunding_btcpay_state' ) );
u_ok( '[3.6b, 6.4] other Coinsnap plugins\' options stay (Donation, Invoice Form settings and webhook record)',
	is_array( get_option( 'coinsnap_bitcoin_donation_options' ) ) && is_array( get_option( 'bif_settings' ) ) && is_array( get_option( 'coinsnapbif_webhook' ) ) );
u_ok( '[3.6b, 6.4] another plugin\'s coinsnap-core amount record stays', is_array( get_option( $other_record ) ) );
u_ok( '[3.1d, 6.4] the shared option coinsnap_webhook_secret is not touched', 'shared-legacy-secret' === get_option( 'coinsnap_webhook_secret' ) );
u_ok( '[3.6b] coinsnap-core\'s site-wide option coinsnap_core_records_since is not touched', get_option( 'coinsnap_core_records_since' ) === $records_since );
if ( $had_core ) {
	u_ok( '[core 1.3.0 delete_all] this plugin\'s coinsnap-core payment table is dropped', ! $table_exists( $core ) );
	u_ok( '[core 1.3.0 delete_all] this plugin\'s coinsnap-core amount records are deleted', false === get_option( $own_record ) );
	u_ok( '[core 1.3.0 delete_all] the record index of this plugin is deleted', false === get_option( 'coinsnap_core_inv_index_' . md5( 'coinsnap_bitcoin_crowdfunding_options' ) ) );
}
if ( $had_log ) {
	u_ok( '[core 1.1.0 log files] the log folder uploads/crowdfunding-logs is deleted', ! is_dir( $log_dir ) );
}

// Put the site back for the next test.
delete_option( 'coinsnap_bitcoin_donation_options' );
delete_option( 'bif_settings' );
delete_option( 'coinsnapbif_webhook' );
delete_option( $other_record );
delete_option( 'coinsnap_webhook_secret' );
foreach ( $saved as $o => $v ) {
	if ( null !== $v ) {
		update_option( $o, $v, 'coinsnap_bitcoin_crowdfunding_options' === $o );
	}
}
delete_option( 'coinsnap_bitcoin_crowdfunding_db_version' ); // the table function below writes '2' only when it is missing
coinsnap_bitcoin_crowdfunding_create_crowdfunding_payments_table();
if ( $had_core && class_exists( '\\CoinsnapCore\\Database\\PaymentTable' ) && function_exists( 'coinsnap_bitcoin_crowdfunding_core' ) ) {
	\CoinsnapCore\Database\PaymentTable::activate( coinsnap_bitcoin_crowdfunding_core() );
}
foreach ( $saved as $o => $v ) {
	if ( null !== $v && 'coinsnap_bitcoin_crowdfunding_db_version' === $o ) {
		update_option( $o, $v, false );
	}
}
u_ok( 'setup: the tables are back for the next test', $table_exists( $ledger ) && ( ! $had_core || $table_exists( $core ) ) );

echo "\n" . $GLOBALS['u_pass'] . ' passed, ' . $GLOBALS['u_fail'] . " failed\n";
if ( $GLOBALS['u_fail'] ) {
	exit( 1 );
}
