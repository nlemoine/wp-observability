# Honeycomb

Honeycomb takes the package's traces, log records and metrics over OTLP. Traces and logs land in a dataset named after `service.name`.

## Setup

Honeycomb shows the API keys of an environment under Manage Environments, API Keys, on the Ingest tab: use an ingest key. Its [OpenTelemetry documentation](https://docs.honeycomb.io/send-data/opentelemetry/) is the reference for the endpoints and headers (`https://api.honeycomb.io` for the US, `https://api.eu1.honeycomb.io` for the EU).

```bash
OTEL_SERVICE_NAME=my-site
OTEL_EXPORTER_OTLP_ENDPOINT=https://api.honeycomb.io
OTEL_EXPORTER_OTLP_HEADERS="x-honeycomb-team=<ingest key>"
OTEL_METRICS_EXPORTER=otlp
OTEL_EXPORTER_OTLP_METRICS_HEADERS="x-honeycomb-team=<ingest key>,x-honeycomb-dataset=<metrics dataset>"
```

The package appends `/v1/traces`, `/v1/logs` and `/v1/metrics` to the endpoint ([Endpoint](../configuration.md#endpoint)). A per-signal variable replaces the generic one, so the metrics headers repeat the key. The `x-honeycomb-dataset` header names the dataset that receives the metrics; Honeycomb's documentation says when it is needed. Leave `OTEL_METRICS_EXPORTER` unset if you do not want metrics.

In the browser, Honeycomb's web SDK continues the server trace from the `traceparent` meta once you copy the header into it: see the [recipe](../browser-sdks.md#honeycomb).

## What it looks like

Screenshots of a demo WooCommerce shop, taken in December 2026 with wp-observability 0.1.

A product page trace of 39 spans: the request span, then the WordPress phases, WooCommerce blocks and a call to the supplier's API, with the root span's attributes (route, CPU time, peak memory, query count, cache hits and misses) in the side panel.

[![Honeycomb trace waterfall of a product page](../assets/screenshots/honeycomb/trace-waterfall.webp)](../assets/screenshots/honeycomb/trace-waterfall.webp)

A query on the server spans, grouped by transaction name: a heatmap of the duration, the 95th percentile and the number of requests for each.

[![Honeycomb query on server spans grouped by transaction](../assets/screenshots/honeycomb/query.webp)](../assets/screenshots/honeycomb/query.webp)

BubbleUp on the slowest requests of the heatmap: for each attribute, how the selected requests differ from the rest, such as the transaction name, the post type, the template type, the route and the number of database queries.

[![Honeycomb BubbleUp on the slowest requests](../assets/screenshots/honeycomb/bubbleup.webp)](../assets/screenshots/honeycomb/bubbleup.webp)
