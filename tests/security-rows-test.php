<?php
/**
 * Security rows of the parity ledger that had no test, run inside a throwaway WordPress with the plugin active:
 *   wp eval-file wp-content/plugins/coinsnap-bitcoin-crowdfunding/tests/security-rows-test.php
 *
 * Drives the plugin only through its public surface: the REST routes POST coinsnap-bitcoin-crowdfunding/v1/invoice,
 * POST coinsnap-bitcoin-crowdfunding/v1/webhook (the URL every webhook of version 1.2.1 points to) and
 * GET crowdfunding/v1/check-payment-status/{id}, the campaign post type, the donation table
 * {prefix}crowdfunding_payments, donor posts, and the log lines the plugin writes. So it runs unchanged on
 * version 1.2.1 and after the move to coinsnap-core.
 *
 * Settings are supplied through pre_option filters and never written, in both shapes: the 1.2.1 keys
 * (provider, btcpay_url; secrets in coinsnap_bitcoin_crowdfunding_webhook_secrets) and the coinsnap-core keys
 * (payment_provider, btcpay_host; record in coinsnap_bitcoin_crowdfunding_webhook). Each version reads its own.
 * The payment provider is faked by this file's pre_http_request filter (last priority); nothing leaves the site.
 * Log lines are read from the PHP error log (1.2.1 writes there) and from uploads/crowdfunding-logs (coinsnap-core's
 * log). Everything the test creates is deleted at the end. Each check names its ledger row in brackets.
 */
// Run from the command line only (php or wp eval-file); a request over HTTP stops here.
if ( 'cli' !== PHP_SAPI ) {
	exit;
}
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$GLOBALS['sr_fail'] = 0;
$GLOBALS['sr_pass'] = 0;
function sr_ok( string $name, bool $cond, string $detail = '' ): void {
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $name . ( $cond || '' === $detail ? '' : ' -- ' . $detail ) . "\n";
	$GLOBALS[ $cond ? 'sr_pass' : 'sr_fail' ]++;
}

/* ------------------------------------------------------------------------------------------- settings */
const SR_CS_STORE  = 'SRSTORECS';
const SR_BTC_STORE = 'SRSTOREBTC';
const SR_CS_KEY    = 'srkey-coinsnap-7Q2x';
const SR_BTC_KEY   = 'srkey-btcpay-9Z4y';
const SR_CS_SECRET = 'sr-secret-coinsnap-5d1f0c';
const SR_BTC_SEC   = 'sr-secret-btcpay-8e2a7b';
const SR_BTC_HOST  = 'https://btcpay.sr.test';

$GLOBALS['sr_provider'] = 'coinsnap';
$GLOBALS['sr_extra']    = array();
// The webhook secrets the site knows: provider => [ store the secret was registered for, secret ].
$GLOBALS['sr_secrets'] = array( 'coinsnap' => array( SR_CS_STORE, SR_CS_SECRET ), 'btcpay' => array( SR_BTC_STORE, SR_BTC_SEC ) );

add_filter( 'pre_option_coinsnap_bitcoin_crowdfunding_options', function () {
	$p = $GLOBALS['sr_provider'];
	return array_merge(
		array(
			'provider'          => $p, // 1.2.1
			'payment_provider'  => $p, // coinsnap-core
			'coinsnap_store_id' => SR_CS_STORE,
			'coinsnap_api_key'  => SR_CS_KEY,
			'btcpay_url'        => SR_BTC_HOST, // 1.2.1
			'btcpay_host'       => SR_BTC_HOST, // coinsnap-core
			'btcpay_store_id'   => SR_BTC_STORE,
			'btcpay_api_key'    => SR_BTC_KEY,
			'theme'             => 'light',
			'log_level'         => 'info',
		),
		$GLOBALS['sr_extra']
	);
}, PHP_INT_MAX );
add_filter( 'pre_option_coinsnap_bitcoin_crowdfunding_webhook_secrets', function () { // 1.2.1
	$out = array();
	foreach ( $GLOBALS['sr_secrets'] as $p => list( $store, $secret ) ) {
		$out[ $p . ':' . $store ] = array( 'secret' => $secret, 'webhook_id' => 'wh-' . $p );
	}
	return $out;
}, PHP_INT_MAX );
add_filter( 'pre_option_coinsnap_bitcoin_crowdfunding_webhook', function () { // coinsnap-core record
	$out = array();
	foreach ( $GLOBALS['sr_secrets'] as $p => list( $store, $secret ) ) {
		$out[ $p ] = array( 'id' => 'wh-' . $p, 'secret' => $secret, 'url' => '', 'store_id' => $store );
	}
	return $out;
}, PHP_INT_MAX );
// The start of the one-day window for invoices created by the browser before 1.2.0 (6.7).
$GLOBALS['sr_upgraded_at'] = time() - 2 * DAY_IN_SECONDS;
add_filter( 'pre_option_coinsnap_bitcoin_crowdfunding_security_upgraded_at', function () {
	return $GLOBALS['sr_upgraded_at'];
}, PHP_INT_MAX );

