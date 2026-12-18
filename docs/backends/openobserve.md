# OpenObserve

OpenObserve (Cloud or self-hosted) takes the package's traces and log records over OTLP. Metrics go through a Collector (see below).

## Setup

OpenObserve shows the endpoint and a ready-to-use `Authorization` header under Data, Data sources, Custom, Traces. Its [OTLP documentation](https://openobserve.ai/docs/ingestion/logs/otlp/) is the reference for the endpoint and the credentials.

```bash
OTEL_SERVICE_NAME=my-site
OTEL_EXPORTER_OTLP_ENDPOINT=http://<host>:5080/api/<organization>
OTEL_EXPORTER_OTLP_HEADERS="Authorization=Basic%20<base64 of email:password>"
```

The package appends `/v1/traces` and `/v1/logs` to the endpoint ([Endpoint](../configuration.md#endpoint)). On OpenObserve Cloud, the endpoint is the one shown on that page.

The package sends its metrics as delta points, and OpenObserve's documentation does not say whether it takes them. Send the metrics through a Collector that adds the points up: see [Metrics](../collector.md#metrics).

In the browser, OpenObserve's SDK continues the server trace from its own `o2-trace-*` metas, not from `traceparent`: see the [recipe](../browser-sdks.md#openobserve).

## What it looks like

Screenshots of a demo WooCommerce shop, taken in December 2026 with wp-observability 0.1.

A product page: the PHP request with its phases, blocks, SQL queries and a call to the supplier's API.

[![OpenObserve trace waterfall of a product page](../assets/screenshots/openobserve/trace-waterfall.webp)](../assets/screenshots/openobserve/trace-waterfall.webp)

A request that failed with a 500: the span's Error tab shows the exception type, its message and the stack trace.

[![OpenObserve trace with an uncaught exception](../assets/screenshots/openobserve/trace-error.webp)](../assets/screenshots/openobserve/trace-error.webp)

Log records of severity warning and above, with the transaction name and the URL path as columns.

[![OpenObserve logs](../assets/screenshots/openobserve/logs.webp)](../assets/screenshots/openobserve/logs.webp)

A dashboard built on the metrics and spans: request rate, response time, PHP CPU time, peak memory, SQL queries, cache hit ratio, slowest queries, outgoing calls, transactions, plugin load and block render times.

[![OpenObserve dashboard of a WordPress shop](../assets/screenshots/openobserve/dashboard.webp)](../assets/screenshots/openobserve/dashboard.webp)
