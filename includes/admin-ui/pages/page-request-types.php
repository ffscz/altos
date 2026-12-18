<?php
/**
 * ALTOS page: Rules > Request types (AJAX, REST API, WP-Cron, WP-CLI).
 *
 * Stored in sapm_request_type_rules: per type _mode (passthrough | whitelist | blacklist), disabled_plugins
 * (blacklist), default_plugins (whitelist), _detect_by_action / _detect_by_namespace and the known_actions /
 * known_namespaces lists. The UI labels the modes Load all / Whitelist / Blacklist, the stored values stay.
 * Exceptions (N15): the known_actions / known_namespaces lists are edited here (pattern => ['enabled' => files],
 * ['*'] = load all plugins) and kept on save; without a stored list the defaults of the core are shown and saved.
 *
 * @package ALTOS
 */

if (!defined('ABSPATH')) {
    exit;
}

final class ALTOS_Page_Request_Types extends ALTOS_UI_Page {

    public const SAVE_ACTION = 'altos_request_types_save';
    public const OPTION = 'sapm_request_type_rules';

    /** Types shown and edited by this page. */
    public const TYPES = ['ajax', 'rest', 'cron', 'cli'];

    public const MODES = ['passthrough', 'whitelist', 'blacklist'];

    /** Detection flag of a type in Whitelist mode. */
    public const DETECT_KEYS = ['ajax' => '_detect_by_action', 'rest' => '_detect_by_namespace'];

    /** Known trigger list of a type. */
    public const KNOWN_KEYS = ['ajax' => 'known_actions', 'rest' => 'known_namespaces'];

    /** Most exceptions one type can have. */
    public const KNOWN_MAX = 50;

    /** Most samples the sampling store keeps per trigger (SAPM_Database::MAX_SAMPLES_PER_TRIGGER). */
    public const SAMPLES_CAP = 100;

    /** Most plugins listed in "Plugins with scheduled events". */
    public const SCHEDULED_MAX = 12;

    /** Allowed exception patterns: AJAX actions are sanitize_key()d by the core, REST namespaces keep their case. */
    public const KNOWN_PATTERNS = ['ajax' => '/^[a-z0-9_\-*]{1,100}$/', 'rest' => '/^[A-Za-z0-9_\-.*\/]{1,100}$/'];

    public function id(): string {
        return 'request-types';
    }

    public function view(): string {
        return 'rules';
    }

    public function sections(): array {
        return ['request-types' => __('Request types', 'altos')];
    }

    public function title(): string {
        return __('Request types', 'altos');
    }

    /** Top bar (design 04): Save changes always visible, disabled while nothing changed. */
    public function topbar_actions(string $section, array $data): array {
        return [['type' => 'save', 'always' => true]];
    }

    public function ajax_actions(): array {
        return [self::SAVE_ACTION => [$this, 'save']];
    }

    // -- View model ---------------------------------------------------------------

    public function data(string $section = ''): array {
        $stored = get_option(self::OPTION, []);
        $stored = is_array($stored) ? $stored : [];
        $defaults = self::default_rules();
        $self = self::self_plugin();
        $active = self::active_plugins();
        $names = self::plugin_names();
        $perf = self::performance();

        $plugins = [];
        foreach ($active as $file) {
            if ($file !== $self) {
                $plugins[$file] = $names[$file] ?? $file;
            }
        }
        asort($plugins, SORT_NATURAL | SORT_FLAG_CASE);

        $types = [];
        $listed = [];
        foreach (self::TYPES as $type) {
            $rules = isset($stored[$type]) && is_array($stored[$type]) ? $stored[$type] : [];
            $mode = (string) ($rules['_mode'] ?? 'passthrough');
            $block = self::plugin_list($rules['disabled_plugins'] ?? []);
            $allow = self::plugin_list($rules['default_plugins'] ?? []);
            $known = [];
            if (isset(self::KNOWN_KEYS[$type])) {
                $key = self::KNOWN_KEYS[$type];
                $source = isset($rules[$key]) && is_array($rules[$key]) ? $rules[$key] : ($defaults[$type][$key] ?? []);
                foreach ((array) $source as $pattern => $rule) {
                    $files = is_array($rule) && isset($rule['enabled']) ? $rule['enabled'] : $rule;
                    $known[] = ['pattern' => (string) $pattern, 'plugins' => self::plugin_list($files)];
                }
            }
            $types[$type] = [
                'mode' => in_array($mode, self::MODES, true) ? $mode : 'passthrough',
                'block' => $block,
                'allow' => $allow,
                'detect' => isset(self::DETECT_KEYS[$type]) && !empty($rules[self::DETECT_KEYS[$type]]),
                'known' => $known,
                'perf' => $perf[$type] ?? null,
            ];
            $listed = array_merge($listed, $block, $allow);
        }

        // Names of listed plugins that are not active (still stored, shown as inactive).
        $inactive = [];
        foreach (array_unique($listed) as $file) {
            if (!isset($plugins[$file]) && $file !== $self && $file !== '*') {
                $inactive[$file] = $names[$file] ?? $file;
            }
        }

        $deps = self::dependency_info($active);

        return [
            'saveAction' => self::SAVE_ACTION,
            'option' => self::OPTION,
            'types' => $types,
            'plugins' => $plugins,
            'inactive' => $inactive,
            'self' => $self,
            'deps' => $deps['map'],
            'depsUsable' => $deps['usable'],
            'cascade' => $deps['cascade'],
            'parents' => $deps['parents'],
            'scheduled' => self::scheduled_plugins($active, $names),
            'text' => self::texts(),
            'knownKeys' => self::KNOWN_KEYS,
            'versions' => [
                self::OPTION => ALTOS_UI_Store::version_of(self::OPTION, []),
            ],
        ];
    }

