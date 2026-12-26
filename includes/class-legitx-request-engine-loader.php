<?php
/**
 * Centralized loader for the Legitx review request engine modules.
 *
 * This keeps the request-engine include chain out of unrelated modules and
 * exposes a small diagnostics surface so QA can confirm what loaded.
 */

if (!defined('ABSPATH')) exit;

if (!class_exists('Legitx_Request_Engine_Loader')) {
    class Legitx_Request_Engine_Loader {
        const VERSION = '3.1.0';

        private static $loaded = false;
        private static $modules = [];
        private static $instances = [];

        public static function load() {
            if (self::$loaded) return self::modules();
            self::$loaded = true;

            self::load_module('js_global_compat', 'class-legitx-js-global-compat.php', 'Legitx_JS_Global_Compat');
            self::load_module('native_review_core', 'class-legitx-native-review-core.php', 'Legitx_Native_Review_Core');
            self::load_module('request_recovery', 'class-legitx-request-recovery.php', 'Legitx_Request_Recovery');
            self::load_module('basic_schema_compat', 'class-legitx-basic-schema-compat.php', 'Legitx_Basic_Schema_Compat');
            self::load_module('request_token', 'class-legitx-request-token.php', 'Legitx_Request_Token');
            self::load_module('smtp', 'class-legitx-smtp.php', 'Legitx_SMTP');
            self::load_module('email_templates', 'class-legitx-email-templates.php', 'Legitx_Email_Templates');
            self::load_module('request_email_sender', 'class-legitx-request-email-sender.php', 'Legitx_Request_Email_Sender', true);
            self::load_module('tokenized_email_links', 'class-legitx-tokenized-email-links.php', 'Legitx_Tokenized_Email_Links');
            self::load_module('request_status_normalizer', 'class-legitx-request-status-normalizer.php', 'Legitx_Request_Status_Normalizer');
            self::load_module('tokenized_request_links', 'class-legitx-tokenized-request-links.php', 'Legitx_Tokenized_Request_Links');
            self::load_module('request_ux_cleanup', 'class-legitx-request-ux-cleanup.php', 'Legitx_Request_UX_Cleanup');
            self::load_module('request_landing', 'class-legitx-request-landing.php', 'Legitx_Request_Landing');
            self::load_module('request_landing_style_fix', 'class-legitx-request-landing-style-fix.php', 'Legitx_Request_Landing_Style_Fix');
            self::load_module('request_landing_layout_cleanup', 'class-legitx-request-landing-layout-cleanup.php', 'Legitx_Request_Landing_Layout_Cleanup');
            self::load_module('request_landing_layout_hotfix', 'class-legitx-request-landing-layout-hotfix.php', 'Legitx_Request_Landing_Layout_Hotfix');
            self::load_module('request_landing_centering_fix', 'class-legitx-request-landing-centering-fix.php', 'Legitx_Request_Landing_Centering_Fix');
            self::load_module('request_landing_photo_uploads', 'class-legitx-request-landing-photo-uploads.php', 'Legitx_Request_Landing_Photo_Uploads');
            self::load_module('request_multi_product_polish', 'class-legitx-request-multi-product-polish.php', 'Legitx_Request_Multi_Product_Polish');
            self::load_module('request_item_coverage_audit', 'class-legitx-request-item-coverage-audit.php', 'Legitx_Request_Item_Coverage_Audit');
            self::load_module('request_completion_ux_admin_email', 'class-legitx-request-completion-ux-admin-email.php', 'Legitx_Request_Completion_UX_Admin_Email');
            self::load_module('request_customer_thank_you_email', 'class-legitx-request-customer-thank-you-email.php', 'Legitx_Request_Customer_Thank_You_Email');
            self::load_module('request_reminder_foundation', 'class-legitx-request-reminder-foundation.php', 'Legitx_Request_Reminder_Foundation');
            self::load_module('request_reminder_diagnostics', 'class-legitx-request-reminder-diagnostics.php', 'Legitx_Request_Reminder_Diagnostics');
            self::load_module('review_rewards', 'class-legitx-review-rewards.php', 'Legitx_Review_Rewards');
            self::load_module('import_export', 'class-legitx-import-export.php', 'Legitx_Import_Export');
            self::load_module('diagnostics_test_email', 'class-legitx-diagnostics-test-email.php', 'Legitx_Diagnostics_Test_Email');
            self::load_module('requests_status_panel', 'class-legitx-requests-status-panel.php', 'Legitx_Requests_Status_Panel');
            self::load_module('requests_native_page', 'class-legitx-requests-native-page.php', 'Legitx_Requests_Native_Page');
            self::load_module('dashboard_native_page', 'class-legitx-dashboard-native-page.php', 'Legitx_Dashboard_Native_Page');
            self::load_module('reviews_native_page', 'class-legitx-reviews-native-page.php', 'Legitx_Reviews_Native_Page');
            self::load_module('automations_native_page', 'class-legitx-automations-native-page.php', 'Legitx_Automations_Native_Page');
            self::load_module('display_native_page', 'class-legitx-display-native-page.php', 'Legitx_Display_Native_Page');
            self::load_module('insights_native_page', 'class-legitx-insights-native-page.php', 'Legitx_Insights_Native_Page');
            self::load_module('import_export_native_page', 'class-legitx-import-export-native-page.php', 'Legitx_Import_Export_Native_Page');
            self::load_module('products_native_page', 'class-legitx-products-native-page.php', 'Legitx_Products_Native_Page');
            self::load_module('diagnostics_native_page', 'class-legitx-diagnostics-native-page.php', 'Legitx_Diagnostics_Native_Page');
            self::load_module('upgrade_native_page', 'class-legitx-upgrade-native-page.php', 'Legitx_Upgrade_Native_Page');



            self::load_module('request_engine_diagnostics', 'class-legitx-request-engine-diagnostics.php', 'Legitx_Request_Engine_Diagnostics');

            $GLOBALS['legitx_request_engine_loader_loaded'] = true;
            $GLOBALS['legitx_request_engine_modules'] = self::$modules;
            return self::modules();
        }

        public static function modules() {
            return self::$modules;
        }

        public static function diagnostics() {
            return [
                'version' => self::VERSION,
                'loaded' => self::$loaded,
                'testToolsEnabled' => self::test_tools_enabled(),
                'modules' => self::modules(),
            ];
        }

        public static function test_tools_enabled() {
            return false;
        }

        private static function load_module($key, $file, $class_name = '', $instantiate = false) {
            $path = plugin_dir_path(__FILE__) . $file;
            if (!file_exists($path)) {
                self::mark_module($key, $file, false, false, 'missing_file');
                return;
            }

            require_once $path;
            $class_exists = $class_name === '' || class_exists($class_name);
            $instantiated = false;

            if ($instantiate && $class_name !== '' && $class_exists) {
                if (empty(self::$instances[$key])) {
                    self::$instances[$key] = new $class_name();
                    $instantiated = true;
                } else {
                    $instantiated = true;
                }
            }

            self::mark_module($key, $file, true, $class_exists, $class_exists ? ($instantiated ? 'instantiated' : 'loaded') : 'class_missing');
        }

        private static function mark_module($key, $file, $file_loaded, $class_exists, $status) {
            self::$modules[$key] = [
                'file' => $file,
                'fileLoaded' => (bool) $file_loaded,
                'classExists' => (bool) $class_exists,
                'status' => $status,
            ];
        }
    }
}

Legitx_Request_Engine_Loader::load();
