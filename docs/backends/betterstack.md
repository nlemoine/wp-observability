# Better Stack

Better Stack takes the package's traces, log records and metrics over OTLP.

## Setup

Create an OpenTelemetry source in Better Stack: it gives you an ingesting host and a source token. Better Stack's [OpenTelemetry documentation](https://betterstack.com/docs/logs/open-telemetry/) is the reference for both.

```bash
OTEL_SERVICE_NAME=my-site
OTEL_EXPORTER_OTLP_ENDPOINT=https://<ingesting host>
OTEL_EXPORTER_OTLP_HEADERS="Authorization=Bearer%20<source token>"
OTEL_METRICS_EXPORTER=otlp
```

The package appends `/v1/traces`, `/v1/logs` and `/v1/metrics` to the endpoint ([Endpoint](../configuration.md#endpoint)). Leave `OTEL_METRICS_EXPORTER` unset if you do not want metrics.

Better Stack turns the delta points into running totals when they arrive, and drops a point stamped earlier than the last one of its series: keep the per-worker identity on ([One identity per PHP worker](../metrics.md#one-identity-per-php-worker)).

The package's log records carry their trace. Logs your site sends to Better Stack through its own Monolog handler need the ids added: see [Trace ids in your Monolog records](../logs.md#trace-ids-in-your-monolog-records).

In the browser, Better Stack's JavaScript tag continues the server trace from `traceparent`: see the [recipe](../browser-sdks.md#better-stack).

## What it looks like

Screenshots of a demo WooCommerce shop, taken in December 2026 with wp-observability 0.1.

A product page: the JavaScript tag's page load and the PHP request in one trace, with the phases, blocks, a SQL query and a call to the supplier's API. Rows named only by the service with a dim bar are Better Stack's own rows for the time of a parent not covered by its children, not spans.

[![Better Stack trace waterfall of a product page](../assets/screenshots/betterstack/trace-waterfall.webp)](../assets/screenshots/betterstack/trace-waterfall.webp)

Explore, filtered on root spans: the latency of each request over time, the root spans ranked by the time they consume, and the request throughput by transaction name.

[![Better Stack Explore on root spans](../assets/screenshots/betterstack/explore-traces.webp)](../assets/screenshots/betterstack/explore-traces.webp)

Log records, with a warning opened: its resource attributes, the transaction name, the request attributes and the trace and span ids it belongs to.

[![Better Stack logs with a warning opened](../assets/screenshots/betterstack/logs.webp)](../assets/screenshots/betterstack/logs.webp)

A dashboard built on the metrics: request rate, response time, PHP CPU time, peak memory, SQL queries, cache hit ratio, slowest queries, outgoing calls, transactions, plugin load and block render times.

[![Better Stack dashboard of a WordPress shop](../assets/screenshots/betterstack/dashboard.webp)](../assets/screenshots/betterstack/dashboard.webp)
