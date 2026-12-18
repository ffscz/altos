<?php
/**
 * ALTOS view: Rules / Admin screens. Rendered by ALTOS_Page_Admin_Screens (includes/admin-ui/pages/page-admin-screens.php).
 * Variables from ALTOS_UI_Page::render(): $page, $data, $section, $mode.
 * Layout of screens/02-admin-screens: screen tree, header card with four tiles, info bar, rule table.
 */

if (!defined('ABSPATH')) {
    exit;
}

$altos_target = $data['target'];
$altos_rows = $data['plugins'];
$altos_tree = $data['tree'];
$altos_perf = $data['perf'];
$altos_summary = $data['summary'];
$altos_deps = $data['deps'];
$altos_total = count($altos_rows);
$altos_num = static function ($n, int $decimals = 0): string {
    return function_exists('number_format_i18n') ? (string) number_format_i18n((float) $n, $decimals) : number_format((float) $n, $decimals);
};
$altos_names = [];
foreach ($altos_rows as $altos_row) {
    $altos_names[$altos_row['file']] = $altos_row['name'];
}
$altos_max_cost = 0.0;
foreach ($altos_rows as $altos_row) {
    $altos_max_cost = max($altos_max_cost, (float) ($altos_row['cost'] ?? 0));
}
$altos_targets = $page->targets();
$altos_is_screen = $altos_target['type'] === 'screen';
$altos_parent_label = $altos_is_screen ? $altos_target['groupLabel'] : __('Global', 'altos');
$altos_conditions_url = ALTOS_Admin_App::url('rules', 'conditions');
$altos_svg = ['ALTOS_Page_Admin_Screens', 'svg'];
$altos_pill = ['ALTOS_Page_Admin_Screens', 'source_pill'];
$altos_own_count = (int) ($data['ownRules'] ?? 0);
$altos_sorted_cost = $altos_perf !== null;
?>
<div class="altos-head as-head">
    <div>
        <h1><?php esc_html_e('Admin screens', 'altos'); ?></h1>
        <p><?php esc_html_e('Choose which plugins load on each admin screen. A screen inherits from its group, a group inherits from Global. Override only where it matters.', 'altos'); ?></p>
    </div>
    <ul class="as-legend" aria-label="<?php esc_attr_e('Rule states', 'altos'); ?>">
        <li><span class="as-sw" data-state="enabled" aria-hidden="true"></span><strong><?php esc_html_e('Enable', 'altos'); ?></strong> <?php esc_html_e('always', 'altos'); ?></li>
        <li><span class="as-sw" data-state="defer" aria-hidden="true"></span><strong><?php esc_html_e('Defer', 'altos'); ?></strong> <?php esc_html_e('after the others', 'altos'); ?></li>
        <li><span class="as-sw" data-state="disabled" aria-hidden="true"></span><strong><?php esc_html_e('Block', 'altos'); ?></strong> <?php esc_html_e('not loaded', 'altos'); ?></li>
        <li><span class="as-sw" data-state="default" aria-hidden="true"></span><strong><?php esc_html_e('Default', 'altos'); ?></strong> <?php esc_html_e('inherited', 'altos'); ?></li>
    </ul>
</div>

<div class="as-wrap">
<div class="as-layout">

