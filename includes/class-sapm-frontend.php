<?php
/**
 * SAPM Frontend Optimizer
 * 
 * Manages selective plugin loading and asset optimization on the frontend.
 * Works in parallel with admin screen management but for public-facing pages.
 * 
 * Architecture:
 * - Layer 1: Plugin filtering per frontend context (homepage, single, archive, WC pages...)
 * - Layer 2: Asset manager (CSS/JS dequeue per context)
 * - Layer 3: Frontend performance sampling for auto-suggestions
 * 
 * Safety:
 * - Admin bypass (logged-in admins see full site by default)
 * - Safe mode URL parameter for emergency recovery
 * - WooCommerce critical pages protection
 * - Gradual rollout (passthrough default)
 * 
 * @package SmartAdminPluginManager
 * @since 1.3.0
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('SAPM_Logic_Fixes', false) && file_exists(__DIR__ . '/class-sapm-logic-fixes.php')) {
    require_once __DIR__ . '/class-sapm-logic-fixes.php';
}
if (!class_exists('SAPM_Asset_Guard', false) && file_exists(__DIR__ . '/class-sapm-asset-guard.php')) {
    require_once __DIR__ . '/class-sapm-asset-guard.php';
}

if (!class_exists('ALTOS_Signed_Access', false) && is_file(__DIR__ . '/class-altos-signed-access.php')) {
    require_once __DIR__ . '/class-altos-signed-access.php';
}
if (!class_exists('SAPM_URL_Map', false) && file_exists(__DIR__ . '/class-sapm-url-map.php')) {
    require_once __DIR__ . '/class-sapm-url-map.php';
}

class SAPM_Frontend {

    private static $instance = null;

    /** @var SAPM_Core Reference to core instance */
    private $core;

    /** @var array Frontend rules configuration */
    private $rules = [];

    /** @var array Asset rules (CSS/JS dequeue) */
    private $asset_rules = [];

    /** @var string Detected frontend context */
    private $current_context = '';

    /** @var bool Whether context was confirmed using WP conditionals (after 'wp' action) */
    private $context_confirmed = false;

    /** @var string|null Request URI the early (pre-"wp") context was detected for */
    private $early_uri = null;

    /** Page type => page of the WooCommerce settings. */
    private const WC_PAGE_CONTEXTS = ['wc_cart' => 'cart', 'wc_checkout' => 'checkout', 'wc_account' => 'myaccount', 'wc_shop' => 'shop'];

    /** @var array<string,string[]>|null WooCommerce page slugs, see wc_page_slugs() */
    private $wc_page_slugs = null;

    /** @var array Plugins disabled on this frontend request */
    private $disabled_plugins = [];

    /** @var array Assets dequeued on this frontend request */
    private $dequeued_assets = ['scripts' => [], 'styles' => []];

    /** @var array Source, dependencies and version of the assets dequeued on this request (for the asset audit) */
    private $dequeued_info = ['scripts' => [], 'styles' => []];

    /** @var array Assets a rule dequeues that stay on this request: handle => reason (protected or needed) */
    private $kept_assets = ['scripts' => [], 'styles' => []];

    /** @var array|null Defer and async plan of this request, with the queue size it was made for */
    private $script_attr_plan = null;

    /** Option with the time each page type was last audited (small, autoloaded; AUDIT P11). */
    public const ASSET_AUDIT_SEEN_OPTION = 'sapm_frontend_asset_audit_seen';

    /** Seconds between two audits of the same page type (filter altos_asset_audit_interval). */
    public const ASSET_AUDIT_INTERVAL = 600;

    /** Visits audit assets only until this time (autoloaded int): a day after an admin opened the Assets page. */
    public const ASSET_AUDIT_UNTIL_OPTION = 'altos_asset_audit_until';

    /** @var bool Whether safe mode is active */
    private $safe_mode = false;

    /** @var bool Rules of this request come from a preview of unsaved rules (SAPM_Core::preview_rules()). */
    private $preview = false;

    /** @var bool Whether admin bypass is active */
    private $admin_bypass = false;

    /** @var string Option key for frontend rules */
    private const RULES_OPTION_KEY = 'sapm_frontend_rules';

    /** @var string Option key for asset rules */
    private const ASSET_RULES_OPTION_KEY = 'sapm_frontend_asset_rules';

    /** @var string Option key for safe mode secret */
    private const SAFE_MODE_KEY_OPTION = 'sapm_frontend_safe_key';

    /** @var string Transient key prefix for one-time safe mode tokens */
    private const SAFE_MODE_TOKEN_PREFIX = 'sapm_frontend_safe_token_';

    /** @var int Safe mode activation token lifetime (seconds) */
    private const SAFE_MODE_TOKEN_TTL = 300;

    /** @var string Cookie name for active safe mode session */
    private const SAFE_MODE_COOKIE = 'sapm_safe_mode';

    /** @var string Option key for frontend settings */
    private const SETTINGS_OPTION_KEY = 'sapm_frontend_settings';

    /** @var string[] Supported frontend filtering modes */
    private const ALLOWED_FILTER_MODES = ['passthrough', 'blacklist', 'whitelist'];

    /** @var string Meta key for per-post/per-term overrides */
    public const OVERRIDE_META_KEY = '_sapm_frontend_overrides';

    /** @var string|null Override type for current request: 'post', 'term', or null */
    private $override_type = null;

    /** @var int|null Override object ID for current request */
    private $override_id = null;

    /** @var array|null Cached per-object overrides for current request */
    private $current_overrides = null;

    // ========================================
    // Frontend Context Definitions
    // ========================================

    /**
     * All available frontend contexts with detection logic.
     * Each context has: label, group, priority (higher = checked first),
     * WP conditional function, and optional sub-matcher.
     */
    private $context_definitions = [];

    /**
     * Whether translated labels were merged into $context_definitions (see apply_context_labels()).
     */
    private $context_labels_applied = false;

    /**
     * Logged-in cookie was present at MU-loader time (verified later at template_redirect).
     * Used to skip the first plugin-load pass for (probable) admins when admin bypass is on.
     */
    private $admin_bypass_hint = false;

    /** @var bool Page builder editor, customizer or preview request (always loads everything) */
    private $editor_request = false;

    /** @var bool|null Decision for this request; REQUEST_URI may change later (slashes, language plugins) */
    private static $full_load = null;

    /** @var string Option with sha256 hashes of administrator logins (early admin bypass check) */
    private const ADMIN_LOGINS_OPTION = 'sapm_frontend_admin_logins';

    /**
     * GET parameters that mark a page builder editor, customizer or preview request.
     * A key matches when its value is non-empty and not "0" or "false"; bricks only as bricks=run.
     */
    private const EDITOR_QUERY_KEYS = [
        'elementor-preview',
        'brickspreview',
        'et_fb',
        'et_pb_preview',
        'fl_builder',
        'ct_builder',
        'ct_inner',
        'breakdance',
        'breakdance_iframe',
        'customize_changeset_uuid',
        'customize_messenger_channel',
        'preview',
        'preview_id',
        'preview_nonce',
        'wp_theme_preview',
    ];

    /**
     * Known WooCommerce-critical contexts where WC must never be blocked.
     */
    private const WC_CRITICAL_CONTEXTS = [
        'wc_shop',
        'wc_product',
        'wc_cart',
        'wc_checkout',
        'wc_account',
        'wc_endpoint',
    ];

    /**
     * WooCommerce pages that load every plugin while the WooCommerce protection is on: a payment, shipping or
     * checkout plugin can have any name, so a name pattern cannot keep them all.
     */
    public const WC_FULL_LOAD_CONTEXTS = [
        'wc_cart',
        'wc_checkout',
        'wc_account',
        'wc_endpoint',
    ];

    /**
     * Plugins that should NEVER be blocked on frontend for safety.
     * (Core functionality plugins)
     */
    private const NEVER_BLOCK_FRONTEND = [
        // This plugin itself
        'altos/altos.php',
    ];

    // ========================================
    // Initialization
    // ========================================

    /**
     * Initialize the frontend optimizer
     */
    public static function init(SAPM_Core $core): self {
        if (self::$instance === null) {
            self::$instance = new self($core);
        }
        return self::$instance;
    }

    private function __construct(SAPM_Core $core) {
        $this->core = $core;
        $this->define_contexts();

        // Context labels are translated lazily (see get_context_labels()).
        if (did_action('init')) {
            $this->apply_context_labels();
        } else {
            add_action('init', [$this, 'apply_context_labels'], 1);
        }
        $this->load_rules();
        $this->load_asset_rules();
        $this->check_safe_mode();
        // Admin safe mode of the signed-in administrator covers the site too: every plugin and asset loads.
        if (!$this->safe_mode && is_object($core) && method_exists($core, 'is_admin_safe_mode') && $core->is_admin_safe_mode()) {
            $this->safe_mode = true;
        }

        // Editors, customizer and previews: full plugin list, no asset changes,
        // no sampling and no ALTOS bar inside the builder canvas.
        $this->editor_request = self::is_editor_or_preview_request();
        if ($this->editor_request) {
            add_action('wp_ajax_sapm_frontend_toggle_rule', [$this, 'ajax_frontend_toggle_rule']);
            add_action('wp_ajax_sapm_frontend_reset_overrides', [$this, 'ajax_frontend_reset_overrides']);
            add_action('wp_ajax_sapm_frontend_panel_data', [$this, 'ajax_frontend_panel_data']);
            return;
        }

        $this->check_admin_bypass();

        // Frontend panel for administrators (screen 12), also in safe mode and bypass. The late priority
        // prints its loader after the theme styles. The toolbar item is ALTOS_Admin_Bar.
        add_action('wp_enqueue_scripts', [$this, 'maybe_enqueue_frontend_panel'], 9999);
        add_action('wp_footer', [$this, 'maybe_render_frontend_panel'], 100);

        // AJAX handler for frontend rule toggling
        add_action('wp_ajax_sapm_frontend_toggle_rule', [$this, 'ajax_frontend_toggle_rule']);

        // AJAX handler for resetting per-object overrides
        add_action('wp_ajax_sapm_frontend_reset_overrides', [$this, 'ajax_frontend_reset_overrides']);

        // AJAX handler for the frontend panel data (loaded when the panel opens)
        add_action('wp_ajax_sapm_frontend_panel_data', [$this, 'ajax_frontend_panel_data']);

        // If safe mode or admin bypass, skip all filtering
        if ($this->safe_mode || $this->admin_bypass) {
            return;
        }

        // Asset optimization hooks (CSS/JS dequeue)
        add_action('wp_enqueue_scripts', [$this, 'optimize_assets'], 999);

        // Script attributes (defer/async)
        add_filter('script_loader_tag', [$this, 'add_script_attributes'], 10, 3);

        // Frontend performance sampling (switch sampling_enabled) runs in SAPM_Core: visitors are measured like
        // admin requests and stored in SAPM_Perf_Store.

        // Asset audit hook (for discovering what plugins enqueue). wp_footer runs before the footer scripts are
        // printed, so assets that shortcodes and blocks enqueue while the content renders are included.
        if ($this->is_asset_audit_enabled()) {
            add_action('wp_footer', [$this, 'audit_enqueued_assets'], 1);
        }
    }

    // ========================================
    // Context Definitions
    // ========================================

    /**
     * Define all frontend contexts with detection logic.
     * Ordered by priority (higher = more specific, checked first).
     */
    private function define_contexts(): void {
        $this->context_definitions = [
            // === WooCommerce Pages (highest priority) ===
            'wc_checkout' => [
                'group' => 'woocommerce',
                'priority' => 100,
                'detector' => function (): bool {
                    return function_exists('is_checkout') && (is_checkout() || $this->is_wc_page('checkout')) && !is_wc_endpoint_url();
                },
            ],
            'wc_cart' => [
                'group' => 'woocommerce',
                'priority' => 99,
                'detector' => function (): bool {
                    return function_exists('is_cart') && (is_cart() || $this->is_wc_page('cart'));
                },
            ],
            'wc_account' => [
                'group' => 'woocommerce',
                'priority' => 98,
                'detector' => function (): bool {
                    return function_exists('is_account_page') && (is_account_page() || $this->is_wc_page('myaccount'));
                },
            ],
            'wc_product' => [
                'group' => 'woocommerce',
                'priority' => 97,
                'detector' => function (): bool {
                    return function_exists('is_product') && is_product();
                },
            ],
            'wc_shop' => [
                'group' => 'woocommerce',
                'priority' => 96,
                'detector' => function (): bool {
                    return function_exists('is_shop') && (is_shop() || is_product_category() || is_product_tag() || $this->is_wc_page('shop'));
                },
            ],
            'wc_endpoint' => [
                'group' => 'woocommerce',
                'priority' => 95,
                'detector' => function (): bool {
                    return function_exists('is_wc_endpoint_url') && is_wc_endpoint_url();
                },
            ],

            // === Core WordPress Pages ===
            'homepage' => [
                'group' => 'core',
                'priority' => 90,
                'detector' => function (): bool {
                    return is_front_page() || is_home();
                },
            ],
            'search' => [
                'group' => 'core',
                'priority' => 85,
                'detector' => function (): bool {
                    return is_search();
                },
            ],
            'error_404' => [
                'group' => 'core',
                'priority' => 84,
                'detector' => function (): bool {
                    return is_404();
                },
            ],

            // === Content Pages ===
            'single_post' => [
                'group' => 'content',
                'priority' => 70,
                'detector' => function (): bool {
                    return is_singular('post');
                },
            ],
            'single_page' => [
                'group' => 'content',
                'priority' => 69,
                'detector' => function (): bool {
                    return is_singular('page') && !is_front_page();
                },
            ],
            'single_cpt' => [
                'group' => 'content',
                'priority' => 68,
                'detector' => function (): bool {
                    return is_singular() && !is_singular(['post', 'page', 'product', 'attachment']);
                },
            ],
            'attachment' => [
                'group' => 'content',
                'priority' => 67,
                'detector' => function (): bool {
                    return is_attachment();
                },
            ],

            // === Archives ===
            'archive_category' => [
                'group' => 'archive',
                'priority' => 60,
                'detector' => function (): bool {
                    return is_category();
                },
            ],
            'archive_tag' => [
                'group' => 'archive',
                'priority' => 59,
                'detector' => function (): bool {
                    return is_tag();
                },
            ],
            'archive_author' => [
                'group' => 'archive',
                'priority' => 58,
                'detector' => function (): bool {
                    return is_author();
                },
            ],
            'archive_date' => [
                'group' => 'archive',
                'priority' => 57,
                'detector' => function (): bool {
                    return is_date();
                },
            ],
            'archive_cpt' => [
                'group' => 'archive',
                'priority' => 56,
                'detector' => function (): bool {
                    // Frontend fixes: every post type archive except the shop (wc_shop is checked first).
                    if (self::context_rule_wins()) {
                        return is_post_type_archive();
                    }
                    return is_post_type_archive() && !function_exists('is_shop');
                },
            ],
            'archive_taxonomy' => [
                'group' => 'archive',
                'priority' => 55,
                'detector' => function (): bool {
                    return is_tax();
                },
            ],

            // === Feeds & Special ===
            'feed' => [
                'group' => 'special',
                'priority' => 40,
                'detector' => function (): bool {
                    return is_feed();
                },
            ],

            // === Fallback ===
            'other' => [
                'group' => 'other',
                'priority' => 0,
                'detector' => function (): bool {
                    return true; // Always matches as fallback
                },
            ],
        ];

        /**
         * Filter to add custom frontend contexts.
         * 
         * @param array $context_definitions Current definitions
         * @return array Modified definitions
         */
        $this->context_definitions = apply_filters('sapm_frontend_contexts', $this->context_definitions);
    }

    /**
     * Translated labels of the built-in contexts.
     *
     * Kept separate from define_contexts() on purpose: this instance is created at
     * MU-loader time (before plugins_loaded / init) and calling __() that early
     * triggers the WordPress 6.7+ notice "Translation loading for the altos domain
     * was triggered too early". The labels are merged in by apply_context_labels().
     */
    private function get_context_labels(): array {
        return [
            'wc_checkout'        => __('WooCommerce – Checkout', 'altos'),
            'wc_cart'            => __('WooCommerce – Cart', 'altos'),
            'wc_account'         => __('WooCommerce – My Account', 'altos'),
            'wc_product'         => __('WooCommerce – Product', 'altos'),
            'wc_shop'            => __('WooCommerce – Shop / Category', 'altos'),
            'wc_endpoint'        => __('WooCommerce – Endpoint', 'altos'),
            'homepage'           => __('Homepage', 'altos'),
            'search'             => __('Search', 'altos'),
            'error_404'          => __('404 Page', 'altos'),
            'single_post'        => __('Post (single)', 'altos'),
            'single_page'        => __('Page (single)', 'altos'),
            'single_cpt'         => __('Custom Post Type (single)', 'altos'),
            'attachment'         => __('Attachment', 'altos'),
            'archive_category'   => __('Archive – Category', 'altos'),
            'archive_tag'        => __('Archive – Tag', 'altos'),
            'archive_author'     => __('Archive – Author', 'altos'),
            'archive_date'       => __('Archive – Date', 'altos'),
            'archive_cpt'        => __('Archive – Custom Type', 'altos'),
            'archive_taxonomy'   => __('Archive – Taxonomy', 'altos'),
            'feed'               => __('RSS Feed', 'altos'),
            'other'              => __('Other Pages', 'altos'),
        ];
    }

    /**
     * Merge translated labels into the context definitions.
     * Safe to call repeatedly; does nothing until the `init` action has fired.
     */
    public function apply_context_labels(): void {
        if ($this->context_labels_applied) {
            return;
        }
        if (!did_action('init')) {
            return;
        }
        foreach ($this->get_context_labels() as $context_id => $label) {
            if (isset($this->context_definitions[$context_id]) && empty($this->context_definitions[$context_id]['label'])) {
                $this->context_definitions[$context_id]['label'] = $label;
            }
        }
        $this->context_labels_applied = true;
    }

    // ========================================
    // Context Detection
    // ========================================

    /**
     * Detect current frontend context.
     * When called before the 'wp' action, uses URL-based early detection
     * (since WP conditionals like is_front_page() are not available yet).
     * After 'wp' fires, uses proper WP conditionals and caches the result.
     * 
     * @return string Context ID
     */
    public function detect_context(): string {
        $wp_ready = did_action('wp') > 0;

        // If we already have a confirmed (post-wp) context, return it.
        if ($this->current_context !== '' && $this->context_confirmed) {
            return $this->current_context;
        }

        // If WP query is not parsed yet, use URL-based early detection.
        // Do NOT cache as confirmed - allow re-detection after 'wp'.
        if (!$wp_ready) {
            // The plugin list filter asks many times per request: the early answer is kept per request URI.
            $uri = $this->request_uri() . '|' . (self::context_rule_wins() ? '1' : '0');
            if ($this->early_uri !== $uri) {
                $early = $this->detect_context_early();
                $this->early_uri = $uri;
                // Store as unconfirmed so it will be re-detected later.
                $this->current_context = $early ?? 'other';
                $this->context_confirmed = false;
            }
            return $this->current_context;
        }

        // WP is ready - use conditional-based detection and cache.
        // Sort by priority (highest first)
        $sorted = $this->context_definitions;
        uasort($sorted, function ($a, $b) {
            return ($b['priority'] ?? 0) - ($a['priority'] ?? 0);
        });

        foreach ($sorted as $context_id => $def) {
            if (is_callable($def['detector']) && call_user_func($def['detector'])) {
                $this->current_context = $context_id;
                $this->context_confirmed = true;

                /**
                 * Filter detected frontend context.
                 * Allows themes/plugins to override context detection.
                 * 
                 * @param string $context_id Detected context
                 * @param array $def Context definition
                 */
                $this->current_context = apply_filters('sapm_frontend_detected_context', $this->current_context, $def);

                return $this->current_context;
            }
        }

        $this->current_context = 'other';
        $this->context_confirmed = true;
        return $this->current_context;
    }

    /**
     * Early context detection from URL (before WP query).
     * Used by MU loader for plugin filtering before WordPress is fully loaded.
     * Less accurate but works at plugin loading time.
     * 
     * @return string|null Detected context or null if undetermined
     */
    public function detect_context_early(): ?string {
        return $this->resolve_uri($this->request_uri())['context'];
    }

    /**
     * Request URI of this request (path and query string), percent-encoding kept for the resolver.
     */
    private function request_uri(): string {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- SAPM_URL_Map::clean_uri() strips control characters and caps the length; the value is matched, never printed.
        $raw = wp_unslash($_SERVER['REQUEST_URI'] ?? '');
        if (class_exists('SAPM_URL_Map', false)) {
            return SAPM_URL_Map::clean_uri($raw);
        }
        return is_string($raw) ? substr((string) preg_replace('/[\x00-\x1f\x7f]/', '', $raw), 0, 4096) : '';
    }

    /**
     * Page type the plugin loader uses for a URI of this site, with the post or term it identified.
     *
     * Frontend fixes off: the 1.x detection (source "legacy"). On: URL patterns from the settings first
     * ("pattern"), then SAPM_URL_Map, which gives what WP_Query gives after "wp" ("resolver"); when it is not
     * certain, the 1.x detection ("fallback"). Context null: undetermined (the loader uses "other").
     *
     * @return array{context:?string,object:?array,source:string}
     */
    public function resolve_uri(string $uri): array {
        if (!self::context_rule_wins()) {
            return ['context' => $this->detect_context_legacy($uri), 'object' => null, 'source' => 'legacy'];
        }
        $path = (string) wp_parse_url($uri, PHP_URL_PATH);
        $path = rtrim($path, '/');
        if ($path !== '') {
            foreach ($this->get_url_pattern_rules() as $pattern => $context) {
                if ($this->safe_regex_match((string) $pattern, $path)) {
                    return ['context' => (string) $context, 'object' => null, 'source' => 'pattern'];
                }
            }
        }
        $resolved = class_exists('SAPM_URL_Map') ? SAPM_URL_Map::resolve($uri) : null;
        if ($resolved !== null && isset($this->context_definitions[$resolved['context']])) {
            return ['context' => $resolved['context'], 'object' => $resolved['object'], 'source' => 'resolver'];
        }
        return ['context' => $this->detect_context_legacy($uri), 'object' => null, 'source' => 'fallback'];
    }

    /**
     * The 1.x early detection: front page and query variables, feeds, WooCommerce slugs, URL patterns.
     */
    private function detect_context_legacy(string $uri): ?string {
        $path = wp_parse_url($uri, PHP_URL_PATH);

        $wc_context = $this->wc_context_from_query($uri);
        if ($wc_context !== null) {
            return $wc_context;
        }

        if (!$path || $path === '/') {
            // With plain permalinks (and for search / feed URLs) the path is "/" for
            // almost every page, so inspect the query string before assuming the homepage.
            return $this->detect_context_from_query($uri) ?? 'homepage';
        }

        // Normalize path
        $path = rtrim($path, '/');

        // RSS feed detection
        if (preg_match('#/feed/?$#', $path)) {
            return 'feed';
        }

        // WooCommerce page detection via the WC page slugs. This runs at MU-loader
        // time too (before WooCommerce itself is loaded), so fall back to reading
        // the page IDs straight from the options when wc_get_page_id() is missing.
        if ($this->is_woocommerce_installed()) {
            foreach ($this->wc_page_slugs() as $ctx => $page_slugs) {
                foreach ($page_slugs as $page_slug) {
                    if ($page_slug !== '' && stripos($path, '/' . $page_slug) !== false) {
                        return $ctx;
                    }
                }
            }

            // Product / category / tag permalinks (e.g. /product/<slug>/).
            $wc_permalink_context = $this->detect_wc_permalink_context($path);
            if ($wc_permalink_context !== null) {
                return $wc_permalink_context;
            }
        }

        // URL pattern-based rules
        $url_patterns = $this->get_url_pattern_rules();
        foreach ($url_patterns as $pattern => $context) {
            if ($this->safe_regex_match((string) $pattern, $path)) {
                return $context;
            }
        }

        return null;
    }

    /**
     * Whether WooCommerce is installed. Checked through WooCommerce's own option so
     * the answer is available before WooCommerce is loaded (MU-loader time).
     */
    /**
     * Slugs of the WooCommerce pages, read once per request. A page that no longer exists (a deleted shop page
     * is common after imports) gives an empty slug: get_post() does not cache a missing ID, so asking again
     * on every plugin list filter would repeat the same query.
     *
     * @return array<string,string[]> context => slugs (with the translated pages the URL map knows)
     */
    private function wc_page_slugs(): array {
        if ($this->wc_page_slugs === null) {
            $this->wc_page_slugs = [];
            foreach (self::WC_PAGE_CONTEXTS as $ctx => $page) {
                $page_id = $this->get_wc_page_id($page);
                $slug = $page_id > 0 ? get_post_field('post_name', $page_id) : '';
                $known = class_exists('SAPM_URL_Map') ? array_values(SAPM_URL_Map::wc_pages($page)) : [];
                $this->wc_page_slugs[$ctx] = array_unique(array_merge([is_string($slug) ? $slug : ''], $known));
            }
        }
        return $this->wc_page_slugs;
    }

    /**
     * Page type of ?page_id= or ?pagename= with the cart, checkout, account or shop page.
     */
    private function wc_context_from_query(string $uri): ?string {
        $query = (string) wp_parse_url($uri, PHP_URL_QUERY);
        if ($query === '') {
            return null;
        }
        wp_parse_str($query, $vars);
        if (!array_intersect_key($vars, ['page_id' => 0, 'p' => 0, 'pagename' => 0]) || !$this->is_woocommerce_installed()) {
            return null;
        }
        $id = (int) (is_scalar($vars['page_id'] ?? null) ? $vars['page_id'] : (is_scalar($vars['p'] ?? null) ? $vars['p'] : 0));
        $slug = is_string($vars['pagename'] ?? null) ? strtolower(rawurlencode(basename($vars['pagename']))) : '';
        foreach (self::WC_PAGE_CONTEXTS as $ctx => $page) {
            if ($id > 0 && ($id === $this->get_wc_page_id($page) || (class_exists('SAPM_URL_Map') && isset(SAPM_URL_Map::wc_pages($page)[$id])))) {
                return $ctx;
            }
            if ($slug !== '' && in_array($slug, $this->wc_page_slugs()[$ctx], true)) {
                return $ctx;
            }
        }
        return null;
    }

    /**
     * Is this one of the pages the URL map lists for the shop, cart, checkout or account? WooCommerce itself
     * recognises neither their translations nor a second page with the checkout block.
     */
    private function is_wc_page(string $page): bool {
        return class_exists('SAPM_URL_Map') && is_page() && isset(SAPM_URL_Map::wc_pages($page)[(int) get_queried_object_id()]);
    }

    private function is_woocommerce_installed(): bool {
        return (string) get_option('woocommerce_db_version', '') !== '';
    }

    /**
     * ID of a WooCommerce page (cart, checkout, myaccount, shop). Uses
     * wc_get_page_id() when WooCommerce is loaded, otherwise reads the option
     * WooCommerce stores the ID in.
     */
    private function get_wc_page_id(string $page): int {
        if (function_exists('wc_get_page_id')) {
            return (int) wc_get_page_id($page);
        }
        return (int) get_option('woocommerce_' . $page . '_page_id', 0);
    }

    /**
     * Map a WooCommerce product / category / tag permalink to a context using the
     * permalink bases from the `woocommerce_permalinks` option. When a base is not
     * configured WooCommerce uses a translated default; only the English default
     * can be assumed here, because translations are not loaded this early.
     */
    private function detect_wc_permalink_context(string $path): ?string {
        $permalinks = get_option('woocommerce_permalinks', []);
        if (!is_array($permalinks)) {
            $permalinks = [];
        }

        $candidates = [
            ['wc_shop', (string) ($permalinks['category_base'] ?? ''), 'product-category'],
            ['wc_shop', (string) ($permalinks['tag_base'] ?? ''), 'product-tag'],
            ['wc_product', (string) ($permalinks['product_base'] ?? ''), 'product'],
        ];

        foreach ($candidates as [$context, $base, $default]) {
            // A product base may contain placeholders (e.g. "shop/%product_cat%");
            // only the static prefix can be matched.
            $placeholder = strpos($base, '%');
            if ($placeholder !== false) {
                $base = substr($base, 0, $placeholder);
            }
            $base = trim($base, '/');
            if ($base === '') {
                $base = $default;
            }
            if (strpos($path . '/', '/' . $base . '/') !== false) {
                return $context;
            }
        }

        return null;
    }

    /**
     * Get URL pattern rules from settings.
     * 
     * @return array [regex_pattern => context_id]
     */
    private function get_url_pattern_rules(): array {
        $settings = get_option(self::SETTINGS_OPTION_KEY, []);
        return $settings['url_patterns'] ?? [];
    }

    /**
     * Map WordPress' own public query variables to a context (used by the early,
     * URL-based detection when the path is "/"). Returns null when the query
     * string carries no known query variable, in which case the request is the
     * homepage (possibly with tracking parameters).
     */
    private function detect_context_from_query(string $uri): ?string {
        $query_string = (string) wp_parse_url($uri, PHP_URL_QUERY);
        if ($query_string === '') {
            return null;
        }
        $vars = [];
        wp_parse_str($query_string, $vars);

        if (isset($vars['s'])) {
            return 'search';
        }
        if (isset($vars['feed'])) {
            return 'feed';
        }
        if (!empty($vars['attachment_id'])) {
            return 'attachment';
        }
        if (!empty($vars['p']) || !empty($vars['page_id'])) {
            $post_id = (int) (!empty($vars['p']) ? $vars['p'] : $vars['page_id']);
            if ($post_id > 0 && get_option('show_on_front') === 'page' && (int) get_option('page_on_front') === $post_id) {
                return 'homepage';
            }
            $post_type = $post_id > 0 ? get_post_type($post_id) : false;
            if ($post_type === 'attachment') {
                return 'attachment';
            }
            if ($post_type === 'page') {
                return 'single_page';
            }
            if ($post_type === 'post') {
                return 'single_post';
            }
            if ($post_type === 'product') {
                return 'wc_product';
            }
            return $post_type ? 'single_cpt' : 'error_404';
        }
        if (isset($vars['pagename'])) {
            return 'single_page';
        }
        if (isset($vars['name'])) {
            return 'single_post';
        }
        if (isset($vars['product_cat']) || isset($vars['product_tag'])) {
            return 'wc_shop';
        }
        if (isset($vars['cat']) || isset($vars['category_name'])) {
            return 'archive_category';
        }
        if (isset($vars['tag'])) {
            return 'archive_tag';
        }
        if (isset($vars['author']) || isset($vars['author_name'])) {
            return 'archive_author';
        }
        if (isset($vars['m']) || isset($vars['year']) || isset($vars['monthnum']) || isset($vars['day'])) {
            return 'archive_date';
        }
        if (isset($vars['taxonomy']) || isset($vars['term'])) {
            return 'archive_taxonomy';
        }
        if (isset($vars['post_type'])) {
            return 'archive_cpt';
        }
        return null;
    }

    // ========================================
    // Per-Post/Per-Term Override System
    // ========================================

    /**
     * Detect override type and ID for the current request.
     * Must be called after WP query is parsed (after 'wp' action).
     */
    private function detect_override_target(): void {
        if ($this->override_type !== null) {
            return; // Already detected
        }

        if (!did_action('wp')) {
            return; // Too early - WP query not parsed yet
        }

        $obj = get_queried_object();
        if (!$obj) {
            return;
        }

        // Singular pages: post, page, product, CPT
        if (is_singular() && isset($obj->ID) && $obj->ID > 0) {
            $this->override_type = 'post';
            $this->override_id = (int) $obj->ID;
            return;
        }

        // Term archives: category, tag, custom taxonomy
        if ((is_category() || is_tag() || is_tax()) && isset($obj->term_id) && $obj->term_id > 0) {
            $this->override_type = 'term';
            $this->override_id = (int) $obj->term_id;
            return;
        }
    }

    /**
     * Get per-object overrides for the current request.
     *
     * @return array|null Override array with 'disabled_plugins' and/or 'enabled_plugins', or null
     */
    private function get_current_overrides(): ?array {
        if ($this->current_overrides !== null) {
            return $this->current_overrides ?: null;
        }

        $this->detect_override_target();

        // Don't cache empty result if we couldn't detect target yet (too early in lifecycle)
        if ($this->override_type === null || $this->override_id === null) {
            if (!did_action('wp')) {
                // Frontend fixes: the resolver identified the post or term from the URL, its rules come from
                // the URL map (no query while plugins load).
                if (self::context_rule_wins() && class_exists('SAPM_URL_Map')) {
                    $object = $this->resolve_uri($this->request_uri())['object'];
                    return $object ? SAPM_URL_Map::overrides((string) $object['type'], (int) $object['id']) : null;
                }
                return null; // Don't cache: retry after WP query is parsed
            }
            $this->current_overrides = [];
            return null;
        }

        $overrides = $this->get_overrides_for($this->override_type, $this->override_id);
        $this->current_overrides = is_array($overrides) && !empty($overrides) ? $overrides : [];
        return $this->current_overrides ?: null;
    }

    /**
     * Read overrides for a specific post or term.
     *
     * @param string $type 'post' or 'term'
     * @param int    $id   Post ID or term ID
     * @return array|null
     */
    private function get_overrides_for(string $type, int $id): ?array {
        if ($type === 'post') {
            $meta = get_post_meta($id, self::OVERRIDE_META_KEY, true);
        } elseif ($type === 'term') {
            $meta = get_term_meta($id, self::OVERRIDE_META_KEY, true);
        } else {
            return null;
        }

        return is_array($meta) && !empty($meta) ? $meta : null;
    }

    /**
     * Save overrides for a specific post or term.
     *
     * @param string $type 'post' or 'term'
     * @param int    $id   Post ID or term ID
     * @param array  $overrides Override data
     * @return bool
     */
    private function save_overrides_for(string $type, int $id, array $overrides): bool {
        // Clean up empty override data
        $has_data = !empty($overrides['disabled_plugins']) || !empty($overrides['enabled_plugins']);

        if ($type === 'post') {
            if ($has_data) {
                return (bool) update_post_meta($id, self::OVERRIDE_META_KEY, $overrides);
            } else {
                return (bool) delete_post_meta($id, self::OVERRIDE_META_KEY);
            }
        } elseif ($type === 'term') {
            if ($has_data) {
                return (bool) update_term_meta($id, self::OVERRIDE_META_KEY, $overrides);
            } else {
                return (bool) delete_term_meta($id, self::OVERRIDE_META_KEY);
            }
        }

        return false;
    }

    /**
     * Apply per-object overrides to the context-resolved disabled/enabled lists.
     * Override logic: per-object rules take precedence over context rules.
     *
     * @param array  $context_disabled Plugins disabled by context rules
     * @param array  $context_enabled  Plugins enabled by context rules
     * @param string $mode             Current filtering mode (blacklist/whitelist)
     * @return array ['disabled' => [...], 'enabled' => [...]]
     */
    private function apply_overrides(array $context_disabled, array $context_enabled, string $mode): array {
        $overrides = $this->get_current_overrides();
        if ($overrides === null) {
            return ['disabled' => $context_disabled, 'enabled' => $context_enabled];
        }

        return self::merge_overrides($context_disabled, $context_enabled, $overrides);
    }

    /**
     * Per-page rules on top of the page type lists: a per-page Block adds to disabled, a per-page Enable
     * removes from disabled and adds to enabled.
     *
     * @return array{disabled: array, enabled: array}
     */
    public static function merge_overrides(array $context_disabled, array $context_enabled, array $overrides): array {
        $override_disabled = (array) ($overrides['disabled_plugins'] ?? []);
        $override_enabled = (array) ($overrides['enabled_plugins'] ?? []);

        // Per-object disabled: add to disabled, remove from enabled
        foreach ($override_disabled as $plugin) {
            if (!in_array($plugin, $context_disabled, true)) {
                $context_disabled[] = $plugin;
            }
            $context_enabled = array_values(array_diff($context_enabled, [$plugin]));
        }

        // Per-object enabled: remove from disabled, add to enabled
        foreach ($override_enabled as $plugin) {
            $context_disabled = array_values(array_diff($context_disabled, [$plugin]));
            if (!in_array($plugin, $context_enabled, true)) {
                $context_enabled[] = $plugin;
            }
        }

        return ['disabled' => $context_disabled, 'enabled' => $context_enabled];
    }

    /**
     * Get plugins to disable for the current frontend context.
     * Called by SAPM_Core::filter_non_admin_plugins() when request_type = 'frontend'.
     * 
     * Includes per-post/per-term override logic:
     * 1. Resolve context-level rules (global + context blacklist/whitelist)
     * 2. Apply per-object overrides (post meta or term meta)
     * 3. Cascade blocking via dependencies
     * 
     * @param array $plugins Active plugins list
     * @return array Filtered plugins list
     */
    public function filter_frontend_plugins(array $plugins): array {
        // Safe mode, editors/previews and admin bypass = no filtering (a preview of unsaved rules is filtered
        // for the administrator who asked for it)
        if ($this->safe_mode || $this->editor_request || (!$this->preview && ($this->admin_bypass || $this->admin_bypass_hint))) {
            return $plugins;
        }

        $settings = $this->get_settings();

        // Check if frontend filtering is enabled globally
        if (empty($settings['enabled'])) {
            return $plugins;
        }

        // Detect context
        $context = $this->detect_context();

        // Get rules for this context
        $context_rules = $this->rules[$context] ?? [];
        $global_rules = $this->rules['_global'] ?? [];
        $mode = $this->normalize_filter_mode($context_rules['_mode'] ?? $global_rules['_mode'] ?? 'passthrough');

        if ($mode === 'passthrough') {
            // Nothing to filter by rules; custom callbacks may still decide.
            return $this->apply_custom_plugin_filter($plugins, $plugins, $context);
        }

        // Build context-level disabled/enabled lists
        $context_wins = self::context_rule_wins();
        $lists = self::resolve_rule_lists($global_rules, $context_rules, $context_wins);

        // Apply per-object overrides (post/term meta)
        $resolved = $this->apply_overrides($lists['disabled'], $lists['enabled'], $mode);
        $effective_disabled = $resolved['disabled'];
        $effective_enabled = $resolved['enabled'];

        $filtered = [];

        if ($mode === 'blacklist') {
            foreach ($plugins as $plugin) {
                if ($this->is_protected_plugin($plugin, $context)) {
                    $filtered[] = $plugin;
                    continue;
                }

                if (in_array($plugin, $effective_disabled, true)) {
                    $this->disabled_plugins[$plugin] = 'context:' . $context;
                    continue;
                }
                $filtered[] = $plugin;
            }
        } elseif ($mode === 'whitelist') {
            if (!$context_wins && in_array('*', $effective_enabled, true)) {
                return $plugins;
            }

            foreach ($plugins as $plugin) {
                if ($this->is_protected_plugin($plugin, $context)) {
                    $filtered[] = $plugin;
                    continue;
                }

                if (!self::rule_skips($plugin, $mode, $effective_disabled, $effective_enabled, $context_wins)) {
                    $filtered[] = $plugin;
                } else {
                    $this->disabled_plugins[$plugin] = 'context:' . $context;
                }
            }
            // An allowed add-on keeps the parent it needs (Elementor Pro keeps Elementor), unless the parent has
            // its own Block: the cascade would hide the add-on too.
            if ($filtered && method_exists($this->core, 'whitelist_keep')) {
                $keep = $this->core->whitelist_keep(array_fill_keys(array_map('strval', $filtered), true));
                $allowed = array_fill_keys(array_map('strval', $filtered), true);
                $added = false;
                foreach ($keep as $parent => $_) {
                    $parent = (string) $parent;
                    if (!isset($allowed[$parent]) && in_array($parent, $plugins, true) && !in_array($parent, $effective_disabled, true)) {
                        unset($this->disabled_plugins[$parent]);
                        $allowed[$parent] = true;
                        $added = true;
                    }
                }
                if ($added) {
                    $filtered = array_values(array_filter($plugins, static function ($plugin) use ($allowed): bool {
                        return isset($allowed[(string) $plugin]);
                    }));
                }
            }
        }

        // The dependency cascade runs in SAPM_Core::apply_cascade() as the very last step,
        // after conditional rules and the sapm_frontend_filtered_plugins callbacks.
        return $this->apply_custom_plugin_filter($filtered, $plugins, $context);
    }

    /**
     * Does a rule on the page type win over the Default column (_global)? Frontend fixes on: yes. Off: the
     * lists of both are summed as in 1.x.
     */
    public static function context_rule_wins(): bool {
        return class_exists('SAPM_Logic_Fixes') && SAPM_Logic_Fixes::enabled('frontend');
    }

    /**
     * Disabled and enabled plugin lists of a page type before per-object overrides.
     *
     * Context wins (fixes on): Enable or Block on the page type replaces the state of the Default column,
     * Default on the page type keeps it. In a block list an Enable on the page type lifts a Default Block,
     * in an allow list a Block on the page type removes a Default Enable (and beats the wildcard).
     * Otherwise (fixes off) both lists are summed as in 1.x: a Default Block cannot be lifted in a block
     * list and a Default Enable cannot be removed in an allow list.
     *
     * @return array{disabled: array, enabled: array}
     */
    public static function resolve_rule_lists(array $global_rules, array $context_rules, bool $context_wins): array {
        if (!$context_wins) {
            return [
                'disabled' => array_unique(array_merge(
                    $global_rules['disabled_plugins'] ?? [],
                    $context_rules['disabled_plugins'] ?? []
                )),
                'enabled' => array_unique(array_merge(
                    $global_rules['enabled_plugins'] ?? [],
                    $context_rules['enabled_plugins'] ?? []
                )),
            ];
        }

        $global_disabled = (array) ($global_rules['disabled_plugins'] ?? []);
        $global_enabled = (array) ($global_rules['enabled_plugins'] ?? []);
        $context_disabled = (array) ($context_rules['disabled_plugins'] ?? []);
        $context_enabled = (array) ($context_rules['enabled_plugins'] ?? []);

        return [
            'disabled' => array_values(array_unique(array_merge(array_diff($global_disabled, $context_enabled), $context_disabled))),
            'enabled' => array_values(array_unique(array_merge(array_diff($global_enabled, $context_disabled), $context_enabled))),
        ];
    }

    /**
     * Is a plugin skipped by the lists of resolve_rule_lists() (after per-object overrides)?
     * Block list: skipped when disabled. Allow list: loads when it or the wildcard is enabled; when the
     * page type wins, a disabled plugin is skipped even then. Protection is checked by the caller.
     */
    public static function rule_skips(string $plugin, string $mode, array $disabled, array $enabled, bool $context_wins): bool {
        if ($mode === 'blacklist') {
            return in_array($plugin, $disabled, true);
        }
        if ($mode !== 'whitelist') {
            return false;
        }
        if ($context_wins && in_array($plugin, $disabled, true)) {
            return true;
        }
        return !in_array('*', $enabled, true) && !in_array($plugin, $enabled, true);
    }

    /**
     * Let code decide about the final frontend plugin list and keep the drawer /
     * guard bookkeeping in sync with whatever the callbacks removed.
     */
    private function apply_custom_plugin_filter(array $filtered, array $plugins, string $context): array {
        /**
         * Filter the final list of frontend-filtered plugins.
         *
         * Runs at MU-loader time (hook it from an mu-plugin) and also in passthrough mode,
         * so it can implement conditions ALTOS has no UI for (device via wp_is_mobile(),
         * user via SAPM_Core::get_logged_in_user_hint(), ...).
         *
         * @param array  $filtered         Plugins that will be loaded
         * @param array  $plugins          Original plugins
         * @param string $context          Current frontend context
         * @param array  $disabled_plugins Plugins that were disabled by rules (plugin => reason)
         */
        $custom = apply_filters('sapm_frontend_filtered_plugins', $filtered, $plugins, $context, $this->disabled_plugins);
        if (!is_array($custom) || $custom === $filtered) {
            return $filtered;
        }

        foreach ($plugins as $plugin) {
            if (!in_array($plugin, $custom, true) && !isset($this->disabled_plugins[$plugin])) {
                $this->disabled_plugins[$plugin] = 'filter';
            }
        }

        return array_values($custom);
    }

    /**
     * Check if a plugin is protected from blocking in the given context.
     * 
     * @param string $plugin Plugin file path
     * @param string $context Frontend context
     * @return bool
     */
    public function is_protected_plugin(string $plugin, string $context): bool {
        // Never block this plugin itself
        if (in_array($plugin, self::NEVER_BLOCK_FRONTEND, true)) {
            return true;
        }

        // Protected plugins (Dependencies page) are never blocked in any request type.
        if (class_exists('SAPM_Database') && method_exists('SAPM_Database', 'is_protected_plugin') && SAPM_Database::is_protected_plugin($plugin)) {
            return true;
        }

        // WooCommerce critical pages protection (can be switched off in the frontend settings)
        if (in_array($context, self::WC_CRITICAL_CONTEXTS, true) && $this->is_wc_protection_enabled()) {
            if (in_array($context, self::WC_FULL_LOAD_CONTEXTS, true) || $this->is_woocommerce_plugin($plugin)) {
                return true;
            }
        }

        /**
         * Filter whether a plugin is protected from frontend blocking.
         * 
         * @param bool $protected Whether the plugin is protected
         * @param string $plugin Plugin file path
         * @param string $context Frontend context
         */
        return apply_filters('sapm_frontend_plugin_protected', false, $plugin, $context);
    }

    /**
     * Whether the "WooCommerce protection" setting is on (default: on).
     */
    public function is_wc_protection_enabled(): bool {
        $settings = $this->get_settings();
        return !array_key_exists('wc_protection', $settings) || !empty($settings['wc_protection']);
    }

    /**
     * Check if a plugin is a WooCommerce core or extension.
     */
    private function is_woocommerce_plugin(string $plugin): bool {
        // Same test in ALTOS_Safety_Check and ALTOS_Frontend_Panel (tests/unit-safety-check.php keeps them equal).
        return (bool) preg_match('/^(woocommerce|woocommerce-.+|wc-.+|woo-.+|.+-woocommerce)$/', strtolower(dirname($plugin)));
    }

    // ========================================
    // Asset Manager (Layer 2)
    // ========================================

    /**
     * Optimize CSS/JS assets based on context rules.
     * Hooked to wp_enqueue_scripts with high priority (runs after plugins enqueue).
     */
    public function optimize_assets(): void {
        // Verified admins (template_redirect) keep every asset.
        if ($this->skip_reversible_layers()) {
            return;
        }

        $context = $this->detect_context();
        $merged = self::merge_asset_rules((array) ($this->asset_rules['_global'] ?? []), (array) ($this->asset_rules[$context] ?? []));

        // Dequeue scripts and styles. Never touched: protected assets (SAPM_Asset_Guard::reason()) and assets that
        // an asset staying in the queue still needs (deregistering them would drop that asset as well).
        $lists = [
            'scripts' => $merged['dequeue_scripts'],
            'styles' => $merged['dequeue_styles'],
        ];
        foreach ($lists as $kind => $handles) {
            if (!$handles) {
                continue;
            }
            $plan = $this->plan_asset_dequeue($kind === 'scripts' ? 'script' : 'style', (array) $handles, $context);
            $this->kept_assets[$kind] = $plan['kept'];
            foreach ($plan['remove'] as $handle) {
                $this->dequeued_info[$kind][$handle] = $this->asset_info($kind, $handle);
                if ($kind === 'scripts') {
                    wp_dequeue_script($handle);
                    wp_deregister_script($handle);
                } else {
                    wp_dequeue_style($handle);
                    wp_deregister_style($handle);
                }
                $this->dequeued_assets[$kind][] = $handle;
            }
        }

        /**
         * Action after assets are optimized.
         * 
         * @param string $context Current frontend context
         * @param array $dequeued_assets Assets that were dequeued
         */
        do_action('sapm_frontend_assets_optimized', $context, $this->dequeued_assets);
    }

    /**
     * Asset rules of a page type over the rules of all page types: a handle with a rule on the page type takes that
     * rule only (as the Assets page shows it), any other handle the rule of all page types. Within one level
     * dequeue wins over defer and defer over async.
     *
     * @return array{dequeue_scripts:string[],defer_scripts:string[],async_scripts:string[],dequeue_styles:string[]}
     */
    public static function merge_asset_rules(array $global, array $context): array {
        $level = static function (array $rules, array $lists): array {
            $out = [];
            foreach ($lists as $list) {
                foreach ((array) ($rules[$list] ?? []) as $handle) {
                    $handle = (string) $handle;
                    if ($handle !== '' && !isset($out[$handle])) {
                        $out[$handle] = $list;
                    }
                }
            }
            return $out;
        };
        $merged = ['dequeue_scripts' => [], 'defer_scripts' => [], 'async_scripts' => [], 'dequeue_styles' => []];
        foreach ([['dequeue_scripts', 'defer_scripts', 'async_scripts'], ['dequeue_styles']] as $lists) {
            $state = $level($context, $lists) + $level($global, $lists);
            foreach ($state as $handle => $list) {
                $merged[$list][] = (string) $handle;
            }
        }
        return $merged;
    }

    /**
     * Which handles of a dequeue list really go on this request (SAPM_Asset_Guard::plan_dequeue()).
     *
     * @param string   $type    script or style.
     * @param string[] $handles Handles the rules dequeue.
     * @return array{remove:string[],kept:array<string,string>}
     */
    private function plan_asset_dequeue(string $type, array $handles, string $context): array {
        global $wp_scripts, $wp_styles;
        $deps = $type === 'script' ? $wp_scripts : $wp_styles;
        if (!is_object($deps) && function_exists('wp_scripts') && function_exists('wp_styles')) {
            $deps = $type === 'script' ? wp_scripts() : wp_styles();
        }
        if (!class_exists('SAPM_Asset_Guard') || !is_object($deps)) {
            return ['remove' => [], 'kept' => []];
        }
        $graph = SAPM_Asset_Guard::graph_of($deps);
        $queue = SAPM_Asset_Guard::queue_of($deps);
        $present = [];
        foreach ($handles as $handle) {
            $handle = (string) $handle;
            if ($handle !== '' && (isset($graph[$handle]) || in_array($handle, $queue, true))) {
                $present[] = $handle;
            }
        }
        return SAPM_Asset_Guard::plan_dequeue($graph, $queue, $present, static function (string $handle) use ($deps, $type, $context): string {
            return SAPM_Asset_Guard::reason($type, $handle, SAPM_Asset_Guard::src_of($deps, $handle), $context);
        });
    }

    /**
     * Source, dependencies and version of a registered asset, plus the plugin it comes from.
     *
     * @param string $kind scripts or styles.
     */
    private function asset_info(string $kind, string $handle): array {
        global $wp_scripts, $wp_styles;
        $deps = $kind === 'scripts' ? $wp_scripts : $wp_styles;
        $item = is_object($deps) && isset($deps->registered[$handle]) ? $deps->registered[$handle] : null;
        $src = is_object($item) && isset($item->src) && is_string($item->src) && $item->src !== '' ? $item->src : '(inline)';
        return [
            'src' => $src,
            'deps' => is_object($item) && isset($item->deps) ? array_values(array_map('strval', (array) $item->deps)) : [],
            'ver' => is_object($item) && isset($item->ver) && is_scalar($item->ver) ? $item->ver : false,
            'plugin' => $this->detect_asset_plugin($src),
        ];
    }

    /**
     * Assets a rule dequeues that stay on this request, kind => handle => reason.
     */
    public function get_kept_assets(): array {
        return $this->kept_assets;
    }

    /**
     * Add defer/async attributes to scripts.
     * 
     * Not typed: other plugins may return a non-string tag from an earlier
     * filter or call the hook with fewer arguments; pass such values through.
     *
     * @param mixed $tag Script HTML tag
     * @param mixed $handle Script handle
     * @param mixed $src Script source URL
     * @return mixed Modified tag
     */
    public function add_script_attributes($tag, $handle = '', $src = '') {
        if (!is_string($tag) || !is_string($handle) || $handle === '' || $this->skip_reversible_layers()) {
            return $tag;
        }

        $context = $this->detect_context();
        $merged = self::merge_asset_rules((array) ($this->asset_rules['_global'] ?? []), (array) ($this->asset_rules[$context] ?? []));
        $defer_scripts = $merged['defer_scripts'];
        $async_scripts = $merged['async_scripts'];
        if (!$defer_scripts && !$async_scripts) {
            return $tag;
        }

        // Protected scripts, scripts with inline code after them and scripts other scripts need keep loading
        // as they are (SAPM_Asset_Guard::plan_attributes()).
        $plan = $this->script_attribute_plan($context, (array) $defer_scripts, (array) $async_scripts);

        if (isset($plan['defer'][$handle])) {
            // Don't defer already deferred or inline scripts
            if (strpos($tag, 'defer') === false && strpos($tag, 'async') === false) {
                $tag = str_replace(' src=', ' defer src=', $tag);
            }
        } elseif (isset($plan['async'][$handle])) {
            if (strpos($tag, 'async') === false && strpos($tag, 'defer') === false) {
                $tag = str_replace(' src=', ' async src=', $tag);
            }
        }

        return $tag;
    }

    /**
     * Defer and async plan of this request, made again when the queue grows (footer scripts).
     *
     * @return array{defer:array<string,bool>,async:array<string,bool>}
     */
    private function script_attribute_plan(string $context, array $defer, array $async): array {
        global $wp_scripts;
        if (!class_exists('SAPM_Asset_Guard') || !is_object($wp_scripts)) {
            return ['defer' => [], 'async' => []];
        }
        $queue = SAPM_Asset_Guard::queue_of($wp_scripts);
        $key = count($queue) . ':' . (isset($wp_scripts->registered) && is_array($wp_scripts->registered) ? count($wp_scripts->registered) : 0) . ':' . $context;
        if (is_array($this->script_attr_plan) && $this->script_attr_plan['key'] === $key) {
            return $this->script_attr_plan['plan'];
        }
        $plan = SAPM_Asset_Guard::plan_attributes(
            SAPM_Asset_Guard::graph_of($wp_scripts),
            $queue,
            array_map('strval', $defer),
            array_map('strval', $async),
            SAPM_Asset_Guard::after_of($wp_scripts),
            static function (string $handle) use ($wp_scripts, $context): string {
                return SAPM_Asset_Guard::reason('script', $handle, SAPM_Asset_Guard::src_of($wp_scripts, $handle), $context);
            }
        );
        $this->script_attr_plan = ['key' => $key, 'plan' => $plan];
        return $plan;
    }

    // ========================================
    // Asset Audit (Discovery)
    // ========================================

    /**
     * Audit all enqueued assets for the current page.
     * Stores discovered handles for admin UI to display.
     *
     * AUDIT P11: the big option sapm_frontend_asset_audit is read and written at most once per page type every
     * ASSET_AUDIT_INTERVAL seconds, only for signed-out GET visits that are not bots, and written only when the
     * assets of the page type changed. The time of the last check is kept in a small autoloaded option.
     */
    public function audit_enqueued_assets(): void {
        global $wp_scripts, $wp_styles;

        if (!$this->should_audit_assets()) {
            return;
        }
        // A visit writes nothing unless an admin wants fresh data (report 03, V3).
        $now = time();
        if ((int) get_option(self::ASSET_AUDIT_UNTIL_OPTION, 0) < $now) {
            return;
        }

        $context = $this->detect_context();
        $interval = (int) apply_filters('altos_asset_audit_interval', self::ASSET_AUDIT_INTERVAL);
        $seen = get_option(self::ASSET_AUDIT_SEEN_OPTION, []);
        $seen = is_array($seen) ? $seen : [];
        if (isset($seen[$context]) && $now - (int) $seen[$context] < max(0, $interval)) {
            return;
        }
        unset($seen[$context]);
        $seen[$context] = $now;
        $seen = array_slice($seen, -60, 60, true);
        update_option(self::ASSET_AUDIT_SEEN_OPTION, $seen, true);

        $scripts = $this->audit_collect('scripts', $wp_scripts);
        $styles = $this->audit_collect('styles', $wp_styles);

        $audit_data = get_option('sapm_frontend_asset_audit', []);
        $audit_data = is_array($audit_data) ? $audit_data : [];
        $old = isset($audit_data[$context]) && is_array($audit_data[$context]) ? $audit_data[$context] : null;
        // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- array equality, key order does not matter.
        if ($old !== null && ($old['scripts'] ?? null) == $scripts && ($old['styles'] ?? null) == $styles) {
            return;
        }

        $path = (string) wp_parse_url(sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'] ?? '')), PHP_URL_PATH);
        unset($audit_data[$context]);
        $audit_data[$context] = [
            'scripts' => $scripts,
            'styles' => $styles,
            'url' => $path !== '' ? $path : '/',
            'timestamp' => $now,
        ];

        // Keep only last 50 contexts
        $audit_data = array_slice($audit_data, -50, 50, true);

        update_option('sapm_frontend_asset_audit', $audit_data, false);
    }

    /**
     * Should this request be audited: a signed-out GET visit that is not a bot (AUDIT P11).
     */
    private function should_audit_assets(): bool {
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : 'GET';
        if ($method !== 'GET') {
            return false;
        }
        if (function_exists('is_user_logged_in') && is_user_logged_in()) {
            return false;
        }
        $agent = isset($_SERVER['HTTP_USER_AGENT']) ? (string) $_SERVER['HTTP_USER_AGENT'] : '';
        return $agent !== '' && !preg_match('/bot|crawl|spider|slurp|preview|fetch|monitor|lighthouse|headless|curl|wget|python|http-?client/i', $agent);
    }

    /**
     * Enqueued assets of one kind with every handle they need (queued false), plus the assets the rules
     * dequeued on this request (dequeued true), so they stay visible in the admin.
     *
     * @param string $kind scripts or styles.
     * @param mixed  $deps WP_Scripts or WP_Styles.
     */
    private function audit_collect(string $kind, $deps): array {
        $out = [];
        if (is_object($deps) && class_exists('SAPM_Asset_Guard')) {
            $queue = SAPM_Asset_Guard::queue_of($deps);
            $graph = SAPM_Asset_Guard::graph_of($deps);
            foreach (array_keys(SAPM_Asset_Guard::closure($graph, $queue)) as $handle) {
                $handle = (string) $handle;
                if (!isset($deps->registered[$handle])) {
                    continue;
                }
                $out[$handle] = $this->asset_info($kind, $handle) + ['queued' => in_array($handle, $queue, true)];
            }
        }
        foreach ($this->dequeued_info[$kind] as $handle => $info) {
            if (!isset($out[$handle])) {
                $out[$handle] = $info + ['queued' => true, 'dequeued' => true];
            }
        }
        ksort($out);
        return $out;
    }

    /**
     * Time each page type was last audited, context => timestamp.
     */
    /**
     * Let visits audit assets for the next day (Assets page opened, asset rules saved). Written at most twice a
     * day; the option is created autoloaded, so visits read it without a query.
     */
    public static function request_asset_audit(): void {
        $until = get_option(self::ASSET_AUDIT_UNTIL_OPTION, null);
        if ($until === null) {
            add_option(self::ASSET_AUDIT_UNTIL_OPTION, time() + DAY_IN_SECONDS, '', true);
        } elseif ((int) $until < time() + DAY_IN_SECONDS / 2) {
            update_option(self::ASSET_AUDIT_UNTIL_OPTION, time() + DAY_IN_SECONDS, true);
        }
    }

    public function get_asset_audit_seen(): array {
        $seen = get_option(self::ASSET_AUDIT_SEEN_OPTION, []);
        return is_array($seen) ? $seen : [];
    }

    /**
     * Detect which plugin an asset belongs to by examining its source URL.
     *
     * Not typed: third-party code may register handles with a null/false src
     * (inline-only or alias handles), which must not cause a TypeError.
     *
     * @param mixed $src Asset source URL
     * @return string|null Plugin slug or null
     */
    private function detect_asset_plugin($src): ?string {
        if (!is_string($src) || $src === '' || $src === '(inline)') {
            return null;
        }

        // Check if it's from wp-content/plugins/
        $plugins_url = plugins_url();
        if (strpos($src, $plugins_url) === false && strpos($src, '/wp-content/plugins/') === false) {
            // Might be a theme or WP core asset
            if (strpos($src, '/wp-content/themes/') !== false) {
                return '_theme';
            }
            if (strpos($src, '/wp-includes/') !== false || strpos($src, '/wp-admin/') !== false) {
                return '_core';
            }
            return null;
        }

        // Extract plugin directory from URL
        $pattern = '#/wp-content/plugins/([^/]+)/#';
        if (preg_match($pattern, $src, $matches)) {
            return $matches[1];
        }

        return null;
    }

    /**
     * Check if asset audit is enabled.
     */
    private function is_asset_audit_enabled(): bool {
        $settings = $this->get_settings();
        return !empty($settings['asset_audit']);
    }

    // ========================================
    // Safety Mechanisms
    // ========================================

    /**
     * Check if safe mode is activated via one-time URL token.
     * Usage: ?sapm_safe=1&sapm_token=<one_time_token>
     */
    private function check_safe_mode(): void {
        // Persisted safe-mode session.
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Value is reduced to [0-9a-f|] and HMAC-verified in verify_safe_mode_cookie().
        $safe_mode_cookie = isset($_COOKIE[self::SAFE_MODE_COOKIE]) ? (string) wp_unslash($_COOKIE[self::SAFE_MODE_COOKIE]) : '';
        if ($safe_mode_cookie !== '' && $this->verify_safe_mode_cookie($safe_mode_cookie)) {
            $this->safe_mode = true;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing detection.
        if (empty($_GET['sapm_safe'])) {
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing detection.
        $token = sanitize_text_field( wp_unslash( $_GET['sapm_token'] ?? '' ) );

        if ($token !== '' && $this->consume_safe_mode_token($token)) {
            $this->safe_mode = true;

            // Persist safe mode for current session.
            if (!headers_sent()) {
                $expires = time() + HOUR_IN_SECONDS;
                setcookie(self::SAFE_MODE_COOKIE, $this->build_safe_mode_cookie_value($expires), [
                    'expires' => $expires,
                    'path' => (defined('COOKIEPATH') && COOKIEPATH) ? COOKIEPATH : '/',
                    'domain' => defined('COOKIE_DOMAIN') ? COOKIE_DOMAIN : '',
                    'secure' => is_ssl(),
                    'httponly' => true,
                    'samesite' => 'Lax',
                ]);
            }
        }
    }

    /**
     * Generate a one-time safe mode activation token.
     */
    /**
     * Build the signed safe-mode cookie value: "<expires>|<hmac>".
     */
    private function build_safe_mode_cookie_value(int $expires): string {
        return ALTOS_Signed_Access::sign_expiring('safe_mode', $expires, $this->get_safe_mode_key());
    }

    /**
     * Verify a safe-mode cookie. Only a cookie signed with the site key is accepted,
     * so visitors cannot switch filtering off by sending an arbitrary cookie.
     */
    private function verify_safe_mode_cookie(string $value): bool {
        // Read the key directly: this can run at MU-loader time where the key must not be generated.
        $key = (string) get_option(self::SAFE_MODE_KEY_OPTION, '');
        return ALTOS_Signed_Access::verify_expiring((string) preg_replace('/[^0-9a-f|]/', '', $value), 'safe_mode', $key);
    }

    private function generate_safe_mode_token(): string {
        $token = wp_generate_password(40, false, false);
        $hash = hash_hmac('sha256', $token, $this->get_safe_mode_key());
        set_transient(self::SAFE_MODE_TOKEN_PREFIX . $token, $hash, self::SAFE_MODE_TOKEN_TTL);

        return $token;
    }

    /**
     * Validate and consume one-time safe mode token.
     */
    private function consume_safe_mode_token(string $token): bool {
        $sanitized = preg_replace('/[^A-Za-z0-9]/', '', $token);
        if (!is_string($sanitized) || $sanitized === '') {
            return false;
        }

        $transient_key = self::SAFE_MODE_TOKEN_PREFIX . $sanitized;
        $stored_hash = get_transient($transient_key);

        // One-time token semantics, always consume after lookup.
        delete_transient($transient_key);

        if (!is_string($stored_hash) || $stored_hash === '') {
            return false;
        }

        $expected_hash = hash_hmac('sha256', $sanitized, $this->get_safe_mode_key());

        return hash_equals($stored_hash, $expected_hash);
    }

    /**
     * Check if current user is an admin (bypass filtering).
     * Configurable per settings.
     */
    private function check_admin_bypass(): void {
        $settings = $this->get_settings();

        // Admin bypass is on by default
        $bypass_enabled = $settings['admin_bypass'] ?? true;
        if (!$bypass_enabled) {
            return;
        }

        // Check if user is logged in and is admin
        // Note: At MU loader time, user may not be available yet.
        // We use the auth cookie to detect admin early.
        if (function_exists('is_user_logged_in') && function_exists('current_user_can')) {
            if (is_user_logged_in() && current_user_can('manage_options')) {
                $this->admin_bypass = true;
                return;
            }
        }

        // Early detection via cookie (before user is resolved)
        // This is an optimization hint, not a security check
        $has_logged_in_cookie = false;
        if (defined('LOGGED_IN_COOKIE') && !empty($_COOKIE[LOGGED_IN_COOKIE])) {
            $has_logged_in_cookie = true;
        } elseif (!empty($_COOKIE) && is_array($_COOKIE)) {
            foreach ($_COOKIE as $cookie_name => $cookie_value) {
                if (!is_string($cookie_name) || $cookie_value === '') {
                    continue;
                }
                if (strpos($cookie_name, 'wordpress_logged_in_') === 0) {
                    $has_logged_in_cookie = true;
                    break;
                }
            }
        }

        if ($has_logged_in_cookie) {
            // Old behaviour (frontend fixes off): any logged-in cookie skips plugin filtering.
            // Fixed behaviour: only a non-expired cookie of a known administrator login does.
            // The cookie HMAC cannot be checked here (pluggable.php loads after plugins), so a
            // forged cookie with an admin login only gets the unfiltered plugin list; asset
            // changes, sampling and the bar still wait for the real check below.
            $this->admin_bypass_hint = class_exists('SAPM_Logic_Fixes') && SAPM_Logic_Fixes::enabled('frontend')
                ? self::cookie_names_admin_login($_COOKIE)
                : true;

            add_action('template_redirect', function () {
                if (is_user_logged_in() && current_user_can('manage_options')) {
                    $this->admin_bypass = true;
                }
            }, 1);
        }
    }

    /**
     * Asset changes and sampling are skipped for verified admins (frontend fixes on).
     */
    private function skip_reversible_layers(): bool {
        return $this->admin_bypass && class_exists('SAPM_Logic_Fixes') && SAPM_Logic_Fixes::enabled('frontend');
    }

    /**
     * Is this a page builder editor, customizer or preview request?
     * Reads only GET parameters (builder plugins are not loaded yet when plugins are filtered).
     * Always on, not behind the logic fixes switch.
     *
     * Editors and previews count only with a logged-in cookie: builders, the customizer and previews need a
     * signed-in user, so an anonymous ?elementor-preview=1 or ?preview=1 cannot force a full plugin load.
     *
     * WooCommerce API requests (?wc-ajax=, ?wc-api=, /wc-api/, ?add-to-cart=) load every plugin for anyone:
     * cart fragments, the checkout update and payment gateway callbacks run on any URL, so the page rules of
     * that URL (for example the home page) must not apply to them. The same goes for every POST: forms (checkout,
     * login, coupons, contact forms) are handled on any URL, and WordPress reads query variables from POST too.
     * A request whose page type cannot be read from its URI loads every plugin as well
     * (SAPM_URL_Map::is_ambiguous()).
     *
     * @param array|null  $query   Query parameters (defaults to $_GET)
     * @param array|null  $cookies Cookies (defaults to $_COOKIE)
     * @param string|null $uri     Request URI (defaults to REQUEST_URI)
     */
    public static function is_editor_or_preview_request(?array $query = null, ?array $cookies = null, ?string $uri = null, ?array $post = null): bool {
        if (func_num_args() === 0) {
            if (self::$full_load === null) {
                self::$full_load = self::is_editor_or_preview_request(null);
            }
            return self::$full_load;
        }
        if (defined('ALTOS_FORCE_FULL_LOAD') && ALTOS_FORCE_FULL_LOAD) {
            return true;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only detection, no state change.
        $query = $query ?? (isset($_GET) && is_array($_GET) ? $_GET : []);
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only detection, no state change.
        $post = $post ?? (isset($_POST) && is_array($_POST) ? $_POST : []);
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- only matched, never printed.
        $uri = $uri ?? (isset($_SERVER['REQUEST_URI']) && is_string($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '');
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- compared with fixed method names only.
        $method = isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD']) ? strtoupper($_SERVER['REQUEST_METHOD']) : 'GET';
        $match = $post || !in_array($method, ['GET', 'HEAD'], true) || self::is_wc_api_request($query, $uri)
            || (class_exists('SAPM_URL_Map') && SAPM_URL_Map::is_ambiguous($uri));

        if (!$match && self::has_logged_in_cookie($cookies ?? (isset($_COOKIE) && is_array($_COOKIE) ? $_COOKIE : []))) {
            if (isset($query['bricks']) && is_string($query['bricks']) && $query['bricks'] === 'run') {
                $match = true;
            } else {
                foreach (self::EDITOR_QUERY_KEYS as $key) {
                    if (!isset($query[$key])) {
                        continue;
                    }
                    $value = $query[$key];
                    if (is_array($value) || ($value !== '' && $value !== '0' && $value !== 'false')) {
                        $match = true;
                        break;
                    }
                }
            }
        }

        if (function_exists('apply_filters')) {
            /**
             * Filter: is this request a page builder editor or preview (loads every plugin)?
             *
             * @param bool  $match Detected from GET parameters
             * @param array $query GET parameters
             */
            $match = (bool) apply_filters('sapm_frontend_editor_request', $match, $query);
        }

        return $match;
    }

    /**
     * WooCommerce AJAX, API and add-to-cart requests (see is_editor_or_preview_request()).
     */
    public static function is_wc_api_request(array $query, ?string $uri = null): bool {
        foreach (['wc-ajax', 'wc-api', 'add-to-cart'] as $key) {
            if (isset($query[$key]) && $query[$key] !== '') {
                return true;
            }
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only matched, never printed.
        $uri = $uri ?? (isset($_SERVER['REQUEST_URI']) && is_string($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '');
        $path = (string) parse_url($uri, PHP_URL_PATH); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- runs before WordPress functions are loaded.
        return (bool) preg_match('#/wc-api(/|$)#i', $path);
    }

    private static function has_logged_in_cookie(array $cookies): bool {
        if (defined('LOGGED_IN_COOKIE') && !empty($cookies[LOGGED_IN_COOKIE])) {
            return true;
        }
        foreach ($cookies as $name => $value) {
            if (is_string($name) && strpos($name, 'wordpress_logged_in_') === 0 && is_string($value) && $value !== '') {
                return true;
            }
        }
        return false;
    }

    /**
     * Does a logged-in cookie name a known administrator login and is it not expired?
     * Cookie value format: login|expiration|token|hmac.
     *
     * @param array $cookies Cookies ($_COOKIE)
     */
    public static function cookie_names_admin_login(array $cookies): bool {
        $hashes = function_exists('get_option') ? get_option(self::ADMIN_LOGINS_OPTION, []) : [];
        if (!is_array($hashes) || $hashes === []) {
            return false;
        }

        foreach ($cookies as $name => $value) {
            if (!is_string($name) || !is_string($value) || strpos($name, 'wordpress_logged_in_') !== 0) {
                continue;
            }
            $parts = explode('|', $value);
            if (count($parts) !== 4 || !preg_match('/^[0-9]+$/D', $parts[1]) || (int) $parts[1] < time()) {
                continue;
            }
            if (in_array(hash('sha256', strtolower($parts[0])), $hashes, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Keep the list of administrator login hashes up to date (call from the main plugin file).
     */
    public static function register_admin_login_hooks(): void {
        foreach (['set_user_role', 'add_user_role', 'remove_user_role', 'profile_update', 'user_register', 'deleted_user', 'granted_super_admin', 'revoked_super_admin'] as $hook) {
            add_action($hook, [__CLASS__, 'refresh_admin_logins'], 20, 0);
        }
        add_action('admin_init', static function () {
            if (get_option(self::ADMIN_LOGINS_OPTION, null) === null) {
                self::refresh_admin_logins();
            }
        });
        // A page cache keeps serving HTML built with the old plugins and assets: purge it after a rule change.
        foreach (['sapm_frontend_rules', 'sapm_frontend_asset_rules', 'sapm_frontend_settings'] as $option) {
            add_action('update_option_' . $option, [__CLASS__, 'queue_page_cache_purge'], 10, 0);
            add_action('add_option_' . $option, [__CLASS__, 'queue_page_cache_purge'], 10, 0);
        }
    }

    /** @var bool A purge is queued for the end of this request. */
    private static $purge_queued = false;

    /** Purge once at the end of the request, however many rule options the save wrote. */
    public static function queue_page_cache_purge(): void {
        if (self::$purge_queued) {
            return;
        }
        self::$purge_queued = true;
        add_action('shutdown', [__CLASS__, 'purge_page_caches'], 0);
    }

    /**
     * Purge the page cache of the known cache plugins (ZiziCache, WP Rocket, LiteSpeed Cache, W3 Total Cache,
     * WP Super Cache, WP Fastest Cache, SiteGround Optimizer, Cache Enabler). Filter altos_purge_page_cache
     * (false) switches it off; the action altos_page_cache_purged lets other caches follow.
     */
    public static function purge_page_caches(): void {
        if (!apply_filters('altos_purge_page_cache', true)) {
            return;
        }
        if (class_exists('ZiziCache\Purge') && method_exists('ZiziCache\Purge', 'purge_pages')) {
            \ZiziCache\Purge::purge_pages();
        }
        if (function_exists('rocket_clean_domain')) {
            rocket_clean_domain();
        }
        if (function_exists('w3tc_flush_all')) {
            w3tc_flush_all();
        }
        if (function_exists('wp_cache_clear_cache')) {
            wp_cache_clear_cache();
        }
        if (function_exists('sg_cachepress_purge_cache')) {
            sg_cachepress_purge_cache();
        }
        do_action('litespeed_purge_all');
        do_action('wpfc_clear_all_cache');
        do_action('cache_enabler_clear_complete_cache');
        do_action('altos_page_cache_purged');
    }

    /**
     * Rebuild the hashed administrator login list (manage_options holders and super admins).
     */
    public static function refresh_admin_logins(): void {
        $logins = [];
        $users = get_users(['capability' => 'manage_options', 'fields' => ['user_login'], 'number' => 200]);
        foreach ($users as $user) {
            $logins[] = (string) $user->user_login;
        }
        if (function_exists('is_multisite') && is_multisite() && function_exists('get_super_admins')) {
            $logins = array_merge($logins, get_super_admins());
        }

        $hashes = [];
        foreach (array_unique($logins) as $login) {
            $hashes[] = hash('sha256', strtolower((string) $login));
        }
        update_option(self::ADMIN_LOGINS_OPTION, $hashes, true);
    }

    /**
     * Get safe mode key for display in admin.
     */
    public function get_safe_mode_key(): string {
        $key = get_option(self::SAFE_MODE_KEY_OPTION, '');
        if (empty($key)) {
            if (!function_exists('wp_generate_password')) {
                return ''; // Too early (MU-loader time); the key is created from the admin UI.
            }
            $key = wp_generate_password(32, false);
            update_option(self::SAFE_MODE_KEY_OPTION, $key, false);
        }
        return $key;
    }

    /**
     * Get safe mode URL for current site.
     */
    public function get_safe_mode_url(): string {
        $token = $this->generate_safe_mode_token();

        return add_query_arg([
            'sapm_safe' => '1',
            'sapm_token' => $token,
        ], home_url('/'));
    }

    // ========================================
    // Settings & Rules Management
    // ========================================

    /**
     * Load frontend rules from database.
     */
    private function load_rules(): void {
        $preview = is_object($this->core) && method_exists($this->core, 'preview_rules') ? $this->core->preview_rules('frontend') : null;
        if (is_array($preview)) {
            $this->rules = $preview;
            $this->preview = true;
            return;
        }
        $this->rules = get_option(self::RULES_OPTION_KEY, $this->get_default_rules());
    }

    /**
     * Does this request show a preview of unsaved rules (filtered also for the administrator)?
     */
    public function is_preview(): bool {
        return $this->preview;
    }

    /**
     * Load asset rules from database.
     */
    private function load_asset_rules(): void {
        $this->asset_rules = get_option(self::ASSET_RULES_OPTION_KEY, []);
    }

    /**
     * Get default frontend rules.
     */
    public static function get_default_rules(): array {
        return [
            '_global' => [
                '_mode' => 'passthrough',
                'disabled_plugins' => [],
                'enabled_plugins' => [],
            ],
        ];
    }

    /**
     * Frontend rules as save_rules() stores them: sanitize_key() context ids, a known filtering mode
     * (else passthrough) and clean plugin lists for every context.
     */
    public static function sanitize_rules(array $rules): array {
        $clean_rules = [];
        foreach ($rules as $context_id => $context_rules) {
            $context_id = sanitize_key((string) $context_id);
            if ($context_id === '') {
                continue;
            }
            $context_rules = is_array($context_rules) ? $context_rules : [];
            $clean_rules[$context_id] = [
                '_mode' => self::normalize_filter_mode((string) ($context_rules['_mode'] ?? 'passthrough')),
                'disabled_plugins' => self::sanitize_plugin_basename_list($context_rules['disabled_plugins'] ?? []),
                'enabled_plugins' => self::sanitize_plugin_basename_list($context_rules['enabled_plugins'] ?? []),
            ];
        }
        return $clean_rules;
    }

    /**
     * Save frontend rules.
     */
    public function save_rules(array $rules): bool {
        $clean_rules = self::sanitize_rules($rules);

        $this->rules = $clean_rules;
        // update_option returns false when value is unchanged - not an error
        $current = get_option(self::RULES_OPTION_KEY);
        if ($current === $clean_rules) {
            return true;
        }
        return update_option(self::RULES_OPTION_KEY, $clean_rules, false);
    }

    /**
     * Save asset rules.
     */
    public function save_asset_rules(array $rules): bool {
        $this->asset_rules = $rules;
        $current = get_option(self::ASSET_RULES_OPTION_KEY);
        if ($current === $rules) {
            return true;
        }
        return update_option(self::ASSET_RULES_OPTION_KEY, $rules, false);
    }

    /**
     * Get frontend settings.
     */
    public function get_settings(): array {
        return get_option(self::SETTINGS_OPTION_KEY, [
            'enabled' => false,                // Frontend filtering disabled by default
            'admin_bypass' => true,            // Admins bypass filtering
            'sampling_enabled' => false,       // Sampling disabled by default
            'asset_audit' => false,            // Asset audit disabled by default
            'wc_protection' => true,           // WooCommerce protection enabled
            'url_patterns' => [],              // Custom URL pattern rules
        ]);
    }

    /**
     * Save frontend settings.
     */
    public function save_settings(array $settings): bool {
        // Sanitize
        $clean = [
            'enabled' => !empty($settings['enabled']),
            'admin_bypass' => !empty($settings['admin_bypass']),
            'sampling_enabled' => !empty($settings['sampling_enabled']),
            'asset_audit' => !empty($settings['asset_audit']),
            // A missing key keeps the stored value (on by default), it must not switch the protection off.
            'wc_protection' => array_key_exists('wc_protection', $settings) ? !empty($settings['wc_protection']) : $this->is_wc_protection_enabled(),
            'url_patterns' => $this->sanitize_url_patterns($settings['url_patterns'] ?? []),
        ];

        // update_option returns false when value is unchanged - not an error
        $current = get_option(self::SETTINGS_OPTION_KEY);
        if ($current === $clean) {
            return true;
        }
        return update_option(self::SETTINGS_OPTION_KEY, $clean, false);
    }

    /**
     * Sanitize URL pattern rules.
     */
    public function sanitize_url_patterns(array $patterns): array {
        $clean = [];
        foreach ($patterns as $pattern => $context) {
            // Validate regex
            $pattern = trim($pattern);
            if ($pattern === '' || !$this->is_valid_regex_pattern($pattern)) {
                continue;
            }

            // Validate context
            $context = sanitize_key($context);
            if (isset($this->context_definitions[$context])) {
                $clean[$pattern] = $context;
            }
        }
        return $clean;
    }

    /**
     * Normalize filtering mode to a supported value.
     */
    public static function normalize_filter_mode(string $mode): string {
        $mode = sanitize_key($mode);
        if (!in_array($mode, self::ALLOWED_FILTER_MODES, true)) {
            return 'passthrough';
        }

        return $mode;
    }

    /**
     * Sanitize list of plugin basenames.
     *
     * @param mixed $plugins
     * @return string[]
     */
    public static function sanitize_plugin_basename_list($plugins): array {
        if (!is_array($plugins)) {
            return [];
        }

        $clean = [];
        foreach ($plugins as $plugin) {
            $plugin = wp_normalize_path(wp_unslash((string) $plugin));
            $plugin = sanitize_text_field($plugin);

            if ($plugin === '' || strpos($plugin, '..') !== false) {
                continue;
            }

            $clean[] = $plugin;
        }

        return array_values(array_unique($clean));
    }

    /**
     * Validate regex pattern without emitting PHP warnings.
     */
    private function is_valid_regex_pattern(string $pattern): bool {
        $had_error = false;
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Debug-only, guarded by WP_DEBUG.
        set_error_handler(static function () use (&$had_error) {
            $had_error = true;
            return true;
        });

        $result = preg_match($pattern, '');

        restore_error_handler();

        return !$had_error && $result !== false;
    }

    /**
     * Safe regex match that gracefully handles invalid patterns.
     */
    private function safe_regex_match(string $pattern, string $subject): bool {
        if (!$this->is_valid_regex_pattern($pattern)) {
            return false;
        }

        return preg_match($pattern, $subject) === 1;
    }

    // ========================================
    // Getters (for Admin UI)
    // ========================================

    /**
     * Get current frontend context ID.
     */
    public function get_current_context(): string {
        return $this->current_context;
    }

    /**
     * Get all context definitions.
     */
    public function get_context_definitions(): array {
        $this->apply_context_labels();
        return $this->context_definitions;
    }

    /**
     * Get current frontend rules.
     */
    public function get_rules(): array {
        return $this->rules;
    }

    /**
     * Get current asset rules.
     */
    public function get_asset_rules(): array {
        return $this->asset_rules;
    }

    /**
     * Whether a plugin must never be blocked in the current (early-detected) context.
     * Used by SAPM_Core for conditional rules.
     */
    public function is_plugin_protected(string $plugin): bool {
        return $this->is_protected_plugin($plugin, $this->detect_context());
    }

    /**
     * Record a plugin hidden by SAPM_Core (conditional rules) so the frontend
     * bar and drawer list it too.
     */
    public function note_disabled_plugin(string $plugin, string $reason): void {
        $this->disabled_plugins[$plugin] = $reason;
    }

    /**
     * Forget a plugin SAPM_Core loads after all (a parent kept because no dependency map exists).
     */
    public function note_enabled_plugin(string $plugin): void {
        unset($this->disabled_plugins[$plugin]);
    }

    /**
     * Plugins hidden by conditional rules in this request (they apply even when
     * admin bypass is on, so the preview must list them as well).
     */
    private function get_conditionally_disabled_list(): array {
        $list = [];
        foreach ($this->disabled_plugins as $plugin => $reason) {
            if (strpos((string) $reason, 'condition:') === 0) {
                $list[] = (string) $plugin;
            }
        }
        return $list;
    }

    /**
     * Get plugins disabled in current request.
     */
    public function get_disabled_plugins(): array {
        return $this->disabled_plugins;
    }

    /**
     * Get assets dequeued in current request.
     */
    public function get_dequeued_assets(): array {
        return $this->dequeued_assets;
    }

    /**
     * Is safe mode active?
     */
    public function is_safe_mode(): bool {
        return $this->safe_mode;
    }

    /**
     * Is admin bypass active?
     */
    public function is_admin_bypass(): bool {
        return $this->admin_bypass;
    }

    /**
     * Plugin files visitors skip on this page while admin bypass loads everything for the admin
     * (rules of the detected context plus conditional rules, no extra queries).
     */
    public function get_visitor_skipped_preview(): array {
        $rules = $this->admin_bypass ? $this->simulate_disabled_plugins($this->loader_context()) : $this->disabled_plugins;
        $skipped = [];
        foreach ($rules as $plugin => $reason) {
            if (strpos((string) $reason, 'condition:') !== 0) {
                $skipped[] = (string) $plugin;
            }
        }
        // Conditions as a signed-out visitor gets them, not the ones of this administrator.
        return array_values(array_unique(array_merge($skipped, $this->visitor_conditional_list())));
    }

    /**
     * Page type the plugin loader uses for this address (before WordPress knows a late page type such as 404),
     * the rules visitors really get; the panel shows the same.
     */
    private function loader_context(): string {
        if (!class_exists('SAPM_URL_Map')) {
            return $this->detect_context();
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- clean_uri() normalizes, only matched.
        $early = $this->resolve_uri(SAPM_URL_Map::clean_uri(wp_unslash($_SERVER['REQUEST_URI'] ?? '/')));
        return is_string($early['context'] ?? null) && $early['context'] !== '' ? $early['context'] : 'other';
    }

    /** Plugins a conditional Block hides from a signed-out visitor on this page. */
    public function visitor_conditional_list(): array {
        if (!method_exists($this->core, 'get_visitor_conditionally_disabled')) {
            return [];
        }
        $active = array_map('strval', $this->core->get_active_plugins_raw());
        return array_map('strval', array_keys($this->core->get_visitor_conditionally_disabled($active)));
    }

    // ========================================
    // AJAX: Frontend Rule Toggle
    // ========================================

    /**
     * AJAX handler for toggling a plugin rule from the frontend drawer.
     * Supports three scopes:
     *   - 'context': saves to context-level rules (sapm_frontend_rules option)
     *   - 'global':  saves to _global rules (sapm_frontend_rules option)
     *   - 'override': saves per-post/per-term override (post/term meta)
     */
    public function ajax_frontend_toggle_rule(): void {
        check_ajax_referer('sapm_frontend_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Insufficient permissions', 'altos')], 403);
        }

        // Batch of changes from the frontend panel ("changes" = JSON list of {plugin, rule_action}).
        if (isset($_POST['changes']) && self::load_panel()) {
            ALTOS_Frontend_Panel::save_batch($this);
            return;
        }

        $context = sanitize_key( wp_unslash( $_POST['context'] ?? '' ) );
        // Sanitize THEN normalise path, so any malicious bytes are stripped first.
        $plugin = wp_normalize_path( sanitize_text_field( wp_unslash( $_POST['plugin'] ?? '' ) ) );
        $action = sanitize_key( wp_unslash( $_POST['rule_action'] ?? '' ) ); // block, allow, default
        $scope  = sanitize_key( wp_unslash( $_POST['scope'] ?? 'context' ) ); // context, global, override

        if ($context === '' || $plugin === '' || strpos($plugin, '..') !== false) {
            wp_send_json_error(['message' => __('Invalid data', 'altos')], 400);
        }

        $allowed_actions = ['block', 'allow', 'default'];
        if (!in_array($action, $allowed_actions, true)) {
            wp_send_json_error(['message' => __('Invalid action', 'altos')], 400);
        }

        // A protected plugin always loads, a Block for it is refused.
        if ($action === 'block' && method_exists('SAPM_Database', 'protected_block_error') && ($protected = SAPM_Database::protected_block_error([$plugin]))) {
            wp_send_json_error(['message' => $protected->get_error_message()], 400);
        }

        // Handle per-object override scope
        if ($scope === 'override') {
            $override_type = sanitize_key( wp_unslash( $_POST['override_type'] ?? '' ) );
            $override_id   = absint( wp_unslash( $_POST['override_id'] ?? 0 ) );

            if (!in_array($override_type, ['post', 'term'], true) || $override_id <= 0) {
                wp_send_json_error(['message' => __('Invalid override target', 'altos')], 400);
            }

            $overrides = $this->get_overrides_for($override_type, $override_id);
            if (!is_array($overrides)) {
                $overrides = ['disabled_plugins' => [], 'enabled_plugins' => []];
            }
            if (!isset($overrides['disabled_plugins'])) {
                $overrides['disabled_plugins'] = [];
            }
            if (!isset($overrides['enabled_plugins'])) {
                $overrides['enabled_plugins'] = [];
            }

            if ($action === 'block') {
                if (!in_array($plugin, $overrides['disabled_plugins'], true)) {
                    $overrides['disabled_plugins'][] = $plugin;
                }
                $overrides['enabled_plugins'] = array_values(
                    array_diff($overrides['enabled_plugins'], [$plugin])
                );
            } elseif ($action === 'allow') {
                if (!in_array($plugin, $overrides['enabled_plugins'], true)) {
                    $overrides['enabled_plugins'][] = $plugin;
                }
                $overrides['disabled_plugins'] = array_values(
                    array_diff($overrides['disabled_plugins'], [$plugin])
                );
            } elseif ($action === 'default') {
                $overrides['disabled_plugins'] = array_values(
                    array_diff($overrides['disabled_plugins'], [$plugin])
                );
                $overrides['enabled_plugins'] = array_values(
                    array_diff($overrides['enabled_plugins'], [$plugin])
                );
            }

            $this->save_overrides_for($override_type, $override_id, $overrides);

            // Refresh cached overrides for simulation
            $this->override_type = $override_type;
            $this->override_id = $override_id;
            $this->current_overrides = $overrides;

            // Re-simulate
            $sim = $this->simulate_disabled_plugins();
            $rules = get_option(self::RULES_OPTION_KEY, $this->get_default_rules());
            $context_rules_new = $rules[$context] ?? [];
            $global_rules_new  = $rules['_global'] ?? [];
            $new_mode = $this->normalize_filter_mode($context_rules_new['_mode'] ?? $global_rules_new['_mode'] ?? 'passthrough');

            wp_send_json_success([
                'context'         => $context,
                'scope'           => 'override',
                'overrideType'    => $override_type,
                'overrideId'      => $override_id,
                'mode'            => $new_mode,
                'disabledPlugins' => array_keys($sim),
                'contextRules'    => $rules[$context] ?? [],
                'globalRules'     => $rules['_global'] ?? [],
                'overrides'       => $overrides,
                'allPlugins'      => $this->get_all_plugins_state($context),
            ]);
        }

        // Handle context or global scope (original behavior)
        $use_global = ($scope === 'global') || !empty($_POST['apply_global']);
        $rule_key   = $use_global ? '_global' : $context;

        $rules = get_option(self::RULES_OPTION_KEY, $this->get_default_rules());
        if (!is_array($rules)) {
            $rules = $this->get_default_rules();
        }

        // Ensure context entry exists
        if (!isset($rules[$rule_key]) || !is_array($rules[$rule_key])) {
            $rules[$rule_key] = ['_mode' => 'blacklist'];
        }

        // Get current mode
        $mode = $this->normalize_filter_mode($rules[$rule_key]['_mode'] ?? $rules['_global']['_mode'] ?? 'passthrough');

        // If mode is passthrough and we're being asked to block, auto-switch to blacklist
        if ($mode === 'passthrough' && $action === 'block') {
            $rules[$rule_key]['_mode'] = 'blacklist';
            $mode = 'blacklist';
        }

        // Apply action based on mode
        if ($action === 'block') {
            if (!isset($rules[$rule_key]['disabled_plugins'])) {
                $rules[$rule_key]['disabled_plugins'] = [];
            }
            if (!in_array($plugin, $rules[$rule_key]['disabled_plugins'], true)) {
                $rules[$rule_key]['disabled_plugins'][] = $plugin;
            }
            if (isset($rules[$rule_key]['enabled_plugins'])) {
                $rules[$rule_key]['enabled_plugins'] = array_values(
                    array_diff($rules[$rule_key]['enabled_plugins'], [$plugin])
                );
            }
        } elseif ($action === 'allow') {
            if (!isset($rules[$rule_key]['enabled_plugins'])) {
                $rules[$rule_key]['enabled_plugins'] = [];
            }
            if (!in_array($plugin, $rules[$rule_key]['enabled_plugins'], true)) {
                $rules[$rule_key]['enabled_plugins'][] = $plugin;
            }
            if (isset($rules[$rule_key]['disabled_plugins'])) {
                $rules[$rule_key]['disabled_plugins'] = array_values(
                    array_diff($rules[$rule_key]['disabled_plugins'], [$plugin])
                );
            }
        } elseif ($action === 'default') {
            if (isset($rules[$rule_key]['disabled_plugins'])) {
                $rules[$rule_key]['disabled_plugins'] = array_values(
                    array_diff($rules[$rule_key]['disabled_plugins'], [$plugin])
                );
            }
            if (isset($rules[$rule_key]['enabled_plugins'])) {
                $rules[$rule_key]['enabled_plugins'] = array_values(
                    array_diff($rules[$rule_key]['enabled_plugins'], [$plugin])
                );
            }
        }

        // Save
        $this->save_rules($rules);

        // Re-simulate to return updated data
        $this->rules = $rules;
        $sim = $this->simulate_disabled_plugins();
        $context_rules_new = $rules[$context] ?? [];
        $global_rules_new  = $rules['_global'] ?? [];
        $new_mode = $this->normalize_filter_mode($context_rules_new['_mode'] ?? $global_rules_new['_mode'] ?? 'passthrough');

        wp_send_json_success([
            'context'         => $context,
            'scope'           => $scope,
            'ruleKey'         => $rule_key,
            'mode'            => $new_mode,
            'disabledPlugins' => array_keys($sim),
            'contextRules'    => $rules[$context] ?? [],
            'globalRules'     => $rules['_global'] ?? [],
            'allPlugins'      => $this->get_all_plugins_state($context),
        ]);
    }

    /**
     * AJAX handler for resetting all per-object overrides.
     */
    public function ajax_frontend_reset_overrides(): void {
        check_ajax_referer('sapm_frontend_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Insufficient permissions', 'altos')], 403);
        }

        $override_type = sanitize_key( wp_unslash( $_POST['override_type'] ?? '' ) );
        $override_id   = absint( wp_unslash( $_POST['override_id'] ?? 0 ) );
        $context       = sanitize_key( wp_unslash( $_POST['context'] ?? '' ) );

        if (!in_array($override_type, ['post', 'term'], true) || $override_id <= 0) {
            wp_send_json_error(['message' => __('Invalid override target', 'altos')], 400);
        }

        // Delete override meta
        $this->save_overrides_for($override_type, $override_id, []);

        // Refresh cached state
        $this->override_type = $override_type;
        $this->override_id = $override_id;
        $this->current_overrides = [];

        wp_send_json_success([
            'context'    => $context,
            'allPlugins' => $context !== '' ? $this->get_all_plugins_state($context) : [],
        ]);
    }

    // ========================================
    // Admin Preview Simulation
    // ========================================

    /**
     * Get all active plugins with their current rule state for a given context.
     * Returns array suitable for frontend rule management UI.
     * Includes per-object override state information.
     *
     * @param string $context Current frontend context
     * @return array Array of {file, name, state, source, effective, protected, overrideState}
     */
    private function get_all_plugins_state(string $context): array {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $all_plugins = get_plugins();
        $active_plugins = get_option('active_plugins', []);

        $context_rules = $this->rules[$context] ?? [];
        $global_rules  = $this->rules['_global'] ?? [];
        $mode          = $this->normalize_filter_mode($context_rules['_mode'] ?? $global_rules['_mode'] ?? 'passthrough');

        $context_disabled = $context_rules['disabled_plugins'] ?? [];
        $context_enabled  = $context_rules['enabled_plugins'] ?? [];
        $global_disabled  = $global_rules['disabled_plugins'] ?? [];
        $global_enabled   = $global_rules['enabled_plugins'] ?? [];

        // Per-object overrides
        $overrides = $this->get_current_overrides();
        $override_disabled = $overrides['disabled_plugins'] ?? [];
        $override_enabled  = $overrides['enabled_plugins'] ?? [];

        $result = [];
        foreach ($active_plugins as $file) {
            $name = isset($all_plugins[$file]) ? ($all_plugins[$file]['Name'] ?? $file) : $file;
            $is_protected = $this->is_protected_plugin($file, $context);

            // Determine context-level state (without overrides)
            $state  = 'default';
            $source = 'none';

            if (in_array($file, $context_disabled, true)) {
                $state  = 'blocked';
                $source = 'context';
            } elseif (in_array($file, $context_enabled, true)) {
                $state  = 'allowed';
                $source = 'context';
            } elseif (in_array($file, $global_disabled, true)) {
                $state  = 'blocked';
                $source = 'global';
            } elseif (in_array($file, $global_enabled, true)) {
                $state  = 'allowed';
                $source = 'global';
            }

            // Determine per-object override state
            $override_state = 'default'; // no override
            if (in_array($file, $override_disabled, true)) {
                $override_state = 'blocked';
            } elseif (in_array($file, $override_enabled, true)) {
                $override_state = 'allowed';
            }

            // Compute effective state (override takes precedence)
            if ($override_state !== 'default') {
                $effective = $override_state;
            } elseif ($state === 'default') {
                $effective = ($mode === 'whitelist') ? 'blocked' : 'allowed';
            } else {
                $effective = $state;
            }

            $result[] = [
                'file'           => $file,
                'name'           => $name,
                'state'          => $state,
                'source'         => $source,
                'effective'      => $effective,
                'protected'      => $is_protected,
                'overrideState'  => $override_state,
            ];
        }

        // Sort: blocked first, then allowed, then default; within each group alphabetically
        usort($result, function ($a, $b) {
            $order = ['blocked' => 0, 'default' => 1, 'allowed' => 2];
            $diff = ($order[$a['effective']] ?? 1) - ($order[$b['effective']] ?? 1);
            if ($diff !== 0) return $diff;
            return strcasecmp($a['name'], $b['name']);
        });

        return $result;
    }

    /**
     * Simulate which plugins WOULD be disabled for non-admin visitors.
     * Used in admin preview mode to show real optimization data.
     * Includes per-object override logic.
     *
     * @return array Map of plugin => reason
     */
    private function simulate_disabled_plugins(?string $context = null): array {
        $settings = $this->get_settings();
        if (empty($settings['enabled'])) {
            return [];
        }

        $context = $context ?? $this->detect_context();
        $context_rules = $this->rules[$context] ?? [];
        $global_rules = $this->rules['_global'] ?? [];
        $mode = $this->normalize_filter_mode($context_rules['_mode'] ?? $global_rules['_mode'] ?? 'passthrough');

        if ($mode === 'passthrough') {
            return [];
        }

        // Build context-level lists
        $context_wins = self::context_rule_wins();
        $lists = self::resolve_rule_lists($global_rules, $context_rules, $context_wins);

        // Apply per-object overrides
        $resolved = $this->apply_overrides($lists['disabled'], $lists['enabled'], $mode);
        $effective_disabled = $resolved['disabled'];
        $effective_enabled = $resolved['enabled'];

        $plugins = get_option('active_plugins', []);
        $simulated = [];

        if ($mode === 'blacklist') {
            foreach ($plugins as $plugin) {
                if ($this->is_protected_plugin($plugin, $context)) {
                    continue;
                }
                if (in_array($plugin, $effective_disabled, true)) {
                    $simulated[$plugin] = 'context:' . $context;
                }
            }
        } elseif ($mode === 'whitelist') {
            if (!$context_wins && in_array('*', $effective_enabled, true)) {
                return [];
            }
            foreach ($plugins as $plugin) {
                if ($this->is_protected_plugin($plugin, $context)) {
                    continue;
                }
                if (self::rule_skips($plugin, $mode, $effective_disabled, $effective_enabled, $context_wins)) {
                    $simulated[$plugin] = 'context:' . $context;
                }
            }
        }

        // Cascade via dependencies
        if (!empty($simulated) && class_exists('SAPM_Dependencies')) {
            $deps = SAPM_Dependencies::init();
            $cascade = $deps->get_cascade_blocked(array_keys($simulated));
            foreach ($cascade as $plugin) {
                if (!isset($simulated[$plugin])) {
                    $simulated[$plugin] = 'cascade:dependency';
                }
            }
        }

        return $simulated;
    }

    /**
     * Load the frontend panel class (admin-ui), only when an administrator needs it.
     */
    private static function load_panel(): bool {
        if (!class_exists('ALTOS_Frontend_Panel', false)) {
            $file = __DIR__ . '/admin-ui/class-altos-frontend-panel.php';
            if (!is_readable($file)) {
                return false;
            }
            require_once $file;
        }
        return true;
    }

    /**
     * Enqueue the frontend panel loader for administrators (wp_enqueue_scripts).
     */
    public function maybe_enqueue_frontend_panel(): void {
        if (is_user_logged_in() && current_user_can('manage_options') && self::load_panel()) {
            ALTOS_Frontend_Panel::enqueue();
        }
    }

    /**
     * Print the frontend panel host for administrators (wp_footer).
     */
    public function maybe_render_frontend_panel(): void {
        if (is_user_logged_in() && current_user_can('manage_options') && self::load_panel()) {
            ALTOS_Frontend_Panel::render($this);
        }
    }

    /**
     * AJAX sapm_frontend_panel_data: plugin list of the frontend panel, loaded when it opens.
     */
    public function ajax_frontend_panel_data(): void {
        if (!self::load_panel()) {
            wp_send_json_error(['message' => __('Unavailable', 'altos')], 500);
        }
        ALTOS_Frontend_Panel::ajax_data($this);
    }
}
