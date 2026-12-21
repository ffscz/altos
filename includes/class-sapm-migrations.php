<?php
/**
 * Versioned data migrations with backup and lock.
 *
 * The activation hook does not run on plugin updates, so pending steps run on
 * plugins_loaded in wp-admin, WP-Cron and WP-CLI. Each step backs up the options
 * it touches into sapm_backup_<version> first; restore() puts them back.
 *
 * @package SmartAdminPluginManager
 * @since 2.0.0
 */

if (!defined('ABSPATH')) {
    exit;
}

class SAPM_Migrations {

    const VERSION_OPTION = 'sapm_schema_version';
    const LOCK_OPTION    = 'sapm_migration_lock';
    const ERROR_OPTION   = 'sapm_migration_error';
    const BACKUP_PREFIX  = 'sapm_backup_';
    const BACKUP_INDEX   = 'sapm_backup_index';
    const BACKUPS_KEPT   = 3;
    const LOCK_TTL       = 60;

    /** Options that hold user configuration (caches and secret keys are not backed up). */
    const CONFIG_OPTIONS = [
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
        'sapm_logic_fixes',
    ];

    /** Marker for an option that did not exist when the backup was taken. */
    const MISSING = '__sapm_missing__';

    public static function init(): void {
        add_action('plugins_loaded', [__CLASS__, 'maybe_run'], 5);
    }

    /**
     * Steps keyed by version, ascending. Each step: options it touches + callable.
     * A callable must be idempotent and return false on failure.
     */
    public static function steps(): array {
        return [
            '2.0.0' => [
                'options' => self::CONFIG_OPTIONS,
                'run'     => [__CLASS__, 'step_2_0_0'],
            ],
            '2.0.2' => [
                'options' => ['sapm_frontend_settings'],
                'run'     => [__CLASS__, 'step_2_0_2'],
            ],
            '2.0.4' => [
                'options' => [],
                'run'     => [__CLASS__, 'step_2_0_4'],
            ],
        ];
    }

    /**
     * Frontend Performance sampling now measures visitors. Up to 2.0.1 the switch fed only the old sampling table
     * and Performance, Frontend held the administrator's own views (usually with every plugin loaded). With the
     * switch already on, those would mix with the visitors' samples: the frontend numbers start again. No option
     * changes.
     */
    public static function step_2_0_2(): bool {
        $settings = get_option('sapm_frontend_settings', []);
        if (!is_array($settings) || empty($settings['sampling_enabled'])) {
            return true;
        }
        if (!class_exists('SAPM_Perf_Store', false) && is_file(__DIR__ . '/class-sapm-perf-store.php')) {
            require_once __DIR__ . '/class-sapm-perf-store.php';
        }
        if (class_exists('SAPM_Perf_Store', false)) {
            SAPM_Perf_Store::clear_type('frontend'); // no tables yet: nothing to clear, not a failure
        }
        return true;
    }

    /**
     * Up to 2.0.3 a request with skipped plugins could store the addresses of the site without theirs, and their
     * pages answer 404 until the next flush. The next admin page flushes once, with every plugin loaded
     * (SAPM_Core::finish_rewrite_flush()).
     */
    public static function step_2_0_4(): bool {
        if ((string) get_option('permalink_structure', '') === '') {
            return true;
        }
        foreach (['sapm_plugin_rules', 'sapm_request_type_rules', 'sapm_frontend_rules'] as $option) {
            if (get_option($option)) {
                update_option('altos_pending_rewrite_flush', '1', true);
                break;
            }
        }
        return true;
    }

    public static function step_2_0_0(): bool {
        // Data format is unchanged from 1.4.4 / 1.4.5. Store the logic fix switches explicitly
        // (autoloaded): an update never runs the activation hook, and without a stored choice
        // every request would have to guess from other options.
        if (!class_exists('SAPM_Logic_Fixes', false)) {
            $file = __DIR__ . '/class-sapm-logic-fixes.php';
            if (file_exists($file)) {
                require_once $file;
            }
        }
        if (class_exists('SAPM_Logic_Fixes', false)) {
            SAPM_Logic_Fixes::persist_defaults();
        }
        // Protected plugins (N10): stored autoloaded, so the loader reads the list from the autoload cache. An update
        // protects only ALTOS (the defaults are for new installs): a rule of 1.x may limit a default plugin anywhere,
        // also in page overrides, and protecting it would silently undo that rule. An existing list is never changed.
        if (class_exists('SAPM_Database', false) && method_exists('SAPM_Database', 'persist_protected_defaults')) {
            SAPM_Database::persist_protected_defaults();
        } elseif (get_option('sapm_protected_plugins', null) === null) {
            add_option('sapm_protected_plugins', ['altos/altos.php'], '', 'yes');
        }
        // The perf schema marker and the MU loader consent are read on every admin request; older versions
        // stored them without autoload.
        foreach (['altos_perf_db_version', 'sapm_mu_consent'] as $option) {
            if (function_exists('wp_set_option_autoload') && get_option($option, null) !== null) {
                wp_set_option_autoload($option, true);
            }
        }
        // Sampling table: indexes no query uses (each sample updated them). Only an optimization: a failure
        // here never fails the step.
        if (class_exists('SAPM_Database', false) && method_exists('SAPM_Database', 'drop_unused_indexes')) {
            try {
                SAPM_Database::drop_unused_indexes();
            } catch (\Throwable $e) {
                unset($e);
            }
        }
        return true;
    }

