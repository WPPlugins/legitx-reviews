<?php
/**
 * Automatic coupon reward delivery. Issues a real WooCommerce coupon,
 * restricted to the reviewer's email, the moment a review is approved.
 * Hooks WordPress's own transition_comment_status so it fires regardless
 * of which code path approved the review (native review core's REST
 * endpoint, wp-admin's own comments screen, or anything else).
 */

if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/class-legitx-event-store.php';

require_once __DIR__ . '/class-legitx-view-input.php';
require_once __DIR__ . '/class-legitx-table-schema.php';

if (!class_exists('Legitx_Review_Rewards')) {
    class Legitx_Review_Rewards {
        const OPTION_NAME = 'legitx_review_rewards';
        const META_CODE = '_legitx_reward_code';
        const META_ISSUED_AT = '_legitx_reward_issued_at';

        public static function defaults() {
            return [
                'enabled' => false,
                'discount_type' => 'percent',
                'amount' => 10,
                'expiry_days' => 30,
                'reward_subject' => 'Thanks for your review — here is {{coupon_code}}',
                'reward_intro' => "Thanks for taking the time to leave a review. Here's a thank-you coupon for your next order at {{store_name}}:",
            ];
        }

        public static function get_settings() {
            $stored = get_option(self::OPTION_NAME, []);
            if (!is_array($stored)) $stored = [];
            return array_merge(self::defaults(), $stored);
        }

        public function __construct() {
            add_action('transition_comment_status', [$this, 'maybe_issue_reward'], 10, 3);
            add_action('admin_post_legitx_save_review_rewards', [$this, 'handle_save']);
            add_action('legitx_admin_tab_content', [$this, 'render_admin_form']);
            add_filter('legitx_native_page_replaces_root', [$this, 'replace_root'], 10, 2);
            add_action('rest_api_init', [$this, 'register_routes']);
        }

        public function replace_root($replaces, $current_page) {
            return $current_page === 'legitx-reviews-rewards' ? true : $replaces;
        }

        public function register_routes() {
            foreach (['legitx/v1', 'legitx/v1'] as $namespace) {
                register_rest_route($namespace, '/review-rewards/settings', [
                    ['methods' => 'GET', 'callback' => [$this, 'rest_get'], 'permission_callback' => [$this, 'check_permission']],
                    ['methods' => 'POST', 'callback' => [$this, 'rest_update'], 'permission_callback' => [$this, 'check_permission']],
                ]);
                register_rest_route($namespace, '/review-rewards/issued', ['methods' => 'GET', 'callback' => [$this, 'rest_get_issued'], 'permission_callback' => [$this, 'check_permission']]);
            }
        }

        public function check_permission() { return current_user_can('manage_options'); }
        public function rest_get() { return new WP_REST_Response(self::get_settings(), 200); }

        public function rest_update($request) {
            $params = $request->get_json_params();
            return new WP_REST_Response($this->save(is_array($params) ? $params : []), 200);
        }

        /** Native bounded query shared by the admin list and REST projection. */
        private function issued_comments($limit) {
            return get_comments([
                'type' => 'review', 'status' => 'approve', 'number' => min(100, max(1, absint($limit))), 'order' => 'DESC',
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Core comment API must filter issued reviews by reward meta; approved reviews only and at most 100 rows returned.
                'meta_key' => self::META_CODE, 'meta_compare' => 'EXISTS',
            ]);
        }

        public function rest_get_issued() {
            $comments = $this->issued_comments(100);
            $data = [];
            foreach ((array) $comments as $comment) {
                $data[] = [
                    'reviewId' => (string) $comment->comment_ID,
                    'customerName' => $comment->comment_author,
                    'customerEmail' => $comment->comment_author_email,
                    'couponCode' => get_comment_meta($comment->comment_ID, self::META_CODE, true),
                    'issuedAt' => get_comment_meta($comment->comment_ID, self::META_ISSUED_AT, true),
                ];
            }
            return new WP_REST_Response($data, 200);
        }

        private function save($input) {
            $current = self::get_settings();
            $sanitized = [
                'enabled' => array_key_exists('enabled', $input) ? !empty($input['enabled']) : $current['enabled'],
                'discount_type' => (isset($input['discount_type']) && $input['discount_type'] === 'fixed_cart') ? 'fixed_cart' : 'percent',
                'amount' => isset($input['amount']) ? max(0, (float) $input['amount']) : $current['amount'],
                'expiry_days' => isset($input['expiry_days']) ? max(0, (int) $input['expiry_days']) : $current['expiry_days'],
                'reward_subject' => isset($input['reward_subject']) ? sanitize_text_field($input['reward_subject']) : $current['reward_subject'],
                'reward_intro' => isset($input['reward_intro']) ? sanitize_textarea_field($input['reward_intro']) : $current['reward_intro'],
            ];
            update_option(self::OPTION_NAME, $sanitized, false);
            return $sanitized;
        }

        public function handle_save() {
            if (!current_user_can('manage_options')) wp_die('Insufficient permissions.');
            check_admin_referer('legitx_save_review_rewards');
            $input = wp_unslash($_POST);
            $input['enabled'] = !empty($input['enabled']);
            $this->save($input);
            wp_safe_redirect(add_query_arg(['page' => 'legitx-reviews-rewards', 'legitx_rewards_saved' => '1'], admin_url('admin.php')));
            exit;
        }

        public function render_admin_form($current_page = '') {
            if (!is_admin() || !current_user_can('manage_options')) return;
            $page = $current_page ?: (Legitx_View_Input::key('page'));
            if ($page !== 'legitx-reviews-rewards') return;

            legitx_native_header('Rewards', 'Automatic coupon delivery for approved reviews');

            $settings = self::get_settings();
            if (Legitx_View_Input::has('legitx_rewards_saved')) {
                echo '<div class="notice notice-success is-dismissible"><p><strong>LegitX Reviews:</strong> Reward settings saved.</p></div>';
            }

            echo '<div class="legitx-canvas flex flex-col gap-5">';

            legitx_native_section_title('Reward Settings');
            legitx_native_card_open('Reward Settings');
            echo '<p style="margin:0 0 16px;color:#646970;font-size:13px;line-height:1.6;">Issues a real WooCommerce coupon, restricted to the reviewer\'s email, the moment a review is approved.</p>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            wp_nonce_field('legitx_save_review_rewards');
            echo '<input type="hidden" name="action" value="legitx_save_review_rewards" />';
            echo '<table class="form-table"><tbody>';
            echo '<tr><th style="width:220px;">Automatically issue reward</th><td><label><input type="checkbox" name="enabled" value="1" ' . checked($settings['enabled'], true, false) . ' /> Enabled</label></td></tr>';
            echo '<tr><th><label for="legitx_discount_type">Discount type</label></th><td><select id="legitx_discount_type" name="discount_type"><option value="percent" ' . selected($settings['discount_type'], 'percent', false) . '>Percentage</option><option value="fixed_cart" ' . selected($settings['discount_type'], 'fixed_cart', false) . '>Fixed cart amount</option></select></td></tr>';
            echo '<tr><th><label for="legitx_amount">Amount</label></th><td><input type="number" step="0.01" min="0" id="legitx_amount" name="amount" value="' . esc_attr($settings['amount']) . '" class="small-text" /></td></tr>';
            echo '<tr><th><label for="legitx_expiry_days">Expires after (days, 0 = never)</label></th><td><input type="number" step="1" min="0" id="legitx_expiry_days" name="expiry_days" value="' . esc_attr($settings['expiry_days']) . '" class="small-text" /></td></tr>';
            echo '<tr><th><label for="legitx_reward_subject">Reward email subject</label></th><td><input type="text" style="width:100%;max-width:520px;" id="legitx_reward_subject" name="reward_subject" value="' . esc_attr($settings['reward_subject']) . '" /></td></tr>';
            echo '<tr><th><label for="legitx_reward_intro">Reward email intro</label></th><td><textarea style="width:100%;max-width:520px;" rows="3" id="legitx_reward_intro" name="reward_intro">' . esc_textarea($settings['reward_intro']) . '</textarea><p class="description">Variables: <code>{{customer_name}}</code> <code>{{store_name}}</code></p></td></tr>';
            echo '</tbody></table>';
            submit_button('Save Reward Settings');
            echo '</form>';
            legitx_native_card_close();

            legitx_native_section_title('Rewards Issued');
            echo '<div data-slot="card" class="rounded-xl bg-card ring-1 ring-foreground/10 py-4"><div class="px-6">';
            $issued = $this->issued_comments(50);
            if (empty($issued)) {
                echo '<p style="margin:0;padding:12px 0;text-align:center;font-size:13px;color:#94a3b8;">No rewards issued yet.</p>';
            } else {
                echo '<div style="overflow-x:auto;"><table class="widefat" style="border:none;">';
                echo '<thead><tr style="text-align:left;">';
                foreach (['Customer', 'Coupon', 'Issued'] as $col) {
                    echo '<th style="font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:#94a3b8;border:none;padding:8px 10px 8px 0;">' . esc_html($col) . '</th>';
                }
                echo '</tr></thead><tbody>';
                foreach ((array) $issued as $comment) {
                    $code = get_comment_meta($comment->comment_ID, self::META_CODE, true);
                    $issued_at = get_comment_meta($comment->comment_ID, self::META_ISSUED_AT, true);
                    echo '<tr style="border-top:1px solid #f1f5f9;">';
                    echo '<td style="padding:10px 10px 10px 0;"><div style="font-weight:700;color:#1e293b;">' . esc_html($comment->comment_author ?: 'Customer') . '</div><div style="font-size:11px;color:#94a3b8;">' . esc_html($comment->comment_author_email) . '</div></td>';
                    echo '<td style="padding:10px;"><code style="font-size:11px;color:#1d4ed8;">' . esc_html($code) . '</code></td>';
                    echo '<td style="padding:10px;color:#64748b;">' . ($issued_at ? esc_html(mysql2date('M j, Y g:ia', $issued_at)) : '—') . '</td>';
                    echo '</tr>';
                }
                echo '</tbody></table></div>';
            }
            echo '</div></div>';

            echo '</div>'; // end canvas
        }

        public function maybe_issue_reward($new_status, $old_status, $comment) {
            if ('approved' !== $new_status || 'approved' === $old_status) return;
            if (!isset($comment->comment_type) || 'review' !== $comment->comment_type) return;
            $this->issue_reward($comment);
        }

        private function issue_reward($comment) {
            $settings = self::get_settings();
            if (empty($settings['enabled'])) return;
            if (get_comment_meta($comment->comment_ID, self::META_CODE, true)) return;
            if (!class_exists('WC_Coupon')) return;
            $email = $comment->comment_author_email;
            if (!$email) return;

            $code = 'LEGITX-' . strtoupper(wp_generate_password(6, false, false));
            $coupon = new WC_Coupon();
            $coupon->set_code($code);
            $coupon->set_discount_type($settings['discount_type']);
            $coupon->set_amount((float) $settings['amount']);
            $coupon->set_email_restrictions([$email]);
            $coupon->set_usage_limit(1);
            $coupon->set_individual_use(true);
            if ((int) $settings['expiry_days'] > 0) {
                $coupon->set_date_expires(time() + (int) $settings['expiry_days'] * DAY_IN_SECONDS);
            }
            $coupon->save();

            update_comment_meta($comment->comment_ID, self::META_CODE, $code);
            update_comment_meta($comment->comment_ID, self::META_ISSUED_AT, current_time('mysql', true));

            $this->send_reward_email($comment, $code, $coupon, $settings);
            $this->log_event($comment->comment_ID);
        }

        private function send_reward_email($comment, $code, $coupon, $settings) {
            $store_name = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
            $customer_name = $comment->comment_author ?: 'there';
            $expires = $coupon->get_date_expires();
            $expiry_date = $expires ? $expires->date_i18n(get_option('date_format')) : 'no expiry';

            $subject = str_replace(
                ['{{customer_name}}', '{{store_name}}', '{{coupon_code}}', '{{expiry_date}}'],
                [$customer_name, $store_name, $code, $expiry_date],
                $settings['reward_subject']
            );
            $intro = str_replace(
                ['{{customer_name}}', '{{store_name}}'],
                [$customer_name, $store_name],
                $settings['reward_intro']
            );
            $branding = class_exists('Legitx_Email_Templates') ? Legitx_Email_Templates::get_branding() : ['logo_url' => '', 'accent_color' => '#2563eb', 'subheader' => '', 'header_style' => 'solid'];

            ob_start();
            ?>
            <div style="font-family:Arial,sans-serif;line-height:1.55;color:#1f2937;max-width:620px;margin:0 auto;background:#ffffff;">
                <?php if (class_exists('Legitx_Email_Templates')) Legitx_Email_Templates::render_header($branding); ?>
                <div style="padding:24px;">
                <h2 style="margin:0 0 12px;color:#111827;">Thanks for your review!</h2>
                <p>Hi <?php echo esc_html($customer_name); ?>,</p>
                <p><?php echo esc_html($intro); ?></p>
                <div style="margin:20px 0;padding:16px;border:1px solid #e5e7eb;border-radius:12px;background:#f9fafb;text-align:center;">
                    <div style="font-size:20px;font-weight:bold;letter-spacing:1px;color:<?php echo esc_attr($branding['accent_color']); ?>;"><?php echo esc_html($code); ?></div>
                    <div style="font-size:12px;color:#6b7280;margin-top:6px;">Valid until <?php echo esc_html($expiry_date); ?></div>
                </div>
                </div>
            </div>
            <?php
            $body = (string) ob_get_clean();

            $wc_settings = get_option('legitx_settings', []);
            if (!is_array($wc_settings)) $wc_settings = [];
            $headers = ['Content-Type: text/html; charset=UTF-8'];
            $sender_name = sanitize_text_field($wc_settings['senderName'] ?? get_bloginfo('name'));
            // From must be an address on this site's own domain — see the
            // matching note in class-legitx-request-email-sender.php.
            $headers[] = 'From: ' . $sender_name . ' <' . $this->from_email_address() . '>';
            $reply_to = sanitize_email($wc_settings['replyToEmail'] ?? get_option('admin_email'));
            if ($reply_to && is_email($reply_to)) {
                $headers[] = 'Reply-To: ' . $reply_to;
            }

            Legitx_SMTP::send($comment->comment_author_email, $subject, $body, $headers);
        }

        private function from_email_address() {
            $domain = (string) wp_parse_url(home_url(), PHP_URL_HOST);
            $domain = preg_replace('/^www\./', '', $domain);
            if ($domain) return 'noreply@' . $domain;
            $admin_email = sanitize_email(get_option('admin_email'));
            return $admin_email ?: 'wordpress@localhost';
        }

        private function log_event($comment_id) {
            return Legitx_Event_Store::append(null, 'reward_issued', 'review', $comment_id, [], true);
        }
    }
}

new Legitx_Review_Rewards();
