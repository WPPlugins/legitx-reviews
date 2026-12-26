<?php
/**
 * Admin-editable email template + branding for every email this plugin
 * sends (initial request, reminder, reward). This is the single editor —
 * see the "Save Changes" button in the bundled admin's own Email Templates
 * card: its onClick is only `_e.success("Settings Saved")`, a toast with no
 * persistence behind it at all. Rebuilt natively here instead of patching
 * a compiled bundle we don't have the source for.
 *
 * Sender name / reply-to live in legitx_settings (the same option
 * class-legitx-request-email-sender.php etc. already read for headers) so
 * this stays the one place to configure the whole email, not a second
 * competing store of the same two fields.
 *
 * "Review Page Landing URL" from the reference design was left out — it
 * doesn't correspond to anything in this architecture (reviews happen via
 * the shortcode/widget directly on product pages; the tokenized per-request
 * landing system is a different, already-real thing in
 * class-legitx-request-landing.php). Didn't want to fabricate a field with
 * nothing real behind it.
 *
 * AI Refine and A/B Test Subject are shown disabled, labeled Pro — per
 * direction, not built here; wiring either up needs a real AI provider
 * (AI Refine) or real split-send/tracking logic (A/B), both real separate
 * scope.
 */

if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/class-legitx-view-input.php';

