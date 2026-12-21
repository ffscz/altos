<?php

if (!defined('ABSPATH')) {
    exit;
}

if (!defined('SAPM_VERSION')) {
    define('SAPM_VERSION', '2.0.4');
}
if (!defined('SAPM_OPTION_KEY')) {
    define('SAPM_OPTION_KEY', 'sapm_plugin_rules');
}
if (!defined('SAPM_MENU_SNAPSHOT_OPTION')) {
    define('SAPM_MENU_SNAPSHOT_OPTION', 'sapm_menu_snapshots');
}
if (!defined('SAPM_DEBUG')) {
    define('SAPM_DEBUG', defined('WP_DEBUG') && WP_DEBUG);
}

if (!class_exists('ALTOS_Signed_Access', false) && is_file(__DIR__ . '/class-altos-signed-access.php')) {
    require_once __DIR__ . '/class-altos-signed-access.php';
}

class SAPM_Core {

    private static $instance = null;

    /** @var bool Admin safe mode of this browser (signed cookie or emergency link): nothing is filtered. */
    private $admin_safe_mode = false;

    /** @var array|null Preview of unsaved rules used for this one request (ALTOS_Signed_Access). */
    private $preview = null;

    /** @var array Rules configuration */
    private $rules = [];

    /**
     * Network rules of a multisite: site option in the format of sapm_plugin_rules, a layer under the rules of the
     * site (get_network_rule()). Never read on a single site.
     */
    public const NETWORK_RULES_OPTION = 'altos_network_rules';

    /** @var array|null Network rules (multisite only, see NETWORK_RULES_OPTION), read on first use */
    private $network_rules = null;

    /**
     * Locked network rules: site option [target][plugin] => true over the targets of NETWORK_RULES_OPTION. A locked
     * rule applies before every rule of the site (get_enforced_rule()); a lock without a network rule does nothing.
     */
    public const NETWORK_ENFORCED_OPTION = 'altos_network_enforced';

    /** @var array|null Locks of the network rules, read on first use and only when there are network rules */
    private $network_enforced = null;

    /** @var array<string,bool> Plugins whose locked network rule decided this request */
    private $enforced_this_request = [];

    /** @var string Current admin screen */
    private $current_screen_id = '';

    /** @var array Plugins disabled in this request */
    private $disabled_this_request = [];

    /** @var array Plugins deferred (defer) in this request */
    private $deferred_this_request = [];

    /** @var array Plugins safelisted (AJAX/REST/Cron) */
    private $safelisted = [];

    /** @var string Current request type */
    private $request_type = 'admin';

    /** @var array Rules for request types (AJAX/REST/Cron/CLI) */
    private $request_type_rules = [];

    private $request_type_keep_cache = [];

    /** @var array Conditional rules (device / user), see get_conditionally_disabled() */
    private $conditional_rules = [];

    /** @var string Option key for conditional rules */
    private const CONDITIONAL_RULES_OPTION = 'sapm_conditional_rules';

    /**
     * Switch "Speed up the admin" (Simple Overview, Settings). Autoloaded, missing means on. When it is off,
     * admin screens, AJAX and REST requests load every plugin (no rules of ALTOS apply to them).
     */
    public const ADMIN_FILTERING_OPTION = 'sapm_admin_filtering';

    /** Request types the admin filtering switch covers. */
    private const ADMIN_FILTERING_TYPES = ['admin', 'ajax', 'rest'];

    /** @var array<string,bool> Conditional rules that matched in this request (rule id => true), see condition_rule_id() */
    private $condition_matches = [];

    /** @var array<string,string> Plugin => id of the conditional rule that matched it in this request */
    private $condition_match_rule = [];

    /** @var string|null AJAX action for smart detection */
    private $ajax_action = null;

    /** @var string|null REST namespace for smart detection */
    private $rest_namespace = null;

    /**
     * Definitions of admin screen patterns
     * Key = internal ID, value = [label, pattern callback]
     */
    private $screen_definitions = [];

    /** @var bool Protection against double bootstrap */
    private $bootstrapped = false;

    /** @var bool Performance measurement enabled */
    private $perf_enabled = false;
    /** @var bool Frontend perf tracking enabled from an unverified logged-in cookie hint */
    private $perf_frontend_unverified = false;
    /** @var bool Sampled page view of an anonymous visitor (frontend Performance sampling on) */
    private $perf_visitor = false;

    /** @var float */
    private $perf_start = 0;

    /** @var array */
    private $perf_times = [];

    /** @var array */
    private $perf_loaded = [];

    /** @var array */
    private $perf_deferred_loaded = [];

    /** @var array<string,array{ms:float,callbacks:int}> Late load cost of each deferred plugin (include plus replayed callbacks) */
    private $perf_deferred_ms = [];

    /** @var array<string,array<string,bool>> Callbacks already run by replay_missed_callbacks(), hook => [callback id => true] */
    private $deferred_replayed = [];

    /** @var bool load_deferred_plugins() ran in this request */
    private $deferred_loading_done = false;

    /**
     * Actions without arguments a deferred plugin may hook too late. At plugins_loaded:999 only plugins_loaded
     * has (partly) fired; the others fire later and run the plugin's callbacks on their own. They are listed so
     * a deferred load that ever runs later (another caller, a nested do_action) still catches up exactly once.
     */
    public const DEFER_REPLAY_HOOKS = ['plugins_loaded', 'setup_theme', 'after_setup_theme', 'init'];

    /** @var array */
    private $perf_query_counts = [];

    /** @var int */
    private $perf_query_total = 0;

    /** @var array */
    /** Queries since the previous plugin_loaded while plugin files load (they belong to the next plugin). */
    private $perf_pending_queries = 0;

    /** @var string */
    /** plugins_loaded ran: file loading is over, the profiler attributes the rest. */
    private $perf_includes_done = false;

    /** @var array Cached plugin resolution for query attribution by plugin directory */
    /** @var array<string,bool> option filter => the include start was marked once (option_active_plugins, sitewide). */
    private $perf_marked = [];

    /** The sample decision of an admin or frontend request is still to be made (start_profiler()). */
    private $perf_sample_open = false;

    /** start_profiler() ran. */
    private $perf_profiler_checked = false;

    /** OPcache misses when the profiler started, null when OPcache status is not readable. */
    private $perf_opcache_misses = null;

    /** @var bool */
    private $perf_snapshot_saved = false;

    /** @var int|null Frozen query_total value for accurate frontend bar display */
    private $perf_query_total_frozen = null;
    /** @var array Plugins announced by the deactivate_plugin action in this request, [file => true]. */
    private $deactivation_targets = [];
    /** @var bool Re-entrancy flags: our own raw reads pass the filters untouched. */
    private $reading_raw = false;
    private $reading_raw_sitewide = false;

    /** @var bool|null Per-request cache of multilingual_active(). */
    private $multilingual_cache = null;

    /** Plugin folders whose language directories ("/en/wp-json/") may precede the REST prefix. */
    const MULTILINGUAL_PLUGINS = ['sitepress-multilingual-cms', 'polylang', 'polylang-pro', 'translatepress-multilingual', 'weglot', 'nagatapress'];

    /** Core AJAX actions that check whether a plugin is active (see is_load_all_endpoint()). */
    private const PLUGIN_AJAX_ACTIONS = [
        'install-plugin', 'activate-plugin', 'update-plugin', 'delete-plugin', 'search-plugins', 'search-install-plugins',
        'edit-theme-plugin-file', 'check_plugin_dependencies',
    ];

    /** Fields that make a request a WooCommerce form (WC_Form_Handler), all of one row together. */
    private const WC_FORM_FIELDS = [
        ['woocommerce_checkout_place_order'], ['woocommerce_checkout_update_totals'], ['wc_reset_password'],
        ['login', 'username', 'password'], ['register', 'email'],
        ['add-to-cart'], ['update_cart'], ['apply_coupon'],
    ];

    /** Update checks of WordPress and ALTOS: their list of updates needs the updaters of every plugin. */
    private const UPDATE_CRON_HOOKS = ['wp_version_check', 'wp_update_plugins', 'wp_update_themes', 'sapm_cron_update_check', 'sapm_immediate_update_check'];

    /** Set when a request with hidden plugins was not allowed to write .htaccess. */
    private const PENDING_FLUSH_OPTION = 'altos_pending_rewrite_flush';

    /** Only one admin page an hour loads every plugin for it: some plugins flush the rules on every page. */
    private const FLUSHED_TRANSIENT = 'altos_rewrite_flushed';

    /** @var array<string,array{0:array,1:array}> Plugin list of this request and what the rules left of it, by site. */
    private $filtered_lists = [];
    /** @var array<string,bool> Deferred plugins that loaded already. */
    private $deferred_loaded = [];
    /** @var bool|null needs_every_plugin() as it was when plugins loaded. */
    private $needs_every_plugin = null;
    /** @var array Unfiltered active_plugins per blog id, as first seen by the filter in this request. */
    private $seen_active_plugins = [];
    /** @var bool Sampled request: profiled (ALTOS_Profiler) and stored. */
    private $perf_sampled = false;

    // ========================================
    // Request Type Performance Sampling
    // ========================================

    /** @var float Sampling rate for non-admin requests (0.0-1.0, e.g., 0.10 = 10%) */
    private const REQUEST_TYPE_SAMPLING_RATE = 0.10;

    /** @var bool Whether this request is sampled for performance tracking */
    private $is_sampled_request = false;

    /** @var string|null Current trigger identifier (action/endpoint/hook/command) */
    private $current_trigger = null;

    /** @var string|null Current cron hook name */
    private $cron_hook = null;

    /** @var string|null Current CLI command */
    private $cli_command = null;

    // ========================================
    // Mode: Manual vs Auto
    // ========================================

    /** @var string Current mode: 'manual' or 'auto' */
    private $mode = 'manual';

    /** @var string Option key for mode setting */
    private const MODE_OPTION_KEY = 'sapm_mode';

    /** @var float Confidence threshold for auto-rules (0.0-1.0) */
    private const AUTO_CONFIDENCE_THRESHOLD = 0.7;

    /**
     * Options read on most requests, several of them missing or stored without autoload. Without a persistent
     * object cache every one would cost its own query; wp_prime_option_caches() reads them in one and remembers
     * the missing ones (WordPress 6.4+).
     */
    private const PRIMED_OPTIONS = [
        'sapm_request_type_rules', 'sapm_conditional_rules', 'sapm_mode', 'sapm_admin_filtering',
        'sapm_protected_plugins', 'sapm_frontend_rules', 'sapm_frontend_settings',
        'sapm_update_optimizer_config', 'altos_ui_features', 'sapm_dependency_map_dirty',
        'altos_perf_db_version', 'sapm_mu_consent',
        'woocommerce_shop_page_id', 'woocommerce_cart_page_id', 'woocommerce_checkout_page_id', 'woocommerce_myaccount_page_id',
    ];

    /**
     * Singleton
     */
    public static function init(): self {
        if (self::$instance === null) {
            if (function_exists('wp_prime_option_caches')) {
                wp_prime_option_caches(self::PRIMED_OPTIONS);
            }
            self::$instance = new self();
            self::$instance->bootstrap();
        }
        return self::$instance;
    }

    private function __construct() {
        $this->define_screens();
        $this->load_rules();
        $this->load_request_type_rules();
        $this->load_conditional_rules();
        $this->load_mode();
        $this->detect_request_type();
    }

    private function bootstrap(): void {
        if ($this->bootstrapped) {
            return;
        }
        $this->bootstrapped = true;

        // The MU loader runs on every site of a network: a site where ALTOS is not active keeps its plugins.
        if ($this->active_on_current_site()) {
            $this->start();
            return;
        }
        // An MU plugin that loads later can activate ALTOS with a filter.
        add_action('muplugins_loaded', function (): void {
            if ($this->active_on_current_site()) {
                $this->start();
                // The network plugins are loaded by now: a filtered list would call the running ones inactive.
                remove_filter('site_option_active_sitewide_plugins', [$this, 'filter_plugins_multisite'], 1);
            }
        }, PHP_INT_MIN);
    }

    private function start(): void {
        // Signed access before any filtering: preview token, emergency link, admin safe-mode cookie.
        $this->detect_signed_access();

        // Main filter - runs very early
        add_filter('option_active_plugins', [$this, 'filter_plugins'], 1);
        add_filter('site_option_active_sitewide_plugins', [$this, 'filter_plugins_multisite'], 1);

        // Load deferred plugins (defer)
        add_action('plugins_loaded', [$this, 'load_deferred_plugins'], 999);

        // Prevent accidental deactivation caused by filtered plugin loads
        add_filter('pre_update_option_active_plugins', [$this, 'prevent_auto_deactivation'], 5, 3);
        add_filter('pre_update_site_option_active_sitewide_plugins', [$this, 'prevent_auto_network_deactivation'], 5, 3);
        add_action('deactivate_plugin', [$this, 'note_deactivation_target'], 0, 1);
        // add_option() runs no pre_update filter: repair right after the option is created.
        add_action('add_option_active_plugins', [$this, 'repair_added_active_plugins'], 5, 2);

        // What WordPress rebuilds from the loaded plugins must not lose the hidden ones.
        add_filter('pre_update_option_rewrite_rules', [$this, 'drop_partial_rewrite_rules'], PHP_INT_MAX);
        add_filter('flush_rewrite_rules_hard', [$this, 'allow_hard_rewrite_flush'], PHP_INT_MAX);
        add_action('admin_init', [$this, 'finish_rewrite_flush'], PHP_INT_MAX);
        add_action('admin_init', [$this, 'skip_partial_update_check'], 0);

        // The rules copy in the object cache must follow every write of the option, also
        // from WP-CLI, imports or other plugins, not only from the ALTOS settings page.
        foreach (['add_option_', 'update_option_', 'delete_option_'] as $option_hook) {
            add_action($option_hook . SAPM_OPTION_KEY, [__CLASS__, 'flush_rules_cache']);
        }

        // Dependency map cache (cascade blocking) is refreshed when plugins change.
        if (class_exists('SAPM_Dependencies')) {
            SAPM_Dependencies::register_cache_invalidation();
        }

        // Preview and admin safe mode load plugins by other rules than the saved ones: no measuring at all, so
        // neither the samples nor the last request panel show them as normal requests.
        if ($this->preview !== null || $this->admin_safe_mode) {
            return;
        }

        // Performance tracking (admin requests)
        $this->maybe_enable_perf_tracking();

        // Sampling-based performance tracking for AJAX/REST/Cron/CLI
        $this->maybe_enable_request_type_sampling();
    }

    /**
     * Separate early step before filter_plugins(): a valid preview token replaces the rules of its scope for this
     * request only (never saved); otherwise a valid admin safe-mode cookie or emergency link turns filtering off for
     * this browser. See ALTOS_Signed_Access for the threat model.
     */
    private function detect_signed_access(): void {
        if (!class_exists('ALTOS_Signed_Access')) {
            return;
        }
        $this->preview = ALTOS_Signed_Access::preview_for_request($this->request_type);
        if ($this->preview !== null) {
            if ($this->preview['scope'] === 'admin') {
                $this->rules = $this->preview['rules'];
            }
            return;
        }
        $this->admin_safe_mode = ALTOS_Signed_Access::admin_safe_mode_for_request($this->request_type);
    }

    /**
     * Is ALTOS active on the site of this request, on the site itself or for the network? The loader file can stay
     * behind when ALTOS is switched off without its deactivation hook (WP-CLI --skip-plugins, the database, a failed
     * update): its rules must not apply then, nobody could change them.
     */
    private function active_on_current_site(): bool {
        $multisite = function_exists('is_multisite') && is_multisite();
        if (!$multisite && defined('SAPM_PLUGIN_FILE')) {
            return true; // altos.php itself runs
        }
        $self = $this->get_self_plugin_basename();
        return ($multisite && isset($this->get_sitewide_plugins_raw()[$self]))
            || in_array($self, $this->get_active_plugins_raw(), true)
            || in_array($self, (array) get_option('active_plugins', []), true); // activated by a filter
    }

    /**
     * Is admin safe mode on for this request (every plugin loads)?
     */
    public function is_admin_safe_mode(): bool {
        return $this->admin_safe_mode;
    }

    /**
     * Preview applied to this request: [scope, user, expires] (without the rules), null when none.
     */
    public function get_preview(): ?array {
        if ($this->preview === null) {
            return null;
        }
        return ['scope' => $this->preview['scope'], 'user' => $this->preview['user'], 'expires' => $this->preview['expires']];
    }

    /**
     * Proposed rules of a preview of this scope, null when this request has none.
     */
    public function preview_rules(string $scope): ?array {
        return $this->preview !== null && $this->preview['scope'] === $scope ? $this->preview['rules'] : null;
    }

    /**
     * Enable performance tracking (admin only)
     */
    private function maybe_enable_perf_tracking(): void {
        if (!in_array($this->request_type, ['admin', 'frontend'], true)) {
            return;
        }

        // Only administrators are measured. Without a login cookie the request can not
        // belong to one, so anonymous admin hits (redirected to login later) cost nothing.
        if ($this->request_type === 'admin' && !$this->has_logged_in_cookie_hint()) {
            return;
        }

        if ($this->request_type === 'frontend') {
            // MU bootstrap can run before pluggable auth APIs are available.
            // Use logged-in cookie as early hint, then refine when possible.
            $cookie_hint = $this->has_logged_in_cookie_hint();
            $verified = function_exists('is_user_logged_in') && function_exists('current_user_can')
                && is_user_logged_in() && current_user_can('manage_options');
            // Without a login cookie: a visitor, measured only with frontend Performance sampling on, decided now so
            // that the visits that are not sampled cost nothing.
            if (!$cookie_hint && !$verified && !$this->begin_visitor_sample()) {
                return;
            }
            $frontend_default = $cookie_hint || $verified || $this->perf_visitor;
            // Remember that we only trusted a cookie *name*; verified in store_perf_snapshot().
            $this->perf_frontend_unverified = $cookie_hint && !$verified;

            $frontend_enabled = apply_filters('sapm_perf_frontend_enabled', $frontend_default);
            if (!$frontend_enabled) {
                return;
            }
        }

        $enabled = apply_filters('sapm_perf_enabled', true);
        if (!$enabled) {
            return;
        }

        $this->perf_enabled = true;
        // Decided when WordPress reads the plugin list (start_profiler()): $pagenow and the screen are known then.
        // A visitor's sample is decided already; with visitor sampling on, an administrator's view of the frontend
        // is never stored (store_perf_snapshot()), so it is not profiled either (the admin bar still gets its times).
        $admin_frontend_skipped = $this->request_type === 'frontend' && !$this->perf_visitor && $this->visitor_sampling_on();
        $this->perf_sample_open = !$this->perf_visitor && !$admin_frontend_skipped;
        $this->perf_sampled = $this->perf_visitor;
        $this->start_perf_timing();
        if (!$this->perf_visitor) {
            add_action('plugins_loaded', [$this, 'stop_unverified_profiler'], PHP_INT_MIN);
        }
        // Stored at the very end, after the whole request (M2), and verified there (the user is known by then).
        add_action('shutdown', [$this, 'store_perf_snapshot'], PHP_INT_MAX);
    }

    /**
     * File load timing of every plugin (cheap, the drawer and the admin bar show it). The profiler of a sampled
     * request starts in start_profiler().
     */
    private function start_perf_timing(): void {
        $this->perf_start = hrtime(true);
        add_filter('query', [$this, 'track_db_query'], 0);
        add_action('network_plugin_loaded', [$this, 'track_plugin_loaded'], 0, 1);
        add_action('plugin_loaded', [$this, 'track_plugin_loaded'], 0, 1);
        // The first plugin's time starts when WordPress reads the plugin list, not at the MU loader (M5).
        add_filter('option_active_plugins', [$this, 'mark_include_start'], PHP_INT_MAX);
        add_filter('site_option_active_sitewide_plugins', [$this, 'mark_include_start_network'], PHP_INT_MAX);
        add_action('plugins_loaded', [$this, 'end_perf_includes'], PHP_INT_MAX);
    }

    /**
     * Sample decision of an admin or frontend request and, on a sampled request, the profiler. Runs once, when
     * WordPress reads the plugin list (before the first plugin file loads) or at the latest at plugins_loaded.
     */
    private function start_profiler(): void {
        if ($this->perf_profiler_checked) {
            return;
        }
        $this->perf_profiler_checked = true;
        if ($this->perf_sample_open) {
            $this->perf_sample_open = false;
            $this->perf_sampled = $this->decide_perf_sample();
        }
        if (!$this->perf_sampled || $this->request_type === 'cli') {
            return;
        }
        foreach (['ALTOS_Profiler' => 'class-altos-profiler.php', 'SAPM_Perf_Store' => 'class-sapm-perf-store.php'] as $class => $file) {
            if (!class_exists($class, false) && is_file(__DIR__ . '/' . $file)) {
                require_once __DIR__ . '/' . $file;
            }
        }
        // A visitor's page view is measured without the hook profiler: it swaps plugin callbacks for wrappers, and a
        // page that code changed by looking a callback up by class could end up in a page cache for every visitor.
        if (!class_exists('ALTOS_Profiler', false) || !apply_filters('altos_profiler_enabled', !$this->perf_visitor, $this->request_type)) {
            return;
        }
        $plugins = $this->get_active_plugins_raw();
        if (is_multisite()) {
            $plugins = array_merge($plugins, array_keys((array) $this->get_sitewide_plugins_raw()));
        }
        ALTOS_Profiler::start(array_values(array_unique(array_map('strval', $plugins))));
        $status = function_exists('opcache_get_status') ? @opcache_get_status(false) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- restricted by opcache.restrict_api on some hosts.
        if (is_array($status) && isset($status['opcache_statistics']['misses'])) {
            $this->perf_opcache_misses = (int) $status['opcache_statistics']['misses'];
        }
    }

