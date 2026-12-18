<?php
/**
 * ALTOS view: Tools. Fallback for a section that no page renders.
 * Variables from ALTOS_Admin_App::render(): $view, $section, $mode.
 */

if (!defined('ABSPATH')) {
    exit;
}

$altos_titles = [
    '' => __('Dependencies', 'altos'),
    'updates' => __('Update Optimizer', 'altos'),
];
ALTOS_UI_Components::card_open('altos-tools', $altos_titles[$section] ?? $altos_titles['']);
ALTOS_UI_Components::empty_state(
    __('This tool is not available here', 'altos'),
    __('Export and import, the loader and safe mode are in Tools.', 'altos'),
    '<a class="altos-btn" href="' . esc_url(ALTOS_Admin_App::url('tools', 'maintenance')) . '">' . esc_html__('Open Tools', 'altos') . '</a>'
);
ALTOS_UI_Components::card_close();
