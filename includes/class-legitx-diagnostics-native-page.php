<?php
/**
 * Full native replacement for the Diagnostics page, matching the
 * locked-in admin design system. Consolidates the Request Engine Status
 * panel (previously class-legitx-request-engine-diagnostics.php, hooked
 * separately) and the Elementor Diagnostics panel (previously rendered
 * after #root in legitx-reviews.php's render_admin_page()) into one
 * owned page. Both data sources are unchanged real checks — this file
 * only owns presentation.
 */

if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/class-legitx-view-input.php';

if (!class_exists('Legitx_Diagnostics_Native_Page')) {
    class Legitx_Diagnostics_Native_Page {
        const PAGE_SLUG = 'legitx-reviews-diagnostics';

        public function __construct() {
            add_filter('legitx_native_page_replaces_root', [$this, 'replace_root'], 10, 2);
            add_action('legitx_admin_tab_content', [$this, 'render'], 10);
        }

        public function replace_root($replaces, $current_page) {
            return $current_page === self::PAGE_SLUG ? true : $replaces;
        }

        private function is_this_page($current_page) {
            $page = $current_page ?: (Legitx_View_Input::key('page'));
            return $page === self::PAGE_SLUG;
        }

        private function bool_label($value) { return $value ? 'Yes' : 'No'; }
        private function status_class($value) { return $value ? 'legitx-diag-pass' : 'legitx-diag-warn'; }

        // ---- request engine status -------------------------------------------

        private function request_engine_status() {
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

            return [
                'version' => $diagnostics['version'] ?? 'unknown',
                'loaded_count' => $loaded_count,
                'active_total' => $active_total,
                'test_tools_enabled' => !empty($diagnostics['testToolsEnabled']),
                'native_loaded' => $native_loaded,
                'native_status' => $native_status,
                'missing' => $missing,
                'disabled' => $disabled,
            ];
        }

        // ---- elementor status -------------------------------------------------

        private function elementor_checks() {
            $plugin_dir = plugin_dir_path(dirname(__FILE__));
            $loader_file = $plugin_dir . 'includes/class-legitx-elementor.php';
            $reviews_list_file = $plugin_dir . 'includes/elementor/class-legitx-elementor-reviews-list.php';
            $review_grid_file = $plugin_dir . 'includes/elementor/class-legitx-elementor-review-grid.php';
            $rating_summary_file = $plugin_dir . 'includes/elementor/class-legitx-elementor-rating-summary.php';
            $rating_breakdown_file = $plugin_dir . 'includes/elementor/class-legitx-elementor-rating-breakdown.php';

            return [
                'Elementor active' => did_action('elementor/loaded') || defined('ELEMENTOR_VERSION'),
                'Elementor loader file present' => file_exists($loader_file),
                'Elementor loader loaded' => !empty($GLOBALS['legitx_elementor_loader_loaded']),
                'Reviews List widget file present' => file_exists($reviews_list_file),
                'Reviews List widget class exists' => class_exists('LegitX_Elementor_Reviews_List_Widget'),
                'Reviews List widget registered' => !empty($GLOBALS['legitx_elementor_widget_registered']),
                'Review Grid widget file present' => file_exists($review_grid_file),
                'Review Grid widget class exists' => class_exists('LegitX_Elementor_Review_Grid_Widget'),
                'Review Grid widget registered' => !empty($GLOBALS['legitx_elementor_grid_widget_registered']),
                'Rating Summary widget file present' => file_exists($rating_summary_file),
                'Rating Summary widget class exists' => class_exists('LegitX_Elementor_Rating_Summary_Widget'),
                'Rating Summary widget registered' => !empty($GLOBALS['legitx_elementor_rating_summary_widget_registered']),
                'Rating Breakdown widget file present' => file_exists($rating_breakdown_file),
                'Rating Breakdown widget class exists' => class_exists('LegitX_Elementor_Rating_Breakdown_Widget'),
                'Rating Breakdown widget registered' => !empty($GLOBALS['legitx_elementor_rating_breakdown_widget_registered']),
                'Legitx Elementor category registered' => !empty($GLOBALS['legitx_elementor_category_registered']),
            ];
        }

        // ---- render ---------------------------------------------------------

        public function render($current_page = '') {
            if (!is_admin() || !current_user_can('manage_options')) return;
            if (!$this->is_this_page($current_page)) return;

            legitx_native_header('Diagnostics', 'Real-time status of the request engine and integrations');

            $engine = $this->request_engine_status();
            $elementor_checks = $this->elementor_checks();

            echo '<div class="legitx-canvas flex flex-col gap-5">';

            legitx_native_section_title('Request Engine Status');
            legitx_native_card_open('Request Engine Status');
            echo '<p class="text-xs text-slate-600 mb-1">Loader version ' . esc_html((string) $engine['version']) . '. Active modules loaded: ' . esc_html((string) $engine['loaded_count']) . ' of ' . esc_html((string) $engine['active_total']) . '. Test tools: ' . ($engine['test_tools_enabled'] ? 'enabled' : 'disabled') . '.</p>';
            echo '<p class="text-xs mb-1" style="color:' . ($engine['native_loaded'] ? '#0f5132' : '#8a6d3b') . ';"><strong>native_review_core:</strong> ' . esc_html($engine['native_loaded'] ? 'loaded' : 'not loaded') . ' (' . esc_html((string) $engine['native_status']) . ').</p>';
            if (!empty($engine['missing'])) {
                echo '<p class="text-xs" style="color:#8a6d3b;">Needs attention: ' . esc_html(implode(', ', $engine['missing'])) . '.</p>';
            } else {
                $disabled_note = !empty($engine['disabled']) ? ' Disabled by design: ' . implode(', ', $engine['disabled']) . '.' : '';
                echo '<p class="text-xs text-slate-500">Request engine modules are centralized through the stabilization loader.' . esc_html($disabled_note) . '</p>';
            }
            legitx_native_card_close();

            legitx_native_section_title('Elementor Diagnostics');
            legitx_native_card_open('Elementor Diagnostics');
            echo '<p class="text-xs text-slate-400 mb-3">Verifies the current Elementor widget registration state.</p>';
            echo '<div class="flex flex-col gap-1.5">';
            foreach ($elementor_checks as $label => $value) {
                echo '<div class="flex items-center justify-between text-xs py-1"><span class="text-slate-600">' . esc_html($label) . '</span><span class="' . esc_attr($this->status_class($value)) . '">' . esc_html($this->bool_label($value)) . '</span></div>';
            }
            echo '</div>';
            legitx_native_card_close();

            echo '</div>'; // end canvas
        }
    }
}

new Legitx_Diagnostics_Native_Page();
