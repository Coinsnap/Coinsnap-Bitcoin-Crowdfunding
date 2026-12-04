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
 *  1. settings: provider -> payment_provider, btcpay_url -> btcpay_host (old keys removed, other keys kept);
 *  2. webhook secrets: coinsnap_bitcoin_crowdfunding_webhook_secrets ("<provider>:<store>" => secret, webhook_id)
 *     -> core's record coinsnap_bitcoin_crowdfunding_webhook (provider => id, secret, url '', store_id), for each
 *     provider whose saved store is the one the secret was made for; the old option is deleted;
 *  3. core's payment table is created and every row of the donation table {prefix}crowdfunding_payments is copied
 *     into it (completed -> paid, pending -> unpaid), 500 rows per request; rows already there are left alone;
 *  4. for every pending row, core's amount record (the sats it asked for), so a payment that arrives after the
 *     update is checked against the amount it was created for;
 *  5. db_version '3'. The donation table stays the plugin's ledger (totals, donor lists, shoutouts).
 * Each step can run again without changing anything.
 *
 * Webhooks registered by 1.2.1 point to .../coinsnap-bitcoin-crowdfunding/v1/webhook (no provider at the end),
 * which core's Registrar does not take for this plugin's own route: it would create a second webhook and leave the
 * old one. So the old webhook is moved once (one PUT of the URL and the events, its secret kept), on an
 * administrator's admin page, before the Registrar is asked; the old URL stays served for webhooks already on
 * their way (see Coinsnap_Bitcoin_Crowdfunding_Webhooks).
 */
class Coinsnap_Bitcoin_Crowdfunding_Upgrade {

	const DB_VERSION      = '3';
	const VERSION_OPTION  = 'coinsnap_bitcoin_crowdfunding_db_version';
	const SETTINGS_OPTION = 'coinsnap_bitcoin_crowdfunding_options';
	const SECRETS_OPTION  = 'coinsnap_bitcoin_crowdfunding_webhook_secrets';
	const WEBHOOK_OPTION  = 'coinsnap_bitcoin_crowdfunding_webhook';
	const CURSOR_OPTION   = 'coinsnap_bitcoin_crowdfunding_upgrade_cursor';
	/** Providers whose 1.2.1 webhook still points to the old URL: [ provider, ... ]. */
	const MOVE_OPTION = 'coinsnap_bitcoin_crowdfunding_webhook_move';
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
		self::$running = true;
		try {
			self::rename_settings();
			self::carry_webhook_secrets();
			PaymentTable::activate( coinsnap_bitcoin_crowdfunding_core() );
			if ( self::copy_rows() ) {
				update_option( self::VERSION_OPTION, self::DB_VERSION, false );
				delete_option( self::CURSOR_OPTION );
			}
		} finally {
			self::$running = false;
		}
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

