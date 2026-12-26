<?php
/**
 * Dedicated SMTP key stored in a protected, random per-site uploads directory.
 *
 * The former outside-root location is read-only for upgrades; never create it.
 */
if (!defined('ABSPATH')) exit;

final class Legitx_SMTP_Private_Key {
    private const KEY_BYTES = 32;
    private const KEY_NAME = 'smtp-key.php';
    private const LOCATION_OPTION = 'legitx_smtp_key_location';
    private const KEY_PREFIX = '<?php http_response_code(404); exit; __halt_compiler();';

    private static function legacy_directory() {
        if (DIRECTORY_SEPARATOR !== '/' || !function_exists('get_current_blog_id')) return null;
        $root = realpath(ABSPATH);
        if ($root === false || $root === '/') return null;

        // DOCUMENT_ROOT is server configuration, not an HTTP request parameter.
        // Resolve and compare canonical paths; reject nested/ambiguous installations.
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Path validation is an exact canonical filesystem comparison, not text sanitization.
        $document_root = isset($_SERVER['DOCUMENT_ROOT']) && is_string($_SERVER['DOCUMENT_ROOT']) && $_SERVER['DOCUMENT_ROOT'] !== '' ? wp_unslash($_SERVER['DOCUMENT_ROOT']) : '';
        if ($document_root !== '') {
            if (realpath($document_root) !== $root) return null;
        } elseif (PHP_SAPI !== 'cli') {
            return null;
        }
        $parent = dirname($root);
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Servers may restrict PHP to the document root; decline without exposing a filesystem warning.
        if ($parent === '/' || !@is_dir($parent)) return null;
        // No shared-writable parent may contain a credential directory.
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Open_basedir or inaccessible host storage is an expected unsupported configuration, not a path to expose.
        $permissions = @fileperms($parent);
        if ($permissions === false || ($permissions & 0022) !== 0) return null;
        // Separate installs in the same parent and individual multisite blogs.
        return $parent . '/.legitx-smtp-' . substr(hash('sha256', basename($root)), 0, 16) . '-' . get_current_blog_id();
    }

    private static function private_directory($directory) {
        clearstatcache(true, $directory);
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- An inaccessible directory is unsupported, not an error path to disclose.
        if (@is_link($directory) || !@is_dir($directory) || @realpath($directory) !== $directory) return false;
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Fail closed without disclosing private filesystem paths.
        $permissions = @fileperms($directory);
        if ($permissions === false || ($permissions & 0777) !== 0700) return false;
        if (function_exists('posix_geteuid') && fileowner($directory) !== posix_geteuid()) return false;
        return true;
    }

    private static function read_legacy() {
        $directory = self::legacy_directory();
        if ($directory === null || !self::private_directory($directory)) return null;
        $path = $directory . '/' . 'smtp.key';
        clearstatcache(true, $path);
        if (is_link($path) || !is_file($path) || realpath($path) !== $path) return null;
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Permissions or a missing key must not leak a private path.
        $stat = @stat($path);
        if (!is_array($stat) || ($stat['mode'] & 0777) !== 0600 || $stat['nlink'] !== 1 || $stat['size'] !== self::KEY_BYTES || $stat['uid'] !== fileowner($directory)) return null;
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- Bounded read of an owner-only local key; remote Filesystem transports are deliberately unsupported.
        $key = @file_get_contents($path, false, null, 0, self::KEY_BYTES + 1);
        return is_string($key) && strlen($key) === self::KEY_BYTES ? $key : null;
    }

    /**
     * Only the WordPress direct/local filesystem transport is appropriate for
     * the protected uploads directory. Do not initialize the global FTP/SSH
     * abstraction or request filesystem credentials for a read-only precheck.
     */
    private static function local_writable($path) {
        if (!class_exists('WP_Filesystem_Direct', false)) {
            if (!class_exists('WP_Filesystem_Base', false)) {
                $base = ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
                if (!file_exists($base)) return false;
                require_once $base;
            }
            $direct = ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
            if (!file_exists($direct)) return false;
            require_once $direct;
        }
        $filesystem = new WP_Filesystem_Direct(null);
        return $filesystem->is_writable($path);
    }

