<?php
/**
 * Bridges centralized request engine module loading into admin/API diagnostics.
 */

if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/class-legitx-view-input.php';

if (!class_exists('Legitx_Request_Engine_Diagnostics')) {
    class Legitx_Request_Engine_Diagnostics {
        public function __construct() {
            add_filter('rest_post_dispatch', [$this, 'augment_request_diagnostics'], 18, 3);
            // render_admin_notice() is no longer hooked — folded into
            // class-legitx-diagnostics-native-page.php's own Request Engine
            // Status section, which reads the same Legitx_Request_Engine_Loader
            // diagnostics data directly instead of via this hook.
        }

        public function augment_request_diagnostics($response, $server, $request) {
            if (!is_object($request) || !method_exists($request, 'get_route') || !method_exists($request, 'get_method')) return $response;
            if ($request->get_method() !== 'GET') return $response;
            if (!in_array($request->get_route(), ['/legitx/v1/requests/diagnostics', '/legitx/v1/requests/diagnostics'], true)) return $response;
            if (!($response instanceof WP_REST_Response)) return $response;

            $data = $response->get_data();
            if (!is_array($data)) $data = [];
            $request_engine = class_exists('Legitx_Request_Engine_Loader') ? Legitx_Request_Engine_Loader::diagnostics() : [
                'version' => 'unknown',
                'loaded' => false,
                'testToolsEnabled' => false,
                'modules' => [],
            ];

            $modules = isset($request_engine['modules']) && is_array($request_engine['modules']) ? $request_engine['modules'] : [];
            $native_review_core = $modules['native_review_core'] ?? [
                'file' => 'class-legitx-native-review-core.php',
                'fileLoaded' => false,
                'classExists' => class_exists('Legitx_Native_Review_Core'),
                'status' => class_exists('Legitx_Native_Review_Core') ? 'class_loaded_outside_loader' : 'not_loaded',
            ];

            $data['requestEngine'] = $request_engine;
            $data['nativeReviewCore'] = [
                'file' => $native_review_core['file'] ?? 'class-legitx-native-review-core.php',
                'fileLoaded' => !empty($native_review_core['fileLoaded']),
                'classExists' => !empty($native_review_core['classExists']) || class_exists('Legitx_Native_Review_Core'),
                'status' => $native_review_core['status'] ?? 'unknown',
                'reviewsEndpoint' => '/wp-json/legitx/v1/reviews',
                'publicSubmissionEndpoint' => '/wp-json/legitx/v1/widget/reviews',
                'storage' => 'wp_comments + wp_commentmeta',
            ];
            $response->set_data($data);
            return $response;
        }

        public function render_admin_notice($current_page = '') {
            if (!is_admin() || !current_user_can('manage_options')) return;
            $page = $current_page ?: (Legitx_View_Input::key('page'));
            // Was also shown on the Requests page — consolidated to Diagnostics
            // only, positioned as its own section above System Diagnostics.
            if ($page !== 'legitx-reviews-diagnostics') return;

            $diagnostics = class_exists('Legitx_Request_Engine_Loader') ? Legitx_Request_Engine_Loader::diagnostics() : [];
            $modules = isset($diagnostics['modules']) && is_array($diagnostics['modules']) ? $diagnostics['modules'] : [];
            $loaded_count = 0;
            $active_total = 0;
            $disabled = [];
            $missing = [];

            foreach ($modules as $key => $module) {
                $status = $module['status'] ?? '';
                if ($status === 'disabled_by_test_tools_gate') {
                    $disabled[] = $key;
                    continue;
                }

                $active_total++;
                if (!empty($module['fileLoaded'])) $loaded_count++;
                if ($status === 'missing_file' || $status === 'class_missing') $missing[] = $key;
            }

            $native_module = $modules['native_review_core'] ?? [];
            $native_loaded = (!empty($native_module['fileLoaded']) && !empty($native_module['classExists'])) || class_exists('Legitx_Native_Review_Core');
            $native_status = $native_module['status'] ?? ($native_loaded ? 'class_loaded_outside_loader' : 'not_loaded');

            echo '<div class="px-4 lg:px-7 py-6">';
            legitx_native_card_open('Request Engine Status');
            echo '<p class="text-xs text-slate-600 mb-1">Loader version ' . esc_html((string) ($diagnostics['version'] ?? 'unknown')) . '. Active modules loaded: ' . esc_html((string) $loaded_count) . ' of ' . esc_html((string) $active_total) . '. Test tools: ' . (!empty($diagnostics['testToolsEnabled']) ? 'enabled' : 'disabled') . '.</p>';
            echo '<p class="text-xs mb-1" style="color:' . ($native_loaded ? '#0f5132' : '#8a6d3b') . ';"><strong>native_review_core:</strong> ' . esc_html($native_loaded ? 'loaded' : 'not loaded') . ' (' . esc_html((string) $native_status) . ').</p>';
            if (!empty($missing)) {
                echo '<p class="text-xs" style="color:#8a6d3b;">Needs attention: ' . esc_html(implode(', ', $missing)) . '.</p>';
            } else {
                $disabled_note = !empty($disabled) ? ' Disabled by design: ' . implode(', ', $disabled) . '.' : '';
                echo '<p class="text-xs text-slate-500">Request engine modules are centralized through the stabilization loader.' . esc_html($disabled_note) . '</p>';
            }
            legitx_native_card_close();
            echo '</div>';
        }
    }
}

new Legitx_Request_Engine_Diagnostics();
