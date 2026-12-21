<?php
/**
 * SAPM Database Handler
 *
 * Manages a plugin-owned custom database table (`{prefix}sapm_sampling_data`)
 * for performance-sampling storage with a 30-day retention policy.
 *
 * The table is specific to this plugin (not a WordPress core table). All
 * queries operate on this single table. The table name is built from
 * `$wpdb->prefix` and a hard-coded identifier - there is no user input on
 * the table identifier. WordPress.org plugin-check rules around direct
 * database queries, caching and prepared-statement placeholders for table
 * names are therefore not applicable; the queries are sanitised via
 * `$wpdb->prepare()` for all user-supplied values.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.SchemaChange
 * phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
 * phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter
 *
 * @package SmartAdminPluginManager
 * @since   1.2.0
 */

if (!defined('ABSPATH')) {
    exit;
}

class SAPM_Database {

    /** @var string Table name for sampling data */
    private static $table_name = 'sapm_sampling_data';

    /** @var int Maximum retention days */
    private const RETENTION_DAYS = 30;

    /** @var int Maximum samples per trigger */
    private const MAX_SAMPLES_PER_TRIGGER = 100;

    /** @var int Maximum triggers per request type */
    private const MAX_TRIGGERS_PER_TYPE = 50;

    /** Score of a High suggestion (ALTOS_Page_Suggestions::HIGH) and of a Medium one (SAPM_Core::AUTO_CONFIDENCE_THRESHOLD). */
    public const SCORE_HIGH = 0.9;
    public const SCORE_MEDIUM = 0.7;

    /** Sampled requests a screen or request type needs before a suggestion there can be High (SAPM_Perf_Store::DEFAULT_TARGET). */
    public const MIN_SAMPLES_HIGH = 20;

    /** Below this many sampled requests a suggestion is at most Low. */
    public const MIN_SAMPLES_MEDIUM = 5;

    /** Highest score a suggestion keeps when it may not be High, and when it may not be Medium. */
    public const CAP_MEDIUM = 0.85;
    public const CAP_LOW = 0.6;

    /** Plugins seen registering public post types or taxonomies on sampled requests (ALTOS_Content_Types). */
    public const CONTENT_TYPES_OPTION = 'altos_content_type_plugins';

    /** @var bool|null Cached result of tables_exist check (per-request) */
    private static $tables_exist_cache = null;

    /** @var array Cached cleanup status per request_type (per-request) */
    private static $cleanup_checked = [];

    /**
     * Plugins that are safe to block for AJAX/REST/Cron requests
     * These plugins typically only need to run on frontend or specific admin screens
     * 
     * Key = plugin slug pattern, Value = request types where safe to block
     * @var array<string, array<string>>
     */
    private static $safe_to_block_patterns = [
        // Only plugins that register no AJAX actions or REST routes used by their own UI or jobs.
        // Admin settings pages of most plugins talk to AJAX/REST, so the list stays cron-only.
        'host-webfonts-local' => ['cron'], // OMGF
        'omgf' => ['cron'],
        'gallery-lightbox' => ['cron'],
        'duracelltomi-google-tag-manager' => ['cron'], // GTM4WP
        'code-profiler' => ['cron'],
        'query-monitor' => ['cron'],
        'wp-seopress' => ['cron'],
        'seopress' => ['cron'],
    ];

    /**
     * Plugins that are never suggested for blocking, by category (exact slug = plugin folder).
     * @var array<string, array<string>>
     */
    private static $never_suggest_slugs = [
        'builder' => [
            'elementor', 'elementor-pro', 'beaver-builder-lite-version', 'bb-plugin', 'bb-theme-builder',
            'divi-builder', 'oxygen', 'breakdance', 'brizy', 'brizy-pro', 'js_composer', 'siteorigin-panels',
            'ultimate-addons-for-gutenberg', 'generateblocks', 'generateblocks-pro', 'kadence-blocks',
            'stackable-ultimate-gutenberg-blocks', 'bricks', 'fusion-builder', 'fusion-core', 'thrive-visual-editor',
            'visualcomposer', 'cornerstone', 'zionbuilder', 'oxygen-gutenberg', 'beaver-themer', 'divi-ghoster',
        ],
        'security' => [
            'wordfence', 'sucuri-scanner', 'better-wp-security', 'ithemes-security-pro', 'solid-security',
            'all-in-one-wp-security-and-firewall', 'wp-defender', 'defender-security', 'wps-hide-login',
            'limit-login-attempts-reloaded', 'two-factor', 'wp-2fa', 'really-simple-ssl', 'cleantalk-spam-protect',
            'akismet', 'shield-security', 'wp-cerber', 'bulletproof-security', 'ninjafirewall',
        ],
        'cache' => [
            'zizi-cache', 'litespeed-cache', 'wp-rocket', 'w3-total-cache', 'wp-super-cache', 'wp-fastest-cache',
            'autoptimize', 'perfmatters', 'sg-cachepress', 'breeze', 'cache-enabler', 'comet-cache',
            'hummingbird-performance', 'flying-press', 'swift-performance-lite', 'nitropack', 'wp-optimize',
            'redis-cache', 'object-cache-pro', 'docket-cache',
        ],
        'backup' => [
            'updraftplus', 'duplicator', 'duplicator-pro', 'backwpup', 'backwpup-pro', 'all-in-one-wp-migration',
            'wp-migrate-db', 'wp-migrate-db-pro', 'wpvivid-backuprestore', 'backup-backup', 'blogvault-real-time-backup',
            'wp-all-import', 'wp-all-import-pro', 'wp-all-export', 'wp-all-export-pro', 'wordpress-importer',
            'order-import-export-for-woocommerce', 'woo-order-export-lite', 'woocommerce-xml-csv-product-import',
        ],
        'translation' => [
            'loco-translate', 'translatepress-multilingual', 'sitepress-multilingual-cms', 'polylang', 'polylang-pro',
            'weglot', 'wpml-string-translation', 'woocommerce-multilingual',
        ],
        'email' => [
            'wp-mail-smtp', 'wp-mail-smtp-pro', 'fluent-smtp', 'post-smtp', 'easy-wp-smtp', 'mailpoet',
            'mailpoet-premium', 'newsletter', 'fluent-crm', 'sendinblue-wordpress-plugin', 'mailchimp-for-wp',
        ],
        'consent' => [
            'complianz-gdpr', 'complianz-gdpr-premium', 'cookie-notice', 'cookiebot', 'cookie-law-info',
            'gdpr-cookie-compliance', 'cookieyes',
        ],
    ];

    /**
     * Plugins that register post types, taxonomies or custom fields (exact folder slug). Fallback for the
     * behavior check (ALTOS_Content_Types records the plugins seen registering public post types or taxonomies
     * on sampled requests). Blocking them on AJAX, REST, cron, WP-CLI or a content screen can break every request
     * that touches their content, so a suggestion there is at most Low and carries a warning.
     * @var string[]
     */
    private static $content_type_slugs = [
        'acpt', 'acpt-lite', 'advanced-custom-post-type', 'advanced-custom-fields', 'advanced-custom-fields-pro',
        'secure-custom-fields', 'acf-extended', 'acf-extended-pro', 'pods', 'jet-engine', 'meta-box', 'meta-box-aio',
        'mb-custom-post-type', 'meta-box-builder', 'custom-post-type-ui', 'types', 'toolset-blocks', 'wp-views',
        'custom-field-suite', 'carbon-fields', 'piklist', 'wck-custom-fields-and-custom-post-types-creator',
        'custom-post-types', 'cpt-ui', 'acf-pro', 'jetengine', 'metabox',
    ];

    /**
     * Plugins that MUST run for specific request types (never suggest blocking)
     * @var array<string, array<string>>
     */
    private static $required_plugins = [
        // WooCommerce core - needs AJAX for cart, REST for app, cron for scheduled tasks
        'woocommerce' => [], // Empty = analyze via sampling (can be heavy but needed)
        
        // Search plugins: AJAX and REST answer the search, cron and background requests build its index.
        'ajax-search-for-woocommerce' => [],
        'fibosearch' => [],
        'searchwp' => [],
        
        // Form plugins: AJAX and REST take the submissions, cron or Action Scheduler sends their e-mails,
        // integrations and retries (a blocked cron run marks the job failed and the e-mail is lost). Never.
        'fluentform' => [],
        'fluentformpro' => [],
        'wpforms' => [],
        'contact-form-7' => [],
        'gravityforms' => [],
        'ninja-forms' => [],
        'formidable' => [],
        'forminator' => [],
        'metform' => [],
        'everest-forms' => [],
        'happyforms' => [],

        // E-mail delivery and newsletters: queues run on cron.
        'wp-mail-smtp' => [],
        'fluent-smtp' => [],
        'post-smtp' => [],
        'easy-wp-smtp' => [],
        'mailpoet' => [],
        'newsletter' => [],
        'fluent-crm' => [],
        'action-scheduler' => [],
        
        // Cache plugins - need to run everywhere for purging
        'litespeed-cache' => [],
        'wp-rocket' => [],
        'wp-super-cache' => [],
        'w3-total-cache' => [],
        
        // Security plugins - their UI, firewall and scans use AJAX/REST and cron
        'wordfence' => [],
        'sucuri' => [],
        'ithemes-security' => [],
        
        // This plugin itself
        'altos' => [],
    ];

