<?php
/**
 * Sends review request reminders for remaining unreviewed items.
 */

if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/class-legitx-event-store.php';

require_once __DIR__ . '/class-legitx-view-input.php';
require_once __DIR__ . '/class-legitx-table-schema.php';

if (!class_exists('Legitx_Request_Reminder_Foundation')) {
    class Legitx_Request_Reminder_Foundation {
        const ACTION_HOOK = 'legitx_reviews_process_due_reminders';
        const ACTION_GROUP = 'legitx-reviews';
        const REMINDER_DELAY_DAYS_DEFAULT = 3;

        // Public/static — read from legitx_settings directly, no
        // instance state involved, so other native pages (see
        // class-legitx-requests-native-page.php) can read the same real
        // value without instantiating a second copy of this class.
        public static function reminder_delay_days() {
            $settings = get_option('legitx_settings', []);
            if (!is_array($settings)) $settings = [];
            return isset($settings['reviewReminderDelayDays']) ? max(0, absint($settings['reviewReminderDelayDays'])) : self::REMINDER_DELAY_DAYS_DEFAULT;
        }

        public function __construct() {
            add_action('init', [$this, 'maybe_schedule_processor']);
            add_action(self::ACTION_HOOK, [$this, 'process_due_reminders']);
            add_action('rest_api_init', [$this, 'register_routes'], 25);
            add_action('admin_post_legitx_send_due_reminders_now', [$this, 'handle_admin_send_due_reminders']);
            add_action('admin_post_legitx_save_reminder_delay', [$this, 'handle_save_reminder_delay']);
            // render_admin_reminder_control() is no longer hooked — the
            // Requests page is now a full native replacement for #root (see
            // class-legitx-requests-native-page.php), which renders the
            // reminder-delay form itself, merged into the same card as
            // Request Automation Settings. This class still owns all the
            // real logic (delay lookup, save handler, send-due processor).
        }

        public function handle_save_reminder_delay() {
            if (!current_user_can('manage_options')) wp_die('Insufficient permissions.');
            check_admin_referer('legitx_save_reminder_delay');
            $settings = get_option('legitx_settings', []);
            if (!is_array($settings)) $settings = [];
            $settings['reviewReminderDelayDays'] = isset($_POST['reminder_delay_days']) ? max(0, absint($_POST['reminder_delay_days'])) : self::REMINDER_DELAY_DAYS_DEFAULT;
            update_option('legitx_settings', $settings, false);
            wp_safe_redirect(add_query_arg(['page' => 'legitx-reviews-requests', 'legitx_reminder_delay_saved' => '1'], admin_url('admin.php')));
            exit;
        }

        public function register_routes() {
            foreach (['legitx/v1', 'legitx/v1'] as $namespace) {
                register_rest_route($namespace, '/requests/send-due-reminders', [
                    'methods' => 'POST',
                    'callback' => [$this, 'send_due_reminders_rest'],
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
            as_schedule_recurring_action(time() + 600, HOUR_IN_SECONDS, self::ACTION_HOOK, [], self::ACTION_GROUP);
        }

        public function render_admin_reminder_control($current_page = '') {
            if (!is_admin() || !current_user_can('manage_options')) return;
            $page = $current_page ?: (Legitx_View_Input::key('page'));
            if ($page !== 'legitx-reviews-requests') return;

            $sent = Legitx_View_Input::integer('legitx_reminders_sent', null);
            $failed = Legitx_View_Input::integer('legitx_reminders_failed', null);
            $skipped = Legitx_View_Input::integer('legitx_reminders_skipped', null);
            if ($sent !== null && $failed !== null && $skipped !== null) {
                echo '<div class="notice notice-success is-dismissible"><p><strong>Legitx Reviews:</strong> Due reminder run complete. Sent: ' . esc_html((string) $sent) . '. Failed: ' . esc_html((string) $failed) . '. Skipped: ' . esc_html((string) $skipped) . '.</p></div>';
            }

            $delay_days = self::reminder_delay_days();
            if (Legitx_View_Input::has('legitx_reminder_delay_saved')) {
                echo '<div class="notice notice-success is-dismissible"><p><strong>LegitX Reviews:</strong> Reminder delay saved.</p></div>';
            }
            echo '<div class="pb-6">';
            legitx_native_shell_open();
            legitx_native_card_open('First Reminder');
            echo '<p style="margin:0 0 16px;color:#646970;font-size:13px;line-height:1.6;">Reminders are eligible ' . esc_html((string) $delay_days) . ' day' . ($delay_days === 1 ? '' : 's') . ' after the first review request email is sent and include only unreviewed products.</p>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:flex;align-items:center;gap:8px;margin-bottom:10px;">';
            wp_nonce_field('legitx_save_reminder_delay');
            echo '<input type="hidden" name="action" value="legitx_save_reminder_delay" />';
            echo '<label for="legitx_reminder_delay_days">Reminder delay (days):</label>';
            echo '<input type="number" min="0" step="1" id="legitx_reminder_delay_days" name="reminder_delay_days" value="' . esc_attr($delay_days) . '" class="small-text" />';
            echo '<button type="submit" class="button">Save Delay</button>';
            echo '</form>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            wp_nonce_field('legitx_send_due_reminders_now');
            echo '<input type="hidden" name="action" value="legitx_send_due_reminders_now" />';
            echo '<button type="submit" class="button button-secondary">Send Due Reminders Now</button>';
            echo '</form>';
            legitx_native_card_close();
            legitx_native_shell_close();
            echo '</div>';
        }

        public function handle_admin_send_due_reminders() {
            if (!current_user_can('manage_options')) wp_die('Insufficient permissions.');
            check_admin_referer('legitx_send_due_reminders_now');
            $result = $this->process_due_reminders(20);
            $args = ['page' => 'legitx-reviews-requests'];
            if (empty($result['success'])) {
                $args['legitx_processor_error'] = $result['code'] ?? 'reminder_processor_failed';
            } else {
                $args['legitx_reminders_sent'] = absint($result['sent'] ?? 0);
                $args['legitx_reminders_failed'] = absint($result['failed'] ?? 0);
                $args['legitx_reminders_skipped'] = absint($result['skipped'] ?? 0);
            }
            $url = add_query_arg($args, admin_url('admin.php'));
            wp_safe_redirect($url);
            exit;
        }

        public function send_due_reminders_rest($request) {
            $params = is_object($request) && method_exists($request, 'get_json_params') ? $request->get_json_params() : [];
            $limit = isset($params['limit']) ? max(1, min(50, absint($params['limit']))) : 20;
            return new WP_REST_Response($this->process_due_reminders($limit), 200);
        }

        public function process_due_reminders($limit = 20) {
            $settings = get_option('legitx_settings', []);
            if (!is_array($settings)) $settings = [];
            if (empty($settings['reviewRequestAutomationEnabled'])) {
                return ['success' => false, 'sent' => 0, 'failed' => 0, 'skipped' => 0, 'message' => 'Request automation is disabled.'];
            }

            if (empty($settings['reviewRequestReminderEnabled'])) {
                return ['success' => false, 'sent' => 0, 'failed' => 0, 'skipped' => 0, 'message' => 'Request reminders are disabled.'];
            }

            if (class_exists('Legitx_SMTP') && !Legitx_SMTP::delivery_ready()) {
                return ['success' => false, 'sent' => 0, 'failed' => 0, 'skipped' => 0, 'code' => 'smtp_unavailable', 'message' => __('Reminders remain eligible because SMTP credentials or host are unavailable.', 'legitx-reviews')];
            }
            global $wpdb;
            $tables = $this->table_names();
            if (!$this->table_exists($tables['requests']) || !$this->table_exists($tables['items'])) {
                return ['success' => false, 'sent' => 0, 'failed' => 0, 'skipped' => 0, 'message' => 'Request tables are missing.'];
            }

            $threshold = gmdate('Y-m-d H:i:s', current_time('timestamp', true) - (self::reminder_delay_days() * DAY_IN_SECONDS));
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Due-reminder worker must select current eligible custom requests, not cached recipients.
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM %i WHERE status = %s AND sent_at IS NOT NULL AND sent_at <= %s AND reminder_number = %d ORDER BY sent_at ASC LIMIT %d", $tables['requests'],
                'sent',
                $threshold,
                0,
                max(1, min(50, absint($limit)))
            ), ARRAY_A);
            if (!is_array($rows) || !empty($wpdb->last_error)) {
                return ['success' => false, 'sent' => 0, 'failed' => 0, 'skipped' => 0, 'message' => __('Unable to read due reminders. Please retry.', 'legitx-reviews')];
            }

            $sent = 0;
            $failed = 0;
            $skipped = 0;
            $processed = [];

            foreach ($rows as $row) {
                $result = $this->send_single_reminder($row);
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
                'message' => sprintf('Processed %d due reminder request(s).', count($processed)),
            ];
        }

        private function send_single_reminder($request_row) {
            global $wpdb;
            $tables = $this->table_names();
            $request_id = absint($request_row['id'] ?? 0);
            $order_id = absint($request_row['order_id'] ?? 0);
            $stored_email = (string) ($request_row['customer_email'] ?? '');
            $email = sanitize_email($stored_email);
            $expected = ['id' => $request_id, 'status' => 'sent', 'customer_email' => $stored_email, 'reminder_number' => 0];
            if (!$request_id || !$email || !is_email($email)) {
                $this->log_event($request_id, 'request_reminder_failed', 'request', $request_id, ['reason' => 'invalid_recipient']);
                return ['requestId' => $request_id, 'sent' => false, 'error' => 'invalid_recipient'];
            }

            $pending_items = $this->pending_items($request_id);
            if ($pending_items === null) {
                $this->log_event($request_id, 'request_reminder_failed', 'request', $request_id, ['reason' => 'item_read_failed']);
                return ['requestId' => $request_id, 'sent' => false, 'error' => 'item_read_failed'];
            }
            if (empty($pending_items)) {
                $now = current_time('mysql', true);
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic custom completion transition requires current request and all item state.
                $updated = $wpdb->query($wpdb->prepare(
                    "UPDATE %i SET status = %s, completed_at = %s, updated_at = %s
                     WHERE id = %d AND status = %s AND customer_email = %s AND reminder_number = %d
                     AND EXISTS (SELECT 1 FROM %i WHERE request_id = %d)
                     AND NOT EXISTS (SELECT 1 FROM %i WHERE request_id = %d AND status <> %s)",
                    $tables['requests'], 'completed', $now, $now, $request_id, 'sent', $stored_email, 0,
                    $tables['items'], $request_id, $tables['items'], $request_id, 'completed'
                ));
                if ($updated === false) return ['requestId' => $request_id, 'sent' => false, 'error' => 'completion_update_failed'];
                if ($updated !== 1) return ['requestId' => $request_id, 'sent' => false, 'skipped' => true, 'reason' => 'request_changed_or_empty'];
                $this->log_event($request_id, 'request_reminder_skipped', 'request', $request_id, ['reason' => 'no_pending_items']);
                return ['requestId' => $request_id, 'sent' => false, 'skipped' => true, 'reason' => 'no_pending_items'];
            }

            $subject = $this->email_subject($request_row, count($pending_items));
            $body = $this->email_body($request_row, $pending_items);
            if ($body === '') {
                $this->log_event($request_id, 'request_reminder_failed', 'request', $request_id, ['reason' => 'link_generation_failed']);
                return ['requestId' => $request_id, 'sent' => false, 'error' => 'link_generation_failed'];
            }
            $headers = $this->email_headers();
            // Do not dispatch stale entries after cancellation, erasure or another reminder.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Recheck current custom request recipient and reminder state before sending.
            $current = $wpdb->get_row($wpdb->prepare(
                'SELECT customer_email, status, reminder_number FROM %i WHERE id = %d LIMIT 1', $tables['requests'], $request_id
            ), ARRAY_A);
            if (!$current || $current['status'] !== 'sent' || $current['customer_email'] !== $stored_email || (int) $current['reminder_number'] !== 0) {
                return ['requestId' => $request_id, 'sent' => false, 'skipped' => true, 'reason' => 'request_changed'];
            }
            $sent = Legitx_SMTP::send($email, $subject, $body, $headers);

            if (!$sent) {
                $this->log_event($request_id, 'request_reminder_failed', 'request', $request_id, ['reason' => 'mail_failed', 'pending_item_count' => count($pending_items)]);
                return ['requestId' => $request_id, 'sent' => false, 'error' => 'mail_failed'];
            }

            $now = current_time('mysql', true);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional custom request mutation records reminder transition.
            $updated = $wpdb->update($tables['requests'], ['reminder_number' => 1, 'updated_at' => $now], $expected, ['%d', '%s'], ['%d', '%s', '%s', '%d']);
            if ($updated !== 1) return ['requestId' => $request_id, 'sent' => true, 'reason' => 'request_changed_after_send'];
            $this->log_event($request_id, 'request_reminder_sent', 'order', $order_id, [
                'pending_item_count' => count($pending_items),
                'delay_days' => self::reminder_delay_days(),
            ]);
            return ['requestId' => $request_id, 'sent' => true, 'pendingItems' => count($pending_items)];
        }

        private function pending_items($request_id) {
            global $wpdb;
            $tables = $this->table_names();
            if (!$request_id || !$this->table_exists($tables['items'])) return null;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Current pending custom items decide whether a reminder may be sent.
            $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE request_id = %d AND status != %s ORDER BY id ASC", $tables['items'], absint($request_id), 'completed'), ARRAY_A);
            return is_array($rows) && empty($wpdb->last_error) ? $rows : null;
        }

        private function email_subject($request_row, $pending_count) {
            $site_name = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
            if (class_exists('Legitx_Email_Templates')) {
                return Legitx_Email_Templates::render('reminder_subject', ['store_name' => $site_name]);
            }
            if ($pending_count === 1) return sprintf('Reminder: please review your remaining item from %s', $site_name);
            return sprintf('Reminder: please review your remaining items from %s', $site_name);
        }

        private function email_body($request_row, $pending_items) {
            $customer_name = trim((string) ($request_row['customer_name'] ?? ''));
            if ($customer_name === '') $customer_name = 'there';
            $site_name = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
            $landing_url = class_exists('Legitx_Request_Token') ? Legitx_Request_Token::landing_url($request_row, home_url('/')) : '';
            if ($landing_url === '' || esc_url($landing_url) === '') return '';
            $intro = class_exists('Legitx_Email_Templates')
                ? Legitx_Email_Templates::render('reminder_intro', ['customer_name' => $customer_name, 'store_name' => $site_name])
                : sprintf('Thanks again for ordering from %s. A few items from your order are still waiting for a review.', $site_name);
            $branding = class_exists('Legitx_Email_Templates') ? Legitx_Email_Templates::get_branding() : ['logo_url' => '', 'accent_color' => '#2563eb', 'subheader' => '', 'header_style' => 'solid'];

            $body = '<div style="font-family:Arial,sans-serif;line-height:1.55;color:#1f2937;max-width:620px;margin:0 auto;background:#ffffff;">';
            $body .= class_exists('Legitx_Email_Templates') ? Legitx_Email_Templates::render_header_html($branding) : '';
            $body .= '<div style="padding:24px;">';
            $body .= '<h2 style="margin:0 0 12px;color:#111827;">Still have a moment to review?</h2>';
            $body .= '<p>Hi ' . esc_html($customer_name) . ',</p>';
            $body .= '<p>' . esc_html($intro) . '</p>';
            $body .= '<p><a href="' . esc_url($landing_url) . '" style="display:inline-block;background:' . esc_attr($branding['accent_color']) . ';color:#ffffff;text-decoration:none;font-weight:bold;border-radius:999px;padding:12px 18px;">Review remaining item' . (count($pending_items) === 1 ? '' : 's') . '</a></p>';
            $body .= '<div style="margin:20px 0;padding:16px;border:1px solid #e5e7eb;border-radius:12px;background:#f9fafb;">';
            $body .= '<p style="margin:0 0 10px;font-weight:bold;">Remaining item' . (count($pending_items) === 1 ? '' : 's') . ':</p><ul style="margin:0;padding-left:18px;">';
            foreach ($pending_items as $item) {
                $product_name = $this->product_name(absint($item['product_id'] ?? 0));
                $body .= '<li style="margin:8px 0;">' . esc_html($product_name) . '</li>';
            }
            $body .= '</ul></div>';
            $body .= '<p style="font-size:12px;color:#64748b;margin-top:22px;">This reminder only includes products that have not been reviewed yet.</p>';
            $body .= '</div></div>';
            return $body;
        }

        private function product_name($product_id) {
            if (function_exists('wc_get_product') && $product_id) {
                $product = wc_get_product($product_id);
                if ($product) return $product->get_name();
            }
            return 'Product #' . absint($product_id);
        }

        private function email_headers() {
            $settings = get_option('legitx_settings', []);
            if (!is_array($settings)) $settings = [];
            $headers = ['Content-Type: text/html; charset=UTF-8'];
            $sender_name = sanitize_text_field($settings['senderName'] ?? get_bloginfo('name'));
            // From must be an address on this site's own domain — see the
            // matching note in class-legitx-request-email-sender.php.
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
            if ($domain) return 'noreply@' . $domain;
            $admin_email = sanitize_email(get_option('admin_email'));
            return $admin_email ?: 'wordpress@localhost';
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

new Legitx_Request_Reminder_Foundation();
