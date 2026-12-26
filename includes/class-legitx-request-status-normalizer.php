<?php
/**
 * Keeps request API statuses aligned with the database state.
 */

if (!defined('ABSPATH')) exit;

if (!class_exists('Legitx_Request_Status_Normalizer')) {
    class Legitx_Request_Status_Normalizer {
        public function __construct() {
            add_filter('rest_post_dispatch', [$this, 'normalize_requests_response_status'], 10, 3);
        }

        public function normalize_requests_response_status($response, $server, $request) {
            if (!is_object($request) || !method_exists($request, 'get_route') || !method_exists($request, 'get_method')) return $response;
            if ($request->get_method() !== 'GET') return $response;
            if (!in_array($request->get_route(), ['/legitx/v1/requests', '/legitx/v1/requests'], true)) return $response;
            if (!($response instanceof WP_REST_Response)) return $response;

            $data = $response->get_data();
            if (!is_array($data)) return $response;

            foreach ($data as &$row) {
                if (!is_array($row)) continue;
                if (($row['status'] ?? '') === 'completed' && !empty($row['sent']) && $row['sent'] !== '-') {
                    $row['status'] = 'sent';
                    $row['submitted'] = false;
                }
            }
            unset($row);

            $response->set_data($data);
            return $response;
        }
    }
}

new Legitx_Request_Status_Normalizer();
