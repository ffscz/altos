<?php
/**
 * ALTOS view: Overview, Simple mode (screen 20, screens/20-simple-overview.*.html). Rendered by
 * ALTOS_Page_Overview::render() when the user's mode is simple, from $data['simple'] (ALTOS_Simple_Mode::overview()).
 * Script: assets/ui/view-simple.js (the switches save at once, like in the design there is no change bar here).
 * Variables: $page, $data, $section, $mode.
 */

if (!defined('ABSPATH')) {
    exit;
}

$altos_s = is_array($data['simple'] ?? null) ? $data['simple'] : [];
$altos_h = (array) ($altos_s['headline'] ?? []);
$altos_f = (array) ($altos_s['features'] ?? []);
$altos_links = (array) ($altos_s['links'] ?? []);
$altos_actions = (array) ($altos_s['actions'] ?? []);
$altos_items = (array) ($altos_s['suggestions'] ?? []);
$altos_closer = (int) ($altos_s['closerLook'] ?? 0);
$altos_safe = (array) ($altos_s['safe'] ?? []);
$altos_last = is_array($altos_s['lastChange'] ?? null) ? $altos_s['lastChange'] : null;
$altos_days = (int) ($altos_s['days'] ?? 0);
$altos_link = static function (string $key) use ($altos_links): string {
    return (string) ($altos_links[$key] ?? '');
};
$altos_svg = static function (string $paths, int $size, string $stroke = '1.8'): string {
    return '<svg aria-hidden="true" focusable="false" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="' . $stroke . '" stroke-linecap="round" stroke-linejoin="round"><path d="' . $paths . '"></path></svg>';
};
?>
<div class="altos-sm altos-sm--overview" data-altos-simple="overview">

<section class="altos-sm-hero" aria-labelledby="altos-sm-hero-title">
    <div class="altos-sm-hero__lead">
        <span class="altos-sm-hero__icon" aria-hidden="true"><?php echo $altos_svg('M12 3l8 3v6c0 4.5-3.4 8.3-8 9-4.6-.7-8-4.5-8-9V6zM8.5 12l2.5 2.5 4.5-5', 26); // phpcs:ignore WordPress.Security.EscapeOutput -- static icon ?></span>
        <div class="altos-sm-hero__text">
            <?php if (!empty($altos_h['measured'])) : ?>
                <h1 id="altos-sm-hero-title"><?php
                /* translators: %s: time in seconds, for example "0.41 s" */
                echo esc_html(sprintf(__('Your admin screens load in %s', 'altos'), (string) $altos_h['with']));
                ?></h1>
                <p><?php
                echo esc_html(sprintf(
                    /* translators: 1: plugin time in seconds, 2: share of the load time in percent */
                    __('Measured on your screens with your rules. Plugins take %1$s of it (%2$s). ALTOS skips the plugins a screen doesn\'t need.', 'altos'),
                    (string) $altos_h['plugins'],
                    (int) $altos_h['pluginsShare'] . "\u{00A0}%"
                ));
                ?></p>
            <?php else : ?>
                <h1 id="altos-sm-hero-title"><?php esc_html_e('ALTOS is getting to know your admin', 'altos'); ?></h1>
                <p><?php esc_html_e('Open a few admin screens as usual. ALTOS measures them and shows here how long they take.', 'altos'); ?></p>
            <?php endif; ?>
        </div>
    </div>
</section>

