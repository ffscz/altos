<?php
/**
 * ALTOS page: Performance. Read-only report from the daily aggregate (SAPM_Perf_Store, table altos_perf_daily):
 * KPIs, daily chart (inline SVG) and per-plugin table for one request type, one or all screens and a date range.
 * Filters come from the query string (GET), nothing is saved.
 *
 * @package ALTOS
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('SAPM_Perf_Store', false)) {
    require_once SAPM_PLUGIN_DIR . 'includes/class-sapm-perf-store.php';
}

final class ALTOS_Page_Performance extends ALTOS_UI_Page {

    /** Date ranges offered in the UI (days), limited to what the store keeps. */
    public const RANGES = [1, 7, 14];

    public const DEFAULT_RANGE = 14;

    /** Fewest samples on each side of a rule change for the before and after comparison. */
    public const MIN_COMPARE = 10;

    /** Days of the per-plugin trend column. */
    public const SPARK_DAYS = 14;

    /** Query arguments of the filters. */
    public const ARG_TYPE = 'altos_ctx';
    public const ARG_DAYS = 'altos_days';
    public const ARG_SCREEN = 'altos_screen';

    public function id(): string {
        return 'performance';
    }

    public function title(): string {
        return __('Performance', 'altos');
    }

    /**
     * Visible name of a request type stored in the aggregate.
     */
    public static function type_label(string $type): string {
        $labels = [
            'admin' => __('Admin', 'altos'),
            'frontend' => __('Frontend', 'altos'),
            'ajax' => __('AJAX', 'altos'),
            'rest' => __('REST API', 'altos'),
            'cron' => __('WP-Cron', 'altos'),
            'cli' => __('WP-CLI', 'altos'),
        ];
        return $labels[$type] ?? ucfirst($type);
    }

    /** Request types of the context control, always shown (unavailable ones disabled), in this order. */
    public const CONTEXTS = ['admin', 'frontend', 'ajax', 'rest'];

    /**
     * Options of the context control: the fixed contexts plus any other type with data.
     *
     * @param array<string,string> $types Request types with data, type => label.
     * @return array<string,array{label:string,available:bool}>
     */
    public static function context_options(array $types): array {
        $out = [];
        foreach (array_unique(array_merge(self::CONTEXTS, array_map('strval', array_keys($types)))) as $type) {
            // Frontend stays selectable without samples: its empty state says how the frontend is measured.
            $out[$type] = ['label' => self::type_label($type), 'available' => isset($types[$type]) || $type === 'frontend'];
        }
        return $out;
    }

    /** Frontend switch Performance sampling: the frontend numbers come from visitors who are not signed in. */
    public static function visitor_sampling_on(): bool {
        $settings = get_option('sapm_frontend_settings', []);
        return is_array($settings) && !empty($settings['sampling_enabled']);
    }

    /** Label of a range: 24 h for one day, else N days. */
    public static function range_label(int $days): string {
        /* translators: %d: number of days (7 or more) */
        return $days === 1 ? __('24 h', 'altos') : sprintf(__('%d days', 'altos'), $days);
    }

    /**
     * Top bar (design 07): Export CSV of the plugin table (view-performance.js), disabled while the table is empty.
     */
    public function topbar_actions(string $section, array $data): array {
        $empty = empty($data['plugins']);
        return [[
            'label' => __('Export CSV', 'altos'),
            'variant' => 'primary',
            'icon' => 'top-download',
            'attrs' => ['id' => 'altos-perf-export', 'disabled' => $empty, 'title' => $empty ? __('No measurements for these filters yet, nothing to export.', 'altos') : null],
        ]];
    }

    /** Rules page where a plugin of the request type is configured (link of a plugin name in the table). */
    public static function rules_url(string $type): string {
        $sections = ['frontend' => 'frontend', 'ajax' => 'request-types', 'rest' => 'request-types', 'cron' => 'request-types', 'cli' => 'request-types'];
        $section = $sections[$type] ?? '';
        if (class_exists('ALTOS_Admin_App')) {
            return ALTOS_Admin_App::url('rules', $section);
        }
        return admin_url('admin.php?page=altos&view=rules' . ($section !== '' ? '&section=' . $section : ''));
    }

    /**
     * Days labelled on the x axis: at most $count, evenly spread, first and last included.
     *
     * @return string[]
     */
    public static function axis_days(array $daily, int $count): array {
        $days = array_values(array_map(static function ($d) {
            return (string) ($d['day'] ?? '');
        }, $daily));
        $n = count($days);
        if ($n <= $count || $count < 2) {
            return $days;
        }
        $out = [];
        for ($i = 0; $i < $count; $i++) {
            $out[] = $days[(int) round($i * ($n - 1) / ($count - 1))];
        }
        return $out;
    }

    /** Inline icons drawn as in the design (search, chevron, sort arrow). */
    public static function svg(string $name, int $size, float $stroke): string {
        $paths = [
            'search' => 'M11 4a7 7 0 1 0 0 14a7 7 0 1 0 0-14zM20 20l-4-4',
            'chev' => 'M6 9l6 6 6-6',
            'arrow' => 'M12 5v14M6 13l6 6 6-6',
        ];
        if (!isset($paths[$name])) {
            return '';
        }
        return '<svg aria-hidden="true" focusable="false" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="' . esc_attr((string) $stroke) . '" stroke-linecap="round" stroke-linejoin="round"><path d="' . $paths[$name] . '"></path></svg>';
    }

    /**
     * Days the store keeps: retention of the daily cleanup (filter altos_perf_retention_days).
     */
    public static function retention(): int {
        return max(1, (int) apply_filters('altos_perf_retention_days', SAPM_Perf_Store::RETENTION_DAYS));
    }

    /**
     * Ranges offered in the UI, at most the retention (at least 7 days).
     *
     * @return int[]
     */
    public static function ranges(): array {
        $keep = self::retention();
        $out = [];
        foreach (self::RANGES as $days) {
            if ($days <= max(7, $keep)) {
                $out[] = $days;
            }
        }
        return $out;
    }

    /**
     * Filters from the query string, validated against what exists.
     *
     * @param array $query Query arguments (default $_GET).
     * @param array $types Request types with data.
     * @return array{type:string,days:int,screen:string}
     */
    public static function filters(array $query, array $types): array {
        $query = array_filter($query, 'is_scalar');
        $type = isset($query[self::ARG_TYPE]) ? sanitize_key(wp_unslash((string) $query[self::ARG_TYPE])) : '';
        if (!in_array($type, $types, true) && $type !== 'frontend') {
            $type = $types ? (string) reset($types) : 'admin';
        }
        $days = isset($query[self::ARG_DAYS]) ? (int) $query[self::ARG_DAYS] : self::DEFAULT_RANGE;
        $ranges = self::ranges();
        if (!in_array($days, $ranges, true)) {
            $days = in_array(self::DEFAULT_RANGE, $ranges, true) ? self::DEFAULT_RANGE : (int) reset($ranges);
        }
        $screen = isset($query[self::ARG_SCREEN]) ? substr(sanitize_text_field(wp_unslash((string) $query[self::ARG_SCREEN])), 0, 150) : '';
        return ['type' => $type, 'days' => $days, 'screen' => $screen];
    }

    public function data(string $section = ''): array {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only report filters.
        return $this->build(is_array($_GET) ? $_GET : []);
    }

    /**
     * View model for the given query arguments.
     */
    public function build(array $query): array {
        $installed = get_option(SAPM_Perf_Store::SCHEMA_OPTION) === SAPM_Perf_Store::SCHEMA_VERSION;
        $types = $installed ? $this->query_types() : [];
        $filters = self::filters($query, $types);
        $days = $filters['days'];
        $type = $filters['type'];

        $screens = $installed ? SAPM_Perf_Store::get_screens($type, $days) : [];
        if ($filters['screen'] !== '' && !isset($screens[$filters['screen']])) {
            $filters['screen'] = '';
        }
        $screen = $filters['screen'];

        $type_options = [];
        foreach ($types ?: [$type] as $t) {
            $type_options[$t] = self::type_label($t);
        }
        $screen_options = [];
        foreach ($screens as $key => $samples) {
            $screen_options[] = ['key' => (string) $key, 'label' => $this->screen_label($type, (string) $key), 'samples' => (int) $samples];
        }

        $daily_rows = $installed && $screens ? $this->query_daily($type, $days, $screen) : [];
        $hashes = $installed && $screens ? $this->query_hashes($type, $days, $screen) : [];
        $plugin_rows = $installed && $screens ? $this->query_plugins($type, $days, $screen) : [];
        $spark_days = min($days, self::SPARK_DAYS);
        $spark_rows = $plugin_rows ? $this->query_plugin_days($type, $spark_days, $screen) : [];

        $rules = self::rule_changes($hashes);
        $summary = self::summary($daily_rows);
        $compare = $summary !== null ? self::comparison($hashes) : null;
        $daily = $summary !== null ? self::daily_series($daily_rows, $days, $rules['current_days']) : [];
        $plugins = $this->plugin_table($plugin_rows, $spark_rows, $spark_days, (int) ($summary['samples'] ?? 0));

        return [
            'installed' => $installed,
            'filters' => $filters,
            'types' => $type_options,
            'ranges' => self::ranges(),
            'retention' => self::retention(),
            'screens' => $screen_options,
            'screenCount' => count($screens),
            'summary' => $summary,
            'compare' => $compare,
            'daily' => $daily,
            'ruleChanges' => $rules['changes'],
            'plugins' => $plugins,
            'sparkDays' => $spark_days,
            'sampleRate' => max(1, (int) apply_filters('altos_perf_sample_rate', SAPM_Perf_Store::DEFAULT_RATE, $type, '')),
            'visitorSampling' => self::visitor_sampling_on(),
            'frontendUrl' => class_exists('ALTOS_Admin_App', false) ? ALTOS_Admin_App::url('frontend') : '',
            'i18n' => [
                /* translators: 1: plugins shown, 2: plugins measured */
                'count' => __('%1$d of %2$d plugins', 'altos'),
                'showAll' => __('Show all', 'altos'),
                'showFewer' => __('Show fewer', 'altos'),
                'exported' => __('CSV file created.', 'altos'),
                'csv' => [
                    __('Plugin', 'altos'),
                    __('Plugin file', 'altos'),
                    __('Request type', 'altos'),
                    __('Screen', 'altos'),
                    __('Days', 'altos'),
                    __('Samples', 'altos'),
                    __('Avg cost (ms)', 'altos'),
                    __('p95 (ms)', 'altos'),
                    __('Max (ms)', 'altos'),
                    __('Avg queries', 'altos'),
                    __('Screens with loads', 'altos'),
                    __('Share of sampled requests (%)', 'altos'),
                ],
            ],
            'versions' => [],
        ];
    }

    // -- Queries (read only) --------------------------------------------------

    /** Histogram sums for a SELECT list. */
    private static function hist_select(): string {
        $cols = [];
        for ($i = 0; $i < SAPM_Perf_Store::bucket_count(); $i++) {
            $cols[] = "SUM(h{$i}) AS h{$i}";
        }
        return implode(', ', $cols);
    }

    /**
     * WHERE clause and arguments for one type, range and optional screen.
     *
     * @return array{0:string,1:array}
     */
    private static function where(string $type, int $days, string $screen, bool $request_row): array {
        $where = 'request_type = %s AND day >= %s AND plugin_file ' . ($request_row ? '= %s' : '<> %s');
        $args = [$type, SAPM_Perf_Store::day_offset(max(1, $days) - 1), SAPM_Perf_Store::REQUEST_ROW];
        if ($screen !== '') {
            $where .= ' AND screen_key = %s';
            $args[] = $screen;
        }
        return [$where, $args];
    }

    /** @return string[] Request types with samples within the retention window. */
    private function query_types(): array {
        global $wpdb;
        $table = SAPM_Perf_Store::table();
        $rows = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT request_type FROM {$table} WHERE plugin_file = %s AND day >= %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            SAPM_Perf_Store::REQUEST_ROW,
            SAPM_Perf_Store::day_offset(max(self::ranges()) - 1)
        ));
        $types = array_values(array_filter(array_map('sanitize_key', (array) $rows)));
        // Admin first (the only type sampled today), the rest in a stable order.
        usort($types, static function ($a, $b) {
            return [$a !== 'admin', $a] <=> [$b !== 'admin', $b];
        });
        return $types;
    }

    private function query_daily(string $type, int $days, string $screen): array {
        global $wpdb;
        $table = SAPM_Perf_Store::table();
        list($where, $args) = self::where($type, $days, $screen, true);
        $sql = 'SELECT day, SUM(n) AS n, SUM(sum_ms) AS sum_ms, MAX(max_ms) AS max_ms, SUM(sum_queries) AS sum_queries, SUM(sum_mem_kb) AS sum_mem_kb, '
            . self::hist_select() . " FROM {$table} WHERE {$where} GROUP BY day ORDER BY day";
        return (array) $wpdb->get_results($wpdb->prepare($sql, $args), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
    }

    private function query_hashes(string $type, int $days, string $screen): array {
        global $wpdb;
        $table = SAPM_Perf_Store::table();
        list($where, $args) = self::where($type, $days, $screen, true);
        $sql = 'SELECT day, rules_hash, SUM(n) AS n, SUM(sum_ms) AS sum_ms, MAX(max_ms) AS max_ms, SUM(sum_queries) AS sum_queries, SUM(sum_mem_kb) AS sum_mem_kb, '
            . self::hist_select() . " FROM {$table} WHERE {$where} GROUP BY day, rules_hash ORDER BY day";
        return (array) $wpdb->get_results($wpdb->prepare($sql, $args), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
    }

    private function query_plugins(string $type, int $days, string $screen): array {
        global $wpdb;
        $table = SAPM_Perf_Store::table();
        list($where, $args) = self::where($type, $days, $screen, false);
        $sql = 'SELECT plugin_file, SUM(n) AS n, SUM(sum_ms) AS sum_ms, MAX(max_ms) AS max_ms, SUM(sum_queries) AS sum_queries, COUNT(DISTINCT screen_key) AS screens, '
            . self::hist_select() . " FROM {$table} WHERE {$where} GROUP BY plugin_file";
        return (array) $wpdb->get_results($wpdb->prepare($sql, $args), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
    }

    private function query_plugin_days(string $type, int $days, string $screen): array {
        global $wpdb;
        $table = SAPM_Perf_Store::table();
        list($where, $args) = self::where($type, $days, $screen, false);
        $sql = "SELECT plugin_file, day, SUM(n) AS n, SUM(sum_ms) AS sum_ms FROM {$table} WHERE {$where} GROUP BY plugin_file, day";
        return (array) $wpdb->get_results($wpdb->prepare($sql, $args), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
    }

    // -- Shaping --------------------------------------------------------------

    /**
     * Days where the rules hash that carried most samples differs from the previous day with data, and the days
     * measured with the current (latest) rules.
     *
     * @return array{changes:string[],current_days:array<string,bool>}
     */
    public static function rule_changes(array $rows): array {
        $by_day = [];
        foreach ($rows as $row) {
            $day = (string) ($row['day'] ?? '');
            $n = (int) ($row['n'] ?? 0);
            if ($day === '' || $n <= 0) {
                continue;
            }
            if (!isset($by_day[$day]) || $n > $by_day[$day][1]) {
                $by_day[$day] = [(string) ($row['rules_hash'] ?? ''), $n];
            }
        }
        ksort($by_day);
        $changes = [];
        $prev = null;
        foreach ($by_day as $day => $top) {
            if ($prev !== null && $top[0] !== $prev) {
                $changes[] = (string) $day;
            }
            $prev = $top[0];
        }
        $current = [];
        if ($prev !== null) {
            foreach ($by_day as $day => $top) {
                if ($top[0] === $prev) {
                    $current[(string) $day] = true;
                }
            }
        }
        return ['changes' => $changes, 'current_days' => $current];
    }

    /**
     * One entry per day of the range (oldest first); days without samples have n = 0.
     *
     * @param array<string,bool> $current_days Days measured with the current rules.
     */
    public static function daily_series(array $rows, int $days, array $current_days = []): array {
        $by_day = [];
        foreach ($rows as $row) {
            $by_day[(string) ($row['day'] ?? '')] = $row;
        }
        $out = [];
        for ($i = max(1, $days) - 1; $i >= 0; $i--) {
            $day = SAPM_Perf_Store::day_offset($i);
            if (isset($by_day[$day])) {
                $stats = SAPM_Perf_Store::row_stats($by_day[$day]);
                $out[] = [
                    'day' => $day,
                    'n' => $stats['n'],
                    'p50_ms' => round($stats['p50_ms'], 1),
                    'avg_ms' => round($stats['avg_ms'], 1),
                    'current' => !empty($current_days[$day]),
                ];
            } else {
                $out[] = ['day' => $day, 'n' => 0, 'p50_ms' => 0.0, 'avg_ms' => 0.0, 'current' => false];
            }
        }
        return $out;
    }

    /**
     * Before and after the last rule change in the range (N12): KPIs of the requests measured with the current
     * rules and of those measured with the rules in force right before the change. Null without a change in the
     * range or with fewer than MIN_COMPARE samples on either side.
     *
     * @param array $rows Request rows grouped by day and rules_hash (query_hashes()).
     * @return array{day:string,before:array,after:array}|null
     */
    public static function comparison(array $rows): ?array {
        $rules = self::rule_changes($rows);
        if (!$rules['changes']) {
            return null;
        }
        $change = (string) end($rules['changes']);
        // Rules hash that carried most samples per day, as in rule_changes().
        $top = [];
        foreach ($rows as $row) {
            $day = (string) ($row['day'] ?? '');
            $n = (int) ($row['n'] ?? 0);
            if ($day !== '' && $n > 0 && (!isset($top[$day]) || $n > $top[$day][1])) {
                $top[$day] = [(string) ($row['rules_hash'] ?? ''), $n];
            }
        }
        ksort($top);
        $before_hash = null;
        foreach ($top as $day => $entry) {
            if ((string) $day < $change) {
                $before_hash = $entry[0];
            }
        }
        $after_hash = $top[$change][0] ?? null;
        if ($before_hash === null || $after_hash === null || $before_hash === $after_hash) {
            return null;
        }
        $before = self::summary(array_filter($rows, static function ($row) use ($before_hash, $change) {
            return (string) ($row['rules_hash'] ?? '') === $before_hash && (string) ($row['day'] ?? '') < $change;
        }));
        $after = self::summary(array_filter($rows, static function ($row) use ($after_hash, $change) {
            return (string) ($row['rules_hash'] ?? '') === $after_hash && (string) ($row['day'] ?? '') >= $change;
        }));
        if ($before === null || $after === null || $before['samples'] < self::MIN_COMPARE || $after['samples'] < self::MIN_COMPARE) {
            return null;
        }
        return ['day' => $change, 'before' => $before, 'after' => $after];
    }

    /**
     * Change in percent from $before to $after, null when there is no base.
     */
    public static function change_pct(?float $before, ?float $after): ?int {
        if ($before === null || $after === null || $before <= 0) {
            return null;
        }
        return (int) round(($after - $before) / $before * 100);
    }

    /**
     * KPIs over the whole range from the request rows, null without samples.
     */
    public static function summary(array $rows): ?array {
        $sum = ['n' => 0, 'sum_ms' => 0.0, 'max_ms' => 0.0, 'sum_queries' => 0, 'sum_mem_kb' => 0, 'days' => 0];
        for ($i = 0; $i < SAPM_Perf_Store::bucket_count(); $i++) {
            $sum["h{$i}"] = 0;
        }
        foreach ($rows as $row) {
            if ((int) ($row['n'] ?? 0) <= 0) {
                continue;
            }
            $sum['days']++;
            $sum['n'] += (int) $row['n'];
            $sum['sum_ms'] += (float) ($row['sum_ms'] ?? 0);
            $sum['max_ms'] = max($sum['max_ms'], (float) ($row['max_ms'] ?? 0));
            $sum['sum_queries'] += (int) ($row['sum_queries'] ?? 0);
            $sum['sum_mem_kb'] += (int) ($row['sum_mem_kb'] ?? 0);
            for ($i = 0; $i < SAPM_Perf_Store::bucket_count(); $i++) {
                $sum["h{$i}"] += (int) ($row["h{$i}"] ?? 0);
            }
        }
        if ($sum['n'] <= 0) {
            return null;
        }
        $stats = SAPM_Perf_Store::row_stats($sum);
        return [
            'samples' => $stats['n'],
            'days' => $sum['days'],
            'avg_ms' => round($stats['avg_ms'], 1),
            'p50_ms' => round($stats['p50_ms'], 1),
            'p90_ms' => round($stats['p90_ms'], 1),
            'avg_queries' => round($stats['avg_queries'], 1),
            // Peak memory of the whole request (memory_get_peak_usage), only on the request row.
            'avg_mem_mb' => $sum['sum_mem_kb'] > 0 ? round($stats['avg_mem_kb'] / 1024, 1) : null,
        ];
    }

    /**
     * Rows of the per-plugin table, slowest average first. Memory per plugin is not measured, so it is not here.
     */
    private function plugin_table(array $rows, array $spark_rows, int $spark_days, int $request_samples): array {
        if (!$rows) {
            return [];
        }
        $names = $this->plugin_names();
        $spark_index = [];
        for ($i = $spark_days - 1; $i >= 0; $i--) {
            $spark_index[SAPM_Perf_Store::day_offset($i)] = $spark_days - 1 - $i;
        }
        $sparks = [];
        foreach ($spark_rows as $row) {
            $file = (string) ($row['plugin_file'] ?? '');
            $day = (string) ($row['day'] ?? '');
            $n = (int) ($row['n'] ?? 0);
            if ($file === '' || !isset($spark_index[$day]) || $n <= 0) {
                continue;
            }
            if (!isset($sparks[$file])) {
                $sparks[$file] = array_fill(0, $spark_days, null);
            }
            $sparks[$file][$spark_index[$day]] = round((float) $row['sum_ms'] / $n, 1);
        }

        $out = [];
        foreach ($rows as $row) {
            $file = (string) ($row['plugin_file'] ?? '');
            $n = (int) ($row['n'] ?? 0);
            if ($file === '' || $n <= 0) {
                continue;
            }
            $stats = SAPM_Perf_Store::row_stats($row + ['sum_mem_kb' => 0]);
            $hist = [];
            for ($i = 0; $i < SAPM_Perf_Store::bucket_count(); $i++) {
                $hist[] = (int) ($row["h{$i}"] ?? 0);
            }
            $out[] = [
                'file' => $file,
                'name' => $names[$file] ?? self::name_from_file($file),
                'samples' => $n,
                'avg_ms' => round($stats['avg_ms'], 1),
                'p95_ms' => round(SAPM_Perf_Store::percentile($hist, 0.95, $stats['max_ms']), 1),
                'max_ms' => round($stats['max_ms'], 1),
                'avg_queries' => round($stats['avg_queries'], 1),
                'screens' => (int) ($row['screens'] ?? 0),
                'share' => $request_samples > 0 ? min(100, (int) round($n * 100 / $request_samples)) : 0,
                'spark' => $sparks[$file] ?? array_fill(0, $spark_days, null),
            ];
        }
        usort($out, static function ($a, $b) {
            return [$b['avg_ms'], $a['name']] <=> [$a['avg_ms'], $b['name']];
        });
        return $out;
    }

    /** @return array<string,string> plugin file => name from the plugin headers */
    private function plugin_names(): array {
        if (!function_exists('get_plugins') && defined('ABSPATH') && is_readable(ABSPATH . 'wp-admin/includes/plugin.php')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        if (!function_exists('get_plugins')) {
            return [];
        }
        $names = [];
        foreach ((array) get_plugins() as $file => $header) {
            $name = is_array($header) ? trim(wp_strip_all_tags((string) ($header['Name'] ?? ''))) : '';
            if ($name !== '') {
                $names[(string) $file] = $name;
            }
        }
        return $names;
    }

    /** Folder or file name of a plugin that is no longer installed. */
    public static function name_from_file(string $file): string {
        $dir = dirname($file);
        return $dir !== '.' && $dir !== '' ? $dir : basename($file, '.php');
    }

    /** Label of an admin screen key from the screen definitions of the core, else the key itself. */
    private function screen_label(string $type, string $key): string {
        static $core = false;
        if ($type !== 'admin') {
            return $key;
        }
        if ($core === false) {
            $core = class_exists('SAPM_Core', false) ? SAPM_Core::init() : null;
        }
        if ($core === null || !method_exists($core, 'match_screen_definition') || !method_exists($core, 'get_screen_definitions')) {
            return $key;
        }
        $def = $core->match_screen_definition($key);
        $defs = $core->get_screen_definitions();
        $label = $def !== null && isset($defs[$def]['label']) ? trim(wp_strip_all_tags((string) $defs[$def]['label'])) : '';
        return $label !== '' && $label !== $key ? $label . ' (' . $key . ')' : $key;
    }

    /**
     * Top of the chart scale: the smallest 1, 2, 2.5 or 5 times a power of ten that holds the value in $steps steps.
     */
    public static function nice_max(float $value, int $steps = 4): float {
        $steps = max(1, $steps);
        if ($value <= 0) {
            return (float) $steps;
        }
        $raw = $value / $steps;
        $pow = pow(10, floor(log10($raw)));
        foreach ([1, 2, 2.5, 5, 10] as $m) {
            if ($m * $pow >= $raw) {
                return round($m * $pow * $steps, 6);
            }
        }
        return round(10 * $pow * $steps, 6);
    }

    /** Short date of a Y-m-d day in the site language. */
    public static function day_label(string $day): string {
        $ts = strtotime($day . ' 00:00:00 UTC');
        if ($ts === false) {
            return $day;
        }
        /* translators: short date without the year, PHP date format (https://www.php.net/manual/datetime.format.php) */
        $format = _x('j M', 'short date format', 'altos');
        return function_exists('date_i18n') ? (string) date_i18n($format, $ts) : gmdate($format, $ts);
    }

    /** Number in the site locale. */
    public static function num(float $value, int $decimals = 0): string {
        return function_exists('number_format_i18n') ? (string) number_format_i18n($value, $decimals) : number_format($value, $decimals);
    }
}

ALTOS_UI_Page::register(new ALTOS_Page_Performance());
