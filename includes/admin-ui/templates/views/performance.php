<?php
/**
 * ALTOS view: Performance. Rendered by ALTOS_Page_Performance (includes/admin-ui/pages/page-performance.php).
 * Variables from ALTOS_UI_Page::render(): $page, $data, $section, $mode.
 * Read only: filters are GET forms (work without JavaScript; the screen select submits on change, Apply only
 * inside noscript), the chart is HTML bars, sorting, "Show all" and CSV export run in assets/ui/view-performance.js.
 */

if (!defined('ABSPATH')) {
    exit;
}

$altos_p = 'ALTOS_Page_Performance';
$altos_filters = isset($data['filters']) && is_array($data['filters']) ? $data['filters'] : ['type' => 'admin', 'days' => 14, 'screen' => ''];
$altos_types = isset($data['types']) && is_array($data['types']) ? $data['types'] : [];
$altos_ranges = isset($data['ranges']) && is_array($data['ranges']) ? $data['ranges'] : [];
$altos_screens = isset($data['screens']) && is_array($data['screens']) ? $data['screens'] : [];
$altos_summary = isset($data['summary']) && is_array($data['summary']) ? $data['summary'] : null;
$altos_compare = isset($data['compare']) && is_array($data['compare']) ? $data['compare'] : null;
$altos_daily = isset($data['daily']) && is_array($data['daily']) ? $data['daily'] : [];
$altos_changes = isset($data['ruleChanges']) && is_array($data['ruleChanges']) ? $data['ruleChanges'] : [];
$altos_plugins = isset($data['plugins']) && is_array($data['plugins']) ? $data['plugins'] : [];
$altos_screen_count = (int) ($data['screenCount'] ?? 0);
$altos_spark_days = (int) ($data['sparkDays'] ?? 14);
$altos_rate = max(1, (int) ($data['sampleRate'] ?? 5));
$altos_type = (string) $altos_filters['type'];
$altos_days = (int) $altos_filters['days'];
$altos_screen = (string) $altos_filters['screen'];
$altos_type_label = $altos_p::type_label($altos_type);
$altos_ms = static function ($v) use ($altos_p) {
    $v = (float) $v;
    return $altos_p::num($v, $v < 10 ? 1 : 0);
};
$altos_action = admin_url('admin.php');
$altos_nb = "\u{00a0}";

/** Hidden inputs that keep the other filters when one form is submitted. */
$altos_hidden = static function (array $keep) {
    $fields = ['page' => 'altos', 'view' => 'performance'] + $keep;
    foreach ($fields as $name => $value) {
        if ((string) $value === '') {
            continue;
        }
        echo '<input type="hidden" name="' . esc_attr((string) $name) . '" value="' . esc_attr((string) $value) . '">';
    }
};
?>
<div class="altos-head altos-perf-head">
    <div>
        <h1><?php esc_html_e('Performance', 'altos'); ?></h1>
        <p><?php esc_html_e('What each plugin costs on real requests – load time, database queries and memory – and how much your rules save.', 'altos'); ?></p>
    </div>
</div>

