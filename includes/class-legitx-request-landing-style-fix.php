<?php
/**
 * Forces readable colors on the standalone request landing flow.
 */

if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/class-legitx-view-input.php';

if (!class_exists('Legitx_Request_Landing_Style_Fix')) {
    class Legitx_Request_Landing_Style_Fix {
        // Retained as a compatibility module for existing diagnostics. Assets are enqueued by the landing handler.
        public function __construct() {}

    }
}

new Legitx_Request_Landing_Style_Fix();
