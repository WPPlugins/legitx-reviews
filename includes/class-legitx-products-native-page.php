<?php
/**
 * Full native replacement for the Products page, matching the locked-in
 * admin design system. Shows real review counts/ratings per WooCommerce
 * product and lets each one be toggled in/out of
 * legitx_settings['excludedProductIds'] — the exact same field
 * the Requests page's "Excluded Product IDs" text input already reads
 * and writes (see class-legitx-requests-native-page.php), just exposed
 * per-product here instead of as a raw comma list.
 */

if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/class-legitx-view-input.php';

if (!class_exists('Legitx_Products_Native_Page')) {
    class Legitx_Products_Native_Page {
        const PAGE_SLUG = 'legitx-reviews-products';
        const PER_PAGE = 20;

        public function __construct() {
            add_filter('legitx_native_page_replaces_root', [$this, 'replace_root'], 10, 2);
            add_action('legitx_admin_tab_content', [$this, 'render'], 10);
            add_action('admin_post_legitx_toggle_product_excluded', [$this, 'handle_toggle_excluded']);
        }

        public function replace_root($replaces, $current_page) {
            return $current_page === self::PAGE_SLUG ? true : $replaces;
        }

        private function is_this_page($current_page) {
            $page = $current_page ?: (Legitx_View_Input::key('page'));
            return $page === self::PAGE_SLUG;
        }

        // ---- excluded-product handling ---------------------------------------

        private function excluded_ids() {
            $settings = get_option('legitx_settings', []);
            if (!is_array($settings)) $settings = [];
            return array_filter(array_map('absint', preg_split('/[\s,]+/', (string) ($settings['excludedProductIds'] ?? ''))));
        }

        public function handle_toggle_excluded() {
            if (!current_user_can('manage_options')) wp_die('Insufficient permissions.');
            check_admin_referer('legitx_toggle_product_excluded');

            $product_id = absint($_POST['product_id'] ?? 0);
            $settings = get_option('legitx_settings', []);
            if (!is_array($settings)) $settings = [];
            $ids = $this->excluded_ids();

            if (in_array($product_id, $ids, true)) {
                $ids = array_diff($ids, [$product_id]);
            } else {
                $ids[] = $product_id;
            }

            $settings['excludedProductIds'] = implode(',', array_unique($ids));
            update_option('legitx_settings', $settings);

            $redirect = wp_get_referer() ?: admin_url('admin.php?page=' . self::PAGE_SLUG);
            wp_safe_redirect($redirect);
            exit;
        }

        // ---- data -------------------------------------------------------------

        private function products($paged, $search) {
            $args = [
                'status' => 'publish',
                'limit' => self::PER_PAGE,
                'page' => $paged,
                'orderby' => 'title',
                'order' => 'ASC',
            ];
            if ($search !== '') $args['s'] = $search;

            if (!function_exists('wc_get_products')) return ['products' => [], 'total' => 0];

            $query = new WC_Product_Query(array_merge($args, ['paginate' => true, 'return' => 'objects']));
            $result = $query->get_products();
            return ['products' => $result->products, 'total' => $result->total];
        }

        private function review_stats($product) {
            return [
                'count' => (int) $product->get_review_count(),
                'avg' => round((float) $product->get_average_rating(), 1),
            ];
        }

        // ---- render ---------------------------------------------------------

        public function render($current_page = '') {
            if (!is_admin() || !current_user_can('manage_options')) return;
            if (!$this->is_this_page($current_page)) return;

            legitx_native_header('Products', 'Per-product review stats and request eligibility');

            $paged = max(1, Legitx_View_Input::integer('legitx_products_page', 1));
            $search = Legitx_View_Input::text('legitx_products_search');
            $data = $this->products($paged, $search);
            $excluded_ids = $this->excluded_ids();

            echo '<div class="legitx-canvas flex flex-col gap-5">';

            legitx_native_section_title('All Products');
            echo '<div data-slot="card" class="flex flex-col gap-4 rounded-xl bg-card py-4 text-sm text-card-foreground ring-1 ring-foreground/10"><div class="px-6">';

            echo '<form method="get" style="display:flex;align-items:center;gap:8px;margin-bottom:14px;">';
            echo '<input type="hidden" name="page" value="' . esc_attr(self::PAGE_SLUG) . '" />';
            echo '<div style="position:relative;">' . wp_kses(legitx_icon('search', 'w-3.5 h-3.5'), legitx_icon_allowed_html()) . '<input type="text" name="legitx_products_search" value="' . esc_attr($search) . '" placeholder="Search products..." style="border-radius:8px;border-color:#e2e8f0;font-size:12px;padding:6px 10px 6px 26px;min-width:240px;" /></div>';
            echo '<button type="submit" class="button button-secondary">Search</button>';
            echo '</form>';

            if (!function_exists('wc_get_products')) {
                echo '<p style="margin:0;padding:24px 0;text-align:center;font-size:13px;color:#94a3b8;">WooCommerce is not active.</p>';
            } elseif (empty($data['products'])) {
                echo '<p style="margin:0;padding:24px 0;text-align:center;font-size:13px;color:#94a3b8;">No products found.</p>';
            } else {
                echo '<div style="overflow-x:auto;"><table class="widefat" style="border:none;">';
                echo '<thead><tr style="text-align:left;">';
                foreach (['Product', 'SKU', 'Reviews', 'Avg. Rating', 'Requests'] as $col) {
                    echo '<th style="font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:#94a3b8;border:none;padding:8px 10px 8px 0;">' . esc_html($col) . '</th>';
                }
                echo '</tr></thead><tbody>';

                foreach ($data['products'] as $product) {
                    $product_id = $product->get_id();
                    $stats = $this->review_stats($product);
                    $is_excluded = in_array($product_id, $excluded_ids, true);

                    echo '<tr style="border-top:1px solid #f1f5f9;">';
                    echo '<td style="padding:10px 10px 10px 0;"><a href="' . esc_url(get_edit_post_link($product_id, '')) . '" style="font-weight:700;color:#1e293b;">' . esc_html($product->get_name()) . '</a></td>';
                    echo '<td style="padding:10px;color:#94a3b8;font-size:12px;">' . esc_html($product->get_sku() ?: '—') . '</td>';
                    echo '<td style="padding:10px;color:#64748b;">' . esc_html((string) $stats['count']) . '</td>';
                    echo '<td style="padding:10px;color:#f59e0b;font-weight:700;">' . ($stats['avg'] > 0 ? esc_html((string) $stats['avg']) . ' ★' : '—') . '</td>';
                    echo '<td style="padding:10px;">';
                    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline;">';
                    wp_nonce_field('legitx_toggle_product_excluded');
                    echo '<input type="hidden" name="action" value="legitx_toggle_product_excluded" />';
                    echo '<input type="hidden" name="product_id" value="' . absint($product_id) . '" />';
                    echo '<button type="submit" style="font-size:10px;font-weight:700;padding:3px 10px;border-radius:999px;border:none;cursor:pointer;' . ($is_excluded ? 'background:#fef2f2;color:#b91c1c;' : 'background:#f0fdf4;color:#15803d;') . '">' . ($is_excluded ? 'Excluded' : 'Eligible') . '</button>';
                    echo '</form>';
                    echo '</td>';
                    echo '</tr>';
                }

                echo '</tbody></table></div>';

                $total_pages = (int) ceil($data['total'] / self::PER_PAGE);
                if ($total_pages > 1) {
                    echo '<div style="display:flex;align-items:center;justify-content:space-between;margin-top:12px;">';
                    echo '<p style="margin:0;font-size:12px;color:#94a3b8;">Page ' . esc_html((string) $paged) . ' of ' . esc_html((string) $total_pages) . ' (' . esc_html((string) $data['total']) . ' products)</p>';
                    echo '<div style="display:flex;gap:6px;">';
                    if ($paged > 1) {
                        echo '<a class="button button-secondary" href="' . esc_url(add_query_arg('legitx_products_page', $paged - 1)) . '">Previous</a>';
                    }
                    if ($paged < $total_pages) {
                        echo '<a class="button button-secondary" href="' . esc_url(add_query_arg('legitx_products_page', $paged + 1)) . '">Next</a>';
                    }
                    echo '</div></div>';
                }
            }

            echo '</div></div>';

            echo '</div>'; // end canvas
        }
    }
}

new Legitx_Products_Native_Page();
