<?php
/**
 * ALTOS view: Dependencies and safety. Rendered by ALTOS_Page_Dependencies (includes/admin-ui/pages/page-dependencies.php).
 * Variables from ALTOS_UI_Page::render(): $page, $data, $section, $mode.
 */

if (!defined('ABSPATH')) {
    exit;
}

$altos_guards = isset($data['guards']) && is_array($data['guards']) ? $data['guards'] : [];

/**
 * Right side of a guard row: a switch (on or off, disabled when the UI cannot change it, the reason in the title)
 * or the "Always on" pill.
 */
$altos_guard_switch = static function (string $id, string $label, bool $on, string $title): string {
    return '<span class="altos-dp-guard__state" title="' . esc_attr($title) . '"><input type="checkbox" role="switch" class="altos-switch" id="' . esc_attr($id) . '" aria-label="' . esc_attr($label) . '"'
        . ($on ? ' checked' : '') . ' disabled></span>';
};
$altos_guard_pill = static function (string $label = ''): string {
    return '<span class="altos-dp-pill">' . ALTOS_Page_Dependencies::svg('lock', 'altos-dp-pill__icon') . esc_html($label !== '' ? $label : __('Always on', 'altos')) . '</span>';
};

$altos_guard_row = static function (string $title, string $text, string $state_html, string $extra_html = ''): void {
    echo '<li class="altos-dp-guard"><span class="altos-dp-guard__text">';
    echo '<span class="altos-dp-guard__name">' . esc_html($title) . '</span>';
    echo '<span class="altos-dp-guard__desc">' . wp_kses($text, ['code' => [], 'a' => ['href' => true]]) . '</span>';
    echo $extra_html; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts below
    echo '</span>' . $state_html . '</li>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts
};
?>
<div class="altos-head altos-dp-head">
    <div>
        <h1><?php esc_html_e('Dependencies & safety', 'altos'); ?></h1>
        <p><?php esc_html_e('The guards that keep your admin working when plugins are skipped. They always win over your rules.', 'altos'); ?></p>
    </div>
</div>

<div id="altos-deps-check" class="altos-dp-check" aria-live="polite">
<?php $page->render_safety(isset($data['safety']) && is_array($data['safety']) ? $data['safety'] : []); ?>
</div>

<div class="altos-dp-row">
<section class="altos-card altos-dp-card altos-dp-guards" aria-labelledby="altos-deps-guards">
    <div class="altos-dp-card__head"><h2 class="altos-title" id="altos-deps-guards"><?php esc_html_e('Safety guards', 'altos'); ?></h2></div>
    <ul class="altos-dp-list">
<?php
$altos_g = $altos_guards['cascade'] ?? ['on' => true, 'fixed' => true];
$altos_guard_row(
    __('Dependency cascade', 'altos'),
    __('When a plugin is skipped, plugins that need it are skipped too, so there are no fatal errors.', 'altos'),
    $altos_guard_switch(
        'altos-dp-cascade',
        __('Dependency cascade', 'altos'),
        !empty($altos_g['on']),
        empty($altos_g['on'])
            ? __('Turned off by the sapm_cascade_blocking_enabled filter in code.', 'altos')
            : __('Can be turned off only with the sapm_cascade_blocking_enabled filter in an mu-plugin.', 'altos')
    )
);