<section class="as-tree" aria-labelledby="as-tree-h">
    <h2 class="altos-sr" id="as-tree-h"><?php esc_html_e('Screens', 'altos'); ?></h2>
    <div class="as-tree__search">
        <label class="as-field">
            <?php echo $altos_svg('search', 15, '1.8'); // phpcs:ignore WordPress.Security.EscapeOutput -- static icon ?>
            <input type="search" id="as-tree-q" placeholder="<?php esc_attr_e('Filter screens', 'altos'); ?>" aria-label="<?php esc_attr_e('Filter screens', 'altos'); ?>">
        </label>
    </div>
    <nav class="as-tree__nav" aria-label="<?php esc_attr_e('Admin screens', 'altos'); ?>">
        <?php
        $altos_open_group = false;
        foreach ($altos_targets as $altos_key => $altos_item) :
            $altos_counts = $altos_tree[$altos_key] ?? ['rules' => 0, 'loaded' => 0, 'total' => 0];
            $altos_current = $altos_key === $altos_target['key'] ? ' aria-current="page"' : '';
            $altos_url = ALTOS_Page_Admin_Screens::target_url((string) $altos_key);
            if ($altos_item['type'] === 'global') :
                ?>
                <a class="as-tree__item as-tree__item--top" href="<?php echo esc_url($altos_url); ?>"<?php echo $altos_current; // phpcs:ignore WordPress.Security.EscapeOutput -- static attribute ?> data-as-item data-as-key="<?php echo esc_attr($altos_key); ?>">
                    <?php echo $altos_svg('globe', 16, '1.7'); // phpcs:ignore WordPress.Security.EscapeOutput -- static icon ?>
                    <span class="as-tree__name"><?php echo esc_html($altos_item['label']); ?></span>
                    <span class="as-tree__meta"><?php
                        /* translators: %d: number of rules */
                        echo esc_html(sprintf(_n('all screens, %d rule', 'all screens, %d rules', (int) $altos_counts['rules'], 'altos'), (int) $altos_counts['rules']));
                    ?></span>
                </a>
                <?php
            elseif ($altos_item['type'] === 'group') :
                if ($altos_open_group) {
                    echo '</div></div>';
                }
                $altos_open_group = true;
                $altos_gid = 'as-g-' . sanitize_key((string) $altos_item['group']);
                ?>
                <div class="as-tree__group" data-as-group>
                <div class="as-tree__ghead">
                    <button type="button" class="as-tree__chev" data-as-collapse aria-expanded="true" aria-controls="<?php echo esc_attr($altos_gid); ?>" aria-label="<?php
                        /* translators: %s: group name */
                        echo esc_attr(sprintf(__('Show or hide the %s screens', 'altos'), $altos_item['label']));
                    ?>"><?php echo $altos_svg('chevron', 14, '2'); // phpcs:ignore WordPress.Security.EscapeOutput -- static icon ?></button>
                    <a class="as-tree__item as-tree__item--group" href="<?php echo esc_url($altos_url); ?>"<?php echo $altos_current; // phpcs:ignore WordPress.Security.EscapeOutput -- static attribute ?> data-as-item data-as-key="<?php echo esc_attr($altos_key); ?>">
                        <span class="as-tree__name"><?php echo esc_html($altos_item['label']); ?></span>
                        <span class="as-tree__meta"><?php
                            echo $altos_counts['rules'] > 0
                                /* translators: %d: number of rules */
                                ? esc_html(sprintf(_n('%d rule', '%d rules', (int) $altos_counts['rules'], 'altos'), (int) $altos_counts['rules']))
                                : '<span aria-hidden="true">' . esc_html("\u{2013}") . '</span><span class="altos-sr">' . esc_html__('no rules', 'altos') . '</span>';
                        ?></span>
                    </a>
                </div>
                <div class="as-tree__items" id="<?php echo esc_attr($altos_gid); ?>">
                <?php
            else :
                ?>
                <a class="as-tree__item as-tree__item--screen" href="<?php echo esc_url($altos_url); ?>"<?php echo $altos_current; // phpcs:ignore WordPress.Security.EscapeOutput -- static attribute ?> data-as-item data-as-key="<?php echo esc_attr($altos_key); ?>">
                    <span class="as-tree__name">
                        <span class="as-tree__label"><?php echo esc_html($altos_item['label']); ?></span>
                        <?php if ($altos_item['path'] !== '') : ?><code class="as-tree__path"><?php echo esc_html($altos_item['path']); ?></code><?php endif; ?>
                    </span>
                    <?php if ($altos_counts['rules'] > 0) : ?>
                        <span class="as-dot" title="<?php esc_attr_e('Has its own rules', 'altos'); ?>"><span class="altos-sr"><?php esc_html_e('Has its own rules.', 'altos'); ?></span></span>
                    <?php endif; ?>
                    <span class="as-tree__meta" data-as-count>
                        <?php if (!empty($altos_item['always_all'])) : ?>
                            <?php esc_html_e('all', 'altos'); ?>
                        <?php else : ?>
                            <span aria-hidden="true"><?php echo esc_html($altos_counts['loaded'] . '/' . $altos_counts['total']); ?></span>
                            <span class="altos-sr"><?php
                                /* translators: 1: plugins that load, 2: all active plugins */
                                echo esc_html(sprintf(__('%1$d of %2$d plugins load.', 'altos'), (int) $altos_counts['loaded'], (int) $altos_counts['total']));
                            ?></span>
                        <?php endif; ?>
                    </span>
                </a>
                <?php
            endif;
        endforeach;
        if ($altos_open_group) {
            echo '</div></div>';
        }
        ?>
        <p class="as-tree__empty" id="as-tree-none" hidden><?php esc_html_e('No screen matches.', 'altos'); ?></p>
    </nav>
    <p class="as-tree__foot"><span class="as-dot" aria-hidden="true"></span><?php esc_html_e('has its own rules, numbers = plugins loaded', 'altos'); ?></p>
</section>

