<?php
/**
 * Plugin Name: LegitX Reviews
 * Description: Collect, manage, and display customer reviews with review requests, photo reviews, shortcodes, blocks, Elementor widgets, and basic review diagnostics.
 * Version: 3.6.24
 * Author: EVO
 * Author URI: https://throughevo.com/
 * Requires at least: 7.2
 * Requires PHP: 8.3
 * Requires Plugins: woocommerce
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: legitx-reviews
 */

if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/includes/class-legitx-view-input.php';
require_once __DIR__ . '/includes/class-legitx-table-schema.php';
require_once __DIR__ . '/includes/class-legitx-admin-review-stats.php';
require_once __DIR__ . '/includes/class-legitx-admin-request-stats.php';
require_once __DIR__ . '/includes/class-legitx-event-store.php';
require_once __DIR__ . '/includes/class-legitx-request-queue.php';

require_once __DIR__ . '/includes/legitx-icon-allowlist.php';

$legitx_gutenberg_file = plugin_dir_path(__FILE__) . 'includes/class-legitx-gutenberg.php';
if (file_exists($legitx_gutenberg_file)) require_once $legitx_gutenberg_file;

$legitx_media_upload_file = plugin_dir_path(__FILE__) . 'includes/class-legitx-media-upload.php';
if (file_exists($legitx_media_upload_file)) {
    require_once $legitx_media_upload_file;
    if (class_exists('LegitX_Media_Upload')) new LegitX_Media_Upload();
}

add_action('plugins_loaded', function () {
    if (!did_action('elementor/loaded') && !defined('ELEMENTOR_VERSION')) return;
    $legitx_elementor_file = plugin_dir_path(__FILE__) . 'includes/class-legitx-elementor.php';
    if (file_exists($legitx_elementor_file)) require_once $legitx_elementor_file;
}, 20);

class LegitXMaster {
    private const VERSION = '3.6.24';
    private const ASSET_DIR = 'assets-bundle/';
    private const MENU_SLUG = 'legitx-reviews';

    private const ADMIN_PAGES = [
        'legitx-reviews' => ['Dashboard', 'Dashboard'],
        'legitx-reviews-reviews' => ['Reviews', 'Reviews'],
        'legitx-reviews-requests' => ['Requests', 'Requests'],
        'legitx-reviews-templates' => ['Email Templates', 'Email Templates'],
        'legitx-reviews-automations' => ['Automations', 'Automations'],
        'legitx-reviews-display' => ['Display', 'Display'],
        'legitx-reviews-insights' => ['Insights', 'Insights'],
        'legitx-reviews-import' => ['Import / Export', 'Import / Export'],
        'legitx-reviews-products' => ['Products', 'Products'],
        'legitx-reviews-rewards' => ['Rewards', 'Rewards'],
        'legitx-reviews-diagnostics' => ['Diagnostics', 'Diagnostics'],
        'legitx-reviews-settings' => ['Settings', 'Settings'],
        'legitx-reviews-upgrade' => ['Upgrade', 'Upgrade'],
    ];

    private const PRIMARY_PAGES = [
        'legitx-reviews' => ['Overview', 'dashicons-dashboard'],
        'legitx-reviews-reviews' => ['Reviews', 'dashicons-star-filled'],
        'legitx-reviews-requests' => ['Requests', 'dashicons-email-alt'],
        'legitx-reviews-automations' => ['Automations', 'dashicons-controls-repeat'],
        'legitx-reviews-display' => ['Display', 'dashicons-layout'],
        'legitx-reviews-insights' => ['Insights', 'dashicons-chart-line'],
        'legitx-reviews-settings' => ['System', 'dashicons-admin-generic'],
    ];

    public function __construct() {
        add_action('admin_menu', [$this, 'add_admin_menu']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_admin_assets']);






        add_shortcode('legitx_reviews', [$this, 'render_shortcode']);
        add_shortcode('legitx_widget', [$this, 'render_shortcode']);
        add_shortcode('legitx_carousel', [$this, 'render_carousel_shortcode']);
        add_shortcode('legitx_photo_gallery', [$this, 'render_photo_gallery_shortcode']);
        add_shortcode('legitx_rating_breakdown', [$this, 'render_rating_breakdown_shortcode']);
        add_shortcode('legitx_review_form', [$this, 'render_review_form_shortcode']);
        add_action('wp_enqueue_scripts', [$this, 'enqueue_public_assets']);
        add_action('rest_api_init', [$this, 'register_rest_routes']);
        add_action('woocommerce_order_status_completed', [$this, 'maybe_schedule_review_request'], 20, 2);
        add_action('admin_post_legitx_queue_completed_order', [$this, 'handle_queue_completed_order']);
    }

    public static function activate() {
        global $wpdb;
        self::create_request_tables();
        foreach (self::table_names() as $table) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Activation must verify a freshly created custom table; no core schema CRUD API exists.
            $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
            if ($found !== $table) return;
        }
        update_option('legitx_request_engine_schema_version', '2', false);
    }

    public static function maybe_upgrade_schema() {
        if (get_option('legitx_request_engine_schema_version') !== '2') {
            self::activate();
        }
    }

    public static function create_request_tables() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset_collate = $wpdb->get_charset_collate();
        $requests = $wpdb->prefix . 'legitx_review_requests';
        $items = $wpdb->prefix . 'legitx_review_request_items';
        $events = $wpdb->prefix . 'legitx_review_events';

