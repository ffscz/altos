<?php
/**
 * ALTOS view: Overview (design screen 01). Rendered by ALTOS_Page_Overview (includes/admin-ui/pages/page-overview.php).
 * Variables from ALTOS_UI_Page::render(): $page, $data, $section, $mode. Read only; view-overview.js switches the
 * range of the screen card, view-change-log.js runs the Undo button.
 */

if (!defined('ABSPATH')) {
    exit;
}

$altos_o = 'ALTOS_Page_Overview';
$altos_links = isset($data['links']) && is_array($data['links']) ? $data['links'] : [];
$altos_link = static function (string $key) use ($altos_links): string {
    return (string) ($altos_links[$key] ?? '');
};
$altos_perf = isset($data['perf']) && is_array($data['perf']) ? $data['perf'] : ['installed' => false, 'samples' => 0, 'days' => 30];
$altos_fe = isset($data['frontend']) && is_array($data['frontend']) ? $data['frontend'] : [];
$altos_rules = isset($data['rules']) && is_array($data['rules']) ? $data['rules'] : [];
$altos_sugg = isset($data['suggestions']) && is_array($data['suggestions']) ? $data['suggestions'] : ['open' => 0, 'high' => 0];
$altos_loader = isset($data['loader']) && is_array($data['loader']) ? $data['loader'] : ['state' => 'unknown'];
$altos_setup = isset($data['setup']) && is_array($data['setup']) ? $data['setup'] : ['steps' => [], 'done' => 0, 'total' => 4];
$altos_attention = isset($data['attention']) && is_array($data['attention']) ? $data['attention'] : [];
$altos_changes = isset($data['changes']) && is_array($data['changes']) ? $data['changes'] : ['installed' => false, 'items' => []];
$altos_active = (int) ($data['activePlugins'] ?? 0);
$altos_samples = (int) ($altos_perf['samples'] ?? 0);
$altos_days = (int) ($altos_perf['days'] ?? 30);
$altos_open = (int) ($altos_sugg['open'] ?? 0);
$altos_ms = static function ($v) use ($altos_o): string {
    $v = (float) $v;
    return $altos_o::num($v, $v < 10 ? 1 : 0);
};
?>
<div class="altos-head altos-ov-head">
    <div>
        <h1><?php esc_html_e('Overview', 'altos'); ?></h1>
        <p><?php esc_html_e('What ALTOS skips, where it skips it, and how long your admin screens take.', 'altos'); ?></p>
    </div>
    <div class="altos-cluster">
        <?php if ($altos_samples > 0) :
            $altos_ago = $altos_o::days_since((string) ($altos_perf['lastDay'] ?? ''), method_exists('SAPM_Perf_Store', 'day_offset') ? SAPM_Perf_Store::day_offset(0) : '');
            if ($altos_ago === null) {
                $altos_updated = '';
            } elseif ($altos_ago === 0) {
                $altos_updated = __('updated today', 'altos');
            } elseif ($altos_ago === 1) {
                $altos_updated = __('updated yesterday', 'altos');
            } else {
                /* translators: %d: number of days */
                $altos_updated = sprintf(__('updated %d days ago', 'altos'), $altos_ago);
            }
            ?>
            <span class="altos-ov-based"><?php
            /* translators: %s: number of sampled admin requests */
            $altos_based = sprintf(_n('Based on %s sampled request', 'Based on %s sampled requests', $altos_samples, 'altos'), $altos_o::num((float) $altos_samples));
            echo esc_html($altos_updated !== '' ? $altos_based . ', ' . $altos_updated : $altos_based);
            ?></span>
        <?php endif; ?>
    </div>
</div>

