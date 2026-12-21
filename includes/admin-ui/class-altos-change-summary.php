<?php
/**
 * ALTOS: one readable sentence for a change log entry ("Smush blocked on Posts - list", "REST API switched to
 * Whitelist"), built from the stored old and new value of the entry, the area it came from and a relative time
 * ("Today, 09:12"). Entries whose values cannot be compared fall back to the name of the setting.
 *
 * @package ALTOS
 */

if (!defined('ABSPATH')) {
    exit;
}

final class ALTOS_Change_Summary {

    private const REQUEST_TYPES = ['ajax' => 'AJAX', 'rest' => 'REST API', 'cron' => 'WP-Cron', 'cli' => 'WP-CLI'];

    private const BOOLEAN_OPTIONS = [
        'sapm_admin_filtering',
        'sapm_cascade_blocking_enabled',
        'sapm_perf_enabled',
        'sapm_perf_frontend_enabled',
        'sapm_request_type_sampling_enabled',
    ];

    /** @var callable|null fn(string $type, string $key): string, type plugin | screen | context */
    private static $resolver = null;

    /** @var array<string,array<string,string>> */
    private static $names = [];

    /** @var bool Simple mode wording (turned on / off) while text() runs */
    private static $simple = false;

    /** Replace the name lookup (tests); null restores the default one. */
    public static function set_resolver(?callable $resolver): void {
        self::$resolver = $resolver;
        self::$names = [];
    }

    // -- Sentence ---------------------------------------------------------------------

    /**
     * Sentence of an entry of ALTOS_Change_Log::query() (option_name, old_exists, old_value, new_exists, new_value,
     * note, action). $simple words rule states as in Simple mode (turned on / off).
     */
    public static function text(array $entry, bool $simple = false): string {
        self::$simple = $simple;
        try {
            return self::sentence($entry);
        } finally {
            self::$simple = false;
        }
    }

    private static function sentence(array $entry): string {
        $option = (string) ($entry['option_name'] ?? '');
        if (!array_key_exists('old_value', $entry) && !array_key_exists('new_value', $entry)) {
            return self::fallback($entry);
        }
        $old = !empty($entry['old_exists']) ? ($entry['old_value'] ?? null) : null;
        $new = !empty($entry['new_exists']) ? ($entry['new_value'] ?? null) : null;
        if (self::truncated($old) || self::truncated($new)) {
            return self::fallback($entry);
        }
        if (empty($entry['new_exists']) && !empty($entry['old_exists'])) {
            /* translators: %s: setting */
            return sprintf(__('%s reset to default', 'altos'), self::option_label($option));
        }
        $text = self::describe($option, $old, $new, (string) ($entry['note'] ?? ''));
        return $text !== '' ? $text : self::fallback($entry);
    }

    private static function fallback(array $entry): string {
        $label = self::option_label((string) ($entry['option_name'] ?? ''));
        /* translators: %s: setting */
        return sprintf(__('%s changed', 'altos'), $label);
    }

