<?php
/**
 * Frontend display for Variable Delivery Timeline.
 */

defined('ABSPATH') || exit;

class BC_SR_Delivery_Frontend {

    public static function init() {
        // Add delivery info placeholder before add to cart button
        add_action('woocommerce_before_add_to_cart_button', array(__CLASS__, 'render_delivery_estimate'), 15);
        add_action('wp_ajax_bc_sr_get_delivery_timeline', array(__CLASS__, 'ajax_get_delivery_timeline'));
        add_action('wp_ajax_nopriv_bc_sr_get_delivery_timeline', array(__CLASS__, 'ajax_get_delivery_timeline'));
    }

    public static function render_delivery_estimate() {
        global $product;
        if (!$product) {
            return;
        }

        $item_no = get_post_meta($product->get_id(), '_bc_item_no', true);
        $bundle_code = get_post_meta($product->get_id(), '_bc_bundle_code', true);

        if (empty($item_no) && empty($bundle_code)) {
            return; // Not a BC product
        }

        $is_bundle = !empty($bundle_code);
        $request_item_no = $is_bundle ? $bundle_code : $item_no;

        echo '<div class="bc-sr-delivery-estimate-container" style="margin-bottom:15px; padding:10px; border:1px solid #eee; background:#f9f9f9;">';
        echo '<strong>' . esc_html__('Estimated Delivery:', 'bc-stock-reservation') . '</strong> ';
        echo '<span class="bc-sr-delivery-estimate-text">' . esc_html__('Calculating...', 'bc-stock-reservation') . '</span>';
        echo '</div>';

        ?>
        <script>
            jQuery(document).ready(function($) {
                var fetchDeliveryTimeline = function() {
                    var qty = $('input[name="quantity"]').val() || 1;
                    var itemNo = '<?php echo esc_js($request_item_no); ?>';
                    var isBundle = <?php echo $is_bundle ? 'true' : 'false'; ?>;
                    var options = [];

                    if (isBundle) {
                        $('.bc-sr-bundle-select').each(function() {
                            var compCode = $(this).attr('name').match(/\[(.*?)\]/)[1];
                            var optCode = $(this).val();
                            if (optCode) {
                                options.push({ optionTitle: compCode, itemNo: optCode });
                            }
                        });
                    }

                    $('.bc-sr-delivery-estimate-text').html('<em>Calculating...</em>');

                    $.post('<?php echo admin_url('admin-ajax.php'); ?>', {
                        action: 'bc_sr_get_delivery_timeline',
                        item_no: itemNo,
                        quantity: qty,
                        is_bundle: isBundle ? 1 : 0,
                        options: JSON.stringify(options)
                    }, function(response) {
                        if (response.success && response.data.deliveryDays !== undefined) {
                            var days = parseInt(response.data.deliveryDays, 10);
                            $('.bc-sr-delivery-estimate-text').html(days + ' Business Days');
                        } else {
                            $('.bc-sr-delivery-estimate-text').html('Temporarily unavailable');
                        }
                    }).fail(function() {
                        $('.bc-sr-delivery-estimate-text').html('Temporarily unavailable');
                    });
                };

                // Fetch on quantity change
                $('input[name="quantity"]').on('change input', fetchDeliveryTimeline);
                
                // Fetch on bundle option change
                $('.bc-sr-bundle-select').on('change', fetchDeliveryTimeline);

                // Initial fetch
                fetchDeliveryTimeline();
            });
        </script>
        <?php
    }

    public static function ajax_get_delivery_timeline() {
        $item_no = isset($_POST['item_no']) ? sanitize_text_field($_POST['item_no']) : '';
        $quantity = isset($_POST['quantity']) ? floatval($_POST['quantity']) : 1;
        $is_bundle = !empty($_POST['is_bundle']);
        $options_json = isset($_POST['options']) ? wp_unslash($_POST['options']) : '[]';

        if (empty($item_no)) {
            wp_send_json_error(array('message' => 'Missing item number.'));
        }

        $api = new BC_SR_API_Client();
        $payload = array(
            'itemNo' => $item_no,
            'quantity' => $quantity,
            'isBundle' => $is_bundle,
            'optionsJson' => $options_json
        );

        $result = $api->get_delivery_timeline($payload);

        if ($result && isset($result['success']) && $result['success']) {
            wp_send_json_success(array(
                'deliveryDays' => intval($result['deliveryDays']),
                'estimatedDeliveryDate' => sanitize_text_field($result['estimatedDeliveryDate'])
            ));
        } else {
            wp_send_json_error(array('message' => 'Delivery calculation failed.'));
        }
    }
}
