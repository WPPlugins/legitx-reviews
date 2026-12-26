<?php
/** Request-local existence checks for LegitX-owned SQL tables. */
if (!defined('ABSPATH')) exit;

final class Legitx_Table_Schema {
    private static $existing = [];

    public static function exists($table) {
        global $wpdb;
        // Never cache records, negative schema checks, or results across HTTP requests.
        // Include the current database object and full prefixed name for multisite.
        $key = spl_object_id($wpdb) . ':' . $table;
        if (isset(self::$existing[$key])) return true;
        // WordPress has no API for custom table existence. Positive results are memoized above.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared schema lookup with request-local cache.
        $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
        if ($found !== $table) return false;
        self::$existing[$key] = true;
        return true;
    }
}