<section class="altos-sm-feat" aria-labelledby="altos-sm-feat-title">
    <h2 id="altos-sm-feat-title"><?php esc_html_e('What ALTOS does for you', 'altos'); ?></h2>
    <div class="altos-sm-feat__grid">
        <?php
        $altos_admin = (array) ($altos_f['admin'] ?? []);
        $altos_web = (array) ($altos_f['website'] ?? []);
        $altos_upd = (array) ($altos_f['updates'] ?? []);
        $altos_admin_text = __('Skips plugins each admin screen doesn\'t need.', 'altos');
        if (($altos_admin['off'] ?? null) !== null && (int) $altos_admin['of'] > 0) {
            $altos_admin_text .= ' ' . sprintf(
                /* translators: 1: plugins that stay off, 2: active plugins */
                __('On an average screen %1$d of %2$d stay off.', 'altos'),
                (int) $altos_admin['off'],
                (int) $altos_admin['of']
            );
        }
        $altos_cards = [
            'admin' => [
                'icon' => 'M3 4h18v13H3zM8 21h8M12 17v4',
                'title' => __('Speed up the admin', 'altos'),
                'text' => $altos_admin_text,
                'on' => !empty($altos_admin['on']),
                'enabled' => isset($altos_actions['admin']),
                'link' => [$altos_link('adminScreens'), __('Choose per screen', 'altos')],
                'confirm' => [
                    'title' => __('Stop speeding up the admin?', 'altos'),
                    'text' => __('Every plugin will load on every admin screen again. Your choices stay saved and apply again when you turn this back on.', 'altos'),
                    'button' => __('Turn off', 'altos'),
                ],
            ],
            'website' => [
                'icon' => 'M12 3a9 9 0 1 0 0 18a9 9 0 1 0 0-18zM3 12h18M12 3c2.8 2.6 4 5.6 4 9s-1.2 6.4-4 9M12 3c-2.8 2.6-4 5.6-4 9s1.2 6.4 4 9',
                'title' => __('Speed up the website', 'altos'),
                'text' => __('Lighter pages for visitors. Cart, checkout and page editing are never touched.', 'altos'),
                'on' => !empty($altos_web['on']),
                'enabled' => isset($altos_actions['website']) && !empty($altos_web['available']),
                'link' => [$altos_link('frontend'), __('Website settings', 'altos')],
                'confirm' => [],
            ],
            'updates' => [
                'icon' => 'M20 11A8 8 0 0 0 5.3 6.8M4 3v4h4M4 13a8 8 0 0 0 14.7 4.2M20 21v-4h-4',
                'title' => __('Fewer update checks', 'altos'),
                'text' => __('WordPress checks for updates again and again while you work. Turn this on to check only when needed.', 'altos'),
                'on' => !empty($altos_upd['on']),
                'enabled' => isset($altos_actions['updates']),
                'link' => [$altos_link('updates'), __('How it works', 'altos')],
                'confirm' => [],
            ],
        ];
        foreach ($altos_cards as $altos_key => $altos_card) :
            $altos_id = 'altos-sm-feature-' . $altos_key;
            ?>
            <div class="altos-sm-feat__card">
                <div class="altos-sm-feat__top">
                    <span class="altos-sm-feat__icon" aria-hidden="true"><?php echo $altos_svg($altos_card['icon'], 19, '1.7'); // phpcs:ignore WordPress.Security.EscapeOutput -- static icon ?></span>
                    <input type="checkbox" role="switch" class="altos-sm-switch" id="<?php echo esc_attr($altos_id); ?>" data-altos-feature="<?php echo esc_attr($altos_key); ?>" aria-label="<?php echo esc_attr($altos_card['title']); ?>" aria-describedby="<?php echo esc_attr($altos_id . '-desc'); ?>"<?php
                    if ($altos_card['confirm']) {
                        echo ' data-altos-confirm-title="' . esc_attr($altos_card['confirm']['title']) . '" data-altos-confirm-text="' . esc_attr($altos_card['confirm']['text']) . '" data-altos-confirm-button="' . esc_attr($altos_card['confirm']['button']) . '"';
                    }
                    echo $altos_card['on'] ? ' checked' : '';
                    echo $altos_card['enabled'] ? '' : ' disabled';
                    ?>>
                </div>
                <div class="altos-sm-feat__body">
                    <span class="altos-sm-feat__head"><span class="altos-sm-feat__title"><?php echo esc_html($altos_card['title']); ?></span><span class="altos-sm-state" data-altos-state-of="<?php echo esc_attr($altos_id); ?>" data-tone="<?php echo $altos_card['on'] ? 'ok' : 'warn'; ?>"><?php echo esc_html($altos_card['on'] ? __('On', 'altos') : __('Off', 'altos')); ?></span></span>
                    <span class="altos-sm-feat__text" id="<?php echo esc_attr($altos_id . '-desc'); ?>"><?php echo esc_html($altos_card['text']); ?></span>
                </div>
                <a class="altos-sm-feat__link" href="<?php echo esc_url($altos_card['link'][0]); ?>"><?php echo esc_html($altos_card['link'][1]); ?>&nbsp;&rarr;</a>
            </div>
        <?php endforeach; ?>
    </div>
