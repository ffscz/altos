<?php
/**
 * ALTOS page: Dependencies and safety (view tools, first section).
 *
 * Read only view of the safety guards, the protected plugins and the dependency map of SAPM_Dependencies,
 * plus one action: rebuild the dependency map through the class's own lock-protected build.
 *
 * @package ALTOS
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('SAPM_Dependencies', false)) {
    require_once SAPM_PLUGIN_DIR . 'includes/class-sapm-dependencies.php';
}
if (!class_exists('ALTOS_Menu_Snapshot', false)) {
    require_once SAPM_PLUGIN_DIR . 'includes/class-altos-menu-snapshot.php';
}
if (!class_exists('ALTOS_Safety_Check', false)) {
    require_once SAPM_PLUGIN_DIR . 'includes/admin-ui/class-altos-safety-check.php';
}

final class ALTOS_Page_Dependencies extends ALTOS_UI_Page {

    public const REBUILD_ACTION = 'altos_dependencies_rebuild';
    public const PROTECT_ACTION = 'altos_dependencies_protect';
    public const CHECK_ACTION = 'altos_dependencies_safety_check';
    public const SNAPSHOT_ACTION = 'altos_dependencies_menu_rebuild';

    /** Most issues listed in the safety check result; the rest are counted. */
    private const ISSUES_SHOWN = 25;

    /** Same as SAPM_Database::PROTECTED_OPTION and DEFAULT_PROTECTED (the page works without that class loaded). */
    private const PROTECTED_OPTION = 'sapm_protected_plugins';
    private const DEFAULT_PROTECTED = ['zizi-cache/zizi-cache.php'];

    private static function self_file(): string {
        if (class_exists('SAPM_Database') && method_exists('SAPM_Database', 'self_basename')) {
            return SAPM_Database::self_basename();
        }
        return defined('SAPM_PLUGIN_FILE') && function_exists('plugin_basename') ? (string) plugin_basename(SAPM_PLUGIN_FILE) : 'altos/altos.php';
    }

    /**
     * Protected plugins as the loader reads them, plugin => true.
     */
    private static function protected_set(): array {
        if (class_exists('SAPM_Database') && method_exists('SAPM_Database', 'get_protected_plugins')) {
            return SAPM_Database::get_protected_plugins();
        }
        $saved = get_option(self::PROTECTED_OPTION, null);
        $set = [self::self_file() => true];
        foreach (is_array($saved) ? $saved : [] as $plugin) {
            if (is_string($plugin) && $plugin !== '') {
                $set[$plugin] = true;
            }
        }
        return $set;
    }

    /** Option of the stored map (owned by SAPM_Dependencies, read here only for its build time and fingerprint). */
    private const MAP_OPTION = 'sapm_dependency_map';

    /** @var array<string,array>|null get_plugins() of this request */
    private $plugins = null;

    public function id(): string {
        return 'dependencies';
    }

    public function view(): string {
        return 'tools';
    }

    public function sections(): array {
        return ['' => __('Dependencies', 'altos')];
    }

    public function title(): string {
        return __('Dependencies & safety', 'altos');
    }

    /** Top bar (design 08): Run safety check, its result replaces the strip under the page header. */
    public function topbar_actions(string $section, array $data): array {
        return [[
            'label' => __('Run safety check', 'altos'),
            'variant' => 'primary',
            'icon' => 'top-shield',
            'attrs' => ['data-altos-deps-check' => '1', 'aria-controls' => 'altos-deps-check'],
        ]];
    }

    public function ajax_actions(): array {
        return [
            self::REBUILD_ACTION => [$this, 'rebuild'],
            self::PROTECT_ACTION => [$this, 'protect'],
            self::CHECK_ACTION => [$this, 'safety_check'],
            self::SNAPSHOT_ACTION => [$this, 'rebuild_menu_snapshot'],
        ];
    }

    public function data(string $section = ''): array {
        return [
            'map' => $this->map_data(),
            'guards' => $this->guards(),
            'protected' => $this->protected_plugins(),
            'safety' => ALTOS_Safety_Check::run(),
            'rebuildAction' => self::REBUILD_ACTION,
            'protectAction' => self::PROTECT_ACTION,
            'checkAction' => self::CHECK_ACTION,
            'snapshotAction' => self::SNAPSHOT_ACTION,
            'texts' => [
                'unprotect' => __('Rules can block or defer this plugin again after the protection is removed.', 'altos'),
            ],
            'versions' => [
                self::PROTECTED_OPTION => ALTOS_UI_Store::version_of(self::PROTECTED_OPTION, self::protected_default()),
            ],
        ];
    }

    // -- Protected plugins (N10) -------------------------------------------------------

    /**
     * Value of sapm_protected_plugins on an install without the option: only ALTOS, as SAPM_Database reads it (new
     * installs store the defaults on activation, see SAPM_Database::persist_protected_defaults()).
     *
     * @return string[]
     */
    public static function protected_default(): array {
        return [self::self_file()];
    }

    /**
     * Add or remove one protected plugin: changes {"add": "dir/file.php"} or {"remove": "dir/file.php"} with the
     * version of sapm_protected_plugins. Returns the new card markup.
     *
     * @return array|WP_Error
     */
    public function protect() {
        $result = ALTOS_UI_Store::save_request(self::PROTECTED_OPTION, [$this, 'sanitize_protected'], [
            'default' => self::protected_default(),
            'keys' => ['add', 'remove'],
            'max_depth' => 1,
            'autoload' => true,
            'note' => 'Protected plugins',
        ]);
        if (!is_array($result)) {
            return $result;
        }
        $this->plugins = null;
        $result['html'] = $this->protected_html($this->protected_plugins());
        $result['message'] = __('Protected plugins saved.', 'altos');
        return $result;
    }

    /**
     * New list from the stored one and exactly one operation. ALTOS stays first and cannot be removed; only
     * installed plugins can be added.
     *
     * @param mixed $merged  Not used (the operation is applied to $current).
     * @param mixed $current Stored list.
     * @return array|WP_Error
     */
    public function sanitize_protected($merged, $current, array $changes) {
        $self = self::self_file();
        $list = [];
        foreach (is_array($current) ? $current : self::protected_default() as $plugin) {
            if (is_string($plugin) && self::valid_plugin_file($plugin) && !in_array($plugin, $list, true)) {
                $list[] = $plugin;
            }
        }
        if (count($changes) !== 1) {
            return new WP_Error('invalid', __('The request is not valid. Reload the page and try again.', 'altos'), ['status' => 400]);
        }
        $op = (string) key($changes);
        $plugin = reset($changes);
        if (!is_string($plugin) || !self::valid_plugin_file($plugin)) {
            return new WP_Error('invalid', __('Unknown plugin.', 'altos'), ['status' => 400]);
        }
        if ($op === 'add') {
            if (!$this->is_installed($plugin)) {
                return new WP_Error('invalid', __('Only installed plugins can be protected.', 'altos'), ['status' => 400]);
            }
            if (!in_array($plugin, $list, true)) {
                $list[] = $plugin;
            }
        } else {
            if ($plugin === $self || $plugin === 'altos/altos.php') {
                return new WP_Error('locked', __('ALTOS itself is always protected.', 'altos'), ['status' => 400]);
            }
            if (!in_array($plugin, $list, true)) {
                return new WP_Error('invalid', __('This plugin is not protected.', 'altos'), ['status' => 400]);
            }
            $list = array_values(array_diff($list, [$plugin]));
        }
        return array_values(array_unique(array_merge([$self], $list)));
    }

    private static function valid_plugin_file(string $plugin): bool {
        return $plugin !== '' && strlen($plugin) <= 200 && strpos($plugin, '..') === false
            && preg_match('#^[A-Za-z0-9_.\-]+(/[A-Za-z0-9_.\-]+)?\.php$#', $plugin) === 1;
    }

    // -- Safety check (N5) and menu snapshot (N13) -----------------------------------------

    /**
     * Run the safety check now (read only). Returns the result strip markup.
     *
     * @return array
     */
    public function safety_check(): array {
        $result = ALTOS_Safety_Check::run();
        $total = count($result['issues']);
        return [
            'html' => $this->safety_html($result),
            'counts' => $result['counts'],
            'message' => $total === 0
                ? __('Safety check passed, no problems found.', 'altos')
                /* translators: %d: number of problems */
                : sprintf(_n('Safety check found %d problem.', 'Safety check found %d problems.', $total, 'altos'), $total),
        ];
    }

    /**
     * Ask for a fresh menu snapshot. The admin menu exists only while a full admin page is built, so the
     * snapshot is captured on the next load of an ALTOS page; the page reloads right after this call.
     *
     * @return array|WP_Error
     */
    public function rebuild_menu_snapshot() {
        if (!ALTOS_Menu_Snapshot::request_rebuild()) {
            return new WP_Error('write_failed', __('The rebuild could not be requested. Try again.', 'altos'), ['status' => 500]);
        }
        return [
            'reload' => true,
            'message' => __('The menu snapshot is captured again while the page reloads.', 'altos'),
        ];
    }

    /**
     * Rebuild the dependency map now. Marks the stored map outdated and runs the build of SAPM_Dependencies,
     * which takes its own lock and never builds without it. Returns the new map card markup.
     *
     * @return array|WP_Error
     */
    public function rebuild() {
        $deps = SAPM_Dependencies::init();
        if (!$deps->is_cascade_enabled()) {
            return new WP_Error('cascade_off', __('The dependency cascade is turned off, so the map is not used or rebuilt.', 'altos'), ['status' => 409]);
        }
        SAPM_Dependencies::invalidate_cache();
        $deps->build_dependency_map(true);
        if ($deps->is_map_from_cache() || !$deps->has_usable_map()) {
            return new WP_Error('busy', __('Another request is rebuilding the map right now. Try again in a minute.', 'altos'), ['status' => 409]);
        }
        $this->plugins = null;
        return [
            'message' => __('Dependency map rebuilt.', 'altos'),
            'html' => $this->map_html($this->map_data()),
        ];
    }

    /**
     * Markup of the dependency map card (used by the template and by the rebuild action).
     */
    public function map_html(array $map): string {
        ob_start();
        $this->render_map($map);
        return (string) ob_get_clean();
    }

    // -- View model ------------------------------------------------------------------

    /**
     * Dependency map grouped by parent, with the source of every edge and the state of the stored map.
     */
    private function map_data(): array {
        $deps = SAPM_Dependencies::init();
        $cascade = $deps->is_cascade_enabled();
        $edges = $cascade ? $deps->get_dependency_map() : [];
        $sources = $cascade ? $deps->get_dependency_sources() : [];
        if (!$cascade) {
            $state = 'off';
        } elseif (!$deps->has_usable_map()) {
            $state = 'missing';
        } elseif ($deps->is_map_stale()) {
            $state = 'stale';
        } else {
            $state = 'ok';
        }

        $stored = get_option(self::MAP_OPTION, []);
        $stored = is_array($stored) ? $stored : [];
        $built = (int) ($stored['built'] ?? 0);

        $active = $this->active_plugins();
        $children_of = [];
        $count = 0;
        $manual = 0;
        foreach ($edges as $child => $parents) {
            $child = (string) $child;
            foreach ((array) $parents as $parent) {
                $parent = (string) $parent;
                $source = (string) ($sources[$child][$parent] ?? SAPM_Dependencies::SOURCE_DETECTED);
                $children_of[$parent][] = [
                    'file' => $child,
                    'name' => $this->plugin_name($child),
                    'active' => isset($active[$child]),
                    'source' => $source,
                ];
                $count++;
                if ($source === SAPM_Dependencies::SOURCE_MANUAL) {
                    $manual++;
                }
            }
        }

        $blocked = $this->admin_blocks(array_keys($children_of));
        $parents = [];
        foreach ($children_of as $parent => $children) {
            usort($children, static function ($a, $b) {
                return strcasecmp($a['name'], $b['name']);
            });
            $parents[] = [
                'file' => $parent,
                'name' => $this->plugin_name($parent),
                'installed' => $this->is_installed($parent),
                'active' => isset($active[$parent]),
                'blockedRules' => $blocked[$parent] ?? 0,
                'children' => $children,
            ];
        }
        usort($parents, static function ($a, $b) {
            return [$b['active'], count($b['children'])] <=> [$a['active'], count($a['children'])] ?: strcasecmp($a['name'], $b['name']);
        });

        return [
            'state' => $state,
            'built' => $built,
            'builtText' => $built > 0 ? $this->when($built) : '',
            'fingerprint' => substr(preg_replace('/[^a-f0-9]/', '', (string) ($stored['fingerprint'] ?? '')), 0, 8),
            'edges' => $count,
            'manual' => $manual,
            'parents' => $parents,
        ];
    }

    /**
     * Safety guards as the code implements them: key => [on, fixed (cannot be switched off in the UI), detail].
     */
    private function guards(): array {
        $snapshots = get_option(defined('SAPM_MENU_SNAPSHOT_OPTION') ? SAPM_MENU_SNAPSHOT_OPTION : ALTOS_Menu_Snapshot::OPTION, []);
        $snapshots = is_array($snapshots) ? $snapshots : [];
        $active = class_exists('SAPM_Core') ? ALTOS_Safety_Check::active_plugins(SAPM_Core::init()) : [];
        $snapshot = ALTOS_Menu_Snapshot::status($snapshots, $active, $this->installed_plugins());
        $captured = $snapshot['captured'];

        $frontend = get_option('sapm_frontend_settings', []);
        $frontend = is_array($frontend) ? $frontend : [];

        return [
            'cascade' => [
                'on' => SAPM_Dependencies::init()->is_cascade_enabled(),
                'fixed' => true,
            ],
            'menu' => [
                'on' => true,
                'fixed' => true,
                'captured' => $captured,
                'capturedText' => $captured > 0 ? $this->when($captured) : '',
                'plugins' => $snapshot['plugins'],
                'state' => $snapshot['state'],
                'added' => array_map([$this, 'plugin_name'], $snapshot['added']),
                'removed' => count($snapshot['removed']),
                'updated' => $snapshot['updated'],
                'pending' => $snapshot['pending'],
                'reason' => $snapshot['reason'],
            ],
            'builder' => ['on' => true, 'fixed' => true],
            'woocommerce' => [
                // Same default as SAPM_Frontend::is_wc_protection_enabled(): on unless saved as off.
                'on' => !array_key_exists('wc_protection', $frontend) || !empty($frontend['wc_protection']),
                'fixed' => false,
                'frontend' => !empty($frontend['enabled']),
            ],
            'self' => ['on' => true, 'fixed' => true],
            'safe_mode' => ['on' => true, 'fixed' => true],
        ];
    }

    /**
     * ALTOS itself (always loads) and the well-known parents (never deferred), plus the count of further
     * parents from the dependency map, which are never deferred either (SAPM_Dependencies::is_defer_unsafe()).
     */
    private function protected_plugins(): array {
        $reasons = [
            'woocommerce/woocommerce.php' => __('Extensions hook into it early', 'altos'),
            'elementor/elementor.php' => __('Add-ons and widgets need it on load', 'altos'),
            'elementor-pro/elementor-pro.php' => __('Add-ons extend it on load', 'altos'),
            'advanced-custom-fields/acf.php' => __('Field groups are registered on load', 'altos'),
            'advanced-custom-fields-pro/acf.php' => __('Field groups are registered on load', 'altos'),
        ];
        $self = self::self_file();
        $list = [[
            'file' => $self,
            'name' => 'ALTOS',
            'reason' => __('Runs the rules', 'altos'),
            'kind' => 'always',
            'installed' => true,
            'removable' => false,
        ]];
        $user = [];
        foreach (array_keys(self::protected_set()) as $file) {
            $file = (string) $file;
            if ($file === $self || $file === 'altos/altos.php') {
                continue;
            }
            $user[$file] = true;
            $list[] = [
                'file' => $file,
                'name' => $this->plugin_name($file),
                'reason' => in_array($file, self::DEFAULT_PROTECTED, true)
                    ? __('Protected by default, never blocked or deferred', 'altos')
                    : __('Added by you, never blocked or deferred', 'altos'),
                'kind' => 'always',
                'installed' => $this->is_installed($file),
                'removable' => true,
            ];
        }
        $well_known = [];
        foreach (array_keys((array) SAPM_Dependencies::get_parent_plugins()) as $file) {
            $file = (string) $file;
            if ($file === '' || $file === $self || isset($user[$file])) {
                continue;
            }
            $well_known[$file] = true;
            $list[] = [
                'file' => $file,
                'name' => $this->plugin_name($file),
                'reason' => $reasons[$file] ?? __('Listed as a parent plugin', 'altos'),
                'kind' => 'defer',
                'installed' => $this->is_installed($file),
                'removable' => false,
            ];
        }

        $map_parents = [];
        $deps = SAPM_Dependencies::init();
        if ($deps->is_cascade_enabled()) {
            foreach ($deps->get_dependency_map() as $parents) {
                foreach ((array) $parents as $parent) {
                    if (!isset($well_known[(string) $parent]) && !isset($user[(string) $parent])) {
                        $map_parents[(string) $parent] = true;
                    }
                }
            }
        }

        // Installed plugins that can still be protected.
        $candidates = [];
        foreach ($this->installed_plugins() as $file => $info) {
            $file = (string) $file;
            if ($file !== $self && $file !== 'altos/altos.php' && !isset($user[$file]) && self::valid_plugin_file($file)) {
                $candidates[$file] = (string) ($info['Name'] ?? $file);
            }
        }
        uasort($candidates, 'strcasecmp');

        return ['list' => $list, 'mapParents' => count($map_parents), 'candidates' => $candidates];
    }

    // -- Helpers ---------------------------------------------------------------------

    private function installed_plugins(): array {
        if ($this->plugins === null) {
            if (!function_exists('get_plugins') && defined('ABSPATH') && is_readable(ABSPATH . 'wp-admin/includes/plugin.php')) {
                require_once ABSPATH . 'wp-admin/includes/plugin.php';
            }
            $this->plugins = function_exists('get_plugins') ? (array) get_plugins() : [];
        }
        return $this->plugins;
    }

    private function is_installed(string $file): bool {
        return isset($this->installed_plugins()[$file]);
    }

    private function plugin_name(string $file): string {
        $name = (string) ($this->installed_plugins()[$file]['Name'] ?? '');
        return $name !== '' ? $name : SAPM_Dependencies::get_parent_name($file);
    }

    /**
     * Active plugins as stored (site and network), plugin => true.
     */
    private function active_plugins(): array {
        if (!class_exists('SAPM_Core')) {
            return [];
        }
        $core = SAPM_Core::init();
        $active = array_fill_keys(array_map('strval', (array) $core->get_active_plugins_raw()), true);
        foreach (array_keys((array) $core->get_sitewide_plugins_raw()) as $plugin) {
            $active[(string) $plugin] = true;
        }
        return $active;
    }

    /**
     * How many admin rule scopes (screen, group or global) block each plugin, plugin => count.
     *
     * @param string[] $plugins Plugin files.
     */
    private function admin_blocks(array $plugins): array {
        if (!$plugins || !class_exists('SAPM_Core')) {
            return [];
        }
        $core = SAPM_Core::init();
        $counts = [];
        foreach ((array) $core->get_rules() as $rules) {
            if (!is_array($rules)) {
                continue;
            }
            foreach ($plugins as $plugin) {
                if ($core->get_rule_state($rules, (string) $plugin) === 'disabled') {
                    $counts[$plugin] = ($counts[$plugin] ?? 0) + 1;
                }
            }
        }
        return $counts;
    }

    /**
     * Date and time in the site format.
     */
    /** "today at 09:14", "yesterday at 16:40", older the date and time of the site. */
    private function when(int $time): string {
        $clock = (string) get_option('time_format', 'H:i');
        $day = self::local_date('Y-m-d', $time);
        if ($day === self::local_date('Y-m-d', time())) {
            /* translators: %s: time of day */
            return sprintf(__('today at %s', 'altos'), self::local_date($clock, $time));
        }
        if ($day === self::local_date('Y-m-d', time() - 86400)) {
            /* translators: %s: time of day */
            return sprintf(__('yesterday at %s', 'altos'), self::local_date($clock, $time));
        }
        return self::local_date(get_option('date_format', 'Y-m-d') . ' ' . $clock, $time);
    }

    private static function local_date(string $format, int $time): string {
        return function_exists('wp_date') ? (string) wp_date($format, $time) : gmdate($format, $time);
    }

    // -- Markup ----------------------------------------------------------------------

    /**
     * Label of an edge source.
     */
    public static function source_label(string $source): string {
        $labels = [
            SAPM_Dependencies::SOURCE_HEADER => __('Plugin header', 'altos'),
            SAPM_Dependencies::SOURCE_KNOWN => __('Known add-on', 'altos'),
            SAPM_Dependencies::SOURCE_DETECTED => __('Name pattern', 'altos'),
            SAPM_Dependencies::SOURCE_MANUAL => __('Manual', 'altos'),
        ];
        return $labels[$source] ?? $labels[SAPM_Dependencies::SOURCE_DETECTED];
    }

    public function protected_html(array $protected): string {
        ob_start();
        $this->render_protected($protected);
        return (string) ob_get_clean();
    }

    public function safety_html(array $result): string {
        ob_start();
        $this->render_safety($result);
        return (string) ob_get_clean();
    }


    /**
     * Inline icon with the geometry of the design (ALTOS_UI_Icons has other shapes). Static markup, the size and
     * the stroke come from view-dependencies.css through the class.
     */
    public static function svg(string $name, string $class): string {
        $paths = [
            'shield-check' => '<path d="M12 3l8 3v6c0 4.5-3.4 8.3-8 9-4.6-.7-8-4.5-8-9V6zM8.5 12l2.5 2.5 4.5-5"></path>',
            'shield-warn' => '<path d="M12 3l8 3v6c0 4.5-3.4 8.3-8 9-4.6-.7-8-4.5-8-9V6zM12 8.5v4.5M12 16v.5"></path>',
            'lock' => '<path d="M6 11h12v9H6zM8.5 11V8a3.5 3.5 0 0 1 7 0v3"></path>',
            'warn' => '<path d="M12 3.5l9 16H3zM12 10v4M12 17v.5"></path>',
            'plus' => '<path d="M12 5v14M5 12h14"></path>',
            'refresh' => '<path d="M20 11A8 8 0 0 0 5.3 6.8M4 3v4h4M4 13a8 8 0 0 0 14.7 4.2M20 21v-4h-4"></path>',
            'x' => '<path d="M18 6 6 18M6 6l12 12"></path>',
        ];
        return '<svg class="' . esc_attr($class) . '" viewBox="0 0 24 24" aria-hidden="true" focusable="false">' . ($paths[$name] ?? '') . '</svg>';
    }

    /**
     * Print the Protected plugins card: ALTOS (locked), the protected list with Remove, the well-known parents
     * (never deferred) and "Protect a plugin", which opens the picker of installed plugins.
     */
    public function render_protected(array $protected): void {
        $list = isset($protected['list']) && is_array($protected['list']) ? $protected['list'] : [];
        $map_parents = (int) ($protected['mapParents'] ?? 0);
        $candidates = isset($protected['candidates']) && is_array($protected['candidates']) ? $protected['candidates'] : [];

        echo '<section class="altos-card altos-dp-card altos-dp-protected" aria-labelledby="altos-deps-protected">';
        echo '<div class="altos-dp-card__head altos-dp-card__head--split"><h2 class="altos-title" id="altos-deps-protected">' . esc_html__('Protected plugins', 'altos') . '</h2>'
            . '<span class="altos-dp-card__aside">' . esc_html__('rules can’t override these', 'altos') . '</span></div>';
        echo '<ul class="altos-dp-list">';
        foreach ($list as $item) {
            $always = ($item['kind'] ?? '') === 'always';
            $file = (string) ($item['file'] ?? '');
            $name = (string) ($item['name'] ?? '');
            echo '<li class="altos-dp-prot">' . self::svg('lock', 'altos-dp-prot__lock'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG from svg().
            echo '<span class="altos-dp-prot__text"><span class="altos-dp-prot__name" title="' . esc_attr($file) . '">' . esc_html($name) . '</span>';
            echo '<span class="altos-dp-prot__reason">' . esc_html((string) ($item['reason'] ?? '')) . '</span></span>';
            if (empty($item['installed'])) {
                echo '<span class="altos-dp-tag">' . esc_html__('Not installed', 'altos') . '</span>';
            }
            echo '<span class="altos-dp-tag" data-tone="' . ($always ? 'ok' : 'warn') . '">' . esc_html($always ? __('Always loads', 'altos') : __('Never deferred', 'altos')) . '</span>';
            if (!empty($item['removable'])) {
                /* translators: %s: plugin name */
                $label = sprintf(__('Remove protection from %s', 'altos'), $name);
                echo '<button type="button" class="altos-dp-icon-btn" data-altos-deps-unprotect="' . esc_attr($file) . '" aria-label="' . esc_attr($label) . '" title="' . esc_attr($label) . '">'
                    . self::svg('x', 'altos-dp-icon-btn__icon') . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG from svg().
            }
            echo '</li>';
        }
        if ($map_parents > 0) {
            echo '<li class="altos-dp-prot altos-dp-prot--more">' . esc_html(sprintf(
                /* translators: %d: number of plugins */
                _n('%d more plugin from the dependency map is never deferred, because other plugins need it.', '%d more plugins from the dependency map are never deferred, because other plugins need them.', $map_parents, 'altos'),
                $map_parents
            )) . '</li>';
        }
        echo '</ul>';
        echo '<div class="altos-dp-protect">';
        if ($candidates) {
            echo '<button type="button" class="altos-dp-protect__open" data-altos-deps-protect-open aria-expanded="false" aria-controls="altos-deps-protect-panel">'
                . self::svg('plus', 'altos-dp-protect__plus') . esc_html__('Protect a plugin', 'altos') . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG from svg().
            echo '<div class="altos-dp-protect__panel" id="altos-deps-protect-panel" hidden>';
            echo '<label class="altos-sr" for="altos-deps-protect-select">' . esc_html__('Plugin to protect', 'altos') . '</label>';
            echo '<select class="altos-field altos-dp-protect__select" id="altos-deps-protect-select" aria-describedby="altos-deps-protect-hint">';
            foreach ($candidates as $file => $name) {
                echo '<option value="' . esc_attr((string) $file) . '">' . esc_html((string) $name) . '</option>';
            }
            echo '</select>';
            echo '<button type="button" class="altos-dp-btn" data-altos-deps-protect>' . esc_html__('Protect', 'altos') . '</button>';
            echo '<span class="altos-dp-protect__hint" id="altos-deps-protect-hint">' . esc_html__('A protected plugin loads on every request, whatever the rules say.', 'altos') . '</span>';
            echo '</div>';
        } else {
            echo '<span class="altos-dp-protect__hint">' . esc_html__('Every installed plugin is protected already.', 'altos') . '</span>';
        }
        echo '</div></section>';
    }

    /**
     * Print the result strip of the safety check and the list of problems under it (Run safety check is in the
     * top bar).
     *
     * @param array $result ALTOS_Safety_Check::run().
     */
    public function render_safety(array $result): void {
        $issues = isset($result['issues']) && is_array($result['issues']) ? $result['issues'] : [];
        $checked = (int) ($result['checked'] ?? 0);
        $when = $checked > 0 ? $this->when($checked) : '';
        if (!$issues) {
            echo '<div class="altos-dp-result" data-tone="ok">' . self::svg('shield-check', 'altos-dp-result__icon') . '<span class="altos-dp-result__text"><strong>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG from svg(), text escaped.
                . esc_html__('No conflicts in your rules.', 'altos') . '</strong>'
                /* translators: %s: date and time */
                . ($when !== '' ? ' ' . esc_html(sprintf(__('Last safety check %s.', 'altos'), $when)) : '')
                . '</span></div>';
            return;
        }
        $counts = isset($result['counts']) && is_array($result['counts']) ? $result['counts'] : [];
        $tone = !empty($counts['danger']) ? 'danger' : (!empty($counts['warn']) ? 'warn' : 'info');
        $total = count($issues);
        $summary = sprintf(
            /* translators: %d: number of problems */
            _n('The safety check found %d problem in your rules.', 'The safety check found %d problems in your rules.', $total, 'altos'),
            $total
        );
        echo '<div class="altos-dp-result" data-tone="' . esc_attr($tone) . '">' . self::svg('shield-warn', 'altos-dp-result__icon') . '<span class="altos-dp-result__text"><strong>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG from svg(), text escaped.
            . esc_html($summary) . '</strong>'
            /* translators: %s: date and time */
            . ($when !== '' ? ' ' . esc_html(sprintf(__('Last safety check %s.', 'altos'), $when)) : '')
            . '</span></div>';
        $labels = ['danger' => __('Problem', 'altos'), 'warn' => __('Warning', 'altos'), 'info' => __('Note', 'altos')];
        echo '<ul class="altos-dp-issues">';
        foreach (array_slice($issues, 0, self::ISSUES_SHOWN) as $issue) {
            $severity = isset($labels[$issue['severity'] ?? '']) ? (string) $issue['severity'] : 'info';
            echo '<li class="altos-dp-issue"><span class="altos-dp-issue__text">';
            echo '<span class="altos-dp-issue__title">' . esc_html((string) ($issue['title'] ?? '')) . '</span>';
            echo '<span class="altos-dp-issue__detail">' . esc_html((string) ($issue['detail'] ?? '')) . '</span>';
            if (!empty($issue['url'])) {
                echo '<a class="altos-dp-issue__link" href="' . esc_url((string) $issue['url']) . '">' . esc_html((string) ($issue['link'] ?? __('Fix', 'altos'))) . '</a>';
            }
            echo '</span><span class="altos-dp-tag" data-tone="' . esc_attr($severity) . '">' . esc_html($labels[$severity]) . '</span></li>';
        }
        if ($total > self::ISSUES_SHOWN) {
            echo '<li class="altos-dp-issue altos-dp-issue--more">' . esc_html(sprintf(
                /* translators: %d: number of further problems */
                _n('%d more problem is not listed. Fix the ones above and run the check again.', '%d more problems are not listed. Fix the ones above and run the check again.', $total - self::ISSUES_SHOWN, 'altos'),
                $total - self::ISSUES_SHOWN
            )) . '</li>';
        }
        echo '</ul>';
    }

    /**
     * Legend entries of the map: source => [label, marker modifier]. Manual only when the map has manual edges.
     */
    private static function legend(bool $manual): array {
        $legend = [
            SAPM_Dependencies::SOURCE_HEADER => [__('Requires Plugins or WooCommerce header', 'altos'), 'header'],
            SAPM_Dependencies::SOURCE_KNOWN => [__('Known add-on list', 'altos'), 'known'],
            SAPM_Dependencies::SOURCE_DETECTED => [__('Name pattern', 'altos'), 'detected'],
        ];
        if ($manual) {
            $legend[SAPM_Dependencies::SOURCE_MANUAL] = [__('Manual (sapm_manual_dependencies filter)', 'altos'), 'manual'];
        }
        return $legend;
    }

    /**
     * Print the dependency map card.
     */
    public function render_map(array $map): void {
        $state = (string) ($map['state'] ?? 'ok');
        $parents = isset($map['parents']) && is_array($map['parents']) ? $map['parents'] : [];
        $edges = (int) ($map['edges'] ?? 0);
        $manual = (int) ($map['manual'] ?? 0);

        $intro = __('When a parent is skipped, everything that needs it is skipped with it.', 'altos');
        if ($state !== 'off') {
            if (!empty($map['builtText'])) {
                /* translators: %s: date and time */
                $intro .= ' ' . sprintf(__('Cached – refreshed %s.', 'altos'), (string) $map['builtText']);
            }
            if ($edges > 0) {
                $intro .= ' ' . sprintf(
                    /* translators: 1: number of dependencies, 2: number of parent plugins */
                    _n('%1$d dependency on %2$d parent.', '%1$d dependencies on %2$d parents.', $edges, 'altos'),
                    $edges,
                    count($parents)
                );
            }
        }
        $fingerprint = (string) ($map['fingerprint'] ?? '');

        echo '<section class="altos-card altos-dp-card altos-dp-map" aria-labelledby="altos-deps-map-title">';
        echo '<div class="altos-dp-card__head altos-dp-map__head"><div class="altos-dp-map__titles"><h2 class="altos-title" id="altos-deps-map-title">' . esc_html__('Dependency map', 'altos') . '</h2>';
        echo '<span class="altos-dp-card__sub"' . ($fingerprint !== '' ? ' title="' . esc_attr(sprintf(
            /* translators: %s: short hash of the installed plugins */
            __('Plugin set fingerprint %s', 'altos'),
            $fingerprint
        )) . '"' : '') . '>' . esc_html($intro) . '</span></div>';
        if ($state !== 'off') {
            echo '<button type="button" class="altos-dp-btn" data-altos-deps-rebuild>' . self::svg('refresh', 'altos-dp-btn__icon') . esc_html__('Refresh map', 'altos') . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG from svg().
        }
        echo '</div>';

        $notes = [
            'off' => __('The dependency cascade is turned off by the <code>sapm_cascade_blocking_enabled</code> filter. Plugins that need a skipped parent are not skipped with it.', 'altos'),
            'missing' => __('No dependency map is stored yet. Until it is built, ALTOS keeps the well-known parent plugins loaded wherever their add-ons load.', 'altos'),
            'stale' => __('The stored map is outdated (plugins changed or it is older than 6 hours). It is rebuilt on the next admin page load or by WP-Cron.', 'altos'),
        ];
        if (isset($notes[$state])) {
            echo '<div class="altos-dp-map__note">';
            ALTOS_UI_Components::notice($notes[$state], 'warn');
            echo '</div>';
        }

        if ($state === 'off') {
            echo '</section>';
            return;
        }

        echo '<div class="altos-dp-legend"><span>' . esc_html__('Detected from:', 'altos') . '</span>';
        foreach (self::legend($manual > 0) as $item) {
            echo '<span class="altos-dp-legend__item"><span class="altos-dp-mark" data-source="' . esc_attr($item[1]) . '" aria-hidden="true"></span>' . esc_html($item[0]) . '</span>';
        }
        echo '</div>';

        if (!$parents) {
            echo '<div class="altos-dp-map__empty">';
            ALTOS_UI_Components::empty_state(
                __('No dependencies found', 'altos'),
                __('None of the installed plugins declares or is known to need another plugin.', 'altos')
            );
            echo '</div>';
        } else {
            echo '<div class="altos-dp-tree">';
            foreach ($parents as $parent) {
                $this->render_parent($parent, $manual > 0);
            }
            echo '</div>';
        }
        echo '</section>';
    }

    /**
     * One parent with its dependent plugins (a branch of the tree).
     */
    private function render_parent(array $parent, bool $manual): void {
        $blocked = (int) ($parent['blockedRules'] ?? 0);
        if (empty($parent['installed'])) {
            $status = __('Not installed', 'altos');
        } elseif (empty($parent['active'])) {
            $status = __('Not active', 'altos');
        } elseif ($blocked > 0) {
            /* translators: %d: number of admin rules */
            $status = sprintf(_n('Skipped by %d admin rule', 'Skipped by %d admin rules', $blocked, 'altos'), $blocked);
        } else {
            $status = __('Loads everywhere', 'altos');
        }
        $children = isset($parent['children']) && is_array($parent['children']) ? $parent['children'] : [];
        $legend = self::legend($manual);

        echo '<div class="altos-dp-branch">';
        echo '<div class="altos-dp-parent"><span class="altos-dp-parent__name" title="' . esc_attr((string) $parent['file']) . '">' . esc_html((string) $parent['name']) . '</span>';
        echo '<span class="altos-dp-parent__status">' . esc_html($status) . '</span></div>';
        echo '<div class="altos-dp-branch__line" aria-hidden="true"></div>';
        echo '<ul class="altos-dp-children" aria-label="' . esc_attr(sprintf(
            /* translators: %s: plugin name */
            __('Plugins that need %s', 'altos'),
            (string) $parent['name']
        )) . '">';
        foreach ($children as $child) {
            $source = (string) $child['source'];
            $item = $legend[$source] ?? $legend[SAPM_Dependencies::SOURCE_DETECTED];
            $label = self::source_label($source);
            echo '<li class="altos-dp-child"><span class="altos-dp-child__tick" aria-hidden="true"></span>';
            echo '<span class="altos-dp-chip" title="' . esc_attr((string) $child['file'] . ', ' . $label) . '">';
            echo '<span class="altos-dp-mark" data-source="' . esc_attr($item[1]) . '" aria-hidden="true"></span>';
            echo esc_html((string) $child['name']);
            echo '<span class="altos-sr"> (' . esc_html($label) . ')</span>';
            if (empty($child['active'])) {
                echo '<span class="altos-dp-chip__off">' . esc_html__('not active', 'altos') . '</span>';
            }
            echo '</span></li>';
        }
        echo '</ul></div>';
    }
}

ALTOS_UI_Page::register(new ALTOS_Page_Dependencies());
