=== ALTOS ===
Contributors: ffscz
Tags: performance, admin, optimization, speed, defer
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 2.0.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Choose which plugins load on each admin screen and frontend page type, and see what it saves. Suggestions come from real measurements.

== Description ==

Most WordPress sites have dozens of active plugins, but a given page needs only a few of them. The rest load anyway and cost memory, database queries and response time on every request.

**ALTOS** lets you choose which plugins load on each admin screen and on each frontend page type. A plugin that is blocked on a screen is not loaded there at all, and it stays active everywhere else. Nothing is deactivated.

ALTOS works at the WordPress core level through a small must-use loader file. The loader runs before WordPress loads the regular plugins, so it can leave out plugins that a screen does not need while keeping admin menus, plugin dependencies and the safety guards in place.

**The interface**

* **Simple and Advanced** – Simple shows a short menu with plain switches and times in seconds. Advanced shows every rule state, source and number. Rules you set in one mode apply in the other. Each user chooses a mode and a light, dark or automatic color scheme.
* **Top bar** – Breadcrumb, Actions menu, and the main action of the page. Unsaved changes show a count with Discard and Save changes. Press `/` to search screens, plugins and settings.
* **Quick panel** – Open it from any admin screen to change the rules of that screen, its group or Global, then save and reload.
* **Frontend panel and toolbar menu** – On the site, administrators see the numbers of the current page, can change the rules of its page type, and can preview the page as a visitor. The toolbar menu links to the panel and to the settings.

**Rules**

* **Enable, Block, Default and Defer** – Enable always loads a plugin, Block never loads it, Default inherits the rule from the level above (Global, group, screen). Defer loads a plugin after the others, where it is safe to do so.
* **Admin screens** – A rule table for each admin screen, group and Global, with the measured cost of every plugin, the source of the rule, Copy rules to another screen, and Preview with unsaved rules.
* **Frontend** – A matrix of plugins by page type (homepage, posts, pages, archives, search, WooCommerce pages and more), a Default column, and Test a URL, which shows the page type and the rules that apply without loading the page. With the WooCommerce protection (on by default), cart, checkout and account pages load everything.
* **Request types** – Separate rules for AJAX, REST API, WP-Cron and WP-CLI with Load all, Whitelist and Blacklist modes and exceptions by AJAX action or REST namespace.
* **Conditions** – Do not load a plugin only on mobile or desktop, only for visitors, for logged-in users, for a role or for one administrator. Each condition can be paused and shows how often it matched.
* **Assets** – Dequeue, defer or async single CSS and JavaScript files per page type, based on an audit of what each page loads. Core and WooCommerce assets that pages need are protected.

**Measurements and suggestions**

* **Overview** – Setup steps, load time, plugins loaded, database queries and peak memory, rule coverage, the heaviest plugins and recent changes.
* **Suggestions** – Recommendations with the evidence behind them, a confidence level and the estimated saving. You apply, dismiss or review each one. A High suggestion needs at least 20 sampled requests. Suggestions are never applied automatically. Export for production applies a reviewed set on another site.
* **Performance** – Daily load time, queries and memory per plugin before and after a rule change, with a CSV export.

**Safety**

* **Change log with Undo** – Every rule change from the interface, the panels, WP-CLI, import and suggestions is recorded for 90 days and can be undone.
* **Safe mode** – A 15 minute safe mode for the current session and a one-time emergency link that load every plugin if a rule breaks the admin.
* **Dependencies** – Blocking a plugin keeps the plugins it needs, and a safety check lists problems with links to fix them. Admin menu entries of blocked plugins stay reachable.
* **Protected plugins** – ALTOS (and ZiziCache on a new install) is never blocked or deferred. You can add more.
* **Page builders and WooCommerce** – Frontend editor and preview requests of Elementor, Bricks, Divi, Beaver Builder and other builders, and the customizer, are not filtered. The WooCommerce protection (on by default) loads every plugin on cart, checkout and account pages and keeps WooCommerce and its extensions on shop and product pages.

**Tools**

* **Export and Import** – Rules move between sites as a versioned JSON file. Import shows a preview of the changes first and matches plugins by slug. The file contains no secret keys and no accounts. WP-CLI: `wp altos rules export`, `import` and `clear-cache`.
* **Update Optimizer** – Reduces the cost of update checks with Longer cache, Page-specific or Cron only (recommended), and can block the update checks of known third-party plugins. Update badges keep working.
* **Loader management** – Status, reinstall and remove for the loader file, and switches for the quick panel and the toolbar menu.

**AI assistants**

* **Abilities for AI** – On WordPress 6.9 or newer, ALTOS registers abilities in the WordPress Abilities API, so an AI assistant of an administrator (through the WordPress MCP Adapter or the REST API) can read the whole picture: status, measurements, rules, suggestions, dependencies, the safety check and the change log. It can change rules only in two steps: a preview that shows every change in plain words, then an apply with a one-time token after you agree. Every change is in the change log with Undo. Installing the loader, reset and import stay with you. Switch the abilities off in Tools > Developer.
* **Guide for AI** – The plugin ships a guide for assistants (ability altos/get-guide, file `ai/altos/SKILL.md`): measure first, start with the slowest screens, prefer suggestions, preview, apply after a yes, verify, undo.

**Typical impact**

Results depend on the site. On sites with many plugins, a typical admin page loads noticeably faster, runs fewer database queries and uses less memory. ALTOS measures this on your own site and shows it on the Overview and Performance pages.

== External Services ==

This plugin does not contact any external services. It does not send analytics, telemetry, license checks, or any other network requests. All rules, samples, snapshots, and configuration are stored exclusively in your own WordPress database.

The "Update Optimizer" feature exclusively *throttles* the standard WordPress update-check HTTP requests to `api.wordpress.org`. It never adds new endpoints and never sends additional data. The interface fonts are bundled with the plugin and nothing is loaded from a CDN.

== Installation ==

