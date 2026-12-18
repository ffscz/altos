<?php
/**
 * ALTOS node in the WordPress toolbar (admin and frontend) for administrators.
 *
 * Numbers come from the state of the current request (SAPM_Core: active plugins the filter saw,
 * plugins hidden and deferred, request type, plugin load time when it is measured). No queries.
 *
 * The file is loaded on admin_bar_init, which WordPress fires only when the toolbar is showing,
 * so anonymous visitors (the only ones full page caches serve) never load it. A node rendered
 * on the frontend also defines DONOTCACHEPAGE, in case a page cache stores pages of logged-in users.
 *
 * Panel contract: the "Manage plugins" item dispatches on document
 *   new CustomEvent('altos:open-panel', { cancelable: true, detail: { scope: 'admin'|'frontend', source: 'admin-bar', trigger: <a> } })
 * A panel that handles it calls event.preventDefault() and may return focus to detail.trigger on close.
 * Unhandled: the link goes to the rules page (its href).
 *
 * @package ALTOS
 */

if (!defined('ABSPATH')) {
    exit;
}

final class ALTOS_Admin_Bar {

    public const NODE = 'altos';
    public const HANDLE = 'altos-admin-bar';

    /** @var SAPM_Core|null */
    private static $core = null;

    /** @var bool */
    private static $booted = false;

    /**
     * Hooked to admin_bar_init (toolbar showing, user logged in). Registers the node for administrators.
     */
    public static function boot(SAPM_Core $core): void {
        if (self::$booted || !current_user_can('manage_options') || !self::enabled()) {
            return;
        }
        self::$booted = true;
        self::$core = $core;

        // Early in the left group (after the WordPress logo, before the site name), so a full toolbar wraps the other items, not this one.
        add_action('admin_bar_menu', [self::class, 'add_nodes'], 15);
        add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
        add_action('wp_enqueue_scripts', [self::class, 'enqueue']);
    }

    /**
     * Admin bar menu switch (Settings > Developer), then the filter altos_admin_bar_enabled.
     */
    public static function enabled(): bool {
        if (!class_exists('ALTOS_UI_Features', false)) {
            require_once __DIR__ . '/class-altos-ui-features.php';
        }
        return (bool) apply_filters('altos_admin_bar_enabled', ALTOS_UI_Features::enabled('admin_bar_menu'));
    }

    public static function enqueue(): void {
        if (!function_exists('is_admin_bar_showing') || !is_admin_bar_showing() || !current_user_can('manage_options')) {
            return;
        }
        $base = defined('SAPM_PLUGIN_URL') ? SAPM_PLUGIN_URL : '';
        $ver = defined('SAPM_VERSION') ? SAPM_VERSION : false;
        wp_enqueue_style(self::HANDLE, $base . 'assets/ui/admin-bar.css', ['admin-bar'], $ver);
        wp_enqueue_script(self::HANDLE, $base . 'assets/ui/admin-bar.js', [], $ver, true);
    }

