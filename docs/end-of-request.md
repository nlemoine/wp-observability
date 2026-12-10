# End of request and failure containment

## End of request

`boot()` registers two shutdown functions. The first runs before all others, WordPress's included: it records on the open span the fatal error no handler sees (out of memory, a timeout, a compile error, read with `error_get_last()`), and leaves it to WordPress's handler, which prints the error page and runs recovery mode as usual. The second runs last, after WordPress's `shutdown` action and every plugin's shutdown function. It:

1. after an out-of-memory error, raises `memory_limit` by 5 MB, once, so the export does not die of a second one;
2. sets the status code on the root span (not under WP-CLI), names the root span, then applies the name given to `setTransactionName()`, if any;
3. closes what is still open, turns the captured errors into log records, and ends the trace;
4. calls `fastcgi_finish_request()` (PHP-FPM), else `litespeed_finish_request()` (LiteSpeed), so the visitor gets the response before the export starts;
5. sends the [log records](logs.md), then the spans, then, with [metrics](metrics.md) on, the request's metrics, each to its endpoint ([The export](#the-export)). With a [spool](spool.md), a request served over HTTP writes them to the spool in the same order instead.

Log records leave first: they hold the errors, the data to save when time or memory runs short. A request without records sends no logs request; an unsampled one sends no traces request, but still its records. With metrics on, every request served over HTTP sends its metrics, sampled or not. An error raised after step 3 is not exported.

