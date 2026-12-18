<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Admin helpers kept from the 1.x settings screen: menu preservation of blocked plugins (snapshots), the
 * quick panel save action sapm_drawer_toggle_rule and the shared sanitizers of the admin pages, the import
 * and the quick panel. The admin UI itself is ALTOS_Admin_App (includes/admin-ui).
 */
class SAPM_Admin {

    private static $instance = null;

    /** @var SAPM_Core */
    private $core;

    /** @var array */
    private $menu_targets = [];

    public static function init(SAPM_Core $core): self {
        if (self::$instance === null) {
            self::$instance = new self($core);
        }
        return self::$instance;
    }

    private function __construct(SAPM_Core $core) {
        $this->core = $core;

        add_action('admin_menu', [$this, 'restore_menu_snapshots'], 9998);
        add_action('admin_menu', [$this, 'capture_menu_snapshots'], 9999);

        add_action('wp_ajax_sapm_drawer_toggle_rule', [$this, 'ajax_drawer_toggle_rule']);
    }

    /**
     * Recursively sanitise an array decoded from a user-submitted JSON blob.
     *
     * - Keys are normalised with sanitize_text_field() so they remain valid
     *   string identifiers (rules use screen-IDs, plugin basenames, etc.).
     * - String values are sanitised with sanitize_text_field().
     * - Numeric values are coerced through (int) / (float).
     * - Booleans are kept as booleans.
     * - Nested arrays are recursed.
     * - Anything else (objects, resources) is dropped.
     *
     * Note: this is a *defensive* layer. The downstream save logic still
     * validates structure (allowed states, allowed modes, etc.) before
     * persisting, but this strip-and-normalise step prevents tainted bytes
     * from being stored even if the validator misses a case.
     *
     * @param mixed $data
     * @return array
     */
    public static function sanitize_rules_array($data): array {
        if (!is_array($data)) {
            return [];
        }
        $out = [];
        foreach ($data as $key => $value) {
            $clean_key = is_string($key) ? sanitize_text_field($key) : (string) (int) $key;
            if (is_array($value)) {
                $out[$clean_key] = self::sanitize_rules_array($value);
            } elseif (is_bool($value)) {
                $out[$clean_key] = $value;
            } elseif (is_int($value) || is_float($value)) {
                $out[$clean_key] = $value;
            } elseif (is_string($value)) {
                $out[$clean_key] = sanitize_text_field($value);
            } elseif (is_null($value)) {
                $out[$clean_key] = null;
            }
            // objects / resources are intentionally dropped
        }
        return $out;
    }

    /**
     * One admin screen rule entry as every save path stores it: the plugin file through
     * wp_normalize_path() and sanitize_text_field() ('' when empty or containing ".."), the state enabled,
     * disabled or defer, anything else 'default'. Defer becomes 'default' where SAPM_Core::can_defer() refuses it.
     *
     * @param mixed $state
     * @return array{plugin: string, state: string}
     */
    public static function sanitize_rule_entry(string $plugin, $state, SAPM_Core $core): array {
        $plugin = sanitize_text_field(wp_normalize_path(wp_unslash($plugin)));
        if ($plugin === '' || strpos($plugin, '..') !== false) {
            return ['plugin' => '', 'state' => 'default'];
        }
        $state = in_array($state, ['enabled', 'disabled', 'defer'], true) ? $state : 'default';
        if ($state === 'defer' && !$core->can_defer($plugin)) {
            $state = 'default';
        }
        // A protected plugin always loads: a Block for it is not stored.
        if ($state === 'disabled' && method_exists('SAPM_Database', 'is_protected_plugin') && SAPM_Database::is_protected_plugin($plugin)) {
            $state = 'default';
        }
        return ['plugin' => $plugin, 'state' => $state];
    }

