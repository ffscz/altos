<?php
/**
 * ALTOS page: Rules > Conditions. Conditional rules (sapm_conditional_rules): do not load a plugin on admin
 * screens or frontend pages for a device, a login state, a role or specific administrators.
 *
 * Evaluated by SAPM_Core::get_conditionally_disabled() ("Do not load") and SAPM_Core::get_conditionally_deferred()
 * ("Defer", stored as then = defer, admin screens only, needs the admin fixes; L-core8 makes deferred plugins catch
 * up on the plugins_loaded callbacks they missed). The measured effect of Defer comes from
 * SAPM_Perf_Store::get_defer_effect().
 * Saved through ALTOS_UI_Store (version lock) and cleaned by SAPM_Core::sanitize_conditional_rules(), the
 * sanitizer of the legacy sapm_save_conditional_rules handler.
 *
 * @package ALTOS
 */

if (!defined('ABSPATH')) {
    exit;
}

class ALTOS_Page_Conditions extends ALTOS_UI_Page {

    public const OPTION = 'sapm_conditional_rules';
    public const SAVE_ACTION = 'altos_conditions_save';

    /** Days of the match counter window (N16). */
    public const MATCH_DAYS = 7;

    public function id(): string {
        return 'conditions';
    }

    public function view(): string {
        return 'rules';
    }

    public function sections(): array {
        return ['conditions' => __('Conditions', 'altos')];
    }

    public function title(): string {
        return __('Conditions', 'altos');
    }

    /** Top bar (design 05): New condition opens an empty form (view-conditions.js). */
    public function topbar_actions(string $section, array $data): array {
        return [[
            'label' => __('New condition', 'altos'),
            'variant' => 'primary',
            'icon' => 'top-plus',
            'attrs' => ['id' => 'altos-cond-new', 'aria-controls' => 'altos-cond-form'],
        ]];
    }

    public function data(string $section = ''): array {
        $stored = get_option(self::OPTION, []);
        $plugins = $this->plugin_options(is_array($stored) ? $stored : []);
        return [
            'deferAvailable' => $this->defer_available(),
            'rules' => $this->rows(is_array($stored) ? $stored : [], $plugins),
            'plugins' => array_values($plugins),
            'scopes' => self::scope_labels(),
            'devices' => [
                'any' => __('Any device', 'altos'),
                'mobile' => __('Mobile', 'altos'),
                'desktop' => __('Desktop', 'altos'),
            ],
            'roles' => self::role_labels(),
            'admins' => $this->admin_options(is_array($stored) ? $stored : []),
            'matchDays' => self::MATCH_DAYS,
            'saveAction' => self::SAVE_ACTION,
            'text' => self::sentence_texts(),
            'versions' => [
                self::OPTION => ALTOS_UI_Store::version_of(self::OPTION, []),
            ],
        ];
    }

    public function ajax_actions(): array {
        return [self::SAVE_ACTION => [$this, 'save']];
    }

    /**
     * Save changes of the rule list: path operations on the list ([key] = whole rule, [key, "enabled"] = switch,
     * delete). The merged list is validated and cleaned by sanitize_rules().
     *
     * @return array|WP_Error
     */
    public function save() {
        $result = ALTOS_UI_Store::save_request(self::OPTION, [$this, 'sanitize_rules'], [
            'default' => [],
            'max_depth' => 2,
            'autoload' => true,
            'note' => 'Conditions',
        ]);
        if (!is_array($result)) {
            return $result;
        }
        $plugins = $this->plugin_options($result['value']);
        $rows = $this->rows($result['value'], $plugins);
        ob_start();
        $this->render_list($rows, self::role_labels());
        $result['html'] = (string) ob_get_clean();
        $result['rules'] = $rows;
        $result['message'] = __('Conditions saved.', 'altos');
        return $result;
    }

