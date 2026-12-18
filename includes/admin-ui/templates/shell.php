<?php
/**
 * ALTOS admin app shell: sidebar (brand, interface mode, search, flat menu, status card), top bar (breadcrumb,
 * theme, Actions menu, page actions with the change bar), admin notices under the page header, page content, toast.
 * Based on the ZiziCache 1.4.0 admin shell (admin/templates/v2/shell.php), laid out 1:1 after screens/*.html.
 *
 * Variables from ALTOS_Admin_App::render(): $views, $view, $section, $theme, $mode, $notices, $template, $page,
 * $page_data, $menu, $crumb, $status, $topbar.
 */

if (!defined('ABSPATH')) {
    exit;
}

$altos_simple = $mode === 'simple';
if ($altos_simple) {
    // Simple mode (HANDOFF 6.6, component-sidebar.simple.html): five items in one group, no labels; everything else
    // is in Advanced. A view of Advanced opened from a Simple link is listed after them as the current item.
    require_once dirname(__DIR__) . '/class-altos-simple-mode.php';
    $altos_found = null;
    $altos_simple_items = [];
    foreach (ALTOS_Simple_Mode::menu($view, $section) as $altos_i => $altos_item) {
        $altos_simple_items[] = ['id' => $altos_item['key'], 'label' => $altos_item['label'], 'icon' => $altos_item['icon'], 'url' => $altos_item['url'], 'badge' => $altos_item['badge']];
        if ($altos_item['current']) {
            $altos_found = [0, $altos_i];
        }
    }
    // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- local variable of ALTOS_Admin_App::render(), which includes this file.
    $menu = [['id' => 'simple', 'label' => '', 'items' => $altos_simple_items]];
} else {
    $altos_found = ALTOS_Admin_App::menu_find($menu, $view, $section);
}
$altos_is_dark = $theme === 'dark';
?>
<div class="altos-ui" data-altos-theme="<?php echo esc_attr($theme); ?>" data-altos-mode="<?php echo esc_attr($mode); ?>" id="altos-root">
<a class="altos-skip altos-btn" href="#altos-content"><?php esc_html_e('Skip to content', 'altos'); ?></a>
<?php ALTOS_UI_Icons::sprite(); ?>
<div class="altos-app" id="altos-app">

<aside class="altos-side" id="altos-side" aria-label="<?php esc_attr_e('ALTOS navigation', 'altos'); ?>">
    <a class="altos-brand" href="<?php echo esc_url(ALTOS_Admin_App::url()); ?>">
        <img class="altos-brand__mark" src="<?php echo esc_url(SAPM_PLUGIN_URL . 'assets/ui/altos-icon.png'); ?>" width="36" height="36" alt="">
        <span class="altos-brand__name"><span class="altos-brand__word">ALTOS</span><span class="altos-brand__ver">v<?php echo esc_html(SAPM_VERSION); ?></span></span>
    </a>

    <div class="altos-modebox">
        <span class="altos-modebox__label" id="altos-mode-label"><?php esc_html_e('Interface', 'altos'); ?></span>
        <div class="altos-seg altos-seg--mode" role="group" aria-labelledby="altos-mode-label" id="altos-mode">
            <button type="button" data-altos-value="simple" aria-pressed="<?php echo $mode === 'simple' ? 'true' : 'false'; ?>"><?php esc_html_e('Simple', 'altos'); ?></button>
            <button type="button" data-altos-value="advanced" aria-pressed="<?php echo $mode === 'advanced' ? 'true' : 'false'; ?>"><?php esc_html_e('Advanced', 'altos'); ?></button>
        </div>
    </div>

    <?php
    // Search index (N14): pages, sections, settings and plugins, matched in assets/ui/altos-search.js.
    require_once dirname(__DIR__) . '/class-altos-ui-search.php';
    $altos_index = ALTOS_UI_Search::index($views);
    ?>
    <div class="altos-sres">
        <label class="altos-search altos-search--side">
            <?php echo ALTOS_UI_Icons::icon('nav-search'); // phpcs:ignore WordPress.Security.EscapeOutput -- static icon ?>
            <span class="altos-sr"><?php esc_html_e('Search ALTOS', 'altos'); ?></span>
            <input type="search" id="altos-nav-q" data-altos-search="[data-altos-nav-item]" placeholder="<?php esc_attr_e('Screens, plugins, settings…', 'altos'); ?>" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="altos-nav-results" aria-keyshortcuts="/" autocomplete="off" data-altos-index="<?php echo ALTOS_Admin_App::json_attr($altos_index); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped by json_attr() ?>">
            <kbd class="altos-kbd" aria-hidden="true">/</kbd>
        </label>
        <ul class="altos-sres__list" id="altos-nav-results" role="listbox" aria-label="<?php esc_attr_e('Search results', 'altos'); ?>" hidden></ul>
        <p class="altos-sres__empty" id="altos-nav-empty" hidden><?php esc_html_e('No results', 'altos'); ?></p>
        <span class="altos-sr" id="altos-nav-results-status" role="status" aria-live="polite"></span>
    </div>

    <nav class="altos-nav" aria-label="<?php esc_attr_e('ALTOS sections', 'altos'); ?>"<?php echo $altos_simple ? ' data-altos-simple-nav' : ''; ?>>
        <?php foreach ($menu as $altos_g => $altos_group) : ?>
            <div class="altos-nav__group" data-altos-nav-group="<?php echo esc_attr($altos_group['id']); ?>">
                <?php if ($altos_group['label'] !== '') : ?><span class="altos-nav__label"><?php echo esc_html($altos_group['label']); ?></span><?php endif; ?>
                <?php foreach ($altos_group['items'] as $altos_i => $altos_item) :
                    $altos_is_current = $altos_found === [$altos_g, $altos_i];
                    ?>
                    <a class="altos-nav__item" href="<?php echo esc_url($altos_item['url']); ?>"<?php echo $altos_is_current ? ' aria-current="page"' : ''; ?> data-altos-nav-item="<?php echo esc_attr($altos_item['id']); ?>">
                        <?php echo $altos_item['icon'] !== '' ? ALTOS_UI_Icons::icon($altos_item['icon']) : ''; // phpcs:ignore WordPress.Security.EscapeOutput -- static icon ?>
                        <span class="altos-nav__text altos-trunc"><?php echo esc_html($altos_item['label']); ?></span>
                        <?php if ($altos_item['badge'] > 0) : ?>
                            <span class="altos-nav__badge" data-altos-nav-badge><?php echo esc_html(number_format_i18n($altos_item['badge'])); ?></span>
                        <?php endif; ?>
                    </a>
                <?php endforeach; ?>
            </div>
        <?php endforeach; ?>
        <?php if ($altos_simple) : ?>
            <p class="altos-nav__note"><?php esc_html_e('Request types, conditions, performance, dependencies and Update Optimizer are in Advanced.', 'altos'); ?></p>
        <?php endif; ?>
    </nav>

    <div class="altos-state" data-tone="<?php echo esc_attr($status['tone']); ?>">
        <div class="altos-state__head">
            <span class="altos-state__dot" aria-hidden="true"></span>
            <span class="altos-state__title"><?php echo esc_html($status['title']); ?></span>
        </div>
        <span class="altos-state__facts"><?php echo esc_html(implode(', ', $status['facts'])); ?></span>
        <a class="altos-state__link" href="<?php echo esc_url($status['link']['url']); ?>"><?php echo esc_html($status['link']['label']); ?></a>
    </div>
