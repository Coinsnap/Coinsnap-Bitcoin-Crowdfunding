<?php
/**
 * Donations through coinsnap-core, run inside a throwaway WordPress with the plugin active:
 *   wp eval-file wp-content/plugins/coinsnap-bitcoin-crowdfunding/tests/invoice-through-core-test.php
 *
 * Through the public routes (POST coinsnap-bitcoin-crowdfunding/v1/invoice, the three webhook URLs, the status
 * check) with a fake Coinsnap and BTCPay Server (this file's pre_http_request filter, last priority): what is sent,
 * what the browser gets, the rows written (the donation table and core's table), the amount record, the payment
 * details core validates, and the payment checks of plugin and core side by side. Settings and the webhook record
 * are supplied through pre_option filters and never written. Everything the test creates is deleted at the end.
 */
// Run from the command line only (php or wp eval-file); a request over HTTP stops here.
if ( 'cli' !== PHP_SAPI ) {
	exit;
}
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$GLOBALS['ic_pass'] = 0;
$GLOBALS['ic_fail'] = 0;
function ic_ok( string $name, bool $cond, string $detail = '' ): void {
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $name . ( $cond || '' === $detail ? '' : ' -- ' . $detail ) . "\n";
	$GLOBALS[ $cond ? 'ic_pass' : 'ic_fail' ]++;
}

const IC_CS_KEY  = 'ic-key-coinsnap-3Kq';
const IC_BTC_KEY = 'ic-key-btcpay-8Wd';
$GLOBALS['ic_provider']   = 'coinsnap';
$GLOBALS['ic_configured'] = true;
add_filter( 'pre_option_coinsnap_bitcoin_crowdfunding_options', function () {
	if ( ! $GLOBALS['ic_configured'] ) {
		return array( 'payment_provider' => 'coinsnap' );
	}
	return array(
		'payment_provider' => $GLOBALS['ic_provider'], 'coinsnap_store_id' => 'ICSTORE', 'coinsnap_api_key' => IC_CS_KEY,
		'btcpay_host' => 'https://btcpay.ic.test', 'btcpay_store_id' => 'ICBTC', 'btcpay_api_key' => IC_BTC_KEY, 'log_level' => 'info',
	);
}, PHP_INT_MAX );
add_filter( 'pre_option_coinsnap_bitcoin_crowdfunding_webhook', function () {
	return array(
		'coinsnap' => array( 'id' => 'w1', 'secret' => 'ic-secret-cs', 'url' => '', 'store_id' => 'ICSTORE' ),
		'btcpay'   => array( 'id' => 'w2', 'secret' => 'ic-secret-btc', 'url' => '', 'store_id' => 'ICBTC' ),
	);
}, PHP_INT_MAX );