    /**
     * Clean the merged rule list with the legacy sanitizer and reject input that the sanitizer would silently
     * change (an unknown scope would widen a rule to every request, a removed role would match everyone).
     *
     * @param mixed $merged Stored list with the changes applied.
     * @return array|WP_Error
     */
    public function sanitize_rules($merged, $current = []) {
        self::require_core();
        if (!is_array($merged)) {
            return self::invalid(__('The conditions could not be read. Reload the page and try again.', 'altos'));
        }
        $input = [];
        foreach ($merged as $rule) {
            if (!is_array($rule)) {
                return self::invalid(__('The conditions could not be read. Reload the page and try again.', 'altos'));
            }
            $input[] = $rule;
        }

        $clean = SAPM_Core::sanitize_conditional_rules($input);
        if (count($clean) !== count($input)) {
            return self::invalid(__('Choose a plugin for every condition.', 'altos'));
        }

        $self = self::self_plugin();
        foreach ($clean as $i => $rule) {
            $raw = $input[$i];
            if ((string) ($raw['plugin'] ?? '') !== $rule['plugin'] || substr($rule['plugin'], -4) !== '.php') {
                return self::invalid(__('Choose a plugin from the list.', 'altos'));
            }
            if ($rule['plugin'] === $self) {
                return self::invalid(__('ALTOS itself always loads and cannot have a condition.', 'altos'));
            }
            foreach (['scope', 'device', 'role'] as $field) {
                if (array_key_exists($field, $raw) && (!is_string($raw[$field]) || $raw[$field] !== $rule[$field])) {
                    return self::invalid(sprintf(
                        /* translators: %s: plugin file */
                        __('A condition for %s has a value that is not available on this site (for example a removed role). Edit or delete it.', 'altos'),
                        $rule['plugin']
                    ));
                }
            }
            $users = $raw['users'] ?? [];
            if (!is_array($users)) {
                return self::invalid(__('The conditions could not be read. Reload the page and try again.', 'altos'));
            }
            $users = array_values(array_unique(array_filter(array_map(static function ($user) {
                return strtolower(is_scalar($user) ? trim((string) $user) : '');
            }, $users), 'strlen')));
            if ($users !== $rule['users']) {
                return self::invalid(__('Specific accounts can only be chosen for the Administrator role.', 'altos'));
            }
            if (array_key_exists('enabled', $raw) && !in_array($raw['enabled'], [true, false, 0, 1, '0', '1'], true)) {
                return self::invalid(__('The conditions could not be read. Reload the page and try again.', 'altos'));
            }
            if (array_key_exists('then', $raw) && !in_array($raw['then'], ['block', 'defer'], true)) {
                return self::invalid(__('The conditions could not be read. Reload the page and try again.', 'altos'));
            }
            if (($raw['then'] ?? '') === 'defer' && SAPM_Core::conditional_rule_then($rule) !== 'defer') {
                return self::invalid(__('Defer works on admin screens only. Choose Admin screens under Where.', 'altos'));
            }
        }

        // A protected plugin always loads: refuse a condition for a protected plugin that had none before
        // (a condition stored earlier is ignored by the loader and can still be paused or deleted).
        $had = [];
        foreach (is_array($current) ? $current : [] as $rule) {
            if (is_array($rule) && isset($rule['plugin']) && is_string($rule['plugin'])) {
                $had[$rule['plugin']] = true;
            }
        }
        $new = [];
        foreach ($clean as $rule) {
            if (!isset($had[$rule['plugin']])) {
                $new[] = $rule['plugin'];
            }
        }
        if ($new && method_exists('SAPM_Database', 'protected_block_error') && ($protected = SAPM_Database::protected_block_error($new))) {
            return $protected;
        }
        return self::with_dates($clean, $input, is_array($current) ? $current : []);
    }

