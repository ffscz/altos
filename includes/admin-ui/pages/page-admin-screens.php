<?php
/**
 * ALTOS page: Rules / Admin screens. Plugin rules per admin screen, per group of screens and globally.
 *
 * Rules live in the option sapm_plugin_rules (SAPM_OPTION_KEY): key "_global_admin", "_group_<group>" or a screen
 * definition id, each an array plugin file => enabled | disabled | defer (no entry = Default, inherited).
 * The page shows one target at a time (?screen=<key>), saves only the changed entries through ALTOS_UI_Store
 * (optimistic lock, 409 on a conflict) and validates them with the rules of the legacy sapm_save_rules handler.
 * "Copy rules to..." (N6) copies the stored rules of the shown target to other screens or groups through the same
 * validation, in one locked write (altos_admin_screens_copy).
 * In Simple mode (F5) the page shows the Simple variant (screen 21): one screen, On / Off per plugin, saved through
 * altos_admin_screens_simple_save, which turns the switches into the same operations and the same validation.
 *
 * @package ALTOS
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once dirname(__DIR__) . '/class-altos-simple-mode.php';

final class ALTOS_Page_Admin_Screens extends ALTOS_UI_Page {

    public const SAVE_ACTION = 'altos_admin_screens_save';
    public const COPY_ACTION = 'altos_admin_screens_copy';
    public const SIMPLE_SAVE_ACTION = 'altos_admin_screens_simple_save';
    /** Copy modes: replace the own rules of a target, or add to them (the copied plugins win). */
    public const COPY_MODES = ['replace', 'merge'];
    public const GLOBAL_KEY = '_global_admin';
    public const STATES = ['enabled', 'disabled', 'defer'];
    /** Days of performance samples shown as "cost here". */
    public const PERF_DAYS = 30;
    /** At most this many sampled screen keys are read for one target. */
    public const PERF_MAX_KEYS = 25;
    /** Rows shown before "Show all" when the table is sorted by cost (the costliest ones). */
    public const SHOW_LIMIT = 12;

    /** @var array<string,array>|null Targets of this request */
    private $targets = null;

    /** @var array<string,string>|null Active plugins file => name */
    private $plugins = null;

    public function id(): string {
        return 'admin-screens';
    }

    public function view(): string {
        return 'rules';
    }

    public function sections(): array {
        return ['' => __('Admin screens', 'altos')];
    }

    public function title(): string {
        return __('Admin screens', 'altos');
    }

    /**
     * Top bar of design 02: Discard and Save changes always visible (disabled while nothing changed). The Simple
     * variant (design 21) saves from the footer of its plugin card, so the top bar has no change controls.
     */
    public function topbar_actions(string $section, array $data): array {
        return ALTOS_Simple_Mode::active() ? [['type' => 'save', 'buttons' => false]] : [['type' => 'save', 'always' => true, 'discard' => true]];
    }

    /** Design 02 has no Actions menu. */
    public function show_actions_menu(string $section, array $data): bool {
        return false;
    }

    public function ajax_actions(): array {
        return [self::SAVE_ACTION => [$this, 'save'], self::COPY_ACTION => [$this, 'copy'], self::SIMPLE_SAVE_ACTION => [$this, 'simple_save']];
    }

    // -- Simple mode (screen 21) -------------------------------------------------------------------

    /** Simple variant: own template, script and styles; the Advanced ones otherwise. */
    public function render(string $section, array $data): void {
        if (isset($data['simple']) && ALTOS_Simple_Mode::active()) {
            $page = $this;
            $mode = 'simple';
            include dirname(__DIR__) . '/templates/views/admin-screens-simple.php';
            return;
        }
        parent::render($section, $data);
    }

    public function scripts(): array {
        if (!ALTOS_Simple_Mode::active()) {
            return parent::scripts();
        }
        return is_file(SAPM_PLUGIN_DIR . 'assets/ui/view-simple.js') ? ['altos-view-simple' => self::asset('assets/ui/view-simple.js')] : [];
    }

    public function styles(): array {
        if (!ALTOS_Simple_Mode::active()) {
            return parent::styles();
        }
        return is_file(SAPM_PLUGIN_DIR . 'assets/ui/view-simple.css') ? ['altos-view-simple' => self::asset('assets/ui/view-simple.css')] : [];
    }

    /**
     * Target shown: ?screen=<key>; in Simple mode only screens exist, so Global, a group or nothing shows the
     * default screen (ALTOS_Simple_Mode::default_screen()).
     */
    private function view_key(): string {
        $key = $this->current_key();
        if (ALTOS_Simple_Mode::active() && ($this->targets()[$key]['type'] ?? '') !== 'screen') {
            $key = ALTOS_Simple_Mode::default_screen($this->targets());
        }
        return $key;
    }

    /**
     * Save the switches of the Simple variant: changes {"screen": key, "plugins": {file: true|false}} and the version
     * of sapm_plugin_rules. The switches become operations (ALTOS_Simple_Mode::toggle_ops()) that go through
     * sanitize_rules() and ALTOS_UI_Store exactly like a save of the Advanced page.
     *
     * @return array|WP_Error
     */
    public function simple_save() {
        $this->forget();
        $req = ALTOS_UI_Store::request();
        if (is_wp_error($req)) {
            return $req;
        }
        $in = $req['changes'];
        $targets = $this->targets();
        $screen = isset($in['screen']) && is_string($in['screen']) ? $in['screen'] : '';
        if ($screen === '' || sanitize_key($screen) !== $screen || ($targets[$screen]['type'] ?? '') !== 'screen') {
            return self::invalid(__('Unknown admin screen.', 'altos'));
        }
        if (!empty($targets[$screen]['always_all'])) {
            return self::invalid(__('Every plugin always loads on this screen, it has no rules.', 'altos'));
        }
        $want = $in['plugins'] ?? null;
        if (!is_array($want) || !$want || array_keys($want) === range(0, count($want) - 1)) {
            return self::invalid(__('The request is not valid. Reload the page and try again.', 'altos'));
        }
        $plugins = $this->plugins();
        $rules = get_option(self::option(), []);
        $rules = is_array($rules) ? $rules : [];
        $states = [];
        foreach ($want as $plugin => $on) {
            $plugin = (string) $plugin;
            if (!is_bool($on)) {
                return self::invalid(__('The request is not valid. Reload the page and try again.', 'altos'));
            }
            if (!isset($plugins[$plugin]) || $plugin === self::self_plugin()) {
                return self::invalid(__('Unknown plugin.', 'altos'));
            }
            if (!$on && method_exists('SAPM_Database', 'protected_block_error')
                && ($protected = SAPM_Database::protected_block_error([$plugin]))) {
                return $protected;
            }
            $states[$plugin] = [
                'own' => self::own_state($rules, $screen, $plugin),
                'inherited' => $this->inherited($screen, $plugin, $rules)['state'],
            ];
            // Admin fixes off: Defer acts as Block (SAPM_Core::defer_plugin()), the switch shows it as off.
            if (!self::core()->defer_loads() && self::core()->can_defer($plugin)) {
                $states[$plugin] = array_map(static function ($state) {
                    return $state === 'defer' ? 'disabled' : $state;
                }, $states[$plugin]);
            }
        }
        $ops = ALTOS_Simple_Mode::toggle_ops($screen, $want, $states);
        $option = self::option();
        if (!$ops) {
            if (!hash_equals(ALTOS_UI_Store::version($rules), $req['version'])) {
                return new WP_Error('conflict', __('These settings were changed somewhere else in the meantime. Reload the page and make your changes again.', 'altos'), ['status' => 409, 'version' => ALTOS_UI_Store::version($rules)]);
            }
            return ['option' => $option, 'value' => $rules, 'version' => ALTOS_UI_Store::version($rules), 'changed' => false, 'message' => __('Nothing to change.', 'altos')];
        }
        $result = ALTOS_UI_Store::apply($option, $ops, $req['version'], [$this, 'sanitize_rules'], [
            'default' => [],
            'keys' => array_keys($targets),
            'max_depth' => 2,
            'note' => 'Admin screens (Simple)',
        ]);
        if (!is_array($result)) {
            return $result;
        }
        self::core()->set_rules(is_array($result['value']) ? $result['value'] : []);
        $result['message'] = __('Saved. The changes apply the next time this screen opens.', 'altos');
        return $result;
    }

    private static function core(): SAPM_Core {
        return SAPM_Core::init();
    }

    private static function option(): string {
        return defined('SAPM_OPTION_KEY') ? (string) SAPM_OPTION_KEY : 'sapm_plugin_rules';
    }

    /** Basename of ALTOS itself: always loads, never has a rule. */
    public static function self_plugin(): string {
        if (defined('SAPM_PLUGIN_FILE') && function_exists('plugin_basename')) {
            return (string) plugin_basename(SAPM_PLUGIN_FILE);
        }
        return 'altos/altos.php';
    }

    /** Forget the per-request caches (tests, or after the rules changed). */
    public function forget(): void {
        $this->targets = null;
        $this->plugins = null;
    }

    // -- Targets: Global, groups, screens ----------------------------------------------------------

    /**
     * Labels of the screen groups of SAPM_Core::define_screens(), in display order.
     *
     * @return array<string,string>
     */
    public static function group_labels(): array {
        return [
            'core' => __('WordPress core', 'altos'),
            'content' => __('Content', 'altos'),
            'woocommerce' => __('WooCommerce', 'altos'),
            'cpt' => __('Custom post types', 'altos'),
            'settings' => __('Settings', 'altos'),
            'plugins' => __('Plugin pages', 'altos'),
            'other' => __('Other', 'altos'),
        ];
    }

    /**
     * Where a screen definition is found in wp-admin (from its matcher), shown as a hint.
     */
    public static function screen_path(string $def_id): string {
        $paths = [
            'dashboard' => 'index.php',
            'posts_list' => 'edit.php',
            'post_edit' => 'post.php',
            'pages_list' => 'edit.php?post_type=page',
            'page_edit' => 'post.php?post_type=page',
            'media_library' => 'upload.php',
            'media_edit' => 'post.php?post_type=attachment',
            'comments' => 'edit-comments.php',
            'users_list' => 'users.php',
            'user_edit' => 'user-edit.php, profile.php',
            'plugins_page' => 'plugins.php',
            'themes' => 'themes.php',
            'customizer' => 'customize.php',
            'widgets' => 'widgets.php',
            'menus' => 'nav-menus.php',
            'settings_general' => 'options-general.php',
            'settings_other' => 'options-*.php',
            'tools' => 'tools.php, import.php, export.php, site-health.php',
            'woo_products_list' => 'edit.php?post_type=product',
            'woo_product_edit' => 'post.php?post_type=product',
            'woo_orders_list' => 'admin.php?page=wc-orders',
            'woo_order_edit' => 'post.php?post_type=shop_order',
            'woo_settings' => 'admin.php?page=wc-settings',
            'woo_other' => 'admin.php?page=wc-*',
            'cpt_list' => 'edit.php?post_type=*',
            'cpt_edit' => 'post.php?post_type=*',
            'plugin_pages' => 'admin.php?page=*',
        ];
        return $paths[$def_id] ?? '';
    }

    /**
     * Address to open for "Preview unsaved rules": the first concrete file of the screen path hint
     * (no wildcard), else the dashboard.
     */
    public static function preview_url(string $path): string {
        $first = trim(explode(',', $path)[0]);
        if ($first === '' || strpos($first, '*') !== false || strpos($first, 'post.php') === 0) {
            return admin_url('index.php');
        }
        return admin_url($first);
    }

    /**
     * Dynamic screens are listed only when they can occur (same check as the classic settings).
     */
    private static function has_relevant_content(string $def_id): bool {
        if (in_array($def_id, ['cpt_list', 'cpt_edit'], true)) {
            if (!function_exists('get_post_types')) {
                return false;
            }
            $cpts = array_diff((array) get_post_types(['_builtin' => false, 'public' => true], 'names'), ['product', 'shop_order', 'shop_coupon']);
            return !empty($cpts);
        }
        return true;
    }

    /**
     * Every editable target: key => [type, label, group, group_label, path, always_all].
     * type is global, group or screen; key is the rule key in sapm_plugin_rules.
     *
     * @return array<string,array>
     */
    public function targets(): array {
        if ($this->targets !== null) {
            return $this->targets;
        }
        $labels = self::group_labels();
        $screens = [];
        foreach (self::core()->get_screen_definitions() as $def_id => $def) {
            $def_id = (string) $def_id;
            if ($def_id === '' || sanitize_key($def_id) !== $def_id || strpos($def_id, '_') === 0) {
                continue;
            }
            if (!empty($def['dynamic']) && !self::has_relevant_content($def_id)) {
                continue;
            }
            $group = sanitize_key((string) ($def['group'] ?? 'other'));
            $group = $group !== '' ? $group : 'other';
            $screens[$group][$def_id] = $def;
        }

        $targets = [
            self::GLOBAL_KEY => [
                'type' => 'global',
                'label' => __('Global', 'altos'),
                'group' => '',
                'group_label' => '',
                'path' => '',
                'always_all' => false,
            ],
        ];
        $order = array_unique(array_merge(array_keys($labels), array_keys($screens)));
        foreach ($order as $group) {
            if (empty($screens[$group])) {
                continue;
            }
            $group_label = $labels[$group] ?? ucwords(str_replace(['_', '-'], ' ', $group));
            $targets['_group_' . $group] = [
                'type' => 'group',
                'label' => $group_label,
                'group' => $group,
                'group_label' => $group_label,
                'path' => '',
                'always_all' => false,
            ];
            foreach ($screens[$group] as $def_id => $def) {
                $targets[$def_id] = [
                    'type' => 'screen',
                    'label' => (string) ($def['label'] ?? self::core()->get_screen_label($def_id)),
                    'group' => $group,
                    'group_label' => $group_label,
                    'path' => self::screen_path($def_id),
                    'always_all' => !empty($def['always_all']),
                ];
            }
        }
        return $this->targets = $targets;
    }

    /**
     * Target of this request: ?screen=<key>, or an admin address (edit.php, edit.php?post_type=page) or a WordPress
     * screen id (edit-post) of a screen; Global when missing or unknown.
     */
    public function current_key(): string {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing.
        $raw = isset($_GET['screen']) && is_string($_GET['screen']) ? strtolower(trim(sanitize_text_field(wp_unslash($_GET['screen'])))) : '';
        $targets = $this->targets();
        $key = sanitize_key($raw);
        if (isset($targets[$key])) {
            return $key;
        }
        $def = self::screen_of_address(substr($raw, 0, 191));
        return $def !== null && ($targets[$def]['type'] ?? '') === 'screen' ? $def : self::GLOBAL_KEY;
    }

    /** Screen definition of an admin address or a WordPress screen id, null when none matches. */
    private static function screen_of_address(string $value): ?string {
        if (preg_match('#^([a-z0-9_-]+\.php)(?:\?(.*))?$#', $value, $m)) {
            parse_str($m[2] ?? '', $query);
            $type = isset($query['post_type']) && is_string($query['post_type']) ? sanitize_key($query['post_type']) : '';
            if ($m[1] === 'edit.php') {
                $id = 'edit-' . ($type !== '' ? $type : 'post');
            } elseif ($m[1] === 'post.php' || $m[1] === 'post-new.php') {
                $id = $type !== '' ? $type : 'post';
            } else {
                $id = 'admin:' . $m[1];
            }
        } elseif (preg_match('/^[a-z0-9_-]+$/', $value)) {
            $id = $value;
        } else {
            return null;
        }
        $def = self::core()->match_screen_definition($id);
        return is_string($def) && $def !== '' ? $def : null;
    }

    public static function target_url(string $key): string {
        $url = ALTOS_Admin_App::url('rules');
        return $key === self::GLOBAL_KEY ? $url : add_query_arg(['screen' => $key], $url);
    }

    // -- Plugins and rules -------------------------------------------------------------------------

    /**
     * Active plugins (per site and network-activated), file => name, sorted by name.
     *
     * @return array<string,string>
     */
    public function plugins(): array {
        if ($this->plugins !== null) {
            return $this->plugins;
        }
        if (!function_exists('get_plugins') && is_readable(ABSPATH . 'wp-admin/includes/plugin.php')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $all = function_exists('get_plugins') ? (array) get_plugins() : [];
        $core = self::core();
        $active = array_merge($core->get_active_plugins_raw(), array_keys($core->get_sitewide_plugins_raw()));
        $out = [];
        foreach ($active as $file) {
            $file = (string) $file;
            if ($file === '' || isset($out[$file])) {
                continue;
            }
            $name = isset($all[$file]['Name']) && (string) $all[$file]['Name'] !== '' ? (string) $all[$file]['Name'] : $file;
            $out[$file] = $name;
        }
        uasort($out, 'strnatcasecmp');
        return $this->plugins = $out;
    }

    /**
     * Stored state of one target (no inheritance), null = Default.
     */
    private static function own_state(array $rules, string $key, string $plugin): ?string {
        $target_rules = isset($rules[$key]) && is_array($rules[$key]) ? $rules[$key] : [];
        return self::core()->get_rule_state($target_rules, $plugin);
    }

    /**
     * Value a target inherits when its own rule is Default: [state, source, label].
     * Screen: group, then Global (SAPM_Core::get_inherited_rule). Group: Global. Global: nothing. On a multisite the
     * network rules lie under all of them (source network).
     * A null state means no rule anywhere: the plugin loads.
     */
    public function inherited(string $key, string $plugin, array $rules): array {
        $target = $this->targets()[$key] ?? null;
        $state = null;
        $source = null;
        if ($target !== null && $target['type'] === 'screen') {
            $inh = self::core()->get_inherited_rule($plugin, $key);
            $state = $inh['state'] ?? null;
            $source = $inh['source'] ?? null;
        } elseif ($target !== null && $target['type'] === 'group') {
            $state = self::own_state($rules, self::GLOBAL_KEY, $plugin);
            $source = $state !== null ? 'global' : null;
            if ($state === null) {
                $state = self::network_state($key, $plugin);
                $source = $state !== null ? 'network' : null;
            }
        } elseif ($target !== null && $target['type'] === 'global') {
            $state = self::network_state(self::GLOBAL_KEY, $plugin);
            $source = $state !== null ? 'network' : null;
        }
        if ($source === 'group') {
            $label = (string) ($target['group_label'] ?? '');
        } elseif ($source === 'global') {
            $label = __('Global', 'altos');
        } elseif ($source === 'network') {
            $label = __('Network', 'altos');
        } else {
            $label = '';
        }
        return ['state' => $state, 'source' => $source, 'label' => $label];
    }

    /**
     * Network rule a group or Global target inherits (multisite): the group key of the network rules, then their
     * Global. Null on a single site and without a network rule.
     */
    private static function network_state(string $key, string $plugin): ?string {
        $network = self::core()->get_network_rules();
        if (!$network) {
            return null;
        }
        $keys = $key === self::GLOBAL_KEY ? [self::GLOBAL_KEY] : [$key, self::GLOBAL_KEY];
        foreach ($keys as $k) {
            $state = self::own_state($network, $k, $plugin);
            if ($state !== null) {
                return $state;
            }
        }
        return null;
    }

    /**
     * Locked network rule over a plugin on a target (multisite, F9): ['state', 'label'] where label names the network
     * target that set it (Global, the group or the screen), null when nothing locks it.
     */
    public function network_lock(string $key, string $plugin): ?array {
        $lock = self::core()->get_enforced_rule_for_target($plugin, $key);
        if ($lock === null) {
            return null;
        }
        $target = $this->targets()[$key] ?? [];
        if ($lock['level'] === 'global') {
            $label = __('Global', 'altos');
        } elseif ($lock['level'] === 'group') {
            $label = ($target['type'] ?? '') === 'group' ? (string) $target['label'] : (string) ($target['group_label'] ?? '');
        } else {
            $label = (string) ($target['label'] ?? $key);
        }
        return ['state' => (string) $lock['state'], 'label' => $label];
    }

    /**
     * Effective state on a target, for counts: a locked network rule, own rule, else the inherited one, else enabled.
     */
    private function effective(string $key, string $plugin, array $rules): string {
        $target = $this->targets()[$key] ?? null;
        $lock = $target !== null && $target['type'] !== 'screen' ? $this->network_lock($key, $plugin) : null;
        if ($lock !== null) {
            $state = $lock['state'];
        } elseif ($target !== null && $target['type'] === 'screen') {
            $eff = self::core()->get_effective_rule($plugin, $key, $key);
            $state = $eff['state'] ?? null;
        } else {
            $state = self::own_state($rules, $key, $plugin);
            if ($state === null) {
                $state = $this->inherited($key, $plugin, $rules)['state'];
            }
        }
        return in_array($state, self::STATES, true) ? (string) $state : 'enabled';
    }

    /**
     * Dependency data for the cascade: map child => parents (active plugins only), usable flag, well-known parents.
     */
    public function dependency_info(): array {
        $info = ['enabled' => false, 'usable' => false, 'map' => [], 'parents' => []];
        if (!class_exists('SAPM_Dependencies')) {
            return $info;
        }
        $deps = SAPM_Dependencies::init();
        $info['enabled'] = method_exists($deps, 'is_cascade_enabled') ? (bool) $deps->is_cascade_enabled() : true;
        $info['usable'] = method_exists($deps, 'has_usable_map') ? (bool) $deps->has_usable_map() : true;
        $active = $this->plugins();
        if ($info['enabled']) {
            foreach ((array) $deps->get_dependency_map() as $child => $parents) {
                $child = (string) $child;
                if (!isset($active[$child])) {
                    continue;
                }
                $list = array_values(array_filter(array_map('strval', (array) $parents), static function ($p) use ($active) {
                    return isset($active[$p]);
                }));
                if ($list) {
                    $info['map'][$child] = $list;
                }
            }
        }
        if (method_exists('SAPM_Dependencies', 'get_parent_plugins')) {
            $info['parents'] = array_values(array_intersect(array_map('strval', array_keys(SAPM_Dependencies::get_parent_plugins())), array_keys($active)));
        }
        return $info;
    }

    /**
     * What loads on a target with these effective states: loaded and deferred counts and the cascade
     * (child => blocking parent), the same way SAPM_Core::apply_cascade() decides.
     *
     * @param array<string,string> $states plugin => effective state
     * @param array<string,bool>   $defer_ok plugin => can be deferred
     * @param bool                 $defer_loads false: admin fixes off, Defer acts as Block (SAPM_Core::defer_plugin())
     */
    public static function summarize(array $states, array $defer_ok, array $deps, bool $defer_loads = true): array {
        $self = self::self_plugin();
        $blocked = [];
        foreach ($states as $plugin => $state) {
            $off = $state === 'disabled' || (!$defer_loads && $state === 'defer' && !empty($defer_ok[$plugin]));
            if ($off && $plugin !== $self) {
                $blocked[$plugin] = true;
            }
        }
        $kept = [];
        $cascade = [];
        if ($blocked && !empty($deps['enabled'])) {
            if (empty($deps['usable'])) {
                // No dependency map yet: a hidden well-known parent loads anyway (fatal error guard).
                foreach ((array) $deps['parents'] as $parent) {
                    if (isset($blocked[$parent])) {
                        unset($blocked[$parent]);
                        $kept[$parent] = true;
                    }
                }
            } else {
                do {
                    $added = false;
                    foreach ((array) $deps['map'] as $child => $parents) {
                        if (isset($blocked[$child]) || $child === $self || !isset($states[$child])) {
                            continue;
                        }
                        foreach ((array) $parents as $parent) {
                            if (isset($blocked[$parent])) {
                                $cascade[$child] = (string) $parent;
                                $blocked[$child] = true;
                                $added = true;
                                break;
                            }
                        }
                    }
                } while ($added);
            }
        }
        $deferred = 0;
        foreach ($states as $plugin => $state) {
            if ($state === 'defer' && !isset($blocked[$plugin]) && !empty($defer_ok[$plugin]) && $plugin !== $self) {
                $deferred++;
            }
        }
        return [
            'total' => count($states),
            'loaded' => count($states) - count($blocked),
            'deferred' => $deferred,
            'cascade' => $cascade,
            'kept' => array_keys($kept),
        ];
    }

    /**
     * Per target counts for the navigation: rules stored on it and, for screens, how many plugins load.
     *
     * @return array<string,array{rules:int,loaded:int,total:int,deferred:int}>
     */
    public function tree(array $rules, array $deps, array $defer_ok): array {
        $plugins = array_keys($this->plugins());
        $out = [];
        foreach ($this->targets() as $key => $target) {
            $own = isset($rules[$key]) && is_array($rules[$key]) ? $rules[$key] : [];
            $count = 0;
            foreach ($own as $state) {
                $count += in_array($state, self::STATES, true) ? 1 : 0;
            }
            $row = ['rules' => $count, 'loaded' => count($plugins), 'total' => count($plugins), 'deferred' => 0];
            if ($target['type'] === 'screen' && !$target['always_all']) {
                $states = [];
                foreach ($plugins as $plugin) {
                    $states[$plugin] = $this->effective($key, $plugin, $rules);
                }
                $sum = self::summarize($states, $defer_ok, $deps, self::core()->defer_loads());
                $row['loaded'] = $sum['loaded'];
                $row['deferred'] = $sum['deferred'];
            }
            $out[$key] = $row;
        }
        return $out;
    }

    /**
     * Sampled cost on a target over the last PERF_DAYS days from SAPM_Perf_Store, merged over every sampled
     * screen key of the target (weighted by samples). Null when nothing was sampled.
     */
    public function perf(string $key): ?array {
        if (!class_exists('SAPM_Perf_Store') || get_option(SAPM_Perf_Store::SCHEMA_OPTION) !== SAPM_Perf_Store::SCHEMA_VERSION) {
            return null;
        }
        $targets = $this->targets();
        $target = $targets[$key] ?? null;
        if ($target === null) {
            return null;
        }
        $core = self::core();
        $keys = [];
        foreach (SAPM_Perf_Store::get_screens('admin', self::PERF_DAYS) as $screen_key => $n) {
            $screen_key = (string) $screen_key;
            if ($target['type'] !== 'global') {
                $def = $core->match_screen_definition($screen_key);
                if ($def === null) {
                    continue;
                }
                if ($target['type'] === 'screen' && $def !== $key) {
                    continue;
                }
                if ($target['type'] === 'group' && (($targets[$def]['group'] ?? null) !== $target['group'])) {
                    continue;
                }
            }
            $keys[] = $screen_key;
            if (count($keys) >= self::PERF_MAX_KEYS) {
                break;
            }
        }
        if (!$keys) {
            return null;
        }
        $sum = [];
        foreach ($keys as $screen_key) {
            foreach (SAPM_Perf_Store::get_screen_stats('admin', $screen_key, self::PERF_DAYS) as $file => $stats) {
                $n = (int) ($stats['n'] ?? 0);
                if ($n <= 0) {
                    continue;
                }
                $file = (string) $file;
                $row = $sum[$file] ?? ['n' => 0, 'ms' => 0.0, 'queries' => 0.0];
                $row['n'] += $n;
                $row['ms'] += (float) ($stats['avg_ms'] ?? 0) * $n;
                $row['queries'] += (float) ($stats['avg_queries'] ?? 0) * $n;
                $sum[$file] = $row;
            }
        }
        $request = $sum[SAPM_Perf_Store::REQUEST_ROW] ?? null;
        if ($request === null) {
            return null;
        }
        $plugins = [];
        foreach ($sum as $file => $row) {
            if ($file === SAPM_Perf_Store::REQUEST_ROW) {
                continue;
            }
            $plugins[$file] = ['ms' => round($row['ms'] / $row['n'], 1), 'n' => $row['n']];
        }
        return [
            'n' => $request['n'],
            'ms' => round($request['ms'] / $request['n'], 1),
            'queries' => round($request['queries'] / $request['n'], 1),
            'screens' => count($keys),
            'plugins' => $plugins,
        ];
    }

    /**
     * Enabled conditional rules per plugin that can apply in the admin.
     *
     * @return array<string,int>
     */
    private static function conditions(): array {
        $out = [];
        foreach (self::core()->get_conditional_rules() as $rule) {
            if (!is_array($rule) || empty($rule['enabled'])) {
                continue;
            }
            $scope = (string) ($rule['scope'] ?? 'both');
            $plugin = (string) ($rule['plugin'] ?? '');
            if ($plugin !== '' && ($scope === 'both' || $scope === 'admin')) {
                $out[$plugin] = ($out[$plugin] ?? 0) + 1;
            }
        }
        return $out;
    }

    // -- View model --------------------------------------------------------------------------------

    public function data(string $section = ''): array {
        $core = self::core();
        $rules = $core->get_rules();
        $targets = $this->targets();
        $key = $this->view_key();
        $target = $targets[$key];
        $self = self::self_plugin();
        $deps = $this->dependency_info();
        $perf = $this->perf($key);
        $conditions = self::conditions();

        $defer_ok = [];
        foreach ($this->plugins() as $file => $name) {
            $defer_ok[$file] = $file !== $self && $core->can_defer($file);
        }
        $suggestion_items = $target['type'] === 'screen' || ALTOS_Simple_Mode::active() ? $this->suggestion_items() : [];
        $suggested = self::suggested_states($suggestion_items, $key);

        $rows = [];
        $states = [];
        foreach ($this->plugins() as $file => $name) {
            $own = $file === $self ? null : self::own_state($rules, $key, $file);
            $inh = $this->inherited($key, $file, $rules);
            $lock = $file === $self ? null : $this->network_lock($key, $file);
            $rows[] = [
                'file' => $file,
                'name' => $name,
                'own' => $own ?? 'default',
                'inherited' => $inh,
                'deferOk' => $defer_ok[$file],
                'protected' => $file === $self,
                'cost' => isset($perf['plugins'][$file]) ? $perf['plugins'][$file]['ms'] : null,
                'conditions' => $conditions[$file] ?? 0,
                'suggested' => $own === null && $file !== $self && $lock === null ? ($suggested[$file] ?? null) : null,
                'locked' => $lock,
            ];
            if ($file === $self) {
                $states[$file] = 'enabled';
            } else {
                $states[$file] = $lock !== null ? $lock['state'] : ($own ?? ($inh['state'] ?? 'enabled'));
            }
        }
        // Costliest first when there are samples, else by name (already sorted).
        if ($perf !== null) {
            usort($rows, static function ($a, $b) {
                $diff = ($b['cost'] ?? -1) <=> ($a['cost'] ?? -1);
                return $diff !== 0 ? $diff : strnatcasecmp($a['name'], $b['name']);
            });
        }

        $parent_key = '';
        if ($target['type'] === 'screen') {
            $parent_key = '_group_' . $target['group'];
        } elseif ($target['type'] === 'group') {
            $parent_key = self::GLOBAL_KEY;
        }

        $out = [
            'target' => [
                'key' => $key,
                'type' => $target['type'],
                'label' => $target['label'],
                'groupLabel' => $target['group_label'],
                'path' => $target['path'],
                'alwaysAll' => $target['always_all'],
                'parentKey' => $parent_key,
                'parentUrl' => $parent_key !== '' ? self::target_url($parent_key) : '',
            ],
            'plugins' => $rows,
            'summary' => self::summarize($states, $defer_ok, $deps, self::core()->defer_loads()),
            'deferLoads' => self::core()->defer_loads(),
            'deps' => $deps,
            'self' => $self,
            'perf' => $perf !== null ? ['n' => $perf['n'], 'ms' => $perf['ms'], 'queries' => $perf['queries'], 'screens' => $perf['screens']] : null,
            'tree' => $this->tree($rules, $deps, $defer_ok),
            'saveAction' => self::SAVE_ACTION,
            'copyAction' => self::COPY_ACTION,
            'ownRules' => $this->own_rule_count($rules, $key),
            'option' => self::option(),
            'versions' => [
                self::option() => ALTOS_UI_Store::version_of(self::option(), []),
            ],
            'text' => self::js_text(),
            'stateLabels' => ['enabled' => __('Enable', 'altos'), 'defer' => __('Defer', 'altos'), 'disabled' => __('Block', 'altos')],
            'showLimit' => $perf !== null ? self::SHOW_LIMIT : 0,
        ];
        if (ALTOS_Simple_Mode::active()) {
            $out['simple'] = ALTOS_Simple_Mode::screens($out, $targets, $suggestion_items, self::SIMPLE_SAVE_ACTION);
        }
        return $out;
    }

    /**
     * Open screen suggestions of the engine for one target: plugin file => rule state (disabled or defer).
     * The first (strongest) suggestion of a plugin wins.
     *
     * @return array<string,string>
     */
    public static function suggested_states(array $items, string $key): array {
        $out = [];
        foreach ($items as $item) {
            if (!is_array($item) || ($item['kind'] ?? '') !== 'screen' || ($item['status'] ?? '') !== 'open'
                || (string) ($item['ruleKey'] ?? '') !== $key) {
                continue;
            }
            $plugin = (string) ($item['plugin'] ?? '');
            if ($plugin !== '' && !isset($out[$plugin])) {
                $out[$plugin] = ($item['action'] ?? '') === 'defer' ? 'defer' : 'disabled';
            }
        }
        return $out;
    }

    /**
     * Small static line icons of this view (paths of the design, 24 x 24 grid), aria-hidden.
     */
    public static function svg(string $name, int $size = 12, string $stroke = '2.2'): string {
        $paths = [
            'override' => 'M12 8a4 4 0 1 0 0 8a4 4 0 1 0 0-8z',
            'inherited' => 'M12 19V5M6 11l6-6 6 6',
            'suggested' => 'M9 18h6M10 21h4M12 3a6 6 0 0 0-3.6 10.8c.7.5 1.1 1.3 1.1 2.2h5c0-.9.4-1.7 1.1-2.2A6 6 0 0 0 12 3z',
            'unsaved' => 'M4 20h4L19 9l-4-4L4 16zM13.5 6.5l4 4',
            'condition' => 'M4 6h9M17 6h3M4 12h3M11 12h9M4 18h11M19 18h1M15 4v4M9 10v4M17 16v4',
            'protected' => 'M6 11h12v9H6zM8.5 11V8a3.5 3.5 0 0 1 7 0v3',
            'cascade' => 'M6 3v10a4 4 0 0 0 4 4h9M15 13l4 4-4 4',
            'chevron' => 'M6 9l6 6 6-6',
            'ext' => 'M14 4h6v6M20 4l-9 9M18 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h5',
            'info' => 'M12 3a9 9 0 1 0 0 18a9 9 0 1 0 0-18zM12 11v5M12 7.5v.5',
            'reset' => 'M4 4v5h5M4.6 15a8 8 0 1 0 1.8-8.4L4 9',
            'search' => 'M11 4a7 7 0 1 0 0 14a7 7 0 1 0 0-14zM20 20l-4-4',
            'globe' => 'M12 3a9 9 0 1 0 0 18a9 9 0 1 0 0-18zM3 12h18M12 3c2.8 2.6 4 5.6 4 9s-1.2 6.4-4 9M12 3c-2.8 2.6-4 5.6-4 9s1.2 6.4 4 9',
        ];
        if (!isset($paths[$name])) {
            return '';
        }
        return '<svg aria-hidden="true" focusable="false" width="' . (int) $size . '" height="' . (int) $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="' . esc_attr($stroke) . '" stroke-linecap="round" stroke-linejoin="round"><path d="' . esc_attr($paths[$name]) . '"></path></svg>';
    }

    /**
     * Source pill of the rule table: kind override, inherited, suggested, unsaved, condition, protected or cascade.
     */
    public static function source_pill(string $kind, string $label, string $title = ''): string {
        $icon = $kind === 'network' ? 'protected' : $kind;
        return '<span class="as-src" data-as-kind="' . esc_attr($kind) . '" data-altos-source="' . esc_attr($kind) . '"'
            . ($title !== '' ? ' title="' . esc_attr($title) . '"' : '') . '>' . self::svg($icon) . esc_html($label) . '</span>';
    }

    /** Suggestions of the engine for the tip of the Simple variant, [] when the Suggestions page is not loaded. */
    private function suggestion_items(): array {
        $pages = ALTOS_UI_Page::registered();
        $page = $pages['suggestions'] ?? null;
        return $page instanceof ALTOS_UI_Page && method_exists($page, 'suggestions') ? (array) $page->suggestions() : [];
    }

    /**
     * Texts of the page script.
     *
     * @return array<string,string>
     */
    private static function js_text(): array {
        return [
            'override' => __('Override', 'altos'),
            /* translators: %s: where the rule comes from (group name or Global) */
            'inherited' => __('Inherited from %s', 'altos'),
            'notSet' => __('No rule, loads', 'altos'),
            'protected' => __('Protected', 'altos'),
            /* translators: %s: name of the parent plugin */
            'cascadeChild' => __('Blocked with %s', 'altos'),
            /* translators: %s: list of plugin names */
            'cascadeParent' => __('Also blocked here, they need this plugin: %s', 'altos'),
            'keptParent' => __('Loads anyway: the dependency map is not built yet, so blocking this parent plugin is ignored.', 'altos'),
            'deferIgnored' => __('Defer is ignored for this plugin, it loads normally.', 'altos'),
            /* translators: %s: number of all active plugins */
            'loadedOf' => __('of %s', 'altos'),
            /* translators: %d: number of deferred plugins */
            'deferred' => __('%d deferred', 'altos'),
            /* translators: 1: plugins shown, 2: all plugins */
            'shown' => __('%1$s of %2$s plugins', 'altos'),
            'saved' => __('Rules saved.', 'altos'),
            'conflictTitle' => __('Rules changed somewhere else', 'altos'),
            'conflictText' => __('Another tab or user saved rules since this page was loaded. Reload the page to see them, then make your changes again. Your unsaved changes here will be lost.', 'altos'),
            'reload' => __('Reload page', 'altos'),
            'copyDirty' => __('Save or discard your changes first, Copy rules to... copies the saved rules.', 'altos'),
            'copyNone' => __('Choose at least one screen or group.', 'altos'),
            /* translators: %s: where the rule comes from (group name or Global) */
            'inheritedFrom' => __('Inherited: %s', 'altos'),
            'overrideUnsaved' => __('Override, unsaved', 'altos'),
            'suggestedUnsaved' => __('Suggested, unsaved', 'altos'),
            /* translators: %s: Block or Defer */
            'suggested' => __('Suggested: %s', 'altos'),
            'suggestedTitle' => __('ALTOS suggests this rule. Click to set it, then save.', 'altos'),
            /* translators: %d: number of conditional rules */
            'condition' => __('Condition: %d rules', 'altos'),
            'conditionOne' => __('Condition: 1 rule', 'altos'),
            /* translators: 1: plugins shown, 2: all plugins */
            'shownCost' => __('%1$s of %2$s plugins, sorted by cost on this screen', 'altos'),
            /* translators: 1: plugins shown, 2: all plugins */
            'shownName' => __('%1$s of %2$s plugins, sorted by name', 'altos'),
            /* translators: %d: number of all plugins */
            'showAll' => __('Show all %d', 'altos'),
        ];
    }

    // -- Saving ------------------------------------------------------------------------------------

    /**
     * Save changed rule entries of one or more targets.
     * Changes are operations [{"path": [target key, plugin file], "value": "enabled|disabled|defer"} or "delete": true].
     *
     * @return array|WP_Error
     */
    public function save() {
        $this->forget();
        $result = ALTOS_UI_Store::save_request(self::option(), [$this, 'sanitize_rules'], [
            'default' => [],
            'keys' => array_keys($this->targets()),
            'max_depth' => 2,
            'note' => 'Admin screens',
        ]);
        if (!is_array($result)) {
            return $result;
        }
        $rules = is_array($result['value']) ? $result['value'] : [];
        self::core()->set_rules($rules);
        $defer_ok = [];
        foreach ($this->plugins() as $file => $name) {
            $defer_ok[$file] = $file !== self::self_plugin() && self::core()->can_defer($file);
        }
        $result['tree'] = $this->tree($rules, $this->dependency_info(), $defer_ok);
        $result['message'] = __('Rules saved.', 'altos');
        return $result;
    }

    /**
     * Validate the changed entries with the rules of the legacy sapm_save_rules handler: the key passes
     * sanitize_key(), the entry passes SAPM_Admin::sanitize_rule_entry() without a change (plugin file, state
     * enabled, disabled or defer, Defer only where SAPM_Core::can_defer() allows it; Default removes the entry). Unlike the legacy handler a bad entry is rejected, not silently dropped,
     * and entries the page did not touch are kept exactly as stored.
     *
     * @param mixed $merged  Stored value with the changes applied by the store (not used, rebuilt from $current).
     * @param mixed $current Stored value.
     * @param array $changes Operations sent by the page.
     * @return array|WP_Error
     */
    public function sanitize_rules($merged, $current, array $changes) {
        $clean = is_array($current) ? $current : [];
        if (array_keys($changes) !== range(0, count($changes) - 1)) {
            return self::invalid(__('The request is not valid. Reload the page and try again.', 'altos'));
        }
        $targets = $this->targets();
        $plugins = $this->plugins();
        $self = self::self_plugin();
        $core = self::core();

        foreach ($changes as $op) {
            $path = is_array($op) && isset($op['path']) && is_array($op['path']) ? array_values($op['path']) : [];
            if (count($path) !== 2 || !is_string($path[0]) || !is_string($path[1])) {
                return self::invalid(__('The request is not valid. Reload the page and try again.', 'altos'));
            }
            list($key, $plugin) = $path;
            if (sanitize_key($key) !== $key || !isset($targets[$key])) {
                return self::invalid(__('Unknown admin screen.', 'altos'));
            }
            if (!empty($targets[$key]['always_all'])) {
                return self::invalid(__('Every plugin always loads on this screen, it has no rules.', 'altos'));
            }
            $value = !empty($op['delete']) ? 'default' : ($op['value'] ?? null);
            $entry = SAPM_Admin::sanitize_rule_entry($plugin, $value, $core);
            if ($entry['plugin'] !== $plugin || !isset($plugins[$plugin])) {
                return self::invalid(__('Unknown plugin.', 'altos'));
            }
            if ($plugin === $self) {
                return self::invalid(__('ALTOS always loads, it cannot have a rule.', 'altos'));
            }
            if ($value !== 'default' && !in_array($value, self::STATES, true)) {
                return self::invalid(__('Unknown rule state.', 'altos'));
            }
            if (in_array($value, ['disabled', 'defer'], true) && method_exists('SAPM_Database', 'protected_block_error')
                && ($protected = SAPM_Database::protected_block_error([$plugin]))) {
                return $protected;
            }
            if ($entry['state'] !== $value) {
                return new WP_Error(
                    'defer_unsafe',
                    __('Other plugins may depend on this plugin, so it cannot be deferred. Load or block it instead.', 'altos'),
                    ['status' => 400]
                );
            }
            $old = isset($clean[$key]) && is_array($clean[$key]) && in_array($clean[$key][$plugin] ?? null, self::STATES, true) ? (string) $clean[$key][$plugin] : null;
            $locked = $core->enforced_change_error($key, $plugin, $old, $value === 'default' ? null : $value, (string) $plugins[$plugin]);
            if ($locked !== null) {
                return $locked;
            }

            if (!isset($clean[$key]) || !is_array($clean[$key])) {
                $clean[$key] = [];
            }
            if ($value === 'default') {
                unset($clean[$key][$plugin]);
            } else {
                $clean[$key][$plugin] = $value;
            }
            if ($clean[$key] === []) {
                unset($clean[$key]);
            }
        }
        return $clean;
    }

    /**
     * Rules stored on a target for active plugins (what Copy rules to... copies).
     */
    public function own_rule_count(array $rules, string $key): int {
        $plugins = $this->plugins();
        $count = 0;
        foreach ((isset($rules[$key]) && is_array($rules[$key]) ? $rules[$key] : []) as $plugin => $state) {
            $count += isset($plugins[(string) $plugin]) && in_array($state, self::STATES, true) ? 1 : 0;
        }
        return $count;
    }

    /**
     * Targets Copy rules to... can write: every target except the source and screens where every plugin loads.
     *
     * @return array<string,array>
     */
    public function copy_targets(string $source): array {
        $out = [];
        foreach ($this->targets() as $key => $target) {
            if ($key !== $source && empty($target['always_all'])) {
                $out[$key] = $target;
            }
        }
        return $out;
    }

    /**
     * Copy the stored rules of one target to other targets. Request: changes = {"source": key, "targets": [keys],
     * "mode": "replace" | "merge"} and the version of the option. Replace makes the rules of active plugins on
     * each target equal to the source (Default where the source has no rule); merge only sets the source rules.
     * Rules of inactive plugins are left as they are. The operations go through sanitize_rules() and
     * ALTOS_UI_Store (lock, version check, change log), so a copy is validated exactly like a save.
     *
     * @return array|WP_Error
     */
    public function copy() {
        $this->forget();
        $req = ALTOS_UI_Store::request();
        if (is_wp_error($req)) {
            return $req;
        }
        $in = $req['changes'];
        $targets = $this->targets();
        $source = isset($in['source']) && is_string($in['source']) ? $in['source'] : '';
        $mode = isset($in['mode']) && is_string($in['mode']) ? $in['mode'] : 'replace';
        $keys = isset($in['targets']) && is_array($in['targets']) ? array_values($in['targets']) : null;
        if ($source === '' || sanitize_key($source) !== $source || !isset($targets[$source]) || !empty($targets[$source]['always_all'])) {
            return self::invalid(__('Unknown admin screen.', 'altos'));
        }
        if (!in_array($mode, self::COPY_MODES, true) || $keys === null) {
            return self::invalid(__('The request is not valid. Reload the page and try again.', 'altos'));
        }
        if (!$keys) {
            return self::invalid(__('Choose at least one screen or group to copy to.', 'altos'));
        }
        $allowed = $this->copy_targets($source);
        $dest = [];
        foreach ($keys as $key) {
            if (!is_string($key) || sanitize_key($key) !== $key || !isset($allowed[$key])) {
                return self::invalid(__('Unknown admin screen.', 'altos'));
            }
            $dest[$key] = true;
        }

        $option = self::option();
        $current = get_option($option, []);
        $current = is_array($current) ? $current : [];
        if (!hash_equals(ALTOS_UI_Store::version($current), $req['version'])) {
            return new WP_Error('conflict', __('These settings were changed somewhere else in the meantime. Reload the page and make your changes again.', 'altos'), ['status' => 409, 'version' => ALTOS_UI_Store::version($current)]);
        }

        $plugins = $this->plugins();
        $self = self::self_plugin();
        $from = [];
        $skipped = [];
        foreach ((isset($current[$source]) && is_array($current[$source]) ? $current[$source] : []) as $plugin => $state) {
            $plugin = (string) $plugin;
            // A Block or Defer of a protected plugin stored before it was protected is ignored by the loader and
            // refused by sanitize_rules(): skip it (and leave it alone on the targets) instead of failing the copy.
            if (in_array($state, ['disabled', 'defer'], true) && self::is_protected($plugin)) {
                $skipped[$plugin] = true;
                continue;
            }
            // A Defer rule the core would ignore now (others depend on the plugin) is not copied.
            if (isset($plugins[$plugin]) && $plugin !== $self && in_array($state, self::STATES, true)
                && ($state !== 'defer' || self::core()->can_defer($plugin))) {
                $from[$plugin] = $state;
            }
        }
        $note = $skipped ? ' ' . sprintf(
            /* translators: %d: number of rules */
            _n('%d rule of a protected plugin was skipped.', '%d rules of protected plugins were skipped.', count($skipped), 'altos'),
            count($skipped)
        ) : '';

        // A rule the network locked on a target is left as stored there (sanitize_rules() refuses to change it).
        $locked = 0;
        $ops = [];
        foreach (array_keys($dest) as $key) {
            $own = isset($current[$key]) && is_array($current[$key]) ? $current[$key] : [];
            foreach ($from as $plugin => $state) {
                if (($own[$plugin] ?? null) !== $state) {
                    if (self::core()->get_enforced_rule_for_target($plugin, $key) !== null) {
                        $locked++;
                        continue;
                    }
                    $ops[] = ['path' => [$key, $plugin], 'value' => $state];
                }
            }
            if ($mode === 'replace') {
                foreach ($own as $plugin => $state) {
                    $plugin = (string) $plugin;
                    if (!isset($from[$plugin]) && !isset($skipped[$plugin]) && isset($plugins[$plugin]) && $plugin !== $self) {
                        if (self::core()->get_enforced_rule_for_target($plugin, $key) !== null) {
                            $locked++;
                            continue;
                        }
                        $ops[] = ['path' => [$key, $plugin], 'delete' => true];
                    }
                }
            }
        }
        if ($locked) {
            $note .= ' ' . sprintf(
                /* translators: %d: number of rules */
                _n('%d rule set by the network administrator was left as it is.', '%d rules set by the network administrator were left as they are.', $locked, 'altos'),
                $locked
            );
        }

        $count = count($dest);
        if (!$ops) {
            return [
                'option' => $option,
                'value' => $current,
                'version' => ALTOS_UI_Store::version($current),
                'changed' => false,
                'copied' => 0,
                'skipped' => count($skipped),
                'tree' => $this->tree_of($current),
                'message' => _n('Nothing to copy, the target already has these rules.', 'Nothing to copy, the targets already have these rules.', $count, 'altos') . $note,
            ];
        }

        $result = ALTOS_UI_Store::apply($option, $ops, $req['version'], [$this, 'sanitize_rules'], [
            'default' => [],
            'keys' => array_keys($targets),
            'max_depth' => 2,
            'note' => 'Admin screens: copy rules',
        ]);
        if (!is_array($result)) {
            return $result;
        }
        $rules = is_array($result['value']) ? $result['value'] : [];
        self::core()->set_rules($rules);
        $result['copied'] = count($from);
        $result['skipped'] = count($skipped);
        $result['tree'] = $this->tree_of($rules);
        $result['message'] = sprintf(
            /* translators: %d: number of screens or groups */
            _n('Rules copied to %d screen or group.', 'Rules copied to %d screens or groups.', $count, 'altos'),
            $count
        ) . $note;
        return $result;
    }

    private function tree_of(array $rules): array {
        $defer_ok = [];
        foreach ($this->plugins() as $file => $name) {
            $defer_ok[$file] = $file !== self::self_plugin() && self::core()->can_defer($file);
        }
        return $this->tree($rules, $this->dependency_info(), $defer_ok);
    }

    private static function is_protected(string $plugin): bool {
        return class_exists('SAPM_Database') && method_exists('SAPM_Database', 'is_protected_plugin') && SAPM_Database::is_protected_plugin($plugin);
    }

    private static function invalid(string $message): WP_Error {
        return new WP_Error('invalid_rule', $message, ['status' => 400]);
    }
}

// The page needs the rule engine; without it (tests of the kit, broken install) the built-in placeholder stays.
if (class_exists('SAPM_Core')) {
    ALTOS_UI_Page::register(new ALTOS_Page_Admin_Screens());
}
