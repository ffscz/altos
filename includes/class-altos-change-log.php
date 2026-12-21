<?php
/**
 * ALTOS change log: records every change of the rule and settings options.
 *
 * Changes are captured through the option hooks, so every write path is covered
 * (admin UI, AJAX, WP-CLI, import, cron). Callers add context with set_context().
 * Entries older than 90 days are removed by a daily cron job.
 *
 * @package ALTOS
 */

if (!defined('ABSPATH')) {
    exit;
}

class ALTOS_Change_Log {

    /** Table name without the WordPress prefix */
    public const TABLE = 'altos_change_log';

    /** Option holding the installed table schema version */
    public const DB_OPTION = 'altos_change_log_db';

    public const DB_VERSION = '2';

    public const CRON_HOOK = 'altos_change_log_cleanup';

    public const RETENTION_DAYS = 90;

    /** Stored JSON larger than this is replaced by a marker and cannot be undone */
    public const MAX_VALUE_BYTES = 1048576;

    /** Options with rules and settings that are logged */
    public const TRACKED_OPTIONS = [
        'sapm_plugin_rules',
        'sapm_mode',
        'sapm_admin_filtering',
        'sapm_request_type_rules',
        'sapm_conditional_rules',
        'sapm_frontend_rules',
        'sapm_frontend_settings',
        'sapm_frontend_asset_rules',
        'sapm_update_optimizer_config',
        'sapm_cascade_blocking_enabled',
        'sapm_perf_enabled',
        'sapm_perf_frontend_enabled',
        'sapm_request_type_sampling_enabled',
        'sapm_request_type_sampling_rate',
        'sapm_frontend_sampling_rate',
        'sapm_mu_consent',
        'sapm_logic_fixes',
        'sapm_protected_plugins',
        'altos_ui_features',
        'altos_dismissed_suggestions',
        'altos_network_rules',
        'altos_network_enforced',
    ];

    /**
     * Network options of a multisite (site options): logged in the change log of the main site, undone with
     * update_site_option() by a network administrator only.
     */
    public const NETWORK_OPTIONS = ['altos_network_rules', 'altos_network_enforced'];

    /** Secret options: never logged, and their values are redacted wherever they appear */
    public const SECRET_OPTIONS = [
        'sapm_frontend_safe_key',
        'sapm_admin_safe_key',
        'altos_access_key',
    ];

    /** Array keys whose values are always redacted */
    private const SECRET_FIELDS = ['safe_key', 'safe_token', 'token', 'secret', 'password'];

    public const SOURCES = ['ui', 'ajax', 'rest', 'cli', 'import', 'cron', 'undo', 'migration', 'system', 'network', 'ai'];

    private const REDACTED = '[redacted]';

    /** @var self|null */
    private static $instance = null;

    /** @var array{source:string,note:string,undo_of:int}|null */
    private static $context = null;

    /** @var array<string,array{exists:bool,value:mixed}> Values captured before delete_option */
    private $pending_deletes = [];

    public static function init(): self {
        if (self::$instance === null) {
            self::$instance = new self();
            self::$instance->register_hooks();
        }
        return self::$instance;
    }

    private function register_hooks(): void {
        foreach (self::TRACKED_OPTIONS as $option) {
            add_action('add_option_' . $option, [$this, 'on_add'], 10, 2);
            add_action('update_option_' . $option, [$this, 'on_update'], 10, 3);
            add_action('delete_option_' . $option, [$this, 'on_deleted'], 10, 1);
        }
        add_action('delete_option', [$this, 'before_delete'], 10, 1);
        if (function_exists('is_multisite') && is_multisite()) {
            foreach (self::NETWORK_OPTIONS as $option) {
                add_action('add_site_option_' . $option, [$this, 'on_network_add'], 10, 2);
                add_action('update_site_option_' . $option, [$this, 'on_network_update'], 10, 3);
                add_action('pre_delete_site_option_' . $option, [$this, 'before_network_delete'], 10, 1);
                add_action('delete_site_option_' . $option, [$this, 'on_network_deleted'], 10, 1);
            }
        }
        add_action(self::CRON_HOOK, [__CLASS__, 'cleanup']);

        if (is_admin() && !wp_doing_ajax()) {
            add_action('admin_init', [__CLASS__, 'maybe_install']);
        }
    }

    /* ------------------------------------------------------------------ context */

    /**
     * Sets the source of the next changes (one of SOURCES) until clear_context().
     */
    public static function set_context(string $source, string $note = '', int $undo_of = 0): void {
        self::$context = [
            'source'  => in_array($source, self::SOURCES, true) ? $source : 'system',
            'note'    => substr(sanitize_text_field($note), 0, 191),
            'undo_of' => max(0, $undo_of),
        ];
    }