<div class="altos-perf-filters">
    <form method="get" action="<?php echo esc_url($altos_action); ?>">
        <?php $altos_hidden([$altos_p::ARG_DAYS => $altos_days]); ?>
        <div class="altos-perf-seg" role="group" aria-label="<?php esc_attr_e('Context', 'altos'); ?>">
            <?php foreach ($altos_p::context_options($altos_types) as $altos_value => $altos_opt) :
                $altos_on = (string) $altos_value === $altos_type;
                ?>
                <button type="submit" name="<?php echo esc_attr($altos_p::ARG_TYPE); ?>" value="<?php echo esc_attr((string) $altos_value); ?>" data-label="<?php echo esc_attr((string) $altos_opt['label']); ?>" aria-pressed="<?php echo $altos_on ? 'true' : 'false'; ?>"<?php
                if (!$altos_opt['available'] && !$altos_on) {
                    /* translators: %s: request type, for example REST API */
                    echo ' disabled title="' . esc_attr(sprintf(__('No samples for %s requests yet', 'altos'), (string) $altos_opt['label'])) . '"';
                }
                ?>><?php echo esc_html((string) $altos_opt['label']); ?></button>
            <?php endforeach; ?>
        </div>
    </form>
    <form method="get" action="<?php echo esc_url($altos_action); ?>" class="altos-perf-screen" data-altos-perf-autosubmit>
        <?php $altos_hidden([$altos_p::ARG_TYPE => $altos_type, $altos_p::ARG_DAYS => $altos_days]); ?>
        <label class="altos-sr" for="altos-perf-screen"><?php esc_html_e('Screen', 'altos'); ?></label>
        <span class="altos-perf-select">
            <select id="altos-perf-screen" name="<?php echo esc_attr($altos_p::ARG_SCREEN); ?>"<?php echo $altos_screens ? '' : ' disabled'; ?>>
                <option value=""><?php echo esc_html($altos_type === 'admin' ? __('All admin screens', 'altos') : __('All screens', 'altos')); ?></option>
                <?php foreach ($altos_screens as $altos_s) : ?>
                    <option value="<?php echo esc_attr((string) $altos_s['key']); ?>"<?php echo (string) $altos_s['key'] === $altos_screen ? ' selected' : ''; ?>><?php echo esc_html((string) $altos_s['label']); ?></option>
                <?php endforeach; ?>
            </select>
            <?php echo $altos_p::svg('chev', 16, 1.8); // phpcs:ignore WordPress.Security.EscapeOutput -- fixed markup ?>
        </span>
        <noscript><button type="submit" class="altos-btn"><?php esc_html_e('Apply', 'altos'); ?></button></noscript>
    </form>
    <form method="get" action="<?php echo esc_url($altos_action); ?>" class="altos-perf-range">
        <?php $altos_hidden([$altos_p::ARG_TYPE => $altos_type, $altos_p::ARG_SCREEN => $altos_screen]); ?>
        <div class="altos-perf-seg altos-perf-seg--range" role="group" aria-label="<?php esc_attr_e('Time range', 'altos'); ?>">
            <?php foreach ($altos_ranges as $altos_r) :
                $altos_label = $altos_p::range_label((int) $altos_r);
                ?>
                <button type="submit" name="<?php echo esc_attr($altos_p::ARG_DAYS); ?>" value="<?php echo esc_attr((string) (int) $altos_r); ?>" data-label="<?php echo esc_attr($altos_label); ?>" aria-pressed="<?php echo (int) $altos_r === $altos_days ? 'true' : 'false'; ?>"><?php echo esc_html($altos_label); ?></button>
            <?php endforeach; ?>
        </div>
    </form>
</div>

<?php
if (empty($data['installed']) || $altos_summary === null) {
    ALTOS_UI_Components::card_open('altos-perf-empty', __('No measurements yet', 'altos'));
    $altos_range_text = $altos_days === 1
        ? __('24 hours', 'altos')
        /* translators: %d: number of days */
        : sprintf(__('%d days', 'altos'), $altos_days);
    $altos_fe_link = '';
    if (empty($data['installed'])) {
        $altos_text = __('The measurement table is created on the next admin page load. After that, ALTOS starts collecting samples.', 'altos');
    } elseif ($altos_type === 'frontend' && !empty($data['visitorSampling'])) {
        $altos_text = sprintf(
            /* translators: 1: sample rate (e.g. 20), 2: the range, for example 14 days */
            __('ALTOS measures about 1 in %1$d page views of visitors who are not signed in: the loading of each plugin and the whole request. Pages served from a page cache never reach WordPress, so they are not measured (they cost no plugin time). There are no samples in the last %2$s yet.', 'altos'),
            $altos_rate,
            $altos_range_text
        );
    } elseif ($altos_type === 'frontend') {
        $altos_text = sprintf(
            /* translators: 1: sample rate (e.g. 20), 2: the range, for example 14 days */
            __('Visitors are measured only with Performance sampling on the Frontend page switched on. Until then ALTOS measures only about 1 in %1$d of your own views of the site as a signed-in administrator. There are no samples in the last %2$s yet.', 'altos'),
            $altos_rate,
            $altos_range_text
        );
        $altos_fe_link = (string) ($data['frontendUrl'] ?? '');
    } else {
        $altos_text = sprintf(
            /* translators: 1: sample rate (e.g. 5), 2: the range, for example 14 days */
            __('ALTOS measures about 1 in %1$d admin page loads of signed-in administrators and keeps daily totals. There are no samples for this selection in the last %2$s yet. Browse a few admin screens and the numbers appear here.', 'altos'),
            $altos_rate,
            $altos_range_text
        );
    }
    ALTOS_UI_Components::empty_state(__('Nothing to show for this selection', 'altos'), esc_html($altos_text));
    if ($altos_fe_link !== '') {
        echo '<p class="altos-perf-empty__link"><a class="altos-btn" href="' . esc_url($altos_fe_link) . '">' . esc_html__('Open Frontend settings', 'altos') . '</a></p>';
    }
    ALTOS_UI_Components::card_close();
    return;
}

