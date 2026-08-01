<?php
/**
 * Auto-sync of BC bundle codes onto WooCommerce products.
 *
 * Matches each BC bundle to a WooCommerce product by SKU === Bundle Code
 * (Bundle Header has no separate item/SKU field of its own, so this is the
 * only unambiguous link available) and writes _bc_bundle_code
 * programmatically. The admin meta box (BC_SR_Admin::save_bundle_meta_box)
 * remains a manual override: any product saved through that box is marked
 * with _bc_bundle_code_source = 'manual' and this sync will never touch it
 * again.
 */

defined('ABSPATH') || exit;

class BC_SR_Bundle_Sync {

    public static function init() {
        add_action('bc_sr_sync_bundles', array(__CLASS__, 'sync_bundles'));
        add_action('admin_post_bc_sr_sync_bundles_now', array(__CLASS__, 'sync_bundles_now'));
    }

    /**
     * @return array{matched:int, skipped_manual:int, unmatched:int}|array{disabled:true}|false
     *         {disabled:true} if the bundles feature flag is off (checked
     *         first, before any BC API call); false if BC couldn't be
     *         reached.
     */
    public static function sync_bundles() {
        if (!BCSR_ENABLE_BUNDLES) {
            return array('disabled' => true);
        }

        $api = new BC_SR_API_Client();
        $bundles = $api->get_bundle_list();

        // get_api_entity() now returns a {success:false, errorCode,
        // message, statusCode?, rawBody?} array on failure instead of a
        // bare false, so the real HTTP status/error/body can be logged
        // here instead of a single generic string.
        $is_failure = !is_array($bundles) || (isset($bundles['success']) && $bundles['success'] === false);
        if ($is_failure) {
            $detail = is_array($bundles) ? $bundles : array();
            $message = sprintf(
                'Bundle auto-sync could not fetch the bundle list from Business Central. errorCode=%s, statusCode=%s, message=%s%s',
                $detail['errorCode'] ?? 'UNKNOWN',
                $detail['statusCode'] ?? 'n/a',
                $detail['message'] ?? 'no message',
                isset($detail['rawBody']) ? ', rawBody=' . $detail['rawBody'] : ''
            );
            BC_SR_Database::add_failure('bundle_sync', 'warning', '', 0, $detail, $message);
            return false;
        }

        $result = array('matched' => 0, 'skipped_manual' => 0, 'unmatched' => 0);

        foreach ($bundles as $bundle) {
            $code = isset($bundle['code']) ? sanitize_text_field($bundle['code']) : '';
            if ($code === '') {
                continue;
            }

            $product_id = wc_get_product_id_by_sku($code);
            if (!$product_id) {
                $result['unmatched']++;
                continue;
            }

            if (get_post_meta($product_id, '_bc_bundle_code_source', true) === 'manual') {
                $result['skipped_manual']++;
                continue;
            }

            update_post_meta($product_id, '_bc_bundle_code', $code);
            update_post_meta($product_id, '_bc_bundle_code_source', 'auto');
            $result['matched']++;
        }

        update_option('bc_sr_bundle_sync_last_run', current_time('mysql'), false);
        update_option('bc_sr_bundle_sync_last_result', $result, false);

        return $result;
    }

    public static function sync_bundles_now() {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('Permission denied.', 'bc-stock-reservation'));
        }
        check_admin_referer('bc_sr_sync_bundles_now');

        $result = self::sync_bundles();
        if ($result === false) {
            $redirect_args = array('bundle_sync' => 'failed');
        } elseif (!empty($result['disabled'])) {
            $redirect_args = array('bundle_sync' => 'disabled');
        } else {
            $redirect_args = array(
                'bundle_sync' => 'ok',
                'matched' => $result['matched'],
                'unmatched' => $result['unmatched'],
                'skipped_manual' => $result['skipped_manual'],
            );
        }

        wp_safe_redirect(add_query_arg($redirect_args, admin_url('admin.php?page=bc-stock-reservation')));
        exit;
    }
}