With a spool, step 5 makes no call to the endpoint: it costs a few file appends or Redis round trips ([What a request does](spool.md#what-a-request-does)), and the drain sends later by its own rules ([The drain](spool.md#the-drain), [How problems are told](spool.md#how-problems-are-told)). A WP-CLI run and a command-line script send as described below, spool or not.

`withFastcgiFinishRequest(false)` skips step 4. An `exit` or a fatal error inside another shutdown function stops the remaining ones, and the request's records, trace and metrics are lost. WordPress's recovery mode does this in an active recovery session, and so may a `php-error.php` drop-in. Under WP-CLI, WordPress's fatal error handler does it whenever it prints the error, so such a run is exported early ([WP-CLI](wp-cli.md#the-end-of-a-run)).

Under PHP-FPM and LiteSpeed the export runs after the response, but the worker stays busy: a collector that does not answer holds each worker for the whole [export timeout](#the-export-timeout), and can exhaust a PHP-FPM pool. Lowering the sampling rate removes no logs request of a request that logged or raised an error, and no metrics request. Under mod_php, CGI, PHP's built-in server, or PHP-FPM with `withFastcgiFinishRequest(false)`, the response ends only when the export returns. Most of a normal page has arrived by then. Under mod_php and PHP-FPM without the finish call, a response smaller than the server's output buffers (an error page, a redirect, a short REST response) arrives only after the export, which there tries each batch once ([Retries](#retries)). In every case give the HTTP client a connect and total timeout of about 1 to 2 seconds.

A PHP session keeps its lock through the export, retries and waits included, so the visitor's other requests wait for it. Plugins that use sessions should call `session_write_close()` before the shutdown.

The root counters (`wp.db.num_queries`, `wp.object_cache.hits`, `wp.object_cache.misses`, `php.memory.peak_bytes`, `php.cpu.time_ms`, the dropped counts and durations) are written at the end of the `shutdown` action, so later shutdown functions are not counted. The error counters (`php.error.count`, `php.error.dropped_count`) are written in step 3 and do count them.

## The export

Each signal is sent in batches of at most 512 items, one OTLP/JSON request per batch, each after the previous one's answer: a request with up to 512 spans and 512 records sends one request per signal. `OTEL_BLRP_MAX_EXPORT_BATCH_SIZE` and `OTEL_BSP_MAX_EXPORT_BATCH_SIZE` change the size, and `OTEL_EXPORTER_OTLP_COMPRESSION` gzips the bodies ([Configuration](configuration.md#export)). A request's metrics, a few data points, leave in one request after the spans.

### Retries

Where no visitor waits, a request whose failure may pass is tried up to four times. That is under PHP-FPM and LiteSpeed (which hand the response over first, step 4), under WP-CLI, and in a command-line PHP script that serves no HTTP request, such as a system cron running `php wp-cron.php`. A script that sets `REQUEST_METHOD` itself gets the rule of the server it pretends to be.

Without a finish function (mod_php, CGI, PHP's built-in server, or `withFastcgiFinishRequest(false)`) the visitor waits, so each batch gets one attempt and a failed batch is lost. For retries there, export to a [Collector](collector.md) on the same host: it takes the data at once and retries itself.

| The answer | What the package does where it retries |
|---|---|
| A 2xx | Success. The body is read for a partial success (below). |
| 429, 502, 503, 504 | Retried. |
| No response: the HTTP client throws a PSR-18 `ClientExceptionInterface` (connection refused, host not found, the client's own timeout) | Retried. |
| Any other 4xx or 5xx (400, 401, 403, 404, 413, 500…) | Failed at once: the same request would get the same answer. |
| A redirect (3xx), or a status under 200 or above 599 | Failed at once, never followed. Set the endpoint to its final URL. |
| The client throws anything else | Failed at once. |

- Before each new attempt the package waits 50 to 100 ms, then 100 to 200 ms, then 200 to 400 ms (random within each range). A `Retry-After` (seconds or an HTTP date) on a retried answer makes the wait at least that long.
- A wait is taken only if it ends before the [export timeout](#the-export-timeout); otherwise the batch is given up at once, so a long `Retry-After` never holds the worker.
- The HTTP client decides what counts as no response: it must throw a `Psr\Http\Client\ClientExceptionInterface`, as PSR-18 asks. [`art4/requests-psr18-adapter`](https://github.com/Art4/WP-Requests-PSR18-Adapter) does. Another exception is not retried.
- After a batch given up for a reason that may pass (retries, wait or timeout spent), that signal's remaining batches are skipped in this request. After a failure that will not pass (a 400), the next batch is attempted. Other signals are attempted either way while the timeout allows.
- A failed or partly refused batch is never resent. Its items are lost, counted and logged once.

A receiver can answer a 2xx whose body says it refused some items (a partial success). The package logs the count and the receiver's message, and does not resend.

### The export timeout

`OTEL_EXPORTER_OTLP_TIMEOUT` (10,000 milliseconds by default) is one budget for the whole export of the request: every batch, attempt and wait, all signals added up. It counts from step 4, so where PHP-FPM or LiteSpeed hand the response over, the time it takes to leave is not counted; without a finish function it counts from the same step, with the response still open.

- An attempt starts only while the budget has time left; a batch whose turn comes later is lost.
- `OTEL_EXPORTER_OTLP_LOGS_TIMEOUT`, `OTEL_EXPORTER_OTLP_TRACES_TIMEOUT` and `OTEL_EXPORTER_OTLP_METRICS_TIMEOUT` set each signal's own limit from the same instant: with 3,000 for logs and 10,000 for traces, the records get the first 3 seconds at most and the spans what is left of the 10.
- Under WP-CLI, a send made while the command runs has its own budget, started when it begins ([WP-CLI](wp-cli.md#export)).

The timeout is not a hard stop: it decides whether a new attempt starts, but cannot interrupt one in flight. Only the HTTP client's own timeout bounds that, so the worst case is the export timeout plus one client timeout, and a client without a timeout has no bound. Keep the client's timeout short (about 1 to 2 seconds) and the export timeout above it.

A PHP-FPM `request_terminate_timeout` shorter than the request plus the export timeout kills the worker mid-export, and what was not sent is lost.

### What a failing endpoint costs

When the endpoint fails, a request with log records and spans to send costs the time below (default export timeout, HTTP client timeout of 2 seconds), as follows from the rules above.

| The endpoint | Under PHP-FPM or LiteSpeed (after the response) | Without a finish function (the visitor waits) |
|---|---|---|
| Refuses the connection at once (a local Collector that is down) | 0.35 to 0.7 s of waits per signal, 1.4 s at most for both | About 0 s: one attempt per signal |
| Answers 503 at once | The same | About 0 s: one attempt per signal |
| Answers 429 with `Retry-After: 5` | About 5 s: one wait fits, the next does not, nor the spans' first one | About 0 s: one attempt per signal |
| Does not answer (the client gives up after 2 s) | About 10.5 s: four attempts for the log records, one for the spans; 12 s at most | About 4 s: one timeout of the client per signal |
| The same with `OTEL_EXPORTER_OTLP_TIMEOUT=3000` | About 4.1 s: two attempts for the log records, none for the spans | About 4 s: the spans' attempt still starts within the 3 s |

The first and fourth rows assume the client reports the failure as PSR-18 asks; otherwise the request fails at once and costs one attempt.

With [metrics](metrics.md) on, every request adds a third signal: up to 2.1 s of waits under PHP-FPM or LiteSpeed when the endpoint refuses or answers 503. When it does not answer, the worst case is unchanged there (the metrics start only while the budget lasts), but without a finish function the visitor waits one more client timeout, about 6 s. A request with nothing else to send pays one signal's share.

### How a failed export is told

Through the logger given to `withLogger()`:

- The first failed request of each signal is one `error` line with the endpoint (credentials and query removed), the reason, the attempts and their time, and the items lost, including those of the batches skipped after it:

  ```
  [wp-observability] 512 span(s) lost: OTLP export to http://127.0.0.1:4318/v1/traces returned HTTP 503. 4 attempts in 350 ms, no retry left.
  ```

- The first partial success of each signal is one `error` line with the count refused, out of how many, and the receiver's message. The first answer with a message but no refusal is one `warning` line.
- Later failures and refusals are counted, and one `warning` at the end of the request gives the totals when the first lines did not say everything:

  ```
  [wp-observability] Log record export: 2 request(s) failed, 0 not attempted, 1024 log record(s) lost, 0 rejected by the receiver, 0 receiver message(s) without rejected log records.
  ```

The metrics' lines count data points ([Metrics](metrics.md#when-an-export-fails)). An endpoint that is down therefore writes one line per signal that had something to send, which with metrics on is every request. These lines stand on their own, and `withRethrow()` does not throw them: a down endpoint is the state of the site's surroundings, not a package bug. An export that succeeds after retries logs nothing.

### The known limit

Nothing remembers a failed endpoint between requests. While it is down or silent, every request with something to export (every request, with metrics on) tries, retries where no visitor waits, and gives up: its worker stays busy for up to the export timeout plus one client timeout, and its data is lost. A long WP-CLI command pays this at each batch of log records. If your workers cannot spare that time, lower `OTEL_EXPORTER_OTLP_TIMEOUT` towards the client's timeout and export to a [Collector](collector.md) on the same host: a down Collector refuses the connection at once, and a down backend makes the Collector wait instead. Where no Collector can run, a [spool](spool.md) takes the endpoint out of the request and keeps what it does not take for a later drain.

## Failure containment

Observability must not break the site. Every entry point from WordPress or WP-CLI into the package runs inside a boundary that catches all failures and logs them: the first of a request at `error` level, with the exception in the `exception` context key, the later ones as one warning with their count at the end of the request. Without `withLogger()`, failures are silent. A failed export is told its own way ([above](#how-a-failed-export-is-told)).

The same boundary runs your code that goes through the package (a `safe()` callback, a callback added through `getHooks()`, a late collector), and logs its failures the same way.

These builder mistakes make `boot()` fail, logged like any failure, and return `null`:

- a SQL rate outside 0 to 1, or `NAN`;
- a negative spans limit, or a negative errors limit;
- a minimum duration of an unknown type, or a negative, `NAN` or `INF` one;
- an endpoint and an HTTP client that does not implement the PSR-17 factories, without factories passed to `withHttpClient()`;
- a second `boot()` of the same builder, or a `boot()` of another builder once one has booted in the request (a boot copied into a mu-plugin, a configuration file included twice). The first boot keeps running and `Observability::get()` keeps returning its object. A boot that was disabled or failed does not count. Code that needs the running boot's registry calls `Observability::get()->getCollectors()` instead of building a second `Bootstrap`.

`withRethrow()` logs a contained failure, then rethrows it. Use it in development to see package bugs, never in production. A failed export is not rethrown.
