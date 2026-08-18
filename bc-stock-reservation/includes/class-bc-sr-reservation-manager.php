<?php
/**
 * Reservation orchestration. Business Central remains inventory authority.
 */

defined('ABSPATH') || exit;

class BC_SR_Reservation_Manager {

    private static $api;
    private static $last_availability_error = array();

    private static function api() {
        if (!self::$api) {
            self::$api = new BC_SR_API_Client();
        }
        return self::$api;
    }

    public static function reserve_cart_item($cart_item_key, $cart_item, $quantity) {
        if (get_option('bc_sr_enable_reservations', 'yes') !== 'yes') {
            return array('success' => true, 'skipped' => true);
        }

        $bundle_code = get_post_meta($cart_item['product_id'], '_bc_bundle_code', true);

        // Feature flag: when bundles are disabled, skip reservation for
        // bundle products entirely (same "nothing to do" result the
        // site-wide reservations-disabled check above returns) rather than
        // falling through to the single-item branch below, which has no
        // valid item_no for a bundle product.
        if (!empty($bundle_code) && !BCSR_ENABLE_BUNDLES) {
            return array('success' => true, 'skipped' => true);
        }

        if (!empty($bundle_code)) {
            $availability = self::get_availability_for_cart_item($cart_item);
            if ($availability === false) {
                self::log_availability_check_failure($cart_item);
                return array('success' => false, 'message' => __('Unable to verify stock right now, please try again.', 'bc-stock-reservation'));
            }

            if (!self::reservations_allowed($availability)) {
                return array('success' => true, 'skipped' => true);
            }

            if (!self::backorders_within_cap($availability, $quantity)) {
                return array('success' => false, 'cap_exceeded' => true, 'message' => __('This quantity exceeds what we can currently offer on backorder.', 'bc-stock-reservation'));
            }

            $options = array();
            if (!empty($cart_item['bc_bundle_components'])) {
                foreach ($cart_item['bc_bundle_components'] as $comp => $opt) {
                    if (!empty($opt)) {
                        // Same optionTitle/itemNo correction as
                        // get_availability_for_cart_item() above - ReserveBundle
                        // parses these exact keys on the BC side.
                        $options[] = array('optionTitle' => sanitize_text_field($comp), 'itemNo' => sanitize_text_field($opt));
                    }
                }
            }

            $session_id = BC_SR_Session::get_session_id();
            $correlation_id = self::correlation_id();
            $location_code = get_option('bc_sr_website_location_code', '');

            $payload = array(
                'idempotencyKey' => self::idempotency_key('reserve_bundle', array($session_id, $cart_item_key, $quantity, $bundle_code, $options)),
                'correlationId' => $correlation_id,
                'wooSessionId' => $session_id,
                'wooCustomerId' => BC_SR_Session::get_customer_id(),
                'wooCartHash' => self::cart_hash(),
                'wooCartItemKey' => $cart_item_key,
                'bundleCode' => $bundle_code,
                'optionsJson' => wp_json_encode($options),
                'locationCode' => $location_code,
                'quantity' => (float) $quantity,
            );

            $response = self::api()->reserve_bundle($payload);
            if (empty($response['success'])) {
                BC_SR_Database::add_failure(
                    'reserve_bundle',
                    !empty($response['retryable']) ? 'warning' : 'critical',
                    $bundle_code,
                    0,
                    array_merge($payload, array('bc_response' => $response)),
                    self::describe_bc_error($response, 'Reserve bundle failed')
                );
                return array('success' => false, 'message' => $response['message'] ?? __('Unable to reserve stock.', 'bc-stock-reservation'));
            }

            $mapping = array('item_no' => $bundle_code, 'variant_code' => '', 'location_code' => $location_code);
            $uom_code = ''; // Handled by components

        } else {
            $mapping = self::get_bc_mapping($cart_item);
            if (empty($mapping['item_no'])) {
                return array('success' => false, 'message' => __('Product is not linked to a Business Central item.', 'bc-stock-reservation'));
            }

            $availability = self::get_availability_for_cart_item($cart_item);
            if ($availability === false) {
                self::log_availability_check_failure($cart_item);
                return array('success' => false, 'message' => __('Unable to verify stock right now, please try again.', 'bc-stock-reservation'));
            }

            if (!self::reservations_allowed($availability)) {
                return array('success' => true, 'skipped' => true);
            }

            if (!self::backorders_within_cap($availability, $quantity)) {
                return array('success' => false, 'cap_exceeded' => true, 'message' => __('This quantity exceeds what we can currently offer on backorder.', 'bc-stock-reservation'));
            }

            $uom_code = !empty($availability['base_uom_code'])
                ? $availability['base_uom_code']
                : $mapping['uom_code'];

            $session_id = BC_SR_Session::get_session_id();
            $correlation_id = self::correlation_id();
            $payload = array(
                'idempotencyKey' => self::idempotency_key('reserve', array($session_id, $cart_item_key, $quantity, $mapping)),
                'correlationId' => $correlation_id,
                'wooSessionId' => $session_id,
                'wooCustomerId' => BC_SR_Session::get_customer_id(),
                'wooCartHash' => self::cart_hash(),
                'wooCartItemKey' => $cart_item_key,
                'itemNo' => $mapping['item_no'],
                'variantCode' => $mapping['variant_code'],
                'locationCode' => $mapping['location_code'],
                'uomCode' => $uom_code,
                'quantity' => (float) $quantity,
            );

            $response = self::api()->reserve($payload);
            if (empty($response['success'])) {
                BC_SR_Database::add_failure(
                    'reserve',
                    !empty($response['retryable']) ? 'warning' : 'critical',
                    $mapping['item_no'],
                    0,
                    array_merge($payload, array('bc_response' => $response)),
                    self::describe_bc_error($response, 'Reserve failed')
                );
                return array('success' => false, 'message' => $response['message'] ?? __('Unable to reserve stock.', 'bc-stock-reservation'));
            }
        }

        // Hard-fail before ever persisting anything if BC reported success
        // but didn't actually give us a reservation ID to key the local row
        // on. Letting an empty ID reach upsert_reservation() is what caused
        // the original bundle-reservation bug: get_reservation_by_bc_id('')
        // can never find a prior empty-ID row (its own `if (!$id) return
        // null;` guard treats an empty string as "nothing to look up", not
        // "look up the empty string"), so every subsequent empty-ID response
        // hits a fresh INSERT and collides with whatever empty-ID row got
        // there first - a permanent landmine, not a transient one. Failing
        // here, before persistence, closes that off for any future cause of
        // a missing reservationId, not just the one already fixed in BC.
        if (empty($response['reservationId'])) {
            BC_SR_Database::add_failure(
                'reserve_missing_reservation_id',
                'critical',
                $mapping['item_no'],
                0,
                array_merge($payload, array('bc_response' => $response)),
                'BC reported success but returned no reservationId - refusing to persist a reservation with no ID.'
            );
            return array('success' => false, 'message' => __('Unable to save the reservation, please try again.', 'bc-stock-reservation'));
        }

        $reservation_id = BC_SR_Database::upsert_reservation(array(
            'bc_reservation_id' => sanitize_text_field($response['reservationId']),
            'session_id' => $session_id,
            'customer_id' => BC_SR_Session::get_customer_id(),
            'cart_hash' => self::cart_hash(),
            'status' => self::normalize_status($response['status'] ?? 'reserved'),
            'expires_at' => self::parse_datetime($response['expiresAt'] ?? ''),
            'correlation_id' => $correlation_id,
        ));

        if ($reservation_id === false) {
            global $wpdb;
            BC_SR_Database::add_failure(
                'reserve_db_write',
                'critical',
                $response['reservationId'] ?? $mapping['item_no'],
                0,
                array_merge($payload, array('bc_response' => $response)),
                'Failed to persist reservation: ' . $wpdb->last_error
            );
            return array('success' => false, 'message' => __('Unable to save the reservation, please try again.', 'bc-stock-reservation'));
        }

        $line_id = BC_SR_Database::upsert_reservation_line(array(
            'reservation_id' => $reservation_id,
            'bc_reservation_line_id' => sanitize_text_field($response['reservationLineId'] ?? ''),
            'cart_item_key' => $cart_item_key,
            'product_id' => intval($cart_item['product_id'] ?? 0),
            'variation_id' => intval($cart_item['variation_id'] ?? 0),
            'bc_item_no' => $mapping['item_no'],
            'bc_variant_code' => $mapping['variant_code'],
            'bc_location_code' => $mapping['location_code'],
            'bc_uom_code' => $uom_code,
            'quantity' => (float) $quantity,
            'reserved_qty_base' => (float) ($response['reservedQtyBase'] ?? 0),
            'backorder_qty_base' => (float) ($response['backorderQtyBase'] ?? 0),
            'status' => 'reserved',
            'expires_at' => self::parse_datetime($response['expiresAt'] ?? ''),
        ));

        if ($line_id === false) {
            global $wpdb;
            BC_SR_Database::add_failure(
                'reserve_db_write',
                'critical',
                $response['reservationId'] ?? $mapping['item_no'],
                0,
                array_merge($payload, array('bc_response' => $response)),
                'Failed to persist reservation line: ' . $wpdb->last_error
            );
            return array('success' => false, 'message' => __('Unable to save the reservation, please try again.', 'bc-stock-reservation'));
        }

        BC_SR_Database::add_audit('reservation', $response['reservationId'] ?? '', 'reserve', '', 'reserved', 'Cart item reserved.', $correlation_id);

        return array(
            'success' => true,
            'reservation_id' => $response['reservationId'] ?? '',
            'reservation_line_id' => $response['reservationLineId'] ?? '',
            'reserved_qty' => (float) ($response['reservedQtyBase'] ?? 0),
            'backorder_qty' => (float) ($response['backorderQtyBase'] ?? 0),
            'expires_at' => self::parse_datetime($response['expiresAt'] ?? ''),
            'has_backorder' => ((float) ($response['backorderQtyBase'] ?? 0)) > 0,
        );
    }

