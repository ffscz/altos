<?php
/**
 * ALTOS page: Suggestions. Rule suggestions of the sampling engine (SAPM_Database::generate_auto_rules()) with the
 * evidence behind each one, Apply through ALTOS_UI_Store (change log, optimistic lock) and the automatic mode switch.
 *
 * @package ALTOS
 */

if (!defined('ABSPATH')) {
    exit;
}

final class ALTOS_Page_Suggestions extends ALTOS_UI_Page {

    public const APPLY_ACTION = 'altos_suggestions_apply';
    public const MODE_ACTION = 'altos_suggestions_mode';
    public const EXPORT_ACTION = 'altos_suggestions_export';
    public const DISMISS_ACTION = 'altos_suggestions_dismiss';
    public const SAMPLE_ACTION = 'altos_suggestions_new_sample';

    /** Dismissed suggestions (N17): suggestion id => time of the dismissal. Not autoloaded. */
    public const DISMISSED_OPTION = 'altos_dismissed_suggestions';

    /** Most dismissals kept; the oldest are dropped beyond this. */
    public const MAX_DISMISSED = 1000;

    public const MODE_OPTION = 'sapm_mode';
    public const RULES_OPTION = 'sapm_plugin_rules';
    public const TYPE_OPTION = 'sapm_request_type_rules';

    /** Key of the combined version of both rule options in the view model versions. */
    public const RULES_VERSION = 'rules';

    /** Lowest score listed: the default of the 1.x suggestions list. */
    public const MIN_SCORE = 0.5;
    /** Medium from this score: SAPM_Core::AUTO_CONFIDENCE_THRESHOLD (unit test checks they match). */
    public const MEDIUM = 0.7;
    /** High from this score: the score of a known safe pattern in SAPM_Database::generate_auto_rules(). */
    public const HIGH = 0.9;

    public const TYPES = ['ajax', 'rest', 'cron', 'cli'];

    private const STATS_TRANSIENT = 'altos_suggestions_stats';

    /** @var array|null Suggestions built in this request */
    private $built = null;

    /** @var array|null Sampled admin screens of this request */
    private static $screens = null;

    /** @var array<string,int>|null Sampled requests per request type of this request */
    private static $type_requests = null;

    public function id(): string {
        return 'suggestions';
    }

    public function title(): string {
        return __('Suggestions', 'altos');
    }

    public function data(string $section = ''): array {
        $items = $this->suggestions();
        $plans = $this->group_plans($items);
        foreach ($items as $i => $item) {
            $items[$i]['groupPlan'] = $plans[$item['id']] ?? null;
        }
        $sampling = self::sampling();
        $items = self::with_shares($items);
        $counts = ['open' => 0, 'applied' => 0, 'dismissed' => 0, 'high' => 0];
        $savings = 0.0;
        $by_type = array_fill_keys(self::TYPES, 0.0);
        foreach ($items as $item) {
            if ($item['status'] === 'applied' || $item['status'] === 'dismissed') {
                $counts[$item['status']]++;
                continue;
            }
            $counts['open']++;
            if ($item['status'] === 'open') {
                if ($item['level'] === 'high') {
                    $counts['high']++;
                }
                if ($item['kind'] === 'type') {
                    $by_type[$item['where']] = ($by_type[$item['where']] ?? 0.0) + $item['share_ms'];
                } else {
                    $savings += $item['share_ms'];
                }
            }
        }
        $type_savings = [];
        foreach ($by_type as $type => $ms) {
            $type_savings[] = ['type' => $type, 'label' => self::type_label($type), 'ms' => round($ms, 1)];
        }

        return [
            'mode' => self::mode(),
            'sampling' => $sampling,
            'thresholds' => ['high' => self::HIGH, 'medium' => self::MEDIUM, 'low' => self::MIN_SCORE, 'samples' => self::min_samples(), 'floor' => self::LOW_FLOOR],
            'counts' => $counts,
            'savings' => round($savings, 1),
            'typeSavings' => $type_savings,
            'items' => $items,
            'applyAction' => self::APPLY_ACTION,
            'modeAction' => self::MODE_ACTION,
            'exportAction' => self::EXPORT_ACTION,
            'dismissAction' => self::DISMISS_ACTION,
            'sampleAction' => self::SAMPLE_ACTION,
            'text' => [
                'sampleTitle' => __('Start a new sample?', 'altos'),
                'sampleText' => __('Deletes the sampled requests behind the suggestions. Sampling starts over with the next admin requests. Your rules stay as they are.', 'altos'),
                'sampleButton' => __('Start a new sample', 'altos'),
                /* translators: %d: number of suggestions */
                'open' => __('Open %d', 'altos'),
                /* translators: %d: number of suggestions */
                'applied' => __('Applied %d', 'altos'),
                /* translators: %d: number of suggestions */
                'dismissed' => __('Dismissed %d', 'altos'),
                /* translators: %d: number of open high-confidence suggestions */
                'high' => __('Apply %d high-confidence', 'altos'),
                /* translators: %s: time in milliseconds */
                'ms' => __('%s ms', 'altos'),
                /* translators: %d: number of suggestions */
                'confirmTitle' => __('Apply %d suggestions?', 'altos'),
                'confirmText' => __('The rules are stored right away and recorded in the change log.', 'altos'),
                'confirmButton' => __('Apply', 'altos'),
                'conflict' => __('The rules were changed somewhere else in the meantime. Reload the page to see the current suggestions.', 'altos'),
                'reload' => __('Reload', 'altos'),
                /* translators: %s: reason */
                'skipped' => __('Not applied: %s', 'altos'),
                'exported' => __('Rules file downloaded. Import it on the production site in Tools > Maintenance.', 'altos'),
                'groupButton' => __('Apply to group', 'altos'),
            ],
            'versions' => [
                self::RULES_VERSION => self::rules_version(),
                self::MODE_OPTION => ALTOS_UI_Store::version_of(self::MODE_OPTION, 'manual'),
                self::DISMISSED_OPTION => ALTOS_UI_Store::version_of(self::DISMISSED_OPTION, []),
            ],
        ];
    }

    public function ajax_actions(): array {
        return [
            self::APPLY_ACTION => [$this, 'apply'],
            self::MODE_ACTION => [$this, 'save_mode'],
            self::EXPORT_ACTION => [$this, 'export'],
            self::DISMISS_ACTION => [$this, 'dismiss'],
            self::SAMPLE_ACTION => [$this, 'new_sample'],
        ];
    }

    /**
     * Top bar (design 06): Export for production as a menu (applied suggestions or all rules) and Apply N
     * high-confidence, hidden while there is nothing to apply (view-suggestions.js keeps the count current).
     */
    public function show_actions_menu(string $section, array $data): bool {
        return false;
    }

    public function topbar_actions(string $section, array $data): array {
        $high = (int) ($data['counts']['high'] ?? 0);
        return [
            [
                'type' => 'menu',
                'label' => __('Export for production', 'altos'),
                'attrs' => ['id' => 'altos-sugg-export'],
                'items' => [
                    [
                        'label' => __('Applied suggestions', 'altos'),
                        'description' => __('Only the rules applied here, added to the rules of the other site', 'altos'),
                        'attrs' => ['data-sugg-export' => 'applied'],
                    ],
                    [
                        'label' => __('All rules', 'altos'),
                        'description' => __('Admin screens, frontend, request types and conditions', 'altos'),
                        'attrs' => ['data-sugg-export' => 'all'],
                    ],
                ],
            ],
            [
                /* translators: %d: number of open high-confidence suggestions */
                'label' => sprintf(__('Apply %d high-confidence', 'altos'), $high),
                'variant' => 'primary',
                'icon' => 'top-apply',
                'attrs' => ['data-sugg-apply-high' => '1', 'disabled' => $high <= 0, 'hidden' => $high <= 0],
            ],
        ];
    }

