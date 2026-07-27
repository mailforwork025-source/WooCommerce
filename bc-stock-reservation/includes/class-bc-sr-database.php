<?php
/**
 * Database schema, repositories, and cron lifecycle.
 */

defined('ABSPATH') || exit;

class BC_SR_Database {

    const SCHEMA_VERSION = '2.1.0';
    const RESERVATIONS_TABLE = 'bc_sr_reservations';
    const LINES_TABLE        = 'bc_sr_reservation_lines';
    const OUTBOX_TABLE       = 'bc_sr_outbox';
    const SYNC_LINKS_TABLE   = 'bc_sr_sync_links';
    const FAILURES_TABLE     = 'bc_sr_failures';
    const AUDIT_TABLE        = 'bc_sr_audit';
    const SCHEMA_TABLE       = 'bc_sr_schema';

    public static function activate() {
        self::create_tables();
        self::schedule_cron();
    }

    public static function deactivate() {
        wp_clear_scheduled_hook('bc_sr_process_outbox');
        wp_clear_scheduled_hook('bc_sr_release_expired_reservations');
        wp_clear_scheduled_hook('bc_sr_confirm_sync_check');
    }

    public static function create_tables() {
        global $wpdb;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();

        dbDelta("CREATE TABLE " . self::table(self::RESERVATIONS_TABLE) . " (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            bc_reservation_id varchar(50) NOT NULL DEFAULT '',
            session_id varchar(100) NOT NULL DEFAULT '',
            customer_id varchar(100) NOT NULL DEFAULT '',
            cart_hash varchar(100) NOT NULL DEFAULT '',
            woo_order_id bigint(20) unsigned NOT NULL DEFAULT 0,
            woo_order_no varchar(50) NOT NULL DEFAULT '',
            bc_sales_order_system_id varchar(50) NOT NULL DEFAULT '',
            bc_sales_order_no varchar(50) NOT NULL DEFAULT '',
            status varchar(30) NOT NULL DEFAULT 'reserved',
            expires_at datetime NULL,
            correlation_id varchar(100) NOT NULL DEFAULT '',
            last_error text NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY bc_reservation_id (bc_reservation_id),
            KEY session_status (session_id, status),
            KEY woo_order_id (woo_order_id),
            KEY status_expires (status, expires_at)
        ) {$charset};");

        dbDelta("CREATE TABLE " . self::table(self::LINES_TABLE) . " (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            reservation_id bigint(20) unsigned NOT NULL DEFAULT 0,
            bc_reservation_line_id varchar(50) NOT NULL DEFAULT '',
            cart_item_key varchar(100) NOT NULL DEFAULT '',
            woo_order_line_id bigint(20) unsigned NOT NULL DEFAULT 0,
            product_id bigint(20) unsigned NOT NULL DEFAULT 0,
            variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
            bc_item_no varchar(50) NOT NULL DEFAULT '',
            bc_variant_code varchar(50) NOT NULL DEFAULT '',
            bc_location_code varchar(50) NOT NULL DEFAULT '',
            bc_uom_code varchar(20) NOT NULL DEFAULT '',
            quantity decimal(18,5) NOT NULL DEFAULT 0,
            reserved_qty_base decimal(18,5) NOT NULL DEFAULT 0,
            backorder_qty_base decimal(18,5) NOT NULL DEFAULT 0,
            status varchar(30) NOT NULL DEFAULT 'reserved',
            expires_at datetime NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY reservation_cart_item (reservation_id, cart_item_key),
            KEY bc_line (bc_reservation_line_id),
            KEY product_variation (product_id, variation_id),
            KEY status_expires (status, expires_at)
        ) {$charset};");

        dbDelta("CREATE TABLE " . self::table(self::OUTBOX_TABLE) . " (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            operation_type varchar(40) NOT NULL DEFAULT '',
            idempotency_key varchar(191) NOT NULL DEFAULT '',
            correlation_id varchar(100) NOT NULL DEFAULT '',
            payload longtext NOT NULL,
            status varchar(30) NOT NULL DEFAULT 'pending',
            retry_count int(11) NOT NULL DEFAULT 0,
            next_retry_at datetime NULL,
            response longtext NULL,
            last_error text NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY idempotency_key (idempotency_key),
            KEY status_retry (status, next_retry_at),
            KEY operation_type (operation_type)
        ) {$charset};");

        dbDelta("CREATE TABLE " . self::table(self::SYNC_LINKS_TABLE) . " (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            woo_order_id bigint(20) unsigned NOT NULL DEFAULT 0,
            woo_order_line_id bigint(20) unsigned NOT NULL DEFAULT 0,
            bc_reservation_id varchar(50) NOT NULL DEFAULT '',
            bc_sales_order_system_id varchar(50) NOT NULL DEFAULT '',
            bc_sales_order_no varchar(50) NOT NULL DEFAULT '',
            bc_sales_line_system_id varchar(50) NOT NULL DEFAULT '',
            status varchar(30) NOT NULL DEFAULT 'pending',
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY woo_order_line (woo_order_id, woo_order_line_id),
            KEY bc_sales_order (bc_sales_order_system_id),
            KEY status (status)
        ) {$charset};");

        dbDelta("CREATE TABLE " . self::table(self::FAILURES_TABLE) . " (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            failure_type varchar(50) NOT NULL DEFAULT '',
            severity varchar(20) NOT NULL DEFAULT 'warning',
            related_id varchar(100) NOT NULL DEFAULT '',
            woo_order_id bigint(20) unsigned NOT NULL DEFAULT 0,
            payload longtext NULL,
            status varchar(30) NOT NULL DEFAULT 'open',
            retry_count int(11) NOT NULL DEFAULT 0,
            next_retry_at datetime NULL,
            last_error text NULL,
            admin_note text NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY (id),
            KEY status_severity (status, severity),
            KEY failure_type (failure_type),
            KEY woo_order_id (woo_order_id)
        ) {$charset};");

        dbDelta("CREATE TABLE " . self::table(self::AUDIT_TABLE) . " (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            entity_type varchar(40) NOT NULL DEFAULT '',
            entity_id varchar(100) NOT NULL DEFAULT '',
            action varchar(60) NOT NULL DEFAULT '',
            old_status varchar(30) NOT NULL DEFAULT '',
            new_status varchar(30) NOT NULL DEFAULT '',
            message text NULL,
            correlation_id varchar(100) NOT NULL DEFAULT '',
            created_at datetime NOT NULL,
            PRIMARY KEY (id),
            KEY entity_created (entity_type, entity_id, created_at),
            KEY correlation_id (correlation_id)
        ) {$charset};");

        dbDelta("CREATE TABLE " . self::table(self::SCHEMA_TABLE) . " (
            version varchar(20) NOT NULL,
            installed_at datetime NOT NULL,
            upgraded_at datetime NULL,
            PRIMARY KEY (version)
        ) {$charset};");

        $wpdb->replace(self::table(self::SCHEMA_TABLE), array(
            'version'      => self::SCHEMA_VERSION,
            'installed_at' => current_time('mysql'),
            'upgraded_at'  => current_time('mysql'),
        ));
    }

