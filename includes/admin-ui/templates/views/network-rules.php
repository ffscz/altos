<?php
/**
 * Network Admin > ALTOS > Network rules: default rules of every site of the network, one target (Global, a group or
 * a screen) at a time. A rule of a site wins over them. Saved by view-network.js (action altos_network_save).
 * Variables from templates/network.php: $data, $section.
 */

if (!defined('ABSPATH')) {
    exit;
}

$altos_r = (array) ($data['rules'] ?? []);
$altos_key = (string) ($altos_r['key'] ?? ALTOS_Page_Admin_Screens::GLOBAL_KEY);
$altos_target = (array) ($altos_r['target'] ?? []);
$altos_targets = (array) ($altos_r['targets'] ?? []);
$altos_rows = (array) ($altos_r['plugins'] ?? []);
$altos_count = (int) ($altos_r['count'] ?? 0);
$altos_type = (string) ($altos_target['type'] ?? 'global');
?>
<div class="altos-head">
    <div>
        <h1><?php esc_html_e('Network rules', 'altos'); ?></h1>
        <p><?php esc_html_e('Default rules for the admin screens of every site of the network. A rule a site sets itself, on a screen, a group or Global, wins over them.', 'altos'); ?></p>
    </div>
</div>

<?php
ALTOS_UI_Components::notice(
    esc_html__('Network rules apply under the rules of each site and only in wp-admin; the frontend, AJAX and REST of the sites keep their own settings. A site shows such a rule as Default with the source Network.', 'altos')
    . '<br>' . esc_html__('The lock next to a rule enforces it on every site: it then applies before the rules of the sites, and a site cannot change it.', 'altos'),
    'info'
);
if (!ALTOS_Multisite::network_active(ALTOS_Multisite::plugin())) {
    ALTOS_UI_Components::notice(
        esc_html__('ALTOS is not network active, so the sites do not use these rules now. They apply again after Network Activate in Network Admin > Plugins.', 'altos'),
        'warn'
    );
}
?>

<section class="altos-card altos-nw-scope" aria-labelledby="altos-nw-scope-h">
    <div class="altos-nw-scope__row">
        <div class="altos-nw-scope__text">
            <h2 class="altos-title" id="altos-nw-scope-h"><label for="altos-nw-scope"><?php esc_html_e('Applies to', 'altos'); ?></label></h2>
            <p class="altos-small altos-muted"><?php
                echo esc_html(sprintf(
                    /* translators: %s: number of rules */
                    _n('%s network rule in total.', '%s network rules in total.', $altos_count, 'altos'),
                    number_format_i18n($altos_count)
                ));
                if ($altos_type === 'screen' && (string) ($altos_target['path'] ?? '') !== '') {
                    echo ' ';
                    echo esc_html(sprintf(/* translators: %s: admin address like edit.php */ __('Screen: %s', 'altos'), (string) $altos_target['path']));
                }
            ?></p>
        </div>
        <select class="altos-field" id="altos-nw-scope" data-altos-scope-url="<?php echo esc_url(ALTOS_Network_Admin::url('rules')); ?>">
            <?php
            $altos_open = false;
            foreach ($altos_targets as $altos_tkey => $altos_t) {
                $altos_t = (array) $altos_t;
                if ($altos_t['type'] === 'group') {
                    if ($altos_open) {
                        echo '</optgroup>';
                    }
                    echo '<optgroup label="' . esc_attr((string) $altos_t['label']) . '">';
                    $altos_open = true;
                    $altos_text = sprintf(/* translators: %s: group of screens */ __('All of %s', 'altos'), (string) $altos_t['label']);
                } else {
                    $altos_text = (string) $altos_t['label'];
                }
                printf(
                    '<option value="%1$s"%2$s>%3$s</option>',
                    esc_attr((string) $altos_tkey),
                    selected((string) $altos_tkey, $altos_key, false),
                    esc_html($altos_text)
                );
            }
            if ($altos_open) {
                echo '</optgroup>';
            }
            ?>
        </select>
    </div>
</section>