    /**
     * Numbers of the current request.
     *
     * @return array{scope:string,request_type:string,context_key:string,context_label:string,active:int,loaded:int,skipped:int,deferred:int,plugin_ms:?float,sampled:bool,sampling:bool,bypass:bool,visitor_skipped:?int}
     */
    public static function collect(SAPM_Core $core, $frontend = null): array {
        $request_type = $core->get_request_type();
        $scope = is_admin() ? 'admin' : 'frontend';

        $seen = $core->get_seen_active_plugins();
        if (!$seen) {
            // Filtering off (ALTOS_DISABLE_FILTERING) or nothing filtered yet: the stored list, autoloaded.
            $seen = $core->get_active_plugins_raw();
        }
        $disabled = array_map('strval', $core->get_disabled_this_request());
        $deferred = array_map('strval', $core->get_deferred_this_request());
        $active = count(array_unique(array_merge(array_map('strval', $seen), $disabled, $deferred)));
        $skipped = count($disabled);

        $plugin_ms = null;
        $snapshot = $core->get_runtime_perf_snapshot();
        if (is_array($snapshot) && isset($snapshot['total_ms']) && (float) $snapshot['total_ms'] > 0) {
            $plugin_ms = (float) $snapshot['total_ms'];
        }

        $bypass = false;
        $visitor_skipped = null;
        // Admin requests of administrators are always sampled (1 in N); frontend sampling is a setting.
        $sampling = $scope === 'admin';
        if ($scope === 'admin') {
            $key = $core->get_current_screen_id();
            if ($key === '' && function_exists('get_current_screen')) {
                $screen = get_current_screen();
                $key = $screen ? (string) $screen->id : '';
            }
            $def = $key !== '' ? $core->match_screen_definition($key) : null;
            $label = $def ? $core->get_screen_label($def) : $key;
        } else {
            $key = '';
            $label = '';
            if ($frontend) {
                $key = (string) $frontend->detect_context();
                $defs = $frontend->get_context_definitions();
                $label = (string) ($defs[$key]['label'] ?? ucwords(str_replace('_', ' ', $key)));
                $bypass = (bool) $frontend->is_admin_bypass();
                $sampling = !empty($frontend->get_settings()['sampling_enabled']);
                if ($bypass) {
                    $visitor_skipped = count($frontend->get_visitor_skipped_preview());
                }
            }
        }

        return [
            'scope' => $scope,
            'request_type' => $request_type,
            'context_key' => (string) $key,
            'context_label' => (string) $label,
            'active' => $active,
            'loaded' => max(0, $active - $skipped),
            'skipped' => $skipped,
            'deferred' => count($deferred),
            'plugin_ms' => $plugin_ms,
            'sampled' => $core->is_perf_sampled() || $core->is_sampled_request(),
            'sampling' => $sampling,
            'bypass' => $bypass,
            'visitor_skipped' => $visitor_skipped,
        ];
    }

    /**
     * Links of the menu into the ALTOS app.
     *
     * @return array<string,string>
     */
    public static function links(string $scope): array {
        if (!class_exists('ALTOS_Admin_App')) {
            require_once __DIR__ . '/class-altos-admin-app.php';
        }
        return [
            'home' => ALTOS_Admin_App::url(),
            'rules' => $scope === 'frontend' ? ALTOS_Admin_App::url('rules', 'frontend') : ALTOS_Admin_App::url('rules'),
            'performance' => ALTOS_Admin_App::url('performance'),
            'settings' => ALTOS_Admin_App::url('settings'),
        ];
    }

    public static function format_ms(float $ms): string {
        $decimals = $ms < 10 ? 1 : 0;
        /* translators: %s: time in milliseconds */
        return sprintf(__('%s ms', 'altos'), number_format_i18n($ms, $decimals));
    }

