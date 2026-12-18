<?php
/**
 * Network Admin > ALTOS > Sites: MU loader of the network, the network in numbers and ALTOS on each site (paged).
 * Variables from templates/network.php: $data, $section.
 */

if (!defined('ABSPATH')) {
    exit;
}

// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only paging.
$altos_paged = isset($_GET['paged']) ? absint(wp_unslash($_GET['paged'])) : 1;
$altos_sites = ALTOS_Network::sites(max(1, $altos_paged));
$altos_summary = (array) ($data['summary'] ?? []);
$altos_network_rules = (int) ($altos_summary['rules'] ?? 0);
$altos_yes = static function (?bool $on): string {
    if ($on === null) {
        return '<span class="altos-muted">&ndash;</span>';
    }
    return $on
        ? '<span class="altos-nw-state" data-tone="ok"><span class="altos-nw-state__dot" aria-hidden="true"></span>' . esc_html__('On', 'altos') . '</span>'
        : '<span class="altos-nw-state"><span class="altos-nw-state__dot" aria-hidden="true"></span>' . esc_html__('Off', 'altos') . '</span>';
};
?>
<div class="altos-head">
    <div>
        <h1><?php esc_html_e('Network', 'altos'); ?></h1>
        <p><?php esc_html_e('ALTOS on every site of this network. The MU loader and the network rules are shared; each site keeps its own rules, measurements and change log.', 'altos'); ?></p>
    </div>
</div>

<div class="altos-tl-grid">
    <?php
    $altos_tools = ALTOS_Admin_App::pages()['tools'] ?? null;
    if ($altos_tools !== null && method_exists($altos_tools, 'render_loader_card')) {
        $altos_tools->render_loader_card((array) ($data['loader'] ?? []));
    }
    ?>
    <section class="altos-card altos-tl-card" aria-labelledby="altos-nw-summary-h">
        <div class="altos-tl-card__head"><h2 class="altos-title" id="altos-nw-summary-h"><?php esc_html_e('ALTOS in this network', 'altos'); ?></h2></div>
        <p class="altos-tl-card__desc"><?php esc_html_e('Plugin filtering runs on the sites where ALTOS is active, with the rules of each site.', 'altos'); ?></p>
        <dl class="altos-tl-kv">
            <div><dt><?php esc_html_e('Sites', 'altos'); ?></dt><dd><?php echo esc_html(number_format_i18n((int) ($altos_summary['sites'] ?? 0))); ?></dd></div>
            <div><dt><?php esc_html_e('Activation', 'altos'); ?></dt><dd><?php echo !empty($altos_summary['network_active']) ? esc_html__('Network active', 'altos') : esc_html__('Activated per site', 'altos'); ?></dd></div>
            <div><dt><?php esc_html_e('Network rules', 'altos'); ?></dt><dd><?php echo esc_html(sprintf(/* translators: %s: number of rules */ _n('%s rule', '%s rules', $altos_network_rules, 'altos'), number_format_i18n($altos_network_rules))); ?></dd></div>
        </dl>
        <div class="altos-tl-card__foot">
            <a class="altos-tl-btn" href="<?php echo esc_url(ALTOS_Network_Admin::url('rules')); ?>"><?php esc_html_e('Edit network rules', 'altos'); ?></a>
        </div>
    </section>
</div>

