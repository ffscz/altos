<?php
/**
 * ALTOS view: Rules / Frontend. Rendered by ALTOS_Page_Frontend (includes/admin-ui/pages/page-frontend.php).
 * Variables from ALTOS_UI_Page::render(): $page, $data, $section, $mode.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (empty($data['available'])) {
    ALTOS_UI_Components::card_open('altos-fe-rules', __('Frontend', 'altos'));
    ALTOS_UI_Components::empty_state(
        __('The frontend optimizer is not available', 'altos'),
        __('Your saved rules still apply.', 'altos')
    );
    ALTOS_UI_Components::card_close();
    return;
}

$altos_rules = isset($data['rules']) && is_array($data['rules']) ? $data['rules'] : [];
$altos_set = isset($data['settings']) && is_array($data['settings']) ? $data['settings'] : [];
$altos_contexts = isset($data['contexts']) && is_array($data['contexts']) ? $data['contexts'] : [];
$altos_plugins = isset($data['plugins']) && is_array($data['plugins']) ? $data['plugins'] : [];
$altos_protected = isset($data['protected']) && is_array($data['protected']) ? $data['protected'] : [];
$altos_late = isset($data['lateContexts']) && is_array($data['lateContexts']) ? $data['lateContexts'] : [];
$altos_conditions = isset($data['conditions']) && is_array($data['conditions']) ? $data['conditions'] : [];
$altos_short = isset($data['labels']) && is_array($data['labels']) ? $data['labels'] : [];
$altos_costs = isset($data['costs']) && is_array($data['costs']) ? $data['costs'] : [];
$altos_order = isset($data['columns']) && is_array($data['columns']) ? $data['columns'] : array_keys($altos_contexts);
$altos_wc_ctx = isset($data['wcContexts']) && is_array($data['wcContexts']) ? $data['wcContexts'] : [];
$altos_fixes = !empty($data['frontendFixes']);
$altos_simple = $mode === 'simple';
$altos_t = ALTOS_Page_Frontend::texts();

$altos_mode_labels = [
    'inherit' => $altos_t['modeInherit'],
    'passthrough' => $altos_t['modePassthrough'],
    'blacklist' => $altos_t['modeBlacklist'],
    'whitelist' => $altos_t['modeWhitelist'],
];
$altos_state_labels = [
    'default' => $altos_t['default'],
    'enabled' => $altos_t['enable'],
    'disabled' => $altos_t['block'],
];
$altos_lock = '<svg aria-hidden="true" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 11h12v9H6zM8.5 11V8a3.5 3.5 0 0 1 7 0v3"></path></svg>';

// Columns: Default, then the page types in matrix order.
$altos_columns = ['_global' => ['label' => __('Default', 'altos'), 'short' => __('Default', 'altos'), 'group' => '']];
foreach ($altos_order as $altos_ctx) {
    if (isset($altos_contexts[$altos_ctx])) {
        $altos_columns[$altos_ctx] = $altos_contexts[$altos_ctx] + ['short' => $altos_short[$altos_ctx] ?? $altos_contexts[$altos_ctx]['label']];
    }
}
$altos_wc_guard = !empty($data['wcInstalled']) && !empty($altos_set['wc_protection']);

// Page type groups: the matrix shows the Default column and one group at a time, so it fits without scrolling.
$altos_groups = [];
foreach ($altos_columns as $altos_ctx => $altos_def) {
    $altos_g = (string) ($altos_def['group'] ?? '');
    if ($altos_ctx !== '_global' && $altos_g !== '') {
        $altos_groups[$altos_g] = $altos_groups[$altos_g] ?? ['label' => (string) ($data['groups'][$altos_g] ?? $altos_g), 'types' => 0, 'skips' => false];
        $altos_groups[$altos_g]['types']++;
    }
}
$altos_group_on = count($altos_groups) > 1 ? (string) array_key_first($altos_groups) : 'all';
$altos_group_attr = static function (string $ctx, array $def) use ($altos_group_on): string {
    if ($ctx === '_global') {
        return '';
    }
    $g = (string) ($def['group'] ?? '');
    return ' data-fe-group="' . esc_attr($g) . '"' . ($altos_group_on === 'all' || $altos_group_on === $g ? ' data-fe-on' : '');
};

// Skipped plugins per page type (protected cells never count).
$altos_counts = [];
foreach ($altos_columns as $altos_ctx => $altos_def) {
    $altos_ctx = (string) $altos_ctx;
    if ($altos_ctx === '_global') {
        continue;
    }
    $altos_counts[$altos_ctx] = 0;
    foreach ($altos_plugins as $altos_p) {
        if (!in_array($altos_p['file'], $altos_protected[$altos_ctx] ?? [], true) && ALTOS_Page_Frontend::effect($altos_rules, $altos_ctx, $altos_p['file']) === 'skipped') {
            $altos_counts[$altos_ctx]++;
        }
    }
}
foreach ($altos_counts as $altos_ctx => $altos_n) {
    $altos_g = (string) ($altos_columns[$altos_ctx]['group'] ?? '');
    if ($altos_n > 0 && isset($altos_groups[$altos_g])) {
        $altos_groups[$altos_g]['skips'] = true;
    }
}
$altos_visible_cols = 1;
foreach ($altos_columns as $altos_ctx => $altos_def) {
    $altos_visible_cols += $altos_ctx !== '_global' && ($altos_group_on === 'all' || ($altos_def['group'] ?? '') === $altos_group_on) ? 1 : 0;
}
$altos_active_types = count(array_filter($altos_counts));
$altos_avg = $altos_counts ? (int) round(array_sum($altos_counts) / count($altos_counts)) : 0;
if (empty($altos_set['enabled'])) {
    $altos_status = $altos_t['statusOff'];
} else {
    $altos_status = sprintf($altos_t['statusActive'], (string) $altos_active_types, (string) count($altos_counts));
    if ($altos_avg > 0) {
        $altos_status .= ', ' . sprintf($altos_t['statusAvg'], (string) $altos_avg);
    }
}

// Rows: plugins with a sampled cost first (slowest first), then the others by name. Plugins without a cost and
// without any own rule are hidden behind "Show all" while sampling data exists.
$altos_has_rule = static function (string $file) use ($altos_rules): bool {
    foreach ($altos_rules as $altos_entry) {
        if (is_array($altos_entry) && (in_array($file, (array) ($altos_entry['disabled_plugins'] ?? []), true) || in_array($file, (array) ($altos_entry['enabled_plugins'] ?? []), true))) {
            return true;
        }
    }
    return false;
};
$altos_rows = [];
foreach ($altos_plugins as $altos_i => $altos_p) {
    $altos_ms = isset($altos_costs[$altos_p['file']]) ? (float) $altos_costs[$altos_p['file']] : null;
    $altos_rows[] = $altos_p + [
        'ms' => $altos_ms,
        'minor' => $altos_costs && $altos_ms === null && !$altos_has_rule($altos_p['file']),
        'order' => $altos_i,
    ];
}
usort($altos_rows, static function ($a, $b) {
    if (($a['ms'] === null) !== ($b['ms'] === null)) {
        return $a['ms'] === null ? 1 : -1;
    }
    if ($a['ms'] !== null && $a['ms'] !== $b['ms']) {
        return $b['ms'] <=> $a['ms'];
    }
    return $a['order'] - $b['order'];
});
$altos_minor = count(array_filter(array_column($altos_rows, 'minor')));

/**
 * Text, accessible label and look of one rule cell. A Default cell shows the result of the Default column with
 * a dashed border; a rule that does not decide (Enable while the Default column blocks with Frontend fixes off)
 * keeps its own name and shows the result in the label.
 */