<?php
// -- Setup: one row of four steps --------------------------------------------------------
$altos_steps = (array) ($altos_setup['steps'] ?? []);
$altos_done = (int) ($altos_setup['done'] ?? 0);
$altos_total = max(1, (int) ($altos_setup['total'] ?? 4));
$altos_loader_text = [
    'ok' => (string) ($altos_loader['path'] ?? '') !== '' ? (string) $altos_loader['path'] : __('Running', 'altos'),
    'missing' => __('Not installed', 'altos'),
    'outdated' => __('Outdated version', 'altos'),
    'inactive' => __('Installed, did not run', 'altos'),
    'unknown' => __('State unknown', 'altos'),
];
$altos_step_list = [
    'loader' => [
        __('Loader installed', 'altos'),
        $altos_loader_text[(string) ($altos_loader['state'] ?? 'unknown')] ?? $altos_loader_text['unknown'],
        'maintenance',
    ],
    'sampling' => [
        __('Performance sampled', 'altos'),
        $altos_samples > 0
            /* translators: 1: number of days, 2: number of requests */
            ? sprintf(_n('%1$d days, %2$s request', '%1$d days, %2$s requests', $altos_samples, 'altos'), $altos_days, $altos_o::num((float) $altos_samples))
            /* translators: %d: number of days */
            : sprintf(__('No samples in the last %d days', 'altos'), $altos_days),
        'performance',
    ],
    'suggestions' => [
        __('Review suggestions', 'altos'),
        $altos_open > 0
            /* translators: %d: number of open suggestions */
            ? sprintf(_n('%d waiting for you', '%d waiting for you', $altos_open, 'altos'), $altos_open)
            : ($altos_samples > 0 ? __('Nothing open', 'altos') : __('Needs samples first', 'altos')),
        'suggestions',
    ],
    'frontend' => [
        __('Frontend optimizer', 'altos'),
        !empty($altos_steps['frontend']) ? __('Optional: on', 'altos') : __('Optional: off for now', 'altos'),
        'frontend',
    ],
];
$altos_progress = (int) round($altos_done * 100 / $altos_total);
?>
<section class="altos-card altos-ov-setup" aria-labelledby="altos-ov-setup-title">
    <div class="altos-ov-setup__lead">
        <h2 class="altos-title" id="altos-ov-setup-title"><?php esc_html_e('Setup', 'altos'); ?></h2>
        <div class="altos-ov-setup__progress">
            <span class="altos-ov-track" role="progressbar" aria-labelledby="altos-ov-setup-title" aria-valuemin="0" aria-valuemax="<?php echo esc_attr((string) $altos_total); ?>" aria-valuenow="<?php echo esc_attr((string) $altos_done); ?>"><i style="width:<?php echo esc_attr((string) $altos_progress); ?>%"></i></span>
            <span><?php
            /* translators: 1: steps done, 2: all steps */
            echo esc_html(sprintf(__('%1$d of %2$d', 'altos'), $altos_done, $altos_total));
            ?></span>
        </div>
    </div>
    <ol class="altos-ov-steps">
        <?php
        $altos_i = 0;
        $altos_next = true;
        foreach ($altos_step_list as $altos_key => $altos_step) :
            $altos_i++;
            $altos_ok = !empty($altos_steps[$altos_key]);
            $altos_state = $altos_ok ? 'done' : ($altos_next ? 'next' : 'todo');
            if (!$altos_ok) {
                $altos_next = false;
            }
            ?>
            <li data-ov-step="<?php echo esc_attr($altos_state); ?>">
                <span class="altos-ov-step__mark" aria-hidden="true"><?php echo $altos_ok ? ALTOS_UI_Icons::icon('check') : esc_html((string) $altos_i); // phpcs:ignore WordPress.Security.EscapeOutput -- static icon or escaped number ?></span>
                <span class="altos-ov-step__text">
                    <a href="<?php echo esc_url($altos_link($altos_step[2])); ?>"><?php echo esc_html($altos_step[0]); ?></a>
                    <span><?php echo esc_html($altos_step[1]); ?><span class="altos-sr"><?php echo esc_html($altos_ok ? __('(done)', 'altos') : __('(to do)', 'altos')); ?></span></span>
                </span>
            </li>
        <?php endforeach; ?>
    </ol>
</section>

