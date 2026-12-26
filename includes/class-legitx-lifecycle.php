<?php
/** Stop plugin-owned recurring processors without deleting store data. */
if (!defined('ABSPATH')) exit;

final class Legitx_Lifecycle {
    public static function deactivate($network_deactivating = false) {
        if ($network_deactivating && is_multisite()) {
            // Action Scheduler queues are per-site. Page through sites to avoid a large allocation.
            $offset = 0;
            do {
                $ids = get_sites(['fields' => 'ids', 'number' => 100, 'offset' => $offset, 'orderby' => 'id', 'order' => 'ASC']);
                foreach ($ids as $id) {
                    switch_to_blog($id);
                    try {
                        self::stop_processors();
                    } finally {
                        restore_current_blog();
                    }
                }
                $offset += count($ids);
            } while (count($ids) === 100);
            return;
        }
        self::stop_processors();
    }

    public static function privacy_policy() {
        if (!function_exists('wp_add_privacy_policy_content')) return;
        wp_add_privacy_policy_content(
            'LegitX Reviews',
            '<p>' . esc_html__('This site may use LegitX Reviews to collect product reviews, author names, emails, ratings and optional photos. Review requests use WooCommerce order and product details. Approved reviews and their photos may be publicly visible. Review requests, rewards and notifications use the configured WordPress mail service. The store administrator manages review, request and media retention. Personal-data erasure can remove direct identifiers and diagnostic details while retaining transaction and review history. Contact the store for information about personal data requests.', 'legitx-reviews') . '</p>'
        );
    }

    private static function stop_processors() {
        wp_clear_scheduled_hook('legitx_reviews_redact_expired_event_payloads');
        foreach (['legitx_reviews_process_due_requests', 'legitx_reviews_process_due_reminders'] as $hook) {
            if (function_exists('as_unschedule_all_actions')) {
                as_unschedule_all_actions($hook, [], 'legitx-reviews');
            }
            wp_clear_scheduled_hook($hook);
        }
    }
}
