<?php
/**
 * UI of admin safe mode, the emergency link and the preview of unsaved rules (N8, N4). The signed values
 * themselves are made and checked by ALTOS_Signed_Access (includes/class-altos-signed-access.php), which the MU
 * loader phase reads.
 *
 * - admin-post.php?action=altos_safe_mode&op=start|stop|emergency|revoke (nonce per op, manage_options). admin-post
 *   always loads every plugin, so these handlers work even when a rule broke other screens.
 * - admin-ajax.php?action=altos_preview_create (nonce sapm_nonce of the app or sapm_frontend_nonce of the frontend
 *   panel, manage_options): validates the proposed rules like a save would, stores them for one request and
 *   returns the URL to open.
 * - Banner in wp-admin while safe mode or a preview is active, and on the frontend during a preview.
 *
 * @package ALTOS
 */

if (!defined('ABSPATH')) {
    exit;
}

final class ALTOS_Signed_Access_UI {

    public const POST_ACTION = 'altos_safe_mode';
    public const PREVIEW_ACTION = 'altos_preview_create';
    public const OPS = ['start', 'stop', 'emergency', 'revoke'];

    /** Transient (per user, 2 minutes) that shows a new emergency link once on the Tools page. */
    private const FLASH_PREFIX = 'altos_emergency_flash_';

    /** Largest accepted JSON of proposed changes (bytes). */
    private const MAX_CHANGES_BYTES = 200000;

    /** @var SAPM_Core|null */
    private static $core = null;

    public static function boot($core): void {
        self::$core = $core;
        if (self::preview() !== null) {
            // A preview page must never reach a page cache or a proxy.
            if (!defined('DONOTCACHEPAGE')) {
                define('DONOTCACHEPAGE', true); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- shared constant read by cache plugins.
            }
            add_action('init', 'nocache_headers', 0);
        }
        if (is_admin()) {
            add_action('admin_post_' . self::POST_ACTION, [self::class, 'handle_post']);
            add_action('wp_ajax_' . self::PREVIEW_ACTION, [self::class, 'ajax_preview']);
            foreach (['admin_notices', 'network_admin_notices', 'user_admin_notices'] as $hook) {
                add_action($hook, [self::class, 'admin_banner'], 1);
            }
            add_action('admin_enqueue_scripts', [self::class, 'enqueue'], 20);
            return;
        }
        if (self::preview() !== null) {
            add_action('wp_footer', [self::class, 'frontend_banner'], 1);
        }
    }

    private static function preview(): ?array {
        return self::$core && method_exists(self::$core, 'get_preview') ? self::$core->get_preview() : null;
    }

    private static function safe_mode_on(): bool {
        return self::$core && method_exists(self::$core, 'is_admin_safe_mode') && self::$core->is_admin_safe_mode();
    }

    /** Is admin safe mode on in this request (status card of the sidebar)? */
    public static function safe_mode_active(): bool {
        return self::safe_mode_on();
    }

    private static function login(): string {
        $user = wp_get_current_user();
        return $user && !empty($user->user_login) ? strtolower((string) $user->user_login) : '';
    }

    // -- URLs ----------------------------------------------------------------------------------------

    /**
     * Nonced admin-post URL of a safe-mode operation.
     */
    public static function op_url(string $op): string {
        return wp_nonce_url(add_query_arg(['action' => self::POST_ACTION, 'op' => $op], admin_url('admin-post.php')), self::POST_ACTION . '_' . $op);
    }

    // -- admin-post handler --------------------------------------------------------------------------

    public static function handle_post(): void {
        $result = self::run_op();
        if (is_wp_error($result)) {
            wp_die(esc_html($result->get_error_message()), '', ['response' => (int) ($result->get_error_data()['status'] ?? 400), 'back_link' => true]);
        }
        wp_safe_redirect($result);
        exit;
    }