1. Install via **Plugins → Add new → Upload Plugin** in WordPress, or upload the unzipped folder to `/wp-content/plugins/altos/`.
2. Activate the plugin through the **Plugins** screen in WordPress.
3. After activation, an admin notice will ask for your permission to install a small MU-loader file in `wp-content/mu-plugins/`. Click "Install loader file" to enable full per-screen filtering. Without it, the plugin runs in limited mode. The file is removed automatically on deactivation.
4. Open **ALTOS** in the WordPress admin menu (the older **Settings → ALTOS** link opens the same page). The Overview lists the setup steps.
5. Set rules on **Admin screens**, or turn on Automatic mode on **Suggestions** to get recommendations after a day or two of sampling.
6. Choose Simple or Advanced in the sidebar. Sites that already have rules start in Advanced and sites without rules start in Simple. Each user can change it.

**Upgrading from 1.x**

Your rules, request-type rules, conditions and Update Optimizer settings stay as they are and keep working. The old Settings → ALTOS tabs, the admin drawer and the old frontend panel are replaced by the new interface, the quick panel and the frontend panel. The old addresses with `sapm_tab` open the matching page.

**Requirements**

* PHP 7.4 or newer (PHP 8.0+ recommended).
* WordPress 6.0 or newer.
* Write permission for `wp-content/mu-plugins/` (almost all hosts allow this; some managed-WordPress hosts restrict it).

== Frequently Asked Questions ==

= How do I start? =

1. Install and activate ALTOS, then open **ALTOS > Overview** and follow the setup steps. The first step installs the small loader file in `wp-content/mu-plugins`.
2. Turn on **Automatic mode** on the Suggestions page and use the admin as usual for a day or two. ALTOS samples load time, queries and memory per plugin and screen.
3. Open **Suggestions**, read the evidence of the High confidence suggestions and apply the ones you agree with. Start with your slowest screens on the Overview and Performance pages.
4. Check the screens you changed, then repeat. Every change can be undone in the change log.
5. When you want to speed up the site for visitors too, turn on the frontend optimizer on the Frontend page and use **Test a URL** before you change a page type.

= How does ALTOS decide which plugins load? =

In this order: the request type (admin screen, frontend page, AJAX, REST API, WP-Cron, WP-CLI), the rule of the screen or page type (Global, then the group, then the screen; on the frontend the Default column, then the page type), the conditions (device, visitor, role, user), and last the safety guards: ALTOS and protected plugins always load, plugins that enabled plugins need are kept, and login, updates, uploads, builder editors and WooCommerce cart, checkout and account pages load everything. The Conditions page shows the same steps.

= Something broke after a change. What do I do? =

Open **Tools > Change log** and undo the last change, or use **Recent changes** on the Overview. If the admin does not load, start safe mode from the sidebar card or open the one-time emergency link from Tools: every plugin loads for 15 minutes so you can fix the rule. As a last resort, delete the loader file `wp-content/mu-plugins/altos.php` over FTP: every plugin loads again, and the Overview offers to install the loader again when you are ready.

= A screen or a form misses a feature after I blocked a plugin. =

Shortcodes, blocks, widgets, forms and AJAX handlers of a plugin work only where the plugin loads. Set the plugin back to Default or Enable on that screen or page type, and check the Request types page when a form sends its data through AJAX or the REST API. Run safety check on the Dependencies page lists plugins whose parent is blocked.

= Can an AI assistant manage ALTOS? =

Yes, on WordPress 6.9 or newer. ALTOS registers abilities in the WordPress Abilities API (category `altos`): `altos/get-status`, `altos/get-guide`, `altos/get-view`, `altos/get-rules`, `altos/run-safety-check`, `altos/get-change-log`, `altos/test-url`, `altos/preview-change` and `altos/apply-change`. Connect your assistant through the WordPress MCP Adapter, or call them through the REST API at `/wp-json/wp-abilities/v1/`. Only administrators (manage_options) can use them. Reading is free; a change is always previewed first, applied only with the one-time token of that preview (valid 15 minutes) and refused when the settings changed in the meantime. Changes are recorded in the change log as AI assistant and can be undone. Secret keys, the loader, reset and import are not available to assistants. Turn the abilities off in **Tools > Developer > AI abilities**.

= Where is the documentation? =

In this FAQ, on the Conditions page (How ALTOS decides) and in the description of each setting in the plugin. Questions and problems: the support forum of ALTOS on WordPress.org.

= How does this differ from "deactivating" a plugin? =

ALTOS runs **before** WordPress loads regular plugins, using the MU-plugins mechanism. That means the code is genuinely *not loaded* on screens where you don't need it, instead of being loaded and then suppressed. Deactivation is global and permanent. ALTOS lets you keep a plugin active site-wide while skipping it on specific admin screens, page types or request types.

= What do Enable, Block, Default and Defer mean? =

**Enable** always loads the plugin. **Block** does not load it. **Default** takes the rule from the level above (screen, then group, then Global), and the interface shows where it comes from. **Defer** loads the plugin after the other plugins, which helps plugins that are not needed early. Defer is not offered for plugins that other plugins depend on, such as WooCommerce, Elementor and ACF, because their extensions would start without them. In Simple mode you see On and Off instead.

= What is the difference between Simple and Advanced? =

Simple is for sites where you want the result without the details: a short menu, On and Off switches, times in seconds and the safe suggestions to apply in one step. Advanced adds all rule states, groups, inheritance, conditions, request types and the numbers behind each suggestion. The mode is a personal setting and switching does not change any rule.

= How does Automatic mode work? =

When you turn it on, the loader samples real performance data from administrator requests: load time, database queries and memory per plugin and per admin screen (one request in 20; with Automatic mode on, every request until a screen has 20 samples). After a day or two ALTOS suggests rules with a confidence level and an estimated saving. High confidence needs at least 20 sampled requests, Medium at least 5. Plugins that add post types, custom fields or page-builder add-ons never get more than Low confidence. **Suggestions are never applied automatically.** You review each one, apply it, or dismiss it so it does not return.

The samples show what a plugin costs on a screen, not whether you need it there. On admin screens ALTOS therefore mostly suggests Defer and shows the cost. It suggests Block only where the samples show that a plugin loads on some screens and not on others, and you decide.

= How is the frontend measured? =

Turn on **Performance sampling** on the Frontend page. ALTOS then measures about one in 20 page views of visitors who are not signed in and shows the loading time of each plugin and of the whole page per page type on Performance, Frontend. The work plugins do in their hooks is measured only on your own requests as an administrator, so measuring never changes what a visitor gets. Pages served from a page cache never reach WordPress, so they are not measured. Switching the option on or off starts the frontend numbers again. While it is off, only your own views of the site as an administrator are measured.

