<?php
/** Read-only review metrics. No identity, review text, or authorization data is cached. */
if (!defined('ABSPATH')) exit;

final class Legitx_Admin_Review_Stats {
    private const CACHE_GROUP = 'legitx_admin_review_stats';
    private const TTL = 60;

    public static function invalidate_meta($meta_id, $comment_id, $key) {
        if (in_array($key, ['rating', 'verified', '_legitx_review_status', '_legitx_review_photo_ids'], true)) {
            wp_cache_set_last_changed(self::CACHE_GROUP);
        }
    }

    private static function cache_key($metric) {
        // Core comment/post generations handle insert, moderation, deletion and
        // product changes. Relevant comment-meta hooks handle rating/flag updates.
        global $wpdb;
        return $metric . ':' . md5($wpdb->prefix . '|' . wp_cache_get_last_changed('comment') .
            '|' . wp_cache_get_last_changed('posts') . '|' . wp_cache_get_last_changed(self::CACHE_GROUP));
    }

    public static function pending() {
        global $wpdb;
        // Reuse the full dashboard snapshot if already available, but do
        // not build it solely for a navigation badge.
        $counts = wp_cache_get(self::cache_key('counts-v1'), self::CACHE_GROUP);
        if (is_array($counts)) return $counts['pending'];
        $key = self::cache_key('pending-v1');
        $cached = wp_cache_get($key, self::CACHE_GROUP);
        if ($cached !== false) return (int) $cached;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- One product-review aggregate excludes rejected metadata; cached with comment/posts/meta generations and a short TTL.
        $value = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM %i c INNER JOIN %i p ON p.ID = c.comment_post_ID AND p.post_type = 'product'
             WHERE c.comment_type = 'review' AND c.comment_approved = '0'
             AND NOT EXISTS (SELECT 1 FROM %i cm WHERE cm.comment_id = c.comment_ID AND cm.meta_key = '_legitx_review_status' AND cm.meta_value = 'rejected')",
            $wpdb->comments, $wpdb->posts, $wpdb->commentmeta
        ));
        if ($value !== null && empty($wpdb->last_error)) wp_cache_set($key, (int) $value, self::CACHE_GROUP, self::TTL);
        return (int) $value;
    }

    public static function counts() {
        global $wpdb;
        $key = self::cache_key('counts-v1');
        $cached = wp_cache_get($key, self::CACHE_GROUP);
        if (is_array($cached)) return $cached;

        // Count each review once even if duplicate flag metadata exists. The
        // product restriction matches the native review list and count APIs.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Distinct multi-flag aggregate avoids repeated metadata queries; generation-based cache is stored below.
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT COUNT(DISTINCT CASE WHEN cm.meta_key = '_legitx_review_status' AND cm.meta_value = 'rejected' THEN c.comment_ID END) AS rejected,
                    COUNT(DISTINCT CASE WHEN c.comment_approved = '0' AND cm.meta_key = '_legitx_review_status' AND cm.meta_value = 'rejected' THEN c.comment_ID END) AS rejected_pending,
                    COUNT(DISTINCT CASE WHEN cm.meta_key = '_legitx_review_photo_ids' AND cm.meta_value NOT IN ('', 'a:0:{}') THEN c.comment_ID END) AS with_photos,
                    COUNT(DISTINCT CASE WHEN c.comment_approved = '1' AND cm.meta_key = '_legitx_review_photo_ids' AND cm.meta_value NOT IN ('', 'a:0:{}') THEN c.comment_ID END) AS approved_photos,
                    COUNT(DISTINCT CASE WHEN cm.meta_key = 'verified' AND cm.meta_value = '1' THEN c.comment_ID END) AS verified,
                    COUNT(DISTINCT CASE WHEN c.comment_approved = '1' AND cm.meta_key = 'verified' AND cm.meta_value = '1' THEN c.comment_ID END) AS approved_verified
             FROM %i c INNER JOIN %i p ON p.ID = c.comment_post_ID AND p.post_type = 'product'
             INNER JOIN %i cm ON cm.comment_id = c.comment_ID
             WHERE c.comment_type = 'review' AND cm.meta_key IN ('_legitx_review_status', '_legitx_review_photo_ids', 'verified')",
            $wpdb->comments, $wpdb->posts, $wpdb->commentmeta
        ), ARRAY_A);
        $aggregate_ok = is_array($row) && empty($wpdb->last_error);
        $stats = [
            'total' => (int) get_comments(['type' => 'review', 'post_type' => 'product', 'status' => 'any', 'count' => true]),
            'approved' => (int) get_comments(['type' => 'review', 'post_type' => 'product', 'status' => 'approve', 'count' => true]),
            'pending' => (int) get_comments(['type' => 'review', 'post_type' => 'product', 'status' => 'hold', 'count' => true]),
            'rejected' => 0, 'with_photos' => 0, 'approved_photos' => 0, 'verified' => 0, 'approved_verified' => 0,
        ];
        if (!$aggregate_ok) return $stats; // Do not cache a failed aggregate.
        foreach (['rejected', 'with_photos', 'approved_photos', 'verified', 'approved_verified'] as $field) {
            $stats[$field] = max(0, (int) ($row[$field] ?? 0));
        }
        $stats['pending'] = max(0, $stats['pending'] - (int) ($row['rejected_pending'] ?? 0));
        if (empty($wpdb->last_error)) wp_cache_set($key, $stats, self::CACHE_GROUP, self::TTL);
        return $stats;
    }

    public static function ratings() {
        global $wpdb;
        $key = self::cache_key('ratings-v1');
        $cached = wp_cache_get($key, self::CACHE_GROUP);
        if (is_array($cached)) return $cached;
        // One grouped aggregate supplies both the average and the histogram.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Single approved-rating histogram and average; result is cached and invalidated on review changes.
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT AVG(cm.meta_value) AS average, COUNT(*) AS total,
                    COUNT(CASE WHEN cm.meta_value = '5' THEN 1 END) AS star5,
                    COUNT(CASE WHEN cm.meta_value = '4' THEN 1 END) AS star4,
                    COUNT(CASE WHEN cm.meta_value = '3' THEN 1 END) AS star3,
                    COUNT(CASE WHEN cm.meta_value = '2' THEN 1 END) AS star2,
                    COUNT(CASE WHEN cm.meta_value = '1' THEN 1 END) AS star1
             FROM %i cm INNER JOIN %i c ON c.comment_ID = cm.comment_id
             INNER JOIN %i p ON p.ID = c.comment_post_ID AND p.post_type = 'product'
             WHERE cm.meta_key = 'rating' AND c.comment_type = 'review' AND c.comment_approved = '1'",
            $wpdb->commentmeta, $wpdb->comments, $wpdb->posts
        ), ARRAY_A);
        $total = (int) ($row['total'] ?? 0);
        $pct = [];
        for ($star = 5; $star >= 1; $star--) {
            $pct[$star] = $total ? round(100 * (int) ($row['star' . $star] ?? 0) / $total) : 0;
        }
        $result = ['average' => (float) ($row['average'] ?? 0), 'breakdown' => $pct];
        if (is_array($row) && empty($wpdb->last_error)) wp_cache_set($key, $result, self::CACHE_GROUP, self::TTL);
        return $result;
    }

    public static function weekly() {
        global $wpdb;
        $today = gmdate('Y-m-d');
        $key = self::cache_key('weekly-v1:' . $today . ':' . get_locale());
        $cached = wp_cache_get($key, self::CACHE_GROUP);
        if (is_array($cached)) return $cached;
        $start = gmdate('Y-m-d', strtotime($today . ' -7 weeks'));
        $end = gmdate('Y-m-d', strtotime($today . ' +1 week'));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Date-bounded weekly aggregate avoids materializing reviews; generation-based locale/date cache.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT FLOOR(DATEDIFF(comment_date, %s) / 7) AS bucket, COUNT(*) AS c
             FROM %i WHERE comment_type = 'review' AND comment_date >= %s AND comment_date < %s
             GROUP BY bucket", $start, $wpdb->comments, $start, $end
        ), ARRAY_A);
        $counts = array_fill(0, 8, 0);
        foreach ((array) $rows as $row) {
            $bucket = (int) $row['bucket'];
            if (isset($counts[$bucket])) $counts[$bucket] = (int) $row['c'];
        }
        $weeks = [];
        foreach ($counts as $i => $count) {
            $weeks[] = ['label' => date_i18n('M j', strtotime($start . ' +' . $i . ' weeks')), 'count' => $count];
        }
        if (is_array($rows) && empty($wpdb->last_error)) wp_cache_set($key, $weeks, self::CACHE_GROUP, self::TTL);
        return $weeks;
    }

    public static function top_products($limit = 8) {
        global $wpdb;
        $limit = max(1, min(50, absint($limit)));
        $key = self::cache_key('products-v1:' . $limit);
        $cached = wp_cache_get($key, self::CACHE_GROUP);
        if (is_array($cached)) return $cached;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Top product aggregate requires grouping ratings and review counts; bounded result and generation cache.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT c.comment_post_ID AS product_id, COUNT(*) AS review_count, AVG(CAST(cm.meta_value AS DECIMAL(3,1))) AS avg_rating
             FROM %i c INNER JOIN %i cm ON cm.comment_id = c.comment_ID AND cm.meta_key = 'rating'
             INNER JOIN %i p ON p.ID = c.comment_post_ID AND p.post_type = 'product'
             WHERE c.comment_type = 'review' AND c.comment_approved = '1'
             GROUP BY c.comment_post_ID ORDER BY review_count DESC, product_id ASC LIMIT %d",
            $wpdb->comments, $wpdb->commentmeta, $wpdb->posts, $limit
        ));
        if (is_array($rows) && empty($wpdb->last_error)) wp_cache_set($key, $rows, self::CACHE_GROUP, self::TTL);
        return (array) $rows;
    }
}

add_action('added_comment_meta', ['Legitx_Admin_Review_Stats', 'invalidate_meta'], 10, 3);
add_action('updated_comment_meta', ['Legitx_Admin_Review_Stats', 'invalidate_meta'], 10, 3);
add_action('deleted_comment_meta', ['Legitx_Admin_Review_Stats', 'invalidate_meta'], 10, 3);
