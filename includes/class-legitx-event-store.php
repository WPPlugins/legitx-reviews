<?php
/** Append-only write access to the plugin-owned review event table. */
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/class-legitx-table-schema.php';

final class Legitx_Event_Store {
    public static function append($request_id, $event_type, $object_type = null, $object_id = null, $metadata = [], $utc = false) {
        global $wpdb;
        $table = $wpdb->prefix . 'legitx_review_events';
        if (!Legitx_Table_Schema::exists($table)) return false;
        $type = sanitize_key($event_type);
        $json = wp_json_encode($metadata);
        if ($type === '' || $json === false) return false;
        // Preserve historical event-specific clock conventions. Event rows
        // are never cached, replayed or used as a substitute for authorization.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Append-only custom event write; cache cannot replace a checked mutation.
        $result = $wpdb->insert($table, [
            'request_id' => $request_id ? absint($request_id) : null,
            'object_type' => $object_type ? sanitize_key($object_type) : null,
            'object_id' => $object_id ? absint($object_id) : null,
            'event_type' => $type,
            'metadata' => $json,
            'created_at' => $utc ? current_time('mysql', true) : current_time('mysql'),
        ], ['%d', '%s', '%d', '%s', '%s', '%s']);
        if ($result === false) {
            // Report only a bounded event type, never SQL, customer data or tokens.
            do_action('legitx_event_write_failed', $type);
            return false;
        }
        return true;
    }
}
