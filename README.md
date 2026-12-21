<p align="center">
  <a href="https://wordpress.org/plugins/altos/"><img src=".wordpress-org/banner-1544x500.png" alt="ALTOS, a WordPress plugin that loads only the plugins each screen needs"></a>
</p>

# ALTOS

Choose which plugins load on each WordPress admin screen and each frontend page type, and see what it saves. Suggestions come from real measurements.

[![Version on WordPress.org](https://img.shields.io/wordpress/plugin/v/altos?label=WordPress.org)](https://wordpress.org/plugins/altos/)
[![Tested up to](https://img.shields.io/wordpress/plugin/tested/altos)](https://wordpress.org/plugins/altos/)
[![Required PHP version](https://img.shields.io/wordpress/plugin/required-php/altos)](https://wordpress.org/plugins/altos/)
[![License: GPLv2 or later](https://img.shields.io/badge/license-GPLv2%20or%20later-green.svg)](LICENSE)

> [!IMPORTANT]
> **ALTOS is distributed on WordPress.org: [wordpress.org/plugins/altos](https://wordpress.org/plugins/altos/)**
>
> Install it from there and WordPress keeps it updated. Every version is released on WordPress.org first. This repository is a mirror of the released source code and follows afterwards.
>
> ALTOS was previously called **Smart Admin Plugin Manager**. If you still use version 1.3.6 or older, see [Moving from Smart Admin Plugin Manager](#moving-from-smart-admin-plugin-manager).

## Video

https://github.com/user-attachments/assets/383eaf93-2f8e-4128-ba4c-a20b5cbabfb1

The 54-second demo blocks plugins on one admin screen by hand, then lets an AI assistant prepare a change that is applied only after approval. [Download the video in Full HD with sound](https://github.com/ffscz/altos/raw/main/media/altos-demo.mp4) (MP4, 7.6 MB).

## Installation

1. In the WordPress admin, open **Plugins > Add New Plugin** and search for **ALTOS**.
2. Install and activate it.
3. Open **ALTOS > Overview** and follow the setup steps.

With WP-CLI:

```
wp plugin install altos --activate
```

Requires WordPress 6.0 and PHP 7.4 or newer.

## What it does

Most WordPress sites have dozens of active plugins, but a given page needs only a few of them. The rest load anyway and cost memory, database queries and response time on every request.

A plugin that ALTOS blocks on a screen is not loaded there at all, and it stays active everywhere else. Nothing is deactivated. A small must-use loader file runs before WordPress loads the regular plugins, so admin menus, plugin dependencies and the safety guards stay in place.

- **Admin screens:** Enable, Block, Default or Defer for each plugin, per screen, per group or globally.
- **Frontend:** rules by page type. With the WooCommerce protection (on by default), cart, checkout and account pages load everything.
- **Request types:** separate rules for AJAX, REST API, WP-Cron and WP-CLI.
- **Conditions:** rules by device, visitor, role or administrator.
- **Assets:** dequeue, defer or async single CSS and JavaScript files per page type.
- **Suggestions:** recommendations with evidence, confidence and the estimated saving. They are never applied automatically.
- **Safety:** change log with Undo, safe mode, a one-time emergency link and a dependency check.
- **AI assistants:** abilities for the WordPress Abilities API and MCP. Every change is previewed first.

The full description and the FAQ are on [WordPress.org](https://wordpress.org/plugins/altos/).

## Screenshots

| | |
|---|---|
| [![Overview page](.wordpress-org/screenshot-1.png)](.wordpress-org/screenshot-1.png)<br>**Overview:** load time, plugins loaded, queries, memory and recent changes with Undo. | [![Admin screens page](.wordpress-org/screenshot-2.png)](.wordpress-org/screenshot-2.png)<br>**Admin screens:** a screen tree and a rule table with the cost of each plugin. |
| [![Frontend page](.wordpress-org/screenshot-3.png)](.wordpress-org/screenshot-3.png)<br>**Frontend:** a matrix of plugins by page type. | [![Request types page](.wordpress-org/screenshot-4.png)](.wordpress-org/screenshot-4.png)<br>**Request types:** rules for AJAX, REST API, WP-Cron and WP-CLI. |
| [![Suggestions page](.wordpress-org/screenshot-5.png)](.wordpress-org/screenshot-5.png)<br>**Suggestions:** confidence, evidence and the estimated saving. | [![Performance page](.wordpress-org/screenshot-6.png)](.wordpress-org/screenshot-6.png)<br>**Performance:** daily load time and plugins with time, queries and memory. |
| [![Dependencies page](.wordpress-org/screenshot-7.png)](.wordpress-org/screenshot-7.png)<br>**Dependencies and safety:** safety check, protected plugins and the dependency map. | [![Quick panel](.wordpress-org/screenshot-8.png)](.wordpress-org/screenshot-8.png)<br>**Quick panel:** change the rules of the current admin screen. |
| [![Overview in dark mode](.wordpress-org/screenshot-9.png)](.wordpress-org/screenshot-9.png)<br>**Dark mode** of the Overview. | [![Simple mode](.wordpress-org/screenshot-10.png)](.wordpress-org/screenshot-10.png)<br>**Simple mode:** three switches and safe suggestions in plain words. |

## Moving from Smart Admin Plugin Manager

Versions up to 1.3.6 were released here as Smart Admin Plugin Manager. They do not update to ALTOS by themselves. ALTOS reads the same settings, so your rules stay.

> [!WARNING]
> Do not remove the old plugin with the **Delete** link in WordPress. Its uninstall routine deletes the settings that ALTOS now uses, including your rules.

1. Back up the database.
2. Deactivate **Smart Admin Plugin Manager**. The two plugins cannot be active at the same time.
3. Install and activate **ALTOS** from WordPress.org and check your rules on the Admin screens page.
4. Follow the notice in ALTOS to install its loader file.
5. Remove only the files of the old plugin: delete the folder `wp-content/plugins/smart-admin-plugin-manager` over FTP, or run `wp plugin delete smart-admin-plugin-manager`.

## Support

Please ask questions and report problems in the [support forum on WordPress.org](https://wordpress.org/support/plugin/altos/).

## Changelog

See [CHANGELOG.md](CHANGELOG.md) or the [changelog on WordPress.org](https://wordpress.org/plugins/altos/#developers).

## License

ALTOS is released under the [GPLv2 or later](LICENSE). Made by [FFS.cz](https://ffs.cz).