    public static function release_cart_item($cart_item_key) {
        $session_id = BC_SR_Session::get_session_id();
        $line = BC_SR_Database::get_active_line($session_id, $cart_item_key);
        if (!$line || empty($line->bc_reservation_id)) {
            return array('success' => true);
        }

        $payload = array(
            'idempotencyKey' => self::idempotency_key('release_line', array($line->bc_reservation_id, $cart_item_key)),
            'correlationId' => self::correlation_id(),
            'reservationId' => $line->bc_reservation_id,
            'wooCartItemKey' => $cart_item_key,
        );

        $response = self::api()->release_line($payload);
        if (!empty($response['success'])) {
            BC_SR_Database::update_line_status($line->id, 'released');
            BC_SR_Database::add_audit('reservation', $line->bc_reservation_id, 'release_line', 'reserved', 'released', 'Cart item line released.', $payload['correlationId']);
            return array('success' => true);
        }

        BC_SR_Database::enqueue_outbox('release_line', $payload['idempotencyKey'], $payload, $payload['correlationId']);
        BC_SR_Database::add_failure('release_line', 'warning', $line->bc_reservation_id, 0, $payload, $response['message'] ?? 'Release line failed.');
        return array('success' => false, 'message' => $response['message'] ?? 'Release line queued for retry.');
    }

