<?php
/**
 * Plugin Name: ALTOS
 * Plugin URI: https://wordpress.org/plugins/altos/
 * Description: Per-screen control of which active plugins load in the WordPress admin (enable / disable / defer) to speed up admin pages.
 * Version: 2.0.4
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: FFS.cz
 * Author URI: https://ffs.cz
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: altos
 * Domain Path: /languages
 */

if (!defined('ABSPATH')) {
    exit;
}

define('SAPM_PLUGIN_FILE', __FILE__);
define('SAPM_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('SAPM_PLUGIN_URL', plugin_dir_url(__FILE__));

if (!defined('SAPM_VERSION')) {
    define('SAPM_VERSION', '2.0.4');
}
if (!defined('SAPM_OPTION_KEY')) {
    define('SAPM_OPTION_KEY', 'sapm_plugin_rules');
}
if (!defined('SAPM_MENU_SNAPSHOT_OPTION')) {
    define('SAPM_MENU_SNAPSHOT_OPTION', 'sapm_menu_snapshots');
}
if (!defined('SAPM_DEBUG')) {
    define('SAPM_DEBUG', defined('WP_DEBUG') && WP_DEBUG);
}

// Option keys used by the MU-loader install consent flow (see below).
if (!defined('SAPM_MU_CONSENT_OPTION')) {
    define('SAPM_MU_CONSENT_OPTION', 'sapm_mu_consent');
}

// SAPM_Core already declared here means the MU loader ran and filters plugin loading.
define('SAPM_MU_LOADER_RAN', class_exists('SAPM_Core', false));

// The MU loader may have loaded some classes already through a different path string
// (symlinked or junctioned plugin folder), so require_once alone does not prevent a redeclare.
foreach ([
    'SAPM_Database'         => 'class-sapm-database.php',
    'SAPM_Dependencies'     => 'class-sapm-dependencies.php',
    'SAPM_Core'             => 'class-sapm-core.php',
    'SAPM_Frontend'         => 'class-sapm-frontend.php',
] as $sapm_class => $sapm_file) {
    if (!class_exists($sapm_class, false)) {
        require_once SAPM_PLUGIN_DIR . 'includes/' . $sapm_file;
    }
}
unset($sapm_class, $sapm_file);
// Classes a frontend, REST or cron request rarely needs load on first use.
spl_autoload_register(static function (string $class): void {
    $files = [
        'SAPM_Admin' => 'class-sapm-admin.php',
        'SAPM_Update_Optimizer' => 'class-sapm-update-optimizer.php',
        'ALTOS_Presence' => 'class-altos-presence.php',
    ];
    if (isset($files[$class])) {
        require_once SAPM_PLUGIN_DIR . 'includes/' . $files[$class];
    }
});
// Before the update optimizer: a change of its options while it loads belongs to the change log.
require_once SAPM_PLUGIN_DIR . 'includes/class-altos-change-log.php';
ALTOS_Change_Log::init();
add_action('activated_plugin', ['ALTOS_Presence', 'activated'], 10, 2);
// The update optimizer hooks itself in when its file loads, in admin, cron and WP-CLI requests.
if ((is_admin() || wp_doing_cron() || (defined('WP_CLI') && WP_CLI)) && !class_exists('SAPM_Update_Optimizer', false)) {
    require_once SAPM_PLUGIN_DIR . 'includes/class-sapm-update-optimizer.php';
}
foreach (['add_option_', 'update_option_', 'delete_option_'] as $altos_hook) {
    add_action($altos_hook . 'sapm_update_optimizer_config', static function (): void {
        SAPM_Update_Optimizer::get_instance()->apply_saved_config();
    });
}
unset($altos_hook);
require_once SAPM_PLUGIN_DIR . 'includes/class-sapm-migrations.php';
require_once SAPM_PLUGIN_DIR . 'includes/class-altos-multisite.php';
if (!class_exists('SAPM_Perf_Store', false)) {
    require_once SAPM_PLUGIN_DIR . 'includes/class-sapm-perf-store.php';
}
SAPM_Migrations::init();
SAPM_Perf_Store::register_hooks();
ALTOS_Multisite::register_hooks();
SAPM_Frontend::register_admin_login_hooks();
if (class_exists('ALTOS_Signed_Access')) {
    ALTOS_Signed_Access::register_revoke_hooks();
}
if (defined('WP_CLI') && WP_CLI) {
    require_once SAPM_PLUGIN_DIR . 'includes/class-altos-cli.php';
}
// Abilities for AI assistants (WordPress 6.9+): the file loads only when the Abilities API builds its registry.
foreach (['wp_abilities_api_categories_init' => 'register_category', 'wp_abilities_api_init' => 'register'] as $altos_hook => $altos_method) {
    add_action($altos_hook, static function () use ($altos_method): void {
        if (!class_exists('ALTOS_UI_Features', false)) {
            require_once SAPM_PLUGIN_DIR . 'includes/admin-ui/class-altos-ui-features.php';
        }
        if (!class_exists('ALTOS_Abilities', false)) {
            require_once SAPM_PLUGIN_DIR . 'includes/class-altos-abilities.php';
        }
        call_user_func(['ALTOS_Abilities', $altos_method]);
    });
}
unset($altos_hook, $altos_method);
if (class_exists('SAPM_URL_Map')) {
    SAPM_URL_Map::register_hooks();
}

/**
 * Version of an ALTOS asset: the plugin version plus the file time, so a browser never keeps an old copy of a
 * changed file (one stat of a file that is enqueued anyway). $url is the asset URL or its path in the plugin.
 */
function altos_asset_ver(string $url): string {
    $rel = strpos($url, SAPM_PLUGIN_URL) === 0 ? substr($url, strlen(SAPM_PLUGIN_URL)) : ltrim($url, '/');
    $rel = (string) strtok($rel, '?');
    $time = $rel !== '' && strpos($rel, '..') === false ? @filemtime(SAPM_PLUGIN_DIR . $rel) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a missing file keeps the plain version.
    return SAPM_VERSION . ($time ? '-' . $time : '');
}

/** Enqueued ALTOS assets get altos_asset_ver() instead of the plain plugin version. */
function altos_asset_src($src) {
    if (!is_string($src) || strpos($src, SAPM_PLUGIN_URL) !== 0 || strpos($src, 'ver=' . SAPM_VERSION) === false) {
        return $src;
    }
    return str_replace('ver=' . rawurlencode(SAPM_VERSION), 'ver=' . rawurlencode(altos_asset_ver($src)), $src);
}
add_filter('style_loader_src', 'altos_asset_src', 10, 1);
add_filter('script_loader_src', 'altos_asset_src', 10, 1);
if (is_admin() && !wp_doing_ajax()) {
    add_action('admin_init', ['SAPM_Perf_Store', 'maybe_install']);
    add_action('admin_init', ['ALTOS_Multisite', 'ensure_cron']);
}

register_activation_hook(__FILE__, 'sapm_activate_plugin');
register_deactivation_hook(__FILE__, 'sapm_deactivate_plugin');

/**
 * Activation: tables, default options and cron (on every site for a network activation), and the MU-loader
 * consent: pending, so the admin notice asks before any file is written to wp-content/mu-plugins/, or granted
 * when a loader file from a previous install already exists.
 */
function sapm_activate_plugin(bool $network_wide = false): void {
    ALTOS_Multisite::activate($network_wide);
}

/**
 * Deactivation: cron and consent of the site (of every site for a network deactivation). The MU-loader file is
 * shared by the whole network and is removed only when ALTOS is not active anywhere else.
 */
function sapm_deactivate_plugin(bool $network_wide = false): void {
    ALTOS_Multisite::deactivate($network_wide);
}

/**
 * Locate the MU-plugins directory.
 *
 * WordPress provides no helper function for the must-use plugins folder, so
 * the standard idiom is to check the WPMU_PLUGIN_DIR constant (defined by
 * WordPress itself in wp-includes/default-constants.php) with a fall-back to
 * wp-content/mu-plugins. Both are official WordPress paths.
 *
 * @return string Absolute filesystem path with NO trailing slash.
 */
function sapm_get_mu_plugins_dir(): string {
    if (defined('WPMU_PLUGIN_DIR')) {
        return rtrim(WPMU_PLUGIN_DIR, '/\\');
    }
    return rtrim(WP_CONTENT_DIR, '/\\') . '/mu-plugins';
}

function sapm_get_mu_loader_file(): string {
    return sapm_get_mu_plugins_dir() . '/altos.php';
}

function sapm_mu_loader_file_exists(): bool {
    return file_exists(sapm_get_mu_loader_file());
}

// -- Consent + MU-loader management ------------------------------------------

add_action('admin_init', 'sapm_mu_consent_handle_form');
add_action('admin_notices', 'sapm_mu_consent_notice');

/**
 * Handle the "Install loader" / "Run in limited mode" form submission from
 * the admin notice. Action handler - only runs when the form is posted with
 * a valid nonce by a user who can manage_options (on multisite also
 * manage_network_plugins, see ALTOS_Multisite::can_manage_loader()).
 */
function sapm_mu_consent_handle_form(): void {
    if (!is_admin() || !current_user_can('manage_options')) {
        return;
    }

    // Auto-recover consent if a previous install's MU file is still around
    // (option first: the file check is a filesystem call on every admin request).
    if (get_option(SAPM_MU_CONSENT_OPTION) !== 'granted' && sapm_mu_loader_file_exists()) {
        update_option(SAPM_MU_CONSENT_OPTION, 'granted', true);
    }
    sapm_refresh_mu_loader();

    // On multisite the loader file serves every site, so only a network administrator decides.
    if (!isset($_POST['sapm_mu_consent_action']) || !ALTOS_Multisite::can_manage_loader()) {
        return;
    }
    if (!check_admin_referer('sapm_mu_consent', 'sapm_mu_consent_nonce')) {
        return;
    }

    $action = sanitize_key(wp_unslash($_POST['sapm_mu_consent_action']));

    // The notice form posts to the page it is shown on, so wp_get_referer() (which
    // rejects a referer equal to the current URL) would always send the admin to the
    // Plugins screen. Use the raw referer and validate it instead.
    $redirect = wp_get_raw_referer();
    $redirect = $redirect ? wp_validate_redirect($redirect, admin_url('plugins.php')) : admin_url('plugins.php');
    $redirect = remove_query_arg('sapm_mu_error', $redirect);

    if ($action === 'install') {
        if (sapm_create_mu_loader()) {
            update_option(SAPM_MU_CONSENT_OPTION, 'granted', true);
        } else {
            // Keep the consent pending and tell the admin the file could not be written.
            $redirect = add_query_arg('sapm_mu_error', '1', $redirect);
        }
    } elseif ($action === 'decline') {
        update_option(SAPM_MU_CONSENT_OPTION, 'declined', true);
    }

    wp_safe_redirect($redirect);
    exit;
}

/**
 * Render the admin notice asking for permission to write the MU-loader file
 * into wp-content/mu-plugins/.
 */
function sapm_mu_consent_notice(): void {
    if (!ALTOS_Multisite::can_manage_loader()) {
        return;
    }
    $state = get_option(SAPM_MU_CONSENT_OPTION, '');
    if ($state !== 'pending') {
        return;
    }
    // Don't show notice on the plugin's own settings page (could be confusing).
    $screen = function_exists('get_current_screen') ? get_current_screen() : null;
    if ($screen && in_array($screen->id, ['settings_page_altos', 'toplevel_page_altos'], true)) {
        return;
    }
    ?>
    <div class="notice notice-warning is-dismissible sapm-mu-consent-notice">
        <p>
            <strong>ALTOS</strong>
            &ndash;
            <?php
            printf(
                /* translators: %s: path to the wp-content/mu-plugins directory */
                esc_html__('To filter plugins on a per-screen basis at WordPress startup, this plugin needs to install a small loader file into %s. The file (about 1 KB) is automatically removed when you deactivate the plugin. Without it, the plugin runs in limited mode.', 'altos'),
                '<code>wp-content/mu-plugins/</code>'
            );
            ?>
        </p>
        <?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag added by our own redirect. ?>
        <?php if (!empty($_GET['sapm_mu_error'])) : ?>
            <p><strong><?php esc_html_e('The loader file could not be written. Please make sure wp-content/mu-plugins/ is writable and try again.', 'altos'); ?></strong></p>
        <?php endif; ?>
        <form method="post" action="" style="margin-top:6px;">
            <?php wp_nonce_field('sapm_mu_consent', 'sapm_mu_consent_nonce'); ?>
            <button type="submit" name="sapm_mu_consent_action" value="install" class="button button-primary">
                <?php esc_html_e('Install loader file', 'altos'); ?>
            </button>
            <button type="submit" name="sapm_mu_consent_action" value="decline" class="button">
                <?php esc_html_e('Run in limited mode', 'altos'); ?>
            </button>
        </form>
    </div>
    <?php
}

// -- Main plugin bootstrap ---------------------------------------------------

// Language packs from WordPress.org load automatically. The bundled /languages
// files are auto-registered by core only since WordPress 6.7, so register them
// explicitly for older supported versions (a no-op when a language pack exists).
add_action('init', static function (): void {
    load_plugin_textdomain('altos', false, dirname(plugin_basename(SAPM_PLUGIN_FILE)) . '/languages');

    // A language pack takes precedence over the bundled file, but it can lag behind
    // the strings of a fresh release. Load the bundled file as well: WordPress merges
    // the files, the pack keeps winning for strings it has and the bundled file only
    // fills the gaps, so new strings are not left untranslated until the pack catches up.
    $locale  = determine_locale();
    $bundled = SAPM_PLUGIN_DIR . 'languages/altos-' . $locale . '.mo';
    if ($locale === 'en_US' || !is_readable($bundled)) {
        return;
    }
    $pack = WP_LANG_DIR . '/plugins/altos-' . $locale . '.mo';
    if (is_readable($pack)) {
        load_textdomain('altos', $pack, $locale);
    }
    load_textdomain('altos', $bundled, $locale);
});

// Czech, Slovak and Polish typography: a one-letter preposition or conjunction is never left at the end of a line,
// it is joined to the next word with a no-break space. Only a word that starts the text or follows a space, a
// bracket, a quote or a tag counts, and nothing inside an HTML tag (<span class="a b">) changes.
add_action('init', static function (): void {
    if (!in_array(substr(determine_locale(), 0, 2), ['cs', 'sk', 'pl'], true)) {
        return;
    }
    $join = static function ($text) {
        if (!is_string($text) || $text === '') {
            return $text;
        }
        $joined = preg_replace('/<[^>]*>(*SKIP)(*F)|(?<=^|[\s(„“"\'>])([KkSsVvZzOoUuAaIiWw]) +(?=\S)/u', "\$1\u{00A0}", $text);
        return is_string($joined) ? $joined : $text;
    };
    add_filter('gettext_altos', $join);
    add_filter('ngettext_altos', $join);
    add_filter('gettext_with_context_altos', $join);
    add_filter('ngettext_with_context_altos', $join);
});

add_action('plugins_loaded', function () {
    $core = SAPM_Core::init();
    if (!SAPM_MU_LOADER_RAN) {
        // Limited mode: plugins are already loaded, so filtering now would only make
        // is_plugin_active() and similar checks lie about plugins that did load.
        remove_filter('option_active_plugins', [$core, 'filter_plugins'], 1);
        remove_filter('site_option_active_sitewide_plugins', [$core, 'filter_plugins_multisite'], 1);
    }
    if (is_admin()) {
        // AJAX calls of other plugins and the heartbeat (every 15 to 60 s from each admin window) do not load the
        // ALTOS interface; ALTOS's own AJAX actions are all named altos_* or sapm_*.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- routing only, the handlers check the nonce.
        $altos_action = isset($_REQUEST['action']) && is_string($_REQUEST['action']) ? sanitize_key(wp_unslash($_REQUEST['action'])) : '';
        $altos_ui = !wp_doing_ajax() || strpos($altos_action, 'altos_') === 0 || strpos($altos_action, 'sapm_') === 0;
        if ($altos_ui) {
            require_once SAPM_PLUGIN_DIR . 'includes/admin-ui/class-altos-ui-icons.php';
            require_once SAPM_PLUGIN_DIR . 'includes/admin-ui/class-altos-ui-components.php';
            require_once SAPM_PLUGIN_DIR . 'includes/admin-ui/class-altos-admin-app.php';
            ALTOS_Admin_App::init();
            require_once SAPM_PLUGIN_DIR . 'includes/admin-ui/class-altos-admin-drawer.php';
            ALTOS_Admin_Drawer::init();
        }
        if (is_multisite()) {
            require_once SAPM_PLUGIN_DIR . 'includes/class-altos-network.php';
            require_once SAPM_PLUGIN_DIR . 'includes/admin-ui/class-altos-network-admin.php';
            ALTOS_Network_Admin::init();
        }
        if ($altos_ui && is_file(SAPM_PLUGIN_DIR . 'includes/admin-ui/class-altos-signed-access-ui.php')) {
            require_once SAPM_PLUGIN_DIR . 'includes/admin-ui/class-altos-signed-access-ui.php';
            ALTOS_Signed_Access_UI::boot($core);
        }
        SAPM_Admin::init($core);
        if (wp_doing_ajax()) {
            SAPM_Frontend::init($core);
        }
    } elseif ($core->get_request_type() === 'frontend') {
        // Cron, REST and WP-CLI requests never render the frontend.
        SAPM_Frontend::init($core);
        // Guarded: a partly uploaded update can pair this file with an older core or without the UI file.
        if (method_exists($core, 'get_preview') && $core->get_preview() !== null
            && is_file(SAPM_PLUGIN_DIR . 'includes/admin-ui/class-altos-signed-access-ui.php')) {
            require_once SAPM_PLUGIN_DIR . 'includes/admin-ui/class-altos-signed-access-ui.php';
            ALTOS_Signed_Access_UI::boot($core);
        }
    }

    // Sampled requests note which plugins register post types or taxonomies (suggestion safety). Only trusted
    // (administrator) requests are kept, so a visitor's sample skips it.
    $altos_visitor = method_exists($core, 'is_perf_visitor') && $core->is_perf_visitor();
    if (!$altos_visitor && ($core->is_perf_sampled() || $core->is_sampled_request())) {
        require_once SAPM_PLUGIN_DIR . 'includes/class-altos-content-types.php';
        ALTOS_Content_Types::observe();
    }

    // Toolbar node for administrators. admin_bar_init fires only while the toolbar is showing
    // (logged-in users), so visitors never load the file.
    add_action('admin_bar_init', static function () use ($core): void {
        require_once SAPM_PLUGIN_DIR . 'includes/admin-ui/class-altos-admin-bar.php';
        ALTOS_Admin_Bar::boot($core);
    });
});

// Daily cleanup cron hook
add_action('sapm_daily_cleanup', ['SAPM_Database', 'run_scheduled_cleanup']);

// -- MU-loader file helpers --------------------------------------------------

function sapm_get_mu_loader_contents(): string {
    $template_path = SAPM_PLUGIN_DIR . 'templates/mu-loader.php';
    $contents = '';

    if (file_exists($template_path)) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local template file shipped with the plugin, not a remote URL.
        $contents = file_get_contents($template_path);
    }

    if ($contents === '' || $contents === false) {
        // Fallback inline loader (kept tiny - duplicates templates/mu-loader.php).
        $contents = "<?php\n" .
            "/**\n" .
            " * Plugin Name: ALTOS (MU Loader)\n" .
            " * Description: MU loader for ALTOS (core logic runs in the regular plugin).\n" .
            " * Version: " . SAPM_VERSION . "\n" .
            " * Author:\n" .
            " * Text Domain: altos\n" .
            " */\n\n" .
            "if (!defined('ABSPATH')) {\n    exit;\n}\n\n" .
            "\$sapm_plugin_root = defined('WP_PLUGIN_DIR') ? WP_PLUGIN_DIR : (defined('WP_CONTENT_DIR') ? WP_CONTENT_DIR . '/plugins' : '');\n" .
            "if (\$sapm_plugin_root === '') return;\n" .
            "\$sapm_database_path = \$sapm_plugin_root . '/altos/includes/class-sapm-database.php';\n" .
            "\$sapm_core_path = \$sapm_plugin_root . '/altos/includes/class-sapm-core.php';\n" .
            "if (file_exists(\$sapm_database_path)) {\n    require_once \$sapm_database_path;\n}\n" .
            "if (file_exists(\$sapm_core_path)) {\n    require_once \$sapm_core_path;\n    if (class_exists('SAPM_Core')) { SAPM_Core::init(); }\n}\n";
    }

    return str_replace('{{VERSION}}', SAPM_VERSION, $contents);
}

