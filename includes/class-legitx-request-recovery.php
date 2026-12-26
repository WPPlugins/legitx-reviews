<?php
/** Recover a specifically selected legacy request review without resending email. */
if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/class-legitx-view-input.php';
require_once __DIR__ . '/class-legitx-legacy-review-lookup.php';
if (!class_exists('Legitx_Request_Recovery')) {
class Legitx_Request_Recovery {
    public function __construct() {
        add_action('admin_post_legitx_recover_request_review', [$this, 'handle']);
        add_action('legitx_admin_tab_content_after_root', [$this, 'render']);
    }
    public function render($page) {
        if ($page !== 'legitx-reviews-requests' || !current_user_can('manage_options')) return;
        if (Legitx_View_Input::has('legitx_recovery')) {
            $result = Legitx_View_Input::key('legitx_recovery');
            $messages = ['recovered'=>'Review recovered into moderation.', 'linked'=>'Existing review linked to its request.', 'not_found'=>'No unique eligible legacy review was found.', 'error'=>'Recovery could not be completed.'];
            if (isset($messages[$result])) echo '<div class="notice notice-info"><p>' . esc_html($messages[$result]) . '</p></div>';
        }
        echo '<details><summary>Recover a legacy request review</summary><p>Enter the request ID to recover one previously submitted review without sending email.</p><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('legitx_recover_request_review');
        echo '<input type="hidden" name="action" value="legitx_recover_request_review"><label>Request ID <input type="number" name="request_id" min="1" required></label> <button type="submit" class="button">Recover review</button></form></details>';
    }
    public function handle() {
        if (!current_user_can('manage_options')) wp_die('Insufficient permissions.');
        check_admin_referer('legitx_recover_request_review');
        $result = $this->recover(absint($_POST['request_id'] ?? 0));
        wp_safe_redirect(add_query_arg(['page'=>'legitx-reviews-requests','legitx_recovery'=>$result], admin_url('admin.php'))); exit;
    }
    public function recover($request_id) {
        global $wpdb;
        $request_id = absint($request_id);
        $legacy = get_option('legitx_legacy_reviews', []);
        if (!$request_id || !is_array($legacy)) return 'not_found';
        $matches = array_values(array_filter($legacy, function($review) use ($request_id) {
            return is_array($review) && ($review['source'] ?? '') === 'request_landing' && absint($review['requestId'] ?? 0) === $request_id && !empty($review['id']);
        }));
        if (count($matches) !== 1) return 'not_found';
        $review = $matches[0];
        $product_id = absint($review['productId'] ?? $review['product_id'] ?? 0);
        $legacy_id = sanitize_text_field($review['id']);
        $requests = $wpdb->prefix . 'legitx_review_requests';
        $items = $wpdb->prefix . 'legitx_review_request_items';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Recovery must verify current custom request ownership and review link before mutation.
        $row = $wpdb->get_row($wpdb->prepare("SELECT r.order_id, r.customer_email, i.id AS item_id, i.review_id, i.status FROM %i r INNER JOIN %i i ON i.request_id = r.id WHERE r.id = %d AND i.product_id = %d LIMIT 1", $requests, $items, $request_id, $product_id), ARRAY_A);
        if (!$row || empty($row['customer_email']) || $row['status'] !== 'completed' || strtolower(sanitize_email($review['customerEmail'] ?? '')) !== strtolower(sanitize_email($row['customer_email']))) return 'not_found';
        if (!empty($row['review_id'])) return 'linked';
        $existing = Legitx_Legacy_Review_Lookup::find($product_id, $legacy_id);
        $comment_id = !empty($existing) ? absint($existing[0]->comment_ID) : 0;
        $created = !$comment_id;
        if ($created) {
            $core = $GLOBALS['legitx_native_review_core'] ?? null;
            if (!is_object($core) || !method_exists($core, 'create_native_review')) return 'error';
            $comment_id = $core->create_native_review(['product_id'=>$product_id, 'rating'=>absint($review['rating'] ?? 0), 'title'=>sanitize_text_field($review['title'] ?? ''), 'content'=>wp_kses_post($review['content'] ?? ''), 'customer_name'=>sanitize_text_field($review['customerName'] ?? ''), 'customer_email'=>sanitize_email($row['customer_email']), 'order_id'=>absint($row['order_id']), 'source'=>'request_landing', 'status'=>'pending', 'date'=>sanitize_text_field($review['date'] ?? '')]);
            if (is_wp_error($comment_id) || !$comment_id) return 'error';
            update_comment_meta($comment_id, '_legitx_legacy_review_id', $legacy_id);
            $photos = array_values(array_filter(array_map('absint', (array)($review['attachmentIds'] ?? []))));
            if ($photos) update_comment_meta($comment_id, '_legitx_review_photo_ids', $photos);
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional custom item update links only an unlinked review.
        $linked = $wpdb->update($items, ['review_id'=>(int)$comment_id], ['id'=>absint($row['item_id']), 'review_id'=>null], ['%d'], ['%d','%d']);
        if ($linked === false || $linked === 0) return 'error';
        return $created ? 'recovered' : 'linked';
    }
}}
new Legitx_Request_Recovery();
