<?php
/**
 * The plugin's coinsnap-core instance, the check that the running core can take payments, the settings and the log.
 *
 * Only one copy of coinsnap-core runs per site: the newest copy bundled by the active Coinsnap plugins, chosen the
 * first time core is used. Call the functions that use core on plugins_loaded or later only, so that every plugin
 * has registered its copy before the choice is made.
 *
 * @package coinsnap-bitcoin-crowdfunding
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'coinsnap_bitcoin_crowdfunding_core' ) ) {
	/**
	 * The plugin's coinsnap-core configuration, created on the first call (plugins_loaded or later).
	 *
	 * The option, REST namespace and BTCPay callback endpoint are the names version 1.2.1 used, so saved settings
	 * and the BTCPay "Generate API key" return address keep working. The webhook record, the payment table and
	 * the log folder are new (the upgrade fills them from the 1.2.1 data).
	 */
	function coinsnap_bitcoin_crowdfunding_core(): \CoinsnapCore\PluginInstance {
		static $core = null;
		if ( null === $core ) {
			$url  = plugin_dir_url( COINSNAP_BITCOIN_CROWDFUNDING_FILE );
			$core = new \CoinsnapCore\PluginInstance(
				array(
					'plugin_name'              => 'Coinsnap Crowdfunding',
					'option_key'               => 'coinsnap_bitcoin_crowdfunding_options',
					'webhook_key'              => 'coinsnap_bitcoin_crowdfunding_webhook',
					'table_suffix'             => 'coinsnap_crowdfunding_payments',
					'source_column'            => 'source_id',
					'rest_namespace'           => 'coinsnap-bitcoin-crowdfunding/v1',
					'menu_slug'                => 'coinsnap-bitcoin-crowdfunding',
					'btcpay_callback_endpoint' => 'crowdfunding-btcpay-settings-callback',
					'btcpay_app_name'          => 'CoinsnapBitcoinCrowdfunding',
					'log_dir_name'             => 'crowdfunding-logs',
					'log_file_name'            => 'crowdfunding.log',
					// The only event 1.2.1 registered and the only one the plugin acts on (BTCPay: InvoiceSettled).
					'webhook_events'           => array( 'Settled' ),
					// What 1.2.1 sends to Coinsnap.
					'referral_code'            => COINSNAP_BITCOIN_CROWDFUNDING_REFERRAL_CODE,
					'text_domain'              => 'coinsnap-bitcoin-crowdfunding',
					'plugin_url'               => $url,
					'plugin_dir'               => plugin_dir_path( COINSNAP_BITCOIN_CROWDFUNDING_FILE ),
					'plugin_icon_url'          => $url . 'assets/images/bitcoin.svg',
					'help_links'               => array(
						array( 'url' => 'https://coinsnap.io/wp-plugins/wp-bitcoin-crowdfunding/', 'label' => 'Documentation' ),
						array( 'url' => 'https://coinsnap.io/en/support/', 'label' => 'Support' ),
						array( 'url' => 'https://app.coinsnap.io', 'label' => 'Coinsnap Dashboard' ),
					),
				)
			);
		}
		return $core;
	}
}

if ( ! function_exists( 'coinsnap_bitcoin_crowdfunding_core_ok' ) ) {
	/**
	 * Whether the running copy of coinsnap-core can take payments for this plugin.
	 *
	 * The plugin needs core 1.3.0 (webhook registrar, payment details, amount records with clean-up). An older copy
	 * bundled by another plugin can still run when that plugin used core before this one was loaded; core then
	 * shows administrators a notice naming that plugin. With such a copy no invoice is created, every webhook is
	 * refused, no webhook is registered and core's admin screens are not shown (core 1.0.0 printed the keys).
	 */
	function coinsnap_bitcoin_crowdfunding_core_ok(): bool {
		return function_exists( 'coinsnap_core_usable' )
			&& coinsnap_core_usable()
			&& version_compare( (string) coinsnap_core_active()['version'], '1.3.0', '>=' )
			&& class_exists( '\\CoinsnapCore\\Webhook\\Registrar' )
			&& method_exists( '\\CoinsnapCore\\Webhook\\InvoiceCheck', 'delete_all' );
	}
}

if ( ! function_exists( 'coinsnap_bitcoin_crowdfunding_settings' ) ) {
	/**
	 * The saved settings under coinsnap-core's key names, without loading core (safe when the core is too old):
	 * payment_provider is 'coinsnap' or 'btcpay'. Values saved by 1.2.1 under its key names (provider, btcpay_url)
	 * are read until the upgrade has renamed them.
	 */
	function coinsnap_bitcoin_crowdfunding_settings(): array {
		$o = get_option( 'coinsnap_bitcoin_crowdfunding_options', array() );
		$o = is_array( $o ) ? $o : array();
		if ( ! isset( $o['payment_provider'] ) && isset( $o['provider'] ) ) {
			$o['payment_provider'] = $o['provider'];
		}
		if ( ! isset( $o['btcpay_host'] ) && isset( $o['btcpay_url'] ) ) {
			$o['btcpay_host'] = $o['btcpay_url'];
		}
		$o['payment_provider'] = ( 'btcpay' === ( $o['payment_provider'] ?? '' ) ) ? 'btcpay' : 'coinsnap';
		return $o;
	}
}

