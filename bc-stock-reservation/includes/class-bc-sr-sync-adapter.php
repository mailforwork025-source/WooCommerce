<?php
/**
 * Sync Adapter layer to detect BC Sales Order creation and map lines.
 */

defined('ABSPATH') || exit;

class BC_SR_Sync_Adapter {

    private static $is_processing = false;

    public static function init() {
        // Listen to order updates (covers HPOS and custom posts)
        add_action('woocommerce_update_order', array(__CLASS__, 'on_order_updated'), 10, 1);
        add_action('save_post_shop_order', array(__CLASS__, 'on_order_updated'), 10, 1);
    }

    public static function on_order_updated($order_id) {
        if (self::$is_processing) {
            return;
        }

        // Resolve post ID to order ID if called via save_post
        if (get_post_type($order_id) === 'shop_order') {
            // Valid shop order post ID
        } elseif (is_numeric($order_id)) {
            $order = wc_get_order($order_id);
            if (!$order) {
                return;
            }
        } else {
            return;
        }

        $order = wc_get_order($order_id);
        if (!$order) {
            return;
        }

        // Avoid triggering if reservation is already confirmed/manualReview/released/expired
        global $wpdb;
        $reservation = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM " . BC_SR_Database::table(BC_SR_Database::RESERVATIONS_TABLE) . " WHERE woo_order_id = %d LIMIT 1",
            $order->get_id()
        ));

        if (!$reservation || in_array($reservation->status, array('confirmed', 'manualReview', 'expired', 'released'))) {
            return;
        }

        // Detect successful BC Sales Order creation
        // Try to read standard BC sales order ID or No. meta keys, falling
        // back to the nwt_woo_bc_orderno field written by the order-sync
        // integration (order number only - no System ID field exists there).
        $bc_sales_order_id = $order->get_meta('_bc_sales_order_id', true) ?: $order->get_meta('_bc_sales_order_system_id', true);
        $bc_sales_order_no = $order->get_meta('_bc_sales_order_no', true) ?: $order->get_meta('_bc_sales_order_number', true) ?: $order->get_meta('nwt_woo_bc_orderno', true);

        // nwt_woo_bc_orderno only gives us the order number; ConfirmSync
        // needs the System ID (GUID). Resolve it from BC once, then cache
        // it back onto the order so future saves skip the lookup.
        if ($bc_sales_order_no && !$bc_sales_order_id) {
            self::$is_processing = true;
            $bc_sales_order_id = (new BC_SR_API_Client())->get_sales_order_system_id($bc_sales_order_no);
            if ($bc_sales_order_id) {
                $order->update_meta_data('_bc_sales_order_system_id', $bc_sales_order_id);
                $order->save();
            }
            self::$is_processing = false;
        }

        if ($bc_sales_order_id && $bc_sales_order_no) {
            self::$is_processing = true;
            self::handle_sync_success($order, $bc_sales_order_id, $bc_sales_order_no);
            self::$is_processing = false;
            return;
        }

        // Detect sync failure
        $sync_status = $order->get_meta('_bc_sync_status', true);
        $sync_error = $order->get_meta('_bc_sync_error', true);
        if ($sync_status === 'failed' || $sync_status === 'error' || !empty($sync_error)) {
            self::$is_processing = true;
            do_action('bc_sr_existing_sync_failure', $order->get_id(), $sync_error ?: 'Existing sync failure meta detected.');
            self::$is_processing = false;
        }
    }

    private static function handle_sync_success($order, $bc_sales_order_id, $bc_sales_order_no) {
        $woo_order_id = $order->get_id();
        $api = new BC_SR_API_Client();
        
        // Fetch sales lines from BC to get their System IDs
        $bc_lines = $api->get_bc_sales_order_lines($bc_sales_order_id);
        
        $lines_map = array();
        if (is_array($bc_lines)) {
            foreach ($order->get_items() as $item_id => $item) {
                $product = $item->get_product();
                if (!$product) {
                    continue;
                }
                
                $mapping = BC_SR_Reservation_Manager::get_bc_mapping($item);
                $sku = $mapping['item_no'];
                $variant_code = $mapping['variant_code'];
                
                // Find matching line in BC response
                foreach ($bc_lines as $bc_line) {
                    $bc_item_no = $bc_line['itemNo'] ?? $bc_line['itemId'] ?? '';
                    $bc_variant = $bc_line['variantCode'] ?? '';
                    
                    if ($bc_item_no === $sku && (empty($variant_code) || $bc_variant === $variant_code)) {
                        $lines_map[] = array(
                            'woo_order_line_id' => $item_id,
                            'bc_sales_line_system_id' => $bc_line['id'] ?? $bc_line['systemId'] ?? '',
                        );
                        break;
                    }
                }
            }
        }
        
        // Trigger the hook
        do_action('bc_sr_existing_sync_success', $woo_order_id, $bc_sales_order_id, $bc_sales_order_no, $lines_map);
    }
}
