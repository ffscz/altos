<?php
/**
 * Markup helpers (components) for the ALTOS admin UI.
 *
 * All methods print escaped HTML styled by assets/ui/altos-ui.css.
 * Internal rule values (enabled, defer, disabled) are kept in data attributes,
 * the visible labels are Enable, Defer and Block.
 *
 * @package ALTOS
 */

if (!defined('ABSPATH')) {
    exit;
}

final class ALTOS_UI_Components {

    /**
     * Allowed inline HTML in descriptions, intros and notices.
     *
     * @return array<string,array<string,bool>>
     */
    private static function allowed_tags(): array {
        return [
            'code'   => [],
            'strong' => [],
            'em'     => [],
            'br'     => [],
            'a'      => ['href' => true, 'target' => true, 'rel' => true],
        ];
    }

    /**
     * Narrow allowlist for action markup (buttons, links, icons).
     *
     * @return array<string,array<string,bool>>
     */
    private static function allowed_actions(): array {
        // wp_kses() knows only the "data-*" wildcard, so ARIA attributes are listed one by one.
        $common = ['class' => true, 'id' => true, 'data-*' => true];
        foreach (['label', 'labelledby', 'describedby', 'expanded', 'controls', 'pressed', 'hidden', 'current', 'haspopup', 'disabled', 'live'] as $aria) {
            $common['aria-' . $aria] = true;
        }
        return [
            'a'      => $common + ['href' => true, 'target' => true, 'rel' => true],
            'button' => $common + ['type' => true, 'disabled' => true],
            'span'   => $common,
            'svg'    => $common + ['focusable' => true],
            'use'    => ['href' => true],
            'strong' => [],
            'em'     => [],
            'code'   => [],
            'br'     => [],
        ];
    }

    /**
     * Keep only valid id characters.
     *
     * @param string $id Raw id.
     * @return string
     */
    private static function clean_id(string $id): string {
        return (string) preg_replace('/[^A-Za-z0-9_-]/', '', $id);
    }

    /**
     * Open a card section. Close it with card_close().
     *
     * @param string $id           Heading id (used by aria-labelledby).
     * @param string $title        Card title.
     * @param string $intro        Optional short description under the title.
     * @param string $actions_html Optional markup for actions on the right (buttons, links), filtered to a narrow allowlist.
     */
    public static function card_open(string $id, string $title, string $intro = '', string $actions_html = ''): void {
        $id    = self::clean_id($id);
        $label = $id !== '' ? ' aria-labelledby="' . esc_attr($id) . '"' : '';
        $hid   = $id !== '' ? ' id="' . esc_attr($id) . '"' : '';
        echo '<section class="altos-card"' . $label . '>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above
        echo '<div class="altos-split"><div><h2 class="altos-title"' . $hid . '>' . esc_html($title) . '</h2>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above
        if ($intro !== '') {
            echo '<span class="altos-sub">' . wp_kses($intro, self::allowed_tags()) . '</span>';
        }
        echo '</div>';
        if ($actions_html !== '') {
            echo '<div class="altos-cluster">' . wp_kses($actions_html, self::allowed_actions()) . '</div>';
        }
        echo '</div>';
    }

    /**
     * Close a card opened by card_open().
     */
    public static function card_close(): void {
        echo '</section>';
    }

    /**
     * Print a notice: a tinted box with an 18 px icon (info blue, warn amber, ok green, danger red).
     *
     * @param string $html Message with optional inline tags.
     * @param string $tone One of info, ok, warn, danger.
     * @param bool   $live True for notices injected at run time (adds role alert).
     */
    public static function notice(string $html, string $tone = 'info', bool $live = false): void {
        $icons = ['info' => 'info', 'ok' => 'check', 'warn' => 'warn', 'danger' => 'warn'];
        if (!isset($icons[$tone])) {
            $tone = 'info';
        }
        $role = $live ? ' role="alert"' : '';
        // phpcs:disable WordPress.Security.EscapeOutput -- $role is a fixed literal, the icon is built from escaped parts.
        echo '<div class="altos-notice" data-tone="' . esc_attr($tone) . '"' . $role . '>'
            . ALTOS_UI_Icons::icon($icons[$tone]) . '<span>' . wp_kses($html, self::allowed_tags()) . '</span></div>';
        // phpcs:enable
    }

