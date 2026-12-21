<?php
/**
 * SAPM Update Optimizer
 * 
 * Reduces WordPress update check overhead while preserving update badge counts.
 * 
 * Strategies:
 * 1. TTL throttle - Skips outbound update checks until the configured number of hours
 *    has passed since the last successful check (the update transients are not modified)
 * 2. Page-Specific Updates - Only run update checks on the allowed pages (update-core.php, plugins.php, ...)
 * 3. Cron-Only Updates - Move update checks to background WP-Cron (most aggressive)
 *
 * WP-Cron and WP-CLI are never throttled or blocked by any strategy.
 *
 * @package SmartAdminPluginManager
 * @since 1.3.0
 */

if (!defined('ABSPATH')) {
    exit;
}

class SAPM_Update_Optimizer {

    /** @var self|null Singleton instance */
    private static $instance = null;

    /** @var array Configuration options */
    private $config = [];

    /** @var string Option holding the timestamp of the last *real* update check we let through (any endpoint) */
    private const LAST_CHECK_OPTION = 'sapm_last_update_check';

    /** @var string Option holding the last successful check per endpoint category (core, plugins, themes) */
    private const LAST_CHECKS_OPTION = 'sapm_last_update_checks';

    /** @var array<string,string> WP-Cron events of the core update checks => endpoint category */
    private const CORE_CHECKS = ['wp_update_plugins' => 'plugins', 'wp_update_themes' => 'themes', 'wp_version_check' => 'core'];

    /** @var string[] admin-ajax actions that install, update or delete code and must refresh update data */
    private const UPGRADE_AJAX_ACTIONS = [
        'update-plugin', 'update-theme', 'install-plugin', 'install-theme',
        'delete-plugin', 'delete-theme', 'activate-plugin',
    ];

    /** @var array Default configuration */
    private const DEFAULTS = [
        'enabled' => false,
        'strategy' => 'cron_only', // 'ttl_extension', 'page_specific', 'cron_only'
        'ttl_hours' => 24, // Extended TTL in hours
        'cron_interval' => 'twicedaily', // 'hourly', 'twicedaily', 'daily'
        'allowed_pages' => ['update-core.php', 'plugins.php', 'themes.php', 'update.php'],
        'blocked_endpoints' => [
            'api.wordpress.org/core/version-check',
            'api.wordpress.org/plugins/update-check',
            'api.wordpress.org/themes/update-check',
        ],
        'plugin_updater_whitelist' => [
            // Critical plugins that should always check for updates (security)
        ],
        'plugin_updater_blacklist' => [
            // Known heavy/frequent updaters to block
            'translations.duplicator.com',
            // WooCommerce/WooPayments unnecessary API calls
            'public-api.wordpress.com/wpcom/v2/wcpay/incentives',
        ],
        'show_stale_indicator' => true,
        'force_check_on_plugins_page' => true,
        '_migrated' => self::CONFIG_MIGRATION, // the first save stores a config that needs no migration
    ];

    /** @var string[] Default updater blacklist before 2.0 (contained api.zizicache.com) */
    private const LEGACY_BLACKLIST = [
        'api.zizicache.com',
        'translations.duplicator.com',
        'public-api.wordpress.com/wpcom/v2/wcpay/incentives',
    ];

    /** @var int Version of the one-time config migrations, stored as config key "_migrated" */
    private const CONFIG_MIGRATION = 3;

    /**
     * @var array<string,string|null> Known updater hosts before 2.0 that no plugin uses (removed) or that matched
     * too much (replaced by the narrower host of the same plugin). Applied to saved lists by migration 2.
     */
    private const RETIRED_UPDATER_HOSTS = [
        'developer.flavor.dev' => null,
        'flavor.dev' => null,
        'developer.flavor.dev/perfmatters' => null,
        'developer.flavor.dev/wpgrid' => null,
        'developer.flavor.dev/metabox' => null,
        'developer.flavor.dev/generateblocks' => null,
        'developer.flavor.dev/generatepress' => null,
        // Elementor (free) uses my.elementor.com too: kit library, connect, feedback.
        'my.elementor.com' => 'my.elementor.com/api/v2/',
        'public-api.wordpress.com/wpcom/v2/wcpay' => 'public-api.wordpress.com/wpcom/v2/wcpay/incentives',
    ];

    /** @var string[] Pages where the stale check and the forced plugins check may run */
    private const UPDATE_PAGES = ['update-core.php', 'plugins.php', 'update.php'];

    /** @var array Blocked request URLs this request */
    private $blocked_requests = [];

    /** @var bool Flag to track if we're on allowed page */
    private $is_allowed_page = null;

    /** @var bool Update data is stale and this request (an update page) refreshes it */
    private $stale_bypass = false;

    /** @var array<string,bool> Categories that got a successful check in this request */
    private $recorded = [];

    /** @var float Start time for performance tracking */
    private $start_time = 0;

    /**
     * Private constructor (singleton)
     */
    private function __construct() {
        $this->start_time = microtime(true);
        $this->load_config();
    }

