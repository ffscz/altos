<?php
/**
 * Early URL resolver for the frontend (AUDIT L-fe1 and L-fe2, PLAN F1a #17a, F4 N3).
 *
 * Plugins are filtered before WordPress parses the request, so the frontend optimizer cannot ask WP_Query
 * which page type a URL is. This class answers the same question without WP_Query: it repeats what
 * WP::parse_request() and WP_Query::parse_query() do with the stored rewrite rules (option rewrite_rules,
 * autoloaded) and a small map built in the admin (option sapm_url_map, autoloaded): public query variables,
 * query variables of post types and taxonomies, post type archives, page paths, the static front and posts
 * pages, WooCommerce pages and endpoints, and the posts and terms that carry per-page rules.
 *
 * Request time: two autoloaded option reads, no database query, no pluggable function (it runs in the MU
 * loader phase). Whenever the answer is not certain (map missing or stale, page list incomplete, unknown
 * query variable, post IDs from the query string) resolve() returns null and the caller keeps the old
 * detection. The map is rebuilt in admin, cron, REST and WP-CLI requests only; a visitor request never
 * builds it. It is kept (autoloaded) only while the frontend optimizer and Frontend fixes are both on; Test a
 * URL may build one on demand without autoload. A fingerprint of the pages (count and last change) catches
 * page changes made outside the hooks (imports, direct writes); a daily cron event rebuilds the map anyway.
 *
 * @package SmartAdminPluginManager
 * @since 2.0.0
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('SAPM_URL_Map', false)) {
    final class SAPM_URL_Map {

        /** Option with the map (autoload yes while wanted(), no for a map built on demand). */
        public const OPTION = 'sapm_url_map';

        /** Daily rebuild of the map. */
        public const CRON_HOOK = 'altos_url_map_refresh';

        /** Most bytes of a request URI passed to the resolver. */
        public const MAX_URI = 4096;

        /** Page statuses the map knows (published pages and the ones a visitor gets a 404 for). */
        private const PAGE_STATUSES = "'publish','private','draft','pending','future'";

        /** Format version of the map. */
        public const VERSION = 1;

        /** Most pages kept in the map; with more pages, page paths are not resolved. */
        public const MAX_PAGES = 3000;

        /** Most posts and terms with per-page rules kept in the map. */
        public const MAX_OBJECTS = 2000;

        /** Query variables of class WP (used when the map was built without the WP object). */
        public const CORE_VARS = [
            'm', 'p', 'posts', 'w', 'cat', 'withcomments', 'withoutcomments', 's', 'search', 'exact', 'sentence',
            'calendar', 'page', 'paged', 'more', 'tb', 'pb', 'author', 'order', 'orderby', 'year', 'monthnum', 'day',
            'hour', 'minute', 'second', 'name', 'category_name', 'tag', 'feed', 'author_name', 'pagename', 'page_id',
            'error', 'attachment', 'attachment_id', 'subpost', 'subpost_id', 'preview', 'robots', 'favicon',
            'taxonomy', 'term', 'cpage', 'post_type', 'embed',
        ];

        /** Query variables that select one post or page (with the query variables of post types). */
        private const SINGULAR_VARS = ['p', 'page_id', 'pagename', 'name', 'attachment', 'attachment_id', 'subpost', 'subpost_id'];

        /** Plugins that serve /en/<page>/ as the page itself, often under a translated slug only they know. */
        private const VIRTUAL_TRANSLATION_PLUGINS = ['nagatapress', 'weglot', 'translatepress-multilingual'];

        /** Plugins with language directories; their translated pages are pages of their own. */
        private const LANGUAGE_PLUGINS = ['sitepress-multilingual-cms', 'polylang', 'polylang-pro', 'translatepress-multilingual'];

        /** Shortcodes, blocks and elements of Elementor and Bricks that make a page the cart, checkout or account. */
        private const WC_PAGE_CONTENT = [
            'cart' => '#\[woocommerce_cart[\s\]]|wp:woocommerce/cart\s|wp:woocommerce/classic-shortcode\s(?!\s*\{[^}]*"shortcode":"checkout")|"widgetType":"woocommerce-cart"|"name";s:\d+:"woocommerce-cart-#',
            'checkout' => '#\[woocommerce_checkout[\s\]]|wp:woocommerce/checkout\s|wp:woocommerce/classic-shortcode\s+\{[^}]*"shortcode":"checkout"|"widgetType":"woocommerce-checkout-page"|"name";s:\d+:"woocommerce-checkout-#',
            'myaccount' => '#\[woocommerce_my_account[\s\]]|"widgetType":"woocommerce-my-account"|"name";s:\d+:"woocommerce-account-#',
        ];

        /** Query variables of the WooCommerce endpoints (WC_Query::init_query_vars()). */
        public const WC_ENDPOINTS = [
            'order-pay', 'order-received', 'orders', 'view-order', 'downloads', 'edit-account', 'edit-address',
            'payment-methods', 'lost-password', 'customer-logout', 'add-payment-method', 'delete-payment-method',
            'set-default-payment-method',
        ];

        /** Product filters WooCommerce accepts on the shop page (with filter_*, query_type_* and the ones of taxonomies). */
        private const WC_FILTERS = ['min_price', 'max_price', 'rating_filter'];

        /** Taxonomies of products in a map without its own list. */
        private const WC_TAXONOMIES = ['product_cat', 'product_tag', 'product_brand'];

        /** Options whose change makes the map stale. */
        private const WATCHED_OPTIONS = [
            'permalink_structure', 'category_base', 'tag_base', 'show_on_front', 'page_on_front', 'page_for_posts',
            'rewrite_rules', 'woocommerce_permalinks', 'woocommerce_shop_page_id', 'woocommerce_cart_page_id',
            'woocommerce_checkout_page_id', 'woocommerce_myaccount_page_id', 'home',
            'nagatapress_options', 'trp_settings', 'wp_attachment_pages_enabled',
        ];

        /** Answers of the permalinks that look_up() checks. */
        private const LOOKUP_CONTEXTS = ['single_post', 'archive_category', 'attachment', 'error_404'];

        /** @var array|false|null Map of this request (false: none) */
        private static $map = null;

        /** @var array<string,array|null> Results of resolve() by URI */
        private static $memo = [];

        /** @var array|null Last URI and its answer of by_permalinks() */
        private static $last = null;

        /** @var bool Map must be rebuilt at the end of this request */
        private static $dirty = false;

        /** @var bool Hooks registered */
        private static $hooked = false;

        // -- Request time ---------------------------------------------------------------------------

        /**
         * A raw request URI for the resolver: percent-encoding kept (sanitize_text_field() would strip every
         * %XX sequence and turn /o-n%C3%A1s/ into /o-ns/), control characters removed, length capped. The
         * value is only matched against rewrite rules and the map, never printed.
         *
         * @param mixed $raw
         */
        public static function clean_uri($raw): string {
            if (!is_string($raw)) {
                return '';
            }
            $uri = (string) preg_replace('/[\x00-\x1f\x7f]/', '', $raw);
            return strlen($uri) > self::MAX_URI ? substr($uri, 0, self::MAX_URI) : $uri;
        }

        /**
         * Can WordPress show another page than the one resolve() names for this URI? With ?p= or ?name= on the
         * address of another page (or two of them, or an array) WP_Query decides between them, after index.php/
         * the path comes from PATH_INFO, and a translated slug is known only to the language plugin. A URI
         * resolve() does not see as it was sent (length, control characters, fragment, backslashes) counts as
         * well, and so does the address of a plugin's own page. Page rules must not apply to such a request.
         *
         * @param string $uri Raw request URI.
         */
        public static function is_ambiguous(string $uri): bool {
            if ($uri !== self::clean_uri($uri) || strpbrk($uri, '#\\') !== false) {
                return true;
            }
            if (stripos(rawurldecode(explode('?', $uri, 2)[0]), 'index.php/') !== false
                && strpos((string) get_option('permalink_structure', ''), 'index.php') === false) {
                return true;
            }
            // WordPress sees the home page here, a plugin shows a page of its own on it.
            $map = self::map() ?? [];
            if (!(function_exists('wp_doing_ajax') && wp_doing_ajax()) && !empty((self::by_permalinks($uri, $map) ?? [])['plugin_page'])) {
                return true;
            }
            if (empty($map['virtual']) && strpos($uri, '?') === false) {
                return false;
            }
            [$path, $get] = self::split_uri($uri, (string) get_option('home', ''));
            if (!empty($map['virtual']) && (string) $path !== '') {
                $page = self::resolve($uri);
                $unsure = $page === null || empty($map['languages']);
                if (($unsure && self::without_language($path, $map) !== null) || (($page['object'] ?? null) === null && self::on_other_domain())) {
                    return true;
                }
            }
            $public = array_flip(self::public_vars($map));
            $singular = array_flip(self::SINGULAR_VARS) + (array) ($map['pt'] ?? []);
            $selected = $path === '' ? 0 : 1;
            foreach (array_intersect_key($get, $public) as $var => $value) {
                if (is_array($value)) {
                    return true;
                }
                if ($value !== '' && isset($singular[$var])) {
                    $selected++;
                }
            }
            return $selected > 1;
        }

        /**
         * The path behind its language prefix ("en/shop" gives "shop"), null without one. Without the list of
         * languages any prefix that looks like one counts for the plugins that translate slugs.
         */
        private static function without_language(string $path, array $map): ?string {
            [$prefix, $rest] = explode('/', $path, 2) + ['', ''];
            $languages = (array) ($map['languages'] ?? []);
            $found = $languages ? in_array(strtolower($prefix), $languages, true)
                : !empty($map['virtual']) && preg_match('/^[a-z]{2}(?:[-_][a-z]{2,4})?$/i', $prefix);
            return $found ? $rest : null;
        }

        /**
         * Is this request for another domain than the one of the site (one domain per language)?
         */
        private static function on_other_domain(): bool {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- only compared with the domain of the site.
            $host = isset($_SERVER['HTTP_HOST']) && is_string($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : '';
            $bare = static function (string $host): string {
                return (string) preg_replace('/^www\.|:\d+$/', '', strtolower($host));
            };
            return $host !== '' && $bare($host) !== $bare((string) wp_parse_url((string) get_option('home', ''), PHP_URL_HOST));
        }

        /**
         * Public query variables: from the map (with post types and taxonomies), or the ones of class WP.
         */
        private static function public_vars(array $map): array {
            return isset($map['vars']) && is_array($map['vars']) ? $map['vars'] : self::CORE_VARS;
        }

        /**
         * The stored map, or null.
         */
        public static function map(): ?array {
            if (self::$map === null) {
                $map = get_option(self::OPTION, null);
                self::$map = is_array($map) ? $map : false;
            }
            return self::$map ?: null;
        }

        /**
         * An option as it is stored. Polylang and WPML answer some options in the current language, but the loader
         * runs before them, so a map built with their answers would never fit.
         *
         * @param mixed $default
         * @return mixed
         */
        private static function stored_option(string $name, $default) {
            $all = function_exists('wp_load_alloptions') ? wp_load_alloptions() : [];
            return isset($all[$name]) ? maybe_unserialize($all[$name]) : get_option($name, $default);
        }

        /**
         * Fingerprint of the settings the map depends on (autoloaded options). The WooCommerce page options are
         * read only on shops, so a site without WooCommerce never looks up options it does not have.
         */
        public static function signature(bool $wc = false): string {
            $parts = [
                (string) get_option('permalink_structure', ''),
                (string) self::stored_option('show_on_front', ''),
                (int) self::stored_option('page_on_front', 0),
                (int) self::stored_option('page_for_posts', 0),
                (string) get_option('home', ''),
            ];
            if ($wc) {
                foreach (['shop', 'cart', 'checkout', 'myaccount'] as $page) {
                    $parts[] = (int) self::stored_option('woocommerce_' . $page . '_page_id', 0);
                }
            }
            return md5(implode('|', $parts));
        }

        /**
         * Is the map there and does it fit the current settings and rewrite rules?
         */
        public static function usable(?array $map = null): bool {
            $map = $map ?? self::map();
            if (!$map || (int) ($map['v'] ?? 0) !== self::VERSION) {
                return false;
            }
            if ((string) ($map['sig'] ?? '') !== self::signature(!empty($map['wc']))) {
                return false;
            }
            $rules = self::stored_option('rewrite_rules', []);
            return (int) ($map['rules'] ?? -1) === (is_array($rules) ? count($rules) : 0);
        }

        /**
         * Does the plugin loader use the resolver (Frontend fixes on and a usable map)?
         */
        public static function active(): bool {
            return class_exists('SAPM_Logic_Fixes') && SAPM_Logic_Fixes::enabled('frontend') && self::usable();
        }

        /**
         * Page type of a request URI or URL of this site, as WP_Query would see it after "wp". The key plugin_page
         * marks the address of a plugin's own page.
         *
         * @param string $uri Path with query string ("/blog/hello/?x=1") or a full URL of this site.
         * @return array{context:string,object:?array}|null Null when the answer is not certain.
         */
        public static function resolve(string $uri): ?array {
            if (array_key_exists($uri, self::$memo)) {
                return self::$memo[$uri];
            }
            $map = self::map() ?? [];
            $result = self::by_permalinks($uri, $map);
            if (!empty($map['lookup']) && in_array($result['context'] ?? '', self::LOOKUP_CONTEXTS, true) && $result['object'] === null) {
                $result = self::look_up((string) self::split_uri($uri, (string) get_option('home', ''))[0], $map) ?? $result;
            }
            if (count(self::$memo) > 50) {
                self::$memo = [];
            }
            return self::$memo[$uri] = $result;
        }

        /** resolve() without a database query. */
        private static function by_permalinks(string $uri, array $map): ?array {
            if (!$map || !self::usable($map)) {
                return null;
            }
            if (self::$last === null || self::$last[0] !== $uri) {
                $rules = self::stored_option('rewrite_rules', []);
                self::$last = [$uri, self::resolve_with(
                    $uri,
                    $map,
                    is_array($rules) ? $rules : [],
                    (string) get_option('permalink_structure', ''),
                    (string) get_option('home', '')
                )];
            }
            return self::$last[1];
        }

        /**
         * Page type by the last part of the address, on sites where the permalinks alone do not tell it (see
         * collect_lookup()): one indexed query. Null: the answer of the permalinks stands.
         *
         * @return array{context:string,object:?array}|null
         */
        private static function look_up(string $path, array $map): ?array {
            global $wpdb;
            $path = (string) preg_replace('#/(?:page|feed)(?:/.*)?$#', '', $path);
            $slug = self::normalize_path((string) substr((string) strrchr('/' . trim($path, '/'), '/'), 1));
            if ($slug === '' || !is_object($wpdb)) {
                return null;
            }
            $found = $wpdb->get_col($wpdb->prepare(
                "SELECT DISTINCT post_type FROM {$wpdb->posts} WHERE post_name = %s AND (post_status = 'publish' OR (post_type = 'attachment' AND post_parent = 0))
                UNION SELECT tt.taxonomy FROM {$wpdb->terms} t INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id WHERE t.slug = %s AND tt.taxonomy IN ('category', 'product_cat')",
                $slug,
                $slug
            ));
            $base = trim((string) get_option('category_base', ''), '/') ?: 'category';
            if (in_array('category', (array) $found, true) && preg_match('#(?:^|/)' . preg_quote($base, '#') . '/#i', $path)) {
                return null; // the address says it is a category
            }
            $types = array_fill_keys(array_diff($map['lookup'], ['attachment', 'product']), 'single_cpt');
            $contexts = ['page' => '', 'attachment' => 'attachment', 'post' => '', 'product' => 'wc_product'] + $types + ['category' => '', 'product_cat' => 'wc_shop'];
            foreach ($contexts as $kind => $context) { // in the order WordPress decides
                $needs = $kind === 'product_cat' ? 'product' : $kind;
                if (!in_array($kind, (array) $found, true) || ($context !== '' && !in_array($needs, $map['lookup'], true))) {
                    continue;
                }
                if ($context === '') {
                    return null;
                }
                $type = $kind === 'product_cat' ? 'term' : 'post';
                $id = $map['objects'][$type][$kind][$slug] ?? null;
                return ['context' => $context, 'object' => $id ? ['type' => $type, 'id' => (int) $id] : null];
            }
            return null;
        }

        /**
         * Per-page rules of a post or term from the map (no database query).
         */
        public static function overrides(string $type, int $id): ?array {
            $map = self::map();
            $value = $map['overrides'][$type . ':' . $id] ?? null;
            return is_array($value) && $value ? $value : null;
        }

        /**
         * The resolver itself, with every input passed in (testable without WordPress).
         *
         * @param array  $map       The map (see build()).
         * @param array  $rules     Rewrite rules (regex => query).
         * @param string $structure Permalink structure.
         * @param string $home      Home URL.
         * @return array{context:string,object:?array}|null
         */
        public static function resolve_with(string $uri, array $map, array $rules, string $structure, string $home): ?array {
            [$path, $get] = self::split_uri($uri, $home);
            if ($path === null) {
                return null;
            }
            $result = self::resolve_path($path, $get, $map, $rules, $structure);
            if ($result === null || (!empty($map['virtual']) && $result['object'] === null)) {
                $rest = self::without_language($path, $map);
                if ($rest !== null) {
                    return self::resolve_path($rest, $get, ['lang' => true] + $map, $rules, $structure);
                }
            }
            return $result;
        }

        /**
         * Page type of a path relative to home (see resolve_with()).
         */
        private static function resolve_path(string $path, array $get, array $map, array $rules, string $structure): ?array {
            $perma = [];
            $error = false;
            if ($structure !== '') {
                if (strpos($structure, 'index.php') !== false || !$rules) {
                    return null; // PATH_INFO permalinks or rules not generated yet
                }
                if ($path === '0') {
                    $path = ''; // WP::parse_request() tests empty( path )
                }
                $verbose = (bool) preg_match('/^[^%]*%(?:postname|category|tag|author)%/', $structure);
                $error = true;
                $query = null;
                $matches = [];
                if ($path === '') {
                    if (isset($rules['$'])) {
                        $query = (string) $rules['$'];
                        $matches = [''];
                    }
                } else {
                    foreach ($rules as $match => $rule_query) {
                        $match = (string) $match;
                        if (!self::rule_matches($match, $path, $matches)) {
                            continue;
                        }
                        if ($verbose && preg_match('/pagename=\$matches\[([0-9]+)\]/', (string) $rule_query, $varmatch)) {
                            $page = self::page_lookup($map, (string) ($matches[(int) $varmatch[1]] ?? ''));
                            if ($page === null) {
                                return null;
                            }
                            if ($page === false) {
                                if (!empty($map['lang'])) {
                                    return null; // a language plugin may serve this path (translated slug, prefix)
                                }
                                continue;
                            }
                        }
                        $query = (string) $rule_query;
                        break;
                    }
                }
                if ($query !== null) {
                    $query = preg_replace('!^.+\?!', '', $query);
                    $query = preg_replace_callback('/\$matches\[([1-9][0-9]*)\]/', static function ($m) use ($matches) {
                        return isset($matches[(int) $m[1]]) ? urlencode($matches[(int) $m[1]]) : ''; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.urlencode_urlencode -- same encoding as WP_MatchesMapRegex.
                    }, $query);
                    parse_str((string) $query, $perma);
                    $error = false;
                } elseif ($path !== '' && !empty($map['lang'])) {
                    return null; // a language plugin may strip a language prefix later
                }
                if ($path === '') {
                    $error = false;
                }
                if (!$error) {
                    unset($get['error']); // as WP::parse_request() does once a rule matched or the path is empty
                }
            } elseif ($path !== '') {
                return null; // plain permalinks: only the front script is routed by WordPress
            }

            $vars = self::query_vars($map, $perma, $get, $error);
            if ($vars === null) {
                return null;
            }
            return self::context_from_vars($vars, $map, $structure);
        }

        /**
         * Path relative to home (trimmed, "" for the front) and the GET variables. Path null: not this site.
         *
         * @return array{0:?string,1:array}
         */
        private static function split_uri(string $uri, string $home): array {
            $uri = trim($uri);
            $hash = strpos($uri, '#');
            if ($hash !== false) {
                $uri = substr($uri, 0, $hash);
            }
            if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $uri)) {
                $host = strtolower((string) wp_parse_url($uri, PHP_URL_HOST));
                $home_host = strtolower((string) wp_parse_url($home, PHP_URL_HOST));
                if ($host === '' || ($home_host !== '' && $host !== $home_host)) {
                    return [null, []];
                }
                $query = (string) wp_parse_url($uri, PHP_URL_QUERY);
                $uri = (string) wp_parse_url($uri, PHP_URL_PATH) . ($query !== '' ? '?' . $query : '');
            }
            $parts = explode('?', $uri, 2);
            $get = [];
            if (isset($parts[1]) && $parts[1] !== '') {
                parse_str($parts[1], $get);
            }

            $path = trim($parts[0], '/');
            $home_path = trim((string) wp_parse_url($home, PHP_URL_PATH), '/');
            if ($home_path !== '') {
                $path = trim((string) preg_replace('|^' . preg_quote($home_path, '|') . '|i', '', $path), '/');
            }
            if ($path === 'index.php') {
                $path = '';
            }
            return [$path, $get];
        }

        /**
         * WP::parse_request(): try a rewrite rule on the path and on the decoded path.
         */
        private static function rule_matches(string $match, string $path, &$matches): bool {
            $matches = [];
            // A broken rule of some plugin must not end the request with a warning: the loader runs before headers
            // are sent, and a false result already means "no match".
            if (@preg_match('#^' . $match . '#', $path, $matches) === 1) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                return true;
            }
            return @preg_match('#^' . $match . '#', urldecode($path), $matches) === 1; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        }

        /**
         * Normalized page path as get_page_by_path() compares it (lower case, percent-encoded segments).
         */
        public static function normalize_path(string $path): string {
            $path = rawurlencode(urldecode($path));
            $path = str_replace(['%2F', '%20'], ['/', ' '], $path);
            return strtolower(trim($path, '/'));
        }

        /**
         * Page for a path: ['id' => int, 'hidden' => bool], false when no page has it, null when the map
         * does not list every page.
         *
         * @return array|false|null
         */
        private static function page_lookup(array $map, string $path) {
            $key = self::normalize_path($path);
            if ($key !== '' && isset($map['pages'][$key])) {
                return ['id' => (int) $map['pages'][$key], 'hidden' => false];
            }
            if ($key !== '' && isset($map['hidden'][$key])) {
                return ['id' => (int) $map['hidden'][$key], 'hidden' => true];
            }
            return empty($map['complete']) ? null : false;
        }

        /**
         * Query variables as WP::parse_request() keeps them: public ones only, GET wins over the rule,
         * a post type query variable sets post_type and name. Null when the rule sets a variable the map
         * does not know (registered after the map was built).
         */
        private static function query_vars(array $map, array $perma, array $get, bool $error): ?array {
            $public = self::public_vars($map);
            $known = array_flip($public);
            foreach (array_keys($perma) as $var) {
                if (!isset($known[$var])) {
                    return null;
                }
            }
            $post_type_vars = isset($map['pt']) && is_array($map['pt']) ? $map['pt'] : [];
            $vars = [];
            foreach ($public as $var) {
                if (isset($get[$var])) {
                    $vars[$var] = $get[$var];
                } elseif (isset($perma[$var])) {
                    $vars[$var] = $perma[$var];
                }
                if (!empty($vars[$var])) {
                    if (is_scalar($vars[$var])) {
                        $vars[$var] = (string) $vars[$var];
                    }
                    if (isset($post_type_vars[$var])) {
                        $vars['post_type'] = (string) $post_type_vars[$var];
                        $vars['name'] = $vars[$var];
                    }
                }
            }
            if (isset($vars['post_type']) && is_scalar($vars['post_type'])
                && !in_array((string) $vars['post_type'], (array) ($map['queryable'] ?? []), true)) {
                unset($vars['post_type']);
            }
            if ($error) {
                $vars['error'] = '404';
            }
            return $vars;
        }

        /**
         * WP_Query::parse_query() flags, then the page type in the order of the detectors of
         * SAPM_Frontend::define_contexts() (Frontend fixes on).
         *
         * @return array{context:string,object:?array}|null
         */
        public static function context_from_vars(array $q, array $map, string $structure = ''): ?array {
            $s = static function (string $key) use ($q): string {
                return isset($q[$key]) && is_scalar($q[$key]) ? trim((string) $q[$key]) : '';
            };
            $f = [
                'single' => false, 'page' => false, 'attachment' => false, 'search' => false, 'date' => false,
                'category' => false, 'tag' => false, 'tax' => false, 'author' => false, 'pta' => false,
                'feed' => false, 'home' => false, '404' => false,
            ];
            $taxonomies = [];
            $language = !empty($map['lang']) && isset($q['lang']); // selects the language, never the page type
            if ($language) {
                unset($q['lang']);
            }
            $error = $s('error') === '404';

            $p = $s('p');
            if ((int) $p < 0) {
                $error = true;
                $p = '';
            }
            $page_id = self::uint($s('page_id'));
            $attachment = $s('attachment') !== '' ? $s('attachment') : $s('subpost');
            $attachment_id = self::uint($s('attachment_id') !== '' ? $s('attachment_id') : $s('subpost_id'));
            $name = $s('name');
            $pagename = $s('pagename');
            $special = !empty($q['robots']) || !empty($q['favicon']) || !empty($q['sitemap']);

            if ($attachment !== '' || $attachment_id > 0) {
                $f['single'] = $f['attachment'] = true;
            } elseif ($name !== '') {
                $f['single'] = true;
            } elseif ((int) $p > 0) {
                return null; // post type of an ID is not known without a query
            } elseif ($pagename !== '' || $page_id > 0) {
                $f['page'] = true;
            } else {
                if (isset($q['s'])) {
                    $f['search'] = true;
                }
                foreach (['second', 'minute', 'hour'] as $unit) {
                    if ($s($unit) !== '') {
                        $f['date'] = true;
                    }
                }
                $year = self::uint($s('year'));
                $month = self::uint($s('monthnum'));
                $day = self::uint($s('day'));
                if ($day && !$f['date']) {
                    if ($month && $year && !checkdate($month, $day, $year)) {
                        $error = true;
                    } else {
                        $f['date'] = true;
                    }
                }
                if ($month && !$f['date']) {
                    if ($month > 12) {
                        $error = true;
                    } else {
                        $f['date'] = true;
                    }
                }
                if ($year || preg_replace('|[^0-9]|', '', $s('m')) !== '' || self::uint($s('w'))) {
                    $f['date'] = true;
                }

                foreach ((array) ($map['tax'] ?? []) as $var => $taxonomy) {
                    if ($taxonomy !== 'post_tag' && !empty($q[$var])) {
                        $taxonomies[(string) $taxonomy] = is_scalar($q[$var]) ? (string) $q[$var] : '';
                    }
                }
                // Only excluded categories (cat=-3) are no category archive.
                if (max(array_map('intval', explode(',', (string) preg_replace('|[^0-9,-]|', '', $s('cat'))))) > 0) {
                    $taxonomies['category'] = $taxonomies['category'] ?? '';
                }
                if ($s('tag') !== '' || self::uint($s('tag_id'))) {
                    $taxonomies['post_tag'] = $s('tag');
                }
                if ($s('taxonomy') !== '' && $s('term') !== '' && in_array($s('taxonomy'), (array) ($map['tax_names'] ?? []), true)) {
                    $taxonomies[$s('taxonomy')] = $s('term');
                }
                foreach (array_keys($taxonomies) as $taxonomy) {
                    $key = $taxonomy === 'category' ? 'category' : ($taxonomy === 'post_tag' ? 'tag' : 'tax');
                    $f[$key] = true;
                }

                $author = preg_replace('|[^0-9,-]|', '', $s('author'));
                if (($author !== '' && $author !== '0') || $s('author_name') !== '') {
                    $f['author'] = true;
                }
                $post_type = $s('post_type');
                if ($post_type !== '' && in_array($post_type, (array) ($map['archives'] ?? []), true)) {
                    $f['pta'] = true;
                }
            }
            $archive = $f['pta'] || $f['date'] || $f['author'] || $f['category'] || $f['tag'] || $f['tax'];
            $f['feed'] = $s('feed') !== '';
            $singular = $f['single'] || $f['page'] || $f['attachment'];

            if (!($singular || $archive || $f['search'] || $f['feed'] || $s('tb') !== '' || $special)) {
                $f['home'] = true;
            }

            $front = (array) ($map['front'] ?? []);
            $show_page = ($front['show'] ?? 'posts') === 'page';
            $front_id = (int) ($front['front'] ?? 0);
            $posts_id = (int) ($front['posts'] ?? 0);
            $queried = 0;
            $missing = false;
            $translated_front = false;

            if ($f['home'] && $show_page && $front_id > 0) {
                $keys = $q;
                if (isset($keys['pagename']) && $keys['pagename'] === '') {
                    unset($keys['pagename']);
                }
                unset($keys['embed']);
                if (!empty($map['wc'])) {
                    unset($keys['orderby']); // WC_Query::pre_get_posts() keeps the front page then
                    if ($front_id === (int) ($map['wc']['shop'] ?? 0) || isset($map['wc']['pages']['shop'][$front_id])) {
                        // The shop as the home page keeps it with product filters too.
                        $filters = array_flip(array_merge(self::WC_FILTERS, (array) ($map['wc']['filters'] ?? [])));
                        $keys = array_filter(array_diff_key($keys, $filters), static function ($key): bool {
                            return !preg_match('/^(?:filter|query_type)_/', (string) $key);
                        }, ARRAY_FILTER_USE_KEY);
                    }
                }
                if (!array_diff(array_keys($keys), ['preview', 'page', 'paged', 'cpage'])) {
                    $f['page'] = true;
                    $f['home'] = false;
                    $page_id = $front_id;
                    $translated_front = $language; // same page type, but a page with another ID
                }
            }
            if ($pagename !== '') {
                $page = self::page_lookup($map, $pagename);
                if ($page === null || ($page === false && !empty($map['lang']))) {
                    return null;
                }
                if ($page === false || $page['hidden']) {
                    $missing = true; // WP::handle_404() for visitors
                } else {
                    $queried = $page['id'];
                }
            } elseif ($page_id > 0) {
                if ($page_id !== $front_id && $page_id !== $posts_id && !in_array($page_id, array_map('intval', (array) ($map['pages'] ?? [])), true)) {
                    return null; // not a published page the map knows
                }
                $queried = $page_id;
            }
            if ($show_page && $queried > 0 && $queried === $posts_id) {
                $f['page'] = false;
                $f['home'] = true;
            }
            $singular = $f['single'] || $f['page'] || $f['attachment'];

            if ($error || $missing) {
                $f = array_map(static function () {
                    return false;
                }, $f);
                $f['404'] = true;
                $singular = false;
                $taxonomies = [];
            }

            $single_type = $f['single'] && !$f['attachment'] ? ($s('post_type') !== '' ? $s('post_type') : 'post') : '';
            $object = null;
            if ($f['page'] && $queried > 0 && !$translated_front) {
                $object = ['type' => 'post', 'id' => $queried];
            } elseif ($single_type !== '' && $name !== '') {
                $id = $map['objects']['post'][$single_type][self::normalize_path($name)] ?? null;
                $object = $id ? ['type' => 'post', 'id' => (int) $id] : null;
            } elseif (count($taxonomies) === 1 && !$f['pta'] && !$f['author'] && !$f['date']) {
                $taxonomy = (string) array_key_first($taxonomies);
                $slug = self::normalize_path((string) $taxonomies[$taxonomy]);
                $slug = basename($slug);
                $id = $slug !== '' ? ($map['objects']['term'][$taxonomy][$slug] ?? null) : null;
                $object = $id ? ['type' => 'term', 'id' => (int) $id] : null;
            }

            $is_page = static function (int $id) use ($f, $queried): bool {
                return $id > 0 && $f['page'] && $queried === $id;
            };
            $context = 'other';
            $wc = isset($map['wc']) && is_array($map['wc']) ? $map['wc'] : null;
            $is_wc_page = static function (string $page) use ($is_page, $f, $queried, $wc): bool {
                return $is_page((int) ($wc[$page] ?? 0)) || ($f['page'] && isset($wc['pages'][$page][$queried]));
            };
            // The address of a plugin's own page (a forum profile, a PDF, a vendor store, the reviews of an order): no
            // page type of WordPress, so no page rules apply (is_ambiguous()), although WP_Query alone would call it home.
            $plugin_page = ($f['home'] && array_filter(array_diff_key($q, array_flip(self::CORE_VARS)))) || $s('review-order') !== '';
            $endpoint = false;
            if ($wc) {
                foreach ((array) ($wc['endpoints'] ?? []) as $var) {
                    if (isset($q[$var])) {
                        $endpoint = true;
                        break;
                    }
                }
            }
            $front_page = ($show_page && $front_id > 0 && $is_page($front_id)) || (!$show_page && $f['home']);

            if ($wc && $is_wc_page('checkout') && !$endpoint) {
                $context = 'wc_checkout';
            } elseif ($wc && $is_wc_page('cart')) {
                $context = 'wc_cart';
            } elseif ($wc && $is_wc_page('myaccount')) {
                $context = 'wc_account';
            } elseif ($wc && $single_type === 'product') {
                $context = 'wc_product';
            } elseif ($wc && (($f['pta'] && $s('post_type') === 'product') || $is_wc_page('shop')
                || array_intersect_key($taxonomies, array_flip((array) ($wc['tax'] ?? self::WC_TAXONOMIES))))) {
                $context = 'wc_shop';
            } elseif ($wc && $endpoint) {
                $context = 'wc_endpoint';
            } elseif ($plugin_page) {
                $context = 'other';
            } elseif ($front_page || $f['home']) {
                $context = 'homepage';
            } elseif ($f['search']) {
                $context = 'search';
            } elseif ($f['404']) {
                $context = 'error_404';
            } elseif ($single_type === 'post') {
                $context = 'single_post';
            } elseif ($f['page']) {
                $context = 'single_page';
            } elseif ($singular && !$f['attachment'] && !in_array($single_type, ['post', 'page', 'product'], true)) {
                $context = 'single_cpt';
            } elseif ($f['attachment']) {
                $context = 'attachment';
            } elseif ($f['category']) {
                $context = 'archive_category';
            } elseif ($f['tag']) {
                $context = 'archive_tag';
            } elseif ($f['author']) {
                $context = 'archive_author';
            } elseif ($f['date']) {
                $context = 'archive_date';
            } elseif ($f['pta']) {
                $context = 'archive_cpt';
            } elseif ($f['tax']) {
                $context = 'archive_taxonomy';
            } elseif ($f['feed']) {
                $context = 'feed';
            }

            return ['context' => $context, 'object' => $object] + ($plugin_page && $context === 'other' ? ['plugin_page' => true] : []);
        }

        // -- Building (admin, cron, REST, WP-CLI) -----------------------------------------------------

        /**
         * Register the hooks that keep the map current. Called from altos.php on every request; the hooks
         * only mark the map stale, building happens at shutdown of admin, cron, REST and WP-CLI requests.
         */
        public static function register_hooks(): void {
            if (self::$hooked) {
                return;
            }
            self::$hooked = true;
            foreach (self::WATCHED_OPTIONS as $option) {
                add_action('update_option_' . $option, [self::class, 'invalidate'], 10, 0);
                add_action('add_option_' . $option, [self::class, 'invalidate'], 10, 0);
                add_action('delete_option_' . $option, [self::class, 'invalidate'], 10, 0);
            }
            add_action('activated_plugin', [self::class, 'invalidate'], 10, 0);
            add_action('deactivated_plugin', [self::class, 'invalidate'], 10, 0);
            add_action('save_post', [self::class, 'on_post_change'], 10, 1);
            add_action('before_delete_post', [self::class, 'on_post_change'], 10, 1);
            add_action('trashed_post', [self::class, 'on_post_change'], 10, 1);
            add_action('untrashed_post', [self::class, 'on_post_change'], 10, 1);
            add_action('edited_term', [self::class, 'on_term_change'], 10, 1);
            add_action('delete_term', [self::class, 'on_term_change'], 10, 1);
            foreach (['added', 'updated', 'deleted'] as $verb) {
                add_action($verb . '_post_meta', [self::class, 'on_meta_change'], 10, 3);
                add_action($verb . '_term_meta', [self::class, 'on_meta_change'], 10, 3);
            }
            add_action('admin_init', [self::class, 'maybe_build']);
            add_action('wp_loaded', [self::class, 'maybe_build_in_cron']);
            add_action(self::CRON_HOOK, [self::class, 'daily_refresh']);
        }

        /**
         * Is the map kept up to date? The resolver needs the frontend optimizer and Frontend fixes on. With the
         * fixes off (sites updated from 1.x) a shop still needs the list of its WooCommerce pages, so that the
         * protection knows a translated or a second checkout.
         */
        public static function wanted(): bool {
            $settings = get_option('sapm_frontend_settings', []);
            if (!is_array($settings) || empty($settings['enabled']) || !class_exists('SAPM_Logic_Fixes')) {
                return false;
            }
            return SAPM_Logic_Fixes::enabled('frontend') || (string) get_option('woocommerce_db_version', '') !== '';
        }

        /**
         * Mark the map stale; it is rebuilt (or dropped) at shutdown.
         */
        public static function invalidate(): void {
            self::$memo = [];
            self::$last = null;
            if (!self::$dirty) {
                self::$dirty = true;
                add_action('shutdown', [self::class, 'flush'], 5);
            }
        }

        /**
         * A page, or a post with per-page rules, changed.
         *
         * @param int $post_id
         */
        public static function on_post_change($post_id): void {
            $post_id = (int) $post_id;
            $map = self::map();
            if (isset($map['overrides']['post:' . $post_id]) || (function_exists('get_post_type') && get_post_type($post_id) === 'page')) {
                self::invalidate();
            }
        }

        /**
         * A term with per-page rules changed.
         *
         * @param int $term_id
         */
        public static function on_term_change($term_id): void {
            $map = self::map();
            if (isset($map['overrides']['term:' . (int) $term_id])) {
                self::invalidate();
            }
        }

        /**
         * Per-page rules were added, changed or removed.
         *
         * @param mixed $meta_id
         * @param mixed $object_id
         * @param mixed $meta_key
         */
        public static function on_meta_change($meta_id, $object_id, $meta_key): void {
            if ($meta_key === self::override_key()) {
                self::invalidate();
            }
        }

        /**
         * Rebuild a stale map at shutdown where building is allowed.
         */
        public static function flush(): void {
            if (!self::$dirty) {
                return;
            }
            self::$dirty = false;
            // A visitor request never writes: usable() notices changed settings or rules, and the next admin
            // or cron request rebuilds the map.
            if (!self::can_build()) {
                return;
            }
            if (!self::wanted()) {
                self::drop(); // a map built on demand by Test a URL is stale now
                return;
            }
            if (self::can_collect()) {
                self::rebuild();
            }
        }

        /**
         * Build the map in the admin (and cron) when it is missing or stale and schedule the daily rebuild;
         * drop an autoloaded map and the schedule when the map is not wanted.
         */
        public static function maybe_build(): void {
            if (!self::wanted()) {
                $map = self::map();
                if ($map !== null && ($map['auto'] ?? true) !== false) {
                    self::drop();
                }
                self::unschedule();
                return;
            }
            self::schedule();
            $map = self::map();
            $incomplete = (!isset($map['lookup']) || !empty($map['partial'])) && !self::plugins_skipped_now(); // of 2.0.3 or older, or see build()
            if (!self::usable() || $incomplete || ($map['auto'] ?? true) === false) { // or missing, stale, built on demand
                if (self::can_collect()) {
                    self::rebuild();
                }
                return;
            }
            // Pages changed outside the hooks (import, direct database write, search-replace)? Checked in WP-Cron and
            // on the screens where that is likely (the page list, importers, ALTOS), not on every admin page.
            if (self::fingerprint_screen() && self::pages_changed() && self::can_collect()) {
                self::rebuild();
            }
        }

        private static function fingerprint_screen(): bool {
            if (function_exists('wp_doing_cron') && wp_doing_cron()) {
                return true;
            }
            if (function_exists('wp_doing_ajax') && wp_doing_ajax()) {
                return false; // the heartbeat would run the query every minute
            }
            $pagenow = (string) ($GLOBALS['pagenow'] ?? '');
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen check.
            $get = static function (string $key): string { return isset($_GET[$key]) && is_string($_GET[$key]) ? sanitize_key(wp_unslash($_GET[$key])) : ''; };
            if ($pagenow === 'edit.php') {
                return $get('post_type') === 'page';
            }
            return $pagenow === 'import.php' || (in_array($pagenow, ['admin.php', 'tools.php'], true) && strpos($get('page'), 'altos') === 0);
        }

        /**
         * Test a URL on the Frontend page: when the map is not kept (optimizer or Frontend fixes off), build
         * one on demand without autoload, or rebuild it when it no longer fits.
         */
        public static function prepare_on_demand(): void {
            if (self::wanted()) {
                return; // kept current by maybe_build()
            }
            if ((!self::usable() || self::pages_changed()) && self::can_collect()) {
                self::rebuild(false);
            }
        }

        /**
         * Cron: rebuild the map once a day (catches changes no hook and no fingerprint noticed).
         */
        public static function daily_refresh(): void {
            if (!self::wanted()) {
                self::unschedule();
                return;
            }
            if (self::can_collect()) {
                self::rebuild();
            }
        }

        /**
         * Do the pages differ from the ones the map was built with?
         */
        public static function pages_changed(): bool {
            global $wpdb;
            $map = self::map();
            if ($map === null || !is_object($wpdb)) {
                return false;
            }
            return (string) ($map['fp'] ?? '') !== self::pages_fingerprint($wpdb);
        }

        /**
         * Count and last change of the pages the map lists, one prepared query.
         *
         * @param object $wpdb
         */
        private static function pages_fingerprint($wpdb): string {
            if (!is_object($wpdb) || !method_exists($wpdb, 'get_row')) {
                return '';
            }
            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT COUNT(*) AS n, MAX(post_modified_gmt) AS m FROM {$wpdb->posts} WHERE post_type = %s AND post_status IN (" . self::PAGE_STATUSES . ')', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- PAGE_STATUSES is a constant list of literals.
                'page'
            ), ARRAY_A);
            return is_array($row) ? (int) ($row['n'] ?? 0) . '|' . (string) ($row['m'] ?? '') : '';
        }

        /**
         * Delete the stored map.
         */
        private static function drop(): void {
            if (self::map() !== null) {
                delete_option(self::OPTION);
            }
            self::$map = false;
            self::$memo = [];
            self::$last = null;
        }

        private static function schedule(): void {
            if (function_exists('wp_next_scheduled') && function_exists('wp_schedule_event') && !wp_next_scheduled(self::CRON_HOOK)) {
                wp_schedule_event(time() + 86400, 'daily', self::CRON_HOOK);
            }
        }

        /**
         * Remove the daily rebuild (also on deactivation and uninstall).
         */
        public static function unschedule(): void {
            if (function_exists('wp_next_scheduled') && function_exists('wp_clear_scheduled_hook') && wp_next_scheduled(self::CRON_HOOK)) {
                wp_clear_scheduled_hook(self::CRON_HOOK);
            }
        }

        /**
         * Same for cron requests (sites where nobody opens the admin for a while).
         */
        public static function maybe_build_in_cron(): void {
            if (function_exists('wp_doing_cron') && wp_doing_cron()) {
                self::maybe_build();
            }
        }

        /**
         * Requests that may build the map: everything is registered (after wp_loaded) and it is not a visitor
         * page view.
         */
        private static function can_build(): bool {
            if (!function_exists('did_action') || !did_action('wp_loaded')) {
                return false;
            }
            return is_admin()
                || (function_exists('wp_doing_cron') && wp_doing_cron())
                || (defined('WP_CLI') && WP_CLI)
                || (defined('REST_REQUEST') && REST_REQUEST)
                || (defined('XMLRPC_REQUEST') && XMLRPC_REQUEST);
        }

        /**
         * A first map needs every plugin loaded (their post types and query variables); later maps keep the
         * registrations of the previous one for plugins skipped in this request.
         */
        private static function can_collect(): bool {
            return !self::plugins_skipped_now() || self::map() !== null;
        }

        /**
         * Build and store the map. Returns the stored map.
         *
         * @param bool $autoload False for a map built on demand (the loader does not use it).
         */
        public static function rebuild(bool $autoload = true): array {
            $map = self::build();
            $map['auto'] = $autoload;
            update_option(self::OPTION, $map, $autoload);
            self::$map = $map;
            self::$memo = [];
            self::$last = null;
            return $map;
        }

        private static function override_key(): string {
            return class_exists('SAPM_Frontend', false) ? SAPM_Frontend::OVERRIDE_META_KEY : '_sapm_frontend_overrides';
        }

        /**
         * Collect the map from the registered post types, taxonomies and query variables and the database.
         */
        public static function build(): array {
            global $wp, $wpdb;
            $previous = get_option(self::OPTION, null);
            $previous = is_array($previous) && (int) ($previous['v'] ?? 0) === self::VERSION ? $previous : [];

            $vars = isset($wp) && is_object($wp) && isset($wp->public_query_vars) && is_array($wp->public_query_vars)
                ? $wp->public_query_vars : self::CORE_VARS;
            $vars = (array) apply_filters('query_vars', $vars); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter, as WP::parse_request() applies it.

            $pt = [];
            $queryable = [];
            $archives = [];
            foreach (get_post_types([], 'objects') as $name => $type) {
                if (!empty($type->publicly_queryable)) {
                    $queryable[] = (string) $name;
                    if (!empty($type->has_archive)) {
                        $archives[] = (string) $name;
                    }
                }
                if (is_post_type_viewable($type) && !empty($type->query_var)) {
                    $pt[(string) $type->query_var] = (string) $name;
                }
            }
            $tax = [];
            $tax_names = [];
            foreach (get_taxonomies([], 'objects') as $name => $taxonomy) {
                if (empty($taxonomy->publicly_queryable)) {
                    continue;
                }
                $tax_names[] = (string) $name;
                if (!empty($taxonomy->query_var)) {
                    $tax[(string) $taxonomy->query_var] = (string) $name;
                }
            }

            // On an admin screen where ALTOS skipped plugins, their post types and query variables are missing:
            // keep the ones of the previous map.
            if ($previous && self::plugins_skipped_now()) {
                $vars = array_merge($vars, (array) ($previous['vars'] ?? []));
                $pt += (array) ($previous['pt'] ?? []);
                $tax += (array) ($previous['tax'] ?? []);
                $queryable = array_merge($queryable, (array) ($previous['queryable'] ?? []));
                $archives = array_merge($archives, (array) ($previous['archives'] ?? []));
                $tax_names = array_merge($tax_names, (array) ($previous['tax_names'] ?? []));
            }

            $fp = self::pages_fingerprint($wpdb);
            [$pages, $hidden, $complete] = self::collect_pages($wpdb);
            [$objects, $overrides] = self::collect_overrides($wpdb, $previous);

            $rules = self::stored_option('rewrite_rules', []);
            $wc = self::collect_wc($wpdb, $previous);
            $folders = array_map(static function ($plugin): string {
                return explode('/', (string) $plugin, 2)[0];
            }, self::active_plugins());
            $lang = (bool) array_intersect(self::LANGUAGE_PLUGINS, $folders);
            $languages = self::collect_languages($folders);
            if (!$languages && self::plugins_skipped_now()) {
                $languages = (array) ($previous['languages'] ?? []);
            }
            $map = [
                'v' => self::VERSION,
                'sig' => self::signature($wc !== null),
                'rules' => is_array($rules) ? count($rules) : 0,
                'vars' => array_values(array_unique(array_map('strval', $vars))),
                'pt' => $pt,
                'queryable' => array_values(array_unique($queryable)),
                'archives' => array_values(array_unique($archives)),
                'tax' => $tax,
                'tax_names' => array_values(array_unique($tax_names)),
                'front' => [
                    'show' => (string) self::stored_option('show_on_front', 'posts'),
                    'front' => (int) self::stored_option('page_on_front', 0),
                    'posts' => (int) self::stored_option('page_for_posts', 0),
                ],
                'wc' => $wc,
                'pages' => $pages,
                'hidden' => $hidden,
                'complete' => $complete,
                'fp' => $fp,
                'objects' => $objects,
                'overrides' => $overrides,
                'lang' => $lang || defined('ICL_SITEPRESS_VERSION') || defined('POLYLANG_VERSION') || class_exists('TRP_Translate_Press', false),
                'virtual' => (bool) array_intersect(self::VIRTUAL_TRANSLATION_PLUGINS, $folders),
                'languages' => $languages,
                // Made from a map without languages while plugins (maybe the language plugin) are skipped.
                'partial' => self::plugins_skipped_now() && (!isset($previous['lookup']) || !empty($previous['partial'])),
            ];
            $map['lookup'] = self::collect_lookup($wpdb, $map, (array) ($previous['lookup'] ?? []));
            return $map;
        }

        /**
         * What the permalinks of this site do not tell: products, product categories or posts of another type
         * without their base in the address (a permalink plugin), and pages of media files that belong to no post.
         *
         * @param object   $wpdb
         * @param string[] $previous
         * @return string[] attachment, product and names of other post types
         */
        private static function collect_lookup($wpdb, array $map, array $previous): array {
            $structure = (string) get_option('permalink_structure', '');
            if ($structure === '' || !is_object($wpdb)) {
                return [];
            }
            $lookup = [];
            if (get_option('wp_attachment_pages_enabled') && $wpdb->get_var($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_parent = 0 LIMIT 1", 'attachment'))) {
                $lookup[] = 'attachment';
            }
            if (self::plugins_skipped_now()) { // the permalink plugin may be one of them
                return array_merge($lookup, array_values(array_diff($previous, ['attachment'])));
            }
            $rules = (array) self::stored_option('rewrite_rules', []);
            $home = (string) get_option('home', '');
            $unclear = static function ($url) use ($map, $rules, $structure, $home): bool {
                $result = is_string($url) && $url !== '' ? self::resolve_with($url, $map, $rules, $structure, $home) : null;
                return in_array($result['context'] ?? '', self::LOOKUP_CONTEXTS, true);
            };
            $link = static function (string $type) use ($wpdb) {
                $id = (int) $wpdb->get_var($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish' LIMIT 1", $type));
                return $id ? get_permalink($id) : '';
            };
            if ($map['wc'] !== null) {
                $category = (int) $wpdb->get_var($wpdb->prepare("SELECT term_id FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s LIMIT 1", 'product_cat'));
                if ($unclear($link('product')) || $unclear($category ? get_term_link($category, 'product_cat') : '')) {
                    $lookup[] = 'product';
                }
            }
            foreach (array_diff((array) $map['queryable'], ['post', 'page', 'attachment', 'product']) as $type) {
                if ($unclear($link((string) $type))) {
                    $lookup[] = (string) $type;
                }
            }
            return $lookup;
        }

        /**
         * Did ALTOS skip plugins in this request (their registrations are then missing)?
         */
        private static function plugins_skipped_now(): bool {
            if (!class_exists('SAPM_Core', false) || !method_exists('SAPM_Core', 'init')) {
                return false;
            }
            $core = SAPM_Core::init();
            return method_exists($core, 'get_disabled_this_request') && (array) $core->get_disabled_this_request() !== [];
        }

        /**
         * Paths of all pages: published ones and the ones a visitor gets a 404 for (draft, pending, future,
         * private). With more than MAX_PAGES pages none are kept and page paths stay unresolved.
         *
         * @return array{0:array,1:array,2:bool}
         */
        private static function collect_pages($wpdb): array {
            if (!is_object($wpdb)) {
                return [[], [], false];
            }
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT ID, post_name, post_parent, post_status FROM {$wpdb->posts} WHERE post_type = %s AND post_status IN (" . self::PAGE_STATUSES . ') LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- PAGE_STATUSES is a constant list of literals.
                'page',
                self::MAX_PAGES + 1
            ), ARRAY_A);
            if (!is_array($rows) || count($rows) > self::MAX_PAGES) {
                return [[], [], false];
            }
            $by_id = [];
            foreach ($rows as $row) {
                $by_id[(int) $row['ID']] = $row;
            }
            $pages = [];
            $hidden = [];
            foreach ($by_id as $id => $row) {
                $segments = [];
                $node = $row;
                $guard = 0;
                while ($node && $guard++ < 50) {
                    array_unshift($segments, (string) $node['post_name']);
                    $parent = (int) $node['post_parent'];
                    $node = $parent > 0 ? ($by_id[$parent] ?? null) : null;
                    if ($parent > 0 && $node === null) {
                        $segments = []; // parent is not a page we know (trashed): no reachable path
                    }
                }
                $path = strtolower(implode('/', array_filter($segments, 'strlen')));
                if ($path === '' || !$segments) {
                    continue;
                }
                if ($row['post_status'] === 'publish') {
                    $pages[$path] = $id;
                } else {
                    $hidden[$path] = $id;
                }
            }
            return [$pages, $hidden, true];
        }

        /**
         * Posts and terms with per-page rules: their slugs (to identify them from a URL) and the rules.
         *
         * @return array{0:array,1:array}
         */
        private static function collect_overrides($wpdb, array $previous): array {
            $objects = ['post' => [], 'term' => []];
            $overrides = [];
            if (!is_object($wpdb)) {
                return [$objects, $overrides];
            }
            $key = self::override_key();
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT p.ID, p.post_name, p.post_type, p.post_parent, m.meta_value FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = %s AND p.post_status = 'publish' LIMIT %d",
                $key,
                self::MAX_OBJECTS
            ), ARRAY_A);
            foreach ((array) $rows as $row) {
                $value = self::override_value($row['meta_value'] ?? '');
                if (!$value) {
                    continue;
                }
                $id = (int) $row['ID'];
                $type = (string) $row['post_type'];
                $slug = (string) $row['post_name'];
                if ((int) $row['post_parent'] > 0 && function_exists('is_post_type_hierarchical') && is_post_type_hierarchical($type) && function_exists('get_page_uri')) {
                    $slug = (string) get_page_uri($id);
                }
                if ($type !== 'page' && $slug !== '') {
                    $objects['post'][$type][self::normalize_path($slug)] = $id;
                }
                $overrides['post:' . $id] = $value;
            }
            if (!empty($wpdb->termmeta)) {
                $rows = $wpdb->get_results($wpdb->prepare(
                    "SELECT t.term_id, t.slug, tt.taxonomy, m.meta_value FROM {$wpdb->termmeta} m INNER JOIN {$wpdb->terms} t ON t.term_id = m.term_id INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id WHERE m.meta_key = %s LIMIT %d",
                    $key,
                    self::MAX_OBJECTS
                ), ARRAY_A);
                foreach ((array) $rows as $row) {
                    $value = self::override_value($row['meta_value'] ?? '');
                    if (!$value) {
                        continue;
                    }
                    $id = (int) $row['term_id'];
                    $objects['term'][(string) $row['taxonomy']][strtolower((string) $row['slug'])] = $id;
                    $overrides['term:' . $id] = $value;
                }
            }
            return [$objects, $overrides];
        }

        /**
         * Stored per-page rules as two plugin lists, or null when empty.
         *
         * @param mixed $raw Serialized meta value.
         */
        private static function override_value($raw): ?array {
            $value = function_exists('maybe_unserialize') ? maybe_unserialize($raw) : $raw;
            if (!is_array($value)) {
                return null;
            }
            $out = [];
            foreach (['disabled_plugins', 'enabled_plugins'] as $list) {
                $plugins = array_values(array_filter(array_map('strval', (array) ($value[$list] ?? [])), 'strlen'));
                if ($plugins) {
                    $out[$list] = $plugins;
                }
            }
            return $out ?: null;
        }

        /**
         * Languages as they stand in the addresses ("en", "pt-br", "english"). Polylang answers the WPML filter too.
         *
         * @param string[] $folders Folders of the active plugins.
         * @return string[]
         */
        private static function collect_languages(array $folders): array {
            try {
                $languages = array_keys((array) apply_filters('wpml_active_languages', null, ['skip_missing' => 0])); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API.
                if (in_array('nagatapress', $folders, true)) {
                    $languages = array_merge($languages, (array) (get_option('nagatapress_options', [])['site_config']['targetLanguages'] ?? []));
                }
                if (in_array('translatepress-multilingual', $folders, true)) {
                    $languages = array_merge($languages, array_values((array) (get_option('trp_settings', [])['url-slugs'] ?? [])));
                }
                if (function_exists('weglot_get_service')) {
                    $languages = array_merge($languages, (array) weglot_get_service('Language_Service_Weglot')->get_destination_languages_external(true));
                }
            } catch (\Throwable $e) { // settings or an API of another plugin in an unexpected shape
                $languages = []; // any prefix that looks like a language counts then
            }
            return array_values(array_unique(array_filter(array_map(static function ($language): string {
                return is_string($language) ? strtolower($language) : '';
            }, $languages), 'strlen')));
        }

        /**
         * Active plugins, with the ones ALTOS skipped in this request.
         */
        private static function active_plugins(): array {
            $active = [];
            if (class_exists('SAPM_Core', false) && method_exists('SAPM_Core', 'init')) {
                $core = SAPM_Core::init();
                $active = method_exists($core, 'get_active_plugins_raw') ? (array) $core->get_active_plugins_raw() : [];
                if (method_exists($core, 'get_sitewide_plugins_raw')) {
                    $active = array_merge($active, array_keys((array) $core->get_sitewide_plugins_raw()));
                }
            }
            return $active;
        }

        /**
         * WooCommerce pages and endpoint query variables, null when WooCommerce is not active.
         *
         * @param object $wpdb
         */
        private static function collect_wc($wpdb, array $previous): ?array {
            $wc_active = in_array('woocommerce/woocommerce.php', self::active_plugins(), true) || function_exists('WC');
            if (!$wc_active) {
                return null;
            }
            $endpoints = self::WC_ENDPOINTS;
            // Categories and tags of posts stay what they are for WordPress, also when products use them.
            $taxonomies = array_diff(get_object_taxonomies('product'), ['category', 'post_tag']);
            $filters = self::wc_filters();
            if (function_exists('WC') && is_object(WC()) && isset(WC()->query) && is_object(WC()->query) && method_exists(WC()->query, 'get_query_vars')) {
                // Names and the slugs of the settings: the rewrite rule of an endpoint sets a variable named like its slug.
                $endpoints = (array) WC()->query->get_query_vars();
                $endpoints = array_merge(array_keys($endpoints), array_values($endpoints));
            }
            if (self::plugins_skipped_now()) {
                $endpoints = array_merge($endpoints, (array) ($previous['wc']['endpoints'] ?? []));
                $taxonomies = array_merge($taxonomies, (array) ($previous['wc']['tax'] ?? self::WC_TAXONOMIES));
                $filters = array_merge($filters, (array) ($previous['wc']['filters'] ?? []));
            }
            $wc = [
                'endpoints' => array_values(array_unique(array_filter(array_map('strval', $endpoints), 'strlen'))),
                'tax' => array_values(array_unique(array_map('strval', $taxonomies))),
                'filters' => array_values(array_unique(array_map('strval', $filters))),
            ];
            foreach (['shop', 'cart', 'checkout', 'myaccount'] as $page) {
                $wc[$page] = (int) self::stored_option('woocommerce_' . $page . '_page_id', 0);
            }
            $wc['pages'] = self::collect_wc_pages($wpdb, $wc, $previous);
            return $wc;
        }

        /**
         * Names of the product filters by taxonomy, WooCommerce 10 and newer (a shop can rename them).
         *
         * @return string[]
         */
        private static function wc_filters(): array {
            $class = 'Automattic\\WooCommerce\\Internal\\ProductFilters\\Params';
            if (!function_exists('wc_get_container') || !method_exists($class, 'get_param')) {
                return [];
            }
            try {
                return array_values((array) wc_get_container()->get($class)->get_param('taxonomy'));
            } catch (\Throwable $e) {
                return []; // an internal class of WooCommerce
            }
        }

        /**
         * Every page that shows the shop, cart, checkout or account: WooCommerce stores one ID of each, so their
         * translations and other pages with the same shortcode or block have to be looked up.
         *
         * @param object $wpdb
         * @return array<string,array<int,string>> page => [ID => slug]
         */
        private static function collect_wc_pages($wpdb, array $wc, array $previous): array {
            $pages = [];
            foreach (['shop', 'cart', 'checkout', 'myaccount'] as $page) {
                $pages[$page] = [];
                foreach ($wc[$page] > 0 ? array_merge([$wc[$page]], self::translations($wc[$page])) : [] as $id) {
                    $pages[$page][$id] = (string) get_post_field('post_name', $id);
                }
                if (self::plugins_skipped_now()) { // the language plugin may be one of them
                    $pages[$page] += (array) ($previous['wc']['pages'][$page] ?? []);
                }
            }
            if (!is_object($wpdb)) {
                return $pages;
            }
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT ID, post_name, post_content FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish' AND (post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s) LIMIT %d",
                'page',
                '%[woocommerce_c%',
                '%[woocommerce_my_account%',
                '%wp:woocommerce/c%',
                self::MAX_OBJECTS
            ), ARRAY_A);
            // Elementor and Bricks keep the elements of a page outside its post_content.
            $built = $wpdb->get_results($wpdb->prepare(
                "SELECT p.ID, p.post_name, m.meta_value AS post_content FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID WHERE p.post_type = %s AND p.post_status = 'publish' AND m.meta_key IN ('_elementor_data', '_bricks_page_content_2') AND (m.meta_value LIKE %s OR m.meta_value LIKE %s OR m.meta_value LIKE %s OR m.meta_value LIKE %s OR m.meta_value LIKE %s) LIMIT %d",
                'page',
                '%"woocommerce-c%',
                '%"woocommerce-my-account"%',
                '%"woocommerce-account-%',
                '%[woocommerce_c%',
                '%[woocommerce_my_account%',
                self::MAX_OBJECTS
            ), ARRAY_A);
            foreach (array_merge((array) $rows, (array) $built) as $row) {
                foreach (self::WC_PAGE_CONTENT as $page => $pattern) {
                    if (preg_match($pattern, (string) ($row['post_content'] ?? ''))) {
                        $pages[$page] += [(int) $row['ID'] => (string) $row['post_name']];
                    }
                }
            }
            return $pages;
        }

        /**
         * IDs of the translations of a page (Polylang, WPML), the page itself included.
         *
         * @return int[]
         */
        private static function translations(int $id): array {
            $ids = function_exists('pll_get_post_translations') ? array_values((array) pll_get_post_translations($id)) : [];
            $trid = apply_filters('wpml_element_trid', null, $id, 'post_page'); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API.
            if ($trid) {
                foreach ((array) apply_filters('wpml_get_element_translations', null, $trid, 'post_page') as $translation) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API.
                    $ids[] = $translation->element_id ?? 0;
                }
            }
            return array_values(array_filter(array_map('intval', $ids)));
        }

        /**
         * Pages that show the shop, cart, checkout or myaccount, as the map knows them.
         *
         * @return array<int,string> ID => slug
         */
        public static function wc_pages(string $page): array {
            return (array) (self::map()['wc']['pages'][$page] ?? []);
        }

        /**
         * absint() without WordPress (MU loader phase and tests).
         *
         * @param mixed $value
         */
        private static function uint($value): int {
            return is_scalar($value) ? abs((int) $value) : 0;
        }

        /** Test helper: forget the per-request state. */
        public static function reset(): void {
            self::$map = null;
            self::$memo = [];
            self::$last = null;
            self::$dirty = false;
        }
    }
}

