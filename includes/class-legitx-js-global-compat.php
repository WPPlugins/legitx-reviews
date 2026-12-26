<?php
/**
 * Adds a LegitX-branded JavaScript global while preserving legacy LegitXWP.
 */

if (!defined('ABSPATH')) exit;

if (!class_exists('Legitx_JS_Global_Compat')) {
    class Legitx_JS_Global_Compat {
        public function __construct() {
            add_action('admin_enqueue_scripts', [$this, 'add_admin_global_alias'], 30);
            add_action('wp_enqueue_scripts', [$this, 'add_public_global_alias'], 30);
        }

        public function add_admin_global_alias() {
            if (!wp_script_is('legitx-admin-js', 'enqueued')) return;
            wp_add_inline_script('legitx-admin-js', $this->alias_script(), 'after');
        }

        public function add_public_global_alias() {
            if (!wp_script_is('legitx-widget-js', 'enqueued')) return;
            wp_add_inline_script('legitx-widget-js', $this->alias_script(), 'after');
        }

        private function alias_script() {
            return 'window.LegitxReviewsWP = window.LegitxReviewsWP || window.LegitXWP || {}; window.LegitXWP = window.LegitXWP || window.LegitxReviewsWP;';
        }
    }
}

new Legitx_JS_Global_Compat();
