<?php
/**
 * Native WooCommerce review storage and moderation bridge for LegitX Reviews.
 */

if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/class-legitx-event-store.php';
require_once __DIR__ . '/class-legitx-legacy-review-lookup.php';

require_once __DIR__ . '/class-legitx-table-schema.php';

if (!class_exists('Legitx_Native_Review_Core')) {
    class Legitx_Native_Review_Core {
        const LEGACY_OPTION = 'legitx_legacy_reviews';
        const MIGRATION_FLAG = 'legitx_native_review_migration_complete';

        private $deleting_legacy_ids = [];

        public function __construct() {
            add_action('rest_api_init', [$this, 'register_routes'], 5);
            add_action('admin_init', [$this, 'maybe_migrate_legacy_reviews']);
            add_action('delete_comment', [$this, 'remember_deleted_legacy_id'], 10, 2);
            add_action('deleted_comment', [$this, 'retire_deleted_legacy_id'], 10, 2);
        }

        public function register_routes() {
            foreach (['legitx/v1'] as $namespace) {
                register_rest_route($namespace, '/reviews', [
                    'methods' => 'GET',
                    'callback' => [$this, 'get_admin_reviews'],
                    'permission_callback' => [$this, 'check_permission'],
                ]);

                register_rest_route($namespace, '/reviews/(?P<id>\d+)', [
                    [
                        'methods' => 'POST',
                        'callback' => [$this, 'update_admin_review'],
                        'permission_callback' => [$this, 'check_moderation_permission'],
                    ],
                    [
                        'methods' => 'DELETE',
                        'callback' => [$this, 'delete_admin_review'],
                        'permission_callback' => [$this, 'check_moderation_permission'],
                    ],
                ]);
            }
        }

        public function check_permission() {
            return current_user_can('manage_options');
        }

        public function check_moderation_permission() {
            return current_user_can('manage_options') && current_user_can('moderate_comments');
        }

        /** Public review access is deliberately independent of admin access. */
        public static function public_product($product_id) {
            if (!is_int($product_id) || $product_id <= 0) return false;
            $post = get_post($product_id);
            return $post && $post->post_type === 'product' && $post->post_status === 'publish'
                && $post->post_password === '' && function_exists('wc_get_product') && wc_get_product($product_id);
        }

        public static function product_review_permission($product_id) {
            if (!self::public_product($product_id) || !comments_open($product_id)
                || get_option('woocommerce_enable_reviews', 'yes') !== 'yes') {
                return new WP_Error('legitx_reviews_unavailable', __('Reviews are not available for this product.', 'legitx-reviews'), ['status' => 403]);
            }
            return true;
        }

        public static function request_review_permission($product_id, $request) {
            $allowed = self::product_review_permission($product_id);
            if (is_wp_error($allowed) || get_option('woocommerce_review_rating_verification_required', 'no') !== 'yes') return $allowed;
            $order = function_exists('wc_get_order') ? wc_get_order(absint($request['order_id'] ?? 0)) : null;
            if ($order && $order->is_paid() && strtolower($order->get_billing_email()) === strtolower($request['customer_email'] ?? '')) {
                foreach ($order->get_items() as $item) {
                    if ((int) $item->get_product_id() === $product_id) return true;
                }
            }
            return new WP_Error('legitx_review_purchase_required', __('Only verified purchasers can review this product.', 'legitx-reviews'), ['status' => 403]);
        }

        public function public_submit_permission($request) {
            $params = $this->request_params($request);
            // A honeypot hit returns success without any write.
            if (!empty($params['website'])) return true;
            $raw = $params['productId'] ?? $params['product_id'] ?? '';
            $id = (is_int($raw) || is_string($raw)) && preg_match('/^[1-9][0-9]*$/D', (string) $raw)
                ? filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
            $allowed = self::product_review_permission($id ?: 0);
            if (is_wp_error($allowed)) return $allowed;
            $email = sanitize_email(self::public_text($params['customerEmail'] ?? $params['email'] ?? ''));
            $user_id = self::public_reviewer_id($email);
            if (get_option('comment_registration') && !$user_id) {
                return new WP_Error('legitx_review_login_required', __('Sign in to submit a review.', 'legitx-reviews'), ['status' => 403]);
            }
            if (get_option('woocommerce_review_rating_verification_required', 'no') === 'yes'
                && (!$user_id || !function_exists('wc_customer_bought_product')
                    || !wc_customer_bought_product($email, $user_id, $id))) {
                return new WP_Error('legitx_review_purchase_required', __('Only verified purchasers can review this product.', 'legitx-reviews'), ['status' => 403]);
            }
            return true;
        }

        public function get_admin_reviews($request = null) {
            $reviews = $this->get_native_reviews('all');
            $legacy = $this->get_unmigrated_legacy_reviews();
            return new WP_REST_Response(array_values(array_merge($reviews, $legacy)), 200);
        }

        public function get_public_reviews($request = null) {
            $public_keys = array_fill_keys([
                'id', 'rating', 'title', 'content', 'productId', 'product_id',
                'productName', 'productCategory', 'customerName', 'isVerified',
                'status', 'hasPhotos', 'photoUrls', 'mediaUrls', 'date', 'adminReply',
            ], true);
            $reviews = [];
            foreach ($this->get_native_reviews('approve') as $review) {
                if (($review['status'] ?? '') !== 'approved' || !self::public_product((int) ($review['productId'] ?? 0))) continue;
                $reviews[] = array_intersect_key($review, $public_keys);
            }
            return new WP_REST_Response(array_values($reviews), 200);
        }

        public function submit_public_review($request) {
            $allowed = $this->public_submit_permission($request);
            if (is_wp_error($allowed)) return $allowed;
            $params = $this->request_params($request);
            if (!empty($params['website'])) {
                return new WP_REST_Response(['success' => true, 'message' => 'Thanks for your review.'], 200);
            }

            $raw_rating = $params['rating'] ?? '';
            $rating = (is_int($raw_rating) || is_string($raw_rating)) && preg_match('/^[1-5]$/D', (string) $raw_rating) ? (int) $raw_rating : 0;
            if (!$rating) return new WP_Error('legitx_invalid_rating', 'Choose a rating from 1 to 5.', ['status' => 400]);
            $customer_name = sanitize_text_field(self::public_text($params['customerName'] ?? $params['name'] ?? ''));
            $customer_email = sanitize_email(self::public_text($params['customerEmail'] ?? $params['email'] ?? ''));
            $title = sanitize_text_field(self::public_text($params['title'] ?? ''));
            $content = wp_kses_post(self::public_text($params['content'] ?? $params['review'] ?? ''));
            $raw_product = $params['productId'] ?? $params['product_id'] ?? '';
            $product_id = (is_int($raw_product) || is_string($raw_product)) && preg_match('/^[1-9][0-9]*$/D', (string) $raw_product) ? (int) $raw_product : 0;
            // An anonymous form cannot prove ownership of an order ID or email.
            $order_id = 0;

            if ($customer_name === '' || $customer_email === '' || !is_email($customer_email) || trim(wp_strip_all_tags($content)) === '') {
                return new WP_REST_Response(['success' => false, 'message' => 'Name, valid email, and review text are required.'], 400);
            }

            if ($product_id <= 0 || get_post_type($product_id) !== 'product') {
                return new WP_REST_Response(['success' => false, 'message' => 'A valid product is required for product reviews.'], 400);
            }

            if (strlen($customer_name) > 200 || strlen($customer_email) > 254 || strlen($title) > 200 || strlen($content) > 10000) {
                return new WP_Error('legitx_review_too_long', 'Review fields exceed their allowed length.', ['status' => 400]);
            }
            require_once __DIR__ . '/class-legitx-public-review-admission.php';
            $admission = Legitx_Public_Review_Admission::check();
            if (is_wp_error($admission)) return $admission;

            $comment_id = $this->create_native_review([
                'product_id' => $product_id,
                'rating' => $rating,
                'title' => $title ?: 'Customer Review',
                'content' => $content,
                'customer_name' => $customer_name,
                'customer_email' => $customer_email,
                'order_id' => $order_id,
                'source' => 'public_review_form',
                'status' => 'pending',
            ]);

            if (is_wp_error($comment_id)) {
                return $comment_id;
            }

            $photo_result = $this->handle_public_review_photos($comment_id, $request);
            if (is_wp_error($photo_result)) {
                // Remove only the new pending comment from this failed submission.
                wp_delete_comment($comment_id, true);
                return $photo_result;
            }

            $photo_urls = is_array($photo_result) ? $photo_result['urls'] : [];
            $attachment_ids = is_array($photo_result) ? $photo_result['attachmentIds'] : [];
            if (!empty($attachment_ids)) {
                update_comment_meta($comment_id, '_legitx_review_photo_ids', array_map('absint', $attachment_ids));
            }

            if (self::public_reviewer_id($customer_email) && get_comment_meta($comment_id, 'verified', true)) {
                $this->update_request_item_for_review($comment_id, $product_id, 0, $customer_email);
            }

            return new WP_REST_Response([
                'success' => true,
                'message' => 'Thanks. Your review has been submitted for approval.',
                'reviewId' => (string) $comment_id,
                'photoCount' => count($photo_urls),
            ], 201);
        }

        public function update_admin_review($request) {
            $comment_id = absint($request['id']);
            $comment = get_comment($comment_id);
            if (!$comment || $comment->comment_type !== 'review') {
                return new WP_Error('legitx_review_not_found', 'Review not found.', ['status' => 404]);
            }

            $params = $this->request_params($request);
            $update = ['comment_ID' => $comment_id];

            if (isset($params['content'])) {
                $update['comment_content'] = wp_kses_post($params['content']);
            }
            if (isset($params['customerName'])) {
                $update['comment_author'] = sanitize_text_field($params['customerName']);
            }
            if (isset($params['customerEmail'])) {
                $email = sanitize_email($params['customerEmail']);
                if (is_email($email)) $update['comment_author_email'] = $email;
            }
            if (isset($params['status'])) {
                $status = sanitize_key($params['status']);
                if ($status === 'approved') {
                    $update['comment_approved'] = '1';
                    update_comment_meta($comment_id, '_legitx_review_status', 'approved');
                    $this->log_review_event('review_approved', $comment_id, ['source' => 'admin']);
                } elseif ($status === 'rejected') {
                    $update['comment_approved'] = '0';
                    update_comment_meta($comment_id, '_legitx_review_status', 'rejected');
                    $this->log_review_event('review_rejected', $comment_id, ['source' => 'admin']);
                } elseif ($status === 'pending') {
                    $update['comment_approved'] = '0';
                    update_comment_meta($comment_id, '_legitx_review_status', 'pending');
                }
            }

            if (count($update) > 1) {
                $updated = wp_update_comment(wp_slash($update), true);
                if (is_wp_error($updated)) return $updated;
            }

            if (isset($params['rating'])) {
                update_comment_meta($comment_id, 'rating', max(1, min(5, absint($params['rating']))));
            }
            if (isset($params['title'])) {
                update_comment_meta($comment_id, '_legitx_review_title', sanitize_text_field($params['title']));
            }
            if (isset($params['moderationNote'])) {
                update_comment_meta($comment_id, '_legitx_moderation_note', sanitize_textarea_field($params['moderationNote']));
            }
            if (isset($params['adminReply'])) {
                update_comment_meta($comment_id, '_legitx_admin_reply', wp_kses_post($params['adminReply']));
            }
            if (isset($params['photoUrls']) || isset($params['mediaUrls'])) {
                $this->sync_review_photo_urls($comment_id, $params['photoUrls'] ?? $params['mediaUrls']);
            }

            $this->clear_product_review_caches((int) $comment->comment_post_ID);
            return new WP_REST_Response($this->map_comment_to_review(get_comment($comment_id)), 200);
        }

        public function delete_admin_review($request) {
            $comment_id = absint($request['id']);
            $comment = get_comment($comment_id);
            if (!$comment || $comment->comment_type !== 'review') {
                return new WP_Error('legitx_review_not_found', 'Review not found.', ['status' => 404]);
            }

            $product_id = (int) $comment->comment_post_ID;
            wp_delete_comment($comment_id, true);
            $this->clear_product_review_caches($product_id);
            $this->log_review_event('review_deleted', $comment_id, ['source' => 'admin', 'product_id' => $product_id]);

            return new WP_REST_Response(['success' => true], 200);
        }

        // Capture the legacy identity before WordPress removes comment metadata.
        public function remember_deleted_legacy_id($comment_id, $comment) {
            if ($comment->comment_type !== 'review' || get_post_type((int) $comment->comment_post_ID) !== 'product') return;
            $legacy_id = (string) get_comment_meta($comment_id, '_legitx_legacy_review_id', true);
            if ($legacy_id !== '') {
                $this->deleting_legacy_ids[$comment_id] = [$legacy_id, (int) $comment->comment_post_ID];
            }
        }

        // Only retire a mirror once the canonical review was successfully deleted.
        // Trashing is reversible and does not discard the legacy evidence.
        public function retire_deleted_legacy_id($comment_id, $comment) {
            if (!isset($this->deleting_legacy_ids[$comment_id])) return;
            [$legacy_id, $product_id] = $this->deleting_legacy_ids[$comment_id];
            unset($this->deleting_legacy_ids[$comment_id]);
            $legacy = get_option(self::LEGACY_OPTION, []);
            if (!is_array($legacy)) return;
            $remaining = array_values(array_filter($legacy, static function ($review) use ($legacy_id, $product_id) {
                return !is_array($review) || (string) ($review['id'] ?? '') !== $legacy_id ||
                    absint($review['productId'] ?? $review['product_id'] ?? 0) !== $product_id;
            }));
            if (count($remaining) !== count($legacy)) update_option(self::LEGACY_OPTION, $remaining, false);
        }

        public function maybe_migrate_legacy_reviews() {
            if (get_option(self::MIGRATION_FLAG)) return;
            if (!current_user_can('manage_options')) return;

            $legacy = get_option(self::LEGACY_OPTION, []);
            if (!is_array($legacy) || empty($legacy)) {
                update_option(self::MIGRATION_FLAG, current_time('mysql'), false);
                return;
            }

            foreach ($legacy as $review) {
                $legacy_id = sanitize_text_field($review['id'] ?? '');
                $product_id = absint($review['productId'] ?? $review['product_id'] ?? 0);
                if (!$legacy_id || !$product_id || get_post_type($product_id) !== 'product') continue;

                $existing = Legitx_Legacy_Review_Lookup::find($product_id, $legacy_id);
                if (!empty($existing)) continue;

                $comment_id = $this->create_native_review([
                    'product_id' => $product_id,
                    'rating' => absint($review['rating'] ?? 5),
                    'title' => sanitize_text_field($review['title'] ?? 'Customer Review'),
                    'content' => wp_kses_post($review['content'] ?? ''),
                    'customer_name' => sanitize_text_field($review['customerName'] ?? $review['customer_name'] ?? 'Customer'),
                    'customer_email' => sanitize_email($review['customerEmail'] ?? $review['customer_email'] ?? ''),
                    'order_id' => absint($review['orderId'] ?? $review['order_id'] ?? 0),
                    'source' => ($review['source'] ?? '') === 'public_review_form' ? 'public_review_form' : 'legacy_option_migration',
                    'status' => sanitize_key($review['status'] ?? 'pending'),
                    'date' => sanitize_text_field($review['date'] ?? ''),
                ]);

                if (!is_wp_error($comment_id)) {
                    update_comment_meta($comment_id, '_legitx_legacy_review_id', $legacy_id);
                    $attachment_ids = array_map('absint', $review['attachmentIds'] ?? []);
                    if (!empty($attachment_ids)) update_comment_meta($comment_id, '_legitx_review_photo_ids', $attachment_ids);
                }
            }

            update_option(self::MIGRATION_FLAG, current_time('mysql'), false);
        }

        public function create_native_review($data) {
            $product_id = absint($data['product_id'] ?? 0);
            if (!$product_id || get_post_type($product_id) !== 'product') {
                return new WP_Error('legitx_invalid_product', 'A valid product is required.', ['status' => 400]);
            }

            $status = sanitize_key($data['status'] ?? 'pending');
            $approved = $status === 'approved' ? '1' : '0';
            if ($status === 'rejected') $approved = '0';
            $email = sanitize_email($data['customer_email'] ?? '');
            $public = ($data['source'] ?? '') === 'public_review_form';
            $user = $email && !$public ? get_user_by('email', $email) : false;
            $user_id = $public ? self::public_reviewer_id($email) : ($user ? (int) $user->ID : 0);
            $verified = (!$public || $user_id) && $this->is_verified_buyer($email, $product_id, $public ? 0 : absint($data['order_id'] ?? 0));
            $date = !empty($data['date']) ? gmdate('Y-m-d H:i:s', strtotime($data['date'])) : current_time('mysql');

            $comment_id = wp_insert_comment(wp_slash([
                'comment_post_ID' => $product_id,
                'comment_author' => sanitize_text_field($data['customer_name'] ?? 'Customer'),
                'comment_author_email' => $email,
                'comment_content' => wp_kses_post($data['content'] ?? ''),
                'comment_type' => 'review',
                'comment_approved' => $approved,
                'comment_date' => $date,
                'comment_date_gmt' => get_gmt_from_date($date),
                'user_id' => $user_id,
            ]));

            if (!$comment_id) {
                return new WP_Error('legitx_review_insert_failed', 'Review could not be saved.', ['status' => 500]);
            }

            update_comment_meta($comment_id, 'rating', max(1, min(5, absint($data['rating'] ?? 5))));
            update_comment_meta($comment_id, 'verified', $verified ? 1 : 0);
            update_comment_meta($comment_id, '_legitx_review_title', sanitize_text_field($data['title'] ?? 'Customer Review'));
            update_comment_meta($comment_id, '_legitx_review_status', $status);
            update_comment_meta($comment_id, '_legitx_review_source', sanitize_key($data['source'] ?? 'legitx'));
            update_comment_meta($comment_id, '_legitx_verified_buyer', $verified ? 1 : 0);
            update_comment_meta($comment_id, '_legitx_verified_source', $verified ? 'woocommerce_order' : 'none');
            if (!$public && !empty($data['order_id'])) update_comment_meta($comment_id, '_legitx_order_id', absint($data['order_id']));
            $this->clear_product_review_caches($product_id);
            $this->log_review_event('review_submitted', $comment_id, ['product_id' => $product_id, 'source' => sanitize_key($data['source'] ?? 'legitx')]);

            return (int) $comment_id;
        }

        private function get_native_reviews($status = 'all') {
            $args = [
                'post_type' => 'product',
                'type' => 'review',
                'status' => $status,
                'number' => 300,
                'orderby' => 'comment_date_gmt',
                'order' => 'DESC',
            ];
            if ($status === 'approve') $args['post_status'] = 'publish';
            $comments = get_comments($args);

            return array_map([$this, 'map_comment_to_review'], is_array($comments) ? $comments : []);
        }

        private function map_comment_to_review($comment) {
            $comment = get_comment($comment);
            if (!$comment) return [];
            $product_id = (int) $comment->comment_post_ID;
            $product = function_exists('wc_get_product') ? wc_get_product($product_id) : null;
            $photo_ids = get_comment_meta($comment->comment_ID, '_legitx_review_photo_ids', true);
            if (!is_array($photo_ids)) $photo_ids = [];
            $photo_urls = [];
            foreach ($photo_ids as $attachment_id) {
                $url = wp_get_attachment_url(absint($attachment_id));
                if ($url) $photo_urls[] = esc_url_raw($url);
            }

            $stored_status = sanitize_key((string) get_comment_meta($comment->comment_ID, '_legitx_review_status', true));
            if ($stored_status === 'rejected') {
                $status = 'rejected';
            } elseif ((string) $comment->comment_approved === '1') {
                $status = 'approved';
            } else {
                $status = 'pending';
            }

            return [
                'id' => (string) $comment->comment_ID,
                'rating' => (int) get_comment_meta($comment->comment_ID, 'rating', true),
                'title' => (string) (get_comment_meta($comment->comment_ID, '_legitx_review_title', true) ?: 'Customer Review'),
                'content' => wp_strip_all_tags($comment->comment_content),
                'productId' => (string) $product_id,
                'product_id' => (string) $product_id,
                'productName' => $product ? $product->get_name() : get_the_title($product_id),
                'productCategory' => $this->product_category_name($product_id),
                'customerName' => $comment->comment_author,
                'customerEmail' => $comment->comment_author_email,
                'orderNumber' => (string) get_comment_meta($comment->comment_ID, '_legitx_order_id', true),
                'isVerified' => (bool) get_comment_meta($comment->comment_ID, 'verified', true),
                'status' => $status,
                'hasPhotos' => !empty($photo_urls),
                'photoUrls' => $photo_urls,
                'mediaUrls' => $photo_urls,
                'attachmentIds' => array_values(array_map('absint', $photo_ids)),
                'date' => mysql2date('Y-m-d', $comment->comment_date),
                'source' => (string) get_comment_meta($comment->comment_ID, '_legitx_review_source', true),
                'moderationNote' => (string) get_comment_meta($comment->comment_ID, '_legitx_moderation_note', true),
                'adminReply' => (string) get_comment_meta($comment->comment_ID, '_legitx_admin_reply', true),
            ];
        }

        private function get_unmigrated_legacy_reviews() {
            // Once migrated, WordPress comments are authoritative. Missing
            // native rows can be intentional deletions, not pending migrations.
            if (get_option(self::MIGRATION_FLAG)) return [];
            $legacy = get_option(self::LEGACY_OPTION, []);
            if (!is_array($legacy) || empty($legacy)) return [];

            $native_legacy_ids = [];
            $comments = get_comments([
                'post_type' => 'product',
                'type' => 'review',
                'status' => 'all',
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Bounded native review lookup for already-migrated legacy identities; uses core cache and query API.
                'meta_key' => '_legitx_legacy_review_id',
                'number' => 300,
            ]);
            foreach ($comments as $comment) {
                $native_legacy_ids[] = (string) get_comment_meta($comment->comment_ID, '_legitx_legacy_review_id', true);
            }

            return array_values(array_filter($legacy, function($review) use ($native_legacy_ids) {
                $legacy_id = (string) ($review['id'] ?? '');
                return $legacy_id && !in_array($legacy_id, $native_legacy_ids, true);
            }));
        }

        private function is_verified_buyer($email, $product_id, $order_id = 0) {
            if ($order_id && function_exists('wc_get_order')) {
                $order = wc_get_order($order_id);
                if ($order && strtolower($order->get_billing_email()) === strtolower($email)) {
                    foreach ($order->get_items() as $item) {
                        if ((int) $item->get_product_id() === (int) $product_id) return true;
                    }
                }
            }

            if (function_exists('wc_customer_bought_product') && $email && $product_id) {
                $user = get_user_by('email', $email);
                return (bool) wc_customer_bought_product($email, $user ? $user->ID : 0, $product_id);
            }
            return false;
        }

        private function product_category_name($product_id) {
            $terms = get_the_terms($product_id, 'product_cat');
            if (is_array($terms) && !empty($terms) && !is_wp_error($terms)) {
                return $terms[0]->name;
            }
            return '';
        }

        private static function public_text($value) {
            return is_string($value) ? $value : '';
        }

        private static function public_reviewer_id($email) {
            $user = wp_get_current_user();
            return $user->ID && strtolower($user->user_email) === strtolower($email) ? (int) $user->ID : 0;
        }

        private function request_params($request) {
            $json = $request->get_json_params();
            if (is_array($json) && !empty($json)) return $json;
            $body = $request->get_body_params();
            return is_array($body) ? $body : [];
        }

        private function handle_public_review_photos($comment_id, $request) {
            $uploads = $request->get_file_params();
            if (empty($uploads['photos'])) return ['urls' => [], 'attachmentIds' => []];
            require_once __DIR__ . '/class-legitx-photo-validation.php';
            $files = Legitx_Photo_Validation::validate($uploads['photos'] ?? null);
            if (is_wp_error($files)) return $files;
            if (!$files) return ['urls' => [], 'attachmentIds' => []];
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/media.php';
            require_once ABSPATH . 'wp-admin/includes/image.php';
            $urls = [];
            $attachment_ids = [];
            foreach ($files as $file) {
                $attachment_id = media_handle_sideload($file, 0, 'LegitX review photo ' . $comment_id);
                if (is_wp_error($attachment_id)) {
                    foreach ($attachment_ids as $created_id) wp_delete_attachment($created_id, true);
                    return $attachment_id;
                }
                update_post_meta($attachment_id, '_legitx_review_id', (string) $comment_id);
                update_post_meta($attachment_id, '_legitx_native_review_id', (int) $comment_id);
                update_post_meta($attachment_id, '_legitx_public_review_photo', '1');
                $url = wp_get_attachment_url($attachment_id);
                if ($url) { $urls[] = esc_url_raw($url); $attachment_ids[] = (int) $attachment_id; }
            }

            return ['urls' => $urls, 'attachmentIds' => $attachment_ids];
        }



        private function sync_review_photo_urls($comment_id, $urls) {
            if (!is_array($urls)) $urls = [];
            $current_ids = get_comment_meta($comment_id, '_legitx_review_photo_ids', true);
            if (!is_array($current_ids)) $current_ids = [];
            $keep_ids = [];
            foreach ($current_ids as $attachment_id) {
                $url = wp_get_attachment_url(absint($attachment_id));
                if ($url && in_array($url, $urls, true)) $keep_ids[] = absint($attachment_id);
            }
            update_comment_meta($comment_id, '_legitx_review_photo_ids', $keep_ids);
        }

        private function clear_product_review_caches($product_id) {
            if (!$product_id) return;
            clean_post_cache($product_id);
            wp_update_comment_count_now($product_id);
            if (class_exists('WC_Comments') && method_exists('WC_Comments', 'clear_transients')) {
                WC_Comments::clear_transients($product_id);
            }
            if (function_exists('wc_delete_product_transients')) {
                wc_delete_product_transients($product_id);
            }
        }

        private function update_request_item_for_review($comment_id, $product_id, $order_id, $email) {
            global $wpdb;
            $requests = $wpdb->prefix . 'legitx_review_requests';
            $items = $wpdb->prefix . 'legitx_review_request_items';
            if (!Legitx_Table_Schema::exists($items) || !Legitx_Table_Schema::exists($requests)) return;

            if ($order_id) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Find current owned, unlinked custom item for verified native review.
                $item_id = $wpdb->get_var($wpdb->prepare("SELECT i.id FROM %i i INNER JOIN %i r ON r.id = i.request_id WHERE i.order_id = %d AND r.customer_email = %s AND i.product_id = %d AND i.review_id IS NULL AND i.status <> 'cancelled' AND r.status <> 'cancelled' ORDER BY i.id DESC LIMIT 1", $items, $requests, $order_id, $email, $product_id));
            } else {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Find current owned, unlinked custom item for verified native review without order hint.
                $item_id = $wpdb->get_var($wpdb->prepare("SELECT i.id FROM %i i INNER JOIN %i r ON r.id = i.request_id WHERE r.customer_email = %s AND i.product_id = %d AND i.review_id IS NULL AND i.status <> 'cancelled' AND r.status <> 'cancelled' ORDER BY i.id DESC LIMIT 1", $items, $requests, $email, $product_id));
            }

            if ($item_id) {
                // Recheck ownership, cancellation and the unlinked state at the write.
                // A verified public review must never replace an existing review link.
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic custom item association rechecks current recipient, cancellation and unlinked state.
                $wpdb->query($wpdb->prepare(
                    "UPDATE %i i INNER JOIN %i r ON r.id = i.request_id
                     SET i.review_id = %d, i.status = %s, i.updated_at = %s
                     WHERE i.id = %d AND i.review_id IS NULL AND i.status <> 'cancelled'
                       AND r.status <> 'cancelled' AND r.customer_email = %s",
                    $items, $requests, $comment_id, 'completed', current_time('mysql', true), (int) $item_id, $email
                ));
            }
        }

        private function log_review_event($event_type, $review_id, $metadata = []) {
            return Legitx_Event_Store::append(null, $event_type, 'review', $review_id, $metadata);
        }
    }
}

$GLOBALS['legitx_native_review_core'] = new Legitx_Native_Review_Core();
