<?php
/**
 * Measured requests: the daily aggregate (altos_perf_daily) and the raw request log (altos_perf_req).
 *
 * Aggregate: one row per day, request type, screen, plugin and rules hash. A sampled request
 * is written with a single INSERT ... ON DUPLICATE KEY UPDATE (one row for the whole
 * request with plugin_file = '', plus one row per loaded plugin). Timings are kept as
 * sums and a fixed histogram, so averages and p50/p90 are computed on read. A plugin row holds
 * the plugin's cost (sum_ms = file load + work in hooks, both also kept apart); the request row
 * holds the wall time of the request in sum_ms and the time of all plugins in sum_incl_ms + sum_hook_ms.
 *
 * Request log: one row per sampled request (wall time, plugin time, the set of loaded plugins),
 * so the Overview can show the exact median per screen for the plugins that load there now.
 * At most REQ_CAP rows per screen and set of plugins, REQ_DAYS days.
 *
 * @package SmartAdminPluginManager
 */

if (!defined('ABSPATH')) {
    exit;
}

class SAPM_Perf_Store {

    public const TABLE = 'altos_perf_daily';
    public const SCHEMA_VERSION = '3';
    public const SCHEMA_OPTION = 'altos_perf_db_version';

    /** Plugin file of the row that holds the whole request. */
    public const REQUEST_ROW = '';

    public const REQ_TABLE = 'altos_perf_req';

    /** Rows kept per screen and set of loaded plugins in the request log, and their age limit. */
    public const REQ_CAP = 200;
    public const REQ_DAYS = 30;

    /**
     * Default sample rate for admins: 1 of N requests. A sampled request is profiled (every plugin callback is
     * timed), which makes it about 10 % slower, so few requests are sampled; auto mode samples more (TARGET).
     */
    public const DEFAULT_RATE = 20;

    /** Autoloaded list of "type|screen" keys that reached the auto mode target, read at the MU loader. */
    public const FULL_OPTION = 'altos_perf_full';

    /** Auto mode samples every request until a screen has this many samples. */
    public const DEFAULT_TARGET = 20;

    public const RETENTION_DAYS = 90;

    /**
     * Request type of the late load cost of deferred plugins (SAPM_Core::store_defer_aggregate()). Stored without
     * a request row, so reports that list request types by their request rows never show it.
     */
    public const DEFER_TYPE = 'defer';

    /** Default window of the sample counts shown in the admin pages (a page with its own range selector differs). */
    public const WINDOW_DAYS = 30;

    /** Histogram upper edges in ms; bucket i holds values below EDGES[i], the last one the rest. */
    public const EDGES = [1, 2, 5, 10, 25, 50, 100, 150, 250, 400, 600, 1000, 1500, 2500, 4000];

    /**
     * Rows of the conditional rule match counter (N16): request_type CONDITION_TYPE, screen_key CONDITION_SCREEN,
     * plugin_file = rule id (SAPM_Core::condition_rule_id()), n = sampled requests in which the rule matched.
     * They have no request row (plugin_file ''), so the request type never shows up as a type with data.
     */
    public const CONDITION_TYPE = 'condition';
    public const CONDITION_SCREEN = 'matches';

    /** @var callable|null Random source for tests: fn(int $max): int in 1..max. */
    public static $rng = null;

    public static function table(): string {
        global $wpdb;
        return $wpdb->prefix . self::TABLE;
    }

    public static function req_table(): string {
        global $wpdb;
        return $wpdb->prefix . self::REQ_TABLE;
    }

    public static function bucket_count(): int {
        return count(self::EDGES) + 1;
    }

    // ---------------------------------------------------------------------
    // Schema
    // ---------------------------------------------------------------------

    public static function maybe_install(): void {
        if (get_option(self::SCHEMA_OPTION) !== self::SCHEMA_VERSION) {
            self::install();
        }
    }

    public static function install(): void {
        global $wpdb;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $old = (string) get_option(self::SCHEMA_OPTION, '');
        dbDelta(self::schema_sql($wpdb->get_charset_collate()));
        dbDelta(self::req_schema_sql($wpdb->get_charset_collate()));
        if ($old !== '' && version_compare($old, '3', '<')) {
            // Versions 1 and 2 (2.0 development, never released) stored other times or histogram edges: their rows
            // can not be mixed with profiled ones, so they are emptied.
            $wpdb->query('TRUNCATE TABLE ' . self::table()); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        }
        // Kept as an autoloaded empty list, never deleted: a missing option costs a query on every admin request.
        update_option(self::FULL_OPTION, $old !== '' && version_compare($old, '3', '<') ? [] : self::full_list(), true);
        // Autoloaded: maybe_install() reads it on every admin request and record() on every sample.
        update_option(self::SCHEMA_OPTION, self::SCHEMA_VERSION, true);
    }