    /**
     * Start a new sample (POST "confirm" = "sample"): deletes the sampled requests of the suggestion engine
     * (SAPM_Database::clear_sampling_data(), the same call as Tools > Delete measurements) and the cached stats.
     * The rules are not touched, so there is no lock.
     *
     * @return array|WP_Error
     */
    public function new_sample() {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce is checked by the AJAX dispatcher.
        $confirm = isset($_POST['confirm']) && is_string($_POST['confirm']) ? sanitize_key(wp_unslash($_POST['confirm'])) : '';
        if ($confirm !== 'sample') {
            return new WP_Error('bad_request', __('The request is not valid. Reload the page and try again.', 'altos'), ['status' => 400]);
        }
        if (!class_exists('SAPM_Database') || !method_exists('SAPM_Database', 'clear_sampling_data')) {
            return new WP_Error('unavailable', __('The samples cannot be deleted from here. Reload the page and try again.', 'altos'), ['status' => 500]);
        }
        if (!SAPM_Database::clear_sampling_data()) {
            return new WP_Error('delete_failed', __('The samples could not be deleted. Try again later.', 'altos'), ['status' => 500]);
        }
        delete_transient(self::STATS_TRANSIENT);
        $this->forget();
        return [
            'changed' => true,
            'message' => __('Samples deleted. A new sample starts with the next admin requests.', 'altos'),
        ];
    }

    // -- Data -------------------------------------------------------------------

    public static function mode(): string {
        return get_option(self::MODE_OPTION, 'manual') === 'auto' ? 'auto' : 'manual';
    }

    /** Samples a suggestion needs on its screen or request type before it can be High (PLAN R4). */
    public static function min_samples(): int {
        return class_exists('SAPM_Perf_Store') ? (int) SAPM_Perf_Store::DEFAULT_TARGET : 20;
    }

    /** Below this many sampled requests on its screen or request type a suggestion is at most Low. */
    public const LOW_FLOOR = 5;

    /** Days of the sample counts on this page, the Overview and Admin screens. */
    public const DAYS = 30;

    /**
     * Confidence in words from the score and the sampled requests of the screen or request type behind it.
     * High needs the score and min_samples() requests, Medium LOW_FLOOR requests; a risky plugin (content types,
     * builder add-on) is always Low. The engine caps its scores the same way (SAPM_Database::cap_confidence()).
     */
    public static function level(float $score, int $samples, bool $risky = false): string {
        if ($risky || $samples < self::LOW_FLOOR) {
            return 'low';
        }
        if ($score >= self::HIGH && $samples >= self::min_samples()) {
            return 'high';
        }
        return $score >= self::MEDIUM ? 'medium' : 'low';
    }

    /** Combined version of both rule options Apply writes. */
    public static function rules_version(): string {
        return md5(ALTOS_UI_Store::version_of(self::RULES_OPTION, []) . '|' . ALTOS_UI_Store::version_of(self::TYPE_OPTION, []));
    }

    /** Localised number (number_format_i18n() of WordPress). */
    public static function num($value, int $decimals = 0): string {
        return function_exists('number_format_i18n') ? (string) number_format_i18n((float) $value, $decimals) : number_format((float) $value, $decimals);
    }

    public static function type_label(string $type): string {
        $labels = [
            'ajax' => __('AJAX requests', 'altos'),
            'rest' => __('REST API requests', 'altos'),
            'cron' => __('WP-Cron', 'altos'),
            'cli' => __('WP-CLI', 'altos'),
        ];
        return $labels[$type] ?? $type;
    }

    public static function type_mode_label(string $mode): string {
        $labels = [
            'passthrough' => __('Load all', 'altos'),
            'blacklist' => __('Blacklist', 'altos'),
            'whitelist' => __('Whitelist', 'altos'),
        ];
        return $labels[$mode] ?? $mode;
    }

    /**
     * Sampling summary for the automatic mode card (SAPM_Database::get_stats(), cached: it reads information_schema).
     */
    private static function sampling(): array {
        $stats = self::stats();
        $types = self::type_requests();
        $type_total = 0;
        foreach (self::TYPES as $type) {
            $type_total += (int) ($types[$type] ?? 0);
        }
        $screens = self::admin_screens();
        $ready = 0;
        foreach ($screens as $plugins) {
            if (self::screen_samples($plugins) >= self::min_samples()) {
                $ready++;
            }
        }
        $rate = class_exists('SAPM_Perf_Store') ? SAPM_Perf_Store::sample_rate('admin') : 20;
        return [
            // Sampled admin requests in the last DAYS days: the number the Overview shows (SAPM_Perf_Store).
            'adminRequests' => self::admin_requests(),
            // Sampled AJAX, REST, cron and WP-CLI requests in the sampling table (kept 'retention' days).
            'typeRequests' => $type_total,
            'days' => self::DAYS,
            'screens' => count($screens),
            'screensReady' => $ready,
            'oldest' => isset($stats['oldest_sample']) ? (string) $stats['oldest_sample'] : '',
            'retention' => (int) ($stats['retention_days'] ?? 30),
            'rate' => $rate,
        ];
    }

    /**
     * Adds share_ms to each item: its part of the saving per request of its kind.
     *
     * A screen block saves its measured time only on the requests of its screen and only where the plugin
     * loaded (samples / total), so it counts with the share of its screen in all sampled admin requests. The
     * screen weights come from the daily request aggregate (SAPM_Perf_Store), not from the sampling table,
     * which stops counting at 100 per screen. A request-type block counts per request of its type, weighted by
     * the share of those requests where the plugin was measured.
     */
    public static function with_shares(array $items): array {
        $requests = class_exists('SAPM_Perf_Store') && method_exists('SAPM_Perf_Store', 'get_screens')
            ? array_map('intval', (array) SAPM_Perf_Store::get_screens('admin', self::DAYS))
            : [];
        if (!$requests) {
            foreach (self::admin_screens() as $trigger => $plugins) {
                $requests[(string) preg_replace('/^screen:/', '', (string) $trigger)] = self::screen_samples($plugins);
            }
        }
        $all = array_sum($requests);
        $types = self::type_requests();
        foreach ($items as $i => $item) {
            $items[$i]['share_ms'] = self::share_ms((array) $item, $requests, $all, $types);
        }
        return $items;
    }

    private static function share_ms(array $item, array $requests, int $all, array $types): float {
        $ms = (float) ($item['savings_ms'] ?? 0);
        if (($item['action'] ?? '') !== 'block' || $ms <= 0) {
            return 0.0;
        }
        $where = (string) ($item['where'] ?? '');
        if (($item['kind'] ?? '') === 'type') {
            $total = (int) ($types[$where] ?? 0);
            $present = $total > 0 ? min(1.0, (int) ($item['samples'] ?? 0) / $total) : 1.0;
            return round($ms * $present, 2);
        }
        if ($all <= 0) {
            return 0.0;
        }
        $total = (int) ($item['total'] ?? 0);
        $present = $total > 0 ? min(1.0, (int) ($item['samples'] ?? 0) / $total) : 1.0;
        return round($ms * $present * (int) ($requests[$where] ?? 0) / $all, 2);
    }

    /** Sampled admin requests in the last DAYS days (same query as the Overview KPI). */
    public static function admin_requests(): int {
        if (!class_exists('SAPM_Perf_Store') || !method_exists('SAPM_Perf_Store', 'request_count')) {
            return 0;
        }
        return SAPM_Perf_Store::request_count('admin', self::DAYS);
    }

