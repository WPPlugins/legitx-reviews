<?php
/**
 * Improves request completion UX and sends admin notifications for request review submissions.
 */

if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/class-legitx-event-store.php';

require_once __DIR__ . '/class-legitx-view-input.php';
require_once __DIR__ . '/class-legitx-table-schema.php';

if (!class_exists('Legitx_Request_Completion_UX_Admin_Email')) {
    class Legitx_Request_Completion_UX_Admin_Email {
        public function __construct() {
            add_action('wp_enqueue_scripts', [$this, 'enqueue_summary'], 1006);
            add_filter('pre_update_option_legitx_legacy_reviews', [$this, 'notify_admin_for_new_request_review'], 20, 3);
        }

        private function is_request_landing_page() {
            return Legitx_View_Input::is_review_link();
        }

        public function notify_admin_for_new_request_review($value, $old_value, $option) {
            if (!class_exists('Legitx_Request_Landing') || !is_array($value) || !Legitx_Request_Landing::is_active_review($value[0] ?? null)) return $value;

            $review = $value[0];
            if (($review['source'] ?? '') !== 'request_landing') return $value;
            $review_id = sanitize_text_field($review['id'] ?? '');
            if ($review_id === '') return $value;

            $already_sent_key = '_legitx_review_admin_notice_sent_' . md5($review_id);
            if (get_transient($already_sent_key)) return $value;
            set_transient($already_sent_key, '1', DAY_IN_SECONDS);

            $request_id = absint($review['requestId']);
            $product_id = absint($review['productId'] ?? $review['product_id'] ?? 0);
            $admin_email = sanitize_email(get_option('admin_email'));
            if (!$admin_email || !is_email($admin_email)) return $value;

            $site_name = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
            $subject = sprintf('[%s] New verified review submitted', $site_name);
            $reviews_url = admin_url('admin.php?page=legitx-reviews-reviews');
            $requests_url = admin_url('admin.php?page=legitx-reviews-requests');
            $rating = absint($review['rating'] ?? 0);
            $photo_count = !empty($review['photoUrls']) && is_array($review['photoUrls']) ? count($review['photoUrls']) : absint($review['photoCount'] ?? 0);

            $body = '<div style="font-family:Arial,sans-serif;line-height:1.55;color:#1f2937;max-width:680px;">';
            $body .= '<h2 style="margin:0 0 12px;color:#111827;">New verified review submitted</h2>';
            $body .= '<p>A customer submitted a review from a Legitx review request landing page.</p>';
            $body .= '<table cellpadding="8" cellspacing="0" style="border-collapse:collapse;width:100%;border:1px solid #e5e7eb;">';
            $body .= $this->email_row('Customer', sanitize_text_field($review['customerName'] ?? 'Customer'));
            $body .= $this->email_row('Email', sanitize_email($review['customerEmail'] ?? ''));
            $body .= $this->email_row('Order', sanitize_text_field($review['orderNumber'] ?? ''));
            $body .= $this->email_row('Product', sanitize_text_field($review['productName'] ?? ('Product #' . $product_id)));
            $body .= $this->email_row('Rating', $rating ? str_repeat('★', min(5, $rating)) . ' (' . $rating . '/5)' : 'Not provided');
            $body .= $this->email_row('Title', sanitize_text_field($review['title'] ?? ''));
            $body .= $this->email_row('Photos', (string) $photo_count);
            $body .= $this->email_row('Request ID', $request_id ? '#' . $request_id : '');
            $body .= '</table>';
            $body .= '<p><strong>Review text:</strong></p>';
            $body .= '<div style="padding:12px 14px;background:#f9fafb;border:1px solid #e5e7eb;border-radius:10px;">' . nl2br(esc_html((string) ($review['content'] ?? ''))) . '</div>';
            $body .= '<p style="margin-top:18px;"><a href="' . esc_url($reviews_url) . '" style="display:inline-block;background:#2563eb;color:#fff;text-decoration:none;font-weight:bold;border-radius:999px;padding:10px 15px;">Review in admin</a> <a href="' . esc_url($requests_url) . '" style="display:inline-block;background:#f1f5f9;color:#0f172a;text-decoration:none;font-weight:bold;border-radius:999px;padding:10px 15px;margin-left:8px;">View request queue</a></p>';
            $body .= '<p style="font-size:12px;color:#64748b;margin-top:20px;">This review is pending approval unless your review moderation settings say otherwise.</p>';
            $body .= '</div>';

            $headers = ['Content-Type: text/html; charset=UTF-8'];
            $sent = Legitx_SMTP::send($admin_email, $subject, $body, $headers);
            $this->log_event($request_id, $sent ? 'admin_review_notification_sent' : 'admin_review_notification_failed', 'product', $product_id, [
                'review_id' => $review_id,
                'rating' => $rating,
                'photo_count' => $photo_count,
            ]);

            return $value;
        }

        private function email_row($label, $value) {
            return '<tr><td style="width:150px;border:1px solid #e5e7eb;background:#f9fafb;font-weight:bold;">' . esc_html($label) . '</td><td style="border:1px solid #e5e7eb;">' . esc_html((string) $value) . '</td></tr>';
        }



        public function enqueue_summary() {
            $request_id = class_exists('Legitx_Request_Landing') ? Legitx_Request_Landing::authorized_request_id() : 0;
            if (!$request_id) return;
            $summary = $this->completion_summary($request_id);
            wp_add_inline_script('legitx-request-landing', 'window.LegitxRequestSummary = ' . wp_json_encode($summary, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';', 'before');
        }

        private function completion_summary($request_id) {
            global $wpdb;
            $table = $wpdb->prefix . 'legitx_review_request_items';
            if (!$this->table_exists($table)) return null;
            // Count both values from the same fresh snapshot rather than two independent reads.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fresh per-request item progress after submission; no core API for the custom table, and stale data would misreport completion.
            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT COUNT(*) AS total, COUNT(CASE WHEN status = %s THEN 1 END) AS completed FROM %i WHERE request_id = %d",
                'completed', $table, absint($request_id)
            ), ARRAY_A);
            $total = (int) ($row['total'] ?? 0);
            $completed = (int) ($row['completed'] ?? 0);
            $pending = max(0, $total - $completed);
            return ['total' => $total, 'completed' => $completed, 'pending' => $pending];
        }

        private function log_event($request_id, $event_type, $object_type = null, $object_id = null, $metadata = []) {
            if (!$request_id) return false;
            return Legitx_Event_Store::append($request_id, $event_type, $object_type, $object_id, $metadata);
        }

        private function table_exists($table) {
            global $wpdb;
            return Legitx_Table_Schema::exists($table);
        }
    }
}

new Legitx_Request_Completion_UX_Admin_Email();
