<?php
/**
 * Invoice parity test, run inside a throwaway WordPress with the plugin active:
 *   wp eval-file wp-content/plugins/coinsnap-bitcoin-crowdfunding/tests/parity-test.php
 *
 * tests/fixtures/invoice-body-before.json records what version 1.2.1 does when a visitor starts a
 * donation, for Coinsnap and BTCPay Server and for every kind of donation the form offers: every
 * request it sends to the payment provider (method, URL path, header NAMES, decoded body; for BTCPay
 * also the store payment-methods check before and the invoice payment-methods call after the
 * invoice) and the JSON the REST route returns to the browser. For every case this test creates the
 * same campaign (post type coinsnap-cfs and its post meta), posts the same JSON body to the public
 * route POST coinsnap-bitcoin-crowdfunding/v1/invoice, and compares:
 *   - the provider requests, in order: same number, same method, same URL path, every recorded
 *     header name present (case-insensitive; an extra name is INFO only; header values are never
 *     recorded or printed), and the body;
 *   - the browser JSON: HTTP status and body.
 * Bodies are compared key by key at every depth: every recorded key present with the same value and
 * type; a key that was not recorded fails unless it is in $allowed_new_keys with a reason. The few
 * differences the move to coinsnap-core 1.3.0 brings are named one by one in $accepted_changes (exact
 * difference line, provider, reason; printed as INFO); the recording itself is unchanged.
 * Types: string stays string, number stays number, list stays list. An int and a
 * float compare equal when their values are equal (7000 == 7000.0); a numeric string never equals a
 * number ("5000" != 5000).
 * Placeholders: volatile values are recorded as <orderId>, <invoiceId>, <crowdfundingId>, <version>,
 * <host>, <storeId>. Each placeholder has a pattern, and within one case all fields recorded with
 * the same placeholder must hold the SAME actual value (a placeholder never hides two values);
 * <crowdfundingId>, <version>, <host>, <storeId> and <invoiceId> must also equal the campaign, the
 * plugin version, the configured provider and the invoice this test's fake provider issued.
 * A case fails if the route returns an error or the plugin sends no create-invoice request, and a
 * recorded request with an empty list of header names fails (a recording must name its headers).
 *
 * Response headers (guide fix 5: version 1.2.0 removed a plugin-wide Access-Control-Allow-Origin: *).
 * The request is sent with Origin: https://other.example. What this test can observe in its process:
 * the headers on the WP_REST_Response after the rest_post_dispatch filters (what serve_request()
 * applies; today only Allow), plus headers_list() (always empty under the CLI SAPI). Access-Control-*
 * names must be exactly the recorded ones (today none) and a recorded Access-Control-Allow-Origin
 * must keep its value pattern; other names are INFO. NOT observable here: headers sent with header()
 * (e.g. WordPress core's own CORS headers from rest_pre_serve_request, which over HTTP add
 * Access-Control-Expose-Headers / -Allow-Headers always and -Allow-Origin / -Allow-Methods /
 * -Allow-Credentials when an Origin is sent; recorded for information in the fixture, not compared).
 * To catch a plugin that calls header('Access-Control-…') itself, the plugin's files (tests/ excluded)
 * are scanned for "Access-Control-": the files that contain it must be exactly the recorded ones
 * (today none).
 *
 * Locale: metadata.language is recorded as en_US; the test sets the locale filters to en_US, so it
 * passes on a site in another language.
 *
 * It drives the plugin only through its public surface (the REST route, the campaign post type and
 * its post meta), so it runs unchanged before and after the move to coinsnap-core. The provider is
 * faked by this file's own pre_http_request filter (last priority, so it answers even when another
 * fake is installed); nothing leaves the site. The plugin is configured in ONE place,
 * parity_configure() below; nothing else in this file reads or writes options. Campaign posts and
 * payment rows the test creates are deleted at the end.
 *
 * Another recording can be compared with PARITY_FIXTURE=/path/to/file.json.
 */
// Run from the command line only (php or wp eval-file); a request over HTTP stops here.
if ( 'cli' !== PHP_SAPI ) {
	exit;
}
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * Test credentials (not real). Coinsnap uses the plugin's fixed API address; BTCPay a host that does
 * not exist.
 */
