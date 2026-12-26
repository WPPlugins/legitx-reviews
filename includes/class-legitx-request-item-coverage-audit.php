<?php
/**
 * Audits completed-order request item coverage and logs skip reasons.
 */

if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/class-legitx-event-store.php';

require_once __DIR__ . '/class-legitx-table-schema.php';

if (!class_exists('Legitx_Request_Item_Coverage_Audit')) {
    class Legitx_Request_Item_Coverage_Audit {
        public function __construct() {
            add_action('woocommerce_order_status_completed', [$this, 'audit_order_request_items'], 35, 2);
            add_filter('rest_post_dispatch', [$this, 'add_coverage_summary_to_requests'], 13, 3);
        }

        public function audit_order_request_items($order_id, $order = null) {
            if (!class_exists('WooCommerce')) return;
            if (!$order && function_exists('wc_get_order')) $order = wc_get_order($order_id);
            if (!$order || !is_a($order, 'WC_Order')) return;

            $settings = $this->request_settings();
            if (empty($settings['enabled'])) return;

            $request = $this->get_latest_request_for_order($order->get_id());
            if (!$request) return;

            $request_id = absint($request['id']);
            $existing = $this->request_item_products($request_id);
            if ($existing === null) {
                $this->log_event($request_id, 'request_item_coverage_failed', 'order', $order->get_id(), ['reason' => 'item_read_failed']);
                return;
            }
            $seen = [];
            $expected = 0;
            $attached = 0;
            $skipped = [];

            foreach ($order->get_items() as $item_id => $item) {
                if (!is_object($item) || !method_exists($item, 'get_product_id')) continue;
                $product_id = absint($item->get_product_id());
                $variation_id = method_exists($item, 'get_variation_id') ? absint($item->get_variation_id()) : 0;
                $review_product_id = $product_id;
                $product = function_exists('wc_get_product') && $product_id ? wc_get_product($product_id) : null;
                $variation = function_exists('wc_get_product') && $variation_id ? wc_get_product($variation_id) : null;
                $meta = [
                    'order_item_id' => absint($item_id),
                    'product_id' => $product_id,
                    'variation_id' => $variation_id,
                    'product_name' => $product ? $product->get_name() : (method_exists($item, 'get_name') ? $item->get_name() : ''),
                    'sku' => $variation && method_exists($variation, 'get_sku') && $variation->get_sku() ? $variation->get_sku() : ($product && method_exists($product, 'get_sku') ? $product->get_sku() : ''),
                ];

                if (!$product_id) {
                    $skipped[] = ['reason' => 'missing_product_id'] + $meta;
                    $this->log_event($request_id, 'request_item_skipped', 'order', $order->get_id(), ['reason' => 'missing_product_id'] + $meta);
                    continue;
                }

                if (in_array($product_id, $settings['excluded_product_ids'], true) || ($variation_id && in_array($variation_id, $settings['excluded_product_ids'], true))) {
                    $skipped[] = ['reason' => 'excluded_product'] + $meta;
                    $this->log_event($request_id, 'request_item_skipped', 'product', $product_id, ['reason' => 'excluded_product'] + $meta);
                    continue;
                }

                if ($this->customer_already_reviewed_product($order->get_billing_email(), $product_id)) {
                    $skipped[] = ['reason' => 'already_reviewed'] + $meta;
                    $this->log_event($request_id, 'request_item_skipped', 'product', $product_id, ['reason' => 'already_reviewed'] + $meta);
                    continue;
                }

                $dedupe_key = $product_id;
                if (isset($seen[$dedupe_key])) {
                    $skipped[] = ['reason' => 'duplicate_line_item'] + $meta;
                    $this->log_event($request_id, 'request_item_skipped', 'product', $product_id, ['reason' => 'duplicate_line_item'] + $meta);
                    continue;
                }
                $seen[$dedupe_key] = true;
                $expected++;

                if (isset($existing[$review_product_id])) {
                    $attached++;
                } else {
                    // Scheduling owns item writes; a diagnostic must not silently
                    // add products to a failed, cancelled or already-sent request.
                    $skipped[] = ['reason' => 'item_not_attached'] + $meta;
                    $this->log_event($request_id, 'request_item_skipped', 'product', $product_id, ['reason' => 'item_not_attached'] + $meta);
                }
            }

            $this->log_event($request_id, 'request_item_coverage_audited', 'order', $order->get_id(), [
                'order_item_count' => count($order->get_items()),
                'expected_review_item_count' => $expected,
                'attached_review_item_count' => $attached,
                'added_count' => 0,
                'skipped_count' => count($skipped),
                'skipped' => $skipped,
            ]);
        }

        public function add_coverage_summary_to_requests($response, $server, $request) {
            if (!is_object($request) || !method_exists($request, 'get_route') || !method_exists($request, 'get_method')) return $response;
            if ($request->get_method() !== 'GET') return $response;
            if (!in_array($request->get_route(), ['/legitx/v1/requests', '/legitx/v1/requests'], true)) return $response;
            if (!($response instanceof WP_REST_Response)) return $response;

            $data = $response->get_data();
            if (!is_array($data)) return $response;
            $ids = [];
            foreach ($data as $row) {
                if (is_array($row) && !empty($row['id'])) $ids[] = absint($row['id']);
            }
            $summaries = $this->latest_coverage_summaries($ids);
            foreach ($data as &$row) {
                if (!is_array($row) || empty($row['id'])) continue;
                $row['coverageSummary'] = $summaries[absint($row['id'])] ?? null;
            }
            unset($row);
            $response->set_data($data);
            return $response;
        }

        private function request_settings() {
            $settings = get_option('legitx_settings', []);
            if (!is_array($settings)) $settings = [];
            return [
                'enabled' => !empty($settings['reviewRequestAutomationEnabled']),
                'excluded_product_ids' => array_filter(array_map('absint', preg_split('/[\s,]+/', (string) ($settings['excludedProductIds'] ?? '')))),
            ];
        }

        private function get_latest_request_for_order($order_id) {
            global $wpdb;
            $table = $wpdb->prefix . 'legitx_review_requests';
            if (!$this->table_exists($table)) return null;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Indexed latest request read must reflect current custom queue state.
            $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE order_id = %d ORDER BY id DESC LIMIT 1", $table, absint($order_id)), ARRAY_A);
            return is_array($row) ? $row : null;
        }

        private function request_item_products($request_id) {
            global $wpdb;
            $table = $wpdb->prefix . 'legitx_review_request_items';
            if (!$this->table_exists($table)) return null;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Current product coverage of the custom request must reflect committed item writes.
            $ids = $wpdb->get_col($wpdb->prepare('SELECT product_id FROM %i WHERE request_id = %d', $table, absint($request_id)));
            return is_array($ids) && empty($wpdb->last_error) ? array_fill_keys(array_map('absint', $ids), true) : null;
        }

        private function customer_already_reviewed_product($email, $product_id) {
            if (!$email || !$product_id) return false;
            $reviews = get_option('legitx_legacy_reviews', []);
            if (is_array($reviews)) {
                foreach ($reviews as $review) {
                    $review_email = strtolower((string) ($review['customerEmail'] ?? $review['customer_email'] ?? ''));
                    $review_product = absint($review['productId'] ?? $review['product_id'] ?? 0);
                    if ($review_email === strtolower($email) && $review_product === absint($product_id)) return true;
                }
            }
            return false;
        }

        private function latest_coverage_summaries($ids) {
            global $wpdb;
            $table = $wpdb->prefix . 'legitx_review_events';
            if (!$this->table_exists($table)) return [];
            $summaries = [];
            foreach (array_chunk(array_values(array_unique(array_filter(array_map('absint', $ids)))), 200) as $chunk) {
                $placeholders = implode(', ', array_fill(0, count($chunk), '%d'));
                $args = array_merge([$table, $table, 'request_item_coverage_audited'], $chunk);
                // The argument array contains three fixed arguments and one ID for each generated %d. The static sniff cannot infer that runtime arity.
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Only generated placeholders are interpolated; prepare receives the exact matching argument array. Authorized bounded request-ID batch reads latest private event summaries, not cached recipient data.
                $rows = $wpdb->get_results($wpdb->prepare("SELECT e.request_id, e.metadata FROM %i e INNER JOIN (SELECT MAX(id) AS id FROM %i WHERE event_type = %s AND request_id IN ($placeholders) GROUP BY request_id) latest ON latest.id = e.id", $args), ARRAY_A);
                foreach ((array) $rows as $row) {
                    $decoded = json_decode($row['metadata'] ?? '', true);
                    if (is_array($decoded)) $summaries[absint($row['request_id'])] = $decoded;
                }
            }
            return $summaries;
        }

        private function log_event($request_id, $event_type, $object_type = null, $object_id = null, $metadata = []) {
            return Legitx_Event_Store::append($request_id, $event_type, $object_type, $object_id, $metadata);
        }

        private function table_exists($table) {
            global $wpdb;
            return Legitx_Table_Schema::exists($table);
        }
    }
}

new Legitx_Request_Item_Coverage_Audit();
