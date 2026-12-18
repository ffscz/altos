<?php
/**
 * Which plugins register content types, seen from behavior on sampled requests.
 *
 * On a sampled request (the same requests that store performance samples) every public or UI visible post type
 * and taxonomy registration is attributed to the plugin whose file called register_post_type() or
 * register_taxonomy() (first plugin frame of a short backtrace). The plugins seen are kept in the option
 * SAPM_Database::CONTENT_TYPES_OPTION, so the suggestion engine keeps suggestions to block them at most Low
 * (SAPM_Database::content_type_risk()). A known slug list covers fields only plugins and plugins not seen yet.
 *
 * Cost: hooks are added only on sampled requests, a backtrace per registration (tens per request), and at most one
 * option write per day and plugin set.
 *
 * @package ALTOS
 */

if (!defined('ABSPATH')) {
    exit;
}

final class ALTOS_Content_Types {

    /** Names kept per plugin and kind. */
    private const MAX_NAMES = 10;

    /** @var array<string,array{post_types:array<string,bool>,taxonomies:array<string,bool>}> */
    private static $seen = [];

    /** @var bool */
    private static $observing = false;

    /** @var array<string,string>|null plugin folder (or single file) => plugin file */
    private static $map = null;

    /** Start recording on this request (call before init). */
    public static function observe(): void {
        if (self::$observing) {
            return;
        }
        self::$observing = true;
        add_action('registered_post_type', [__CLASS__, 'on_post_type'], 10, 2);
        add_action('registered_taxonomy', [__CLASS__, 'on_taxonomy'], 10, 3);
        add_action('wp_loaded', [__CLASS__, 'flush'], PHP_INT_MAX);
    }

    /**
     * @param mixed $post_type
     * @param mixed $object WP_Post_Type
     */
    public static function on_post_type($post_type, $object = null): void {
        if (is_object($object) && (!empty($object->public) || !empty($object->show_ui))) {
            self::note('post_types', (string) $post_type, self::caller_plugin());
        }
    }

    /**
     * @param mixed $taxonomy
     * @param mixed $object_type
     * @param mixed $args
     */
    public static function on_taxonomy($taxonomy, $object_type = null, $args = []): void {
        $args = (array) $args;
        if (!empty($args['public']) || !empty($args['show_ui'])) {
            self::note('taxonomies', (string) $taxonomy, self::caller_plugin());
        }
    }

    /** Record a registration (public for the unit test). */
    public static function note(string $kind, string $name, string $plugin): void {
        if ($plugin === '' || $name === '' || !in_array($kind, ['post_types', 'taxonomies'], true)) {
            return;
        }
        self::$seen[$plugin][$kind][$name] = true;
    }

    /**
     * Plugin file of the first frame inside the plugins folder, '' when the caller is core, a theme, a
     * must-use plugin or ALTOS itself.
     */
    private static function caller_plugin(): string {
        if (!defined('WP_PLUGIN_DIR')) {
            return '';
        }
        $root = rtrim(str_replace('\\', '/', (string) WP_PLUGIN_DIR), '/') . '/';
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- attribution on sampled requests only
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 12) as $frame) {
            $file = isset($frame['file']) ? str_replace('\\', '/', (string) $frame['file']) : '';
            if ($file === '' || strpos($file, $root) !== 0) {
                continue;
            }
            $plugin = self::plugin_of(substr($file, strlen($root)));
            if ($plugin !== '') {
                return $plugin;
            }
        }
        return '';
    }

    /** Active plugin file of a path relative to the plugins folder (public for the unit test). */
    public static function plugin_of(string $relative): string {
        $first = explode('/', ltrim($relative, '/'))[0];
        if ($first === '') {
            return '';
        }
        if (self::$map === null) {
            self::$map = [];
            $files = (array) get_option('active_plugins', []);
            if (function_exists('is_multisite') && is_multisite()) {
                $files = array_merge($files, array_keys((array) get_site_option('active_sitewide_plugins', [])));
            }
            foreach ($files as $file) {
                $file = (string) $file;
                $dir = dirname($file);
                self::$map[$dir !== '.' ? $dir : $file] = $file;
            }
        }
        $plugin = self::$map[$first] ?? '';
        $self = defined('SAPM_PLUGIN_FILE') && function_exists('plugin_basename') ? plugin_basename(SAPM_PLUGIN_FILE) : 'altos/altos.php';
        return $plugin === $self ? '' : $plugin;
    }

    /**
     * Merge what this request saw into the option. Only from trusted requests (an administrator, cron, WP-CLI),
     * and only when a name is new or the stored day is not today.
     */
    public static function flush(): void {
        if (!self::$seen) {
            return;
        }
        $trusted = (function_exists('wp_doing_cron') && wp_doing_cron())
            || (defined('WP_CLI') && WP_CLI)
            || (function_exists('current_user_can') && current_user_can('manage_options'));
        if (!$trusted) {
            self::$seen = [];
            return;
        }
        $stored = get_option(SAPM_Database::CONTENT_TYPES_OPTION, []);
        $stored = is_array($stored) ? $stored : [];
        $merged = self::merge($stored, self::$seen, gmdate('Y-m-d'));
        self::$seen = [];
        if ($merged !== $stored) {
            update_option(SAPM_Database::CONTENT_TYPES_OPTION, $merged, false);
        }
    }

    /**
     * Stored entries plus the names seen now (public for the unit test).
     *
     * @param array $stored plugin file => {post_types: string[], taxonomies: string[], seen: Y-m-d}
     * @param array $seen   plugin file => {post_types: name => true, taxonomies: name => true}
     */
    public static function merge(array $stored, array $seen, string $day): array {
        foreach ($seen as $plugin => $kinds) {
            $entry = isset($stored[$plugin]) && is_array($stored[$plugin]) ? $stored[$plugin] : [];
            foreach (['post_types', 'taxonomies'] as $kind) {
                $names = array_map('strval', (array) ($entry[$kind] ?? []));
                foreach (array_keys((array) ($kinds[$kind] ?? [])) as $name) {
                    if (!in_array((string) $name, $names, true) && count($names) < self::MAX_NAMES) {
                        $names[] = (string) $name;
                    }
                }
                $entry[$kind] = $names;
            }
            $entry['seen'] = $day;
            $stored[(string) $plugin] = $entry;
        }
        return $stored;
    }
}