<div class="as-main">
<?php
if ($altos_is_screen) {
    $altos_reset_label = __('Reset to group', 'altos');
    $altos_sub = sprintf(
        /* translators: 1: group name, 2: number of rules of this screen */
        _n('%1$s group, %2$d override on this screen', '%1$s group, %2$d overrides on this screen', $altos_own_count, 'altos'),
        $altos_target['groupLabel'],
        $altos_own_count
    );
} elseif ($altos_target['type'] === 'group') {
    $altos_reset_label = __('Reset to Global', 'altos');
    $altos_sub = sprintf(
        /* translators: %d: number of rules of this group */
        _n('Group: %d rule for every screen of the group without its own rule', 'Group: %d rules for every screen of the group without its own rule', $altos_own_count, 'altos'),
        $altos_own_count
    );
} else {
    $altos_reset_label = __('Clear all Global rules', 'altos');
    $altos_sub = sprintf(
        /* translators: %d: number of Global rules */
        _n('All admin screens: %d rule where no group or screen rule is set', 'All admin screens: %d rules where no group or screen rule is set', $altos_own_count, 'altos'),
        $altos_own_count
    );
}
?>
<section class="as-card as-target" aria-labelledby="as-target-h">
    <div class="as-target__head">
        <div class="as-target__title">
            <div class="as-target__name">
                <h2 id="as-target-h"><?php echo esc_html($altos_target['label']); ?></h2>
                <?php if ($altos_is_screen && $altos_target['path'] !== '') : ?><code class="as-chip"><?php echo esc_html($altos_target['path']); ?></code><?php endif; ?>
            </div>
            <span class="as-target__sub"><?php echo esc_html($altos_sub); ?></span>
        </div>
        <?php if (!$altos_target['alwaysAll']) :
            $altos_preview_url = $altos_is_screen ? ALTOS_Page_Admin_Screens::preview_url((string) $altos_target['path']) : admin_url();
            ?>
        <div class="as-target__actions">
            <button type="button" class="as-btn" data-altos-preview="admin" data-altos-preview-url="<?php echo esc_url($altos_preview_url); ?>" title="<?php esc_attr_e('Opens a screen of this group in a new tab with your unsaved rules, for one page load.', 'altos'); ?>"><?php esc_html_e('Preview unsaved rules', 'altos'); ?> <?php echo $altos_svg('ext', 14, '1.8'); // phpcs:ignore WordPress.Security.EscapeOutput -- static icon ?></button>
            <button type="button" class="as-btn" id="as-copy" aria-haspopup="dialog" aria-controls="as-copy-dlg"><?php esc_html_e('Copy rules to...', 'altos'); ?></button>
            <button type="button" class="as-btn" id="as-reset-all"><?php echo esc_html($altos_reset_label); ?></button>
        </div>
        <?php endif; ?>
    </div>
    <div class="as-kpis">
        <div class="as-kpi">
            <span class="as-kpi__label"><?php esc_html_e('Load time', 'altos'); ?></span>
            <span><?php if ($altos_perf !== null) : ?><strong><?php echo esc_html($altos_num($altos_perf['ms'], 0)); ?></strong> <span class="as-kpi__rest"><?php esc_html_e('ms average', 'altos'); ?></span><?php else : ?><strong>-</strong> <span class="as-kpi__rest"><?php esc_html_e('no samples yet', 'altos'); ?></span><?php endif; ?></span>
        </div>
        <div class="as-kpi">
            <span class="as-kpi__label"><?php esc_html_e('Plugins loaded', 'altos'); ?></span>
            <span><strong data-as-loaded><?php echo esc_html((string) ($altos_target['alwaysAll'] ? $altos_total : $altos_summary['loaded'])); ?></strong> <span class="as-kpi__rest"><span data-as-loaded-of><?php
                /* translators: %s: number of all active plugins */
                echo esc_html(sprintf(__('of %s', 'altos'), $altos_total));
            ?></span><span data-as-deferred<?php echo $altos_summary['deferred'] > 0 && !$altos_target['alwaysAll'] ? '' : ' hidden'; ?>>, <?php
                /* translators: %d: number of deferred plugins */
                echo esc_html(sprintf(__('%d deferred', 'altos'), (int) $altos_summary['deferred']));
            ?></span></span></span>
        </div>
        <div class="as-kpi">
            <span class="as-kpi__label"><?php esc_html_e('DB queries', 'altos'); ?></span>
            <span><strong><?php echo $altos_perf !== null ? esc_html($altos_num($altos_perf['queries'], 0)) : '-'; ?></strong> <span class="as-kpi__rest"><?php esc_html_e('average', 'altos'); ?></span></span>
        </div>
        <div class="as-kpi">
            <span class="as-kpi__label"><?php esc_html_e('Sampled', 'altos'); ?></span>
            <span title="<?php
                /* translators: %d: number of days */
                echo esc_attr(sprintf(__('Sampled admin requests of the last %d days', 'altos'), ALTOS_Page_Admin_Screens::PERF_DAYS));
            ?>"><strong><?php echo esc_html($altos_perf !== null ? $altos_num($altos_perf['n']) : '0'); ?></strong> <span class="as-kpi__rest"><?php esc_html_e('requests', 'altos'); ?></span></span>
        </div>
    </div>
