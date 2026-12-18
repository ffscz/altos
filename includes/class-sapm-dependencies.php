<?php
/**
 * SAPM Dependency Manager
 *
 * Handles plugin dependencies detection and cascading blocks.
 * When a parent plugin (e.g., WooCommerce) is blocked, dependent plugins
 * are automatically blocked to prevent dependency warnings.
 *
 * @package Smart_Admin_Plugin_Manager
 * @since 1.2.1
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!defined('SAPM_DEPS_LOADED')) {
    define('SAPM_DEPS_LOADED', true);
}

class SAPM_Dependencies {

    private static $instance = null;

    /** @var array Detected plugin dependencies (plugin_file => [parent_files]), without manual edges */
    private $dependency_map = [];

    /** @var array Where each dependency comes from (plugin_file => [parent_file => source]) */
    private $dependency_sources = [];

    /** @var bool Whether the map was loaded or built on this request */
    private $map_loaded = false;

    /** @var bool No map was ever stored and this request may not build one */
    private $map_missing = false;

    /** @var array Plugins blocked due to dependency cascade (plugin_file => blocking parent) */
    private $cascade_blocked = [];

    /** @var array Memoized cascade of the last blocked set: ['key' => string, 'result' => array] */
    private $cascade_memo = ['key' => null, 'result' => []];

    /** @var array Memoized map with manual edges: ['key' => string, 'map' => array, 'sources' => array] */
    private $effective_memo = ['key' => null, 'map' => [], 'sources' => []];

    /** @var bool Whether cascade blocking is enabled */
    private $cascade_enabled = true;

    /** @var string Option caching the dependency map (autoload: no) */
    private const MAP_CACHE_OPTION = 'sapm_dependency_map';

    /** @var string Option used as an atomic lock while the map is rebuilt ("time|token") */
    private const MAP_LOCK_OPTION = 'sapm_dependency_map_lock';

    /** @var string Time of the last plugin change; a map built before it is outdated */
    private const MAP_DIRTY_OPTION = 'sapm_dependency_map_dirty';

    /** @var string Single cron event that rebuilds the map after a plugin change */
    public const REBUILD_HOOK = 'sapm_rebuild_dependency_map';

    /** @var int Seconds after which a lock is considered abandoned */
    private const MAP_LOCK_TTL = 120;

    /**
     * @var int Maximum age of the cached map in seconds. The fingerprint and the change marker catch every plugin
     * change, so the age limit only refreshes headers edited in place without a new file time (report 03, S7).
     */
    private const MAP_CACHE_TTL = 24 * 3600;

    // Bump when dependency detection changes, so cached maps are rebuilt.
    private const MAP_SCHEMA = 4;

    /** Dependency sources stored in the map */
    public const SOURCE_HEADER   = 'header';   // Requires Plugins or WC requires at least
    public const SOURCE_KNOWN    = 'known';    // Built-in list of known add-ons (EXPLICIT_DEPENDENCIES)
    public const SOURCE_DETECTED = 'detected'; // Slug or name pattern
    public const SOURCE_MANUAL   = 'manual';   // Added via the sapm_manual_dependencies filter

    private $map_parents = null;

    /** @var bool Whether the map of this request came from the cache */
    private $map_from_cache = false;

    /** @var bool Whether the map of this request is a cached map past its TTL or fingerprint */
    private $map_stale = false;

    /**
     * Whole plugin slugs (directory names) of plugins that require WooCommerce.
     * Matched exactly, never as substrings.
     */
    private const KNOWN_WC_SLUGS = [
        'facebook-for-woocommerce',
        'fibo-search',
        'ajax-search-for-woocommerce',
        'google-listings-and-ads',
        'packeta',
        'zasilkovna',
        'pay-for-payment',
        'ceska-posta',
        'balikovna',
        'ulozenka',
        'compari',
        'flexible-shipping',
        'dobirka',
    ];

    /**
     * Slug prefixes that are specific to WooCommerce add-ons. A prefix matches only at
     * the start of the slug (woocommerce-pdf-invoices yes, my-woocommerce-thing no).
     */
    private const KNOWN_WC_PREFIXES = [
        'woocommerce-',
        'wc-',
        'woo-',
        'yith-woocommerce-',
    ];

    /**
     * Slug suffixes that name WooCommerce as the host (payment-gateway-for-woocommerce).
     */
    private const KNOWN_WC_SUFFIXES = [
        '-for-woocommerce',
        '-woocommerce',
    ];

    /**
     * Parent plugins that trigger cascade blocking
     */
    private const PARENT_PLUGINS = [
        'woocommerce/woocommerce.php' => 'woocommerce',
        'elementor/elementor.php' => 'elementor',
        'elementor-pro/elementor-pro.php' => 'elementor-pro',
        'advanced-custom-fields/acf.php' => 'acf',
        'advanced-custom-fields-pro/acf.php' => 'acf',
    ];

    /**
     * Known dependencies for specific plugins
     * Key: plugin file, Value: array of parent plugin files
     */
    private const EXPLICIT_DEPENDENCIES = [
        // Elementor addons
        'essential-addons-for-elementor-lite/essential_adons_elementor.php' => ['elementor/elementor.php'],
        'unlimited-elements-for-elementor/unlimited_elements.php' => ['elementor/elementor.php'],
        'premium-addons-for-elementor/premium-addons-for-elementor.php' => ['elementor/elementor.php'],
        'elementor-pro/elementor-pro.php' => ['elementor/elementor.php'],

        // Novamira Pro extends Novamira (it only shows a notice without it, so skipping it with Novamira saves its load)
        'novamira-pro/novamira-pro.php' => ['novamira/novamira.php'],

        // ACF addons
        'advanced-custom-fields-font-awesome/acf-font-awesome.php' => ['advanced-custom-fields/acf.php', 'advanced-custom-fields-pro/acf.php'],
        'acf-extended/acf-extended.php' => ['advanced-custom-fields/acf.php', 'advanced-custom-fields-pro/acf.php'],
    ];

    /**
     * Singleton
     */
    public static function init(): self {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        // Runs from the MU loader, so only filters added by mu-plugins can switch it off.
        $this->cascade_enabled = apply_filters('sapm_cascade_blocking_enabled', true);

        // The map itself is loaded lazily (ensure_map) by the first caller that needs it.

        // Debug: show dependency map info if requested (via admin_init hook for reliability)
        add_action('admin_init', [$this, 'maybe_add_debug_notice']);
    }

    /**
     * Add debug notice hook if requested
     */
    public function maybe_add_debug_notice(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only check of $_GET in debug method, guarded by current_user_can.
        if (isset($_GET['sapm_deps_debug'])) {
            add_action('admin_notices', [$this, 'show_debug_notice']);
        }
    }

    /**
     * Show debug notice with dependency info
     */
    public function show_debug_notice(): void {
        if (!current_user_can('manage_options')) {
            return;
        }

        $map = $this->get_dependency_map();
        $sources = $this->get_dependency_sources();

        $lines = [];
        $lines[] = '=== SAPM Dependencies Debug ===';
        $lines[] = '';
        $lines[] = 'Cascade enabled: ' . ($this->cascade_enabled ? 'YES' : 'NO');
        if ($this->map_missing) {
            $state = ' (no map stored yet)';
        } else {
            $state = $this->map_from_cache ? ($this->map_stale ? ' (from cache, stale)' : ' (from cache)') : ' (rebuilt)';
        }
        $lines[] = 'Dependency map count: ' . count($map) . $state;
        $lines[] = '';
        $lines[] = 'Dependency Map:';
        foreach ($map as $plugin => $parents) {
            $labels = [];
            foreach ($parents as $parent) {
                $labels[] = $parent . ' (' . ($sources[$plugin][$parent] ?? self::SOURCE_DETECTED) . ')';
            }
            $lines[] = '  - ' . $plugin . ' => [' . implode(', ', $labels) . ']';
        }

        $lines[] = '';
        $lines[] = 'Test cascade with WooCommerce blocked:';
        $cascade = $this->get_cascade_blocked(['woocommerce/woocommerce.php']);
        $lines[] = '  Cascade count: ' . count($cascade);
        foreach ($cascade as $p) {
            $lines[] = '  - ' . $p;
        }

        echo '<div class="notice notice-info"><pre style="font-size:11px; max-height:500px; overflow:auto;">';
        echo esc_html(implode("\n", $lines));
        echo '</pre></div>';
    }

    /**
     * Load the dependency map, rebuilding it only where that is safe and cheap enough.
     *
     * Reading every plugin header (get_plugins()) is not free, so the result is cached in
     * an option. The map is rebuilt only by WP-CLI, WP-Cron and wp-admin pages of a user
     * who can manage_options (on admin_init, never admin-ajax or admin-post), always under
     * a lock. Every other request uses the stored map even when it is outdated and never
     * builds one; without any stored map it reports has_usable_map() = false.
     *
     * @param bool $may_build The caller verified that this request may rebuild the map.
     */
    public function build_dependency_map(bool $may_build = false): void {
        $this->map_loaded = true;
        $this->map_missing = false;
        $this->map_parents = null;
        $this->cascade_memo = ['key' => null, 'result' => []];
        $this->effective_memo = ['key' => null, 'map' => [], 'sources' => []];

        $cached = get_option(self::MAP_CACHE_OPTION, []);
        $has_cached = is_array($cached) && isset($cached['map']) && is_array($cached['map']);
        // Without any stored map the cascade knows no children, and a hidden parent whose
        // add-on still loads is a fatal error. So the very first map is built by whichever
        // request needs it (under the lock, once); only rebuilds are limited to admin/cron/CLI.
        // On multisite a plugin change marks the maps of all sites outdated (network-wide
        // marker), but only the site where it happened rebuilds; another site rebuilds its
        // outdated map on its next request, also under the lock and once.
        $network_outdated = $has_cached && function_exists('is_multisite') && is_multisite()
            && self::changed_since($cached);
        $can_build = $may_build || !$has_cached || $network_outdated || self::can_build_in_background();

        if (!$can_build) {
            if ($has_cached) {
                // Visitor requests skip the fingerprint (file stats) and the dirty marker.
                $this->use_cached_map($cached, (int) ($cached['built'] ?? 0) <= time() - self::MAP_CACHE_TTL);
            } else {
                $this->set_missing_map();
            }
            return;
        }

        $fingerprint = $this->get_map_fingerprint();
        if ($has_cached && !$this->is_outdated($cached, $fingerprint)) {
            $this->use_cached_map($cached, false);
            return;
        }

        $token = self::acquire_lock();
        if ($token === '') {
            // Another request is rebuilding it right now; never build without the lock.
            if ($has_cached) {
                $this->use_cached_map($cached, true);
            } else {
                $this->set_missing_map();
            }
            return;
        }

        // The change marker seen before the build: a plugin change during or after the build
        // raises the marker above it and makes the map outdated again. Comparing the marker with
        // itself, not with the clock, also holds when web servers' clocks differ.
        $dirty_seen = self::get_dirty_time();
        $started = microtime(true);
        $built = $this->compute_map();
        $this->dependency_map = $built['map'];
        $this->dependency_sources = $built['sources'];
        $this->map_from_cache = false;
        $this->map_stale = false;

        update_option(self::MAP_CACHE_OPTION, [
            'schema'      => self::MAP_SCHEMA,
            'fingerprint' => $fingerprint,
            'built'       => $started,
            'dirty_seen'  => $dirty_seen,
            'map'         => $built['map'],
            'sources'     => $built['sources'],
        ], false);
        self::release_lock($token);
    }

    /**
     * Use a stored map for this request.
     */
    private function use_cached_map(array $cached, bool $stale): void {
        $this->dependency_map = $cached['map'];
        $this->dependency_sources = isset($cached['sources']) && is_array($cached['sources']) ? $cached['sources'] : [];
        $this->map_from_cache = true;
        $this->map_stale = $stale;
    }

    private function set_missing_map(): void {
        $this->dependency_map = [];
        $this->dependency_sources = [];
        $this->map_from_cache = false;
        $this->map_stale = true;
        $this->map_missing = true;
    }

    /**
     * Stored map is outdated: other schema or plugin set, past its TTL, or built before the
     * last plugin change.
     */
    private function is_outdated(array $cached, string $fingerprint): bool {
        $built = (float) ($cached['built'] ?? 0);
        return ($cached['fingerprint'] ?? '') !== $fingerprint
            || $built <= time() - self::MAP_CACHE_TTL
            || self::changed_since($cached);
    }

    /**
     * A plugin change happened after the stored map was built. Maps stored before 2.0.0
     * have no marker and compare their build time.
     */
    private static function changed_since(array $cached): bool {
        $dirty = self::get_dirty_time();
        if (isset($cached['dirty_seen'])) {
            return $dirty > (float) $cached['dirty_seen'];
        }
        return (float) ($cached['built'] ?? 0) <= $dirty;
    }

    /**
     * Read the headers of all installed plugins and compute the detected map with its
     * sources. Manual edges are not stored, they are merged in on every read.
     *
     * @return array{map: array, sources: array}
     */
    private function compute_map(): array {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $all_plugins = get_plugins();
        $map = [];
        $sources = [];

        foreach ($all_plugins as $plugin_file => $plugin_data) {
            $dependencies = $this->detect_plugin_dependencies((string) $plugin_file, (array) $plugin_data, $all_plugins);
            if (!empty($dependencies)) {
                $map[$plugin_file] = array_keys($dependencies);
                $sources[$plugin_file] = $dependencies;
            }
        }

        return ['map' => $map, 'sources' => $sources];
    }

    /**
     * Detected map plus the edges of the sapm_manual_dependencies filter, applied on read
     * so a changed filter takes effect at once (no stale cached copy). The cascade runs at
     * MU-loader time, so a manual edge that must protect plugin loading belongs in an
     * mu-plugin; one added by a normal plugin only reaches later readers.
     *
     * @return array{map: array, sources: array}
     */
    private function get_effective(): array {
        /**
         * Manual dependencies: plugin file => list of parent plugin files.
         *
         * @param array $manual
         */
        $manual = apply_filters('sapm_manual_dependencies', []);
        $manual = is_array($manual) ? $manual : [];
        $key = md5(serialize($manual) . '|' . count($this->dependency_map)); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- hash input only, never unserialized.
        if ($this->effective_memo['key'] === $key) {
            return $this->effective_memo;
        }

        $map = $this->dependency_map;
        $sources = $this->dependency_sources;
        $self = self::get_self_plugins();
        foreach ($manual as $child => $parents) {
            $child = (string) $child;
            if ($child === '' || isset($self[$child])) {
                continue;
            }
            foreach ((array) $parents as $parent) {
                $parent = (string) $parent;
                if ($parent === '' || $parent === $child || isset($sources[$child][$parent])) {
                    continue;
                }
                $sources[$child][$parent] = self::SOURCE_MANUAL;
                $map[$child][] = $parent;
            }
        }

        $this->effective_memo = ['key' => $key, 'map' => $map, 'sources' => $sources];
        $this->cascade_memo = ['key' => null, 'result' => []];
        $this->map_parents = null;
        return $this->effective_memo;
    }

    /**
     * Requests that may rebuild the map without a user check: WP-CLI and WP-Cron.
     * wp-admin pages rebuild through maybe_rebuild_in_admin() once the user is known.
     */
    private static function can_build_in_background(): bool {
        if (defined('WP_CLI') && WP_CLI) {
            return true;
        }
        return function_exists('wp_doing_cron') && wp_doing_cron();
    }

    /**
     * Admin page of a user who can manage_options (not admin-ajax, admin-post or uploads).
     */
    private static function is_admin_builder_request(): bool {
        if (!function_exists('is_admin') || !is_admin()) {
            return false;
        }
        if (function_exists('wp_doing_ajax') && wp_doing_ajax()) {
            return false;
        }
        $pagenow = $GLOBALS['pagenow'] ?? '';
        if (in_array($pagenow, ['admin-post.php', 'async-upload.php'], true)) {
            return false;
        }
        return function_exists('current_user_can') && did_action('init') && current_user_can('manage_options');
    }

    /**
     * admin_init: rebuild an outdated or missing map for an administrator.
     */
    public static function maybe_rebuild_in_admin(): void {
        if (!self::is_admin_builder_request()) {
            return;
        }
        $deps = self::init();
        if ($deps->cascade_enabled) {
            $deps->build_dependency_map(true);
        }
    }

    /**
     * Cron callback of REBUILD_HOOK.
     */
    public static function rebuild_from_cron(): void {
        $deps = self::init();
        if ($deps->cascade_enabled) {
            $deps->build_dependency_map(true);
        }
    }

    /**
     * Atomic lock: add_option() fails when the row exists. The stored value carries a
     * random token, so only the owner releases it, also after a takeover.
     *
     * @return string Token of the acquired lock, or '' when another request holds it.
     */
    private static function acquire_lock(): string {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_mt_rand -- Not security relevant, only tells lock owners apart.
        $token = uniqid('', true) . mt_rand();
        $value = time() . '|' . $token;
        if (add_option(self::MAP_LOCK_OPTION, $value, '', 'no')) {
            return $token;
        }
        $held = (string) get_option(self::MAP_LOCK_OPTION, '');
        $since = (int) strtok($held, '|');
        if ($since > time() - self::MAP_LOCK_TTL) {
            return '';
        }
        // Abandoned lock (fatal error during a rebuild): take it over and check we won.
        update_option(self::MAP_LOCK_OPTION, $value, false);
        return (string) get_option(self::MAP_LOCK_OPTION, '') === $value ? $token : '';
    }

    private static function release_lock(string $token): void {
        $held = (string) get_option(self::MAP_LOCK_OPTION, '');
        $parts = explode('|', $held, 2);
        if (($parts[1] ?? '') === $token) {
            delete_option(self::MAP_LOCK_OPTION);
        }
    }

    /**
     * Fingerprint of the plugin set: active plugin list with the mtime of each active
     * plugin's main file (catches in-place updates over FTP or rsync), the plugins
     * directory mtime (added or removed folders), ALTOS version and map schema.
     * Computed only by requests that may rebuild the map.
     */
    private function get_map_fingerprint(): string {
        $active = [];
        if (class_exists('SAPM_Core')) {
            $active = SAPM_Core::init()->get_active_plugins_raw();
            if (is_multisite()) {
                $active = array_merge($active, array_map('strval', array_keys(SAPM_Core::init()->get_sitewide_plugins_raw())));
            }
        }
        $active = array_values(array_unique(array_map('strval', $active)));
        sort($active);

        $parts = [];
        $root = defined('WP_PLUGIN_DIR') ? WP_PLUGIN_DIR : '';
        foreach ($active as $plugin_file) {
            $mtime = $root !== '' ? @filemtime($root . '/' . $plugin_file) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A deleted plugin file only changes the fingerprint.
            $parts[] = $plugin_file . ':' . (int) $mtime;
        }
        $dir_mtime = $root !== '' && is_dir($root) ? (int) @filemtime($root) : 0; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        $version = defined('SAPM_VERSION') ? SAPM_VERSION : '';

        return md5(self::MAP_SCHEMA . '|' . $version . '|' . $dir_mtime . '|' . implode(',', $parts));
    }

    /**
     * Time of the last plugin change (network-wide on multisite).
     */
    private static function get_dirty_time(): float {
        if (function_exists('is_multisite') && is_multisite()) {
            return (float) get_site_option(self::MAP_DIRTY_OPTION, 0);
        }
        return (float) get_option(self::MAP_DIRTY_OPTION, 0);
    }

    /**
     * Whether the dependency map of this request was served from the cache.
     */
    public function is_map_from_cache(): bool {
        $this->ensure_map();
        return $this->map_from_cache;
    }

    /**
     * Whether the map of this request is outdated (stale cache or not built yet).
     */
    public function is_map_stale(): bool {
        $this->ensure_map();
        return $this->map_stale;
    }

    /**
     * Whether a dependency map is available for this request (possibly outdated).
     *
     * False means no map was ever stored and this request may not build one: the cascade
     * then knows no children at all. Callers must stay conservative in that case and not
     * block a parent plugin (get_parent_plugins() or any plugin some other plugin may
     * extend), because its add-ons would still load and could fatal.
     */
    public function has_usable_map(): bool {
        if (!$this->cascade_enabled) {
            return true;
        }
        $this->ensure_map();
        return !$this->map_missing;
    }

    /**
     * Mark the cached dependency map as outdated after a plugin change. The stored map
     * stays usable for visitor requests. The rebuild runs on shutdown when this request
     * may build (WP-CLI, WP-Cron, an administrator in wp-admin), otherwise in a single
     * cron event, so the map never stays outdated until somebody happens to ask for it.
     */
    public static function invalidate_cache(): void {
        $now = microtime(true);
        if (function_exists('is_multisite') && is_multisite()) {
            update_site_option(self::MAP_DIRTY_OPTION, $now);
        } else {
            update_option(self::MAP_DIRTY_OPTION, $now, false);
        }

        static $scheduled = false;
        if ($scheduled) {
            return;
        }
        $scheduled = true;
        if (self::can_build_in_background() || self::is_admin_builder_request()) {
            add_action('shutdown', [__CLASS__, 'rebuild_on_shutdown']);
        } elseif (function_exists('wp_next_scheduled') && !wp_next_scheduled(self::REBUILD_HOOK)) {
            wp_schedule_single_event((int) $now + 5, self::REBUILD_HOOK);
        }
    }

    /**
     * After an install or update: only a plugin changes the map, not a theme, a language
     * pack or WordPress itself (on multisite those would make every site rebuild).
     *
     * @param mixed $upgrader
     * @param mixed $options
     */
    public static function invalidate_after_upgrade($upgrader = null, $options = []): void {
        if (is_array($options) && ($options['type'] ?? '') === 'plugin') {
            self::invalidate_cache();
        }
    }

    /**
     * Rebuild after a plugin change, so visitor requests do not keep a stale map.
     */
    public static function rebuild_on_shutdown(): void {
        $deps = self::init();
        if ($deps->cascade_enabled) {
            $deps->build_dependency_map(true);
        }
    }

    /**
     * Refresh the cached map whenever the plugin set can have changed.
     */
    public static function register_cache_invalidation(): void {
        static $registered = false;
        if ($registered) {
            return;
        }
        $registered = true;
        foreach (['activated_plugin', 'deactivated_plugin', 'deleted_plugin'] as $hook) {
            add_action($hook, [__CLASS__, 'invalidate_cache']);
        }
        add_action('upgrader_process_complete', [__CLASS__, 'invalidate_after_upgrade'], 10, 2);
        add_action('admin_init', [__CLASS__, 'maybe_rebuild_in_admin'], 1);
        add_action(self::REBUILD_HOOK, [__CLASS__, 'rebuild_from_cron']);
    }

    /**
     * ALTOS itself, never a cascade child (it would lock its own settings out).
     *
     * @return array plugin file => true
     */
    private static function get_self_plugins(): array {
        $self = ['altos/altos.php' => true];
        if (defined('SAPM_PLUGIN_FILE') && function_exists('plugin_basename')) {
            $self[plugin_basename(SAPM_PLUGIN_FILE)] = true;
        }
        return $self;
    }

    /**
     * Detect dependencies for a specific plugin
     *
     * @param string $plugin_file Plugin file path
     * @param array $plugin_data Plugin header data
     * @param array $all_plugins All installed plugins (get_plugins())
     * @return array Parent plugin file => source
     */
    private function detect_plugin_dependencies(string $plugin_file, array $plugin_data, array $all_plugins): array {
        $dependencies = [];
        $add = static function (string $parent, string $source) use (&$dependencies, $plugin_file): void {
            if ($parent !== '' && $parent !== $plugin_file && !isset($dependencies[$parent])) {
                $dependencies[$parent] = $source;
            }
        };
        $plugin_dir = dirname($plugin_file);
        $plugin_slug = ($plugin_dir !== '.') ? $plugin_dir : pathinfo($plugin_file, PATHINFO_FILENAME);

        // Headers get_plugins() may not report: Requires Plugins before WordPress 6.5,
        // WC requires at least while WooCommerce is not loaded (it adds that header itself),
        // and Elementor requires at least (Elementor add-ons; core never registers it).
        $headers = [
            'RequiresPlugins'             => $plugin_data['RequiresPlugins'] ?? null,
            'WC requires at least'        => $plugin_data['WC requires at least'] ?? '',
            'Elementor requires at least' => $plugin_data['Elementor requires at least'] ?? '',
        ];
        $wanted = [];
        if ($headers['Elementor requires at least'] === '') {
            $wanted['Elementor requires at least'] = 'Elementor requires at least';
        }
        if (!array_key_exists('RequiresPlugins', $plugin_data)) {
            $wanted['RequiresPlugins'] = 'Requires Plugins';
        }
        if ($headers['WC requires at least'] === '') {
            $wanted['WC requires at least'] = 'WC requires at least';
        }
        if ($wanted && defined('WP_PLUGIN_DIR') && is_readable(WP_PLUGIN_DIR . '/' . $plugin_file)) {
            $headers = array_merge($headers, array_filter(get_file_data(WP_PLUGIN_DIR . '/' . $plugin_file, $wanted), 'strlen'));
        }

        // 1. Requires Plugins header (WordPress 6.5+, read from the file on older versions)
        if (!empty($headers['RequiresPlugins'])) {
            foreach (explode(',', (string) $headers['RequiresPlugins']) as $req_slug) {
                $parent = $this->find_plugin_by_slug($req_slug, $all_plugins);
                if ($parent) {
                    $add($parent, self::SOURCE_HEADER);
                }
            }
        }

        // 2. WC requires at least. General plugins (Yoast SEO, MailPoet, Jetpack) carry the header for their
        // optional shop integration and work without WooCommerce, so blocking WooCommerce must not cascade to
        // them; every other plugin with the header counts as an extension (Dokan has no "woo" in its name).
        // "WC tested up to" alone never is a dependency.
        if (!empty($headers['WC requires at least']) && !self::is_wc_optional_integration($plugin_slug)) {
            $add('woocommerce/woocommerce.php', self::SOURCE_HEADER);
        }

        // 2b. Elementor requires at least: an Elementor add-on.
        if (!empty($headers['Elementor requires at least'])) {
            $add('elementor/elementor.php', self::SOURCE_HEADER);
        }

        // 3. Built-in list of known add-ons
        if (isset(self::EXPLICIT_DEPENDENCIES[$plugin_file])) {
            foreach (self::EXPLICIT_DEPENDENCIES[$plugin_file] as $parent) {
                $add($parent, self::SOURCE_KNOWN);
            }
        }

        // 4. Slug patterns of WooCommerce add-ons (whole slug, prefix or suffix only)
        if ($this->matches_wc_dependent_pattern($plugin_slug)) {
            $add('woocommerce/woocommerce.php', self::SOURCE_DETECTED);
        }

        // 5. Plugin name naming its host ("... for WooCommerce", "... for Elementor")
        $name = strtolower((string) ($plugin_data['Name'] ?? ''));
        if (preg_match('/\bfor woocommerce\b/', $name)) {
            $add('woocommerce/woocommerce.php', self::SOURCE_DETECTED);
        }
        if (preg_match('/\bfor elementor\b/', $name)) {
            $add('elementor/elementor.php', self::SOURCE_DETECTED);
        }

        return $dependencies;
    }

    /**
     * General plugins that declare "WC requires at least" for an optional WooCommerce integration (folder slug,
     * also its -premium or -pro edition). Filter: altos_wc_optional_integrations.
     */
    private const WC_OPTIONAL_INTEGRATIONS = [
        'wordpress-seo', 'mailpoet', 'jetpack', 'seo-by-rank-math', 'all-in-one-seo-pack', 'mailchimp-for-wp',
        'pixelyoursite', 'duracelltomi-google-tag-manager', 'google-site-kit', 'elementor-pro', 'complianz-gdpr',
        'creative-mail-by-constant-contact', 'klaviyo', 'omnisend', 'sendinblue-wordpress-plugin', 'wp-mail-smtp',
        'fluent-crm', 'newsletter', 'wpforms-lite', 'wpforms',
    ];

    private static function is_wc_optional_integration(string $slug): bool {
        $slug = strtolower($slug);
        $list = function_exists('apply_filters') ? (array) apply_filters('altos_wc_optional_integrations', self::WC_OPTIONAL_INTEGRATIONS) : self::WC_OPTIONAL_INTEGRATIONS;
        foreach ($list as $base) {
            $base = strtolower((string) $base);
            if ($slug === $base || $slug === $base . '-premium' || $slug === $base . '-pro') {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether a plugin slug belongs to a known WooCommerce add-on: an exact slug from
     * KNOWN_WC_SLUGS, or a slug starting with a KNOWN_WC_PREFIXES entry or ending with a
     * KNOWN_WC_SUFFIXES entry. No substring matching (code-snippets is not "cod-").
     */
    private function matches_wc_dependent_pattern(string $slug): bool {
        $slug = strtolower($slug);
        if ($slug === 'woocommerce' || $slug === '') {
            return false;
        }

        if (in_array($slug, self::KNOWN_WC_SLUGS, true)) {
            return true;
        }

        foreach (self::KNOWN_WC_PREFIXES as $prefix) {
            if (strlen($slug) > strlen($prefix) && strncmp($slug, $prefix, strlen($prefix)) === 0) {
                return true;
            }
        }

        foreach (self::KNOWN_WC_SUFFIXES as $suffix) {
            $len = strlen($suffix);
            if (strlen($slug) > $len && substr($slug, -$len) === $suffix) {
                return true;
            }
        }

        return false;
    }

    /**
     * Find plugin file by slug (exact directory or single-file name). Slugs are compared
     * lower case like WordPress does; a folder with several plugin headers and none of
     * the usual main file names is ambiguous and yields null.
     */
    private function find_plugin_by_slug(string $slug, ?array $all_plugins = null): ?string {
        $slug = strtolower(trim($slug));
        if ($slug === '' || preg_match('/[^a-z0-9._-]/', $slug)) {
            return null;
        }

        if ($all_plugins === null) {
            if (!function_exists('get_plugins')) {
                require_once ABSPATH . 'wp-admin/includes/plugin.php';
            }
            $all_plugins = get_plugins();
        }

        $by_lower = [];
        foreach (array_keys($all_plugins) as $plugin_file) {
            $by_lower[strtolower((string) $plugin_file)] = (string) $plugin_file;
        }

        foreach ([$slug . '/' . $slug . '.php', $slug . '/plugin.php', $slug . '.php'] as $file) {
            if (isset($by_lower[$file])) {
                return $by_lower[$file];
            }
        }

        $in_dir = [];
        foreach ($by_lower as $lower => $plugin_file) {
            if (dirname($lower) === $slug) {
                $in_dir[] = $plugin_file;
            }
        }

        return count($in_dir) === 1 ? $in_dir[0] : null;
    }

    /**
     * Load the map once per request (an empty map is a valid result, not a reason to retry).
     */
    private function ensure_map(): void {
        if (!$this->map_loaded) {
            $this->build_dependency_map();
        }
    }

    /**
     * Transitive cascade: every plugin that depends, directly or through other dependent
     * plugins, on a blocked plugin. Iterates to a fixed point, so cycles terminate.
     * ALTOS itself is never cascaded.
     *
     * @return array plugin_file => the parent that blocks it (direct parent in the map)
     */
    private function compute_cascade(array $blocked_plugins): array {
        $effective = $this->get_effective();
        $key = md5(implode("\n", $blocked_plugins));
        if ($this->cascade_memo['key'] === $key) {
            return $this->cascade_memo['result'];
        }

        $blocked = array_fill_keys(array_map('strval', $blocked_plugins), true);
        $self = self::get_self_plugins();
        $cascade = [];

        do {
            $added = false;
            foreach ($effective['map'] as $child => $parents) {
                if (isset($blocked[$child]) || isset($self[$child])) {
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

        $this->cascade_memo = ['key' => $key, 'result' => $cascade];
        return $cascade;
    }

    /**
     * Get plugins that should be cascade-blocked based on blocked parents.
     * Returns [] when no map is available; check has_usable_map() first.
     *
     * @param array $blocked_plugins Array of plugin files that are blocked
     * @return array Array of additional plugins to block
     */
    public function get_cascade_blocked(array $blocked_plugins): array {
        if (!$this->cascade_enabled || empty($blocked_plugins)) {
            return [];
        }

        $this->ensure_map();
        if (empty($this->get_effective()['map'])) {
            return [];
        }

        $this->cascade_blocked = $this->compute_cascade($blocked_plugins);

        return array_keys($this->cascade_blocked);
    }

    /**
     * Check if a specific plugin should be cascade-blocked (directly or transitively)
     *
     * @param string $plugin_file Plugin file to check
     * @param array $blocked_plugins Currently blocked plugins
     * @return bool|string False if not blocked, else the parent plugin file that blocks it
     */
    public function is_cascade_blocked(string $plugin_file, array $blocked_plugins) {
        if (!$this->cascade_enabled || empty($blocked_plugins)) {
            return false;
        }

        $this->ensure_map();
        if (!isset($this->get_effective()['map'][$plugin_file])) {
            return false;
        }

        $cascade = $this->compute_cascade($blocked_plugins);
        return $cascade[$plugin_file] ?? false;
    }

    /**
     * Get dependency map (detected and manual edges) for the cascade and admin display
     */
    public function get_dependency_map(): array {
        $this->ensure_map();
        return $this->get_effective()['map'];
    }

    /**
     * Where each dependency comes from: plugin file => [parent file => source]
     * (SOURCE_HEADER, SOURCE_KNOWN, SOURCE_DETECTED or SOURCE_MANUAL).
     */
    public function get_dependency_sources(): array {
        $this->ensure_map();
        return $this->get_effective()['sources'];
    }

    /**
     * Get cascade-blocked plugins for the current request
     */
    public function get_current_cascade_blocked(): array {
        return $this->cascade_blocked;
    }

    /**
     * Check if cascade blocking is enabled
     */
    public function is_cascade_enabled(): bool {
        return $this->cascade_enabled;
    }

    /**
     * Well-known parent plugins. Used by is_defer_unsafe() (a parent is never deferred)
     * and by callers that need a conservative fallback when has_usable_map() is false.
     */
    public static function get_parent_plugins(): array {
        $parents = self::PARENT_PLUGINS;
        /**
         * Filter the well-known parent plugins.
         *
         * @param array $parents Map of plugin file => slug.
         */
        return apply_filters('sapm_protected_parent_plugins', $parents);
    }

    /**
     * Check if plugin is a well-known parent (e.g., WooCommerce)
     */
    public static function is_parent_plugin(string $plugin_file): bool {
        $parents = self::get_parent_plugins();
        return isset($parents[$plugin_file]);
    }

    /**
     * Whether a plugin must not be deferred. A deferred plugin is included after the
     * plugins_loaded hooks it registers for itself have already run (WooCommerce starts on
     * plugins_loaded at priority -1), and the plugins that extend it load before it, so a
     * parent plugin is never deferred: a well-known parent or a parent in the dependency map.
     */
    public static function is_defer_unsafe(string $plugin_file): bool {
        if (self::is_parent_plugin($plugin_file)) {
            return true;
        }

        $deps = self::init();
        $map = $deps->get_dependency_map();
        if ($deps->map_parents === null) {
            $deps->map_parents = [];
            foreach ($map as $parents) {
                foreach ((array) $parents as $parent) {
                    $deps->map_parents[(string) $parent] = true;
                }
            }
        }
        return isset($deps->map_parents[$plugin_file]);
    }

    /**
     * Get human-readable name for parent plugin
     */
    public static function get_parent_name(string $plugin_file): string {
        $names = [
            'woocommerce/woocommerce.php' => 'WooCommerce',
            'elementor/elementor.php' => 'Elementor',
            'elementor-pro/elementor-pro.php' => 'Elementor Pro',
            'advanced-custom-fields/acf.php' => 'ACF',
            'advanced-custom-fields-pro/acf.php' => 'ACF PRO',
        ];

        if (isset($names[$plugin_file])) {
            return $names[$plugin_file];
        }
        $dir = dirname($plugin_file);
        return $dir !== '.' ? basename($dir) : (string) pathinfo($plugin_file, PATHINFO_FILENAME);
    }
}
