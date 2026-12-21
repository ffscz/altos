<?php
/**
 * Simple mode of the ALTOS admin app (F5, HANDOFF 6.6): the menu of the Simple sidebar and the view models of the
 * Simple variants of Overview (screen 20) and Admin screens (screen 21).
 *
 * The Simple views use the same data as the Advanced pages and save through the same actions (ALTOS_UI_Store, the
 * same validation). Language: On / Off instead of Enable / Block / Default, times in seconds, "Very safe" instead
 * of confidence, "Loads a moment later" instead of Defer, no groups, inheritance or conditions. Rules stored in
 * Advanced keep working: a plugin with Defer shows as On with a note, switching the mode never changes a rule.
 *
 * @package ALTOS
 */

if (!defined('ABSPATH')) {
    exit;
}

final class ALTOS_Simple_Mode {

    /** Screens of the "Often used" picks, in this order (those that exist on the site). */
    public const OFTEN_USED = ['dashboard', 'posts_list', 'post_edit', 'media_library', 'woo_orders_list', 'users_list'];

    /** Most suggestions listed under "Make it even faster". */
    public const SUGGESTIONS_SHOWN = 5;

    /** Is the interface of the current user in Simple mode? */
    public static function active(): bool {
        return class_exists('ALTOS_Admin_App') && ALTOS_Admin_App::mode() === 'simple';
    }

    /**
     * Time in seconds with two decimals ("0.14 s"), "< 0.01 s" for a measured time below that.
     */
    public static function seconds(float $ms): string {
        $s = max(0.0, $ms) / 1000;
        if ($ms > 0 && $s < 0.005) {
            /* translators: %s: smallest time shown, 0.01 */
            return sprintf(__('< %s s', 'altos'), self::num(0.01, 2));
        }
        /* translators: %s: time in seconds */
        return sprintf(__('%s s', 'altos'), self::num($s, 2));
    }

    private static function num(float $value, int $decimals): string {
        return function_exists('number_format_i18n') ? (string) number_format_i18n($value, $decimals) : number_format($value, $decimals);
    }

    // -- Menu --------------------------------------------------------------------------------------

    /**
     * Items of the Simple sidebar (HANDOFF 6.6): Overview, Admin screens, Frontend, Suggestions with the number of
     * open suggestions, Safe mode & backup. No groups.
     *
     * @return array<int,array{key:string,label:string,icon:string,url:string,current:bool,badge:int}>
     */
    public static function menu(string $view, string $section): array {
        $items = [
            ['overview', '', __('Overview', 'altos'), 'nav-overview'],
            ['rules', '', __('Admin screens', 'altos'), 'nav-screens'],
            ['rules', 'frontend', __('Frontend', 'altos'), 'nav-frontend'],
            ['suggestions', '', __('Suggestions', 'altos'), 'nav-suggestions'],
            ['tools', 'maintenance', __('Safe mode & backup', 'altos'), 'nav-tools'],
        ];
        $out = [];
        foreach ($items as $item) {
            list($v, $s, $label, $icon) = $item;
            $out[] = [
                'key' => $v . ($s !== '' ? '-' . $s : ''),
                'label' => $label,
                'icon' => $icon,
                'url' => ALTOS_Admin_App::url($v, $s),
                'current' => $v === $view && $s === $section,
                'badge' => $v === 'suggestions' ? self::open_suggestions() : 0,
            ];
        }
        // A view of Advanced opened from a Simple link (How it works, review in Advanced): listed after the five
        // items as the current one, so the sidebar always shows where you are.
        if (!in_array(true, array_column($out, 'current'), true)) {
            $views = ALTOS_Admin_App::views();
            if (isset($views[$view])) {
                $label = $section !== '' && isset($views[$view]['sections'][$section])
                    ? (string) $views[$view]['sections'][$section]
                    : (string) ($views[$view]['sections'][''] ?? $views[$view]['label']);
                $out[] = [
                    'key' => $view . ($section !== '' ? '-' . $section : ''),
                    'label' => $label,
                    'icon' => (string) $views[$view]['icon'],
                    'url' => ALTOS_Admin_App::url($view, $section),
                    'current' => true,
                    'badge' => 0,
                ];
            }
        }
        return $out;
    }

