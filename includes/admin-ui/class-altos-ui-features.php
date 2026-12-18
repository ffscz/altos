<?php
/**
 * Switches of the optional admin helpers (Settings > Developer): the quick panel in wp-admin, the ALTOS
 * menu in the toolbar and the abilities for AI assistants (ALTOS_Abilities). One small option, both on when it does not exist. Saved by the Settings page through
 * ALTOS_UI_Store. The filters altos_admin_drawer_enabled and altos_admin_bar_enabled still decide last.
 *
 * @package ALTOS
 */

if (!defined('ABSPATH')) {
    exit;
}

final class ALTOS_UI_Features {

    public const OPTION = 'altos_ui_features';

    /** Feature => on by default. */
    public const DEFAULTS = [
        'quick_panel' => true,
        'admin_bar_menu' => true,
        'ai_abilities' => true,
    ];

    /**
     * Stored switches merged over the defaults, booleans only.
     *
     * @return array<string,bool>
     */
    public static function state(): array {
        $stored = get_option(self::OPTION, []);
        $stored = is_array($stored) ? $stored : [];
        $out = [];
        foreach (self::DEFAULTS as $key => $default) {
            $out[$key] = array_key_exists($key, $stored) ? (bool) $stored[$key] : $default;
        }
        return $out;
    }

    public static function enabled(string $feature): bool {
        $state = self::state();
        return !empty($state[$feature]);
    }

    /**
     * Sanitizer for ALTOS_UI_Store: only the known switches, as booleans.
     *
     * @param mixed $merged Stored value with the changes applied.
     * @return array<string,bool>
     */
    public static function sanitize($merged): array {
        $merged = is_array($merged) ? $merged : [];
        $out = [];
        foreach (self::DEFAULTS as $key => $default) {
            $out[$key] = array_key_exists($key, $merged) ? !empty($merged[$key]) : $default;
        }
        return $out;
    }
}