    public static function convert_to_pending_order($order_id) {
        BC_SR_Admin::trace(sprintf('convert_to_pending_order start order_id=%d', $order_id));

        $order = wc_get_order($order_id);
        if (!$order) {
            BC_SR_Admin::trace(sprintf('convert_to_pending_order abort order_id=%d: wc_get_order() returned false', $order_id));
            return false;
        }

        $reservations = self::get_reservations_from_order_items($order);
        BC_SR_Admin::trace(sprintf('convert_to_pending_order order_id=%d line-item reservations found=%d', $order_id, count($reservations)));
        if (empty($reservations)) {
            // Fallback for orders with no line-item reservation meta at all
            // (manually created orders, or checkouts that predate this fix).
            $session_id = BC_SR_Session::get_session_id();
            $reservations = BC_SR_Database::get_active_by_session($session_id);
            BC_SR_Admin::trace(sprintf('convert_to_pending_order order_id=%d fallback session_id=%s reservations found=%d', $order_id, $session_id, count($reservations)));
        }

        $ok = true;

        foreach ($reservations as $reservation) {
            // Atomic claim: closes the race that let order #4863 and #4864
            // both attempt to convert the same reservation (BC rejected the
            // second as an invalid state transition, and it was wrongly
            // downgraded to manualReview even though #4863 had already
            // succeeded). If the claim fails, some other process/order
            // already owns this reservation - don't touch its status.
            if (!BC_SR_Database::claim_reservation_for_conversion($reservation->id)) {
                $current = BC_SR_Database::get_reservation_by_bc_id($reservation->bc_reservation_id);
                if ($current && (int) $current->woo_order_id === (int) $order_id && $current->status === 'pendingOrder') {
                    BC_SR_Admin::trace(sprintf('convert_to_pending_order order_id=%d reservation=%s already converted for this order, skipping', $order_id, $reservation->bc_reservation_id));
                    continue;
                }

                $ok = false;
                $owner = $current ? (int) $current->woo_order_id : 0;
                $status_now = $current ? $current->status : 'unknown';
                $message = sprintf(
                    'Reservation already claimed elsewhere (current status=%s, owning order=%d) before order #%d could convert it.',
                    $status_now,
                    $owner,
                    $order_id
                );
                BC_SR_Admin::trace(sprintf('convert_to_pending_order order_id=%d reservation=%s CLAIM FAILED: %s', $order_id, $reservation->bc_reservation_id, $message));
                BC_SR_Database::add_failure('convert_claim_conflict', 'critical', $reservation->bc_reservation_id, $order_id, array(), $message);
                self::notify_conversion_failure($order, $reservation, array('message' => $message));
                continue;
            }

            $payload = array(
                'idempotencyKey' => self::idempotency_key('convert', array($reservation->bc_reservation_id, $order_id)),
                'correlationId' => self::correlation_id(),
                'reservationId' => $reservation->bc_reservation_id,
                'wooOrderId' => (int) $order_id,
                'wooOrderNo' => (string) $order->get_order_number(),
            );

            $response = self::api()->convert_to_pending_order($payload);
            if (!empty($response['success'])) {
                BC_SR_Database::update_reservation_order($reservation->id, $order_id, (string) $order->get_order_number());
                BC_SR_Database::update_reservation_status($reservation->id, 'pendingOrder');
                self::persist_order_line_links($reservation, $order);
                BC_SR_Database::add_audit('reservation', $reservation->bc_reservation_id, 'convert', 'reserved', 'pendingOrder', 'Woo order created.', $payload['correlationId']);
                BC_SR_Admin::trace(sprintf('convert_to_pending_order order_id=%d reservation=%s SUCCESS', $order_id, $reservation->bc_reservation_id));
            } else {
                $ok = false;
                $retryable = !empty($response['retryable']);

                if ($retryable) {
                    // Release the 'converting' claim back to 'reserved' so a
                    // later attempt (outbox retry, or a fresh checkout) can
                    // still pick it up - this is a transient failure, not a
                    // definitive BC rejection.
                    BC_SR_Database::update_reservation_status($reservation->id, 'reserved', $response['message'] ?? 'Convert failed, queued for retry.');
                    BC_SR_Database::enqueue_outbox('convert', $payload['idempotencyKey'], $payload, $payload['correlationId']);
                } else {
                    // Terminal (e.g. STATE_TRANSITION_INVALID) - retrying the
                    // identical payload can never succeed, so don't enqueue it.
                    BC_SR_Database::update_reservation_status($reservation->id, 'manualReview', $response['message'] ?? 'Convert failed.');
                }

                BC_SR_Database::add_failure('convert', 'critical', $reservation->bc_reservation_id, $order_id, $payload, $response['message'] ?? 'Convert failed.');
                self::notify_conversion_failure($order, $reservation, $response);
                BC_SR_Admin::trace(sprintf('convert_to_pending_order order_id=%d reservation=%s FAILED retryable=%s message=%s', $order_id, $reservation->bc_reservation_id, $retryable ? 'true' : 'false', $response['message'] ?? 'unknown'));
            }
        }

        BC_SR_Admin::trace(sprintf('convert_to_pending_order end order_id=%d ok=%s', $order_id, $ok ? 'true' : 'false'));

        return $ok;
    }

