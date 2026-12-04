<?php
/**
 * Webhook registration test, run inside a WordPress with the plugin active:
 *   wp eval-file wp-content/plugins/coinsnap-bitcoin-crowdfunding/tests/webhook-register-test.php
 *
 * Since the move to coinsnap-core the webhook is registered by core's Registrar, through the plugin's trigger
 * Coinsnap_Bitcoin_Crowdfunding::connect_webhook() (what "Connect webhook", saving the settings and the first
 * admin page after the update call; the capability and nonce checks of those callers are tested over HTTP in
 * tests/admin-e2e-test.sh). The 18 checks of version 1.2.1 are restated against it (two of them changed with
 * core, see the comments marked "1.2.1:"), plus the hand-over of the webhook 1.2.1 created.
 *
 * Coinsnap answers GET /stores/{id}/webhooks with 400 {"message":"No webhooks found."} when the store has no
 * webhook yet (a new store). That is an empty list: the webhook must be created. Real API errors (401, 5xx,
 * network, any other 400) must still never create one. When the API refuses, its reason is kept for the admin
 * (plain text, capped) and logged with the HTTP status; the API key and the webhook secret are never logged.
 * The API is faked with pre_http_request; nothing leaves the site. Settings and the webhook record are kept in
 * memory through option filters (never written).
 */
// Run from the command line only (php or wp eval-file); a request over HTTP stops here.
if ( 'cli' !== PHP_SAPI ) {
	exit;
}
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use CoinsnapCore\Webhook\Registrar;

$GLOBALS['t_fail']   = 0;
$GLOBALS['t_pass']   = 0;
$GLOBALS['t_record'] = array();
$GLOBALS['t_list']   = array( 400, array( 'message' => 'No webhooks found.' ) );
$GLOBALS['t_calls']  = array();
$GLOBALS['t_post']   = null; // null: accept; array( code, body ): refuse
$GLOBALS['t_put']    = null; // null: accept; array( code, body ): refuse
$GLOBALS['t_prov']   = 'coinsnap';
$GLOBALS['t_ngrok']  = '';
function t_ok( $name, $cond ) {
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $name . "\n";
	$GLOBALS[ $cond ? 't_pass' : 't_fail' ]++;
}
function t_resp( $code, $body ) {
	return array( 'response' => array( 'code' => $code, 'message' => '' ), 'body' => is_string( $body ) ? $body : wp_json_encode( $body ), 'headers' => new WpOrg\Requests\Utility\CaseInsensitiveDictionary( array() ), 'cookies' => array() );
}

const T_KEY = 'wr-key-Z81q';
add_filter( 'pre_option_coinsnap_bitcoin_crowdfunding_options', function () {
	return array( 'payment_provider' => $GLOBALS['t_prov'], 'coinsnap_api_key' => T_KEY, 'coinsnap_store_id' => 'STORE1',
		'btcpay_host' => 'https://btc.wr.test', 'btcpay_api_key' => T_KEY, 'btcpay_store_id' => 'BSTORE', 'log_level' => 'info', 'ngrok_url' => $GLOBALS['t_ngrok'] );
}, PHP_INT_MAX );
// The record stays in memory: reads come from the global, writes go to it and never reach the database.
add_filter( 'pre_option_coinsnap_bitcoin_crowdfunding_webhook', function () {
	return $GLOBALS['t_record'];
}, PHP_INT_MAX );
add_filter( 'pre_update_option_coinsnap_bitcoin_crowdfunding_webhook', function ( $value, $old ) {
	$GLOBALS['t_record'] = is_array( $value ) ? $value : array();
	return $old;
}, 10, 2 );
// The "move the 1.2.1 webhook" marker is a real option (delete_option() runs no hook for an option that is not
// stored, so it can't be kept in memory): saved here and put back at the end.
$t_saved_move = get_option( 'coinsnap_bitcoin_crowdfunding_webhook_move', null );
register_shutdown_function( function () use ( $t_saved_move ) {
	null === $t_saved_move ? delete_option( 'coinsnap_bitcoin_crowdfunding_webhook_move' ) : update_option( 'coinsnap_bitcoin_crowdfunding_webhook_move', $t_saved_move, false );
	delete_option( 'coinsnap_bitcoin_crowdfunding_webhook_move_error' );
} );
function t_set_move( array $moves ): void { // [ provider => [ id, store ] ]
	delete_transient( 'coinsnap_bitcoin_crowdfunding_webhook_move_wait' );
	array() === $moves ? delete_option( 'coinsnap_bitcoin_crowdfunding_webhook_move' ) : update_option( 'coinsnap_bitcoin_crowdfunding_webhook_move', $moves, false );
}
function t_move(): array {
	$m = get_option( 'coinsnap_bitcoin_crowdfunding_webhook_move', array() );
	return is_array( $m ) ? $m : array();
}
t_set_move( array() );

