<?php
/**
 * Export and import of ALTOS rules and settings as a versioned JSON file (Tools > Maintenance, Suggestions
 * "Export for production" and the WP-CLI command wp altos rules).
 *
 * File: {"format": "altos-rules", "schema": 1, "exported": "...", "plugin_version": "...", "scope": "full" or
 * "applied", "merge": bool, "groups": [...], "data": {option: value}, "plugins": {file: name}}.
 * Secret options (safe mode keys) and administrator logins never go into a file: the admin login list is not an
 * exported option and the accounts of conditions are removed (such a condition is imported switched off).
 *
 * Import runs in two steps with the same code: plan() validates the file with the sanitizers of the pages,
 * matches plugins by file or slug and builds the list of changes (the preview); apply() builds the plan again,
 * refuses it when it differs from the previewed one (hash), backs up the current settings into
 * sapm_backup_import and writes every changed option through ALTOS_UI_Store (version check, lock, change log
 * source "import").
 *
 * @package ALTOS
 */

if (!defined('ABSPATH')) {
    exit;
}

final class ALTOS_Transfer {

    public const FORMAT = 'altos-rules';

    /** Schema of the file. A newer schema is refused, an older one is read by the same code. */
    public const SCHEMA = 1;

    /** Largest accepted file. */
    public const MAX_BYTES = 2097152;

    /** Backup of the settings taken before the last import (same shape as the SAPM_Migrations backups). */
    public const BACKUP_OPTION = 'sapm_backup_import';

    /** Marker for an option that did not exist when the backup was taken (SAPM_Migrations::MISSING). */
    public const MISSING = '__sapm_missing__';

    /** Groups of the file and the options of each group. */
    public const GROUPS = [
        'admin' => ['sapm_plugin_rules'],
        'frontend' => ['sapm_frontend_rules'],
        'request_types' => ['sapm_request_type_rules'],
        'conditions' => ['sapm_conditional_rules'],
        'assets' => ['sapm_frontend_asset_rules'],
        'settings' => [
            'sapm_mode',
            'sapm_admin_filtering',
            'sapm_frontend_settings',
            'sapm_update_optimizer_config',
            'sapm_logic_fixes',
            'sapm_protected_plugins',
            'altos_ui_features',
        ],
    ];

    /** Groups checked by default in the export card ("Protected plugins & settings" is opt-in). */
    public const DEFAULT_GROUPS = ['admin', 'frontend', 'request_types', 'conditions', 'assets'];

    /** Locks of the network rules in a network file (scope network); not an option of a site, a site import ignores it. */
    public const NETWORK_LOCKS = 'altos_network_enforced';

    /** Options that never leave the server, whatever a group says. */
    public const SECRET_OPTIONS = ['sapm_frontend_safe_key', 'sapm_admin_safe_key', 'altos_access_key', 'sapm_frontend_admin_logins', 'altos_admin_emergency'];

    private const REQUEST_TYPES = ['ajax', 'rest', 'cron', 'cli', 'frontend'];

    /** @var array<string,string>|null Installed plugins (file => name) of this request */
    private static $installed = null;

    // -- Labels -----------------------------------------------------------------

    public static function group_labels(): array {
        return [
            'admin' => __('Admin screen rules', 'altos'),
            'frontend' => __('Frontend rules', 'altos'),
            'request_types' => __('Request types', 'altos'),
            'conditions' => __('Conditions', 'altos'),
            'assets' => __('Frontend asset rules', 'altos'),
            'settings' => __('Protected plugins & settings', 'altos'),
        ];
    }

    private static function state_label(string $state): string {
        $labels = [
            'enabled' => __('Enable', 'altos'),
            'disabled' => __('Block', 'altos'),
            'defer' => __('Defer', 'altos'),
            '' => __('Default', 'altos'),
        ];
        return $labels[$state] ?? $state;
    }

    private static function mode_label(string $mode): string {
        $labels = [
            'passthrough' => __('Load all', 'altos'),
            'blacklist' => __('Blacklist', 'altos'),
            'whitelist' => __('Whitelist', 'altos'),
        ];
        return $labels[$mode] ?? $mode;
    }

    // -- Defaults ---------------------------------------------------------------

    /**
     * Value of an option when it does not exist (also the base of its version).
     *
     * @return mixed
     */
    public static function default_of(string $option) {
        switch ($option) {
            case 'sapm_mode':
                return 'manual';
            case 'sapm_admin_filtering':
                return '1';
            case 'altos_ui_features':
                return class_exists('ALTOS_UI_Features') ? ALTOS_UI_Features::DEFAULTS : [];
            case 'sapm_frontend_rules':
                return class_exists('SAPM_Frontend')
                    ? SAPM_Frontend::get_default_rules()
                    : ['_global' => ['_mode' => 'passthrough', 'disabled_plugins' => [], 'enabled_plugins' => []]];
            default:
                return [];
        }
    }

    /**
     * What this site uses while the option is not stored. An export writes it, or the target site would keep its own
     * value.
     *
     * @return mixed|WP_Error
     */
    private static function effective_default(string $option) {
        switch ($option) {
            case 'sapm_logic_fixes':
                return ['admin' => false, 'frontend' => false];
            case 'sapm_frontend_settings':
                return self::import_frontend_settings([]);
            case 'sapm_update_optimizer_config':
                return class_exists('SAPM_Update_Optimizer') ? SAPM_Update_Optimizer::default_config() : [];
        }
        return self::default_of($option);
    }

    /** @return bool|null autoload passed to update_option, the same as the page that saves the option */
    private static function autoload_of(string $option): ?bool {
        switch ($option) {
            case 'sapm_conditional_rules':
            case 'sapm_protected_plugins':
            case 'sapm_admin_filtering':
                return true;
            case 'sapm_mode':
            case 'sapm_frontend_rules':
            case 'sapm_frontend_settings':
            case 'sapm_frontend_asset_rules':
                return false;
            default:
                return null;
        }
    }

    /** @return string[] Every option a file can hold. */
    public static function all_options(): array {
        $out = [];
        foreach (self::GROUPS as $options) {
            $out = array_merge($out, $options);
        }
        return $out;
    }

    private static function group_of(string $option): string {
        foreach (self::GROUPS as $group => $options) {
            if (in_array($option, $options, true)) {
                return $group;
            }
        }
        return '';
    }

    /**
     * May this option go into a file or be written from one? Known options only, never a secret one.
     */
    public static function option_allowed(string $option): bool {
        if (in_array($option, self::SECRET_OPTIONS, true) || self::group_of($option) === '') {
            return false;
        }
        return !class_exists('ALTOS_UI_Store') || ALTOS_UI_Store::option_allowed($option);
    }

    /**
     * Clean list of group ids (unknown ids dropped, order of GROUPS).
     *
     * @param mixed $groups
     * @return string[]
     */
    public static function clean_groups($groups): array {
        $groups = is_array($groups) ? array_map('strval', array_filter($groups, 'is_scalar')) : [];
        return array_values(array_intersect(array_keys(self::GROUPS), $groups));
    }

    // -- Plugins ----------------------------------------------------------------

