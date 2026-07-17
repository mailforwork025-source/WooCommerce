<?php
/**
 * Sync Adapter layer to detect BC Sales Order creation and map lines.
 */

defined('ABSPATH') || exit;

class BC_SR_Sync_Adapter {

    private static $is_processing = false;

    /**
     * Minimum time nwt_woo_bc_orderno must have been observed on an order
     * before we attempt ConfirmSync from the scheduled check. Guards
     * against a timing race where the cron fires before the other team's
     * sync process has fully committed the BC Sales Order's lines (order
     * #4828, 2026-07-14: automatic ConfirmSync failed with "0 candidate
     * Sales Line(s) found", manual retry seconds later succeeded on
     * identical data). Orders skipped for freshness are simply picked up
     * on the next 5-minute tick.
     */
    const CONFIRM_SYNC_MIN_AGE_SECONDS = 300;

    /**
     * Upper bound on how long the scheduled check will keep retrying an
     * order stuck at Pending Order before giving up and flagging it for a
     * human instead of retrying forever (e.g. a reservation BC has already
     * transitioned out from under us, permanently failing with the same
     * error every tick).
     */
    const CONFIRM_SYNC_MAX_AGE_SECONDS = DAY_IN_SECONDS;

    public static function init() {
        // Listen to order updates (covers HPOS and custom posts)
        add_action('woocommerce_update_order', array(__CLASS__, 'on_order_updated'), 10, 1);
        add_action('save_post_shop_order', array(__CLASS__, 'on_order_updated'), 10, 1);

        // Background safety net: catches orders where nwt_woo_bc_orderno was
        // set by the external NWT sync extension without ever firing a Woo
        // order-update hook we'd otherwise catch it on.
        add_action('bc_sr_confirm_sync_check', array(__CLASS__, 'check_pending_confirm_syncs'));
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

        self::$is_processing = true;
        $confirmed = self::maybe_confirm_sync($order);
        self::$is_processing = false;

        if ($confirmed) {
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

    /**
     * Scheduled safety net for the bc_sr_confirm_sync_check cron event.
     * Catches orders where the external NWT sync extension set
     * nwt_woo_bc_orderno without ever triggering woocommerce_update_order /
     * save_post_shop_order while our hook was listening (e.g. a direct DB
     * write, an out-of-process sync run) - closing the gap where a
     * reservation is left sitting at "Pending Order" indefinitely.
     */
    public static function check_pending_confirm_syncs() {
        if (self::$is_processing) {
            return;
        }

        foreach (self::get_order_ids_with_bc_orderno() as $order_id) {
            $order = wc_get_order($order_id);
            if (!$order) {
                continue;
            }

            // Skip orders with no reservation still awaiting confirmation -
            // this also naturally skips already-confirmed orders, avoiding
            // redundant ConfirmSync calls.
            $pending_reservation = null;
            foreach (BC_SR_Reservation_Manager::get_reservations_from_order_items($order) as $reservation) {
                if ($reservation->status === 'pendingOrder') {
                    $pending_reservation = $reservation;
                    break;
                }
            }
            if (!$pending_reservation) {
                continue;
            }

            $age_seconds = self::get_seconds_since_orderno_seen($order);

            // Skip orders whose BC order-number meta is too fresh - let the
            // next tick retry once the other team's sync has settled.
            if ($age_seconds < self::CONFIRM_SYNC_MIN_AGE_SECONDS) {
                continue;
            }

            // Give up after a bounded window instead of retrying forever -
            // a reservation that still hasn't resolved after this long is
            // stuck for a reason a human needs to look at, not a timing race.
            if ($age_seconds >= self::CONFIRM_SYNC_MAX_AGE_SECONDS) {
                BC_SR_Database::update_reservation_status(
                    $pending_reservation->id,
                    'manualReview',
                    sprintf('Scheduled ConfirmSync check gave up after %dh without resolving.', round($age_seconds / HOUR_IN_SECONDS))
                );
                BC_SR_Database::add_failure(
                    'confirm_sync_scheduled_check_exhausted',
                    'critical',
                    $pending_reservation->bc_reservation_id,
                    $order->get_id(),
                    array('nwt_woo_bc_orderno' => $order->get_meta('nwt_woo_bc_orderno', true)),
                    sprintf('Reservation stuck at Pending Order for over %dh - scheduled ConfirmSync check has given up retrying. Manual investigation required.', round($age_seconds / HOUR_IN_SECONDS))
                );
                continue;
            }

            self::$is_processing = true;
            $confirmed = self::maybe_confirm_sync($order);
            self::$is_processing = false;

            if (!$confirmed) {
                BC_SR_Database::add_failure(
                    'confirm_sync_scheduled_check',
                    'warning',
                    $pending_reservation->bc_reservation_id,
                    $order->get_id(),
                    array('nwt_woo_bc_orderno' => $order->get_meta('nwt_woo_bc_orderno', true)),
                    'Scheduled ConfirmSync check found a reservation still at Pending Order but could not resolve/confirm the BC sales order yet.'
                );
            }
        }
    }

    /**
     * Tracks (via order meta, first write wins) when we first observed a
     * non-empty nwt_woo_bc_orderno on this order, so repeated cron ticks
     * can measure how long it's been outstanding without a new DB column.
     * Returns 0 on first sighting (deferring to the next tick).
     */
    private static function get_seconds_since_orderno_seen($order) {
        $seen_at = (int) $order->get_meta('_bc_sr_orderno_first_seen_at', true);
        if (!$seen_at) {
            $order->update_meta_data('_bc_sr_orderno_first_seen_at', time());
            $order->save();
            return 0;
        }
        return time() - $seen_at;
    }

    /**
     * HPOS/legacy-safe lookup of orders carrying a non-empty
     * nwt_woo_bc_orderno meta value, written by the external NWT sync
     * extension. Uses wc_get_orders() rather than a raw postmeta query so it
     * keeps working under the custom_order_tables (HPOS) storage this plugin
     * declares compatibility with. Bounded to the most recent 100 orders per
     * run, matching the batch sizes used by the outbox/expiry cron jobs -
     * a stuck order simply gets picked up again on the next 5-minute tick.
     */
    private static function get_order_ids_with_bc_orderno() {
        $order_ids = wc_get_orders(array(
            'limit'      => 100,
            'orderby'    => 'date',
            'order'      => 'DESC',
            'return'     => 'ids',
            'meta_query' => array(
                array(
                    'key'     => 'nwt_woo_bc_orderno',
                    'value'   => '',
                    'compare' => '!=',
                ),
            ),
        ));

        return is_array($order_ids) ? $order_ids : array();
    }

    /**
     * Shared by the order-update hook and the scheduled check: resolves the
     * BC Sales Order System ID (via GetSalesOrderSystemId if only the order
     * number is known) and fires the same ConfirmSync flow used elsewhere.
     * Returns true if a ConfirmSync attempt was made, false if the order
     * isn't resolvable to a BC sales order yet.
     */
    private static function maybe_confirm_sync($order) {
        // Try to read standard BC sales order ID or No. meta keys, falling
        // back to the nwt_woo_bc_orderno field written by the order-sync
        // integration (order number only - no System ID field exists there).
        $bc_sales_order_id = $order->get_meta('_bc_sales_order_id', true) ?: $order->get_meta('_bc_sales_order_system_id', true);
        $bc_sales_order_no = $order->get_meta('_bc_sales_order_no', true) ?: $order->get_meta('_bc_sales_order_number', true) ?: $order->get_meta('nwt_woo_bc_orderno', true);

        // nwt_woo_bc_orderno only gives us the order number; ConfirmSync
        // needs the System ID (GUID). Resolve it from BC once, then cache
        // it back onto the order so future saves/checks skip the lookup.
        if ($bc_sales_order_no && !$bc_sales_order_id) {
            $bc_sales_order_id = (new BC_SR_API_Client())->get_sales_order_system_id($bc_sales_order_no);
            if ($bc_sales_order_id) {
                $order->update_meta_data('_bc_sales_order_system_id', $bc_sales_order_id);
                $order->save();
            }
        }

        if ($bc_sales_order_id && $bc_sales_order_no) {
            self::handle_sync_success($order, $bc_sales_order_id, $bc_sales_order_no);
            return true;
        }

        return false;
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
