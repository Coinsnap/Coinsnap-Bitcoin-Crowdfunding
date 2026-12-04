<?php
/**
 * The update from 1.2.1 (own payment code) to coinsnap-core, with no action by the merchant.
 *
 * @package coinsnap-bitcoin-crowdfunding
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use CoinsnapCore\Admin\SettingsPage;
use CoinsnapCore\Database\PaymentTable;
use CoinsnapCore\Webhook\InvoiceCheck;
use CoinsnapCore\Webhook\Registrar;

/**
 * Runs on plugins_loaded while the option coinsnap_bitcoin_crowdfunding_db_version is below '3' and the running
 * core is usable:
 *  1. settings: provider -> payment_provider, btcpay_url -> btcpay_host (old keys removed, other keys kept); a saved
 *     ngrok_url is removed unless the site is local (1.2.1 used it only then; core uses it everywhere);
 *  2. webhook secrets: coinsnap_bitcoin_crowdfunding_webhook_secrets ("<provider>:<store>" => secret, webhook_id)
 *     -> core's record coinsnap_bitcoin_crowdfunding_webhook (provider => id, secret, url '', store_id), for each
 *     provider whose saved store is the one the secret was made for; the old option is deleted;
 *  3. core's payment table is created and every row of the donation table {prefix}crowdfunding_payments is copied
 *     into it (completed -> paid, pending -> unpaid), 500 rows per request; rows already there are left alone;
 *  4. for every pending row, core's amount record (the sats it asked for), so a payment that arrives after the
 *     update is checked against the amount it was created for;
 *  5. db_version '3'. The donation table stays the plugin's ledger (totals, donor lists, shoutouts).
 * Each step can run again without changing anything. One request at a time runs it (a lock in the options table).
 *
 * Webhooks registered by 1.2.1 point to .../coinsnap-bitcoin-crowdfunding/v1/webhook (no provider at the end),
 * which core's Registrar does not take for this plugin's own route: it would create a second webhook and leave the
 * old one. So the old webhook is moved once (one PUT of the URL, the events and the kept secret), on an
 * administrator's admin page or just before core's BTCPay callback, before the Registrar is asked; a 1.2.1 webhook
 * the saved record does not name is deleted instead. The old URL stays served for webhooks already on their way
 * and for a provider that refused the move (see Coinsnap_Bitcoin_Crowdfunding_Webhooks).
 */
class Coinsnap_Bitcoin_Crowdfunding_Upgrade {

	const DB_VERSION      = '3';
	const VERSION_OPTION  = 'coinsnap_bitcoin_crowdfunding_db_version';
	const SETTINGS_OPTION = 'coinsnap_bitcoin_crowdfunding_options';
	const SECRETS_OPTION  = 'coinsnap_bitcoin_crowdfunding_webhook_secrets';
	const WEBHOOK_OPTION  = 'coinsnap_bitcoin_crowdfunding_webhook';
	const CURSOR_OPTION   = 'coinsnap_bitcoin_crowdfunding_upgrade_cursor';
	/** The 1.2.1 webhooks still to be moved: [ provider => [ 'id' => webhook id ('' = find it by its old URL), 'store' => store ID ] ]. */
	const MOVE_OPTION = 'coinsnap_bitcoin_crowdfunding_webhook_move';
	/** Why the last move was refused (plain text, for the settings page); deleted once every move is done. */
	const MOVE_ERROR = 'coinsnap_bitcoin_crowdfunding_webhook_move_error';
	/** Held while run() copies a batch, so two requests do not copy the same rows; taken over after LOCK_SECONDS. */
	const LOCK_OPTION  = 'coinsnap_bitcoin_crowdfunding_upgrade_lock';
	const LOCK_SECONDS = 120;
	/** After a refused move, wait this long before asking the provider again (guide 6.15: changes are limited per day). */
	const MOVE_WAIT = 'coinsnap_bitcoin_crowdfunding_webhook_move_wait';
	/** Set once core's Registrar checked the webhook on an administrator's first admin page after the update. */
	const CHECKED_OPTION = 'coinsnap_bitcoin_crowdfunding_webhook_checked';
	/** Start of the one-day window for invoices the browser created before 1.2.0 (no row; guide 6.7). */
	const UPGRADED_AT   = 'coinsnap_bitcoin_crowdfunding_security_upgraded_at';
	const LEGACY_WINDOW = DAY_IN_SECONDS;
	const BATCH         = 500;

