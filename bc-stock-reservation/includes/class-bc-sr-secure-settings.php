<?php
/**
 * Secure settings helpers.
 */

defined('ABSPATH') || exit;

class BC_SR_Secure_Settings {

    public static function get_client_secret() {
        if (defined('BC_SR_CLIENT_SECRET') && BC_SR_CLIENT_SECRET) {
            return BC_SR_CLIENT_SECRET;
        }

        $env_secret = getenv('BC_SR_CLIENT_SECRET');
        if ($env_secret) {
            return $env_secret;
        }

        $encrypted = get_option('bc_sr_client_secret_encrypted', '');
        if ($encrypted) {
            $secret = self::decrypt($encrypted);
            if ($secret) {
                return $secret;
            }
        }

        return '';
    }

    public static function save_client_secret($secret) {
        $secret = trim((string) $secret);
        if ($secret === '') {
            return;
        }
        update_option('bc_sr_client_secret_encrypted', self::encrypt($secret), false);
    }

    public static function is_secret_configured() {
        return self::get_client_secret() !== '';
    }

    private static function encrypt($plain) {
        if (!function_exists('openssl_encrypt')) {
            return base64_encode($plain);
        }
        $key = hash('sha256', wp_salt('auth'), true);
        $iv = random_bytes(16);
        $cipher = openssl_encrypt($plain, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
        return base64_encode($iv . $cipher);
    }

    private static function decrypt($encoded) {
        $raw = base64_decode($encoded, true);
        if ($raw === false) {
            return '';
        }
        if (!function_exists('openssl_decrypt') || strlen($raw) <= 16) {
            return $raw;
        }
        $key = hash('sha256', wp_salt('auth'), true);
        $iv = substr($raw, 0, 16);
        $cipher = substr($raw, 16);
        $plain = openssl_decrypt($cipher, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
        return is_string($plain) ? $plain : '';
    }
}