    private static function uploads_base() {
        if (!function_exists('wp_upload_dir')) return null;
        $uploads = wp_upload_dir(null, false);
        if (!empty($uploads['error']) || empty($uploads['basedir'])) return null;
        $base = realpath($uploads['basedir']);
        return $base !== false && is_dir($base) ? $base : null;
    }

    private static function location() {
        $name = get_option(self::LOCATION_OPTION, '');
        $base = self::uploads_base();
        if (!$base || !is_string($name) || !preg_match('/^legitx-reviews-[a-f0-9]{64}$/D', $name)) return null;
        return $base . DIRECTORY_SEPARATOR . $name;
    }

    private static function read_new($directory) {
        if ($directory === null || !self::private_directory($directory)) return null;
        $path = $directory . DIRECTORY_SEPARATOR . self::KEY_NAME;
        clearstatcache(true, $path);
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Do not expose a secret path in PHP diagnostics.
        $stat = @stat($path);
        $length = strlen(self::KEY_PREFIX) + self::KEY_BYTES;
        if (is_link($path) || !is_file($path) || realpath($path) !== $path || !is_array($stat)
            || ($stat['mode'] & 0777) !== 0600 || $stat['nlink'] !== 1 || $stat['size'] !== $length || $stat['uid'] !== fileowner($directory)) return null;
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- Bounded local read; never execute the key file.
        $data = @file_get_contents($path, false, null, 0, $length + 1);
        return is_string($data) && strlen($data) === $length && str_starts_with($data, self::KEY_PREFIX)
            ? substr($data, strlen(self::KEY_PREFIX)) : null;
    }

    public static function read() {
        // Once a new key is committed, never silently revert to the old key.
        if (get_option(self::LOCATION_OPTION, '') !== '') return self::read_new(self::location());
        return self::read_legacy();
    }

    public static function available_for_setup() {
        if (get_option(self::LOCATION_OPTION, '') !== '') return false;
        $base = self::uploads_base();
        return $base !== null && self::local_writable($base);
    }

