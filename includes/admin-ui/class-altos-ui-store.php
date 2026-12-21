<?php
/**
 * Safe save of sapm_* options from the ALTOS admin app.
 *
 * Optimistic lock: the page sends the version (hash) of the value it was rendered with; when the stored value
 * changed since then (another tab, WP-CLI, import) the save is rejected with HTTP 409 and nothing is written.
 * Diff apply: the page sends only the changed keys, the server applies them onto the current stored value,
 * the page sanitize callback cleans the result, the write is logged in the change log with source "ui".
 *
 * Changes are either an object of top-level keys ({"admin": true}, null removes the key) or a list of
 * operations [{"path": ["_global_admin", "woocommerce/woocommerce.php"], "value": "disabled"},
 * {"path": [...], "delete": true}].
 *
 * @package ALTOS
 */

if (!defined('ABSPATH')) {
    exit;
}

final class ALTOS_UI_Store {

    /** Seconds after which a save lock left by a fatal error is taken over. */
    private const LOCK_TTL = 30;

    /**
     * Run of a page action for the AI abilities (ALTOS_Abilities), null otherwise.
     * preview: nothing is written and no lock is taken, every write is recorded with the value before and after.
     * apply: the version of each option must be the one recorded by the preview (expect), the source and note
     * of the change log come from the run.
     *
     * @var array{mode:string,expect:array<string,string>,source:string,note:string,records:array}|null
     */
    private static $run = null;

    /**
     * Start a recorded run (see $run). End it with end_run(), also after an exception.
     *
     * @param string               $mode   preview or apply.
     * @param array<string,string> $expect Option => version the preview saw (apply only).
     */
    public static function begin_run(string $mode, array $expect = [], string $source = 'ai', string $note = ''): void {
        self::$run = [
            'mode'    => $mode === 'apply' ? 'apply' : 'preview',
            'expect'  => $expect,
            'source'  => $source,
            'note'    => $note,
            'records' => [],
        ];
    }

    /**
     * End the run and return its records: [['option', 'network', 'version', 'before', 'after'], ...].
     */
    public static function end_run(): array {
        $records = self::$run['records'] ?? [];
        self::$run = null;
        return $records;
    }

    /** Is a preview run (ALTOS_Abilities) in progress? Page code skips side effects of a save then. */
    public static function previewing(): bool {
        return self::$run !== null && self::$run['mode'] === 'preview';
    }

    /** Is a recorded run (preview or apply of the AI abilities) in progress? */
    public static function in_run(): bool {
        return self::$run !== null;
    }

    /**
     * @param mixed $before
     * @param mixed $after
     */
    private static function record(string $option, bool $network, $before, $after): void {
        self::$run['records'][] = [
            'option'  => $option,
            'network' => $network,
            'version' => self::version($before),
            'before'  => $before,
            'after'   => $after,
        ];
    }

    /** Change log source and note of a write during a run. */
    private static function run_args(array $args): array {
        if (self::$run !== null) {
            // A write of a special kind (undo, import) keeps its source, the note says it came from the run.
            if (!isset($args['source']) || $args['source'] === 'ui') {
                $args['source'] = self::$run['source'];
            }
            $note = trim(self::$run['note'] . ' ' . (string) ($args['note'] ?? ''));
            $args['note'] = $note;
        }
        return $args;
    }

    /** Internal options the app never saves or versions: secret keys, login list, schema and table versions, maps. */
    private const BLOCKED_OPTIONS = [
        'sapm_frontend_safe_key',
        'sapm_admin_safe_key',
        'sapm_frontend_admin_logins',
        'sapm_schema_version',
        'sapm_db_version',
        'sapm_dependency_map',
        'altos_change_log_db',
        'altos_admin_emergency',
        'altos_access_key',
        'sapm_backup_import',
    ];

    /** Patterns of internal options: migration state and backups, dependency map state, locks, table versions. */
    private const BLOCKED_PATTERNS = [
        '/^sapm_migration_/',
        '/^sapm_backup_/',
        '/^sapm_dependency_map_/',
        '/_lock(_|$)/',
        '/(^|_)(safe_key|token|tokens|secret|password|logins|emergency)(_|$)/',
        '/^altos_[a-z0-9_]*db_version$/',
    ];

