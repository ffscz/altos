<?php
/**
 * ALTOS page: Update Optimizer (Tools / Updates). Strategy, interval, stale indicator, third-party updater
 * blocking and the "Check now" action. Settings are saved through ALTOS_UI_Store into
 * sapm_update_optimizer_config; cron rescheduling stays in SAPM_Update_Optimizer::save_config().
 *
 * @package ALTOS
 */

if (!defined('ABSPATH')) {
    exit;
}

final class ALTOS_Page_Update_Optimizer extends ALTOS_UI_Page {

    public const OPTION = 'sapm_update_optimizer_config';
    public const SAVE_ACTION = 'altos_update_optimizer_save';
    public const CHECK_ACTION = 'altos_update_optimizer_check';

    /** Strategies SAPM_Admin::sanitize_update_optimizer_config() accepts. */
    public const STRATEGIES = ['ttl_extension', 'page_specific', 'cron_only'];
    public const TTL_HOURS = [12, 24, 48, 72];
    public const INTERVALS = ['hourly', 'twicedaily', 'daily'];

    /** Keys the page may change; every other key of the config is kept as stored. */
    public const KEYS = [
        'enabled',
        'strategy',
        'ttl_hours',
        'cron_interval',
        'show_stale_indicator',
        'plugin_updater_blacklist',
        'plugin_updater_whitelist',
    ];

    /** Longest host list and entry accepted from the page. */
    private const MAX_ENTRIES = 200;
    private const MAX_ENTRY_LENGTH = 200;

    /** Endpoint categories with their own "last successful check" timestamp. */
    private const CATEGORIES = ['plugins', 'themes', 'core', 'translations'];

    public function id(): string {
        return 'update-optimizer';
    }

    public function view(): string {
        return 'tools';
    }

    public function sections(): array {
        return ['updates' => __('Update Optimizer', 'altos')];
    }

    public function title(): string {
        return __('Update Optimizer', 'altos');
    }

    /** Loaded on use: the page file is included for every admin request of the app. */
    private function optimizer(): SAPM_Update_Optimizer {
        if (!class_exists('SAPM_Update_Optimizer')) {
            require_once SAPM_PLUGIN_DIR . 'includes/class-sapm-update-optimizer.php';
        }
        return SAPM_Update_Optimizer::get_instance();
    }

    public function data(string $section = ''): array {
        $config = $this->optimizer()->get_config();
        $blacklist = self::clean_list($config['plugin_updater_blacklist'] ?? []);
        $whitelist = self::clean_list($config['plugin_updater_whitelist'] ?? []);

        $installed = [];
        foreach (SAPM_Update_Optimizer::get_installed_plugin_updaters() as $endpoint => $name) {
            $endpoint = (string) $endpoint;
            $installed[] = [
                'endpoint' => $endpoint,
                'name' => (string) $name,
                // Blocked = in the blacklist and not let through by the whitelist (block_all_update_requests / maybe_block_update_request).
                'blocked' => in_array($endpoint, $blacklist, true) && !self::list_matches($whitelist, $endpoint),
            ];
        }
        $installed_endpoints = array_column($installed, 'endpoint');

        $strategy = in_array($config['strategy'] ?? '', self::STRATEGIES, true) ? (string) $config['strategy'] : 'cron_only';
        $interval = in_array($config['cron_interval'] ?? '', self::INTERVALS, true) ? (string) $config['cron_interval'] : 'twicedaily';
        $ttl = in_array((int) ($config['ttl_hours'] ?? 24), self::TTL_HOURS, true) ? (int) $config['ttl_hours'] : 24;

        return [
            'enabled' => !empty($config['enabled']),
            'strategy' => $strategy,
            // The code default (Cron only) carries the Recommended badge, a decision of the user.
            'recommended' => (string) (SAPM_Update_Optimizer::default_config()['strategy'] ?? ''),
            'ttlHours' => $ttl,
            'cronInterval' => $interval,
            'showStale' => !empty($config['show_stale_indicator']),
            'allowedPages' => array_values(array_map('strval', (array) ($config['allowed_pages'] ?? []))),
            'plugins' => $installed,
            // Blacklist entries without a switch above (custom hosts and known hosts of plugins not installed).
            'customBlacklist' => array_values(array_diff($blacklist, $installed_endpoints)),
            'whitelist' => $whitelist,
            'freshness' => $this->freshness(),
            'cronDisabled' => defined('DISABLE_WP_CRON') && DISABLE_WP_CRON,
            'saveAction' => self::SAVE_ACTION,
            'checkAction' => self::CHECK_ACTION,
            'text' => [
                'on' => __('On', 'altos'),
                'off' => __('Off', 'altos'),
                'strategies' => [
                    'ttl_extension' => __('Longer cache', 'altos'),
                    'page_specific' => __('Page-specific', 'altos'),
                    'cron_only' => __('Cron only', 'altos'),
                ],
                'checking' => __('Checking for updates...', 'altos'),
                'intervals' => [
                    'hourly' => __('every hour', 'altos'),
                    'twicedaily' => __('twice a day', 'altos'),
                    'daily' => __('once a day', 'altos'),
                ],
            ],
            'versions' => [
                self::OPTION => ALTOS_UI_Store::version_of(self::OPTION, []),
            ],
        ];
    }