<?php
ALTOS_UI_Components::card_open(
    'altos-nw-rules',
    (string) ($altos_target['label'] ?? __('Global', 'altos')),
    $altos_type === 'global'
        ? __('Every admin screen of every site, unless a group, a screen or the site itself says otherwise.', 'altos')
        : ($altos_type === 'group'
            ? __('Every screen of this group on every site; Default takes the network Global rule.', 'altos')
            : __('This screen on every site; Default takes the network rule of its group, then Global.', 'altos'))
);
if (!empty($altos_target['always_all'])) {
    ALTOS_UI_Components::empty_state(__('No rules here', 'altos'), __('Every plugin always loads on this screen, so it has no rules.', 'altos'));
} elseif (!$altos_rows) {
    ALTOS_UI_Components::empty_state(__('No plugins', 'altos'), __('No plugin is installed in this network besides ALTOS.', 'altos'));
} else {
    ?>
    <div class="altos-table altos-table--sub altos-nw-rules" role="table" aria-labelledby="altos-nw-rules">
        <div role="rowgroup">
            <div class="altos-tr altos-tr--head" role="row">
                <div role="columnheader"><?php esc_html_e('Plugin', 'altos'); ?></div>
                <div class="altos-cells"><div role="columnheader"><?php esc_html_e('Source', 'altos'); ?></div></div>
                <div role="columnheader"><?php esc_html_e('Rule', 'altos'); ?></div>
            </div>
        </div>
        <div role="rowgroup">
            <?php foreach ($altos_rows as $altos_row) :
                $altos_row = (array) $altos_row;
                $altos_file = (string) $altos_row['file'];
                $altos_own = (string) $altos_row['own'];
                $altos_inh = (array) $altos_row['inherited'];
                $altos_inh_label = (string) ($altos_inh['label'] ?? '');
                $altos_locked_from = (string) ($altos_row['lockedFrom'] ?? '');
                $altos_slug = dirname($altos_file) !== '.' ? dirname($altos_file) : $altos_file;
                ?>
                <div class="altos-tr" role="row" data-altos-row data-altos-nw-plugin="<?php echo esc_attr($altos_file); ?>">
                    <div role="cell" class="altos-nw-site">
                        <span class="altos-strong altos-trunc"><?php echo esc_html((string) $altos_row['name']); ?></span>
                        <span class="altos-small altos-muted altos-trunc altos-mono"><?php echo esc_html($altos_slug); ?></span>
                    </div>
                    <div class="altos-cells">
                        <div role="cell" class="altos-nw-src">
                            <?php
                            if (!empty($altos_row['protected'])) {
                                echo '<span class="altos-small altos-muted">' . esc_html__('Always loads', 'altos') . '</span>';
                            } else {
                                // Both sources are printed, the page script shows the one of the pressed state.
                                echo '<span data-altos-nw-src="own"' . ($altos_own === 'default' ? ' hidden' : '') . '>';
                                ALTOS_UI_Components::source_badge('override', __('Network rule', 'altos'));
                                echo '</span><span data-altos-nw-src="default"' . ($altos_own === 'default' ? '' : ' hidden') . '>';
                                if ($altos_inh_label !== '') {
                                    /* translators: %s: Global or a group of screens */
                                    ALTOS_UI_Components::source_badge('inherited', sprintf(__('Inherited: %s', 'altos'), $altos_inh_label));
                                } else {
                                    echo '<span class="altos-small altos-muted">' . esc_html__('No rule, loads', 'altos') . '</span>';
                                }
                                echo '</span>';
                                if ($altos_locked_from !== '' && empty($altos_row['locked'])) {
                                    echo '<span class="altos-small altos-muted altos-nw-locked-from" title="' . esc_attr__('This locked rule applies on every site before the rule of this target.', 'altos') . '">'
                                        . ALTOS_UI_Icons::icon('lock') // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.
                                        /* translators: %s: Global or a group of screens */
                                        . esc_html(sprintf(__('Locked on %s', 'altos'), $altos_locked_from)) . '</span>';
                                }
                            }
                            ?>
                        </div>
                    </div>
                    <div role="cell" class="end">
                        <?php
                        if (!empty($altos_row['protected'])) {
                            ALTOS_UI_Components::rule_state($altos_file, $altos_own, ['protected' => true]);
                        } else {
                            $altos_no_rule = $altos_own === 'default';
                            $altos_lock_on = __('Enforce on every site: the sites cannot change this rule.', 'altos');
                            $altos_lock_off = __('Set a rule first, then it can be enforced on every site.', 'altos');
                            echo '<div class="altos-nw-rule">';
                            ALTOS_UI_Components::rule_state($altos_file, $altos_own, [
                                'label' => (string) $altos_row['name'],
                                'inherited' => (string) ($altos_inh['state'] ?? 'enabled'),
                                'inherited_from' => $altos_inh_label !== '' ? $altos_inh_label : __('no rule', 'altos'),
                                'defer_disabled' => empty($altos_row['deferOk']),
                            ]);
                            printf(
                                '<label class="altos-nw-lock" title="%1$s" data-altos-title-on="%2$s" data-altos-title-off="%3$s"><input type="checkbox" class="altos-sr" data-altos-key="%4$s" aria-label="%5$s"%6$s%7$s>%8$s</label>',
                                esc_attr($altos_no_rule ? $altos_lock_off : $altos_lock_on),
                                esc_attr($altos_lock_on),
                                esc_attr($altos_lock_off),
                                esc_attr('lock:' . $altos_file),
                                /* translators: %s: plugin name */
                                esc_attr(sprintf(__('Enforce the rule of %s on every site', 'altos'), (string) $altos_row['name'])),
                                !empty($altos_row['locked']) ? ' checked' : '',
                                $altos_no_rule ? ' disabled' : '',
                                ALTOS_UI_Icons::icon('lock') // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.
                            );
                            echo '</div>';
                        }
                        ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php
}
ALTOS_UI_Components::card_close();