    /**
     * Check if a plugin is safe to block for a given request type
     * Based on known plugin patterns and their actual requirements
     * 
     * @param string $plugin_file Plugin file path (e.g., 'loco-translate/loco.php')
     * @param string $request_type Request type (ajax, rest, cron, cli)
     * @return array{safe: bool, reason: string|null}
     */
    public static function is_plugin_safe_to_block(string $plugin_file, string $request_type): array {
        $plugin_slug = strtolower(dirname($plugin_file));
        if ($plugin_slug === '.') {
            $plugin_slug = strtolower(basename($plugin_file, '.php'));
        }
        
        /**
         * Filter to extend safe_to_block patterns
         * 
         * @param array $patterns Array of plugin patterns => request types
         * @return array Modified patterns
         */
        $safe_patterns = apply_filters('sapm_safe_to_block_patterns', self::$safe_to_block_patterns);
        
        /**
         * Filter to extend required plugins list
         * 
         * @param array $required Array of required plugin patterns => blockable request types
         * @return array Modified required plugins
         */
        $required_plugins = apply_filters('sapm_required_plugins', self::$required_plugins);
        
        // Sort patterns by length descending to match more specific patterns first
        // e.g., 'ajax-search-for-woocommerce' before 'woocommerce'
        uksort($required_plugins, fn($a, $b) => strlen($b) - strlen($a));
        
        // Check if plugin is in the "required" list and request type is NOT in blockable types
        foreach ($required_plugins as $pattern => $blockable_types) {
            // Use more precise matching: pattern must match the start or be a separate word
            $matches = (
                $plugin_slug === $pattern ||                                    // Exact match
                strpos($plugin_slug, $pattern . '/') === 0 ||                   // Starts with pattern/
                strpos($plugin_slug, $pattern . '-') === 0 ||                   // Starts with pattern-
                preg_match('/^' . preg_quote($pattern, '/') . '(?:[\/\-]|$)/', $plugin_slug)  // Pattern at start
            );
            
            if ($matches) {
                // Empty array = never suggest blocking
                if (empty($blockable_types)) {
                    return [
                        'safe' => false,
                        /* translators: %s: plugin slug */
                        'reason' => sprintf(__('Plugin "%s" is critical and should not be blocked', 'altos'), $pattern),
                    ];
                }
                // If request_type is in blockable_types, it's safe to block
                if (in_array($request_type, $blockable_types, true)) {
                    return [
                        'safe' => true,
                        /* translators: 1: plugin slug, 2: request type (e.g., AJAX) */
                        'reason' => sprintf(__('Plugin "%1$s" does not need to run for %2$s requests', 'altos'), $pattern, strtoupper($request_type)),
                    ];
                }
                // Otherwise, don't block
                return [
                    'safe' => false,
                    /* translators: 1: plugin slug, 2: request type (e.g., AJAX) */
                    'reason' => sprintf(__('Plugin "%1$s" needs to run for %2$s requests', 'altos'), $pattern, strtoupper($request_type)),
                ];
            }
        }
        
        // Check if plugin matches "safe to block" patterns
        foreach ($safe_patterns as $pattern => $safe_request_types) {
            if ($plugin_slug === strtolower((string) $pattern)) {
                if (in_array($request_type, $safe_request_types, true)) {
                    return [
                        'safe' => true,
                        /* translators: 1: plugin slug, 2: request type (e.g., AJAX) */
                        'reason' => sprintf(__('Plugin "%1$s" is typically frontend-only and can be safely blocked for %2$s', 'altos'), $pattern, strtoupper($request_type)),
                    ];
                }
            }
        }
        
        // Default: analyze via sampling data
        return ['safe' => null, 'reason' => null];
    }

    /**
     * Plugins whose work runs on cron (form e-mails and integrations, mail queues, newsletters): 'form', 'email'
     * or '' (folder slug or its prefix, like the critical list). Used by the safety check of the cron rules.
     */
    public static function cron_critical_kind(string $plugin_file): string {
        $slug = self::plugin_slug($plugin_file);
        $kinds = [
            'form' => ['fluentform', 'wpforms', 'contact-form-7', 'gravityforms', 'ninja-forms', 'formidable', 'forminator',
                'metform', 'everest-forms', 'happyforms'],
            'email' => array_merge(self::$never_suggest_slugs['email'], ['action-scheduler']),
        ];
        foreach ($kinds as $kind => $slugs) {
            foreach ($slugs as $pattern) {
                if ($slug === $pattern || strpos($slug, $pattern . '-') === 0 || strpos($slug, $pattern . 'pro') === 0) {
                    return $kind;
                }
            }
        }
        return '';
    }

    /**
     * Plugin folder slug ("woocommerce" for "woocommerce/woocommerce.php").
     */
    private static function plugin_slug(string $plugin_file): string {
        $plugin_file = str_replace('\\', '/', $plugin_file);
        $slug = dirname($plugin_file);
        if ($slug === '.' || $slug === '') {
            $slug = basename($plugin_file, '.php');
        }
        return strtolower($slug);
    }

    /** Option with the list of protected plugin files (autoloaded, read by the loader on every request). */
    public const PROTECTED_OPTION = 'sapm_protected_plugins';

    /** Protected plugins of a new install and of an install without the option. ALTOS is added always. */
    public const DEFAULT_PROTECTED = ['zizi-cache/zizi-cache.php'];

    /** @var array{0:mixed,1:string,2:array<string,true>}|null Raw option, self basename and result of the last call. */
    private static $protected_cache = null;

    /**
     * Basename of ALTOS itself (no pluggable functions, safe in the MU loader phase).
     */
    public static function self_basename(): string {
        if (defined('SAPM_PLUGIN_FILE') && function_exists('plugin_basename')) {
            return (string) plugin_basename(SAPM_PLUGIN_FILE);
        }
        return 'altos/altos.php';
    }

    /**
     * Protected plugins: ALTOS itself (always) and the list stored in sapm_protected_plugins. No rule blocks or defers them in any request type and they are
     * never suggested. Cheap: the option is autoloaded and the result is reused while the stored value is the same.
     *
     * @return array<string, true> plugin file => true
     */
    public static function get_protected_plugins(): array {
        $saved = self::$assumed_protected ?? (function_exists('get_option') ? get_option(self::PROTECTED_OPTION, null) : null);
        $self = self::self_basename();
        if (self::$protected_cache !== null && self::$protected_cache[0] === $saved && self::$protected_cache[1] === $self) {
            return self::$protected_cache[2];
        }
        $protected = ['altos/altos.php' => true, $self => true];
        // Without the option (an update before its migration ran) only ALTOS is protected: the defaults are stored
        // for new installs only, so the rules of an earlier version keep working.
        foreach (is_array($saved) ? $saved : [] as $plugin) {
            if (is_string($plugin) && $plugin !== '' && strpos($plugin, '..') === false) {
                $protected[$plugin] = true;
            }
        }
        self::$protected_cache = [$saved, $self, $protected];
        return $protected;
    }

    /**
     * Store the protected plugins once (autoloaded, the loader reads them on every request): ALTOS and the defaults
     * on a new install, only ALTOS on an install of an earlier version, whose rules may limit a default plugin.
     * An existing list is never changed. Call before sapm_db_version is written (it marks an existing install).
     */
    public static function persist_protected_defaults(): void {
        if (get_option(self::PROTECTED_OPTION, null) !== null) {
            return;
        }
        if (!class_exists('SAPM_Logic_Fixes', false) && is_readable(__DIR__ . '/class-sapm-logic-fixes.php')) {
            require_once __DIR__ . '/class-sapm-logic-fixes.php';
        }
        $existing = !class_exists('SAPM_Logic_Fixes', false) || SAPM_Logic_Fixes::is_existing_install();
        $list = array_merge([self::self_basename()], $existing ? [] : self::DEFAULT_PROTECTED);
        add_option(self::PROTECTED_OPTION, array_values(array_unique($list)), '', 'yes');
    }

    public static function is_protected_plugin(string $plugin_file): bool {
        return isset(self::get_protected_plugins()[$plugin_file]);
    }

    /** @var array|null */
    private static $assumed_protected = null;

    /**
     * Runs $check as if this list was the stored list of protected plugins (an import that brings its own list), null
     * for the stored one.
     *
     * @return mixed
     */
    public static function with_protected(?array $plugins, callable $check) {
        self::$assumed_protected = $plugins;
        try {
            return $check();
        } finally {
            self::$assumed_protected = null;
        }
    }

    /**
     * Protected plugins among the given plugin files (list, same order).
     *
     * @param array $plugins Plugin files.
     * @return string[]
     */
    public static function protected_among(array $plugins): array {
        $protected = self::get_protected_plugins();
        $out = [];
        foreach ($plugins as $plugin) {
            if (is_string($plugin) && isset($protected[$plugin]) && !in_array($plugin, $out, true)) {
                $out[] = $plugin;
            }
        }
        return $out;
    }