    /**
     * Top bar (design 09): Turn on while the optimizer is off. It switches the main switch on and saves the
     * changes of the page (view-update-optimizer.js); while it is on, Save changes shows with changes only.
     */
    public function topbar_actions(string $section, array $data): array {
        $on = !empty($data['enabled']);
        return [[
            'label' => __('Turn on', 'altos'),
            'variant' => 'primary',
            'attrs' => ['id' => 'altos-uo-turn-on', 'aria-describedby' => 'altos-uo-main-desc', 'hidden' => $on, 'disabled' => $on],
        ]];
    }

    public function ajax_actions(): array {
        return [
            self::SAVE_ACTION => [$this, 'save'],
            self::CHECK_ACTION => [$this, 'check_now'],
        ];
    }

    /**
     * Save the changed settings (top-level keys of KEYS). Cron events follow the new strategy and interval
     * through SAPM_Update_Optimizer::save_config(), which finds the option already written and does not write again.
     *
     * @return array|WP_Error
     */
    public function save() {
        $result = ALTOS_UI_Store::save_request(self::OPTION, [$this, 'sanitize'], [
            'default' => [],
            'keys' => self::KEYS,
            'max_depth' => 1,
            'note' => 'Update Optimizer',
        ]);
        if (is_wp_error($result)) {
            return $result;
        }
        if (!empty($result['changed']) && is_array($result['value']) && !ALTOS_UI_Store::previewing()) {
            $this->optimizer()->save_config($result['value']);
        }
        $result['message'] = __('Settings saved', 'altos');
        $result['enabled'] = !empty($result['value']['enabled']);
        $result['freshness'] = $this->freshness();
        return $result;
    }

    /**
     * Sanitizer of the stored config: SAPM_Admin::sanitize_update_optimizer_config(), but an unknown choice or an invalid host list is rejected first instead of silently replaced.
     * The result is the full effective config (defaults plus stored keys), so save_config() sees no difference.
     *
     * @param mixed $merged Stored value with the changes applied.
     * @return array|WP_Error
     */
    public function sanitize($merged) {
        $merged = is_array($merged) ? $merged : [];
        $clean = array_merge($this->optimizer()->get_config(), $merged);

        if (!in_array($clean['strategy'] ?? '', self::STRATEGIES, true)) {
            return self::invalid(__('Unknown strategy.', 'altos'));
        }
        if (!in_array($clean['cron_interval'] ?? '', self::INTERVALS, true)) {
            return self::invalid(__('Unknown check interval.', 'altos'));
        }
        $ttl = $clean['ttl_hours'] ?? null;
        if (!is_numeric($ttl) || !in_array((int) $ttl, self::TTL_HOURS, true)) {
            return self::invalid(__('Unknown cache time.', 'altos'));
        }
        foreach (['plugin_updater_blacklist', 'plugin_updater_whitelist'] as $key) {
            $list = $clean[$key] ?? [];
            if (!is_array($list) || count($list) > self::MAX_ENTRIES) {
                return self::invalid(__('The host list is not valid.', 'altos'));
            }
            foreach ($list as $entry) {
                if (!is_string($entry) || strlen($entry) > self::MAX_ENTRY_LENGTH) {
                    return self::invalid(__('The host list is not valid.', 'altos'));
                }
            }
        }
        return array_merge($clean, SAPM_Admin::sanitize_update_optimizer_config($clean));
    }