    /**
     * @param mixed $old
     * @param mixed $new
     */
    private static function describe(string $option, $old, $new, string $note): string {
        switch ($option) {
            case 'sapm_plugin_rules':
                return self::plugin_rules(self::arr($old), self::arr($new), $note);
            case 'altos_network_rules':
                $text = self::plugin_rules(self::arr($old), self::arr($new), $note);
                /* translators: %s: description of a change of the rules */
                return $text !== '' ? sprintf(__('Network: %s', 'altos'), $text) : '';
            case 'altos_network_enforced':
                return self::network_locks(self::arr($old), self::arr($new));
            case 'sapm_request_type_rules':
                return self::request_types(self::arr($old), self::arr($new));
            case 'sapm_frontend_rules':
                return self::frontend_rules(self::arr($old), self::arr($new));
            case 'sapm_conditional_rules':
                return self::conditions(self::arr($old), self::arr($new));
            case 'sapm_mode':
                if ((string) $old === (string) $new) {
                    return '';
                }
                return (string) $new === 'auto' ? __('Automatic mode turned on', 'altos') : __('Automatic mode turned off', 'altos');
            case 'sapm_frontend_settings':
                return self::switches($old, $new, [
                    'enabled' => __('Frontend optimizer', 'altos'),
                    'admin_bypass' => __('Admin bypass', 'altos'),
                    'wc_protection' => __('WooCommerce protection', 'altos'),
                    'sampling_enabled' => __('Frontend sampling', 'altos'),
                    'asset_audit' => __('Asset audit', 'altos'),
                    'url_patterns' => __('URL patterns', 'altos'),
                ], __('Frontend settings changed', 'altos'));
            case 'sapm_update_optimizer_config':
                return self::update_optimizer(self::arr($old), self::arr($new));
            case 'altos_ui_features':
                return self::switches($old, $new, [
                    'admin_bar_menu' => __('Admin bar menu', 'altos'),
                    'quick_panel' => __('Quick panel', 'altos'),
                ], __('Admin features changed', 'altos'));
            case 'sapm_logic_fixes':
                return self::switches($old, $new, [
                    'admin' => __('Admin fixes', 'altos'),
                    'frontend' => __('Frontend fixes', 'altos'),
                ], __('Logic fixes changed', 'altos'));
            case 'sapm_protected_plugins':
                return self::protected_plugins(self::arr($old), self::arr($new));
            case 'altos_dismissed_suggestions':
                return self::dismissed(self::arr($old), self::arr($new));
            case 'sapm_mu_consent':
                if ((string) $new === 'granted') {
                    return __('MU loader turned on', 'altos');
                }
                return (string) $new === 'declined' ? __('MU loader turned off', 'altos') : __('MU loader reset', 'altos');
        }
        if (in_array($option, self::BOOLEAN_OPTIONS, true)) {
            return self::on_off(self::option_label($option), !empty($new));
        }
        if (is_scalar($new) && !is_bool($new) && (string) $new !== '' && (string) $old !== (string) $new) {
            /* translators: 1: setting, 2: new value */
            return sprintf(__('%1$s set to %2$s', 'altos'), self::option_label($option), (string) $new);
        }
        return '';
    }

    // -- Rules ------------------------------------------------------------------------

    /**
     * Admin screen rules: target (screen, _group_x, _global_admin) => plugin file => enabled | disabled | defer.
     */
    private static function plugin_rules(array $old, array $new, string $note): string {
        $changes = [];
        foreach (self::keys($old, $new) as $target) {
            $o = self::arr($old[$target] ?? []);
            $n = self::arr($new[$target] ?? []);
            foreach (self::keys($o, $n) as $plugin) {
                $before = isset($o[$plugin]) && is_string($o[$plugin]) ? $o[$plugin] : null;
                $after = isset($n[$plugin]) && is_string($n[$plugin]) ? $n[$plugin] : null;
                if ($before !== $after) {
                    $changes[] = [(string) $target, (string) $plugin, $after];
                }
            }
        }
        $count = count($changes);
        if ($count === 0) {
            return '';
        }
        if ($count === 1) {
            return self::rule_sentence(self::name('plugin', $changes[0][1]), $changes[0][2], self::target_label($changes[0][0]));
        }
        if (strpos($note, 'Suggestions') === 0) {
            /* translators: %d: number of rules */
            return sprintf(_n('Applied %d suggested rule', 'Applied %d suggested rules', $count, 'altos'), $count);
        }
        if (!self::has_values($new)) {
            return __('All admin screen rules removed', 'altos');
        }
        /* translators: %d: number of rules */
        return self::many($changes, 'target_label', __('admin screens', 'altos'), _n('%d admin screen rule changed', '%d admin screen rules changed', $count, 'altos'));
    }