$GLOBALS['parity_credentials'] = array(
	'coinsnap' => array( 'host' => 'app.coinsnap.io', 'store_id' => 'PARITYSTORECS', 'api_key' => 'parity-key-coinsnap' ),
	'btcpay'   => array( 'host' => 'btcpay.parity.test', 'store_id' => 'PARITYSTOREBTC', 'api_key' => 'parity-key-btcpay' ),
);

/**
 * THE ONE PLACE that configures the plugin for a provider. Since the move to coinsnap-core the settings use
 * core's key names (provider -> payment_provider, btcpay_url -> btcpay_host inside
 * coinsnap_bitcoin_crowdfunding_options); the webhook secret is not needed to create an invoice. Settings are
 * supplied through a pre_option filter and never written.
 */
function parity_configure( string $provider ): void {
	$c = $GLOBALS['parity_credentials'];
	$GLOBALS['parity_settings'] = array(
		'payment_provider'  => $provider,
		'coinsnap_store_id' => $c['coinsnap']['store_id'],
		'coinsnap_api_key'  => $c['coinsnap']['api_key'],
		'btcpay_host'       => 'https://' . $c['btcpay']['host'],
		'btcpay_store_id'   => $c['btcpay']['store_id'],
		'btcpay_api_key'    => $c['btcpay']['api_key'],
	);
	if ( empty( $GLOBALS['parity_configured'] ) ) {
		$GLOBALS['parity_configured'] = true;
		add_filter( 'pre_option_coinsnap_bitcoin_crowdfunding_options', function () {
			return $GLOBALS['parity_settings'];
		} );
	}
}

/* Site conditions the recording was made under (not options): the locale the metadata reports. */
$p_site_locale = get_locale();
add_filter( 'locale', function () {
	return 'en_US';
}, PHP_INT_MAX );
add_filter( 'determine_locale', function () {
	return 'en_US';
}, PHP_INT_MAX );
if ( 'en_US' !== $p_site_locale ) {
	echo "INFO site locale $p_site_locale, set to en_US for this run\n";
}

/*
 * Keys that may be new after the migration: 'path' => 'one-line reason'. Paths: 'body.<dotted path>'
 * for any provider request body (e.g. 'body.metadata.someKey'), 'response.<dotted path>' for the
 * JSON returned to the browser.
 */
$allowed_new_keys = array(
	'body.checkout.defaultPaymentMethod' => 'coinsnap-core 1.3.0 always sends checkout.defaultPaymentMethod = LightningNetwork to Coinsnap (decision D5 in the PR)',
);

/*
 * The other differences from the recording that the move to coinsnap-core 1.3.0 brings, each by provider, as an
 * exact pattern of the difference line this test prints, with its reason (the PR lists each one, before/after).
 * A matching line is printed as INFO and does not fail; anything else still fails. The recording is unchanged.
 */
$accepted_changes = array(
	'coinsnap' => array(
		'/^requests\.0\.body\.checkout\.redirectAutomatically: missing \(before true\)$/' =>
			'D5: core sends Coinsnap only the top-level redirectAutomatically (still true, still sent); checkout.redirectAutomatically is a BTCPay field',
	),
	'btcpay'   => array(
		'/^requests\.1\.body\.orderId: missing \(before "<orderId>"\)$/' =>
			'D4: BTCPay Greenfield has no top-level orderId; core sends it as metadata.orderId (same value, still checked), where BTCPay reads it',
		'/^requests\.1\.body\.buyerEmail: missing \(before "[^"]*"\)$/' =>
			'D4: BTCPay Greenfield has no top-level buyerEmail; metadata.buyerEmail (still sent, same value) is where BTCPay reads it',
		'/^requests\.1\.body\.redirectAutomatically: missing \(before true\)$/' =>
			'D4: BTCPay reads checkout.redirectAutomatically (still sent, true); the top-level field is not part of its API',
		'/^requests\.1\.body\.amount: type changed from number to string \(before (\d+), now "\1"\)$/' =>
			'D4: core sends the BTCPay amount as a decimal string ("5000"), the type BTCPay Greenfield documents; same value',
		'/^request [12] \((?:POST|GET) [^)]*\): header Accept not sent$/' =>
			'D4: core does not send Accept to BTCPay (its answers are JSON without it); Content-Type and Authorization are sent',
	),
);

$GLOBALS['p_fail']     = 0;
$GLOBALS['p_pass']     = 0;
$GLOBALS['p_requests'] = array();
$GLOBALS['p_issued']   = array();
$GLOBALS['p_created']  = array( 'posts' => array(), 'invoices' => array() );