    /**
     * Toolbar nodes (arguments for WP_Admin_Bar::add_node). Titles are escaped here, WP_Admin_Bar
     * prints them as HTML; href and meta title are escaped by WP_Admin_Bar itself.
     *
     * @param array $data  From collect().
     * @param array $links From links().
     * @return array<int,array>
     */
    public static function nodes(array $data, array $links): array {
        $frontend = $data['scope'] === 'frontend';
        $skipped = (int) $data['skipped'];
        $ms = $data['plugin_ms'] !== null ? self::format_ms((float) $data['plugin_ms']) : '';

        /* translators: %s: number of plugins */
        $badge = sprintf(_n('%s skipped', '%s skipped', $skipped, 'altos'), number_format_i18n($skipped));
        if ($ms !== '') {
            $badge .= ', ' . $ms;
        }
        $badge_class = 'altos-ab-badge' . ($skipped > 0 ? ' altos-ab-badge--on' : '');
        $icon = (defined('SAPM_PLUGIN_URL') ? SAPM_PLUGIN_URL : '') . 'assets/ui/altos-icon.png';

        $nodes = [];
        // The brand name is intentionally not translatable.
        $nodes[] = [
            'id' => self::NODE,
            'title' => '<img class="altos-ab-icon" src="' . esc_url($icon) . '" width="16" height="16" alt="">'
                . '<span class="ab-label altos-ab-label">ALTOS</span> '
                . '<span class="' . esc_attr($badge_class) . '">' . esc_html($badge) . '</span>',
            'href' => (string) ($links['home'] ?? ''),
            'meta' => [
                'class' => 'altos-ab',
                /* translators: %s: request time, for example "120 ms". */
                'title' => $ms !== '' ? sprintf(__('ALTOS: plugins of this request, %s', 'altos'), $ms) : __('ALTOS: plugins of this request', 'altos'),
            ],
        ];

        $where = $frontend ? __('This page', 'altos') : __('This screen', 'altos');
        $kicker = $data['context_label'] !== '' ? $where . ': ' . $data['context_label'] : $where;
        /* translators: 1: skipped plugins, 2: active plugins */
        $main = sprintf(__('%1$s of %2$s plugins skipped', 'altos'), number_format_i18n($skipped), number_format_i18n((int) $data['active']));
        if ($ms !== '') {
            $main = $ms . ', ' . $main;
        }
        /* translators: 1: loaded plugins, 2: active plugins */
        $sub = sprintf(__('Loaded %1$s of %2$s active', 'altos'), number_format_i18n((int) $data['loaded']), number_format_i18n((int) $data['active']));
        if ((int) $data['deferred'] > 0) {
            /* translators: %s: number of plugins */
            $sub .= ', ' . sprintf(__('%s deferred', 'altos'), number_format_i18n((int) $data['deferred']));
        }

        $summary = '<span class="altos-ab-kicker">' . esc_html($kicker) . '</span>'
            . '<span class="altos-ab-main"><span class="altos-ab-dot' . ($skipped > 0 ? ' altos-ab-dot--on' : '') . '" aria-hidden="true"></span>' . esc_html($main) . '</span>'
            . '<span class="altos-ab-sub">' . esc_html($sub) . '</span>';
        if (!empty($data['bypass'])) {
            $summary .= '<span class="altos-ab-sub altos-ab-note">' . esc_html(sprintf(
                /* translators: %s: number of plugins */
                _n('Admin bypass: you load all plugins, visitors skip %s.', 'Admin bypass: you load all plugins, visitors skip %s.', (int) $data['visitor_skipped'], 'altos'),
                number_format_i18n((int) $data['visitor_skipped'])
            )) . '</span>';
        }
        $nodes[] = [
            'id' => self::NODE . '-summary',
            'parent' => self::NODE,
            'title' => $summary,
            'meta' => ['class' => 'altos-ab-summary'],
        ];

        $nodes[] = [
            'id' => self::NODE . '-panel',
            'parent' => self::NODE,
            'title' => self::item('panel', $frontend ? __('Manage plugins on this page', 'altos') : __('Manage plugins on this screen', 'altos'), __('opens panel', 'altos')),
            'href' => (string) ($links['rules'] ?? ($links['home'] ?? '')),
            'meta' => ['class' => 'altos-ab-item altos-ab-item--panel'],
        ];

        $items = [
            'rules' => ['icon' => $frontend ? 'globe' : 'sliders', 'label' => $frontend ? __('Frontend rules', 'altos') : __('Admin screen rules', 'altos')],
            'performance' => ['icon' => 'activity', 'label' => __('Performance', 'altos')],
            'settings' => ['icon' => 'gear', 'label' => __('ALTOS settings', 'altos')],
        ];
        foreach ($items as $key => $item) {
            if (empty($links[$key])) {
                continue;
            }
            $nodes[] = [
                'id' => self::NODE . '-' . $key,
                'parent' => self::NODE,
                'title' => self::item($item['icon'], $item['label']),
                'href' => (string) $links[$key],
                'meta' => ['class' => 'altos-ab-item'],
            ];
            if ($key === 'rules') {
                $nodes[] = self::reload_node();
            }
        }

        /* translators: %s: request type such as admin or frontend */
        $meta = sprintf(__('Request type: %s', 'altos'), $data['request_type']);
        if ($data['context_key'] !== '') {
            /* translators: %s: screen key or frontend context id */
            $meta .= ', ' . sprintf($frontend ? __('Context: %s', 'altos') : __('Screen: %s', 'altos'), $data['context_key']);
        }
        if (!empty($data['sampled'])) {
            $sampling = __('Sampling on, this request was measured', 'altos');
        } elseif (!empty($data['sampling'])) {
            $sampling = __('Sampling on, this request was not measured', 'altos');
        } else {
            $sampling = __('Sampling off', 'altos');
        }
        $nodes[] = [
            'id' => self::NODE . '-meta',
            'parent' => self::NODE,
            'title' => '<span class="altos-ab-foot">' . esc_html($sampling) . '</span>',
            'meta' => ['class' => 'altos-ab-meta', 'title' => $meta],
        ];

        return $nodes;
    }