    /**
     * Print one settings row with a switch.
     *
     * Args: id (required), name, title (visible label; without it aria-label falls back to name), label (aria-label override), description, hint, checked (bool), disabled (bool),
     * value, child (bool), class (add altos-switch--lg for the 48 x 28 switch), data (array of data-attribute name => value).
     *
     * @param array $args Row arguments.
     */
    public static function switch_row(array $args): void {
        $args = array_merge([
            'id'          => '',
            'name'        => '',
            'title'       => '',
            'description' => '',
            'hint'        => '',
            'checked'     => false,
            'disabled'    => false,
            'value'       => '',
            'child'       => false,
            'class'       => '',
            'label'       => '',
            'data'        => [],
        ], $args);
        $id = self::clean_id((string) $args['id']);
        if ($id === '') {
            return;
        }
        $name    = $args['name'] !== '' ? (string) $args['name'] : $id;
        $desc_id = $id . '-desc';
        $hint_id = $id . '-hint';
        $row_cls = 'altos-set' . ($args['child'] ? ' altos-set--child' : '');

        echo '<div class="' . esc_attr($row_cls) . '" id="' . esc_attr($id . '-row') . '">';
        echo '<div><div class="altos-set__label"><label for="' . esc_attr($id) . '">' . esc_html((string) $args['title']) . '</label></div>';
        if ($args['description'] !== '') {
            echo '<p class="altos-set__desc" id="' . esc_attr($desc_id) . '">' . wp_kses((string) $args['description'], self::allowed_tags()) . '</p>';
        }
        if ($args['hint'] !== '') {
            echo '<p class="altos-note" data-tone="warn" id="' . esc_attr($hint_id) . '">' . wp_kses((string) $args['hint'], self::allowed_tags()) . '</p>';
        }
        echo '</div><div>';

        $attrs = '';
        foreach ((array) $args['data'] as $key => $val) {
            $dkey = sanitize_key((string) $key);
            if ($dkey === '' || preg_match('/^[0-9]/', $dkey)) {
                continue;
            }
            $attrs .= ' data-' . esc_attr($dkey) . '="' . esc_attr((string) $val) . '"';
        }
        if (trim((string) $args['title']) === '') {
            $aria   = $args['label'] !== '' ? (string) $args['label'] : $name;
            $attrs .= ' aria-label="' . esc_attr($aria) . '"';
        }
        if ($args['value'] !== '') {
            $attrs .= ' value="' . esc_attr((string) $args['value']) . '"';
        }
        $described = [];
        if ($args['description'] !== '') {
            $described[] = $desc_id;
        }
        if ($args['hint'] !== '') {
            $described[] = $hint_id;
        }
        if ($described) {
            $attrs .= ' aria-describedby="' . esc_attr(implode(' ', $described)) . '"';
        }
        if ($args['checked']) {
            $attrs .= ' checked';
        }
        if ($args['disabled']) {
            $attrs .= ' disabled';
        }
        $extra_cls = trim((string) preg_replace('/[^A-Za-z0-9_ -]/', '', (string) $args['class']));
        $cls       = 'altos-switch' . ($extra_cls !== '' ? ' ' . $extra_cls : '');
        echo '<input type="checkbox" role="switch" class="' . esc_attr($cls) . '" id="' . esc_attr($id) . '" name="' . esc_attr($name) . '"' . $attrs . '>'; // phpcs:ignore WordPress.Security.EscapeOutput -- parts escaped above
        echo '</div></div>';
    }

    /**
     * Print a segmented control (button group, one option pressed).
     *
     * @param string               $name    Control name (data-altos-name).
     * @param array<string,string> $options Value => visible label.
     * @param string               $current Currently selected value.
     * @param string               $label   Accessible group label.
     */
    public static function segmented(string $name, array $options, string $current, string $label): void {
        echo '<div class="altos-seg" role="group" aria-label="' . esc_attr($label) . '" data-altos-name="' . esc_attr($name) . '">';
        foreach ($options as $value => $text) {
            printf(
                '<button type="button" data-altos-value="%1$s" data-label="%2$s" aria-pressed="%3$s">%4$s</button>',
                esc_attr((string) $value),
                esc_attr((string) $text),
                ((string) $value === $current) ? 'true' : 'false',
                esc_html((string) $text)
            );
        }
        echo '</div>';
    }

