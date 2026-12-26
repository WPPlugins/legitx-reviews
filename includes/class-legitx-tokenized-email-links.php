<?php
/**
 * Rewrites request sender emails to use tokenized public landing links.
 */

if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/class-legitx-event-store.php';

require_once __DIR__ . '/class-legitx-table-schema.php';

if (!class_exists('Legitx_Tokenized_Email_Links')) {
    class Legitx_Tokenized_Email_Links {
        public function __construct() {
            add_filter('wp_mail', [$this, 'rewrite_request_email_links'], 20);
        }

        public function rewrite_request_email_links($args) {
            if (empty($args['message']) || !is_string($args['message'])) return $args;
            if (strpos($args['message'], 'legitx_request_id=') === false) return $args;
            if (!class_exists('Legitx_Request_Token')) return $args;

            if (!preg_match('/legitx_request_id=([0-9]+)/', $args['message'], $matches)) return $args;
            $request_id = absint($matches[1]);
            $request = $this->get_request_row($request_id);
            if (!$request) return $args;
            // The wp_mail filter is global; only rewrite mail addressed to this request's customer.
            $recipient = $args['to'] ?? '';
            if (is_array($recipient) && count($recipient) === 1) $recipient = reset($recipient);
            $expected = strtolower(sanitize_email($request['customer_email'] ?? ''));
            if (!is_string($recipient) || !$expected || strtolower(trim($recipient)) !== $expected) return $args;

            $landing_url = Legitx_Request_Token::landing_url($request, home_url('/'));
            if (!$landing_url) return $args;

            $message = $args['message'];
            $message = preg_replace('/href="[^"]*legitx_request_id=' . preg_quote((string) $request_id, '/') . '[^"]*"/', 'href="' . esc_url($landing_url) . '"', $message);
            $message = str_replace('?legitx_request_id=' . $request_id . '#reviews', '?legitx_request_token=' . rawurlencode($this->token_for_request($request)), $message);

            $button = '<p style="margin:22px 0;"><a href="' . esc_url($landing_url) . '" style="display:inline-block;background:#2563eb;color:#ffffff;text-decoration:none;font-weight:bold;border-radius:999px;padding:12px 18px;">Leave a verified review</a></p>';
            if (strpos($message, 'Leave a verified review') === false) {
                $message = str_replace('We would really appreciate a quick review.</p>', 'We would really appreciate a quick review.</p>' . $button, $message);
            }

            $message = str_replace('The full token landing page comes in a later slice.', 'This secure link opens your verified review page.', $message);
            $args['message'] = $message;
            $this->log_event($request_id, 'request_tokenized_email_link_generated', 'request', $request_id, []);
            return $args;
        }

        private function token_for_request($request) {
            return class_exists('Legitx_Request_Token') ? Legitx_Request_Token::create($request) : '';
        }

        private function get_request_row($request_id) {
            global $wpdb;
            $table = $wpdb->prefix . 'legitx_review_requests';
            if (!Legitx_Table_Schema::exists($table)) return null;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Recipient matching is an authorization check against current custom request identity.
            $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id = %d LIMIT 1", $table, absint($request_id)), ARRAY_A);
            return is_array($row) ? $row : null;
        }

        private function log_event($request_id, $event_type, $object_type = null, $object_id = null, $metadata = []) {
            return Legitx_Event_Store::append($request_id, $event_type, $object_type, $object_id, $metadata);
        }
    }
}

new Legitx_Tokenized_Email_Links();