    /**
     * Sampled requests per request type from the sampling table (requests, not plugin rows).
     *
     * @return array<string,int>
     */
    private static function type_requests(): array {
        if (self::$type_requests === null) {
            self::$type_requests = class_exists('SAPM_Database') && method_exists('SAPM_Database', 'get_request_counts') ? SAPM_Database::get_request_counts() : [];
        }
        return self::$type_requests;
    }

    /** SAPM_Database::get_stats(), cached for a few minutes: it reads information_schema (AUDIT 2.6). */
    private static function stats(): array {
        if (!class_exists('SAPM_Database')) {
            return [];
        }
        $stats = get_transient(self::STATS_TRANSIENT);
        if (!is_array($stats)) {
            $stats = SAPM_Database::get_stats();
            set_transient(self::STATS_TRANSIENT, $stats, 10 * MINUTE_IN_SECONDS);
        }
        return $stats;
    }

    /**
     * Sampled admin screens: screen id => plugin => [samples, avg_load_ms, avg_queries].
     *
     * @return array<string,array<string,array>>
     */
    private static function admin_screens(): array {
        if (self::$screens !== null) {
            return self::$screens;
        }
        self::$screens = [];
        if (!class_exists('SAPM_Database')) {
            return self::$screens;
        }
        foreach (SAPM_Database::get_request_type_summary('admin') as $trigger => $row) {
            if (strpos((string) $trigger, 'screen:') === 0) {
                self::$screens[substr((string) $trigger, 7)] = (array) ($row['plugins'] ?? []);
            }
        }
        return self::$screens;
    }

    /** Requests sampled on a screen: every sampled request stores a row for every loaded plugin. */
    private static function screen_samples(array $plugins): int {
        $max = 0;
        foreach ($plugins as $row) {
            $max = max($max, (int) ($row['samples'] ?? 0));
        }
        return $max;
    }

    /** Forget the suggestions built in this request (after Apply, and in tests). */
    public function forget(): void {
        $this->built = null;
        self::$screens = null;
        self::$type_requests = null;
    }

    /**
     * Suggestions of the engine with their evidence and status against the stored rules.
     * Status: open, applied (the rule is already stored), kept (another rule of yours is stored there, Apply would
     * not change it), locked (the request type uses a whitelist, a block is not added).
     *
     * @return array<int,array<string,mixed>>
     */
    public function suggestions(): array {
        if ($this->built !== null) {
            return $this->built;
        }
        $this->built = [];
        if (!class_exists('SAPM_Core') || !class_exists('SAPM_Database')) {
            return $this->built;
        }
        $core = SAPM_Core::init();
        $engine = $core->get_auto_suggestions(self::MIN_SCORE);
        $rules = get_option(self::RULES_OPTION, []);
        $rules = is_array($rules) ? $rules : [];
        $type_rules = get_option(self::TYPE_OPTION, []);
        $type_rules = is_array($type_rules) ? $type_rules : [];
        $names = self::plugin_names();
        $screens = self::admin_screens();
        $defs = $core->get_screen_definitions();
        $active = array_fill_keys(array_merge($core->get_active_plugins_raw(), array_keys($core->get_sitewide_plugins_raw())), true);

        foreach ((array) ($engine['admin_screens'] ?? []) as $screen_row) {
            $screen = (string) ($screen_row['screen'] ?? '');
            if ($screen === '' || !SAPM_Database::is_screen_suggestible($screen)) {
                continue;
            }
            $rule_key = $core->match_screen_definition($screen) ?? $screen;
            $plugins = $screens[$screen] ?? [];
            foreach (['block' => 'suggested_blocks', 'defer' => 'suggested_defer'] as $action => $list) {
                foreach ((array) ($screen_row[$list] ?? []) as $s) {
                    $plugin = (string) ($s['plugin'] ?? '');
                    if (!isset($active[$plugin]) || SAPM_Database::get_block_exclusion_reason($plugin, 'screen', $screen) !== null) {
                        continue;
                    }
                    // The rule is stored for the definition, so it reaches every screen of it.
                    list($excluded, $warning) = self::definition_risk($plugin, (string) $rule_key, $core);
                    if ($excluded !== '') {
                        continue;
                    }
                    if ($action === 'defer' && !$core->can_defer($plugin)) {
                        continue;
                    }
                    $state = $action === 'block' ? 'disabled' : 'defer';
                    $stored = isset($rules[$rule_key]) && is_array($rules[$rule_key]) ? ($rules[$rule_key][$plugin] ?? null) : null;
                    $stored_key = (string) $rule_key;
                    $group_key = self::group_key((string) ($defs[$rule_key]['group'] ?? ''));
                    // No rule of its own, but the same rule on its group (Apply to whole group): applied.
                    if ($stored === null && $group_key !== '' && isset($rules[$group_key]) && is_array($rules[$group_key])
                        && ($rules[$group_key][$plugin] ?? null) === $state) {
                        $stored = $state;
                        $stored_key = $group_key;
                    }
                    $status = $stored === null ? 'open' : ($stored === $state ? 'applied' : 'kept');
                    // The network locked a rule of the plugin here (F9): the site cannot set one.
                    $network = $status !== 'applied' && $core->get_enforced_rule_for_target($plugin, (string) $rule_key) !== null;
                    if ($network) {
                        $status = 'locked';
                    }
                    $samples = (int) ($plugins[$plugin]['samples'] ?? 0);
                    $score = (float) ($s['confidence'] ?? 0);
                    // Confidence rests on the sampled requests of the screen that loaded the plugin.
                    $basis = (int) ($s['samples'] ?? self::screen_samples($plugins));
                    $own_warning = self::risk($s, $plugin, 'screen', $screen);
                    if ($own_warning !== '') {
                        $warning = $own_warning;
                    } elseif ($warning !== '') {
                        $score = min($score, SAPM_Database::CAP_LOW);
                    }
                    $this->built[] = [
                        'id' => self::item_id('screen', $screen, $plugin, $action),
                        'kind' => 'screen',
                        'where' => $screen,
                        'whereLabel' => (string) ($screen_row['screen_label'] ?? $screen),
                        'ruleKey' => (string) $rule_key,
                        'ruleLabel' => (string) ($defs[$rule_key]['label'] ?? $rule_key),
                        'groupKey' => $group_key,
                        'groupLabel' => self::group_label((string) ($defs[$rule_key]['group'] ?? '')),
                        'previewUrl' => self::preview_url($screen, (string) ($defs[$rule_key]['path'] ?? '')),
                        'action' => $action,
                        'plugin' => $plugin,
                        'name' => $names[$plugin] ?? $plugin,
                        'score' => round($score, 2),
                        'rawScore' => round((float) ($s['raw_confidence'] ?? $score), 2),
                        'level' => self::level($score, $basis, $warning !== ''),
                        'basis' => $basis,
                        'warning' => $warning,
                        'savings_ms' => $action === 'block' ? round((float) ($s['savings_ms'] ?? 0), 1) : null,
                        'reason' => (string) ($s['reason'] ?? ''),
                        'source' => 'sampling',
                        'samples' => $samples,
                        'total' => self::screen_samples($plugins),
                        'avg_ms' => round((float) ($plugins[$plugin]['avg_load_ms'] ?? 0), 1),
                        'avg_queries' => round((float) ($plugins[$plugin]['avg_queries'] ?? 0), 1),
                        'status' => $status,
                        'stored' => $stored === null ? '' : (string) $stored,
                        'storedKey' => $stored_key,
                        'network' => $network,
                    ];
                }
            }
        }

        $usage = [];
        foreach (SAPM_Database::get_plugin_usage_summary() as $row) {
            $usage[(string) ($row['plugin'] ?? '')] = (array) ($row['request_types'] ?? []);
        }
        $stats = self::stats();
        foreach (self::TYPES as $type) {
            $mode = (string) ($type_rules[$type]['_mode'] ?? 'passthrough');
            $disabled = (array) ($type_rules[$type]['disabled_plugins'] ?? []);
            foreach ((array) ($engine[$type]['suggested_blocks'] ?? []) as $s) {
                $plugin = (string) ($s['plugin'] ?? '');
                if (!isset($active[$plugin]) || SAPM_Database::get_block_exclusion_reason($plugin, 'request_type', $type) !== null) {
                    continue;
                }
                if (in_array($plugin, $disabled, true)) {
                    $status = 'applied';
                } else {
                    $status = $mode === 'whitelist' ? 'locked' : 'open';
                }
                $use = (array) ($usage[$plugin][$type] ?? []);
                $samples = (int) ($use['samples'] ?? 0);
                $score = (float) ($s['confidence'] ?? 0);
                // Confidence rests on the sampled requests of the request type that loaded the plugin.
                $basis = (int) ($s['samples'] ?? (self::type_requests()[$type] ?? 0));
                $warning = self::risk($s, $plugin, 'request_type', $type);
                $this->built[] = [
                    'id' => self::item_id('type', $type, $plugin, 'block'),
                    'kind' => 'type',
                    'where' => $type,
                    'whereLabel' => self::type_label($type),
                    'ruleKey' => $type,
                    'ruleLabel' => self::type_label($type),
                    'mode' => $mode,
                    'action' => 'block',
                    'plugin' => $plugin,
                    'name' => $names[$plugin] ?? $plugin,
                    'score' => round($score, 2),
                    'rawScore' => round((float) ($s['raw_confidence'] ?? $score), 2),
                    'level' => self::level($score, $basis, $warning !== ''),
                    'basis' => $basis,
                    'warning' => $warning,
                    'savings_ms' => round((float) ($s['savings_ms'] ?? 0), 1),
                    'reason' => (string) ($s['reason'] ?? ''),
                    'source' => ($s['source'] ?? '') === 'contextual' ? 'pattern' : 'sampling',
                    'samples' => $samples,
                    'triggers' => (int) ($use['triggers'] ?? 0),
                    // Stats are cached for minutes, the usage is live: never show more triggers than the total.
                    'total' => max((int) ($stats['request_types'][$type]['triggers'] ?? 0), (int) ($use['triggers'] ?? 0)),
                    'avg_ms' => round((float) ($use['avg_ms'] ?? 0), 1),
                    'avg_queries' => round((float) ($use['avg_queries'] ?? 0), 1),
                    'status' => $status,
                    'stored' => '',
                ];
            }
        }

        // Dismissed suggestions stay dismissed until restored; an applied rule wins over a dismissal.
        $dismissed = self::dismissed();
        foreach ($this->built as $i => $item) {
            if ($item['status'] !== 'applied' && isset($dismissed[$item['id']])) {
                $this->built[$i]['status'] = 'dismissed';
            }
        }

        $order = ['open' => 0, 'kept' => 1, 'locked' => 1, 'applied' => 2, 'dismissed' => 3];
        usort($this->built, static function ($a, $b) use ($order) {
            return [$order[$a['status']], -$a['score'], -(float) $a['savings_ms']] <=> [$order[$b['status']], -$b['score'], -(float) $b['savings_ms']];
        });
        return $this->built;
    }