    /**
     * Type labels and mode descriptions, shared by the template and the page script.
     *
     * @return array<string,array<string,string>>
     */
    public static function type_info(): array {
        return [
            'ajax' => [
                'label' => __('AJAX', 'altos'),
                'endpoint' => 'admin-ajax.php',
                'passthrough' => __('Every active plugin loads during AJAX calls (WordPress default).', 'altos'),
                'blacklist' => __('These plugins never load during AJAX calls:', 'altos'),
                'whitelist' => __('Only these plugins load during AJAX calls:', 'altos'),
                'detect' => __('Detect by action', 'altos'),
                'detect_desc' => __('Adds the plugins of a known action below to the whitelist, for example WooCommerce for woocommerce_* actions.', 'altos'),
                'known' => __('Known actions', 'altos'),
                'pattern' => __('Action', 'altos'),
                'pattern_hint' => __('The action name of admin-ajax.php. Use * as a wildcard, for example woocommerce_*.', 'altos'),
            ],
            'rest' => [
                'label' => __('REST API', 'altos'),
                'endpoint' => '/wp-json/',
                'passthrough' => __('Every active plugin loads during REST requests (WordPress default).', 'altos'),
                'blacklist' => __('These plugins never load during REST requests:', 'altos'),
                'whitelist' => __('Only these plugins load during REST requests:', 'altos'),
                'detect' => __('Detect by namespace', 'altos'),
                'detect_desc' => __('Adds the plugins of a known namespace below to the whitelist, for example WooCommerce for wc/v3.', 'altos'),
                'known' => __('Known namespaces', 'altos'),
                'pattern' => __('Namespace', 'altos'),
                'pattern_hint' => __('The first part of the REST route, for example wc/v3. Use * as a wildcard, for example wc/*.', 'altos'),
            ],
            'cron' => [
                'label' => __('WP-Cron', 'altos'),
                'endpoint' => 'wp-cron.php',
                'passthrough' => __('Every active plugin loads (WordPress default). Restrict only if you know which plugins schedule events.', 'altos'),
                'blacklist' => __('These plugins never load during cron runs:', 'altos'),
                'whitelist' => __('Only these plugins load during cron runs:', 'altos'),
                'no_exceptions' => __('Cron runs have no exceptions yet. Exceptions work for AJAX actions and REST namespaces.', 'altos'),
            ],
            'cli' => [
                'label' => __('WP-CLI', 'altos'),
                'endpoint' => 'wp …',
                'passthrough' => __('Every active plugin loads. Commands like wp plugin update need them, so usually leave this as it is.', 'altos'),
                'blacklist' => __('These plugins never load during WP-CLI commands:', 'altos'),
                'whitelist' => __('Only these plugins load during WP-CLI commands:', 'altos'),
                'no_exceptions' => __('WP-CLI commands have no exceptions yet. Exceptions work for AJAX actions and REST namespaces.', 'altos'),
            ],
        ];
    }

    /**
     * Texts of the page script (translated here, the script has no i18n of its own).
     *
     * @return array<string,mixed>
     */
    private static function texts(): array {
        $modes = [];
        foreach (self::type_info() as $type => $info) {
            $modes[$type] = [
                'label' => $info['label'],
                'passthrough' => $info['passthrough'],
                'blacklist' => $info['blacklist'],
                'whitelist' => $info['whitelist'],
            ];
        }
        return [
            'types' => $modes,
            /* translators: %s: plugin name */
            'remove' => __('Remove %s', 'altos'),
            'dependency' => __('(dependency)', 'altos'),
            'dependencyTitle' => __('Loaded automatically as a dependency', 'altos'),
            'addon' => __('(add-on)', 'altos'),
            'addonTitle' => __('Blocked automatically with its parent plugin', 'altos'),
            'inactive' => __('(inactive)', 'altos'),
            'all' => __('All plugins', 'altos'),
            'none' => __('No plugins left to add.', 'altos'),
            'noMatch' => __('No plugin matches.', 'altos'),
            /* translators: %s: request type, for example AJAX */
            'emptyWhitelist' => __('The %s whitelist is empty. Add at least one plugin or choose another mode.', 'altos'),
            'confirmTitle' => __('Turn on the whitelist?', 'altos'),
            /* translators: %s: list of request types, for example AJAX, REST API */
            'confirmText' => __('Only the listed plugins, ALTOS and the plugins they depend on will load during %s requests. Plugins missing from the list stop working there.', 'altos'),
            'confirmButton' => __('Save with whitelist', 'altos'),
            'armTitle' => __('Turn on the blacklist?', 'altos'),
            /* translators: 1: request type, for example Cron, 2: plugin names */
            'armText' => __('From now on %1$s requests skip the plugins in the block list: %2$s. Remove any you still need before you save.', 'altos'),
            'armButton' => __('Save with blacklist', 'altos'),
            'conflictTitle' => __('Changed somewhere else', 'altos'),
            'reload' => __('Reload page', 'altos'),
            'loadAll' => __('Load all', 'altos'),
            /* translators: %s: plugin names */
            'adds' => __('Adds %s', 'altos'),
            'noneKnown' => __('None', 'altos'),
            'edit' => __('Edit', 'altos'),
            'removeKnown' => __('Remove', 'altos'),
            /* translators: %s: action or namespace pattern */
            'editLabel' => __('Edit exception %s', 'altos'),
            /* translators: %s: action or namespace pattern */
            'removeLabel' => __('Remove exception %s', 'altos'),
            'addTitle' => __('Add exception', 'altos'),
            'editTitle' => __('Edit exception', 'altos'),
            'patternRequired' => __('Enter an action or namespace.', 'altos'),
            'patternInvalid' => __('Use only letters, numbers, _ - . / and * as a wildcard.', 'altos'),
            'patternTaken' => __('This exception is already listed. Edit it instead.', 'altos'),
            'pluginsRequired' => __('Choose at least one plugin, or Load all plugins.', 'altos'),
            /* translators: %d: most exceptions per request type */
            'tooMany' => __('A request type can have at most %d exceptions.', 'altos'),
        ];
    }

