<?php
/**
 * ALTOS view: Suggestions. Rendered by ALTOS_Page_Suggestions (includes/admin-ui/pages/page-suggestions.php).
 * Variables from ALTOS_UI_Page::render(): $page, $data, $section, $mode.
 * Layout of screens/06-suggestions: Automatic mode card with three cells, status tabs and confidence chips,
 * one row per suggestion with a Why panel.
 */

if (!defined('ABSPATH')) {
    exit;
}

$altos_items = isset($data['items']) && is_array($data['items']) ? $data['items'] : [];
$altos_counts = (isset($data['counts']) && is_array($data['counts']) ? $data['counts'] : []) + ['open' => 0, 'applied' => 0, 'dismissed' => 0, 'high' => 0];
$altos_sampling = isset($data['sampling']) && is_array($data['sampling']) ? $data['sampling'] : [];
$altos_min = (int) ($data['thresholds']['samples'] ?? 20);
$altos_floor = (int) ($data['thresholds']['floor'] ?? 5);
$altos_auto = ($data['mode'] ?? 'manual') === 'auto';
$altos_levels = [
    'high' => __('High', 'altos'),
    'medium' => __('Medium', 'altos'),
    'low' => __('Low', 'altos'),
];
$altos_states = [
    'enabled' => __('Enable', 'altos'),
    'defer' => __('Defer', 'altos'),
    'disabled' => __('Block', 'altos'),
];
$altos_pct = static function ($value): string {
    return ALTOS_Page_Suggestions::num(round((float) $value * 100)) . ' %';
};
$altos_ms = static function ($value): string {
    /* translators: %s: time in milliseconds */
    return sprintf(__('%s ms', 'altos'), ALTOS_Page_Suggestions::num((float) $value, 1));
};
$altos_ext = '<svg aria-hidden="true" focusable="false" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M14 4h6v6M20 4l-9 9M18 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h5"></path></svg>';
$altos_chev = '<svg aria-hidden="true" focusable="false" class="sg-chev" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"></path></svg>';
?>
<div class="altos-head sg-head">
    <div>
        <h1><?php esc_html_e('Suggestions', 'altos'); ?></h1>
        <p><?php esc_html_e('Automatic mode watches real admin requests and proposes rules with a confidence score. Nothing changes until you apply a suggestion, and every applied suggestion is recorded in the change log.', 'altos'); ?></p>
    </div>
</div>

