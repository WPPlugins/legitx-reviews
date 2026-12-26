<?php
/** Opt-in retention of diagnostic payloads without deleting request or transaction history. */
if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/class-legitx-view-input.php';
require_once __DIR__ . '/class-legitx-table-schema.php';

final class Legitx_Privacy_Retention {
    const OPTION = 'legitx_event_payload_retention_days';
    const HOOK = 'legitx_reviews_redact_expired_event_payloads';
    const ALLOWED_DAYS = [0, 30, 90, 180, 365];
    const BATCH_SIZE = 500;

    public static function register() {
        add_action('init', [self::class, 'schedule']);
        add_action(self::HOOK, [self::class, 'process']);
        add_action('admin_post_legitx_save_privacy_retention', [self::class, 'save']);
        add_action('legitx_admin_tab_content', [self::class, 'render'], 20);
    }

    public static function days() {
        $value = (int) get_option(self::OPTION, 0);
        return in_array($value, self::ALLOWED_DAYS, true) ? $value : 0;
    }

    public static function schedule() {
        $scheduled = wp_next_scheduled(self::HOOK);
        if (!self::days()) {
            if ($scheduled) wp_clear_scheduled_hook(self::HOOK);
            return;
        }
        if (!$scheduled) wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::HOOK);
    }

    public static function process() {
        global $wpdb;
        $days = self::days();
        if (!$days) return 0;
        $table = $wpdb->prefix . 'legitx_review_events';
        if (!Legitx_Table_Schema::exists($table)) return 0;
        $cutoff = gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS);
        // The event row, timestamp, event type and order/review references are preserved.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded opt-in privacy redaction of custom events is a mutation.
        $count = $wpdb->query($wpdb->prepare(
            'UPDATE %i SET metadata = NULL, ip_hash = NULL, user_agent_hash = NULL WHERE created_at < %s AND (metadata IS NOT NULL OR ip_hash IS NOT NULL OR user_agent_hash IS NOT NULL) ORDER BY id ASC LIMIT %d',
            $table, $cutoff, self::BATCH_SIZE
        ));
        return false === $count ? 0 : (int) $count;
    }

    public static function save() {
        if (!current_user_can('manage_options')) wp_die(esc_html__('Insufficient permissions.', 'legitx-reviews'));
        check_admin_referer('legitx_save_privacy_retention');
        $raw = isset($_POST['retention_days']) && is_string($_POST['retention_days']) ? sanitize_text_field(wp_unslash($_POST['retention_days'])) : '';
        if (!in_array($raw, array_map('strval', self::ALLOWED_DAYS), true)) wp_die(esc_html__('Choose an available retention period.', 'legitx-reviews'));
        update_option(self::OPTION, (int) $raw, false);
        self::schedule();
        wp_safe_redirect(add_query_arg(['page' => 'legitx-reviews-settings', 'legitx_privacy_saved' => '1'], admin_url('admin.php')));
        exit;
    }

    public static function render($page = '') {
        if ($page !== 'legitx-reviews-settings' || !current_user_can('manage_options')) return;
        legitx_native_card_open(__('Privacy and retention', 'legitx-reviews'));
        echo '<p>' . esc_html__('Review, request and WooCommerce transaction records are preserved. Choose whether to automatically redact old diagnostic payloads and IP/user-agent hashes. Event summaries remain. The default is no automatic redaction of existing records.', 'legitx-reviews') . '</p>';
        if (Legitx_View_Input::has('legitx_privacy_saved')) echo '<div class="notice notice-success inline"><p>' . esc_html__('Privacy retention settings saved.', 'legitx-reviews') . '</p></div>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('legitx_save_privacy_retention');
        echo '<input type="hidden" name="action" value="legitx_save_privacy_retention">';
        echo '<label for="legitx-retention-days">' . esc_html__('Diagnostic payload retention', 'legitx-reviews') . '</label> ';
        echo '<select id="legitx-retention-days" name="retention_days">';
        foreach (self::ALLOWED_DAYS as $days) {
            if ($days) {
                /* translators: %d: Number of days to retain diagnostic payloads. */
                $label = sprintf(__('%d days', 'legitx-reviews'), $days);
            } else {
                $label = __('Retain until manually managed', 'legitx-reviews');
            }
            echo '<option value="' . esc_attr((string) $days) . '" ' . selected(self::days(), $days, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select>';
        echo '<p>' . esc_html__('Redaction runs in batches when WP-Cron executes. Store administrators can also process confirmed personal-data erasure requests through the WordPress Privacy tools. Review content, media files and transaction records may need additional review.', 'legitx-reviews') . '</p>';
        submit_button(__('Save privacy settings', 'legitx-reviews'));
        echo '</form>';
        legitx_native_card_close();
    }
}