    /**
     * Looks up reservations via the order's own line-item meta
     * (_bc_sr_reservation_id, set by add_reservation_meta() during
     * checkout) instead of the session-based lookup, which can miss if
     * the session resolved differently between reserve-time and
     * checkout-completion (e.g. Blocks/Store API checkout, guest-to-login
     * transitions). Returns rows in the same shape as
     * get_active_by_session(), so the calling loop needs no changes.
     */
    public static function get_reservations_from_order_items($order) {
        $bc_reservation_ids = array();
        foreach ($order->get_items() as $item) {
            $bc_reservation_id = $item->get_meta('_bc_sr_reservation_id', true);
            if ($bc_reservation_id) {
                $bc_reservation_ids[$bc_reservation_id] = true;
            }
        }

        $reservations = array();
        foreach (array_keys($bc_reservation_ids) as $bc_reservation_id) {
            $reservation = BC_SR_Database::get_reservation_by_bc_id($bc_reservation_id);
            if ($reservation) {
                $reservations[] = $reservation;
            }
        }

        return $reservations;
    }

    /**
     * Distinct from the backorder notification - this fires when an order
     * completed normally in WooCommerce but its BC reservation could NOT be
     * converted to a pending sales order, meaning BC's inventory picture for
     * this order is wrong until someone reconciles it manually. Conflating
     * this with the backorder email would make a real failure look like a
     * routine backorder.
     */
    private static function notify_conversion_failure($order, $reservation, $response) {
        if (!$order instanceof WC_Order) {
            return;
        }

        $recipients = BC_SR_Admin::get_backorder_notification_emails();
        if (empty($recipients)) {
            BC_SR_Admin::trace(sprintf('conversion-failure email order_id=%d SKIPPED: no valid recipient configured', $order->get_id()));
            return;
        }

        $subject = sprintf(
            /* translators: 1: site name, 2: order number */
            __('[%1$s] CONVERSION FAILURE on order #%2$s - manual reconciliation required', 'bc-stock-reservation'),
            get_bloginfo('name'),
            $order->get_order_number()
        );

        $lines = array();
        $lines[] = sprintf(__('Order #%s completed normally in WooCommerce, but its Business Central reservation could NOT be converted to a pending sales order.', 'bc-stock-reservation'), $order->get_order_number());
        $lines[] = __('This order will not be reflected correctly in Business Central until manually reconciled.', 'bc-stock-reservation');
        $lines[] = '';
        $lines[] = sprintf(__('Reservation ID: %s', 'bc-stock-reservation'), $reservation->bc_reservation_id ?? 'n/a');
        $lines[] = sprintf(__('Error: %s', 'bc-stock-reservation'), $response['message'] ?? 'Unknown error');
        $lines[] = sprintf(__('Order admin link: %s', 'bc-stock-reservation'), $order->get_edit_order_url());
        $lines[] = sprintf(__('Customer: %s', 'bc-stock-reservation'), $order->get_formatted_billing_full_name());
        $lines[] = '';
        $lines[] = __('See WooCommerce > BC Reservation Recovery for details.', 'bc-stock-reservation');
        $body = implode("\n", $lines);

        $sent = wp_mail($recipients, $subject, $body);
        BC_SR_Admin::trace(sprintf(
            'conversion-failure email order_id=%d reservation=%s %s to=%s',
            $order->get_id(),
            $reservation->bc_reservation_id ?? '',
            $sent ? 'SENT' : 'FAILED',
            implode(',', $recipients)
        ));
    }

    public static function mark_manual_review_for_order($order_id, $reason) {
        $reservations = self::get_reservations_for_order($order_id);
        foreach ($reservations as $reservation) {
            $payload = array(
                'idempotencyKey' => self::idempotency_key('manual_review', array($reservation->bc_reservation_id, $order_id, $reason)),
                'correlationId' => self::correlation_id(),
                'reservationId' => $reservation->bc_reservation_id,
                'reason' => $reason,
            );
            BC_SR_Database::enqueue_outbox('manual_review', $payload['idempotencyKey'], $payload, $payload['correlationId']);
            self::api()->mark_manual_review($payload);
            BC_SR_Database::update_reservation_status($reservation->id, 'manualReview', $reason);
        }
    }

