<?php
/** Bound anonymous and public widget submissions before database or media writes. */
if (!defined('ABSPATH')) exit;

final class Legitx_Public_Review_Admission {
    const LIMIT = 10;
    const WINDOW = 600;
    public static function check() {
        // Use the direct peer address, not user-controlled forwarded-IP headers.
        $peer = isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
        $peer = filter_var($peer, FILTER_VALIDATE_IP) ?: 'unknown';
        $user_id = get_current_user_id();
        $key = 'legitx_review_rate_' . substr(wp_hash($user_id ? 'account:' . $user_id : 'peer:' . $peer), 0, 32);
        $count = (int) get_transient($key);
        if ($count >= self::LIMIT) {
            return new WP_Error('legitx_review_rate_limited', 'Too many review submissions. Please try again in a few minutes.', ['status' => 429]);
        }
        // Best-effort throttle; hosting upload limits and perimeter protections still apply.
        set_transient($key, $count + 1, self::WINDOW);
        return true;
    }
}
