<?php
/**
 * Full native replacement for the Automations page, matching the locked-in
 * admin design system. This is a single overview of every automation the
 * plugin runs — review request sending, reminders, and reward delivery —
 * each of which already has its own real, editable settings surface
 * (Requests page, Rewards page). Rather than duplicate those editable
 * controls in a second place (two sources of truth for the same option),
 * this page reads the same real option data and links out to the page
 * that owns each setting.
 */

if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/class-legitx-view-input.php';

if (!class_exists('Legitx_Automations_Native_Page')) {
    class Legitx_Automations_Native_Page {
        const PAGE_SLUG = 'legitx-reviews-automations';

        public function __construct() {
            add_filter('legitx_native_page_replaces_root', [$this, 'replace_root'], 10, 2);
            add_action('legitx_admin_tab_content', [$this, 'render'], 10);
        }

        public function replace_root($replaces, $current_page) {
            return $current_page === self::PAGE_SLUG ? true : $replaces;
        }

        private function is_this_page($current_page) {
            $page = $current_page ?: (Legitx_View_Input::key('page'));
            return $page === self::PAGE_SLUG;
        }

        private function automations() {
            $legitx_settings = get_option('legitx_settings', []);
            if (!is_array($legitx_settings)) $legitx_settings = [];
            $rewards_settings = get_option('legitx_review_rewards', []);
            if (!is_array($rewards_settings)) $rewards_settings = [];

            $delay_days = max(0, absint($legitx_settings['reviewRequestDelayDays'] ?? 7));
            $reminder_delay_days = class_exists('Legitx_Request_Reminder_Foundation')
                ? Legitx_Request_Reminder_Foundation::reminder_delay_days()
                : max(0, absint($legitx_settings['reviewReminderDelayDays'] ?? 3));

            return [
                [
                    'icon' => 'send',
                    'title' => 'Review Request Emails',
                    'description' => 'Sends a review request ' . $delay_days . ' day' . ($delay_days === 1 ? '' : 's') . ' after an order reaches "' . ucfirst(sanitize_key($legitx_settings['reviewRequestTriggerStatus'] ?? 'completed')) . '".',
                    'active' => !empty($legitx_settings['reviewRequestAutomationEnabled']),
                    'manage_url' => admin_url('admin.php?page=legitx-reviews-requests'),
                ],
                [
                    'icon' => 'bell',
                    'title' => 'Review Reminder Emails',
                    'description' => 'Sends one follow-up reminder ' . $reminder_delay_days . ' day' . ($reminder_delay_days === 1 ? '' : 's') . ' after the initial request if no review was left.',
                    'active' => !empty($legitx_settings['reviewRequestReminderEnabled']),
                    'manage_url' => admin_url('admin.php?page=legitx-reviews-requests'),
                ],
                [
                    'icon' => 'mail',
                    'title' => 'Reward Delivery',
                    'description' => 'Issues a real WooCommerce coupon automatically once a review is approved.',
                    'active' => !empty($rewards_settings['enabled']),
                    'manage_url' => admin_url('admin.php?page=legitx-reviews-rewards'),
                ],
            ];
        }

        // ---- render ---------------------------------------------------------

        public function render($current_page = '') {
            if (!is_admin() || !current_user_can('manage_options')) return;
            if (!$this->is_this_page($current_page)) return;

            legitx_native_header('Automations', 'Every automated email and reward this plugin runs');

            $automations = $this->automations();
            $active_count = count(array_filter($automations, function($a) { return $a['active']; }));

            echo '<div class="legitx-canvas flex flex-col gap-5">';

            legitx_native_section_title('Automation Overview');
            echo '<div data-slot="card" class="rounded-xl bg-card ring-1 ring-foreground/10 py-4"><div class="px-6">';
            echo '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(100px,1fr));gap:8px;">';
            echo '<div style="text-align:center;padding:10px 6px;"><div style="font-size:20px;font-weight:800;color:#0f172a;line-height:1.1;">' . count($automations) . '</div><div style="font-size:10px;font-weight:600;color:#94a3b8;text-transform:uppercase;letter-spacing:.04em;margin-top:2px;">Total</div></div>';
            echo '<div style="text-align:center;padding:10px 6px;"><div style="font-size:20px;font-weight:800;color:#15803d;line-height:1.1;">' . esc_html((string) $active_count) . '</div><div style="font-size:10px;font-weight:600;color:#94a3b8;text-transform:uppercase;letter-spacing:.04em;margin-top:2px;">Active</div></div>';
            echo '<div style="text-align:center;padding:10px 6px;"><div style="font-size:20px;font-weight:800;color:#94a3b8;line-height:1.1;">' . (count($automations) - $active_count) . '</div><div style="font-size:10px;font-weight:600;color:#94a3b8;text-transform:uppercase;letter-spacing:.04em;margin-top:2px;">Inactive</div></div>';
            echo '</div></div></div>';

            legitx_native_section_title('Automations');
            foreach ($automations as $automation) {
                echo '<div data-slot="card" class="rounded-xl bg-card ring-1 ring-foreground/10 py-4"><div class="px-6">';
                echo '<div style="display:flex;align-items:center;justify-content:space-between;gap:14px;flex-wrap:wrap;">';
                echo '<div style="display:flex;align-items:center;gap:12px;min-width:0;">';
                echo '<div style="width:36px;height:36px;border-radius:10px;background:' . ($automation['active'] ? '#eff6ff' : '#f8fafc') . ';color:' . ($automation['active'] ? '#1d4ed8' : '#94a3b8') . ';display:flex;align-items:center;justify-content:center;flex-shrink:0;">' . wp_kses(legitx_icon($automation['icon'], 'w-4 h-4'), legitx_icon_allowed_html()) . '</div>';
                echo '<div style="min-width:0;"><div class="text-sm font-bold text-slate-900">' . esc_html($automation['title']) . '</div><p style="margin:2px 0 0;font-size:11px;color:#94a3b8;">' . esc_html($automation['description']) . '</p></div>';
                echo '</div>';
                echo '<div style="display:flex;align-items:center;gap:10px;flex-shrink:0;">';
                echo '<span style="font-size:10px;font-weight:700;padding:3px 10px;border-radius:999px;' . ($automation['active'] ? 'background:#f0fdf4;color:#15803d;' : 'background:#f8fafc;color:#94a3b8;') . '">' . ($automation['active'] ? 'Active' : 'Inactive') . '</span>';
                echo '<a href="' . esc_url($automation['manage_url']) . '" style="font-size:11px;font-weight:700;color:#1d4ed8;text-decoration:none;">Manage →</a>';
                echo '</div>';
                echo '</div>';
                echo '</div></div>';
            }

            echo '</div>'; // end canvas
        }
    }
}

new Legitx_Automations_Native_Page();