    /**
     * Locks of the network rules: target => plugin file => true.
     */
    private static function network_locks(array $old, array $new): string {
        $changes = [];
        foreach (self::keys($old, $new) as $target) {
            $o = self::arr($old[$target] ?? []);
            $n = self::arr($new[$target] ?? []);
            foreach (self::keys($o, $n) as $plugin) {
                $before = !empty($o[$plugin]);
                $after = !empty($n[$plugin]);
                if ($before !== $after) {
                    $changes[] = [(string) $target, (string) $plugin, $after];
                }
            }
        }
        $count = count($changes);
        if ($count === 0) {
            return '';
        }
        if ($count === 1) {
            list($target, $plugin, $locked) = $changes[0];
            return $locked
                /* translators: 1: plugin, 2: screen, group or Global */
                ? sprintf(__('Network: %1$s locked on %2$s', 'altos'), self::name('plugin', $plugin), self::target_label($target))
                /* translators: 1: plugin, 2: screen, group or Global */
                : sprintf(__('Network: %1$s unlocked on %2$s', 'altos'), self::name('plugin', $plugin), self::target_label($target));
        }
        /* translators: %d: number of locks */
        return sprintf(_n('Network: %d rule lock changed', 'Network: %d rule locks changed', $count, 'altos'), $count);
    }

    /**
     * Frontend rules: page type (or _global) => _mode, disabled_plugins, enabled_plugins. A plugin in both lists
     * counts as blocked, as in the matrix.
     */
    private static function frontend_rules(array $old, array $new): string {
        $changes = [];
        foreach (self::keys($old, $new) as $ctx) {
            $o = self::arr($old[$ctx] ?? []);
            $n = self::arr($new[$ctx] ?? []);
            $plugins = array_unique(array_merge(
                self::strings($o['disabled_plugins'] ?? []),
                self::strings($o['enabled_plugins'] ?? []),
                self::strings($n['disabled_plugins'] ?? []),
                self::strings($n['enabled_plugins'] ?? [])
            ));
            foreach ($plugins as $plugin) {
                $before = self::cell($o, $plugin);
                $after = self::cell($n, $plugin);
                if ($before !== $after) {
                    $changes[] = [(string) $ctx, $plugin, $after];
                }
            }
        }
        $count = count($changes);
        if ($count === 0) {
            return '';
        }
        if ($count === 1) {
            return self::rule_sentence(self::name('plugin', $changes[0][1]), $changes[0][2], self::context_label($changes[0][0]));
        }
        if (!self::has_values($new)) {
            return __('All frontend rules removed', 'altos');
        }
        /* translators: %d: number of rules */
        return self::many($changes, 'context_label', __('page types', 'altos'), _n('%d frontend rule changed', '%d frontend rules changed', $count, 'altos'));
    }

    private static function cell(array $entry, string $plugin): ?string {
        if (in_array($plugin, self::strings($entry['disabled_plugins'] ?? []), true)) {
            return 'disabled';
        }
        return in_array($plugin, self::strings($entry['enabled_plugins'] ?? []), true) ? 'enabled' : null;
    }

    /**
     * Several rule changes: all on one target, all of one plugin, else the count.
     *
     * @param array<int,array{0:string,1:string,2:?string}> $changes target, plugin, new state
     */
    private static function many(array $changes, string $where_label, string $targets_word, string $count_text): string {
        $count = count($changes);
        $targets = array_unique(array_column($changes, 0));
        $plugins = array_unique(array_column($changes, 1));
        if (count($targets) === 1) {
            /* translators: 1: number of rules, 2: screen, group or page type */
            return sprintf(_n('%1$d rule changed on %2$s', '%1$d rules changed on %2$s', $count, 'altos'), $count, call_user_func([__CLASS__, $where_label], (string) reset($targets)));
        }
        if (count($plugins) === 1) {
            /* translators: 1: plugin, 2: number, 3: "admin screens" or "page types" */
            return sprintf(__('%1$s changed on %2$d %3$s', 'altos'), self::name('plugin', (string) reset($plugins)), count($targets), $targets_word);
        }
        return sprintf($count_text, $count);
    }