/* ------------------------------------------------------------------------------------------- fake API */
$GLOBALS['sr_invoices'] = array();
$GLOBALS['sr_requests'] = array();
$GLOBALS['sr_down']     = false;
$GLOBALS['sr_refuse']   = null; // [ code, body ] for the next create-invoice call
$GLOBALS['sr_seq']      = 0;
function sr_resp( int $code, $body ): array {
	$h = new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( array( 'content-type' => 'application/json' ) );
	return array( 'headers' => $h, 'body' => null === $body ? '' : wp_json_encode( $body ), 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array(), 'filename' => null );
}
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	$method = strtoupper( (string) ( $args['method'] ?? 'GET' ) );
	$host   = (string) wp_parse_url( $url, PHP_URL_HOST );
	$path   = (string) wp_parse_url( $url, PHP_URL_PATH );
	$GLOBALS['sr_requests'][] = array( $method, $host, $path );
	$btc = 'btcpay.sr.test' === $host;
	if ( ! $btc && 'app.coinsnap.io' !== $host ) {
		return new WP_Error( 'http_request_failed', 'security-rows test: offline' );
	}
	if ( ! $btc && 0 === strpos( $path, '/api/stores/' ) ) {
		return sr_resp( 404, null ); // Coinsnap's legacy path answers 404.
	}
	$store = $btc ? SR_BTC_STORE : SR_CS_STORE;
	if ( 0 !== strpos( $path, '/api/v1/stores/' . $store ) ) {
		return sr_resp( 401, array( 'message' => 'Unauthorized' ) );
	}
	$rest = substr( $path, strlen( '/api/v1/stores/' . $store ) );
	if ( $btc && '/payment-methods' === $rest ) {
		return sr_resp( 200, array( array( 'paymentMethodId' => 'BTC-LN', 'enabled' => true ) ) );
	}
	if ( 'POST' === $method && '/invoices' === $rest ) {
		if ( null !== $GLOBALS['sr_refuse'] ) {
			list( $code, $body ) = $GLOBALS['sr_refuse'];
			$GLOBALS['sr_refuse'] = null;
			return sr_resp( $code, $body );
		}
		$sent = json_decode( (string) ( $args['body'] ?? '' ), true );
		$sent = is_array( $sent ) ? $sent : array();
		$id   = 'srinv' . ( ++$GLOBALS['sr_seq'] ) . wp_generate_password( 6, false, false );
		$meta = (array) ( $sent['metadata'] ?? array() );
		$inv  = array(
			'id' => $id, 'status' => 'New', 'additionalStatus' => 'None', 'currency' => $sent['currency'] ?? '',
			'metadata' => $meta, 'checkoutLink' => 'https://pay.sr.test/i/' . $id,
		);
		if ( $btc ) {
			$inv += array( 'amount' => (string) ( $sent['amount'] ?? '' ), 'createdTime' => time() );
		} else {
			$inv['metadata']['orderId'] = $sent['orderId'] ?? ( $meta['orderId'] ?? '' );
			$inv += array( 'amount' => (int) ( $sent['amount'] ?? 0 ), 'invoiceAmount' => $sent['amount'] ?? 0, 'fiatAmount' => $sent['amount'] ?? 0,
				'createdAt' => time(), 'lightningInvoice' => 'lnbcsr' . strtolower( $id ), 'qrCodes' => array( 'lightningQR' => 'data:image/png;base64,TE4=' ) );
		}
		$GLOBALS['sr_invoices'][ $id ] = $inv + array( 'btcpay' => $btc );
		return sr_resp( 200, $inv );
	}
	if ( 'GET' === $method && preg_match( '#^/invoices/([A-Za-z0-9_-]+)/payment-methods$#', $rest, $m ) ) {
		return sr_resp( 200, array( array( 'paymentMethodId' => 'BTC-LN', 'paymentLink' => 'lightning:lnbcrtsr' . strtolower( $m[1] ) ) ) );
	}
	if ( 'GET' === $method && preg_match( '#^/invoices/([A-Za-z0-9_-]+)$#', $rest, $m ) ) {
		if ( $GLOBALS['sr_down'] ) {
			return sr_resp( 502, null );
		}
		$inv = $GLOBALS['sr_invoices'][ $m[1] ] ?? null;
		if ( null === $inv || $inv['btcpay'] !== $btc ) {
			return $btc ? sr_resp( 404, array( 'code' => 'invoice-not-found' ) ) : sr_resp( 400, array( 'message' => 'Invoice not found' ) );
		}
		unset( $inv['btcpay'] );
		return sr_resp( 200, $inv );
	}
	return sr_resp( 404, null );
}, PHP_INT_MAX, 3 );

