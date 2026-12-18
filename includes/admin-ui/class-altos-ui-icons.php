<?php
/**
 * SVG icon sprite and icon helper for the ALTOS admin UI.
 *
 * Style: 24 viewBox, stroke currentColor, stroke-width 1.5, no fill
 * (the stroke settings come from altos-ui.css, symbols carry only geometry).
 *
 * @package ALTOS
 */

if (!defined('ABSPATH')) {
    exit;
}

final class ALTOS_UI_Icons {

    /**
     * Symbol geometry keyed by icon name (symbol id is "altos-i-" + name).
     *
     * @return array<string,string>
     */
    private static function symbols(): array {
        return [
            'dash'     => '<rect width="7" height="9" x="3" y="3" rx="1"></rect><rect width="7" height="5" x="14" y="3" rx="1"></rect><rect width="7" height="9" x="14" y="12" rx="1"></rect><rect width="7" height="5" x="3" y="16" rx="1"></rect>',
            'search'   => '<circle cx="11" cy="11" r="7"></circle><path d="m20 20-3.5-3.5"></path>',
            'chev'     => '<path d="m6 9 6 6 6-6"></path>',
            'chevr'    => '<path d="m9 18 6-6-6-6"></path>',
            'menu'     => '<path d="M4 7h16M4 12h16M4 17h16"></path>',
            'sun'      => '<circle cx="12" cy="12" r="4"></circle><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M6.3 17.7l-1.4 1.4M19.1 4.9l-1.4 1.4"></path>',
            'moon'     => '<path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z"></path>',
            'warn'     => '<path d="m21.7 18-8-14a2 2 0 0 0-3.4 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.7-3M12 9v4M12 17h.01"></path>',
            'check'    => '<path d="M20 6 9 17l-5-5"></path>',
            'info'     => '<circle cx="12" cy="12" r="9"></circle><path d="M12 11v5M12 8h.01"></path>',
            'x'        => '<path d="M18 6 6 18M6 6l12 12"></path>',
            'plus'     => '<path d="M12 5v14M5 12h14"></path>',
            'ext'      => '<path d="M7 7h10v10M7 17 17 7"></path>',
            'copy'     => '<rect width="14" height="14" x="8" y="8" rx="2"></rect><path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"></path>',
            'refresh'  => '<path d="M3 12a9 9 0 0 1 9-9 9.75 9.75 0 0 1 6.74 2.74L21 8"></path><path d="M21 3v5h-5"></path><path d="M21 12a9 9 0 0 1-9 9 9.75 9.75 0 0 1-6.74-2.74L3 16"></path><path d="M8 16H3v5"></path>',
            'trash'    => '<path d="M3 6h18M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path>',
            'sliders'  => '<path d="M4 21v-7M4 10V3M12 21v-9M12 8V3M20 21v-5M20 12V3M1 14h6M9 8h6M17 16h6"></path>',
            'pencil'   => '<path d="M12 20h9M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4Z"></path>',
            'shield'   => '<path d="M12 3 4 6v6c0 4.5 3.2 8 8 9 4.8-1 8-4.5 8-9V6Z"></path><path d="m9 12 2 2 4-4"></path>',
            // Menu icons.
            'monitor'  => '<rect width="20" height="14" x="2" y="3" rx="2"></rect><path d="M8 21h8M12 17v4"></path>',
            'globe'    => '<circle cx="12" cy="12" r="10"></circle><path d="M12 2a14.5 14.5 0 0 0 0 20 14.5 14.5 0 0 0 0-20"></path><path d="M2 12h20"></path>',
            'arrows'   => '<path d="M17 3l4 4-4 4"></path><path d="M3 7h18"></path><path d="M7 21l-4-4 4-4"></path><path d="M21 17H3"></path>',
            'filter'   => '<path d="M22 3H2l8 9.46V19l4 2v-8.54Z"></path>',
            'bulb'     => '<path d="M9 18h6M10 22h4"></path><path d="M15.1 14c.2-1 .7-1.7 1.5-2.5A6 6 0 0 0 18 8 6 6 0 0 0 6 8c0 1 .2 2.2 1.5 3.5.7.7 1.3 1.5 1.5 2.5"></path>',
            'activity' => '<path d="M22 12h-2.48a2 2 0 0 0-1.93 1.46l-2.35 8.36a.25.25 0 0 1-.48 0L9.24 2.18a.25.25 0 0 0-.48 0l-2.35 8.36A2 2 0 0 1 4.49 12H2"></path>',
            'branch'   => '<circle cx="6" cy="6" r="2.5"></circle><circle cx="6" cy="18" r="2.5"></circle><circle cx="18" cy="9" r="2.5"></circle><path d="M6 8.5v7M18 11.5c0 3-3 3.5-9 5"></path>',
            'wrench'   => '<path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94Z"></path>',
            'lock'     => '<rect width="18" height="11" x="3" y="11" rx="2"></rect><path d="M7 11V7a5 5 0 0 1 10 0v4"></path>',
            // Sidebar and top bar icons, geometry 1:1 from the design (screens/*.html).
            'nav-overview'    => '<path d="M4 4h6v6H4zM14 4h6v6h-6zM4 14h6v6H4zM14 14h6v6h-6z"></path>',
            'nav-screens'     => '<path d="M3 4h18v13H3zM8 21h8M12 17v4"></path>',
            'nav-frontend'    => '<path d="M12 3a9 9 0 1 0 0 18a9 9 0 1 0 0-18zM3 12h18M12 3c2.8 2.6 4 5.6 4 9s-1.2 6.4-4 9M12 3c-2.8 2.6-4 5.6-4 9s1.2 6.4 4 9"></path>',
            'nav-requests'    => '<path d="M4 7h14M15 4l3 3-3 3M20 17H6M9 14l-3 3 3 3"></path>',
            'nav-conditions'  => '<path d="M4 6h9M17 6h3M4 12h3M11 12h9M4 18h11M19 18h1M15 4v4M9 10v4M17 16v4"></path>',
            'nav-assets'      => '<path d="M8 4H6a2 2 0 0 0-2 2v4l-2 2 2 2v4a2 2 0 0 0 2 2h2M16 4h2a2 2 0 0 1 2 2v4l2 2-2 2v4a2 2 0 0 1-2 2h-2"></path>',
            'nav-suggestions' => '<path d="M9 18h6M10 21h4M12 3a6 6 0 0 0-3.6 10.8c.7.5 1.1 1.3 1.1 2.2h5c0-.9.4-1.7 1.1-2.2A6 6 0 0 0 12 3z"></path>',
            'nav-performance' => '<path d="M3 12h4l3-8 4 16 3-8h4"></path>',
            'nav-deps'        => '<path d="M6 3v12M18 3a3 3 0 1 0 0 6a3 3 0 1 0 0-6zM6 15a3 3 0 1 0 0 6a3 3 0 1 0 0-6zM18 9a9 9 0 0 1-9 9"></path>',
            'nav-updates'     => '<path d="M20 11A8 8 0 0 0 5.3 6.8M4 3v4h4M4 13a8 8 0 0 0 14.7 4.2M20 21v-4h-4"></path>',
            'nav-tools'       => '<path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"></path>',
            'nav-settings'    => '<path d="M12 9a3 3 0 1 0 0 6a3 3 0 1 0 0-6zM19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"></path>',
            'nav-search'      => '<path d="M11 4a7 7 0 1 0 0 14a7 7 0 1 0 0-14zM20 20l-4-4"></path>',
            'nav-moon'        => '<path d="M20 14.5A8 8 0 0 1 9.5 4a8 8 0 1 0 10.5 10.5z"></path>',
            // Top bar actions: own stroke width (and the 15 px plus of New condition) as in the design.
            'top-apply'       => '<path d="M5 12.5l4.5 4.5L19 7.5" stroke-width="2.2"></path>',
            'top-plus'        => '<path d="M12 5v14M5 12h14" stroke-width="2.2" transform="translate(.75 .75) scale(.9375)"></path>',
            'top-download'    => '<path d="M12 4v11M7 10l5 5 5-5M5 20h14"></path>',
            'top-shield'      => '<path d="M12 3l8 3v6c0 4.5-3.4 8.3-8 9-4.6-.7-8-4.5-8-9V6zM8.5 12l2.5 2.5 4.5-5"></path>',
            'top-help'        => '<path d="M12 3a9 9 0 1 0 0 18a9 9 0 1 0 0-18zM9.5 9.5a2.5 2.5 0 1 1 3.5 2.3c-.6.3-1 .9-1 1.6V14M12 17v.5"></path>',
        ];
    }