$altos_cell = static function (string $state, string $effect) use ($altos_state_labels, $altos_t): array {
    $result = $effect === 'loads' ? $altos_t['enable'] : $altos_t['block'];
    if ($state === 'default') {
        return [$result, sprintf($altos_t['followsDefault'], $result)];
    }
    $label = $altos_state_labels[$state];
    $natural = $state === 'enabled' ? 'loads' : 'skipped';
    return [$label, $natural === $effect ? $label : sprintf($effect === 'loads' ? $altos_t['loads'] : $altos_t['skipped'], $label)];
};
?>
<div class="altos-head altos-fe-head">
    <div>
        <h1><?php esc_html_e('Frontend', 'altos'); ?></h1>
        <p><?php esc_html_e('Skip plugins on public pages by page type, so visitors get lighter pages. Cart, checkout and page-builder editing are never touched.', 'altos'); ?></p>
    </div>
</div>

<section class="altos-card altos-fe-card altos-fe-opt" aria-labelledby="altos-fe-settings">
    <div class="altos-fe-opt__head">
        <div class="altos-fe-opt__text">
            <h2 class="altos-title" id="altos-fe-settings"><?php esc_html_e('Frontend optimizer', 'altos'); ?></h2>
            <span class="altos-fe-status" id="altos-fe-status"><?php echo esc_html($altos_status); ?></span>
            <?php if (!$altos_fixes && !empty($altos_set['admin_bypass'])) : ?>
                <span class="altos-fe-warnline"><?php
                    echo wp_kses(
                        sprintf(
                            /* translators: %s: link to the Settings view */
                            __('Frontend fixes are off: every visitor with a login cookie, customers included, gets every plugin. Turn them on in %s.', 'altos'),
                            '<a href="' . esc_url(ALTOS_Admin_App::url('settings')) . '">' . esc_html__('Settings', 'altos') . '</a>'
                        ),
                        ['a' => ['href' => []]]
                    );
                ?></span>
            <?php endif; ?>
            <?php if (!empty($data['wcInstalled']) && empty($altos_set['wc_protection'])) : ?>
                <span class="altos-fe-warnline"><?php esc_html_e('WooCommerce protection is off: rules can skip WooCommerce on cart and checkout pages.', 'altos'); ?></span>
            <?php endif; ?>
        </div>
        <input type="checkbox" role="switch" class="altos-switch altos-fe-master" id="altos-fe-enabled" name="altos-fe-enabled" data-altos-key="fs_enabled" aria-label="<?php esc_attr_e('Frontend optimizer', 'altos'); ?>" aria-describedby="altos-fe-status"<?php echo !empty($altos_set['enabled']) ? ' checked' : ''; ?>>
    </div>
    <div class="altos-fe-always">
        <span class="altos-fe-always__label"><?php esc_html_e('Always loads everything:', 'altos'); ?></span>
        <?php
        $altos_chips = [];
        if ($altos_wc_guard) {
            $altos_wc_title = __('Every plugin loads here.', 'altos');
            $altos_chips[] = [__('Cart', 'altos'), $altos_wc_title];
            $altos_chips[] = [__('Checkout', 'altos'), $altos_wc_title];
            $altos_chips[] = [__('My account', 'altos'), $altos_wc_title];
        }
        $altos_chips[] = [__('Elementor, Bricks, Divi & Beaver Builder editing', 'altos'), ''];
        $altos_chips[] = [__('Logged-in previews', 'altos'), ''];
        if (!empty($data['safeLink'])) {
            $altos_chips[] = [__('Safe mode link', 'altos'), ''];
        }
        if (!empty($altos_set['admin_bypass'])) {
            $altos_chips[] = [$altos_fixes ? __('Signed-in administrators', 'altos') : __('Every signed-in visitor', 'altos'), ''];
        }
        foreach ($altos_chips as $altos_chip) {
            echo '<span class="altos-fe-chip"' . ($altos_chip[1] !== '' ? ' title="' . esc_attr($altos_chip[1]) . '"' : '') . '>' . $altos_lock . esc_html($altos_chip[0]) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput -- static icon, escaped text
        }
        ?>
    </div>
    <details class="altos-fe-options">
        <summary><span><?php esc_html_e('Options', 'altos'); ?></span><svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"></path></svg></summary>
        <div class="altos-fe-options__body">
            <?php
            ALTOS_UI_Components::switch_row([
                'id' => 'altos-fe-admin-bypass',
                'title' => __('Load everything for administrators', 'altos'),
                'description' => $altos_fixes
                    ? __('Signed-in administrators get every plugin, so the site looks complete while you work on it.', 'altos')
                    : __('Every visitor with a login cookie gets every plugin, because Frontend fixes are off.', 'altos'),
                'checked' => !empty($altos_set['admin_bypass']),
                'data' => ['altos-key' => 'fs_admin_bypass'],
            ]);
            ALTOS_UI_Components::switch_row([
                'id' => 'altos-fe-wc-protection',
                'title' => __('WooCommerce protection', 'altos'),
                'description' => __('Cart, checkout and account pages load every plugin, and so do the cart and checkout requests of the WooCommerce blocks. Shop and product pages always load WooCommerce and its extensions.', 'altos'),
                'checked' => !empty($altos_set['wc_protection']),
                'data' => [
                    'altos-key' => 'fs_wc_protection',
                    'altos-confirm' => 'off',
                    'altos-confirm-title' => __('Turn off WooCommerce protection?', 'altos'),
                    'altos-confirm-text' => __('Rules can then skip WooCommerce on cart and checkout, which can break orders.', 'altos'),
                    'altos-confirm-button' => __('Turn off', 'altos'),
                ],
            ]);
            if (!$altos_simple) {
                ALTOS_UI_Components::switch_row([
                    'id' => 'altos-fe-sampling',
                    'title' => __('Performance sampling', 'altos'),
                    'description' => sprintf(
                        /* translators: %d: sample rate, for example 20 */
                        __('Measures the loading of each plugin on about 1 in %d page views of visitors who are not signed in and shows it on Performance, Frontend. Pages served from a page cache are not measured.', 'altos'),
                        class_exists('SAPM_Perf_Store') ? SAPM_Perf_Store::sample_rate('frontend') : 20
                    ),
                    'checked' => !empty($altos_set['sampling_enabled']),
                    'data' => ['altos-key' => 'fs_sampling_enabled'],
                ]);
                ALTOS_UI_Components::switch_row([
                    'id' => 'altos-fe-asset-audit',
                    'title' => __('Asset audit', 'altos'),
                    'description' => __('Records which scripts and styles each page type loads.', 'altos'),
                    'checked' => !empty($altos_set['asset_audit']),
                    'data' => ['altos-key' => 'fs_asset_audit'],
                ]);
            }
            ?>
        </div>
    </details>
