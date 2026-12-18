<?php
/**
 * Temporary switches for behaviour-changing logic fixes (2.0).
 *
 * New installs get the fixes on. Existing installs keep the old behaviour until an admin
 * enables them ("Review and enable"). The old branches are removed in 2.1.
 * Security fixes are not behind these switches.
 *
 * Option sapm_logic_fixes: ['admin' => bool, 'frontend' => bool]
 *
 * @package SmartAdminPluginManager
 * @since 2.0.0
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('SAPM_Logic_Fixes', false)) {
    class SAPM_Logic_Fixes {

        const OPTION = 'sapm_logic_fixes';

        /** @var string[] Known switch names */
        const AREAS = ['admin', 'frontend'];

        /** @var array|null Per-request cache */
        private static $state = null;

        /**
         * Is the fix set for an area ("admin" or "frontend") enabled?
         */
        public static function enabled(string $area): bool {
            if (!in_array($area, self::AREAS, true)) {
                return false;
            }
            $state = self::state();
            return !empty($state[$area]);
        }

        /**
         * Current switch state with defaults applied (nothing is written here).
         */
        public static function state(): array {
            if (self::$state !== null) {
                return self::$state;
            }

            $saved = function_exists('get_option') ? get_option(self::OPTION, null) : null;
            if (is_array($saved)) {
                $state = [];
                foreach (self::AREAS as $area) {
                    $state[$area] = !empty($saved[$area]);
                }
                return self::$state = $state;
            }

            // No saved choice yet (normally only until the 2.0.0 migration or activation stores
            // one): an existing install keeps the old behaviour, a new install gets the fixes.
            $default = !self::is_existing_install();
            return self::$state = array_fill_keys(self::AREAS, $default);
        }

        /**
         * Options that only an install of 1.x (or an earlier run of this plugin) writes: every
         * configuration option backed up by SAPM_Migrations::CONFIG_OPTIONS (except this switch)
         * and the admin menu snapshots.
         */
        const EXISTING_MARKERS = [
            'sapm_mode',
            'sapm_request_type_rules',
            'sapm_plugin_rules',
            'sapm_conditional_rules',
            'sapm_frontend_settings',
            'sapm_frontend_rules',
            'sapm_frontend_asset_rules',
            'sapm_update_optimizer_config',
            'sapm_admin_theme',
            'sapm_mu_consent',
            'sapm_db_version',
            'sapm_menu_snapshots',
        ];

        /**
         * Did ALTOS run on this site before (rules, settings or its table version exist)?
         */
        public static function is_existing_install(): bool {
            if (!function_exists('get_option')) {
                return true;
            }
            foreach (self::EXISTING_MARKERS as $option) {
                if (get_option($option, null) !== null) {
                    return true;
                }
            }
            return false;
        }

        /**
         * Save the switches (admin UI, migrations). Unknown keys are ignored.
         */
        public static function save(array $values): bool {
            $state = self::state();
            foreach (self::AREAS as $area) {
                if (array_key_exists($area, $values)) {
                    $state[$area] = (bool) $values[$area];
                }
            }
            self::$state = $state;
            return (bool) update_option(self::OPTION, $state, true);
        }

        /**
         * Store the defaults explicitly, so a new install keeps "on" once frontend settings exist.
         * Call on activation.
         */
        public static function persist_defaults(): void {
            if (get_option(self::OPTION, null) === null) {
                update_option(self::OPTION, self::state(), true);
            }
        }

        /** Test helper: forget the per-request cache. */
        public static function reset_cache(): void {
            self::$state = null;
        }
    }
}