    public static function clear_context(): void {
        self::$context = null;
    }

    private static function current_source(): string {
        if (self::$context !== null) {
            return self::$context['source'];
        }
        if (defined('WP_CLI') && WP_CLI) {
            return 'cli';
        }
        if (wp_doing_cron()) {
            return 'cron';
        }
        if (wp_doing_ajax()) {
            return 'ajax';
        }
        if (defined('REST_REQUEST') && REST_REQUEST) {
            return 'rest';
        }
        return 'ui';
    }

    /* -------------------------------------------------------------------- hooks */

    /** @param mixed $value */
    public function on_add($option, $value): void {
        $this->record((string) $option, 'add', false, null, true, $value);
    }

    /**
     * @param mixed $old_value
     * @param mixed $value
     */
    public function on_update($old_value, $value, $option = ''): void {
        $this->record((string) $option, 'update', true, $old_value, true, $value);
    }

    /** Captures the value before WordPress deletes a tracked option. */
    public function before_delete($option): void {
        $option = (string) $option;
        if (!in_array($option, self::TRACKED_OPTIONS, true)) {
            return;
        }
        $missing = new stdClass();
        $value = get_option($option, $missing);
        $this->pending_deletes[$option] = [
            'exists' => $value !== $missing,
            'value'  => $value === $missing ? null : $value,
        ];
    }

    public function on_deleted($option): void {
        $option = (string) $option;
        $before = $this->pending_deletes[$option] ?? ['exists' => true, 'value' => null];
        unset($this->pending_deletes[$option]);
        $this->record($option, 'delete', $before['exists'], $before['value'], false, null);
    }

    /* ------------------------------------------------------- network options */

    /** Is this a network option of a multisite (logged on the main site)? */
    public static function is_network_option(string $option): bool {
        return in_array($option, self::NETWORK_OPTIONS, true);
    }

    /** @param mixed $value */
    public function on_network_add($option, $value): void {
        $this->record_network((string) $option, 'add', false, null, true, $value);
    }

    /**
     * @param mixed $value
     * @param mixed $old_value
     */
    public function on_network_update($option, $value, $old_value): void {
        $this->record_network((string) $option, 'update', true, $old_value, true, $value);
    }

    public function before_network_delete($option): void {
        $option = (string) $option;
        $missing = new stdClass();
        $value = get_site_option($option, $missing);
        $this->pending_deletes['network:' . $option] = [
            'exists' => $value !== $missing,
            'value'  => $value === $missing ? null : $value,
        ];
    }

    public function on_network_deleted($option): void {
        $option = (string) $option;
        $before = $this->pending_deletes['network:' . $option] ?? ['exists' => true, 'value' => null];
        unset($this->pending_deletes['network:' . $option]);
        $this->record_network($option, 'delete', $before['exists'], $before['value'], false, null);
    }

    /**
     * A network option goes to the change log of the main site, whichever site the request runs on.
     *
     * @param mixed $old_value
     * @param mixed $new_value
     */
    private function record_network(string $option, string $action, bool $old_exists, $old_value, bool $new_exists, $new_value): void {
        $main = function_exists('get_main_site_id') ? (int) get_main_site_id() : 1;
        $switched = $main > 0 && (int) get_current_blog_id() !== $main;
        if ($switched) {
            switch_to_blog($main);
        }
        try {
            $this->record($option, $action, $old_exists, $old_value, $new_exists, $new_value);
        } finally {
            if ($switched) {
                restore_current_blog();
            }
        }
    }

    /* ------------------------------------------------------------------- record */

    /**
     * @param mixed $old_value
     * @param mixed $new_value
     */
    private function record(string $option, string $action, bool $old_exists, $old_value, bool $new_exists, $new_value): void {
        ALTOS_Presence::changed($option, $old_value, $new_value);
        if (!in_array($option, self::TRACKED_OPTIONS, true) || !self::has_table()) {
            return;
        }

        global $wpdb;
        $context = self::$context;

        $wpdb->insert(
            self::table(),
            [
                'created_at' => gmdate('Y-m-d H:i:s'),
                'option_name' => $option,
                'action' => $action,
                'source' => self::current_source(),
                'user_id' => function_exists('wp_get_current_user') ? (int) get_current_user_id() : 0, // pluggable.php not loaded yet in the MU phase
                'old_exists' => $old_exists ? 1 : 0,
                'old_value' => $old_exists ? self::encode($old_value) : null,
                'new_exists' => $new_exists ? 1 : 0,
                'new_value' => $new_exists ? self::encode($new_value) : null,
                'undo_of' => $context ? $context['undo_of'] : 0,
                'note' => $context ? $context['note'] : '',
            ],
            ['%s', '%s', '%s', '%s', '%d', '%d', '%s', '%d', '%s', '%d', '%s']
        );
    }

