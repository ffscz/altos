<?php
/**
 * ALTOS in the Network Admin of a multisite: Network Admin > ALTOS, only for network administrators
 * (manage_network_plugins). Sections: Sites (MU loader of the network, ALTOS on each site) and Network rules
 * (defaults for every site, ALTOS_Network). Built from the shell, components and tokens of the site app; the page
 * script is assets/ui/view-network.js.
 *
 * URL: wp-admin/network/admin.php?page=altos-network&section=<section>.
 *
 * @package ALTOS
 */

if (!defined('ABSPATH')) {
    exit;
}

final class ALTOS_Network_Admin {

    public const SLUG = 'altos-network';
    public const HOOK = 'toplevel_page_altos-network';

    /** @var bool */
    private static $booted = false;

    /** @var string Admin notices captured while the page is rendered */
    private static $notices = '';

    /** @var int|null */
    private static $notices_level = null;

    public static function init(): void {
        if (self::$booted || !is_multisite()) {
            return;
        }
        self::$booted = true;
        add_action('network_admin_menu', [self::class, 'register_menu']);
        add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
        // A change of the network rules through another path (Undo, other code) drops the locks whose rule is gone.
        add_action('update_site_option_' . ALTOS_Network::OPTION, static function ($option, $value): void {
            ALTOS_Network::drop_stale_locks($value);
        }, 10, 2);
        add_action('delete_site_option_' . ALTOS_Network::OPTION, static function (): void {
            ALTOS_Network::drop_stale_locks([]);
        });
        // The page talks to admin-ajax.php of the main site (the network has none of its own).
        foreach (self::ajax_actions() as $action => $callback) {
            add_action('wp_ajax_' . $action, static function () use ($callback): void {
                self::dispatch($callback);
            });
        }
    }

    /** @return array<string,callable> AJAX action => handler (returns an array or a WP_Error). */
    public static function ajax_actions(): array {
        return [
            'altos_network_refresh' => [self::class, 'ajax_refresh'],
            'altos_network_save' => [self::class, 'ajax_save'],
            'altos_network_export' => [self::class, 'ajax_export'],
            'altos_network_import' => [self::class, 'ajax_import'],
        ];
    }

    /** @return array|WP_Error */
    public static function ajax_save() {
        ALTOS_Admin_App::pages();
        return ALTOS_Network::save();
    }

    /** @return array|WP_Error The file for the browser to download. */
    public static function ajax_export() {
        ALTOS_Admin_App::pages();
        require_once SAPM_PLUGIN_DIR . 'includes/class-altos-transfer.php';
        return ALTOS_Network::export();
    }

    /**
     * POST "file" (JSON text of an altos-rules file) and "version": without a version a preview, with the version
     * of the stored network rules the import.
     *
     * @return array|WP_Error
     */
    public static function ajax_import() {
        ALTOS_Admin_App::pages();
        require_once SAPM_PLUGIN_DIR . 'includes/class-altos-transfer.php';
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- the nonce is checked by dispatch().
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON validated by ALTOS_Transfer::parse().
        $json = isset($_POST['file']) && is_string($_POST['file']) ? (string) wp_unslash($_POST['file']) : '';
        $version = isset($_POST['version']) && is_string($_POST['version']) ? sanitize_key(wp_unslash($_POST['version'])) : '';
        // phpcs:enable
        if ($version !== '' && !preg_match('/^[a-f0-9]{32}$/', $version)) {
            return new WP_Error('bad_request', __('The request is not valid. Reload the page and try again.', 'altos'), ['status' => 400]);
        }
        return ALTOS_Network::import($json, $version);
    }

