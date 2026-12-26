<?php
/**
 * Sends a customer thank you email after a review request submission.
 */

if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/class-legitx-event-store.php';

require_once __DIR__ . '/class-legitx-table-schema.php';

if (!class_exists('Legitx_Request_Customer_Thank_You_Email')) {
    class Legitx_Request_Customer_Thank_You_Email {
        public function __construct() {
            add_filter('pre_update_option_legitx_legacy_reviews', [$this, 'send_customer_thank_you_email'], 30, 3);
        }

        public function send_customer_thank_you_email($value, $old_value, $option) {
            if (!class_exists('Legitx_Request_Landing') || !is_array($value) || !Legitx_Request_Landing::is_active_review($value[0] ?? null)) return $value;

            $review = $value[0];
            if (($review['source'] ?? '') !== 'request_landing') return $value;

            $review_id = sanitize_text_field($review['id'] ?? '');
            $customer_email = sanitize_email($review['customerEmail'] ?? $review['customer_email'] ?? '');
            if ($review_id === '' || !$customer_email || !is_email($customer_email)) return $value;

            $already_sent_key = '_legitx_review_customer_thank_you_sent_' . md5($review_id);
            if (get_transient($already_sent_key)) return $value;
            set_transient($already_sent_key, '1', DAY_IN_SECONDS);

            $request_id = absint($review['requestId']);
            $product_id = absint($review['productId'] ?? $review['product_id'] ?? 0);
            $site_name = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
            $customer_name = trim(sanitize_text_field($review['customerName'] ?? ''));
            if ($customer_name === '') $customer_name = 'there';

            $subject = sprintf('Thanks for your review of %s', sanitize_text_field($review['productName'] ?? $site_name));
            $body = $this->email_body($review, $customer_name, $site_name);
            $headers = $this->email_headers();

            $sent = Legitx_SMTP::send($customer_email, $subject, $body, $headers);
            $this->log_event($request_id, $sent ? 'customer_thank_you_email_sent' : 'customer_thank_you_email_failed', 'product', $product_id, [
                'review_id' => $review_id,
                'product_name' => sanitize_text_field($review['productName'] ?? ''),
            ]);

            return $value;
        }

        private function email_body($review, $customer_name, $site_name) {
            $product_name = sanitize_text_field($review['productName'] ?? 'your product');
            $rating = absint($review['rating'] ?? 0);
            $photo_count = !empty($review['photoUrls']) && is_array($review['photoUrls']) ? count($review['photoUrls']) : absint($review['photoCount'] ?? 0);

            $body = '<div style="font-family:Arial,sans-serif;line-height:1.55;color:#1f2937;max-width:620px;margin:0 auto;padding:24px;">';
            $body .= '<h2 style="margin:0 0 12px;color:#111827;">Thanks for your review</h2>';
            $body .= '<p>Hi ' . esc_html($customer_name) . ',</p>';
            $body .= '<p>Thank you for taking the time to review <strong>' . esc_html($product_name) . '</strong>.</p>';
            $body .= '<div style="margin:18px 0;padding:14px 16px;border:1px solid #e5e7eb;border-radius:12px;background:#f9fafb;">';
            if ($rating) {
                $body .= '<p style="margin:0 0 8px;"><strong>Your rating:</strong> ' . esc_html(str_repeat('★', min(5, $rating))) . ' (' . esc_html((string) $rating) . '/5)</p>';
            }
            $body .= '<p style="margin:0 0 8px;"><strong>Status:</strong> Received and pending review.</p>';
            if ($photo_count > 0) {
                $body .= '<p style="margin:0;"><strong>Photos attached:</strong> ' . esc_html((string) $photo_count) . '</p>';
            }
            $body .= '</div>';
            $body .= '<p>Your feedback helps other customers make better decisions and helps ' . esc_html($site_name) . ' improve the shopping experience.</p>';
            $body .= '<p style="font-size:12px;color:#64748b;margin-top:22px;">This is an automatic confirmation that your review was received.</p>';
            $body .= '</div>';
            return $body;
        }

        private function email_headers() {
            $settings = get_option('legitx_settings', []);
            if (!is_array($settings)) $settings = [];
            $headers = ['Content-Type: text/html; charset=UTF-8'];
            $sender_name = sanitize_text_field($settings['senderName'] ?? get_bloginfo('name'));
            $reply_to = sanitize_email($settings['replyToEmail'] ?? get_option('admin_email'));
            if ($reply_to && is_email($reply_to)) {
                $headers[] = 'From: ' . $sender_name . ' <' . $reply_to . '>';
                $headers[] = 'Reply-To: ' . $reply_to;
            }
            return $headers;
        }

        private function log_event($request_id, $event_type, $object_type = null, $object_id = null, $metadata = []) {
            if (!$request_id) return false;
            return Legitx_Event_Store::append($request_id, $event_type, $object_type, $object_id, $metadata);
        }
    }
}

new Legitx_Request_Customer_Thank_You_Email();