        dbDelta("CREATE TABLE {$requests} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            order_id BIGINT UNSIGNED NOT NULL,
            customer_id BIGINT UNSIGNED NULL,
            customer_email VARCHAR(190) NOT NULL,
            customer_name VARCHAR(190) NULL,
            campaign_id BIGINT UNSIGNED NULL,
            template_id BIGINT UNSIGNED NULL,
            status VARCHAR(40) NOT NULL DEFAULT 'scheduled',
            reminder_number TINYINT UNSIGNED NOT NULL DEFAULT 0,
            scheduled_at DATETIME NOT NULL,
            sent_at DATETIME NULL,
            completed_at DATETIME NULL,
            failed_at DATETIME NULL,
            failure_code VARCHAR(100) NULL,
            failure_message TEXT NULL,
            request_token_hash CHAR(64) NOT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY order_id (order_id),
            KEY customer_email (customer_email),
            KEY status (status),
            KEY scheduled_at (scheduled_at),
            UNIQUE KEY request_token_hash (request_token_hash)
        ) {$charset_collate};");

        dbDelta("CREATE TABLE {$items} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            request_id BIGINT UNSIGNED NOT NULL,
            order_id BIGINT UNSIGNED NOT NULL,
            product_id BIGINT UNSIGNED NOT NULL,
            variation_id BIGINT UNSIGNED NULL,
            review_id BIGINT UNSIGNED NULL,
            status VARCHAR(40) NOT NULL DEFAULT 'pending',
            reminder_number TINYINT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY request_id (request_id),
            KEY product_id (product_id),
            UNIQUE KEY dedup (order_id, product_id, reminder_number)
        ) {$charset_collate};");

