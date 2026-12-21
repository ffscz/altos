<?php
/**
 * ALTOS page: Tools > Change log. Every logged change of the rule and settings options (ALTOS_Change_Log, table
 * altos_change_log, 90 days) with filters (setting, source, user, dates), the difference of each change and Undo.
 *
 * Undo writes the value an entry replaced back through ALTOS_UI_Store (lock, version check, change log entry with
 * source "undo" and undo_of = entry id). It is refused when the setting changed after the entry: the response names
 * the newest change, which the page offers to undo first. Values are shown as stored, which is already redacted;
 * they are redacted again with the current secrets before they are shown, so no secret leaves the server.
 *
 * @package ALTOS
 */

if (!defined('ABSPATH')) {
    exit;
}

class ALTOS_Page_Change_Log extends ALTOS_UI_Page {

    public const SECTION = 'changelog';
    public const UNDO_ACTION = 'altos_changelog_undo';

    /** Options logged but never undone here (sapm_mu_consent goes with the loader file, see undo_allowed()). */
    public const UNDO_EXCLUDED = ['sapm_mu_consent'];
    public const PER_PAGE = 20;

    /** Query arguments of the filters. */
    public const ARGS = ['option' => 'cl_option', 'source' => 'cl_source', 'user' => 'cl_user', 'from' => 'cl_from', 'to' => 'cl_to', 'page' => 'cl_page'];

    /** Most difference lines shown for one entry. */
    public const MAX_DIFF = 60;

    /** Longest value shown in a difference line. */
    public const MAX_VALUE_CHARS = 160;

    /** Options whose leaf values are rule states (stored enabled / disabled / defer, missing = Default). */
    private const RULE_STATE_OPTIONS = ['sapm_plugin_rules', 'altos_network_rules'];

    /** @var array<string,string>|null plugin file => name */
    private $names = null;

    public function id(): string {
        return 'change-log';
    }

    public function view(): string {
        return 'tools';
    }

    public function sections(): array {
        return [self::SECTION => __('Change log', 'altos')];
    }

    public function title(): string {
        return __('Change log', 'altos');
    }

    public function ajax_actions(): array {
        return [self::UNDO_ACTION => [$this, 'undo']];
    }

    public function data(string $section = ''): array {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filters.
        $filters = self::filters(is_array($_GET) ? wp_unslash($_GET) : []);
        $installed = self::installed();
        $result = ['items' => [], 'total' => 0, 'page' => 1, 'pages' => 0];
        $users = [];
        if ($installed) {
            $result = ALTOS_Change_Log::query(self::query_args($filters));
            $users = self::users();
        }
        $undone = $installed ? self::undone_ids(array_column((array) $result['items'], 'id')) : [];
        $rows = [];
        foreach ((array) $result['items'] as $item) {
            $rows[] = $this->row((array) $item, $undone);
        }
        return [
            'installed' => $installed,
            'filters' => $filters,
            'options' => self::option_labels(),
            'sources' => self::source_labels(),
            'users' => $users,
            'rows' => $rows,
            'total' => (int) $result['total'],
            'page' => (int) $result['page'],
            'pages' => (int) $result['pages'],
            'retention' => defined('ALTOS_Change_Log::RETENTION_DAYS') ? (int) ALTOS_Change_Log::RETENTION_DAYS : 90,
            'undo' => self::undo_config(),
            'versions' => [],
        ];
    }

    /**
     * Action and texts of the Undo buttons (also used by the Overview, which shows the latest changes).
     */
    public static function undo_config(): array {
        return [
            'action' => self::UNDO_ACTION,
            'confirmTitle' => __('Undo this change?', 'altos'),
            'confirmText' => __('The setting goes back to the value it had before this change. The undo is recorded in the change log and can be undone too.', 'altos'),
            'confirmButton' => __('Undo', 'altos'),
            'newerTitle' => __('Changed again since', 'altos'),
            /* translators: 1: setting, 2: time of the newer change */
            'newerText' => __('%1$s was changed again later (%2$s). Undo the newer change first, then this one.', 'altos'),
            'newerButton' => __('Undo the newer change', 'altos'),
            'reload' => __('Reload', 'altos'),
        ];
    }

