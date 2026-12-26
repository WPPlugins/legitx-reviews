<?php
/**
 * Independent display profiles and backwards-compatible defaults.
 */
if (!defined('ABSPATH')) exit;

final class Legitx_Display_Layout_Settings {
    public static function ranges() {
        return [
            'listColumns' => [1, 6, 1], 'listReviewsPerPage' => [1, 48, 12],
            'gridColumns' => [0, 6, 3], 'gridReviewsPerPage' => [1, 48, 12],
            'carouselSlidesVisible' => [1, 6, 1], 'carouselReviewLimit' => [1, 48, 12],
            'carouselGap' => [0, 48, 24], 'carouselInterval' => [1, 30, 5],
            'galleryColumns' => [0, 6, 3], 'galleryPhotoLimit' => [1, 48, 12],
            'galleryGap' => [0, 80, 14], 'galleryRadius' => [0, 80, 12],
        ];
    }

    public static function valid_number($value, $range) {
        return (is_int($value) || is_string($value)) && preg_match('/^[0-9]+$/D', (string) $value) &&
            strlen((string) $value) <= 10 && (float) $value >= $range[0] && (float) $value <= $range[1];
    }

    public static function normalize($settings) {
        $legacy = [
            'listReviewsPerPage' => 'reviewsPerPage', 'gridReviewsPerPage' => 'reviewsPerPage',
            'carouselReviewLimit' => 'reviewsPerPage', 'galleryPhotoLimit' => 'reviewsPerPage',
            'gridColumns' => 'columns', 'galleryColumns' => 'columns', 'galleryRadius' => 'borderRadius',
        ];
        $result = [];
        foreach (self::ranges() as $key => $range) {
            $value = $settings[$key] ?? null;
            if (!self::valid_number($value, $range)) $value = isset($legacy[$key]) ? ($settings[$legacy[$key]] ?? null) : null;
            $result[$key] = self::valid_number($value, $range) ? (int) $value : $range[2];
        }
        return $result;
    }
}