function p_ok( $name, $cond, array $details = array() ) {
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $name . "\n";
	if ( ! $cond ) {
		foreach ( $details as $d ) {
			echo "     $d\n";
		}
	}
	$GLOBALS[ $cond ? 'p_pass' : 'p_fail' ]++;
}

$fixture_file = getenv( 'PARITY_FIXTURE' ) ? (string) getenv( 'PARITY_FIXTURE' ) : __DIR__ . '/fixtures/invoice-body-before.json';
$fixture      = json_decode( (string) file_get_contents( $fixture_file ), true );
if ( ! is_array( $fixture ) || empty( $fixture['cases'] ) ) {
	echo "FAIL fixture not readable: $fixture_file\n\n0 passed, 1 failed\n";
	exit( 1 );
}
echo 'Fixture: ' . $fixture_file . "\n";

/* ---------------------------------------------------------------------------------------------
 * Fake provider: records every request and answers like Coinsnap / BTCPay Server. The recording
 * was made with exactly these replies, so the JSON returned to the browser can be compared.
 * ------------------------------------------------------------------------------------------- */
function p_reply( $code, $body ) {
	$headers = class_exists( '\WpOrg\Requests\Utility\CaseInsensitiveDictionary' )
		? new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( array( 'content-type' => 'application/json' ) )
		: array( 'content-type' => 'application/json' );
	return array( 'headers' => $headers, 'body' => wp_json_encode( $body ), 'response' => array( 'code' => $code, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
}

function p_btc( $sats ) {
	return rtrim( rtrim( sprintf( '%.8F', (float) $sats / 100000000 ), '0' ), '.' );
}

function p_fake_provider( $method, $url, $body_raw ) {
	$host = (string) wp_parse_url( $url, PHP_URL_HOST );
	$path = (string) wp_parse_url( $url, PHP_URL_PATH );
	$btcpay = $GLOBALS['parity_credentials']['btcpay']['host'] === $host;
	if ( ! $btcpay && $GLOBALS['parity_credentials']['coinsnap']['host'] !== $host ) {
		return null;
	}
	if ( 'POST' === $method && preg_match( '#/api/v1/stores/[^/]+/invoices$#', $path ) ) {
		$sent = json_decode( (string) $body_raw, true );
		$sent = is_array( $sent ) ? $sent : array();
		$id   = 'parity' . wp_generate_password( 12, false, false );
		$GLOBALS['p_issued'][] = $id;
		$sats = $sent['amount'] ?? 0;
		$inv  = array(
			'id'           => $id,
			'status'       => 'New',
			'amount'       => $btcpay ? (string) $sats : $sats,
			'currency'     => $sent['currency'] ?? null,
			'orderId'      => $sent['orderId'] ?? null,
			'metadata'     => $sent['metadata'] ?? array(),
			'checkoutLink' => 'https://pay.parity.test/i/' . $id,
		);
		if ( ! $btcpay ) { // Coinsnap returns the payment data in the invoice itself.
			$inv += array(
				'createdAt'        => time(),
				'lightningInvoice' => 'lnbcparity' . $id,
				'onchainAddress'   => 'bc1qparityaddress',
				'bip21'            => 'bitcoin:bc1qparityaddress?amount=' . p_btc( $sats ),
				'qrCodes'          => array( 'lightningQR' => 'data:image/png;base64,TE4=', 'bip21QR' => 'data:image/png;base64,QklQMjE=' ),
			);
		} else {
			$inv['createdTime'] = time();
		}
		return p_reply( 200, $inv );
	}
	if ( $btcpay && 'GET' === $method && preg_match( '#/api/v1/stores/[^/]+/payment-methods$#', $path ) ) {
		return p_reply( 200, array( array( 'paymentMethodId' => 'BTC-CHAIN', 'enabled' => true ), array( 'paymentMethodId' => 'BTC-LN', 'enabled' => true ) ) );
	}
	if ( $btcpay && 'GET' === $method && preg_match( '#/api/v1/stores/[^/]+/invoices/([^/]+)/payment-methods$#', $path, $m ) ) {
		return p_reply( 200, array(
			array( 'paymentMethodId' => 'BTC-CHAIN', 'destination' => 'bcrt1qparitybtcpay', 'paymentLink' => 'bitcoin:bcrt1qparitybtcpay?amount=0.0001' ),
			array( 'paymentMethodId' => 'BTC-LN', 'destination' => 'lnbcrtparity' . $m[1], 'paymentLink' => 'lightning:lnbcrtparity' . $m[1] ),
		) );
	}
	return p_reply( 404, array( 'message' => 'parity test: not faked' ) );
}

add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	$method = strtoupper( (string) ( $args['method'] ?? 'GET' ) );
	$body   = $args['body'] ?? '';
	$GLOBALS['p_requests'][] = array(
		'method'       => $method,
		'url'          => (string) $url,
		'header_names' => array_keys( (array) ( $args['headers'] ?? array() ) ),
		'body'         => is_string( $body ) ? $body : wp_json_encode( $body ),
	);
	$reply = p_fake_provider( $method, (string) $url, is_string( $body ) ? $body : '' );
	return null !== $reply ? $reply : new WP_Error( 'http_request_failed', 'parity test: offline' );
}, PHP_INT_MAX, 3 );

