# wp-observability

[![Latest Version](https://img.shields.io/github/release/nlemoine/wp-observability.svg?style=flat-square)](https://github.com/nlemoine/wp-observability/releases)
[![Software License](https://img.shields.io/packagist/l/n5s/wp-observability.svg?style=flat-square)](https://packagist.org/packages/n5s/wp-observability)
[![Build Status](https://img.shields.io/github/actions/workflow/status/nlemoine/wp-observability/qa.yml?style=flat-square&branch=main)](https://github.com/nlemoine/wp-observability/actions/workflows/qa.yml?query=branch%3Amain++)
[![Code Coverage](https://img.shields.io/codecov/c/github/nlemoine/wp-observability/main?style=flat-square)](https://app.codecov.io/gh/nlemoine/wp-observability/)
[![Total Downloads](https://img.shields.io/packagist/dt/n5s/wp-observability.svg?style=flat-square)](https://packagist.org/packages/n5s/wp-observability/stats)

OpenTelemetry traces, metrics and logs for WordPress, sent to any OTLP backend. The package measures each request and WP-CLI run once, and hands the same data to that backend, a `Server-Timing` header and your browser RUM SDK. The data model follows OpenTelemetry, but the package does not depend on the OpenTelemetry SDK.

## Features

- Traces: one root span per request, named after what WordPress served (`GET single.post`, `GET /wp/v2/posts/{id}`, `wp post list`), the chain of WordPress phases, and on exported traces the outgoing HTTP calls, plugin loads, theme and block rendering, and a sample of SQL queries, each attributed to the plugin, theme or core code that caused it.
- Errors: PHP errors, uncaught exceptions and fatal errors become log records and span events, without changing what the site shows or logs.
- Logs: a PSR-3 logger, a Monolog handler and a WordPress action, plus [log channels](docs/log-channels.md) for the failures WordPress reports without a PHP error (failed queries, HTTP calls, mails, cron, REST, updates).
- Metrics (opt-in): request duration, peak memory, CPU time, query and cache counts, outgoing-call and SQL durations, and your own counters and histograms.
- Your own code: spans, logs and metrics through a PHP API, WordPress actions for plugins that cannot require the package, or the OpenTelemetry API.
- Propagation: incoming and outgoing W3C `traceparent`, so services the site calls join its trace, and the trace context handed to the browser.
- Export: OTLP/JSON over HTTP to any OpenTelemetry Collector or backend, after the response is sent where PHP allows it, with batching, retries and gzip. A [spool](docs/spool.md) (local files or Redis) takes the export out of the request on hosts that cannot run a Collector.
- Failure containment: a failure of the package never reaches the site; it goes to your PSR-3 logger.

A front request on a classic theme, exported with SQL detail (shortened):

```
GET single.post
├── wp.bootstrap
│   └── object-cache.php
├── wp.plugins
│   ├── woocommerce/woocommerce.php
│   │   └── SELECT wp_options
│   └── wp.plugins_loaded
├── wp.theme
├── wp.init
├── wp.loaded
├── wp.main
│   └── wp.query
│       └── SELECT wp_posts
├── wp.template
│   ├── wp.template_part (header.php)
│   │   └── wp.head
│   ├── wp.loop
│   │   └── wp.content
│   │       └── GET www.youtube.com
│   └── wp.template_part (footer.php)
│       └── wp.footer
└── wp.shutdown
```

## Requirements

- PHP 8.3 or later.
- WordPress 6.9 or later, installed with Composer (Bedrock, WP Starter or similar).
- A PSR-18 HTTP client for the export.

## Installation

```bash
composer require n5s/wp-observability
```

The export needs a PSR-18 HTTP client and PSR-17 factories. [`art4/requests-psr18-adapter`](https://github.com/Art4/WP-Requests-PSR18-Adapter) wraps the Requests library WordPress ships and provides all three. It is GPL-3.0-or-later, so it is suggested rather than required:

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

Without any endpoint, `withServerTiming()` alone shows the phases of each page in the browser's devtools for administrators.

Configuration comes from the standard `OTEL_*` environment variables (sampling, headers, timeouts, compression, metrics) and from the builder's `with*()` methods: see [Configuration](docs/configuration.md). Under PHP-FPM the export runs after the response is sent; under mod_php the visitor waits for it, which [End of request](docs/end-of-request.md) explains, with the ways around it.

Your own code then records through `Observability::get()`, which does nothing when the package is off:

```php
use n5s\WpObservability\Observability;

$order = Observability::get()->trace('checkout.payment', static fn () => $gateway->charge($cart));
Observability::get()->getLogger()->warning('Stock low for {sku}', ['sku' => $sku]);
```

## Documentation

The full reference lives in [`docs/`](docs/README.md), also published at [wp-observability.n5s.dev](https://wp-observability.n5s.dev):

- Getting started: [Configuration](docs/configuration.md).
- Reading a trace: [Root span](docs/root-span.md), [Phases](docs/phases.md), [Detail spans](docs/detail-spans.md).
- Errors and logs: [Errors](docs/errors.md), [Logs](docs/logs.md), [Log channels](docs/log-channels.md).
- Metrics: [Metrics](docs/metrics.md).
- Instrumentation: [Instrumenting your own code](docs/instrumentation.md), [OpenTelemetry bridge](docs/opentelemetry.md).
- Browser: [Browser trace context](docs/browser.md), [Browser SDK recipes](docs/browser-sdks.md).
- Runtime: [WP-CLI](docs/wp-cli.md), [Trace propagation](docs/propagation.md), [Server-Timing](docs/server-timing.md), [End of request](docs/end-of-request.md), [OpenTelemetry Collector](docs/collector.md), [Spool](docs/spool.md).
- Backends: [Better Stack](docs/backends/betterstack.md), [Grafana](docs/backends/grafana.md), [Honeycomb](docs/backends/honeycomb.md), [New Relic](docs/backends/newrelic.md), [OpenObserve](docs/backends/openobserve.md), [Sentry](docs/backends/sentry.md), [SigNoz](docs/backends/signoz.md): setup and screenshots.

## Not supported

- Spans for hooks, transients and object cache calls, or for HTTP calls made outside the WordPress HTTP API. Your own code or the [OpenTelemetry bridge](docs/opentelemetry.md) can record them.
- Returned rows and full backtraces on SQL spans.
- Protobuf export: the package sends OTLP/JSON over HTTP only.
- Gauges, up-down counters and observable instruments among your own metrics: counters and histograms only.
- Trusting an incoming `traceparent` from some callers only. Any client can join a trace and, under a parent-based sampler, force its export: choose a sampler that is not parent-based, or `OTEL_PROPAGATORS=none` ([Trace propagation](docs/propagation.md)).
- Remembering a failed endpoint from one request to the next. Export to a [Collector](docs/collector.md) on the same host, or use the [spool](docs/spool.md).
- Spool stores other than local files and a single Redis server. WP-CLI runs always send directly.
- Classic (non-Composer) WordPress installs.

Out of scope: depending on the OpenTelemetry SDK, and shipping browser JavaScript. The package hands the trace context to the RUM SDK you already run.

## Status

Early. Releases are `0.x` and the API may change between minor versions.

## Development

```bash
composer install
composer qa          # coding standards, PHPStan, Rector, unit and integration tests
composer test:http   # HTTP suite in Docker (nginx with PHP-FPM, Apache with mod_php), needs Docker Compose v2
```

## License

MIT.
