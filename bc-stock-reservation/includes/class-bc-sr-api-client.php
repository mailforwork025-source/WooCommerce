<?php
/**
 * Business Central OAuth/OData action API client.
 */

defined('ABSPATH') || exit;

class BC_SR_API_Client {

    private $tenant_id;
    private $client_id;
    private $environment;
    private $company_id;
    private $company_name;
    private $service_name;
    private $timeout;

    public function __construct() {
        $this->tenant_id    = trim((string) get_option('bc_sr_tenant_id', ''));
        $this->client_id    = trim((string) get_option('bc_sr_client_id', ''));
        $this->environment  = trim((string) get_option('bc_sr_environment', 'production'));
        $this->company_id   = trim((string) get_option('bc_sr_company_id', ''));
        $this->company_name = trim((string) get_option('bc_sr_company_name', ''));
        $this->service_name = trim((string) get_option('bc_sr_actions_service_name', 'BCSR_API_Actions'));
        $this->timeout      = max(5, intval(get_option('bc_sr_api_timeout', 20)));
    }

    public function is_configured() {
        return $this->tenant_id && $this->client_id && BC_SR_Secure_Settings::is_secret_configured()
            && ($this->company_name || $this->company_id);
    }

    public function reserve($payload) {
        return $this->call_action('Reserve', $payload);
    }

    public function release($payload) {
        return $this->call_action('Release', $payload);
    }

    public function release_line($payload) {
        return $this->call_action('ReleaseLine', $payload);
    }

    public function convert_to_pending_order($payload) {
        return $this->call_action('ConvertToPendingOrder', $payload);
    }

    public function confirm_sync($payload) {
        return $this->call_action('ConfirmSync', $payload);
    }

    public function mark_manual_review($payload) {
        return $this->call_action('MarkManualReview', $payload);
    }

    public function create_or_update_backorder($payload) {
        return $this->call_action('CreateOrUpdateBackorder', $payload);
    }

    public function get_availability($payload) {
        return $this->call_action('GetAvailability', $payload, 1);
    }

    public function get_bundle_availability($payload) {
        return $this->call_action('GetBundleAvailability', $payload, 1);
    }

    public function reserve_bundle($payload) {
        return $this->call_action('ReserveBundle', $payload);
    }

    public function get_delivery_timeline($payload) {
        if (!BCSR_ENABLE_VARIABLE_TIMELINE) {
            return array(
                'success' => false,
                'errorCode' => 'FEATURE_DISABLED',
                'message' => 'Variable delivery timeline is currently disabled.',
            );
        }
        return $this->call_action('CalculateDelivery', $payload, 1);
    }

    public function get_bundle($bundle_code) {
        return $this->get_api_entity("bundles('{$bundle_code}')");
    }

    /**
     * Full bundle list for the auto-sync job (BC_SR_Bundle_Sync) to match
     * against WooCommerce products by SKU - unlike get_bundle(), this is
     * unfiltered so it returns every bundle BC currently has.
     */
    public function get_bundle_list() {
        return $this->get_api_entity('bundles');
    }

    public function get_bundle_components($bundle_code) {
        return $this->get_api_entity("bundleComponents?\$filter=bundleCode eq '{$bundle_code}'");
    }

    public function get_bundle_options($bundle_code) {
        return $this->get_api_entity("bundleOptions?\$filter=bundleCode eq '{$bundle_code}'");
    }

    /**
     * One row per combination-blocking rule (the "target" side: which
     * component/option gets disabled, plus that rule's own Image URL) -
     * correlates with get_bundle_combination_lines() by serialNo.
     */
    public function get_bundle_combination_headers($bundle_code) {
        return $this->get_api_entity("bundleCombinationHeaders?\$filter=bundleCode eq '{$bundle_code}'");
    }

    /**
     * Condition lines for combination-blocking rules - a rule's serialNo can
     * have any number of lines, ALL of which must match current selections
     * for that rule's disabledOption to be blocked.
     */
    public function get_bundle_combination_lines($bundle_code) {
        return $this->get_api_entity("bundleCombinationLines?\$filter=bundleCode eq '{$bundle_code}'");
    }

