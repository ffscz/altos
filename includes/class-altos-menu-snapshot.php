<?php
/**
 * State of the admin menu snapshot (option sapm_menu_snapshots, written by SAPM_Admin::capture_menu_snapshots()).
 *
 * The snapshot keeps the menu items of plugins, so a plugin skipped by a rule keeps its menu entry. It is captured
 * on an ALTOS page, where every plugin loads. The __meta entry holds a fingerprint of the active plugins (active_hash
 * over the plugin files, versions_hash over their versions) and the list of active plugins: the snapshot is out of
 * date when the active plugins or their versions changed since, and it is captured again only then, when a
 * rebuild was requested or when it is older than MAX_AGE, never on every view.
 *
 * @package ALTOS
 */

if (!defined('ABSPATH')) {
    exit;
}

final class ALTOS_Menu_Snapshot {

    public const OPTION = 'sapm_menu_snapshots';

    private static function option(): string {
        return defined('SAPM_MENU_SNAPSHOT_OPTION') ? (string) SAPM_MENU_SNAPSHOT_OPTION : self::OPTION;
    }

    /**
     * Fingerprint of the active plugins: active_hash as stored by 1.x (md5 of the files joined with |) and
     * versions_hash over file and version of every active plugin.
     *
     * @param string[] $active       Active plugin files (site and network), in the stored order.
     * @param array    $plugins_info get_plugins() result.
     * @return array{active_hash:string,versions_hash:string}
     */
    public static function fingerprint(array $active, array $plugins_info): array {
        $active = array_values(array_map('strval', $active));
        $versions = [];
        foreach ($active as $plugin) {
            $versions[$plugin] = (string) ($plugins_info[$plugin]['Version'] ?? '');
        }
        ksort($versions);
        return [
            'active_hash' => md5(implode('|', $active)),
            'versions_hash' => md5(serialize($versions)), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- hash input only, never unserialized.
        ];
    }

    /** Age in seconds after which an ALTOS page load captures the snapshot again (menus change without updates). */
    public const MAX_AGE = 86400;

    /**
     * Version of the snapshot content. 2 (2.0.2): pages are also found by the plugin that registered them, not only
     * by its name; an older snapshot is captured again on the next ALTOS page load.
     */
    public const FORMAT = 2;

    /**
     * Why the snapshot has to be captured now: missing, rebuild (requested), changed (plugins or versions),
     * expired (older than MAX_AGE, only when $now is given), or '' when the stored snapshot matches the
     * fingerprint and nothing needs to be written.
     */
    public static function capture_reason(array $snapshots, array $fingerprint, int $now = 0): string {
        $meta = isset($snapshots['__meta']) && is_array($snapshots['__meta']) ? $snapshots['__meta'] : [];
        if (!$meta || empty($meta['captured_at'])) {
            return 'missing';
        }
        if (!empty($meta['rebuild'])) {
            return 'rebuild';
        }
        if ((string) ($meta['active_hash'] ?? '') !== $fingerprint['active_hash']
            || (string) ($meta['versions_hash'] ?? '') !== $fingerprint['versions_hash']) {
            return 'changed';
        }
        if ((int) ($meta['format'] ?? 1) < self::FORMAT) {
            return 'format';
        }
        if ($now > 0 && $now - (int) $meta['captured_at'] >= self::MAX_AGE) {
            return 'expired';
        }
        return '';
    }

    /**
     * __meta entry of a fresh capture.
     *
     * @param string[] $active Active plugin files.
     */
    public static function meta(array $fingerprint, array $active, string $reason, int $now): array {
        return [
            'captured_at' => $now,
            'active_hash' => $fingerprint['active_hash'],
            'versions_hash' => $fingerprint['versions_hash'],
            'active' => array_values(array_map('strval', $active)),
            'reason' => $reason,
            'format' => self::FORMAT,
        ];
    }

    /**
     * State of the stored snapshot against the current plugins.
     *
     * @param string[] $active       Active plugin files now.
     * @param array    $plugins_info get_plugins() result.
     * @return array{state:string,captured:int,plugins:int,added:string[],removed:string[],updated:bool,reason:string}
     *               state: missing, stale (plugins or versions changed, or a rebuild is pending) or ok.
     */
    public static function status(array $snapshots, array $active, array $plugins_info): array {
        $meta = isset($snapshots['__meta']) && is_array($snapshots['__meta']) ? $snapshots['__meta'] : [];
        $plugins = 0;
        foreach ($snapshots as $key => $entry) {
            if ($key !== '__meta' && is_array($entry)) {
                $plugins++;
            }
        }
        $fingerprint = self::fingerprint($active, $plugins_info);
        $reason = self::capture_reason($snapshots, $fingerprint);
        $known = isset($meta['active']) && is_array($meta['active']) ? array_map('strval', $meta['active']) : null;
        $active = array_values(array_map('strval', $active));
        $added = $known === null ? [] : array_values(array_diff($active, $known));
        $removed = $known === null ? [] : array_values(array_diff($known, $active));
        $state = $reason === 'missing' ? 'missing' : ($reason === '' ? 'ok' : 'stale');
        return [
            'state' => $state,
            'captured' => (int) ($meta['captured_at'] ?? 0),
            'plugins' => $plugins,
            'added' => $added,
            'removed' => $removed,
            'updated' => $reason === 'changed' && !$added && !$removed,
            'reason' => (string) ($meta['reason'] ?? ''),
            'pending' => $reason === 'rebuild',
        ];
    }

    /**
     * Ask for a fresh capture on the next ALTOS page load (the menu exists only while a full admin page is
     * built, never in an AJAX request). Returns false when nothing was stored.
     */
    public static function request_rebuild(): bool {
        $option = self::option();
        $snapshots = get_option($option, []);
        $snapshots = is_array($snapshots) ? $snapshots : [];
        $meta = isset($snapshots['__meta']) && is_array($snapshots['__meta']) ? $snapshots['__meta'] : [];
        if (!empty($meta['rebuild'])) {
            return true;
        }
        $meta['rebuild'] = true;
        $snapshots['__meta'] = $meta;
        update_option($option, $snapshots, false);
        $check = get_option($option, []);
        return is_array($check) && !empty($check['__meta']['rebuild']);
    }
}
