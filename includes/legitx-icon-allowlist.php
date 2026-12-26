<?php
/**
 * Allowed SVG elements and attributes for the plugin's fixed admin icons.
 */
if (!defined('ABSPATH')) exit;

if (!function_exists('legitx_icon_allowed_html')) {
    function legitx_icon_allowed_html() {
        return [
            'svg' => ['xmlns' => true, 'width' => true, 'height' => true, 'viewbox' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true, 'stroke-linejoin' => true, 'class' => true, 'aria-hidden' => true],
            'path' => ['d' => true],
            'circle' => ['cx' => true, 'cy' => true, 'r' => true],
            'line' => ['x1' => true, 'x2' => true, 'y1' => true, 'y2' => true],
            'rect' => ['x' => true, 'y' => true, 'width' => true, 'height' => true, 'rx' => true, 'ry' => true],
        ];
    }
}