// Fake Coinsnap / BTCPay webhook API, shaped like their real answers.
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	$btc  = 0 === strpos( $url, 'https://btc.wr.test/api/v1/stores/BSTORE/webhooks' );
	$base = $btc ? 'https://btc.wr.test/api/v1/stores/BSTORE' : 'https://app.coinsnap.io/api/v1/stores/STORE1';
	if ( 0 !== strpos( $url, $base . '/webhooks' ) ) {
		return t_resp( 404, array() );
	}
	$method               = strtoupper( $args['method'] ?? 'GET' );
	$body                 = isset( $args['body'] ) ? json_decode( (string) $args['body'], true ) : null;
	$GLOBALS['t_calls'][] = array( $method, substr( $url, strlen( $base ) ), $body );
	if ( 'GET' === $method ) {
		if ( 'network' === $GLOBALS['t_list'] ) {
			return new WP_Error( 'http_request_failed', 'cURL error 28: timeout' );
		}
		return t_resp( $GLOBALS['t_list'][0], $GLOBALS['t_list'][1] );
	}
	if ( 'POST' === $method && null !== $GLOBALS['t_post'] ) {
		return t_resp( $GLOBALS['t_post'][0], $GLOBALS['t_post'][1] );
	}
	if ( 'POST' === $method ) {
		return t_resp( 200, array( 'id' => '101', 'secret' => $body['secret'] ?? '', 'url' => $body['url'], 'events' => $body['events'] ?? null ) );
	}
	if ( 'PUT' === $method && null !== $GLOBALS['t_put'] ) {
		return t_resp( $GLOBALS['t_put'][0], $GLOBALS['t_put'][1] );
	}
	if ( 'DELETE' === $method ) {
		return t_resp( 200, null );
	}
	return t_resp( 200, array( 'id' => '55', 'enabled' => 1, 'url' => $body['url'] ?? '', 'events' => $body['events'] ?? null ) );
}, PHP_INT_MAX, 3 );

// The reason and the back-off are transients, the log is core's file: all put back or read from the end.
$core     = coinsnap_bitcoin_crowdfunding_core();
$t_log    = coinsnap_bitcoin_crowdfunding_logger()->get_log_file_path();
$t_offset = is_file( $t_log ) ? filesize( $t_log ) : 0;
$t_log_now = function () use ( $t_log, &$t_offset ) {
	clearstatcache();
	$text     = is_file( $t_log ) ? (string) file_get_contents( $t_log, false, null, $t_offset ) : '';
	$t_offset = is_file( $t_log ) ? filesize( $t_log ) : 0;
	return $text;
};
register_shutdown_function( function () use ( $core ) {
	delete_transient( $core->get( 'menu_slug' ) . '_webhook_error' );
	delete_transient( Registrar::backoff_key( $core ) );
	delete_transient( 'coinsnap_bitcoin_crowdfunding_webhook_move_wait' );
} );

