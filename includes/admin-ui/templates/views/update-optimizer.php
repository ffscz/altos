<?php
/**
 * ALTOS view: Tools / Update Optimizer. Rendered by ALTOS_Page_Update_Optimizer
 * (includes/admin-ui/pages/page-update-optimizer.php).
 * Variables from ALTOS_UI_Page::render(): $page, $data, $section, $mode.
 */

if (!defined('ABSPATH')) {
    exit;
}

$altos_uo = is_array($data) ? $data : [];
$altos_uo_strategy = (string) ($altos_uo['strategy'] ?? 'cron_only');
$altos_uo_ttl = (int) ($altos_uo['ttlHours'] ?? 24);
$altos_uo_interval = (string) ($altos_uo['cronInterval'] ?? 'twicedaily');
$altos_uo_enabled = !empty($altos_uo['enabled']);
$altos_uo_fresh = isset($altos_uo['freshness']) && is_array($altos_uo['freshness']) ? $altos_uo['freshness'] : [];
$altos_uo_text = isset($altos_uo['text']) && is_array($altos_uo['text']) ? $altos_uo['text'] : [];

$altos_uo_page_names = [
    'update-core.php' => __('Dashboard › Updates', 'altos'),
    'plugins.php' => __('the Plugins screen', 'altos'),
    'themes.php' => __('the Themes screen', 'altos'),
    'update.php' => __('the install and update screens', 'altos'),
];
$altos_uo_pages = [];
foreach ((array) ($altos_uo['allowedPages'] ?? []) as $altos_uo_file) {
    $altos_uo_pages[] = $altos_uo_page_names[$altos_uo_file] ?? (string) $altos_uo_file;
}
// The card names two screens like the design; the full list stays in the title of the text.
$altos_uo_pages_all = $altos_uo_pages;
if (count($altos_uo_pages_all) > 1) {
    $altos_uo_last = array_pop($altos_uo_pages_all);
    /* translators: 1: comma separated list of screens, 2: last screen */
    $altos_uo_pages_all = sprintf(__('%1$s and %2$s', 'altos'), implode(', ', $altos_uo_pages_all), $altos_uo_last);
} else {
    $altos_uo_pages_all = $altos_uo_pages ? $altos_uo_pages[0] : __('no screen', 'altos');
}
if (count($altos_uo_pages) > 2) {
    $altos_uo_pages_text = sprintf(
        /* translators: 1: first screen, 2: second screen, 3: number of further screens */
        __('%1$s, %2$s and %3$d more', 'altos'),
        $altos_uo_pages[0],
        $altos_uo_pages[1],
        count($altos_uo_pages) - 2
    );
} else {
    $altos_uo_pages_text = $altos_uo_pages_all;
}

$altos_uo_ttl_select = '<select class="altos-uo-inline" id="altos-uo-ttl" data-altos-key="ttl_hours" data-altos-type="integer" aria-label="' . esc_attr__('Cache valid for', 'altos') . '">';
foreach ([12, 24, 48, 72] as $altos_uo_hours) {
    /* translators: %d: number of hours */
    $altos_uo_ttl_select .= '<option value="' . esc_attr((string) $altos_uo_hours) . '"' . selected($altos_uo_ttl, $altos_uo_hours, false) . '>' . esc_html(sprintf(__('%d h', 'altos'), $altos_uo_hours)) . '</option>';
}
$altos_uo_ttl_select .= '</select>';
$altos_uo_interval_select = '<select class="altos-uo-inline" id="altos-uo-interval" data-altos-key="cron_interval" aria-label="' . esc_attr__('Background check', 'altos') . '">';
foreach ((array) ($altos_uo_text['intervals'] ?? []) as $altos_uo_value => $altos_uo_label) {
    $altos_uo_interval_select .= '<option value="' . esc_attr((string) $altos_uo_value) . '"' . selected($altos_uo_interval, (string) $altos_uo_value, false) . '>' . esc_html((string) $altos_uo_label) . '</option>';
}
$altos_uo_interval_select .= '</select>';