<?php
$altos_screens = (int) ($altos_sampling['screens'] ?? 0);
$altos_ready = (int) ($altos_sampling['screensReady'] ?? 0);
$altos_progress = $altos_screens > 0 ? (int) round($altos_ready / $altos_screens * 100) : 0;
$altos_admin_n = (int) ($altos_sampling['adminRequests'] ?? 0);
$altos_type_n = (int) ($altos_sampling['typeRequests'] ?? 0);
$altos_rate = (int) ($altos_sampling['rate'] ?? 5);
if (!$altos_auto) {
    $altos_status = sprintf(
        /* translators: %d: sampling rate, e.g. 5 for 1 in 5 requests */
        __('Off: 1 in %d admin requests is sampled', 'altos'),
        $altos_rate
    );
    $altos_status_tone = 'off';
} elseif ($altos_screens > 0 && $altos_ready === $altos_screens) {
    $altos_status = __('Sampling complete', 'altos');
    $altos_status_tone = 'ok';
} else {
    $altos_status = __('Sampling...', 'altos');
    $altos_status_tone = 'ok';
}
if ($altos_admin_n > 0 || $altos_type_n > 0) {
    $altos_sample_line = sprintf(
        /* translators: 1: number of days, 2: sampled admin requests, 3: sampled screens, 4: screens with enough samples, 5: minimum samples per screen */
        __('%1$d days, %2$s requests on %3$d screens, %4$d of them with %5$d samples or more', 'altos'),
        (int) ($altos_sampling['days'] ?? 30),
        ALTOS_Page_Suggestions::num($altos_admin_n),
        $altos_screens,
        $altos_ready,
        $altos_min
    );
} else {
    $altos_sample_line = __('No samples yet.', 'altos');
}
$altos_sample_title = sprintf(
    /* translators: 1: number of sampled admin requests, 2: number of days, 3: number of sampled AJAX, REST, cron and WP-CLI requests, 4: retention in days */
    __('Based on %1$s sampled admin requests in the last %2$d days and %3$s sampled AJAX, REST, cron and WP-CLI requests (kept for %4$d days). A request counts once, whatever number of plugins it loaded.', 'altos'),
    ALTOS_Page_Suggestions::num($altos_admin_n),
    (int) ($altos_sampling['days'] ?? 30),
    ALTOS_Page_Suggestions::num($altos_type_n),
    (int) ($altos_sampling['retention'] ?? 30)
);
?>
<section class="sg-card sg-auto" aria-labelledby="altos-sugg-auto-h">
    <div class="sg-auto__main">
        <input type="checkbox" role="switch" class="sg-switch" id="altos-sugg-auto" aria-labelledby="altos-sugg-auto-h" aria-describedby="altos-sugg-auto-d"<?php echo $altos_auto ? ' checked' : ''; ?>>
        <div class="sg-auto__body">
            <div class="sg-auto__title">
                <h2 id="altos-sugg-auto-h"><?php esc_html_e('Automatic mode', 'altos'); ?></h2>
                <span class="sg-auto__state" data-tone="<?php echo esc_attr($altos_status_tone); ?>"><?php echo esc_html($altos_status); ?></span>
            </div>
            <div class="sg-progress" role="progressbar" aria-label="<?php esc_attr_e('Screens with enough samples', 'altos'); ?>" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?php echo esc_attr((string) $altos_progress); ?>"><span style="--altos-v:<?php echo esc_attr((string) $altos_progress); ?>"></span></div>
            <span class="sg-auto__line" id="altos-sugg-auto-d" title="<?php echo esc_attr($altos_sample_title); ?>"><?php echo esc_html($altos_sample_line); ?></span>
            <span class="altos-sr"><?php echo esc_html($altos_sample_title); ?> <?php
                echo esc_html(sprintf(
                    /* translators: 1: sampling rate, e.g. 5 for 1 in 5 requests, 2: minimum samples per screen */
                    __('Off: 1 in %1$d admin requests is sampled. On: every admin request is sampled until a screen has %2$d samples, then 1 in %1$d again, so suggestions get enough data sooner. Rules are never applied automatically.', 'altos'),
                    $altos_rate,
                    $altos_min
                ));
            ?></span>
        </div>
        <button type="button" class="sg-btn" data-sugg-new-sample><?php esc_html_e('Start a new sample', 'altos'); ?></button>
    </div>
    <dl class="sg-cells">
        <div><dt><?php esc_html_e('Open suggestions', 'altos'); ?></dt><dd data-sugg-count="open"><?php echo esc_html((string) (int) $altos_counts['open']); ?></dd></div>
        <div><dt><?php esc_html_e('If you apply all', 'altos'); ?></dt><dd><span class="sg-green" data-sugg-savings><?php echo esc_html("\u{2212}" . $altos_ms($data['savings'] ?? 0)); ?></span> <span class="sg-cells__rest" title="<?php esc_attr_e('Average measured saving per sampled admin request if you apply every open block, weighted by the requests of each screen', 'altos'); ?>"><?php esc_html_e('per admin request', 'altos'); ?></span>
            <?php
            $altos_type_savings = (array) ($data['typeSavings'] ?? []);
            $altos_has_type = (bool) array_filter($altos_type_savings, static fn($row) => (float) ($row['ms'] ?? 0) > 0);
            ?>
            <span class="sg-cells__types" data-sugg-types<?php echo $altos_has_type ? '' : ' hidden'; ?>><?php
                // Flex items: the line wraps only between whole types, the CSS puts "," after every visible type but the last.
                echo '<span>' . esc_html__('Per request of its type:', 'altos') . '</span>';
                foreach ($altos_type_savings as $altos_row) {
                    echo '<span class="sg-cells__type" data-sugg-type="' . esc_attr((string) $altos_row['type']) . '"' . ((float) $altos_row['ms'] > 0 ? '' : ' hidden') . '>'
                        . esc_html((string) $altos_row['label']) . ' <b class="sg-green" data-sugg-type-ms>' . esc_html("\u{2212}" . $altos_ms($altos_row['ms'])) . '</b></span>';
                }
            ?></span></dd></div>
        <div><dt><?php esc_html_e('History', 'altos'); ?></dt><dd><span data-sugg-count="applied"><?php echo esc_html((string) (int) $altos_counts['applied']); ?></span> <span class="sg-cells__rest"><?php esc_html_e('applied', 'altos'); ?>, <span data-sugg-count="dismissed"><?php echo esc_html((string) (int) $altos_counts['dismissed']); ?></span> <?php esc_html_e('dismissed', 'altos'); ?></span></dd></div>
    </dl>