$url    = Registrar::url( $core, 'coinsnap' );
$writes = function () {
	return array_values( array_filter( $GLOBALS['t_calls'], function ( $c ) { return 'GET' !== $c[0]; } ) );
};
$connect = function () {
	return Coinsnap_Bitcoin_Crowdfunding::connect_webhook( true ); // as "Connect webhook" calls it
};
$secret = function ( $p = 'coinsnap' ) {
	return (string) ( $GLOBALS['t_record'][ $p ]['secret'] ?? '' );
};

// 1. New store: Coinsnap says 400 "No webhooks found." -> create the webhook.
$r = $connect();
$w = $writes();
t_ok( 'new store (400 No webhooks found.): webhook is registered', true === $r['ok'] && Registrar::is_connected( $core ) );
t_ok( 'new store: one POST /webhooks with this site URL and the Settled event',
	1 === count( $w ) && 'POST' === $w[0][0] && '/webhooks' === $w[0][1] && $url === ( $w[0][2]['url'] ?? '' ) && array( 'Settled' ) === ( $w[0][2]['events'] ?? null )
	&& 0 === strpos( $url, rtrim( home_url( '/' ), '/' ) ) && '/coinsnap-bitcoin-crowdfunding/v1/webhook/coinsnap' === substr( $url, -strlen( '/coinsnap-bitcoin-crowdfunding/v1/webhook/coinsnap' ) ) );
t_ok( 'new store: the secret sent is the secret stored, status reads connected',
	1 === count( $w ) && '' !== $secret() && $secret() === ( $w[0][2]['secret'] ?? null ) && 'STORE1' === ( $GLOBALS['t_record']['coinsnap']['store_id'] ?? '' ) );

// 2. API errors are still not "no webhook".
foreach ( array( array( 401, array( 'message' => 'Unauthorized' ) ), array( 400, array( 'message' => 'Store ID is required.' ) ), array( 500, array( 'error' => 'x' ) ), array( 429, array( 'message' => 'Too many' ) ), array( 200, 'not a list' ), 'network' ) as $case ) {
	$GLOBALS['t_record'] = array();
	$GLOBALS['t_calls']  = array();
	$GLOBALS['t_list']   = $case;
	$r                   = $connect();
	$label = 'network' === $case ? 'a network error' : $case[0] . ( 200 === $case[0] ? ' without a list' : '' );
	t_ok( "list answers $label: nothing created, not connected",
		false === $r['ok'] && array() === $writes() && '' === $secret() && ! Registrar::is_connected( $core ) );
}

// 3. The webhook is already there. With the record that names it: nothing is written.
$GLOBALS['t_record'] = array( 'coinsnap' => array( 'id' => '55', 'secret' => 'kept-secret', 'url' => $url, 'store_id' => 'STORE1' ) );
$GLOBALS['t_calls']  = array();
$GLOBALS['t_list']   = array( 200, array( array( 'id' => '55', 'enabled' => 1, 'url' => $url, 'events' => array( 'Settled' ) ) ) );
$r = $connect();
t_ok( 'existing webhook named by the saved record: no write, the secret is kept', true === $r['ok'] && array() === $writes() && 'kept-secret' === $secret() );
// 1.2.1: updated it with PUT /webhooks/55 and a new secret. Core never sends a secret in a PUT (guide 6.15: the
// secret is in the create reply only): a webhook of ours without a usable record is deleted, then one is created.
$GLOBALS['t_record'] = array();
$GLOBALS['t_calls']  = array();
$r = $connect();
$w = $writes();
t_ok( 'existing webhook of ours without a saved secret: replaced (DELETE /webhooks/55, then one POST), never two of ours left',
	true === $r['ok'] && 2 === count( $w ) && array( 'DELETE', '/webhooks/55' ) === array( $w[0][0], $w[0][1] ) && 'POST' === $w[1][0] && '' !== $secret() );

