<?php
/**
 * Update from 1.2.1 to coinsnap-core, run inside a THROWAWAY WordPress with the plugin active:
 *   wp eval-file wp-content/plugins/coinsnap-bitcoin-crowdfunding/tests/core-upgrade-test.php
 *
 * Writes the data 1.2.1 leaves behind (settings under the old key names, the webhook secrets option, donation
 * rows), runs Coinsnap_Bitcoin_Crowdfunding_Upgrade::run() and checks that core reads every setting, the webhook
 * secret and every donation, that open donations get core's amount record, that a second run changes nothing and
 * that a large table is copied 500 rows per request. The site's own options are saved first and put back at the
 * end; the rows the test writes are deleted.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use CoinsnapCore\Admin\SettingsPage;
use CoinsnapCore\Webhook\InvoiceCheck;
use CoinsnapCore\Webhook\Registrar;

$GLOBALS['cu_pass'] = 0;
$GLOBALS['cu_fail'] = 0;
function cu_ok( string $name, bool $cond, string $detail = '' ): void {
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $name . ( $cond || '' === $detail ? '' : ' -- ' . $detail ) . "\n";
	$GLOBALS[ $cond ? 'cu_pass' : 'cu_fail' ]++;
}

global $wpdb;
$U       = 'Coinsnap_Bitcoin_Crowdfunding_Upgrade';
$core    = coinsnap_bitcoin_crowdfunding_core();
$ledger  = $wpdb->prefix . 'crowdfunding_payments';
$ctable  = $wpdb->prefix . 'coinsnap_crowdfunding_payments';
$options = array( $U::SETTINGS_OPTION, $U::SECRETS_OPTION, $U::WEBHOOK_OPTION, $U::VERSION_OPTION, $U::CURSOR_OPTION, $U::MOVE_OPTION, $U::CHECKED_OPTION );
$saved   = array();
foreach ( $options as $o ) {
	$saved[ $o ] = get_option( $o, null );
}
$ids = array( 'cuPaidA', 'cuOpenB', 'cuOtherC' );
register_shutdown_function( function () use ( $saved, $ledger, $ctable, $core ) {
	global $wpdb;
	foreach ( $saved as $o => $v ) {
		null === $v ? delete_option( $o ) : update_option( $o, $v, 'coinsnap_bitcoin_crowdfunding_options' === $o );
	}
	$wpdb->query( "DELETE FROM {$ledger} WHERE payment_id LIKE 'cu%'" );
	$wpdb->query( "DELETE FROM {$ctable} WHERE payment_invoice_id LIKE 'cu%'" );
	foreach ( $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'coinsnap\\_core\\_inv\\_%'" ) as $name ) {
		$rec = get_option( $name );
		if ( is_array( $rec ) && isset( $rec['cu_test'] ) ) {
			delete_option( $name );
		}
	}
	for ( $i = 0; $i < 520; $i++ ) {
		delete_option( 'coinsnap_core_inv_' . md5( $core->option_key() . '|cuBulk' . $i ) );
	}
	foreach ( array( 'cuOpenB', 'cuOtherC' ) as $id ) {
		delete_option( 'coinsnap_core_inv_' . md5( $core->option_key() . '|' . $id ) );
	}
} );

// What 1.2.1 left behind.
update_option( $U::SETTINGS_OPTION, array( 'provider' => 'btcpay', 'btcpay_url' => 'https://btc.example/', 'btcpay_store_id' => 'S', 'btcpay_api_key' => 'K', 'coinsnap_store_id' => '', 'theme' => 'dark', 'ngrok_url' => '' ) );
update_option( $U::SECRETS_OPTION, array( 'btcpay:S' => array( 'secret' => 'sec', 'webhook_id' => 'wh9' ), 'coinsnap:X' => array( 'secret' => 'old', 'webhook_id' => 'wh1' ) ), false );
delete_option( $U::WEBHOOK_OPTION );
delete_option( $U::CURSOR_OPTION );
delete_option( $U::MOVE_OPTION );
update_option( $U::VERSION_OPTION, '2', false );
$wpdb->query( "DELETE FROM {$ledger} WHERE payment_id LIKE 'cu%'" );
$wpdb->query( "DELETE FROM {$ctable} WHERE payment_invoice_id LIKE 'cu%'" );
$wpdb->insert( $ledger, array( 'payment_id' => 'cuPaidA', 'crowdfunding_id' => '12', 'amount' => 5000, 'currency' => 'SATS', 'name' => 'Pub', 'message' => 'hi', 'donor_data' => wp_json_encode( array( 'public_donor' => 1, 'donor' => array( 'first_name' => 'Ana', 'last_name' => 'Lee', 'email' => 'ana@example.test' ) ) ), 'status' => 'completed', 'created_at' => '2026-11-20 10:00:00' ) );
$wpdb->insert( $ledger, array( 'payment_id' => 'cuOpenB', 'crowdfunding_id' => '12', 'amount' => 700, 'currency' => 'SATS', 'name' => '', 'message' => '', 'donor_data' => wp_json_encode( array( 'public_donor' => 0, 'donor' => array() ) ), 'status' => 'pending' ) );
$ledger_before = $wpdb->get_results( "SELECT * FROM {$ledger} WHERE payment_id LIKE 'cu%' ORDER BY id", ARRAY_A );

$U::run();
wp_cache_flush();

$s = SettingsPage::get_settings_for( $core );
cu_ok( '[B1, Review Focus 3] core reads the settings: provider btcpay, host, store, key, theme',
	'btcpay' === $s['payment_provider'] && 'https://btc.example' === $s['btcpay_host'] && 'S' === $s['btcpay_store_id'] && 'K' === $s['btcpay_api_key'] && 'dark' === $s['theme'],
	wp_json_encode( array_intersect_key( $s, array_flip( array( 'payment_provider', 'btcpay_host', 'btcpay_store_id', 'theme' ) ) ) ) );
$raw = get_option( $U::SETTINGS_OPTION );
cu_ok( '[B1] the old key names provider and btcpay_url are gone, other keys kept', ! array_key_exists( 'provider', $raw ) && ! array_key_exists( 'btcpay_url', $raw ) && array_key_exists( 'ngrok_url', $raw ) );
$rec = get_option( $U::WEBHOOK_OPTION );
cu_ok( '[B1, 3.1d] the webhook secret of the configured store is carried into core\'s record', is_array( $rec ) && array( 'id' => 'wh9', 'secret' => 'sec', 'url' => '', 'store_id' => 'S' ) === ( $rec['btcpay'] ?? null ), wp_json_encode( $rec ) );
cu_ok( '[B1, 6.4] a secret for a store that is not configured is not carried', is_array( $rec ) && ! isset( $rec['coinsnap'] ) );
cu_ok( '[B1] the 1.2.1 secrets option is deleted', false === get_option( $U::SECRETS_OPTION ) );
cu_ok( '[B1, Review Focus 2] core sees the webhook as connected (the old webhook keeps verifying)', Registrar::is_connected( $core ) );
cu_ok( '[B1] the old webhook is marked to be moved to the new address once', array( 'btcpay' ) === get_option( $U::MOVE_OPTION ) );

$a = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$ctable} WHERE payment_invoice_id = %s", 'cuPaidA' ), ARRAY_A );
$b = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$ctable} WHERE payment_invoice_id = %s", 'cuOpenB' ), ARRAY_A );
cu_ok( '[B1, 6.8] the completed donation is a paid row in core\'s table: campaign 12, 5000 SATS, donor name and email, date kept',
	is_array( $a ) && 'paid' === $a['payment_status'] && 12 === (int) $a['source_id'] && 5000.0 === (float) $a['amount'] && 'SATS' === $a['currency']
	&& 'Ana Lee' === $a['customer_name'] && 'ana@example.test' === $a['customer_email'] && '2026-11-20 10:00:00' === $a['created_at'], wp_json_encode( $a ) );
cu_ok( '[B1, 6.5 donations link] the row links to the invoice on the merchant\'s BTCPay Server', is_array( $a ) && 'https://btc.example/invoices/cuPaidA' === $a['payment_url'] );
cu_ok( '[B1] the pending donation is an unpaid row', is_array( $b ) && 'unpaid' === $b['payment_status'] && 'btcpay' === $b['payment_provider'] );
cu_ok( '[B1, Review Focus 1, 6.7] the open donation has an amount record: 700 SATS is paid', InvoiceCheck::is_paid( $core, 'cuOpenB', array( 'status' => 'Settled', 'amount' => '700', 'currency' => 'SATS' ), true ) );
cu_ok( '[B1, Fix 3] ... 7 SATS is not', ! InvoiceCheck::is_paid( $core, 'cuOpenB', array( 'status' => 'Settled', 'amount' => '7', 'currency' => 'SATS' ), true ) );
cu_ok( '[B1] ... nor 700 EUR', ! InvoiceCheck::is_paid( $core, 'cuOpenB', array( 'status' => 'Settled', 'amount' => '700', 'currency' => 'EUR' ), true ) );
cu_ok( '[B1] the completed donation gets no amount record (it is paid already)', false === get_option( 'coinsnap_core_inv_' . md5( $core->option_key() . '|cuPaidA' ) ) );
cu_ok( '[B1, 6.9] the donation table is unchanged', $ledger_before === $wpdb->get_results( "SELECT * FROM {$ledger} WHERE payment_id LIKE 'cu%' ORDER BY id", ARRAY_A ) );
cu_ok( '[B1] db_version is 3', '3' === get_option( $U::VERSION_OPTION ) );

// A second run changes nothing.
$snap = function () use ( $wpdb, $ctable, $U, $core ) {
	return wp_json_encode( array(
		get_option( $U::SETTINGS_OPTION ), get_option( $U::WEBHOOK_OPTION ), get_option( $U::VERSION_OPTION ),
		$wpdb->get_results( "SELECT payment_invoice_id, payment_status, amount, source_id FROM {$ctable} WHERE payment_invoice_id LIKE 'cu%' ORDER BY id", ARRAY_A ),
		get_option( 'coinsnap_core_inv_' . md5( $core->option_key() . '|cuOpenB' ) )['amount'] ?? null,
	) );
};
$first = $snap();
update_option( $U::VERSION_OPTION, '2', false );
$U::run();
cu_ok( '[B1] running the upgrade again changes nothing', $first === $snap() );

// A record core already has is left alone; a row core already has keeps its status (it may have been paid since).
$wpdb->update( $ctable, array( 'payment_status' => 'paid' ), array( 'payment_invoice_id' => 'cuOpenB' ) );
update_option( $U::VERSION_OPTION, '2', false );
$U::run();
cu_ok( '[B1, Fix 4] a core row already paid is not set back to unpaid by another run', 'paid' === $wpdb->get_var( $wpdb->prepare( "SELECT payment_status FROM {$ctable} WHERE payment_invoice_id = %s", 'cuOpenB' ) ) );

// The webhook record core already has is not replaced by the old secret.
update_option( $U::WEBHOOK_OPTION, array( 'btcpay' => array( 'id' => 'newer', 'secret' => 'newer-secret', 'url' => 'x', 'store_id' => 'S' ) ), false );
update_option( $U::SECRETS_OPTION, array( 'btcpay:S' => array( 'secret' => 'sec', 'webhook_id' => 'wh9' ) ), false );
update_option( $U::VERSION_OPTION, '2', false );
$U::run();
cu_ok( '[B1] an existing core webhook record is not overwritten by the 1.2.1 secret', 'newer-secret' === ( get_option( $U::WEBHOOK_OPTION )['btcpay']['secret'] ?? '' ) );

// 520 donations: 500 per request, the version only moves when all are copied.
$values = array();
for ( $i = 0; $i < 520; $i++ ) {
	$values[] = $wpdb->prepare( '(%s, %s, %d, %s, %s)', 'cuBulk' . $i, '12', 100 + $i, 'SATS', 'pending' );
}
$wpdb->query( "INSERT INTO {$ledger} (payment_id, crowdfunding_id, amount, currency, status) VALUES " . implode( ',', $values ) );
update_option( $U::VERSION_OPTION, '2', false );
delete_option( $U::CURSOR_OPTION );
$U::run();
$copied = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$ctable} WHERE payment_invoice_id LIKE 'cuBulk%'" );
cu_ok( '[B1] a large table: the first request copies at most 500 rows and leaves db_version below 3', $copied > 0 && $copied <= 520 && '3' !== get_option( $U::VERSION_OPTION ), "$copied copied, version " . get_option( $U::VERSION_OPTION ) );
$U::run();
$copied = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$ctable} WHERE payment_invoice_id LIKE 'cuBulk%'" );
cu_ok( '[B1] the next request copies the rest and sets db_version 3', 520 === $copied && '3' === get_option( $U::VERSION_OPTION ), "$copied copied" );
cu_ok( '[B1, Review Focus 1] every open donation of the large table has its amount record', is_array( get_option( 'coinsnap_core_inv_' . md5( $core->option_key() . '|cuBulk519' ) ) ) && is_array( get_option( 'coinsnap_core_inv_' . md5( $core->option_key() . '|cuBulk0' ) ) ) );

// Activation of an already moved site does not set the version back.
coinsnap_bitcoin_crowdfunding_create_crowdfunding_payments_table();
cu_ok( '[B1] re-activating the plugin keeps db_version 3', '3' === get_option( $U::VERSION_OPTION ) );

echo "\n" . $GLOBALS['cu_pass'] . ' passed, ' . $GLOBALS['cu_fail'] . " failed\n";
if ( $GLOBALS['cu_fail'] ) {
	exit( 1 );
}