    /**
     * Print the hidden SVG sprite with all symbols (once per admin page).
     */
    public static function sprite(): void {
        echo '<svg class="altos-sr" aria-hidden="true" focusable="false">';
        foreach (self::symbols() as $name => $geometry) {
            // Geometry is a static trusted string defined above.
            echo '<symbol id="altos-i-' . esc_attr($name) . '" viewBox="0 0 24 24">' . $geometry . '</symbol>'; // phpcs:ignore WordPress.Security.EscapeOutput
        }
        echo '</svg>';
    }

    /**
     * Return markup for one icon from the sprite.
     *
     * With a non-empty aria-label the icon gets role img, otherwise aria-hidden.
     *
     * @param string                      $name  Icon name without the "altos-i-" prefix.
     * @param array<string,string>|string $attrs Attributes as name => value (escaped here), or a class string.
     * @return string
     */
    public static function icon(string $name, $attrs = []): string {
        if (is_string($attrs)) {
            $attrs = $attrs !== '' ? ['class' => $attrs] : [];
        }
        $attrs   = (array) $attrs;
        $out     = '';
        $labeled = false;
        foreach ($attrs as $key => $val) {
            $key = strtolower((string) preg_replace('/[^A-Za-z0-9_-]/', '', (string) $key));
            if ($key === '' || strpos($key, 'on') === 0 || in_array($key, ['aria-hidden', 'role', 'focusable'], true)) {
                continue;
            }
            if ($key === 'aria-label') {
                if ((string) $val === '') {
                    continue;
                }
                $labeled = true;
            }
            $out .= ' ' . $key . '="' . esc_attr((string) $val) . '"';
        }
        $out .= $labeled ? ' role="img"' : ' aria-hidden="true"';
        return '<svg' . $out . ' focusable="false"><use href="#altos-i-' . esc_attr($name) . '"></use></svg>';
    }
}
