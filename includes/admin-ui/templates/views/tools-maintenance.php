<?php
/**
 * ALTOS view: Tools. Rendered by ALTOS_Page_Tools (includes/admin-ui/pages/page-tools.php).
 * Variables from ALTOS_UI_Page::render(): $page, $data, $section, $mode.
 */

if (!defined('ABSPATH')) {
    exit;
}

$altos_loader = isset($data['loader']) && is_array($data['loader']) ? $data['loader'] : [];
$altos_samples = isset($data['samples']) ? (int) $data['samples'] : 0;
$altos_export = isset($data['export']) && is_array($data['export']) ? $data['export'] : [];
$altos_backup = isset($data['backup']) ? (int) $data['backup'] : 0;
$altos_changes = isset($data['changes']) && is_array($data['changes']) ? $data['changes'] : ['installed' => false, 'rows' => [], 'url' => '', 'sources' => []];
$altos_features = isset($data['features']) && is_array($data['features']) ? $data['features'] : [];
$altos_object_cache = !empty($data['objectCache']);

/**
 * One Developer row: name, description and the control on the right.
 */
$altos_dev_row = static function (string $name, string $desc, string $control_html, string $desc_id): void {
    echo '<li class="altos-tl-dev" data-altos-row><span class="altos-tl-dev__text"><span class="altos-tl-dev__name">' . esc_html($name) . '</span>'
        . '<span class="altos-tl-dev__desc" id="' . esc_attr($desc_id) . '">' . esc_html($desc) . '</span></span>'
        . $control_html . '</li>'; // phpcs:ignore WordPress.Security.EscapeOutput -- control built from escaped parts
};
$altos_dev_switch = static function (string $id, string $label, bool $on, string $key = '', string $title = ''): string {
    $attrs = $key !== '' ? ' data-altos-key="' . esc_attr($key) . '"' : ' disabled';
    $input = '<input type="checkbox" role="switch" class="altos-switch" id="' . esc_attr($id) . '" aria-label="' . esc_attr($label) . '" aria-describedby="' . esc_attr($id . '-d') . '"' . ($on ? ' checked' : '') . $attrs . '>';
    return $title !== '' ? '<span class="altos-tl-dev__off" title="' . esc_attr($title) . '">' . $input . '</span>' : $input;
};
?>
<div class="altos-head altos-tl-head">
    <div>
        <h1><?php esc_html_e('Tools', 'altos'); ?></h1>
        <p><?php esc_html_e('The loader, safe mode, moving rules between sites, the change log and developer options.', 'altos'); ?></p>
    </div>
</div>

<div class="altos-tl-grid">
    <?php $page->render_loader_card($altos_loader); ?>

    <?php
    if (class_exists('ALTOS_Signed_Access_UI')) {
        ALTOS_Signed_Access_UI::render_tools_card();
    }
    ?>

    <section class="altos-card altos-tl-card" aria-labelledby="altos-tools-export">
        <h2 class="altos-title" id="altos-tools-export"><?php esc_html_e('Export rules', 'altos'); ?></h2>
        <fieldset class="altos-tl-export">
            <legend><?php esc_html_e('Include', 'altos'); ?></legend>
            <?php foreach ($altos_export as $altos_part) : ?>
                <label class="altos-tl-export__row">
                    <input type="checkbox" data-altos-export-group value="<?php echo esc_attr((string) $altos_part['id']); ?>"<?php echo !empty($altos_part['checked']) ? ' checked' : ''; ?>>
                    <span class="altos-tl-export__name"><?php echo esc_html((string) $altos_part['label']); ?></span>
                    <span class="altos-tl-export__count" data-altos-export-count="<?php echo esc_attr((string) $altos_part['id']); ?>"><?php echo esc_html((string) ($altos_part['countText'] ?? '')); ?></span>
                </label>
            <?php endforeach; ?>
        </fieldset>
        <button type="button" class="altos-tl-btn altos-tl-btn--lg" id="altos-tools-export-btn"><svg class="altos-tl-btn__icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M12 4v11M7 10l5 5 5-5M5 20h14"></path></svg><?php esc_html_e('Download altos-rules.json', 'altos'); ?></button>
        <p class="altos-tl-card__fine"><?php esc_html_e('Safe mode keys and administrator accounts are never exported.', 'altos'); ?></p>
    </section>

    <section class="altos-card altos-tl-card" aria-labelledby="altos-tools-import">
        <h2 class="altos-title" id="altos-tools-import"><?php esc_html_e('Import rules', 'altos'); ?></h2>
        <label class="altos-tl-drop" id="altos-tools-drop">
            <svg class="altos-tl-drop__icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M12 15V4M7 9l5-5 5 5M5 20h14"></path></svg>
            <span class="altos-tl-drop__title"><?php esc_html_e('Drop altos-rules.json here', 'altos'); ?></span>
            <span class="altos-tl-drop__text"><?php
            /* translators: %s: "choose a file" */
            printf(esc_html__('or %s – you’ll review every change before it’s applied', 'altos'), '<span class="altos-tl-drop__link">' . esc_html__('choose a file', 'altos') . '</span>'); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped parts
            ?></span>
            <input type="file" class="altos-sr" id="altos-tools-file" accept=".json,application/json">
        </label>
        <label class="altos-tl-check">
            <input type="checkbox" id="altos-tools-skip-unknown" checked>
            <span><?php esc_html_e('Match plugins by slug and skip ones that aren’t installed here (staging → production)', 'altos'); ?></span>
        </label>
        <div id="altos-tools-preview" aria-live="polite"></div>
        <?php $page->render_backup($altos_backup); ?>
    </section>
