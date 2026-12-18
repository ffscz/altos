<?php
/**
 * ALTOS view: Rules / Assets. Rendered by ALTOS_Page_Assets (includes/admin-ui/pages/page-assets.php).
 * The asset table is built by assets/ui/view-assets.js from the view model.
 * Variables from ALTOS_UI_Page::render(): $page, $data, $section, $mode.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (empty($data['available'])) {
    ALTOS_UI_Components::card_open('altos-as-rules', __('Assets', 'altos'));
    ALTOS_UI_Components::empty_state(
        __('The frontend optimizer is not available', 'altos'),
        __('Asset rules cannot be edited right now.', 'altos')
    );
    ALTOS_UI_Components::card_close();
    return;
}

$altos_contexts = isset($data['contexts']) && is_array($data['contexts']) ? $data['contexts'] : [];
$altos_initial = isset($data['initialContext']) ? (string) $data['initialContext'] : '';
$altos_audit_on = !empty($data['auditOn']);
$altos_minutes = max(1, (int) round(((int) ($data['interval'] ?? 600)) / 60));
$altos_any_audit = false;
foreach ($altos_contexts as $altos_c) {
    $altos_any_audit = $altos_any_audit || !empty($altos_c['audited']);
}
if ($altos_initial === '') {
    // First page type with recorded assets, else all page types.
    $altos_initial = '_global';
    foreach ($altos_contexts as $altos_c) {
        if (!empty($altos_c['audited'])) {
            $altos_initial = (string) $altos_c['id'];
            break;
        }
    }
}
?>
<div class="altos-head">
    <div>
        <h1><?php esc_html_e('Assets', 'altos'); ?></h1>
        <p><?php esc_html_e('Stop scripts and styles from loading, or load scripts later, per page type. The list comes from the asset audit of real visits.', 'altos'); ?></p>
    </div>
</div>
<?php
ALTOS_UI_Components::notice(
    esc_html__('Visitors get these rules on their next page load, also while plugin filtering is off. Some assets always load as they are: jQuery, WordPress core, ALTOS, WooCommerce assets on cart, checkout and account pages, and every asset another loaded asset needs.', 'altos'),
    'info'
);

// -- Asset audit ----------------------------------------------------------------------------------
if (!empty($data['saveSettings'])) {
    ALTOS_UI_Components::card_open(
        'altos-as-audit',
        __('Asset audit', 'altos'),
        sprintf(
            /* translators: %d: minutes */
            __('Records which scripts and styles each page type loads for signed-out visitors, for a day after this page was last opened, so visits write nothing the rest of the time. Each page type is checked at most every %d minutes, bots and signed-in users are skipped.', 'altos'),
            $altos_minutes
        )
    );
    ALTOS_UI_Components::switch_row([
        'id' => 'altos-as-audit-switch',
        'title' => __('Record assets of public pages', 'altos'),
        'description' => __('Turn it on, then open a few public pages in a private window. You can turn it off again once the list is complete.', 'altos'),
        'checked' => $altos_audit_on,
        'data' => ['altos-key' => 'audit'],
    ]);
    ALTOS_UI_Components::card_close();
}

// -- Assets by page type --------------------------------------------------------------------------
ALTOS_UI_Components::card_open(
    'altos-as-rules',
    __('Assets by page type', 'altos'),
    __('Rules on All page types apply everywhere, a page type adds its own. Dequeue stops an asset, Defer and Async load a script without blocking the page.', 'altos')
);
if (!$altos_any_audit && !$altos_audit_on) {
    ALTOS_UI_Components::empty_state(
        __('No assets recorded yet', 'altos'),
        __('Turn on the asset audit above, save, then visit a few public pages while signed out.', 'altos')
    );
} elseif (!$altos_any_audit) {
    ALTOS_UI_Components::empty_state(
        __('No assets recorded yet', 'altos'),
        __('The audit is on. Open a few public pages in a private window (signed out), then reload this page.', 'altos')
    );
}
?>
<div class="altos-as-tools">
    <label class="altos-as-ctx">
        <span class="altos-small altos-muted"><?php esc_html_e('Page type', 'altos'); ?></span>
        <select id="altos-as-ctx" class="altos-field">
            <option value="_global"<?php selected($altos_initial, '_global'); ?>><?php esc_html_e('All page types', 'altos'); ?></option>
            <?php foreach ($altos_contexts as $altos_c) : ?>
                <option value="<?php echo esc_attr((string) $altos_c['id']); ?>"<?php selected($altos_initial, (string) $altos_c['id']); ?>>
                    <?php echo esc_html(!empty($altos_c['audited']) ? (string) $altos_c['label'] : sprintf(/* translators: %s: page type */ __('%s (not recorded)', 'altos'), (string) $altos_c['label'])); ?>
                </option>
            <?php endforeach; ?>
        </select>
    </label>
    <div class="altos-seg" role="group" aria-label="<?php esc_attr_e('Asset type', 'altos'); ?>" id="altos-as-type">
        <button type="button" data-as-type="all" aria-pressed="true"><?php esc_html_e('All', 'altos'); ?></button>
        <button type="button" data-as-type="s" aria-pressed="false"><?php esc_html_e('Scripts', 'altos'); ?></button>
        <button type="button" data-as-type="c" aria-pressed="false"><?php esc_html_e('Styles', 'altos'); ?></button>
    </div>
    <label class="altos-search altos-as-search">
        <?php echo ALTOS_UI_Icons::icon('search'); // phpcs:ignore WordPress.Security.EscapeOutput -- static icon ?>
        <input type="search" id="altos-as-q" aria-label="<?php esc_attr_e('Filter assets', 'altos'); ?>" placeholder="<?php esc_attr_e('Filter assets', 'altos'); ?>">
    </label>
</div>
<p class="altos-as-meta altos-small altos-muted" id="altos-as-meta" aria-live="polite"></p>
<div class="altos-table altos-as-table" role="table" aria-labelledby="altos-as-rules" id="altos-as-table">
    <div role="rowgroup">
        <div class="altos-tr altos-tr--head" role="row">
            <div role="columnheader"><?php esc_html_e('Asset', 'altos'); ?></div>
            <div class="altos-cells">
                <div role="columnheader"><?php esc_html_e('From', 'altos'); ?></div>
                <div role="columnheader"><?php esc_html_e('Dependencies', 'altos'); ?></div>
            </div>
            <div role="columnheader"><?php esc_html_e('Rule', 'altos'); ?></div>
        </div>
    </div>
    <div role="rowgroup" id="altos-as-rows"></div>
</div>
<p class="altos-as-none altos-muted" id="altos-as-none" hidden></p>
<?php
ALTOS_UI_Components::card_close();
