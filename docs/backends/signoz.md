# SigNoz

SigNoz takes the package's traces, log records and metrics over OTLP. It keeps every delta point and adds them up at query time ([Straight to a backend](../metrics.md#straight-to-a-backend)).

## Setup

On SigNoz Cloud, the ingestion key is under Settings, Ingestion, which also shows the ingestion URL for your region. Its [ingestion documentation](https://signoz.io/docs/ingestion/signoz-cloud/overview/) is the reference.

```bash
OTEL_SERVICE_NAME=my-site
OTEL_EXPORTER_OTLP_ENDPOINT=https://ingest.<region>.signoz.cloud:443
OTEL_EXPORTER_OTLP_HEADERS="signoz-ingestion-key=<ingestion key>"
OTEL_METRICS_EXPORTER=otlp
```

A self-hosted SigNoz listens for OTLP over HTTP on port 4318 and needs no key ([Docker install](https://signoz.io/docs/install/docker/)).

```bash
OTEL_SERVICE_NAME=my-site
OTEL_EXPORTER_OTLP_ENDPOINT=http://<signoz host>:4318
OTEL_METRICS_EXPORTER=otlp
```

The package appends `/v1/traces`, `/v1/logs` and `/v1/metrics` to the endpoint ([Endpoint](../configuration.md#endpoint)). Leave `OTEL_METRICS_EXPORTER` unset if you do not want metrics.

SigNoz has no browser SDK of its own: use the OpenTelemetry JS [recipe](../browser-sdks.md#opentelemetry-js).

## What it looks like

Screenshots of a demo WooCommerce shop, taken in December 2026 with wp-observability 0.1, from a self-hosted SigNoz.

A product page: the PHP request with its phases, blocks and a call to the supplier's API, shown as a flame graph and a waterfall of 39 spans.

[![SigNoz trace waterfall of a product page](../assets/screenshots/signoz/trace-waterfall.webp)](../assets/screenshots/signoz/trace-waterfall.webp)

Traces explorer, as a time series of the 95th percentile of the duration of server spans, grouped by span name (one line per transaction name).

[![SigNoz traces explorer grouped by transaction](../assets/screenshots/signoz/explore-traces.webp)](../assets/screenshots/signoz/explore-traces.webp)

Log records, with an uncaught exception opened: its stack trace, the code location, the transaction name, the resource attributes and the trace it belongs to.

[![SigNoz logs with an uncaught exception](../assets/screenshots/signoz/logs.webp)](../assets/screenshots/signoz/logs.webp)

A dashboard built on the spans, log records and metrics: request rate, response time, PHP CPU time, peak memory, SQL queries, cache hit ratio, server errors, slowest queries, outgoing calls, transactions, plugin load and block render times.

[![SigNoz dashboard of a WordPress shop](../assets/screenshots/signoz/dashboard.webp)](../assets/screenshots/signoz/dashboard.webp)