    /** The login cookie was only a hint: a customer or an editor is not measured, so their callbacks stay untouched. */
    public function stop_unverified_profiler(): void {
        if (!$this->perf_sampled || $this->perf_visitor || in_array($this->request_type, ['cron', 'cli'], true) || $this->is_admin_cookie()) {
            return;
        }
        $this->perf_sampled = false;
        if (class_exists('ALTOS_Profiler', false)) {
            ALTOS_Profiler::stop();
        }
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    public function mark_include_start($value) {
        return $this->mark_include('site', $value);
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    public function mark_include_start_network($value) {
        return $this->mark_include('network', $value);
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private function mark_include(string $which, $value) {
        if (empty($this->perf_marked[$which]) && did_action('muplugins_loaded') && !did_action('plugins_loaded')) {
            $this->perf_marked[$which] = true;
            if ($which === 'site') {
                $this->start_profiler();
            }
            $this->perf_start = hrtime(true);
            $this->perf_pending_queries = 0;
        }
        return $value;
    }

    public function end_perf_includes(): void {
        $this->start_profiler();
        $this->stop_unverified_profiler(); // without the loader file the profiler starts only here
        $this->perf_includes_done = true;
        $this->perf_pending_queries = 0;
        remove_filter('option_active_plugins', [$this, 'mark_include_start'], PHP_INT_MAX);
        remove_filter('site_option_active_sitewide_plugins', [$this, 'mark_include_start_network'], PHP_INT_MAX);
    }

    /**
     * Is this admin or frontend request sampled (stored and profiled)? 1 in altos_perf_sample_rate; in auto mode an
     * admin screen is sampled on every request until it has the target number of samples (SAPM_Perf_Store). The
     * decision reads only autoloaded options, so a request with a forged login cookie costs no query; it is
     * verified before anything is stored.
     */
    private function decide_perf_sample(): bool {
        if (defined('SAPM_FORCE_SAMPLING') && SAPM_FORCE_SAMPLING) {
            return true;
        }
        if (!class_exists('SAPM_Perf_Store', false) && is_file(__DIR__ . '/class-sapm-perf-store.php')) {
            require_once __DIR__ . '/class-sapm-perf-store.php';
        }
        if (!class_exists('SAPM_Perf_Store', false)) {
            return false;
        }
        if ($this->request_type === 'admin' || $this->request_type === 'frontend') {
            // Only a plain GET is stored (is_plain_page_view()), and ALTOS screens never: do not profile the rest.
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- compared with a constant.
            $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : 'GET';
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing check.
            $page = isset($_GET['page']) && is_string($_GET['page']) ? strtolower($_GET['page']) : '';
            if ($method !== 'GET' || ($this->request_type === 'admin' && strpos($page, 'altos') === 0)) {
                return false;
            }
        }
        if ($this->request_type === 'admin') {
            $screen = $this->get_current_screen_early();
            return SAPM_Perf_Store::should_sample('admin', $screen, true, $this->mode === 'auto');
        }
        return SAPM_Perf_Store::sample_rate_hit($this->request_type);
    }

    /** Frontend switch "Performance sampling": the frontend numbers come from anonymous visitors. */
    private function visitor_sampling_on(): bool {
        $settings = function_exists('get_option') ? get_option('sapm_frontend_settings', []) : [];
        return is_array($settings) && !empty($settings['sampling_enabled']);
    }

    /**
     * Sample decision of a visitor's page view (no login cookie): frontend Performance sampling on, a GET, and
     * 1 in altos_perf_sample_rate. sapm_frontend_settings is primed with the other options of the MU loader, so an
     * anonymous request costs no query.
     */
    private function begin_visitor_sample(): bool {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- compared with a constant.
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : 'GET';
        // wp-login.php, comment posts and the like load every plugin: not a page view (bots hit wp-login.php a lot).
        if ($method !== 'GET' || !$this->visitor_sampling_on() || $this->is_load_all_endpoint()) {
            return false;
        }
        if (!class_exists('SAPM_Perf_Store', false) && is_file(__DIR__ . '/class-sapm-perf-store.php')) {
            require_once __DIR__ . '/class-sapm-perf-store.php';
        }
        if (!class_exists('SAPM_Perf_Store', false)) {
            return false;
        }
        if (!(defined('SAPM_FORCE_SAMPLING') && SAPM_FORCE_SAMPLING) && !SAPM_Perf_Store::sample_rate_hit('frontend')) {
            return false;
        }
        // WooCommerce API calls are never stored (store_perf_snapshot()): do not measure them either. The MU loader
        // has not loaded the frontend class yet; it is needed for this request anyway (filter_non_admin_plugins()).
        $this->ensure_frontend_class();
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing check.
        if (class_exists('SAPM_Frontend', false) && SAPM_Frontend::is_wc_api_request(is_array($_GET) ? $_GET : [])) {
            return false;
        }
        $this->perf_visitor = true;
        return true;
    }

    /**
     * Early hint whether request likely belongs to a logged-in user.
     * Works even before pluggable auth APIs are available.
     */
    private function has_logged_in_cookie_hint(): bool {
        if (defined('LOGGED_IN_COOKIE') && isset($_COOKIE[LOGGED_IN_COOKIE]) && $_COOKIE[LOGGED_IN_COOKIE] !== '') {
            return true;
        }

        if (!is_array($_COOKIE) || empty($_COOKIE)) {
            return false;
        }

        foreach ($_COOKIE as $cookie_name => $cookie_value) {
            if (!is_string($cookie_name) || $cookie_value === '') {
                continue;
            }

            if (strpos($cookie_name, 'wordpress_logged_in_') === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Query counter. While plugin files load, the queries since the previous plugin_loaded belong to the plugin
     * that loads next (track_plugin_loaded()); later the profiler gives each query to the plugin whose callback
     * runs. No backtrace.
     *
     * Not typed: an earlier `query` filter may return a non-string (e.g. false
     * to cancel the query); the value must pass through untouched.
     *
     * @param mixed $query
     * @return mixed
     */
    public function track_db_query($query) {
        if (!$this->perf_enabled || !is_string($query)) {
            return $query;
        }
        $this->perf_query_total++;
        if (!$this->perf_includes_done) {
            $this->perf_pending_queries++;
        }
        return $query;
    }

    /**
     * Track plugin loads
     */
    public function track_plugin_loaded(string $plugin): void {
        if (!$this->perf_enabled) {
            return;
        }

        $now = hrtime(true);
        $plugin_key = function_exists('plugin_basename') ? plugin_basename($plugin) : $plugin;

        $this->perf_times[$plugin_key] = ($this->perf_times[$plugin_key] ?? 0) + ($now - $this->perf_start) / 1e9;
        if ($this->perf_pending_queries > 0) {
            $this->perf_query_counts[$plugin_key] = ($this->perf_query_counts[$plugin_key] ?? 0) + $this->perf_pending_queries;
            $this->perf_pending_queries = 0;
        }
        $this->perf_loaded[] = $plugin_key;
        $this->perf_start = $now;
    }

    /**
     * Store the sample of a sampled admin or frontend request, at shutdown. Only a verified administrator's plain
     * page view counts: GET with status 200 (M17), no preview of proposed rules, not an ALTOS screen (all plugins
     * load there, M10).
     */
    public function store_perf_snapshot(): void {
        if (!$this->perf_enabled || $this->perf_snapshot_saved) {
            return;
        }
        $this->perf_snapshot_saved = true;
        $profile = class_exists('ALTOS_Profiler', false) ? ALTOS_Profiler::results() : null;
        if (class_exists('ALTOS_Profiler', false)) {
            ALTOS_Profiler::stop();
        }
        // A visitor's view needs no login (and must still have none); everything else only a verified administrator's.
        $allowed = $this->perf_visitor ? !$this->has_logged_in_cookie_hint() : $this->is_verified_admin_request();
        if (!$this->perf_sampled || !class_exists('SAPM_Perf_Store', false) || !$this->is_plain_page_view() || !$allowed) {
            return;
        }
        if ($this->request_type === 'frontend') {
            // With visitor sampling on, the frontend numbers are the visitors' only: an administrator's view
            // usually loads every plugin (admin bypass) and would mix in requests no visitor gets.
            if (!$this->perf_visitor && $this->visitor_sampling_on()) {
                return;
            }
            // WooCommerce API calls (?wc-ajax=, ?add-to-cart=), previews and wp-login.php load every plugin: not a
            // page view.
            if ($this->is_load_all_endpoint() || (class_exists('SAPM_Frontend', false) && SAPM_Frontend::is_editor_or_preview_request())) {
                return;
            }
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing check.
        if ($this->request_type === 'admin' && strpos(sanitize_key(wp_unslash($_GET['page'] ?? '')), 'altos') === 0) {
            return;
        }
        $payload = $this->build_current_perf_payload();
        if ($payload === null) {
            return;
        }
        if ($this->request_type === 'admin') {
            $screen = $this->get_current_screen_early();
        } else {
            $screen = class_exists('SAPM_Frontend', false) ? SAPM_Frontend::init($this)->detect_context() : '';
        }
        if ($screen === '') {
            return;
        }
        $plugins = $this->combine_perf($payload, $profile);
        if ($this->request_type === 'admin') {
            $this->store_admin_screen_sampling($screen, $plugins);
        }
        $this->store_perf_aggregate($this->request_type, $screen, $plugins, $profile);
    }

    /** GET with status 200 and no preview: the request a visitor or an administrator really gets. */
    private function is_plain_page_view(): bool {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- compared with a constant.
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : 'GET';
        $status = function_exists('http_response_code') ? http_response_code() : 200;
        return $method === 'GET' && ($status === 200 || $status === false) && $this->preview === null;
    }

    /**
     * Cost of each plugin in this request: file load (include) plus work in its hooks (profiler).
     *
     * @return array<string,array{incl_ms:float,hook_ms:float,ms:float,calls:int,queries:int}>
     */
    private function combine_perf(array $payload, ?array $profile): array {
        $out = [];
        foreach ((array) $payload['plugins'] as $file => $seconds) {
            $out[(string) $file] = ['incl_ms' => round((float) $seconds * 1000, 3), 'hook_ms' => 0.0, 'calls' => 0, 'queries' => (int) ($payload['query_counts'][$file] ?? 0)];
        }
        foreach ((array) ($profile['plugins'] ?? []) as $file => $p) {
            $file = (string) $file;
            if ($file === '' || $file[0] === '#') {
                continue;
            }
            if (!isset($out[$file])) {
                $out[$file] = ['incl_ms' => 0.0, 'hook_ms' => 0.0, 'calls' => 0, 'queries' => 0];
            }
            $out[$file]['hook_ms'] = (float) $p['hooks_ms'];
            $out[$file]['calls'] = (int) $p['calls'];
            $out[$file]['queries'] += (int) $p['queries'];
        }
        foreach ($out as $file => $p) {
            $out[$file]['ms'] = round($p['incl_ms'] + $p['hook_ms'], 3);
        }
        return $out;
    }

    /**
     * Daily aggregate and request log (SAPM_Perf_Store), written next to the legacy sampling rows.
     *
     * @param array<string,array{incl_ms:float,hook_ms:float,ms:float,calls:int,queries:int}> $plugins
     */
    private function store_perf_aggregate(string $type, string $screen_id, array $plugins, ?array $profile): void {
        if (!$plugins) {
            return;
        }
        if ($type === 'frontend') {
            $settings = get_option('sapm_frontend_settings', []);
            $hashed = [!empty($settings['enabled']) ? get_option('sapm_frontend_rules', []) : [], $this->conditional_rules];
        } else {
            // Network rules count only when there are some, so the hash of a single site (and of a network without
            // network rules) stays the same.
            $hashed = [$this->rules, $this->conditional_rules];
            if ($this->get_network_rules()) {
                $hashed[] = $this->get_network_rules();
                if ($this->get_network_enforced()) {
                    $hashed[] = $this->get_network_enforced();
                }
            }
        }
        $rules_hash = substr(md5((string) wp_json_encode($hashed)), 0, 8);
        $rows = [];
        $plugins_ms = 0.0;
        $hooks_ms = 0.0;
        foreach ($plugins as $file => $p) {
            $plugins_ms += $p['ms'];
            $hooks_ms += $p['hook_ms'];
            // A deferred plugin is stored on its own (store_defer_aggregate()), so the screen rows hold only
            // plugins that loaded normally.
            if (!isset($this->perf_deferred_ms[$file])) {
                $rows[$file] = $p;
            }
        }
        $loaded = array_values(array_unique(array_merge($this->perf_loaded, $this->perf_deferred_loaded)));
        sort($loaded);
        $start = isset($_SERVER['REQUEST_TIME_FLOAT']) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : 0.0; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- numeric, set by PHP.
        $wall = $start > 0 ? (microtime(true) - $start) * 1000 : $plugins_ms;
        SAPM_Perf_Store::record([
            'request_type' => $type,
            'screen_key'   => $screen_id,
            'rules_hash'   => $rules_hash,
            'total_ms'     => round($wall, 3),
            'plugins_ms'   => round($plugins_ms, 3),
            'hooks_ms'     => round($hooks_ms, 3),
            'overhead_ms'  => (float) ($profile['overhead_ms'] ?? 0),
            'queries'      => (int) $this->perf_query_total,
            'memory_kb'    => (int) round(memory_get_peak_usage() / 1024),
            'plugins'      => $rows,
            'conditions'   => array_keys($this->condition_matches),
            'load_hash'    => substr(md5(implode(',', $loaded)), 0, 8),
            'cold'         => $this->is_cold_request(),
            // Anonymous visitors only add to the daily totals (bounded rows); the request log keeps admin views.
            'log'          => !$this->perf_visitor,
            'aggregate_only' => $this->perf_visitor,
        ]);
        $this->store_defer_aggregate($screen_id, $rules_hash, $plugins);
    }

    /**
     * More than 20 scripts compiled during the request: OPcache was cold (after a deploy, a restart or a reset).
     * A full OPcache misses on every request; that is the normal state of such a site, not a cold request.
     */
    private function is_cold_request(): bool {
        if ($this->perf_opcache_misses === null || !function_exists('opcache_get_status')) {
            return false;
        }
        $status = @opcache_get_status(false); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- see start_profiler().
        return is_array($status) && empty($status['cache_full']) && isset($status['opcache_statistics']['misses'])
            && (int) $status['opcache_statistics']['misses'] - $this->perf_opcache_misses > 20;
    }

    /**
     * Late load cost of deferred plugins (include plus replayed callbacks) as request type "defer" of the daily
     * aggregate, so SAPM_Perf_Store::get_defer_effect() can compare it with the plain load time.
     */
    private function store_defer_aggregate(string $screen_id, string $rules_hash, array $measured = []): void {
        if (empty($this->perf_deferred_ms) || !class_exists('SAPM_Perf_Store')) {
            return;
        }
        $plugins = [];
        $total = 0.0;
        foreach ($this->perf_deferred_ms as $plugin_file => $cost) {
            // late include plus the replayed callbacks, plus the work in its hooks for the rest of the request
            $hook = (float) ($measured[$plugin_file]['hook_ms'] ?? 0);
            $ms = (float) $cost['ms'] + $hook;
            $plugins[(string) $plugin_file] = ['ms' => $ms, 'incl_ms' => (float) $cost['ms'], 'hook_ms' => $hook, 'queries' => (int) ($measured[$plugin_file]['queries'] ?? 0)];
            $total += $ms;
        }
        SAPM_Perf_Store::record([
            'request_type' => SAPM_Perf_Store::DEFER_TYPE,
            'screen_key'   => $screen_id,
            'rules_hash'   => $rules_hash,
            'total_ms'     => $total,
            'queries'      => 0,
            'plugins'      => $plugins,
        ]);
    }

    /**
     * Freeze the query_total counter at its current value.
     * Called by the frontend bar renderer before doing any overhead queries,
     * so the displayed query count reflects the page, not SAPM rendering.
     */
    public function freeze_query_total(): void {
        if ($this->perf_enabled && $this->perf_query_total_frozen === null) {
            $this->perf_query_total_frozen = $this->perf_query_total;
        }
    }

    /**
     * Get runtime performance payload for the current request.
     * Used by frontend drawer to show exact per-page values without waiting for transient fallback.
     */
    public function get_runtime_perf_snapshot(): ?array {
        if (!$this->perf_enabled) {
            return null;
        }

        return $this->build_current_perf_payload();
    }

    /**
     * Build current request performance payload.
     */
    private function build_current_perf_payload(): ?array {
        if (empty($this->perf_times)) {
            return null;
        }

        $context = $this->build_perf_context_label();

        return [
            'captured_at' => time(),
            'request_type' => defined('REQUEST_ADMIN') ? REQUEST_ADMIN : $this->request_type,
            'context' => $context,
            'uri' => sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) ) ?? '',
            'plugins' => $this->perf_times,
            'total_ms' => round(array_sum($this->perf_times) * 1000, 3),
            'query_counts' => $this->perf_query_counts,
            'query_total' => $this->perf_query_total_frozen ?? $this->perf_query_total,
            'loaded_plugins' => array_values(array_unique($this->perf_loaded)),
            'deferred_loaded' => array_values(array_unique($this->perf_deferred_loaded)),
        ];
    }

    /**
     * Store admin screen sampling data to database for Auto mode suggestions
     * 
     * @param string $screen_id The screen identifier (e.g., 'dashboard', 'edit-post', 'options-general')
     * @param array<string,array{ms:float,queries:int}> $plugins Plugin costs from combine_perf().
     */
    private function store_admin_screen_sampling(string $screen_id, array $plugins): void {
        // Skip if SAPM_Database class doesn't exist
        if (!class_exists('SAPM_Database')) {
            return;
        }

        $samples = [];
        foreach ($plugins as $plugin_file => $p) {
            if (isset($this->perf_deferred_ms[$plugin_file])) {
                continue;
            }
            $samples[] = [
                'request_type' => 'admin',
                'trigger_name' => 'screen:' . $screen_id,
                'plugin_file' => $plugin_file,
                'load_time_ms' => (float) $p['ms'],
                'query_count' => (int) $p['queries'],
            ];
        }
        SAPM_Database::store_samples($samples);
    }

    // ========================================
    // Request Type Performance Sampling Methods
    // ========================================

    /**
     * Enable sampling-based performance tracking for AJAX/REST/Cron/CLI requests
     */
    private function maybe_enable_request_type_sampling(): void {
        // Only for non-admin request types
        if (!in_array($this->request_type, ['ajax', 'rest', 'cron', 'cli'], true)) {
            return;
        }

        // Only an administrator's AJAX or REST request is stored, so without a login cookie nothing is measured.
        if (in_array($this->request_type, ['ajax', 'rest'], true) && !$this->has_logged_in_cookie_hint()) {
            return;
        }

        // Check if sampling is enabled via filter
        $sampling_enabled = apply_filters('sapm_request_type_sampling_enabled', true);
        if (!$sampling_enabled) {
            return;
        }

        // Determine sampling rate (can be overridden via filter)
        $sampling_rate = apply_filters('sapm_request_type_sampling_rate', self::REQUEST_TYPE_SAMPLING_RATE);

        // Force sampling for debug mode
        if (defined('SAPM_FORCE_SAMPLING') && SAPM_FORCE_SAMPLING) {
            $sampling_rate = 1.0;
        }

        // Random sampling decision. Use mt_rand because this can run from the
        // MU loader before WordPress pluggable functions are available.
        // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_mt_rand
        if (mt_rand(1, 10000) / 10000 > $sampling_rate) {
            return;
        }

        // This request is selected for sampling
        $this->is_sampled_request = true;
        $this->perf_sampled = true;
        $this->current_trigger = $this->detect_current_trigger();

        // Enable performance tracking for this request
        $this->perf_enabled = true;
        $this->start_perf_timing();
        add_action('plugins_loaded', [$this, 'stop_unverified_profiler'], PHP_INT_MIN);
        add_action('shutdown', [$this, 'store_request_type_perf_sample'], PHP_INT_MAX);
    }

    /**
     * Detect current trigger identifier based on request type
     */
    private function detect_current_trigger(): string {
        switch ($this->request_type) {
            case 'ajax':
                $action = $this->get_ajax_action();
                return $action !== null && $action !== '' ? 'ajax:' . $action : 'ajax:unknown';

            case 'rest':
                $namespace = $this->get_rest_namespace();
                $endpoint = $this->get_rest_endpoint();
                if ($namespace) {
                    return 'rest:' . $namespace . ($endpoint ? '/' . $endpoint : '');
                }
                return 'rest:unknown';

            case 'cron':
                $hook = $this->get_cron_hook();
                return $hook !== null && $hook !== '' ? 'cron:' . $hook : 'cron:unknown';

            case 'cli':
                $command = $this->get_cli_command();
                return $command !== null && $command !== '' ? 'cli:' . $command : 'cli:unknown';

            default:
                return $this->request_type . ':unknown';
        }
    }

    /**
     * Get REST endpoint (route after namespace)
     */
    private function get_rest_endpoint(): ?string {
        if ($this->request_type !== 'rest') {
            return null;
        }

        return self::rest_route_parts($this->get_rest_route())['endpoint'];
    }

    /**
     * Get current cron hook name
     */
    private function get_cron_hook(): ?string {
        if ($this->cron_hook !== null) {
            return $this->cron_hook;
        }

        // Try to detect from doing_action
        if (function_exists('current_action') && $this->request_type === 'cron') {
            $action = current_action();
            if ($action && $action !== 'shutdown') {
                $this->cron_hook = $action;
                return $this->cron_hook;
            }
        }

        // Try to get from $_GET or doing_cron
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only access for routing/UI detection; no state change occurs.
        if (!empty($_GET['doing_wp_cron'])) {
            // We'll get the hook later via shutdown
            $this->cron_hook = 'wp_cron_batch';
        }

        // Try to detect scheduled event
        $crons = _get_cron_array();
        if (is_array($crons)) {
            $time = time();
            foreach ($crons as $timestamp => $cronhooks) {
                if ($timestamp > $time + 60) {
                    break;
                }
                foreach ($cronhooks as $hook => $args) {
                    $this->cron_hook = $hook;
                    return $this->cron_hook;
                }
            }
        }

        return $this->cron_hook;
    }

    /**
     * Get current CLI command
     */
    private function get_cli_command(): ?string {
        if ($this->cli_command !== null) {
            return $this->cli_command;
        }

        if (!defined('WP_CLI') || !WP_CLI) {
            return null;
        }

        $args = null;
        if (class_exists('WP_CLI') && method_exists('WP_CLI', 'get_runner')) {
            $runner = WP_CLI::get_runner();
            $runner_args = is_object($runner) ? $runner->arguments : null;
            if (is_array($runner_args) && !empty($runner_args)) {
                $args = $runner_args;
            }
        }
        if ($args === null) {
            global $argv;
            if (!is_array($argv) || count($argv) < 2) {
                return null;
            }
            $args = array_slice($argv, 1);
        }
        $this->cli_command = self::cli_command_from_args($args);
        return $this->cli_command;
    }

    /**
     * Command and subcommand from WP-CLI arguments, global flags (--path=...) skipped.
     */
    public static function cli_command_from_args(array $args): string {
        $parts = array_values(array_filter(array_map('strval', $args), static function ($arg) {
            return $arg !== '' && strpos($arg, '-') !== 0;
        }));
        return implode(' ', array_slice($parts, 0, 2));
    }

    /**
     * has_usable_map() with a fallback when an older dependencies class is loaded (mid-update MU phase).
     *
     * @param object $deps
     * @param array  $map
     */
    private static function deps_has_usable_map($deps, array $map): bool {
        if (method_exists($deps, 'has_usable_map')) {
            return (bool) $deps->has_usable_map();
        }
        return !empty($map);
    }

    /**
     * Store request type performance sample on shutdown
     * Uses SAPM_Database for storage instead of wp_options
     */
    /**
     * Verify the current visitor is an administrator using the auth cookie only
     * (does not populate the global current user, safe to call before `init`).
     */
    /**
     * The login cookie of an administrator, read from the stored roles: plugins that filter capabilities may not be
     * ready yet when this runs.
     */
    private function is_admin_cookie(): bool {
        $user_id = function_exists('wp_validate_auth_cookie') ? (int) wp_validate_auth_cookie('', 'logged_in') : 0;
        $user = $user_id ? get_userdata($user_id) : false;
        return $user && (!empty($user->allcaps['manage_options']) || (is_multisite() && is_super_admin($user_id)));
    }

    private function is_verified_admin_request(): bool {
        if (!function_exists('wp_validate_auth_cookie') || !function_exists('user_can')) {
            return false;
        }
        $user_id = wp_validate_auth_cookie('', 'logged_in');
        return $user_id && user_can((int) $user_id, 'manage_options');
    }

    /**
     * Only store samples for triggers that really exist on this site, so that
     * unauthenticated requests cannot flood the sampling table with made-up
     * AJAX actions or REST namespaces.
     */
    private function is_known_trigger(string $trigger): bool {
        if (strpos($trigger, 'ajax:') === 0) {
            $action = substr($trigger, 5);
            if ($action === '' || $action === 'unknown') {
                return false;
            }
            return has_action('wp_ajax_' . $action) || has_action('wp_ajax_nopriv_' . $action);
        }
        if (strpos($trigger, 'rest:') === 0) {
            $namespace = (string) $this->get_rest_namespace();
            if ($namespace === '' || !function_exists('rest_get_server')) {
                return false;
            }
            return in_array($namespace, rest_get_server()->get_namespaces(), true);
        }
        return true;
    }

    public function store_request_type_perf_sample(): void {
        if (!$this->is_sampled_request || empty($this->perf_times)) {
            return;
        }
        $profile = class_exists('ALTOS_Profiler', false) ? ALTOS_Profiler::results() : null;

        // AJAX and REST endpoints are reachable by anyone: only an administrator's request
        // may write samples (they drive the suggestions). Cron and WP-CLI are trusted.
        if (in_array($this->request_type, ['ajax', 'rest'], true) && !$this->is_verified_admin_request()) {
            return;
        }

        $trigger = $this->current_trigger ?: $this->request_type . ':unknown';
        if (!$this->is_known_trigger($trigger)) {
            return;
        }

        // Store each plugin sample to database: file load plus the work in its hooks.
        $payload = ['plugins' => $this->perf_times, 'query_counts' => $this->perf_query_counts];
        $samples = [];
        foreach ($this->combine_perf($payload, $profile) as $plugin => $p) {
            $samples[] = [
                'request_type' => $this->request_type,
                'trigger_name' => $trigger,
                'plugin_file' => $plugin,
                'load_time_ms' => round($p['ms'], 2),
                'query_count' => $p['queries'],
            ];
        }
        SAPM_Database::store_samples($samples);
        $this->store_condition_matches();
    }

    // Note: aggregate_request_type_sample() removed in v1.2.0
    // Aggregation now handled by SAPM_Database::store_samples() directly

    /**
     * Get aggregated performance data for request types
     * Now uses SAPM_Database for storage
     */
    public static function get_request_type_performance(): array {
        return SAPM_Database::get_sampling_data();
    }

    /**
     * Get formatted performance data for display
     * Now uses SAPM_Database for storage
     */
    public static function get_request_type_performance_formatted(): array {
        return SAPM_Database::get_sampling_data_formatted();
    }

    /**
     * Clear request type performance data
     * Now uses SAPM_Database for storage
     */
    public static function clear_request_type_performance(?string $request_type = null): bool {
        return SAPM_Database::clear_sampling_data($request_type);
    }

    /**
     * Check if current request is being sampled
     */
    public function is_sampled_request(): bool {
        return $this->is_sampled_request;
    }

    /**
     * Get current trigger identifier
     */
    public function get_current_trigger(): ?string {
        return $this->current_trigger;
    }

    private function build_perf_context_label(): string {
        if ($this->request_type === 'frontend') {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Read-only access for routing/UI detection; no state change occurs.
            $uri_path = wp_parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
            $uri_path = is_string($uri_path) && $uri_path !== '' ? $uri_path : '/';
            return 'frontend:' . $uri_path;
        }

        $context = 'admin';

        if (!empty($GLOBALS['pagenow'])) {
            $context .= ':' . sanitize_text_field($GLOBALS['pagenow']);
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only access for routing/UI detection; no state change occurs.
        if (!empty($_GET['post_type'])) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only access for routing/UI detection; no state change occurs.
            $context .= ' (post_type ' . sanitize_key( wp_unslash( $_GET['post_type'] ) ) . ')';
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Read-only access for routing/UI detection; no state change occurs.
        if (!empty($_GET['post']) && is_numeric($_GET['post'])) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only access for routing/UI detection; no state change occurs.
            $context .= ' (post #' . intval( wp_unslash( $_GET['post'] ) ) . ')';
        }

        return $context;
    }

    /**
     * Get rules
     */
    public function get_rules(): array {
        return $this->rules;
    }

    /**
     * Set rules (in-memory + invalidate cache).
     */
    public function set_rules(array $rules): void {
        $this->rules = $rules;
        self::flush_rules_cache();
    }

    /**
     * Drop the rules copy in the persistent object cache (Redis / Memcached).
     */
    public static function flush_rules_cache(): void {
        if (function_exists('wp_cache_delete')) {
            wp_cache_delete(SAPM_OPTION_KEY, 'sapm');
        }
    }

    /**
     * Get current screen ID
     */
    public function get_current_screen_id(): string {
        return $this->current_screen_id;
    }

    /**
     * Get screen definitions, with labels lazily injected on first call.
     *
     * Labels are NOT present in the raw `$this->screen_definitions` array
     * built at construction time - they are added here on demand so the
     * `__()` calls happen only when admin UI actually renders, never at
     * MU-loader / `option_active_plugins` filter time.
     */
    public function get_screen_definitions(): array {
        // Inject labels lazily - only once per request.
        if (!isset($this->screen_definitions_with_labels)) {
            $this->load_screen_labels();
            $defs = $this->screen_definitions;
            foreach ($defs as $id => &$def) {
                if (!isset($def['label'])) {
                    $def['label'] = $this->screen_label_cache[$id]
                        ?? ucwords(str_replace('_', ' ', $id));
                }
            }
            unset($def);
            $this->screen_definitions_with_labels = $defs;
        }
        return $this->screen_definitions_with_labels;
    }

    /** @var array|null Memoized labeled definitions (for admin UI) */
    private $screen_definitions_with_labels = null;

    /**
     * Get disabled plugins this request
     */
    public function get_disabled_this_request(): array {
        return array_values(array_keys($this->disabled_this_request));
    }

    /**
     * Get deferred plugins this request
     */
    public function get_deferred_this_request(): array {
        return array_values(array_keys($this->deferred_this_request));
    }

    /**
     * Get request type
     */
    public function get_request_type(): string {
        return $this->request_type;
    }

    /**
     * Unfiltered active_plugins as the filter first saw them in this request (current blog).
     */
    public function get_seen_active_plugins(): array {
        return $this->seen_active_plugins[self::current_blog_key()] ?? [];
    }

    /**
     * Is this admin request sampled (per-plugin query attribution and stored samples)?
     */
    public function is_perf_sampled(): bool {
        return $this->perf_sampled;
    }

    /** Is this request a sampled page view of a visitor (frontend Performance sampling)? */
    public function is_perf_visitor(): bool {
        return $this->perf_visitor;
    }

    /**
     * Plugin files ALTOS hid (disabled or deferred) in the current request.
     */
    private function get_hidden_this_request(): array {
        return array_values(array_unique(array_merge(
            array_map('strval', array_keys($this->disabled_this_request)),
            array_map('strval', array_keys($this->deferred_this_request))
        )));
    }

    /**
     * pre_update_option_rewrite_rules: rules made without the hidden plugins lack the addresses of their content
     * types, so every page of them would answer 404. Empty rules make WordPress build them again on the next request,
     * where every plugin loads (see needs_every_plugin()).
     *
     * @param mixed $value
     * @return mixed
     */
    public function drop_partial_rewrite_rules($value) {
        return $this->disabled_this_request && $value ? '' : $value;
    }

    /**
     * flush_rewrite_rules_hard: rules a hidden plugin adds to .htaccess would be lost. An admin page with
     * every plugin writes the file soon (finish_rewrite_flush()).
     *
     * @param mixed $hard
     * @return mixed
     */
    public function allow_hard_rewrite_flush($hard) {
        if (!$this->disabled_this_request) {
            return $hard;
        }
        if ($hard && function_exists('save_mod_rewrite_rules') && !is_multisite()) {
            update_option(self::PENDING_FLUSH_OPTION, '1', true);
        }
        return false;
    }

    /** From the autoloaded options: get_option() would ask the database for the missing option on every admin page. */
    private static function flush_is_pending(): bool {
        return isset(wp_load_alloptions()[self::PENDING_FLUSH_OPTION]);
    }

    public function finish_rewrite_flush(): void {
        if ($this->request_type === 'admin' && !$this->disabled_this_request && self::flush_is_pending()) {
            delete_option(self::PENDING_FLUSH_OPTION);
            set_transient(self::FLUSHED_TRANSIENT, 1, HOUR_IN_SECONDS);
            flush_rewrite_rules();
        }
    }

    /**
     * An update check without a hidden plugin would drop the offer of its own updater. WP-Cron, Plugins and Updates
     * check with every plugin loaded.
     */
    public function skip_partial_update_check(): void {
        if ($this->disabled_this_request) {
            remove_action('admin_init', '_maybe_update_plugins');
        }
    }

    /**
     * Prevent unintended plugin deactivation during filtered requests.
     *
     * Anything that reads active_plugins during a filtered request (e.g. activate_plugin())
     * gets our filtered list, and when it writes the option back the hidden plugins would be
     * deactivated for good. $old_value is that same filtered value (update_option() obtains it
     * via get_option()), so the comparison must use the raw stored list instead.
     */
    public function prevent_auto_deactivation($value, $old_value, $option) {
        if ($option !== 'active_plugins') {
            return $value;
        }

        // Only guard when SAPM is actively filtering plugins
        if (empty($this->disabled_this_request) && empty($this->deferred_this_request)) {
            return $value;
        }

        $new_plugins = is_array($value) ? array_values($value) : [];
        $raw_plugins = $this->get_active_plugins_raw();
        $hidden = $this->get_hidden_this_request();
        // Plugins the request explicitly manages (e.g. the one being deactivated) may leave
        // the list. Every other hidden plugin must stay active: activate_plugin() and the
        // upgrader write back the filtered list, which would deactivate them for good.
        $targets = $this->get_explicit_plugin_targets();

        // Only plugins that ALTOS itself hid from this request can have been dropped
        // by accident; any other removal is a legitimate change and must be kept.
        $accidental = [];
        foreach ($raw_plugins as $plugin) {
            if (in_array($plugin, $hidden, true) && !in_array($plugin, $new_plugins, true) && !in_array($plugin, $targets, true)) {
                $accidental[] = $plugin;
            }
        }
        if (empty($accidental)) {
            return $value;
        }
        if (defined('SAPM_DEBUG') && SAPM_DEBUG) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug-only, guarded by SAPM_DEBUG/WP_DEBUG.
            error_log('[SAPM] Restored plugins hidden by ALTOS into active_plugins: ' . implode(', ', $accidental));
        }
        $restored = [];
        foreach ($raw_plugins as $plugin) {
            if (in_array($plugin, $new_plugins, true) || in_array($plugin, $accidental, true)) {
                $restored[] = $plugin;
            }
        }
        foreach ($new_plugins as $plugin) {
            if (!in_array($plugin, $restored, true)) {
                $restored[] = $plugin;
            }
        }
        return $restored;
    }

    /**
     * Same protection for network-activated plugins (format [plugin => time]).
     */
    public function prevent_auto_network_deactivation($value, $old_value, $option) {
        if ($option !== 'active_sitewide_plugins') {
            return $value;
        }
        if (empty($this->disabled_this_request) && empty($this->deferred_this_request)) {
            return $value;
        }
        $new_plugins = is_array($value) ? $value : [];
        $raw_plugins = $this->get_sitewide_plugins_raw();
        $hidden = $this->get_hidden_this_request();
        $targets = $this->get_explicit_plugin_targets();

        $restored = $new_plugins;
        $accidental = [];
        foreach ($raw_plugins as $plugin => $time) {
            if (in_array((string) $plugin, $hidden, true) && !isset($new_plugins[$plugin]) && !in_array((string) $plugin, $targets, true)) {
                $restored[$plugin] = $time;
                $accidental[] = $plugin;
            }
        }
        if (empty($accidental)) {
            return $value;
        }
        if (defined('SAPM_DEBUG') && SAPM_DEBUG) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug-only, guarded by SAPM_DEBUG/WP_DEBUG.
            error_log('[SAPM] Restored plugins hidden by ALTOS into active_sitewide_plugins: ' . implode(', ', $accidental));
        }
        return $restored;
    }

    /**
     * deactivate_plugin action: this plugin is being deactivated on purpose.
     *
     * @param mixed $plugin
     */
    public function note_deactivation_target($plugin): void {
        if (is_string($plugin) && $plugin !== '') {
            $this->deactivation_targets[wp_normalize_path($plugin)] = true;
        }
    }

    /**
     * Key of the current site for per-site request state (switch_to_blog changes active_plugins).
     */
    private static function current_blog_key(): int {
        return function_exists('get_current_blog_id') ? (int) get_current_blog_id() : 1;
    }

    /**
     * add_option_active_plugins action. add_option() bypasses the pre_update filter, so a
     * list created from our filtered view (e.g. after the option was deleted) is repaired
     * here: plugins ALTOS hid in this request and that were active go back in.
     *
     * @param string $option
     * @param mixed  $value
     */
    public function repair_added_active_plugins($option, $value): void {
        $seen = $this->seen_active_plugins[self::current_blog_key()] ?? [];
        if (!is_array($value) || empty($seen)) {
            return;
        }
        $hidden = $this->get_hidden_this_request();
        if (empty($hidden)) {
            return;
        }
        $targets = $this->get_explicit_plugin_targets();
        $missing = [];
        foreach ($seen as $plugin) {
            if (in_array($plugin, $hidden, true) && !in_array($plugin, $value, true) && !in_array($plugin, $targets, true)) {
                $missing[] = $plugin;
            }
        }
        if (!empty($missing)) {
            update_option('active_plugins', array_values(array_merge($value, $missing)));
        }
    }

    /**
     * Username from the WordPress logged-in cookie, WITHOUT signature verification.
     *
     * Available at MU-loader time (before the pluggable auth functions exist), which is
     * when plugin loading is decided. Use it only as a hint for performance decisions
     * (e.g. per-user rules in a `sapm_admin_filtered_plugins` callback), never for
     * anything security-relevant: the cookie can be forged.
     */
    public static function get_logged_in_user_hint(): string {
        if (!is_array($_COOKIE)) {
            return '';
        }
        foreach ($_COOKIE as $name => $value) {
            if (!is_string($name) || !is_string($value) || strpos($name, 'wordpress_logged_in_') !== 0) {
                continue;
            }
            $parts = explode('|', $value);
            if (count($parts) === 4 && $parts[0] !== '') {
                return sanitize_user(wp_unslash($parts[0]), true);
            }
        }
        return '';
    }

    /**
     * Plugin basenames that the current request explicitly manages (activate, deactivate,
     * update, delete), read from the parameters WordPress core uses for these actions.
     * Empty when the request is not a plugin management action.
     */
    private function get_explicit_plugin_targets(): array {
        // deactivate_plugins() announces every plugin it removes, whoever calls it
        // (WP-CLI, cron, the upgrader, another plugin), so those may always leave.
        $hooked = array_keys($this->deactivation_targets);
        if (!$this->is_explicit_plugin_management_action()) {
            return $hooked;
        }

        $raw = [];
        // phpcs:disable WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only: only narrows which plugins may leave active_plugins; WordPress core verifies the nonce of the action itself.
        if (isset($_REQUEST['plugin']) && is_string($_REQUEST['plugin'])) {
            $raw[] = wp_unslash($_REQUEST['plugin']);
        }
        if (isset($_REQUEST['checked']) && is_array($_REQUEST['checked'])) {
            foreach (wp_unslash($_REQUEST['checked']) as $item) {
                if (is_string($item)) {
                    $raw[] = $item;
                }
            }
        }
        if (isset($_REQUEST['plugins']) && is_string($_REQUEST['plugins'])) {
            $raw = array_merge($raw, explode(',', wp_unslash($_REQUEST['plugins'])));
        }
        // phpcs:enable

        $targets = $hooked;
        foreach ($raw as $plugin) {
            $plugin = sanitize_text_field(wp_normalize_path(trim($plugin)));
            if ($plugin !== '' && strpos($plugin, '..') === false) {
                $targets[] = $plugin;
            }
        }
        return array_values(array_unique($targets));
    }

    /**
     * Detect explicit plugin management actions (activate/deactivate/update/delete)
     */
    private function is_explicit_plugin_management_action(): bool {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only access for routing/UI detection; no state change occurs.
        $action = sanitize_key( wp_unslash( $_REQUEST['action'] ?? '' ) );
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only access for routing/UI detection; no state change occurs.
        $action2 = sanitize_key( wp_unslash( $_REQUEST['action2'] ?? '' ) );
        $pagenow = $this->get_pagenow_early();

        $allowed_actions = [
            'activate',
            'activate-selected',
            'deactivate',
            'deactivate-selected',
            'activate-plugin',
            'deactivate-plugin',
            'delete-selected',
            'delete-plugin',
            'update-plugin',
            'update-selected',
            'upgrade-plugin',
            'enable-auto-update',
            'disable-auto-update',
        ];

        if (in_array($action, $allowed_actions, true) || in_array($action2, $allowed_actions, true)) {
            return true;
        }

        // Allow on plugin management pages when explicit action is present
        if (in_array($pagenow, ['plugins.php', 'update.php', 'update-core.php'], true)) {
            if ($action !== '' || $action2 !== '') {
                return true;
            }
        }

        return false;
    }

    // ========================================
    // Mode Management: Manual vs Auto
    // ========================================

    /**
     * Get current mode
     */
    public function get_mode(): string {
        return $this->mode;
    }

    /**
     * Set mode (manual or auto)
     */
    public function set_mode(string $mode): bool {
        if (!in_array($mode, ['manual', 'auto'], true)) {
            return false;
        }
        $this->mode = $mode;
        return update_option(self::MODE_OPTION_KEY, $mode, false);
    }

    /**
     * Load mode from database
     */
    private function load_mode(): void {
        $this->mode = get_option(self::MODE_OPTION_KEY, 'manual');
    }

    /**
     * Get auto-generated rule suggestions
     */
    public function get_auto_suggestions(?float $confidence_threshold = null): array {
        if ($confidence_threshold === null) {
            $confidence_threshold = self::AUTO_CONFIDENCE_THRESHOLD;
        }
        return SAPM_Database::generate_auto_rules($confidence_threshold);
    }

    /**
     * Definitions of admin screens with patterns.
     *
     * NOTE: Labels are built lazily by get_screen_definitions() / get_screen_label().
     * This avoids calling __() at MU-loader time, which would trigger WP 6.7+'s
     * `_load_textdomain_just_in_time` notice (textdomain is auto-loaded only at
     * the `init` action, which fires after MU plugins).
     */
    private function define_screens(): void {
        // Structure only - no __() calls here.
        // Format: def_id => [group, matcher, ?always_all, ?dynamic]
        $structure = [
            // === CORE WORDPRESS ===
            'dashboard'        => ['core',    fn($s) => $s === 'dashboard'],
            'posts_list'       => ['content', fn($s) => $s === 'edit-post'],
            'post_edit'        => ['content', fn($s) => $s === 'post'],
            'pages_list'       => ['content', fn($s) => $s === 'edit-page'],
            'page_edit'        => ['content', fn($s) => $s === 'page'],
            'media_library'    => ['content', fn($s) => $s === 'upload'],
            'media_edit'       => ['content', fn($s) => $s === 'attachment'],
            'comments'         => ['core',    fn($s) => $s === 'edit-comments'],
            'users_list'       => ['core',    fn($s) => $s === 'users'],
            'user_edit'        => ['core',    fn($s) => in_array($s, ['user-edit', 'profile'], true)],
            'plugins_page'     => ['core',    fn($s) => $s === 'plugins', /*always_all*/ true],
            'themes'           => ['core',    fn($s) => $s === 'themes'],
            'customizer'       => ['core',    fn($s) => $s === 'customize'],
            'widgets'          => ['core',    fn($s) => $s === 'widgets'],
            'menus'            => ['core',    fn($s) => $s === 'nav-menus'],
            'settings_general' => ['settings',fn($s) => $s === 'options-general'],
            'settings_other'   => ['settings',fn($s) => strpos($s, 'options-') === 0 && $s !== 'options-general'],
            'tools'            => ['core',    fn($s) => in_array($s, ['tools', 'import', 'export', 'site-health'], true)],

            // === WOOCOMMERCE ===
            'woo_products_list'=> ['woocommerce', fn($s) => $s === 'edit-product'],
            'woo_product_edit' => ['woocommerce', fn($s) => $s === 'product'],
            'woo_orders_list'  => ['woocommerce', fn($s) => in_array($s, ['edit-shop_order', 'woocommerce_page_wc-orders'], true)],
            'woo_order_edit'   => ['woocommerce', fn($s) => $s === 'shop_order'],
            'woo_settings'     => ['woocommerce', fn($s) => strpos($s, 'woocommerce_page_wc-') === 0],
            'woo_other'        => ['woocommerce', fn($s) => strpos($s, 'woocommerce') !== false || strpos($s, 'edit-product_') === 0],

            // === CUSTOM POST TYPES (dynamic) ===
            'cpt_list' => [
                'cpt',
                fn($s) => preg_match('/^edit-(?!post$|page$|product$|shop_order$|attachment$)/', $s),
                false, /* dynamic */ true,
            ],
            'cpt_edit' => [
                'cpt',
                fn($s) => !in_array($s, ['post', 'page', 'product', 'shop_order', 'attachment'], true)
                       && $this->is_post_type_screen($s),
                false, /* dynamic */ true,
            ],

            // === PLUGIN SPECIFIC PAGES ===
            'plugin_pages' => [
                'plugins',
                fn($s) => strpos($s, '_page_') !== false || strpos($s, 'toplevel_page_') === 0,
                false, /* dynamic */ true,
            ],
        ];

        if ($this->admin_fixes_enabled()) {
            // HPOS order edit (admin.php?page=wc-orders&action=edit) gets its own key and
            // definition; "settings" means wc-settings only (Analytics, Status, Reports and
            // other WooCommerce pages fall to woo_other); a post type editor is recognised
            // from post.php even before post types are registered (MU loader time).
            $structure['woo_order_edit'] = ['woocommerce', fn($s) => in_array($s, ['shop_order', 'woocommerce_page_wc-orders__edit'], true)];
            $structure['woo_settings']   = ['woocommerce', fn($s) => $s === 'woocommerce_page_wc-settings'];
            $structure['cpt_edit'] = [
                'cpt',
                fn($s) => !in_array($s, ['post', 'page', 'product', 'shop_order', 'attachment'], true)
                       && (isset($this->post_edit_keys[$s]) || $this->is_post_type_screen($s)),
                false, /* dynamic */ true,
            ];
        }

        $defs = [];
        foreach ($structure as $id => $row) {
            $def = [
                'group'   => $row[0],
                'matcher' => $row[1],
            ];
            if (!empty($row[2])) {
                $def['always_all'] = true;
            }
            if (!empty($row[3])) {
                $def['dynamic'] = true;
            }
            $defs[$id] = $def;
        }
        $this->screen_definitions = $defs;

        // Build O(1) exact-match index for the common screen IDs to short-circuit
        // the linear matcher scan in match_screen_definition().
        $this->screen_id_index = [
            'dashboard'        => 'dashboard',
            'edit-post'        => 'posts_list',
            'post'             => 'post_edit',
            'edit-page'        => 'pages_list',
            'page'             => 'page_edit',
            'upload'           => 'media_library',
            'attachment'       => 'media_edit',
            'edit-comments'    => 'comments',
            'users'            => 'users_list',
            'user-edit'        => 'user_edit',
            'profile'          => 'user_edit',
            'plugins'          => 'plugins_page',
            'themes'           => 'themes',
            'customize'        => 'customizer',
            'widgets'          => 'widgets',
            'nav-menus'        => 'menus',
            'options-general'  => 'settings_general',
            'tools'            => 'tools',
            'import'           => 'tools',
            'export'           => 'tools',
            'site-health'      => 'tools',
            'edit-product'     => 'woo_products_list',
            'product'          => 'woo_product_edit',
            'shop_order'       => 'woo_order_edit',
        ];

        if ($this->admin_fixes_enabled()) {
            $this->screen_id_index['woocommerce_page_wc-orders__edit'] = 'woo_order_edit';
            $this->screen_id_index['woocommerce_page_wc-settings']     = 'woo_settings';
        }

        // Allow extensions to add/remove screen definitions.
        $this->screen_definitions = apply_filters('sapm_screen_definitions', $this->screen_definitions);
        $this->screen_match_cache = [];
    }

    /** @var array<string,string> Mapping of exact screen_id → def_id (O(1) fast path) */
    private $screen_id_index = [];

    /** @var bool|null "Admin fixes" switch (unified screen keys), resolved once per request. */
    private $admin_fixes = null;

    /** @var string|null Screen key of this request in the unified mode (computed once). */
    private $screen_key_cache = null;

    /** @var array<string,true> Keys that came from post.php / post-new.php in this request. */
    private $post_edit_keys = [];

    /** @var array<string,string|null> match_screen_definition() results of this request. */
    private $screen_match_cache = [];

    /**
     * Unified screen keys (L-core1, L-core4, L-core5) are behind the "Admin fixes" switch.
     * Without SAPM_Logic_Fixes the legacy behaviour stays.
     */
    public function admin_fixes_enabled(): bool {
        if ($this->admin_fixes === null) {
            if (!class_exists('SAPM_Logic_Fixes', false) && is_readable(__DIR__ . '/class-sapm-logic-fixes.php')) {
                require_once __DIR__ . '/class-sapm-logic-fixes.php';
            }
            $this->admin_fixes = class_exists('SAPM_Logic_Fixes', false)
                && method_exists('SAPM_Logic_Fixes', 'enabled')
                && (bool) SAPM_Logic_Fixes::enabled('admin');
        }
        return $this->admin_fixes;
    }

    /**
     * Legacy rule keys that a unified key still reads, so rules saved by older versions
     * keep applying. Values in the database are never rewritten.
     *
     * @return string[]
     */
    public function get_screen_key_aliases(string $screen_key): array {
        $aliases = [];
        if (strpos($screen_key, 'woocommerce_page_') === 0) {
            $page = substr($screen_key, strlen('woocommerce_page_'));
            if (substr($page, -6) === '__edit') {
                $page = substr($page, 0, -6);
                $aliases[] = 'woocommerce_page_' . $page;
            }
            // The legacy early detection produced toplevel_page_<page> for admin.php?page=wc-*.
            $aliases[] = 'toplevel_page_' . $page;
        }
        return $aliases;
    }

    /** @var array<string,string>|null Lazy-cached id → translated label map */
    private $screen_label_cache = null;

    /**
     * Build (once per request) the translated label map. Called only when
     * something actually needs a label, never at MU-loader / plugin-construction
     * time, to avoid prematurely triggering textdomain loading.
     */
    private function load_screen_labels(): void {
        if ($this->screen_label_cache !== null) {
            return;
        }
        $this->screen_label_cache = [
            'dashboard'         => __('Dashboard', 'altos'),
            'posts_list'        => __('Posts - list', 'altos'),
            'post_edit'         => __('Post - edit', 'altos'),
            'pages_list'        => __('Pages - list', 'altos'),
            'page_edit'         => __('Page - edit', 'altos'),
            'media_library'     => __('Media - library', 'altos'),
            'media_edit'        => __('Media - edit', 'altos'),
            'comments'          => __('Comments', 'altos'),
            'users_list'        => __('Users - list', 'altos'),
            'user_edit'         => __('User - edit', 'altos'),
            'plugins_page'      => __('Plugins', 'altos'),
            'themes'            => __('Appearance - themes', 'altos'),
            'customizer'        => __('Customizer', 'altos'),
            'widgets'           => __('Widgets', 'altos'),
            'menus'              => __('Menu', 'altos'),
            'settings_general'  => __('Settings - general', 'altos'),
            'settings_other'    => __('Settings - other', 'altos'),
            'tools'             => __('Tools', 'altos'),
            'woo_products_list' => __('WooCommerce - products list', 'altos'),
            'woo_product_edit'  => __('WooCommerce - product edit', 'altos'),
            'woo_orders_list'   => __('WooCommerce - orders list', 'altos'),
            'woo_order_edit'    => __('WooCommerce - order edit', 'altos'),
            'woo_settings'      => __('WooCommerce - settings', 'altos'),
            'woo_other'         => __('WooCommerce - other', 'altos'),
            'cpt_list'          => __('Custom Post Type - list', 'altos'),
            'cpt_edit'          => __('Custom Post Type - edit', 'altos'),
            'plugin_pages'      => __('Plugin pages', 'altos'),
        ];
    }

    /**
     * Get the translated label for a screen definition. Lazy - only loads the
     * full map on first call.
     */
    public function get_screen_label(string $def_id): string {
        $this->load_screen_labels();
        return $this->screen_label_cache[$def_id] ?? ucwords(str_replace('_', ' ', $def_id));
    }

    /**
     * Helper for detecting post type screen
     */
    private function is_post_type_screen(string $screen_id): bool {
        $post_types = get_post_types(['public' => true], 'names');
        return in_array($screen_id, $post_types, true);
    }

    /**
     * Load rules from DB
     */
    private function load_rules(): void {
        // Try persistent object cache first (Redis / Memcached / etc.). This
        // saves an option-table SELECT on every page hit for sites that have
        // an external object cache backend configured.
        if (function_exists('wp_cache_get')) {
            $cached = wp_cache_get(SAPM_OPTION_KEY, 'sapm');
            if (is_array($cached)) {
                $this->rules = $cached;
                return;
            }
        }

        $saved = get_option(SAPM_OPTION_KEY, []);
        $this->rules = is_array($saved) ? $saved : [];

        if (function_exists('wp_cache_set')) {
            // Short TTL - invalidated on save_rules() anyway.
            wp_cache_set(SAPM_OPTION_KEY, $this->rules, 'sapm', 5 * MINUTE_IN_SECONDS);
        }
    }

    /**
     * Network rules, on a multisite only and only while ALTOS is network active (Network Admin then has their editor
     * on every site): a single site makes no query for them. Read on first use, so a request that never asks for an
     * admin rule (frontend, REST, cron) makes no query either.
     */
    private function load_network_rules(): void {
        $this->network_rules = [];
        if (!function_exists('is_multisite') || !is_multisite() || !function_exists('get_site_option')) {
            return;
        }
        if (!isset($this->get_sitewide_plugins_raw()[$this->get_self_plugin_basename()])) {
            return;
        }
        $saved = get_site_option(self::NETWORK_RULES_OPTION, []);
        $this->network_rules = is_array($saved) ? $saved : [];
    }

    /**
     * Network rules of a multisite (empty on a single site and while ALTOS is not network active).
     */
    public function get_network_rules(): array {
        if ($this->network_rules === null) {
            $this->load_network_rules();
        }
        return $this->network_rules;
    }

    /**
     * Replace the in-memory network rules (after a save in Network Admin, and in tests). Ignored on a single site.
     */
    public function set_network_rules(array $rules): void {
        $this->network_rules = function_exists('is_multisite') && is_multisite() ? $rules : [];
    }

    /**
     * Locks of the network rules (empty on a single site, while ALTOS is not network active and while the network
     * has no rules, so a network without rules makes no query for them either).
     */
    public function get_network_enforced(): array {
        if ($this->network_enforced === null) {
            $this->network_enforced = [];
            if ($this->get_network_rules()) {
                $saved = get_site_option(self::NETWORK_ENFORCED_OPTION, []);
                $this->network_enforced = is_array($saved) ? $saved : [];
            }
        }
        return $this->network_enforced;
    }

    /**
     * Replace the in-memory locks (after a save in Network Admin, and in tests). Ignored on a single site.
     */
    public function set_network_enforced(array $locks): void {
        $this->network_enforced = function_exists('is_multisite') && is_multisite() ? $locks : [];
    }

    // ========================================
    // Conditional rules (device / user)
    // ========================================

    /**
     * Load conditional rules from the database.
     */
    private function load_conditional_rules(): void {
        $saved = get_option(self::CONDITIONAL_RULES_OPTION, []);
        $this->conditional_rules = is_array($saved) ? array_values(array_filter($saved, 'is_array')) : [];
    }

    /**
     * Current conditional rules.
     *
     * Each rule: ['plugin' => basename, 'scope' => both|admin|frontend,
     *             'device' => any|mobile|desktop,
     *             'role'   => any|guest|logged_in|<role slug>,
     *             'users'  => [logins] (only with role administrator; empty = all),
     *             'enabled' => bool,
     *             'then' => 'defer' (optional, scope admin only; missing = do not load)].
     */
    public function get_conditional_rules(): array {
        return $this->conditional_rules;
    }

    /**
     * Stable id of a conditional rule (its plugin, scope and conditions, not the paused flag), used by the match
     * counter. Editing a rule gives it a new id, so its count starts again.
     */
    public static function condition_rule_id(array $rule): string {
        $users = array_map('strtolower', array_map('strval', (array) ($rule['users'] ?? [])));
        sort($users);
        return md5(implode('|', [
            (string) ($rule['plugin'] ?? ''),
            (string) ($rule['scope'] ?? 'both'),
            (string) ($rule['device'] ?? 'any'),
            (string) ($rule['role'] ?? 'any'),
            implode(',', $users),
        ]));
    }

    /**
     * Ids of the conditional rules that matched in this request. Kept in memory only: a sampled request writes them
     * together with its sample (SAPM_Perf_Store), other requests write nothing.
     *
     * @return string[]
     */
    public function get_condition_matches(): array {
        return array_keys($this->condition_matches);
    }

    /**
     * Store the condition matches of this request. Called only by the sample writers of sampled requests.
     */
    public function store_condition_matches(): void {
        if ($this->condition_matches && class_exists('SAPM_Perf_Store') && method_exists('SAPM_Perf_Store', 'record_condition_matches')) {
            SAPM_Perf_Store::record_condition_matches(array_keys($this->condition_matches));
        }
    }

    /**
     * Save conditional rules (already sanitised, see sanitize_conditional_rules()).
     */
    public function save_conditional_rules(array $rules): bool {
        $this->conditional_rules = array_values($rules);
        wp_cache_delete(self::CONDITIONAL_RULES_OPTION, 'options');
        wp_cache_delete('notoptions', 'options');
        $current = get_option(self::CONDITIONAL_RULES_OPTION, null);
        if ($current === $this->conditional_rules) {
            return true;
        }
        // Autoloaded on purpose: the rules are tiny and needed on every request.
        return update_option(self::CONDITIONAL_RULES_OPTION, $this->conditional_rules, true);
    }

    /**
     * Sanitise conditional rules coming from the settings UI.
     */
    public static function sanitize_conditional_rules(array $raw): array {
        $clean = [];
        foreach ($raw as $rule) {
            if (!is_array($rule)) {
                continue;
            }
            $plugin = wp_normalize_path(sanitize_text_field((string) ($rule['plugin'] ?? '')));
            if ($plugin === '' || strpos($plugin, '..') !== false) {
                continue;
            }
            $scope = sanitize_key((string) ($rule['scope'] ?? 'both'));
            if (!in_array($scope, ['both', 'admin', 'frontend'], true)) {
                $scope = 'both';
            }
            $device = sanitize_key((string) ($rule['device'] ?? 'any'));
            if (!in_array($device, ['any', 'mobile', 'desktop'], true)) {
                $device = 'any';
            }
            $role = sanitize_key((string) ($rule['role'] ?? 'any'));
            if (!in_array($role, self::get_conditional_role_options(), true)) {
                $role = 'any';
            }
            // A specific account can only be chosen for administrators (the list stays short).
            $users = [];
            if ($role === 'administrator') {
                $users_raw = $rule['users'] ?? [];
                if (is_string($users_raw)) {
                    $users_raw = preg_split('/[\s,;]+/', $users_raw) ?: [];
                }
                foreach ((array) $users_raw as $user) {
                    $user = strtolower(sanitize_user((string) $user, true));
                    if ($user !== '') {
                        $users[$user] = true;
                    }
                }
            }
            $entry = [
                'plugin'  => $plugin,
                'scope'   => $scope,
                'device'  => $device,
                'role'    => $role,
                'users'   => array_keys($users),
                'enabled' => !empty($rule['enabled']),
            ];
            // Defer works on admin screens only; any other scope keeps the default outcome (do not load).
            if (($rule['then'] ?? '') === 'defer' && $scope === 'admin') {
                $entry['then'] = 'defer';
            }
            $clean[] = $entry;
        }
        return array_values($clean);
    }

    /**
     * Allowed values of the "role" condition: the special values plus every role
     * registered on this site.
     */
    public static function get_conditional_role_options(): array {
        $options = ['any', 'guest', 'logged_in'];
        if (function_exists('wp_roles')) {
            foreach (array_keys((array) wp_roles()->get_names()) as $slug) {
                $options[] = sanitize_key((string) $slug);
            }
        }
        return $options;
    }

    /** @var WP_User|false|null Account behind the login cookie (null = not looked up yet) */
    private $hinted_user = null;

    /**
     * WP_User behind the (unverified) login cookie, loaded without the pluggable
     * get_user_by(), so it works at MU-loader time. false when there is no such user.
     */
    private function get_hinted_user() {
        if ($this->hinted_user !== null) {
            return $this->hinted_user;
        }
        $this->hinted_user = false;
        $login = self::get_logged_in_user_hint();
        if ($login === '' || !class_exists('WP_User')) {
            return false;
        }
        $data = WP_User::get_data_by('login', $login);
        if (!$data) {
            return false;
        }
        $user = new WP_User();
        $user->init($data);
        $this->hinted_user = $user;
        return $user;
    }

    /**
     * Whether the current request comes from a mobile device. wp_is_mobile() lives in vars.php, which WordPress loads
     * after the network-activated plugins, so for them the same test runs here.
     */
    private function is_mobile_request(): bool {
        if (function_exists('wp_is_mobile')) {
            return (bool) wp_is_mobile();
        }
        // phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- compared with fixed words only.
        if (isset($_SERVER['HTTP_SEC_CH_UA_MOBILE'])) {
            $mobile = $_SERVER['HTTP_SEC_CH_UA_MOBILE'] === '?1';
        } else {
            $mobile = (bool) preg_match('#Mobile|Android|Silk/|Kindle|BlackBerry|Opera Mini|Opera Mobi#', (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
        }
        // phpcs:enable
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- the filter of wp_is_mobile().
        return (bool) apply_filters('wp_is_mobile', $mobile);
    }

    /**
     * Evaluate the conditional rules for the current request.
     *
     * Returns [plugin => reason] for plugins that must not be loaded. A rule applies
     * when its scope matches ($scope is 'admin' or 'frontend'), the device matches
     * (any / mobile / desktop via wp_is_mobile()) and, when users are listed, the
     * login from the auth cookie (unverified hint) is one of them.
     */
    public function get_conditionally_disabled(array $plugins, string $scope): array {
        return $this->match_conditional_rules($plugins, $scope, 'block');
    }

    /**
     * Conditional Blocks a signed-out visitor gets on the frontend with the device of this request: the
     * Visitor view of the panel and the toolbar count, never the conditions of the signed-in administrator.
     * Match counters are not touched.
     */
    public function get_visitor_conditionally_disabled(array $plugins): array {
        return $this->match_conditional_rules($plugins, 'frontend', 'block', true);
    }

    /**
     * Plugins a matching "Defer" condition loads late on this admin request: [plugin => reason].
     * Defer exists on admin screens only and needs the admin fixes (before them a deferred plugin never loaded),
     * so without them the condition is ignored and the plugin loads normally.
     */
    public function get_conditionally_deferred(array $plugins): array {
        if ($this->request_type !== 'admin' || !$this->admin_fixes_enabled()) {
            return [];
        }
        return $this->match_conditional_rules($plugins, 'admin', 'defer');
    }

    /**
     * Stored outcome of a conditional rule: "defer" or "block" (no key, the only outcome up to 2.0).
     */
    public static function conditional_rule_then(array $rule): string {
        return ($rule['then'] ?? '') === 'defer' ? 'defer' : 'block';
    }

    private function match_conditional_rules(array $plugins, string $scope, string $then, bool $as_visitor = false): array {
        if (empty($this->conditional_rules)) {
            return [];
        }

        $is_mobile = false;
        $user = $as_visitor ? '' : false;
        $self_plugin = $this->get_self_plugin_basename();
        $disabled = [];

        foreach ($this->conditional_rules as $rule) {
            $plugin = (string) ($rule['plugin'] ?? '');
            if ($plugin === '' || empty($rule['enabled']) || $plugin === $self_plugin) {
                continue;
            }
            if (self::conditional_rule_then($rule) !== $then) {
                continue;
            }
            if (isset($disabled[$plugin]) || !in_array($plugin, $plugins, true)) {
                continue;
            }
            $rule_scope = (string) ($rule['scope'] ?? 'both');
            if ($rule_scope !== 'both' && $rule_scope !== $scope) {
                continue;
            }

            $reasons = [];

            $device = (string) ($rule['device'] ?? 'any');
            if ($device !== 'any') {
                if ($is_mobile === false) {
                    $is_mobile = $this->is_mobile_request();
                }
                if ($is_mobile === null) {
                    continue; // device unknown -> rule does not apply
                }
                if (($device === 'mobile') !== $is_mobile) {
                    continue;
                }
                $reasons[] = 'device';
            }

            $role = (string) ($rule['role'] ?? 'any');
            $users = array_map('strtolower', array_map('strval', (array) ($rule['users'] ?? [])));
            if ($role !== 'any' || !empty($users)) {
                if ($user === false) {
                    $user = strtolower(self::get_logged_in_user_hint());
                }
                if ($role === 'guest') {
                    if ($user !== '') {
                        continue; // logged in -> not a visitor
                    }
                    $reasons[] = 'guest';
                } else {
                    if ($user === '') {
                        continue; // needs a logged-in user
                    }
                    if ($role !== 'logged_in') {
                        $account = $this->get_hinted_user();
                        if (!$account || !in_array($role, (array) $account->roles, true)) {
                            continue;
                        }
                    }
                    if (!empty($users) && !in_array($user, $users, true)) {
                        continue;
                    }
                    $reasons[] = 'user';
                }
            }

            $disabled[$plugin] = 'condition:' . (empty($reasons) ? 'always' : implode('+', $reasons));
            if ($as_visitor) {
                continue;
            }
            $rule_id = self::condition_rule_id($rule);
            $this->condition_matches[$rule_id] = true;
            $this->condition_match_rule[$plugin] = $rule_id;
        }

        return $disabled;
    }

    /**
     * Apply conditional rules to a frontend plugin list (list format).
     * Safe mode switches everything off; protected plugins (ALTOS, WooCommerce on shop pages) stay.
     */
    private function apply_frontend_conditional_rules(array $plugins, SAPM_Frontend $frontend): array {
        if ($frontend->is_safe_mode() || (method_exists('SAPM_Frontend', 'is_editor_or_preview_request') && SAPM_Frontend::is_editor_or_preview_request())) {
            return $plugins;
        }
        $conditional = $this->get_conditionally_disabled($plugins, 'frontend');
        if (empty($conditional)) {
            return $plugins;
        }
        foreach ($conditional as $plugin => $reason) {
            if ($frontend->is_plugin_protected($plugin)) {
                // The rule did not apply here, so it is not counted as a match.
                if (isset($this->condition_match_rule[$plugin])) {
                    unset($this->condition_matches[$this->condition_match_rule[$plugin]]);
                }
                continue;
            }
            $this->disabled_this_request[$plugin] = $reason;
            $frontend->note_disabled_plugin($plugin, $reason);
            $plugins = array_values(array_diff($plugins, [$plugin]));
        }
        return $plugins;
    }

    /**
     * Load rules for request types (AJAX/REST/Cron/CLI)
     */
    private function load_request_type_rules(): void {
        $saved = get_option('sapm_request_type_rules', []);
        $this->request_type_rules = is_array($saved) ? $saved : $this->get_default_request_type_rules();
    }

    /**
     * Default rules for request types
     */
    public function get_default_request_type_rules(): array {
        return [
            'ajax' => [
                '_mode' => 'passthrough',  // passthrough | blacklist | whitelist
                '_detect_by_action' => false,
                'default_plugins' => [],
                'disabled_plugins' => [],
                'known_actions' => [
                    'heartbeat' => ['enabled' => ['*']],
                    'woocommerce_*' => ['enabled' => ['woocommerce/woocommerce.php']],
                ],
            ],
            'rest' => [
                '_mode' => 'passthrough',
                '_detect_by_namespace' => false,
                'default_plugins' => [],
                'disabled_plugins' => [],
                'known_namespaces' => [
                    'wc/v3' => ['enabled' => ['woocommerce/woocommerce.php']],
                    'wp/v2' => ['enabled' => ['*']],
                ],
            ],
            'cron' => [
                '_mode' => 'passthrough',  // Cron should remain passthrough for safety
                'disabled_plugins' => [],
            ],
            'cli' => [
                '_mode' => 'passthrough',  // CLI requires all plugins
            ],
            'frontend' => [
                '_mode' => 'passthrough',  // Frontend has its own rules (out of scope)
            ],
        ];
    }

    /**
     * Get current rules for request types
     */
    public function get_request_type_rules(): array {
        return $this->request_type_rules;
    }

    /**
     * Save rules for request types
     */
    public function save_request_type_rules(array $rules): bool {
        $this->request_type_rules = $rules;
        return update_option('sapm_request_type_rules', $rules);
    }

    /**
     * Get AJAX action from request
     */
    private function get_ajax_action(): ?string {
        if ($this->ajax_action !== null) {
            return $this->ajax_action;
        }

        if ($this->request_type !== 'ajax') {
            return null;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only access for routing/UI detection; no state change occurs.
        $this->ajax_action = sanitize_key( wp_unslash( $_REQUEST['action'] ?? '' ) );
        return $this->ajax_action;
    }

    /**
     * Get REST namespace from request
     */
    private function get_rest_namespace(): ?string {
        if ($this->rest_namespace !== null) {
            return $this->rest_namespace;
        }

        if ($this->request_type !== 'rest') {
            return null;
        }

        $this->rest_namespace = self::rest_route_parts($this->get_rest_route())['namespace'];
        return $this->rest_namespace;
    }

    /**
     * rest_route of the query string or the POST body, null when the request has none. An empty value (also "0")
     * replaces the route of a /wp-json/ path, and rest_api_loaded() then lets WordPress show an ordinary page.
     */
    private static function rest_route_param(): ?string {
        // phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Read-only routing detection.
        $rest_route = $_GET['rest_route'] ?? $_POST['rest_route'] ?? null;
        if ($rest_route === null) {
            return null;
        }
        return is_string($rest_route) ? (string) wp_unslash($rest_route) : '';
    }

    /**
     * REST route of the current request: rest_route from GET or POST (plain permalinks),
     * otherwise the part of the normalized path after the REST prefix. Empty when none.
     */
    private function get_rest_route(): string {
        $rest_route = self::rest_route_param();
        if ($rest_route !== null) {
            return empty($rest_route) ? '' : '/' . ltrim($rest_route, '/');
        }

        $request_uri = (string) wp_unslash($_SERVER['REQUEST_URI'] ?? ''); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Parsed to a path and compared only.
        $home_path = wp_parse_url(home_url('/'), PHP_URL_PATH);

        return (string) self::rest_route_from_path($request_uri, is_string($home_path) ? $home_path : '', rest_get_url_prefix(), $this->multilingual_active());
    }

    /**
     * Namespace and first endpoint segment of a REST route:
     * /wc/v3/products/123 -> wc/v3 + products, /namespace/items -> namespace + items.
     *
     * @return array{namespace: ?string, endpoint: ?string}
     */
    public static function rest_route_parts(string $route): array {
        $parts = array_values(array_filter(explode('/', $route), 'strlen'));
        if (!$parts) {
            return ['namespace' => null, 'endpoint' => null];
        }
        $length = isset($parts[1]) && preg_match('#^v\d+$#', $parts[1]) ? 2 : 1;

        return [
            'namespace' => implode('/', array_slice($parts, 0, $length)),
            'endpoint' => $parts[$length] ?? null,
        ];
    }

    /**
     * Match wildcard pattern (e.g., woocommerce_*)
     */
    private function match_pattern(string $pattern, string $value): bool {
        if ($pattern === '*') {
            return true;
        }

        if (strpos($pattern, '*') !== false) {
            $regex = '/^' . str_replace('\*', '.*', preg_quote($pattern, '/')) . '$/';
            return (bool) preg_match($regex, $value);
        }

        return $pattern === $value;
    }

    /**
     * Find matching rule for AJAX action. The action is read with sanitize_key() (lower case), so the
     * pattern is compared in lower case too.
     */
    private function match_ajax_rule(string $action, array $rules): ?array {
        $known = $rules['known_actions'] ?? [];
        foreach ($known as $pattern => $rule) {
            if ($this->match_pattern(strtolower((string) $pattern), $action)) {
                return $rule;
            }
        }
        return null;
    }

    /**
     * Find matching rule for a REST request: the pattern matches the namespace (wc/v3) or the start of the
     * route at a segment boundary, so wc/store/v1 matches /wc/store/v1/cart and wc/* every WooCommerce route.
     */
    private function match_rest_rule(string $namespace, array $rules, string $route = ''): ?array {
        $known = $rules['known_namespaces'] ?? [];
        foreach ($known as $pattern => $rule) {
            if (self::rest_pattern_matches((string) $pattern, $namespace, $route)) {
                return $rule;
            }
        }
        return null;
    }

    public static function rest_pattern_matches(string $pattern, string $namespace, string $route): bool {
        $pattern = trim($pattern, '/');
        if ($pattern === '') {
            return false;
        }
        $route = trim($route, '/');
        if (strpos($pattern, '*') === false) {
            return $pattern === $namespace || ($route !== '' && ($route === $pattern || strpos($route, $pattern . '/') === 0));
        }
        if ($pattern === '*') {
            return true;
        }
        $regex = '#^' . str_replace('\*', '.*', preg_quote($pattern, '#')) . '(?:/.*)?$#';
        return (bool) preg_match($regex, $namespace) || ($route !== '' && (bool) preg_match($regex, $route));
    }

    /**
     * Filter plugins for non-admin requests (AJAX/REST/Cron/CLI/Frontend)
     */
    /**
     * The MU loader only loads the core classes, so make sure the frontend class is
     * available for the very first plugin-load pass too (otherwise frontend plugin
     * rules never apply).
     */
    private function ensure_frontend_class(): void {
        if (class_exists('SAPM_Frontend')) {
            return;
        }
        $frontend_file = __DIR__ . '/class-sapm-frontend.php';
        if (is_readable($frontend_file)) {
            require_once $frontend_file;
        }
    }

    private function filter_non_admin_plugins(array $plugins): array {
        // Frontend requests: delegate to SAPM_Frontend.
        if ($this->request_type === 'frontend') {
            $this->ensure_frontend_class();
        }
        if ($this->request_type === 'frontend' && class_exists('SAPM_Frontend')) {
            $frontend = SAPM_Frontend::init($this);
            $filtered = $frontend->filter_frontend_plugins($plugins);
            $filtered = $this->apply_frontend_conditional_rules($filtered, $frontend);
            // Remember what was hidden so prevent_auto_deactivation() can put it
            // back should anything write active_plugins during this request.
            foreach (array_diff($plugins, $filtered) as $hidden_plugin) {
                if (!isset($this->disabled_this_request[$hidden_plugin])) {
                    $this->disabled_this_request[$hidden_plugin] = 'frontend';
                }
            }
            // Also when no rule changed this list: a hidden network plugin blocks its add-ons on the site.
            $filtered = $this->apply_cascade($this->keep_protected($filtered, $plugins, $frontend), $plugins, $frontend);
            if ($filtered !== $plugins) {
                $this->safelisted = $filtered;
                return $filtered;
            }
            // Otherwise fall through to standard request type rules
        }

        $type_rules = $this->request_type_rules[$this->request_type] ?? [];
        $mode = $type_rules['_mode'] ?? 'passthrough';

        // Passthrough mode - all plugins without filter
        if ($mode === 'passthrough') {
            $this->safelisted = $plugins;
            return $plugins;
        }

        // Blacklist mode - all plugins except disabled
        if ($mode === 'blacklist') {
            $dropped = $this->resolve_request_type_dropped($plugins, 'blacklist', $type_rules['disabled_plugins'] ?? []);
            $filtered = [];

            foreach ($plugins as $plugin) {
                if (isset($dropped[$plugin])) {
                    $this->disabled_this_request[$plugin] = $dropped[$plugin];
                    continue;
                }
                $filtered[] = $plugin;
            }

            $filtered = $this->apply_cascade($this->keep_protected($filtered, $plugins), $plugins);
            $this->safelisted = $filtered;
            return $filtered;
        }

        // Whitelist mode - only allowed plugins
        if ($mode === 'whitelist') {
            $enabled = $this->request_type_whitelist($type_rules);

            // Wildcard '*' = all plugins
            if (in_array('*', $enabled, true)) {
                $this->safelisted = $plugins;
                return $plugins;
            }

            // Filter to whitelist
            $dropped = $this->resolve_request_type_dropped($plugins, 'whitelist', $enabled);
            $filtered = [];
            foreach ($plugins as $plugin) {
                if (isset($dropped[$plugin])) {
                    $this->disabled_this_request[$plugin] = $dropped[$plugin];
                } else {
                    $filtered[] = $plugin;
                }
            }

            $filtered = $this->apply_cascade($this->keep_protected($filtered, $plugins), $plugins);
            $this->safelisted = $filtered;
            return $filtered;
        }

        // Fallback - passthrough
        $this->safelisted = $plugins;
        return $plugins;
    }

    /**
     * Allow list of this request: the list of its type and the exception for its AJAX action or REST namespace.
     *
     * @return string[] Plugin files, "*" for all.
     */
    private function request_type_whitelist(array $type_rules): array {
        $enabled = (array) ($type_rules['default_plugins'] ?? []);
        $matched = null;
        if ($this->request_type === 'ajax' && !empty($type_rules['_detect_by_action'])) {
            $action = $this->get_ajax_action();
            $matched = $action ? $this->match_ajax_rule($action, $type_rules) : null;
        } elseif ($this->request_type === 'rest' && !empty($type_rules['_detect_by_namespace'])) {
            $namespace = $this->get_rest_namespace();
            $matched = $namespace ? $this->match_rest_rule($namespace, $type_rules, $this->get_rest_route()) : null;
        }
        // Both formats: ['plugin.php'] or ['enabled' => ['plugin.php']]
        $matched = is_array($matched) && isset($matched['enabled']) ? $matched['enabled'] : $matched;
        return is_array($matched) ? array_merge($enabled, $matched) : $enabled;
    }

    /**
     * Plugins a blacklist or whitelist request-type rule drops from $plugins, as [plugin => true].
     *
     * ALTOS itself is never dropped (it would lock its own settings out). A whitelisted plugin
     * keeps the active plugins it depends on (a WooCommerce extension keeps WooCommerce), also
     * across the site and network lists on multisite. A blacklist drops only what is listed:
     * the dependency map is partly heuristic, so it may add plugins but never takes extra away.
     */
    private function resolve_request_type_dropped(array $plugins, string $mode, array $listed): array {
        $plugins = array_map('strval', $plugins);
        $listed = array_flip(array_map('strval', $listed));
        $self_plugin = $this->get_self_plugin_basename();

        if ($mode !== 'whitelist') {
            unset($listed[$self_plugin]);
            return array_fill_keys(array_keys(array_intersect_key(array_flip($plugins), $listed)), true);
        }

        $keep = $this->get_request_type_whitelist_keep($listed);
        $dropped = [];
        foreach ($plugins as $plugin) {
            if (!isset($keep[$plugin])) {
                $dropped[$plugin] = true;
            }
        }
        return $dropped;
    }

    /**
     * Whitelisted plugins plus ALTOS and their active parents, as [plugin => true]; computed
     * once per request and list, since the active_plugins filter runs many times.
     */
    /**
     * Allow list of the frontend: the listed plugins plus the parents they need (dependency map), as on the
     * request types. plugin => true.
     */
    public function whitelist_keep(array $listed): array {
        return $this->get_request_type_whitelist_keep($listed);
    }

    private function get_request_type_whitelist_keep(array $listed): array {
        $cache_key = md5(implode(',', array_keys($listed)));
        if (isset($this->request_type_keep_cache[$cache_key])) {
            return $this->request_type_keep_cache[$cache_key];
        }

        $active = array_flip(array_map('strval', $this->get_active_plugins_raw()));
        foreach (array_keys($this->get_sitewide_plugins_raw()) as $plugin) {
            $active[(string) $plugin] = true;
        }
        $deps = class_exists('SAPM_Dependencies') ? SAPM_Dependencies::init() : null;
        $map = $deps ? $deps->get_dependency_map() : [];

        $keep = array_fill_keys(array_keys(array_intersect_key($listed, $active)), true);
        $keep[$this->get_self_plugin_basename()] = true;
        if ($deps && !self::deps_has_usable_map($deps, $map)) {
            // No map: which add-on needs which parent is unknown, keep every active well-known parent.
            foreach (array_keys(SAPM_Dependencies::get_parent_plugins()) as $parent) {
                if (isset($active[(string) $parent])) {
                    $keep[(string) $parent] = true;
                }
            }
        }
        $queue = array_keys($keep);
        while ($queue) {
            $plugin = array_pop($queue);
            foreach ($map[$plugin] ?? [] as $parent) {
                if (!isset($keep[$parent]) && isset($active[$parent])) {
                    $keep[$parent] = true;
                    $queue[] = $parent;
                }
            }
        }

        $this->request_type_keep_cache[$cache_key] = $keep;
        return $keep;
    }

    /**
     * Network-activated plugins ([plugin => time]) without own filter.
     */
    public function get_sitewide_plugins_raw(): array {
        if (!is_multisite()) {
            return [];
        }
        // Re-entrancy flag instead of remove_filter()/add_filter(): removing a filter while
        // the same hook is running can skip other callbacks of that hook.
        $this->reading_raw_sitewide = true;
        try {
            $plugins = get_site_option('active_sitewide_plugins', []);
        } finally {
            $this->reading_raw_sitewide = false;
        }
        return is_array($plugins) ? $plugins : [];
    }

    /**
     * Active plugins as stored, without any option_active_plugins filter: also another
     * plugin manager filtering the list must not make hidden plugins look inactive.
     */
    public function get_active_plugins_raw(): array {
        $active_plugins = null;
        if (function_exists('wp_load_alloptions') && !(function_exists('wp_installing') && wp_installing())) {
            $alloptions = wp_load_alloptions();
            if (is_array($alloptions) && array_key_exists('active_plugins', $alloptions)) {
                $active_plugins = maybe_unserialize($alloptions['active_plugins']);
            }
        }

        if (!is_array($active_plugins)) {
            // Not autoloaded: read it through get_option(), our own filter steps aside.
            $this->reading_raw = true;
            try {
                $active_plugins = get_option('active_plugins', []);
            } finally {
                $this->reading_raw = false;
            }
        }

        return is_array($active_plugins) ? array_values($active_plugins) : [];
    }

    /**
     * Get rule state for plugin (including legacy keys)
     */
    public function get_rule_state(array $rules, string $plugin): ?string {
        if (isset($rules[$plugin]) && in_array($rules[$plugin], ['enabled', 'disabled', 'defer'], true)) {
            return $rules[$plugin];
        }

        $legacy_key = sanitize_file_name($plugin);
        if ($legacy_key !== $plugin && isset($rules[$legacy_key]) && in_array($rules[$legacy_key], ['enabled', 'disabled', 'defer'], true)) {
            return $rules[$legacy_key];
        }

        return null;
    }

    /**
     * Request type detection
     */
    private function detect_request_type(): void {
        // Cron
        if (wp_doing_cron() || (defined('DOING_CRON') && DOING_CRON)) {
            $this->request_type = 'cron';
            return;
        }

        // AJAX
        if (wp_doing_ajax() || (defined('DOING_AJAX') && DOING_AJAX)) {
            $this->request_type = 'ajax';
            return;
        }

        // REST API
        if ($this->is_rest_request()) {
            $this->request_type = 'rest';
            return;
        }

        // WP-CLI
        if (defined('WP_CLI') && WP_CLI) {
            $this->request_type = 'cli';
            return;
        }

        // Frontend
        if (!is_admin()) {
            $this->request_type = 'frontend';
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing detection.
            return;
        }

        $this->request_type = 'admin';
    }

    /**
     * Entry points that always load every plugin, whatever the rules say:
     * - update.php, update-core.php: the upgrader deactivates and reactivates plugins
     *   and writes active_plugins;
     * - admin-post.php, async-upload.php, options.php and admin.php?action= or ?import=: form, upload and import
     *   handlers of any plugin (a hidden one could not save its settings, although their page loads it);
     * - plugin-install.php: offers to activate a plugin only when the plugins it requires are active;
     * - options-permalink.php and other requests that build the addresses of the site (see needs_every_plugin());
     * - wp-login.php, xmlrpc.php, wp-signup.php, wp-activate.php: login and account
     *   flows (2FA, captcha, SSO) must never lose their plugins;
     * - the Network Admin and the user dashboard of multisite: the rules belong to a site,
     *   these screens do not;
     * - everything that asks WordPress whether a plugin is active before it changes the plugin: the plugins REST
     *   route, the plugin AJAX actions, the plugin file editor and the background updates. A hidden plugin would
     *   look inactive, so it could be deleted while active, or updated without the fatal error check (rollback);
     * - the loopback of that check, which must run with the changed plugin loaded;
     * - the cart and checkout requests of the WooCommerce blocks (see is_rest_wc_checkout_route());
     * - a WooCommerce form sent to admin-ajax.php or ?rest_route= (see is_wc_form_request()).
     */
    private function is_load_all_endpoint(): bool {
        if (doing_action('wp_maybe_auto_update')) {
            return true;
        }
        // The same key as in wp_start_scraping_edited_file_errors(): a made-up one must not get around the rules.
        // phpcs:disable WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the stored key is the check.
        if (isset($_REQUEST['wp_scrape_key'], $_REQUEST['wp_scrape_nonce']) && is_string($_REQUEST['wp_scrape_key'])) {
            $key = substr(sanitize_key(wp_unslash($_REQUEST['wp_scrape_key'])), 0, 32);
            if ($key !== '' && get_transient('scrape_key_' . $key) === wp_unslash($_REQUEST['wp_scrape_nonce'])) {
                return true;
            }
        }
        // phpcs:enable WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        if ($this->request_type === 'cli') {
            // "wp plugin ..." reads and writes active_plugins: a hidden plugin would look
            // inactive and could neither be deactivated nor updated correctly.
            $command = (string) $this->get_cli_command();
            return $command === 'plugin' || strpos($command, 'plugin ') === 0 || $this->needs_every_plugin();
        }
        if ($this->request_type === 'admin' && ((defined('WP_NETWORK_ADMIN') && WP_NETWORK_ADMIN) || (defined('WP_USER_ADMIN') && WP_USER_ADMIN))) {
            return true;
        }
        if ($this->request_type === 'rest' && ($this->is_rest_media_upload() || $this->is_rest_plugins_route() || $this->is_rest_wc_checkout_route())) {
            return true;
        }
        if ($this->request_type === 'ajax' && in_array($this->get_ajax_action(), self::PLUGIN_AJAX_ACTIONS, true)) {
            return true;
        }
        if (in_array($this->request_type, ['ajax', 'rest'], true) && self::is_wc_form_request()) {
            return true;
        }
        if ($this->needs_every_plugin()) {
            return true;
        }
        $pagenow = $this->get_pagenow_early();
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- routing only, the handler checks its nonce.
        if ($pagenow === 'admin.php' && empty($_GET['page']) && (!empty($_REQUEST['action']) || !empty($_GET['import']))) {
            return true;
        }
        return in_array($pagenow, [
            'update.php',
            'update-core.php',
            'plugin-editor.php',
            'plugin-install.php',
            'options.php',
            'options-permalink.php',
            'admin-post.php',
            'async-upload.php',
            'wp-login.php',
            'xmlrpc.php',
            'wp-signup.php',
            'wp-activate.php',
            // Comment submissions: antispam and notification plugins blocked on posts must still run.
            'wp-comments-post.php',
        ], true);
    }

    /**
     * Requests that work for the whole site and not for one page, whatever their address is:
     * - WordPress builds the rewrite rules (none are stored): without a plugin its pages would answer 404;
     * - an update check is due in this cron run: a hidden plugin with its own updater would lose its update;
     * - ALTERNATE_WP_CRON runs the due events inside this page view: the event of a hidden plugin would be lost;
     * - .htaccess waits to be written (see allow_hard_rewrite_flush()).
     */
    private function needs_every_plugin(): bool {
        if ($this->needs_every_plugin === null) {
            $this->needs_every_plugin = $this->find_need_of_every_plugin();
        }
        return $this->needs_every_plugin;
    }

    private function find_need_of_every_plugin(): bool {
        if ($this->request_type === 'admin' && $this->has_logged_in_cookie_hint()
            && self::flush_is_pending() && !get_transient(self::FLUSHED_TRANSIENT)) {
            // Counted before the plugins load: a page that stops earlier than admin_init does not repeat it.
            set_transient(self::FLUSHED_TRANSIENT, 1, HOUR_IN_SECONDS);
            return true;
        }
        if (in_array($this->request_type, ['frontend', 'rest'], true)
            && (string) get_option('permalink_structure', '') !== '' && !get_option('rewrite_rules')) {
            return true;
        }
        $cron = $this->request_type === 'cron' || ($this->request_type === 'cli' && strpos((string) $this->get_cli_command(), 'cron') === 0);
        $inline = in_array($this->request_type, ['frontend', 'admin'], true)
            && defined('ALTERNATE_WP_CRON') && ALTERNATE_WP_CRON && !(defined('DISABLE_WP_CRON') && DISABLE_WP_CRON)
            && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET';
        if ((!$cron && !$inline) || !function_exists('wp_get_ready_cron_jobs')) {
            return false;
        }
        // "wp cron event run <hook>" and "--all" run events that are not due too.
        if ($this->request_type === 'cli' && array_intersect(array_merge(self::UPDATE_CRON_HOOKS, ['--all']), (array) ($GLOBALS['argv'] ?? []))) {
            return true;
        }
        $due = [];
        foreach (wp_get_ready_cron_jobs() as $events) {
            $due += (array) $events;
        }
        return $inline ? $due !== [] : (bool) array_intersect_key($due, array_flip(self::UPDATE_CRON_HOOKS));
    }

    /**
     * A media upload through REST: since WordPress 7.2 the Media Library, Add New and the media modal upload
     * through POST /wp/v2/media (with /sideload and /finalize) instead of async-upload.php, so the plugins that
     * hook into uploads (image optimization, MIME types, offloading) must load as they do for async-upload.php.
     * Only writes count; reading the media list keeps the REST rules.
     */
    private function is_rest_media_upload(): bool {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Compared against fixed method names only.
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if (!in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
            return false;
        }
        $parts = self::rest_route_parts(strtolower($this->get_rest_route())); // the REST server matches routes without case
        return $parts['namespace'] === 'wp/v2' && $parts['endpoint'] === 'media';
    }

    /** REST routes that list, install, activate, deactivate and delete plugins: of core, WooCommerce, Jetpack and others. */
    private function is_rest_plugins_route(): bool {
        return (bool) preg_match('#/plugins?(?:/|$)#i', $this->get_rest_route());
    }

    /**
     * WooCommerce handles its checkout, sign-in, registration, password and cart forms on wp_loaded at whatever
     * address they are sent to, so they must not get the rules of AJAX or REST requests.
     */
    private static function is_wc_form_request(): bool {
        // phpcs:ignore WordPress.Security.NonceVerification -- only the field names are read, to load every plugin.
        $sent = (array) ($_GET ?? []) + (array) ($_POST ?? []);
        foreach (self::WC_FORM_FIELDS as $fields) {
            if (!array_diff_key(array_flip($fields), $sent)) {
                return (string) get_option('woocommerce_db_version', '') !== '';
            }
        }
        return false;
    }

    /**
     * The cart and checkout blocks calculate the cart and place the order through the Store API, so every plugin
     * loads there as on the cart and checkout pages, while the WooCommerce protection is on. Product lists keep the
     * REST rules. WooCommerce before 11.3.1 also takes an order through /batch/v1, where the inner routes are only
     * in the request body.
     */
    private function is_rest_wc_checkout_route(): bool {
        $route = (string) preg_replace('#/+#', '/', strtolower($this->get_rest_route())); // matched without case
        $store = (bool) preg_match('#^/wc/store/(?!(?:v\d+/)?products(?:/|$))#', $route);
        $batch = preg_match('#^/batch/v1[/\\\\]*$#', $route) && (string) get_option('woocommerce_db_version', '') !== '';
        if (!$store && !$batch) {
            return false;
        }
        $settings = get_option('sapm_frontend_settings', []); // same default as SAPM_Frontend::is_wc_protection_enabled()
        return !is_array($settings) || !array_key_exists('wc_protection', $settings) || !empty($settings['wc_protection']);
    }

    /**
     * $pagenow, or the script name when the active_plugins filter runs before
     * wp-includes/vars.php (network-activated plugins on multisite).
     */
    private function get_pagenow_early(): string {
        $pagenow = $GLOBALS['pagenow'] ?? '';
        if (is_string($pagenow) && $pagenow !== '') {
            return $pagenow;
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Only compared against a fixed list of core file names.
        $self = (string) ($_SERVER['PHP_SELF'] ?? '');
        return preg_match('#([^/]+\.php)(?:[?/].*?)?$#i', $self, $m) ? strtolower($m[1]) : '';
    }

    private function is_sapm_settings_page(): bool {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Token compared to hashed value, sanitisation done by hash_equals().
        if ($this->request_type !== 'admin') {
            return false;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Read-only access for routing/UI detection; no state change occurs.
        $page = sanitize_key( wp_unslash( $_GET['page'] ?? '' ) );
        if ($page !== 'altos') {
            return false;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only access for routing/UI detection; no state change occurs.
        $pagenow = $GLOBALS['pagenow'] ?? '';
        if ($pagenow === '') {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only routing detection.
            $uri_path = wp_parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
            $pagenow = $uri_path ? basename($uri_path) : '';
        }

        // options-general.php (legacy location) and admin.php (top-level menu since 2.0).
        return in_array($pagenow, ['options-general.php', 'admin.php'], true);
    }

    /**
     * REST request detection
     */
    private function is_rest_request(): bool {
        if (defined('REST_REQUEST') && REST_REQUEST) {
            return true;
        }

        // Core serves REST only through WP::parse_request() on the front index.php, so
        // rest_route on wp-comments-post.php or in wp-admin is not a REST request.
        if (is_admin() || !in_array($this->get_pagenow_early(), ['index.php', ''], true)) {
            return false;
        }

        // Plain permalinks: index.php?rest_route=/namespace/route (core also reads it from
        // POST). Otherwise only the path counts: "/wp-json/" in the query string must not
        // turn an ordinary page into a REST request with REST plugin rules.
        $rest_route = self::rest_route_param();
        if ($rest_route !== null) {
            return !empty($rest_route);
        }

        $request_uri = (string) wp_unslash($_SERVER['REQUEST_URI'] ?? ''); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Parsed to a path and compared only.
        $home_path = wp_parse_url(home_url('/'), PHP_URL_PATH);

        return self::path_is_rest($request_uri, is_string($home_path) ? $home_path : '', rest_get_url_prefix(), $this->multilingual_active());
    }

    /**
     * Is a plugin with language directories (WPML, Polylang, TranslatePress, Weglot, NagataPress) active?
     * Read from the stored lists, so our own option filter is not triggered.
     */
    private function multilingual_active(): bool {
        if ($this->multilingual_cache !== null) {
            return $this->multilingual_cache;
        }
        if (!function_exists('get_option')) {
            return $this->multilingual_cache = false;
        }
        $plugins = $this->get_active_plugins_raw();
        if (function_exists('is_multisite')) {
            $plugins = array_merge($plugins, array_keys($this->get_sitewide_plugins_raw()));
        }
        foreach ($plugins as $plugin) {
            $slug = strtolower(explode('/', (string) $plugin, 2)[0]);
            if (in_array($slug, self::MULTILINGUAL_PLUGINS, true)) {
                return $this->multilingual_cache = true;
            }
        }
        return $this->multilingual_cache = false;
    }

    /**
     * Does a request URI point to the REST API? See rest_route_from_path().
     */
    public static function path_is_rest(string $request_uri, string $home_path, string $prefix, bool $multilingual = false): bool {
        return self::rest_route_from_path($request_uri, $home_path, $prefix, $multilingual) !== null;
    }

    /**
     * REST route of a request URI ("" for the bare REST base), null when it is not REST.
     * Matched the way core does: path only (before "?", so "//wp-json" survives and
     * "/wp-json/" in the query string does not count), URL-decoded, repeated slashes
     * collapsed, home path stripped case-insensitively, then optionally index.php/
     * (PATHINFO permalinks) and, only when $multilingual is true (a multilingual plugin is
     * active), a language segment like "en", "pt-br" or "pt_BR" (WPML / Polylang directory
     * URLs, whose home_url filter is not active yet in the MU phase; never "wp"), then the
     * prefix followed by "/" or the end.
     */
    public static function rest_route_from_path(string $request_uri, string $home_path, string $prefix, bool $multilingual = false): ?string {
        $prefix = trim($prefix, '/');
        if ($prefix === '') {
            return null;
        }

        $path = '/' . ltrim((string) preg_replace('#/{2,}#', '/', rawurldecode(explode('?', $request_uri, 2)[0])), '/');
        $home_path = trim((string) preg_replace('#/{2,}#', '/', $home_path), '/');
        if ($home_path !== '') {
            if (!preg_match('#^/' . preg_quote($home_path, '#') . '(?=/|\z)#i', $path, $m)) {
                return null;
            }
            $path = substr($path, strlen($m[0]));
        }

        $language = $multilingual ? '(?:(?![wW][pP]/)[a-zA-Z]{2,3}(?:[-_][a-zA-Z]{2,4})?/)?' : '';
        $pattern = '#^/(?:index\.php/)?' . $language . preg_quote($prefix, '#') . '(/.*)?\z#s';
        return preg_match($pattern, $path, $m) ? ($m[1] ?? '') : null;
    }

    /**
     * Get current screen ID (early detection)
     */
    public function get_current_screen_early(): string {
        global $pagenow;

        // Unified mode: one key per request, from the request only, so the plugin filter
        // (MU loader time) and the UI (after admin_init, with WP_Screen) agree.
        if ($this->admin_fixes_enabled()) {
            if ($this->screen_key_cache === null) {
                $this->screen_key_cache = $this->compute_screen_key();
            }
            $this->current_screen_id = $this->screen_key_cache;
            return $this->screen_key_cache;
        }

        // If we already have WP_Screen object
        if (function_exists('get_current_screen')) {
            $screen = get_current_screen();
            if ($screen && !empty($screen->id)) {
                $this->current_screen_id = $screen->id;
                return $screen->id;
            }
        }

        // Early detection from URL
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Read-only access for routing/UI detection; no state change occurs.
        $page = sanitize_text_field( wp_unslash( $_GET['page'] ?? '' ) );
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Read-only access for routing/UI detection; no state change occurs.
        $post_type = sanitize_text_field( wp_unslash( $_GET['post_type'] ?? '' ) );
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Read-only access for routing/UI detection; no state change occurs.
        $taxonomy = sanitize_text_field( wp_unslash( $_GET['taxonomy'] ?? '' ) );

        // Dashboard
        if ($pagenow === 'index.php' && empty($page)) {
            $this->current_screen_id = 'dashboard';
            return 'dashboard';
        }

        // Edit post/page
        if ($pagenow === 'post.php' || $pagenow === 'post-new.php') {
            // Saving the edit form POSTs to post.php without ?post=, with post_ID and post_type in the body.
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.NonceVerification.Missing -- Read-only access for routing/UI detection; no state change occurs.
            $post_id = absint( wp_unslash( $_GET['post'] ?? $_POST['post_ID'] ?? 0 ) );
            if ($post_id) {
                $pt = get_post_type($post_id);
                if ($pt) {
                    $this->current_screen_id = $pt;
                    return $pt;
                }
            }
            if ($post_type === '') {
                // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only access for routing/UI detection; no state change occurs.
                $post_type = sanitize_key( wp_unslash( $_POST['post_type'] ?? '' ) );
            }
            $this->current_screen_id = $post_type ?: 'post';
            return $this->current_screen_id;
        }

        // Post list
        if ($pagenow === 'edit.php') {
            $this->current_screen_id = 'edit-' . ($post_type ?: 'post');
            return $this->current_screen_id;
        }

        // Media
        if ($pagenow === 'upload.php') {
            $this->current_screen_id = 'upload';
            return 'upload';
        }

        // Users
        if ($pagenow === 'users.php') {
            $this->current_screen_id = 'users';
            return 'users';
        }
        if ($pagenow === 'user-edit.php') {
            $this->current_screen_id = 'user-edit';
            return 'user-edit';
        }
        if ($pagenow === 'profile.php') {
            $this->current_screen_id = 'profile';
            return 'profile';
        }

        // Comments
        if ($pagenow === 'edit-comments.php') {
            $this->current_screen_id = 'edit-comments';
            return 'edit-comments';
        }

        // Plugins
        if ($pagenow === 'plugins.php') {
            $this->current_screen_id = 'plugins';
            return 'plugins';
        }

        // Themes
        if ($pagenow === 'themes.php' && empty($page)) {
            $this->current_screen_id = 'themes';
            return 'themes';
        }

        // Customizer
        if ($pagenow === 'customize.php') {
            $this->current_screen_id = 'customize';
            return 'customize';
        }

        // Widgets
        if ($pagenow === 'widgets.php') {
            $this->current_screen_id = 'widgets';
            return 'widgets';
        }

        // Menus
        if ($pagenow === 'nav-menus.php') {
            $this->current_screen_id = 'nav-menus';
            return 'nav-menus';
        }

        // Settings
        if (strpos($pagenow, 'options-') === 0) {
            $this->current_screen_id = str_replace('.php', '', $pagenow);
            return $this->current_screen_id;
        }

        // Tools
        if (in_array($pagenow, ['tools.php', 'import.php', 'export.php', 'site-health.php'], true)) {
            $this->current_screen_id = str_replace('.php', '', $pagenow);
            return $this->current_screen_id;
        }

        // Plugin page
        if (!empty($page)) {
            if ($pagenow === 'admin.php') {
                $this->current_screen_id = 'toplevel_page_' . $page;
                return $this->current_screen_id;
            }
            $base = str_replace('.php', '', $pagenow);
            $this->current_screen_id = $base . '_page_' . $page;
            return $this->current_screen_id;
        }

        // Taxonomy
        if ($pagenow === 'edit-tags.php' && !empty($taxonomy)) {
            $this->current_screen_id = 'edit-' . $taxonomy;
            return $this->current_screen_id;
        }

        $this->current_screen_id = $pagenow ? str_replace('.php', '', $pagenow) : 'unknown';
        return $this->current_screen_id;
    }

    /**
     * Screen key derived from the request only (never from WP_Screen). Mirrors the
     * WP_Screen IDs where they can be known this early:
     * - $pagenow falls back to the script name, because network-activated plugins are
     *   filtered before wp-includes/vars.php sets it (L-core5);
     * - ?page= is read before the Settings / Tools branches, so plugin pages under them
     *   get settings_page_<page> / tools_page_<page> instead of the parent screen (L-core4);
     * - WooCommerce pages are woocommerce_page_<page>, the HPOS order editor is
     *   woocommerce_page_wc-orders__edit (L-core1).
     */
    private function compute_screen_key(): string {
        $pagenow = $this->get_pagenow_early();
        // phpcs:disable WordPress.Security.NonceVerification.Recommended,WordPress.Security.NonceVerification.Missing -- Read-only routing detection.
        $get = static function (string $key): string {
            $value = $_GET[$key] ?? '';
            return is_string($value) ? sanitize_key(wp_unslash($value)) : '';
        };
        $page      = isset($_GET['page']) && is_string($_GET['page']) ? sanitize_text_field(wp_unslash($_GET['page'])) : '';
        $post_type = $get('post_type');
        $taxonomy  = $get('taxonomy');
        $action    = $get('action');

        if ($pagenow === '') {
            return 'unknown';
        }
        if ($pagenow === 'index.php') {
            return $page !== '' ? 'dashboard_page_' . $page : 'dashboard';
        }

        if ($pagenow === 'post.php' || $pagenow === 'post-new.php') {
            $post_id = absint(wp_unslash($_GET['post'] ?? $_POST['post_ID'] ?? 0));
            $key = '';
            if ($post_id && function_exists('get_post_type')) {
                $key = (string) get_post_type($post_id);
            }
            if ($key === '') {
                $key = $post_type !== '' ? $post_type : sanitize_key(wp_unslash($_POST['post_type'] ?? ''));
            }
            $key = $key !== '' ? $key : 'post';
            $this->post_edit_keys[$key] = true;
            return $key;
        }
        // phpcs:enable

        if ($pagenow === 'plugins.php') {
            return 'plugins'; // always loads everything, ?page= does not change that
        }

        if ($page !== '') {
            if ($pagenow === 'admin.php') {
                if (strpos($page, 'wc-') === 0) {
                    if ($page === 'wc-orders' && in_array($action, ['edit', 'new'], true)) {
                        return 'woocommerce_page_wc-orders__edit';
                    }
                    return 'woocommerce_page_' . $page;
                }
                return 'toplevel_page_' . $page;
            }
            $parents = [
                'options-general.php' => 'settings_page_',
                'tools.php'           => 'tools_page_',
                'upload.php'          => 'media_page_',
                'users.php'           => 'users_page_',
                'profile.php'         => 'profile_page_',
                'themes.php'          => 'appearance_page_',
                'edit-comments.php'   => 'comments_page_',
            ];
            if (isset($parents[$pagenow])) {
                return $parents[$pagenow] . $page;
            }
            if ($pagenow === 'edit.php') {
                return ($post_type !== '' && $post_type !== 'post' ? $post_type : 'posts') . '_page_' . $page;
            }
            return str_replace('.php', '', $pagenow) . '_page_' . $page;
        }

        if ($pagenow === 'edit.php') {
            return 'edit-' . ($post_type !== '' ? $post_type : 'post');
        }
        if (($pagenow === 'edit-tags.php' || $pagenow === 'term.php') && $taxonomy !== '') {
            return 'edit-' . $taxonomy;
        }

        $fixed = [
            'upload.php'        => 'upload',
            'users.php'         => 'users',
            'user-edit.php'     => 'user-edit',
            'profile.php'       => 'profile',
            'edit-comments.php' => 'edit-comments',
            'themes.php'        => 'themes',
            'customize.php'     => 'customize',
            'widgets.php'       => 'widgets',
            'nav-menus.php'     => 'nav-menus',
        ];
        if (isset($fixed[$pagenow])) {
            return $fixed[$pagenow];
        }

        return str_replace('.php', '', $pagenow);
    }

    /**
     * Known screen ids that share the rule of a screen definition (tools: Tools, Import, Export, Site Health).
     *
     * @return string[]
     */
    public function screens_of_definition(string $def_id): array {
        return array_keys($this->screen_id_index, $def_id, true);
    }

    /**
     * Find matching screen definition
     */
    public function match_screen_definition(string $screen_id): ?string {
        if (!$this->admin_fixes_enabled()) {
            return $this->match_screen_definition_uncached($screen_id);
        }
        // P10: the filter, drawer and UI ask for the same key many times per request.
        if (!array_key_exists($screen_id, $this->screen_match_cache)) {
            $this->screen_match_cache[$screen_id] = $this->match_screen_definition_uncached($screen_id);
        }
        return $this->screen_match_cache[$screen_id];
    }

    private function match_screen_definition_uncached(string $screen_id): ?string {
        // Fast path: O(1) exact-match index for common screen IDs.
        // Covers ~70% of admin page hits without iterating closures.
        if (isset($this->screen_id_index[$screen_id])
            && isset($this->screen_definitions[$this->screen_id_index[$screen_id]])
        ) {
            return $this->screen_id_index[$screen_id];
        }

        // Slow path: iterate matchers (handles regex / multi-condition cases).
        foreach ($this->screen_definitions as $def_id => $def) {
            if (($def['matcher'])($screen_id)) {
                return $def_id;
            }
        }

        // Handle legacy format "admin:pagenow.php" from build_perf_context_label()
        // Convert to proper screen ID and try matching again
        if (strpos($screen_id, 'admin:') === 0) {
            $normalized = $this->normalize_admin_context_to_screen_id($screen_id);
            if ($normalized !== null && $normalized !== $screen_id) {
                // Try fast path on the normalised ID first.
                if (isset($this->screen_id_index[$normalized])) {
                    return $this->screen_id_index[$normalized];
                }
                foreach ($this->screen_definitions as $def_id => $def) {
                    if (($def['matcher'])($normalized)) {
                        return $def_id;
                    }
                }
            }
        }

        return null;
    }
    
    /**
     * Normalize admin context label (admin:pagenow.php) to proper screen ID
     * 
     * @param string $context Context from build_perf_context_label() like "admin:plugins.php"
     * @return string|null Normalized screen ID like "plugins", or null if unknown
     */
    private function normalize_admin_context_to_screen_id(string $context): ?string {
        // Extract pagenow from "admin:pagenow.php" format
        if (strpos($context, 'admin:') !== 0) {
            return null;
        }
        
        $pagenow = substr($context, 6); // Remove "admin:" prefix
        
        // Map pagenow.php to proper screen IDs
        $pagenow_to_screen = [
            'index.php' => 'dashboard',
            'plugins.php' => 'plugins',
            'options-general.php' => 'options-general',
            'options-writing.php' => 'options-writing',
            'options-reading.php' => 'options-reading',
            'options-discussion.php' => 'options-discussion',
            'options-media.php' => 'options-media',
            'options-permalink.php' => 'options-permalink',
            'options-privacy.php' => 'options-privacy',
            'themes.php' => 'themes',
            'widgets.php' => 'widgets',
            'nav-menus.php' => 'nav-menus',
            'users.php' => 'users',
            'user-edit.php' => 'user-edit',
            'profile.php' => 'profile',
            'edit-comments.php' => 'edit-comments',
            'upload.php' => 'upload',
            'edit.php' => 'edit-post',
            'post.php' => 'post',
            'post-new.php' => 'post',
            'tools.php' => 'tools',
            'import.php' => 'import',
            'export.php' => 'export',
            'site-health.php' => 'site-health',
            'admin.php' => 'dashboard', // Generic admin.php maps to dashboard
            'customize.php' => 'customize',
        ];
        
        return $pagenow_to_screen[$pagenow] ?? null;
    }

    /**
     * Is the admin filtering switched on? Missing option means on (existing installs keep filtering).
     * Only get_option(): runs in the MU loader phase.
     */
    public static function admin_filtering_enabled(): bool {
        $value = get_option(self::ADMIN_FILTERING_OPTION, '1');
        return !in_array($value, [false, 0, '0', '', 'off', 'no'], true);
    }

    /** Is this an admin, AJAX or REST request while the admin filtering is switched off? A preview shows its rules anyway. */
    private function admin_filtering_off(): bool {
        return $this->preview_rules('admin') === null && in_array($this->request_type, self::ADMIN_FILTERING_TYPES, true) && !self::admin_filtering_enabled();
    }

    /**
     * Main plugin filter
     */
    public function filter_plugins($plugins) {
        if (!is_array($plugins) || $this->reading_raw || (defined('ALTOS_DISABLE_FILTERING') && ALTOS_DISABLE_FILTERING)) {
            return $plugins;
        }
        $blog_key = self::current_blog_key();
        if (empty($this->seen_active_plugins[$blog_key])) {
            $this->seen_active_plugins[$blog_key] = array_values(array_map('strval', $plugins));
        }

        if ($this->admin_safe_mode) {
            return $plugins;
        }

        if ($this->admin_filtering_off()) {
            return $plugins;
        }

        if ($this->is_sapm_settings_page()) {
            return $plugins;
        }

        if ($this->is_load_all_endpoint()) {
            return $plugins;
        }

        // Read by an MU plugin or a network plugin before WordPress knows the screen: an answer for now only.
        if (empty($GLOBALS['pagenow'])) {
            $noted = [$this->disabled_this_request, $this->deferred_this_request, $this->enforced_this_request];
            $early = $this->filter_site_plugins($plugins);
            [$this->disabled_this_request, $this->deferred_this_request, $this->enforced_this_request] = $noted;
            return $early;
        }

        // One answer for the request: WordPress reads the list many times, and what loaded must not change when the
        // context is known better later (after "wp" on the frontend) or when the stored list changes.
        if (!isset($this->filtered_lists[$blog_key])) {
            $this->filtered_lists[$blog_key] = [$plugins, $this->filter_site_plugins($plugins)];
        }
        [$first, $left] = $this->filtered_lists[$blog_key];
        $filtered = $plugins === $first ? $left : array_values(array_diff($plugins, array_diff($first, $left)));
        return $this->with_loaded_deferred($filtered, $plugins);
    }

    private function filter_site_plugins(array $plugins): array {
        return $this->request_type === 'admin' ? $this->filter_admin_plugins($plugins) : $this->filter_non_admin_plugins($plugins);
    }

    /** A deferred plugin counts as active again once it loaded. */
    private function with_loaded_deferred(array $filtered, array $plugins): array {
        if (!$this->deferred_loaded) {
            return $filtered;
        }
        return array_values(array_intersect($plugins, array_merge($filtered, array_keys($this->deferred_loaded))));
    }

    /**
     * Rules of admin screens applied to the list of active plugins.
     */
    private function filter_admin_plugins(array $plugins): array {
        // Plugins page - always all
        $screen_id = $this->get_current_screen_early();

        // Find screen definition
        $matched_def = $this->match_screen_definition($screen_id);

        // Always all plugins on this screen?
        if ($matched_def && !empty($this->screen_definitions[$matched_def]['always_all'])) {
            return $plugins;
        }

        // Apply rules - first pass: collect blocked plugins
        $filtered = [];
        $blocked_plugins = [];
        $self_plugin_basename = $this->get_self_plugin_basename();
        $protected = $this->get_protected_set();

        foreach ($plugins as $plugin) {
            // This plugin and the protected plugins must always run
            if ($plugin === $self_plugin_basename || isset($protected[$plugin])) {
                $filtered[] = $plugin;
                continue;
            }

            $rule = $this->get_effective_rule($plugin, $screen_id, $matched_def);
            $state = $rule['state'] ?? null;
            if (!empty($rule['enforced'])) {
                $this->enforced_this_request[$plugin] = true;
            }

            if ($state === 'disabled') {
                $this->disabled_this_request[$plugin] = true;
                $blocked_plugins[] = $plugin;
                continue;
            }

            if ($state === 'defer' && $this->can_defer($plugin)) {
                $this->defer_plugin((string) $plugin);
                continue;
            }

            $filtered[] = $plugin;
        }

        // Conditional rules (device / user). Protected plugins always load, so a condition on them never
        // counts as a match; a locked network rule is above every rule of the site, conditions included.
        $exempt = array_keys($protected + $this->enforced_this_request);
        $conditional = $this->get_conditionally_disabled(array_values(array_diff($filtered, $exempt)), 'admin');
        if (!empty($conditional)) {
            foreach ($conditional as $plugin => $reason) {
                $this->disabled_this_request[$plugin] = $reason;
            }
            $filtered = array_values(array_diff($filtered, array_keys($conditional)));
        }
        foreach (array_keys($this->get_conditionally_deferred(array_values(array_diff($filtered, $exempt)))) as $plugin) {
            if ($this->can_defer((string) $plugin)) {
                $this->defer_plugin((string) $plugin);
                $filtered = array_values(array_diff($filtered, [$plugin]));
            }
        }

        /**
         * Filter the final list of plugins loaded on the current admin screen.
         *
         * Runs at MU-loader time, before the pluggable auth functions exist, so hook it
         * from an mu-plugin. Meant for conditions ALTOS has no UI for (device, user,
         * time of day, ...); see get_logged_in_user_hint() and wp_is_mobile().
         *
         * @param array       $filtered    Plugins that will be loaded.
         * @param array       $plugins     Original list from the active_plugins option.
         * @param string      $screen_id   Early-detected screen ID (e.g. "dashboard", "edit-post").
         * @param string|null $matched_def Matched ALTOS screen definition ID, or null.
         */
        $custom = apply_filters('sapm_admin_filtered_plugins', $filtered, $plugins, $screen_id, $matched_def);
        if (is_array($custom) && $custom !== $filtered) {
            foreach ($plugins as $plugin) {
                if (!in_array($plugin, $custom, true)
                    && !isset($this->disabled_this_request[$plugin])
                    && !isset($this->deferred_this_request[$plugin])) {
                    $this->disabled_this_request[$plugin] = 'filter';
                }
            }
            $filtered = array_values($custom);
            // A plugin the callback brought back loads: it hides no add-ons and is not loaded late again.
            $loads = array_flip(array_map('strval', $filtered));
            $this->disabled_this_request = array_diff_key($this->disabled_this_request, $loads);
            $this->deferred_this_request = array_diff_key($this->deferred_this_request, $loads);
        }

        // Protected plugins and their parents stay, whatever conditions or callbacks did.
        $filtered = $this->keep_protected($filtered, $plugins);

        // Cascade last: rules, conditions and callbacks may all have hidden a parent.
        return $this->apply_cascade($filtered, $plugins);
    }

    /**
     * Dependency cascade, the single implementation for every request type and list.
     *
     * Runs as the last step on the final list: every plugin hidden in this request
     * (rule, condition, callback, request-type rule) blocks the plugins that depend on
     * it, transitively, also a deferred child (it would load after its parent is gone).
     * Without a usable dependency map nothing is known about children, so well-known
     * parents are loaded after all instead of risking a fatal error in their add-ons.
     *
     * @param array              $loaded   Plugin files that will load (list).
     * @param array              $original Plugin files of the unfiltered list.
     * @param SAPM_Frontend|null $frontend Frontend filter, for protected plugins and its bookkeeping.
     * @return array Plugin files that will load.
     */
    private function apply_cascade(array $loaded, array $original, $frontend = null): array {
        if (!class_exists('SAPM_Dependencies')) {
            return $loaded;
        }
        $deps = SAPM_Dependencies::init();
        if (!$deps->is_cascade_enabled()) {
            return $loaded;
        }

        $loaded = array_values(array_map('strval', $loaded));
        $original = array_values(array_map('strval', $original));
        // Hidden plugins of this request that were really active: the list being filtered
        // and, on multisite, the network-activated plugins (filtered first, in their own
        // call), so a hidden network parent still blocks its add-ons activated per site.
        $active = $original;
        if (function_exists('is_multisite') && is_multisite()) {
            $active = array_merge($active, array_map('strval', array_keys($this->get_sitewide_plugins_raw())));
        }
        $hidden = array_values(array_intersect(array_map('strval', array_keys($this->disabled_this_request)), $active));
        if (empty($hidden)) {
            return $loaded;
        }

        if (!self::deps_has_usable_map($deps, $deps->get_dependency_map())) {
            foreach ($hidden as $plugin) {
                if (SAPM_Dependencies::is_parent_plugin($plugin) && !in_array($plugin, $loaded, true)) {
                    unset($this->disabled_this_request[$plugin]);
                    if ($frontend && method_exists($frontend, 'note_enabled_plugin')) {
                        $frontend->note_enabled_plugin($plugin);
                    }
                    $loaded[] = $plugin;
                }
            }
            // Keep the stored load order (a parent before its add-ons).
            return array_values(array_unique(array_merge(array_intersect($original, $loaded), $loaded)));
        }

        $cascade = $deps->get_cascade_blocked($hidden);
        if (empty($cascade)) {
            return $loaded;
        }

        $self = $this->get_self_plugin_basename();
        $result = [];
        foreach ($loaded as $plugin) {
            $is_child = in_array($plugin, $cascade, true) && $plugin !== $self;
            if ($is_child && $frontend && $frontend->is_plugin_protected($plugin)) {
                $is_child = false;
            }
            if (!$is_child) {
                $result[] = $plugin;
                continue;
            }
            $reason = 'cascade:' . ($deps->is_cascade_blocked($plugin, $hidden) ?: 'dependency');
            $this->disabled_this_request[$plugin] = $reason;
            if ($frontend) {
                $frontend->note_disabled_plugin($plugin, $reason);
            }
        }
        // A deferred child of a hidden parent must not be included later either.
        foreach ($cascade as $plugin) {
            if (isset($this->deferred_this_request[$plugin])) {
                unset($this->deferred_this_request[$plugin]);
                $this->disabled_this_request[$plugin] = 'cascade:' . ($deps->is_cascade_blocked($plugin, $hidden) ?: 'dependency');
            }
        }
        return $result;
    }

    /**
     * apply_cascade() for the [plugin => time] format of network-activated plugins.
     */
    private function apply_cascade_assoc(array $kept, array $original, $frontend = null): array {
        $list = $this->apply_cascade(array_map('strval', array_keys($kept)), array_map('strval', array_keys($original)), $frontend);
        $result = [];
        foreach ($list as $plugin) {
            if (array_key_exists($plugin, $kept)) {
                $result[$plugin] = $kept[$plugin];
            } elseif (array_key_exists($plugin, $original)) {
                $result[$plugin] = $original[$plugin];
            }
        }
        return $result;
    }

    /**
     * Filter for multisite
     */
    public function filter_plugins_multisite($plugins) {
        if (!is_array($plugins) || $this->reading_raw_sitewide || (defined('ALTOS_DISABLE_FILTERING') && ALTOS_DISABLE_FILTERING)) {
            return $plugins;
        }

        if ($this->admin_safe_mode) {
            return $plugins;
        }

        if ($this->admin_filtering_off()) {
            return $plugins;
        }

        if ($this->is_sapm_settings_page()) {
            return $plugins;
        }

        if ($this->is_load_all_endpoint()) {
            return $plugins;
        }

        // WordPress loads these plugins before it knows the screen: the last answer from then stays.
        $key = 'network|' . self::current_blog_key();
        if (empty($GLOBALS['pagenow'])) {
            $this->disabled_this_request = $this->deferred_this_request = $this->enforced_this_request = [];
            unset($this->filtered_lists[$key]);
        }
        if (!isset($this->filtered_lists[$key])) {
            $this->filtered_lists[$key] = [$plugins, $this->filter_network_plugins($plugins)];
        }
        [$first, $left] = $this->filtered_lists[$key];
        $filtered = $plugins === $first ? $left : array_diff_key($plugins, array_diff_key($first, $left));
        return $this->deferred_loaded ? array_intersect_key($plugins, $filtered + $this->deferred_loaded) : $filtered;
    }

    /**
     * Rules of this request applied to the network-activated plugins, format [plugin => time].
     */
    private function filter_network_plugins(array $plugins): array {
        // Smart filtering for non-admin requests
        if (in_array($this->request_type, ['cron', 'ajax', 'rest', 'cli', 'frontend'], true)) {
            // Frontend: the same rules as for active_plugins apply to network-activated plugins.
            if ($this->request_type === 'frontend') {
                $this->ensure_frontend_class();
                if (class_exists('SAPM_Frontend')) {
                    $frontend = SAPM_Frontend::init($this);
                    $list = array_map('strval', array_keys($plugins));
                    $filtered_list = $frontend->filter_frontend_plugins($list);
                    $filtered_list = $this->apply_frontend_conditional_rules($filtered_list, $frontend);
                    if ($filtered_list !== $list) {
                        $kept = [];
                        foreach ($plugins as $plugin => $time) {
                            if (in_array((string) $plugin, $filtered_list, true)) {
                                $kept[$plugin] = $time;
                            } elseif (!isset($this->disabled_this_request[$plugin])) {
                                $this->disabled_this_request[$plugin] = 'frontend';
                            }
                        }
                        return $this->apply_cascade_assoc($this->keep_protected_assoc($kept, $plugins, $frontend), $plugins, $frontend);
                    }
                    // Otherwise fall through to standard request type rules
                }
            }

            // For multisite we must keep format [plugin => time]
            $type_rules = $this->request_type_rules[$this->request_type] ?? [];
            $mode = $type_rules['_mode'] ?? 'passthrough';
            
            if ($mode === 'passthrough') {
                return $plugins;
            }
            
            if ($mode === 'blacklist') {
                $listed = $type_rules['disabled_plugins'] ?? [];
            } else {
                // whitelist - keep only allowed
                $listed = $this->request_type_whitelist($type_rules);
                if (in_array('*', $listed, true)) {
                    return $plugins;
                }
            }

            $dropped = $this->resolve_request_type_dropped(array_keys($plugins), $mode === 'blacklist' ? 'blacklist' : 'whitelist', $listed);
            $filtered = [];
            foreach ($plugins as $plugin => $time) {
                if (isset($dropped[$plugin])) {
                    $this->disabled_this_request[$plugin] = $dropped[$plugin];
                } else {
                    $filtered[$plugin] = $time;
                }
            }
            return $this->apply_cascade_assoc($this->keep_protected_assoc($filtered, $plugins), $plugins);
        }

        $screen_id = $this->get_current_screen_early();
        $matched_def = $this->match_screen_definition($screen_id);

        if ($matched_def && !empty($this->screen_definitions[$matched_def]['always_all'])) {
            return $plugins;
        }

        $filtered = [];
        $blocked_plugins = [];
        $self_plugin_basename = $this->get_self_plugin_basename();
        $protected = $this->get_protected_set();

        foreach ($plugins as $plugin => $time) {
            // This plugin and the protected plugins must always run
            if ($plugin === $self_plugin_basename || isset($protected[(string) $plugin])) {
                $filtered[$plugin] = $time;
                continue;
            }

            $rule = $this->get_effective_rule($plugin, $screen_id, $matched_def);
            $state = $rule['state'] ?? null;
            if (!empty($rule['enforced'])) {
                $this->enforced_this_request[$plugin] = true;
            }

            if ($state === 'disabled') {
                $this->disabled_this_request[$plugin] = true;
                $blocked_plugins[] = $plugin;
                continue;
            }

            if ($state === 'defer' && $this->can_defer($plugin)) {
                $this->defer_plugin((string) $plugin);
                continue;
            }

            $filtered[$plugin] = $time;
        }

        // Conditional rules (device / user); a locked network rule is above them.
        $candidates = array_values(array_diff(array_map('strval', array_keys($filtered)), array_keys($this->enforced_this_request)));
        $conditional = $this->get_conditionally_disabled($candidates, 'admin');
        foreach ($conditional as $plugin => $reason) {
            unset($filtered[$plugin]);
            $this->disabled_this_request[$plugin] = $reason;
        }
        $candidates = array_values(array_diff($candidates, array_keys($conditional)));
        foreach (array_keys($this->get_conditionally_deferred($candidates)) as $plugin) {
            if ($this->can_defer((string) $plugin)) {
                unset($filtered[$plugin]);
                $this->defer_plugin((string) $plugin);
            }
        }

        return $this->apply_cascade_assoc($this->keep_protected_assoc($filtered, $plugins), $plugins);
    }

    /**
     * A defer rule is ignored (the plugin loads normally) for plugins others depend on.
     */
    /**
     * Defer a plugin in this request. Up to 1.4.5 a key/value mix-up meant deferred plugins were never
     * included, so Defer behaved like Block; existing installs keep that until the admin fixes switch is on.
     * Without the fixes the plugin is therefore counted as blocked (cascade, drawer, admin bar, measurement),
     * so nothing reports it as "loads later" while it does not load at all.
     */
    private function defer_plugin(string $plugin): void {
        if ($this->admin_fixes_enabled()) {
            $this->deferred_this_request[$plugin] = true;
        } else {
            $this->disabled_this_request[$plugin] = true;
        }
    }

    /** Does Defer load the plugin late (admin fixes on), or does it act as Block? */
    public function defer_loads(): bool {
        return $this->admin_fixes_enabled();
    }

    public function can_defer(string $plugin): bool {
        if (isset($this->get_protected_set()[$plugin])) {
            return false;
        }
        if (method_exists('SAPM_Dependencies', 'is_defer_unsafe')) {
            if (SAPM_Dependencies::is_defer_unsafe($plugin)) {
                return false;
            }
            // A plugin whose parent is hidden in this request is not deferred either:
            // the cascade in apply_cascade() blocks it instead.
            foreach (SAPM_Dependencies::init()->get_dependency_map()[$plugin] ?? [] as $parent) {
                if (isset($this->disabled_this_request[(string) $parent])) {
                    return false;
                }
            }
            return true;
        }
        return !in_array($plugin, [
            'woocommerce/woocommerce.php',
            'elementor/elementor.php',
            'elementor-pro/elementor-pro.php',
            'advanced-custom-fields/acf.php',
            'advanced-custom-fields-pro/acf.php',
        ], true);
    }

    /**
     * Load deferred (defer) plugins after plugins_loaded
     */
    public function load_deferred_plugins(): void {
        if ($this->request_type !== 'admin') {
            return;
        }

        if (empty($this->deferred_this_request) || $this->deferred_loading_done) {
            return;
        }

        // Up to 1.4.5 a key/value mix-up meant deferred plugins were never included, so
        // "Defer" behaved like "Block". Existing installs keep that until the admin fixes
        // switch is on; then the plugin really loads here, late (plugins_loaded:999).
        if (!$this->admin_fixes_enabled()) {
            return;
        }
        $this->deferred_loading_done = true;

        // Keys are the plugin files (values are only true).
        $deferred = array_map('strval', array_keys($this->deferred_this_request));
        // WordPress paused a plugin that crashed: recovery mode must not load it here again.
        if (function_exists('wp_is_recovery_mode') && wp_is_recovery_mode() && function_exists('wp_skip_paused_plugins')) {
            $deferred = array_map('strval', array_keys(wp_skip_paused_plugins(array_combine($deferred, array_map(static function (string $plugin): string {
                return WP_PLUGIN_DIR . '/' . $plugin;
            }, $deferred)))));
        }

        foreach ($deferred as $plugin) {
            $plugin = wp_normalize_path(wp_unslash($plugin));
            $plugin = sanitize_text_field($plugin);
            if ($plugin === '' || strpos($plugin, '..') !== false) {
                continue;
            }

            // $plugin is the standard "<slug>/<file>.php" basename used by
            // WordPress for active_plugins. WP_PLUGIN_DIR is the official
            // location for resolving that basename; the equivalent
            // plugins_url()/plugin_dir_path() helpers expect __FILE__ of a
            // file inside the target plugin, which we do not have here.
            $path = WP_PLUGIN_DIR . '/' . $plugin;
            if (file_exists($path)) {
                $started = microtime(true);
                if ($this->perf_enabled) {
                    $this->perf_start = hrtime(true);
                }
                $before = $this->snapshot_replay_hooks();
                self::register_deferred_plugin($path);
                self::include_deferred_plugin($path);
                $this->deferred_loaded[$plugin] = true;
                if (function_exists('do_action')) {
                    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Triggering core WP hook used by WordPress itself.
                    do_action('plugin_loaded', $path);
                }
                $replayed = $this->replay_missed_callbacks($before);
                if ($this->perf_enabled) {
                    $this->perf_deferred_loaded[] = $plugin;
                    $this->perf_deferred_ms[$plugin] = [
                        'ms' => round((microtime(true) - $started) * 1000, 3),
                        'callbacks' => $replayed,
                    ];
                }
            }
        }
    }

    /**
     * Callback ids registered on DEFER_REPLAY_HOOKS right now: hook => priority => [id => true].
     *
     * @return array<string,array<int,array<string,bool>>>
     */
    private function snapshot_replay_hooks(): array {
        global $wp_filter;
        $out = [];
        foreach (self::DEFER_REPLAY_HOOKS as $hook) {
            if (!isset($wp_filter[$hook]) || !is_object($wp_filter[$hook]) || !isset($wp_filter[$hook]->callbacks)) {
                continue;
            }
            foreach ((array) $wp_filter[$hook]->callbacks as $priority => $callbacks) {
                $out[$hook][(int) $priority] = array_fill_keys(array_map('strval', array_keys((array) $callbacks)), true);
            }
        }
        return $out;
    }

    /**
     * Run the callbacks a deferred plugin added to actions that already fired, as WordPress would have run them
     * had the plugin loaded in time. L-core8.
     *
     * - plugins_loaded (running now, at the priority of load_deferred_plugins): callbacks added at this priority
     *   or a lower one run here, in priority order. Higher priorities are still ahead and WordPress runs them itself.
     * - setup_theme, after_setup_theme, init: not fired yet at plugins_loaded:999, so nothing is replayed and their
     *   callbacks run normally. Only if a deferred load ever happens after one of them has fully fired are its
     *   new callbacks run once here.
     * - Every callback runs at most once (ids remembered per hook) and is skipped when an earlier replayed
     *   callback removed it. The actions take no arguments; like do_action() a callback that accepts one gets ''.
     *
     * @param array $before Snapshot from snapshot_replay_hooks() taken before the include.
     * @return int Number of callbacks run.
     */
    private function replay_missed_callbacks(array $before): int {
        global $wp_filter;
        $ran = 0;
        foreach (self::DEFER_REPLAY_HOOKS as $hook) {
            if (!function_exists('did_action') || !did_action($hook)) {
                continue;
            }
            if (!isset($wp_filter[$hook]) || !is_object($wp_filter[$hook]) || !isset($wp_filter[$hook]->callbacks)) {
                continue;
            }
            $hook_obj = $wp_filter[$hook];
            $limit = PHP_INT_MAX;
            if (function_exists('doing_action') && doing_action($hook)) {
                $current = method_exists($hook_obj, 'current_priority') ? $hook_obj->current_priority() : false;
                if ($current === false) {
                    continue; // running, but the position is unknown: leave it to WordPress
                }
                $limit = (int) $current;
            }

            $pending = [];
            foreach ((array) $hook_obj->callbacks as $priority => $callbacks) {
                $priority = (int) $priority;
                if ($priority > $limit) {
                    continue;
                }
                foreach (array_keys((array) $callbacks) as $id) {
                    $id = (string) $id;
                    if (isset($before[$hook][$priority][$id]) || isset($this->deferred_replayed[$hook][$id])) {
                        continue;
                    }
                    $pending[] = [$priority, $id];
                }
            }
            usort($pending, static function ($a, $b) {
                return $a[0] <=> $b[0];
            });

            foreach ($pending as $item) {
                list($priority, $id) = $item;
                $callbacks = (array) ($wp_filter[$hook]->callbacks[$priority] ?? []);
                if (!isset($callbacks[$id]['function']) || !is_callable($callbacks[$id]['function'])) {
                    continue;
                }
                $this->deferred_replayed[$hook][$id] = true;
                $accepted = (int) ($callbacks[$id]['accepted_args'] ?? 1);
                call_user_func_array($callbacks[$id]['function'], $accepted > 0 ? [''] : []);
                $ran++;
            }
        }
        return $ran;
    }

    /**
     * Late load cost of the deferred plugins in this request (sampled requests only): file => [ms, callbacks].
     *
     * @return array<string,array{ms:float,callbacks:int}>
     */
    public function get_deferred_load_costs(): array {
        return $this->perf_deferred_ms;
    }

    /**
     * What wp-settings.php does before it includes a plugin: the real path of a linked folder (for plugin_basename())
     * and the folder with its translations.
     */
    private static function register_deferred_plugin(string $path): void {
        if (function_exists('wp_register_plugin_realpath')) {
            wp_register_plugin_realpath($path);
        }
        $registry = $GLOBALS['wp_textdomain_registry'] ?? null;
        if (!function_exists('get_plugin_data') || !is_object($registry) || !method_exists($registry, 'set_custom_path')) {
            return;
        }
        $data = get_plugin_data($path, false, false);
        if (!empty($data['TextDomain'])) {
            $registry->set_custom_path($data['TextDomain'], dirname($path) . ($data['DomainPath'] ?? ''));
        }
    }

    /**
     * Include a deferred plugin file. WordPress includes plugins in global scope, so
     * variables the main file sets (e.g. $foo = new Foo()) are globals other code reads
     * with "global $foo". Here the include runs inside a method, so copy them over.
     * The copy happens only after the include finishes: code that runs during the include
     * (the plugin's own file scope, hooks it fires right away) does not see them as globals yet.
     */
    private static function include_deferred_plugin(string $altos_deferred_path): void {
        include_once $altos_deferred_path;
        foreach (get_defined_vars() as $altos_name => $altos_value) {
            if ($altos_name === 'altos_deferred_path') {
                continue;
            }
            $GLOBALS[$altos_name] = $altos_value; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- globals of the deferred plugin, not ours.
        }
    }

    /**
     * Get effective rule (state + source)
     */
    public function get_effective_rule(string $plugin, string $screen_id, ?string $matched_def): array {
        // A network rule locked by the network administrator (multisite): before every rule of the site.
        $enforced = $this->get_enforced_rule($plugin, $screen_id, $matched_def);
        if ($enforced !== null) {
            return $enforced;
        }

        // Screen specific rule (primarily by def_id)
        $screen_rules = [];
        if ($this->admin_fixes_enabled()) {
            // Definition, exact key, then legacy aliases of the key. An empty array saved
            // for one of them does not hide a rule stored under the next one.
            $keys = array_merge($matched_def ? [$matched_def] : [], [$screen_id], $this->get_screen_key_aliases($screen_id));
            foreach ($keys as $key) {
                if (!empty($this->rules[$key]) && is_array($this->rules[$key])) {
                    $screen_rules = $this->rules[$key];
                    break;
                }
            }
        } elseif ($matched_def && isset($this->rules[$matched_def]) && is_array($this->rules[$matched_def])) {
            $screen_rules = $this->rules[$matched_def];
        } elseif (isset($this->rules[$screen_id]) && is_array($this->rules[$screen_id])) {
            $screen_rules = $this->rules[$screen_id];
        }

        $screen_state = $this->get_rule_state($screen_rules, $plugin);
        if ($screen_state !== null) {
            return [
                'state' => $screen_state,
                'source' => 'screen',
            ];
        }

        // Group-level rule
        if ($matched_def) {
            $group_key = $this->get_group_rule_key($matched_def);
            $group_rules = $group_key ? ($this->rules[$group_key] ?? []) : [];
            if (empty($group_rules)) {
                $group_rules = $this->rules['_group_' . $matched_def] ?? [];
            }
            $group_state = $this->get_rule_state($group_rules, $plugin);
            if ($group_state !== null) {
                return [
                    'state' => $group_state,
                    'source' => 'group',
                ];
            }
        }

        // Global rule
        $global_rules = $this->rules['_global_admin'] ?? [];
        $global_state = $this->get_rule_state($global_rules, $plugin);
        if ($global_state !== null) {
            return [
                'state' => $global_state,
                'source' => 'global',
            ];
        }

        // Network rules (multisite): under every rule of the site.
        $network = $this->get_network_rule($plugin, $screen_id, $matched_def);
        if ($network !== null) {
            return $network;
        }

        return [
            'state' => null,
            'source' => null,
        ];
    }

    /**
     * Network layer (multisite): the rule of the network rules for a plugin, read like the rules of a site (screen,
     * then group, then Global), starting at $from (screen, group or global). ['state', 'source' => 'network', 'level']
     * or null when the network has no rule for it. Always null on a single site.
     */
    public function get_network_rule(string $plugin, string $screen_id, ?string $matched_def, string $from = 'screen'): ?array {
        $rules = $this->get_network_rules();
        if (!$rules) {
            return null;
        }
        $levels = ['screen' => 0, 'group' => 1, 'global' => 2];
        $start = $levels[$from] ?? 0;

        if ($start === 0) {
            $keys = array_merge($matched_def ? [$matched_def] : [], $screen_id !== '' ? [$screen_id] : []);
            if ($screen_id !== '' && $this->admin_fixes_enabled()) {
                $keys = array_merge($keys, $this->get_screen_key_aliases($screen_id));
            }
            foreach ($keys as $key) {
                if (!empty($rules[$key]) && is_array($rules[$key])) {
                    $state = $this->get_rule_state($rules[$key], $plugin);
                    if ($state !== null) {
                        return ['state' => $state, 'source' => 'network', 'level' => 'screen'];
                    }
                    break;
                }
            }
        }

        if ($start <= 1 && $matched_def) {
            $group_key = $this->get_group_rule_key($matched_def);
            $group_rules = $group_key ? ($rules[$group_key] ?? []) : [];
            if (empty($group_rules)) {
                $group_rules = $rules['_group_' . $matched_def] ?? [];
            }
            $state = $this->get_rule_state(is_array($group_rules) ? $group_rules : [], $plugin);
            if ($state !== null) {
                return ['state' => $state, 'source' => 'network', 'level' => 'group'];
            }
        }

        $global_rules = $rules['_global_admin'] ?? [];
        $state = $this->get_rule_state(is_array($global_rules) ? $global_rules : [], $plugin);
        return $state !== null ? ['state' => $state, 'source' => 'network', 'level' => 'global'] : null;
    }

    /**
     * Locked network rule of a plugin on a screen (multisite): the locked rule of the network screen, then of its
     * group, then of Global. ['state', 'source' => 'network', 'level', 'enforced' => true] or null. A lock counts only
     * where the network has a rule for the plugin on the same target. Always null on a single site.
     */
    public function get_enforced_rule(string $plugin, string $screen_id, ?string $matched_def): ?array {
        $locks = $this->get_network_enforced();
        if (!$locks) {
            return null;
        }
        $keys = array_merge($matched_def ? [$matched_def] : [], $screen_id !== '' ? [$screen_id] : []);
        if ($screen_id !== '' && $this->admin_fixes_enabled()) {
            $keys = array_merge($keys, $this->get_screen_key_aliases($screen_id));
        }
        foreach (array_unique($keys) as $key) {
            $state = $this->enforced_state($locks, (string) $key, $plugin);
            if ($state !== null) {
                return ['state' => $state, 'source' => 'network', 'level' => 'screen', 'enforced' => true];
            }
        }
        if ($matched_def) {
            $group_key = $this->get_group_rule_key($matched_def);
            foreach (array_unique(array_filter([$group_key, '_group_' . $matched_def])) as $key) {
                $state = $this->enforced_state($locks, (string) $key, $plugin);
                if ($state !== null) {
                    return ['state' => $state, 'source' => 'network', 'level' => 'group', 'enforced' => true];
                }
            }
        }
        $state = $this->enforced_state($locks, '_global_admin', $plugin);
        return $state !== null ? ['state' => $state, 'source' => 'network', 'level' => 'global', 'enforced' => true] : null;
    }

    /**
     * Locked network rule that governs a target of the site rules (Admin screens, Suggestions, Simple, import): a
     * screen key like get_enforced_rule(), a group key its own lock, then Global, Global only its own lock. A site rule
     * of the plugin on this target cannot be changed while it is set.
     */
    public function get_enforced_rule_for_target(string $plugin, string $key): ?array {
        $locks = $this->get_network_enforced();
        if (!$locks) {
            return null;
        }
        if ($key === '_global_admin' || strpos($key, '_group_') === 0) {
            if ($key !== '_global_admin') {
                $state = $this->enforced_state($locks, $key, $plugin);
                if ($state !== null) {
                    return ['state' => $state, 'source' => 'network', 'level' => 'group', 'enforced' => true];
                }
            }
            $state = $this->enforced_state($locks, '_global_admin', $plugin);
            return $state !== null ? ['state' => $state, 'source' => 'network', 'level' => 'global', 'enforced' => true] : null;
        }
        return $this->get_enforced_rule($plugin, $key, $key);
    }

    /**
     * Error of a change of a site rule the network locked (F9): the stored state of the plugin on the target (null =
     * Default) would change while get_enforced_rule_for_target() is set. Null when the change keeps the stored state
     * or nothing locks it. The stored site rule itself stays, it applies again once the network unlocks the rule.
     */
    public function enforced_change_error(string $key, string $plugin, ?string $old, ?string $new, string $name = ''): ?WP_Error {
        if ($old === $new || $this->get_enforced_rule_for_target($plugin, $key) === null) {
            return null;
        }
        return new WP_Error(
            'network_locked',
            /* translators: %s: plugin name */
            sprintf(__('Set by the network administrator: the rule of %s here cannot be changed on this site.', 'altos'), $name !== '' ? $name : $plugin),
            ['status' => 400]
        );
    }

    /** State of the network rule of a plugin on one target when it is locked, else null. */
    private function enforced_state(array $locks, string $key, string $plugin): ?string {
        if (empty($locks[$key][$plugin])) {
            return null;
        }
        $rules = $this->get_network_rules()[$key] ?? null;
        return is_array($rules) && isset($rules[$plugin]) && in_array($rules[$plugin], ['enabled', 'disabled', 'defer'], true)
            ? (string) $rules[$plugin]
            : null;
    }

    /**
     * Get inherited state (without screen rule)
     */
    public function get_inherited_rule(string $plugin, ?string $matched_def): array {
        if ($matched_def) {
            $group_key = $this->get_group_rule_key($matched_def);
            $group_rules = $group_key ? ($this->rules[$group_key] ?? []) : [];
            if (empty($group_rules)) {
                $group_rules = $this->rules['_group_' . $matched_def] ?? [];
            }
            $group_state = $this->get_rule_state($group_rules, $plugin);
            if ($group_state !== null) {
                return [
                    'state' => $group_state,
                    'source' => 'group',
                ];
            }
        }

        $global_rules = $this->rules['_global_admin'] ?? [];
        $global_state = $this->get_rule_state($global_rules, $plugin);
        if ($global_state !== null) {
            return [
                'state' => $global_state,
                'source' => 'global',
            ];
        }

        // The network rule of the same screen is inherited too: it lies under every rule of the site.
        $network = $this->get_network_rule($plugin, '', $matched_def);
        if ($network !== null) {
            return $network;
        }

        return [
            'state' => null,
            'source' => null,
        ];
    }

    private function get_group_rule_key(string $matched_def): ?string {
        if (empty($this->screen_definitions[$matched_def]['group'])) {
            return null;
        }

        $group = sanitize_key($this->screen_definitions[$matched_def]['group']);
        if ($group === '') {
            return null;
        }

        return '_group_' . $group;
    }

    /**
     * Protected plugins (ALTOS and the list of SAPM_Database::get_protected_plugins()), plugin => true.
     * The option is autoloaded and nothing here is pluggable, so this is safe in the MU loader phase.
     */
    private function get_protected_set(): array {
        $set = class_exists('SAPM_Database') && method_exists('SAPM_Database', 'get_protected_plugins')
            ? SAPM_Database::get_protected_plugins()
            : [];
        $set[$this->get_self_plugin_basename()] = true;
        return $set;
    }

    /**
     * Put back every protected plugin of $original that a rule, request-type list, condition or callback hid,
     * together with its active parents from the dependency map (a protected add-on keeps WooCommerce), so the
     * cascade does not block it either. On multisite a protected add-on of the site keeps its parent in the network
     * list too. Keeps the stored load order.
     *
     * @param array              $loaded   Plugin files that will load (list).
     * @param array              $original Plugin files of the unfiltered list.
     * @param SAPM_Frontend|null $frontend Frontend filter, for its bookkeeping.
     * @return array Plugin files that will load.
     */
    private function keep_protected(array $loaded, array $original, $frontend = null): array {
        $original = array_values(array_map('strval', $original));
        $in_original = array_flip($original);
        $active = $in_original;
        if (function_exists('is_multisite') && is_multisite()) {
            $active += array_flip(array_map('strval', $this->get_active_plugins_raw())) + $this->get_sitewide_plugins_raw();
        }
        $keep = array_intersect_key($this->get_protected_set(), $active);
        if (!$keep) {
            return $loaded;
        }
        $loaded = array_values(array_map('strval', $loaded));
        $in_loaded = array_flip($loaded);
        // Skip the dependency map when it cannot change the result: nothing was removed, or no protected plugin
        // was removed and the only protected plugin is ALTOS itself (it has no parents).
        $removed = array_diff_key($in_original, $in_loaded);
        if (!$removed) {
            return $loaded;
        }
        if (!array_intersect_key($removed, $keep) && !array_diff_key($keep, [$this->get_self_plugin_basename() => true, 'altos/altos.php' => true])) {
            return $loaded;
        }

        if (class_exists('SAPM_Dependencies') && SAPM_Dependencies::init()->is_cascade_enabled()) {
            $map = SAPM_Dependencies::init()->get_dependency_map();
            $queue = array_keys($keep);
            while ($queue) {
                $plugin = (string) array_pop($queue);
                foreach ((array) ($map[$plugin] ?? []) as $parent) {
                    $parent = (string) $parent;
                    if (!isset($keep[$parent]) && isset($active[$parent])) {
                        $keep[$parent] = true;
                        $queue[] = $parent;
                    }
                }
            }
        }
        $keep = array_intersect_key($keep, $in_original);
        if (!array_diff_key($keep, $in_loaded)) {
            return $loaded;
        }

        $added = [];
        foreach (array_keys($keep) as $plugin) {
            $plugin = (string) $plugin;
            if (isset($in_loaded[$plugin])) {
                continue;
            }
            unset($this->disabled_this_request[$plugin], $this->deferred_this_request[$plugin]);
            if ($frontend && method_exists($frontend, 'note_enabled_plugin')) {
                $frontend->note_enabled_plugin($plugin);
            }
            $added[] = $plugin;
        }
        $all = array_merge($loaded, $added);
        return array_values(array_unique(array_merge(array_intersect($original, $all), $all)));
    }

    /**
     * keep_protected() for the [plugin => time] format of network-activated plugins.
     */
    private function keep_protected_assoc(array $kept, array $original, $frontend = null): array {
        $list = $this->keep_protected(array_map('strval', array_keys($kept)), array_map('strval', array_keys($original)), $frontend);
        if (count($list) === count($kept)) {
            return $kept;
        }
        $result = [];
        foreach ($list as $plugin) {
            if (array_key_exists($plugin, $kept)) {
                $result[$plugin] = $kept[$plugin];
            } elseif (array_key_exists($plugin, $original)) {
                $result[$plugin] = $original[$plugin];
            }
        }
        return $result;
    }

    /**
     * Basename hlavního SAPM pluginu pro self-protection při filtrování.
     */
    private function get_self_plugin_basename(): string {
        if (defined('SAPM_PLUGIN_FILE') && function_exists('plugin_basename')) {
            return plugin_basename(SAPM_PLUGIN_FILE);
        }

        return 'altos/altos.php';
    }
}
