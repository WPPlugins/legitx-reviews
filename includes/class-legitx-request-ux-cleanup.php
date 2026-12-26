<?php
/**
 * Request email UX cleanup helpers.
 */

if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/class-legitx-view-input.php';
require_once __DIR__ . '/class-legitx-table-schema.php';

if (!class_exists('Legitx_Request_UX_Cleanup')) {
    class Legitx_Request_UX_Cleanup {
        public function __construct() {
            add_filter('script_loader_src', [$this, 'cache_bust_admin_asset'], 10, 2);
            add_filter('style_loader_src', [$this, 'cache_bust_admin_asset'], 10, 2);
            add_filter('rest_post_dispatch', [$this, 'augment_request_diagnostics'], 11, 3);
            // render_request_sender_diagnostics_notice() is no longer hooked
            // directly — its data now feeds the single consolidated status
            // panel in class-legitx-requests-status-panel.php instead of
            // rendering as its own separate box.
        }

        public function cache_bust_admin_asset($src, $handle) {
            if (!in_array($handle, ['legitx-admin-js', 'legitx-admin-css'], true)) return $src;
            $file = $handle === 'legitx-admin-js' ? 'assets-bundle/index.js' : 'assets-bundle/index.css';
            $path = dirname(__DIR__) . '/' . $file;
            if (!file_exists($path)) return $src;
            return add_query_arg('legitx_mtime', (string) filemtime($path), $src);
        }

        public function augment_request_diagnostics($response, $server, $request) {
            if (!is_object($request) || !method_exists($request, 'get_route') || !method_exists($request, 'get_method')) return $response;
            if ($request->get_method() !== 'GET') return $response;
            if (!in_array($request->get_route(), ['/legitx/v1/requests/diagnostics', '/legitx/v1/requests/diagnostics'], true)) return $response;
            if (!($response instanceof WP_REST_Response)) return $response;

            $data = $response->get_data();
            if (!is_array($data)) $data = [];
            $stats = $this->request_stats();
            $data['senderServiceLoaded'] = class_exists('Legitx_Request_Email_Sender');
            $data['processorHook'] = class_exists('Legitx_Request_Email_Sender') ? Legitx_Request_Email_Sender::ACTION_HOOK : 'legitx_reviews_process_due_requests';
            $data['processorScheduled'] = $this->processor_scheduled();
            $data['dueCount'] = $stats['due'];
            $data['sentCount'] = $stats['sent'];
            $data['failedCount'] = $stats['failed'];
            $data['scheduledCount'] = $stats['scheduled'];
            $data['adminAssetCacheBusting'] = true;
            $data['uxCleanupVersion'] = '2.9.9';
            $response->set_data($data);
            return $response;
        }

        public function render_request_sender_diagnostics_notice($current_page = '') {
            if (!is_admin() || !current_user_can('manage_options')) return;
            $page = $current_page ?: (Legitx_View_Input::key('page'));
            if ($page !== 'legitx-reviews-requests') return;

            $stats = $this->request_stats();
            $scheduled = $this->processor_scheduled();
            echo '<div class="legitx-panel">';
            echo '<p style="margin:0 0 6px;font-size:13px;"><strong>Sender diagnostics:</strong> service ' . (class_exists('Legitx_Request_Email_Sender') ? 'loaded' : 'not loaded') . '. Action Scheduler processor ' . ($scheduled ? 'scheduled' : 'not scheduled yet') . '.</p>';
            echo '<p style="margin:0;font-size:12px;color:#646970;">Due: ' . esc_html((string) $stats['due']) . ' | Scheduled: ' . esc_html((string) $stats['scheduled']) . ' | Sent: ' . esc_html((string) $stats['sent']) . ' | Failed: ' . esc_html((string) $stats['failed']) . '</p>';
            echo '</div>';
        }

        private function processor_scheduled() {
            if (!function_exists('as_next_scheduled_action')) return false;
            $hook = class_exists('Legitx_Request_Email_Sender') ? Legitx_Request_Email_Sender::ACTION_HOOK : 'legitx_reviews_process_due_requests';
            $group = class_exists('Legitx_Request_Email_Sender') ? Legitx_Request_Email_Sender::ACTION_GROUP : 'legitx-reviews';
            return (bool) as_next_scheduled_action($hook, [], $group);
        }

        private function request_stats() {
            global $wpdb;
            $table = $wpdb->prefix . 'legitx_review_requests';
            if (!Legitx_Table_Schema::exists($table)) {
                return ['due' => 0, 'scheduled' => 0, 'sent' => 0, 'failed' => 0];
            }
            $now = current_time('mysql', true);
            // A fresh diagnostic snapshot; this is never used to decide whether to send an email.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A single fresh custom request status aggregate is needed for accurate time-sensitive sender diagnostics.
            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT COUNT(CASE WHEN status = %s AND scheduled_at <= %s THEN 1 END) AS due,
                        COUNT(CASE WHEN status = %s THEN 1 END) AS scheduled,
                        COUNT(CASE WHEN status = %s THEN 1 END) AS sent,
                        COUNT(CASE WHEN status = %s THEN 1 END) AS failed FROM %i",
                'scheduled', $now, 'scheduled', 'sent', 'failed', $table
            ), ARRAY_A);
            return [
                'due' => (int) ($row['due'] ?? 0),
                'scheduled' => (int) ($row['scheduled'] ?? 0),
                'sent' => (int) ($row['sent'] ?? 0),
                'failed' => (int) ($row['failed'] ?? 0),
            ];
        }
    }
}

new Legitx_Request_UX_Cleanup();