<?php
// -- KPIs ---------------------------------------------------------------------------------
$altos_daily = isset($altos_perf['daily']) && is_array($altos_perf['daily']) ? $altos_perf['daily'] : [];
$altos_peak = 0.0;
foreach ($altos_daily as $altos_d) {
    $altos_peak = max($altos_peak, (float) $altos_d['p50_ms']);
}
$altos_loaded = (float) ($altos_perf['pluginsLoaded'] ?? 0);
$altos_avg = (float) ($altos_perf['avg_ms'] ?? 0);
$altos_plugins_ms = (float) ($altos_perf['pluginsMs'] ?? 0);
$altos_hooks_ms = (float) ($altos_perf['hooksMs'] ?? 0);
$altos_no_data = static function () {
    echo '<span class="altos-ov-kpi__value"><b aria-hidden="true">–</b><span class="altos-sr">' . esc_html__('No data', 'altos') . '</span></span>';
};
$altos_no_base = __('No measurement without ALTOS yet', 'altos');
?>
<div class="altos-ov-kpis">
    <section class="altos-card altos-ov-kpi" aria-labelledby="altos-ov-kpi-time">
        <div class="altos-ov-kpi__head">
            <h2 class="altos-title" id="altos-ov-kpi-time"><?php esc_html_e('Admin load time', 'altos'); ?></h2>
            <?php /* translators: %d: number of days */ ?>
            <span title="<?php esc_attr_e('Average time of a sampled admin request on the server, from its start to its end.', 'altos'); ?>"><?php echo esc_html(sprintf(__('average, %d days', 'altos'), $altos_days)); ?></span>
        </div>
        <?php if ($altos_samples > 0) : ?>
            <span class="altos-ov-kpi__value"><b><?php echo esc_html($altos_ms($altos_avg)); ?></b><span><?php esc_html_e('ms', 'altos'); ?></span></span>
            <span class="altos-ov-kpi__note" title="<?php esc_attr_e('Plugin time is the loading of their files plus the work in their hooks.', 'altos'); ?>"><?php
            echo esc_html(sprintf(
                /* translators: 1: plugin time in milliseconds, 2: share of the load time */
                __('plugins %1$s ms of it (%2$s)', 'altos'),
                $altos_ms($altos_plugins_ms),
                ($altos_avg > 0 ? (int) round(min($altos_plugins_ms, $altos_avg) * 100 / $altos_avg) : 0) . "\u{00A0}%"
            ));
            ?></span>
            <span class="altos-ov-spark" aria-hidden="true"><?php
            foreach ($altos_daily as $altos_d) :
                $altos_h = $altos_peak > 0 && (int) $altos_d['n'] > 0 ? max(4, (int) round((float) $altos_d['p50_ms'] * 36 / $altos_peak)) : 3;
                ?><i style="height:<?php echo esc_attr((string) $altos_h); ?>px"<?php echo (int) $altos_d['n'] > 0 ? ' data-on' : ''; ?>></i><?php
            endforeach;
            ?></span>
        <?php else : ?>
            <?php $altos_no_data(); ?>
            <span class="altos-ov-kpi__note"><?php
            echo esc_html(!empty($altos_perf['installed'])
                ? __('No sampled admin requests yet. Browse a few admin screens and the numbers appear here.', 'altos')
                : __('The measurement table is created on the next admin page load.', 'altos'));
            ?></span>
        <?php endif; ?>
    </section>

    <section class="altos-card altos-ov-kpi" aria-labelledby="altos-ov-kpi-plugins">
        <div class="altos-ov-kpi__head">
            <h2 class="altos-title" id="altos-ov-kpi-plugins"><?php esc_html_e('Plugins loaded', 'altos'); ?></h2>
            <span title="<?php esc_attr_e('Average number of the currently active plugins that loaded on a sampled admin request, rounded to a whole plugin.', 'altos'); ?>"><?php esc_html_e('per admin screen', 'altos'); ?></span>
        </div>
        <?php if ($altos_samples > 0) :
            // A count of plugins is a whole number: the average is rounded, and the skipped count is the rest.
            $altos_loaded = (float) min($altos_active, (int) round($altos_loaded));
            ?>
            <span class="altos-ov-kpi__value"><b><?php echo esc_html($altos_o::num($altos_loaded, 0)); ?></b><span><?php
            /* translators: %d: number of active plugins */
            echo esc_html(sprintf(__('of %d', 'altos'), $altos_active));
            ?></span></span>
            <span class="altos-ov-kpi__note"><?php
            $altos_off = max(0, (int) round($altos_active - $altos_loaded));
            /* translators: %d: number of plugins */
            echo esc_html(sprintf(_n('%d plugin skipped on an average screen', '%d plugins skipped on an average screen', $altos_off, 'altos'), $altos_off));
            ?></span>
            <?php if ($altos_active > 0) :
                $altos_n = min(40, max(1, $altos_active));
                $altos_on = (int) round(min($altos_loaded, (float) $altos_active) * $altos_n / $altos_active);
                ?>
                <span class="altos-meter altos-ov-segs" style="--altos-v:<?php echo esc_attr((string) round($altos_on * 100 / $altos_n, 3)); ?>;--altos-n:<?php echo esc_attr((string) $altos_n); ?>" aria-hidden="true"></span>
            <?php endif; ?>
        <?php else : ?>
            <?php $altos_no_data(); ?>
            <?php /* translators: %d: number of active plugins */ ?>
            <span class="altos-ov-kpi__note"><?php echo esc_html(sprintf(__('%d active plugins', 'altos'), $altos_active)); ?></span>
        <?php endif; ?>
    </section>

    <section class="altos-card altos-ov-kpi" aria-labelledby="altos-ov-kpi-db">
        <div class="altos-ov-kpi__head">
            <h2 class="altos-title" id="altos-ov-kpi-db"><?php esc_html_e('DB queries', 'altos'); ?></h2>
            <span><?php esc_html_e('per admin request', 'altos'); ?></span>
        </div>
        <?php if ($altos_samples > 0) : ?>
            <span class="altos-ov-kpi__value"><b><?php echo esc_html($altos_o::num((float) ($altos_perf['avg_queries'] ?? 0))); ?></b><span><?php esc_html_e('queries', 'altos'); ?></span></span>
            <span class="altos-ov-kpi__note"><?php echo esc_html($altos_no_base); ?></span>
            <span class="altos-meter altos-ov-segs" style="--altos-v:0;--altos-n:24" aria-hidden="true"></span>
        <?php else : ?>
            <?php $altos_no_data(); ?>
            <span class="altos-ov-kpi__note"><?php esc_html_e('Measured on sampled admin requests.', 'altos'); ?></span>
        <?php endif; ?>
    </section>

    <section class="altos-card altos-ov-kpi" aria-labelledby="altos-ov-kpi-mem">
        <div class="altos-ov-kpi__head">
            <h2 class="altos-title" id="altos-ov-kpi-mem"><?php esc_html_e('Peak memory', 'altos'); ?></h2>
            <span><?php esc_html_e('per admin request', 'altos'); ?></span>
        </div>
        <?php if ($altos_samples > 0 && isset($altos_perf['avg_mem_mb']) && $altos_perf['avg_mem_mb'] !== null) : ?>
            <span class="altos-ov-kpi__value"><b><?php echo esc_html($altos_o::num((float) $altos_perf['avg_mem_mb'], 1)); ?></b><span><?php esc_html_e('MB', 'altos'); ?></span></span>
            <span class="altos-ov-kpi__note"><?php echo esc_html($altos_no_base); ?></span>
            <span class="altos-meter altos-ov-segs" style="--altos-v:0;--altos-n:24" aria-hidden="true"></span>
        <?php else : ?>
            <?php $altos_no_data(); ?>
            <span class="altos-ov-kpi__note"><?php esc_html_e('Measured on sampled admin requests.', 'altos'); ?></span>
        <?php endif; ?>
    </section>