= Is it safe to block plugins? =

ALTOS has several safeguards:

* Blocking a plugin keeps the plugins it needs, and Run safety check on the Dependencies page lists problems with links to fix them.
* Admin menu entries of blocked plugins stay reachable.
* Login, sign-up, XML-RPC, plugin and core updates, uploads, admin-post form handlers and forms sent to a page of the site load every plugin. Frontend page-builder editor and preview requests are not filtered.
* ALTOS is protected and cannot be blocked, on a new install also ZiziCache. You can protect more plugins.
* Every change is recorded in the change log and can be undone. Safe mode and a one-time emergency link load every plugin if something breaks.

Rules decide what loads to save time. They are not access control: many requests load every plugin on purpose, so do not use a Block to keep a feature away from somebody. A plugin that guards the site (a firewall, a login limiter, two-factor sign-in, an activity log) must load on every request: add it to **Protected plugins** on the Dependencies page.

Recommendation: turn on Automatic mode on a staging site first, review the suggestions, then use Export for production.

= Does this work with page builders? =

Frontend editor and preview requests of Elementor, Bricks, Divi, Beaver Builder and some other builders (and the customizer and post previews) are detected from their request parameters, and ALTOS does not filter plugins on them. Suggestions never rate builder add-ons above Low.

= What about WooCommerce? =

With the WooCommerce protection (on by default) every plugin loads on cart, checkout and account pages, so your rules cannot remove a payment, shipping or invoice plugin from them, and WooCommerce with its extensions always loads on shop and product pages. Admin screens are recognised per area (products, orders, settings, and so on), so you can keep WooCommerce active on its own screens while skipping it elsewhere.

The cart and checkout blocks calculate the cart and place the order through the REST API. The protection covers these requests too: they load every plugin, whatever the REST API rules say. Other AJAX and REST API requests follow their own rules on the Request types page. Do not block a payment plugin there, because the payment service can report payments to an address of the plugin in the REST API.

= Does it affect the frontend? =

Frontend rules are opt-in. While the frontend optimizer is off, visitors get every plugin. Asset rules (Dequeue, Defer, Async) are separate and apply as soon as you save them. When you turn the optimizer on, you choose per page type which plugins load. An Enable on a page type wins over a Default Block. Use **Test a URL** on the Frontend page to see the page type of an address and the rules that apply to it, or open **Preview as Visitor** in the frontend panel.

ALTOS reads the page type from the address before WordPress loads the page. When the address does not say it clearly, every plugin loads. Two cases to know: the rules of the 404 page apply only to addresses ALTOS knows to be missing at that moment, and with NagataPress, Weglot or TranslatePress a translated address that only the language plugin can read loads every plugin.

= Can I turn off a plugin only on mobile, or only for a specific user? =

Yes, with **Conditions** (Advanced mode). Each condition has three parts. **Then** is the action (Enable, Defer or Block), **Where** is the area (admin or frontend) and its scope, and **When** is the clause: device (mobile or desktop), visitors, logged-in users, a WordPress role, or one specific administrator. Clauses in one condition are combined with And, and several conditions for the same plugin are alternatives. A live sentence shows what the condition does, and a condition can be paused without deleting it.

Conditions are evaluated when plugins are loaded, so the plugin code really does not run. The Plugins screen and the ALTOS pages always load everything, WooCommerce stays protected on shop pages, and safe mode switches the conditions off. The device comes from `wp_is_mobile()` and the user from the login cookie without signature verification. Treat conditions, like every rule of ALTOS, as a performance optimisation, not as access control. Conditions with users do not apply to visitors who are not logged in.

Developers can implement other conditions (time of day, IP ranges, ...) with the `sapm_admin_filtered_plugins` and `sapm_frontend_filtered_plugins` filters from an mu-plugin; `SAPM_Core::get_logged_in_user_hint()` returns the user login available at that early stage.

= How does the Update Optimizer work? =

Three strategies are available:

1. **Longer cache (TTL extension)** – Throttle the outbound `api.wordpress.org` update HTTP calls so they only re-run after a configurable interval (12 h to 24–72 h). WordPress keeps its own cache. ALTOS only reduces how often it gets refreshed.
2. **Page-specific** – Only run update checks on the dedicated **Plugins**, **Themes** and **Updates** admin pages.
3. **Cron only (recommended)** – Move all update checks to background WP-Cron, so the admin never waits for them.

All strategies keep the update badge counts, and the Check now buttons still work. The page also shows how old the update data is and lets you choose which third-party update checks to block.

= Can I use it on multisite? =

Yes. Network activation is supported, and each site has its own rules, change log and measurements. The MU-loader is created once for the network. Frontend rules also apply to network-activated plugins.

With ALTOS network active, Network Admin > ALTOS shows every site of the network and lets a network administrator set network rules for the admin screens of all sites. A site rule wins over a network rule, unless the network administrator locks the rule: a locked rule applies on every site and the sites cannot change it.

= Can I move rules to another site? =

Yes. Tools has Export and Import. The export is a versioned JSON file you choose the parts of, and the import shows a preview of the changes before anything is written. Plugins are matched by slug, and plugins missing on the target site are reported and skipped. Secret keys and user accounts are never exported.

= Does the plugin contact any external servers? =

No. See the **External Services** section above.

= What languages is the plugin translated into? =

English (source) plus Czech (cs_CZ), Slovak (sk_SK), Polish (pl_PL), German (de_DE), French (fr_FR), and Spanish (es_ES). Translations live in `/languages/` as `.po`/`.mo`. Community translations from `translate.wordpress.org` are also picked up automatically.

== Screenshots ==

1. Overview: setup steps, load time, plugins loaded, queries, memory, rule coverage and recent changes with Undo.
2. Admin screens: a screen tree with groups and a rule table with Enable, Defer, Block and Default and the cost of each plugin.
3. Frontend: a matrix of plugins by page type with a Default column.
4. Request types: rules for AJAX, REST API, WP-Cron and WP-CLI.
5. Suggestions: recommendations with confidence, evidence and the estimated saving.
6. Performance: daily load time and a table of plugins with time, queries and memory.
7. Dependencies and safety: the safety check, protected plugins and the dependency map.
8. Quick panel on an admin screen: change the rules of the screen, then save and reload.
9. Dark mode of the Overview.
10. Simple mode: Overview with three switches and safe suggestions in plain words.