</aside>

<main class="altos-main" id="altos-main">
    <header class="altos-top">
        <button type="button" class="altos-btn altos-btn--icon altos-narrow" id="altos-nav-open" aria-label="<?php esc_attr_e('Open navigation', 'altos'); ?>" aria-controls="altos-side" aria-expanded="false"><?php echo ALTOS_UI_Icons::icon('menu'); // phpcs:ignore WordPress.Security.EscapeOutput -- static icon ?></button>
        <nav class="altos-crumb" aria-label="<?php esc_attr_e('Breadcrumb', 'altos'); ?>">
            <?php
            $altos_last = count($crumb) - 1;
            foreach ($crumb as $altos_c => $altos_level) {
                if ($altos_c > 0) {
                    echo '<span class="altos-crumb__sep" aria-hidden="true">/</span>';
                }
                if ($altos_c === $altos_last) {
                    echo '<span class="altos-crumb__here" aria-current="page">' . esc_html($altos_level['label']) . '</span>';
                } elseif ($altos_level['url'] !== '') {
                    echo '<a class="altos-crumb__link" href="' . esc_url($altos_level['url']) . '">' . esc_html($altos_level['label']) . '</a>';
                } else {
                    echo '<span class="altos-crumb__group">' . esc_html($altos_level['label']) . '</span>';
                }
            }
            ?>
        </nav>
        <div class="altos-top__actions">
            <?php
            if ($topbar['changes'] ?? true) {
                ALTOS_UI_Components::change_bar();
            }
            ?>
            <button type="button" class="altos-btn altos-btn--icon altos-top__theme" id="altos-theme" aria-label="<?php echo esc_attr($altos_is_dark ? __('Switch to light theme', 'altos') : __('Switch to dark theme', 'altos')); ?>" title="<?php echo esc_attr($altos_is_dark ? __('Switch to light theme', 'altos') : __('Switch to dark theme', 'altos')); ?>"><span class="altos-swap"><svg<?php echo $altos_is_dark ? '' : ' hidden'; ?> aria-hidden="true" focusable="false"><use href="#altos-i-sun"></use></svg><svg<?php echo $altos_is_dark ? ' hidden' : ''; ?> aria-hidden="true" focusable="false"><use href="#altos-i-nav-moon"></use></svg></span></button>
            <?php
            ALTOS_UI_Components::actions_menu($topbar['menu']);
            ALTOS_UI_Components::topbar_actions($topbar['actions']);
            ?>
        </div>
    </header>

    <div class="altos-scroll" id="altos-scroll">
        <div class="altos-page" id="altos-content" tabindex="-1">
            <?php
            // Admin notices of WordPress and other plugins: in their own block under the page header. WordPress
            // (common.js) moves notices printed later after .wp-header-end, which is inside the block.
            $altos_notices = '<div class="altos-notices" id="altos-notices"><hr class="wp-header-end" hidden>' . $notices . '</div>';
            ob_start();
            if ($page !== null) {
                // The view model goes to the page script as JSON in a data attribute (window.altosUIPage), never as inline script.
                printf(
                    '<div class="altos-view" data-altos-page="%1$s" data-altos-view="%2$s" data-altos-section="%3$s" data-altos-page-data="%4$s">',
                    esc_attr($page->id()),
                    esc_attr($view),
                    esc_attr($section),
                    ALTOS_Admin_App::json_attr($page_data) // phpcs:ignore WordPress.Security.EscapeOutput -- escaped by json_attr()
                );
                $page->render($section, $page_data);
                echo '</div>';
            } elseif (is_readable($template)) {
                include $template;
            }
            echo ALTOS_Admin_App::place_notices((string) ob_get_clean(), $altos_notices); // phpcs:ignore WordPress.Security.EscapeOutput -- page markup escaped by its template, notices printed by WordPress and plugins unchanged
            ?>
        </div>
    </div>

    <?php ALTOS_UI_Components::toast_region(); ?>
</main>

<div class="altos-scrim altos-narrow" id="altos-scrim" hidden></div>
</div>
</div>