    /**
     * List items of the exceptions of a type: pattern, effect, Edit and Remove. The page script builds the same
     * markup (view-request-types.js, knownItems()).
     *
     * @param array<int,array{pattern:string,plugins:string[]}> $known    Exceptions.
     * @param array<string,string>                               $names    Active plugins, file => name.
     * @param array<string,mixed>                                $text     Texts of the view model.
     */
    public static function known_items(array $known, array $names, array $text): string {
        if (!$known) {
            return '<li class="altos-rt-known__none" data-rt-known-none>' . esc_html((string) ($text['noneKnown'] ?? '')) . '</li>';
        }
        $html = '';
        foreach ($known as $i => $item) {
            $pattern = (string) $item['pattern'];
            $files = (array) $item['plugins'];
            if (in_array('*', $files, true)) {
                $effect = (string) ($text['loadAll'] ?? '');
            } else {
                $labels = [];
                foreach ($files as $file) {
                    $labels[] = $names[(string) $file] ?? (string) $file;
                }
                $effect = sprintf((string) ($text['adds'] ?? '%s'), implode(', ', $labels));
            }
            $html .= '<li class="altos-rt-known__item" data-rt-known-index="' . esc_attr((string) $i) . '">'
                . '<code>' . esc_html($pattern) . '</code>'
                . '<span class="altos-rt-known__end"><span class="altos-rt-known__effect">' . esc_html($effect) . '</span>'
                . '<span class="altos-rt-known__acts">'
                . '<button type="button" class="altos-rt-known__btn" data-rt-known-edit="' . esc_attr((string) $i) . '" aria-label="' . esc_attr(sprintf((string) ($text['editLabel'] ?? '%s'), $pattern)) . '" title="' . esc_attr((string) ($text['edit'] ?? '')) . '">' . ALTOS_UI_Icons::icon('pencil') . '</button>'
                . '<button type="button" class="altos-rt-known__btn" data-rt-known-remove="' . esc_attr((string) $i) . '" aria-label="' . esc_attr(sprintf((string) ($text['removeLabel'] ?? '%s'), $pattern)) . '" title="' . esc_attr((string) ($text['removeKnown'] ?? '')) . '">' . ALTOS_UI_Icons::icon('trash') . '</button>'
                . '</span></span></li>';
        }
        return $html;
    }

    /**
     * Inline icons of this page that the shared sprite does not have (request type tiles, the info shield,
     * the dependency branch), drawn as in the design. The page script draws the branch the same way.
     */
    public static function svg(string $name, int $size, float $stroke): string {
        $paths = [
            'ajax' => 'M4 7h14M15 4l3 3-3 3M20 17H6M9 14l-3 3 3 3',
            'rest' => 'M8 4H6a2 2 0 0 0-2 2v4l-2 2 2 2v4a2 2 0 0 0 2 2h2M16 4h2a2 2 0 0 1 2 2v4l2 2-2 2v4a2 2 0 0 1-2 2h-2',
            'cron' => 'M12 3a9 9 0 1 0 0 18a9 9 0 1 0 0-18zM12 7v5l3 2',
            'cli' => 'M4 6l6 6-6 6M12 18h8',
            'shield' => 'M12 3l8 3v6c0 4.5-3.4 8.3-8 9-4.6-.7-8-4.5-8-9V6z',
            'branch' => 'M6 3v12M18 3a3 3 0 1 0 0 6a3 3 0 1 0 0-6zM6 15a3 3 0 1 0 0 6a3 3 0 1 0 0-6zM18 9a9 9 0 0 1-9 9',
        ];
        if (!isset($paths[$name])) {
            return '';
        }
        return '<svg aria-hidden="true" focusable="false" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="' . esc_attr((string) $stroke) . '" stroke-linecap="round" stroke-linejoin="round"><path d="' . $paths[$name] . '"></path></svg>';
    }