    /**
     * Add the dates of the metadata line to the cleaned rules (the core sanitizer and the loader ignore them):
     * created (when the rule was made) and paused_at (when it was switched off), Unix timestamps.
     * A sent value > 0 is kept, 0 means unknown (a rule from before these dates) and drops the key, a missing
     * value is now, except created of a rule that is already stored without one.
     *
     * @param array $clean   Rules from SAPM_Core::sanitize_conditional_rules().
     * @param array $input   The same rules as sent (same order).
     * @param array $current Stored rules.
     * @return array|WP_Error
     */
    private static function with_dates(array $clean, array $input, array $current) {
        $now = time();
        $known = [];
        foreach ($current as $rule) {
            if (is_array($rule)) {
                $known[SAPM_Core::condition_rule_id($rule)] = true;
            }
        }
        foreach ($clean as $i => $rule) {
            $raw = $input[$i];
            foreach (['created', 'paused_at'] as $field) {
                if (array_key_exists($field, $raw) && (!is_int($raw[$field]) || $raw[$field] < 0)) {
                    return self::invalid(__('The conditions could not be read. Reload the page and try again.', 'altos'));
                }
            }
            if (isset($raw['created']) && $raw['created'] > 0) {
                $rule['created'] = min($raw['created'], $now);
            } elseif (!array_key_exists('created', $raw) && !isset($known[SAPM_Core::condition_rule_id($rule)])) {
                $rule['created'] = $now;
            }
            if (!$rule['enabled']) {
                if (isset($raw['paused_at']) && $raw['paused_at'] > 0) {
                    $rule['paused_at'] = min($raw['paused_at'], $now);
                } elseif (!array_key_exists('paused_at', $raw)) {
                    $rule['paused_at'] = $now;
                }
            }
            $clean[$i] = $rule;
        }
        return $clean;
    }

    /**
     * Print the rule list (header with counts, rows or the empty state). Also sent back after every save.
     *
     * @param array                $rows  Rows from rows().
     * @param array<string,string> $roles Role labels.
     */
    public function render_list(array $rows, array $roles): void {
        $active = 0;
        foreach ($rows as $row) {
            $active += $row['enabled'] ? 1 : 0;
        }
        $paused = count($rows) - $active;
        $window = sprintf(
            /* translators: %d: number of days */
            __('Matches count sampled requests of the last %d days, so the real number is higher. An edited condition starts again from zero.', 'altos'),
            self::MATCH_DAYS
        );
        echo '<div class="altos-cond-listhead"><h2 class="altos-title" id="altos-cond-list-title" tabindex="-1">' . esc_html__('Your conditions', 'altos') . '</h2>';
        if ($rows) {
            echo '<span class="altos-cond-count" title="' . esc_attr($window) . '">' . esc_html(sprintf(
                /* translators: 1: number of active conditions, 2: number of paused conditions */
                __('%1$d active, %2$d paused', 'altos'),
                $active,
                $paused
            )) . '</span>';
        }
        echo '</div>';

        if (!$rows) {
            echo '<div class="altos-cond-empty">';
            ALTOS_UI_Components::empty_state(
                __('No conditions yet', 'altos'),
                __('Create one with the form. Your screen and page type rules apply as they are.', 'altos')
            );
            echo '</div>';
            return;
        }

        echo '<ul class="altos-cond-list" aria-labelledby="altos-cond-list-title">';
        foreach ($rows as $n => $row) {
            $this->render_row($row, $n + 1, $roles);
        }
        echo '</ul>';
    }

    /**
     * Where a rule applies, as the chip of the sentence (stored scope => label).
     *
     * @return array<string,string>
     */
    public static function place_labels(): array {
        return [
            'both' => __('Admin and frontend: everywhere', 'altos'),
            'admin' => __('Admin: all screens', 'altos'),
            'frontend' => __('Frontend: all page types', 'altos'),
        ];
    }

    /**
     * Short date of the metadata line ("3 Nov").
     */
    private static function short_date(int $time): string {
        /* translators: short date without the year, PHP date format (https://www.php.net/manual/datetime.format.php) */
        $format = _x('j M', 'short date format', 'altos');
        return function_exists('wp_date') ? (string) wp_date($format, $time) : gmdate($format, $time);
    }