        dbDelta("CREATE TABLE {$events} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            request_id BIGINT UNSIGNED NULL,
            object_type VARCHAR(50) NULL,
            object_id BIGINT UNSIGNED NULL,
            event_type VARCHAR(80) NOT NULL,
            metadata LONGTEXT NULL,
            ip_hash CHAR(64) NULL,
            user_agent_hash CHAR(64) NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY request_id (request_id),
            KEY event_type (event_type),
            KEY created_at (created_at),
            KEY object_lookup (object_type, object_id)
        ) {$charset_collate};");
    }

    private static function table_names() {
        global $wpdb;
        return [
            'requests' => $wpdb->prefix . 'legitx_review_requests',
            'items' => $wpdb->prefix . 'legitx_review_request_items',
            'events' => $wpdb->prefix . 'legitx_review_events',
        ];
    }

    private function table_exists($table) {
        global $wpdb;
        return Legitx_Table_Schema::exists($table);
    }

    private function request_settings() {
        $settings = get_option('legitx_settings', []);
        if (!is_array($settings)) $settings = [];
        return [
            'enabled' => !empty($settings['reviewRequestAutomationEnabled']),
            'trigger_status' => sanitize_key($settings['reviewRequestTriggerStatus'] ?? 'completed'),
            'delay_days' => max(0, absint($settings['reviewRequestDelayDays'] ?? 7)),
            'reminder_enabled' => !empty($settings['reviewRequestReminderEnabled']),
            'excluded_product_ids' => array_filter(array_map('absint', preg_split('/[\s,]+/', (string) ($settings['excludedProductIds'] ?? '')))),
        ];
    }

    private function asset_path($file) { return plugin_dir_path(__FILE__) . self::ASSET_DIR . ltrim($file, '/'); }
    private function asset_url($file) { return plugin_dir_url(__FILE__) . self::ASSET_DIR . ltrim($file, '/'); }
    private function add_missing_asset_notice($file) {
        add_action('admin_notices', function () use ($file) {
            echo '<div class="notice notice-error"><p><strong>LegitX Reviews:</strong> Missing built asset: <code>' . esc_html(self::ASSET_DIR . $file) . '</code>. Run <code>npm install</code> and <code>npm run build</code>, then include <code>assets-bundle</code> folder in the WordPress plugin ZIP.</p></div>';
        });
    }

    public function register_rest_routes() {
        $this->register_rest_namespace('legitx/v1');
    }

    private function register_rest_namespace($namespace) {
        register_rest_route($namespace, '/widget/reviews', ['methods' => 'GET', 'callback' => [$this, 'get_public_reviews'], 'permission_callback' => '__return_true']);
        register_rest_route($namespace, '/widget/reviews', ['methods' => 'POST', 'callback' => [$this, 'submit_public_review'], 'permission_callback' => [$this, 'public_submit_permission']]);
        register_rest_route($namespace, '/widget/review-nonce', ['methods' => 'GET', 'callback' => [$this, 'public_review_nonce'], 'permission_callback' => '__return_true']);
        register_rest_route($namespace, '/widget/settings', ['methods' => 'GET', 'callback' => [$this, 'get_public_settings'], 'permission_callback' => '__return_true']);
        register_rest_route($namespace, '/wc/products', ['methods' => 'GET', 'callback' => [$this, 'get_wc_products'], 'permission_callback' => [$this, 'check_permission']]);
        register_rest_route($namespace, '/wc/coupons', ['methods' => 'POST', 'callback' => [$this, 'create_wc_coupon'], 'permission_callback' => [$this, 'check_permission']]);
        register_rest_route($namespace, '/requests', ['methods' => 'GET', 'callback' => [$this, 'get_review_requests'], 'permission_callback' => [$this, 'check_permission']]);
        register_rest_route($namespace, '/requests/diagnostics', ['methods' => 'GET', 'callback' => [$this, 'get_request_diagnostics'], 'permission_callback' => [$this, 'check_permission']]);
        register_rest_route($namespace, '/requests/(?P<id>\d+)', ['methods' => 'DELETE', 'callback' => [$this, 'delete_review_request'], 'permission_callback' => [$this, 'check_permission']]);
        register_rest_route($namespace, '/requests/(?P<id>\d+)/events', ['methods' => 'GET', 'callback' => [$this, 'get_request_events'], 'permission_callback' => [$this, 'check_permission']]);
    }

    public function check_permission() { return current_user_can('manage_options'); }

    private function log_request_event($request_id, $event_type, $object_type = null, $object_id = null, $metadata = []) {
        $tables = self::table_names();
        if (!$this->table_exists($tables['events'])) self::create_request_tables();
        return Legitx_Event_Store::append($request_id, $event_type, $object_type, $object_id, $metadata, true);
    }

    public function maybe_schedule_review_request($order_id, $order = null) {
        return Legitx_Request_Queue::schedule($order_id, $order, $this->request_settings());
    }

    public function handle_queue_completed_order() {
        if (!current_user_can('manage_options')) wp_die(esc_html__('Insufficient permissions.', 'legitx-reviews'));
        check_admin_referer('legitx_queue_completed_order');
        $raw_id = isset($_POST['order_id']) && is_string($_POST['order_id']) ? sanitize_text_field(wp_unslash($_POST['order_id'])) : '';
        if (!preg_match('/^[1-9][0-9]{0,17}$/D', $raw_id)) wp_die(esc_html__('Enter a valid WooCommerce order ID.', 'legitx-reviews'));
        $result = $this->maybe_schedule_review_request(absint($raw_id));
        wp_safe_redirect(add_query_arg([
            'page' => 'legitx-reviews-requests',
            'legitx_queue_result' => $result,
            'legitx_queue_order' => $raw_id,
        ], admin_url('admin.php')));
        exit;
    }

    public function get_review_requests() {
        global $wpdb;
        $tables = self::table_names();
        if (!$this->table_exists($tables['requests']) || !$this->table_exists($tables['items'])) return new WP_Error('legitx_queue_unavailable', __('Request database tables are unavailable.', 'legitx-reviews'), ['status' => 503]);
        $rows = Legitx_Admin_Request_Stats::queue_rows();
        if ($rows === null) return new WP_Error('legitx_queue_read_failed', __('Unable to read the request queue.', 'legitx-reviews'), ['status' => 503]);
        $data = [];
        foreach ($rows as $row) {
            $entry = [
                'id' => (string) $row['id'],
                'customerName' => $row['customer_name'] ?: 'Customer',
                'customerEmail' => $row['customer_email'],
                'orderNumber' => '#' . $row['order_id'],
                'itemCount' => (int) $row['item_count'],
                'template' => 'Default',
                'status' => $row['status'] === 'sent' ? 'completed' : $row['status'],
                'scheduled' => $row['scheduled_at'] ? get_date_from_gmt($row['scheduled_at'], 'M j, Y') : '-',
                'sent' => $row['sent_at'] ? get_date_from_gmt($row['sent_at'], 'M j, Y') : '-',
                'submitted' => $row['status'] === 'completed',
                'failureNote' => $row['failure_code'] ?: '',
            ];
            // Reuse the authorized queue row; do not read the same customer record again.
            if (class_exists('Legitx_Request_Token')) {
                $entry += Legitx_Request_Token::admin_link_fields($row);
            }
            $data[] = $entry;
        }
        return new WP_REST_Response($data, 200);
    }

    public function get_request_events($request) {
        global $wpdb;
        $tables = self::table_names();
        if (!$this->table_exists($tables['events'])) return new WP_REST_Response([], 200);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Authorized request event history is bounded and may contain private diagnostics; use a fresh custom-table read.
        $events = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE request_id = %d ORDER BY created_at DESC LIMIT 100", $tables['events'], absint($request['id'])), ARRAY_A);
        return new WP_REST_Response(is_array($events) ? $events : [], 200);
    }

    public function delete_review_request($request) {
        global $wpdb;
        $tables = self::table_names();
        if (!$this->table_exists($tables['requests'])) return new WP_REST_Response(['success' => true], 200);
        $request_id = absint($request['id']);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional custom request cancellation is a mutation; cache cannot replace it.
        $updated = $wpdb->update($tables['requests'], ['status' => 'cancelled', 'updated_at' => current_time('mysql', true)], ['id' => $request_id], ['%s', '%s'], ['%d']);
        if ($updated === false) {
            return new WP_Error('legitx_request_cancel_failed', __('The review request could not be cancelled. Please try again.', 'legitx-reviews'), ['status' => 500]);
        }
        if ($updated === 1) $this->log_request_event($request_id, 'request_cancelled', 'request', $request_id, ['source' => 'admin']);
        return new WP_REST_Response(['success' => true], 200);
    }

    public function get_request_diagnostics() {
        global $wpdb;
        $tables = self::table_names();
        $settings = $this->request_settings();
        $requests_table_exists = $this->table_exists($tables['requests']);
        $items_table_exists = $this->table_exists($tables['items']);
        $events_table_exists = $this->table_exists($tables['events']);
        $counts = Legitx_Admin_Request_Stats::read($tables['requests']);
        return new WP_REST_Response([
            'tablesExist' => $requests_table_exists && $items_table_exists && $events_table_exists,
            'requestsTableExists' => $requests_table_exists,
            'requestItemsTableExists' => $items_table_exists,
            'eventsTableExists' => $events_table_exists,
            'actionSchedulerAvailable' => function_exists('as_schedule_single_action') || class_exists('ActionScheduler'),
            'automationEnabled' => $settings['enabled'],
            'delayDays' => $settings['delay_days'],
            'triggerStatus' => $settings['trigger_status'],
            'scheduledCount' => $counts['scheduled'],
            'failedCount' => $counts['failed'],
        ], 200);
    }

    public function get_public_reviews($request = null) {
        $core = $GLOBALS['legitx_native_review_core'] ?? null;
        return $core instanceof Legitx_Native_Review_Core
            ? $core->get_public_reviews($request)
            : new WP_REST_Response([], 200);
    }

    public function public_review_nonce() {
        $response = new WP_REST_Response(['nonce' => wp_create_nonce('legitx_public_review')], 200);
        $response->header('Cache-Control', 'no-store, private');
        return $response;
    }

    public function public_submit_permission($request) {
        $nonce = $request->get_header('X-Legitx-Review-Nonce');
        if (!is_string($nonce) || !wp_verify_nonce($nonce, 'legitx_public_review')) {
            return new WP_Error('legitx_review_nonce_invalid', __('Reload the review form and try again.', 'legitx-reviews'), ['status' => 403]);
        }
        $core = $GLOBALS['legitx_native_review_core'] ?? null;
        return $core instanceof Legitx_Native_Review_Core
            ? $core->public_submit_permission($request)
            : new WP_Error('legitx_reviews_unavailable', __('Reviews are temporarily unavailable.', 'legitx-reviews'), ['status' => 503]);
    }

    public function submit_public_review($request) {
        $core = $GLOBALS['legitx_native_review_core'] ?? null;
        return $core instanceof Legitx_Native_Review_Core
            ? $core->submit_public_review($request)
            : new WP_Error('legitx_reviews_unavailable', __('Reviews are temporarily unavailable.', 'legitx-reviews'), ['status' => 503]);
    }





    public function get_public_settings() {
        $display_settings = get_option('legitx_display_settings', []);
        $legacy_settings = get_option('legitx_settings', []);
        if (!is_array($display_settings)) $display_settings = [];
        if (!is_array($legacy_settings)) $legacy_settings = [];
        $settings = array_merge($legacy_settings, $display_settings);
        $defaults = [
            'layout' => 'list', 'columns' => 3, 'reviewsPerPage' => 12,
            'primaryColor' => '#2563eb', 'starColor' => '#f59e0b',
            'backgroundColor' => '#ffffff', 'textColor' => '#172033',
            'borderColor' => '#e2e8f0', 'borderRadius' => 12,
            'fontFamily' => 'system', 'cardStyle' => 'bordered',
            'showRatingSummary' => true, 'showFilters' => true, 'showSearch' => true,
            'showSort' => true, 'showVerifiedBadge' => true, 'showReviewerAvatar' => true,
            'showReviewDate' => true, 'showProductName' => true, 'showPhotos' => true,
            'imageShape' => 'rounded', 'imageSize' => 'medium',
            'carouselAutoplay' => false, 'carouselArrows' => true, 'carouselDots' => true,
            'formTitle' => 'Leave a review', 'formButtonLabel' => 'Submit review',
            'formSuccessMessage' => 'Thanks. Your review has been submitted for approval.',
        ];
        // The public widget must not receive internal email or automation settings.
        $public_settings = array_intersect_key($settings, $defaults);
        require_once __DIR__ . '/includes/class-legitx-display-layout-settings.php';
        return new WP_REST_Response(wp_parse_args($public_settings, $defaults) + Legitx_Display_Layout_Settings::normalize($settings), 200);
    }

    public function get_wc_products() {
        if (!class_exists('WooCommerce')) return new WP_Error('wc_missing', 'WooCommerce is not active', ['status' => 404]);
        $products = wc_get_products(['limit' => 50, 'status' => 'publish']);
        $data = [];
        foreach ($products as $product) $data[] = ['id' => $product->get_id(), 'name' => $product->get_name(), 'sku' => $product->get_sku(), 'reviews' => $product->get_review_count(), 'imageUrl' => wp_get_attachment_url($product->get_image_id())];
        return new WP_REST_Response($data, 200);
    }

    public function create_wc_coupon($request) {
        if (!class_exists('WooCommerce')) return new WP_Error('wc_missing', 'WooCommerce not active');
        $params = $request->get_json_params();
        $discount = $params['discount'] ?? '10%';
        $email = $params['email'] ?? '';
        $amount = (float) str_replace(['%', '$'], '', $discount);
        $type = strpos($discount, '%') !== false ? 'percent' : 'fixed_cart';
        $code = strtoupper(substr(md5(uniqid()), 0, 8));
        $coupon = new WC_Coupon();
        $coupon->set_code($code); $coupon->set_amount($amount); $coupon->set_discount_type($type); $coupon->set_individual_use(true); $coupon->set_usage_limit(1);
        if (!empty($email)) $coupon->set_email_restrictions([$email]);
        $coupon->save();
        return new WP_REST_Response(['success' => true, 'code' => $code], 200);
    }

    public function add_admin_menu() {
        add_menu_page('LegitX Reviews', 'LegitX', 'manage_options', self::MENU_SLUG, [$this, 'render_admin_page'], 'dashicons-star-filled', 58);
        foreach (self::ADMIN_PAGES as $slug => $labels) {
            $menu_label = isset(self::PRIMARY_PAGES[$slug]) ? self::PRIMARY_PAGES[$slug][0] : $labels[1];
            $parent = isset(self::PRIMARY_PAGES[$slug]) ? self::MENU_SLUG : null;
            add_submenu_page($parent, $labels[0], $menu_label, 'manage_options', $slug, [$this, 'render_admin_page']);
        }
    }

    public function hide_contextual_submenus() {
        global $submenu;
        if (empty($submenu[self::MENU_SLUG])) return;
        foreach ($submenu[self::MENU_SLUG] as $index => $entry) {
            if (isset($entry[2], self::ADMIN_PAGES[$entry[2]]) && !isset(self::PRIMARY_PAGES[$entry[2]])) {
                unset($submenu[self::MENU_SLUG][$index]);
            }
        }
    }

    private function bool_label($value) { return $value ? 'Yes' : 'No'; }
    private function status_class($value) { return $value ? 'legitx-diag-pass' : 'legitx-diag-warn'; }

    private function render_elementor_diagnostics() {
        $loader_file = plugin_dir_path(__FILE__) . 'includes/class-legitx-elementor.php';
        $reviews_list_file = plugin_dir_path(__FILE__) . 'includes/elementor/class-legitx-elementor-reviews-list.php';
        $review_grid_file = plugin_dir_path(__FILE__) . 'includes/elementor/class-legitx-elementor-review-grid.php';
        $rating_summary_file = plugin_dir_path(__FILE__) . 'includes/elementor/class-legitx-elementor-rating-summary.php';
        $rating_breakdown_file = plugin_dir_path(__FILE__) . 'includes/elementor/class-legitx-elementor-rating-breakdown.php';
        $checks = ['Elementor active' => did_action('elementor/loaded') || defined('ELEMENTOR_VERSION'), 'Elementor loader file present' => file_exists($loader_file), 'Elementor loader loaded' => !empty($GLOBALS['legitx_elementor_loader_loaded']), 'Reviews List widget file present' => file_exists($reviews_list_file), 'Reviews List widget class exists' => class_exists('LegitX_Elementor_Reviews_List_Widget'), 'Reviews List widget registered' => !empty($GLOBALS['legitx_elementor_widget_registered']), 'Review Grid widget file present' => file_exists($review_grid_file), 'Review Grid widget class exists' => class_exists('LegitX_Elementor_Review_Grid_Widget'), 'Review Grid widget registered' => !empty($GLOBALS['legitx_elementor_grid_widget_registered']), 'Rating Summary widget file present' => file_exists($rating_summary_file), 'Rating Summary widget class exists' => class_exists('LegitX_Elementor_Rating_Summary_Widget'), 'Rating Summary widget registered' => !empty($GLOBALS['legitx_elementor_rating_summary_widget_registered']), 'Rating Breakdown widget file present' => file_exists($rating_breakdown_file), 'Rating Breakdown widget class exists' => class_exists('LegitX_Elementor_Rating_Breakdown_Widget'), 'Rating Breakdown widget registered' => !empty($GLOBALS['legitx_elementor_rating_breakdown_widget_registered']), 'Legitx Elementor category registered' => !empty($GLOBALS['legitx_elementor_category_registered'])];
        legitx_native_shell_open();
        legitx_native_card_open('Elementor Diagnostics');
        echo '<p class="text-xs text-slate-400 mb-3">Verifies the current Elementor widget registration state.</p>';
        echo '<div class="flex flex-col gap-1.5">';
        foreach ($checks as $label => $value) {
            echo '<div class="flex items-center justify-between text-xs py-1"><span class="text-slate-600">' . esc_html($label) . '</span><span class="' . esc_attr($this->status_class($value)) . '">' . esc_html($this->bool_label($value)) . '</span></div>';
        }
        echo '</div>';
        legitx_native_card_close();
        legitx_native_shell_close();
    }

    private function primary_page_for($page) {
        if (in_array($page, ['legitx-reviews-templates', 'legitx-reviews-products', 'legitx-reviews-rewards'], true)) return 'legitx-reviews-automations';
        if (in_array($page, ['legitx-reviews-diagnostics', 'legitx-reviews-import', 'legitx-reviews-upgrade'], true)) return 'legitx-reviews-settings';
        return isset(self::PRIMARY_PAGES[$page]) ? $page : self::MENU_SLUG;
    }

    private function attention_counts() {
        global $wpdb;
        $pending = Legitx_Admin_Review_Stats::pending();
        $table = $wpdb->prefix . 'legitx_review_requests';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Indexed failed-state custom queue count is cheaper than the full aggregate on unrelated admin pages; reflect retry changes immediately.
        $failed = Legitx_Table_Schema::exists($table) ? (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE status='failed'", $table)) : 0;
        return ['reviews' => $pending, 'requests' => $failed];
    }

    private function render_evo_navigation($current_page) {
        $active = $this->primary_page_for($current_page);
        $counts = $this->attention_counts();
        echo '<aside class="legitx-evo-nav" id="legitx-evo-nav" aria-label="LegitX product navigation">';
        echo '<div class="legitx-evo-brand"><span class="legitx-evo-mark" aria-hidden="true">LX</span><span><strong>LegitX Reviews</strong><small>WooCommerce review operations</small></span></div>';
        echo '<div class="legitx-evo-nav-label">Workflows</div><nav class="legitx-evo-links">';
        foreach (self::PRIMARY_PAGES as $slug => $item) {
            echo '<a class="legitx-evo-link" href="' . esc_url(admin_url('admin.php?page=' . $slug)) . '"';
            if ($active === $slug) echo ' aria-current="page"';
            echo '><span class="dashicons ' . esc_attr($item[1]) . '" aria-hidden="true"></span><span>' . esc_html($item[0]) . '</span>';
            if ($slug === 'legitx-reviews-reviews' && $counts['reviews'] > 0) echo '<span class="legitx-evo-count" aria-label="' . esc_attr($counts['reviews'] . ' pending reviews') . '">' . esc_html((string) $counts['reviews']) . '</span>';
            if ($slug === 'legitx-reviews-requests' && $counts['requests'] > 0) echo '<span class="legitx-evo-count" aria-label="' . esc_attr($counts['requests'] . ' failed requests') . '">' . esc_html((string) $counts['requests']) . '</span>';
            echo '</a>';
        }
        echo '</nav><div class="legitx-evo-version">Plugin v' . esc_html(self::VERSION) . ' · EVO admin preview</div></aside>';
    }

    private function render_evo_context_navigation($current_page) {
        $automation = [
            'legitx-reviews-automations' => 'Overview', 'legitx-reviews-requests' => 'Request & Reminder',
            'legitx-reviews-rewards' => 'Rewards', 'legitx-reviews-products' => 'Product Rules', 'legitx-reviews-templates' => 'Emails',
        ];
        $system = [
            'legitx-reviews-settings' => 'Email Delivery', 'legitx-reviews-diagnostics' => 'Health', 'legitx-reviews-import' => 'Data Tools',
        ];
        $items = in_array($current_page, array_keys($automation), true) && $this->primary_page_for($current_page) === 'legitx-reviews-automations' ? $automation : ($this->primary_page_for($current_page) === 'legitx-reviews-settings' ? $system : []);
        echo '<nav class="legitx-evo-context" aria-label="Context navigation">';
        foreach ($items as $slug => $label) {
            echo '<a href="' . esc_url(admin_url('admin.php?page=' . $slug)) . '"' . ($current_page === $slug ? ' aria-current="page"' : '') . '>' . esc_html($label) . '</a>';
        }
        echo '</nav>';
    }

    public function render_admin_page() {
        $current_page = Legitx_View_Input::key('page', self::MENU_SLUG);
        echo '<!-- LegitX Reviews EVO admin: version ' . esc_html(self::VERSION) . ' -->';
        echo '<div class="wrap legitx-admin-wrap"><h1 class="screen-reader-text">LegitX Reviews</h1><div class="legitx-evo-shell">';
        $this->render_evo_navigation($current_page);
        echo '<div class="legitx-evo-app"><button type="button" class="button legitx-evo-mobile-toggle" aria-controls="legitx-evo-nav" aria-expanded="false" aria-label="Open LegitX navigation"><span class="dashicons dashicons-menu" aria-hidden="true"></span></button>';
        $this->render_evo_context_navigation($current_page);
        echo '<main class="legitx-evo-content" id="legitx-evo-content">';
        do_action('legitx_admin_tab_content', $current_page);
        $native_replaces_root = apply_filters('legitx_native_page_replaces_root', in_array($current_page, ['legitx-reviews-templates'], true), $current_page);
        if (!$native_replaces_root) echo '<div id="root"></div>';
        do_action('legitx_admin_tab_content_after_root', $current_page);
        echo '</main></div></div></div>';
    }

    public function enqueue_admin_assets($hook) {
        $page = Legitx_View_Input::key('page');
        if ($page === '' || strpos($page, self::MENU_SLUG) !== 0) return;
        $legacy_css = $this->asset_path('index.css');
        if (file_exists($legacy_css)) wp_enqueue_style('legitx-admin-legacy-utilities', $this->asset_url('index.css'), [], self::VERSION);
        wp_enqueue_style('legitx-evo-admin', plugin_dir_url(__FILE__) . 'assets/evo-admin.css', ['dashicons'], self::VERSION);
        wp_enqueue_script('legitx-evo-admin', plugin_dir_url(__FILE__) . 'assets/evo-admin.js', [], self::VERSION, true);
        wp_add_inline_style('legitx-evo-admin',
            '.legitx-diag-pass{display:inline-block;padding:2px 8px;border-radius:999px;background:#dcfce7;color:#15803d;font-weight:700}' .
            '.legitx-diag-warn{display:inline-block;padding:2px 8px;border-radius:999px;background:#fffbeb;color:#b45309;font-weight:700}' .
            '.legitx-toggle{position:relative;display:inline-block;width:38px;height:22px;flex-shrink:0}.legitx-toggle input{opacity:0;width:0;height:0}' .
            '.legitx-toggle-track{position:absolute;inset:0;background:#cbd5e1;border-radius:999px;cursor:pointer}.legitx-toggle-track:before{content:"";position:absolute;width:16px;height:16px;left:3px;top:3px;background:#fff;border-radius:50%}' .
            '.legitx-toggle input:checked+.legitx-toggle-track{background:#2563eb}.legitx-toggle input:checked+.legitx-toggle-track:before{transform:translateX(16px)}' .
            '.legitx-canvas{background:#f4f6fa;padding:22px 26px;border-radius:0}'
        );
    }

    public function enqueue_public_assets() {
        $local_widget_js = $this->asset_path('widget.js'); $local_css = $this->asset_path('index.css');
        if (!file_exists($local_widget_js)) { if (current_user_can('manage_options')) $this->add_missing_asset_notice('widget.js'); return; }
        wp_enqueue_script('legitx-widget-js', $this->asset_url('widget.js'), [], self::VERSION, true);
        if (file_exists($local_css)) wp_enqueue_style('legitx-widget-css', $this->asset_url('index.css'), [], self::VERSION);
        wp_enqueue_style('legitx-widget-runtime', plugin_dir_url(__FILE__) . 'assets/widget-runtime.css', [], self::VERSION);
        wp_localize_script('legitx-widget-js', 'LegitXWP', ['rootUrl' => esc_url_raw(rest_url()), 'nonce' => is_user_logged_in() ? wp_create_nonce('wp_rest') : '', 'version' => self::VERSION]);
    }

    public function render_carousel_shortcode($atts) { $atts = is_array($atts) ? $atts : []; $atts['layout'] = 'carousel'; return $this->render_shortcode($atts); }
    public function render_photo_gallery_shortcode($atts) { $atts = is_array($atts) ? $atts : []; $atts['layout'] = 'photo_gallery'; return $this->render_shortcode($atts); }
    public function render_rating_breakdown_shortcode($atts) { $atts = is_array($atts) ? $atts : []; $atts['layout'] = 'rating_breakdown'; return $this->render_shortcode($atts); }
    public function render_review_form_shortcode($atts) { $atts = is_array($atts) ? $atts : []; $atts['layout'] = 'review_form'; return $this->render_shortcode($atts); }

    private function shortcode_defaults() { return ['product_id' => 0, 'layout' => '', 'limit' => '', 'primary_color' => '', 'border_radius' => '', 'columns' => '', 'image_gap' => '', 'image_border_radius' => '', 'show_overlay' => '', 'lightbox' => '', 'show_verified_badge' => '', 'slides_visible' => '', 'carousel_interval' => '', 'carousel_autoplay' => '', 'carousel_gap' => '', 'show_arrows' => '', 'show_dots' => '', 'show_total' => '', 'form_title' => '', 'button_label' => '']; }
    private function normalize_yes_no($value) { $value = strtolower(trim((string) $value)); if (in_array($value, ['yes', 'true', '1', 'on'], true)) return 'yes'; if (in_array($value, ['no', 'false', '0', 'off'], true)) return 'no'; return ''; }
    private function normalize_number_attr($value, $min, $max) { if ($value === '' || $value === null) return ''; $number = absint($value); if ($number < $min) $number = $min; if ($number > $max) $number = $max; return (string) $number; }
    private function normalize_color_attr($value) { if ($value === '' || $value === null) return ''; $color = sanitize_hex_color($value); return $color ? $color : ''; }
    private function shortcode_data_attrs($atts) {
        $a = shortcode_atts($this->shortcode_defaults(), is_array($atts) ? $atts : []);
        $layout = sanitize_key($a['layout']); $allowed = ['list', 'grid', 'carousel', 'summary', 'photo_gallery', 'rating_breakdown', 'review_form']; if (!in_array($layout, $allowed, true)) $layout = '';
        $product_id = absint($a['product_id']);
        if (!$product_id && is_singular('product')) $product_id = get_the_ID();
        $attrs = ['class' => 'legitx-widget-container', 'data-product-id' => (string) $product_id];
        if ($layout !== '') $attrs['data-layout'] = $layout;
        if ($a['limit'] !== '') $attrs['data-limit'] = $this->normalize_number_attr($a['limit'], 1, 48);
        $optional = ['data-primary-color' => $this->normalize_color_attr($a['primary_color']), 'data-border-radius' => $this->normalize_number_attr($a['border_radius'], 0, 80), 'data-columns' => $this->normalize_number_attr($a['columns'], 0, 6), 'data-image-gap' => $this->normalize_number_attr($a['image_gap'], 0, 80), 'data-image-border-radius' => $this->normalize_number_attr($a['image_border_radius'], 0, 80), 'data-show-overlay' => $this->normalize_yes_no($a['show_overlay']), 'data-lightbox' => $this->normalize_yes_no($a['lightbox']), 'data-show-verified-badge' => $this->normalize_yes_no($a['show_verified_badge']), 'data-slides-visible' => $this->normalize_number_attr($a['slides_visible'], 1, 6), 'data-carousel-interval' => $this->normalize_number_attr($a['carousel_interval'], 1, 30), 'data-carousel-autoplay' => $this->normalize_yes_no($a['carousel_autoplay']), 'data-carousel-gap' => $this->normalize_number_attr($a['carousel_gap'], 0, 80), 'data-show-arrows' => $this->normalize_yes_no($a['show_arrows']), 'data-show-dots' => $this->normalize_yes_no($a['show_dots']), 'data-show-total' => $this->normalize_yes_no($a['show_total']), 'data-form-title' => sanitize_text_field($a['form_title']), 'data-button-label' => sanitize_text_field($a['button_label'])];
        foreach ($optional as $key => $value) if ($value !== '') $attrs[$key] = $value;
        return $attrs;
    }
    private function attrs_to_html($attrs) { $html = ''; foreach ($attrs as $key => $value) $html .= ' ' . esc_attr($key) . '="' . esc_attr((string) $value) . '"'; return $html; }
    public function render_shortcode($atts) { $attrs = $this->shortcode_data_attrs($atts); if (!file_exists($this->asset_path('widget.js'))) { if (current_user_can('manage_options')) return '<div' . $this->attrs_to_html($attrs) . '><strong>LegitX Reviews:</strong> Missing <code>assets-bundle/widget.js</code>. Run <code>npm run build</code> and include <code>assets-bundle</code> in the plugin ZIP.</div>'; return ''; } return '<div' . $this->attrs_to_html($attrs) . '></div>'; }
}
register_activation_hook(__FILE__, ['LegitXMaster', 'activate']);
require_once __DIR__ . '/includes/class-legitx-lifecycle.php';
register_deactivation_hook(__FILE__, ['Legitx_Lifecycle', 'deactivate']);
add_action('admin_init', ['Legitx_Lifecycle', 'privacy_policy']);
require_once __DIR__ . '/includes/class-legitx-privacy-export.php';
add_filter('wp_privacy_personal_data_exporters', ['Legitx_Privacy_Export', 'register']);
require_once __DIR__ . '/includes/class-legitx-privacy-erasure.php';
add_filter('wp_privacy_personal_data_erasers', ['Legitx_Privacy_Erasure', 'register'], 999);
require_once __DIR__ . '/includes/class-legitx-privacy-retention.php';
Legitx_Privacy_Retention::register();
LegitXMaster::maybe_upgrade_schema();
new LegitXMaster();