register_shutdown_function( function () {
	global $wpdb;
	foreach ( $GLOBALS['p_issued'] as $inv ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test cleanup.
		$wpdb->delete( $wpdb->prefix . 'crowdfunding_payments', array( 'payment_id' => $inv ) );
		// coinsnap-core's payment row and amount record for the invoice (since the move to core).
		$wpdb->delete( $wpdb->prefix . 'coinsnap_crowdfunding_payments', array( 'payment_invoice_id' => $inv ) );
		delete_option( 'coinsnap_core_inv_' . md5( 'coinsnap_bitcoin_crowdfunding_options|' . $inv ) );
	}
	foreach ( $GLOBALS['p_created']['posts'] as $p ) {
		wp_delete_post( $p, true );
	}
} );

/* ---------------------------------------------------------------------------------------------
 * Comparison
 * ------------------------------------------------------------------------------------------- */
const P_PATTERNS = array(
	'orderId'        => 'CRFN_[0-9a-f]{16}',
	'invoiceId'      => 'parity[A-Za-z0-9]{12}',
	'crowdfundingId' => '[0-9]+',
	'version'        => '[0-9][0-9A-Za-z.+-]*',
	'host'           => '[A-Za-z0-9.:-]+',
	'storeId'        => '[A-Za-z0-9_-]+',
);

/**
 * Does an actual string match a recorded string that may hold placeholders? Binds each placeholder
 * to the actual value it stands for; a placeholder bound to a different value elsewhere in the case
 * is reported in $conflicts.
 */
function p_match( string $recorded, string $actual, string $where, array &$bind, array &$conflicts ): bool {
	if ( ! preg_match_all( '/<(' . implode( '|', array_keys( P_PATTERNS ) ) . ')>/', $recorded, $tokens ) ) {
		return $recorded === $actual;
	}
	$parts = preg_split( '/<(?:' . implode( '|', array_keys( P_PATTERNS ) ) . ')>/', $recorded );
	$re    = '';
	foreach ( $parts as $i => $literal ) {
		$re .= preg_quote( $literal, '#' );
		if ( isset( $tokens[1][ $i ] ) ) {
			$re .= '(' . P_PATTERNS[ $tokens[1][ $i ] ] . ')';
		}
	}
	if ( ! preg_match( '#^' . $re . '$#', $actual, $m ) ) {
		return false;
	}
	foreach ( $tokens[1] as $i => $name ) {
		if ( isset( $bind[ $name ] ) && $bind[ $name ]['value'] !== $m[ $i + 1 ] ) {
			$conflicts[] = "<$name> holds two different values: at {$bind[ $name ]['where']} and at $where";
		} elseif ( ! isset( $bind[ $name ] ) ) {
			$bind[ $name ] = array( 'value' => $m[ $i + 1 ], 'where' => $where );
		}
	}
	return true;
}

function p_type( $v ): string {
	if ( is_int( $v ) || is_float( $v ) ) {
		return 'number';
	}
	if ( is_array( $v ) ) {
		return ( array() === $v || array_keys( $v ) === range( 0, count( $v ) - 1 ) ) ? 'list' : 'object';
	}
	return gettype( $v ); // string, boolean, NULL
}