/**
 * Line under a KPI: "was <value before the last rule change>, <change in percent>". Lower is better for every
 * KPI here. Without a comparison the line stays empty with the same height.
 */
$altos_was = static function (string $key, string $unit, int $decimals) use ($altos_compare, $altos_p, $altos_nb): void {
    if ($altos_compare === null || !isset($altos_compare['before'][$key], $altos_compare['after'][$key])) {
        echo '<span class="altos-perf-kpi__was" aria-hidden="true">' . $altos_nb . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput -- fixed character
        return;
    }
    $before = (float) $altos_compare['before'][$key];
    $after = (float) $altos_compare['after'][$key];
    $pct = $altos_p::change_pct($before, $after);
    /* translators: %s: date of the rule change */
    $title = sprintf(__('Before the rule change on %s', 'altos'), $altos_p::day_label((string) $altos_compare['day']));
    $value = $altos_p::num($before, $decimals) . ($unit !== '' ? $altos_nb . $unit : '');
    echo '<span class="altos-perf-kpi__was" title="' . esc_attr($title) . '">';
    /* translators: %s: value before the last rule change with its unit */
    echo esc_html(sprintf(__('was %s', 'altos'), $value));
    if ($pct !== null) {
        $tone = $pct < 0 ? 'ok' : ($pct > 0 ? 'warn' : '');
        echo ', <strong' . ($tone !== '' ? ' data-tone="' . esc_attr($tone) . '"' : '') . '>'
            . esc_html(($pct > 0 ? '+' : ($pct < 0 ? "\u{2212}" : '')) . abs($pct) . $altos_nb . '%') . '</strong>';
    }
    echo '</span>';
};
$altos_kpi_title = sprintf(
    /* translators: 1: median in ms, 2: 90th percentile in ms, 3: sampled requests, 4: days with samples, 5: days in the range */
    __('Average. Median %1$s ms, p90 %2$s ms. %3$s sampled requests on %4$d of %5$d days.', 'altos'),
    $altos_ms($altos_summary['p50_ms']),
    $altos_ms($altos_summary['p90_ms']),
    $altos_p::num((float) $altos_summary['samples'], 0),
    (int) $altos_summary['days'],
    $altos_days
);
?>
<div class="altos-perf-kpis">
    <section class="altos-card altos-perf-kpi" aria-labelledby="altos-perf-kpi-time" title="<?php echo esc_attr($altos_kpi_title); ?>">
        <h2 id="altos-perf-kpi-time"><?php esc_html_e('Load time per request', 'altos'); ?></h2>
        <span class="altos-perf-kpi__value"><span><?php echo esc_html($altos_ms($altos_summary['avg_ms'])); ?></span><span><?php esc_html_e('ms', 'altos'); ?></span></span>
        <?php $altos_was('avg_ms', __('ms', 'altos'), (float) ($altos_compare['before']['avg_ms'] ?? 0) < 10 ? 1 : 0); ?>
    </section>
    <section class="altos-card altos-perf-kpi" aria-labelledby="altos-perf-kpi-queries" title="<?php esc_attr_e('Average database queries of the whole sampled request.', 'altos'); ?>">
        <h2 id="altos-perf-kpi-queries"><?php esc_html_e('DB queries', 'altos'); ?></h2>
        <span class="altos-perf-kpi__value"><span><?php echo esc_html($altos_p::num((float) $altos_summary['avg_queries'], 0)); ?></span><span><?php esc_html_e('per request', 'altos'); ?></span></span>
        <?php $altos_was('avg_queries', '', 0); ?>
    </section>
    <section class="altos-card altos-perf-kpi" aria-labelledby="altos-perf-kpi-mem" title="<?php esc_attr_e('Average peak memory of the whole sampled request.', 'altos'); ?>">
        <h2 id="altos-perf-kpi-mem"><?php esc_html_e('Peak memory', 'altos'); ?></h2>
        <?php if ($altos_summary['avg_mem_mb'] !== null) : ?>
            <span class="altos-perf-kpi__value"><span><?php echo esc_html($altos_p::num((float) $altos_summary['avg_mem_mb'], 0)); ?></span><span><?php esc_html_e('MB', 'altos'); ?></span></span>
            <?php $altos_was('avg_mem_mb', __('MB', 'altos'), 0); ?>
        <?php else : ?>
            <span class="altos-perf-kpi__value"><span>–</span><span class="altos-sr"><?php esc_html_e('Not measured', 'altos'); ?></span></span>
            <?php $altos_was('none', '', 0); ?>
        <?php endif; ?>
    </section>