    private static function rule_sentence(string $plugin, ?string $state, string $where): string {
        if (self::$simple) {
            if ($state === null) {
                /* translators: 1: plugin, 2: screen or page type */
                return sprintf(__('%1$s back to default on %2$s', 'altos'), $plugin, $where);
            }
            return $state === 'disabled'
                /* translators: 1: plugin, 2: screen or page type */
                ? sprintf(__('%1$s turned off on %2$s', 'altos'), $plugin, $where)
                /* translators: 1: plugin, 2: screen or page type */
                : sprintf(__('%1$s loads on %2$s', 'altos'), $plugin, $where);
        }
        switch ($state) {
            case 'enabled':
                /* translators: 1: plugin, 2: screen, group or page type */
                return sprintf(__('%1$s enabled on %2$s', 'altos'), $plugin, $where);
            case 'disabled':
                /* translators: 1: plugin, 2: screen, group or page type */
                return sprintf(__('%1$s blocked on %2$s', 'altos'), $plugin, $where);
            case 'defer':
                /* translators: 1: plugin, 2: screen, group or page type */
                return sprintf(__('%1$s deferred on %2$s', 'altos'), $plugin, $where);
        }
        /* translators: 1: plugin, 2: screen, group or page type */
        return sprintf(__('%1$s set to Default on %2$s', 'altos'), $plugin, $where);
    }

    private static function target_label(string $target): string {
        if ($target === '_global_admin' || $target === '_global') {
            return __('Global', 'altos');
        }
        if (strpos($target, '_group_') === 0) {
            $group = substr($target, 7);
            $labels = class_exists('ALTOS_Page_Admin_Screens') ? ALTOS_Page_Admin_Screens::group_labels() : [];
            /* translators: %s: screen group */
            return sprintf(__('%s group', 'altos'), $labels[$group] ?? ucfirst(str_replace(['-', '_'], ' ', $group)));
        }
        return self::name('screen', $target);
    }

    private static function context_label(string $ctx): string {
        return $ctx === '_global' ? __('every page type', 'altos') : self::name('context', $ctx);
    }

    /**
     * Request types: type => _mode (passthrough | whitelist | blacklist), default_plugins, disabled_plugins, ...
     */
    private static function request_types(array $old, array $new): string {
        $types = [];
        foreach (self::keys($old, $new) as $type) {
            $o = self::arr($old[$type] ?? []);
            $n = self::arr($new[$type] ?? []);
            if (self::same($o, $n)) {
                continue;
            }
            $types[(string) $type] = [$o, $n];
        }
        if (count($types) !== 1) {
            return $types ? __('Request type rules changed', 'altos') : '';
        }
        $type = (string) key($types);
        list($o, $n) = $types[$type];
        $label = self::REQUEST_TYPES[$type] ?? strtoupper($type);
        $mode_before = (string) ($o['_mode'] ?? 'passthrough');
        $mode_after = (string) ($n['_mode'] ?? 'passthrough');
        if ($mode_before !== $mode_after) {
            $modes = ['passthrough' => __('Load all', 'altos'), 'whitelist' => __('Whitelist', 'altos'), 'blacklist' => __('Blacklist', 'altos')];
            /* translators: 1: request type, 2: mode */
            return sprintf(__('%1$s switched to %2$s', 'altos'), $label, $modes[$mode_after] ?? $mode_after);
        }
        $lists = ['default_plugins' => __('whitelist', 'altos'), 'disabled_plugins' => __('blacklist', 'altos')];
        $moved = [];
        foreach ($lists as $key => $list) {
            $before = self::strings($o[$key] ?? []);
            $after = self::strings($n[$key] ?? []);
            foreach (array_diff($after, $before) as $plugin) {
                /* translators: 1: plugin, 2: request type, 3: "whitelist" or "blacklist" */
                $moved[] = sprintf(__('%1$s added to the %2$s %3$s', 'altos'), self::name('plugin', $plugin), $label, $list);
            }
            foreach (array_diff($before, $after) as $plugin) {
                /* translators: 1: plugin, 2: request type, 3: "whitelist" or "blacklist" */
                $moved[] = sprintf(__('%1$s removed from the %2$s %3$s', 'altos'), self::name('plugin', $plugin), $label, $list);
            }
        }
        if (count($moved) === 1) {
            return $moved[0];
        }
        /* translators: %s: request type */
        return sprintf(__('%s rules changed', 'altos'), $label);
    }