== Changelog ==

= 2.0.4 – 2026-12-22 =
* **FIXED** WooCommerce checkout block: orders, the cart and other requests of the checkout load every plugin, also with a Blacklist or Whitelist for the REST API, so payment and shipping plugins see the order. Product lists of the blocks keep the REST API rules.
* **FIXED** Permalinks: pages of a plugin that is blocked somewhere (portfolio, events and similar) no longer start to answer 404. After the update ALTOS lets WordPress build the addresses once again, which repairs pages that already do.
* **FIXED** Frontend page types: product brands and the filters of a shop on the home page count as shop pages, products and other content with short addresses are recognised, and downloads, checkout links and pages only a plugin knows load every plugin. Translated or second cart, checkout and account pages, also from Elementor or Bricks, keep every plugin.
* **FIXED** Assets: Dequeue also removes files a plugin adds late, but never a file that another one needs. Defer and Async change only the script itself.
* **FIXED** Admin: saving settings of other plugins, imports, Add plugins and Permalinks load every plugin. A deferred plugin counts as active after it loads and gets its translations.
* **FIXED** Updates: checks run with every plugin loaded, so a blocked plugin keeps its update offer. Update Optimizer: WP-Cron also checks with Longer cache and Page-specific, and blocking the translations address is gone, because it emptied the language list in Settings.
* **FIXED** Suggestions: a plugin is judged only by samples taken while your rules let it load. Some suggestions disappear until there are new samples.
* **FIXED** Export, import and Undo: the file also has the asset rules, Speed up the admin, the admin features and settings that were never changed. The preview lists exceptions and conditions, and Reset all rules can be undone on sites with many rules.
* **FIXED** Multisite: exceptions, conditions, the frontend panel and Test a URL include network-activated plugins.
* **FIXED** Interface: the frontend panel no longer switches on the Block rules of the Default column with the first Block on a page type that loads everything, search opens the right settings, and dates use the time zone of the site.

= 2.0.3 – 2026-12-21 =
* **CHANGED** WooCommerce: with the WooCommerce protection on (default), cart, checkout and account pages now load every plugin, as the documentation says. Before, only WooCommerce and plugins recognised as its extensions were kept there, so a Block could hide a payment, shipping or other plugin the checkout needs. Your rules for these pages stay stored and apply when you turn the protection off.
* **SECURITY** Frontend and REST API: ALTOS now recognises the page type of more kinds of addresses the way WordPress does, and loads every plugin when an address does not say clearly which page it shows. Before, some requests could get the plugin rules of another page type. Test a URL says when every plugin loads.
* **FIXED** WooCommerce in more languages: cart, checkout, account and shop pages are now recognised in every language (Polylang, WPML, TranslatePress, Weglot, NagataPress), and so is a second page with the checkout shortcode or block. Before, such a checkout got the rules of an ordinary page, so a Block could hide a payment plugin there. At an address with a translated slug that only the language plugin knows, every plugin loads. This needs Frontend fixes in Settings, which are off on sites updated from 1.x until you turn them on.
* **CHANGED** Frontend: submitted forms (POST requests) load every plugin on any page, because WordPress and WooCommerce handle checkout, sign-in, coupon and contact forms on whatever address they are sent to. Forms sent through AJAX or the REST API follow the rules of those request types.
* **FIXED** Plugins: deleting, updating and managing plugins through the REST API and AJAX (the Delete and Update now links), the plugin file editor and background updates now load every plugin. Before, a plugin blocked for that request type looked inactive to WordPress, so it could be deleted while active, and a failed background update of it was not rolled back.
* **FIXED** Suggestions: a Block or Defer rule no longer raises the confidence of suggestions for the same plugin on other screens. The texts now say what was measured, not that the plugin is not needed. Most Block suggestions for admin screens disappear, and there can be more Defer suggestions.
* **FIXED** Saving: two administrators who save the same settings at the same moment no longer overwrite each other. The second one gets the message to reload the page. This includes the panel on the site and Undo in the change log.

= 2.0.2 – 2026-12-03 =
* **FIXED** Admin menu: a plugin blocked on a screen kept its menu link only when its page address contained the plugin folder or name. Add-ons that put their page under WooCommerce, Settings or Tools with a different address (invoices, shipping, order export) lost the link on the screens where they were blocked. The menu snapshot now also finds each page by the plugin that registered it and is captured again on the next ALTOS page load.
* **FIXED** Frontend: Performance sampling now measures visitors who are not signed in (about 1 in 20 page views, the loading of each plugin and the whole request; pages from a page cache are not measured) and shows them on Performance, Frontend. Before, the Frontend tab showed only your own views of the site as an administrator, and the switch did not change it. Switching it on or off starts the frontend numbers again. The Frontend tab can now be opened without samples and says how the frontend is measured.

= 2.0.1 – 2026-11-28 =
* **FIXED** Suggestions: "If you apply all" added up the savings of every open block across screens and request types, so it could show more than the whole page load. It now shows the average saving per admin request, and the savings for AJAX, REST API, WP-Cron and WP-CLI below it, per request of their type.

