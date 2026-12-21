<?php
/**
 * ALTOS page: Overview. Read-only summary built from the data of the other pages and the core classes:
 * setup steps, KPIs from the daily aggregate (SAPM_Perf_Store), rule counts, open suggestions, the MU loader
 * state, a "Needs your attention" list of real conditions (each one links to the page that fixes it), rule
 * coverage, the heaviest plugins and the latest entries of the change log. Nothing is saved here.
 * In Simple mode (F5) the page shows the Simple variant (screen 20) from the same data; its switches and Apply all
 * call the save actions of Settings, Frontend, Update Optimizer and Suggestions.
 *
 * @package ALTOS
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('SAPM_Perf_Store', false)) {
    require_once SAPM_PLUGIN_DIR . 'includes/class-sapm-perf-store.php';
}
require_once dirname(__DIR__) . '/class-altos-simple-mode.php';

final class ALTOS_Page_Overview extends ALTOS_UI_Page {

    /** Days of the KPI window: the same window as the sample counts of Suggestions and Admin screens. */
    public const DAYS = 30;

    /** Days of the median sparkline (the Performance page shows the same span). */
    public const SPARK_DAYS = 14;

    /** Rows of the heaviest plugins and recent changes cards. */
    public const TOP = 5;

    /** Cached suggestion counts: the engine is expensive (AUDIT 2.1), the key is the version of the rules. */
    public const SUGGESTIONS_TRANSIENT = 'altos_overview_suggestions_v2';

    /** Ranges of the "Load time by admin screen" card: key => days back from today (24 h = today). */
    public const RANGES = ['24h' => 1, '7d' => 7, '30d' => 30];

    /** Range shown first. */
    public const RANGE_DEFAULT = '7d';

    /** Rows of the "Load time by admin screen" card. */
    public const SCREEN_ROWS = 7;

    /** Samples a screen needs in the screen card: below FEW_MIN it is left out, below FULL_MIN it is shown grey. */
    public const FEW_MIN = 5;
    public const FULL_MIN = 10;

    /** Request types of the request type rules (same as ALTOS_Page_Request_Types::TYPES). */
    private const TYPES = ['ajax', 'rest', 'cron', 'cli'];

    /** @var array<string,string>|null plugin file => name */
    private $names = null;

    public function id(): string {
        return 'overview';
    }

    public function title(): string {
        return __('Overview', 'altos');
    }

    /** The Undo buttons of the recent changes use the script of the change log page. */
    public function scripts(): array {
        $file = 'assets/ui/view-change-log.js';
        $own = parent::scripts();
        if (ALTOS_Simple_Mode::active() && is_file(SAPM_PLUGIN_DIR . 'assets/ui/view-simple.js')) {
            $own['altos-view-simple'] = self::asset('assets/ui/view-simple.js');
        }
        return is_file(SAPM_PLUGIN_DIR . $file) ? $own + ['altos-view-change-log' => self::asset($file)] : $own;
    }

    public function styles(): array {
        if (!ALTOS_Simple_Mode::active()) {
            return parent::styles();
        }
        return is_file(SAPM_PLUGIN_DIR . 'assets/ui/view-simple.css') ? ['altos-view-simple' => self::asset('assets/ui/view-simple.css')] : [];
    }

    /** Simple variant (screen 20) with its own template; the Advanced template otherwise. */
    public function render(string $section, array $data): void {
        if (isset($data['simple']) && ALTOS_Simple_Mode::active()) {
            $page = $this;
            $mode = 'simple';
            include dirname(__DIR__) . '/templates/views/overview-simple.php';
            return;
        }
        parent::render($section, $data);
    }

    public function data(string $section = ''): array {
        $active = self::active_plugins();
        $perf = $this->perf($active);
        $frontend = $this->frontend_state(count($active));
        $rules = self::rule_counts($frontend);
        $suggestions = $this->suggestion_counts();
        $loader = $this->loader();
        $deps = self::dependency_state();
        $uo = $this->update_optimizer();
        $whitelists = self::empty_whitelists();

        $out = [
            'activePlugins' => count($active),
            'protectedPlugins' => self::protected_count($active),
            'loader' => $loader,
            'perf' => $perf,
            'frontend' => $frontend,
            'rules' => $rules,
            'suggestions' => $suggestions,
            'setup' => self::setup($loader, $perf, $suggestions, $frontend),
            'attention' => self::attention([
                'loader' => $loader,
                'deps' => $deps,
                'suggestions' => $suggestions,
                'whitelists' => $whitelists,
                'uo' => $uo,
                'frontend' => $frontend,
            ]),
            'changes' => $this->recent_changes(),
            'undo' => class_exists('ALTOS_Page_Change_Log') ? ALTOS_Page_Change_Log::undo_config() : null,
            'links' => self::links(),
            'versions' => [],
        ];
        if (ALTOS_Simple_Mode::active()) {
            $out = $this->simple_data($out, $uo);
        }
        return $out;
    }

    /**
     * Data of the Simple variant: ALTOS_Simple_Mode::overview() from the data above, plus the versions of the
     * options its switches save and the actions that save them (the actions of the owning pages).
     */
    private function simple_data(array $out, array $uo): array {
        $settings = self::page('settings', 'ALTOS_Page_Settings');
        $sugg = self::page('suggestions', 'ALTOS_Page_Suggestions');
        $fe_page = self::page('frontend', 'ALTOS_Page_Frontend');
        $uo_page = self::page('update-optimizer', 'ALTOS_Page_Update_Optimizer');

        $actions = [];
        if ($settings !== null && defined('ALTOS_Page_Settings::FILTERING_ACTION')) {
            $actions['admin'] = ALTOS_Page_Settings::FILTERING_ACTION;
            $out['versions'][ALTOS_Page_Settings::FILTERING_OPTION] = ALTOS_UI_Store::version_of(ALTOS_Page_Settings::FILTERING_OPTION, '1');
        }
        if ($fe_page !== null && !empty($out['frontend']['available'])) {
            $actions['website'] = ALTOS_Page_Frontend::SAVE_SETTINGS;
            $out['versions'][ALTOS_Page_Frontend::SETTINGS_OPTION] = ALTOS_UI_Store::version_of(ALTOS_Page_Frontend::SETTINGS_OPTION, ALTOS_Page_Frontend::default_settings());
        }
        if ($uo_page !== null) {
            $actions['updates'] = ALTOS_Page_Update_Optimizer::SAVE_ACTION;
            $out['versions'][ALTOS_Page_Update_Optimizer::OPTION] = ALTOS_UI_Store::version_of(ALTOS_Page_Update_Optimizer::OPTION, []);
        }
        $export_groups = [];
        if (self::page('tools', 'ALTOS_Page_Tools') !== null && class_exists('ALTOS_Transfer', false)) {
            $actions['export'] = ALTOS_Page_Tools::EXPORT_ACTION;
            $export_groups = array_keys(ALTOS_Transfer::group_labels());
        }
        $items = [];
        if ($sugg !== null) {
            $actions['apply'] = ALTOS_Page_Suggestions::APPLY_ACTION;
            $out['versions'][ALTOS_Page_Suggestions::RULES_VERSION] = ALTOS_Page_Suggestions::rules_version();
            $items = $sugg->suggestions();
        }

        $safe = ['on' => false, 'until' => '', 'start' => '', 'stop' => ''];
        if (class_exists('ALTOS_Signed_Access_UI', false) && class_exists('ALTOS_Signed_Access', false)) {
            $expires = ALTOS_Signed_Access::safe_mode_expires($_COOKIE);
            $safe = [
                'on' => $expires > 0,
                'until' => $expires > 0 && function_exists('wp_date') ? (string) wp_date((string) get_option('time_format', 'H:i'), $expires) : '',
                'start' => ALTOS_Signed_Access_UI::op_url('start'),
                'stop' => ALTOS_Signed_Access_UI::op_url('stop'),
            ];
        }

        $out['simple'] = ALTOS_Simple_Mode::overview($out, [
            'adminFiltering' => class_exists('ALTOS_Page_Settings', false) ? ALTOS_Page_Settings::admin_filtering() : true,
            'updates' => !empty($uo['enabled']),
            'suggestions' => $items,
            'safe' => $safe,
            'actions' => $actions,
            'exportGroups' => $export_groups,
        ]);
        return $out;
    }

    /**
     * Top bar (design 01): "Review N suggestions", none without open suggestions. Simple mode (design 20) has no
     * page action.
     */
    public function topbar_actions(string $section, array $data): array {
        $open = (int) ($data['suggestions']['open'] ?? 0);
        $url = (string) ($data['links']['suggestions'] ?? '');
        if ($open <= 0 || $url === '' || ALTOS_Simple_Mode::active()) {
            return [];
        }
        return [[
            /* translators: %d: number of open suggestions */
            'label' => sprintf(_n('Review %d suggestion', 'Review %d suggestions', $open, 'altos'), $open),
            'variant' => 'primary',
            'icon' => 'nav-suggestions',
            'href' => $url,
        ]];
    }

    // -- Links -----------------------------------------------------------------------

    /**
     * Router URLs of the pages the overview links to.
     *
     * @return array<string,string>
     */
    public static function links(): array {
        $url = static function (string $view, string $section = ''): string {
            return class_exists('ALTOS_Admin_App') ? ALTOS_Admin_App::url($view, $section) : '';
        };
        return [
            'adminScreens' => $url('rules'),
            'frontend' => $url('rules', 'frontend'),
            'requestTypes' => $url('rules', 'request-types'),
            'conditions' => $url('rules', 'conditions'),
            'suggestions' => $url('suggestions'),
            'performance' => $url('performance'),
            'dependencies' => $url('tools'),
            'updates' => $url('tools', 'updates'),
            'maintenance' => $url('tools', 'maintenance'),
            'changeLog' => $url('tools', 'changelog'),
        ];
    }

    // -- Sources ---------------------------------------------------------------------

    /**
     * A registered page instance of another page (they own the data methods), null when it is not loaded.
     */
    private static function page(string $id, string $class): ?ALTOS_UI_Page {
        $pages = ALTOS_UI_Page::registered();
        if (isset($pages[$id]) && $pages[$id] instanceof $class) {
            return $pages[$id];
        }
        return class_exists($class, false) ? new $class() : null;
    }

    /** Active plugins (raw list of the core, plus network active ones). */
    private static function active_plugins(): array {
        if (class_exists('SAPM_Core', false)) {
            $core = SAPM_Core::init();
            $files = array_merge($core->get_active_plugins_raw(), array_keys($core->get_sitewide_plugins_raw()));
        } else {
            $files = (array) get_option('active_plugins', []);
        }
        return array_values(array_unique(array_filter(array_map('strval', $files), 'strlen')));
    }

    private static function self_plugin(): string {
        if (defined('SAPM_PLUGIN_FILE') && function_exists('plugin_basename')) {
            return (string) plugin_basename(SAPM_PLUGIN_FILE);
        }
        return 'altos/altos.php';
    }

    /** MU loader state of the Tools page (ALTOS_Page_Tools::loader_status()). */
    private function loader(): array {
        $tools = self::page('tools', 'ALTOS_Page_Tools');
        if ($tools === null || !method_exists($tools, 'loader_status')) {
            return ['state' => 'unknown', 'version' => '', 'pluginVersion' => defined('SAPM_VERSION') ? (string) SAPM_VERSION : '', 'path' => ''];
        }
        $status = $tools->loader_status();
        return [
            'state' => (string) ($status['state'] ?? 'unknown'),
            'version' => (string) ($status['version'] ?? ''),
            'pluginVersion' => (string) ($status['pluginVersion'] ?? ''),
            'path' => (string) ($status['path'] ?? ''),
        ];
    }

    /** Dependency map state, the same checks as the Dependencies page: off, missing, stale or ok. */
    private static function dependency_state(): string {
        if (!class_exists('SAPM_Dependencies')) {
            return 'unknown';
        }
        $deps = SAPM_Dependencies::init();
        if (!$deps->is_cascade_enabled()) {
            return 'off';
        }
        if (!$deps->has_usable_map()) {
            return 'missing';
        }
        return $deps->is_map_stale() ? 'stale' : 'ok';
    }

    /** Update Optimizer: on/off and the freshness check of its page (ALTOS_Page_Update_Optimizer::freshness()). */
    private function update_optimizer(): array {
        $page = self::page('update-optimizer', 'ALTOS_Page_Update_Optimizer');
        if ($page === null) {
            return ['enabled' => false, 'stale' => false, 'ageHours' => null, 'staleHours' => 0];
        }
        if (!class_exists('SAPM_Update_Optimizer')) {
            require_once SAPM_PLUGIN_DIR . 'includes/class-sapm-update-optimizer.php';
        }
        $config = SAPM_Update_Optimizer::get_instance()->get_config();
        $enabled = !empty($config['enabled']);
        if (!$enabled) {
            return ['enabled' => false, 'stale' => false, 'ageHours' => null, 'staleHours' => 0];
        }
        $fresh = $page->freshness();
        return [
            'enabled' => true,
            'stale' => !empty($fresh['stale']),
            'ageHours' => $fresh['ageHours'] ?? null,
            'staleHours' => (int) ($fresh['staleHours'] ?? 0),
        ];
    }

    /**
     * Request types set to Whitelist with no plugin allowed besides ALTOS (only ALTOS and the parents of nothing
     * would load there).
     *
     * @return string[]
     */
    public static function empty_whitelists(): array {
        $stored = get_option('sapm_request_type_rules', []);
        $stored = is_array($stored) ? $stored : [];
        $self = self::self_plugin();
        $out = [];
        foreach (self::TYPES as $type) {
            $rules = isset($stored[$type]) && is_array($stored[$type]) ? $stored[$type] : [];
            if (($rules['_mode'] ?? '') !== 'whitelist') {
                continue;
            }
            $allowed = array_diff(array_map('strval', array_filter((array) ($rules['default_plugins'] ?? []), 'is_scalar')), [$self, '']);
            if (!$allowed) {
                $out[] = $type;
            }
        }
        return $out;
    }

    // -- Performance (daily aggregate) -----------------------------------------------------

    /**
     * KPIs of admin requests over the last DAYS days from SAPM_Perf_Store: load time (wall time of the request,
     * with the share of the plugins), plugins loaded per request, queries, memory, daily medians and the heaviest
     * plugins (file load plus work in hooks), and the screen card from the request log. Three read queries.
     * installed false when the table does not exist yet, samples 0 without data.
     */
    private function perf(array $active): array {
        $empty = ['installed' => false, 'samples' => 0, 'days' => self::DAYS];
        global $wpdb;
        if (!is_object($wpdb) || get_option(SAPM_Perf_Store::SCHEMA_OPTION) !== SAPM_Perf_Store::SCHEMA_VERSION || !class_exists('ALTOS_Page_Performance', false)) {
            return $empty;
        }
        $table = SAPM_Perf_Store::table();
        $since = SAPM_Perf_Store::day_offset(self::DAYS - 1);
        $hist = [];
        for ($i = 0; $i < SAPM_Perf_Store::bucket_count(); $i++) {
            $hist[] = "SUM(h{$i}) AS h{$i}";
        }
        $daily = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT day, SUM(n) AS n, SUM(sum_ms) AS sum_ms, MAX(max_ms) AS max_ms, SUM(sum_incl_ms) AS sum_incl_ms, SUM(sum_hook_ms) AS sum_hook_ms, SUM(sum_queries) AS sum_queries, SUM(sum_mem_kb) AS sum_mem_kb, '
            . implode(', ', $hist) . " FROM {$table} WHERE request_type = %s AND plugin_file = %s AND day >= %s GROUP BY day ORDER BY day", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- table name from the prefix, columns from integer bucket numbers.
            'admin',
            SAPM_Perf_Store::REQUEST_ROW,
            $since
        ), ARRAY_A);
        $plugins = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT plugin_file, SUM(n) AS n, SUM(sum_ms) AS sum_ms, SUM(sum_hook_ms) AS sum_hook_ms, COUNT(DISTINCT screen_key) AS screens FROM {$table} WHERE request_type = %s AND day >= %s GROUP BY plugin_file", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            'admin',
            $since
        ), ARRAY_A);
        $model = self::perf_model($daily, $plugins, $this->plugin_names(), $active);
        if ((int) ($model['samples'] ?? 0) > 0) {
            $starts = self::range_starts();
            // Warm requests of the last 30 days, newest first; SAPM_Perf_Store::REQ_CAP rows per screen and set of
            // plugins at most, so the read stays small.
            $req_table = SAPM_Perf_Store::req_table();
            $requests = (array) $wpdb->get_results($wpdb->prepare(
                "SELECT screen_key, ts, load_hash, wall_ms FROM {$req_table} WHERE request_type = %s AND cold = 0 AND ts >= %s ORDER BY id DESC LIMIT 10000", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from the prefix.
                'admin',
                min($starts)
            ), ARRAY_A);
            $keys = array_unique(array_map(static function ($row) {
                return (string) ($row['screen_key'] ?? '');
            }, $requests));
            $model['screenTimes'] = self::screen_times($requests, self::screen_labels($keys), $starts);
        }
        return $model;
    }

    /** UTC start (Y-m-d H:i:s) of every range of the screen card: rolling 24 hours, 7 and 30 days. */
    public static function range_starts(?int $now = null): array {
        $now = $now ?? time();
        $out = [];
        foreach (self::RANGES as $key => $days) {
            $out[$key] = gmdate('Y-m-d H:i:s', $now - $days * DAY_IN_SECONDS);
        }
        return $out;
    }

    /**
     * Median load time per admin screen for every range (public for the unit test), from the request log.
     *
     * A screen counts only with the requests that loaded the same plugins as its newest request (load_hash), so a
     * rule change starts the screen anew instead of mixing two states. Median and its 95 % interval are exact
     * (SAPM_Perf_Store::median_ci()). Screens with fewer than FEW_MIN samples are left out (counted in
     * hidden), below FULL_MIN they are marked few. Sorted by the time they cost in the range (median times samples),
     * at most SCREEN_ROWS, with the top of the scale (ALTOS_Page_Performance::nice_max()).
     *
     * @param array $rows   Request log rows, newest first (screen_key, ts, load_hash, wall_ms).
     * @param array $labels screen key => label.
     * @param array $starts range => first moment (UTC, Y-m-d H:i:s).
     * @return array<string,array{rows:array,max:float,hidden:int}>
     */
    public static function screen_times(array $rows, array $labels, array $starts): array {
        $current = [];
        foreach ($rows as $row) {
            $key = is_array($row) ? (string) ($row['screen_key'] ?? '') : '';
            if ($key !== '' && !isset($current[$key])) {
                $current[$key] = (string) ($row['load_hash'] ?? '');
            }
        }
        $out = [];
        foreach ($starts as $range => $start) {
            $by = [];
            foreach ($rows as $row) {
                $key = is_array($row) ? (string) ($row['screen_key'] ?? '') : '';
                if ($key === '' || (string) ($row['ts'] ?? '') < (string) $start || (string) ($row['load_hash'] ?? '') !== $current[$key]) {
                    continue;
                }
                $by[$key][] = (float) ($row['wall_ms'] ?? 0);
            }
            $list = [];
            $hidden = 0;
            foreach ($by as $key => $values) {
                $m = SAPM_Perf_Store::median_ci($values);
                if ($m['n'] < self::FEW_MIN) {
                    $hidden++;
                    continue;
                }
                $label = trim((string) ($labels[$key] ?? ''));
                $list[] = [
                    'key' => (string) $key,
                    'label' => $label !== '' ? $label : (string) $key,
                    'p50_ms' => $m['median'],
                    'lo_ms' => $m['lo'],
                    'hi_ms' => $m['hi'],
                    'samples' => $m['n'],
                    'few' => $m['n'] < self::FULL_MIN,
                ];
            }
            usort($list, static function ($a, $b) {
                return [$b['p50_ms'] * $b['samples'], $a['label']] <=> [$a['p50_ms'] * $a['samples'], $b['label']];
            });
            $hidden += max(0, count($list) - self::SCREEN_ROWS);
            $list = array_slice($list, 0, self::SCREEN_ROWS);
            $peak = 0.0;
            foreach ($list as $item) {
                $peak = max($peak, $item['hi_ms']);
            }
            $out[(string) $range] = ['rows' => $list, 'max' => $list ? (float) ALTOS_Page_Performance::nice_max($peak) : 0.0, 'hidden' => $hidden];
        }
        return $out;
    }

    /** Labels of admin screen keys from the screen definitions of the core, else the key itself. */
    private static function screen_labels(array $keys): array {
        $core = class_exists('SAPM_Core', false) ? SAPM_Core::init() : null;
        $defs = $core !== null && method_exists($core, 'get_screen_definitions') && method_exists($core, 'match_screen_definition')
            ? $core->get_screen_definitions()
            : null;
        $out = [];
        foreach ($keys as $key) {
            $key = (string) $key;
            $def = $defs !== null ? $core->match_screen_definition($key) : null;
            $label = $def !== null && isset($defs[$def]['label']) ? trim(wp_strip_all_tags((string) $defs[$def]['label'])) : '';
            $out[$key] = $label !== '' ? $label : $key;
        }
        return $out;
    }

    /** Active protected plugins (SAPM_Database::get_protected_plugins()), null when the list is not available. */
    private static function protected_count(array $active): ?int {
        if (!class_exists('SAPM_Database', false) || !method_exists('SAPM_Database', 'get_protected_plugins')) {
            return null;
        }
        return count(array_intersect(array_keys(SAPM_Database::get_protected_plugins()), $active));
    }

    /** Whole days from $day to $today (both Y-m-d), null without a day. */
    public static function days_since(string $day, string $today): ?int {
        $from = strtotime($day . ' 00:00:00 UTC');
        $to = strtotime($today . ' 00:00:00 UTC');
        if ($day === '' || $from === false || $to === false) {
            return null;
        }
        return max(0, (int) round(($to - $from) / 86400));
    }

    /**
     * Shape the two query results (public for the unit test).
     *
     * @param array $daily   Request rows per day (day, n, sums, histogram).
     * @param array $plugins Rows per plugin file over the window ('' = the request rows), with screens.
     * @param array $names   plugin file => name.
     * @param array $active  Active plugin files now. When given, plugins loaded per request counts only these (a
     *                       plugin deactivated since it was sampled is not one of the active ones), so it can never
     *                       exceed the number of active plugins it is shown against.
     */
    public static function perf_model(array $daily, array $plugins, array $names, array $active = []): array {
        $summary = ALTOS_Page_Performance::summary($daily);
        if ($summary === null) {
            return ['installed' => true, 'samples' => 0, 'days' => self::DAYS];
        }
        $series = ALTOS_Page_Performance::daily_series($daily, self::SPARK_DAYS);
        $active_set = $active ? array_flip(array_map('strval', $active)) : null;
        $request_n = 0;
        $screens = 0;
        $loads = 0;
        $top = [];
        foreach ($plugins as $row) {
            $file = (string) ($row['plugin_file'] ?? '');
            $n = (int) ($row['n'] ?? 0);
            if ($n <= 0) {
                continue;
            }
            if ($file === SAPM_Perf_Store::REQUEST_ROW) {
                $request_n = $n;
                $screens = (int) ($row['screens'] ?? 0);
                continue;
            }
            if ($active_set !== null && !isset($active_set[$file])) {
                continue;
            }
            $loads += $n;
            $top[] = [
                'file' => $file,
                'name' => $names[$file] ?? ALTOS_Page_Performance::name_from_file($file),
                'avg_ms' => round((float) ($row['sum_ms'] ?? 0) / $n, 1),
                'hook_ms' => round((float) ($row['sum_hook_ms'] ?? 0) / $n, 1),
                'screens' => (int) ($row['screens'] ?? 0),
                'samples' => $n,
            ];
        }
        usort($top, static function ($a, $b) {
            return [$b['avg_ms'], $a['name']] <=> [$a['avg_ms'], $b['name']];
        });
        $request_n = $request_n > 0 ? $request_n : (int) $summary['samples'];
        // Time of all plugins per request (file load plus hooks) next to the wall time of the request.
        $sum_n = 0;
        $sum_plugins = 0.0;
        $sum_hooks = 0.0;
        foreach ($daily as $row) {
            $sum_n += (int) ($row['n'] ?? 0);
            $sum_plugins += (float) ($row['sum_incl_ms'] ?? 0) + (float) ($row['sum_hook_ms'] ?? 0);
            $sum_hooks += (float) ($row['sum_hook_ms'] ?? 0);
        }

        $last = '';
        foreach ($daily as $row) {
            if ((int) ($row['n'] ?? 0) > 0 && (string) ($row['day'] ?? '') > $last) {
                $last = (string) $row['day'];
            }
        }

        return [
            'installed' => true,
            'samples' => (int) $summary['samples'],
            'lastDay' => $last,
            'days' => self::DAYS,
            'daysWithData' => (int) $summary['days'],
            'p50_ms' => (float) $summary['p50_ms'],
            'avg_ms' => (float) $summary['avg_ms'],
            'avg_queries' => (float) $summary['avg_queries'],
            'avg_mem_mb' => $summary['avg_mem_mb'],
            // Average of the currently active plugins that loaded on a sampled request. Each plugin row counts at
            // most once per request, so this stays at or below the active count; the clamp guards odd data.
            'pluginsLoaded' => $request_n > 0
                ? round($active_set !== null ? min((float) count($active_set), $loads / $request_n) : $loads / $request_n, 1)
                : 0.0,
            'screens' => $screens,
            'pluginsMs' => $sum_n > 0 ? round($sum_plugins / $sum_n, 1) : 0.0,
            'hooksMs' => $sum_n > 0 ? round($sum_hooks / $sum_n, 1) : 0.0,
            'daily' => array_map(static function ($d) {
                return ['day' => (string) $d['day'], 'n' => (int) $d['n'], 'p50_ms' => (float) $d['p50_ms']];
            }, $series),
            'top' => array_slice($top, 0, self::TOP),
        ];
    }

    // -- Frontend ------------------------------------------------------------------

    /**
     * Frontend optimizer from the data of the Frontend page: on/off, plugins loaded on average per page type by the
     * page type rules (protected plugins count as loaded), page types with own rules, and the page types whose own
     * rules do not take effect with pretty permalinks.
     */
    private function frontend_state(int $active): array {
        $page = self::page('frontend', 'ALTOS_Page_Frontend');
        $data = $page !== null ? $page->data('frontend') : [];
        if (empty($data['available'])) {
            return ['available' => false, 'enabled' => false, 'contexts' => 0, 'withRules' => 0, 'loaded' => null, 'late' => []];
        }
        return self::frontend_model($data, $active);
    }

    /**
     * Shape the view model of the Frontend page (public for the unit test).
     */
    public static function frontend_model(array $data, int $active): array {
        $rules = is_array($data['rules'] ?? null) ? $data['rules'] : [];
        $contexts = is_array($data['contexts'] ?? null) ? $data['contexts'] : [];
        $plugins = is_array($data['plugins'] ?? null) ? $data['plugins'] : [];
        $protected = is_array($data['protected'] ?? null) ? $data['protected'] : [];
        $enabled = !empty($data['settings']['enabled']);

        $with_rules = [];
        foreach (array_keys($contexts) as $ctx) {
            $entry = isset($rules[$ctx]) && is_array($rules[$ctx]) ? $rules[$ctx] : [];
            if (isset($entry['_mode']) || !empty($entry['disabled_plugins']) || !empty($entry['enabled_plugins'])) {
                $with_rules[] = (string) $ctx;
            }
        }

        $loaded = null;
        if ($enabled && $contexts && $plugins) {
            $sum = 0;
            foreach (array_keys($contexts) as $ctx) {
                $keep = array_flip(array_map('strval', (array) ($protected[$ctx] ?? [])));
                foreach ($plugins as $plugin) {
                    $file = (string) ($plugin['file'] ?? '');
                    if (isset($keep[$file]) || ALTOS_Page_Frontend::effect($rules, (string) $ctx, $file) === 'loads') {
                        $sum++;
                    }
                }
            }
            $loaded = round($sum / count($contexts), 1);
        }

        $late = [];
        foreach (array_intersect((array) ($data['lateContexts'] ?? []), $with_rules) as $ctx) {
            $late[] = (string) ($contexts[$ctx]['label'] ?? $ctx);
        }

        return [
            'available' => true,
            'enabled' => $enabled,
            'contexts' => count($contexts),
            'withRules' => count($with_rules),
            'loaded' => $loaded,
            'of' => $plugins ? count($plugins) : $active,
            'late' => $enabled ? $late : [],
        ];
    }

    // -- Rules ---------------------------------------------------------------------

    /**
     * Stored rule counts: admin screen rules (Enable, Defer, Block entries) and screens with own rules, frontend
     * page type entries, request types with a mode other than Load all, active conditions.
     */
    public static function rule_counts(array $frontend): array {
        $option = defined('SAPM_OPTION_KEY') ? (string) SAPM_OPTION_KEY : 'sapm_plugin_rules';
        $admin = get_option($option, []);
        $admin_rules = 0;
        $admin_screens = 0;
        foreach (is_array($admin) ? $admin : [] as $screen => $entries) {
            if (!is_array($entries)) {
                continue;
            }
            $count = 0;
            foreach ($entries as $plugin => $state) {
                if (strpos((string) $plugin, '_') !== 0 && in_array($state, ['enabled', 'disabled', 'defer'], true)) {
                    $count++;
                }
            }
            $admin_rules += $count;
            $admin_screens += $count > 0 ? 1 : 0;
        }

        $fe = get_option('sapm_frontend_rules', []);
        $fe_rules = 0;
        foreach (is_array($fe) ? $fe : [] as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            foreach (['disabled_plugins', 'enabled_plugins'] as $list) {
                $fe_rules += count(array_diff(array_map('strval', array_filter((array) ($entry[$list] ?? []), 'is_scalar')), ['*', '']));
            }
        }

        $types = get_option('sapm_request_type_rules', []);
        $types_on = 0;
        foreach (self::TYPES as $type) {
            $mode = is_array($types) && isset($types[$type]['_mode']) ? (string) $types[$type]['_mode'] : 'passthrough';
            $types_on += in_array($mode, ['whitelist', 'blacklist'], true) ? 1 : 0;
        }

        $conditions = get_option('sapm_conditional_rules', []);
        $cond_total = 0;
        $cond_active = 0;
        foreach (is_array($conditions) ? $conditions : [] as $rule) {
            if (is_array($rule)) {
                $cond_total++;
                $cond_active += !empty($rule['enabled']) ? 1 : 0;
            }
        }

        return [
            'total' => $admin_rules + $fe_rules,
            'admin' => $admin_rules,
            'adminScreens' => $admin_screens,
            'frontend' => $fe_rules,
            'frontendTypes' => (int) ($frontend['withRules'] ?? 0),
            'frontendContexts' => (int) ($frontend['contexts'] ?? 0),
            'requestTypes' => $types_on,
            'requestTypesTotal' => count(self::TYPES),
            'conditions' => $cond_active,
            'conditionsTotal' => $cond_total,
        ];
    }

    // -- Suggestions -----------------------------------------------------------------

    /**
     * Open suggestions of the engine (ALTOS_Page_Suggestions::suggestions()), cached for ten minutes per version of
     * the rules, so applying a suggestion or changing a rule shows fresh counts at once.
     */
    public function suggestion_counts(): array {
        $page = self::page('suggestions', 'ALTOS_Page_Suggestions');
        if ($page === null) {
            return ['available' => false, 'open' => 0, 'high' => 0, 'highSavings' => 0.0];
        }
        // Dismissed suggestions (N17) are not open: a dismissal or restore also refreshes the counts.
        // "|share" keeps counts cached by 2.0.0 (savings summed over screens and request types) from being shown.
        $key = ALTOS_Page_Suggestions::rules_version() . '|share'
            . (defined('ALTOS_Page_Suggestions::DISMISSED_OPTION') ? '|' . ALTOS_UI_Store::version_of(ALTOS_Page_Suggestions::DISMISSED_OPTION, []) : '');
        $cached = get_transient(self::SUGGESTIONS_TRANSIENT);
        if (is_array($cached) && ($cached['key'] ?? '') === $key && isset($cached['counts']) && is_array($cached['counts'])) {
            return $cached['counts'];
        }
        $counts = self::count_suggestions(ALTOS_Page_Suggestions::with_shares($page->suggestions()));
        set_transient(self::SUGGESTIONS_TRANSIENT, ['key' => $key, 'counts' => $counts], 10 * MINUTE_IN_SECONDS);
        return $counts;
    }

    /**
     * Counts of a suggestion list: open (Apply would store a rule), high confidence among them, and the saving
     * per admin request of the open high-confidence screen blocks (share_ms, see ALTOS_Page_Suggestions::with_shares()).
     */
    public static function count_suggestions(array $items): array {
        $open = 0;
        $high = 0;
        $savings = 0.0;
        foreach ($items as $item) {
            if (!is_array($item) || ($item['status'] ?? '') !== 'open') {
                continue;
            }
            $open++;
            if (($item['level'] ?? '') === 'high') {
                $high++;
                if (($item['action'] ?? '') === 'block' && ($item['kind'] ?? '') === 'screen') {
                    $savings += (float) ($item['share_ms'] ?? 0);
                }
            }
        }
        return ['available' => true, 'open' => $open, 'high' => $high, 'highSavings' => round($savings, 1)];
    }

    // -- Setup and attention -----------------------------------------------------------

    /**
     * Setup steps: loader running, samples collected, suggestions reviewed, frontend optimizer (optional).
     */
    public static function setup(array $loader, array $perf, array $suggestions, array $frontend): array {
        $steps = [
            'loader' => ($loader['state'] ?? '') === 'ok',
            'sampling' => (int) ($perf['samples'] ?? 0) > 0,
            'suggestions' => (int) ($perf['samples'] ?? 0) > 0 && (int) ($suggestions['open'] ?? 0) === 0,
            'frontend' => !empty($frontend['enabled']),
        ];
        return ['steps' => $steps, 'done' => count(array_filter($steps)), 'total' => count($steps)];
    }

    /**
     * "Needs your attention": only conditions that hold right now. Each item: id, tone (danger, warn, info),
     * icon, title, text, action label and the link to the page that fixes it.
     *
     * @param array $s loader, deps, suggestions, whitelists, uo, frontend.
     * @return array<int,array<string,string>>
     */
    public static function attention(array $s): array {
        $links = self::links();
        $items = [];
        $loader = (array) ($s['loader'] ?? []);
        $state = (string) ($loader['state'] ?? '');
        if ($state === 'missing') {
            $items[] = [
                'id' => 'loader-missing',
                'tone' => 'danger',
                'icon' => 'warn',
                'title' => __('The MU loader is not installed', 'altos'),
                'text' => __('Without it every plugin loads on every screen and your rules are not applied.', 'altos'),
                'action' => __('Install loader', 'altos'),
                'url' => $links['maintenance'],
            ];
        } elseif ($state === 'outdated') {
            $items[] = [
                'id' => 'loader-outdated',
                'tone' => 'warn',
                'icon' => 'warn',
                'title' => __('The MU loader is outdated', 'altos'),
                'text' => sprintf(
                    /* translators: 1: version of the installed loader, 2: version of ALTOS */
                    __('The installed loader is version %1$s, ALTOS is version %2$s. Reinstall it so the rules run with the current code.', 'altos'),
                    (string) ($loader['version'] ?? '') !== '' ? (string) $loader['version'] : __('unknown', 'altos'),
                    (string) ($loader['pluginVersion'] ?? '')
                ),
                'action' => __('Reinstall loader', 'altos'),
                'url' => $links['maintenance'],
            ];
        } elseif ($state === 'inactive') {
            $items[] = [
                'id' => 'loader-inactive',
                'tone' => 'warn',
                'icon' => 'warn',
                'title' => __('The MU loader did not run', 'altos'),
                'text' => __('The loader file is in place but did not run on this request, so plugins were not filtered.', 'altos'),
                'action' => __('Check loader', 'altos'),
                'url' => $links['maintenance'],
            ];
        }

        $deps = (string) ($s['deps'] ?? '');
        if ($deps === 'missing') {
            $items[] = [
                'id' => 'deps-missing',
                'tone' => 'warn',
                'icon' => 'branch',
                'title' => __('The dependency map is missing', 'altos'),
                'text' => __('ALTOS does not know which add-ons need which parent plugin, so it never blocks a parent plugin until the map is built.', 'altos'),
                'action' => __('Build map', 'altos'),
                'url' => $links['dependencies'],
            ];
        } elseif ($deps === 'stale') {
            $items[] = [
                'id' => 'deps-stale',
                'tone' => 'info',
                'icon' => 'branch',
                'title' => __('The dependency map is outdated', 'altos'),
                'text' => __('Plugins changed since the map was built. It is rebuilt automatically, or you can rebuild it now.', 'altos'),
                'action' => __('Rebuild map', 'altos'),
                'url' => $links['dependencies'],
            ];
        }

        $sugg = (array) ($s['suggestions'] ?? []);
        $high = (int) ($sugg['high'] ?? 0);
        if ($high > 0) {
            $savings = (float) ($sugg['highSavings'] ?? 0);
            $open = (int) ($sugg['open'] ?? 0);
            $text = sprintf(
                /* translators: %d: number of open suggestions */
                _n('%d open suggestion in total.', '%d open suggestions in total.', $open, 'altos'),
                $open
            );
            if ($savings > 0) {
                $text .= ' ' . sprintf(
                    /* translators: %s: time in milliseconds */
                    __('The high-confidence blocks on admin screens save about %s ms per admin request.', 'altos'),
                    self::num($savings, $savings < 10 ? 1 : 0)
                );
            }
            $items[] = [
                'id' => 'suggestions-high',
                'tone' => 'info',
                'icon' => 'bulb',
                /* translators: %d: number of suggestions */
                'title' => sprintf(_n('%d high-confidence suggestion is ready', '%d high-confidence suggestions are ready', $high, 'altos'), $high),
                'text' => $text,
                'action' => __('Review', 'altos'),
                'url' => $links['suggestions'],
            ];
        }

        $labels = [
            'ajax' => __('AJAX', 'altos'),
            'rest' => __('REST API', 'altos'),
            'cron' => __('WP-Cron', 'altos'),
            'cli' => __('WP-CLI', 'altos'),
        ];
        $empty = array_values(array_intersect(self::TYPES, (array) ($s['whitelists'] ?? [])));
        if ($empty) {
            $names = [];
            foreach ($empty as $type) {
                $names[] = $labels[$type];
            }
            $items[] = [
                'id' => 'whitelist-empty',
                'tone' => 'danger',
                'icon' => 'arrows',
                'title' => sprintf(
                    /* translators: %s: request types, for example "AJAX, REST API" */
                    _n('Whitelist with no plugin allowed: %s', 'Whitelists with no plugin allowed: %s', count($empty), 'altos'),
                    implode(', ', $names)
                ),
                'text' => __('Only ALTOS loads on these requests, which can break features that use them. Allow the plugins they need or switch to Load all.', 'altos'),
                'action' => __('Fix request types', 'altos'),
                'url' => $links['requestTypes'],
            ];
        }

        $uo = (array) ($s['uo'] ?? []);
        if (!empty($uo['enabled']) && !empty($uo['stale'])) {
            $age = $uo['ageHours'] ?? null;
            $items[] = [
                'id' => 'updates-stale',
                'tone' => 'warn',
                'icon' => 'refresh',
                'title' => __('Update data is stale', 'altos'),
                'text' => $age === null
                    ? __('The Update Optimizer has never checked for plugin updates, so the update counts may be missing.', 'altos')
                    : sprintf(
                        /* translators: 1: hours since the last check, 2: hours after which the data is stale */
                        __('The last plugin update check was %1$s hours ago, the limit is %2$d hours. Check the schedule or run a check now.', 'altos'),
                        self::num((float) $age, 0),
                        (int) ($uo['staleHours'] ?? 0)
                    ),
                'action' => __('Open Update Optimizer', 'altos'),
                'url' => $links['updates'],
            ];
        }

        $late = (array) ($s['frontend']['late'] ?? []);
        if ($late) {
            $items[] = [
                'id' => 'frontend-late',
                'tone' => 'warn',
                'icon' => 'globe',
                'title' => __('Some frontend rules do not take effect', 'altos'),
                'text' => sprintf(
                    /* translators: %s: list of page types */
                    __('With pretty permalinks the page type is not known yet when plugins load, so the rules of these page types are not applied: %s.', 'altos'),
                    implode(', ', array_map('strval', $late))
                ),
                'action' => __('Open frontend rules', 'altos'),
                'url' => $links['frontend'],
            ];
        }

        // Problems first, the order above within a tone (explicit index: usort is not stable before PHP 8).
        $order = ['danger' => 0, 'warn' => 1, 'info' => 2];
        foreach ($items as $i => $item) {
            $items[$i]['_pos'] = $i;
        }
        usort($items, static function ($a, $b) use ($order) {
            return [$order[$a['tone']], $a['_pos']] <=> [$order[$b['tone']], $b['_pos']];
        });
        foreach ($items as $i => $item) {
            unset($items[$i]['_pos']);
        }
        return $items;
    }

    // -- Change log ------------------------------------------------------------------

    /**
     * Latest entries of the change log (ALTOS_Change_Log::query()); the stored values only make the sentence.
     */
    private function recent_changes(): array {
        if (!class_exists('ALTOS_Change_Log') || !method_exists('ALTOS_Change_Log', 'is_installed') || !ALTOS_Change_Log::is_installed()) {
            return ['installed' => false, 'items' => []];
        }
        $result = ALTOS_Change_Log::query(['per_page' => self::TOP]);
        return ['installed' => true, 'items' => self::change_items((array) ($result['items'] ?? []), time())];
    }

    /**
     * Shape change log rows: sentence of the change (ALTOS_Change_Summary), label of the option, area, source, user
     * and time (public for the unit test).
     */
    public static function change_items(array $rows, int $now): array {
        $users = [];
        $out = [];
        $summary = class_exists('ALTOS_Change_Summary');
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $time = strtotime((string) ($row['created_at'] ?? '') . ' UTC');
            $uid = (int) ($row['user_id'] ?? 0);
            if ($uid > 0 && !isset($users[$uid])) {
                $user = function_exists('get_userdata') ? get_userdata($uid) : false;
                $users[$uid] = $user && isset($user->display_name) ? (string) $user->display_name : '';
            }
            $label = self::option_label((string) ($row['option_name'] ?? ''));
            if ($summary) {
                $when = $time !== false ? ALTOS_Change_Summary::when($time, $now) : '';
            } else {
                $when = $time !== false && function_exists('human_time_diff')
                    /* translators: %s: time span like "3 hours" */
                    ? sprintf(__('%s ago', 'altos'), human_time_diff($time, $now))
                    : '';
            }
            $out[] = [
                'id' => (int) ($row['id'] ?? 0),
                'label' => $label,
                'summary' => $summary ? ALTOS_Change_Summary::text($row) : $label,
                'summarySimple' => $summary ? ALTOS_Change_Summary::text($row, true) : $label,
                'area' => $summary ? ALTOS_Change_Summary::area($row) : self::source_label((string) ($row['source'] ?? '')),
                'note' => (string) ($row['note'] ?? ''),
                'action' => (string) ($row['action'] ?? ''),
                'source' => self::source_label((string) ($row['source'] ?? '')),
                'sourceKey' => (string) ($row['source'] ?? ''),
                'option' => (string) ($row['option_name'] ?? ''),
                'canUndo' => !empty($row['can_undo']) && class_exists('ALTOS_Page_Change_Log') && ALTOS_Page_Change_Log::undo_allowed((string) ($row['option_name'] ?? '')),
                'user' => $uid > 0 ? $users[$uid] : '',
                'time' => $time !== false ? $time : 0,
                'when' => $when,
            ];
        }
        return $out;
    }

    public static function option_label(string $option): string {
        $labels = [
            'sapm_plugin_rules' => __('Admin screen rules', 'altos'),
            'sapm_mode' => __('Sampling mode', 'altos'),
            'sapm_admin_filtering' => __('Speed up the admin', 'altos'),
            'sapm_request_type_rules' => __('Request type rules', 'altos'),
            'sapm_conditional_rules' => __('Conditions', 'altos'),
            'sapm_frontend_rules' => __('Frontend rules', 'altos'),
            'sapm_frontend_settings' => __('Frontend settings', 'altos'),
            'sapm_frontend_asset_rules' => __('Frontend asset rules', 'altos'),
            'sapm_update_optimizer_config' => __('Update Optimizer settings', 'altos'),
            'sapm_cascade_blocking_enabled' => __('Dependency cascade', 'altos'),
            'sapm_perf_enabled' => __('Performance tracking', 'altos'),
            'sapm_perf_frontend_enabled' => __('Frontend performance tracking', 'altos'),
            'sapm_request_type_sampling_enabled' => __('Request type sampling', 'altos'),
            'sapm_request_type_sampling_rate' => __('Request type sampling rate', 'altos'),
            'sapm_frontend_sampling_rate' => __('Frontend sampling rate', 'altos'),
            'sapm_mu_consent' => __('MU loader', 'altos'),
            'sapm_logic_fixes' => __('Logic fixes', 'altos'),
            'altos_network_rules' => __('Network rules', 'altos'),
            'altos_network_enforced' => __('Network rule locks', 'altos'),
        ];
        return $labels[$option] ?? $option;
    }

    public static function source_label(string $source): string {
        $labels = [
            'ui' => __('ALTOS admin', 'altos'),
            'ajax' => __('Classic settings', 'altos'),
            'rest' => __('REST API', 'altos'),
            'cli' => __('WP-CLI', 'altos'),
            'import' => __('Import', 'altos'),
            'cron' => __('Scheduled task', 'altos'),
            'undo' => __('Undo', 'altos'),
            'migration' => __('Update', 'altos'),
            'system' => __('System', 'altos'),
            'network' => __('Network', 'altos'),
            'ai' => __('AI assistant', 'altos'),
        ];
        return $labels[$source] ?? $source;
    }

    // -- Helpers ---------------------------------------------------------------------

    /** @return array<string,string> plugin file => name from the plugin headers */
    private function plugin_names(): array {
        if ($this->names !== null) {
            return $this->names;
        }
        if (!function_exists('get_plugins') && defined('ABSPATH') && is_readable(ABSPATH . 'wp-admin/includes/plugin.php')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $this->names = [];
        foreach (function_exists('get_plugins') ? (array) get_plugins() : [] as $file => $header) {
            $name = is_array($header) ? trim(wp_strip_all_tags((string) ($header['Name'] ?? ''))) : '';
            if ($name !== '') {
                $this->names[(string) $file] = $name;
            }
        }
        return $this->names;
    }

    /** Number in the site locale. */
    public static function num(float $value, int $decimals = 0): string {
        return function_exists('number_format_i18n') ? (string) number_format_i18n($value, $decimals) : number_format($value, $decimals);
    }
}

ALTOS_UI_Page::register(new ALTOS_Page_Overview());
