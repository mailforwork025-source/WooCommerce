<?php
/**
 * Plugin Name: BC Stock Reservation
 * Plugin URI: https://example.com/bc-stock-reservation
 * Description: Stock hold and cart reservation for WooCommerce with Microsoft Dynamics 365 Business Central integration. Works alongside existing BC sync without modifying it.
 * Version: 1.1.0
 * Author: Bornov Engineering
 * Author URI: https://example.com
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * WC requires at least: 7.0
 * WC tested up to: 9.0
 * License: GPL v2 or later
 * Text Domain: bc-stock-reservation
 *
 * == Changelog ==
 *
 * = 1.1.0 - 2026-08-18 =
 * * Reconciles this repo with the version actually deployed to Sandbox -
 *   the two had drifted (combination-blocking-rule frontend, hex/image
 *   priority fix, auto-select-single-option, stock-quantity sync from
 *   BC, and several content/bugfixes were live but never committed).
 * * Add: Bundle Image Mapping frontend wiring - swaps the main product
 *   image based on the customer's full selection across "Affects Image"
 *   option groups, alongside the existing per-option swatch image.
 *
 * = 1.0.3 - 2026-07-16 =
 * * Fix: checkout hook logging now gated behind WP_DEBUG to prevent
 *   unbounded PHP error log growth in production.
 *
 * = 1.0.2 - 2026-07-16 =
 * * Fix: prevents a permanently-failing reservation from retrying
 *   forever - after 24 hours it's flagged once for manual review
 *   instead of generating repeated log entries indefinitely.
 *
 * = 1.0.1 - 2026-07-16 =
 * * Fix: reservation expiry timestamps were being compared using
 *   site-local time instead of UTC, causing valid reservations to
 *   be incorrectly released moments after creation, blocking orders
 *   from completing their automatic stock confirmation.
 *
 * = 1.0.0 =
 * * Initial release.
 */

defined('ABSPATH') || exit;

define('BC_SR_VERSION', '1.1.0');
define('BC_SR_PLUGIN_FILE', __FILE__);
define('BC_SR_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('BC_SR_PLUGIN_URL', plugin_dir_url(__FILE__));

/**
 * Feature flags for Bundle Products and Variable Delivery Timeline.
 *
 * Defined only if not already set, so an environment can override these in
 * its own wp-config.php (e.g. `define('BCSR_ENABLE_BUNDLES', true);` on the
 * BC-published sandbox) without the plugin code itself ever differing
 * between environments - the same plugin ships everywhere, only the
 * environment config decides what's active.
 */
if (!defined('BCSR_ENABLE_BUNDLES')) {
    define('BCSR_ENABLE_BUNDLES', false);
}
if (!defined('BCSR_ENABLE_VARIABLE_TIMELINE')) {
    define('BCSR_ENABLE_VARIABLE_TIMELINE', false);
}

final class BC_Stock_Reservation {

    private static $instance = null;

    public static function instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        $this->includes();
        $this->init_hooks();
    }

    private function includes() {
        require_once BC_SR_PLUGIN_DIR . 'includes/class-bc-sr-database.php';
        require_once BC_SR_PLUGIN_DIR . 'includes/class-bc-sr-secure-settings.php';
        require_once BC_SR_PLUGIN_DIR . 'includes/class-bc-sr-api-client.php';
        require_once BC_SR_PLUGIN_DIR . 'includes/class-bc-sr-session.php';
        require_once BC_SR_PLUGIN_DIR . 'includes/class-bc-sr-reservation-manager.php';
        require_once BC_SR_PLUGIN_DIR . 'includes/class-bc-sr-cart-handler.php';
        require_once BC_SR_PLUGIN_DIR . 'includes/class-bc-sr-checkout-handler.php';
        require_once BC_SR_PLUGIN_DIR . 'includes/class-bc-sr-frontend.php';
        require_once BC_SR_PLUGIN_DIR . 'includes/class-bc-sr-bundle-frontend.php';
        require_once BC_SR_PLUGIN_DIR . 'includes/class-bc-sr-bundle-sync.php';
        require_once BC_SR_PLUGIN_DIR . 'includes/class-bc-sr-delivery-frontend.php';
        require_once BC_SR_PLUGIN_DIR . 'includes/class-bc-sr-admin.php';
        require_once BC_SR_PLUGIN_DIR . 'includes/class-bc-sr-ajax.php';
        require_once BC_SR_PLUGIN_DIR . 'includes/class-bc-sr-sync-adapter.php';
    }

    private function init_hooks() {
        register_activation_hook(__FILE__, array('BC_SR_Database', 'activate'));
        register_deactivation_hook(__FILE__, array('BC_SR_Database', 'deactivate'));

        add_action('admin_init', array('BC_SR_Database', 'maybe_upgrade'));
        // Self-heals missing cron events (e.g. bc_sr_sync_bundles added after
        // this plugin was already active) without requiring a deactivate/
        // reactivate cycle - each call is a cheap wp_next_scheduled() guard.
        add_action('admin_init', array('BC_SR_Database', 'schedule_cron'));
        add_action('before_woocommerce_init', array($this, 'declare_wc_compatibility'));
        add_action('plugins_loaded', array($this, 'on_plugins_loaded'));
        add_action('init', array('BC_SR_Session', 'init'));
    }

    public function declare_wc_compatibility() {
        if (class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil')) {
            \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
            \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__, true);
        }
    }

    public function on_plugins_loaded() {
        if (!class_exists('WooCommerce')) {
            add_action('admin_notices', array($this, 'woocommerce_missing_notice'));
            return;
        }

        BC_SR_Cart_Handler::init();
        BC_SR_Checkout_Handler::init();
        // BC_SR_Database::init(); // TODO: BC_SR_Database has no init() method — its
        // setup is already handled via activate()/maybe_upgrade() in init_hooks().
        // Commented out 2026-07-23 to fix a site-wide fatal error. Remove this line
        // entirely once confirmed unnecessary, or implement init() if it was meant to
        // do something specific.
        BC_SR_Admin::init();
        BC_SR_Frontend::init();
        BC_SR_Bundle_Frontend::init();
        BC_SR_Bundle_Sync::init();
        BC_SR_Delivery_Frontend::init();
        BC_SR_Session::init();
        BC_SR_Ajax::init();
        BC_SR_Sync_Adapter::init();
    }

    public function woocommerce_missing_notice() {
        echo '<div class="error"><p><strong>BC Stock Reservation</strong> requires WooCommerce to be installed and active.</p></div>';
    }
}

function bc_stock_reservation() {
    return BC_Stock_Reservation::instance();
}

bc_stock_reservation();
