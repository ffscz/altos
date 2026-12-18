<?php
/**
 * ALTOS quick panel in wp-admin (design 11-quick-panel): the plugins of the current admin screen with their
 * effective rule and its source, Enable / Defer / Block / Default for this screen, its group or Global, saved
 * in one batch, then the page reloads.
 *
 * Every admin page of an administrator gets only an empty root element with a few numbers of this request
 * (data attribute) and a tiny loader script. The panel CSS and JS load when the panel is opened, the plugin
 * data then comes by AJAX (AUDIT H2, P6). Opened by any link to #altos-admin-drawer, an element with
 * data-altos-drawer-open, or the cancelable event altos:open-panel with detail.scope "admin" (admin bar menu;
 * the loader calls preventDefault() and opens the panel).
 *
 * Save: the action sapm_drawer_toggle_rule (nonce sapm_drawer_nonce, name kept from 1.x) accepts a list of changes
 * ("changes", JSON) with the version of the rules option ("version"); the batch goes through ALTOS_UI_Store
 * (optimistic lock, 409 on a conflict) and the validation of the Admin screens page.
 *
 * @package ALTOS
 */

if (!defined('ABSPATH')) {
    exit;
}

final class ALTOS_Admin_Drawer {

    public const ROOT_ID = 'altos-admin-drawer';
    public const NONCE = 'sapm_drawer_nonce';
    public const DATA_ACTION = 'altos_drawer_data';
    public const SAVE_ACTION = 'sapm_drawer_toggle_rule';
    /** Days of performance samples shown as the cost of a plugin. */
    public const PERF_DAYS = 30;

    /** @var bool */
    private static $booted = false;

    /**
     * Is the quick panel on? Only with the Quick panel switch on (Settings > Developer); the filter
     * altos_admin_drawer_enabled turns it off.
     */
    public static function active(): bool {
        if (!class_exists('ALTOS_Admin_App') || !class_exists('SAPM_Core')) {
            return false;
        }
        if (self::switched_off()) {
            return false;
        }
        return (bool) apply_filters('altos_admin_drawer_enabled', true);
    }

    /**
     * The administrator turned the quick panel off in Settings.
     */
    public static function switched_off(): bool {
        if (!class_exists('ALTOS_UI_Features', false)) {
            require_once __DIR__ . '/class-altos-ui-features.php';
        }
        return !ALTOS_UI_Features::enabled('quick_panel');
    }

    public static function init(): void {
        if (self::$booted || !self::active()) {
            return;
        }
        self::$booted = true;
        add_action('admin_enqueue_scripts', [self::class, 'enqueue'], 20);
        add_action('admin_footer', [self::class, 'render']);
        add_action('wp_ajax_' . self::DATA_ACTION, [self::class, 'ajax_data']);
    }

    /**
     * Only administrators, never inside AJAX.
     */
    public static function should_render(): bool {
        return is_admin() && !wp_doing_ajax() && current_user_can('manage_options');
    }

    public static function enqueue(): void {
        if (!self::should_render()) {
            return;
        }
        wp_enqueue_script('altos-admin-drawer-loader', SAPM_PLUGIN_URL . self::asset('assets/ui/admin-drawer-loader.js'), [], SAPM_VERSION, true);
    }

    /**
     * File of an asset: the .min variant when it exists and SCRIPT_DEBUG is off.
     */
    private static function asset(string $file): string {
        // The base page class only (small, no page files): the panel loads on every wp-admin screen.
        if (!class_exists('ALTOS_UI_Page', false) && is_file(__DIR__ . '/class-altos-ui-page.php')) {
            require_once __DIR__ . '/class-altos-ui-page.php';
        }
        if (class_exists('ALTOS_UI_Page', false)) {
            return ALTOS_UI_Page::asset($file);
        }
        return $file;
    }

    private static function url(string $file): string {
        return add_query_arg(['ver' => function_exists('altos_asset_ver') ? altos_asset_ver(self::asset($file)) : SAPM_VERSION], SAPM_PLUGIN_URL . self::asset($file));
    }

