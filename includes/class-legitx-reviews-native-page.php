<?php
/**
 * Full native replacement for the Reviews page, matching the locked-in
 * admin design system (legitx-canvas, native header, white-bar section
 * titles, data-slot="card" panels). Reads/writes the same wp_comments
 * data (comment_type = 'review') and meta keys the REST endpoints in
 * class-legitx-native-review-core.php already use, so moderation here
 * stays in sync with anything that reads reviews via /legitx/v1 or
 * /legitx/v1.
 */

if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/class-legitx-event-store.php';

require_once __DIR__ . '/class-legitx-admin-review-stats.php';

require_once __DIR__ . '/class-legitx-view-input.php';
require_once __DIR__ . '/class-legitx-table-schema.php';

if (!class_exists('Legitx_Reviews_Native_Page')) {
    class Legitx_Reviews_Native_Page {
        const PAGE_SLUG = 'legitx-reviews-reviews';

        public function __construct() {
            add_filter('legitx_native_page_replaces_root', [$this, 'replace_root'], 10, 2);
            add_action('legitx_admin_tab_content', [$this, 'render'], 10);
            add_action('admin_post_legitx_review_moderate', [$this, 'handle_moderate']);
        }

        public function replace_root($replaces, $current_page) {
            return $current_page === self::PAGE_SLUG ? true : $replaces;
        }

        private function is_this_page($current_page) {
            $page = $current_page ?: (Legitx_View_Input::key('page'));
            return $page === self::PAGE_SLUG;
        }

        // ---- moderation -----------------------------------------------------

        public function handle_moderate() {
            if (!current_user_can('manage_options') || !current_user_can('moderate_comments')) wp_die('Insufficient permissions.');
            check_admin_referer('legitx_review_moderate');

            $comment_id = absint($_POST['comment_id'] ?? 0);
            $action = sanitize_key($_POST['moderate_action'] ?? '');
            $comment = $comment_id ? get_comment($comment_id) : null;
            $redirect = wp_get_referer() ?: admin_url('admin.php?page=' . self::PAGE_SLUG);

            if ($comment && $comment->comment_type === 'review' && get_post_type((int) $comment->comment_post_ID) === 'product') {
                $product_id = (int) $comment->comment_post_ID;

                if ($action === 'approve') {
                    wp_update_comment(wp_slash(['comment_ID' => $comment_id, 'comment_approved' => '1']));
                    update_comment_meta($comment_id, '_legitx_review_status', 'approved');
                    $this->log_event('review_approved', $comment_id);
                } elseif ($action === 'reject') {
                    wp_update_comment(wp_slash(['comment_ID' => $comment_id, 'comment_approved' => '0']));
                    update_comment_meta($comment_id, '_legitx_review_status', 'rejected');
                    $this->log_event('review_rejected', $comment_id);
                } elseif ($action === 'remove_photo') {
                    $photo_id = isset($_POST['photo_id']) && is_scalar($_POST['photo_id']) ? absint($_POST['photo_id']) : 0;
                    $ids = get_comment_meta($comment_id, '_legitx_review_photo_ids', true);
                    if ($photo_id && is_array($ids) && in_array($photo_id, array_map('absint', $ids), true)) {
                        $ids = array_values(array_filter(array_map('absint', $ids), static function($id) use ($photo_id) { return $id !== $photo_id; }));
                        update_comment_meta($comment_id, '_legitx_review_photo_ids', $ids);
                        $this->log_event('review_photo_removed', $comment_id, ['attachment_id' => $photo_id]);
                    }
                } elseif ($action === 'delete') {
                    wp_delete_comment($comment_id, true);
                    $this->log_event('review_deleted', $comment_id, ['product_id' => $product_id]);
                }

                if (function_exists('clean_post_cache')) clean_post_cache($product_id);
                if (function_exists('wp_update_comment_count_now')) wp_update_comment_count_now($product_id);
            }

            wp_safe_redirect(add_query_arg('legitx_review_moderated', '1', remove_query_arg(['legitx_review_moderated'], $redirect)));
            exit;
        }

        private function log_event($event_type, $review_id, $metadata = []) {
            return Legitx_Event_Store::append(null, $event_type, 'review', $review_id, $metadata);
        }

        // ---- data -------------------------------------------------------------

        private function stats() {
            return Legitx_Admin_Review_Stats::counts();
        }

        private function rows($status_filter) {
            $args = [
                'post_type' => 'product',
                'type' => 'review',
                'number' => 200,
                'orderby' => 'comment_date_gmt',
                'order' => 'DESC',
            ];

            if ($status_filter === 'pending') {
                $args['status'] = 'hold';
            } elseif ($status_filter === 'approved') {
                $args['status'] = 'approve';
            } else {
                $args['status'] = 'all';
            }

            $comments = get_comments($args);
            $rows = [];
            foreach ($comments as $comment) {
                $stored_status = sanitize_key((string) get_comment_meta($comment->comment_ID, '_legitx_review_status', true));
                if ($stored_status === 'rejected') {
                    $row_status = 'rejected';
                } elseif ((string) $comment->comment_approved === '1') {
                    $row_status = 'approved';
                } else {
                    $row_status = 'pending';
                }

                if ($status_filter === 'rejected' && $row_status !== 'rejected') continue;
                if ($status_filter === 'approved' && $row_status !== 'approved') continue;
                if ($status_filter === 'pending' && $row_status !== 'pending') continue;

                $product_id = (int) $comment->comment_post_ID;
                $product = function_exists('wc_get_product') ? wc_get_product($product_id) : null;
                $photo_ids = get_comment_meta($comment->comment_ID, '_legitx_review_photo_ids', true);
                $rows[] = [
                    'id' => (int) $comment->comment_ID,
                    'rating' => (int) get_comment_meta($comment->comment_ID, 'rating', true),
                    'title' => (string) (get_comment_meta($comment->comment_ID, '_legitx_review_title', true) ?: 'Customer Review'),
                    'content' => wp_strip_all_tags($comment->comment_content),
                    'product_id' => $product_id,
                    'product_name' => $product ? $product->get_name() : get_the_title($product_id),
                    'customer_name' => $comment->comment_author,
                    'customer_email' => $comment->comment_author_email,
                    'verified' => (bool) get_comment_meta($comment->comment_ID, 'verified', true),
                    'photo_count' => is_array($photo_ids) ? count($photo_ids) : 0,
                    'status' => $row_status,
                    'date' => $comment->comment_date,
                ];
            }
            return $rows;
        }

        // ---- render helpers -----------------------------------------------

        private function stat_tile($value, $label, $color = '#0f172a') {
            echo '<div style="text-align:center;padding:10px 6px;">';
            echo '<div style="font-size:20px;font-weight:800;color:' . esc_attr($color) . ';line-height:1.1;">' . esc_html((string) $value) . '</div>';
            echo '<div style="font-size:10px;font-weight:600;color:#94a3b8;text-transform:uppercase;letter-spacing:.04em;margin-top:2px;">' . esc_html($label) . '</div>';
            echo '</div>';
        }

        private function status_badge($status) {
            $map = [
                'approved' => ['#15803d', '#f0fdf4', 'Approved'],
                'pending' => ['#b45309', '#fffbeb', 'Pending'],
                'rejected' => ['#b91c1c', '#fef2f2', 'Rejected'],
            ];
            $entry = $map[$status] ?? ['#64748b', '#f8fafc', ucfirst($status)];
            echo '<span style="display:inline-flex;align-items:center;font-size:10px;font-weight:700;color:' . esc_attr($entry[0]) . ';background:' . esc_attr($entry[1]) . ';padding:2px 8px;border-radius:999px;">' . esc_html($entry[2]) . '</span>';
        }

        private function status_pill_link($key, $label, $count, $active) {
            $url = $key === 'all' ? remove_query_arg('legitx_review_status') : add_query_arg('legitx_review_status', $key);
            $style = $active
                ? 'background:#1d4ed8;color:#fff;'
                : 'background:#f1f5f9;color:#475569;';
            echo '<a href="' . esc_url($url) . '" style="display:inline-flex;align-items:center;gap:6px;font-size:11px;font-weight:700;padding:5px 12px;border-radius:999px;text-decoration:none;' . esc_attr($style) . '">' . esc_html($label) . ' <span style="opacity:.75;">' . esc_html((string) $count) . '</span></a>';
        }

        // ---- render ---------------------------------------------------------

        public function render($current_page = '') {
            if (!is_admin() || !current_user_can('manage_options')) return;
            if (!$this->is_this_page($current_page)) return;

            legitx_native_header('Reviews', 'Moderate and manage customer reviews');

            if (Legitx_View_Input::has('legitx_review_moderated')) {
                echo '<div class="notice notice-success is-dismissible"><p><strong>LegitX Reviews:</strong> Review updated.</p></div>';
            }

            $stats = $this->stats();
            $status_filter = Legitx_View_Input::key('legitx_review_status', 'all');
            if (!in_array($status_filter, ['all', 'pending', 'approved', 'rejected'], true)) $status_filter = 'all';
            $rows = $this->rows($status_filter);

            echo '<div class="legitx-canvas flex flex-col gap-5">';

            legitx_native_section_title('Review Status');
            echo '<div data-slot="card" class="rounded-xl bg-card ring-1 ring-foreground/10 py-4"><div class="px-6">';
            echo '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(100px,1fr));gap:8px;">';
            $this->stat_tile($stats['total'], 'Total', '#0f172a');
            $this->stat_tile($stats['approved'], 'Approved', '#15803d');
            $this->stat_tile($stats['pending'], 'Pending', '#b45309');
            $this->stat_tile($stats['rejected'], 'Rejected', '#b91c1c');
            $this->stat_tile($stats['verified'], 'Verified', '#1d4ed8');
            $this->stat_tile($stats['with_photos'], 'With Photos', '#7c3aed');
            echo '</div></div></div>';

            $view_id = Legitx_View_Input::integer('legitx_view_review');
            if ($view_id) $this->render_review_detail($view_id);

            legitx_native_section_title('Review Queue');
            echo '<div data-slot="card" class="flex flex-col gap-4 rounded-xl bg-card py-4 text-sm text-card-foreground ring-1 ring-foreground/10"><div class="px-6">';

            echo '<div style="display:flex;align-items:center;justify-content:space-between;gap:14px;flex-wrap:wrap;margin-bottom:14px;">';
            echo '<div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">';
            $this->status_pill_link('all', 'All', $stats['total'], $status_filter === 'all');
            $this->status_pill_link('pending', 'Pending', $stats['pending'], $status_filter === 'pending');
            $this->status_pill_link('approved', 'Approved', $stats['approved'], $status_filter === 'approved');
            $this->status_pill_link('rejected', 'Rejected', $stats['rejected'], $status_filter === 'rejected');
            echo '</div>';
            echo '<div style="position:relative;">' . wp_kses(legitx_icon('search', 'w-3.5 h-3.5'), legitx_icon_allowed_html()) . '<input type="text" id="legitx-review-filter" aria-label="' . esc_attr__('Filter reviews', 'legitx-reviews') . '"' . ($rows ? ' aria-controls="legitx-reviews-table"' : ' disabled') . ' placeholder="' . esc_attr__('Filter reviews...', 'legitx-reviews') . '" style="border-radius:8px;border-color:#e2e8f0;font-size:12px;padding:6px 10px 6px 26px;min-width:220px;" /></div>';
            echo '</div>';

            if (empty($rows)) {
                echo '<p style="margin:0;padding:24px 0;text-align:center;font-size:13px;color:#94a3b8;">No reviews in this view.</p>';
            } else {
                echo '<div style="overflow-x:auto;"><table id="legitx-reviews-table" class="widefat" style="border:none;">';
                echo '<thead><tr style="text-align:left;">';
                foreach (['Rating', 'Review', 'Product', 'Customer', 'Verified', 'Photos', 'Date', 'Status', 'Actions'] as $col) {
                    echo '<th style="font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:#94a3b8;border:none;padding:8px 10px 8px 0;">' . esc_html($col) . '</th>';
                }
                echo '</tr></thead><tbody>';

                foreach ($rows as $row) {
                    $filter_text = strtolower($row['customer_name'] . ' ' . $row['customer_email'] . ' ' . $row['product_name'] . ' ' . $row['title'] . ' ' . $row['content']);
                    $excerpt = mb_strlen($row['content']) > 90 ? mb_substr($row['content'], 0, 90) . '…' : $row['content'];
                    echo '<tr data-legitx-filter="' . esc_attr($filter_text) . '" style="border-top:1px solid #f1f5f9;">';

                    echo '<td style="padding:10px 10px 10px 0;white-space:nowrap;color:#f59e0b;">' . esc_html(str_repeat('★', max(0, min(5, $row['rating'])))) . '<span style="color:#e2e8f0;">' . esc_html(str_repeat('★', 5 - max(0, min(5, $row['rating'])))) . '</span></td>';
                    echo '<td style="padding:10px;max-width:260px;"><div style="font-weight:700;color:#1e293b;">' . esc_html($row['title']) . '</div><div style="font-size:11px;color:#94a3b8;">' . esc_html($excerpt) . '</div></td>';
                    echo '<td style="padding:10px;color:#334155;">' . esc_html($row['product_name']) . '</td>';
                    echo '<td style="padding:10px;"><div style="font-weight:700;color:#1e293b;">' . esc_html($row['customer_name'] ?: 'Customer') . '</div><div style="font-size:11px;color:#94a3b8;">' . esc_html($row['customer_email']) . '</div></td>';
                    echo '<td style="padding:10px;">' . ($row['verified'] ? '<span style="color:#15803d;display:inline-flex;">' . wp_kses(legitx_icon('check', 'w-4 h-4'), legitx_icon_allowed_html()) . '</span>' : '<span style="color:#cbd5e1;">—</span>') . '</td>';
                    echo '<td style="padding:10px;color:#64748b;">' . ($row['photo_count'] > 0 ? '<span style="display:inline-flex;align-items:center;gap:4px;">' . wp_kses(legitx_icon('image', 'w-3.5 h-3.5'), legitx_icon_allowed_html()) . esc_html((string) $row['photo_count']) . '</span>' : '—') . '</td>';
                    echo '<td style="padding:10px;color:#64748b;">' . esc_html(mysql2date('M j, Y', $row['date'])) . '</td>';
                    echo '<td style="padding:10px;">';
                    $this->status_badge($row['status']);
                    echo '</td>';

                    echo '<td style="padding:10px;"><div style="display:flex;gap:4px;">';
                    echo '<a class="button button-small" href="' . esc_url(add_query_arg(['page' => self::PAGE_SLUG, 'legitx_view_review' => $row['id'], 'legitx_review_status' => $status_filter], admin_url('admin.php')) . '#legitx-review-detail') . '">' . esc_html__('View Review', 'legitx-reviews') . '</a>';
                    if ($row['status'] !== 'approved') {
                        $this->moderate_button($row['id'], 'approve', 'check', '#15803d', 'Approve');
                    }
                    if ($row['status'] !== 'rejected') {
                        $this->moderate_button($row['id'], 'reject', 'x', '#b45309', 'Reject');
                    }
                    $this->moderate_button($row['id'], 'delete', 'trash', '#b91c1c', 'Delete', true);
                    echo '</div></td>';

                    echo '</tr>';
                }

                echo '</tbody></table></div>';
                echo '<p id="legitx-review-filter-empty" data-legitx-filter-empty hidden style="margin:0;padding:24px 0;text-align:center;font-size:13px;color:#64748b;">' . esc_html__('No reviews match your search.', 'legitx-reviews') . '</p>';
                echo '<p id="legitx-review-filter-count" aria-live="polite" aria-atomic="true" style="margin:12px 0 0;font-size:12px;color:#64748b;">';
                /* translators: %1$s is the number of visible reviews; %2$d is the total number of reviews in the loaded view. */
                printf(esc_html__('Showing %1$s of %2$d reviews in this view', 'legitx-reviews'), '<span data-legitx-visible-count>' . esc_html((string) count($rows)) . '</span>', count($rows));
                echo '</p>';
            }

            echo '</div></div>'; // end Review Queue card
            echo '</div>'; // end canvas

        }

        private function render_review_detail($id) {
            $comment = get_comment($id);
            if (!$comment || $comment->comment_type !== 'review' || get_post_type((int) $comment->comment_post_ID) !== 'product') {
                echo '<div class="notice notice-error"><p>' . esc_html__('Review not found.', 'legitx-reviews') . '</p></div>';
                return;
            }
            echo '<div id="legitx-review-detail"></div>';
            legitx_native_section_title('Review Details');
            echo '<div data-slot="card" class="rounded-xl bg-card ring-1 ring-foreground/10 py-4"><div class="px-6">';
            echo '<p><a href="' . esc_url(remove_query_arg('legitx_view_review')) . '">' . esc_html__('Close review', 'legitx-reviews') . '</a></p>';
            echo '<h3>' . esc_html(get_comment_meta($id, '_legitx_review_title', true) ?: 'Customer Review') . '</h3>';
            echo '<p>' . esc_html($comment->comment_author . ' · ' . get_the_title($comment->comment_post_ID) . ' · ' . mysql2date('M j, Y', $comment->comment_date)) . '</p>';
            echo '<p>' . esc_html(sprintf('%d / 5', (int) get_comment_meta($id, 'rating', true))) . ' · ' . esc_html(get_comment_meta($id, 'verified', true) ? __('Verified purchaser', 'legitx-reviews') : __('Unverified purchaser', 'legitx-reviews')) . '</p>';
            echo '<div style="white-space:pre-wrap;overflow-wrap:anywhere">' . esc_html(wp_strip_all_tags($comment->comment_content)) . '</div>';
            echo '<h4>' . esc_html__('Review photos', 'legitx-reviews') . '</h4>';
            $ids = get_comment_meta($id, '_legitx_review_photo_ids', true);
            if (!is_array($ids) || !$ids) echo '<p>' . esc_html__('No photos attached.', 'legitx-reviews') . '</p>';
            echo '<div style="display:flex;flex-wrap:wrap;gap:16px">';
            foreach (array_unique(array_map('absint', is_array($ids) ? $ids : [])) as $photo_id) {
                $url = wp_get_attachment_url($photo_id);
                echo '<div>';
                if ($url && wp_attachment_is_image($photo_id)) {
                    echo '<a href="' . esc_url($url) . '" target="_blank" rel="noopener noreferrer">' . wp_get_attachment_image($photo_id, 'medium', false, ['alt' => __('Open review photo in full size', 'legitx-reviews')]) . '</a>';
                } else {
                    echo '<p>' . esc_html__('Photo unavailable.', 'legitx-reviews') . '</p>';
                }
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
                wp_nonce_field('legitx_review_moderate');
                echo '<input type="hidden" name="action" value="legitx_review_moderate"><input type="hidden" name="moderate_action" value="remove_photo"><input type="hidden" name="comment_id" value="' . absint($id) . '"><input type="hidden" name="photo_id" value="' . absint($photo_id) . '">';
                echo '<button type="submit" class="button">' . esc_html__('Remove Photo', 'legitx-reviews') . '</button></form></div>';
            }
            echo '</div></div></div>';
        }

        private function moderate_button($comment_id, $action, $icon, $color, $label, $confirm = false) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline;">';
            wp_nonce_field('legitx_review_moderate');
            echo '<input type="hidden" name="action" value="legitx_review_moderate" />';
            echo '<input type="hidden" name="comment_id" value="' . absint($comment_id) . '" />';
            echo '<input type="hidden" name="moderate_action" value="' . esc_attr($action) . '" />';
            echo '<button type="submit" title="' . esc_attr($label) . '"';
            if ($confirm) echo ' onclick="return confirm(\'Delete this review permanently?\');"';
            echo ' style="display:inline-flex;align-items:center;justify-content:center;width:26px;height:26px;border-radius:6px;border:1px solid #e2e8f0;background:#fff;color:' . esc_attr($color) . ';cursor:pointer;">' . wp_kses(legitx_icon($icon, 'w-3.5 h-3.5'), legitx_icon_allowed_html()) . '</button>';
            echo '</form>';
        }
    }
}

new Legitx_Reviews_Native_Page();