    /**
     * One rule as a readable sentence with its switch and actions.
     */
    private function render_row(array $row, int $number, array $roles): void {
        $key = (int) $row['key'];
        $id = 'altos-cond-' . $key;
        $name = (string) $row['name'];
        $places = self::place_labels();
        $conditions = self::condition_labels($row, $roles);
        $defer = $row['then'] === 'defer';

        echo '<li class="altos-cond-row" data-altos-cond="' . esc_attr((string) $key) . '"' . ($row['enabled'] ? '' : ' data-paused') . '>';
        printf(
            '<input type="checkbox" role="switch" class="altos-switch" id="%1$s-on" data-altos-cond-toggle="%2$s" aria-label="%3$s"%4$s>',
            esc_attr($id),
            esc_attr((string) $key),
            /* translators: 1: condition number, 2: plugin name */
            esc_attr(sprintf(__('Condition %1$d for %2$s is active', 'altos'), $number, $name)),
            $row['enabled'] ? ' checked' : ''
        );

        echo '<div class="altos-cond-body"><p class="altos-cond-sentence" id="' . esc_attr($id . '-text') . '">';
        echo '<span class="altos-cond-then" data-then="' . ($defer ? 'defer' : 'block') . '"><span class="altos-cond-dot" aria-hidden="true"></span>' . esc_html($defer ? __('Defer', 'altos') : __('Block', 'altos')) . '</span> ';
        echo '<strong>' . esc_html($name) . '</strong> ';
        echo '<span class="altos-cond-muted">' . esc_html__('on', 'altos') . '</span> ';
        echo '<span class="altos-cond-chip">' . esc_html($places[$row['scope']] ?? $row['scope']) . '</span> ';
        if (!$conditions) {
            echo '<span class="altos-cond-muted">' . esc_html__('for every request', 'altos') . '</span>';
        } else {
            echo '<span class="altos-cond-muted">' . esc_html__('when', 'altos') . '</span> ';
            foreach ($conditions as $i => $label) {
                if ($i > 0) {
                    echo ' <span class="altos-cond-muted">' . esc_html__('and', 'altos') . '</span> ';
                }
                echo '<span class="altos-cond-chip altos-cond-chip--when">' . esc_html($label) . '</span>';
            }
        }
        echo '</p>';

        // Metadata line: matches or paused, created, measured effect of Defer.
        $meta = [];
        if (!$row['enabled']) {
            $meta[] = $row['pausedAt'] > 0
                /* translators: %s: date */
                ? sprintf(__('Paused since %s', 'altos'), self::short_date($row['pausedAt']))
                : __('Paused', 'altos');
        } elseif ($row['matches'] !== null) {
            $meta[] = $row['matches'] > 0
                /* translators: 1: number of matches, 2: number of days */
                ? sprintf(_n('Matched %1$s sampled request in the last %2$d days', 'Matched %1$s sampled requests in the last %2$d days', $row['matches'], 'altos'), self::num($row['matches']), self::MATCH_DAYS)
                /* translators: %d: number of days */
                : sprintf(__('Not matched in sampled requests of the last %d days', 'altos'), self::MATCH_DAYS);
        }
        if ($row['created'] > 0) {
            /* translators: %s: date */
            $meta[] = sprintf(__('created %s', 'altos'), self::short_date($row['created']));
        }
        if ($defer && $row['effect'] !== null) {
            $meta[] = self::effect_text($row['effect']);
        }
        if ($meta) {
            echo '<p class="altos-cond-meta">' . esc_html(implode(', ', $meta)) . '</p>';
        }

        $warn = [];
        if ($row['inactive']) {
            $warn[] = __('The plugin is not active, so this condition changes nothing right now.', 'altos');
        }
        if ($row['missingRole']) {
            $warn[] = __('This role no longer exists on the site, so the condition never matches. Edit or delete it.', 'altos');
        }
        if ($defer && !$this->defer_available()) {
            $warn[] = __('Defer needs the admin fixes, so the plugin loads normally until they are on.', 'altos');
        } elseif ($defer && !$row['deferOk']) {
            $warn[] = __('Other plugins depend on this plugin, so Defer is ignored and it loads normally.', 'altos');
        }
        if ($warn) {
            echo '<p class="altos-cond-meta" data-tone="warn">' . esc_html(implode(' ', $warn)) . '</p>';
        }
        echo '</div>';

        $menu = $id . '-menu';
        echo '<div class="altos-cond-actions">';
        printf(
            '<button type="button" class="altos-cond-edit" data-altos-cond-edit="%1$s" aria-describedby="%2$s">%3$s</button>',
            esc_attr((string) $key),
            esc_attr($id . '-text'),
            esc_html__('Edit', 'altos')
        );
        echo '<div class="altos-anchor">';
        printf(
            '<button type="button" class="altos-cond-more" data-altos-cond-more aria-haspopup="menu" aria-expanded="false" aria-controls="%1$s" aria-label="%2$s"><svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="currentColor"><circle cx="5" cy="12" r="1.6"></circle><circle cx="12" cy="12" r="1.6"></circle><circle cx="19" cy="12" r="1.6"></circle></svg></button>',
            esc_attr($menu),
            /* translators: %d: condition number */
            esc_attr(sprintf(__('More actions for condition %d', 'altos'), $number))
        );
        echo '<div class="altos-pop altos-cond-menu" id="' . esc_attr($menu) . '" role="menu" hidden>';
        echo '<button type="button" role="menuitem" data-altos-cond-duplicate="' . esc_attr((string) $key) . '">' . ALTOS_UI_Icons::icon('copy') . '<span>' . esc_html__('Duplicate', 'altos') . '</span></button>'; // phpcs:ignore WordPress.Security.EscapeOutput -- static icon
        echo '<button type="button" role="menuitem" data-altos-cond-delete="' . esc_attr((string) $key) . '">' . ALTOS_UI_Icons::icon('trash') . '<span>' . esc_html__('Delete', 'altos') . '</span></button>'; // phpcs:ignore WordPress.Security.EscapeOutput -- static icon
        echo '</div></div></div>';
        echo '</li>';
    }

