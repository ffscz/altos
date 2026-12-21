<?php
/**
 * WP-CLI: wp altos rules export | import | clear-cache, on top of ALTOS_Transfer (the same code as Export and
 * Import in Tools > Maintenance). Loaded by altos.php only when WP_CLI is defined.
 *
 * @package ALTOS
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!defined('WP_CLI') || !WP_CLI || !class_exists('WP_CLI')) {
    return;
}

require_once __DIR__ . '/admin-ui/class-altos-ui-store.php';
require_once __DIR__ . '/class-altos-transfer.php';

/**
 * Export, import and cache of the ALTOS rules.
 */
final class ALTOS_CLI_Rules {

    /**
     * Export the rules as an ALTOS rules file (JSON). Safe mode keys and administrator accounts are never exported.
     *
     * ## OPTIONS
     *
     * [--groups=<groups>]
     * : Comma separated parts: admin, frontend, request_types, conditions, assets, settings. Default: all except settings.
     *
     * [--file=<file>]
     * : Write the file here instead of printing it.
     *
     * ## EXAMPLES
     *
     *     wp altos rules export --file=altos-rules.json
     *     wp altos rules export --groups=admin,request_types > rules.json
     *
     * @param array $args
     * @param array $assoc
     */
    public function export($args, $assoc): void {
        $groups = isset($assoc['groups']) ? self::groups((string) $assoc['groups']) : ALTOS_Transfer::DEFAULT_GROUPS;
        $result = ALTOS_Transfer::export($groups);
        if (is_wp_error($result)) {
            WP_CLI::error($result->get_error_message());
        }
        $target = isset($assoc['file']) ? (string) $assoc['file'] : '';
        if ($target === '') {
            WP_CLI::line($result['json']);
            return;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- WP-CLI writes the file the user named.
        if (file_put_contents($target, $result['json'] . "\n") === false) {
            WP_CLI::error(sprintf('The file %s could not be written.', $target));
        }
        WP_CLI::success(sprintf('Rules exported to %s.', $target));
    }

    /**
     * Import an ALTOS rules file. Shows the changes first; the current settings are backed up before anything is
     * written, and every change is recorded in the change log.
     *
     * ## OPTIONS
     *
     * <file>
     * : Path of the file, or - to read standard input.
     *
     * [--groups=<groups>]
     * : Comma separated parts to import. Default: every part of the file.
     *
     * [--keep-unknown]
     * : Keep rules of plugins that are not installed on this site (default: skip them).
     *
     * [--dry-run]
     * : Only show the changes.
     *
     * [--yes]
     * : Import without asking.
     *
     * ## EXAMPLES
     *
     *     wp altos rules import altos-rules.json --dry-run
     *     wp altos rules import altos-rules.json --yes
     *
     * @param array $args
     * @param array $assoc
     */
    public function import($args, $assoc): void {
        $path = isset($args[0]) ? (string) $args[0] : '';
        if ($path === '') {
            WP_CLI::error('Name the file to import.');
        }
        if ($path !== '-' && !is_readable($path)) {
            WP_CLI::error(sprintf('The file %s cannot be read.', $path));
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file named by the user.
        $json = file_get_contents($path === '-' ? 'php://stdin' : $path, false, null, 0, ALTOS_Transfer::MAX_BYTES + 1);
        $file = ALTOS_Transfer::parse(is_string($json) ? $json : '');
        if (is_wp_error($file)) {
            WP_CLI::error($file->get_error_message());
        }
        $groups = isset($assoc['groups']) ? self::groups((string) $assoc['groups']) : null;
        $drop = empty($assoc['keep-unknown']);
        $plan = ALTOS_Transfer::plan($file, $drop, $groups);
        if (is_wp_error($plan)) {
            WP_CLI::error($plan->get_error_message());
        }

        $labels = ALTOS_Transfer::group_labels();
        foreach ($plan['groups'] as $group => $entry) {
            WP_CLI::line(sprintf('%s: %d change(s)', $labels[$group] ?? $group, $entry['count']));
            foreach ($entry['options'] as $option) {
                foreach ($plan['options'][$option]['changes'] as $line) {
                    WP_CLI::line('  ' . $line);
                }
            }
        }
        foreach ($plan['unknown'] as $plugin => $name) {
            WP_CLI::warning(sprintf('Not installed here, rules %s: %s (%s)', $drop ? 'skipped' : 'kept', $name, $plugin));
        }
        foreach ($plan['remapped'] as $from => $to) {
            WP_CLI::line(sprintf('Matched by slug: %s as %s', $from, $to));
        }
        foreach ($plan['warnings'] as $warning) {
            WP_CLI::warning($warning);
        }
        if ($plan['count'] === 0) {
            WP_CLI::success('Nothing to import, the settings already match the file.');
            return;
        }
        if (!empty($assoc['dry-run'])) {
            WP_CLI::success(sprintf('Dry run: %d change(s) would be imported.', $plan['count']));
            return;
        }
        if (empty($assoc['yes'])) {
            WP_CLI::confirm(sprintf('Import %d change(s)?', $plan['count']));
        }

        $result = ALTOS_Transfer::apply($file, $drop, $groups, $plan['hash'], 'WP-CLI import');
        if (is_wp_error($result)) {
            WP_CLI::error($result->get_error_message());
        }
        WP_CLI::success(sprintf('Imported %d change(s). The previous settings are backed up in %s.', $result['count'], ALTOS_Transfer::BACKUP_OPTION));
    }

    /**
     * Clear cached copies of the rules (object cache, option cache, dependency map, suggestion statistics), for
     * example after a deploy that changed the options in the database directly.
     *
     * @subcommand clear-cache
     *
     * @param array $args
     * @param array $assoc
     */
    public function clear_cache($args, $assoc): void {
        ALTOS_Transfer::clear_cache();
        WP_CLI::success('ALTOS rule caches cleared.');
    }

    /** @return string[] */
    private static function groups(string $list): array {
        $wanted = array_filter(array_map('trim', explode(',', $list)), 'strlen');
        $groups = ALTOS_Transfer::clean_groups($wanted);
        $unknown = array_diff($wanted, $groups);
        if ($unknown) {
            WP_CLI::error(sprintf('Unknown part(s): %s. Use %s.', implode(', ', $unknown), implode(', ', array_keys(ALTOS_Transfer::GROUPS))));
        }
        return $groups;
    }
}

WP_CLI::add_command('altos rules', 'ALTOS_CLI_Rules');
