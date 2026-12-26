<?php
/**
 * Single consolidated status card for the Requests page. Previously this
 * page stacked seven separate boxes (sender diagnostics, reminder
 * diagnostics, token-link notice, module status, plus the two real action
 * panels and the purge tool) — reads as clutter, not a page. This merges
 * the three passive info panels into one; the two action panels
 * (send-now buttons) and the purge tool stay separate since they're real,
 * distinct actions, not just status to read.
 */

if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/class-legitx-view-input.php';
require_once __DIR__ . '/class-legitx-table-schema.php';
require_once __DIR__ . '/class-legitx-admin-request-stats.php';

if (!class_exists('Legitx_Requests_Status_Panel')) {
    class Legitx_Requests_Status_Panel {
        public function __construct() {
            // render() is no longer hooked — the Requests page is now a
            // full native replacement for #root (see
            // class-legitx-requests-native-page.php), which renders its own
            // "Review Status" / Status card as part of one continuous page
            // instead of a separately-hooked panel.
        }

        public function render($current_page = '') {
            if (!is_admin() || !current_user_can('manage_options')) return;
            $page = $current_page ?: (Legitx_View_Input::key('page'));
            if ($page !== 'legitx-reviews-requests') return;

            $tables = $this->table_names();
            $has_tables = $this->table_exists($tables['requests']) && $this->table_exists($tables['items']);
            global $wpdb;

            $counts = $has_tables ? Legitx_Admin_Request_Stats::read($tables['requests']) : [];
            $sent = $counts['sent'] ?? 0;
            $failed = $counts['failed'] ?? 0;
            $scheduled = $counts['scheduled'] ?? 0;
            $reminded = $counts['reminded'] ?? 0;
            $completed = $counts['completed'] ?? 0;

            $sender_hook_scheduled = $this->processor_scheduled(
                class_exists('Legitx_Request_Email_Sender') ? Legitx_Request_Email_Sender::ACTION_HOOK : 'legitx_reviews_process_due_requests',
                class_exists('Legitx_Request_Email_Sender') ? Legitx_Request_Email_Sender::ACTION_GROUP : 'legitx-reviews'
            );
            $reminder_hook_scheduled = $this->processor_scheduled(
                class_exists('Legitx_Request_Reminder_Foundation') ? Legitx_Request_Reminder_Foundation::ACTION_HOOK : 'legitx_reviews_process_due_reminders',
                'legitx-reviews'
            );

            echo '<div class="pb-6">';
            legitx_native_shell_open();
            legitx_native_section_title('Review Status');
            legitx_native_card_open('Status');
            echo '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(120px,1fr));gap:14px;margin-bottom:14px;">';
            $this->stat('Scheduled', $scheduled);
            $this->stat('Sent', $sent);
            $this->stat('Reminded', $reminded);
            $this->stat('Completed', $completed);
            $this->stat('Failed', $failed, $failed > 0 ? '#b91c1c' : null);
            echo '</div>';
            echo '<p style="margin:0;font-size:12px;color:#646970;">Initial-request processor: ' . ($sender_hook_scheduled ? '<span style="color:#15803d;">scheduled</span>' : '<span style="color:#b45309;">not yet scheduled</span>') . '. Reminder processor: ' . ($reminder_hook_scheduled ? '<span style="color:#15803d;">scheduled</span>' : '<span style="color:#b45309;">not yet scheduled</span>') . '. Both run hourly via Action Scheduler once WooCommerce has processed at least one page load after activation. Tokenized request links are active — legacy <code>legitx_request_id</code> links still work as a fallback.</p>';
            legitx_native_card_close();
            legitx_native_shell_close();
            echo '</div>';
        }

        private function stat($label, $value, $color = null) {
            $color = $color ?: '#0f172a';
            echo '<div><div style="font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:#8c8f94;">' . esc_html($label) . '</div><div style="font-size:20px;font-weight:700;color:' . esc_attr($color) . ';">' . esc_html((string) $value) . '</div></div>';
        }

        private function processor_scheduled($hook, $group) {
            if (!function_exists('as_next_scheduled_action')) return false;
            return (bool) as_next_scheduled_action($hook, [], $group);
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

new Legitx_Requests_Status_Panel();
