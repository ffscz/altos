<?php
/**
 * Multisite lifecycle of ALTOS: per-site install on activation and for sites created after a network activation,
 * deactivation that keeps the shared MU loader while ALTOS is still active elsewhere in the network, ALTOS tables
 * dropped with a deleted site, and a batched walk over all sites (also used by uninstall.php).
 *
 * The MU loader (wp-content/mu-plugins/altos.php) is one file for the whole network and runs on every site.
 *
 * @package ALTOS
 */

if (!defined('ABSPATH')) {
    exit;
}

final class ALTOS_Multisite {

    /** Sites per get_sites() call; the object cache runtime is flushed after each batch. */
    public const BATCH = 100;

    /** Tables of one site, without the site prefix. */
    public const TABLES = ['sapm_sampling_data', 'altos_perf_daily', 'altos_perf_req', 'altos_change_log'];

    /** Cron hooks of one site, cleared on deactivation. */
    public const CRON_HOOKS = ['sapm_daily_cleanup', 'altos_change_log_cleanup', 'sapm_cron_update_check', 'sapm_immediate_update_check', 'sapm_rebuild_dependency_map', 'altos_url_map_refresh'];

    public const CONSENT_OPTION = 'sapm_mu_consent';

    public static function register_hooks(): void {
        if (!is_multisite()) {
            return;
        }
        // After core (priority 10) created the tables and the first user of the new site.
        add_action('wp_initialize_site', [__CLASS__, 'initialize_site'], 20, 1);
        add_filter('wpmu_drop_tables', [__CLASS__, 'drop_tables'], 10, 2);
    }

    /** Basename of the ALTOS plugin (altos/altos.php). */
    public static function plugin(): string {
        if (defined('SAPM_PLUGIN_FILE') && function_exists('plugin_basename')) {
            return (string) plugin_basename(SAPM_PLUGIN_FILE);
        }
        return 'altos/altos.php';
    }

    /**
     * Run $callback(blog_id) on every site of the installation, switched to that site. Sites are read in batches
     * of BATCH ids and the runtime object cache is flushed after each batch, so memory does not grow with the
     * number of sites.
     *
     * @return int Number of sites visited.
     */
    public static function each_site(callable $callback): int {
        $visited = 0;
        $offset = 0;
        do {
            $ids = get_sites([
                'fields' => 'ids',
                'number' => self::BATCH,
                'offset' => $offset,
                'orderby' => 'id',
                'order' => 'ASC',
                'update_site_meta_cache' => false,
            ]);
            $ids = is_array($ids) ? $ids : [];
            foreach ($ids as $blog_id) {
                switch_to_blog((int) $blog_id);
                try {
                    $callback((int) $blog_id);
                } finally {
                    restore_current_blog();
                }
                $visited++;
            }
            self::flush_runtime_cache();
            $offset += self::BATCH;
        } while (count($ids) === self::BATCH);
        return $visited;
    }

    /**
     * Forget the in-memory object cache (persistent caches keep their data). Every switched site leaves its
     * options there, which adds up on a network with hundreds of sites.
     */
    public static function flush_runtime_cache(): void {
        if (function_exists('wp_cache_supports') && function_exists('wp_cache_flush_runtime')) {
            if (wp_cache_supports('flush_runtime')) {
                wp_cache_flush_runtime();
            }
            return;
        }
        if (function_exists('wp_using_ext_object_cache') && !wp_using_ext_object_cache() && function_exists('wp_cache_flush')) {
            wp_cache_flush();
        }
    }

    /** Is the plugin activated for the whole network? */
    public static function network_active(string $plugin): bool {
        if (!is_multisite()) {
            return false;
        }
        $network = get_site_option('active_sitewide_plugins', []);
        return is_array($network) && isset($network[$plugin]);
    }

    /**
     * Does any other activation of the plugin keep the shared MU loader in use? Called from the deactivation hook,
     * which runs before WordPress saves the new plugin lists: the network list (network deactivation) or the
     * current site (deactivation on one site) still contains the plugin and is left out of the check. The other
     * sites are read straight from their options tables, one small query per site, stopping at the first hit.
     */
    public static function active_elsewhere(string $plugin, bool $network_wide): bool {
        global $wpdb;
        if (!is_multisite()) {
            return false;
        }
        if (!$network_wide && self::network_active($plugin)) {
            return true;
        }
        $current = (int) get_current_blog_id();
        $offset = 0;
        do {
            $ids = get_sites([
                'fields' => 'ids',
                'number' => self::BATCH,
                'offset' => $offset,
                'orderby' => 'id',
                'order' => 'ASC',
                'update_site_meta_cache' => false,
            ]);
            $ids = is_array($ids) ? $ids : [];
            foreach ($ids as $blog_id) {
                if (!$network_wide && (int) $blog_id === $current) {
                    continue;
                }
                $table = preg_replace('/[^A-Za-z0-9_]/', '', $wpdb->get_blog_prefix((int) $blog_id) . 'options');
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- raw list of another site, table name from the site prefix.
                $raw = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM `{$table}` WHERE option_name = %s LIMIT 1", 'active_plugins'));
                $list = is_string($raw) ? maybe_unserialize($raw) : null;
                if (is_array($list) && in_array($plugin, $list, true)) {
                    return true;
                }
            }
            $offset += self::BATCH;
        } while (count($ids) === self::BATCH);
        return false;
    }