</div>

<section class="altos-card altos-tl-card altos-tl-log" aria-labelledby="altos-tools-log">
    <div class="altos-tl-log__head">
        <div class="altos-tl-log__titles">
            <h2 class="altos-title" id="altos-tools-log"><?php esc_html_e('Change log', 'altos'); ?></h2>
            <span class="altos-tl-card__desc"><?php
            echo esc_html(sprintf(
                /* translators: %d: number of days */
                __('Every rule change, who made it and from where. Kept for %d days.', 'altos'),
                defined('ALTOS_Change_Log::RETENTION_DAYS') ? (int) ALTOS_Change_Log::RETENTION_DAYS : 90
            ));
            ?></span>
        </div>
        <?php if (!empty($altos_changes['sources'])) : ?>
            <span class="altos-tl-select">
                <select id="altos-tools-log-filter" data-altos-log-filter aria-label="<?php esc_attr_e('Filter change log', 'altos'); ?>">
                    <option value=""><?php esc_html_e('All changes', 'altos'); ?></option>
                    <?php foreach ((array) $altos_changes['sources'] as $altos_source) : ?>
                        <option value="<?php echo esc_url((string) $altos_source['url']); ?>"><?php echo esc_html((string) $altos_source['label']); ?></option>
                    <?php endforeach; ?>
                </select>
                <svg class="altos-tl-select__chev" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M6 9l6 6 6-6"></path></svg>
            </span>
        <?php endif; ?>
    </div>
    <?php if (empty($altos_changes['installed']) || empty($altos_changes['rows'])) : ?>
        <p class="altos-tl-log__empty"><?php echo empty($altos_changes['installed']) ? esc_html__('The change log table is created on the next admin page load.', 'altos') : esc_html__('No changes recorded yet. Every change of rules and settings is recorded here.', 'altos'); ?></p>
    <?php else : ?>
        <div class="altos-tl-log__scroll">
            <div class="altos-tl-table" role="table" aria-labelledby="altos-tools-log">
                <div role="rowgroup">
                    <div class="altos-tl-tr altos-tl-tr--head" role="row">
                        <div role="columnheader"><?php esc_html_e('When', 'altos'); ?></div>
                        <div role="columnheader"><?php esc_html_e('Change', 'altos'); ?></div>
                        <div role="columnheader"><?php esc_html_e('By', 'altos'); ?></div>
                        <div role="columnheader"><span class="altos-sr"><?php esc_html_e('Undo', 'altos'); ?></span></div>
                    </div>
                </div>
                <div role="rowgroup">
                    <?php foreach ((array) $altos_changes['rows'] as $altos_row) :
                        $altos_id = (int) $altos_row['id'];
                        $altos_what = (string) ($altos_row['summary'] ?? $altos_row['label']);
                        $altos_by = array_filter([(string) $altos_row['user'], (string) ($altos_row['area'] ?? $altos_row['sourceLabel'])], 'strlen');
                        $altos_when = (string) ($altos_row['whenShort'] ?? '') !== '' ? (string) $altos_row['whenShort'] : (string) $altos_row['when'];
                        ?>
                        <div class="altos-tl-tr" role="row">
                            <div role="cell" class="altos-tl-td--when" title="<?php echo esc_attr((string) $altos_row['when']); ?>"><?php echo esc_html($altos_when); ?></div>
                            <div role="cell" title="<?php echo esc_attr((string) $altos_row['option']); ?>"><?php echo esc_html($altos_what); ?><?php if ((int) $altos_row['undoneBy'] > 0) : ?> <span class="altos-tl-muted">(<?php esc_html_e('undone', 'altos'); ?>)</span><?php endif; ?></div>
                            <div role="cell" class="altos-tl-td--by"><?php echo esc_html(implode(', ', $altos_by)); ?></div>
                            <div role="cell" class="altos-tl-td--undo">
                                <?php if (!empty($altos_row['canUndo'])) : ?>
                                    <button type="button" class="altos-tl-btn altos-tl-btn--row" data-altos-undo="<?php echo esc_attr((string) $altos_id); ?>" aria-label="<?php
                                    /* translators: 1: change description, 2: change log entry number */
                                    echo esc_attr(sprintf(__('Undo %1$s (#%2$d)', 'altos'), $altos_what, $altos_id));
                                    ?>"><?php esc_html_e('Undo', 'altos'); ?></button>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    <?php endif; ?>
    <?php if (!empty($altos_changes['url'])) : ?>
        <div class="altos-tl-log__foot"><a href="<?php echo esc_url((string) $altos_changes['url']); ?>"><?php esc_html_e('Open the full change log', 'altos'); ?></a></div>
    <?php endif; ?>
