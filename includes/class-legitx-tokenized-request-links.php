<?php
/**
 * Tokenized request link integration.
 */

if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/class-legitx-event-store.php';

require_once __DIR__ . '/class-legitx-view-input.php';
require_once __DIR__ . '/class-legitx-table-schema.php';

if (!class_exists('Legitx_Tokenized_Request_Links')) {
    class Legitx_Tokenized_Request_Links {
        public function __construct() {
            add_action('template_redirect', [$this, 'resolve_token_to_request_id'], 0);
            // render_token_status_notice() is no longer hooked directly —
            // folded into the consolidated status panel, see
            // class-legitx-requests-status-panel.php.
        }

        public function resolve_token_to_request_id() {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public signed link routing; no writes before token verification.
            if (!empty($_REQUEST['legitx_request_id']) || empty($_REQUEST['legitx_request_token'])) return;
            if (!class_exists('Legitx_Request_Token')) return;
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- HMAC-validated recipient link, not an authenticated WordPress form.
            $token = is_string($_REQUEST['legitx_request_token']) ? sanitize_text_field(wp_unslash($_REQUEST['legitx_request_token'])) : '';
            $request = Legitx_Request_Token::resolve($token);
            if (!$request) {
                status_header(403);
                nocache_headers();
                header('Referrer-Policy: no-referrer');
                echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Invalid review request</title>';
                wp_enqueue_style('legitx-request-invalid', plugin_dir_url(__DIR__) . 'assets/request-invalid.css', [], '3.6.24');
                wp_print_styles('legitx-request-invalid');
                echo '</head><body><main class="box"><h1>Review request unavailable</h1><p>This review request link is invalid or no longer available.</p></main></body></html>';
                exit;
            }
            $_REQUEST['legitx_request_id'] = absint($request['id']);
            $_GET['legitx_request_id'] = absint($request['id']);
            $this->log_event(absint($request['id']), 'request_landing_viewed', 'request', absint($request['id']), ['via' => 'token']);
        }

        public function render_token_status_notice($current_page = '') {
            if (!is_admin() || !current_user_can('manage_options')) return;
            $page = $current_page ?: (Legitx_View_Input::key('page'));
            if ($page !== 'legitx-reviews-requests') return;
            echo '<div class="legitx-panel">';
            echo '<p style="margin:0;font-size:13px;"><strong>Token links:</strong> tokenized request links are enabled. Legacy <code>legitx_request_id</code> links remain available temporarily for admin/testing fallback.</p>';
            echo '</div>';
        }

        private function log_event($request_id, $event_type, $object_type = null, $object_id = null, $metadata = []) {
            return Legitx_Event_Store::append($request_id, $event_type, $object_type, $object_id, $metadata);
        }
    }
}

new Legitx_Tokenized_Request_Links();