    /**
     * Open suggestions from the cached counts of the Overview (never runs the suggestion engine for the menu).
     * 0 when nothing is cached for the current rules.
     */
    public static function open_suggestions(): int {
        if (!class_exists('ALTOS_Page_Overview', false) || !function_exists('get_transient')) {
            return 0;
        }
        $cached = get_transient(ALTOS_Page_Overview::SUGGESTIONS_TRANSIENT);
        if (!is_array($cached) || !isset($cached['counts']['open'])) {
            return 0;
        }
        if (class_exists('ALTOS_Page_Suggestions', false)) {
            $key = ALTOS_Page_Suggestions::rules_version()
                . (defined('ALTOS_Page_Suggestions::DISMISSED_OPTION') ? '|' . ALTOS_UI_Store::version_of(ALTOS_Page_Suggestions::DISMISSED_OPTION, []) : '');
            if (($cached['key'] ?? '') !== $key) {
                return 0;
            }
        }
        return max(0, (int) $cached['counts']['open']);
    }

    // -- Overview (screen 20) ----------------------------------------------------------------------

    /**
     * View model of the Simple Overview from the data of the Advanced Overview.
     *
     * @param array $data  ALTOS_Page_Overview::data().
     * @param array $extra adminFiltering (bool), updates (bool, Update Optimizer on), suggestions (items of
     *                     ALTOS_Page_Suggestions::suggestions()), safe (['on' => bool, 'until' => string,
     *                     'start' => url, 'stop' => url]), versions (option => version), actions (key => AJAX action).
     */
    public static function overview(array $data, array $extra): array {
        $perf = is_array($data['perf'] ?? null) ? $data['perf'] : [];
        $active = (int) ($data['activePlugins'] ?? 0);
        $samples = (int) ($perf['samples'] ?? 0);
        $with = (float) ($perf['avg_ms'] ?? 0);
        $plugins = min($with, (float) ($perf['pluginsMs'] ?? 0));
        // Measured numbers only: the time without ALTOS is not measured, so no "faster by" claim is made.
        $headline = [
            'measured' => $samples > 0 && $with > 0,
            'with' => self::seconds($with),
            'plugins' => self::seconds($plugins),
            'pluginsShare' => $with > 0 ? (int) round($plugins * 100 / $with) : 0,
        ];

        $loaded = (float) ($perf['pluginsLoaded'] ?? 0);
        $fe = is_array($data['frontend'] ?? null) ? $data['frontend'] : [];
        $features = [
            'admin' => [
                'on' => !empty($extra['adminFiltering']),
                'off' => $samples > 0 && $active > 0 ? max(0, (int) round($active - $loaded)) : null,
                'of' => $active,
            ],
            'website' => [
                'available' => !empty($fe['available']),
                'on' => !empty($fe['enabled']),
            ],
            'updates' => [
                'on' => !empty($extra['updates']),
            ],
        ];

        $open = [];
        $closer = 0;
        foreach ((array) ($extra['suggestions'] ?? []) as $item) {
            if (!is_array($item) || ($item['status'] ?? '') !== 'open') {
                continue;
            }
            // While a request type loads everything, a stored block does nothing until its mode is changed in Advanced.
            $works = ($item['kind'] ?? '') !== 'type' || ($item['mode'] ?? '') === 'blacklist';
            if ($works && ($item['level'] ?? '') === 'high' && count($open) < self::SUGGESTIONS_SHOWN) {
                $open[] = [
                    'id' => (string) ($item['id'] ?? ''),
                    'text' => self::suggestion_text($item),
                    'saves' => ($item['action'] ?? '') === 'block' && (float) ($item['savings_ms'] ?? 0) > 0 ? self::seconds((float) $item['savings_ms']) : '',
                ];
                continue;
            }
            $closer++;
        }

        $changes = is_array($data['changes']['items'] ?? null) ? $data['changes']['items'] : [];
        $last = $changes ? $changes[0] : null;

        return [
            'headline' => $headline,
            'samples' => $samples,
            'days' => (int) ($perf['daysWithData'] ?? 0),
            'features' => $features,
            'suggestions' => $open,
            'closerLook' => $closer,
            'safe' => is_array($extra['safe'] ?? null) ? $extra['safe'] : ['on' => false, 'until' => '', 'start' => '', 'stop' => ''],
            'lastChange' => $last,
            'links' => is_array($data['links'] ?? null) ? $data['links'] : [],
            'actions' => is_array($extra['actions'] ?? null) ? $extra['actions'] : [],
            'exportGroups' => array_values(array_map('strval', (array) ($extra['exportGroups'] ?? []))),
            'text' => self::state_text(),
        ];
    }

