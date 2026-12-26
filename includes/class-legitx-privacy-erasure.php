<?php
/** Anonymize plugin-managed personal data through WordPress's confirmed erasure workflow. */
if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/class-legitx-table-schema.php';

final class Legitx_Privacy_Erasure {
    const PAGE_SIZE = 50;

    public static function register($erasers) {
        // Process product reviews explicitly before the core comment eraser.
        return [
            'legitx-requests' => ['eraser_friendly_name' => __('LegitX review requests', 'legitx-reviews'), 'callback' => [self::class, 'requests']],
            'legitx-legacy' => ['eraser_friendly_name' => __('LegitX legacy reviews', 'legitx-reviews'), 'callback' => [self::class, 'legacy']],
            'legitx-review-meta' => ['eraser_friendly_name' => __('LegitX product reviews', 'legitx-reviews'), 'callback' => [self::class, 'review_meta']],
        ] + $erasers;
    }

    private static function result($removed = false, $retained = false, $messages = [], $done = true) {
        return ['items_removed' => $removed, 'items_retained' => $retained, 'messages' => $messages, 'done' => $done];
    }

    private static function table_exists($table) {
        global $wpdb;
        return Legitx_Table_Schema::exists($table);
    }

    private static function email($email) {
        return is_string($email) && is_email($email) ? sanitize_email($email) : '';
    }

