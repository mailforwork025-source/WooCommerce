<?php
/**
 * Frontend display for BC Bundles.
 */

defined('ABSPATH') || exit;

class BC_SR_Bundle_Frontend {

    public static function init() {
        // Must be inside the <form class="cart"> (woocommerce_before_add_to_cart_form
        // fires BEFORE the form tag opens) - otherwise these <select> fields
        // are never part of the native Add to Cart submission at all. The
        // AJAX availability/price checks read the selection directly via JS
        // regardless of form placement, which is why the UI looked correct
        // while the real POST silently carried no bc_bundle_components,
        // making validate_bundle_add_to_cart() always see an empty selection.
        add_action('woocommerce_before_add_to_cart_button', array(__CLASS__, 'render_bundle_options'));
        add_filter('woocommerce_add_to_cart_validation', array(__CLASS__, 'validate_bundle_add_to_cart'), 10, 3);
        // BC_SR_Cart_Handler::on_add_to_cart() now skips bundle products
        // entirely, so this is the sole place a bundle actually gets
        // reserved - mirrors on_add_to_cart()'s own pattern exactly, reusing
        // the same reserve_cart_item()/store_session_line_state() normal
        // items use, so the reservation countdown, checkout conversion, and
        // backorder notice all behave identically for both.
        add_action('woocommerce_add_to_cart', array(__CLASS__, 'on_bundle_add_to_cart'), 10, 6);
        add_filter('woocommerce_add_cart_item_data', array(__CLASS__, 'add_bundle_data_to_cart'), 10, 2);
        add_action('woocommerce_before_calculate_totals', array(__CLASS__, 'adjust_bundle_cart_item_prices'), 10, 1);
        // display_bundle_data_in_cart() (woocommerce_get_item_data) is
        // intentionally NOT hooked - customers should only see the bundle's
        // total price on cart/checkout, not a per-option breakdown. The
        // resolved labels are still captured into bc_bundle_component_labels
        // by add_bundle_data_to_cart() below, purely so
        // add_bundle_data_to_order() has them to write into admin-only order
        // meta - the method itself is kept (not deleted) in case a future
        // admin-facing cart view wants to reuse it.
        add_action('woocommerce_checkout_create_order_line_item', array(__CLASS__, 'add_bundle_data_to_order'), 10, 4);
        add_action('wp_ajax_bc_sr_check_bundle_availability', array(__CLASS__, 'ajax_check_bundle_availability'));
        add_action('wp_ajax_nopriv_bc_sr_check_bundle_availability', array(__CLASS__, 'ajax_check_bundle_availability'));
    }

    /**
     * Components whose description matches this get swatch-rendered options
     * instead of text pills - name-based fallback only, used when BC's own
     * "Display Style" field (see resolve_display_style()) is genuinely
     * absent, e.g. older/un-migrated bundle data.
     */
    private static function is_color_component($description) {
        return (bool) preg_match('/color|colour/i', (string) $description);
    }

    /**
     * BC's explicit per-group setting now takes priority over guessing from
     * the component name - "Bundle Item Option"."Display Style" is an AL
     * Option field (Tile/Capsule), exposed as displayStyle text via
     * APIBundleComponents. Falls back to name-based guessing only when the
     * field is missing/blank entirely (not just when it's "Capsule"),
     * so bundles never migrated to the new field keep working as before.
     */
    private static function resolve_display_style($component) {
        $raw = trim((string) ($component['displayStyle'] ?? ''));
        if ($raw !== '') {
            return strtolower($raw) === 'tile' ? 'tile' : 'capsule';
        }
        return self::is_color_component($component['description'] ?? '') ? 'tile' : 'capsule';
    }

    /**
     * BC's "Color Hex Code" field is free text, so validate before trusting
     * it as CSS - returns a normalized "#rrggbb" or '' if empty/invalid,
     * which callers treat as "fall back to a text pill for this option".
     */
    private static function normalize_color_hex($hex) {
        $hex = trim((string) $hex);
        if ($hex === '') {
            return '';
        }
        if ($hex[0] !== '#') {
            $hex = '#' . $hex;
        }
        return preg_match('/^#[0-9a-f]{6}$/i', $hex) ? $hex : '';
    }

    /**
     * Single source of truth for "what text represents this option to a
     * human" - Display Label if set, else Item Description. Used for
     * pill/swatch text and for the cart/checkout/order display text, so
     * both stay in sync instead of drifting via separate fallback logic.
     */
    private static function resolve_option_label($option) {
        $label = trim((string) ($option['displayLabel'] ?? ''));
        if ($label === '') {
            $label = (string) ($option['description'] ?? '');
        }
        return $label;
    }

