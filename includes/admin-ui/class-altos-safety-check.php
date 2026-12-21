<?php
/**
 * Safety check (N5): read-only validation of the stored rules against the installed plugins, the dependency map,
 * the protected plugins and the menu snapshot. Writes nothing; one get_plugins() and a few option reads.
 *
 * collect() gathers the input, evaluate() is pure (testable without WordPress), run() does both.
 *
 * @package ALTOS
 */

if (!defined('ABSPATH')) {
    exit;
}

final class ALTOS_Safety_Check {

    /** Frontend page types where WooCommerce protection keeps WooCommerce loaded (SAPM_Frontend::WC_CRITICAL_CONTEXTS). */
    public const WC_CRITICAL_CONTEXTS = ['wc_shop', 'wc_product', 'wc_cart', 'wc_checkout', 'wc_account', 'wc_endpoint'];
    /** Page types that load every plugin while the protection is on (SAPM_Frontend::WC_FULL_LOAD_CONTEXTS). */
    public const WC_FULL_LOAD_CONTEXTS = ['wc_cart', 'wc_checkout', 'wc_account', 'wc_endpoint'];

    public const REQUEST_TYPES = ['ajax', 'rest', 'cron', 'cli'];

    private const STATES = ['enabled', 'disabled', 'defer'];

    private const SEVERITY_ORDER = ['danger' => 0, 'warn' => 1, 'info' => 2];

    /**
     * Run the check now.
     *
     * @return array{issues:array,counts:array,checked:int}
     */
    public static function run(): array {
        $issues = self::evaluate(self::collect());
        $counts = ['danger' => 0, 'warn' => 0, 'info' => 0];
        foreach ($issues as $issue) {
            $counts[$issue['severity']]++;
        }
        return ['issues' => $issues, 'counts' => $counts, 'checked' => time()];
    }