?>
<div class="altos-tl-grid altos-nw-transfer">
    <section class="altos-card altos-tl-card" aria-labelledby="altos-nw-export-h">
        <h2 class="altos-title" id="altos-nw-export-h"><?php esc_html_e('Export network rules', 'altos'); ?></h2>
        <p class="altos-tl-card__desc"><?php esc_html_e('An ALTOS rules file with the admin screen rules of the network. Imported on a site, it becomes the own rules of that site.', 'altos'); ?></p>
        <button type="button" class="altos-tl-btn altos-tl-btn--lg" id="altos-nw-export"<?php echo $altos_count > 0 ? '' : ' disabled title="' . esc_attr__('There are no network rules to export yet.', 'altos') . '"'; ?>><svg class="altos-tl-btn__icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M12 4v11M7 10l5 5 5-5M5 20h14"></path></svg><?php esc_html_e('Download altos-network-rules.json', 'altos'); ?></button>
        <p class="altos-tl-card__fine"><?php esc_html_e('A site export does not contain the network rules.', 'altos'); ?></p>
    </section>
    <section class="altos-card altos-tl-card" aria-labelledby="altos-nw-import-h">
        <h2 class="altos-title" id="altos-nw-import-h"><?php esc_html_e('Import network rules', 'altos'); ?></h2>
        <label class="altos-tl-drop" id="altos-nw-drop">
            <svg class="altos-tl-drop__icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M12 15V4M7 9l5-5 5 5M5 20h14"></path></svg>
            <span class="altos-tl-drop__title"><?php esc_html_e('Choose an ALTOS rules file', 'altos'); ?></span>
            <span class="altos-tl-drop__text"><?php esc_html_e('Admin screen rules of a network or a site export replace all network rules after you confirm.', 'altos'); ?></span>
            <input type="file" class="altos-sr" id="altos-nw-import-file" accept=".json,application/json">
        </label>
        <p class="altos-tl-card__fine"><?php esc_html_e('Rules of plugins not installed in this network are skipped. The change log of the main site keeps the previous rules for Undo.', 'altos'); ?></p>
    </section>
</div>
<?php
