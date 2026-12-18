<?php
/**
 * ALTOS page: Rules / Assets. Scripts and styles each frontend page type loads (asset audit, option
 * sapm_frontend_asset_audit) and the rules per asset and page type (option sapm_frontend_asset_rules):
 * Default / Dequeue / Defer / Async for scripts, Default / Dequeue for styles. Saved through ALTOS_UI_Store,
 * applied on the frontend by SAPM_Frontend::optimize_assets() and add_script_attributes().
 *
 * Safeguards (SAPM_Asset_Guard): jQuery, core wp-* assets, WooCommerce assets on cart, checkout and account,
 * ALTOS assets, and assets other assets still need. The save refuses them; the frontend skips them anyway.
 *
 * @package ALTOS
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('SAPM_Frontend', false)) {
    require_once SAPM_PLUGIN_DIR . 'includes/class-sapm-frontend.php';
}
if (!class_exists('SAPM_Asset_Guard', false)) {
    require_once SAPM_PLUGIN_DIR . 'includes/class-sapm-asset-guard.php';
}

final class ALTOS_Page_Assets extends ALTOS_UI_Page {

    public const OPTION = 'sapm_frontend_asset_rules';
    public const AUDIT_OPTION = 'sapm_frontend_asset_audit';
    public const SETTINGS_OPTION = 'sapm_frontend_settings';
    public const SAVE = 'altos_assets_save';

    /** Order of the context groups of SAPM_Frontend::define_contexts(); unknown groups follow. */
    private const GROUP_ORDER = ['core', 'content', 'archive', 'woocommerce', 'special', 'other'];

    public function id(): string {
        return 'assets';
    }

    public function view(): string {
        return 'rules';
    }

    public function sections(): array {
        return ['assets' => __('Assets', 'altos')];
    }

    public function title(): string {
        return __('Assets', 'altos');
    }

    public function ajax_actions(): array {
        return [self::SAVE => [$this, 'save']];
    }

    private function frontend(): ?SAPM_Frontend {
        if (!class_exists('SAPM_Frontend') || !class_exists('SAPM_Core')) {
            return null;
        }
        return SAPM_Frontend::init(SAPM_Core::init());
    }

    /**
     * Page types (id => label, group), ordered by group and priority.
     *
     * @return array<string,array{label:string,group:string}>
     */
    private function contexts(): array {
        $fe = $this->frontend();
        $defs = $fe ? $fe->get_context_definitions() : [];
        $order = array_flip(self::GROUP_ORDER);
        $list = [];
        foreach ($defs as $id => $def) {
            $id = (string) $id;
            if (!preg_match('/^[a-z0-9_\-]{1,64}$/', $id) || $id === '_global' || !is_array($def)) {
                continue;
            }
            $list[$id] = [
                'label' => (string) ($def['label'] ?? $id),
                'group' => sanitize_key((string) ($def['group'] ?? 'other')) ?: 'other',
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

    private function rules_raw(): array {
        $rules = get_option(self::OPTION, []);
        return is_array($rules) ? $rules : [];
    }

    private function audit(): array {
        $audit = get_option(self::AUDIT_OPTION, []);
        return is_array($audit) ? $audit : [];
    }

    /**
     * Plugin folder => plugin name.
     */
    private static function plugin_names(): array {
        if (!function_exists('get_plugins') && defined('ABSPATH') && is_readable(ABSPATH . 'wp-admin/includes/plugin.php')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $names = [];
        foreach (function_exists('get_plugins') ? (array) get_plugins() : [] as $file => $info) {
            $dir = strpos((string) $file, '/') !== false ? strstr((string) $file, '/', true) : '';
            if ($dir !== '' && !isset($names[$dir])) {
                $names[$dir] = wp_strip_all_tags((string) ($info['Name'] ?? $dir));
            }
        }
        return $names;
    }

    /**
     * Source URL shortened to a path on this site (scheme and host of the own site removed).
     */
    private static function short_src(string $src): string {
        if ($src === '' || $src === '(inline)') {
            return '';
        }
        $home = function_exists('home_url') ? (string) home_url('/') : '';
        $host = $home !== '' ? (string) wp_parse_url($home, PHP_URL_HOST) : '';
        $src_host = (string) wp_parse_url($src, PHP_URL_HOST);
        if ($src_host === '' || ($host !== '' && strcasecmp($src_host, $host) === 0)) {
            $path = (string) wp_parse_url($src, PHP_URL_PATH);
            return $path !== '' ? $path : $src;
        }
        return $src;
    }

    /**
     * Every audited asset (and every handle the rules name) as one dictionary, key "s:<handle>" or "c:<handle>":
     * handle, type, source, short path, direct dependencies, universal protection and whether it is a WooCommerce
     * asset (protected on the WooCommerce critical pages). Per page type only the keys and their audit flags.
     *
     * @return array{assets:array,byContext:array}
     */
    public function catalog(array $audit, array $rules, array $contexts): array {
        $names = self::plugin_names();
        $assets = [];
        $by = [];
        $add = static function (string $type, string $handle, array $info) use (&$assets, $names): string {
            $key = ($type === 'script' ? 's:' : 'c:') . $handle;
            if (isset($assets[$key]) && $assets[$key]['known']) {
                return $key;
            }
            $src = isset($info['src']) && is_string($info['src']) ? $info['src'] : '';
            $plugin = isset($info['plugin']) && is_string($info['plugin']) ? $info['plugin'] : '';
            if ($plugin === '_theme') {
                $source = __('Theme', 'altos');
            } elseif ($plugin === '_core') {
                $source = __('WordPress', 'altos');
            } elseif ($plugin !== '') {
                $source = $names[$plugin] ?? $plugin;
            } else {
                $source = $src === '' || $src === '(inline)' ? __('Inline or alias', 'altos') : __('Other', 'altos');
            }
            $deps = [];
            foreach ((array) ($info['deps'] ?? []) as $dep) {
                $dep = SAPM_Asset_Guard::clean_handle($dep);
                if ($dep !== '') {
                    $deps[] = $dep;
                }
            }
            $real_src = $src === '(inline)' ? '' : $src;
            $assets[$key] = [
                'h' => $handle,
                't' => $type === 'script' ? 's' : 'c',
                'src' => self::short_src($src),
                'source' => $source,
                'deps' => $deps,
                'why' => SAPM_Asset_Guard::reason($type, $handle, $real_src, ''),
                'wc' => SAPM_Asset_Guard::is_wc($handle, $real_src),
                'known' => !empty($info),
            ];
            return $key;
        };

        foreach ($audit as $ctx => $row) {
            $ctx = (string) $ctx;
            if (!isset($contexts[$ctx]) || !is_array($row)) {
                continue;
            }
            $list = [];
            foreach (['scripts' => 'script', 'styles' => 'style'] as $kind => $type) {
                foreach ((array) ($row[$kind] ?? []) as $handle => $info) {
                    $handle = SAPM_Asset_Guard::clean_handle((string) $handle);
                    if ($handle === '') {
                        continue;
                    }
                    $info = is_array($info) ? $info : [];
                    $key = $add($type, $handle, $info);
                    // Old audit rows (before 2.0) have only enqueued handles and no flag.
                    $list[$key] = [
                        'q' => !array_key_exists('queued', $info) || !empty($info['queued']) ? 1 : 0,
                        'd' => !empty($info['dequeued']) ? 1 : 0,
                    ];
                }
            }
            $by[$ctx] = $list;
        }

        // Handles named by rules but not audited stay visible, so their rule can be reset.
        foreach ($rules as $ctx => $entry) {
            foreach (SAPM_Asset_Guard::LISTS as $list_key => $type) {
                foreach ((array) ($entry[$list_key] ?? []) as $handle) {
                    $key = ($type === 'script' ? 's:' : 'c:') . $handle;
                    if (!isset($assets[$key])) {
                        $add($type, (string) $handle, []);
                    }
                    if ($ctx !== '_global' && !isset($by[$ctx][$key])) {
                        $by[$ctx][$key] = ['q' => 1, 'd' => 0];
                    }
                }
            }
        }
        foreach ($assets as $key => $asset) {
            unset($assets[$key]['known']);
        }
        ksort($assets);
        return ['assets' => $assets, 'byContext' => $by];
    }

    // -- View model ---------------------------------------------------------------------------------

    public function data(string $section = ''): array {
        $fe = $this->frontend();
        if (!$fe) {
            return ['available' => false];
        }
        SAPM_Frontend::request_asset_audit();
        $contexts = $this->contexts();
        $rules = SAPM_Asset_Guard::sanitize_rules($this->rules_raw(), array_keys($contexts));
        $audit = $this->audit();
        $catalog = $this->catalog($audit, $rules, $contexts);
        $seen = $fe->get_asset_audit_seen();
        $settings = $fe->get_settings();
        $wc_installed = (string) get_option('woocommerce_db_version', '') !== '';

        $list = [];
        foreach ($contexts as $id => $def) {
            $has = isset($catalog['byContext'][$id]);
            if ($def['group'] === 'woocommerce' && !$wc_installed && !$has && !isset($rules[$id])) {
                continue;
            }
            $row = isset($audit[$id]) && is_array($audit[$id]) ? $audit[$id] : [];
            $list[] = [
                'id' => $id,
                'label' => $def['label'],
                'audited' => !empty($row),
                'checked' => max((int) ($seen[$id] ?? 0), (int) ($row['timestamp'] ?? 0)),
                'url' => isset($row['url']) && is_string($row['url']) ? self::short_src($row['url']) : '',
            ];
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only preselection of a page type.
        $initial = isset($_GET['context']) ? sanitize_key(wp_unslash($_GET['context'])) : '';
        if ($initial !== '_global' && !isset($contexts[$initial])) {
            $initial = '';
        }

        $save_settings = class_exists('ALTOS_Page_Frontend') ? ALTOS_Page_Frontend::SAVE_SETTINGS : '';
        $settings_default = class_exists('ALTOS_Page_Frontend') ? ALTOS_Page_Frontend::default_settings() : [];

        return [
            'available' => true,
            'rules' => (object) $rules,
            'contexts' => $list,
            'assets' => (object) $catalog['assets'],
            'byContext' => (object) array_map(static function ($l) { return (object) $l; }, $catalog['byContext']),
            'wcContexts' => SAPM_Asset_Guard::WC_CONTEXTS,
            'initialContext' => $initial,
            'auditOn' => !empty($settings['asset_audit']),
            'optimizerOn' => !empty($settings['enabled']),
            'interval' => (int) apply_filters('altos_asset_audit_interval', SAPM_Frontend::ASSET_AUDIT_INTERVAL),
            'now' => time(),
            'save' => self::SAVE,
            'saveSettings' => $save_settings,
            'text' => self::texts(),
            'versions' => [
                self::OPTION => ALTOS_UI_Store::version_of(self::OPTION, []),
                self::SETTINGS_OPTION => ALTOS_UI_Store::version_of(self::SETTINGS_OPTION, $settings_default),
            ],
        ];
    }

    private static function texts(): array {
        return [
            'default' => __('Default', 'altos'),
            'dequeue' => __('Dequeue', 'altos'),
            'defer' => __('Defer', 'altos'),
            'async' => __('Async', 'altos'),
            /* translators: %s: rule of all page types (Dequeue, Defer or Async) */
            'defaultFrom' => __('Default (%s)', 'altos'),
            'allTypes' => __('All page types', 'altos'),
            'script' => __('Script', 'altos'),
            'style' => __('Style', 'altos'),
            'protected' => __('Protected', 'altos'),
            'why_jquery' => __('jQuery', 'altos'),
            'why_core' => __('WordPress core', 'altos'),
            'why_altos' => __('ALTOS', 'altos'),
            'why_wc' => __('WooCommerce page', 'altos'),
            'why_filter' => __('protected by code', 'altos'),
            'dependency' => __('Dependency', 'altos'),
            /* translators: %s: list of asset handles */
            'neededBy' => __('Needed by %s', 'altos'),
            /* translators: %d: assets of the group with a rule on this page type */
            'groupRules' => __('%d with a rule', 'altos'),
            'other' => __('Other', 'altos'),
            /* translators: %s: list of asset handles */
            'needs' => __('Needs %s', 'altos'),
            /* translators: %s: list of asset handles */
            'kept' => __('Still loads: %s need it', 'altos'),
            'dequeuedNow' => __('Dequeued on the recorded visit', 'altos'),
            'notRecorded' => __('Not recorded on this page type yet', 'altos'),
            /* translators: %s: asset handle */
            'ruleFor' => __('Rule for %s', 'altos'),
            /* translators: %s: asset handle */
            'cascadeTitle' => __('Other assets need %s', 'altos'),
            /* translators: 1: rule (Dequeue or Defer), 2: list of asset handles */
            'cascadeText' => __('%2$s need it and would break. %1$s them as well?', 'altos'),
            /* translators: %s: rule (Dequeue or Defer) */
            'cascadeButton' => __('%s all', 'altos'),
            /* translators: 1: asset handle, 2: list of asset handles */
            'cascadeProtected' => __('%1$s cannot be changed: protected assets need it (%2$s).', 'altos'),
            /* translators: 1: asset handle, 2: list of asset handles */
            'asyncRefused' => __('%1$s cannot load async: %2$s need it, and async scripts run in any order.', 'altos'),
            /* translators: %d: number of assets */
            'scriptsCount' => __('%d scripts', 'altos'),
            /* translators: %d: number of assets */
            'stylesCount' => __('%d styles', 'altos'),
            /* translators: 1: time ago, 2: page path */
            'recorded' => __('Checked %1$s on %2$s', 'altos'),
            'justNow' => __('just now', 'altos'),
            /* translators: %d: minutes */
            'minutesAgo' => __('%d min ago', 'altos'),
            /* translators: %d: hours */
            'hoursAgo' => __('%d h ago', 'altos'),
            /* translators: %d: days */
            'daysAgo' => __('%d days ago', 'altos'),
            'noData' => __('No visit of this page type was recorded yet.', 'altos'),
            'noMatch' => __('No asset matches the filter.', 'altos'),
            'conflictTitle' => __('Changed somewhere else', 'altos'),
            'reload' => __('Reload page', 'altos'),
        ];
    }

    // -- Saving ---------------------------------------------------------------------------------------

    /**
     * Save changed entries of sapm_frontend_asset_rules: {"<context>|_global": {"dequeue_scripts": [...], ...}},
     * null removes an entry.
     *
     * @return array|WP_Error
     */
    public function save() {
        $result = ALTOS_UI_Store::save_request(self::OPTION, [$this, 'sanitize'], [
            'default' => [],
            'keys' => array_merge(['_global'], array_keys($this->contexts())),
            'max_depth' => 1,
            'autoload' => false,
            'note' => 'Asset rules',
        ]);
        if (is_array($result)) {
            $result['message'] = __('Asset rules saved.', 'altos');
        }
        return $result;
    }

    /**
     * Validate the sent entries, clean the whole value (SAPM_Asset_Guard::sanitize_rules()) and refuse protected
     * assets and new rules that would break assets which need them.
     *
     * @param mixed $merged  Stored value with the changes applied.
     * @param mixed $current Stored value.
     * @return array|WP_Error
     */
    public function sanitize($merged, $current, array $changes) {
        $bad = __('The request is not valid. Reload the page and try again.', 'altos');
        if ($changes === [] || array_keys($changes) === range(0, count($changes) - 1)) {
            return self::invalid($bad);
        }
        foreach ($changes as $entry) {
            if ($entry === null) {
                continue;
            }
            if (!is_array($entry) || array_diff(array_keys($entry), array_keys(SAPM_Asset_Guard::LISTS))) {
                return self::invalid($bad);
            }
            $scripts = [];
            foreach ($entry as $list => $handles) {
                if (!is_array($handles) || ($handles !== [] && array_keys($handles) !== range(0, count($handles) - 1))) {
                    return self::invalid($bad);
                }
                foreach ($handles as $handle) {
                    if (!is_string($handle) || SAPM_Asset_Guard::clean_handle($handle) !== $handle) {
                        return self::invalid(__('Invalid asset handle in the rules.', 'altos'));
                    }
                    if (SAPM_Asset_Guard::LISTS[$list] === 'script') {
                        if (isset($scripts[$handle])) {
                            /* translators: %s: asset handle */
                            return self::invalid(sprintf(__('%s can have only one rule per page type.', 'altos'), $handle));
                        }
                        $scripts[$handle] = true;
                    }
                }
            }
        }

        $contexts = $this->contexts();
        $clean = SAPM_Asset_Guard::sanitize_rules(is_array($merged) ? $merged : [], array_keys($contexts));
        $before = SAPM_Asset_Guard::sanitize_rules(is_array($current) ? $current : [], array_keys($contexts));
        $catalog = $this->catalog($this->audit(), $clean, $contexts);
        $error = self::check($clean, $before, array_keys(array_filter($changes, static function ($e) { return $e !== null; })), $catalog);
        return $error !== '' ? self::invalid($error) : $clean;
    }

    /**
     * Error text for the cleaned rules, '' when they are fine. Checks the changed entries: no protected asset, and
     * for every new Dequeue, Defer or Async the assets that need it on the recorded page types.
     *
     * @param string[] $changed Changed context keys (not removed ones).
     */
    public static function check(array $clean, array $before, array $changed, array $catalog): string {
        $assets = $catalog['assets'];
        $by = $catalog['byContext'];
        $graphs = ['script' => [], 'style' => []];
        foreach ($assets as $asset) {
            $graphs[$asset['t'] === 's' ? 'script' : 'style'][$asset['h']] = $asset['deps'];
        }
        $labels = [
            'jquery' => __('jQuery', 'altos'),
            'core' => __('WordPress core', 'altos'),
            'altos' => __('ALTOS', 'altos'),
            'wc' => __('WooCommerce page', 'altos'),
        ];

        foreach ($changed as $ctx) {
            $ctx = (string) $ctx;
            $entry = $clean[$ctx] ?? [];
            $old = $before[$ctx] ?? [];
            foreach (SAPM_Asset_Guard::LISTS as $list => $type) {
                foreach ((array) ($entry[$list] ?? []) as $handle) {
                    $key = ($type === 'script' ? 's:' : 'c:') . $handle;
                    $src = isset($assets[$key]) ? (string) $assets[$key]['src'] : '';
                    $reason = SAPM_Asset_Guard::reason($type, $handle, $src, $ctx === '_global' ? '' : $ctx);
                    if ($reason !== '') {
                        /* translators: 1: asset handle, 2: reason (jQuery, WordPress core, ALTOS or WooCommerce page) */
                        return sprintf(__('%1$s is protected (%2$s) and keeps loading as it is.', 'altos'), $handle, $labels[$reason] ?? $reason);
                    }
                    if (in_array($handle, (array) ($old[$list] ?? []), true)) {
                        continue;
                    }
                    $action = substr($list, 0, strpos($list, '_'));
                    $targets = $ctx === '_global' ? array_keys($by) : [$ctx];
                    foreach ($targets as $target) {
                        $eff = SAPM_Asset_Guard::effective($clean, $target);
                        $universe = [];
                        foreach (array_keys((array) ($by[$target] ?? [])) as $k) {
                            if (strpos((string) $k, $type === 'script' ? 's:' : 'c:') === 0) {
                                $universe[] = substr((string) $k, 2);
                            }
                        }
                        if (!in_array($handle, $universe, true)) {
                            continue;
                        }
                        $dequeued = $type === 'script' ? $eff['dequeue_scripts'] : $eff['dequeue_styles'];
                        $blocking = [];
                        foreach (SAPM_Asset_Guard::dependents($graphs[$type], $universe, $handle) as $user) {
                            if (in_array($user, $dequeued, true)) {
                                continue;
                            }
                            if ($action === 'defer' && in_array($user, $eff['defer_scripts'], true)) {
                                continue;
                            }
                            $blocking[] = $user;
                        }
                        if ($blocking) {
                            $names = implode(', ', array_slice($blocking, 0, 5));
                            if ($action === 'async') {
                                /* translators: 1: asset handle, 2: list of asset handles */
                                return sprintf(__('%1$s cannot load async: %2$s need it, and async scripts run in any order.', 'altos'), $handle, $names);
                            }
                            /* translators: 1: asset handle, 2: list of asset handles */
                            return sprintf(__('%1$s is needed by %2$s. Give them the same rule or keep %1$s.', 'altos'), $handle, $names);
                        }
                    }
                }
            }
        }
        return '';
    }

    private static function invalid(string $message, int $status = 400): WP_Error {
        return new WP_Error('invalid', $message, ['status' => $status]);
    }
}

ALTOS_UI_Page::register(new ALTOS_Page_Assets());