	/** True while run() writes the settings, so the "settings changed" hook does not register a webhook. */
	public static $running = false;

	/** plugins_loaded: the ledger table, then the move to core when the running core is usable. */
	public static function maybe_run(): void {
		$version = (string) get_option( self::VERSION_OPTION, '' );
		if ( '' === $version || version_compare( $version, '2', '<' ) ) {
			coinsnap_bitcoin_crowdfunding_create_crowdfunding_payments_table();
			$version = (string) get_option( self::VERSION_OPTION, '' );
		}
		if ( version_compare( $version, self::DB_VERSION, '>=' ) || ! coinsnap_bitcoin_crowdfunding_core_ok() ) {
			return;
		}
		self::run();
	}

	public static function run(): void {
		if ( ! self::lock() ) {
			return; // Another request is running this step; the next request goes on where it stops.
		}
		self::$running = true;
		try {
			self::rename_settings();
			self::drop_foreign_ngrok();
			self::carry_webhook_secrets();
			PaymentTable::activate( coinsnap_bitcoin_crowdfunding_core() );
			if ( self::copy_rows() ) {
				update_option( self::VERSION_OPTION, self::DB_VERSION, false );
				delete_option( self::CURSOR_OPTION );
			}
		} finally {
			self::$running = false;
			self::unlock();
		}
	}