/* ----------------------------------------------------------------------------------------- fake API */
$GLOBALS['ic_inv']   = array();
$GLOBALS['ic_req']   = array();
$GLOBALS['ic_reply'] = null; // extra fields for the next create reply
$GLOBALS['ic_down']  = false;
function ic_resp( int $code, $body ): array {
	$h = new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( array( 'content-type' => 'application/json' ) );
	return array( 'headers' => $h, 'body' => null === $body ? '' : wp_json_encode( $body ), 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array(), 'filename' => null );
}
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	$method = strtoupper( (string) ( $args['method'] ?? 'GET' ) );
	$host   = (string) wp_parse_url( $url, PHP_URL_HOST );
	$path   = (string) wp_parse_url( $url, PHP_URL_PATH );
	$body   = json_decode( (string) ( $args['body'] ?? '' ), true );
	$GLOBALS['ic_req'][] = array( 'method' => $method, 'host' => $host, 'path' => $path, 'body' => $body );
	$btc = 'btcpay.ic.test' === $host;
	if ( ! $btc && 'app.coinsnap.io' !== $host ) {
		return new WP_Error( 'http_request_failed', 'invoice-through-core test: offline' );
	}
	if ( ! $btc && 0 === strpos( $path, '/api/stores/' ) ) {
		return ic_resp( 404, null );
	}
	$base = '/api/v1/stores/' . ( $btc ? 'ICBTC' : 'ICSTORE' );
	$rest = 0 === strpos( $path, $base ) ? substr( $path, strlen( $base ) ) : null;
	if ( null === $rest ) {
		return ic_resp( 401, array( 'message' => 'Unauthorized' ) );
	}
	if ( $btc && '/payment-methods' === $rest ) {
		return ic_resp( 200, array( array( 'paymentMethodId' => 'BTC-LN', 'enabled' => true ) ) );
	}
	if ( 'POST' === $method && '/invoices' === $rest ) {
		if ( is_array( $GLOBALS['ic_reply'] ) && isset( $GLOBALS['ic_reply']['__code'] ) ) {
			$r = $GLOBALS['ic_reply'];
			$GLOBALS['ic_reply'] = null;
			return ic_resp( $r['__code'], $r['__body'] );
		}
		$id  = 'ic' . wp_generate_password( 10, false, false );
		$inv = array( 'id' => $id, 'status' => 'New', 'additionalStatus' => 'None', 'currency' => $body['currency'] ?? '', 'metadata' => (array) ( $body['metadata'] ?? array() ), 'checkoutLink' => 'https://pay.ic.test/i/' . $id );
		if ( $btc ) {
			$inv += array( 'amount' => (string) ( $body['amount'] ?? '' ), 'createdTime' => time() );
		} else {
			$inv['metadata']['orderId'] = $body['orderId'] ?? '';
			$inv += array( 'amount' => (int) ( $body['amount'] ?? 0 ), 'invoiceAmount' => $body['amount'] ?? 0, 'createdAt' => time(), 'lightningInvoice' => 'lnbcic' . strtolower( $id ),
				'onchainAddress' => 'bc1qicaddress0001', 'bip21' => 'bitcoin:bc1qicaddress0001?amount=0.000021', 'qrCodes' => array( 'lightningQR' => 'data:image/png;base64,TE4=', 'bitcoinQR' => 'data:image/png;base64,QlRD' ) );
		}
		if ( is_array( $GLOBALS['ic_reply'] ) ) {
			$inv = array_replace_recursive( $inv, $GLOBALS['ic_reply'] );
			$GLOBALS['ic_reply'] = null;
		}
		$GLOBALS['ic_inv'][ $id ] = $inv;
		return ic_resp( 200, $inv );
	}
	if ( 'GET' === $method && preg_match( '#^/invoices/([A-Za-z0-9_-]+)/payment-methods$#', $rest, $m ) ) {
		return ic_resp( 200, array(
			array( 'paymentMethodId' => 'BTC-CHAIN', 'destination' => 'bcrt1qicbtcpay0001', 'paymentLink' => 'bitcoin:bcrt1qicbtcpay0001?amount=0.000021' ),
			array( 'paymentMethodId' => 'BTC-LN', 'paymentLink' => 'lightning:lnbcrtic' . strtolower( $m[1] ) ),
		) );
	}
	if ( 'GET' === $method && preg_match( '#^/invoices/([A-Za-z0-9_-]+)$#', $rest, $m ) ) {
		if ( $GLOBALS['ic_down'] ) {
			return ic_resp( 500, array( 'message' => 'down' ) );
		}
		return isset( $GLOBALS['ic_inv'][ $m[1] ] ) ? ic_resp( 200, $GLOBALS['ic_inv'][ $m[1] ] ) : ( $btc ? ic_resp( 404, null ) : ic_resp( 400, array( 'message' => 'Invoice not found' ) ) );
	}
	return ic_resp( 404, null );
}, PHP_INT_MAX, 3 );

