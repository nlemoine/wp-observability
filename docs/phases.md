# Phases

Phases are `Internal` children of the root span, recorded on every request, exported or not. They form one chain from `REQUEST_TIME_FLOAT`, where the root span starts, each phase starting where the previous one ended.

Boot the package from `wp-config.php`, before `wp-settings.php`: booted from a plugin, it records only `wp.shutdown`, no sub-phase and no drop-in span.

## The trunk

Each trunk phase ends with the last action it lists; `wp.bootstrap` ends right before the first must-use plugin loads.

| Phase | Covers |
|---|---|
| `wp.bootstrap` | Everything before the first plugin: the web server and PHP until the script runs, the autoloader, `wp-config.php` (and WP-CLI's startup), the core files, the database and object cache connections, the multisite site lookup. |
| `wp.plugins` | Must-use, network and regular plugins, `pluggable.php`, the `muplugins_loaded` and `plugins_loaded` callbacks. |
| `wp.theme` | `setup_theme`, the theme's `functions.php`, `after_setup_theme`. |
| `wp.init` | The current user and the `init` callbacks. |
| `wp.loaded` | The multisite site check, then the `wp_loaded` callbacks. |

## Phases of each context

| Context | Phases after `wp.loaded` |
|---|---|
| `front` | `wp.main` until the end of the `wp` action (request parsing, main query), then `wp.template`: redirects, the template loader and the page. |
| `rest` | `wp.main`, `wp.rest.init` (route registration), then `wp.rest`: authentication, dispatch and the response. |
| `admin` screens | `wp.admin.menu` (admin includes, `auth_redirect()`, the menu), `wp.admin.init` until the end of `admin_init`, then `wp.admin.screen`. |
| `admin-post.php`, `ajax` | `wp.admin.init`, then `wp.admin-post` or `wp.ajax`. |
| `cron`, `login`, `xmlrpc` | `wp.cron`, `wp.login`, `wp.xmlrpc`. |
| `wpcli` | None: `wp.cli` covers the command ([WP-CLI](wp-cli.md)). |

Then `wp.shutdown` runs from the `shutdown` action to the end of the root span: the `shutdown` callbacks, `wp_cache_close()` and the shutdown functions plugins registered. The export runs after it.

Some time after `wp.loaded` stays root time, in no phase: a request that stops before its first context phase (an admin redirect of a logged-out visitor), front scripts that never call `wp()` (`wp-comments-post.php`), and the time around a WP-CLI command.

A phase cut by an `exit` (a redirect, `wp_die()`, a page-cache hit) runs to the shutdown, or to the end of the request when the `shutdown` action never fires. It then looks like a slow phase: check the status code and the spans inside it.

With `ALTERNATE_WP_CRON`, WordPress runs the cron events inside `wp_loaded` and stops there: `wp.loaded` holds the events and their `cron.{hook}` spans and runs to the shutdown, and `wp.context` is `cron` on what started as a front request.

## Sub-phases

A sub-phase covers part of a phase between two core hooks. It is recorded on every request, takes no place in the spans limit, and adopts the detail spans inside it: the main query's `SELECT` is a child of `wp.query`.

| Sub-phase | Inside | Covers |
|---|---|---|
| `wp.plugins_loaded` | `wp.plugins`, or `wp.cli` under a WP-CLI command that loads WordPress itself (`wp eval`, `wp eval-file`, see [WP-CLI](wp-cli.md)) | The `plugins_loaded` action. |
| `wp.query` | `wp.main` | `WP::query_posts()`: the main query, and what plugins run on its hooks. |
| `wp.template_redirect` | `wp.template` | The `template_redirect` action: canonical and plugin redirects, access checks. |
| `wp.template_include` | `wp.template` | Template resolution, up to the end of the `template_include` filter. The `include` of the template file comes after, in `wp.template`. |

A sub-phase cut by an exit runs to the shutdown like its phase. `wp.template_include` is left out on feeds, `robots.txt`, trackbacks and `HEAD` requests. A theme that renders the page inside the `template_include` filter (Sage 9 does) puts the page in `wp.template_include`.

## Work spans

- `wp.rest.dispatch`: one per REST dispatch (served requests, block-editor preloads, `_embed`, batch sub-requests), with `http.route` and `http.request.method`. A dispatch answering 500 or more, internal ones included (a `WP_Error` without a status counts), gets the `Error` status, the message as description through the [message rule](errors.md#what-leaves-the-host), `http.response.status_code`, and `error.type`: the error's code if it looks like an identifier, else `_OTHER`, or the status for a response object. With the `rest` [log channel](log-channels.md#rest) on, it is also a log record.
- `cron.{hook}`: one per cron event `wp-cron.php` or `wp cron event run` runs, with `wp.cron.hook`.
- `wp.cli` under WP-CLI.

A work span is a child of the phase open when it starts, or of the work span it started in (batch sub-requests). One started in `wp.bootstrap`, in root time, or in `wp.admin.menu` or `wp.login` is a child of the root span.

## Drop-in spans

On an exported trace, `advanced-cache.php` and `object-cache.php` each get a span named after the file under `wp.bootstrap`, covering the file load only (most object caches connect later, still in `wp.bootstrap`). They take a place in the spans limit but are never dropped for being short.

A page-cache hit served from `advanced-cache.php` exits before any plugin loads. Its trace holds the root span, named after the method alone (`GET`), and `wp.bootstrap` running to the end with the `advanced-cache.php` span inside: no other phase, no `wp.shutdown`, no root counters, no Server-Timing header. A miss shows a short `advanced-cache.php` span followed by the whole chain.
