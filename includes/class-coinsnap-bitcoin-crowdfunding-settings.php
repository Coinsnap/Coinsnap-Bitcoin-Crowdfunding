<?php
if (! defined('ABSPATH')) {
    exit;
}

use CoinsnapCore\Admin\LogsPage;
use CoinsnapCore\Admin\SettingsPage;
use CoinsnapCore\Admin\TransactionsPage;
use CoinsnapCore\Webhook\Registrar;

/**
 * The plugin's admin menu, opening coinsnap-core's settings, transactions ("Donations") and logs screens under the
 * page addresses of 1.2.1, plus the campaign and donor lists. Saving the settings goes through core's sanitize
 * (an empty key field keeps the stored key, a BTCPay key is checked with BTCPay, a new BTCPay server drops the key).
 */
class Coinsnap_Bitcoin_Crowdfunding_Settings
{
    /** Settings (1.2.1 address and core's), Donations, Logs: the pages that show core's screens. */
    const PAGES = [
        'coinsnap-bitcoin-crowdfunding',
        'coinsnap-bitcoin-crowdfunding-settings',
        'coinsnap-bitcoin-crowdfunding-donation-list',
        'coinsnap-bitcoin-crowdfunding-logs',
    ];
    const OPTION_KEY = 'coinsnap_bitcoin_crowdfunding_options';

    public function __construct()
    {
        add_action('admin_menu', [$this, 'coinsnap_bitcoin_crowdfunding_add_admin_menu']);
        add_action('admin_init', [$this, 'coinsnap_bitcoin_crowdfunding_settings_init']);
        add_filter('coinsnap_core_transaction_sources', [$this, 'transaction_sources'], 10, 2);
        add_filter('coinsnap_core_transaction_source_label', [$this, 'transaction_source_label'], 10, 3);
    }

    function coinsnap_bitcoin_crowdfunding_add_admin_menu(){

        // Menu icon, source in assets/images/menu-icon.svg. WordPress recolours a menu icon by rewriting
        // double-quoted fill attributes only, so the outline sits in a mask and the painted rect takes the colour.
        $menu_icon = 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHdpZHRoPSIyMCIgaGVpZ2h0PSIyMCIgdmlld0JveD0iMCAwIDI0IDI0Ij48bWFzayBpZD0ibSI+PGcgZmlsbD0nbm9uZScgc3Ryb2tlPScjZmZmJyBzdHJva2Utd2lkdGg9JzEuOScgc3Ryb2tlLWxpbmVjYXA9J3JvdW5kJyBzdHJva2UtbGluZWpvaW49J3JvdW5kJz48Y2lyY2xlIGN4PSIxMiIgY3k9IjciIHI9IjMiLz48cGF0aCBkPSJNNi41IDIwdi0yYTUuNSA1LjUgMCAwIDEgMTEgMHYyTTUuNSA1YTIuNSAyLjUgMCAwIDAgMCA1TTE4LjUgNWEyLjUgMi41IDAgMCAxIDAgNU01IDEzYTQgNCAwIDAgMC0zIDR2Mk0xOSAxM2E0IDQgMCAwIDEgMyA0djIiLz48L2c+PC9tYXNrPjxyZWN0IHdpZHRoPSIyNCIgaGVpZ2h0PSIyNCIgZmlsbD0iI2E3YWFhZCIgbWFzaz0idXJsKCNtKSIvPjwvc3ZnPg==';
        add_menu_page(
            __('Coinsnap Crowdfunding','coinsnap-bitcoin-crowdfunding'),
            __('Coinsnap Crowdfunding','coinsnap-bitcoin-crowdfunding'),
            'manage_options',
            'coinsnap-bitcoin-crowdfunding',
            [$this, 'render_settings_page'],
            $menu_icon,
            100.04 // One block for all Coinsnap plugins: Paywall .01, Donation .02, Invoice Form .03, Crowdfunding .04, Booking Form .05, Pay-per-comment .06, Voting .07.
        );

        add_submenu_page(
            'coinsnap-bitcoin-crowdfunding',
            __('Settings','coinsnap-bitcoin-crowdfunding'),
            __('Settings','coinsnap-bitcoin-crowdfunding'),
            'manage_options',
            'coinsnap-bitcoin-crowdfunding',
            [$this, 'render_settings_page']
        );

        add_submenu_page(
            'coinsnap-bitcoin-crowdfunding',
            __('Donations','coinsnap-bitcoin-crowdfunding'),
            __('Donations','coinsnap-bitcoin-crowdfunding'),
            'manage_options',
            'coinsnap-bitcoin-crowdfunding-donation-list',
            [$this, 'render_donations_page']
        );

        add_submenu_page(
            'coinsnap-bitcoin-crowdfunding',
            __('Crowdfundings','coinsnap-bitcoin-crowdfunding'),
            __('Crowdfundings','coinsnap-bitcoin-crowdfunding'),
            'manage_options',
            'edit.php?post_type=coinsnap-cfs'
        );

        add_submenu_page(
            'coinsnap-bitcoin-crowdfunding',
            __('Donor Information','coinsnap-bitcoin-crowdfunding'),
            __('Donor Information','coinsnap-bitcoin-crowdfunding'),
            'manage_options',
            'edit.php?post_type=coinsnap-cf-donors'
        );

        add_submenu_page(
            'coinsnap-bitcoin-crowdfunding',
            __('Logs','coinsnap-bitcoin-crowdfunding'),
            __('Logs','coinsnap-bitcoin-crowdfunding'),
            'manage_options',
            'coinsnap-bitcoin-crowdfunding-logs',
            [$this, 'render_logs_page']
        );

        // Not in the menu: core sends the administrator to admin.php?page=<menu slug>-settings after the BTCPay
        // "Generate API key" step and from its setup notice. That address forwards to the settings page.
        $alias = add_submenu_page(
            '',
            __('Settings','coinsnap-bitcoin-crowdfunding'),
            __('Settings','coinsnap-bitcoin-crowdfunding'),
            'manage_options',
            'coinsnap-bitcoin-crowdfunding-settings',
            '__return_null'
        );
        if ($alias) {
            add_action('load-' . $alias, function () {
                wp_safe_redirect(admin_url('admin.php?page=coinsnap-bitcoin-crowdfunding'));
                exit;
            });
        }
    }

