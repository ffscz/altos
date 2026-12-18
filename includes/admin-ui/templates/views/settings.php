<?php
/**
 * ALTOS view: Settings. Rendered by ALTOS_Page_Settings (includes/admin-ui/pages/page-settings.php).
 * Variables from ALTOS_UI_Page::render(): $page, $data, $section, $mode.
 */

if (!defined('ABSPATH')) {
    exit;
}

$altos_fixes = isset($data['fixes']) && is_array($data['fixes']) ? $data['fixes'] : [];
?>
<div class="altos-head">
    <div>
        <h1><?php esc_html_e('Settings', 'altos'); ?></h1>
        <p><?php esc_html_e('Admin filtering, rule logic fixes and the interface mode of your account.', 'altos'); ?></p>
    </div>
</div>
<?php

ALTOS_UI_Components::card_open(
    'altos-settings-filtering',
    __('Admin filtering', 'altos'),
    __('The main switch of ALTOS in the admin. Your rules stay saved when you turn it off.', 'altos')
);
ALTOS_UI_Components::switch_row([
    'id' => 'altos-admin-filtering',
    'title' => __('Speed up the admin', 'altos'),
    'description' => __('Skips plugins an admin screen does not need, by your rules. When it is off, every plugin loads on admin screens, admin AJAX and REST requests. The website and scheduled tasks are not affected.', 'altos'),
    'checked' => !array_key_exists('adminFiltering', $data) || !empty($data['adminFiltering']),
    'data' => [
        'altos-key' => 'admin_filtering',
        'altos-confirm' => 'off',
        'altos-confirm-title' => __('Stop speeding up the admin?', 'altos'),
        'altos-confirm-text' => __('Every plugin will load on every admin screen again. Your rules stay saved and apply again when you turn this back on.', 'altos'),
        'altos-confirm-button' => __('Turn off', 'altos'),
    ],
]);
ALTOS_UI_Components::card_close();

ALTOS_UI_Components::card_open(
    'altos-settings-fixes',
    __('Logic fixes', 'altos'),
    __('Corrected rule logic of ALTOS 2.0. Sites updated from an older version keep the old behaviour until you turn the fixes on.', 'altos')
);
ALTOS_UI_Components::switch_row([
    'id' => 'altos-fix-admin',
    'title' => __('Admin fixes', 'altos'),
    'description' => __('Admin screens get one consistent screen key, so a rule set for a screen applies to every URL of that screen. Plugins with the Defer rule are then really loaded later, until now Defer worked like Block.', 'altos'),
    'checked' => !empty($altos_fixes['admin']),
    'data' => [
        'altos-key' => 'fix_admin',
        'altos-confirm' => 'on',
        'altos-confirm-title' => __('Turn on the admin fixes?', 'altos'),
        'altos-confirm-text' => __('Plugins with the Defer rule will start loading on the screens where they were blocked until now. Check those screens after saving.', 'altos'),
        'altos-confirm-button' => __('Turn on', 'altos'),
    ],
]);
ALTOS_UI_Components::switch_row([
    'id' => 'altos-fix-frontend',
    'title' => __('Frontend fixes', 'altos'),
    'description' => __('Only a signed-in administrator skips frontend filtering, not every visitor with a login cookie. Enable or Block on a page type always wins over the Default column. Rules for posts, pages, archives and single pages apply as soon as plugins load, because ALTOS reads the page type from the address.', 'altos'),
    'checked' => !empty($altos_fixes['frontend']),
    'data' => ['altos-key' => 'fix_frontend'],
]);
ALTOS_UI_Components::card_close();

ALTOS_UI_Components::card_open(
    'altos-settings-interface',
    __('Interface', 'altos'),
    __('Simple mode shows the essentials. Advanced mode shows every rule and option. The choice is saved for your user account only.', 'altos')
);
?>
<div class="altos-set" data-altos-row>
    <div><div class="altos-set__label"><span id="altos-settings-mode-label"><?php esc_html_e('Interface mode', 'altos'); ?></span></div></div>
    <div>
        <?php
        ALTOS_UI_Components::segmented(
            'ui_mode',
            [
                'simple' => __('Simple', 'altos'),
                'advanced' => __('Advanced', 'altos'),
            ],
            isset($data['mode']) ? (string) $data['mode'] : $mode,
            __('Interface mode', 'altos')
        );
        ?>
    </div>
</div>
<?php
ALTOS_UI_Components::card_close();