</section>

<section class="altos-card altos-fe-card altos-fe-rules" aria-labelledby="altos-fe-rules">
    <div class="altos-fe-rules__head">
        <div class="altos-fe-rules__text">
            <h2 class="altos-title" id="altos-fe-rules"><?php esc_html_e('Rules by page type', 'altos'); ?></h2>
            <span class="altos-fe-sub"><?php esc_html_e('Set a default per plugin, then override single page types. Dashed = follows the default.', 'altos'); ?></span>
        </div>
        <div class="altos-fe-rules__tools">
            <div class="altos-fe-legend">
                <span><span class="altos-fe-dot" data-tone="enabled" aria-hidden="true"></span><?php echo esc_html($altos_t['enable']); ?></span>
                <span><span class="altos-fe-dot" data-tone="defer" aria-hidden="true"></span><?php echo esc_html($altos_t['defer']); ?></span>
                <span><span class="altos-fe-dot" data-tone="disabled" aria-hidden="true"></span><?php echo esc_html($altos_t['block']); ?></span>
            </div>
            <label class="altos-search altos-fe-search">
                <?php echo ALTOS_UI_Icons::icon('search'); // phpcs:ignore WordPress.Security.EscapeOutput -- static icon ?>
                <input type="search" id="altos-fe-q" aria-label="<?php esc_attr_e('Filter plugins', 'altos'); ?>" placeholder="<?php esc_attr_e('Filter plugins', 'altos'); ?>">
            </label>
        </div>
    </div>
