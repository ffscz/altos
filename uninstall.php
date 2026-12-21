<?php
/**
 * Uninstall ALTOS
 * 
 * This file runs automatically when the plugin is deleted via WordPress admin.
 * It removes all plugin data, on multisite from every site:
 * - Database tables ({prefix}sapm_sampling_data, {prefix}altos_perf_daily, {prefix}altos_perf_req, {prefix}altos_change_log)
 * - Options (the list in sapm_uninstall_delete_options(), also as site options), migration backups sapm_backup_*
 * - Transients (_transient_sapm_*, _transient_altos_*, old rbeo_perf_* and apf_perf_*), save locks altos_ui_lock_*
 * - Post and term meta _sapm_frontend_overrides, user meta altos_ui_theme and altos_ui_mode
 * - MU-plugin loader file
 * - Scheduled cron jobs (list in sapm_uninstall_clear_cron())
 * 
 * IMPORTANT:
 * - This file only runs when user clicks "Delete" in Plugins screen
 * - Plugin must be deactivated first
 * - WordPress automatically deletes plugin files - this only cleans database
 * - Multisite compatible - cleans data from all subsites in one pass, in batches of
 *   ALTOS_Multisite::BATCH sites with a few queries per site, so hundreds of sites
 *   fit in one request
 *
 * Uninstall routines necessarily touch the plugin's custom database table
 * and orphaned options/transients with direct queries; caching and prepared
 * placeholders do not apply to one-shot cleanup on the plugin's own data.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.SchemaChange
 * phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
 * phpcs:disable WordPress.DB.PreparedSQL.NotPrepared
 * phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter
 *
 * @package SmartAdminPluginManager
 * @since   1.2.0
 * @link    https://developer.wordpress.org/plugins/plugin-basics/uninstall-methods/
 */

// Exit if not called by WordPress during uninstall
// This constant is ONLY defined when WordPress executes this file
if (!defined('WP_UNINSTALL_PLUGIN')) {
    if (!defined('ABSPATH')) {
        exit;
    }
    die('Direct access not allowed');
}

if (!class_exists('ALTOS_Multisite', false)) {
    require_once __DIR__ . '/includes/class-altos-multisite.php';
}

/**
 * Build a sanitized SAPM table name from a blog prefix.
 */
function sapm_uninstall_get_table_name(string $prefix): string {
    $clean_prefix = preg_replace('/[^A-Za-z0-9_]/', '', $prefix);
    if (!is_string($clean_prefix) || $clean_prefix === '') {
        $clean_prefix = 'wp_';
    }

    return $clean_prefix . 'sapm_sampling_data';
}

/**
 * Delete SAPM transients from a specific options table.
 */
function sapm_uninstall_delete_transients_from_options_table(string $options_table): void {
    global $wpdb;

    $clean_options_table = preg_replace('/[^A-Za-z0-9_]/', '', $options_table);
    if (!is_string($clean_options_table) || $clean_options_table === '') {
        return;
    }

    // $clean_options_table is sanitized above to only [A-Za-z0-9_]. We pass
    // the fully prepared SQL through $wpdb->query because the table identifier
    // cannot be a $wpdb->prepare placeholder.
    $sql = $wpdb->prepare(
        "DELETE FROM `{$clean_options_table}` WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
        '_transient_sapm_%',
        '_transient_timeout_sapm_%',
        '_transient_altos_%',
        '_transient_timeout_altos_%',
        'altos_ui_lock_%',
        'sapm_backup_%',
        // Request snapshots of releases that used the rbeo_ / apf_ prefix.
        '_transient_rbeo_perf_%',
        '_transient_timeout_rbeo_perf_%',
        '_transient_apf_perf_%',
        '_transient_timeout_apf_perf_%'
    );

    if (is_string($sql)) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- already-prepared SQL with sanitized table identifier
        $wpdb->query($sql);
    }
}

/**
 * Drops every ALTOS table of one site (sampling data, perf aggregate, change log) in one statement.
 */