    /**
     * admin_bar_menu callback.
     *
     * @param WP_Admin_Bar $wp_admin_bar
     */
    public static function add_nodes($wp_admin_bar): void {
        if (!self::$core || !current_user_can('manage_options')) {
            return;
        }
        $frontend = null;
        if (!is_admin()) {
            if (!class_exists('SAPM_Frontend')) {
                return;
            }
            $frontend = SAPM_Frontend::init(self::$core);
            // Numbers of an administrator must never end up in a cached page.
            if (!defined('DONOTCACHEPAGE')) {
                define('DONOTCACHEPAGE', true); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- shared constant read by cache plugins.
            }
        }
        $data = self::collect(self::$core, $frontend);
        foreach (self::nodes($data, self::links($data['scope'])) as $node) {
            $wp_admin_bar->add_node($node);
        }
    }

    /**
     * "Reload with all plugins" of design 13, disabled: no one-request signed link loads every plugin yet (the
     * preview token keeps conditional rules, safe mode lasts the whole session). No href, so WordPress renders it
     * as a non-link item; admin-bar.js adds aria-disabled.
     */
    private static function reload_node(): array {
        return [
            'id' => self::NODE . '-reload',
            'parent' => self::NODE,
            'title' => self::item('shield', __('Reload with all plugins', 'altos'), __('this view only', 'altos')),
            'meta' => [
                'class' => 'altos-ab-item altos-ab-item--disabled',
                'title' => __('Not available yet. To load every plugin for your session, use Safe mode in ALTOS Tools.', 'altos'),
            ],
        ];
    }

    private static function item(string $icon, string $label, string $hint = ''): string {
        $out = self::svg($icon, 'altos-ab-i') . '<span class="altos-ab-text">' . esc_html($label) . '</span>';
        if ($hint !== '') {
            $out .= '<span class="altos-ab-hint">' . esc_html($hint) . '</span>';
        }
        return $out;
    }

    private static function svg(string $name, string $class): string {
        $paths = [
            'shield' => '<path d="M12 3l8 3v6c0 4.5-3.4 8.3-8 9-4.6-.7-8-4.5-8-9V6z"></path>',
            'panel' => '<path d="M4 5h16v14H4zM14 5v14"></path>',
            'globe' => '<path d="M12 3a9 9 0 1 0 0 18 9 9 0 1 0 0-18zM3 12h18M12 3c2.8 2.6 4 5.6 4 9s-1.2 6.4-4 9M12 3c-2.8 2.6-4 5.6-4 9s1.2 6.4 4 9"></path>',
            'sliders' => '<path d="M4 21v-7M4 10V3M12 21v-9M12 8V3M20 21v-5M20 12V3M1 14h6M9 8h6M17 16h6"></path>',
            'activity' => '<path d="M22 12h-4l-3 9L9 3l-3 9H2"></path>',
            'gear' => '<path d="M4 6h9M17 6h3M4 12h3M11 12h9M4 18h11M19 18h1M15 4v4M9 10v4M17 16v4"></path>',
        ];
        // Geometry is a static trusted string defined above.
        return '<svg class="' . esc_attr($class) . '" aria-hidden="true" focusable="false" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">'
            . ($paths[$name] ?? '') . '</svg>';
    }
}
