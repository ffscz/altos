<?php
/**
 * Network data of ALTOS on a multisite: the overview of the sites for Network Admin > ALTOS.
 *
 * A page of the sites table costs a fixed number of queries whatever the size of the network: the count, one
 * get_sites() call, one UNION over the options tables of the shown sites and one UNION over their performance
 * tables. The rows are kept in a site transient for CACHE_TTL seconds (Refresh drops them).
 *
 * @package ALTOS
 */

if (!defined('ABSPATH')) {
    exit;
}

final class ALTOS_Network {

    /** Capability of everything on the network level. */
    public const CAP = 'manage_network_plugins';

    /**
     * Network rules: site option in the format of sapm_plugin_rules (_global_admin, _group_<group>, screen keys =>
     * plugin file => enabled|disabled|defer). A layer under the rules of each site (SAPM_Core::get_effective_rule()).
     */
    public const OPTION = 'altos_network_rules';

    /** @var bool save() or import() writes the rules and their locks together (drop_stale_locks() waits). */
    private static $writing = false;

    /**
     * Locks of the network rules (Enforce on every site): site option target => plugin file => true. A locked rule
     * applies before every rule of the site (SAPM_Core::get_enforced_rule()); a lock without a rule is dropped on save.
     */
    public const ENFORCED_OPTION = 'altos_network_enforced';

    /** @var bool An options table of a site could not be read while building the rows of the sites table. */
    private static $read_failed = false;

    public const PER_PAGE = 20;

    /** Site transient prefix of the cached rows of one page of the sites table. */
    public const CACHE_PREFIX = 'altos_network_sites_';

    public const CACHE_TTL = 300;

    /** Options read from every shown site. */
    private const SITE_OPTIONS = ['blogname', 'siteurl', 'active_plugins', 'sapm_plugin_rules', 'sapm_logic_fixes', 'altos_perf_db_version'];

    private const RULE_STATES = ['enabled', 'disabled', 'defer'];

    /**
     * Number of sites, whether ALTOS is network-active and the number of network rules.
     *
     * @return array{sites:int,network_active:bool,rules:int}
     */
    public static function summary(): array {
        return [
            'sites' => is_multisite() ? (int) get_sites(['count' => true]) : 1,
            'network_active' => ALTOS_Multisite::network_active(ALTOS_Multisite::plugin()),
            'rules' => self::count_rules(self::rules()),
        ];
    }

    /**
     * Stored network rules (site option, same format as sapm_plugin_rules); always empty on a single site.
     *
     * @return array<string,array<string,string>>
     */
    public static function rules(): array {
        if (!is_multisite()) {
            return [];
        }
        $rules = get_site_option(self::OPTION, []);
        return is_array($rules) ? $rules : [];
    }

    /**
     * Stored locks of the network rules; always empty on a single site.
     *
     * @return array<string,array<string,bool>>
     */
    public static function enforced(): array {
        if (!is_multisite()) {
            return [];
        }
        $locks = get_site_option(self::ENFORCED_OPTION, []);
        return is_array($locks) ? $locks : [];
    }

    /**
     * After the network rules changed through another path than save() and import() (Undo in the change log, other
     * code): locks whose rule is gone are dropped right away, so a later rule of that plugin does not bring them back.
     *
     * @param mixed $rules New network rules.
     */
    public static function drop_stale_locks($rules = []): void {
        if (self::$writing || !is_multisite()) {
            return;
        }
        $locks = self::enforced();
        $clean = self::clean_locks($locks, is_array($rules) ? $rules : []);
        if (ALTOS_UI_Store::version(self::sorted($clean)) === ALTOS_UI_Store::version(self::sorted($locks))) {
            return;
        }
        if ($clean) {
            update_site_option(self::ENFORCED_OPTION, $clean);
        } else {
            delete_site_option(self::ENFORCED_OPTION);
        }
    }
    /**
     * Locks that count: set entries whose target has a network rule for the plugin, as target => plugin => true.
     *
     * @param array<string,mixed> $locks
     * @param array<string,mixed> $rules Network rules.
     * @return array<string,array<string,bool>>
     */
    public static function clean_locks(array $locks, array $rules): array {
        $out = [];
        foreach ($locks as $key => $plugins) {
            if (!is_array($plugins)) {
                continue;
            }
            foreach ($plugins as $plugin => $on) {
                $state = $rules[$key][$plugin] ?? null;
                if (!empty($on) && is_string($state) && in_array($state, self::RULE_STATES, true)) {
                    $out[(string) $key][(string) $plugin] = true;
                }
            }
        }
        return $out;
    }