if (!function_exists('legitx_request_conversion_stats')) {
    /** Requests sent and sent requests with at least one linked review. */
    function legitx_request_conversion_stats() {
        return Legitx_Admin_Request_Stats::conversion();
    }
}

if (!function_exists('legitx_icon')) {
    // Inline SVG definitions from Lucide 0.546.0.
    // Licensed under ISC, with Feather-derived portions under MIT.
    // See assets-bundle/LICENSE-lucide.txt.
    // React-specific keys are omitted from the SVG markup.
    function legitx_icon($name, $class = 'w-3.5 h-3.5') {
        $paths = [
            'bell' => '<path d="M10.268 21a2 2 0 0 0 3.464 0"/><path d="M3.262 15.326A1 1 0 0 0 4 17h16a1 1 0 0 0 .74-1.673C19.41 13.956 18 12.499 18 8A6 6 0 0 0 6 8c0 4.499-1.411 5.956-2.738 7.326"/>',
            'send' => '<path d="M14.536 21.686a.5.5 0 0 0 .937-.024l6.5-19a.496.496 0 0 0-.635-.635l-19 6.5a.5.5 0 0 0-.024.937l7.93 3.18a2 2 0 0 1 1.112 1.11z"/><path d="m21.854 2.147-10.94 10.939"/>',
            'check' => '<circle cx="12" cy="12" r="10"/><path d="m9 12 2 2 4-4"/>',
            'alert' => '<circle cx="12" cy="12" r="10"/><line x1="12" x2="12" y1="8" y2="12"/><line x1="12" x2="12.01" y1="16" y2="16"/>',
            'star' => '<path d="M11.525 2.295a.53.53 0 0 1 .95 0l2.31 4.679a2.123 2.123 0 0 0 1.595 1.16l5.166.756a.53.53 0 0 1 .294.904l-3.736 3.638a2.123 2.123 0 0 0-.611 1.878l.882 5.14a.53.53 0 0 1-.771.56l-4.618-2.428a2.122 2.122 0 0 0-1.973 0L6.396 21.01a.53.53 0 0 1-.77-.56l.881-5.139a2.122 2.122 0 0 0-.611-1.879L2.16 9.795a.53.53 0 0 1 .294-.906l5.165-.755a2.122 2.122 0 0 0 1.597-1.16z"/>',
            'trending-up' => '<path d="M16 7h6v6"/><path d="m22 7-8.5 8.5-5-5L2 17"/>',
            'mail' => '<path d="m22 7-8.991 5.727a2 2 0 0 1-2.009 0L2 7"/><rect x="2" y="4" width="20" height="16" rx="2"/>',
            'percent' => '<line x1="19" x2="5" y1="5" y2="19"/><circle cx="6.5" cy="6.5" r="2.5"/><circle cx="17.5" cy="17.5" r="2.5"/>',
            'info' => '<circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/>',
            'calendar' => '<path d="M8 2v4"/><path d="M16 2v4"/><rect width="18" height="18" x="3" y="4" rx="2"/><path d="M3 10h18"/>',
            'list' => '<path d="M3 5h.01"/><path d="M3 12h.01"/><path d="M3 19h.01"/><path d="M8 5h13"/><path d="M8 12h13"/><path d="M8 19h13"/>',
            'x' => '<path d="M18 6 6 18"/><path d="m6 6 12 12"/>',
            'trash' => '<path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6"/><path d="M3 6h18"/><path d="M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/>',
            'image' => '<rect width="18" height="18" x="3" y="3" rx="2" ry="2"/><circle cx="9" cy="9" r="2"/><path d="m21 15-3.086-3.086a2 2 0 0 0-2.828 0L6 21"/>',
            'search' => '<path d="m21 21-4.34-4.34"/><circle cx="11" cy="11" r="8"/>',
        ];
        if (!isset($paths[$name])) return '';
        return '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="' . esc_attr($class) . '" aria-hidden="true">' . $paths[$name] . '</svg>';
    }
}