$altos_uo_strategies = [
    'ttl_extension' => [
        'title' => __('Longer cache', 'altos'),
        'text' => __('Keeps update data for longer instead of re-checking on busy admin screens.', 'altos'),
        /* translators: %s: number of hours */
        'checks' => sprintf(__('at most every %s h', 'altos'), '<span data-uo-ttl-text>' . (int) $altos_uo_ttl . '</span>'),
        'select' => $altos_uo_ttl_select,
        'selectLabel' => __('at most every', 'altos'),
        'best' => __('small sites, few admins', 'altos'),
    ],
    'page_specific' => [
        'title' => __('Page-specific', 'altos'),
        /* translators: %s: list of admin screens */
        'text' => sprintf(__('Checks only on %s, where you actually look for updates.', 'altos'), $altos_uo_pages_text),
        /* translators: %s: list of admin screens */
        'textTitle' => $altos_uo_pages_text !== $altos_uo_pages_all ? sprintf(__('Checks only on %s.', 'altos'), $altos_uo_pages_all) : '',
        'checks' => esc_html__('when you open those screens', 'altos'),
        'select' => '',
        'selectLabel' => '',
        'best' => __('most sites', 'altos'),
    ],
    'cron_only' => [
        'title' => __('Cron only', 'altos'),
        'text' => __('Checks in the background via WP-Cron, and on the update screens only (Updates, Plugins, Themes).', 'altos'),
        /* translators: %s: interval like "twice a day" */
        'checks' => sprintf(__('in the background, %s', 'altos'), '<span data-uo-interval-text>' . esc_html((string) ($altos_uo_text['intervals'][$altos_uo_interval] ?? $altos_uo_interval)) . '</span>'),
        'select' => $altos_uo_interval_select,
        'selectLabel' => __('in the background,', 'altos'),
        'best' => __('sites with a real server cron', 'altos'),
    ],
];
$altos_uo_kses_checks = ['span' => ['data-uo-ttl-text' => true, 'data-uo-interval-text' => true]];
$altos_uo_kses_select = ['select' => ['class' => true, 'id' => true, 'data-altos-key' => true, 'data-altos-type' => true, 'aria-label' => true], 'option' => ['value' => true, 'selected' => true]];
?>
<div class="altos-head altos-uo-head">
    <div>
        <h1><?php esc_html_e('Update Optimizer', 'altos'); ?></h1>
        <p><?php esc_html_e('Fewer update checks while you work, with update badges that stay accurate. Security updates are never hidden.', 'altos'); ?></p>
    </div>
</div>

<section class="altos-card altos-uo-card altos-uo-main" aria-labelledby="altos-uo-main">
    <div class="altos-uo-main__row" data-altos-row>
        <input type="checkbox" role="switch" class="altos-switch altos-uo-switch-lg" id="altos-uo-enabled" data-altos-key="enabled" aria-labelledby="altos-uo-main" aria-describedby="altos-uo-main-desc"<?php checked($altos_uo_enabled); ?>>
        <div class="altos-uo-main__text">
            <div class="altos-uo-main__title">
                <h2 class="altos-title" id="altos-uo-main"><?php esc_html_e('Update Optimizer', 'altos'); ?></h2>
                <span class="altos-uo-state" id="altos-uo-state" data-on="<?php echo $altos_uo_enabled ? '1' : '0'; ?>"><?php echo $altos_uo_enabled ? esc_html__('On', 'altos') : esc_html__('Off', 'altos'); ?></span>
            </div>
            <span class="altos-uo-main__desc" id="altos-uo-main-desc"><?php esc_html_e('Pick a strategy below, then turn it on. You can switch strategies at any time.', 'altos'); ?></span>
        </div>
    </div>
    <dl class="altos-uo-metrics">
        <div><dt><?php esc_html_e('Update checks today', 'altos'); ?></dt><dd title="<?php esc_attr_e('Not counted yet', 'altos'); ?>">–<span><?php esc_html_e('during admin requests', 'altos'); ?></span></dd></div>
        <div><dt><?php esc_html_e('Cost of one check', 'altos'); ?></dt><dd title="<?php esc_attr_e('Not measured yet', 'altos'); ?>">–<span><?php esc_html_e('ms of waiting', 'altos'); ?></span></dd></div>
        <div><dt><?php
        /* translators: %s: name of the strategy */
        printf(esc_html__('With %s', 'altos'), '<span data-uo-strategy-name>' . esc_html($altos_uo_strategies[$altos_uo_strategy]['title'] ?? '') . '</span>'); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped parts
        ?></dt><dd class="altos-uo-metrics__good" title="<?php esc_attr_e('Not counted yet', 'altos'); ?>">–<span><?php esc_html_e('checks a day', 'altos'); ?></span></dd></div>
    </dl>
