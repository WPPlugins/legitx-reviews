<?php
/**
 * Multi-product request landing polish.
 */

if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/class-legitx-view-input.php';

if (!class_exists('Legitx_Request_Multi_Product_Polish')) {
    class Legitx_Request_Multi_Product_Polish {
        // Retained as a compatibility module for existing diagnostics. Assets are enqueued by the landing handler.
        public function __construct() {}

    }
}

new Legitx_Request_Multi_Product_Polish();