    /** @return array<string,string> Installed plugins, file => name. */
    public static function installed_plugins(): array {
        if (self::$installed !== null) {
            return self::$installed;
        }
        if (!function_exists('get_plugins') && defined('ABSPATH') && is_readable(ABSPATH . 'wp-admin/includes/plugin.php')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $out = [];
        if (function_exists('get_plugins')) {
            foreach ((array) get_plugins() as $file => $data) {
                $name = isset($data['Name']) ? trim(wp_strip_all_tags((string) $data['Name'])) : '';
                $out[(string) $file] = $name !== '' ? $name : (string) $file;
            }
        }
        return self::$installed = $out;
    }

    /** Forget the per-request plugin list (tests, or after plugins changed). */
    public static function forget(): void {
        self::$installed = null;
    }

    public static function self_plugin(): string {
        if (defined('SAPM_PLUGIN_FILE') && function_exists('plugin_basename')) {
            return (string) plugin_basename(SAPM_PLUGIN_FILE);
        }
        return 'altos/altos.php';
    }

    /** Folder of a plugin file, or the file name without .php for a single-file plugin. */
    public static function slug(string $plugin): string {
        $plugin = str_replace('\\', '/', $plugin);
        $slash = strpos($plugin, '/');
        if ($slash !== false) {
            return strtolower(substr($plugin, 0, $slash));
        }
        return strtolower(preg_replace('/\.php$/i', '', $plugin));
    }

    // -- Export -----------------------------------------------------------------

    /**
     * Full export of the chosen groups.
     *
     * @param string[] $groups Group ids.
     * @return array{json:string,filename:string,counts:array}|WP_Error
     */
    public static function export(array $groups) {
        $groups = self::clean_groups($groups);
        if (!$groups) {
            return self::error('no_groups', __('Choose at least one part to export.', 'altos'), 400);
        }
        $data = [];
        foreach ($groups as $group) {
            foreach (self::GROUPS[$group] as $option) {
                if (!self::option_allowed($option)) {
                    continue;
                }
                $value = get_option($option, null);
                if ($value === null || $value === false) {
                    $value = self::effective_default($option);
                }
                if (!is_wp_error($value)) {
                    $data[$option] = self::export_value($option, $value);
                }
            }
        }
        return self::build_file('full', false, $groups, $data);
    }

    /**
     * Export of the rules applied from suggestions, merged into the rules of the target site on import.
     *
     * @param array $items Suggestions of ALTOS_Page_Suggestions::suggestions().
     * @return array{json:string,filename:string,counts:array}|WP_Error
     */
    public static function export_applied(array $items) {
        $screens = [];
        $types = [];
        foreach ($items as $item) {
            if (!is_array($item) || ($item['status'] ?? '') !== 'applied') {
                continue;
            }
            $plugin = (string) ($item['plugin'] ?? '');
            if ($plugin === '') {
                continue;
            }
            if (($item['kind'] ?? '') === 'screen') {
                $state = (string) ($item['stored'] ?? '');
                if (!in_array($state, ['disabled', 'defer'], true)) {
                    continue;
                }
                // storedKey: the screen, or its group when the suggestion was applied to the whole group.
                $screens[(string) ($item['storedKey'] ?? $item['ruleKey'])][$plugin] = $state;
            } elseif (($item['kind'] ?? '') === 'type') {
                $type = (string) ($item['where'] ?? '');
                if (in_array($type, self::REQUEST_TYPES, true)) {
                    $types[$type]['disabled_plugins'][] = $plugin;
                }
            }
        }
        if (!$screens && !$types) {
            return self::error('nothing_applied', __('No suggestions are applied yet, so there is nothing to export.', 'altos'), 400);
        }
        $data = [];
        $groups = [];
        if ($screens) {
            $data['sapm_plugin_rules'] = $screens;
            $groups[] = 'admin';
        }
        if ($types) {
            foreach ($types as $type => $rules) {
                $types[$type]['disabled_plugins'] = array_values(array_unique($rules['disabled_plugins']));
            }
            $data['sapm_request_type_rules'] = $types;
            $groups[] = 'request_types';
        }
        return self::build_file('applied', true, $groups, $data);
    }

    /**
     * Export of the network rules of a multisite: an altos-rules file with the group admin (scope network) and, when
     * some rules are locked, the locks under NETWORK_LOCKS. Imported on a site it becomes the admin screen rules of
     * that site (the locks are ignored there); imported in Network Admin, the network rules and locks again.
     *
     * @param array $rules Network rules (format of sapm_plugin_rules).
     * @param array $locks Locks of the network rules (target => plugin => true).
     * @return array{json:string,filename:string,counts:array}|WP_Error
     */
    public static function export_network(array $rules, array $locks = []) {
        if (!$rules) {
            return self::error('nothing_to_export', __('There are no network rules to export yet.', 'altos'), 400);
        }
        $data = ['sapm_plugin_rules' => $rules];
        if ($locks) {
            $data[self::NETWORK_LOCKS] = $locks;
        }
        return self::build_file('network', false, ['admin'], $data);
    }

    /**
     * Network rules from an altos-rules file: its admin screen rules (of a network or a site export), cleaned like a
     * site import, replacing the network rules.
     *
     * @param array $file Result of parse().
     * @param bool  $drop Skip rules of plugins that are not installed in the network.
     * @return array{rules:array,unknown:array,remapped:array,warnings:array}|WP_Error
     */
    public static function network_rules_from(array $file, bool $drop = true) {
        if (!in_array('admin', (array) $file['groups'], true) || !isset($file['data']['sapm_plugin_rules']) || !is_array($file['data']['sapm_plugin_rules'])) {
            return self::error('no_admin_rules', __('The file has no admin screen rules.', 'altos'), 400);
        }
        $ctx = [
            'network' => true,
            'drop' => $drop,
            'merge' => false,
            'names' => is_array($file['plugins'] ?? null) ? $file['plugins'] : [],
            'unknown' => [],
            'remapped' => [],
            'warnings' => [],
        ];
        $rules = self::import_admin_rules($file['data']['sapm_plugin_rules'], [], $ctx);
        if (is_wp_error($rules)) {
            return $rules;
        }
        // Locks of a network file, on the plugin file the rule resolved to; only where that rule was imported.
        $locks = [];
        $raw = $file['data'][self::NETWORK_LOCKS] ?? null;
        if (($file['scope'] ?? '') === 'network' && is_array($raw)) {
            $lock_ctx = ['drop' => true, 'unknown' => [], 'remapped' => [], 'names' => $ctx['names']];
            foreach ($raw as $key => $plugins) {
                foreach (is_array($plugins) ? $plugins : [] as $plugin => $on) {
                    $resolved = !empty($on) ? self::resolve((string) $plugin, $lock_ctx) : null;
                    if ($resolved !== null && isset($rules[(string) $key][$resolved])) {
                        $locks[(string) $key][$resolved] = true;
                    }
                }
            }
        }
        return [
            'rules' => $rules,
            'locks' => $locks,
            'unknown' => $ctx['unknown'],
            'remapped' => $ctx['remapped'],
            'warnings' => array_values(array_unique($ctx['warnings'])),
        ];
    }

    /**
     * Value of an option as it goes into the file: accounts of conditions removed, request type lists of this
     * site (known actions and namespaces come from the defaults of the target) left out.
     *
     * @param mixed $value
     * @return mixed
     */
    private static function export_value(string $option, $value) {
        if ($option === 'sapm_conditional_rules' && is_array($value)) {
            $out = [];
            foreach ($value as $rule) {
                if (!is_array($rule)) {
                    continue;
                }
                if (!empty($rule['users'])) {
                    $rule['users_removed'] = true;
                }
                $rule['users'] = [];
                $out[] = $rule;
            }
            return $out;
        }
        if ($option === 'sapm_request_type_rules' && is_array($value)) {
            foreach ($value as $type => $rules) {
                if (is_array($rules)) {
                    unset($value[$type]['known_actions'], $value[$type]['known_namespaces']);
                }
            }
        }
        return $value;
    }

    /**
     * @return array{json:string,filename:string,counts:array}|WP_Error
     */
    private static function build_file(string $scope, bool $merge, array $groups, array $data) {
        $names = self::installed_plugins();
        $plugins = [];
        foreach ($data as $option => $value) {
            foreach (self::plugins_in($option, $value) as $plugin) {
                if (isset($names[$plugin])) {
                    $plugins[$plugin] = $names[$plugin];
                }
            }
        }
        ksort($plugins);
        $file = [
            'format' => self::FORMAT,
            'schema' => self::SCHEMA,
            'exported' => gmdate('Y-m-d\TH:i:s\Z'),
            'plugin_version' => defined('SAPM_VERSION') ? (string) SAPM_VERSION : '',
            'scope' => $scope,
            'merge' => $merge,
            'groups' => array_values($groups),
            'data' => $data,
            'plugins' => $plugins,
        ];
        $json = function_exists('wp_json_encode')
            ? wp_json_encode($file, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            : json_encode($file, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- fallback only when wp_json_encode() is not loaded.
        if (!is_string($json) || $json === '') {
            return self::error('export_failed', __('The export could not be created. Try again.', 'altos'), 500);
        }
        // Last guard: no stored secret may appear anywhere in the file.
        foreach (self::SECRET_OPTIONS as $secret) {
            $value = get_option($secret, '');
            if (is_string($value) && strlen($value) >= 8 && strpos($json, $value) !== false) {
                return self::error('export_failed', __('The export could not be created. Try again.', 'altos'), 500);
            }
        }
        $counts = [];
        foreach ($groups as $group) {
            $counts[$group] = self::count_group($group, $data);
        }
        return [
            'json' => $json,
            'filename' => ['applied' => 'altos-rules-production.json', 'network' => 'altos-network-rules.json'][$scope] ?? 'altos-rules.json',
            'counts' => $counts,
        ];
    }

    /**
     * Plugin files named in an option value.
     *
     * @param mixed $value
     * @return string[]
     */
    private static function plugins_in(string $option, $value): array {
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        switch ($option) {
            case 'sapm_plugin_rules':
                foreach ($value as $entries) {
                    if (is_array($entries)) {
                        $out = array_merge($out, array_map('strval', array_keys($entries)));
                    }
                }
                break;
            case 'sapm_frontend_rules':
            case 'sapm_request_type_rules':
                foreach ($value as $rules) {
                    if (!is_array($rules)) {
                        continue;
                    }
                    foreach (['disabled_plugins', 'enabled_plugins', 'default_plugins'] as $list) {
                        if (isset($rules[$list]) && is_array($rules[$list])) {
                            $out = array_merge($out, array_map('strval', array_filter($rules[$list], 'is_scalar')));
                        }
                    }
                }
                break;
            case 'sapm_conditional_rules':
                foreach ($value as $rule) {
                    if (is_array($rule) && isset($rule['plugin']) && is_scalar($rule['plugin'])) {
                        $out[] = (string) $rule['plugin'];
                    }
                }
                break;
            case 'sapm_protected_plugins':
                $out = array_map('strval', array_filter($value, 'is_scalar'));
                break;
        }
        return array_values(array_unique($out));
    }

    /**
     * Number shown next to a group: screens with rules, page types with rules, request types that filter,
     * conditions, page types with asset rules. 0 for settings.
     */
    public static function count_group(string $group, ?array $data = null): int {
        $read = static function (string $option) use ($data) {
            if ($data !== null) {
                return $data[$option] ?? null;
            }
            return get_option($option, null);
        };
        switch ($group) {
            case 'admin':
                $rules = $read('sapm_plugin_rules');
                return is_array($rules) ? count(array_filter($rules, static function ($entries) {
                    return is_array($entries) && $entries;
                })) : 0;
            case 'frontend':
                $rules = $read('sapm_frontend_rules');
                if (!is_array($rules)) {
                    return 0;
                }
                $n = 0;
                foreach ($rules as $ctx => $entry) {
                    if (is_array($entry) && (($entry['_mode'] ?? 'passthrough') !== 'passthrough' || !empty($entry['disabled_plugins']) || !empty($entry['enabled_plugins']))) {
                        $n++;
                    }
                }
                return $n;
            case 'request_types':
                $rules = $read('sapm_request_type_rules');
                if (!is_array($rules)) {
                    return 0;
                }
                $n = 0;
                foreach ($rules as $entry) {
                    if (is_array($entry) && (($entry['_mode'] ?? 'passthrough') !== 'passthrough' || !empty($entry['disabled_plugins']))) {
                        $n++;
                    }
                }
                return $n;
            case 'conditions':
                $rules = $read('sapm_conditional_rules');
                return is_array($rules) ? count($rules) : 0;
            case 'assets':
                $rules = $read('sapm_frontend_asset_rules');
                return is_array($rules) ? count(array_filter($rules, static function ($entry) {
                    return is_array($entry) && array_filter($entry);
                })) : 0;
        }
        return 0;
    }

    // -- Import: parse ------------------------------------------------------------

    /**
     * Read a file and check its envelope.
     *
     * @return array|WP_Error The decoded file.
     */
    public static function parse(string $json) {
        if ($json === '') {
            return self::error('empty_file', __('The file is empty.', 'altos'), 400);
        }
        if (strlen($json) > self::MAX_BYTES) {
            return self::error('file_too_large', __('The file is too large for an ALTOS rules file.', 'altos'), 413);
        }
        if (strncmp($json, "\xEF\xBB\xBF", 3) === 0) {
            $json = substr($json, 3);
        }
        $file = json_decode($json, true, 64);
        if (!is_array($file)) {
            return self::error('invalid_json', __('This is not a valid JSON file.', 'altos'), 400);
        }
        if (($file['format'] ?? '') !== self::FORMAT || !isset($file['schema']) || !is_int($file['schema'])) {
            return self::error('not_altos', __('This is not an ALTOS rules file.', 'altos'), 400);
        }
        if ($file['schema'] > self::SCHEMA) {
            return self::error('newer_schema', __('This file was exported by a newer version of ALTOS. Update ALTOS on this site first.', 'altos'), 400);
        }
        if ($file['schema'] < 1) {
            return self::error('not_altos', __('This is not an ALTOS rules file.', 'altos'), 400);
        }
        if (!isset($file['data']) || !is_array($file['data'])) {
            return self::error('not_altos', __('This is not an ALTOS rules file.', 'altos'), 400);
        }
        $file['groups'] = isset($file['groups']) ? self::clean_groups($file['groups']) : [];
        $file['merge'] = !empty($file['merge']);
        $file['plugins'] = isset($file['plugins']) && is_array($file['plugins']) ? $file['plugins'] : [];
        return $file;
    }

    // -- Import: plan -------------------------------------------------------------

    /**
     * Validate a parsed file against this site and build the list of changes.
     *
     * @param array         $file    Result of parse().
     * @param bool          $drop    Skip rules of plugins that are not installed here (else keep them).
     * @param string[]|null $groups  Only these groups of the file (null = every group of the file).
     * @return array|WP_Error {options: {option: {group, target, version, changes}}, groups, count, unknown,
     *                        remapped, warnings, ignored, hash, merge, scope}
     */
    public static function plan(array $file, bool $drop = true, ?array $groups = null) {
        $file_groups = $file['groups'];
        $wanted = $groups === null ? $file_groups : array_values(array_intersect($file_groups, self::clean_groups($groups)));

        $ctx = [
            'drop' => $drop,
            'merge' => !empty($file['merge']),
            'names' => is_array($file['plugins'] ?? null) ? $file['plugins'] : [],
            'unknown' => [],
            'remapped' => [],
            'warnings' => [],
        ];

        $options = [];
        $ignored = [];
        $protected = in_array('settings', $wanted, true) && is_array($file['data']['sapm_protected_plugins'] ?? null)
            ? self::resolve_list($file['data']['sapm_protected_plugins'], $ctx)
            : null;
        foreach ($file['data'] as $option => $raw) {
            $option = (string) $option;
            $group = self::group_of($option);
            if ($group === '' || !self::option_allowed($option)) {
                $ignored[] = $option;
                continue;
            }
            if (!in_array($group, $file_groups, true) || !in_array($group, $wanted, true)) {
                continue;
            }
            $current = get_option($option, self::default_of($option));
            // The rules of the file apply together with its list of protected plugins.
            $target = SAPM_Database::with_protected($protected, static function () use ($option, $raw, $current, &$ctx) {
                return self::import_value($option, $raw, $current, $ctx);
            });
            if (is_wp_error($target)) {
                $ctx['warnings'][] = $target->get_error_message();
                continue;
            }
            $changes = self::diff($option, get_option($option, self::effective_default($option)), $target);
            $options[$option] = [
                'group' => $group,
                'target' => $target,
                'version' => class_exists('ALTOS_UI_Store') ? ALTOS_UI_Store::version($current) : md5(serialize($current)), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- hash input only, never unserialized.
                'changes' => $changes,
            ];
        }

        $count = 0;
        $summary = [];
        foreach ($wanted as $group) {
            $summary[$group] = ['count' => 0, 'options' => []];
        }
        foreach ($options as $option => $entry) {
            $summary[$entry['group']]['count'] += count($entry['changes']);
            $summary[$entry['group']]['options'][] = $option;
            $count += count($entry['changes']);
        }

        $hash_input = [];
        foreach ($options as $option => $entry) {
            $hash_input[$option] = [$entry['version'], $entry['target']];
        }
        ksort($hash_input);

        return [
            'scope' => (string) ($file['scope'] ?? 'full') === 'applied' ? 'applied' : 'full',
            'merge' => $ctx['merge'],
            'drop' => $drop,
            'file_groups' => $file_groups,
            'groups' => $summary,
            'options' => $options,
            'count' => $count,
            'unknown' => $ctx['unknown'],
            'remapped' => $ctx['remapped'],
            'warnings' => array_values(array_unique($ctx['warnings'])),
            'ignored' => $ignored,
            'hash' => md5(serialize([$hash_input, $drop, $wanted])), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- hash input only, never unserialized.
        ];
    }

    /**
     * Plugin file of this site for a plugin file of the file: the same file, else the only installed plugin with
     * the same slug, else null (not installed). Records remapped and unknown plugins in $ctx.
     */
    private static function resolve(string $plugin, array &$ctx): ?string {
        $installed = self::installed_plugins();
        if (isset($installed[$plugin])) {
            return $plugin;
        }
        $slug = self::slug($plugin);
        $found = [];
        foreach (array_keys($installed) as $file) {
            if (self::slug($file) === $slug) {
                $found[] = $file;
            }
        }
        if (count($found) === 1) {
            $ctx['remapped'][$plugin] = $found[0];
            return $found[0];
        }
        $name = isset($ctx['names'][$plugin]) && is_scalar($ctx['names'][$plugin]) ? sanitize_text_field((string) $ctx['names'][$plugin]) : '';
        $ctx['unknown'][$plugin] = $name !== '' ? $name : $plugin;
        return $ctx['drop'] ? null : $plugin;
    }

    /**
     * Plugin list through resolve() (unknown plugins dropped or kept).
     *
     * @param mixed $list
     * @return string[]
     */
    private static function resolve_list($list, array &$ctx): array {
        $out = [];
        foreach (is_array($list) ? $list : [] as $plugin) {
            if (!is_string($plugin) || $plugin === '') {
                continue;
            }
            $file = self::resolve($plugin, $ctx);
            if ($file !== null) {
                $out[] = $file;
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * Clean value of one option from the file, with the sanitizers the pages use.
     *
     * @param mixed $raw
     * @param mixed $current
     * @return mixed|WP_Error
     */
    private static function import_value(string $option, $raw, $current, array &$ctx) {
        $labels = self::group_labels();
        /* translators: %s: part of the rules file, for example Frontend rules */
        $unreadable = sprintf(__('%s could not be read from the file and were skipped.', 'altos'), $labels[self::group_of($option)] ?? $option);

        switch ($option) {
            case 'sapm_plugin_rules':
                return is_array($raw) ? self::import_admin_rules($raw, $current, $ctx) : self::error('invalid', $unreadable);
            case 'sapm_frontend_rules':
                return is_array($raw) ? self::import_frontend_rules($raw, $ctx) : self::error('invalid', $unreadable);
            case 'sapm_request_type_rules':
                return is_array($raw) ? self::import_type_rules($raw, $current, $ctx) : self::error('invalid', $unreadable);
            case 'sapm_conditional_rules':
                return is_array($raw) ? self::import_conditions($raw, $ctx) : self::error('invalid', $unreadable);
            case 'sapm_frontend_asset_rules':
                if (!is_array($raw) || !class_exists('SAPM_Asset_Guard')) {
                    return self::error('invalid', $unreadable);
                }
                return SAPM_Asset_Guard::sanitize_rules($raw);
            case 'sapm_mode':
                return in_array($raw, ['manual', 'auto'], true) ? $raw : self::error('invalid', __('The automatic mode setting in the file is not valid and was skipped.', 'altos'));
            case 'sapm_admin_filtering':
                return in_array($raw, ['0', '1'], true) ? $raw : self::error('invalid', $unreadable);
            case 'altos_ui_features':
                if (!is_array($raw) || !class_exists('ALTOS_UI_Features')) {
                    return self::error('invalid', $unreadable);
                }
                return ALTOS_UI_Features::sanitize(array_merge(is_array($current) ? $current : [], $raw));
            case 'sapm_frontend_settings':
                return is_array($raw) ? self::import_frontend_settings($raw) : self::error('invalid', $unreadable);
            case 'sapm_update_optimizer_config':
                if (!is_array($raw) || !class_exists('SAPM_Admin')) {
                    return self::error('invalid', $unreadable);
                }
                $defaults = [];
                if (class_exists('SAPM_Update_Optimizer')) {
                    $defaults = SAPM_Update_Optimizer::default_config();
                    $raw = SAPM_Update_Optimizer::migrate_saved_config($raw); // a file of an older version
                }
                return array_merge($defaults, is_array($current) ? $current : [], SAPM_Admin::sanitize_update_optimizer_config($raw));
            case 'sapm_logic_fixes':
                if (!is_array($raw)) {
                    return self::error('invalid', $unreadable);
                }
                $areas = class_exists('SAPM_Logic_Fixes') ? SAPM_Logic_Fixes::AREAS : ['admin', 'frontend'];
                $out = [];
                foreach ($areas as $area) {
                    $out[$area] = array_key_exists($area, $raw) ? !empty($raw[$area]) : !empty(is_array($current) ? ($current[$area] ?? false) : false);
                }
                return $out;
            case 'sapm_protected_plugins':
                if (!is_array($raw) || !class_exists('SAPM_Frontend')) {
                    return self::error('invalid', $unreadable);
                }
                return SAPM_Frontend::sanitize_plugin_basename_list(self::resolve_list($raw, $ctx));
        }
        return self::error('invalid', $unreadable);
    }

    /**
     * Admin screen rules: screen keys through sanitize_key(), each entry through
     * SAPM_Admin::sanitize_rule_entry() (state enabled, disabled or defer, Defer only where SAPM_Core::can_defer()
     * allows it). A merge file adds its entries to the stored rules.
     *
     * @param mixed $current
     * @return array|WP_Error
     */
    private static function import_admin_rules(array $raw, $current, array &$ctx) {
        if (!class_exists('SAPM_Admin') || !class_exists('SAPM_Core')) {
            return self::error('unavailable', __('Admin screen rules cannot be imported right now.', 'altos'));
        }
        $core = SAPM_Core::init();
        $self = self::self_plugin();
        $raw = SAPM_Admin::sanitize_rules_array($raw);
        $out = $ctx['merge'] && is_array($current) ? $current : [];
        foreach ($raw as $screen => $entries) {
            $screen = (string) $screen;
            if ($screen === '' || sanitize_key($screen) !== $screen || !is_array($entries)) {
                /* translators: %s: admin screen key from the file */
                $ctx['warnings'][] = sprintf(__('The admin screen "%s" in the file is not valid and was skipped.', 'altos'), $screen);
                continue;
            }
            foreach ($entries as $plugin => $state) {
                $file = self::resolve((string) $plugin, $ctx);
                if ($file === null || $file === $self) {
                    continue;
                }
                if ($state === 'disabled' && !self::without_protected([$file], $ctx)) {
                    continue;
                }
                $entry = SAPM_Admin::sanitize_rule_entry($file, $state, $core);
                if ($entry['plugin'] === '' || $entry['state'] === 'default') {
                    if ($state === 'defer' && $entry['plugin'] !== '') {
                        /* translators: %s: plugin file */
                        $ctx['warnings'][] = sprintf(__('%s cannot be deferred on this site (other plugins depend on it), its Defer rules were skipped.', 'altos'), $entry['plugin']);
                    }
                    continue;
                }
                $out[$screen][$entry['plugin']] = $entry['state'];
            }
        }
        if (empty($ctx['network'])) {
            $out = self::keep_locked($out, is_array($current) ? $current : [], $core, $ctx);
        }
        foreach ($out as $screen => $entries) {
            if (!is_array($entries) || !$entries) {
                unset($out[$screen]);
            }
        }
        return $out;
    }

    /**
     * Plugins of a Block list without the protected ones of this site (they always load), each named in a warning.
     *
     * @param string[] $plugins
     * @return string[]
     */
    private static function without_protected(array $plugins, array &$ctx): array {
        $out = [];
        foreach ($plugins as $plugin) {
            if (method_exists('SAPM_Database', 'is_protected_plugin') && SAPM_Database::is_protected_plugin((string) $plugin)) {
                /* translators: %s: plugin file */
                $ctx['warnings'][] = sprintf(__('%s is protected on this site and always loads, its Block rules were skipped.', 'altos'), $plugin);
                continue;
            }
            $out[] = $plugin;
        }
        return $out;
    }

    /**
     * Site import on a multisite (F9): a rule the network locked on a target keeps its stored value, the file
     * cannot set, change or remove it there. Counted in a warning of the preview.
     */
    private static function keep_locked(array $out, array $current, SAPM_Core $core, array &$ctx): array {
        $kept = 0;
        $pairs = [];
        foreach ([$current, $out] as $rules) {
            foreach ($rules as $key => $entries) {
                foreach (is_array($entries) ? $entries : [] as $plugin => $state) {
                    $pairs[(string) $key . "\n" . (string) $plugin] = [(string) $key, (string) $plugin];
                }
            }
        }
        foreach ($pairs as [$key, $plugin]) {
            $was = is_array($current[$key] ?? null) ? ($current[$key][$plugin] ?? null) : null;
            $now = is_array($out[$key] ?? null) ? ($out[$key][$plugin] ?? null) : null;
            if ($was === $now || $core->get_enforced_rule_for_target($plugin, $key) === null) {
                continue;
            }
            if ($was === null) {
                unset($out[$key][$plugin]);
            } else {
                $out[$key][$plugin] = $was;
            }
            $kept++;
        }
        if ($kept) {
            $ctx['warnings'][] = sprintf(
                /* translators: %d: number of rules */
                _n('%d admin screen rule is set by the network administrator, it was left as it is.', '%d admin screen rules are set by the network administrator, they were left as they are.', $kept, 'altos'),
                $kept
            );
        }
        return $out;
    }

    /**
     * Frontend rules: SAPM_Frontend::sanitize_rules(SAPM_Admin::sanitize_rules_array()), the same steps as the
     * Frontend page. A page type set to Enable and Block for the same plugin is skipped, and an allow list that
     * would load no plugin refuses the whole part.
     *
     * @return array|WP_Error
     */
    private static function import_frontend_rules(array $raw, array &$ctx) {
        if (!class_exists('SAPM_Admin') || !class_exists('SAPM_Frontend')) {
            return self::error('unavailable', __('Frontend rules cannot be imported right now.', 'altos'));
        }
        $input = [];
        foreach ($raw as $context => $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $entry['disabled_plugins'] = self::without_protected(self::resolve_list($entry['disabled_plugins'] ?? [], $ctx), $ctx);
            $entry['enabled_plugins'] = self::resolve_list($entry['enabled_plugins'] ?? [], $ctx);
            if (array_intersect($entry['disabled_plugins'], $entry['enabled_plugins'])) {
                /* translators: %s: page type key */
                $ctx['warnings'][] = sprintf(__('The page type "%s" sets a plugin to Enable and Block at once and was skipped.', 'altos'), (string) $context);
                continue;
            }
            $input[(string) $context] = $entry;
        }
        $clean = SAPM_Frontend::sanitize_rules(SAPM_Admin::sanitize_rules_array($input));
        if (!isset($clean['_global'])) {
            $clean = array_merge(SAPM_Frontend::get_default_rules(), $clean);
        }
        $global = (array) ($clean['_global']['enabled_plugins'] ?? []);
        foreach ($clean as $context => $entry) {
            if (($entry['_mode'] ?? '') === 'whitelist' && !array_merge($global, $context === '_global' ? [] : (array) ($entry['enabled_plugins'] ?? []))) {
                return self::error('empty_allow_list', __('The frontend rules in the file have an allow list that would load no plugin on this site, so they were skipped.', 'altos'));
            }
        }
        return $clean;
    }

    /**
     * Request type rules: SAPM_Admin::sanitize_request_type_rules() with the defaults of this site. A merge file
     * adds its blocked plugins with SAPM_Admin::apply_request_type_block() (never into a whitelist). A whitelist
     * that would load nothing but ALTOS refuses the whole part. The stored exceptions (known_actions,
     * known_namespaces) are kept, the file never carries them.
     *
     * @param mixed $current
     * @return array|WP_Error
     */
    private static function import_type_rules(array $raw, $current, array &$ctx) {
        if (!class_exists('SAPM_Admin') || !class_exists('SAPM_Core')) {
            return self::error('unavailable', __('Request type rules cannot be imported right now.', 'altos'));
        }
        $defaults = SAPM_Core::init()->get_default_request_type_rules();
        if ($ctx['merge']) {
            $rules = is_array($current) ? $current : [];
            foreach ($raw as $type => $entry) {
                if (!in_array($type, self::REQUEST_TYPES, true) || !is_array($entry)) {
                    continue;
                }
                foreach (self::without_protected(self::resolve_list($entry['disabled_plugins'] ?? [], $ctx), $ctx) as $plugin) {
                    if (SAPM_Admin::apply_request_type_block($rules, (string) $type, $plugin) === null) {
                        $mode = (string) ($rules[$type]['_mode'] ?? 'passthrough');
                        if ($mode === 'whitelist') {
                            /* translators: 1: plugin file, 2: request type */
                            $ctx['warnings'][] = sprintf(__('%1$s was not blocked for %2$s: this site uses a whitelist there.', 'altos'), $plugin, strtoupper((string) $type));
                        }
                    }
                }
            }
            return SAPM_Admin::keep_stored_known(SAPM_Admin::sanitize_request_type_rules($rules, $defaults), $current);
        }

        $input = [];
        foreach ($raw as $type => $entry) {
            if (!is_array($entry)) {
                continue;
            }
            foreach (['disabled_plugins', 'default_plugins'] as $list) {
                if (isset($entry[$list])) {
                    $entry[$list] = self::resolve_list($entry[$list], $ctx);
                }
            }
            if (isset($entry['disabled_plugins'])) {
                $entry['disabled_plugins'] = self::without_protected($entry['disabled_plugins'], $ctx);
            }
            $input[(string) $type] = $entry;
        }
        // The file has no exceptions (known_actions, known_namespaces): the ones of this site stay.
        $clean = SAPM_Admin::keep_stored_known(SAPM_Admin::sanitize_request_type_rules($input, $defaults), $current);
        $self = self::self_plugin();
        foreach ($clean as $type => $entry) {
            if (($entry['_mode'] ?? '') === 'whitelist' && !array_diff((array) ($entry['default_plugins'] ?? []), [$self])) {
                /* translators: %s: request type, for example AJAX */
                return self::error('empty_whitelist', sprintf(__('The %s whitelist in the file would load no plugin on this site, so the request type rules were skipped.', 'altos'), strtoupper((string) $type)));
            }
        }
        return $clean;
    }

    /**
     * Conditions: SAPM_Core::sanitize_conditional_rules() per rule. A rule the sanitizer would change (unknown
     * scope, device or a role this site does not have would widen it) is skipped. A rule exported without its
     * administrator accounts is imported switched off.
     *
     * @return array|WP_Error
     */
    private static function import_conditions(array $raw, array &$ctx) {
        if (!class_exists('SAPM_Core')) {
            return self::error('unavailable', __('Conditions cannot be imported right now.', 'altos'));
        }
        $self = self::self_plugin();
        $out = [];
        $off = 0;
        foreach ($raw as $rule) {
            if (!is_array($rule) || !isset($rule['plugin']) || !is_string($rule['plugin'])) {
                continue;
            }
            $file = self::resolve($rule['plugin'], $ctx);
            if ($file === null || $file === $self) {
                continue;
            }
            $rule['plugin'] = $file;
            $clean = SAPM_Core::sanitize_conditional_rules([$rule]);
            if (count($clean) !== 1) {
                continue;
            }
            $clean = $clean[0];
            $changed = false;
            foreach (['scope' => 'both', 'device' => 'any', 'role' => 'any'] as $field => $default) {
                $value = array_key_exists($field, $rule) ? $rule[$field] : $default;
                if (!is_string($value) || $value !== $clean[$field]) {
                    $changed = true;
                }
            }
            if ($changed) {
                /* translators: %s: plugin file */
                $ctx['warnings'][] = sprintf(__('A condition for %s uses a value this site does not have (for example a role) and was skipped.', 'altos'), $file);
                continue;
            }
            if (!empty($rule['users_removed']) && $clean['users'] === []) {
                if ($clean['enabled']) {
                    $off++;
                }
                $clean['enabled'] = false;
            }
            $out[] = $clean;
        }
        if ($off > 0) {
            $ctx['warnings'][] = sprintf(
                /* translators: %d: number of conditions */
                _n(
                    '%d condition was limited to specific administrator accounts. Accounts are never exported, so it is imported switched off. Choose the accounts on the Conditions page.',
                    '%d conditions were limited to specific administrator accounts. Accounts are never exported, so they are imported switched off. Choose the accounts on the Conditions page.',
                    $off,
                    'altos'
                ),
                $off
            );
        }
        return $out;
    }

    /**
     * Frontend settings like the Frontend page: known switches as booleans (a missing switch takes the default),
     * URL patterns through SAPM_Frontend::sanitize_url_patterns().
     *
     * @return array|WP_Error
     */
    private static function import_frontend_settings(array $raw) {
        if (!class_exists('SAPM_Frontend') || !class_exists('SAPM_Core')) {
            return self::error('unavailable', __('Frontend settings cannot be imported right now.', 'altos'));
        }
        $defaults = [
            'enabled' => false,
            'admin_bypass' => true,
            'sampling_enabled' => false,
            'asset_audit' => false,
            'wc_protection' => true,
        ];
        $out = [];
        foreach ($defaults as $key => $default) {
            $out[$key] = array_key_exists($key, $raw) ? !empty($raw[$key]) : $default;
        }
        $patterns = isset($raw['url_patterns']) && is_array($raw['url_patterns']) ? $raw['url_patterns'] : [];
        $out['url_patterns'] = $patterns ? SAPM_Frontend::init(SAPM_Core::init())->sanitize_url_patterns($patterns) : [];
        return $out;
    }

    // -- Import: diff -------------------------------------------------------------

    /**
     * Readable changes between the stored and the imported value.
     *
     * @param mixed $current
     * @param mixed $target
     * @return string[]
     */
    public static function diff(string $option, $current, $target): array {
        // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- fallback array equality, key order does not matter.
        $same = class_exists('ALTOS_UI_Store') ? ALTOS_UI_Store::version($current) === ALTOS_UI_Store::version($target) : $current == $target;
        if ($same) {
            return [];
        }
        $names = self::installed_plugins();
        $name = static function (string $plugin) use ($names): string {
            return $names[$plugin] ?? $plugin;
        };
        $current = is_array($current) || !is_array($target) ? $current : [];
        $out = [];

        switch ($option) {
            case 'sapm_plugin_rules':
                $screens = array_unique(array_merge(array_keys((array) $current), array_keys((array) $target)));
                sort($screens);
                foreach ($screens as $screen) {
                    $old = isset($current[$screen]) && is_array($current[$screen]) ? $current[$screen] : [];
                    $new = isset($target[$screen]) && is_array($target[$screen]) ? $target[$screen] : [];
                    $plugins = array_unique(array_merge(array_keys($old), array_keys($new)));
                    sort($plugins);
                    foreach ($plugins as $plugin) {
                        $a = (string) ($old[$plugin] ?? '');
                        $b = (string) ($new[$plugin] ?? '');
                        if ($a !== $b) {
                            /* translators: 1: admin screen, 2: plugin name, 3: old state, 4: new state */
                            $out[] = sprintf(__('%1$s: %2$s %3$s → %4$s', 'altos'), $screen, $name((string) $plugin), self::state_label($a), self::state_label($b));
                        }
                    }
                }
                return $out;

            case 'sapm_frontend_rules':
            case 'sapm_request_type_rules':
                $keys = array_unique(array_merge(array_keys((array) $current), array_keys((array) $target)));
                sort($keys);
                $lists = $option === 'sapm_frontend_rules'
                    ? ['disabled_plugins' => self::state_label('disabled'), 'enabled_plugins' => self::state_label('enabled')]
                    : ['disabled_plugins' => __('Blacklist', 'altos'), 'default_plugins' => __('Whitelist', 'altos')];
                foreach ($keys as $key) {
                    $label = $key === '_global' ? __('Default', 'altos') : ($option === 'sapm_request_type_rules' ? strtoupper((string) $key) : (string) $key);
                    $old = isset($current[$key]) && is_array($current[$key]) ? $current[$key] : [];
                    $new = isset($target[$key]) && is_array($target[$key]) ? $target[$key] : [];
                    $a = (string) ($old['_mode'] ?? 'passthrough');
                    $b = (string) ($new['_mode'] ?? 'passthrough');
                    if ($a !== $b) {
                        /* translators: 1: page type or request type, 2: old mode, 3: new mode */
                        $out[] = sprintf(__('%1$s: mode %2$s → %3$s', 'altos'), $label, self::mode_label($a), self::mode_label($b));
                    }
                    foreach ($lists as $list => $list_label) {
                        $was = array_map('strval', (array) ($old[$list] ?? []));
                        $now = array_map('strval', (array) ($new[$list] ?? []));
                        foreach (array_diff($now, $was) as $plugin) {
                            /* translators: 1: page type or request type, 2: plugin name, 3: list (Block, Enable, Blacklist, Whitelist) */
                            $out[] = sprintf(__('%1$s: %2$s added to %3$s', 'altos'), $label, $name($plugin), $list_label);
                        }
                        foreach (array_diff($was, $now) as $plugin) {
                            /* translators: 1: page type or request type, 2: plugin name, 3: list (Block, Enable, Blacklist, Whitelist) */
                            $out[] = sprintf(__('%1$s: %2$s removed from %3$s', 'altos'), $label, $name($plugin), $list_label);
                        }
                    }
                    foreach (['_detect_by_action' => __('detect by action', 'altos'), '_detect_by_namespace' => __('detect by namespace', 'altos')] as $flag => $flag_label) {
                        if (!empty($old[$flag]) !== !empty($new[$flag])) {
                            /* translators: 1: request type, 2: setting name */
                            $out[] = sprintf(!empty($new[$flag]) ? __('%1$s: %2$s on', 'altos') : __('%1$s: %2$s off', 'altos'), $label, $flag_label);
                        }
                    }
                    if ($option === 'sapm_request_type_rules') {
                        $out = array_merge($out, self::diff_exceptions((string) $key, $label, $old, $new));
                    }
                }
                return $out;

            case 'sapm_frontend_asset_rules':
                $lists = [
                    'dequeue_scripts' => __('Dequeue', 'altos'),
                    'dequeue_styles' => __('Dequeue', 'altos'),
                    'defer_scripts' => __('Defer', 'altos'),
                    'async_scripts' => __('Async', 'altos'),
                ];
                $keys = array_unique(array_merge(array_keys((array) $current), array_keys((array) $target)));
                sort($keys);
                foreach ($keys as $key) {
                    $label = $key === '_global' ? __('Default', 'altos') : (string) $key;
                    foreach ($lists as $list => $list_label) {
                        $was = array_map('strval', (array) ($current[$key][$list] ?? []));
                        $now = array_map('strval', (array) ($target[$key][$list] ?? []));
                        foreach (array_diff($now, $was) as $handle) {
                            /* translators: 1: page type or request type, 2: plugin name, 3: list (Block, Enable, Blacklist, Whitelist) */
                            $out[] = sprintf(__('%1$s: %2$s added to %3$s', 'altos'), $label, $handle, $list_label);
                        }
                        foreach (array_diff($was, $now) as $handle) {
                            /* translators: 1: page type or request type, 2: plugin name, 3: list (Block, Enable, Blacklist, Whitelist) */
                            $out[] = sprintf(__('%1$s: %2$s removed from %3$s', 'altos'), $label, $handle, $list_label);
                        }
                    }
                }
                return $out;

            case 'sapm_conditional_rules':
                $key = static function ($rule): string {
                    return is_array($rule) ? md5(serialize([$rule['plugin'] ?? '', $rule['scope'] ?? '', $rule['device'] ?? '', $rule['role'] ?? '', $rule['users'] ?? [], !empty($rule['enabled']), $rule['then'] ?? ''])) : ''; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- hash input only, never unserialized.
                };
                $extra = static function ($rule): string {
                    return (($rule['then'] ?? '') === 'defer' ? ', ' . __('Defer', 'altos') : '') . (empty($rule['enabled']) ? ' ' . __('(off)', 'altos') : '');
                };
                $old = [];
                foreach ((array) $current as $rule) {
                    $old[$key($rule)] = $rule;
                }
                $new = [];
                foreach ((array) $target as $rule) {
                    $new[$key($rule)] = $rule;
                }
                foreach (array_diff_key($new, $old) as $rule) {
                    /* translators: 1: plugin name, 2: where (both, admin, frontend), 3: role */
                    $out[] = sprintf(__('Condition added: %1$s (%2$s, %3$s)', 'altos'), $name((string) $rule['plugin']), (string) $rule['scope'], (string) $rule['role']) . $extra($rule);
                }
                foreach (array_diff_key($old, $new) as $rule) {
                    /* translators: 1: plugin name, 2: where (both, admin, frontend), 3: role */
                    $out[] = sprintf(__('Condition removed: %1$s (%2$s, %3$s)', 'altos'), $name((string) ($rule['plugin'] ?? '')), (string) ($rule['scope'] ?? ''), (string) ($rule['role'] ?? '')) . $extra($rule);
                }
                if (!$out) {
                    $out[] = __('Order of the conditions changes', 'altos');
                }
                return $out;

            case 'sapm_protected_plugins':
                foreach (array_diff((array) $target, (array) $current) as $plugin) {
                    /* translators: %s: plugin name */
                    $out[] = sprintf(__('Protected: %s added', 'altos'), $name((string) $plugin));
                }
                foreach (array_diff((array) $current, (array) $target) as $plugin) {
                    /* translators: %s: plugin name */
                    $out[] = sprintf(__('Protected: %s removed', 'altos'), $name((string) $plugin));
                }
                return $out ?: [__('Protected plugins: order changes', 'altos')];

            case 'sapm_admin_filtering':
                $current = (string) $current !== '0';
                $target = (string) $target !== '0';
                break;
        }

        // Settings: one line per changed key.
        if (!is_array($target)) {
            /* translators: 1: setting, 2: old value, 3: new value */
            return [sprintf(__('%1$s: %2$s → %3$s', 'altos'), self::setting_label($option), self::scalar_text($current), self::scalar_text($target))];
        }
        $keys = array_unique(array_merge(array_keys((array) $current), array_keys($target)));
        foreach ($keys as $key) {
            if ($key === '_migrated') {
                continue;
            }
            $a = is_array($current) && array_key_exists($key, $current) ? $current[$key] : null;
            $b = array_key_exists($key, $target) ? $target[$key] : null;
            // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- fallback array equality, key order does not matter.
            if (class_exists('ALTOS_UI_Store') ? ALTOS_UI_Store::version($a) === ALTOS_UI_Store::version($b) : $a == $b) {
                continue;
            }
            $was = self::list_items($a);
            $now = self::list_items($b);
            if ($was !== null && $now !== null && ($was || $now) && ($items = array_merge(array_diff($now, $was), array_diff($was, $now)))) {
                foreach ($items as $item) {
                    $out[] = in_array($item, $now, true)
                        /* translators: 1: page type or request type, 2: plugin name, 3: list (Block, Enable, Blacklist, Whitelist) */
                        ? sprintf(__('%1$s: %2$s added to %3$s', 'altos'), self::setting_label($option), $item, (string) $key)
                        /* translators: 1: page type or request type, 2: plugin name, 3: list (Block, Enable, Blacklist, Whitelist) */
                        : sprintf(__('%1$s: %2$s removed from %3$s', 'altos'), self::setting_label($option), $item, (string) $key);
                }
                continue;
            }
            /* translators: 1: setting group, 2: setting key, 3: old value, 4: new value */
            $out[] = sprintf(__('%1$s, %2$s: %3$s → %4$s', 'altos'), self::setting_label($option), (string) $key, self::scalar_text($a), self::scalar_text($b));
        }
        return $out;
    }

    private static function setting_label(string $option): string {
        $labels = [
            'sapm_mode' => __('Automatic mode', 'altos'),
            'sapm_admin_filtering' => __('Speed up the admin', 'altos'),
            'altos_ui_features' => __('Admin features', 'altos'),
            'sapm_frontend_settings' => __('Frontend settings', 'altos'),
            'sapm_update_optimizer_config' => __('Update Optimizer', 'altos'),
            'sapm_logic_fixes' => __('Logic fixes', 'altos'),
        ];
        return $labels[$option] ?? $option;
    }

    /**
     * Lines for the changed exceptions of a request type. A list that was never stored means the default one.
     *
     * @return string[]
     */
    private static function diff_exceptions(string $type, string $label, array $old, array $new): array {
        $list = ['ajax' => 'known_actions', 'rest' => 'known_namespaces'][$type] ?? '';
        if ($list === '' || !isset($new[$list])) {
            return [];
        }
        $was = (array) ($old[$list] ?? (class_exists('SAPM_Core') ? SAPM_Core::init()->get_default_request_type_rules()[$type][$list] ?? [] : []));
        $now = (array) $new[$list];
        $out = [];
        foreach (array_unique(array_merge(array_keys($was), array_keys($now))) as $pattern) {
            if (!array_key_exists($pattern, $was)) {
                /* translators: 1: request type, 2: AJAX action or REST namespace */
                $out[] = sprintf(__('%1$s: exception %2$s added', 'altos'), $label, $pattern);
            } elseif (!array_key_exists($pattern, $now)) {
                /* translators: 1: request type, 2: AJAX action or REST namespace */
                $out[] = sprintf(__('%1$s: exception %2$s removed', 'altos'), $label, $pattern);
            } elseif ($was[$pattern] !== $now[$pattern]) {
                /* translators: 1: request type, 2: AJAX action or REST namespace */
                $out[] = sprintf(__('%1$s: exception %2$s changed', 'altos'), $label, $pattern);
            }
        }
        return $out;
    }

    /**
     * Items of a list setting as text ("key: value" for a map), null for any other value.
     *
     * @param mixed $value
     * @return string[]|null
     */
    private static function list_items($value): ?array {
        if (!is_array($value) || count(array_filter($value, 'is_scalar')) !== count($value)) {
            return null;
        }
        $out = [];
        foreach ($value as $key => $item) {
            $out[] = is_int($key) ? (string) $item : $key . ': ' . $item;
        }
        return $out;
    }

    /** @param mixed $value */
    private static function scalar_text($value): string {
        if ($value === null) {
            return __('not set', 'altos');
        }
        if (is_bool($value)) {
            return $value ? __('on', 'altos') : __('off', 'altos');
        }
        if (is_array($value)) {
            /* translators: %d: number of entries */
            return sprintf(_n('%d entry', '%d entries', count($value), 'altos'), count($value));
        }
        $text = (string) $value;
        return strlen($text) > 60 ? substr($text, 0, 57) . '...' : $text;
    }

    // -- Import: apply --------------------------------------------------------------

    /**
     * Apply a file: the plan is built again and must equal the previewed one ($hash), the current settings are
     * backed up, then every changed option is written through ALTOS_UI_Store (version check and lock per option,
     * change log source "import").
     *
     * @param array         $file   Result of parse().
     * @param string        $hash   Hash of the previewed plan ('' skips the check, WP-CLI after its own preview).
     * @param string        $note   Change log note prefix.
     * @return array|WP_Error {written: string[], count, backup: int (time), plan}
     */
    public static function apply(array $file, bool $drop, ?array $groups, string $hash, string $note = 'Import') {
        $plan = self::plan($file, $drop, $groups);
        if (is_wp_error($plan)) {
            return $plan;
        }
        if ($hash !== '' && !hash_equals($plan['hash'], $hash)) {
            return self::error(
                'plan_changed',
                __('The settings on this site changed since the preview. Review the changes again before importing.', 'altos'),
                409
            );
        }
        $todo = array_filter($plan['options'], static function ($entry) {
            return $entry['changes'] !== [];
        });
        if (!$todo) {
            return ['written' => [], 'count' => 0, 'backup' => 0, 'plan' => $plan];
        }

        $previous = get_option(self::BACKUP_OPTION, null);
        $backup = self::backup();
        if (is_wp_error($backup)) {
            return $backup;
        }

        $labels = self::group_labels();
        $written = [];
        foreach ($todo as $option => $entry) {
            $target = $entry['target'];
            $scalar = !is_array($target);
            $result = ALTOS_UI_Store::apply(
                $option,
                $scalar ? ['value' => $target] : self::replace_ops(get_option($option, self::default_of($option)), $target),
                $entry['version'],
                static function () use ($target) {
                    return $target;
                },
                [
                    'default' => self::default_of($option),
                    'scalar' => $scalar,
                    'max_depth' => 1,
                    'autoload' => self::autoload_of($option),
                    'source' => 'import',
                    'note' => $note . ': ' . ($labels[$entry['group']] ?? $entry['group']),
                ]
            );
            if (is_wp_error($result)) {
                self::after_write($written);
                self::mark_written($backup, $written, $previous);
                if ($written) {
                    $data = (array) $result->get_error_data();
                    $data['written'] = $written;
                    return new WP_Error(
                        $result->get_error_code(),
                        $result->get_error_message() . ' ' . __('Part of the file was imported. The previous settings are in the import backup.', 'altos'),
                        $data
                    );
                }
                return $result;
            }
            $written[] = $option;
        }
        self::after_write($written);
        self::mark_written($backup, $written, $previous);

        return ['written' => $written, 'count' => $plan['count'], 'backup' => $backup, 'plan' => $plan];
    }

    /**
     * Operations that turn $current into $target in ALTOS_UI_Store::apply() (top-level keys).
     *
     * @param mixed $current
     */
    private static function replace_ops($current, array $target): array {
        $current = is_array($current) ? $current : [];
        $ops = [];
        foreach (array_diff_key($current, $target) as $key => $unused) {
            $ops[] = ['path' => [$key], 'delete' => true];
        }
        foreach ($target as $key => $value) {
            $ops[] = ['path' => [$key], 'value' => $value];
        }
        if (!$ops) {
            // Both empty but different (for example a scalar stored where a list belongs): one delete of nothing.
            $ops[] = ['path' => ['_'], 'delete' => true];
        }
        return $ops;
    }

    /**
     * What the pages do after saving these options: rules copy and caches of the loader, the logic fix switches.
     *
     * @param string[] $options
     */
    private static function after_write(array $options): void {
        if (!$options) {
            return;
        }
        if (in_array('sapm_plugin_rules', $options, true) && class_exists('SAPM_Core')) {
            $rules = get_option('sapm_plugin_rules', []);
            SAPM_Core::init()->set_rules(is_array($rules) ? $rules : []);
        }
        if (in_array('sapm_logic_fixes', $options, true) && class_exists('SAPM_Logic_Fixes')) {
            SAPM_Logic_Fixes::reset_cache();
        }
        if (class_exists('SAPM_Core')) {
            SAPM_Core::flush_rules_cache();
        }
        if (function_exists('delete_transient')) {
            delete_transient('altos_suggestions_stats');
        }
    }

    // -- Backup -------------------------------------------------------------------

    /**
     * Back up every option a file can hold (one backup, the one before the last import).
     *
     * @return int|WP_Error Time of the backup.
     */
    public static function backup() {
        $data = [];
        foreach (self::all_options() as $option) {
            $data[$option] = get_option($option, self::MISSING);
        }
        $time = time();
        $payload = [
            'version' => 'import',
            'from' => class_exists('SAPM_Migrations') ? SAPM_Migrations::current_version() : '',
            'time' => $time,
            'options' => $data,
        ];
        if (!add_option(self::BACKUP_OPTION, $payload, '', 'no')) {
            update_option(self::BACKUP_OPTION, $payload, false);
        }
        $stored = get_option(self::BACKUP_OPTION, null);
        if (!is_array($stored) || (int) ($stored['time'] ?? 0) !== $time) {
            return self::error('backup_failed', __('The current settings could not be backed up, so nothing was imported. Try again.', 'altos'), 500);
        }
        return $time;
    }

    /**
     * Record in the backup which options the import wrote, so a restore puts back only those (later edits of
     * other options stay). When the import wrote nothing, the backup of the import before it comes back.
     *
     * @param string[] $written
     * @param mixed    $previous Backup stored before this import (null when there was none).
     */
    private static function mark_written(int $time, array $written, $previous = null): void {
        $payload = get_option(self::BACKUP_OPTION, null);
        if (!is_array($payload) || (int) ($payload['time'] ?? 0) !== $time) {
            return;
        }
        if (!$written) {
            if (is_array($previous)) {
                update_option(self::BACKUP_OPTION, $previous, false);
            } else {
                delete_option(self::BACKUP_OPTION);
            }
            return;
        }
        $payload['written'] = array_values(array_unique(array_map('strval', $written)));
        update_option(self::BACKUP_OPTION, $payload, false);
    }

    /**
     * Options a restore of the import backup puts back: the ones the import wrote (all backed up options for a
     * backup without that list).
     *
     * @return string[]
     */
    public static function backup_options(): array {
        $payload = get_option(self::BACKUP_OPTION, null);
        if (!is_array($payload) || !isset($payload['options']) || !is_array($payload['options'])) {
            return [];
        }
        return self::restorable($payload);
    }

    /** @return string[] */
    private static function restorable(array $payload): array {
        $options = array_values(array_intersect(self::all_options(), array_keys($payload['options'])));
        if (isset($payload['written']) && is_array($payload['written'])) {
            $options = array_values(array_intersect($options, $payload['written']));
        }
        return $options;
    }

    /**
     * Group labels of the options a restore puts back, for the confirmation text.
     *
     * @return string[]
     */
    public static function backup_labels(): array {
        $labels = self::group_labels();
        $out = [];
        foreach (self::backup_options() as $option) {
            $group = self::group_of($option);
            if (isset($labels[$group])) {
                $out[$group] = $labels[$group];
            }
        }
        return array_values($out);
    }

    /** @return int Time of the import backup, 0 when there is none. */
    public static function backup_time(): int {
        $payload = get_option(self::BACKUP_OPTION, null);
        return is_array($payload) && isset($payload['options']) && is_array($payload['options']) ? (int) ($payload['time'] ?? 0) : 0;
    }

    /**
     * Put back the settings saved before the last import (only the options that import wrote), under the save
     * locks of those options, then delete the backup.
     *
     * @param int $time Time of the backup the user saw (0 = any).
     * @return array|WP_Error {restored: string[]}
     */
    public static function restore_backup(int $time = 0) {
        $payload = get_option(self::BACKUP_OPTION, null);
        if (!is_array($payload) || !isset($payload['options']) || !is_array($payload['options'])) {
            return self::error('no_backup', __('There is no import backup to restore.', 'altos'), 404);
        }
        if ($time > 0 && (int) ($payload['time'] ?? 0) !== $time) {
            return self::error('backup_changed', __('The import backup changed in the meantime. Reload the page and try again.', 'altos'), 409);
        }
        $options = self::restorable($payload);
        $restored = ALTOS_UI_Store::with_locks($options, static function () use ($payload, $options) {
            $done = [];
            if (class_exists('ALTOS_Change_Log')) {
                ALTOS_Change_Log::set_context('import', 'Import: restore backup');
            }
            try {
                foreach ($options as $option) {
                    $value = $payload['options'][$option];
                    $current = get_option($option, self::MISSING);
                    if (ALTOS_UI_Store::version($current) === ALTOS_UI_Store::version($value)) {
                        continue;
                    }
                    if ($value === self::MISSING) {
                        delete_option($option);
                    } else {
                        update_option($option, $value, self::autoload_of($option));
                    }
                    $done[] = $option;
                }
            } finally {
                if (class_exists('ALTOS_Change_Log')) {
                    ALTOS_Change_Log::clear_context();
                }
            }
            return $done;
        });
        if (is_wp_error($restored)) {
            return $restored;
        }
        delete_option(self::BACKUP_OPTION);
        self::after_write($restored);
        return ['restored' => $restored];
    }

    // -- Cache --------------------------------------------------------------------

    /**
     * Drop cached copies of the rules: the rules copy in the persistent object cache, the options cache of the
     * rule options, the dependency map (rebuilt on the next admin request) and the suggestions statistics.
     */
    public static function clear_cache(): void {
        if (class_exists('SAPM_Core')) {
            SAPM_Core::flush_rules_cache();
        }
        if (function_exists('wp_cache_delete')) {
            foreach (self::all_options() as $option) {
                wp_cache_delete($option, 'options');
            }
            wp_cache_delete('alloptions', 'options');
            wp_cache_delete('notoptions', 'options');
        }
        if (class_exists('SAPM_Dependencies') && method_exists('SAPM_Dependencies', 'invalidate_cache')) {
            SAPM_Dependencies::invalidate_cache();
        }
        if (function_exists('delete_transient')) {
            delete_transient('altos_suggestions_stats');
        }
    }

    private static function error(string $code, string $message, int $status = 400): WP_Error {
        return new WP_Error($code, $message, ['status' => $status]);
    }
}
