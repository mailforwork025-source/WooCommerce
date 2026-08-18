<?php
/**
 * WooCommerce cart event handlers.
 */

defined('ABSPATH') || exit;

class BC_SR_Cart_Handler {

    const BACKORDER_CAP_CONTACT_URL = 'https://wa.me/+97143288500';

    /**
     * Re-entrancy guard for on_quantity_update()'s revert-on-failure path.
     * WC_Cart::set_quantity() fires woocommerce_after_cart_item_quantity_update
     * unconditionally (regardless of $refresh_totals), so reverting a failed
     * reservation by calling set_quantity() re-enters this method for the same
     * cart item key. Without this guard, a persistently-failing reservation
     * causes unbounded recursion between this method and set_quantity().
     */
    private static $reverting = array();

    public static function init() {
        add_filter('woocommerce_add_to_cart_validation', array(__CLASS__, 'validate_add_to_cart'), 10, 5);
        add_action('woocommerce_add_to_cart', array(__CLASS__, 'on_add_to_cart'), 10, 6);
        add_action('woocommerce_cart_item_removed', array(__CLASS__, 'on_cart_item_removed'), 10, 2);
        add_action('woocommerce_after_cart_item_quantity_update', array(__CLASS__, 'on_quantity_update'), 10, 4);
        add_filter('woocommerce_update_cart_validation', array(__CLASS__, 'validate_update_cart'), 10, 4);
        add_filter('woocommerce_get_availability', array(__CLASS__, 'filter_availability'), 10, 2);
        add_filter('woocommerce_get_availability_text', array(__CLASS__, 'filter_availability_text'), 10, 2);
        add_filter('woocommerce_get_cart_item_from_session', array(__CLASS__, 'restore_reservation_cart_item_data'), 10, 2);
        add_action('woocommerce_checkout_process', array(__CLASS__, 'validate_checkout_reservation_expiry'));
    }

    /**
     * The "Reservation expires in:" countdown (BC_SR_Frontend) and its
     * "EXPIRED" state are purely a client-side display - frontend.js never
     * blocks form submission once expired, so nothing previously stopped a
     * customer from completing checkout with a long-dead reservation ID
     * (see order #4863/#4864: a reservation created ~12.5 hours earlier was
     * still used at checkout). This is the actual server-side gate, using
     * the same cached expiry the countdown already displays - no live BC
     * call needed.
     */
    public static function validate_checkout_reservation_expiry() {
        if (get_option('bc_sr_enable_reservations', 'yes') !== 'yes' || !WC()->session || !WC()->cart) {
            return;
        }

        $now = time();
        foreach (WC()->cart->get_cart() as $cart_item_key => $cart_item) {
            // Durable value first (survives the same way bc_sr_reservation_id
            // does), WC session scalar as a fallback for carts predating this.
            $expires = $cart_item['bc_sr_expires_at'] ?? WC()->session->get('bc_sr_expires_' . $cart_item_key);
            if (!$expires) {
                continue;
            }

            $expires_ts = strtotime($expires . ' UTC');
            if ($expires_ts && $expires_ts <= $now) {
                wc_add_notice(__('Your stock reservation for one or more cart items has expired. Please refresh your cart so we can confirm current availability before placing your order.', 'bc-stock-reservation'), 'error');
                return;
            }
        }
    }

    // Custom cart_contents keys aren't auto-restored when WC rebuilds the
    // cart from session storage on a later pageview - must be re-attached
    // here or they vanish before checkout ever sees them.
    public static function restore_reservation_cart_item_data($cart_item, $values) {
        if (isset($values['bc_sr_reservation_id'])) {
            $cart_item['bc_sr_reservation_id'] = $values['bc_sr_reservation_id'];
        }
        if (isset($values['bc_sr_reservation_line_id'])) {
            $cart_item['bc_sr_reservation_line_id'] = $values['bc_sr_reservation_line_id'];
        }
        if (isset($values['bc_sr_expires_at'])) {
            $cart_item['bc_sr_expires_at'] = $values['bc_sr_expires_at'];
        }
        return $cart_item;
    }

