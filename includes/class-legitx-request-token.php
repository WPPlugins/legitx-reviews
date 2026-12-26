<?php
/** Stateless token helper for public review request links. */
if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/class-legitx-table-schema.php';

if (!class_exists('Legitx_Request_Token')) {
    class Legitx_Request_Token {
        const VERSION = 'v2';

        public static function create($request_row) {
            $request_id = absint($request_row['id'] ?? 0);
            $order_id = absint($request_row['order_id'] ?? 0);
            $email = strtolower(sanitize_email($request_row['customer_email'] ?? ''));
            if (!$request_id || !$order_id || !$email) return '';

            // The customer email and order ID are authenticated but not carried in the URL.
            $signature = self::signature(self::VERSION, $request_id, $order_id, $email);
            return self::base64url_encode(self::VERSION . '|' . $request_id . '|' . $signature);
        }

        public static function resolve($token) {
            if (!is_string($token) || strlen($token) > 1024 || !preg_match('/^[A-Za-z0-9_-]+$/D', $token)) return null;
            $decoded = self::base64url_decode($token);
            if (!$decoded) return null;
            $parts = explode('|', $decoded);
            if (count($parts) === 3 && $parts[0] === self::VERSION) {
                [, $raw_id, $signature] = $parts;
                if (!preg_match('/^[1-9][0-9]*$/D', $raw_id) || !preg_match('/^[a-f0-9]{64}$/D', $signature)) return null;
                $request_id = (int) $raw_id;
                $row = self::get_request($request_id);
                if (!$row) return null;
                $order_id = absint($row['order_id'] ?? 0);
                $email = strtolower(sanitize_email($row['customer_email'] ?? ''));
                if (!$order_id || !$email) return null;
                return hash_equals(self::signature(self::VERSION, $request_id, $order_id, $email), $signature) ? $row : null;
            }

            // Existing emailed v1 links remain valid during upgrades.
            if (count($parts) !== 5 || $parts[0] !== 'v1') return null;
            [, $raw_id, $raw_order, $email, $signature] = $parts;
            if (!preg_match('/^[1-9][0-9]*$/D', $raw_id) || !preg_match('/^[1-9][0-9]*$/D', $raw_order) || !preg_match('/^[a-f0-9]{64}$/D', $signature)) return null;
            $request_id = (int) $raw_id;
            $order_id = (int) $raw_order;
            $email = strtolower(sanitize_email($email));
            if (!$request_id || !$order_id || !$email || !hash_equals(self::signature('v1', $request_id, $order_id, $email), $signature)) return null;
            $row = self::get_request($request_id);
            return $row && absint($row['order_id'] ?? 0) === $order_id && strtolower(sanitize_email($row['customer_email'] ?? '')) === $email ? $row : null;
        }

        private static function signature($version, $request_id, $order_id, $email) {
            return hash_hmac('sha256', $version . '|' . $request_id . '|' . $order_id . '|' . $email, wp_salt('auth'));
        }

        private static function get_request($request_id) {
            global $wpdb;
            $table = $wpdb->prefix . 'legitx_review_requests';
            if (!Legitx_Table_Schema::exists($table)) return null;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Signed recipient authorization requires the current custom request row, including cancellation and erasure.
            $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id = %d LIMIT 1', $table, $request_id), ARRAY_A);
            return is_array($row) && ($row['status'] ?? '') !== 'cancelled' ? $row : null;
        }

        public static function landing_url($request_row, $base_url = '') {
            $token = self::create($request_row);
            if (!$token) return '';
            $url = $base_url ? $base_url : home_url('/');
            return add_query_arg('legitx_request_token', rawurlencode($token), $url);
        }

        /** Fields for the already authorized admin queue, from its fresh row. */
        public static function admin_link_fields($request_row) {
            $base_url = home_url('/');
            return [
                'landingUrl' => self::landing_url($request_row, $base_url),
                'legacyLandingUrl' => add_query_arg('legitx_request_id', absint($request_row['id'] ?? 0), $base_url),
                'tokenizedLinkEnabled' => true,
            ];
        }

        private static function base64url_encode($value) {
            return rtrim(strtr(base64_encode((string) $value), '+/', '-_'), '=');
        }

        private static function base64url_decode($value) {
            $value = strtr((string) $value, '-_', '+/');
            $pad = strlen($value) % 4;
            if ($pad) $value .= str_repeat('=', 4 - $pad);
            $decoded = base64_decode($value, true);
            return $decoded === false ? '' : $decoded;
        }
    }
}