    /**
     * Root element of the panel (hidden, empty) with the loader config in a data attribute.
     */
    public static function render(): void {
        if (!self::should_render()) {
            return;
        }
        // The page classes load only with the panel data (AJAX), not on every wp-admin screen.
        $theme = class_exists('ALTOS_Admin_App') ? ALTOS_Admin_App::theme() : 'auto';
        printf(
            '<div id="%1$s" class="altos-ui altos-drawer" data-altos-theme="%2$s" data-altos-drawer="%3$s" hidden></div>' . "\n",
            esc_attr(self::ROOT_ID),
            esc_attr($theme),
            self::json_attr(self::config()) // phpcs:ignore WordPress.Security.EscapeOutput -- escaped by json_attr()
        );
    }

    /**
     * @param mixed $data
     */
    private static function json_attr($data): string {
        if (class_exists('ALTOS_Admin_App')) {
            return ALTOS_Admin_App::json_attr($data);
        }
        return esc_attr((string) wp_json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT));
    }

    /**
     * Loader config: where to load the panel from, the screen key and what happened in this request.
     * Nothing here reads plugin headers or the database.
     */
    public static function config(): array {
        $core = SAPM_Core::init();
        $active = array_values(array_unique(array_map('strval', array_merge(
            $core->get_active_plugins_raw(),
            array_keys($core->get_sitewide_plugins_raw())
        ))));
        $blocked = array_values(array_intersect(array_map('strval', $core->get_disabled_this_request()), $active));
        $deferred = array_values(array_diff(array_intersect(array_map('strval', $core->get_deferred_this_request()), $active), $blocked));

        $start = isset($_SERVER['REQUEST_TIME_FLOAT']) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : 0.0;
        $ms = $start > 0 ? (int) round((microtime(true) - $start) * 1000) : null;
        $queries = function_exists('get_num_queries') ? (int) get_num_queries() : null;

        return [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce(self::NONCE),
            'dataAction' => self::DATA_ACTION,
            'saveAction' => self::SAVE_ACTION,
            'screen' => $core->get_current_screen_early(),
            'css' => [self::url('assets/ui/altos-ui.css'), self::url('assets/ui/admin-drawer.css')],
            'js' => self::url('assets/ui/admin-drawer.js'),
            'icon' => SAPM_PLUGIN_URL . 'assets/ui/altos-icon.png',
            'load' => [
                'ms' => $ms,
                'queries' => $queries,
                'total' => count($active),
                'loaded' => count($active) - count($blocked),
            ],
            'blocked' => $blocked,
            'deferred' => $deferred,
            'text' => [
                'title' => __('This screen', 'altos'),
                'subtitle' => __('ALTOS quick panel', 'altos'),
                'close' => __('Close panel', 'altos'),
                'loading' => __('Loading plugins of this screen...', 'altos'),
                'failed' => __('The panel could not be loaded.', 'altos'),
                'retry' => __('Try again', 'altos'),
                'discard' => __('Discard', 'altos'),
                'save' => __('Save & reload', 'altos'),
            ],
        ];
    }

    // -- Data ---------------------------------------------------------------------------------------

    /**
     * The Admin screens page: targets, active plugins, inheritance, dependency data and the rule validation.
     */
    public static function screens_page(): ?ALTOS_Page_Admin_Screens {
        if (!class_exists('ALTOS_Admin_App')) {
            return null;
        }
        $pages = ALTOS_Admin_App::pages();
        $page = $pages['admin-screens'] ?? null;
        return $page instanceof ALTOS_Page_Admin_Screens ? $page : null;
    }

    public static function ajax_data(): void {
        self::check_request();
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in check_request().
        $screen = isset($_POST['screen']) && is_string($_POST['screen']) ? substr(sanitize_key(wp_unslash($_POST['screen'])), 0, 191) : '';
        $blocked = self::plugin_list(wp_unslash($_POST['blocked'] ?? ''));
        $deferred = self::plugin_list(wp_unslash($_POST['deferred'] ?? ''));
        // phpcs:enable
        self::send(self::data($screen, $blocked, $deferred));
    }

    /**
     * Nonce sapm_drawer_nonce and manage_options, else a JSON error (403).
     */
    public static function check_request(): void {
        if (!check_ajax_referer(self::NONCE, 'nonce', false)) {
            wp_send_json_error(['code' => 'bad_nonce', 'message' => __('The page has expired. Reload it and try again.', 'altos')], 403);
        }
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['code' => 'forbidden', 'message' => __('You are not allowed to do this.', 'altos')], 403);
        }
    }

    /**
     * Plugin files from a JSON list sent by the panel (raw POST value), cleaned like rule entries.
     *
     * @param mixed $raw
     * @return string[]
     */
    public static function plugin_list($raw): array {
        $list = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($list)) {
            return [];
        }
        $out = [];
        foreach (array_slice($list, 0, 500) as $file) {
            if (!is_string($file)) {
                continue;
            }
            $file = sanitize_text_field(wp_normalize_path($file));
            if ($file !== '' && strpos($file, '..') === false) {
                $out[$file] = true;
            }
        }
        return array_keys($out);
    }

    /**
     * View model of the panel for one admin screen.
     *
     * @param string   $screen   Screen key of the page the panel was opened on (SAPM_Core::get_current_screen_early()).
     * @param string[] $blocked  Plugins hidden in that request.
     * @param string[] $deferred Plugins deferred in that request.
     * @return array|WP_Error
     */
    public static function data(string $screen, array $blocked = [], array $deferred = []) {
        $page = self::screens_page();
        if ($page === null) {
            return new WP_Error('unavailable', __('The rules of admin screens are not available.', 'altos'), ['status' => 503]);
        }
        $page->forget();
        $core = SAPM_Core::init();
        $rules = $core->get_rules();
        $targets = $page->targets();
        $plugins = $page->plugins();
        $self = ALTOS_Page_Admin_Screens::self_plugin();

        $def = $screen !== '' ? $core->match_screen_definition($screen) : null;
        $target = $def !== null && isset($targets[$def]) && $targets[$def]['type'] === 'screen' ? $targets[$def] : null;
        $group_key = $target !== null && isset($targets['_group_' . $target['group']]) ? '_group_' . $target['group'] : '';

        $scopes = [];
        if ($target !== null) {
            // A rule several screens share (Import, Export and Site Health use the Tools rule) says so.
            $shared = method_exists($core, 'screens_of_definition') && count(array_diff($core->screens_of_definition($def), ['profile'])) > 1;
            /* translators: %s: name of an admin screen rule, for example Tools */
            $label = $shared ? sprintf(__('Screens: %s', 'altos'), (string) ($target['label'] ?? $def)) : __('This screen', 'altos');
            $scopes[] = ['id' => 'screen', 'key' => $def, 'label' => $label, 'locked' => !empty($target['always_all'])];
            if ($group_key !== '') {
                /* translators: %s: name of a group of admin screens */
                $scopes[] = ['id' => 'group', 'key' => $group_key, 'label' => sprintf(__('%s group', 'altos'), $target['group_label']), 'locked' => false];
            }
        }
        $scopes[] = ['id' => 'global', 'key' => ALTOS_Page_Admin_Screens::GLOBAL_KEY, 'label' => __('Global', 'altos'), 'locked' => false];

        $blocked_set = array_fill_keys(array_intersect($blocked, array_keys($plugins)), true);
        $deferred_set = array_fill_keys(array_diff(array_intersect($deferred, array_keys($plugins)), array_keys($blocked_set)), true);
        $deps = $page->dependency_info();
        $conditions = self::admin_conditions($core);
        $condition_texts = self::condition_texts($conditions);
        $cost = self::costs($page, $screen, $def);

        $rows = [];
        foreach ($plugins as $file => $name) {
            $file = (string) $file;
            $is_self = $file === $self;
            $own = [];
            foreach ($scopes as $scope) {
                $state = $is_self ? null : self::own_state($core, $rules, $scope['key'], $file, $scope['id'] === 'group' ? (string) $def : '');
                $own[$scope['id']] = $state ?? 'default';
            }
            $effective = $core->get_effective_rule($file, $screen, $def);
            // What each scope inherits from the network rules (multisite) when the rules of the site say nothing.
            $network = [];
            // Scopes where the network locked the rule of the plugin (F9): scope id => state, the site cannot change it.
            $locked = [];
            if (!$is_self && $core->get_network_rules()) {
                foreach ($scopes as $scope) {
                    $net = $core->get_network_rule($file, $scope['id'] === 'screen' ? $screen : '', $def, $scope['id']);
                    $network[$scope['id']] = $net !== null ? $net['state'] : null;
                    $lock = $core->get_enforced_rule_for_target($file, (string) $scope['key']);
                    if ($lock !== null) {
                        $locked[$scope['id']] = $lock['state'];
                    }
                }
            }
            $parent = '';
            if (isset($blocked_set[$file])) {
                foreach ((array) ($deps['map'][$file] ?? []) as $candidate) {
                    if (isset($blocked_set[(string) $candidate])) {
                        $parent = (string) $candidate;
                        break;
                    }
                }
            }
            $rows[] = [
                'file' => $file,
                'name' => (string) $name,
                'own' => $own,
                // enforced: only set when a locked network rule decides it (F9).
                'effective' => [
                    'state' => in_array($effective['state'] ?? null, ALTOS_Page_Admin_Screens::STATES, true) ? $effective['state'] : null,
                    'source' => in_array($effective['source'] ?? null, ['screen', 'group', 'global', 'network'], true) ? $effective['source'] : null,
                ] + (!empty($effective['enforced']) ? ['enforced' => true] : []),
                'network' => $network,
                'locked' => $locked ?: null,
                'now' => isset($blocked_set[$file]) ? 'blocked' : (isset($deferred_set[$file]) ? 'deferred' : 'loaded'),
                'deferOk' => !$is_self && $core->can_defer($file),
                'protected' => $is_self,
                'cost' => $cost[$file] ?? null,
                'conditions' => count($conditions[$file] ?? []),
                'conditionText' => $condition_texts[$file] ?? '',
                'cascade' => $parent !== '' ? (string) ($plugins[$parent] ?? $parent) : '',
            ];
        }
        usort($rows, static function ($a, $b) {
            if ($a['protected'] !== $b['protected']) {
                return $a['protected'] ? 1 : -1;
            }
            $diff = ($b['cost'] ?? -1) <=> ($a['cost'] ?? -1);
            return $diff !== 0 ? $diff : strnatcasecmp($a['name'], $b['name']);
        });

        $option = defined('SAPM_OPTION_KEY') ? (string) SAPM_OPTION_KEY : 'sapm_plugin_rules';
        return [
            'screen' => [
                'key' => $screen,
                'def' => $target !== null ? $def : null,
                'label' => $target !== null ? (string) $target['label'] : ($screen !== '' ? $screen : __('Unknown screen', 'altos')),
                'groupLabel' => $target !== null ? (string) $target['group_label'] : '',
                'alwaysAll' => $target !== null && !empty($target['always_all']),
            ],
            'scopes' => $scopes,
            'plugins' => $rows,
            'option' => $option,
            'version' => ALTOS_UI_Store::version_of($option, []),
            'links' => [
                'settings' => ALTOS_Page_Admin_Screens::target_url($target !== null ? (string) $def : ALTOS_Page_Admin_Screens::GLOBAL_KEY),
                // Safe mode starts right away (admin-post loads every plugin), else the Tools page.
                'tools' => class_exists('ALTOS_Signed_Access_UI') ? ALTOS_Signed_Access_UI::op_url('start') : ALTOS_Admin_App::url('tools'),
            ],
            'text' => self::text(),
        ];
    }

    /**
     * Stored state of one rule key (no inheritance), null = Default. A group also reads the legacy key
     * _group_<screen definition> when its own key is empty, like SAPM_Core::get_effective_rule().
     */
    private static function own_state(SAPM_Core $core, array $rules, string $key, string $plugin, string $def): ?string {
        $list = isset($rules[$key]) && is_array($rules[$key]) ? $rules[$key] : [];
        if (!$list && $def !== '' && isset($rules['_group_' . $def]) && is_array($rules['_group_' . $def])) {
            $list = $rules['_group_' . $def];
        }
        return $core->get_rule_state($list, $plugin);
    }

    /**
     * @return array<string,array[]> plugin file => enabled conditional rules that can apply in the admin
     */
    private static function admin_conditions(SAPM_Core $core): array {
        $out = [];
        foreach ($core->get_conditional_rules() as $rule) {
            if (!is_array($rule) || empty($rule['enabled'])) {
                continue;
            }
            $scope = (string) ($rule['scope'] ?? 'both');
            $plugin = (string) ($rule['plugin'] ?? '');
            if ($plugin !== '' && ($scope === 'both' || $scope === 'admin')) {
                $out[$plugin][] = $rule;
            }
        }
        return $out;
    }

    /**
     * Short text of the conditions of each plugin ("role is Administrator"), "2 conditions" for more than one.
     *
     * @return array<string,string>
     */
    private static function condition_texts(array $conditions): array {
        $out = [];
        $roles = class_exists('ALTOS_Page_Conditions') ? ALTOS_Page_Conditions::role_labels() : [];
        foreach ($conditions as $plugin => $rules) {
            $n = count($rules);
            if ($n > 1) {
                /* translators: %d: number of conditions */
                $out[$plugin] = sprintf(_n('%d condition', '%d conditions', $n, 'altos'), $n);
                continue;
            }
            $labels = class_exists('ALTOS_Page_Conditions')
                ? ALTOS_Page_Conditions::condition_labels($rules[0] + ['device' => 'any', 'role' => 'any'], $roles)
                : [];
            $out[$plugin] = implode(', ', $labels);
        }
        return $out;
    }

    /**
     * Sampled cost per plugin (ms, average over PERF_DAYS days): the exact screen key first, else every sampled
     * screen of its definition. Empty without the performance table or samples.
     *
     * @return array<string,float>
     */
    private static function costs(ALTOS_Page_Admin_Screens $page, string $screen, ?string $def): array {
        if (!class_exists('SAPM_Perf_Store') || get_option(SAPM_Perf_Store::SCHEMA_OPTION) !== SAPM_Perf_Store::SCHEMA_VERSION) {
            return [];
        }
        $out = [];
        if ($screen !== '') {
            foreach (SAPM_Perf_Store::get_screen_stats('admin', $screen, self::PERF_DAYS) as $file => $stats) {
                $file = (string) $file;
                if ($file !== SAPM_Perf_Store::REQUEST_ROW && (int) ($stats['n'] ?? 0) > 0) {
                    $out[$file] = round((float) ($stats['avg_ms'] ?? 0), 1);
                }
            }
        }
        if (!$out && $def !== null) {
            $perf = $page->perf($def);
            foreach ((array) ($perf['plugins'] ?? []) as $file => $row) {
                $out[(string) $file] = (float) $row['ms'];
            }
        }
        return $out;
    }

    /**
     * Texts of the panel script.
     *
     * @return array<string,string>
     */
    private static function text(): array {
        return [
            'load' => __('This load', 'altos'),
            'plugins' => __('Plugins', 'altos'),
            'queries' => __('Queries', 'altos'),
            /* translators: 1: plugins loaded, 2: all active plugins */
            'ofTotal' => __('%1$s of %2$s', 'altos'),
            /* translators: %s: milliseconds */
            'ms' => __('%s ms', 'altos'),
            'scope' => __('Change rules for', 'altos'),
            'tabs' => __('Plugins on this screen', 'altos'),
            'loaded' => __('Loaded', 'altos'),
            'deferred' => __('Deferred', 'altos'),
            'blocked' => __('Blocked', 'altos'),
            'empty' => __('No plugins in this list.', 'altos'),
            'enable' => __('Enable', 'altos'),
            'defer' => __('Defer', 'altos'),
            'block' => __('Block', 'altos'),
            'default' => __('Default', 'altos'),
            /* translators: %s: plugin name */
            'ruleFor' => __('Rule for %s', 'altos'),
            'deferNo' => __('Core dependency, cannot be deferred', 'altos'),
            'protected' => __('Protected', 'altos'),
            'alwaysLoads' => __('always loads', 'altos'),
            'ruleScreen' => __('rule on this screen', 'altos'),
            /* translators: %s: name of a group of admin screens */
            'fromGroup' => __('from %s group', 'altos'),
            'fromGlobal' => __('from Global', 'altos'),
            'fromNetwork' => __('from the network', 'altos'),
            'networkLocked' => __('set by the network administrator', 'altos'),
            'networkLockedTitle' => __('Set by the network administrator', 'altos'),
            /* translators: %s: rule state (Enable, Defer, Block) */
            'ownIdle' => __('your %s does not apply', 'altos'),
            'network' => __('Network', 'altos'),
            'noRule' => __('no rule', 'altos'),
            /* translators: %s: where the default comes from */
            'inherited' => __('Inherited from %s', 'altos'),
            'global' => __('Global', 'altos'),
            /* translators: %s: name of the parent plugin */
            'cascade' => __('blocked with %s', 'altos'),
            'condition' => __('condition', 'altos'),
            /* translators: %s: conditions of a rule, like "role is Administrator" */
            'conditionOf' => __('condition: %s', 'altos'),
            /* translators: %s: previous rule (Enable, Defer, Block or Default) */
            'changed' => __('changed, was %s', 'altos'),
            'alwaysAll' => __('Every plugin always loads on this screen, so rules for this screen are not available. Group and Global rules apply to other screens.', 'altos'),
            'noScreen' => __('This screen has no rules of its own. Global rules apply here.', 'altos'),
            'deferIgnored' => __('Defer is ignored for this plugin, it loads normally.', 'altos'),
            'noChanges' => __('No changes', 'altos'),
            'oneChange' => __('1 change on this screen, applies after reload', 'altos'),
            /* translators: %d: number of changes */
            'manyChanges' => __('%d changes on this screen, applies after reload', 'altos'),
            'oneChangeAny' => __('1 change, applies after reload', 'altos'),
            /* translators: %d: number of changes */
            'manyChangesAny' => __('%d changes, applies after reload', 'altos'),
            'discard' => __('Discard', 'altos'),
            'save' => __('Save & reload', 'altos'),
            'saving' => __('Saving...', 'altos'),
            'settings' => __('Open full settings →', 'altos'),
            'tools' => __('Safe mode', 'altos'),
            'conflict' => __('Rules were changed somewhere else. The panel now shows the current rules with your changes on top; check them and save again.', 'altos'),
            /* translators: %s: error message */
            'failed' => __('Saving failed: %s', 'altos'),
        ];
    }

    // -- Save ----------------------------------------------------------------------------------------

    /**
     * Batch save sent to sapm_drawer_toggle_rule: "changes" = [{"path": [rule key, plugin file], "value":
     * "enabled|disabled|defer"} or {"path": [...], "delete": true}], "version" = version of the rules option.
     * The caller has checked the nonce and the capability.
     *
     * @return array|WP_Error
     */
    public static function save_batch() {
        $page = self::screens_page();
        if ($page === null || !class_exists('ALTOS_UI_Store')) {
            return new WP_Error('unavailable', __('The rules of admin screens are not available.', 'altos'), ['status' => 503]);
        }
        $page->forget();
        $option = defined('SAPM_OPTION_KEY') ? (string) SAPM_OPTION_KEY : 'sapm_plugin_rules';
        $result = ALTOS_UI_Store::save_request($option, [$page, 'sanitize_rules'], [
            'default' => [],
            'keys' => array_keys($page->targets()),
            'max_depth' => 2,
            'note' => 'Quick panel',
        ]);
        if (!is_array($result)) {
            return $result;
        }
        SAPM_Core::init()->set_rules(is_array($result['value']) ? $result['value'] : []);
        return [
            'version' => $result['version'],
            'changed' => $result['changed'],
            'message' => __('Rules saved.', 'altos'),
        ];
    }

    /**
     * Send a result as JSON: an array as success, a WP_Error with its status.
     *
     * @param array|WP_Error $result
     */
    public static function send($result): void {
        if (is_wp_error($result)) {
            $data = $result->get_error_data();
            $status = is_array($data) && isset($data['status']) ? (int) $data['status'] : 400;
            $extra = is_array($data) ? array_diff_key($data, ['status' => true]) : [];
            wp_send_json_error(array_merge($extra, ['code' => $result->get_error_code(), 'message' => $result->get_error_message()]), $status);
        }
        wp_send_json_success(is_array($result) ? $result : []);
    }
}
