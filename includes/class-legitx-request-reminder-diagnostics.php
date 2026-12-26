<?php
/**
 * Adds reminder diagnostics and admin visibility for review requests.
 */

if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/class-legitx-view-input.php';
require_once __DIR__ . '/class-legitx-table-schema.php';
require_once __DIR__ . '/class-legitx-admin-request-stats.php';

if (!class_exists('Legitx_Request_Reminder_Diagnostics')) {
    class Legitx_Request_Reminder_Diagnostics {
        const REMINDER_DELAY_DAYS = 3;
        const ACTION_HOOK = 'legitx_reviews_process_due_reminders';
        const ACTION_GROUP = 'legitx-reviews';

        public function __construct() {
            add_filter('rest_post_dispatch', [$this, 'augment_request_diagnostics'], 14, 3);
            add_filter('rest_post_dispatch', [$this, 'augment_request_rows'], 14, 3);
            // render_admin_notice() is no longer hooked directly — folded
            // into the consolidated status panel, see
            // class-legitx-requests-status-panel.php.
        }

        public function render_admin_notice($current_page = '') {
            if (!is_admin() || !current_user_can('manage_options')) return;
            $page = $current_page ?: (Legitx_View_Input::key('page'));
            if ($page !== 'legitx-reviews-requests') return;

            $stats = $this->reminder_stats();
            echo '<div class="legitx-panel">';
            echo '<p style="margin:0 0 6px;font-size:13px;"><strong>Reminder diagnostics:</strong> delay fixed at ' . esc_html((string) self::REMINDER_DELAY_DAYS) . ' days after the first request email. Processor ' . ($this->processor_scheduled() ? 'scheduled' : 'not scheduled yet') . '.</p>';
            echo '<p style="margin:0;font-size:12px;color:#646970;">Due reminders: ' . esc_html((string) $stats['due']) . ' | Sent, not completed: ' . esc_html((string) $stats['sent_not_completed']) . ' | Reminder already sent: ' . esc_html((string) $stats['reminded']) . ' | Completed: ' . esc_html((string) $stats['completed']) . '</p>';
            echo '</div>';
        }

        public function augment_request_diagnostics($response, $server, $request) {
            if (!is_object($request) || !method_exists($request, 'get_route') || !method_exists($request, 'get_method')) return $response;
            if ($request->get_method() !== 'GET') return $response;
            if (!in_array($request->get_route(), ['/legitx/v1/requests/diagnostics', '/legitx/v1/requests/diagnostics'], true)) return $response;
            if (!($response instanceof WP_REST_Response)) return $response;

            $data = $response->get_data();
            if (!is_array($data)) $data = [];
            $data['reminderDelayDays'] = self::REMINDER_DELAY_DAYS;
            $data['reminderProcessorHook'] = self::ACTION_HOOK;
            $data['reminderProcessorScheduled'] = $this->processor_scheduled();
            $data['reminderStats'] = $this->reminder_stats();
            $data['reminderDiagnosticsVersion'] = '3.0.9';
            $response->set_data($data);
            return $response;
        }

        public function augment_request_rows($response, $server, $request) {
            if (!is_object($request) || !method_exists($request, 'get_route') || !method_exists($request, 'get_method')) return $response;
            if ($request->get_method() !== 'GET') return $response;
            if (!in_array($request->get_route(), ['/legitx/v1/requests', '/legitx/v1/requests'], true)) return $response;
            if (!($response instanceof WP_REST_Response)) return $response;

            $data = $response->get_data();
            if (!is_array($data)) return $response;
            $ids = [];
            foreach ($data as $row) {
                if (is_array($row) && !empty($row['id'])) $ids[] = absint($row['id']);
            }
            $summaries = $this->request_reminder_summaries($ids);
            foreach ($data as &$row) {
                if (!is_array($row) || empty($row['id'])) continue;
                $row['reminderSummary'] = $summaries[absint($row['id'])] ?? null;
            }
            unset($row);
            $response->set_data($data);
            return $response;
        }

        /** Read-only diagnostics. Never cache delivery or eligibility state. */
        private function request_reminder_summaries($ids) {
            global $wpdb;
            $tables = $this->table_names();
            if (!$this->table_exists($tables['requests']) || !$this->table_exists($tables['items'])) return [];
            $summaries = [];
            foreach (array_chunk(array_values(array_unique(array_filter(array_map('absint', $ids)))), 200) as $chunk) {
                $placeholders = implode(', ', array_fill(0, count($chunk), '%d'));
                $args = array_merge([$tables['items'], 'completed', $tables['requests']], $chunk);
                // The only interpolated SQL is a generated list of integer placeholders.
                // All values including table identifiers are supplied through prepare().
                // Three fixed arguments plus one prepared ID per generated %d; the static sniff cannot infer the array's runtime arity.
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepare all generated ID placeholders; fresh bounded custom reminder diagnostics must not cache per-request delivery state.
                $rows = $wpdb->get_results($wpdb->prepare("SELECT r.id, r.status, r.sent_at, r.reminder_number, (SELECT COUNT(*) FROM %i i WHERE i.request_id = r.id AND i.status != %s) AS pending FROM %i r WHERE r.id IN ($placeholders)", $args), ARRAY_A);
                foreach ((array) $rows as $request) {
                    $summaries[absint($request['id'])] = $this->format_reminder_summary($request);
                }
            }
            return $summaries;
        }

        private function format_reminder_summary($request) {
            $pending = (int) $request['pending'];
            $sent_at = $request['sent_at'] ?? '';
            $eligible_at = $sent_at ? gmdate('Y-m-d H:i:s', strtotime($sent_at . ' UTC') + (self::REMINDER_DELAY_DAYS * DAY_IN_SECONDS)) : '';
            $is_due = false;
            if (($request['status'] ?? '') === 'sent' && $sent_at && absint($request['reminder_number'] ?? 0) === 0 && $pending > 0) {
                $is_due = strtotime($eligible_at . ' UTC') <= current_time('timestamp', true);
            }

            return [
                'pendingItems' => $pending,
                'reminderNumber' => absint($request['reminder_number'] ?? 0),
                'sentAt' => $sent_at,
                'eligibleAt' => $eligible_at,
                'isDue' => $is_due,
            ];
        }

        private function reminder_stats() {
            global $wpdb;
            $tables = $this->table_names();
            if (!$this->table_exists($tables['requests']) || !$this->table_exists($tables['items'])) {
                return ['due' => 0, 'sent_not_completed' => 0, 'reminded' => 0, 'completed' => 0];
            }

            $threshold = gmdate('Y-m-d H:i:s', current_time('timestamp', true) - (self::REMINDER_DELAY_DAYS * DAY_IN_SECONDS));
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Current due reminder count joins plugin-owned request/item state and depends on the changing UTC cutoff.
            $due = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(DISTINCT r.id) FROM %i r INNER JOIN %i i ON i.request_id = r.id WHERE r.status = %s AND r.sent_at IS NOT NULL AND r.sent_at <= %s AND r.reminder_number = %d AND i.status != %s", $tables['requests'], $tables['items'],
                'sent',
                $threshold,
                0,
                'completed'
            ));
            $counts = Legitx_Admin_Request_Stats::read($tables['requests']);
            return [
                'due' => $due,
                'sent_not_completed' => $counts['sent'],
                'reminded' => $counts['reminded'],
                'completed' => $counts['completed'],
            ];
        }

        private function processor_scheduled() {
            if (!function_exists('as_next_scheduled_action')) return false;
            return (bool) as_next_scheduled_action(self::ACTION_HOOK, [], self::ACTION_GROUP);
        }

        private function table_names() {
            global $wpdb;
            return [
                'requests' => $wpdb->prefix . 'legitx_review_requests',
                'items' => $wpdb->prefix . 'legitx_review_request_items',
            ];
        }

        private function table_exists($table) {
            global $wpdb;
            return Legitx_Table_Schema::exists($table);
        }
    }
}

new Legitx_Request_Reminder_Diagnostics();