</section>

<section class="altos-sm-box altos-sm-rec" aria-labelledby="altos-sm-rec-title">
    <div class="altos-sm-rec__head">
        <h2 id="altos-sm-rec-title"><?php esc_html_e('Make it even faster', 'altos'); ?></h2>
        <p><?php
        if (!$altos_items) {
            esc_html_e('Nothing to do right now. ALTOS keeps watching your admin and lists safe ideas here.', 'altos');
        } elseif ($altos_days > 0) {
            echo esc_html(sprintf(
                /* translators: %d: number of days */
                _n('ALTOS watched your admin for %d day and found plugins it can skip safely. Nothing changes until you say so.', 'ALTOS watched your admin for %d days and found plugins it can skip safely. Nothing changes until you say so.', $altos_days, 'altos'),
                $altos_days
            ));
        } else {
            esc_html_e('ALTOS watched your admin and found plugins it can skip safely. Nothing changes until you say so.', 'altos');
        }
        ?></p>
    </div>
    <?php if ($altos_items) : ?>
        <ul class="altos-sm-rec__list" id="altos-sm-suggestions">
            <?php foreach ($altos_items as $altos_item) : ?>
                <li data-altos-suggestion="<?php echo esc_attr((string) $altos_item['id']); ?>">
                    <span class="altos-sm-rec__check"><?php echo $altos_svg('M5 12.5l4.5 4.5L19 7.5', 18, '2'); // phpcs:ignore WordPress.Security.EscapeOutput -- static icon ?></span>
                    <span class="altos-sm-rec__text"><?php echo esc_html((string) $altos_item['text']); ?></span>
                    <span class="altos-sm-pill"><?php esc_html_e('Very safe', 'altos'); ?></span>
                    <span class="altos-sm-rec__saves"><?php
                    if ((string) $altos_item['saves'] !== '') {
                        /* translators: %s: time in seconds */
                        echo esc_html(sprintf(__('saves %s', 'altos'), (string) $altos_item['saves']));
                    }
                    ?></span>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <?php if ($altos_items || $altos_closer > 0) : ?>
        <div class="altos-sm-foot">
            <span class="altos-sm-foot__text"><?php
            if ($altos_closer > 0) {
                echo esc_html(sprintf(
                    /* translators: %d: number of suggestions */
                    _n('%d more needs a closer look', '%d more need a closer look', $altos_closer, 'altos'),
                    $altos_closer
                ));
                echo ' &ndash; <a href="' . esc_url($altos_link('suggestions')) . '">' . esc_html__('review them in Advanced', 'altos') . '</a>';
            }
            ?></span>
            <div class="altos-sm-foot__actions">
                <a class="altos-sm-btn" href="<?php echo esc_url($altos_link('suggestions')); ?>"><?php esc_html_e('Review one by one', 'altos'); ?></a>
                <?php if ($altos_items) : ?>
                    <button type="button" class="altos-sm-btn altos-sm-btn--primary" id="altos-sm-apply" data-altos-ids="<?php echo ALTOS_Admin_App::json_attr(array_column($altos_items, 'id')); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped by json_attr() ?>"<?php echo isset($altos_actions['apply']) ? '' : ' disabled'; ?>><?php
                    /* translators: %d: number of suggestions */
                    echo esc_html(sprintf(__('Apply all %d', 'altos'), count($altos_items)));
                    ?></button>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>