    /**
     * Human labels of the conditions of a rule (device, login state or role, accounts), empty = every request.
     *
     * @return string[]
     */
    public static function condition_labels(array $rule, array $roles): array {
        $out = [];
        if ($rule['device'] === 'mobile') {
            $out[] = __('device is mobile', 'altos');
        } elseif ($rule['device'] === 'desktop') {
            $out[] = __('device is desktop', 'altos');
        }
        $role = (string) $rule['role'];
        if ($role === 'guest') {
            $out[] = __('visitor is logged out', 'altos');
        } elseif ($role === 'logged_in') {
            $out[] = __('visitor is logged in', 'altos');
        } elseif ($role !== 'any') {
            /* translators: %s: role name */
            $out[] = sprintf(__('role is %s', 'altos'), $roles[$role] ?? $role);
            if (!empty($rule['users'])) {
                /* translators: %s: comma separated user logins */
                $out[] = sprintf(__('user is %s', 'altos'), implode(', ', array_map('strval', (array) $rule['users'])));
            }
        }
        return $out;
    }

    /**
     * View rows of the stored list: key (index in the stored list, used by the save paths) plus display data.
     *
     * @param array $stored  Stored option value.
     * @param array $plugins Plugin options from plugin_options().
     */
    private function rows(array $stored, array $plugins): array {
        $roles = self::role_labels();
        $effects = self::defer_effects($stored);
        $counts = $this->match_counts();
        $rows = [];
        foreach ($stored as $key => $rule) {
            if (!is_array($rule) || !is_int($key)) {
                continue;
            }
            $plugin = (string) ($rule['plugin'] ?? '');
            $role = (string) ($rule['role'] ?? 'any');
            $rows[] = [
                'key' => $key,
                'plugin' => $plugin,
                'name' => isset($plugins[$plugin]) ? $plugins[$plugin]['name'] : $plugin,
                'inactive' => !isset($plugins[$plugin]) || !$plugins[$plugin]['active'],
                'scope' => (string) ($rule['scope'] ?? 'both'),
                'device' => (string) ($rule['device'] ?? 'any'),
                'role' => $role,
                'missingRole' => !isset($roles[$role]),
                'users' => array_values(array_map('strval', (array) ($rule['users'] ?? []))),
                'enabled' => !empty($rule['enabled']),
                'then' => SAPM_Core::conditional_rule_then($rule),
                'deferOk' => isset($plugins[$plugin]) ? $plugins[$plugin]['deferOk'] : false,
                'effect' => $effects[$plugin] ?? null,
                'matches' => $counts === null ? null : (int) ($counts[self::rule_id($rule)] ?? 0),
                'created' => isset($rule['created']) && is_int($rule['created']) && $rule['created'] > 0 ? $rule['created'] : 0,
                'pausedAt' => empty($rule['enabled']) && isset($rule['paused_at']) && is_int($rule['paused_at']) && $rule['paused_at'] > 0 ? $rule['paused_at'] : 0,
            ];
        }
        return $rows;
    }