    /**
     * Print the Enable / Defer / Block control for one plugin rule.
     *
     * State is one of enabled, defer, disabled or default (nothing pressed).
     * Options: label (display name for aria-label), inherited_from (string), inherited (state the Default resolves
     * to, outlined dashed while nothing is pressed), defer (false renders Enable / Block only), defer_disabled (bool),
     * protected (bool).
     *
     * @param string $plugin Plugin identifier (data-altos-plugin).
     * @param string $state  Current state.
     * @param array  $opts   Options.
     */
    public static function rule_state(string $plugin, string $state, array $opts = []): void {
        if (!empty($opts['protected'])) {
            echo '<span class="altos-badge" data-altos-source="protected" data-altos-plugin="' . esc_attr($plugin) . '">'
                . ALTOS_UI_Icons::icon('lock') . esc_html__('Protected', 'altos') . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped parts
            return;
        }
        $defer = !array_key_exists('defer', $opts) || !empty($opts['defer']);
        $known = $defer ? ['enabled', 'defer', 'disabled'] : ['enabled', 'disabled'];
        if (!in_array($state, $known, true)) {
            $state = 'default';
        }
        $buttons = [
            'enabled'  => __('Enable', 'altos'),
            'defer'    => __('Defer', 'altos'),
            'disabled' => __('Block', 'altos'),
        ];
        if (!$defer) {
            unset($buttons['defer']);
        }
        $group = ' class="altos-seg" role="group" data-altos-plugin="' . esc_attr($plugin) . '" data-altos-state="' . esc_attr($state) . '"';
        $inherited = isset($opts['inherited']) ? (string) $opts['inherited'] : '';
        if (in_array($inherited, $known, true)) {
            $group .= ' data-altos-inherited="' . esc_attr($inherited) . '"';
        }
        $name   = isset($opts['label']) && (string) $opts['label'] !== '' ? (string) $opts['label'] : $plugin;
        /* translators: %s: plugin name */
        $group .= ' aria-label="' . esc_attr(sprintf(__('Rule for %s', 'altos'), $name)) . '"';
        if ($state === 'default') {
            $group .= ' data-altos-default="1"';
            $from = isset($opts['inherited_from']) ? (string) $opts['inherited_from'] : '';
            if ($from !== '') {
                /* translators: %s: where the default comes from */
                $group .= ' title="' . esc_attr(sprintf(__('Inherited from %s', 'altos'), $from)) . '"';
            }
        }
        echo '<div' . $group . '>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above
        foreach ($buttons as $value => $text) {
            $extra = '';
            if ($value === 'defer' && !empty($opts['defer_disabled'])) {
                $extra = ' disabled title="' . esc_attr__('Core dependency, cannot be deferred', 'altos') . '"';
            }
            printf(
                '<button type="button" data-altos-value="%1$s" data-label="%2$s" aria-pressed="%3$s"%4$s>%5$s</button>',
                esc_attr($value),
                esc_attr($text),
                $state === $value ? 'true' : 'false',
                $extra, // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above
                esc_html($text)
            );
        }
        echo '</div>';
    }

    /**
     * Print a small badge telling where a rule value comes from (icon plus text, never colour only).
     *
     * @param string $type  inherited|override|suggested|protected|condition|unsaved.
     * @param string $label Visible text.
     */
    public static function source_badge(string $type, string $label): void {
        $icons = [
            'inherited' => 'branch',
            'override'  => 'pencil',
            'suggested' => 'bulb',
            'protected' => 'lock',
            'condition' => 'filter',
            'unsaved'   => 'pencil',
        ];
        if (!isset($icons[$type])) {
            $type = 'inherited';
        }
        $tone = $type === 'unsaved' ? ' data-tone="warn"' : '';
        // phpcs:disable WordPress.Security.EscapeOutput -- $tone is a fixed literal, the icon is built from escaped parts.
        echo '<span class="altos-badge" data-altos-source="' . esc_attr($type) . '"' . $tone . '>'
            . ALTOS_UI_Icons::icon($icons[$type]) . esc_html($label) . '</span>';
        // phpcs:enable
    }