    /**
     * Get singleton instance
     */
    public static function get_instance(): self {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Initialize the optimizer (call early in WordPress load)
     */
    public static function init(): void {
        $instance = self::get_instance();
        
        if (!$instance->is_enabled()) {
            return;
        }

        // Early initialization - before any update checks
        add_action('plugins_loaded', [$instance, 'setup_hooks'], 1);
        
        // Hook for immediate update check (scheduled when transient is stale)
        add_action('sapm_immediate_update_check', [$instance, 'run_cron_update_check']);
    }

    /**
     * Setup all necessary hooks
     */
    public function setup_hooks(): void {
        $strategy = $this->config['strategy'] ?? self::DEFAULTS['strategy'];

        // Remember when a real update check last reached api.wordpress.org.
        add_filter('http_response', [$this, 'record_update_check'], 10, 3);

        // After an install, update or delete the next check must run again soon.
        add_action('upgrader_process_complete', [$this, 'reset_plugins_page_cooldown'], 1);

        if ($strategy !== 'cron_only' && wp_doing_cron()) {
            foreach (array_keys(self::CORE_CHECKS) as $hook) {
                add_action($hook, [$this, 'expire_skipped_check'], 1);
            }
        }

        // Stale data is refreshed on update pages for every strategy (not only cron_only).
        if (is_admin() && !wp_doing_ajax() && !$this->is_background_request()) {
            add_action('admin_init', [$this, 'maybe_refresh_stale_transient'], 5);
        }

        switch ($strategy) {
            case 'ttl_extension':
                $this->setup_ttl_extension();
                break;
            
            case 'page_specific':
                $this->setup_page_specific();
                break;
            
            case 'cron_only':
                $this->setup_cron_only();
                break;
        }

        // Common hooks
        if ($this->config['show_stale_indicator']) {
            add_action('admin_notices', [$this, 'maybe_show_stale_indicator']);
        }

        // Debug logging in admin
        if (defined('WP_DEBUG') && WP_DEBUG) {
            add_action('admin_footer', [$this, 'debug_output']);
        }
    }

    /**
     * Strategy 1: TTL Extension
     * Reduces update check frequency by blocking outbound HTTP checks while
     * the current transient is still fresh enough. We do NOT modify the
     * update transient directly (which would be detected as a third-party
     * updater); WordPress continues to use its own cached data normally.
     */
    private function setup_ttl_extension(): void {
        if ($this->is_background_request()) {
            return; // Never throttle cron / WP-CLI: background and automatic updates must keep working.
        }
        add_filter('pre_http_request', [$this, 'maybe_throttle_update_request'], 5, 3);
    }

    /**
     * Cron and WP-CLI requests are never throttled or blocked.
     */
    private function is_background_request(): bool {
        return wp_doing_cron() || (defined('WP_CLI') && WP_CLI);
    }

    /**
     * Core's "Check again" button on update-core.php must always reach the API.
     */
    private function is_forced_update_check(): bool {
        if (!is_admin()) {
            return false;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only detection of core's own "Check again" request.
        return ($GLOBALS['pagenow'] ?? '') === 'update-core.php' && isset($_GET['force-check']);
    }

    /**
     * http_response filter: store the time of successful real update checks.
     */
    public function record_update_check($response, array $args, string $url) {
        if ($this->is_update_endpoint($url) && !is_wp_error($response)
            && (int) wp_remote_retrieve_response_code($response) === 200) {
            $now = time();
            update_option(self::LAST_CHECK_OPTION, $now, false);
            $category = self::endpoint_category($url);
            if ($category !== '') {
                $checks = get_option(self::LAST_CHECKS_OPTION, []);
                $checks = is_array($checks) ? $checks : [];
                $checks[$category] = $now;
                update_option(self::LAST_CHECKS_OPTION, $checks, false);
                $this->recorded[$category] = true;
            }
        }
        return $response;
    }

    /**
     * Endpoint category of an update URL: core, plugins, themes or ''.
     * Each category has its own timestamp, so a successful core check never throttles
     * the plugins check that core runs right after it in the same request.
     */
    private static function endpoint_category(string $url): string {
        $map = [
            '/core/version-check' => 'core',
            '/plugins/update-check' => 'plugins',
            '/themes/update-check' => 'themes',
        ];
        foreach ($map as $needle => $category) {
            if (stripos($url, $needle) !== false) {
                return $category;
            }
        }
        return '';
    }

    /**
     * Requests that install, update or delete code must reach the update API:
     * core clears update_plugins after an upgrade and checks again right away.
     */
    private function is_upgrade_context(): bool {
        if (function_exists('doing_action') && doing_action('upgrader_process_complete')) {
            return true;
        }
        if (wp_doing_ajax()) {
            // phpcs:ignore WordPress.Security.NonceVerification -- read-only detection, core verifies the nonce.
            $action = isset($_REQUEST['action']) ? sanitize_key((string) $_REQUEST['action']) : '';
            return in_array($action, self::UPGRADE_AJAX_ACTIONS, true);
        }
        return false;
    }

    /**
     * Is a check allowed to pass in this request regardless of the strategy?
     */
    private function is_check_allowed_now(): bool {
        return $this->is_allowed_page === true
            || $this->stale_bypass
            || $this->is_forced_update_check()
            || $this->is_upgrade_context();
    }

    /**
     * upgrader_process_complete: the forced plugins.php check may run again.
     */
    public function reset_plugins_page_cooldown(): void {
        delete_transient('sapm_plugins_page_checked');
    }

    /**
     * Make core run a fresh check on its next call without throwing away the update
     * data it already has. Deleting the transient instead would leave an empty
     * "no updates" transient behind whenever the following check fails.
     */
    private function expire_update_transient(string $name): void {
        $transient = get_site_transient($name);
        if (!is_object($transient)) {
            return; // Nothing cached: core checks anyway.
        }
        $transient->last_checked = 0;
        set_site_transient($name, $transient);
    }

    /**
     * WP-Cron event of a core update check: core skips it when last_checked is under two hours old, and that is
     * also the time of a check the optimizer skipped on an admin page moments before. Without this, a site where
     * only such page views start WP-Cron would never check.
     */
    public function expire_skipped_check(): void {
        $category = self::CORE_CHECKS[current_filter()] ?? '';
        if ($category !== '' && time() - $this->get_last_check_time($category) >= 2 * HOUR_IN_SECONDS) {
            $this->expire_update_transient('update_' . $category);
        }
    }

    /**
     * Strategy 2: Page-Specific Updates
     * Only allow update checks on specific pages
     */
    private function setup_page_specific(): void {
        if ($this->is_background_request()) {
            return; // Cron / WP-CLI always check normally.
        }

        // Check page early
        add_action('admin_init', [$this, 'check_allowed_page'], 1);

        // Block HTTP requests on non-allowed pages
        add_filter('pre_http_request', [$this, 'maybe_block_update_request'], 5, 3);
    }

    /**
     * Strategy 3: Cron-Only Updates
     * All update checks happen via WP-Cron, admin pages read from cache
     */
    private function setup_cron_only(): void {
        // Block update HTTP requests outside WP-Cron and WP-CLI (wp plugin update must see updates).
        if (!$this->is_background_request()) {
            add_filter('pre_http_request', [$this, 'block_all_update_requests'], 5, 3);
        }

        // Ensure cron job exists
        $this->ensure_update_cron();

        // Update pages may always check; force_check_on_plugins_page only controls the
        // extra refresh on plugins.php (see check_allowed_page()).
        if (is_admin() && !wp_doing_ajax() && !$this->is_background_request()) {
            add_action('admin_init', [$this, 'check_allowed_page'], 1);
        }
    }
    
    /**
     * Check if update transient is stale and refresh if needed
     * This runs once per admin session to ensure accurate update counts
     */
    public function maybe_refresh_stale_transient(): void {
        // Only on update related pages, so other admin pages skip the option reads.
        if (!$this->is_update_page()) {
            return;
        }

        // Only run once per hour to avoid excessive refreshes
        $last_stale_check = get_transient('sapm_stale_check_done');
        if ($last_stale_check) {
            return;
        }
        
        // Age of the data = last *successful* plugins check. The transient's last_checked
        // cannot be used: core bumps it before every request, also a skipped one.
        $last_checked = $this->get_last_check_time('plugins');

        if (!$last_checked || (time() - $last_checked) / HOUR_IN_SECONDS > $this->max_stale_hours()) {
            // Refresh now on this update page (does not depend on WP-Cron running) and
            // also schedule a background refresh for the other categories.
            $this->stale_bypass = true;
            $this->expire_update_transient('update_plugins');
            $this->expire_update_transient('update_themes');
            $this->schedule_immediate_refresh();
        }

        set_transient('sapm_stale_check_done', true, HOUR_IN_SECONDS);
    }

    /**
     * Hours after which update data counts as stale, per strategy.
     */
    private function max_stale_hours(): int {
        $strategy = $this->config['strategy'] ?? self::DEFAULTS['strategy'];
        if ($strategy === 'ttl_extension') {
            return max(1, (int) ($this->config['ttl_hours'] ?? 24)) + 1;
        }
        if ($strategy === 'cron_only') {
            // Plain array: match() would need PHP 8.0.
            $stale_limits = [
                'hourly'     => 2,
                'twicedaily' => 14,
                'daily'      => 26,
            ];
            return $stale_limits[$this->config['cron_interval'] ?? 'twicedaily'] ?? 14;
        }
        return 14;
    }
    
    /**
     * Schedule immediate one-time update check
     */
    private function schedule_immediate_refresh(): void {
        // Use one-time event to avoid blocking current request
        if (!wp_next_scheduled('sapm_immediate_update_check')) {
            wp_schedule_single_event(time() + 5, 'sapm_immediate_update_check');
            add_action('sapm_immediate_update_check', [$this, 'run_cron_update_check']);
        }
    }

    /**
     * Check if current page is allowed for updates
     */
    public function check_allowed_page(): void {
        global $pagenow;
        
        $allowed = $this->config['allowed_pages'] ?? self::DEFAULTS['allowed_pages'];
        $this->is_allowed_page = in_array($pagenow, $allowed, true);
        
        // Force check on plugins page if configured
        if ($this->is_allowed_page && 
            $this->config['force_check_on_plugins_page'] && 
            $pagenow === 'plugins.php') {
            // Clear the update cache to force a fresh check, but only when the last real
            // check is older than an hour (each forced check costs several outbound requests).
            // Same 1 hour window core uses on plugins.php; the cached data is kept if the check fails.
            $last_checked = $this->get_last_check_time('plugins');
            if ((!$last_checked || (time() - $last_checked) >= HOUR_IN_SECONDS)
                && !get_transient('sapm_plugins_page_checked')) {
                $this->expire_update_transient('update_plugins');
                set_transient('sapm_plugins_page_checked', true, HOUR_IN_SECONDS);
            }
        }
    }

    /**
     * Is the current admin page one where update data is shown or refreshed?
     */
    private function is_update_page(): bool {
        return in_array($GLOBALS['pagenow'] ?? '', self::UPDATE_PAGES, true);
    }

    /**
     * Check if URL is an update endpoint
     */
    private function is_update_endpoint(string $url): bool {
        $blocked = $this->config['blocked_endpoints'] ?? self::DEFAULTS['blocked_endpoints'];
        
        foreach ((array) $blocked as $pattern) {
            $pattern = trim((string) $pattern);
            if ($pattern !== '' && stripos($url, $pattern) !== false) {
                return true;
            }
        }
        
        return false;
    }

    /**
     * Check if URL is from whitelisted plugin updater
     */
    private function is_whitelisted_updater(string $url): bool {
        $whitelist = $this->config['plugin_updater_whitelist'] ?? [];
        
        foreach ($whitelist as $pattern) {
            if (stripos($url, $pattern) !== false) {
                return true;
            }
        }
        
        return false;
    }

    /**
     * Check if URL is from blacklisted plugin updater
     * 
     * Now blocks ALL known plugin updater endpoints automatically,
     * unless they are in the whitelist.
     */
    private function is_blacklisted_updater(string $url): bool {
        // Only endpoints the site admin selected in the settings are blocked.
        $blacklist = $this->config['plugin_updater_blacklist'] ?? [];
        foreach ((array) $blacklist as $pattern) {
            $pattern = trim((string) $pattern);
            if ($pattern !== '' && stripos($url, $pattern) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * Maybe block update request (page-specific strategy)
     * 
     * @param mixed $preempt False to continue, response array to short-circuit
     * @param array $args Request arguments
     * @param string $url Request URL
     * @return mixed
     */
    /**
     * Throttle update HTTP requests so they only run after the configured TTL.
     * Used by setup_ttl_extension(). Unlike the previous transient filter
     * approach, this only blocks the outbound HTTP request - WordPress keeps
     * using its own update cache normally.
     *
     * @param mixed  $preempt False to continue.
     * @param array  $args    Request args.
     * @param string $url     Target URL.
     * @return mixed
     */
    public function maybe_throttle_update_request($preempt, array $args, string $url) {
        if ($preempt !== false) {
            return $preempt;
        }
        if (!$this->is_update_endpoint($url)) {
            return $preempt;
        }
        if ($this->is_forced_update_check() || $this->stale_bypass || $this->is_upgrade_context()) {
            return $preempt;
        }
        // Throttle per endpoint category; allow the first-ever check of each category.
        $category = self::endpoint_category($url);
        $last_checked = $category !== '' ? $this->get_last_check_time($category) : 0;
        if (!$last_checked) {
            return $preempt;
        }
        $ttl_seconds = (int) ($this->config['ttl_hours'] ?? 24) * HOUR_IN_SECONDS;
        if ((time() - $last_checked) < $ttl_seconds) {
            return $this->create_cached_response($url, 'ttl_throttle');
        }
        return $preempt;
    }

    public function maybe_block_update_request($preempt, array $args, string $url) {
        // If already blocked, return that
        if ($preempt !== false) {
            return $preempt;
        }

        // Check if it's an update endpoint
        if (!$this->is_update_endpoint($url)) {
            // Blocked third-party updater, except where update checks are allowed (installs and updates included).
            if ($this->is_blacklisted_updater($url) && !$this->is_whitelisted_updater($url) && !$this->is_check_allowed_now()) {
                return $this->create_cached_response($url, 'blacklisted');
            }
            return $preempt;
        }

        // Check if whitelisted
        if ($this->is_whitelisted_updater($url)) {
            return $preempt;
        }

        // Allowed page, core's "Check again", stale data or an install/update: let it through.
        if ($this->is_check_allowed_now()) {
            return $preempt;
        }

        // Block and return cached/empty response
        return $this->create_cached_response($url, 'page_specific');
    }

    /**
     * Block all update requests (cron-only strategy)
     */
    public function block_all_update_requests($preempt, array $args, string $url) {
        if ($preempt !== false) {
            return $preempt;
        }

        if ($this->is_whitelisted_updater($url)) {
            return $preempt;
        }

        // Block all update endpoints, except where the admin explicitly asks for a check.
        if ($this->is_update_endpoint($url)) {
            if ($this->is_check_allowed_now()) {
                return $preempt;
            }
            return $this->create_cached_response($url, 'cron_only');
        }

        // Block blacklisted plugin updaters, except where update checks are allowed (installs and updates included).
        if ($this->is_blacklisted_updater($url) && !$this->is_check_allowed_now()) {
            return $this->create_cached_response($url, 'blacklisted');
        }

        return $preempt;
    }

    /**
     * Short-circuit response for a skipped update request.
     *
     * Returns an empty 503 response so WordPress (and well-behaved third-party
     * updaters) treat the check as failed and keep the update data they already
     * have. Faking an empty "no updates" 200 response would be persisted by core
     * and hide available (security) updates. A WP_Error is deliberately NOT used:
     * core would then log "An unexpected error occurred. Something may be wrong
     * with WordPress.org..." via wp_trigger_error() and retry over plain HTTP on
     * every skipped check.
     *
     * @return array
     */
    private function create_cached_response(string $url, string $reason): array {
        // Log blocked request
        $this->blocked_requests[] = [
            'url' => $url,
            'reason' => $reason,
            'time' => microtime(true),
        ];

        // WooPayments incentives expects 204 No Content when no incentives available
        if (strpos($url, 'wcpay/incentives') !== false) {
            return [
                'headers' => [
                    'content-type' => 'application/json',
                    'cache-for' => (string) DAY_IN_SECONDS, // Cache for 1 day
                ],
                'body' => '', // 204 has no body
                'response' => [
                    'code' => 204,
                    'message' => 'No Content (ALTOS Cached)',
                ],
                'cookies' => [],
                'filename' => null,
            ];
        }

        return [
            'headers' => [
                'content-type' => 'application/json',
            ],
            'body' => '',
            'response' => [
                'code' => 503,
                'message' => 'Service Unavailable (skipped by ALTOS Update Optimizer: ' . $reason . ')',
            ],
            'cookies' => [],
            'filename' => null,
        ];
    }

    /**
     * Ensure update cron job exists (for cron-only strategy)
     */
    private function ensure_update_cron(): void {
        $interval = $this->config['cron_interval'] ?? 'twicedaily';
        $hook = 'sapm_cron_update_check';

        if (wp_get_schedule($hook) !== $interval) {
            $this->unschedule_cron();
            wp_schedule_event(time() + 300, $interval, $hook); // Start in 5 minutes
        }
        
        add_action($hook, [$this, 'run_cron_update_check']);
    }

    /**
     * Unschedule cron job
     */
    public function unschedule_cron(): void {
        // Clears every instance (duplicates included), not only the next one.
        wp_clear_scheduled_hook('sapm_cron_update_check');
    }

    /**
     * Run update check via cron
     */
    public function run_cron_update_check(): void {
        $this->run_fresh_checks();

        // Log the check
        update_option('sapm_last_cron_update_check', time(), false);
    }

    /**
     * Run fresh plugin, theme and core checks. The cached update data is only marked
     * as expired, so a failed check (timeout, API down) keeps the previous results.
     *
     * @return array{plugins:bool,themes:bool,core:bool} true where the API answered 200
     */
    private function run_fresh_checks(): array {
        // record_update_check() reports which categories got a 200 during this run.
        if (!has_filter('http_response', [$this, 'record_update_check'])) {
            add_filter('http_response', [$this, 'record_update_check'], 10, 3);
        }
        $this->recorded = [];

        $this->expire_update_transient('update_plugins');
        $this->expire_update_transient('update_themes');
        $this->expire_update_transient('update_core');

        wp_update_plugins();
        wp_update_themes();
        wp_version_check([], true);

        return [
            'plugins' => !empty($this->recorded['plugins']),
            'themes'  => !empty($this->recorded['themes']),
            'core'    => !empty($this->recorded['core']),
        ];
    }

    /**
     * Maybe show stale indicator in admin
     */
    public function maybe_show_stale_indicator(): void {
        // Only show on relevant pages
        global $pagenow;
        if (!in_array($pagenow, ['plugins.php', 'update-core.php', 'themes.php'], true)
            || !current_user_can('update_plugins')) {
            return;
        }

        // Real age of the data (core's last_checked moves on every attempt, also a skipped one).
        $last_checked = $this->get_last_check_time('plugins');
        if (!$last_checked) {
            return;
        }

        $hours_ago = round((time() - $last_checked) / HOUR_IN_SECONDS, 1);
        
        // Only show if older than 1 hour
        if ($hours_ago < 1) {
            return;
        }

        $message = sprintf(
            '<span class="sapm-update-indicator" style="color: #666; font-style: italic;">%s</span>',
            sprintf(
                /* translators: %s: hours ago */
                esc_html__('Updates checked %s hours ago', 'altos'),
                number_format($hours_ago, 1)
            )
        );

        // Refresh link everywhere except the page the link leads to.
        if ($pagenow !== 'update-core.php') {
            $refresh_url = admin_url('update-core.php?force-check=1');
            $message .= sprintf(
                ' | <a href="%s">%s</a>',
                esc_url($refresh_url),
                esc_html__('Check now', 'altos')
            );
        }

        echo '<div class="notice notice-info is-dismissible"><p>' . wp_kses_post($message) . '</p></div>';
    }

    /**
     * Return the unix timestamp of the most recent plugin-update check, or 0.
     */
    private function get_last_check_time(string $category = 'plugins'): int {
        // Core bumps update_*->last_checked *before* every request (even a blocked
        // one), so it cannot be used for throttling. Use our own record instead.
        $checks = $this->get_last_checks();
        if ($checks) {
            return (int) ($checks[$category] ?? 0);
        }
        // Before 2.0 only one timestamp (any endpoint) was stored.
        return (int) get_option(self::LAST_CHECK_OPTION, 0);
    }

    /**
     * @return array<string,int> Last successful check per endpoint category.
     */
    private function get_last_checks(): array {
        $checks = get_option(self::LAST_CHECKS_OPTION, []);
        return is_array($checks) ? $checks : [];
    }

    /**
     * Debug output in admin footer
     */
    public function debug_output(): void {
        if (empty($this->blocked_requests)) {
            return;
        }

        $lines = [];
        $lines[] = 'SAPM Update Optimizer Debug:';
        $lines[] = 'Strategy: ' . ($this->config['strategy'] ?? 'unknown');
        $lines[] = 'Is Allowed Page: ' . ($this->is_allowed_page ? 'Yes' : 'No');
        $lines[] = 'Blocked Requests:';
        foreach ($this->blocked_requests as $request) {
            $lines[] = '  - [' . $request['reason'] . '] ' . $request['url'];
        }
        // Emitted as a real HTML comment (invisible); esc_html() keeps the content from closing it.
        echo "\n<!--\n" . esc_html(implode("\n", $lines)) . "\n-->\n";
    }

    /**
     * Load configuration from options
     */
    private function load_config(): void {
        $saved = get_option('sapm_update_optimizer_config', []);
        if (!is_array($saved)) {
            $saved = [];
        }
        if ($saved && (int) ($saved['_migrated'] ?? 0) < self::CONFIG_MIGRATION) {
            $saved = self::migrate_saved_config($saved);
            update_option('sapm_update_optimizer_config', $saved, false);
        }
        $this->config = array_merge(self::DEFAULTS, $saved);
    }

    /**
     * One-time migration of a saved config (runs once, then "_migrated" is stored).
     *
     * 1: drop api.zizicache.com from the updater blacklist, but only when the saved
     *    list is still the untouched pre-2.0 default. A list the admin edited is kept.
     * 2: known updater hosts of the pre-2.0 list that no plugin uses are removed from both lists
     *    (they never matched a request), too broad ones are replaced (RETIRED_UPDATER_HOSTS).
     * 3: the list of languages (api.wordpress.org/translations) is no update check. Blocked, it left the language
     *    choice in Settings and in user profiles without the languages that are not installed.
     */
    public static function migrate_saved_config(array $saved): array {
        $done = (int) ($saved['_migrated'] ?? 0);
        if ($done < 1 && isset($saved['plugin_updater_blacklist']) && is_array($saved['plugin_updater_blacklist'])) {
            $list = array_map(static function ($v) {
                return trim((string) $v);
            }, $saved['plugin_updater_blacklist']);
            $legacy = self::LEGACY_BLACKLIST;
            sort($list);
            sort($legacy);
            if ($list === $legacy) {
                $saved['plugin_updater_blacklist'] = self::DEFAULTS['plugin_updater_blacklist'];
            }
        }
        if ($done < 2) {
            foreach (['plugin_updater_blacklist', 'plugin_updater_whitelist'] as $key) {
                if (isset($saved[$key]) && is_array($saved[$key])) {
                    $saved[$key] = self::replace_retired_hosts($saved[$key]);
                }
            }
        }
        if ($done < 3 && isset($saved['blocked_endpoints']) && is_array($saved['blocked_endpoints'])) {
            $saved['blocked_endpoints'] = array_values(array_diff($saved['blocked_endpoints'], ['api.wordpress.org/translations']));
        }
        $saved['_migrated'] = self::CONFIG_MIGRATION;
        return $saved;
    }

    /**
     * A host list with the retired known hosts removed or replaced, order and other entries kept.
     *
     * @param array $list
     * @return string[]
     */
    private static function replace_retired_hosts(array $list): array {
        $out = [];
        foreach ($list as $entry) {
            if (!is_string($entry)) {
                continue;
            }
            $key = strtolower(trim($entry));
            if (array_key_exists($key, self::RETIRED_UPDATER_HOSTS)) {
                $entry = self::RETIRED_UPDATER_HOSTS[$key];
                if ($entry === null) {
                    continue;
                }
            }
            if (!in_array($entry, $out, true)) {
                $out[] = $entry;
            }
        }
        return $out;
    }

    /**
     * The stored config changed (a save, an import, an undo or WP-CLI, hooked in altos.php): read it again and
     * let the background check follow it.
     */
    public function apply_saved_config(): void {
        $this->load_config();
        if ($this->is_enabled() && $this->config['strategy'] === 'cron_only') {
            $this->ensure_update_cron();
        } else {
            $this->unschedule_cron();
        }
    }

    /**
     * Configuration of a site that never saved the settings.
     */
    public static function default_config(): array {
        return self::DEFAULTS;
    }

    /**
     * Get current configuration
     */
    public function get_config(): array {
        return $this->config;
    }

    /**
     * Check if optimizer is enabled
     */
    public function is_enabled(): bool {
        return !empty($this->config['enabled']);
    }

    /**
     * Force update check now (for manual refresh)
     */
    public function force_update_check(): array {
        // Temporarily disable our hooks
        remove_filter('pre_http_request', [$this, 'maybe_throttle_update_request'], 5);
        remove_filter('pre_http_request', [$this, 'maybe_block_update_request'], 5);
        remove_filter('pre_http_request', [$this, 'block_all_update_requests'], 5);
        
        // Run checks (cached data is kept if a check fails)
        $checked = $this->run_fresh_checks();

        // Re-enable hooks (never in WP-Cron or WP-CLI, which are not blocked)
        $strategy = $this->config['strategy'] ?? self::DEFAULTS['strategy'];
        if ($this->is_enabled() && !$this->is_background_request()) {
            if ($strategy === 'ttl_extension') {
                add_filter('pre_http_request', [$this, 'maybe_throttle_update_request'], 5, 3);
            } elseif ($strategy === 'page_specific') {
                add_filter('pre_http_request', [$this, 'maybe_block_update_request'], 5, 3);
            } elseif ($strategy === 'cron_only') {
                add_filter('pre_http_request', [$this, 'block_all_update_requests'], 5, 3);
            }
        }

        delete_transient('sapm_plugins_page_checked');

        return [
            // The plugins check is what the badge and the plugins list rely on.
            'success' => $checked['plugins'],
            'plugins' => $checked['plugins'],
            'themes' => $checked['themes'],
            'core' => $checked['core'],
            'timestamp' => time(),
        ];
    }

    /**
     * Get detailed breakdown of available updates from cached site transients.
     *
     * @return array{plugins:int,themes:int,core:int,translations:int,total:int,total_with_translations:int}
     */
    public static function get_update_breakdown(): array {
        $plugin_transient = get_site_transient('update_plugins');
        $theme_transient = get_site_transient('update_themes');
        $core_transient = get_site_transient('update_core');

        $plugins = self::count_transient_items($plugin_transient, 'response');
        $themes = self::count_transient_items($theme_transient, 'response');
        $translations = self::count_transient_items($plugin_transient, 'translations')
            + self::count_transient_items($theme_transient, 'translations')
            + self::count_transient_items($core_transient, 'translations');
        $core = self::count_core_updates($core_transient);
        $total = $plugins + $themes + $core;

        return [
            'plugins' => $plugins,
            'themes' => $themes,
            'core' => $core,
            'translations' => $translations,
            'total' => $total,
            'total_with_translations' => $total + $translations,
        ];
    }

    /**
     * Count array items in a transient object property.
     */
    private static function count_transient_items($transient, string $property): int {
        if (!is_object($transient) || !isset($transient->{$property}) || !is_array($transient->{$property})) {
            return 0;
        }

        return count($transient->{$property});
    }

    /**
     * Count available core updates from update_core transient.
     */
    private static function count_core_updates($core_transient): int {
        if (!is_object($core_transient) || !isset($core_transient->updates) || !is_array($core_transient->updates)) {
            return 0;
        }

        $count = 0;
        foreach ($core_transient->updates as $update) {
            $response = is_object($update)
                ? ($update->response ?? null)
                : (is_array($update) ? ($update['response'] ?? null) : null);

            if ($response === 'upgrade') {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Get ALL known plugin update endpoints (for internal use/blocking)
     * Returns: [endpoint => display_name]
     */
    public static function get_known_plugin_updaters(): array {
        // Derive from the canonical mapping to avoid duplicate maintenance
        return array_map(
            fn(array $info): string => $info['name'],
            self::get_known_plugin_updaters_with_mapping()
        );
    }

    /**
     * Known third-party updater hosts: [pattern => ['name' => label, 'plugins' => plugin folders]].
     * A pattern blocks a request when the request URL contains it (any case). Every entry was checked
     * against the code of the plugin (file noted); entries without such a check are not listed.
     * Other plugins can add theirs with the filter altos_known_plugin_updaters.
     */
    public static function get_known_plugin_updaters_with_mapping(): array {
        $known = [
            // zizi-cache: src/Updater.php and src/LicenseManager.php (api.zizicache.com/v1/...).
            'api.zizicache.com' => [
                'name' => 'ZiziCache',
                'plugins' => ['zizi-cache'],
            ],
            // duplicator-pro: addons/probase/src/License/License.php, EDD updater and licence on duplicator.com.
            'https://duplicator.com/' => [
                'name' => 'Duplicator Pro',
                'plugins' => ['duplicator-pro'],
            ],
            // duplicator-pro: classes/class.constants.php TRANSLATIONS_API_URL.
            'translations.duplicator.com' => [
                'name' => 'Duplicator Pro translations',
                'plugins' => ['duplicator-pro'],
            ],
            // elementor-pro: license/api.php BASE_URL, version and licence checks. Elementor (free) uses other paths.
            'my.elementor.com/api/v2/' => [
                'name' => 'Elementor Pro',
                'plugins' => ['elementor-pro'],
            ],
            // flying-press: licensing/src/Client.php and License.php, SureCart licences (shared by plugins sold with SureCart).
            'api.surecart.com/v1/public/licenses' => [
                'name' => 'FlyingPress',
                'plugins' => ['flying-press'],
            ],
            // perfmatters: perfmatters.php PERFMATTERS_STORE_URL, EDD updater and licence.
            'perfmatters.io' => [
                'name' => 'Perfmatters',
                'plugins' => ['perfmatters'],
            ],
            // wp-rocket: inc/Engine/Plugin/UpdaterSubscriber.php UPDATE_ENDPOINT.
            'api.wp-rocket.me/check_update.php' => [
                'name' => 'WP Rocket',
                'plugins' => ['wp-rocket'],
            ],
            // woocommerce: src/Internal/Admin/Suggestions/Incentives/WooPayments.php, payment offers in wp-admin.
            'public-api.wordpress.com/wpcom/v2/wcpay/incentives' => [
                'name' => 'WooPayments offers',
                'plugins' => ['woocommerce', 'woocommerce-payments'],
            ],
        ];

        $filtered = function_exists('apply_filters') ? apply_filters('altos_known_plugin_updaters', $known) : $known;
        if (!is_array($filtered)) {
            return $known;
        }
        $clean = [];
        foreach ($filtered as $pattern => $info) {
            $pattern = trim((string) $pattern);
            if ($pattern === '' || strlen($pattern) > 200 || !is_array($info)) {
                continue;
            }
            $folders = [];
            foreach ((array) ($info['plugins'] ?? ($info['plugin_file'] ?? [])) as $plugin) {
                $folder = self::plugin_folder((string) $plugin);
                if ($folder !== '' && !in_array($folder, $folders, true)) {
                    $folders[] = $folder;
                }
            }
            if (!$folders) {
                continue;
            }
            $name = trim((string) ($info['name'] ?? ''));
            $clean[$pattern] = [
                'name' => $name !== '' ? $name : $pattern,
                'plugins' => $folders,
            ];
        }
        return $clean;
    }

    /**
     * Folder of a plugin ("elementor-pro" for "elementor-pro/elementor-pro.php" or "elementor-pro"), or the
     * file name of a single-file plugin ("hello.php").
     */
    private static function plugin_folder(string $plugin): string {
        $plugin = trim(str_replace('\\', '/', $plugin), '/');
        if ($plugin === '') {
            return '';
        }
        $slash = strpos($plugin, '/');
        return strtolower($slash === false ? $plugin : substr($plugin, 0, $slash));
    }

    /**
     * Folders of the installed plugins (get_plugins(), cached by WordPress for the request).
     *
     * @return array<string,bool>
     */
    private static function installed_plugin_folders(): array {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $folders = [];
        foreach (array_keys((array) get_plugins()) as $file) {
            $folder = self::plugin_folder((string) $file);
            if ($folder !== '') {
                $folders[$folder] = true;
            }
        }
        return $folders;
    }

    /**
     * Known updaters of installed plugins (for the UI), matched by plugin folder, so a plugin whose main
     * file has another name is found too.
     *
     * @param bool $include_all If true, returns all known updaters
     * @return array [endpoint => display_name]
     */
    public static function get_installed_plugin_updaters(bool $include_all = false): array {
        if ($include_all) {
            return self::get_known_plugin_updaters();
        }
        $folders = self::installed_plugin_folders();
        $installed = [];
        foreach (self::get_known_plugin_updaters_with_mapping() as $endpoint => $info) {
            foreach ($info['plugins'] as $folder) {
                if (isset($folders[$folder])) {
                    $installed[$endpoint] = $info['name'];
                    break;
                }
            }
        }
        return $installed;
    }

    /**
     * Known updaters of plugins that are not installed.
     *
     * @return array [endpoint => display_name]
     */
    public static function get_uninstalled_plugin_updaters(): array {
        return array_diff_key(self::get_known_plugin_updaters(), self::get_installed_plugin_updaters());
    }
}

// Initialize on plugins_loaded (after SAPM Core) - only in admin/cron context
if (is_admin() || wp_doing_cron() || (defined('WP_CLI') && WP_CLI)) {
    add_action('plugins_loaded', ['SAPM_Update_Optimizer', 'init'], 0);
}