$altos_g = $altos_guards['menu'] ?? ['on' => true, 'fixed' => true];
$altos_menu_state = (string) ($altos_g['state'] ?? 'ok');
if ($altos_menu_state === 'missing') {
    $altos_menu_line = __('No snapshot is stored yet', 'altos');
} elseif ($altos_menu_state === 'stale') {
    $altos_why = [];
    if (!empty($altos_g['capturedText'])) {
        /* translators: %s: date and time */
        $altos_why[] = sprintf(__('Snapshot from %s', 'altos'), (string) $altos_g['capturedText']);
    }
    if (!empty($altos_g['pending'])) {
        $altos_why[] = __('a rebuild is pending', 'altos');
    }
    if (!empty($altos_g['added'])) {
        $altos_why[] = sprintf(
            /* translators: %s: list of plugin names */
            __('activated since: %s', 'altos'),
            implode(', ', array_map('strval', (array) $altos_g['added']))
        );
    }
    if (!empty($altos_g['removed'])) {
        /* translators: %d: number of plugins */
        $altos_why[] = sprintf(_n('%d plugin deactivated since', '%d plugins deactivated since', (int) $altos_g['removed'], 'altos'), (int) $altos_g['removed']);
    }
    if (!empty($altos_g['updated'])) {
        $altos_why[] = __('plugins were updated since', 'altos');
    }
    $altos_menu_line = __('Out of date', 'altos') . ($altos_why ? ': ' . implode(', ', $altos_why) : '');
} else {
    // The count is a plain variable: make-pot skips an _n() whose arguments use the ?? operator.
    $altos_menu_plugins = (int) ($altos_g['plugins'] ?? 0);
    $altos_menu_line = !empty($altos_g['capturedText'])
        ? sprintf(
            /* translators: 1: date and time, 2: number of plugins */
            _n('Snapshot from %1$s, menu items of %2$d plugin', 'Snapshot from %1$s, menu items of %2$d plugins', $altos_menu_plugins, 'altos'),
            (string) $altos_g['capturedText'],
            $altos_menu_plugins
        )
        : '';
}
$altos_menu_extra = '<span class="altos-dp-guard__extra"' . ($altos_menu_state === 'ok' ? ' data-tone="ok"' : '') . '>';
if ($altos_menu_line !== '') {
    $altos_menu_extra .= '<span class="altos-dp-guard__note">' . ($altos_menu_state === 'ok' ? '' : ALTOS_Page_Dependencies::svg('warn', 'altos-dp-guard__warn')) . esc_html($altos_menu_line) . '</span>';
}
$altos_menu_extra .= '<button type="button" class="altos-dp-btn altos-dp-btn--sm" data-altos-deps-snapshot>' . esc_html__('Rebuild snapshot', 'altos') . '</button></span>';
$altos_guard_row(
    __('Menu preservation', 'altos'),
    __('Skipped plugins keep their admin menu items, taken from a snapshot.', 'altos'),
    $altos_guard_switch('altos-dp-menu', __('Menu preservation', 'altos'), true, __('Always on. The snapshot is captured on an ALTOS page when plugins are activated, deactivated or updated.', 'altos')),
    $altos_menu_extra
);

$altos_guard_row(
    __('Page-builder editing', 'altos'),
    __('Elementor, Bricks, Divi and Beaver Builder editors always load everything.', 'altos'),
    $altos_guard_pill()
);

$altos_g = $altos_guards['woocommerce'] ?? ['on' => true, 'fixed' => false];
$altos_wc_on = !empty($altos_g['on']);
$altos_guard_row(
    __('WooCommerce storefront', 'altos'),
    $altos_wc_on
        ? __('Cart, checkout and account pages load every plugin, and so do the cart and checkout requests of the WooCommerce blocks. Shop and product pages always load WooCommerce and its extensions.', 'altos')
        : sprintf(
            /* translators: %s: link to the frontend rules */
            __('Turned off: WooCommerce pages are filtered like any other page. Switch it in the <a href="%s">frontend settings</a>.', 'altos'),
            esc_url(ALTOS_Admin_App::url('rules', 'frontend'))
        ),
    $altos_wc_on ? $altos_guard_pill() : '<span class="altos-dp-pill altos-dp-pill--off">' . esc_html__('Off', 'altos') . '</span>'
);

$altos_guard_row(
    __('Loader self-protection', 'altos'),
    __('No rule or request-type list can skip ALTOS itself.', 'altos'),
    $altos_guard_pill()
);

$altos_guard_row(
    __('Signed safe-mode links', 'altos'),
    __('Emergency links are signed, work once and only for the administrator who created them.', 'altos'),
    $altos_guard_pill()
);
?>
    </ul>
</section>
<?php $page->render_protected(isset($data['protected']) && is_array($data['protected']) ? $data['protected'] : []); ?>
</div>

<div id="altos-deps-map">
<?php $page->render_map(isset($data['map']) && is_array($data['map']) ? $data['map'] : []); ?>
</div>