    /**
     * AJAX sapm_drawer_toggle_rule: save of the quick panel (batch), or one change (screen_id, plugin, state).
     */
    public function ajax_drawer_toggle_rule(): void {
        check_ajax_referer('sapm_drawer_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Insufficient permissions', 'altos')], 403);
        }

        // Batch form of the quick panel: "changes" (JSON list) and "version" of the rules option.
        if (isset($_POST['changes']) && class_exists('ALTOS_Admin_Drawer')) {
            ALTOS_Admin_Drawer::send(ALTOS_Admin_Drawer::save_batch());
            return;
        }

        $screen_id = sanitize_key( wp_unslash( $_POST['screen_id'] ?? '' ) );
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only access for routing/UI detection; no state change occurs.
        $plugin = wp_normalize_path(wp_unslash($_POST['plugin'] ?? ''));
        $plugin = sanitize_text_field($plugin);
        $state = sanitize_key( wp_unslash( $_POST['state'] ?? '' ) );

        if ($screen_id === '' || $plugin === '' || strpos($plugin, '..') !== false) {
            wp_send_json_error(['message' => __('Invalid data', 'altos')], 400);
        }

        $allowed_states = ['enabled', 'disabled', 'defer', 'default'];
        if (!in_array($state, $allowed_states, true)) {
            wp_send_json_error(['message' => __('Invalid state', 'altos')], 400);
        }

        if (in_array($state, ['disabled', 'defer'], true) && method_exists('SAPM_Database', 'protected_block_error')
            && ($protected = SAPM_Database::protected_block_error([$plugin]))) {
            wp_send_json_error(['code' => 'protected_plugin', 'message' => $protected->get_error_message()], 400);
        }

        if ($state === 'defer' && !$this->core->can_defer($plugin)) {
            wp_send_json_error([
                'code'    => 'defer_unsafe',
                'message' => __('Other plugins may depend on this plugin, so it cannot be deferred. Load or block it instead.', 'altos'),
            ], 400);
        }

        $matched_def = $this->core->match_screen_definition($screen_id);
        $rule_key = $matched_def ?? $screen_id;

        $rules = get_option(SAPM_OPTION_KEY, []);
        $rules = is_array($rules) ? $rules : [];

        if (method_exists($this->core, 'enforced_change_error')) {
            $old = isset($rules[$rule_key][$plugin]) && is_string($rules[$rule_key][$plugin]) ? $rules[$rule_key][$plugin] : null;
            $locked = $this->core->enforced_change_error((string) $rule_key, $plugin, $old, $state === 'default' ? null : $state);
            if ($locked !== null) {
                wp_send_json_error(['code' => 'network_locked', 'message' => $locked->get_error_message()], 400);
            }
        }

        if ($state === 'default') {
            if (isset($rules[$rule_key][$plugin])) {
                unset($rules[$rule_key][$plugin]);
            }
            if (isset($rules[$rule_key]) && empty($rules[$rule_key])) {
                unset($rules[$rule_key]);
            }
        } else {
            if (!isset($rules[$rule_key]) || !is_array($rules[$rule_key])) {
                $rules[$rule_key] = [];
            }
            $rules[$rule_key][$plugin] = $state;
        }

        update_option(SAPM_OPTION_KEY, $rules);
        $this->core->set_rules($rules);

        wp_send_json_success([
            'screen_id' => $screen_id,
            'rule_key' => $rule_key,
            'screen_rules' => $rules[$rule_key] ?? [],
        ]);
    }

    /**
     * Request type rules as the Request types page and the import store them: deep-sanitized, known types
     * only, a known mode (else passthrough), detection flags only when on, plugin lists as unique non-empty
     * sanitized strings, known_actions / known_namespaces from the defaults, missing types from the defaults.
     *
     * @param array $rules    Rules to clean.
     * @param array $defaults SAPM_Core::get_default_request_type_rules().
     */
    public static function sanitize_request_type_rules(array $rules, array $defaults): array {
        $rules = self::sanitize_rules_array($rules);
        $allowed_types = ['ajax', 'rest', 'cron', 'cli', 'frontend'];
        $allowed_modes = ['passthrough', 'blacklist', 'whitelist'];

        $sanitized = [];
        foreach ($rules as $type => $type_rules) {
            if (!in_array($type, $allowed_types, true) || !is_array($type_rules)) {
                continue;
            }
            $mode = $type_rules['_mode'] ?? '';
            $out = ['_mode' => in_array($mode, $allowed_modes, true) ? $mode : 'passthrough'];
            if (!empty($type_rules['_detect_by_action'])) {
                $out['_detect_by_action'] = true;
            }
            if (!empty($type_rules['_detect_by_namespace'])) {
                $out['_detect_by_namespace'] = true;
            }
            foreach (['disabled_plugins', 'default_plugins'] as $list) {
                if (!empty($type_rules[$list]) && is_array($type_rules[$list])) {
                    $items = array_map('sanitize_text_field', array_filter($type_rules[$list], 'is_scalar'));
                    $items = array_values(array_unique(array_filter($items, 'strlen')));
                    if ($items) {
                        $out[$list] = $items;
                    }
                }
            }
            foreach (['known_actions', 'known_namespaces'] as $known) {
                if (isset($defaults[$type][$known])) {
                    $out[$known] = $defaults[$type][$known];
                }
            }
            $sanitized[$type] = $out;
        }
        foreach ($allowed_types as $type) {
            if (!isset($sanitized[$type])) {
                $sanitized[$type] = $defaults[$type] ?? ['_mode' => 'passthrough'];
            }
        }
        return $sanitized;
    }

    /**
     * sanitize_request_type_rules() always writes the default known_actions / known_namespaces. Put back the
     * stored ones of every type whose $posted entry does not carry them (an import or a save that does not edit
     * the exceptions must not reset them).
     *
     * @param array $clean  Result of sanitize_request_type_rules().
     * @param mixed $stored Stored sapm_request_type_rules.
     * @param array $posted Rules the save received ([] keeps every stored list).
     */
    public static function keep_stored_known(array $clean, $stored, array $posted = []): array {
        if (!is_array($stored)) {
            return $clean;
        }
        foreach (['ajax' => 'known_actions', 'rest' => 'known_namespaces'] as $type => $key) {
            if (!isset($clean[$type]) || !isset($stored[$type][$key]) || !is_array($stored[$type][$key])) {
                continue;
            }
            if (isset($posted[$type]) && is_array($posted[$type]) && array_key_exists($key, $posted[$type])) {
                continue;
            }
            $clean[$type][$key] = $stored[$type][$key];
        }
        return $clean;
    }

    /**
     * Add an applied block suggestion to the request type rules without touching _mode.
     * Blacklist: the plugin joins disabled_plugins. Load all (passthrough): it is stored in
     * disabled_plugins and takes effect only once the user switches the mode to Blacklist.
     * Whitelist: nothing changes, since removing from a whitelist could leave it empty.
     *
     * @return string|null Mode the block was stored under, or null when nothing changed
     */
    public static function apply_request_type_block(array &$rules, string $type, string $plugin): ?string {
        $type_rules = isset($rules[$type]) && is_array($rules[$type]) ? $rules[$type] : [];
        $mode = (string) ($type_rules['_mode'] ?? 'passthrough');
        if ($mode === 'whitelist' || (method_exists('SAPM_Database', 'is_protected_plugin') && SAPM_Database::is_protected_plugin($plugin))) {
            return null;
        }

        $disabled = isset($type_rules['disabled_plugins']) && is_array($type_rules['disabled_plugins']) ? $type_rules['disabled_plugins'] : [];
        if (in_array($plugin, $disabled, true)) {
            return null;
        }

        $disabled[] = $plugin;
        $type_rules['disabled_plugins'] = $disabled;
        if (!isset($type_rules['_mode'])) {
            $type_rules['_mode'] = $mode;
        }
        if (!isset($type_rules['default_plugins'])) {
            $type_rules['default_plugins'] = [];
        }
        $rules[$type] = $type_rules;
        return $mode;
    }

    /**
     * Update Optimizer settings as the Update Optimizer page and the import store them: strategy, TTL and
     * interval from fixed lists (else cron_only, 24 and twicedaily), booleans, host lists as unique non-empty
     * sanitized strings (a missing list is empty).
     *
     * @param array $input Keys of the optimizer config.
     * @return array The seven keys the settings page owns.
     */
    public static function sanitize_update_optimizer_config(array $input): array {
        $strategy = is_scalar($input['strategy'] ?? null) ? sanitize_text_field((string) $input['strategy']) : '';
        if (!in_array($strategy, ['ttl_extension', 'page_specific', 'cron_only'], true)) {
            $strategy = 'cron_only';
        }
        $cron_interval = is_scalar($input['cron_interval'] ?? null) ? sanitize_text_field((string) $input['cron_interval']) : '';
        if (!in_array($cron_interval, ['hourly', 'twicedaily', 'daily'], true)) {
            $cron_interval = 'twicedaily';
        }
        $ttl_hours = is_scalar($input['ttl_hours'] ?? null) ? intval($input['ttl_hours']) : 0;
        if (!in_array($ttl_hours, [12, 24, 48, 72], true)) {
            $ttl_hours = 24;
        }
        $config = [
            'enabled' => !empty($input['enabled']),
            'strategy' => $strategy,
            'ttl_hours' => $ttl_hours,
            'cron_interval' => $cron_interval,
            'show_stale_indicator' => !empty($input['show_stale_indicator']),
        ];
        foreach (['plugin_updater_blacklist', 'plugin_updater_whitelist'] as $key) {
            $list = isset($input[$key]) && is_array($input[$key]) ? array_filter($input[$key], 'is_scalar') : [];
            $list = array_map('sanitize_text_field', array_map('strval', $list));
            $config[$key] = array_values(array_unique(array_filter($list, 'strlen')));
        }
        return $config;
    }

    private function should_capture_menu_snapshots(): bool {
        if (!is_admin() || wp_doing_ajax()) {
            return false;
        }
        if (!current_user_can('manage_options')) {
            return false;
        }
        return $this->is_sapm_settings_page();
    }

    private function is_sapm_settings_page(): bool {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only access for routing/UI detection; no state change occurs.
        $page = sanitize_key( wp_unslash( $_GET['page'] ?? '' ) );
        if ($page !== 'altos') {
            return false;
        }

        $pagenow = $GLOBALS['pagenow'] ?? '';
        if ($pagenow === '') {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Read-only access for routing/UI detection; no state change occurs.
            $uri_path = wp_parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
            $pagenow = $uri_path ? basename($uri_path) : '';
        }

        // The ALTOS app (hook toplevel_page_altos); options-general.php?page=altos only redirects there.
        return $pagenow === 'admin.php';
    }

    private function get_menu_snapshots(): array {
        $snapshots = get_option(SAPM_MENU_SNAPSHOT_OPTION, []);
        return is_array($snapshots) ? $snapshots : [];
    }

    public function capture_menu_snapshots(): void {
        if (!$this->should_capture_menu_snapshots()) {
            return;
        }

        global $menu, $submenu;
        if (empty($menu) || !is_array($menu)) {
            return;
        }

        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $plugins_info = function_exists('get_plugins') ? get_plugins() : [];
        $active_plugins = $this->core->get_active_plugins_raw();

        if (is_multisite()) {
            $network_plugins = (array) get_site_option('active_sitewide_plugins', []);
            if (!empty($network_plugins)) {
                $active_plugins = array_merge($active_plugins, array_keys($network_plugins));
            }
        }

        $active_plugins = array_values(array_unique(array_filter(array_map('sanitize_text_field', (array) $active_plugins))));
        if (empty($active_plugins)) {
            return;
        }

        $snapshots = $this->get_menu_snapshots();
        $now = time();

        // Capture (and write the option) only when the snapshot is missing, a rebuild was requested or the active
        // plugins or their versions changed since the last capture, or the snapshot is older than a day.
        if (!class_exists('ALTOS_Menu_Snapshot', false)) {
            require_once __DIR__ . '/class-altos-menu-snapshot.php';
        }
        $fingerprint = ALTOS_Menu_Snapshot::fingerprint($active_plugins, (array) $plugins_info);
        $reason = ALTOS_Menu_Snapshot::capture_reason($snapshots, $fingerprint, $now);
        if ($reason === '') {
            return;
        }
        if ($reason === 'rebuild') {
            // A requested rebuild starts from scratch: no menu items left over from earlier plugin versions.
            $snapshots = [];
        }

        // Menu pages by the plugin that registered them (the callback of the page hook), whatever their slug is.
        $owned = $this->menu_items_by_owner($active_plugins, $menu, is_array($submenu) ? $submenu : []);

        foreach ($active_plugins as $plugin_file) {
            if ($plugin_file === plugin_basename(SAPM_PLUGIN_FILE)) {
                continue;
            }

            $plugin_name = $plugins_info[$plugin_file]['Name'] ?? '';
            $plugin_dir = dirname($plugin_file);
            if ($plugin_dir === '.') {
                $plugin_dir = basename($plugin_file, '.php');
            }
            $plugin_slug = sanitize_key($plugin_dir);

            $primary_snapshot = $this->find_primary_menu_snapshot($plugin_dir, $plugin_name, $menu, $submenu);
            $primary_parent_slug = '';

            if (!empty($primary_snapshot)) {
                $primary_snapshot['captured_at'] = $now;
                $primary_parent_slug = (string) ($primary_snapshot['parent_slug'] ?? '');
                if (empty($primary_snapshot['menu_url']) && $primary_parent_slug !== '') {
                    $primary_snapshot['menu_url'] = $this->build_menu_url($primary_parent_slug, $primary_parent_slug);
                }
            }

            $extra_snapshots = [];
            $patterns = $this->get_plugin_menu_slug_patterns($plugin_slug, $plugin_name);
            $matched_slugs = $this->collect_menu_slugs_matching_patterns($menu, $submenu, $patterns);

            foreach ($matched_slugs as $slug) {
                if ($primary_parent_slug !== '' && $this->menu_slug_matches($primary_parent_slug, $slug)) {
                    continue;
                }

                $snapshot = $this->find_menu_snapshot($slug, $menu, $submenu);
                if (empty($snapshot)) {
                    continue;
                }

                $snapshot['captured_at'] = $now;
                $snapshot['menu_url'] = $this->build_menu_url((string) ($snapshot['parent_slug'] ?? ''), $slug);

                if (empty($primary_snapshot)) {
                    $primary_snapshot = $snapshot;
                    $primary_parent_slug = (string) ($snapshot['parent_slug'] ?? '');
                    continue;
                }

                $extra_snapshots[$slug] = $snapshot;
            }

            // Kept apart from __primary and __extra (whose keys other readers take for page slugs): a list of
            // snapshots, one per parent, restored like the others (restore_menu_snapshots()).
            $owned_snapshots = array_values($this->owned_menu_snapshots($owned[$plugin_file] ?? [], $menu, $submenu, $now));

            if (!empty($primary_snapshot) || !empty($extra_snapshots) || !empty($owned_snapshots)) {
                $snapshots[$plugin_file] = array_filter([
                    '__primary' => !empty($primary_snapshot) ? $primary_snapshot : null,
                    '__extra' => !empty($extra_snapshots) ? $extra_snapshots : null,
                    '__owned' => !empty($owned_snapshots) ? $owned_snapshots : null,
                ]);
            }
        }

        $snapshots['__meta'] = ALTOS_Menu_Snapshot::meta($fingerprint, $active_plugins, $reason, $now);

        update_option(SAPM_MENU_SNAPSHOT_OPTION, $snapshots, false);
    }

    public function restore_menu_snapshots(): void {
        if (!is_admin() || wp_doing_ajax()) {
            return;
        }

        $disabled = $this->core->get_disabled_this_request();
        $deferred = $this->core->get_deferred_this_request();
        $targets = $this->menu_targets;

        $plugins = array_values(array_unique(array_merge($disabled, $deferred)));
        if (empty($plugins)) {
            return;
        }

        $snapshots = $this->get_menu_snapshots();
        if (empty($snapshots) || !is_array($snapshots)) {
            return;
        }

        foreach ($plugins as $plugin_file) {
            if (!isset($snapshots[$plugin_file]) || !is_array($snapshots[$plugin_file])) {
                continue;
            }

            $snapshot_set = $snapshots[$plugin_file];

            if (!empty($snapshot_set['__primary']) && is_array($snapshot_set['__primary'])) {
                $targets = $this->register_menu_snapshot($snapshot_set['__primary'], $targets);
            }

            foreach (['__extra', '__owned'] as $list) {
                if (empty($snapshot_set[$list]) || !is_array($snapshot_set[$list])) {
                    continue;
                }
                foreach ($snapshot_set[$list] as $extra_snapshot) {
                    if (!is_array($extra_snapshot)) {
                        continue;
                    }
                    $targets = $this->register_menu_snapshot($extra_snapshot, $targets);
                }
            }
        }

        $this->menu_targets = $targets;
        $GLOBALS['sapm_menu_targets'] = $targets;
    }

    public function render_snapshot_menu(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only access for routing/UI detection; no state change occurs.
        $slug = sanitize_text_field( wp_unslash( $_GET['page'] ?? '' ) );
        $targets = $GLOBALS['sapm_menu_targets'] ?? [];
        $target = is_array($targets) && $slug !== '' ? ($targets[$slug] ?? '') : '';

        if ($target !== '') {
            $url = $target;
            if (!preg_match('~^https?://~i', $url)) {
                $url = admin_url(ltrim($url, '/'));
            }

            if (!$this->is_current_admin_url($url)) {
                wp_safe_redirect($url);
                exit;
            }
        }

        $settings_url = admin_url('admin.php?page=altos');

        echo '<div class="notice notice-warning"><p>' .
            esc_html__('This plugin is blocked on this page by ALTOS.', 'altos') .
            ' <a href="' . esc_url($settings_url) . '">' .
            esc_html__('Open settings', 'altos') .
            '</a></p></div>';
    }

    private function build_menu_url(string $parent_slug, string $slug): string {
        $parent_slug = trim((string) $parent_slug);
        $slug = trim((string) $slug);

        if ($slug === '') {
            return '';
        }

        if (preg_match('~^https?://~i', $slug)) {
            return $slug;
        }

        if (str_contains($slug, '.php') || str_contains($slug, '?')) {
            return admin_url(ltrim($slug, '/'));
        }

        if ($parent_slug !== '' && (str_contains($parent_slug, '.php') || str_contains($parent_slug, '?'))) {
            $separator = str_contains($parent_slug, '?') ? '&' : '?';
            return admin_url(ltrim($parent_slug, '/') . $separator . 'page=' . $slug);
        }

        return admin_url('admin.php?page=' . $slug);
    }

    private function register_menu_snapshot(array $snapshot, array $targets): array {
        $parent = is_array($snapshot['parent'] ?? null) ? $snapshot['parent'] : [];
        $parent_slug = sanitize_text_field($snapshot['parent_slug'] ?? ($parent['slug'] ?? ''));
        if ($parent_slug === '') {
            return $targets;
        }

        $menu_title = (string) ($parent['menu_title'] ?? $parent_slug);
        $page_title = (string) ($parent['page_title'] ?? $menu_title);
        $capability = (string) ($parent['capability'] ?? 'manage_options');
        if (!current_user_can($capability)) {
            $capability = 'manage_options';
        }
        $icon = (string) ($parent['icon'] ?? 'dashicons-admin-links');
        $position = $parent['position'] ?? 58;

        $menu_url = $snapshot['menu_url'] ?? $this->build_menu_url($parent_slug, $parent_slug);
        if ($menu_url !== '') {
            $targets[$parent_slug] = $menu_url;
        }

        if (!$this->menu_exists($parent_slug)) {
            add_menu_page(
                esc_html($page_title),
                $menu_title,
                $capability,
                $parent_slug,
                [$this, 'render_snapshot_menu'],
                $icon,
                $position
            );
        }

        $submenu_items = is_array($snapshot['submenu'] ?? null) ? $snapshot['submenu'] : [];
        foreach ($submenu_items as $sub_item) {
            if (!is_array($sub_item)) {
                continue;
            }
            $sub_slug = sanitize_text_field($sub_item['slug'] ?? '');
            if ($sub_slug === '') {
                continue;
            }

            $targets[$sub_slug] = $this->build_menu_url($parent_slug, $sub_slug);

            if ($this->submenu_exists($parent_slug, $sub_slug)) {
                continue;
            }

            $sub_menu_title = (string) ($sub_item['menu_title'] ?? $sub_slug);
            $sub_page_title = (string) ($sub_item['page_title'] ?? $sub_menu_title);
            $sub_cap = (string) ($sub_item['capability'] ?? $capability);
            if (!current_user_can($sub_cap)) {
                $sub_cap = $capability;
            }

            add_submenu_page(
                $parent_slug,
                esc_html($sub_page_title),
                $sub_menu_title,
                $sub_cap,
                $sub_slug,
                [$this, 'render_snapshot_menu']
            );
        }

        return $targets;
    }

    private function menu_exists(string $target_slug): bool {
        global $menu, $submenu;

        $target_slug = sanitize_text_field($target_slug);
        if ($target_slug === '') {
            return false;
        }

        if (is_array($menu)) {
            foreach ($menu as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $slug = (string) ($item[2] ?? '');
                if ($slug !== '' && $this->menu_slug_matches($slug, $target_slug)) {
                    return true;
                }
            }
        }

        if (is_array($submenu)) {
            foreach ($submenu as $items) {
                if (!is_array($items)) {
                    continue;
                }
                foreach ($items as $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    $slug = (string) ($item[2] ?? '');
                    if ($slug !== '' && $this->menu_slug_matches($slug, $target_slug)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    private function submenu_exists(string $parent_slug, string $target_slug): bool {
        global $submenu;

        $parent_slug = sanitize_text_field($parent_slug);
        $target_slug = sanitize_text_field($target_slug);
        if ($parent_slug === '' || $target_slug === '') {
            return false;
        }

        if (empty($submenu[$parent_slug]) || !is_array($submenu[$parent_slug])) {
            return false;
        }

        foreach ($submenu[$parent_slug] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $slug = (string) ($item[2] ?? '');
            if ($slug !== '' && $this->menu_slug_matches($slug, $target_slug)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Menu pages of each active plugin, found by the callback that renders the page: add_menu_page() and
     * add_submenu_page() hook it on get_plugin_page_hookname(). Catches the pages whose slug and title have
     * nothing in common with the plugin folder or name (typical for WooCommerce add-ons under the WooCommerce
     * menu). Items that only link to a URL (edit.php?post_type=..., admin.php?page=x&tab=y) have no callback and
     * are left to the name patterns.
     *
     * @param string[] $active_plugins
     * @return array<string,array{top:array<int|string,array>,sub:array<string,array[]>}> plugin file => items
     */
    private function menu_items_by_owner(array $active_plugins, array $menu, array $submenu): array {
        if (!function_exists('get_plugin_page_hookname')) {
            return [];
        }
        $owner_of_file = self::plugin_file_resolver($active_plugins);
        $self = plugin_basename(SAPM_PLUGIN_FILE);
        $owner_of_hook = function (string $hook) use ($owner_of_file, $self): string {
            global $wp_filter;
            if ($hook === '' || !isset($wp_filter[$hook]) || !is_object($wp_filter[$hook]) || empty($wp_filter[$hook]->callbacks)) {
                return '';
            }
            // add_menu_page() and add_submenu_page() hook the page callback at the default priority 10: look there
            // first, so another plugin's extra action on the page hook (a banner at priority 5) does not own it.
            $by_priority = $wp_filter[$hook]->callbacks;
            if (isset($by_priority[10])) {
                $by_priority = [10 => $by_priority[10]] + $by_priority;
            }
            foreach ($by_priority as $callbacks) {
                foreach ((array) $callbacks as $callback) {
                    $file = self::callable_file($callback['function'] ?? null);
                    $owner = $file !== '' ? $owner_of_file($file) : '';
                    if ($owner !== '' && $owner !== $self) {
                        return $owner;
                    }
                }
            }
            return '';
        };

        $out = [];
        foreach ($menu as $position => $item) {
            $slug = is_array($item) ? (string) ($item[2] ?? '') : '';
            if ($slug === '' || str_contains($slug, '.php') || str_contains($slug, '?')) {
                continue;
            }
            $owner = $owner_of_hook((string) get_plugin_page_hookname($slug, ''));
            if ($owner !== '') {
                $out[$owner]['top'][$position] = $item;
            }
        }
        foreach ($submenu as $parent => $items) {
            if (!is_array($items)) {
                continue;
            }
            foreach ($items as $item) {
                $slug = is_array($item) ? (string) ($item[2] ?? '') : '';
                // No title: a page meant to stay hidden (welcome and setup pages removed later in admin_head).
                if ($slug === '' || str_contains($slug, '.php') || str_contains($slug, '?') || trim(wp_strip_all_tags((string) ($item[0] ?? ''))) === '') {
                    continue;
                }
                $owner = $owner_of_hook((string) get_plugin_page_hookname($slug, (string) $parent));
                if ($owner !== '') {
                    $out[$owner]['sub'][(string) $parent][] = $item;
                }
            }
        }
        return $out;
    }

    /**
     * Snapshots of the menu pages a plugin registered (menu_items_by_owner()): one per own top-level page with its
     * whole submenu (add-on items under it included, as the name patterns always did), and one per foreign parent
     * (WooCommerce, Settings, Tools) with only the plugin's own items and no redirect target, so restoring it never
     * brings back other items of that parent and never redirects it.
     *
     * @param array{top?:array,sub?:array} $items
     * @return array<string,array> key => snapshot
     */
    private function owned_menu_snapshots(array $items, array $menu, array $submenu, int $now): array {
        $out = [];
        $own_parents = [];
        foreach ((array) ($items['top'] ?? []) as $position => $item) {
            $slug = (string) $item[2];
            $own_parents[$slug] = true;
            $subs = [];
            foreach ((array) ($submenu[$slug] ?? []) as $sub_item) {
                if (is_array($sub_item)) {
                    $subs[] = $this->build_submenu_item($sub_item);
                }
            }
            $out['own:' . $slug] = [
                'foreign' => false,
                'parent_slug' => $slug,
                'parent' => $this->build_menu_item($item, $position),
                'submenu' => $subs,
                'menu_url' => $this->build_menu_url($slug, $slug),
                'captured_at' => $now,
            ];
        }
        foreach ((array) ($items['sub'] ?? []) as $parent_slug => $sub_items) {
            $parent_slug = (string) $parent_slug;
            if (isset($own_parents[$parent_slug])) {
                continue;
            }
            $parent = $this->find_menu_item_by_slug($parent_slug, $menu);
            if (empty($parent) || (string) ($parent['slug'] ?? '') === '') {
                continue; // a hidden page (no parent in the menu) has no link to restore
            }
            $subs = [];
            foreach ((array) $sub_items as $sub_item) {
                $subs[] = $this->build_submenu_item($sub_item);
            }
            $out['own:' . $parent_slug] = [
                'foreign' => true,
                'parent_slug' => (string) $parent['slug'],
                'parent' => $parent,
                'submenu' => $subs,
                'menu_url' => '',
                'captured_at' => $now,
            ];
        }
        return $out;
    }

    /**
     * Callable that maps a source file to the active plugin it belongs to ('' for core, themes and MU plugins),
     * also for a plugin folder that is a symlink or junction ($wp_plugin_paths).
     *
     * @param string[] $active_plugins
     */
    public static function plugin_file_resolver(array $active_plugins): callable {
        global $wp_plugin_paths;
        $norm = static function (string $path): string {
            return strtolower(rtrim(str_replace('\\', '/', $path), '/'));
        };
        $root = $norm((string) WP_PLUGIN_DIR) . '/';
        // wp_register_plugin_realpath(): key is the path through the link, value the real path.
        $real = [];
        foreach (is_array($wp_plugin_paths) ? $wp_plugin_paths : [] as $link_dir => $real_dir) {
            $real[$norm((string) $link_dir)] = $norm((string) $real_dir);
        }
        $files = [];
        $dirs = [];
        foreach ($active_plugins as $plugin) {
            $plugin = (string) $plugin;
            $dir = dirname($plugin);
            if ($dir === '.' || $dir === '') {
                $files[$root . strtolower($plugin)] = $plugin;
                continue;
            }
            $path = $root . strtolower($dir);
            $dirs[$path . '/'] = $plugin;
            $resolved = $real[$path] ?? '';
            if ($resolved === '' && function_exists('realpath')) {
                $found = realpath((string) WP_PLUGIN_DIR . '/' . $dir);
                $resolved = is_string($found) ? $norm($found) : '';
            }
            if ($resolved !== '' && $resolved !== $path) {
                $dirs[$resolved . '/'] = $plugin;
            }
        }
        return static function (string $file) use ($files, $dirs): string {
            $norm = strtolower(str_replace('\\', '/', $file));
            if (isset($files[$norm])) {
                return $files[$norm];
            }
            foreach ($dirs as $prefix => $plugin) {
                if (strncmp($norm, $prefix, strlen($prefix)) === 0) {
                    return $plugin;
                }
            }
            return '';
        };
    }

    /**
     * Source file of a callback ('' when unknown or internal). For an object method the class of the object
     * decides, so a page class that extends a class of another plugin still belongs to its own plugin.
     *
     * @param mixed $fn
     */
    public static function callable_file($fn): string {
        if ($fn instanceof ALTOS_Profiled_Callback) {
            $fn = $fn->cb; // a profiled request: the wrapped callback decides, not the profiler
        }
        try {
            if ($fn instanceof Closure) {
                $ref = new ReflectionFunction($fn);
            } elseif (is_string($fn) && str_contains($fn, '::')) {
                $ref = new ReflectionClass(explode('::', $fn, 2)[0]);
            } elseif (is_string($fn)) {
                $ref = function_exists($fn) ? new ReflectionFunction($fn) : null;
            } elseif (is_array($fn) && count($fn) === 2) {
                $class = is_object($fn[0]) ? get_class($fn[0]) : (string) $fn[0];
                $ref = class_exists($class, false) ? new ReflectionClass($class) : null;
            } elseif (is_object($fn)) {
                $ref = new ReflectionClass(get_class($fn));
            } else {
                $ref = null;
            }
        } catch (ReflectionException $e) {
            return '';
        }
        $file = $ref ? $ref->getFileName() : false;
        return is_string($file) ? $file : '';
    }

    private function get_plugin_menu_slug_patterns(string $plugin_slug, string $plugin_name = ''): array {
        $plugin_slug = sanitize_key((string) $plugin_slug);
        $patterns = [];

        if ($plugin_slug !== '') {
            $escaped_slug = preg_quote($plugin_slug, '/');
            $patterns[] = '/' . $escaped_slug . '/i';
            $patterns[] = '/page=.*' . $escaped_slug . '/i';
        }

        $plugin_name = sanitize_text_field((string) $plugin_name);
        if ($plugin_name !== '') {
            $name_slug = sanitize_title($plugin_name);
            if ($name_slug !== '') {
                $escaped_name = preg_quote($name_slug, '/');
                $patterns[] = '/' . $escaped_name . '/i';
            }
        }

        if ($plugin_slug === 'woocommerce') {
            $patterns = [
                '/^woocommerce$/i',
                '/^wc-/i',
                '/^admin\.php\?page=wc-/i',
                '/post_type=product/i',
                '/post_type=shop_/i',
                '/^wc-admin&path=\//i',
                '/wc-settings/i',
            ];
        }

        return array_values(array_unique(array_filter($patterns)));
    }

    private function collect_menu_slugs_matching_patterns(array $menu, array $submenu, array $patterns): array {
        if (empty($patterns)) {
            return [];
        }

        $matched = [];

        foreach ($menu as $item) {
            if (!is_array($item)) {
                continue;
            }
            $slug = (string) ($item[2] ?? '');
            if ($slug === '') {
                continue;
            }
            foreach ($patterns as $pattern) {
                if ($pattern !== '' && @preg_match($pattern, $slug) === 1) {
                    $matched[] = $slug;
                    break;
                }
            }
        }

        foreach ($submenu as $items) {
            if (!is_array($items)) {
                continue;
            }
            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $slug = (string) ($item[2] ?? '');
                if ($slug === '') {
                    continue;
                }
                foreach ($patterns as $pattern) {
                    if ($pattern !== '' && @preg_match($pattern, $slug) === 1) {
                        $matched[] = $slug;
                        break;
                    }
                }
            }
        }

        return array_values(array_unique(array_filter($matched)));
    }

    private function find_primary_menu_snapshot(string $plugin_dir, string $plugin_name, array $menu, array $submenu): ?array {
        $plugin_dir = strtolower(trim((string) $plugin_dir));
        $plugin_name = strtolower(trim((string) $plugin_name));
        if ($plugin_dir === '' && $plugin_name === '') {
            return null;
        }

        $best_item = null;
        $best_position = null;
        $best_score = 0;

        foreach ($menu as $position => $item) {
            if (!is_array($item)) {
                continue;
            }
            $slug = strtolower((string) ($item[2] ?? ''));
            $menu_title = strtolower(wp_strip_all_tags((string) ($item[0] ?? '')));
            if ($slug === '' && $menu_title === '') {
                continue;
            }

            $score = 0;
            if ($plugin_dir !== '' && str_contains($slug, $plugin_dir)) {
                $score += 3;
            }
            if ($plugin_dir !== '' && str_contains($menu_title, $plugin_dir)) {
                $score += 2;
            }
            if ($plugin_name !== '' && str_contains($menu_title, $plugin_name)) {
                $score += 4;
            }
            if ($plugin_name !== '' && str_contains($slug, $plugin_name)) {
                $score += 1;
            }

            if ($score > $best_score) {
                $best_score = $score;
                $best_item = $item;
                $best_position = $position;
            }
        }

        if (empty($best_item) || $best_score === 0) {
            return null;
        }

        $parent = $this->build_menu_item($best_item, $best_position);
        $parent_slug = (string) ($parent['slug'] ?? '');
        if ($parent_slug === '') {
            return null;
        }

        $submenu_items = [];
        if (!empty($submenu[$parent_slug]) && is_array($submenu[$parent_slug])) {
            foreach ($submenu[$parent_slug] as $sub_item) {
                if (!is_array($sub_item)) {
                    continue;
                }
                $submenu_items[] = $this->build_submenu_item($sub_item);
            }
        }

        return [
            'parent_slug' => $parent_slug,
            'parent' => $parent,
            'submenu' => $submenu_items,
        ];
    }

    private function find_menu_snapshot(string $target_slug, array $menu, array $submenu): ?array {
        $target_slug = sanitize_text_field($target_slug);
        if ($target_slug === '') {
            return null;
        }

        $parent_slug = '';
        foreach ($submenu as $parent => $items) {
            if (!is_array($items)) {
                continue;
            }
            foreach ($items as $item) {
                $slug = is_array($item) ? (string) ($item[2] ?? '') : '';
                if ($slug === '') {
                    continue;
                }
                if ($this->menu_slug_matches($slug, $target_slug)) {
                    $parent_slug = (string) $parent;
                    break 2;
                }
            }
        }

        if ($parent_slug === '') {
            $parent_item = $this->find_menu_item_by_slug($target_slug, $menu);
            if (empty($parent_item)) {
                return null;
            }
            $parent_slug = (string) ($parent_item['slug'] ?? '');
        } else {
            $parent_item = $this->find_menu_item_by_slug($parent_slug, $menu);
            if (empty($parent_item)) {
                return null;
            }
        }

        $submenu_items = [];
        if (!empty($submenu[$parent_slug]) && is_array($submenu[$parent_slug])) {
            foreach ($submenu[$parent_slug] as $sub_item) {
                if (!is_array($sub_item)) {
                    continue;
                }
                $submenu_items[] = $this->build_submenu_item($sub_item);
            }
        }

        return [
            'parent_slug' => $parent_slug,
            'parent' => $parent_item,
            'submenu' => $submenu_items,
        ];
    }

    private function find_menu_item_by_slug(string $slug, array $menu): ?array {
        $slug = sanitize_text_field($slug);
        foreach ($menu as $position => $item) {
            if (!is_array($item)) {
                continue;
            }
            $item_slug = (string) ($item[2] ?? '');
            if ($item_slug === '') {
                continue;
            }
            if ($this->menu_slug_matches($item_slug, $slug) || $item_slug === $slug) {
                return $this->build_menu_item($item, $position);
            }
        }
        return null;
    }

    private function menu_slug_matches(string $slug, string $target_slug): bool {
        $slug = (string) $slug;
        $target_slug = (string) $target_slug;
        if ($slug === $target_slug) {
            return true;
        }

        $page = $this->extract_page_from_slug($slug);
        if ($page !== '' && $page === $target_slug) {
            return true;
        }

        return false;
    }

    private function extract_page_from_slug(string $slug): string {
        $slug = trim((string) $slug);
        if ($slug === '') {
            return '';
        }

        $parts = wp_parse_url($slug);
        if (!is_array($parts)) {
            return '';
        }
        $query = [];
        if (!empty($parts['query'])) {
            parse_str($parts['query'], $query);
        }
        if (!empty($query['page'])) {
            return sanitize_text_field($query['page']);
        }

        return '';
    }

    private function build_menu_item(array $item, $menu_position = null): array {
        $position = $item[7] ?? null;
        if ($position === null && $menu_position !== null) {
            $position = $menu_position;
        }
        return [
            'menu_title' => (string) ($item[0] ?? ''),
            'capability' => (string) ($item[1] ?? 'manage_options'),
            'slug' => (string) ($item[2] ?? ''),
            'page_title' => (string) ($item[3] ?? ($item[0] ?? '')),
            'icon' => (string) ($item[6] ?? ''),
            'position' => $position,
        ];
    }

    private function build_submenu_item(array $item): array {
        return [
            'menu_title' => (string) ($item[0] ?? ''),
            'capability' => (string) ($item[1] ?? 'manage_options'),
            'slug' => (string) ($item[2] ?? ''),
            'page_title' => (string) ($item[3] ?? ($item[0] ?? '')),
        ];
    }

    private function is_current_admin_url(string $url): bool {
        $url = trim((string) $url);
        if ($url === '') {
            return false;
        }

        $scheme = is_ssl() ? 'https://' : 'http://';
        $host = sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ?? ''  ) );
        $request_uri = sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ?? ''  ) );
        if ($host === '' || $request_uri === '') {
            return false;
        }

        $current = $scheme . $host . $request_uri;
        $current_parts = wp_parse_url($current);
        $target_parts = wp_parse_url($url);
        if (!is_array($current_parts) || !is_array($target_parts)) {
            return false;
        }

        $current_path = $current_parts['path'] ?? '';
        $target_path = $target_parts['path'] ?? '';
        if ($current_path === '' || $target_path === '') {
            return false;
        }

        if (untrailingslashit($current_path) !== untrailingslashit($target_path)) {
            return false;
        }

        $current_query = $current_parts['query'] ?? '';
        $target_query = $target_parts['query'] ?? '';

        return trim((string) $current_query) === trim((string) $target_query);
    }

    // ========================================
    // Frontend Optimization - AJAX Handlers
    // ========================================

}
