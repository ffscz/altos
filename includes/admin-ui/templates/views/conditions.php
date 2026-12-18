<?php
/**
 * ALTOS view: Rules > Conditions. Rendered by ALTOS_Page_Conditions (includes/admin-ui/pages/page-conditions.php).
 * Variables from ALTOS_UI_Page::render(): $page, $data, $section, $mode.
 */

if (!defined('ABSPATH')) {
    exit;
}

$altos_rules = isset($data['rules']) && is_array($data['rules']) ? $data['rules'] : [];
$altos_plugins = isset($data['plugins']) && is_array($data['plugins']) ? $data['plugins'] : [];
$altos_roles = isset($data['roles']) && is_array($data['roles']) ? $data['roles'] : [];
$altos_defer_on = !empty($data['deferAvailable']);
$altos_steps = [
    [__('Request type', 'altos'), __('AJAX, REST, Cron and CLI use their own lists', 'altos')],
    [__('Screen or page type', 'altos'), __('Global → group → screen, most specific wins', 'altos')],
    [__('Conditions', 'altos'), __('Device, login state, role or user can change the result', 'altos')],
    [__('Safety guards', 'altos'), __('Dependencies and protected plugins always win', 'altos')],
];
$altos_chev = static function (int $size): string {
    return '<svg class="altos-cond-chev" aria-hidden="true" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"></path></svg>';
};
?>
<div class="altos-head altos-cond-head">
    <div>
        <h1><?php esc_html_e('Conditions', 'altos'); ?></h1>
        <p><?php esc_html_e('Change a rule only for some requests – by device, login state, role or one specific administrator. Conditions sit on top of your screen and page-type rules.', 'altos'); ?></p>
    </div>
</div>

<section class="altos-card altos-cond-card altos-cond-order" aria-labelledby="altos-cond-order-title">
    <h2 class="altos-title" id="altos-cond-order-title"><?php esc_html_e('How ALTOS decides what loads', 'altos'); ?></h2>
    <ol class="altos-cond-steps">
        <?php foreach ($altos_steps as $altos_i => $altos_step) : ?>
            <li<?php echo $altos_i === 2 ? ' aria-current="step"' : ''; ?>>
                <span class="altos-cond-step-num" aria-hidden="true"><?php echo esc_html((string) ($altos_i + 1)); ?></span>
                <span class="altos-cond-step-text"><span class="altos-cond-step-name"><?php echo esc_html($altos_step[0]); ?><?php if ($altos_i === 2) : ?> <span class="altos-cond-step-here"><?php esc_html_e('This page', 'altos'); ?></span><?php endif; ?></span><span class="altos-cond-step-desc"><?php echo esc_html($altos_step[1]); ?></span></span>
            </li>
        <?php endforeach; ?>
    </ol>
</section>