    /**
     * Print a key/value list.
     *
     * @param array $rows Either label => value, or a list of [label, value] pairs. Values may use inline tags.
     */
    public static function kv_list(array $rows): void {
        echo '<dl class="altos-list">';
        foreach ($rows as $key => $row) {
            if (is_array($row)) {
                $label = (string) ($row[0] ?? '');
                $value = (string) ($row[1] ?? '');
            } else {
                $label = (string) $key;
                $value = (string) $row;
            }
            echo '<div class="altos-li altos-li--kv"><dt>' . esc_html($label) . '</dt><dd>' . wp_kses($value, self::allowed_tags()) . '</dd></div>';
        }
        echo '</dl>';
    }

    /**
     * Print an empty state block.
     *
     * @param string $title       Short title.
     * @param string $text        Explanation with optional inline tags.
     * @param string $action_html Optional action markup (link or button), filtered to a narrow allowlist.
     */
    public static function empty_state(string $title, string $text, string $action_html = ''): void {
        echo '<div class="altos-empty"><strong class="altos-strong">' . esc_html($title) . '</strong><span>' . wp_kses($text, self::allowed_tags()) . '</span>';
        if ($action_html !== '') {
            echo wp_kses($action_html, self::allowed_actions());
        }
        echo '</div>';
    }

    /**
     * HTML attributes from name => value. Allowed: id, class, title, type, form, target, rel, disabled, hidden,
     * tabindex, aria-* and data-*; event handlers, style, href and anything else are dropped. true prints the bare
     * attribute, false and null skip it, every value goes through esc_attr().
     *
     * @param array<string,mixed> $attrs Attributes.
     * @return string Leading space included when not empty.
     */
    public static function attrs(array $attrs): string {
        $allowed = ['id', 'class', 'title', 'type', 'form', 'target', 'rel', 'disabled', 'hidden', 'tabindex', 'role'];
        $out = '';
        foreach ($attrs as $name => $value) {
            $name = strtolower((string) $name);
            if (!preg_match('/^[a-z][a-z0-9-]*$/', $name) || (!in_array($name, $allowed, true) && strpos($name, 'aria-') !== 0 && strpos($name, 'data-') !== 0)) {
                continue;
            }
            if ($value === null || $value === false || is_array($value) || is_object($value)) {
                continue;
            }
            if ($name === 'class') {
                $value = trim((string) preg_replace('/[^A-Za-z0-9_ -]/', '', (string) $value));
                if ($value === '') {
                    continue;
                }
            }
            $out .= $value === true ? ' ' . $name : ' ' . $name . '="' . esc_attr((string) $value) . '"';
        }
        return $out;
    }

    /**
     * Markup of one button or link button.
     *
     * Args: label, variant (primary|secondary|danger), size (''|sm|lg|xl), icon (ALTOS_UI_Icons name), href (a link
     * instead of a button), icon_only (true: the label becomes aria-label), attrs (see attrs()).
     * Sizes from the design: primary 40 px, secondary 36 px, sm 32 px; in the top bar every button is 40 px.
     *
     * @param array<string,mixed> $args Button arguments.
     * @return string
     */
    public static function button(array $args): string {
        $label = (string) ($args['label'] ?? '');
        $variant = (string) ($args['variant'] ?? 'secondary');
        $size = (string) ($args['size'] ?? '');
        $attrs = isset($args['attrs']) && is_array($args['attrs']) ? $args['attrs'] : [];
        $class = 'altos-btn';
        if (in_array($variant, ['primary', 'danger'], true)) {
            $class .= ' altos-btn--' . $variant;
        }
        if (in_array($size, ['sm', 'lg', 'xl'], true)) {
            $class .= ' altos-btn--' . $size;
        }
        if (!empty($args['icon_only'])) {
            $class .= ' altos-btn--icon';
            $attrs['aria-label'] = $label;
            $attrs['title'] = $attrs['title'] ?? $label;
        }
        $attrs['class'] = trim($class . ' ' . (string) ($attrs['class'] ?? ''));
        unset($attrs['href'], $attrs['style']);
        $icon = isset($args['icon']) && (string) $args['icon'] !== '' ? ALTOS_UI_Icons::icon(sanitize_key((string) $args['icon'])) : '';
        $text = !empty($args['icon_only']) ? '' : esc_html($label);
        $href = isset($args['href']) ? (string) $args['href'] : '';
        if ($href !== '') {
            unset($attrs['type'], $attrs['form'], $attrs['disabled']);
            return '<a href="' . esc_url($href) . '"' . self::attrs($attrs) . '>' . $icon . $text . '</a>';
        }
        unset($attrs['target'], $attrs['rel']);
        $attrs = ['type' => 'button'] + $attrs;
        return '<button' . self::attrs($attrs) . '>' . $icon . $text . '</button>';
    }