    public static function requests($email, $page = 1) {
        global $wpdb;
        $email = self::email($email);
        if (!$email) return self::result();
        $requests = $wpdb->prefix . 'legitx_review_requests';
        $items = $wpdb->prefix . 'legitx_review_request_items';
        $events = $wpdb->prefix . 'legitx_review_events';
        if (!self::table_exists($requests)) return self::result();
        $has_items = self::table_exists($items);
        $has_events = self::table_exists($events);

        // Always take the first remaining batch: successfully erased rows no longer match.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Confirmed personal-data erasure must enumerate current custom request ownership in bounded batches.
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT id, customer_email, status FROM %i WHERE customer_email = %s ORDER BY id ASC LIMIT %d',
            $requests, $email, self::PAGE_SIZE
        ), ARRAY_A);
        if (!is_array($rows) || !empty($wpdb->last_error)) {
            return self::result(false, true, [__('LegitX could not read review request records. Please retry.', 'legitx-reviews')]);
        }
        if (!$rows) return self::result();
        $removed = false;
        $failed = false;
        foreach ($rows as $row) {
            if (strcasecmp($email, (string) $row['customer_email']) !== 0) { $failed = true; continue; }
            $id = absint($row['id']);
            if (!$id) { $failed = true; continue; }
            // Remove diagnostic payloads first, while the email still identifies these records.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Confirmed personal-data erasure updates plugin-owned event fields, not a core entity.
            if ($has_events && false === $wpdb->update($events, ['metadata' => null, 'ip_hash' => null, 'user_agent_hash' => null], ['request_id' => $id])) {
                $failed = true;
                continue;
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Confirmed personal-data erasure conditionally cancels plugin-owned items.
            if ($has_items && false === $wpdb->query($wpdb->prepare(
                'UPDATE %i SET status = %s, updated_at = %s WHERE request_id = %d AND status <> %s',
                $items, 'cancelled', current_time('mysql', true), $id, 'completed'
            ))) {
                $failed = true;
                continue;
            }
            // Keep order/product references for deduplication and transaction history, not direct identity.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Confirmed personal-data erasure atomically redacts current custom request identity.
            $updated = $wpdb->update($requests, [
                'customer_email' => '', 'customer_name' => null, 'customer_id' => null,
                'failure_message' => null, 'failure_code' => null,
                'status' => $row['status'] === 'completed' ? 'completed' : 'cancelled',
                'updated_at' => current_time('mysql', true),
            ], ['id' => $id, 'customer_email' => $row['customer_email']]);
            if ($updated === 1) $removed = true;
            else $failed = true;
        }
        $messages = [__('LegitX retains request, order and product references and event summaries for transaction history and duplicate prevention. WooCommerce order and coupon records are not altered by this eraser.', 'legitx-reviews')];
        if ($failed) $messages[] = __('Some LegitX request records could not be fully anonymized. Please retry or review them manually.', 'legitx-reviews');
        // Stop on error rather than repeatedly attempting the same unerasable row.
        return self::result($removed, true, $messages, $failed || count($rows) < self::PAGE_SIZE);
    }

    public static function legacy($email, $page = 1) {
        $email = self::email($email);
        if (!$email) return self::result();
        $reviews = get_option('legitx_legacy_reviews', []);
        if (!is_array($reviews)) return self::result();
        $changed = 0;
        $retain = array_fill_keys(['id', 'rating', 'title', 'content', 'productId', 'product_id', 'productName', 'isVerified', 'status', 'date', 'source'], true);
        foreach ($reviews as $key => $review) {
            if (!is_array($review)) continue;
            $author_email = $review['customerEmail'] ?? $review['customer_email'] ?? '';
            if (!is_string($author_email) || strcasecmp($email, $author_email) !== 0) continue;
            // Preserve review text and deduplication identity; remove direct customer/order and photo associations.
            $reviews[$key] = array_intersect_key($review, $retain) + [
                'customerName' => __('Anonymous', 'legitx-reviews'), 'customerEmail' => '',
                'hasPhotos' => false, 'photoUrls' => [], 'mediaUrls' => [], 'attachmentIds' => [],
            ];
            if (++$changed >= self::PAGE_SIZE) break;
        }
        if (!$changed) return self::result();
        if (!update_option('legitx_legacy_reviews', $reviews, false)) {
            return self::result(false, true, [__('LegitX legacy review anonymization could not be saved. Please retry.', 'legitx-reviews')]);
        }
        return self::result(true, true, [__('Legacy review text, ratings and historical review IDs are retained. Review text and uploaded media files may contain personal information and require merchant review.', 'legitx-reviews')], $changed < self::PAGE_SIZE);
    }

    public static function review_meta($email, $page = 1) {
        global $wpdb;
        $email = self::email($email);
        if (!$email) return self::result();
        // WooCommerce excludes product reviews from generic core comment queries.
        // Always fetch the first remaining batch because anonymized rows stop matching.
        $comments = get_comments([
            'author_email' => $email, 'type' => 'review', 'post_type' => 'product', 'status' => 'any',
            'number' => self::PAGE_SIZE, 'orderby' => 'comment_ID', 'order' => 'ASC',
        ]);
        if (!is_array($comments) || !empty($wpdb->last_error)) {
            return self::result(false, true, [__('LegitX could not read product reviews. Please retry.', 'legitx-reviews')]);
        }
        if (!$comments) return self::result();
        $events = $wpdb->prefix . 'legitx_review_events';
        $has_events = self::table_exists($events);
        $removed = false;
        $failed = false;
        $vetoed = false;
        foreach ($comments as $comment) {
            if (!isset($comment->comment_author_email) || strcasecmp($email, $comment->comment_author_email) !== 0
                || 'review' !== $comment->comment_type || 'product' !== get_post_type($comment->comment_post_ID)) {
                $failed = true;
                continue;
            }
            $id = absint($comment->comment_ID);
            if (!$id) { $failed = true; continue; }
            $identity = [
                'comment_author' => __('Anonymous', 'legitx-reviews'),
                'comment_author_email' => '', 'comment_author_IP' => '', 'comment_agent' => '',
                'comment_author_url' => '', 'user_id' => 0,
            ];
            // Respect the same site policy veto used by WordPress's comment eraser.
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Existing WordPress privacy policy hook.
            $approval = apply_filters('wp_anonymize_comment', true, $comment, $identity);
            if (true !== $approval) { $vetoed = true; continue; }
            // Remove identifying metadata first; keep the email available for retry if this fails.
            $row_failed = false;
            foreach (['_legitx_order_id', '_legitx_review_photo_ids', '_legitx_moderation_note', '_legitx_admin_reply'] as $key) {
                if (!metadata_exists('comment', $id, $key)) continue;
                if (delete_comment_meta($id, $key)) $removed = true;
                else $row_failed = true;
            }
            if ($has_events) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Confirmed review erasure redacts plugin-owned diagnostic payloads.
                $updated = $wpdb->update($events, ['metadata' => null, 'ip_hash' => null, 'user_agent_hash' => null], ['object_type' => 'review', 'object_id' => $id]);
                if (false === $updated) $row_failed = true;
                elseif ($updated > 0) $removed = true;
            }
            if ($row_failed) { $failed = true; continue; }
            // As in core, update only identity columns, without firing moderation/reward hooks.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Compare-and-update current review identity after confirmed erasure without firing moderation/reward hooks; clean_comment_cache follows success.
            $updated = $wpdb->update($wpdb->comments, $identity, [
                'comment_ID' => $id, 'comment_author_email' => $comment->comment_author_email, 'comment_type' => 'review',
            ]);
            if (1 === $updated) {
                clean_comment_cache($id);
                $removed = true;
            } else {
                $failed = true;
            }
        }
        $messages = [__('LegitX retains review text, rating, moderation status, issued reward history and media library files; review those for any additional personal information.', 'legitx-reviews')];
        if ($vetoed) $messages[] = __('A site privacy filter prevented anonymization of some product reviews. Please review them manually.', 'legitx-reviews');
        if ($failed) $messages[] = __('Some LegitX product reviews could not be fully anonymized. Please retry or review them manually.', 'legitx-reviews');
        // Stop if an unerasable row would otherwise repeatedly appear in the first batch.
        return self::result($removed, true, $messages, $failed || $vetoed || count($comments) < self::PAGE_SIZE);
    }
}
