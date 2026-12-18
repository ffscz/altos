<?php
/**
 * ALTOS page: Rules / Frontend. Matrix of active plugins x frontend page types (sapm_frontend_rules) and the
 * frontend settings (sapm_frontend_settings), each saved separately through ALTOS_UI_Store.
 *
 * Contexts, rule sanitizing and protection come from SAPM_Frontend and the SAPM_Admin sanitizers, so this
 * page never keeps its own copy of them.
 *
 * @package ALTOS
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('SAPM_Logic_Fixes', false)) {
    require_once SAPM_PLUGIN_DIR . 'includes/class-sapm-logic-fixes.php';
}
if (!class_exists('SAPM_Frontend', false)) {
    require_once SAPM_PLUGIN_DIR . 'includes/class-sapm-frontend.php';
}
if (!class_exists('SAPM_URL_Map', false)) {
    require_once SAPM_PLUGIN_DIR . 'includes/class-sapm-url-map.php';
}

final class ALTOS_Page_Frontend extends ALTOS_UI_Page {

    public const RULES_OPTION = 'sapm_frontend_rules';
    public const SETTINGS_OPTION = 'sapm_frontend_settings';
    public const SAVE_RULES = 'altos_frontend_save_rules';
    public const SAVE_SETTINGS = 'altos_frontend_save_settings';
    public const TEST_URL = 'altos_frontend_test_url';

    /** Longest address the Test a URL form accepts. */
    private const MAX_URL = 2000;

    /** Switches of sapm_frontend_settings the page edits (url_patterns stays as stored). */
    public const SETTING_KEYS = ['enabled', 'admin_bypass', 'wc_protection', 'sampling_enabled', 'asset_audit'];

    /** Keys of one context entry in sapm_frontend_rules. */
    private const ENTRY_KEYS = ['_mode', 'disabled_plugins', 'enabled_plugins'];

    /** Filtering modes stored in _mode (SAPM_Frontend::ALLOWED_FILTER_MODES). */
    public const MODES = ['passthrough', 'blacklist', 'whitelist'];

    /**
     * Contexts that the 1.x early (plugin loading time) detection can only recognise from query variables, not
     * from pretty permalinks (AUDIT L-fe1). With Frontend fixes on, the URL resolver (SAPM_URL_Map) knows them.
     */
    private const LATE_CONTEXTS = [
        'single_post', 'single_page', 'single_cpt', 'attachment', 'error_404',
        'archive_category', 'archive_tag', 'archive_author', 'archive_date', 'archive_cpt', 'archive_taxonomy',
    ];

    /** Order of the context groups of SAPM_Frontend::define_contexts(); unknown groups follow. */
    private const GROUP_ORDER = ['core', 'content', 'archive', 'woocommerce', 'special', 'other'];

    /** Matrix columns shown first (after Default), in this order; the other page types follow. */
    private const LEAD_COLUMNS = [
        'homepage', 'single_post', 'single_page', 'archive_category', 'search', 'error_404',
        'wc_product', 'wc_shop', 'wc_cart', 'wc_checkout', 'wc_account',
    ];

    public function id(): string {
        return 'frontend';
    }

    public function view(): string {
        return 'rules';
    }

    public function sections(): array {
        return ['frontend' => __('Frontend', 'altos')];
    }

    public function title(): string {
        return __('Frontend', 'altos');
    }

    /** Top bar (design 03): Save changes always visible, disabled while nothing changed. */
    public function topbar_actions(string $section, array $data): array {
        return [['type' => 'save', 'always' => true]];
    }

    public function ajax_actions(): array {
        return [
            self::SAVE_RULES => [$this, 'save_rules'],
            self::SAVE_SETTINGS => [$this, 'save_settings'],
            self::TEST_URL => [$this, 'test_url'],
        ];
    }

    // -- Access to the frontend optimizer ---------------------------------------------------------

    /**
     * The frontend optimizer: the class is always loaded by altos.php, the instance exists on AJAX requests,
     * otherwise it is created here.
     */
    private function frontend(): ?SAPM_Frontend {
        if (!class_exists('SAPM_Frontend') || !class_exists('SAPM_Core')) {
            return null;
        }
        return SAPM_Frontend::init(SAPM_Core::init());
    }

    /**
     * Defaults of sapm_frontend_rules (SAPM_Frontend::get_default_rules()).
     */
    private function default_rules(): array {
        return class_exists('SAPM_Frontend')
            ? SAPM_Frontend::get_default_rules()
            : ['_global' => ['_mode' => 'passthrough', 'disabled_plugins' => [], 'enabled_plugins' => []]];
    }

    /**
     * Defaults of sapm_frontend_settings, the same array SAPM_Frontend::get_settings() returns without the option.
     */
    public static function default_settings(): array {
        return [
            'enabled' => false,
            'admin_bypass' => true,
            'sampling_enabled' => false,
            'asset_audit' => false,
            'wc_protection' => true,
            'url_patterns' => [],
        ];
    }

    /**
     * Stored settings with defaults for missing keys. A missing wc_protection counts as on
     * (SAPM_Frontend::is_wc_protection_enabled()).
     */
    private function settings(): array {
        $stored = get_option(self::SETTINGS_OPTION, self::default_settings());
        return array_merge(self::default_settings(), is_array($stored) ? $stored : []);
    }

    private function rules(): array {
        $rules = get_option(self::RULES_OPTION, $this->default_rules());
        return is_array($rules) ? $rules : [];
    }

    /**
     * Context definitions (id => [label, group]), ordered by group and priority.
     *
     * @return array<string,array{label:string,group:string}>
     */
    private function contexts(): array {
        $fe = $this->frontend();
        $defs = $fe ? $fe->get_context_definitions() : [];
        $order = array_flip(self::GROUP_ORDER);
        $list = [];
        foreach ($defs as $id => $def) {
            $id = sanitize_key((string) $id);
            if ($id === '' || $id === '_global' || !is_array($def)) {
                continue;
            }
            $group = sanitize_key((string) ($def['group'] ?? 'other'));
            $list[$id] = [
                'label' => (string) ($def['label'] ?? $id),
                'group' => $group !== '' ? $group : 'other',
                'priority' => (int) ($def['priority'] ?? 0),
            ];
        }
        uasort($list, static function ($a, $b) use ($order) {
            $ga = $order[$a['group']] ?? count($order);
            $gb = $order[$b['group']] ?? count($order);
            return $ga !== $gb ? $ga - $gb : $b['priority'] - $a['priority'];
        });
        foreach ($list as $id => $def) {
            unset($list[$id]['priority']);
        }
        return $list;
    }

    private static function group_label(string $group): string {
        $labels = [
            'core' => __('Core pages', 'altos'),
            'content' => __('Content', 'altos'),
            'archive' => __('Archives', 'altos'),
            'woocommerce' => __('WooCommerce', 'altos'),
            'special' => __('Feeds', 'altos'),
            'other' => __('Other', 'altos'),
        ];
        return $labels[$group] ?? ucfirst(str_replace(['-', '_'], ' ', $group));
    }

    /**
     * Active plugins (raw list, plus network active ones), name and file, sorted by name.
     *
     * @return array<int,array{file:string,name:string}>
     */
    private function plugins(): array {
        $files = [];
        if (class_exists('SAPM_Core')) {
            $core = SAPM_Core::init();
            $files = array_merge($core->get_active_plugins_raw(), array_keys($core->get_sitewide_plugins_raw()));
        } else {
            $files = (array) get_option('active_plugins', []);
        }
        if (!function_exists('get_plugins') && defined('ABSPATH') && is_readable(ABSPATH . 'wp-admin/includes/plugin.php')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $all = function_exists('get_plugins') ? get_plugins() : [];
        $list = [];
        foreach (array_unique(array_map('strval', $files)) as $file) {
            if ($file === '' || strpos($file, '..') !== false) {
                continue;
            }
            $name = isset($all[$file]['Name']) && (string) $all[$file]['Name'] !== '' ? (string) $all[$file]['Name'] : $file;
            $list[] = ['file' => $file, 'name' => wp_strip_all_tags($name)];
        }
        usort($list, static function ($a, $b) {
            return strcasecmp($a['name'], $b['name']);
        });
        return $list;
    }

    /**
     * Protected cells: context => [plugin, ...] where SAPM_Frontend::is_protected_plugin() keeps the plugin
     * loaded (ALTOS itself, WooCommerce on its critical pages while wc_protection is on, the
     * sapm_frontend_plugin_protected filter). '_global' covers the Default column.
     */
    private function protected_cells(array $plugins, array $contexts): array {
        $fe = $this->frontend();
        if (!$fe) {
            return [];
        }
        $out = [];
        foreach (array_merge(['_global'], array_keys($contexts)) as $ctx) {
            foreach ($plugins as $plugin) {
                if ($fe->is_protected_plugin($plugin['file'], $ctx)) {
                    $out[$ctx][] = $plugin['file'];
                }
            }
        }
        return $out;
    }

    /**
     * WooCommerce critical contexts (SAPM_Frontend::WC_CRITICAL_CONTEXTS).
     *
     * @return string[]
     */
    private static function wc_contexts(): array {
        if (!class_exists('SAPM_Frontend')) {
            return [];
        }
        $ref = new ReflectionClass('SAPM_Frontend');
        $list = $ref->hasConstant('WC_CRITICAL_CONTEXTS') ? $ref->getConstant('WC_CRITICAL_CONTEXTS') : [];
        return is_array($list) ? array_values(array_map('strval', $list)) : [];
    }

    /**
     * Matrix column order: LEAD_COLUMNS first (the design order, cart and checkout right after Shop), then the
     * other page types in group order.
     *
     * @param string[] $ids Page types in group order.
     * @return string[]
     */
    public static function column_order(array $ids): array {
        $lead = array_values(array_intersect(self::LEAD_COLUMNS, $ids));
        return array_merge($lead, array_values(array_diff($ids, $lead)));
    }

    /**
     * Short column names of the known page types (the long label stays in titles and the menus).
     *
     * @param array<string,array{label:string,group:string}> $contexts
     * @return array<string,string>
     */
    public static function short_labels(array $contexts): array {
        $short = [
            'homepage' => __('Home', 'altos'),
            'single_post' => __('Single post', 'altos'),
            'single_page' => __('Page', 'altos'),
            'single_cpt' => __('Custom post', 'altos'),
            'attachment' => __('Attachment', 'altos'),
            'archive_category' => __('Archive', 'altos'),
            'archive_tag' => __('Tag archive', 'altos'),
            'archive_author' => __('Author archive', 'altos'),
            'archive_date' => __('Date archive', 'altos'),
            'archive_cpt' => __('Post type archive', 'altos'),
            'archive_taxonomy' => __('Taxonomy archive', 'altos'),
            'search' => __('Search', 'altos'),
            'error_404' => __('404', 'altos'),
            'wc_product' => __('Product', 'altos'),
            'wc_shop' => __('Shop', 'altos'),
            'wc_cart' => __('Cart', 'altos'),
            'wc_checkout' => __('Checkout', 'altos'),
            'wc_account' => __('My account', 'altos'),
            'wc_endpoint' => __('Account pages', 'altos'),
            'feed' => __('Feeds', 'altos'),
            'other' => __('Other pages', 'altos'),
        ];
        $out = [];
        foreach ($contexts as $id => $def) {
            $out[$id] = $short[$id] ?? (string) $def['label'];
        }
        return $out;
    }

    /**
     * Average sampled load time of each plugin on public pages (ms, weighted by samples over all page types).
     * Empty without frontend sampling data.
     *
     * @return array<string,float>
     */
    private function plugin_costs(): array {
        if (!class_exists('SAPM_Database') || !method_exists('SAPM_Database', 'get_request_type_summary')) {
            return [];
        }
        $sum = [];
        foreach ((array) SAPM_Database::get_request_type_summary('frontend') as $trigger => $row) {
            if (strpos((string) $trigger, 'context:') !== 0 || !isset($row['plugins']) || !is_array($row['plugins'])) {
                continue;
            }
            foreach ($row['plugins'] as $file => $stats) {
                $n = (int) ($stats['samples'] ?? 0);
                // A blocked plugin is stored with 0 ms (it did not load): that is no measured cost, and counting it
                // showed "0.0 ms" and hid every plugin that loads as one without a measured time.
                if ($file === '_total' || $n <= 0 || (float) ($stats['avg_load_ms'] ?? 0) <= 0) {
                    continue;
                }
                $sum[$file]['ms'] = ($sum[$file]['ms'] ?? 0.0) + (float) ($stats['avg_load_ms'] ?? 0) * $n;
                $sum[$file]['n'] = ($sum[$file]['n'] ?? 0) + $n;
            }
        }
        $out = [];
        foreach ($sum as $file => $s) {
            $out[(string) $file] = round($s['ms'] / $s['n'], 1);
        }
        return $out;
    }

    private static function self_plugin(): string {
        if (defined('SAPM_PLUGIN_FILE') && function_exists('plugin_basename')) {
            return (string) plugin_basename(SAPM_PLUGIN_FILE);
        }
        return 'altos/altos.php';
    }

    // -- Rule logic (mirror of SAPM_Frontend::filter_frontend_plugins) ------------------------------

    /**
     * Mode that applies to a context: its own _mode, else the _mode of _global, else passthrough.
     */
    public static function mode_of(array $rules, string $ctx): string {
        $entry = isset($rules[$ctx]) && is_array($rules[$ctx]) ? $rules[$ctx] : [];
        $global = isset($rules['_global']) && is_array($rules['_global']) ? $rules['_global'] : [];
        $mode = (string) ($entry['_mode'] ?? $global['_mode'] ?? 'passthrough');
        return in_array($mode, self::MODES, true) ? $mode : 'passthrough';
    }

    /**
     * Stored rule of one cell: enabled, disabled or default (no entry). Block wins, as in get_all_plugins_state().
     */
    public static function cell_state(array $rules, string $ctx, string $plugin): string {
        $entry = isset($rules[$ctx]) && is_array($rules[$ctx]) ? $rules[$ctx] : [];
        if (in_array($plugin, (array) ($entry['disabled_plugins'] ?? []), true)) {
            return 'disabled';
        }
        if (in_array($plugin, (array) ($entry['enabled_plugins'] ?? []), true)) {
            return 'enabled';
        }
        return 'default';
    }

    /**
     * What a visitor gets on a page type while the optimizer is on: loads or skipped. Uses the precedence of
     * SAPM_Frontend::filter_frontend_plugins() (protection is handled by the caller). $fixes: state of the
     * Frontend fixes switch, null reads it (on: a page type rule wins over the Default column).
     */
    public static function effect(array $rules, string $ctx, string $plugin, ?bool $fixes = null): string {
        $mode = self::mode_of($rules, $ctx);
        if ($mode === 'passthrough') {
            return 'loads';
        }
        $fixes = $fixes ?? SAPM_Logic_Fixes::enabled('frontend');
        $lists = SAPM_Frontend::resolve_rule_lists(self::rule_entry($rules, '_global'), self::rule_entry($rules, $ctx), $fixes);
        return SAPM_Frontend::rule_skips($plugin, $mode, $lists['disabled'], $lists['enabled'], $fixes) ? 'skipped' : 'loads';
    }

    /**
     * One context entry with both plugin lists as arrays.
     */
    private static function rule_entry(array $rules, string $ctx): array {
        $entry = isset($rules[$ctx]) && is_array($rules[$ctx]) ? $rules[$ctx] : [];
        return [
            'disabled_plugins' => array_values((array) ($entry['disabled_plugins'] ?? [])),
            'enabled_plugins' => array_values((array) ($entry['enabled_plugins'] ?? [])),
        ];
    }

    // -- View model ---------------------------------------------------------------------------------

    public function data(string $section = ''): array {
        if (!$this->frontend()) {
            return ['available' => false];
        }
        $rules = $this->rules();
        $settings = $this->settings();
        $contexts = $this->contexts();
        $plugins = $this->plugins();
        $protected = $this->protected_cells($plugins, $contexts);
        $self = self::self_plugin();
        $plugins = array_values(array_filter($plugins, static function ($p) use ($self) {
            return $p['file'] !== $self;
        }));
        $wc_installed = (string) get_option('woocommerce_db_version', '') !== '';

        // WooCommerce page types only on shops (or when rules for them exist).
        $groups = [];
        foreach ($contexts as $id => $def) {
            if ($def['group'] === 'woocommerce' && !$wc_installed && !isset($rules[$id])) {
                unset($contexts[$id]);
                continue;
            }
            $groups[$def['group']] = self::group_label($def['group']);
        }

        // Page types the loader cannot tell apart with pretty permalinks; none while the URL resolver works.
        $resolver = SAPM_URL_Map::active();
        $late = [];
        if (!$resolver && (string) get_option('permalink_structure', '') !== '') {
            $late = array_values(array_intersect(self::LATE_CONTEXTS, array_keys($contexts)));
        }

        $conditions = [];
        if (class_exists('SAPM_Core')) {
            foreach (SAPM_Core::init()->get_conditional_rules() as $rule) {
                if (is_array($rule) && !empty($rule['enabled']) && in_array($rule['scope'] ?? 'both', ['both', 'frontend'], true)) {
                    $conditions[] = [
                        'plugin' => (string) ($rule['plugin'] ?? ''),
                        'device' => (string) ($rule['device'] ?? 'any'),
                        'role' => (string) ($rule['role'] ?? 'any'),
                    ];
                }
            }
        }

        return [
            'available' => true,
            'rules' => $rules,
            'settings' => array_intersect_key($settings, array_flip(self::SETTING_KEYS)),
            'contexts' => $contexts,
            'groups' => $groups,
            'plugins' => $plugins,
            'protected' => $protected,
            'columns' => self::column_order(array_keys($contexts)),
            'labels' => self::short_labels($contexts),
            'costs' => $this->plugin_costs(),
            'safeLink' => (string) get_option('sapm_frontend_safe_key', '') !== '',
            'wcContexts' => self::wc_contexts(),
            'wcInstalled' => $wc_installed,
            'lateContexts' => $late,
            'conditions' => $conditions,
            'frontendFixes' => SAPM_Logic_Fixes::enabled('frontend'),
            'resolver' => $resolver,
            'saveRules' => self::SAVE_RULES,
            'saveSettings' => self::SAVE_SETTINGS,
            'testUrl' => self::TEST_URL,
            'text' => self::texts(),
            'versions' => [
                self::RULES_OPTION => ALTOS_UI_Store::version_of(self::RULES_OPTION, $this->default_rules()),
                self::SETTINGS_OPTION => ALTOS_UI_Store::version_of(self::SETTINGS_OPTION, self::default_settings()),
            ],
        ];
    }

    /**
     * Texts of the page script (also used by the view for the same sentences).
     *
     * @return array<string,string>
     */
    public static function texts(): array {
        return [
            'default' => __('Default', 'altos'),
            'enable' => __('Enable', 'altos'),
            'defer' => __('Defer', 'altos'),
            'block' => __('Block', 'altos'),
            /* translators: %s: rule label (Default, Enable or Block) */
            'loads' => __('%s (loads)', 'altos'),
            /* translators: %s: rule label (Default, Enable or Block) */
            'skipped' => __('%s (skipped)', 'altos'),
            /* translators: %s: effect of the Default column (Enable or Block) */
            'followsDefault' => __('%s (default)', 'altos'),
            /* translators: 1: plugin name, 2: page type, 3: rule with its effect */
            'cellLabel' => __('%1$s on %2$s: %3$s', 'altos'),
            'deferOff' => __('Defer works on admin screens only. Public pages can Enable or Block a plugin.', 'altos'),
            /* translators: 1: page type, 2: filtering mode */
            'modeLabel' => __('%1$s, filtering mode: %2$s', 'altos'),
            'modeInherit' => __('Same as Default', 'altos'),
            'modePassthrough' => __('Loads all', 'altos'),
            'modeBlacklist' => __('Block list', 'altos'),
            'modeWhitelist' => __('Allow list', 'altos'),
            /* translators: %d: number of plugins */
            'skippedCount' => __('%d skipped', 'altos'),
            'noneSkipped' => __('none skipped', 'altos'),
            'protectedCol' => __('protected', 'altos'),
            /* translators: 1: page types with skipped plugins, 2: all page types */
            'statusActive' => __('Active on %1$s of %2$s page types', 'altos'),
            /* translators: %s: number of plugins */
            'statusAvg' => __('%s plugins skipped on an average page', 'altos'),
            'statusOff' => __('Off: every plugin loads on every public page, the rules below are only stored. Asset rules still apply', 'altos'),
            'allowTitle' => __('Use an allow list?', 'altos'),
            'allowText' => __('Only plugins set to Enable load on this page type. Every other plugin is skipped for visitors.', 'altos'),
            'allowButton' => __('Use allow list', 'altos'),
            'conflictTitle' => __('Changed somewhere else', 'altos'),
            'reload' => __('Reload page', 'altos'),
            'savedRules' => __('Frontend rules saved.', 'altos'),
            'showAll' => __('Show all', 'altos'),
            'showLess' => __('Show fewer', 'altos'),
            'checking' => __('Checking...', 'altos'),
            'detected' => __('Detected as', 'altos'),
            'wordpress' => __('WordPress shows', 'altos'),
            'skippedOf' => __('Plugins skipped', 'altos'),
            /* translators: 1: skipped plugins, 2: active plugins */
            'countOf' => __('%1$s of %2$s', 'altos'),
            'none' => __('None', 'altos'),
            /* translators: %s: milliseconds */
            'msSaved' => __('%s ms less', 'altos'),
            'skippedHere' => __('Skipped here:', 'altos'),
            'noneHere' => __('No plugin is skipped here.', 'altos'),
            'unknown' => __('Not known before WordPress loads', 'altos'),
            'testError' => __('The address could not be checked.', 'altos'),
        ];
    }

    // -- Test a URL (N3) --------------------------------------------------------------------------------

    /**
     * AJAX altos_frontend_test_url (nonce and capability checked by the router). POST url: an address of this
     * site or a path starting with "/". Returns the page type the plugin loader uses for it, the page type
     * WordPress shows there (URL resolver), the post or term with per-page rules, and the plugins the rules
     * skip there. Conditions (device, role) are not part of the result.
     *
     * @return array|WP_Error
     */
    public function test_url() {
        $fe = $this->frontend();
        if (!$fe) {
            return self::invalid(__('The frontend optimizer is not available.', 'altos'), 500);
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked by ALTOS_Admin_App::dispatch_page_ajax()
        $raw = isset($_POST['url']) ? wp_unslash($_POST['url']) : '';
        $uri = self::site_uri($raw);
        if ($uri === '') {
            return self::invalid(__('Enter an address of this site, for example /blog/ or the full URL.', 'altos'));
        }
        SAPM_URL_Map::prepare_on_demand(); // a map without autoload while the optimizer or Frontend fixes are off
        return $this->test_uri($uri);
    }

    /**
     * Result of Test a URL for a request URI (path and query string).
     */
    public function test_uri(string $uri): array {
        $fe = $this->frontend();
        $defs = $this->contexts();
        $label = static function (?string $ctx) use ($defs): string {
            return $ctx !== null ? (string) ($defs[$ctx]['label'] ?? $ctx) : '';
        };

        $loader = $fe->resolve_uri($uri);
        $context = is_string($loader['context']) && isset($defs[$loader['context']]) ? $loader['context'] : 'other';
        $wordpress = SAPM_URL_Map::resolve($uri);
        $wp_context = is_array($wordpress) && isset($defs[$wordpress['context']]) ? $wordpress['context'] : null;
        $object = $loader['object'] ?? ($wordpress['object'] ?? null);
        $fixes = SAPM_Logic_Fixes::enabled('frontend');

        if (!class_exists('ALTOS_Frontend_Panel', false)) {
            require_once SAPM_PLUGIN_DIR . 'includes/admin-ui/class-altos-frontend-panel.php';
        }
        $state = ALTOS_Frontend_Panel::build_state($fe, $context, [], $object, $loader['object'] !== null);

        $skipped = [];
        $saved_ms = 0.0;
        $sampled = false;
        foreach ($state['plugins'] as $plugin) {
            if (!empty($plugin['visitor']['loads'])) {
                continue;
            }
            $skipped[] = (string) $plugin['name'];
            if ($plugin['ms'] !== null) {
                $saved_ms += (float) $plugin['ms'];
                $sampled = true;
            }
        }
        natcasesort($skipped);

        $notes = [];
        if (empty($state['enabled'])) {
            $notes[] = __('The frontend optimizer is off, so visitors get every plugin. The list shows what the rules would skip.', 'altos');
        }
        if ($loader['source'] === 'pattern') {
            $notes[] = __('A URL pattern from the frontend settings decides the page type of this address.', 'altos');
        }
        if ($wp_context !== null && $wp_context !== $context) {
            $notes[] = $fixes
                /* translators: 1: page type WordPress shows, 2: page type the plugin loader uses */
                ? sprintf(__('WordPress shows a %1$s page here, but plugins load with the rules of %2$s.', 'altos'), $label($wp_context), $label($context))
                /* translators: 1: page type WordPress shows, 2: page type the plugin loader uses */
                : sprintf(__('WordPress shows a %1$s page here, but plugins load with the rules of %2$s. Turn on Frontend fixes in Settings so the rules of %1$s apply.', 'altos'), $label($wp_context), $label($context));
        } elseif ($wp_context === null && $loader['source'] !== 'pattern') {
            /* translators: %s: page type */
            $notes[] = sprintf(__('ALTOS cannot tell the page type of this address before WordPress loads, so the rules of %s apply.', 'altos'), $label($context));
        }
        $overrides = $state['overrides'];
        if ($overrides && $overrides['count'] > 0) {
            $notes[] = $overrides['applied']
                ? __('This page has own rules from the frontend panel. They are included.', 'altos')
                : __('This page has own rules from the frontend panel, but they are not used while plugins load.', 'altos');
        }

        $path = (string) wp_parse_url($uri, PHP_URL_PATH);
        $query = (string) wp_parse_url($uri, PHP_URL_QUERY);
        return [
            'uri' => $uri,
            'url' => self::page_url($path, $query),
            'context' => $context,
            'contextLabel' => $label($context),
            'wpContext' => $wp_context,
            'wpContextLabel' => $label($wp_context),
            'source' => (string) $loader['source'],
            'object' => $object ? ['type' => (string) $object['type'], 'id' => (int) $object['id']] : null,
            'enabled' => !empty($state['enabled']),
            'mode' => (string) $state['mode'],
            'skipped' => array_values($skipped),
            'skippedCount' => count($skipped),
            'total' => count($state['plugins']),
            'savedMs' => $sampled ? round($saved_ms, 1) : null,
            'notes' => $notes,
        ];
    }

    /**
     * Request URI (path and query string) of an address of this site, '' when it is not one.
     *
     * @param mixed $raw Full URL of the site or a path starting with "/".
     */
    public static function site_uri($raw): string {
        if (!is_string($raw)) {
            return '';
        }
        $raw = trim(wp_strip_all_tags($raw));
        if ($raw === '' || strlen($raw) > self::MAX_URL || preg_match('/[\x00-\x1f\x7f\s]/', $raw)) {
            return '';
        }
        $hash = strpos($raw, '#');
        if ($hash !== false) {
            $raw = substr($raw, 0, $hash);
        }
        if ($raw[0] === '/') {
            if (strpos($raw, '//') === 0) {
                return '';
            }
            return $raw;
        }
        $parts = wp_parse_url($raw);
        if (!is_array($parts) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true) || empty($parts['host'])) {
            return '';
        }
        $home = (string) wp_parse_url(home_url('/'), PHP_URL_HOST);
        if ($home === '' || strtolower((string) $parts['host']) !== strtolower($home)) {
            return '';
        }
        $uri = (string) ($parts['path'] ?? '/');
        $uri = $uri === '' ? '/' : $uri;
        return isset($parts['query']) && $parts['query'] !== '' ? $uri . '?' . $parts['query'] : $uri;
    }

    /**
     * Full URL of a request URI on this site (scheme and host of home).
     */
    private static function page_url(string $path, string $query): string {
        $home = (string) home_url('/');
        $scheme = (string) wp_parse_url($home, PHP_URL_SCHEME);
        $host = (string) wp_parse_url($home, PHP_URL_HOST);
        $port = wp_parse_url($home, PHP_URL_PORT);
        $base = ($scheme !== '' ? $scheme : 'https') . '://' . $host . ($port ? ':' . (int) $port : '');
        return $base . ($path !== '' ? $path : '/') . ($query !== '' ? '?' . $query : '');
    }

    // -- Saving ---------------------------------------------------------------------------------------

    /**
     * Save changed context entries of sapm_frontend_rules: {"<context>": {"_mode": ..., "disabled_plugins": [...],
     * "enabled_plugins": [...]}}, null removes a context entry (not _global).
     *
     * @return array|WP_Error
     */
    public function save_rules() {
        $result = ALTOS_UI_Store::save_request(self::RULES_OPTION, [$this, 'sanitize_rules'], [
            'default' => $this->default_rules(),
            'keys' => array_merge(['_global'], array_keys($this->contexts())),
            'max_depth' => 1,
            'autoload' => false,
            'note' => 'Frontend rules',
        ]);
        if (is_array($result)) {
            $result['message'] = __('Frontend rules saved.', 'altos');
        }
        return $result;
    }

    /**
     * Save the switches of sapm_frontend_settings ({"enabled": true, ...}, only the changed ones).
     *
     * @return array|WP_Error
     */
    public function save_settings() {
        $result = ALTOS_UI_Store::save_request(self::SETTINGS_OPTION, [$this, 'sanitize_settings'], [
            'default' => self::default_settings(),
            'keys' => self::SETTING_KEYS,
            'max_depth' => 1,
            'autoload' => false,
            'note' => 'Frontend settings',
        ]);
        if (is_array($result)) {
            $result['message'] = __('Frontend settings saved.', 'altos');
        }
        return $result;
    }

    /**
     * Validate the sent context entries, then clean the whole value with SAPM_Admin::sanitize_rules_array() and
     * SAPM_Frontend::sanitize_rules(), the same steps as SAPM_Frontend::save_rules().
     *
     * @param mixed $merged  Stored value with the changes applied.
     * @param mixed $current Stored value.
     * @return array|WP_Error
     */
    public function sanitize_rules($merged, $current, array $changes) {
        $fe = $this->frontend();
        if (!$fe || !class_exists('SAPM_Admin')) {
            return self::invalid(__('The frontend optimizer is not available.', 'altos'), 500);
        }
        if ($changes === [] || array_keys($changes) === range(0, count($changes) - 1)) {
            return self::invalid(__('The request is not valid. Reload the page and try again.', 'altos'));
        }
        foreach ($changes as $ctx => $entry) {
            if ($entry === null) {
                if ($ctx === '_global') {
                    return self::invalid(__('The default rules cannot be removed.', 'altos'));
                }
                continue;
            }
            $error = self::check_entry($entry);
            if ($error !== '') {
                return self::invalid($error);
            }
        }

        $merged = is_array($merged) ? $merged : [];
        $clean = SAPM_Frontend::sanitize_rules(SAPM_Admin::sanitize_rules_array($merged));

        // A protected plugin always loads: refuse a new Block of it (a Block stored earlier is ignored by the loader).
        $newly_blocked = [];
        foreach (array_keys($changes) as $ctx) {
            $before = is_array($current) && isset($current[$ctx]['disabled_plugins']) ? (array) $current[$ctx]['disabled_plugins'] : [];
            $newly_blocked = array_merge($newly_blocked, array_diff((array) ($clean[$ctx]['disabled_plugins'] ?? []), $before));
        }
        if ($newly_blocked && method_exists('SAPM_Database', 'protected_block_error') && ($protected = SAPM_Database::protected_block_error($newly_blocked))) {
            return $protected;
        }

        // A new empty allow list would skip every plugin on that page type.
        $before = self::empty_allow_lists(is_array($current) ? $current : [], array_keys($this->contexts()));
        $after = self::empty_allow_lists($clean, array_keys($this->contexts()));
        $new = array_diff($after, $before);
        if ($new) {
            $labels = [];
            $contexts = $this->contexts();
            foreach ($new as $ctx) {
                $labels[] = $ctx === '_global' ? __('Default', 'altos') : ($contexts[$ctx]['label'] ?? $ctx);
            }
            /* translators: %s: list of page types */
            return self::invalid(sprintf(__('An allow list needs at least one plugin set to Enable: %s.', 'altos'), implode(', ', $labels)));
        }
        return $clean;
    }

    /**
     * Error text for an invalid context entry, '' when it is valid.
     *
     * @param mixed $entry
     */
    private static function check_entry($entry): string {
        $bad = __('The request is not valid. Reload the page and try again.', 'altos');
        if (!is_array($entry) || array_diff(array_keys($entry), self::ENTRY_KEYS)) {
            return $bad;
        }
        if (!isset($entry['_mode']) || !is_string($entry['_mode']) || !in_array($entry['_mode'], self::MODES, true)) {
            return __('Unknown filtering mode.', 'altos');
        }
        $lists = [];
        foreach (['disabled_plugins', 'enabled_plugins'] as $key) {
            $list = $entry[$key] ?? [];
            if (!is_array($list)) {
                return $bad;
            }
            foreach ($list as $plugin) {
                if (!is_string($plugin) || $plugin === '' || strpos($plugin, '..') !== false) {
                    return __('Invalid plugin in the rules.', 'altos');
                }
            }
            $lists[$key] = $list;
        }
        if (array_intersect($lists['disabled_plugins'], $lists['enabled_plugins'])) {
            return __('A plugin cannot be set to Enable and Block on the same page type.', 'altos');
        }
        return '';
    }

    /**
     * Contexts ('_global' for page types without an own entry) whose allow list loads no plugin.
     *
     * @return string[]
     */
    private static function empty_allow_lists(array $rules, array $contexts): array {
        $out = [];
        foreach (array_merge(['_global'], $contexts) as $ctx) {
            if ($ctx !== '_global' && !isset($rules[$ctx])) {
                continue;
            }
            if (self::mode_of($rules, $ctx) !== 'whitelist') {
                continue;
            }
            $global = isset($rules['_global']) && is_array($rules['_global']) ? (array) ($rules['_global']['enabled_plugins'] ?? []) : [];
            $own = $ctx !== '_global' && is_array($rules[$ctx]) ? (array) ($rules[$ctx]['enabled_plugins'] ?? []) : [];
            if (!array_merge($global, $own)) {
                $out[] = $ctx;
            }
        }
        return $out;
    }

    /**
     * Clean sapm_frontend_settings like SAPM_Frontend::save_settings(): known switches as booleans, url_patterns through
     * SAPM_Frontend::sanitize_url_patterns().
     *
     * @param mixed $merged Stored value with the changes applied.
     * @return array|WP_Error
     */
    public function sanitize_settings($merged, $current, array $changes) {
        $fe = $this->frontend();
        if (!$fe) {
            return self::invalid(__('The frontend optimizer is not available.', 'altos'), 500);
        }
        foreach ($changes as $value) {
            if (!is_bool($value)) {
                return self::invalid(__('The request is not valid. Reload the page and try again.', 'altos'));
            }
        }
        $merged = array_merge(self::default_settings(), is_array($merged) ? $merged : []);
        $patterns = is_array($merged['url_patterns']) ? $merged['url_patterns'] : [];
        return [
            'enabled' => !empty($merged['enabled']),
            'admin_bypass' => !empty($merged['admin_bypass']),
            'sampling_enabled' => !empty($merged['sampling_enabled']),
            'asset_audit' => !empty($merged['asset_audit']),
            'wc_protection' => !empty($merged['wc_protection']),
            'url_patterns' => $fe->sanitize_url_patterns($patterns),
        ];
    }

    private static function invalid(string $message, int $status = 400): WP_Error {
        return new WP_Error('invalid', $message, ['status' => $status]);
    }
}

ALTOS_UI_Page::register(new ALTOS_Page_Frontend());
