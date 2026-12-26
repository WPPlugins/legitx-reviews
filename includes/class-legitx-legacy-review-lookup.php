<?php
/** Native duplicate lookup used by legacy migration and individually authorized recovery. */
if (!defined('ABSPATH')) exit;
final class Legitx_Legacy_Review_Lookup {
    public static function find($product_id, $legacy_id) {
        // Bounded to one product and one result. Use the core comment API,
        // not an independently cached lookup that could mask a new review.
        return get_comments([
            'post_id' => absint($product_id),
            'type' => 'review',
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Product-scoped native identity lookup with at most one result prevents legacy migration duplicates.
            'meta_key' => '_legitx_legacy_review_id',
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Exact legacy ID comparison on the bounded product lookup prevents duplicate migration.
            'meta_value' => $legacy_id,
            'number' => 1,
            'status' => 'any',
        ]);
    }
}
