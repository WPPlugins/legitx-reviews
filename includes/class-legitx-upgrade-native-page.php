<?php
/**
 * Full native replacement for the Upgrade page, matching the locked-in
 * admin design system. There is no license/Pro system anywhere in this
 * plugin (no gated features, no pricing data, nothing to upsell against)
 * — this is a placeholder styled to match the rest of the admin, not a
 * fabricated pricing page.
 */

if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/class-legitx-view-input.php';

if (!class_exists('Legitx_Upgrade_Native_Page')) {
    class Legitx_Upgrade_Native_Page {
        const PAGE_SLUG = 'legitx-reviews-upgrade';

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

        // ---- render ---------------------------------------------------------

        public function render($current_page = '') {
            if (!is_admin() || !current_user_can('manage_options')) return;
            if (!$this->is_this_page($current_page)) return;

            legitx_native_header('Upgrade', 'Nothing here yet');

            echo '<div class="legitx-canvas flex flex-col gap-5">';

            legitx_native_section_title('Upgrade');
            echo '<div data-slot="card" class="rounded-xl bg-card ring-1 ring-foreground/10 py-4"><div class="px-6">';
            echo '<p style="margin:0;font-size:13px;color:#64748b;">LegitX Reviews doesn\'t have a paid tier yet — everything in this plugin is available as-is. This page is a placeholder for when that changes.</p>';
            echo '</div></div>';

            echo '</div>'; // end canvas
        }
    }
}

new Legitx_Upgrade_Native_Page();