    /** Core's settings registration, and the webhook check once after the update. */
    function coinsnap_bitcoin_crowdfunding_settings_init(){
        if (!coinsnap_bitcoin_crowdfunding_core_ok()) {
            return;
        }
        SettingsPage::register_for(coinsnap_bitcoin_crowdfunding_core());
        $this->maybe_check_webhook_once();
    }

    /**
     * On an administrator's admin page (not AJAX, not admin-post), once after the update to coinsnap-core: the
     * webhook of 1.2.1 is moved to the new address (one PUT, its secret kept), then core's Registrar lists the
     * provider's webhooks and keeps ours (no write) or connects it when the provider has none of ours. Never on a
     * visitor's request and only once (guide 6.15: no registration on every page view); a refused move is tried
     * again at most once an hour.
     */
    private function maybe_check_webhook_once(): void
    {
        global $pagenow;
        if (wp_doing_ajax() || 'admin-post.php' === $pagenow || !current_user_can('manage_options')) {
            return;
        }
        $core = coinsnap_bitcoin_crowdfunding_core();
        if (!SettingsPage::is_configured($core)) {
            return;
        }
        Coinsnap_Bitcoin_Crowdfunding_Upgrade::move_old_webhooks();
        $provider = coinsnap_bitcoin_crowdfunding_settings()['payment_provider'];
        if (get_option(Coinsnap_Bitcoin_Crowdfunding_Upgrade::CHECKED_OPTION) || Coinsnap_Bitcoin_Crowdfunding_Upgrade::move_pending($provider)) {
            return;
        }
        update_option(Coinsnap_Bitcoin_Crowdfunding_Upgrade::CHECKED_OPTION, '1', false);
        Registrar::ensure($core);
    }

