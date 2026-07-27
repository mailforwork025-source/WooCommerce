<?php
/**
 * Frontend display: countdown timer, stock display, backorder notices.
 */

defined('ABSPATH') || exit;

class BC_SR_Frontend {

    public static function init() {
        add_action('wp_enqueue_scripts', array(__CLASS__, 'enqueue_assets'));
        add_action('woocommerce_before_add_to_cart_button', array(__CLASS__, 'render_stock_display'));
        add_action('woocommerce_before_cart', array(__CLASS__, 'render_cart_timer'));
        add_action('woocommerce_before_checkout_form', array(__CLASS__, 'render_cart_timer'));
        add_action('woocommerce_cart_item_name', array(__CLASS__, 'render_cart_item_backorder_notice'), 10, 3);
    }

    public static function enqueue_assets() {
        if (!is_cart() && !is_checkout() && !is_product()) {
            return;
        }

        wp_enqueue_style(
            'bc-sr-frontend',
            BC_SR_PLUGIN_URL . 'assets/css/frontend.css',
            array(),
            BC_SR_VERSION
        );

        wp_enqueue_script(
            'bc-sr-frontend',
            BC_SR_PLUGIN_URL . 'assets/js/frontend.js',
            array('jquery'),
            BC_SR_VERSION,
            true
        );

        $expires = array();
        if (WC()->session) {
            foreach (WC()->cart->get_cart() as $cart_item_key => $item) {
                $exp = WC()->session->get('bc_sr_expires_' . $cart_item_key);
                if ($exp) {
                    $expires[$cart_item_key] = $exp;
                }
            }
        }

        wp_localize_script('bc-sr-frontend', 'bcSrConfig', array(
            'ajaxUrl'       => admin_url('admin-ajax.php'),
            'nonce'         => wp_create_nonce('bc_sr_nonce'),
            'expires'       => $expires,
            'warningSecs'   => intval(get_option('bc_sr_warning_seconds', 120)),
            'expiredMsg'    => __('Your reservation has expired. Please refresh the page.', 'bc-stock-reservation'),
            'warningMsg'    => __('Your reservation expires soon!', 'bc-stock-reservation'),
            'timerLabel'    => __('Reservation expires in:', 'bc-stock-reservation'),
        ));
    }

    public static function render_stock_display() {
        global $product;
        if (!$product) {
            return;
        }

        // Bundle products are handled entirely by
        // BC_SR_Bundle_Frontend::render_bundle_options() and its AJAX
        // availability check, which knows which component options the
        // customer actually selected. This generic single-item path has no
        // visibility into that selection, so calling it for a bundle sends
        // an empty options array to GetBundleAvailability - BC's codeunit
        // then returns its internal "not yet constrained by any component"
        // sentinel (9999999) untouched, as a normal success response. That
        // surfaced as "9,999,999 available now" directly contradicting the
        // bundle box's own "Color is out of stock" message. Bundles must
        // defer to that box entirely rather than run this path at all.
        if (!empty(get_post_meta($product->get_id(), '_bc_bundle_code', true))) {
            return;
        }

        $cart_item = array(
            'product_id' => $product->get_parent_id() ?: $product->get_id(),
            'variation_id' => $product->is_type('variation') ? $product->get_id() : 0,
        );

        $data = BC_SR_Reservation_Manager::get_availability_for_cart_item($cart_item);
        if ($data === false) {
            BC_SR_Reservation_Manager::log_availability_check_failure($cart_item);
            return;
        }
        if (!$data || !BC_SR_Reservation_Manager::reservations_allowed($data)) {
            return;
        }

        $available = floatval($data['available_qty']);
        echo '<div class="bc-sr-stock-display">';
        echo '<span class="bc-sr-available">' . esc_html(
            sprintf(__('%s available now', 'bc-stock-reservation'), number_format($available, 0))
        ) . '</span>';

        if ($available <= 0 && BC_SR_Reservation_Manager::backorders_allowed($data)) {
            echo '<span class="bc-sr-backorder-notice">' .
                esc_html__('This item is available on backorder.', 'bc-stock-reservation') .
                '</span>';
        }
        echo '</div>';
    }

    public static function render_cart_timer() {
        if (!WC()->session || WC()->cart->is_empty()) {
            return;
        }

        $earliest_expiry = null;
        foreach (WC()->cart->get_cart() as $cart_item_key => $item) {
            $exp = WC()->session->get('bc_sr_expires_' . $cart_item_key);
            if ($exp && (!$earliest_expiry || strtotime($exp) < strtotime($earliest_expiry))) {
                $earliest_expiry = $exp;
            }
        }

        if (!$earliest_expiry) {
            return;
        }

        echo '<div id="bc-sr-reservation-timer" class="bc-sr-timer" data-expires="' .
            esc_attr($earliest_expiry) . '">';
        echo '<strong>' . esc_html__('Reservation expires in:', 'bc-stock-reservation') . '</strong> ';
        echo '<span class="bc-sr-countdown">--:--</span>';
        echo '</div>';
    }

    public static function render_cart_item_backorder_notice($name, $cart_item, $cart_item_key) {
        if (!WC()->session) {
            return $name;
        }

        $backorder_qty = WC()->session->get('bc_sr_backorder_' . $cart_item_key);
        if ($backorder_qty && floatval($backorder_qty) > 0) {
            $name .= '<br><small class="bc-sr-item-backorder">' .
                esc_html(sprintf(
                    __('%s on backorder', 'bc-stock-reservation'),
                    number_format(floatval($backorder_qty), 0)
                )) .
                '</small>';
        }

        return $name;
    }
}