    public static function validate_add_to_cart($passed, $product_id, $quantity, $variation_id = 0, $variations = array()) {
        if (get_option('bc_sr_enable_reservations', 'yes') !== 'yes') {
            return $passed;
        }

        // Bundle products are validated entirely by
        // BC_SR_Bundle_Frontend::validate_bundle_add_to_cart() which
        // knows the customer's selected component options and calls
        // GetBundleAvailability with the correct optionTitle/itemNo
        // schema.  Running this generic single-item path for a bundle
        // product would call GetAvailability with the bundle's own
        // product ID (which has no single-item BC mapping), producing
        // a spurious "no property optionTitle" 400 error.
        if (!empty(get_post_meta($product_id, '_bc_bundle_code', true))) {
            return $passed;
        }

        $cart_item = array(
            'product_id' => $product_id,
            'variation_id' => $variation_id,
            'variation' => $variations,
        );

        // Fetched fresh (bypass_cache) on purpose: this gate must never depend
        // on whatever incidentally warmed/left the shared availability cache
        // (e.g. a product page's read-only display check) - it has to reflect
        // BC's current state at the moment of this specific add-to-cart.
        $mapping = BC_SR_Reservation_Manager::get_bc_mapping($cart_item);
        if (empty($mapping['item_no'])) {
            return $passed;
        }

        $availability = BC_SR_Reservation_Manager::get_availability_for_cart_item($cart_item, true);
        if (is_array($availability) && (float) $availability['available_qty'] < $quantity) {
            if (!BC_SR_Reservation_Manager::backorders_allowed($availability)) {
                wc_add_notice(__('This product is currently out of stock.', 'bc-stock-reservation'), 'error');
                return false;
            }
            if (!BC_SR_Reservation_Manager::backorders_within_cap($availability, $quantity)) {
                self::add_backorder_cap_notice();
                return false;
            }
        }

        return $passed;
    }

    public static function validate_update_cart($passed, $cart_item_key, $values, $quantity) {
        if (get_option('bc_sr_enable_reservations', 'yes') !== 'yes' || !$passed) {
            return $passed;
        }

        // Same bundle guard as validate_add_to_cart() — bundle
        // quantity updates go through reserve_cart_item()'s own
        // bundle branch, not this generic single-item path.
        $update_product_id = $values['product_id'] ?? 0;
        if ($update_product_id && !empty(get_post_meta($update_product_id, '_bc_bundle_code', true))) {
            return $passed;
        }

        $cart_item = array(
            'product_id' => $values['product_id'] ?? 0,
            'variation_id' => $values['variation_id'] ?? 0,
            'variation' => $values['variation'] ?? array(),
        );

        // Same reasoning as validate_add_to_cart(): fetched fresh, never from
        // the shared cache, so this gate can't be influenced by unrelated
        // read-only callers (e.g. fpp-delivery-time's display checks).
        $mapping = BC_SR_Reservation_Manager::get_bc_mapping($cart_item);
        if (empty($mapping['item_no'])) {
            return $passed;
        }

        $availability = BC_SR_Reservation_Manager::get_availability_for_cart_item($cart_item, true);
        if (is_array($availability) && (float) $availability['available_qty'] < $quantity) {
            if (!BC_SR_Reservation_Manager::backorders_allowed($availability)) {
                wc_add_notice(__('This product is currently out of stock.', 'bc-stock-reservation'), 'error');
                return false;
            }
            if (!BC_SR_Reservation_Manager::backorders_within_cap($availability, $quantity)) {
                self::add_backorder_cap_notice();
                return false;
            }
        }

        return $passed;
    }

