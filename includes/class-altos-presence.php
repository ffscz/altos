<?php
/**
 * Since when a plugin loads where a rule used to hide it.
 *
 * The suggestions (SAPM_Database) read "the plugin did not load on this screen" from the samples. A sample taken while
 * a rule hid the plugin says nothing like that, also after the rule is gone. Rules that hide more plugins change
 * nothing here: the current rules are known.
 *
 * @package ALTOS
 */

if (!defined('ABSPATH')) {
    exit;
}

final class ALTOS_Presence {

    /** Plugin file (or ALL) => site time. An option of the site, and a site option for the whole network. */
    public const OPTION = 'altos_presence_since';

    private const ALL = '*';

    private const HIDING = ['disabled', 'defer'];

    /** Samples of the plugin from before this time (as current_time('mysql')) do not count, '' when all of them do. */
    public static function since(string $plugin): string {
        $since = '';
        foreach (self::is_network() ? [false, true] : [false] as $network) {
            $times = self::read($network);
            $since = max($since, (string) ($times[$plugin] ?? ''), (string) ($times[self::ALL] ?? ''));
        }
        return $since;
    }

    /** activated_plugin: the samples of the time it was inactive lack it, those before a pause of ALTOS any plugin. */
    public static function activated($plugin, $network_wide = false): void {
        $all = $plugin === plugin_basename(SAPM_PLUGIN_FILE);
        self::note([$all ? self::ALL : (string) $plugin], $network_wide && self::is_network());
    }

    /**
     * A tracked option changed (ALTOS_Change_Log::record()).
     *
     * @param mixed $old null when the option did not exist
     * @param mixed $new null when the option was deleted
     */
    public static function changed(string $option, $old, $new): void {
        switch ($option) {
            case 'sapm_plugin_rules':
                $freed = self::freed_by_screen_rules((array) $old, (array) $new);
                break;
            case 'sapm_request_type_rules':
                $freed = self::freed_by_type_rules((array) $old, (array) $new);
                break;
            case 'sapm_conditional_rules':
                $freed = array_diff(self::conditional_plugins($old), self::conditional_plugins($new));
                break;
            case 'sapm_protected_plugins':
                $freed = self::with_parents(array_diff(array_map('strval', (array) $new), array_map('strval', (array) $old)));
                break;
            case 'sapm_admin_filtering':
                $freed = SAPM_Core::admin_filtering_enabled() ? [] : [self::ALL];
                break;
            case 'sapm_logic_fixes':
            case 'sapm_cascade_blocking_enabled':
                $freed = [self::ALL];
                break;
            case 'altos_network_rules':
            case 'altos_network_enforced':
                self::note([self::ALL], true);
                return;
            default:
                return;
        }
        self::note($freed, false);
    }

    /** A protected add-on brings the plugins it needs. */
    private static function with_parents(array $plugins): array {
        $map = $plugins ? SAPM_Dependencies::init()->get_dependency_map() : [];
        $found = [];
        while ($plugins) {
            $plugin = (string) array_pop($plugins);
            if (!isset($found[$plugin])) {
                $found[$plugin] = true;
                $plugins = array_merge($plugins, array_values((array) ($map[$plugin] ?? [])));
            }
        }
        return array_map('strval', array_keys($found));
    }

    /** Plugins with a new state on some screen that is not Block or Defer any more. */
    private static function freed_by_screen_rules(array $old, array $new): array {
        $freed = [];
        foreach ($old + $new as $screen => $unused) {
            $before = (array) ($old[$screen] ?? []);
            $after = (array) ($new[$screen] ?? []);
            foreach ($before + $after as $plugin => $unused_state) {
                $state = $after[$plugin] ?? null;
                if ($state !== ($before[$plugin] ?? null) && !in_array($state, self::HIDING, true)) {
                    $freed[] = (string) $plugin;
                }
            }
        }
        return $freed;
    }

    private static function freed_by_type_rules(array $old, array $new): array {
        $freed = [];
        foreach ($old as $type => $before) {
            $before = (array) $before;
            $after = (array) ($new[$type] ?? []);
            $mode = $before['_mode'] ?? 'passthrough';
            if ($mode === 'whitelist' && $after !== $before) {
                return [self::ALL]; // an allow list hides every plugin it does not name
            }
            if ($mode === 'blacklist') {
                $blocked = ($after['_mode'] ?? 'passthrough') === 'blacklist' ? (array) ($after['disabled_plugins'] ?? []) : [];
                $freed = array_merge($freed, array_diff((array) ($before['disabled_plugins'] ?? []), $blocked));
            }
        }
        return array_map('strval', $freed);
    }

    /**
     * Conditions that hide a plugin in the admin, where the suggestions come from.
     *
     * @param mixed $rules
     */
    private static function conditional_plugins($rules): array {
        $out = [];
        foreach ((array) $rules as $rule) {
            if (is_array($rule) && !empty($rule['enabled']) && ($rule['scope'] ?? 'both') !== 'frontend') {
                $out[] = (string) ($rule['plugin'] ?? '');
            }
        }
        return $out;
    }

    /** Plugins a rule hid load again, and so do the add-ons that were blocked with them. */
    private static function note(array $plugins, bool $network): void {
        if (!$plugins) {
            return;
        }
        $now = (string) current_time('mysql');
        if (in_array(self::ALL, $plugins, true)) {
            $times = [self::ALL => $now];
        } else {
            $plugins = array_merge($plugins, SAPM_Dependencies::init()->get_cascade_blocked(array_values(array_unique($plugins))));
            $times = array_fill_keys($plugins, $now) + self::read($network);
        }
        if ($network) {
            update_site_option(self::OPTION, $times);
        } else {
            update_option(self::OPTION, $times, false);
        }
    }

    private static function read(bool $network): array {
        $times = $network ? get_site_option(self::OPTION, []) : get_option(self::OPTION, []);
        return is_array($times) ? $times : [];
    }

    private static function is_network(): bool {
        return function_exists('is_multisite') && is_multisite();
    }
}