    /**
     * One row per image-mapping rule (Image URL to show, keyed by serialNo) -
     * distinct from get_bundle_combination_headers(): this table never
     * blocks a component, it exists purely to drive the main product image.
     * Correlates with get_bundle_image_mapping_lines() by serialNo.
     */
    public function get_bundle_image_mapping_headers($bundle_code) {
        return $this->get_api_entity("bundleImageMappingHeaders?\$filter=bundleCode eq '{$bundle_code}'");
    }

    /**
     * Condition lines for image-mapping rules - a rule's serialNo can have
     * any number of lines, ALL of which must match current selections for
     * that rule's imageUrl to apply.
     */
    public function get_bundle_image_mapping_lines($bundle_code) {
        return $this->get_api_entity("bundleImageMappingLines?\$filter=bundleCode eq '{$bundle_code}'");
    }

    /**
     * On success, returns the raw decoded BC entity/list (never contains a
     * top-level 'success' key, so callers can rely on that to distinguish
     * failure from data - see below). On failure, returns a
     * parse_response()-style error array: {success:false, errorCode,
     * message, statusCode?, rawBody?} so callers can log the real reason
     * instead of a bare false, matching what call_action() already gives
     * for action calls.
     */
    private function get_api_entity($entity_path) {
        if (!$this->is_configured()) {
            return array(
                'success' => false,
                'errorCode' => 'CONFIGURATION_MISSING',
                'message' => __('Business Central API is not configured.', 'bc-stock-reservation'),
            );
        }

        $company_id = $this->company_id;
        $token = $this->get_access_token();
        if (!$token) {
            return array(
                'success' => false,
                'errorCode' => 'AUTH_FAILED',
                'message' => 'OAuth token request failed.',
            );
        }

        $url = sprintf(
            'https://api.businesscentral.dynamics.com/v2.0/%s/%s/api/bornov/stockReservation/v1.0/companies(%s)/%s',
            rawurlencode($this->tenant_id),
            rawurlencode($this->environment),
            rawurlencode($company_id),
            $entity_path
        );

        $response = wp_remote_get($url, array(
            'headers' => array(
                'Authorization'    => 'Bearer ' . $token,
                'Accept'           => 'application/json',
            ),
            'timeout' => $this->timeout,
        ));

        if (is_wp_error($response)) {
            $wp_error_message = $response->get_error_message();
            return array(
                'success' => false,
                'errorCode' => 'NETWORK_FAILURE',
                'message' => $wp_error_message,
                'wpErrorCode' => $response->get_error_code(),
                'isTimeout' => (stripos($wp_error_message, 'timed out') !== false || stripos($wp_error_message, 'timeout') !== false),
            );
        }

        $status = wp_remote_retrieve_response_code($response);
        $raw = wp_remote_retrieve_body($response);
        $body = json_decode($raw, true);
        $raw_excerpt = $raw !== '' ? substr($raw, 0, 500) : '(empty response body)';

        if ($status === 401 || $status === 403) {
            return array('success' => false, 'errorCode' => 'AUTH_FAILED', 'message' => 'Business Central authentication failed.', 'statusCode' => $status, 'rawBody' => $raw_excerpt);
        }

        if ($status >= 400) {
            return array(
                'success' => false,
                'errorCode' => $body['error']['code'] ?? 'BC_ERROR_' . $status,
                'message' => $body['error']['message'] ?? 'Business Central request failed.',
                'statusCode' => $status,
                'rawBody' => $raw_excerpt,
            );
        }

        return $body['value'] ?? $body;
    }

