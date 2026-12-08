# Instrumenting your own code

Your code can record spans of its own: a checkout step, an import, a call the WordPress HTTP API does not see. Each is a [detail span](detail-spans.md), recorded on exported traces only, once the measured code has ended (an unended measure cannot damage the trace). It is placed by its time window: whatever overlaps in time nests, related or not. It carries the calling code (`code.*`, and `wp.component.*` when a plugin, theme, drop-in or core owns the file; other files keep an absolute path).

| Type | Spans | Default minimum |
|---|---|---|
| `custom` | spans asked for by name (PHP API, hook channel) | 0: always kept |
| `otel` | spans of code using the OpenTelemetry API ([bridge](opentelemetry.md)) | 1 ms |

A span with an error status or an exception event is kept whatever its duration. Spans past `withSpansLimit()`, under the minimum or past the size budget are counted in `wp.custom.dropped_spans_count` and `wp.otel.dropped_spans_count`.

Names are exported as written: keep them few and stable (a step, not an id), and put what varies in attributes. What the package keeps off its own spans is dropped from yours: stack traces (`exception.stacktrace`), SQL statements and their parameters (`db.query.text`, `db.statement`, …), query strings (`url.query`, `http.target`) and credential headers. URLs (`url.full`, `url.original`, `http.url`) are redacted like the package's [HTTP spans](detail-spans.md#http-spans), and `exception.message` goes through the [message rule](errors.md#what-leaves-the-host). A span, and each of its events, keeps its first 128 attributes; each text is cut at 2,000 bytes, each list at 128 items.

