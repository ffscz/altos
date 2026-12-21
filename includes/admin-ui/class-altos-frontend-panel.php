<?php
/**
 * ALTOS frontend panel (design screen 12): "This page" side panel on public pages, for administrators only.
 *
 * The page gets one small deferred script, a config object (nonce, URLs, texts) and an empty
 * <altos-frontend-panel> host with the state of this request in a data attribute. Styles, plugin names,
 * rules and costs load when the panel opens (AJAX sapm_frontend_panel_data). The panel renders in a
 * shadow root, so theme CSS does not reach it and its CSS does not reach the page.
 *
 * Saving uses the legacy action sapm_frontend_toggle_rule with a "changes" batch (see save_batch()).
 * Rules are set for the page type the plugin loader uses for this URL (SAPM_Frontend::detect_context_early(),
 * with Frontend fixes on the early URL resolver SAPM_URL_Map), because that is the rule set visitors get.
 * The visitor result uses the precedence of the real filter (SAPM_Frontend::resolve_rule_lists() and rule_skips())
 * in both states of the Frontend fixes switch.
 *
 * @package SmartAdminPluginManager
 * @since 2.0.0
 */

if (!defined('ABSPATH')) {
    exit;
}

final class ALTOS_Frontend_Panel {

    public const HANDLE = 'altos-frontend-panel';
    public const NONCE = 'sapm_frontend_nonce';
    public const DATA_ACTION = 'sapm_frontend_panel_data';

    /** Rule actions of sapm_frontend_toggle_rule */
    private const ACTIONS = ['allow', 'block', 'default'];

    /** Most changes one batch may carry */
    private const MAX_CHANGES = 200;

    /** User meta with the light / dark / auto choice (ALTOS_Admin_App::THEME_META, that class is admin only) */
    private const THEME_META = 'altos_ui_theme';

    /**
     * Should the panel be printed on this request? Public pages, logged-in administrators only.
     */
    public static function should_show(): bool {
        if (is_admin() || wp_doing_ajax() || (function_exists('wp_is_json_request') && wp_is_json_request())) {
            return false;
        }
        if (is_feed() || is_embed()) {
            return false;
        }
        if (!is_user_logged_in() || !current_user_can('manage_options')) {
            return false;
        }
        /**
         * Show the ALTOS frontend panel to administrators on this request.
         *
         * @param bool $show
         */
        return (bool) apply_filters('altos_frontend_panel_enabled', true);
    }