/* ------------------------------------------------------------------------------------------- logs */
$sr_php_log = tempnam( sys_get_temp_dir(), 'srlog' );
$sr_old_log = ini_set( 'error_log', $sr_php_log );
$GLOBALS['sr_php_log'] = $sr_php_log;
function sr_log_files(): array {
	$dir   = wp_upload_dir()['basedir'] . '/crowdfunding-logs';
	$files = is_dir( $dir ) ? (array) glob( $dir . '/*.log' ) : array();
	$files[] = $GLOBALS['sr_php_log'];
	return $files;
}
/**
 * Current size of every log file, to read only what is written afterwards. Also starts a new count for the
 * "at most 10 SECURITY lines a minute" limit (1.2.1: coinsnap_bitcoin_crowdfunding_seclog_*, core: coinsnap_core_seclog_*),
 * so one check's lines are not swallowed by the lines of the checks before it in the same minute.
 */
function sr_log_mark(): array {
	global $wpdb;
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_%seclog\\_%' OR option_name LIKE '\\_transient\\_timeout\\_%seclog\\_%'" );
	wp_cache_flush();
	clearstatcache();
	$mark = array();
	foreach ( sr_log_files() as $f ) {
		$mark[ $f ] = is_file( $f ) ? filesize( $f ) : 0;
	}
	return $mark;
}
function sr_log_since( array $mark ): string {
	clearstatcache();
	$out = '';
	foreach ( sr_log_files() as $f ) {
		if ( is_file( $f ) ) {
			$out .= (string) file_get_contents( $f, false, null, (int) ( $mark[ $f ] ?? 0 ) );
		}
	}
	return $out;
}

/* ------------------------------------------------------------------------------------------- clean-up */
$GLOBALS['sr_created'] = array( 'posts' => array(), 'invoices' => array() );
register_shutdown_function( function () use ( $sr_old_log ) {
	global $wpdb;
	$core_table = $wpdb->prefix . 'coinsnap_crowdfunding_payments';
	$has_core   = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $core_table ) ) === $core_table;
	foreach ( array_unique( array_merge( $GLOBALS['sr_created']['invoices'], array_keys( $GLOBALS['sr_invoices'] ) ) ) as $inv ) {
		$wpdb->delete( $wpdb->prefix . 'crowdfunding_payments', array( 'payment_id' => $inv ) );
		if ( $has_core ) {
			$wpdb->delete( $core_table, array( 'payment_invoice_id' => $inv ) );
		}
		delete_option( 'coinsnap_core_inv_' . md5( 'coinsnap_bitcoin_crowdfunding_options|' . $inv ) );
		delete_transient( 'coinsnap_bitcoin_crowdfunding_poll_' . md5( $inv ) );
		foreach ( get_posts( array( 'post_type' => 'coinsnap-cf-donors', 'post_status' => 'any', 'meta_key' => '_coinsnap_bitcoin_crowdfunding_payment_id', 'meta_value' => $inv, 'fields' => 'ids' ) ) as $p ) {
			wp_delete_post( $p, true );
		}
	}
	foreach ( $GLOBALS['sr_created']['posts'] as $p ) {
		wp_delete_post( $p, true );
	}
	ini_set( 'error_log', (string) $sr_old_log );
	@unlink( $GLOBALS['sr_php_log'] );
} );

/* ------------------------------------------------------------------------------------------- helpers */
global $wpdb;
$sr_table = $wpdb->prefix . 'crowdfunding_payments';

