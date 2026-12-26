<?php
/**
 * Full native replacement for the Insights page, matching the locked-in
 * admin design system. All figures come from real queries against
 * wp_comments (reviews) and legitx_review_requests — same tables the
 * Dashboard and Requests native pages already query — no mock data.
 */

if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/class-legitx-admin-review-stats.php';

require_once __DIR__ . '/class-legitx-view-input.php';

if (!class_exists('Legitx_Insights_Native_Page')) {
    class Legitx_Insights_Native_Page {
        const PAGE_SLUG = 'legitx-reviews-insights';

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

        // ---- data -------------------------------------------------------------

        private function reviews_weekly() {
            return Legitx_Admin_Review_Stats::weekly();
        }

        private function funnel() {
            return legitx_request_conversion_stats();
        }

        private function top_products($limit = 8) {
            $rows = Legitx_Admin_Review_Stats::top_products($limit);

            $products = [];
            foreach ((array) $rows as $row) {
                $product_id = (int) $row->product_id;
                $product = function_exists('wc_get_product') ? wc_get_product($product_id) : null;
                $products[] = [
                    'product_id' => $product_id,
                    'name' => $product ? $product->get_name() : get_the_title($product_id),
                    'review_count' => (int) $row->review_count,
                    'avg_rating' => round((float) $row->avg_rating, 1),
                    'edit_url' => get_edit_post_link($product_id, ''),
                ];
            }
            return $products;
        }

        private function verified_pct() {
            $stats = Legitx_Admin_Review_Stats::counts();
            return $stats['total'] ? round($stats['verified'] * 100 / $stats['total']) : 0;
        }

        // ---- render helpers -----------------------------------------------

        private function stat_tile($value, $label, $color = '#0f172a') {
            echo '<div style="text-align:center;padding:10px 6px;">';
            echo '<div style="font-size:20px;font-weight:800;color:' . esc_attr($color) . ';line-height:1.1;">' . esc_html((string) $value) . '</div>';
            echo '<div style="font-size:10px;font-weight:600;color:#94a3b8;text-transform:uppercase;letter-spacing:.04em;margin-top:2px;">' . esc_html($label) . '</div>';
            echo '</div>';
        }

        // ---- render ---------------------------------------------------------

        public function render($current_page = '') {
            if (!is_admin() || !current_user_can('manage_options')) return;
            if (!$this->is_this_page($current_page)) return;

            legitx_native_header('Insights', 'Review trends and product performance');

            $weeks = $this->reviews_weekly();
            $funnel = $this->funnel();
            $top_products = $this->top_products();
            $verified_pct = $this->verified_pct();

            echo '<div class="legitx-canvas flex flex-col gap-5">';

            legitx_native_section_title('Request Funnel');
            echo '<div data-slot="card" class="rounded-xl bg-card ring-1 ring-foreground/10 py-4"><div class="px-6">';
            echo '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(120px,1fr));gap:14px;">';
            $this->stat_tile($funnel['sent'], 'Requests Sent', '#1d4ed8');
            $this->stat_tile($funnel['converted'], 'Requests with a Review', '#15803d');
            $this->stat_tile($funnel['rate'] === null ? '—' : $funnel['rate'] . '%', 'Conversion Rate', '#7c3aed');
            $this->stat_tile($verified_pct . '%', 'Verified Purchases', '#b45309');
            echo '</div></div></div>';

            legitx_native_section_title('Reviews, Last 8 Weeks');
            echo '<div data-slot="card" class="rounded-xl bg-card ring-1 ring-foreground/10 py-4"><div class="px-6">';
            echo '<div class="rounded-xl border border-slate-100 bg-slate-50/40 px-4 pt-4 pb-3 flex items-end gap-3" style="height:200px;">';
            $max = max(1, max(array_column($weeks, 'count')));
            foreach ($weeks as $i => $week) {
                $is_last = $i === count($weeks) - 1;
                $height = $week['count'] > 0 ? max(6, round(($week['count'] / $max) * 100)) : 4;
                echo '<div class="flex-1 h-full flex flex-col justify-end gap-2 min-w-0">';
                echo '<div class="relative flex-1 flex items-end justify-center"><div class="w-full rounded-t-md ' . ($is_last ? 'bg-blue-600' : 'bg-blue-100') . '" style="max-width:44px;height:' . esc_attr($height) . '%;"></div></div>';
                echo '<div class="text-[9px] text-slate-400 font-semibold text-center truncate">' . esc_html($week['label']) . '</div>';
                echo '</div>';
            }
            echo '</div>';
            echo '</div></div>';

            legitx_native_section_title('Top Reviewed Products');
            echo '<div data-slot="card" class="rounded-xl bg-card ring-1 ring-foreground/10 py-4"><div class="px-6">';
            if (empty($top_products)) {
                echo '<p style="margin:0;padding:12px 0;text-align:center;font-size:13px;color:#94a3b8;">No approved reviews yet.</p>';
            } else {
                echo '<div style="overflow-x:auto;"><table class="widefat" style="border:none;">';
                echo '<thead><tr style="text-align:left;">';
                foreach (['Product', 'Reviews', 'Avg. Rating'] as $col) {
                    echo '<th style="font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:#94a3b8;border:none;padding:8px 10px 8px 0;">' . esc_html($col) . '</th>';
                }
                echo '</tr></thead><tbody>';
                foreach ($top_products as $product) {
                    echo '<tr style="border-top:1px solid #f1f5f9;">';
                    echo '<td style="padding:10px 10px 10px 0;font-weight:700;color:#1e293b;">' . ($product['edit_url'] ? '<a href="' . esc_url($product['edit_url']) . '">' . esc_html($product['name']) . '</a>' : esc_html($product['name'])) . '</td>';
                    echo '<td style="padding:10px;color:#64748b;">' . esc_html((string) $product['review_count']) . '</td>';
                    echo '<td style="padding:10px;color:#f59e0b;font-weight:700;">' . esc_html((string) $product['avg_rating']) . ' ★</td>';
                    echo '</tr>';
                }
                echo '</tbody></table></div>';
            }
            echo '</div></div>';

            echo '</div>'; // end canvas
        }
    }
}

new Legitx_Insights_Native_Page();

