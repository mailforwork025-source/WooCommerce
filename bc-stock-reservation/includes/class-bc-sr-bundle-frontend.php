<?php
/**
 * Frontend display for BC Bundles.
 */

defined('ABSPATH') || exit;

class BC_SR_Bundle_Frontend {

    public static function init() {
        add_action('woocommerce_before_add_to_cart_form', array(__CLASS__, 'render_bundle_options'));
        add_filter('woocommerce_add_to_cart_validation', array(__CLASS__, 'validate_bundle_add_to_cart'), 10, 3);
        add_filter('woocommerce_add_cart_item_data', array(__CLASS__, 'add_bundle_data_to_cart'), 10, 2);
        add_filter('woocommerce_get_item_data', array(__CLASS__, 'display_bundle_data_in_cart'), 10, 2);
        add_action('woocommerce_checkout_create_order_line_item', array(__CLASS__, 'add_bundle_data_to_order'), 10, 4);
        add_action('wp_ajax_bc_sr_check_bundle_availability', array(__CLASS__, 'ajax_check_bundle_availability'));
        add_action('wp_ajax_nopriv_bc_sr_check_bundle_availability', array(__CLASS__, 'ajax_check_bundle_availability'));
    }

    public static function render_bundle_options() {
        global $product;
        if (!$product) {
            return;
        }

        $bundle_code = get_post_meta($product->get_id(), '_bc_bundle_code', true);
        if (empty($bundle_code)) {
            return;
        }

        $api = new BC_SR_API_Client();
        $components = $api->get_bundle_components($bundle_code);
        $options = $api->get_bundle_options($bundle_code);

        if (!$components || !is_array($components)) {
            return;
        }

        echo '<div class="bc-sr-bundle-options" data-bundle-code="' . esc_attr($bundle_code) . '">';
        echo '<h3>' . esc_html__('Bundle Configuration', 'bc-stock-reservation') . '</h3>';

        foreach ($components as $component) {
            echo '<div class="bc-sr-bundle-component">';
            echo '<label for="bc_component_' . esc_attr($component['componentCode']) . '"><strong>' . esc_html($component['description']) . '</strong></label><br/>';
            echo '<select name="bc_bundle_components[' . esc_attr($component['componentCode']) . ']" id="bc_component_' . esc_attr($component['componentCode']) . '" class="bc-sr-bundle-select">';
            
            if ($component['type'] === 'Optional') {
                echo '<option value="">' . esc_html__('None', 'bc-stock-reservation') . '</option>';
            } else {
                echo '<option value="">' . esc_html__('Choose an option', 'bc-stock-reservation') . '</option>';
            }

            if (is_array($options)) {
                foreach ($options as $option) {
                    if ($option['componentCode'] === $component['componentCode']) {
                        echo '<option value="' . esc_attr($option['optionCode']) . '">' . esc_html($option['description']) . '</option>';
                    }
                }
            }
            echo '</select>';
            echo '</div><br/>';
        }

        echo '<div class="bc-sr-bundle-availability-message"></div>';
        echo '</div>';

        // Add simple script to check availability via AJAX when dropdowns change
        ?>
        <script>
            jQuery(document).ready(function($) {
                var checkAvailability = function() {
                    var bundleCode = $('.bc-sr-bundle-options').data('bundle-code');
                    var selectedOptions = [];
                    var allRequiredSelected = true;

                    // Reset styling
                    $('.bc-sr-bundle-select').css('border-color', '');

                    $('.bc-sr-bundle-select').each(function() {
                        var compCode = $(this).attr('name').match(/\[(.*?)\]/)[1];
                        var optCode = $(this).val();
                        if (!optCode && $(this).find('option[value=""]').text() === 'Choose an option') {
                            allRequiredSelected = false;
                        }
                        // Send optionTitle instead of componentCode to match new BC logic
                        if (optCode) {
                            selectedOptions.push({ optionTitle: compCode, itemNo: optCode });
                        }
                    });

                    if (allRequiredSelected && selectedOptions.length > 0) {
                        $.post('<?php echo admin_url('admin-ajax.php'); ?>', {
                            action: 'bc_sr_check_bundle_availability',
                            bundle_code: bundleCode,
                            options: JSON.stringify(selectedOptions)
                        }, function(response) {
                            if (response.success) {
                                if (response.data.availableQtyBase > 0) {
                                    $('.bc-sr-bundle-availability-message').html('<p style="color:green;">In Stock</p>');
                                    $('.single_add_to_cart_button').prop('disabled', false);
                                } else {
                                    var outOfStockMsg = '<p style="color:red;">Out of Stock</p>';
                                    if (response.data.componentsAvailability && response.data.componentsAvailability.length > 0) {
                                        var outOfStockComps = [];
                                        $.each(response.data.componentsAvailability, function(i, comp) {
                                            if (comp.availableQtyBase <= 0) {
                                                outOfStockComps.push(comp.optionTitle);
                                                // Highlight dropdown
                                                $('select[name="bc_bundle_components[' + comp.optionTitle + ']"]').css('border-color', 'red');
                                            }
                                        });
                                        if (outOfStockComps.length > 0) {
                                            outOfStockMsg = '<p style="color:red;">This bundle is currently unavailable because <strong>' + outOfStockComps.join(', ') + '</strong> is out of stock.</p>';
                                        }
                                    }
                                    $('.bc-sr-bundle-availability-message').html(outOfStockMsg);
                                    $('.single_add_to_cart_button').prop('disabled', true);
                                }
                            } else {
                                $('.bc-sr-bundle-availability-message').html('<p style="color:red;">Error checking availability.</p>');
                                $('.single_add_to_cart_button').prop('disabled', true);
                            }
                        });
                    } else {
                        $('.single_add_to_cart_button').prop('disabled', true);
                    }
                };

                $('.bc-sr-bundle-select').on('change', checkAvailability);
                checkAvailability(); // Initial check
            });
        </script>
        <?php
    }