    public static function url(array $filters = []): string {
        $url = class_exists('ALTOS_Admin_App') ? ALTOS_Admin_App::url('tools', self::SECTION) : '';
        $args = [];
        foreach (self::ARGS as $key => $arg) {
            if (isset($filters[$key]) && $filters[$key] !== '' && $filters[$key] !== 0 && !($key === 'page' && (int) $filters[$key] <= 1)) {
                $args[$arg] = (string) $filters[$key];
            }
        }
        return $args && function_exists('add_query_arg') ? add_query_arg($args, $url) : $url;
    }

    // -- Filters ----------------------------------------------------------------------

    /**
     * Filters from the query string, validated (unknown values are dropped).
     *
     * @return array{option:string,source:string,user:int,from:string,to:string,page:int}
     */
    public static function filters(array $query): array {
        $get = static function (string $key) use ($query): string {
            $value = $query[self::ARGS[$key]] ?? '';
            return is_scalar($value) ? trim((string) $value) : '';
        };
        $option = $get('option');
        $source = $get('source');
        $date = static function (string $value): string {
            if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                return '';
            }
            return $value;
        };
        $from = $date($get('from'));
        $to = $date($get('to'));
        if ($from !== '' && $to !== '' && $from > $to) {
            list($from, $to) = [$to, $from];
        }
        $user = $get('user');
        return [
            'option' => in_array($option, self::tracked(), true) ? $option : '',
            'source' => in_array($source, self::sources(), true) ? $source : '',
            'user' => preg_match('/^[0-9]{1,18}$/', $user) ? (int) $user : 0,
            'from' => $from,
            'to' => $to,
            'page' => max(1, min(100000, (int) $get('page'))),
        ];
    }

    /**
     * Arguments of ALTOS_Change_Log::query(): dates are local days of the site, the table stores UTC.
     */
    public static function query_args(array $filters): array {
        $args = ['page' => $filters['page'], 'per_page' => self::PER_PAGE];
        if ($filters['option'] !== '') {
            $args['option_name'] = $filters['option'];
        }
        if ($filters['source'] !== '') {
            $args['source'] = $filters['source'];
        }
        if ($filters['user'] > 0) {
            $args['user_id'] = $filters['user'];
        }
        if ($filters['from'] !== '') {
            $args['since'] = self::to_utc($filters['from'] . ' 00:00:00');
        }
        if ($filters['to'] !== '') {
            $args['until'] = self::to_utc($filters['to'] . ' 23:59:59');
        }
        return $args;
    }

    private static function to_utc(string $local): string {
        return function_exists('get_gmt_from_date') ? (string) get_gmt_from_date($local, 'Y-m-d H:i:s') : $local;
    }

    // -- Rows -------------------------------------------------------------------------

    /**
     * View row of an entry: labels, time, author, difference and whether Undo is offered.
     *
     * @param array<int,int> $undone entry id => id of the entry that undid it
     */
    public function row(array $item, array $undone = []): array {
        $option = (string) ($item['option_name'] ?? '');
        $id = (int) ($item['id'] ?? 0);
        $old = self::visible($item['old_value'] ?? null);
        $new = self::visible($item['new_value'] ?? null);
        $diff = self::diff(!empty($item['old_exists']) ? $old : null, !empty($item['new_exists']) ? $new : null, in_array($option, self::RULE_STATE_OPTIONS, true));
        $time = strtotime((string) ($item['created_at'] ?? '') . ' UTC');
        $uid = (int) ($item['user_id'] ?? 0);
        $summary = class_exists('ALTOS_Change_Summary');
        return [
            'id' => $id,
            'option' => $option,
            'label' => self::option_label($option),
            'summary' => $summary ? ALTOS_Change_Summary::text($item) : self::option_label($option),
            'area' => $summary ? ALTOS_Change_Summary::area($item) : self::source_label((string) ($item['source'] ?? '')),
            'whenShort' => $time !== false && $summary ? ALTOS_Change_Summary::when($time, time(), true) : '',
            'note' => (string) ($item['note'] ?? ''),
            'action' => (string) ($item['action'] ?? ''),
            'source' => (string) ($item['source'] ?? ''),
            'sourceLabel' => self::source_label((string) ($item['source'] ?? '')),
            'user' => $uid > 0 ? self::user_name($uid) : '',
            'time' => $time !== false ? $time : 0,
            'when' => $time !== false ? self::format_time($time) : '',
            'undoOf' => (int) ($item['undo_of'] ?? 0),
            'undoneBy' => (int) ($undone[$id] ?? 0),
            'canUndo' => !empty($item['can_undo']) && self::undo_allowed($option),
            'diff' => $this->describe($diff),
            'diffMore' => max(0, count($diff) - self::MAX_DIFF),
        ];
    }

    /**
     * A stored value redacted again with the current secrets (ALTOS_Change_Log::encode()), so a secret that was set
     * after the entry was written is not shown either.
     *
     * @param mixed $value
     * @return mixed
     */
    public static function visible($value) {
        if (is_array($value) && !empty($value['_altos_truncated'])) {
            return $value;
        }
        $json = ALTOS_Change_Log::encode($value);
        return json_decode($json, true);
    }

    /**
     * Difference of two values: list of [path (segments), kind (added, removed, changed, list), before, after].
     * Lists of plain values are compared as sets (items added and removed). Null for a value that did not exist.
     *
     * @param mixed $old
     * @param mixed $new
     */
    public static function diff($old, $new, bool $rule_states = false, array $path = []): array {
        if ((is_array($old) && !empty($old['_altos_truncated'])) || (is_array($new) && !empty($new['_altos_truncated']))) {
            return [[$path, 'truncated', null, null]];
        }
        if (is_array($old) && is_array($new)) {
            if (self::is_plain_list($old) && self::is_plain_list($new) && ($old || $new)) {
                $added = array_values(array_diff(array_map('strval', $new), array_map('strval', $old)));
                $removed = array_values(array_diff(array_map('strval', $old), array_map('strval', $new)));
                return $added || $removed ? [[$path, 'list', $removed, $added]] : [];
            }
            $out = [];
            foreach (array_unique(array_merge(array_keys($old), array_keys($new)), SORT_REGULAR) as $key) {
                $sub = array_merge($path, [(string) $key]);
                if (!array_key_exists($key, $old)) {
                    $out = array_merge($out, self::diff(null, $new[$key], $rule_states, $sub));
                } elseif (!array_key_exists($key, $new)) {
                    $out = array_merge($out, self::diff($old[$key], null, $rule_states, $sub));
                } else {
                    $out = array_merge($out, self::diff($old[$key], $new[$key], $rule_states, $sub));
                }
            }
            return $out;
        }
        if ($old === null && is_array($new) && $new && !$rule_states) {
            return [[$path, 'added', null, $new]];
        }
        if ($new === null && is_array($old) && $old && !$rule_states) {
            return [[$path, 'removed', $old, null]];
        }
        if ($rule_states && (is_array($old) || is_array($new))) {
            return self::diff(is_array($old) ? $old : [], is_array($new) ? $new : [], true, $path);
        }
        if ($old === $new || (is_scalar($old) && is_scalar($new) && (string) $old === (string) $new && gettype($old) === gettype($new))) {
            return [];
        }
        $kind = $old === null ? 'added' : ($new === null ? 'removed' : 'changed');
        return [[$path, $kind, $old, $new]];
    }

    private static function is_plain_list(array $value): bool {
        if ($value !== array_values($value)) {
            return false;
        }
        foreach ($value as $item) {
            if (!is_scalar($item) && $item !== null) {
                return false;
            }
        }
        return true;
    }

    /**
     * Difference lines for the template: where (readable path), before and after as short text.
     *
     * @return array<int,array{where:string,kind:string,before:string,after:string}>
     */
    private function describe(array $diff): array {
        $out = [];
        foreach (array_slice($diff, 0, self::MAX_DIFF) as $line) {
            list($path, $kind, $before, $after) = $line;
            if ($kind === 'truncated') {
                $out[] = ['where' => '', 'kind' => $kind, 'before' => '', 'after' => __('The value is too large to show and cannot be undone.', 'altos')];
                continue;
            }
            if ($kind === 'list') {
                $out[] = [
                    'where' => $this->where($path),
                    'kind' => $kind,
                    'before' => implode(', ', array_map([$this, 'plugin_name'], (array) $before)),
                    'after' => implode(', ', array_map([$this, 'plugin_name'], (array) $after)),
                ];
                continue;
            }
            $out[] = [
                'where' => $this->where($path),
                'kind' => $kind,
                'before' => self::text($before, $kind === 'added'),
                'after' => self::text($after, $kind === 'removed'),
            ];
        }
        return $out;
    }

    private function where(array $path): string {
        if (!$path) {
            return __('Whole setting', 'altos');
        }
        return implode(' > ', array_map([$this, 'plugin_name'], $path));
    }

    /**
     * Short text of a value. A missing value reads "Default" (no rule stored), rule states use the UI labels.
     *
     * @param mixed $value
     */
    public static function text($value, bool $missing): string {
        if ($missing || $value === null) {
            return __('Default', 'altos');
        }
        $states = ['enabled' => __('Enable', 'altos'), 'disabled' => __('Block', 'altos'), 'defer' => __('Defer', 'altos')];
        if (is_string($value) && isset($states[$value])) {
            return $states[$value];
        }
        if (is_bool($value)) {
            return $value ? __('On', 'altos') : __('Off', 'altos');
        }
        $text = is_scalar($value) ? (string) $value : (string) wp_json_encode($value);
        if ($text === '') {
            return __('(empty)', 'altos');
        }
        if (function_exists('mb_strlen') && mb_strlen($text) > self::MAX_VALUE_CHARS) {
            return mb_substr($text, 0, self::MAX_VALUE_CHARS) . '...';
        }
        return strlen($text) > self::MAX_VALUE_CHARS ? substr($text, 0, self::MAX_VALUE_CHARS) . '...' : $text;
    }

    /** Plugin name for a plugin file, else the text itself. */
    public function plugin_name($value): string {
        $value = (string) $value;
        if (substr($value, -4) !== '.php') {
            return $value;
        }
        if ($this->names === null) {
            $this->names = [];
            if (!function_exists('get_plugins') && defined('ABSPATH') && is_readable(ABSPATH . 'wp-admin/includes/plugin.php')) {
                require_once ABSPATH . 'wp-admin/includes/plugin.php';
            }
            foreach (function_exists('get_plugins') ? (array) get_plugins() : [] as $file => $header) {
                $name = is_array($header) ? trim(wp_strip_all_tags((string) ($header['Name'] ?? ''))) : '';
                if ($name !== '') {
                    $this->names[(string) $file] = $name;
                }
            }
        }
        return $this->names[$value] ?? $value;
    }

    // -- Lookups ----------------------------------------------------------------------

    public static function installed(): bool {
        return class_exists('ALTOS_Change_Log') && (method_exists('ALTOS_Change_Log', 'has_table') ? ALTOS_Change_Log::has_table() : ALTOS_Change_Log::is_installed());
    }

    /** Does this site log the changes of the network rules (the main site of a multisite)? */
    private static function logs_network(): bool {
        return function_exists('is_multisite') && is_multisite() && (!function_exists('is_main_site') || is_main_site());
    }

    /** @return string[] Options the change log records (empty without the change log class). */
    private static function tracked(): array {
        if (!class_exists('ALTOS_Change_Log')) {
            return [];
        }
        // The network rules are logged on the main site of a multisite only: other sites do not offer them in the filter.
        return self::logs_network() ? ALTOS_Change_Log::TRACKED_OPTIONS : array_values(array_diff(ALTOS_Change_Log::TRACKED_OPTIONS, ALTOS_Change_Log::NETWORK_OPTIONS));
    }

    /** @return string[] Sources of the change log (empty without the change log class). */
    private static function sources(): array {
        if (!class_exists('ALTOS_Change_Log')) {
            return [];
        }
        return self::logs_network() ? ALTOS_Change_Log::SOURCES : array_values(array_diff(ALTOS_Change_Log::SOURCES, ['network']));
    }

    /**
     * Entries of this page that were undone: entry id => id of the undo entry.
     *
     * @param int[] $ids
     * @return array<int,int>
     */
    public static function undone_ids(array $ids): array {
        global $wpdb;
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids) {
            return [];
        }
        $table = ALTOS_Change_Log::table();
        $in = implode(', ', array_fill(0, count($ids), '%d'));
        $rows = $wpdb->get_results($wpdb->prepare("SELECT undo_of, MAX(id) AS id FROM $table WHERE source = %s AND undo_of IN ($in) GROUP BY undo_of", array_merge(['undo'], $ids)), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $out[(int) $row['undo_of']] = (int) $row['id'];
        }
        return $out;
    }

    /**
     * Users that appear in the log, for the user filter: id => display name.
     *
     * @return array<int,string>
     */
    public static function users(): array {
        global $wpdb;
        $table = ALTOS_Change_Log::table();
        $ids = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT user_id FROM $table WHERE user_id > %d ORDER BY user_id LIMIT 200", 0)); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $out = [];
        foreach (is_array($ids) ? $ids : [] as $uid) {
            $out[(int) $uid] = self::user_name((int) $uid);
        }
        return $out;
    }

    private static function user_name(int $uid): string {
        static $cache = [];
        if (!isset($cache[$uid])) {
            $user = function_exists('get_userdata') ? get_userdata($uid) : false;
            /* translators: %d: user id */
            $cache[$uid] = $user && isset($user->display_name) ? (string) $user->display_name : sprintf(__('User %d', 'altos'), $uid);
        }
        return $cache[$uid];
    }

    private static function format_time(int $time): string {
        $format = (function_exists('get_option') ? (string) get_option('date_format', 'Y-m-d') : 'Y-m-d') . ' ' . (function_exists('get_option') ? (string) get_option('time_format', 'H:i') : 'H:i');
        return function_exists('wp_date') ? (string) wp_date($format, $time) : gmdate('Y-m-d H:i', $time);
    }

    /** @return array<string,string> tracked option => label */
    public static function option_labels(): array {
        $out = [];
        foreach (self::tracked() as $option) {
            $out[$option] = self::option_label($option);
        }
        asort($out);
        return $out;
    }

    public static function option_label(string $option): string {
        $own = [
            'sapm_logic_fixes' => __('Logic fixes', 'altos'),
            'sapm_protected_plugins' => __('Protected plugins', 'altos'),
            'altos_ui_features' => __('Admin features', 'altos'),
            'altos_dismissed_suggestions' => __('Dismissed suggestions', 'altos'),
        ];
        if (isset($own[$option])) {
            return $own[$option];
        }
        return class_exists('ALTOS_Page_Overview') ? ALTOS_Page_Overview::option_label($option) : $option;
    }

    /** @return array<string,string> source => label */
    public static function source_labels(): array {
        $out = [];
        foreach (self::sources() as $source) {
            $out[$source] = self::source_label($source);
        }
        return $out;
    }

    public static function source_label(string $source): string {
        return class_exists('ALTOS_Page_Overview') ? ALTOS_Page_Overview::source_label($source) : $source;
    }

    // -- Undo -------------------------------------------------------------------------

    /**
     * Undo one entry: POST id. Refused (409) when the setting changed after the entry; the response names the newest
     * change of the setting ("newer"), which the page offers to undo first.
     *
     * @return array|WP_Error
     */
    public function undo() {
        if (!current_user_can('manage_options') || !current_user_can($this->capability())) {
            return new WP_Error('forbidden', __('You are not allowed to undo changes.', 'altos'), ['status' => 403]);
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce is checked by the AJAX dispatcher.
        $raw = isset($_POST['id']) ? wp_unslash($_POST['id']) : '';
        if (!is_scalar($raw) || !preg_match('/^[0-9]{1,18}$/', (string) $raw) || (int) $raw <= 0) {
            return new WP_Error('bad_request', __('The request is not valid. Reload the page and try again.', 'altos'), ['status' => 400]);
        }
        return self::undo_entry((int) $raw);
    }

    /**
     * May a change of this option be undone here? Options the app may save, except the MU loader consent: an undo
     * would change the option but not install or remove the loader file.
     */
    public static function undo_allowed(string $option): bool {
        return !in_array($option, self::UNDO_EXCLUDED, true) && ALTOS_UI_Store::option_allowed($option);
    }

    /**
     * @return array|WP_Error
     */
    public static function undo_entry(int $id) {
        if (!self::installed()) {
            return new WP_Error('not_installed', __('The change log is not available yet.', 'altos'), ['status' => 409]);
        }
        $entry = ALTOS_Change_Log::get_entry($id);
        if ($entry === null) {
            return new WP_Error('not_found', __('This change is no longer in the change log.', 'altos'), ['status' => 404]);
        }
        $option = (string) $entry['option_name'];
        if (empty($entry['can_undo']) || !self::undo_allowed($option)) {
            return new WP_Error('cannot_undo', __('This change cannot be undone.', 'altos'), ['status' => 422]);
        }
        // Network rules (logged on the main site): a network option, undone by a network administrator only.
        $network = ALTOS_Change_Log::is_network_option($option);
        if ($network && (!function_exists('is_multisite') || !is_multisite() || !current_user_can('manage_network_plugins'))) {
            return new WP_Error('forbidden', __('Only a network administrator can undo a change of the network rules.', 'altos'), ['status' => 403]);
        }

        // ALTOS_Change_Log::undo() reads and writes the setting itself, so it needs the save lock.
        $undo = static function () use ($option, $id, $network) {
            return ALTOS_UI_Store::with_locks([$option], static function () use ($id) {
                return ALTOS_Change_Log::undo($id);
            }, $network);
        };
        $newer = self::newest_after($option, $id);
        // A preview or apply of the AI abilities must go through ALTOS_UI_Store: the two branches below write
        // with ALTOS_Change_Log::undo() directly, so they are left to the Change log page.
        if (($newer !== null || !$entry['old_exists']) && ALTOS_UI_Store::in_run()) {
            return new WP_Error('undo_in_admin', __('Undo this change on the Change log page in the ALTOS admin.', 'altos'), ['status' => 409]);
        }
        if ($newer !== null) {
            $already = (int) $newer['undo_of'] === $id && $newer['source'] === 'undo';
            // Changed again since: revert only the keys this entry changed (later changes of other keys stay).
            // A key it changed that changed again is a conflict: undo the newer change first.
            $done = $already ? null : $undo();
            if ($done === true) {
                return ['id' => $id, 'option' => $option, 'changed' => true, 'message' => __('Change undone. Later changes of other rules were kept.', 'altos')];
            }
            if (is_wp_error($done) && $done->get_error_code() !== 'altos_undo_conflict') {
                return $done;
            }
            return new WP_Error(
                'newer',
                $already
                    ? __('This change was already undone.', 'altos')
                    : __('This setting was changed again after this change. Undo the newer change first.', 'altos'),
                [
                    'status' => 409,
                    'newer' => $already ? null : [
                        'id' => (int) $newer['id'],
                        'label' => self::option_label($option),
                        'when' => self::format_time((int) strtotime((string) $newer['created_at'] . ' UTC')),
                    ],
                ]
            );
        }

        // The stored value must still be the value the entry wrote (when it can be compared).
        $missing = new stdClass();
        $current = $network ? get_site_option($option, $missing) : get_option($option, $missing);
        $exists = $current !== $missing;
        if ($exists !== (bool) $entry['new_exists']) {
            return self::changed_error();
        }
        $comparable = !$entry['new_exists'] || !self::is_masked($entry['new_value']);
        if ($exists && $comparable && ALTOS_UI_Store::version(self::sorted(self::visible($current))) !== ALTOS_UI_Store::version(self::sorted($entry['new_value']))) {
            return self::changed_error();
        }

        $note = 'Undo of #' . $id;
        if (!$entry['old_exists']) {
            // The setting did not exist before: remove it again (ALTOS_Change_Log::undo() logs it as undo).
            $done = $undo();
            if (is_wp_error($done)) {
                return $done;
            }
            return ['id' => $id, 'option' => $option, 'changed' => true, 'message' => __('Change undone.', 'altos')];
        }

        $target = $entry['old_value'];
        $base = $exists && is_array($current) ? $current : [];
        if (is_array($target)) {
            $ops = [];
            foreach ($target as $key => $value) {
                $ops[] = ['path' => [$key], 'value' => $value];
            }
            foreach (array_keys($base) as $key) {
                if (!array_key_exists($key, $target)) {
                    $ops[] = ['path' => [$key], 'delete' => true];
                }
            }
            $changes = $ops;
            $args = ['max_depth' => 1];
        } else {
            $changes = ['value' => $target];
            $args = ['scalar' => true, 'default' => null];
        }
        if (!$changes) {
            // Old and current value are both empty arrays: nothing to write.
            return ['id' => $id, 'option' => $option, 'changed' => false, 'message' => __('The setting already has this value.', 'altos')];
        }
        $args += ['note' => $note, 'source' => 'undo', 'undo_of' => $id, 'network' => $network];

        $result = ALTOS_UI_Store::apply(
            $option,
            $changes,
            ALTOS_UI_Store::version($exists ? $current : ($args['default'] ?? [])),
            static function ($merged) use ($target) {
                // The operations may leave the keys in another order: compare the content, store the old value as it was.
                return ALTOS_UI_Store::version(self::sorted($merged)) === ALTOS_UI_Store::version(self::sorted($target))
                    ? $target
                    : new WP_Error('invalid', __('This change cannot be undone.', 'altos'), ['status' => 422]);
            },
            $args
        );
        if (is_wp_error($result)) {
            return $result;
        }
        return [
            'id' => $id,
            'option' => $option,
            'changed' => (bool) $result['changed'],
            'message' => __('Change undone.', 'altos'),
        ];
    }

    /**
     * @param mixed $value
     * @return mixed The value with the keys of every array sorted.
     */
    private static function sorted($value) {
        if (!is_array($value)) {
            return $value;
        }
        ksort($value);
        return array_map([__CLASS__, 'sorted'], $value);
    }

    /** Newest entry of an option after the given entry, null when there is none. */
    private static function newest_after(string $option, int $id): ?array {
        global $wpdb;
        $table = ALTOS_Change_Log::table();
        $row = $wpdb->get_row($wpdb->prepare("SELECT id, created_at, source, undo_of FROM $table WHERE option_name = %s AND id > %d ORDER BY id DESC LIMIT 1", $option, $id), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        return is_array($row) ? $row : null;
    }

    /** @param mixed $value Decoded stored value: truncated or with a redacted part, it cannot be compared. */
    private static function is_masked($value): bool {
        if (is_array($value) && !empty($value['_altos_truncated'])) {
            return true;
        }
        $found = $value === '[redacted]';
        if (is_array($value)) {
            array_walk_recursive($value, static function ($item) use (&$found) {
                if ($item === '[redacted]') {
                    $found = true;
                }
            });
        }
        return $found;
    }

    private static function changed_error(): WP_Error {
        return new WP_Error(
            'conflict',
            __('This setting was changed outside the change log after this change, so it cannot be undone safely. Reload the page.', 'altos'),
            ['status' => 409]
        );
    }
}

ALTOS_UI_Page::register(new ALTOS_Page_Change_Log());