</section>
<?php

if ($altos_target['alwaysAll']) {
    ALTOS_UI_Components::card_open('as-rules-h', __('Plugin rules', 'altos'));
    ALTOS_UI_Components::empty_state(
        __('Every plugin loads on this screen', 'altos'),
        __('The Plugins screen always loads all plugins, so you can activate, deactivate and update them safely. Rules do not apply here.', 'altos')
    );
    ALTOS_UI_Components::card_close();
    echo '</div></div></div>';
    return;
}

if (!empty($altos_deps['enabled']) && empty($altos_deps['usable'])) {
    ALTOS_UI_Components::notice(
        __('The dependency map is not built yet. Until it is, a blocked parent plugin such as WooCommerce still loads, so its add-ons cannot break. Open any admin screen to build it.', 'altos'),
        'warn'
    );
}

if ($altos_is_screen) {
    $altos_note = sprintf(
        /* translators: 1: group name, 2: link to the group rules */
        __('Rules with a dashed outline come from the %1$s group or Global. Pick another state to override it on this screen only, or %2$s.', 'altos'),
        '<strong>' . esc_html($altos_parent_label) . '</strong>',
        '<a href="' . esc_url($altos_target['parentUrl']) . '">' . esc_html(sprintf(
            /* translators: %s: group name */
            __('edit %s group rules', 'altos'),
            $altos_parent_label
        )) . '</a>'
    );
} elseif ($altos_target['type'] === 'group') {
    $altos_note = sprintf(
        /* translators: 1: Global, 2: link to the Global rules */
        __('Rules with a dashed outline come from %1$s. Pick another state to override it for this group, or %2$s.', 'altos'),
        '<strong>' . esc_html__('Global', 'altos') . '</strong>',
        '<a href="' . esc_url($altos_target['parentUrl']) . '">' . esc_html__('edit Global rules', 'altos') . '</a>'
    );
} else {
    $altos_note = esc_html__('Default means no rule: the plugin loads unless a group or screen rule says otherwise.', 'altos');
}
if (SAPM_Core::init()->get_network_rules()) {
    // Multisite with network rules: they lie under every rule of the site.
    $altos_note .= ' ' . esc_html__('The network rules of the network administrator apply under all rules of this site; a Default marked Network comes from them.', 'altos');
}
?>
<div class="as-info"><?php echo $altos_svg('info', 18, '1.8'); // phpcs:ignore WordPress.Security.EscapeOutput -- static icon ?><span><?php echo wp_kses($altos_note, ['strong' => [], 'a' => ['href' => true]]); ?></span></div>

