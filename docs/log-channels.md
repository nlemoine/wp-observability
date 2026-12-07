# Log channels

WordPress reports many failures without a PHP error: a mail it cannot send, an outgoing call that times out, a failed query, a cron event it cannot reschedule. The [error handlers](errors.md) never see them. Log channels turn them into [log records](logs.md), one channel per WordPress subsystem, each turned on by name:

```php
use n5s\WpObservability\Bootstrap;
use n5s\WpObservability\Logs\Channel;

$tracer = Bootstrap::fromEnvironment()
    // other with*() calls
    ->withLogChannels(Channel::Db, Channel::Http, Channel::Mail)
    ->boot();
```

Every channel is off by default, and nothing listens for a channel that is off. `->withLogChannels(...Channel::cases())` turns on every channel, including those a later version adds. A second call replaces the first; a call without a channel turns them all off.

The records leave with the request's other records, whether its trace is exported or not, from every kind of request: a page, a REST request, `wp-cron.php`, a WP-CLI command (see [WP-CLI](wp-cli.md#limits) for the differences in a run). No PHP error is raised, so other error handlers do not see them and `error_reporting` plays no part. Without a logs endpoint, or with `OTEL_LOGS_EXPORTER=none`, the channels record nothing, unless a [log record processor](instrumentation.md#a-consumer-of-your-own) of yours receives the records.

## The channels

| Channel | Recorded | Severity |
|---|---|---|
| `db` | a query that fails; a database connection that cannot be made or was lost | `error`; `critical` |
| `http` | an outgoing call that fails, or that gets a 5xx or a 4xx | `error`; `warning` for a 4xx |
| `mail` | a mail `wp_mail()` could not send | `error` |
| `cron` | an event `wp-cron.php` could not reschedule or unschedule | `error` |
| `rest` | a REST dispatch that answers 500 or more | `error` |
| `update` | an automatic update of core, a plugin, a theme or a translation that failed | `error` |