if (!class_exists('Legitx_Email_Templates')) {
    class Legitx_Email_Templates {
        const OPTION_NAME = 'legitx_email_templates';
        const DEFAULT_ACCENT_COLOR = '#2563eb';

        public static function defaults() {
            return [
                'initial_subject' => 'How was your order from {{store_name}}?',
                'initial_intro' => 'Thanks for ordering from {{store_name}}. We would really appreciate a quick review.',
                'reminder_subject' => 'Reminder: please review your remaining items from {{store_name}}',
                'reminder_intro' => 'Thanks again for ordering from {{store_name}}. A few items from your order are still waiting for a review.',
                'logo_url' => '',
                'accent_color' => self::DEFAULT_ACCENT_COLOR,
                'subheader' => '',
                'header_style' => 'solid',
            ];
        }

        // Used by every outgoing email (request, reminder, reward) so what's
        // configured here actually shows up in what's sent.
        public static function get_branding() {
            $templates = self::get();
            $color = sanitize_hex_color($templates['accent_color'] ?? '');
            return [
                'logo_url' => esc_url_raw((string) ($templates['logo_url'] ?? '')),
                'accent_color' => $color ?: self::DEFAULT_ACCENT_COLOR,
                'subheader' => sanitize_text_field((string) ($templates['subheader'] ?? '')),
                'header_style' => ($templates['header_style'] ?? 'solid') === 'gradient' ? 'gradient' : 'solid',
            ];
        }

        public static function get() {
            $stored = get_option(self::OPTION_NAME, []);
            if (!is_array($stored)) $stored = [];
            return array_merge(self::defaults(), $stored);
        }

        public static function render($key, $vars) {
            $templates = self::get();
            $text = $templates[$key] ?? (self::defaults()[$key] ?? '');
            foreach ($vars as $token => $value) {
                $text = str_replace('{{' . $token . '}}', (string) $value, $text);
            }
            return trim(preg_replace('/\{\{[a-zA-Z_]+\}\}/', '', $text));
        }

        // The header block shared by every outgoing email — logo + subheader
        // over a solid or gradient background depending on header_style.
        public static function render_header_html($branding) {
            ob_start();
            self::render_header($branding);
            return ob_get_clean();
        }

        public static function render_header($branding) {
            if (empty($branding['logo_url']) && empty($branding['subheader'])) return;

            $gradient = ($branding['header_style'] ?? '') === 'gradient';
            $color = sanitize_hex_color($branding['accent_color'] ?? '') ?: self::DEFAULT_ACCENT_COLOR;
            if ($gradient) {
                echo '<div style="background:linear-gradient(135deg,' . esc_attr($color) . ',#111827);padding:28px 24px;text-align:center;">';
            } else {
                echo '<div style="background:#f8fafc;padding:28px 24px;text-align:center;">';
            }
            if (!empty($branding['logo_url'])) {
                echo '<img src="' . esc_url($branding['logo_url']) . '" alt="" style="max-height:48px;max-width:220px;" />';
            }
            if (!empty($branding['subheader'])) {
                $sub_color = $gradient ? 'rgba(255,255,255,0.75)' : '#64748b';
                $margin = !empty($branding['logo_url']) ? '10px' : '0';
                echo '<div style="color:' . esc_attr($sub_color) . ';font-size:12px;letter-spacing:.02em;margin-top:' . esc_attr($margin) . ';">' . esc_html($branding['subheader']) . '</div>';
            }
            echo '</div>';
        }

        public function __construct() {
            add_action('admin_post_legitx_save_email_templates', [$this, 'handle_save']);
            add_action('admin_post_legitx_send_template_test', [$this, 'handle_send_test']);
            add_action('legitx_admin_tab_content', [$this, 'render_admin_page']);
            add_action('admin_enqueue_scripts', [$this, 'enqueue_media']);
            add_action('rest_api_init', [$this, 'register_routes']);
        }

        public function enqueue_media($hook) {
            $page = Legitx_View_Input::key('page');
            if ($page !== 'legitx-reviews-templates') return;
            wp_enqueue_media();
            wp_enqueue_script('legitx-email-templates', plugin_dir_url(__DIR__) . 'assets/evo-email-templates.js', ['media-editor'], '3.6.23', true);
            wp_localize_script('legitx-email-templates', 'LegitxEmailTemplatePreview', [
                'chooseTitle' => __('Select or upload a logo', 'legitx-reviews'),
                'chooseButton' => __('Use this image', 'legitx-reviews'),
                'unavailable' => __('The Media Library is unavailable. Reload this page and try again.', 'legitx-reviews'),
                'invalid' => __('Choose an image from the Media Library.', 'legitx-reviews'),
                'storeName' => get_bloginfo('name'),
            ]);
        }

        public function register_routes() {
            foreach (['legitx/v1', 'legitx/v1'] as $namespace) {
                register_rest_route($namespace, '/email-templates', [
                    ['methods' => 'GET', 'callback' => [$this, 'rest_get'], 'permission_callback' => [$this, 'check_permission']],
                    ['methods' => 'POST', 'callback' => [$this, 'rest_update'], 'permission_callback' => [$this, 'check_permission']],
                ]);
            }
        }

        public function check_permission() { return current_user_can('manage_options'); }
        public function rest_get() { return new WP_REST_Response(self::get(), 200); }

        public function rest_update($request) {
            $params = $request->get_json_params();
            return new WP_REST_Response($this->save(is_array($params) ? $params : []), 200);
        }

        private function save($input) {
            $current = self::get();
            $sanitized = [
                'initial_subject' => is_string($input['initial_subject'] ?? null) ? sanitize_text_field($input['initial_subject']) : $current['initial_subject'],
                'initial_intro' => is_string($input['initial_intro'] ?? null) ? sanitize_textarea_field($input['initial_intro']) : $current['initial_intro'],
                'reminder_subject' => is_string($input['reminder_subject'] ?? null) ? sanitize_text_field($input['reminder_subject']) : $current['reminder_subject'],
                'reminder_intro' => is_string($input['reminder_intro'] ?? null) ? sanitize_textarea_field($input['reminder_intro']) : $current['reminder_intro'],
                'logo_url' => is_string($input['logo_url'] ?? null) ? esc_url_raw($input['logo_url']) : $current['logo_url'],
                'accent_color' => is_string($input['accent_color'] ?? null) ? (sanitize_hex_color($input['accent_color']) ?: $current['accent_color']) : $current['accent_color'],
                'subheader' => is_string($input['subheader'] ?? null) ? sanitize_text_field($input['subheader']) : $current['subheader'],
                'header_style' => is_string($input['header_style'] ?? null) ? ($input['header_style'] === 'gradient' ? 'gradient' : 'solid') : $current['header_style'],
            ];
            update_option(self::OPTION_NAME, $sanitized, false);
            return $sanitized;
        }

        private function save_sender_settings($input) {
            $settings = get_option('legitx_settings', []);
            if (!is_array($settings)) $settings = [];
            if (isset($input['sender_name'])) $settings['senderName'] = sanitize_text_field($input['sender_name']);
            if (isset($input['reply_to_email'])) {
                $email = sanitize_email($input['reply_to_email']);
                if (is_email($email)) $settings['replyToEmail'] = $email;
            }
            update_option('legitx_settings', $settings, false);
        }

        public function handle_save() {
            if (!current_user_can('manage_options')) wp_die('Insufficient permissions.');
            check_admin_referer('legitx_save_email_templates');
            // WordPress adds slashes to form POST, but not to REST JSON. Normalize
            // exactly once at the form boundary and sanitize by expected field type.
            $input = [];
            foreach (['initial_subject', 'reminder_subject', 'subheader', 'header_style', 'sender_name'] as $field) {
                if (isset($_POST[$field]) && is_string($_POST[$field])) {
                    $input[$field] = sanitize_text_field(wp_unslash($_POST[$field]));
                }
            }
            foreach (['initial_intro', 'reminder_intro'] as $field) {
                if (isset($_POST[$field]) && is_string($_POST[$field])) {
                    $input[$field] = sanitize_textarea_field(wp_unslash($_POST[$field]));
                }
            }
            if (isset($_POST['logo_url']) && is_string($_POST['logo_url'])) {
                $input['logo_url'] = esc_url_raw(wp_unslash($_POST['logo_url']));
            }
            if (isset($_POST['accent_color']) && is_string($_POST['accent_color'])) {
                $input['accent_color'] = sanitize_hex_color(wp_unslash($_POST['accent_color']));
            }
            if (isset($_POST['reply_to_email']) && is_string($_POST['reply_to_email'])) {
                $input['reply_to_email'] = sanitize_email(wp_unslash($_POST['reply_to_email']));
            }
            $this->save($input);
            $this->save_sender_settings($input);
            wp_safe_redirect(add_query_arg(['page' => 'legitx-reviews-templates', 'legitx_templates_saved' => '1'], admin_url('admin.php')));
            exit;
        }

        public function handle_send_test() {
            if (!current_user_can('manage_options')) wp_die('Insufficient permissions.');
            check_admin_referer('legitx_send_template_test');

            $branding = self::get_branding();
            $vars = ['customer_name' => 'Jamie', 'store_name' => get_bloginfo('name'), 'order_number' => '1024'];
            $subject = '[Test] ' . self::render('initial_subject', $vars);
            $intro = self::render('initial_intro', $vars);
            $header = self::render_header_html($branding);

            $body = '<div style="font-family:Arial,sans-serif;max-width:620px;margin:0 auto;background:#ffffff;">';
            $body .= $header;
            $body .= '<div style="padding:24px;line-height:1.55;color:#1f2937;">';
            $body .= '<h2 style="margin:0 0 12px;color:#111827;">How was your order?</h2>';
            $body .= '<p>Hi Jamie,</p><p>' . esc_html($intro) . '</p>';
            $body .= '<p><a href="' . esc_url(home_url('/')) . '" style="color:' . esc_attr($branding['accent_color']) . ';font-weight:bold;">Sample Product Name</a></p>';
            $body .= '<p style="font-size:12px;color:#6b7280;margin-top:24px;">This is a test send from the Email Templates page — not a real customer email.</p>';
            $body .= '</div></div>';

            $settings = get_option('legitx_settings', []);
            if (!is_array($settings)) $settings = [];
            $domain = (string) wp_parse_url(home_url(), PHP_URL_HOST);
            $domain = preg_replace('/^www\./', '', $domain);
            $admin_email = sanitize_email(get_option('admin_email'));
            $from = is_email('noreply@' . $domain) ? 'noreply@' . $domain : (is_email($admin_email) ? $admin_email : 'wordpress@example.invalid');
            $sender_name = str_replace(['<', '>', "\r", "\n"], '', sanitize_text_field($settings['senderName'] ?? get_bloginfo('name')));
            $headers = ['Content-Type: text/html; charset=UTF-8', 'From: ' . $sender_name . ' <' . $from . '>'];

            $to = wp_get_current_user()->user_email;
            $transport = Legitx_SMTP::transport_id();
            $sent = Legitx_SMTP::send($to, $subject, $body, $headers);

            wp_safe_redirect(add_query_arg(['page' => 'legitx-reviews-templates', 'legitx_test_sent' => $sent ? 'ok' : 'error', 'legitx_test_transport' => $transport], admin_url('admin.php')));
            exit;
        }

        public function render_admin_page($current_page = '') {
            if (!is_admin() || !current_user_can('manage_options')) return;
            $page = $current_page ?: (Legitx_View_Input::key('page'));
            if ($page !== 'legitx-reviews-templates') return;

            $t = self::get();
            $legitx_settings = get_option('legitx_settings', []);
            if (!is_array($legitx_settings)) $legitx_settings = [];
            $sender_name = $legitx_settings['senderName'] ?? get_bloginfo('name');
            $reply_to = $legitx_settings['replyToEmail'] ?? get_option('admin_email');

            legitx_native_header('Email Templates', 'Branding and copy for every email this plugin sends');
            if (Legitx_View_Input::has('legitx_templates_saved')) {
                echo '<div class="notice notice-success is-dismissible"><p><strong>LegitX Reviews:</strong> Email templates saved.</p></div>';
            }
            if (Legitx_View_Input::has('legitx_test_sent')) {
                $ok = Legitx_View_Input::text('legitx_test_sent') === 'ok';
                $transport = Legitx_View_Input::key('legitx_test_transport');
                $label = in_array($transport, ['native', 'wordpress'], true) ? Legitx_SMTP::transport_label($transport) : __('Selected transport', 'legitx-reviews');
                echo '<div class="notice notice-' . ($ok ? 'success' : 'error') . ' is-dismissible"><p><strong>' . esc_html($label) . ':</strong> ' . esc_html($ok ? __('Test message accepted. Verify inbox delivery.', 'legitx-reviews') : __('Test failed. Review System → Email Delivery.', 'legitx-reviews')) . '</p></div>';
            }
            ?>
            <div class="pt-4 pb-6">
            <div class="legitx-canvas">
            <div style="display:grid;grid-template-columns:1fr 340px;gap:20px;align-items:start;">
                <div data-slot="card" class="rounded-xl bg-card ring-1 ring-foreground/10 py-4"><div class="px-6">
                    <h2 style="margin:0 0 4px;font-size:16px;">Default Review Request Email</h2>
                    <p style="margin:0 0 20px;color:#646970;font-size:13px;">Sent automatically after order completion. Variables: <code>{{customer_name}}</code> <code>{{store_name}}</code> <code>{{order_number}}</code>.</p>

                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" id="legitx-template-form">
                        <?php wp_nonce_field('legitx_save_email_templates'); ?>
                        <input type="hidden" name="action" value="legitx_save_email_templates" />

                        <div style="display:grid;grid-template-columns:1fr 1fr;gap:20px;margin-bottom:20px;">
                            <div>
                                <label style="display:block;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:#646970;margin-bottom:6px;">Store Logo</label>
                                <div id="legitx-logo-well" style="border:1px dashed #c3c4c7;border-radius:8px;padding:14px;text-align:center;background:#f9fafb;">
                                    <img id="legitx-logo-preview" src="<?php echo esc_url($t['logo_url']); ?>" style="max-height:60px;max-width:100%;<?php echo $t['logo_url'] ? '' : 'display:none;'; ?>" alt="" />
                                    <p id="legitx-logo-empty" style="margin:6px 0;font-size:12px;color:#8c8f94;<?php echo $t['logo_url'] ? 'display:none;' : ''; ?>">No logo selected</p>
                                    <button type="button" id="legitx-logo-upload-btn" class="button button-small" style="margin-top:6px;">Choose Image</button>
                                    <p id="legitx-logo-status" role="status" hidden style="margin:6px 0;color:#991b1b;font-size:12px;"></p>
                                    <button type="button" id="legitx-logo-remove-btn" class="button-link" style="margin-left:8px;color:#b32d2e;<?php echo $t['logo_url'] ? '' : 'display:none;'; ?>">Remove</button>
                                </div>
                                <input type="hidden" id="legitx_logo_url" name="logo_url" value="<?php echo esc_attr($t['logo_url']); ?>" />
                            </div>
                            <div>
                                <label style="display:block;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:#646970;margin-bottom:6px;">Header Design</label>
                                <div style="display:flex;gap:8px;margin-bottom:14px;">
                                    <label style="flex:1;border:1px solid <?php echo $t['header_style'] === 'solid' ? '#2563eb' : '#c3c4c7'; ?>;border-radius:6px;padding:8px;text-align:center;cursor:pointer;font-size:12px;">
                                        <input type="radio" name="header_style" value="solid" <?php checked($t['header_style'], 'solid'); ?> style="display:none;" class="legitx-header-style-radio" /> Clean White
                                    </label>
                                    <label style="flex:1;border:1px solid <?php echo $t['header_style'] === 'gradient' ? '#2563eb' : '#c3c4c7'; ?>;border-radius:6px;padding:8px;text-align:center;cursor:pointer;font-size:12px;">
                                        <input type="radio" name="header_style" value="gradient" <?php checked($t['header_style'], 'gradient'); ?> style="display:none;" class="legitx-header-style-radio" /> Brand Gradient
                                    </label>
                                </div>
                                <label style="display:block;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:#646970;margin-bottom:6px;">Button / Accent Color</label>
                                <div style="display:flex;align-items:center;gap:8px;">
                                    <input type="color" id="legitx_accent_color" name="accent_color" value="<?php echo esc_attr($t['accent_color']); ?>" style="width:44px;height:34px;padding:2px;" />
                                    <span id="legitx-accent-color-label" style="font-family:monospace;font-size:12px;color:#646970;"><?php echo esc_html($t['accent_color']); ?></span>
                                </div>
                            </div>
                        </div>

                        <div style="display:grid;grid-template-columns:1fr 1fr;gap:20px;margin-bottom:20px;">
                            <div>
                                <label for="legitx_subheader" style="display:block;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:#646970;margin-bottom:6px;">Email Subheader</label>
                                <input type="text" id="legitx_subheader" name="subheader" value="<?php echo esc_attr($t['subheader']); ?>" placeholder="Your store's tagline" style="width:100%;" />
                            </div>
                            <div>
                                <label for="legitx_sender_name" style="display:block;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:#646970;margin-bottom:6px;">Sender Name</label>
                                <input type="text" id="legitx_sender_name" name="sender_name" value="<?php echo esc_attr($sender_name); ?>" style="width:100%;" />
                            </div>
                        </div>

                        <div style="margin-bottom:20px;">
                            <label for="legitx_reply_to_email" style="display:block;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:#646970;margin-bottom:6px;">Reply-To Email</label>
                            <input type="email" id="legitx_reply_to_email" name="reply_to_email" value="<?php echo esc_attr($reply_to); ?>" style="width:100%;max-width:360px;" />
                        </div>

                        <div style="margin-bottom:20px;padding-top:16px;border-top:1px solid #f0f0f1;">
                            <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:6px;">
                                <label for="legitx_initial_subject" style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:#646970;">Subject Line</label>
                                <span style="font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:#a0a5aa;border:1px solid #e2e4e7;border-radius:999px;padding:2px 8px;" title="Splits sends between two subject lines and tracks which performs better — real dispatch-side feature, planned for Pro.">A/B Test Subject — Pro</span>
                            </div>
                            <input type="text" id="legitx_initial_subject" name="initial_subject" value="<?php echo esc_attr($t['initial_subject']); ?>" style="width:100%;" />
                        </div>

                        <div style="margin-bottom:8px;">
                            <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:6px;">
                                <label for="legitx_initial_intro" style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:#646970;">Intro</label>
                                <span style="font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:#a0a5aa;border:1px solid #e2e4e7;border-radius:999px;padding:2px 8px;" title="Rewrites this copy with AI — needs a connected AI provider, planned for Pro.">✨ AI Refine — Pro</span>
                            </div>
                            <textarea id="legitx_initial_intro" name="initial_intro" rows="4" style="width:100%;"><?php echo esc_textarea($t['initial_intro']); ?></textarea>
                        </div>

                        <?php submit_button('Save Changes'); ?>
                    </form>

                    <details style="margin-top:8px;">
                        <summary style="cursor:pointer;font-size:13px;color:#2271b1;">Reminder email</summary>
                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-top:14px;">
                            <?php wp_nonce_field('legitx_save_email_templates'); ?>
                            <input type="hidden" name="action" value="legitx_save_email_templates" />
                            <input type="hidden" name="logo_url" value="<?php echo esc_attr($t['logo_url']); ?>" />
                            <input type="hidden" name="accent_color" value="<?php echo esc_attr($t['accent_color']); ?>" />
                            <input type="hidden" name="subheader" value="<?php echo esc_attr($t['subheader']); ?>" />
                            <input type="hidden" name="header_style" value="<?php echo esc_attr($t['header_style']); ?>" />
                            <input type="hidden" name="initial_subject" value="<?php echo esc_attr($t['initial_subject']); ?>" />
                            <input type="hidden" name="initial_intro" value="<?php echo esc_attr($t['initial_intro']); ?>" />
                            <input type="hidden" name="sender_name" value="<?php echo esc_attr($sender_name); ?>" />
                            <input type="hidden" name="reply_to_email" value="<?php echo esc_attr($reply_to); ?>" />
                            <p><label for="legitx_reminder_subject" style="display:block;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:#646970;margin-bottom:6px;">Reminder subject</label>
                            <input type="text" id="legitx_reminder_subject" name="reminder_subject" value="<?php echo esc_attr($t['reminder_subject']); ?>" style="width:100%;" /></p>
                            <p><label for="legitx_reminder_intro" style="display:block;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:#646970;margin-bottom:6px;">Reminder intro</label>
                            <textarea id="legitx_reminder_intro" name="reminder_intro" rows="3" style="width:100%;"><?php echo esc_textarea($t['reminder_intro']); ?></textarea></p>
                            <?php submit_button('Save Reminder Email', 'secondary'); ?>
                        </form>
                    </details>

                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-top:16px;padding-top:16px;border-top:1px solid #f0f0f1;">
                        <?php wp_nonce_field('legitx_send_template_test'); ?>
                        <input type="hidden" name="action" value="legitx_send_template_test" />
                        <button type="submit" class="button"><?php echo wp_kses(legitx_icon('send', 'w-3.5 h-3.5'), legitx_icon_allowed_html()); ?> Send Test to <?php echo esc_html(wp_get_current_user()->user_email); ?></button>
                        <span style="font-size:12px;color:#8c8f94;margin-left:8px;">Sends the real template above with sample data.</span>
                    </form>
                </div></div>

                <div style="position:sticky;top:32px;">
                    <p style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:#8c8f94;margin:0 0 8px;">Live Preview</p>
                    <div data-slot="card" class="rounded-xl bg-card ring-1 ring-foreground/10 overflow-hidden">
                        <div id="legitx-preview-header" style="padding:24px;text-align:center;<?php echo $t['header_style'] === 'gradient' ? 'background:linear-gradient(135deg,' . esc_attr($t['accent_color']) . ',#111827);' : 'background:#f8fafc;'; ?>">
                            <img id="legitx-preview-logo" src="<?php echo esc_url($t['logo_url']); ?>" style="max-height:40px;max-width:180px;<?php echo $t['logo_url'] ? '' : 'display:none;'; ?>" alt="" />
                            <div id="legitx-preview-subheader" style="font-size:11px;margin-top:8px;color:<?php echo $t['header_style'] === 'gradient' ? 'rgba(255,255,255,.75)' : '#64748b'; ?>;"><?php echo esc_html($t['subheader']); ?></div>
                        </div>
                        <div style="padding:18px;">
                            <p id="legitx-preview-subject" style="margin:0 0 10px;font-weight:700;font-size:14px;color:#111827;"><?php echo esc_html(strtr($t['initial_subject'], ['{{store_name}}' => get_bloginfo('name'), '{{customer_name}}' => 'Jamie', '{{order_number}}' => '1024'])); ?></p>
                            <p style="margin:0 0 8px;font-size:12px;color:#475569;">Hi Jamie,</p>
                            <p id="legitx-preview-intro" style="margin:0 0 14px;font-size:12px;color:#475569;line-height:1.6;"><?php echo esc_html(strtr($t['initial_intro'], ['{{store_name}}' => get_bloginfo('name'), '{{customer_name}}' => 'Jamie'])); ?></p>
                            <p><a id="legitx-preview-button" href="#" onclick="return false;" style="display:inline-block;padding:9px 16px;border-radius:999px;color:#fff;font-size:12px;font-weight:700;text-decoration:none;background:<?php echo esc_attr($t['accent_color']); ?>;">Leave a Review</a></p>
                        </div>
                    </div>
                </div>
            </div>
            </div>
            </div>


            <?php
        }
    }
}

new Legitx_Email_Templates();
