<?php
/**
 * Full native replacement for the Dashboard page. Same reasoning as
 * class-legitx-requests-native-page.php: no source exists anywhere in
 * this repo for what's actually compiled into the WordPress bundle, so
 * this is built from real data this plugin already has, using classes
 * confirmed against the compiled bundle's own CSS and the real header
 * markup the user provided directly from their browser's inspector.
 *
 * Two sections from the reference mockup were deliberately left out
 * rather than faked: the "Insight Summary" AI marketing card and the
 * "Setup checklist" progress list. Neither has real data behind it in
 * this plugin, and inventing numbers for them would be exactly the kind
 * of fake control this whole rebuild exists to get away from.
 */

if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/class-legitx-admin-review-stats.php';

require_once __DIR__ . '/class-legitx-view-input.php';
require_once __DIR__ . '/class-legitx-table-schema.php';
require_once __DIR__ . '/class-legitx-admin-request-stats.php';

if (!class_exists('Legitx_Dashboard_Native_Page')) {
    class Legitx_Dashboard_Native_Page {
        const PAGE_SLUG = 'legitx-reviews';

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

        // ---- data ---------------------------------------------------------

        private function review_counts() {
            $stats = Legitx_Admin_Review_Stats::counts();
            $ratings = Legitx_Admin_Review_Stats::ratings();
            $total = $stats['approved'];
            return [
                'total' => $total,
                'pending' => $stats['pending'],
                'avg_rating' => $ratings['average'],
                'with_photos_pct' => $total ? round($stats['approved_photos'] * 100 / $total) : 0,
                'verified_pct' => $total ? round($stats['approved_verified'] * 100 / $total) : 0,
            ];
        }

        private function rating_breakdown() {
            return Legitx_Admin_Review_Stats::ratings()['breakdown'];
        }

        private function rewards_sent_count() {
            global $wpdb;
            $events = $wpdb->prefix . 'legitx_review_events';
            if (!Legitx_Table_Schema::exists($events)) return 0;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Indexed custom event count; uncached reward count reflects current event writes and privacy retention.
            return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE event_type = %s", $events, 'reward_issued'));
        }

        private function requests_weekly() {
            global $wpdb;
            $table = $wpdb->prefix . 'legitx_review_requests';
            if (!Legitx_Table_Schema::exists($table)) {
                return ['weeks' => [], 'sent' => 0, 'failed' => 0, 'scheduled' => 0];
            }
            $counts = Legitx_Admin_Request_Stats::read($table);
            return ['weeks' => Legitx_Admin_Request_Stats::weekly(), 'sent' => $counts['sent'], 'failed' => $counts['failed'], 'scheduled' => $counts['scheduled']];
        }

        private function system_health() {
            $smtp = class_exists('Legitx_SMTP') ? Legitx_SMTP::get_settings() : ['enabled' => false];
            global $wpdb;
            $requests_table = $wpdb->prefix . 'legitx_review_requests';
            $tables_exist = Legitx_Table_Schema::exists($requests_table);
            $legitx_settings = get_option('legitx_settings', []);
            $automation_on = !empty($legitx_settings['reviewRequestAutomationEnabled']);
            return [
                'requests_active' => $tables_exist && $automation_on,
                'smtp_active' => !empty($smtp['enabled']),
                'schema_active' => class_exists('Legitx_Basic_Schema_Compat'),
            ];
        }

        // ---- render ---------------------------------------------------------

        public function render($current_page = '') {
            if (!is_admin() || !current_user_can('manage_options')) return;
            if (!$this->is_this_page($current_page)) return;

            legitx_native_header('Overview', 'Review health, exceptions, and the next actions that need attention');

            $reviews = $this->review_counts();
            $breakdown = $this->rating_breakdown();
            $rewards_sent = $this->rewards_sent_count();
            $requests = $this->requests_weekly();
            $health = $this->system_health();
            $shortcode_registered = shortcode_exists('legitx_reviews') || shortcode_exists('legitx_reviews');

            echo '<div class="legitx-canvas flex flex-col gap-5">';

            // Connection status
            echo '<div data-slot="card" class="rounded-xl border border-dashed border-green-200 bg-green-50/50 mb-6"><div class="p-4 flex flex-col md:flex-row items-center justify-between gap-4">';
            echo '<div class="flex items-center gap-4">';
            echo '<div class="w-10 h-10 rounded-full bg-green-100 flex items-center justify-center text-green-600 shrink-0">' . wp_kses(legitx_icon('check', 'w-5 h-5'), legitx_icon_allowed_html()) . '</div>';
            echo '<div><div class="text-sm font-bold text-green-900 mb-0.5">LegitX Reviews is connected</div><p class="text-[10px] text-green-600 font-medium italic">Running directly on your store server.</p></div>';
            echo '</div>';
            echo '<div class="bg-white/80 px-3 py-1.5 rounded-lg border border-green-200 text-center">';
            echo '<div class="text-[9px] font-bold text-green-800 uppercase">Shortcode ' . ($shortcode_registered ? 'Active' : 'Not Found') . '</div>';
            echo '<code class="text-xs font-mono font-bold text-green-600">[legitx_reviews]</code>';
            echo '</div></div></div>';

            // Metric cards
            echo '<div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-5 mb-6">';
            $this->metric_card('star', 'blue', 'Total Reviews', (string) $reviews['total'], $reviews['verified_pct'] . '% verified purchases');
            $this->metric_card('trending-up', 'green', 'Avg. Rating', $reviews['avg_rating'] > 0 ? number_format($reviews['avg_rating'], 1) : '—', $reviews['with_photos_pct'] . '% include photos');
            $this->metric_card('mail', 'amber', 'Rewards Sent', (string) $rewards_sent, 'Approval gated');
            $conversion = legitx_request_conversion_stats();
            $review_rate = $conversion['rate'] === null ? '—' : $conversion['rate'] . '%';
            $this->metric_card('percent', 'purple', 'Review Rate', $review_rate, 'Sent requests with a linked review');
            echo '</div>';

            echo '<div class="grid grid-cols-1 lg:grid-cols-3 gap-4 mb-6">';

            // Requests this month
            echo '<div data-slot="card" class="rounded-xl bg-card ring-1 ring-foreground/10 py-4 lg:col-span-2"><div class="px-4">';
            echo '<h3 class="text-sm font-bold mb-3">Requests, last 7 weeks</h3>';
            echo '<div class="rounded-xl border border-slate-100 bg-slate-50/40 px-4 pt-4 pb-3 flex items-end gap-3" style="height:200px;">';
            $max = max(1, max(array_column($requests['weeks'], 'count')));
            foreach ($requests['weeks'] as $i => $week) {
                $is_last = $i === count($requests['weeks']) - 1;
                $height = $week['count'] > 0 ? max(6, round(($week['count'] / $max) * 100)) : 4;
                echo '<div class="flex-1 h-full flex flex-col justify-end gap-2 min-w-0">';
                echo '<div class="relative flex-1 flex items-end justify-center"><div class="w-full rounded-t-md ' . ($is_last ? 'bg-blue-600' : 'bg-blue-100') . '" style="max-width:44px;height:' . esc_attr($height) . '%;"></div></div>';
                echo '<div class="text-[9px] text-slate-400 font-semibold text-center truncate">' . esc_html($week['label']) . '</div>';
                echo '</div>';
            }
            echo '</div>';
            echo '<div class="grid grid-cols-3 gap-2 mt-4">';
            $this->stat_tile((string) $requests['sent'], 'Sent', 'text-green-600');
            $this->stat_tile((string) $requests['failed'], 'Failed', 'text-amber-600');
            $this->stat_tile((string) $requests['scheduled'], 'Scheduled', 'text-slate-500');
            echo '</div>';
            echo '</div></div>';

            // Rating breakdown
            echo '<div data-slot="card" class="rounded-xl bg-card ring-1 ring-foreground/10 py-4"><div class="px-4">';
            echo '<h3 class="text-sm font-bold mb-3">Rating breakdown</h3>';
            foreach ([5, 4, 3, 2, 1] as $star) {
                $pct = $breakdown[$star];
                $color = $star >= 4 ? 'bg-blue-600' : ($star === 3 ? 'bg-blue-300' : 'bg-red-400');
                echo '<div class="flex items-center gap-3 mb-2">';
                echo '<span class="text-xs font-semibold text-slate-500" style="width:44px;">' . esc_html($star) . ' star</span>';
                echo '<div class="flex-1 h-2 bg-slate-100 rounded-full overflow-hidden"><div class="h-full rounded-full ' . esc_attr($color) . '" style="width:' . esc_attr($pct) . '%;"></div></div>';
                echo '<span class="text-xs font-bold text-slate-700" style="width:32px;text-align:right;">' . esc_html($pct) . '%</span>';
                echo '</div>';
            }
            echo '</div></div>';

            echo '</div>'; // end 3-col grid

            echo '<div class="grid grid-cols-1 md:grid-cols-2 gap-4">';

            // System health
            echo '<div data-slot="card" class="rounded-xl bg-card ring-1 ring-foreground/10 py-4"><div class="px-4">';
            echo '<div class="flex items-center justify-between mb-3"><h3 class="text-sm font-bold">System health</h3>';
            $all_good = $health['requests_active'] && $health['schema_active'];
            echo '<span class="text-[10px] font-bold px-2 py-0.5 rounded-full ' . ($all_good ? 'bg-green-50 text-green-700' : 'bg-amber-50 text-amber-700') . '">' . ($all_good ? 'All good' : 'Needs attention') . '</span></div>';
            $this->health_row('Review requests', $health['requests_active'] ? 'Active' : 'Inactive', $health['requests_active']);
            $this->health_row('Email delivery', $health['smtp_active'] ? 'SMTP' : 'Default', true);
            $this->health_row('Schema markup', $health['schema_active'] ? 'Active' : 'Inactive', $health['schema_active']);
            echo '</div></div>';

            // Action items
            echo '<div data-slot="card" class="rounded-xl bg-card ring-1 ring-foreground/10 py-4"><div class="px-4">';
            echo '<h3 class="text-sm font-bold mb-3">Action items</h3>';
            $has_items = false;
            if ($reviews['pending'] > 0) {
                $has_items = true;
                $this->action_item('alert', 'amber', $reviews['pending'] . ' review' . ($reviews['pending'] === 1 ? '' : 's') . ' need moderation', 'Awaiting approval', admin_url('admin.php?page=legitx-reviews-reviews'));
            }
            if (!$health['smtp_active']) {
                $has_items = true;
                $this->action_item('mail', 'slate', 'Consider configuring SMTP', 'Improves deliverability', admin_url('admin.php?page=legitx-reviews-settings'));
            }
            if (!$has_items) {
                echo '<p class="text-xs text-slate-400 italic">Nothing needs attention right now.</p>';
            }
            echo '</div></div>';

            echo '</div>'; // end 2-col grid
            echo '</div>'; // end page wrap
        }

        private function metric_card($icon, $color, $label, $value, $note) {
            $colors = [
                'blue' => ['bg-blue-50', 'text-blue-600', 'bg-blue-600'],
                'green' => ['bg-green-50', 'text-green-600', 'bg-green-500'],
                'amber' => ['bg-amber-50', 'text-amber-600', 'bg-amber-500'],
                'purple' => ['bg-purple-50', 'text-purple-600', 'bg-violet-500'],
            ];
            [$bg, $text, $bar] = $colors[$color] ?? $colors['blue'];
            echo '<div data-slot="card" class="relative overflow-hidden rounded-xl bg-card ring-1 ring-foreground/10 py-4">';
            echo '<div class="absolute top-0 left-0 right-0 h-0.5 ' . esc_attr($bar) . '"></div>';
            echo '<div class="pt-5 pb-4 px-5">';
            echo '<div class="w-9 h-9 rounded-lg flex items-center justify-center mb-3 ' . esc_attr($bg) . ' ' . esc_attr($text) . '">' . wp_kses(legitx_icon($icon, 'w-4 h-4'), legitx_icon_allowed_html()) . '</div>';
            echo '<div class="text-[10.5px] font-semibold tracking-wider text-slate-400 uppercase mb-1">' . esc_html($label) . '</div>';
            echo '<div class="text-3xl font-bold text-slate-900 tracking-tight mb-2">' . esc_html($value) . '</div>';
            echo '<div class="text-[11.5px] font-semibold text-slate-400">' . esc_html($note) . '</div>';
            echo '</div></div>';
        }

        private function stat_tile($value, $label, $color_class) {
            echo '<div class="bg-slate-50 border border-slate-100 rounded-lg text-center" style="padding:10px;">';
            echo '<div class="text-lg font-bold tracking-tight mb-0.5 ' . esc_attr($color_class) . '">' . esc_html($value) . '</div>';
            echo '<div class="text-[9px] font-bold text-slate-400 uppercase tracking-wide">' . esc_html($label) . '</div>';
            echo '</div>';
        }

        private function health_row($label, $status_text, $ok) {
            echo '<div class="border-b border-slate-50 pb-2.5 mb-2.5" style="last-child:border-0;">';
            echo '<div class="flex items-center justify-between mb-0.5"><span class="text-xs font-semibold text-slate-700">' . esc_html($label) . '</span>';
            echo '<span class="text-[9px] font-bold px-1.5 py-0.5 rounded-full ' . ($ok ? 'bg-slate-100 text-slate-600' : 'bg-amber-100 text-amber-700') . '">' . esc_html($status_text) . '</span></div>';
            echo '</div>';
        }

        private function action_item($icon, $color, $title, $desc, $url) {
            $colors = ['amber' => 'text-amber-500', 'slate' => 'text-slate-400'];
            echo '<a href="' . esc_url($url) . '" class="flex items-center gap-3 rounded-lg" style="padding:8px;text-decoration:none;">';
            echo '<div class="w-8 h-8 rounded-lg flex items-center justify-center shrink-0 border border-slate-100 bg-white shadow-sm ' . esc_attr($colors[$color] ?? 'text-slate-400') . '">' . wp_kses(legitx_icon($icon, 'w-4 h-4'), legitx_icon_allowed_html()) . '</div>';
            echo '<div class="flex-1 min-w-0"><div class="text-xs font-bold text-slate-800 truncate">' . esc_html($title) . '</div><div class="text-[10.5px] text-slate-400">' . esc_html($desc) . '</div></div>';
            echo '</a>';
        }
    }
}

new Legitx_Dashboard_Native_Page();