</div>

<?php
// -- Daily chart (HTML bars) ------------------------------------------------------------
$altos_peak = 0.0;
foreach ($altos_daily as $altos_d) {
    $altos_peak = max($altos_peak, (float) $altos_d['p50_ms']);
}
$altos_top = $altos_p::nice_max($altos_peak, 3);
$altos_count = max(1, count($altos_daily));
$altos_has_changes = !empty($altos_changes);
$altos_index = [];
foreach ($altos_daily as $altos_i => $altos_d) {
    $altos_index[(string) $altos_d['day']] = $altos_i;
}
$altos_screen_name = $altos_type === 'admin' ? __('all admin screens', 'altos') : __('all requests', 'altos');
foreach ($altos_screens as $altos_s) {
    if ((string) $altos_s['key'] === $altos_screen) {
        $altos_screen_name = (string) $altos_s['label'];
    }
}
/* translators: %s: screen name or "all admin screens" */
$altos_chart_sub = sprintf(__('Daily median, %s', 'altos'), $altos_screen_name);
$altos_chart_title = $altos_type === 'admin' ? __('Load time per admin request', 'altos')
    /* translators: %s: request type, for example REST API */
    : sprintf(__('Load time per %s request', 'altos'), $altos_type_label);
?>
<section class="altos-card altos-perf-chart" aria-labelledby="altos-perf-chart-title">
    <div class="altos-perf-chart__head">
        <div>
            <h2 id="altos-perf-chart-title"><?php echo esc_html($altos_chart_title); ?></h2>
            <span><?php echo esc_html($altos_chart_sub); ?></span>
        </div>
        <div class="altos-perf-legend">
            <?php if ($altos_has_changes) : ?>
                <span><i aria-hidden="true" data-old></i><?php esc_html_e('Before the rule change', 'altos'); ?></span>
            <?php endif; ?>
            <span><i aria-hidden="true"></i><?php esc_html_e('With ALTOS rules', 'altos'); ?></span>
        </div>
    </div>
    <div class="altos-perf-plotwrap" role="img" aria-labelledby="altos-perf-chart-title" aria-describedby="altos-perf-chart-data">
        <div class="altos-perf-y" aria-hidden="true">
            <?php for ($altos_t = 3; $altos_t >= 0; $altos_t--) : ?>
                <span><?php echo esc_html($altos_t === 0 ? $altos_p::num(0) . ' ' . __('ms', 'altos') : $altos_ms($altos_top * $altos_t / 3)); ?></span>
            <?php endfor; ?>
        </div>
        <div class="altos-perf-plot">
            <i class="altos-perf-grid" style="top:0" aria-hidden="true"></i>
            <i class="altos-perf-grid" style="top:33.3%" aria-hidden="true"></i>
            <i class="altos-perf-grid" style="top:66.6%" aria-hidden="true"></i>
            <div class="altos-perf-bars" aria-hidden="true">
                <?php foreach ($altos_daily as $altos_d) :
                    $altos_n = (int) $altos_d['n'];
                    $altos_h = $altos_n > 0 ? max(0.8, min(100, (float) $altos_d['p50_ms'] / $altos_top * 100)) : 0;
                    $altos_old = $altos_has_changes && empty($altos_d['current']);
                    /* translators: 1: date, 2: median in ms, 3: number of samples */
                    $altos_tip = $altos_n > 0 ? sprintf(__('%1$s: median %2$s ms, %3$d samples', 'altos'), $altos_p::day_label((string) $altos_d['day']), $altos_ms($altos_d['p50_ms']), $altos_n) : '';
                    ?>
                    <span class="altos-perf-bar"<?php echo $altos_old ? ' data-old' : ''; ?> style="height:<?php echo esc_attr((string) round($altos_h, 2)); ?>%"<?php echo $altos_tip !== '' ? ' title="' . esc_attr($altos_tip) . '"' : ''; ?>></span>
                <?php endforeach; ?>
            </div>
            <?php
            $altos_last = $altos_changes ? (string) end($altos_changes) : '';
            if ($altos_last !== '' && isset($altos_index[$altos_last])) :
                $altos_left = round($altos_index[$altos_last] * 100 / $altos_count, 2);
                /* translators: %s: date of the rule change */
                $altos_flag = sprintf(__('Rules applied: %s', 'altos'), $altos_p::day_label($altos_last));
                $altos_pos = $altos_left > 70 ? 'right:calc(' . round(100 - $altos_left, 2) . '% + 8px)' : 'left:calc(' . $altos_left . '% + 8px)';
                ?>
                <i class="altos-perf-mark" style="left:<?php echo esc_attr((string) $altos_left); ?>%" aria-hidden="true"></i>
                <span class="altos-perf-flag" style="<?php echo esc_attr($altos_pos); ?>" aria-hidden="true"><?php echo esc_html($altos_flag); ?></span>
            <?php endif; ?>
        </div>
        <span></span>
        <div class="altos-perf-x" aria-hidden="true">
            <?php foreach ($altos_p::axis_days($altos_daily, 5) as $altos_day) : ?>
                <span><?php echo esc_html($altos_p::day_label($altos_day)); ?></span>
            <?php endforeach; ?>
        </div>
    </div>
    <table class="altos-sr" id="altos-perf-chart-data">
        <caption><?php echo esc_html($altos_chart_sub); ?></caption>
        <thead><tr><th scope="col"><?php esc_html_e('Day', 'altos'); ?></th><th scope="col"><?php esc_html_e('Median', 'altos'); ?></th><th scope="col"><?php esc_html_e('Samples', 'altos'); ?></th></tr></thead>
        <tbody>
            <?php foreach ($altos_daily as $altos_d) :
                if ((int) $altos_d['n'] <= 0) {
                    continue;
                }
                ?>
                <tr><td><?php echo esc_html($altos_p::day_label((string) $altos_d['day']) . (in_array((string) $altos_d['day'], $altos_changes, true) ? ' (' . __('rules applied', 'altos') . ')' : '')); ?></td><td><?php echo esc_html($altos_ms($altos_d['p50_ms']) . ' ' . __('ms', 'altos')); ?></td><td><?php echo esc_html((string) (int) $altos_d['n']); ?></td></tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</section>

