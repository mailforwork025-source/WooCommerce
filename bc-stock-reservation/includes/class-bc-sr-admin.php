<?php
/**
 * Admin settings and recovery screens.
 */

defined('ABSPATH') || exit;

class BC_SR_Admin {

    public static function init() {
        add_action('admin_menu', array(__CLASS__, 'add_menu'));
        add_action('admin_init', array(__CLASS__, 'register_settings'));
        add_action('admin_post_bc_sr_save_secret', array(__CLASS__, 'save_secret'));
        add_action('woocommerce_product_options_stock_fields', array(__CLASS__, 'lock_native_backorders_field'), 20);
        add_action('woocommerce_admin_process_product_object', array(__CLASS__, 'freeze_native_backorders_field'));
        add_action('wp_dashboard_setup', array(__CLASS__, 'add_dashboard_widget'));

        // Bundle Integration
        add_action('add_meta_boxes', array(__CLASS__, 'add_bundle_meta_box'));
        add_action('save_post_product', array(__CLASS__, 'save_bundle_meta_box'));
    }

    /**
     * Resolves the configured backorder notification recipients, falling
     * back to admin_email so the notification is never silently disabled
     * just because the field was left blank.
     *
     * @return string[] Valid email addresses.
     */
    public static function get_backorder_notification_emails() {
        $raw = get_option('bc_sr_backorder_notification_email', '');
        $emails = array_values(array_filter(array_map('trim', explode(',', $raw)), 'is_email'));
        if (empty($emails)) {
            $admin_email = get_option('admin_email');
            return $admin_email ? array($admin_email) : array();
        }
        return $emails;
    }