    public static function render_bundle_options() {
        if (!BCSR_ENABLE_BUNDLES) {
            return;
        }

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
        // Same {success:false, ...} error shape as $components - never treat
        // it as a real options list further down.
        if (is_array($options) && isset($options['success']) && $options['success'] === false) {
            $options = false;
        }

        // A configured bundle (bundle_code is set) that BC can't answer right
        // now must say so, not vanish - a silently-missing section looks like
        // "this isn't a bundle" rather than "bundle data is down", which is
        // misleading on a product the merchant explicitly marked as a bundle.
        // validate_bundle_add_to_cart() already blocks the actual purchase
        // when no components were selected, so this is display-only.
        //
        // get_api_entity() now returns a {success:false, ...} error array
        // instead of a bare false on failure (so callers can log the real
        // reason) - must be treated as unavailable here too, same as the
        // old bare-false case.
        if (!$components || !is_array($components) || (isset($components['success']) && $components['success'] === false)) {
            echo '<div class="bc-sr-bundle-options bc-sr-bundle-unavailable" style="margin-bottom:15px; padding:10px; border:1px solid #eee; background:#f9f9f9;">';
            echo '<p>' . esc_html__('Bundle configuration options are temporarily unavailable. Please contact us to complete this order, or try again shortly.', 'bc-stock-reservation') . '</p>';
            echo '</div>';
            return;
        }

        echo '<div class="bc-sr-bundle-options" data-bundle-code="' . esc_attr($bundle_code) . '">';
        echo '<h3>' . esc_html__('Bundle Configuration', 'bc-stock-reservation') . '</h3>';

        foreach ($components as $component) {
            $is_optional = isset($component['type']) && $component['type'] === 'Optional';
            $use_tile = self::resolve_display_style($component) === 'tile';
            $component_options = array();
            if (is_array($options)) {
                foreach ($options as $option) {
                    if ($option['componentCode'] === $component['componentCode']) {
                        $component_options[] = $option;
                    }
                }
            }

            // A required component with exactly one option has nothing for
            // the customer to meaningfully click - the single pill LOOKS
            // like the obvious/only choice, but nothing before this made it
            // an actual selection: the <select> defaulted to its empty
            // placeholder <option> and the pill never got --selected, so
            // the hidden select's value stayed "" until a click that had no
            // visible reason to happen. That silently broke both bundle
            // validation (a component that "looks selected" but posts
            // empty) and combination-rule matching (evaluateCombinationRules()
            // reads .val() on load, which was always "" here). Optional
            // components are deliberately excluded - a merchant marking a
            // component Optional means "None" must stay the genuine default,
            // even with only one real alternative.
            $auto_selected_code = (!$is_optional && count($component_options) === 1)
                ? $component_options[0]['optionCode']
                : null;

            echo '<div class="bc-sr-bundle-component">';
            echo '<p class="bundle-option-label">' . esc_html($component['description']) . '</p>';

            // Hidden <select> stays the single source of truth for the
            // existing name="bc_bundle_components[...]" contract that
            // checkAvailability(), validate_bundle_add_to_cart() and
            // adjust_bundle_cart_item_prices() all key off of - the pills
            // below only ever drive this element's value/change event,
            // never replace the underlying data.
            echo '<select name="bc_bundle_components[' . esc_attr($component['componentCode']) . ']" id="bc_component_' . esc_attr($component['componentCode']) . '" class="bc-sr-bundle-select" data-affects-image="' . (!empty($component['affectsImage']) ? '1' : '0') . '" style="display:none;">';

            // No Required/Optional field exists on "Bundle Item Option" in BC
            // today, so a missing type defaults to required - never let a
            // mandatory selection look skippable.
            if ($is_optional) {
                echo '<option value="">' . esc_html__('None', 'bc-stock-reservation') . '</option>';
            } else {
                echo '<option value="">' . esc_html__('Choose an option', 'bc-stock-reservation') . '</option>';
            }

            foreach ($component_options as $option) {
                $selected_attr = ($auto_selected_code === $option['optionCode']) ? ' selected' : '';
                echo '<option value="' . esc_attr($option['optionCode']) . '" data-price="' . esc_attr($option['price'] ?? 0) . '"' . $selected_attr . '>' . esc_html($option['description']) . '</option>';
            }
            echo '</select>';

            echo '<div class="bc-sr-bundle-pills" data-component="' . esc_attr($component['componentCode']) . '">';
            if ($is_optional) {
                echo '<button type="button" class="bc-sr-bundle-pill" data-value="">' . esc_html__('None', 'bc-stock-reservation') . '</button>';
            }
            foreach ($component_options as $option) {
                $hex = $use_tile ? self::normalize_color_hex($option['colorHex'] ?? '') : '';
                // "Display Label" is purely cosmetic (pill/swatch text) - the
                // <option>/<select> above still carries "Item Description"
                // untouched, so nothing that reads the hidden select (price
                // roll-up) is affected.
                $label = self::resolve_option_label($option);
                $image_url = esc_url_raw((string) ($option['imageUrl'] ?? ''));
                $image_attr = $image_url ? ' data-image="' . esc_attr($image_url) . '"' : '';
                // Mirrors the <option selected> above, so the pill's visual
                // state and the hidden select's actual value agree from
                // first paint - not just "looks selected" while the select
                // still posts empty.
                $selected_class = ($auto_selected_code === $option['optionCode']) ? ' bc-sr-bundle-pill--selected' : '';

                if ($use_tile && $image_url) {
                    // Image tile takes priority over a solid-color square
                    // when both exist - colorHex stays in the data either
                    // way, as a fallback for options that lose their image
                    // later, not because it's shown alongside the image.
                    echo '<button type="button" class="bc-sr-bundle-pill bc-sr-bundle-pill--swatch' . $selected_class . '" data-value="' . esc_attr($option['optionCode']) . '"' . $image_attr . ' title="' . esc_attr($label) . '" aria-label="' . esc_attr($label) . '"><img src="' . esc_url($image_url) . '" alt="' . esc_attr($label) . '" loading="lazy" /></button>';
                } elseif ($hex) {
                    // Solid-color square degrades to a plain text pill
                    // per-option (not per-component) whenever this specific
                    // option has neither an image nor a valid hex, so an
                    // incomplete BC data entry doesn't make the whole
                    // "Color" group unusable.
                    echo '<button type="button" class="bc-sr-bundle-pill bc-sr-bundle-pill--swatch' . $selected_class . '" data-value="' . esc_attr($option['optionCode']) . '"' . $image_attr . ' style="background-color:' . esc_attr($hex) . ';" title="' . esc_attr($label) . '" aria-label="' . esc_attr($label) . '"></button>';
                } else {
                    echo '<button type="button" class="bc-sr-bundle-pill' . $selected_class . '" data-value="' . esc_attr($option['optionCode']) . '"' . $image_attr . '>' . esc_html($label) . '</button>';
                }
            }
            echo '</div>';
            echo '</div>';
        }

        echo '<div class="bc-sr-bundle-availability-message"></div>';
        // Sum-of-components roll-up: Bundle Header carries no price of its
        // own in BC, each selected option's own Price is what's summed -
        // see APIBundleOptions.Page.al on the BC side.
        echo '<div class="bc-sr-bundle-price-total" style="margin:10px 0;font-weight:bold;"></div>';
        echo '</div>';

        $combination_rules = self::get_cached_bundle_combination_rules($bundle_code);
        $image_mapping_rules = self::get_cached_bundle_image_mapping_rules($bundle_code);

        // Add simple script to check availability via AJAX when dropdowns change
        ?>
        <script>
            jQuery(document).ready(function($) {
                // Each rule: {disabledComponent, disabledOption, imageUrl,
                // conditions:[{component,option},...]} - a rule "matches"
                // when every one of its conditions matches a current
                // selection. Built server-side once per page load from BC's
                // Bundle Combination Header+Line data.
                var bcSrBundleRules = <?php echo wp_json_encode($combination_rules); ?>;

                // Same {conditions:[{component,option},...]} shape as
                // bcSrBundleRules, minus disabledComponent/Option - this
                // table never blocks a pill, only supplies imageUrl. Built
                // server-side from BC's Bundle Image Mapping Header+Line
                // data, scoped to "Affects Image" groups only (see
                // evaluateImageMappingRules() below).
                var bcSrImageMappingRules = <?php echo wp_json_encode($image_mapping_rules); ?>;

                var checkAvailability = function() {
                    var bundleCode = $('.bc-sr-bundle-options').data('bundle-code');
                    var selectedOptions = [];
                    var allRequiredSelected = true;

                    // Reset styling
                    $('.bc-sr-bundle-select').css('border-color', '');
                    $('.bc-sr-bundle-pills').removeClass('bc-sr-bundle-pills--error');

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
                                                // Highlight dropdown + its pill group
                                                $('select[name="bc_bundle_components[' + comp.optionTitle + ']"]').css('border-color', 'red');
                                                $('.bc-sr-bundle-pills[data-component="' + comp.optionTitle + '"]').addClass('bc-sr-bundle-pills--error');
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

                var currencySymbol = <?php echo wp_json_encode(get_woocommerce_currency_symbol()); ?>;

                // Sum-of-components roll-up, computed client-side from the
                // data-price already rendered on each <option> - no extra
                // round-trip needed since price doesn't depend on stock.
                var updateBundlePrice = function() {
                    var total = 0;
                    $('.bc-sr-bundle-select').each(function() {
                        var selected = $(this).find('option:selected');
                        total += parseFloat(selected.data('price')) || 0;
                    });
                    $('.bc-sr-bundle-price-total').text(
                        <?php echo wp_json_encode(__('Selected configuration price: ', 'bc-stock-reservation')); ?>
                        + currencySymbol + total.toFixed(2)
                    );
                };

                // Captured once at page load, before any pill click can
                // change it - the fallback target whenever nothing else
                // (combination image, single-option image) applies, so the
                // photo reverts to the bundle's original rather than
                // staying on the last-selected option's. Targets this
                // theme's actual Flexslider gallery (#slider.flexslider
                // .slides li), not WooCommerce's default
                // .woocommerce-product-gallery__wrapper markup, which this
                // theme's single-product.php doesn't use.
                var $mainImage = $('#slider.flexslider .slides li').first().find('img');
                var originalImageSrc = $mainImage.attr('src');
                var originalImageHref = $mainImage.closest('a').attr('href');

                // The last individually-clicked option's own data-image -
                // the middle tier between a matched combination image (top
                // priority) and the original bundle image (bottom priority).
                var selectedOptionImage = '';

                // Sets the gallery image, given the already-resolved final
                // URL (or '' to mean "no override, use original"). A plain
                // src swap is enough here - #slider's slides are
                // width:100%/height:auto with no itemWidth set (only
                // #carousel's thumb nav uses one), so Flexslider isn't
                // caching fixed dimensions that would need a
                // .flexslider('resize') call after the swap.
                var applyProductImage = function(imageUrl) {
                    var targetSrc = imageUrl || originalImageSrc;
                    var targetHref = imageUrl || originalImageHref;
                    if (!$mainImage.length || !targetSrc) {
                        return;
                    }
                    $mainImage.attr('src', targetSrc).removeAttr('srcset').removeAttr('sizes');
                    $mainImage.closest('a').attr('href', targetHref);
                };

                // Falls back to the bundle's original photo if a configured
                // option/combination Image URL is genuinely broken (404,
                // expired link, non-image response) - without this, a bad
                // BC-configured URL would just show the browser's broken-
                // image icon instead of degrading to a working photo. Bound
                // once, since applyProductImage() re-triggers 'error' itself
                // on every future bad swap. Guarded against the original
                // photo itself being broken, so this can't loop.
                $mainImage.on('error', function() {
                    var $img = $(this);
                    if ($img.attr('src') === originalImageSrc) {
                        return;
                    }
                    $img.attr('src', originalImageSrc).removeAttr('srcset').removeAttr('sizes');
                    $img.closest('a').attr('href', originalImageHref);
                });

                // Evaluates every combination rule against the current
                // selections. Recomputes the full blocked set from scratch
                // on every call (rather than incrementally toggling),
                // because more than one rule can target the same option and
                // a rule that's no longer matching must not leave a stale
                // block behind. Returns the Image URL of a matching rule, if
                // any (last one wins if more than one matches and has an
                // image - matches how "last selection wins" already works
                // elsewhere in this UI).
                var evaluateCombinationRules = function() {
                    var selections = {};
                    $('.bc-sr-bundle-select').each(function() {
                        var compCode = $(this).attr('name').match(/\[(.*?)\]/)[1];
                        selections[compCode] = $(this).val();
                    });

                    $('.bc-sr-bundle-pill').removeClass('bc-sr-bundle-pill--blocked').prop('disabled', false);

                    var matchedImage = '';
                    $.each(bcSrBundleRules, function(i, rule) {
                        var allMatch = rule.conditions.length > 0;
                        $.each(rule.conditions, function(j, cond) {
                            if (selections[cond.component] !== cond.option) {
                                allMatch = false;
                                return false; // break
                            }
                        });
                        if (!allMatch) {
                            return; // continue to next rule
                        }

                        var $target = $('.bc-sr-bundle-pills[data-component="' + rule.disabledComponent + '"] .bc-sr-bundle-pill[data-value="' + rule.disabledOption + '"]');
                        $target.addClass('bc-sr-bundle-pill--blocked').prop('disabled', true);

                        // A now-blocked option that was already the active
                        // selection for its own group can't be left
                        // selected/submittable just because it was picked
                        // before this rule started matching - clear it and
                        // let checkAvailability()/updateBundlePrice() (bound
                        // to the select's change event) recompute. This can
                        // itself cause another rule to start/stop matching,
                        // which is fine: clearing only ever empties a value,
                        // never re-fills one, so this always converges.
                        // getElementById(), not $('#' + id) - component codes
                        // like " leg" (BC's actual "Option Title" for that
                        // group, with a leading space) contain characters
                        // that break a concatenated CSS ID selector: '#bc_component_' + ' leg'
                        // becomes '#bc_component_ leg', which jQuery parses as
                        // a DESCENDANT selector (elements named "leg" inside
                        // #bc_component_) rather than a single ID lookup, and
                        // silently matches zero elements. getElementById()
                        // takes a literal string, immune to this entirely.
                        var $blockedSelect = $(document.getElementById('bc_component_' + rule.disabledComponent));
                        if ($blockedSelect.val() === rule.disabledOption) {
                            $target.removeClass('bc-sr-bundle-pill--selected');
                            $blockedSelect.val('').trigger('change');
                        }

                        if (rule.imageUrl) {
                            matchedImage = rule.imageUrl;
                        }
                    });

                    return matchedImage;
                };

                // Distinct from evaluateCombinationRules(): scoped ONLY to
                // "Affects Image" groups (data-affects-image="1"), and
                // requires EVERY such group to have a selection AND a rule's
                // conditions to cover exactly that many groups - a partial
                // match never qualifies, unlike combination rules (which can
                // match on a subset of all groups). Never blocks a pill;
                // this table exists purely to pick an image.
                var evaluateImageMappingRules = function() {
                    var $affectsImageSelects = $('.bc-sr-bundle-select[data-affects-image="1"]');
                    if ($affectsImageSelects.length === 0) {
                        return '';
                    }

                    var selections = {};
                    var allSelected = true;
                    $affectsImageSelects.each(function() {
                        var compCode = $(this).attr('name').match(/\[(.*?)\]/)[1];
                        var optCode = $(this).val();
                        if (!optCode) {
                            allSelected = false;
                        }
                        selections[compCode] = optCode;
                    });

                    if (!allSelected) {
                        return '';
                    }

                    var matchedImage = '';
                    $.each(bcSrImageMappingRules, function(i, rule) {
                        if (rule.conditions.length !== Object.keys(selections).length) {
                            return true; // continue - must cover every Affects Image group, not a subset.
                        }
                        var allMatch = true;
                        $.each(rule.conditions, function(j, cond) {
                            if (selections[cond.component] !== cond.option) {
                                allMatch = false;
                                return false; // break
                            }
                        });
                        if (allMatch) {
                            matchedImage = rule.imageUrl;
                            return false; // break
                        }
                    });

                    return matchedImage;
                };

                // Priority: a matched image-mapping rule (the dedicated,
                // purpose-built mechanism) outranks a combination rule's
                // incidental image, which outranks the last individually-
                // clicked option's own image, which outranks the original
                // bundle image (applyProductImage's own fallback).
                var updateProductImage = function() {
                    var comboImage = evaluateCombinationRules();
                    var mappedImage = evaluateImageMappingRules();
                    applyProductImage(mappedImage || comboImage || selectedOptionImage);
                };

                // Pills only drive the hidden <select>'s value - triggering
                // 'change' on it is what actually feeds checkAvailability()
                // and updateBundlePrice(), so no other logic needed here.
                $('.bc-sr-bundle-pills').on('click', '.bc-sr-bundle-pill', function() {
                    var $pill = $(this);
                    if ($pill.prop('disabled')) {
                        return;
                    }
                    var $group = $pill.closest('.bc-sr-bundle-pills');
                    var compCode = $group.data('component');
                    // getElementById(), not $('#' + id) - see the identical
                    // note in evaluateCombinationRules() above. This is the
                    // exact line that silently no-opped for " leg" (leading
                    // space) once it had a real pill to click, instead of
                    // ever updating the hidden select at all.
                    var $select = $(document.getElementById('bc_component_' + compCode));

                    $group.find('.bc-sr-bundle-pill').removeClass('bc-sr-bundle-pill--selected');
                    $pill.addClass('bc-sr-bundle-pill--selected');

                    selectedOptionImage = $pill.data('image') || '';
                    $select.val($pill.data('value')).trigger('change');
                });

                $('.bc-sr-bundle-select').on('change', checkAvailability);
                $('.bc-sr-bundle-select').on('change', updateBundlePrice);
                $('.bc-sr-bundle-select').on('change', updateProductImage);
                checkAvailability(); // Initial check
                updateBundlePrice(); // Initial total
                updateProductImage(); // Initial blocking state + image
            });
        </script>
        <?php
    }

    public static function ajax_check_bundle_availability() {
        if (!BCSR_ENABLE_BUNDLES) {
            wp_send_json_error(array('message' => 'Bundle products are currently disabled.'));
        }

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
        if (!BCSR_ENABLE_BUNDLES) {
            return $passed;
        }

        $bundle_code = get_post_meta($product_id, '_bc_bundle_code', true);
        if (!empty($bundle_code)) {
            $api = new BC_SR_API_Client();
            $selected_options = array();
            if (!empty($_POST['bc_bundle_components'])) {
                foreach ($_POST['bc_bundle_components'] as $comp => $opt) {
                    if (!empty($opt)) {
                        $selected_options[] = array('optionTitle' => sanitize_text_field($comp), 'itemNo' => sanitize_text_field($opt));
                    }
                }
            }

            // The old check was empty($_POST['bc_bundle_components']), but
            // the <select>'s default "Choose an option" has value="" - the
            // browser still submits it, producing e.g. ['Color' => ''],
            // which is a non-empty array and passes empty() as false. That
            // let a fully-blank selection through to the availability call
            // below with an empty options list, which BC answers with its
            // "unconstrained" sentinel (9999999 available, success:true)
            // instead of a real per-component result - so validation always
            // passed regardless of whether anything was actually chosen.
            // The real question is whether anything survived the blank
            // filter above, not whether the raw POST array is non-empty.
            if (empty($selected_options)) {
                wc_add_notice(__('Please select bundle options.', 'bc-stock-reservation'), 'error');
                return false;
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

    /**
     * The actual BC reservation for a bundle line item - mirrors
     * BC_SR_Cart_Handler::on_add_to_cart() exactly (same hook, same
     * signature, same reserve_cart_item()/store_session_line_state()
     * calls), since that generic handler now returns immediately for any
     * product carrying _bc_bundle_code. reserve_cart_item() already branches
     * on _bc_bundle_code internally and calls reserve_bundle() with the
     * correct optionTitle/itemNo schema, so no bundle-specific payload
     * building is needed here - this only owns invoking it and handling
     * the result the same way a normal item's reservation would be.
     */
    public static function on_bundle_add_to_cart($cart_item_key, $product_id, $quantity, $variation_id, $variation, $cart_item_data) {
        if (!BCSR_ENABLE_BUNDLES) {
            return;
        }

        $bundle_code = get_post_meta($product_id, '_bc_bundle_code', true);
        if (empty($bundle_code)) {
            return;
        }

        $cart_item = WC()->cart ? WC()->cart->get_cart_item($cart_item_key) : null;
        if (!$cart_item) {
            $cart_item = array_merge($cart_item_data, array(
                'product_id' => $product_id,
                'variation_id' => $variation_id,
                'variation' => $variation,
            ));
        }

        $result = BC_SR_Reservation_Manager::reserve_cart_item($cart_item_key, $cart_item, $quantity);
        if (empty($result['success'])) {
            WC()->cart->remove_cart_item($cart_item_key);
            if (!empty($result['cap_exceeded'])) {
                BC_SR_Cart_Handler::add_backorder_cap_notice();
            } else {
                wc_add_notice($result['message'] ?? __('Unable to reserve stock.', 'bc-stock-reservation'), 'error');
            }
            return;
        }

        BC_SR_Cart_Handler::store_session_line_state($cart_item_key, $result);
    }

    public static function add_bundle_data_to_cart($cart_item_data, $product_id) {
        if (!BCSR_ENABLE_BUNDLES) {
            return $cart_item_data;
        }

        if (isset($_POST['bc_bundle_components'])) {
            $selected_components = array_map('sanitize_text_field', $_POST['bc_bundle_components']);
            $cart_item_data['bc_bundle_components'] = $selected_components;
            $cart_item_data['bc_bundle_code'] = get_post_meta($product_id, '_bc_bundle_code', true);

            // Resolve each selection's human-readable label now (same
            // lookup calculate_bundle_component_price_addon() below already
            // does for price), so cart/checkout/order display "White"
            // instead of the raw item code. Kept as its OWN key rather than
            // folded into bc_bundle_components, because that key is still
            // read as a flat componentCode => itemCode map elsewhere -
            // BC_SR_Reservation_Manager builds ReserveBundle/
            // GetBundleAvailability payloads straight from it via
            // sanitize_text_field($opt), and calculate_bundle_component_price_addon()
            // below does the same for the price roll-up. Nesting the value
            // into ['code' => ..., 'label' => ...] would silently break both.
            $bundle_options = self::get_cached_bundle_options($cart_item_data['bc_bundle_code']);
            $component_labels = array();
            foreach ($selected_components as $component_code => $option_code) {
                if (empty($option_code)) {
                    continue;
                }
                foreach ($bundle_options as $option) {
                    if (($option['componentCode'] ?? null) === $component_code && ($option['optionCode'] ?? null) === $option_code) {
                        $component_labels[$component_code] = self::resolve_option_label($option);
                        break;
                    }
                }
            }
            $cart_item_data['bc_bundle_component_labels'] = $component_labels;

            // Snapshot the bundle's own price now, before
            // adjust_bundle_cart_item_prices() ever mutates the cart item's
            // product object. woocommerce_before_calculate_totals fires
            // multiple times per request, and each pass reads this snapshot
            // rather than the (possibly already-adjusted) live product
            // price - that's what keeps the recalculation idempotent instead
            // of compounding the component add-on on every pass.
            $product = wc_get_product($product_id);
            $cart_item_data['bc_bundle_base_price'] = $product ? (float) $product->get_price() : 0.0;
        }
        return $cart_item_data;
    }

    /**
     * BC bundleOptions carries each option's price (same field the product
     * page's data-price attribute and client-side "Selected configuration
     * price" total already read) - this is the server-side source of truth
     * for that same number, fetched fresh via the API rather than trusted
     * from the client. Cached briefly because woocommerce_before_calculate_totals
     * fires repeatedly per page load (cart, checkout, AJAX cart updates) and
     * option prices don't change minute-to-minute.
     */
    private static function get_cached_bundle_options($bundle_code) {
        $cache_key = 'bc_sr_bundle_opts_' . md5($bundle_code);
        $cached = get_transient($cache_key);
        if (false !== $cached) {
            return $cached;
        }

        $api = new BC_SR_API_Client();
        $options = $api->get_bundle_options($bundle_code);
        if (!is_array($options) || (isset($options['success']) && $options['success'] === false)) {
            $options = array();
        }

        set_transient($cache_key, $options, 300);
        return $options;
    }

    /**
     * Merges Bundle Combination Header + Line rows into one rule per
     * serialNo: {disabledComponent, disabledOption, imageUrl, conditions:
     * [{component, option}, ...]}. A rule's conditions are ALL of that
     * serialNo's lines - any number of lines, any number of rules, nothing
     * hardcoded. A header with zero matching lines is dropped (a condition-
     * less rule could never meaningfully "match" a selection, so treat it
     * as incomplete data rather than something that always fires). Cached
     * the same way get_cached_bundle_options() is, and for the same
     * reason - render_bundle_options() only calls this once per page load
     * today, but this keeps it cheap if that ever changes.
     */
    private static function get_cached_bundle_combination_rules($bundle_code) {
        $cache_key = 'bc_sr_bundle_combos_' . md5($bundle_code);
        $cached = get_transient($cache_key);
        if (false !== $cached) {
            return $cached;
        }

        $api = new BC_SR_API_Client();
        $headers = $api->get_bundle_combination_headers($bundle_code);
        $lines = $api->get_bundle_combination_lines($bundle_code);
        if (!is_array($headers) || (isset($headers['success']) && $headers['success'] === false)) {
            $headers = array();
        }
        if (!is_array($lines) || (isset($lines['success']) && $lines['success'] === false)) {
            $lines = array();
        }

        $rules = array();
        foreach ($headers as $header) {
            $serial_no = $header['serialNo'] ?? null;
            if ($serial_no === null) {
                continue;
            }

            $conditions = array();
            foreach ($lines as $line) {
                if (($line['serialNo'] ?? null) == $serial_no) {
                    $conditions[] = array(
                        'component' => (string) ($line['component'] ?? ''),
                        'option' => (string) ($line['option'] ?? ''),
                    );
                }
            }
            if (empty($conditions)) {
                continue;
            }

            $rules[] = array(
                'disabledComponent' => (string) ($header['disabledComponent'] ?? ''),
                'disabledOption' => (string) ($header['disabledOption'] ?? ''),
                'imageUrl' => esc_url_raw((string) ($header['imageUrl'] ?? '')),
                'conditions' => $conditions,
            );
        }

        set_transient($cache_key, $rules, 300);
        return $rules;
    }

    /**
     * Same shape/caching pattern as get_cached_bundle_combination_rules(),
     * for the dedicated image-mapping table - no disabledComponent/Option
     * here, since this table never blocks anything, it exists purely to
     * drive the main image.
     */
    private static function get_cached_bundle_image_mapping_rules($bundle_code) {
        $cache_key = 'bc_sr_bundle_imgmap_' . md5($bundle_code);
        $cached = get_transient($cache_key);
        if (false !== $cached) {
            return $cached;
        }

        $api = new BC_SR_API_Client();
        $headers = $api->get_bundle_image_mapping_headers($bundle_code);
        $lines = $api->get_bundle_image_mapping_lines($bundle_code);
        if (!is_array($headers) || (isset($headers['success']) && $headers['success'] === false)) {
            $headers = array();
        }
        if (!is_array($lines) || (isset($lines['success']) && $lines['success'] === false)) {
            $lines = array();
        }

        $rules = array();
        foreach ($headers as $header) {
            $serial_no = $header['serialNo'] ?? null;
            $image_url = esc_url_raw((string) ($header['imageUrl'] ?? ''));
            if ($serial_no === null || $image_url === '') {
                continue; // Not filled in by the client yet - nothing to match to.
            }

            $conditions = array();
            foreach ($lines as $line) {
                if (($line['serialNo'] ?? null) == $serial_no) {
                    $conditions[] = array(
                        'component' => (string) ($line['component'] ?? ''),
                        'option' => (string) ($line['option'] ?? ''),
                    );
                }
            }
            if (empty($conditions)) {
                continue;
            }

            $rules[] = array('imageUrl' => $image_url, 'conditions' => $conditions);
        }

        set_transient($cache_key, $rules, 300);
        return $rules;
    }

    /**
     * Sums the real price of each selected component option, matching the
     * same componentCode/optionCode pairs used to render the price on each
     * <option> in render_bundle_options(). Returns 0.0 (not the base price)
     * for anything that fails to resolve, so a transient BC failure degrades
     * to "no markup" rather than blocking the cart from calculating totals
     * at all - the bundle's own base price still applies.
     */
    public static function calculate_bundle_component_price_addon($bundle_code, $selected_components) {
        if (!BCSR_ENABLE_BUNDLES || empty($bundle_code) || empty($selected_components)) {
            return 0.0;
        }

        $options = self::get_cached_bundle_options($bundle_code);
        $addon = 0.0;

        foreach ($selected_components as $component_code => $option_code) {
            if (empty($option_code)) {
                continue;
            }
            foreach ($options as $option) {
                if (($option['componentCode'] ?? null) === $component_code && ($option['optionCode'] ?? null) === $option_code) {
                    $addon += (float) ($option['price'] ?? 0);
                    break;
                }
            }
        }

        return $addon;
    }

    /**
     * Applies base_price + sum(selected component prices) to every bundle
     * cart item, recalculated from scratch on every call - never "add to
     * whatever set_price() already holds" - so repeated
     * woocommerce_before_calculate_totals firings within the same request
     * (cart page, checkout, AJAX totals refresh) can't compound the
     * component markup.
     */
    public static function adjust_bundle_cart_item_prices($cart) {
        if (!BCSR_ENABLE_BUNDLES) {
            return;
        }

        if (!is_a($cart, 'WC_Cart')) {
            return;
        }

        foreach ($cart->get_cart() as $cart_item) {
            if (empty($cart_item['bc_bundle_code']) || empty($cart_item['bc_bundle_components']) || !isset($cart_item['data'])) {
                continue;
            }

            $base_price = isset($cart_item['bc_bundle_base_price'])
                ? (float) $cart_item['bc_bundle_base_price']
                : (float) $cart_item['data']->get_price();

            $addon = self::calculate_bundle_component_price_addon($cart_item['bc_bundle_code'], $cart_item['bc_bundle_components']);

            $cart_item['data']->set_price($base_price + $addon);
        }
    }

    public static function display_bundle_data_in_cart($item_data, $cart_item) {
        if (!BCSR_ENABLE_BUNDLES) {
            return $item_data;
        }

        if (isset($cart_item['bc_bundle_components'])) {
            $labels = $cart_item['bc_bundle_component_labels'] ?? array();
            foreach ($cart_item['bc_bundle_components'] as $component => $option) {
                if (!empty($option)) {
                    // 'value' keeps the raw item code (some plugins/exports
                    // read it), but WC_Cart::get_item_data() renders 'display'
                    // when present - that's what the customer actually sees,
                    // so it gets the resolved label instead of the SKU.
                    $display = !empty($labels[$component]) ? $labels[$component] : $option;
                    $item_data[] = array(
                        'name' => sanitize_text_field($component),
                        'value' => sanitize_text_field($option),
                        'display' => sanitize_text_field($display)
                    );
                }
            }
        }
        return $item_data;
    }

    public static function add_bundle_data_to_order($item, $cart_item_key, $values, $order) {
        if (!BCSR_ENABLE_BUNDLES) {
            return;
        }

        if (isset($values['bc_bundle_components'])) {
            $labels = $values['bc_bundle_component_labels'] ?? array();
            foreach ($values['bc_bundle_components'] as $component => $option) {
                if (!empty($option)) {
                    $label = !empty($labels[$component]) ? $labels[$component] : $option;
                    // Both stored under underscore-prefixed keys - WC_Order_Item::
                    // get_all_formatted_meta_data('') (wp-admin Order screen,
                    // html-order-item-meta.php) doesn't filter by prefix, so staff
                    // still see this, but wc_display_item_meta() (customer-facing
                    // thank-you/view-order/emails) defaults to hideprefix '_' and
                    // filters both out automatically - no extra display code needed
                    // to keep this off customer-facing surfaces.
                    $item->add_meta_data('_bc_bundle_selection_' . sanitize_key($component), sanitize_text_field($label), true);
                    $item->add_meta_data('_bc_bundle_component_code_' . sanitize_key($component), sanitize_text_field($option), true);
                }
            }
        }
    }
}