<?php
if (!$altos_plugins) {
    ALTOS_UI_Components::empty_state(__('No active plugins', 'altos'), __('Activate plugins to set frontend rules for them.', 'altos'));
} else {
    ?>
    <?php if (count($altos_groups) > 1) : ?>
        <div class="altos-fe-groups" role="group" aria-label="<?php esc_attr_e('Page types shown', 'altos'); ?>">
            <?php foreach ($altos_groups as $altos_g => $altos_gdef) : ?>
                <button type="button" class="altos-fe-group" data-fe-show="<?php echo esc_attr((string) $altos_g); ?>" aria-pressed="<?php echo $altos_group_on === (string) $altos_g ? 'true' : 'false'; ?>"<?php echo $altos_gdef['skips'] ? ' title="' . esc_attr__('Some plugins are skipped here', 'altos') . '"' : ''; ?>>
                    <?php if ($altos_gdef['skips']) : ?><span class="altos-fe-dot" data-tone="disabled" aria-hidden="true"></span><?php endif; ?>
                    <span><?php echo esc_html($altos_gdef['label']); ?></span>
                    <span class="altos-fe-group__n"><?php echo esc_html((string) $altos_gdef['types']); ?></span>
                </button>
            <?php endforeach; ?>
            <button type="button" class="altos-fe-group" data-fe-show="all" aria-pressed="false">
                <span><?php esc_html_e('All page types', 'altos'); ?></span>
                <span class="altos-fe-group__n"><?php echo esc_html((string) (count($altos_columns) - 1)); ?></span>
            </button>
        </div>
    <?php endif; ?>
    <div class="altos-fe-scroll" role="region" tabindex="0" aria-labelledby="altos-fe-rules">
        <div class="altos-fe-matrix" id="altos-fe-matrix" role="table" aria-labelledby="altos-fe-rules" data-fe-shown="<?php echo esc_attr($altos_group_on); ?>" style="--fe-cols:<?php echo (int) $altos_visible_cols; ?>">
            <div role="rowgroup">
                <div role="row" class="altos-fe-row altos-fe-row--head">
                    <div role="columnheader" class="altos-fe-plugin"><?php esc_html_e('Plugin', 'altos'); ?></div>
                    <?php
                    foreach ($altos_columns as $altos_ctx => $altos_def) :
                        $altos_ctx = (string) $altos_ctx;
                        $altos_is_global = $altos_ctx === '_global';
                        $altos_has_entry = isset($altos_rules[$altos_ctx]) && is_array($altos_rules[$altos_ctx]);
                        $altos_mode_value = ($altos_is_global || $altos_has_entry) ? ALTOS_Page_Frontend::mode_of($altos_rules, $altos_ctx) : 'inherit';
                        $altos_guarded = $altos_wc_guard && in_array($altos_ctx, $altos_wc_ctx, true);
                        $altos_tone = $altos_is_global ? 'default' : ($altos_guarded ? 'protected' : '');
                        $altos_late_ctx = in_array($altos_ctx, $altos_late, true);
                        $altos_col_title = $altos_is_global ? '' : $altos_def['label'] . ($altos_late_ctx ? ' – ' . __('Not applied yet with pretty permalinks', 'altos') : '');
                        ?>
                        <div role="columnheader" class="altos-fe-colhead" data-fe-ctx="<?php echo esc_attr($altos_ctx); ?>"<?php echo $altos_group_attr($altos_ctx, $altos_def); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in the closure ?><?php echo $altos_tone !== '' ? ' data-fe-tone="' . esc_attr($altos_tone) . '"' : ''; ?><?php echo $altos_col_title !== '' ? ' title="' . esc_attr($altos_col_title) . '"' : ''; ?>>
                            <span class="altos-fe-col">
                                <span class="altos-fe-col__top">
                                    <?php if ($altos_simple) : ?>
                                        <span class="altos-fe-col__name"><?php echo esc_html($altos_def['short']); ?></span>
                                    <?php else : ?>
                                        <button type="button" class="altos-fe-col__name" data-fe-mode-menu="<?php echo esc_attr($altos_ctx); ?>" data-fe-col="<?php echo esc_attr($altos_def['short']); ?>" data-fe-inherit="<?php echo $altos_mode_value === 'inherit' ? '1' : '0'; ?>" aria-haspopup="menu" aria-expanded="false" aria-label="<?php echo esc_attr(sprintf($altos_t['modeLabel'], $altos_def['short'], $altos_mode_labels[$altos_mode_value])); ?>"><?php echo esc_html($altos_def['short']); ?></button>
                                    <?php endif; ?>
                                    <?php if ($altos_late_ctx) : ?>
                                        <span class="altos-fe-late" title="<?php esc_attr_e('Not applied yet with pretty permalinks', 'altos'); ?>"><?php echo ALTOS_UI_Icons::icon('info'); // phpcs:ignore WordPress.Security.EscapeOutput -- static icon ?><span class="altos-sr"><?php esc_html_e('Not applied yet with pretty permalinks', 'altos'); ?></span></span>
                                    <?php endif; ?>
                                </span>
                                <span class="altos-fe-col__sub" data-fe-count><?php
                                if ($altos_is_global) {
                                    esc_html_e('all types', 'altos');
                                } elseif ($altos_guarded && $altos_counts[$altos_ctx] === 0) {
                                    echo esc_html($altos_t['protectedCol']);
                                } else {
                                    echo esc_html($altos_counts[$altos_ctx] > 0 ? sprintf($altos_t['skippedCount'], $altos_counts[$altos_ctx]) : $altos_t['noneSkipped']);
                                }
                                ?></span>
                                <?php if (!$altos_simple) : ?>
                                    <input type="hidden" class="altos-fe-mode" data-altos-key="<?php echo esc_attr('mode|' . $altos_ctx); ?>" data-fe-ctx="<?php echo esc_attr($altos_ctx); ?>" value="<?php echo esc_attr($altos_mode_value); ?>">
                                <?php endif; ?>
                            </span>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <div role="rowgroup">
                <?php foreach ($altos_rows as $altos_p) : ?>
                    <div role="row" class="altos-fe-row" data-fe-row data-altos-row data-fe-name="<?php echo esc_attr(strtolower($altos_p['name'] . ' ' . $altos_p['file'])); ?>"<?php echo $altos_p['minor'] ? ' data-fe-minor hidden' : ''; ?>>
                        <div role="rowheader" class="altos-fe-plugin" title="<?php echo esc_attr($altos_p['file']); ?>">
                            <span class="altos-fe-plugin__name"><?php echo esc_html($altos_p['name']); ?></span>
                            <?php
                            $altos_all_locked = true;
                            foreach (array_keys($altos_columns) as $altos_ctx) {
                                if (!in_array($altos_p['file'], $altos_protected[(string) $altos_ctx] ?? [], true)) {
                                    $altos_all_locked = false;
                                    break;
                                }
                            }
                            if ($altos_all_locked) {
                                echo '<span class="altos-fe-plugin__note" data-tone="warn">' . esc_html__('Protected, always loads', 'altos') . '</span>';
                            } elseif ($altos_p['ms'] !== null) {
                                /* translators: %s: milliseconds */
                                echo '<span class="altos-fe-plugin__note">' . esc_html(sprintf(__('%s ms per page', 'altos'), function_exists('number_format_i18n') ? number_format_i18n($altos_p['ms'], $altos_p['ms'] < 10 ? 1 : 0) : (string) round($altos_p['ms']))) . '</span>';
                            }
                            ?>
                        </div>
                        <?php
                        foreach ($altos_columns as $altos_ctx => $altos_def) :
                            $altos_ctx = (string) $altos_ctx;
                            $altos_is_global = $altos_ctx === '_global';
                            $altos_tone = $altos_is_global ? 'default' : (($altos_wc_guard && in_array($altos_ctx, $altos_wc_ctx, true)) ? 'protected' : '');
                            $altos_attrs = ' data-fe-ctx="' . esc_attr($altos_ctx) . '"' . $altos_group_attr($altos_ctx, $altos_def) . ($altos_tone !== '' ? ' data-fe-tone="' . esc_attr($altos_tone) . '"' : '');
                            if (in_array($altos_p['file'], $altos_protected[$altos_ctx] ?? [], true)) {
                                echo '<div role="cell" class="altos-fe-cellbox"' . $altos_attrs . '>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above
                                echo '<span class="altos-fe-lock" data-altos-source="protected" data-altos-plugin="' . esc_attr($altos_p['file']) . '" title="' . esc_attr__('Always loads', 'altos') . '">' . $altos_lock . esc_html__('Always', 'altos') . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput -- static icon
                                echo '</div>';
                                continue;
                            }
                            $altos_state = ALTOS_Page_Frontend::cell_state($altos_rules, $altos_ctx, $altos_p['file']);
                            $altos_effect = $altos_is_global ? ($altos_state === 'disabled' ? 'skipped' : 'loads') : ALTOS_Page_Frontend::effect($altos_rules, $altos_ctx, $altos_p['file']);
                            list($altos_text, $altos_full) = $altos_cell($altos_state, $altos_effect);
                            $altos_label = sprintf($altos_t['cellLabel'], $altos_p['name'], $altos_def['short'], $altos_full);
                            ?>
                            <div role="cell" class="altos-fe-cellbox" data-effect="<?php echo esc_attr($altos_effect); ?>" data-state="<?php echo esc_attr($altos_state); ?>"<?php echo $altos_attrs; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above ?>>
                                <button type="button" class="altos-fe-cell" aria-haspopup="menu" aria-expanded="false" data-fe-ctx="<?php echo esc_attr($altos_ctx); ?>" data-fe-plugin="<?php echo esc_attr($altos_p['file']); ?>" data-fe-name="<?php echo esc_attr($altos_p['name']); ?>" data-fe-col="<?php echo esc_attr($altos_def['short']); ?>" aria-label="<?php echo esc_attr($altos_label); ?>" title="<?php echo esc_attr($altos_label); ?>"><span class="altos-fe-dot" aria-hidden="true"></span><span class="altos-fe-cell__text"><?php echo esc_html($altos_text); ?></span></button>
                                <input type="hidden" data-altos-key="<?php echo esc_attr('fe|' . $altos_ctx . '|' . $altos_p['file']); ?>" value="<?php echo esc_attr($altos_state); ?>">
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
    <p class="altos-fe-none" id="altos-fe-none" hidden><?php esc_html_e('No plugin matches the filter.', 'altos'); ?></p>
    <div class="altos-fe-foot" id="altos-fe-foot">
        <span id="altos-fe-shown"><?php
        if ($altos_minor > 0) {
            echo esc_html(sprintf(
                /* translators: 1: plugins shown, 2: active plugins */
                __('%1$d of %2$d plugins shown – plugins with no measured time on public pages are hidden.', 'altos'),
                count($altos_rows) - $altos_minor,
                count($altos_rows)
            ));
        } else {
            /* translators: %d: number of plugins */
            echo esc_html(sprintf(_n('%d plugin shown.', 'All %d plugins shown.', count($altos_rows), 'altos'), count($altos_rows)));
        }
        ?></span>
        <?php if ($altos_minor > 0) : ?>
            <button type="button" class="altos-fe-showall" id="altos-fe-showall" aria-expanded="false" aria-controls="altos-fe-matrix"><?php echo esc_html($altos_t['showAll']); ?></button>
        <?php endif; ?>
        <?php
        if ($altos_late) {
            $altos_late_labels = [];
            foreach ($altos_late as $altos_ctx) {
                $altos_late_labels[] = $altos_short[$altos_ctx] ?? ($altos_contexts[$altos_ctx]['label'] ?? $altos_ctx);
            }
            echo '<span class="altos-fe-foot__late">' . wp_kses(
                sprintf(
                    /* translators: %s: list of page types */
                    __('With pretty permalinks, rules of %s do not take effect yet.', 'altos'),
                    esc_html(implode(', ', $altos_late_labels))
                ) . ' ' . ($altos_fixes
                    ? esc_html__('ALTOS builds its address map on the next admin page load, then they apply.', 'altos')
                    : sprintf(
                        /* translators: %s: link to the Settings view */
                        __('Turn on <strong>Frontend fixes</strong> in %s so ALTOS recognises them from the address.', 'altos'),
                        '<a href="' . esc_url(ALTOS_Admin_App::url('settings')) . '">' . esc_html__('Settings', 'altos') . '</a>'
                    )),
                ['a' => ['href' => []], 'strong' => []]
            ) . '</span>';
        }
        ?>
    </div>
    <?php
}
?>
</section>