if (!function_exists('legitx_native_header')) {
    // Reproduces the app's own sticky page header (see the real markup from
    // e.g. the Dashboard route: h-[58px] bg-white/80 backdrop-blur-xl...)
    // using the exact classes already defined in the bundle's own compiled
    // CSS, which is loaded on every plugin admin page regardless of whether
    // #root renders anything. Used only where a route's own React output
    // doesn't already include this header (Rewards) or where the whole page
    // is a native replacement with no React output at all (Email Templates).
    function legitx_native_header($title, $subtitle = '') {
        echo '<header class="h-[58px] bg-white/80 backdrop-blur-xl border-b border-slate-200/60 flex items-center px-4 lg:px-7 shrink-0 z-10 sticky top-0">';
        echo '<div class="min-w-0"><h1 class="text-lg font-bold text-slate-900 tracking-tight truncate">' . esc_html($title) . '</h1>';
        if ($subtitle !== '') echo '<p class="text-[10.5px] text-slate-400 font-medium hidden sm:block truncate">' . esc_html($subtitle) . '</p>';
        echo '</div></header>';
    }
}

if (!function_exists('legitx_native_card_open')) {
    // Reproduces the app's own data-slot="card" component (rounded-xl white
    // card, subtle ring border) using the bundle's real compiled classes, so
    // a native section dropped next to real React-rendered cards is visually
    // indistinguishable from one instead of looking like a bolted-on box.
    function legitx_native_card_open($title = '') {
        echo '<div data-slot="card" class="group/card flex flex-col gap-4 overflow-hidden rounded-xl bg-card py-4 text-sm text-card-foreground ring-1 ring-foreground/10">';
        echo '<div class="px-6">';
        if ($title !== '') echo '<h3 class="text-sm font-bold text-slate-900 mb-3">' . esc_html($title) . '</h3>';
    }
    function legitx_native_card_close() {
        echo '</div></div>';
    }
}

