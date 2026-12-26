<?php
if (!defined('ABSPATH')) exit;

class LegitX_Media_Upload {
    public function __construct() {
        add_action('rest_api_init', [$this, 'register_routes']);
    }

    public function register_routes() {
        register_rest_route('legitx/v1', '/reviews/(?P<review_id>[a-zA-Z0-9_\-]+)/photos', [
            'methods' => 'POST',
            'callback' => [$this, 'upload_review_photos'],
            'permission_callback' => [$this, 'check_permission'],
        ]);
    }

    public function check_permission() {
        return current_user_can('manage_options') && current_user_can('upload_files') && current_user_can('moderate_comments');
    }

    public function upload_review_photos($request) {
        $review_id = sanitize_text_field($request['review_id']);
        if ($review_id === '') {
            return new WP_Error('legitx_missing_review_id', 'Missing review ID.', ['status' => 400]);
        }

        if (ctype_digit($review_id)) {
            $comment = get_comment(absint($review_id));
            if (!$comment || $comment->comment_type !== 'review' || get_post_type($comment->comment_post_ID) !== 'product') {
                return new WP_Error('legitx_review_not_found', __('Review not found.', 'legitx-reviews'), ['status' => 404]);
            }
        }
        $uploads = $request->get_file_params();
        if (empty($uploads['photos'])) {
            return new WP_Error('legitx_missing_photos', 'No photo files were uploaded.', ['status' => 400]);
        }

        require_once __DIR__ . '/class-legitx-photo-validation.php';
        $files = Legitx_Photo_Validation::validate($uploads['photos'] ?? null);
        if (is_wp_error($files)) return $files;
        if (!$files) return new WP_Error('legitx_missing_photos', __('No photo files were uploaded.', 'legitx-reviews'), ['status' => 400]);
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';
        $urls = [];
        $attachment_ids = [];
        foreach ($files as $file) {
            $attachment_id = media_handle_sideload($file, 0, 'LegitX photo for review ' . $review_id);
            if (is_wp_error($attachment_id)) {
                foreach ($attachment_ids as $created_id) wp_delete_attachment($created_id, true);
                return $attachment_id;
            }

            update_post_meta($attachment_id, '_legitx_review_id', $review_id);
            if (ctype_digit((string) $review_id)) {
                update_post_meta($attachment_id, '_legitx_native_review_id', absint($review_id));
            }
            $url = wp_get_attachment_url($attachment_id);
            if ($url) {
                $urls[] = esc_url_raw($url);
                $attachment_ids[] = (int) $attachment_id;
            }
        }

        if (empty($urls)) {
            return new WP_Error('legitx_no_valid_photos', 'No valid photos were uploaded.', ['status' => 400]);
        }

        if (ctype_digit((string) $review_id)) {
            $existing_ids = get_comment_meta(absint($review_id), '_legitx_review_photo_ids', true);
            if (!is_array($existing_ids)) $existing_ids = [];
            update_comment_meta(absint($review_id), '_legitx_review_photo_ids', array_values(array_unique(array_merge(array_map('absint', $existing_ids), $attachment_ids))));
        }

        return new WP_REST_Response([
            'success' => true,
            'reviewId' => $review_id,
            'urls' => $urls,
            'attachmentIds' => $attachment_ids,
        ], 200);
    }


}

$legitx_request_engine_loader_file = plugin_dir_path(__FILE__) . 'class-legitx-request-engine-loader.php';
if (file_exists($legitx_request_engine_loader_file)) {
    require_once $legitx_request_engine_loader_file;
}