<div class="altos-fe-bottom">
    <section class="altos-card altos-fe-card altos-fe-testcard" aria-labelledby="altos-fe-test">
        <div class="altos-fe-cardhead">
            <h2 class="altos-title" id="altos-fe-test"><?php esc_html_e('Test a URL', 'altos'); ?></h2>
            <span class="altos-fe-sub"><?php esc_html_e('See which page type ALTOS detects and what it skips there – before visitors do.', 'altos'); ?></span>
        </div>
        <form class="altos-fe-test" id="altos-fe-test-form" novalidate>
            <label class="altos-fe-url">
                <span class="altos-sr"><?php esc_html_e('Page URL', 'altos'); ?></span>
                <input type="text" inputmode="url" autocomplete="off" spellcheck="false" id="altos-fe-test-url" maxlength="2000" placeholder="<?php echo esc_attr(home_url('/')); ?>">
            </label>
            <button type="submit" class="altos-fe-check" id="altos-fe-test-go"><?php esc_html_e('Check', 'altos'); ?></button>
        </form>
        <dl class="altos-fe-tiles" id="altos-fe-test-tiles">
            <div><dt><?php echo esc_html($altos_t['detected']); ?></dt><dd id="altos-fe-t-detected">–</dd></div>
            <div id="altos-fe-t-wp-tile" hidden><dt><?php echo esc_html($altos_t['wordpress']); ?></dt><dd id="altos-fe-t-wp">–</dd></div>
            <div><dt><?php echo esc_html($altos_t['skippedOf']); ?></dt><dd id="altos-fe-t-skipped">–</dd></div>
            <div><dt><?php esc_html_e('Deferred', 'altos'); ?></dt><dd id="altos-fe-t-deferred">–</dd></div>
            <div id="altos-fe-t-time-tile"><dt><?php esc_html_e('Server time', 'altos'); ?></dt><dd id="altos-fe-t-time">–</dd></div>
        </dl>
        <div class="altos-fe-result" id="altos-fe-test-result" aria-live="polite" hidden></div>
        <div class="altos-fe-open">
            <button type="button" class="altos-fe-openbtn" data-altos-preview="frontend" data-altos-preview-input="altos-fe-test-url" title="<?php esc_attr_e('Opens the page once in a new tab with your rules, saved and unsaved, also for you as an administrator. Nothing is saved.', 'altos'); ?>"><?php esc_html_e('Open with rules ↗', 'altos'); ?></button>
            <button type="button" class="altos-fe-openbtn" data-altos-preview="frontend" data-altos-preview-input="altos-fe-test-url" data-fe-preview="none" title="<?php esc_attr_e('Opens the page once in a new tab with every page type set to load all plugins. Conditions and protected plugins still apply. Nothing is saved.', 'altos'); ?>"><?php esc_html_e('Open without ALTOS ↗', 'altos'); ?></button>
        </div>
    </section>

    <section class="altos-card altos-fe-card altos-fe-mobile" aria-labelledby="altos-fe-conditions">
        <h2 class="altos-title" id="altos-fe-conditions"><?php esc_html_e('Different on mobile?', 'altos'); ?></h2>
        <p class="altos-fe-sub"><?php esc_html_e('Page-type rules apply to every visitor. To skip a plugin only on phones, only for guests or only for some roles, add a condition on top.', 'altos'); ?></p>
        <?php
        $altos_plugin_names = [];
        foreach ($altos_plugins as $altos_p) {
            $altos_plugin_names[$altos_p['file']] = $altos_p['name'];
        }
        if ($altos_conditions) {
            $altos_devices = ['mobile' => __('on mobile', 'altos'), 'desktop' => __('on desktop', 'altos')];
            $altos_whos = ['guest' => __('for logged-out visitors', 'altos'), 'logged_in' => __('for logged-in visitors', 'altos')];
            echo '<ul class="altos-fe-condlist">';
            foreach (array_slice($altos_conditions, 0, 5) as $altos_c) {
                $altos_parts = [];
                if (isset($altos_devices[$altos_c['device']])) {
                    $altos_parts[] = $altos_devices[$altos_c['device']];
                }
                if (isset($altos_whos[$altos_c['role']])) {
                    $altos_parts[] = $altos_whos[$altos_c['role']];
                } elseif ($altos_c['role'] !== 'any' && $altos_c['role'] !== '') {
                    /* translators: %s: role slug */
                    $altos_parts[] = sprintf(__('for the %s role', 'altos'), $altos_c['role']);
                }
                $altos_name = $altos_plugin_names[$altos_c['plugin']] ?? $altos_c['plugin'];
                $altos_line = $altos_parts
                    /* translators: 1: plugin name, 2: who and which device (for example on mobile for logged-out visitors) */
                    ? sprintf(__('%1$s skipped %2$s', 'altos'), $altos_name, implode(' ', $altos_parts))
                    /* translators: %s: plugin name */
                    : sprintf(__('%s skipped for every visitor', 'altos'), $altos_name);
                echo '<li><span class="altos-fe-condlist__dot" aria-hidden="true"></span>' . esc_html($altos_line . ', ' . __('all page types', 'altos')) . '</li>';
            }
            echo '</ul>';
            if (count($altos_conditions) > 5) {
                /* translators: %d: number of further conditions */
                echo '<p class="altos-fe-sub">' . esc_html(sprintf(__('And %d more.', 'altos'), count($altos_conditions) - 5)) . '</p>';
            }
        } else {
            echo '<p class="altos-fe-sub">' . esc_html__('No conditions apply to public pages yet.', 'altos') . '</p>';
        }
        ?>
        <a class="altos-fe-manage" href="<?php echo esc_url(ALTOS_Admin_App::url('rules', 'conditions')); ?>"><?php esc_html_e('Manage conditions', 'altos'); ?></a>
    </section>
</div>
