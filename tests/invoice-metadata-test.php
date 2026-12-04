<?php
/**
 * Invoice orderId/metadata test, run inside a throwaway WordPress with the plugin active:
 *   wp eval-file wp-content/plugins/coinsnap-bitcoin-crowdfunding/tests/invoice-metadata-test.php
 *
 * For Coinsnap and BTCPay Server: starts a crowdfunding donation through the REST
 * route, captures the
 * create-invoice request (orderId, metadata), then sends a signed Settled webhook and checks the
 * donation is counted once. The API is faked with pre_http_request; nothing leaves the site.
 * The plugin's settings and webhook secrets are replaced through pre_option filters only (never
 * written), and everything the test creates is deleted at the end.
 */
// Run from the command line only (php or wp eval-file); a request over HTTP stops here.
if ( 'cli' !== PHP_SAPI ) {
	exit;
}
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$GLOBALS['t_fail']     = 0;
$GLOBALS['t_sent']     = null;
$GLOBALS['t_invoices'] = array();
$GLOBALS['t_provider'] = 'coinsnap';
$GLOBALS['t_created']  = array( 'posts' => array(), 'invoices' => array() );
function t_ok( $name, $cond ) {
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $name . "\n";
	$GLOBALS['t_fail'] += $cond ? 0 : 1;
}
function t_resp( $code, $body ) {
	return array( 'response' => array( 'code' => $code, 'message' => '' ), 'body' => wp_json_encode( $body ), 'headers' => new WpOrg\Requests\Utility\CaseInsensitiveDictionary( array() ), 'cookies' => array() );
}

// Fake API: rates, BTCPay payment methods, create invoice, get invoice.
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	$method = strtoupper( $args['method'] ?? 'GET' );
	if ( false !== strpos( $url, 'api.coingecko.com' ) ) {
		return t_resp( 200, array( 'rates' => array( 'btc' => array( 'value' => 1 ), 'eur' => array( 'value' => 50000 ), 'sats' => array( 'value' => 100000000 ) ) ) );
	}
	if ( preg_match( '#/payment-methods$#', $url ) && false === strpos( $url, '/invoices/' ) ) {
		return t_resp( 200, array( array( 'enabled' => true, 'paymentMethodId' => 'BTC-LN' ) ) );
	}
	if ( 'POST' === $method && preg_match( '#/stores/[^/]+/invoices$#', $url ) ) {
		$body              = json_decode( $args['body'], true );
		$GLOBALS['t_sent'] = $body;
		$id                = 'inv' . wp_generate_password( 12, false, false );
		$meta              = $body['metadata'] ?? array();
		if ( 0 !== strpos( $url, 'https://btc.test' ) ) {
			$meta['orderId'] = $body['orderId'] ?? 'CS-20261119-0001'; // Coinsnap copies the top-level orderId into metadata.
		}
		// Coinsnap also reports the amount in the invoice currency (invoiceAmount), as its API does.
		$GLOBALS['t_invoices'][ $id ] = array( 'id' => $id, 'status' => 'New', 'additionalStatus' => 'None', 'amount' => (string) $body['amount'], 'invoiceAmount' => $body['amount'], 'currency' => $body['currency'], 'metadata' => $meta, 'createdAt' => time(), 'checkoutLink' => 'https://pay.test/i/' . $id );
		return t_resp( 200, $GLOBALS['t_invoices'][ $id ] );
	}
	if ( preg_match( '#/invoices/([A-Za-z0-9]+)/payment-methods$#', $url ) ) {
		return t_resp( 200, array() );
	}
	if ( 'GET' === $method && preg_match( '#/invoices/([A-Za-z0-9]+)$#', $url, $m ) && isset( $GLOBALS['t_invoices'][ $m[1] ] ) ) {
		return t_resp( 200, $GLOBALS['t_invoices'][ $m[1] ] );
	}
	return new WP_Error( 'http_request_failed', 'offline test' );
}, 10, 3 );

// Settings and webhook secret for this run only (coinsnap-core's key names and webhook record since the move to core).
add_filter( 'pre_option_coinsnap_bitcoin_crowdfunding_options', function () {
	return array(
		'payment_provider' => $GLOBALS['t_provider'], 'coinsnap_api_key' => 'test-key', 'coinsnap_store_id' => 'STORE1',
		'btcpay_host' => 'https://btc.test', 'btcpay_api_key' => 'test-key', 'btcpay_store_id' => 'STORE2',
	);
} );
add_filter( 'pre_option_coinsnap_bitcoin_crowdfunding_webhook', function () {
	return array( 'coinsnap' => array( 'id' => 'wh', 'secret' => 'test-secret-coinsnap', 'url' => '', 'store_id' => 'STORE1' ), 'btcpay' => array( 'id' => 'wh', 'secret' => 'test-secret-btcpay', 'url' => '', 'store_id' => 'STORE2' ) );
} );