    /**
     * A suggestion in plain words: "Don't load X on Y", "Load X a moment later on Y", "Don't load X on AJAX requests".
     */
    public static function suggestion_text(array $item): string {
        $name = (string) ($item['name'] ?? $item['plugin'] ?? '');
        if (($item['kind'] ?? '') === 'type') {
            /* translators: 1: plugin name, 2: request type like AJAX or REST API */
            return sprintf(__('Don\'t load %1$s on %2$s requests', 'altos'), $name, (string) ($item['whereLabel'] ?? $item['where'] ?? ''));
        }
        $where = (string) ($item['ruleLabel'] ?? $item['whereLabel'] ?? $item['where'] ?? '');
        if (($item['action'] ?? '') === 'defer') {
            /* translators: 1: plugin name, 2: admin screen */
            return sprintf(__('Load %1$s a moment later on %2$s', 'altos'), $name, $where);
        }
        /* translators: 1: plugin name, 2: admin screen */
        return sprintf(__('Don\'t load %1$s on %2$s', 'altos'), $name, $where);
    }

    // -- Admin screens (screen 21) ------------------------------------------------------------------

    /**
     * Screen shown when the request names no screen (or a group or Global, which Simple mode has not):
     * the first often used screen that exists, else the first screen.
     *
     * @param array<string,array> $targets ALTOS_Page_Admin_Screens::targets().
     */
    public static function default_screen(array $targets): string {
        foreach (self::OFTEN_USED as $key) {
            if (($targets[$key]['type'] ?? '') === 'screen') {
                return $key;
            }
        }
        foreach ($targets as $key => $target) {
            if (($target['type'] ?? '') === 'screen') {
                return (string) $key;
            }
        }
        return (string) array_key_first($targets);
    }

    /**
     * Is a plugin required on every screen (ALTOS itself or a protected plugin)?
     */
    public static function required(string $plugin, string $self): bool {
        if ($plugin === $self) {
            return true;
        }
        return class_exists('SAPM_Database') && method_exists('SAPM_Database', 'is_protected_plugin') && SAPM_Database::is_protected_plugin($plugin);
    }