    /**
     * Match counts of the last MATCH_DAYS days (rule id => sampled requests with a match), null when the daily
     * aggregate is not installed. Written only by sampled requests (SAPM_Perf_Store::record_condition_matches()).
     *
     * @return array<string,int>|null
     */
    protected function match_counts(): ?array {
        if (!class_exists('SAPM_Perf_Store') || !method_exists('SAPM_Perf_Store', 'get_condition_matches')
            || get_option(SAPM_Perf_Store::SCHEMA_OPTION) !== SAPM_Perf_Store::SCHEMA_VERSION) {
            return null;
        }
        return SAPM_Perf_Store::get_condition_matches(self::MATCH_DAYS);
    }

    /** Id of a stored rule for the match counter (SAPM_Core::condition_rule_id()). */
    public static function rule_id(array $rule): string {
        self::require_core();
        return SAPM_Core::condition_rule_id($rule);
    }

    private static function num(int $value): string {
        return function_exists('number_format_i18n') ? (string) number_format_i18n($value) : (string) $value;
    }

    /**
     * Plugins a condition can name: active plugins except ALTOS, plus plugins already used by a rule (marked
     * inactive when they are not active), sorted by name. file => [file, name, active].
     *
     * @param array $stored Stored rules.
     * @return array<string,array{file:string,name:string,active:bool,deferOk:bool}>
     */
    private function plugin_options(array $stored): array {
        $all = $this->installed_plugins();
        $self = self::self_plugin();
        $out = [];
        foreach ($this->active_plugins() as $file) {
            $file = (string) $file;
            if ($file === '' || $file === $self) {
                continue;
            }
            $out[$file] = ['file' => $file, 'name' => (string) ($all[$file]['Name'] ?? $file), 'active' => true, 'deferOk' => $this->can_defer($file)];
        }
        foreach ($stored as $rule) {
            $file = is_array($rule) ? (string) ($rule['plugin'] ?? '') : '';
            if ($file !== '' && !isset($out[$file])) {
                $out[$file] = ['file' => $file, 'name' => (string) ($all[$file]['Name'] ?? $file), 'active' => false, 'deferOk' => $this->can_defer($file)];
            }
        }
        uasort($out, static function ($a, $b) {
            return strnatcasecmp($a['name'], $b['name']);
        });
        return $out;
    }

    /**
     * Active plugins as stored (without the ALTOS filter of active_plugins), with the network-activated ones.
     *
     * @return string[]
     */
    protected function active_plugins(): array {
        if (class_exists('SAPM_Core', false)) {
            $core = SAPM_Core::init();
            return array_values(array_unique(array_merge($core->get_active_plugins_raw(), array_map('strval', array_keys($core->get_sitewide_plugins_raw())))));
        }
        $active = get_option('active_plugins', []);
        return is_array($active) ? array_values($active) : [];
    }

