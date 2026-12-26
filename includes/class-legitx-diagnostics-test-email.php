<?php
/**
 * Adds a real "send test email" control to the Diagnostics page, so wp_mail
 * deliverability can be verified directly rather than only inferred from
 * automation status booleans.
 */

if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/class-legitx-view-input.php';

if (!class_exists('Legitx_Diagnostics_Test_Email')) {
    class Legitx_Diagnostics_Test_Email {
        public function __construct() {
            add_action('admin_post_legitx_send_diagnostics_test_email', [$this, 'handle_send']);
            // Not hooked to legitx_admin_tab_content directly — rendered
            // inline from within class-legitx-smtp.php's card instead, via
            // render_inline() below, so SMTP config and its test button sit
            // in one "Email Delivery" card rather than two.
        }

        public function handle_send() {
            if (!current_user_can('manage_options')) wp_die('Insufficient permissions.');
            check_admin_referer('legitx_send_diagnostics_test_email');

            $to = wp_get_current_user()->user_email;
            $transport = Legitx_SMTP::transport_id();
            $sent = Legitx_SMTP::send($to, 'LegitX Reviews test email', 'This is a test email sent by ' . Legitx_SMTP::transport_label($transport) . '. Verify actual receipt to confirm delivery.');

            wp_safe_redirect(add_query_arg(['page' => 'legitx-reviews-settings', 'legitx_test_email' => $sent ? 'ok' : 'error', 'legitx_test_transport' => $transport], admin_url('admin.php')));
            exit;
        }

        // No card/wrapper of its own — the caller (SMTP's Email Delivery
        // card) supplies that, so this renders as a sub-section within it.
        public function render_inline() {
            if (!is_admin() || !current_user_can('manage_options')) return;

            if (Legitx_View_Input::has('legitx_test_email')) {
                $ok = Legitx_View_Input::text('legitx_test_email') === 'ok';
                $transport = Legitx_View_Input::key('legitx_test_transport');
                $label = in_array($transport, ['native', 'wordpress'], true) ? Legitx_SMTP::transport_label($transport) : __('Selected transport', 'legitx-reviews');
                echo '<div class="notice notice-' . ($ok ? 'success' : 'error') . ' is-dismissible"><p><strong>' . esc_html($label) . ':</strong> ' . esc_html($ok ? __('Message accepted. Verify inbox delivery.', 'legitx-reviews') : __('Test failed. Review saved settings and the mail failure notice.', 'legitx-reviews')) . '</p></div>';
            }

            $to = wp_get_current_user()->user_email;
            echo '<h4 class="text-xs font-bold text-slate-900 uppercase tracking-wide mt-5 mb-2">Send Test Email</h4>';
            echo '<p class="text-xs text-slate-500 mb-3">Sends a real email using the saved transport above. Unsaved changes are not tested.</p>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            wp_nonce_field('legitx_send_diagnostics_test_email');
            echo '<input type="hidden" name="action" value="legitx_send_diagnostics_test_email" />';
            echo '<button type="submit" class="button button-secondary">Send Test Email to ' . esc_html($to) . '</button>';
            echo '</form>';
        }
    }
}

// Stored globally (not just `new`) so class-legitx-smtp.php can call
// render_inline() on this same instance instead of creating a second one,
// which would double-register the admin_post handler below.
$GLOBALS['legitx_diagnostics_test_email'] = new Legitx_Diagnostics_Test_Email();