    public static function current_version(): string {
        $v = get_option(self::VERSION_OPTION, '0');
        return is_string($v) && $v !== '' ? $v : '0';
    }

    public static function target_version(): string {
        $versions = array_keys(self::steps());
        return $versions ? (string) end($versions) : '0';
    }

    public static function is_pending(): bool {
        return version_compare(self::current_version(), self::target_version(), '<');
    }

    /** Rollback switch: define('ALTOS_DISABLE_FILTERING', true) in wp-config.php. */
    public static function filtering_disabled(): bool {
        return defined('ALTOS_DISABLE_FILTERING') && ALTOS_DISABLE_FILTERING;
    }

    private static function is_allowed_context(): bool {
        if (defined('WP_CLI') && WP_CLI) {
            return true;
        }
        if (function_exists('wp_doing_cron') && wp_doing_cron()) {
            return true;
        }
        return is_admin() && !(function_exists('wp_doing_ajax') && wp_doing_ajax());
    }

    public static function maybe_run(): void {
        if (!self::is_allowed_context() || !self::is_pending()) {
            return;
        }
        self::run();
    }

    /**
     * Run pending steps. Returns the version reached.
     *
     * @param array|null $steps Override for tests.
     */
    public static function run(?array $steps = null): string {
        if (!self::acquire_lock()) {
            return self::current_version();
        }

        $steps = $steps ?? self::steps();
        uksort($steps, 'version_compare');

        try {
            foreach ($steps as $version => $step) {
                $version = (string) $version;
                $from    = self::current_version();
                if (version_compare($from, $version, '>=')) {
                    continue;
                }

                self::backup($version, $from, (array) ($step['options'] ?? []));

                $ok    = false;
                $error = null;
                try {
                    $ok = call_user_func($step['run']) !== false;
                } catch (Throwable $e) {
                    $ok = false;
                    $error = $e->getMessage();
                }

                if (!$ok) {
                    update_option(self::ERROR_OPTION, [
                        'version' => $version,
                        'time'    => time(),
                        'message' => $error !== null ? (string) $error : 'step returned false',
                    ], false);
                    break;
                }

                update_option(self::VERSION_OPTION, $version, true);
                delete_option(self::ERROR_OPTION);
            }
        } finally {
            self::release_lock();
        }

        return self::current_version();
    }

    private static function acquire_lock(): bool {
        if (add_option(self::LOCK_OPTION, time(), '', 'no')) {
            return true;
        }
        $since = (int) get_option(self::LOCK_OPTION, 0);
        if ($since > 0 && (time() - $since) < self::LOCK_TTL) {
            return false;
        }
        // Abandoned lock (fatal during a step): take it over.
        delete_option(self::LOCK_OPTION);
        return (bool) add_option(self::LOCK_OPTION, time(), '', 'no');
    }

    private static function release_lock(): void {
        delete_option(self::LOCK_OPTION);
    }

    public static function backup_name(string $version): string {
        return self::BACKUP_PREFIX . preg_replace('/[^0-9a-z]+/i', '_', $version);
    }

    /**
     * Snapshot the given options before a step. Keeps the newest BACKUPS_KEPT backups.
     */
    public static function backup(string $version, string $from, array $options): string {
        $data = [];
        foreach (array_unique($options) as $name) {
            $name = (string) $name;
            if (strpos($name, 'sapm_') !== 0) {
                continue;
            }
            $data[$name] = get_option($name, self::MISSING);
        }

        $name = self::backup_name($version);
        $payload = [
            'version' => $version,
            'from'    => $from,
            'time'    => time(),
            'options' => $data,
        ];
        if (!add_option($name, $payload, '', 'no')) {
            update_option($name, $payload, false);
        }

        $index = get_option(self::BACKUP_INDEX, []);
        $index = is_array($index) ? array_values(array_diff($index, [$name])) : [];
        $index[] = $name;
        while (count($index) > self::BACKUPS_KEPT) { // phpcs:ignore Squiz.PHP.DisallowSizeFunctionsInLoops.Found -- the loop shrinks the array.
            delete_option(array_shift($index));
        }
        update_option(self::BACKUP_INDEX, $index, false);

        return $name;
    }

    /** @return string[] Backup option names, oldest first. */
    public static function backups(): array {
        $index = get_option(self::BACKUP_INDEX, []);
        return is_array($index) ? array_values($index) : [];
    }

    /**
     * Restore the options saved before the given step and set the schema version back.
     */
    public static function restore(string $version): bool {
        $payload = get_option(self::backup_name($version), null);
        if (!is_array($payload) || !isset($payload['options']) || !is_array($payload['options'])) {
            return false;
        }
        foreach ($payload['options'] as $name => $value) {
            if (strpos((string) $name, 'sapm_') !== 0) {
                continue;
            }
            if ($value === self::MISSING) {
                delete_option($name);
            } else {
                update_option($name, $value);
            }
        }
        update_option(self::VERSION_OPTION, (string) ($payload['from'] ?? '0'), true);
        return true;
    }
}