    /**
     * Re-runs dbDelta() against the current schema when the installed
     * version (tracked in bc_sr_schema) is behind SCHEMA_VERSION, so
     * column changes like the GUID width fix reach existing installs.
     */
    public static function maybe_upgrade() {
        if (self::get_installed_version() === self::SCHEMA_VERSION) {
            return;
        }
        self::create_tables();
    }

    public static function get_installed_version() {
        global $wpdb;
        $table = self::table(self::SCHEMA_TABLE);
        $was_suppressed = $wpdb->suppress_errors(true);
        $version = $wpdb->get_var("SELECT version FROM {$table} ORDER BY installed_at DESC LIMIT 1");
        $wpdb->suppress_errors($was_suppressed);
        return $version ?: null;
    }

    public static function schedule_cron() {
        if (!wp_next_scheduled('bc_sr_process_outbox')) {
            wp_schedule_event(time() + 60, 'every_minute', 'bc_sr_process_outbox');
        }
        if (!wp_next_scheduled('bc_sr_release_expired_reservations')) {
            wp_schedule_event(time() + 120, 'every_five_minutes', 'bc_sr_release_expired_reservations');
        }
        if (!wp_next_scheduled('bc_sr_confirm_sync_check')) {
            wp_schedule_event(time() + 180, 'every_five_minutes', 'bc_sr_confirm_sync_check');
        }
        if (!wp_next_scheduled('bc_sr_sync_bundles')) {
            wp_schedule_event(time() + 300, 'hourly', 'bc_sr_sync_bundles');
        }
    }

    public static function table($table) {
        global $wpdb;
        return $wpdb->prefix . $table;
    }