/* ----------------------------------------------------------------------------------------- helpers */
global $wpdb;
$GLOBALS['ic_posts'] = array();
register_shutdown_function( function () {
	global $wpdb;
	foreach ( array_keys( $GLOBALS['ic_inv'] ) as $inv ) {
		$wpdb->delete( $wpdb->prefix . 'crowdfunding_payments', array( 'payment_id' => $inv ) );
		$wpdb->delete( $wpdb->prefix . 'coinsnap_crowdfunding_payments', array( 'payment_invoice_id' => $inv ) );
		delete_option( 'coinsnap_core_inv_' . md5( 'coinsnap_bitcoin_crowdfunding_options|' . $inv ) );
		delete_transient( 'coinsnap_bitcoin_crowdfunding_poll_' . md5( $inv ) );
		foreach ( get_posts( array( 'post_type' => 'coinsnap-cf-donors', 'post_status' => 'any', 'meta_key' => '_coinsnap_bitcoin_crowdfunding_payment_id', 'meta_value' => $inv, 'fields' => 'ids' ) ) as $p ) {
			wp_delete_post( $p, true );
		}
	}
	foreach ( $GLOBALS['ic_posts'] as $p ) {
		wp_delete_post( $p, true );
	}
} );
$cf = wp_insert_post( array( 'post_type' => 'coinsnap-cfs', 'post_status' => 'publish', 'post_title' => 'Core route test' ) );
$GLOBALS['ic_posts'][] = $cf;
foreach ( array( 'active' => '1', 'collect_donor_info' => '1', 'first_name_visibility' => 'optional', 'email_visibility' => 'optional', 'shoutout' => '1' ) as $k => $v ) {
	update_post_meta( $cf, '_coinsnap_bitcoin_crowdfunding_' . $k, $v );
}
function ic_donate( int $cf, int $sats ): array {
	$GLOBALS['ic_req'] = array();
	$req = new WP_REST_Request( 'POST', '/coinsnap-bitcoin-crowdfunding/v1/invoice' );
	$req->set_header( 'Content-Type', 'application/json' );
	$req->set_body( wp_json_encode( array( 'crowdfunding_id' => (string) $cf, 'amount' => $sats, 'first_name' => 'Ina', 'email' => 'ina@example.test', 'public_name' => 'Ina' ) ) );
	$res = rest_do_request( $req );
	return array( $res->get_status(), (array) $res->get_data() );
}
function ic_sent_create(): array {
	foreach ( $GLOBALS['ic_req'] as $r ) {
		if ( 'POST' === $r['method'] && preg_match( '#/invoices$#', $r['path'] ) ) {
			return (array) $r['body'];
		}
	}
	return array();
}
function ic_hook( string $path, string $provider, string $inv, string $secret ): int {
	$body = wp_json_encode( array( 'invoiceId' => $inv, 'type' => 'btcpay' === $provider ? 'InvoiceSettled' : 'Settled' ) );
	$req  = new WP_REST_Request( 'POST', '/coinsnap-bitcoin-crowdfunding/v1' . $path );
	$req->set_body( $body );
	if ( 'btcpay' === $provider ) {
		$req->set_header( 'BTCPay-Sig', 'sha256=' . hash_hmac( 'sha256', $body, $secret ) );
	} else {
		$ts = time();
		$req->set_header( 'X-Coinsnap-Signature', 't=' . $ts . ',v1=' . hash_hmac( 'sha256', $ts . '.' . $body, $secret ) );
	}
	return rest_do_request( $req )->get_status();
}
function ic_ledger( string $inv ): string {
	global $wpdb;
	return (string) $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$wpdb->prefix}crowdfunding_payments WHERE payment_id = %s", $inv ) );
}
function ic_core( string $inv ): ?array {
	global $wpdb;
	return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}coinsnap_crowdfunding_payments WHERE payment_invoice_id = %s", $inv ), ARRAY_A );
}
function ic_posts( string $inv ): int {
	return count( get_posts( array( 'post_type' => 'coinsnap-cf-donors', 'post_status' => 'any', 'meta_key' => '_coinsnap_bitcoin_crowdfunding_payment_id', 'meta_value' => $inv, 'fields' => 'ids' ) ) );
}
$core = coinsnap_bitcoin_crowdfunding_core();