    /** Core's settings page, with the webhook status and the "Check and connect webhook" button of 1.2.1. */
    public function render_settings_page(): void
    {
        if ($this->render_core_unavailable()) {
            return;
        }
        $core = coinsnap_bitcoin_crowdfunding_core();
        settings_errors(self::OPTION_KEY);
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only
        $cf_webhook = isset($_GET['cf_webhook']) ? sanitize_key(wp_unslash($_GET['cf_webhook'])) : '';
        if ($cf_webhook === 'ok') {
            echo '<div class="notice notice-success"><p>' . esc_html__('Webhook connected.', 'coinsnap-bitcoin-crowdfunding') . '</p></div>';
        } elseif ($cf_webhook === 'failed') {
            $reason = Coinsnap_Bitcoin_Crowdfunding_Upgrade::move_pending(coinsnap_bitcoin_crowdfunding_settings()['payment_provider'])
                ? Coinsnap_Bitcoin_Crowdfunding_Upgrade::move_error() : Registrar::last_error($core);
            echo '<div class="notice notice-error"><p>' . esc_html__('Could not connect the webhook. Check the store ID and API key.', 'coinsnap-bitcoin-crowdfunding')
                . ($reason !== '' ? ' ' . esc_html($reason) : '') . '</p></div>';
        }
        $provider = coinsnap_bitcoin_crowdfunding_settings()['payment_provider'];
        if (SettingsPage::is_configured($core) && Coinsnap_Bitcoin_Crowdfunding_Upgrade::move_pending($provider)) {
            // The 1.2.1 webhook was not moved to the new address yet: donations are still confirmed through the old
            // address, but the provider refused the change. Say so, with its reason, instead of "connected".
            $url = wp_nonce_url(admin_url('admin-post.php?action=coinsnap_bitcoin_crowdfunding_register_webhook'), 'coinsnap_bitcoin_crowdfunding_register_webhook');
            $why = Coinsnap_Bitcoin_Crowdfunding_Upgrade::move_error();
            echo '<div class="notice notice-warning inline"><p>'
                . esc_html__('Webhook: still at the address of the previous version. Donations are confirmed, but the payment provider has not accepted the move to the new address yet; it is tried again every hour.', 'coinsnap-bitcoin-crowdfunding')
                . ($why !== '' ? ' ' . esc_html(sprintf(
                    /* translators: %s: reason given by the payment provider */
                    __('Reason: %s', 'coinsnap-bitcoin-crowdfunding'), $why)) : '')
                . ' <a class="button" id="check_connection_coinsnap_button" href="' . esc_url($url) . '">' . esc_html__('Try again now', 'coinsnap-bitcoin-crowdfunding') . '</a></p></div>';
        } elseif (SettingsPage::is_configured($core)) {
            $connected = Registrar::is_connected($core);
            $url = wp_nonce_url(admin_url('admin-post.php?action=coinsnap_bitcoin_crowdfunding_register_webhook'), 'coinsnap_bitcoin_crowdfunding_register_webhook');
            echo '<div class="notice ' . ($connected ? 'notice-info' : 'notice-warning') . ' inline"><p>'
                . esc_html($connected ? __('Webhook: connected', 'coinsnap-bitcoin-crowdfunding') : __('Webhook: not connected', 'coinsnap-bitcoin-crowdfunding'))
                . ' <a class="button" id="check_connection_coinsnap_button" href="' . esc_url($url) . '">' . esc_html__('Check and connect webhook', 'coinsnap-bitcoin-crowdfunding') . '</a></p></div>';
        }
        SettingsPage::render_page_for($core);
    }

    /** Core's transactions page: the donations of {prefix}coinsnap_crowdfunding_payments, campaigns as sources. */
    public function render_donations_page(): void
    {
        if ($this->render_core_unavailable()) {
            return;
        }
        TransactionsPage::render_page_for(coinsnap_bitcoin_crowdfunding_core());
    }

    /** Core's logs page (wp-content/uploads/crowdfunding-logs). */
    public function render_logs_page(): void
    {
        if ($this->render_core_unavailable()) {
            return;
        }
        LogsPage::render_page_for(coinsnap_bitcoin_crowdfunding_core(), coinsnap_bitcoin_crowdfunding_logger());
    }

    /**
     * With a core copy that cannot take payments, its screens are not shown (core 1.0.0 printed the keys).
     *
     * @return bool True when the page was answered with the notice instead.
     */
    private function render_core_unavailable(): bool
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Sorry, you are not allowed to access this page.', 'coinsnap-bitcoin-crowdfunding'), 403);
        }
        if (coinsnap_bitcoin_crowdfunding_core_ok()) {
            return false;
        }
        echo '<div class="wrap"><h1>' . esc_html__('Coinsnap Crowdfunding', 'coinsnap-bitcoin-crowdfunding') . '</h1><p>'
            . esc_html__('This page needs a newer Coinsnap payment library than the one running on this site. See the notice above.', 'coinsnap-bitcoin-crowdfunding')
            . '</p></div>';
        return true;
    }

    /**
     * Campaigns as sources on core's transactions page (only for this plugin's instance).
     *
     * @param array $sources  Sources so far.
     * @param mixed $instance Core's plugin instance the page is for.
     */
    public function transaction_sources($sources, $instance = null)
    {
        if (!$instance instanceof \CoinsnapCore\PluginInstance || self::OPTION_KEY !== $instance->option_key()) {
            return $sources;
        }
        $sources = is_array($sources) ? $sources : [];
        foreach (get_posts(['post_type' => 'coinsnap-cfs', 'post_status' => 'any', 'posts_per_page' => -1, 'orderby' => 'title', 'order' => 'ASC']) as $cf) {
            $sources[] = ['id' => (int) $cf->ID, 'title' => '' !== $cf->post_title ? $cf->post_title : '#' . $cf->ID];
        }
        return $sources;
    }

    /**
     * A campaign's title as the source label on core's transactions page (only for this plugin's instance).
     *
     * @param string $label     Label so far.
     * @param mixed  $source_id Campaign ID.
     * @param mixed  $instance  Core's plugin instance the page is for.
     */
    public function transaction_source_label($label, $source_id, $instance = null)
    {
        if (!$instance instanceof \CoinsnapCore\PluginInstance || self::OPTION_KEY !== $instance->option_key()) {
            return $label;
        }
        $cf = get_post((int) $source_id);
        return ($cf && 'coinsnap-cfs' === $cf->post_type && '' !== $cf->post_title) ? $cf->post_title : $label;
    }
}
new Coinsnap_Bitcoin_Crowdfunding_Settings();