    /**
     * Version of the rules and their locks together (import), so neither can change between preview and write.
     */
    public static function combined_version(): string {
        return ALTOS_UI_Store::version([self::rules(), self::enforced()]);
    }

    /**
     * Every target of the network rules: key => [type, label, group, group_label, path, always_all]. Like the targets
     * of Admin screens, but dynamic screens are always listed (some site may have custom post types).
     *
     * @return array<string,array>
     */
    public static function targets(): array {
        $labels = ALTOS_Page_Admin_Screens::group_labels();
        $screens = [];
        foreach (SAPM_Core::init()->get_screen_definitions() as $def_id => $def) {
            $def_id = (string) $def_id;
            if ($def_id === '' || sanitize_key($def_id) !== $def_id || strpos($def_id, '_') === 0) {
                continue;
            }
            $group = sanitize_key((string) ($def['group'] ?? 'other'));
            $screens[$group !== '' ? $group : 'other'][$def_id] = (array) $def;
        }
        $targets = [
            ALTOS_Page_Admin_Screens::GLOBAL_KEY => [
                'type' => 'global',
                'label' => __('Global', 'altos'),
                'group' => '',
                'group_label' => '',
                'path' => '',
                'always_all' => false,
            ],
        ];
        foreach (array_unique(array_merge(array_keys($labels), array_keys($screens))) as $group) {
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
                    'label' => (string) ($def['label'] ?? SAPM_Core::init()->get_screen_label($def_id)),
                    'group' => $group,
                    'group_label' => $group_label,
                    'path' => ALTOS_Page_Admin_Screens::screen_path($def_id),
                    'always_all' => !empty($def['always_all']),
                ];
            }
        }
        return $targets;
    }

    /**
     * Every installed plugin except ALTOS, file => name, sorted by name: a network rule may concern a plugin that is
     * active on some sites only.
     *
     * @return array<string,string>
     */
    public static function plugins(): array {
        if (!function_exists('get_plugins') && is_readable(ABSPATH . 'wp-admin/includes/plugin.php')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $self = ALTOS_Page_Admin_Screens::self_plugin();
        $out = [];
        foreach (function_exists('get_plugins') ? (array) get_plugins() : [] as $file => $plugin) {
            $file = (string) $file;
            if ($file === '' || $file === $self) {
                continue;
            }
            $out[$file] = isset($plugin['Name']) && (string) $plugin['Name'] !== '' ? (string) $plugin['Name'] : $file;
        }
        uasort($out, 'strnatcasecmp');
        return $out;
    }

    /**
     * Network rule a target inherits when its own is Default: a screen its group, then Global; a group Global.
     *
     * @param array<string,mixed> $rules Network rules.
     * @param array<string,array> $targets
     * @return array{state:?string,label:string}
     */
    public static function inherited(array $rules, array $targets, string $key, string $plugin): array {
        $target = $targets[$key] ?? null;
        $chain = [];
        if ($target !== null && $target['type'] === 'screen') {
            $chain['_group_' . $target['group']] = (string) $target['group_label'];
        }
        if ($target !== null && $target['type'] !== 'global') {
            $chain[ALTOS_Page_Admin_Screens::GLOBAL_KEY] = __('Global', 'altos');
        }
        foreach ($chain as $k => $label) {
            $state = $rules[$k][$plugin] ?? null;
            if (is_string($state) && in_array($state, self::RULE_STATES, true)) {
                return ['state' => $state, 'label' => $label];
            }
        }
        return ['state' => null, 'label' => ''];
    }

    /**
     * Label of the parent target whose lock governs a plugin on this target (a screen: its group, then Global; a
     * group: Global), '' when none. That locked rule applies on the sites before the rule of this target.
     *
     * @param array<string,mixed> $locks Locks that count (clean_locks()).
     * @param array<string,array> $targets
     */
    public static function inherited_lock(array $locks, array $targets, string $key, string $plugin): string {
        $target = $targets[$key] ?? null;
        $chain = [];
        if ($target !== null && $target['type'] === 'screen') {
            $chain['_group_' . $target['group']] = (string) $target['group_label'];
        }
        if ($target !== null && $target['type'] !== 'global') {
            $chain[ALTOS_Page_Admin_Screens::GLOBAL_KEY] = __('Global', 'altos');
        }
        foreach ($chain as $k => $label) {
            if (!empty($locks[$k][$plugin])) {
                return $label;
            }
        }
        return '';
    }

    /**
     * Validates the changed entries like the Admin screens page (ALTOS_Page_Admin_Screens::sanitize_rules()), against
     * the installed plugins and all screen definitions. Entries the page did not touch are kept exactly as stored.
     *
     * @param mixed $merged  Not used, rebuilt from $current.
     * @param mixed $current Stored value.
     * @param array $changes Operations [{"path": [target key, plugin file], "value": state} or "delete": true].
     * @return array|WP_Error
     */
    public static function sanitize_rules($merged, $current, array $changes) {
        $clean = is_array($current) ? $current : [];
        $invalid = static function (string $message): WP_Error {
            return new WP_Error('invalid_rule', $message, ['status' => 400]);
        };
        if (array_keys($changes) !== range(0, count($changes) - 1)) {
            return $invalid(__('The request is not valid. Reload the page and try again.', 'altos'));
        }
        $targets = self::targets();
        $plugins = self::plugins();
        $core = SAPM_Core::init();
        foreach ($changes as $op) {
            $path = is_array($op) && isset($op['path']) && is_array($op['path']) ? array_values($op['path']) : [];
            if (count($path) !== 2 || !is_string($path[0]) || !is_string($path[1])) {
                return $invalid(__('The request is not valid. Reload the page and try again.', 'altos'));
            }
            list($key, $plugin) = $path;
            if (sanitize_key($key) !== $key || !isset($targets[$key])) {
                return $invalid(__('Unknown admin screen.', 'altos'));
            }
            if (!empty($targets[$key]['always_all'])) {
                return $invalid(__('Every plugin always loads on this screen, it has no rules.', 'altos'));
            }
            $value = !empty($op['delete']) ? 'default' : ($op['value'] ?? null);
            if ($value !== 'default' && !in_array($value, self::RULE_STATES, true)) {
                return $invalid(__('Unknown rule state.', 'altos'));
            }
            $entry = SAPM_Admin::sanitize_rule_entry($plugin, $value, $core);
            if ($entry['plugin'] !== $plugin || !isset($plugins[$plugin])) {
                return $invalid(__('Unknown plugin.', 'altos'));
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
            if (!isset($clean[$key]) || !is_array($clean[$key])) {
                $clean[$key] = [];
            }
            if ($value === 'default') {
                unset($clean[$key][$plugin]);
            } else {
                $clean[$key][$plugin] = $value;
            }
            if (isset($clean[$key]) && $clean[$key] === []) {
                unset($clean[$key]);
            }
        }
        return $clean;
    }

    /**
     * Lock operations of the editor [{"path": [target key, plugin file], "value": true} or "delete": true] applied
     * onto the stored locks. A lock needs a network rule of the plugin on its target after the save ($rules). A stored
     * lock whose rule is already gone ($before, the rules before the save) is dropped first, so a new rule of that plugin
     * never brings an old lock back.
     *
     * @param array<string,mixed>      $current Stored locks.
     * @param array<string,mixed>      $rules   Network rules after the save.
     * @param array<string,mixed>|null $before  Network rules before the save (default $rules).
     * @return array|WP_Error
     */
    public static function sanitize_locks(array $current, array $changes, array $rules, ?array $before = null) {
        $invalid = static function (string $message): WP_Error {
            return new WP_Error('invalid_lock', $message, ['status' => 400]);
        };
        if ($changes && array_keys($changes) !== range(0, count($changes) - 1)) {
            return $invalid(__('The request is not valid. Reload the page and try again.', 'altos'));
        }
        $targets = self::targets();
        $plugins = self::plugins();
        $clean = self::clean_locks(self::clean_locks($current, $before ?? $rules), $rules);
        foreach ($changes as $op) {
            $path = is_array($op) && isset($op['path']) && is_array($op['path']) ? array_values($op['path']) : [];
            if (count($path) !== 2 || !is_string($path[0]) || !is_string($path[1])) {
                return $invalid(__('The request is not valid. Reload the page and try again.', 'altos'));
            }
            list($key, $plugin) = $path;
            if (sanitize_key($key) !== $key || !isset($targets[$key]) || !empty($targets[$key]['always_all'])) {
                return $invalid(__('Unknown admin screen.', 'altos'));
            }
            if (!isset($plugins[$plugin])) {
                return $invalid(__('Unknown plugin.', 'altos'));
            }
            if (!empty($op['delete'])) {
                unset($clean[$key][$plugin]);
                if (isset($clean[$key]) && $clean[$key] === []) {
                    unset($clean[$key]);
                }
                continue;
            }
            if (($op['value'] ?? null) !== true) {
                return $invalid(__('The request is not valid. Reload the page and try again.', 'altos'));
            }
            if (!isset($rules[$key][$plugin])) {
                return $invalid(__('Set a rule first: only a network rule can be locked.', 'altos'));
            }
            $clean[$key][$plugin] = true;
        }
        return self::clean_locks($clean, $rules);
    }

    /**
     * Save action of the network rules page: the rule operations (fields changes and version, see
     * ALTOS_UI_Store::request()) and the lock operations (fields locks and locks_version) in one write. Both
     * versions are checked while the save locks of both options are held, so a save never mixes rules and locks of
     * different states; a lock whose rule became Default is dropped.
     *
     * @return array|WP_Error
     */
    public static function save() {
        if (!is_multisite()) {
            return new WP_Error('not_multisite', __('Network rules exist on a multisite only.', 'altos'), ['status' => 400]);
        }
        $req = ALTOS_UI_Store::request();
        if (is_wp_error($req)) {
            return $req;
        }
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- the nonce is checked by ALTOS_Network_Admin::dispatch().
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON validated by sanitize_locks().
        $raw = isset($_POST['locks']) && is_string($_POST['locks']) ? wp_unslash($_POST['locks']) : '[]';
        $locks_version = isset($_POST['locks_version']) && is_string($_POST['locks_version']) ? sanitize_key(wp_unslash($_POST['locks_version'])) : '';
        // phpcs:enable
        $lock_changes = json_decode((string) $raw, true);
        if (!is_array($lock_changes) || !preg_match('/^[a-f0-9]{32}$/', $locks_version)) {
            return new WP_Error('bad_request', __('The request is not valid. Reload the page and try again.', 'altos'), ['status' => 400]);
        }
        if (!$req['changes'] && !$lock_changes) {
            return new WP_Error('no_changes', __('Nothing to save.', 'altos'), ['status' => 400]);
        }
        $result = ALTOS_UI_Store::with_locks([self::OPTION, self::ENFORCED_OPTION], static function () use ($req, $lock_changes, $locks_version) {
            self::$writing = true;
            try {
                return self::save_locked($req['changes'], $req['version'], $lock_changes, $locks_version);
            } finally {
                self::$writing = false;
            }
        }, true);
        if (!is_array($result)) {
            return $result;
        }
        $core = SAPM_Core::init();
        $core->set_network_rules($result['value']);
        $core->set_network_enforced($result['locks']);
        $result['count'] = self::count_rules($result['value']);
        $result['message'] = __('Network rules saved.', 'altos');
        return $result;
    }

    /**
     * Body of save() while the save locks of both options are held.
     *
     * @param mixed $changes Rule operations.
     * @return array|WP_Error
     */
    private static function save_locked($changes, string $version, array $lock_changes, string $locks_version) {
        $rules_now = self::rules();
        $locks_now = self::enforced();
        if (!hash_equals(ALTOS_UI_Store::version($rules_now), $version) || !hash_equals(ALTOS_UI_Store::version($locks_now), $locks_version)) {
            return new WP_Error(
                'conflict',
                __('These settings were changed somewhere else in the meantime. Reload the page and make your changes again.', 'altos'),
                ['status' => 409, 'version' => ALTOS_UI_Store::version($rules_now), 'locksVersion' => ALTOS_UI_Store::version($locks_now)]
            );
        }
        $rules = $changes ? self::sanitize_rules(null, $rules_now, is_array($changes) ? $changes : []) : $rules_now;
        if (is_wp_error($rules)) {
            return $rules;
        }
        $locks = self::sanitize_locks($locks_now, $lock_changes, $rules, $rules_now);
        if (is_wp_error($locks)) {
            return $locks;
        }
        $rules_changed = ALTOS_UI_Store::version($rules) !== ALTOS_UI_Store::version($rules_now);
        $locks_changed = ALTOS_UI_Store::version($locks) !== ALTOS_UI_Store::version($locks_now);
        $args = ['network' => true, 'source' => 'network'];
        if ($rules_changed) {
            $written = ALTOS_UI_Store::write(self::OPTION, $rules, $args + ['note' => 'Network rules']);
            if (is_wp_error($written)) {
                return $written;
            }
        }
        if ($locks_changed) {
            $written = ALTOS_UI_Store::write(self::ENFORCED_OPTION, $locks, $args + ['note' => 'Network rules: locks']);
            if (is_wp_error($written)) {
                return $written;
            }
        }
        return [
            'option' => self::OPTION,
            'value' => $rules,
            'version' => ALTOS_UI_Store::version($rules),
            'locks' => $locks,
            'locksVersion' => ALTOS_UI_Store::version($locks),
            'changed' => $rules_changed || $locks_changed,
        ];
    }

    /**
     * Export of the network rules and their locks as an altos-rules file (ALTOS_Transfer::export_network()).
     *
     * @return array|WP_Error {json, filename, counts, message}
     */
    public static function export() {
        $rules = self::rules();
        $result = ALTOS_Transfer::export_network($rules, self::clean_locks(self::enforced(), $rules));
        if (is_array($result)) {
            $result['message'] = __('Network rules file downloaded.', 'altos');
        }
        return $result;
    }

    /**
     * Import of the admin screen rules of an altos-rules file as the network rules (they replace them). Without a
     * version it only reports what would change; with the version of the stored network rules and locks
     * (combined_version()) it writes them (change log source import). The locks of a network file replace the stored
     * ones, a site export has none. Rules of plugins not installed in the network and of unknown screens are skipped.
     *
     * @return array|WP_Error
     */
    public static function import(string $json, string $version = '') {
        if (!is_multisite()) {
            return new WP_Error('not_multisite', __('Network rules exist on a multisite only.', 'altos'), ['status' => 400]);
        }
        $file = ALTOS_Transfer::parse($json);
        if (is_wp_error($file)) {
            return $file;
        }
        $read = ALTOS_Transfer::network_rules_from($file, true);
        if (is_wp_error($read)) {
            return $read;
        }
        $targets = self::targets();
        $target = [];
        $skipped = 0;
        foreach ($read['rules'] as $key => $entries) {
            if (!isset($targets[$key]) || !empty($targets[$key]['always_all'])) {
                $skipped += count((array) $entries);
                continue;
            }
            $target[$key] = $entries;
        }
        $locks = self::clean_locks((array) ($read['locks'] ?? []), $target);
        $current = self::rules();
        $out = [
            'count' => self::count_rules($target),
            'current' => self::count_rules($current),
            'locks' => (int) array_sum(array_map('count', $locks)),
            'currentLocks' => (int) array_sum(array_map('count', self::clean_locks(self::enforced(), $current))),
            'unknown' => array_values($read['unknown']),
            'skipped' => $skipped,
            'warnings' => $read['warnings'],
            'version' => self::combined_version(),
        ];
        if ($version === '') {
            return $out;
        }

        $result = ALTOS_UI_Store::with_locks([self::OPTION, self::ENFORCED_OPTION], static function () use ($version, $target, $locks) {
            self::$writing = true;
            try {
                return self::import_locked($version, $target, $locks);
            } finally {
                self::$writing = false;
            }
        }, true);
        if (is_wp_error($result)) {
            return $result;
        }
        if (empty($result['changed'])) {
            return $out + ['changed' => false, 'message' => __('Nothing to import, the network rules already match the file.', 'altos')];
        }
        $core = SAPM_Core::init();
        $core->set_network_rules($target);
        $core->set_network_enforced($locks);
        $message = $out['count'] > 0
            /* translators: %d: number of rules */
            ? sprintf(_n('Imported %d network rule.', 'Imported %d network rules.', $out['count'], 'altos'), $out['count'])
            : __('Network rules imported.', 'altos');
        return array_merge($out, ['changed' => true, 'version' => self::combined_version(), 'message' => $message]);
    }

    /**
     * Write of import() while the save locks of the rules and their locks are held.
     *
     * @return array|WP_Error
     */
    private static function import_locked(string $version, array $target, array $locks) {
        $rules_now = self::rules();
        $locks_now = self::enforced();
        if (!hash_equals(self::combined_version(), $version)) {
            return new WP_Error(
                'conflict',
                __('These settings were changed somewhere else in the meantime. Reload the page and make your changes again.', 'altos'),
                ['status' => 409, 'version' => self::combined_version()]
            );
        }
        $rules_changed = ALTOS_UI_Store::version(self::sorted($rules_now)) !== ALTOS_UI_Store::version(self::sorted($target));
        $locks_changed = ALTOS_UI_Store::version(self::sorted($locks_now)) !== ALTOS_UI_Store::version(self::sorted($locks));
        $args = ['network' => true, 'source' => 'import'];
        if ($rules_changed) {
            $written = ALTOS_UI_Store::write(self::OPTION, $target, $args + ['note' => 'Network rules: import']);
            if (is_wp_error($written)) {
                return $written;
            }
        }
        if ($locks_changed) {
            $written = ALTOS_UI_Store::write(self::ENFORCED_OPTION, $locks, $args + ['note' => 'Network rules: import locks']);
            if (is_wp_error($written)) {
                return $written;
            }
        }
        return ['changed' => $rules_changed || $locks_changed];
    }

    /**
     * @param mixed $value
     * @return mixed The value with the keys of every array sorted.
     */
    private static function sorted($value) {
        if (!is_array($value)) {
            return $value;
        }
        ksort($value);
        return array_map([self::class, 'sorted'], $value);
    }

    /**
     * One page of the sites table.
     *
     * @return array{items:array<int,array>,total:int,page:int,pages:int,per_page:int,cached:int}
     */
    public static function sites(int $page = 1, int $per_page = self::PER_PAGE): array {
        $per_page = max(1, min(100, $per_page));
        $total = is_multisite() ? (int) get_sites(['count' => true]) : 0;
        $pages = max(1, (int) ceil($total / $per_page));
        $page = max(1, min($page, $pages));
        $key = self::CACHE_PREFIX . $page . '_' . $per_page;
        $cached = get_site_transient($key);
        if (is_array($cached) && isset($cached['items'], $cached['total'], $cached['time']) && (int) $cached['total'] === $total) {
            $items = (array) $cached['items'];
            $time = (int) $cached['time'];
        } else {
            $sites = get_sites([
                'number' => $per_page,
                'offset' => ($page - 1) * $per_page,
                'orderby' => 'id',
                'order' => 'ASC',
                'update_site_meta_cache' => false,
            ]);
            self::$read_failed = false;
            $items = self::rows(is_array($sites) ? $sites : []);
            $time = time();
            if (!self::$read_failed) {
                set_site_transient($key, ['items' => $items, 'total' => $total, 'time' => $time], self::CACHE_TTL);
            }
        }
        return ['items' => $items, 'total' => $total, 'page' => $page, 'pages' => $pages, 'per_page' => $per_page, 'cached' => $time];
    }

    /** Drop the cached pages of the sites table. */
    public static function forget_sites(): void {
        $total = is_multisite() ? (int) get_sites(['count' => true]) : 0;
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        for ($page = 1; $page <= $pages; $page++) {
            delete_site_transient(self::CACHE_PREFIX . $page . '_' . self::PER_PAGE);
        }
    }

    /**
     * Rows of the given sites: id, name, address, ALTOS active, number of rules, last sampled day, Admin fixes and
     * Frontend fixes (null = not set yet), link to ALTOS of the site.
     *
     * @param array<int,WP_Site|object> $sites
     * @return array<int,array<string,mixed>>
     */
    public static function rows(array $sites): array {
        $ids = [];
        foreach ($sites as $site) {
            $id = is_object($site) && isset($site->blog_id) ? (int) $site->blog_id : 0;
            if ($id > 0) {
                $ids[] = $id;
            }
        }
        $options = self::read_options($ids);
        $perf = [];
        foreach ($ids as $id) {
            if ((string) ($options[$id]['altos_perf_db_version'] ?? '') !== '') {
                $perf[] = $id;
            }
        }
        $last = self::read_last_samples($perf);
        $self = ALTOS_Multisite::plugin();
        $network = ALTOS_Multisite::network_active($self);

        $rows = [];
        foreach ($sites as $site) {
            $id = is_object($site) && isset($site->blog_id) ? (int) $site->blog_id : 0;
            if ($id <= 0) {
                continue;
            }
            $opt = $options[$id] ?? [];
            $active = maybe_unserialize((string) ($opt['active_plugins'] ?? ''));
            $rules = maybe_unserialize((string) ($opt['sapm_plugin_rules'] ?? ''));
            $fixes = maybe_unserialize((string) ($opt['sapm_logic_fixes'] ?? ''));
            $url = (string) ($opt['siteurl'] ?? '');
            $address = (string) ($site->domain ?? '') . (string) ($site->path ?? '');
            $rows[] = [
                'id' => $id,
                'name' => (string) ($opt['blogname'] ?? ''),
                'address' => untrailingslashit($address),
                'active' => $network || (is_array($active) && in_array($self, $active, true)),
                'network' => $network,
                'rules' => self::count_rules(is_array($rules) ? $rules : []),
                'lastSample' => (string) ($last[$id] ?? ''),
                'adminFixes' => is_array($fixes) ? !empty($fixes['admin']) : null,
                'frontendFixes' => is_array($fixes) ? !empty($fixes['frontend']) : null,
                'url' => $url !== '' ? set_url_scheme(untrailingslashit($url) . '/wp-admin/admin.php?page=altos', 'admin') : '',
                'status' => self::site_status($site),
            ];
        }
        return $rows;
    }

    /** archived, spam, deleted or '' for a site in use. */
    private static function site_status($site): string {
        foreach (['deleted', 'spam', 'archived'] as $flag) {
            if (!empty($site->$flag)) {
                return $flag;
            }
        }
        return '';
    }

    /**
     * Number of rule entries (plugin with a state) over every key of a rules value.
     *
     * @param array<string,mixed> $rules
     */
    public static function count_rules(array $rules): int {
        $n = 0;
        foreach ($rules as $list) {
            if (!is_array($list)) {
                continue;
            }
            foreach ($list as $state) {
                if (is_string($state) && in_array($state, self::RULE_STATES, true)) {
                    $n++;
                }
            }
        }
        return $n;
    }

    /**
     * SITE_OPTIONS of the given sites in one query (UNION over their options tables).
     *
     * @param int[] $ids
     * @return array<int,array<string,string>> blog id => option => raw value
     */
    private static function read_options(array $ids): array {
        global $wpdb;
        if (!$ids) {
            return [];
        }
        $in = "'" . implode("','", array_map('esc_sql', self::SITE_OPTIONS)) . "'";
        $parts = [];
        foreach ($ids as $id) {
            $table = self::table($wpdb->get_blog_prefix($id) . 'options');
            $parts[] = '(SELECT ' . (int) $id . " AS blog_id, option_name, option_value FROM `{$table}` WHERE option_name IN ({$in}))";
        }
        // A missing options table (a site created halfway, tables on another database server) would fail the whole
        // query: then each site is read on its own, a failing one shows as not active, and the page is not cached.
        $suppress = $wpdb->suppress_errors(true);
        try {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- table names from the site prefixes, option names from a constant list; cached in a site transient by sites().
            $result = $wpdb->get_results(implode(' UNION ALL ', $parts), ARRAY_A);
            if ($wpdb->last_error !== '' && count($parts) > 1) {
                $result = [];
                foreach ($parts as $part) {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- one part of the query above.
                    $rows = $wpdb->get_results($part, ARRAY_A);
                    if ($wpdb->last_error !== '') {
                        self::$read_failed = true;
                    } elseif (is_array($rows)) {
                        $result = array_merge($result, $rows);
                    }
                }
            } elseif ($wpdb->last_error !== '') {
                self::$read_failed = true;
            }
        } finally {
            $wpdb->suppress_errors($suppress);
        }
        $out = [];
        foreach (is_array($result) ? $result : [] as $row) {
            $out[(int) $row['blog_id']][(string) $row['option_name']] = (string) $row['option_value'];
        }
        return $out;
    }

    /**
     * Last sampled day (Y-m-d) of the given sites, from their performance tables, in one query.
     *
     * @param int[] $ids Sites whose performance table is installed.
     * @return array<int,string>
     */
    private static function read_last_samples(array $ids): array {
        global $wpdb;
        if (!$ids || !class_exists('SAPM_Perf_Store')) {
            return [];
        }
        $parts = [];
        foreach ($ids as $id) {
            $table = self::table($wpdb->get_blog_prefix($id) . SAPM_Perf_Store::TABLE);
            $parts[] = '(SELECT ' . (int) $id . " AS blog_id, MAX(day) AS last_day FROM `{$table}`)";
        }
        // A table removed by hand would fail the whole query: no last sample is shown then, nothing breaks.
        $suppress = $wpdb->suppress_errors(true);
        try {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- table names from the site prefixes; cached in a site transient by sites().
            $result = $wpdb->get_results(implode(' UNION ALL ', $parts), ARRAY_A);
        } finally {
            $wpdb->suppress_errors($suppress);
        }
        $out = [];
        foreach (is_array($result) ? $result : [] as $row) {
            if (!empty($row['last_day'])) {
                $out[(int) $row['blog_id']] = (string) $row['last_day'];
            }
        }
        return $out;
    }

    private static function table(string $name): string {
        return (string) preg_replace('/[^A-Za-z0-9_]/', '', $name);
    }
}
