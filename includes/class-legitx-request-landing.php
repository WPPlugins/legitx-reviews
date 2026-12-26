<?php
/**
 * Customer-facing request landing and review capture flow.
 */

if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/class-legitx-event-store.php';

require_once __DIR__ . '/class-legitx-table-schema.php';

if (!class_exists('Legitx_Request_Landing')) {
    class Legitx_Request_Landing {
        private static $authorized_request_id = 0;
        private static $active_review = null;
        private static $active_photos = null;
        private static $photo_upload_failed = false;

        // Only the verified landing handler can establish this context.
        public static function authorized_request_id() {
            return self::$authorized_request_id;
        }

        public static function is_active_review($review) {
            return is_array($review) && self::$active_review !== null
                && ($review['source'] ?? '') === 'request_landing'
                && ($review['id'] ?? '') === self::$active_review['id']
                && ($review['requestId'] ?? '') === self::$active_review['requestId']
                && ($review['productId'] ?? '') === self::$active_review['productId'];
        }

        public static function active_photos() {
            return self::$active_review !== null ? self::$active_photos : null;
        }

        public static function mark_photo_upload_failed() {
            if (self::$active_review !== null) self::$photo_upload_failed = true;
        }

        public function __construct() {
            add_action('template_redirect', [$this, 'maybe_render_landing']);
        }

        private static function positive_id($value) {
            // Only canonical decimal identifiers in the platform integer range are accepted.
            if ((!is_string($value) && !is_int($value)) || !preg_match('/^[1-9][0-9]*$/D', (string) $value)) return 0;
            $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            return $number === false ? 0 : $number;
        }

        public function maybe_render_landing() {
            // The resolver supplies an integer; browser values are strings. Do not strip
            // malformed characters into a different valid request ID.
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- positive_id strictly validates decimal format and integer range.
            $raw_id = isset($_REQUEST['legitx_request_id']) && (is_string($_REQUEST['legitx_request_id']) || is_int($_REQUEST['legitx_request_id'])) ? wp_unslash($_REQUEST['legitx_request_id']) : '';
            $request_id = self::positive_id($raw_id);
            if (!$request_id) return;

            // Request IDs are predictable; customers must present the signed token.
            // Keep ID-only links available to administrators for support and testing.
            if (!current_user_can('manage_options')) {
                $token = isset($_REQUEST['legitx_request_token']) && is_string($_REQUEST['legitx_request_token']) ? sanitize_text_field(wp_unslash($_REQUEST['legitx_request_token'])) : '';
                $token_request = ($token && class_exists('Legitx_Request_Token')) ? Legitx_Request_Token::resolve($token) : null;
                if (!$token_request || absint($token_request['id'] ?? 0) !== $request_id) {
                    $this->render_page('Review request unavailable', '<p>This review request link is invalid or no longer available.</p>', 403);
                }
            }

            $request = $this->get_request($request_id);
            if (!$request || ($request['status'] ?? '') === 'cancelled') {
                $this->render_page('Review request not found', '<p>This review request is no longer available.</p>', 404);
            }

            self::$authorized_request_id = $request_id;
            $message = '';
            $error = '';
            $method = isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : '';
            if ($method === 'POST') {
                // Verify the request-specific nonce before reading the POST submission marker.
                // handle_submit also independently checks it before permitting any writes.
                if (!isset($_POST['_wpnonce']) || !is_string($_POST['_wpnonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_wpnonce'])), 'legitx_submit_request_review_' . $request_id)) {
                    $error = 'Security check failed. Please reload the request link and try again.';
                } elseif (isset($_POST['legitx_submit_request_review']) && is_string($_POST['legitx_submit_request_review']) && sanitize_text_field(wp_unslash($_POST['legitx_submit_request_review'])) === '1') {
                    $result = $this->handle_submit($request);
                    if (!empty($result['success'])) $message = $result['message'];
                    else $error = $result['message'] ?? 'The review could not be submitted.';
                    $request = $this->get_request($request_id);
                }
            }

            $items = $this->get_request_items($request_id);
            $html = $this->render_landing_html($request, $items, $message, $error);
            $this->render_page('Leave a review', $html, 200);
        }

        private function handle_submit($request) {
            $request_id = absint($request['id'] ?? 0);
            if (!$request_id || !isset($_POST['_wpnonce']) || !is_string($_POST['_wpnonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_wpnonce'])), 'legitx_submit_request_review_' . $request_id)) {
                return ['success' => false, 'message' => 'Security check failed. Please reload the request link and try again.'];
            }

            if (($request['status'] ?? '') === 'cancelled') return ['success' => false, 'message' => 'This review request has been cancelled.'];
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- positive_id rejects noncanonical and overflowing identifiers.
            $raw_product = isset($_POST['product_id']) && is_string($_POST['product_id']) ? wp_unslash($_POST['product_id']) : '';
            $product_id = self::positive_id($raw_product);
            if (!$product_id) return ['success' => false, 'message' => 'Invalid product.'];
            if (class_exists('Legitx_Native_Review_Core')) {
                $allowed = Legitx_Native_Review_Core::request_review_permission($product_id, $request);
                if (is_wp_error($allowed)) return ['success' => false, 'message' => $allowed->get_error_message()];
            }
            if (!$this->product_belongs_to_request($request_id, $product_id)) {
                return ['success' => false, 'message' => 'That product is not part of this review request.'];
            }

            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact allowlist, not lossy text normalization.
            $rating_input = isset($_POST['rating']) && is_string($_POST['rating']) ? wp_unslash($_POST['rating']) : '';
            $rating = in_array($rating_input, ['1', '2', '3', '4', '5'], true) ? (int) $rating_input : 0;
            $title = sanitize_text_field(wp_unslash(is_string($_POST['title'] ?? null) ? $_POST['title'] : ''));
            $content = trim(wp_strip_all_tags(wp_unslash(is_string($_POST['content'] ?? null) ? $_POST['content'] : '')));
            $customer_name = sanitize_text_field(wp_unslash(is_string($_POST['customer_name'] ?? null) ? $_POST['customer_name'] : ''));
            if ($customer_name === '') $customer_name = sanitize_text_field($request['customer_name'] ?? 'Customer');
            $customer_email = sanitize_email($request['customer_email'] ?? '');

            if (strlen($customer_name) > 200 || strlen($title) > 200 || strlen($content) > 10000) {
                return ['success' => false, 'message' => 'Review fields exceed their allowed length.'];
            }
            if ($rating < 1 || $content === '') {
                return ['success' => false, 'message' => 'Please choose a rating and write a short review.'];
            }
            if ($title === '') $title = 'Verified customer review';

            // Validate optional uploads before creating a review, so malformed files do not cause silent photo loss.
            $photos = [];
            // PHP's upload structure is not form text. Validate it without changing opaque temp paths.
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Strict shape/type check here, file type, size and uploaded-file provenance checked by Legitx_Photo_Validation.
            $raw_photos = array_key_exists('legitx_review_photos', $_FILES) ? $_FILES['legitx_review_photos'] : null;
            if (array_key_exists('legitx_review_photos', $_FILES)) {
                if (!is_array($raw_photos) || !$raw_photos) return ['success' => false, 'message' => 'A photo upload was invalid or incomplete.'];
                require_once __DIR__ . '/class-legitx-photo-validation.php';
                $photos = Legitx_Photo_Validation::validate($raw_photos);
                if (is_wp_error($photos)) return ['success' => false, 'message' => $photos->get_error_message()];
            }

            $product_name = 'Product';
            if (function_exists('wc_get_product')) {
                $product = wc_get_product($product_id);
                if ($product) $product_name = $product->get_name();
            }

            // The moderation queue and rewards use native WooCommerce reviews.
            // Create the canonical review before reporting a successful submission.
            $core = $GLOBALS['legitx_native_review_core'] ?? null;
            if (!is_object($core) || !method_exists($core, 'create_native_review')) {
                return ['success' => false, 'message' => 'Reviews are temporarily unavailable. Please try again later.'];
            }
            global $wpdb;
            $items_table = $wpdb->prefix . 'legitx_review_request_items';
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Public signed request submission must validate the current item before accepting a review.
            $item = $wpdb->get_row($wpdb->prepare('SELECT id, status, review_id FROM %i WHERE request_id = %d AND product_id = %d LIMIT 1', $items_table, $request_id, $product_id), ARRAY_A);
            if (!$item || $item['status'] === 'completed' || !empty($item['review_id'])) {
                return ['success' => false, 'message' => 'A review has already been submitted for this item.'];
            }
            $native_id = $core->create_native_review([
                'product_id' => $product_id,
                'rating' => $rating,
                'title' => $title,
                'content' => $content,
                'customer_name' => $customer_name,
                'customer_email' => $customer_email,
                'order_id' => absint($request['order_id'] ?? 0),
                'source' => 'request_landing',
                'status' => 'pending',
            ]);
            if (is_wp_error($native_id) || !$native_id) {
                return ['success' => false, 'message' => 'The review could not be saved. Please try again.'];
            }

            // Compare-and-set the request item before any legacy hooks or email notifications.
            // Concurrent submissions may create a temporary pending comment; only one can link it.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional custom item write links one verified review, not a cached record.
            $linked = $wpdb->update($items_table,
                ['review_id' => (int) $native_id, 'status' => 'completed', 'updated_at' => current_time('mysql', true)],
                ['id' => (int) $item['id'], 'review_id' => null, 'status' => $item['status']],
                ['%d', '%s', '%s'], ['%d', '%d', '%s']);
            if ($linked !== 1) {
                wp_delete_comment($native_id, true);
                return ['success' => false, 'message' => 'This item could not be linked to your review. Please reload the request.'];
            }

            $review_id = 'req-' . $request_id . '-' . $product_id . '-' . time();
            update_comment_meta($native_id, '_legitx_legacy_review_id', $review_id);
            $reviews = get_option('legitx_legacy_reviews', []);
            if (!is_array($reviews)) $reviews = [];

            $review = [
                'id' => $review_id,
                'rating' => $rating,
                'title' => $title,
                'content' => $content,
                'productId' => (string) $product_id,
                'product_id' => (string) $product_id,
                'productName' => $product_name,
                'customerName' => $customer_name,
                'customerEmail' => $customer_email,
                'orderNumber' => '#' . absint($request['order_id'] ?? 0),
                'isVerified' => true,
                'status' => 'pending',
                'hasPhotos' => false,
                'photoUrls' => [],
                'mediaUrls' => [],
                'attachmentIds' => [],
                'date' => current_time('Y-m-d'),
                'source' => 'request_landing',
                'requestId' => (string) $request_id,
            ];
            array_unshift($reviews, $review);
            self::$active_review = $review;
            self::$active_photos = $photos;
            self::$photo_upload_failed = false;
            try {
                update_option('legitx_legacy_reviews', $reviews, false);
            } finally {
                self::$active_review = null;
                self::$active_photos = null;
            }

            // Existing upload and notification hooks enrich the legacy entry.
            // Copy its uploaded attachment IDs onto the canonical review.
            $saved_reviews = get_option('legitx_legacy_reviews', []);
            foreach ((array) $saved_reviews as $saved_review) {
                if (($saved_review['id'] ?? '') !== $review_id) continue;
                $attachment_ids = array_values(array_filter(array_map('absint', (array) ($saved_review['attachmentIds'] ?? []))));
                if ($attachment_ids) update_comment_meta($native_id, '_legitx_review_photo_ids', $attachment_ids);
                break;
            }
            $this->maybe_mark_request_completed($request_id);
            $this->log_event($request_id, 'review_submitted_from_request', 'product', $product_id, ['review_id' => $review_id, 'rating' => $rating]);

            $message = 'Thanks. Your verified review has been submitted for approval.';
            if (self::$photo_upload_failed) $message .= ' Your photos could not be attached. Please contact the store if you would like to add them.';
            self::$photo_upload_failed = false;
            return ['success' => true, 'message' => $message];
        }

        private function render_landing_html($request, $items, $message = '', $error = '') {
            $request_id = absint($request['id'] ?? 0);
            $customer_name = esc_html($request['customer_name'] ?: 'there');
            $html = '<div class="legitx-request-card">';
            $html .= '<h1>How was your order?</h1>';
            $html .= '<p class="legitx-muted">Hi ' . $customer_name . ', thanks for your order. Choose an item below and leave a quick verified review.</p>';
            if ($error) $html .= '<div class="legitx-alert legitx-error">' . esc_html($error) . '</div>';

            $pending_items = array_values(array_filter($items, function($item) { return ($item['status'] ?? '') !== 'completed'; }));
            if (empty($pending_items)) {
                $name = trim(sanitize_text_field($request['customer_name'] ?? ''));
                $first_name = preg_split('/\s+/', $name)[0] ?? '';
                $greeting = $first_name !== '' ? sprintf('You’re all set, %s!', $first_name) : 'You’re all set!';
                $thanks = count($items) === 1 ? 'Thank you for taking the time to submit your verified product review—we’ve received your feedback.' : 'Thank you for taking the time to submit your verified product reviews—we’ve received your feedback.';
                $html .= '<div class="legitx-alert legitx-success">' . esc_html($greeting . ' ' . $thanks) . '</div>';
                if (strpos($message, 'Your photos could not be attached.') !== false) {
                    $html .= '<div class="legitx-alert legitx-error">Your photos could not be attached. Please contact the store if you would like to add them.</div>';
                }
                $html .= '</div>';
                return $html;
            }

            if ($message) $html .= '<div class="legitx-alert legitx-success">' . esc_html($message) . '</div>';
            foreach ($pending_items as $item) {
                $product_id = absint($item['product_id'] ?? 0);
                $product_name = 'Product #' . $product_id;
                $product_image = '';
                if (function_exists('wc_get_product')) {
                    $product = wc_get_product($product_id);
                    if ($product) {
                        $product_name = $product->get_name();
                        $image_id = $product->get_image_id();
                        if ($image_id) $product_image = wp_get_attachment_image_url($image_id, 'thumbnail');
                    }
                }

                $html .= '<div class="legitx-product-review">';
                if ($product_image) $html .= '<img src="' . esc_url($product_image) . '" alt="" />';
                $html .= '<div class="legitx-product-body">';
                $html .= '<h2>' . esc_html($product_name) . '</h2>';
                $html .= '<form method="post">';
                $html .= wp_nonce_field('legitx_submit_request_review_' . $request_id, '_wpnonce', true, false);
                $html .= '<input type="hidden" name="legitx_request_id" value="' . esc_attr((string) $request_id) . '" />';
                $html .= '<input type="hidden" name="product_id" value="' . esc_attr((string) $product_id) . '" />';
                $html .= '<label>Your name<input type="text" name="customer_name" value="' . esc_attr($request['customer_name'] ?? '') . '" /></label>';
                $html .= '<label>Rating<select name="rating" required><option value="5">5 stars</option><option value="4">4 stars</option><option value="3">3 stars</option><option value="2">2 stars</option><option value="1">1 star</option></select></label>';
                $html .= '<label>Review title<input type="text" name="title" placeholder="Great product" /></label>';
                $html .= '<label>Your review<textarea name="content" rows="5" required placeholder="Tell us what you liked, what could be better, or how you used it."></textarea></label>';
                $html .= '<button type="submit" name="legitx_submit_request_review" value="1">Submit verified review</button>';
                $html .= '</form></div></div>';
            }
            $html .= '</div>';
            return $html;
        }

        private function landing_allowed_html() {
            return [
                'div' => ['class' => true],
                'p' => ['class' => true],
                'h1' => [],
                'h2' => [],
                'img' => ['src' => true, 'alt' => true],
                'form' => ['method' => true],
                'input' => ['type' => true, 'id' => true, 'name' => true, 'value' => true, 'placeholder' => true],
                'label' => [],
                'select' => ['name' => true, 'required' => true],
                'option' => ['value' => true],
                'textarea' => ['name' => true, 'rows' => true, 'required' => true, 'placeholder' => true],
                'button' => ['type' => true, 'name' => true, 'value' => true],
            ];
        }

        private function render_page($title, $content, $status = 200) {
            status_header($status);
            nocache_headers();
            header('Referrer-Policy: no-referrer');
            $site_name = get_bloginfo('name');
            echo '<!doctype html><html ';
            language_attributes();
            echo '><head><meta charset="' . esc_attr(get_bloginfo('charset')) . '"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . esc_html($title) . ' - ' . esc_html($site_name) . '</title>';
            add_action('wp_enqueue_scripts', static function () {
                wp_enqueue_style('legitx-request-landing', plugin_dir_url(__DIR__) . 'assets/request-landing.css', [], '3.6.24');
            }, 1000);
            wp_enqueue_script('legitx-request-landing', plugin_dir_url(__DIR__) . 'assets/request-landing.js', [], '3.6.24', true);
            wp_head();
            echo '</head><body><main class="legitx-wrap">' . wp_kses($content, $this->landing_allowed_html()) . '</main>';
            wp_footer();
            echo '</body></html>';
            exit;
        }

        private function get_request($request_id) {
            global $wpdb;
            $table = $wpdb->prefix . 'legitx_review_requests';
            if (!Legitx_Table_Schema::exists($table)) return null;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Signed request authorization requires current custom request and cancellation state.
            return $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id = %d LIMIT 1', $table, absint($request_id)), ARRAY_A);
        }

        private function get_request_items($request_id) {
            global $wpdb;
            $table = $wpdb->prefix . 'legitx_review_request_items';
            if (!Legitx_Table_Schema::exists($table)) return [];
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Request landing reads current custom items to avoid stale completion and privacy state.
            return $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE request_id = %d ORDER BY id ASC', $table, absint($request_id)), ARRAY_A);
        }

        private function product_belongs_to_request($request_id, $product_id) {
            global $wpdb;
            $table = $wpdb->prefix . 'legitx_review_request_items';
            if (!$product_id || !Legitx_Table_Schema::exists($table)) return false;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Current custom item membership is an authorization check, not a cacheable display query.
            return (bool) $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE request_id = %d AND product_id = %d LIMIT 1', $table, absint($request_id), absint($product_id)));
        }

        private function maybe_mark_request_completed($request_id) {
            global $wpdb;
            $items = $wpdb->prefix . 'legitx_review_request_items';
            $requests = $wpdb->prefix . 'legitx_review_requests';
            if (!Legitx_Table_Schema::exists($items)) return;
            if (!Legitx_Table_Schema::exists($requests)) return;
            // A single guarded transition cannot interpret a failed COUNT as zero,
            // complete an empty request, or resurrect a cancelled request.
            $request_id = absint($request_id);
            $now = current_time('mysql', true);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic completion requires nonempty all-complete custom items; do not cache writes.
            $updated = $wpdb->query($wpdb->prepare(
                "UPDATE %i SET status = %s, completed_at = %s, updated_at = %s
                 WHERE id = %d AND status NOT IN ('completed', 'cancelled')
                 AND EXISTS (SELECT 1 FROM %i WHERE request_id = %d)
                 AND NOT EXISTS (SELECT 1 FROM %i WHERE request_id = %d AND status <> %s)",
                $requests, 'completed', $now, $now, $request_id, $items, $request_id, $items, $request_id, 'completed'
            ));
            if ($updated === 1) $this->log_event($request_id, 'request_completed', 'request', $request_id, []);
        }

        private function log_event($request_id, $event_type, $object_type = null, $object_id = null, $metadata = []) {
            return Legitx_Event_Store::append($request_id, $event_type, $object_type, $object_id, $metadata);
        }
    }
}

new Legitx_Request_Landing();