</section>

<div class="altos-sm-pair">
    <section class="altos-sm-box altos-sm-card" aria-labelledby="altos-sm-safe-title">
        <h2 id="altos-sm-safe-title"><?php esc_html_e('Something not working?', 'altos'); ?></h2>
        <p><?php
        if (!empty($altos_safe['on'])) {
            /* translators: %s: time when safe mode ends */
            echo esc_html(sprintf(__('Safe mode is on until %s. Every plugin loads for you, your settings stay as they are.', 'altos'), (string) $altos_safe['until']));
        } else {
            esc_html_e('Safe mode loads every plugin for you for 15 minutes. Your settings stay as they are.', 'altos');
        }
        ?></p>
        <?php if (!empty($altos_safe['on'])) : ?>
            <a class="altos-sm-btn altos-sm-btn--strong" href="<?php echo esc_url((string) $altos_safe['stop']); ?>"><?php echo $altos_svg('M12 3l8 3v6c0 4.5-3.4 8.3-8 9-4.6-.7-8-4.5-8-9V6z', 16); // phpcs:ignore WordPress.Security.EscapeOutput -- static icon ?><?php esc_html_e('Exit safe mode', 'altos'); ?></a>
        <?php else : ?>
            <a class="altos-sm-btn altos-sm-btn--strong" href="<?php echo esc_url((string) (($altos_safe['start'] ?? '') !== '' ? $altos_safe['start'] : $altos_link('maintenance'))); ?>"><?php echo $altos_svg('M12 3l8 3v6c0 4.5-3.4 8.3-8 9-4.6-.7-8-4.5-8-9V6z', 16); // phpcs:ignore WordPress.Security.EscapeOutput -- static icon ?><?php esc_html_e('Start safe mode', 'altos'); ?></a>
        <?php endif; ?>
        <?php if ($altos_last !== null) :
            $altos_what = (string) ($altos_last['summarySimple'] ?? $altos_last['label']);
            ?>
            <div class="altos-sm-last">
                <span class="altos-sm-last__text" title="<?php echo esc_attr((string) ($altos_last['option'] ?? '')); ?>"><span class="altos-sm-muted"><?php esc_html_e('Last change:', 'altos'); ?></span> <?php
                echo esc_html($altos_what);
                if ((string) ($altos_last['when'] ?? '') !== '') {
                    echo ', ' . esc_html((string) $altos_last['when']);
                }
                ?></span>
                <?php if (!empty($altos_last['canUndo']) && !empty($data['undo'])) : ?>
                    <button type="button" class="altos-sm-btn altos-sm-btn--small" data-altos-undo="<?php echo esc_attr((string) (int) $altos_last['id']); ?>" aria-label="<?php
                    /* translators: %s: the change */
                    echo esc_attr(sprintf(__('Undo: %s', 'altos'), $altos_what));
                    ?>"><?php esc_html_e('Undo', 'altos'); ?></button>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </section>

    <section class="altos-sm-box altos-sm-card" aria-labelledby="altos-sm-backup-title">
        <h2 id="altos-sm-backup-title"><?php esc_html_e('Back up your settings', 'altos'); ?></h2>
        <p><?php esc_html_e('Save your ALTOS rules and settings to a file, for safekeeping or to copy them to another site.', 'altos'); ?></p>
        <div class="altos-sm-card__actions">
            <button type="button" class="altos-sm-btn" id="altos-sm-download"<?php echo isset($altos_actions['export']) ? '' : ' disabled'; ?>><?php echo $altos_svg('M12 4v11M7 10l5 5 5-5M5 20h14', 16); // phpcs:ignore WordPress.Security.EscapeOutput -- static icon ?><?php esc_html_e('Download settings', 'altos'); ?></button>
            <a class="altos-sm-btn" href="<?php echo esc_url($altos_link('maintenance') . '#altos-tools-import'); ?>"><?php esc_html_e('Restore from file', 'altos'); ?></a>
        </div>
    </section>
</div>

</div>
