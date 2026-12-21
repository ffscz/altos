<?php
/**
 * ALTOS admin app: top-level menu, router, shell, assets and UI preferences.
 *
 * URL: admin.php?page=altos&view=<view>&section=<section>. Old links (options-general.php?page=altos,
 * &sapm_tab=..., &legacy=1 of the removed 1.x screen) redirect here.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class ALTOS_Admin_App {

    public const SLUG = 'altos';
    public const HOOK = 'toplevel_page_altos';
    public const THEME_META = 'altos_ui_theme';
    public const MODE_META = 'altos_ui_mode';

    /** @var bool */
    private static $booted = false;

    /** @var string Admin notices captured while the shell is rendered */
    private static $notices = '';

    /** @var int|null */
    private static $notices_level = null;

    /** @var array<string,ALTOS_UI_Page>|null Registered pages, built on first use */
    private static $pages = null;

    /**
     * URL of a view of the new UI.
     */
    public static function url(string $view = '', string $section = ''): string {
        $args = ['page' => self::SLUG];
        if ($view !== '' && $view !== 'overview') {
            $args['view'] = $view;
        }
        if ($section !== '') {
            $args['section'] = $section;
        }
        return add_query_arg($args, admin_url('admin.php'));
    }

    public static function init(): void {
        if (self::$booted) {
            return;
        }
        self::$booted = true;

        add_action('admin_menu', [self::class, 'register_menu']);
        add_action('admin_init', [self::class, 'maybe_redirect'], 1);
        add_action('admin_enqueue_scripts', [self::class, 'enqueue']);

        add_action('wp_ajax_altos_ui_theme', [self::class, 'ajax_theme']);
        add_action('wp_ajax_altos_ui_mode', [self::class, 'ajax_mode']);
        add_action('wp_ajax_altos_ui_save', [self::class, 'ajax_save']);
        // admin-ajax.php runs admin_init before wp_ajax_*, so pages added by other plugins are known by then.
        add_action('admin_init', [self::class, 'register_page_ajax'], 5);
    }

    /**
     * Registered pages: files pages/page-*.php (loaded once), ALTOS_UI_Page::register() and the altos_ui_pages
     * filter (id => instance or class name). Pages with an invalid id are skipped.
     *
     * @return array<string,ALTOS_UI_Page>
     */
    public static function pages(): array {
        if (self::$pages !== null) {
            return self::$pages;
        }
        require_once __DIR__ . '/class-altos-ui-page.php';
        require_once __DIR__ . '/class-altos-ui-store.php';
        require_once __DIR__ . '/class-altos-change-summary.php';
        static $loaded = false;
        if (!$loaded) {
            $loaded = true;
            foreach (glob(__DIR__ . '/pages/page-*.php') ?: [] as $file) {
                require_once $file;
            }
        }
        $pages = [];
        foreach ((array) apply_filters('altos_ui_pages', ALTOS_UI_Page::registered()) as $item) {
            $page = ALTOS_UI_Page::instance($item);
            if ($page !== null) {
                $pages[$page->id()] = $page;
            }
        }
        return self::$pages = $pages;
    }

    /** Forget the built page list (after a late registration, and in tests). */
    public static function forget_pages(): void {
        self::$pages = null;
    }

    /**
     * Page that renders a view and section: the page that claims the section, else the page that owns the
     * whole view, else null (the built-in template of the view is shown).
     */
    public static function page_for(string $view, string $section = ''): ?ALTOS_UI_Page {
        $whole = null;
        foreach (self::pages() as $page) {
            if ($page->view() !== $view) {
                continue;
            }
            $sections = $page->sections();
            if (!$sections) {
                $whole = $whole ?? $page;
            } elseif (array_key_exists($section, $sections)) {
                return $page;
            }
        }
        return $whole;
    }

    /**
     * Views of the app: label, icon, sidebar group and sections (key => label, '' is the first).
     */
    public static function views(): array {
        $views = self::builtin_views();
        foreach (self::pages() as $page) {
            $key = $page->view();
            $own = $page->sections();
            if (!isset($views[$key])) {
                $views[$key] = ['label' => $page->title(), 'icon' => 'dash', 'group' => '', 'sections' => []];
            } elseif (!$own) {
                $views[$key]['label'] = $page->title();
            }
            if ($page->icon() !== null) {
                $views[$key]['icon'] = (string) $page->icon();
            }
            if ($page->group() !== null) {
                $views[$key]['group'] = (string) $page->group();
            }
            foreach ($own as $sec => $label) {
                $views[$key]['sections'][(string) $sec] = (string) $label;
            }
        }
        return $views;
    }

    /**
     * Built-in views: fallback for views no page renders yet.
     */
    private static function builtin_views(): array {
        return [
            'overview' => [
                'label' => __('Overview', 'altos'),
                'icon' => 'dash',
                'group' => '',
                'sections' => [],
            ],
            'rules' => [
                'label' => __('Rules', 'altos'),
                'icon' => 'sliders',
                'group' => __('Rules', 'altos'),
                'sections' => [
                    '' => __('Admin screens', 'altos'),
                    'frontend' => __('Frontend', 'altos'),
                    'request-types' => __('Request types', 'altos'),
                    'conditions' => __('Conditions', 'altos'),
                ],
            ],
            'suggestions' => [
                'label' => __('Suggestions', 'altos'),
                'icon' => 'bulb',
                'group' => __('Insights', 'altos'),
                'sections' => [],
            ],
            'performance' => [
                'label' => __('Performance', 'altos'),
                'icon' => 'activity',
                'group' => __('Insights', 'altos'),
                'sections' => [],
            ],
            'tools' => [
                'label' => __('Tools', 'altos'),
                'icon' => 'wrench',
                'group' => __('System', 'altos'),
                'sections' => [
                    '' => __('Dependencies', 'altos'),
                    'updates' => __('Update Optimizer', 'altos'),
                ],
            ],
            'settings' => [
                'label' => __('Settings', 'altos'),
                'icon' => 'shield',
                'group' => __('System', 'altos'),
                'sections' => [],
            ],
        ];
    }

    /**
     * Sidebar menu: flat groups of items as in the design (Rules, Insights, Safety, System). An item links to one
     * view and section and is current for the sections in 'match' ('*' = every section of the view no other item
     * claims). Views and sections of pages that no item covers are added at the end of their group (or a group of
     * their own), so a page added by another plugin is reachable.
     *
     * Filter altos_ui_menu ($groups, $mode): add, remove or reorder items, for example to hide items in Simple
     * mode. An item: id, label, icon, view, section, match, badge (int, shown when > 0), modes (simple, advanced).
     *
     * @return array<int,array{id:string,label:string,items:array<int,array<string,mixed>>}>
     */
    public static function menu(string $mode = ''): array {
        $mode = in_array($mode, ['simple', 'advanced'], true) ? $mode : self::mode();
        $both = ['simple', 'advanced'];
        $item = static function (string $id, string $label, string $icon, string $view, string $section = '', array $match = []) use ($both): array {
            return [
                'id' => $id,
                'label' => $label,
                'icon' => $icon,
                'view' => $view,
                'section' => $section,
                'match' => $match ?: [$section],
                'badge' => 0,
                'modes' => $both,
            ];
        };
        $groups = [
            ['id' => 'main', 'label' => '', 'items' => [
                $item('overview', __('Overview', 'altos'), 'nav-overview', 'overview', '', ['*']),
            ]],
            ['id' => 'rules', 'label' => __('Rules', 'altos'), 'items' => [
                $item('admin-screens', __('Admin screens', 'altos'), 'nav-screens', 'rules', ''),
                $item('frontend', __('Frontend', 'altos'), 'nav-frontend', 'rules', 'frontend'),
                $item('request-types', __('Request types', 'altos'), 'nav-requests', 'rules', 'request-types'),
                $item('conditions', __('Conditions', 'altos'), 'nav-conditions', 'rules', 'conditions'),
                $item('assets', __('Assets', 'altos'), 'nav-assets', 'rules', 'assets'),
            ]],
            ['id' => 'insights', 'label' => __('Insights', 'altos'), 'items' => [
                $item('suggestions', __('Suggestions', 'altos'), 'nav-suggestions', 'suggestions', '', ['*']),
                $item('performance', __('Performance', 'altos'), 'nav-performance', 'performance', '', ['*']),
            ]],
            ['id' => 'safety', 'label' => __('Safety', 'altos'), 'items' => [
                $item('dependencies', __('Dependencies', 'altos'), 'nav-deps', 'tools', ''),
            ]],
            ['id' => 'system', 'label' => __('System', 'altos'), 'items' => [
                $item('update-optimizer', __('Update Optimizer', 'altos'), 'nav-updates', 'tools', 'updates'),
                $item('tools', __('Tools', 'altos'), 'nav-tools', 'tools', 'maintenance', ['maintenance', '*']),
                $item('settings', __('Settings', 'altos'), 'nav-settings', 'settings', '', ['*']),
            ]],
        ];
        $groups[2]['items'][0]['badge'] = self::open_suggestions();

        // Views and sections no item covers (pages of other plugins): one item each.
        $views = self::views();
        foreach ($views as $view => $info) {
            $sections = $info['sections'] ? array_keys($info['sections']) : [''];
            foreach ($sections as $section) {
                $section = (string) $section;
                if (self::menu_find($groups, (string) $view, $section) !== null) {
                    continue;
                }
                $label = $info['sections'] ? (string) $info['sections'][$section] : (string) $info['label'];
                $group_label = (string) $info['group'];
                $index = null;
                foreach ($groups as $i => $group) {
                    if ($group['label'] === $group_label) {
                        $index = $i;
                        break;
                    }
                }
                if ($index === null) {
                    $groups[] = ['id' => sanitize_key($group_label !== '' ? $group_label : 'more'), 'label' => $group_label, 'items' => []];
                    $index = count($groups) - 1;
                }
                $groups[$index]['items'][] = $item(sanitize_key($view . '-' . $section), $label, (string) $info['icon'], (string) $view, $section);
            }
        }

        $groups = apply_filters('altos_ui_menu', $groups, $mode);
        $clean = [];
        foreach ((array) $groups as $group) {
            if (!is_array($group) || !isset($group['items']) || !is_array($group['items'])) {
                continue;
            }
            $items = [];
            foreach ($group['items'] as $it) {
                if (!is_array($it) || (string) ($it['label'] ?? '') === '' || !isset($views[(string) ($it['view'] ?? '')])) {
                    continue;
                }
                $modes = isset($it['modes']) && is_array($it['modes']) ? $it['modes'] : $both;
                if (!in_array($mode, $modes, true)) {
                    continue;
                }
                $section = (string) ($it['section'] ?? '');
                $items[] = [
                    'id' => sanitize_key((string) ($it['id'] ?? $it['view'] . '-' . $section)),
                    'label' => (string) $it['label'],
                    'icon' => (string) ($it['icon'] ?? ''),
                    'view' => (string) $it['view'],
                    'section' => $section,
                    'match' => isset($it['match']) && is_array($it['match']) && $it['match'] ? array_map('strval', $it['match']) : [$section],
                    'badge' => max(0, (int) ($it['badge'] ?? 0)),
                    'modes' => $modes,
                    'url' => self::url((string) $it['view'], $section),
                ];
            }
            if ($items) {
                $clean[] = ['id' => sanitize_key((string) ($group['id'] ?? '')), 'label' => (string) ($group['label'] ?? ''), 'items' => $items];
            }
        }
        return $clean;
    }

    /**
     * Menu item for a view and section: the item whose 'match' lists the section, else (with $wildcard) the item
     * of the view with '*'. Returns [group index, item index] or null.
     *
     * @return array{0:int,1:int}|null
     */
    public static function menu_find(array $groups, string $view, string $section, bool $wildcard = true): ?array {
        $any = null;
        foreach ($groups as $g => $group) {
            foreach ($group['items'] as $i => $it) {
                if (($it['view'] ?? '') !== $view) {
                    continue;
                }
                $match = isset($it['match']) && is_array($it['match']) ? $it['match'] : [(string) ($it['section'] ?? '')];
                if (in_array($section, $match, true)) {
                    return [$g, $i];
                }
                if ($any === null && in_array('*', $match, true)) {
                    $any = [$g, $i];
                }
            }
        }
        return $wildcard ? $any : null;
    }

    /**
     * Breadcrumb of the top bar: ALTOS / group / page (2 levels for a page without a group, and in Simple mode,
     * whose menu shows no groups). The last level is the menu item, or the section label when the item stands for
     * several sections (Tools > Change log).
     *
     * @return array<int,array{label:string,url:string}>
     */
    public static function breadcrumb(array $groups, string $view, string $section, string $mode = 'advanced'): array {
        $crumb = [['label' => 'ALTOS', 'url' => self::url()]];
        $found = self::menu_find($groups, $view, $section);
        $views = self::views();
        if ($found === null) {
            $crumb[] = ['label' => (string) ($views[$view]['label'] ?? ''), 'url' => ''];
            return $crumb;
        }
        $group = $groups[$found[0]];
        $it = $group['items'][$found[1]];
        if ($group['label'] !== '' && $mode !== 'simple') {
            $crumb[] = ['label' => $group['label'], 'url' => ''];
        }
        $label = $it['label'];
        if ($section !== $it['section'] && isset($views[$view]['sections'][$section])) {
            $label = (string) $views[$view]['sections'][$section];
        }
        $crumb[] = ['label' => $label, 'url' => ''];
        return $crumb;
    }

    /**
     * Open suggestions for the badge of the Suggestions item: the cached count of the Overview page (ten minutes
     * per version of the rules). Filter altos_ui_open_suggestions.
     */
    public static function open_suggestions(): int {
        $count = 0;
        $pages = self::pages();
        $overview = $pages['overview'] ?? null;
        if ($overview !== null && method_exists($overview, 'suggestion_counts')) {
            try {
                $counts = $overview->suggestion_counts();
                $count = is_array($counts) ? (int) ($counts['open'] ?? 0) : 0;
            } catch (\Throwable $e) {
                $count = 0;
            }
        }
        return max(0, (int) apply_filters('altos_ui_open_suggestions', $count));
    }

    /**
     * Status card at the bottom of the sidebar: filtering state, a line of facts and the safe mode link.
     *
     * @return array{tone:string,title:string,facts:array<int,string>,link:array{label:string,url:string}}
     */
    public static function status(): array {
        $status = [];
        $pages = self::pages();
        $tools = $pages['tools'] ?? null;
        if ($tools !== null && method_exists($tools, 'loader_status')) {
            $status = $tools->loader_status();
        }
        $loader = (string) ($status['state'] ?? 'unknown');
        $safe = class_exists('ALTOS_Signed_Access_UI') && method_exists('ALTOS_Signed_Access_UI', 'safe_mode_active') && ALTOS_Signed_Access_UI::safe_mode_active();
        $active = (array) get_option('active_plugins', []);
        if (function_exists('is_multisite') && is_multisite()) {
            $active = array_merge($active, array_keys((array) get_site_option('active_sitewide_plugins', [])));
        }
        $active = count(array_unique(array_map('strval', $active)));

        $loader_text = [
            'ok' => __('MU loader installed', 'altos'),
            'missing' => __('MU loader not installed', 'altos'),
            'outdated' => __('MU loader outdated', 'altos'),
            'inactive' => __('MU loader not running', 'altos'),
        ];
        $facts = [$loader_text[$loader] ?? __('MU loader unknown', 'altos')];
        /* translators: %d: number of active plugins */
        $facts[] = sprintf(_n('%d active plugin', '%d active plugins', $active, 'altos'), $active);
        if (function_exists('wp_using_ext_object_cache') && wp_using_ext_object_cache()) {
            $facts[] = __('rules cached', 'altos');
        }

        $op = static function (string $name): string {
            return class_exists('ALTOS_Signed_Access_UI') ? ALTOS_Signed_Access_UI::op_url($name) : self::url('tools', 'maintenance');
        };
        if ($safe) {
            return [
                'tone' => 'warn',
                'title' => __('Safe mode on', 'altos'),
                'facts' => $facts,
                'link' => ['label' => __('Stop safe mode', 'altos'), 'url' => $op('stop')],
            ];
        }
        $title = !empty($status['running']) ? __('Filtering active', 'altos') : __('Filtering not active', 'altos');
        $admin_on = !class_exists('SAPM_Core') || SAPM_Core::admin_filtering_enabled();
        if (!empty($status['running']) && !$admin_on) {
            $title = __('Admin filtering off', 'altos');
        }
        return [
            'tone' => $loader === 'ok' && $admin_on ? 'ok' : 'warn',
            'title' => $title,
            'facts' => $facts,
            'link' => ['label' => __('Start safe mode', 'altos'), 'url' => $op('start')],
        ];
    }

    /**
     * Is this the screen of the app?
     */
    public static function is_app_screen(): bool {
        return ($GLOBALS['hook_suffix'] ?? '') === self::HOOK;
    }

    /** Help link of the top bar in Simple mode (design screens 20 and 21). */
    public const HELP_URL = 'https://wordpress.org/plugins/altos/#faq';

    /**
     * Top bar actions of a page (ALTOS_UI_Page::topbar_actions()) and items of the Actions menu (common_actions()
     * first, then ALTOS_UI_Page::actions_menu()). Filters altos_ui_topbar_actions and altos_ui_actions_menu.
     * Simple mode has no Actions menu and ends with a Help link (screens 20 and 21); in Advanced the Actions menu ends
     * with Help and FAQ (the FAQ on WordPress.org). A page can leave the Actions menu out (ALTOS_UI_Page::show_actions_menu()). 'changes' is false when the page shows a change bar of its
     * own (a 'save' action with 'buttons' => false), so the top bar has no unsaved changes counter.
     *
     * @return array{actions:array<int,mixed>,menu:array<int,mixed>,changes:bool}
     */
    public static function topbar(?ALTOS_UI_Page $page, string $section, array $data): array {
        $simple = self::mode() === 'simple';
        $actions = $page !== null ? $page->topbar_actions($section, $data) : [];
        if ($simple) {
            $actions[] = ['label' => __('Help', 'altos'), 'icon' => 'top-help', 'href' => self::HELP_URL, 'attrs' => ['target' => '_blank', 'rel' => 'noopener noreferrer']];
        }
        $menu = [];
        if (!$simple && ($page === null || $page->show_actions_menu($section, $data))) {
            $menu = self::common_actions($page !== null ? $page->view() : '', $section);
            if ($page !== null) {
                $menu = array_merge($menu, $page->actions_menu($section, $data));
            }
            $menu[] = ['label' => __('Help and FAQ', 'altos'), 'href' => self::HELP_URL, 'icon' => 'top-help', 'attrs' => ['target' => '_blank', 'rel' => 'noopener noreferrer']];
        }
        $actions = array_values(array_filter((array) apply_filters('altos_ui_topbar_actions', $actions, $page, $section), 'is_array'));
        $changes = true;
        foreach ($actions as $action) {
            if (($action['type'] ?? '') === 'save') {
                $changes = ($action['buttons'] ?? true) !== false;
                break;
            }
        }
        return [
            'actions' => $actions,
            'menu' => array_values(array_filter((array) apply_filters('altos_ui_actions_menu', $menu, $page, $section), 'is_array')),
            'changes' => $changes,
        ];
    }

    /**
     * Items every Actions menu starts with: Export and import, Change log (left out on their own screen).
     *
     * @return array<int,array{label:string,href:string,icon:string}>
     */
    private static function common_actions(string $view, string $section): array {
        $items = [];
        if (!($view === 'tools' && $section === 'maintenance')) {
            $items[] = ['label' => __('Export and import', 'altos'), 'href' => self::url('tools', 'maintenance') . '#altos-tools-export', 'icon' => 'arrows'];
        }
        if (!($view === 'tools' && $section === 'changelog')) {
            $items[] = ['label' => __('Change log', 'altos'), 'href' => self::url('tools', 'changelog'), 'icon' => 'activity'];
        }
        return $items;
    }

    /**
     * Put the admin notices block right after the page header (the first div.altos-head of the page markup), or
     * before the page when it has no header.
     */
    public static function place_notices(string $html, string $block): string {
        // The page header: the first div whose class list has altos-head (pages add their own classes to it).
        if (!preg_match('/<div\s[^>]*?class="(?:[^"]*\s)?altos-head(?:\s[^"]*)?"/i', $html, $hm, PREG_OFFSET_CAPTURE)) {
            return $block . $html;
        }
        $start = $hm[0][1];
        $depth = 0;
        $offset = $start;
        while (preg_match('/<(\/?)div\b[^>]*>/i', $html, $m, PREG_OFFSET_CAPTURE, $offset)) {
            $depth += $m[1][0] === '/' ? -1 : 1;
            $offset = $m[0][1] + strlen($m[0][0]);
            if ($depth === 0) {
                return substr($html, 0, $offset) . $block . substr($html, $offset);
            }
        }
        return $block . $html;
    }

    /**
     * Current view and section from the query string, both validated against views().
     *
     * @return array{view:string,section:string}
     */
    public static function route(): array {
        $views = self::views();
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing.
        $view = isset($_GET['view']) ? sanitize_key(wp_unslash($_GET['view'])) : 'overview';
        if (!isset($views[$view])) {
            $view = 'overview';
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing.
        $section = isset($_GET['section']) ? sanitize_key(wp_unslash($_GET['section'])) : '';
        if (!isset($views[$view]['sections'][$section])) {
            $section = '';
        }
        return ['view' => $view, 'section' => $section];
    }

    public static function register_menu(): void {
        add_menu_page(
            'ALTOS',
            'ALTOS',
            'manage_options',
            self::SLUG,
            [self::class, 'render'],
            'dashicons-filter',
            81
        );
        // Settings > ALTOS stays as a link to the app (a URL slug, so no second page is registered).
        add_submenu_page('options-general.php', 'ALTOS', 'ALTOS', 'manage_options', 'admin.php?page=' . self::SLUG);
    }

    /**
     * Redirect old URLs: options-general.php?page=altos, &sapm_tab=... and &legacy=1 to the matching view.
     * Runs on admin_init, before WordPress checks that the requested page is registered.
     */
    public static function maybe_redirect(): void {
        if (wp_doing_ajax() || !current_user_can('manage_options')) {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing.
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        if ($page !== self::SLUG) {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing.
        if (isset($_GET['view'], $_GET['section']) && sanitize_key(wp_unslash($_GET['view'])) === 'tools' && sanitize_key(wp_unslash($_GET['section'])) === 'transfer') {
            wp_safe_redirect(self::url('tools', 'maintenance') . '#altos-tools-export');
            exit;
        }
        $pagenow = $GLOBALS['pagenow'] ?? '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing.
        $tab = isset($_GET['sapm_tab']) ? sanitize_key(wp_unslash($_GET['sapm_tab'])) : '';

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing.
        if ($pagenow !== 'options-general.php' && $tab === '' && !isset($_GET['legacy'])) {
            return;
        }

        $map = [
            'admin' => ['rules', ''],
            'frontend' => ['rules', 'frontend'],
            'optimizer' => ['tools', 'updates'],
        ];
        $target = $map[$tab] ?? ['overview', ''];
        wp_safe_redirect(self::url($target[0], $target[1]));
        exit;
    }

    public static function enqueue($hook = ''): void {
        if ($hook !== self::HOOK) {
            return;
        }

        self::pages();
        $css = ALTOS_UI_Page::asset('assets/ui/altos-ui.css');
        $js = ALTOS_UI_Page::asset('assets/ui/altos-ui.js');

        wp_enqueue_style('altos-ui', SAPM_PLUGIN_URL . $css, ['common', 'forms'], SAPM_VERSION);
        wp_add_inline_style('altos-ui', self::wp_chrome_css());
        wp_enqueue_script('altos-ui', SAPM_PLUGIN_URL . $js, [], SAPM_VERSION, true);
        wp_add_inline_script('altos-ui', 'window.altosUIConfig = ' . wp_json_encode(self::js_config(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) . ';', 'before');
        // Interface mode switch in the sidebar: saved per user, then the page reloads in the new mode.
        wp_add_inline_script('altos-ui', "document.addEventListener('altos:segment',function(e){var d=e.detail||{};if(!d.group||d.group.id!=='altos-mode'||!window.altosUI){return;}var c=window.altosUIConfig||{};window.altosUI.ajax(c.modeAction||'altos_ui_mode',{mode:d.value}).then(function(){window.location.reload();}).catch(function(err){window.altosUI.toast(err.message,'error');});});", 'after');

        // Sidebar search (N14), index in the data attribute of #altos-nav-q; its styles are in altos-ui.css.
        wp_enqueue_script('altos-search', SAPM_PLUGIN_URL . ALTOS_UI_Page::asset('assets/ui/altos-search.js'), ['altos-ui'], SAPM_VERSION, true);

        $route = self::route();
        $page = self::page_for($route['view'], $route['section']);
        if ($page !== null && current_user_can($page->capability())) {
            foreach ($page->styles() as $handle => $file) {
                wp_enqueue_style($handle, SAPM_PLUGIN_URL . $file, ['altos-ui'], SAPM_VERSION);
            }
            foreach ($page->scripts() as $handle => $file) {
                wp_enqueue_script($handle, SAPM_PLUGIN_URL . $file, ['altos-ui'], SAPM_VERSION, true);
            }
        }

        add_action('admin_head', [self::class, 'preload_font']);
        self::capture_notices();
    }

    public static function preload_font(): void {
        printf(
            '<link rel="preload" href="%s" as="font" type="font/woff2" crossorigin>' . "\n",
            esc_url(SAPM_PLUGIN_URL . 'assets/fonts/geist-latin.woff2')
        );
    }

    /**
     * The app fills the admin content area; WordPress padding and the footer go away on this page only (also on
     * Network Admin > ALTOS).
     */
    public static function wp_chrome_css(): string {
        return '#wpcontent{padding-inline-start:0}#wpbody-content{padding-bottom:0}#wpfooter{display:none}'
            . '.altos-ui .altos-app{position:fixed;inset-block:var(--wp-admin--admin-bar--height, 32px) 0;inset-inline:160px 0;height:auto}'
            . '.folded .altos-ui .altos-app{inset-inline-start:36px}.altos-ui .altos-scroll{overscroll-behavior:contain}'
            . '@media (max-width:960px){.auto-fold .altos-ui .altos-app{inset-inline-start:36px}}'
            . '@media (max-width:782px){.altos-ui .altos-app,.folded .altos-ui .altos-app,.auto-fold .altos-ui .altos-app{inset-inline-start:0}}'
            . '.altos-ui :where(h1,h2,h3):where(:not(.notice *)){color:inherit}'
            . '.altos-ui a:focus{box-shadow:none}';
    }

    private static function js_config(): array {
        return [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('sapm_nonce'),
            'saveAction' => 'altos_ui_save',
            'themeAction' => 'altos_ui_theme',
            'modeAction' => 'altos_ui_mode',
            'appUrl' => self::url(),
            'mode' => self::mode(),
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
     * Admin notices of other plugins are printed inside the app page instead of above it.
     */
    private static function capture_notices(): void {
        foreach (['admin_notices', 'network_admin_notices', 'user_admin_notices'] as $hook) {
            add_action($hook, [self::class, 'notices_start'], PHP_INT_MIN);
        }
        add_action('all_admin_notices', [self::class, 'notices_end'], PHP_INT_MAX);
    }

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

    /**
     * Theme of the current user: light, dark or auto (follows the system).
     */
    public static function theme(): string {
        $theme = (string) get_user_meta(get_current_user_id(), self::THEME_META, true);
        return in_array($theme, ['light', 'dark', 'auto'], true) ? $theme : 'auto';
    }

    /**
     * Interface mode of the current user. Existing installs (rules already saved) default to advanced.
     */
    public static function mode(): string {
        $mode = (string) get_user_meta(get_current_user_id(), self::MODE_META, true);
        if (in_array($mode, ['simple', 'advanced'], true)) {
            return $mode;
        }
        return self::is_existing_install() ? 'advanced' : 'simple';
    }

    private static function is_existing_install(): bool {
        foreach (['sapm_request_type_rules', 'sapm_plugin_rules', 'sapm_rules'] as $option) {
            if (get_option($option, null) !== null) {
                return true;
            }
        }
        return false;
    }

    public static function render(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Sorry, you are not allowed to access this page.', 'altos'), '', ['response' => 403]);
        }

        $route = self::route();
        $views = self::views();
        $view = $route['view'];
        $section = $route['section'];
        $theme = self::theme();
        $mode = self::mode();
        $notices = self::$notices;
        $template = __DIR__ . '/templates/views/' . $view . '.php';
        $page = self::page_for($view, $section);
        if ($page !== null && !current_user_can($page->capability())) {
            wp_die(esc_html__('Sorry, you are not allowed to access this page.', 'altos'), '', ['response' => 403]);
        }
        $page_data = $page !== null ? $page->data($section) : [];
        $menu = self::menu($mode);
        $crumb = self::breadcrumb($menu, $view, $section, $mode);
        $status = self::status();
        $topbar = self::topbar($page, $section, $page_data);

        include __DIR__ . '/templates/shell.php';
    }

    /**
     * JSON for an HTML attribute. esc_attr() does not encode existing entities again, so "&lt;" in the data
     * would come back as "<" after the browser decodes the attribute: the hex flags leave no "&", "<", ">",
     * or quote in the JSON, and the value survives the attribute and JSON.parse() unchanged.
     *
     * @param mixed $data
     */
    public static function json_attr($data): string {
        return esc_attr((string) wp_json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT));
    }

    // -- AJAX ------------------------------------------------------------------

    private static function check_ajax(string $capability = 'manage_options'): void {
        if (!check_ajax_referer('sapm_nonce', 'sapm_nonce', false)) {
            wp_send_json_error(['code' => 'bad_nonce', 'message' => __('The page has expired. Reload it and try again.', 'altos')], 403);
        }
        if (!current_user_can('manage_options') || !current_user_can($capability)) {
            wp_send_json_error(['code' => 'forbidden', 'message' => __('You are not allowed to do this.', 'altos')], 403);
        }
    }

    /**
     * Register the AJAX actions of all pages. Each action checks the nonce (sapm_nonce) and the page
     * capability, then sends the array returned by the page callable, or its WP_Error with the error status.
     * Action names must start with altos_; the first page that claims a name keeps it.
     */
    public static function register_page_ajax(): void {
        if (!wp_doing_ajax()) {
            return;
        }
        // Loading the pages costs a glob and a dozen files: skip it for other plugins' calls and for visitors.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- routing only, the handler checks the nonce.
        $requested = isset($_REQUEST['action']) && is_string($_REQUEST['action']) ? sanitize_key(wp_unslash($_REQUEST['action'])) : '';
        if (strpos($requested, 'altos_') !== 0 || !current_user_can('manage_options')) {
            return;
        }
        $taken = ['altos_ui_theme' => true, 'altos_ui_mode' => true, 'altos_ui_save' => true];
        foreach (self::pages() as $page) {
            foreach ($page->ajax_actions() as $action => $callback) {
                $action = (string) $action;
                if (isset($taken[$action]) || !preg_match('/^altos_[a-z0-9_]+$/', $action) || !is_callable($callback)) {
                    continue;
                }
                $taken[$action] = true;
                add_action('wp_ajax_' . $action, static function () use ($page, $callback) {
                    self::dispatch_page_ajax($page, $callback);
                });
            }
        }
    }

    /**
     * Run one page AJAX callable after the checks and send its result.
     */
    public static function dispatch_page_ajax(ALTOS_UI_Page $page, callable $callback): void {
        self::check_ajax($page->capability());
        $result = call_user_func($callback);
        if (is_wp_error($result)) {
            $data = $result->get_error_data();
            $status = is_array($data) && isset($data['status']) ? (int) $data['status'] : 400;
            $extra = is_array($data) ? array_diff_key($data, ['status' => true]) : [];
            wp_send_json_error(array_merge($extra, ['code' => $result->get_error_code(), 'message' => $result->get_error_message()]), $status);
        }
        wp_send_json_success(is_array($result) ? $result : []);
    }

    public static function ajax_theme(): void {
        self::check_ajax();
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in check_ajax().
        $theme = isset($_POST['theme']) ? sanitize_key(wp_unslash($_POST['theme'])) : '';
        if (!in_array($theme, ['light', 'dark', 'auto'], true)) {
            wp_send_json_error(['code' => 'invalid', 'message' => __('Unknown theme.', 'altos')], 400);
        }
        update_user_meta(get_current_user_id(), self::THEME_META, $theme);
        wp_send_json_success(['theme' => $theme]);
    }

    public static function ajax_mode(): void {
        self::check_ajax();
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in check_ajax().
        $mode = isset($_POST['mode']) ? sanitize_key(wp_unslash($_POST['mode'])) : '';
        if (!in_array($mode, ['simple', 'advanced'], true)) {
            wp_send_json_error(['code' => 'invalid', 'message' => __('Unknown mode.', 'altos')], 400);
        }
        update_user_meta(get_current_user_id(), self::MODE_META, $mode);
        wp_send_json_success(['mode' => $mode]);
    }

    /**
     * Batch save of the app. Not wired yet: the views save through their own actions until F2.
     */
    public static function ajax_save(): void {
        self::check_ajax();
        wp_send_json_error(['code' => 'not_implemented', 'message' => __('Saving from this screen is not available yet.', 'altos')], 501);
    }
}
