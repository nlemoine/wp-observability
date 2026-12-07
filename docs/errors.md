# Errors

The package captures PHP errors (warnings, notices, deprecations), uncaught exceptions and fatal errors. Each one becomes a [log record](logs.md), exported whether the trace is or not, and an `exception` event on the span open when it happened. Your error page, `debug.log` and WordPress's recovery mode work as without the package.

## What is captured, and when

At boot the package installs an error handler and an exception handler. A shutdown function that runs before WordPress's own reads the fatal errors no handler sees (out of memory, a timeout, a compile error). Each handler records the error, then calls the handler it replaced and returns its answer. Without one, it leaves the error to PHP, and rethrows an uncaught exception so that PHP logs it and WordPress shows its error page. It never prints, never exits and never changes `display_errors` or `error_reporting`.

Only errors whose level is reported at that moment are captured: not errors silenced with `@`, nor levels `error_reporting()` leaves out. Without `WP_DEBUG`, WordPress reports errors and warnings only, so notices and deprecations need `WP_DEBUG` on. `withErrorLevels()` narrows the levels further:

```php
$tracer = Bootstrap::fromEnvironment()
    // other with*() calls
    ->withErrorLevels(\E_ALL & ~\E_DEPRECATED & ~\E_USER_DEPRECATED)
    ->boot();
```