<section class="as-card as-rules" aria-labelledby="as-rules-h">
    <h2 class="altos-sr" id="as-rules-h"><?php
        /* translators: %s: screen, group or Global */
        echo esc_html(sprintf(__('Plugin rules for %s', 'altos'), $altos_target['label']));
    ?></h2>
    <div class="as-toolbar">
        <div class="as-filter" role="group" aria-label="<?php esc_attr_e('Show plugins', 'altos'); ?>">
            <?php
            $altos_filters = [
                'all' => __('All', 'altos'),
                'enabled' => __('Enable', 'altos'),
                'defer' => __('Defer', 'altos'),
                'disabled' => __('Block', 'altos'),
                'override' => __('Overrides', 'altos'),
            ];
            foreach ($altos_filters as $altos_value => $altos_label) :
                ?>
                <button type="button" data-as-filter="<?php echo esc_attr($altos_value); ?>" aria-pressed="<?php echo $altos_value === 'all' ? 'true' : 'false'; ?>"><?php echo esc_html($altos_label); ?> <span class="as-n" data-as-n="<?php echo esc_attr($altos_value); ?>"><?php echo $altos_value === 'all' ? esc_html((string) $altos_total) : ''; ?></span></button>
            <?php endforeach; ?>
        </div>
        <label class="as-field as-search">
            <?php echo $altos_svg('search', 15, '1.8'); // phpcs:ignore WordPress.Security.EscapeOutput -- static icon ?>
            <input type="search" id="as-q" placeholder="<?php esc_attr_e('Search plugins', 'altos'); ?>" aria-label="<?php esc_attr_e('Search plugins', 'altos'); ?>">
        </label>
    </div>

    <div class="as-scroll">
    <div class="as-table" role="table" aria-labelledby="as-rules-h">
        <div role="rowgroup">
            <div class="as-tr as-tr--head" role="row">
                <span role="columnheader" class="as-c-sel"><input type="checkbox" id="as-select-all" aria-label="<?php esc_attr_e('Select all plugins', 'altos'); ?>" title="<?php esc_attr_e('Select plugins, then pick a rule in one of them to set it for all selected plugins.', 'altos'); ?>"></span>
                <span role="columnheader"><?php esc_html_e('Plugin', 'altos'); ?></span>
                <span role="columnheader"><?php esc_html_e('Cost here', 'altos'); ?></span>
                <span role="columnheader"><?php esc_html_e('Rule', 'altos'); ?></span>
                <span role="columnheader"><?php esc_html_e('Source', 'altos'); ?></span>
                <span role="columnheader"><span class="altos-sr"><?php esc_html_e('Reset', 'altos'); ?></span></span>
            </div>
        </div>
        <div role="rowgroup" id="as-rows">
            <?php
            foreach ($altos_rows as $altos_row) :
                $altos_file = (string) $altos_row['file'];
                $altos_slug = dirname($altos_file) !== '.' ? dirname($altos_file) : $altos_file;
                $altos_inh = $altos_row['inherited'];
                $altos_inh_state = $altos_inh['state'] ?? null;
                $altos_own = (string) $altos_row['own'];
                $altos_cascade_by = $altos_summary['cascade'][$altos_file] ?? '';
                $altos_children = array_keys($altos_summary['cascade'], $altos_file, true);
                $altos_protected = !empty($altos_row['protected']);
                $altos_locked = $altos_protected ? null : ($altos_row['locked'] ?? null);
                $altos_suggested = $altos_row['suggested'] ?? null;
                $altos_state_names = ['enabled' => __('Enable', 'altos'), 'defer' => __('Defer', 'altos'), 'disabled' => __('Block', 'altos')];
                ?>
                <div class="as-tr as-row" role="row" data-altos-row data-as-plugin="<?php echo esc_attr($altos_file); ?>"<?php echo $altos_locked ? ' data-as-network-locked' : ''; ?>>
                    <div role="cell" class="as-c-sel"><input type="checkbox" data-as-select aria-label="<?php
                        /* translators: %s: plugin name */
                        echo esc_attr(sprintf(__('Select %s', 'altos'), $altos_row['name']));
                    ?>"<?php echo $altos_protected || $altos_locked ? ' disabled' : ''; ?><?php echo $altos_locked ? ' title="' . esc_attr__('Set by the network administrator', 'altos') . '"' : ''; ?>></div>
                    <div role="cell" class="as-c-plugin">
                        <span class="as-name"><span class="as-name__t"><?php echo esc_html($altos_row['name']); ?></span><code class="as-slug"><?php echo esc_html($altos_slug); ?></code></span>
                        <?php if ($altos_protected) : ?>
                            <span class="as-note"><?php esc_html_e('Always loads, it runs the rules.', 'altos'); ?></span>
                        <?php elseif ($altos_locked) : ?>
                            <span class="as-line as-line--lock"><?php echo $altos_svg('protected', 13, '2'); // phpcs:ignore WordPress.Security.EscapeOutput -- static icon ?><span><?php
                                // The last two words stay together (no lone word on the last line).
                                echo esc_html((string) preg_replace('/\s+(\S+)$/u', "\u{00A0}$1", sprintf(
                                    /* translators: 1: rule state (Enable, Defer, Block), 2: where the network set it (Global, a group or a screen) */
                                    __('Set by the network administrator: %1$s on every site (network %2$s).', 'altos'),
                                    $altos_state_names[$altos_locked['state']] ?? $altos_locked['state'],
                                    $altos_locked['label']
                                )));
                            ?></span></span>
                            <?php if ($altos_own !== 'default') : ?>
                                <span class="as-line"><?php
                                    echo esc_html((string) preg_replace('/\s+(\S+)$/u', "\u{00A0}$1", sprintf(
                                        /* translators: %s: rule state (Enable, Defer, Block) */
                                        __('Your rule here (%s) is kept, but it does not apply while the network rule is locked.', 'altos'),
                                        $altos_state_names[$altos_own] ?? $altos_own
                                    )));
                                ?></span>
                            <?php endif; ?>
                        <?php elseif (empty($altos_row['deferOk'])) : ?>
                            <span class="as-note"><?php esc_html_e('Other plugins need it, so it can be blocked but never deferred.', 'altos'); ?></span>
                        <?php endif; ?>
                        <span class="as-line" data-as-cascade<?php echo $altos_children ? '' : ' hidden'; ?>><?php
                            if ($altos_children) {
                                echo $altos_svg('cascade', 13, '2'); // phpcs:ignore WordPress.Security.EscapeOutput -- static icon
                                echo esc_html(sprintf(
                                    /* translators: %s: list of plugin names */
                                    __('Also blocked here, they need this plugin: %s', 'altos'),
                                    implode(', ', array_map(static function ($f) use ($altos_names) { return $altos_names[$f] ?? $f; }, $altos_children))
                                ));
                            }
                        ?></span>
                        <span class="as-line" data-as-kept<?php echo in_array($altos_file, $altos_summary['kept'], true) ? '' : ' hidden'; ?>><?php esc_html_e('Loads anyway: the dependency map is not built yet, so blocking this parent plugin is ignored.', 'altos'); ?></span>
                        <span class="as-line" data-as-deferignored<?php echo !$altos_protected && !$altos_locked && empty($altos_row['deferOk']) && ($altos_own === 'defer' || ($altos_own === 'default' && $altos_inh_state === 'defer')) ? '' : ' hidden'; ?>><?php esc_html_e('Defer is ignored for this plugin, it loads normally.', 'altos'); ?></span>
                        <span class="as-line" data-as-deferblock<?php echo empty($data['deferLoads']) && !$altos_protected && !$altos_locked && !empty($altos_row['deferOk']) && ($altos_own === 'defer' || ($altos_own === 'default' && $altos_inh_state === 'defer')) ? '' : ' hidden'; ?>><?php esc_html_e('Defer acts as Block until the admin fixes are on in Settings.', 'altos'); ?></span>
                        <?php if (!empty($altos_row['conditions'])) : ?>
                            <span class="as-line"><?php echo $altos_svg('condition', 13, '2'); // phpcs:ignore WordPress.Security.EscapeOutput -- static icon ?><a href="<?php echo esc_url($altos_conditions_url); ?>"><?php
                                /* translators: %d: number of conditional rules */
                                echo esc_html(sprintf(_n('%d condition rule can block it', '%d condition rules can block it', (int) $altos_row['conditions'], 'altos'), (int) $altos_row['conditions']));
                            ?></a></span>
                        <?php endif; ?>
                    </div>
                    <div role="cell" class="as-c-cost">
                        <?php if ($altos_row['cost'] !== null) : ?>
                            <span class="as-cost"><strong><?php echo esc_html($altos_num($altos_row['cost'], $altos_row['cost'] < 10 ? 1 : 0)); ?></strong> <span><?php esc_html_e('ms', 'altos'); ?></span></span>
                            <span class="as-bar" aria-hidden="true"><span style="--altos-v:<?php echo esc_attr((string) ($altos_max_cost > 0 ? max(2, (int) round($altos_row['cost'] / $altos_max_cost * 100)) : 0)); ?>"></span></span>
                        <?php else : ?>
                            <span class="as-cost"><span aria-hidden="true">-</span><span class="altos-sr"><?php esc_html_e('No samples', 'altos'); ?></span></span>
                        <?php endif; ?>
                    </div>
                    <div role="cell" class="as-c-rule">
                        <?php
                        if ($altos_protected) {
                            echo '<div class="altos-seg" role="group" data-as-locked aria-label="' . esc_attr(sprintf(
                                /* translators: %s: plugin name */
                                __('Rule for %s', 'altos'),
                                $altos_row['name']
                            )) . '">';
                            foreach (['enabled' => __('Enable', 'altos'), 'defer' => __('Defer', 'altos'), 'disabled' => __('Block', 'altos')] as $altos_value => $altos_label) {
                                echo '<button type="button" data-as-value="' . esc_attr($altos_value) . '" data-label="' . esc_attr($altos_label) . '" aria-pressed="' . ($altos_value === 'enabled' ? 'true' : 'false') . '" disabled title="' . esc_attr__('Protected: always loads', 'altos') . '">' . esc_html($altos_label) . '</button>';
                            }
                            echo '</div>';
                        } elseif ($altos_locked) {
                            echo '<div class="altos-seg" role="group" data-as-locked aria-label="' . esc_attr(sprintf(
                                /* translators: %s: plugin name */
                                __('Rule for %s', 'altos'),
                                $altos_row['name']
                            )) . '">';
                            foreach ($altos_state_names as $altos_value => $altos_label) {
                                echo '<button type="button" data-as-value="' . esc_attr($altos_value) . '" data-label="' . esc_attr($altos_label) . '" aria-pressed="' . ($altos_value === $altos_locked['state'] ? 'true' : 'false') . '" disabled title="' . esc_attr__('Set by the network administrator', 'altos') . '">' . esc_html($altos_label) . '</button>';
                            }
                            echo '</div>';
                        } else {
                            ALTOS_UI_Components::rule_state($altos_file, $altos_own, [
                                'label' => $altos_row['name'],
                                'inherited' => $altos_inh_state ?? 'enabled',
                                'inherited_from' => $altos_inh['label'] !== '' ? $altos_inh['label'] : __('no rule', 'altos'),
                                'defer_disabled' => empty($altos_row['deferOk']),
                            ]);
                        }
                        ?>
                    </div>
                    <div role="cell" class="as-c-src" data-as-source>
                        <?php
                        $altos_inh_title = $altos_inh['label'] !== ''
                            /* translators: %s: where the rule comes from (group name or Global) */
                            ? sprintf(__('Inherited from %s', 'altos'), $altos_inh['label'])
                            : __('No rule, loads', 'altos');
                        // phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- source_pill() escapes label and title, the icons are static.
                        if ($altos_protected) {
                            echo $altos_pill('protected', __('Protected', 'altos'), __('Always loads', 'altos'));
                        } elseif ($altos_locked) {
                            echo $altos_pill('network', __('Network: locked', 'altos'), __('Set by the network administrator', 'altos'));
                        } elseif ($altos_cascade_by !== '') {
                            echo $altos_pill('cascade', sprintf(
                                /* translators: %s: name of the parent plugin */
                                __('Blocked with %s', 'altos'),
                                $altos_names[$altos_cascade_by] ?? $altos_cascade_by
                            ));
                        } elseif ($altos_own !== 'default') {
                            echo $altos_pill('override', __('Override', 'altos'));
                        } elseif ($altos_suggested !== null) {
                            $altos_s_label = $altos_suggested === 'defer' ? __('Defer', 'altos') : __('Block', 'altos');
                            echo '<button type="button" class="as-src" data-as-kind="suggested" data-altos-source="suggested" data-as-suggest="' . esc_attr($altos_suggested) . '" title="' . esc_attr__('ALTOS suggests this rule. Click to set it, then save.', 'altos') . '">'
                                . $altos_svg('suggested') . esc_html(sprintf(
                                    /* translators: %s: Block or Defer */
                                    __('Suggested: %s', 'altos'),
                                    $altos_s_label
                                )) . '</button>';
                        } elseif (!empty($altos_row['conditions'])) {
                            echo $altos_pill('condition', (int) $altos_row['conditions'] === 1 ? __('Condition: 1 rule', 'altos') : sprintf(
                                /* translators: %d: number of conditional rules */
                                __('Condition: %d rules', 'altos'),
                                (int) $altos_row['conditions']
                            ), $altos_inh_title);
                        } elseif ($altos_inh['label'] !== '') {
                            /* translators: %s: where the rule comes from (group name or Global) */
                            echo $altos_pill('inherited', sprintf(__('Inherited: %s', 'altos'), $altos_inh['label']), $altos_inh_title);
                        } else {
                            echo $altos_pill('inherited', __('No rule, loads', 'altos'));
                        }
                        // phpcs:enable
                        ?>
                    </div>
                    <div role="cell" class="as-c-reset">
                        <?php if (!$altos_protected && !$altos_locked) : ?>
                            <button type="button" class="as-reset" data-as-reset aria-label="<?php
                                /* translators: %s: plugin name */
                                echo esc_attr(sprintf(__('Reset %s to the inherited rule', 'altos'), $altos_row['name']));
                            ?>" title="<?php esc_attr_e('Reset to inherited', 'altos'); ?>"<?php echo $altos_own === 'default' ? ' hidden' : ''; ?>><?php echo $altos_svg('reset', 15, '1.8'); // phpcs:ignore WordPress.Security.EscapeOutput -- static icon ?></button>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
        <?php if (!$altos_rows) : ?>
            <div class="altos-empty"><span><?php esc_html_e('No active plugins.', 'altos'); ?></span></div>
        <?php endif; ?>
        <p class="altos-empty" id="as-none" hidden><?php esc_html_e('No plugin matches.', 'altos'); ?></p>
    </div>
    </div>
    <div class="as-foot">
        <span data-as-shown aria-live="polite"><?php
            echo esc_html(sprintf(
                $altos_sorted_cost
                    /* translators: 1: plugins shown, 2: all plugins */
                    ? __('%1$s of %2$s plugins, sorted by cost on this screen', 'altos')
                    /* translators: 1: plugins shown, 2: all plugins */
                    : __('%1$s of %2$s plugins, sorted by name', 'altos'),
                $altos_total,
                $altos_total
            ));
        ?></span>
        <button type="button" class="as-showall" id="as-show-all" hidden><?php
            /* translators: %d: number of all plugins */
            echo esc_html(sprintf(__('Show all %d', 'altos'), $altos_total));
        ?></button>
    </div>