= 2.0.0 – 2026-11-28 =
* **NEW** A new administration with a sidebar and a page for each task: Overview, Admin screens, Frontend, Request types, Conditions, Assets, Suggestions, Performance, Dependencies, Update Optimizer, Tools and Settings. ALTOS now has its own item in the admin menu. Old addresses open the matching page.
* **NEW** Simple and Advanced mode. Simple has a short menu, On and Off switches, times in seconds and safe suggestions in plain words. Each user also picks a light, dark or automatic color scheme.
* **NEW** Top bar with the main action of each page, an Actions menu, a count of unsaved changes with Discard and Save changes, and search with the `/` key.
* **NEW** Quick panel on admin screens and a new frontend panel on the site, both with Enable, Block and Default for each plugin and Save and reload. The frontend panel can preview the page as a visitor. The toolbar menu shows the numbers of the current page.
* **NEW** Change log with Undo. Rule changes from the interface, the panels, WP-CLI, import and suggestions are kept for 90 days and can be restored.
* **NEW** Export and Import of rules as a versioned JSON file with a preview of the changes, Export for production from Suggestions, and `wp altos rules export`, `import` and `clear-cache`. The file contains no secret keys or accounts.
* **NEW** Assets: dequeue, defer or async single CSS and JavaScript files per page type, with an audit of what each page loads and safeguards for core and WooCommerce assets.
* **NEW** Update Optimizer: the age of the update data, a list of known third-party update checks you can block, and Cron only as the recommended strategy.
* **NEW** Performance page with load time, queries and memory per plugin before and after a rule change, and CSV export.
* **NEW** Frontend: Test a URL shows the page type and the rules of an address without loading it. A Default column and an Enable on a page type that wins over a Default Block.
* **NEW** Suggestions can be dismissed. High confidence needs at least 20 sampled requests, and plugins with post types, custom fields or builder add-ons stay at Low.
* **NEW** Multisite: Network Admin > ALTOS with an overview of every site (ALTOS active, rules, last sample, Admin and Frontend fixes), the MU loader for the network, and network rules for the admin screens of all sites. A site rule wins over a network rule; a network administrator can lock a rule so that it applies on every site and the sites cannot change it. Network rules have their own export, import and change log with Undo.
* **NEW** Suggestions: Apply to whole group stores a suggestion of High or Medium confidence for every screen of its group in one step, with the list of screens before saving.
* **NEW** Dependencies page with Run safety check, protected plugins you can extend (ALTOS and ZiziCache on a new install; an update protects only ALTOS, so your existing rules keep working), and a menu snapshot with a Rebuild button.
* **NEW** Conditions with Then, Where and When, a pause switch and a count of matches in sampled requests.
* **NEW** Safe mode for 15 minutes in the admin and a one-time emergency link. Switches Speed up the admin and Frontend fixes in Settings.
* **CHANGED** Defer now runs the early plugin callbacks a deferred plugin missed, and is not used for plugins that others depend on.
* **CHANGED** Administrator samples are taken for one request in 20, and with Automatic mode on for every request until a screen has 20 samples. Only verified administrators are sampled.
* **NEW** Abilities for AI assistants (WordPress 6.9+, Abilities API and MCP Adapter): read the status, measurements, rules, suggestions, dependencies, safety check and change log, and change rules with a preview and a one-time confirmation token. Changes are logged as AI assistant and can be undone. A guide for assistants is included, and Tools > Developer has a switch.
* **NEW** Hook profiler: the time each plugin spends in its hooks, next to its load time. The Overview chart keeps each admin screen apart.
* **CHANGED** Defer works as Block until the admin fixes are on in Settings.
* **IMPROVED** Less load from ALTOS itself: one database write per sampled request, new indexes, the asset audit only for a day after the Assets page was opened, and no interface files for other plugins' AJAX requests.
* **FIXED** WooCommerce cart fragments, payment callbacks and add to cart load every plugin. Editor previews skip the rules only for signed-in users. REST exceptions match routes and AJAX exceptions ignore case.
* **REMOVED** The classic 1.x settings screen, the old side drawer and the old frontend bar. Old links open the matching new page.
* **SECURITY** The safe-mode cookie and links are signed and bound to the login session, and are revoked when the password, role or account changes. Preview tokens are valid for one request.
* **SECURITY** Settings saved from the interface go through one store that checks permissions, versions and the data, and refuses secret keys and internal options.
* **SECURITY** The interface loads only for administrators, from files bundled with the plugin. No external requests.
* **IMPROVED** The MU loader file is updated automatically after a plugin update.
* **IMPROVED** Less load from ALTOS itself: its settings are read with one database query, the quick panel loads half as many files on each admin screen, and unused indexes are dropped.
* **IMPROVED** The frontend panel shows the estimated savings for visitors, the savings before and after a save, and opens again after Save and reload.
* **CHANGED** Asset rules of a page type win over the default rules of the same file. Saving frontend or asset rules purges the page cache of common cache plugins.
* **CHANGED** Undo restores only what the change changed; when the same setting changed again since, it asks you to undo the later change first.
* **CHANGED** Switching a request type to Blacklist lists the plugins of the block list before saving. Defer suggestions on admin screens no longer promise time saved.
* **FIXED** Form, e-mail and newsletter plugins are never suggested for blocking, and the safety check warns when WP-Cron or the REST allow list leaves them out (lost form e-mails, broken submissions).
* **FIXED** General plugins with an optional WooCommerce integration (Yoast SEO, MailPoet) no longer count as WooCommerce add-ons. WooCommerce extensions named woo-* or *-for-woocommerce are protected on shop pages.
* **FIXED** Comment submissions load every plugin, so antispam plugins blocked on posts keep working.
* **IMPROVED** Uninstall removes the new options, tables, user settings and scheduled events, and on multisite the network rules and their locks.
* **IMPROVED** Translations of the new interface into Czech, Slovak, Polish, German, French and Spanish.