    /**
     * Error for a save that would newly Block (or Defer) protected plugins, null when there are none.
     * Used by the rule pages; the loader ignores such rules anyway.
     *
     * @param string[] $plugins Plugin files the save newly blocks or defers.
     * @return WP_Error|null
     */
    public static function protected_block_error(array $plugins) {
        $hit = self::protected_among($plugins);
        if (!$hit || !class_exists('WP_Error')) {
            return null;
        }
        return new WP_Error(
            'protected_plugin',
            sprintf(
                /* translators: %s: list of plugin files */
                _n(
                    '%s is a protected plugin and always loads. Remove it from Protected plugins on the Dependencies page first.',
                    '%s are protected plugins and always load. Remove them from Protected plugins on the Dependencies page first.',
                    count($hit),
                    'altos'
                ),
                implode(', ', $hit)
            ),
            ['status' => 400, 'plugins' => $hit]
        );
    }

    /**
     * WooCommerce or one of its extensions (by folder slug).
     */
    private static function is_woocommerce_family(string $slug): bool {
        return $slug === 'woocommerce'
            || strpos($slug, 'woocommerce-') === 0
            || strpos($slug, 'woo-') === 0
            || strpos($slug, 'wc-') === 0
            || substr($slug, -12) === '-woocommerce'
            || strpos($slug, '-for-woocommerce') !== false;
    }

    /**
     * Admin screens that belong to WooCommerce (lists, editors, settings, reports).
     */
    private static function is_woocommerce_screen(string $screen): bool {
        return in_array($screen, ['product', 'edit-product', 'shop_order', 'edit-shop_order', 'shop_coupon', 'edit-shop_coupon'], true)
            || strpos($screen, 'woocommerce') !== false
            || strpos($screen, 'edit-product_') === 0
            || strpos($screen, '_page_wc-') !== false;
    }

    /**
     * Whether the admin screen is one of the plugin's own pages: a menu page the plugin registered
     * (menu snapshot) or a screen ID that contains the plugin slug.
     */
    public static function is_plugin_own_screen(string $plugin_file, string $screen): bool {
        $screen = strtolower($screen);
        $slug = self::plugin_slug($plugin_file);
        if ($slug !== '' && strpos($screen, $slug) !== false) {
            return true;
        }

        $snapshot_key = defined('SAPM_MENU_SNAPSHOT_OPTION') ? SAPM_MENU_SNAPSHOT_OPTION : 'sapm_menu_snapshots';
        $snapshots = function_exists('get_option') ? get_option($snapshot_key, []) : [];
        $entry = is_array($snapshots) ? ($snapshots[$plugin_file] ?? null) : null;
        if (!is_array($entry)) {
            return false;
        }

        $menu_slugs = array_keys((array) ($entry['__extra'] ?? []));
        $primary = $entry['__primary'] ?? null;
        if (is_array($primary) && !empty($primary['parent_slug'])) {
            $menu_slugs[] = (string) $primary['parent_slug'];
        }
        // Pages the plugin registered (found by their callback): its own top-level page, and its own items under a
        // foreign parent (WooCommerce, Settings), never that parent.
        foreach ((array) ($entry['__owned'] ?? []) as $owned) {
            if (!is_array($owned)) {
                continue;
            }
            if (empty($owned['foreign'])) {
                // Own top-level page; its submenu also holds the items of add-ons, so only the page itself counts.
                if (!empty($owned['parent_slug'])) {
                    $menu_slugs[] = (string) $owned['parent_slug'];
                }
                continue;
            }
            foreach ((array) ($owned['submenu'] ?? []) as $item) {
                if (is_array($item) && !empty($item['slug'])) {
                    $menu_slugs[] = (string) $item['slug'];
                }
            }
        }

        foreach ($menu_slugs as $menu_slug) {
            $menu_slug = strtolower((string) $menu_slug);
            if (preg_match('/[?&]page=([^&#]+)/', $menu_slug, $m)) {
                $menu_slug = $m[1];
            }
            if ($menu_slug === '' || strpos($menu_slug, '.php') !== false) {
                continue;
            }
            $hook = '_page_' . $menu_slug;
            if (substr($screen, -strlen($hook)) === $hook || $screen === $menu_slug) {
                return true;
            }
        }
        return false;
    }

    /**
     * Why a plugin must never be suggested for blocking in the given place, or null when it may be.
     *
     * @param string $plugin_file Plugin file
     * @param string $scope       'request_type' (ajax, rest, cron, cli), 'screen' (admin screen ID) or 'frontend' (context ID)
     * @param string $where       Request type, screen ID or frontend context
     * @return string|null Reason shown in the UI
     */
    public static function get_block_exclusion_reason(string $plugin_file, string $scope, string $where = ''): ?string {
        $slug = self::plugin_slug($plugin_file);
        $reason = null;

        if ($slug === 'altos' || isset(self::get_protected_plugins()[$plugin_file])) {
            $reason = __('Protected plugin', 'altos');
        } elseif (class_exists('SAPM_Dependencies') && method_exists('SAPM_Dependencies', 'is_defer_unsafe')
            && SAPM_Dependencies::is_defer_unsafe($plugin_file)) {
            $reason = __('Other active plugins depend on it', 'altos');
        } else {
            foreach (self::$never_suggest_slugs as $category => $slugs) {
                if (in_array($slug, $slugs, true)) {
                    $labels = [
                        'builder' => __('Page builder', 'altos'),
                        'security' => __('Security plugin', 'altos'),
                        'cache' => __('Cache or performance plugin', 'altos'),
                        'backup' => __('Backup, migration or import plugin', 'altos'),
                        'translation' => __('Translation plugin', 'altos'),
                        'consent' => __('Cookie consent plugin', 'altos'),
                        'email' => __('E-mail delivery or newsletter plugin', 'altos'),
                    ];
                    $reason = $labels[$category];
                    break;
                }
            }
        }

        if ($reason === null && self::is_woocommerce_family($slug)) {
            if ($scope === 'frontend' || ($scope === 'screen' && self::is_woocommerce_screen($where))) {
                $reason = __('WooCommerce or an extension, needed here', 'altos');
            }
        }

        if ($reason === null && $scope === 'screen' && $where !== '' && self::is_plugin_own_screen($plugin_file, $where)) {
            $reason = __('This is the plugin\'s own screen', 'altos');
        }

        /**
         * Filter the reason a plugin is excluded from block suggestions (null = may be suggested).
         *
         * @param string|null $reason
         * @param string      $plugin_file
         * @param string      $scope
         * @param string      $where
         */
        $reason = apply_filters('sapm_block_suggestion_exclusion', $reason, $plugin_file, $scope, $where);
        return is_string($reason) && $reason !== '' ? $reason : null;
    }

    /**
     * Highest confidence a suggestion may keep with this many sampled requests behind it: below MIN_SAMPLES_HIGH it
     * cannot be High, below MIN_SAMPLES_MEDIUM (or with a risk such as a content type plugin) it cannot be Medium.
     */
    public static function cap_confidence(float $score, int $samples, bool $risky = false): float {
        $cap = 1.0;
        if ($samples < self::MIN_SAMPLES_HIGH) {
            $cap = self::CAP_MEDIUM;
        }
        if ($samples < self::MIN_SAMPLES_MEDIUM || $risky) {
            $cap = self::CAP_LOW;
        }
        return min($score, $cap);
    }

    /**
     * Confidence in words for a score with this many sampled requests behind it: high, medium or low.
     */
    public static function confidence_level(float $score, int $samples, bool $risky = false): string {
        if ($risky || $samples < self::MIN_SAMPLES_MEDIUM) {
            return 'low';
        }
        if ($score >= self::SCORE_HIGH && $samples >= self::MIN_SAMPLES_HIGH) {
            return 'high';
        }
        return $score >= self::SCORE_MEDIUM ? 'medium' : 'low';
    }

    /**
     * Why blocking or deferring this plugin here is risky enough to keep the suggestion Low, or null.
     * Plugins that register post types, taxonomies or fields (seen on sampled requests, or on the known list)
     * and add-ons of page builders are risky on AJAX, REST, cron, WP-CLI, the frontend and admin screens that
     * show or edit content. Other admin screens (settings, tools) are not.
     */
    public static function content_type_risk(string $plugin_file, string $scope, string $where = ''): ?string {
        if ($scope === 'screen' && !self::is_content_screen($where)) {
            return null;
        }
        $slug = self::plugin_slug($plugin_file);
        $reason = null;
        $seen = function_exists('get_option') ? get_option(self::CONTENT_TYPES_OPTION, []) : [];
        $entry = is_array($seen) && isset($seen[$plugin_file]) && is_array($seen[$plugin_file]) ? $seen[$plugin_file] : null;
        if ($entry !== null) {
            $names = array_slice(array_map('strval', array_merge((array) ($entry['post_types'] ?? []), (array) ($entry['taxonomies'] ?? []))), 0, 5);
            $reason = $names
                /* translators: %s: comma separated post type and taxonomy names */
                ? sprintf(__('Registers content types (seen: %s). Blocking it can break requests that touch that content.', 'altos'), implode(', ', $names))
                : __('Registers content types. Blocking it can break requests that touch that content.', 'altos');
        } elseif (in_array($slug, self::$content_type_slugs, true)) {
            $reason = __('Registers content types or custom fields. Blocking it can break requests that touch that content.', 'altos');
        } elseif (self::is_builder_addon($slug)) {
            $reason = __('Extends a page builder. Blocking it can break the builder and the pages built with it.', 'altos');
        }

        /**
         * Filter the risk note of a block or defer suggestion (null = no extra risk). A non-null value keeps the
         * suggestion at most Low and shows the note in its Why panel.
         *
         * @param string|null $reason
         * @param string      $plugin_file
         * @param string      $scope 'request_type', 'screen' or 'frontend'
         * @param string      $where
         */
        $reason = apply_filters('altos_suggestion_content_risk', $reason, $plugin_file, $scope, $where);
        return is_string($reason) && $reason !== '' ? $reason : null;
    }