    /**
     * View model of the Simple Admin screens from the data of the Advanced page.
     *
     * @param array               $data        ALTOS_Page_Admin_Screens::data() of a screen.
     * @param array<string,array> $targets     ALTOS_Page_Admin_Screens::targets().
     * @param array               $suggestions Items of ALTOS_Page_Suggestions::suggestions() (for the tip).
     * @param string              $action      AJAX action of the Simple save.
     */
    public static function screens(array $data, array $targets, array $suggestions, string $action): array {
        $target = (array) ($data['target'] ?? []);
        $key = (string) ($target['key'] ?? '');
        $self = (string) ($data['self'] ?? '');
        $always = !empty($target['alwaysAll']);
        $summary = (array) ($data['summary'] ?? []);
        $cascade = (array) ($summary['cascade'] ?? []);
        $kept = array_flip(array_map('strval', (array) ($summary['kept'] ?? [])));
        $names = [];
        foreach ((array) ($data['plugins'] ?? []) as $row) {
            $names[(string) $row['file']] = (string) $row['name'];
        }
        $children = [];
        foreach ($cascade as $child => $parent) {
            $children[(string) $parent][] = (string) $child;
        }

        $rows = [];
        $saved_ms = 0.0;
        foreach ((array) ($data['plugins'] ?? []) as $row) {
            $file = (string) $row['file'];
            $own = (string) ($row['own'] ?? 'default');
            $state = $own !== 'default' ? $own : ($row['inherited']['state'] ?? null);
            $required = $always || self::required($file, $self);
            // A rule the network locked (F9) applies as it is, the switch cannot change it.
            $locked = !$required && is_array($row['locked'] ?? null);
            if ($locked) {
                $state = $row['locked']['state'] ?? null;
            }
            $state = in_array($state, ['enabled', 'disabled', 'defer'], true) ? $state : 'enabled';
            // Admin fixes off: Defer acts as Block (SAPM_Core::defer_plugin()).
            $defer_blocks = !$required && $state === 'defer' && !empty($row['deferOk']) && array_key_exists('deferLoads', $data) && empty($data['deferLoads']);
            $on = $required || ($state !== 'disabled' && !$defer_blocks);
            $deferred = !$required && !$defer_blocks && $state === 'defer' && !empty($row['deferOk']);
            $cost = isset($row['cost']) && $row['cost'] !== null ? (float) $row['cost'] : null;

            if ($file === $self) {
                $note = __('Keeps everything above working.', 'altos');
            } elseif ($always) {
                $note = __('Every plugin loads on this screen.', 'altos');
            } elseif ($required) {
                $note = __('Required on every screen, so it always loads.', 'altos');
            } elseif ($locked) {
                $note = __('Set by the network administrator, this site cannot change it.', 'altos');
            } elseif (isset($cascade[$file])) {
                /* translators: %s: name of the plugin it needs */
                $note = sprintf(__('Off here because %s is off, it needs it.', 'altos'), $names[$cascade[$file]] ?? $cascade[$file]);
            } elseif (!$on && isset($kept[$file])) {
                $note = __('Loads anyway until ALTOS knows which add-ons need it.', 'altos');
            } elseif (!$on && !empty($children[$file])) {
                $n = count($children[$file]);
                /* translators: %d: number of add-ons */
                $note = sprintf(_n('Not needed here. Its %d add-on is turned off with it.', 'Not needed here. Its %d add-ons are turned off with it.', $n, 'altos'), $n);
            } elseif (!$on) {
                $note = __('Not needed here.', 'altos');
            } elseif ($deferred) {
                $note = __('Loads a moment later, after the screen opens, so you don\'t wait for it.', 'altos');
            } else {
                $note = __('Loads on this screen.', 'altos');
            }

            $effectively_off = (!$on && !isset($kept[$file])) || isset($cascade[$file]);
            if ($effectively_off && $cost !== null) {
                $saved_ms += $cost;
            }
            $rows[] = [
                'file' => $file,
                'name' => (string) $row['name'],
                'on' => $on,
                'required' => $required,
                'locked' => $locked,
                'deferred' => $deferred,
                'note' => $note,
                // Text after the switch is flipped (before saving); a cascaded or locked row keeps its reason.
                'noteOn' => $required || $locked || isset($cascade[$file]) ? $note : ($on ? $note : __('Loads on this screen.', 'altos')),
                'noteOff' => $required || $locked || isset($cascade[$file]) ? $note : ($on ? __('Not needed here.', 'altos') : $note),
                'cost' => $cost,
                /* translators: %s: time in seconds */
                'saves' => $cost !== null ? sprintf(__('saves %s', 'altos'), self::seconds($cost)) : '',
                /* translators: %s: time in seconds */
                'adds' => $cost !== null ? sprintf(__('adds %s', 'altos'), self::seconds($cost)) : '',
            ];
        }

        $tip = null;
        if (!$always) {
            $by_file = [];
            foreach ($rows as $row) {
                $by_file[$row['file']] = $row;
            }
            foreach ($suggestions as $item) {
                if (!is_array($item) || ($item['kind'] ?? '') !== 'screen' || ($item['ruleKey'] ?? '') !== $key
                    || ($item['action'] ?? '') !== 'block' || ($item['status'] ?? '') !== 'open' || ($item['level'] ?? '') !== 'high') {
                    continue;
                }
                $row = $by_file[(string) ($item['plugin'] ?? '')] ?? null;
                if ($row === null || !$row['on'] || $row['required'] || $row['locked']) {
                    continue;
                }
                $ms = (float) ($item['savings_ms'] ?? 0);
                $tip = [
                    'plugin' => $row['file'],
                    'text' => $ms > 0
                        /* translators: 1: plugin name, 2: time in seconds */
                        ? sprintf(__('%1$s loads only on some of the measured screens and may not be needed here. Turning it off saves %2$s.', 'altos'), $row['name'], self::seconds($ms))
                        /* translators: %s: plugin name */
                        : sprintf(__('%s loads only on some of the measured screens and may not be needed here.', 'altos'), $row['name']),
                ];
                break;
            }
        }

        $screens = [];
        $often = [];
        foreach ($targets as $tkey => $t) {
            if (($t['type'] ?? '') !== 'screen') {
                continue;
            }
            $screens[] = [
                'key' => (string) $tkey,
                'label' => (string) $t['label'],
                'group' => (string) ($t['group_label'] ?? ''),
                'url' => ALTOS_Page_Admin_Screens::target_url((string) $tkey),
            ];
        }
        foreach (self::OFTEN_USED as $okey) {
            if (($targets[$okey]['type'] ?? '') === 'screen') {
                $often[] = ['key' => $okey, 'label' => self::short_label($okey, (string) $targets[$okey]['label']), 'url' => ALTOS_Page_Admin_Screens::target_url($okey)];
            }
        }

        $perf = is_array($data['perf'] ?? null) ? $data['perf'] : null;
        return [
            'key' => $key,
            'label' => (string) ($target['label'] ?? ''),
            'alwaysAll' => $always,
            'screens' => $screens,
            'often' => $often,
            'loaded' => (int) ($summary['loaded'] ?? 0),
            'total' => (int) ($summary['total'] ?? 0),
            'time' => $perf !== null ? self::seconds((float) $perf['ms']) : '',
            'timeWithout' => $perf !== null && $saved_ms > 0 ? self::seconds((float) $perf['ms'] + $saved_ms) : '',
            'tip' => $tip,
            'rows' => $rows,
            'saveAction' => $action,
            'text' => self::state_text() + [
                'dirtyOne' => __('1 change, it applies the next time this screen opens', 'altos'),
                /* translators: %d: number of unsaved changes */
                'dirtyMany' => __('%d changes, they apply the next time this screen opens', 'altos'),
            ],
        ];
    }