Below, "Same failure" lists what two failures share to count as [repeats](#repeats-and-the-limit).

### `db`

Failed queries are read once, at the end of the request, from `$EZSQL_ERROR` (the list behind the "WordPress database error" lines of the error log). WordPress fires no hook for a failed query, so the channel adds no cost per query and does not turn on `SAVEQUERIES`. A request reads the first 100 failed queries; the others count as [dropped](#repeats-and-the-limit).

- Body: WordPress's line with the statement sanitized, `WordPress database error Table 'shop.wp_orders' doesn't exist for query SELECT * FROM wp_orders WHERE id = ?`.
- Attributes: `db.system.name`, `db.namespace`, and the statement as on a [SQL span](detail-spans.md#sql-spans): `db.query.text` with every literal replaced by `?`, `db.query.summary`, `db.operation.name`, `db.collection.name`. No `error.type` and no MySQL error number, which WordPress does not keep (the SQL span and the SQL metric have it).
- Same failure: the sanitized statement, so a loop of inserts that differ by their values is one record with its count.
- The record is dated at the end of the request, carries the root span's id and names no calling code: it says which request failed, not when.
- A query whose caller silenced errors (`$wpdb->suppress_errors()`) is recorded too. A write `wpdb` refuses before it reaches MySQL (invalid characters for the column, a value too long) leaves no trace in WordPress and gives no record.

A connection that cannot be made, or was lost, is one `critical` record. The channel sees it even when the request dies before any plugin loads (WordPress's "Error establishing a database connection" page or your `db-error.php` drop-in), since the package boots from `wp-config.php` and still ends the request.

- Body: `Error establishing a database connection: Connection refused`, MySQL's text for the last attempt.
- Attributes: `error.type` and `db.response.status_code`, the connection's error number (`2002`), as a SQL span writes it. Without a number (a database WordPress could not select), `error.type` is WordPress's code (`db_select_fail`). `server.address` and `server.port`, when WordPress got far enough to hold them.
- Under `WP_DEBUG`, WordPress connects without silencing PHP: a refused connection is also a PHP warning, captured as an [error](errors.md). One cause, two records.

With a `db.php` drop-in that is not MySQL (SQLite Database Integration), a failed query's record has no text (the drop-in writes the statement, its values and a backtrace where MySQL writes its message), and there is no connection record.

### `http`

A call through the WordPress HTTP API fails when it gets no answer (a `WP_Error`: a timeout, a refused connection, an unknown host, a URL WordPress refuses) or a 5xx, at `error`, or a 4xx, at `warning`: the test of the [HTTP span](detail-spans.md#http-spans) and the client metric. As in Query Monitor, `http_request_not_executed` (refused by `WP_HTTP_BLOCK_EXTERNAL`) and `airplane_mode_enabled` are left out. A call without a status (a non-blocking call, the WP-Cron spawn) is no failure: its outcome is unknown. Guzzle or `curl_*` calls are not seen.

- Body: `cURL error 28: Operation timed out after 5001 milliseconds: GET api.example.com`, or `503 Service Unavailable: POST api.example.com`: the error's message, or the status code and reason phrase, then the method and host.
- Attributes: `http.request.method`, `server.address`, `server.port`, `url.full`, `http.response.status_code` when there was an answer, and `error.type` (the `WP_Error` code or the status code), as on the HTTP span; `wp.component.*` and `code.*` for the calling code.
- Same failure: method, server and `error.type`, so a job that fails 300 times against one API is one record with `log_count: 300`.
- The record carries the id of the call's span on an exported trace, else (an unsampled request, the spans limit reached) the id of the span open at the call.

### `mail`

Each `wp_mail_failed`, the action `wp_mail()` fires when PHPMailer refuses or cannot send a mail. A plugin that replaces `wp_mail()` may not fire it.

- Body: `wp_mail_failed: Could not instantiate mail function.`, the error's code and PHPMailer's message.
- Attributes: `error.type`, and the `wp.component.*` and `code.*` of the code that called `wp_mail()`, so the record says which plugin's mail failed.
- Same failure: code and message.

### `cron`

The two errors `wp-cron.php` hits before it runs an event: it could not reschedule a recurring event (its schedule is no longer registered, the cron option could not be saved), or could not unschedule it. WordPress also writes them to the error log. Only `wp-cron.php` is heard: events run by `wp cron event run`, Cavalcade or Action Scheduler's runner give nothing.

- Body: WordPress's line, `Cron reschedule event error for hook: my_plugin_sync, Error code: invalid_schedule, Error message: Event schedule does not exist.` (or `Cron unschedule event error …`).
- Attributes: `error.type` and `wp.cron.hook`.
- Same failure: which of the two, the hook and the code. The event's span is not open yet, so the record carries the root span's id.

### `rest`

A matched route whose answer has a status of 500 or more, the status WordPress sends (a `WP_Error` whose data names no status is a 500, by WordPress's rule). Served requests, internal dispatches (`rest_do_request()`, block-editor preloads) and each request of a batch are covered. A 5xx answered before the route runs (an authentication error, a `rest_pre_dispatch` short-circuit) gives no record; the root span's status still shows a served one.

- Body: `my_plugin_failed: The order could not be saved.`, the error's code and first message, or the status alone for a response object.
- Attributes: `http.request.method`, `http.route` (the registered route, never the requested path), `http.response.status_code`, `error.type`.
- Same failure: method, route and `error.type`. The record carries the id of the `wp.rest.dispatch` span, which has the `Error` status ([Work spans](phases.md#work-spans)).

### `update`

Each failed result of an automatic update (core, a plugin, a theme, a translation), read when the automatic updater has finished. A failure is what WordPress's upgraders call one: an error, or an empty result. Installs and updates run from the admin screens or WP-CLI are not recorded.

A package that could not be downloaded or unpacked, or files that could not be written, usually leave an empty result: WordPress keeps the reason only in its failure e-mail and in the updater's messages (which also hold the download URL and are never read). The record then has `error.type` `_OTHER` and no message; the component says what failed. A failed core update, a plugin update rolled back after a fatal error, or an error a plugin returns from an upgrader filter keep their code and message.

- Body: `_OTHER` without a reason, `download_failed: Download failed.` for a core update, `plugin_update_fatal_error_rollback_successful: The update for 'my-plugin' contained a fatal error. The previously installed version has been restored.` for a plugin rolled back.
- Attributes: `error.type`, `wp.component.type` and `wp.component.name`: the plugin by its slug, the theme by its directory, core without a name; a translation as the plugin, theme or core it belongs to.
- Same failure: type, slug and code. The record carries the span of the `wp_maybe_auto_update` cron event, where the updater runs.

## How a record looks

- Its instrumentation scope is the channel's name, without a version: the scope a [Monolog handler](logs.md#the-monolog-handler) record from a Monolog channel of that name also has. `error.type` and the body tell them apart.
- Its severity text is the PSR-3 level: `warning`, `error`, `critical` ([Severity text](logs.md#severity-text)).
- It has no event name, no `exception.*` attribute, and adds no `exception` event to a span: it is a log line, not an exception. A backend whose error view lists exceptions does not show it; the span of a failed call, query or REST dispatch still has its error status.
- Its attributes are the channel's, `log_count` when the failure repeated, then its request's, as for [every record](logs.md#export). An `http` or `rest` record has its own `http.request.method`, so it gets none of the request's method, path and route: a filter on method or route matches the failed operation. `wp.transaction.name` and `wp.context` still name the request.
- `error.type`, on every record but a failed query's, is the `WP_Error` code when it looks like an identifier (letters, digits, `_`, `.` and `-`, 255 characters at most), else `_OTHER`: a code built from a sentence or a URL leaves nothing of it. A status code stays as its digits. The HTTP and REST spans name their error by the same rule.
- Its time is the first occurrence's.

## Repeats and the limit

A failure seen again in the same request is counted on its first record, as `log_count`. A request records 100 distinct failures at most, all channels together, counted apart from the [captured errors](errors.md#one-record-per-distinct-error) so neither starves the other. Failures past the limit are counted and dropped, and one line at the end of the request, through your logger, says how many:

```text
[wp-observability] Log channels: 25 failure(s) not recorded, repeats included, once 100 distinct failures were kept.
```

Under WP-CLI the limit holds for the whole run, and the records leave when the command ends ([WP-CLI](wp-cli.md#limits)).

## What leaves the host

| Channel | Leaves | Never read |
|---|---|---|
| `db` | the statement with every literal replaced; the database's name and host; MySQL's text | the statement's values |
| `http` | method, host, port, status; the URL with its credentials and query values redacted and its fragment kept, as on the span; the error's code and message | the request's headers, body and cookies; the response's headers and body |
| `mail` | the error's code and PHPMailer's text; the calling code's file and function | the recipients, subject, body, headers and attachments |
| `cron` | the hook's name; the error's code and WordPress's sentence | the event's arguments and schedule |
| `rest` | method, registered route, status; the error's code and message | the request's parameters, the error's data |
| `update` | the type and slug; the error's code and WordPress's sentence | the error's data (paths, URLs), the upgrade messages |

Every message goes through the [message rule](errors.md#what-leaves-the-host). That rule removes a URL's fragment from messages only: `url.full` keeps it (`#access_token=…`), as on the HTTP span. `withExceptionMessages(false)` removes the messages, and a body keeps its fixed part (`wp_mail_failed`, `http_request_failed: GET api.example.com`, `503: GET api.example.com`, `WordPress database error for query SELECT …`).

Two library texts may quote data, and leave as written apart from the message rule:

- MySQL's: `Duplicate entry 'bob@example.com' for key 'user_email'`, or the part of the statement a syntax error quotes, values included. They also name the database user and the web host's address as MySQL sees it: `Access denied for user 'wordpress'@'192.168.172.7' (using password: YES)` on a connection record, `CREATE command denied to user 'wordpress'@'192.168.172.7' for table 'x'` on a query's. WordPress's sentence for a database it cannot select names the user too.
- PHPMailer's: `SMTP Error: The following recipients failed: bob@example.com`.

If that data must not leave, turn messages off, or leave the `db` and `mail` channels off.