if (!function_exists('legitx_native_shell_open')) {
    // Every real page in the app is: white header bar, then ALL of its
    // content sitting on one continuous light-blue canvas (bg-blue-50),
    // with individual sections inside that canvas rendered as white cards
    // (see legitx_native_card_open). A native section on its own — no blue
    // canvas underneath it — is what reads as "bolted on" next to pages
    // where the canvas is real. Every native section below wraps itself in
    // this so it matches, whether it sits before or after #root.
    function legitx_native_shell_open() {
        echo '<div class="px-4 lg:px-7">';
        echo '<div class="bg-blue-50 rounded-2xl p-5 flex flex-col gap-4">';
    }
    function legitx_native_shell_close() {
        echo '</div></div>';
    }
}

if (!function_exists('legitx_native_section_title')) {
    // Standalone white bar that introduces a group of cards on the blue
    // canvas (e.g. "Email Request Queue") — echoes the sticky header's
    // white/bordered treatment (bg-white, border-slate-200) but as its
    // own rounded block sitting on the canvas, using the same
    // rounded-xl/ring-1 ring-foreground/10 convention as the cards below
    // it rather than the header's full-width sticky/backdrop-blur nav
    // styling, which only applies to the true page-level header.
    function legitx_native_section_title($title) {
        echo '<div class="bg-white rounded-xl ring-1 ring-foreground/10 px-5 py-3"><h2 class="text-lg font-bold text-slate-900 tracking-tight">' . esc_html($title) . '</h2></div>';
    }
}

