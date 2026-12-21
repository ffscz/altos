# Changelog

All notable changes to ALTOS will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## Release Badges
[![WordPress Plugin Version](https://img.shields.io/badge/WordPress-6.0%2B-blue.svg)](https://wordpress.org/)
[![PHP Version](https://img.shields.io/badge/PHP-7.4%2B-purple.svg)](https://www.php.net/)
[![License](https://img.shields.io/badge/License-GPLv2-green.svg)](https://www.gnu.org/licenses/gpl-2.0.html)
[![Status](https://img.shields.io/badge/Status-Stable-brightgreen.svg)](https://wordpress.org/plugins/altos/)

## [2.0.4] - 2026-12-22

### Changed
- `ALTOS_Presence` (option `altos_presence_since`): the time a plugin was last let through by the rules or activated. Suggestions count only samples taken since then, per plugin, instead of since the last change of any rule
- Requests that change plugins, settings or permalinks load every plugin: `options.php`, `admin.php?action=`, `?import=`, `plugin-install.php`, `options-permalink.php`, WP-CLI commands and WP-Cron runs with `wp_update_plugins`, `wp_update_themes`, `wp_version_check` or `wp_maybe_auto_update`

### Fixed
- WooCommerce protection (on by default) also covers the Store API: the `wc/store` routes except `products` load every plugin (`SAPM_Core::is_rest_wc_checkout_route()`), because the cart and checkout blocks calculate the cart and place the order there. On a shop `/batch/v1` does too, WooCommerce before 11.3.1 takes the same requests there. Before, the REST API rules applied: an order failed when they left out the payment plugin, and a plugin for fees, shipping or fraud checks was skipped without a message. With the protection off the rules apply as before
- `rewrite_rules` is never stored by a request with skipped plugins (it is stored empty, and an empty option loads every plugin), and `.htaccess` is not written by it: `altos_pending_rewrite_flush` makes the next admin page load every plugin and finish the flush, at most once an hour. The migration step 2.0.4 sets it on a site with rules, so addresses that 2.0.3 stored without the skipped plugins are repaired
- Loader: ALTOS deactivated on the site does not filter there, an activation by a filter of an MU plugin is checked again on `muplugins_loaded`, the result for the plugin list is not kept while `$pagenow` is unknown, and a plugin activated during the request stays in the list
- Defer: a plugin paused by the recovery mode is skipped, `wp_register_plugin_realpath()` and the translations path are set, and the plugin is in `active_plugins` after it loads
- `SAPM_URL_Map`: query variables and endpoints of WooCommerce come from `WC_Query`, taxonomies and filters of products from WooCommerce, pages with the cart, checkout or account shortcode, block, Elementor or Bricks element are listed, and types whose permalinks do not tell them apart (products, product categories, other post types, attachments without a parent) are looked up by their slug with one indexed query. An address with a public query variable of a plugin on the home page is the page of that plugin: `is_ambiguous()` is true and every plugin loads
- `SAPM_Frontend::is_wc_api_request()` knows downloads, checkout links, `wc-auth`, transient files, `/.well-known/ucp` and order reviews
- Asset rules run on `wp_enqueue_scripts`, `wp_print_styles`, `wp_print_scripts`, before the footer and on `wp_print_footer_scripts`. They only dequeue, so a script enqueued later still gets its dependency. The attribute goes to the `<script>` element with the ID of the handle only
- Multisite: request type exceptions, conditions, the cascade and the protected plugins of a site also apply to network-activated plugins
- `ALTOS_Transfer`: settings that are not stored are exported with their default, the asset rules, `sapm_admin_filtering_enabled` and `altos_ui_features` are in the file, and rules of a file are checked against the protected plugins of the same file
- Update Optimizer: a second save without a reload no longer answers with a conflict, WP-Cron refreshes the update transients older than two hours with the strategies `ttl` and `page_specific`, `api.wordpress.org/translations` is removed from `blocked_endpoints`, and an admin page with skipped plugins leaves the update check to WP-Cron, Plugins and Updates
- Profiler: open frames are closed at the end of an AJAX request that exits, and the profiler of a signed-in user without `manage_options` stops on `plugins_loaded`, on AJAX and REST requests too
- Uninstall removes `altos_presence_since` and `altos_pending_rewrite_flush` and forgets `sapm_plugin_rules` in the object cache

## [2.0.3] - 2026-12-21

### Security
- Page type of a frontend request: the early URL resolver now follows `WP::parse_request()` for query variables that WordPress drops or reads differently, and a request whose URI does not decide the page loads every plugin (`SAPM_URL_Map::is_ambiguous()`). REST requests are recognised by the same condition as `rest_api_loaded()`

### Changed
- Frontend requests other than GET and HEAD load every plugin: WordPress reads query variables from the POST body too, and WooCommerce handles checkout, login, registration and coupon forms on any address, so the rules of the page the form was sent to must not apply
- Test a URL says when every plugin loads at an address
- WooCommerce protection (on by default): cart, checkout, account and WooCommerce endpoint pages load every plugin (`SAPM_Frontend::WC_FULL_LOAD_CONTEXTS`), as the documentation says. Before, only WooCommerce and plugins recognised as its extensions were kept, so a Block or an allow list could hide a payment, shipping or other plugin the checkout needs. Shop and product pages keep WooCommerce and its extensions as before. Stored rules of these pages stay and apply when the protection is off

### Fixed
- WooCommerce pages in more languages: the URL map (rebuilt at the next admin or cron request) lists every page that shows the shop, cart, checkout or account, with the translations from Polylang and WPML and other pages with the same shortcode or block. The resolver skips a language prefix (`/en/`) that a language plugin removes later, `?lang=` and the language home pages of Polylang are the home page, not a taxonomy archive, and with NagataPress, Weglot or TranslatePress an address whose page only the language plugin knows loads every plugin (also with one domain per language, and while the languages of the site are not known). The map is used with Frontend fixes on; sites updated from 1.x have them off until they are turned on. Without a usable map the shop pages are recognised by `page_id` and `pagename` too. REST requests behind the language prefix of NagataPress are recognised
- Plugin management loads every plugin: REST route `wp/v2/plugins` (routes are matched without case, also for media uploads), the plugin AJAX actions of core (`update-plugin`, `delete-plugin` and others), the plugin file editor, background updates (`wp_maybe_auto_update`) and the loopback that checks an updated plugin for a fatal error (recognised by its stored key). A plugin blocked for the request type looked inactive to WordPress, so it could be deleted while active and an update of it skipped the check with the rollback
- Suggestions for admin screens: screens where Block, Defer or a blocked parent plugin keeps a plugin off, and screens not sampled since the plugin is active, no longer count as screens where the plugin is not needed. Every Block raised the confidence on the other screens before. The reason and the tips in Simple mode say what was measured
- `ALTOS_UI_Store`: the value and the lock are read from the database after the lock is taken, not from the options cache of the request, and the lock is one `INSERT IGNORE`. Two saves of one option at the same moment could both pass the version check, and the later one overwrote the first without a message. The batch save of the frontend panel and the two Undo branches that write through `ALTOS_Change_Log::undo()` take the same lock

## [2.0.2] - 2026-12-03

### Fixed
- Admin menu snapshot: menu pages were assigned to a plugin only by name patterns (plugin folder or name in the page slug, plugin name in a top-level title). A page with an unrelated slug, typical for WooCommerce add-ons under the WooCommerce menu, was never captured, so its link disappeared on every screen where the plugin was blocked, and a rebuild did not help. Pages are now also assigned by the plugin that owns the page callback (`get_plugin_page_hookname()`), with only the plugin's own items for a foreign parent; the page callback at priority 10 decides, pages without a title (hidden welcome and setup pages) are skipped, and a plugin folder that is a symlink or junction is resolved through `$wp_plugin_paths`. These snapshots are kept in `__owned` (never `__primary`), so Suggestions and the own-screen check count the add-on's own items as its own screens and never the foreign parent. Snapshot format 2 (`__meta.format`), an older snapshot is captured again on the next ALTOS page load.
- Frontend Performance sampling: the switch only fed the old sampling table (request totals, visitors only) that no page shows, while Performance, Frontend read the views of signed-in administrators (1 in 20, usually with every plugin loaded by the admin bypass). With the switch on, about 1 in 20 GET page views of visitors without a login cookie are now measured (file load per plugin and the whole request; the hook profiler stays off for visitors, filter `altos_profiler_enabled`, because it wraps plugin callbacks and a page cache could keep such a page) and added to the daily totals (`altos_perf_daily` only: no request log, no transient, no option written from anonymous traffic). WooCommerce API calls, previews and endpoints that load every plugin (wp-login.php, xmlrpc.php, wp-comments-post.php) are left out, and administrator views are no longer mixed in. Changing the switch (also on the first save of the Frontend settings and when the settings are deleted by an undo or a backup restore) clears the stored frontend samples, so one source never mixes with the other. Migration step 2.0.2 does the same once on update when the switch is already on (the samples of 2.0.1 are the administrator's own views). The old frontend sampler (`SAPM_Frontend::store_frontend_sample()`, filter `sapm_frontend_sampling_rate`) is removed; the rate follows `altos_perf_sample_rate`. The Frontend tab of Performance can be opened without samples and explains the source.

## [2.0.1] - 2026-11-28

### Fixed
- Suggestions: "If you apply all" showed the savings of every open block summed over screens and request types (on a test site 9.6 s against an average admin load of 4.9 s). It now shows the average saving per sampled admin request: the saving of each open screen block weighted by the sampled requests of its screen. AJAX, REST API, WP-Cron and WP-CLI blocks are shown below it as a saving per request of their type.

## [2.0.0] - 2026-11-28

### Added
- New administration under a top-level **ALTOS** menu (Settings > ALTOS stays as a link): sidebar with Overview, Admin screens, Frontend, Request types, Conditions, Assets, Suggestions, Performance, Dependencies, Update Optimizer, Tools and Settings. Old `sapm_tab` addresses redirect to the matching page. Light, dark and automatic color scheme per user.
- Simple and Advanced mode per user (`altos_ui_mode`). Simple has a five item menu, On and Off switches, times in seconds and the Speed up the admin switch (`sapm_admin_filtering`). Sites with stored rules start in Advanced, sites without in Simple.
- Top bar with page actions, an Actions menu, a count of unsaved changes with Discard and Save changes, and sidebar search on `/`.
- Quick panel on admin screens, new frontend panel (Preview as Visitor) and a toolbar menu with the numbers of the current request.
- Change log with Undo (`{prefix}altos_change_log`, 90 days). Every change of a rule option is recorded, including WP-CLI, import and suggestions.
- Export and Import of rules as a versioned JSON file with a preview, `wp altos rules export`, `import` and `clear-cache`, and Export for production on Suggestions. The file contains no secret keys or accounts.
- Assets: dequeue, defer and async rules per page type with an audit (at most once per page type per 10 minutes, signed-out visits only) and protected handles (jQuery, core, WooCommerce assets).
- Admin safe mode (15 minutes), one-time emergency link, signed preview token for unsaved rules, and the Frontend preview.
- Frontend: early URL resolver (`SAPM_URL_Map`) and Test a URL, a Default column, and an Enable on a page type that wins over a Default Block (with Frontend fixes on).
- Performance page from a daily aggregate (`{prefix}altos_perf_daily`) with p95, queries, memory, trend, and before and after a rule change.
- Dependencies page: Run safety check, protected plugins (`sapm_protected_plugins`, ALTOS and ZiziCache on a new install; an update from 1.x stores only ALTOS, so existing rules keep working), menu snapshot age and Rebuild.
- Conditions: Then, Where and When builder, pause switch (`paused_at`), match counter over 7 days.
- Request types: exceptions by AJAX action and REST namespace.
- Suggestions: dismissed tab (`altos_dismissed_suggestions`), Why panel, Preview with this rule.
- Update Optimizer: update data age, known third-party updaters list (`altos_known_plugin_updaters`).
- Copy rules to another screen, group or Global.
- Admin fixes and Frontend fixes switches for the logic corrections that change behavior.
- Multisite: Network Admin > ALTOS (`manage_network_plugins`) with a sites overview, the network MU loader and network rules for admin screens (`altos_network_rules`). A site rule wins over a network rule, a locked rule (`altos_network_enforced`) applies on every site and site saves of it are refused. Network export, import and change log with Undo.
- Suggestions: Apply to whole group for High and Medium confidence, with the list of screens before saving.
- Hook profiler in sampled admin requests: time of each plugin's hook callbacks next to its load time.
- Performance table schema 3: indexes `idx_plugin (request_type, plugin_file, day)` and `idx_day (day)`, and a request log `{prefix}altos_perf_req` for the chart by screen. Rows of the unreleased schemas 1 and 2 are emptied.

### Changed
- Defer runs the `plugins_loaded` callbacks a deferred plugin missed, and the late load is measured in sampled requests.
- Suggestions: High needs 20 sampled requests and Medium 5. Content type plugins and builder add-ons are at most Low.
- Administrator samples are taken one in 20 (`altos_perf_sample_rate`, every request in Automatic mode until a screen has 20 samples) and only for verified administrators.
- Samples of one request are stored in one upsert; the running average scales exactly at the 100 sample cap.
- The Overview chart by screen keeps each screen apart, and the measurement texts say what is measured and how often.
- Defer counts as Block while the admin fixes are off, in the rules, the summary and Simple mode, with a note on Admin screens.
- The asset audit runs only for a day after the Assets page was opened, so visits write nothing the rest of the time.
- The URL map checks its fingerprint only on the pages list, import and ALTOS screens. The dependency map is cached for 24 hours.
- AJAX requests of other plugins no longer load the ALTOS interface files.
- Saves from the interface go through `ALTOS_UI_Store` (version lock, validation with the legacy sanitizers, change log). Secret keys and internal options are refused.
- Update Optimizer: Cron only is the recommended strategy.
- The MU loader file is rewritten once after a plugin update (consent granted, own loader only, one request at a time, `sapm_mu_loader_checked`).
- Whether a request is sampled is decided at the MU loader from autoloaded options only (no query); only GET page views outside ALTOS screens are sampled, and a sample is stored only for a verified administrator.
- Asset rules: a rule of the page type wins over the default rule of the same file; within one level Dequeue wins over Defer and Defer over Async. The Assets page shows the default rules on every page type.
- Frontend whitelist keeps the parent plugins of allowed add-ons, except a parent blocked on purpose. The frontend panel shows what a signed-out visitor gets (conditions included) and keeps the Visitor and You views apart with a note.
- Saving frontend, asset or frontend settings rules purges the page cache (ZiziCache, WP Rocket, W3 Total Cache, WP Super Cache, SiteGround, LiteSpeed, WP Fastest Cache, Cache Enabler; filter `altos_purge_page_cache`).
- Frontend panel: estimated savings for visitors, a note with the savings before and after a save, the panel opens again after Save and reload, numbers with the site locale, and no line breaks inside links or between a number and its unit.
- Form, e-mail and newsletter plugins are never suggested for blocking, on any request type.
- `WC requires at least` no longer makes general plugins with an optional shop integration (Yoast SEO, MailPoet, Jetpack, Rank Math and others, filter `altos_wc_optional_integrations`) depend on WooCommerce, so blocking WooCommerce does not take them along. Other plugins with the header stay WooCommerce extensions.
- WooCommerce extensions are recognized also by `woo-*` and `*-woocommerce` folders, the same test in the frontend, the panel and the safety check.
- Defer suggestions on admin screens promise no time saved (the plugin still loads in the same request) and do not count in the savings.
- Switching a request type to Blacklist asks first and names the plugins of the block list that take effect.
- Undo of an older change on the Change log page reverts only the keys that change made: later changes of other screens or plugins stay, plugin lists count as sets, and when a key it changed was changed again the undo is refused instead of overwriting it.
- The change log keeps recording after an update before its table upgrade runs on an admin page (WP-CLI, REST, cron and sub-sites).
- The Overview KPI of loaded plugins is a whole number, and Reset all on Admin screens is disabled when there is nothing to reset.
- Import, Export and Site Health share the Tools rule; the quick panel says so (Screens: Tools).
- Less load from ALTOS itself: the options read on most requests are read with one query (`wp_prime_option_caches()`); the quick panel no longer loads every ALTOS page on each wp-admin screen (22 ALTOS files instead of 42 on the dashboard); the rule sanitizers and the Update Optimizer load only where they are used; the MU loader consent is autoloaded.
- Sampling table: the unused indexes `idx_request_type`, `idx_trigger_name` and `idx_plugin_file` are dropped on update. Change log: indexes `source_undo` and `user_id` for the Undo lookup and the user filter.

### Fixed
- `wc-ajax`, `wc-api` and `add-to-cart` requests load every plugin (cart fragments, payment callbacks).
- Editor and preview parameters skip the frontend rules only for signed-in users.
- REST exceptions match the route as well as the namespace, with `*` wildcards. AJAX exceptions ignore letter case.
- The daily cleanup and change log cron events are scheduled again when missing.
- The frontend context of a request is resolved once, and WooCommerce page slugs are read once per request.
- Add to cart sent as a POST form field loads every plugin too. A custom `LOGGED_IN_COOKIE` counts as signed in for editor previews.
- Tools > Delete measurements also empties the performance tables and starts Automatic mode over. The URL map checks for changed pages in WP-Cron again.
- Admin safe mode skips the frontend rules too for the administrator who turned it on.
- The safety check warns when the REST allow list leaves out the routes of an active plugin (form submissions, consent, measurement) and when WP-Cron skips a form or mail plugin (form e-mails and mail queues would be lost).
- A comment submission (`wp-comments-post.php`, also with a path after it) loads every plugin, so antispam and notification plugins blocked on posts still run.
- The REST allow list check no longer warns about protected plugins (they always load).
- The retention of samples uses the same time base as the samples (site time).
- Frontend Off says that asset rules still apply. Untranslated and grammatically wrong Czech, German, French and Spanish texts of the frontend panel.
- ALTOS assets carry the file time in their version, so the browser never keeps an old copy after an update.

### Removed
- The old Settings page with three tabs, the admin drawer, the old frontend panel and their CSS and JavaScript.

### Security
- Safe-mode cookie bound to the login session, emergency link consumed only after the user is validated, links revoked when the password, role or account changes.
- Preview tokens are one-time and expire after 5 minutes. ALTOS screens are refused as preview targets.
- The interface and panels load only for users with `manage_options`.
- Uninstall removes the new options, locks, transients, tables, user meta and cron events.

## [1.4.6] - 2026-11-24

### Security
- `prevent_auto_deactivation()` and `prevent_auto_network_deactivation()` no longer skip explicit plugin management actions. `activate_plugin()` (also via `wp_ajax_activate_plugin`) and the upgrader write back the filtered `active_plugins`, which deactivated every plugin ALTOS hid on that request. Hidden plugins are now restored unless the request names them (new `get_explicit_plugin_targets()`: `plugin`, `checked[]`, `plugins`).
- `store_perf_snapshot()` keeps admin samples only for a verified `manage_options` user: admin requests run `plugins_loaded` before `auth_redirect()`, so an anonymous hit on `/wp-admin/admin.php?page=...` wrote samples.
- `is_rest_request()` detects REST only from the request path (home path plus REST prefix, also after `index.php/`) or a non-empty `rest_route` query argument, no longer from `/wp-json/` anywhere in the URI.
- `store_request_type_perf_sample()` stores AJAX and REST samples only for a verified administrator (`is_verified_admin_request()`). `is_rest_request()` accepts `rest_route` (GET or POST) and the REST path only outside wp-admin on the front `index.php`; the new `is_rest_path()` matches like core: path before `?`, repeated slashes collapsed, home path stripped case-insensitively, optional `index.php/`, then the REST prefix.

### Fixed
- New `is_load_all_endpoint()`: `update.php`, `update-core.php`, `admin-post.php`, `async-upload.php`, `wp-login.php`, `xmlrpc.php`, `wp-signup.php` and `wp-activate.php` load every plugin. `get_pagenow_early()` falls back to `PHP_SELF` when `pagenow` is not set yet (network plugins on multisite).
- `is_load_all_endpoint()` also covers POST, PUT and PATCH to `wp/v2/media` (with `/sideload` and `/finalize`): WordPress 7.2 uploads from the Media Library through REST instead of `async-upload.php`. Reading the media list keeps the REST rules.
- The Update Optimizer page calls `ReflectionMethod::setAccessible()` only before PHP 8.1 (deprecated since PHP 8.5).
- The app screens no longer add the `folded` body class: the WordPress menu keeps the state the user chose.
- Layout of narrow cards: the Admin screens rule table puts Rule and Source on a second line under 860 px (container query), the Frontend matrix headers wrap instead of an ellipsis, change log filters on one grid row and Diff / Undo never stacked, the Tools change log card stacks when and who under the change, protected plugin badges wrap under the text, the Assets page type select fits a phone.
- `altos-ui.js` wraps each sentence of a longer paragraph in an inline block, so a sentence that does not fit starts on the next line. For `cs`, `sk` and `pl` a `gettext_altos` filter joins one-letter prepositions and conjunctions to the next word with a no-break space.
- `altosUI.fmt()` fills numbered placeholders (`%1$s`) and every value, not only the first `%s`. Two `_n()` calls with `??` in their arguments were skipped by `wp i18n make-pot`; their count is a variable now and both strings are translated. Short dates use the translatable formats `j M` and `j M Y` (context `short date format`). The condition form button reads "Add condition".
- Frontend plugin costs skip the 0 ms rows stored for blocked plugins: they showed "0.0 ms" and hid every loaded plugin as one without a measured time.
- `SAPM_Dependencies`: on multisite a site rebuilds its map when the network-wide change marker is newer (the change happened on another site); build and change times use microseconds, so a rebuild in the same second is not outdated again; `Elementor requires at least` adds Elementor; Novamira Pro depends on Novamira.
- `SAPM_Dependencies` stores the change marker seen before a build (`dirty_seen`) and treats the map as outdated only when the marker is higher, so server clocks do not matter; `upgrader_process_complete` marks the map outdated only for `type` plugin.
- No middle dot separator in any text: commas between facts, colons for a label and its value, brackets for the request type chip tags; the Performance footer has no separator element. `tests/unit-typography.php` fails on a middle dot, em dash or bullet in the plugin files and translations. The Overview KPI charts use `margin-top: auto`.
- `keepSentences()` splits without a lookbehind (Safari before 16.4 could not parse `altos-ui.js`), only before a capital letter and never after a common abbreviation. The no-break space filter skips HTML tags and also joins a word before a placeholder or a tag; search treats a no-break space as a space.
- `SAPM_Core::get_current_screen_early()` read only `$_GET['post']` / `$_GET['post_type']` on `post.php`. Saving the edit form POSTs to `post.php` without a query string (`post_ID` and `post_type` in the body), so every save resolved to the `post` screen and used the `post_edit` rules: with WooCommerce disabled there, saving a product or an order (HPOS off) loaded without WooCommerce and ended in `wp_die` / error 500. The post ID now falls back to `$_POST['post_ID']` and the post type to `$_POST['post_type']`; an ID with no stored post falls through to the post type.
- `altos.php` requires each class only when it is not declared yet, so a plugin folder reached through a symbolic link or junction no longer redeclares classes the MU loader loaded through another path.

## [1.4.4] - 2026-11-23

### Changed
- A `defer` screen rule is ignored for plugins others depend on: deferred plugins are included on `plugins_loaded` priority 999, after the plugins that extend them and after their own earlier `plugins_loaded` callbacks. New `SAPM_Dependencies::is_defer_unsafe()` (protected parents incl. the `sapm_protected_parent_plugins` filter, which has to be hooked from an mu-plugin to affect plugin loading, or a parent in the dependency map) and `SAPM_Core::can_defer()` (falls back to a fixed parent list); `filter_plugins()` and `filter_plugins_multisite()` load such plugins normally despite a stored `defer` rule.
- Defer suggestions (`SAPM_Database`, strategy 2) and applying suggestions skip such plugins, `sapm_save_rules` drops a `defer` rule for them, and `sapm_drawer_toggle_rule` refuses it with a translated message (`code: defer_unsafe`) that the admin bar drawer shows.

### Fixed
- The rules copy in the persistent object cache (`sapm_plugin_rules`, group `sapm`, 5 min) was dropped only by `set_rules()`, so rules written by WP-CLI, imports or other plugins applied late. `add_option_`, `update_option_` and `delete_option_sapm_plugin_rules` now call `SAPM_Core::flush_rules_cache()`.

## [1.4.3] - 2026-11-23

### Fixed
- Request-type rules (`sapm_request_type_rules`, AJAX / REST / Cron / CLI) in whitelist or blacklist mode did not protect ALTOS itself (self-protection existed only in `filter_plugins()` for admin screens), so a whitelist without `altos/altos.php` unloaded ALTOS on admin-ajax and its settings could not be saved. New `SAPM_Core::resolve_request_type_dropped()` is used by `filter_non_admin_plugins()` and `filter_plugins_multisite()`; ALTOS is never dropped and is hidden from the request-type plugin lists in the UI.
- Whitelist mode now keeps the active parents of allowed plugins, transitively, from the union of site and network-activated plugins (`get_request_type_whitelist_keep()`, memoised per request). Before, an allowed WooCommerce extension (e.g. one extending `WC_Product`) loaded without WooCommerce and every admin-ajax / REST request ended in a fatal error. Blacklist mode deliberately drops only the listed plugins (the dependency map is partly heuristic).
- `SAPM_Dependencies::detect_plugin_dependencies()` reads `WC requires at least` / `WC tested up to` with `get_file_data()` when `get_plugins()` lacks them (WooCommerce adds these headers via `extra_plugin_headers` only after it loads, the map is built in the MU phase) and no longer lists a plugin as its own dependency. `MAP_SCHEMA` is part of the cache fingerprint so cached maps are rebuilt.

### Added
- Request-type settings: note that ALTOS always loads and that a whitelisted plugin also loads the plugin it extends (all bundled languages).

## [1.4.2] - 2026-10-12

### Fixed
- Asset Audit on the frontend: a style or script registered without a source URL (inline-only handle) caused a fatal error in `detect_asset_plugin()` (null instead of string). Such assets are now listed as inline.
- Hook callbacks receiving values from other plugins (`script_loader_tag`, `query`, `admin_enqueue_scripts`) no longer stop the request on a non-string value or fewer arguments; the value is passed through unchanged.

### Improved
- German translation: consistent informal address, clearer terms (Freigabeliste, Sperrliste, Farbschema) and numbered placeholders.

## [1.4.1] - 2026-09-16

### Fixed
- `prevent_auto_deactivation()` compared the new value with `$old_value`, which `update_option()` obtains via `get_option()` and which is therefore already filtered by ALTOS. A plugin activated/deactivated during a filtered request could drop the hidden plugins for good. The guard now compares against the raw stored list (`get_active_plugins_raw()`); `prevent_auto_network_deactivation()` does the same for `active_sitewide_plugins`.
- Multisite: `filter_plugins_multisite()` delegates frontend requests to `SAPM_Frontend`, so frontend rules also apply to network-activated plugins.
- MU-loader consent form: redirect uses the raw referer (validated with `wp_validate_redirect()`), so the admin lands back on the page where the notice was clicked instead of `plugins.php`.

### Changed
- `SAPM_Dependencies` caches the dependency map in the `sapm_dependency_map` option (12 h, fingerprint = active plugin list + plugins dir mtime) and drops it on `activated_plugin`, `deactivated_plugin`, `deleted_plugin` and `upgrader_process_complete`. Filtered requests no longer call `get_plugins()` on every request.

### Added
- **Conditional Rules** (Settings → ALTOS → Administration): per plugin choose where the rule applies (admin / frontend / both), the device (any / mobile / desktop via `wp_is_mobile()`) and the audience: everyone, visitors only, all logged-in users, a WordPress role, or one specific administrator (roles from `wp_roles()`, administrators from `get_users()`; the current user is resolved from the login cookie via `WP_User::get_data_by()`, unverified, cached per request). The Save button is disabled while the table is empty (unless a previously saved set is being cleared). Stored in the autoloaded `sapm_conditional_rules` option, evaluated in `SAPM_Core::get_conditionally_disabled()` at plugin-load time for `active_plugins` and `active_sitewide_plugins`. Exempt: Plugins screen, ALTOS settings page, WooCommerce on WC-critical contexts, safe mode. Hidden plugins are reported to the admin bar, drawer and frontend bar (reason `condition:device`, `condition:user`, ...). New AJAX action `sapm_save_conditional_rules` (nonce + `manage_options`), sanitised by `SAPM_Core::sanitize_conditional_rules()`.
- `sapm_admin_filtered_plugins` filter (final plugin list per admin screen) and `SAPM_Core::get_logged_in_user_hint()` (unverified user name from the login cookie, usable at MU-loader time).
- `sapm_frontend_filtered_plugins` now runs in passthrough mode too, and plugins removed by callbacks are tracked for the drawer and the guard.
- FAQ entry on per-device / per-user rules (UI) with a pointer to the filters for developers.
- Bundled `.mo` is loaded after the WordPress.org language pack (`load_textdomain()` merges files; the pack keeps precedence for shared strings, the bundled file fills the gaps).
- Settings page UI consistency: all buttons 34px / `0 18px` / 12px / 8px radius with the icon+label centred as a group (`.sapm-wrap .button`), all selects, text inputs and textareas share one style, the `.sapm-rt-plugin-check` pill is used for every checkbox (conditional rules table, AJAX/REST detection option), coloured side/top accent bars removed from `.sapm-notice`, `.sapm-rt-warning-box`, `.sapm-cr-intro-box`, `.sapm-updater-section` and the current-screen card. `.button .dashicons` get `color: inherit !important` (Elementor's `[class*="branch-7"].wp-core-ui .button .dashicons` rule recoloured them to the admin theme colour, invisible on primary buttons). Fixed a PHP comment printed into the Update Optimizer tab and debug output emitted as visible text instead of an HTML comment.

## [1.4.0] - 2026-09-15

### Security
- **Update Optimizer** no longer answers skipped update checks with a fake "no updates" 200 response, which WordPress persisted and which could hide available (security) updates. Skipped requests now receive an empty 503 response, so core and third-party updaters keep the data they already have. Cron / WP-CLI requests are never throttled, core's "Check again" always reaches the API, and the TTL throttle uses its own `sapm_last_update_check` timestamp.
- Only third-party updater endpoints selected in the settings are blocked (the known-endpoint list was blocked unconditionally before); the whitelist is honoured for third-party updaters too.
- Frontend safe-mode cookie is signed (HMAC) and expires; arbitrary cookies no longer disable frontend filtering.
- Request-type sampling only stores AJAX actions / REST namespaces that exist on the site; frontend perf snapshots are kept only for verified administrators.

### Fixed
- Frontend plugin rules never applied to the real plugin-load pass (`SAPM_Frontend` was not loaded at MU-loader time). `SAPM_Core::filter_non_admin_plugins()` now includes the class on demand. Logged-in administrators keep the full site while admin bypass is on.
- Early (URL-based) context detection understands WordPress query variables (plain permalinks: search, `p`, `page_id`, archives, feeds) and, thanks to option-based lookups, WooCommerce cart / checkout / account / shop pages and product / category / tag permalinks before WooCommerce is loaded. The "WooCommerce protection" setting is now honoured.
- Plugins hidden by frontend rules are recorded as hidden, so the `active_plugins` guard also protects frontend requests. The guard re-adds only plugins ALTOS hid in the current request and recognises the `activate-plugin` / `deactivate-plugin` AJAX actions.
- Frontend side panel received no data (`wp_add_inline_script()` after the footer scripts were printed); data is now printed with `wp_print_inline_script_tag()`.
- PHP 7.4 compatibility (`match()` removed), PHP 8.4 implicit-nullable deprecations, `preg_match()` on a null path.
- Frontend context labels are translated on `init`, removing the WP 6.7+ "translation loading triggered too early" notice.
- Sampling table schema is dbDelta-compatible (no `IF NOT EXISTS`, two spaces after `PRIMARY KEY`).
- MU-loader install is atomic (temp file + rename), verified, consent only recorded on success, failure shown in the admin notice.
- Uninstall removes all frontend options, safe-mode key, admin theme, consent state, per-object overrides (post/term meta), legacy options and the `sapm_immediate_update_check` event; multisite loops use `restore_current_blog()`.

### Changed
- Toolbar: "⚡ALTOS" opens the settings page; the side panel opens from the "Quick Plugin Management" submenu item (admin and frontend).
- Brand name "ALTOS" is no longer translatable (the Czech pack showed "VÝŠKY"); frontend toolbar / panel dropped the legacy "SAPM" name.
- `load_plugin_textdomain()` registered on `init` for WordPress < 6.7; the MU-loader consent notice strings are included in the bundled translations; network activation creates the sampling table per site; `update_option()` autoload uses `false`.
- Tested up to WordPress 7.1 / PHP 8.3.

## [1.3.9] - 2026-06-10

### Changed
- Tested up to WordPress 7.0.

## [1.3.8] - 2026-05-18

### Added
- **Explicit MU-loader install consent flow.** After activation, an admin notice asks whether to install the small loader file into `wp-content/mu-plugins/`. Without consent the plugin runs in limited mode; with consent the file is created and removed automatically on deactivation. Replaces the previous silent self-healing behaviour, addressing the WordPress.org reviewer concern about writing to `wp-content/mu-plugins/` without explicit user permission.
- **`assets/admin-handlers.js`** - new external script file containing the settings-page UI event handlers (formerly two inline `<script>` blocks in `class-sapm-admin.php`). Enqueued via `wp_enqueue_script()` with `sapm-admin` as a dependency.
- **`SAPM_Admin::sanitize_rules_array()`** - recursive sanitiser applied to every array decoded from a POST'ed JSON body, before persistence.

### Changed
- **Frontend bar JSON payload** now flows through `wp_add_inline_script( 'sapm-frontend-bar', …, 'before' )` instead of an inline `<script>` tag in HTML output.
- **All super-global reads** (`$_GET`, `$_POST`, `$_SERVER`, `$_REQUEST`) now use `wp_unslash()` followed by an explicit `sanitize_*` helper. `$_SERVER['REQUEST_TIME_FLOAT']` is cast through `(float)` before arithmetic. `$_SERVER['REQUEST_URI']` wrapped with `sanitize_text_field( wp_unslash( … ) )`.
- **`stripslashes()`** replaced with `wp_unslash()` on JSON inputs.
- **`Plugin URI`** header changed to `https://wordpress.org/plugins/altos/` (was a 404 URL).
- **MU-loader template** now resolves the plugins root through `WP_PLUGIN_DIR` with a `WP_CONTENT_DIR/plugins` fall-back and a guard that returns silently if neither is defined. Per-line comments justify the use of these WordPress-defined constants at MU-loader load stage where `__FILE__`-relative helpers are not applicable.

### Removed
- `sapm_maybe_refresh_mu_loader()` and its `admin_init` hook. Self-healing of the MU-loader file would violate the reviewer's "no writes without consent" requirement.

### Breaking Changes
- Sites upgrading from 1.3.7 keep working: the existing MU-loader file is detected on activation and consent is auto-granted. New installations require one click on the post-activation admin notice to enable per-screen filtering.

## [1.3.7] - 2026-05-15

### Added
- **Internationalisation**: ships with full Czech (`cs_CZ`), Slovak (`sk_SK`), Polish (`pl_PL`), German (`de_DE`), French (`fr_FR`), and Spanish (`es_ES`) translations.
- `/languages/` directory with `.pot`, `.po`, and `.mo` files (323 strings × 6 locales).
- `Domain Path: /languages` header on the main plugin file.
- `.wordpress-org/` directory with placeholder banner / icon assets for the WordPress.org plugin directory page (uploaded separately to SVN `/assets/`).
- `tools/generate-translations.php` + `tools/translations-data.php` to regenerate translations from the `.pot` template (CLI-only, excluded from distribution via `.distignore`).
- `.distignore` to exclude development files (`tools/`, `.git*`, `CHANGELOG.md`, `README.md`, `*.zip`, `*.sha256`) from WordPress.org builds.

### Changed
- **Renamed to "ALTOS"** with slug `altos` (previously "Smart Admin Plugin Manager"). Text domain follows the new slug. Internal identifiers (`SAPM_*` constants, `sapm_*` functions, `sapm_*` option keys, `{prefix}sapm_sampling_data` table) are intentionally preserved to keep existing installations' data intact.
- **GitHub-hosted updater removed** - WordPress.org now handles all updates from the directory. Removed `class-sapm-github-updater.php`, `.sha256` signature, and bundled `.zip` from the plugin tree.
- **Update Optimizer refactored**: the previous `pre_set_site_transient_update_plugins` filter approach was replaced with HTTP-level throttling only (`pre_http_request`). This avoids being flagged as a third-party updater while preserving the feature.
- `readme.txt` rewritten for WordPress.org submission: 5 tags max, `Tested up to: 6.9`, GPLv2+ license URI, External Services disclosure, Privacy section.
- All output that previously used `_e()` now uses `esc_html_e()` for proper output escaping (~121 sites).
- All admin `__()` calls with placeholders carry `/* translators: */` comments and ordered placeholders (`%1$s`, `%2$s`).
- Heredoc HTML output in the admin drawer converted to inline `<?php esc_html_e() ?>` for cleaner escaping semantics.
- Debug methods (`show_dependencies_debug()`, `debug_output()`) now collect output lines and emit them through a single `esc_html()` call.

### Fixed
- Two stray non-English strings in admin AJAX handlers (`'Nastavení uloženo'`, `'Aplikováno %d pravidel'`, `'Auto data a pravidla byla resetována'`) replaced with translatable English source strings.
- Replaced `parse_url()` → `wp_parse_url()`, `unlink()` → `wp_delete_file()`, `date()` → `gmdate()`.
- `mt_rand()` in the MU-loader-time sampling decision is now annotated with `phpcs:ignore` and a justification (the call sites run before WordPress's pluggable functions are available, so `wp_rand()` cannot be used).
- Hardened input handling: every read of `$_GET` / `$_POST` / `$_SERVER` / `$_REQUEST` is wrapped in `wp_unslash()` + an appropriate `sanitize_*` helper.
- Direct-access guards (`if (!defined('ABSPATH')) exit;`) added to all PHP files in `tools/`.

### Removed
- `class-sapm-github-updater.php` (no third-party updater on WordPress.org-hosted plugins).
- Public references to GitHub release URLs from `readme.txt`.

### Breaking Changes
- Directory slug changed from `smart-admin-plugin-manager` to `altos`. Existing local installations will be deactivated; the user must reactivate the plugin once. All settings, rules, sampling data, and snapshot menus survive (database options keys unchanged).

## [1.3.6] - 2026-03-12

### Fixed
- **Plugin admin page rule leakage**: dynamic plugin admin screens are now stored under their exact raw screen IDs (for example `toplevel_page_zizi-cache`) instead of the generic `plugin_pages` bucket, so manual and auto rules from one plugin page no longer spill into all other plugin pages.
- **Legacy `plugin_pages` rule migration**: existing generic plugin-page rules are automatically migrated on load to preserve intended behavior while removing the over-broad scope that caused cross-plugin admin filtering.
- **REST whitelist smart detection**: in whitelist mode, namespace-based REST detection now correctly keeps plugin-specific REST APIs available when `_detect_by_namespace` is enabled, preventing admin UIs such as ZiziCache from losing their registered REST routes.

### Changed
- Dynamic plugin page rule persistence now preserves the intended hierarchy exactly: specific screen → group → global, without collapsing specific plugin pages into the shared plugin-pages definition.
- Release package metadata updated for version `1.3.6`.

### Breaking Changes
- None. Backward-compatible bugfix release.

## [1.3.5] - 2026-03-12

### Fixed
- **MU-plugin not created on activation**: `sapm_create_mu_loader()` path validation used `realpath()` which returns backslashes on Windows while `WP_CONTENT_DIR` uses forward slashes - `strpos()` comparison silently failed. Replaced with `wp_normalize_path()` for cross-platform compatibility.
- **Self-healing MU-loader**: `sapm_maybe_refresh_mu_loader()` (runs on `admin_init`) now recreates the MU-loader file if it is missing, preventing permanent loss after failed activation.
- **Early translation loading warning** (WP 6.7+): `_load_textdomain_just_in_time` triggered by `define_screens()` calling `__()` from `__construct()` at `plugins_loaded` time (before `init`). Screen definitions are now lazy-loaded on first access, deferring translation calls until they are actually needed.

### Changed
- MU-plugin directory resolution now respects `WPMU_PLUGIN_DIR` constant consistently across all helper functions.

### Breaking Changes
- None. Backward-compatible bugfix release.

## [1.3.4] - 2026-03-10

### Fixed

- Resolved Linux extraction edge case where uploaded release asset produced literal backslashes in extracted filenames and failed activation.

### Changed
- Removed tools/build-release.ps1 from plugin directory in repository to keep plugin tree clean.
- Added explicit installation guidance to use release asset altos.zip instead of GitHub auto-generated source archives.

### Breaking Changes
- None. Backward-compatible hotfix release.

## [1.3.3] - 2026-03-10

### Fixed
- GitHub release package compatibility on Linux hosts: release ZIP now uses normalized Unix-style archive paths (`/`) instead of Windows-style separators.
- Resolved activation failures caused by malformed extracted filenames containing literal backslashes (e.g., `altos\\...`).

### Changed
- Release packaging process updated to produce deterministic `altos.zip` and matching `altos.sha256` assets.

### Breaking Changes
- None. Backward-compatible hotfix release.

## [1.3.2] - 2026-02-23

### Changed
- Frontend filtering now normalizes unsupported mode values to a safe fallback (`passthrough`) instead of relying on implicit branch behavior.
- Frontend/admin rule input handling was tightened for safer plugin basename processing and more predictable persistence.

### Fixed
- Self-protection guard now uses the main plugin basename, preventing accidental self-filtering/self-deactivation during plugin list filtering.
- Frontend drawer reload action now works reliably after sanitized dynamic rendering.

### Security
- Hardened frontend/admin rule sanitization for mode and plugin basename inputs.
- Replaced fragile suppressed regex validation path with explicit safe regex validation helpers.

### Performance
- Frontend asset versioning switched from per-request timestamp busting to deterministic `version + filemtime` strategy.
- Optimized auto-rules generation by removing expensive per-plugin/per-type correlated trigger query.
- Reduced DB query attribution overhead by lowering trace depth and caching plugin directory resolution.

### Docs
- Updated release metadata and compatibility notes for version `1.3.2`.

### Breaking Changes
- None. Backward-compatible maintenance and hardening release.

## [1.3.1] - 2026-02-23

### Fixed
- **Updater release source mapping** (`includes/class-sapm-github-updater.php`)
  - Corrected default GitHub repository identifier to `ffscz/Smart-Admin-Plugin-Manager-for-WordPress`
  - Restores expected metadata discovery from `releases/latest` for default installations

### Security
- Retained strict update integrity gate with no relaxations:
  - SHA256 package verification
  - HTTPS-only trusted host allowlist
  - Exact package URL pinning during upgrade

### Breaking Changes
- None. Backward-compatible hotfix release.

## [1.3.0] - 2026-02-23

### Added
- **Secure GitHub Release updater** (`includes/class-sapm-github-updater.php`)
  - Native integration with WordPress update transient and plugin details API
  - Metadata fetch from GitHub Releases (`/releases/latest`) with schema validation
  - Runtime fetch lock and last-good metadata fallback
- **Frontend Optimizer mode**
  - New frontend filtering engine (`includes/class-sapm-frontend.php`) with plugin and asset rules
  - Frontend settings and rules management in dedicated admin tab
  - Frontend admin-bar drawer runtime (`assets/frontend-bar.js`) for quick per-page overrides
- **Integrity-gated package installation**
  - SHA256 verification against release `.sha256` asset before install
  - Strict package URL equality check and trusted-host allowlist
  - ZIP structure validation (required root folder + main plugin file)

### Changed
- **Bootstrap loading flow**
  - Plugin bootstrap now loads GitHub updater module from `altos.php`
- **Administration UI redesign**
  - Settings page reorganized into section switcher and tab routing (`Administration`, `Frontend`, `Update Optimizer`)
  - Admin components and styles refactored for cleaner layout and better UX consistency
- **Frontend drawer architecture**
  - `assets/frontend-bar.js` refactored for isolated mount (Shadow DOM) and stronger per-page override UX
  - Frontend bar styling consolidated into shared `assets/drawer.css` for visual consistency
- **Admin AJAX surface expansion** (`includes/class-sapm-admin.php`)
  - Added handlers for admin theme persistence and frontend rule/settings operations
  - Added JSON input sanitization helper for stricter payload handling
- **Update optimizer flow refinement** (`includes/class-sapm-update-optimizer.php`)
  - Improved page/context gating and update-check orchestration for lower admin overhead

### Fixed
- Removed noisy debug logging from dependency/cascade execution paths (`class-sapm-admin.php`, `class-sapm-core.php`, `class-sapm-dependencies.php`)
- Improved frontend enqueue ordering for better compatibility with complex theme/plugin stacks

### Security
- Enforced secure update transport and source policy:
  - HTTPS-only update URLs
  - Host allowlist checks for GitHub asset domains
  - SHA256 integrity verification before upgrade extraction
  - Extracted source folder/file integrity checks prior to installation

### Docs
- Updated `README.md` and `readme.txt` with current release context and compatibility highlights

### Breaking Changes
- None. Release is backward-compatible with existing rule storage and MU-loader behavior.

## [1.2.0] - 2025-01-26

### Added
- **Automatic Mode** with AI-driven optimization suggestions
  - Performance sampling for all request types (Admin, AJAX, REST, Cron, CLI)
  - Confidence scoring system for rule suggestions
  - Contextual plugin relevance detection
  - 30-day data retention with automatic cleanup
- **Dependency Cascade Blocking**
  - Automatic detection of plugin dependencies
  - Smart blocking of dependent plugins when parent is blocked
  - Pre-configured patterns for WooCommerce, Elementor, ACF
- **Update Optimizer** with three strategies
  - TTL Extension (12h → 24-72h)
  - Page-Specific (only update pages)
  - Cron-Only (background updates)
  - Plugin updater endpoint blocking
- **Database Storage** for sampling data
  - Custom table: `{prefix}_sapm_sampling_data`
  - Optimized indexes for fast queries
  - Automatic cleanup via WP-Cron
- **Request Type Optimization**
  - AJAX: Passthrough/Blacklist/Whitelist modes
  - REST API: Per-namespace control
  - WP-Cron: Background task optimization
  - WP-CLI: Command-specific loading
- **Performance Monitoring Dashboard**
  - Real-time plugin load time metrics
  - Database query counting
  - Memory usage tracking
  - Visual performance charts

### Changed
- Improved screen detection algorithm
- Enhanced admin drawer UI
- Optimized database queries (reduced from 11+ to 1 per request)
- Better multisite compatibility
- Refined rule inheritance system

### Fixed
- Memory leak in sampling data collection
- Race condition in deferred plugin loading
- Active plugins corruption during filtered requests
- MU-plugin loader not refreshing after version update

### Performance
- Reduced database queries: 11+ → 1 per admin page load (caching)
- Admin load time improvement: 30-50% typical
- Memory usage: -20% with moderate plugin blocking
- Update check overhead: -95% with Cron-Only strategy

## [1.1.0] - 2024-12-15

### Added
- Per-screen plugin control
- Defer loading support (load plugins after page init)
- Admin drawer quick access interface
- Basic performance monitoring
- WP-Admin Bar integration

### Changed
- Improved rule evaluation performance
- Better screen matching algorithm

### Fixed
- Plugin activation conflicts
- Multisite activation issues

## [1.0.0] - 2024-11-01

### Added
- Initial release
- Manual mode plugin management
- Global and group-level rules
- Screen category support
- Basic MU-plugin loader
- Settings page interface

### Core Features
- Plugin loading filtering
- Screen detection system
- Rule inheritance
- Admin interface

## [Unreleased]

### Planned for 1.5.0
- Import/Export rules functionality
- Advanced scheduling (time-based rules)
- Performance comparison reports
- Plugin conflict detector
- Automatic rollback on errors

### Under Consideration
- Cloud rule sharing
- Automatic performance benchmarking
- Advanced analytics dashboard
- WP-CLI extended commands

---

## Version Compatibility

| SAPM Version | WordPress | PHP     | Tested With |
|--------------|-----------|---------|-------------|
| 1.3.6        | 6.0+      | 7.4+    | 6.8         |
| 1.3.5        | 6.0+      | 7.4+    | 6.8         |
| 1.3.2        | 6.0+      | 7.4+    | 6.8.3       |
| 1.3.1        | 6.0+      | 7.4+    | 6.8.3       |
| 1.3.0        | 6.0+      | 7.4+    | 6.8.3       |
| 1.2.0        | 6.0+      | 7.4+    | 6.8.3       |
| 1.1.0        | 6.0+      | 7.4+    | 6.4.2       |
| 1.0.0        | 6.0+      | 7.4+    | 6.2.0       |

## Migration Guide

### From 1.3.1 to 1.3.2

**Automatic Migration:**
- No schema or settings migration required
- Existing rules/options remain fully compatible
- Runtime behavior is stricter and safer for invalid frontend mode values

**Manual Steps (GitHub Release Delivery):**
1. Publish `altos.zip` and matching `altos.sha256`
2. Keep release tag in semver form (`v1.3.2`) and release as non-draft/non-prerelease

**Breaking Changes:**
- None - maintenance/hardening release only

### From 1.3.0 to 1.3.1

**Automatic Migration:**
- No schema or settings migration required
- Existing rules/options remain fully compatible
- Update path remains protected by existing integrity checks

**Manual Steps (GitHub Release Delivery):**
1. Publish `altos.zip` and matching `altos.sha256`
2. Keep release tag in semver form (`v1.3.1`) and release as non-draft/non-prerelease

**Breaking Changes:**
- None - hotfix only

### From 1.2.0 to 1.3.0

**Automatic Migration:**
- Existing rules/options remain compatible
- MU-loader behavior remains backward-compatible
- No schema-breaking changes required for activation/update

**Manual Steps (GitHub Release Delivery):**
1. Build ZIP with root folder `altos/`
2. Generate SHA256 file for the exact ZIP (`altos.sha256`)
3. Upload both assets to the same GitHub Release tag
4. Keep release as non-draft and non-prerelease for updater discovery

**Breaking Changes:**
- None - fully backward compatible

### From 1.1.0 to 1.2.0

**Automatic Migration:**
- Database tables created automatically on activation
- Existing rules preserved and migrated
- No manual intervention required

**Manual Steps (Optional):**
1. Review and test automatic suggestions
2. Configure Update Optimizer strategy
3. Set up request type rules for AJAX/REST
4. Enable sampling for 24-48 hours before applying auto rules

**Breaking Changes:**
- None - fully backward compatible

### From 1.0.0 to 1.1.0

**Breaking Changes:**
- None - rules fully compatible

**New Features:**
- Enable defer loading for heavy plugins
- Use admin drawer for quick access

## Known Issues

### Version 1.3.0

**Minor Issues:**
- Sampling data can grow large (5-20 MB) with high traffic
  - **Workaround:** Automatic cleanup after 30 days
  - **Manual:** Use "Reset Auto data" button

- Auto-suggestions may be too aggressive on first run
  - **Workaround:** Start with confidence threshold 80%+
  - **Manual:** Review each suggestion carefully

- Update Optimizer "Cron-Only" may show stale data
  - **Workaround:** Enable "Show stale indicator"
  - **Manual:** Click "Force update check" on plugins page

**Compatibility:**
- Plugin deactivation may be blocked if page optimized
  - **Workaround:** Disable SAPM temporarily for bulk operations
  - **Fix:** Visit update-core.php or plugins.php (always passthrough)

### Reporting Issues

Please report issues on GitHub with:
- WordPress version
- PHP version
- Active plugins list
- Steps to reproduce
- Error messages or screenshots

## Credits

**Contributors:**
- Core development: FFS.cz team
- Testing: Community contributors

**Special Thanks:**
- WordPress Core team for excellent documentation
- Query Monitor plugin for debugging capabilities
- Beta testers for valuable feedback

## License

GPL v2 or later - see LICENSE file for details