function sapm_uninstall_drop_site_tables(string $prefix): void {
    global $wpdb;
    $tables = [];
    foreach ([sapm_uninstall_get_table_name($prefix), $prefix . 'altos_perf_daily', $prefix . 'altos_perf_req', $prefix . 'altos_change_log'] as $table_name) {
        $tables[] = '`' . preg_replace('/[^A-Za-z0-9_]/', '', $table_name) . '`';
    }
    $wpdb->query('DROP TABLE IF EXISTS ' . implode(', ', $tables));
}

/**
 * All plugin options (per site, and as site options on multisite).
 * Migration backups (sapm_backup_*) are matched by pattern in
 * sapm_uninstall_delete_transients_from_options_table().
 */
function sapm_uninstall_option_names(): array {
    return [
        'sapm_db_version',              // Database schema version
        'sapm_last_cron_update_check',  // Last update check timestamp
        'sapm_update_optimizer_config', // Update optimizer configuration
        'sapm_mode',                    // Plugin operation mode (manual/auto)
        'sapm_request_type_rules',      // AJAX/REST/Cron blocking rules
        'sapm_plugin_rules',            // Main plugin rules (SAPM_OPTION_KEY)
        'sapm_menu_snapshots',          // Admin menu snapshots (SAPM_MENU_SNAPSHOT_OPTION)
        'sapm_admin_theme',             // Theme of the 1.x settings screen (no longer written)
        'sapm_frontend_settings',       // Frontend optimizer settings
        'sapm_frontend_rules',          // Frontend plugin rules per context
        'sapm_frontend_asset_rules',    // Frontend CSS/JS dequeue rules
        'sapm_frontend_asset_audit',    // Frontend asset audit data
        'sapm_frontend_asset_audit_seen', // Frontend asset audit: last check per page type
        'altos_asset_audit_until', // Frontend asset audit: visits audit until this time
        'sapm_frontend_safe_key',       // Safe-mode signing key
        'sapm_mu_consent',              // MU-loader consent state
        'sapm_mu_loader_checked',       // Plugin version the MU-loader file was last checked against
        'sapm_mu_loader_lock',          // Lock of the MU-loader rewrite after an update
        'sapm_last_update_check',       // Update Optimizer: last real update check
        'sapm_dependency_map',          // Cached plugin dependency map (cascade blocking)
        'sapm_url_map',                 // Frontend URL map of the early page type resolver
        'sapm_conditional_rules',       // Conditional rules (device / user)
        'sapm_dependency_map_lock',     // Dependency map rebuild lock
        'sapm_schema_version',          // Migrations: schema version
        'sapm_migration_lock',          // Migrations: run lock
        'sapm_migration_error',         // Migrations: last error
        'sapm_backup_index',            // Migrations: list of option backups
        'altos_change_log_db',          // Change log table version
        'altos_pending_rewrite_flush',  // .htaccess waits for a request with every plugin
        'altos_presence_since',         // Suggestions: since when a plugin loads again
        'altos_perf_db_version',        // Perf aggregate table version
        'altos_perf_full',              // Screens that reached the auto mode sample target
        'altos_dismissed_suggestions',  // Dismissed suggestion ids
        'sapm_logic_fixes',             // Admin / frontend logic fix switches
        'sapm_admin_filtering',         // Speed up the admin switch (Simple Overview, Settings)
        'sapm_frontend_admin_logins',   // Hashed admin logins for the frontend bypass
        'sapm_last_update_checks',      // Update Optimizer: last real check per endpoint
        'sapm_dependency_map_dirty',    // Dependency map invalidation marker
        'sapm_protected_plugins',       // User list of protected plugins
        'sapm_admin_safe_key',          // Admin safe mode, emergency link and preview signing key
        'altos_admin_emergency',        // Active emergency links (hashed login, id, expiry)
        'altos_access_key',             // Signing key of safe mode, emergency links and previews (replaces sapm_admin_safe_key)
        'altos_ui_features',            // Admin UI feature switches
        'sapm_backup_import',           // Backup taken before a settings import
        'altos_content_type_plugins',   // Content type plugins seen on sampled requests
        'sapm_cascade_blocking_enabled',
        'sapm_perf_enabled',
        'sapm_perf_frontend_enabled',
        'sapm_request_type_sampling_enabled',
        'sapm_request_type_sampling_rate',
        'sapm_frontend_sampling_rate',
        'altos_network_rules',          // Network rules of a multisite (site option)
        'altos_network_enforced',       // Locks of the network rules (site option)
        // Legacy options from older releases (no longer written, cleaned up anyway)
        'sapm_github_updater_http_cache',
        'sapm_github_updater_last_good_meta',
        'apf_quick_menu_snapshots',
        'rbeo_quick_menu_snapshots',
    ];
}