/**
 * Write the MU-loader file: from the consent form, from Tools (nonce + capability) and once after an update
 * when consent was granted before (sapm_refresh_mu_loader).
 * Path is sanitised through wp_normalize_path() and confined to wp-content/.
 */
function sapm_create_mu_loader(): bool {
    $mu_dir  = sapm_get_mu_plugins_dir();
    $mu_file = $mu_dir . '/altos.php';

    // Confine to the WordPress content directory.
    $norm_mu_dir  = wp_normalize_path($mu_dir);
    $norm_content = wp_normalize_path(WP_CONTENT_DIR);
    if (strpos($norm_mu_dir, $norm_content) !== 0) {
        return false;
    }

    if (!is_dir($mu_dir) && !wp_mkdir_p($mu_dir)) {
        return false;
    }

    $contents = sapm_get_mu_loader_contents();
    if ($contents === '') {
        return false;
    }

    // file_put_contents is the only practical option here; WP_Filesystem
    // requires user FTP credentials which are not appropriate for a
    // one-shot loader install. The file is written only after explicit
    // user consent in the admin notice (see sapm_mu_consent_handle_form).
    // Write to a temporary file first so a failed write never leaves a
    // truncated loader behind.
    $tmp_file = $mu_file . '.' . wp_generate_password(8, false) . '.tmp';
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Explicit user consent via admin notice.
    $written = file_put_contents($tmp_file, $contents, LOCK_EX);
    if ($written === false || $written !== strlen($contents)) {
        if (file_exists($tmp_file)) {
            wp_delete_file($tmp_file);
        }
        return false;
    }

    // rename() replaces the old file in one step (atomic on POSIX, MoveFileEx on Windows), so the loader is never
    // missing in between; the old file is removed first only when the platform refuses to replace it.
    // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic move of the just-written loader file.
    $moved = @rename($tmp_file, $mu_file);
    if (!$moved && file_exists($mu_file) && file_exists($tmp_file)) {
        wp_delete_file($mu_file);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Same move after the old file is gone.
        $moved = rename($tmp_file, $mu_file);
    }
    if (!$moved) {
        if (file_exists($tmp_file)) {
            wp_delete_file($tmp_file);
        }
        return false;
    }

    return true;
}