    /**
     * Check nonce and capability, run the operation. Returns the URL to redirect to or WP_Error.
     *
     * @return string|WP_Error
     */
    public static function run_op() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the nonce of this op is checked right below.
        $op = isset($_REQUEST['op']) ? sanitize_key(wp_unslash($_REQUEST['op'])) : '';
        if (!in_array($op, self::OPS, true)) {
            return new WP_Error('bad_request', __('The request is not valid.', 'altos'), ['status' => 400]);
        }
        $nonce = isset($_REQUEST['_wpnonce']) ? sanitize_text_field(wp_unslash($_REQUEST['_wpnonce'])) : '';
        if (!wp_verify_nonce($nonce, self::POST_ACTION . '_' . $op)) {
            return new WP_Error('bad_nonce', __('The link has expired. Go back, reload the page and try again.', 'altos'), ['status' => 403]);
        }
        if (!current_user_can('manage_options')) {
            return new WP_Error('forbidden', __('You are not allowed to do this.', 'altos'), ['status' => 403]);
        }
        $login = self::login();
        $back = self::back_url();
        $tools = class_exists('ALTOS_Admin_App') ? ALTOS_Admin_App::url('tools', 'maintenance') : admin_url();

        switch ($op) {
            case 'start':
                if (ALTOS_Signed_Access::start_safe_mode($login) === 0) {
                    return new WP_Error('failed', __('Safe mode could not be started.', 'altos'), ['status' => 500]);
                }
                return $back;
            case 'stop':
                ALTOS_Signed_Access::stop_safe_mode();
                return $back;
            case 'emergency':
                $token = ALTOS_Signed_Access::create_emergency_token($login);
                if ($token === '') {
                    return new WP_Error('failed', __('The emergency link could not be created.', 'altos'), ['status' => 500]);
                }
                set_transient(self::FLASH_PREFIX . get_current_user_id(), self::emergency_url($token), 2 * MINUTE_IN_SECONDS);
                return $tools . '#altos-tools-safe';
            default:
                ALTOS_Signed_Access::revoke_emergency_token($login);
                return $tools . '#altos-tools-safe';
        }
    }

    public static function emergency_url(string $token): string {
        return add_query_arg(ALTOS_Signed_Access::EMERGENCY_PARAM, $token, admin_url('index.php'));
    }

    /**
     * The page the action came from (without the token parameters), the dashboard otherwise.
     */
    private static function back_url(): string {
        $referer = wp_get_referer();
        $url = is_string($referer) && $referer !== '' ? $referer : admin_url();
        return remove_query_arg([ALTOS_Signed_Access::EMERGENCY_PARAM, ALTOS_Signed_Access::PREVIEW_PARAM], $url);
    }

    // -- Preview ------------------------------------------------------------------------------------

    public static function ajax_preview(): void {
        $result = self::create_preview();
        if (is_wp_error($result)) {
            $data = $result->get_error_data();
            wp_send_json_error(['code' => $result->get_error_code(), 'message' => $result->get_error_message()], (int) ($data['status'] ?? 400));
        }
        wp_send_json_success($result);
    }

    /**
     * Validate the request and store a preview. POST: scope (admin|frontend), format (page|panel), changes (JSON),
     * url, and for the panel format context.
     *
     * @return array{url:string,expires:int}|WP_Error
     */
    public static function create_preview() {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- verified right here.
        $app = check_ajax_referer('sapm_nonce', 'sapm_nonce', false);
        $panel = $app ? false : check_ajax_referer('sapm_frontend_nonce', 'nonce', false);
        if (!$app && !$panel) {
            return new WP_Error('bad_nonce', __('The page has expired. Reload it and try again.', 'altos'), ['status' => 403]);
        }
        if (!current_user_can('manage_options')) {
            return new WP_Error('forbidden', __('You are not allowed to do this.', 'altos'), ['status' => 403]);
        }
        $scope = isset($_POST['scope']) ? sanitize_key(wp_unslash($_POST['scope'])) : '';
        $format = isset($_POST['format']) ? sanitize_key(wp_unslash($_POST['format'])) : 'page';
        $raw = isset($_POST['changes']) ? (string) wp_unslash($_POST['changes']) : '';
        $url = isset($_POST['url']) ? esc_url_raw(wp_unslash($_POST['url'])) : '';
        $context = isset($_POST['context']) ? sanitize_key(wp_unslash($_POST['context'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        if (!in_array($scope, ALTOS_Signed_Access::PREVIEW_SCOPES, true) || !in_array($format, ['page', 'panel'], true)) {
            return self::invalid();
        }
        if (strlen($raw) > self::MAX_CHANGES_BYTES) {
            return new WP_Error('too_large', __('Too many changes to preview at once.', 'altos'), ['status' => 413]);
        }
        $changes = $raw === '' ? [] : json_decode($raw, true);
        if (!is_array($changes)) {
            return self::invalid();
        }
        $target = self::target_url($scope, $url);
        if ($target === '') {
            return new WP_Error('bad_url', $scope === 'admin'
                ? __('Enter an address of this site\'s admin.', 'altos')
                : __('Enter an address of a public page of this site.', 'altos'), ['status' => 400]);
        }

        if ($scope === 'admin') {
            $rules = self::admin_rules($changes);
        } elseif ($format === 'panel') {
            $rules = self::panel_rules($context, $changes);
        } else {
            $rules = self::frontend_rules($changes);
        }
        if (is_wp_error($rules)) {
            return $rules;
        }

        $token = ALTOS_Signed_Access::create_preview_token(get_current_user_id(), self::login(), $scope, $rules);
        if ($token === '') {
            return new WP_Error('failed', __('The preview could not be prepared.', 'altos'), ['status' => 500]);
        }
        return [
            'url' => add_query_arg(ALTOS_Signed_Access::PREVIEW_PARAM, $token, $target),
            'expires' => ALTOS_Signed_Access::now() + ALTOS_Signed_Access::PREVIEW_TTL,
        ];
    }

    /**
     * The address to open: an admin URL for the admin scope, a public URL of this site for the frontend scope
     * (same host, not wp-admin and not an entry point that always loads everything). '' when not allowed.
     */
    public static function target_url(string $scope, string $url): string {
        $admin = admin_url();
        if ($url === '') {
            $url = $scope === 'admin' ? $admin : home_url('/');
        }
        $url = remove_query_arg([ALTOS_Signed_Access::PREVIEW_PARAM, ALTOS_Signed_Access::EMERGENCY_PARAM], $url);
        $parts = wp_parse_url($url);
        $home = wp_parse_url($scope === 'admin' ? $admin : home_url('/'));
        if (!is_array($parts) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            || strtolower((string) ($parts['host'] ?? '')) !== strtolower((string) ($home['host'] ?? ''))
            || (int) ($parts['port'] ?? 0) !== (int) ($home['port'] ?? 0) || isset($parts['user']) || isset($parts['pass'])) {
            return '';
        }
        $path = (string) ($parts['path'] ?? '/');
        if (strpos($path, '..') !== false) {
            return '';
        }
        $admin_path = (string) (wp_parse_url($admin, PHP_URL_PATH) ?: '/wp-admin/');
        $in_admin = strpos(rtrim($path, '/') . '/', $admin_path) === 0;
        if ($scope === 'admin') {
            $file = basename($path);
            // ALTOS's own screens load every plugin and read the rules, so a preview there would show the
            // proposed rules as saved ones.
            parse_str((string) ($parts['query'] ?? ''), $query);
            $page = isset($query['page']) && is_string($query['page']) ? strtolower($query['page']) : '';
            if ($page !== '' && (strpos($page, 'altos') === 0 || strpos($page, 'sapm') === 0 || strpos($page, 'smart-admin-plugin-manager') === 0)) {
                return '';
            }
            return $in_admin && !in_array($file, ['admin-ajax.php', 'admin-post.php', 'async-upload.php', 'update.php', 'update-core.php'], true) ? $url : '';
        }
        if ($in_admin || preg_match('#/(wp-login|xmlrpc|wp-signup|wp-activate|wp-cron)\.php$#i', $path) || strpos($path, '/wp-json') !== false) {
            return '';
        }
        return $url;
    }

    /**
     * Admin screen rules with operations of the Admin screens page applied, validated like a save.
     *
     * @return array|WP_Error
     */
    private static function admin_rules(array $changes) {
        $option = defined('SAPM_OPTION_KEY') ? (string) SAPM_OPTION_KEY : 'sapm_plugin_rules';
        $current = get_option($option, []);
        $current = is_array($current) ? $current : [];
        if ($changes === []) {
            return $current;
        }
        $page = class_exists('ALTOS_Admin_App') ? ALTOS_Admin_App::page_for('rules', '') : null;
        if ($page === null || !method_exists($page, 'sanitize_rules')) {
            return new WP_Error('unavailable', __('The rules of admin screens are not available.', 'altos'), ['status' => 503]);
        }
        if (method_exists($page, 'forget')) {
            $page->forget();
        }
        return $page->sanitize_rules(null, $current, $changes);
    }

    /**
     * Frontend rules with context entries of the Frontend page ({"context": entry|null}) applied, validated like a
     * save.
     *
     * @return array|WP_Error
     */
    private static function frontend_rules(array $changes) {
        $fe = self::frontend();
        if ($fe === null) {
            return new WP_Error('unavailable', __('The frontend optimizer is not available.', 'altos'), ['status' => 503]);
        }
        $current = get_option('sapm_frontend_rules', SAPM_Frontend::get_default_rules());
        $current = is_array($current) ? $current : SAPM_Frontend::get_default_rules();
        if ($changes === []) {
            return $current;
        }
        $page = class_exists('ALTOS_Admin_App') ? ALTOS_Admin_App::page_for('rules', 'frontend') : null;
        if ($page === null || !method_exists($page, 'sanitize_rules')) {
            return new WP_Error('unavailable', __('The frontend optimizer is not available.', 'altos'), ['status' => 503]);
        }
        $allowed = array_merge(['_global'], array_map('strval', array_keys($fe->get_context_definitions())));
        $merged = $current;
        foreach ($changes as $ctx => $entry) {
            if (!is_string($ctx) || !in_array($ctx, $allowed, true)) {
                return self::invalid();
            }
            if ($entry === null) {
                unset($merged[$ctx]);
            } else {
                $merged[$ctx] = $entry;
            }
        }
        return $page->sanitize_rules($merged, $current, $changes);
    }

    /**
     * Frontend rules with a batch of the frontend panel applied ([{plugin, rule_action}] for one page type).
     *
     * @return array|WP_Error
     */
    private static function panel_rules(string $context, array $changes) {
        $fe = self::frontend();
        if ($fe === null || (!class_exists('ALTOS_Frontend_Panel') && !is_readable(__DIR__ . '/class-altos-frontend-panel.php'))) {
            return new WP_Error('unavailable', __('The frontend optimizer is not available.', 'altos'), ['status' => 503]);
        }
        if ($changes === []) {
            $current = get_option('sapm_frontend_rules', SAPM_Frontend::get_default_rules());
            return is_array($current) ? $current : SAPM_Frontend::get_default_rules();
        }
        if (!class_exists('ALTOS_Frontend_Panel')) {
            require_once __DIR__ . '/class-altos-frontend-panel.php';
        }
        $built = ALTOS_Frontend_Panel::build_batch($fe, $context, 'context', $changes);
        return is_wp_error($built) ? $built : SAPM_Frontend::sanitize_rules($built['rules']);
    }

    private static function frontend(): ?SAPM_Frontend {
        if (!class_exists('SAPM_Frontend') || !class_exists('SAPM_Core')) {
            return null;
        }
        return SAPM_Frontend::init(self::$core ?: SAPM_Core::init());
    }

    private static function invalid(): WP_Error {
        return new WP_Error('bad_request', __('The request is not valid. Reload the page and try again.', 'altos'), ['status' => 400]);
    }

    // -- Banners ------------------------------------------------------------------------------------

    public static function admin_banner(): void {
        static $shown = false;
        if ($shown || !current_user_can('manage_options')) {
            return;
        }
        $preview = self::preview();
        if ($preview !== null) {
            $shown = true;
            echo '<div class="notice notice-info altos-signed-banner"><p><strong>' . esc_html__('ALTOS preview of unsaved rules.', 'altos') . '</strong> '
                . esc_html__('This page loaded plugins with your unsaved rules. Nothing was saved; reload the page to see your saved rules.', 'altos')
                . '</p></div>';
            return;
        }
        if (!self::safe_mode_on()) {
            return;
        }
        $shown = true;
        $expires = ALTOS_Signed_Access::safe_mode_expires($_COOKIE);
        $until = $expires > 0 ? wp_date((string) get_option('time_format', 'H:i'), $expires) : '';
        $lead = ALTOS_Signed_Access::started_by_emergency()
            ? __('ALTOS safe mode started from your emergency link.', 'altos')
            : __('ALTOS safe mode is on.', 'altos');
        /* translators: %s: time when safe mode ends */
        $text = $until !== '' ? sprintf(__('Every plugin loads in the admin for you until %s. Other users are not affected and your rules stay saved.', 'altos'), $until)
            : __('Every plugin loads in the admin for you. Other users are not affected and your rules stay saved.', 'altos');
        echo '<div class="notice notice-warning altos-signed-banner"><p><strong>' . esc_html($lead) . '</strong> ' . esc_html($text)
            . ' <a class="button button-small" href="' . esc_url(self::op_url('stop')) . '">' . esc_html__('Exit safe mode', 'altos') . '</a></p></div>';
    }

    public static function frontend_banner(): void {
        if (self::preview() === null || !current_user_can('manage_options')) {
            return;
        }
        echo '<div class="altos-signed-banner" role="status" style="position:fixed;left:16px;bottom:16px;z-index:99998;max-width:min(420px,calc(100vw - 32px));padding:10px 14px;border-radius:8px;background:#1e1e1e;color:#fff;font:14px/1.4 system-ui,sans-serif;box-shadow:0 4px 16px rgba(0,0,0,.25)">'
            . '<strong>' . esc_html__('ALTOS preview of unsaved rules.', 'altos') . '</strong> '
            . esc_html__('This page loaded the plugins your unsaved rules allow, also for you as an administrator. Reload to see the page as before.', 'altos')
            . '</div>';
    }

    // -- Tools card and scripts ----------------------------------------------------------------------

    /**
     * Safe mode card of Tools > Maintenance: state, Start / Exit, emergency link (shown once after creating).
     */
    public static function render_tools_card(): void {
        $login = self::login();
        $expires = ALTOS_Signed_Access::safe_mode_expires($_COOKIE);
        echo '<section class="altos-card altos-tl-card altos-tl-safe" aria-labelledby="altos-tools-safe">';
        echo '<h2 class="altos-title" id="altos-tools-safe">' . esc_html__('Safe mode', 'altos') . '</h2>';
        if ($expires > 0) {
            /* translators: %s: time when safe mode ends */
            echo '<p class="altos-tl-card__desc" data-tone="warn">' . esc_html(sprintf(__('Safe mode is on until %s. Every plugin loads for your session.', 'altos'), wp_date((string) get_option('time_format', 'H:i'), $expires))) . '</p>';
            echo '<a class="altos-tl-btn altos-tl-btn--lg" href="' . esc_url(self::op_url('stop')) . '">' . esc_html__('Exit safe mode', 'altos') . '</a>';
        } else {
            echo '<p class="altos-tl-card__desc">' . esc_html__('Something looks broken after a rule change? Load every plugin for your session for 15 minutes. Your rules stay saved and nobody else is affected.', 'altos') . '</p>';
            echo '<a class="altos-tl-btn altos-tl-btn--primary" href="' . esc_url(self::op_url('start')) . '">'
                . '<svg class="altos-tl-btn__icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M12 3l8 3v6c0 4.5-3.4 8.3-8 9-4.6-.7-8-4.5-8-9V6z"></path></svg>'
                . esc_html__('Start safe mode', 'altos') . '</a>';
        }

        $flash_key = self::FLASH_PREFIX . get_current_user_id();
        $flash = get_transient($flash_key);
        $flash = is_string($flash) && $flash !== '' ? $flash : '';
        if ($flash !== '') {
            delete_transient($flash_key);
        }
        $link = ALTOS_Signed_Access::emergency_link_of($login);

        echo '<div class="altos-tl-emergency"><span class="altos-tl-emergency__title">' . esc_html__('Emergency link', 'altos') . '</span>';
        echo '<span class="altos-tl-emergency__desc">' . esc_html__('Save it outside the site. It works even when the admin won’t load: once, only for you, for 30 days.', 'altos') . '</span>';
        echo '<div class="altos-tl-emergency__row">';
        if ($flash !== '') {
            echo '<input type="text" class="altos-tl-emergency__code" id="altos-tools-emergency" readonly value="' . esc_attr($flash) . '" aria-label="' . esc_attr__('Your new emergency link (shown only now)', 'altos') . '">';
            echo '<button type="button" class="altos-tl-btn altos-tl-btn--copy" data-altos-copy="altos-tools-emergency">' . esc_html__('Copy', 'altos') . '</button>';
        } else {
            $text = $link !== null
                /* translators: %s: date when the emergency link expires */
                ? sprintf(__('You have a link valid until %s. Creating a new one makes it stop working.', 'altos'), wp_date((string) get_option('date_format', 'Y-m-d'), $link['expires']))
                : __('No emergency link yet', 'altos');
            echo '<span class="altos-tl-emergency__code altos-tl-emergency__code--empty" title="' . esc_attr($text) . '">' . esc_html($text) . '</span>';
            echo '<a class="altos-tl-btn altos-tl-btn--copy" href="' . esc_url(self::op_url('emergency')) . '">' . esc_html($link !== null ? __('Create a new link', 'altos') : __('Create link', 'altos')) . '</a>';
        }
        echo '</div>';
        if ($link !== null) {
            echo '<a class="altos-tl-emergency__revoke" href="' . esc_url(self::op_url('revoke')) . '">' . esc_html__('Revoke link', 'altos') . '</a>';
        }
        echo '</div></section>';
    }

    /**
     * Preview script on the ALTOS app pages with a preview button (Admin screens, Frontend, Suggestions).
     */
    public static function enqueue($hook = ''): void {
        if (!class_exists('ALTOS_Admin_App') || $hook !== ALTOS_Admin_App::HOOK || !wp_script_is('altos-ui', 'enqueued')) {
            return;
        }
        // Only the pages with a preview button load the script.
        $route = ALTOS_Admin_App::route();
        if ($route['view'] !== 'suggestions' && !($route['view'] === 'rules' && in_array($route['section'], ['', 'frontend'], true))) {
            return;
        }
        $file = class_exists('ALTOS_UI_Page') ? ALTOS_UI_Page::asset('assets/ui/altos-preview.js') : 'assets/ui/altos-preview.js';
        wp_enqueue_script('altos-preview', SAPM_PLUGIN_URL . $file, ['altos-ui'], SAPM_VERSION, true);
        wp_add_inline_script('altos-preview', 'window.altosPreviewConfig = ' . wp_json_encode([
            'action' => self::PREVIEW_ACTION,
            'text' => [
                'working' => __('Preparing the preview...', 'altos'),
                'opened' => __('Preview opened in a new tab. It uses your unsaved rules for one page load.', 'altos'),
                'blocked' => __('The browser blocked the new tab. Allow pop-ups for this site and try again.', 'altos'),
                'noUrl' => __('Enter the address of a page of this site first.', 'altos'),
            ],
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';', 'before');
    }
}