    /**
     * Admin screens that list, edit or show content: post and term editors and lists, media, menus, widgets,
     * the Customizer and the site editor. A screen named like a registered post type counts too.
     */
    public static function is_content_screen(string $screen): bool {
        $screen = strtolower($screen);
        if ($screen === '') {
            return true;
        }
        if (in_array($screen, ['post', 'page', 'upload', 'media', 'attachment', 'nav-menus', 'widgets', 'customize', 'site-editor', 'term', 'export', 'import'], true)
            || strpos($screen, 'edit') === 0) {
            return true;
        }
        return function_exists('post_type_exists') && post_type_exists($screen);
    }

    /**
     * Add-on of a page builder by folder slug (the builders themselves are never suggested).
     */
    private static function is_builder_addon(string $slug): bool {
        foreach (['elementor', 'bricks', 'oxygen', 'beaver', 'divi', 'wpbakery', 'js_composer', 'breakdance', 'brizy'] as $builder) {
            if (strpos($slug, $builder) !== false) {
                return true;
            }
        }
        return strpos($slug, 'bb-') === 0;
    }

    /**
     * A suggestion with its raw score, the score capped by the samples and risk behind it, the sample count and
     * the risk note.
     */
    private static function scored(array $suggestion, float $raw, int $samples, ?string $risk): array {
        $suggestion['raw_confidence'] = round($raw, 2);
        $suggestion['confidence'] = round(self::cap_confidence($raw, $samples, $risk !== null), 2);
        $suggestion['samples'] = $samples;
        $suggestion['warning'] = $risk ?? '';
        return $suggestion;
    }

    /**
     * Whether suggestions may target this admin screen: only a screen with its own fixed
     * definition, never a dynamic group (plugin pages, custom post types) or a load-all screen.
     */
    public static function is_screen_suggestible(string $screen): bool {
        if (!class_exists('SAPM_Core')) {
            return true;
        }
        $core = SAPM_Core::init();
        $def_id = $core->match_screen_definition($screen);
        if ($def_id === null) {
            return false; // Admin screens cannot show or change a rule stored for it
        }
        $defs = $core->get_screen_definitions();
        $def = $defs[$def_id] ?? [];
        return empty($def['dynamic']) && empty($def['always_all']);
    }

    /**
     * Get full table name with prefix
     */
    public static function get_table_name(): string {
        global $wpdb;
        return $wpdb->prefix . self::$table_name;
    }

    /**
     * Get table identifier sanitized for raw SQL identifier contexts.
     */
    private static function get_safe_table_identifier(): string {
        $table_name = self::get_table_name();
        $safe_table_name = preg_replace('/[^A-Za-z0-9_]/', '', (string) $table_name);

        if (!is_string($safe_table_name) || $safe_table_name === '') {
            return self::$table_name;
        }

        return $safe_table_name;
    }