</section>

<section class="altos-uo-strategy" aria-labelledby="altos-uo-strategy">
    <h2 class="altos-title" id="altos-uo-strategy"><?php esc_html_e('Strategy', 'altos'); ?></h2>
    <div class="altos-uo-strats" role="radiogroup" aria-labelledby="altos-uo-strategy" data-altos-row>
        <?php foreach ($altos_uo_strategies as $altos_uo_key => $altos_uo_item) : ?>
            <div class="altos-uo-strat<?php echo $altos_uo_key === $altos_uo_strategy ? ' is-selected' : ''; ?>" data-uo-card="<?php echo esc_attr($altos_uo_key); ?>">
                <span class="altos-uo-strat__head">
                    <label class="altos-uo-strat__label">
                        <input type="radio" class="altos-uo-strat__radio" name="altos-uo-strategy" value="<?php echo esc_attr($altos_uo_key); ?>" data-altos-key="strategy"<?php checked($altos_uo_strategy, $altos_uo_key); ?>>
                        <span class="altos-uo-strat__dot" aria-hidden="true"></span>
                        <span class="altos-uo-strat__name"><?php echo esc_html($altos_uo_item['title']); ?></span>
                    </label>
                    <?php if ($altos_uo_key === ($altos_uo['recommended'] ?? '')) : ?>
                        <span class="altos-uo-strat__rec"><?php esc_html_e('Recommended', 'altos'); ?></span>
                    <?php endif; ?>
                </span>
                <span class="altos-uo-strat__text"<?php echo !empty($altos_uo_item['textTitle']) ? ' title="' . esc_attr($altos_uo_item['textTitle']) . '"' : ''; ?>><?php echo esc_html($altos_uo_item['text']); ?></span>
                <span class="altos-uo-strat__foot">
                    <span class="altos-uo-strat__checks" data-uo-static><strong><?php esc_html_e('Checks:', 'altos'); ?></strong> <?php echo wp_kses($altos_uo_item['checks'], $altos_uo_kses_checks); ?></span>
                    <?php if ($altos_uo_item['select'] !== '') : ?>
                        <span class="altos-uo-strat__checks" data-uo-edit><strong><?php esc_html_e('Checks:', 'altos'); ?></strong> <?php echo esc_html($altos_uo_item['selectLabel']); ?> <?php echo wp_kses($altos_uo_item['select'], $altos_uo_kses_select); ?></span>
                    <?php endif; ?>
                    <span><strong><?php esc_html_e('Best for:', 'altos'); ?></strong> <?php echo esc_html($altos_uo_item['best']); ?></span>
                    <?php if ($altos_uo_key === 'cron_only' && !empty($altos_uo['cronDisabled'])) : ?>
                        <span class="altos-uo-amber"><?php echo wp_kses(__('WP-Cron is turned off on this site (<code>DISABLE_WP_CRON</code>). Background checks run only when a server cron calls wp-cron.php.', 'altos'), ['code' => []]); ?></span>
                    <?php endif; ?>
                </span>
            </div>
        <?php endforeach; ?>
    </div>
</section>