    public static function ajax_check_bundle_availability() {
        $bundle_code = isset($_POST['bundle_code']) ? sanitize_text_field($_POST['bundle_code']) : '';
        $options_json = isset($_POST['options']) ? wp_unslash($_POST['options']) : '[]';

        if (empty($bundle_code)) {
            wp_send_json_error(array('message' => 'Missing bundle code.'));
        }

        $api = new BC_SR_API_Client();
        $payload = array(
            'bundleCode' => $bundle_code,
            'optionsJson' => $options_json,
            'locationCode' => get_option('bc_sr_website_location_code', ''),
            'quantity' => 1
        );

        $result = $api->get_bundle_availability($payload);

        if ($result && isset($result['success']) && $result['success']) {
            wp_send_json_success(array(
                'availableQtyBase' => isset($result['availableQtyBase']) ? floatval($result['availableQtyBase']) : 0,
                'componentsAvailability' => isset($result['componentsAvailability']) ? $result['componentsAvailability'] : array()
            ));
        } else {
            wp_send_json_error(array('message' => 'Check failed.'));
        }
    }

    public static function validate_bundle_add_to_cart($passed, $product_id, $quantity) {
        $bundle_code = get_post_meta($product_id, '_bc_bundle_code', true);
        if (!empty($bundle_code)) {
            if (empty($_POST['bc_bundle_components'])) {
                wc_add_notice(__('Please select bundle options.', 'bc-stock-reservation'), 'error');
                return false;
            }
            
            // Re-validate stock on server
            $api = new BC_SR_API_Client();
            $selected_options = array();
            foreach ($_POST['bc_bundle_components'] as $comp => $opt) {
                if (!empty($opt)) {
                    $selected_options[] = array('optionTitle' => sanitize_text_field($comp), 'itemNo' => sanitize_text_field($opt));
                }
            }

            $payload = array(
                'bundleCode' => $bundle_code,
                'optionsJson' => wp_json_encode($selected_options),
                'locationCode' => get_option('bc_sr_website_location_code', ''),
                'quantity' => $quantity
            );
            $result = $api->get_bundle_availability($payload);

            if (!$result || empty($result['success'])) {
                wc_add_notice(__('Unable to verify bundle stock. Please try again.', 'bc-stock-reservation'), 'error');
                return false;
            }

            if (floatval($result['availableQtyBase']) < $quantity) {
                $error_msg = __('Selected options are out of stock.', 'bc-stock-reservation');
                if (isset($result['componentsAvailability']) && is_array($result['componentsAvailability'])) {
                    $out_of_stock = array();
                    foreach ($result['componentsAvailability'] as $comp) {
                        if (floatval($comp['availableQtyBase']) < $quantity) {
                            $out_of_stock[] = $comp['optionTitle'];
                        }
                    }
                    if (!empty($out_of_stock)) {
                        $error_msg = sprintf(__('This bundle is unavailable because %s is out of stock.', 'bc-stock-reservation'), implode(', ', $out_of_stock));
                    }
                }
                wc_add_notice($error_msg, 'error');
                return false;
            }
        }
        return $passed;
    }

    public static function add_bundle_data_to_cart($cart_item_data, $product_id) {
        if (isset($_POST['bc_bundle_components'])) {
            $cart_item_data['bc_bundle_components'] = array_map('sanitize_text_field', $_POST['bc_bundle_components']);
            $cart_item_data['bc_bundle_code'] = get_post_meta($product_id, '_bc_bundle_code', true);
        }
        return $cart_item_data;
    }

    public static function display_bundle_data_in_cart($item_data, $cart_item) {
        if (isset($cart_item['bc_bundle_components'])) {
            foreach ($cart_item['bc_bundle_components'] as $component => $option) {
                if (!empty($option)) {
                    $item_data[] = array(
                        'name' => sanitize_text_field($component),
                        'value' => sanitize_text_field($option),
                        'display' => sanitize_text_field($option)
                    );
                }
            }
        }
        return $item_data;
    }

    public static function add_bundle_data_to_order($item, $cart_item_key, $values, $order) {
        if (isset($values['bc_bundle_components'])) {
            foreach ($values['bc_bundle_components'] as $component => $option) {
                if (!empty($option)) {
                    $item->add_meta_data(sanitize_text_field($component), sanitize_text_field($option), true);
                }
            }
        }
    }
}
