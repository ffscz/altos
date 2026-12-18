<?php
/**
 * ALTOS view: Admin screens, Simple mode (screen 21, screens/21-simple-admin-screens.*.html). Rendered by
 * ALTOS_Page_Admin_Screens::render() when the user's mode is simple, from $data['simple'] (ALTOS_Simple_Mode::screens()).
 * One screen, a switch "Load here" per plugin; the footer of the plugin card saves through
 * altos_admin_screens_simple_save (assets/ui/view-simple.js, the change bar of the kit stays hidden here).
 * Variables: $page, $data, $section, $mode.
 */

if (!defined('ABSPATH')) {
    exit;
}

$altos_s = is_array($data['simple'] ?? null) ? $data['simple'] : [];
$altos_key = (string) ($altos_s['key'] ?? '');
$altos_label = (string) ($altos_s['label'] ?? '');
$altos_rows = (array) ($altos_s['rows'] ?? []);
$altos_tip = is_array($altos_s['tip'] ?? null) ? $altos_s['tip'] : null;
$altos_svg = static function (string $paths, int $size, string $stroke = '1.8'): string {
    return '<svg aria-hidden="true" focusable="false" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="' . $stroke . '" stroke-linecap="round" stroke-linejoin="round"><path d="' . $paths . '"></path></svg>';
};
?>
<div class="altos-sm altos-sm--screens" data-altos-simple="admin-screens">

<div class="altos-sm-head">
    <h1><?php esc_html_e('Admin screens', 'altos'); ?></h1>
    <p><?php esc_html_e('Turn off plugins a screen doesn\'t need. Menus keep working, and plugins that others depend on stay on automatically.', 'altos'); ?></p>
</div>

<section class="altos-sm-box altos-sm-pick" aria-label="<?php esc_attr_e('Choose a screen', 'altos'); ?>">
    <div class="altos-sm-pick__row">
        <label class="altos-sm-pick__screen"><?php esc_html_e('Screen', 'altos'); ?>
            <span class="altos-sm-select">
                <select id="altos-sm-screen">
                    <?php foreach ((array) ($altos_s['screens'] ?? []) as $altos_screen) : ?>
                        <option value="<?php echo esc_attr((string) $altos_screen['url']); ?>"<?php echo $altos_screen['key'] === $altos_key ? ' selected' : ''; ?>><?php
                        echo esc_html(($altos_screen['group'] !== '' ? $altos_screen['group'] . " \u{203A} " : '') . $altos_screen['label']);
                        ?></option>
                    <?php endforeach; ?>
                </select>
                <?php echo $altos_svg('M6 9l6 6 6-6', 16); // phpcs:ignore WordPress.Security.EscapeOutput -- static icon ?>
            </span>
        </label>
        <?php if (!empty($altos_s['often'])) : ?>
            <nav class="altos-sm-often" aria-label="<?php esc_attr_e('Often used', 'altos'); ?>">
                <span class="altos-sm-often__label"><?php esc_html_e('Often used:', 'altos'); ?></span>
                <?php foreach ((array) $altos_s['often'] as $altos_o) : ?>
                    <a class="altos-sm-chip" href="<?php echo esc_url((string) $altos_o['url']); ?>"<?php echo $altos_o['key'] === $altos_key ? ' aria-current="page"' : ''; ?>><?php echo esc_html((string) $altos_o['label']); ?></a>
                <?php endforeach; ?>
            </nav>
        <?php endif; ?>
    </div>
    <div class="altos-sm-pick__sum">
        <span><strong><?php
        /* translators: 1: plugins that load, 2: active plugins */
        echo esc_html(sprintf(__('%1$d of %2$d', 'altos'), (int) ($altos_s['loaded'] ?? 0), (int) ($altos_s['total'] ?? 0)));
        ?></strong> <span class="altos-sm-muted"><?php esc_html_e('plugins load here', 'altos'); ?></span></span>
        <?php if ((string) ($altos_s['time'] ?? '') !== '') : ?>
            <span><span class="altos-sm-muted"><?php esc_html_e('Plugins load in', 'altos'); ?></span> <strong data-tone="ok"><?php echo esc_html((string) $altos_s['time']); ?></strong><?php
            if ((string) ($altos_s['timeWithout'] ?? '') !== '') {
                /* translators: %s: time in seconds with every plugin */
                echo ' <span class="altos-sm-muted" title="' . esc_attr__('Estimate: this time plus the measured cost of the plugins that are off here.', 'altos') . '">' . esc_html(sprintf(__('about %s with all plugins', 'altos'), (string) $altos_s['timeWithout'])) . '</span>';
            }
            ?></span>
        <?php endif; ?>
    </div>
