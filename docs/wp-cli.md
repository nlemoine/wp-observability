# WP-CLI

A WP-CLI command that loads `wp-config.php` is traced like a request, following the OpenTelemetry convention for CLI programs.

- The root span has kind `INTERNAL` and is named after the registered command, never after what was typed: `wp post list`, `wp cron event run` (an alias gives the registered name). It is named `wp` when WP-CLI cannot resolve the command, when the run stops before the command (`wp post` alone), and when WP-CLI 3 corrects a mistyped command (at its prompt in a terminal, or with `WP_CLI_AUTOCORRECT`): the corrected command then runs without `wp.cli.command` and without a `wp.cli` span.
- Root span attributes: `wp.context` (`wpcli`), `wp.cli.command` (`post list`), `process.pid` (unless `getmypid()` is disabled), and `server.address`: the host of `--url` (or of `url` in `wp-cli.yml`), else `HTTP_HOST` or `SERVER_NAME` from the environment. No HTTP attribute, and no argument or option value (they can carry passwords). A command that loads WordPress also gets a web request's end-of-`shutdown` counters, `php.memory.peak_bytes` and `php.cpu.time_ms` included, but no metric of them.
- A `wp.cli` span covers the command. When the command loads WordPress, the trunk phases and `wp.shutdown` are recorded as for a web request, with no phase in between. `wp cron event run` records a `cron.{hook}` span under `wp.cli` per event it runs.
- `wp eval`, `wp eval-file` and other commands that load WordPress from their own callback start `wp.cli` before WordPress loads. The phases stay children of the root, but the plugin load spans and the `wp.plugins_loaded` sub-phase sit under `wp.cli`, not `wp.plugins`.
- `withServerTiming()` is ignored.

## Trace context

`TRACEPARENT` in the environment makes the run a child of that trace, for example from a CI job:

```bash
TRACEPARENT=00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01 wp import data.xml --authors=create
```