// 4. The API refuses the webhook: its reason is kept for the admin and logged, secrets are not.
$refusals = array(
	array( 400, array( 'message' => 'Webhook URL must be a valid HTTPS URL.', 'field' => 'url' ), 'Webhook URL must be a valid HTTPS URL.' ),
	array( 403, array( 'message' => 'This store has reached its webhook limit. Please contact support to raise it.' ), 'This store has reached its webhook limit. Please contact support to raise it.' ),
	array( 400, array( 'errors' => array( array( 'message' => "Webhook couldn't be created." ) ) ), "Webhook couldn't be created." ),
	array( 400, array( 'message' => '<script>alert(1)</script><b>Bad</b> ' . str_repeat( 'x', 400 ) ), null ),
	// 1.2.1: "HTTP 502". Core gives a fixed reason for a reply without a message.
	array( 502, 'gateway down', 'API unavailable' ),
);
foreach ( $refusals as $i => $case ) {
	$GLOBALS['t_record'] = array();
	$GLOBALS['t_calls']  = array();
	$GLOBALS['t_list']   = array( 400, array( 'message' => 'No webhooks found.' ) );
	$GLOBALS['t_post']   = array( $case[0], $case[1] );
	$t_log_now();
	$r      = $connect();
	$reason = Registrar::last_error( $core );
	$w      = $writes();
	$log    = $t_log_now();
	if ( null !== $case[2] ) {
		t_ok( "refused with {$case[0]}: not connected, the admin gets \"{$case[2]}\"", false === $r['ok'] && '' === $secret() && $case[2] === $reason );
	} else {
		t_ok( 'refused with markup and a very long message: plain text, at most 200 characters',
			false === $r['ok'] && is_string( $reason ) && '' !== $reason && mb_strlen( $reason ) <= 200 && false === strpos( $reason, '<' ) );
	}
	if ( 0 === $i ) {
		t_ok( 'refusal is logged with the HTTP status and the reason', false !== strpos( $log, 'status=400' ) && false !== strpos( $log, 'Webhook URL must be a valid HTTPS URL.' ) );
		t_ok( 'the log has neither the API key nor the webhook secret', false === strpos( $log, T_KEY ) && isset( $w[0][2]['secret'] ) && false === strpos( $log, $w[0][2]['secret'] ) );
	}
}
$GLOBALS['t_record'] = array();
$GLOBALS['t_list']   = array( 403, array( 'message' => 'Forbidden for this store' ) );
$GLOBALS['t_post']   = null;
$t_log_now();
$connect();
$log = $t_log_now();
// 1.2.1: the admin saw "Forbidden for this store". Core gives "API unavailable" for a list it cannot read and logs the
// provider's message with the HTTP status (Registrar::ensure(), "webhook list failed").
t_ok( 'a refused list call keeps a reason too (core: "API unavailable"; the provider\'s message and status in the log)',
	'API unavailable' === Registrar::last_error( $core ) && false !== strpos( $log, 'status=403' ) && false !== strpos( $log, 'Forbidden for this store' ) );
$GLOBALS['t_list'] = array( 400, array( 'message' => 'No webhooks found.' ) );
t_ok( 'a later success clears the reason', true === $connect()['ok'] && '' === Registrar::last_error( $core ) );

// 5. Core's back-off (guide 6.15: changes are limited per day): a call that is not an administrator's own click
// asks nothing for 5 minutes after a refusal.
$GLOBALS['t_record'] = array();
$GLOBALS['t_post']   = array( 429, array( 'message' => 'Too many webhook URL changes today.' ) );
$connect();
$GLOBALS['t_calls'] = array();
$GLOBALS['t_post']  = null;
$r = Coinsnap_Bitcoin_Crowdfunding::connect_webhook(); // settings saved, first admin page
t_ok( '[6.15] after a refusal, an automatic call within 5 minutes asks the provider nothing', false === $r['ok'] && array() === $GLOBALS['t_calls'] );
$r = $connect();
t_ok( '[6.15] the administrator\'s "Connect webhook" tries again at once', true === $r['ok'] && 1 === count( $writes() ) );