    /**
     * Run plugin, theme and core checks now (SAPM_Update_Optimizer::force_update_check()): no successful plugins
     * check means HTTP 502 and the cached data stays.
     *
     * @return array|WP_Error
     */
    public function check_now() {
        $result = $this->optimizer()->force_update_check();
        if (empty($result['success'])) {
            return new WP_Error(
                'check_failed',
                __('The update check failed. The previous update data was kept, please try again later.', 'altos'),
                ['status' => 502, 'result' => $result]
            );
        }
        $breakdown = SAPM_Update_Optimizer::get_update_breakdown();
        return [
            'message' => __('Check completed', 'altos'),
            'plugin_count' => $breakdown['plugins'],
            'theme_count' => $breakdown['themes'],
            'translation_count' => $breakdown['translations'],
            'core_count' => $breakdown['core'],
            'total_count' => $breakdown['total'],
            'result' => $result,
            'freshness' => $this->freshness(),
        ];
    }

    /**
     * Age of the update data: last successful check per category (sapm_last_update_checks, before 2.0 one
     * timestamp in sapm_last_update_check), the stale limit of the strategy, update counts and the ALTOS cron.
     */
    public function freshness(): array {
        $this->optimizer();
        $checks = get_option('sapm_last_update_checks', []);
        $checks = is_array($checks) ? $checks : [];
        $legacy = (int) get_option('sapm_last_update_check', 0);
        $now = time();
        $labels = [
            'plugins' => __('Plugins', 'altos'),
            'themes' => __('Themes', 'altos'),
            'core' => __('WordPress core', 'altos'),
            'translations' => __('Translations', 'altos'),
        ];
        $rows = [];
        foreach (self::CATEGORIES as $category) {
            $time = $checks ? (int) ($checks[$category] ?? 0) : $legacy;
            $rows[] = [
                'key' => $category,
                'label' => $labels[$category],
                'time' => $time,
                'text' => self::when($time, $now),
            ];
        }
        $plugins = (int) $rows[0]['time'];
        $stale_hours = $this->stale_hours();
        $age_hours = $plugins ? max(0, $now - $plugins) / 3600 : null;

        $breakdown = SAPM_Update_Optimizer::get_update_breakdown();
        $next_cron = wp_next_scheduled('sapm_cron_update_check');
        $last_cron = (int) get_option('sapm_last_cron_update_check', 0);

        $out = [
            'checks' => $rows,
            'staleHours' => $stale_hours,
            'ageHours' => $age_hours === null ? null : round($age_hours, 1),
            'stale' => $age_hours === null || $age_hours > $stale_hours,
            'counts' => [
                'plugins' => (int) $breakdown['plugins'],
                'themes' => (int) $breakdown['themes'],
                'core' => (int) $breakdown['core'],
                'translations' => (int) $breakdown['translations'],
            ],
            'lastCron' => $last_cron ? self::when($last_cron, $now) : '',
            'nextCron' => $next_cron ? self::when((int) $next_cron, $now) : '',
        ];
        // Texts of the Update data card, so the script redraws it without its own copy of the math.
        $out['view'] = [
            'bar' => $this->age_bar($out),
            'last' => $this->last_check_text($out),
            'title' => $this->checks_title($out),
        ];
        return $out;
    }

