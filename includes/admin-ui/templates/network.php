<?php
/**
 * Shell of Network Admin > ALTOS: the shell of the site app (templates/shell.php) without the interface mode and the
 * search, with the sections of the network page in the sidebar and the MU loader of the network in the status card.
 *
 * Variables from ALTOS_Network_Admin::render(): $section, $sections, $theme, $data, $status, $notices.
 */

if (!defined('ABSPATH')) {
    exit;
}

$altos_is_dark = $theme === 'dark';
$altos_icons = ['' => 'nav-overview', 'rules' => 'nav-screens'];
$altos_rules_section = $section === 'rules';
?>
<div class="altos-ui altos-network" data-altos-theme="<?php echo esc_attr($theme); ?>" data-altos-mode="advanced" id="altos-root">
<a class="altos-skip altos-btn" href="#altos-content"><?php esc_html_e('Skip to content', 'altos'); ?></a>
<?php ALTOS_UI_Icons::sprite(); ?>
<div class="altos-app" id="altos-app">

<aside class="altos-side" id="altos-side" aria-label="<?php esc_attr_e('ALTOS navigation', 'altos'); ?>">
    <a class="altos-brand" href="<?php echo esc_url(ALTOS_Network_Admin::url()); ?>">
        <img class="altos-brand__mark" src="<?php echo esc_url(SAPM_PLUGIN_URL . 'assets/ui/altos-icon.png'); ?>" width="36" height="36" alt="">
        <span class="altos-brand__name"><span class="altos-brand__word">ALTOS</span><span class="altos-brand__ver">v<?php echo esc_html(SAPM_VERSION); ?></span></span>
    </a>

    <nav class="altos-nav" aria-label="<?php esc_attr_e('ALTOS sections', 'altos'); ?>">
        <div class="altos-nav__group" data-altos-nav-group="network">
            <span class="altos-nav__label"><?php esc_html_e('Network', 'altos'); ?></span>
            <?php foreach ($sections as $altos_key => $altos_label) : ?>
                <a class="altos-nav__item" href="<?php echo esc_url(ALTOS_Network_Admin::url((string) $altos_key)); ?>"<?php echo (string) $altos_key === $section ? ' aria-current="page"' : ''; ?> data-altos-nav-item="<?php echo esc_attr('network-' . ((string) $altos_key !== '' ? $altos_key : 'sites')); ?>">
                    <?php echo ALTOS_UI_Icons::icon($altos_icons[$altos_key] ?? 'dash'); // phpcs:ignore WordPress.Security.EscapeOutput -- static icon ?>
                    <span class="altos-nav__text altos-trunc"><?php echo esc_html($altos_label); ?></span>
                </a>
            <?php endforeach; ?>
        </div>
        <p class="altos-nav__note"><?php esc_html_e('Rules, measurements and the change log of a site are in ALTOS of that site.', 'altos'); ?></p>
    </nav>

    <div class="altos-state" data-tone="<?php echo esc_attr($status['tone']); ?>">
        <div class="altos-state__head">
            <span class="altos-state__dot" aria-hidden="true"></span>
            <span class="altos-state__title"><?php echo esc_html($status['title']); ?></span>
        </div>
        <span class="altos-state__facts"><?php echo esc_html(implode(', ', $status['facts'])); ?></span>
        <a class="altos-state__link" href="<?php echo esc_url(ALTOS_Network_Admin::url() . '#altos-tools-loader'); ?>"><?php esc_html_e('MU loader', 'altos'); ?></a>
    </div>
</aside>

<main class="altos-main" id="altos-main">
    <header class="altos-top">
        <button type="button" class="altos-btn altos-btn--icon altos-narrow" id="altos-nav-open" aria-label="<?php esc_attr_e('Open navigation', 'altos'); ?>" aria-controls="altos-side" aria-expanded="false"><?php echo ALTOS_UI_Icons::icon('menu'); // phpcs:ignore WordPress.Security.EscapeOutput -- static icon ?></button>
        <nav class="altos-crumb" aria-label="<?php esc_attr_e('Breadcrumb', 'altos'); ?>">
            <a class="altos-crumb__link" href="<?php echo esc_url(ALTOS_Network_Admin::url()); ?>">ALTOS</a>
            <span class="altos-crumb__sep" aria-hidden="true">/</span>
            <span class="altos-crumb__group"><?php esc_html_e('Network', 'altos'); ?></span>
            <span class="altos-crumb__sep" aria-hidden="true">/</span>
            <span class="altos-crumb__here" aria-current="page"><?php echo esc_html($sections[$section] ?? ''); ?></span>
        </nav>
        <div class="altos-top__actions">
            <?php
            if ($altos_rules_section) {
                ALTOS_UI_Components::change_bar();
            }
            ?>
            <button type="button" class="altos-btn altos-btn--icon altos-top__theme" id="altos-theme" aria-label="<?php echo esc_attr($altos_is_dark ? __('Switch to light theme', 'altos') : __('Switch to dark theme', 'altos')); ?>" title="<?php echo esc_attr($altos_is_dark ? __('Switch to light theme', 'altos') : __('Switch to dark theme', 'altos')); ?>"><span class="altos-swap"><svg<?php echo $altos_is_dark ? '' : ' hidden'; ?> aria-hidden="true" focusable="false"><use href="#altos-i-sun"></use></svg><svg<?php echo $altos_is_dark ? ' hidden' : ''; ?> aria-hidden="true" focusable="false"><use href="#altos-i-nav-moon"></use></svg></span></button>
            <?php
            if ($altos_rules_section) {
                ALTOS_UI_Components::topbar_actions([['type' => 'save', 'always' => true]]);
            }
            ?>
        </div>
    </header>

    <div class="altos-scroll" id="altos-scroll">
        <div class="altos-page" id="altos-content" tabindex="-1">
            <?php
            $altos_view = __DIR__ . '/views/network-' . ($altos_rules_section ? 'rules' : 'sites') . '.php';
            ob_start();
            printf(
                '<div class="altos-view" data-altos-page="network" data-altos-view="network" data-altos-section="%1$s" data-altos-page-data="%2$s">',
                esc_attr($section),
                ALTOS_Admin_App::json_attr($data) // phpcs:ignore WordPress.Security.EscapeOutput -- escaped by json_attr()
            );
            if (is_readable($altos_view)) {
                include $altos_view;
            }
            echo '</div>';
            $altos_notices = '<div class="altos-notices" id="altos-notices"><hr class="wp-header-end" hidden>' . $notices . '</div>';
            echo ALTOS_Admin_App::place_notices((string) ob_get_clean(), $altos_notices); // phpcs:ignore WordPress.Security.EscapeOutput -- page markup escaped by its template, notices printed by WordPress and plugins unchanged
            ?>
        </div>
    </div>

    <?php ALTOS_UI_Components::toast_region(); ?>
</main>

<div class="altos-scrim altos-narrow" id="altos-scrim" hidden></div>
</div>
</div>