`withErrorHandler(false)` installs nothing. [`recordException()`](instrumentation.md#recording-an-exception) still records what your code gives it.

The event goes on the innermost open span: a REST dispatch, a cron event, the `wp.cli` span, `wp.shutdown` during the shutdown action, or the root span. Phases and detail spans get none. An error the request survives (a warning, a notice, a deprecation) changes no status, and its event carries the type and the message. An error that ends the request (an uncaught exception, a fatal error) also carries the stack trace, and sets the status `Error` on that span and on the root span ([Root span](root-span.md#errors)).

## One record per distinct error

An error is its level (or exception class), file, line and message. The same error raised again is counted on its first record, as `log_count`, and gets no second event. A request records 100 distinct errors at most (`withErrorsLimit()` changes it); the errors past the limit are counted and dropped. An error that ends the request is always recorded. The root span carries `php.error.count` and `php.error.dropped_count`.

## Severity

| Error | Severity | Number | Text |
|---|---|---|---|
| `E_DEPRECATED`, `E_USER_DEPRECATED` | `INFO` | 9 | `Deprecated` |
| `E_NOTICE`, `E_USER_NOTICE` | `INFO2` | 10 | `Notice` |
| `E_WARNING`, `E_USER_WARNING`, `E_CORE_WARNING`, `E_COMPILE_WARNING` | `WARN` | 13 | `Warning` |
| `E_USER_ERROR`, `E_RECOVERABLE_ERROR` | `ERROR` | 17 | `Error` |
| An uncaught exception; `E_ERROR`, `E_PARSE`, `E_CORE_ERROR`, `E_COMPILE_ERROR` | `FATAL` | 21 | `Fatal error` |
| An exception given to `recordException()` | `ERROR` unless given | 17 | the PSR-3 level of the severity, `error` unless given |

- The body is the line PHP would print (`Warning: Undefined array key "total"`, `Uncaught RuntimeException: Payment refused`).
- `exception.type` is the level's constant (`E_WARNING`) or the exception's class.
- `code.function.name`, `code.file.path` and `code.line.number` say where the error was raised. Inside one of PHP's functions, `code.function.name` is that function (`trigger_error`, `file_get_contents`) and the file and line are those of its call.
- `wp.component.type` and `wp.component.name` say which plugin, theme, drop-in or core raised it.

## Living with other handlers

A handler a plugin installs after the boot hides the package's. So at the end of `muplugins_loaded`, `plugins_loaded`, `after_setup_theme`, `init` and `wp_loaded`, if another handler is on top, the package installs its own on top again. An error that passes through both is captured once.

- Query Monitor, Sentry and Monolog's `ErrorHandler` call the handler below them, so both see every error. Query Monitor removes the top handler when it shuts down; the next check puts the package's back.
- Whoops, Symfony's `ErrorHandler` and Laravel's handler (Acorn) turn a warning into an exception and render the error page themselves. With the package on top, the warning is recorded once and the request is marked failed when the exception ends it. A handler registered after `wp_loaded`, or one that neither calls the previous handler nor throws, hides the errors: only the fatal errors read at shutdown remain. Then call `recordException()` from its exception handler (`Severity::Fatal` for the page it renders).
- Monolog's `ErrorHandler`, or Wonolog's capture of PHP errors, sends each error to your logger while the package exports it. If your logger exports too (it always does with the package's [Monolog handler](logs.md#the-monolog-handler)), the error arrives twice. Keep one: the package's capture without Monolog's `ErrorHandler` (Wonolog: `Configurator::doNotLogPhpErrorsNorExceptions()`), or `withErrorHandler(false)` and Monolog's `ErrorHandler`, whose records lack the event name, a PHP error's frames and the repeat count. Or let [your logger](logs.md#captured-errors-in-your-own-logger) carry everything.

## Limits

- Monolog's `ErrorHandler` registered after the boot: an uncaught exception reaches PHP's own handling instead of Monolog's `exit(255)`. Monolog logs it, PHP logs it again, and WordPress shows its error page.
- Symfony's `ErrorHandler` registered after the boot takes the package's exception handler for a custom logging handler, calls it, and renders the exception without writing PHP's `Fatal error: Uncaught` line to the log.
- Action Scheduler (WooCommerce and many plugins) runs each background action under its own handler for `E_USER_ERROR` and `E_RECOVERABLE_ERROR` only. The other levels an action raises reach no handler, and Action Scheduler catches and logs its exceptions: only fatal errors read at shutdown are recorded. To record failures, call `recordException()` from the `action_scheduler_failed_execution` action, which receives the exception.
- A temporary handler set before the end of one of the five hooks above and restored after it (set on `plugins_loaded`, restored on `init`; a script that loads WordPress inside one) pops the package's handler instead of its own. Its handler then stays for the rest of the request, and the errors it swallows are neither shown nor recorded. Restore it before the hook ends, or boot with `withErrorHandler(false)` in such a script.
- An active recovery session, a `php-error.php` drop-in that exits, or a later shutdown function that calls `exit` or dies loses the request's records and trace ([End of request](end-of-request.md#end-of-request)).
- Before PHP 8.5, a fatal error read at shutdown has one frame, its location.
- Database errors (`wpdb` writes them with `error_log()`) and `wp_die()` raise no PHP error and are not captured. The `db` [log channel](log-channels.md) records failed queries and an unreachable database.
- A timeout gives the shutdown functions as many seconds again. After an out-of-memory error the package raises `memory_limit` by 5 MB to export the request.

## What leaves the host

An error carries its type, its message and its stack frames: the file, line and function of each call, never an argument.

Messages go through one rule wherever the package exports one: an error's or exception's message, the `exception.message` attribute your code gives a span, an event or a log record, and the description of an error status set through the [OpenTelemetry bridge](opentelemetry.md):

1. A stack trace copied into the message is cut, from the line that starts with `Stack trace:`.
2. HTML tags are stripped (WordPress's `_doing_it_wrong()` messages carry markup).
3. The credentials of every URL are removed, and so is everything from a URL's query string or fragment to the end of the message, since nothing tells where a URL copied into a text ends: `Failed: https://user:secret@api.example.com/v1?key=secret, retrying` becomes `Failed: https://api.example.com/v1`. A relative URL is treated the same way (`GET /wp-json/shop/v1/orders?key=secret failed` becomes `GET /wp-json/shop/v1/orders`). In PHP's own message for a URL it could not open, the URL ends where PHP's text starts: `file_get_contents(https://api.example.com/v1?key=secret): Failed to open stream: …` becomes `file_get_contents(https://api.example.com/v1): Failed to open stream: …`, unless a second `): ` follows the URL, which may belong to a query. Where the text is ambiguous, more is cut: losing text is the price of never exporting a value.
4. The message is cut at 2,000 bytes.

Anything else in a message leaves the host: `Customer john.doe@example.com has no order 1234` is exported as written. Keep personal data out of your messages, or turn messages off:

```php
$tracer = Bootstrap::fromEnvironment()
    // other with*() calls
    ->withExceptionMessages(false)
    ->boot();
```

Off, every exception's and error's message is left out: errors keep their type and location, an `exception.message` attribute is dropped, and the error status the package sets, or the OpenTelemetry bridge receives, has no description. What your code writes itself stays: the body of a record logged through [`getLogger()`](logs.md#the-psr-3-logger), the description of a status given to [`recordSpan()`](instrumentation.md). An array or object in a log record's context leaves as JSON text with nothing redacted inside ([What leaves the host](logs.md#what-leaves-the-host) for logs). A stack trace your code renders into `exception.stacktrace` is dropped in both modes.

## Release and environment

Backends group errors by release and environment through two resource attributes, carried by every span, log record and metric:

- `deployment.environment.name` is the environment type you set through the `WP_ENVIRONMENT_TYPE` constant or environment variable, as `wp_get_environment_type()` reads it: `local`, `development`, `staging` or `production`. Another value, or none, gives no attribute (WordPress would call that site `production`, a label it never chose). The constant is read when the data leaves, so it may be defined anywhere in `wp-config.php`.
- `service.version` is the version of your site's code: a release number, a tag or a commit. The package cannot find it reliably by itself: give it with `withServiceVersion()`.

```php
Bootstrap::fromEnvironment()
    ->withServiceVersion('2026.11.3')
    ->boot();
```

The value is trimmed and an empty one writes nothing, so a file your deployment writes can be passed as read. Deployer, for one, leaves the deployed commit in a `REVISION` file at the root of each release:

```php
$revision = __DIR__ . '/../REVISION';

Bootstrap::fromEnvironment()
    ->withServiceVersion(is_readable($revision) ? (string) file_get_contents($revision) : '')
    ->boot();
```

`OTEL_RESOURCE_ATTRIBUTES` can set either, and wins over the environment type and `withServiceVersion()`:

```dotenv
OTEL_RESOURCE_ATTRIBUTES=service.version=2026.11.3,deployment.environment.name=eu-production
```