    /**
     * Nonce (sapm_nonce) and capability (manage_network_plugins) check, then the result of the handler as JSON.
     */
    public static function dispatch(callable $callback): void {
        if (!check_ajax_referer('sapm_nonce', 'sapm_nonce', false)) {
            wp_send_json_error(['code' => 'bad_nonce', 'message' => __('The page has expired. Reload it and try again.', 'altos')], 403);
        }
        if (!self::can_manage()) {
            wp_send_json_error(['code' => 'forbidden', 'message' => __('Only a network administrator can do this.', 'altos')], 403);
        }
        $result = call_user_func($callback);
        if (is_wp_error($result)) {
            $data = $result->get_error_data();
            $status = is_array($data) && isset($data['status']) ? (int) $data['status'] : 400;
            $extra = is_array($data) ? array_diff_key($data, ['status' => true]) : [];
            wp_send_json_error(array_merge($extra, ['code' => $result->get_error_code(), 'message' => $result->get_error_message()]), $status);
        }
        wp_send_json_success(is_array($result) ? $result : []);
    }

    /** Drop the cached sites table (the page reloads after it). */
    public static function ajax_refresh(): array {
        ALTOS_Network::forget_sites();
        return ['message' => __('Sites read again.', 'altos')];
    }

    /**
     * URL of a section of the network page.
     *
     * @param array<string,scalar> $args Extra query arguments.
     */
    public static function url(string $section = '', array $args = []): string {
        $query = ['page' => self::SLUG];
        if ($section !== '') {
            $query['section'] = $section;
        }
        return add_query_arg($query + $args, network_admin_url('admin.php'));
    }

    /**
     * Sections of the page: key => label ('' is the first).
     *
     * @return array<string,string>
     */
    public static function sections(): array {
        return [
            '' => __('Sites', 'altos'),
            'rules' => __('Network rules', 'altos'),
        ];
    }

    public static function section(): string {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing.
        $section = isset($_GET['section']) ? sanitize_key(wp_unslash($_GET['section'])) : '';
        return array_key_exists($section, self::sections()) ? $section : '';
    }

    public static function can_manage(): bool {
        return is_multisite() && current_user_can(ALTOS_Network::CAP);
    }

    public static function register_menu(): void {
        add_menu_page('ALTOS', 'ALTOS', ALTOS_Network::CAP, self::SLUG, [self::class, 'render'], 'dashicons-filter', 81);
    }

    public static function is_page(): bool {
        return function_exists('is_network_admin') && is_network_admin() && ($GLOBALS['hook_suffix'] ?? '') === self::HOOK;
    }

