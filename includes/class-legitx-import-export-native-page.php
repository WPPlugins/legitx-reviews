<?php
/**
 * Full native replacement for the Import / Export page, matching the
 * locked-in admin design system. Submits to the same real admin_post
 * handlers already defined in class-legitx-import-export.php
 * (legitx_export_reviews_csv / legitx_import_reviews_csv) — this file
 * only owns the page chrome, not the CSV logic.
 */

if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/class-legitx-view-input.php';

if (!class_exists('Legitx_Import_Export_Native_Page')) {
    class Legitx_Import_Export_Native_Page {
        const PAGE_SLUG = 'legitx-reviews-import';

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

        private function review_count() {
            return (int) get_comments(['type' => 'review', 'post_type' => 'product', 'status' => 'all', 'count' => true]);
        }

        // ---- render ---------------------------------------------------------

        public function render($current_page = '') {
            if (!is_admin() || !current_user_can('manage_options')) return;
            if (!$this->is_this_page($current_page)) return;

            legitx_native_header('Import / Export', 'Move reviews in and out of your store as CSV');

            if (Legitx_View_Input::has('legitx_import')) {
                $state = Legitx_View_Input::key('legitx_import');
                $notice = $state === 'ok' ? 'success' : ($state === 'partial' ? 'warning' : 'error');
                $message = Legitx_View_Input::has('legitx_import_msg')
                    ? Legitx_View_Input::text('legitx_import_msg')
                    : '';
                echo '<div class="notice notice-' . esc_attr($notice) . ' is-dismissible"><p><strong>LegitX Reviews:</strong> ' . esc_html($message) . '</p></div>';
            }

            if (Legitx_View_Input::has('legitx_reviews_reset')) {
                $state = Legitx_View_Input::key('legitx_reviews_reset');
                $deleted = Legitx_View_Input::integer('legitx_reviews_deleted');
                $remaining = Legitx_View_Input::integer('legitx_reviews_remaining');
                $notice = $state === 'ok' ? 'success' : ($state === 'partial' ? 'warning' : 'error');
                if ($state === 'ok') {
                    $message = sprintf('Deleted %d product reviews. No saved product reviews remain.', $deleted);
                } elseif ($state === 'partial') {
                    $message = sprintf('Deleted %d product reviews. %d remain. Repeat the confirmed reset to continue.', $deleted, $remaining);
                } elseif ($state === 'confirmation') {
                    $message = 'Type DELETE REVIEWS exactly to confirm the reset. No reviews were deleted.';
                } else {
                    $message = 'Could not clear the legacy review store. No native reviews were deleted.';
                }
                echo '<div class="notice notice-' . esc_attr($notice) . ' is-dismissible"><p><strong>LegitX Reviews:</strong> ' . esc_html($message) . '</p></div>';
            }

            $review_count = $this->review_count();

            echo '<div class="legitx-canvas flex flex-col gap-5">';

            legitx_native_section_title('Export Reviews');
            echo '<div data-slot="card" class="rounded-xl bg-card ring-1 ring-foreground/10 py-4"><div class="px-6">';
            echo '<div style="display:flex;align-items:center;justify-content:space-between;gap:14px;flex-wrap:wrap;">';
            echo '<div><p style="margin:0;font-size:12px;color:#64748b;">Download active approved and pending product reviews (' . esc_html((string) $review_count) . ' total) as a CSV file, including review IDs and photo URLs. Image files themselves are not included.</p></div>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            wp_nonce_field('legitx_export_reviews_csv');
            echo '<input type="hidden" name="action" value="legitx_export_reviews_csv" />';
            echo '<button type="submit" class="button button-primary" style="display:inline-flex;align-items:center;gap:6px;">' . wp_kses(legitx_icon('send', 'w-3.5 h-3.5'), legitx_icon_allowed_html()) . ' Download CSV</button>';
            echo '</form>';
            echo '</div>';
            echo '</div></div>';

            legitx_native_section_title('Import Reviews');
            echo '<div data-slot="card" class="rounded-xl bg-card ring-1 ring-foreground/10 py-4"><div class="px-6">';
            echo '<p style="margin:0 0 12px;font-size:12px;color:#64748b;">CSV columns: <code>product_id</code> or <code>product_name</code>, <code>rating</code>, <code>title</code>, <code>author</code>, <code>email</code>, <code>content</code>, <code>status</code> (approved/pending), <code>date</code>, <code>photo_urls</code> (optional).</p>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" enctype="multipart/form-data" style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">';
            wp_nonce_field('legitx_import_reviews_csv');
            echo '<input type="hidden" name="action" value="legitx_import_reviews_csv" />';
            echo '<label class="screen-reader-text" for="legitx-csv-file">Choose review CSV file</label>';
            echo '<input type="file" id="legitx-csv-file" class="legitx-csv-file" name="legitx_import_file" accept=".csv" required />';
            Legitx_Import_Export::render_photo_import_options();
            echo '<button type="submit" class="button button-secondary">Import CSV</button>';
            echo '</form>';
            echo '</div></div>';

            if (current_user_can('moderate_comments')) {
                legitx_native_section_title('Reset Reviews');
                echo '<div data-slot="card" class="rounded-xl bg-card ring-1 ring-foreground/10 py-4"><div class="px-6">';
                $total = Legitx_Import_Export::reset_review_count();
                echo '<p><strong>Permanent deletion</strong> — ' . esc_html((string) $total) . ' saved WooCommerce product reviews across all statuses, including spam and trash.</p>';
                echo '<p>Deletes review content, ratings, and review-specific metadata, including legacy copies. Products, orders, review request history, settings, and Media Library files are preserved. Export a CSV or make a database backup first if you need these reviews again. This cannot be undone.</p>';
                echo '<p class="description">Up to ' . esc_html((string) Legitx_Import_Export::RESET_BATCH_SIZE) . ' reviews are deleted per confirmed reset. Repeat if any remain.</p>';
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="legitx-review-reset-form">';
                wp_nonce_field('legitx_reset_reviews');
                echo '<input type="hidden" name="action" value="legitx_reset_reviews" />';
                echo '<label for="legitx-reset-confirmation">Type <strong>DELETE REVIEWS</strong> to confirm.</label>';
                echo '<input type="text" id="legitx-reset-confirmation" name="legitx_reset_confirmation" required autocomplete="off" pattern="DELETE REVIEWS" />';
                echo '<button type="submit" class="button legitx-danger-button">Delete all product reviews</button>';
                echo '</form></div></div>';
            }

            echo '</div>'; // end canvas
        }
    }
}

new Legitx_Import_Export_Native_Page();