    public function get_bc_sales_order_lines($sales_order_id) {
        if (!$this->is_configured()) {
            return false;
        }

        $company_id = $this->company_id;
        $token = $this->get_access_token();
        if (!$token) {
            return false;
        }

        if (!self::is_guid($sales_order_id)) {
            $sales_order_id = $this->get_sales_order_system_id($sales_order_id);
            if (!$sales_order_id) {
                return false;
            }
        }

        $url = sprintf(
            'https://api.businesscentral.dynamics.com/v2.0/%s/%s/api/v2.0/companies(%s)/salesOrders(%s)/salesOrderLines',
            rawurlencode($this->tenant_id),
            rawurlencode($this->environment),
            rawurlencode($company_id),
            rawurlencode($sales_order_id)
        );

        $response = wp_remote_get($url, array(
            'headers' => array(
                'Authorization'    => 'Bearer ' . $token,
                'Accept'           => 'application/json',
            ),
            'timeout' => $this->timeout,
        ));

        if (is_wp_error($response)) {
            return false;
        }

        $status = wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);

        if ($status >= 400 || !isset($body['value'])) {
            return false;
        }

        return $body['value'];
    }

    /**
     * Resolves a BC Sales Order Number (e.g. "SO-MISC058") to its System ID
     * (GUID). ConfirmSync and the salesOrderLines endpoint both require the
     * System ID, not the number - integrations that only surface the order
     * number (no separate System ID field) need this to bridge the gap.
     * Returns the input unchanged if it's already a GUID; false on failure.
     */
    public function get_sales_order_system_id($sales_order_no) {
        if (self::is_guid($sales_order_no)) {
            return $sales_order_no;
        }

        $response = $this->call_action('GetSalesOrderSystemId', array(
            'bcSalesOrderNo' => $sales_order_no,
        ), 1);

        // ORDER_NOT_FOUND means BC hasn't indexed this order yet (or the
        // number is wrong) - not fatal, callers just retry on the next pass.
        if (empty($response['success']) || ($response['errorCode'] ?? '') === 'ORDER_NOT_FOUND') {
            return false;
        }

        return $response['bcSalesOrderSystemId'] ?? false;
    }

    private static function is_guid($value) {
        return (bool) preg_match('/^[a-f\d]{8}-(?:[a-f\d]{4}-){3}[a-f\d]{12}$/i', (string) $value);
    }

    public function execute_outbox_operation($operation_type, $payload) {
        switch ($operation_type) {
            case 'release':
                return $this->release($payload);
            case 'release_line':
                return $this->release_line($payload);
            case 'convert':
                return $this->convert_to_pending_order($payload);
            case 'confirm_sync':
                return $this->confirm_sync($payload);
            case 'manual_review':
                return $this->mark_manual_review($payload);
            case 'backorder':
                return $this->create_or_update_backorder($payload);
        }

        return array(
            'success' => false,
            'retryable' => false,
            'errorCode' => 'UNKNOWN_OPERATION',
            'message' => 'Unknown outbox operation type.',
        );
    }

    private function call_action($action, $payload, $max_attempts = 3) {
        if (!$this->is_configured()) {
            return array(
                'success' => false,
                'retryable' => false,
                'errorCode' => 'CONFIGURATION_MISSING',
                'message' => __('Business Central API is not configured.', 'bc-stock-reservation'),
            );
        }

        $correlation_id = $payload['CorrelationId'] ?? $payload['correlationId'] ?? wp_generate_uuid4();
        $url = $this->get_action_url($action);

        // TEMPORARY DEBUG - remove once the GetAvailability 404 is diagnosed.
        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log(sprintf('[BC_SR DEBUG] call_action(%s) URL: %s', $action, $url));
        }

        $last_error = null;

        for ($attempt = 1; $attempt <= $max_attempts; $attempt++) {
            $token = $this->get_access_token($attempt > 1);
            if (!$token) {
                $last_error = array(
                    'success' => false,
                    'retryable' => true,
                    'errorCode' => 'AUTH_FAILED',
                    'message' => 'OAuth token request failed.',
                );
                continue;
            }

            $response = wp_remote_post($url, array(
                'headers' => array(
                    'Authorization'    => 'Bearer ' . $token,
                    'Content-Type'     => 'application/json',
                    'Accept'           => 'application/json',
                    'x-correlation-id' => $correlation_id,
                ),
                'body'    => wp_json_encode($payload),
                'timeout' => $this->timeout,
            ));

            $parsed = $this->parse_response($response, $action);
            $parsed = $this->apply_bc_error_handling($parsed, $action, $payload);
            if (!empty($parsed['success'])) {
                return $parsed;
            }

            $last_error = $parsed;
            if (empty($parsed['retryable'])) {
                return $parsed;
            }

            usleep(min(250000 * $attempt, 1000000));
        }

        return $last_error ?: array(
            'success' => false,
            'retryable' => true,
            'errorCode' => 'API_FAILED',
            'message' => 'Business Central API request failed.',
        );
    }

    private function get_action_url($action) {
        $company_param = $this->company_name
            ? $this->company_name
            : $this->company_id;

        return sprintf(
            'https://api.businesscentral.dynamics.com/v2.0/%s/%s/ODataV4/%s_%s?company=%s',
            rawurlencode($this->tenant_id),
            rawurlencode($this->environment),
            rawurlencode($this->service_name),
            rawurlencode($action),
            rawurlencode($company_param)
        );
    }

    private function get_token_url() {
        return sprintf(
            'https://login.microsoftonline.com/%s/oauth2/v2.0/token',
            rawurlencode($this->tenant_id)
        );
    }

    private function get_access_token($force_refresh = false) {
        $cache_key = 'bc_sr_access_token_' . md5($this->tenant_id . '|' . $this->client_id);
        if (!$force_refresh) {
            $cached = get_transient($cache_key);
            if ($cached) {
                return $cached;
            }
        }

        $secret = BC_SR_Secure_Settings::get_client_secret();
        $response = wp_remote_post($this->get_token_url(), array(
            'body' => array(
                'grant_type'    => 'client_credentials',
                'client_id'     => $this->client_id,
                'client_secret' => $secret,
                'scope'         => 'https://api.businesscentral.dynamics.com/.default',
            ),
            'timeout' => $this->timeout,
        ));

        if (is_wp_error($response)) {
            BC_SR_Database::add_failure('oauth', 'critical', $this->client_id, 0, array(), $response->get_error_message());
            return false;
        }

        $status = wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);
        if ($status >= 400 || empty($body['access_token'])) {
            BC_SR_Database::add_failure('oauth', 'critical', $this->client_id, 0, $body ?: array(), 'OAuth token response was invalid.');
            return false;
        }

        $ttl = max(60, intval($body['expires_in'] ?? 3600) - 120);
        set_transient($cache_key, $body['access_token'], $ttl);
        return $body['access_token'];
    }

    private function parse_response($response, $action) {
        if (is_wp_error($response)) {
            $wp_error_message = $response->get_error_message();
            return array(
                'success' => false,
                'retryable' => true,
                'errorCode' => 'NETWORK_FAILURE',
                'message' => $wp_error_message,
                'wpErrorCode' => $response->get_error_code(),
                'isTimeout' => (stripos($wp_error_message, 'timed out') !== false || stripos($wp_error_message, 'timeout') !== false),
            );
        }

        $status = wp_remote_retrieve_response_code($response);
        $raw = wp_remote_retrieve_body($response);
        $data = json_decode($raw, true);
        $raw_excerpt = $raw !== '' ? substr($raw, 0, 500) : '(empty response body)';

        if ($status === 401 || $status === 403) {
            return array('success' => false, 'retryable' => true, 'errorCode' => 'AUTH_FAILED', 'message' => 'Business Central authentication failed.', 'statusCode' => $status, 'rawBody' => $raw_excerpt);
        }

        if ($status === 429 || $status >= 500) {
            return array('success' => false, 'retryable' => true, 'errorCode' => 'BC_RETRYABLE_' . $status, 'message' => 'Business Central returned a retryable error.', 'statusCode' => $status, 'rawBody' => $raw_excerpt);
        }

        if ($status >= 400) {
            return array(
                'success' => false,
                'retryable' => false,
                'errorCode' => $data['error']['code'] ?? 'BC_ERROR_' . $status,
                'message' => $data['error']['message'] ?? 'Business Central request failed.',
                'statusCode' => $status,
                'rawBody' => $raw_excerpt,
            );
        }

        $value = $data['value'] ?? $data[$action . '_Result'] ?? $data;
        if (is_string($value)) {
            // Defensive fallback for a known AL-side bug: Format(Boolean) in Business
            // Central emits unquoted "Yes"/"No" barewords instead of valid JSON true/false,
            // which breaks json_decode() and silently discards the entire response. This
            // sanitizes those known cases before decoding. The real fix belongs on the
            // BC/AL side (see GetAvailability in ReservationManagement.Codeunit.al) —
            // this is a safety net, not a long-term solution.
            $value = preg_replace('/:\s*Yes\b/', ': true', $value);
            $value = preg_replace('/:\s*No\b/', ': false', $value);
            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                return $decoded + array('retryable' => false);
            }
        }

        if (is_array($value)) {
            return $value + array('success' => true, 'retryable' => false);
        }

        return array('success' => true, 'retryable' => false, 'raw' => $raw);
    }

    /**
     * Business Central reports domain errors as HTTP 200 with a flat
     * {success:false, errorCode, message} body. Translate known codes into
     * customer-safe messages and route the rest to the admin failure log
     * instead of surfacing the raw BC message.
     */
    private function apply_bc_error_handling($parsed, $action, $payload) {
        if (!empty($parsed['success']) || empty($parsed['errorCode'])) {
            return $parsed;
        }

        $code = $parsed['errorCode'];
        $bc_message = $parsed['message'] ?? '';
        $parsed['bcRawMessage'] = $bc_message;
        $generic_message = __('We could not process your request. Our team has been notified.', 'bc-stock-reservation');

        switch ($code) {
            case 'ITEM_NOT_FOUND':
            case 'UOM_NOT_FOUND':
                $parsed['message'] = __('This item is currently unavailable', 'bc-stock-reservation');
                break;

            case 'RESERVATION_NOT_FOUND':
                BC_SR_Database::add_failure('bc_error_reservation_not_found', 'warning', $payload['reservationId'] ?? '', 0, $payload, $bc_message ?: $code);
                $parsed['message'] = $generic_message;
                break;

            case 'STATE_TRANSITION_INVALID':
                BC_SR_Database::add_failure('bc_error_state_transition', 'warning', $payload['reservationId'] ?? '', 0, $payload, $bc_message ?: $code);
                $parsed['message'] = $generic_message;
                break;

            case 'IDEMPOTENCY_CONFLICT':
                // Same idempotency key reused with a different payload - a client-side bug, not a transient failure.
                BC_SR_Database::add_failure('bc_error_idempotency_conflict', 'critical', $payload['idempotencyKey'] ?? '', 0, $payload, 'Idempotency conflict for action ' . $action . ': ' . $bc_message);
                $parsed['retryable'] = false;
                $parsed['message'] = $generic_message;
                break;

            case 'IDEMPOTENCY_KEY_REQUIRED':
                // Should never happen given current key generation - treat as a critical bug if it ever does.
                BC_SR_Database::add_failure('bc_error_idempotency_key_required', 'critical', $payload['idempotencyKey'] ?? '', 0, $payload, 'Business Central rejected action ' . $action . ' for missing idempotency key: ' . $bc_message);
                $parsed['message'] = $generic_message;
                break;

            case 'LOCATION_REQUIRED':
                // Indicates a location-mapping configuration problem, not a customer-facing stock issue.
                BC_SR_Database::add_failure('bc_error_location_required', 'critical', $payload['locationCode'] ?? '', 0, $payload, 'Business Central rejected action ' . $action . ' for missing location code: ' . $bc_message);
                $parsed['message'] = $generic_message;
                break;
        }

        return $parsed;
    }
}