    public static function confirm_sync($order_id, $bc_sales_order_system_id, $bc_sales_order_no, $lines = array()) {
        $reservations = self::get_reservations_for_order($order_id);
        foreach ($reservations as $reservation) {
            $payload = array(
                'idempotencyKey' => self::idempotency_key('confirm_sync', array($reservation->bc_reservation_id, $order_id, $bc_sales_order_system_id)),
                'correlationId' => self::correlation_id(),
                'reservationId' => $reservation->bc_reservation_id,
                'wooOrderId' => (int) $order_id,
                'bcSalesOrderSystemId' => $bc_sales_order_system_id,
                'bcSalesOrderNo' => $bc_sales_order_no,
            );

            $response = self::api()->confirm_sync($payload);
            if (!empty($response['success'])) {
                BC_SR_Database::update_reservation_status($reservation->id, 'confirmed');
                self::create_backorders_for_confirmed_order($reservation, $order_id, $bc_sales_order_system_id, $bc_sales_order_no, $lines);
            } else {
                $message = $response['message'] ?? 'Confirm sync failed.';
                $is_manual_review = self::is_manual_review_response($response);

                BC_SR_Database::enqueue_outbox('confirm_sync', $payload['idempotencyKey'], $payload, $payload['correlationId']);
                BC_SR_Database::add_failure(
                    $is_manual_review ? 'confirm_sync_manual_review' : 'confirm_sync',
                    $is_manual_review ? 'warning' : 'critical',
                    $reservation->bc_reservation_id,
                    $order_id,
                    $payload,
                    $message
                );
                BC_SR_Database::update_reservation_status($reservation->id, 'manualReview', $message);
            }
        }
    }

    /**
     * BC returns the same {success:false, errorCode, message} shape whether
     * ConfirmSync hit a genuine error or just landed the reservation in
     * Manual Review because it couldn't yet find matching Sales Order
     * lines - a timing race with the order-sync extension (order #4828,
     * 2026-07-14: auto ConfirmSync failed with "0 candidate Sales Line(s)
     * found", manual retry seconds later succeeded on identical data).
     * Recognized here so callers can log it as a warning instead of a
     * critical failure.
     *
     * TODO: confirm the exact errorCode BC emits for this case with the BC
     * team and match on that instead of/alongside the message text.
     */
    private static function is_manual_review_response($response) {
        if (($response['errorCode'] ?? '') === 'NO_CANDIDATE_LINES') {
            return true;
        }
        return (bool) preg_match('/candidate sales line/i', (string) ($response['message'] ?? ''));
    }

    public static function get_availability_for_cart_item($cart_item, $bypass_cache = false) {
        $product_id = is_array($cart_item) ? intval($cart_item['product_id'] ?? 0) : intval($cart_item);
        $bundle_code = get_post_meta($product_id, '_bc_bundle_code', true);

        // Feature flag: when bundles are disabled, treat a bundle product as
        // not BC-managed at all (same null "no mapping" signal used below
        // for a product with no item_no) rather than falling through to the
        // single-item branch, which would try to treat the bundle's own
        // code as an item number and fail confusingly.
        if (!empty($bundle_code) && !BCSR_ENABLE_BUNDLES) {
            return null;
        }

        if (!empty($bundle_code)) {
            // Keys must be optionTitle/itemNo, not componentCode/optionCode -
            // that's what GetBundleAvailability/ReserveBundle actually parse
            // on the BC side (see ReservationManagement.Codeunit.al). The
            // wrong keys here meant JObject.Get('optionTitle', ...) always
            // failed to find a value, causing BC to error out on every real
            // add-to-cart reservation for a bundle even though the exact
            // same options list, built with the correct keys elsewhere in
            // bundle-frontend.php's validation/AJAX paths, worked fine.
            $options = array();
            if (is_array($cart_item) && !empty($cart_item['bc_bundle_components'])) {
                foreach ($cart_item['bc_bundle_components'] as $comp => $opt) {
                    if (!empty($opt)) {
                        $options[] = array('optionTitle' => sanitize_text_field($comp), 'itemNo' => sanitize_text_field($opt));
                    }
                }
            }

            $cache_key = 'bc_sr_avail_' . md5(serialize(array($bundle_code, $options, get_option('bc_sr_website_location_code', ''))));

            if (!$bypass_cache) {
                $cached = get_transient($cache_key);
                if (false !== $cached) {
                    return $cached;
                }
            }

            $response = self::api()->get_bundle_availability(array(
                'bundleCode' => $bundle_code,
                'optionsJson' => wp_json_encode($options),
                'locationCode' => get_option('bc_sr_website_location_code', ''),
                'quantity' => 1
            ));

        } else {
            $mapping = self::get_bc_mapping($cart_item);
            if (empty($mapping['item_no'])) {
                return null;
            }

            $cache_key = 'bc_sr_avail_' . md5(serialize(array(
                $mapping['item_no'],
                $mapping['variant_code'],
                $mapping['location_code'],
                $mapping['uom_code']
            )));

            if (!$bypass_cache) {
                $cached = get_transient($cache_key);
                if (false !== $cached) {
                    return $cached;
                }
            }

            $response = self::api()->get_availability(array(
                'itemNo' => $mapping['item_no'],
                'variantCode' => $mapping['variant_code'],
                'locationCode' => $mapping['location_code'],
                'uomCode' => $mapping['uom_code'],
            ));
        }

        if (empty($response['success'])) {
            self::$last_availability_error = $response;
            return false;
        }

        $result = array(
            'physical_qty' => (float) ($response['physicalQtyBase'] ?? 0),
            'reserved_qty' => (float) ($response['reservedQtyBase'] ?? 0),
            'pending_order_qty' => (float) ($response['pendingOrderQtyBase'] ?? 0),
            'available_qty' => (float) ($response['availableQtyBase'] ?? 0),
            'backordered_qty' => (float) ($response['backorderQtyBase'] ?? 0),
            'backorder_enabled' => !empty($response['backorderEnabled']),
            'reservation_enabled' => !empty($response['reservationEnabled']),
            'base_uom_code' => isset($response['baseUomCode']) ? sanitize_text_field($response['baseUomCode']) : '',
        );

        self::sync_native_backorder_flag($cart_item, $result);

        set_transient($cache_key, $result, 60);

        return $result;
    }