<?php
$altos_uo_counts = isset($altos_uo_fresh['counts']) && is_array($altos_uo_fresh['counts']) ? $altos_uo_fresh['counts'] : [];
$altos_uo_bar = $page->age_bar($altos_uo_fresh);
$altos_uo_count_labels = [
    'plugins' => __('Plugin updates available', 'altos'),
    'themes' => __('Theme updates available', 'altos'),
    'core' => __('WordPress updates available', 'altos'),
    'translations' => __('Translation updates available', 'altos'),
];
?>
<div class="altos-uo-row">
<section class="altos-card altos-uo-card altos-uo-fresh" aria-labelledby="altos-uo-fresh">
    <div class="altos-uo-fresh__head">
        <h2 class="altos-title" id="altos-uo-fresh"><?php esc_html_e('Update data', 'altos'); ?></h2>
        <span class="altos-uo-age" id="altos-uo-fresh-badge" data-tone="<?php echo esc_attr($altos_uo_bar['tone']); ?>"><span class="altos-uo-age__dot" aria-hidden="true"></span><span data-uo-age-text><?php echo esc_html($altos_uo_bar['label']); ?></span></span>
    </div>
    <div class="altos-uo-bar" aria-hidden="true">
        <div class="altos-uo-bar__track" id="altos-uo-meter" data-tone="<?php echo esc_attr($altos_uo_bar['tone']); ?>">
            <div class="altos-uo-bar__age" style="flex-grow:<?php echo esc_attr((string) $altos_uo_bar['segments'][0]); ?>"></div>
            <div class="altos-uo-bar__fresh" style="flex-grow:<?php echo esc_attr((string) $altos_uo_bar['segments'][1]); ?>"></div>
            <div class="altos-uo-bar__stale" style="flex-grow:<?php echo esc_attr((string) $altos_uo_bar['segments'][2]); ?>"></div>
        </div>
        <div class="altos-uo-bar__labels"><span><?php esc_html_e('now', 'altos'); ?></span><span id="altos-uo-limit"><?php echo esc_html($altos_uo_bar['limitText']); ?></span><span data-uo-bar-end><?php echo esc_html($altos_uo_bar['endText']); ?></span></div>
    </div>
    <dl class="altos-uo-kv">
        <?php foreach ($altos_uo_count_labels as $altos_uo_key => $altos_uo_label) :
            $altos_uo_n = (int) ($altos_uo_counts[$altos_uo_key] ?? 0);
            ?>
            <div<?php echo in_array($altos_uo_key, ['core', 'translations'], true) && $altos_uo_n === 0 ? ' hidden' : ''; ?>><dt><?php echo esc_html($altos_uo_label); ?></dt><dd data-uo-count="<?php echo esc_attr($altos_uo_key); ?>"><?php echo esc_html((string) $altos_uo_n); ?></dd></div>
        <?php endforeach; ?>
        <div><dt><?php esc_html_e('Last check', 'altos'); ?></dt><dd id="altos-uo-last" title="<?php echo esc_attr($page->checks_title($altos_uo_fresh)); ?>"><?php echo esc_html($page->last_check_text($altos_uo_fresh)); ?></dd></div>
    </dl>
    <button type="button" class="altos-uo-btn" id="altos-uo-check" title="<?php esc_attr_e('Runs the plugin, theme and core checks right away, whatever the strategy.', 'altos'); ?>"><?php esc_html_e('Check for updates now', 'altos'); ?></button>
    <div class="altos-uo-opt" data-altos-row>
        <label class="altos-uo-opt__text" for="altos-uo-stale">
            <span class="altos-uo-opt__name"><?php esc_html_e('Show the age of update data', 'altos'); ?></span>
            <span class="altos-uo-opt__desc"><?php esc_html_e('A notice on the Plugins, Themes and Updates screens when the last check is older than an hour.', 'altos'); ?></span>
        </label>
        <input type="checkbox" role="switch" class="altos-switch" id="altos-uo-stale" data-altos-key="show_stale_indicator"<?php checked(!empty($altos_uo['showStale'])); ?>>
    </div>
</section>