/**
 * Rewrite a loader file of another plugin version once after an update, within the consent already given.
 * The checked version is kept in a network-wide option, so the file is read only once per version.
 */
function sapm_refresh_mu_loader(): void {
    // Network-wide on multisite (one file serves all sites), autoloaded on a single site (read on every admin request).
    $multi = is_multisite();
    $checked = $multi ? get_site_option('sapm_mu_loader_checked', '') : get_option('sapm_mu_loader_checked', '');
    if ($checked === SAPM_VERSION || get_option(SAPM_MU_CONSENT_OPTION) !== 'granted' || !ALTOS_Multisite::can_manage_loader()) {
        return;
    }
    // One request at a time: two admin requests right after an update would otherwise write the file together.
    $lock = 'sapm_mu_loader_lock';
    $locked = $multi ? add_site_option($lock, time()) : add_option($lock, time(), '', false);
    if (!$locked) {
        $since = (int) ($multi ? get_site_option($lock, 0) : get_option($lock, 0));
        if ($since > time() - MINUTE_IN_SECONDS) {
            return;
        }
        // A lock left by a request that died: take it over.
        $multi ? update_site_option($lock, time()) : update_option($lock, time(), false);
    }
    $file = sapm_get_mu_loader_file();
    if (file_exists($file)) {
        $headers = get_file_data($file, ['name' => 'Plugin Name', 'version' => 'Version']);
        // Only our own loader is rewritten, never another file with the same name.
        $ours = trim((string) ($headers['name'] ?? '')) === 'ALTOS (MU Loader)';
        if ($ours && trim((string) ($headers['version'] ?? '')) !== SAPM_VERSION) {
            // A failed write keeps the old file, which still works; Tools then shows it as outdated and reinstalls it.
            sapm_create_mu_loader();
        }
    }
    $multi ? update_site_option('sapm_mu_loader_checked', SAPM_VERSION) : update_option('sapm_mu_loader_checked', SAPM_VERSION, true);
    $multi ? delete_site_option($lock) : delete_option($lock);
}

/**
 * Remove the MU-loader file written by sapm_create_mu_loader().
 */
function sapm_remove_mu_loader(): void {
    $mu_file = sapm_get_mu_loader_file();
    if (file_exists($mu_file)) {
        wp_delete_file($mu_file);
    }
}