</section>

<div class="altos-tl-grid">
    <section class="altos-card altos-tl-card altos-tl-devcard" aria-labelledby="altos-tools-dev">
        <div class="altos-tl-devcard__head"><h2 class="altos-title" id="altos-tools-dev"><?php esc_html_e('Developer', 'altos'); ?></h2></div>
        <ul class="altos-tl-devlist">
            <?php
            $altos_dev_row(
                __('Admin bar menu', 'altos'),
                __('ALTOS item in the toolbar with this screen’s stats', 'altos'),
                $altos_dev_switch('altos-feature-admin-bar', __('Admin bar menu', 'altos'), !empty($altos_features['admin_bar_menu']), 'feature_admin_bar_menu'),
                'altos-feature-admin-bar-d'
            );
            $altos_dev_row(
                __('Quick panel', 'altos'),
                __('Side drawer to change rules on any admin screen', 'altos'),
                $altos_dev_switch('altos-feature-quick-panel', __('Quick panel', 'altos'), !empty($altos_features['quick_panel']), 'feature_quick_panel'),
                'altos-feature-quick-panel-d'
            );
            $altos_abilities_api = function_exists('wp_register_ability') && function_exists('wp_register_ability_category');
            $altos_dev_row(
                __('AI abilities', 'altos'),
                __('Lets AI assistants and MCP clients of administrators read ALTOS and change rules after a preview (WordPress Abilities API)', 'altos'),
                $altos_abilities_api
                    ? $altos_dev_switch('altos-feature-ai', __('AI abilities', 'altos'), !empty($altos_features['ai_abilities']), 'feature_ai_abilities')
                    : $altos_dev_switch('altos-feature-ai', __('AI abilities', 'altos'), false, '', __('Needs WordPress 6.9 or newer (Abilities API).', 'altos')),
                'altos-feature-ai-d'
            );
            $altos_dev_row(
                __('Debug log', 'altos'),
                __('Writes every loading decision to debug.log', 'altos'),
                $altos_dev_switch('altos-feature-debug', __('Debug log', 'altos'), false, '', __('Not available yet in this version.', 'altos')),
                'altos-feature-debug-d'
            );
            $altos_dev_row(
                __('Rule cache', 'altos'),
                $altos_object_cache
                    ? __('Persistent object cache detected, cleared on every rule change', 'altos')
                    : __('No persistent object cache, rules are read from the database', 'altos'),
                '<span class="altos-tl-dev__off"' . ($altos_object_cache ? '' : ' title="' . esc_attr__('Nothing to clear without a persistent object cache.', 'altos') . '"') . '>'
                    . '<button type="button" class="altos-tl-btn altos-tl-btn--sm" id="altos-tools-cache" aria-describedby="altos-tools-cache-d"' . ($altos_object_cache ? '' : ' disabled') . '>' . esc_html__('Clear now', 'altos') . '</button></span>',
                'altos-tools-cache-d'
            );
            ?>
        </ul>
    </section>

    <section class="altos-card altos-tl-card altos-tl-danger" aria-labelledby="altos-tools-danger-h">
        <h2 class="altos-title" id="altos-tools-danger-h"><?php esc_html_e('Danger zone', 'altos'); ?></h2>
        <div class="altos-tl-danger__row">
            <span class="altos-tl-danger__text">
                <span class="altos-tl-danger__name" id="altos-tools-reset-rules-t"><?php esc_html_e('Reset all rules', 'altos'); ?></span>
                <span class="altos-tl-danger__desc" id="altos-tools-reset-rules-d"><?php esc_html_e('Removes every rule and condition. Measurements and the change log stay.', 'altos'); ?></span>
            </span>
            <button type="button" class="altos-tl-btn altos-tl-btn--danger" id="altos-tools-reset-rules" aria-describedby="altos-tools-reset-rules-d"><?php esc_html_e('Reset all rules…', 'altos'); ?></button>
        </div>
        <div class="altos-tl-danger__row">
            <span class="altos-tl-danger__text">
                <span class="altos-tl-danger__name" id="altos-tools-reset-data-t"><?php esc_html_e('Delete measurements', 'altos'); ?></span>
                <span class="altos-tl-danger__desc" id="altos-tools-reset-data-d" data-altos-samples title="<?php echo esc_attr(sprintf((string) ($data['text']['samples'] ?? '%d'), $altos_samples)); ?>"><?php esc_html_e('Clears samples and suggestions. Automatic mode starts over.', 'altos'); ?></span>
            </span>
            <button type="button" class="altos-tl-btn altos-tl-btn--danger" id="altos-tools-reset-data" aria-describedby="altos-tools-reset-data-d" aria-label="<?php esc_attr_e('Delete measurements', 'altos'); ?>"><?php esc_html_e('Delete…', 'altos'); ?></button>
        </div>
    </section>
</div>