    /**
     * Locale formatted number.
     */
    public static function number(float $value, int $decimals = 0): string {
        return function_exists('number_format_i18n') ? (string) number_format_i18n($value, $decimals) : number_format($value, $decimals);
    }

    /**
     * Numbers on the right of a card header: requests per day (estimated from the sampled requests and the
     * sampling rate) or the last run for WP-CLI, over the average plugin load time, or "not filtered" in Load all.
     * The sample count, rate and dates go to the title.
     *
     * @param array<string,mixed>|null $perf Sampled performance of the type (performance()).
     * @return array{top:string,sub:string,ok:bool,title:string}
     */
    public static function perf_summary(string $type, ?array $perf, string $mode): array {
        $filtered = $mode !== 'passthrough';
        $not = __('not filtered', 'altos');
        if ($perf === null) {
            return ['top' => __('No samples yet', 'altos'), 'sub' => $filtered ? '' : $not, 'ok' => false, 'title' => ''];
        }
        /* translators: %s: average plugin load time in milliseconds */
        $ms = sprintf(__('%s ms', 'altos'), self::number((float) $perf['avg_ms'], 1));
        if ($type === 'cli') {
            $ago = (string) ($perf['ago'] ?? '');
            /* translators: %s: time since the last command, for example 2 days */
            $top = $ago !== '' ? sprintf(__('Last run %s ago', 'altos'), $ago) : __('Last run', 'altos');
        } else {
            $count = self::number((float) $perf['per_day']) . (!empty($perf['capped']) ? '+' : '');
            /* translators: %s: estimated number of requests or cron runs per day */
            $top = sprintf($type === 'cron' ? __('%s runs / day', 'altos') : __('%s / day', 'altos'), $count);
        }
        $title = sprintf(
            /* translators: 1: number of sampled requests, 2: sampling rate in percent, 3: average plugin load time, 4: first sample time, 5: last sample time */
            __('Estimated from %1$s sampled requests (%2$s %% sampled), average plugin load %3$s, from %4$s to %5$s.', 'altos'),
            self::number((float) $perf['samples']),
            self::number((float) $perf['rate'] * 100, $perf['rate'] * 100 < 1 ? 1 : 0),
            $ms,
            (string) $perf['first'],
            (string) $perf['last']
        );
        return ['top' => $top, 'sub' => $filtered ? $ms : $not, 'ok' => $filtered, 'title' => $title];
    }

    // -- Data sources -----------------------------------------------------------

    /**
     * Default rules of the core (known actions and namespaces), [] when the core is not loaded.
     */
    private static function default_rules(): array {
        if (class_exists('SAPM_Core') && method_exists('SAPM_Core', 'init')) {
            $defaults = SAPM_Core::init()->get_default_request_type_rules();
            return is_array($defaults) ? $defaults : [];
        }
        return [];
    }

    /**
     * Plugin file of ALTOS itself (always loads, never listed).
     */
    private static function self_plugin(): string {
        if (defined('SAPM_PLUGIN_FILE') && function_exists('plugin_basename')) {
            return (string) plugin_basename(SAPM_PLUGIN_FILE);
        }
        return 'altos/altos.php';
    }

    /**
     * Active plugins without third-party filters, network-activated ones included.
     *
     * @return string[]
     */
    private static function active_plugins(): array {
        $active = [];
        if (class_exists('SAPM_Core') && method_exists('SAPM_Core', 'init')) {
            $core = SAPM_Core::init();
            $active = (array) $core->get_active_plugins_raw();
            if (method_exists($core, 'get_sitewide_plugins_raw')) {
                $active = array_merge($active, array_keys((array) $core->get_sitewide_plugins_raw()));
            }
        } else {
            $active = (array) get_option('active_plugins', []);
        }
        return array_values(array_unique(array_filter(array_map('strval', $active))));
    }