// 6. The webhook 1.2.1 created points to .../v1/webhook (no provider). It is moved once to core's URL with one PUT
// that carries the kept secret (as 1.2.1 sent it on every PUT); core's Registrar then finds it and writes nothing.
$old_url = rtrim( home_url( '/' ), '/' ) . '/wp-json/coinsnap-bitcoin-crowdfunding/v1/webhook';
$GLOBALS['t_record'] = array( 'coinsnap' => array( 'id' => '77', 'secret' => 'secret-of-1.2.1', 'url' => '', 'store_id' => 'STORE1' ) );
t_set_move( array( 'coinsnap' => array( 'id' => '77', 'store' => 'STORE1' ) ) );
$GLOBALS['t_calls']  = array();
$GLOBALS['t_list']   = array( 200, array( array( 'id' => '77', 'enabled' => 1, 'url' => $url, 'events' => array( 'Settled' ) ) ) ); // as the fake shows it after the PUT
$r = $connect();
$w = $writes();
t_ok( '[B3, I1, Review Focus 2] the 1.2.1 webhook: one PUT to its id with the new URL, the Settled event and the kept secret; no POST, no DELETE',
	true === $r['ok'] && 1 === count( $w ) && 'PUT' === $w[0][0] && '/webhooks/77' === $w[0][1] && $url === ( $w[0][2]['url'] ?? '' ) && array( 'Settled' ) === ( $w[0][2]['events'] ?? null ) && 'secret-of-1.2.1' === ( $w[0][2]['secret'] ?? null ) );
t_ok( '[B3] its secret is kept, the record names the new URL, the move is done', 'secret-of-1.2.1' === $secret() && $url === ( $GLOBALS['t_record']['coinsnap']['url'] ?? '' ) && array() === t_move() );
t_ok( '[B3] the old URL is not the new one (the plugin keeps serving it for webhooks on their way)', $old_url !== $url );

// A reply that names another secret: the site keeps the one the provider says it signs with.
$GLOBALS['t_record'] = array( 'coinsnap' => array( 'id' => '79', 'secret' => 'secret-of-1.2.1', 'url' => '', 'store_id' => 'STORE1' ) );
t_set_move( array( 'coinsnap' => array( 'id' => '79', 'store' => 'STORE1' ) ) );
$GLOBALS['t_put']  = array( 200, array( 'id' => '79', 'url' => $url, 'secret' => 'provider-generated-secret' ) );
$GLOBALS['t_list'] = array( 200, array( array( 'id' => '79', 'enabled' => 1, 'url' => $url ) ) );
$connect();
$GLOBALS['t_put'] = null;
t_ok( '[I1] a PUT reply with another secret: that secret is saved', 'provider-generated-secret' === $secret() );

// The move refused (e.g. too many URL changes today): nothing is created, the old webhook and secret keep working,
// and the administrator is told (M8): not "connected", with the provider's reason.
$GLOBALS['t_record'] = array( 'coinsnap' => array( 'id' => '78', 'secret' => 'secret-of-1.2.1', 'url' => '', 'store_id' => 'STORE1' ) );
t_set_move( array( 'coinsnap' => array( 'id' => '78', 'store' => 'STORE1' ) ) );
$GLOBALS['t_calls']  = array();
$GLOBALS['t_put']    = array( 429, array( 'message' => 'Too many webhook URL changes today. Please contact support if you need more.' ) );
$r = $connect();
$w = $writes();
t_ok( '[B3, 6.15] the move refused: no POST, no DELETE, the secret of 1.2.1 stays (the old URL keeps verifying), tried again later',
	1 === count( $w ) && 'PUT' === $w[0][0] && 'secret-of-1.2.1' === $secret() && Registrar::is_connected( $core ) && array( 'coinsnap' ) === array_keys( t_move() ) && false !== get_transient( 'coinsnap_bitcoin_crowdfunding_webhook_move_wait' ) );
t_ok( '[M8] "Connect webhook" answers not connected, with the provider\'s reason; the reason is kept for the settings page',
	false === $r['ok'] && false !== strpos( $r['reason'], 'Too many webhook URL changes today' ) && false !== strpos( Coinsnap_Bitcoin_Crowdfunding_Upgrade::move_error(), 'Too many webhook URL changes today' ) );