    public static function on_add_to_cart($cart_item_key, $product_id, $quantity, $variation_id, $variation, $cart_item_data) {
        // Bundle products are reserved entirely by
        // BC_SR_Bundle_Frontend::on_bundle_add_to_cart(), hooked on this
        // same woocommerce_add_to_cart action - it calls the same
        // reserve_cart_item()/store_session_line_state() this function
        // uses, so returning here doesn't skip reservation for bundles,
        // it just avoids this generic path reserving them a second time.
        if (!empty(get_post_meta($product_id, '_bc_bundle_code', true))) {
            return;
        }

        $cart_item = WC()->cart ? WC()->cart->get_cart_item($cart_item_key) : null;
        if (!$cart_item) {
            $cart_item = array(
                'product_id' => $product_id,
                'variation_id' => $variation_id,
                'variation' => $variation,
            );
        }

        $result = BC_SR_Reservation_Manager::reserve_cart_item($cart_item_key, $cart_item, $quantity);
        if (empty($result['success'])) {
            WC()->cart->remove_cart_item($cart_item_key);
            if (!empty($result['cap_exceeded'])) {
                self::add_backorder_cap_notice();
            } else {
                wc_add_notice($result['message'] ?? __('Unable to reserve stock.', 'bc-stock-reservation'), 'error');
            }
            return;
        }

        self::store_session_line_state($cart_item_key, $result);
    }

    public static function on_cart_item_removed($cart_item_key, $cart) {
        BC_SR_Reservation_Manager::release_cart_item($cart_item_key);
        self::clear_session_line_state($cart_item_key);
    }

    public static function on_quantity_update($cart_item_key, $quantity, $old_quantity, $cart) {
        if (!empty(self::$reverting[$cart_item_key])) {
            return; // already handling a revert for this item, stop recursion
        }

        $cart_item = $cart->get_cart_item($cart_item_key);
        if (!$cart_item) {
            return;
        }

        $result = BC_SR_Reservation_Manager::reserve_cart_item($cart_item_key, $cart_item, $quantity);
        if (empty($result['success'])) {
            self::$reverting[$cart_item_key] = true;
            try {
                $cart->set_quantity($cart_item_key, $old_quantity, false);
            } finally {
                self::$reverting[$cart_item_key] = false;
            }
            if (!empty($result['cap_exceeded'])) {
                self::add_backorder_cap_notice();
            } else {
                wc_add_notice($result['message'] ?? __('Unable to update stock reservation.', 'bc-stock-reservation'), 'error');
            }
            return;
        }

        self::store_session_line_state($cart_item_key, $result);
    }

    public static function filter_availability($availability, $product) {
        $cart_item = array(
            'product_id' => $product->get_parent_id() ?: $product->get_id(),
            'variation_id' => $product->is_type('variation') ? $product->get_id() : 0,
        );
        $data = BC_SR_Reservation_Manager::get_availability_for_cart_item($cart_item);
        if ($data === false) {
            BC_SR_Reservation_Manager::log_availability_check_failure($cart_item);
            return $availability;
        }
        if (!$data || !BC_SR_Reservation_Manager::reservations_allowed($data)) {
            return $availability;
        }

        // Only ever adjust ['class'] here - ['availability'] was already set
        // by get_availability_text() (filtered via filter_availability_text()
        // below, which already returns the correct human-readable string for
        // every one of these three states). Overwriting it with a raw status
        // keyword ('onbackorder'/'instock'/'outofstock') here destroyed that
        // text - any caller reading $product->get_availability()['availability']
        // for display (e.g. the theme's stock.php) got the keyword instead of
        // words a customer can read.
        if ((float) $data['available_qty'] > 0) {
            $availability['class'] = 'in-stock';
        } elseif (BC_SR_Reservation_Manager::backorders_allowed($data)) {
            $availability['class'] = 'available-on-backorder';
        } else {
            $availability['class'] = 'out-of-stock';
        }

        return $availability;
    }