/* ============================================================================================ invoices */
foreach ( array( 'coinsnap', 'btcpay' ) as $p ) {
	$GLOBALS['ic_provider'] = $p;
	list( $code, $data ) = ic_donate( $cf, 2100 );
	$inv  = (string) ( $data['id'] ?? '' );
	$sent = ic_sent_create();
	$m    = (array) ( $sent['metadata'] ?? array() );
	ic_ok( "[B2] $p: donation of 2100 sats: HTTP 200 with an invoice", 200 === $code && '' !== $inv, "HTTP $code" );
	ic_ok( "[B2, Review Focus 4, 6.2] $p: the provider is asked for 2100 SATS, not 100 times more or less", 'SATS' === ( $sent['currency'] ?? '' ) && '2100' === (string) ( $sent['amount'] ?? '' ) );
	ic_ok( "[B2, 4.1] $p: orderId CRFN_ + 16 hex in metadata (and at the top level on Coinsnap)", 1 === preg_match( '/^CRFN_[0-9a-f]{16}$/', (string) ( $m['orderId'] ?? '' ) ) && ( 'btcpay' === $p || ( $sent['orderId'] ?? '' ) === $m['orderId'] ) );
	ic_ok( "[B2, 3.3c] $p: metadata.crowdfunding_id is the campaign (string)", (string) $cf === ( $m['crowdfunding_id'] ?? null ) );
	ic_ok( "[B2, 4.15] $p: core's metadata.form_id is not sent (1.2.1 never sent it)", ! array_key_exists( 'form_id', $m ) );
	ic_ok( "[B2] $p: no API key in the request body or the answer", false === strpos( wp_json_encode( $sent ) . wp_json_encode( $data ), 'btcpay' === $p ? IC_BTC_KEY : IC_CS_KEY ) );
	$want = array( 'id', 'amount', 'checkoutLink', 'lightningInvoice', 'onchainAddress', 'bip21', 'qrCodes', 'paymentLink' );
	ic_ok( "[B2, 5.1] $p: the answer has exactly the keys of 1.2.1", $want === array_keys( $data ), implode( ',', array_keys( $data ) ) );
	ic_ok( "[B2, 5.1, 5.2] $p: checkout link, Lightning invoice and BIP21 from the provider",
		'https://pay.ic.test/i/' . $inv === $data['checkoutLink'] && 0 === strpos( (string) $data['lightningInvoice'], 'btcpay' === $p ? 'lnbcrtic' : 'lnbcic' ) && 0 === strpos( (string) $data['bip21'], 'bitcoin:' ) );
	if ( 'coinsnap' === $p ) {
		ic_ok( '[B2, 5.1] coinsnap: QR codes passed (bitcoinQR as bip21QR), no wallet link', 'data:image/png;base64,TE4=' === $data['qrCodes']['lightningQR'] && 'data:image/png;base64,QlRD' === $data['qrCodes']['bip21QR'] && '' === $data['paymentLink'] );
	} else {
		ic_ok( '[B2, 5.2] btcpay: wallet link and on-chain address from the invoice payment methods', 0 === strpos( (string) $data['paymentLink'], 'lightning:lnbcrtic' ) && 'bcrt1qicbtcpay0001' === $data['onchainAddress'] );
	}
	$row = ic_core( $inv );
	ic_ok( "[B2, 3.4a] $p: one donation row 'pending' and one core row 'unpaid' for the invoice",
		'pending' === ic_ledger( $inv ) && is_array( $row ) && 'unpaid' === $row['payment_status'] && (int) $cf === (int) $row['source_id'] && 2100.0 === (float) $row['amount'] && $p === $row['payment_provider'] && ( $m['orderId'] ?? '' ) === $row['invoice_number'] );
	ic_ok( "[B2, 6.7, 6.9] $p: core recorded the amount the invoice was made for (an option, not a transient)",
		\CoinsnapCore\Webhook\InvoiceCheck::is_paid( $core, $inv, 'btcpay' === $p ? array( 'status' => 'Settled', 'amount' => '2100', 'currency' => 'SATS' ) : array( 'status' => 'Settled', 'invoiceAmount' => 2100, 'currency' => 'SATS' ), 'btcpay' === $p ) );

	// The webhook at core's URL, then the old URL: counted once.
	$GLOBALS['ic_inv'][ $inv ]['status'] = 'Settled';
	$s1 = ic_hook( '/webhook/' . $p, $p, $inv, 'btcpay' === $p ? 'ic-secret-btc' : 'ic-secret-cs' );
	$s2 = ic_hook( '/webhook', $p, $inv, 'btcpay' === $p ? 'ic-secret-btc' : 'ic-secret-cs' );
	$row = ic_core( $inv );
	ic_ok( "[B3, 3.4b] $p: signed Settled webhook at /webhook/$p counts the donation, the same at the old /webhook changes nothing",
		200 === $s1 && 200 === $s2 && 'completed' === ic_ledger( $inv ) && 'paid' === $row['payment_status'] && 1 === ic_posts( $inv ), "HTTP $s1/$s2" );
	$s3 = ic_hook( '/webhook/' . ( 'btcpay' === $p ? 'coinsnap' : 'btcpay' ), 'btcpay' === $p ? 'coinsnap' : 'btcpay', $inv, 'btcpay' === $p ? 'ic-secret-cs' : 'ic-secret-btc' );
	ic_ok( "[B3] $p: the same invoice sent to the other provider's route counts nothing", in_array( $s3, array( 200, 503 ), true ) && 1 === ic_posts( $inv ), "HTTP $s3" );
}
$GLOBALS['ic_provider'] = 'coinsnap';

