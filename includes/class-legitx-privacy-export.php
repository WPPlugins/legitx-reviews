<?php
/** Personal-data exports for plugin-managed records, using WordPress privacy tools. */
if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/class-legitx-table-schema.php';

final class Legitx_Privacy_Export {
    const PAGE_SIZE = 50;

    public static function register($exporters) {
        foreach ([
            'requests' => [__('LegitX review requests', 'legitx-reviews'), 'requests'],
            'items' => [__('LegitX review request items', 'legitx-reviews'), 'items'],
            'events' => [__('LegitX review request events', 'legitx-reviews'), 'events'],
            'legacy' => [__('LegitX legacy reviews', 'legitx-reviews'), 'legacy'],
            'review-meta' => [__('LegitX product reviews', 'legitx-reviews'), 'review_meta'],
        ] as $key => [$name, $method]) {
            $exporters['legitx-' . $key] = ['exporter_friendly_name' => $name, 'callback' => [self::class, $method]];
        }
        return $exporters;
    }

    private static function offset($page) { return (max(1, absint($page)) - 1) * self::PAGE_SIZE; }
    private static function empty_result() { return ['data' => [], 'done' => true]; }

    private static function table_exists($table) {
        global $wpdb;
        return Legitx_Table_Schema::exists($table);
    }

    private static function result($rows, $group, $label, $fields) {
        $data = [];
        foreach ($rows as $row) {
            $values = [];
            foreach ($fields as $key => $name) {
                if (isset($row[$key]) && is_scalar($row[$key])) $values[] = ['name' => $name, 'value' => (string) $row[$key]];
            }
            $data[] = ['group_id' => $group, 'group_label' => $label, 'item_id' => $group . '-' . $row['id'], 'data' => $values];
        }
        return ['data' => $data, 'done' => count($rows) < self::PAGE_SIZE];
    }