    /**
     * Enqueue the loader script with its config. Hooked to wp_enqueue_scripts.
     */
    public static function enqueue(): void {
        if (!self::should_show()) {
            return;
        }
        self::no_page_cache();

        $base = SAPM_PLUGIN_URL . 'assets/';
        wp_register_script(self::HANDLE, $base . 'ui/frontend-panel.js', [], SAPM_VERSION, ['in_footer' => true, 'strategy' => 'defer']);
        wp_add_inline_script(
            self::HANDLE,
            'window.altosFrontendPanelConfig = ' . wp_json_encode(self::config(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';',
            'before'
        );
        wp_enqueue_script(self::HANDLE);
    }

    /**
     * The page carries the panel nonce, so no page cache may store it. Page caches skip logged-in
     * users already (the legacy bar relied on that); DONOTCACHEPAGE covers caches that store them.
     */
    private static function no_page_cache(): void {
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- shared constant read by cache plugins.
        }
    }

    /**
     * Config for the script: endpoints, nonce, asset URLs, links and texts (no page data).
     */
    public static function config(): array {
        $theme = (string) get_user_meta(get_current_user_id(), self::THEME_META, true);
        $app = class_exists('ALTOS_Admin_App', false);
        return [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce(self::NONCE),
            'css' => [
                SAPM_PLUGIN_URL . 'assets/ui/altos-ui.css?ver=' . rawurlencode(function_exists('altos_asset_ver') ? altos_asset_ver('assets/ui/altos-ui.css') : SAPM_VERSION),
                SAPM_PLUGIN_URL . 'assets/ui/frontend-panel.css?ver=' . rawurlencode(function_exists('altos_asset_ver') ? altos_asset_ver('assets/ui/frontend-panel.css') : SAPM_VERSION),
            ],
            'fonts' => SAPM_PLUGIN_URL . 'assets/fonts/',
            'icon' => SAPM_PLUGIN_URL . 'assets/ui/altos-icon.png',
            'theme' => in_array($theme, ['light', 'dark', 'auto'], true) ? $theme : 'auto',
            'adminBar' => function_exists('is_admin_bar_showing') && is_admin_bar_showing(),
            'links' => [
                'rules' => $app ? ALTOS_Admin_App::url('rules', 'frontend') : admin_url('admin.php?page=altos&view=rules&section=frontend'),
                'settings' => admin_url('admin.php?page=altos&view=rules&section=frontend'),
                'tools' => admin_url('admin.php?page=altos&view=tools'),
                // Rules / Assets; the panel adds &context=<page type of this page>.
                'assets' => $app ? ALTOS_Admin_App::url('rules', 'assets') : admin_url('admin.php?page=altos&view=rules&section=assets'),
            ],
            'strings' => self::strings(),
        ];
    }

    /**
     * Texts of the panel. Placeholders: %1$s, %2$s.
     */
    private static function strings(): array {
        return [
            'open' => __('ALTOS: this page', 'altos'),
            'title' => __('This page', 'altos'),
            'subtitle' => __('ALTOS: frontend', 'altos'),
            'close' => __('Close panel', 'altos'),
            /* translators: %s: pages of the page type, like "every single post" or "the home page" */
            'appliesTo' => __('Changes here apply to %s.', 'altos'),
            /* translators: 1: page type WordPress detected, 2: page type the plugin loader uses */
            'lateContext' => __('Plugins load before WordPress knows this is a %1$s page, so visitors get the rules of %2$s here.', 'altos'),
            'frontendSettings' => __('Frontend settings', 'altos'),
            'previewAs' => __('Show plugins for', 'altos'),
            'visitor' => __('Visitor', 'altos'),
            'you' => __('You (logged in)', 'altos'),
            'serverTime' => __('Server time (you)', 'altos'),
            'queries' => __('Queries (you)', 'altos'),
            'plugins' => __('Plugins', 'altos'),
            /* translators: 1: loaded plugins, 2: active plugins */
            'pluginsOf' => __('%1$s of %2$s', 'altos'),
            'listTitle' => __('Plugins by cost on this page', 'altos'),
            /* translators: %s: number of sampled page views */
            'samples' => __('Times from %s sampled views by administrators, with every plugin loaded', 'altos'),
            'loading' => __('Loading plugins...', 'altos'),
            'loadError' => __('The plugin list could not be loaded.', 'altos'),
            'retry' => __('Try again', 'altos'),
            /* translators: %s: plugin name */
            'ruleFor' => __('Rule for %s', 'altos'),
            'enable' => __('Enable', 'altos'),
            'block' => __('Block', 'altos'),
            'default' => __('Default', 'altos'),
            'pressAgain' => __('Press again to return to Default', 'altos'),
            /* translators: %s: Enable or Block */
            'inheritedTitle' => __('Default: %s', 'altos'),
            'alwaysOn' => __('Always on', 'altos'),
            'protected' => __('Protected', 'altos'),
            'loads' => __('loads', 'altos'),
            'skipped' => __('skipped', 'altos'),
            'deferred' => __('loads after the page', 'altos'),
            /* translators: %s: previous state */
            'changedWas' => __('changed, was %s', 'altos'),
            // A number never ends a line apart from its unit.
            /* translators: %s: milliseconds */
            'ms' => str_replace(' ', "\u{00A0}", __('%s ms', 'altos')),
            'reasonSelf' => __('runs the rules', 'altos'),
            'reasonWc' => __('WooCommerce protection', 'altos'),
            'reasonProtected' => __('protected by code', 'altos'),
            'reasonOff' => __('frontend optimizer is off', 'altos'),
            'reasonAll' => __('this page type loads all plugins', 'altos'),
            'reasonCtxBlock' => __('blocked for this page type', 'altos'),
            'reasonCtxEnable' => __('enabled for this page type', 'altos'),
            'reasonGlobalBlock' => __('blocked by the default rule', 'altos'),
            'reasonGlobalEnable' => __('enabled by the default rule', 'altos'),
            'reasonNotAllowed' => __('not on the allow list', 'altos'),
            'reasonDefault' => __('no rule', 'altos'),
            'reasonCondition' => __('blocked by a condition', 'altos'),
            /* translators: %s: parent plugin name */
            'reasonCascade' => __('needs %s, which is skipped', 'altos'),
            'reasonFilter' => __('removed by code (filter)', 'altos'),
            'reasonRule' => __('blocked by a frontend rule', 'altos'),
            'reasonPageBlock' => __('blocked for this page only', 'altos'),
            'reasonPageEnable' => __('enabled for this page only', 'altos'),
            'reasonParentKept' => __('kept, add-ons depend on it', 'altos'),
            'viewVisitor' => __('Status shows what a signed-out visitor gets. The rule buttons apply to everyone who opens this page type.', 'altos'),
            'viewYou' => __('Status shows what loaded for you on this request. The rule buttons are the same as for visitors.', 'altos'),
            'viewYouBypass' => __('Every plugin loads for you (admin bypass), so nothing is skipped here. The rule buttons apply to visitors.', 'altos'),
            'timesHere' => __('Times measured on this page load, where every plugin loads for you', 'altos'),
            'savings' => __('Savings (estimate)', 'altos'),
            'savingsHint' => __('Sampled load times of the plugins visitors skip on this page.', 'altos'),
            /* translators: 1: estimate now, 2: estimate after saving */
            'savingsAfter' => __('%1$s, after saving %2$s', 'altos'),
            'savedNote' => __('Rules saved.', 'altos'),
            /* translators: 1: estimate before saving, 2: estimate now */
            'savedCompare' => __('Rules saved. Estimated savings for visitors: %1$s before, %2$s now.', 'altos'),
            'safeMode' => __('Safe mode is on for you: nothing is filtered in your session.', 'altos'),
            'optimizerOff' => __('The frontend optimizer is off. Rules saved here apply once it is on.', 'altos'),
            /* translators: %d: number of plugins */
            'overrides' => __('This page has own rules from the previous panel (%d). They are not used while plugins load, because the page is not identified that early.', 'altos'),
            /* translators: %d: number of plugins */
            'overridesApplied' => __('This page has own rules from the previous panel (%d). They apply on top of the page type.', 'altos'),
            'resetOverrides' => __('Reset', 'altos'),
            'overridesReset' => __('Own rules of this page were removed.', 'altos'),
            /* translators: 1: number of changes, 2: page type */
            'changesOne' => __('%1$s change for every %2$s page, applies after reload', 'altos'),
            /* translators: 1: number of changes, 2: page type */
            'changesMany' => __('%1$s changes for every %2$s page, apply after reload', 'altos'),
            'noChanges' => __('No unsaved changes', 'altos'),
            'discard' => __('Discard', 'altos'),
            'save' => __('Save & reload', 'altos'),
            'saving' => __('Saving...', 'altos'),
            'saveError' => __('Saving failed. Nothing was changed.', 'altos'),
            'allRules' => __('All frontend rules →', 'altos'),
            'assetsLink' => __('Assets on this page', 'altos'),
            'safeModeLink' => __('Safe mode', 'altos'),
            'preview' => __('Preview', 'altos'),
            'previewHint' => __('Open this page in a new tab with your unsaved changes, for one page load. Nothing is saved.', 'altos'),
            'previewWorking' => __('Preparing the preview...', 'altos'),
            'previewOpened' => __('Preview opened in a new tab.', 'altos'),
            'previewBlocked' => __('The browser blocked the new tab. Allow pop-ups for this site and try again.', 'altos'),
            'visitorMobile' => __('Visitor: mobile', 'altos'),
            'mobileUnavailable' => __('Not available yet: the panel cannot show the plugins of a mobile visitor.', 'altos'),
        ];
    }

    /**
     * Print the panel host with the state of this request. Hooked to wp_footer.
     */
    public static function render(SAPM_Frontend $fe): void {
        if (!self::should_show()) {
            return;
        }

        // Page metrics before anything of the panel runs.
        $queries = function_exists('get_num_queries') ? (int) get_num_queries() : 0;
        $time = defined('WP_START_TIMESTAMP') ? (int) round((microtime(true) - WP_START_TIMESTAMP) * 1000) : null;
        $core = class_exists('SAPM_Core') ? SAPM_Core::init() : null;
        if ($core && method_exists($core, 'freeze_query_total')) {
            $core->freeze_query_total();
        }

        echo self::host_html(self::page_state($fe, $core, $queries, $time)); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in host_html()
    }

    /**
     * Markup of the host element. The state is JSON in an escaped attribute (no inline script).
     */
    public static function host_html(array $state): string {
        $json = wp_json_encode($state, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        return '<altos-frontend-panel id="altos-frontend-panel" style="all:initial;position:fixed;top:0;left:0;width:0;height:0;z-index:2147483647" data-altos-panel="'
            . esc_attr((string) $json) . '"></altos-frontend-panel>';
    }

    /**
     * What this request knows cheaply: page type (after "wp" and as the loader saw it), the object for
     * per-page rules, plugins hidden in this request with their reasons, and costs measured in this request.
     *
     * @param SAPM_Frontend  $fe
     * @param SAPM_Core|null $core
     */
    public static function page_state(SAPM_Frontend $fe, $core, int $queries, ?int $time): array {
        $context = $fe->detect_context();
        $uri = self::request_uri();
        $early = $fe->resolve_uri($uri);
        $rules_context = is_string($early['context']) && $early['context'] !== '' ? $early['context'] : 'other';
        $defs = $fe->get_context_definitions();

        $skipped = [];
        foreach ($fe->get_disabled_plugins() as $plugin => $reason) {
            $skipped[(string) $plugin] = (string) $reason;
        }
        $deferred = [];
        if ($core) {
            foreach ((array) $core->get_disabled_this_request() as $plugin) {
                if (!isset($skipped[(string) $plugin])) {
                    $skipped[(string) $plugin] = 'frontend';
                }
            }
            $deferred = array_values(array_map('strval', (array) $core->get_deferred_this_request()));
        }

        $costs = [];
        $snapshot = $core && method_exists($core, 'get_runtime_perf_snapshot') ? $core->get_runtime_perf_snapshot() : null;
        if (is_array($snapshot) && !empty($snapshot['plugins']) && is_array($snapshot['plugins'])) {
            foreach ($snapshot['plugins'] as $plugin => $seconds) {
                $costs[(string) $plugin] = round(((float) $seconds) * 1000, 1);
            }
        }

        $settings = $fe->get_settings();
        $path = (string) wp_parse_url($uri, PHP_URL_PATH);

        return [
            'context' => $context,
            'contextLabel' => (string) ($defs[$context]['label'] ?? $context),
            'rulesContext' => $rules_context,
            'rulesLabel' => (string) ($defs[$rules_context]['label'] ?? $rules_context),
            'rulesWhere' => self::applies_where($rules_context, (string) ($defs[$rules_context]['label'] ?? $rules_context)),
            'path' => $path !== '' ? $path : '/',
            'uri' => $uri !== '' ? $uri : '/',
            'source' => $early['source'],
            'object' => self::queried_object(),
            'bypass' => $fe->is_admin_bypass(),
            'safeMode' => $fe->is_safe_mode(),
            'enabled' => !empty($settings['enabled']),
            'skipped' => (object) $skipped,
            'deferred' => $deferred,
            'costs' => (object) $costs,
            'time' => $time,
            'queries' => $queries,
        ];
    }

    /**
     * Pages a rule of this page type applies to, for the sentence "Changes here apply to ...".
     */
    public static function applies_where(string $context, string $label): string {
        $where = [
            'homepage' => __('the home page', 'altos'),
            'single_post' => __('every single post', 'altos'),
            'single_page' => __('every page', 'altos'),
            'single_cpt' => __('every custom post', 'altos'),
            'attachment' => __('every attachment page', 'altos'),
            'archive_category' => __('every category archive', 'altos'),
            'archive_tag' => __('every tag archive', 'altos'),
            'archive_author' => __('every author archive', 'altos'),
            'archive_date' => __('every date archive', 'altos'),
            'archive_cpt' => __('every post type archive', 'altos'),
            'archive_taxonomy' => __('every taxonomy archive', 'altos'),
            'search' => __('every search results page', 'altos'),
            'error_404' => __('the 404 page', 'altos'),
            'wc_product' => __('every product', 'altos'),
            'wc_shop' => __('the shop page', 'altos'),
            'wc_cart' => __('the cart', 'altos'),
            'wc_checkout' => __('the checkout', 'altos'),
            'wc_account' => __('the account page', 'altos'),
            'wc_endpoint' => __('every account page', 'altos'),
            'feed' => __('every feed', 'altos'),
            'other' => __('every other page', 'altos'),
        ];
        /* translators: %s: page type */
        return $where[$context] ?? sprintf(__('every page of type %s', 'altos'), $label);
    }

    /**
     * Request URI of this page (path and query string).
     */
    private static function request_uri(): string {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- clean_uri() keeps the percent-encoding the resolver needs, the value is escaped where printed.
        return SAPM_URL_Map::clean_uri(wp_unslash($_SERVER['REQUEST_URI'] ?? '/'));
    }

    /**
     * Post or term of this page for the per-page rules of the legacy panel, or null.
     */
    private static function queried_object(): ?array {
        if (!function_exists('get_queried_object')) {
            return null;
        }
        $obj = get_queried_object();
        if (is_object($obj) && is_singular() && !empty($obj->ID)) {
            return ['type' => 'post', 'id' => (int) $obj->ID];
        }
        if (is_object($obj) && (is_category() || is_tag() || is_tax()) && !empty($obj->term_id)) {
            return ['type' => 'term', 'id' => (int) $obj->term_id];
        }
        return null;
    }

    // -- AJAX ---------------------------------------------------------------------------------------

    /**
     * AJAX sapm_frontend_panel_data: plugins with rules, visitor result and costs for one page type.
     * POST: nonce, context (rules context), conditional (JSON list of plugins hidden by conditions on the page),
     * object_type and object_id (optional).
     */
    public static function ajax_data(SAPM_Frontend $fe): void {
        if (!check_ajax_referer(self::NONCE, 'nonce', false)) {
            wp_send_json_error(['message' => __('The link has expired. Reload the page and try again.', 'altos')], 403);
        }
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('You are not allowed to do this.', 'altos')], 403);
        }

