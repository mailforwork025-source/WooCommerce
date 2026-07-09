<?php
/**
 * WooCommerce cart event handlers.
 */

defined('ABSPATH') || exit;

class BC_SR_Cart_Handler {

    public static function init() {
        add_filter('woocommerce_add_to_cart_validation', array(__CLASS__, 'validate_add_to_cart'), 10, 5);
        add_action('woocommerce_add_to_cart', array(__CLASS__, 'on_add_to_cart'), 10, 6);
        add_action('woocommerce_cart_item_removed', array(__CLASS__, 'on_cart_item_removed'), 10, 2);
        add_action('woocommerce_after_cart_item_quantity_update', array(__CLASS__, 'on_quantity_update'), 10, 4);
        add_filter('woocommerce_get_availability', array(__CLASS__, 'filter_availability'), 10, 2);
        add_filter('woocommerce_get_availability_text', array(__CLASS__, 'filter_availability_text'), 10, 2);
    }

    public static function validate_add_to_cart($passed, $product_id, $quantity, $variation_id = 0, $variations = array()) {
        if (get_option('bc_sr_enable_reservations', 'yes') !== 'yes') {
            return $passed;
        }

        $cart_item = array(
            'product_id' => $product_id,
            'variation_id' => $variation_id,
            'variation' => $variations,
        );

        // Check ONLY transient cache to avoid duplicate API calls during validation
        $mapping = BC_SR_Reservation_Manager::get_bc_mapping($cart_item);
        if (empty($mapping['item_no'])) {
            return $passed;
        }

        $cache_key = 'bc_sr_avail_' . md5(serialize(array(
            $mapping['item_no'],
            $mapping['variant_code'],
            $mapping['location_code'],
            $mapping['uom_code']
        )));

        $availability = get_transient($cache_key);
        if (false !== $availability) {
            if ((float) $availability['available_qty'] < $quantity && !BC_SR_Reservation_Manager::backorders_allowed($availability)) {
                wc_add_notice(__('This product is currently out of stock.', 'bc-stock-reservation'), 'error');
                return false;
            }
        }

        return $passed;
    }

    public static function on_add_to_cart($cart_item_key, $product_id, $quantity, $variation_id, $variation, $cart_item_data) {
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
            wc_add_notice($result['message'] ?? __('Unable to reserve stock.', 'bc-stock-reservation'), 'error');
            return;
        }

        self::store_session_line_state($cart_item_key, $result);
    }

    public static function on_cart_item_removed($cart_item_key, $cart) {
        BC_SR_Reservation_Manager::release_cart_item($cart_item_key);
        self::clear_session_line_state($cart_item_key);
    }

    public static function on_quantity_update($cart_item_key, $quantity, $old_quantity, $cart) {
        $cart_item = $cart->get_cart_item($cart_item_key);
        if (!$cart_item) {
            return;
        }

        $result = BC_SR_Reservation_Manager::reserve_cart_item($cart_item_key, $cart_item, $quantity);
        if (empty($result['success'])) {
            $cart->set_quantity($cart_item_key, $old_quantity, false);
            wc_add_notice($result['message'] ?? __('Unable to update stock reservation.', 'bc-stock-reservation'), 'error');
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

        if ((float) $data['available_qty'] > 0) {
            $availability['availability'] = 'instock';
            $availability['class'] = 'in-stock';
        } elseif (BC_SR_Reservation_Manager::backorders_allowed($data)) {
            $availability['availability'] = 'onbackorder';
            $availability['class'] = 'available-on-backorder';
        } else {
            $availability['availability'] = 'outofstock';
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

    private static function store_session_line_state($cart_item_key, $result) {
        if (!WC()->session) {
            return;
        }
        WC()->session->set('bc_sr_reservation_' . $cart_item_key, sanitize_text_field($result['reservation_id'] ?? ''));
        WC()->session->set('bc_sr_reservation_line_' . $cart_item_key, sanitize_text_field($result['reservation_line_id'] ?? ''));
        WC()->session->set('bc_sr_expires_' . $cart_item_key, $result['expires_at'] ?? '');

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