    /**
     * dbDelta() needs plain CREATE TABLE and two spaces after PRIMARY KEY.
     * The unique row identity is key_hash = md5(day|request_type|screen_key|plugin_file|rules_hash),
     * so every index stays under 767 bytes (older MySQL/MariaDB with COMPACT rows).
     */
    public static function schema_sql(string $charset_collate = ''): string {
        $table = self::table();
        $hist  = '';
        for ($i = 0; $i < self::bucket_count(); $i++) {
            $hist .= "            h{$i} INT UNSIGNED NOT NULL DEFAULT 0,\n";
        }

        return "CREATE TABLE {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            key_hash CHAR(32) NOT NULL,
            day DATE NOT NULL,
            request_type VARCHAR(20) NOT NULL,
            screen_key VARCHAR(150) NOT NULL,
            plugin_file VARCHAR(190) NOT NULL DEFAULT '',
            rules_hash CHAR(8) NOT NULL DEFAULT '',
            n INT UNSIGNED NOT NULL DEFAULT 0,
            sum_ms DECIMAL(16,3) NOT NULL DEFAULT 0,
            max_ms DECIMAL(12,3) NOT NULL DEFAULT 0,
            sum_incl_ms DECIMAL(16,3) NOT NULL DEFAULT 0,
            sum_hook_ms DECIMAL(16,3) NOT NULL DEFAULT 0,
            sum_calls BIGINT UNSIGNED NOT NULL DEFAULT 0,
            sum_overhead_ms DECIMAL(16,3) NOT NULL DEFAULT 0,
            sum_queries BIGINT UNSIGNED NOT NULL DEFAULT 0,
            sum_mem_kb BIGINT UNSIGNED NOT NULL DEFAULT 0,
{$hist}            PRIMARY KEY  (id),
            UNIQUE KEY uniq_key (key_hash),
            KEY idx_screen (request_type, screen_key(100), day),
            KEY idx_plugin (request_type, plugin_file(150), day),
            KEY idx_day (day)
        ) {$charset_collate};";
    }

    /**
     * Request log. load_hash = first 8 characters of md5 of the sorted loaded plugin files, so a screen is
     * compared only with requests that loaded the same plugins. ts is UTC.
     */
    public static function req_schema_sql(string $charset_collate = ''): string {
        $table = self::req_table();
        return "CREATE TABLE {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            ts DATETIME NOT NULL,
            request_type VARCHAR(20) NOT NULL,
            screen_key VARCHAR(150) NOT NULL,
            load_hash CHAR(8) NOT NULL DEFAULT '',
            rules_hash CHAR(8) NOT NULL DEFAULT '',
            cold TINYINT UNSIGNED NOT NULL DEFAULT 0,
            wall_ms DECIMAL(10,3) NOT NULL DEFAULT 0,
            plugins_ms DECIMAL(10,3) NOT NULL DEFAULT 0,
            hooks_ms DECIMAL(10,3) NOT NULL DEFAULT 0,
            overhead_ms DECIMAL(10,3) NOT NULL DEFAULT 0,
            queries INT UNSIGNED NOT NULL DEFAULT 0,
            mem_kb INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY idx_screen_ts (request_type, screen_key(100), ts),
            KEY idx_ts (ts)
        ) {$charset_collate};";
    }

    public static function drop_table(string $prefix = ''): void {
        global $wpdb;
        $prefix = $prefix !== '' ? $prefix : $wpdb->prefix;
        foreach ([self::TABLE, self::REQ_TABLE] as $name) {
            $table = preg_replace('/[^A-Za-z0-9_]/', '', $prefix . $name);
            $wpdb->query("DROP TABLE IF EXISTS `{$table}`"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        }
        delete_option(self::SCHEMA_OPTION);
        delete_option(self::FULL_OPTION);
    }

    /** Tools > Delete measurements: empty both tables and start auto mode over. */
    public static function clear_data(): bool {
        global $wpdb;
        $ok = true;
        foreach ([self::table(), self::req_table()] as $table) {
            $ok = $wpdb->query('TRUNCATE TABLE ' . $table) !== false && $ok; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        }
        update_option(self::FULL_OPTION, [], true);
        return $ok;
    }

    /** Retention runs on the existing daily cron. */
    public static function register_hooks(): void {
        add_action('sapm_daily_cleanup', [__CLASS__, 'cleanup']);
        add_action('update_option_sapm_frontend_settings', [__CLASS__, 'frontend_source_changed'], 10, 2);
        // update_option() on a missing option calls add_option(): the first save of the Frontend settings.
        add_action('add_option_sapm_frontend_settings', [__CLASS__, 'frontend_settings_added'], 10, 2);
        // Undo of the first save, a backup restore: the option is deleted (fires before the delete).
        add_action('delete_option', [__CLASS__, 'frontend_settings_deleted']);
    }

    /** @param string $option */
    public static function frontend_settings_deleted($option): void {
        if ($option === 'sapm_frontend_settings') {
            self::frontend_source_changed(get_option('sapm_frontend_settings', []), []);
        }
    }

    /**
     * @param string $option
     * @param mixed  $value
     */
    public static function frontend_settings_added($option, $value): void {
        self::frontend_source_changed([], $value);
    }

    /**
     * Frontend Performance sampling switched: the frontend numbers change source (visitors or the administrator's
     * own views, which usually load every plugin), so the old frontend samples are removed instead of mixed in.
     *
     * @param mixed $old_value
     * @param mixed $value
     */
    public static function frontend_source_changed($old_value, $value): void {
        $was = is_array($old_value) && !empty($old_value['sampling_enabled']);
        $now = is_array($value) && !empty($value['sampling_enabled']);
        if ($was !== $now) {
            self::clear_type('frontend');
        }
    }

    /** Remove every sample of one request type (daily rows and request log). */
    public static function clear_type(string $request_type): bool {
        global $wpdb;
        if (get_option(self::SCHEMA_OPTION) !== self::SCHEMA_VERSION) {
            return false; // tables not installed (yet): nothing stored
        }
        $ok = true;
        foreach ([self::table(), self::req_table()] as $table) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table name.
            $ok = $wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE request_type = %s", $request_type)) !== false && $ok;
        }
        $full = get_option(self::FULL_OPTION, []);
        if (is_array($full)) {
            $prefix = $request_type . '|';
            foreach (array_keys($full) as $key) {
                if (strpos((string) $key, $prefix) === 0) {
                    unset($full[$key]);
                }
            }
            update_option(self::FULL_OPTION, $full, true);
        }
        return $ok;
    }

    // ---------------------------------------------------------------------
    // Sampling decision
    // ---------------------------------------------------------------------

    /**
     * Should this request be measured?
     *
     * Only verified administrators are sampled. Normal rate is 1:N (filter
     * altos_perf_sample_rate, default 20). In auto mode every request is sampled
     * until the screen reaches the target count (filter altos_perf_sample_target),
     * then the normal rate applies.
     */
    public static function should_sample(string $request_type, string $screen_key, bool $is_admin_user, bool $auto_mode = false): bool {
        if (!$is_admin_user || $screen_key === '') {
            return false;
        }

        if ($auto_mode && !self::is_full($request_type, $screen_key)) {
            return true;
        }

        return self::sample_rate_hit($request_type, $screen_key);
    }

    /** 1 in altos_perf_sample_rate. */
    public static function sample_rate_hit(string $request_type, string $screen_key = ''): bool {
        $rate = self::sample_rate($request_type, $screen_key);
        return $rate === 1 || self::rand($rate) === 1;
    }

    public static function sample_rate(string $request_type, string $screen_key = ''): int {
        return max(1, (int) apply_filters('altos_perf_sample_rate', self::DEFAULT_RATE, $request_type, $screen_key));
    }

    public static function sample_target(string $request_type, string $screen_key = ''): int {
        return max(0, (int) apply_filters('altos_perf_sample_target', self::DEFAULT_TARGET, $request_type, $screen_key));
    }

    /**
     * Has this screen reached the auto mode target? Read from an autoloaded option, so the decision at the MU
     * loader costs no query, also for a request with a forged login cookie.
     */
    public static function is_full(string $request_type, string $screen_key): bool {
        if (self::sample_target($request_type, $screen_key) === 0) {
            return true;
        }
        $full = function_exists('get_option') ? get_option(self::FULL_OPTION, []) : [];
        return is_array($full) && isset($full[$request_type . '|' . $screen_key]);
    }

    private static function full_list(): array {
        $full = get_option(self::FULL_OPTION, []);
        return is_array($full) ? $full : [];
    }

    /** After a stored sample: mark the screen full once it has the target number of samples. */
    private static function update_full(string $request_type, string $screen_key): void {
        $target = self::sample_target($request_type, $screen_key);
        if ($target === 0 || self::is_full($request_type, $screen_key) || self::sample_count($request_type, $screen_key) < $target) {
            return;
        }
        $full = get_option(self::FULL_OPTION, []);
        $full = is_array($full) ? $full : [];
        $full[$request_type . '|' . $screen_key] = 1;
        if (count($full) > 500) {
            $full = array_slice($full, -500, null, true);
        }
        update_option(self::FULL_OPTION, $full, true);
    }

    /**
     * Samples of a screen within the retention window, cached in a transient
     * and bumped on every record(), so the auto check costs no query normally.
     */
    public static function sample_count(string $request_type, string $screen_key): int {
        if (get_option(self::SCHEMA_OPTION) !== self::SCHEMA_VERSION) {
            return 0; // table not installed yet, as in record()
        }
        $key    = self::count_key($request_type, $screen_key);
        $cached = get_transient($key);
        if ($cached !== false) {
            return (int) $cached;
        }

        global $wpdb;
        $table = self::table();
        $count = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COALESCE(SUM(n), 0) FROM {$table} WHERE request_type = %s AND screen_key = %s AND plugin_file = %s AND day >= %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $request_type,
            $screen_key,
            self::REQUEST_ROW,
            self::day_offset(self::RETENTION_DAYS)
        ));
        set_transient($key, $count, HOUR_IN_SECONDS);
        return $count;
    }

    private static function count_key(string $request_type, string $screen_key): string {
        return 'sapm_perf_cnt_' . md5($request_type . '|' . $screen_key);
    }

    private static function rand(int $max): int {
        if (is_callable(self::$rng)) {
            return (int) call_user_func(self::$rng, $max);
        }
        return function_exists('wp_rand') ? wp_rand(1, $max) : mt_rand(1, $max); // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_mt_rand -- the MU loader samples before pluggable.php defines wp_rand().
    }

    // ---------------------------------------------------------------------
    // Write
    // ---------------------------------------------------------------------

    /**
     * Store one sampled request.
     *
     * @param array $sample {
     *   request_type: string, screen_key: string, rules_hash?: string,
     *   total_ms: float (wall time), queries: int, memory_kb?: int,
     *   plugins_ms?: float, hooks_ms?: float, overhead_ms?: float, load_hash?: string, cold?: bool, log?: bool,
     *   aggregate_only?: bool (daily rows only: no request log, no sample count, no auto mode option),
     *   plugins?: array<string, array{ms: float, incl_ms?: float, hook_ms?: float, calls?: int, queries?: int}>
     * }
     */
    public static function record(array $sample): bool {
        global $wpdb;

        if (get_option(self::SCHEMA_OPTION) !== self::SCHEMA_VERSION) {
            return false; // table not installed yet (first admin page load creates it)
        }

        $type   = substr(sanitize_key((string) ($sample['request_type'] ?? '')), 0, 20);
        $screen = substr((string) ($sample['screen_key'] ?? ''), 0, 150);
        if ($type === '' || $screen === '') {
            return false;
        }
        $hash = substr(preg_replace('/[^a-f0-9]/', '', strtolower((string) ($sample['rules_hash'] ?? ''))), 0, 8);
        $day  = self::day_offset(0);

        $rows   = [];
        if ($type !== self::DEFER_TYPE) {
            $rows[] = [
                $type, $screen, self::REQUEST_ROW, $hash, (float) ($sample['total_ms'] ?? 0), (int) ($sample['queries'] ?? 0), (int) ($sample['memory_kb'] ?? 0),
                // file load and hooks of all plugins, so plugin time = sum_incl_ms + sum_hook_ms as in a plugin row
                max(0.0, (float) ($sample['plugins_ms'] ?? 0) - (float) ($sample['hooks_ms'] ?? 0)), (float) ($sample['hooks_ms'] ?? 0), 0, (float) ($sample['overhead_ms'] ?? 0),
            ];
        }
        foreach ((array) ($sample['plugins'] ?? []) as $file => $data) {
            $file = substr((string) $file, 0, 190);
            if ($file === '') {
                continue;
            }
            $ms      = is_array($data) ? (float) ($data['ms'] ?? 0) : (float) $data;
            $queries = is_array($data) ? (int) ($data['queries'] ?? 0) : 0;
            $incl    = is_array($data) && isset($data['incl_ms']) ? (float) $data['incl_ms'] : $ms;
            $hook    = is_array($data) ? (float) ($data['hook_ms'] ?? 0) : 0.0;
            $calls   = is_array($data) ? (int) ($data['calls'] ?? 0) : 0;
            $rows[]  = [$type, $screen, $file, $hash, $ms, $queries, 0, $incl, $hook, $calls, 0.0];
        }
        // Conditional rules that matched in this request: same INSERT, no extra write (N16).
        $rows = array_merge($rows, self::condition_rows((array) ($sample['conditions'] ?? [])));

        $ok = self::insert_rows($day, $rows);

        // A visitor's sample: the daily rows only. No option or transient is written from anonymous traffic (the
        // auto mode counts are for admin screens).
        if ($ok && $type !== self::DEFER_TYPE && empty($sample['aggregate_only'])) {
            $key    = self::count_key($type, $screen);
            $cached = get_transient($key);
            if ($cached !== false) {
                set_transient($key, (int) $cached + 1, HOUR_IN_SECONDS);
            }
            if (!empty($sample['log'])) {
                self::log_request($type, $screen, $hash, $sample);
            }
            self::update_full($type, $screen);
        }
        return $ok;
    }

    /** One row of the request log. */
    private static function log_request(string $type, string $screen, string $hash, array $sample): void {
        global $wpdb;
        $load_hash = substr(preg_replace('/[^a-f0-9]/', '', strtolower((string) ($sample['load_hash'] ?? ''))), 0, 8);
        $wpdb->insert(self::req_table(), [
            'ts'           => gmdate('Y-m-d H:i:s'),
            'request_type' => $type,
            'screen_key'   => $screen,
            'load_hash'    => $load_hash,
            'rules_hash'   => $hash,
            'cold'         => empty($sample['cold']) ? 0 : 1,
            'wall_ms'      => round(max(0.0, (float) ($sample['total_ms'] ?? 0)), 3),
            'plugins_ms'   => round(max(0.0, (float) ($sample['plugins_ms'] ?? 0)), 3),
            'hooks_ms'     => round(max(0.0, (float) ($sample['hooks_ms'] ?? 0)), 3),
            'overhead_ms'  => round(max(0.0, (float) ($sample['overhead_ms'] ?? 0)), 3),
            'queries'      => max(0, (int) ($sample['queries'] ?? 0)),
            'mem_kb'       => max(0, (int) ($sample['memory_kb'] ?? 0)),
        ], ['%s', '%s', '%s', '%s', '%s', '%d', '%f', '%f', '%f', '%f', '%d', '%d']);
    }

    /**
     * Request log rows of one screen since $since (UTC), newest first: wall_ms, plugins_ms, hooks_ms, load_hash,
     * cold. Only warm requests unless $with_cold.
     *
     * @return array<int,array{wall_ms:float,plugins_ms:float,hooks_ms:float,load_hash:string,ts:string}>
     */
    public static function get_requests(string $request_type, string $screen_key, string $since, bool $with_cold = false): array {
        global $wpdb;
        if (get_option(self::SCHEMA_OPTION) !== self::SCHEMA_VERSION) {
            return [];
        }
        $table = self::req_table();
        $cold = $with_cold ? '' : ' AND cold = 0';
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT ts, load_hash, wall_ms, plugins_ms, hooks_ms FROM {$table} WHERE request_type = %s AND screen_key = %s AND ts >= %s{$cold} ORDER BY id DESC LIMIT 2000", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from the prefix, fixed condition.
            $request_type,
            $screen_key,
            $since
        ), ARRAY_A);
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $out[] = [
                'ts'         => (string) $row['ts'],
                'load_hash'  => (string) $row['load_hash'],
                'wall_ms'    => (float) $row['wall_ms'],
                'plugins_ms' => (float) $row['plugins_ms'],
                'hooks_ms'   => (float) $row['hooks_ms'],
            ];
        }
        return $out;
    }

    /**
     * Screens with rows in the request log since $since (UTC): screen_key => [n, newest load_hash].
     *
     * @return array<string,array{n:int,load_hash:string}>
     */
    public static function get_logged_screens(string $request_type, string $since): array {
        global $wpdb;
        if (get_option(self::SCHEMA_OPTION) !== self::SCHEMA_VERSION) {
            return [];
        }
        $table = self::req_table();
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT r.screen_key, COUNT(*) AS n, (SELECT l.load_hash FROM {$table} l WHERE l.request_type = r.request_type AND l.screen_key = r.screen_key ORDER BY l.id DESC LIMIT 1) AS load_hash"
            . " FROM {$table} r WHERE r.request_type = %s AND r.ts >= %s AND r.cold = 0 GROUP BY r.screen_key", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $request_type,
            $since
        ), ARRAY_A);
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $out[(string) $row['screen_key']] = ['n' => (int) $row['n'], 'load_hash' => (string) $row['load_hash']];
        }
        return $out;
    }

    /**
     * Exact median with a 95 % confidence interval from order statistics (distribution free):
     * j = floor(n/2 - 0.98 sqrt(n)), k = ceil(n/2 + 1 + 0.98 sqrt(n)), 1-based, clamped to 1..n.
     *
     * @param float[] $values
     * @return array{n:int,median:float,lo:float,hi:float}
     */
    public static function median_ci(array $values): array {
        $values = array_values(array_map('floatval', $values));
        $n = count($values);
        if ($n === 0) {
            return ['n' => 0, 'median' => 0.0, 'lo' => 0.0, 'hi' => 0.0];
        }
        sort($values);
        $mid = intdiv($n, 2);
        $median = $n % 2 ? $values[$mid] : ($values[$mid - 1] + $values[$mid]) / 2;
        $j = max(1, (int) floor($n / 2 - 0.98 * sqrt($n)));
        $k = min($n, (int) ceil($n / 2 + 1 + 0.98 * sqrt($n)));
        return ['n' => $n, 'median' => round($median, 3), 'lo' => round($values[$j - 1], 3), 'hi' => round($values[$k - 1], 3)];
    }

    /**
     * Store the conditional rules that matched in a sampled request whose sample is not written by record()
     * (frontend and request type samples). One INSERT, only when a rule matched.
     *
     * @param string[] $rule_ids Ids from SAPM_Core::condition_rule_id().
     */
    public static function record_condition_matches(array $rule_ids): bool {
        if (get_option(self::SCHEMA_OPTION) !== self::SCHEMA_VERSION) {
            return false;
        }
        $rows = self::condition_rows($rule_ids);
        return $rows ? self::insert_rows(self::day_offset(0), $rows) : false;
    }

    /**
     * Rows of the match counter: one per valid rule id (32 hex characters), duplicates dropped.
     *
     * @return array<int,array>
     */
    private static function condition_rows(array $rule_ids): array {
        $rows = [];
        foreach (array_unique(array_map('strval', $rule_ids)) as $id) {
            if (preg_match('/^[a-f0-9]{32}$/', $id)) {
                $rows[] = [self::CONDITION_TYPE, self::CONDITION_SCREEN, $id, '', 0.0, 0, 0, 0.0, 0.0, 0, 0.0];
            }
        }
        return $rows;
    }

    /**
     * Match counts of the conditional rules over the last $days days: rule id => sampled requests with a match.
     *
     * @return array<string,int>
     */
    public static function get_condition_matches(int $days = 7): array {
        global $wpdb;
        if (get_option(self::SCHEMA_OPTION) !== self::SCHEMA_VERSION) {
            return [];
        }
        $table = self::table();
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT plugin_file, SUM(n) AS n FROM {$table} WHERE request_type = %s AND screen_key = %s AND day >= %s GROUP BY plugin_file", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            self::CONDITION_TYPE,
            self::CONDITION_SCREEN,
            self::day_offset(max(1, $days) - 1)
        ), ARRAY_A);
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $out[(string) $row['plugin_file']] = (int) $row['n'];
        }
        return $out;
    }

    /**
     * One multi-row INSERT ... ON DUPLICATE KEY UPDATE of aggregate rows.
     *
     * @param array<int,array> $rows
     *        [request_type, screen_key, plugin_file, rules_hash, ms, queries, memory_kb, incl_ms, hook_ms, calls, overhead_ms]
     */
    private static function insert_rows(string $day, array $rows): bool {
        global $wpdb;

        if (!$rows) {
            return false;
        }

        $buckets = self::bucket_count();
        $hcols   = [];
        $updates = [];
        for ($i = 0; $i < $buckets; $i++) {
            $hcols[]   = "h{$i}";
            $updates[] = "h{$i} = h{$i} + VALUES(h{$i})";
        }

        $placeholders = [];
        $args         = [];
        foreach ($rows as $row) {
            list($type, $screen, $file, $hash, $ms, $queries, $mem) = $row;
            $ms = max(0.0, (float) $ms);
            $placeholders[] = '(%s, %s, %s, %s, %s, %s, 1, %f, %f, %f, %f, %d, %f, %d, %d' . str_repeat(', %d', $buckets) . ')';
            array_push(
                $args,
                self::key_hash($day, $type, $screen, $file, $hash), $day, $type, $screen, $file, $hash, $ms, $ms,
                max(0.0, (float) ($row[7] ?? $ms)), max(0.0, (float) ($row[8] ?? 0)), max(0, (int) ($row[9] ?? 0)), max(0.0, (float) ($row[10] ?? 0)),
                max(0, (int) $queries), max(0, (int) $mem)
            );
            $bucket = self::bucket_of($ms);
            for ($i = 0; $i < $buckets; $i++) {
                $args[] = $i === $bucket ? 1 : 0;
            }
        }

        $table = self::table();
        $sql   = "INSERT INTO {$table} (key_hash, day, request_type, screen_key, plugin_file, rules_hash, n, sum_ms, max_ms, sum_incl_ms, sum_hook_ms, sum_calls, sum_overhead_ms, sum_queries, sum_mem_kb, " . implode(', ', $hcols) . ') VALUES '
            . implode(', ', $placeholders)
            . ' ON DUPLICATE KEY UPDATE n = n + VALUES(n), sum_ms = sum_ms + VALUES(sum_ms), max_ms = GREATEST(max_ms, VALUES(max_ms)),'
            . ' sum_incl_ms = sum_incl_ms + VALUES(sum_incl_ms), sum_hook_ms = sum_hook_ms + VALUES(sum_hook_ms), sum_calls = sum_calls + VALUES(sum_calls), sum_overhead_ms = sum_overhead_ms + VALUES(sum_overhead_ms),'
            . ' sum_queries = sum_queries + VALUES(sum_queries), sum_mem_kb = sum_mem_kb + VALUES(sum_mem_kb), '
            . implode(', ', $updates);

        return $wpdb->query($wpdb->prepare($sql, $args)) !== false; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
    }

    public static function key_hash(string $day, string $type, string $screen, string $file, string $hash): string {
        return md5($day . '|' . $type . '|' . $screen . '|' . $file . '|' . $hash);
    }

    public static function bucket_of(float $ms): int {
        foreach (self::EDGES as $i => $edge) {
            if ($ms < $edge) {
                return $i;
            }
        }
        return count(self::EDGES);
    }

    // ---------------------------------------------------------------------
    // Read
    // ---------------------------------------------------------------------

    /**
     * Per plugin statistics of one screen over the last N days, plus the
     * whole request under key '' (REQUEST_ROW).
     *
     * avg_ms of a plugin = avg_incl_ms (file load) + avg_hook_ms (work in its hooks); of the request row = wall time.
     *
     * @return array<string, array{n:int, days:int, first_day:string, last_day:string, avg_ms:float, avg_incl_ms:float, avg_hook_ms:float, avg_calls:float, avg_overhead_ms:float, max_ms:float, avg_queries:float, avg_mem_kb:float, p50_ms:float, p90_ms:float}>
     */
    public static function get_screen_stats(string $request_type, string $screen_key, int $days = 30, ?string $rules_hash = null): array {
        global $wpdb;

        $table = self::table();
        $hsum  = [];
        for ($i = 0; $i < self::bucket_count(); $i++) {
            $hsum[] = "SUM(h{$i}) AS h{$i}";
        }

        $where = 'request_type = %s AND screen_key = %s AND day >= %s';
        $args  = [$request_type, $screen_key, self::day_offset(max(1, $days) - 1)];
        if ($rules_hash !== null) {
            $where .= ' AND rules_hash = %s';
            $args[] = $rules_hash;
        }

        $sql = "SELECT plugin_file, SUM(n) AS n, COUNT(DISTINCT day) AS days, MIN(day) AS first_day, MAX(day) AS last_day,"
            . " SUM(sum_ms) AS sum_ms, MAX(max_ms) AS max_ms, SUM(sum_incl_ms) AS sum_incl_ms, SUM(sum_hook_ms) AS sum_hook_ms, SUM(sum_calls) AS sum_calls,"
            . " SUM(sum_overhead_ms) AS sum_overhead_ms, SUM(sum_queries) AS sum_queries, SUM(sum_mem_kb) AS sum_mem_kb, "
            . implode(', ', $hsum)
            . " FROM {$table} WHERE {$where} GROUP BY plugin_file";

        $rows = $wpdb->get_results($wpdb->prepare($sql, $args), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

        $out = [];
        foreach ((array) $rows as $row) {
            $out[(string) $row['plugin_file']] = self::row_stats($row);
        }
        return $out;
    }

    /**
     * Sampled requests (request rows, not plugin rows) of a request type over the last N days, today included.
     * The Overview, Suggestions and Admin screens pages count samples this way over WINDOW_DAYS.
     */
    public static function request_count(string $request_type, int $days = self::WINDOW_DAYS): int {
        global $wpdb;
        if (get_option(self::SCHEMA_OPTION) !== self::SCHEMA_VERSION) {
            return 0;
        }
        $table = self::table();
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COALESCE(SUM(n), 0) FROM {$table} WHERE request_type = %s AND plugin_file = %s AND day >= %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $request_type,
            self::REQUEST_ROW,
            self::day_offset(max(1, $days) - 1)
        ));
    }

    /**
     * Screens with data in the last N days and their request sample counts.
     *
     * @return array<string, int> screen_key => samples
     */
    public static function get_screens(string $request_type, int $days = 30): array {
        global $wpdb;
        if (get_option(self::SCHEMA_OPTION) !== self::SCHEMA_VERSION) {
            return [];
        }
        $table = self::table();
        $rows  = $wpdb->get_results($wpdb->prepare(
            "SELECT screen_key, SUM(n) AS n FROM {$table} WHERE request_type = %s AND plugin_file = %s AND day >= %s GROUP BY screen_key ORDER BY n DESC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $request_type,
            self::REQUEST_ROW,
            self::day_offset(max(1, $days) - 1)
        ), ARRAY_A);

        $out = [];
        foreach ((array) $rows as $row) {
            $out[(string) $row['screen_key']] = (int) $row['n'];
        }
        return $out;
    }

    /**
     * Effect of Defer per plugin over the last N days: the late load cost measured in sampled requests where the
     * plugin was deferred (include plus the replayed callbacks) next to its plain load time on admin screens where
     * it loaded normally. A deferred plugin still runs all its code, so Defer moves its cost out of the early
     * phase (before other plugins finish plugins_loaded) rather than removing it: early_saved_ms is the plain time
     * taken out of that phase, net_ms the change of the total (negative = faster overall).
     *
     * @param string[]|null $plugins Only these plugin files, null = every deferred plugin with samples.
     * @return array<string,array{deferred_n:int,deferred_ms:float,plain_n:int,plain_ms:float|null,early_saved_ms:float|null,net_ms:float|null}>
     */
    public static function get_defer_effect(?array $plugins = null, int $days = 30): array {
        global $wpdb;
        if (get_option(self::SCHEMA_OPTION) !== self::SCHEMA_VERSION) {
            return [];
        }
        $table = self::table();
        $since = self::day_offset(max(1, $days) - 1);
        $sql   = "SELECT request_type, plugin_file, SUM(n) AS n, SUM(sum_ms) AS sum_ms FROM {$table}"
            . ' WHERE request_type IN (%s, %s) AND plugin_file <> %s AND day >= %s GROUP BY request_type, plugin_file';
        $rows  = $wpdb->get_results($wpdb->prepare($sql, self::DEFER_TYPE, 'admin', self::REQUEST_ROW, $since), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

        $only = $plugins !== null ? array_fill_keys(array_map('strval', $plugins), true) : null;
        $deferred = [];
        $plain = [];
        foreach ((array) $rows as $row) {
            $file = (string) $row['plugin_file'];
            $n = (int) $row['n'];
            if ($n <= 0 || ($only !== null && !isset($only[$file]))) {
                continue;
            }
            $avg = round((float) $row['sum_ms'] / $n, 3);
            if ((string) $row['request_type'] === self::DEFER_TYPE) {
                $deferred[$file] = [$n, $avg];
            } else {
                $plain[$file] = [$n, $avg];
            }
        }
        return self::defer_effect_rows($deferred, $plain);
    }

    /**
     * Combine deferred and plain averages (file => [n, avg_ms]) into the rows of get_defer_effect().
     */
    public static function defer_effect_rows(array $deferred, array $plain): array {
        $out = [];
        foreach ($deferred as $file => $d) {
            $p = $plain[$file] ?? null;
            $out[(string) $file] = [
                'deferred_n'     => (int) $d[0],
                'deferred_ms'    => (float) $d[1],
                'plain_n'        => $p ? (int) $p[0] : 0,
                'plain_ms'       => $p ? (float) $p[1] : null,
                'early_saved_ms' => $p ? (float) $p[1] : null,
                'net_ms'         => $p ? round((float) $d[1] - (float) $p[1], 3) : null,
            ];
        }
        ksort($out);
        return $out;
    }

    public static function row_stats(array $row): array {
        $n     = (int) ($row['n'] ?? 0);
        $hist  = [];
        for ($i = 0; $i < self::bucket_count(); $i++) {
            $hist[] = (int) ($row["h{$i}"] ?? 0);
        }
        $max = (float) ($row['max_ms'] ?? 0);

        return [
            'n'           => $n,
            'days'        => (int) ($row['days'] ?? 0),
            'first_day'   => (string) ($row['first_day'] ?? ''),
            'last_day'    => (string) ($row['last_day'] ?? ''),
            'avg_ms'      => $n ? round((float) $row['sum_ms'] / $n, 3) : 0.0,
            'avg_incl_ms' => $n ? round((float) ($row['sum_incl_ms'] ?? $row['sum_ms']) / $n, 3) : 0.0,
            'avg_hook_ms' => $n ? round((float) ($row['sum_hook_ms'] ?? 0) / $n, 3) : 0.0,
            'avg_calls'   => $n ? round((float) ($row['sum_calls'] ?? 0) / $n, 1) : 0.0,
            'avg_overhead_ms' => $n ? round((float) ($row['sum_overhead_ms'] ?? 0) / $n, 3) : 0.0,
            'max_ms'      => $max,
            'avg_queries' => $n ? round((float) $row['sum_queries'] / $n, 2) : 0.0,
            'avg_mem_kb'  => $n ? round((float) $row['sum_mem_kb'] / $n, 1) : 0.0,
            'p50_ms'      => self::percentile($hist, 0.5, $max),
            'p90_ms'      => self::percentile($hist, 0.9, $max),
        ];
    }

    /**
     * Percentile from the histogram with linear interpolation inside the bucket.
     * The first bucket starts at 0, the open last bucket ends at the observed max.
     */
    public static function percentile(array $hist, float $q, float $max_ms = 0.0): float {
        $total = array_sum($hist);
        if ($total <= 0) {
            return 0.0;
        }
        $rank = $q * $total;
        $seen = 0;
        foreach ($hist as $i => $count) {
            if ($count <= 0) {
                continue;
            }
            if ($seen + $count >= $rank) {
                $lo = $i === 0 ? 0.0 : (float) self::EDGES[$i - 1];
                $hi = isset(self::EDGES[$i]) ? (float) self::EDGES[$i] : max($lo, $max_ms);
                if ($max_ms > 0 && $max_ms < $hi) {
                    $hi = max($lo, $max_ms);
                }
                $frac = ($rank - $seen) / $count;
                return round($lo + ($hi - $lo) * $frac, 3);
            }
            $seen += $count;
        }
        return round($max_ms, 3);
    }

    // ---------------------------------------------------------------------
    // Retention
    // ---------------------------------------------------------------------

    public static function cleanup(int $days = self::RETENTION_DAYS): int {
        global $wpdb;
        if (get_option(self::SCHEMA_OPTION) !== self::SCHEMA_VERSION) {
            return 0;
        }
        $days  = (int) apply_filters('altos_perf_retention_days', $days);
        $table = self::table();
        $res   = $wpdb->query($wpdb->prepare(
            "DELETE FROM {$table} WHERE day < %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            self::day_offset(max(1, $days))
        ));
        self::prune_requests();
        // Re-learn once a day: a screen leaves the list until a stored sample finds the target reached again.
        update_option(self::FULL_OPTION, [], true);
        return (int) $res;
    }

    /** Request log: drop rows older than REQ_DAYS and the oldest above REQ_CAP per screen and set of plugins. */
    public static function prune_requests(): void {
        global $wpdb;
        if (get_option(self::SCHEMA_OPTION) !== self::SCHEMA_VERSION) {
            return;
        }
        $table = self::req_table();
        $wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE ts < %s", gmdate('Y-m-d H:i:s', time() - self::REQ_DAYS * DAY_IN_SECONDS))); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $groups = $wpdb->get_results($wpdb->prepare(
            "SELECT request_type, screen_key, load_hash FROM {$table} GROUP BY request_type, screen_key, load_hash HAVING COUNT(*) > %d LIMIT 200", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            self::REQ_CAP
        ), ARRAY_A);
        foreach (is_array($groups) ? $groups : [] as $g) {
            if (!isset($g['request_type'], $g['screen_key'], $g['load_hash'])) {
                continue;
            }
            $cut = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$table} WHERE request_type = %s AND screen_key = %s AND load_hash = %s ORDER BY id DESC LIMIT 1 OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $g['request_type'],
                $g['screen_key'],
                $g['load_hash'],
                self::REQ_CAP - 1
            ));
            if ($cut) {
                $wpdb->query($wpdb->prepare(
                    "DELETE FROM {$table} WHERE request_type = %s AND screen_key = %s AND load_hash = %s AND id < %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                    $g['request_type'],
                    $g['screen_key'],
                    $g['load_hash'],
                    (int) $cut
                ));
            }
        }
    }

    /** Site local date N days ago, Y-m-d. */
    public static function day_offset(int $days_ago): string {
        $today = function_exists('current_time') ? (string) current_time('Y-m-d') : gmdate('Y-m-d');
        $base  = strtotime($today . ' 00:00:00 UTC');
        return gmdate('Y-m-d', ($base !== false ? $base : time()) - $days_ago * DAY_IN_SECONDS);
    }
}