    /**
     * Age bar of the Update data card: the bar spans twice the stale limit, the first segment is the age of the
     * plugins check, the second the fresh time left, the third the time after the limit. Same math as view-update-optimizer.js.
     *
     * @param array $fresh freshness()
     * @return array{tone:string,label:string,segments:float[],limitText:string,endText:string}
     */
    public function age_bar(array $fresh): array {
        $limit = max(1, (int) ($fresh['staleHours'] ?? 14));
        $age = $fresh['ageHours'] ?? null;
        $stale = !empty($fresh['stale']);
        if ($age === null) {
            $tone = 'never';
            $label = __('Never checked', 'altos');
            $segments = [0, 0, 2 * $limit];
        } else {
            $age = max(0.0, (float) $age);
            $shown = min($age, 2 * $limit);
            $hours = (int) round($age);
            $tone = $stale ? 'warn' : 'ok';
            $label = sprintf(
                /* translators: 1: Fresh or Stale, 2: age in hours */
                __('%1$s, %2$d h old', 'altos'),
                $stale ? __('Stale', 'altos') : __('Fresh', 'altos'),
                $hours
            );
            $segments = [round($shown, 2), round(max(0, $limit - $shown), 2), round(2 * $limit - max($shown, $limit), 2)];
        }
        return [
            'tone' => $tone,
            'label' => $label,
            'segments' => $segments,
            /* translators: %d: hours */
            'limitText' => sprintf(__('%d h, stale after this', 'altos'), $limit),
            /* translators: %d: hours */
            'endText' => sprintf(__('%d h', 'altos'), 2 * $limit),
        ];
    }

    /**
     * "Last check" value: time of the last successful plugins check.
     */
    public function last_check_text(array $fresh): string {
        foreach ((array) ($fresh['checks'] ?? []) as $row) {
            if (($row['key'] ?? '') === 'plugins') {
                return (string) ($row['text'] ?? '');
            }
        }
        return __('Never', 'altos');
    }

    /**
     * Title of the "Last check" value: the last successful check of every kind and the ALTOS background check.
     */
    public function checks_title(array $fresh): string {
        $lines = [];
        foreach ((array) ($fresh['checks'] ?? []) as $row) {
            $lines[] = (string) ($row['label'] ?? '') . ': ' . (string) ($row['text'] ?? '');
        }
        if (!empty($fresh['lastCron'])) {
            $lines[] = __('Last ALTOS background check', 'altos') . ': ' . (string) $fresh['lastCron'];
        }
        if (!empty($fresh['nextCron'])) {
            $lines[] = __('Next ALTOS background check', 'altos') . ': ' . (string) $fresh['nextCron'];
        }
        return implode("\n", $lines);
    }

    /**
     * Hours after which the optimizer treats update data as stale (SAPM_Update_Optimizer::max_stale_hours()).
     */
    private function stale_hours(): int {
        try {
            $method = new ReflectionMethod(SAPM_Update_Optimizer::class, 'max_stale_hours');
            if (PHP_VERSION_ID < 80100) {
                // Needed only before PHP 8.1; deprecated since 8.5.
                $method->setAccessible(true);
            }
            return max(1, (int) $method->invoke($this->optimizer()));
        } catch (ReflectionException $e) {
            return 14;
        }
    }

    /**
     * "3 hours ago (24 Nov 2026 06:02)", "in 2 hours (...)" or "Never".
     */
    private static function when(int $time, int $now): string {
        if ($time <= 0) {
            return __('Never', 'altos');
        }
        $date = date_i18n(get_option('date_format', 'Y-m-d') . ' ' . get_option('time_format', 'H:i'), $time);
        /* translators: 1: time span like "3 hours", 2: date and time */
        $pattern = $time <= $now ? __('%1$s ago (%2$s)', 'altos') : __('in %1$s (%2$s)', 'altos');
        return sprintf($pattern, human_time_diff($time, $now), $date);
    }

    /**
     * Trimmed, non-empty, unique strings.
     *
     * @param mixed $list
     * @return string[]
     */
    private static function clean_list($list): array {
        $out = [];
        foreach ((array) $list as $entry) {
            $entry = trim((string) $entry);
            if ($entry !== '' && !in_array($entry, $out, true)) {
                $out[] = $entry;
            }
        }
        return $out;
    }

    /**
     * Does a URL (here a known endpoint) match a host list the way the optimizer matches it (substring, any case)?
     *
     * @param string[] $list
     */
    private static function list_matches(array $list, string $url): bool {
        foreach ($list as $pattern) {
            if ($pattern !== '' && stripos($url, $pattern) !== false) {
                return true;
            }
        }
        return false;
    }

    private static function invalid(string $message): WP_Error {
        return new WP_Error('invalid_value', $message, ['status' => 400]);
    }
}

ALTOS_UI_Page::register(new ALTOS_Page_Update_Optimizer());
