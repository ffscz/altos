<?php
/**
 * ALTOS page: Tools. MU loader status with Install / Reinstall and Remove, export and import of the rules
 * (ALTOS_Transfer: file download, preview of the changes, import through ALTOS_UI_Store with a backup), the latest
 * change log entries, the Developer switches (altos_ui_features, moved here from Settings) and the danger zone with
 * two separate resets (all rules, collected data). The safe mode card with the emergency link is rendered by
 * ALTOS_Signed_Access_UI.
 *
 * The loader file is written and removed by the functions of altos.php (sapm_create_mu_loader,
 * sapm_remove_mu_loader); "Delete measurements" uses the same calls as the data part of the classic
 * sapm_reset_auto_data handler.
 *
 * @package ALTOS
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once dirname(__DIR__, 2) . '/class-altos-transfer.php';
if (!class_exists('ALTOS_UI_Features', false)) {
    require_once dirname(__DIR__) . '/class-altos-ui-features.php';
}

final class ALTOS_Page_Tools extends ALTOS_UI_Page {

    public const SECTION = 'maintenance';

    public const LOADER_ACTION = 'altos_tools_loader';
    public const RESET_RULES_ACTION = 'altos_tools_reset_rules';
    public const RESET_DATA_ACTION = 'altos_tools_reset_data';
    public const EXPORT_ACTION = 'altos_tools_export';
    public const PREVIEW_ACTION = 'altos_tools_import_preview';
    public const IMPORT_ACTION = 'altos_tools_import';
    public const RESTORE_ACTION = 'altos_tools_import_restore';
    public const FEATURES_ACTION = 'altos_tools_features_save';
    public const CACHE_ACTION = 'altos_tools_rule_cache_clear';

    /** Latest change log entries shown on the page; the Change log page lists all of them. */
    public const CHANGES_SHOWN = 6;

    /** Most change lines listed per group in the import preview. */
    private const PREVIEW_LINES = 60;

    /** Same option as SAPM_MU_CONSENT_OPTION in altos.php: granted, pending or declined. */
    public const CONSENT_OPTION = 'sapm_mu_consent';

    /** Key of the combined version of the rule options in the view model (not an option of its own). */
    public const RULES_LOCK = 'altos_tools_rules';

    /** Options reset by "Reset all rules": admin screen, request type, frontend, condition and asset rules. */
    public const RULE_OPTIONS = ['sapm_plugin_rules', 'sapm_request_type_rules', 'sapm_frontend_rules', 'sapm_conditional_rules', 'sapm_frontend_asset_rules'];

    /** Transients of the last request snapshots, cleared with the measurements (also the old plugin names). */
    private const PERF_TRANSIENTS = ['sapm_perf_last', 'sapm_perf_log', 'rbeo_perf_last', 'rbeo_perf_log', 'apf_perf_last', 'apf_perf_log'];

    public function id(): string {
        return 'tools';
    }

    public function sections(): array {
        return [self::SECTION => __('Tools', 'altos')];
    }

    public function title(): string {
        return __('Tools', 'altos');
    }

    /** The page script plus the Undo script of the change log for the Change log card. */
    public function scripts(): array {
        $own = parent::scripts();
        $file = 'assets/ui/view-change-log.js';
        return is_file(SAPM_PLUGIN_DIR . $file) ? $own + ['altos-view-change-log' => self::asset($file)] : $own;
    }

    /**
     * The id "tools" is also the name of the built-in template of the view (shown for sections no page renders
     * yet), so the page has its own template file.
     */
    public function template(): string {
        return dirname(__DIR__) . '/templates/views/tools-maintenance.php';
    }

    public function data(string $section = ''): array {
        return [
            'loader' => $this->loader_status(),
            'samples' => $this->sample_count(),
            'export' => $this->export_groups(),
            'backup' => ALTOS_Transfer::backup_time(),
            'maxBytes' => ALTOS_Transfer::MAX_BYTES,
            'changes' => $this->recent_changes(),
            'features' => class_exists('ALTOS_UI_Features') ? ALTOS_UI_Features::state() : [],
            'objectCache' => function_exists('wp_using_ext_object_cache') && wp_using_ext_object_cache(),
            'undo' => class_exists('ALTOS_Page_Change_Log') ? ALTOS_Page_Change_Log::undo_config() : null,
            'actions' => [
                'loader' => self::LOADER_ACTION,
                'resetRules' => self::RESET_RULES_ACTION,
                'resetData' => self::RESET_DATA_ACTION,
                'export' => self::EXPORT_ACTION,
                'preview' => self::PREVIEW_ACTION,
                'import' => self::IMPORT_ACTION,
                'restore' => self::RESTORE_ACTION,
                'features' => self::FEATURES_ACTION,
                'cache' => self::CACHE_ACTION,
            ],
            'text' => [
                /* translators: %d: number of stored sample rows */
                'samples' => __('Stored sample rows: %d', 'altos'),
                'removeTitle' => __('Remove the loader?', 'altos'),
                'removeText' => __('Plugins will load as usual on every screen and your rules will not be applied until you install the loader again. Your rules stay saved.', 'altos'),
                'removeButton' => __('Remove loader', 'altos'),
                'rulesTitle' => __('Reset all rules?', 'altos'),
                'rulesText' => __('This removes the admin screen rules, the frontend rules, the request type rules, the conditions and the asset rules. Frontend and request type rules go back to their defaults. Measurements, protected plugins, settings and the change log stay. Every removed value is recorded in the change log, so the reset can be undone there.', 'altos'),
                'rulesButton' => __('Reset all rules', 'altos'),
                'dataTitle' => __('Delete measurements?', 'altos'),
                'dataText' => __('All collected samples are deleted and suggestions start over. This cannot be undone.', 'altos'),
                'dataButton' => __('Delete measurements', 'altos'),
                'working' => __('Working...', 'altos'),
                'copied' => __('Link copied.', 'altos'),
                'conflict' => __('Reload the page to see the current state.', 'altos'),
                'noGroups' => __('Choose at least one part to export.', 'altos'),
                'exported' => __('Rules file downloaded.', 'altos'),
                'reading' => __('Reading the file...', 'altos'),
                'notJson' => __('Choose a .json file exported by ALTOS.', 'altos'),
                'tooLarge' => __('The file is too large for an ALTOS rules file.', 'altos'),
                /* translators: %d: number of changes */
                'importTitle' => __('Import %d changes?', 'altos'),
                'importText' => __('The current settings are backed up first, and every change is recorded in the change log.', 'altos'),
                'importButton' => __('Import', 'altos'),
                'restoreTitle' => __('Restore the previous settings?', 'altos'),
                'restoreText' => __('The settings from before the last import come back. Changes made after the import are replaced.', 'altos'),
                /* translators: %s: list of setting groups, for example "Admin screen rules, Conditions" */
                'restoreWhat' => __('Only what the import changed is restored: %s. Other settings stay as they are.', 'altos'),
                'restoreButton' => __('Restore', 'altos'),
            ],
            'versions' => [
                self::CONSENT_OPTION => ALTOS_UI_Store::version_of(self::CONSENT_OPTION, ''),
                self::RULES_LOCK => self::rules_version(),
            ] + (class_exists('ALTOS_UI_Features') ? [ALTOS_UI_Features::OPTION => ALTOS_UI_Store::version_of(ALTOS_UI_Features::OPTION, ALTOS_UI_Features::state())] : []),
        ];
    }

    public function ajax_actions(): array {
        return [
            self::LOADER_ACTION => [$this, 'loader_action'],
            self::RESET_RULES_ACTION => [$this, 'reset_rules'],
            self::RESET_DATA_ACTION => [$this, 'reset_data'],
            self::EXPORT_ACTION => [$this, 'export'],
            self::PREVIEW_ACTION => [$this, 'import_preview'],
            self::IMPORT_ACTION => [$this, 'import'],
            self::RESTORE_ACTION => [$this, 'restore'],
            self::FEATURES_ACTION => [$this, 'save_features'],
            self::CACHE_ACTION => [$this, 'clear_rule_cache'],
        ];
    }

    // -- Loader ----------------------------------------------------------------

    /**
     * State of the MU loader: file, installed version from its header, plugin version, folder, consent and
     * whether the loader ran in this request.
     *
     * @param bool|null $running Override for the "ran in this request" flag (after an install or a removal the
     *                           next request decides), null reads SAPM_MU_LOADER_RAN.
     */
    public function loader_status(?bool $running = null): array {
        $file = self::loader_file();
        $exists = $file !== '' && is_file($file);
        $version = '';
        if ($exists && function_exists('get_file_data')) {
            $headers = get_file_data($file, ['version' => 'Version']);
            $version = isset($headers['version']) ? trim((string) $headers['version']) : '';
        }
        $dir = $file !== '' ? dirname($file) : '';
        $target = $dir !== '' && is_dir($dir) ? $dir : ($dir !== '' ? dirname($dir) : '');
        $writable = $target !== '' && (function_exists('wp_is_writable') ? wp_is_writable($target) : is_writable($target)); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- fallback only when wp_is_writable() is not loaded.
        $plugin = defined('SAPM_VERSION') ? (string) SAPM_VERSION : '';
        $matches = $exists && $version !== '' && $version === $plugin;
        if ($running === null) {
            $running = defined('SAPM_MU_LOADER_RAN') && SAPM_MU_LOADER_RAN;
        }
        $consent = (string) get_option(self::CONSENT_OPTION, '');

        if ($file === '') {
            $state = 'unknown';
        } elseif (!$exists) {
            $state = 'missing';
        } elseif (!$matches) {
            $state = 'outdated';
        } elseif (!$running) {
            $state = 'inactive';
        } else {
            $state = 'ok';
        }

        return [
            'state' => $state,
            'path' => self::display_path($file),
            'exists' => $exists,
            'version' => $version,
            'pluginVersion' => $plugin,
            'matches' => $matches,
            'writable' => (bool) $writable,
            'running' => (bool) $running,
            'consent' => in_array($consent, ['granted', 'pending', 'declined'], true) ? $consent : '',
        ];
    }

    /**
     * Install or reinstall ({"op": "install"}) or remove ({"op": "remove"}) the loader file. The consent (granted
     * or declined) is stored first through the store, with its version check and lock, and only then is the file
     * touched: a 409 leaves everything as it was. When the file operation fails, the consent goes back to the
     * previous value.
     *
     * @return array|WP_Error
     */
    public function loader_action() {
        $req = ALTOS_UI_Store::request();
        if (is_wp_error($req)) {
            return $req;
        }
        $changes = $req['changes'];
        $op = isset($changes['op']) && is_string($changes['op']) ? $changes['op'] : '';
        if (count($changes) !== 1 || !in_array($op, ['install', 'remove'], true)) {
            return self::error('bad_request', __('The request is not valid. Reload the page and try again.', 'altos'), 400);
        }
        if (!function_exists('sapm_create_mu_loader') || !function_exists('sapm_remove_mu_loader') || self::loader_file() === '') {
            return self::error('unavailable', __('The loader cannot be managed from here. Reload the page and try again.', 'altos'), 500);
        }
        if (!self::can_manage_loader()) {
            return self::error('forbidden', self::network_only_text(), 403);
        }

        $previous_exists = get_option(self::CONSENT_OPTION, null) !== null;
        $previous = get_option(self::CONSENT_OPTION, '');
        $consent = $op === 'install' ? 'granted' : 'declined';
        $result = ALTOS_UI_Store::apply(self::CONSENT_OPTION, ['value' => $consent], $req['version'], [$this, 'sanitize_consent'], [
            'default' => '',
            'scalar' => true,
            'autoload' => false,
            'note' => $op === 'install' ? 'Tools: install loader' : 'Tools: remove loader',
        ]);
        if (is_wp_error($result)) {
            if ($result->get_error_code() === 'conflict') {
                $data = $result->get_error_data();
                return self::conflict(is_array($data) && isset($data['version']) ? (string) $data['version'] : ALTOS_UI_Store::version_of(self::CONSENT_OPTION, ''));
            }
            return $result;
        }

        if ($op === 'install') {
            $error = sapm_create_mu_loader()
                ? null
                : self::error('write_failed', __('The loader file could not be written. Make sure the wp-content/mu-plugins folder is writable and try again.', 'altos'), 500);
            $message = __('Loader installed. Plugin filtering works from the next page load.', 'altos');
        } else {
            sapm_remove_mu_loader();
            $error = is_file(self::loader_file())
                ? self::error('remove_failed', __('The loader file could not be removed. Check the file permissions of the wp-content/mu-plugins folder.', 'altos'), 500)
                : null;
            $message = __('Loader removed. ALTOS runs in limited mode and no longer filters plugins.', 'altos');
        }
        if ($error !== null) {
            if (!empty($result['changed'])) {
                self::revert_consent($consent, $previous, $previous_exists);
            }
            return $error;
        }

        $loader = $this->loader_status($op === 'install');
        ob_start();
        $this->render_loader_card($loader);
        $result['loader'] = $loader;
        $result['html'] = (string) ob_get_clean();
        $result['message'] = $message;
        return $result;
    }

    /**
     * Put the consent back after a failed file operation, under the lock of the store, only when nobody changed
     * it since this request stored $stored. The previous value may be one the page sanitizer refuses (pending,
     * missing), so it is written directly.
     *
     * @param mixed $previous
     */
    private static function revert_consent(string $stored, $previous, bool $existed): void {
        ALTOS_UI_Store::with_locks([self::CONSENT_OPTION], static function () use ($stored, $previous, $existed) {
            if ((string) get_option(self::CONSENT_OPTION, '') !== $stored) {
                return false;
            }
            if (class_exists('ALTOS_Change_Log')) {
                ALTOS_Change_Log::set_context('ui', 'Tools: loader file operation failed, consent reverted');
            }
            try {
                return $existed ? update_option(self::CONSENT_OPTION, $previous, false) : delete_option(self::CONSENT_OPTION);
            } finally {
                if (class_exists('ALTOS_Change_Log')) {
                    ALTOS_Change_Log::clear_context();
                }
            }
        });
    }

    /**
     * Only the consent states the loader code knows.
     *
     * @param mixed $merged Value with the change applied.
     * @return string|WP_Error
     */
    public function sanitize_consent($merged) {
        $value = is_string($merged) ? $merged : '';
        return in_array($value, ['granted', 'declined'], true) ? $value : self::error('invalid', __('The request is not valid. Reload the page and try again.', 'altos'), 400);
    }

    // -- Danger zone -------------------------------------------------------------

    /**
     * Reset all rules ({"reset": "rules"}): admin screen rules, conditions and asset rules are removed, request type
     * and frontend rules go back to their defaults. Measurements, protected plugins, settings and the change log
     * stay. Runs under the save locks of all rule options (the locks of ALTOS_UI_Store) and checks their combined
     * version inside them (409 on conflict or when another save holds a lock).
     *
     * @return array|WP_Error
     */
    public function reset_rules() {
        $req = ALTOS_UI_Store::request();
        if (is_wp_error($req)) {
            return $req;
        }
        if ($req['changes'] !== ['reset' => 'rules']) {
            return self::error('bad_request', __('The request is not valid. Reload the page and try again.', 'altos'), 400);
        }
        if (!class_exists('SAPM_Core')) {
            return self::error('unavailable', __('The rules cannot be reset from here. Reload the page and try again.', 'altos'), 500);
        }
        $outcome = self::reset_all_rules($req['version']);
        if (is_wp_error($outcome)) {
            if ($outcome->get_error_code() === 'busy') {
                return self::error('busy', $outcome->get_error_message(), 409, ['version' => self::rules_version(), 'option' => self::RULES_LOCK]);
            }
            return $outcome;
        }

        $new_version = self::rules_version();
        return [
            'option' => self::RULES_LOCK,
            'version' => $new_version,
            'changed' => $outcome !== [],
            'written' => $outcome,
            'reload' => $outcome !== [],
            'message' => $outcome === []
                ? __('There were no rules to reset.', 'altos')
                : __('All rules reset. The removed values are in the change log, where the reset can be undone.', 'altos'),
        ];
    }

    /**
     * Values of the rule options after a reset, option => value.
     */
    public static function reset_values(): array {
        $request_types = class_exists('SAPM_Core') ? SAPM_Core::init()->get_default_request_type_rules() : [];
        $frontend = class_exists('SAPM_Frontend') && method_exists('SAPM_Frontend', 'get_default_rules')
            ? SAPM_Frontend::get_default_rules()
            : ['_global' => ['_mode' => 'passthrough', 'disabled_plugins' => [], 'enabled_plugins' => []]];
        return [
            'sapm_plugin_rules' => [],
            'sapm_request_type_rules' => $request_types,
            'sapm_frontend_rules' => $frontend,
            'sapm_conditional_rules' => [],
            'sapm_frontend_asset_rules' => [],
        ];
    }

    /**
     * Write the reset values under the store locks of all rule options, when their combined version still is
     * $version. Every write goes through update_option() in the change log context "ui" with the note
     * "Tools: reset all rules", so ALTOS_Change_Log keeps the previous value of each option and every one can be
     * undone. Options that are missing or already at the reset value are not written.
     *
     * @return string[]|WP_Error Options written.
     */
    public static function reset_all_rules(string $version) {
        return ALTOS_UI_Store::with_locks(self::RULE_OPTIONS, static function () use ($version) {
            $current = self::rules_version();
            if (!hash_equals($current, $version)) {
                return self::conflict($current, self::RULES_LOCK);
            }
            $core = class_exists('SAPM_Core') ? SAPM_Core::init() : null;
            $missing = new stdClass();
            $written = [];
            if (class_exists('ALTOS_Change_Log')) {
                ALTOS_Change_Log::set_context('ui', 'Tools: reset all rules');
            }
            try {
                foreach (self::reset_values() as $option => $value) {
                    $stored = get_option($option, $missing);
                    if ($stored === $missing || $stored === $value) {
                        continue;
                    }
                    if ($option === 'sapm_request_type_rules' && $core) {
                        $ok = $core->save_request_type_rules($value);
                    } else {
                        $ok = update_option($option, $value);
                    }
                    if ($ok) {
                        $written[] = $option;
                    }
                }
                if ($core) {
                    $core->set_rules([]);
                }
            } finally {
                if (class_exists('ALTOS_Change_Log')) {
                    ALTOS_Change_Log::clear_context();
                }
            }
            return $written;
        });
    }

    // -- Developer -----------------------------------------------------------------

    /**
     * Save the Developer switches ({"quick_panel": bool, "admin_bar_menu": bool}, only the changed ones).
     *
     * @return array|WP_Error
     */
    public function save_features() {
        $result = ALTOS_UI_Store::save_request(ALTOS_UI_Features::OPTION, [ALTOS_UI_Features::class, 'sanitize'], [
            'default' => ALTOS_UI_Features::state(),
            'keys' => array_keys(ALTOS_UI_Features::DEFAULTS),
            'max_depth' => 1,
            'note' => 'Tools: Developer',
        ]);
        if (is_array($result)) {
            $result['message'] = __('Settings saved.', 'altos');
        }
        return $result;
    }

    /**
     * Drop the rules copy in the persistent object cache now (it is dropped on every rule change anyway).
     *
     * @return array
     */
    public function clear_rule_cache(): array {
        if (class_exists('SAPM_Core')) {
            SAPM_Core::flush_rules_cache();
        }
        return ['message' => __('Rule cache cleared.', 'altos')];
    }

    /**
     * Delete measurements ({"confirm": "data"} in the POST field "confirm"): sampling data of all request types
     * and the last request snapshots, the same calls as the data part of the classic sapm_reset_auto_data.
     * Nothing versioned is written (the samples live in their own table), so there is no lock.
     *
     * @return array|WP_Error
     */
    public function reset_data() {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce is checked by the AJAX dispatcher.
        $confirm = isset($_POST['confirm']) ? sanitize_key(wp_unslash($_POST['confirm'])) : '';
        if ($confirm !== 'data') {
            return self::error('bad_request', __('The request is not valid. Reload the page and try again.', 'altos'), 400);
        }
        if (!class_exists('SAPM_Database')) {
            return self::error('unavailable', __('The measurements cannot be deleted from here. Reload the page and try again.', 'altos'), 500);
        }
        $perf_ok = !class_exists('SAPM_Perf_Store') || SAPM_Perf_Store::clear_data();
        if (!SAPM_Database::clear_sampling_data() || !$perf_ok) {
            return self::error('delete_failed', __('The measurements could not be deleted. Try again later.', 'altos'), 500);
        }
        foreach (self::PERF_TRANSIENTS as $transient) {
            delete_transient($transient);
        }
        return [
            'samples' => 0,
            'message' => __('Measurements deleted. Sampling starts over with the next requests.', 'altos'),
        ];
    }

    // -- Export and import -----------------------------------------------------------

    /**
     * Groups of the export card: label, number shown next to it, checked by default.
     *
     * @return array<int,array{id:string,label:string,count:int,checked:bool}>
     */
    public function export_groups(): array {
        $out = [];
        foreach (ALTOS_Transfer::group_labels() as $id => $label) {
            $count = $id === 'settings' ? 0 : ALTOS_Transfer::count_group($id);
            $out[] = [
                'id' => $id,
                'label' => $label,
                'count' => $count,
                'countText' => self::count_text($id, $count),
                'checked' => in_array($id, ALTOS_Transfer::DEFAULT_GROUPS, true),
            ];
        }
        return $out;
    }

    /**
     * Number next to an export group: "14 screens", "4 page types", "2 lists", "4", nothing for the settings.
     */
    private static function count_text(string $group, int $count): string {
        switch ($group) {
            case 'admin':
                /* translators: %d: number of admin screens with rules */
                return sprintf(_n('%d screen', '%d screens', $count, 'altos'), $count);
            case 'frontend':
            case 'assets':
                /* translators: %d: number of page types with rules */
                return sprintf(_n('%d page type', '%d page types', $count, 'altos'), $count);
            case 'request_types':
                /* translators: %d: number of request type lists */
                return sprintf(_n('%d list', '%d lists', $count, 'altos'), $count);
            case 'settings':
                return '';
        }
        return (string) $count;
    }

    /**
     * Export ({"groups": [...]} in the POST field "groups"): the file as a string for the browser to download.
     *
     * @return array|WP_Error
     */
    public function export() {
        $groups = self::posted_list('groups');
        $result = ALTOS_Transfer::export($groups);
        if (is_wp_error($result)) {
            return $result;
        }
        $result['message'] = __('Rules file downloaded.', 'altos');
        return $result;
    }

    /**
     * Preview of an import: POST "file" (the JSON text), "unknown" (drop or keep), optional "groups" (JSON list).
     * Nothing is written.
     *
     * @return array|WP_Error
     */
    public function import_preview() {
        $plan = self::posted_plan();
        if (is_wp_error($plan)) {
            return $plan;
        }
        ob_start();
        $this->render_preview($plan);
        return [
            'hash' => $plan['hash'],
            'count' => $plan['count'],
            'groups' => array_keys($plan['groups']),
            'html' => (string) ob_get_clean(),
        ];
    }

    /**
     * Import: the same fields as the preview plus "hash" of the previewed plan. Refused with 409 when the plan
     * built now differs (the settings or the plugins changed since the preview).
     *
     * @return array|WP_Error
     */
    public function import() {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce is checked by the AJAX dispatcher.
        $hash = isset($_POST['hash']) ? (string) wp_unslash($_POST['hash']) : '';
        if (!preg_match('/^[a-f0-9]{32}$/', $hash)) {
            return self::error('bad_request', __('The request is not valid. Reload the page and try again.', 'altos'), 400);
        }
        $file = self::posted_file();
        if (is_wp_error($file)) {
            return $file;
        }
        $result = ALTOS_Transfer::apply($file, self::posted_drop(), self::posted_groups(), $hash, 'Tools: import');
        if (is_wp_error($result)) {
            return $result;
        }
        $count = (int) $result['count'];
        $backup = $result['backup'] > 0 ? (int) $result['backup'] : ALTOS_Transfer::backup_time();
        ob_start();
        $this->render_backup($backup);
        return [
            'written' => $result['written'],
            'count' => $count,
            'backup' => $backup,
            'backupHtml' => (string) ob_get_clean(),
            'export' => $this->export_groups(),
            'message' => $count > 0
                /* translators: %d: number of changes */
                ? sprintf(_n('Imported %d change. The previous settings were backed up.', 'Imported %d changes. The previous settings were backed up.', $count, 'altos'), $count)
                : __('Nothing to import, the settings already match the file.', 'altos'),
        ];
    }

    /**
     * Restore the backup taken before the last import (POST "time" of the backup shown on the page).
     *
     * @return array|WP_Error
     */
    public function restore() {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce is checked by the AJAX dispatcher.
        $time = isset($_POST['time']) ? (int) wp_unslash($_POST['time']) : 0;
        if ($time <= 0) {
            return self::error('bad_request', __('The request is not valid. Reload the page and try again.', 'altos'), 400);
        }
        $result = ALTOS_Transfer::restore_backup($time);
        if (is_wp_error($result)) {
            return $result;
        }
        return [
            'restored' => $result['restored'],
            'export' => $this->export_groups(),
            'message' => __('The settings from before the last import are back.', 'altos'),
        ];
    }

    /**
     * @return array|WP_Error Plan of the posted file.
     */
    private static function posted_plan() {
        $file = self::posted_file();
        if (is_wp_error($file)) {
            return $file;
        }
        return ALTOS_Transfer::plan($file, self::posted_drop(), self::posted_groups());
    }

    /**
     * @return array|WP_Error Parsed file from the POST field "file".
     */
    private static function posted_file() {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce checked by the dispatcher; JSON validated by ALTOS_Transfer.
        $json = isset($_POST['file']) && is_string($_POST['file']) ? wp_unslash($_POST['file']) : '';
        return ALTOS_Transfer::parse((string) $json);
    }

    private static function posted_drop(): bool {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce is checked by the AJAX dispatcher.
        $unknown = isset($_POST['unknown']) ? sanitize_key(wp_unslash($_POST['unknown'])) : 'drop';
        return $unknown !== 'keep';
    }

    /** @return string[]|null Groups chosen in the preview, null when the field is missing (all groups of the file). */
    private static function posted_groups(): ?array {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce is checked by the AJAX dispatcher.
        if (!isset($_POST['groups'])) {
            return null;
        }
        return self::posted_list('groups');
    }

    /** @return string[] JSON list of group ids from a POST field, cleaned. */
    private static function posted_list(string $field): array {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce checked by the dispatcher; values cleaned by clean_groups().
        $raw = isset($_POST[$field]) && is_string($_POST[$field]) ? json_decode(wp_unslash($_POST[$field]), true) : null;
        return ALTOS_Transfer::clean_groups($raw);
    }

    /**
     * Print the import preview: groups of the file with their changes (each group can be left out), plugins that
     * are not installed here, plugins matched by slug, warnings, and the Import button.
     */
    public function render_preview(array $plan): void {
        $labels = ALTOS_Transfer::group_labels();
        $count = (int) $plan['count'];
        echo '<div class="altos-stack altos-tools-preview" data-altos-import-hash="' . esc_attr((string) $plan['hash']) . '" data-altos-import-count="' . esc_attr((string) $count) . '">';
        echo '<h3 class="altos-strong" id="altos-tools-preview-h" tabindex="-1">' . esc_html__('Review the changes', 'altos') . '</h3>';
        if ($plan['scope'] === 'applied') {
            ALTOS_UI_Components::notice(esc_html__('This file holds the rules applied from suggestions. They are added to the rules of this site, nothing else is removed.', 'altos'), 'info');
        }

        echo '<fieldset class="altos-stack altos-tools-preview__groups"><legend class="altos-sr">' . esc_html__('Parts to import', 'altos') . '</legend>';
        foreach ((array) $plan['file_groups'] as $group) {
            $entry = $plan['groups'][$group] ?? null;
            $lines = [];
            if ($entry !== null) {
                foreach ($entry['options'] as $option) {
                    $lines = array_merge($lines, (array) ($plan['options'][$option]['changes'] ?? []));
                }
            }
            $n = count($lines);
            if ($entry === null) {
                $meta = __('not imported', 'altos');
            } elseif ($n === 0) {
                $meta = __('no changes', 'altos');
            } else {
                /* translators: %d: number of changes */
                $meta = sprintf(_n('%d change', '%d changes', $n, 'altos'), $n);
            }
            echo '<div class="altos-tools-preview__group">';
            echo '<label class="altos-cluster"><input type="checkbox" data-altos-import-group value="' . esc_attr((string) $group) . '"' . ($entry !== null ? ' checked' : '') . '> '
                . '<span class="altos-strong">' . esc_html($labels[$group] ?? (string) $group) . '</span> <span class="altos-muted">' . esc_html($meta) . '</span></label>';
            if ($lines) {
                echo '<ul class="altos-tools-preview__list">';
                foreach (array_slice($lines, 0, self::PREVIEW_LINES) as $line) {
                    echo '<li>' . esc_html((string) $line) . '</li>';
                }
                if ($n > self::PREVIEW_LINES) {
                    /* translators: %d: number of further changes */
                    echo '<li class="altos-muted">' . esc_html(sprintf(__('and %d more', 'altos'), $n - self::PREVIEW_LINES)) . '</li>';
                }
                echo '</ul>';
            }
            echo '</div>';
        }
        echo '</fieldset>';

        if ($plan['unknown']) {
            $names = array_map('strval', array_values($plan['unknown']));
            $text = !empty($plan['drop'])
                /* translators: %s: list of plugin names */
                ? __('Not installed on this site, their rules are skipped: %s', 'altos')
                /* translators: %s: list of plugin names */
                : __('Not installed on this site, their rules are kept and apply once the plugin is installed: %s', 'altos');
            ALTOS_UI_Components::notice(esc_html(sprintf($text, implode(', ', $names))), 'warn');
        }
        if ($plan['remapped']) {
            $pairs = [];
            foreach ($plan['remapped'] as $from => $to) {
                /* translators: 1: plugin file in the file, 2: plugin file on this site */
                $pairs[] = sprintf(__('%1$s as %2$s', 'altos'), (string) $from, (string) $to);
            }
            /* translators: %s: list of plugin files */
            ALTOS_UI_Components::notice(esc_html(sprintf(__('Matched by slug: %s', 'altos'), implode(', ', $pairs))), 'info');
        }
        foreach ((array) $plan['warnings'] as $warning) {
            ALTOS_UI_Components::notice(esc_html((string) $warning), 'warn');
        }
        if ($plan['ignored']) {
            /* translators: %s: list of setting names */
            ALTOS_UI_Components::notice(esc_html(sprintf(__('Not imported, these settings cannot be moved between sites: %s', 'altos'), implode(', ', array_map('strval', $plan['ignored'])))), 'info');
        }

        echo '<div class="altos-cluster altos-tools-preview__foot">';
        if ($count > 0) {
            /* translators: %d: number of changes */
            echo '<button type="button" class="altos-btn altos-btn--primary" data-altos-import-apply>' . esc_html(sprintf(_n('Import %d change', 'Import %d changes', $count, 'altos'), $count)) . '</button>';
        } else {
            echo '<span class="altos-muted">' . esc_html__('Nothing to import, the settings already match the file.', 'altos') . '</span>';
        }
        echo '<button type="button" class="altos-btn altos-btn--xl" data-altos-import-cancel>' . esc_html__('Cancel', 'altos') . '</button>';
        echo '</div></div>';
    }

    /**
     * Print the line about the import backup with its Restore button ("" when there is no backup).
     */
    public function render_backup(int $time): void {
        $what = $time > 0 ? implode(', ', ALTOS_Transfer::backup_labels()) : '';
        echo '<div class="altos-tools-backup" data-altos-backup-what="' . esc_attr($what) . '" data-altos-backup="' . esc_attr((string) $time) . '"' . ($time > 0 ? '' : ' hidden') . '>';
        if ($time > 0) {
            $when = function_exists('wp_date')
                ? (string) wp_date(get_option('date_format', 'Y-m-d') . ' ' . get_option('time_format', 'H:i'), $time)
                : gmdate('Y-m-d H:i', $time);
            /* translators: %s: date and time of the backup */
            echo '<span class="altos-muted">' . esc_html(sprintf(__('Backup from before the last import: %s', 'altos'), $when)) . '</span> ';
            echo '<button type="button" class="altos-btn altos-btn--link" data-altos-import-restore>' . esc_html__('Restore previous settings', 'altos') . '</button>';
        }
        echo '</div>';
    }

    // -- Change log card ---------------------------------------------------------

    /**
     * Latest change log entries as rows of the Change log page (ALTOS_Page_Change_Log::row()).
     *
     * @return array{installed:bool,rows:array,url:string,sources:array}
     */
    private function recent_changes(): array {
        $out = ['installed' => false, 'rows' => [], 'url' => '', 'sources' => []];
        $log = ALTOS_UI_Page::registered()['change-log'] ?? null;
        if (!$log instanceof ALTOS_Page_Change_Log) {
            return $out;
        }
        $out['url'] = ALTOS_Page_Change_Log::url();
        if (!ALTOS_Page_Change_Log::installed()) {
            return $out;
        }
        $out['installed'] = true;
        foreach (ALTOS_Page_Change_Log::source_labels() as $source => $label) {
            $out['sources'][(string) $source] = ['label' => (string) $label, 'url' => ALTOS_Page_Change_Log::url(['source' => (string) $source])];
        }
        $result = ALTOS_Change_Log::query(['per_page' => self::CHANGES_SHOWN]);
        $items = (array) ($result['items'] ?? []);
        $undone = ALTOS_Page_Change_Log::undone_ids(array_column($items, 'id'));
        foreach ($items as $item) {
            $out['rows'][] = $log->row((array) $item, $undone);
        }
        return $out;
    }

    // -- Rendering ---------------------------------------------------------------

    /**
     * Print the MU loader card (also returned as HTML after a loader action, so the page shows the new state).
     */
    public function render_loader_card(array $loader): void {
        $state = (string) ($loader['state'] ?? 'unknown');
        $states = [
            'ok' => ['ok', __('Installed & up to date', 'altos')],
            'outdated' => ['warn', __('Installed, version differs', 'altos')],
            'inactive' => ['warn', __('Installed, not running', 'altos')],
            'missing' => ['danger', __('Not installed', 'altos')],
            'unknown' => ['warn', __('Status unknown', 'altos')],
        ];
        $status = $states[$state] ?? $states['unknown'];
        $exists = !empty($loader['exists']);
        $version = (string) ($loader['version'] ?? '');
        $plugin = (string) ($loader['pluginVersion'] ?? '');

        if (!$exists) {
            $version_text = '-';
        } elseif ($version === '') {
            /* translators: %s: version of the ALTOS plugin */
            $version_text = sprintf(__('Unknown, plugin is %s', 'altos'), $plugin);
        } elseif (!empty($loader['matches'])) {
            /* translators: %s: version of the loader file */
            $version_text = sprintf(__('%s, matches plugin', 'altos'), $version);
        } else {
            /* translators: 1: version of the loader file, 2: version of the ALTOS plugin */
            $version_text = sprintf(__('%1$s, plugin is %2$s', 'altos'), $version, $plugin);
        }

        $notes = [
            'outdated' => __('The loader file comes from another ALTOS version. Reinstall it so it matches the plugin.', 'altos'),
            'inactive' => __('The file is in place but did not run in this request, so plugin filtering is limited. Reinstall it, and make sure the plugin folder is named altos.', 'altos'),
            'missing' => !empty($loader['consent']) && $loader['consent'] === 'declined'
                ? __('ALTOS runs in limited mode: plugins load as usual and your rules are not applied.', 'altos')
                : __('Without the loader ALTOS runs in limited mode: plugins load as usual and your rules are not applied.', 'altos'),
        ];

        echo '<section class="altos-card altos-tl-card altos-tl-loader" aria-labelledby="altos-tools-loader-h" id="altos-tools-loader" data-altos-loader-state="' . esc_attr($state) . '">';
        echo '<div class="altos-tl-card__head"><h2 class="altos-title" id="altos-tools-loader-h">' . esc_html__('MU loader', 'altos') . '</h2>'
            . '<span class="altos-tl-status" data-tone="' . esc_attr($status[0]) . '"><span class="altos-tl-status__dot" aria-hidden="true"></span>' . esc_html($status[1]) . '</span></div>';
        echo '<p class="altos-tl-card__desc">' . esc_html__('A small must-use file that applies your rules before other plugins load.', 'altos') . '</p>';

        echo '<dl class="altos-tl-kv">';
        self::kv_row(__('File', 'altos'), '<code>' . esc_html((string) ($loader['path'] ?? '')) . '</code>' . ($exists ? '' : ' <span class="altos-tl-muted">' . esc_html__('(not found)', 'altos') . '</span>'));
        self::kv_row(__('Version', 'altos'), esc_html($version_text), $exists && empty($loader['matches']) ? 'warn' : '');
        self::kv_row(__('Folder writable', 'altos'), !empty($loader['writable']) ? esc_html__('Yes', 'altos') : esc_html__('No', 'altos'), !empty($loader['writable']) ? 'ok' : 'danger');
        echo '</dl>';

        if (isset($notes[$state])) {
            echo '<p class="altos-tl-tint" data-tone="' . ($state === 'missing' ? 'danger' : 'warn') . '">' . esc_html($notes[$state]) . '</p>';
        }

        // On multisite the file serves the whole network: site administrators see the buttons disabled.
        $locked = self::can_manage_loader() ? '' : ' disabled title="' . esc_attr(self::network_only_text()) . '"';
        echo '<div class="altos-tl-card__foot">';
        printf(
            '<button type="button" class="%1$s" data-altos-loader-op="install"%3$s>%2$s</button>',
            $exists ? 'altos-tl-btn' : 'altos-tl-btn altos-tl-btn--primary',
            $exists ? esc_html__('Reinstall loader', 'altos') : esc_html__('Install loader', 'altos'),
            $locked // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attribute with an escaped title.
        );
        if ($exists) {
            echo '<button type="button" class="altos-tl-btn altos-tl-btn--text-danger" data-altos-loader-op="remove"' . $locked . '>' . esc_html__('Remove loader', 'altos') . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $locked is a fixed attribute with an escaped title.
        }
        echo '</div></section>';
    }

    /** Only a network administrator may write or remove the MU loader on multisite (see ALTOS_Multisite). */
    private static function can_manage_loader(): bool {
        if (class_exists('ALTOS_Multisite')) {
            return ALTOS_Multisite::can_manage_loader();
        }
        return !(function_exists('is_multisite') && is_multisite()) || current_user_can('manage_network_plugins');
    }

    private static function network_only_text(): string {
        return __('The loader file serves every site of the network, so only a network administrator can install or remove it.', 'altos');
    }

    /**
     * One row of a key/value list. $value_html must be escaped by the caller.
     */
    private static function kv_row(string $label, string $value_html, string $tone = ''): void {
        $tone_attr = $tone !== '' ? ' data-tone="' . esc_attr($tone) . '"' : '';
        echo '<div><dt>' . esc_html($label) . '</dt><dd' . $tone_attr . '>' . $value_html . '</dd></div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped by the caller
    }

    // -- Helpers -------------------------------------------------------------------

    /**
     * Path of the loader file from altos.php, or the same path built from the WordPress constants.
     */
    private static function loader_file(): string {
        if (function_exists('sapm_get_mu_loader_file')) {
            return (string) sapm_get_mu_loader_file();
        }
        if (defined('WPMU_PLUGIN_DIR')) {
            return rtrim((string) WPMU_PLUGIN_DIR, '/\\') . '/altos.php';
        }
        if (defined('WP_CONTENT_DIR')) {
            return rtrim((string) WP_CONTENT_DIR, '/\\') . '/mu-plugins/altos.php';
        }
        return '';
    }

    /**
     * Loader path for display: relative to wp-content when it lies inside it (no full server path in the page).
     */
    private static function display_path(string $file): string {
        if ($file === '') {
            return '';
        }
        $file = str_replace('\\', '/', $file);
        if (defined('WP_CONTENT_DIR')) {
            $content = rtrim(str_replace('\\', '/', (string) WP_CONTENT_DIR), '/') . '/';
            if (strpos($file, $content) === 0) {
                return substr($file, strlen($content));
            }
        }
        return basename(dirname($file)) . '/' . basename($file);
    }

    /**
     * Combined version of the options reset by "Reset all rules".
     */
    public static function rules_version(): string {
        $values = [];
        foreach (self::RULE_OPTIONS as $option) {
            $values[$option] = get_option($option, []);
        }
        return ALTOS_UI_Store::version($values);
    }

    /**
     * Number of stored sampling rows (0 when the table is missing or the database class is not loaded).
     */
    private function sample_count(): int {
        if (!class_exists('SAPM_Database')) {
            return 0;
        }
        $stats = SAPM_Database::get_stats();
        return isset($stats['total_records']) ? (int) $stats['total_records'] : 0;
    }

    private static function conflict(string $version, string $option = self::CONSENT_OPTION): WP_Error {
        return self::error(
            'conflict',
            __('These settings were changed somewhere else in the meantime. Reload the page and make your changes again.', 'altos'),
            409,
            ['version' => $version, 'option' => $option]
        );
    }

    private static function error(string $code, string $message, int $status, array $extra = []): WP_Error {
        return new WP_Error($code, $message, array_merge(['status' => $status], $extra));
    }
}

ALTOS_UI_Page::register(new ALTOS_Page_Tools());
