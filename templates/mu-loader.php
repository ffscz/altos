<?php
/**
 * Plugin Name: ALTOS (MU Loader)
 * Description: MU loader for ALTOS (core logic runs in the regular plugin).
 * Version: {{VERSION}}
 * Author: FFS.cz
 * Text Domain: altos
 *
 * This file is the *content* of the MU-loader that gets written to
 * wp-content/mu-plugins/altos.php - only after the site admin
 * explicitly clicks "Install loader file" in the consent admin notice.
 * See sapm_create_mu_loader() in the main plugin file.
 *
 * Because this code runs from the must-use plugins folder (loaded before
 * regular plugins), the SAPM_PLUGIN_* constants are NOT yet defined. We must
 * therefore rely on WordPress's own location constants to find the plugin
 * directory. WP_PLUGIN_DIR is the official, WordPress-defined constant for
 * the plugins folder (set by wp-includes/default-constants.php); WP exposes
 * no helper function callable at this load stage.
 */

if (!defined('ABSPATH')) {
    exit;
}

// Resolve the plugins directory. WP_PLUGIN_DIR is the standard constant set
// by WordPress core; WP_CONTENT_DIR is the documented fallback.
$sapm_plugins_root = defined('WP_PLUGIN_DIR')
    ? rtrim(WP_PLUGIN_DIR, '/\\')
    : (defined('WP_CONTENT_DIR') ? rtrim(WP_CONTENT_DIR, '/\\') . '/plugins' : '');

if ($sapm_plugins_root === '') {
    return; // No way to locate plugins - bail out silently.
}

$sapm_plugin_dir        = $sapm_plugins_root . '/altos/includes';
$sapm_database_path     = $sapm_plugin_dir . '/class-sapm-database.php';
$sapm_dependencies_path = $sapm_plugin_dir . '/class-sapm-dependencies.php';
$sapm_core_path         = $sapm_plugin_dir . '/class-sapm-core.php';

if (file_exists($sapm_database_path)) {
    require_once $sapm_database_path;
}

if (file_exists($sapm_dependencies_path)) {
    require_once $sapm_dependencies_path;
}

if (file_exists($sapm_core_path)) {
    require_once $sapm_core_path;
    if (class_exists('SAPM_Core')) {
        SAPM_Core::init();
    }
}