function sr_campaign( array $meta = array() ): int {
	$id = wp_insert_post( array( 'post_type' => 'coinsnap-cfs', 'post_status' => 'publish', 'post_title' => 'Security rows campaign' ) );
	$GLOBALS['sr_created']['posts'][] = $id;
	foreach ( array_merge( array( 'active' => '1', 'collect_donor_info' => '1', 'shoutout' => '1', 'first_name_visibility' => 'optional', 'email_visibility' => 'optional' ), $meta ) as $k => $v ) {
		update_post_meta( $id, '_coinsnap_bitcoin_crowdfunding_' . $k, $v );
	}
	return $id;
}
/** @return array [ HTTP status, data ] of a donation started through the public route. */
function sr_invoice( int $cf, int $sats, array $donor = array() ): array {
	$req = new WP_REST_Request( 'POST', '/coinsnap-bitcoin-crowdfunding/v1/invoice' );
	$req->set_header( 'Content-Type', 'application/json' );
	$req->set_body( wp_json_encode( array_merge( array( 'crowdfunding_id' => (string) $cf, 'amount' => $sats, 'first_name' => 'Ada', 'email' => 'ada@example.test', 'public_name' => 'Ada', 'public_message' => 'Go' ), $donor ) ) );
	$res  = rest_do_request( $req );
	$data = $res->get_data();
	$data = is_array( $data ) ? $data : array();
	if ( ! empty( $data['id'] ) ) {
		$GLOBALS['sr_created']['invoices'][] = (string) $data['id'];
	}
	return array( $res->get_status(), $data );
}
function sr_set( string $id, array $fields ): void {
	$GLOBALS['sr_invoices'][ $id ] = array_merge( $GLOBALS['sr_invoices'][ $id ], $fields );
}
/** A webhook to the URL every 1.2.1 webhook points to. $sig: 'good', 'wrong', 'none', 'stale'. */
function sr_webhook( string $provider, string $invoice_id, string $type = 'Settled', string $sig = 'good', ?string $secret = null ): int {
	$body = wp_json_encode( array( 'invoiceId' => $invoice_id, 'type' => $type, 'metadata' => array( 'crowdfunding_id' => '1' ) ) );
	$req  = new WP_REST_Request( 'POST', '/coinsnap-bitcoin-crowdfunding/v1/webhook' );
	$req->set_header( 'Content-Type', 'application/json' );
	$req->set_body( $body );
	$secret = $secret ?? ( 'btcpay' === $provider ? SR_BTC_SEC : SR_CS_SECRET );
	if ( 'wrong' === $sig ) {
		$secret = 'not-the-secret';
	}
	if ( 'none' !== $sig ) {
		if ( 'btcpay' === $provider ) {
			$req->set_header( 'BTCPay-Sig', 'sha256=' . hash_hmac( 'sha256', $body, $secret ) );
		} else {
			$ts = time() - ( 'stale' === $sig ? 400 : 0 );
			$req->set_header( 'X-Coinsnap-Signature', 't=' . $ts . ',v1=' . hash_hmac( 'sha256', $ts . '.' . $body, $secret ) );
		}
	}
	return rest_do_request( $req )->get_status();
}
function sr_status( string $invoice_id ): string {
	global $wpdb;
	return (string) $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$wpdb->prefix}crowdfunding_payments WHERE payment_id = %s", $invoice_id ) );
}
function sr_donor_posts( string $invoice_id ): int {
	return count( get_posts( array( 'post_type' => 'coinsnap-cf-donors', 'post_status' => 'any', 'meta_key' => '_coinsnap_bitcoin_crowdfunding_payment_id', 'meta_value' => $invoice_id, 'fields' => 'ids' ) ) );
}
function sr_check_status( string $invoice_id ): string {
	delete_transient( 'coinsnap_bitcoin_crowdfunding_poll_' . md5( $invoice_id ) );
	$res = rest_do_request( new WP_REST_Request( 'GET', '/crowdfunding/v1/check-payment-status/' . $invoice_id ) );
	return (string) ( $res->get_data()['status'] ?? '' );
}
/** A pending donation for $provider: [ campaign, invoice id ]. */
function sr_pending( string $provider, int $sats = 2100, ?int $cf = null ): array {
	$GLOBALS['sr_provider'] = $provider;
	$cf = $cf ?? sr_campaign();
	list( $code, $data ) = sr_invoice( $cf, $sats );
	return array( $cf, (string) ( $data['id'] ?? '' ), $code );
}

/* =============================================================================================== checks */