    /** Texts of the state labels next to the switches, for the page script. */
    private static function state_text(): array {
        return ['on' => __('On', 'altos'), 'off' => __('Off', 'altos')];
    }

    /** Short names of the often used screens, the design's wording. */
    private static function short_label(string $key, string $fallback): string {
        $labels = [
            'dashboard' => __('Dashboard', 'altos'),
            'posts_list' => __('All posts', 'altos'),
            'post_edit' => __('Edit post', 'altos'),
            'media_library' => __('Media library', 'altos'),
            'woo_orders_list' => __('Orders', 'altos'),
            'users_list' => __('Users', 'altos'),
        ];
        return $labels[$key] ?? $fallback;
    }

    /**
     * Operations on sapm_plugin_rules that make the plugins of one screen load (true) or not (false), from the
     * stored own and inherited states: a wish equal to what happens now is no operation (a Defer rule stays),
     * On removes an own Block when the screen would load the plugin without it, else stores Enable; Off removes an
     * own Enable when the screen would block the plugin without it, else stores Block.
     *
     * @param array<string,bool> $want       plugin file => load here.
     * @param array<string,array> $states    plugin file => ['own' => state|null, 'inherited' => state|null].
     * @return array<int,array> Operations for ALTOS_UI_Store (path [screen, plugin], value or delete).
     */
    public static function toggle_ops(string $screen, array $want, array $states): array {
        $ops = [];
        foreach ($want as $plugin => $on) {
            $plugin = (string) $plugin;
            $own = $states[$plugin]['own'] ?? null;
            $inherited = $states[$plugin]['inherited'] ?? null;
            $inherited_on = $inherited !== 'disabled';
            $now_on = ($own ?? $inherited) !== 'disabled';
            if ((bool) $on === $now_on) {
                continue;
            }
            if ($on) {
                $ops[] = $inherited_on ? ['path' => [$screen, $plugin], 'delete' => true] : ['path' => [$screen, $plugin], 'value' => 'enabled'];
            } else {
                $ops[] = !$inherited_on ? ['path' => [$screen, $plugin], 'delete' => true] : ['path' => [$screen, $plugin], 'value' => 'disabled'];
            }
        }
        return $ops;
    }
}
