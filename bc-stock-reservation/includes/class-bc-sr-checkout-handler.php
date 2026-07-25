<?php
/**
 * Checkout event handlers.
 */

defined('ABSPATH') || exit;

class BC_SR_Checkout_Handler {

    public static function init() {
        add_action('woocommerce_checkout_order_processed', array(__CLASS__, 'on_order_processed'), 10, 3);
        add_action('woocommerce_store_api_checkout_order_processed', array(__CLASS__, 'on_store_api_order_processed'), 10, 1);
        add_action('woocommerce_checkout_create_order_line_item', array(__CLASS__, 'add_reservation_meta'), 10, 4);
        add_action('woocommerce_thankyou', array(__CLASS__, 'on_thankyou'), 10, 1);
    }

    public static function on_order_processed($order_id, $posted_data, $order) {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log(sprintf('[BC_SR HOOK-FIRED] woocommerce_checkout_order_processed order_id=%d', $order_id));
        }
        BC_SR_Admin::trace(sprintf('woocommerce_checkout_order_processed fired order_id=%d', $order_id));
        BC_SR_Reservation_Manager::convert_to_pending_order($order_id);
    }

    public static function on_store_api_order_processed($order) {
        if ($order instanceof WC_Order) {
            BC_SR_Admin::trace(sprintf('woocommerce_store_api_checkout_order_processed fired order_id=%d', $order->get_id()));
            BC_SR_Reservation_Manager::convert_to_pending_order($order->get_id());
        }
    }

    public static function add_reservation_meta($item, $cart_item_key, $values, $order) {
        if (!WC()->session) {
            return;
        }

        $reservation_id = WC()->session->get('bc_sr_reservation_' . $cart_item_key);
        $reservation_line_id = WC()->session->get('bc_sr_reservation_line_' . $cart_item_key);
        $backorder_qty = WC()->session->get('bc_sr_backorder_' . $cart_item_key);

        if ($reservation_id) {
            $item->add_meta_data('_bc_sr_cart_item_key', $cart_item_key, true);
            $item->add_meta_data('_bc_sr_reservation_id', $reservation_id, true);
        }
        if ($reservation_line_id) {
            $item->add_meta_data('_bc_sr_reservation_line_id', $reservation_line_id, true);
        }
        if ($backorder_qty && (float) $backorder_qty > 0) {
            $item->add_meta_data('_bc_backorder_qty', (float) $backorder_qty, true);
            $item->add_meta_data(__('Backorder Quantity', 'bc-stock-reservation'), number_format((float) $backorder_qty, 0), true);
        }
    }

    public static function on_thankyou($order_id) {
        if (!$order_id || !WC()->session || !WC()->cart) {
            return;
        }

        foreach (WC()->cart->get_cart() as $cart_item_key => $item) {
            WC()->session->__unset('bc_sr_reservation_' . $cart_item_key);
            WC()->session->__unset('bc_sr_reservation_line_' . $cart_item_key);
            WC()->session->__unset('bc_sr_expires_' . $cart_item_key);
            WC()->session->__unset('bc_sr_backorder_' . $cart_item_key);
        }
    }
}