	/** 2. The 1.2.1 secrets -> core's webhook record, and which webhooks must still be moved to the new URL. */
	private static function carry_webhook_secrets(): void {
		$old = get_option( self::SECRETS_OPTION, null );
		if ( null === $old ) {
			return;
		}
		$s      = coinsnap_bitcoin_crowdfunding_settings();
		$record = get_option( self::WEBHOOK_OPTION, array() );
		$record = is_array( $record ) ? $record : array();
		$move   = get_option( self::MOVE_OPTION, array() );
		$move   = is_array( $move ) ? $move : array();
		foreach ( array( 'coinsnap', 'btcpay' ) as $provider ) {
			$store = trim( (string) ( $s[ $provider . '_store_id' ] ?? '' ) );
			$entry = ( is_array( $old ) && '' !== $store ) ? ( $old[ $provider . ':' . $store ] ?? null ) : null;
			if ( isset( $record[ $provider ] ) || ! is_array( $entry ) || ! is_string( $entry['secret'] ?? null ) || '' === $entry['secret'] ) {
				continue;
			}
			$record[ $provider ] = array(
				'id'       => (string) ( $entry['webhook_id'] ?? '' ),
				'secret'   => $entry['secret'],
				'url'      => '',
				'store_id' => $store,
			);
			if ( '' !== $record[ $provider ]['id'] && ! in_array( $provider, $move, true ) ) {
				$move[] = $provider;
			}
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
		foreach ( $rows as $row ) {
			if ( ! self::ensure_core_row( $row, $provider ) ) {
				return false; // Stop at the first row that could not be written; the next request starts there.
			}
			$cursor = (int) $row['id'];
			update_option( self::CURSOR_OPTION, $cursor, false );
		}
		return count( $rows ) < self::BATCH;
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

	/** Whether the 1.2.1 webhook of this provider still has to be moved before the Registrar may run for it. */
	public static function move_pending( string $provider ): bool {
		$move = get_option( self::MOVE_OPTION, array() );
		return is_array( $move ) && in_array( $provider, $move, true );
	}

	/**
	 * Move each 1.2.1 webhook to core's URL for its provider: one PUT of the URL and the events (no secret: the
	 * provider keeps the one it signs with, which the upgrade carried over). Runs on an administrator's request only
	 * (callers check manage_options). A webhook the provider no longer has is forgotten (the Registrar creates a new
	 * one); a refused or failed request is tried again after an hour, and until then the old URL keeps receiving.
	 * Only the webhook whose id the saved record holds, for the store it was made for, is touched.
	 */
	public static function move_old_webhooks(): void {
		$move = get_option( self::MOVE_OPTION, array() );
		if ( ! is_array( $move ) || array() === $move || false !== get_transient( self::MOVE_WAIT ) || ! coinsnap_bitcoin_crowdfunding_core_ok() ) {
			return;
		}
		$core   = coinsnap_bitcoin_crowdfunding_core();
		$s      = SettingsPage::get_settings_for( $core );
		$all    = get_option( $core->webhook_key(), array() );
		$all    = is_array( $all ) ? $all : array();
		$events = array_values( array_filter( (array) $core->get( 'webhook_events', array() ), 'is_string' ) );
		foreach ( $move as $i => $provider ) {
			$record = ( isset( $all[ $provider ] ) && is_array( $all[ $provider ] ) ) ? $all[ $provider ] : array();
			$btcpay = 'btcpay' === $provider;
			$base   = $btcpay ? rtrim( (string) $s['btcpay_host'], '/' ) : rtrim( (string) ( $s['coinsnap_api_base'] ? $s['coinsnap_api_base'] : 'https://app.coinsnap.io' ), '/' );
			$key    = (string) ( $btcpay ? $s['btcpay_api_key'] : $s['coinsnap_api_key'] );
			$store  = trim( (string) ( $btcpay ? $s['btcpay_store_id'] : $s['coinsnap_store_id'] ) );
			if ( '' === (string) ( $record['id'] ?? '' ) || ( $record['store_id'] ?? '' ) !== $store || '' === $base || '' === $key || '' === $store ) {
				unset( $move[ $i ] ); // Nothing of ours to move for the store in the settings: the Registrar decides.
				continue;
			}
			$url  = Registrar::url( $core, $provider );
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
				)
				: array( 'url' => $url, 'events' => $events );
			$headers = array( 'Authorization' => 'token ' . $key, 'Content-Type' => 'application/json', 'accept' => 'application/json' );
			if ( ! $btcpay ) {
				$headers['X-Api-Key'] = $key;
			}
			$res  = wp_remote_request(
				$base . '/api/v1/stores/' . rawurlencode( $store ) . '/webhooks/' . rawurlencode( (string) $record['id'] ),
				array( 'method' => 'PUT', 'headers' => $headers, 'timeout' => 20, 'body' => wp_json_encode( $body ) )
			);
			$code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
			$text = is_wp_error( $res ) ? '' : (string) wp_remote_retrieve_body( $res );
			$msg  = json_decode( $text, true );
			$msg  = is_array( $msg ) && is_string( $msg['message'] ?? null ) ? $msg['message'] : '';
			if ( $code >= 200 && $code < 300 ) {
				$record['url']    = $url;
				$all[ $provider ] = $record;
				update_option( $core->webhook_key(), $all, false );
				unset( $move[ $i ] );
				coinsnap_bitcoin_crowdfunding_log( 'error', 'webhook moved to the new address', '', sprintf( 'provider=%s status=%d', $provider, $code ) );
			} elseif ( ( $btcpay && 404 === $code ) || ( ! $btcpay && 400 === $code && "Webhook doesn't exist" === $msg ) ) {
				unset( $move[ $i ] ); // The provider no longer has it: the Registrar creates a new one.
				coinsnap_bitcoin_crowdfunding_log( 'error', 'old webhook not found at the provider', '', sprintf( 'provider=%s status=%d', $provider, $code ) );
			} else {
				set_transient( self::MOVE_WAIT, 1, HOUR_IN_SECONDS );
				$safe = ( '' !== $key && false !== strpos( $text, $key ) ) || false !== strpos( $text, (string) ( $record['secret'] ?? "\0" ) ) ? 'refused' : mb_substr( sanitize_text_field( $msg ), 0, 200 );
				coinsnap_bitcoin_crowdfunding_log( 'error', 'webhook move failed', '', sprintf( 'provider=%s status=%d message=%s', $provider, $code, '' !== $safe ? $safe : '-' ) );
			}
		}
		$move = array_values( $move );
		array() === $move ? delete_option( self::MOVE_OPTION ) : update_option( self::MOVE_OPTION, $move, false );
	}
}
