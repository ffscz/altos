<?php
/**
 * ALTOS view: Tools > Change log. Rendered by ALTOS_Page_Change_Log (includes/admin-ui/pages/page-change-log.php).
 * Variables from ALTOS_UI_Page::render(): $page, $data, $section, $mode.
 */

if (!defined('ABSPATH')) {
    exit;
}

$altos_filters = isset($data['filters']) && is_array($data['filters']) ? $data['filters'] : ALTOS_Page_Change_Log::filters([]);
$altos_rows = isset($data['rows']) && is_array($data['rows']) ? $data['rows'] : [];
$altos_total = (int) ($data['total'] ?? 0);
$altos_page_no = (int) ($data['page'] ?? 1);
$altos_pages = (int) ($data['pages'] ?? 0);
$altos_args = ALTOS_Page_Change_Log::ARGS;
$altos_filtered = $altos_filters['option'] !== '' || $altos_filters['source'] !== '' || $altos_filters['user'] > 0 || $altos_filters['from'] !== '' || $altos_filters['to'] !== '';
$altos_kinds = [
    'added' => __('Added', 'altos'),
    'removed' => __('Removed', 'altos'),
    'changed' => __('Changed', 'altos'),
    'list' => __('List', 'altos'),
    'truncated' => __('Too large', 'altos'),
];
?>
<div class="altos-head">
    <div>
        <h1><?php esc_html_e('Change log', 'altos'); ?></h1>
        <p><?php
        echo esc_html(sprintf(
            /* translators: %d: number of days */
            __('Every change of rules and settings, who made it and from where. Kept for %d days. Undo puts back the value a change replaced.', 'altos'),
            (int) ($data['retention'] ?? 90)
        ));
        ?></p>
    </div>
</div>

<?php if (empty($data['installed'])) : ?>
    <section class="altos-card">
        <?php ALTOS_UI_Components::empty_state(__('No changes recorded yet', 'altos'), esc_html__('The change log table is created on the next admin page load.', 'altos')); ?>
    </section>
    <?php
    return;
endif;
?>