// Delete what the test made, whatever happens.
register_shutdown_function( function () {
	global $wpdb;
	foreach ( $GLOBALS['t_created']['invoices'] as $inv ) {
		$wpdb->delete( $wpdb->prefix . 'crowdfunding_payments', array( 'payment_id' => $inv ) );
		$wpdb->delete( $wpdb->prefix . 'coinsnap_crowdfunding_payments', array( 'payment_invoice_id' => $inv ) );
		delete_option( 'coinsnap_core_inv_' . md5( 'coinsnap_bitcoin_crowdfunding_options|' . $inv ) );
		foreach ( get_posts( array( 'post_type' => 'coinsnap-cf-donors', 'post_status' => 'any', 'meta_key' => '_coinsnap_bitcoin_crowdfunding_payment_id', 'meta_value' => $inv, 'fields' => 'ids' ) ) as $p ) {
			wp_delete_post( $p, true );
		}
	}
	foreach ( $GLOBALS['t_created']['posts'] as $p ) {
		wp_delete_post( $p, true );
	}
} );

global $wpdb;
$table = $wpdb->prefix . 'crowdfunding_payments';

$cf_id = wp_insert_post( array( 'post_type' => 'coinsnap-cfs', 'post_status' => 'publish', 'post_title' => 'Hackerspace\'s new roof' ) );
$GLOBALS['t_created']['posts'][] = $cf_id;
foreach ( array(
	'active' => '1', 'collect_donor_info' => '1', 'shoutout' => '1',
	'first_name_visibility' => 'optional', 'last_name_visibility' => 'optional', 'email_visibility' => 'optional',
	'address_visibility' => 'optional', 'custom_field_visibility' => 'optional', 'custom_field_name' => 'Company',
) as $k => $v ) {
	update_post_meta( $cf_id, '_coinsnap_bitcoin_crowdfunding_' . $k, $v );
}

