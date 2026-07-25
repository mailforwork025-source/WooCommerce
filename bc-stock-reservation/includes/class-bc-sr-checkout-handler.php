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
        self::maybe_send_backorder_notification($order);
    }

    public static function on_store_api_order_processed($order) {
        if ($order instanceof WC_Order) {
            BC_SR_Admin::trace(sprintf('woocommerce_store_api_checkout_order_processed fired order_id=%d', $order->get_id()));
            BC_SR_Reservation_Manager::convert_to_pending_order($order->get_id());
            self::maybe_send_backorder_notification($order);
        }
    }

    /**
     * Fires once per order, at whichever checkout flow (classic or
     * Store API/Blocks) completes it - _bc_backorder_qty line-item meta is
     * already populated by add_reservation_meta() below by this point, so
     * no extra lookups are needed. Deliberately does NOT wait for
     * create_backorders_for_confirmed_order()/confirm_sync(), which only
     * runs later via an async BC round-trip and could delay or, on sync
     * failure, never fire the notification at all.
     */
    private static function maybe_send_backorder_notification($order) {
        if (!$order instanceof WC_Order) {
            return;
        }
        if ($order->get_meta('_bc_sr_backorder_email_sent', true) === 'yes') {
            return;
        }

        $backordered_items = self::get_backordered_line_items($order);
        if (empty($backordered_items)) {
            return;
        }

        $recipients = BC_SR_Admin::get_backorder_notification_emails();
        if (empty($recipients)) {
            BC_SR_Admin::trace(sprintf('backorder email order_id=%d SKIPPED: no valid recipient configured', $order->get_id()));
            return;
        }

        $subject = sprintf(
            /* translators: 1: site name, 2: order number */
            __('[%1$s] Backorder on order #%2$s', 'bc-stock-reservation'),
            get_bloginfo('name'),
            $order->get_order_number()
        );

        $lines = array();
        $lines[] = sprintf(__('Order #%s contains item(s) placed on backorder.', 'bc-stock-reservation'), $order->get_order_number());
        $lines[] = sprintf(__('Customer: %s', 'bc-stock-reservation'), $order->get_formatted_billing_full_name());
        $lines[] = sprintf(__('Order admin link: %s', 'bc-stock-reservation'), $order->get_edit_order_url());
        $lines[] = '';
        $lines[] = __('Backordered items:', 'bc-stock-reservation');
        foreach ($backordered_items as $item) {
            $lines[] = sprintf(
                '- %1$s x %2$s (SKU: %3$s, BC item: %4$s)',
                $item['name'],
                number_format($item['qty'], 0),
                $item['sku'] ?: __('n/a', 'bc-stock-reservation'),
                $item['bc_item_no'] ?: __('n/a', 'bc-stock-reservation')
            );
        }
        $body = implode("\n", $lines);

        $sent = wp_mail($recipients, $subject, $body);

        if ($sent) {
            $order->update_meta_data('_bc_sr_backorder_email_sent', 'yes');
            $order->save();
            BC_SR_Admin::trace(sprintf('backorder email order_id=%d SENT to=%s', $order->get_id(), implode(',', $recipients)));
        } else {
            BC_SR_Admin::trace(sprintf('backorder email order_id=%d FAILED to=%s', $order->get_id(), implode(',', $recipients)));
        }
    }

    /**
     * Reads _bc_backorder_qty (set in add_reservation_meta() below) off the
     * order's own line items rather than re-querying the reservation
     * tables, since that meta is already the source of truth used to show
     * "Backorder Quantity" to the customer on the same order.
     */
    private static function get_backordered_line_items($order) {
        $items = array();
        foreach ($order->get_items() as $item) {
            $qty = (float) $item->get_meta('_bc_backorder_qty', true);
            if ($qty <= 0) {
                continue;
            }
            $product = $item->get_product();
            $items[] = array(
                'name' => $item->get_name(),
                'qty' => $qty,
                'sku' => $product ? $product->get_sku() : '',
                'bc_item_no' => self::get_bc_item_no_for_item($item),
            );
        }
        return $items;
    }

    /**
     * Cross-references the order item's reservation link back to the
     * reservation_lines table to surface the BC item number, which isn't
     * itself stored on the order item.
     */
    private static function get_bc_item_no_for_item($item) {
        $reservation_id = $item->get_meta('_bc_sr_reservation_id', true);
        $cart_item_key = $item->get_meta('_bc_sr_cart_item_key', true);
        if (!$reservation_id || !$cart_item_key) {
            return '';
        }
        $reservation = BC_SR_Database::get_reservation_by_bc_id($reservation_id);
        if (!$reservation) {
            return '';
        }
        foreach (BC_SR_Database::get_lines_for_reservation($reservation->id) as $line) {
            if ($line->cart_item_key === $cart_item_key) {
                return $line->bc_item_no;
            }
        }
        return '';
    }

    public static function add_reservation_meta($item, $cart_item_key, $values, $order) {
        $reservation_id = $values['bc_sr_reservation_id'] ?? '';
        $reservation_line_id = $values['bc_sr_reservation_line_id'] ?? '';

        // Legacy fallback: covers a cart that started before this fix
        // deployed, i.e. before cart_contents carried the reservation data.
        if (!$reservation_id && WC()->session) {
            $reservation_id = WC()->session->get('bc_sr_reservation_' . $cart_item_key);
            $reservation_line_id = WC()->session->get('bc_sr_reservation_line_' . $cart_item_key);
        }

        $backorder_qty = WC()->session ? WC()->session->get('bc_sr_backorder_' . $cart_item_key) : null;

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