    public static function requests($email, $page = 1) {
        global $wpdb;
        $email = sanitize_email($email);
        if (!is_email($email)) return self::empty_result();
        $table = $wpdb->prefix . 'legitx_review_requests';
        if (!self::table_exists($table)) return self::empty_result();
        // The signed token, raw failure message and unrelated administrator data are not exported.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Confirmed privacy export reads current scoped and paginated custom request records.
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT id,order_id,customer_id,customer_email,customer_name,status,scheduled_at,sent_at,completed_at,created_at FROM %i WHERE customer_email = %s ORDER BY id ASC LIMIT %d OFFSET %d',
            $table, $email, self::PAGE_SIZE, self::offset($page)
        ), ARRAY_A);
        return self::result((array) $rows, 'legitx-requests', 'Review requests', [
            'id'=>'Request ID', 'order_id'=>'Order ID', 'customer_id'=>'Customer ID', 'customer_email'=>'Email', 'customer_name'=>'Name',
            'status'=>'Status', 'scheduled_at'=>'Scheduled at', 'sent_at'=>'Sent at', 'completed_at'=>'Completed at', 'created_at'=>'Created at',
        ]);
    }

    public static function items($email, $page = 1) {
        global $wpdb;
        $email = sanitize_email($email);
        if (!is_email($email)) return self::empty_result();
        $requests = $wpdb->prefix . 'legitx_review_requests';
        $items = $wpdb->prefix . 'legitx_review_request_items';
        if (!self::table_exists($requests) || !self::table_exists($items)) return self::empty_result();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Confirmed privacy export reads current scoped and paginated custom item records.
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT i.id,i.request_id,i.order_id,i.product_id,i.variation_id,i.review_id,i.status,i.created_at,i.updated_at FROM %i i INNER JOIN %i r ON r.id = i.request_id WHERE r.customer_email = %s ORDER BY i.id ASC LIMIT %d OFFSET %d',
            $items, $requests, $email, self::PAGE_SIZE, self::offset($page)
        ), ARRAY_A);
        return self::result((array) $rows, 'legitx-items', 'Review request items', [
            'request_id'=>'Request ID','order_id'=>'Order ID','product_id'=>'Product ID','variation_id'=>'Variation ID',
            'review_id'=>'Review ID','status'=>'Status','created_at'=>'Created at','updated_at'=>'Updated at',
        ]);
    }

    public static function events($email, $page = 1) {
        global $wpdb;
        $email = sanitize_email($email);
        if (!is_email($email)) return self::empty_result();
        $requests = $wpdb->prefix . 'legitx_review_requests';
        $events = $wpdb->prefix . 'legitx_review_events';
        if (!self::table_exists($requests) || !self::table_exists($events)) return self::empty_result();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Confirmed privacy export reads current scoped and paginated custom event summaries.
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT e.id,e.request_id,e.event_type,e.created_at FROM %i e INNER JOIN %i r ON r.id = e.request_id WHERE r.customer_email = %s ORDER BY e.id ASC LIMIT %d OFFSET %d',
            $events, $requests, $email, self::PAGE_SIZE, self::offset($page)
        ), ARRAY_A);
        // Arbitrary diagnostic metadata may contain other people's addresses or transport details.
        return self::result((array) $rows, 'legitx-events', 'Review request events', [
            'request_id'=>'Request ID','event_type'=>'Event','created_at'=>'Created at',
        ]);
    }

    public static function legacy($email, $page = 1) {
        $email = sanitize_email($email);
        if (!is_email($email)) return self::empty_result();
        $reviews = get_option('legitx_legacy_reviews', []);
        if (!is_array($reviews)) return self::empty_result();
        $matches = [];
        foreach ($reviews as $key => $review) {
            if (!is_array($review)) continue;
            $author_email = $review['customerEmail'] ?? $review['customer_email'] ?? '';
            if (!is_string($author_email) || strcasecmp($email, $author_email) !== 0) continue;
            $matches[] = [
                'id' => (string) ($review['id'] ?? $key),
                'name' => $review['customerName'] ?? $review['customer_name'] ?? '',
                'email' => $author_email,
                'title' => $review['title'] ?? '',
                'content' => $review['content'] ?? '',
                'rating' => $review['rating'] ?? '',
                'product_id' => $review['productId'] ?? $review['product_id'] ?? '',
                'status' => $review['status'] ?? '',
                'date' => $review['date'] ?? '',
                'photos' => implode("\n", array_filter((array) ($review['photoUrls'] ?? []), 'is_string')),
            ];
        }
        return self::result(array_slice($matches, self::offset($page), self::PAGE_SIZE), 'legitx-legacy', 'Legacy review records', [
            'name'=>'Name','email'=>'Email','title'=>'Title','content'=>'Review','rating'=>'Rating','product_id'=>'Product ID',
            'status'=>'Status','date'=>'Date','photos'=>'Photo URLs',
        ]);
    }

    public static function review_meta($email, $page = 1) {
        $email = sanitize_email($email);
        if (!is_email($email)) return self::empty_result();
        $comments = get_comments([
            'author_email' => $email, 'type' => 'review', 'post_type' => 'product', 'status' => 'any',
            'number' => self::PAGE_SIZE, 'offset' => self::offset($page), 'orderby' => 'comment_ID', 'order' => 'ASC',
        ]);
        $rows = [];
        foreach ((array) $comments as $comment) {
            if (!isset($comment->comment_author_email) || strcasecmp($email, $comment->comment_author_email) !== 0
                || 'review' !== $comment->comment_type || 'product' !== get_post_type($comment->comment_post_ID)) continue;
            $id = (int) $comment->comment_ID;
            $photos = [];
            foreach ((array) get_comment_meta($id, '_legitx_review_photo_ids', true) as $attachment_id) {
                $url = wp_get_attachment_url(absint($attachment_id));
                if ($url) $photos[] = $url;
            }
            $rows[] = [
                'id'=>$id, 'name'=>$comment->comment_author, 'email'=>$comment->comment_author_email,
                'content'=>$comment->comment_content, 'product_id'=>$comment->comment_post_ID,
                'date'=>$comment->comment_date, 'status'=>$comment->comment_approved,
                'url'=>$comment->comment_author_url, 'ip'=>$comment->comment_author_IP,
                'user_id'=>$comment->user_id, 'agent'=>$comment->comment_agent,
                'title'=>get_comment_meta($id, '_legitx_review_title', true), 'rating'=>get_comment_meta($id, 'rating', true),
                'order_id'=>get_comment_meta($id, '_legitx_order_id', true), 'verified'=>get_comment_meta($id, 'verified', true),
                'source'=>get_comment_meta($id, '_legitx_review_source', true), 'photos'=>implode("\n", $photos),
            ];
        }
        $result = self::result($rows, 'legitx-review-meta', 'Product review details', [
            'name'=>'Name','email'=>'Email','content'=>'Review','product_id'=>'Product ID','date'=>'Date','status'=>'Status',
            'url'=>'Author URL','ip'=>'IP address','user_id'=>'User ID','agent'=>'User agent',
            'title'=>'Title','rating'=>'Rating','order_id'=>'Order ID','verified'=>'Verified buyer','source'=>'Source','photos'=>'Photo URLs',
        ]);
        $result['done'] = count((array) $comments) < self::PAGE_SIZE;
        return $result;
    }
}