<section class="altos-card" aria-labelledby="altos-cl-title">
    <form class="altos-cl-filters" method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" role="search" aria-label="<?php esc_attr_e('Filter the change log', 'altos'); ?>">
        <input type="hidden" name="page" value="<?php echo esc_attr(ALTOS_Admin_App::SLUG); ?>">
        <input type="hidden" name="view" value="tools">
        <input type="hidden" name="section" value="<?php echo esc_attr(ALTOS_Page_Change_Log::SECTION); ?>">
        <label class="altos-cl-filter">
            <span class="altos-small altos-muted"><?php esc_html_e('Setting', 'altos'); ?></span>
            <select class="altos-field" name="<?php echo esc_attr($altos_args['option']); ?>">
                <option value=""><?php esc_html_e('All settings', 'altos'); ?></option>
                <?php foreach ((array) ($data['options'] ?? []) as $altos_value => $altos_label) : ?>
                    <option value="<?php echo esc_attr((string) $altos_value); ?>"<?php selected($altos_filters['option'], (string) $altos_value); ?>><?php echo esc_html((string) $altos_label); ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label class="altos-cl-filter">
            <span class="altos-small altos-muted"><?php esc_html_e('Source', 'altos'); ?></span>
            <select class="altos-field" name="<?php echo esc_attr($altos_args['source']); ?>">
                <option value=""><?php esc_html_e('All sources', 'altos'); ?></option>
                <?php foreach ((array) ($data['sources'] ?? []) as $altos_value => $altos_label) : ?>
                    <option value="<?php echo esc_attr((string) $altos_value); ?>"<?php selected($altos_filters['source'], (string) $altos_value); ?>><?php echo esc_html((string) $altos_label); ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label class="altos-cl-filter">
            <span class="altos-small altos-muted"><?php esc_html_e('User', 'altos'); ?></span>
            <select class="altos-field" name="<?php echo esc_attr($altos_args['user']); ?>">
                <option value=""><?php esc_html_e('All users', 'altos'); ?></option>
                <?php foreach ((array) ($data['users'] ?? []) as $altos_value => $altos_label) : ?>
                    <option value="<?php echo esc_attr((string) (int) $altos_value); ?>"<?php selected($altos_filters['user'], (int) $altos_value); ?>><?php echo esc_html((string) $altos_label); ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label class="altos-cl-filter">
            <span class="altos-small altos-muted"><?php esc_html_e('From', 'altos'); ?></span>
            <input class="altos-field" type="date" name="<?php echo esc_attr($altos_args['from']); ?>" value="<?php echo esc_attr($altos_filters['from']); ?>">
        </label>
        <label class="altos-cl-filter">
            <span class="altos-small altos-muted"><?php esc_html_e('To', 'altos'); ?></span>
            <input class="altos-field" type="date" name="<?php echo esc_attr($altos_args['to']); ?>" value="<?php echo esc_attr($altos_filters['to']); ?>">
        </label>
        <div class="altos-cluster altos-cl-filter-actions">
            <button type="submit" class="altos-btn altos-btn--primary"><?php esc_html_e('Filter', 'altos'); ?></button>
            <?php if ($altos_filtered) : ?>
                <a class="altos-btn altos-btn--xl" href="<?php echo esc_url(ALTOS_Page_Change_Log::url()); ?>"><?php esc_html_e('Clear filters', 'altos'); ?></a>
            <?php endif; ?>
        </div>
    </form>

    <div class="altos-split altos-cl-count">
        <h2 class="altos-title" id="altos-cl-title"><?php esc_html_e('Changes', 'altos'); ?></h2>
        <span class="altos-small altos-muted"><?php
        echo esc_html(sprintf(
            /* translators: %s: number of changes */
            _n('%s change', '%s changes', $altos_total, 'altos'),
            function_exists('number_format_i18n') ? number_format_i18n($altos_total) : (string) $altos_total
        ));
        ?></span>
    </div>

    <?php if (!$altos_rows) : ?>
        <?php
        ALTOS_UI_Components::empty_state(
            $altos_filtered ? __('No changes match these filters', 'altos') : __('No changes recorded yet', 'altos'),
            esc_html($altos_filtered ? __('Clear the filters to see all changes.', 'altos') : __('Every change of rules and settings is recorded here.', 'altos'))
        );
        ?>
    <?php else : ?>
        <ol class="altos-cl-list">
            <?php foreach ($altos_rows as $altos_row) :
                $altos_id = (int) $altos_row['id'];
                $altos_panel = 'altos-cl-diff-' . $altos_id;
                $altos_what = (string) ($altos_row['summary'] ?? $altos_row['label']);
                $altos_by = array_filter([(string) $altos_row['user'], (string) ($altos_row['area'] ?? $altos_row['sourceLabel'])], 'strlen');
                $altos_diff = (array) $altos_row['diff'];
                ?>
                <li class="altos-cl-row" data-cl-id="<?php echo esc_attr((string) $altos_id); ?>">
                    <div class="altos-cl-main">
                        <span class="altos-cl-when altos-small altos-muted"><?php echo esc_html((string) $altos_row['when']); ?></span>
                        <span class="altos-cl-what">
                            <span class="altos-strong" title="<?php echo esc_attr((string) $altos_row['option']); ?>"><?php echo esc_html($altos_what); ?></span>
                            <?php if ((int) $altos_row['undoOf'] > 0) : ?>
                                <span class="altos-badge"><?php
                                /* translators: %d: change log entry number */
                                echo esc_html(sprintf(__('Undo of #%d', 'altos'), (int) $altos_row['undoOf']));
                                ?></span>
                            <?php endif; ?>
                            <?php if ((int) $altos_row['undoneBy'] > 0) : ?>
                                <span class="altos-badge" data-tone="warn"><?php esc_html_e('Undone', 'altos'); ?></span>
                            <?php endif; ?>
                            <span class="altos-small altos-muted">#<?php echo esc_html((string) $altos_id); ?></span>
                        </span>
                        <span class="altos-cl-by altos-small altos-muted"><?php echo esc_html(implode(', ', $altos_by)); ?></span>
                        <span class="altos-cluster altos-cl-actions" style="--altos-inst-gap:6px">
                            <?php if ($altos_diff) : ?>
                                <button type="button" class="altos-btn" data-cl-toggle aria-expanded="false" aria-controls="<?php echo esc_attr($altos_panel); ?>"><?php
                                /* translators: %d: number of changed values */
                                echo esc_html(sprintf(_n('%d difference', '%d differences', count($altos_diff) + (int) $altos_row['diffMore'], 'altos'), count($altos_diff) + (int) $altos_row['diffMore']));
                                ?></button>
                            <?php endif; ?>
                            <?php if (!empty($altos_row['canUndo'])) : ?>
                                <button type="button" class="altos-btn" data-altos-undo="<?php echo esc_attr((string) $altos_id); ?>" aria-label="<?php
                                /* translators: 1: change description, 2: change log entry number */
                                echo esc_attr(sprintf(__('Undo %1$s (#%2$d)', 'altos'), $altos_what, $altos_id));
                                ?>"><?php esc_html_e('Undo', 'altos'); ?></button>
                            <?php endif; ?>
                        </span>
                    </div>
                    <?php if ($altos_diff) : ?>
                        <div class="altos-cl-diff" id="<?php echo esc_attr($altos_panel); ?>" hidden>
                            <table class="altos-cl-table">
                                <thead>
                                    <tr>
                                        <th scope="col"><?php esc_html_e('Where', 'altos'); ?></th>
                                        <th scope="col"><?php esc_html_e('Before', 'altos'); ?></th>
                                        <th scope="col"><?php esc_html_e('After', 'altos'); ?></th>
                                    </tr>
                                </thead>
                                <tbody>
                                <?php foreach ($altos_diff as $altos_line) : ?>
                                    <tr data-kind="<?php echo esc_attr((string) $altos_line['kind']); ?>">
                                        <th scope="row"><?php echo esc_html((string) $altos_line['where']); ?> <span class="altos-sr">(<?php echo esc_html($altos_kinds[$altos_line['kind']] ?? ''); ?>)</span></th>
                                        <?php if ($altos_line['kind'] === 'list') : ?>
                                            <td><?php echo $altos_line['before'] !== '' ? esc_html(sprintf(/* translators: %s: removed items */ __('Removed: %s', 'altos'), (string) $altos_line['before'])) : ''; ?></td>
                                            <td><?php echo $altos_line['after'] !== '' ? esc_html(sprintf(/* translators: %s: added items */ __('Added: %s', 'altos'), (string) $altos_line['after'])) : ''; ?></td>
                                        <?php else : ?>
                                            <td><code><?php echo esc_html((string) $altos_line['before']); ?></code></td>
                                            <td><code><?php echo esc_html((string) $altos_line['after']); ?></code></td>
                                        <?php endif; ?>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                            <?php if ((int) $altos_row['diffMore'] > 0) : ?>
                                <p class="altos-sub"><?php
                                /* translators: %d: number of differences not shown */
                                echo esc_html(sprintf(_n('%d more difference not shown.', '%d more differences not shown.', (int) $altos_row['diffMore'], 'altos'), (int) $altos_row['diffMore']));
                                ?></p>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ol>

        <?php if ($altos_pages > 1) : ?>
            <nav class="altos-split altos-cl-pager" aria-label="<?php esc_attr_e('Change log pages', 'altos'); ?>">
                <span class="altos-small altos-muted"><?php
                /* translators: 1: current page, 2: number of pages */
                echo esc_html(sprintf(__('Page %1$d of %2$d', 'altos'), $altos_page_no, $altos_pages));
                ?></span>
                <span class="altos-cluster">
                    <?php if ($altos_page_no > 1) : ?>
                        <a class="altos-btn" rel="prev" href="<?php echo esc_url(ALTOS_Page_Change_Log::url(['page' => $altos_page_no - 1] + $altos_filters)); ?>"><?php esc_html_e('Newer', 'altos'); ?></a>
                    <?php endif; ?>
                    <?php if ($altos_page_no < $altos_pages) : ?>
                        <a class="altos-btn" rel="next" href="<?php echo esc_url(ALTOS_Page_Change_Log::url(['page' => $altos_page_no + 1] + $altos_filters)); ?>"><?php esc_html_e('Older', 'altos'); ?></a>
                    <?php endif; ?>
                </span>
            </nav>
        <?php endif; ?>
    <?php endif; ?>
</section>
