# Sentry

Sentry takes the package's traces and log records over OTLP. It takes no metrics: leave `OTEL_METRICS_EXPORTER` unset.

## Setup

Sentry shows the OTLP endpoint and the public key in the project settings, under Client Keys (DSN). Its [OTLP documentation](https://docs.sentry.io/concepts/otlp/direct/traces/) is the reference for both.

```bash
OTEL_SERVICE_NAME=my-site
OTEL_EXPORTER_OTLP_ENDPOINT=https://o123456.ingest.sentry.io/api/7891011/integration/otlp
OTEL_EXPORTER_OTLP_HEADERS="x-sentry-auth=sentry sentry_key=<public key>"
```

The package appends `/v1/traces` and `/v1/logs` to the endpoint ([Endpoint](../configuration.md#endpoint)).

In the browser, Sentry's SDK continues the server trace from its own `sentry-trace` meta, not from `traceparent`: see the [recipe](../browser-sdks.md#sentry-and-glitchtip).

## What it looks like

Screenshots of a demo WooCommerce shop, taken in December 2026 with wp-observability 0.1.

A product page: the browser SDK's page load, the PHP request below it with its phases, blocks, a SQL query and a call to the supplier's API.

[![Sentry trace waterfall of a product page](../assets/screenshots/sentry/trace-waterfall.webp)](../assets/screenshots/sentry/trace-waterfall.webp)

Explore traces, grouped by transaction name: the 95th percentile and the number of requests for each.

[![Sentry Explore traces grouped by transaction](../assets/screenshots/sentry/explore-traces.webp)](../assets/screenshots/sentry/explore-traces.webp)

Log records, with an uncaught exception opened: its stack trace, the code location, the transaction name and the trace it belongs to.

[![Sentry logs with an uncaught exception](../assets/screenshots/sentry/logs.webp)](../assets/screenshots/sentry/logs.webp)

A dashboard built on the spans and log records: request rate, response time, PHP CPU time, peak memory, SQL queries, cache hit ratio, slowest queries, outgoing calls, transactions, plugin load and block render times.

[![Sentry dashboard of a WordPress shop](../assets/screenshots/sentry/dashboard.webp)](../assets/screenshots/sentry/dashboard.webp)