    /**
     * JSON of a redacted value; oversized values become a truncation marker.
     *
     * @param mixed $value
     */
    public static function encode($value): string {
        $json = wp_json_encode(self::redact($value, self::secret_values()));
        if (!is_string($json)) {
            $json = 'null';
        }
        if (strlen($json) > self::MAX_VALUE_BYTES) {
            return (string) wp_json_encode(['_altos_truncated' => true, 'bytes' => strlen($json)]);
        }
        return $json;
    }

    /**
     * @param mixed    $value
     * @param string[] $secrets
     * @return mixed
     */
    private static function redact($value, array $secrets) {
        if (is_object($value)) {
            $value = get_object_vars($value);
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $key => $item) {
                $out[$key] = (is_string($key) && in_array(strtolower($key), self::SECRET_FIELDS, true))
                    ? self::REDACTED
                    : self::redact($item, $secrets);
            }
            return $out;
        }
        if (is_string($value)) {
            foreach ($secrets as $secret) {
                if (strpos($value, $secret) !== false) {
                    return self::REDACTED;
                }
            }
        }
        return $value;
    }

    /** @return string[] Current values of the secret options (8+ characters) */
    private static function secret_values(): array {
        $values = [];
        foreach (self::SECRET_OPTIONS as $option) {
            $value = get_option($option, '');
            if (is_string($value) && strlen($value) >= 8) {
                $values[] = $value;
            }
        }
        return $values;
    }

    /* --------------------------------------------------------------------- read */

    /**
     * Paged list of entries, newest first.
     *
     * @param array $args page, per_page (max 100), option_name, source, user_id, since, until (Y-m-d H:i:s UTC)
     * @return array{items:array,total:int,page:int,pages:int}
     */
    public static function query(array $args = []): array {
        global $wpdb;

        $page = max(1, (int) ($args['page'] ?? 1));
        $per_page = min(100, max(1, (int) ($args['per_page'] ?? 20)));

        $where = ['1=1'];
        $params = [];
        if (!empty($args['option_name']) && in_array($args['option_name'], self::TRACKED_OPTIONS, true)) {
            $where[] = 'option_name = %s';
            $params[] = $args['option_name'];
        }
        if (!empty($args['source']) && in_array($args['source'], self::SOURCES, true)) {
            $where[] = 'source = %s';
            $params[] = $args['source'];
        }
        if (!empty($args['user_id'])) {
            $where[] = 'user_id = %d';
            $params[] = (int) $args['user_id'];
        }
        foreach (['since' => '>=', 'until' => '<='] as $key => $op) {
            if (!empty($args[$key]) && preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}:\d{2})?$/', (string) $args[$key])) {
                $where[] = "created_at $op %s";
                $params[] = (string) $args[$key];
            }
        }

        // Network rules are logged on the main site, but its administrator may be no network administrator.
        if (function_exists('is_multisite') && is_multisite() && !(defined('WP_CLI') && WP_CLI) && !current_user_can('manage_network_plugins')) {
            $where[] = 'option_name NOT IN (' . implode(', ', array_fill(0, count(self::NETWORK_OPTIONS), '%s')) . ')';
            $params = array_merge($params, self::NETWORK_OPTIONS);
        }

        $table = self::table();
        $where_sql = implode(' AND ', $where);

        // Table name from the prefix (no %i before WP 6.2), WHERE from fixed fragments with placeholders only.
        $count_sql = "SELECT COUNT(*) FROM $table WHERE $where_sql";
        $total = (int) $wpdb->get_var($params ? $wpdb->prepare($count_sql, $params) : $count_sql); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

        $list_sql = "SELECT * FROM $table WHERE $where_sql ORDER BY id DESC LIMIT %d OFFSET %d";
        $items = $wpdb->get_results(
            $wpdb->prepare($list_sql, array_merge($params, [$per_page, ($page - 1) * $per_page])), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            ARRAY_A
        );

        return [
            'items' => array_map([__CLASS__, 'format_row'], is_array($items) ? $items : []),
            'total' => $total,
            'page' => $page,
            'pages' => (int) ceil($total / $per_page),
        ];
    }

    public static function get_entry(int $id): ?array {
        global $wpdb;
        $table = self::table();
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id = %d", $id), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from the prefix.
        return is_array($row) ? self::format_row($row) : null;
    }

    private static function format_row(array $row): array {
        $row['id'] = (int) $row['id'];
        $row['user_id'] = (int) $row['user_id'];
        $row['undo_of'] = (int) $row['undo_of'];
        $row['old_exists'] = (bool) $row['old_exists'];
        $row['new_exists'] = (bool) $row['new_exists'];
        $row['old_value'] = $row['old_exists'] ? json_decode((string) $row['old_value'], true) : null;
        $row['new_value'] = $row['new_exists'] ? json_decode((string) $row['new_value'], true) : null;
        $row['can_undo'] = self::can_restore($row);
        return $row;
    }

    private static function can_restore(array $row): bool {
        if (!in_array($row['option_name'], self::TRACKED_OPTIONS, true)) {
            return false;
        }
        return !($row['old_exists'] && self::is_unrestorable($row['old_value']));
    }

    /** @param mixed $value decoded value */
    private static function is_unrestorable($value): bool {
        if (is_array($value) && !empty($value['_altos_truncated'])) {
            return true;
        }
        // A redacted secret would overwrite the real value with the placeholder.
        if (!is_array($value)) {
            return $value === self::REDACTED;
        }
        $found = false;
        array_walk_recursive($value, static function ($item) use (&$found) {
            if ($item === self::REDACTED) {
                $found = true;
            }
        });
        return $found;
    }

    /* --------------------------------------------------------------------- undo */

    /**
     * Restores the value an entry replaced. The restore is logged as a new "undo" entry.
     *
     * @return true|WP_Error
     */
    public static function undo(int $id) {
        if (!(defined('WP_CLI') && WP_CLI) && !current_user_can('manage_options')) {
            return new WP_Error('altos_forbidden', __('You are not allowed to undo changes.', 'altos'));
        }
        $entry = self::get_entry($id);
        if ($entry === null) {
            return new WP_Error('altos_not_found', __('Change log entry not found.', 'altos'));
        }
        if (!$entry['can_undo']) {
            return new WP_Error('altos_cannot_undo', __('This change cannot be undone.', 'altos'));
        }
        $network = self::is_network_option((string) $entry['option_name']);
        if ($network && (!function_exists('is_multisite') || !is_multisite() || (!(defined('WP_CLI') && WP_CLI) && !current_user_can('manage_network_plugins')))) {
            return new WP_Error('altos_forbidden', __('Only a network administrator can undo a change of the network rules.', 'altos'));
        }

        // Undo only what this entry changed: later changes of other keys stay. When a key it changed was
        // changed again since, refuse (undo the later change first) instead of overwriting it.
        $name = (string) $entry['option_name'];
        $missing = new stdClass();
        $current = $network ? get_site_option($name, $missing) : get_option($name, $missing);
        $cur_exists = $current !== $missing;
        $cur_norm = $cur_exists ? json_decode(self::encode($current), true) : null;
        $restore = null;
        // A truncated value can not be compared: only "nothing there" matches it.
        $new_cut = $entry['new_exists'] && self::is_unrestorable($entry['new_value']);
        if ($cur_exists === $entry['new_exists'] && (!$cur_exists || (!$new_cut && $cur_norm === $entry['new_value']))) {
            $restore = $entry['old_exists'] ? ['value' => $entry['old_value']] : [];
        } elseif (!$new_cut && $cur_exists && $entry['old_exists'] && $entry['new_exists'] && is_array($current)
            && is_array($entry['old_value']) && is_array($entry['new_value']) && is_array($cur_norm)) {
            $conflict = false;
            $merged = self::inverse($entry['old_value'], $entry['new_value'], $cur_norm, $current, $conflict);
            if (!$conflict) {
                $restore = ['value' => $merged];
            }
        }
        if ($restore === null) {
            return new WP_Error('altos_undo_conflict', __('This setting changed again after this change. Undo the later changes first.', 'altos'));
        }

        self::init();
        $previous = self::$context;
        self::set_context('undo', '', $id);
        try {
            if ($network) {
                if ($restore) {
                    update_site_option($name, $restore['value']);
                } else {
                    delete_site_option($name);
                }
            } elseif ($restore) {
                update_option($name, $restore['value']);
            } else {
                delete_option($name);
            }
        } finally {
            self::$context = $previous;
        }
        return true;
    }

    /**
     * Current value with one change reverted: keys the change set back to their old value, plugin lists
     * (lists of strings) as sets, so later additions stay. $conflict when a reverted key changed again since.
     *
     * @param array $old  value before the change (decoded log)
     * @param array $new  value after the change (decoded log)
     * @param array $norm current value as the log stores it
     * @param array $cur  current value
     */
    private static function inverse(array $old, array $new, array $norm, array $cur, bool &$conflict): array {
        $is_set = static function ($v): bool {
            if (!is_array($v) || ($v !== [] && array_keys($v) !== range(0, count($v) - 1))) {
                return false;
            }
            foreach ($v as $item) {
                if (!is_string($item)) {
                    return false;
                }
            }
            return true;
        };
        foreach (array_unique(array_merge(array_keys($old), array_keys($new))) as $key) {
            $o_has = array_key_exists($key, $old);
            $n_has = array_key_exists($key, $new);
            if ($o_has && $n_has && $old[$key] === $new[$key]) {
                continue;
            }
            $c_has = array_key_exists($key, $norm);
            if ($c_has && $n_has && $norm[$key] === $new[$key]) {
                // Unchanged since: back to exactly the old value (keeps the order of a list).
                if ($o_has) {
                    $cur[$key] = $old[$key];
                } else {
                    unset($cur[$key]);
                }
                continue;
            }
            if ($o_has && $n_has && $c_has && $is_set($old[$key]) && $is_set($new[$key]) && $is_set($norm[$key])) {
                $now = $c_has && is_array($cur[$key] ?? null) ? array_values($cur[$key]) : [];
                $now = array_values(array_diff($now, array_diff($new[$key], $old[$key])));
                $cur[$key] = array_values(array_unique(array_merge($now, array_diff($old[$key], $new[$key]))));
                continue;
            }
            if ($o_has && $n_has && is_array($old[$key]) && is_array($new[$key]) && $c_has && is_array($norm[$key]) && is_array($cur[$key] ?? null)) {
                $cur[$key] = self::inverse($old[$key], $new[$key], $norm[$key], $cur[$key], $conflict);
                continue;
            }
            if ($c_has !== $n_has || ($c_has && $norm[$key] !== $new[$key])) {
                $conflict = true;
                return $cur;
            }
            if ($o_has) {
                $cur[$key] = $old[$key];
            } else {
                unset($cur[$key]);
            }
        }
        return $cur;
    }

    /* ---------------------------------------------------------- install, cleanup */

    public static function table(): string {
        global $wpdb;
        return $wpdb->prefix . self::TABLE;
    }

    /** The table is at the current schema version (maybe_install() upgrades it on the next admin page). */
    public static function is_installed(): bool {
        return get_option(self::DB_OPTION) === self::DB_VERSION;
    }

    /**
     * The table exists in any schema version. An older one only lacks indexes, so recording, the page and the
     * cleanup keep working on every request type until the upgrade (also WP-CLI, REST, cron and sub-sites).
     */
    public static function has_table(): bool {
        $version = get_option(self::DB_OPTION);
        return is_string($version) && $version !== '';
    }

    public static function maybe_install(): void {
        if (!self::is_installed()) {
            self::install();
        }
    }

    public static function install(): void {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $table = self::table();
        $charset = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE $table (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  created_at datetime NOT NULL,
  option_name varchar(191) NOT NULL,
  action varchar(10) NOT NULL,
  source varchar(20) NOT NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  old_exists tinyint(1) NOT NULL DEFAULT 0,
  old_value longtext NULL,
  new_exists tinyint(1) NOT NULL DEFAULT 0,
  new_value longtext NULL,
  undo_of bigint(20) unsigned NOT NULL DEFAULT 0,
  note varchar(191) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  KEY created_at (created_at),
  KEY option_name (option_name),
  KEY source_undo (source,undo_of),
  KEY user_id (user_id)
) $charset;");

        update_option(self::DB_OPTION, self::DB_VERSION, true);
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK);
        }
    }

    /** Deletes entries older than RETENTION_DAYS in batches. */
    public static function cleanup(): int {
        global $wpdb;
        if (!self::has_table()) {
            return 0;
        }
        $table = self::table();
        $cutoff = gmdate('Y-m-d H:i:s', time() - self::RETENTION_DAYS * DAY_IN_SECONDS);
        $deleted = 0;
        do {
            $n = (int) $wpdb->query($wpdb->prepare("DELETE FROM $table WHERE created_at < %s LIMIT 5000", $cutoff)); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from the prefix.
            $deleted += $n;
        } while ($n === 5000);
        return $deleted;
    }

    /** Called from uninstall.php. */
    public static function uninstall(): void {
        global $wpdb;
        $table = self::table();
        $wpdb->query("DROP TABLE IF EXISTS $table"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from the prefix.
        delete_option(self::DB_OPTION);
        wp_clear_scheduled_hook(self::CRON_HOOK);
    }
}

