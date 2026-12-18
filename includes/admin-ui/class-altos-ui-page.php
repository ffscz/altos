<?php
/**
 * Base class of one page (view or sections of a view) of the ALTOS admin app.
 *
 * A page lives in includes/admin-ui/pages/page-<id>.php (loaded automatically) and registers itself with
 * ALTOS_UI_Page::register(new My_Page()) or through the altos_ui_pages filter (id => instance or class name).
 * See includes/admin-ui/pages/README.md.
 *
 * @package ALTOS
 */

if (!defined('ABSPATH')) {
    exit;
}

abstract class ALTOS_UI_Page {

    /** @var array<string,ALTOS_UI_Page|string> Pages registered with register() */
    private static $registry = [];

    /**
     * Unique page id ([a-z0-9-]). Template templates/views/<id>.php, script assets/ui/view-<id>.js.
     */
    abstract public function id(): string;

    /**
     * Page heading. When the page owns the whole view it is the navigation label too.
     */
    abstract public function title(): string;

    /**
     * View of the app this page belongs to (admin.php?page=altos&view=<view>). Defaults to the page id.
     */
    public function view(): string {
        return $this->id();
    }

    /**
     * Sections of the view owned by this page: key => label, '' is the first section of the view.
     * Empty array: the page owns the whole view (every section no other page claims).
     *
     * @return array<string,string>
     */
    public function sections(): array {
        return [];
    }

    /**
     * Sidebar icon (ALTOS_UI_Icons name) for a new view; null keeps the icon of the built-in view.
     */
    public function icon(): ?string {
        return null;
    }

    /**
     * Sidebar group label for a new view; null keeps the group of the built-in view.
     */
    public function group(): ?string {
        return null;
    }

    /**
     * Actions of the page in the top bar, right of the theme switch and the Actions menu (see pages/README.md).
     * Each action is an array: label, variant (primary|secondary|danger|ghost), icon (ALTOS_UI_Icons name),
     * href (a link instead of a button), attrs (id, class, title, disabled, hidden, aria-*, data-*, target, rel).
     * ['type' => 'save'] places the unsaved changes counter, Discard and Save changes of the change bar there;
     * add 'always' => true to keep Save changes visible (disabled) while nothing changed, 'discard' => true the
     * same for Discard, 'buttons' => false when the page shows a change bar of its own (no counter, Discard or
     * Save changes in the top bar). Without a 'save' entry the change bar is placed last and shows only while
     * there are unsaved changes.
     * ['type' => 'menu', 'label', 'variant', 'icon', 'attrs', 'items'] is a menu button with its own popup; items
     * as in actions_menu(), plus 'description' for a second line.
     *
     * @return array<int,array<string,mixed>>
     */
    public function topbar_actions(string $section, array $data): array {
        return [];
    }

    /**
     * Whether the top bar shows the Actions menu on this page (the design leaves it out on some screens).
     */
    public function show_actions_menu(string $section, array $data): bool {
        return true;
    }

    /**
     * Extra items of the Actions menu in the top bar (after Export and import, Change log): label, href or attrs (a button),
     * icon. Same keys as topbar_actions().
     *
     * @return array<int,array<string,mixed>>
     */
    public function actions_menu(string $section, array $data): array {
        return [];
    }

    /**
     * Capability needed to see the page and to call its AJAX actions.
     */
    public function capability(): string {
        return 'manage_options';
    }

    /**
     * View model of the page. It is printed as JSON in a data attribute and is available to the page script
     * as window.altosUIPage.data. Put versions of saved options under 'versions' (option => ALTOS_UI_Store::version_of()).
     * Never put secrets here.
     */
    public function data(string $section = ''): array {
        return [];
    }

    /**
     * AJAX actions of the page: action name (must start with altos_) => callable.
     * The callable runs after the nonce (sapm_nonce) and capability checks and returns an array (sent as
     * success data) or a WP_Error (HTTP status from its data 'status', default 400).
     *
     * @return array<string,callable>
     */
    public function ajax_actions(): array {
        return [];
    }

    /**
     * Template file of the page.
     */
    public function template(): string {
        return dirname(__FILE__) . '/templates/views/' . $this->id() . '.php';
    }

    /**
     * Print the page content. The template gets $page, $data, $section and $mode.
     */
    public function render(string $section, array $data): void {
        $page = $this;
        $mode = class_exists('ALTOS_Admin_App') ? ALTOS_Admin_App::mode() : 'advanced';
        $file = $this->template();
        if (is_readable($file)) {
            include $file;
        }
    }

    /**
     * Scripts of the page: handle => file relative to the plugin dir. Default: assets/ui/view-<id>.js when it
     * exists (the .min file unless SCRIPT_DEBUG). Loaded in the footer after altos-ui.
     *
     * @return array<string,string>
     */
    public function scripts(): array {
        $file = 'assets/ui/view-' . $this->id() . '.js';
        return is_file(SAPM_PLUGIN_DIR . $file) ? ['altos-view-' . $this->id() => self::asset($file)] : [];
    }

    /**
     * Styles of the page: handle => file relative to the plugin dir. Default: assets/ui/view-<id>.css when it exists.
     *
     * @return array<string,string>
     */
    public function styles(): array {
        $file = 'assets/ui/view-' . $this->id() . '.css';
        return is_file(SAPM_PLUGIN_DIR . $file) ? ['altos-view-' . $this->id() => self::asset($file)] : [];
    }

    /**
     * The minified variant of an asset (file.min.ext) when it exists and SCRIPT_DEBUG is off.
     */
    public static function asset(string $file): string {
        if (defined('SCRIPT_DEBUG') && SCRIPT_DEBUG) {
            return $file;
        }
        $dot = strrpos($file, '.');
        if ($dot === false) {
            return $file;
        }
        $minified = substr($file, 0, $dot) . '.min' . substr($file, $dot);
        return is_file(SAPM_PLUGIN_DIR . $minified) ? $minified : $file;
    }

    /**
     * Register a page (instance or class name). A later registration of the same id replaces the earlier one.
     *
     * @param ALTOS_UI_Page|string $page Page instance or class name.
     */
    public static function register($page): void {
        $instance = self::instance($page);
        if ($instance !== null) {
            self::$registry[$instance->id()] = $instance;
            if (class_exists('ALTOS_Admin_App')) {
                ALTOS_Admin_App::forget_pages();
            }
        }
    }

    /**
     * Pages registered with register(), id => instance.
     *
     * @return array<string,ALTOS_UI_Page>
     */
    public static function registered(): array {
        return self::$registry;
    }

    /** Test helper: forget registered pages. */
    public static function reset(): void {
        self::$registry = [];
    }

    /**
     * Instance of a page from an instance or class name, null when it is not a valid page.
     *
     * @param mixed $page Page instance or class name.
     */
    public static function instance($page): ?ALTOS_UI_Page {
        if (is_string($page) && class_exists($page) && is_subclass_of($page, self::class)) {
            $page = new $page();
        }
        if (!$page instanceof self) {
            return null;
        }
        return preg_match('/^[a-z0-9][a-z0-9-]*$/', $page->id()) && preg_match('/^[a-z0-9][a-z0-9-]*$/', $page->view()) ? $page : null;
    }
}
