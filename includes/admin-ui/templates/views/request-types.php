<?php
/**
 * ALTOS view: Rules > Request types. Rendered by ALTOS_Page_Request_Types (includes/admin-ui/pages/page-request-types.php).
 * Variables from ALTOS_UI_Page::render(): $page, $data, $section, $mode.
 */

if (!defined('ABSPATH')) {
    exit;
}

$altos_info = ALTOS_Page_Request_Types::type_info();
$altos_text = isset($data['text']) && is_array($data['text']) ? $data['text'] : [];
$altos_plugins = isset($data['plugins']) && is_array($data['plugins']) ? $data['plugins'] : [];
$altos_inactive = isset($data['inactive']) && is_array($data['inactive']) ? $data['inactive'] : [];
$altos_deps = isset($data['deps']) && is_array($data['deps']) ? $data['deps'] : [];
$altos_parents = isset($data['parents']) && is_array($data['parents']) ? $data['parents'] : [];
$altos_usable = !empty($data['depsUsable']);
$altos_cascade = !empty($data['cascade']);
$altos_self = isset($data['self']) ? (string) $data['self'] : '';
$altos_active = array_merge(array_keys($altos_plugins), [$altos_self]);
$altos_modes = [
    'passthrough' => __('Load all', 'altos'),
    'whitelist' => __('Whitelist', 'altos'),
    'blacklist' => __('Blacklist', 'altos'),
];
?>
<div class="altos-head altos-rt-head">
    <div>
        <h1><?php esc_html_e('Request types', 'altos'); ?></h1>
        <p><?php echo wp_kses(__('Background requests don’t use screen rules. Give each type its own list: a <strong>whitelist</strong> loads only the plugins you pick, a <strong>blacklist</strong> loads everything except them.', 'altos'), ['strong' => []]); ?></p>
    </div>
</div>
<div class="altos-rt-info">
    <?php echo ALTOS_Page_Request_Types::svg('shield', 18, 1.8); // phpcs:ignore WordPress.Security.EscapeOutput -- fixed markup ?>
    <span><?php esc_html_e('In every mode ALTOS itself, must-use plugins and the dependencies of allowed plugins always load, so a whitelist can’t break WooCommerce extensions.', 'altos'); ?></span>