	/**
	 * Take the upgrade lock: one row in the options table, inserted only if absent (the database decides, so
	 * two requests at the same moment cannot both get it). A lock older than LOCK_SECONDS (a request that died)
	 * is taken over by exactly one request.
	 */
	public static function lock(): bool {
		global $wpdb;
		$now = (string) time();
		if ( 1 === (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::LOCK_OPTION, $now ) ) ) {
			return true;
		}
		$since = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK_OPTION ) );
		if ( '' === $since || time() - (int) $since < self::LOCK_SECONDS ) {
			return false;
		}
		return 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $now, self::LOCK_OPTION, $since ) );
	}

	public static function unlock(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", self::LOCK_OPTION ) );
	}

	/** The rule of 1.2.1 for ngrok_url: used only when the site address contains "localhost". */
	public static function local_site(): bool {
		return false !== strpos( (string) get_site_url(), 'localhost' );
	}

	/**
	 * 1b. 1.2.1 used a saved ngrok_url only on a local site; core uses it wherever it is saved. A value left from
	 * a site built on localhost and moved to its real address would send the webhook to the tunnel, so it is
	 * removed here when the site is not local (a local site keeps it).
	 */
	private static function drop_foreign_ngrok(): void {
		$o = get_option( self::SETTINGS_OPTION, null );
		if ( ! is_array( $o ) || ! array_key_exists( 'ngrok_url', $o ) || self::local_site() ) {
			return;
		}
		unset( $o['ngrok_url'] );
		update_option( self::SETTINGS_OPTION, $o );
	}

	/** 1. provider -> payment_provider, btcpay_url -> btcpay_host. */
	private static function rename_settings(): void {
		$o = get_option( self::SETTINGS_OPTION, null );
		if ( ! is_array( $o ) || ( ! array_key_exists( 'provider', $o ) && ! array_key_exists( 'btcpay_url', $o ) ) ) {
			return;
		}
		if ( array_key_exists( 'provider', $o ) ) {
			if ( ! isset( $o['payment_provider'] ) ) {
				$o['payment_provider'] = ( 'btcpay' === $o['provider'] ) ? 'btcpay' : 'coinsnap';
			}
			unset( $o['provider'] );
		}
		if ( array_key_exists( 'btcpay_url', $o ) ) {
			if ( ! isset( $o['btcpay_host'] ) ) {
				$o['btcpay_host'] = rtrim( (string) $o['btcpay_url'], '/' );
			}
			unset( $o['btcpay_url'] );
		}
		update_option( self::SETTINGS_OPTION, $o );
	}

	/**
	 * 2. The 1.2.1 secrets -> core's webhook record, and the 1.2.1 webhooks that must be moved to the new URL:
	 * for each provider with a store in the settings, the webhook id the 1.2.1 secret was saved with, or ''
	 * (no usable secret: the webhook is looked up by its old URL and, its secret being unknown, deleted).
	 */
	private static function carry_webhook_secrets(): void {
		$old = get_option( self::SECRETS_OPTION, null );
		if ( null === $old ) {
			return;
		}
		$s      = coinsnap_bitcoin_crowdfunding_settings();
		$record = get_option( self::WEBHOOK_OPTION, array() );
		$record = is_array( $record ) ? $record : array();
		$move   = self::moves();
		foreach ( array( 'coinsnap', 'btcpay' ) as $provider ) {
			$store = trim( (string) ( $s[ $provider . '_store_id' ] ?? '' ) );
			$key   = (string) ( $s[ $provider . '_api_key' ] ?? '' );
			if ( '' === $store || '' === $key || isset( $move[ $provider ] ) ) {
				continue;
			}
			$entry = is_array( $old ) ? ( $old[ $provider . ':' . $store ] ?? null ) : null;
			$id    = is_array( $entry ) ? (string) ( $entry['webhook_id'] ?? '' ) : '';
			if ( ! isset( $record[ $provider ] ) && is_array( $entry ) && is_string( $entry['secret'] ?? null ) && '' !== $entry['secret'] ) {
				$record[ $provider ] = array(
					'id'       => $id,
					'secret'   => $entry['secret'],
					'url'      => '',
					'store_id' => $store,
				);
			}
			$move[ $provider ] = array( 'id' => $id, 'store' => $store );
		}
		if ( array() !== $record ) {
			update_option( self::WEBHOOK_OPTION, $record, false );
		}
		if ( array() !== $move ) {
			update_option( self::MOVE_OPTION, $move, false );
		}
		delete_option( self::SECRETS_OPTION );
		delete_transient( 'coinsnap_bitcoin_crowdfunding_webhook_error' );
		delete_transient( 'coinsnap_bitcoin_crowdfunding_btcpay_state' );
	}

	/**
	 * 3 and 4. Copy the donation rows, BATCH per request, by id. Returns true when every row is done.
	 */
	private static function copy_rows(): bool {
		global $wpdb;
		$ledger = $wpdb->prefix . 'crowdfunding_payments';
		$cursor = (int) get_option( self::CURSOR_OPTION, 0 );
		$wpdb->last_error = '';
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE id > %d ORDER BY id ASC LIMIT %d', $ledger, $cursor, self::BATCH ), ARRAY_A );
		if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
			return false; // Not read: try again on the next request, never mark it done.
		}
		$provider = coinsnap_bitcoin_crowdfunding_settings()['payment_provider'];
		$start    = $cursor;
		$done     = true;
		foreach ( $rows as $row ) {
			if ( ! self::ensure_core_row( $row, $provider ) ) {
				$done = false; // Stop at the first row that could not be written; the next request starts there.
				break;
			}
			$cursor = (int) $row['id'];
		}
		if ( $cursor !== $start ) {
			update_option( self::CURSOR_OPTION, $cursor, false ); // once per batch
		}
		return $done && count( $rows ) < self::BATCH;
	}

	/**
	 * The row of core's payment table for a donation row, and core's amount record for an open donation.
	 * Used by the upgrade, and by the webhook for a row the upgrade has not reached yet (so a payment arriving
	 * during the upgrade is checked like any other). An existing core row is left as it is.
	 *
	 * @param array  $row      Row of {prefix}crowdfunding_payments.
	 * @param string $provider 'coinsnap' or 'btcpay'; '' for the provider chosen in the settings.
	 * @return bool False when the core row could not be written.
	 */
	public static function ensure_core_row( array $row, string $provider = '' ): bool {
		global $wpdb;
		$core       = coinsnap_bitcoin_crowdfunding_core();
		$table      = PaymentTable::table_name( $core );
		$invoice_id = (string) ( $row['payment_id'] ?? '' );
		if ( '' === $invoice_id ) {
			return true;
		}
		$provider = '' !== $provider ? $provider : coinsnap_bitcoin_crowdfunding_settings()['payment_provider'];
		$status   = (string) ( $row['status'] ?? '' );
		$exists   = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE payment_invoice_id = %s', $table, $invoice_id ) );
		if ( null === $exists ) {
			$donor = json_decode( (string) ( $row['donor_data'] ?? '' ), true );
			$d     = ( is_array( $donor ) && is_array( $donor['donor'] ?? null ) ) ? $donor['donor'] : array();
			$name  = trim( (string) ( $d['first_name'] ?? '' ) . ' ' . (string) ( $d['last_name'] ?? '' ) );
			if ( '' === $name ) {
				$name = (string) ( $d['legacy_name'] ?? '' );
			}
			if ( '' === $name ) {
				$name = (string) ( $row['name'] ?? '' );
			}
			$data = array(
				'source_id'          => max( 0, (int) ( $row['crowdfunding_id'] ?? 0 ) ),
				'transaction_id'     => $invoice_id,
				'customer_name'      => mb_substr( sanitize_text_field( $name ), 0, 190 ),
				'customer_email'     => mb_substr( sanitize_email( (string) ( $d['email'] ?? '' ) ), 0, 190 ),
				'amount'             => (float) ( $row['amount'] ?? 0 ),
				'currency'           => (string) ( $row['currency'] ?? 'SATS' ),
				'payment_provider'   => $provider,
				'payment_invoice_id' => $invoice_id,
				'payment_status'     => 'completed' === $status ? 'paid' : ( 'pending' === $status ? 'unpaid' : 'failed' ),
				'payment_url'        => self::merchant_invoice_url( $provider, $invoice_id ),
			);
			$format = array( '%d', '%s', '%s', '%s', '%f', '%s', '%s', '%s', '%s', '%s' );
			if ( ! empty( $row['created_at'] ) ) {
				$data['created_at'] = (string) $row['created_at'];
				$format[]           = '%s';
			}
			if ( false === $wpdb->insert( $table, $data, $format ) ) {
				// Lost a race with another request writing the same invoice: that row is as good.
				if ( null === $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE payment_invoice_id = %s', $table, $invoice_id ) ) ) {
					return false;
				}
			}
		}
		if ( 'pending' === $status && false === get_option( 'coinsnap_core_inv_' . md5( $core->option_key() . '|' . $invoice_id ) ) ) {
			InvoiceCheck::record( $core, $invoice_id, number_format( (float) $row['amount'], 8, '.', '' ), (string) ( $row['currency'] ?? 'SATS' ) );
		}
		return true;
	}

	/**
	 * Where the merchant sees an invoice (the link the 1.2.1 Donations page had): the BTCPay Server of the settings,
	 * or the Coinsnap dashboard.
	 */
	public static function merchant_invoice_url( string $provider, string $invoice_id ): string {
		if ( 'btcpay' === $provider ) {
			$host = rtrim( (string) ( coinsnap_bitcoin_crowdfunding_settings()['btcpay_host'] ?? '' ), '/' );
			return '' === $host ? '' : $host . '/invoices/' . rawurlencode( $invoice_id );
		}
		return 'https://app.coinsnap.io/td/' . rawurlencode( $invoice_id );
	}

	/* ---------------------------------------------------------------------------------------------------------------
	 * The webhook of 1.2.1: moved once to the new URL, then core's Registrar takes over.
	 * ------------------------------------------------------------------------------------------------------------- */

	/** The pending moves, [ provider => [ id, store ] ]. */
	public static function moves(): array {
		$move = get_option( self::MOVE_OPTION, array() );
		$out  = array();
		foreach ( is_array( $move ) ? $move : array() as $provider => $m ) {
			if ( in_array( $provider, array( 'coinsnap', 'btcpay' ), true ) && is_array( $m ) ) {
				$out[ $provider ] = array( 'id' => (string) ( $m['id'] ?? '' ), 'store' => (string) ( $m['store'] ?? '' ) );
			}
		}
		return $out;
	}

	/** Whether the 1.2.1 webhook of this provider still has to be moved before the Registrar may run for it. */
	public static function move_pending( string $provider ): bool {
		return isset( self::moves()[ $provider ] );
	}

	/** Why the last move was refused ('' when none is pending). */
	public static function move_error(): string {
		$e = get_option( self::MOVE_ERROR, '' );
		return is_string( $e ) ? $e : '';
	}

	/** Where 1.2.1 registered its webhook (its rule: the saved ngrok_url only on a local site). */
	public static function old_url(): string {
		$o     = get_option( self::SETTINGS_OPTION, array() );
		$ngrok = is_array( $o ) ? (string) ( $o['ngrok_url'] ?? '' ) : '';
		$path  = 'wp-json/coinsnap-bitcoin-crowdfunding/v1/webhook';
		if ( '' !== $ngrok && self::local_site() ) {
			return rtrim( $ngrok, '/' ) . '/' . $path;
		}
		return rtrim( (string) home_url( '/' ), '/' ) . '/' . $path;
	}

	/** Where the webhook moves to: core's URL; never a saved ngrok_url on a site that is not local. */
	public static function new_url( string $provider ): string {
		$core = coinsnap_bitcoin_crowdfunding_core();
		return self::local_site() ? Registrar::url( $core, $provider ) : (string) rest_url( $core->rest_namespace() . '/webhook/' . $provider );
	}

	/**
	 * Hand the 1.2.1 webhooks over to core, once, before core's Registrar runs for that provider (callers check
	 * manage_options, or a BTCPay callback state core will accept). Only this plugin's own webhook, the one the
	 * 1.2.1 record names (or, without a usable record, the one listed under the 1.2.1 URL), at the store it was
	 * made for, is ever touched:
	 *  - the saved record names it and has its secret: one PUT with the URL, the events and that secret (as 1.2.1
	 *    sent it on every PUT), so the provider signs with the secret the site keeps; a secret in the reply wins;
	 *  - otherwise (its secret is unknown, or the Registrar has meanwhile created our webhook under another id):
	 *    it is deleted, so exactly one webhook of ours stays;
	 *  - the provider no longer has it (Coinsnap 400 "Webhook doesn't exist", 404): forgotten.
	 * Any other answer leaves everything as it is: the old URL keeps receiving, the reason is kept for the
	 * settings page, and the next try is an hour later.
	 */
	public static function move_old_webhooks(): void {
		$move = self::moves();
		if ( array() === $move || false !== get_transient( self::MOVE_WAIT ) || ! coinsnap_bitcoin_crowdfunding_core_ok() ) {
			return;
		}
		$core   = coinsnap_bitcoin_crowdfunding_core();
		$s      = SettingsPage::get_settings_for( $core );
		$all    = get_option( $core->webhook_key(), array() );
		$all    = is_array( $all ) ? $all : array();
		$events = array_values( array_filter( (array) $core->get( 'webhook_events', array() ), 'is_string' ) );
		$error  = '';
		foreach ( $move as $provider => $m ) {
			$btcpay = 'btcpay' === $provider;
			$base   = $btcpay ? rtrim( (string) $s['btcpay_host'], '/' ) : rtrim( (string) ( $s['coinsnap_api_base'] ? $s['coinsnap_api_base'] : 'https://app.coinsnap.io' ), '/' );
			$key    = (string) ( $btcpay ? $s['btcpay_api_key'] : $s['coinsnap_api_key'] );
			$store  = trim( (string) ( $btcpay ? $s['btcpay_store_id'] : $s['coinsnap_store_id'] ) );
			if ( '' === $base || '' === $key || '' === $store || $m['store'] !== $store ) {
				unset( $move[ $provider ] ); // Another store now: its old webhook is not reachable with these credentials.
				continue;
			}
			$api = function ( string $method, string $path, ?array $body = null ) use ( $base, $key, $store, $btcpay ): array {
				$headers = array( 'Authorization' => 'token ' . $key, 'Content-Type' => 'application/json', 'accept' => 'application/json' );
				if ( ! $btcpay ) {
					$headers['X-Api-Key'] = $key;
				}
				$args = array( 'method' => $method, 'headers' => $headers, 'timeout' => 20 );
				if ( null !== $body ) {
					$args['body'] = wp_json_encode( $body );
				}
				$res  = wp_remote_request( $base . '/api/v1/stores/' . rawurlencode( $store ) . '/webhooks' . $path, $args );
				$text = is_wp_error( $res ) ? '' : (string) wp_remote_retrieve_body( $res );
				$json = json_decode( $text, true );
				return array( is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res ), $text, is_array( $json ) ? $json : array() );
			};
			$record = ( isset( $all[ $provider ] ) && is_array( $all[ $provider ] ) ) ? $all[ $provider ] : array();
			$secret = is_string( $record['secret'] ?? null ) ? $record['secret'] : '';
			$fail   = function ( int $code, string $text, array $json, string $what ) use ( $key, $secret, $provider ): string {
				$msg  = is_string( $json['message'] ?? null ) ? $json['message'] : '';
				$safe = ( '' !== $key && false !== strpos( $text, $key ) ) || ( '' !== $secret && false !== strpos( $text, $secret ) ) ? 'refused' : mb_substr( trim( sanitize_text_field( $msg ) ), 0, 200 );
				coinsnap_bitcoin_crowdfunding_log( 'error', 'webhook move failed', '', sprintf( 'provider=%s step=%s status=%d message=%s', $provider, $what, $code, '' !== $safe ? $safe : '-' ) );
				return ( 0 === $code || $code >= 500 ) ? 'API unavailable' : ( '' !== $safe ? $safe : 'refused (HTTP ' . $code . ')' );
			};

			$old_id = $m['id'];
			if ( '' === $old_id ) {
				list( $code, $text, $json ) = $api( 'GET', '' );
				if ( ! $btcpay && 400 === $code && 'No webhooks found.' === ( $json['message'] ?? '' ) ) {
					unset( $move[ $provider ] );
					continue;
				}
				if ( $code < 200 || $code >= 300 || '[' !== substr( ltrim( $text ), 0, 1 ) ) {
					$error = $fail( $code, $text, $json, 'list' );
					continue;
				}
				foreach ( $json as $w ) {
					if ( is_array( $w ) && ( $w['url'] ?? '' ) === self::old_url() && is_string( $w['id'] ?? null ) ) {
						$old_id = $w['id'];
						break;
					}
				}
				if ( '' === $old_id ) {
					unset( $move[ $provider ] ); // Nothing of 1.2.1 left at the provider.
					continue;
				}
			}

			$named = $old_id === (string) ( $record['id'] ?? '' ) && '' !== $secret && ( $record['store_id'] ?? '' ) === $store;
			if ( $named ) {
				$url  = self::new_url( $provider );
				$body = $btcpay
					? array(
						'url'                 => $url,
						'enabled'             => true,
						'automaticRedelivery' => true,
						'authorizedEvents'    => array(
							'everything'     => false,
							'specificEvents' => array_map(
								function ( $e ) {
									return 'New' === $e ? 'InvoiceCreated' : 'Invoice' . $e;
								},
								$events
							),
						),
						'secret'              => $secret,
					)
					: array( 'url' => $url, 'events' => $events, 'secret' => $secret );
				list( $code, $text, $json ) = $api( 'PUT', '/' . rawurlencode( $old_id ), $body );
				if ( $code >= 200 && $code < 300 ) {
					$record['url'] = $url;
					if ( is_string( $json['secret'] ?? null ) && '' !== $json['secret'] && $json['secret'] !== $secret ) {
						$record['secret'] = $json['secret']; // The provider says it signs with this one.
					}
					$all[ $provider ] = $record;
					update_option( $core->webhook_key(), $all, false );
					unset( $move[ $provider ] );
					coinsnap_bitcoin_crowdfunding_log( 'error', 'webhook moved to the new address', '', sprintf( 'provider=%s status=%d', $provider, $code ) );
					continue;
				}
				$gone = ( $btcpay && 404 === $code ) || ( ! $btcpay && 400 === $code && "Webhook doesn't exist" === ( $json['message'] ?? '' ) );
				if ( $gone ) {
					unset( $move[ $provider ] ); // The provider no longer has it: the Registrar creates a new one.
					coinsnap_bitcoin_crowdfunding_log( 'error', 'old webhook not found at the provider', '', sprintf( 'provider=%s status=%d', $provider, $code ) );
					continue;
				}
				$error = $fail( $code, $text, $json, 'move' );
				continue;
			}

			// Its secret is unknown here, or our webhook now has another id: the 1.2.1 webhook is deleted.
			list( $code, $text, $json ) = $api( 'DELETE', '/' . rawurlencode( $old_id ) );
			if ( 404 === $code || ( $code >= 200 && $code < 300 ) || ( ! $btcpay && 400 === $code && "Webhook doesn't exist" === ( $json['message'] ?? '' ) ) ) {
				unset( $move[ $provider ] );
				coinsnap_bitcoin_crowdfunding_log( 'error', 'old webhook deleted (not named by the saved record)', '', sprintf( 'provider=%s status=%d', $provider, $code ) );
				continue;
			}
			$error = $fail( $code, $text, $json, 'delete' );
		}
		if ( '' !== $error ) {
			set_transient( self::MOVE_WAIT, 1, HOUR_IN_SECONDS );
			update_option( self::MOVE_ERROR, $error, false );
		}
		if ( array() === $move ) {
			delete_option( self::MOVE_OPTION );
			delete_option( self::MOVE_ERROR );
		} else {
			update_option( self::MOVE_OPTION, $move, false );
		}
	}
}
