# Metrics

A metric is a number that describes many requests at once: requests per minute, how long a product page takes for 95 % of visitors, how often the object cache finds what it looks for. A trace tells the story of one request; metrics sum up all of them cheaply, and dashboards and alerts are built on them.

With `OTEL_METRICS_EXPORTER=otlp`, every request served over HTTP sends at its end ([What is sent](#what-is-sent)):

- its duration, peak memory, CPU time and three counts (object cache hits and misses, SQL queries), read from the ended root span;
- the duration of each outgoing call made through the WordPress HTTP API, from the same clock reads as the call's span;
- with [`withSqlQueriesMetrics()`](#sql-query-durations), the duration of each SQL query, as WordPress measures it for the query's SQL span.

So a metric and the span it describes never disagree. Your own code can add counters and histograms ([Metrics of your own code](#metrics-of-your-own-code)).

## What it costs

Metrics are off unless `OTEL_METRICS_EXPORTER=otlp` is set, although OpenTelemetry's default is `otlp`: updating the package does not turn them on. With metrics on, every request that reaches PHP makes one more HTTP request at its end, whether its trace is exported or not.

- Under PHP-FPM and LiteSpeed it leaves after the response, but the worker stays busy until it returns: short to a [Collector](collector.md) on the same host, a round trip on every request to a remote backend.
- Without a finish-request function (mod_php, CGI, `withFastcgiFinishRequest(false)`), the visitor waits for it on every page. There, turn metrics on only with a Collector on the same host.
- A site that samples one trace in ten and logs little goes from an export request every ten page views or so to one on every page view.
- A PHP session stays locked during it too ([End of request](end-of-request.md#end-of-request)).

With a [spool](spool.md), a request served over HTTP writes its points to the spool instead, and the drain sends one metrics request per window ([With a spool](#with-a-spool)).

Timing an outgoing call costs a few microseconds. SQL query durations cost more and have their own switch ([SQL query durations](#sql-query-durations)). With metrics off, nothing of them is built.

## Turning them on

```bash
OTEL_METRICS_EXPORTER=otlp
OTEL_EXPORTER_OTLP_ENDPOINT=http://127.0.0.1:4318
```

The metrics go to `OTEL_EXPORTER_OTLP_METRICS_ENDPOINT` as given, else to the generic endpoint with `/v1/metrics` appended, with the generic headers, timeout and compression unless their own variables are set ([Configuration](configuration.md#environment-variables)). With no valid metrics endpoint, no metric is sent and the boot logs this warning (unless it already warned about an endpoint without an HTTP client, or a client without an endpoint):

```
[wp-observability] OTEL_METRICS_EXPORTER=otlp is ignored: no valid metrics endpoint is set (OTEL_EXPORTER_OTLP_METRICS_ENDPOINT, or OTEL_EXPORTER_OTLP_ENDPOINT), so no metric is exported.
```

The metrics leave last, after the log records and the spans, in one request within the same [export timeout](end-of-request.md#the-export-timeout), and are retried like the others ([End of request](end-of-request.md#the-export)).

A WP-CLI run or a command-line PHP script (`php wp-cron.php`) sends none of the package's own metrics, only the [metrics of your own code](#metrics-of-your-own-code), in one request at its end ([Retries](end-of-request.md#retries)), or nothing if none was recorded. The missing-endpoint warning applies there too.

## SQL query durations

```php
$bootstrap = Bootstrap::fromEnvironment()
    ->withHttpClient($client)
    ->withSqlQueriesMetrics();
```

With it, every request served over HTTP sends one `db.client.operation.duration` measurement per SQL query, trace exported or not. Off by default: without it none is sent, even from a trace with [SQL spans](detail-spans.md#sql-spans).

Without `OTEL_METRICS_EXPORTER=otlp` it does nothing, defines nothing and logs nothing, so a `wp-config.php` shared by every environment can call it and let that variable decide. When metrics are asked for but cannot be exported, the boot logs, after the export's own warning:

```
[wp-observability] Bootstrap::withSqlQueriesMetrics() is ignored: no metric is exported (it needs a metrics endpoint and an HTTP client), so db.client.operation.duration is not sent and SAVEQUERIES is not defined for it.
```

WordPress times queries only under `SAVEQUERIES`, so `boot()` defines it as true on every request served over HTTP, unless it is already defined. A `define('SAVEQUERIES', …)` below the boot call comes too late: PHP warns that the constant is already defined and the package's value stays. Defined as false above the boot call, it gives no SQL metric and one warning:

```
[wp-observability] Bootstrap::withSqlQueriesMetrics() is ignored: SAVEQUERIES is defined as false, so WordPress logs no query and db.client.operation.duration is not sent.
```

What it costs:

- About ten microseconds per query, WordPress's part included, more for a long statement; only the package's part if the site already defines `SAVEQUERIES` as true. Around 1 % of a page of a hundred queries; less with a persistent object cache. About 600 bytes of metrics body per SQL series.
- WordPress keeps every query in `$wpdb->queries` until the request ends, about 1 KB of peak memory per query. A request of tens of thousands of queries (an import through admin-ajax, a batch in `wp-cron.php`) can reach `memory_limit` unless its code empties that array as it goes. The package leaves it alone, so Query Monitor and other readers keep working.
- `SAVEQUERIES` is site-wide: tools that follow it log queries too (wp-sentry adds each query's text as a breadcrumb by default).

For heavy requests, turn the switch on by context in `wp-config.php`; the metric then misses those requests:

```php
    ->withSqlQueriesMetrics(!defined('DOING_AJAX') && !defined('DOING_CRON'))
```

To check that every query is measured, compare over one window the count of `db.client.operation.duration` with the sum of `wp.db.queries`. They should match, the histogram counting a few more when code runs queries after the `shutdown` action. A zero count beside a nonzero `wp.db.queries` means WordPress logs no query: `SAVEQUERIES` is false, or a database drop-in never calls `wpdb::log_query()`, as HyperDB and the SQLite Database Integration plugin before 2.2.0 do ([SQL spans](detail-spans.md#sql-spans)). Leave the switch off with such a drop-in, and on a server whose `sql_mode` includes `NO_BACKSLASH_ESCAPES`, where a value ending with a backslash can put words of the next value in `db.query.summary`, as series of their own.

## Metrics of your own code

Your code can record numbers of its own: orders placed, mails sent, the duration of an import.

```php
use n5s\WpObservability\Observability;

$meter = Observability::get()->getMeter();

$meter->createCounter('shop.orders.placed', '{order}', 'Orders placed.')
    ->add(1, ['payment.method' => 'card']);

$meter->createHistogram('shop.import.duration', 's', 'Duration of a product import.', [1, 5, 15, 30, 60, 120, 300])
    ->record($seconds, ['source' => 'csv']);
```

A counter only goes up: `add()` takes zero or more. A histogram keeps a value's distribution: `record()` puts it in its bucket. There is no gauge and no up-down counter, since a PHP request knows nothing of the others. `createCounter()` and `createHistogram()` create the instrument at the first call and return it after, so chaining each time is fine. Code that cannot depend on the package uses the [two actions](instrumentation.md#metrics-through-actions), code written against the OpenTelemetry API the [bridge](opentelemetry.md#metrics).

- A name starts with a letter, then letters, digits, `_`, `.`, `-` or `/`, 255 characters at most, compared without case. A unit is ASCII, 63 characters at most. A description is cut at 1,023 bytes.
- A name is one instrument for the whole site, and its first definition is kept. A later call of the same kind may omit unit and boundaries; a different unit or different boundaries are ignored with one warning per name and request (boundaries compare as numbers: `[1, 5]` equals `[1.0, 5.0]`). Asked for as the other kind, a name gives an instrument that records nothing, and a failure is logged. Meters of the OpenTelemetry API each have their own instruments.
- A histogram without boundaries gets OpenTelemetry's defaults: 0, 5, 10, 25, 50, 75, 100, 250, 500, 750, 1,000, 2,500, 5,000, 7,500 and 10,000. Durations in seconds below 5 all fall in the first two buckets, so give boundaries for durations, once: changing them later resets whatever adds the points up.
- Attributes follow the rule of the [spans you record](instrumentation.md): the first 128 entries with a string key and a scalar or a list of one scalar type, texts cut at 2,000 bytes, statements and credentials dropped, URLs redacted. Each distinct combination of values is a series ([Cardinality](#cardinality)).
- The package adds nothing to your points: no `wp.context`, no transaction name, no code location.
- `isEnabled()` says whether an instrument records, so code can skip building what it would measure.

Recording happens only where metrics are exported (`OTEL_METRICS_EXPORTER=otlp`, a metrics endpoint and an HTTP client). Elsewhere, and before the boot, every call does nothing, mistakes included: a wrong name shows only where metrics are on.

Your points leave after the package's own, on every request whose metrics are exported, trace exported or not. A WP-CLI run or command-line script sends them at its end: killed before then, it loses them, and a long run sends one point per series. A measurement made after the package's last step (in a shutdown function registered by another one) is lost.

A refused name, unit or boundaries, a name taken by the other kind, and a negative, `NAN` or `INF` amount record nothing and are never thrown at your code, unless `withRethrow()` asks. The request's first package failure is logged through the `withLogger()` logger with its exception's class, message and place; later ones are counted in one summary line at the end:

```
[wp-observability] n5s\WpObservability\Exception\LogicException: Instrument "shop.orders.placed" already exists with another type, unit or bucket boundaries. in …/src/Metrics/Meter.php:…
```

An ignored definition is a warning, not a failure:

```
[wp-observability] Instrument "shop.import.duration" keeps its first definition (the unit "s", the bucket boundaries [1, 5, 15, 30, 60, 120, 300]): the other unit or bucket boundaries given later are ignored.
```

One request holds at most 2,000 attribute sets per instrument, and 4 MiB of estimated size (about 1 KiB per series or instrument) for all instruments and series, the package's own included. Past either bound, a measurement still counts, in the instrument's one point carrying only `otel.metric.overflow` = `true`, and new instruments are refused. Once the budget is spent, the request's own duration lands there too, without method, route, status or name.

Metrics count every request, while the [spans you record](instrumentation.md) are kept on exported traces only: their counts differ.

## What is sent

| Metric | Type, unit | Value | Attributes |
|---|---|---|---|
| `http.server.request.duration` | histogram, `s` | The root span's duration, in seconds | `http.request.method`, `url.scheme`, `http.response.status_code` (when PHP reported one), `http.route` (when a rewrite rule or a REST route matched), `error.type` (when an error ended the request: the exception's class or the level's constant, such as `E_ERROR`; else the status code for a 500 or above), `wp.context`, `wp.transaction.name` (the root span's name) |
| `php.memory.peak` | histogram, `By` | The request's `php.memory.peak_bytes`: the most memory PHP had taken from the system, in bytes, at the end of the `shutdown` action | `wp.context`, `wp.transaction.name` |
| `php.cpu.time` | histogram, `s` | The request's `php.cpu.time_ms`, in seconds: the user and system CPU time PHP used, from the package's boot to the end of the `shutdown` action | `wp.context`, `wp.transaction.name` |
| `wp.object_cache.hits` | counter, `{hit}` | The request's `wp.object_cache.hits` | `wp.context`, `wp.transaction.name` |
| `wp.object_cache.misses` | counter, `{miss}` | The request's `wp.object_cache.misses` | `wp.context`, `wp.transaction.name` |
| `wp.db.queries` | counter, `{query}` | The request's `wp.db.num_queries` | `wp.context`, `wp.transaction.name` |
| `http.client.request.duration` | histogram, `s` | The duration of one outgoing call, from the moment WordPress sends it, after the `pre_http_request` filter, to the response or the error | `http.request.method` (`_OTHER` for a method outside the known ones), `server.address` (the host, lowercased), `server.port` (from the URL, else 443 or 80), `http.response.status_code` (when a response came back), `error.type` (when the call failed: the `WP_Error` code, such as `http_request_failed`, else the status code from 400 up) |
| `db.client.operation.duration` | histogram, `s` | The duration WordPress measures for one SQL query, the same as its SQL span's; only with [`withSqlQueriesMetrics()`](#sql-query-durations) | `db.system.name` (`mysql` or `mariadb`; `other_sql` on a connection that is not MySQL's), `db.namespace` (the database name), `db.query.summary` (the operations and tables, such as `SELECT wp_posts`), `db.operation.name` (the first keyword, such as `SELECT`), `db.collection.name` (when the statement names one table), `db.response.status_code` and `error.type` (when the query failed: the MySQL error number, such as `1146`) |

Which requests:

- Every context served over HTTP: front, admin, ajax, REST, `wp-cron.php`, login, XML-RPC. Only requests that reach PHP: a page cache in a server module or a CDN hides its hits.
- Counters, peak memory and CPU time read the [root span](root-span.md#attributes) at the end of the `shutdown` action; a zero adds nothing. A request that never reaches it sends its duration only, such as a hit served by an `advanced-cache.php` drop-in, named after the method alone (`wp.transaction.name` `GET`).
- An `exit` or a fatal error inside another shutdown function stops the export: no metric, as no trace.
- Outgoing calls and SQL queries are measured on requests served over HTTP only, trace exported or not. In a WP-CLI run (cron through `wp cron event run`, for example) they have their spans and no metric. Spans are a sample and these metrics are not, so their counts differ.

Request duration: the OpenTelemetry HTTP server convention's fourteen bucket boundaries, 0.005, 0.01, 0.025, 0.05, 0.075, 0.1, 0.25, 0.5, 0.75, 1, 2.5, 5, 7.5 and 10 seconds. Per series, a histogram keeps the count, the sum, the extremes and the count per bucket. Its count is the request rate, and `http.response.status_code` and `error.type` give the errors: no separate request counter is sent. No path, host or query is an attribute.

Peak memory: nine boundaries, powers of two from 4 MiB to 1 GiB (4, 8, 16, 32, 64, 128, 256, 512 and 1,024 MiB); PHP takes memory in steps of 2 MiB. A value exactly on a boundary counts in the bucket that boundary closes. A request stopped by its `memory_limit` is measured before the package raises the limit for its last step, so its peak is at most the limit: one that filled a 128M limit counts in the bucket the 128 MiB boundary closes, one stopped by a single too-large allocation where its peak was, possibly far below. No status code or route, since memory does not depend on them.

CPU time: user plus system time as `getrusage()` reports it. A request waiting for the database, the object cache server or an outgoing call spends wall time but little CPU: beside the duration of the same request name, it tells a page that computes from one that waits. It has the duration's boundaries (one thread never uses more CPU time than the time that passed) and the peak memory's attributes. It excludes what ran before the boot (PHP's start, the top of `wp-config.php`), after the `shutdown` action (later shutdown functions, the export), and child processes. On a thread-safe PHP build (a threaded web server, FrankenPHP) `getrusage()` counts every thread, so none is written; nor where `getrusage()` is missing or disabled.

Outgoing calls: the request duration's boundaries.

- Every call through the WordPress HTTP API (`wp_remote_*()`, `wp_safe_remote_*()`, `WP_Http`) is counted; two calls with the same attributes are one point of count 2. Calls that bypass it (Guzzle, a PSR-18 client, `curl_*`) are not, nor a call a plugin answers on `pre_http_request` (a mock, a cache).
- A call WordPress refuses before the network counts with its `error.type` and no status code: with `WP_HTTP_BLOCK_EXTERNAL`, WordPress's update checks appear as calls to `api.wordpress.org` failed with `http_request_not_executed`.
- No URL, path, query or calling code, which the [HTTP span](detail-spans.md#http-spans) carries.

SQL queries: the OpenTelemetry database convention's boundaries, 0.001, 0.0025, 0.005, 0.01, 0.025, 0.05, 0.1, 0.25, 0.5, 1, 2.5, 5 and 10 seconds.

- Every query that goes through `wpdb` and reaches `wpdb::log_query()` is counted.
- No query text, server address or calling code, which the SQL span carries. A statement on several tables has its summary and no `db.collection.name`.
- On a `big5`, `cp932`, `gb18030`, `gbk` or `sjis` connection a point carries only the system, the database and, for a failed query, the error number, as the SQL span carries no query text there.

## Points, and what must add them up

A request sends one data point per series it measured. A series is one metric with one set of attribute values and one resource: `GET single.post` answered 200 is one series, answered 404 another.

A PHP request forgets everything when it ends, so its points are delta: what that request measured. It cannot keep a cumulative running total ("12,408 requests since 08:00"), so the package always sends delta, and `OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE=cumulative` gives a warning. Something downstream must add the points up:

- a [Collector](collector.md#metrics) with its `delta_to_cumulative` processor, for a backend that stores running totals, such as Prometheus or Mimir (Prometheus's own OTLP receiver refuses delta points by default);
- or a backend that takes delta points itself ([below](#straight-to-a-backend)).

A point carries its end and no start time, which OpenTelemetry allows when the start is unknown: the series' previous point is another worker's, and the request's own start would make a reader compute a rate over one request. With a [spool](#with-a-spool), each point carries its window as start and end.

## One identity per PHP worker

A reader that turns delta points into running totals (the Collector's `delta_to_cumulative`, Better Stack) drops a point stamped earlier than one of its series it already took. PHP workers writing the same series at once arrive out of order, the receiver still answers 200, and the package never knows: even with a Collector on the same host, a tenth to a third of the points can be lost as soon as a few requests run at once.

So whenever a request served over HTTP exports metrics, the package adds `service.instance.id` to the resource, one value per PHP process (a PHP-FPM worker, an Apache child). Each worker writes its own series and sends its metrics before its next request, so they arrive in order. The value is the UUID version 5 of the host name and the process id, under the OpenTelemetry convention's namespace: the process id never leaves the host, and the host name leaves only as [`host.name`](root-span.md#resource). Hosts or containers that share a host name produce the same identities (process ids repeat across containers): give each a distinct host name. The spans and log records carry it too. With a [spool](#with-a-spool) it is one per host instead.

### Its cost

Every series exists once per PHP worker process: a pool of 20 workers stores 20 times the series. A recycled (`pm.max_requests`) or spawned (`pm = dynamic`, `pm = ondemand`) worker is a new identity with new series, and mod_php prefork, which creates and reaps children with traffic, gives more identities than a PHP-FPM pool of the same size. Backends bill by series, and queries must sum the instances away. In PHP it costs two function calls and a hash at the boot.

### When to change it

- Turn it off with `withServiceInstance(false)` for a backend that adds delta points up when queried ([Straight to a backend](#straight-to-a-backend)): nothing is lost there without it.
- Turn it off under plain CGI, where every request is its own process and would make its own series. Metrics are a poor fit there anyway.
- On a threaded server (FrankenPHP, Apache's `worker` or `event` MPM with a thread-safe PHP), threads share their process's identity, so it does not prevent the loss.
- `withServiceInstance()` turns it on whatever the metrics, to tell workers apart on traces and log records, under WP-CLI too (one identity per run). Runs have it off unless asked, since each would write new series.

A `service.instance.id` set in `OTEL_RESOURCE_ATTRIBUTES` wins and the package adds nothing, so every worker shares it. If the site also called `withServiceInstance()`, one warning says so, without the value:

```
[wp-observability] Bootstrap::withServiceInstance() is ignored: service.instance.id is set in OTEL_RESOURCE_ATTRIBUTES, which wins.
```

An empty value (`service.instance.id=`, from a template with an unset variable) counts as none: the identity replaces it, silently.

When `gethostname()` or `getmypid()` is disabled or fails, no attribute is added and one warning says so (the second line when the site called `withServiceInstance()`):

```
[wp-observability] No service.instance.id could be added to the resource: the host name or the process id cannot be read (gethostname() or getmypid() is disabled or failed), so the metrics of concurrent PHP workers share one series.
[wp-observability] Bootstrap::withServiceInstance() is ignored: the host name or the process id cannot be read (gethostname() or getmypid() is disabled or failed), so no service.instance.id is added.
```

## With a spool

With a [spool](spool.md), a request served over HTTP writes its points to the spool, and the drain adds them up: one point per series and window (one minute by default), sent once the window has closed and a drain ran, with the window's start and end. A histogram point holds the window's count, sum, buckets and extremes, a counter its total; your own metrics too.

- The drain is each series' one writer and sends windows oldest first, so nothing is lost to concurrency. A graph's finest time is the window.
- A window holds at most 2,000 series per metric, as a request does. Past it, the points of a new series add up in the metric's `otel.metric.overflow` point, without context or name: a site with more request names than that in one window keeps its totals and loses their split, and each counter keeps the first names it met.
- `service.instance.id` is the UUID version 5 of the host name alone, under the same switches, also on spans and log records: one host writes one set of series, and two hosts' drains stay apart.
- WP-CLI runs and command-line scripts skip the spool and send your own metrics themselves, with no identity unless asked; the host identity keeps the drain's points apart from theirs.
- Hosts that share one spool [on Redis](spool.md#on-redis) have one drain: there `withServiceInstance(false)` with `withHostName(false)` gives one set of series for the site, unless runs record the same metrics.

## Straight to a backend

The package only needs an OTLP endpoint, so it can send metrics to a backend without a Collector. What matters is how the backend treats delta points:

- One that converts them to running totals on arrival (Better Stack, for example) drops late points silently: keep the identity on.
- One that keeps each point and adds them up when queried (SigNoz, for example) loses nothing without the identity: you can turn it off.

Check which kind another backend is; with a spool, either works. Without a spool a remote endpoint costs a round trip per request ([What it costs](#what-it-costs)), so a Collector on the same host is cheaper.

## Several hosts

A reader keeps its running totals in memory, so every point of a series must reach the same one. With a Collector per host, keep the identity on (it includes the host name), or set a different `service.instance.id` per host in `OTEL_RESOURCE_ATTRIBUTES` and accept the loss within each host. Otherwise the backend sees one counter jumping between the Collectors' totals.

## Cardinality

Each distinct combination of attribute values is a series, and backends bill by series. With the [identity](#one-identity-per-php-worker), each exists once per PHP worker process.

- Request duration: every attribute is bounded. WordPress bounds the status codes, contexts, rewrite rules and REST routes, and the package bounds the method to the nine it knows and `_OTHER` ([root span](root-span.md#name)). A request name starts with its method (`GET single.post`), so it exists once per method it was asked with: WordPress renders a page whatever the method, and a visitor can ask for each one with all ten when the web server lets them through. A site with many plugins has hundreds of request names, a large one a few thousand. A classic Prometheus histogram turns each series into 17 (fourteen boundaries plus one, a sum and a count).
- Peak memory and CPU time: one series each per context and request name (12 and 17 in Prometheus), on most sites close to the duration's count.
- Queries, cache hits and cache misses: one series each per context and request name, one in Prometheus too.
- A name given to [`setTransactionName()`](instrumentation.md#naming-the-transaction) becomes `wp.transaction.name` on these six: use a bounded name, a route template rather than a URL.
- Outgoing calls: one series per host, times methods and outcomes, with no bound from the package. Plugins, editors (an embed) and outsiders choose hosts: a pingback, on by default, makes the site fetch a URL someone else names. With pingbacks, a federation plugin, a link checker or a feed aggregator, the bound is the Collector's [`max_streams`](collector.md#metrics) or the backend's limit.
- SQL: one series per statement shape (operations and tables) times error numbers, commonly ten to twenty per page. On a multisite each site's prefixed tables (`wp_7_posts`) make their own set, the main cost on a large network. Randomly named temporary tables give a series each.
- Your own metrics: an id, a URL, an email address or a message as a value makes one series per value. The package caps a request ([above](#metrics-of-your-own-code)), not the site.

## When an export fails

The logger given to `withLogger()` tells it, as for the [other signals](end-of-request.md#how-a-failed-export-is-told):

- a failed metrics request is one `error` line with the points lost (six at most for the request itself, plus one per distinct host, method and outcome called, and one per SQL series):

  ```
  [wp-observability] 4 data point(s) lost: OTLP export to http://127.0.0.1:4318/v1/metrics returned HTTP 503. 4 attempts in 350 ms, no retry left.
  ```

- a receiver that refuses some points is one `error` line (`[wp-observability] 2 of 4 data point(s) rejected by the receiver: "…"`), one that accepts them with a message a `warning` line (`[wp-observability] The receiver accepted 4 data point(s) with a message: "…"`).

Without a spool, lost points are never sent again, and `withRethrow()` does not throw; while the endpoint is down, every request writes its line. With a spool, the drain keeps a refused window for a later run ([Spool](spool.md#how-problems-are-told)).

A point a Collector or backend drops after answering 200 (out of order, or above the Collector's `max_streams`) is invisible to the package. The Collector counts its conversion's drops in `otelcol_deltatocumulative_datapoints`, with an `error` attribute ([OpenTelemetry Collector](collector.md#metrics)).

## Limits

- One more HTTP request at the end of every request that reaches PHP, unless a spool is used ([What it costs](#what-it-costs)).
- Delta points only: a Collector or backend must add them up ([Points](#points-and-what-must-add-them-up)).
- The identity per worker multiplies series, must be off under plain CGI, and does not help on a threaded server ([One identity per PHP worker](#one-identity-per-php-worker)).
- Hosts called and transaction names are series the site must keep bounded ([Cardinality](#cardinality)).