</section>
</div>

</div>
</div>

<?php if (!$altos_target['alwaysAll']) :
    $altos_copy_targets = $page->copy_targets($altos_target['key']);
    $altos_own_rules = (int) ($data['ownRules'] ?? 0);
    ?>
<dialog class="altos-dialog as-copy" id="as-copy-dlg" aria-labelledby="as-copy-t" aria-describedby="as-copy-d">
    <form method="dialog" id="as-copy-form" novalidate>
        <h2 id="as-copy-t"><?php
            /* translators: %s: name of the screen, group or Global */
            echo esc_html(sprintf(__('Copy rules of %s', 'altos'), $altos_target['label']));
        ?></h2>
        <p id="as-copy-d"><?php
            echo esc_html(sprintf(
                /* translators: %d: number of rules */
                _n('Copies %d saved rule (Enable, Defer, Block) to the screens and groups you choose. It is saved right away.', 'Copies %d saved rules (Enable, Defer, Block) to the screens and groups you choose. It is saved right away.', $altos_own_rules, 'altos'),
                $altos_own_rules
            ));
        ?></p>
        <fieldset class="as-copy__mode">
            <legend class="altos-small altos-strong"><?php esc_html_e('Their own rules', 'altos'); ?></legend>
            <label class="as-copy__opt"><input type="radio" name="mode" value="replace" checked><span><?php esc_html_e('Replace them, plugins without a rule here go back to Default', 'altos'); ?></span></label>
            <label class="as-copy__opt"><input type="radio" name="mode" value="merge"><span><?php esc_html_e('Keep them, only add or change the copied plugins', 'altos'); ?></span></label>
        </fieldset>
        <fieldset class="as-copy__targets">
            <legend class="altos-small altos-strong"><?php esc_html_e('Copy to', 'altos'); ?></legend>
            <label class="altos-search as-copy__search">
                <?php echo ALTOS_UI_Icons::icon('search'); // phpcs:ignore WordPress.Security.EscapeOutput -- static icon ?>
                <input type="search" id="as-copy-q" placeholder="<?php esc_attr_e('Filter screens', 'altos'); ?>" aria-label="<?php esc_attr_e('Filter screens', 'altos'); ?>">
            </label>
            <div class="as-copy__list" id="as-copy-list">
                <?php foreach ($altos_copy_targets as $altos_ckey => $altos_citem) : ?>
                <label class="as-copy__opt as-copy__item" data-as-copy-type="<?php echo esc_attr($altos_citem['type']); ?>" data-as-copy-group="<?php echo esc_attr($altos_citem['group']); ?>">
                    <input type="checkbox" name="targets" value="<?php echo esc_attr((string) $altos_ckey); ?>">
                    <span class="altos-trunc"><?php
                        if ($altos_citem['type'] === 'group') {
                            echo '<span class="altos-strong">' . esc_html($altos_citem['label']) . '</span> <span class="altos-muted">' . esc_html__('group', 'altos') . '</span>';
                        } elseif ($altos_citem['type'] === 'global') {
                            echo '<span class="altos-strong">' . esc_html($altos_citem['label']) . '</span> <span class="altos-muted">' . esc_html__('all screens', 'altos') . '</span>';
                        } else {
                            echo esc_html($altos_citem['label']) . ' <span class="altos-muted">' . esc_html($altos_citem['group_label']) . '</span>';
                        }
                    ?></span>
                </label>
                <?php endforeach; ?>
            </div>
            <p class="altos-sub" id="as-copy-none" hidden><?php esc_html_e('No screen matches.', 'altos'); ?></p>
        </fieldset>
        <p class="altos-note" data-tone="danger" id="as-copy-error" hidden></p>
        <div class="altos-cluster">
            <button type="button" class="altos-btn altos-btn--xl" id="as-copy-cancel"><?php esc_html_e('Cancel', 'altos'); ?></button>
            <button type="submit" class="altos-btn altos-btn--xl altos-btn--primary" id="as-copy-ok"><?php esc_html_e('Copy rules', 'altos'); ?></button>
        </div>
    </form>
</dialog>
<?php endif; ?>