    /**
     * Risk note of a suggestion: the engine's, or the same check again when the engine did not send one.
     */
    private static function risk(array $s, string $plugin, string $scope, string $where): string {
        $warning = (string) ($s['warning'] ?? '');
        if ($warning === '' && method_exists('SAPM_Database', 'content_type_risk')) {
            $warning = (string) SAPM_Database::content_type_risk($plugin, $scope, $where);
        }
        return $warning;
    }

    /** Name of a screen group (Admin screens labels), '' when unknown. */
    private static function group_label(string $group): string {
        if ($group === '') {
            return '';
        }
        $labels = class_exists('ALTOS_Page_Admin_Screens') ? ALTOS_Page_Admin_Screens::group_labels() : [];
        return (string) ($labels[$group] ?? ucwords(str_replace(['_', '-'], ' ', $group)));
    }

    /** Rule key of a screen group in sapm_plugin_rules ("_group_<group>", as Admin screens stores it), '' when none. */
    public static function group_key(string $group): string {
        $group = sanitize_key($group);
        return $group === '' ? '' : '_group_' . $group;
    }

    private static function item_id(string $kind, string $where, string $plugin, string $action): string {
        return substr(md5($kind . '|' . $where . '|' . $plugin . '|' . $action), 0, 16);
    }