    public static function add_dashboard_widget() {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }
        wp_add_dashboard_widget(
            'bc_sr_backorder_widget',
            __('Pending Backorders', 'bc-stock-reservation'),
            array(__CLASS__, 'render_dashboard_widget')
        );
    }

    public static function render_dashboard_widget() {
        $count = BC_SR_Database::count_pending_backorders();
        ?>
        <p style="font-size:2em;font-weight:600;margin:0 0 .25em;"><?php echo esc_html(number_format_i18n($count)); ?></p>
        <p><?php esc_html_e('Reservation line items currently carrying an outstanding backorder quantity.', 'bc-stock-reservation'); ?></p>
        <?php
    }

    /**
     * BC Bundle Integration Meta Box
     */
    public static function add_bundle_meta_box() {
        if (!BCSR_ENABLE_BUNDLES) {
            return;
        }

        add_meta_box(
            'bc_sr_bundle_meta_box',
            __('Business Central Bundle', 'bc-stock-reservation'),
            array(__CLASS__, 'render_bundle_meta_box'),
            'product',
            'side',
            'default'
        );
    }

    public static function render_bundle_meta_box($post) {
        if (!BCSR_ENABLE_BUNDLES) {
            return;
        }

        $bundle_code = get_post_meta($post->ID, '_bc_bundle_code', true);
        wp_nonce_field('bc_sr_save_bundle', 'bc_sr_bundle_nonce');
        ?>
        <p>
            <label for="bc_bundle_code"><strong><?php esc_html_e('Bundle Code', 'bc-stock-reservation'); ?></strong></label>
            <input type="text" id="bc_bundle_code" name="bc_bundle_code" value="<?php echo esc_attr($bundle_code); ?>" style="width:100%;" />
            <br />
            <span class="description"><?php esc_html_e('Enter the Business Central Bundle Code (e.g. OFFICE-CHAIR-001). Leave blank for regular products.', 'bc-stock-reservation'); ?></span>
        </p>
        <?php
    }

    public static function save_bundle_meta_box($post_id) {
        if (!BCSR_ENABLE_BUNDLES) {
            return;
        }

        if (!isset($_POST['bc_sr_bundle_nonce']) || !wp_verify_nonce($_POST['bc_sr_bundle_nonce'], 'bc_sr_save_bundle')) {
            return;
        }
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }
        if (!current_user_can('edit_post', $post_id)) {
            return;
        }

        if (isset($_POST['bc_bundle_code'])) {
            $code = sanitize_text_field($_POST['bc_bundle_code']);
            update_post_meta($post_id, '_bc_bundle_code', $code);
            // Marks this product as manually configured so BC_SR_Bundle_Sync's
            // scheduled auto-sync never overwrites it, even if a later BC
            // bundle list also happens to match this product's SKU. Blank
            // code = admin explicitly cleared it, which is also an override.
            update_post_meta($post_id, '_bc_bundle_code_source', 'manual');
        }
    }

    /**
     * BC's per-item backorderEnabled flag is now the sole authority for
     * backorders, so the native "Allow backorders?" field is disabled in
     * the UI to prevent shop managers from setting it independently.
     */
    public static function lock_native_backorders_field() {
        ?>
        <p class="form-field bc_sr_backorders_locked_field">
            <?php esc_html_e('Backorder settings are managed by Business Central. This field is disabled to prevent configuration conflicts.', 'bc-stock-reservation'); ?>
        </p>
        <script>
            jQuery(function($) {
                $('#_backorders').prop('disabled', true);
            });
        </script>
        <?php
    }

    /**
     * Runs before $product->save() persists the product-edit-screen
     * submission. Overwrites whatever was submitted for _backorders
     * (bypassed JS disable, direct POST, bulk edit, REST, etc.) back to
     * its last-persisted value, since BC is now the sole authority.
     */
    public static function freeze_native_backorders_field($product) {
        if (!$product instanceof WC_Product) {
            return;
        }
        $frozen_value = get_post_meta($product->get_id(), '_backorders', true) ?: 'no';
        $product->set_backorders($frozen_value);
    }

    public static function add_menu() {
        add_submenu_page(
            'woocommerce',
            __('BC Stock Reservation', 'bc-stock-reservation'),
            __('BC Stock Reservation', 'bc-stock-reservation'),
            'manage_woocommerce',
            'bc-stock-reservation',
            array(__CLASS__, 'render_settings_page')
        );

        add_submenu_page(
            'woocommerce',
            __('BC Reservation Recovery', 'bc-stock-reservation'),
            __('BC Reservation Recovery', 'bc-stock-reservation'),
            'manage_woocommerce',
            'bc-stock-reservation-recovery',
            array(__CLASS__, 'render_recovery_page')
        );

        add_submenu_page(
            'woocommerce',
            __('BC Debug Trace', 'bc-stock-reservation'),
            __('BC Debug Trace', 'bc-stock-reservation'),
            'manage_woocommerce',
            'bc-stock-reservation-debug',
            array(__CLASS__, 'render_debug_trace_page')
        );
    }

    /**
     * Temporary diagnostic sink for the checkout -> convert_to_pending_order
     * flow, viewable from wp-admin without SFTP/SSH. Capped to the most
     * recent 200 lines so the option doesn't grow unbounded.
     */
    public static function trace($line) {
        $existing = get_option('bc_sr_debug_trace', '');
        $lines = explode("\n", trim($existing));
        $lines[] = '[' . current_time('mysql') . '] ' . $line;
        if (count($lines) > 200) {
            $lines = array_slice($lines, -200);
        }
        update_option('bc_sr_debug_trace', implode("\n", $lines), false);
    }

    public static function register_settings() {
        $fields = array(
            'bc_sr_tenant_id',
            'bc_sr_client_id',
            'bc_sr_environment',
            'bc_sr_company_id',
            'bc_sr_company_name',
            'bc_sr_actions_service_name',
            'bc_sr_website_location_code',
            'bc_sr_default_uom_code',
            'bc_sr_enable_reservations',
            'bc_sr_enable_backorders',
            'bc_sr_reservation_duration',
            'bc_sr_warning_seconds',
            'bc_sr_api_timeout',
            'bc_sr_backorder_notification_email',
        );

        foreach ($fields as $field) {
            register_setting('bc_sr_settings', $field, array(
                'sanitize_callback' => array(__CLASS__, 'sanitize_setting'),
            ));
        }
    }

    public static function sanitize_setting($value) {
        if (is_array($value)) {
            return array_map('sanitize_text_field', $value);
        }
        return sanitize_text_field((string) $value);
    }

    public static function save_secret() {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('Permission denied.', 'bc-stock-reservation'));
        }
        check_admin_referer('bc_sr_save_secret');
        if (!empty($_POST['bc_sr_client_secret_new'])) {
            BC_SR_Secure_Settings::save_client_secret(wp_unslash($_POST['bc_sr_client_secret_new']));
            BC_SR_Database::add_audit('settings', 'client_secret', 'rotate_secret', '', 'configured', 'Client secret rotated from admin UI.');
        }
        wp_safe_redirect(admin_url('admin.php?page=bc-stock-reservation&secret_saved=1'));
        exit;
    }

    public static function render_settings_page() {
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('BC Stock Reservation Settings', 'bc-stock-reservation'); ?></h1>
            <?php if (!empty($_GET['secret_saved'])) : ?>
                <div class="notice notice-success"><p><?php esc_html_e('Client secret updated.', 'bc-stock-reservation'); ?></p></div>
            <?php endif; ?>

            <form method="post" action="options.php">
                <?php settings_fields('bc_sr_settings'); ?>
                <table class="form-table">
                    <tr><th colspan="2"><h2><?php esc_html_e('Business Central Connection', 'bc-stock-reservation'); ?></h2></th></tr>
                    <?php self::text_row('bc_sr_tenant_id', __('Azure AD Tenant ID', 'bc-stock-reservation')); ?>
                    <?php self::text_row('bc_sr_client_id', __('Client ID', 'bc-stock-reservation')); ?>
                    <?php self::text_row('bc_sr_environment', __('BC Environment', 'bc-stock-reservation'), 'production'); ?>
                    <?php self::text_row('bc_sr_company_id', __('Company ID (GUID)', 'bc-stock-reservation')); ?>
                    <?php self::text_row('bc_sr_company_name', __('Company Name for OData Actions', 'bc-stock-reservation')); ?>
                    <?php self::text_row('bc_sr_actions_service_name', __('Published Action Codeunit Service Name', 'bc-stock-reservation'), 'BCSR_API_Actions'); ?>
                    <?php self::text_row('bc_sr_api_timeout', __('API Timeout Seconds', 'bc-stock-reservation'), '20', 'number'); ?>

                    <tr><th colspan="2"><h2><?php esc_html_e('Reservation Settings', 'bc-stock-reservation'); ?></h2></th></tr>
                    <?php self::select_row('bc_sr_enable_reservations', __('Enable Reservations', 'bc-stock-reservation')); ?>
                    <?php self::select_row('bc_sr_enable_backorders', __('Enable Backorders', 'bc-stock-reservation'), __('Site-wide kill switch only. Whether backorders apply to a specific product is decided entirely by Business Central\'s per-item flag - this does not turn backorders on for any individual item.', 'bc-stock-reservation')); ?>
                    <?php self::text_row('bc_sr_website_location_code', __('Website Location Code', 'bc-stock-reservation')); ?>
                    <?php self::text_row('bc_sr_default_uom_code', __('Default UOM Code', 'bc-stock-reservation'), 'PCS'); ?>
                    <?php self::text_row('bc_sr_reservation_duration', __('Reservation Duration Minutes', 'bc-stock-reservation'), '15', 'number'); ?>
                    <?php self::text_row('bc_sr_warning_seconds', __('Expiry Warning Seconds', 'bc-stock-reservation'), '120', 'number'); ?>

                    <tr><th colspan="2"><h2><?php esc_html_e('Backorder Notifications', 'bc-stock-reservation'); ?></h2></th></tr>
                    <?php self::text_row('bc_sr_backorder_notification_email', __('Backorder Notification Email', 'bc-stock-reservation'), '', 'text', __('Comma-separated for multiple addresses. Leave blank to use the site admin email.', 'bc-stock-reservation')); ?>
                </table>
                <?php submit_button(); ?>
            </form>

            <hr>
            <h2><?php esc_html_e('Client Secret Rotation', 'bc-stock-reservation'); ?></h2>
            <p>
                <?php echo esc_html(BC_SR_Secure_Settings::is_secret_configured() ? __('Secret configured.', 'bc-stock-reservation') : __('Secret not configured.', 'bc-stock-reservation')); ?>
                <?php esc_html_e('The stored secret is never displayed.', 'bc-stock-reservation'); ?>
            </p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field('bc_sr_save_secret'); ?>
                <input type="hidden" name="action" value="bc_sr_save_secret" />
                <input type="password" name="bc_sr_client_secret_new" class="regular-text" autocomplete="new-password" placeholder="<?php esc_attr_e('New client secret', 'bc-stock-reservation'); ?>" />
                <?php submit_button(__('Rotate Secret', 'bc-stock-reservation'), 'secondary', 'submit', false); ?>
            </form>

            <?php if (BCSR_ENABLE_BUNDLES) : ?>
            <hr>
            <h2><?php esc_html_e('Bundle Auto-Sync', 'bc-stock-reservation'); ?></h2>
            <?php if (isset($_GET['bundle_sync']) && $_GET['bundle_sync'] === 'ok') : ?>
                <div class="notice notice-success">
                    <p><?php printf(
                        /* translators: 1: matched count, 2: unmatched count, 3: skipped-manual count */
                        esc_html__('Sync complete: %1$d matched, %2$d unmatched (no product with that SKU), %3$d skipped (manually overridden).', 'bc-stock-reservation'),
                        intval($_GET['matched'] ?? 0),
                        intval($_GET['unmatched'] ?? 0),
                        intval($_GET['skipped_manual'] ?? 0)
                    ); ?></p>
                </div>
            <?php elseif (isset($_GET['bundle_sync']) && $_GET['bundle_sync'] === 'failed') : ?>
                <div class="notice notice-error"><p><?php esc_html_e('Bundle sync failed - could not fetch the bundle list from Business Central. Check API configuration above.', 'bc-stock-reservation'); ?></p></div>
            <?php elseif (isset($_GET['bundle_sync']) && $_GET['bundle_sync'] === 'disabled') : ?>
                <div class="notice notice-warning"><p><?php esc_html_e('Bundle products are currently disabled on this environment (BCSR_ENABLE_BUNDLES is false).', 'bc-stock-reservation'); ?></p></div>
            <?php endif; ?>
            <p>
                <?php
                $last_run = get_option('bc_sr_bundle_sync_last_run', '');
                echo $last_run
                    ? esc_html(sprintf(__('Last run: %s', 'bc-stock-reservation'), $last_run))
                    : esc_html__('Never run yet. Runs automatically every hour, or trigger it now:', 'bc-stock-reservation');
                ?>
            </p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field('bc_sr_sync_bundles_now'); ?>
                <input type="hidden" name="action" value="bc_sr_sync_bundles_now" />
                <?php submit_button(__('Sync Bundles Now', 'bc-stock-reservation'), 'secondary', 'submit', false); ?>
            </form>
            <?php endif; ?>
        </div>
        <?php
    }

    public static function render_recovery_page() {
        $failures = BC_SR_Database::get_failures('open', 100);
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('BC Reservation Recovery', 'bc-stock-reservation'); ?></h1>
            <p><?php esc_html_e('Open failures requiring retry or operational review.', 'bc-stock-reservation'); ?></p>
            <table class="widefat striped">
                <thead>
                    <tr>
                        <th><?php esc_html_e('ID', 'bc-stock-reservation'); ?></th>
                        <th><?php esc_html_e('Type', 'bc-stock-reservation'); ?></th>
                        <th><?php esc_html_e('Severity', 'bc-stock-reservation'); ?></th>
                        <th><?php esc_html_e('Woo Order', 'bc-stock-reservation'); ?></th>
                        <th><?php esc_html_e('Related', 'bc-stock-reservation'); ?></th>
                        <th><?php esc_html_e('Last Error', 'bc-stock-reservation'); ?></th>
                        <th><?php esc_html_e('Created', 'bc-stock-reservation'); ?></th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($failures)) : ?>
                    <tr><td colspan="7"><?php esc_html_e('No open failures.', 'bc-stock-reservation'); ?></td></tr>
                <?php else : ?>
                    <?php foreach ($failures as $failure) : ?>
                        <tr>
                            <td><?php echo esc_html($failure->id); ?></td>
                            <td><?php echo esc_html($failure->failure_type); ?></td>
                            <td><?php echo esc_html($failure->severity); ?></td>
                            <td><?php echo esc_html($failure->woo_order_id); ?></td>
                            <td><?php echo esc_html($failure->related_id); ?></td>
                            <td><?php echo esc_html(wp_trim_words($failure->last_error, 20)); ?></td>
                            <td><?php echo esc_html($failure->created_at); ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php
    }

    public static function render_debug_trace_page() {
        if (!empty($_POST['bc_sr_clear_trace']) && check_admin_referer('bc_sr_clear_trace')) {
            delete_option('bc_sr_debug_trace');
        }
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('BC Debug Trace', 'bc-stock-reservation'); ?></h1>
            <p><?php esc_html_e('Temporary diagnostic log for the checkout order-processed to convert_to_pending_order flow. Place a test order, then refresh this page.', 'bc-stock-reservation'); ?></p>
            <form method="post">
                <?php wp_nonce_field('bc_sr_clear_trace'); ?>
                <input type="hidden" name="bc_sr_clear_trace" value="1" />
                <?php submit_button(__('Clear Trace', 'bc-stock-reservation'), 'secondary', 'submit', false); ?>
            </form>
            <pre style="background:#fff;padding:1em;border:1px solid #ccd0d4;max-height:600px;overflow:auto;"><?php echo esc_html(get_option('bc_sr_debug_trace', __('(empty)', 'bc-stock-reservation'))); ?></pre>
        </div>
        <?php
    }

    private static function text_row($option, $label, $default = '', $type = 'text', $description = '') {
        ?>
        <tr>
            <th><label for="<?php echo esc_attr($option); ?>"><?php echo esc_html($label); ?></label></th>
            <td>
                <input type="<?php echo esc_attr($type); ?>" id="<?php echo esc_attr($option); ?>" name="<?php echo esc_attr($option); ?>" value="<?php echo esc_attr(get_option($option, $default)); ?>" class="regular-text" />
                <?php if ($description) : ?>
                    <p class="description"><?php echo esc_html($description); ?></p>
                <?php endif; ?>
            </td>
        </tr>
        <?php
    }

    private static function select_row($option, $label, $description = '') {
        ?>
        <tr>
            <th><label for="<?php echo esc_attr($option); ?>"><?php echo esc_html($label); ?></label></th>
            <td>
                <select id="<?php echo esc_attr($option); ?>" name="<?php echo esc_attr($option); ?>">
                    <option value="yes" <?php selected(get_option($option, 'yes'), 'yes'); ?>><?php esc_html_e('Yes', 'bc-stock-reservation'); ?></option>
                    <option value="no" <?php selected(get_option($option, 'yes'), 'no'); ?>><?php esc_html_e('No', 'bc-stock-reservation'); ?></option>
                </select>
                <?php if ($description) : ?>
                    <p class="description"><?php echo esc_html($description); ?></p>
                <?php endif; ?>
            </td>
        </tr>
        <?php
    }
}