    /**
     * Conditions: list of rules (plugin, scope, device, role, users, enabled, then, ...).
     */
    private static function conditions(array $old, array $new): string {
        $key = static function ($rule): string {
            return (string) wp_json_encode($rule);
        };
        $old_keys = array_map($key, array_values($old));
        $new_keys = array_map($key, array_values($new));
        $added = array_values(array_diff_key(array_values($new), array_flip(array_keys(array_intersect($new_keys, $old_keys)))));
        $removed = array_values(array_diff_key(array_values($old), array_flip(array_keys(array_intersect($old_keys, $new_keys)))));
        $plugin = static function ($rule): string {
            return self::name('plugin', is_array($rule) ? (string) ($rule['plugin'] ?? '') : '');
        };
        if (count($added) === 1 && !$removed) {
            /* translators: %s: plugin */
            return sprintf(__('Condition added for %s', 'altos'), $plugin($added[0]));
        }
        if (count($removed) === 1 && !$added) {
            /* translators: %s: plugin */
            return sprintf(__('Condition for %s removed', 'altos'), $plugin($removed[0]));
        }
        if (count($added) === 1 && count($removed) === 1) {
            $a = self::arr($added[0]);
            $r = self::arr($removed[0]);
            if (!empty($a['enabled']) !== !empty($r['enabled'])) {
                return !empty($a['enabled'])
                    /* translators: %s: plugin */
                    ? sprintf(__('Condition for %s resumed', 'altos'), $plugin($a))
                    /* translators: %s: plugin */
                    : sprintf(__('Condition for %s paused', 'altos'), $plugin($a));
            }
            /* translators: %s: plugin */
            return sprintf(__('Condition for %s changed', 'altos'), $plugin($a));
        }
        if (!$new && $old) {
            return __('All conditions removed', 'altos');
        }
        $count = max(count($added), count($removed));
        /* translators: %d: number of conditions */
        return $count > 0 ? sprintf(_n('%d condition changed', '%d conditions changed', $count, 'altos'), $count) : '';
    }

    private static function update_optimizer(array $old, array $new): string {
        if (!empty($old['enabled']) !== !empty($new['enabled'])) {
            return self::on_off(__('Update Optimizer', 'altos'), !empty($new['enabled']));
        }
        $before = (string) ($old['strategy'] ?? '');
        $after = (string) ($new['strategy'] ?? '');
        if ($before !== $after && $after !== '') {
            $labels = ['ttl_extension' => __('Longer cache', 'altos'), 'page_specific' => __('Page-specific', 'altos'), 'cron_only' => __('Cron only', 'altos')];
            /* translators: %s: strategy */
            return sprintf(__('Update Optimizer strategy set to %s', 'altos'), $labels[$after] ?? $after);
        }
        return self::same($old, $new) ? '' : __('Update Optimizer settings changed', 'altos');
    }

    private static function protected_plugins(array $old, array $new): string {
        $before = self::strings($old);
        $after = self::strings($new);
        $added = array_values(array_diff($after, $before));
        $removed = array_values(array_diff($before, $after));
        if (count($added) === 1 && !$removed) {
            /* translators: %s: plugin */
            return sprintf(__('%s protected', 'altos'), self::name('plugin', $added[0]));
        }
        if (count($removed) === 1 && !$added) {
            /* translators: %s: plugin */
            return sprintf(__('%s no longer protected', 'altos'), self::name('plugin', $removed[0]));
        }
        return $added || $removed ? __('Protected plugins changed', 'altos') : '';
    }

    private static function dismissed(array $old, array $new): string {
        $added = count(array_diff_key($new, $old));
        $removed = count(array_diff_key($old, $new));
        if ($added > 0 && $removed === 0) {
            /* translators: %d: number of suggestions */
            return sprintf(_n('%d suggestion dismissed', '%d suggestions dismissed', $added, 'altos'), $added);
        }
        if ($removed > 0 && $added === 0) {
            /* translators: %d: number of suggestions */
            return sprintf(_n('%d suggestion restored', '%d suggestions restored', $removed, 'altos'), $removed);
        }
        return $added || $removed ? __('Dismissed suggestions changed', 'altos') : '';
    }