</div>
<div class="altos-rt-grid">
<?php
foreach ($altos_info as $altos_type => $altos_i) :
    $altos_t = $data['types'][$altos_type] ?? ['mode' => 'passthrough', 'block' => [], 'allow' => [], 'detect' => false, 'known' => [], 'perf' => null];
    $altos_mode = (string) $altos_t['mode'];
    $altos_perf = ALTOS_Page_Request_Types::perf_summary($altos_type, is_array($altos_t['perf'] ?? null) ? $altos_t['perf'] : null, $altos_mode);
    $altos_auto_allow = ALTOS_Page_Request_Types::auto_added($altos_t['allow'], $altos_deps, $altos_active, $altos_usable, $altos_parents, $altos_self);
    $altos_auto_block = $altos_cascade && $altos_usable ? ALTOS_Page_Request_Types::cascade_blocked($altos_t['block'], $altos_deps, $altos_self) : [];
    $altos_lists = [
        'blacklist' => ['kind' => 'block', 'files' => $altos_t['block'], 'auto' => $altos_auto_block],
        'whitelist' => ['kind' => 'allow', 'files' => $altos_t['allow'], 'auto' => $altos_auto_allow],
    ];
    $altos_hid = 'altos-rt-' . $altos_type;
    $altos_has_known = isset(ALTOS_Page_Request_Types::KNOWN_KEYS[$altos_type]);
    $altos_kid = 'altos-rt-known-' . $altos_type;
    ?>
    <section class="altos-card altos-rt" data-rt-type="<?php echo esc_attr($altos_type); ?>" aria-labelledby="<?php echo esc_attr($altos_hid); ?>">
        <div class="altos-rt__head">
            <span class="altos-rt__icon" aria-hidden="true"><?php echo ALTOS_Page_Request_Types::svg($altos_type, 18, 1.7); // phpcs:ignore WordPress.Security.EscapeOutput -- fixed markup ?></span>
            <span class="altos-rt__name">
                <h2 id="<?php echo esc_attr($altos_hid); ?>"><?php echo esc_html($altos_i['label']); ?></h2>
                <code><?php echo esc_html($altos_i['endpoint']); ?></code>
            </span>
            <span class="altos-rt-perf"<?php echo $altos_perf['title'] !== '' ? ' title="' . esc_attr($altos_perf['title']) . '"' : ''; ?>>
                <span class="altos-rt-perf__top"><?php echo esc_html($altos_perf['top']); ?></span>
                <?php if ($altos_perf['sub'] !== '') : ?>
                <span class="altos-rt-perf__sub"<?php echo $altos_perf['ok'] ? ' data-tone="ok"' : ''; ?>><?php echo esc_html($altos_perf['sub']); ?></span>
                <?php endif; ?>
            </span>
        </div>
        <div class="altos-rt__mode" data-altos-row>
            <?php
            ALTOS_UI_Components::segmented(
                'rt_mode:' . $altos_type,
                $altos_modes,
                $altos_mode,
                /* translators: %s: request type, for example AJAX */
                sprintf(__('%s mode', 'altos'), $altos_i['label'])
            );
            ?>
            <p class="altos-rt__desc" data-rt-desc><?php echo esc_html($altos_i[$altos_mode] ?? $altos_i['passthrough']); ?></p>
        </div>
        <?php foreach ($altos_lists as $altos_list_mode => $altos_list) :
            $altos_kind = $altos_list['kind'];
            $altos_pick = 'altos-rt-pick-' . $altos_type . '-' . $altos_kind;
            ?>
        <div class="altos-rt__list" data-rt-show="<?php echo esc_attr($altos_list_mode); ?>" data-altos-row<?php echo $altos_mode === $altos_list_mode ? '' : ' hidden'; ?>>
            <div class="altos-rt__chips">
                <ul class="altos-rt-chips" role="list" data-rt-chips="<?php echo esc_attr($altos_kind); ?>" aria-label="<?php echo esc_attr($altos_kind === 'allow' ? __('Allowed plugins', 'altos') : __('Blocked plugins', 'altos')); ?>">
                    <?php echo ALTOS_Page_Request_Types::chip_items($altos_kind, $altos_list['files'], $altos_list['auto'], $altos_plugins, $altos_inactive, $altos_text); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in chip_items() ?>
                </ul>
                <button type="button" class="altos-rt-add" data-rt-add="<?php echo esc_attr($altos_kind); ?>" aria-expanded="false" aria-controls="<?php echo esc_attr($altos_pick); ?>">
                    <?php echo ALTOS_UI_Icons::icon('plus'); // phpcs:ignore WordPress.Security.EscapeOutput -- built and escaped by icon() ?>
                    <?php esc_html_e('Add plugin', 'altos'); ?>
                </button>
            </div>
            <div class="altos-rt-pick" id="<?php echo esc_attr($altos_pick); ?>" data-rt-pick="<?php echo esc_attr($altos_kind); ?>" hidden>
                <input type="search" class="altos-field" data-rt-filter aria-label="<?php esc_attr_e('Find a plugin', 'altos'); ?>" placeholder="<?php esc_attr_e('Find a plugin', 'altos'); ?>" autocomplete="off">
                <ul class="altos-rt-pick__list" data-rt-options></ul>
            </div>
            <?php if ($altos_kind === 'allow') : ?>
            <p class="altos-note" data-tone="warn" data-rt-empty<?php echo $altos_list['files'] ? ' hidden' : ''; ?>><?php echo esc_html(sprintf((string) ($altos_text['emptyWhitelist'] ?? ''), $altos_i['label'])); ?></p>
            <?php else :
                $altos_nomap = !$altos_usable && array_intersect($altos_list['files'], $altos_parents);
                ?>
            <p class="altos-note" data-tone="warn" data-rt-nomap<?php echo $altos_nomap ? '' : ' hidden'; ?>><?php esc_html_e('The dependency map is not built yet, so a blocked parent plugin such as WooCommerce still loads.', 'altos'); ?></p>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
        <?php if ($altos_type === 'cron' && !empty($data['scheduled'])) : ?>
        <div class="altos-rt-sched">
            <span class="altos-rt-sched__title" id="altos-rt-sched-h"><?php esc_html_e('Plugins with scheduled events', 'altos'); ?></span>
            <ul class="altos-rt-sched__list" role="list" aria-labelledby="altos-rt-sched-h">
                <?php foreach ((array) $data['scheduled'] as $altos_row) : ?>
                <li><?php
                    /* translators: 1: plugin name, 2: number of scheduled events */
                    echo esc_html(sprintf(__('%1$s: %2$s', 'altos'), (string) $altos_row['name'], ALTOS_Page_Request_Types::number((int) $altos_row['count'])));
                ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
        <?php endif; ?>
        <div class="altos-rt__foot">
            <div class="altos-rt__foot-head">
                <span class="altos-rt__foot-title" id="<?php echo esc_attr($altos_kid . '-h'); ?>"<?php
                if ($altos_has_known) {
                    /* translators: %s: name of the detection switch */
                    echo ' title="' . esc_attr(sprintf(__('Used in Whitelist mode when "%s" is on. The first matching exception applies. Save with the change bar.', 'altos'), $altos_i['detect'])) . '"';
                }
                ?>><?php esc_html_e('Exceptions', 'altos'); ?></span>
                <span class="altos-rt__foot-tools">
                <?php if (isset(ALTOS_Page_Request_Types::DETECT_KEYS[$altos_type])) : ?>
                    <label class="altos-rt-detect" for="<?php echo esc_attr('altos-rt-detect-' . $altos_type); ?>" title="<?php echo esc_attr($altos_i['detect_desc']); ?>" data-rt-show="whitelist" data-altos-row<?php echo $altos_mode === 'whitelist' ? '' : ' hidden'; ?>>
                        <span><?php echo esc_html($altos_i['detect']); ?></span>
                        <input type="checkbox" role="switch" class="altos-switch altos-rt-detect__switch" id="<?php echo esc_attr('altos-rt-detect-' . $altos_type); ?>" data-altos-key="<?php echo esc_attr('rt_detect:' . $altos_type); ?>"<?php echo !empty($altos_t['detect']) ? ' checked' : ''; ?>>
                    </label>
                <?php endif; ?>
                <?php if ($altos_has_known) : ?>
                    <button type="button" class="altos-rt-known-add" data-rt-known-add aria-expanded="false" aria-controls="<?php echo esc_attr($altos_kid . '-form'); ?>"><?php esc_html_e('Add exception', 'altos'); ?></button>
                <?php else : ?>
                    <button type="button" class="altos-rt-known-add" disabled title="<?php echo esc_attr($altos_i['no_exceptions']); ?>"><?php esc_html_e('Add exception', 'altos'); ?></button>
                <?php endif; ?>
                </span>
            </div>
            <?php if ($altos_has_known) : ?>
            <ul class="altos-rt-known" data-rt-known data-altos-row aria-labelledby="<?php echo esc_attr($altos_kid . '-h'); ?>">
                <?php echo ALTOS_Page_Request_Types::known_items((array) $altos_t['known'], $altos_plugins, $altos_text); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in known_items() ?>
            </ul>
            <form class="altos-rt-known-form altos-stack" id="<?php echo esc_attr($altos_kid . '-form'); ?>" data-rt-known-form hidden novalidate aria-labelledby="<?php echo esc_attr($altos_kid . '-form-h'); ?>" style="--altos-inst-gap:10px">
                <span class="altos-small altos-strong" id="<?php echo esc_attr($altos_kid . '-form-h'); ?>" data-rt-known-form-title tabindex="-1"><?php esc_html_e('Add exception', 'altos'); ?></span>
                <div class="altos-stack" style="--altos-inst-gap:4px">
                    <label class="altos-small" for="<?php echo esc_attr($altos_kid . '-pattern'); ?>"><?php echo esc_html($altos_i['pattern']); ?></label>
                    <input type="text" class="altos-field" id="<?php echo esc_attr($altos_kid . '-pattern'); ?>" name="pattern" maxlength="100" autocomplete="off" spellcheck="false" aria-describedby="<?php echo esc_attr($altos_kid . '-pattern-hint ' . $altos_kid . '-error'); ?>">
                    <span class="altos-sub" id="<?php echo esc_attr($altos_kid . '-pattern-hint'); ?>"><?php echo esc_html($altos_i['pattern_hint']); ?></span>
                </div>
                <fieldset class="altos-stack" style="--altos-inst-gap:6px">
                    <legend class="altos-small"><?php esc_html_e('Effect', 'altos'); ?></legend>
                    <label class="altos-cluster" style="--altos-inst-gap:8px"><input type="radio" name="effect" value="all" checked><span><?php esc_html_e('Load all plugins', 'altos'); ?></span></label>
                    <label class="altos-cluster" style="--altos-inst-gap:8px"><input type="radio" name="effect" value="plugins"><span><?php esc_html_e('Add these plugins to the whitelist', 'altos'); ?></span></label>
                    <div class="altos-rt-known-plugins" data-rt-known-plugins hidden>
                        <?php foreach ($altos_plugins as $altos_file => $altos_name) : ?>
                        <label class="altos-cluster" style="--altos-inst-gap:8px"><input type="checkbox" name="plugins" value="<?php echo esc_attr((string) $altos_file); ?>"><span class="altos-trunc"><?php echo esc_html((string) $altos_name); ?></span></label>
                        <?php endforeach; ?>
                    </div>
                </fieldset>
                <p class="altos-note" data-tone="danger" id="<?php echo esc_attr($altos_kid . '-error'); ?>" data-rt-known-error hidden></p>
                <div class="altos-cluster" style="--altos-inst-gap:8px">
                    <button type="button" class="altos-btn altos-btn--xl" data-rt-known-cancel><?php esc_html_e('Cancel', 'altos'); ?></button>
                    <button type="submit" class="altos-btn altos-btn--primary" data-rt-known-submit><?php esc_html_e('Add exception', 'altos'); ?></button>
                </div>
            </form>
            <?php else : ?>
            <ul class="altos-rt-known" aria-labelledby="<?php echo esc_attr($altos_kid . '-h'); ?>">
                <li class="altos-rt-known__none"><?php echo esc_html((string) ($altos_text['noneKnown'] ?? '')); ?></li>
            </ul>
            <?php endif; ?>
        </div>
    </section>
<?php endforeach; ?>
</div>