</div>

<?php
// -- Needs your attention -------------------------------------------------------------------
$altos_count = count($altos_attention);
?>
<section class="altos-card altos-ov-box" aria-labelledby="altos-ov-attention">
    <div class="altos-ov-box__head">
        <h2 class="altos-title" id="altos-ov-attention"><?php esc_html_e('Needs your attention', 'altos'); ?></h2>
        <?php if ($altos_count > 0) : ?>
            <?php /* translators: %d: number of items */ ?>
            <span class="altos-ov-count" aria-label="<?php echo esc_attr(sprintf(_n('%d item', '%d items', $altos_count, 'altos'), $altos_count)); ?>"><?php echo esc_html((string) $altos_count); ?></span>
        <?php endif; ?>
    </div>
    <?php if ($altos_count === 0) : ?>
        <div class="altos-ov-clear">
            <span class="altos-ov-tile" data-ov-tone="ok" aria-hidden="true"><?php echo ALTOS_UI_Icons::icon('check'); // phpcs:ignore WordPress.Security.EscapeOutput -- static icon ?></span>
            <span class="altos-ov-item__text">
                <strong><?php esc_html_e('Nothing needs your attention', 'altos'); ?></strong>
                <span><?php esc_html_e('The loader, the dependency map, the request type rules, the update data and the frontend rules are all fine, and no high-confidence suggestion is waiting.', 'altos'); ?></span>
            </span>
        </div>
    <?php else : ?>
        <ul class="altos-ov-rows">
            <?php foreach ($altos_attention as $altos_item) :
                $altos_tone = in_array($altos_item['tone'] ?? '', ['danger', 'warn', 'info'], true) ? (string) $altos_item['tone'] : 'info';
                $altos_tone_text = ['danger' => __('Problem', 'altos'), 'warn' => __('Warning', 'altos'), 'info' => __('Info', 'altos')];
                $altos_id = 'altos-ov-att-' . sanitize_key((string) ($altos_item['id'] ?? ''));
                ?>
                <li class="altos-ov-item" data-altos-attention="<?php echo esc_attr((string) ($altos_item['id'] ?? '')); ?>">
                    <span class="altos-ov-tile" data-ov-tone="<?php echo esc_attr($altos_tone); ?>" aria-hidden="true"><?php echo ALTOS_UI_Icons::icon((string) ($altos_item['icon'] ?? 'info')); // phpcs:ignore WordPress.Security.EscapeOutput -- icon name from the page class ?></span>
                    <span class="altos-ov-item__text">
                        <strong id="<?php echo esc_attr($altos_id); ?>"><span class="altos-sr"><?php echo esc_html($altos_tone_text[$altos_tone] . ': '); ?></span><?php echo esc_html((string) ($altos_item['title'] ?? '')); ?></strong>
                        <span><?php echo esc_html((string) ($altos_item['text'] ?? '')); ?></span>
                    </span>
                    <?php if ((string) ($altos_item['url'] ?? '') !== '') : ?>
                        <a class="altos-btn altos-btn--lg" href="<?php echo esc_url((string) $altos_item['url']); ?>" aria-describedby="<?php echo esc_attr($altos_id); ?>"><?php echo esc_html((string) ($altos_item['action'] ?? __('Open', 'altos'))); ?></a>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>

