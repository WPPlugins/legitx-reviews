<?php
/**
 * Adds customer photo uploads to request landing review submissions.
 */

if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/class-legitx-event-store.php';

require_once __DIR__ . '/class-legitx-view-input.php';
require_once __DIR__ . '/class-legitx-table-schema.php';

if (!class_exists('Legitx_Request_Landing_Photo_Uploads')) {
    class Legitx_Request_Landing_Photo_Uploads {
        const FIELD_NAME = 'legitx_review_photos';
        const MAX_FILES = 5;
        const MAX_BYTES = 5242880;

        public function __construct() {
            add_filter('pre_update_option_legitx_legacy_reviews', [$this, 'attach_uploaded_photos_to_new_review'], 10, 3);
        }

        private function is_request_landing_page() {
            return Legitx_View_Input::is_review_link();
        }

        public function attach_uploaded_photos_to_new_review($value, $old_value, $option) {
            if (!class_exists('Legitx_Request_Landing') || !is_array($value) || !Legitx_Request_Landing::is_active_review($value[0] ?? null)) return $value;
            if (empty(Legitx_Request_Landing::active_photos())) return $value;

            $request_id = absint($value[0]['requestId']);
            $product_id = absint($value[0]['productId']);
            $review_id = sanitize_text_field($value[0]['id'] ?? '');
            if (!$request_id || !$product_id || $review_id === '') return $value;

            $upload = $this->handle_photos($review_id, $request_id, $product_id);
            if (empty($upload['urls'])) {
                if (!empty($upload['error'])) {
                    Legitx_Request_Landing::mark_photo_upload_failed();
                    $this->log_event($request_id, 'request_review_photo_upload_failed', 'product', $product_id, ['reason' => 'photo_upload_failed']);
                }
                return $value;
            }

            $value[0]['hasPhotos'] = true;
            $value[0]['photoUrls'] = $upload['urls'];
            $value[0]['mediaUrls'] = $upload['urls'];
            $value[0]['attachmentIds'] = $upload['attachmentIds'];
            $value[0]['photoCount'] = count($upload['urls']);
            $this->log_event($request_id, 'request_review_photos_uploaded', 'product', $product_id, ['review_id' => $review_id, 'photo_count' => count($upload['urls'])]);
            return $value;
        }

        private function handle_photos($review_id, $request_id, $product_id) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/media.php';
            require_once ABSPATH . 'wp-admin/includes/image.php';

            // Only the verified landing handler supplies this already validated batch.
            $files = Legitx_Request_Landing::active_photos();
            $urls = [];
            $attachment_ids = [];
            foreach ($files as $file) {
                $attachment_id = media_handle_sideload($file, 0, 'Legitx request review photo ' . $review_id);
                if (is_wp_error($attachment_id)) {
                    foreach ($attachment_ids as $created_id) wp_delete_attachment($created_id, true);
                    return ['urls' => [], 'attachmentIds' => [], 'error' => $attachment_id->get_error_message()];
                }

                update_post_meta($attachment_id, '_legitx_review_id', $review_id);
                update_post_meta($attachment_id, '_legitx_request_id', absint($request_id));
                update_post_meta($attachment_id, '_legitx_request_product_id', absint($product_id));
                update_post_meta($attachment_id, '_legitx_request_review_photo', '1');

                $url = wp_get_attachment_url($attachment_id);
                if ($url) {
                    $urls[] = esc_url_raw($url);
                    $attachment_ids[] = (int) $attachment_id;
                }
            }

            return ['urls' => $urls, 'attachmentIds' => $attachment_ids, 'error' => ''];
        }







        private function log_event($request_id, $event_type, $object_type = null, $object_id = null, $metadata = []) {
            return Legitx_Event_Store::append($request_id, $event_type, $object_type, $object_id, $metadata);
        }
    }
}

new Legitx_Request_Landing_Photo_Uploads();