    /**
     * May the app save (and show the version of) this option? Only sapm_* and altos_* options that are not secret
     * or internal.
     */
    public static function option_allowed(string $option): bool {
        if (!preg_match('/^(sapm|altos)_[a-z0-9_]+$/', $option)) {
            return false;
        }
        $blocked = self::BLOCKED_OPTIONS;
        if (class_exists('ALTOS_Change_Log', false) && defined('ALTOS_Change_Log::SECRET_OPTIONS')) {
            $blocked = array_merge($blocked, (array) constant('ALTOS_Change_Log::SECRET_OPTIONS'));
        }
        if (in_array($option, $blocked, true)) {
            return false;
        }
        foreach (self::BLOCKED_PATTERNS as $pattern) {
            if (preg_match($pattern, $option)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Version of a value: hash of its canonical form (scalars compared as strings, so a value read back from
     * the database has the same version as the value just written).
     *
     * @param mixed $value Option value.
     */
    public static function version($value): string {
        return md5(serialize(self::canonical($value))); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- hash input only, never unserialized.
    }

    /**
     * Version of the stored value of an option, "" for an option that is not allowed (see option_allowed()), so no
     * hash of a secret or internal value reaches a page.
     *
     * @param mixed $default Value used when the option does not exist.
     * @param bool  $network A network option of a multisite (get_site_option()).
     */
    public static function version_of(string $option, $default = [], bool $network = false): string {
        if (!self::option_allowed($option)) {
            return '';
        }
        return self::version(self::read($option, $default, $network));
    }

    /**
     * @param mixed $default
     * @return mixed
     */
    private static function read(string $option, $default, bool $network) {
        return $network ? get_site_option($option, $default) : get_option($option, $default);
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private static function canonical($value) {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $key => $item) {
                $out[(string) $key] = self::canonical($item);
            }
            return $out;
        }
        if (is_bool($value)) {
            return $value ? '1' : '';
        }
        if ($value === null) {
            return '';
        }
        if (is_scalar($value)) {
            return (string) $value;
        }
        return $value;
    }

    /**
     * Apply changes to an option and save it.
     *
     * Args:
     *   default    value when the option does not exist (default []), used for the version too
     *   keys       allowed top-level keys (default: any)
     *   max_depth  longest allowed path of an operation (default 4)
     *   scalar     true for a non-array option: changes are {"value": x} (default false)
     *   autoload   passed to update_option (default null, unchanged)
     *   note       change log note
     *   source     change log source (default ui; import passes import, the change log Undo passes undo)
     *   undo_of    id of the change log entry this write undoes (default 0)
     *   network    true for a network option of a multisite: read and written with get_site_option() and
     *              update_site_option(), the lock is a network option too (default false)
     *
     * @param string   $option   Option name, must start with sapm_ or altos_.
     * @param mixed    $changes  Decoded changes (see the class comment).
     * @param string   $version  Version the page was rendered with.
     * @param callable $sanitize function (mixed $merged, mixed $current, array $changes): mixed|WP_Error.
     * @param array    $args     See above.
     * @return array|WP_Error ['option', 'value', 'version', 'changed'] or an error with data status 400, 403, 409
     *                        (conflict, or another save of the option in progress) or 500 (the write failed).
     */
    public static function apply(string $option, $changes, string $version, callable $sanitize, array $args = []) {
        $args = array_merge([
            'default'   => [],
            'keys'      => null,
            'max_depth' => 4,
            'scalar'    => false,
            'autoload'  => null,
            'note'      => '',
            'source'    => 'ui',
            'undo_of'   => 0,
            'network'   => false,
        ], $args);
        $network = (bool) $args['network'];

        if (!preg_match('/^(sapm|altos)_[a-z0-9_]+$/', $option)) {
            return self::error('invalid_option', __('This setting cannot be saved here.', 'altos'), 400);
        }
        if (!self::option_allowed($option) || ($network && !(function_exists('is_multisite') && is_multisite()))) {
            return self::error('option_not_allowed', __('This setting cannot be saved here.', 'altos'), 403);
        }
        if (!is_array($changes) || !$changes) {
            return self::error('no_changes', __('Nothing to save.', 'altos'), 400);
        }
        if (self::previewing()) {
            return self::apply_locked($option, $changes, $version, $sanitize, $args);
        }

        // Short lock around read, check and write: two saves of the same option cannot both pass the version check.
        $lock = self::lock_name($option);
        if (!self::acquire_lock($lock, $network)) {
            return self::error(
                'busy',
                __('These settings are being saved somewhere else right now. Reload the page and try again.', 'altos'),
                409,
                ['version' => self::version(self::read($option, $args['default'], $network))]
            );
        }
        try {
            self::forget_cached($option, $network);
            return self::apply_locked($option, $changes, $version, $sanitize, $args);
        } finally {
            self::release_lock($lock, $network);
        }
    }

    /**
     * Run $callback while holding the save locks of the given options, the same locks apply() takes, for writes
     * that cannot go through apply() (a reset through other code, a revert to a value the page sanitizer refuses).
     * The callback checks the versions itself. Do not call apply() for one of these options inside the callback.
     *
     * @param string[] $options Option names.
     * @param bool     $network Network options of a multisite (locks in sitemeta, like apply() with network).
     * @return mixed|WP_Error Result of the callback, or HTTP 409 busy when another save holds one of the locks.
     */
    public static function with_locks(array $options, callable $callback, bool $network = false) {
        if (self::previewing()) {
            return $callback();
        }
        $held = [];
        try {
            foreach (array_values(array_unique(array_map('strval', $options))) as $option) {
                $lock = self::lock_name($option);
                if (!self::acquire_lock($lock, $network)) {
                    return self::error(
                        'busy',
                        __('These settings are being saved somewhere else right now. Reload the page and try again.', 'altos'),
                        409
                    );
                }
                $held[] = $lock;
                self::forget_cached((string) $option, $network);
            }
            return $callback();
        } finally {
            foreach ($held as $lock) {
                self::release_lock($lock, $network);
            }
        }
    }

    /**
     * Write a sanitized value under the change log context of $args (source, note, undo_of, network, autoload), for
     * callers of with_locks() that checked the versions themselves. Returns true, or HTTP 500 when the stored value
     * is not the intended one afterwards.
     *
     * @param mixed $value
     * @return true|WP_Error
     */
    public static function write(string $option, $value, array $args = []) {
        $args = self::run_args(array_merge(['default' => [], 'autoload' => null, 'note' => '', 'source' => 'ui', 'undo_of' => 0, 'network' => false], $args));
        $network = (bool) $args['network'];
        if (!self::option_allowed($option) || ($network && !(function_exists('is_multisite') && is_multisite()))) {
            return self::error('option_not_allowed', __('This setting cannot be saved here.', 'altos'), 403);
        }
        if (self::previewing()) {
            self::record($option, $network, self::read($option, $args['default'], $network), $value);
            return true;
        }
        if (class_exists('ALTOS_Change_Log')) {
            ALTOS_Change_Log::set_context((string) $args['source'], (string) $args['note'], (int) $args['undo_of']);
        }
        try {
            $written = $network ? update_site_option($option, $value) : update_option($option, $value, $args['autoload']);
        } finally {
            if (class_exists('ALTOS_Change_Log')) {
                ALTOS_Change_Log::clear_context();
            }
        }
        // update_option() returns false also for an unchanged value, so only a stored value that differs from the
        // intended one is a failure.
        if (!$written && self::version(self::read($option, $args['default'], $network)) !== self::version($value)) {
            return self::error('write_failed', __('The settings could not be saved. Try again.', 'altos'), 500);
        }
        return true;
    }

    private static function lock_name(string $option): string {
        return 'altos_ui_lock_' . substr($option, 0, 150);
    }

    /** @var array<string,string> Locks this request holds: name => value (start time and a random part). */
    private static $locks = [];

    private static function acquire_lock(string $lock, bool $network = false): bool {
        $value = time() . '-' . bin2hex(random_bytes(8)); // not ".": "1797808566.5e10..." reads as a huge number
        if (!self::take_lock($lock, $value, $network)) {
            return false;
        }
        self::$locks[$lock] = $value;
        return true;
    }

    /** Another request takes a lock over after LOCK_TTL seconds: then it is not ours to delete any more. */
    private static function release_lock(string $lock, bool $network): void {
        $value = self::$locks[$lock] ?? '';
        unset(self::$locks[$lock]);
        if ($network) {
            self::forget_cached($lock, true);
            if (get_site_option($lock) === $value) {
                delete_site_option($lock);
            }
            return;
        }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- see take_lock().
        $wpdb->query($wpdb->prepare("DELETE FROM `{$wpdb->options}` WHERE option_name = %s AND option_value = %s", $lock, $value));
    }

    private static function take_lock(string $lock, string $value, bool $network): bool {
        if ($network) {
            // sitemeta has no unique key on the option name and add_site_option() checks before it inserts: a short
            // MySQL lock makes that check and insert one step, so two saves at the same moment cannot both win.
            global $wpdb;
            $mutex = '';
            if (isset($wpdb) && is_object($wpdb) && method_exists($wpdb, 'get_var') && isset($wpdb->sitemeta)) {
                $mutex = 'altos_' . md5($wpdb->sitemeta . '|' . $lock . '|' . (function_exists('get_current_network_id') ? get_current_network_id() : 1));
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- a named lock, no table.
                if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 2)', $mutex)) !== '1') {
                    return false;
                }
            }
            try {
                self::forget_cached($lock, true);
                if (add_site_option($lock, $value)) {
                    return true;
                }
                $since = (int) get_site_option($lock, 0);
                if ($since > 0 && (time() - $since) < self::LOCK_TTL) {
                    return false;
                }
                delete_site_option($lock);
                return (bool) add_site_option($lock, $value);
            } finally {
                if ($mutex !== '') {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- a named lock, no table.
                    $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $mutex));
                }
            }
        }
        // Not add_option(): it overwrites a row that appeared since its lookup, so two saves could both win.
        global $wpdb;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the lock must be one step in the database.
        if ($wpdb->query($wpdb->prepare("INSERT IGNORE INTO `{$wpdb->options}` (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $lock, $value))) {
            return true;
        }
        $since = (string) $wpdb->get_var($wpdb->prepare("SELECT option_value FROM `{$wpdb->options}` WHERE option_name = %s", $lock));
        if ($since === '' || (time() - (int) $since) < self::LOCK_TTL) {
            return false;
        }
        // Lock left by a request that died: only one save takes it over.
        return (bool) $wpdb->query($wpdb->prepare("UPDATE `{$wpdb->options}` SET option_value = %s WHERE option_name = %s AND option_value = %s", $value, $lock, $since));
        // phpcs:enable
    }

    /**
     * The options cache of this request is older than the lock: without this, a save made meanwhile would pass the
     * version check unseen and be overwritten.
     */
    private static function forget_cached(string $option, bool $network): void {
        if (!function_exists('wp_cache_delete')) {
            return;
        }
        if ($network) {
            $id = get_current_network_id();
            wp_cache_delete("{$id}:{$option}", 'site-options');
            wp_cache_delete("{$id}:notoptions", 'site-options');
            return;
        }
        wp_cache_delete($option, 'options');
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');
    }

    /**
     * Body of apply() while the lock is held.
     *
     * @param mixed $changes
     * @return array|WP_Error
     */
    private static function apply_locked(string $option, $changes, string $version, callable $sanitize, array $args) {
        $network = !empty($args['network']);
        $current = self::read($option, $args['default'], $network);
        $current_version = self::version($current);
        if (self::$run !== null) {
            // A preview checks nothing (it records the version it saw); an apply needs exactly that version.
            $version = self::$run['mode'] === 'preview' ? $current_version : (string) (self::$run['expect'][$option] ?? '');
        }
        if (!hash_equals($current_version, $version)) {
            return self::error(
                'conflict',
                __('These settings were changed somewhere else in the meantime. Reload the page and make your changes again.', 'altos'),
                409,
                ['version' => $current_version]
            );
        }

        $merged = self::merge($current, $changes, $args);
        if (is_wp_error($merged)) {
            return $merged;
        }
        $clean = call_user_func($sanitize, $merged, $current, $changes);
        if (is_wp_error($clean)) {
            return $clean;
        }

        $changed = self::version($clean) !== $current_version;
        if ($changed) {
            $written = self::write($option, $clean, $args);
            if (is_wp_error($written)) {
                return $written;
            }
            if (self::$run !== null && self::$run['mode'] === 'apply') {
                // A second write of the same option in one action starts from this value.
                self::$run['expect'][$option] = self::version($clean);
            }
        }

        return [
            'option'  => $option,
            'value'   => $clean,
            'version' => self::version($clean),
            'changed' => $changed,
        ];
    }

    /**
     * Changes and version sent by altosUI.page.save(): POST fields "changes" (JSON) and "version".
     *
     * @return array{changes:mixed,version:string}|WP_Error
     */
    public static function request() {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- the nonce is checked by the AJAX dispatcher.
        $raw = isset($_POST['changes']) ? wp_unslash($_POST['changes']) : '';
        $version = isset($_POST['version']) ? (string) wp_unslash($_POST['version']) : '';
        // phpcs:enable
        $changes = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($changes)) {
            return self::error('bad_request', __('The request is not valid. Reload the page and try again.', 'altos'), 400);
        }
        if (!preg_match('/^[a-f0-9]{32}$/', $version)) {
            return self::error('bad_version', __('The page is out of date. Reload it and try again.', 'altos'), 400);
        }
        return ['changes' => $changes, 'version' => $version];
    }

    /**
     * Read the request and apply it: the usual body of a page save action.
     *
     * @return array|WP_Error
     */
    public static function save_request(string $option, callable $sanitize, array $args = []) {
        $req = self::request();
        if (is_wp_error($req)) {
            return $req;
        }
        return self::apply($option, $req['changes'], $req['version'], $sanitize, $args);
    }

    /**
     * @param mixed $current
     * @return mixed|WP_Error
     */
    private static function merge($current, array $changes, array $args) {
        if ($args['scalar']) {
            if (count($changes) !== 1 || !array_key_exists('value', $changes) || is_array($changes['value'])) {
                return self::error('bad_request', __('The request is not valid. Reload the page and try again.', 'altos'), 400);
            }
            return $changes['value'];
        }

        $value = is_array($current) ? $current : [];
        $ops = [];
        if (self::is_list($changes)) {
            foreach ($changes as $op) {
                if (!is_array($op) || !isset($op['path']) || !is_array($op['path']) || !$op['path']) {
                    return self::error('bad_request', __('The request is not valid. Reload the page and try again.', 'altos'), 400);
                }
                $delete = !empty($op['delete']);
                if (!$delete && !array_key_exists('value', $op)) {
                    return self::error('bad_request', __('The request is not valid. Reload the page and try again.', 'altos'), 400);
                }
                $ops[] = [array_values($op['path']), $delete, $delete ? null : $op['value']];
            }
        } else {
            foreach ($changes as $key => $item) {
                $ops[] = [[$key], $item === null, $item];
            }
        }

        foreach ($ops as $op) {
            list($path, $delete, $item) = $op;
            if (count($path) > (int) $args['max_depth']) {
                return self::error('bad_request', __('The request is not valid. Reload the page and try again.', 'altos'), 400);
            }
            foreach ($path as $segment) {
                if (!is_string($segment) && !is_int($segment)) {
                    return self::error('bad_request', __('The request is not valid. Reload the page and try again.', 'altos'), 400);
                }
            }
            if (is_array($args['keys']) && !in_array((string) $path[0], array_map('strval', $args['keys']), true)) {
                return self::error('unknown_key', __('This setting cannot be saved here.', 'altos'), 400);
            }
            $value = self::set_path($value, $path, $delete, $item);
        }
        return $value;
    }

    /**
     * @param mixed $item
     */
    private static function set_path(array $value, array $path, bool $delete, $item): array {
        $key = array_shift($path);
        if (!$path) {
            if ($delete) {
                unset($value[$key]);
            } else {
                $value[$key] = $item;
            }
            return $value;
        }
        if ($delete) {
            // Nothing to delete under a missing or scalar parent; a parent emptied by the delete goes too.
            if (!isset($value[$key]) || !is_array($value[$key])) {
                return $value;
            }
            $child = self::set_path($value[$key], $path, true, null);
            if ($child === [] && $value[$key] !== []) {
                unset($value[$key]);
            } else {
                $value[$key] = $child;
            }
            return $value;
        }
        $child = isset($value[$key]) && is_array($value[$key]) ? $value[$key] : [];
        $value[$key] = self::set_path($child, $path, false, $item);
        return $value;
    }

    private static function is_list(array $value): bool {
        return $value === [] || array_keys($value) === range(0, count($value) - 1);
    }

    private static function error(string $code, string $message, int $status, array $extra = []): WP_Error {
        return new WP_Error($code, $message, array_merge(['status' => $status], $extra));
    }
}