    /**
     * Create database tables on plugin activation
     */
    public static function create_tables(): void {
        global $wpdb;
        
        $table_name = self::get_table_name();
        $charset_collate = $wpdb->get_charset_collate();

        // dbDelta() requires plain "CREATE TABLE" (no IF NOT EXISTS) and two spaces
        // after PRIMARY KEY, otherwise it can never diff/upgrade an existing table.
        $sql = "CREATE TABLE {$table_name} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            request_type VARCHAR(20) NOT NULL,
            trigger_name VARCHAR(255) NOT NULL,
            plugin_file VARCHAR(255) NOT NULL,
            avg_ms DECIMAL(10,2) NOT NULL DEFAULT 0,
            avg_queries DECIMAL(10,2) NOT NULL DEFAULT 0,
            sample_count INT UNSIGNED NOT NULL DEFAULT 0,
            total_ms_sum DECIMAL(12,2) NOT NULL DEFAULT 0,
            total_queries_sum INT UNSIGNED NOT NULL DEFAULT 0,
            first_sample DATETIME NOT NULL,
            last_sample DATETIME NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            UNIQUE KEY idx_trigger_plugin (request_type, trigger_name, plugin_file),
            KEY idx_last_sample (last_sample)
        ) {$charset_collate};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);

        // Store the logic fix switches before the DB version: sapm_db_version marks an existing
        // install, so a first table creation without the activation hook (silent activation, a new
        // subsite whose first sample creates the table) would otherwise turn the fixes off.
        if (!class_exists('SAPM_Logic_Fixes', false) && is_readable(__DIR__ . '/class-sapm-logic-fixes.php')) {
            require_once __DIR__ . '/class-sapm-logic-fixes.php';
        }
        if (class_exists('SAPM_Logic_Fixes', false) && method_exists('SAPM_Logic_Fixes', 'persist_defaults')) {
            SAPM_Logic_Fixes::persist_defaults();
        }
        self::persist_protected_defaults();

        // Store DB version
        update_option('sapm_db_version', '1.0.0', false);
        
        // Reset cache since table now definitely exists
        self::$tables_exist_cache = true;
    }

    /**
     * Indexes of 1.x no query uses (idx_request_type is a prefix of the unique key): every sample updated them.
     * dbDelta() never drops an index, so an update removes them here.
     */
    public static function drop_unused_indexes(): void {
        global $wpdb;
        if (!self::tables_exist()) {
            return;
        }
        $table = self::get_safe_table_identifier();
        $names = $wpdb->get_col("SHOW INDEX FROM `{$table}`", 2); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from the prefix.
        foreach (array_intersect(['idx_request_type', 'idx_trigger_name', 'idx_plugin_file'], array_unique((array) $names)) as $index) {
            $wpdb->query("ALTER TABLE `{$table}` DROP INDEX `{$index}`"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed names.
        }
    }

    /**
     * Drop tables on plugin uninstall
     */
    public static function drop_tables(): void {
        global $wpdb;
        $table_name = self::get_safe_table_identifier();
        $wpdb->query("DROP TABLE IF EXISTS `{$table_name}`");
        delete_option('sapm_db_version');
        self::reset_cache();
    }

    /**
     * Check if tables exist (cached per-request)
     * 
     * @param bool $force_check Force fresh check, bypassing cache
     */
    public static function tables_exist(bool $force_check = false): bool {
        // Return cached result if available (saves 11+ DB queries per request)
        if (!$force_check && self::$tables_exist_cache !== null) {
            return self::$tables_exist_cache;
        }

        global $wpdb;
        $table_name = self::get_table_name();
        $table_like = $wpdb->esc_like($table_name);
        $result = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table_like));
        self::$tables_exist_cache = ($result === $table_name);
        
        return self::$tables_exist_cache;
    }

    /**
     * Reset caches (useful for testing or after table operations)
     */
    public static function reset_cache(): void {
        self::$tables_exist_cache = null;
        self::$cleanup_checked = [];
    }

    /**
     * Store or update a sampling record
     * 
     * @param array $sample Single plugin sample with keys:
     *   - request_type: string (ajax, rest, cron, cli, admin)
     *   - trigger_name: string (e.g., "ajax:heartbeat")
     *   - plugin_file: string (plugin basename)
     *   - load_time_ms: float (milliseconds)
     *   - query_count: int
     */
    public static function store_sample(array $sample): bool {
        return self::store_samples([$sample]);
    }

    /**
     * Store several samples with one INSERT ... ON DUPLICATE KEY UPDATE on the unique key
     * (request_type, trigger_name, plugin_file). The database adds the sample to the row atomically, so
     * concurrent requests no longer lose counts (the old SELECT then UPDATE did), and a sampled request
     * with N plugins writes once instead of 2N times. Past MAX_SAMPLES_PER_TRIGGER the sums are scaled down,
     * so old samples weigh less, as before. Assignments run left to right: the sums use the old count.
     *
     * @param array[] $samples Samples as for store_sample().
     */
    public static function store_samples(array $samples): bool {
        global $wpdb;

        if (!$samples) {
            return true;
        }
        if (!self::tables_exist()) {
            // Schema changes only from trusted contexts, never from a visitor request.
            $trusted = (function_exists('wp_doing_cron') && wp_doing_cron())
                || (defined('WP_CLI') && WP_CLI)
                || (function_exists('current_user_can') && current_user_can('manage_options'));
            if (!$trusted) {
                return false;
            }
            self::create_tables();
        }

        $table_name = self::get_table_name();
        $now = current_time('mysql');
        $rows = [];
        $args = [];
        foreach ($samples as $sample) {
            $request_type = sanitize_key($sample['request_type'] ?? 'unknown');
            $ms = floatval($sample['load_time_ms'] ?? 0);
            $queries = intval($sample['query_count'] ?? 0);
            self::maybe_cleanup_old_triggers($request_type);
            $rows[] = '(%s, %s, %s, 1, %f, %d, %f, %d, %s, %s)';
            array_push($args, $request_type, sanitize_text_field($sample['trigger_name'] ?? 'unknown'), sanitize_text_field($sample['plugin_file'] ?? 'unknown'), $ms, $queries, $ms, $queries, $now, $now);
        }
        $max = (int) self::MAX_SAMPLES_PER_TRIGGER;
        $sql = "INSERT INTO `{$table_name}` (request_type, trigger_name, plugin_file, sample_count, total_ms_sum, total_queries_sum, avg_ms, avg_queries, first_sample, last_sample) VALUES "
            . implode(', ', $rows)
            // The averages come first and read only the old columns, so the result does not depend on whether the
            // server assigns in order (MySQL) or simultaneously (MariaDB SIMULTANEOUS_ASSIGNMENT).
            . " ON DUPLICATE KEY UPDATE"
            . " avg_ms = ROUND((total_ms_sum + VALUES(total_ms_sum)) * LEAST(1, {$max} / (sample_count + 1)) / LEAST(sample_count + 1, {$max}), 2),"
            . " avg_queries = ROUND(ROUND((total_queries_sum + VALUES(total_queries_sum)) * LEAST(1, {$max} / (sample_count + 1))) / LEAST(sample_count + 1, {$max}), 2),"
            . " total_ms_sum = (total_ms_sum + VALUES(total_ms_sum)) * LEAST(1, {$max} / (sample_count + 1)),"
            . " total_queries_sum = ROUND((total_queries_sum + VALUES(total_queries_sum)) * LEAST(1, {$max} / (sample_count + 1))),"
            . " sample_count = LEAST(sample_count + 1, {$max}),"
            . ' last_sample = VALUES(last_sample)';
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from the prefix, placeholders for every value.
        return $wpdb->query($wpdb->prepare($sql, $args)) !== false;
    }

    /**
     * Remove old triggers when limit is reached (cached per request_type per request)
     * 
     * This check only needs to run once per request_type per HTTP request,
     * not for every plugin sample stored.
     */
    private static function maybe_cleanup_old_triggers(string $request_type): void {
        // Skip if already checked for this request_type in this request
        if (isset(self::$cleanup_checked[$request_type])) {
            return;
        }
        self::$cleanup_checked[$request_type] = true;

        global $wpdb;
        $table_name = self::get_table_name();

        // Count distinct triggers for this request type
        $trigger_count = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(DISTINCT trigger_name) FROM `{$table_name}` WHERE request_type = %s",
            $request_type
        ));

        if ($trigger_count >= self::MAX_TRIGGERS_PER_TYPE) {
            // Find oldest trigger
            $oldest_trigger = $wpdb->get_var($wpdb->prepare(
                "SELECT trigger_name FROM `{$table_name}` 
                 WHERE request_type = %s 
                 GROUP BY trigger_name 
                 ORDER BY MAX(last_sample) ASC 
                 LIMIT 1",
                $request_type
            ));

            if ($oldest_trigger) {
                $wpdb->delete(
                    $table_name,
                    ['request_type' => $request_type, 'trigger_name' => $oldest_trigger],
                    ['%s', '%s']
                );
            }
        }
    }

    /**
     * Get all sampling data grouped by request type and trigger
     */
    public static function get_sampling_data(?string $request_type = null): array {
        global $wpdb;
        
        if (!self::tables_exist()) {
            return [];
        }

        $table_name = self::get_table_name();
        
        $where = '';
        $params = [];
        
        if ($request_type !== null) {
            $where = 'WHERE request_type = %s';
            $params[] = $request_type;
        }

        $query = "SELECT * FROM `{$table_name}` {$where} ORDER BY request_type, trigger_name, avg_ms DESC";

        if (!empty($params)) {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $query was just returned by $wpdb->prepare()
            $query = $wpdb->prepare($query, ...$params);
        }

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- $query is already prepared or contains only literal SQL with sanitized table identifier
        $rows = $wpdb->get_results($query, ARRAY_A);
        
        if (empty($rows)) {
            return [];
        }

        // Group data
        $grouped = [];
        foreach ($rows as $row) {
            $rt = $row['request_type'];
            $trigger = $row['trigger_name'];
            
            if (!isset($grouped[$rt])) {
                $grouped[$rt] = [];
            }
            
            if (!isset($grouped[$rt][$trigger])) {
                $grouped[$rt][$trigger] = [
                    'trigger' => $trigger,
                    'first_sample' => $row['first_sample'],
                    'last_sample' => $row['last_sample'],
                    'plugins' => [],
                ];
            }

            // Update first/last sample times
            if ($row['first_sample'] < $grouped[$rt][$trigger]['first_sample']) {
                $grouped[$rt][$trigger]['first_sample'] = $row['first_sample'];
            }
            if ($row['last_sample'] > $grouped[$rt][$trigger]['last_sample']) {
                $grouped[$rt][$trigger]['last_sample'] = $row['last_sample'];
            }

            $grouped[$rt][$trigger]['plugins'][] = [
                'plugin' => $row['plugin_file'],
                'avg_ms' => floatval($row['avg_ms']),
                'avg_queries' => floatval($row['avg_queries']),
                'samples' => intval($row['sample_count']),
            ];
        }

        // Calculate totals per trigger
        foreach ($grouped as $rt => &$triggers) {
            foreach ($triggers as $trigger => &$data) {
                $total_ms = array_sum(array_column($data['plugins'], 'avg_ms'));
                $total_queries = array_sum(array_column($data['plugins'], 'avg_queries'));
                $max_samples = max(array_column($data['plugins'], 'samples'));
                
                $data['avg_total_ms'] = round($total_ms, 2);
                $data['avg_total_queries'] = round($total_queries, 1);
                $data['samples'] = $max_samples;
                
                // Sort plugins by avg_ms descending
                usort($data['plugins'], fn($a, $b) => $b['avg_ms'] <=> $a['avg_ms']);
            }
            
            // Sort triggers by last_sample descending
            uasort($triggers, fn($a, $b) => strtotime($b['last_sample']) <=> strtotime($a['last_sample']));
        }

        return $grouped;
    }

    /**
     * Get formatted data for UI display
     */
    public static function get_sampling_data_formatted(?string $request_type = null): array {
        return self::get_sampling_data($request_type);
    }

    /**
     * Clear sampling data
     */
    public static function clear_sampling_data(?string $request_type = null): bool {
        global $wpdb;
        
        if (!self::tables_exist()) {
            return true;
        }

        $table_name = self::get_table_name();

        if ($request_type === null) {
            return $wpdb->query("TRUNCATE TABLE `{$table_name}`") !== false;
        }

        return $wpdb->delete($table_name, ['request_type' => $request_type], ['%s']) !== false;
    }

    /**
     * Cleanup old data based on retention policy
     */
    public static function cleanup_old_data(): int {
        global $wpdb;
        
        if (!self::tables_exist()) {
            return 0;
        }

        $table_name = self::get_table_name();
        // last_sample is stored in site time (current_time('mysql')), so the cutoff is site time too.
        $cutoff_date = gmdate('Y-m-d H:i:s', (int) current_time('timestamp') - self::RETENTION_DAYS * 86400);

        $deleted = $wpdb->query($wpdb->prepare(
            "DELETE FROM `{$table_name}` WHERE last_sample < %s",
            $cutoff_date
        ));

        return $deleted !== false ? $deleted : 0;
    }

    /**
     * Get statistics about stored data
     */
    public static function get_stats(): array {
        global $wpdb;
        
        if (!self::tables_exist()) {
            return [
                'total_records' => 0,
                'request_types' => [],
                'oldest_sample' => null,
                'newest_sample' => null,
                'table_size_kb' => 0,
            ];
        }

        $table_name = self::get_table_name();

        // Total records
        $total = $wpdb->get_var("SELECT COUNT(*) FROM `{$table_name}`");

        // Per request type
        $by_type = $wpdb->get_results(
            "SELECT request_type, 
                    COUNT(DISTINCT trigger_name) as triggers, 
                    COUNT(*) as records,
                    SUM(sample_count) as total_samples
             FROM `{$table_name}` 
             GROUP BY request_type",
            ARRAY_A
        );

        $request_types = [];
        foreach ($by_type as $row) {
            $request_types[$row['request_type']] = [
                'triggers' => intval($row['triggers']),
                'records' => intval($row['records']),
                'total_samples' => intval($row['total_samples']),
            ];
        }

        // Date range
        $oldest = $wpdb->get_var("SELECT MIN(first_sample) FROM `{$table_name}`");
        $newest = $wpdb->get_var("SELECT MAX(last_sample) FROM `{$table_name}`");

        // Table size
        $size_result = $wpdb->get_row($wpdb->prepare(
            "SELECT ROUND((DATA_LENGTH + INDEX_LENGTH) / 1024, 2) AS size_kb 
             FROM information_schema.TABLES 
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s",
            $table_name
        ));
        $table_size = $size_result ? floatval($size_result->size_kb) : 0;

        return [
            'total_records' => intval($total),
            'request_types' => $request_types,
            'oldest_sample' => $oldest,
            'newest_sample' => $newest,
            'table_size_kb' => $table_size,
            'retention_days' => self::RETENTION_DAYS,
        ];
    }

    /**
     * Sampled requests per request type (not plugin rows): the sum over its triggers of the largest sample count
     * of each trigger, as every sampled request stores one row per loaded plugin. A trigger is dropped
     * RETENTION_DAYS days after its last sample.
     *
     * @return array<string,int> request type => requests
     */
    public static function get_request_counts(): array {
        global $wpdb;

        if (!self::tables_exist()) {
            return [];
        }

        $table_name = self::get_table_name();
        $rows = $wpdb->get_results(
            "SELECT request_type, trigger_name, MAX(sample_count) AS requests
             FROM `{$table_name}`
             GROUP BY request_type, trigger_name",
            ARRAY_A
        );

        $out = [];
        foreach ((array) $rows as $row) {
            $type = (string) ($row['request_type'] ?? '');
            if ($type === '') {
                continue;
            }
            $out[$type] = ($out[$type] ?? 0) + (int) ($row['requests'] ?? 0);
        }
        return $out;
    }

    /**
     * Get plugin usage summary across all triggers
     */
    public static function get_plugin_usage_summary(): array {
        global $wpdb;
        
        if (!self::tables_exist()) {
            return [];
        }

        $table_name = self::get_table_name();

        $results = $wpdb->get_results(
            "SELECT plugin_file,
                    request_type,
                    COUNT(DISTINCT trigger_name) as trigger_count,
                    SUM(sample_count) as total_samples,
                    AVG(avg_ms) as overall_avg_ms,
                    AVG(avg_queries) as overall_avg_queries
             FROM `{$table_name}`
             GROUP BY plugin_file, request_type
             ORDER BY overall_avg_ms DESC",
            ARRAY_A
        );

        $summary = [];
        foreach ($results as $row) {
            $plugin = $row['plugin_file'];
            if (!isset($summary[$plugin])) {
                $summary[$plugin] = [
                    'plugin' => $plugin,
                    'request_types' => [],
                    'total_trigger_count' => 0,
                    'total_samples' => 0,
                    'overall_avg_ms' => 0,
                    'overall_avg_queries' => 0,
                ];
            }

            $summary[$plugin]['request_types'][$row['request_type']] = [
                'triggers' => intval($row['trigger_count']),
                'samples' => intval($row['total_samples']),
                'avg_ms' => round(floatval($row['overall_avg_ms']), 2),
                'avg_queries' => round(floatval($row['overall_avg_queries']), 2),
            ];
            
            $summary[$plugin]['total_trigger_count'] += intval($row['trigger_count']);
            $summary[$plugin]['total_samples'] += intval($row['total_samples']);
        }

        // Calculate overall averages
        foreach ($summary as &$plugin_data) {
            $total_ms = 0;
            $total_queries = 0;
            $count = 0;
            foreach ($plugin_data['request_types'] as $rt_data) {
                $total_ms += $rt_data['avg_ms'];
                $total_queries += $rt_data['avg_queries'];
                $count++;
            }
            if ($count > 0) {
                $plugin_data['overall_avg_ms'] = round($total_ms / $count, 2);
                $plugin_data['overall_avg_queries'] = round($total_queries / $count, 2);
            }
        }

        // Sort by overall_avg_ms descending
        uasort($summary, fn($a, $b) => $b['overall_avg_ms'] <=> $a['overall_avg_ms']);

        return array_values($summary);
    }

    /**
     * Get summary of sampling data for a specific request type, grouped by trigger.
     * 
     * @param string $request_type Request type (e.g., 'frontend', 'ajax', 'rest')
     * @return array [trigger_name => ['plugins' => [plugin => ['avg_load_ms' => float, 'avg_queries' => float, 'samples' => int]]]]
     */
    public static function get_request_type_summary(string $request_type): array {
        global $wpdb;

        if (!self::tables_exist()) {
            return [];
        }

        $table_name = self::get_table_name();

        $results = $wpdb->get_results($wpdb->prepare(
            "SELECT trigger_name, plugin_file, sample_count, avg_ms, avg_queries
             FROM `{$table_name}`
             WHERE request_type = %s
             ORDER BY trigger_name, avg_ms DESC",
            $request_type
        ), ARRAY_A);

        $summary = [];
        foreach ($results as $row) {
            $trigger = $row['trigger_name'];
            if (!isset($summary[$trigger])) {
                $summary[$trigger] = ['plugins' => []];
            }
            $summary[$trigger]['plugins'][$row['plugin_file']] = [
                'avg_load_ms' => round(floatval($row['avg_ms']), 2),
                'avg_queries' => round(floatval($row['avg_queries']), 2),
                'samples' => intval($row['sample_count']),
            ];
        }

        return $summary;
    }

    /**
     * Get auto-generated rules based on sampling data
     */
    public static function generate_auto_rules(float $confidence_threshold = 0.7): array {
        global $wpdb;
        
        if (!self::tables_exist()) {
            return [];
        }

        $table_name = self::get_table_name();
        $min_samples = 1; // Minimum samples for confidence (lowered from 5 to allow early suggestions)

        // Get plugins that are rarely used per trigger (exclude admin - handled separately)
        $results = $wpdb->get_results($wpdb->prepare(
            "SELECT 
                request_type,
                trigger_name,
                plugin_file,
                sample_count,
                avg_ms,
                avg_queries,
                first_sample,
                last_sample
             FROM `{$table_name}` t1
             WHERE sample_count >= %d
             AND request_type IN ('ajax', 'rest', 'cron', 'cli')
             ORDER BY request_type, trigger_name, avg_ms DESC",
            $min_samples
        ), ARRAY_A);

        $auto_rules = [
            'ajax' => ['suggested_blocks' => [], 'suggested_whitelist' => []],
            'rest' => ['suggested_blocks' => [], 'suggested_whitelist' => []],
            'cron' => ['suggested_blocks' => [], 'suggested_whitelist' => []],
            'cli' => ['suggested_blocks' => [], 'suggested_whitelist' => []],
        ];

        // Analyze patterns
        $plugin_trigger_map = [];
        $trigger_last = [];
        foreach ($results as $row) {
            $rt = $row['request_type'];
            $plugin = $row['plugin_file'];
            $trigger = $row['trigger_name'];
            $avg_ms = floatval($row['avg_ms']);
            $samples = intval($row['sample_count']);
            $first_sample = (string) ($row['first_sample'] ?? '');
            $trigger_last[$rt][$trigger] = max($trigger_last[$rt][$trigger] ?? '', (string) ($row['last_sample'] ?? ''));

            if (!isset($plugin_trigger_map[$rt][$plugin])) {
                $plugin_trigger_map[$rt][$plugin] = [
                    'triggers' => [],
                    'total_avg_ms' => 0,
                    'count' => 0,
                    'first_sample' => $first_sample,
                ];
            }
            $plugin_trigger_map[$rt][$plugin]['first_sample'] = min($plugin_trigger_map[$rt][$plugin]['first_sample'], $first_sample);

            $plugin_trigger_map[$rt][$plugin]['triggers'][$trigger] = [
                'avg_ms' => $avg_ms,
                'samples' => $samples,
            ];
            $plugin_trigger_map[$rt][$plugin]['total_avg_ms'] += $avg_ms;
            $plugin_trigger_map[$rt][$plugin]['count']++;
        }

        // Generate suggestions
        $conditional = self::plugins_with_conditions();
        foreach ($plugin_trigger_map as $rt => $plugins) {
            $hidden = $conditional + self::plugins_hidden_on_type((string) $rt, array_keys($plugins));
            // Calculate average load time across all plugins for this request type
            $all_avg_ms = array_map(fn($p) => $p['count'] > 0 ? $p['total_avg_ms'] / $p['count'] : 0, $plugins);
            $global_avg_ms = count($all_avg_ms) > 0 ? array_sum($all_avg_ms) / count($all_avg_ms) : 0;
            
            foreach ($plugins as $plugin => $data) {
                $avg_ms = $data['count'] > 0 ? $data['total_avg_ms'] / $data['count'] : 0;
                $trigger_count = count($data['triggers']);
                // Sampled requests that loaded the plugin: the others were measured without it.
                $plugin_samples = (int) array_sum(array_column($data['triggers'], 'samples'));

                // A trigger not sampled since the plugin loads there, or a plugin that a rule or a condition hides, says
                // nothing about where the plugin is needed.
                $since = max($data['first_sample'], ALTOS_Presence::since((string) $plugin));
                $absent = isset($hidden[$plugin]) ? [] : array_filter(
                    array_diff_key($trigger_last[$rt], $data['triggers']),
                    static function (string $last) use ($since): bool {
                        return $last >= $since;
                    }
                );
                $presence_ratio = $trigger_count / ($trigger_count + count($absent));
                
                if (self::get_block_exclusion_reason($plugin, 'request_type', $rt) !== null) {
                    continue;
                }

                $safe_check = self::is_plugin_safe_to_block($plugin, $rt);
                $risk = self::content_type_risk((string) $plugin, 'request_type', $rt);

                // If plugin is known to be safe to block, suggest with high confidence
                if ($safe_check['safe'] === true) {
                    // Only add if not already suggested and has meaningful load time
                    if ($avg_ms >= 1 && !in_array($plugin, array_column($auto_rules[$rt]['suggested_blocks'], 'plugin'), true)) {
                        $suggestion = [
                            'plugin' => $plugin,
                            'confidence' => 0.90, // High confidence for known patterns
                            'reason' => $safe_check['reason'] ?? sprintf(
                                /* translators: 1: request type (e.g., AJAX), 2: estimated savings in milliseconds */
                                __('Plugin can be safely blocked for %1$s requests (savings: %2$.1fms)', 'altos'),
                                strtoupper($rt),
                                $avg_ms
                            ),
                            'savings_ms' => round($avg_ms, 2),
                            'source' => 'contextual', // Mark as contextually determined
                        ];
                        // Known patterns still need samples: High only with MIN_SAMPLES_HIGH requests of the type.
                        $suggestion = self::scored($suggestion, (float) $suggestion['confidence'], $plugin_samples, $risk);
                        if ($suggestion['confidence'] >= $confidence_threshold) {
                            $auto_rules[$rt]['suggested_blocks'][] = $suggestion;
                        }
                    }
                    continue; // Skip further analysis for this plugin
                }
                
                // If plugin is known to be required, skip blocking suggestions
                if ($safe_check['safe'] === false) {
                    // Don't add to whitelist automatically - let sampling decide
                    continue;
                }
                
                // === Sampling-based analysis for unknown plugins ===
                
                // Strategy 1: Plugin with high load time but low presence = good candidate for blocking
                // UPDATED: Relaxed thresholds - avg_ms > 5ms and presence_ratio < 0.5 (50%)
                if ($avg_ms > 5 && $presence_ratio < 0.5) {
                    $confidence = min(0.95, (1 - $presence_ratio) * ($avg_ms / 30));
                    $suggestion = self::scored([
                        'plugin' => $plugin,
                        'confidence' => round($confidence, 2),
                        'reason' => sprintf(
                            /* translators: 1: average load time in ms, 2: presence ratio percentage, 3: request type */
                            __('Plugin has %1$.1fms average load time, but appears in only %2$d%% of %3$s triggers', 'altos'),
                            $avg_ms,
                            round($presence_ratio * 100),
                            $rt
                        ),
                        'savings_ms' => round($avg_ms, 2),
                        'source' => 'sampling',
                    ], $confidence, $plugin_samples, $risk);
                    if ($suggestion['confidence'] >= $confidence_threshold) {
                        $auto_rules[$rt]['suggested_blocks'][] = $suggestion;
                    }
                }
                
                // Strategy 2: Heavy plugin (high avg_ms) - good optimization candidate
                // Plugin is 1.5x heavier than average = optimization candidate (relaxed from 2x)
                $is_heavy = $avg_ms > 8 && ($global_avg_ms > 0 && $avg_ms > $global_avg_ms * 1.5);
                if ($is_heavy && !in_array($plugin, array_column($auto_rules[$rt]['suggested_blocks'], 'plugin'), true)) {
                    // Calculate confidence based on how much heavier than average. Weight alone does not show
                    // that the request type does not need the plugin, so this is never High (CAP_MEDIUM).
                    $weight_factor = $global_avg_ms > 0 ? $avg_ms / $global_avg_ms : 1;
                    $confidence = min(self::CAP_MEDIUM, 0.5 + ($weight_factor - 1.5) * 0.15);

                    $suggestion = self::scored([
                        'plugin' => $plugin,
                        'confidence' => round($confidence, 2),
                        'reason' => sprintf(
                            /* translators: 1: plugin avg load time in ms, 2: multiplier vs. global average, 3: global average load time in ms */
                            __('Plugin has %1$.1fms average load time (%2$.1f× more than average %3$.1fms) - optimization candidate', 'altos'),
                            $avg_ms,
                            round($weight_factor, 1),
                            round($global_avg_ms, 1)
                        ),
                        'savings_ms' => round($avg_ms, 2),
                        'source' => 'sampling',
                    ], $confidence, $plugin_samples, $risk);
                    if ($suggestion['confidence'] >= $confidence_threshold) {
                        $auto_rules[$rt]['suggested_blocks'][] = $suggestion;
                    }
                }

                // No whitelist suggestions: a whitelist drops every unlisted plugin, so it is
                // only ever set by hand (suggested_whitelist stays empty for the UI).
            }

            // Sort by confidence
            usort($auto_rules[$rt]['suggested_blocks'], fn($a, $b) => $b['confidence'] <=> $a['confidence']);
            usort($auto_rules[$rt]['suggested_whitelist'], fn($a, $b) => $b['confidence'] <=> $a['confidence']);
        }

        // Generate admin screen suggestions (per-screen blocking)
        $admin_suggestions = self::generate_admin_screen_suggestions($confidence_threshold);
        if (!empty($admin_suggestions)) {
            $auto_rules['admin_screens'] = $admin_suggestions;
        }

        return $auto_rules;
    }

    /**
     * Generate per-screen plugin blocking suggestions based on admin sampling data
     * 
     * @param float $confidence_threshold Minimum confidence for suggestions
     * @return array Screen-based suggestions
     */
    public static function generate_admin_screen_suggestions(float $confidence_threshold = 0.5): array {
        global $wpdb;
        
        if (!self::tables_exist()) {
            return [];
        }

        $table_name = self::get_table_name();
        
        // Get admin screen data
        $screen_prefix = $wpdb->esc_like('screen:') . '%';
        $results = $wpdb->get_results($wpdb->prepare(
            "SELECT
                trigger_name,
                plugin_file,
                sample_count,
                avg_ms,
                avg_queries,
                first_sample,
                last_sample
             FROM `{$table_name}`
             WHERE request_type = 'admin'
             AND trigger_name LIKE %s
             AND sample_count >= %d
             ORDER BY trigger_name, avg_ms DESC",
            $screen_prefix,
            1
        ), ARRAY_A);

        if (empty($results)) {
            return [];
        }

        // Group by screen
        $screens = [];
        $all_plugins = [];
        
        foreach ($results as $row) {
            $screen = str_replace('screen:', '', $row['trigger_name']);
            $plugin = $row['plugin_file'];
            $avg_ms = floatval($row['avg_ms']);
            $samples = intval($row['sample_count']);
            
            if (!isset($screens[$screen])) {
                $screens[$screen] = [
                    'plugins' => [],
                    'total_ms' => 0,
                    'samples' => 0,
                    'last_sample' => '',
                ];
            }
            
            $screens[$screen]['plugins'][$plugin] = [
                'avg_ms' => $avg_ms,
                'avg_queries' => floatval($row['avg_queries']),
                'samples' => $samples,
            ];
            $screens[$screen]['total_ms'] += $avg_ms;
            $screens[$screen]['samples'] = max($screens[$screen]['samples'], $samples);
            $screens[$screen]['last_sample'] = max($screens[$screen]['last_sample'], (string) ($row['last_sample'] ?? ''));
            
            // Track global plugin usage
            $first_sample = (string) ($row['first_sample'] ?? '');
            if (!isset($all_plugins[$plugin])) {
                $all_plugins[$plugin] = ['screens' => [], 'total_ms' => 0, 'count' => 0, 'first_sample' => $first_sample];
            }
            $all_plugins[$plugin]['first_sample'] = min($all_plugins[$plugin]['first_sample'], $first_sample);
            $all_plugins[$plugin]['screens'][] = $screen;
            $all_plugins[$plugin]['total_ms'] += $avg_ms;
            $all_plugins[$plugin]['count']++;
        }

        // A screen where a rule or a condition hides the plugin, or that was not sampled since the plugin loads there,
        // says nothing about where the plugin is needed: every Block would raise the confidence on the other screens.
        $unknown_screens = array_fill_keys(array_keys($all_plugins), 0);
        foreach ($all_plugins as $plugin => $usage) {
            $all_plugins[$plugin]['since'] = max($usage['first_sample'], ALTOS_Presence::since((string) $plugin));
        }
        $conditional = self::plugins_with_conditions();
        foreach ($screens as $screen => $data) {
            $hidden = $conditional + self::plugins_hidden_by_rules((string) $screen, array_keys($all_plugins));
            foreach (array_diff_key($all_plugins, $data['plugins']) as $plugin => $usage) {
                if (isset($hidden[$plugin]) || $data['last_sample'] < $usage['since']) {
                    $unknown_screens[$plugin]++;
                }
            }
        }

        $total_screens = count($screens);
        $suggestions = [];
        
        // Analyze each screen for optimization opportunities
        foreach ($screens as $screen => $data) {
            if (!self::is_screen_suggestible((string) $screen)) {
                continue;
            }

            $screen_suggestions = [
                'screen' => $screen,
                'screen_label' => self::get_screen_label($screen),
                'total_load_ms' => round($data['total_ms'], 2),
                'samples' => $data['samples'],
                'suggested_blocks' => [],
                'suggested_defer' => [],
            ];
            
            // Calculate screen average
            $plugin_count = count($data['plugins']);
            $screen_avg_ms = $plugin_count > 0 ? $data['total_ms'] / $plugin_count : 0;
            
            foreach ($data['plugins'] as $plugin => $plugin_data) {
                $avg_ms = $plugin_data['avg_ms'];
                if (self::get_block_exclusion_reason((string) $plugin, 'screen', (string) $screen) !== null) {
                    continue;
                }
                $plugin_samples = (int) $plugin_data['samples'];
                $risk = self::content_type_risk((string) $plugin, 'screen', (string) $screen);
                $plugin_screen_count = count($all_plugins[$plugin]['screens'] ?? []);
                $known_screens = $total_screens - $unknown_screens[$plugin];
                $presence_ratio = $known_screens > 0 ? $plugin_screen_count / $known_screens : 1;
                
                // Strategy 1: Heavy plugin not needed on this screen
                // Plugin has high load time but appears on few screens = candidate for selective blocking
                // UPDATED: Relaxed thresholds - avg_ms > 8ms and presence_ratio < 0.7 (70%)
                if ($avg_ms > 8 && $presence_ratio < 0.7) {
                    // Higher confidence if plugin is very heavy and rarely used
                    $confidence = min(0.90, 0.4 + ($avg_ms / 80) + (1 - $presence_ratio) * 0.4);

                    $suggestion = self::scored([
                        'plugin' => $plugin,
                        'confidence' => round($confidence, 2),
                        'reason' => sprintf(
                            /* translators: 1: plugin load time in ms, 2: percentage of the sampled screens where the plugin loads */
                            __('Plugin has %1$.1fms load on this screen and loads on only %2$d%% of the sampled screens where no rule hides it', 'altos'),
                            $avg_ms,
                            round($presence_ratio * 100)
                        ),
                        'savings_ms' => round($avg_ms, 2),
                        'action' => 'block',
                    ], $confidence, $plugin_samples, $risk);
                    if ($suggestion['confidence'] >= $confidence_threshold) {
                        $screen_suggestions['suggested_blocks'][] = $suggestion;
                    }
                }
                
                // Strategy 2: Heavy plugin that might benefit from defer
                // Plugin is heavy (>10ms) but used on most screens = defer candidate (relaxed from >20ms)
                if ($avg_ms > 10 && $presence_ratio > 0.5 && $avg_ms > $screen_avg_ms * 1.3
                    && (!method_exists('SAPM_Dependencies', 'is_defer_unsafe') || !SAPM_Dependencies::is_defer_unsafe($plugin))) {
                    $weight_factor = $screen_avg_ms > 0 ? $avg_ms / $screen_avg_ms : 1;
                    $confidence = min(0.85, 0.35 + ($weight_factor - 1.3) * 0.25);

                    $suggestion = self::scored([
                        'plugin' => $plugin,
                        'confidence' => round($confidence, 2),
                        'reason' => sprintf(
                            /* translators: 1: plugin load time in ms, 2: multiplier vs screen average */
                            __('Plugin has %1$.1fms load (%2$.1f× more than average) - consider deferring loading', 'altos'),
                            $avg_ms,
                            round($weight_factor, 1)
                        ),
                        // A deferred plugin still loads in the same request (plugins_loaded:999),
                        // so Defer changes the order, it saves no time.
                        'savings_ms' => 0.0,
                        'action' => 'defer',
                    ], $confidence, $plugin_samples, $risk);
                    if ($suggestion['confidence'] >= $confidence_threshold) {
                        $screen_suggestions['suggested_defer'][] = $suggestion;
                    }
                }
            }

            // Only include screens with suggestions
            if (!empty($screen_suggestions['suggested_blocks']) || !empty($screen_suggestions['suggested_defer'])) {
                // Sort by savings
                usort($screen_suggestions['suggested_blocks'], fn($a, $b) => $b['savings_ms'] <=> $a['savings_ms']);
                usort($screen_suggestions['suggested_defer'], fn($a, $b) => $b['savings_ms'] <=> $a['savings_ms']);
                $suggestions[] = $screen_suggestions;
            }
        }
        
        // Sort screens by total potential savings
        usort($suggestions, function($a, $b) {
            $savings_a = array_sum(array_column($a['suggested_blocks'], 'savings_ms'));
            $savings_b = array_sum(array_column($b['suggested_blocks'], 'savings_ms'));
            return $savings_b <=> $savings_a;
        });
        
        return $suggestions;
    }

    /**
     * Plugins with a condition that applies outside the website: they load only for some users or devices.
     *
     * @return array<string,true>
     */
    private static function plugins_with_conditions(): array {
        $out = [];
        foreach ((array) get_option('sapm_conditional_rules', []) as $rule) {
            if (is_array($rule) && !empty($rule['enabled']) && ($rule['scope'] ?? 'both') !== 'frontend') {
                $out[(string) ($rule['plugin'] ?? '')] = true;
            }
        }
        return $out;
    }

    /**
     * Plugins of the list that rules keep off an admin screen: Block, Defer (loads late, without a sample) or a
     * blocked parent plugin.
     *
     * @return array<string,true>
     */
    private static function plugins_hidden_by_rules(string $screen, array $plugins): array {
        $core = SAPM_Core::init();
        $definition = $core->match_screen_definition($screen);
        $hidden = [];
        $blocked = [];
        foreach ($plugins as $plugin) {
            $state = $core->get_effective_rule((string) $plugin, $screen, $definition)['state'];
            if ($state === 'disabled') {
                $blocked[] = (string) $plugin;
            }
            if ($state === 'disabled' || $state === 'defer') {
                $hidden[$plugin] = true;
            }
        }
        return $hidden + self::hidden_with($blocked);
    }

    /**
     * Plugins of the list that the rules of a request type hide: the blocked ones, or all of them while an allow list
     * decides (it differs by action).
     *
     * @return array<string,true>
     */
    private static function plugins_hidden_on_type(string $type, array $plugins): array {
        $rules = (array) (((array) get_option('sapm_request_type_rules', []))[$type] ?? []);
        $mode = $rules['_mode'] ?? 'passthrough';
        if ($mode === 'whitelist') {
            return array_fill_keys($plugins, true);
        }
        $blocked = $mode === 'blacklist' ? array_map('strval', (array) ($rules['disabled_plugins'] ?? [])) : [];
        return array_fill_keys($blocked, true) + self::hidden_with($blocked);
    }

    /** Add-ons blocked together with these plugins, none while the cascade is off. */
    private static function hidden_with(array $blocked): array {
        return $blocked && class_exists('SAPM_Dependencies')
            ? array_fill_keys(SAPM_Dependencies::init()->get_cascade_blocked($blocked), true)
            : [];
    }

    /**
     * Get human-readable screen label
     */
    public static function get_screen_label(string $screen_id): string {
        $labels = [
            'dashboard' => __('Dashboard', 'altos'),
            'edit-post' => __('Posts (List)', 'altos'),
            'post' => __('Post Editor', 'altos'),
            'edit-page' => __('Pages (List)', 'altos'),
            'page' => __('Page Editor', 'altos'),
            'upload' => __('Media', 'altos'),
            'edit-comments' => __('Comments', 'altos'),
            'themes' => __('Appearance - Themes', 'altos'),
            'customize' => __('Customizer', 'altos'),
            'widgets' => __('Widgets', 'altos'),
            'nav-menus' => __('Menu', 'altos'),
            'plugins' => __('Plugins', 'altos'),
            'users' => __('Users', 'altos'),
            'profile' => __('Profile', 'altos'),
            'tools' => __('Tools', 'altos'),
            'options-general' => __('Settings - General', 'altos'),
            'options-writing' => __('Settings - Writing', 'altos'),
            'options-reading' => __('Settings - Reading', 'altos'),
            'options-discussion' => __('Settings - Discussion', 'altos'),
            'options-media' => __('Settings - Media', 'altos'),
            'options-permalink' => __('Settings - Permalinks', 'altos'),
        ];
        
        // Check for custom post type screens
        if (strpos($screen_id, 'edit-') === 0) {
            $post_type = substr($screen_id, 5);
            if (!isset($labels[$screen_id])) {
                /* translators: %s: post type slug */
                return sprintf(__('List: %s', 'altos'), $post_type);
            }
        }
        
        return $labels[$screen_id] ?? $screen_id;
    }

    /**
     * Schedule cleanup cron
     */
    public static function schedule_cleanup(): void {
        if (!wp_next_scheduled('sapm_daily_cleanup')) {
            wp_schedule_event(time(), 'daily', 'sapm_daily_cleanup');
        }
    }

    /**
     * Unschedule cleanup cron
     */
    public static function unschedule_cleanup(): void {
        $timestamp = wp_next_scheduled('sapm_daily_cleanup');
        if ($timestamp) {
            wp_unschedule_event($timestamp, 'sapm_daily_cleanup');
        }
    }

    /**
     * Run scheduled cleanup
     */
    public static function run_scheduled_cleanup(): void {
        $deleted = self::cleanup_old_data();
        if ($deleted > 0 && defined('WP_DEBUG') && WP_DEBUG) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug-only, guarded by WP_DEBUG.
            error_log("[SAPM] Cleaned up {$deleted} old sampling records");
        }
    }
}