foreach ( array( 'coinsnap', 'btcpay' ) as $p ) {
	list( $cf, $inv, $code ) = sr_pending( $p );
	sr_ok( "setup $p: a donation was started (HTTP 200, pending row)", 200 === $code && '' !== $inv && 'pending' === sr_status( $inv ), "HTTP $code" );

	// [3.2a, Fix 2] A signed "Settled" webhook while the API says New changes nothing.
	$mark = sr_log_mark();
	$st   = sr_webhook( $p, $inv, 'btcpay' === $p ? 'InvoiceSettled' : 'Settled' );
	sr_ok( "[3.2a, Fix 2] $p: signed Settled webhook while the API says New: 200, row stays pending, no donor post", 200 === $st && 'pending' === sr_status( $inv ) && 0 === sr_donor_posts( $inv ), "HTTP $st, row " . sr_status( $inv ) );
	sr_ok( "[3.5c, 3.2a] $p: that webhook is logged as SECURITY forged status", false !== strpos( sr_log_since( $mark ), 'SECURITY webhook reason=forged status' ) );

	// [3.2b, core 1.1.0 Fix, core 1.1.1 Fix] The API can't be asked: 503 so the provider retries; nothing changes.
	sr_set( $inv, array( 'status' => 'Settled' ) );
	$GLOBALS['sr_down'] = true;
	$mark = sr_log_mark();
	$st   = sr_webhook( $p, $inv );
	$GLOBALS['sr_down'] = false;
	sr_ok( "[3.2b, core 1.1.0 Fix, core 1.1.1 Fix] $p: API answers 502: webhook gets 503, row stays pending", 503 === $st && 'pending' === sr_status( $inv ) && 0 === sr_donor_posts( $inv ), "HTTP $st" );
	sr_ok( "[3.5c] $p: logged as retry: API unavailable", false !== strpos( sr_log_since( $mark ), 'reason=retry: API unavailable' ) );

	// [3.2b] Unknown invoice (Coinsnap 400, BTCPay 404): 200, so a dashboard test webhook is not retried.
	$mark = sr_log_mark();
	$st   = sr_webhook( $p, 'srNoSuchInvoice1' );
	sr_ok( "[3.2b] $p: webhook for an invoice the API does not know: 200, logged as unknown invoice", 200 === $st && false !== strpos( sr_log_since( $mark ), 'reason=unknown invoice' ), "HTTP $st" );

	// [Fix 3, 3.3a] Wrong amount and wrong currency are not paid.
	sr_set( $inv, 'btcpay' === $p ? array( 'amount' => '2099' ) : array( 'amount' => 2099, 'invoiceAmount' => 2099, 'fiatAmount' => 2099 ) );
	$st = sr_webhook( $p, $inv );
	sr_ok( "[Fix 3, 3.3a] $p: Settled for a smaller amount: row stays pending", 200 === $st && 'pending' === sr_status( $inv ) && 0 === sr_donor_posts( $inv ) );
	sr_set( $inv, 'btcpay' === $p ? array( 'amount' => '2100', 'currency' => 'EUR' ) : array( 'amount' => 2100, 'invoiceAmount' => 2100, 'fiatAmount' => 2100, 'currency' => 'EUR' ) );
	$st = sr_webhook( $p, $inv );
	sr_ok( "[Fix 3] $p: Settled with the right number in another currency (EUR): row stays pending", 200 === $st && 'pending' === sr_status( $inv ) && 0 === sr_donor_posts( $inv ) );
	sr_set( $inv, array( 'currency' => 'SATS' ) );

	// [3.3c, 4.17] The invoice must belong to the row's campaign.
	$meta = $GLOBALS['sr_invoices'][ $inv ]['metadata'];
	$meta['crowdfunding_id'] = (string) ( $cf + 100000 );
	sr_set( $inv, array( 'metadata' => $meta ) );
	$mark = sr_log_mark();
	$st   = sr_webhook( $p, $inv );
	sr_ok( "[3.3c, 4.17] $p: Settled invoice whose metadata.crowdfunding_id is another campaign: not counted, logged as not ours", 200 === $st && 'pending' === sr_status( $inv ) && 0 === sr_donor_posts( $inv ) && false !== strpos( sr_log_since( $mark ), 'reason=not ours' ) );
	$meta['crowdfunding_id'] = (string) $cf;
	sr_set( $inv, array( 'metadata' => $meta ) );

	// [Fix 5, core 1.1.0 signatures] Unsigned, wrong secret, stale timestamp: refused, nothing changes.
	$mark = sr_log_mark();
	$a = sr_webhook( $p, $inv, 'Settled', 'none' );
	$b = sr_webhook( $p, $inv, 'Settled', 'wrong' );
	sr_ok( "[Fix 5, core 1.1.0 signatures] $p: unsigned and wrongly signed webhooks are refused (401/403), row stays pending",
		in_array( $a, array( 401, 403 ), true ) && in_array( $b, array( 401, 403 ), true ) && 'pending' === sr_status( $inv ), "HTTP $a / $b" );
	sr_ok( "[Fix 5, 3.5c] $p: logged as SECURITY bad signature", false !== strpos( sr_log_since( $mark ), 'SECURITY webhook reason=bad signature' ) );
	if ( 'coinsnap' === $p ) {
		$mark = sr_log_mark();
		$c    = sr_webhook( $p, $inv, 'Settled', 'stale' );
		sr_ok( '[Fix 5, core 1.1.0 signatures] coinsnap: correctly signed but 400 s old: refused, logged as SECURITY stale timestamp',
			in_array( $c, array( 401, 403 ), true ) && 'pending' === sr_status( $inv ) && false !== strpos( sr_log_since( $mark ), 'SECURITY webhook reason=stale timestamp' ), "HTTP $c" );
	}

	// [core 1.1.0 "Disable Webhook Verification" gone] A saved switch from an old version does not open the door.
	$GLOBALS['sr_extra'] = array( 'disable_webhook_verification' => true, 'disable_webhook_verification_coinsnap' => 1 );
	$d = sr_webhook( $p, $inv, 'Settled', 'none' );
	$GLOBALS['sr_extra'] = array();
	sr_ok( "[core 1.1.0 verification switch] $p: with disable_webhook_verification saved, an unsigned webhook is still refused", in_array( $d, array( 401, 403 ), true ) && 'pending' === sr_status( $inv ), "HTTP $d" );

	// [core 1.3.0 store check, 6.4] A secret saved for another store does not verify webhooks for this one.
	$keep = $GLOBALS['sr_secrets'][ $p ];
	$GLOBALS['sr_secrets'][ $p ] = array( 'OTHERSTORE9', $keep[1] );
	$e = sr_webhook( $p, $inv );
	$GLOBALS['sr_secrets'][ $p ] = $keep;
	sr_ok( "[6.4, core 1.3.0 store check] $p: the secret saved for another store does not verify a webhook for this store", in_array( $e, array( 401, 403 ), true ) && 'pending' === sr_status( $inv ), "HTTP $e" );

	// [3.3b] BTCPay: an invoice marked settled by hand is not a payment.
	if ( 'btcpay' === $p ) {
		sr_set( $inv, array( 'status' => 'Settled', 'additionalStatus' => 'Marked', 'amount' => '2100' ) );
		$f = sr_webhook( $p, $inv );
		sr_ok( '[3.3b] btcpay: Settled with additionalStatus Marked: row stays pending', 200 === $f && 'pending' === sr_status( $inv ) && 0 === sr_donor_posts( $inv ), "HTTP $f" );
		sr_set( $inv, array( 'additionalStatus' => 'None' ) );
	}

	// Finally paid, the right way: counted once (control for every refusal above).
	sr_set( $inv, 'btcpay' === $p ? array( 'status' => 'Settled', 'amount' => '2100' ) : array( 'status' => 'Settled', 'amount' => 2100, 'invoiceAmount' => 2100, 'fiatAmount' => 2100 ) );
	$g = sr_webhook( $p, $inv );
	$h = sr_webhook( $p, $inv );
	sr_ok( "[Fix 4, control] $p: the correct signed Settled webhook counts the donation once, a replay changes nothing", 200 === $g && 200 === $h && 'completed' === sr_status( $inv ) && 1 === sr_donor_posts( $inv ), "HTTP $g/$h, row " . sr_status( $inv ) );

	// [6.8] A paid donation is not moved back by a later webhook for the same invoice.
	sr_set( $inv, array( 'status' => 'Expired' ) );
	$i = sr_webhook( $p, $inv, 'Expired' );
	sr_ok( "[6.8] $p: an Expired webhook for a paid donation leaves it completed", 200 === $i && 'completed' === sr_status( $inv ) && 1 === sr_donor_posts( $inv ) );
}
$GLOBALS['sr_provider'] = 'coinsnap';