= 1.4.6 – 2026-11-24 =
* **SECURITY** Activating, updating or deleting a plugin from a screen where ALTOS hid other plugins could deactivate those hidden plugins for good, because WordPress wrote back the filtered plugin list. Hidden plugins now always stay active; only the plugins named in the action may leave the list.
* **SECURITY** An anonymous request to a wp-admin address could write performance samples. Admin samples are now stored only for verified administrators.
* **SECURITY** An address containing "/wp-json/" in its query string was treated as a REST request and got the REST rules. REST is now detected only from the path or the rest_route parameter.
* **SECURITY** Performance samples of AJAX and REST requests are now stored only for requests of verified administrators. REST detection was tightened: rest_route and the REST path count only on the front index.php (not in wp-admin or on wp-comments-post.php), and REST addresses with doubled slashes, a differently cased home path or rest_route sent in the form body are recognized as REST.
* **FIXED** Login, XML-RPC, sign-up, account activation, update, admin-post and media upload requests now always load every plugin, so two-factor login, captcha, form handlers and plugin updates keep working whatever the rules say.
* **FIXED** Uploads through the REST API (the Media Library in WordPress 7.2) load every plugin too, so image optimization and offload plugins keep working.
* **FIXED** No deprecation notice on PHP 8.5 and newer on the Update Optimizer page.
* **FIXED** The WordPress menu keeps the state you chose on the ALTOS pages; it no longer folds by itself.
* **FIXED** Admin screens, Frontend, the change log, Dependencies and Assets fit narrow cards (open WordPress menu, smaller screens): no clipped columns, labels or buttons.
* **FIXED** Longer texts move whole sentences to the next line, and in Czech, Slovak and Polish a one-letter word never ends a line. Short dates follow the language of the site.
* **FIXED** Two texts of the Dependencies and Overview pages were missing from the translations, and the Assets page showed "%1$s" instead of the time and page.
* **FIXED** The Frontend page showed "0.0 ms" for blocked plugins and hid the plugins that load.
* **FIXED** Dependency map: on multisite every site rebuilds its map after a plugin change, add-ons with the "Elementor requires at least" header are detected, and a rebuild right after a change no longer runs twice.
* **FIXED** Texts separate facts with commas and labels with colons instead of a middle dot, and the charts of the Overview cards sit at the bottom of each card.
* **FIXED** Dependency map on multisite: theme, language and core updates no longer make every site rebuild its map, and web servers with different clocks agree on when the map is current.
* **FIXED** Saving a page, product, order (with WooCommerce HPOS off), media item or custom post type applied the rules of the Posts edit screen instead of the rules of the screen being edited, because the save request carries the post ID in the form, not in the address. If WooCommerce was blocked on the Posts edit screen, saving a product or an order ended with error 500. ALTOS now also reads the post ID and post type sent by the edit form, so saving uses the same rules as opening the editor.
* **FIXED** On sites where the plugin folder is a symbolic link, the main file could declare an ALTOS class twice and end with a fatal error.

= 1.4.4 – 2026-11-23 =
* **FIXED** A Defer rule for WooCommerce on WooCommerce screens could break them, for example the order list returned error 500. Plugins that other plugins depend on (WooCommerce, Elementor, Elementor Pro, ACF, and parents found in the dependency map) are no longer deferred. A Defer rule makes a plugin load after the other plugins, so its extensions start without it; such a rule is now ignored and the plugin loads normally. Suggestions no longer propose deferring these plugins, saving the rules drops a Defer rule for them, and the admin bar panel explains why it cannot defer them.
* **FIXED** Screen rules changed outside the ALTOS settings page (WP-CLI, import, another plugin) took effect only after up to 5 minutes on sites with a persistent object cache, because ALTOS kept its own cached copy. The copy is now dropped whenever the rules option is added, updated or deleted.

= 1.4.3 – 2026-11-23 =
* **FIXED** Request-type rules in Whitelist or Blacklist mode (AJAX, REST API, WP-Cron, WP-CLI) could unload ALTOS itself, so its settings could no longer be saved. ALTOS now always loads and is no longer offered in these lists.
* **FIXED** In Whitelist mode an allowed WooCommerce extension loaded without WooCommerce, which ended every AJAX and REST request with a fatal error. An allowed plugin now also loads the active plugins it depends on, including across site and network-activated plugins on multisite. Blacklist mode still blocks only the plugins you select.
* **FIXED** The dependency map missed plugins that declare WooCommerce only through the "WC requires at least" or "WC tested up to" header, because that header is known only once WooCommerce is loaded. It is now read from the plugin file, and the map is rebuilt after the update.

= 1.4.2 – 2026-10-12 =
* **FIXED** With Asset Audit enabled, visitors could get a fatal error ("detect_asset_plugin(): Argument #1 ($src) must be of type string, null given") when a theme or plugin registered a style or script without a source URL, for example an inline-only handle. Such assets are now listed as inline.
* **FIXED** Hook callbacks that receive values from other plugins (`script_loader_tag`, `query`, `admin_enqueue_scripts`) no longer stop the request when another plugin passes a non-string value or fewer arguments; the value is passed through unchanged.
* **IMPROVED** German translation: consistent informal address, clearer terms (Freigabeliste, Sperrliste, Farbschema) and numbered placeholders.

= 1.4.1 – 2026-09-16 =
* **FIXED** The `active_plugins` guard compared against the already filtered option value, so a plugin activated or deactivated during a filtered request (for example from a frontend request or an AJAX call) could silently deactivate the plugins ALTOS had hidden. The guard now compares against the stored list. The same protection covers network-activated plugins on multisite.
* **FIXED** Multisite: frontend rules now also apply to network-activated plugins.
* **FIXED** After "Install loader file" the admin is returned to the page where the notice was clicked instead of the Plugins screen.
* **IMPROVED** The plugin dependency map used for cascade blocking is cached for 12 hours and refreshed when plugins are activated, deactivated, updated or deleted, so filtered requests no longer read every plugin header.
* **ADDED** Conditional Rules: do not load a plugin only on mobile or only on desktop devices, only for visitors, only for logged-in users, only for a WordPress role, or only for one specific administrator (Settings → ALTOS → Administration → Conditional Rules). Roles and administrators are picked from WordPress, nothing is typed by hand. The Save button stays disabled until at least one rule exists. Rules apply in the admin and on the frontend at plugin-load time; the Plugins screen, the ALTOS settings page, WooCommerce on shop pages and safe mode are exempt. Hidden plugins are listed in the toolbar and side panels.
* **ADDED** `sapm_admin_filtered_plugins` filter for the final plugin list on admin screens and `SAPM_Core::get_logged_in_user_hint()`; the `sapm_frontend_filtered_plugins` filter now also runs in passthrough mode, so developers can add their own conditions from an mu-plugin.
* **IMPROVED** When a language pack from translate.wordpress.org is installed, the bundled translation is loaded as a fallback for strings the pack does not have yet, so new strings are not shown in English until the pack catches up.

* **IMPROVED** Settings page: one size for all buttons with the icon and label centred as a group, one style for selects, text inputs and textareas, pill checkboxes everywhere (including the new rules table and the AJAX/REST detection option), and one neutral border for every info box and section instead of coloured side or top bars. Button icons always follow the button text colour (third-party admin CSS, for example Elementor on WordPress 7.x, recoloured them and made them invisible on blue buttons, which pushed the label off-centre). A developer comment that leaked into the Update Optimizer tab and debug output shown as visible text under WP_DEBUG are fixed.