function p_json( $v ): string {
	return (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
}

/** Differences between the recorded and the actual value, one line each. */
function p_diff( $before, $after, string $path, string $allow_prefix, array $allowed, array &$bind, array &$conflicts, array &$out ): void {
	$tb = p_type( $before );
	$ta = p_type( $after );
	if ( 'list' === $tb && array() === $before && 'object' === $ta ) {
		$tb = 'object'; // An empty JSON object decodes like an empty list.
	}
	if ( $tb !== $ta ) {
		$out[] = "$path: type changed from $tb to $ta (before " . p_json( $before ) . ', now ' . p_json( $after ) . ')';
		return;
	}
	if ( 'object' === $tb ) {
		foreach ( $before as $k => $v ) {
			if ( ! array_key_exists( $k, $after ) ) {
				$out[] = "$path.$k: missing (before " . p_json( $v ) . ')';
			} else {
				p_diff( $v, $after[ $k ], "$path.$k", $allow_prefix, $allowed, $bind, $conflicts, $out );
			}
		}
		foreach ( $after as $k => $v ) {
			if ( array_key_exists( $k, $before ) ) {
				continue;
			}
			$allow = $allow_prefix . preg_replace( '/^(?:requests\.\d+\.body|response)\./', '', "$path.$k" );
			if ( isset( $allowed[ $allow ] ) ) {
				echo "INFO new key $path.$k allowed ($allow): {$allowed[ $allow ]}\n";
			} else {
				$out[] = "$path.$k: new key, not in the allow-list as '$allow' (now " . p_json( $v ) . ')';
			}
		}
		return;
	}
	if ( 'list' === $tb ) {
		if ( count( $before ) !== count( $after ) ) {
			$out[] = "$path: " . count( $before ) . ' items before, ' . count( $after ) . ' now';
		}
		foreach ( $before as $i => $v ) {
			if ( array_key_exists( $i, $after ) ) {
				p_diff( $v, $after[ $i ], "$path.$i", $allow_prefix, $allowed, $bind, $conflicts, $out );
			}
		}
		return;
	}
	if ( 'number' === $tb ) {
		$same = (float) $before === (float) $after;
	} elseif ( 'string' === $tb ) {
		$same = p_match( $before, $after, $path, $bind, $conflicts );
	} else {
		$same = $before === $after;
	}
	if ( ! $same ) {
		$out[] = "$path: value changed from " . p_json( $before ) . ' to ' . p_json( $after );
	}
}

/** The difference lines that are not on the accepted list; the accepted ones are printed as INFO. */
function p_accepted( array $problems, array $accepted, string $id ): array {
	$left = array();
	foreach ( $problems as $line ) {
		$reason = null;
		foreach ( $accepted as $re => $why ) {
			if ( preg_match( $re, $line ) ) {
				$reason = $why;
				break;
			}
		}
		if ( null === $reason ) {
			$left[] = $line;
		} else {
			echo "INFO $id: accepted difference: $line -- $reason\n";
		}
	}
	return $left;
}

/** A request body as recorded: null when empty, the decoded JSON, or the raw text. */
function p_body( string $raw ) {
	if ( '' === $raw ) {
		return null;
	}
	$d = json_decode( $raw, true );
	return null === $d && 'null' !== trim( $raw ) ? $raw : $d;
}

$plugin_data    = get_file_data( dirname( __DIR__ ) . '/coinsnap-bitcoin-crowdfunding.php', array( 'Version' => 'Version' ) );
$plugin_version = (string) $plugin_data['Version'];

// The plugin's own files (tests/ excluded) that contain "Access-Control-": exactly the recorded ones.
$p_root  = dirname( __DIR__ );
$p_found = array();
$p_iter  = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $p_root, FilesystemIterator::SKIP_DOTS ) );
foreach ( $p_iter as $file ) {
	$rel = ltrim( str_replace( '\\', '/', substr( $file->getPathname(), strlen( $p_root ) ) ), '/' );
	if ( ! preg_match( '/\.(php|js)$/', $rel ) || preg_match( '#^(tests|\.git|\.superpowers|node_modules)/#', $rel ) ) {
		continue;
	}
	if ( false !== stripos( (string) file_get_contents( $file->getPathname() ), 'Access-Control-' ) ) {
		$p_found[] = $rel;
	}
}
sort( $p_found );
$p_recorded = (array) ( $fixture['source_access_control'] ?? array() );
sort( $p_recorded );
p_ok( 'plugin files containing "Access-Control-" are exactly the recorded ones (' . ( $p_recorded ? implode( ', ', $p_recorded ) : 'none' ) . ')', $p_found === $p_recorded,
	array( 'found: ' . ( $p_found ? implode( ', ', $p_found ) : 'none' ) ) );