    /**
     * Settings stored as one array of switches: one changed switch is named, more are summed up.
     *
     * @param mixed                $old
     * @param mixed                $new
     * @param array<string,string> $labels
     */
    private static function switches($old, $new, array $labels, string $many): string {
        $old = self::arr($old);
        $new = self::arr($new);
        $changed = [];
        foreach (self::keys($old, $new) as $key) {
            if (!self::same($old[$key] ?? null, $new[$key] ?? null)) {
                $changed[] = (string) $key;
            }
        }
        if (count($changed) !== 1) {
            return $changed ? $many : '';
        }
        $key = $changed[0];
        $label = $labels[$key] ?? ucfirst(str_replace('_', ' ', $key));
        $value = $new[$key] ?? null;
        if (is_bool($value) || $value === null || in_array($value, [0, 1, '0', '1'], true)) {
            return self::on_off($label, !empty($value));
        }
        /* translators: %s: setting */
        return sprintf(__('%s changed', 'altos'), $label);
    }

    private static function on_off(string $label, bool $on): string {
        return $on
            /* translators: %s: setting or feature */
            ? sprintf(__('%s turned on', 'altos'), $label)
            /* translators: %s: setting or feature */
            : sprintf(__('%s turned off', 'altos'), $label);
    }

    // -- Area and time ----------------------------------------------------------------

    /**
     * Where a change came from, for the "By" column: the ALTOS page of the note ("Admin screens: copy rules" is
     * Admin screens), WP-CLI, Import or automatic changes, else the area of the setting.
     */
    public static function area(array $entry): string {
        $source = (string) ($entry['source'] ?? '');
        $fixed = [
            'cli' => __('WP-CLI', 'altos'),
            'import' => __('Import', 'altos'),
            'cron' => __('automatic', 'altos'),
            'undo' => __('Undo', 'altos'),
            'migration' => __('Update', 'altos'),
            'network' => __('Network', 'altos'),
            'ai' => __('AI assistant', 'altos'),
        ];
        if (isset($fixed[$source])) {
            return $fixed[$source];
        }
        $note = trim((string) ($entry['note'] ?? ''));
        $page = trim(explode(':', $note, 2)[0]);
        $pages = [
            'Admin screens' => __('Admin screens', 'altos'),
            'Admin screens (Simple)' => __('Admin screens', 'altos'),
            'Quick panel' => __('Quick panel', 'altos'),
            'Frontend panel' => __('Frontend panel', 'altos'),
            'Frontend rules' => __('Frontend', 'altos'),
            'Frontend settings' => __('Frontend', 'altos'),
            'Asset rules' => __('Assets', 'altos'),
            'Request types' => __('Request types', 'altos'),
            'Conditions' => __('Conditions', 'altos'),
            'Suggestions' => __('Suggestions', 'altos'),
            'Protected plugins' => __('Dependencies', 'altos'),
            'Update Optimizer' => __('Update Optimizer', 'altos'),
            'Tools' => __('Tools', 'altos'),
            'Settings' => __('Settings', 'altos'),
            'Speed up the admin' => __('Overview', 'altos'),
        ];
        if ($page !== '') {
            return $pages[$page] ?? $page;
        }
        $options = [
            'sapm_plugin_rules' => __('Admin screens', 'altos'),
            'sapm_frontend_rules' => __('Frontend', 'altos'),
            'sapm_frontend_settings' => __('Frontend', 'altos'),
            'sapm_request_type_rules' => __('Request types', 'altos'),
            'sapm_conditional_rules' => __('Conditions', 'altos'),
            'sapm_update_optimizer_config' => __('Update Optimizer', 'altos'),
        ];
        $option = (string) ($entry['option_name'] ?? '');
        if (isset($options[$option])) {
            return $options[$option];
        }
        return class_exists('ALTOS_Page_Overview') ? ALTOS_Page_Overview::source_label($source) : $source;
    }

