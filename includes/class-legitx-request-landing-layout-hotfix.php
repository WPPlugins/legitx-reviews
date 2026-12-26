<?php
/**
 * Hotfixes cramped request landing layouts caused by inherited theme/container sizing.
 */

if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/class-legitx-view-input.php';

if (!class_exists('Legitx_Request_Landing_Layout_Hotfix')) {
    class Legitx_Request_Landing_Layout_Hotfix {
        // Retained as a compatibility module for existing diagnostics. Assets are enqueued by the landing handler.
        public function __construct() {}

    }
}

new Legitx_Request_Landing_Layout_Hotfix();
