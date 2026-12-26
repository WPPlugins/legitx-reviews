<?php
/**
 * CSV import/export of reviews. Export streams straight from native
 * WP_Comment_Query data; import inserts real reviews via
 * Legitx_Native_Review_Core::create_native_review() so imported rows
 * behave exactly like ones submitted through the plugin's own form.
 */

if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/class-legitx-view-input.php';
require_once __DIR__ . '/class-legitx-csv-photos.php';

if (!class_exists('Legitx_Import_Export')) {
    class Legitx_Import_Export {
        public function __construct() {
            add_action('admin_post_legitx_export_reviews_csv', [$this, 'handle_export']);
            add_action('admin_post_legitx_import_reviews_csv', [$this, 'handle_import']);
            add_action('admin_post_legitx_reset_reviews', [$this, 'handle_reset']);
            // render_admin_page() is no longer hooked — the bundled app's own
            // Import/Export page (inside #root) already has working Download
            // CSV / Import CSV controls; this native form was a duplicate of
            // that, not a fallback for something broken. The admin-post
            // handlers below stay registered in case anything still links to
            // them directly.
        }

        /**
         * Prevent spreadsheet applications from evaluating user-controlled cells.
         * Exported text beginning with a formula marker is prefixed with an
         * apostrophe; numeric values retain their type.
         */
        private static function csv_safe_cell($value) {
            if (is_string($value) && preg_match('/^(?:[\t\r\n]|[\x00-\x20]*[=+@-])/', $value)) {
                return "'" . $value;
            }
            return $value;
        }

        const RESET_BATCH_SIZE = 200;

        public function handle_reset() {
            if (!current_user_can('manage_options') || !current_user_can('moderate_comments')) wp_die('Insufficient permissions.');
            check_admin_referer('legitx_reset_reviews');
            $confirmation = isset($_POST['legitx_reset_confirmation']) && is_string($_POST['legitx_reset_confirmation'])
                ? sanitize_text_field(wp_unslash($_POST['legitx_reset_confirmation'])) : '';
            if ($confirmation !== 'DELETE REVIEWS') {
                $result = ['state' => 'confirmation', 'deleted' => 0, 'remaining' => self::reset_review_count()];
            } else {
                $result = $this->reset_review_batch();
            }
            wp_safe_redirect(add_query_arg([
                'page' => 'legitx-reviews-import',
                'legitx_reviews_reset' => $result['state'],
                'legitx_reviews_deleted' => $result['deleted'],
                'legitx_reviews_remaining' => $result['remaining'],
            ], admin_url('admin.php')));
            exit;
        }

        public static function reset_review_count() {
            return (int) get_comments(['post_type' => 'product', 'type' => 'review', 'status' => 'any', 'count' => true]);
        }

        private function reset_review_batch() {
            // Prevent old option records from being migrated or shown again.
            // Remove the mirror without invoking new-review update hooks.
            update_option('legitx_native_review_migration_complete', current_time('mysql'), false);
            delete_option('legitx_legacy_reviews');
            if (!get_option('legitx_native_review_migration_complete') || get_option('legitx_legacy_reviews', [])) {
                return ['state' => 'error', 'deleted' => 0, 'remaining' => self::reset_review_count()];
            }

            $comments = get_comments([
                'post_type' => 'product', 'type' => 'review', 'status' => 'any',
                'number' => self::RESET_BATCH_SIZE, 'fields' => 'ids',
                'orderby' => 'comment_ID', 'order' => 'ASC',
            ]);
            $deleted = 0;
            $products = [];
            foreach ((array) $comments as $id) {
                $comment = get_comment($id);
                if (!$comment || $comment->comment_type !== 'review' || get_post_type((int) $comment->comment_post_ID) !== 'product') continue;
                $product_id = (int) $comment->comment_post_ID;
                if (wp_delete_comment($id, true)) {
                    ++$deleted;
                    $products[$product_id] = true;
                }
            }
            foreach (array_keys($products) as $product_id) {
                wp_update_comment_count_now($product_id);
                clean_post_cache($product_id);
                if (function_exists('wc_delete_product_transients')) wc_delete_product_transients($product_id);
            }
            $remaining = self::reset_review_count();
            return ['state' => $remaining ? 'partial' : 'ok', 'deleted' => $deleted, 'remaining' => $remaining];
        }

        public function handle_export() {
            if (!current_user_can('manage_options')) wp_die('Insufficient permissions.');
            check_admin_referer('legitx_export_reviews_csv');

            $comments = get_comments(['post_type' => 'product', 'type' => 'review', 'status' => 'all', 'number' => 0, 'order' => 'DESC']);

            nocache_headers();
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="legitx-reviews-' . gmdate('Y-m-d') . '.csv"');

            // This is the HTTP response stream, not a disk file.
            $out = fopen('php://output', 'w');
            if (!$out) wp_die('Could not open the CSV response stream.');
            fputcsv($out, self::csv_headers(), ',', '"', '');
            foreach ((array) $comments as $comment) {
                fputcsv($out, $this->export_row($comment), ',', '"', '');
            }
            // PHP closes the output stream when the response ends.
            exit;
        }

        private static function csv_headers() {
            return ['product_id', 'product_name', 'rating', 'title', 'author', 'email', 'content', 'status', 'verified', 'date', 'photo_urls', 'review_id', 'review_uuid'];
        }

        private function export_row($comment) {
            $product_id = (int) $comment->comment_post_ID;
            $product = function_exists('wc_get_product') ? wc_get_product($product_id) : null;
            $row = [
                $product_id,
                $product ? $product->get_name() : get_the_title($product_id),
                (int) get_comment_meta($comment->comment_ID, 'rating', true),
                (string) get_comment_meta($comment->comment_ID, '_legitx_review_title', true),
                $comment->comment_author,
                $comment->comment_author_email,
                $comment->comment_content,
                '1' === $comment->comment_approved ? 'approved' : 'pending',
                get_comment_meta($comment->comment_ID, 'verified', true) ? 'yes' : 'no',
                $comment->comment_date,
                Legitx_CSV_Photos::export_urls($comment->comment_ID),
                (int) $comment->comment_ID,
            ];
            $uuid = (string) get_comment_meta($comment->comment_ID, '_legitx_review_uuid', true);
            if (!wp_is_uuid($uuid, 4)) {
                if ($uuid !== '') delete_comment_meta($comment->comment_ID, '_legitx_review_uuid', $uuid);
                $uuid = wp_generate_uuid4();
                add_comment_meta($comment->comment_ID, '_legitx_review_uuid', $uuid, true);
                $uuid = (string) get_comment_meta($comment->comment_ID, '_legitx_review_uuid', true);
            }
            $row[] = $uuid;
            return array_map([__CLASS__, 'csv_safe_cell'], $row);
        }

        private static function import_result_message($result) {
            if ($result['inserted'] === 0 && !empty($result['errors'])) return sanitize_text_field((string) $result['errors'][0]);
            $msg = sprintf('Imported %d reviews, skipped %d invalid or failed records. Attached %d photos, %d not attached.',
                $result['inserted'], $result['skipped'] - $result['duplicates'], $result['photos_attached'], $result['photos_failed']);
            $msg .= sprintf(' Existing reviews skipped: %d.', $result['duplicates']);
            if ($result['photo_issues']) {
                $msg .= ' Photo issues: ' . implode('; ', $result['photo_issues']) . '.';
                if ($result['photo_issue_rows'] > count($result['photo_issues'])) {
                    $msg .= sprintf(' %d additional affected records.', $result['photo_issue_rows'] - count($result['photo_issues']));
                }
                $msg .= ' Review records were retained. Reimporting matching rows will not retry missing photos.';
            }
            return $msg;
        }

        public function handle_import() {
            if (!current_user_can('manage_options')) wp_die('Insufficient permissions.');
            check_admin_referer('legitx_import_reviews_csv');

            // PHP upload metadata is not text and must retain its original temp path.
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validate_csv_upload checks shape, exact PHP error code, provenance, type and size before using the path.
            $upload = isset($_FILES['legitx_import_file']) ? $_FILES['legitx_import_file'] : null;
            $tmp = $this->validate_csv_upload($upload);
            if ($tmp === null) {
                wp_safe_redirect(add_query_arg(['page' => 'legitx-reviews-import', 'legitx_import' => 'error', 'legitx_import_msg' => rawurlencode('Upload a non-empty CSV file within the 5 MB and site upload limits.')], admin_url('admin.php')));
                exit;
            }

            $allow_downloads = isset($_POST['legitx_copy_external_photos']) && is_string($_POST['legitx_copy_external_photos']) &&
                sanitize_key(wp_unslash($_POST['legitx_copy_external_photos'])) === '1' && current_user_can('upload_files');
            $result = $this->import_csv($tmp, $allow_downloads);
            $failed = $result['inserted'] === 0 && !empty($result['errors']);
            $state = $failed ? 'error' : ((($result['skipped'] > $result['duplicates']) || $result['photos_failed']) ? 'partial' : 'ok');
            $msg = self::import_result_message($result);
            wp_safe_redirect(add_query_arg(['page' => 'legitx-reviews-import', 'legitx_import' => $state, 'legitx_import_msg' => rawurlencode($msg)], admin_url('admin.php')));
            exit;
        }

        private function validate_csv_upload($upload) {
            if (!is_array($upload) || !isset($upload['tmp_name'], $upload['name'], $upload['error']) || !is_string($upload['tmp_name']) || !is_string($upload['name']) || !is_int($upload['error']) || $upload['error'] !== UPLOAD_ERR_OK) return null;
            $tmp = $upload['tmp_name'];
            // Never open a caller-supplied local path unless PHP confirms it is an HTTP upload.
            if ($tmp === '' || !is_uploaded_file($tmp)) return null;
            $name = sanitize_file_name($upload['name']);
            $type = wp_check_filetype($name, ['csv' => 'text/csv']);
            $size = filesize($tmp);
            if ($size === false || $size < 1 || $size > min(wp_max_upload_size(), 5 * MB_IN_BYTES) || ($type['ext'] ?? '') !== 'csv') return null;
            return $tmp;
        }

        private function import_csv($file_path, $allow_downloads = false) {
            $result = ['inserted' => 0, 'skipped' => 0, 'duplicates' => 0, 'errors' => [], 'photos_attached' => 0, 'photos_failed' => 0, 'photo_issues' => [], 'photo_issue_rows' => 0];
            // Parse the validated local upload as a stream to preserve multiline fields.
            // PHP's CSV parser requires a stream; WP_Filesystem has no streaming CSV API.
            // This path is a size-limited, verified PHP upload, not a WordPress installation file.
            $handle = fopen($file_path, 'rb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Native CSV stream for validated temporary upload.
            if (!$handle) { $result['errors'][] = 'Could not read the uploaded file.'; return $result; }

            try {
                $header = fgetcsv($handle, 0, ',', '"', '');
                if (!$header) { $result['errors'][] = 'File is empty.'; return $result; }
                $header = array_map('strtolower', array_map('trim', $header));
                $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]);
                if (count($header) !== count(array_unique($header)) ||
                    (!in_array('product_id', $header, true) && !in_array('product_name', $header, true)) ||
                    !in_array('content', $header, true)) {
                    $result['errors'][] = 'CSV requires unique column names, a product identifier and a content column.';
                    return $result;
                }

                $core = isset($GLOBALS['legitx_native_review_core']) && $GLOBALS['legitx_native_review_core'] instanceof Legitx_Native_Review_Core
                    ? $GLOBALS['legitx_native_review_core']
                    : null;
                if (!$core) {
                    $result['errors'][] = 'Native review core is unavailable.';
                    return $result;
                }

                // Bound optional remote media work before creating any review.
                // Existing local attachment references do not require downloads.
                $photo_column = array_search('photo_urls', $header, true);
                if ($allow_downloads && $photo_column !== false) {
                    $start = ftell($handle);
                    $total_urls = 0;
                    while (($row = fgetcsv($handle, 0, ',', '"', '')) !== false) {
                        if (count($row) !== count($header)) continue;
                        $total_urls += count(Legitx_CSV_Photos::split_urls($row[$photo_column]));
                        if ($total_urls > Legitx_CSV_Photos::MAX_DOWNLOAD_URLS) {
                            $result['errors'][] = sprintf('External photo copying is limited to %d photo URLs per CSV. Split the file into smaller batches; no reviews were imported.', Legitx_CSV_Photos::MAX_DOWNLOAD_URLS);
                            return $result;
                        }
                    }
                    if ($start === false || fseek($handle, $start) !== 0) {
                        $result['errors'][] = 'Could not rewind the CSV after photo validation.';
                        return $result;
                    }
                }

                $deadline = microtime(true) + Legitx_CSV_Photos::DOWNLOAD_BUDGET_SECONDS;
                $record = 0;
                while (($row = fgetcsv($handle, 0, ',', '"', '')) !== false) {
                    $record++;
                    if (count($row) !== count($header)) { $result['skipped']++; $result['errors'][] = 'Skipped record: mismatched CSV column count.'; continue; }
                    $data = array_combine($header, $row);

                    $product_id = $this->resolve_product_id($data);
                    if (!$product_id) {
                        $result['skipped']++;
                        $result['errors'][] = 'Skipped record: product not found.';
                        continue;
                    }

                    if ($this->existing_review($product_id, $data)) {
                        $result['skipped']++;
                        $result['duplicates']++;
                        continue;
                    }

                    $status = (isset($data['status']) && strtolower(trim($data['status'])) === 'approved') ? 'approved' : 'pending';
                    $comment_id = $core->create_native_review([
                        'product_id' => $product_id,
                        'rating' => (int) ($data['rating'] ?? 5),
                        'title' => $data['title'] ?? 'Customer Review',
                        'content' => $data['content'] ?? '',
                        'customer_name' => $data['author'] ?? 'Anonymous',
                        'customer_email' => $data['email'] ?? '',
                        'source' => 'csv_import',
                        'status' => $status,
                        'date' => $data['date'] ?? '',
                    ]);

                    if (is_wp_error($comment_id)) {
                        $result['skipped']++;
                        $result['errors'][] = $comment_id->get_error_message();
                        continue;
                    }
                    $uuid = strtolower(trim($data['review_uuid'] ?? ''));
                    if (wp_is_uuid($uuid, 4)) {
                        add_comment_meta($comment_id, '_legitx_review_uuid', $uuid, true);
                    }
                    $result['inserted']++;
                    $photo_urls = Legitx_CSV_Photos::split_urls($data['photo_urls'] ?? '');
                    if ($photo_urls) {
                        $photos = Legitx_CSV_Photos::attach($comment_id, $photo_urls, $allow_downloads, $deadline);
                        $result['photos_attached'] += $photos['attached'];
                        $result['photos_failed'] += count($photos['errors']);
                        if ($photos['errors']) {
                            $result['photo_issue_rows']++;
                            if (count($result['photo_issues']) < 6) {
                                $result['photo_issues'][] = sprintf('record %d: %s', $record, implode(', ', array_unique($photos['errors'])));
                            }
                        }
                    }
                }

                return $result;
            } finally {
                fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close native CSV upload stream.
            }
        }

        private function existing_review($product_id, $data) {
            $uuid = strtolower(trim($data['review_uuid'] ?? ''));
            if (wp_is_uuid($uuid, 4)) {
                $matches = get_comments([
                    'type' => 'review',
                    'post_type' => 'product',
                    'status' => 'any',
                    'number' => 1,
                    'fields' => 'ids',
                    // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Portable review identity lookup during explicit CSV import.
                    'meta_key' => '_legitx_review_uuid',
                    // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Exact portable identity lookup.
                    'meta_value' => $uuid,
                ]);
                if ($matches) return true;
            }
            $email = sanitize_email($data['email'] ?? '');
            $author = sanitize_text_field($data['author'] ?? 'Anonymous');
            $content = wp_kses_post($data['content'] ?? '');
            $title = sanitize_text_field($data['title'] ?? 'Customer Review');
            $rating = max(1, min(5, absint($data['rating'] ?? 5)));
            $timestamp = !empty($data['date']) ? strtotime($data['date']) : false;
            $date = $timestamp !== false ? gmdate('Y-m-d H:i:s', $timestamp) : '';
            $args = [
                'post_id' => $product_id,
                'type' => 'review',
                'status' => 'any',
                'number' => 100,
                'orderby' => 'comment_ID',
                'order' => 'ASC',
            ];
            if ($email !== '') $args['author_email'] = $email;
            for ($offset = 0; ; $offset += 100) {
                $args['offset'] = $offset;
                $comments = get_comments($args);
                foreach ($comments as $comment) {
                    if (strcasecmp($comment->comment_author_email, $email) !== 0 ||
                        $comment->comment_author !== $author ||
                        $comment->comment_content !== $content ||
                        ($date !== '' && $comment->comment_date !== $date) ||
                        (int) get_comment_meta($comment->comment_ID, 'rating', true) !== $rating ||
                        (string) get_comment_meta($comment->comment_ID, '_legitx_review_title', true) !== $title) continue;
                    if (wp_is_uuid($uuid, 4)) add_comment_meta($comment->comment_ID, '_legitx_review_uuid', $uuid, true);
                    return true;
                }
                if (count($comments) < 100) return false;
            }
        }

        private function resolve_product_id($data) {
            if (!empty($data['product_id'])) {
                $product = function_exists('wc_get_product') ? wc_get_product((int) $data['product_id']) : null;
                if ($product) return $product->get_id();
            }
            if (!empty($data['product_name'])) {
                $matches = new WP_Query([
                    'post_type' => 'product',
                    'post_status' => 'any',
                    'title' => sanitize_text_field($data['product_name']),
                    'posts_per_page' => 1,
                    'orderby' => 'ID',
                    'order' => 'ASC',
                    'fields' => 'ids',
                    'no_found_rows' => true,
                    'ignore_sticky_posts' => true,
                ]);
                if (!empty($matches->posts)) return (int) $matches->posts[0];
            }
            return 0;
        }

        public static function render_photo_import_options() {
            echo '<div style="flex-basis:100%;margin:8px 0"><p style="margin:0 0 8px;">Add optional <code>photo_urls</code> with up to five direct JPG, PNG, WebP or GIF image URLs per review, separated by <code>|</code>. Existing Media Library images are linked automatically. Leave blank for reviews without photos.</p>';
            if (current_user_can('upload_files')) {
                echo '<label style="display:block"><input type="checkbox" name="legitx_copy_external_photos" value="1"> Download and copy photos from external URLs into this site’s Media Library</label>';
                echo '<p class="description">Only select this for trusted URLs you have permission to copy. Your server will request the supplied URLs, including any query parameters, but will not send the other review fields. External copying is limited to 20 photo URLs per CSV, 5 MB per image (or the site limit), and a 20-second download window. Split larger files into batches. Failed photos are reported; reviews are still imported.</p>';
            } else {
                echo '<p class="description">External downloads require permission to upload Media Library files.</p>';
            }
            echo '<p class="description">Import mode: Skip existing reviews. Matching reviews retain their content, approval status and photos. Keep the <code>review_uuid</code> column when editing or transferring an export. The numeric <code>review_id</code> is informational.</p></div>';
        }

        public function render_admin_page($current_page = '') {
            if (!is_admin() || !current_user_can('manage_options')) return;
            $page = $current_page ?: (Legitx_View_Input::key('page'));
            if ($page !== 'legitx-reviews-import') return;

            if (Legitx_View_Input::has('legitx_import')) {
                $state = Legitx_View_Input::key('legitx_import');
                $notice = $state === 'ok' ? 'success' : ($state === 'partial' ? 'warning' : 'error');
                $message = Legitx_View_Input::has('legitx_import_msg')
                    ? Legitx_View_Input::text('legitx_import_msg')
                    : '';
                echo '<div class="notice notice-' . esc_attr($notice) . ' is-dismissible"><p>' . esc_html($message) . '</p></div>';
            }

            echo '<div class="legitx-panel">';
            echo '<h2 style="margin:0 0 4px;font-size:15px;">Import / Export</h2>';
            echo '<h4 style="margin:16px 0 6px;">Export</h4>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin-bottom:16px;">';
            wp_nonce_field('legitx_export_reviews_csv');
            echo '<input type="hidden" name="action" value="legitx_export_reviews_csv" />';
            echo '<button type="submit" class="button button-secondary">Download CSV</button>';
            echo '</form>';
            echo '<h4 style="margin:12px 0 6px;">Import</h4>';
            echo '<p style="margin:0 0 8px;color:#646970;">Columns: product_id or product_name, rating, title, author, email, content, status (approved/pending), date, photo_urls (optional, pipe-separated). Matching existing reviews are skipped. The source review_id is informational only.</p>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" enctype="multipart/form-data">';
            wp_nonce_field('legitx_import_reviews_csv');
            echo '<input type="hidden" name="action" value="legitx_import_reviews_csv" />';
            echo '<input type="file" name="legitx_import_file" accept=".csv" required />';
            self::render_photo_import_options();
            echo '<button type="submit" class="button button-secondary" style="margin-left:8px;">Import CSV</button>';
            echo '</form>';
            echo '</div>';
        }
    }
}

new Legitx_Import_Export();