= 1.4.0 – 2026-09-15 =
* **SECURITY** Update Optimizer no longer answers skipped update checks with a fake "no updates" response (WordPress stored it, so available security updates could stay hidden). Skipped requests now get an empty 503 response and WordPress as well as third-party updaters keep the update data they already have. Cron and WP-CLI requests are never throttled, core's "Check again" button always reaches the API, and the throttle uses its own last-check timestamp.
* **SECURITY** Only the third-party updater endpoints selected in the settings are blocked (the list of known endpoints was blocked unconditionally before); the whitelist is honoured for third-party updaters too.
* **SECURITY** The frontend safe-mode cookie is now signed (HMAC) and expires; a visitor can no longer disable frontend filtering by sending an arbitrary cookie.
* **SECURITY** Request-type sampling stores data only for AJAX actions and REST namespaces that actually exist on the site, and frontend performance snapshots are kept only for verified administrators.
* **FIXED** Frontend plugin rules did not apply to the real plugin-load pass (the frontend class was not available at MU-loader time), so blocked plugins still loaded for visitors. The core loader now includes it. Logged-in administrators keep the full site when admin bypass is on.
* **FIXED** Early (URL-based) context detection now understands WordPress query variables, so with plain permalinks a homepage rule no longer applies to search, single posts, pages, archives and feeds. It also recognises the WooCommerce cart, checkout, account and shop pages and product/category/tag URLs before WooCommerce is loaded, so the WooCommerce protection covers the real plugin-load pass. The "WooCommerce protection" checkbox is now honoured.
* **FIXED** Plugins hidden by frontend rules are protected against accidental deactivation: the `active_plugins` guard now covers frontend requests and only re-adds plugins that ALTOS itself hid in the current request instead of discarding the whole change; `activate-plugin` / `deactivate-plugin` AJAX actions are recognised.
* **FIXED** The frontend side panel received no data (`window.SAPM_FRONTEND_BAR` was added after the footer scripts were printed) and stayed empty. The data is now printed with `wp_print_inline_script_tag()`.
* **FIXED** Update Optimizer used a `match()` expression (PHP 8.0 syntax) although the plugin supports PHP 7.4.
* **FIXED** Implicitly nullable parameters (deprecated in PHP 8.4) and `preg_match()` on a possibly null path (PHP 8.1 deprecation).
* **FIXED** Frontend context labels are now translated on `init` instead of at MU-loader time. This removes the WordPress 6.7+ notice "Translation loading for the altos domain was triggered too early" on frontend requests.
* **FIXED** Sampling table schema is dbDelta-compatible (no `IF NOT EXISTS`), so future schema changes can be applied to existing tables.
* **FIXED** MU-loader install is atomic (temporary file + rename), the result is checked, consent is recorded only on success and a failure shows an admin notice.
* **FIXED** Uninstall now also removes frontend settings/rules, asset rules, safe-mode key, admin theme, consent state, per-page overrides (post/term meta), legacy options and the immediate update-check cron event; multisite loops restore the blog context properly.
* **CHANGED** Toolbar: the top-level "⚡ALTOS" item now opens the plugin settings page; the side panel opens from the new "Quick Plugin Management" submenu item. Same behaviour in the admin and on the frontend.
* **CHANGED** The brand name "ALTOS" (toolbar, menu, page title) is no longer a translatable string, so language packs cannot localise it (the Czech pack rendered the toolbar item as "VÝŠKY"). The frontend toolbar item and panel no longer use the legacy "SAPM" name.
* **IMPROVED** Bundled translations are registered with `load_plugin_textdomain()` on `init` for WordPress versions before 6.7; the MU-loader consent notice is translated; network activation creates the sampling table on every site; `update_option()` autoload uses `false` instead of the deprecated `'no'`.
* **UPDATED** Tested with WordPress 7.1 and PHP 8.3.

= 1.3.9 - 2026-06-10 =
* **UPDATED** Tested with WordPress 7.0.