It is read only in a WP-CLI run, never in a web request. Parent-based samplers follow its sampled flag; an invalid value is ignored. `TRACESTATE` is read with it and passed on as in a web request ([What the site reads](propagation.md#what-the-site-reads)); it is ignored without a valid `TRACEPARENT`, and an invalid one is dropped alone.

The run sets its own `TRACEPARENT` with `putenv()`, and `TRACESTATE` when the trace has one (else it removes an inherited one), so a command launched by `WP_CLI::runcommand()` (a new process by default) joins the trace under `wp.cli`. Every sub-process inherits them, `mysqldump` included. Without `putenv()` processes are not linked.

Outgoing calls made through the WordPress HTTP API carry the `traceparent` header as in a web request ([Trace propagation](propagation.md)).

With `OTEL_PROPAGATORS=none` (or a list without `tracecontext`), neither variable is read or written and no outgoing call gets the header: the run and its child processes each start their own trace.

## Errors

The [error handlers](errors.md) are installed as in a web request (WP-CLI has none of its own), and a command's exit code and output do not change. What a run records depends on the error:

- A warning or notice is an event on `wp.cli` and a record, whether WP-CLI prints it or not (WP-CLI 3 prints PHP errors only under `--debug` or with `WP_DEBUG`; WP-CLI 2 always does).
- An `Error` a command throws (a `TypeError`, an undefined function) and a fatal error give one record at severity `FATAL` and the status `Error` on the root span, and on `wp.cli` too when the command threw. Such a run may be exported early ([The end of a run](#the-end-of-a-run)).
- An `Exception` a command throws is captured like an `Error` under WP-CLI 2. WP-CLI 3 catches it and ends the run as `WP_CLI::error()` does (its line on STDERR, exit code 1), so the run is exported without a record, an `exception` event or an error status ([Limits](#limits)).

`wp eval` and `wp eval-file` install the handlers on top of any the command registered before. One limit of [distinct errors](errors.md#one-record-per-distinct-error) applies to the whole run, however long.

## The end of a run

A run is exported like a web request, from a shutdown function that runs [after all others](end-of-request.md). A run that ends on a fatal error or an uncaught exception cannot always wait that long: once WordPress is loaded, its fatal error handler prints the error through `wp_die()`, which WP-CLI turns into `exit`, and PHP skips the remaining shutdown functions. The handler does so when the command has printed nothing with `echo` or `print` yet (`WP_CLI::line()` counts; `WP_CLI::log()` and `WP_CLI::success()` do not), and always for the commands WP-CLI runs as admin, such as `wp plugin` and `wp theme`.

So when the package's first shutdown function reads a fatal error in such a run, it exports the run at once, before WordPress's handler prints the error and WP-CLI exits with 1 (as without the package). Such a run has no `wp.shutdown` span and none of the end-of-`shutdown` root attributes (peak memory, CPU time, query and cache counts, dropped spans counts and durations).

A run that printed before its fatal error is not ended by WordPress: it reaches its `shutdown` action, ends with PHP's exit code 255, and is exported whole at the usual time.

## Export

A run's [log records](logs.md) do not wait for its end. When a record would pass `OTEL_BLRP_MAX_EXPORT_BATCH_SIZE` waiting records (512 by default) or 4 MiB, the waiting ones are sent first and the run goes on; the rest leaves when the command ends. A command that logs 3,000 records sends five requests of 512 while it runs and one of 440 at its end. Spans leave when the command ends, in batches of `OTEL_BSP_MAX_EXPORT_BATCH_SIZE`.

- A send made while the command runs makes the command wait, retries included. Its [export timeout](end-of-request.md#the-export-timeout) starts when the send begins; the final export has its own.
- A record sent early carries `wp.cli.command` and the run's name at that moment: the `setTransactionName()` name if already given, else the command's name (`wp post list`). A later name is on later records and the trace only.
- While the endpoint is down, each full batch pays one round of retries, since nothing remembers the failure between sends. The first failure is one `error` line and, when more followed, one totals line at the end ([How a failed export is told](end-of-request.md#how-a-failed-export-is-told)); the exit code and output do not change.
- A PSR-18 client built on WordPress's HTTP API fires its hooks, so each send made while the command runs is an HTTP span of the command's trace. `art4/requests-psr18-adapter` calls the Requests library directly and adds no span.

With `OTEL_METRICS_EXPORTER=otlp`, a run sends the [metrics of your own code](metrics.md#metrics-of-your-own-code) (mails a cron event sent, an import's duration) in one request after its spans, retried like every send of a run. A run whose code recorded none sends no metrics request.

- The package measures none of its own metrics in a run: no request, outgoing-call or SQL duration. `withSqlQueriesMetrics()` does nothing, defines no `SAVEQUERIES` and logs nothing; a query still has its SQL span when the run is drawn for SQL detail.
- A metrics endpoint missing or without an HTTP client is said as in a web request.
- A run carries no `service.instance.id` unless `withServiceInstance()` is called, and then one value per run ([Metrics](metrics.md#one-identity-per-php-worker)).

## The spool

A run never writes to a [spool](spool.md): it sends its own telemetry as above. With a spool, the boot adds the `wp observability flush` command, which drains what web requests wrote ([By the command](spool.md#by-the-command)). Its own run is traced as `wp observability flush` and sends its telemetry directly, unless the boot records nothing.

To keep the command and record no WP-CLI run, boot with `withRecording(!\defined('WP_CLI'))` ([Draining without recording](spool.md#draining-without-recording)). Leaving `boot()` out under WP-CLI, or `OTEL_SDK_DISABLED=true`, removes the command too.

## Limits

- No exit code, and no error status for a command that fails through `WP_CLI::error()`: PHP does not give the exit code to a shutdown function, and `WP_CLI::error()` calls `exit`. A failing command is still exported. Under WP-CLI 3 this is also what an `Exception` thrown by a command becomes. To record it, catch it in the command, give it to [`recordException()`](instrumentation.md#recording-an-exception) and throw it again.
- After a fatal error, WP-CLI 3 offers to rerun the command without the plugin or theme at fault (in a terminal without `--debug`, or under `WP_CLI_ERROR_RERUN=prompt` or `yes`). The first run then exports nothing, whatever the answer, because WP-CLI exits from its own shutdown function, which runs before the package's. The second run is traced, as the child of a span that never left. `WP_CLI_ERROR_RERUN=no` turns the question off, and the run is exported.
- If exporting a run that ended out of memory runs out of memory itself (a very large trace, or `withErrorHandler(false)`, which keeps no reserve), WordPress's handler does not run, and the exit code is PHP's 255 instead of 1.
- `Ctrl-C` and `SIGTERM` stop PHP without running shutdown functions, unless a `pcntl` signal handler is installed. The trace is lost, and so are the unsent log records (at most one batch), the errors captured during the run (they become records only at its end), and the metrics of your own code, which a long command sends at its end only, one point per series.
- A long-running command (a queue worker, `wp action-scheduler run`) is one trace, with every `runcommand()` child, kept in memory until it ends, and may hit a backend's trace size limit. With SQL detail, see [the memory note](detail-spans.md#sql-spans).
- Commands that never load `wp-config.php` (`wp core download`, `wp core version`, `wp config path`, `wp package …`, `wp cli …`, any command with `--skip-wordpress`) are not traced, nor is the local side of `--ssh`. `wp config get` evaluates the file, and is traced.
- On multisite, pass `--url`: without it `server.address` is missing or the environment's host, which may not be the site. The path of a subdirectory site is not recorded.
- [Log channels](log-channels.md) behave as in a web request, except that `wp cron event run` fires none of the errors the [`cron` channel](log-channels.md#cron) hears (an event it cannot reschedule gives no record). Channel records leave only when the command ends, not as a batch fills, so a killed command loses them. Their limit of 100 distinct failures holds for the whole run, so a long-running command records nothing more past it.
