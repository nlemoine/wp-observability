# Detail spans

What each measure costs decides when it is taken:

| Measure | When |
|---|---|
| Phases, name, status, `wp.db.num_queries`, `wp.object_cache.hits`, `wp.object_cache.misses`, `php.memory.peak_bytes` | every request |
| HTTP, plugin load, drop-in, theme and block spans, your own spans | every exported trace |
| SQL spans | a fraction of exported traces: `withSqlQueriesSampleRate()`, 0 by default |

"Exported" means sampled, not "sent somewhere": with `OTEL_TRACES_EXPORTER=none` or no endpoint, a sampled trace still records and pays for its detail spans.

## SQL spans

WordPress times queries only under `SAVEQUERIES`, which builds a backtrace summary for every query and keeps them all in memory until the request ends: a few tens of microseconds per query, WordPress's part included. On a request drawn for SQL detail, `boot()` defines `SAVEQUERIES` as `true` unless it is already defined (the [SQL metric](metrics.md#sql-query-durations) defines it on every request served over HTTP). `define('SAVEQUERIES', false);` above the boot call in `wp-config.php` turns SQL spans and the SQL metric off; below it, it comes too late (PHP warns and the package's `true` stays).

```php
$bootstrap = Bootstrap::fromEnvironment()
    ->withHttpClient($client)
    ->withSqlQueriesSampleRate(0.05)   // 5% of exported traces carry their SQL queries
    ->withSpansLimit(1000);            // the default
```

Under WP-CLI, `$wpdb->queries` grows until the command ends, so a long command drawn for SQL detail can run out of memory unless it resets that array (Action Scheduler and the WP-CLI importers do). Choose the rate per context, for example `defined('WP_CLI') ? 0.0 : 0.05`.