// [B3, Review Focus 2] The old URL works for both providers, by signature header.
foreach ( array( 'coinsnap', 'btcpay' ) as $p ) {
	$GLOBALS['ic_provider'] = $p;
	list( , $d ) = ic_donate( $cf, 3300 );
	$inv = (string) ( $d['id'] ?? '' );
	$GLOBALS['ic_inv'][ $inv ]['status'] = 'Settled';
	$st = ic_hook( '/webhook', $p, $inv, 'btcpay' === $p ? 'ic-secret-btc' : 'ic-secret-cs' );
	ic_ok( "[B3, Review Focus 2] $p: a signed webhook to the 1.2.1 URL /webhook counts the donation once", 200 === $st && 'completed' === ic_ledger( $inv ) && 1 === ic_posts( $inv ), "HTTP $st" );
}
$GLOBALS['ic_provider'] = 'coinsnap';

// [Fix 3] The two amount checks side by side (Coinsnap): the plugin compares the sats in `amount`, core the
// amount in the invoice currency (`invoiceAmount`). Either one wrong: not counted.
list( , $d ) = ic_donate( $cf, 4000 );
$inv = (string) $d['id'];
$GLOBALS['ic_inv'][ $inv ] = array_merge( $GLOBALS['ic_inv'][ $inv ], array( 'status' => 'Settled', 'amount' => 40, 'invoiceAmount' => 4000 ) );
ic_hook( '/webhook/coinsnap', 'coinsnap', $inv, 'ic-secret-cs' );
ic_ok( '[Fix 3, 3.3a] coinsnap: invoiceAmount right, amount (sats) wrong: not counted (the plugin\'s check of 1.2.1)', 'pending' === ic_ledger( $inv ) && 'unpaid' === ic_core( $inv )['payment_status'] );
$GLOBALS['ic_inv'][ $inv ] = array_merge( $GLOBALS['ic_inv'][ $inv ], array( 'amount' => 4000, 'invoiceAmount' => 40 ) );
ic_hook( '/webhook/coinsnap', 'coinsnap', $inv, 'ic-secret-cs' );
ic_ok( '[Fix 3, core 1.1.0 paid from the API] coinsnap: amount (sats) right, invoiceAmount wrong: not counted (core\'s check)', 'pending' === ic_ledger( $inv ) && 'unpaid' === ic_core( $inv )['payment_status'] );
$GLOBALS['ic_inv'][ $inv ]['invoiceAmount'] = 4000;
ic_hook( '/webhook/coinsnap', 'coinsnap', $inv, 'ic-secret-cs' );
ic_ok( '[Fix 3] coinsnap: both right: counted', 'completed' === ic_ledger( $inv ) && 1 === ic_posts( $inv ) );

// [B3, 3.2b] Status check while the API answers 500: still pending, nothing marked.
list( , $d ) = ic_donate( $cf, 4100 );
$inv = (string) $d['id'];
$GLOBALS['ic_inv'][ $inv ]['status'] = 'Settled';
$GLOBALS['ic_down'] = true;
delete_transient( 'coinsnap_bitcoin_crowdfunding_poll_' . md5( $inv ) );
$st = rest_do_request( new WP_REST_Request( 'GET', '/crowdfunding/v1/check-payment-status/' . $inv ) )->get_data()['status'] ?? '';
$GLOBALS['ic_down'] = false;
ic_ok( '[B2, 3.2b] status check while the API answers 500: pending, nothing marked', 'pending' === $st && 'pending' === ic_ledger( $inv ) && 'unpaid' === ic_core( $inv )['payment_status'] );
delete_transient( 'coinsnap_bitcoin_crowdfunding_poll_' . md5( $inv ) );
$st = rest_do_request( new WP_REST_Request( 'GET', '/crowdfunding/v1/check-payment-status/' . $inv ) )->get_data()['status'] ?? '';
ic_ok( '[B2, 5.16] status check once the API answers: completed, core row paid', 'completed' === $st && 'paid' === ic_core( $inv )['payment_status'] && 1 === ic_posts( $inv ) );

// [B2, 5.6] Refused invoice: the provider's reason, no rows.
$before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}crowdfunding_payments" ) . '/' . (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}coinsnap_crowdfunding_payments" );
$GLOBALS['ic_reply'] = array( '__code' => 422, '__body' => array( 'message' => 'Amount is below <i>the</i> minimum.' ) );
list( $code, $d ) = ic_donate( $cf, 5 );
$after = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}crowdfunding_payments" ) . '/' . (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}coinsnap_crowdfunding_payments" );
ic_ok( '[B2, 5.6] refused invoice: 400 with the provider\'s reason as text, no rows', 400 === $code && false !== strpos( (string) ( $d['message'] ?? '' ), 'Amount is below' ) && false === strpos( (string) ( $d['message'] ?? '' ), '<i>' ) && $before === $after, "HTTP $code $before -> $after" );