    /** Exclusive local writes; WP_Filesystem cannot provide exclusive creation. */
    private static function write_private_file($path, $contents) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- Exclusive creation of owner-only files.
        $handle = @fopen($path, 'xb');
        if (!$handle) return false;
        try {
            $stat = fstat($handle);
            if (!is_array($stat) || ($stat['mode'] & 0777) !== 0600 || $stat['nlink'] !== 1) return false;
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.PHP.NoSilencedErrors.Discouraged -- Exact, bounded local write, checked before publication.
            return @fwrite($handle, $contents) === strlen($contents);
        } finally {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the exclusive file handle.
            fclose($handle);
        }
    }

    /**
     * Before writing any key material, test the exact URL with a harmless PHP
     * guard. Do not follow redirects or send any credential. A same-origin
     * 403/404 is required; blocked loopback/CDN/offloaded uploads need host setup.
     */
    private static function verify_web_protection($name, $directory) {
        $uploads = wp_upload_dir(null, false);
        if (empty($uploads['baseurl'])) return false;
        $site = wp_parse_url(home_url('/'));
        $origin = wp_parse_url($uploads['baseurl']);
        if (!is_array($site) || !is_array($origin) || !in_array($origin['scheme'] ?? '', ['http', 'https'], true)
            || strtolower($origin['host'] ?? '') !== strtolower($site['host'] ?? '')
            || ($origin['scheme'] ?? '') !== ($site['scheme'] ?? '')
            || ($origin['port'] ?? null) !== ($site['port'] ?? null)
            || isset($origin['user']) || isset($origin['pass']) || isset($origin['query']) || isset($origin['fragment'])) return false;
        $path = $directory . DIRECTORY_SEPARATOR . self::KEY_NAME;
        if (!self::write_private_file($path, self::KEY_PREFIX . 'legitx-protection-probe')) return false;
        try {
            $url = trailingslashit($uploads['baseurl']) . $name . '/' . self::KEY_NAME;
            $response = wp_safe_remote_get($url, [
                'timeout' => 5, 'redirection' => 0, 'limit_response_size' => 512,
                'headers' => ['Cache-Control' => 'no-cache, no-store'],
            ]);
            return !is_wp_error($response) && in_array((int) wp_remote_retrieve_response_code($response), [403, 404], true);
        } finally {
            wp_delete_file($path);
        }
    }

    private static function store_key(#[\SensitiveParameter] $key) {
        if (!self::available_for_setup()) return false;
        $base = self::uploads_base();
        if (!$base) return false;
        try {
            $name = 'legitx-reviews-' . bin2hex(random_bytes(32));
        } catch (\Throwable $exception) {
            return false;
        }
        $directory = $base . DIRECTORY_SEPARATOR . $name;
        $umask = umask(0077);
        $created = false;
        $committed = false;
        try {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir, WordPress.PHP.NoSilencedErrors.Discouraged -- Exclusive private directory, beneath wp_upload_dir().
            if (!@mkdir($directory, 0700)) return false;
            $created = true;
            if (!self::private_directory($directory)) return false;
            $files = [
                '.htaccess' => "Require all denied\n",
                'web.config' => '<?xml version="1.0"?><configuration><system.webServer><security><authorization><remove users="*" roles="" verbs=""/><add accessType="Deny" users="*"/></authorization></security></system.webServer></configuration>',
                'index.php' => '<?php http_response_code(404); exit;',
            ];
            foreach ($files as $file => $contents) {
                if (!self::write_private_file($directory . DIRECTORY_SEPARATOR . $file, $contents)) return false;
            }
            if (!self::verify_web_protection($name, $directory)) return false;
            if (!self::write_private_file($directory . DIRECTORY_SEPARATOR . self::KEY_NAME, self::KEY_PREFIX . $key)) return false;
            $stored = self::read_new($directory);
            if (!is_string($stored) || !hash_equals($key, $stored)) return false;
            // Atomic publication: concurrent initialization may only publish one directory.
            $committed = add_option(self::LOCATION_OPTION, $name, '', false);
            return $committed;
        } finally {
            umask($umask);
            if ($created && !$committed) {
                // Only remove files in the directory created by this call.
                foreach (['.htaccess', 'web.config', 'index.php', self::KEY_NAME] as $file) {
                    $path = $directory . DIRECTORY_SEPARATOR . $file;
                    if (is_file($path)) wp_delete_file($path);
                }
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged -- Remove only our uncommitted empty directory.
                @rmdir($directory);
            }
        }
    }

    /** Copy the original key without changing ciphertext or deleting rollback material. */
    public static function migrate_legacy() {
        if (get_option(self::LOCATION_OPTION, '') !== '') return self::read() !== null;
        $key = self::read_legacy();
        if (!is_string($key) || get_transient('legitx_smtp_key_migration_retry')) return false;
        if (self::store_key($key)) return true;
        set_transient('legitx_smtp_key_migration_retry', 1, 3600);
        return false;
    }

    public static function legacy_pending() {
        return get_option(self::LOCATION_OPTION, '') === '' && self::read_legacy() !== null;
    }

    /** Explicit admin setup only; never rotate a key with existing ciphertext. */
    public static function initialize($has_ciphertext) {
        if (self::read() !== null) return 'key_ready';
        if ($has_ciphertext) return 'restore_required';
        if (!self::available_for_setup()) return 'storage_unavailable';
        try {
            $key = random_bytes(self::KEY_BYTES);
        } catch (\Throwable $exception) {
            return 'storage_unavailable';
        }
        self::store_key($key);
        return self::read() !== null ? 'key_ready' : 'storage_unavailable';
    }
}