<?php
// -- Per-plugin table -------------------------------------------------------------
$altos_limit = 10;
$altos_total = count($altos_plugins);
$altos_max_avg = 0.0;
foreach ($altos_plugins as $altos_row) {
    $altos_max_avg = max($altos_max_avg, (float) $altos_row['avg_ms']);
}
$altos_all_screens = $altos_screen === '';
// Days of the trend column measured with earlier rules (grey); the rest green.
$altos_spark_old = [];
foreach (array_slice($altos_daily, -$altos_spark_days) as $altos_i => $altos_d) {
    $altos_spark_old[$altos_i] = $altos_has_changes && empty($altos_d['current']);
}
$altos_sampling = $altos_type === 'frontend' && !empty($data['visitorSampling'])
    ? sprintf(
        /* translators: 1: sample rate (e.g. 20), 2: days the daily totals are kept */
        __('Numbers come from about 1 in %1$d page views of visitors who are not signed in, kept as daily totals for %2$d days. Load time is the whole request on the server. The cost of a plugin is the loading of its files; the work in its hooks is measured only on requests of administrators, so it is not included here. Percentiles are estimated from a histogram. Memory per plugin is not measured.', 'altos'),
        $altos_rate,
        (int) ($data['retention'] ?? 90)
    )
    : sprintf(
        /* translators: 1: sample rate (e.g. 20), 2: days the daily totals are kept */
        __('Numbers come from about 1 in %1$d page loads of signed-in administrators, kept as daily totals for %2$d days. Load time is the whole request on the server. The cost of a plugin is the loading of its files plus the work in its hooks, measured on each sampled request. Percentiles are estimated from a histogram. Memory per plugin is not measured.', 'altos'),
        $altos_rate,
        (int) ($data['retention'] ?? 90)
    );
