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
        if (!BCSR_ENABLE_VARIABLE_TIMELINE) {
            return;
        }

        global $product;
        if (!$product) {
            return;
        }

        // Same _bc_item_no -> _sku fallback chain as
        // BC_SR_Reservation_Manager::get_bc_mapping() - _bc_item_no is never
        // actually written anywhere in this codebase, so without this
        // fallback every normal SKU-mapped product silently got skipped here.
        $mapping = BC_SR_Reservation_Manager::get_bc_mapping($product->get_id());
        $item_no = $mapping['item_no'];
        $bundle_code = get_post_meta($product->get_id(), '_bc_bundle_code', true);

        if (empty($item_no) && empty($bundle_code)) {
            return; // Not a BC product
        }

        $is_bundle = !empty($bundle_code);
        $request_item_no = $is_bundle ? $bundle_code : $item_no;

        // Starts hidden - only shown once a successful response arrives (see
        // JS below). fpp-delivery-time already renders a static delivery
        // line on every product page; this box is a supplementary live
        // estimate, not a replacement, so it must never show a "Calculating"
        // / "Temporarily unavailable" state that looks broken next to it or
        // flashes and vanishes. If BC never responds successfully, this
        // box simply never appears and the static line stands alone.
        echo '<div class="bc-sr-delivery-estimate-container" style="display:none; margin-bottom:15px; padding:10px; border:1px solid #eee; background:#f9f9f9;">';
        echo '<strong>' . esc_html__('Estimated Delivery:', 'bc-stock-reservation') . '</strong> ';
        echo '<span class="bc-sr-delivery-estimate-text"></span>';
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

                    // Stay hidden while in flight - no "Calculating..." flash.
                    // The static fpp-delivery-time line is already visible
                    // elsewhere on the page throughout.
                    $('.bc-sr-delivery-estimate-container').hide();

                    $.post('<?php echo admin_url('admin-ajax.php'); ?>', {
                        action: 'bc_sr_get_delivery_timeline',
                        item_no: itemNo,
                        quantity: qty,
                        is_bundle: isBundle ? 1 : 0,
                        options: JSON.stringify(options)
                    }, function(response) {
                        if (response.success && response.data.deliveryDays !== undefined) {
                            var days = parseInt(response.data.deliveryDays, 10);
                            $('.bc-sr-delivery-estimate-text').text(days + ' Business Days');
                            $('.bc-sr-delivery-estimate-container').show();
                        }
                        // On failure: leave hidden, static line already covers it.
                    }).fail(function() {
                        // Network/AJAX failure: leave hidden, same reasoning.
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
        if (!BCSR_ENABLE_VARIABLE_TIMELINE) {
            wp_send_json_error(array('message' => 'Variable delivery timeline is currently disabled.'));
        }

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
            // Previously discarded the real CalculateDelivery response and
            // returned a bare "Delivery calculation failed." with nothing
            // logged - this is a supplementary/non-blocking estimate (the
            // static fpp-delivery-time line always covers the customer), so
            // 'warning' rather than 'critical', but a silent BC failure here
            // still needs to be visible in the Failure Queue to diagnose.
            BC_SR_Database::add_failure(
                'bc_delivery_timeline_failed',
                'warning',
                $item_no,
                0,
                array('request' => $payload, 'bc_response' => $result),
                BC_SR_Reservation_Manager::describe_bc_error($result, 'CalculateDelivery failed or was unreachable')
            );

            $message = 'Delivery calculation failed.';
            if (defined('WP_DEBUG') && WP_DEBUG) {
                $message .= ' ' . BC_SR_Reservation_Manager::describe_bc_error($result, 'CalculateDelivery failed');
            }
            wp_send_json_error(array('message' => $message));
        }
    }
}