    /**
     * @return int|false Row id on success, false if the insert/update failed
     *                    (check $wpdb->last_error for the reason).
     */
    public static function upsert_reservation($data) {
        global $wpdb;
        $table = self::table(self::RESERVATIONS_TABLE);
        $now = current_time('mysql');
        $defaults = array(
            'bc_reservation_id' => '',
            'session_id' => '',
            'customer_id' => '',
            'cart_hash' => '',
            'status' => 'reserved',
            'expires_at' => null,
            'correlation_id' => '',
            'created_at' => $now,
            'updated_at' => $now,
        );
        $data = wp_parse_args($data, $defaults);
        $existing = self::get_reservation_by_bc_id($data['bc_reservation_id']);
        if ($existing) {
            $data['updated_at'] = $now;
            unset($data['created_at']);
            $result = $wpdb->update($table, $data, array('id' => $existing->id));
            if ($result === false) {
                return false;
            }
            return intval($existing->id);
        }
        $result = $wpdb->insert($table, $data);
        if ($result === false) {
            return false;
        }
        return intval($wpdb->insert_id);
    }

    /**
     * @return int|false Row id on success, false if the insert/update failed
     *                    (check $wpdb->last_error for the reason).
     */
    public static function upsert_reservation_line($data) {
        global $wpdb;
        $table = self::table(self::LINES_TABLE);
        $now = current_time('mysql');
        $defaults = array(
            'reservation_id' => 0,
            'bc_reservation_line_id' => '',
            'cart_item_key' => '',
            'status' => 'reserved',
            'created_at' => $now,
            'updated_at' => $now,
        );
        $data = wp_parse_args($data, $defaults);
        $existing = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$table} WHERE reservation_id = %d AND cart_item_key = %s LIMIT 1",
            $data['reservation_id'],
            $data['cart_item_key']
        ));
        if ($existing) {
            $data['updated_at'] = $now;
            unset($data['created_at']);
            $result = $wpdb->update($table, $data, array('id' => $existing->id));
            if ($result === false) {
                return false;
            }
            return intval($existing->id);
        }
        $result = $wpdb->insert($table, $data);
        if ($result === false) {
            return false;
        }
        return intval($wpdb->insert_id);
    }

    public static function get_reservation_by_bc_id($bc_reservation_id) {
        global $wpdb;
        if (!$bc_reservation_id) {
            return null;
        }
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM " . self::table(self::RESERVATIONS_TABLE) . " WHERE bc_reservation_id = %s LIMIT 1",
            $bc_reservation_id
        ));
    }

    public static function get_active_by_session($session_id) {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM " . self::table(self::RESERVATIONS_TABLE) . " WHERE session_id = %s AND status IN ('reserved','pendingOrder','manualReview')",
            $session_id
        ));
    }

    public static function get_expired_reserved($limit = 100) {
        global $wpdb;
        // expires_at is stored as UTC (see BC_SR_Reservation_Manager::parse_datetime),
        // so the comparison must use UTC "now" too, not current_time('mysql') (site-local).
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM " . self::table(self::RESERVATIONS_TABLE) . " WHERE status = 'reserved' AND expires_at IS NOT NULL AND expires_at <= %s ORDER BY expires_at ASC LIMIT %d",
            gmdate('Y-m-d H:i:s'),
            intval($limit)
        ));
    }

    public static function get_active_line($session_id, $cart_item_key) {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT l.*, r.bc_reservation_id, r.session_id FROM " . self::table(self::LINES_TABLE) . " l
             INNER JOIN " . self::table(self::RESERVATIONS_TABLE) . " r ON r.id = l.reservation_id
             WHERE r.session_id = %s AND l.cart_item_key = %s AND l.status IN ('reserved','pendingOrder','manualReview')
             ORDER BY l.id DESC LIMIT 1",
            $session_id,
            $cart_item_key
        ));
    }

    public static function get_lines_for_reservation($reservation_id) {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM " . self::table(self::LINES_TABLE) . " WHERE reservation_id = %d",
            $reservation_id
        ));
    }

    public static function update_reservation_status($id, $status, $error = '') {
        global $wpdb;
        return $wpdb->update(self::table(self::RESERVATIONS_TABLE), array(
            'status' => $status,
            'last_error' => $error,
            'updated_at' => current_time('mysql'),
        ), array('id' => $id));
    }

    /**
     * Atomically transitions a reservation from 'reserved' to 'converting'
     * before attempting BC conversion, so two near-simultaneous conversion
     * attempts for the same reservation (concurrent request, or a stale
     * reservation ID reused by a second, unrelated order) can't both proceed
     * to call BC. Returns false if the reservation wasn't in 'reserved'
     * status when this ran - the caller must not touch its status further
     * in that case, since some other process/order already owns it.
     */
    public static function claim_reservation_for_conversion($id) {
        global $wpdb;
        $updated = $wpdb->update(
            self::table(self::RESERVATIONS_TABLE),
            array('status' => 'converting', 'updated_at' => current_time('mysql')),
            array('id' => $id, 'status' => 'reserved')
        );
        return $updated === 1;
    }

    public static function update_reservation_order($id, $woo_order_id, $woo_order_no) {
        global $wpdb;
        return $wpdb->update(self::table(self::RESERVATIONS_TABLE), array(
            'woo_order_id' => intval($woo_order_id),
            'woo_order_no' => sanitize_text_field($woo_order_no),
            'updated_at' => current_time('mysql'),
        ), array('id' => $id));
    }

    public static function update_line_status($id, $status) {
        global $wpdb;
        return $wpdb->update(self::table(self::LINES_TABLE), array(
            'status' => $status,
            'updated_at' => current_time('mysql'),
        ), array('id' => $id));
    }

    public static function update_lines_status_by_reservation($reservation_id, $status) {
        global $wpdb;
        return $wpdb->update(self::table(self::LINES_TABLE), array(
            'status' => $status,
            'updated_at' => current_time('mysql'),
        ), array('reservation_id' => intval($reservation_id)));
    }

    public static function enqueue_outbox($operation_type, $idempotency_key, $payload, $correlation_id = '') {
        global $wpdb;
        $table = self::table(self::OUTBOX_TABLE);
        $now = current_time('mysql');
        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$table} (operation_type, idempotency_key, correlation_id, payload, status, retry_count, next_retry_at, created_at, updated_at)
             VALUES (%s, %s, %s, %s, 'pending', 0, %s, %s, %s)
             ON DUPLICATE KEY UPDATE payload = VALUES(payload), status = 'pending', updated_at = VALUES(updated_at)",
            $operation_type,
            $idempotency_key,
            $correlation_id,
            wp_json_encode($payload),
            $now,
            $now,
            $now
        ));
    }

    public static function get_due_outbox($limit = 25) {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM " . self::table(self::OUTBOX_TABLE) . " WHERE status IN ('pending','retry') AND (next_retry_at IS NULL OR next_retry_at <= %s) ORDER BY id ASC LIMIT %d",
            current_time('mysql'),
            $limit
        ));
    }

    public static function mark_outbox_done($id, $response) {
        global $wpdb;
        return $wpdb->update(self::table(self::OUTBOX_TABLE), array(
            'status' => 'done',
            'response' => wp_json_encode($response),
            'updated_at' => current_time('mysql'),
        ), array('id' => $id));
    }

    public static function upsert_sync_link($data) {
        global $wpdb;
        $table = self::table(self::SYNC_LINKS_TABLE);
        $now = current_time('mysql');
        $defaults = array(
            'woo_order_id' => 0,
            'woo_order_line_id' => 0,
            'status' => 'pending',
            'created_at' => $now,
            'updated_at' => $now,
        );
        $data = wp_parse_args($data, $defaults);
        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$table} (woo_order_id, woo_order_line_id, bc_reservation_id, bc_sales_order_system_id, bc_sales_order_no, bc_sales_line_system_id, status, created_at, updated_at)
             VALUES (%d, %d, %s, %s, %s, %s, %s, %s, %s)
             ON DUPLICATE KEY UPDATE bc_reservation_id = VALUES(bc_reservation_id), bc_sales_order_system_id = VALUES(bc_sales_order_system_id), bc_sales_order_no = VALUES(bc_sales_order_no), bc_sales_line_system_id = VALUES(bc_sales_line_system_id), status = VALUES(status), updated_at = VALUES(updated_at)",
            intval($data['woo_order_id']),
            intval($data['woo_order_line_id']),
            sanitize_text_field($data['bc_reservation_id'] ?? ''),
            sanitize_text_field($data['bc_sales_order_system_id'] ?? ''),
            sanitize_text_field($data['bc_sales_order_no'] ?? ''),
            sanitize_text_field($data['bc_sales_line_system_id'] ?? ''),
            sanitize_text_field($data['status']),
            $now,
            $now
        ));
    }

    const MAX_OUTBOX_RETRIES = 10;

    /**
     * Backstop cap so an outbox item whose failure type wasn't correctly
     * classified as terminal (see mark_outbox_failed()) doesn't retry
     * hourly forever. Genuinely terminal failures should already be routed
     * to mark_outbox_failed() directly by the caller before ever reaching
     * this many attempts.
     */
    public static function mark_outbox_retry($id, $error, $retry_count) {
        global $wpdb;
        if ($retry_count > self::MAX_OUTBOX_RETRIES) {
            return self::mark_outbox_failed($id, $error . ' (exceeded max retry attempts of ' . self::MAX_OUTBOX_RETRIES . ')');
        }
        $delay = min(3600, max(60, pow(2, min(8, $retry_count)) * 60));
        return $wpdb->update(self::table(self::OUTBOX_TABLE), array(
            'status' => 'retry',
            'retry_count' => $retry_count,
            'next_retry_at' => gmdate('Y-m-d H:i:s', time() + $delay),
            'last_error' => $error,
            'updated_at' => current_time('mysql'),
        ), array('id' => $id));
    }

    /**
     * Terminal failure - stops the outbox item from being picked up again
     * by get_due_outbox() (which only selects 'pending'/'retry'), instead
     * of retrying an operation BC has already definitively rejected.
     */
    public static function mark_outbox_failed($id, $error) {
        global $wpdb;
        return $wpdb->update(self::table(self::OUTBOX_TABLE), array(
            'status' => 'failed',
            'last_error' => $error,
            'updated_at' => current_time('mysql'),
        ), array('id' => $id));
    }

    public static function add_failure($type, $severity, $related_id, $woo_order_id, $payload, $error) {
        global $wpdb;

        $dedup_key = 'bc_sr_failure_dedup_' . md5($type . '|' . $related_id);
        if (get_transient($dedup_key)) {
            return;
        }
        set_transient($dedup_key, 1, 5 * MINUTE_IN_SECONDS);

        $now = current_time('mysql');
        $wpdb->insert(self::table(self::FAILURES_TABLE), array(
            'failure_type' => $type,
            'severity' => $severity,
            'related_id' => $related_id,
            'woo_order_id' => intval($woo_order_id),
            'payload' => wp_json_encode($payload),
            'status' => 'open',
            'last_error' => $error,
            'created_at' => $now,
            'updated_at' => $now,
        ));

        if ($severity === 'critical') {
            self::maybe_notify_admin_critical($type, $related_id, $woo_order_id, $error);
        }
    }

    /**
     * Emails the site admin about a critical failure, rate-limited to one
     * email per failure_type per hour so a repeating error doesn't spam
     * the inbox.
     */
    private static function maybe_notify_admin_critical($type, $related_id, $woo_order_id, $error) {
        $rate_limit_key = 'bc_sr_critical_notified_' . $type;
        if (get_transient($rate_limit_key)) {
            return;
        }
        set_transient($rate_limit_key, 1, HOUR_IN_SECONDS);

        $admin_email = get_option('admin_email');
        if (!$admin_email) {
            return;
        }

        $subject = sprintf(
            /* translators: 1: site name, 2: failure type */
            __('[%1$s] Critical Business Central error: %2$s', 'bc-stock-reservation'),
            get_bloginfo('name'),
            $type
        );

        $body = sprintf(
            /* translators: 1: failure type, 2: related ID, 3: Woo order ID, 4: error message */
            __("A critical Business Central failure was logged.\n\nType: %1\$s\nRelated ID: %2\$s\nWoo Order ID: %3\$s\nError: %4\$s\n\nSee WooCommerce > BC Reservation Recovery for details.", 'bc-stock-reservation'),
            $type,
            $related_id,
            $woo_order_id,
            $error
        );

        wp_mail($admin_email, $subject, $body);
    }

    public static function add_audit($entity_type, $entity_id, $action, $old_status, $new_status, $message, $correlation_id = '') {
        global $wpdb;
        $wpdb->insert(self::table(self::AUDIT_TABLE), array(
            'entity_type' => $entity_type,
            'entity_id' => $entity_id,
            'action' => $action,
            'old_status' => $old_status,
            'new_status' => $new_status,
            'message' => $message,
            'correlation_id' => $correlation_id,
            'created_at' => current_time('mysql'),
        ));
    }

    public static function get_failures($status = 'open', $limit = 100) {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM " . self::table(self::FAILURES_TABLE) . " WHERE status = %s ORDER BY id DESC LIMIT %d",
            $status,
            $limit
        ));
    }

    /**
     * Counts reservation lines still carrying a backorder quantity whose
     * reservation hasn't been released/cancelled - i.e. backorders that are
     * still outstanding, for the wp-admin dashboard widget.
     */
    public static function count_pending_backorders() {
        global $wpdb;
        return (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM " . self::table(self::LINES_TABLE) . "
             WHERE backorder_qty_base > 0 AND status IN ('reserved','pendingOrder','manualReview')"
        );
    }
}

add_filter('cron_schedules', function ($schedules) {
    $schedules['every_minute'] = array(
        'interval' => 60,
        'display'  => __('Every Minute', 'bc-stock-reservation'),
    );
    $schedules['every_five_minutes'] = array(
        'interval' => 300,
        'display'  => __('Every Five Minutes', 'bc-stock-reservation'),
    );
    return $schedules;
});
