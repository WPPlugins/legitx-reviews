<?php
/** Completed-order scheduling only; shared by the WooCommerce hook and explicit admin recovery. */
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/class-legitx-table-schema.php';
require_once __DIR__ . '/class-legitx-event-store.php';

final class Legitx_Request_Queue {
    public static function schedule($order_id, $order, $settings) {
        if (!class_exists('WooCommerce') || !function_exists('wc_get_order')) return 'woocommerce_unavailable';
        if (empty($settings['enabled'])) return 'automation_disabled';
        if (($settings['trigger_status'] ?? '') !== 'completed') return 'unsupported_trigger';
        if (!$order) $order = wc_get_order($order_id);
        if (!is_a($order, 'WC_Order') || absint($order->get_id()) !== absint($order_id)) return 'order_not_found';
        if ($order->get_status() !== 'completed') return 'order_not_completed';
        $email = sanitize_email($order->get_billing_email());
        if (!is_email($email)) return 'invalid_recipient';
        global $wpdb;
        $requests = $wpdb->prefix . 'legitx_review_requests';
        $items = $wpdb->prefix . 'legitx_review_request_items';
        $events = $wpdb->prefix . 'legitx_review_events';
        // Repair absent tables only. Repeated dbDelta calls on every completed order are unnecessary.
        if (!Legitx_Table_Schema::exists($requests) || !Legitx_Table_Schema::exists($items) || !Legitx_Table_Schema::exists($events)) {
            LegitXMaster::create_request_tables();
            if (!Legitx_Table_Schema::exists($requests) || !Legitx_Table_Schema::exists($items) || !Legitx_Table_Schema::exists($events)) return 'schema_unavailable';
        }
        // One fresh indexed order-level read instead of one duplicate lookup per product.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fresh custom item identity prevents duplicate scheduling; a cached lookup could enqueue already-requested products.
        $existing = $wpdb->get_col($wpdb->prepare(
            'SELECT product_id FROM %i WHERE order_id = %d AND reminder_number = 0', $items, $order_id
        ));
        if (!is_array($existing) || !empty($wpdb->last_error)) return 'queue_read_failed';
        $existing = array_fill_keys(array_map('absint', $existing), true);
        $excluded = $settings['excluded_product_ids'] ?? [];
        $eligible = [];
        $duplicate = false;
        $already_reviewed = false;
        $excluded_any = false;
        foreach ($order->get_items() as $item) {
            $product = absint($item->get_product_id());
            $variation = absint($item->get_variation_id());
            if (!$product) continue;
            if (in_array($product, $excluded, true) || ($variation && in_array($variation, $excluded, true))) {
                $excluded_any = true; continue;
            }
            if (isset($existing[$product])) { $duplicate = true; continue; }
            if (isset($eligible[$product])) continue;
            if (self::already_reviewed($email, $product)) { $already_reviewed = true; continue; }
            $eligible[$product] = $variation;
        }
        if (!$eligible) {
            $reason = $duplicate ? 'already_queued' : ($already_reviewed ? 'already_reviewed' : ($excluded_any ? 'excluded_products' : 'no_eligible_products'));
            Legitx_Event_Store::append(null, 'request_suppressed', 'order', $order_id, ['reason' => $reason], true);
            return $reason;
        }

        $now = current_time('mysql', true);
        $delay = max(0, min(365, absint($settings['delay_days'] ?? 7)));
        $scheduled = gmdate('Y-m-d H:i:s', current_time('timestamp', true) + $delay * DAY_IN_SECONDS);
        // Do not expose a partially constructed request to a due-mail worker.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Insert a plugin-owned request row; no core CRUD API exists.
        $inserted = $wpdb->insert($requests, [
            'order_id' => $order_id,
            'customer_id' => $order->get_customer_id() ?: null,
            'customer_email' => $email,
            'customer_name' => sanitize_text_field(trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name())),
            'status' => 'building',
            'reminder_number' => 0,
            'scheduled_at' => $scheduled,
            'request_token_hash' => hash_hmac('sha256', wp_generate_password(48, false, false), wp_salt('auth')),
            'created_at' => $now,
            'updated_at' => $now,
        ], ['%d', '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s']);
        if ($inserted !== 1) {
            Legitx_Event_Store::append(null, 'request_failed', 'order', $order_id, ['reason' => 'request_insert_failed'], true);
            return 'request_insert_failed';
        }
        $request_id = (int) $wpdb->insert_id;
        $attached = 0;
        foreach ($eligible as $product => $variation) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Insert a plugin-owned item protected by its unique order/product index.
            if ($wpdb->insert($items, [
                'request_id' => $request_id,
                'order_id' => $order_id,
                'product_id' => $product,
                'variation_id' => $variation ?: null,
                'status' => 'pending',
                'reminder_number' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ], ['%d', '%d', '%d', '%d', '%s', '%d', '%s', '%s']) === 1) $attached++;
        }
        if ($attached !== count($eligible)) {
            // An empty or incomplete request must not be mailed. Show the failure in the queue.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional custom request failure transition; an incomplete request must never be mailed.
            $failed = $wpdb->update($requests, ['status' => 'failed', 'failed_at' => $now, 'updated_at' => $now, 'failure_code' => 'request_item_insert_failed'], ['id' => $request_id, 'status' => 'building'], ['%s','%s','%s','%s'], ['%d','%s']);
            if ($failed !== 1) {
                Legitx_Event_Store::append($request_id, 'request_failed', 'order', $order_id, ['reason' => 'request_finalize_failed'], true);
                return 'request_finalize_failed';
            }
            Legitx_Event_Store::append($request_id, 'request_failed', 'order', $order_id, ['reason' => 'request_item_insert_failed', 'attached' => $attached, 'expected' => count($eligible)], true);
            return 'request_item_insert_failed';
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional custom request publish transition after all items are attached.
        $updated = $wpdb->update($requests, ['status' => 'scheduled', 'updated_at' => $now], ['id' => $request_id, 'status' => 'building'], ['%s','%s'], ['%d','%s']);
        if ($updated !== 1) {
            Legitx_Event_Store::append($request_id, 'request_failed', 'order', $order_id, ['reason' => 'request_finalize_failed'], true);
            return 'request_finalize_failed';
        }
        Legitx_Event_Store::append($request_id, 'request_scheduled', 'order', $order_id, ['item_count' => $attached, 'delay_days' => $delay], true);
        return 'queued';
    }

    /** Advance exactly one future scheduled request; keep normal delivery safeguards. */
    public static function make_due_now($request_id) {
        $request_id = absint($request_id);
        if (!$request_id) return 'invalid_request';
        global $wpdb;
        $requests = $wpdb->prefix . 'legitx_review_requests';
        if (!Legitx_Table_Schema::exists($requests)) return 'schema_unavailable';
        $now = current_time('mysql', true);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic custom scheduling update; never overwrite a request claimed or changed by the worker.
        $updated = $wpdb->query($wpdb->prepare(
            'UPDATE %i SET scheduled_at = %s, updated_at = %s WHERE id = %d AND status = %s AND scheduled_at > %s',
            $requests, $now, $now, $request_id, 'scheduled', $now
        ));
        if ($updated === false) return 'update_failed';
        if ($updated !== 1) return 'not_future_or_changed';
        Legitx_Event_Store::append($request_id, 'request_made_due', 'request', $request_id, [], true);
        return 'made_due';
    }

    private static function already_reviewed($email, $product_id) {
        $reviews = get_option('legitx_legacy_reviews', []);
        if (is_array($reviews)) {
            foreach ($reviews as $review) {
                $review_email = strtolower((string) ($review['customerEmail'] ?? $review['customer_email'] ?? ''));
                $review_product = absint($review['productId'] ?? $review['product_id'] ?? 0);
                if ($review_email === strtolower($email) && $review_product === $product_id) return true;
            }
        }
        return false;
    }
}
