# New Relic

New Relic takes the package's traces, log records and metrics over OTLP. It stores the metrics' delta points as they are.

## Setup

New Relic lists its keys under API keys (user menu). The OTLP endpoint takes the ingest license key (type "Ingest - License"), not the browser key. Its [OTLP documentation](https://docs.newrelic.com/docs/opentelemetry/best-practices/opentelemetry-otlp/) is the reference for the endpoints of each region.

```bash
OTEL_SERVICE_NAME=my-site
OTEL_EXPORTER_OTLP_ENDPOINT=https://otlp.nr-data.net
OTEL_EXPORTER_OTLP_HEADERS="api-key=<license key>"
OTEL_METRICS_EXPORTER=otlp
```

For an account in the EU region, the endpoint is `https://otlp.eu01.nr-data.net`. The package appends `/v1/traces`, `/v1/logs` and `/v1/metrics` to the endpoint ([Endpoint](../configuration.md#endpoint)). Leave `OTEL_METRICS_EXPORTER` unset if you do not want metrics.

In the browser, New Relic's agent does not read a server context: add the trace id as an attribute, see the [recipe](../browser-sdks.md#new-relic-and-posthog).

## What it looks like

Screenshots of a demo WooCommerce shop, taken in December 2026 with wp-observability 0.1.

A product page's trace: time consumed by segment, then the PHP request with its phases (`wp.bootstrap`, `wp.plugins`, `wp.init`, `wp.template`), blocks, grouped SQL queries and a call to the supplier's API.

[![New Relic transaction trace of a product page](../assets/screenshots/newrelic/transaction-trace.webp)](../assets/screenshots/newrelic/transaction-trace.webp)

The service's transactions, named by route: share of time consumed, throughput and a list of sampled traces.

[![New Relic transactions of the demo shop](../assets/screenshots/newrelic/transactions.webp)](../assets/screenshots/newrelic/transactions.webp)

The Databases view, built from the SQL spans: the most time-consuming operations by table, with their time, query time and throughput.

[![New Relic databases view](../assets/screenshots/newrelic/databases.webp)](../assets/screenshots/newrelic/databases.webp)

Log records, with a warning opened: its attributes, the transaction name, the `trace.id` and `span.id`, and the distributed trace it belongs to.

[![New Relic logs with a warning opened](../assets/screenshots/newrelic/logs.webp)](../assets/screenshots/newrelic/logs.webp)

Web vitals from the browser agent: LCP, INP and CLS, then the same figures for each page URL.

[![New Relic browser web vitals](../assets/screenshots/newrelic/web-vitals.webp)](../assets/screenshots/newrelic/web-vitals.webp)

A dashboard built on the metrics, spans and log records: request rate, response time, PHP CPU time, peak memory, SQL queries, server errors, cache hit ratio, slowest queries, outgoing calls, transactions, plugin load and block render times.

[![New Relic dashboard of a WordPress shop](../assets/screenshots/newrelic/dashboard.webp)](../assets/screenshots/newrelic/dashboard.webp)