    /**
     * Installed plugin names, file => name.
     *
     * @return array<string,string>
     */
    private static function plugin_names(): array {
        if (!function_exists('get_plugins') && is_readable(ABSPATH . 'wp-admin/includes/plugin.php')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        if (!function_exists('get_plugins')) {
            return [];
        }
        $names = [];
        foreach ((array) get_plugins() as $file => $plugin) {
            $names[(string) $file] = isset($plugin['Name']) && $plugin['Name'] !== '' ? (string) $plugin['Name'] : (string) $file;
        }
        return $names;
    }

    /**
     * @param mixed $value
     * @return string[]
     */
    private static function plugin_list($value): array {
        if (!is_array($value)) {
            return [];
        }
        return array_values(array_unique(array_filter(array_map('strval', array_filter($value, 'is_scalar')), 'strlen')));
    }

    /**
     * Dependency map restricted to active plugins (child => parents), as the whitelist filter of the core
     * uses it (SAPM_Core::get_request_type_whitelist_keep), plus the conservative fallback without a map.
     *
     * @param string[] $active Active plugin files.
     * @return array{map:array<string,string[]>,usable:bool,cascade:bool,parents:string[]}
     */
    private static function dependency_info(array $active): array {
        $out = ['map' => [], 'usable' => true, 'cascade' => true, 'parents' => []];
        if (!class_exists('SAPM_Dependencies')) {
            return $out;
        }
        $deps = SAPM_Dependencies::init();
        $is_active = array_fill_keys($active, true);
        foreach ((array) $deps->get_dependency_map() as $child => $parents) {
            $child = (string) $child;
            if (!isset($is_active[$child])) {
                continue;
            }
            $kept = array_values(array_filter(array_map('strval', (array) $parents), static function ($parent) use ($is_active) {
                return isset($is_active[$parent]);
            }));
            if ($kept) {
                $out['map'][$child] = $kept;
            }
        }
        $out['usable'] = method_exists($deps, 'has_usable_map') ? (bool) $deps->has_usable_map() : !empty($out['map']);
        $out['cascade'] = method_exists($deps, 'is_cascade_enabled') ? (bool) $deps->is_cascade_enabled() : true;
        foreach (array_keys((array) SAPM_Dependencies::get_parent_plugins()) as $parent) {
            if (isset($is_active[(string) $parent])) {
                $out['parents'][] = (string) $parent;
            }
        }
        return $out;
    }

    /**
     * Plugins the core keeps in Whitelist mode besides the listed ones: active parents of the listed plugins
     * (transitively), or every active well-known parent when no dependency map exists yet. ALTOS is left out.
     *
     * @param string[]                $allow   Whitelisted plugins.
     * @param array<string,string[]>  $map     Dependency map of active plugins (child => parents).
     * @param string[]                $active  Active plugins.
     * @param bool                    $usable  Whether a dependency map exists.
     * @param string[]                $parents Active well-known parents (fallback without a map).
     * @return string[]
     */
    public static function auto_added(array $allow, array $map, array $active, bool $usable, array $parents, string $self): array {
        $is_active = array_fill_keys($active, true);
        $keep = array_fill_keys(array_values(array_filter($allow, static function ($file) use ($is_active) {
            return isset($is_active[$file]);
        })), true);
        $keep[$self] = true;
        $added = [];
        if (!$usable) {
            foreach ($parents as $parent) {
                if (!isset($keep[$parent]) && isset($is_active[$parent])) {
                    $keep[$parent] = true;
                    $added[] = $parent;
                }
            }
        }
        $queue = array_keys($keep);
        while ($queue) {
            $plugin = (string) array_pop($queue);
            foreach ($map[$plugin] ?? [] as $parent) {
                if (!isset($keep[$parent]) && isset($is_active[$parent])) {
                    $keep[$parent] = true;
                    $added[] = $parent;
                    $queue[] = $parent;
                }
            }
        }
        return array_values(array_diff($added, [$self]));
    }

    /**
     * Add-ons the cascade blocks with the blacklisted plugins (SAPM_Dependencies::compute_cascade):
     * an active plugin goes when any of its parents is blocked.
     *
     * @param string[]               $block Blacklisted plugins.
     * @param array<string,string[]> $map   Dependency map of active plugins.
     * @return string[]
     */
    public static function cascade_blocked(array $block, array $map, string $self): array {
        $blocked = array_fill_keys($block, true);
        $added = [];
        do {
            $more = false;
            foreach ($map as $child => $parents) {
                $child = (string) $child;
                if (isset($blocked[$child]) || $child === $self) {
                    continue;
                }
                foreach ($parents as $parent) {
                    if (isset($blocked[$parent])) {
                        $blocked[$child] = true;
                        $added[] = $child;
                        $more = true;
                        break;
                    }
                }
            }
        } while ($more);
        return $added;
    }

    /**
     * Sampled performance per request type from the legacy sampling table
     * (the data of sapm_get_request_type_performance), null for a type without samples.
     *
     * @return array<string,array{samples:int,triggers:int,avg_ms:float,last:string}>
     */
    private static function performance(): array {
        if (!class_exists('SAPM_Database') || !method_exists('SAPM_Database', 'get_sampling_data_formatted')) {
            return [];
        }
        // Same rate as SAPM_Core::maybe_enable_request_type_sampling() (REQUEST_TYPE_SAMPLING_RATE, filterable).
        $rate = defined('SAPM_FORCE_SAMPLING') && SAPM_FORCE_SAMPLING ? 1.0 : (float) apply_filters('sapm_request_type_sampling_rate', 0.10);
        $rate = $rate > 0 ? min(1.0, $rate) : 0.10;
        $now = function_exists('current_time') ? (int) strtotime((string) current_time('mysql')) : time();
        $out = [];
        foreach ((array) SAPM_Database::get_sampling_data_formatted() as $type => $triggers) {
            $type = (string) $type;
            if (!in_array($type, self::TYPES, true) || !is_array($triggers)) {
                continue;
            }
            $samples = 0;
            $weighted = 0.0;
            $first = '';
            $last = '';
            $per_day = 0.0;
            $capped = false;
            foreach ($triggers as $row) {
                $n = (int) ($row['samples'] ?? 0);
                $ms = (float) ($row['avg_total_ms'] ?? 0);
                $samples += $n;
                $weighted += $ms * $n;
                $seen = (string) ($row['last_sample'] ?? '');
                $since = (string) ($row['first_sample'] ?? $seen);
                if ($seen > $last) {
                    $last = $seen;
                }
                if ($since !== '' && ($first === '' || $since < $first)) {
                    $first = $since;
                }
                // Requests per day of the trigger: samples over the sampled days, scaled by the sampling rate.
                // The store keeps at most SAMPLES_CAP samples per trigger, so a full trigger is a lower bound.
                $span = max(1.0, ((int) strtotime($seen) - (int) strtotime($since)) / 86400);
                $per_day += $n / $rate / $span;
                if ($n >= self::SAMPLES_CAP) {
                    $capped = true;
                }
            }
            if ($samples <= 0) {
                continue;
            }
            $ts = (int) strtotime($last);
            $out[$type] = [
                'samples' => $samples,
                'triggers' => count($triggers),
                'avg_ms' => round($weighted / $samples, 1),
                'first' => substr($first, 0, 10),
                'last' => substr($last, 0, 10),
                'per_day' => (int) round($per_day),
                'capped' => $capped,
                'rate' => $rate,
                'ago' => $ts > 0 && function_exists('human_time_diff') ? (string) human_time_diff($ts, max($ts, $now)) : '',
            ];
        }
        return $out;
    }

    /**
     * Active plugins with scheduled WP-Cron events and how many events each has, most first. A hook belongs
     * to the plugin whose file registers its callback; a hook without a callback in this request is matched by
     * the plugin folder as its prefix (woocommerce_cleanup_sessions to WooCommerce). WordPress core hooks and
     * unknown hooks are left out.
     *
     * @param string[]             $active Active plugin files.
     * @param array<string,string> $names  Plugin names, file => name.
     * @return array<int,array{file:string,name:string,count:int}>
     */
    public static function scheduled_plugins(array $active, array $names): array {
        if (!function_exists('_get_cron_array')) {
            return [];
        }
        $crons = _get_cron_array();
        if (!is_array($crons) || !$crons) {
            return [];
        }
        $per_hook = [];
        foreach ($crons as $hooks) {
            if (!is_array($hooks)) {
                continue;
            }
            foreach ($hooks as $hook => $events) {
                $per_hook[(string) $hook] = ($per_hook[(string) $hook] ?? 0) + (is_array($events) ? count($events) : 1);
            }
        }
        $by_dir = [];
        foreach ($active as $file) {
            $file = (string) $file;
            $dir = strpos($file, '/') !== false ? substr($file, 0, (int) strpos($file, '/')) : basename($file, '.php');
            $by_dir[strtolower($dir)] = $file;
        }
        $root = defined('WP_PLUGIN_DIR') ? strtolower(str_replace('\\', '/', (string) WP_PLUGIN_DIR)) . '/' : '';
        $counts = [];
        foreach ($per_hook as $hook => $count) {
            $file = self::hook_plugin($hook, $by_dir, $root);
            if ($file !== '') {
                $counts[$file] = ($counts[$file] ?? 0) + $count;
            }
        }
        arsort($counts);
        $out = [];
        foreach (array_slice($counts, 0, self::SCHEDULED_MAX, true) as $file => $count) {
            $out[] = ['file' => (string) $file, 'name' => $names[$file] ?? (string) $file, 'count' => (int) $count];
        }
        return $out;
    }

    /**
     * Plugin file of a cron hook, '' when unknown (see scheduled_plugins()).
     *
     * @param array<string,string> $by_dir Plugin folder (lower case) => plugin file.
     */
    private static function hook_plugin(string $hook, array $by_dir, string $root): string {
        global $wp_filter;
        if ($root !== '' && isset($wp_filter[$hook]) && is_object($wp_filter[$hook]) && isset($wp_filter[$hook]->callbacks) && is_array($wp_filter[$hook]->callbacks)) {
            foreach ($wp_filter[$hook]->callbacks as $callbacks) {
                foreach ((array) $callbacks as $cb) {
                    $path = self::callback_file($cb['function'] ?? null);
                    if ($path === '' || strpos($path, $root) !== 0) {
                        continue;
                    }
                    $rel = substr($path, strlen($root));
                    $dir = strpos($rel, '/') !== false ? substr($rel, 0, (int) strpos($rel, '/')) : basename($rel, '.php');
                    if (isset($by_dir[$dir])) {
                        return $by_dir[$dir];
                    }
                }
            }
        }
        $hook = strtolower($hook);
        $best = '';
        $len = 0;
        foreach ($by_dir as $dir => $file) {
            foreach (array_unique([$dir, str_replace('-', '_', $dir)]) as $prefix) {
                if (strlen($prefix) > $len && strlen($prefix) >= 3 && ($hook === $prefix || strpos($hook, $prefix . '_') === 0)) {
                    $best = $file;
                    $len = strlen($prefix);
                }
            }
        }
        return $best;
    }

    /**
     * File that defines a callback (normalized, lower case), '' when it cannot be told.
     *
     * @param mixed $cb
     */
    private static function callback_file($cb): string {
        try {
            if (is_string($cb) && strpos($cb, '::') !== false) {
                $cb = explode('::', $cb, 2);
            }
            if (is_array($cb) && count($cb) === 2 && (is_object($cb[0]) || (is_string($cb[0]) && class_exists($cb[0]))) && is_string($cb[1])) {
                $ref = new ReflectionMethod($cb[0], $cb[1]);
            } elseif ($cb instanceof Closure || (is_string($cb) && function_exists($cb))) {
                $ref = new ReflectionFunction($cb);
            } elseif (is_object($cb) && method_exists($cb, '__invoke')) {
                $ref = new ReflectionMethod($cb, '__invoke');
            } else {
                return '';
            }
            $file = $ref->getFileName();
            return is_string($file) ? strtolower(str_replace('\\', '/', $file)) : '';
        } catch (ReflectionException $e) {
            return '';
        }
    }

    // -- Markup ------------------------------------------------------------------

    /**
     * List items of one plugin list: removable chips of the listed plugins, then the chips added
     * automatically (dependencies in Whitelist mode, add-ons in Blacklist mode). The page script builds
     * the same markup after every change (view-request-types.js, chipItems()).
     *
     * @param string               $kind     allow or block.
     * @param string[]             $files    Listed plugins.
     * @param string[]             $auto     Plugins added automatically.
     * @param array<string,string> $names    Active plugins, file => name.
     * @param array<string,string> $inactive Listed plugins that are not active, file => name.
     * @param array<string,mixed>  $text     Texts of the view model.
     */
    public static function chip_items(string $kind, array $files, array $auto, array $names, array $inactive, array $text): string {
        $html = '';
        foreach ($files as $file) {
            $is_active = isset($names[$file]);
            $name = $file === '*' ? (string) $text['all'] : ($names[$file] ?? ($inactive[$file] ?? $file));
            $html .= '<li class="altos-rt-chip" data-rt-kind="' . esc_attr($kind) . '" data-rt-file="' . esc_attr($file) . '">'
                . '<span class="altos-trunc">' . esc_html($name) . '</span>'
                . (!$is_active && $file !== '*' ? '<span class="altos-rt-chip__tag">' . esc_html((string) $text['inactive']) . '</span>' : '')
                . '<button type="button" class="altos-rt-chip__x" data-rt-remove="' . esc_attr($file) . '" aria-label="' . esc_attr(sprintf((string) $text['remove'], $name)) . '">'
                . ALTOS_UI_Icons::icon('x') . '</button></li>';
        }
        $tag = $kind === 'allow' ? (string) $text['dependency'] : (string) $text['addon'];
        $title = $kind === 'allow' ? (string) $text['dependencyTitle'] : (string) $text['addonTitle'];
        foreach ($auto as $file) {
            $html .= '<li class="altos-rt-chip altos-rt-chip--auto" data-rt-kind="' . esc_attr($kind) . '" title="' . esc_attr($title) . '">'
                . self::svg('branch', 13, 2)
                . '<span class="altos-trunc">' . esc_html($names[$file] ?? $file) . '</span>'
                . '<span class="altos-rt-chip__tag">' . esc_html($tag) . '</span></li>';
        }
        return $html;
    }

    // -- Save ----------------------------------------------------------------------

    /**
     * Save changes of the request type rules. Changes are path operations
     * [{"path": ["ajax", "_mode"], "value": "blacklist"}, {"path": ["rest", "default_plugins"], "value": [...]}].
     *
     * @return array|WP_Error
     */
    public function save() {
        $result = ALTOS_UI_Store::save_request(self::OPTION, [$this, 'sanitize'], [
            'default' => [],
            'keys' => self::TYPES,
            'max_depth' => 2,
            'note' => 'Request types',
        ]);
        if (is_array($result)) {
            $result['message'] = __('Request type rules saved.', 'altos');
        }
        return $result;
    }

    /**
     * Clean the merged rules with the logic of the legacy handler, then refuse an empty whitelist of a type
     * this save touches (an empty whitelist would load only ALTOS and the parents of nothing).
     *
     * @param mixed $merged  Stored rules with the changes applied.
     * @param mixed $current Stored rules before the changes.
     * @param array $changes Changes sent by the page.
     * @return array|WP_Error
     */
    public function sanitize($merged, $current, array $changes) {
        $merged = is_array($merged) ? $merged : [];
        $defaults = self::default_rules();
        $clean = SAPM_Admin::sanitize_request_type_rules($merged, $defaults);
        // The shared sanitizer always writes the default exceptions; keep the edited (or stored) ones instead.
        foreach (self::KNOWN_KEYS as $type => $key) {
            if (!isset($clean[$type]) || !isset($merged[$type]) || !is_array($merged[$type]) || !array_key_exists($key, $merged[$type])) {
                continue;
            }
            $known = self::sanitize_known($type, $merged[$type][$key], self::known_changed($changes, $type, $key));
            if (is_wp_error($known)) {
                return $known;
            }
            $clean[$type][$key] = $known;
        }
        $self = self::self_plugin();
        $info = self::type_info();
        // A protected plugin always loads: refuse a new Block of it (a Block stored earlier is ignored by the loader).
        $newly_blocked = [];
        foreach (self::changed_types($changes) as $type) {
            if (($clean[$type]['_mode'] ?? '') === 'blacklist') {
                $before = is_array($current) && ($current[$type]['_mode'] ?? '') === 'blacklist' ? (array) ($current[$type]['disabled_plugins'] ?? []) : [];
                $newly_blocked = array_merge($newly_blocked, array_diff((array) ($clean[$type]['disabled_plugins'] ?? []), $before));
            }
        }
        if ($newly_blocked && method_exists('SAPM_Database', 'protected_block_error') && ($protected = SAPM_Database::protected_block_error($newly_blocked))) {
            return $protected;
        }
        foreach (self::changed_types($changes) as $type) {
            if (($clean[$type]['_mode'] ?? '') !== 'whitelist') {
                continue;
            }
            $allowed = array_diff($clean[$type]['default_plugins'] ?? [], [$self]);
            if (!$allowed) {
                return new WP_Error(
                    'empty_whitelist',
                    /* translators: %s: request type, for example AJAX */
                    sprintf(__('The %s whitelist is empty. Add at least one plugin or choose another mode.', 'altos'), $info[$type]['label'] ?? $type),
                    ['status' => 422, 'type' => $type]
                );
            }
        }
        return $clean;
    }

    /**
     * Clean the exceptions of a type. Accepts the stored map (pattern => ['enabled' => files] or pattern => files)
     * and the list the page sends ([{pattern, plugins}]). Returns the stored map in the same order.
     * With $strict (the save changed this list) a bad entry is refused with HTTP 422, otherwise it is dropped.
     *
     * @param string $type   ajax or rest.
     * @param mixed  $raw    Exceptions.
     * @param bool   $strict Refuse instead of dropping.
     * @return array<string,array{enabled:string[]}>|WP_Error
     */
    public static function sanitize_known(string $type, $raw, bool $strict) {
        $info = self::type_info();
        if (!is_array($raw)) {
            return $strict ? self::known_error(__('The exceptions could not be read. Reload the page and try again.', 'altos'), $type) : [];
        }
        $items = [];
        foreach ($raw as $key => $value) {
            if (is_array($value) && array_key_exists('pattern', $value)) {
                $items[] = [$value['pattern'], $value['plugins'] ?? null];
            } else {
                $items[] = [$key, is_array($value) && array_key_exists('enabled', $value) ? $value['enabled'] : $value];
            }
        }
        if (count($items) > self::KNOWN_MAX) {
            if ($strict) {
                /* translators: %d: most exceptions per request type */
                return self::known_error(sprintf(__('A request type can have at most %d exceptions.', 'altos'), self::KNOWN_MAX), $type);
            }
            $items = array_slice($items, 0, self::KNOWN_MAX);
        }
        $out = [];
        foreach ($items as $item) {
            list($pattern, $files) = $item;
            $pattern = is_scalar($pattern) ? trim((string) $pattern) : '';
            if ($type === 'rest') {
                $pattern = trim($pattern, '/');
            }
            $plugins = self::known_plugins($files);
            $error = '';
            if (!preg_match(self::KNOWN_PATTERNS[$type] ?? '/^$/', $pattern)) {
                /* translators: %s: Action or Namespace */
                $error = sprintf(__('%s: use only letters, numbers, _ - . / and * as a wildcard.', 'altos'), $info[$type]['pattern'] ?? $type);
            } elseif (isset($out[$pattern])) {
                /* translators: %s: action or namespace pattern */
                $error = sprintf(__('The exception %s is listed twice.', 'altos'), $pattern);
            } elseif ($plugins === null) {
                /* translators: %s: action or namespace pattern */
                $error = sprintf(__('The exception %s needs at least one plugin, or Load all plugins.', 'altos'), $pattern);
            }
            if ($error !== '') {
                if ($strict) {
                    return self::known_error($error, $type);
                }
                continue;
            }
            $out[$pattern] = ['enabled' => $plugins];
        }
        return $out;
    }

    /**
     * Plugin files of an exception: ['*'] for all plugins, else unique plugin basenames. Null when none is valid
     * or any file is not a plugin basename.
     *
     * @param mixed $files
     * @return string[]|null
     */
    private static function known_plugins($files): ?array {
        if (!is_array($files) || !$files) {
            return null;
        }
        $out = [];
        foreach ($files as $file) {
            if (!is_string($file)) {
                return null;
            }
            $file = trim($file);
            if ($file === '*') {
                return ['*'];
            }
            if (strpos($file, '..') !== false || !preg_match('#^([A-Za-z0-9_.\-]+/)?[A-Za-z0-9_.\-]+\.php$#', $file)) {
                return null;
            }
            $out[$file] = true;
        }
        return array_keys($out);
    }

    private static function known_error(string $message, string $type): WP_Error {
        return new WP_Error('invalid_exception', $message, ['status' => 422, 'type' => $type]);
    }

    /**
     * Whether the changes set the exceptions of a type (path [type, key], [type] or the top-level key type).
     */
    private static function known_changed(array $changes, string $type, string $key): bool {
        foreach ($changes as $name => $op) {
            if (is_array($op) && isset($op['path']) && is_array($op['path'])) {
                $path = array_values($op['path']);
                if (($path[0] ?? null) === $type && (count($path) === 1 || ($path[1] ?? null) === $key)) {
                    return true;
                }
            } elseif ($name === $type) {
                return true;
            }
        }
        return false;
    }

    /**
     * Types named in the changes (first path segment or top-level key).
     *
     * @return string[]
     */
    private static function changed_types(array $changes): array {
        $types = [];
        foreach ($changes as $key => $op) {
            if (is_array($op) && isset($op['path']) && is_array($op['path']) && $op['path']) {
                $types[] = (string) reset($op['path']);
            } elseif (is_string($key)) {
                $types[] = $key;
            }
        }
        return array_values(array_intersect(self::TYPES, $types));
    }
}

ALTOS_UI_Page::register(new ALTOS_Page_Request_Types());