    public static function filter_availability_text($text, $product) {
        $cart_item = array(
            'product_id' => $product->get_parent_id() ?: $product->get_id(),
            'variation_id' => $product->is_type('variation') ? $product->get_id() : 0,
        );
        $data = BC_SR_Reservation_Manager::get_availability_for_cart_item($cart_item);
        if ($data === false) {
            BC_SR_Reservation_Manager::log_availability_check_failure($cart_item);
            return $text;
        }
        if (!$data || !BC_SR_Reservation_Manager::reservations_allowed($data)) {
            return $text;
        }

        if ((float) $data['available_qty'] > 0) {
            return sprintf(__('%s available', 'bc-stock-reservation'), number_format((float) $data['available_qty'], 0));
        }

        return BC_SR_Reservation_Manager::backorders_allowed($data)
            ? __('Available on backorder', 'bc-stock-reservation')
            : __('Out of stock', 'bc-stock-reservation');
    }

    /**
     * Shown in place of the normal out-of-stock/backorder-failed notice when
     * a request overshoots availability by more than the backorder cap -
     * WooCommerce core notice templates render notices through
     * wp_kses_post(), which permits <a href>, so the button survives; class/
     * target attributes are not guaranteed to survive kses stripping
     * depending on the active theme/WP version and should be spot-checked
     * in a real browser render.
     */
    // Public so BC_SR_Bundle_Frontend::on_bundle_add_to_cart() can reuse the
    // exact same cap-exceeded notice instead of duplicating it - pure
    // visibility change, behavior is untouched.
    public static function add_backorder_cap_notice() {
        wc_add_notice(
            sprintf(
                /* translators: %1$s: opening <a> tag to the WhatsApp contact link, %2$s: closing </a> tag. */
                esc_html__( 'For Larger Quantities, Please Contact Us %1$sContact Us%2$s.', 'bc-stock-reservation' ),
                '<a href="' . esc_url(self::BACKORDER_CAP_CONTACT_URL) . '" class="button" target="_blank" rel="noopener">',
                '</a>'
            ),
            'error'
        );
    }

    // Public so BC_SR_Bundle_Frontend::on_bundle_add_to_cart() can store a
    // bundle reservation's session/cart-item state identically to how a
    // normal item's does - same countdown, checkout-conversion, and
    // backorder-notice behavior for both, with zero duplicated logic.
    // Pure visibility change, behavior is untouched.
    public static function store_session_line_state($cart_item_key, $result) {
        if (!WC()->session) {
            return;
        }
        WC()->session->set('bc_sr_reservation_' . $cart_item_key, sanitize_text_field($result['reservation_id'] ?? ''));
        WC()->session->set('bc_sr_reservation_line_' . $cart_item_key, sanitize_text_field($result['reservation_line_id'] ?? ''));
        WC()->session->set('bc_sr_expires_' . $cart_item_key, $result['expires_at'] ?? '');

        // Durable linkage: lives on the cart item itself, travels with the
        // order line via woocommerce_checkout_create_order_line_item - no
        // session lookup required at checkout time.
        if (WC()->cart && isset(WC()->cart->cart_contents[$cart_item_key])) {
            WC()->cart->cart_contents[$cart_item_key]['bc_sr_reservation_id'] = sanitize_text_field($result['reservation_id'] ?? '');
            WC()->cart->cart_contents[$cart_item_key]['bc_sr_reservation_line_id'] = sanitize_text_field($result['reservation_line_id'] ?? '');
            WC()->cart->cart_contents[$cart_item_key]['bc_sr_expires_at'] = $result['expires_at'] ?? '';
        }

        if (!empty($result['has_backorder'])) {
            WC()->session->set('bc_sr_backorder_' . $cart_item_key, (float) $result['backorder_qty']);
            wc_add_notice(sprintf(__('Note: %s unit(s) will be placed on backorder.', 'bc-stock-reservation'), number_format((float) $result['backorder_qty'], 0)), 'notice');
        } else {
            WC()->session->__unset('bc_sr_backorder_' . $cart_item_key);
        }
    }

    private static function clear_session_line_state($cart_item_key) {
        if (!WC()->session) {
            return;
        }
        WC()->session->__unset('bc_sr_reservation_' . $cart_item_key);
        WC()->session->__unset('bc_sr_reservation_line_' . $cart_item_key);
        WC()->session->__unset('bc_sr_expires_' . $cart_item_key);
        WC()->session->__unset('bc_sr_backorder_' . $cart_item_key);
    }
}
