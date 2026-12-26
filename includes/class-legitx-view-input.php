<?php
/**
 * Typed inputs for read-only admin navigation, filters, notices and link presentation.
 * Never use these methods to authorize or process a state-changing action.
 */
if (!defined('ABSPATH')) exit;

final class Legitx_View_Input {
    private const GET_KEYS = [
        'page', 'legitx_products_page', 'legitx_products_search', 'legitx_recovery',
        'legitx_smtp_saved', 'legitx_smtp_error', 'legitx_protection_result', 'legitx_mail_failure_cleared', 'legitx_templates_saved', 'legitx_test_sent', 'legitx_rewards_saved',
        'legitx_import', 'legitx_import_msg', 'legitx_reviews_reset', 'legitx_reviews_deleted', 'legitx_reviews_remaining', 'legitx_review_moderated', 'legitx_review_status', 'legitx_view_review',
        'legitx_privacy_saved', 'legitx_automation_saved', 'legitx_sent', 'legitx_failed', 'legitx_skipped', 'legitx_due_result', 'legitx_due_request',
        'legitx_reminders_sent', 'legitx_reminders_failed', 'legitx_reminders_skipped',
        'legitx_reminder_delay_saved', 'legitx_view_events', 'legitx_test_email',
        'legitx_display_saved', 'legitx_display_reset', 'legitx_queue_result', 'legitx_queue_order', 'legitx_processor_error',
    ];

    private static function get($key) {
        if (!in_array($key, self::GET_KEYS, true)) return null;
        // These allowlisted parameters only select a view/filter or show a notice.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only GET input; all writes have separate authorization.
        return isset($_GET[$key]) && is_string($_GET[$key]) ? sanitize_text_field(wp_unslash($_GET[$key])) : null;
    }

    public static function has($key) { return self::get($key) !== null; }
    public static function key($key, $default = '') {
        $value = self::get($key);
        return $value === null ? $default : sanitize_key($value);
    }
    public static function text($key, $default = '') {
        $value = self::get($key);
        return $value === null ? $default : $value;
    }
    public static function integer($key, $default = 0) {
        $value = self::get($key);
        return $value === null ? $default : absint($value);
    }

    private static function marker($key) {
        // This controls presentation only. The landing controller independently
        // authenticates signed links and verifies its submission nonce.
        if (!in_array($key, ['legitx_request_id', 'legitx_request_token'], true)) return '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Presentation marker only; not authorization.
        return isset($_REQUEST[$key]) && (is_string($_REQUEST[$key]) || is_int($_REQUEST[$key])) ? sanitize_text_field(wp_unslash((string) $_REQUEST[$key])) : '';
    }

    public static function is_review_link() {
        return !empty(self::marker('legitx_request_id')) || !empty(self::marker('legitx_request_token'));
    }

    public static function review_link_id() { return absint(self::marker('legitx_request_id')); }
}
