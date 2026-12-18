<?php
/**
 * ALTOS page: Settings (logic fixes and interface mode). Reference page of the page kit.
 *
 * @package ALTOS
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('SAPM_Logic_Fixes', false)) {
    require_once SAPM_PLUGIN_DIR . 'includes/class-sapm-logic-fixes.php';
}

final class ALTOS_Page_Settings extends ALTOS_UI_Page {

    public const SAVE_ACTION = 'altos_settings_save';
    public const FILTERING_ACTION = 'altos_settings_admin_filtering_save';
    /** Option of the switch "Speed up the admin" (SAPM_Core::ADMIN_FILTERING_OPTION), missing means on. */
    public const FILTERING_OPTION = 'sapm_admin_filtering';

    public function id(): string {
        return 'settings';
    }

    public function title(): string {
        return __('Settings', 'altos');
    }

    public function data(string $section = ''): array {
        $state = SAPM_Logic_Fixes::state();
        return [
            'fixes' => [
                'admin' => !empty($state['admin']),
                'frontend' => !empty($state['frontend']),
            ],
            'mode' => class_exists('ALTOS_Admin_App') ? ALTOS_Admin_App::mode() : 'advanced',
            'adminFiltering' => self::admin_filtering(),
            'saveAction' => self::SAVE_ACTION,
            'filteringAction' => self::FILTERING_ACTION,
            'versions' => [
                self::FILTERING_OPTION => ALTOS_UI_Store::version_of(self::FILTERING_OPTION, '1'),
                SAPM_Logic_Fixes::OPTION => ALTOS_UI_Store::version_of(SAPM_Logic_Fixes::OPTION, $state),
            ],
        ];
    }

    public function ajax_actions(): array {
        return [
            self::SAVE_ACTION => [$this, 'save'],
            self::FILTERING_ACTION => [$this, 'save_admin_filtering'],
        ];
    }

    /** Is "Speed up the admin" on? The same reading as the loader (SAPM_Core::admin_filtering_enabled()). */
    public static function admin_filtering(): bool {
        if (class_exists('SAPM_Core', false)) {
            return SAPM_Core::admin_filtering_enabled();
        }
        return !in_array(get_option(self::FILTERING_OPTION, '1'), [false, 0, '0', '', 'off', 'no'], true);
    }

    /**
     * Save "Speed up the admin" ({"value": bool}). Stored as "1" or "0", autoloaded: the MU loader reads it on
     * every request. Shared by the Settings page and the Simple Overview.
     *
     * @return array|WP_Error
     */
    public function save_admin_filtering() {
        $result = ALTOS_UI_Store::save_request(self::FILTERING_OPTION, [self::class, 'sanitize_admin_filtering'], [
            'default' => '1',
            'scalar' => true,
            'autoload' => true,
            'note' => 'Speed up the admin',
        ]);
        if (is_array($result)) {
            $result['enabled'] = $result['value'] === '1';
            $result['message'] = $result['enabled']
                ? __('ALTOS speeds up the admin again.', 'altos')
                : __('ALTOS no longer filters plugins in the admin. Every plugin loads on every screen.', 'altos');
        }
        return $result;
    }

    /**
     * Only true or false (also "1" / "0" from a form) are accepted.
     *
     * @param mixed $merged
     * @return string|WP_Error "1" or "0".
     */
    public static function sanitize_admin_filtering($merged) {
        if ($merged === true || $merged === 1 || $merged === '1') {
            return '1';
        }
        if ($merged === false || $merged === 0 || $merged === '0') {
            return '0';
        }
        return new WP_Error('invalid_value', __('The value of this switch is not valid.', 'altos'), ['status' => 400]);
    }

    /**
     * Save the logic fix switches ({"admin": bool, "frontend": bool}, only the changed ones).
     *
     * @return array|WP_Error
     */
    public function save() {
        $result = ALTOS_UI_Store::save_request(SAPM_Logic_Fixes::OPTION, [$this, 'sanitize_fixes'], [
            'default' => SAPM_Logic_Fixes::state(),
            'keys' => SAPM_Logic_Fixes::AREAS,
            'max_depth' => 1,
            'note' => 'Settings',
        ]);
        SAPM_Logic_Fixes::reset_cache();
        if (is_array($result)) {
            $result['message'] = __('Settings saved.', 'altos');
        }
        return $result;
    }

    /**
     * Only the known switches, as booleans.
     *
     * @param mixed $merged Current value with the changes applied.
     */
    public function sanitize_fixes($merged): array {
        $merged = is_array($merged) ? $merged : [];
        $clean = [];
        foreach (SAPM_Logic_Fixes::AREAS as $area) {
            $clean[$area] = !empty($merged[$area]);
        }
        return $clean;
    }
}

ALTOS_UI_Page::register(new ALTOS_Page_Settings());