        // phpcs:disable WordPress.Security.NonceVerification.Missing -- checked above
        $context = sanitize_key(wp_unslash($_POST['context'] ?? ''));
        $defs = $fe->get_context_definitions();
        if ($context === '' || !isset($defs[$context])) {
            wp_send_json_error(['message' => __('Unknown page type.', 'altos')], 400);
        }
        // Conditions as a signed-out visitor gets them (evaluated here), not the list of the administrator's page.
        $conditional = $fe->visitor_conditional_list();
        $object = null;
        $type = sanitize_key(wp_unslash($_POST['object_type'] ?? ''));
        $id = absint(wp_unslash($_POST['object_id'] ?? 0));
        $uri = self::page_uri(wp_unslash($_POST['uri'] ?? ''));
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        if (in_array($type, ['post', 'term'], true) && $id > 0) {
            $object = ['type' => $type, 'id' => $id];
        }

        // Per-page rules count for visitors only when the loader identifies this object from the URL.
        $apply = false;
        if ($object && $uri !== '') {
            $early = $fe->resolve_uri($uri);
            $apply = $early['context'] === $context && $early['object'] === $object;
        }

        wp_send_json_success(self::build_state($fe, $context, $conditional, $object, $apply));
    }

    /**
     * A page URI sent by the panel: path with optional query string, starting with one slash; '' when invalid.
     *
     * @param mixed $raw
     */
    private static function page_uri($raw): string {
        if (!is_string($raw)) {
            return '';
        }
        if (strlen($raw) > 2000) {
            return '';
        }
        $uri = SAPM_URL_Map::clean_uri($raw); // not sanitize_text_field(): it strips every %XX sequence
        if ($uri === '' || $uri[0] !== '/' || strpos($uri, '//') === 0) {
            return '';
        }
        return $uri;
    }

    /**
     * Panel data for a page type. Uses the lists and precedence of SAPM_Frontend::filter_frontend_plugins()
     * (resolve_rule_lists(), per-page rules, rule_skips(), protection) for the current Frontend fixes state, then
     * conditions seen on the page and the dependency cascade of SAPM_Core.
     * Per-page rules of the legacy panel apply only when $apply_overrides says the loader identifies the page
     * (Frontend fixes on and the URL resolver found it); otherwise they are reported only.
     *
     * @param string[]   $conditional Plugins hidden by conditional rules on the page.
     * @param array|null $object      ['type' => post|term, 'id' => int]
     */
    public static function build_state(SAPM_Frontend $fe, string $context, array $conditional = [], ?array $object = null, bool $apply_overrides = false): array {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $installed = get_plugins();
        $active = $fe->active_plugin_files();
        $settings = $fe->get_settings();
        $enabled = !empty($settings['enabled']);
        $rules = $fe->get_rules();
        $entry = isset($rules[$context]) && is_array($rules[$context]) ? $rules[$context] : [];
        $global = isset($rules['_global']) && is_array($rules['_global']) ? $rules['_global'] : [];
        $mode = SAPM_Frontend::normalize_filter_mode((string) ($entry['_mode'] ?? $global['_mode'] ?? 'passthrough'));
        $self = self::self_basename();

        $fixes = SAPM_Frontend::context_rule_wins();
        $overrides = $object ? self::object_overrides($object) : [];
        $applied = $apply_overrides && $object !== null && $overrides !== [];

        $lists = [
            'ctx_off' => array_values((array) ($entry['disabled_plugins'] ?? [])),
            'ctx_on' => array_values((array) ($entry['enabled_plugins'] ?? [])),
            'global_off' => array_values((array) ($global['disabled_plugins'] ?? [])),
            'global_on' => array_values((array) ($global['enabled_plugins'] ?? [])),
            'page_off' => $applied ? array_values((array) ($overrides['disabled_plugins'] ?? [])) : [],
            'page_on' => $applied ? array_values((array) ($overrides['enabled_plugins'] ?? [])) : [],
        ];
        $resolved = SAPM_Frontend::resolve_rule_lists($global, $entry, $fixes);
        if ($applied) {
            $resolved = SAPM_Frontend::merge_overrides($resolved['disabled'], $resolved['enabled'], $overrides);
        }

        $costs = self::sampled_costs($context);
        $wc_full_load = $fe->is_wc_protection_enabled() && in_array($context, SAPM_Frontend::WC_FULL_LOAD_CONTEXTS, true);
        $plugins = [];
        $skipped = [];
        foreach ($active as $file) {
            $state = in_array($file, $lists['ctx_off'], true) ? 'disabled' : (in_array($file, $lists['ctx_on'], true) ? 'enabled' : 'default');
            $inherited = self::inherited_state($file, $mode, $global, $entry, $fixes);

            $protected = '';
            if ($file === $self || $file === 'altos/altos.php') {
                $protected = 'self';
            } elseif ($fe->is_protected_plugin($file, $context)) {
                $protected = $wc_full_load || (strpos($context, 'wc_') === 0 && self::is_wc_plugin($file)) ? 'wc' : 'protected';
            }

            [$loads, $reason] = self::visitor_effect($file, $mode, $lists, $resolved, $fixes, $enabled, $protected);
            if ($loads && $protected === '' && in_array($file, $conditional, true)) {
                $loads = false;
                $reason = 'condition';
            }
            if (!$loads) {
                $skipped[] = $file;
            }

            $plugins[$file] = [
                'file' => $file,
                'name' => wp_strip_all_tags((string) ($installed[$file]['Name'] ?? $file)),
                'state' => $state,
                'inherited' => $inherited,
                'protected' => $protected,
                'visitor' => ['loads' => $loads, 'reason' => $reason, 'ref' => ''],
                'ms' => $costs['plugins'][$file]['ms'] ?? null,
                'samples' => $costs['plugins'][$file]['samples'] ?? 0,
            ];
        }

        // Allow list: a loaded add-on keeps the parent it needs, as SAPM_Frontend::filter_plugins() does.
        $core = class_exists('SAPM_Core') ? SAPM_Core::init() : null;
        if ($enabled && $mode === 'whitelist' && $core && method_exists($core, 'whitelist_keep')) {
            $loaded = [];
            foreach ($plugins as $file => $row) {
                if ($row['visitor']['loads']) {
                    $loaded[$file] = true;
                }
            }
            foreach ($core->whitelist_keep($loaded) as $parent => $_) {
                $parent = (string) $parent;
                if (isset($plugins[$parent]) && !$plugins[$parent]['visitor']['loads'] && $plugins[$parent]['visitor']['reason'] === 'not_allowed') {
                    $plugins[$parent]['visitor'] = ['loads' => true, 'reason' => 'parent_kept', 'ref' => ''];
                    $skipped = array_values(array_diff($skipped, [$parent]));
                }
            }
        }

        self::apply_cascade($plugins, $skipped, $fe, $context);

        return [
            'context' => $context,
            'mode' => $mode,
            'enabled' => $enabled,
            'frontendFixes' => $fixes,
            'plugins' => array_values($plugins),
            'samples' => $costs['samples'],
            'overrides' => $object ? [
                'type' => $object['type'],
                'id' => $object['id'],
                'count' => count((array) ($overrides['disabled_plugins'] ?? [])) + count((array) ($overrides['enabled_plugins'] ?? [])),
                'applied' => $applied,
            ] : null,
        ];
    }

    /**
     * What the Default of the page type means for a plugin: the result of the page type without its own rule
     * for the plugin ('enabled' loads, 'disabled' skipped), with the precedence of the current switch state.
     */
    private static function inherited_state(string $file, string $mode, array $global, array $entry, bool $fixes): string {
        if ($mode === 'passthrough') {
            return 'enabled';
        }
        $entry['disabled_plugins'] = array_values(array_diff((array) ($entry['disabled_plugins'] ?? []), [$file]));
        $entry['enabled_plugins'] = array_values(array_diff((array) ($entry['enabled_plugins'] ?? []), [$file]));
        $lists = SAPM_Frontend::resolve_rule_lists($global, $entry, $fixes);
        return SAPM_Frontend::rule_skips($file, $mode, $lists['disabled'], $lists['enabled'], $fixes) ? 'disabled' : 'enabled';
    }

    /**
     * Visitor result for one plugin: [loads, reason code]. Loads or skipped comes from SAPM_Frontend::rule_skips()
     * on the resolved lists (as the filter decides), the reason names the rule that decided it.
     *
     * @param array $lists    Raw lists: ctx_off, ctx_on, global_off, global_on, page_off, page_on.
     * @param array $resolved Lists after resolve_rule_lists() and per-page rules: disabled, enabled.
     */
    private static function visitor_effect(string $file, string $mode, array $lists, array $resolved, bool $fixes, bool $enabled, string $protected): array {
        if ($protected !== '') {
            return [true, $protected === 'self' ? 'self' : ($protected === 'wc' ? 'wc' : 'protected')];
        }
        if (!$enabled) {
            return [true, 'off'];
        }
        if ($mode === 'passthrough') {
            return [true, 'all'];
        }
        $in = static function (string $list) use ($lists, $file): bool {
            return in_array($file, $lists[$list], true);
        };
        if (SAPM_Frontend::rule_skips($file, $mode, $resolved['disabled'], $resolved['enabled'], $fixes)) {
            if ($in('page_off')) {
                return [false, 'page_block'];
            }
            if ($in('ctx_off')) {
                return [false, 'ctx_block'];
            }
            if ($in('global_off')) {
                return [false, 'global_block'];
            }
            return [false, 'not_allowed'];
        }
        if ($in('page_on')) {
            return [true, 'page_enable'];
        }
        if ($in('ctx_on')) {
            return [true, 'ctx_enable'];
        }
        if ($mode === 'whitelist') {
            return [true, 'global_enable'];
        }
        return [true, 'default'];
    }

    /**
     * Dependency cascade as in SAPM_Core::apply_cascade(): add-ons of skipped parents are skipped too
     * (protected ones stay); without a usable dependency map, skipped parents load after all.
     */
    private static function apply_cascade(array &$plugins, array $skipped, SAPM_Frontend $fe, string $context): void {
        if (empty($skipped) || !class_exists('SAPM_Dependencies')) {
            return;
        }
        $deps = SAPM_Dependencies::init();
        if (!$deps->is_cascade_enabled()) {
            return;
        }
        if (!$deps->has_usable_map()) {
            foreach ($skipped as $file) {
                if (SAPM_Dependencies::is_parent_plugin($file) && isset($plugins[$file])) {
                    $plugins[$file]['visitor'] = ['loads' => true, 'reason' => 'parent_kept', 'ref' => ''];
                }
            }
            return;
        }
        foreach ($deps->get_cascade_blocked($skipped) as $file) {
            if (!isset($plugins[$file]) || !$plugins[$file]['visitor']['loads'] || $plugins[$file]['protected'] !== '') {
                continue;
            }
            $parent = $deps->is_cascade_blocked($file, $skipped);
            $plugins[$file]['visitor'] = ['loads' => false, 'reason' => 'cascade', 'ref' => is_string($parent) ? $parent : ''];
        }
    }

    /**
     * Average cost per plugin from frontend sampling of this page type.
     *
     * @return array{plugins: array, samples: int}
     */
    private static function sampled_costs(string $context): array {
        $out = ['plugins' => [], 'samples' => 0];
        if (!class_exists('SAPM_Database') || !method_exists('SAPM_Database', 'get_request_type_summary')) {
            return $out;
        }
        $summary = SAPM_Database::get_request_type_summary('frontend');
        $data = $summary['context:' . $context]['plugins'] ?? [];
        foreach ((array) $data as $file => $stats) {
            $samples = (int) ($stats['samples'] ?? 0);
            $out['samples'] = max($out['samples'], $samples);
            if ($file === '_total') {
                continue;
            }
            $out['plugins'][(string) $file] = ['ms' => round((float) ($stats['avg_load_ms'] ?? 0), 1), 'samples' => $samples];
        }
        return $out;
    }

    /**
     * Per-page rules of the legacy panel stored on a post or term.
     */
    private static function object_overrides(array $object): array {
        $key = SAPM_Frontend::OVERRIDE_META_KEY;
        $meta = $object['type'] === 'post' ? get_post_meta($object['id'], $key, true) : get_term_meta($object['id'], $key, true);
        return is_array($meta) ? $meta : [];
    }

    private static function self_basename(): string {
        if (defined('SAPM_PLUGIN_FILE') && function_exists('plugin_basename')) {
            return plugin_basename(SAPM_PLUGIN_FILE);
        }
        return 'altos/altos.php';
    }

    /**
     * Same test as SAPM_Frontend::is_woocommerce_plugin() (only used for the label of the lock).
     */
    private static function is_wc_plugin(string $plugin): bool {
        return (bool) preg_match('/^(woocommerce|woocommerce-.+|wc-.+|woo-.+|.+-woocommerce)$/', strtolower(dirname($plugin)));
    }

    // -- Batch save (sapm_frontend_toggle_rule with "changes") ----------------------------------------

    /**
     * Save several rule changes for one page type (or _global) at once. Called by
     * SAPM_Frontend::ajax_frontend_toggle_rule() after its nonce and capability checks when POST has "changes":
     * a JSON list of {"plugin": "dir/file.php", "rule_action": "allow|block|default"}.
     * Same rule edits as the single toggle; a new context entry starts with the inherited mode instead of
     * blacklist, and an allow list without any enabled plugin is refused.
     */
    public static function save_batch(SAPM_Frontend $fe): void {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- checked by the caller
        $context = sanitize_key(wp_unslash($_POST['context'] ?? ''));
        $scope = sanitize_key(wp_unslash($_POST['scope'] ?? 'context'));
        $raw = wp_unslash($_POST['changes'] ?? '');
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        $result = self::apply_batch($fe, $context, $scope, $raw);
        if (is_wp_error($result)) {
            $data = $result->get_error_data();
            wp_send_json_error(['message' => $result->get_error_message()], is_int($data) ? $data : (int) ($data['status'] ?? 400));
        }
        wp_send_json_success($result);
    }

    /**
     * Validate and store a batch under the save lock of the rules. Returns the response data or WP_Error.
     *
     * @param mixed $raw JSON string or array of changes.
     * @return array|WP_Error
     */
    public static function apply_batch(SAPM_Frontend $fe, string $context, string $scope, $raw) {
        require_once __DIR__ . '/class-altos-ui-store.php';
        return ALTOS_UI_Store::with_locks(['sapm_frontend_rules'], static function () use ($fe, $context, $scope, $raw) {
            return self::store_batch($fe, $context, $scope, $raw);
        });
    }

    /**
     * @param mixed $raw
     * @return array|WP_Error
     */
    private static function store_batch(SAPM_Frontend $fe, string $context, string $scope, $raw) {
        $built = self::build_batch($fe, $context, $scope, $raw);
        if (is_wp_error($built)) {
            return $built;
        }
        $rules = $built['rules'];
        $key = $built['key'];
        $clean = $built['clean'];

        if (class_exists('ALTOS_Change_Log')) {
            ALTOS_Change_Log::set_context('ajax', 'Frontend panel');
        }
        try {
            $stored = $fe->save_rules($rules);
        } finally {
            if (class_exists('ALTOS_Change_Log')) {
                ALTOS_Change_Log::clear_context();
            }
        }
        if (!$stored) {
            return new WP_Error('altos_not_saved', __('The settings could not be saved. Try again.', 'altos'), 500);
        }
        $saved = $fe->get_rules();

        return [
            'context' => $context,
            'scope' => $key === '_global' ? 'global' : 'context',
            'ruleKey' => $key,
            'mode' => SAPM_Frontend::normalize_filter_mode((string) ($saved[$key]['_mode'] ?? 'passthrough')),
            'saved' => count($clean),
            'contextRules' => $saved[$key] ?? [],
        ];
    }

    /**
     * Validate a batch and build the whole frontend rules value with it applied, without saving (also used by the
     * preview of unsaved rules).
     *
     * @param mixed $raw JSON string or array of changes.
     * @return array{rules:array,key:string,clean:array}|WP_Error
     */
    public static function build_batch(SAPM_Frontend $fe, string $context, string $scope, $raw) {
        $bad = __('The request is not valid. Reload the page and try again.', 'altos');
        $defs = $fe->get_context_definitions();
        if ($scope === 'override') {
            return new WP_Error('altos_scope', __('Per-page rules cannot be changed in a batch.', 'altos'), 400);
        }
        $key = $scope === 'global' ? '_global' : $context;
        if ($key !== '_global' && ($context === '' || !isset($defs[$context]))) {
            return new WP_Error('altos_context', __('Unknown page type.', 'altos'), 400);
        }

        $changes = is_string($raw) ? json_decode($raw, true) : $raw;
        if (!is_array($changes) || $changes === [] || count($changes) > self::MAX_CHANGES || array_keys($changes) !== range(0, count($changes) - 1)) {
            return new WP_Error('altos_changes', $bad, 400);
        }
        $active = $fe->active_plugin_files();
        $self = self::self_basename();
        $clean = [];
        foreach ($changes as $change) {
            if (!is_array($change) || !isset($change['plugin'], $change['rule_action']) || !is_string($change['plugin']) || !is_string($change['rule_action'])) {
                return new WP_Error('altos_changes', $bad, 400);
            }
            $plugin = wp_normalize_path(sanitize_text_field($change['plugin']));
            $action = sanitize_key($change['rule_action']);
            if ($plugin === '' || strpos($plugin, '..') !== false || !in_array($plugin, $active, true)) {
                return new WP_Error('altos_plugin', __('Unknown plugin in the changes.', 'altos'), 400);
            }
            if (!in_array($action, self::ACTIONS, true)) {
                return new WP_Error('altos_action', __('Unknown rule action.', 'altos'), 400);
            }
            if ($action === 'block' && ($plugin === $self || $plugin === 'altos/altos.php')) {
                return new WP_Error('altos_self', __('ALTOS itself cannot be blocked.', 'altos'), 400);
            }
            if ($action === 'block' && method_exists('SAPM_Database', 'protected_block_error') && ($protected = SAPM_Database::protected_block_error([$plugin]))) {
                return new WP_Error('altos_protected', $protected->get_error_message(), 400);
            }
            $clean[$plugin] = $action;
        }

        // apply_batch() holds the save lock, so this is the value in the database and not an older cached one.
        $rules = get_option('sapm_frontend_rules', SAPM_Frontend::get_default_rules());
        $rules = is_array($rules) ? $rules : SAPM_Frontend::get_default_rules();
        $global_mode = SAPM_Frontend::normalize_filter_mode((string) ($rules['_global']['_mode'] ?? 'passthrough'));
        if (!isset($rules[$key]) || !is_array($rules[$key])) {
            $rules[$key] = ['_mode' => $global_mode, 'disabled_plugins' => [], 'enabled_plugins' => []];
        }
        $entry = $rules[$key];
        $mode = SAPM_Frontend::normalize_filter_mode((string) ($entry['_mode'] ?? $global_mode));
        $loaded_all = $mode === 'passthrough';
        $off = array_values((array) ($entry['disabled_plugins'] ?? []));
        $on = array_values((array) ($entry['enabled_plugins'] ?? []));
        foreach ($clean as $plugin => $action) {
            $off = array_values(array_diff($off, [$plugin]));
            $on = array_values(array_diff($on, [$plugin]));
            if ($action === 'block') {
                $off[] = $plugin;
                if ($mode === 'passthrough') {
                    $mode = 'blacklist';
                }
            } elseif ($action === 'allow') {
                $on[] = $plugin;
            }
        }
        if ($loaded_all && $mode === 'blacklist' && $key !== '_global') {
            // The page type loaded everything: a Block from Default starts to count with the block list, so the
            // plugins nobody changed here get Enable. Without Frontend fixes Enable cannot lift a Block from Default.
            $blocked = array_diff((array) ($rules['_global']['disabled_plugins'] ?? []), $off);
            $skipped = array_filter(array_diff($blocked, array_keys($clean, 'default', true)), static function ($file) use ($active, $fe, $key): bool {
                return in_array($file, $active, true) && !$fe->is_protected_plugin((string) $file, $key);
            });
            if ($skipped && !SAPM_Frontend::context_rule_wins()) {
                return new WP_Error('altos_default_blocks', __('This page type loads every plugin now. With a Block here, the plugins blocked in Default would be skipped too. Turn on Frontend fixes in Settings first.', 'altos'), 400);
            }
            $on = array_values(array_unique(array_merge($on, array_diff($blocked, array_keys($clean)))));
        }
        $entry['_mode'] = $mode;
        $entry['disabled_plugins'] = $off;
        $entry['enabled_plugins'] = $on;
        $rules[$key] = $entry;

        if ($mode === 'whitelist') {
            $global_on = $key === '_global' ? [] : (array) ($rules['_global']['enabled_plugins'] ?? []);
            if (!array_merge($global_on, $on)) {
                return new WP_Error('altos_allow_list', __('An allow list needs at least one plugin set to Enable.', 'altos'), 400);
            }
        }
        return ['rules' => $rules, 'key' => $key, 'clean' => $clean];
    }
}