/**
 * Delete the plugin options of the current site in one query (delete_option()
 * costs a query per option and site). The object cache follows in
 * sapm_uninstall_flush_site_option_cache().
 */
function sapm_uninstall_delete_site_options(array $options): void {
    global $wpdb;

    $placeholders = implode(', ', array_fill(0, count($options), '%s'));
    // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one %s per option name, built above.
    $sql = $wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name IN ({$placeholders})", $options);
    if (is_string($sql)) {
        $wpdb->query($sql);
    }
}

/**
 * Forget the deleted options of the current site in the object cache.
 */
function sapm_uninstall_flush_site_option_cache(array $options): void {
    foreach ($options as $option) {
        wp_cache_delete($option, 'options');
    }
    wp_cache_delete('alloptions', 'options');
    wp_cache_delete('notoptions', 'options');
    wp_cache_delete('sapm_plugin_rules', 'sapm');
}

/**
 * Delete MU-plugin loader file
 * 
 * Deletes the must-use plugin loader file that was created during activation.
 * File: wp-content/mu-plugins/altos.php
 * 
 * This file is outside the plugin directory, so WordPress won't delete it
 * automatically. We must remove it during uninstall.
 * 
 * Uses @ suppressor for wp_delete_file() to prevent errors if file doesn't exist
 * or lacks write permissions.
 */
function sapm_uninstall_remove_mu_loader() {
    // Use WPMU_PLUGIN_DIR if defined (WP standard constant), otherwise the
    // documented default location inside wp-content. WordPress provides no
    // dedicated helper function for the must-use plugins folder.
    $mu_dir = defined('WPMU_PLUGIN_DIR')
        ? rtrim(WPMU_PLUGIN_DIR, '/\\')
        : rtrim(WP_CONTENT_DIR, '/\\') . '/mu-plugins';
    $mu_file = $mu_dir . '/altos.php';

    // Remove MU-plugin loader if it exists
    if (file_exists($mu_file)) {
        // Use @ to suppress errors (e.g., permission denied)
        wp_delete_file($mu_file);
    }

    // For multisite: check if there's a network-wide MU-plugin location
    if (is_multisite() && defined('WPMU_PLUGIN_DIR')) {
        $network_mu_file = WPMU_PLUGIN_DIR . '/altos.php';
        
        // Only delete if it exists and is different from the main file
        if (file_exists($network_mu_file) && $network_mu_file !== $mu_file) {
            wp_delete_file($network_mu_file);
        }
    }
}

/**
 * Delete per-object frontend overrides of the current site (post meta and term meta).
 */
function sapm_uninstall_delete_site_meta(): void {
    global $wpdb;

    delete_post_meta_by_key('_sapm_frontend_overrides');
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Uninstall cleanup of our own term meta key; core has no delete_term_meta_by_key().
    $wpdb->delete($wpdb->termmeta, ['meta_key' => '_sapm_frontend_overrides']);
}

/**
 * Clear the scheduled cron jobs of the current site.
 *
 * wp_clear_scheduled_hook() removes ALL scheduled instances of the hook,
 * which is safer than wp_unschedule_event() for cleanup.
 */