    /**
     * Keeps WooCommerce's native _backorders and _stock_status fields in
     * sync with BC's per-item authority. Core's own Add to Cart gating and
     * "out of stock" banner read these two fields directly and have no
     * concept of reservationEnabled/backorderEnabled - and $product->save()
     * does NOT recompute _stock_status from _backorders on its own (verified
     * against WC core: set_backorders() is a bare prop setter, and
     * WC_Product_Data_Store_CPT::update() just persists whatever
     * stock_status is already set on the object). So both must be set
     * explicitly here. This is the ONE legitimate writer of _backorders -
     * freeze_native_backorders_field() (admin.php) protects it from manual
     * admin edits without conflicting with this call, since that hook only
     * fires during the wp-admin product-edit save flow, never from this
     * frontend-triggered path.
     */
    private static function sync_native_backorder_flag($cart_item, $availability_data) {
        $product_id = is_array($cart_item)
            ? (intval($cart_item['variation_id'] ?? 0) ?: intval($cart_item['product_id'] ?? 0))
            : intval($cart_item);

        if (!$product_id) {
            return;
        }

        $product = wc_get_product($product_id);
        if (!$product) {
            return;
        }

        $desired_backorders = (self::reservations_allowed($availability_data) && self::backorders_allowed($availability_data))
            ? 'notify'
            : 'no';

        // BC's real available quantity - a factual sync, independent of the
        // reservation/backorder decision above (that toggle governs
        // purchasability when stock is depleted; this is just "how much is
        // there"). Read straight from this response rather than round-
        // tripping through $product->get_stock_quantity() after
        // set_stock_quantity() below, so "is there real stock right now"
        // always reflects BC's current number, not whatever was last saved.
        $desired_stock_quantity = wc_stock_amount(
            isset($availability_data['available_qty']) ? (float) $availability_data['available_qty'] : 0
        );

        // Real stock on hand always means "instock" regardless of the
        // backorder decision - only fall through to backorder/outofstock
        // once native stock is actually depleted.
        $has_real_stock = $desired_stock_quantity > 0;
        $desired_stock_status = $has_real_stock
            ? 'instock'
            : ($desired_backorders === 'no' ? 'outofstock' : 'onbackorder');

        $needs_save = false;

        if ($product->get_backorders('edit') !== $desired_backorders) {
            $product->set_backorders($desired_backorders);
            $needs_save = true;
        }

        if ($product->get_stock_status('edit') !== $desired_stock_status) {
            $product->set_stock_status($desired_stock_status);
            $needs_save = true;
        }

        if ((float) $product->get_stock_quantity('edit') != $desired_stock_quantity) {
            $product->set_stock_quantity($desired_stock_quantity);
            $needs_save = true;
        }

        if ($needs_save) {
            $product->save();
        }
    }

    /**
     * Backorders require both the site-wide kill switch and BC's per-item
     * backorderEnabled flag. bc_sr_enable_backorders only controls whether
     * backorder functionality is active on the site at all - BC is the
     * sole authority on whether any specific item allows it. $availability_data
     * must be an array (a successful check); false (the check itself failed)
     * and null (no BC mapping) both safely resolve to "not allowed" here -
     * callers that need to react to a genuine check failure (rather than a
     * simple "doesn't apply") must test for === false themselves first.
     */
    public static function backorders_allowed($availability_data) {
        if (get_option('bc_sr_enable_backorders', 'yes') !== 'yes') {
            return false;
        }
        return is_array($availability_data) && !empty($availability_data['backorder_enabled']);
    }

    /**
     * Separate gate from backorders_allowed(): even when backorders are
     * allowed for an item, a single request that overshoots availability
     * by more than $cap units needs a human (Contact Us) rather than an
     * automatic backorder. $availability_data must be an array; anything
     * else is treated as "can't evaluate, don't block here" and left to
     * the existing stock/backorder checks.
     */
    public static function backorders_within_cap($availability_data, $requested_qty, $cap = 50) {
        if (!is_array($availability_data)) {
            return true;
        }
        $available_qty = isset($availability_data['available_qty']) ? (float) $availability_data['available_qty'] : 0;
        $over_by = $requested_qty - $available_qty;
        return $over_by <= $cap;
    }

    /**
     * Same contract as backorders_allowed(), for reservationEnabled.
     */
    public static function reservations_allowed($availability_data) {
        if (get_option('bc_sr_enable_reservations', 'yes') !== 'yes') {
            return false;
        }
        return is_array($availability_data) && !empty($availability_data['reservation_enabled']);
    }

    /**
     * Logs a critical failure when a BC availability check genuinely fails
     * (network/timeout/malformed response) - distinct from null (no BC
     * mapping, expected) or an explicit reservationEnabled/backorderEnabled:
     * false from BC. An unreachable BC must never be silently treated as
     * "not applicable to this item."
     */
    public static function log_availability_check_failure($cart_item) {
        $mapping = self::get_bc_mapping($cart_item);
        $error_detail = self::$last_availability_error;
        self::$last_availability_error = array();

        BC_SR_Database::add_failure(
            'bc_availability_check_failed',
            'critical',
            $mapping['item_no'] ?? '',
            0,
            array_merge($mapping, array('bc_response' => $error_detail)),
            self::describe_bc_error($error_detail, 'GetAvailability failed or was unreachable while checking reservation/backorder eligibility')
        );
    }