// [6.7] Two invoices for one campaign by the same donor: paying the first counts it; the second stays open.
$cf = sr_campaign();
list( , $first )  = sr_invoice( $cf, 3000 );
list( , $second ) = sr_invoice( $cf, 3000 );
$first  = (string) ( $first['id'] ?? '' );
$second = (string) ( $second['id'] ?? '' );
sr_set( $first, array( 'status' => 'Settled' ) );
$st = sr_webhook( 'coinsnap', $first );
sr_ok( '[6.7] two invoices for one campaign: paying the first counts it, the second stays pending', 200 === $st && 'completed' === sr_status( $first ) && 'pending' === sr_status( $second ) && '' !== $second && $first !== $second );
sr_set( $second, array( 'status' => 'Expired' ) );
sr_webhook( 'coinsnap', $second, 'Expired' );
sr_ok( '[6.8] the second invoice expiring leaves the first one counted', 'completed' === sr_status( $first ) && 'pending' === sr_status( $second ) );

// [M2, 3.5c] A replay of a donation counted long ago (no amount record any more, core's first-day window over) is
// "already processed", never a SECURITY "forged status" (which tells the merchant the secret leaked).
delete_option( 'coinsnap_core_inv_' . md5( 'coinsnap_bitcoin_crowdfunding_options|' . $first ) );
$since = function () { return time() - 3 * DAY_IN_SECONDS; };
add_filter( 'pre_option_coinsnap_core_records_since', $since );
$mark = sr_log_mark();
$st   = sr_webhook( 'coinsnap', $first );
remove_filter( 'pre_option_coinsnap_core_records_since', $since );
$log  = sr_log_since( $mark );
sr_ok( '[M2, 3.5c] replay of a donation completed long ago (no amount record): 200, logged as already processed, not as forged status, counted once',
	200 === $st && false !== strpos( $log, 'reason=already processed' ) && false === strpos( $log, 'forged status' ) && 'completed' === sr_status( $first ) && 1 === sr_donor_posts( $first ), "HTTP $st" );

// [6.9] Payment records live in the database: clearing every cache and transient between start and payment changes nothing.
list( , $c1 ) = sr_pending( 'coinsnap', 4200 );
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_%' OR option_name LIKE '\\_site\\_transient\\_%'" );
wp_cache_flush();
sr_set( $c1, array( 'status' => 'Settled' ) );
$st = sr_webhook( 'coinsnap', $c1 );
sr_ok( '[6.9] caches and transients cleared between checkout and payment: the payment is still accepted', 200 === $st && 'completed' === sr_status( $c1 ) && 1 === sr_donor_posts( $c1 ), "HTTP $st, row " . sr_status( $c1 ) );