</section>

<?php if ($altos_tip !== null) : ?>
    <div class="altos-sm-tip" role="note">
        <?php echo $altos_svg('M9 18h6M10 21h4M12 3a6 6 0 0 0-3.6 10.8c.7.5 1.1 1.3 1.1 2.2h5c0-.9.4-1.7 1.1-2.2A6 6 0 0 0 12 3z', 18, '1.7'); // phpcs:ignore WordPress.Security.EscapeOutput -- static icon ?>
        <span class="altos-sm-tip__text"><strong><?php esc_html_e('Tip:', 'altos'); ?></strong> <?php echo esc_html((string) $altos_tip['text']); ?></span>
        <button type="button" class="altos-sm-tip__btn" data-altos-tip="<?php echo esc_attr((string) $altos_tip['plugin']); ?>"><?php esc_html_e('Turn it off', 'altos'); ?></button>
    </div>
<?php endif; ?>

<section class="altos-sm-box altos-sm-plugins" aria-labelledby="altos-sm-plugins-title">
    <div class="altos-sm-plugins__head">
        <h2 id="altos-sm-plugins-title"><?php
        /* translators: %s: admin screen */
        echo esc_html(sprintf(__('Plugins on %s', 'altos'), $altos_label));
        ?></h2>
        <label class="altos-sm-find">
            <?php echo $altos_svg('M11 4a7 7 0 1 0 0 14a7 7 0 1 0 0-14zM20 20l-4-4', 16); // phpcs:ignore WordPress.Security.EscapeOutput -- static icon ?>
            <span class="altos-sr"><?php esc_html_e('Find a plugin', 'altos'); ?></span>
            <input type="search" id="altos-sm-find" placeholder="<?php esc_attr_e('Find a plugin', 'altos'); ?>" autocomplete="off">
        </label>
    </div>
    <?php if (!empty($altos_s['alwaysAll'])) : ?>
        <p class="altos-sm-plugins__note"><?php esc_html_e('Every plugin loads on this screen, so there is nothing to turn off here.', 'altos'); ?></p>
    <?php endif; ?>
    <ul class="altos-sm-rows" id="altos-sm-rows">
        <?php foreach ($altos_rows as $altos_i => $altos_row) :
            $altos_id = 'altos-sm-p' . (int) $altos_i;
            $altos_on = !empty($altos_row['on']);
            ?>
            <li class="altos-sm-row" data-altos-row data-altos-find="<?php echo esc_attr(strtolower((string) $altos_row['name'])); ?>">
                <span class="altos-sm-row__main">
                    <span class="altos-sm-row__head">
                        <span class="altos-sm-row__name" id="<?php echo esc_attr($altos_id . '-name'); ?>"><?php echo esc_html((string) $altos_row['name']); ?></span>
                        <span class="altos-sm-changed"><?php esc_html_e('Changed', 'altos'); ?></span>
                    </span>
                    <span class="altos-sm-row__note" id="<?php echo esc_attr($altos_id . '-desc'); ?>" data-altos-note-on="<?php echo esc_attr((string) ($altos_row['noteOn'] ?? $altos_row['note'])); ?>" data-altos-note-off="<?php echo esc_attr((string) ($altos_row['noteOff'] ?? $altos_row['note'])); ?>"><?php echo esc_html((string) $altos_row['note']); ?></span>
                </span>
                <span class="altos-sm-row__cost"<?php
                if ($altos_row['cost'] !== null) {
                    echo ' data-altos-saves="' . esc_attr((string) $altos_row['saves']) . '" data-altos-adds="' . esc_attr((string) $altos_row['adds']) . '"';
                }
                ?>><?php echo $altos_row['cost'] !== null ? esc_html((string) ($altos_on ? $altos_row['adds'] : $altos_row['saves'])) : ''; ?></span>
                <span class="altos-sm-row__end">
                    <?php if (!empty($altos_row['required'])) : ?>
                        <span class="altos-sm-always"><?php echo $altos_svg('M6 11h12v9H6zM8.5 11V8a3.5 3.5 0 0 1 7 0v3', 12, '2.2'); // phpcs:ignore WordPress.Security.EscapeOutput -- static icon ?><?php esc_html_e('Always on', 'altos'); ?></span>
                    <?php elseif (!empty($altos_row['locked'])) : ?>
                        <span class="altos-sm-state" aria-hidden="true" data-tone="<?php echo $altos_on ? 'ok' : 'off'; ?>"><?php echo $altos_svg('M6 11h12v9H6zM8.5 11V8a3.5 3.5 0 0 1 7 0v3', 12, '2.2'); // phpcs:ignore WordPress.Security.EscapeOutput -- static icon ?><?php echo esc_html($altos_on ? __('On', 'altos') : __('Off', 'altos')); ?></span>
                        <input type="checkbox" role="switch" class="altos-sm-switch" id="<?php echo esc_attr($altos_id); ?>" data-altos-locked aria-label="<?php
                        /* translators: %s: plugin name */
                        echo esc_attr(sprintf(__('Load %s on this screen', 'altos'), (string) $altos_row['name']));
                        ?>" aria-describedby="<?php echo esc_attr($altos_id . '-desc'); ?>" title="<?php esc_attr_e('Set by the network administrator', 'altos'); ?>" disabled<?php echo $altos_on ? ' checked' : ''; ?>>
                    <?php else : ?>
                        <span class="altos-sm-state" aria-hidden="true" data-altos-state-of="<?php echo esc_attr($altos_id); ?>" data-tone="<?php echo $altos_on ? 'ok' : 'off'; ?>"><?php echo esc_html($altos_on ? __('On', 'altos') : __('Off', 'altos')); ?></span>
                        <input type="checkbox" role="switch" class="altos-sm-switch" id="<?php echo esc_attr($altos_id); ?>" data-altos-key="<?php echo esc_attr('load:' . (string) $altos_row['file']); ?>" aria-label="<?php
                        /* translators: %s: plugin name */
                        echo esc_attr(sprintf(__('Load %s on this screen', 'altos'), (string) $altos_row['name']));
                        ?>" aria-describedby="<?php echo esc_attr($altos_id . '-desc'); ?>"<?php echo $altos_on ? ' checked' : ''; ?>>
                    <?php endif; ?>
                </span>
            </li>
        <?php endforeach; ?>
    </ul>
    <p class="altos-sm-plugins__note" id="altos-sm-none" hidden><?php esc_html_e('No plugin matches.', 'altos'); ?></p>
    <div class="altos-sm-foot" id="altos-sm-bar" hidden>
        <span class="altos-sm-foot__dirty"><span aria-hidden="true"></span><span id="altos-sm-bar-text" aria-live="polite"></span></span>
        <div class="altos-sm-foot__actions">
            <button type="button" class="altos-sm-btn" id="altos-sm-discard"><?php esc_html_e('Discard', 'altos'); ?></button>
            <button type="button" class="altos-sm-btn altos-sm-btn--primary" id="altos-sm-save"><?php esc_html_e('Save changes', 'altos'); ?></button>
        </div>
    </div>
</section>

<p class="altos-sm-hint"><?php
echo wp_kses(
    __('Want to set a whole group of screens at once, or load a plugin a moment later? Switch to <strong>Advanced</strong> at the top of the menu.', 'altos'),
    ['strong' => []]
);
?></p>

</div>