<section class="altos-card altos-uo-card altos-uo-hosts" aria-labelledby="altos-uo-hosts">
    <div class="altos-uo-hosts__head">
        <h2 class="altos-title" id="altos-uo-hosts"><?php esc_html_e('Third-party update checks', 'altos'); ?></h2>
        <span class="altos-uo-hosts__sub"><?php esc_html_e('Premium plugins with their own updater. Throttle only the ones you trust to update on schedule.', 'altos'); ?></span>
    </div>
    <p class="altos-uo-hosts__warn altos-uo-amber" id="altos-uo-hosts-ttl"<?php echo $altos_uo_strategy === 'ttl_extension' ? '' : ' hidden'; ?>><?php esc_html_e('Throttling applies only with the Page-specific and Cron only strategies.', 'altos'); ?></p>
    <ul class="altos-uo-hosts__list">
        <?php
        $altos_uo_plugins = isset($altos_uo['plugins']) && is_array($altos_uo['plugins']) ? $altos_uo['plugins'] : [];
        foreach ($altos_uo_plugins as $altos_uo_i => $altos_uo_plugin) :
            $altos_uo_endpoint = (string) ($altos_uo_plugin['endpoint'] ?? '');
            $altos_uo_name = (string) ($altos_uo_plugin['name'] ?? $altos_uo_endpoint);
            ?>
            <li class="altos-uo-host-row">
                <span class="altos-uo-host-row__text">
                    <span class="altos-uo-host-row__name"><?php echo esc_html($altos_uo_name); ?></span>
                    <code class="altos-uo-host-row__host"><?php echo esc_html($altos_uo_endpoint); ?></code>
                </span>
                <span class="altos-uo-host-row__calls" title="<?php esc_attr_e('Not counted yet', 'altos'); ?>"><?php esc_html_e('– calls today', 'altos'); ?></span>
                <input type="checkbox" role="switch" class="altos-switch altos-uo-host" id="<?php echo esc_attr('altos-uo-host-' . $altos_uo_i); ?>" data-uo-endpoint="<?php echo esc_attr($altos_uo_endpoint); ?>" aria-label="<?php
                /* translators: %s: plugin name */
                echo esc_attr(sprintf(__('Throttle %s', 'altos'), $altos_uo_name));
                ?>" title="<?php esc_attr_e('While the optimizer is on, requests to this host made in wp-admin get an error answer. WP-Cron, WP-CLI, the update screens, Check again and plugin installs still reach it.', 'altos'); ?>"<?php checked(!empty($altos_uo_plugin['blocked'])); ?>>
            </li>
        <?php endforeach; ?>
        <?php if (!$altos_uo_plugins) : ?>
            <li class="altos-uo-host-row altos-uo-host-row--empty"><?php esc_html_e('None of the installed plugins uses an updater ALTOS knows. You can still add hosts below.', 'altos'); ?></li>
        <?php endif; ?>
    </ul>
    <details class="altos-uo-custom"<?php echo !empty($altos_uo['customBlacklist']) || !empty($altos_uo['whitelist']) ? ' open' : ''; ?>>
        <summary><?php esc_html_e('Custom hosts', 'altos'); ?></summary>
        <div class="altos-uo-custom__field" data-altos-row id="altos-uo-blacklist-row">
            <label for="altos-uo-blacklist"><?php esc_html_e('Other hosts to throttle', 'altos'); ?></label>
            <span class="altos-uo-custom__desc" id="altos-uo-blacklist-desc"><?php esc_html_e('One per line. A request is throttled when its URL contains the text.', 'altos'); ?></span>
            <textarea class="altos-field" id="altos-uo-blacklist" rows="3" aria-describedby="altos-uo-blacklist-desc" placeholder="example.com/api/license" spellcheck="false"><?php echo esc_textarea(implode("\n", (array) ($altos_uo['customBlacklist'] ?? []))); ?></textarea>
        </div>
        <div class="altos-uo-custom__field" data-altos-row id="altos-uo-whitelist-row">
            <label for="altos-uo-whitelist"><?php esc_html_e('Always allow', 'altos'); ?></label>
            <span class="altos-uo-custom__desc" id="altos-uo-whitelist-desc"><?php esc_html_e('One per line. With Page-specific and Cron only, requests whose URL contains the text are never throttled, update checks to WordPress.org included.', 'altos'); ?></span>
            <textarea class="altos-field" id="altos-uo-whitelist" rows="2" data-altos-key="plugin_updater_whitelist" data-altos-type="list" aria-describedby="altos-uo-whitelist-desc" spellcheck="false"><?php echo esc_textarea(implode("\n", (array) ($altos_uo['whitelist'] ?? []))); ?></textarea>
        </div>
    </details>
</section>
</div>

<div class="altos-uo-info">
    <svg class="altos-uo-info__icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M12 3l8 3v6c0 4.5-3.4 8.3-8 9-4.6-.7-8-4.5-8-9V6z"></path></svg>
    <span><?php esc_html_e('ALTOS only spaces out the update checks WordPress and your plugins already make. It adds no endpoints, sends no data, and never fakes a “no updates” answer.', 'altos'); ?></span>
</div>