A SQL span is named after its operations and tables (`SELECT wp_posts wp_postmeta`) and carries the query text with every literal replaced by `?`. A failed query carries the MySQL error number, never the message; the `db` [log channel](log-channels.md#db) records failed queries with the message, on every request.

- A database drop-in that never calls `wpdb::log_query()` gives no SQL span and no SQL metric (`wp.db.num_queries` stays right): HyperDB, and the SQLite Database Integration plugin (Playground, Studio) before 2.2.0. From 2.2.0, its SQL spans carry `db.system.name` `other_sql`.
- A value a plugin left unquoted in its SQL looks like a column name and is exported as written (`wpdb::prepare()` leaves `%1$s` unquoted).
- The sanitizer assumes backslash escapes, as WordPress does. With `NO_BACKSLASH_ESCAPES` in the server's `sql_mode`, a value ending with a backslash can expose the literal after it: keep the SQL rate at 0 and the SQL metric off there.
- On a `big5`, `cp932`, `gb18030`, `gbk` or `sjis` connection, SQL spans carry no query text and are named `mysql`.
- Table names are part of the span name: each multisite site's tables (`SELECT wp_2_posts`) and temporary tables with a random suffix give their own names.

## HTTP spans

One `Client` span per call of the WordPress HTTP API, named after the method and the host (`GET api.wordpress.org`), or the method alone when the URL has no host. It carries the status code, an error status for a `WP_Error` or a 4xx/5xx response, and the URL with credentials and query-string values replaced by `REDACTED` (parameter names are kept). The path is kept, so a secret in a path (a Slack webhook, a Telegram bot token) is exported. Its id is the span id the call's [`traceparent`](propagation.md) carries.

A request intercepted on `pre_http_request` gets no span, nor do calls that bypass the WordPress HTTP API (Guzzle, `curl_*`): wrap them in [`trace()`](instrumentation.md). The `http` [log channel](log-channels.md#http) records failed calls on every request. With [metrics](metrics.md#what-is-sent) on, calls of requests served over HTTP (not WP-CLI runs) are also measured as `http.client.request.duration`, with the span's duration when there is one.

## Plugin load spans

One span per plugin load of 1 ms or more, named after the plugin file (`woocommerce/woocommerce.php`). Shorter loads are counted in `wp.plugin.dropped_spans_count` and their time summed in `wp.plugin.dropped_spans_duration_ms`; `withSpanMinDuration(0.0, 'plugin')` keeps them all ([Minimum duration](#minimum-duration)). A loader that fires `mu_plugin_loaded` for what it loads (WP Starter's) gives each its own span.

## Attribution and placement

SQL and HTTP spans carry the component that caused them: `wp.component.type` (`plugin`, `mu-plugin`, `theme`, `dropin` or `core`), `wp.component.name` (the plugin or theme directory, or the file), and the caller (`code.function.name`, `code.file.path` relative to the install, `code.line.number`). As in Query Monitor, the first plugin in the backtrace wins, then the theme, a drop-in, core.

Composer vendor directories are never a component: a library called by a theme is attributed to the theme. A symlinked must-use plugin or theme directory is not recognized, and its calls go to the code further up the stack, often core.

Every detail span lands under the span that contains it in time: a query run while WooCommerce loads is under WooCommerce's load span.

## Spans limit

One trace holds at most `withSpansLimit()` detail spans, your own included. Phases, sub-phases, work spans and the first `wp.head` and `wp.footer` never count. Past the limit the root span carries a count per type: `wp.db.dropped_spans_count`, and the same for `http`, `plugin`, `dropin`, `theme`, `block`, `custom` and `otel`. Your own spans past their [4 MiB size budget](instrumentation.md) are counted there too.

For queries and plugin loads the root span also carries the time the refused spans took, in milliseconds: `wp.db.dropped_spans_duration_ms` and `wp.plugin.dropped_spans_duration_ms`, whether the limit or the [minimum duration](#minimum-duration) refused them. A query or a plugin load never contains another one, so this is time the trace does not show. The other types have no such attribute: theme, block and your own spans nest, so a refused container and the refused spans inside it would be counted twice, and HTTP and drop-in spans are refused before they are timed. A query the limit refuses is counted, not timed, when it failed or when its measure is negative (the clock stepped back during the query).

HTTP spans take their place when the call starts. Theme and block spans take theirs when they end, so near the limit inner spans are kept and their containers (template parts, `core/post-content`) refused.

## Minimum duration

`withSpanMinDuration()` drops detail spans shorter than a minimum in milliseconds, like Elastic APM's `span_min_duration`. Without a type it applies to every type; with one, to `db`, `plugin`, `theme`, `block`, `custom` or `otel`.

```php
$bootstrap = Bootstrap::fromEnvironment()
    ->withSpanMinDuration(0.5)            // every type: 0.5 ms
    ->withSpanMinDuration(5.0, 'db');     // SQL: 5 ms
```

A type's minimum is its own value, else the value without a type, else its default: 1 ms for `plugin`, `block` and `otel`, 0 for the others. A shorter span is not created: its children go to the next container, and it is counted in its type's dropped count. A `db` minimum hides N+1 patterns: only the dropped count, `wp.db.dropped_spans_duration_ms` and `wp.db.num_queries` still show them.

Always kept: phases, sub-phases, work spans, the first `wp.head` and `wp.footer`, drop-in and HTTP spans, failed SQL queries, and your spans with an error status or an exception event.

## Theme spans

A theme span times a unit WordPress brackets with a start and an end hook, wherever it renders (pages, feeds, REST responses, WP-CLI, cron), callbacks on those hooks included.

| Span | Unit | Attributes |
|---|---|---|
| `wp.head`, `wp.footer` | the `wp_head`, `wp_footer` actions | |
| `wp.template_part` | a file loaded through `load_template()` (`get_header()`, `get_template_part()`, …) | `code.file.path`, `wp.component.*` |
| `wp.loop` | a `WP_Query` loop, `loop_start` to `loop_end` | `wp.query.main`, `wp.query.post_count` |
| `wp.content` | one `the_content` filter | `wp.post_id`, `wp.post_type` of the current post |
| `wp.excerpt` | one excerpt WordPress generates | `wp.post_id`, `wp.post_type` |
| `wp.sidebar` | a widget area that has widgets | `wp.sidebar.id` |
| `wp.menu` | a classic menu (`wp_nav_menu()`) | `wp.menu.location`, `wp.menu.id` |

On a classic theme the header file holds `wp.head` and the footer file `wp.footer`, with the main `wp.loop` between. A block theme renders its block tree before `wp_head`: its loops, contents and block spans come before `wp.head`, and almost nothing sits between `wp.head` and `wp.footer`.

Not timed (their time stays in the unit around them): comments, the search form, single widgets, `embed_head` / `embed_footer`, and the main template file (`single.php`, in `wp.template`). A unit that never reaches its end hook has no span: after an `exit` or a caught exception, or a `wp_nav_menu()` that leaves early (most often a theme location with no menu, drawn by the `wp_page_menu()` fallback).

## Block spans

A block span times one render of a dynamic block, one with a PHP render callback (`core/template-part`, `core/navigation`, `core/query`, `core/post-content`, most WooCommerce blocks): the whole `WP_Block::render()`, inner blocks included. Static blocks (`core/paragraph`, `core/group`) get no span. Every render counts: each navigation link, each post of a query loop.

| Attribute | Value |
|---|---|
| `wp.block.name` | the block name, also the span name |
| `wp.template_part.slug` | for `core/template-part`, its `slug` (`header`) |
| `code.file.path`, `wp.component.*` | `core` for a core block; otherwise the file of the render callback (an object's class, a `block.json` render file) |

Core blocks are attributed to core even when a plugin wraps their callback. A shared callback points at the library that declares it: blocks defined through ACF point at ACF. A block served from a `pre_render_block` cache gets no span.

Block spans have a 1 ms minimum by default, so most renders are only counted; `withSpanMinDuration(0.0, 'block')` keeps them all. Each render costs a microsecond or two.