<?php
// -- Load time by admin screen (2/3) and rule coverage (1/3) ---------------------------------------
$altos_times = isset($altos_perf['screenTimes']) && is_array($altos_perf['screenTimes']) ? $altos_perf['screenTimes'] : [];
$altos_ranges = [
    '24h' => __('24 h', 'altos'),
    '7d' => __('7 days', 'altos'),
    '30d' => __('30 days', 'altos'),
];
$altos_range = $altos_o::RANGE_DEFAULT;
?>
<div class="altos-ov-pair">
    <section class="altos-card altos-ov-chart" aria-labelledby="altos-ov-chart-title" style="--ov-grow:2;--ov-basis:520px">
        <div class="altos-ov-chart__head">
            <div class="altos-ov-chart__title">
                <h2 class="altos-title" id="altos-ov-chart-title"><?php esc_html_e('Load time by admin screen', 'altos'); ?></h2>
                <span><?php esc_html_e('Median load time with the plugins that load there now', 'altos'); ?></span>
            </div>
            <div class="altos-seg" role="group" aria-label="<?php esc_attr_e('Time range', 'altos'); ?>" data-ov-range>
                <?php foreach ($altos_ranges as $altos_rk => $altos_rl) : ?>
                    <button type="button" data-altos-value="<?php echo esc_attr($altos_rk); ?>" data-label="<?php echo esc_attr($altos_rl); ?>" aria-pressed="<?php echo $altos_rk === $altos_range ? 'true' : 'false'; ?>" aria-controls="altos-ov-range-<?php echo esc_attr($altos_rk); ?>"><?php echo esc_html($altos_rl); ?></button>
                <?php endforeach; ?>
            </div>
        </div>
        <div class="altos-ov-legend">
            <span data-ov-key="now"><?php esc_html_e('Median', 'altos'); ?></span>
            <span data-ov-key="ci" title="<?php esc_attr_e('With 95 % certainty the real median lies in this range. Fewer samples give a wider range.', 'altos'); ?>"><?php esc_html_e('Range of the median', 'altos'); ?></span>
        </div>
        <?php foreach ($altos_ranges as $altos_rk => $altos_rl) :
            $altos_set = isset($altos_times[$altos_rk]) && is_array($altos_times[$altos_rk]) ? $altos_times[$altos_rk] : ['rows' => [], 'max' => 0.0];
            $altos_rows_r = is_array($altos_set['rows'] ?? null) ? $altos_set['rows'] : [];
            $altos_top_r = (float) ($altos_set['max'] ?? 0);
            $altos_hidden = (int) ($altos_set['hidden'] ?? 0);
            ?>
            <div class="altos-ov-panel" id="altos-ov-range-<?php echo esc_attr($altos_rk); ?>" data-ov-panel="<?php echo esc_attr($altos_rk); ?>"<?php echo $altos_rk === $altos_range ? '' : ' hidden'; ?>>
                <?php if (!$altos_rows_r || $altos_top_r <= 0) : ?>
                    <p class="altos-ov-chart__empty"><?php
                    echo esc_html($altos_hidden > 0
                        /* translators: 1: number of screens, 2: minimum number of samples */
                        ? sprintf(_n('%1$d screen has fewer than %2$d samples in this range.', '%1$d screens have fewer than %2$d samples in this range.', $altos_hidden, 'altos'), $altos_hidden, $altos_o::FEW_MIN)
                        : __('No sampled admin screens in this range yet.', 'altos'));
                    ?></p>
                <?php else : ?>
                    <ul class="altos-ov-screens">
                        <?php foreach ($altos_rows_r as $altos_sr) :
                            $altos_w = max(1, min(100, (int) round((float) $altos_sr['p50_ms'] * 100 / $altos_top_r)));
                            $altos_lo = max(0, min(100, (int) round((float) $altos_sr['lo_ms'] * 100 / $altos_top_r)));
                            $altos_hi = max($altos_lo, min(100, (int) round((float) $altos_sr['hi_ms'] * 100 / $altos_top_r)));
                            $altos_n = (int) $altos_sr['samples'];
                            ?>
                            <li<?php echo !empty($altos_sr['few']) ? ' data-ov-few' : ''; ?>>
                                <span class="altos-ov-screens__name" title="<?php echo esc_attr((string) $altos_sr['key']); ?>"><?php echo esc_html((string) $altos_sr['label']); ?></span>
                                <span class="altos-ov-screens__bars" aria-hidden="true"><i data-ov-key="now" style="width:<?php echo esc_attr((string) $altos_w); ?>%"></i><b data-ov-key="ci" style="left:<?php echo esc_attr((string) $altos_lo); ?>%;width:<?php echo esc_attr((string) ($altos_hi - $altos_lo)); ?>%"></b></span>
                                <span class="altos-ov-screens__ms"><strong><?php echo esc_html($altos_ms($altos_sr['p50_ms'])); ?></strong>&nbsp;<span><?php esc_html_e('ms', 'altos'); ?></span><span class="altos-ov-screens__n"><?php
                                echo esc_html(!empty($altos_sr['few'])
                                    /* translators: %d: number of samples */
                                    ? sprintf(__('few samples (%d)', 'altos'), $altos_n)
                                    /* translators: %d: number of samples */
                                    : sprintf(_n('%d sample', '%d samples', $altos_n, 'altos'), $altos_n));
                                ?></span><span class="altos-sr"><?php
                                /* translators: 1: lower end in milliseconds, 2: upper end in milliseconds */
                                echo esc_html(sprintf(__('range of the median %1$s to %2$s ms', 'altos'), $altos_ms($altos_sr['lo_ms']), $altos_ms($altos_sr['hi_ms'])));
                                ?></span></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php if ($altos_hidden > 0) : ?>
                        <p class="altos-ov-screens__more"><?php
                        /* translators: %d: number of screens */
                        echo esc_html(sprintf(_n('%d more screen not shown (fewer samples or less time).', '%d more screens not shown (fewer samples or less time).', $altos_hidden, 'altos'), $altos_hidden));
                        ?></p>
                    <?php endif; ?>
                    <div class="altos-ov-axis" aria-hidden="true">
                        <span></span>
                        <span class="altos-ov-axis__scale"><?php
                        for ($altos_k = 0; $altos_k <= 4; $altos_k++) {
                            $altos_tick = $altos_k === 0 ? '0' : $altos_ms($altos_top_r * $altos_k / 4);
                            echo '<span>' . esc_html($altos_k === 4 ? $altos_tick . "\u{00A0}" . __('ms', 'altos') : $altos_tick) . '</span>';
                        }
                        ?></span>
                        <span></span>
                    </div>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </section>

    <section class="altos-card altos-ov-cov" aria-labelledby="altos-ov-coverage" style="--ov-grow:1;--ov-basis:300px">
        <div class="altos-ov-cov__head">
            <h2 class="altos-title" id="altos-ov-coverage"><?php esc_html_e('Rule coverage', 'altos'); ?></h2>
            <span><?php esc_html_e('Inheritance: Global → Group → Screen', 'altos'); ?></span>
        </div>
        <?php
        $altos_last = '';
        if (!empty($altos_changes['items'][0]['when'])) {
            $altos_last = (string) $altos_changes['items'][0]['when'];
        }
        $altos_rows = [
            [__('Admin screens with own rules', 'altos'), (string) (int) ($altos_rules['adminScreens'] ?? 0)],
            [
                __('Frontend page types', 'altos'),
                (int) ($altos_rules['frontendContexts'] ?? 0) > 0
                    /* translators: 1: page types with own rules, 2: page types */
                    ? sprintf(__('%1$d of %2$d', 'altos'), (int) ($altos_rules['frontendTypes'] ?? 0), (int) $altos_rules['frontendContexts'])
                    : (string) (int) ($altos_rules['frontendTypes'] ?? 0),
            ],
            [
                __('Request types', 'altos'),
                /* translators: 1: request types not set to Load all, 2: request types */
                sprintf(__('%1$d of %2$d', 'altos'), (int) ($altos_rules['requestTypes'] ?? 0), (int) ($altos_rules['requestTypesTotal'] ?? 4)),
            ],
            [
                __('Conditions', 'altos'),
                /* translators: %d: number of active conditions */
                sprintf(__('%d active', 'altos'), (int) ($altos_rules['conditions'] ?? 0)),
            ],
        ];
        if (isset($data['protectedPlugins']) && $data['protectedPlugins'] !== null) {
            $altos_rows[] = [__('Protected plugins', 'altos'), (string) (int) $data['protectedPlugins']];
        }
        if ($altos_last !== '') {
            $altos_rows[] = [__('Last change', 'altos'), $altos_last];
        }
        ?>
        <dl class="altos-list">
            <?php foreach ($altos_rows as $altos_r) : ?>
                <div class="altos-li"><dt><?php echo esc_html($altos_r[0]); ?></dt><dd><?php echo esc_html($altos_r[1]); ?></dd></div>
            <?php endforeach; ?>
        </dl>
        <div class="altos-ov-cov__foot">
            <a class="altos-btn altos-btn--xl" href="<?php echo esc_url($altos_link('adminScreens')); ?>"><?php esc_html_e('Open admin screen rules', 'altos'); ?></a>
        </div>
    </section>
