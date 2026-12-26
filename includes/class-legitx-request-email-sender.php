<?php
/**
 * Legitx request email sender foundation.
 */

if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/class-legitx-event-store.php';

require_once __DIR__ . '/class-legitx-view-input.php';
require_once __DIR__ . '/class-legitx-table-schema.php';

if (!class_exists('Legitx_Request_Email_Sender')) {
    class Legitx_Request_Email_Sender {
        const ACTION_HOOK = 'legitx_reviews_process_due_requests';
        const ACTION_GROUP = 'legitx-reviews';

        public function __construct() {
            add_action('init', [$this, 'maybe_schedule_processor']);
            add_action(self::ACTION_HOOK, [$this, 'process_due_requests']);
            add_action('rest_api_init', [$this, 'register_routes'], 20);
            add_action('admin_post_legitx_send_due_requests_now', [$this, 'handle_admin_send_due_requests']);
            // render_admin_fallback_control() is no longer hooked — the
            // bundled app's own "Request Automation Settings" panel (inside
            // #root) already has a working send-due-now control that calls
            // the same /requests/send-due REST route this file registers
            // below; this native form was a duplicate, not a fallback.
        }

        public function register_routes() {
            foreach (['legitx/v1', 'legitx/v1'] as $namespace) {
                register_rest_route($namespace, '/requests/send-due', [
                    'methods' => 'POST',
                    'callback' => [$this, 'send_due_requests_rest'],
                    'permission_callback' => [$this, 'check_permission'],
                ]);
            }
        }

        public function check_permission() {
            return current_user_can('manage_options');
        }

        public function maybe_schedule_processor() {
            if (!function_exists('as_next_scheduled_action') || !function_exists('as_schedule_recurring_action')) return;
            if (as_next_scheduled_action(self::ACTION_HOOK, [], self::ACTION_GROUP)) return;
            as_schedule_recurring_action(time() + 300, HOUR_IN_SECONDS, self::ACTION_HOOK, [], self::ACTION_GROUP);
        }

        public function render_admin_fallback_control($current_page = '') {
            if (!is_admin() || !current_user_can('manage_options')) return;
            $page = $current_page ?: (Legitx_View_Input::key('page'));
            if ($page !== 'legitx-reviews-requests') return;
            $sent = Legitx_View_Input::integer('legitx_sent', null);
            $failed = Legitx_View_Input::integer('legitx_failed', null);
            if ($sent !== null && $failed !== null) {
                echo '<div class="notice notice-success is-dismissible"><p><strong>Legitx Reviews:</strong> Due request send run complete. Sent: ' . esc_html((string) $sent) . '. Failed: ' . esc_html((string) $failed) . '.</p></div>';
            }
            echo '<div class="legitx-panel">';
            echo '<h2 style="margin:0 0 4px;font-size:15px;">Send Due Requests</h2>';
            echo '<p style="margin:0 0 16px;color:#646970;font-size:13px;line-height:1.6;">Runs hourly via Action Scheduler. Use this to process due scheduled requests immediately for testing.</p>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            wp_nonce_field('legitx_send_due_requests_now');
            echo '<input type="hidden" name="action" value="legitx_send_due_requests_now" />';
            echo '<button type="submit" class="button button-primary">Send Due Requests Now</button>';
            echo '</form></div>';
        }

        public function handle_admin_send_due_requests() {
            if (!current_user_can('manage_options')) wp_die('Insufficient permissions.');
            check_admin_referer('legitx_send_due_requests_now');
            $result = $this->process_due_requests(20);
            $args = ['page' => 'legitx-reviews-requests'];
            if (empty($result['success'])) {
                $args['legitx_processor_error'] = $result['code'] ?? 'request_processor_failed';
            } else {
                $args['legitx_sent'] = absint($result['sent'] ?? 0);
                $args['legitx_failed'] = absint($result['failed'] ?? 0);
                $args['legitx_skipped'] = absint($result['skipped'] ?? 0);
            }
            $url = add_query_arg($args, admin_url('admin.php'));
            wp_safe_redirect($url);
            exit;
        }

        public function send_due_requests_rest($request) {
            $params = is_object($request) && method_exists($request, 'get_json_params') ? $request->get_json_params() : [];
            $limit = isset($params['limit']) ? max(1, min(50, absint($params['limit']))) : 20;
            $result = $this->process_due_requests($limit);
            return new WP_REST_Response($result, 200);
        }

        public function process_due_requests($limit = 20) {
            $settings = $this->request_settings();
            if (empty($settings['enabled'])) {
                return ['success' => false, 'sent' => 0, 'failed' => 0, 'message' => 'Request automation is disabled.'];
            }

            if (class_exists('Legitx_SMTP') && !Legitx_SMTP::delivery_ready()) {
                return ['success' => false, 'sent' => 0, 'failed' => 0, 'skipped' => 0, 'code' => 'smtp_unavailable', 'message' => __('Review requests remain scheduled because SMTP credentials or host are unavailable.', 'legitx-reviews')];
            }
            global $wpdb;
            $tables = $this->table_names();
            if (!$this->table_exists($tables['requests'])) {
                return ['success' => false, 'sent' => 0, 'failed' => 0, 'message' => 'Request table is missing.'];
            }

            // scheduled_at is stored in GMT (see maybe_schedule_review_request);
            // compare against GMT "now" so this isn't off by the site's UTC offset.
            $now = current_time('mysql', true);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Due-mail worker must select current scheduled custom requests; cached rows could resend or expose erased data.
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM %i WHERE status = %s AND scheduled_at <= %s ORDER BY scheduled_at ASC LIMIT %d",
                $tables['requests'],
                'scheduled',
                $now,
                max(1, min(50, absint($limit)))
            ), ARRAY_A);
            if (!is_array($rows) || !empty($wpdb->last_error)) {
                return ['success' => false, 'sent' => 0, 'failed' => 0, 'skipped' => 0, 'message' => __('Unable to read due review requests. Please retry.', 'legitx-reviews')];
            }

            $sent = 0;
            $failed = 0;
            $skipped = 0;
            $processed = [];

            foreach ($rows as $row) {
                $result = $this->send_single_request($row);
                $processed[] = $result;
                if (!empty($result['sent'])) $sent++;
                elseif (!empty($result['skipped'])) $skipped++;
                else $failed++;
            }

            return [
                'success' => true,
                'sent' => $sent,
                'failed' => $failed,
                'skipped' => $skipped,
                'processed' => $processed,
                'message' => sprintf('Processed %d due request(s).', count($processed)),
            ];
        }

        private function send_single_request($row) {
            global $wpdb;
            $tables = $this->table_names();
            $request_id = absint($row['id'] ?? 0);
            $stored_email = (string) ($row['customer_email'] ?? '');
            $email = sanitize_email($stored_email);
            $order_id = absint($row['order_id'] ?? 0);

            if (!$request_id || !$email || !is_email($email)) {
                $this->mark_failed($request_id, $stored_email, 'invalid_recipient', 'Request is missing a valid customer email.');
                return ['requestId' => $request_id, 'sent' => false, 'error' => 'invalid_recipient'];
            }

            $order = function_exists('wc_get_order') && $order_id ? wc_get_order($order_id) : null;
            $subject = $this->email_subject($order);
            $body = $this->email_body($row);
            if ($body === '') {
                $this->mark_failed($request_id, $stored_email, 'link_generation_failed', 'A secure review request link could not be generated. No email was sent.');
                return ['requestId' => $request_id, 'sent' => false, 'error' => 'link_generation_failed'];
            }
            $headers = $this->email_headers();
            // A privacy erasure or cancellation may have occurred since the batch was selected.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Recheck current custodian email and cancellation immediately before mail delivery.
            $current = $wpdb->get_row($wpdb->prepare(
                'SELECT customer_email, status FROM %i WHERE id = %d LIMIT 1', $tables['requests'], $request_id
            ), ARRAY_A);
            if (!$current || $current['status'] !== 'scheduled' || $current['customer_email'] !== $stored_email) {
                return ['requestId' => $request_id, 'sent' => false, 'skipped' => true, 'reason' => 'request_changed'];
            }
            $sent = Legitx_SMTP::send($email, $subject, $body, $headers);

            if (!$sent) {
                $this->mark_failed($request_id, $stored_email, 'mail_failed', 'Selected mail transport returned false.');
                return ['requestId' => $request_id, 'sent' => false, 'error' => 'mail_failed'];
            }

            $now = current_time('mysql', true);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional custom request mutation records the current send transition.
            $updated = $wpdb->update(
                $tables['requests'],
                ['status' => 'sent', 'sent_at' => $now, 'failure_code' => null, 'failure_message' => null, 'updated_at' => $now],
                ['id' => $request_id, 'status' => 'scheduled', 'customer_email' => $stored_email],
                ['%s', '%s', '%s', '%s', '%s'],
                ['%d', '%s', '%s']
            );
            if ($updated !== 1) return ['requestId' => $request_id, 'sent' => true, 'reason' => 'request_changed_after_send'];
            if ($this->table_exists($tables['items'])) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional custom item update advances only pending items.
                $wpdb->update($tables['items'], ['status' => 'sent', 'updated_at' => $now], ['request_id' => $request_id, 'status' => 'pending'], ['%s', '%s'], ['%d', '%s']);
            }
            $this->log_event($request_id, 'request_sent', 'order', $order_id, []);
            return ['requestId' => $request_id, 'sent' => true];
        }

        private function mark_failed($request_id, $stored_email, $code, $message) {
            global $wpdb;
            $tables = $this->table_names();
            if (!$request_id || !$this->table_exists($tables['requests'])) return;
            $now = current_time('mysql', true);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional custom request mutation records the current failure.
            $updated = $wpdb->update(
                $tables['requests'],
                ['status' => 'failed', 'failed_at' => $now, 'failure_code' => sanitize_key($code), 'failure_message' => sanitize_text_field($message), 'updated_at' => $now],
                ['id' => absint($request_id), 'status' => 'scheduled', 'customer_email' => $stored_email],
                ['%s', '%s', '%s', '%s', '%s'],
                ['%d', '%s', '%s']
            );
            if ($updated !== 1) return;
            $this->log_event($request_id, 'request_failed', 'request', $request_id, ['code' => $code, 'message' => $message]);
        }

        private function email_subject($order) {
            $site_name = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
            $order_number = ($order && is_object($order) && method_exists($order, 'get_order_number')) ? $order->get_order_number() : '';
            if (class_exists('Legitx_Email_Templates')) {
                return Legitx_Email_Templates::render('initial_subject', ['store_name' => $site_name, 'order_number' => $order_number]);
            }
            return $order_number !== '' ? sprintf('How was your order #%s from %s?', $order_number, $site_name) : sprintf('How was your order from %s?', $site_name);
        }

        private function email_body($row) {
            $customer_name = trim((string) ($row['customer_name'] ?? ''));
            if ($customer_name === '') $customer_name = 'there';
            $site_name = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
            // Generate the public bearer link before dispatch. Native SMTP deliberately
            // bypasses wp_mail filters, so a transport hook cannot secure this message.
            $landing_url = class_exists('Legitx_Request_Token') ? Legitx_Request_Token::landing_url($row, home_url('/')) : '';
            if ($landing_url === '' || esc_url($landing_url) === '') return '';
            $product_links = $this->product_review_links(absint($row['id'] ?? 0), $landing_url);
            $manage_note = 'You received this email in connection with your order.';
            $intro = class_exists('Legitx_Email_Templates')
                ? Legitx_Email_Templates::render('initial_intro', ['customer_name' => $customer_name, 'store_name' => $site_name])
                : sprintf('Thanks for ordering from %s. We would really appreciate a quick review.', $site_name);
            $branding = class_exists('Legitx_Email_Templates') ? Legitx_Email_Templates::get_branding() : ['logo_url' => '', 'accent_color' => '#2563eb', 'subheader' => '', 'header_style' => 'solid'];

            ob_start();
            ?>
            <div style="font-family:Arial,sans-serif;line-height:1.55;color:#1f2937;max-width:620px;margin:0 auto;background:#ffffff;">
                <?php if (class_exists('Legitx_Email_Templates')) Legitx_Email_Templates::render_header($branding); ?>
                <div style="padding:24px;">
                <h2 style="margin:0 0 12px;color:#111827;">How was your order?</h2>
                <p>Hi <?php echo esc_html($customer_name); ?>,</p>
                <p><?php echo esc_html($intro); ?></p>
                <?php if (!empty($product_links)) : ?>
                    <div style="margin:20px 0;padding:16px;border:1px solid #e5e7eb;border-radius:12px;background:#f9fafb;">
                        <p style="margin:0 0 10px;font-weight:bold;">Review your item<?php echo count($product_links) === 1 ? '' : 's'; ?>:</p>
                        <ul style="margin:0;padding-left:18px;">
                            <?php foreach ($product_links as $link) : ?>
                                <li style="margin:8px 0;"><a href="<?php echo esc_url($link['url']); ?>" style="color:<?php echo esc_attr($branding['accent_color']); ?>;font-weight:bold;"><?php echo esc_html($link['name']); ?></a></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php else : ?>
                    <p><a href="<?php echo esc_url($landing_url); ?>" style="color:<?php echo esc_attr($branding['accent_color']); ?>;font-weight:bold;">Leave a verified review</a></p>
                <?php endif; ?>
                <p style="font-size:12px;color:#6b7280;margin-top:24px;"><?php echo esc_html($manage_note); ?></p>
                </div>
            </div>
            <?php
            return (string) ob_get_clean();
        }

        private function product_review_links($request_id, $landing_url) {
            global $wpdb;
            $tables = $this->table_names();
            $links = [];
            if (!$request_id || !$this->table_exists($tables['items'])) return $links;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Current custom items determine recipient-specific product links; stale data could misdirect a request.
            $items = $wpdb->get_results($wpdb->prepare("SELECT product_id FROM %i WHERE request_id = %d", $tables['items'], absint($request_id)), ARRAY_A);
            foreach ((array) $items as $item) {
                $product_id = absint($item['product_id'] ?? 0);
                if (!$product_id || !function_exists('wc_get_product')) continue;
                $product = wc_get_product($product_id);
                if (!$product) continue;
                $links[] = ['name' => $product->get_name(), 'url' => $landing_url];
            }
            return $links;
        }

        private function email_headers() {
            $settings = get_option('legitx_settings', []);
            if (!is_array($settings)) $settings = [];
            $headers = ['Content-Type: text/html; charset=UTF-8'];
            $sender_name = str_replace(['<', '>', "\r", "\n"], '', sanitize_text_field($settings['senderName'] ?? get_bloginfo('name')));
            // From must be an address on this site's own domain — using an
            // off-domain Reply-To address (a personal Gmail, etc.) here fails
            // SPF alignment and is a common reason mail lands in spam.
            $headers[] = 'From: ' . $sender_name . ' <' . $this->from_email_address() . '>';
            $reply_to = sanitize_email($settings['replyToEmail'] ?? get_option('admin_email'));
            if ($reply_to && is_email($reply_to)) {
                $headers[] = 'Reply-To: ' . $reply_to;
            }
            return $headers;
        }

        private function from_email_address() {
            $domain = (string) wp_parse_url(home_url(), PHP_URL_HOST);
            $domain = preg_replace('/^www\./', '', $domain);
            if (is_email('noreply@' . $domain)) return 'noreply@' . $domain;
            $admin_email = sanitize_email(get_option('admin_email'));
            return is_email($admin_email) ? $admin_email : 'wordpress@example.invalid';
        }

        private function request_settings() {
            $settings = get_option('legitx_settings', []);
            if (!is_array($settings)) $settings = [];
            return [
                'enabled' => !empty($settings['reviewRequestAutomationEnabled']),
                'delay_days' => max(0, absint($settings['reviewRequestDelayDays'] ?? 7)),
            ];
        }

        private function table_names() {
            global $wpdb;
            return [
                'requests' => $wpdb->prefix . 'legitx_review_requests',
                'items' => $wpdb->prefix . 'legitx_review_request_items',
                'events' => $wpdb->prefix . 'legitx_review_events',
            ];
        }

        private function table_exists($table) {
            global $wpdb;
            return Legitx_Table_Schema::exists($table);
        }

        private function log_event($request_id, $event_type, $object_type = null, $object_id = null, $metadata = []) {
            return Legitx_Event_Store::append($request_id, $event_type, $object_type, $object_id, $metadata, true);
        }
    }
}