    /**
     * Turns a raw failed BC API response (GetAvailability, Reserve, or any
     * other action) into a one-line diagnostic string for the failures
     * table's "Last Error" column - distinguishes timeout vs a real HTTP
     * error vs a malformed body vs an explicit BC error code/message,
     * instead of a generic placeholder.
     */
    // Public so other frontend handlers (e.g. BC_SR_Delivery_Frontend) can
    // format their own failed BC responses into the same one-line
    // errorCode/httpStatus/message diagnostic string used here, instead of
    // each caller reinventing it.
    public static function describe_bc_error($error, $fallback_message) {
        if (empty($error)) {
            return $fallback_message . ' (no error detail captured).';
        }

        $parts = array('errorCode=' . ($error['errorCode'] ?? 'UNKNOWN'));
        if (isset($error['statusCode'])) {
            $parts[] = 'httpStatus=' . $error['statusCode'];
        }
        if (!empty($error['isTimeout'])) {
            $parts[] = 'timeout=true';
        }
        if (!empty($error['wpErrorCode'])) {
            $parts[] = 'wpErrorCode=' . $error['wpErrorCode'];
        }
        $parts[] = 'message=' . ($error['bcRawMessage'] ?? $error['message'] ?? '(none)');
        if (isset($error['rawBody'])) {
            $parts[] = 'rawBody=' . $error['rawBody'];
        }

        return $fallback_message . ': ' . implode(' | ', $parts);
    }

    public static function process_outbox() {
        $items = BC_SR_Database::get_due_outbox(25);
        foreach ($items as $item) {
            $payload = json_decode($item->payload, true);
            if (!is_array($payload)) {
                BC_SR_Database::mark_outbox_retry($item->id, 'Invalid outbox payload.', intval($item->retry_count) + 1);
                continue;
            }
            $response = self::api()->execute_outbox_operation($item->operation_type, $payload);
            if (!empty($response['success'])) {
                BC_SR_Database::mark_outbox_done($item->id, $response);
            } elseif (empty($response['retryable'])) {
                // Terminal - BC has definitively rejected this, retrying the
                // identical payload can never succeed.
                BC_SR_Database::mark_outbox_failed($item->id, $response['message'] ?? 'Outbox operation failed permanently.');
            } else {
                BC_SR_Database::mark_outbox_retry($item->id, $response['message'] ?? 'Outbox operation failed.', intval($item->retry_count) + 1);
            }
        }
    }

    public static function release_expired_local_cache() {
        $reservations = BC_SR_Database::get_expired_reserved(100);
        foreach ($reservations as $reservation) {
            $payload = array(
                'idempotencyKey' => self::idempotency_key('expire_release', array($reservation->bc_reservation_id, $reservation->expires_at)),
                'correlationId' => self::correlation_id(),
                'reservationId' => $reservation->bc_reservation_id,
                'reason' => 'ExpiredLocalCleanup',
            );
            $response = self::api()->release($payload);
            if (!empty($response['success'])) {
                BC_SR_Database::update_reservation_status($reservation->id, 'expired');
                BC_SR_Database::update_lines_status_by_reservation($reservation->id, 'expired');
                BC_SR_Database::add_audit('reservation', $reservation->bc_reservation_id, 'expire', 'reserved', 'expired', 'Expired reservation released by WooCommerce cleanup.', $payload['correlationId']);
            } else {
                BC_SR_Database::enqueue_outbox('release', $payload['idempotencyKey'], $payload, $payload['correlationId']);
                BC_SR_Database::add_failure('expiry', 'warning', $reservation->bc_reservation_id, intval($reservation->woo_order_id), $payload, $response['message'] ?? 'Expired reservation release queued.');
            }
        }
    }

    public static function get_bc_mapping($cart_item_or_product) {
        $product_id = is_array($cart_item_or_product) ? intval($cart_item_or_product['product_id'] ?? 0) : intval($cart_item_or_product);
        $variation_id = is_array($cart_item_or_product) ? intval($cart_item_or_product['variation_id'] ?? 0) : 0;
        $lookup_id = $variation_id ?: $product_id;

        $item_no = get_post_meta($lookup_id, '_bc_item_no', true);
        if (!$item_no && $variation_id) {
            $item_no = get_post_meta($product_id, '_bc_item_no', true);
        }
        if (!$item_no) {
            $item_no = get_post_meta($lookup_id, '_sku', true);
        }

        $variant_code = get_post_meta($lookup_id, '_bc_variant_code', true);
        $location_code = get_post_meta($lookup_id, '_bc_location_code', true);
        if (!$location_code) {
            $location_code = get_option('bc_sr_website_location_code', '');
        }
        $uom_code = get_post_meta($lookup_id, '_bc_uom_code', true);
        if (!$uom_code) {
            $uom_code = get_option('bc_sr_default_uom_code', 'PCS');
        }

        return array(
            'item_no' => sanitize_text_field($item_no),
            'variant_code' => sanitize_text_field($variant_code),
            'location_code' => sanitize_text_field($location_code),
            'uom_code' => sanitize_text_field($uom_code),
        );
    }