A trace keeps your spans while their estimated size stays within 4 MiB (gRPC's default maximum message): the bytes of names, status descriptions, keys and texts, events included, plus a fixed cost per span, value and list item. Texts that JSON escapes heavily (control bytes, invalid UTF-8) make the request larger than the estimate. The name, the keys and a `recordSpan()` status description are not cut, so a huge one costs its span. A span past the budget is dropped and counted; a smaller one later still fits.

## The PHP API

`Observability::get()` returns the object of the boot. Before the boot, or when observability is disabled or failed, it returns one that records nothing, so no guard is needed.

`trace()` runs a callback and records a `custom` span around it:

```php
use n5s\WpObservability\Observability;
use n5s\WpObservability\Trace\SpanKind;

$order = Observability::get()->trace(
    'checkout.payment',
    static fn () => $gateway->charge($cart),
    ['payment.gateway' => 'stripe'],   // optional attributes
    SpanKind::Client,                  // optional, SpanKind::Internal by default
);
```

- The callback runs exactly once; its return value or exception comes back untouched. A throwing callback gives an error status, `error.type` and an `exception` event (type and message, no stack trace).
- The callback takes no argument: give the attributes in the call. A REST dispatch started inside it is not nested in it.
- A callback that ends the request (`wp_send_json()`, `wp_die()`, `exit`) still gets its span, ended when the `shutdown` action starts.

`recordSpan()` records a `custom` span from two `getClock()` timestamps, for a start and an end in different places. Call it when the span ends:

```php
$observability = Observability::get();
$start = $observability->getClock()->now();
// ... later, somewhere else
$observability->recordSpan('import.batch', $start, $observability->getClock()->now(), ['import.rows' => $count]);
```

It also takes a `SpanKind` and a `StatusData`. Unlike everything else, the status description is exported as given: `StatusData::error($e->getMessage())` exports the exception message. A span starting before the root span (a timestamp in seconds, for example) is not recorded.

`safe()` calls back with the `Tracer`, inside the failure boundary, only when a tracer exists and has not ended (to set a root attribute, for example). Otherwise, or when the callback fails, it returns `null`:

```php
use n5s\WpObservability\Trace\Tracer;

Observability::get()->safe(static fn (Tracer $tracer) => $tracer->getRootSpan()->setAttribute('shop.currency', 'EUR'));
```

`getTracer()` gives the tracer directly, but it throws on misuse and a span left open on it captures everything after it: prefer the methods above.

### Recording an exception

`recordException()` keeps an exception your code caught and handled (a failed payment retried later, an import row skipped):

```php
use n5s\WpObservability\Logs\Severity;

try {
    $gateway->charge($cart);
} catch (PaymentException $exception) {
    Observability::get()->recordException($exception, ['payment.gateway' => 'stripe']);
    // … handle it
}
```

- It writes one [log record](logs.md), trace exported or not: type, message (through the [message rule](errors.md#what-leaves-the-host)), stack trace and your attributes, at severity `ERROR` unless you give another.
- It adds an `exception` event on the open span, without a stack trace or error status (you handled it).
- It counts with the [captured errors](errors.md#one-record-per-distinct-error): a repeat (same class, file, line and message) is counted on the first record, and the limit applies.
- Attributes are cut like the [PSR-3 logger's](logs.md#the-psr-3-logger) context (2,000 bytes a text, 128 items a list), but nested values and objects are left out rather than kept as JSON. The record shares that logger's bounds: past them, the record and the event are dropped and counted with the errors past the limit. The exception is still recorded if it ends the request.
- The same object reaching the exception handler later, uncaught, makes no second record; the request is marked as failed.
- For a handler that renders the error page itself (Whoops, an owner registered after `wp_loaded`), call it from that handler with `Severity::Fatal`.
- It works with `withErrorHandler(false)`. Before the boot, or when observability is disabled, it does nothing.

### Recording a metric

`getMeter()` gives counters and histograms of your own, recorded and sent with the request's metrics wherever [metrics](metrics.md) are exported, trace exported or not:

```php
$meter = Observability::get()->getMeter();
$meter->createCounter('newsletter.mails.sent', '{mail}')->add(count($recipients), ['newsletter.list' => 'weekly']);
$meter->createHistogram('shop.import.duration', 's', null, [1, 5, 15, 30, 60, 120, 300])->record($seconds);
```

Elsewhere every call does nothing. Names, boundaries, attributes and mistakes are covered in [Metrics of your own code](metrics.md#metrics-of-your-own-code).

## The hook channel

A plugin or theme that cannot require the package uses two actions:

```php
do_action('wp_observability/start', 'checkout.payment', ['payment.gateway' => 'stripe']);
// … the code to time …
do_action('wp_observability/stop', 'checkout.payment', ['payment.status' => 'paid']);
```

Without the package, or on a trace that is not exported, they do nothing. The pair gives one `custom` span named after the timer, attributed to the code that fired the stop, with the attributes of the start, then of the stop.

- A timer is its name: different names may overlap, a second start of an open name restarts it, and at most 64 are open at once (the oldest is dropped).
- A stop without a start, a start never stopped, or an `exit` in between records nothing.
- A name that is not a non-empty string is silently ignored; attributes that are not an array count as none.

### Logging through an action

A third action is the PSR-3 logger's `log()`, with a level, a message and a context:

```php
do_action('wp_observability/log', 'warning', 'Stock low for {sku}', ['sku' => $sku, 'left' => 2]);
```

Each call is one [log record](logs.md#the-psr-3-logger), as from `getLogger()->log()`: same [minimum level](logs.md#the-minimum-level) and [context rule](logs.md#context-values), a throwable under `exception` as the record's exception, the package's instrumentation scope. Without the package the action has no listener.

- The level is one of the eight PSR-3 levels as a string, in any case. The message is a string or a `Stringable`. Anything else (a `Stringable` level, a missing message as in `do_action('wp_observability/log', 'error')`) silently records nothing.
- A context that is not an array counts as none.
- A `Stringable` message whose `__toString()` throws is contained, and the failure is logged through `withLogger()`.

### Metrics through actions

Two more actions record into the meter of `getMeter()`:

```php
do_action('wp_observability/counter', 'newsletter.mails.sent', 3, ['newsletter.list' => 'weekly'], '{mail}');
do_action('wp_observability/histogram', 'shop.import.duration', 42.5, ['import.source' => 'csv'], 's', [1, 5, 15, 30, 60, 120, 300]);
```

The arguments are a name, an amount, attributes and a unit, plus the boundaries for a histogram. The counter's amount defaults to 1: `do_action('wp_observability/counter', 'newsletter.mails.sent')` adds one to the counter above, which keeps its unit. An instrument made by an action has no description. The actions have a listener only where metrics are exported.

- A name that is not a non-empty string, or an amount that is not an integer or a finite float of zero or more (a numeric string is not), silently records nothing. Attributes that are not an array count as none; a unit that is not a string or boundaries that are not an array count as not given.
- Actions and `getMeter()` share one instrument per name, with its first definition, as a counter or a histogram, not both ([Metrics of your own code](metrics.md#metrics-of-your-own-code)). A meter of the [OpenTelemetry bridge](opentelemetry.md#metrics) has instruments of its own.
- The meter's own refusals are logged like any package failure: a name outside the syntax, a non-ASCII unit or non-increasing boundaries on the call that creates the instrument, a name used by the other kind.

## A collector of your own

A collector implements `CollectorInterface` and is added from a plugin or mu-plugin, after the boot:

```php
Observability::get()->getCollectors()->add(new OrderCollector());
```

Its `register()` runs at once, inside the failure boundary: a throwing collector is logged. After a disabled or failed boot it is queued and never runs; before any boot it is lost.

It listens through `getHooks()`, like the built-in collectors: callbacks run inside the failure boundary, `addActionLast()` and `addFilterSideEffectLast()` run after every other callback, and `addFilterSideEffect()` observes a filter without changing its value (with `acceptedArgs` below 1, nothing is registered and the mistake is logged). Record through `recordSpan()` or `trace()` to get the limit, the minimum duration and the attribution:

```php
use n5s\WpObservability\Collector\CollectorInterface;
use n5s\WpObservability\Observability;
use n5s\WpObservability\Trace\Tracer;

final class OrderCollector implements CollectorInterface
{
    private ?int $start = null;

    public function register(Tracer $tracer): void
    {
        $observability = Observability::get();
        $hooks = $observability->getHooks();
        $hooks->addAction('woocommerce_before_checkout_process', function () use ($observability): void {
            $this->start = $observability->getClock()->now();
        }, 10, 0);
        $hooks->addActionLast('woocommerce_checkout_order_processed', function () use ($observability): void {
            if ($this->start !== null) {
                $observability->recordSpan('woocommerce.checkout', $this->start, $observability->getClock()->now());
            }
        }, 0);
    }
}
```

What a collector records on the `Tracer` directly has no limit and no minimum duration.

## A consumer of your own

Consumers are span processors (`SpanProcessorInterface`), flushed at the end of the request like the built-in ones:

```php
Observability::get()->safe(static fn (Tracer $tracer) => $tracer->addSpanProcessor(new MyProcessor()));
```

A [log record](logs.md) processor (`LogRecordProcessorInterface`) gets every record emitted after the call, trace exported or not, and is flushed before the span processors. Before a boot, or when observability is disabled, the call does nothing.

```php
Observability::get()->addLogRecordProcessor(new MyLogRecordProcessor());
```

## Naming the transaction

`setTransactionName()` replaces the name the package gives the root span, and writes `http.route` when a route is given:

```php
Observability::get()->setTransactionName('shop.product', '/shop/{product}');
```

The name is applied at the call and again at the end of the request, after the package's own naming; the last call wins. Give a route template, never a URL, which would make one name per page. With [metrics](metrics.md#cardinality) on, each distinct name adds a series to every request metric: six for one context, more on the duration, which also splits by method, status and route. The package's names start with the method (`GET single.post`); a name without one reads the same in the [transaction name meta](browser.md#the-transaction-name), which strips only the request's own method.

## Logging

`getLogger()` returns a PSR-3 logger: each call is a [log record](logs.md#the-psr-3-logger) correlated with the span open at that moment, exported whether the trace is or not. Before the boot, or when observability is disabled, it records nothing.

```php
Observability::get()->getLogger()->warning('Stock low for {sku}', ['sku' => $sku]);
```

`getSpanContext()` returns what a record written now belongs to: the trace id, the innermost open span's id (the root span's when none is open) and the sampled flag, or `null` before the boot and when observability is disabled. Use it to add trace ids to your own logs under the names your backend expects. For Monolog, use [the processor](logs.md#trace-ids-in-your-monolog-records), or export the records with [the Monolog handler](logs.md#the-monolog-handler).

```php
$context = Observability::get()->getSpanContext();
$context?->traceId->toString();  // 32 hex digits
$context?->spanId->toString();   // 16 hex digits
$context?->toTraceparent();      // 00-{trace id}-{span id}-01, or -00 when the trace is not exported
```
