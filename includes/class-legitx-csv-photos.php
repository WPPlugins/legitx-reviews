<?php
/** Safe, explicitly authorized CSV review-photo imports and exports. */
if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/class-legitx-photo-validation.php';

final class Legitx_CSV_Photos {
    const MAX_DOWNLOAD_URLS = 20;
    const DOWNLOAD_BUDGET_SECONDS = 20;
    const MAX_PIXELS = 25000000;

    private const MIMES = [
        'image/jpeg' => 'jpg', 'image/png' => 'png',
        'image/webp' => 'webp', 'image/gif' => 'gif',
    ];

    public static function export_urls($comment_id) {
        $urls = [];
        $ids = get_comment_meta($comment_id, '_legitx_review_photo_ids', true);
        if (!is_array($ids)) return '';
        foreach ($ids as $id) {
            $url = wp_get_attachment_url(absint($id));
            if (!$url) continue;
            $valid = self::public_url($url);
            if ($valid !== '') $urls[] = str_replace('|', '%7C', $valid);
        }
        return implode('|', array_unique($urls));
    }

    public static function split_urls($cell) {
        // The CSV parser already unquotes the cell. A literal pipe in a URL
        // must be percent-encoded to distinguish it from the separator.
        if (!is_string($cell) || trim($cell) === '') return [];
        return array_values(array_unique(array_filter(array_map('trim', explode('|', $cell, self::MAX_DOWNLOAD_URLS + 2)), static function ($url) {
            return $url !== '';
        })));
    }

    private static function public_url($url) {
        if (!is_string($url) || strlen($url) > 4096 || !preg_match('~^https?://~i', $url) || preg_match('/[\x00-\x20\x7f]/', $url)) return '';
        $url = esc_url_raw($url, ['http', 'https']);
        $parts = wp_parse_url($url);
        if (!$url || !is_array($parts) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) return '';
        return $url;
    }

    /**
     * Existing attachment URLs are already hosted locally: reuse the image
     * without an HTTP request or modifying its existing ownership metadata.
     * Only exact canonical image URLs qualify.
     */
    private static function existing_attachment($url) {
        $id = absint(attachment_url_to_postid($url));
        if (!$id || !wp_attachment_is_image($id) || !isset(self::MIMES[(string) get_post_mime_type($id)])) return 0;
        $canonical = wp_get_attachment_url($id);
        return self::public_url($canonical) === $url ? $id : 0;
    }

    public static function attach($comment_id, array $urls, $allow_downloads, $deadline) {
        $ids = [];
        $created = [];
        $errors = [];
        foreach ($urls as $index => $raw) {
            if ($index >= Legitx_Photo_Validation::MAX_FILES) {
                $errors[] = 'more than five photos';
                continue;
            }
            $url = self::public_url($raw);
            if ($url === '') { $errors[] = 'invalid URL'; continue; }
            $id = self::existing_attachment($url);
            if (!$id) {
                if (!$allow_downloads) { $errors[] = 'external download not enabled'; continue; }
                if (!current_user_can('upload_files')) { $errors[] = 'media upload permission unavailable'; continue; }
                if (microtime(true) >= $deadline) { $errors[] = 'download time limit reached'; continue; }
                $id = self::download_image($url, $comment_id, $deadline);
                if (is_wp_error($id)) { $errors[] = $id->get_error_message(); continue; }
                $created[] = $id;
            }
            $ids[] = $id;
        }
        $ids = array_values(array_unique($ids));
        if ($ids && !update_comment_meta($comment_id, '_legitx_review_photo_ids', $ids)) {
            // Do not delete shared Media Library files; only this import's
            // unattached copies are safe to roll back.
            foreach ($created as $id) wp_delete_attachment($id, true);
            foreach ($ids as $id) $errors[] = 'could not save photo association';
            $ids = [];
        }
        return ['attached' => count($ids), 'errors' => $errors];
    }

    private static function download_image($url, $comment_id, $deadline) {
        // wp_safe_remote_get validates destinations (including redirect targets)
        // against WordPress SSRF restrictions. No redirects, credentials,
        // cookies, arbitrary headers or disabled TLS checks are allowed.
        if (!wp_http_validate_url($url)) return new WP_Error('legitx_csv_photo_url', 'unsafe or unreachable URL');
        require_once ABSPATH . 'wp-admin/includes/file.php';
        $temp = wp_tempnam('legitx-review-photo');
        if (!$temp) return new WP_Error('legitx_csv_photo_temp', 'temporary file unavailable');
        try {
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) return new WP_Error('legitx_csv_photo_time', 'download time limit reached');
            $max = min(Legitx_Photo_Validation::MAX_BYTES, wp_max_upload_size());
            if ($max < 1) return new WP_Error('legitx_csv_photo_size', 'image upload limit unavailable');
            $response = wp_safe_remote_get($url, [
                'timeout' => min(5, $remaining),
                'redirection' => 0,
                'stream' => true,
                'filename' => $temp,
                'limit_response_size' => $max + 1,
                'sslverify' => true,
                'decompress' => false,
            ]);
            if (is_wp_error($response) || 200 !== wp_remote_retrieve_response_code($response)) {
                return new WP_Error('legitx_csv_photo_download', 'image download failed (use a direct public URL)');
            }
            clearstatcache(true, $temp);
            $size = filesize($temp);
            if (!$size || $size > $max) return new WP_Error('legitx_csv_photo_size', 'image empty or exceeds upload limit');
            $mime = wp_get_image_mime($temp);
            if (!$mime || !isset(self::MIMES[$mime])) return new WP_Error('legitx_csv_photo_type', 'unsupported image type');
            $dimensions = wp_getimagesize($temp);
            if (!$dimensions || empty($dimensions[0]) || empty($dimensions[1]) ||
                $dimensions[0] * $dimensions[1] > self::MAX_PIXELS) {
                return new WP_Error('legitx_csv_photo_dimensions', 'invalid image or exceeds 25 megapixels');
            }
            $name = 'legitx-review-photo.' . self::MIMES[$mime];
            $kind = wp_check_filetype_and_ext($temp, $name, ['jpg|jpeg|jpe' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif']);
            if (($kind['type'] ?? '') !== $mime || empty($kind['ext']) || !empty($kind['proper_filename'])) {
                return new WP_Error('legitx_csv_photo_type', 'image validation failed');
            }
            require_once ABSPATH . 'wp-admin/includes/media.php';
            require_once ABSPATH . 'wp-admin/includes/image.php';
            $attachment_id = media_handle_sideload(['name' => $name, 'tmp_name' => $temp, 'type' => $mime, 'size' => $size, 'error' => UPLOAD_ERR_OK], 0, 'LegitX imported review photo');
            if (is_wp_error($attachment_id) || !$attachment_id) {
                return new WP_Error('legitx_csv_photo_media', 'could not save image to Media Library');
            }
            if (!wp_get_attachment_url($attachment_id)) {
                wp_delete_attachment($attachment_id, true);
                return new WP_Error('legitx_csv_photo_media', 'could not resolve saved image URL');
            }
            update_post_meta($attachment_id, '_legitx_review_id', (string) $comment_id);
            update_post_meta($attachment_id, '_legitx_native_review_id', (int) $comment_id);
            update_post_meta($attachment_id, '_legitx_csv_review_photo', '1');
            return (int) $attachment_id;
        } finally {
            // media_handle_sideload() moves a successfully saved temporary file.
            // Clean up anything left on every failure path.
            if (file_exists($temp)) wp_delete_file($temp);
        }
    }
}
