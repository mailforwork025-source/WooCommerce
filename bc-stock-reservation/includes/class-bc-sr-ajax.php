<?php
/**
 * AJAX handlers for frontend interactions.
 */

defined('ABSPATH') || exit;

class BC_SR_Ajax {

    public static function init() {
        add_action('wp_ajax_bc_sr_get_availability', array(__CLASS__, 'get_availability'));
        add_action('wp_ajax_nopriv_bc_sr_get_availability', array(__CLASS__, 'get_availability'));
        add_action('wp_ajax_bc_sr_check_reservation', array(__CLASS__, 'check_reservation'));
        add_action('wp_ajax_nopriv_bc_sr_check_reservation', array(__CLASS__, 'check_reservation'));
    }

    public static function get_availability() {
        check_ajax_referer('bc_sr_nonce', 'nonce');

        $product_id = intval($_POST['product_id'] ?? 0);
        $variation_id = intval($_POST['variation_id'] ?? 0);
        if (!$product_id) {
            wp_send_json_error(array('message' => 'Invalid product'));
        }

        $data = BC_SR_Reservation_Manager::get_availability_for_cart_item(array(
            'product_id' => $product_id,
            'variation_id' => $variation_id,
        ));
        if (!$data) {
            wp_send_json_error(array('message' => 'Availability unavailable'));
        }

        wp_send_json_success($data);
    }

    public static function check_reservation() {
        check_ajax_referer('bc_sr_nonce', 'nonce');

        $session_id = BC_SR_Session::get_session_id();
        $reservations = BC_SR_Database::get_active_by_session($session_id);

        wp_send_json_success(array(
            'active' => !empty($reservations),
            'reservations' => count($reservations),
        ));
    }
}