</section>

<section class="sg-card sg-list" aria-labelledby="altos-sugg-list">
<h2 class="altos-sr" id="altos-sugg-list"><?php esc_html_e('Suggestion list', 'altos'); ?></h2>
<?php
if (!$altos_items) {
    ALTOS_UI_Components::empty_state(
        __('No suggestions yet', 'altos'),
        __('Suggestions appear once enough requests have been sampled. Turn on automatic mode to sample faster.', 'altos')
    );
    echo '</section>';
    return;
}
?>
<div class="sg-tools">
    <div class="sg-tabs" role="group" aria-label="<?php esc_attr_e('Suggestion status', 'altos'); ?>" data-sugg-filter="status">
        <?php
        $altos_tabs = [
            'open' => _x('Open', 'suggestion status', 'altos'),
            'applied' => __('Applied', 'altos'),
            'dismissed' => __('Dismissed', 'altos'),
        ];
        foreach ($altos_tabs as $altos_value => $altos_label) {
            printf(
                '<button type="button" data-altos-value="%1$s" aria-pressed="%2$s">%3$s <span data-sugg-tab-count="%1$s">%4$d</span></button>',
                esc_attr($altos_value),
                $altos_value === 'open' ? 'true' : 'false',
                esc_html($altos_label),
                (int) $altos_counts[$altos_value]
            );
        }
        ?>
    </div>
    <div class="sg-chips" role="group" aria-labelledby="altos-sugg-conf-l" data-sugg-filter="level">
        <span id="altos-sugg-conf-l"><?php esc_html_e('Confidence', 'altos'); ?></span>
        <?php
        $altos_filters = [
            'all' => __('All', 'altos'),
            /* translators: %s: high threshold in percent */
            'high' => sprintf(__('High ≥ %s', 'altos'), $altos_pct($data['thresholds']['high'] ?? 0.9)),
            'medium' => $altos_levels['medium'],
            'low' => $altos_levels['low'],
        ];
        foreach ($altos_filters as $altos_value => $altos_label) {
            printf(
                '<button type="button" data-altos-value="%1$s" aria-pressed="%2$s">%3$s</button>',
                esc_attr($altos_value),
                $altos_value === 'all' ? 'true' : 'false',
                esc_html($altos_label)
            );
        }
        ?>
    </div>
</div>