</div>

<?php
// -- Heaviest plugins and recent changes, two columns ---------------------------------------------
$altos_top = isset($altos_perf['top']) && is_array($altos_perf['top']) ? $altos_perf['top'] : [];
$altos_max = 0.0;
foreach ($altos_top as $altos_row) {
    $altos_max = max($altos_max, (float) $altos_row['avg_ms']);
}
$altos_screens = (int) ($altos_perf['screens'] ?? 0);
$altos_items = isset($altos_changes['items']) && is_array($altos_changes['items']) ? $altos_changes['items'] : [];
?>
<div class="altos-ov-pair">
    <section class="altos-card altos-ov-box" aria-labelledby="altos-ov-heavy" style="--ov-basis:420px">
        <div class="altos-ov-box__head">
            <h2 class="altos-title" id="altos-ov-heavy"><?php esc_html_e('Heaviest plugins', 'altos'); ?></h2>
            <span><?php esc_html_e('avg. load time when loaded', 'altos'); ?></span>
        </div>
        <?php if (!$altos_top) : ?>
            <?php ALTOS_UI_Components::empty_state(__('No plugin measurements yet', 'altos'), esc_html__('Plugin load times appear here once ALTOS has sampled a few admin requests.', 'altos')); ?>
        <?php else : ?>
            <ul class="altos-ov-rows altos-ov-heavy">
                <?php foreach ($altos_top as $altos_row) :
                    $altos_skip = max(0, $altos_screens - (int) $altos_row['screens']);
                    ?>
                    <li>
                        <span class="altos-ov-item__text">
                            <span class="altos-ov-heavy__name altos-trunc" title="<?php echo esc_attr((string) $altos_row['file']); ?>"><?php echo esc_html((string) $altos_row['name']); ?></span>
                            <span><?php
                            /* translators: 1: sampled screens without the plugin, 2: sampled screens */
                            echo esc_html(sprintf(__('Skipped on %1$d of %2$d sampled screens', 'altos'), $altos_skip, $altos_screens));
                            ?></span>
                        </span>
                        <span class="altos-ov-heavy__bar" aria-hidden="true"><i style="width:<?php echo esc_attr((string) ($altos_max > 0 ? max(1, (int) round((float) $altos_row['avg_ms'] * 100 / $altos_max)) : 0)); ?>%"></i></span>
                        <span class="altos-ov-heavy__ms"><?php echo esc_html($altos_ms($altos_row['avg_ms'])); ?> <span><?php esc_html_e('ms', 'altos'); ?></span></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <a class="altos-ov-more" href="<?php echo esc_url($altos_link('performance')); ?>"><?php esc_html_e('All plugin metrics →', 'altos'); ?></a>
    </section>

    <section class="altos-card altos-ov-box" aria-labelledby="altos-ov-changes" style="--ov-basis:420px">
        <div class="altos-ov-box__head">
            <h2 class="altos-title" id="altos-ov-changes"><?php esc_html_e('Recent changes', 'altos'); ?></h2>
            <span><?php esc_html_e('every rule change can be undone', 'altos'); ?></span>
        </div>
        <?php if (!$altos_items) : ?>
            <?php
            ALTOS_UI_Components::empty_state(
                __('No changes recorded yet', 'altos'),
                esc_html(!empty($altos_changes['installed'])
                    ? __('Every change of rules and settings is recorded here.', 'altos')
                    : __('The change log table is created on the next admin page load.', 'altos'))
            );
            ?>
        <?php else : ?>
            <ol class="altos-ov-rows altos-ov-log">
                <?php foreach ($altos_items as $altos_n => $altos_c) :
                    $altos_what = (string) ($altos_c['summary'] ?? $altos_c['label']);
                    $altos_who = (string) $altos_c['user'] !== '' ? (string) $altos_c['user'] : (string) ($altos_c['area'] ?? $altos_c['source']);
                    $altos_meta = array_filter([(string) $altos_c['when'], $altos_who], 'strlen');
                    // dot: import blue, automatic changes grey, request type modes amber, rule changes green (design 01)
                    $altos_src = (string) ($altos_c['sourceKey'] ?? '');
                    if ($altos_src === 'import') {
                        $altos_dot = 'blue';
                    } elseif (in_array($altos_src, ['cron', 'system', 'migration'], true)) {
                        $altos_dot = 'faint';
                    } elseif ((string) ($altos_c['option'] ?? '') === 'sapm_request_type_rules') {
                        $altos_dot = 'amber';
                    } else {
                        $altos_dot = 'green';
                    }
                    ?>
                    <li>
                        <span class="altos-ov-dot" data-ov-dot="<?php echo esc_attr($altos_dot); ?>" aria-hidden="true"></span>
                        <span class="altos-ov-item__text">
                            <span class="altos-ov-log__what" title="<?php echo esc_attr((string) ($altos_c['option'] ?? '')); ?>"><?php echo esc_html($altos_what); ?></span>
                            <span><?php echo esc_html(implode(', ', $altos_meta)); ?></span>
                        </span>
                        <?php if ($altos_n === 0 && !empty($altos_c['canUndo']) && !empty($data['undo'])) : ?>
                            <button type="button" class="altos-btn altos-btn--sm" data-altos-undo="<?php echo esc_attr((string) (int) $altos_c['id']); ?>" aria-label="<?php
                            /* translators: %s: change description */
                            echo esc_attr(sprintf(__('Undo: %s', 'altos'), $altos_what));
                            ?>"><?php esc_html_e('Undo', 'altos'); ?></button>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ol>
        <?php endif; ?>
        <?php if (!empty($altos_changes['installed'])) : ?>
            <a class="altos-ov-more" href="<?php echo esc_url($altos_link('changeLog')); ?>"><?php esc_html_e('Full change log →', 'altos'); ?></a>
        <?php endif; ?>
    </section>
</div>