if ( ! function_exists( 'coinsnap_bitcoin_crowdfunding_logger' ) ) {
	/**
	 * The plugin's log (wp-content/uploads/crowdfunding-logs, a per-site file name), at the saved log level.
	 */
	function coinsnap_bitcoin_crowdfunding_logger(): \CoinsnapCore\Util\Logger {
		$settings = \CoinsnapCore\Admin\SettingsPage::get_settings_for( coinsnap_bitcoin_crowdfunding_core() );
		return new \CoinsnapCore\Util\Logger( 'crowdfunding-logs', 'crowdfunding.log', (string) ( $settings['log_level'] ?? 'error' ) );
	}
}

if ( ! function_exists( 'coinsnap_bitcoin_crowdfunding_log' ) ) {
	/**
	 * One line about a webhook or an invoice: a fixed reason, the invoice ID and, for a refused call, the HTTP status
	 * and the provider's message. Never the request body, a key, a secret or a store ID (guide 5, 6.13).
	 * SECURITY and ERROR lines are always written (SECURITY at most 10 a minute, by core); INFO lines only when the
	 * log level is "info" or "debug".
	 *
	 * @param string $level      'security', 'error' or 'info'.
	 * @param string $reason     Fixed reason.
	 * @param string $invoice_id Invoice ID, if any.
	 * @param string $detail     Extra text for 'error' lines (status=... message=...), already free of secrets.
	 */
	function coinsnap_bitcoin_crowdfunding_log( string $level, string $reason, string $invoice_id = '', string $detail = '' ): void {
		if ( ! coinsnap_bitcoin_crowdfunding_core_ok() ) {
			return;
		}
		if ( 'error' !== $level ) {
			\CoinsnapCore\Rest\WebhookHelper::log( coinsnap_bitcoin_crowdfunding_core(), 'security' === $level ? 'security' : 'info', $reason, $invoice_id );
			return;
		}
		$id = substr( (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $invoice_id ), 0, 64 );
		coinsnap_bitcoin_crowdfunding_logger()->error( sprintf( 'ERROR webhook reason=%s invoice=%s', $reason, '' !== $id ? $id : '-' ) . ( '' !== $detail ? ' ' . $detail : '' ) );
	}
}

if ( ! function_exists( 'coinsnap_bitcoin_crowdfunding_check_payment' ) ) {
	/**
	 * Check an amount against the minimum of the payment method, or get that minimum (mode 'calculation'):
	 * coinsnap-core's ExchangeRates::check_payment_data(), with one case of this plugin kept.
	 *
	 * The on-chain minimum is 0.50 EUR and needs an exchange rate. An amount in SATS needs none, so when the
	 * rates cannot be loaded a SATS amount is still checked, against 500 sats (as this plugin always did),
	 * instead of refusing every on-chain donation while the rates service is down.
	 *
	 * @param float  $amount   Amount in $currency (ignored in mode 'calculation').
	 * @param string $currency Currency code.
	 * @param string $provider 'coinsnap', or for BTCPay Server the method in use: 'lightning' or 'bitcoin'.
	 * @param string $mode     'invoice' or 'calculation'.
	 * @return array { result: bool, error?: string, min_value?: float|string, rate?: float|null }
	 */
	function coinsnap_bitcoin_crowdfunding_check_payment( float $amount, string $currency, string $provider = 'coinsnap', string $mode = 'invoice' ): array {
		$currency = strtoupper( $currency );
		$check    = \CoinsnapCore\Util\ExchangeRates::check_payment_data( $amount, $currency, $provider, $mode );
		$no_rates = empty( $check['result'] ) && in_array( $check['error'] ?? '', array( 'ratesLoadingError', 'ratesListError' ), true );
		if ( ! $no_rates || 'bitcoin' !== $provider || 'SATS' !== $currency ) {
			return $check;
		}
		$min_sats = 500.0;
		if ( 'calculation' === $mode ) {
			return array( 'result' => true, 'min_value' => $min_sats, 'rate' => 0.00000001 );
		}
		if ( $amount < $min_sats ) {
			return array( 'result' => false, 'error' => 'amountError', 'min_value' => $min_sats );
		}
		return array( 'result' => true, 'rate' => 0.00000001 );
	}
}