    /**
     * Input of evaluate() from the stored options and the plugin classes.
     */
    public static function collect(): array {
        if (!function_exists('get_plugins') && defined('ABSPATH') && is_readable(ABSPATH . 'wp-admin/includes/plugin.php')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $plugins = function_exists('get_plugins') ? (array) get_plugins() : [];
        $installed = [];
        $aliases = [];
        foreach ($plugins as $file => $info) {
            $file = (string) $file;
            $installed[$file] = (string) ($info['Name'] ?? $file);
            if (function_exists('sanitize_file_name')) {
                $aliases[sanitize_file_name($file)] = $file;
            }
        }

        $core = class_exists('SAPM_Core') ? SAPM_Core::init() : null;
        $admin_rules = $core && method_exists($core, 'get_rules')
            ? $core->get_rules()
            : get_option(defined('SAPM_OPTION_KEY') ? SAPM_OPTION_KEY : 'sapm_plugin_rules', []);
        $admin_rules = is_array($admin_rules) ? $admin_rules : [];

        $defs = [];
        if ($core && method_exists($core, 'get_screen_definitions')) {
            foreach ((array) $core->get_screen_definitions() as $def_id => $def) {
                $defs[(string) $def_id] = sanitize_key((string) ($def['group'] ?? ''));
            }
        }
        $key_def = [];
        foreach (array_keys($admin_rules) as $key) {
            $key = (string) $key;
            if ($key === '' || $key[0] === '_' || isset($defs[$key])) {
                continue;
            }
            $key_def[$key] = $core && method_exists($core, 'match_screen_definition') ? $core->match_screen_definition($key) : null;
        }

        $map = [];
        $deps = class_exists('SAPM_Dependencies') ? SAPM_Dependencies::init() : null;
        if ($deps && $deps->is_cascade_enabled()) {
            $map = (array) $deps->get_dependency_map();
        }
        $defer_unsafe = [];
        foreach ($admin_rules as $rules) {
            foreach (is_array($rules) ? $rules : [] as $plugin => $state) {
                if ($state === 'defer' && !isset($defer_unsafe[(string) $plugin]) && method_exists('SAPM_Dependencies', 'is_defer_unsafe')
                    && SAPM_Dependencies::is_defer_unsafe((string) $plugin)) {
                    $defer_unsafe[(string) $plugin] = true;
                }
            }
        }

        $fe_settings = get_option('sapm_frontend_settings', []);
        $fe_settings = is_array($fe_settings) ? $fe_settings : [];
        $contexts = [];
        if ($core && class_exists('SAPM_Frontend')) {
            foreach ((array) SAPM_Frontend::init($core)->get_context_definitions() as $ctx => $def) {
                $contexts[(string) $ctx] = (string) ($def['label'] ?? $ctx);
            }
        }

        $type_rules = get_option('sapm_request_type_rules', []);
        $fe_rules = get_option('sapm_frontend_rules', []);
        $conditions = get_option('sapm_conditional_rules', []);

        $snapshot = null;
        if ($core && class_exists('ALTOS_Menu_Snapshot')) {
            $snapshots = get_option(defined('SAPM_MENU_SNAPSHOT_OPTION') ? SAPM_MENU_SNAPSHOT_OPTION : 'sapm_menu_snapshots', []);
            $snapshot = ALTOS_Menu_Snapshot::status(is_array($snapshots) ? $snapshots : [], self::active_plugins($core), $plugins);
        }

        return [
            'installed' => $installed,
            'aliases' => $aliases,
            'admin_rules' => $admin_rules,
            'defs' => $defs,
            'key_def' => $key_def,
            'type_rules' => is_array($type_rules) ? $type_rules : [],
            'fe_rules' => is_array($fe_rules) ? $fe_rules : [],
            'fe_enabled' => !empty($fe_settings['enabled']),
            'wc_protection' => !array_key_exists('wc_protection', $fe_settings) || !empty($fe_settings['wc_protection']),
            'context_wins' => class_exists('SAPM_Frontend') && SAPM_Frontend::context_rule_wins(),
            'contexts' => $contexts,
            'conditions' => is_array($conditions) ? $conditions : [],
            'map' => $map,
            'defer_unsafe' => $defer_unsafe,
            'protected' => class_exists('SAPM_Database') ? SAPM_Database::get_protected_plugins() : [],
            'self' => class_exists('SAPM_Database') ? SAPM_Database::self_basename() : 'altos/altos.php',
            'snapshot' => $snapshot,
            'rest_namespaces' => self::rest_namespaces(),
            'active' => $core && method_exists($core, 'get_active_plugins_raw') ? self::active_plugins($core) : [],
        ];
    }

    /**
     * REST namespaces registered on this request (ALTOS screens load every plugin). Only for the check: building
     * the REST server registers every route once.
     *
     * @return string[]
     */
    private static function rest_namespaces(): array {
        if (!function_exists('rest_get_server') || !did_action('init')) {
            return [];
        }
        $server = rest_get_server();
        return is_object($server) && method_exists($server, 'get_namespaces') ? array_values(array_map('strval', (array) $server->get_namespaces())) : [];
    }

    /**
     * Active plugin a REST namespace most likely belongs to, by its first segment and the plugin folder
     * (contact-form-7/v1 to contact-form-7/..., wc/store to WooCommerce). '' when none or core.
     *
     * @param string[] $active
     */
    public static function namespace_plugin(string $namespace, array $active): string {
        $seg = strtolower((string) strtok(trim($namespace, '/'), '/'));
        if ($seg === '' || in_array($seg, ['wp', 'oembed', 'wp-site-health', 'wp-block-editor', 'wp-abilities'], true)) {
            return '';
        }
        if (in_array($seg, ['wc', 'wc-analytics', 'wc-admin', 'wc-telemetry'], true)) {
            $seg = 'woocommerce';
        }
        $best = '';
        foreach ($active as $file) {
            $dir = strtolower((string) strtok((string) $file, '/'));
            if ($dir === $seg) {
                return (string) $file;
            }
            if ($best === '' && strlen($seg) >= 4 && strlen($dir) >= 4 && (strpos($dir, $seg) === 0 || strpos($seg, $dir) === 0)) {
                $best = (string) $file;
            }
        }
        return $best;
    }

    /**
     * Active plugin files (site and network) in the form SAPM_Admin::capture_menu_snapshots() hashes them.
     *
     * @param SAPM_Core $core
     * @return string[]
     */
    public static function active_plugins($core): array {
        $active = (array) $core->get_active_plugins_raw();
        if (function_exists('is_multisite') && is_multisite()) {
            $active = array_merge($active, array_keys((array) get_site_option('active_sitewide_plugins', [])));
        }
        return array_values(array_unique(array_filter(array_map('sanitize_text_field', array_map('strval', $active)))));
    }

    /**
     * The checks. Every issue: code, severity (danger, warn, info), title, detail, url, link (text of the link).
     *
     * @param array $in See collect().
     * @return array[] Issues, most severe first.
     */
    public static function evaluate(array $in): array {
        $in = array_merge([
            'installed' => [], 'aliases' => [], 'admin_rules' => [], 'defs' => [], 'key_def' => [], 'type_rules' => [],
            'fe_rules' => [], 'fe_enabled' => false, 'wc_protection' => true, 'context_wins' => false, 'contexts' => [],
            'conditions' => [], 'map' => [], 'defer_unsafe' => [], 'protected' => [], 'self' => 'altos/altos.php', 'snapshot' => null, 'active' => [],
        ], $in);

        $issues = [];
        $missing = [];
        $protected_hits = [];
        $name = static function (string $file) use ($in): string {
            return (string) ($in['installed'][$file] ?? $file);
        };
        $is_installed = static function (string $file) use ($in): bool {
            return isset($in['installed'][$file]) || isset($in['aliases'][$file]);
        };
        $note_missing = static function (string $file, string $where, string $url) use (&$missing, $is_installed, $in): void {
            if ($file === '' || $file === '*' || $file === $in['self'] || $is_installed($file)) {
                return;
            }
            if (!isset($missing[$file])) {
                $missing[$file] = ['places' => [], 'url' => $url];
            }
            $missing[$file]['places'][$where] = true;
        };
        $note_protected = static function (string $file, string $where, string $url) use (&$protected_hits, $in): void {
            if ($file === '' || !isset($in['protected'][$file])) {
                return;
            }
            if (!isset($protected_hits[$file])) {
                $protected_hits[$file] = ['places' => [], 'url' => $url];
            }
            $protected_hits[$file]['places'][$where] = true;
        };

        // -- Admin rules -----------------------------------------------------------------------------
        $groups = array_flip(array_filter(array_values($in['defs'])));
        foreach ($in['admin_rules'] as $key => $rules) {
            $key = (string) $key;
            if (!is_array($rules) || !$rules) {
                continue;
            }
            $label = self::admin_label($key, $in);
            $url = self::admin_url($key);
            $known = $key === '_global_admin'
                || (strpos($key, '_group_') === 0 && (isset($groups[substr($key, 7)]) || isset($in['defs'][substr($key, 7)])))
                || isset($in['defs'][$key])
                || (isset($in['key_def'][$key]) && $in['key_def'][$key] !== null);
            if (!$known) {
                $issues[] = self::issue(
                    'unknown_screen',
                    'info',
                    /* translators: %s: rule key of an admin screen */
                    sprintf(__('Rules for an admin screen that is not in the list: %s', 'altos'), $key),
                    sprintf(
                        /* translators: %d: number of rules */
                        _n('%d rule is stored for it. It applies only when that screen opens, and Admin screens cannot show it. Reset all rules in Tools removes it, together with all other rules.', '%d rules are stored for it. They apply only when that screen opens, and Admin screens cannot show them. Reset all rules in Tools removes them, together with all other rules.', count($rules), 'altos'),
                        count($rules)
                    ),
                    self::app_url('rules'),
                    __('Open Admin screens', 'altos')
                );
            }
            foreach ($rules as $plugin => $state) {
                $plugin = (string) $plugin;
                if (!in_array($state, self::STATES, true)) {
                    continue;
                }
                $note_missing($plugin, $label, $url);
                if ($state !== 'enabled') {
                    $note_protected($plugin, $label, $url);
                }
                if ($state === 'defer' && isset($in['defer_unsafe'][$plugin]) && !isset($in['protected'][$plugin])) {
                    $issues[] = self::issue(
                        'defer_unsafe',
                        'warn',
                        /* translators: 1: plugin name, 2: admin screen */
                        sprintf(__('%1$s is set to Defer on %2$s, but other plugins need it', 'altos'), $name($plugin), $label),
                        __('Defer is ignored for plugins that others depend on, so it loads normally. Set it to Default or Block.', 'altos'),
                        $url,
                        __('Fix the rule', 'altos')
                    );
                }
            }
            // A child set to Enable while its parent is blocked here or on a wider scope: the cascade blocks it anyway.
            foreach ($rules as $child => $state) {
                $child = (string) $child;
                if ($state !== 'enabled') {
                    continue;
                }
                foreach ((array) ($in['map'][$child] ?? []) as $parent) {
                    $parent = (string) $parent;
                    if (isset($in['protected'][$parent])) {
                        continue;
                    }
                    $where = self::admin_parent_block($parent, $key, $in);
                    if ($where === null) {
                        continue;
                    }
                    if ($where === $key) {
                        $issues[] = self::issue(
                            'child_enabled_parent_blocked',
                            'warn',
                            /* translators: 1: plugin name, 2: admin screen, 3: parent plugin name */
                            sprintf(__('%1$s is set to Enable on %2$s, but %3$s is blocked there', 'altos'), $name($child), $label, $name($parent)),
                            /* translators: %s: parent plugin name */
                            sprintf(__('It needs %s, so the dependency cascade skips it too. Enable the parent or set the child to Default.', 'altos'), $name($parent)),
                            $url,
                            __('Fix the rule', 'altos')
                        );
                    } else {
                        $issues[] = self::issue(
                            'parent_blocked_children_enabled',
                            'warn',
                            /* translators: 1: parent plugin name, 2: scope (Global or a group), 3: plugin name, 4: admin screen */
                            sprintf(__('%1$s is blocked on %2$s, while %3$s is set to Enable on %4$s', 'altos'), $name($parent), self::admin_label($where, $in), $name($child), $label),
                            /* translators: %s: parent plugin name */
                            sprintf(__('The Enable has no effect: %s does not load there, so the cascade skips its add-on. Enable the parent on that screen as well.', 'altos'), $name($parent)),
                            $url,
                            __('Fix the rule', 'altos')
                        );
                    }
                }
            }
        }

        // -- Request types ---------------------------------------------------------------------------------
        $types_url = self::app_url('rules', 'request-types');
        foreach (self::REQUEST_TYPES as $type) {
            $rules = isset($in['type_rules'][$type]) && is_array($in['type_rules'][$type]) ? $in['type_rules'][$type] : [];
            $mode = (string) ($rules['_mode'] ?? 'passthrough');
            $type_label = self::type_label($type);
            if ($mode === 'blacklist') {
                foreach ((array) ($rules['disabled_plugins'] ?? []) as $plugin) {
                    $note_missing((string) $plugin, $type_label, $types_url);
                    $note_protected((string) $plugin, $type_label, $types_url);
                }
            } elseif ($mode === 'whitelist') {
                $allowed = array_values(array_diff(array_map('strval', (array) ($rules['default_plugins'] ?? [])), [$in['self']]));
                foreach ($allowed as $plugin) {
                    $note_missing($plugin, $type_label, $types_url);
                }
                $installed_allowed = array_filter($allowed, static function ($p) use ($is_installed) {
                    return $p === '*' || $is_installed($p);
                });
                if (!$installed_allowed) {
                    $issues[] = self::issue(
                        'empty_whitelist',
                        'danger',
                        /* translators: %s: request type, for example AJAX */
                        sprintf(__('The %s allow list loads no plugin', 'altos'), $type_label),
                        __('Only ALTOS and protected plugins load on these requests, apart from plugins added by action or namespace rules. Add the plugins they need or choose another mode.', 'altos'),
                        $types_url,
                        __('Edit request types', 'altos')
                    );
                }
            }
        }

        // Cron skipping form or mail plugins: their scheduled e-mails, integrations and queues fail (lost e-mails).
        $cron = isset($in['type_rules']['cron']) && is_array($in['type_rules']['cron']) ? $in['type_rules']['cron'] : [];
        $cron_mode = (string) ($cron['_mode'] ?? 'passthrough');
        $cron_skipped = [];
        $active_set = array_fill_keys(array_map('strval', (array) $in['active']), true);
        if ($cron_mode === 'blacklist') {
            $cron_skipped = array_map('strval', (array) ($cron['disabled_plugins'] ?? []));
        } elseif ($cron_mode === 'whitelist' && !in_array('*', (array) ($cron['default_plugins'] ?? []), true)) {
            $allowed = array_map('strval', (array) ($cron['default_plugins'] ?? []));
            // The core keeps the parents of allowed plugins (dependency map), so they are not skipped.
            foreach ($allowed as $child) {
                foreach ((array) ($in['map'][$child] ?? []) as $parent) {
                    $allowed[] = (string) $parent;
                }
            }
            $cron_skipped = array_diff(array_keys($active_set), $allowed);
        }
        $cron_hits = [];
        foreach ($cron_skipped as $plugin) {
            if ($plugin !== $in['self'] && !isset($in['protected'][$plugin]) && $is_installed($plugin)
                && ($active_set === [] || isset($active_set[$plugin]))
                && class_exists('SAPM_Database') && SAPM_Database::cron_critical_kind($plugin) !== '') {
                $cron_hits[$plugin] = $name($plugin);
            }
        }
        if ($cron_hits) {
            $issues[] = self::issue(
                'cron_mail_blocked',
                'danger',
                /* translators: %s: plugin names */
                sprintf(__('Cron skips %s', 'altos'), implode(', ', $cron_hits)),
                __('These plugins send form e-mails, run integrations or mail queues on cron. While cron skips them, these tasks fail and the e-mails are lost. Allow them on cron.', 'altos'),
                $types_url,
                __('Edit request types', 'altos')
            );
        }

        // Public REST routes of plugins the REST rules leave out (form submissions, consent, RUM, payment reports)
        // answer 404 for visitors too. Covered: allowed plugins, protected ones and namespace rules with detection on.
        $rest = isset($in['type_rules']['rest']) && is_array($in['type_rules']['rest']) ? $in['type_rules']['rest'] : [];
        $rest_mode = (string) ($rest['_mode'] ?? 'passthrough');
        if ($rest_mode === 'blacklist' || ($rest_mode === 'whitelist' && !in_array('*', (array) ($rest['default_plugins'] ?? []), true))) {
            $listed = array_map('strval', (array) ($rest[$rest_mode === 'blacklist' ? 'disabled_plugins' : 'default_plugins'] ?? []));
            $covered = [];
            foreach ($in['rest_namespaces'] ?? [] as $ns) {
                $plugin = self::namespace_plugin((string) $ns, $in['active'] ?: array_keys($in['installed']));
                if ($plugin === '' || $plugin === $in['self'] || in_array($plugin, $listed, true) === ($rest_mode === 'whitelist') || isset($in['protected'][$plugin])) {
                    continue;
                }
                if (strpos((string) $ns, 'wc/store') === 0 && $in['wc_protection']) {
                    $ns .= '/products'; // the other routes load every plugin, see SAPM_Core::is_rest_wc_checkout_route()
                }
                $rule = null;
                if (!empty($rest['_detect_by_namespace'])) {
                    foreach ((array) ($rest['known_namespaces'] ?? []) as $pattern => $plugins) {
                        $plugins = isset($plugins['enabled']) ? (array) $plugins['enabled'] : (array) $plugins;
                        if (in_array($plugin, array_map('strval', $plugins), true) && class_exists('SAPM_Core') && SAPM_Core::rest_pattern_matches((string) $pattern, (string) $ns, (string) $ns)) {
                            $rule = true;
                            break;
                        }
                    }
                }
                if ($rule === null) {
                    $covered[$plugin][] = (string) $ns;
                }
            }
            foreach ($covered as $plugin => $namespaces) {
                $issues[] = self::issue(
                    'rest_public_blocked',
                    'warn',
                    sprintf(
                        $rest_mode === 'blacklist'
                            /* translators: %s: plugin name */
                            ? __('The REST blacklist blocks the routes of %s', 'altos')
                            /* translators: %s: plugin name */
                            : __('The REST allow list leaves out the routes of %s', 'altos'),
                        $name($plugin)
                    ),
                    sprintf(
                        $rest_mode === 'blacklist'
                            /* translators: %s: REST namespaces */
                            ? __('Its REST routes (%s) answer 404 for everyone, also for services that report to the site, for example payment gateways. Remove the plugin from the blacklist or add a namespace rule for it.', 'altos')
                            /* translators: %s: REST namespaces */
                            : __('Its REST routes (%s) answer 404 for every visitor too, for example form submissions or consent and measurement calls. Add the plugin to the allow list or a namespace rule for it.', 'altos'),
                        implode(', ', array_unique($namespaces))
                    ),
                    $types_url,
                    __('Edit request types', 'altos')
                );
            }
        }

        // -- Frontend ------------------------------------------------------------------------------------
        $fe_url = self::app_url('rules', 'frontend');
        $global = isset($in['fe_rules']['_global']) && is_array($in['fe_rules']['_global']) ? $in['fe_rules']['_global'] : [];
        $global_mode = self::fe_mode((string) ($global['_mode'] ?? 'passthrough'));
        $fe_note = $in['fe_enabled'] ? '' : ' ' . __('Frontend filtering is off, so this applies once you turn it on.', 'altos');
        foreach ($in['fe_rules'] as $ctx => $entry) {
            $ctx = (string) $ctx;
            if (!is_array($entry)) {
                continue;
            }
            $ctx_label = $ctx === '_global' ? __('Default (all page types)', 'altos') : (string) ($in['contexts'][$ctx] ?? $ctx);
            foreach (['disabled_plugins', 'enabled_plugins'] as $list) {
                foreach ((array) ($entry[$list] ?? []) as $plugin) {
                    $note_missing((string) $plugin, $ctx_label, $fe_url);
                    if ($list === 'disabled_plugins') {
                        $note_protected((string) $plugin, $ctx_label, $fe_url);
                    }
                }
            }
            $own = $ctx === '_global' ? [] : $entry;
            $mode = $ctx === '_global' ? $global_mode : self::fe_mode((string) ($entry['_mode'] ?? $global_mode));
            $lists = self::fe_lists($global, $own, $in['context_wins']);
            $full_load = $in['wc_protection'] && in_array($ctx, self::WC_FULL_LOAD_CONTEXTS, true);
            if (!$full_load && $mode === 'whitelist' && !array_filter($lists['enabled'], static function ($p) use ($is_installed) {
                return $p === '*' || $is_installed((string) $p);
            })) {
                $issues[] = self::issue(
                    'empty_whitelist',
                    $in['fe_enabled'] ? 'danger' : 'warn',
                    /* translators: %s: page type */
                    sprintf(__('The allow list of %s loads no plugin', 'altos'), $ctx_label),
                    __('Only ALTOS and protected plugins load on these pages. Set the plugins they need to Enable or choose another mode.', 'altos') . $fe_note,
                    $fe_url,
                    __('Edit frontend rules', 'altos')
                );
            }
            foreach ((array) ($entry['enabled_plugins'] ?? []) as $child) {
                $child = (string) $child;
                foreach ((array) ($in['map'][$child] ?? []) as $parent) {
                    $parent = (string) $parent;
                    if (isset($in['protected'][$parent]) || self::fe_wc_guarded($parent, $ctx, $in)
                        || !self::fe_skips($parent, $mode, $lists, $in['context_wins'])) {
                        continue;
                    }
                    $issues[] = self::issue(
                        'child_enabled_parent_blocked',
                        'warn',
                        /* translators: 1: plugin name, 2: page type, 3: parent plugin name */
                        sprintf(__('%1$s is set to Enable on %2$s, but %3$s is skipped there', 'altos'), $name($child), $ctx_label, $name($parent)),
                        /* translators: %s: parent plugin name */
                        sprintf(__('It needs %s, so the dependency cascade skips it too. Enable the parent on this page type as well.', 'altos'), $name($parent)) . $fe_note,
                        $fe_url,
                        __('Fix the rule', 'altos')
                    );
                }
            }
        }

        // WooCommerce skipped on shop pages while the WooCommerce protection is off.
        if (!$in['wc_protection']) {
            $wc = array_values(array_filter(array_map('strval', array_keys($in['installed'])), [__CLASS__, 'is_woocommerce_plugin']));
            $skipped = [];
            $pages = [];
            foreach (self::WC_CRITICAL_CONTEXTS as $ctx) {
                $entry = isset($in['fe_rules'][$ctx]) && is_array($in['fe_rules'][$ctx]) ? $in['fe_rules'][$ctx] : [];
                $mode = self::fe_mode((string) ($entry['_mode'] ?? $global_mode));
                $lists = self::fe_lists($global, $entry, $in['context_wins']);
                foreach ($wc as $plugin) {
                    if (!isset($in['protected'][$plugin]) && self::fe_skips($plugin, $mode, $lists, $in['context_wins'])) {
                        $skipped[$plugin] = $name($plugin);
                        $pages[$ctx] = (string) ($in['contexts'][$ctx] ?? $ctx);
                    }
                }
            }
            if ($skipped) {
                $issues[] = self::issue(
                    'wc_critical_blocked',
                    $in['fe_enabled'] ? 'danger' : 'warn',
                    /* translators: %s: list of page types, for example Cart */
                    sprintf(__('WooCommerce is skipped on shop pages while the WooCommerce protection is off: %s', 'altos'), self::places(array_values($pages))),
                    /* translators: %s: list of plugin names */
                    sprintf(__('Skipped there: %s. Cart, checkout and account pages can break. Turn the protection back on or allow these plugins.', 'altos'), implode(', ', $skipped)) . $fe_note,
                    $fe_url,
                    __('Open frontend settings', 'altos')
                );
            }
        }

        // -- Conditions ----------------------------------------------------------------------------------
        $cond_url = self::app_url('rules', 'conditions');
        foreach ($in['conditions'] as $rule) {
            if (!is_array($rule) || !isset($rule['plugin']) || !is_string($rule['plugin'])) {
                continue;
            }
            $note_missing($rule['plugin'], __('Conditions', 'altos'), $cond_url);
            if (!empty($rule['enabled'])) {
                $note_protected($rule['plugin'], __('Conditions', 'altos'), $cond_url);
            }
        }

        foreach ($missing as $file => $hit) {
            $places = array_keys($hit['places']);
            $issues[] = self::issue(
                'missing_plugin',
                'info',
                /* translators: %s: plugin file */
                sprintf(__('Rules for a plugin that is not installed: %s', 'altos'), $file),
                /* translators: %s: list of places */
                sprintf(__('Stored in: %s. They do nothing until the plugin is installed again; remove them to keep the rules tidy.', 'altos'), self::places($places)),
                $hit['url'],
                __('Review the rules', 'altos')
            );
        }
        foreach ($protected_hits as $file => $hit) {
            $issues[] = self::issue(
                'protected_blocked',
                'info',
                /* translators: %s: plugin name */
                sprintf(__('%s is protected, but rules block or defer it', 'altos'), $name($file)),
                /* translators: %s: list of places */
                sprintf(__('Stored in: %s. Protected plugins always load, so these rules are ignored. Remove them or remove the protection.', 'altos'), self::places(array_keys($hit['places']))),
                $hit['url'],
                __('Review the rules', 'altos')
            );
        }

        // -- Menu snapshot -------------------------------------------------------------------------------
        $snap = is_array($in['snapshot']) ? $in['snapshot'] : null;
        if ($snap && ($snap['state'] ?? 'ok') !== 'ok') {
            $issues[] = self::issue(
                'menu_snapshot',
                'warn',
                ($snap['state'] ?? '') === 'missing' ? __('No admin menu snapshot is stored', 'altos') : __('The admin menu snapshot is out of date', 'altos'),
                __('Skipped plugins may lose their admin menu items until the snapshot is captured again.', 'altos'),
                self::app_url('tools') . '#altos-deps-guards',
                __('Rebuild snapshot', 'altos')
            );
        }

        usort($issues, static function ($a, $b) {
            return self::SEVERITY_ORDER[$a['severity']] <=> self::SEVERITY_ORDER[$b['severity']];
        });
        return $issues;
    }

    // -- Helpers -------------------------------------------------------------------------------------------

    private static function issue(string $code, string $severity, string $title, string $detail, string $url, string $link): array {
        return compact('code', 'severity', 'title', 'detail', 'url', 'link');
    }

    private static function places(array $places): string {
        $shown = array_slice($places, 0, 4);
        $text = implode(', ', $shown);
        if (count($places) > 4) {
            /* translators: %d: number of further places */
            $text .= ' ' . sprintf(__('and %d more', 'altos'), count($places) - 4);
        }
        return $text;
    }

    private static function app_url(string $view, string $section = ''): string {
        return class_exists('ALTOS_Admin_App') ? ALTOS_Admin_App::url($view, $section) : '';
    }

    private static function admin_url(string $key): string {
        if (class_exists('ALTOS_Page_Admin_Screens', false)) {
            return ALTOS_Page_Admin_Screens::target_url($key);
        }
        $url = self::app_url('rules');
        return $key === '_global_admin' || $url === '' ? $url : add_query_arg(['screen' => $key], $url);
    }

    private static function admin_label(string $key, array $in): string {
        if ($key === '_global_admin') {
            return __('Global (all admin screens)', 'altos');
        }
        if (strpos($key, '_group_') === 0) {
            /* translators: %s: screen group */
            return sprintf(__('the %s group', 'altos'), ucwords(str_replace(['_', '-'], ' ', substr($key, 7))));
        }
        return $key;
    }

    /**
     * Scope key where $parent is blocked for screen key $key (the key itself, its group or Global), or null.
     */
    private static function admin_parent_block(string $parent, string $key, array $in): ?string {
        $chain = [$key];
        $def = isset($in['defs'][$key]) ? $key : ($in['key_def'][$key] ?? null);
        if ($key !== '_global_admin' && strpos($key, '_group_') !== 0 && $def !== null && ($in['defs'][$def] ?? '') !== '') {
            $chain[] = '_group_' . $in['defs'][$def];
        }
        if ($key !== '_global_admin') {
            $chain[] = '_global_admin';
        }
        foreach (array_unique($chain) as $scope) {
            $rules = isset($in['admin_rules'][$scope]) && is_array($in['admin_rules'][$scope]) ? $in['admin_rules'][$scope] : [];
            $state = $rules[$parent] ?? null;
            if (in_array($state, self::STATES, true)) {
                return $state === 'disabled' ? $scope : null;
            }
        }
        return null;
    }

    private static function type_label(string $type): string {
        $labels = ['ajax' => 'AJAX', 'rest' => 'REST API', 'cron' => 'WP-Cron', 'cli' => 'WP-CLI'];
        return $labels[$type] ?? $type;
    }

    private static function fe_mode(string $mode): string {
        return in_array($mode, ['passthrough', 'blacklist', 'whitelist'], true) ? $mode : 'passthrough';
    }

    /**
     * SAPM_Frontend::resolve_rule_lists() when available, else the same rules.
     */
    private static function fe_lists(array $global, array $own, bool $wins): array {
        if (class_exists('SAPM_Frontend') && method_exists('SAPM_Frontend', 'resolve_rule_lists')) {
            return SAPM_Frontend::resolve_rule_lists($global, $own, $wins);
        }
        return [
            'disabled' => array_values(array_unique(array_merge((array) ($global['disabled_plugins'] ?? []), (array) ($own['disabled_plugins'] ?? [])))),
            'enabled' => array_values(array_unique(array_merge((array) ($global['enabled_plugins'] ?? []), (array) ($own['enabled_plugins'] ?? [])))),
        ];
    }

    private static function fe_skips(string $plugin, string $mode, array $lists, bool $wins): bool {
        if (class_exists('SAPM_Frontend') && method_exists('SAPM_Frontend', 'rule_skips')) {
            return SAPM_Frontend::rule_skips($plugin, $mode, (array) $lists['disabled'], (array) $lists['enabled'], $wins);
        }
        if ($mode === 'blacklist') {
            return in_array($plugin, (array) $lists['disabled'], true);
        }
        if ($mode !== 'whitelist') {
            return false;
        }
        if ($wins && in_array($plugin, (array) $lists['disabled'], true)) {
            return true;
        }
        return !in_array('*', (array) $lists['enabled'], true) && !in_array($plugin, (array) $lists['enabled'], true);
    }

    /** Plugin kept on a shop page by the WooCommerce protection. */
    private static function fe_wc_guarded(string $plugin, string $ctx, array $in): bool {
        return $in['wc_protection'] && (in_array($ctx, self::WC_FULL_LOAD_CONTEXTS, true)
            || (in_array($ctx, self::WC_CRITICAL_CONTEXTS, true) && self::is_woocommerce_plugin($plugin)));
    }

    /**
     * WooCommerce or an extension, by folder (the test of SAPM_Frontend::is_woocommerce_plugin()).
     */
    public static function is_woocommerce_plugin(string $plugin): bool {
        return (bool) preg_match('/^(woocommerce|woocommerce-.+|wc-.+|woo-.+|.+-woocommerce)$/', strtolower(dirname($plugin)));
    }
}