// [core 1.1.0 amount records per plugin, 3.3c] An invoice this plugin did not create (another Coinsnap plugin on the
// same store), correctly signed: not counted, and no row is made for it.
$GLOBALS['sr_invoices']['srForeign1'] = array( 'id' => 'srForeign1', 'status' => 'Settled', 'additionalStatus' => 'None', 'amount' => 900, 'invoiceAmount' => 900, 'fiatAmount' => 900,
	'currency' => 'SATS', 'metadata' => array( 'type' => 'Bitcoin Donation', 'orderId' => 'DN_1' ), 'createdAt' => time() - 60, 'checkoutLink' => 'https://pay.sr.test/i/srForeign1', 'btcpay' => false );
$st = sr_webhook( 'coinsnap', 'srForeign1' );
sr_ok( "[core 1.1.0 amount records per plugin] another plugin's Settled invoice, signed with our secret: 200, no row, no donor post", 200 === $st && '' === sr_status( 'srForeign1' ) && 0 === sr_donor_posts( 'srForeign1' ), "HTTP $st" );

// [3.6d, 6.7] Invoices the browser created before 1.2.0 have no row: accepted only during one day after the upgrade.
$cf_legacy = sr_campaign();
$GLOBALS['sr_upgraded_at'] = time() - HOUR_IN_SECONDS;
$GLOBALS['sr_invoices']['srLegacyIn1'] = array( 'id' => 'srLegacyIn1', 'status' => 'Settled', 'additionalStatus' => 'None', 'amount' => 1500, 'invoiceAmount' => 1500, 'fiatAmount' => 1500,
	'currency' => 'SATS', 'metadata' => array( 'type' => 'Bitcoin Crowdfunding', 'crowdfunding_id' => (string) $cf_legacy, 'publicDonor' => '1', 'donorName' => 'Old Donor', 'name' => 'Old', 'message' => 'from before' ),
	'createdAt' => time() - 2 * HOUR_IN_SECONDS, 'checkoutLink' => 'https://pay.sr.test/i/srLegacyIn1', 'btcpay' => false );
$st = sr_webhook( 'coinsnap', 'srLegacyIn1' );
$again = sr_webhook( 'coinsnap', 'srLegacyIn1' );
sr_ok( '[3.6d, 6.7] a Settled invoice from before 1.2.0 (no row) within the day after the upgrade: counted once', 200 === $st && 200 === $again && 'completed' === sr_status( 'srLegacyIn1' ) && 1 === sr_donor_posts( 'srLegacyIn1' ), "HTTP $st, row " . sr_status( 'srLegacyIn1' ) );
$GLOBALS['sr_upgraded_at'] = time() - 2 * DAY_IN_SECONDS;
$GLOBALS['sr_invoices']['srLegacyIn2'] = array_merge( $GLOBALS['sr_invoices']['srLegacyIn1'], array( 'id' => 'srLegacyIn2', 'createdAt' => time() - 3 * DAY_IN_SECONDS ) );
$st = sr_webhook( 'coinsnap', 'srLegacyIn2' );
sr_ok( '[3.6d] the same a day later: not counted, no row', 200 === $st && '' === sr_status( 'srLegacyIn2' ) && 0 === sr_donor_posts( 'srLegacyIn2' ), "HTTP $st" );

// [5.18] The status check never creates rows and never logs.
$GLOBALS['sr_upgraded_at'] = time() - HOUR_IN_SECONDS;
$GLOBALS['sr_invoices']['srLegacyIn3'] = array_merge( $GLOBALS['sr_invoices']['srLegacyIn1'], array( 'id' => 'srLegacyIn3' ) );
$mark  = sr_log_mark();
$state = sr_check_status( 'srLegacyIn3' );
sr_ok( '[5.18] status check for a paid invoice without a row: pending, no row created, nothing logged', 'pending' === $state && '' === sr_status( 'srLegacyIn3' ) && '' === trim( sr_log_since( $mark ) ), "status $state" );
$GLOBALS['sr_upgraded_at'] = time() - 2 * DAY_IN_SECONDS;