    /** @return array<string,string> plugin file => name */
    private static function plugin_names(): array {
        if (!function_exists('get_plugins') && defined('ABSPATH') && is_readable(ABSPATH . 'wp-admin/includes/plugin.php')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $names = [];
        if (function_exists('get_plugins')) {
            foreach ((array) get_plugins() as $file => $plugin) {
                $name = isset($plugin['Name']) ? trim(wp_strip_all_tags((string) $plugin['Name'])) : '';
                $names[(string) $file] = $name !== '' ? $name : (string) $file;
            }
        }
        return $names;
    }

    // -- Apply ------------------------------------------------------------------

    /**
     * Apply suggestions: changes {"apply": [id, ...]}, version = combined version of both rule options.
     * Only open suggestions the engine lists right now can be applied; the checks of the 1.x apply action
     * run again (screen group, exclusions, can_defer, whitelist).
     * Changes {"group": id} apply one screen suggestion to its whole screen group instead (apply_group()).
     *
     * @return array|WP_Error
     */
    public function apply() {
        $req = ALTOS_UI_Store::request();
        if (is_wp_error($req)) {
            return $req;
        }
        if (array_key_exists('group', $req['changes'])) {
            return $this->apply_group($req);
        }
        $ids = $req['changes']['apply'] ?? null;
        if (!is_array($ids) || !$ids || count($ids) > 500) {
            return new WP_Error('bad_request', __('Nothing to apply.', 'altos'), ['status' => 400]);
        }
        $ids = array_values(array_unique(array_filter(array_map(static function ($id) {
            return is_string($id) && preg_match('/^[a-f0-9]{16}$/', $id) ? $id : '';
        }, $ids))));
        if (!$ids) {
            return new WP_Error('bad_request', __('Nothing to apply.', 'altos'), ['status' => 400]);
        }

        $current = self::rules_version();
        if (!hash_equals($current, $req['version'])) {
            return new WP_Error(
                'conflict',
                __('These settings were changed somewhere else in the meantime. Reload the page and make your changes again.', 'altos'),
                ['status' => 409, 'version' => $current]
            );
        }

        $this->forget();
        $by_id = [];
        foreach ($this->suggestions() as $item) {
            $by_id[$item['id']] = $item;
        }

        $core = SAPM_Core::init();
        $screen_ops = [];
        $type_rules = get_option(self::TYPE_OPTION, []);
        $type_rules = is_array($type_rules) ? $type_rules : [];
        $type_changed = [];
        $applied = [];
        $skipped = [];
        $planned = [];
        foreach ($ids as $id) {
            $item = $by_id[$id] ?? null;
            if ($item === null) {
                $skipped[] = ['id' => $id, 'reason' => __('This suggestion is no longer in the list', 'altos')];
                continue;
            }
            if ($item['status'] !== 'open') {
                $reasons = [
                    'applied' => __('Already applied', 'altos'),
                    'dismissed' => __('Dismissed', 'altos'),
                ];
                $reason = !empty($item['network']) ? __('Set by the network administrator', 'altos') : ($reasons[$item['status']] ?? __('Your own rule is kept', 'altos'));
                $skipped[] = ['id' => $id, 'reason' => $reason];
                continue;
            }
            if ($item['kind'] === 'screen') {
                $state = $item['action'] === 'block' ? 'disabled' : 'defer';
                if ($state === 'defer' && !$core->can_defer($item['plugin'])) {
                    $skipped[] = ['id' => $id, 'reason' => __('Other active plugins depend on it', 'altos')];
                    continue;
                }
                $slot = $item['ruleKey'] . '|' . $item['plugin'];
                if (isset($planned[$slot])) {
                    $skipped[] = ['id' => $id, 'reason' => __('Another suggestion for this plugin on this screen was applied', 'altos')];
                    continue;
                }
                $planned[$slot] = true;
                $screen_ops[] = ['path' => [$item['ruleKey'], $item['plugin']], 'value' => $state];
                $applied[] = $id;
                continue;
            }
            $mode = class_exists('SAPM_Admin') ? SAPM_Admin::apply_request_type_block($type_rules, $item['where'], $item['plugin']) : null;
            if ($mode === null) {
                $skipped[] = ['id' => $id, 'reason' => __('The request type uses a whitelist', 'altos')];
                continue;
            }
            $type_changed[$item['where']] = true;
            $applied[] = $id;
        }

        if ($screen_ops) {
            $result = ALTOS_UI_Store::apply(
                self::RULES_OPTION,
                $screen_ops,
                ALTOS_UI_Store::version_of(self::RULES_OPTION, []),
                static function ($merged, $old) use ($screen_ops) {
                    return self::sanitize_screen_rules($merged, $old, $screen_ops);
                },
                ['max_depth' => 2, 'note' => 'Suggestions']
            );
            if (is_wp_error($result)) {
                return $result;
            }
        }
        if ($type_changed) {
            $ops = [];
            foreach (array_keys($type_changed) as $type) {
                $ops[] = ['path' => [$type], 'value' => $type_rules[$type]];
            }
            $result = ALTOS_UI_Store::apply(
                self::TYPE_OPTION,
                $ops,
                ALTOS_UI_Store::version_of(self::TYPE_OPTION, []),
                static function ($merged, $old) use ($type_changed) {
                    return self::sanitize_type_rules($merged, $old, array_keys($type_changed));
                },
                ['max_depth' => 1, 'keys' => self::TYPES, 'note' => 'Suggestions']
            );
            if (is_wp_error($result)) {
                return $result;
            }
        }
        $this->forget();
        $after = $this->current_state();

        $count = count($applied);
        return [
            'option' => self::RULES_VERSION,
            'version' => self::rules_version(),
            'changed' => $count > 0,
            'applied' => $applied,
            'skipped' => $skipped,
            'status' => $after['status'],
            'groups' => $after['groups'],
            'message' => $count > 0
                /* translators: %d: number of applied suggestions */
                ? sprintf(_n('%d suggestion applied.', '%d suggestions applied.', $count, 'altos'), $count)
                : __('Nothing was applied.', 'altos'),
        ];
    }

    /**
     * Screen rules after Apply: the stored value plus exactly the planned Block or Defer entries.
     *
     * @param mixed $merged
     * @param mixed $old
     * @return array|WP_Error
     */
    public static function sanitize_screen_rules($merged, $old, array $ops) {
        $old = is_array($old) ? $old : [];
        if (!is_array($merged)) {
            return new WP_Error('invalid', __('The rules could not be saved.', 'altos'), ['status' => 400]);
        }
        $expected = $old;
        $core = class_exists('SAPM_Core') ? SAPM_Core::init() : null;
        foreach ($ops as $op) {
            list($screen, $plugin) = $op['path'];
            if (!is_string($screen) || !preg_match('/^[A-Za-z0-9_\-]+$/', $screen)
                || !self::valid_plugin($plugin) || !in_array($op['value'], ['disabled', 'defer'], true)) {
                return new WP_Error('invalid', __('The rules could not be saved.', 'altos'), ['status' => 400]);
            }
            $was = isset($expected[$screen]) && is_array($expected[$screen]) && is_string($expected[$screen][$plugin] ?? null) ? $expected[$screen][$plugin] : null;
            if ($core !== null && $core->enforced_change_error($screen, $plugin, $was, $op['value']) !== null) {
                return $core->enforced_change_error($screen, $plugin, $was, $op['value'], self::plugin_names()[$plugin] ?? '');
            }
            $expected[$screen] = isset($expected[$screen]) && is_array($expected[$screen]) ? $expected[$screen] : [];
            $expected[$screen][$plugin] = $op['value'];
        }
        // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- array equality, the key order of stored rules does not matter.
        return $merged == $expected ? $merged : new WP_Error('invalid', __('The rules could not be saved.', 'altos'), ['status' => 400]);
    }

    /**
     * Request type rules after Apply: only the given types change, only by plugins added to disabled_plugins
     * (the shape SAPM_Admin::apply_request_type_block() writes), never the mode of a type that had one.
     *
     * @param mixed $merged
     * @param mixed $old
     * @return array|WP_Error
     */
    public static function sanitize_type_rules($merged, $old, array $types) {
        $old = is_array($old) ? $old : [];
        $fail = new WP_Error('invalid', __('The rules could not be saved.', 'altos'), ['status' => 400]);
        if (!is_array($merged)) {
            return $fail;
        }
        foreach ($merged as $type => $rules) {
            if (!in_array($type, $types, true)) {
                // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- array equality, key order does not matter.
                if (!array_key_exists($type, $old) || $old[$type] != $rules) {
                    return $fail;
                }
                continue;
            }
            $before = isset($old[$type]) && is_array($old[$type]) ? $old[$type] : [];
            if (!is_array($rules) || !in_array($rules['_mode'] ?? '', ['passthrough', 'blacklist'], true)
                || (isset($before['_mode']) && $before['_mode'] !== $rules['_mode'])) {
                return $fail;
            }
            $was = (array) ($before['disabled_plugins'] ?? []);
            $now = (array) ($rules['disabled_plugins'] ?? []);
            if (array_slice($now, 0, count($was)) !== array_values($was)) {
                return $fail;
            }
            foreach (array_slice($now, count($was)) as $plugin) {
                if (!self::valid_plugin($plugin)) {
                    return $fail;
                }
            }
            $rest_before = array_diff_key($before, ['disabled_plugins' => 1, '_mode' => 1, 'default_plugins' => 1]);
            $rest_now = array_diff_key($rules, ['disabled_plugins' => 1, '_mode' => 1, 'default_plugins' => 1]);
            // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- array equality, key order does not matter.
            if ($rest_before != $rest_now || (isset($before['default_plugins']) && $before['default_plugins'] != ($rules['default_plugins'] ?? null))) {
                return $fail;
            }
        }
        foreach ($old as $type => $rules) {
            if (!array_key_exists($type, $merged)) {
                return $fail;
            }
        }
        return $merged;
    }

    /** @param mixed $plugin */
    private static function valid_plugin($plugin): bool {
        return is_string($plugin) && $plugin !== '' && strlen($plugin) <= 200
            && preg_match('#^[A-Za-z0-9_.\-]+(/[A-Za-z0-9_.\-]+)?\.php$#', $plugin) === 1 && strpos($plugin, '..') === false;
    }

    /** Status and group plan of every listed suggestion, sent back after a change so the page can update its rows. */
    private function current_state(): array {
        $items = $this->suggestions();
        $status = [];
        foreach ($items as $item) {
            $status[$item['id']] = $item['status'];
        }
        return ['status' => $status, 'groups' => $this->group_plans($items)];
    }

    // -- Apply to whole group -----------------------------------------------------------

    /** WordPress screen ids of each fixed screen definition (SAPM_Core::define_screens()), for the risk checks. */
    private const SCREEN_IDS = [
        'dashboard' => ['dashboard'],
        'posts_list' => ['edit-post'],
        'post_edit' => ['post'],
        'pages_list' => ['edit-page'],
        'page_edit' => ['page'],
        'media_library' => ['upload'],
        'media_edit' => ['attachment'],
        'comments' => ['edit-comments'],
        'users_list' => ['users'],
        'user_edit' => ['user-edit', 'profile'],
        'themes' => ['themes'],
        'customizer' => ['customize'],
        'widgets' => ['widgets'],
        'menus' => ['nav-menus'],
        'settings_general' => ['options-general'],
        'settings_other' => ['options-writing', 'options-reading', 'options-discussion', 'options-media', 'options-permalink', 'options-privacy'],
        'tools' => ['tools', 'import', 'export', 'site-health'],
        'woo_products_list' => ['edit-product'],
        'woo_product_edit' => ['product'],
        'woo_orders_list' => ['edit-shop_order', 'woocommerce_page_wc-orders'],
        'woo_order_edit' => ['shop_order', 'woocommerce_page_wc-orders__edit'],
        'woo_settings' => ['woocommerce_page_wc-settings'],
        'woo_other' => ['woocommerce_page_wc-reports', 'edit-product_cat', 'edit-product_tag'],
    ];

    /**
     * Screens a rule of this definition reaches: its WordPress screens, the sampled ones and the plugin's own menu
     * pages that fall into it.
     *
     * @return string[]
     */
    private static function definition_screens(string $def_id, string $plugin, SAPM_Core $core): array {
        $screens = self::SCREEN_IDS[$def_id] ?? [];
        foreach (array_merge(array_keys(self::admin_screens()), self::own_pages($plugin)) as $screen) {
            if ((string) $screen !== '' && $core->match_screen_definition((string) $screen) === $def_id) {
                $screens[] = (string) $screen;
            }
        }
        return array_values(array_unique($screens));
    }

    /**
     * What the screens of a definition say about blocking the plugin there: the reason one of them gives for never
     * suggesting it (protected, WooCommerce screens, its own page) and the reason to keep it Low (content types,
     * builder add-ons), '' when none.
     *
     * @return string[] [never suggest, keep Low]
     */
    private static function definition_risk(string $plugin, string $def_id, SAPM_Core $core): array {
        $low = '';
        foreach (self::definition_screens($def_id, $plugin, $core) as $screen) {
            $never = (string) SAPM_Database::get_block_exclusion_reason($plugin, 'screen', $screen);
            if ($never !== '') {
                return [$never, $low];
            }
            $low = $low !== '' ? $low : (string) SAPM_Database::content_type_risk($plugin, 'screen', $screen);
        }
        return ['', $low];
    }

    /**
     * "Apply to whole group" of the screen suggestions: suggestion id => plan.
     * Plan: key (rule key of the group), label, state (ready, applied or off), reason (why it is not ready, the
     * tooltip of the disabled button), screens (screens of the group the rule reaches: no rule of their own for the
     * plugin), kept (screens with their own rule, which wins over the group rule) and the confirmation title and text.
     *
     * @return array<string,array>
     */
    public function group_plans(array $items): array {
        $out = [];
        if (!class_exists('SAPM_Core') || !class_exists('SAPM_Database')) {
            return $out;
        }
        $core = SAPM_Core::init();
        $defs = $core->get_screen_definitions();
        $rules = get_option(self::RULES_OPTION, []);
        $rules = is_array($rules) ? $rules : [];
        foreach ($items as $item) {
            if (is_array($item) && ($item['kind'] ?? '') === 'screen' && (string) ($item['groupKey'] ?? '') !== '') {
                $out[(string) $item['id']] = self::group_plan($item, $rules, $defs, $core);
            }
        }
        return $out;
    }

    /**
     * Plan of one suggestion. Not ready when: the group already has a rule for the plugin (the same one = applied),
     * the suggestion is dismissed or your own screen rule is kept, its confidence is Low, Defer is not possible,
     * a screen of the group excludes the plugin or makes it risky (group_risk()), or every screen has its own rule.
     */
    private static function group_plan(array $item, array $rules, array $defs, SAPM_Core $core): array {
        $key = (string) $item['groupKey'];
        $group = substr($key, strlen('_group_'));
        $label = self::group_label($group);
        $plugin = (string) $item['plugin'];
        $state = $item['action'] === 'defer' ? 'defer' : 'disabled';
        $names = ['enabled' => __('Enable', 'altos'), 'defer' => __('Defer', 'altos'), 'disabled' => __('Block', 'altos')];

        $screens = [];
        $kept = [];
        foreach (self::group_members($defs, $group) as $def_id => $name) {
            $own = isset($rules[$def_id]) && is_array($rules[$def_id]) ? $core->get_rule_state($rules[$def_id], $plugin) : null;
            if ($own === null) {
                $screens[] = $name;
            } else {
                /* translators: 1: screen name, 2: rule state (Enable, Defer, Block) */
                $kept[] = sprintf(__('%1$s (%2$s)', 'altos'), $name, $names[$own] ?? $own);
            }
        }

        $group_own = isset($rules[$key]) && is_array($rules[$key]) ? $core->get_rule_state($rules[$key], $plugin) : null;
        $status = (string) $item['status'];
        $reason = '';
        if ($group_own === $state) {
            /* translators: %s: name of the screen group */
            $reason = sprintf(__('Applied to the whole %s group.', 'altos'), $label);
        } elseif (!empty($item['network']) || $core->get_enforced_rule_for_target($plugin, $key) !== null) {
            $reason = __('Set by the network administrator: this site cannot set a rule of this plugin here.', 'altos');
        } elseif ($status === 'dismissed') {
            $reason = __('This suggestion is dismissed. Restore it first.', 'altos');
        } elseif ($status !== 'open' && $status !== 'applied') {
            $reason = __('Your own rule on this screen is kept, so the suggestion is not applied to its group either.', 'altos');
        } elseif (($item['level'] ?? 'low') === 'low') {
            $reason = __('Low confidence: only a Medium or High suggestion can be applied to a whole group. Apply it on this screen instead.', 'altos');
        } elseif ($group_own !== null) {
            $reason = sprintf(
                /* translators: 1: name of the screen group, 2: rule state (Enable, Defer, Block) */
                __('The %1$s group has its own rule for this plugin: %2$s. Change it under Rules, Admin screens.', 'altos'),
                $label,
                $names[$group_own] ?? $group_own
            );
        } elseif ($state === 'defer' && !$core->can_defer($plugin)) {
            $reason = __('Other active plugins depend on it, so it cannot be deferred.', 'altos');
        } elseif (($why = self::group_risk($plugin, $group, $defs, $core)) !== '') {
            $reason = $why;
        } elseif (!$screens) {
            /* translators: %s: name of the screen group */
            $reason = sprintf(__('Every screen of the %s group has its own rule for this plugin.', 'altos'), $label);
        }

        $count = count($screens);
        $text = sprintf(
            /* translators: 1: Block or Defer, 2: plugin name, 3: name of the screen group, 4: number of screens, 5: list of screen names */
            _n('%1$s %2$s on the whole %3$s group. The rule reaches %4$d screen: %5$s.', '%1$s %2$s on the whole %3$s group. The rule reaches %4$d screens: %5$s.', max(1, $count), 'altos'),
            $names[$state],
            (string) $item['name'],
            $label,
            $count,
            implode(', ', $screens)
        );
        if ($kept) {
            /* translators: %s: list of screen names with their rule */
            $text .= ' ' . sprintf(__('These screens keep their own rule: %s.', 'altos'), implode(', ', $kept));
        }
        $text .= ' ' . __('The rule is stored once for the group and recorded in the change log, where you can undo it.', 'altos');

        return [
            'key' => $key,
            'label' => $label,
            'state' => $group_own === $state ? 'applied' : ($reason === '' ? 'ready' : 'off'),
            'reason' => $reason,
            'screens' => $screens,
            'kept' => $kept,
            /* translators: %s: name of the screen group */
            'title' => sprintf(__('Apply to the whole %s group?', 'altos'), $label),
            'text' => $text,
        ];
    }

    /**
     * Screens of a group a group rule reaches: definition id => label, without screens where every plugin loads.
     *
     * @return array<string,string>
     */
    private static function group_members(array $defs, string $group): array {
        $out = [];
        foreach ($defs as $def_id => $def) {
            $def_id = (string) $def_id;
            if ($def_id === '' || strpos($def_id, '_') === 0 || !is_array($def) || !empty($def['always_all'])
                || sanitize_key((string) ($def['group'] ?? '')) !== $group) {
                continue;
            }
            $out[$def_id] = (string) ($def['label'] ?? $def_id);
        }
        return $out;
    }

    /** Why the plugin must not get a group rule: what the first screen of the group says (definition_risk()), '' when none. */
    private static function group_risk(string $plugin, string $group, array $defs, SAPM_Core $core): string {
        foreach (self::group_members($defs, $group) as $def_id => $name) {
            list($never, $low) = self::definition_risk($plugin, (string) $def_id, $core);
            $why = $never !== '' ? $never : $low;
            if ($why !== '') {
                /* translators: 1: screen name, 2: reason */
                return sprintf(__('Not for the whole group. On %1$s: %2$s', 'altos'), $name, $why);
            }
        }
        return '';
    }

    /**
     * Screen ids of the plugin's own menu pages under a top-level menu of another plugin (for example
     * woocommerce_page_<slug>), from the menu snapshot. Pages under the core menus are plugin pages, a group no
     * suggestion targets.
     *
     * @return string[]
     */
    private static function own_pages(string $plugin): array {
        $snapshots = get_option(defined('SAPM_MENU_SNAPSHOT_OPTION') ? SAPM_MENU_SNAPSHOT_OPTION : 'sapm_menu_snapshots', []);
        $entry = is_array($snapshots) && isset($snapshots[$plugin]) && is_array($snapshots[$plugin]) ? $snapshots[$plugin] : [];
        $ids = [];
        foreach ((array) ($entry['__extra'] ?? []) as $slug => $menu) {
            $parent = strtolower(is_array($menu) ? (string) ($menu['parent_slug'] ?? '') : '');
            $slug = strtolower((string) $slug);
            if (preg_match('/[?&]page=([^&#]+)/', $slug, $m)) {
                $slug = $m[1];
            }
            if ($slug === '' || $parent === '' || $parent === $slug || strpos($parent . $slug, '.php') !== false) {
                continue;
            }
            $ids[] = sanitize_key($parent) . '_page_' . sanitize_key($slug);
        }
        // Items the plugin registered under a foreign parent, found by their callback (SAPM_Admin::owned_menu_snapshots()).
        foreach ((array) ($entry['__owned'] ?? []) as $owned) {
            $parent = is_array($owned) && !empty($owned['foreign']) ? strtolower((string) ($owned['parent_slug'] ?? '')) : '';
            if ($parent === '' || strpos($parent, '.php') !== false) {
                continue;
            }
            foreach ((array) ($owned['submenu'] ?? []) as $item) {
                $slug = is_array($item) ? strtolower((string) ($item['slug'] ?? '')) : '';
                if ($slug !== '' && $slug !== $parent && strpos($slug, '.php') === false && strpos($slug, '?') === false) {
                    $ids[] = sanitize_key($parent) . '_page_' . sanitize_key($slug);
                }
            }
        }
        return array_values(array_unique($ids));
    }

    /**
     * Apply one screen suggestion to its whole screen group: changes {"group": id}, version = combined version of
     * both rule options. Stores the suggested Block or Defer under "_group_<group>" of sapm_plugin_rules (the key
     * Admin screens uses for a group) through ALTOS_UI_Store: lock, version check, change log with Undo. Screens
     * with their own rule for the plugin keep it. Refused unless group_plan() says ready.
     *
     * @return array|WP_Error
     */
    private function apply_group(array $req) {
        $id = $req['changes']['group'];
        if (count($req['changes']) !== 1 || !is_string($id) || !preg_match('/^[a-f0-9]{16}$/', $id)) {
            return new WP_Error('bad_request', __('The request is not valid. Reload the page and try again.', 'altos'), ['status' => 400]);
        }
        $current = self::rules_version();
        if (!hash_equals($current, $req['version'])) {
            return new WP_Error(
                'conflict',
                __('These settings were changed somewhere else in the meantime. Reload the page and make your changes again.', 'altos'),
                ['status' => 409, 'version' => $current]
            );
        }

        $this->forget();
        $item = null;
        foreach ($this->suggestions() as $row) {
            if ($row['id'] === $id) {
                $item = $row;
                break;
            }
        }
        $plan = $item !== null ? ($this->group_plans([$item])[$id] ?? null) : null;
        if ($plan === null) {
            return new WP_Error('conflict', __('This suggestion is no longer in the list. Reload the page.', 'altos'), ['status' => 409, 'version' => $current]);
        }
        if ($plan['state'] !== 'ready') {
            return new WP_Error('not_applicable', $plan['reason'], ['status' => 400]);
        }
        if (method_exists('SAPM_Database', 'protected_block_error') && ($protected = SAPM_Database::protected_block_error([$item['plugin']]))) {
            return $protected;
        }

        $ops = [['path' => [$plan['key'], $item['plugin']], 'value' => $item['action'] === 'defer' ? 'defer' : 'disabled']];
        $result = ALTOS_UI_Store::apply(
            self::RULES_OPTION,
            $ops,
            ALTOS_UI_Store::version_of(self::RULES_OPTION, []),
            static function ($merged, $old) use ($ops) {
                return self::sanitize_screen_rules($merged, $old, $ops);
            },
            ['max_depth' => 2, 'note' => 'Suggestions: apply to group']
        );
        if (is_wp_error($result)) {
            return $result;
        }
        $core = SAPM_Core::init();
        if (method_exists($core, 'set_rules') && is_array($result['value'])) {
            $core->set_rules($result['value']);
        }

        $this->forget();
        $after = $this->current_state();
        $count = count($plan['screens']);
        return [
            'option' => self::RULES_VERSION,
            'version' => self::rules_version(),
            'changed' => (bool) $result['changed'],
            'applied' => [],
            'skipped' => [],
            'status' => $after['status'],
            'groups' => $after['groups'],
            'message' => sprintf(
                /* translators: 1: name of the screen group, 2: number of screens */
                _n('Rule stored for the %1$s group. It reaches %2$d screen.', 'Rule stored for the %1$s group. It reaches %2$d screens.', $count, 'altos'),
                $plan['label'],
                $count
            ),
        ];
    }

    /**
     * Address for "Preview with this rule": the screen itself when its id names an admin file (upload, plugins,
     * edit-post), else the first path of its screen definition, else the dashboard.
     */
    private static function preview_url(string $screen, string $def_path): string {
        if (preg_match('/^edit-([a-z0-9_-]+)$/', $screen, $m)) {
            return admin_url($m[1] === 'post' ? 'edit.php' : 'edit.php?post_type=' . $m[1]);
        }
        if (preg_match('/^[a-z0-9_-]+$/', $screen) && in_array($screen, ['upload', 'plugins', 'themes', 'users', 'tools', 'options-general', 'nav-menus', 'widgets', 'edit-comments', 'update-core', 'profile', 'import', 'export', 'site-health'], true)) {
            return admin_url($screen . '.php');
        }
        if (class_exists('ALTOS_Page_Admin_Screens') && $def_path !== '') {
            return ALTOS_Page_Admin_Screens::preview_url($def_path);
        }
        return admin_url('index.php');
    }

    // -- Export for production ------------------------------------------------------

    /**
     * Export for production (POST "scope"): "applied" exports only the rules applied from suggestions (merged
     * into the rules of the target site on import), "all" the full set of rules (ALTOS_Transfer default groups).
     *
     * @return array|WP_Error
     */
    public function export() {
        if (!class_exists('ALTOS_Transfer')) {
            require_once dirname(__DIR__, 2) . '/class-altos-transfer.php';
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce is checked by the AJAX dispatcher.
        $scope = isset($_POST['scope']) ? sanitize_key(wp_unslash($_POST['scope'])) : '';
        if ($scope === 'applied') {
            $this->forget();
            $result = ALTOS_Transfer::export_applied($this->suggestions());
        } elseif ($scope === 'all') {
            $result = ALTOS_Transfer::export(ALTOS_Transfer::DEFAULT_GROUPS);
        } else {
            return new WP_Error('bad_request', __('The request is not valid. Reload the page and try again.', 'altos'), ['status' => 400]);
        }
        if (is_wp_error($result)) {
            return $result;
        }
        $result['message'] = __('Rules file downloaded. Import it on the production site in Tools > Maintenance.', 'altos');
        return $result;
    }

    // -- Dismiss ----------------------------------------------------------------

    /**
     * Dismissed suggestion ids: id => time of the dismissal.
     *
     * @return array<string,int>
     */
    public static function dismissed(): array {
        $stored = get_option(self::DISMISSED_OPTION, []);
        $out = [];
        foreach (is_array($stored) ? $stored : [] as $id => $time) {
            $id = (string) $id;
            if (preg_match('/^[a-f0-9]{16}$/', $id)) {
                $out[$id] = (int) $time;
            }
        }
        return $out;
    }

    /**
     * Dismiss or restore suggestions: changes {"dismiss": [id, ...]} or {"restore": [id, ...]}, version = version of
     * DISMISSED_OPTION. Only suggestions the engine lists right now and that are not applied can be dismissed; any
     * dismissed id can be restored. Saved through ALTOS_UI_Store (optimistic lock, 409 on conflict).
     *
     * @return array|WP_Error
     */
    public function dismiss() {
        $req = ALTOS_UI_Store::request();
        if (is_wp_error($req)) {
            return $req;
        }
        $changes = $req['changes'];
        $what = count($changes) === 1 ? (string) array_key_first($changes) : '';
        $ids = $changes[$what] ?? null;
        if (!in_array($what, ['dismiss', 'restore'], true) || !is_array($ids) || !$ids || count($ids) > 500) {
            return new WP_Error('bad_request', __('The request is not valid. Reload the page and try again.', 'altos'), ['status' => 400]);
        }
        foreach ($ids as $id) {
            if (!is_string($id) || !preg_match('/^[a-f0-9]{16}$/', $id)) {
                return new WP_Error('bad_request', __('The request is not valid. Reload the page and try again.', 'altos'), ['status' => 400]);
            }
        }
        $ids = array_values(array_unique($ids));

        $this->forget();
        $status = [];
        foreach ($this->suggestions() as $item) {
            $status[$item['id']] = $item['status'];
        }
        $dismissed = self::dismissed();
        $ops = [];
        $now = time();
        foreach ($ids as $id) {
            if ($what === 'dismiss') {
                if (!isset($status[$id]) || in_array($status[$id], ['applied', 'dismissed'], true)) {
                    continue;
                }
                $ops[] = ['path' => [$id], 'value' => $now];
            } elseif (isset($dismissed[$id])) {
                $ops[] = ['path' => [$id], 'delete' => true];
            }
        }
        if (!$ops) {
            return new WP_Error('conflict', $what === 'dismiss'
                ? __('This suggestion can no longer be dismissed. Reload the page.', 'altos')
                : __('This suggestion is not dismissed. Reload the page.', 'altos'), ['status' => 409, 'version' => ALTOS_UI_Store::version_of(self::DISMISSED_OPTION, [])]);
        }

        $result = ALTOS_UI_Store::apply(
            self::DISMISSED_OPTION,
            $ops,
            $req['version'],
            [__CLASS__, 'sanitize_dismissed'],
            ['max_depth' => 1, 'autoload' => false, 'note' => $what === 'dismiss' ? 'Suggestions: dismiss' : 'Suggestions: restore']
        );
        if (is_wp_error($result)) {
            return $result;
        }

        $this->forget();
        $after = $this->current_state();
        $count = count($ops);
        return [
            'option' => self::DISMISSED_OPTION,
            'version' => $result['version'],
            'changed' => $result['changed'],
            'status' => $after['status'],
            'groups' => $after['groups'],
            'message' => $what === 'dismiss'
                /* translators: %d: number of suggestions */
                ? sprintf(_n('%d suggestion dismissed.', '%d suggestions dismissed.', $count, 'altos'), $count)
                /* translators: %d: number of suggestions */
                : sprintf(_n('%d suggestion restored.', '%d suggestions restored.', $count, 'altos'), $count),
        ];
    }

    /**
     * Dismissed list after a change: valid ids with a time, at most MAX_DISMISSED (newest kept).
     *
     * @param mixed $merged
     * @return array|WP_Error
     */
    public static function sanitize_dismissed($merged) {
        if (!is_array($merged)) {
            return new WP_Error('invalid', __('The request is not valid. Reload the page and try again.', 'altos'), ['status' => 400]);
        }
        $clean = [];
        foreach ($merged as $id => $time) {
            $id = (string) $id;
            if (!preg_match('/^[a-f0-9]{16}$/', $id) || !is_numeric($time) || (int) $time <= 0) {
                return new WP_Error('invalid', __('The request is not valid. Reload the page and try again.', 'altos'), ['status' => 400]);
            }
            $clean[$id] = (int) $time;
        }
        if (count($clean) > self::MAX_DISMISSED) {
            arsort($clean);
            $clean = array_slice($clean, 0, self::MAX_DISMISSED, true);
        }
        return $clean;
    }

    // -- Mode -------------------------------------------------------------------

    /**
     * Automatic mode switch: {"value": "auto"|"manual"} into sapm_mode (the option of SAPM_Core::set_mode()).
     *
     * @return array|WP_Error
     */
    public function save_mode() {
        $result = ALTOS_UI_Store::save_request(self::MODE_OPTION, [$this, 'sanitize_mode'], [
            'scalar' => true,
            'default' => 'manual',
            'autoload' => false,
            'note' => 'Suggestions: automatic mode',
        ]);
        if (is_array($result)) {
            $result['message'] = $result['value'] === 'auto'
                ? __('Automatic mode is on.', 'altos')
                : __('Automatic mode is off.', 'altos');
        }
        return $result;
    }

    /**
     * @param mixed $merged
     * @return string|WP_Error
     */
    public function sanitize_mode($merged) {
        if (!in_array($merged, ['manual', 'auto'], true)) {
            return new WP_Error('invalid', __('Unknown mode.', 'altos'), ['status' => 400]);
        }
        return $merged;
    }
}

ALTOS_UI_Page::register(new ALTOS_Page_Suggestions());
