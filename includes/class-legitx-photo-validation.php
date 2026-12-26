<?php
/** Validate and bound image uploads before any attachment is created. */
if (!defined('ABSPATH')) exit;

final class Legitx_Photo_Validation {
    const MAX_FILES = 5;
    const MAX_BYTES = 5242880;

    public static function validate($files) {
        if ($files === null || $files === []) return [];
        if (!is_array($files) || !array_key_exists('name', $files)) return self::invalid();
        $mimes = ['jpg|jpeg|jpe' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif'];
        $names = is_array($files['name']) ? $files['name'] : [$files['name']];
        if (count($names) > self::MAX_FILES) {
            return new WP_Error('legitx_too_many_photos', 'Upload at most five photos at a time.', ['status' => 400]);
        }
        $multiple = is_array($files['name']);
        $valid = [];
        foreach ($names as $index => $name) {
            $file = [];
            foreach (['name', 'tmp_name', 'error', 'size', 'type'] as $key) {
                if (!array_key_exists($key, $files) || is_array($files[$key]) !== $multiple) return self::invalid();
                $file[$key] = $multiple ? ($files[$key][$index] ?? null) : $files[$key];
            }
            if (!is_string($name) || !is_string($file['tmp_name']) || !is_int($file['error']) || !is_int($file['size']) || !is_string($file['type'])) return self::invalid();
            if ($file['error'] === UPLOAD_ERR_NO_FILE && $name === '') continue;
            if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) return self::invalid();
            $size = filesize($file['tmp_name']);
            if (!$size || $file['size'] !== $size) {
                return new WP_Error('legitx_invalid_photo', 'This photo could not be uploaded. Please select another image.', ['status' => 400]);
            }
            if ($size > self::MAX_BYTES) {
                return new WP_Error('legitx_photo_too_large', 'Each photo must be 5 MB or smaller.', ['status' => 400]);
            }
            $file['name'] = sanitize_file_name($name);
            $kind = wp_check_filetype_and_ext($file['tmp_name'], $file['name'], $mimes);
            $actual = wp_get_image_mime($file['tmp_name']);
            if (empty($kind['ext']) || empty($kind['type']) || !in_array($kind['type'], $mimes, true) || $actual !== $kind['type']) {
                return new WP_Error('legitx_invalid_photo_type', 'Only JPG, PNG, WebP, and GIF images can be uploaded.', ['status' => 400]);
            }
            // Do not accept an extension that WordPress would need to correct.
            if (!empty($kind['proper_filename'])) return self::invalid();
            $file['type'] = $actual;
            $valid[] = $file;
        }
        return $valid;
    }

    private static function invalid() {
        return new WP_Error('legitx_invalid_photo_upload', 'A photo upload was invalid or incomplete.', ['status' => 400]);
    }
}