<ul class="sg-items" id="altos-sugg-items">
<?php
foreach ($altos_items as $altos_item) :
    $altos_id = preg_replace('/[^a-f0-9]/', '', (string) $altos_item['id']);
    $altos_status = (string) $altos_item['status'];
    $altos_level = isset($altos_levels[$altos_item['level']]) ? (string) $altos_item['level'] : 'low';
    $altos_action = $altos_item['action'] === 'defer' ? 'defer' : 'block';
    $altos_action_label = $altos_action === 'defer' ? __('Defer', 'altos') : __('Block', 'altos');
    $altos_name = (string) $altos_item['name'];
    $altos_where = (string) $altos_item['whereLabel'];
    $altos_is_type = $altos_item['kind'] === 'type';
    $altos_samples = (int) $altos_item['samples'];
    $altos_basis = (int) ($altos_item['basis'] ?? $altos_item['total'] ?? 0);
    $altos_warning = (string) ($altos_item['warning'] ?? '');
    $altos_raw = (float) ($altos_item['rawScore'] ?? $altos_item['score']);
    $altos_few = $altos_warning === '' && $altos_level !== 'high' && $altos_basis < $altos_min
        && ($altos_raw >= (float) ($data['thresholds']['medium'] ?? 0.7) || $altos_basis < $altos_floor);
    /* translators: 1: Block or Defer, 2: plugin name, 3: screen or request type */
    $altos_sentence = sprintf(__('%1$s %2$s on %3$s', 'altos'), $altos_action_label, $altos_name, $altos_where);
    $altos_score_pct = (int) round((float) $altos_item['score'] * 100);

    // Evidence line under the sentence
    if ($altos_is_type && $altos_item['source'] === 'pattern' && $altos_samples === 0) {
        /* translators: %s: request type */
        $altos_evidence = sprintf(__('Known pattern: not needed for %s', 'altos'), $altos_where);
    } elseif ($altos_is_type) {
        $altos_evidence = sprintf(
            /* translators: 1: sampled triggers with the plugin, 2: all sampled triggers, 3: sampled requests of the request type, 4: average load time */
            __('Loaded in %1$d of %2$d sampled triggers (%3$d sampled requests), %4$s on average', 'altos'),
            (int) ($altos_item['triggers'] ?? 0),
            (int) $altos_item['total'],
            $altos_basis,
            $altos_ms($altos_item['avg_ms'])
        );
    } else {
        $altos_evidence = sprintf(
            /* translators: 1: number of sampled requests, 2: average load time */
            _n('Measured in %1$d sampled request, %2$s on average', 'Measured in %1$d sampled requests, %2$s on average', max(1, $altos_samples), 'altos'),
            $altos_samples,
            $altos_ms($altos_item['avg_ms'])
        );
    }
    $altos_note = '';
    if (!empty($altos_item['network'])) {
        $altos_note = __('Set by the network administrator: this site cannot set a rule of this plugin here.', 'altos');
    } elseif ($altos_status === 'kept') {
        $altos_stored = $altos_states[$altos_item['stored']] ?? (string) $altos_item['stored'];
        /* translators: %s: rule state (Enable, Defer, Block) */
        $altos_note = sprintf(__('You set %s here. Your rule is kept.', 'altos'), $altos_stored);
    } elseif ($altos_status === 'locked') {
        /* translators: %s: request type */
        $altos_note = sprintf(__('%s use a whitelist. A block is not added to a whitelist.', 'altos'), $altos_where);
    }

    // Why panel
    $altos_conf = sprintf(
        /* translators: 1: confidence level, 2: score in percent */
        __('%1$s, score %2$s.', 'altos'),
        $altos_levels[$altos_level],
        $altos_pct($altos_item['score'])
    ) . ' ' . sprintf(
        /* translators: 1: high threshold in percent, 2: minimum sampled requests for High, 3: medium threshold in percent, 4: minimum sampled requests for Medium */
        __('High needs a score of %1$s and %2$d sampled requests, Medium a score of %3$s and %4$d sampled requests.', 'altos'),
        $altos_pct($data['thresholds']['high'] ?? 0.9),
        $altos_min,
        $altos_pct($data['thresholds']['medium'] ?? 0.7),
        $altos_floor
    );
    if ($altos_few) {
        $altos_conf .= ' ' . sprintf(
            /* translators: %d: sampled requests behind the suggestion */
            _n('Kept lower: only %d sampled request so far.', 'Kept lower: only %d sampled requests so far.', max(1, $altos_basis), 'altos'),
            $altos_basis
        );
    }
    if ($altos_warning !== '') {
        $altos_conf .= ' ' . __('Kept at Low: see Risk.', 'altos');
    }
    if ($altos_is_type) {
        $altos_proof = sprintf(
            /* translators: 1: sampled requests with the plugin, 2: sampled requests of the request type, 3: sampled triggers with the plugin, 4: all sampled triggers, 5: request type */
            __('The plugin was loaded in %1$d of %2$d sampled requests (%3$d of %4$d triggers) of %5$s.', 'altos'),
            $altos_samples,
            max($altos_samples, $altos_basis),
            (int) ($altos_item['triggers'] ?? 0),
            (int) $altos_item['total'],
            $altos_where
        );
        if ($altos_item['source'] === 'pattern') {
            $altos_proof .= ' ' . __('Suggested from the list of plugins known not to need this request type.', 'altos');
        }
    } else {
        $altos_proof = sprintf(
            /* translators: 1: samples with the plugin, 2: sampled requests of the screen */
            __('The plugin was loaded in %1$d of %2$d sampled requests of this screen.', 'altos'),
            $altos_samples,
            (int) $altos_item['total']
        );
    }
    $altos_load = sprintf(
        /* translators: 1: average load time, 2: average number of database queries */
        __('%1$s and %2$s queries on average', 'altos'),
        $altos_ms($altos_item['avg_ms']),
        ALTOS_Page_Suggestions::num((float) $altos_item['avg_queries'], 1)
    );
    if ($altos_action === 'defer') {
        $altos_saving = __('Not measured for Defer: the plugin still loads, only later.', 'altos');
    } else {
        /* translators: %s: time in milliseconds */
        $altos_saving = sprintf(__('About %s per request, the measured load time of the plugin', 'altos'), $altos_ms($altos_item['savings_ms']));
    }
    if ($altos_is_type) {
        $altos_change = sprintf(
            /* translators: 1: plugin name, 2: request type, 3: request type mode (Load all, Blacklist) */
            __('Adds %1$s to the blocked plugins of %2$s. The mode stays %3$s.', 'altos'),
            $altos_name,
            $altos_where,
            ALTOS_Page_Suggestions::type_mode_label((string) ($altos_item['mode'] ?? 'passthrough'))
        );
        if (($altos_item['mode'] ?? 'passthrough') === 'passthrough') {
            $altos_change .= ' ' . __('While the mode is Load all, the block takes effect only after you switch it to Blacklist under Rules, Request types.', 'altos');
        }
    } else {
        $altos_change = sprintf(
            /* translators: 1: Block or Defer, 2: plugin name, 3: screen name */
            __('Stores a %1$s rule for %2$s on the screen %3$s. Other screens keep their rules.', 'altos'),
            $altos_action_label,
            $altos_name,
            (string) $altos_item['ruleLabel']
        );
    }
    $altos_rows = [
        [__('Reason', 'altos'), (string) $altos_item['reason']],
    ];
    if ($altos_warning !== '') {
        $altos_rows[] = [__('Risk', 'altos'), $altos_warning];
    }
    $altos_rows = array_merge($altos_rows, [
        [__('Evidence', 'altos'), $altos_proof],
        [__('Load', 'altos'), $altos_load],
        [__('Confidence', 'altos'), $altos_conf],
        [__('Saving', 'altos'), $altos_saving],
        [__('What Apply changes', 'altos'), $altos_change],
    ]);
    $altos_why_id = 'altos-sugg-why-' . $altos_id;
    $altos_group = (string) ($altos_item['groupLabel'] ?? '');
    ?>
    <li class="altos-sugg" data-sugg-id="<?php echo esc_attr($altos_id); ?>" data-status="<?php echo esc_attr($altos_status); ?>" data-level="<?php echo esc_attr($altos_level); ?>" data-savings="<?php echo esc_attr((string) (float) ($altos_item['share_ms'] ?? 0)); ?>" data-savings-type="<?php echo esc_attr($altos_item['kind'] === 'type' ? (string) $altos_item['where'] : 'admin'); ?>">
        <div class="sg-row">
            <input type="checkbox" data-sugg-select aria-label="<?php
            /* translators: %s: suggestion sentence */
            echo esc_attr(sprintf(__('Select suggestion: %s', 'altos'), $altos_sentence));
            ?>"<?php echo $altos_status === 'open' && $altos_level === 'high' ? ' checked' : ''; ?><?php echo $altos_status === 'open' ? '' : ' disabled'; ?>>
            <div class="sg-row__main">
                <span class="sg-row__line">
                    <span class="sg-state" data-sugg-action="<?php echo esc_attr($altos_action); ?>"><?php echo esc_html($altos_action_label); ?></span>
                    <strong><?php echo esc_html($altos_name); ?></strong>
                    <span class="sg-muted"><?php esc_html_e('on', 'altos'); ?></span>
                    <span class="sg-where"><?php echo esc_html($altos_where); ?></span>
                </span>
                <?php if ($altos_warning !== '') : ?>
                    <span class="sg-reason" data-tone="warn"><?php echo esc_html($altos_warning); ?></span>
                <?php else : ?>
                    <span class="sg-reason"><?php echo esc_html($altos_evidence); ?></span>
                <?php endif; ?>
                <?php if ($altos_note !== '') : ?>
                    <span class="sg-reason" data-tone="warn"><?php echo esc_html($altos_note); ?></span>
                <?php endif; ?>
            </div>
            <div class="sg-conf" data-level="<?php echo esc_attr($altos_level); ?>">
                <span class="sg-conf__top"><span><?php esc_html_e('Confidence', 'altos'); ?></span><strong title="<?php echo esc_attr($altos_levels[$altos_level]); ?>"><?php echo esc_html($altos_pct($altos_item['score'])); ?></strong></span>
                <span class="sg-conf__bar" aria-hidden="true"><span style="--altos-v:<?php echo esc_attr((string) $altos_score_pct); ?>"></span></span>
                <span class="altos-sr"><?php
                    /* translators: %s: confidence level */
                    echo esc_html(sprintf(__('%s confidence', 'altos'), $altos_levels[$altos_level]));
                ?></span>
            </div>
            <span class="sg-ms"<?php echo $altos_action === 'block' ? ' data-tone="ok"' : ''; ?>><?php echo esc_html($altos_action === 'block' ? "\u{2212}" . $altos_ms($altos_item['savings_ms']) : __('Not measured', 'altos')); ?></span>
            <span class="sg-actions">
                <button type="button" class="sg-btn sg-btn--primary" data-sugg-apply<?php echo $altos_status === 'open' ? '' : ' hidden'; ?> aria-label="<?php
                /* translators: %s: suggestion sentence */
                echo esc_attr(sprintf(__('Apply: %s', 'altos'), $altos_sentence));
                ?>"><?php esc_html_e('Apply', 'altos'); ?></button>
                <button type="button" class="sg-btn" data-sugg-dismiss<?php echo in_array($altos_status, ['open', 'kept', 'locked'], true) ? '' : ' hidden'; ?> aria-label="<?php
                /* translators: %s: suggestion sentence */
                echo esc_attr(sprintf(__('Dismiss: %s', 'altos'), $altos_sentence));
                ?>"><?php esc_html_e('Dismiss', 'altos'); ?></button>
                <button type="button" class="sg-btn" data-sugg-restore<?php echo $altos_status === 'dismissed' ? '' : ' hidden'; ?> aria-label="<?php
                /* translators: %s: suggestion sentence */
                echo esc_attr(sprintf(__('Restore: %s', 'altos'), $altos_sentence));
                ?>"><?php esc_html_e('Restore', 'altos'); ?></button>
                <span class="sg-done" data-sugg-done<?php echo $altos_status === 'applied' ? '' : ' hidden'; ?>><?php echo ALTOS_UI_Icons::icon('check'); // phpcs:ignore WordPress.Security.EscapeOutput -- static icon ?><?php esc_html_e('Applied', 'altos'); ?></span>
                <button type="button" class="sg-btn sg-btn--icon" data-sugg-why aria-expanded="false" aria-controls="<?php echo esc_attr($altos_why_id); ?>" aria-label="<?php
                /* translators: %s: suggestion sentence */
                echo esc_attr(sprintf(__('Why: %s', 'altos'), $altos_sentence));
                ?>"><?php echo $altos_chev; // phpcs:ignore WordPress.Security.EscapeOutput -- static icon ?></button>
            </span>
        </div>
        <div class="sg-why" id="<?php echo esc_attr($altos_why_id); ?>" hidden>
            <span class="sg-why__t"><?php esc_html_e('Why ALTOS suggests this', 'altos'); ?></span>
            <dl class="sg-why__grid">
                <?php foreach ($altos_rows as $altos_kv) : ?>
                    <div><dt><?php echo esc_html($altos_kv[0]); ?></dt><dd><?php echo esc_html($altos_kv[1]); ?></dd></div>
                <?php endforeach; ?>
            </dl>
            <?php if (!$altos_is_type) : ?>
            <div class="sg-why__actions">
                <?php
                $altos_plan = isset($altos_item['groupPlan']) && is_array($altos_item['groupPlan']) ? $altos_item['groupPlan'] : null;
                if ($altos_group !== '' && $altos_plan !== null) :
                    $altos_plan_ready = ($altos_plan['state'] ?? '') === 'ready';
                    ?>
                <button type="button" class="sg-btn" data-sugg-group data-sugg-group-title="<?php echo esc_attr((string) $altos_plan['title']); ?>" data-sugg-group-text="<?php echo esc_attr((string) $altos_plan['text']); ?>"<?php echo $altos_plan_ready ? '' : ' disabled title="' . esc_attr((string) $altos_plan['reason']) . '"'; ?>><?php
                    /* translators: %s: name of the screen group */
                    echo esc_html(sprintf(__('Apply to whole %s group', 'altos'), $altos_group));
                ?></button>
                <?php endif; ?>
                <?php if (!empty($altos_item['previewUrl'])) : ?>
                <button type="button" class="sg-btn" data-altos-preview="admin" data-altos-preview-url="<?php echo esc_url((string) $altos_item['previewUrl']); ?>" data-sugg-preview-op="<?php echo esc_attr((string) wp_json_encode(['path' => [(string) $altos_item['ruleKey'], (string) $altos_item['plugin']], 'value' => $altos_action === 'defer' ? 'defer' : 'disabled'])); ?>" title="<?php esc_attr_e('Opens this screen in a new tab with the suggested rule added to your rules, for one page load. Nothing is saved.', 'altos'); ?>"><?php
                    /* translators: %s: screen name */
                    echo esc_html(sprintf(__('Preview %s with this rule', 'altos'), (string) $altos_item['ruleLabel']));
                ?> <?php echo $altos_ext; // phpcs:ignore WordPress.Security.EscapeOutput -- static icon ?></button>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
    </li>
<?php endforeach; ?>
</ul>
<p class="altos-empty" id="altos-sugg-none" hidden><?php esc_html_e('No suggestions match this filter.', 'altos'); ?></p>
<div class="sg-foot">
    <p class="sg-foot__note" title="<?php esc_attr_e('Never suggested: plugins other plugins depend on, protected plugins, page builders, security, cache, backup, translation and cookie consent plugins, and a plugin on its own screens. Plugins that register content types or fields and add-ons of page builders stay Low on AJAX, REST, cron, WP-CLI and content screens.', 'altos'); ?>"><?php esc_html_e('Plugins other plugins depend on are never suggested for Defer, and protected, builder, security, cache and backup plugins are never suggested at all.', 'altos'); ?></p>
    <button type="button" class="sg-btn sg-btn--primary" data-sugg-apply-selected disabled><?php esc_html_e('Apply selected', 'altos'); ?> <span data-sugg-selected-count></span></button>
</div>
</section>