    private static function persist_order_line_links($reservation, $order) {
        global $wpdb;
        $lines = BC_SR_Database::get_lines_for_reservation($reservation->id);
        foreach ($order->get_items() as $item_id => $item) {
            $cart_item_key = $item->get_meta('_bc_sr_cart_item_key', true);
            foreach ($lines as $line) {
                if ($line->cart_item_key === $cart_item_key) {
                    $wpdb->update(BC_SR_Database::table(BC_SR_Database::LINES_TABLE), array(
                        'woo_order_line_id' => intval($item_id),
                        'updated_at' => current_time('mysql'),
                    ), array('id' => $line->id));
                }
            }
        }
    }

    private static function create_backorders_for_confirmed_order($reservation, $order_id, $bc_sales_order_system_id, $bc_sales_order_no, $sales_lines) {
        $lines = BC_SR_Database::get_lines_for_reservation($reservation->id);
        foreach ($lines as $line) {
            if ((float) $line->backorder_qty_base <= 0) {
                continue;
            }
            $bc_sales_line_system_id = self::find_sales_line_system_id($line->woo_order_line_id, $sales_lines);
            $payload = array(
                'idempotencyKey' => self::idempotency_key('backorder', array($order_id, $line->woo_order_line_id, $bc_sales_line_system_id)),
                'correlationId' => self::correlation_id(),
                'wooOrderId' => (int) $order_id,
                'wooOrderNo' => (string) $order_id,
                'wooOrderLineId' => (int) $line->woo_order_line_id,
                'bcSalesOrderSystemId' => $bc_sales_order_system_id,
                'bcSalesOrderNo' => $bc_sales_order_no,
                'bcSalesLineSystemId' => $bc_sales_line_system_id,
                'itemNo' => $line->bc_item_no,
                'variantCode' => $line->bc_variant_code,
                'locationCode' => $line->bc_location_code,
                'uomCode' => $line->bc_uom_code,
                'quantity' => (float) $line->backorder_qty_base,
            );
            $response = self::api()->create_or_update_backorder($payload);
            if (empty($response['success'])) {
                BC_SR_Database::enqueue_outbox('backorder', $payload['idempotencyKey'], $payload, $payload['correlationId']);
                BC_SR_Database::add_failure('backorder', 'warning', $reservation->bc_reservation_id, $order_id, $payload, $response['message'] ?? 'Backorder creation failed.');
            } else {
                BC_SR_Database::upsert_sync_link(array(
                    'woo_order_id' => $order_id,
                    'woo_order_line_id' => intval($line->woo_order_line_id),
                    'bc_reservation_id' => $reservation->bc_reservation_id,
                    'bc_sales_order_system_id' => $bc_sales_order_system_id,
                    'bc_sales_order_no' => $bc_sales_order_no,
                    'bc_sales_line_system_id' => $bc_sales_line_system_id,
                    'status' => 'linked',
                ));
            }
        }
    }

    private static function find_sales_line_system_id($woo_order_line_id, $sales_lines) {
        foreach ((array) $sales_lines as $line) {
            if (intval($line['woo_order_line_id'] ?? 0) === intval($woo_order_line_id)) {
                return sanitize_text_field($line['bc_sales_line_system_id'] ?? '');
            }
        }
        return '00000000-0000-0000-0000-000000000000';
    }

    private static function get_reservations_for_order($order_id) {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM " . BC_SR_Database::table(BC_SR_Database::RESERVATIONS_TABLE) . " WHERE woo_order_id = %d OR (woo_order_id = 0 AND session_id = %s)",
            $order_id,
            BC_SR_Session::get_session_id()
        ));
    }

    private static function cart_hash() {
        return WC()->cart ? md5(wp_json_encode(WC()->cart->get_cart_for_session())) : '';
    }

    private static function idempotency_key($operation, $parts) {
        return substr($operation . '-' . hash('sha256', wp_json_encode($parts)), 0, 150);
    }

    private static function correlation_id() {
        return 'wc-' . wp_generate_uuid4();
    }

    private static function normalize_status($status) {
        $status = str_replace(' ', '', lcfirst((string) $status));
        return $status ?: 'reserved';
    }

    /**
     * BC's expiresAt is UTC. Parse it as UTC (whatever offset the input
     * string carries) and re-anchor it to UTC before formatting, so the
     * stored value is unambiguous UTC rather than the input's raw digits
     * with the timezone label silently dropped.
     */
    private static function parse_datetime($datetime) {
        if (!$datetime) {
            return null;
        }
        try {
            $dt = new DateTime($datetime, new DateTimeZone('UTC'));
            $dt->setTimezone(new DateTimeZone('UTC'));
            return $dt->format('Y-m-d H:i:s');
        } catch (Exception $e) {
            return null;
        }
    }
}

add_action('bc_sr_process_outbox', array('BC_SR_Reservation_Manager', 'process_outbox'));
add_action('bc_sr_release_expired_reservations', array('BC_SR_Reservation_Manager', 'release_expired_local_cache'));

add_action('bc_sr_existing_sync_success', function ($order_id, $bc_sales_order_system_id, $bc_sales_order_no, $lines = array()) {
    BC_SR_Reservation_Manager::confirm_sync($order_id, $bc_sales_order_system_id, $bc_sales_order_no, $lines);
}, 10, 4);

add_action('bc_sr_existing_sync_failure', function ($order_id, $reason = 'Existing order sync failed') {
    BC_SR_Reservation_Manager::mark_manual_review_for_order($order_id, $reason);
}, 10, 2);