    /**
     * Unsaved changes counter of the change bar ("2 unsaved changes" with an amber dot), hidden while nothing
     * changed. It sits first in the right part of the top bar; altos-ui.js fills #altos-bar-text.
     */
    public static function change_bar(): void {
        echo '<span class="altos-dirty" id="altos-bar" hidden><span class="altos-dirty__dot" aria-hidden="true"></span><span id="altos-bar-text" aria-live="polite"></span></span>';
    }

    /**
     * Discard and Save changes of the change bar. Discard shows only while something changed; Save changes too,
     * unless $always (then it stays visible and is disabled while nothing changed). $discard does the same for
     * Discard.
     *
     * @param bool $always  Keep Save changes visible.
     * @param bool $discard Keep Discard visible.
     * @return string
     */
    public static function save_buttons(bool $always = false, bool $discard = false): string {
        $kept = ['disabled' => true, 'data-altos-always' => '1'];
        return self::button([
            'label' => __('Discard', 'altos'),
            'attrs' => ['id' => 'altos-discard'] + ($discard ? $kept : ['hidden' => true]),
        ]) . self::button([
            'label' => __('Save changes', 'altos'),
            'variant' => 'primary',
            'attrs' => ['id' => 'altos-save'] + ($always ? $kept : ['hidden' => true]),
        ]);
    }

    /**
     * Print the actions of a page in the top bar (ALTOS_UI_Page::topbar_actions()). The Discard and Save changes
     * buttons go where an action of type 'save' is, else last; a 'save' action with 'buttons' => false leaves
     * them out. An action of type 'menu' is a menu button with its own popup (menu()).
     *
     * @param array<int,mixed> $actions Actions.
     */
    public static function topbar_actions(array $actions): void {
        $html = '';
        $saved = false;
        foreach ($actions as $action) {
            if (!is_array($action)) {
                continue;
            }
            $type = (string) ($action['type'] ?? '');
            if ($type === 'save') {
                if (!$saved) {
                    $html .= ($action['buttons'] ?? true) === false ? '' : self::save_buttons(!empty($action['always']), !empty($action['discard']));
                    $saved = true;
                }
                continue;
            }
            if ($type === 'menu') {
                $html .= self::menu($action);
                continue;
            }
            if ((string) ($action['label'] ?? '') === '') {
                continue;
            }
            $action['size'] = '';
            $html .= self::button($action);
        }
        if (!$saved) {
            $html .= self::save_buttons(false);
        }
        echo $html; // phpcs:ignore WordPress.Security.EscapeOutput -- built by button() and menu() from escaped parts
    }