    /**
     * Daily cleanups (samples, daily aggregates, request log, change log) are scheduled on activation only. They
     * get lost when the plugin is activated without the hook (a direct write to active_plugins, a migration) or
     * the cron option is restored without them, and the tables then grow without a limit. The cron array is
     * autoloaded, so checking it on admin_init costs no query.
     */
    public static function ensure_cron(): void {
        if (!wp_next_scheduled('sapm_daily_cleanup')) {
            SAPM_Database::schedule_cleanup();
        }
        if (class_exists('ALTOS_Change_Log') && !wp_next_scheduled(ALTOS_Change_Log::CRON_HOOK)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', ALTOS_Change_Log::CRON_HOOK);
        }
        // Visits read this option: created autoloaded, so a site without object cache does not query it.
        if (class_exists('SAPM_Frontend') && get_option(SAPM_Frontend::ASSET_AUDIT_UNTIL_OPTION, null) === null) {
            add_option(SAPM_Frontend::ASSET_AUDIT_UNTIL_OPTION, 0, '', true);
        }
    }

    /**
     * Tables, default options and cron of the current site: what activation does on each site.
     */
    public static function install_site(): void {
        SAPM_Logic_Fixes::reset_cache();
        // Before create_tables(): it writes sapm_db_version, a marker of an existing install.
        SAPM_Logic_Fixes::persist_defaults();
        SAPM_Database::persist_protected_defaults();
        SAPM_Database::reset_cache();
        SAPM_Database::create_tables();
        SAPM_Database::schedule_cleanup();
        ALTOS_Change_Log::install();
        SAPM_Perf_Store::install();
        SAPM_Frontend::refresh_admin_logins();
    }

    /**
     * Activation hook. Network activation installs every site; the MU loader consent is stored on the site where
     * the plugin was activated (the main site for a network activation).
     */
    public static function activate(bool $network_wide): void {
        if ($network_wide && is_multisite()) {
            self::each_site(static function (): void {
                self::install_site();
            });
        } else {
            self::install_site();
        }
        SAPM_Logic_Fixes::reset_cache();
        // An existing loader file means consent given earlier; otherwise the admin notice asks first.
        update_option(self::CONSENT_OPTION, self::loader_exists() ? 'granted' : 'pending', true);
    }

    /**
     * A site created while ALTOS is network-active: install it like a network activation would have. The loader
     * consent is set only when the loader file is already in place (the decision belongs to the network, it was
     * asked for on the main site).
     *
     * @param WP_Site|object $site
     */
    public static function initialize_site($site): void {
        $blog_id = is_object($site) && isset($site->blog_id) ? (int) $site->blog_id : 0;
        if ($blog_id <= 0 || !self::network_active(self::plugin())) {
            return;
        }
        switch_to_blog($blog_id);
        try {
            self::install_site();
            if (self::loader_exists()) {
                update_option(self::CONSENT_OPTION, 'granted', true);
            }
        } finally {
            restore_current_blog();
            SAPM_Logic_Fixes::reset_cache();
            SAPM_Database::reset_cache();
        }
    }

    /**
     * Deactivation hook. The shared MU loader is removed only when no other activation uses it. A network
     * deactivation clears the cron and the consent on every site, except sites that still activate ALTOS
     * themselves.
     */
    public static function deactivate(bool $network_wide): void {
        $plugin = self::plugin();
        if (!self::active_elsewhere($plugin, $network_wide) && function_exists('sapm_remove_mu_loader')) {
            sapm_remove_mu_loader();
        }
        if ($network_wide && is_multisite()) {
            self::each_site(static function () use ($plugin): void {
                if (!in_array($plugin, (array) get_option('active_plugins', []), true)) {
                    self::deactivate_site();
                }
            });
            return;
        }
        self::deactivate_site();
    }

    /** Cron and loader consent of the current site. */
    public static function deactivate_site(): void {
        foreach (self::CRON_HOOKS as $hook) {
            wp_clear_scheduled_hook($hook);
        }
        delete_option(self::CONSENT_OPTION);
    }

    /**
     * Filter wpmu_drop_tables: core drops only its own tables with a deleted site.
     *
     * @param mixed $tables
     * @param mixed $blog_id
     * @return mixed
     */
    public static function drop_tables($tables, $blog_id = 0) {
        global $wpdb;
        if (!is_array($tables) || (int) $blog_id <= 0) {
            return $tables;
        }
        $prefix = $wpdb->get_blog_prefix((int) $blog_id);
        foreach (self::TABLES as $table) {
            $tables[] = $prefix . $table;
        }
        return $tables;
    }

    /**
     * May the current user write or remove the MU loader? On multisite the file serves the whole network, so only
     * a network administrator (manage_network_plugins) may.
     */
    public static function can_manage_loader(): bool {
        if (!current_user_can('manage_options')) {
            return false;
        }
        return !is_multisite() || current_user_can('manage_network_plugins');
    }

    private static function loader_exists(): bool {
        return function_exists('sapm_mu_loader_file_exists') && sapm_mu_loader_file_exists();
    }
}