$altos_arrow = $altos_p::svg('arrow', 12, 2.2);
$altos_sorts = [
    'avg' => [__('Avg cost', 'altos'), 'descending'],
    'p95' => [__('p95', 'altos'), 'none'],
    'queries' => [__('Queries', 'altos'), 'none'],
];
$altos_link = $altos_p::rules_url($altos_type);
?>
<section class="altos-card altos-perf-table" aria-labelledby="altos-perf-table-title">
    <div class="altos-perf-table__head">
        <div>
            <h2 id="altos-perf-table-title"><?php esc_html_e('Per-plugin cost', 'altos'); ?></h2>
            <span title="<?php echo esc_attr($altos_sampling); ?>"><?php esc_html_e('Measured on sampled requests where the plugin loaded', 'altos'); ?></span>
        </div>
        <?php if ($altos_plugins) : ?>
            <label class="altos-perf-search">
                <?php echo $altos_p::svg('search', 15, 1.8); // phpcs:ignore WordPress.Security.EscapeOutput -- fixed markup ?>
                <span class="altos-sr"><?php esc_html_e('Search plugins', 'altos'); ?></span>
                <input type="search" id="altos-perf-search" data-altos-search="[data-altos-perf-row]" placeholder="<?php esc_attr_e('Search plugins', 'altos'); ?>">
            </label>
        <?php endif; ?>
    </div>
    <?php if (!$altos_plugins) : ?>
        <?php ALTOS_UI_Components::empty_state(__('No plugin samples', 'altos'), esc_html__('Sampled requests in this selection did not load any measured plugin.', 'altos')); ?>
    <?php else : ?>
        <div class="altos-perf-scroll">
            <div class="altos-perf-grid-table" role="table" aria-labelledby="altos-perf-table-title" aria-rowcount="<?php echo esc_attr((string) ($altos_total + 1)); ?>">
                <div role="rowgroup">
                    <div class="altos-perf-row altos-perf-row--head" role="row">
                        <div role="columnheader"><?php esc_html_e('Plugin', 'altos'); ?></div>
                        <?php foreach ($altos_sorts as $altos_key => $altos_sort) : ?>
                            <div role="columnheader" aria-sort="<?php echo esc_attr($altos_sort[1]); ?>"><button type="button" class="altos-perf-sort" data-altos-sort="<?php echo esc_attr($altos_key); ?>"><?php echo esc_html($altos_sort[0]); ?><?php echo $altos_arrow; // phpcs:ignore WordPress.Security.EscapeOutput -- fixed markup ?></button></div>
                        <?php endforeach; ?>
                        <div role="columnheader"><button type="button" class="altos-perf-sort" disabled title="<?php esc_attr_e('Memory per plugin is not measured yet.', 'altos'); ?>"><?php esc_html_e('Memory', 'altos'); ?></button></div>
                        <div role="columnheader"><?php esc_html_e('Loads on', 'altos'); ?></div>
                        <div role="columnheader"><?php echo esc_html($altos_p::range_label($altos_spark_days)); ?></div>
                    </div>
                </div>
                <div role="rowgroup" id="altos-perf-rows">
                    <?php foreach ($altos_plugins as $altos_n => $altos_row) :
                        $altos_avg = (float) $altos_row['avg_ms'];
                        $altos_loads = $altos_all_screens ? (int) $altos_row['screens'] : (int) $altos_row['share'];
                        $altos_loads_v = $altos_all_screens ? ($altos_screen_count > 0 ? round($altos_loads * 100 / $altos_screen_count) : 0) : $altos_loads;
                        $altos_spark = is_array($altos_row['spark']) ? array_values($altos_row['spark']) : [];
                        $altos_spark_max = 0.0;
                        foreach ($altos_spark as $altos_v) {
                            $altos_spark_max = max($altos_spark_max, (float) $altos_v);
                        }
                        /* translators: 1: plugin file, 2: number of samples */
                        $altos_name_title = sprintf(_n('%1$s, %2$s sample', '%1$s, %2$s samples', (int) $altos_row['samples'], 'altos'), (string) $altos_row['file'], $altos_p::num((float) $altos_row['samples'], 0));
                        ?>
                        <div class="altos-perf-row" role="row" data-altos-perf-row data-name="<?php echo esc_attr(strtolower((string) $altos_row['name'])); ?>" data-avg="<?php echo esc_attr((string) $altos_avg); ?>" data-p95="<?php echo esc_attr((string) (float) $altos_row['p95_ms']); ?>" data-queries="<?php echo esc_attr((string) (float) $altos_row['avg_queries']); ?>" data-loads="<?php echo esc_attr((string) $altos_loads); ?>"<?php echo $altos_n >= $altos_limit ? ' hidden data-altos-perf-more' : ''; ?>>
                            <div role="rowheader"><a href="<?php echo esc_url($altos_link); ?>" title="<?php echo esc_attr($altos_name_title); ?>"><?php echo esc_html((string) $altos_row['name']); ?></a></div>
                            <div role="cell">
                                <span class="altos-perf-avg">
                                    <span class="altos-perf-meter" aria-hidden="true"><span style="width:<?php echo esc_attr((string) ($altos_max_avg > 0 ? round($altos_avg * 100 / $altos_max_avg) : 0)); ?>%"></span></span>
                                    <span class="altos-perf-avg__v"><strong><?php echo esc_html($altos_ms($altos_avg)); ?></strong> <span><?php esc_html_e('ms', 'altos'); ?></span></span>
                                </span>
                            </div>
                            <div role="cell"><?php echo esc_html($altos_ms($altos_row['p95_ms']) . ' ' . __('ms', 'altos')); ?></div>
                            <div role="cell"><?php echo esc_html($altos_p::num((float) $altos_row['avg_queries'], (float) $altos_row['avg_queries'] < 10 ? 1 : 0)); ?></div>
                            <div role="cell" title="<?php esc_attr_e('Memory per plugin is not measured yet.', 'altos'); ?>">–</div>
                            <div role="cell">
                                <span class="altos-perf-loads">
                                    <span>
                                        <?php
                                        if ($altos_all_screens) {
                                            /* translators: 1: screens where the plugin loaded, 2: screens with samples */
                                            echo esc_html(sprintf(__('%1$d of %2$d screens', 'altos'), $altos_loads, $altos_screen_count));
                                        } else {
                                            /* translators: %d: percent of sampled requests */
                                            echo esc_html(sprintf(__('%d%% of requests', 'altos'), $altos_loads));
                                        }
                                        ?>
                                    </span>
                                    <span class="altos-perf-meter altos-perf-meter--loads" aria-hidden="true"><span style="width:<?php echo esc_attr((string) min(100, $altos_loads_v)); ?>%"></span></span>
                                </span>
                            </div>
                            <div role="cell">
                                <span class="altos-perf-spark" aria-hidden="true">
                                    <?php foreach ($altos_spark as $altos_si => $altos_v) :
                                        $altos_bar = $altos_v === null || $altos_spark_max <= 0 ? 0 : max(8, round((float) $altos_v * 100 / $altos_spark_max));
                                        ?>
                                        <span<?php echo !empty($altos_spark_old[$altos_si]) ? ' data-old' : ''; ?> style="height:<?php echo esc_attr((string) $altos_bar); ?>%"></span>
                                    <?php endforeach; ?>
                                </span>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
        <div class="altos-perf-foot">
            <span id="altos-perf-count" aria-live="polite"><?php
                /* translators: 1: plugins shown, 2: plugins measured */
                echo esc_html(sprintf(__('%1$d of %2$d plugins', 'altos'), min($altos_limit, $altos_total), $altos_total));
            ?></span>
            <?php if ($altos_total > $altos_limit) : ?>
                <button type="button" class="altos-perf-more" id="altos-perf-more" aria-expanded="false" aria-controls="altos-perf-rows"><?php esc_html_e('Show all', 'altos'); ?></button>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</section>