= 1.3.8 - 2026-05-18 =
* **NEW** Explicit user consent flow for the MU-loader install. After activation, an admin notice asks whether to install the small loader file in `wp-content/mu-plugins/`. Without consent the plugin runs in limited mode (filtering still works for later option queries; only the very first plugin-load pass is unaffected).
* **CHANGED** No more silent self-healing of the MU-loader file. The file is created only on explicit click of "Install loader file" in the admin notice, and removed automatically on deactivation.
* **FIXED** Plugin URI header now points to the WordPress.org plugin directory.
* **FIXED** Two inline `<script>` blocks in the settings page extracted to a dedicated `assets/admin-handlers.js` enqueued via `wp_enqueue_script`. The frontend bar's JSON payload now goes through `wp_add_inline_script()` instead of an inline `<script>` tag.
* **FIXED** All `$_POST` / `$_GET` / `$_SERVER` super-global reads now use `wp_unslash()` plus an explicit `sanitize_*()` helper. `$_SERVER[REQUEST_TIME_FLOAT]` is cast through `(float)` before arithmetic. `$_SERVER[REQUEST_URI]` goes through `sanitize_text_field( wp_unslash( … ) )`.
* **FIXED** All `json_decode()` results from POST payloads are now deep-sanitised by a new recursive `sanitize_rules_array()` helper before being persisted. `stripslashes()` replaced with `wp_unslash()` where applicable.
* **IMPROVED** All uses of `WP_PLUGIN_DIR` / `WP_CONTENT_DIR` annotated with explanatory comments documenting why the WordPress-provided constants are the correct API here (no `__FILE__`-relative helper exists for resolving other plugins' base paths or the must-use plugins folder at the MU-loader load stage).

= 1.3.7 - 2026-05-15 =
* **NEW** Internationalisation: ships with full Czech, Slovak, Polish, German, French, and Spanish translations.
* **NEW** Per-language `.pot`, `.po`, and `.mo` files in `/languages/`. Domain Path header added.
* **CHANGED** Plugin renamed to "ALTOS" with slug `altos` for the WordPress.org directory.
* **CHANGED** Self-hosted GitHub updater removed – WordPress.org handles updates from now on.
* **CHANGED** Update Optimizer refactored to throttle HTTP requests only; it no longer hooks the update transients (cleaner separation from WordPress's own updater).
* **FIXED** Two stray non-English strings replaced with translatable English source strings.
* **FIXED** Hardened output escaping across the admin UI (`_e()` → `esc_html_e()` etc.).
* **FIXED** Replaced `parse_url()`, `unlink()`, `date()` and `mt_rand()` with their WordPress-recommended counterparts.
* **IMPROVED** All input super-globals now go through `wp_unslash()` + `sanitize_*`.
* **IMPROVED** Stricter `phpcs:ignore` documentation on the plugin's own database queries (custom `sampling_data` table).

= 1.3.5 =
* **FIXED** MU-loader self-healing – recreates a missing MU file on `admin_init` to prevent permanent loss after a failed activation.
* **FIXED** Early translation loading warning on WP 6.7+ (`_load_textdomain_just_in_time` notice).
* **IMPROVED** MU-plugin directory resolution consistently respects the `WPMU_PLUGIN_DIR` constant.

= 1.3.2 =
* **FIXED** Self-protection in filtering: the loader can no longer block itself.
* **FIXED** Invalid frontend rule modes safely fall back to passthrough.
* **IMPROVED** Lower overhead in frontend/cache and auto-rules paths.

= 1.3.0 =
* **NEW** SHA256 package integrity validation before install.
* **IMPROVED** Frontend drawer uses a shared drawer CSS with unified visual style.
* **IMPROVED** Frontend bar JavaScript refactor (Shadow DOM mount, per-page override UX, reset flow).
* **IMPROVED** Update metadata caching strategy (lock + fallback + HTTP validators).

= 1.2.0 =
* **NEW** Automatic mode with confidence-scored suggestions.
* **NEW** Custom table for sampling data, 30-day retention.
* **NEW** Update Optimizer (TTL extension / Page-specific / Cron-only).
* **NEW** Dependency cascade detection.
* **NEW** Request-type rules (AJAX, REST API, WP-Cron, WP-CLI).
* **NEW** Per-plugin performance metrics.
* **NEW** Admin drawer overlay.
* **IMPROVED** Hierarchical rule system with global / group / screen levels.
* **IMPROVED** Smart menu preservation system.
* **IMPROVED** WooCommerce integration.
* **IMPROVED** REST API endpoints for programmatic control.

= 1.1.0 =
* **NEW** Per-screen control system.
* **NEW** Defer-loading support.
* **NEW** Admin drawer interface.
* **NEW** Performance monitoring dashboard.

= 1.0.0 =
* Initial release.

== Upgrade Notice ==

= 2.0.4 =
Fixes for the WooCommerce checkout block, permalinks, assets, updates through WP-Cron, suggestions, import and multisite.

= 2.0.3 =
Security and reliability fixes. With the WooCommerce protection on, cart, checkout and account pages now load every plugin.

= 2.0.2 =
Blocked plugins keep their admin menu links also when their page address differs from the plugin name, and frontend Performance sampling measures your visitors.

= 2.0.1 =
Fixes the saving shown on the Suggestions page.

= 2.0.0 =
New administration with Simple and Advanced mode, a change log with Undo, Export and Import, new quick and frontend panels, and network rules on multisite. Your existing rules keep working. Back up the database and try it on staging first.

= 1.4.6 =
Security update: hidden plugins can no longer be deactivated by activating another plugin, anonymous admin requests no longer write samples, and login, upload and update requests always load every plugin. Also fixes error 500 when saving with WooCommerce blocked.

= 1.4.4 =
Fixes WooCommerce screens (for example the order list returning error 500) when WooCommerce had a Defer rule: plugins that other plugins depend on are no longer deferred. Rule changes made outside the settings page now apply at once.

= 1.4.3 =
Fixes a lock-out: Whitelist or Blacklist mode for AJAX, REST, WP-Cron or WP-CLI could unload ALTOS itself or WooCommerce under an allowed WooCommerce extension, breaking AJAX and REST requests. Recommended for everyone using request-type rules.

= 1.4.2 =
Fixes a fatal error for visitors when Asset Audit was enabled and a theme or plugin registered a style or script without a source URL. Recommended for everyone using the Frontend Optimizer.

= 1.4.1 =
New: Conditional Rules (do not load a plugin on mobile or desktop devices, or for specific users). Fixes the active_plugins guard (hidden plugins could be deactivated during a filtered request), applies frontend rules to network-activated plugins, caches the dependency map.

= 1.4.0 =
Security and compatibility release: skipped update checks no longer hide updates, frontend plugin rules now really apply to visitors, signed safe-mode cookie, PHP 7.4 compatibility restored, WordPress 7.1 tested. The side panel now opens from the toolbar submenu.

= 1.3.9 =
Tested with WordPress 7.0. No code changes.

= 1.3.8 =
Adds an explicit consent step before installing the loader file into `wp-content/mu-plugins/`. After upgrading, look for the admin notice and click "Install loader file" to keep per-screen filtering active.

= 1.3.7 =
First release published on WordPress.org. Plugin renamed to "ALTOS" (slug `altos`). Adds full translations for cs/sk/pl/de/fr/es. Recommended for all installations.

= 1.3.5 =
Bugfix release: fixes MU-plugin creation failure on Windows, self-healing MU-loader, and WP 6.7+ early translation warning.

= 1.3.2 =
Maintenance and hardening release.

= 1.2.0 =
Major update – back up your database before upgrading and test on staging first.

== Privacy ==

ALTOS stores all of its data in your own WordPress installation:

* Rules and configuration are stored in the WordPress options table.
* Performance sampling data is stored in a plugin-owned custom table (`{prefix}sapm_sampling_data`) with 30-day retention. Daily per-plugin totals for the Performance page are stored in `{prefix}altos_perf_daily`.
* The change log is stored in `{prefix}altos_change_log` and kept for 90 days. Each entry records the setting that changed, the old and new value (secret keys are left out), the source and the user ID of the administrator who made it.
* Each user's interface mode and color scheme are stored as user meta.
* No personal data about visitors is collected. With frontend Performance sampling on, ALTOS adds the time of each plugin on a sampled page view to the daily totals of its page type, without the address, IP address or any cookie of the visitor.

The plugin does not transmit any data to external services and does not contact any external endpoints other than throttling WordPress's existing `api.wordpress.org` update checks when the (opt-in) Update Optimizer is enabled.
