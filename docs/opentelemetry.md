# OpenTelemetry bridge

With the bridge, code written against the OpenTelemetry API (`open-telemetry/api`) records its spans into the package's trace as `otel` spans ([Instrumenting your own code](instrumentation.md)), and its counters and histograms into the site's metrics. It is off by default, since the SDK and other libraries also install the API. Install the API, 1.1 or later, and turn it on:

```bash
composer require open-telemetry/api
```

```php
$tracer = Bootstrap::fromEnvironment()
    // other with*() calls
    ->withOpenTelemetry()
    ->boot();
```

When the API is missing, or declares a tracing method the bridge does not implement, `boot()` logs one warning and installs no bridge. When only its metrics interfaces do, one warning says the bridge's meter is off; tracing still works.

## What it does

- `Globals::tracerProvider()` returns the package's provider on an exported trace, ahead of one an OpenTelemetry SDK registered globally. Otherwise the API's no-op answers, and code that checks for it (Object Cache Pro does) turns itself off.
- `Span::getCurrent()` is the span OTel code activated. With none, it is a span carrying the trace id, the root span's id and the sampled flag, exported or not, so a log processor can correlate its records; writes to it are lost. The package's own spans (phases, SQL, HTTP) are never OTel's current span.
- A span from `spanBuilder()->startSpan()` is recorded at `end()`, with its name, kind, times, attributes, events, status, and the code that called `end()`. A span not ended (an exit before `end()` included) is lost.
- A span is exported under its tracer's instrumentation scope: the name and version given to `getTracer()` (empty name, or no version, when not a string). Schema URL and scope attributes are ignored. The package's own spans, and those of `Observability::trace()`, `recordSpan()` and the hook channel, are under the package's scope.
- A span whose context was read (by a log processor, a propagator, a child span) is kept whatever its duration: its id may be in a log.
- `setStatus()` follows the OpenTelemetry rules. `recordException()` adds an `exception` event with the exception's type and message. Error status descriptions and exception messages (`exception.message` attributes included) go through the [message rule](errors.md#what-leaves-the-host).

Ignored or dropped: `setParent()` (placement is by time window, so a span with an asynchronous or remote parent is placed by its window), links, stack traces (`exception.stacktrace`), the deprecated `code.filepath`, `code.lineno`, `code.function` and `code.namespace` attributes, and the attributes [filtered for every span of yours](instrumentation.md).

## Metrics

Where [metrics](metrics.md) are exported, `Globals::meterProvider()` returns the package's provider, whether the trace is exported or not:

```php
use OpenTelemetry\API\Globals;

$meter = Globals::meterProvider()->getMeter('acme/shop', '1.2.0');
$meter->createCounter('shop.orders.placed', '{order}')->add(1, ['payment.method' => 'card']);
$meter->createHistogram('shop.import.duration', 's', null, ['ExplicitBucketBoundaries' => [1, 5, 15, 30, 60, 120, 300]])->record($seconds);
```

- Counters and histograms follow the rules of `Observability::get()->getMeter()` ([Metrics of your own code](metrics.md#metrics-of-your-own-code)) and are sent with the site's other metrics, with no attribute added. A histogram takes its boundaries from the `ExplicitBucketBoundaries` advice, else the defaults.
- An instrument is exported under its meter's instrumentation scope (the name and version given to `getMeter()`; a name that is not a string gives an empty one). Schema URL and scope attributes are ignored.
- Each meter name and version has its own instruments: two libraries using one metric name give two metrics, one per scope, each with its own kind, unit and boundaries. A name the package uses, such as `http.client.request.duration`, is likewise a separate metric under your scope; to add to the package's own, use `Observability::get()->getMeter()`. A backend that ignores the scope merges same-named metrics: add an attribute of your own (the library's name) to tell them apart.
- Inside one scope the first definition is kept: a later unit or boundaries are ignored with one warning, and the other kind gets an instrument that records nothing, with one line logged.
- Up-down counters, gauges, observable instruments and `batchObserve()` get the API's no-ops: nothing is recorded and no callback is called, since a PHP request cannot keep a value that goes up and down across requests.
- A point keeps the first 128 attribute entries (the iterable is read no further). `null` values are left out; the context argument is ignored.
- No method throws, `withRethrow()` included: a refused name or amount is logged and records nothing.

Where metrics are not exported, the API's no-op answers, or the provider an OpenTelemetry SDK registered.

## Limits

- An OTel span is not the tracer's current span while it runs: a REST dispatch started inside it does not nest in it.
- `Globals::propagator()` stays the API's no-op: code that injects the context through it writes nothing. Calls through the WordPress HTTP API get the `traceparent` header from the package itself ([Trace propagation](propagation.md)).
- With the bridge on and metrics exported, the package's meter provider answers before one an OpenTelemetry SDK registered globally.
- A plugin shipping its own unprefixed copy of `open-telemetry/api` shares class names with yours: which copy loads depends on the autoloader order, and a mix can end in an uncatchable fatal error. This is not supported; a plugin has to prefix the libraries it ships.

## Object Cache Pro

Object Cache Pro reports each Redis command through the `tracer` key of `WP_REDIS_CONFIG`. With `'tracer' => 'open-telemetry'` and the bridge on, each command is an `otel` span: the 1 ms default minimum drops the fast ones (counted in `wp.otel.dropped_spans_count`) and keeps failed ones.

The key also takes a callable, called with each command as a closure and its name. Through `trace()` this needs no OpenTelemetry package:

```php
use n5s\WpObservability\Observability;
use n5s\WpObservability\Trace\SpanKind;

function my_redis_tracer(\Closure $command, string $method): mixed
{
    return Observability::get()->trace($method, $command, ['db.system' => 'redis'], SpanKind::Client);
}

define('WP_REDIS_CONFIG', [
    // other options
    'tracer' => 'my_redis_tracer',
]);
```

These are `custom` spans, with no minimum by default: every command takes a place in `withSpansLimit()`, ahead of the page's own spans. Set one, for example `withSpanMinDuration(1.0, 'custom')` (it applies to every `custom` span of the site).