$GLOBALS['t_calls'] = array();
Coinsnap_Bitcoin_Crowdfunding::connect_webhook();
t_ok( '[B3] within the hour an automatic call does not ask again', array() === $GLOBALS['t_calls'] );

// The 1.2.1 webhook no longer exists at Coinsnap: forgotten, and core creates ours.
$GLOBALS['t_put']   = array( 400, array( 'message' => "Webhook doesn't exist" ) );
$GLOBALS['t_list']  = array( 400, array( 'message' => 'No webhooks found.' ) );
$GLOBALS['t_calls'] = array();
$r = $connect();
$w = $writes();
t_ok( '[B3] the 1.2.1 webhook is gone at Coinsnap ("Webhook doesn\'t exist"): one PUT, then core creates one webhook (POST)',
	true === $r['ok'] && 2 === count( $w ) && 'PUT' === $w[0][0] && 'POST' === $w[1][0] && array() === t_move() && 'secret-of-1.2.1' !== $secret() && '' === Coinsnap_Bitcoin_Crowdfunding_Upgrade::move_error() );
$GLOBALS['t_put'] = null;

// M1: while the move was pending, core's Registrar (e.g. the BTCPay wizard) created our webhook under a new id. The
// 1.2.1 webhook is then deleted, never moved, so exactly one of ours stays.
$GLOBALS['t_record'] = array( 'coinsnap' => array( 'id' => '101', 'secret' => 'new-secret', 'url' => $url, 'store_id' => 'STORE1' ) );
t_set_move( array( 'coinsnap' => array( 'id' => '80', 'store' => 'STORE1' ) ) );
$GLOBALS['t_calls'] = array();
$GLOBALS['t_list']  = array( 200, array( array( 'id' => '101', 'url' => $url ) ) );
$r = $connect();
$w = $writes();
t_ok( '[M1, 6.15] the record names a newer webhook: the 1.2.1 webhook is deleted (DELETE /webhooks/80), no PUT, no POST; one webhook of ours left',
	true === $r['ok'] && 1 === count( $w ) && array( 'DELETE', '/webhooks/80' ) === array( $w[0][0], $w[0][1] ) && 'new-secret' === $secret() && array() === t_move() );

// M1: a 1.2.1 record without a webhook id, or no usable secret: the 1.2.1 webhook is found by its old URL and deleted
// (its secret is unknown here), then core creates ours.
$GLOBALS['t_record'] = array();
t_set_move( array( 'coinsnap' => array( 'id' => '', 'store' => 'STORE1' ) ) );
$GLOBALS['t_calls'] = array();
$GLOBALS['t_list']  = array( 200, array( array( 'id' => '81', 'url' => $old_url ), array( 'id' => '99', 'url' => 'https://other-plugin.example/hook' ) ) );
$r = $connect();
$w = $writes();
t_ok( '[M1] no id and no secret: the webhook at the 1.2.1 URL is deleted, another plugin\'s is not, then one POST',
	true === $r['ok'] && 2 === count( $w ) && array( 'DELETE', '/webhooks/81' ) === array( $w[0][0], $w[0][1] ) && 'POST' === $w[1][0] && array() === t_move() );

// I2: a saved ngrok_url. On a site that is not local (1.2.1's rule: the site address has no "localhost") the move
// never uses it; on a local site it does, as 1.2.1 did.
$GLOBALS['t_ngrok']  = 'https://tunnel.ngrok.example';
$not_local           = function () { return 'https://shop.example'; };
add_filter( 'site_url', $not_local );
$GLOBALS['t_record'] = array( 'coinsnap' => array( 'id' => '82', 'secret' => 's82', 'url' => '', 'store_id' => 'STORE1' ) );
t_set_move( array( 'coinsnap' => array( 'id' => '82', 'store' => 'STORE1' ) ) );
$GLOBALS['t_calls'] = array();
$GLOBALS['t_list']  = array( 400, array( 'message' => 'No webhooks found.' ) );
Coinsnap_Bitcoin_Crowdfunding_Upgrade::move_old_webhooks();
$w = $writes();
t_ok( '[I2, 6.3] site not local, ngrok_url saved: the move sends the site\'s own URL, not the tunnel',
	1 === count( $w ) && 'PUT' === $w[0][0] && false === strpos( (string) ( $w[0][2]['url'] ?? '' ), 'ngrok' ) && 0 === strpos( (string) ( $w[0][2]['url'] ?? '' ), rtrim( home_url( '/' ), '/' ) ) );
