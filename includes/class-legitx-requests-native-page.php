<?php
/**
 * Native LegitX Requests administration page.
 *
 * Manages review request automation settings, request history,
 * request items and associated events.
 *
 * Uses canonical LegitX options and database tables.
 */

if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/class-legitx-view-input.php';
require_once __DIR__ . '/class-legitx-table-schema.php';
require_once __DIR__ . '/class-legitx-admin-request-stats.php';
require_once __DIR__ . '/class-legitx-request-queue.php';

if (!class_exists('Legitx_Requests_Native_Page')) {
    class Legitx_Requests_Native_Page {
        const PAGE_SLUG = 'legitx-reviews-requests';

        public function __construct() {
            add_filter('legitx_native_page_replaces_root', [$this, 'replace_root'], 10, 2);
            add_action('legitx_admin_tab_content', [$this, 'render'], 10);
            add_action('admin_post_legitx_save_request_automation_settings', [$this, 'handle_save_automation_settings']);
            add_action('admin_post_legitx_make_request_due', [$this, 'handle_make_request_due']);
        }

        public function replace_root($replaces, $current_page) {
            return $current_page === self::PAGE_SLUG ? true : $replaces;
        }

        private function is_this_page($current_page) {
            $page = $current_page ?: (Legitx_View_Input::key('page'));
            return $page === self::PAGE_SLUG;
        }

        // ---- settings -------------------------------------------------

        private function automation_settings() {
            $settings = get_option('legitx_settings', []);
            if (!is_array($settings)) $settings = [];
            return [
                'enabled' => !empty($settings['reviewRequestAutomationEnabled']),
                'reminder_enabled' => !empty($settings['reviewRequestReminderEnabled']),
                'trigger_status' => sanitize_key($settings['reviewRequestTriggerStatus'] ?? 'completed'),
                'delay_days' => max(0, absint($settings['reviewRequestDelayDays'] ?? 7)),
                'excluded_product_ids' => (string) ($settings['excludedProductIds'] ?? ''),
            ];
        }

        public function handle_save_automation_settings() {
            if (!current_user_can('manage_options')) wp_die('Insufficient permissions.');
            check_admin_referer('legitx_save_request_automation_settings');

            $settings = get_option('legitx_settings', []);
            if (!is_array($settings)) $settings = [];
            if ((isset($_POST['enabled']) && !is_string($_POST['enabled'])) || (isset($_POST['reminder_enabled']) && !is_string($_POST['reminder_enabled'])) || (isset($_POST['excluded_product_ids']) && !is_string($_POST['excluded_product_ids']))) {
                wp_die(esc_html__('Invalid review automation settings.', 'legitx-reviews'));
            }
            $enabled = isset($_POST['enabled']) ? sanitize_text_field(wp_unslash($_POST['enabled'])) : '';
            $reminder_enabled = isset($_POST['reminder_enabled']) ? sanitize_text_field(wp_unslash($_POST['reminder_enabled'])) : '';
            if (!in_array($enabled, ['', '0', '1'], true) || !in_array($reminder_enabled, ['', '0', '1'], true)) wp_die(esc_html__('Invalid review automation settings.', 'legitx-reviews'));
            $settings['reviewRequestAutomationEnabled'] = $enabled === '1';
            // The current engine supports completed orders only. Repair a stale legacy trigger on explicit save.
            $settings['reviewRequestTriggerStatus'] = 'completed';
            $settings['reviewRequestReminderEnabled'] = $reminder_enabled === '1';
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Strict numeric format and bounded range below; do not turn malformed text into a number.
            $delay = isset($_POST['delay_days']) && is_string($_POST['delay_days']) ? wp_unslash($_POST['delay_days']) : (isset($_POST['delay_days']) ? '' : '7');
            if (!is_string($delay) || !preg_match('/^[0-9]+$/D', $delay) || strlen($delay) > 10 || (float) $delay > 365) wp_die(esc_html__('Enter a delay between 0 and 365 days.', 'legitx-reviews'));
            $settings['reviewRequestDelayDays'] = (int) $delay;
            $settings['excludedProductIds'] = isset($_POST['excluded_product_ids']) ? sanitize_text_field(wp_unslash($_POST['excluded_product_ids'])) : '';
            update_option('legitx_settings', $settings, false);

            wp_safe_redirect(add_query_arg(['page' => self::PAGE_SLUG, 'legitx_automation_saved' => '1'], admin_url('admin.php')));
            exit;
        }

        public function handle_make_request_due() {
            if (!current_user_can('manage_options')) wp_die(esc_html__('Insufficient permissions.', 'legitx-reviews'));
            check_admin_referer('legitx_make_request_due');
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Require an exact positive integer ID rather than coercing malformed input.
            $id = isset($_POST['request_id']) && is_string($_POST['request_id']) ? wp_unslash($_POST['request_id']) : '';
            if (!preg_match('/^[1-9][0-9]{0,17}$/D', $id) || (string) absint($id) !== $id) wp_die(esc_html__('Invalid review request ID.', 'legitx-reviews'));
            $request_id = absint($id);
            $result = Legitx_Request_Queue::make_due_now($request_id);
            wp_safe_redirect(add_query_arg(['page' => self::PAGE_SLUG, 'legitx_due_result' => $result, 'legitx_due_request' => $request_id], admin_url('admin.php')));
            exit;
        }

        // ---- data -------------------------------------------------------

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

        private function stats() {
            global $wpdb;
            $tables = $this->table_names();
            $has_tables = $this->table_exists($tables['requests']) && $this->table_exists($tables['items']);
            $counts = $has_tables ? Legitx_Admin_Request_Stats::read($tables['requests']) : [];
            return ['has_tables' => $has_tables] + $counts + ['scheduled' => 0, 'due_now' => 0, 'sent' => 0, 'reminded' => 0, 'completed' => 0, 'failed' => 0];
        }

        private function processor_scheduled($hook, $group) {
            if (!function_exists('as_next_scheduled_action')) return false;
            return (bool) as_next_scheduled_action($hook, [], $group);
        }

        private function requests_rows() {
            return Legitx_Admin_Request_Stats::queue_rows();
        }

        private function request_events($request_id) {
            global $wpdb;
            $tables = $this->table_names();
            if (!$this->table_exists($tables['events'])) return [];
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Authorized bounded current custom request history may contain private diagnostics.
            return (array) $wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE request_id = %d ORDER BY id DESC LIMIT 50", $tables['events'], absint($request_id)), ARRAY_A);
        }

        // Older modules stored request events in the site timezone while the
        // sender and scheduler stored UTC. Keep the original data intact and
        // convert the event types known to originate from the UTC writers.
        public static function format_event_timestamp($event) {
            $utc_types = ['request_scheduled', 'request_made_due', 'request_sent', 'request_failed', 'request_cancelled', 'request_suppressed', 'request_reminder_sent', 'request_reminder_failed', 'request_reminder_skipped'];
            $value = $event['created_at'] ?? '';
            if (!$value) return '—';
            if (in_array($event['event_type'] ?? '', $utc_types, true)) {
                return get_date_from_gmt($value, 'M j, Y g:ia');
            }
            return mysql2date('M j, Y g:ia', $value);
        }

        private function status_badge($status) {
            $map = [
                'sent' => ['#4f46e5', 'Sent'],
                'completed' => ['#15803d', 'Completed'],
                'scheduled' => ['#64748b', 'Scheduled'],
                'due_now' => ['#15803d', 'Due Now'],
                'failed' => ['#b91c1c', 'Failed'],
                'cancelled' => ['#b91c1c', 'Cancelled'],
                'building' => ['#b45309', 'Incomplete setup'],
            ];
            $entry = $map[$status] ?? ['#64748b', ucfirst($status)];
            echo '<span style="display:inline-flex;align-items:center;gap:6px;font-size:12px;font-weight:600;color:' . esc_attr($entry[0]) . ';"><span style="width:6px;height:6px;border-radius:999px;background:' . esc_attr($entry[0]) . ';display:inline-block;"></span>' . esc_html($entry[1]) . '</span>';
        }

        // ---- render -------------------------------------------------------

        public function render($current_page = '') {
            if (!is_admin() || !current_user_can('manage_options')) return;
            if (!$this->is_this_page($current_page)) return;

            legitx_native_header('Requests', 'Monitor scheduled messages, failures, and customer activity');

            if (Legitx_View_Input::has('legitx_automation_saved')) {
                echo '<div class="notice notice-success is-dismissible"><p><strong>LegitX Reviews:</strong> Automation settings saved.</p></div>';
            }
            if (Legitx_View_Input::has('legitx_sent')) {
                $sent = Legitx_View_Input::integer('legitx_sent');
                $failed = Legitx_View_Input::integer('legitx_failed');
                $skipped = Legitx_View_Input::integer('legitx_skipped');
                if (!$sent && !$failed && !$skipped) {
                    echo '<div class="notice notice-info is-dismissible"><p>' . esc_html__('No due requests found. If requests are scheduled for the future, they will stay queued until their scheduled time. Use Make Due Now on a scheduled request to advance it.', 'legitx-reviews') . '</p></div>';
                } else {
                    echo '<div class="notice ' . ($failed ? 'notice-warning' : 'notice-success') . ' is-dismissible"><p><strong>LegitX Reviews:</strong> ' . esc_html(sprintf(
                        /* translators: %1$d: sent requests, %2$d: failed requests, %3$d: skipped requests. */
                        __('Due request run complete. Sent: %1$d. Failed: %2$d. Skipped: %3$d.', 'legitx-reviews'), $sent, $failed, $skipped
                    )) . '</p></div>';
                }
            }
            $due_result = Legitx_View_Input::key('legitx_due_result');
            $due_messages = [
                'made_due' => __('The request is due now. It can be processed automatically or with Send Due Requests Now.', 'legitx-reviews'),
                'not_future_or_changed' => __('The request is already due or is no longer scheduled. No change was made.', 'legitx-reviews'),
                'schema_unavailable' => __('The request table is unavailable. No change was made.', 'legitx-reviews'),
                'update_failed' => __('The scheduled time could not be updated. Please retry.', 'legitx-reviews'),
                'invalid_request' => __('Invalid review request ID.', 'legitx-reviews'),
            ];
            if (isset($due_messages[$due_result])) {
                echo '<div class="notice ' . ($due_result === 'made_due' ? 'notice-success' : 'notice-warning') . ' is-dismissible"><p><strong>' . esc_html__('Request', 'legitx-reviews') . ' #' . esc_html((string) Legitx_View_Input::integer('legitx_due_request')) . ':</strong> ' . esc_html($due_messages[$due_result]) . '</p></div>';
            }
            if (Legitx_View_Input::has('legitx_reminders_sent')) {
                echo '<div class="notice notice-success is-dismissible"><p><strong>LegitX Reviews:</strong> Due reminder run complete. Sent: ' . esc_html((string) Legitx_View_Input::integer('legitx_reminders_sent')) . '. Failed: ' . esc_html((string) Legitx_View_Input::integer('legitx_reminders_failed', 0)) . '. Skipped: ' . esc_html((string) Legitx_View_Input::integer('legitx_reminders_skipped', 0)) . '.</p></div>';
            }
            if (Legitx_View_Input::has('legitx_reminder_delay_saved')) {
                echo '<div class="notice notice-success is-dismissible"><p><strong>LegitX Reviews:</strong> Reminder delay saved.</p></div>';
            }

            $queue_result = Legitx_View_Input::key('legitx_queue_result');
            $queue_messages = [
                'queued' => __('Eligible products were queued. The saved delay still applies; no email was sent by this action.', 'legitx-reviews'),
                'woocommerce_unavailable' => __('WooCommerce is unavailable.', 'legitx-reviews'),
                'automation_disabled' => __('Request automation is disabled. Enable it and save settings first.', 'legitx-reviews'),
                'unsupported_trigger' => __('The saved trigger is unsupported. Save Request Settings to restore the Completed trigger.', 'legitx-reviews'),
                'order_not_found' => __('No WooCommerce order was found for this ID.', 'legitx-reviews'),
                'order_not_completed' => __('The order is not Completed. No request was created.', 'legitx-reviews'),
                'invalid_recipient' => __('The order has no valid billing email address.', 'legitx-reviews'),
                'already_queued' => __('The eligible order products already have request items. Check the queue or existing request events; no duplicate was created.', 'legitx-reviews'),
                'already_reviewed' => __('No new eligible products: the customer has already reviewed one or more products.', 'legitx-reviews'),
                'excluded_products' => __('No new eligible products: one or more products are excluded by your settings.', 'legitx-reviews'),
                'no_eligible_products' => __('No eligible review products were found.', 'legitx-reviews'),
                'schema_unavailable' => __('The request database tables are unavailable. Check plugin activation and database permissions.', 'legitx-reviews'),
                'queue_read_failed' => __('The request database could not be read. No new request was created.', 'legitx-reviews'),
                'request_insert_failed' => __('The request could not be saved. Check the database and debug log.', 'legitx-reviews'),
                'request_item_insert_failed' => __('Some request items could not be saved. The incomplete request is not eligible to send.', 'legitx-reviews'),
                'request_finalize_failed' => __('The request could not be finalized. It is not eligible to send.', 'legitx-reviews'),
            ];
            if (isset($queue_messages[$queue_result])) {
                echo '<div class="notice ' . ($queue_result === 'queued' ? 'notice-success' : 'notice-warning') . ' is-dismissible"><p><strong>' . esc_html__('Order', 'legitx-reviews') . ' #' . esc_html((string) Legitx_View_Input::integer('legitx_queue_order')) . ':</strong> ' . esc_html($queue_messages[$queue_result]) . '</p></div>';
            }
            $processor_error = Legitx_View_Input::key('legitx_processor_error');
            $processor_messages = [
                'smtp_unavailable' => __('Mail processor paused: the enabled LegitX SMTP configuration is unavailable. Scheduled requests and reminders have not been consumed. Configure Email Delivery or disable LegitX SMTP and test the normal WordPress mail transport.', 'legitx-reviews'),
                'request_processor_failed' => __('Initial-request processor could not run. Check automation settings and database availability.', 'legitx-reviews'),
                'reminder_processor_failed' => __('Reminder processor could not run. Check reminder settings and database availability.', 'legitx-reviews'),
            ];
            if (isset($processor_messages[$processor_error])) {
                echo '<div class="notice notice-error is-dismissible"><p>' . esc_html($processor_messages[$processor_error]) . '</p></div>';
            }

            $stats = $this->stats();
            $automation = $this->automation_settings();
            if ($automation['trigger_status'] !== 'completed') {
                echo '<div class="notice notice-warning inline"><p>' . esc_html__('A legacy order trigger prevents new requests from being scheduled. Save Request Settings to restore the supported Completed trigger.', 'legitx-reviews') . '</p></div>';
            }
            if (class_exists('Legitx_SMTP') && !Legitx_SMTP::delivery_ready()) {
                echo '<div class="notice notice-warning inline"><p>' . esc_html__('Email delivery is not ready. Requests may be queued, but mail processors are paused until the enabled SMTP configuration is corrected.', 'legitx-reviews') . '</p></div>';
            }
            $reminder_delay_days = class_exists('Legitx_Request_Reminder_Foundation') ? Legitx_Request_Reminder_Foundation::reminder_delay_days() : 3;
            $sender_hook_scheduled = $this->processor_scheduled(
                class_exists('Legitx_Request_Email_Sender') ? Legitx_Request_Email_Sender::ACTION_HOOK : 'legitx_reviews_process_due_requests',
                class_exists('Legitx_Request_Email_Sender') ? Legitx_Request_Email_Sender::ACTION_GROUP : 'legitx-reviews'
            );

            echo '<div class="legitx-canvas flex flex-col gap-5">';

            // --- Review Status ---
            legitx_native_section_title('Request Status');
            legitx_native_card_open('Status');
            echo '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(120px,1fr));gap:14px;margin-bottom:14px;">';
            $this->stat('Scheduled', $stats['scheduled']);
            $this->stat(__('Due now', 'legitx-reviews'), $stats['due_now']);
            $this->stat('Sent', $stats['sent']);
            $this->stat('Reminded', $stats['reminded']);
            $this->stat('Completed', $stats['completed']);
            $this->stat('Failed', $stats['failed'], $stats['failed'] > 0 ? '#b91c1c' : null);
            echo '</div>';
            echo '<p style="margin:0;font-size:12px;color:#646970;">Initial-request processor: ' . ($sender_hook_scheduled ? '<span style="color:#15803d;">scheduled</span>' : '<span style="color:#b45309;">not yet scheduled</span>') . '. Both processors run hourly via Action Scheduler once WooCommerce has processed at least one page load after activation. Tokenized request links are active — legacy <code>legitx_request_id</code> links are restricted to administrators for testing.</p>';
            legitx_native_card_close();

            // --- Email Request Queue ---
            legitx_native_section_title('Email Request Queue');

            // Automation + Reminder — one card, no seam, per the reference design.
            echo '<div data-slot="card" class="flex flex-col gap-4 rounded-xl bg-card py-4 text-sm text-card-foreground ring-1 ring-foreground/10"><div class="px-6">';
            echo '<div class="flex items-center justify-between mb-1">';
            echo '<h3 class="text-sm font-bold text-slate-900 flex items-center gap-2">' . wp_kses(legitx_icon('bell', 'w-4 h-4 text-blue-600'), legitx_icon_allowed_html()) . ' Request Automation Settings</h3>';
            echo '<span class="text-[10px] font-bold rounded-full px-2.5 py-0.5 ' . ($automation['enabled'] ? 'bg-green-50 text-green-700' : 'bg-slate-100 text-slate-500') . '">' . ($automation['enabled'] ? 'Automation Enabled' : 'Automation Disabled') . '</span>';
            echo '</div>';
            echo '<p class="text-xs text-slate-400 mb-4">These controls write to the live request engine settings used by completed-order scheduling.</p>';

            echo '<div class="bg-blue-50 border border-blue-100 rounded-lg p-4 mb-4 flex gap-2">';
            echo wp_kses(legitx_icon('info', 'w-3.5 h-3.5 text-blue-600 mt-0.5 shrink-0'), legitx_icon_allowed_html());
            echo '<div><div class="text-[10px] font-bold uppercase tracking-widest text-blue-800">Sender Mode</div>';
            echo '<div class="text-[11px] mt-1 text-blue-800/80">Due requests and reminders are processed by Action Scheduler when enabled. Use the controls below to run either processor manually.</div></div>';
            echo '</div>';

            // id lets the "Save" button below submit this form despite
            // sitting outside its closing tag (HTML5 form="" attribute) —
            // needed to put it side by side with the unrelated "Send Due
            // Requests Now" form without duplicating field values into
            // hidden inputs (which would silently discard whatever the
            // user just changed, since those hidden copies only ever hold
            // the last-saved value).
            echo '<form id="legitx-automation-settings-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            wp_nonce_field('legitx_save_request_automation_settings');
            echo '<input type="hidden" name="action" value="legitx_save_request_automation_settings" />';

            echo '<div class="grid grid-cols-1 md:grid-cols-2 gap-3 mb-4">';
            $this->toggle_row('enabled', 'Enable request automation', 'Create scheduled records when an order is completed', $automation['enabled']);
            $this->toggle_row('reminder_enabled', 'Enable reminder setting', 'Gates whether the reminder processor sends anything below', $automation['reminder_enabled']);
            echo '</div>';

            echo '<div class="grid grid-cols-1 md:grid-cols-3 gap-4 mb-4">';
            $this->field('calendar', 'Request Delay Days', '<input type="number" min="0" max="365" step="1" name="delay_days" value="' . esc_attr($automation['delay_days']) . '" class="w-full h-11 rounded-lg border border-slate-200 px-3" />');
            $this->field('list', 'Trigger Status', '<input type="text" value="' . esc_attr('completed') . '" disabled class="w-full h-11 rounded-lg bg-slate-100 border-none px-3 text-slate-400" />');
            $this->field('list', 'Excluded Product IDs', '<input type="text" name="excluded_product_ids" value="' . esc_attr($automation['excluded_product_ids']) . '" placeholder="123, 456" class="w-full h-11 rounded-lg border border-slate-200 px-3" />');
            echo '</div>';
            echo '</form>';

            echo '<p class="text-sm text-slate-500">' . esc_html__('Delay changes apply to new requests. Zero days makes new requests eligible immediately; delivery runs hourly or when Send Due Requests Now is used.', 'legitx-reviews') . '</p>';
            echo '<div class="flex justify-end gap-3 pt-4 border-t border-slate-100 mb-4">';
            submit_button('Save Request Settings', 'secondary', 'submit', false, ['form' => 'legitx-automation-settings-form']);
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            wp_nonce_field('legitx_send_due_requests_now');
            echo '<input type="hidden" name="action" value="legitx_send_due_requests_now" />';
            echo '<button type="submit" class="button button-primary">' . wp_kses(legitx_icon('send', 'w-3.5 h-3.5'), legitx_icon_allowed_html()) . ' Send Due Requests Now</button>';
            echo '</form>';
            echo '</div>';

            // Reminder — same card, styled to match, not a separate box.
            echo '<form id="legitx-reminder-delay-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            wp_nonce_field('legitx_save_reminder_delay');
            echo '<input type="hidden" name="action" value="legitx_save_reminder_delay" />';
            echo '<div class="max-w-[220px] mb-4">';
            $this->field('calendar', 'Reminder Delay Days', '<input type="number" min="0" step="1" name="reminder_delay_days" value="' . esc_attr($reminder_delay_days) . '" class="w-full h-11 rounded-lg border border-slate-200 px-3" />');
            echo '</div>';
            echo '</form>';

            echo '<div class="flex justify-end gap-3">';
            submit_button('Save Reminder Settings', 'secondary', 'submit', false, ['form' => 'legitx-reminder-delay-form']);
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            wp_nonce_field('legitx_send_due_reminders_now');
            echo '<input type="hidden" name="action" value="legitx_send_due_reminders_now" />';
            echo '<button type="submit" class="button button-primary">' . wp_kses(legitx_icon('send', 'w-3.5 h-3.5'), legitx_icon_allowed_html()) . ' Send Due Reminders Now</button>';
            echo '</form>';
            echo '</div>';

            echo '</div></div>'; // close card

            legitx_native_card_open(esc_html__('Recover a missing completed order', 'legitx-reviews'));
            echo '<p>' . esc_html__('Enter the WooCommerce order ID to check eligibility and queue any missing eligible products using your saved delay. Existing request items are never duplicated. This does not send email or change order status.', 'legitx-reviews') . '</p>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            wp_nonce_field('legitx_queue_completed_order');
            echo '<input type="hidden" name="action" value="legitx_queue_completed_order" />';
            echo '<label for="legitx_queue_order_id">' . esc_html__('Order ID', 'legitx-reviews') . '</label> ';
            echo '<input type="number" min="1" step="1" name="order_id" id="legitx_queue_order_id" required /> ';
            submit_button(esc_html__('Check and queue order', 'legitx-reviews'), 'secondary', 'submit', false);
            echo '</form>';
            legitx_native_card_close();

            $this->render_request_queue_card();

            echo '</div>'; // close canvas

            // Test Data Purge renders itself naturally right after this —
            // it's still hooked to legitx_admin_tab_content at priority 45,
            // firing later in the same do_action call this render() method
            // is part of (priority 10). Kept separate from the shell above
            // since it's a QA utility, not part of the reference design.
        }

        private function toggle_row($name, $label, $desc, $checked) {
            echo '<div class="flex items-center justify-between gap-3 p-4 rounded-2xl border border-slate-100 bg-slate-50/30">';
            echo '<div class="pr-4"><div class="text-xs font-bold text-slate-800">' . esc_html($label) . '</div><div class="text-[10px] text-slate-400 mt-1">' . esc_html($desc) . '</div></div>';
            echo '<label class="legitx-toggle"><input type="checkbox" name="' . esc_attr($name) . '" value="1" ' . checked($checked, true, false) . ' /><span class="legitx-toggle-track"></span></label>';
            echo '</div>';
        }

        private function field($icon, $label, $input_html) {
            echo '<div class="space-y-2"><label class="text-[10px] font-bold uppercase tracking-widest text-slate-400 flex items-center gap-1.5">' . wp_kses(legitx_icon($icon, 'w-3.5 h-3.5 text-slate-500'), legitx_icon_allowed_html()) . ' ' . esc_html($label) . '</label>' . wp_kses($input_html, ['input' => ['type' => true, 'min' => true, 'max' => true, 'step' => true, 'name' => true, 'value' => true, 'class' => true, 'placeholder' => true, 'disabled' => true]]) . '</div>';
        }

        private function stat($label, $value, $color = null) {
            $color = $color ?: '#0f172a';
            echo '<div><div style="font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:#8c8f94;">' . esc_html($label) . '</div><div style="font-size:20px;font-weight:700;color:' . esc_attr($color) . ';">' . esc_html((string) $value) . '</div></div>';
        }

        private function render_request_queue_card() {
            $rows = $this->requests_rows();
            if ($rows === null) {
                legitx_native_card_open(esc_html__('Request Queue', 'legitx-reviews'));
                echo '<div class="notice notice-error inline"><p>' . esc_html__('The request queue could not be read. Check the plugin database tables and retry; this does not mean the queue is empty.', 'legitx-reviews') . '</p></div>';
                legitx_native_card_close();
                return;
            }
            $now = current_time('mysql', true);
            $scheduled_count = 0;
            $failed_count = 0;
            foreach ($rows as $row) {
                if ($row['status'] === 'scheduled') $scheduled_count++;
                if ($row['status'] === 'failed') $failed_count++;
            }
            $viewing_events_for = Legitx_View_Input::integer('legitx_view_events', 0);

            echo '<div data-slot="card" class="flex flex-col gap-4 rounded-xl bg-card py-4 text-sm text-card-foreground ring-1 ring-foreground/10"><div class="px-6">';
            echo '<div style="display:flex;align-items:center;justify-content:space-between;gap:14px;flex-wrap:wrap;margin-bottom:10px;">';
            echo '<div style="display:flex;align-items:center;gap:10px;"><h3 class="text-sm font-bold text-slate-900" style="margin:0;">Request Queue</h3>';
            echo '<span style="font-size:10px;font-weight:700;background:#f1f5f9;color:#475569;padding:2px 8px;border-radius:999px;">Scheduled: ' . esc_html((string) $scheduled_count) . '</span>';
            echo '<span style="font-size:10px;font-weight:700;background:#fef2f2;color:#b91c1c;padding:2px 8px;border-radius:999px;">Failed: ' . esc_html((string) $failed_count) . '</span></div>';
            echo '<input type="text" id="legitx-request-filter" aria-label="' . esc_attr__('Filter requests', 'legitx-reviews') . '"' . ($rows ? ' aria-controls="legitx-requests-table"' : ' disabled') . ' placeholder="' . esc_attr__('Filter requests...', 'legitx-reviews') . '" style="border-radius:8px;border-color:#e2e8f0;font-size:12px;padding:6px 10px;min-width:200px;" />';
            echo '</div>';

            echo '<div style="background:#eff6ff;border:1px solid #dbeafe;border-radius:8px;padding:8px 14px;margin-bottom:14px;font-size:11px;color:#1e40af;">Send Due Requests Now processes eligible requests, up to 20 per run. Make Due Now advances only the selected future request; normal delivery safeguards still apply. Reminders require the reminder setting and an eligible sent request.</div>';

            if ($viewing_events_for) {
                $events = $this->request_events($viewing_events_for);
                echo '<div style="border:1px solid #e2e8f0;border-radius:8px;padding:12px 14px;margin-bottom:14px;background:#f8fafc;">';
                echo '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;"><strong style="font-size:12px;">Events for request #' . esc_html((string) $viewing_events_for) . '</strong><a href="' . esc_url(remove_query_arg('legitx_view_events')) . '" style="font-size:11px;">Close</a></div>';
                if (empty($events)) {
                    echo '<p style="margin:0;font-size:12px;color:#64748b;">No events logged yet.</p>';
                } else {
                    echo '<ul style="margin:0;padding-left:18px;font-size:12px;color:#334155;">';
                    foreach ($events as $event) {
                        echo '<li style="margin:4px 0;">' . esc_html($event['event_type']) . ' — ' . esc_html(self::format_event_timestamp($event)) . '</li>';
                    }
                    echo '</ul>';
                }
                echo '</div>';
            }

            if (empty($rows)) {
                echo '<p style="margin:0;padding:24px 0;text-align:center;font-size:13px;color:#94a3b8;">No review requests yet.</p>';
            } else {
                echo '<div style="overflow-x:auto;"><table id="legitx-requests-table" class="widefat" style="border:none;">';
                echo '<thead><tr style="text-align:left;">';
                foreach (['Customer', 'Order', 'Products', 'Status', 'Scheduled', 'Sent', 'Review', 'Actions'] as $col) {
                    echo '<th style="font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:#94a3b8;border:none;padding:8px 10px 8px 0;">' . esc_html($col) . '</th>';
                }
                echo '</tr></thead><tbody>';
                foreach ($rows as $row) {
                    $order = function_exists('wc_get_order') ? wc_get_order((int) $row['order_id']) : null;
                    $order_url = $order ? $order->get_edit_order_url() : '';
                    $filter_text = strtolower(($row['customer_name'] ?? '') . ' ' . ($row['customer_email'] ?? '') . ' #' . $row['order_id']);
                    echo '<tr data-legitx-filter="' . esc_attr($filter_text) . '" style="border-top:1px solid #f1f5f9;">';
                    echo '<td style="padding:10px 10px 10px 0;"><div style="font-weight:700;color:#1e293b;">' . esc_html($row['customer_name'] ?: 'Customer') . '</div><div style="font-size:11px;color:#94a3b8;">' . esc_html($row['customer_email']) . '</div></td>';
                    echo '<td style="padding:10px;">' . ($order_url ? '<a href="' . esc_url($order_url) . '">#' . esc_html((string) $row['order_id']) . '</a>' : '#' . esc_html((string) $row['order_id'])) . '</td>';
                    echo '<td style="padding:10px;">' . esc_html((string) $row['item_count']) . ' item' . ((int) $row['item_count'] === 1 ? '' : 's') . '</td>';
                    echo '<td style="padding:10px;">';
                    $future_scheduled = $row['status'] === 'scheduled' && !empty($row['scheduled_at']) && $row['scheduled_at'] > $now;
                    $due_now = $row['status'] === 'scheduled' && !empty($row['scheduled_at']) && $row['scheduled_at'] <= $now;
                    $this->status_badge($due_now ? 'due_now' : $row['status']);
                    echo '</td>';
                    echo '<td style="padding:10px;color:#64748b;">' . ($row['scheduled_at'] ? esc_html(get_date_from_gmt($row['scheduled_at'], 'M j, Y g:ia T')) : '—') . '</td>';
                    echo '<td style="padding:10px;color:#64748b;">' . ($row['sent_at'] ? esc_html(get_date_from_gmt($row['sent_at'], 'M j, Y g:ia T')) : '—') . '</td>';
                    echo '<td style="padding:10px;color:#94a3b8;">' . ($row['status'] === 'completed' ? 'Submitted' : 'Not yet') . '</td>';
                    echo '<td style="padding:10px;"><a href="' . esc_url(add_query_arg('legitx_view_events', absint($row['id']))) . '" style="font-size:12px;">Events</a>';
                    if ($future_scheduled) {
                        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin-top:6px;">';
                        wp_nonce_field('legitx_make_request_due');
                        echo '<input type="hidden" name="action" value="legitx_make_request_due" />';
                        echo '<input type="hidden" name="request_id" value="' . esc_attr((string) absint($row['id'])) . '" />';
                        echo '<button type="submit" class="button button-small">' . esc_html__('Make Due Now', 'legitx-reviews') . '</button></form>';
                    }
                    echo '</td>';
                    echo '</tr>';
                }
                echo '</tbody></table></div>';
                echo '<p id="legitx-request-filter-empty" data-legitx-filter-empty hidden style="margin:0;padding:24px 0;text-align:center;font-size:13px;color:#64748b;">' . esc_html__('No requests match your search.', 'legitx-reviews') . '</p>';
                echo '<p id="legitx-request-filter-count" aria-live="polite" aria-atomic="true" style="margin:12px 0 0;font-size:12px;color:#64748b;">';
                /* translators: %1$s is the number of visible requests; %2$d is the total number of requests in the loaded view. */
                printf(esc_html__('Showing %1$s of %2$d requests in this view', 'legitx-reviews'), '<span data-legitx-visible-count>' . esc_html((string) count($rows)) . '</span>', count($rows));
                echo '</p>';
            }

            echo '</div></div>';

        }
    }
}

new Legitx_Requests_Native_Page();