// [6.4 refused invoice logged, 3.6f, 6.13] A refused invoice is logged with status and message; no store ID or key in the log.
$cf2 = sr_campaign();
$GLOBALS['sr_refuse'] = array( 400, array( 'message' => 'Amount is below the on-chain dust threshold.' ) );
$mark = sr_log_mark();
list( $code, $data ) = sr_invoice( $cf2, 2100 );
$log = sr_log_since( $mark );
sr_ok( '[6.4] a refused invoice is logged with the HTTP status and the API message', false !== strpos( $log, 'status=400' ) && false !== strpos( $log, 'Amount is below the on-chain dust threshold.' ) );
sr_ok( '[5.6] the visitor gets 400 with the reason, no row is stored', 400 === $code && false !== strpos( (string) ( $data['message'] ?? '' ), 'dust threshold' ) );
// An API error and rejected webhooks were logged above; look at everything this test logged.
$all = sr_log_since( array() );
sr_ok( '[3.6f, 6.13] the logs written by this test contain no store ID', false === strpos( $all, SR_CS_STORE ) && false === strpos( $all, SR_BTC_STORE ) );
sr_ok( '[6.7 core, Fix 1] the logs contain no API key and no webhook secret', false === strpos( $all, SR_CS_KEY ) && false === strpos( $all, SR_BTC_KEY ) && false === strpos( $all, SR_CS_SECRET ) && false === strpos( $all, SR_BTC_SEC ) );
sr_ok( '[6.13] the refusal shown to the visitor contains no store ID', false === strpos( wp_json_encode( $data ), SR_CS_STORE ) );

// [3.5c] At most 10 SECURITY lines a minute, then one line saying more were not logged.
$tries = 0;
do {
	$minute = gmdate( 'YmdHi' );
	$mark   = sr_log_mark();
	for ( $i = 0; $i < 14; $i++ ) {
		sr_webhook( 'coinsnap', 'srFlood' . $i, 'Settled', 'wrong' );
	}
	$tries++;
} while ( gmdate( 'YmdHi' ) !== $minute && $tries < 3 );
$flood = sr_log_since( $mark );
$lines = substr_count( $flood, 'SECURITY webhook' );
sr_ok( '[3.5c] 14 bad signatures in one minute: at most 11 SECURITY lines, the last says more were not logged', $lines <= 11 && false !== strpos( $flood, 'more rejections this minute, not logged' ), "$lines lines" );

// [3.4c, Fix 4] One row per invoice: a unique key on payment_id; the table update removes duplicates first.
$idx = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Column_name = %s AND Non_unique = 0', $sr_table, 'payment_id' ), ARRAY_A );
sr_ok( '[3.4c, Fix 4] the donation table has a unique key on payment_id', ! empty( $idx ) );
$key = (string) ( $idx[0]['Key_name'] ?? 'payment_id' );
$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP INDEX %i', $sr_table, $key ) );
foreach ( array( 1, 2 ) as $n ) {
	$wpdb->insert( $sr_table, array( 'payment_id' => 'srDuplicate1', 'crowdfunding_id' => '1', 'amount' => 10 * $n, 'currency' => 'SATS', 'status' => 'pending' ) );
}
$GLOBALS['sr_created']['invoices'][] = 'srDuplicate1';
coinsnap_bitcoin_crowdfunding_create_crowdfunding_payments_table();
$rows = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE payment_id = %s', $sr_table, 'srDuplicate1' ) );
$kept = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT amount FROM %i WHERE payment_id = %s', $sr_table, 'srDuplicate1' ) );
$idx  = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Column_name = %s AND Non_unique = 0', $sr_table, 'payment_id' ), ARRAY_A );
sr_ok( '[3.4c] the table update keeps the first of two duplicate rows and restores the unique key', 1 === $rows && 10 === $kept && ! empty( $idx ), "$rows rows, amount $kept" );

// [3.1c, Fix 1] Logged out, no route of the plugin returns a secret or a key; none is named after a secret.
wp_set_current_user( 0 );
$routes = array_filter( array_keys( rest_get_server()->get_routes() ), function ( $r ) {
	return 0 === strpos( $r, '/coinsnap-bitcoin-crowdfunding/' ) || 0 === strpos( $r, '/crowdfunding/' );
} );
$leak = array();
foreach ( $routes as $route ) {
	$path = preg_replace( '#\(\?P<[^>]+>[^)]+\)#', 'srProbe1', $route );
	foreach ( array( 'GET', 'POST' ) as $m ) {
		$out = wp_json_encode( rest_do_request( new WP_REST_Request( $m, $path ) )->get_data() );
		foreach ( array( SR_CS_KEY, SR_BTC_KEY, SR_CS_SECRET, SR_BTC_SEC ) as $needle ) {
			if ( false !== strpos( (string) $out, $needle ) ) {
				$leak[] = "$m $path";
			}
		}
	}
}
sr_ok( '[3.1c, Fix 1] logged out, none of the plugin\'s ' . count( $routes ) . ' routes answers with an API key or webhook secret', count( $routes ) >= 3 && array() === $leak, implode( ', ', $leak ) );
sr_ok( '[3.1c] no route is named after a secret (get-wh-secret is gone)', array() === array_filter( $routes, function ( $r ) { return false !== stripos( $r, 'secret' ); } ) );

echo "\n" . $GLOBALS['sr_pass'] . ' passed, ' . $GLOBALS['sr_fail'] . " failed\n";
if ( $GLOBALS['sr_fail'] ) {
	exit( 1 );
}
