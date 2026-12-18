<?php
/**
 * Index of the sidebar search ("Search sections", N14): pages and sections of the app, the main settings
 * and the installed plugins. Built from data the request already has (views of the app, get_plugins(),
 * cached by WordPress) and printed as JSON in a data attribute of the search box; assets/ui/altos-search.js
 * matches it on the client, no request is made while typing.
 *
 * Entry: t = label, k = kind (page, section, setting, plugin), c = context shown under the label,
 * u = URL to open, w = extra words that match, f = id of the search field of the target page that
 * gets the label as filter (plugins only).
 *
 * @package ALTOS
 */

if (!defined('ABSPATH')) {
    exit;
}

final class ALTOS_UI_Search {

    /** Most plugins listed in the index. */
    public const MAX_PLUGINS = 300;

    /** Search field of Rules > Admin screens that filters its plugin list. */
    public const PLUGIN_FIELD = 'as-q';

    /**
     * Settings that can be found by name: view, section, anchor id on the page, label, extra words.
     *
     * @return array<int,array{0:string,1:string,2:string,3:string,4:string}>
     */
    private static function settings(): array {
        return [
            ['settings', '', 'altos-fix-admin-row', __('Admin fixes', 'altos'), 'logic screen key defer'],
            ['settings', '', 'altos-fix-frontend-row', __('Frontend fixes', 'altos'), 'logic bypass administrator default column'],
            ['settings', '', 'altos-settings-interface', __('Interface mode', 'altos'), 'simple advanced'],
            ['settings', '', 'altos-feature-quick-panel-row', __('Quick panel', 'altos'), 'drawer side panel developer'],
            ['settings', '', 'altos-feature-admin-bar-row', __('Admin bar menu', 'altos'), 'toolbar developer'],
            ['tools', 'updates', 'altos-uo-enabled-row', __('Optimize update checks', 'altos'), 'update optimizer on off'],
            ['tools', 'updates', 'altos-uo-strategy', __('Update check strategy', 'altos'), 'cron only page-specific longer cache ttl'],
            ['tools', 'updates', 'altos-uo-hosts', __('Third-party update checks', 'altos'), 'updater premium license host block blacklist whitelist'],
            ['tools', 'updates', 'altos-uo-check', __('Check for updates now', 'altos'), 'update data stale fresh'],
            ['tools', 'updates', 'altos-uo-stale-row', __('Show the age of update data', 'altos'), 'stale indicator notice'],
            ['tools', 'maintenance', 'altos-tools-loader', __('MU loader', 'altos'), 'must-use install reinstall remove'],
            ['tools', 'maintenance', 'altos-tools-safe', __('Safe mode', 'altos'), 'emergency link broken'],
            ['tools', 'maintenance', 'altos-tools-export', __('Export rules', 'altos'), 'download json move transfer'],
            ['tools', 'maintenance', 'altos-tools-import', __('Import rules', 'altos'), 'upload json move transfer'],
            ['tools', 'maintenance', 'altos-tools-danger-h', __('Reset rules', 'altos'), 'danger delete measurements start over'],
            ['tools', '', 'altos-deps-protected', __('Protected plugins', 'altos'), 'never block safety'],
            ['tools', '', 'altos-deps-map-title', __('Dependency map', 'altos'), 'requires parent child refresh'],
            ['tools', '', 'altos-deps-guards', __('Safety guards', 'altos'), 'cascade woocommerce builder'],
            ['performance', '', 'altos-perf-export', __('Export performance CSV', 'altos'), 'download csv'],
        ];
    }

    /**
     * Index of the app.
     *
     * @param array      $views   ALTOS_Admin_App::views().
     * @param array|null $plugins get_plugins() result; null reads it.
     * @return array{items:array<int,array<string,string>>,text:array<string,string>}
     */
    public static function index(array $views, ?array $plugins = null): array {
        $items = [];
        $kinds = self::kinds();

        foreach ($views as $view => $item) {
            $view = (string) $view;
            $label = (string) ($item['label'] ?? $view);
            $group = (string) ($item['group'] ?? '');
            $sections = isset($item['sections']) && is_array($item['sections']) ? $item['sections'] : [];
            if (!$sections || $group === '' || $group !== $label) {
                $items[] = self::entry($label, 'page', $group !== '' && $group !== $label ? $group : $kinds['page'], ALTOS_Admin_App::url($view));
            }
            foreach ($sections as $section => $section_label) {
                $items[] = self::entry((string) $section_label, 'section', $label, ALTOS_Admin_App::url($view, (string) $section));
            }
        }

        foreach (self::settings() as $setting) {
            list($view, $section, $anchor, $label, $words) = $setting;
            if (!isset($views[$view]) || ($section !== '' && !isset($views[$view]['sections'][$section]))) {
                continue;
            }
            $where = (string) ($views[$view]['label'] ?? $view);
            if ($section !== '') {
                $where .= ' / ' . (string) $views[$view]['sections'][$section];
            }
            $items[] = self::entry($label, 'setting', $where, ALTOS_Admin_App::url($view, $section) . '#' . $anchor, $words);
        }

        if (isset($views['rules']['sections'][''])) {
            if ($plugins === null) {
                if (!function_exists('get_plugins') && is_readable(ABSPATH . 'wp-admin/includes/plugin.php')) {
                    require_once ABSPATH . 'wp-admin/includes/plugin.php';
                }
                $plugins = function_exists('get_plugins') ? (array) get_plugins() : [];
            }
            $where = (string) ($views['rules']['label'] ?? 'rules') . ' / ' . (string) $views['rules']['sections'][''];
            $url = ALTOS_Admin_App::url('rules');
            $seen = [];
            foreach ($plugins as $file => $header) {
                if (count($seen) >= self::MAX_PLUGINS) {
                    break;
                }
                $name = is_array($header) ? trim(strip_tags((string) ($header['Name'] ?? ''))) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- plain header text, the client prints it as text
                if ($name === '') {
                    $name = (string) $file;
                }
                if (isset($seen[$name])) {
                    continue;
                }
                $seen[$name] = true;
                $entry = self::entry($name, 'plugin', $where, $url, dirname((string) $file));
                $entry['f'] = self::PLUGIN_FIELD;
                $items[] = $entry;
            }
        }

        return [
            'items' => $items,
            'text' => [
                'kinds' => $kinds,
                'none' => __('No results', 'altos'),
                'one' => __('1 result, use the arrow keys to choose', 'altos'),
                /* translators: %d: number of results */
                'many' => __('%d results, use the arrow keys to choose', 'altos'),
            ],
        ];
    }

    /**
     * @return array<string,string>
     */
    private static function kinds(): array {
        return [
            'page' => __('Page', 'altos'),
            'section' => __('Section', 'altos'),
            'setting' => __('Setting', 'altos'),
            'plugin' => __('Plugin', 'altos'),
        ];
    }

    /**
     * @return array<string,string>
     */
    private static function entry(string $label, string $kind, string $context, string $url, string $words = ''): array {
        $entry = ['t' => $label, 'k' => $kind, 'c' => $context, 'u' => $url];
        if ($words !== '' && $words !== '.') {
            $entry['w'] = $words;
        }
        return $entry;
    }
}
