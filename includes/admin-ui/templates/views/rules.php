<?php
/**
 * ALTOS view: Rules. Fallback for a section that no page renders (the pages own every built-in section).
 * Variables from ALTOS_Admin_App::render(): $view, $section, $mode.
 */

if (!defined('ABSPATH')) {
    exit;
}

$altos_titles = [
    '' => __('Admin screens', 'altos'),
    'frontend' => __('Frontend', 'altos'),
    'request-types' => __('Request types', 'altos'),
    'conditions' => __('Conditions', 'altos'),
];
ALTOS_UI_Components::card_open('altos-rules', $altos_titles[$section] ?? $altos_titles['']);
ALTOS_UI_Components::empty_state(
    __('Rules are not editable here', 'altos'),
    __('Your saved rules still apply.', 'altos')
);
ALTOS_UI_Components::card_close();