foreach ( array( 'coinsnap', 'btcpay' ) as $provider ) {
	$GLOBALS['t_provider'] = $provider;
	$GLOBALS['t_sent'] = null;

	$req = new WP_REST_Request( 'POST', '/coinsnap-bitcoin-crowdfunding/v1/invoice' );
	$req->set_header( 'Content-Type', 'application/json' );
	$req->set_body( wp_json_encode( array(
		'crowdfunding_id' => $cf_id, 'amount' => 5000,
		'first_name' => 'Jane', 'last_name' => 'Doe', 'email' => 'jane@example.test',
		'street' => 'Main St', 'house_number' => '1', 'postal' => '1010', 'town' => 'Vienna', 'country' => 'Austria', 'custom' => 'ACME',
		'public_name' => 'Jane', 'public_message' => 'Go roof!',
	) ) );
	$res = rest_do_request( $req );
	$inv = (string) ( $res->get_data()['id'] ?? '' );
	if ( '' !== $inv ) {
		$GLOBALS['t_created']['invoices'][] = $inv;
	}
	t_ok( "$provider: invoice created", 200 === $res->get_status() && '' !== $inv );

	$sent = is_array( $GLOBALS['t_sent'] ) ? $GLOBALS['t_sent'] : array();
	$m    = $sent['metadata'] ?? array();
	// Coinsnap: top level and metadata, the same value. BTCPay (decision D4): metadata.orderId only, where BTCPay reads it.
	$order_id = 'btcpay' === $provider ? (string) ( $m['orderId'] ?? '' ) : (string) ( $sent['orderId'] ?? '' );
	t_ok( "$provider: orderId top level and in metadata", 1 === preg_match( '/^CRFN_[0-9a-f]{16}$/', $order_id ) && ( $m['orderId'] ?? '' ) === $order_id
		&& ( 'btcpay' === $provider ? ! isset( $sent['orderId'] ) : true ) );
	t_ok( "$provider: matching keys unchanged", (string) $cf_id === ( $m['crowdfunding_id'] ?? null ) && 'Bitcoin Crowdfunding' === ( $m['type'] ?? '' )
		&& 'Donated for Crowdfunding' === ( $m['orderNumber'] ?? '' ) && get_the_title( $cf_id ) === ( $m['crowdfundName'] ?? '' ) );
	t_ok( "$provider: item fields", 'Crowdfunding: Hackerspace\'s new roof' === ( $m['itemDesc'] ?? '' ) && "crowdfunding-$cf_id" === ( $m['itemCode'] ?? '' )
		&& (string) $cf_id === ( $m['campaignId'] ?? '' ) );
	$li = $m['lineItems'][0] ?? array();
	t_ok( "$provider: lineItems", 1 === count( $m['lineItems'] ?? array() ) && 5000 === ( $li['total'] ?? 0 ) && 'SATS' === ( $li['currency'] ?? '' ) && 1 === ( $li['quantity'] ?? 0 ) );
	t_ok( "$provider: donor fields", 'Jane Doe' === ( $m['customerName'] ?? '' ) && 'Jane Doe' === ( $m['buyerName'] ?? '' ) && 'jane@example.test' === ( $m['buyerEmail'] ?? '' )
		&& 'Main St 1' === ( $m['buyerAddress1'] ?? '' ) && '1010' === ( $m['buyerZip'] ?? '' ) && 'Vienna' === ( $m['buyerCity'] ?? '' )
		&& 'Austria' === ( $m['buyerCountry'] ?? '' ) && array( 'Company' => 'ACME' ) === ( $m['formFields'] ?? null )
		&& 'Go roof!' === ( $m['buyerMessage'] ?? '' ) && 'Jane' === ( $m['shoutoutName'] ?? '' ) );
	// BTCPay (decision D4): the buyer's email is metadata.buyerEmail (checked above), BTCPay has no top-level field.
	t_ok( "$provider: top-level buyerEmail", 'btcpay' === $provider ? ( 'jane@example.test' === ( $m['buyerEmail'] ?? '' ) && ! isset( $sent['buyerEmail'] ) ) : 'jane@example.test' === ( $sent['buyerEmail'] ?? '' ) );
	t_ok( "$provider: platform fields", 'wordpress' === ( $m['platform'] ?? '' ) && COINSNAP_BITCOIN_CROWDFUNDING_VERSION === ( $m['pluginVersion'] ?? '' ) && '' !== ( $m['language'] ?? '' ) );
	t_ok( "$provider: no empty values, no secrets", array() === array_filter( $m, function ( $v ) { return '' === $v || null === $v; } ) && false === strpos( wp_json_encode( $sent ), 'test-key' ) );
	// BTCPay (decision D4): the same amount as a decimal string, the type BTCPay documents.
	t_ok( "$provider: amount 5000 SATS", ( 'btcpay' === $provider ? '5000' : 5000 ) === ( $sent['amount'] ?? 0 ) && 'SATS' === ( $sent['currency'] ?? '' ) );

	// Settled webhook, signed with this plugin's secret: matched by invoice ID and metadata.crowdfunding_id.
	$GLOBALS['t_invoices'][ $inv ]['status'] = 'Settled';
	$body = wp_json_encode( array( 'invoiceId' => $inv, 'type' => 'btcpay' === $provider ? 'InvoiceSettled' : 'Settled' ) );
	$wh   = new WP_REST_Request( 'POST', '/coinsnap-bitcoin-crowdfunding/v1/webhook' );
	$wh->set_body( $body );
	if ( 'btcpay' === $provider ) {
		$wh->set_header( 'BTCPay-Sig', 'sha256=' . hash_hmac( 'sha256', $body, 'test-secret-btcpay' ) );
	} else {
		$ts = time();
		$wh->set_header( 'X-Coinsnap-Signature', 't=' . $ts . ',v1=' . hash_hmac( 'sha256', $ts . '.' . $body, 'test-secret-coinsnap' ) );
	}
	$whr    = rest_do_request( $wh );
	$status = $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$table} WHERE payment_id = %s", $inv ) );
	$posts  = get_posts( array( 'post_type' => 'coinsnap-cf-donors', 'post_status' => 'any', 'meta_key' => '_coinsnap_bitcoin_crowdfunding_payment_id', 'meta_value' => $inv, 'fields' => 'ids' ) );
	t_ok( "$provider: signed Settled webhook counts the donation", 200 === $whr->get_status() && 'completed' === $status && 1 === count( $posts ) );
	$again = rest_do_request( $wh );
	$posts = get_posts( array( 'post_type' => 'coinsnap-cf-donors', 'post_status' => 'any', 'meta_key' => '_coinsnap_bitcoin_crowdfunding_payment_id', 'meta_value' => $inv, 'fields' => 'ids' ) );
	t_ok( "$provider: repeated webhook counts nothing twice", 200 === $again->get_status() && 1 === count( $posts ) );
}

echo $GLOBALS['t_fail'] ? $GLOBALS['t_fail'] . " failed\n" : "all passed\n";
if ( $GLOBALS['t_fail'] ) {
	exit( 1 );
}