// [B2] Not configured: no request leaves the site, 503.
$GLOBALS['ic_configured'] = false;
list( $code ) = ic_donate( $cf, 2100 );
$GLOBALS['ic_configured'] = true;
ic_ok( '[B2] not configured: 503 and no request to any provider', 503 === $code && array() === $GLOBALS['ic_req'], "HTTP $code, " . count( $GLOBALS['ic_req'] ) . ' requests' );

// [B2, escape where printed] Payment details that are not of the expected form never reach the browser.
$GLOBALS['ic_reply'] = array( 'lightningInvoice' => 'lnbc"><script>alert(1)</script>', 'bip21' => 'javascript:alert(1)', 'qrCodes' => array( 'lightningQR' => 'javascript:alert(1)', 'bitcoinQR' => 'http://evil.example/qr.png' ), 'onchainAddress' => 'bc1q <b>x</b>' );
list( , $d ) = ic_donate( $cf, 2100 );
ic_ok( '[B2] details with markup or other schemes are dropped: the browser gets empty strings', '' === $d['lightningInvoice'] && '' === $d['bip21'] && '' === $d['onchainAddress'] && '' === $d['qrCodes']['lightningQR'] && '' === $d['qrCodes']['bip21QR'], wp_json_encode( $d ) );

// [B1, Review Focus 1] A donation the upgrade has not copied yet (no core row, no amount record): its webhook
// copies it and counts it once, with the amount of the donation row.
list( , $d ) = ic_donate( $cf, 4400 );
$inv = (string) $d['id'];
$wpdb->delete( $wpdb->prefix . 'coinsnap_crowdfunding_payments', array( 'payment_invoice_id' => $inv ) );
delete_option( 'coinsnap_core_inv_' . md5( 'coinsnap_bitcoin_crowdfunding_options|' . $inv ) );
$GLOBALS['ic_inv'][ $inv ] = array_merge( $GLOBALS['ic_inv'][ $inv ], array( 'status' => 'Settled', 'amount' => 44, 'invoiceAmount' => 44 ) );
ic_hook( '/webhook', 'coinsnap', $inv, 'ic-secret-cs' );
ic_ok( '[B1, Review Focus 1] a donation not yet copied by the upgrade: its webhook for a wrong amount counts nothing', 'pending' === ic_ledger( $inv ) && is_array( ic_core( $inv ) ) && 'unpaid' === ic_core( $inv )['payment_status'] );
$GLOBALS['ic_inv'][ $inv ] = array_merge( $GLOBALS['ic_inv'][ $inv ], array( 'amount' => 4400, 'invoiceAmount' => 4400 ) );
ic_hook( '/webhook', 'coinsnap', $inv, 'ic-secret-cs' );
ic_hook( '/webhook', 'coinsnap', $inv, 'ic-secret-cs' );
ic_ok( '[B1, Review Focus 1] ... and for the right amount counts it once', 'completed' === ic_ledger( $inv ) && 'paid' === ic_core( $inv )['payment_status'] && 1 === ic_posts( $inv ) );

// [6.8] A core row the merchant marked refunded is not counted by a late webhook.
list( , $d ) = ic_donate( $cf, 4500 );
$inv = (string) $d['id'];
$wpdb->update( $wpdb->prefix . 'coinsnap_crowdfunding_payments', array( 'payment_status' => 'refunded' ), array( 'payment_invoice_id' => $inv ) );
$GLOBALS['ic_inv'][ $inv ]['status'] = 'Settled';
ic_hook( '/webhook/coinsnap', 'coinsnap', $inv, 'ic-secret-cs' );
ic_ok( '[6.8] a refunded row stays refunded and the donation is not counted', 'pending' === ic_ledger( $inv ) && 'refunded' === ic_core( $inv )['payment_status'] && 0 === ic_posts( $inv ) );
delete_transient( 'coinsnap_bitcoin_crowdfunding_poll_' . md5( $inv ) );
$st = rest_do_request( new WP_REST_Request( 'GET', '/crowdfunding/v1/check-payment-status/' . $inv ) )->get_data()['status'] ?? '';
ic_ok( '[M9, 6.6] the status check for that refunded donation answers pending, not completed (1.2.1 answered completed only for a completed donation)', 'pending' === $st && 'refunded' === ic_core( $inv )['payment_status'], "status $st" );

echo "\n" . $GLOBALS['ic_pass'] . ' passed, ' . $GLOBALS['ic_fail'] . " failed\n";
if ( $GLOBALS['ic_fail'] ) {
	exit( 1 );
}
