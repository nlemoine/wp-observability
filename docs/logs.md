# Logs

Besides spans, the package emits log records, from five sources:

- each [captured error](errors.md);
- each failure WordPress reports without a PHP error, for the [log channels](log-channels.md) you turn on;
- each call of the package's [PSR-3 logger](#the-psr-3-logger);
- each record a Monolog logger gives the [Monolog handler](#the-monolog-handler);
- each call of the [`wp_observability/log` action](instrumentation.md#logging-through-an-action), for code that cannot require the package.

Log records ignore the trace's sampling decision: levels decide what is logged. A request whose trace is not exported still sends its records, with that trace's ids. To consume the records yourself, add a [log record processor](instrumentation.md#a-consumer-of-your-own).

## Export

```dotenv
# One base URL for both signals: /v1/traces and /v1/logs are appended.
OTEL_EXPORTER_OTLP_ENDPOINT=https://in.example.com/otlp
OTEL_EXPORTER_OTLP_HEADERS=Authorization=Bearer%20secret

# Or the logs alone, with their own URL and headers.
OTEL_EXPORTER_OTLP_LOGS_ENDPOINT=https://logs.example.com/v1/logs
OTEL_EXPORTER_OTLP_LOGS_HEADERS=Authorization=Bearer%20other
```

Without a logs endpoint (its own or the generic one), without an HTTP client, or with `OTEL_LOGS_EXPORTER=none`, no record leaves the host. Errors are still captured and their `exception` events still reach the trace. Endpoint rules are on [Configuration](configuration.md#endpoint).

A request's records leave at its end, after the response and before the spans, in OTLP/JSON requests of at most 512 records (`OTEL_BLRP_MAX_EXPORT_BATCH_SIZE`). A request with no record sends nothing. Retries, the export timeout and the cost of a collector that does not answer are on [End of request](end-of-request.md#the-export). A WP-CLI command also sends records while it runs ([WP-CLI](wp-cli.md#export)). Building a record takes a few microseconds, and almost nothing when nothing receives the records.

Each record carries:

- its time, its severity (number and text) and its body;
- the trace id, the id of the span open when it was written, and the trace's sampled flag;
- its instrumentation scope: the package's, the Monolog channel (Monolog handler), or the channel name (`db`, `http`, `mail`, `cron`, `rest`, `update`) for a [log channel](log-channels.md);
- for a [captured error](errors.md), `eventName: "exception"` with `exception.type`, `exception.message` and `exception.stacktrace` (PHP's own layout, without arguments);
- its own attributes, then its request's, read when the records leave: `wp.transaction.name`, `wp.context`, and when present `http.request.method`, `url.path`, `http.route` and `wp.cli.command`.

A record's own attribute wins over its request's. A record with its own `http.request.method` (a log channel's outgoing call or REST dispatch, or a site record) gets none of the request's `http.request.method`, `url.path` and `http.route`: the three leave together or not at all. A web request's records hold its final name; for the name on records a WP-CLI command sends while it runs, see [WP-CLI](wp-cli.md#export).

The resource is the traces': a record and a span of one request share `service.name`, [`deployment.environment.name`](errors.md#release-and-environment) and, with the [identity per PHP worker](metrics.md#one-identity-per-php-worker), `service.instance.id`.

### Severity text

The severity number is one scale for every record. The severity text is the level as its source writes it:

| Record | A warning | The highest severity |
|---|---|---|
| The [Monolog handler](#the-monolog-handler) | `WARNING` | `EMERGENCY` |
| The [PSR-3 logger](#the-psr-3-logger), the `wp_observability/log` action, `recordException()` | `warning` | `emergency` |
| A [captured error](errors.md#severity) | `Warning` | `Fatal error` |
| A [log channel](log-channels.md) | `warning` | `critical` |

Filter on the number where your backend keeps it. A filter on the text must name each text: they differ by more than case.

## The Monolog handler

A site that logs through Monolog (2.9 or 3) exports its records by pushing the handler on its logger:

```php
use n5s\WpObservability\Monolog\Handler;

$logger->pushHandler(new Handler());
```

The handler turns each record into a log record. It captures no error: the [error handlers](errors.md) do, with or without it. It reads the package's state at each record, so it can be pushed before the boot. It costs Monolog's own work plus a few microseconds per record.

| Monolog record | Log record |
|---|---|
| `level_name` | the severity, after the table of the [PSR-3 logger](#the-psr-3-logger); the severity text is the name as Monolog writes it (`WARNING`) |
| `message` | the body, as written: `{placeholders}` are not replaced |
| `channel` | the instrumentation scope's name |
| `datetime` | the time, with its microseconds |
| `context` | the attributes, keys as written, after the [context rule](#context-values) |
| `context.exception`, a throwable | the record's `exception.type`, `exception.message` and `exception.stacktrace`, 16 frames at most, never an argument; no attribute |
| `extra` | more attributes, after the context's: on a key both hold, the context wins |

- The trace and span ids are those of the moment the handler runs. `trace_id`, `span_id` and `trace_flags` are removed from `extra` (not from the context), so the [processor](#trace-ids-in-your-monolog-records) adds nothing to the export.
- The record has no event name and shares the [bounds](#the-psr-3-logger) of the PSR-3 logger.

### Level and bubble

Level and `bubble` work the Monolog way: a Monolog level, its name or a PSR-3 level, `debug` and `true` by default, and `setLevel()`. [`withLogLevel()`](#the-minimum-level) does not apply.

```php
// Records at warning and above, and the Monolog handlers below it do not get them.
$logger->pushHandler(new Handler('warning', bubble: false));
```

A record the handler does not handle always goes on to the handlers below, whatever `bubble` says: one below its level, and every record before the boot, on a disabled site, or when nothing receives the records (no endpoint, `OTEL_LOGS_EXPORTER=none`). So with `bubble: false`, your records still reach the handlers below while the export is off.

With `bubble: false`, every other record stops at the handler, even one it then drops: a record past the [bounds](#the-psr-3-logger), one logged from inside another record (a log record processor that logs), one given after the end of the request, and a captured error the package logs into the same logger through [`withErrorLogger()`](#captured-errors-in-your-own-logger). With the default `bubble: true`, they go on.

### Processors, not a formatter

The handler has no formatter, and a framework's per-handler formatter does not apply: the body is the raw message, and the context goes through the [context rule](#context-values). To replace the placeholders, push Monolog's `PsrLogMessageProcessor` on the logger or on the handler:

```php
use Monolog\Processor\PsrLogMessageProcessor;
use n5s\WpObservability\Monolog\Handler;

$handler = new Handler();
$handler->pushProcessor(new PsrLogMessageProcessor());
$logger->pushHandler($handler);
```

It writes context values into the body as they are, and the key rules do not apply to the body: a URL with credentials, an `Authorization` header or an SQL statement in a placeholder leaves in the body, even when its attribute is redacted or left out. Use placeholders only for values that may leave as written.

A processor pushed on the handler changes the records for this transport only; the handlers below get the original. It is also how to [mask a value](#what-leaves-the-host). A processor that throws reaches the code that logged, as in Monolog.

### The channel

The channel is only the instrumentation scope's name: a backend that does not show the scope shows no channel. A Monolog channel named like a [log channel](log-channels.md) (`db`, `mail`) shares that scope with the package's records; `error.type` and the body tell them apart. To get the channel as an attribute, copy it into `extra`:

```php
use Monolog\LogRecord;

$logger->pushProcessor(static function (array|LogRecord $record): array|LogRecord {
    $record['extra'] = [...$record['extra'], 'log.channel' => $record['channel']];

    return $record;
});
```

## The PSR-3 logger

`Observability::get()->getLogger()` is a PSR-3 logger (`psr/log` 2 or 3). Each call becomes one log record:

```php
use n5s\WpObservability\Observability;

Observability::get()->getLogger()->error('Payment refused for order {order}', [
    'order' => $order->get_id(),
    'payment.gateway' => 'stripe',
    'exception' => $exception,
]);
```

The level is the severity text and maps to the OpenTelemetry severity:

| Level | Severity number | Severity |
|---|---|---|
| `debug` | 5 | DEBUG |
| `info` | 9 | INFO |
| `notice` | 10 | INFO2 |
| `warning` | 13 | WARN |
| `error` | 17 | ERROR |
| `critical` | 18 | ERROR2 |
| `alert` | 19 | ERROR3 |
| `emergency` | 21 | FATAL |

- The message is the body, cut at 2,000 bytes, with `{placeholders}` not replaced: a backend groups records of one template better than its renderings.
- The context becomes the attributes, after the [context rule](#context-values). A throwable under `exception` (the PSR-3 convention) becomes `exception.type`, `exception.message` and `exception.stacktrace`, 16 frames at most, never an argument; any other value there is an ordinary attribute.
- The record carries the trace id and the id of the span open at the call (else the root span's).
- An unknown level throws `Psr\Log\InvalidArgumentException`, as PSR-3 requires, even when disabled. Any other package failure is logged through `withLogger()` and never reaches your code.
- Before the boot, when disabled, or when nothing receives the records (no endpoint, `OTEL_LOGS_EXPORTER=none`), a call only checks its level.
- There is no processor: clean a value before you give it, or log through Monolog and the handler.

A web request keeps at most 2,048 records (the default queue of OpenTelemetry's batch processor) and 4 MiB (gRPC's default maximum message, kept by the OpenTelemetry Collector for OTLP). The size is estimated from a record's text bytes plus a fixed cost per record, value and list item, so a few large records spend it as surely as many small ones. A record past either limit is dropped whole. The first record that does not fit the remaining size spends it, and every later record is dropped before it is built. `recordException()` and the Monolog handler share this budget; [captured errors](errors.md#one-record-per-distinct-error) have their own limit and are never dropped by it. Every log record processor receives the same records. The count of dropped records is logged once, through `withLogger()`, at the end of the request.

Under WP-CLI the bounds apply to what waits for the next send: `OTEL_BLRP_MAX_EXPORT_BATCH_SIZE` records (512 by default) and 4 MiB. A record that does not fit sends the waiting ones first, so a long command drops nothing for its number of records ([WP-CLI](wp-cli.md#export)). A single record over 4 MiB is still dropped.

### The minimum level

Every call is a record by default. `withLogLevel()` sets the lowest level the PSR-3 logger and the [`wp_observability/log` action](instrumentation.md#logging-through-an-action) record; a call below it only checks its level:

```php
$tracer = Bootstrap::fromEnvironment()
    // other with*() calls
    ->withLogLevel('warning')
    ->boot();
```

The value is one of the eight PSR-3 levels, in any case. Any other value fails the boot (logged through `withLogger()`, or thrown under `withRethrow()`), except on a disabled site, where it is not checked. There is no OpenTelemetry environment variable for it: read your own and pass its value. It does not apply to the Monolog handler ([own level](#level-and-bubble)), captured errors (`withErrorLevels()`) or `recordException()`.

## Context values

The context of a record (PSR-3 logger, Monolog handler or action) becomes its attributes by one rule:

- The first 128 entries are kept. A `null`, and an entry under an empty or integer key, is skipped.
- A scalar, or a list of scalars of one type, stays as is. A string is cut at 2,000 bytes, a list at 128 items.
- Anything else becomes its JSON text, cut at 2,000 bytes: `['order' => ['id' => 12, 'items' => ['a', 'b']]]` gives the attribute `order` with the value `{"id":12,"items":["a","b"]}`.
- The key rules of [your own spans](instrumentation.md) apply: stack traces, SQL statements, query strings and credential headers are left out, URLs redacted, `exception.message` follows the [message rule](errors.md#what-leaves-the-host). Under a URL key, give one URL as a string: a list or a number is left out, a nested value becomes `REDACTED`. A value under a left-out key is never encoded. The rules do not apply inside a nested value ([What leaves the host](#what-leaves-the-host)).

The JSON text is what `json_encode()` writes with Monolog's default flags, not what Monolog's formatters write:

| Value | JSON text |
|---|---|
| An array | its keys and values, nested arrays included |
| An object | its public properties, without its class name. Protected and private properties never |
| An object without public properties: a `Stringable`, a closure | `{}`. `__toString()` is not called |
| An exception | its public properties, so `{}` for most. Its message and its stack trace are not public and do not leave, but some classes copy the message, or the error behind it, into a public property: `PDOException::$errorInfo` holds the driver's message, `SoapFault::$faultstring` the fault's message |
| A `JsonSerializable` | what `jsonSerialize()` returns |
| A `DateTimeInterface` | PHP's three fields: `{"date":"2026-11-17 10:00:00.123456","timezone_type":1,"timezone":"+01:00"}` |
| A backed enum | its value |
| A unit enum | `0` |
| A resource | `null` |

- A text cut at 2,000 bytes is no longer valid JSON.
- If the value's own code throws during encoding (`jsonSerialize()`, or on PHP 8.4+ a property hook or lazy object initializer), the attribute is the value's class name (`JsonSerializable@anonymous` for an anonymous class), or `array` when the thrower is inside an array. The record and its other attributes are kept, and nothing is logged.
- The whole value is encoded before it is cut, at each record, and needs the memory of the whole JSON text meanwhile. Logging a large array at each record pays that each time until the [size budget](#the-psr-3-logger) is spent.

### What leaves the host

Nothing is redacted inside a nested value: objects leave with their public properties, nested arrays as they are, within the 2,000 bytes. A `WP_User` in a context, for example, exports the users table row, password hash and e-mail address included:

```
user  {"data":{"ID":"2","user_login":"ann","user_pass":"$wp$2y$12$…","user_nicename":"ann","user_email":"ann@example.com","user_url":"","user_registered":"2026-11-17 21:41:11","user_activation_key":"","user_status":"0","display_name":"Ann"},"ID":2,"caps":{"subscriber":true},"cap_key":"wp_capabilities","roles":["subscriber"],"allcaps":{"read":true,"level_0":true,"subscriber":true},"filter":null}
```

A `WP_Error` leaves with its codes, messages and data, URL credentials included: `{"errors":{"http_request_failed":["cURL error 28: https://u:p@api.test/?key=abc timed out"]},"error_data":{"http_request_failed":{"status":500}}}`. A `url.full` or `http.request.header.authorization` entry inside a nested array leaves as written. So do values Monolog's processors add: `WebProcessor` adds `url` (the request URI with its query string), `ip` (the client's address), `http_method`, `server` and `referrer` (with its query string); the record already carries `url.path` and `http.request.method`.

Keep such values out of a context (log the user's ID, the error's code and message), or replace them with a processor pushed on the Monolog handler:

```php
use Monolog\LogRecord;
use n5s\WpObservability\Monolog\Handler;

$handler = new Handler();
$handler->pushProcessor(static function (array|LogRecord $record): array|LogRecord {
    $context = $record['context'];
    foreach ($context as $key => $value) {
        if ($value instanceof \WP_User) {
            $context[$key] = ['id' => $value->ID, 'roles' => $value->roles];
        }
    }

    // Monolog 2 passes an array, Monolog 3 a LogRecord.
    return \is_array($record) ? ['context' => $context] + $record : $record->with(context: $context);
});
$logger->pushHandler($handler);
```

The PSR-3 logger and the action have no processor: clean the value before you give it.

## Trace ids in your Monolog records

If your Monolog handlers send records to your own backend, the package's processor (Monolog 2.9 or 3) adds the trace context to them. It is the alternative to the [Monolog handler](#the-monolog-handler), whose records already carry the ids.

```php
use n5s\WpObservability\Monolog\TraceContextProcessor;

$logger->pushProcessor(new TraceContextProcessor());
```

It writes three fields into `extra`, named as the OpenTelemetry specification names them for logs outside OTLP:

| Field | Value |
|---|---|
| `trace_id` | the trace id, 32 hex digits |
| `span_id` | the id of the span open when the record is written (the root span's when none is), 16 hex digits |
| `trace_flags` | `01` when the trace is exported, `00` otherwise |

It reads the trace context at each record, so it can be pushed before the boot; before the boot or when disabled, it adds nothing. It neither needs nor loads Monolog.

For a backend that expects other names, write your own processor over `getSpanContext()`. Better Stack, for example, links a log to its trace through `span.trace_id` and `span.span_id`:

```php
use n5s\WpObservability\Observability;

$logger->pushProcessor(static function (array|\Monolog\LogRecord $record): array|\Monolog\LogRecord {
    $context = Observability::get()->getSpanContext();
    if ($context !== null) {
        $record['extra'] = [
            ...$record['extra'],
            'span' => ['trace_id' => $context->traceId->toString(), 'span_id' => $context->spanId->toString()],
        ];
    }

    return $record;
});
```

`$record['extra']` works with Monolog 2 and 3. Where `extra` lands in the payload depends on each handler's formatter: check that the fields reach the names your backend reads.

## Captured errors in your own logger

`withErrorLogger()` sends each captured error to a PSR-3 logger of your site (not `withLogger()`, which receives the package's own failures):

```php
$tracer = Bootstrap::fromEnvironment()
    // other with*() calls
    ->withErrorLogger($siteLogger)
    ->boot();
```

- An error is logged when captured, a fatal error at shutdown. A repeat is logged once, an error past the [limit](errors.md#one-record-per-distinct-error) not at all. An exception given to `recordException()` is logged too.
- The level follows the [severity](errors.md#severity): `info` for a deprecation, `notice`, `warning`, `error` for `E_USER_ERROR`, `emergency` for an uncaught exception and a fatal error.
- The message is PHP's raw message: the [message rule](errors.md#what-leaves-the-host) does not apply.
- The context holds an exception under `exception`; for a PHP error, `code` (the level), `file` and `line`, Monolog's keys.
- A logger that throws is contained, and the error is still recorded. An error your logger raises while called is handled by PHP, or captured at the end of the request.

## One transport per record

Each record should reach your backend by one road. Pick one setup:

- The package exports the records. Set a logs endpoint and push the Monolog handler (or use the PSR-3 logger or the action). Your other Monolog handlers keep writing to a file, Slack or e-mail, but none should ship to the same backend: Monolog's `PsrHandler` over `getLogger()`, or another OpenTelemetry Monolog handler, sends each record twice. `withErrorLogger()` may take the same Monolog logger: the handler drops the captured error coming back, so it leaves once and still reaches your other handlers, unless the handler has [`bubble: false`](#level-and-bubble).
- Your logger carries everything. Set `OTEL_LOGS_EXPORTER=none`, give your logger to [`withErrorLogger()`](#captured-errors-in-your-own-logger), and push the [processor](#trace-ids-in-your-monolog-records) for the trace ids. Spans are still exported.

What still gives two records:

- Monolog's `ErrorHandler`, or Wonolog's PHP error capture, on a logger that holds the Monolog handler ([Errors](errors.md#living-with-other-handlers)).
- An exception you log, then leave uncaught: your line, plus the uncaught error at `FATAL` with the event name `exception`. Call [`recordException()`](instrumentation.md#recording-an-exception) instead to get one record.
- A buffering handler (`BufferHandler`, `FingersCrossedHandler`) between `withErrorLogger()`'s logger and the Monolog handler: it releases the captured error after the package stopped watching.

## Limits

- A record a buffering Monolog handler holds carries the span open when it is released, not when it was written. Its time is its own.
- A record given after the end of the request is not exported: one logged from a late shutdown function or a destructor, or a `BufferHandler` whose first record comes from a shutdown function. A `BufferHandler` filled during the request is released before the export.
