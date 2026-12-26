<?php
/**
 * Optional, isolated SMTP transport for LegitX-generated mail.
 * WordPress mail mode delegates to wp_mail(); native mode uses WordPress's
 * bundled PHPMailer with a fresh instance and never falls back to wp_mail().
 */

if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/class-legitx-view-input.php';
require_once __DIR__ . '/class-legitx-smtp-private-key.php';

if (!class_exists('Legitx_SMTP')) {
    class Legitx_SMTP {
        const OPTION_NAME = 'legitx_smtp_settings';
        const LAST_ERROR_OPTION = 'legitx_last_mail_error';

        const CIPHER_FIELD = 'password_ciphertext';
        const CIPHER_VERSION = 'v1:';

        public static function defaults() {
            return [
                'enabled' => false,
                'host' => '',
                'port' => 587,
                'encryption' => 'tls',
                'username' => '',
            ];
        }

        private static function stored() {
            $stored = get_option(self::OPTION_NAME, []);
            return is_array($stored) ? $stored : [];
        }

        // This accessor is safe for other admin modules. It never returns either secret.
        public static function get_settings() {
            $stored = self::stored();
            return array_replace(self::defaults(), array_intersect_key($stored, self::defaults()));
        }

        private static function valid_password(#[\SensitiveParameter] $password) {
            return is_string($password) && $password !== '' && strlen($password) <= 4096
                && !str_contains($password, "\0") && !str_contains($password, "\r") && !str_contains($password, "\n");
        }

        private static function encryption_key() {
            // Deliberately independent of WordPress salts and database contents.
            if (!function_exists('sodium_crypto_secretbox') || !function_exists('sodium_crypto_secretbox_open')) return null;
            if (!defined('LEGITX_SMTP_ENCRYPTION_KEY')) return Legitx_SMTP_Private_Key::read();
            // Host-managed keys remain authoritative; never try a different key on failure.
            $key = LEGITX_SMTP_ENCRYPTION_KEY;
            if (!is_string($key) || !preg_match('/^[a-fA-F0-9]{64}$/D', $key)) return null;
            return hex2bin($key);
        }

        private static function seal(#[\SensitiveParameter] $password) {
            $key = self::encryption_key();
            if ($key === null || !self::valid_password($password)) return null;
            try {
                $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
                return self::CIPHER_VERSION . base64_encode($nonce . sodium_crypto_secretbox($password, $nonce, $key));
            } catch (\Throwable $exception) {
                return null;
            }
        }

        private static function open(#[\SensitiveParameter] $ciphertext) {
            $key = self::encryption_key();
            if ($key === null || !is_string($ciphertext) || !str_starts_with($ciphertext, self::CIPHER_VERSION) || strlen($ciphertext) > 5600) return null;
            $payload = base64_decode(substr($ciphertext, strlen(self::CIPHER_VERSION)), true);
            if ($payload === false || strlen($payload) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) return null;
            try {
                $nonce = substr($payload, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
                $password = sodium_crypto_secretbox_open(substr($payload, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $nonce, $key);
                return self::valid_password($password) ? $password : null;
            } catch (\Throwable $exception) {
                return null;
            }
        }

        private static function credential(#[\SensitiveParameter] $stored) {
            // A configured external password is authoritative, even if invalid. Never silently fall back.
            if (defined('LEGITX_SMTP_PASSWORD')) {
                $password = LEGITX_SMTP_PASSWORD;
                return self::valid_password($password) ? ['state' => 'external', 'password' => $password] : ['state' => 'unavailable', 'password' => null];
            }
            // If a ciphertext key exists, do not fall back to a legacy plaintext field.
            if (array_key_exists(self::CIPHER_FIELD, $stored)) {
                $password = self::open($stored[self::CIPHER_FIELD]);
                return $password === null ? ['state' => 'unavailable', 'password' => null] : ['state' => 'encrypted', 'password' => $password];
            }
            if (array_key_exists('password', $stored) && $stored['password'] !== '') {
                return self::valid_password($stored['password']) ? ['state' => 'legacy', 'password' => $stored['password']] : ['state' => 'unavailable', 'password' => null];
            }
            return ['state' => 'missing', 'password' => null];
        }

        /** Non-secret setup state; no key or password is returned to the admin. */
        public static function protection_status() {
            if (defined('LEGITX_SMTP_PASSWORD')) return self::valid_password(LEGITX_SMTP_PASSWORD) ? 'external' : 'external_invalid';
            if (defined('LEGITX_SMTP_ENCRYPTION_KEY') && (!is_string(LEGITX_SMTP_ENCRYPTION_KEY) || !preg_match('/^[a-fA-F0-9]{64}$/D', LEGITX_SMTP_ENCRYPTION_KEY))) return 'key_invalid';
            if (!function_exists('sodium_crypto_secretbox') || !function_exists('sodium_crypto_secretbox_open')) return 'sodium_missing';
            return self::encryption_key() === null ? 'key_missing' : 'key_ready';
        }

        public static function delivery_ready() {
            $settings = self::get_settings();
            if (empty($settings['enabled'])) return true; // Use the normal WordPress mail transport.
            return self::valid_host($settings['host']) && (int) $settings['port'] >= 1 && (int) $settings['port'] <= 65535 && in_array($settings['encryption'], ['none', 'tls', 'ssl'], true) && ($settings['username'] === '' || self::credential(self::stored())['password'] !== null);
        }

        public static function credential_status() {
            return self::credential(self::stored())['state'];
        }

        private static function persist(#[\SensitiveParameter] $settings) {
            // A false return from update_option() may mean unchanged; verify the stored result.
            update_option(self::OPTION_NAME, $settings, false);
            return self::stored() === $settings;
        }

        public function migrate_legacy() {
            if (!current_user_can('manage_options')) return;
            $stored = self::stored();
            // A copied key must be able to recover the existing ciphertext first.
            if (!defined('LEGITX_SMTP_ENCRYPTION_KEY') && !defined('LEGITX_SMTP_PASSWORD')
                && (!array_key_exists(self::CIPHER_FIELD, $stored) || self::credential($stored)['state'] === 'encrypted')) {
                Legitx_SMTP_Private_Key::migrate_legacy();
            }
            if (!array_key_exists('password', $stored)) return;
            $credential = self::credential($stored);
            $next = $stored;
            // A different externally configured password may be a deliberate rotation. Preserve
            // the previous recovery credential until the administrator explicitly saves settings.
            if ($credential['state'] === 'external' && $stored['password'] !== '' && $stored['password'] !== $credential['password']) return;
            if ($credential['state'] === 'external' || $credential['state'] === 'encrypted' || $credential['state'] === 'missing') {
                unset($next['password']);
            } elseif ($credential['state'] === 'legacy') {
                $sealed = self::seal($credential['password']);
                // Verify cryptographic recovery before removing the legacy credential.
                if ($sealed === null || self::open($sealed) !== $credential['password']) return;
                $next[self::CIPHER_FIELD] = $sealed;
                unset($next['password']);
            } else {
                return;
            }
            // Avoid overwriting settings changed by another administrator since the read.
            if (self::stored() === $stored) self::persist($next);
        }

        public function __construct() {
            add_action('admin_init', [$this, 'redact_stored_failure']);
            add_action('admin_init', [$this, 'migrate_legacy']);
            add_action('admin_post_legitx_save_smtp', [$this, 'handle_save']);
            add_action('admin_post_legitx_clear_mail_failure', [$this, 'handle_clear_mail_failure']);
            add_action('admin_post_legitx_initialize_smtp_protection', [$this, 'handle_initialize_protection']);
            add_action('legitx_admin_tab_content', [$this, 'render_admin_form'], 5);
            add_filter('legitx_native_page_replaces_root', [$this, 'replace_root'], 10, 2);
        }

        public function replace_root($replaces, $current_page) {
            return $current_page === 'legitx-reviews-settings' ? true : $replaces;
        }

        /** A single explicitly configured SMTP host, not PHPMailer's host-list syntax. */
        private static function valid_host($host) {
            if (!is_string($host) || $host === '' || strlen($host) > 253) return false;
            if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP)) {
                return $host === trim($host, '[]') || $host === '[' . trim($host, '[]') . ']';
            }
            return (bool) preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.?$/iD', $host);
        }

        public static function transport_id() {
            return self::get_settings()['enabled'] ? 'native' : 'wordpress';
        }

        public static function transport_label($transport) {
            return $transport === 'native' ? __('LegitX SMTP', 'legitx-reviews') : __('WordPress mail', 'legitx-reviews');
        }

        /** Only this plugin's mail uses this instance; never modify global PHPMailer. */
        public static function configure_smtp($phpmailer) {
            $settings = self::get_settings();
            if (empty($settings['enabled']) || !self::delivery_ready()) return false;

            $phpmailer->isSMTP();
            $phpmailer->Host = filter_var($settings['host'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? '[' . $settings['host'] . ']' : $settings['host'];
            $phpmailer->Port = (int) $settings['port'];
            $phpmailer->SMTPAuth = $settings['username'] !== '';
            $phpmailer->Username = $phpmailer->SMTPAuth ? $settings['username'] : '';
            $phpmailer->Password = $phpmailer->SMTPAuth ? (self::credential(self::stored())['password'] ?? '') : '';
            if ($settings['encryption'] === 'tls') $phpmailer->SMTPSecure = 'tls';
            elseif ($settings['encryption'] === 'ssl') $phpmailer->SMTPSecure = 'ssl';
            else $phpmailer->SMTPSecure = '';
            $phpmailer->SMTPDebug = 0;
            $phpmailer->Timeout = 15;
            return true;
        }

        /**
         * All callers supply a single recipient and only Content-Type, From,
         * Reply-To headers generated by this plugin. Use WordPress's bundled
         * mailer for SMTP isolation; no network call or fallback via WordPress
         * hooks in native mode, including when another SMTP plugin is active.
         */
        public static function send($to, $subject, $message, $headers = []) {
            if (self::transport_id() === 'wordpress') {
                $sent = wp_mail($to, $subject, $message, $headers);
                if (!$sent) self::record_failure(__('WordPress mail reported a delivery failure. Check the site mail provider.', 'legitx-reviews'));
                return (bool) $sent;
            }
            if (!self::delivery_ready()) {
                self::record_failure(__('LegitX SMTP is enabled but its configuration or credential is unavailable. Review Email Delivery settings. No alternate transport was used.', 'legitx-reviews'));
                return false;
            }
            try {
                // Reuse core's maintained PHPMailer library; each send gets
                // separate state. Do not register pre_wp_mail/phpmailer_init
                // hooks, which other SMTP providers can short-circuit/modify.
                if (!class_exists('PHPMailer\PHPMailer\PHPMailer', false)) {
                    require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
                }
                if (!class_exists('PHPMailer\\PHPMailer\\SMTP', false)) require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
                if (!class_exists('PHPMailer\\PHPMailer\\Exception', false)) require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
                $mailer = new \PHPMailer\PHPMailer\PHPMailer(true);
                if (!self::configure_smtp($mailer)) {
                    throw new \RuntimeException('SMTP configuration unavailable');
                }

                $settings = self::get_settings();
                $from = is_email($settings['username']) ? $settings['username'] : '';
                $domain = preg_replace('/^www\./i', '', (string) wp_parse_url(home_url(), PHP_URL_HOST));
                $default_from = is_email('wordpress@' . $domain) ? 'wordpress@' . $domain : sanitize_email(get_option('admin_email'));
                $from_name = sanitize_text_field(get_bloginfo('name'));
                $reply_to = '';
                $html = false;
                foreach ($headers as $header) {
                    if (!is_string($header) || strpbrk($header, "\r\n") !== false) throw new \RuntimeException('Invalid header');
                    $parts = explode(':', $header, 2);
                    if (count($parts) !== 2) throw new \RuntimeException('Invalid header');
                    $value = trim($parts[1]);
                    switch (strtolower(trim($parts[0]))) {
                        case 'content-type':
                            $html = strtolower(trim(explode(';', $value, 2)[0])) === 'text/html';
                            break;
                        case 'from':
                            if (preg_match('/^(.*?)\s*<([^<>]+)>$/D', $value, $parts)) {
                                $from_name = sanitize_text_field($parts[1]);
                                if ($from === '' && is_email($parts[2])) $from = $parts[2];
                            } elseif ($from === '' && is_email($value)) $from = $value;
                            break;
                        case 'reply-to':
                            if (!is_email($value)) throw new \RuntimeException('Invalid reply address');
                            $reply_to = $value;
                            break;
                        default:
                            throw new \RuntimeException('Unsupported header');
                    }
                }
                $from = $from !== '' ? $from : $default_from;
                if (!is_email($from) || !is_email($to)) throw new \RuntimeException('Invalid mail address');
                $mailer->CharSet = 'UTF-8';
                $mailer->setFrom($from, $from_name);
                $mailer->addAddress($to);
                if ($reply_to !== '') $mailer->addReplyTo($reply_to);
                $mailer->isHTML($html);
                $mailer->Subject = str_replace(["\r", "\n"], '', (string) $subject);
                $mailer->Body = (string) $message;
                if ($html) $mailer->AltBody = wp_strip_all_tags($message);
                if ($mailer->send()) return true;
            } catch (\Throwable $exception) {
                // Never display or log the provider exception, credentials,
                // host, message or recipient. No retry via another transport.
            }
            self::record_failure(__('LegitX SMTP could not send the message. Check saved host, port, encryption, username and password, and provider logs. No alternate transport was used.', 'legitx-reviews'));
            return false;
        }

        private static function record_failure($message) {
            update_option(self::LAST_ERROR_OPTION, [
                'message' => $message,
                'time' => current_time('mysql', true),
                'redacted' => true,
            ], false);
        }

        public function log_failure($wp_error) {
            if (!is_wp_error($wp_error)) return;
            self::record_failure(__('WordPress reported a mail transport failure. Check the configured mail provider or server logs for details.', 'legitx-reviews'));
        }

        public function handle_initialize_protection() {
            if (!current_user_can('manage_options')) wp_die(esc_html__('Insufficient permissions.', 'legitx-reviews'));
            check_admin_referer('legitx_initialize_smtp_protection');
            $status = self::protection_status();
            // Explicit host configuration remains authoritative, even when invalid.
            if ($status === 'key_ready' || $status === 'external') {
                $result = 'key_ready';
            } elseif ($status !== 'key_missing' || defined('LEGITX_SMTP_ENCRYPTION_KEY') || defined('LEGITX_SMTP_PASSWORD')) {
                $result = 'host_configuration_required';
            } else {
                $result = Legitx_SMTP_Private_Key::initialize(array_key_exists(self::CIPHER_FIELD, self::stored()));
            }
            wp_safe_redirect(add_query_arg(['page' => 'legitx-reviews-settings', 'legitx_protection_result' => $result], admin_url('admin.php')));
            exit;
        }

        public function handle_clear_mail_failure() {
            if (!current_user_can('manage_options')) wp_die(esc_html__('Insufficient permissions.', 'legitx-reviews'));
            check_admin_referer('legitx_clear_mail_failure');
            delete_option(self::LAST_ERROR_OPTION);
            $cleared = get_option(self::LAST_ERROR_OPTION, false) === false;
            wp_safe_redirect(add_query_arg(['page' => 'legitx-reviews-settings', 'legitx_mail_failure_cleared' => $cleared ? '1' : '0'], admin_url('admin.php')));
            exit;
        }

        public function redact_stored_failure() {
            if (!current_user_can('manage_options')) return;
            $error = get_option(self::LAST_ERROR_OPTION);
            if (!is_array($error) || empty($error['message']) || !empty($error['redacted'])) return;
            update_option(self::LAST_ERROR_OPTION, [
                'message' => __('WordPress reported a mail transport failure. Check the configured mail provider or server logs for details.', 'legitx-reviews'),
                'time' => sanitize_text_field($error['time'] ?? ''),
                'redacted' => true,
            ], false);
        }

        public function check_permission() { return current_user_can('manage_options'); }

        private function save(#[\SensitiveParameter] $input) {
            $stored = self::stored();
            $current = self::get_settings();
            $password_input = array_key_exists('password', $input) ? $input['password'] : '';
            $clear = ($input['clear_password'] ?? '') === '1';
            if (!is_string($password_input) || ($password_input !== '' && !self::valid_password($password_input))) {
                return new WP_Error('legitx_smtp_invalid_credential', __('The supplied SMTP password is invalid.', 'legitx-reviews'));
            }
            if ($clear && $password_input !== '') return new WP_Error('legitx_smtp_conflicting_credential', __('Choose either a replacement password or removal.', 'legitx-reviews'));
            $port = $input['port'] ?? $current['port'];
            if (!(is_int($port) || is_string($port)) || !preg_match('/^[0-9]{1,5}$/D', (string) $port) || (int) $port < 1 || (int) $port > 65535) {
                return new WP_Error('legitx_smtp_invalid_port', __('Enter an SMTP port between 1 and 65535.', 'legitx-reviews'));
            }
            $sanitized = [
                'enabled' => ($input['enabled'] ?? '') === '1',
                'host' => isset($input['host']) && is_string($input['host']) ? sanitize_text_field($input['host']) : $current['host'],
                'port' => (int) $port,
                'encryption' => isset($input['encryption']) && in_array($input['encryption'], ['none', 'tls', 'ssl'], true) ? $input['encryption'] : $current['encryption'],
                'username' => isset($input['username']) && is_string($input['username']) ? sanitize_text_field($input['username']) : $current['username'],
            ];
            $credential = self::credential($stored);
            if (defined('LEGITX_SMTP_PASSWORD')) {
                if ($password_input !== '' || $clear) return new WP_Error('legitx_smtp_external_credential', __('The SMTP password is managed in server configuration.', 'legitx-reviews'));
                // Do not store a duplicate. An invalid external value must not erase a recovery copy.
                if ($credential['state'] !== 'external') {
                    if ($sanitized['enabled']) return new WP_Error('legitx_smtp_invalid_external', __('The server-configured SMTP password is unavailable.', 'legitx-reviews'));
                    $sanitized += array_intersect_key($stored, array_flip(['password', self::CIPHER_FIELD]));
                }
            } elseif (!$clear) {
                if ($password_input !== '') {
                    $ciphertext = self::seal($password_input);
                    if ($ciphertext === null || self::open($ciphertext) !== $password_input) {
                        return new WP_Error('legitx_smtp_protection_required', __('Initialize password protection in Email Delivery or configure a valid server-managed key before saving a password.', 'legitx-reviews'));
                    }
                    $sanitized[self::CIPHER_FIELD] = $ciphertext;
                } elseif ($credential['state'] === 'legacy') {
                    $ciphertext = self::seal($credential['password']);
                    if ($ciphertext !== null && self::open($ciphertext) === $credential['password']) {
                        $sanitized[self::CIPHER_FIELD] = $ciphertext;
                    } elseif (!$sanitized['enabled']) {
                        // Always permit disabling SMTP without destroying an existing recovery credential.
                        $sanitized['password'] = $stored['password'];
                    } else {
                        return new WP_Error('legitx_smtp_migration_required', __('Protect the existing SMTP password using server configuration before saving enabled SMTP settings.', 'legitx-reviews'));
                    }
                } elseif (array_key_exists(self::CIPHER_FIELD, $stored)) {
                    $sanitized[self::CIPHER_FIELD] = $stored[self::CIPHER_FIELD];
                } elseif (array_key_exists('password', $stored) && $credential['state'] === 'unavailable') {
                    // Preserve an unreadable legacy credential only when disabling. Explicit removal is supported.
                    if ($sanitized['enabled']) return new WP_Error('legitx_smtp_unavailable', __('The existing credential is unavailable. Replace it securely or disable SMTP.', 'legitx-reviews'));
                    $sanitized['password'] = $stored['password'];
                }
            }
            if ($sanitized['enabled'] && (!self::valid_host($sanitized['host']) || ($sanitized['username'] !== '' && self::credential($sanitized)['password'] === null))) {
                return new WP_Error('legitx_smtp_incomplete', __('Enter a valid single mail host and a protected password for authenticated SMTP, or disable SMTP.', 'legitx-reviews'));
            }
            if (self::stored() !== $stored || !self::persist($sanitized)) {
                return new WP_Error('legitx_smtp_save_failed', __('SMTP settings could not be saved. The existing configuration was not deliberately removed. Reload and retry.', 'legitx-reviews'));
            }
            return true;
        }

        public function handle_save() {
            if (!current_user_can('manage_options')) wp_die(esc_html__('Insufficient permissions.', 'legitx-reviews'));
            check_admin_referer('legitx_save_smtp');
            // Passwords are opaque: unslash WordPress request escaping exactly once, then validate
            // their type, byte length and forbidden control characters in save(). Do not text-sanitize them.
            $input = [
                'enabled' => isset($_POST['enabled']) && is_string($_POST['enabled']) ? sanitize_text_field(wp_unslash($_POST['enabled'])) : '',
                'host' => isset($_POST['host']) && is_string($_POST['host']) ? sanitize_text_field(wp_unslash($_POST['host'])) : '',
                'port' => isset($_POST['port']) && is_string($_POST['port']) ? sanitize_text_field(wp_unslash($_POST['port'])) : '',
                'encryption' => isset($_POST['encryption']) && is_string($_POST['encryption']) ? sanitize_key(wp_unslash($_POST['encryption'])) : '',
                'username' => isset($_POST['username']) && is_string($_POST['username']) ? sanitize_text_field(wp_unslash($_POST['username'])) : '',
                'clear_password' => isset($_POST['clear_password']) && is_string($_POST['clear_password']) ? sanitize_text_field(wp_unslash($_POST['clear_password'])) : '',
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Opaque password; validated without altering bytes in save().
                'password' => isset($_POST['password']) ? (is_string($_POST['password']) ? wp_unslash($_POST['password']) : null) : '',
            ];
            // Null here represents a malformed array, not an empty password.
            $result = $this->save($input);
            $args = ['page' => 'legitx-reviews-settings'];
            if (is_wp_error($result)) {
                $args['legitx_smtp_error'] = $result->get_error_code();
            } else {
                $args['legitx_smtp_saved'] = '1';
            }
            wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
            exit;
        }

        public function render_admin_form($current_page = '') {
            if (!is_admin() || !current_user_can('manage_options')) return;
            $page = $current_page ?: (Legitx_View_Input::key('page'));
            // Moved off Diagnostics (a status/read page) onto Settings, where
            // outbound-mail configuration actually belongs.
            if ($page !== 'legitx-reviews-settings') return;

            $settings = self::get_settings();
            $last_error = get_option(self::LAST_ERROR_OPTION);
            $credential_state = self::credential_status();
            $protection_state = self::protection_status();
            if (!defined('LEGITX_SMTP_ENCRYPTION_KEY') && !defined('LEGITX_SMTP_PASSWORD') && Legitx_SMTP_Private_Key::legacy_pending()) {
                echo '<p class="notice notice-warning inline">' . esc_html__('Existing SMTP credentials remain available. Automatic key migration has not completed; check that WordPress uploads are writable and same-site web protection can be verified. LegitX will retry.', 'legitx-reviews') . '</p>';
            }
            $stored = self::stored();
            $legacy_present = array_key_exists('password', $stored) && $stored['password'] !== '';

            legitx_native_header('System', 'Email delivery, health, data, and advanced administration');

            if (Legitx_View_Input::has('legitx_smtp_saved')) {
                echo '<div class="notice notice-success is-dismissible"><p><strong>LegitX Reviews:</strong> SMTP settings saved.</p></div>';
            }

            $smtp_errors = [
                'legitx_smtp_invalid_credential' => __('The supplied SMTP password is invalid.', 'legitx-reviews'),
                'legitx_smtp_conflicting_credential' => __('Choose either a replacement password or removal.', 'legitx-reviews'),
                'legitx_smtp_invalid_port' => __('Enter an SMTP port between 1 and 65535.', 'legitx-reviews'),
                'legitx_smtp_external_credential' => __('The SMTP password is managed in server configuration.', 'legitx-reviews'),
                'legitx_smtp_invalid_external' => __('The server-configured SMTP password is unavailable.', 'legitx-reviews'),
                'legitx_smtp_protection_required' => __('Set up password protection before entering a new SMTP password. Or select WordPress mail transport.', 'legitx-reviews'),
                'legitx_smtp_migration_required' => __('Protect the existing SMTP password before enabling built-in SMTP.', 'legitx-reviews'),
                'legitx_smtp_unavailable' => __('The existing credential is unavailable. Restore protection or use WordPress mail transport.', 'legitx-reviews'),
                'legitx_smtp_incomplete' => __('Enter a valid single mail host and protected password for authenticated SMTP, or select WordPress mail transport.', 'legitx-reviews'),
                'legitx_smtp_save_failed' => __('SMTP settings could not be saved. Reload and retry.', 'legitx-reviews'),
            ];
            $smtp_error = Legitx_View_Input::key('legitx_smtp_error');
            if (isset($smtp_errors[$smtp_error])) {
                echo '<div class="notice notice-error is-dismissible"><p><strong>' . esc_html__('SMTP settings not saved:', 'legitx-reviews') . '</strong> ' . esc_html($smtp_errors[$smtp_error]) . '</p></div>';
            }
            if (Legitx_View_Input::has('legitx_mail_failure_cleared')) {
                if (Legitx_View_Input::key('legitx_mail_failure_cleared') === '1') {
                    echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('Mail failure history cleared. New failures will be shown here.', 'legitx-reviews') . '</p></div>';
                } else {
                    echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html__('Mail failure history could not be cleared, or a new failure occurred. Reload and retry.', 'legitx-reviews') . '</p></div>';
                }
            }

            $protection_result = Legitx_View_Input::key('legitx_protection_result');
            $protection_notices = [
                'key_ready' => __('Password protection is ready. You can enter your SMTP password below.', 'legitx-reviews'),
                'restore_required' => __('An encrypted password already exists but its key is missing. Restore the original key; no replacement key was generated.', 'legitx-reviews'),
                'storage_unavailable' => __('The server does not provide a safe writable private key directory. Follow the manual setup instructions or ask your host to configure a key.', 'legitx-reviews'),
                'host_configuration_required' => __('Existing server configuration or missing PHP Sodium prevents automatic setup. Follow the manual setup instructions.', 'legitx-reviews'),
            ];
            if (isset($protection_notices[$protection_result])) {
                echo '<div class="notice ' . ($protection_result === 'key_ready' ? 'notice-success' : 'notice-warning') . ' is-dismissible"><p>' . esc_html($protection_notices[$protection_result]) . '</p></div>';
            }
            echo '<div class="legitx-canvas flex flex-col gap-5">';
            legitx_native_section_title('Email Delivery');
            legitx_native_card_open('Email Delivery');
            echo '<p>' . esc_html__('Choose WordPress mail to use your existing site mail provider. LegitX SMTP uses only the saved account below for LegitX emails; other WordPress and WooCommerce email is unaffected. Send a test after saving and verify receipt.', 'legitx-reviews') . '</p>';
            echo '<p><strong>' . esc_html__('Current transport:', 'legitx-reviews') . '</strong> ' . esc_html($settings['enabled'] ? __('LegitX SMTP', 'legitx-reviews') : __('WordPress mail (existing site configuration)', 'legitx-reviews')) . '</p>';

            if ($settings['enabled']) {
                echo '<p class="description">' . esc_html__('Native SMTP is isolated from WordPress mail providers. It will never retry through another provider. An email-shaped SMTP username is used as the From address; the email template controls the sender name and reply-to.', 'legitx-reviews') . '</p>';
                if (defined('WPMS_PLUGIN_VER') || function_exists('wp_mail_smtp') || class_exists('WPMailSMTP\\WP', false)) {
                    echo '<div class="notice notice-info inline legitx-smtp-notice" role="status"><p>' . esc_html__('WP Mail SMTP is also active. It can continue serving other site email, but LegitX uses its saved native SMTP account. To route LegitX through WP Mail SMTP instead, select WordPress mail and save.', 'legitx-reviews') . '</p></div>';
                }
            }

            if (is_array($last_error) && !empty($last_error['message'])) {
                $failure_time = !empty($last_error['time']) ? get_date_from_gmt($last_error['time'], 'M j, Y g:ia T') : __('Unknown time', 'legitx-reviews');
                echo '<div style="margin:0 0 16px;padding:10px 14px;background:#fef2f2;border:1px solid #fecaca;border-radius:6px;font-size:12px;color:#991b1b;"><p><strong>' . esc_html__('Last mail failure', 'legitx-reviews') . ' (' . esc_html($failure_time) . '):</strong> ' . esc_html($last_error['message']) . '</p>';
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
                wp_nonce_field('legitx_clear_mail_failure');
                echo '<input type="hidden" name="action" value="legitx_clear_mail_failure" />';
                echo '<button type="submit" class="button button-small">' . esc_html__('Clear Mail Failure', 'legitx-reviews') . '</button></form></div>';
            }

            if ($protection_state === 'key_missing' && !defined('LEGITX_SMTP_ENCRYPTION_KEY') && !defined('LEGITX_SMTP_PASSWORD') && !array_key_exists(self::CIPHER_FIELD, $stored) && Legitx_SMTP_Private_Key::available_for_setup()) {
                echo '<div style="margin:0 0 16px;padding:12px 14px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;">';
                echo '<p><strong>' . esc_html__('Set up built-in SMTP', 'legitx-reviews') . '</strong></p><p>' . esc_html__('Initialize a dedicated encryption key once. LegitX creates a protected, randomly named directory in WordPress uploads and tests direct web access before storing the key separately from the encrypted password. Hosts that block this verification require manual configuration.', 'legitx-reviews') . '</p>';
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
                wp_nonce_field('legitx_initialize_smtp_protection');
                echo '<input type="hidden" name="action" value="legitx_initialize_smtp_protection" />';
                echo '<button type="submit" class="button button-secondary">' . esc_html__('Initialize Password Protection', 'legitx-reviews') . '</button></form></div>';
            } elseif ($protection_state === 'key_ready') {
                echo '<p><strong>' . esc_html__('Password protection:', 'legitx-reviews') . '</strong> ' . esc_html__('Ready. Enter or replace your password below.', 'legitx-reviews') . '</p>';
            } elseif ($protection_state === 'key_missing') {
                echo '<p><strong>' . esc_html__('Password protection:', 'legitx-reviews') . '</strong> ' . esc_html(array_key_exists(self::CIPHER_FIELD, $stored) ? __('Restore the original encryption key, or remove the unreadable stored credential before initializing a replacement.', 'legitx-reviews') : __('Automatic setup is unavailable on this server. Use the manual setup instructions below.', 'legitx-reviews')) . '</p>';
            }
            if ($credential_state === 'external') {
                echo '<div class="notice notice-success inline legitx-smtp-notice" role="status"><p>' . esc_html__('SMTP password is managed by server configuration.', 'legitx-reviews') . '</p></div>';
            } elseif ($credential_state === 'encrypted') {
                echo '<div class="notice notice-success inline legitx-smtp-notice" role="status"><p>' . esc_html__('SMTP password is encrypted using a dedicated key stored separately from the database.', 'legitx-reviews') . '</p></div>';
            } elseif ($credential_state === 'legacy') {
                echo '<div class="notice notice-warning inline legitx-smtp-notice" role="alert"><p>' . esc_html__('An older SMTP password remains in the database unencrypted. Initialize protection or configure a server-managed key to migrate it.', 'legitx-reviews') . '</p></div>';
            } elseif ($credential_state === 'unavailable') {
                echo '<div class="notice notice-error inline legitx-smtp-notice" role="alert"><p>' . esc_html__('The configured SMTP credential cannot be read. Authenticated SMTP will fail until the correct server configuration is restored or the credential is replaced.', 'legitx-reviews') . '</p></div>';
            }
            if ($legacy_present && in_array($credential_state, ['external', 'encrypted'], true)) {
                echo '<div class="notice notice-warning inline legitx-smtp-notice" role="alert"><p>' . esc_html__('An old database credential remains. If the server password has changed, test delivery and save settings to remove the previous credential. Otherwise reload and confirm migration completes.', 'legitx-reviews') . '</p></div>';
            }
            $protection_messages = [
                'key_missing' => __('Use Initialize Password Protection when available. If automatic setup is not supported, configure a dedicated server-managed encryption key or password.', 'legitx-reviews'),
                'key_invalid' => __('The encryption key must contain exactly 64 hexadecimal characters. Correct it in server configuration, then reload this page.', 'legitx-reviews'),
                'sodium_missing' => __('PHP Sodium is unavailable. Ask your host to enable Sodium or configure a server-managed SMTP password.', 'legitx-reviews'),
                'key_ready' => __('Password protection is ready. Enter your SMTP password below and save.', 'legitx-reviews'),
                'external_invalid' => __('The server-managed SMTP password is invalid or empty. Correct it in server configuration.', 'legitx-reviews'),
            ];
            echo '<details style="margin:0 0 16px;"><summary style="cursor:pointer;font-weight:600;">' . esc_html__('Manual SMTP password-protection setup', 'legitx-reviews') . '</summary>';
            if (isset($protection_messages[$protection_state])) {
                echo '<p>' . esc_html($protection_messages[$protection_state]) . '</p>';
            }
            echo '<ol><li>' . esc_html__('Generate a unique 32-byte random key on your server using its terminal (PHP CLI). You can also ask your host to generate it.', 'legitx-reviews') . '<p><code>' . esc_html("php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'") . '</code></p></li>';
            echo '<li>' . esc_html__('Back up wp-config.php. In your hosting file manager, add this definition before the WordPress stop-editing comment. Replace the placeholder with the generated 64-character key.', 'legitx-reviews') . '<p><code>' . esc_html("define( 'LEGITX_SMTP_ENCRYPTION_KEY', 'REPLACE_WITH_GENERATED_HEX_KEY' );") . '</code></p></li>';
            echo '<li>' . esc_html__('Reload this page. Once protection is ready, enter the SMTP account password, select LegitX SMTP, save, then send a test email. If Sodium is unavailable, have your host enable it or configure LEGITX_SMTP_PASSWORD directly in server configuration instead.', 'legitx-reviews') . '</li></ol>';
            echo '<p>' . esc_html__('Keep the key separate from the database and source control. If initialized automatically, include the site-specific protected LegitX key directory in WordPress uploads in an encrypted server backup, separately from the database. Restore it alongside the site; losing it makes stored passwords unreadable. Never share credentials or keys in support messages.', 'legitx-reviews') . '</p></details>';

            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            wp_nonce_field('legitx_save_smtp');
            echo '<input type="hidden" name="action" value="legitx_save_smtp" />';
            echo '<table class="form-table"><tbody>';
            echo '<tr><th style="width:200px;">' . esc_html__('Mail transport', 'legitx-reviews') . '</th><td><fieldset>';
            echo '<label><input type="radio" name="enabled" value="0" ' . checked($settings['enabled'], false, false) . ' /> ' . esc_html__('WordPress mail (use the existing site mail configuration)', 'legitx-reviews') . '</label><br />';
            echo '<label><input type="radio" name="enabled" value="1" ' . checked($settings['enabled'], true, false) . ' /> ' . esc_html__('LegitX SMTP (use the account below)', 'legitx-reviews') . '</label></fieldset>';
            if (!in_array($protection_state, ['key_ready', 'external'], true)) {
                echo '<p class="description">' . esc_html__('Authenticated LegitX SMTP requires password protection. WordPress mail does not require any LegitX password.', 'legitx-reviews') . '</p>';
            }
            echo '</td></tr>';
            echo '<tr><th><label for="legitx_smtp_host">SMTP host</label></th><td><input type="text" id="legitx_smtp_host" name="host" value="' . esc_attr($settings['host']) . '" placeholder="smtp.example.com" style="width:100%;max-width:320px;" /></td></tr>';
            echo '<tr><th><label for="legitx_smtp_port">Port</label></th><td><input type="number" id="legitx_smtp_port" name="port" value="' . esc_attr($settings['port']) . '" class="small-text" /></td></tr>';
            echo '<tr><th><label for="legitx_smtp_encryption">Encryption</label></th><td><select id="legitx_smtp_encryption" name="encryption">';
            foreach (['tls' => 'TLS (recommended)', 'ssl' => 'SSL', 'none' => 'None'] as $value => $label) {
                echo '<option value="' . esc_attr($value) . '" ' . selected($settings['encryption'], $value, false) . '>' . esc_html($label) . '</option>';
            }
            echo '</select></td></tr>';
            echo '<tr><th><label for="legitx_smtp_username">Username</label></th><td><input type="text" id="legitx_smtp_username" name="username" value="' . esc_attr($settings['username']) . '" style="width:100%;max-width:320px;" /></td></tr>';
            echo '<tr><th><label for="legitx_smtp_password">' . esc_html__('Password', 'legitx-reviews') . '</label></th><td>';
            if (defined('LEGITX_SMTP_PASSWORD')) {
                echo '<span>' . esc_html__('Managed in server configuration; edit there.', 'legitx-reviews') . '</span>';
            } elseif ($protection_state !== 'key_ready') {
                echo '<span>' . esc_html__('Initialize Password Protection above, or use the manual server configuration if automatic setup is unavailable.', 'legitx-reviews') . '</span>';
                if ($credential_state !== 'missing') {
                    echo '<p><label><input type="checkbox" name="clear_password" value="1" /> ' . esc_html__('Remove the stored password (disable SMTP or remove the username first).', 'legitx-reviews') . '</label></p>';
                }
            } else {
                $placeholder = in_array($credential_state, ['legacy', 'encrypted', 'unavailable'], true) ? __('Leave blank to keep existing credential', 'legitx-reviews') : __('Enter a password', 'legitx-reviews');
                echo '<input type="password" id="legitx_smtp_password" name="password" value="" autocomplete="new-password" placeholder="' . esc_attr($placeholder) . '" style="width:100%;max-width:320px;" />';
                if ($credential_state !== 'missing') {
                    echo '<p><label><input type="checkbox" name="clear_password" value="1" /> ' . esc_html__('Remove the stored password (disable SMTP or remove the username if not replacing it).', 'legitx-reviews') . '</label></p>';
                }
            }
            echo '</td></tr>';
            echo '</tbody></table>';
            submit_button('Save SMTP Settings');
            echo '</form>';

            if (isset($GLOBALS['legitx_diagnostics_test_email']) && $GLOBALS['legitx_diagnostics_test_email'] instanceof Legitx_Diagnostics_Test_Email) {
                $GLOBALS['legitx_diagnostics_test_email']->render_inline();
            }

            legitx_native_card_close();
            echo '</div>'; // end canvas
        }
    }
}

new Legitx_SMTP();