function sapm_uninstall_clear_site_cron(): void {
    $cron_hooks = [
        'sapm_daily_cleanup',      // Daily cleanup of sampling data
        'sapm_cron_update_check',  // Daily update check
        'sapm_immediate_update_check', // One-off refresh of stale update data
        'altos_change_log_cleanup',    // Change log retention
        'sapm_rebuild_dependency_map', // One-off dependency map rebuild
        'altos_url_map_refresh',       // Daily rebuild of the frontend URL map
    ];

    foreach ($cron_hooks as $hook) {
        wp_clear_scheduled_hook($hook);
    }
}

/**
 * Remove everything ALTOS stored for the current site: tables, post and term
 * meta, options, transients, save locks, migration backups and cron jobs.
 */
function sapm_uninstall_site(): void {
    global $wpdb;

    $options = sapm_uninstall_option_names();
    sapm_uninstall_drop_site_tables($wpdb->prefix);
    sapm_uninstall_delete_site_meta();
    sapm_uninstall_delete_site_options($options);
    sapm_uninstall_delete_transients_from_options_table($wpdb->options);
    sapm_uninstall_flush_site_option_cache($options);
    sapm_uninstall_clear_site_cron();
}

/**
 * Network data of Network Admin > ALTOS: the cached pages of the sites table (site transients) and a save lock
 * of the network rules left by a request that died.
 */
function sapm_uninstall_delete_network_data(): void {
    global $wpdb;

    if (empty($wpdb->sitemeta)) {
        return;
    }
    // Same escaping as wpdb::esc_like(): the underscores of the prefix are literal.
    $like = static function (string $prefix): string {
        return addcslashes($prefix, '_%\\') . '%';
    };
    $network_id = function_exists('get_current_network_id') ? (int) get_current_network_id() : 1;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall cleanup of our own site transients and save locks.
    $wpdb->query($wpdb->prepare(
        "DELETE FROM {$wpdb->sitemeta} WHERE site_id = %d AND (meta_key IN (%s, %s) OR meta_key LIKE %s OR meta_key LIKE %s)",
        $network_id,
        'altos_ui_lock_altos_network_rules',
        'altos_ui_lock_altos_network_enforced',
        $like('_site_transient_altos_network_sites_'),
        $like('_site_transient_timeout_altos_network_sites_')
    ));
    wp_cache_delete($network_id . ':altos_ui_lock_altos_network_rules', 'site-options');
    wp_cache_delete($network_id . ':altos_ui_lock_altos_network_enforced', 'site-options');
}

// ============================================================================
// Main Uninstall Function
// ============================================================================

/**
 * Main uninstall function, called automatically by WordPress when the plugin is deleted.
 *
 * On multisite every site is cleaned in one pass (ALTOS_Multisite::each_site
 * reads the sites in batches and frees the runtime object cache after each
 * batch), then the network data: site options, user meta and the MU loader.
 *
 * Note: WordPress automatically deletes plugin files from wp-content/plugins/.
 * We only need to clean up database and external files (like MU-plugin).
 */
function sapm_uninstall() {
    if (is_multisite()) {
        ALTOS_Multisite::each_site('sapm_uninstall_site');
        foreach (sapm_uninstall_option_names() as $option) {
            delete_site_option($option);
        }
        sapm_uninstall_delete_network_data();
    } else {
        sapm_uninstall_site();
    }

    // Admin UI preferences (user meta is shared by the whole network, one pass is enough).
    foreach (['altos_ui_theme', 'altos_ui_mode'] as $user_meta) {
        delete_metadata('user', 0, $user_meta, '', true);
    }

    // MU-plugin loader file (outside plugin directory).
    sapm_uninstall_remove_mu_loader();
}

// ============================================================================
// Execute Uninstall
// ============================================================================

// Run the complete uninstall process
sapm_uninstall();
