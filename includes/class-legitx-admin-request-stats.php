<?php
/** Aggregate counts for the admin UI; never used for sending or eligibility decisions. */
if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/class-legitx-table-schema.php';

final class Legitx_Admin_Request_Stats {
    public static function read($table) {
        global $wpdb;
        $empty = ['sent' => 0, 'failed' => 0, 'scheduled' => 0, 'due_now' => 0, 'reminded' => 0, 'completed' => 0];
        if ($table !== $wpdb->prefix . 'legitx_review_requests' || !Legitx_Table_Schema::exists($table)) return $empty;
        // One fresh aggregate instead of independent COUNT scans. This is a
        // display snapshot, not a cached source of truth for the mail processors.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned queue aggregate has no core CRUD equivalent; the time-sensitive due count must reflect current state.
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT COUNT(CASE WHEN status = %s THEN 1 END) AS sent,
                    COUNT(CASE WHEN status = %s THEN 1 END) AS failed,
                    COUNT(CASE WHEN status = %s THEN 1 END) AS scheduled,
                    COUNT(CASE WHEN status = %s AND scheduled_at <= %s THEN 1 END) AS due_now,
                    COUNT(CASE WHEN reminder_number > %d THEN 1 END) AS reminded,
                    COUNT(CASE WHEN status = %s THEN 1 END) AS completed FROM %i",
            'sent', 'failed', 'scheduled', 'scheduled', current_time('mysql', true), 0, 'completed', $table
        ), ARRAY_A);
        if (!is_array($row)) return $empty;
        foreach ($empty as $key => $value) $empty[$key] = max(0, (int) ($row[$key] ?? 0));
        return $empty;
    }

    /** Bounded admin projection, intentionally uncached because rows contain PII. */
    public static function queue_rows() {
        global $wpdb;
        $requests = $wpdb->prefix . 'legitx_review_requests';
        $items = $wpdb->prefix . 'legitx_review_request_items';
        if (!Legitx_Table_Schema::exists($requests) || !Legitx_Table_Schema::exists($items)) return null;
        // Select the newest 200 requests first; the indexed item lookup is
        // evaluated only for displayed requests, not the entire queue.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bound the private queue projection to 200 indexed requests; persistent caching would retain customer identifiers and stale status.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT r.*, (SELECT COUNT(*) FROM %i i WHERE i.request_id = r.id) AS item_count
             FROM (SELECT * FROM %i ORDER BY created_at DESC, id DESC LIMIT 200) r
             ORDER BY r.created_at DESC, r.id DESC", $items, $requests
        ), ARRAY_A);
        return is_array($rows) && empty($wpdb->last_error) ? $rows : null;
    }

    public static function weekly() {
        global $wpdb;
        $table = $wpdb->prefix . 'legitx_review_requests';
        if (!Legitx_Table_Schema::exists($table)) return [];
        $today = gmdate('Y-m-d');
        $start = gmdate('Y-m-d', strtotime($today . ' -6 weeks'));
        $end = gmdate('Y-m-d', strtotime($today . ' +1 week'));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Date-bounded aggregate on the custom queue; fresh counts reflect changes without persistent cache invalidation across senders.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT FLOOR(DATEDIFF(created_at, %s) / 7) AS bucket, COUNT(*) AS c
             FROM %i WHERE created_at >= %s AND created_at < %s
             GROUP BY bucket", $start, $table, $start, $end
        ), ARRAY_A);
        $counts = array_fill(0, 7, 0);
        foreach ((array) $rows as $row) {
            $bucket = (int) $row['bucket'];
            if (isset($counts[$bucket])) $counts[$bucket] = (int) $row['c'];
        }
        $weeks = [];
        foreach ($counts as $i => $count) {
            $weeks[] = ['label' => date_i18n('M j', strtotime($start . ' +' . $i . ' weeks')), 'count' => $count];
        }
        return $weeks;
    }

    /** Real sent requests and those with at least one existing linked review. */
    public static function conversion() {
        global $wpdb;
        $requests = $wpdb->prefix . 'legitx_review_requests';
        $items = $wpdb->prefix . 'legitx_review_request_items';
        if (!Legitx_Table_Schema::exists($requests) || !Legitx_Table_Schema::exists($items)) {
            return ['sent' => 0, 'converted' => 0, 'rate' => null];
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom request/item join with core review existence check; fresh conversion total reflects review deletion and state changes.
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT COUNT(*) AS sent,
                    COUNT(CASE WHEN EXISTS (SELECT 1 FROM %i i INNER JOIN %i c ON c.comment_ID = i.review_id AND c.comment_type = 'review' WHERE i.request_id = r.id) THEN 1 END) AS converted
             FROM %i r WHERE r.sent_at IS NOT NULL", $items, $wpdb->comments, $requests
        ), ARRAY_A);
        $sent = (int) ($row['sent'] ?? 0);
        $converted = (int) ($row['converted'] ?? 0);
        return ['sent' => $sent, 'converted' => $converted, 'rate' => $sent ? round(100 * $converted / $sent) : null];
    }
}