remove_filter( 'site_url', $not_local );
$local = strpos( get_site_url(), 'localhost' ) !== false;
$GLOBALS['t_record'] = array( 'coinsnap' => array( 'id' => '83', 'secret' => 's83', 'url' => '', 'store_id' => 'STORE1' ) );
t_set_move( array( 'coinsnap' => array( 'id' => '83', 'store' => 'STORE1' ) ) );
$GLOBALS['t_calls'] = array();
Coinsnap_Bitcoin_Crowdfunding_Upgrade::move_old_webhooks();
$w = $writes();
t_ok( '[I2] local site (' . ( $local ? 'localhost' : 'NOT local, check skipped' ) . '), ngrok_url saved: the move sends the tunnel URL, as 1.2.1 did',
	! $local || ( 1 === count( $w ) && 0 === strpos( (string) ( $w[0][2]['url'] ?? '' ), 'https://tunnel.ngrok.example/' ) ) );
$GLOBALS['t_ngrok'] = '';

// BTCPay: the same move, with BTCPay's body (authorizedEvents InvoiceSettled) and the kept secret.
$GLOBALS['t_prov']   = 'btcpay';
$burl                = Registrar::url( $core, 'btcpay' );
$GLOBALS['t_record'] = array( 'btcpay' => array( 'id' => 'B9', 'secret' => 'btc-secret-of-1.2.1', 'url' => '', 'store_id' => 'BSTORE' ) );
t_set_move( array( 'btcpay' => array( 'id' => 'B9', 'store' => 'BSTORE' ) ) );
$GLOBALS['t_calls']  = array();
$GLOBALS['t_list']   = array( 200, array( array( 'id' => 'B9', 'url' => $burl ) ) );
$r = $connect();
$w = $writes();
t_ok( '[B3, I1] btcpay: one PUT /webhooks/B9 with the new URL, InvoiceSettled and the kept secret; the secret of 1.2.1 kept',
	true === $r['ok'] && 1 === count( $w ) && 'PUT' === $w[0][0] && '/webhooks/B9' === $w[0][1] && $burl === ( $w[0][2]['url'] ?? '' )
	&& array( 'InvoiceSettled' ) === ( $w[0][2]['authorizedEvents']['specificEvents'] ?? null ) && 'btc-secret-of-1.2.1' === ( $w[0][2]['secret'] ?? null ) && 'btc-secret-of-1.2.1' === $secret( 'btcpay' ) );
// A move marked for another store than the one now in the settings is not done (it is not this store's webhook).
$GLOBALS['t_record'] = array( 'btcpay' => array( 'id' => 'B10', 'secret' => 's', 'url' => '', 'store_id' => 'OLDSTORE' ) );
t_set_move( array( 'btcpay' => array( 'id' => 'B10', 'store' => 'OLDSTORE' ) ) );
$GLOBALS['t_calls']  = array();
$GLOBALS['t_list']   = array( 200, array() );
$connect();
t_ok( '[B3, 6.4] a 1.2.1 webhook of another store is never moved or deleted; core registers for the store in the settings',
	array() === array_filter( $GLOBALS['t_calls'], function ( $c ) { return in_array( $c[0], array( 'PUT', 'DELETE' ), true ); } ) && array() === t_move() );

echo $GLOBALS['t_fail'] ? $GLOBALS['t_fail'] . " failed\n" : "all passed\n";
echo $GLOBALS['t_pass'] . ' passed, ' . $GLOBALS['t_fail'] . " failed\n";
if ( $GLOBALS['t_fail'] ) {
	exit( 1 );
}
