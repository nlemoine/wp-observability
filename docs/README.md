# WP Observability

OpenTelemetry traces, logs and metrics for WordPress, sent to any OTLP backend. The package measures each request and WP-CLI run once, and hands the same data to that backend, to a `Server-Timing` header and to the RUM SDK you run in the browser. The data model follows OpenTelemetry, but the package does not depend on the OpenTelemetry SDK.

A product page of a WooCommerce shop, as OpenObserve shows its trace:

[![Trace of a WooCommerce product page in OpenObserve](assets/screenshots/home/trace.webp)](assets/screenshots/home/trace.webp)

The root span is named after what WordPress served, not after the URL. Each child is a WordPress phase, and the detail spans below them (plugin loads, blocks, SQL queries, outgoing calls) say which plugin, theme or core file caused them. The same data in [Better Stack](backends/betterstack.md), [Grafana](backends/grafana.md), [Honeycomb](backends/honeycomb.md), [New Relic](backends/newrelic.md), [OpenObserve](backends/openobserve.md), [Sentry](backends/sentry.md) and [SigNoz](backends/signoz.md): each page has the setup and screenshots.

## What it records

- Traces: one [root span](root-span.md) per request or WP-CLI command, the chain of WordPress [phases](phases.md), and on exported traces the [detail spans](detail-spans.md) for outgoing HTTP calls, plugin loads, theme and block rendering, and a sample of SQL queries.
- Errors: PHP errors, uncaught exceptions and fatal errors become log records and span events, without changing what the site shows or logs ([Errors](errors.md)).
- Logs: a PSR-3 logger, a Monolog handler and a WordPress action ([Logs](logs.md)), plus [log channels](log-channels.md) for the failures WordPress reports without a PHP error (failed queries, HTTP calls, mails, cron, REST, updates).
- Metrics, opt-in: request duration, peak memory, CPU time, query and cache counts, outgoing call and SQL durations, and counters and histograms of your own ([Metrics](metrics.md)).
- Your own code: spans, logs and metrics through a PHP API, WordPress actions for plugins that cannot require the package ([Instrumenting your own code](instrumentation.md)), or the [OpenTelemetry API](opentelemetry.md).
- Propagation: the W3C `traceparent` read on incoming requests and sent on outgoing calls ([Trace propagation](propagation.md)), and the trace context handed to the [browser](browser.md).
- Export: OTLP/JSON over HTTP after the response is sent where PHP allows it, with batching, retries and gzip ([End of request](end-of-request.md)). A [Collector](collector.md) next to the site or a [spool](spool.md) takes the export out of the request.
- Failure containment: a failure of the package never reaches the site. It goes to your PSR-3 logger.

## Requirements

- PHP 8.3 or later.
- WordPress 6.9 or later, installed with Composer (Bedrock, WP Starter or similar).
- A PSR-18 HTTP client for the export.

## Installation

```bash
composer require n5s/wp-observability
```

The export needs a PSR-18 HTTP client and PSR-17 factories. [`art4/requests-psr18-adapter`](https://github.com/Art4/WP-Requests-PSR18-Adapter) wraps the Requests library WordPress ships and provides all three. It is GPL-3.0-or-later, so the package suggests it rather than requires it:

```bash
composer require art4/requests-psr18-adapter
```

Any other PSR-18 client works: pass its factories as the second and third arguments of `withHttpClient()` when it does not implement them.

## Quick start

Point the package at an OpenTelemetry Collector or backend:

```bash
OTEL_SERVICE_NAME=my-site
OTEL_EXPORTER_OTLP_ENDPOINT=http://localhost:4318
```

Boot it in `wp-config.php` (or Bedrock's `config/application.php`), after the Composer autoloader and before `wp-settings.php`:

```php
use Art4\Requests\Psr\HttpClient;
use n5s\WpObservability\Bootstrap;

Bootstrap::fromEnvironment()
    ->withLogger($logger)                 // any PSR-3 logger, for the package's own warnings
    ->withHttpClient(new HttpClient([
        'connect_timeout' => 1,           // keep the client's timeouts short
        'timeout' => 2,
    ]))
    ->withServerTiming()                  // administrators get a Server-Timing header
    ->boot();
```

To check that it runs, log in as an administrator, open a page and look at the response's timing in the browser's devtools: the [`Server-Timing`](server-timing.md) header lists the phases that finished before the response left. This works without any endpoint.

Your own code then records through `Observability::get()`, which does nothing when the package is off:

```php
use n5s\WpObservability\Observability;

$order = Observability::get()->trace('checkout.payment', static fn () => $gateway->charge($cart));
Observability::get()->getLogger()->warning('Stock low for {sku}', ['sku' => $sku]);
```

## Where to go next

- Connecting a backend: [Configuration](configuration.md) covers the `OTEL_*` variables, the endpoint, sampling and the builder methods; the Backends pages give the setup of each platform, from [Better Stack](backends/betterstack.md) to [SigNoz](backends/signoz.md).
- Keeping pages fast: under PHP-FPM the export runs after the response is sent, under mod_php the visitor waits for it. [End of request](end-of-request.md) explains why and the ways around it: a [Collector](collector.md) on the same host, or the [spool](spool.md).
- Reading what you receive: [Root span](root-span.md), [Phases](phases.md) and [Detail spans](detail-spans.md) describe each span and attribute.
- Finding errors: start with [Errors](errors.md), then turn on the [log channels](log-channels.md) you need.
- Dashboards and alerts: [Metrics](metrics.md) lists what each request sends and what your backend has to add up.
- Joining browser and server: [Browser trace context](browser.md), then the [recipe](browser-sdks.md) for your RUM SDK.
- Command line and cron: [WP-CLI](wp-cli.md).

## Not supported

- Spans for hooks, transients and object cache calls, or for HTTP calls made outside the WordPress HTTP API. Your own code or the [OpenTelemetry bridge](opentelemetry.md) can record them.
- Returned rows and full backtraces on SQL spans.
- Protobuf export: the package sends OTLP/JSON over HTTP only.
- Gauges, up-down counters and observable instruments among your own metrics: counters and histograms only.
- Trusting an incoming `traceparent` from some callers only. Any client can join a trace and, under a parent-based sampler, force its export: choose a sampler that is not parent-based, or `OTEL_PROPAGATORS=none` ([Trace propagation](propagation.md)).
- Remembering a failed endpoint from one request to the next. Export to a [Collector](collector.md) on the same host, or use the [spool](spool.md).
- Spool stores other than local files and a single Redis server. WP-CLI runs always send directly.
- Classic (non-Composer) WordPress installs.

Out of scope: depending on the OpenTelemetry SDK, and shipping browser JavaScript. The package hands the trace context to the RUM SDK you already run.

## Status

Early. Releases are `0.x` and the API may change between minor versions. The source, issues and changelog live on [GitHub](https://github.com/nlemoine/wp-observability), and the package on [Packagist](https://packagist.org/packages/n5s/wp-observability).
