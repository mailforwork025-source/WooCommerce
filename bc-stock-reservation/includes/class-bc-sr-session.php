<?php
/**
 * Session management for cart reservations.
 */

defined('ABSPATH') || exit;

class BC_SR_Session {

    const COOKIE_NAME = 'bc_sr_session_id';

    public static function init() {
        if (!self::get_session_id()) {
            self::create_session();
        }
    }

    public static function get_session_id() {
        if (isset($_COOKIE[self::COOKIE_NAME]) && !empty($_COOKIE[self::COOKIE_NAME])) {
            return sanitize_text_field(wp_unslash($_COOKIE[self::COOKIE_NAME]));
        }

        if (function_exists('WC') && WC()->session) {
            $wc_session = WC()->session->get('bc_sr_session_id');
            if ($wc_session) {
                return $wc_session;
            }
        }

        return '';
    }

    public static function create_session() {
        $session_id = wp_generate_uuid4();

        if (function_exists('WC') && WC()->session) {
            WC()->session->set('bc_sr_session_id', $session_id);
        }

        if (!headers_sent()) {
            setcookie(
                self::COOKIE_NAME,
                $session_id,
                time() + DAY_IN_SECONDS,
                COOKIEPATH,
                COOKIE_DOMAIN,
                is_ssl(),
                true
            );
        }

        return $session_id;
    }

    public static function get_customer_id() {
        if (is_user_logged_in()) {
            return (string) get_current_user_id();
        }
        return 'guest_' . self::get_session_id();
    }
}