    public static function enqueue($hook = ''): void {
        if ($hook !== self::HOOK || !is_network_admin() || !self::can_manage()) {
            return;
        }
        ALTOS_Admin_App::pages();
        $deps = ['altos-ui'];
        wp_enqueue_style('altos-ui', SAPM_PLUGIN_URL . ALTOS_UI_Page::asset('assets/ui/altos-ui.css'), ['common', 'forms'], SAPM_VERSION);
        wp_add_inline_style('altos-ui', ALTOS_Admin_App::wp_chrome_css());
        // The MU loader card is the card of Tools.
        wp_enqueue_style('altos-view-tools', SAPM_PLUGIN_URL . ALTOS_UI_Page::asset('assets/ui/view-tools.css'), $deps, SAPM_VERSION);
        wp_enqueue_style('altos-view-network', SAPM_PLUGIN_URL . ALTOS_UI_Page::asset('assets/ui/view-network.css'), $deps, SAPM_VERSION);
        wp_enqueue_script('altos-ui', SAPM_PLUGIN_URL . ALTOS_UI_Page::asset('assets/ui/altos-ui.js'), [], SAPM_VERSION, true);
        wp_add_inline_script('altos-ui', 'window.altosUIConfig = ' . wp_json_encode(self::js_config(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) . ';', 'before');
        wp_enqueue_script('altos-view-network', SAPM_PLUGIN_URL . ALTOS_UI_Page::asset('assets/ui/view-network.js'), $deps, SAPM_VERSION, true);
        add_action('admin_head', ['ALTOS_Admin_App', 'preload_font']);
        add_action('network_admin_notices', [self::class, 'notices_start'], PHP_INT_MIN);
        add_action('all_admin_notices', [self::class, 'notices_end'], PHP_INT_MAX);
    }

    /** Admin notices of other plugins are printed inside the page instead of under the fixed app. */
    public static function notices_start(): void {
        if (self::$notices_level === null && ob_start()) {
            self::$notices_level = ob_get_level();
        }
    }

    public static function notices_end(): void {
        if (self::$notices_level !== null && ob_get_level() === self::$notices_level) {
            self::$notices = (string) ob_get_clean();
        }
        self::$notices_level = null;
    }

    private static function js_config(): array {
        return [
            // AJAX of the main site: the network has no admin-ajax.php of its own.
            'ajaxUrl' => admin_url('admin-ajax.php', 'relative'),
            'nonce' => wp_create_nonce('sapm_nonce'),
            'themeAction' => 'altos_ui_theme',
            'appUrl' => self::url(),
            'mode' => 'advanced',
            'text' => [
                'unsaved' => __('Unsaved', 'altos'),
                'dirtyOne' => __('1 unsaved change', 'altos'),
                /* translators: %d: number of unsaved changes */
                'dirtyMany' => __('%d unsaved changes', 'altos'),
                'saved' => __('Changes saved.', 'altos'),
                'saving' => __('Saving...', 'altos'),
                /* translators: %s: error message */
                'failed' => __('Saving failed: %s', 'altos'),
                /* translators: %s: error message */
                'error' => __('Error: %s', 'altos'),
                'confirm' => __('OK', 'altos'),
                'cancel' => __('Cancel', 'altos'),
                'light' => __('Switch to light theme', 'altos'),
                'dark' => __('Switch to dark theme', 'altos'),
            ],
        ];
    }

    /**
     * Status card of the sidebar: the MU loader of the network.
     *
     * @return array{tone:string,title:string,facts:array<int,string>}
     */
    public static function status(array $loader, array $summary): array {
        $state = (string) ($loader['state'] ?? 'unknown');
        $texts = [
            'ok' => __('MU loader installed', 'altos'),
            'missing' => __('MU loader not installed', 'altos'),
            'outdated' => __('MU loader outdated', 'altos'),
            'inactive' => __('MU loader not running', 'altos'),
        ];
        $sites = (int) ($summary['sites'] ?? 0);
        $facts = [$texts[$state] ?? __('MU loader unknown', 'altos')];
        /* translators: %d: number of sites */
        $facts[] = sprintf(_n('%d site', '%d sites', $sites, 'altos'), $sites);
        return [
            'tone' => $state === 'ok' ? 'ok' : 'warn',
            'title' => !empty($loader['running']) ? __('Filtering active', 'altos') : __('Filtering not active', 'altos'),
            'facts' => $facts,
        ];
    }

    /**
     * Data of the page: printed as JSON for the page script (window.altosUIPage.data) and used by the template.
     */
    public static function data(string $section): array {
        $loader = [];
        $tools = ALTOS_Admin_App::pages()['tools'] ?? null;
        if ($tools !== null && method_exists($tools, 'loader_status')) {
            $loader = $tools->loader_status();
        }
        $out = [
            'section' => $section,
            'loader' => $loader,
            'summary' => ALTOS_Network::summary(),
            'versions' => [
                'sapm_mu_consent' => ALTOS_UI_Store::version_of('sapm_mu_consent', ''),
                ALTOS_Network::OPTION => ALTOS_UI_Store::version_of(ALTOS_Network::OPTION, [], true),
                ALTOS_Network::ENFORCED_OPTION => ALTOS_UI_Store::version_of(ALTOS_Network::ENFORCED_OPTION, [], true),
            ],
            'actions' => [
                'loader' => 'altos_tools_loader',
                'refresh' => 'altos_network_refresh',
                'save' => 'altos_network_save',
                'export' => 'altos_network_export',
                'import' => 'altos_network_import',
            ],
            'text' => self::text(),
        ];
        if ($section === 'rules') {
            $out['rules'] = self::rules_data();
        }
        return $out;
    }

    /** Target of the rules section: ?scope=<key>, Global when missing or unknown. */
    public static function scope(array $targets): string {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing.
        $key = isset($_GET['scope']) ? sanitize_key(wp_unslash($_GET['scope'])) : '';
        return isset($targets[$key]) ? $key : ALTOS_Page_Admin_Screens::GLOBAL_KEY;
    }

    /**
     * Rows of the rules section: the targets, the shown one and per installed plugin its own network rule and the
     * network rule it inherits.
     */
    private static function rules_data(): array {
        $targets = ALTOS_Network::targets();
        $key = self::scope($targets);
        $rules = ALTOS_Network::rules();
        $locks = ALTOS_Network::clean_locks(ALTOS_Network::enforced(), $rules);
        $core = SAPM_Core::init();
        $rows = [];
        foreach (ALTOS_Network::plugins() as $file => $name) {
            $own = $core->get_rule_state(isset($rules[$key]) && is_array($rules[$key]) ? $rules[$key] : [], $file);
            $rows[] = [
                'file' => $file,
                'name' => $name,
                'own' => $own ?? 'default',
                'inherited' => ALTOS_Network::inherited($rules, $targets, $key, $file),
                'locked' => !empty($locks[$key][$file]),
                'lockedFrom' => ALTOS_Network::inherited_lock($locks, $targets, $key, $file),
                'deferOk' => $core->can_defer($file),
                'protected' => class_exists('SAPM_Database') && SAPM_Database::is_protected_plugin($file),
            ];
        }
        return [
            'key' => $key,
            'target' => $targets[$key],
            'targets' => $targets,
            'plugins' => $rows,
            'count' => ALTOS_Network::count_rules($rules),
            'locks' => (int) array_sum(array_map('count', $locks)),
        ];
    }

    /** @return array<string,string> Texts of the page script. */
    private static function text(): array {
        return [
            'working' => __('Working...', 'altos'),
            'removeTitle' => __('Remove the MU loader?', 'altos'),
            'removeText' => __('ALTOS stops filtering plugins on every site of the network until the loader is installed again.', 'altos'),
            'removeButton' => __('Remove loader', 'altos'),
            'conflict' => __('Reload the page and try again.', 'altos'),
            'leave' => __('Leave without saving the changes?', 'altos'),
            'leaveButton' => __('Leave', 'altos'),
            'importTitle' => __('Replace the network rules?', 'altos'),
            /* translators: 1: number of rules in the file, 2: number of network rules now */
            'importText' => __('Rules in the file: %1$s. Network rules now stored, which they replace: %2$s.', 'altos'),
            /* translators: %s: number of locked rules */
            'importLocks' => __('Locked on every site: %s.', 'altos'),
            /* translators: %s: number of locked rules the import replaces */
            'importLocksNow' => __('Locks now stored, which the import replaces: %s.', 'altos'),
            /* translators: %s: list of plugin names */
            'importUnknown' => __('Skipped, not installed in this network: %s.', 'altos'),
            /* translators: %d: number of rules */
            'importSkipped' => __('Skipped, unknown screens or screens without rules: %d.', 'altos'),
            'importButton' => __('Replace rules', 'altos'),
            'importEmpty' => __('The file has no admin screen rules for this network.', 'altos'),
            'unsavedFirst' => __('Save or discard your changes first.', 'altos'),
        ];
    }

    public static function render(): void {
        if (!self::can_manage()) {
            wp_die(esc_html__('Sorry, you are not allowed to access this page.', 'altos'), '', ['response' => 403]);
        }
        $section = self::section();
        $sections = self::sections();
        $theme = ALTOS_Admin_App::theme();
        $data = self::data($section);
        $status = self::status((array) $data['loader'], (array) $data['summary']);
        $notices = self::$notices;
        include __DIR__ . '/templates/network.php';
    }
}