    /**
     * Installed plugins with their headers (get_plugins()).
     */
    protected function installed_plugins(): array {
        if (!function_exists('get_plugins') && is_readable(ABSPATH . 'wp-admin/includes/plugin.php')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        return function_exists('get_plugins') ? (array) get_plugins() : [];
    }

    /**
     * Administrators that a rule can name (login => "Name (login)"), plus accounts already used by a rule.
     *
     * @param array $stored Stored rules.
     * @return array<string,string>
     */
    protected function admin_options(array $stored): array {
        $out = [];
        if (function_exists('get_users')) {
            foreach (get_users(['role' => 'administrator', 'fields' => ['user_login', 'display_name'], 'orderby' => 'display_name', 'number' => 200]) as $admin) {
                $login = strtolower((string) $admin->user_login);
                $out[$login] = (string) $admin->display_name . ' (' . (string) $admin->user_login . ')';
            }
        }
        foreach ($stored as $rule) {
            foreach (is_array($rule) ? (array) ($rule['users'] ?? []) : [] as $login) {
                $login = strtolower((string) $login);
                if ($login !== '' && !isset($out[$login])) {
                    $out[$login] = $login;
                }
            }
        }
        return $out;
    }

    /**
     * Defer conditions take effect only with the admin fixes on (before them a deferred plugin never loaded).
     */
    protected function defer_available(): bool {
        self::require_core();
        return SAPM_Core::init()->admin_fixes_enabled();
    }

    /**
     * Whether the core would really defer the plugin (not a plugin others depend on).
     */
    protected function can_defer(string $file): bool {
        self::require_core();
        return SAPM_Core::init()->can_defer($file);
    }

    /**
     * Measured effect of Defer for the plugins of Defer conditions (SAPM_Perf_Store::get_defer_effect()).
     *
     * @param array $stored Stored rules.
     * @return array<string,array>
     */
    private static function defer_effects(array $stored): array {
        $files = [];
        foreach ($stored as $rule) {
            if (is_array($rule) && SAPM_Core::conditional_rule_then($rule) === 'defer' && !empty($rule['plugin'])) {
                $files[] = (string) $rule['plugin'];
            }
        }
        if (!$files || !class_exists('SAPM_Perf_Store') || !method_exists('SAPM_Perf_Store', 'get_defer_effect')) {
            return [];
        }
        return SAPM_Perf_Store::get_defer_effect(array_values(array_unique($files)));
    }

    /**
     * One sentence about the measured effect of Defer for a plugin.
     *
     * @param array $effect Row of SAPM_Perf_Store::get_defer_effect().
     */
    public static function effect_text(array $effect): string {
        $late = number_format((float) $effect['deferred_ms'], 1);
        $n = (int) $effect['deferred_n'];
        if ($effect['plain_ms'] === null) {
            return sprintf(
                /* translators: 1: milliseconds, 2: number of sampled requests */
                _n('Measured: loads late in %1$s ms (%2$d sampled request). No samples of a normal load to compare yet.', 'Measured: loads late in %1$s ms (%2$d sampled requests). No samples of a normal load to compare yet.', $n, 'altos'),
                $late,
                $n
            );
        }
        return sprintf(
            /* translators: 1: milliseconds of the late load, 2: milliseconds of a normal load, 3: signed difference in milliseconds, 4: number of sampled requests */
            _n('Measured: loads late in %1$s ms instead of %2$s ms during startup, net change %3$s ms (%4$d sampled request).', 'Measured: loads late in %1$s ms instead of %2$s ms during startup, net change %3$s ms (%4$d sampled requests).', $n, 'altos'),
            $late,
            number_format((float) $effect['plain_ms'], 1),
            ((float) $effect['net_ms'] > 0 ? '+' : '') . number_format((float) $effect['net_ms'], 1),
            $n
        );
    }

    /**
     * Where a rule applies (stored scope => label).
     *
     * @return array<string,string>
     */
    public static function scope_labels(): array {
        return [
            'both' => __('Admin and frontend', 'altos'),
            'admin' => __('Admin screens', 'altos'),
            'frontend' => __('Frontend pages', 'altos'),
        ];
    }

    /**
     * Values of the login state / role condition (stored role => label), like the legacy settings.
     *
     * @return array<string,string>
     */
    public static function role_labels(): array {
        $out = [
            'any' => __('Everyone', 'altos'),
            'guest' => __('Logged out visitors', 'altos'),
            'logged_in' => __('Logged in users', 'altos'),
        ];
        if (function_exists('wp_roles')) {
            foreach ((array) wp_roles()->get_names() as $slug => $name) {
                $out[sanitize_key((string) $slug)] = function_exists('translate_user_role') ? translate_user_role($name) : (string) $name;
            }
        }
        return $out;
    }

    /**
     * Fragments of the "Reads as" sentence for the page script (%1$s plugin, %2$s where, %3$s conditions).
     *
     * @return array<string,string>
     */
    private static function sentence_texts(): array {
        return [
            /* translators: 1: plugin name, 2: where (admin screens, frontend pages), 3: conditions */
            'when' => __('Block %1$s on %2$s when %3$s.', 'altos'),
            /* translators: 1: plugin name, 2: where (admin screens, frontend pages) */
            'always' => __('Block %1$s on %2$s for every request.', 'altos'),
            /* translators: 1: plugin name, 2: where (admin screens), 3: conditions */
            'deferWhen' => __('Defer %1$s on %2$s when %3$s.', 'altos'),
            /* translators: 1: plugin name, 2: where (admin screens) */
            'deferAlways' => __('Defer %1$s on %2$s for every request.', 'altos'),
            'deferUnsafe' => __('Other plugins depend on this plugin, so it cannot be deferred.', 'altos'),
            'and' => __('and', 'altos'),
            'choosePlugin' => __('the chosen plugin', 'altos'),
            'whereBoth' => __('admin screens and frontend pages', 'altos'),
            'whereAdmin' => __('admin screens', 'altos'),
            'whereFrontend' => __('frontend pages', 'altos'),
            'mobile' => __('the device is mobile', 'altos'),
            'desktop' => __('the device is a desktop', 'altos'),
            'guest' => __('the visitor is logged out', 'altos'),
            'loggedIn' => __('the visitor is logged in', 'altos'),
            /* translators: %s: role name */
            'role' => __('the user has the %s role', 'altos'),
            /* translators: %s: comma separated user logins */
            'users' => __('the account is %s', 'altos'),
            'newTitle' => __('New condition', 'altos'),
            'editTitle' => __('Edit condition', 'altos'),
            'create' => __('Create condition', 'altos'),
            'update' => __('Save condition', 'altos'),
            'pluginRequired' => __('Choose a plugin.', 'altos'),
            'deleteTitle' => __('Delete this condition?', 'altos'),
            'deleteText' => __('The plugin loads again for these requests, unless another rule stops it.', 'altos'),
            'deleteButton' => __('Delete', 'altos'),
            'conflictTitle' => __('Conditions changed somewhere else', 'altos'),
            'reload' => __('Reload page', 'altos'),
            'inactive' => __('inactive', 'altos'),
            'typeDevice' => __('Device', 'altos'),
            'typeLogin' => __('Login state', 'altos'),
            'typeRole' => __('Role', 'altos'),
            'typeUser' => __('User', 'altos'),
            'is' => __('is', 'altos'),
            'isNot' => __('is not', 'altos'),
            'isNotOff' => __('Conditions can only match a value for now, not exclude one.', 'altos'),
            'removeClause' => __('Remove this condition', 'altos'),
            'loginAny' => __('Anyone', 'altos'),
            'loggedOut' => __('Logged out', 'altos'),
            'loggedInValue' => __('Logged in', 'altos'),
            'noAdmins' => __('No administrator accounts found.', 'altos'),
            'scopeFrontend' => __('All page types', 'altos'),
            'scopeAdmin' => __('All screens', 'altos'),
            'scopeBoth' => __('Everywhere', 'altos'),
            /* translators: 1: number of matches, 2: number of days */
            'matched' => __('Matched %1$s sampled requests in the last %2$s days.', 'altos'),
        ];
    }

    private static function self_plugin(): string {
        if (defined('SAPM_PLUGIN_FILE') && function_exists('plugin_basename')) {
            return (string) plugin_basename(SAPM_PLUGIN_FILE);
        }
        return 'altos/altos.php';
    }

    private static function require_core(): void {
        if (!class_exists('SAPM_Core', false)) {
            require_once SAPM_PLUGIN_DIR . 'includes/class-sapm-core.php';
        }
    }

    private static function invalid(string $message): WP_Error {
        return new WP_Error('invalid_condition', $message, ['status' => 422]);
    }
}

ALTOS_UI_Page::register(new ALTOS_Page_Conditions());