<div class="altos-cond-layout">
    <div class="altos-cond-main">
        <div class="altos-cond-warn" role="note">
            <svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3.5l9 16H3zM12 10v4M12 17v.5"></path></svg>
            <span><?php esc_html_e('Conditions read the login cookie without verifying its signature. They are a speed tool – never use them to hide a plugin from someone for security reasons.', 'altos'); ?></span>
        </div>
        <section class="altos-card altos-cond-card" id="altos-cond-list" aria-labelledby="altos-cond-list-title">
            <?php $page->render_list($altos_rules, $altos_roles); ?>
        </section>
    </div>

    <section class="altos-card altos-cond-card altos-cond-formcard" aria-labelledby="altos-cond-form-title">
        <div class="altos-cond-formhead"><h2 class="altos-title" id="altos-cond-form-title" tabindex="-1"><?php esc_html_e('New condition', 'altos'); ?></h2></div>
        <form id="altos-cond-form" class="altos-cond-form" novalidate>
            <fieldset class="altos-cond-group">
                <legend><?php esc_html_e('Then', 'altos'); ?></legend>
                <div class="altos-cond-then-seg" id="altos-cond-then" role="radiogroup" aria-label="<?php esc_attr_e('Action', 'altos'); ?>">
                    <button type="button" role="radio" aria-checked="false" tabindex="-1" data-altos-value="enable" aria-disabled="true" title="<?php esc_attr_e('Conditions cannot load a blocked plugin yet. They can Block or Defer a plugin.', 'altos'); ?>"><?php esc_html_e('Enable', 'altos'); ?></button>
                    <button type="button" role="radio" aria-checked="false" tabindex="-1" data-altos-value="defer" aria-describedby="altos-cond-defer-note"<?php echo $altos_defer_on ? '' : ' aria-disabled="true"'; ?> title="<?php echo $altos_defer_on ? esc_attr__('Defer loads the plugin late, after the other plugins, on admin screens only. Its startup code still runs.', 'altos') : esc_attr__('Defer needs the admin fixes. Turn them on in Settings to use it.', 'altos'); ?>"><?php esc_html_e('Defer', 'altos'); ?></button>
                    <button type="button" role="radio" aria-checked="true" tabindex="0" data-altos-value="block"><?php esc_html_e('Block', 'altos'); ?></button>
                </div>
                <span class="altos-sr" id="altos-cond-defer-note"><?php
                if ($altos_defer_on) {
                    esc_html_e('Defer loads the plugin late, after the other plugins, on admin screens only. Its startup code still runs.', 'altos');
                } else {
                    esc_html_e('Defer needs the admin fixes. Turn them on in Settings to use it.', 'altos');
                }
                ?></span>
            </fieldset>

            <label class="altos-cond-label" for="altos-cond-plugin"><?php esc_html_e('Plugin', 'altos'); ?>
                <span class="altos-cond-select">
                    <select id="altos-cond-plugin" name="plugin" required aria-describedby="altos-cond-plugin-error">
                        <option value=""><?php esc_html_e('Choose a plugin', 'altos'); ?></option>
                        <?php foreach ($altos_plugins as $altos_plugin) : ?>
                            <option value="<?php echo esc_attr((string) $altos_plugin['file']); ?>"><?php
                                echo esc_html((string) $altos_plugin['name'] . (empty($altos_plugin['active']) ? ' (' . __('inactive', 'altos') . ')' : ''));
                            ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php echo $altos_chev(16); // phpcs:ignore WordPress.Security.EscapeOutput -- static icon ?>
                </span>
            </label>
            <p class="altos-cond-error" id="altos-cond-plugin-error" hidden></p>

            <fieldset class="altos-cond-group">
                <legend><?php esc_html_e('Where', 'altos'); ?></legend>
                <div class="altos-cond-where">
                    <span class="altos-cond-select">
                        <select id="altos-cond-scope" name="scope" aria-label="<?php esc_attr_e('Area', 'altos'); ?>">
                            <option value="frontend"><?php esc_html_e('Frontend', 'altos'); ?></option>
                            <option value="admin"><?php esc_html_e('Admin', 'altos'); ?></option>
                            <option value="both"><?php esc_html_e('Admin and frontend', 'altos'); ?></option>
                        </select>
                        <?php echo $altos_chev(16); // phpcs:ignore WordPress.Security.EscapeOutput -- static icon ?>
                    </span>
                    <span class="altos-cond-select">
                        <select id="altos-cond-scope-detail" name="scope_detail" aria-label="<?php esc_attr_e('Scope', 'altos'); ?>" title="<?php esc_attr_e('A condition applies to the whole area for now, not to single page types or screens.', 'altos'); ?>">
                            <option value="all"><?php esc_html_e('All page types', 'altos'); ?></option>
                        </select>
                        <?php echo $altos_chev(16); // phpcs:ignore WordPress.Security.EscapeOutput -- static icon ?>
                    </span>
                </div>
            </fieldset>

            <fieldset class="altos-cond-group">
                <legend><?php esc_html_e('When', 'altos'); ?></legend>
                <div class="altos-cond-clauses" id="altos-cond-clauses">
                    <div class="altos-cond-clause" data-altos-clause>
                        <span class="altos-cond-select altos-cond-select--sm">
                            <select name="clause_type" aria-label="<?php esc_attr_e('Condition type', 'altos'); ?>">
                                <option value="device"><?php esc_html_e('Device', 'altos'); ?></option>
                                <option value="login"><?php esc_html_e('Login state', 'altos'); ?></option>
                                <option value="role"><?php esc_html_e('Role', 'altos'); ?></option>
                                <option value="user"><?php esc_html_e('User', 'altos'); ?></option>
                            </select>
                            <?php echo $altos_chev(14); // phpcs:ignore WordPress.Security.EscapeOutput -- static icon ?>
                        </span>
                        <span class="altos-cond-select altos-cond-select--sm">
                            <select name="clause_op" aria-label="<?php esc_attr_e('Operator', 'altos'); ?>">
                                <option value="is"><?php esc_html_e('is', 'altos'); ?></option>
                                <option value="not" disabled title="<?php esc_attr_e('Conditions can only match a value for now, not exclude one.', 'altos'); ?>"><?php esc_html_e('is not', 'altos'); ?></option>
                            </select>
                            <?php echo $altos_chev(14); // phpcs:ignore WordPress.Security.EscapeOutput -- static icon ?>
                        </span>
                        <span class="altos-cond-select altos-cond-select--sm">
                            <select name="clause_value" aria-label="<?php esc_attr_e('Value', 'altos'); ?>">
                                <option value="mobile"><?php esc_html_e('Mobile', 'altos'); ?></option>
                            </select>
                            <?php echo $altos_chev(14); // phpcs:ignore WordPress.Security.EscapeOutput -- static icon ?>
                        </span>
                    </div>
                </div>
                <button type="button" class="altos-cond-and" id="altos-cond-and">
                    <svg aria-hidden="true" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M12 5v14M5 12h14"></path></svg>
                    <?php esc_html_e('Add condition', 'altos'); ?>
                </button>
            </fieldset>

            <div class="altos-cond-preview">
                <span class="altos-cond-preview__label"><?php esc_html_e('Reads as', 'altos'); ?></span>
                <p id="altos-cond-preview" aria-live="polite"><?php esc_html_e('Choose a plugin to see the condition as a sentence.', 'altos'); ?></p>
                <span class="altos-cond-preview__sub" id="altos-cond-preview-sub" hidden></span>
            </div>

            <div class="altos-cond-buttons">
                <button type="button" class="altos-cond-cancel" id="altos-cond-cancel"><?php esc_html_e('Cancel', 'altos'); ?></button>
                <button type="submit" class="altos-cond-submit" id="altos-cond-submit"><?php esc_html_e('Create condition', 'altos'); ?></button>
            </div>
        </form>
    </section>
</div>