foreach ( $fixture['cases'] as $case ) {
	$id       = (string) $case['id'];
	$provider = (string) $case['provider'];
	$cred     = $GLOBALS['parity_credentials'][ $provider ];
	parity_configure( $provider );

	$cf = wp_insert_post( array( 'post_type' => 'coinsnap-cfs', 'post_status' => 'publish', 'post_title' => $case['campaign']['title'] ) );
	$GLOBALS['p_created']['posts'][] = $cf;
	foreach ( $case['campaign']['meta'] as $k => $v ) {
		update_post_meta( $cf, $k, $v );
	}

	$GLOBALS['p_requests'] = array();
	$issued_before         = count( $GLOBALS['p_issued'] );
	$req = new WP_REST_Request( 'POST', '/coinsnap-bitcoin-crowdfunding/v1/invoice' );
	$req->set_header( 'Content-Type', 'application/json' );
	$req->set_header( 'Origin', 'https://other.example' );
	$req->set_body( str_replace( '<crowdfundingId>', (string) $cf, (string) $case['input_json'] ) );
	$res    = rest_do_request( $req );
	$res    = apply_filters( 'rest_post_dispatch', rest_ensure_response( $res ), rest_get_server(), $req ); // as serve_request() does
	$status = $res->get_status();
	$json   = json_decode( (string) wp_json_encode( $res->get_data() ), true ); // what the browser receives
	$issued = array_slice( $GLOBALS['p_issued'], $issued_before );

	p_ok( "$id: route answered " . $case['response']['status'] . ' with an invoice', $status === $case['response']['status'] && 200 === $status && is_array( $json ) && ! empty( $json['id'] ),
		array( "HTTP $status " . p_json( $json ) ) );

	$bind      = array();
	$conflicts = array();

	// Provider requests, in order.
	$sent = array_values( array_filter( $GLOBALS['p_requests'], function ( $r ) use ( $cred ) {
		return wp_parse_url( $r['url'], PHP_URL_HOST ) === $cred['host'];
	} ) );
	foreach ( $GLOBALS['p_requests'] as $r ) {
		if ( wp_parse_url( $r['url'], PHP_URL_HOST ) !== $cred['host'] ) {
			echo "INFO $id: request to another host: " . $r['method'] . ' ' . wp_parse_url( $r['url'], PHP_URL_HOST ) . "\n";
		}
	}
	$creates = array_filter( $sent, function ( $r ) {
		return 'POST' === $r['method'] && preg_match( '#/invoices$#', (string) wp_parse_url( $r['url'], PHP_URL_PATH ) );
	} );
	p_ok( "$id: the plugin sent a create-invoice request", 1 === count( $creates ), array( count( $creates ) . ' create-invoice request(s) sent' ) );

	$recorded = $case['requests'];
	$problems = array();
	if ( count( $recorded ) !== count( $sent ) ) {
		$problems[] = count( $recorded ) . ' provider request(s) recorded, ' . count( $sent ) . ' sent now: ' . implode( ', ', array_map( function ( $r ) {
			return $r['method'] . ' ' . preg_replace( '#/stores/[^/]+#', '/stores/{id}', (string) wp_parse_url( $r['url'], PHP_URL_PATH ) );
		}, $sent ) );
	}
	foreach ( $recorded as $i => $rec ) {
		$label = "request $i (" . $rec['method'] . ' ' . preg_replace( '#^https?://<host>#', '', $rec['url'] ) . ')';
		if ( ! isset( $sent[ $i ] ) ) {
			$problems[] = "$label: not sent";
			continue;
		}
		$r = $sent[ $i ];
		$u = wp_parse_url( $r['url'] );
		$url_now = $u['scheme'] . '://' . $u['host'] . ( isset( $u['port'] ) ? ':' . $u['port'] : '' ) . ( $u['path'] ?? '' ) . ( isset( $u['query'] ) ? '?' . $u['query'] : '' );
		if ( $rec['method'] !== $r['method'] ) {
			$problems[] = "$label: method now " . $r['method'];
		}
		if ( ! p_match( $rec['url'], $url_now, "requests.$i.url", $bind, $conflicts ) ) {
			$problems[] = "$label: URL path now " . preg_replace( '#/stores/[^/]+#', '/stores/{id}', (string) ( $u['path'] ?? '' ) );
		}
		if ( array() === $rec['header_names'] ) {
			$problems[] = "$label: no header names recorded (a recording must name the headers it saw)";
		}
		$now_names = array_map( 'strtolower', $r['header_names'] );
		foreach ( $rec['header_names'] as $h ) {
			if ( ! in_array( strtolower( $h ), $now_names, true ) ) {
				$problems[] = "$label: header $h not sent";
			}
		}
		$extra = array_diff( $now_names, array_map( 'strtolower', $rec['header_names'] ) );
		if ( $extra ) {
			echo "INFO $id: $label: extra header names: " . implode( ', ', $extra ) . "\n";
		}
		p_diff( $rec['body'], p_body( $r['body'] ), "requests.$i.body", 'body.', $allowed_new_keys, $bind, $conflicts, $problems );
	}
	$problems = p_accepted( $problems, $accepted_changes[ $provider ] ?? array(), $id );
	p_ok( "$id: provider requests have the recorded method, URL path, header names and body (every key, value and type)", array() === $problems, $problems );

	// JSON returned to the browser.
	$problems = array();
	p_diff( $case['response']['body'], $json, 'response', 'response.', $allowed_new_keys, $bind, $conflicts, $problems );
	p_ok( "$id: JSON returned to the browser has every recorded key with the same value and type, and no unlisted new key", array() === $problems, $problems );

	// Response headers the test can observe (see the header comment): Access-Control-* exactly as recorded.
	$problems = array();
	$seen     = array();
	foreach ( $res->get_headers() as $name => $value ) {
		$seen[ strtolower( (string) $name ) ] = array( (string) $name, is_array( $value ) ? implode( ', ', $value ) : (string) $value );
	}
	foreach ( headers_list() as $line ) {
		$parts = explode( ':', $line, 2 );
		$seen[ strtolower( trim( $parts[0] ) ) ] = array( trim( $parts[0] ), trim( $parts[1] ?? '' ) );
	}
	$rec_ac = array();
	foreach ( (array) ( $case['response']['access_control'] ?? array() ) as $name => $pattern ) {
		$rec_ac[ strtolower( $name ) ] = array( $name, (string) $pattern );
	}
	foreach ( $seen as $lc => list( $name, $value ) ) {
		if ( 0 === strpos( $lc, 'access-control-' ) && ! isset( $rec_ac[ $lc ] ) ) {
			$problems[] = "response header $name: sent, not recorded (Access-Control-* names must be exactly the recorded ones)";
		}
	}
	foreach ( $rec_ac as $lc => list( $name, $pattern ) ) {
		if ( ! isset( $seen[ $lc ] ) ) {
			$problems[] = "response header $name: recorded, not sent";
		} elseif ( 'access-control-allow-origin' === $lc && ! p_match( $pattern, $seen[ $lc ][1], "response header $name", $bind, $conflicts ) ) {
			$problems[] = "response header $name: value pattern changed (recorded " . p_json( $pattern ) . ')';
		}
	}
	$other = array_diff( array_keys( $seen ), array_map( 'strtolower', (array) ( $case['response']['header_names'] ?? array() ) ) );
	if ( $other ) {
		echo "INFO $id: response header names not recorded (not compared): " . implode( ', ', $other ) . "\n";
	}
	p_ok( "$id: response headers: no Access-Control-* header beyond the recorded ones", array() === $problems, $problems );

	// One value per placeholder, and the values it must be.
	$expect = array(
		'crowdfundingId' => (string) $cf,
		'version'        => $plugin_version,
		'host'           => $cred['host'],
		'storeId'        => $cred['store_id'],
	);
	foreach ( $expect as $name => $value ) {
		if ( isset( $bind[ $name ] ) && $bind[ $name ]['value'] !== $value ) {
			$conflicts[] = "<$name> at {$bind[ $name ]['where']} is not the " . ( 'storeId' === $name ? 'configured store' : "expected value " . p_json( $value ) );
		}
	}
	if ( isset( $bind['invoiceId'] ) && ! in_array( $bind['invoiceId']['value'], $issued, true ) ) {
		$conflicts[] = "<invoiceId> at {$bind['invoiceId']['where']} is not the invoice the provider issued for this case";
	}
	p_ok( "$id: every placeholder stands for one value, the expected one", array() === $conflicts, $conflicts );
}

echo "\n" . $GLOBALS['p_pass'] . ' passed, ' . $GLOBALS['p_fail'] . " failed\n";
if ( $GLOBALS['p_fail'] ) {
	exit( 1 );
}