    /**
     * Relative time of the site: "Today, 09:12", "Yesterday, 16:40", then "21 Nov" ("21 Nov, 11:05" with
     * $time_always) and the year for older years.
     */
    public static function when(int $time, int $now, bool $time_always = false): string {
        if ($time <= 0) {
            return '';
        }
        $clock = function_exists('get_option') ? (string) get_option('time_format', 'H:i') : 'H:i';
        $day = self::local('Y-m-d', $time);
        if ($day === self::local('Y-m-d', $now)) {
            /* translators: %s: time of day */
            return sprintf(__('Today, %s', 'altos'), self::local($clock, $time));
        }
        if ($day === self::local('Y-m-d', $now - DAY_IN_SECONDS)) {
            /* translators: %s: time of day */
            return sprintf(__('Yesterday, %s', 'altos'), self::local($clock, $time));
        }
        if (self::local('Y', $time) === self::local('Y', $now)) {
            /* translators: short date without the year, PHP date format (https://www.php.net/manual/datetime.format.php) */
            $format = _x('j M', 'short date format', 'altos');
        } else {
            /* translators: short date with the year, PHP date format (https://www.php.net/manual/datetime.format.php) */
            $format = _x('j M Y', 'short date format with year', 'altos');
        }
        $date = self::local($format, $time);
        return $time_always ? $date . ', ' . self::local($clock, $time) : $date;
    }

    private static function local(string $format, int $time): string {
        return function_exists('wp_date') ? (string) wp_date($format, $time) : gmdate($format, $time);
    }

    // -- Lookups ----------------------------------------------------------------------

    private static function option_label(string $option): string {
        if (class_exists('ALTOS_Page_Change_Log')) {
            return ALTOS_Page_Change_Log::option_label($option);
        }
        return class_exists('ALTOS_Page_Overview') ? ALTOS_Page_Overview::option_label($option) : $option;
    }

    private static function name(string $type, string $key): string {
        if ($key === '') {
            return __('a plugin', 'altos');
        }
        if (!isset(self::$names[$type][$key])) {
            $name = self::$resolver !== null ? (string) call_user_func(self::$resolver, $type, $key) : self::lookup($type, $key);
            self::$names[$type][$key] = $name !== '' ? $name : $key;
        }
        return self::$names[$type][$key];
    }

    private static function lookup(string $type, string $key): string {
        if ($type === 'plugin') {
            if (!function_exists('get_plugins') && defined('ABSPATH') && is_readable(ABSPATH . 'wp-admin/includes/plugin.php')) {
                require_once ABSPATH . 'wp-admin/includes/plugin.php';
            }
            $all = function_exists('get_plugins') ? (array) get_plugins() : [];
            return isset($all[$key]['Name']) ? trim(wp_strip_all_tags((string) $all[$key]['Name'])) : '';
        }
        if ($type === 'screen' && class_exists('SAPM_Core', false)) {
            $core = SAPM_Core::init();
            if (method_exists($core, 'get_screen_definitions') && method_exists($core, 'match_screen_definition')) {
                $defs = $core->get_screen_definitions();
                $def = $core->match_screen_definition($key);
                return $def !== null && isset($defs[$def]['label']) ? trim(wp_strip_all_tags((string) $defs[$def]['label'])) : '';
            }
        }
        if ($type === 'context' && class_exists('SAPM_Frontend', false) && class_exists('SAPM_Core', false)) {
            $defs = SAPM_Frontend::init(SAPM_Core::init())->get_context_definitions();
            return isset($defs[$key]['label']) ? (string) $defs[$key]['label'] : '';
        }
        return '';
    }

    // -- Helpers ----------------------------------------------------------------------

    /** @param mixed $value */
    private static function arr($value): array {
        return is_array($value) ? $value : [];
    }

    /** @return string[] */
    private static function strings($value): array {
        return array_values(array_map('strval', array_filter(self::arr($value), 'is_scalar')));
    }

    private static function keys(array $a, array $b): array {
        return array_unique(array_merge(array_keys($a), array_keys($b)), SORT_REGULAR);
    }

    /**
     * @param mixed $a
     * @param mixed $b
     */
    private static function same($a, $b): bool {
        return wp_json_encode($a) === wp_json_encode($b);
    }

    private static function has_values(array $value): bool {
        $found = false;
        array_walk_recursive($value, static function () use (&$found) {
            $found = true;
        });
        return $found;
    }

    /** @param mixed $value */
    private static function truncated($value): bool {
        return is_array($value) && !empty($value['_altos_truncated']);
    }
}