    /**
     * Rows of a menu: links or buttons with role menuitem. An item: label, description (a second line), href or
     * attrs (a button), icon.
     *
     * @param array<int,mixed> $items Items.
     */
    private static function menu_rows(array $items): string {
        $rows = '';
        foreach ($items as $item) {
            if (!is_array($item) || (string) ($item['label'] ?? '') === '') {
                continue;
            }
            $desc = (string) ($item['description'] ?? '');
            $attrs = isset($item['attrs']) && is_array($item['attrs']) ? $item['attrs'] : [];
            $attrs['class'] = trim('altos-menu__item' . ($desc !== '' ? ' altos-menu__item--desc' : '') . ' ' . (string) ($attrs['class'] ?? ''));
            $attrs['role'] = 'menuitem';
            $attrs['tabindex'] = '-1';
            unset($attrs['href'], $attrs['style']);
            $icon = isset($item['icon']) && (string) $item['icon'] !== '' ? ALTOS_UI_Icons::icon(sanitize_key((string) $item['icon'])) : '';
            $text = $desc !== ''
                ? '<span class="altos-menu__text"><span class="altos-menu__label">' . esc_html((string) $item['label']) . '</span><span class="altos-menu__desc">' . esc_html($desc) . '</span></span>'
                : '<span>' . esc_html((string) $item['label']) . '</span>';
            $href = isset($item['href']) ? (string) $item['href'] : '';
            if ($href !== '') {
                unset($attrs['type'], $attrs['form'], $attrs['disabled']);
                $rows .= '<a href="' . esc_url($href) . '"' . self::attrs($attrs) . '>' . $icon . $text . '</a>';
            } else {
                unset($attrs['target'], $attrs['rel']);
                $rows .= '<button' . self::attrs(['type' => 'button'] + $attrs) . '>' . $icon . $text . '</button>';
            }
        }
        return $rows;
    }

    /** @var int Menus printed in this request without an id of their own. */
    private static $menus = 0;

    /**
     * Markup of a menu button with its popup (the menu button pattern of altos-ui.js: arrows, Home, End, Escape
     * closes and gives focus back to the button, Tab and a click outside close). Args: label, variant (primary|
     * secondary), icon (before the label), items (see menu_rows()), attrs of the button (id: the popup gets
     * "<id>-menu"). Empty without items.
     *
     * @param array<string,mixed> $args Menu arguments.
     * @return string
     */
    public static function menu(array $args): string {
        $rows = self::menu_rows(isset($args['items']) && is_array($args['items']) ? $args['items'] : []);
        $label = (string) ($args['label'] ?? '');
        if ($rows === '' || $label === '') {
            return '';
        }
        $attrs = isset($args['attrs']) && is_array($args['attrs']) ? $args['attrs'] : [];
        $id = sanitize_key((string) ($attrs['id'] ?? ''));
        if ($id === '') {
            $id = 'altos-menu-' . (++self::$menus);
        }
        $class = 'altos-btn altos-menu__btn' . (($args['variant'] ?? '') === 'primary' ? ' altos-btn--primary' : '');
        $attrs = ['type' => 'button'] + $attrs;
        $attrs['id'] = $id;
        $attrs['class'] = trim($class . ' ' . (string) ($attrs['class'] ?? ''));
        $attrs['aria-haspopup'] = 'menu';
        $attrs['aria-expanded'] = 'false';
        $attrs['aria-controls'] = $id . '-menu';
        unset($attrs['href'], $attrs['style'], $attrs['target'], $attrs['rel']);
        $icon = isset($args['icon']) && (string) $args['icon'] !== '' ? ALTOS_UI_Icons::icon(sanitize_key((string) $args['icon'])) : '';
        return '<div class="altos-menu">'
            . '<button' . self::attrs($attrs) . '>' . $icon . esc_html($label) . ALTOS_UI_Icons::icon('chev') . '</button>'
            . '<div class="altos-menu__list" id="' . esc_attr($id . '-menu') . '" role="menu" aria-labelledby="' . esc_attr($id) . '" hidden>' . $rows . '</div>'
            . '</div>';
    }

    /**
     * Print the Actions menu of the top bar: a menu button and a list of menu items (links or buttons).
     *
     * @param array<int,mixed> $items Items: label, href or attrs, icon.
     */
    public static function actions_menu(array $items): void {
        echo self::menu(['label' => __('Actions', 'altos'), 'items' => $items, 'attrs' => ['id' => 'altos-actions']]); // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts
    }

    /**
     * Print the screen reader status region and the visual toast.
     */
    public static function toast_region(): void {
        echo '<div class="altos-sr" role="status" id="altos-status"></div>';
        echo '<div class="altos-float altos-float--top" aria-hidden="true" id="altos-toast" hidden><span class="altos-float__icon">'
            . ALTOS_UI_Icons::icon('check') . '</span><span></span></div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- static icon
    }
}