<?php
$altos_updated = sprintf(
    /* translators: %s: time since the list was read, like "3 mins" */
    __('Read %s ago', 'altos'),
    human_time_diff((int) $altos_sites['cached'], time())
);
ALTOS_UI_Components::card_open(
    'altos-nw-sites',
    __('Sites', 'altos'),
    sprintf(
        /* translators: 1: number of sites, 2: time since the list was read */
        __('%1$s sites, %2$s', 'altos'),
        number_format_i18n((int) $altos_sites['total']),
        $altos_updated
    ),
    ALTOS_UI_Components::button([
        'label' => __('Refresh', 'altos'),
        'icon' => 'refresh',
        'size' => 'sm',
        'attrs' => ['id' => 'altos-nw-refresh'],
    ])
);
if (!$altos_sites['items']) {
    ALTOS_UI_Components::empty_state(__('No sites', 'altos'), __('This network has no sites yet.', 'altos'));
} else {
    ?>
    <div class="altos-table altos-table--sub altos-nw-sites" role="table" aria-labelledby="altos-nw-sites">
        <div role="rowgroup">
            <div class="altos-tr altos-tr--head" role="row">
                <div role="columnheader"><?php esc_html_e('Site', 'altos'); ?></div>
                <div class="altos-cells">
                    <div role="columnheader"><?php esc_html_e('ALTOS', 'altos'); ?></div>
                    <div role="columnheader" class="end"><?php esc_html_e('Rules', 'altos'); ?></div>
                    <div role="columnheader"><?php esc_html_e('Last sample', 'altos'); ?></div>
                    <div role="columnheader"><?php esc_html_e('Admin fixes', 'altos'); ?></div>
                    <div role="columnheader"><?php esc_html_e('Frontend fixes', 'altos'); ?></div>
                </div>
                <div role="columnheader"><span class="altos-sr"><?php esc_html_e('Open', 'altos'); ?></span></div>
            </div>
        </div>
        <div role="rowgroup">
            <?php foreach ($altos_sites['items'] as $altos_site) :
                $altos_name = (string) $altos_site['name'] !== '' ? (string) $altos_site['name'] : (string) $altos_site['address'];
                $altos_last = (string) $altos_site['lastSample'];
                $altos_flag = [
                    'archived' => __('Archived', 'altos'),
                    'spam' => __('Spam', 'altos'),
                    'deleted' => __('Deleted', 'altos'),
                ][(string) $altos_site['status']] ?? '';
                ?>
                <div class="altos-tr" role="row" data-altos-site="<?php echo esc_attr((string) $altos_site['id']); ?>">
                    <div role="cell" class="altos-nw-site">
                        <span class="altos-strong altos-trunc"><?php echo esc_html($altos_name); ?></span>
                        <span class="altos-small altos-muted altos-trunc altos-mono"><?php echo esc_html((string) $altos_site['address']); ?><?php echo $altos_flag !== '' ? ', ' . esc_html($altos_flag) : ''; ?></span>
                    </div>
                    <div class="altos-cells">
                        <div role="cell">
                            <span class="altos-tl"><?php esc_html_e('ALTOS', 'altos'); ?>: </span>
                            <?php if (!empty($altos_site['active'])) : ?>
                                <span class="altos-nw-state" data-tone="ok"><span class="altos-nw-state__dot" aria-hidden="true"></span><?php echo !empty($altos_site['network']) ? esc_html__('Network active', 'altos') : esc_html__('Active', 'altos'); ?></span>
                            <?php else : ?>
                                <span class="altos-nw-state"><span class="altos-nw-state__dot" aria-hidden="true"></span><?php esc_html_e('Not active', 'altos'); ?></span>
                            <?php endif; ?>
                        </div>
                        <div role="cell" class="end"><span class="altos-tl"><?php esc_html_e('Rules', 'altos'); ?>: </span><?php echo esc_html(number_format_i18n((int) $altos_site['rules'])); ?></div>
                        <div role="cell"><span class="altos-tl"><?php esc_html_e('Last sample', 'altos'); ?>: </span><?php echo $altos_last !== '' ? esc_html((string) wp_date((string) get_option('date_format', 'Y-m-d'), (int) strtotime($altos_last . ' 12:00:00 UTC'))) : '<span class="altos-muted">' . esc_html__('None yet', 'altos') . '</span>'; ?></div>
                        <div role="cell"><span class="altos-tl"><?php esc_html_e('Admin fixes', 'altos'); ?>: </span><?php echo $altos_yes($altos_site['adminFixes']); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in the closure ?></div>
                        <div role="cell"><span class="altos-tl"><?php esc_html_e('Frontend fixes', 'altos'); ?>: </span><?php echo $altos_yes($altos_site['frontendFixes']); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in the closure ?></div>
                    </div>
                    <div role="cell" class="end">
                        <?php
                        if (!empty($altos_site['active']) && (string) $altos_site['url'] !== '' && (string) $altos_site['status'] === '') {
                            $altos_open = ALTOS_UI_Components::button([
                                'label' => __('Open ALTOS', 'altos'),
                                'size' => 'sm',
                                'href' => (string) $altos_site['url'],
                                /* translators: %s: site name */
                                'attrs' => ['aria-label' => sprintf(__('Open ALTOS of %s', 'altos'), $altos_name)],
                            ]);
                        } else {
                            $altos_open = ALTOS_UI_Components::button([
                                'label' => __('Open ALTOS', 'altos'),
                                'size' => 'sm',
                                'attrs' => ['disabled' => true, 'title' => __('ALTOS is not active on this site.', 'altos')],
                            ]);
                        }
                        echo $altos_open; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts by ALTOS_UI_Components::button()
                        ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php
    if ((int) $altos_sites['pages'] > 1) {
        $altos_page = (int) $altos_sites['page'];
        echo '<nav class="altos-foot altos-nw-pager" aria-label="' . esc_attr__('Pages of sites', 'altos') . '">';
        echo '<span class="altos-small altos-muted">' . esc_html(sprintf(/* translators: 1: page, 2: number of pages */ __('Page %1$s of %2$s', 'altos'), number_format_i18n($altos_page), number_format_i18n((int) $altos_sites['pages']))) . '</span>';
        $altos_prev = $altos_page > 1
            ? ALTOS_UI_Components::button(['label' => __('Previous', 'altos'), 'size' => 'sm', 'href' => ALTOS_Network_Admin::url('', ['paged' => $altos_page - 1])])
            : ALTOS_UI_Components::button(['label' => __('Previous', 'altos'), 'size' => 'sm', 'attrs' => ['disabled' => true]]);
        $altos_next = $altos_page < (int) $altos_sites['pages']
            ? ALTOS_UI_Components::button(['label' => __('Next', 'altos'), 'size' => 'sm', 'href' => ALTOS_Network_Admin::url('', ['paged' => $altos_page + 1])])
            : ALTOS_UI_Components::button(['label' => __('Next', 'altos'), 'size' => 'sm', 'attrs' => ['disabled' => true]]);
        echo $altos_prev . $altos_next; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts by ALTOS_UI_Components::button()
        echo '</nav>';
    }
}
ALTOS_UI_Components::card_close();
