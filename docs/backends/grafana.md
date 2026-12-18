# Grafana

Grafana takes the package's traces and log records over OTLP, into Tempo and Loki. Metrics go to Prometheus or Mimir through a Collector or Grafana Alloy (see below).

## Setup

Grafana Cloud shows the OTLP endpoint and generates the access token on the OpenTelemetry tile of your stack. Its [OTLP documentation](https://grafana.com/docs/grafana-cloud/send-data/otlp/send-data-otlp/) is the reference for both. The endpoint depends on the stack's region. The credentials are Basic auth: the instance ID as user name and the access policy token as password, base64 encoded.

```bash
OTEL_SERVICE_NAME=my-site
OTEL_EXPORTER_OTLP_ENDPOINT=https://otlp-gateway-<region>.grafana.net/otlp
OTEL_EXPORTER_OTLP_HEADERS="Authorization=Basic%20<base64 of instance ID:token>"
```

The package appends `/v1/traces` and `/v1/logs` to the endpoint ([Endpoint](../configuration.md#endpoint)).

The package sends its metrics as delta points, and Prometheus keeps running totals (its own OTLP receiver refuses delta points by default): send the metrics through a Collector or Alloy that adds the points up, as described in [Collector](../collector.md#metrics).

A self-hosted Grafana stack receives OTLP through Grafana Alloy or an OpenTelemetry Collector in front of Tempo, Loki and Prometheus: point the endpoint at it ([Collector](../collector.md)).

In the browser, Grafana Faro reads the server trace from the `traceparent` header and needs nothing added: see the [recipe](../browser-sdks.md#grafana-faro).

## What it looks like

Screenshots of a demo WooCommerce shop, taken in December 2026 with wp-observability 0.1, in the `grafana/otel-lgtm` image (Grafana with Tempo, Loki and Prometheus).

A product page in Tempo: the PHP request with its phases, plugin loads, block renders, a SQL query and a call to the supplier's API. The trace has 41 spans and lasts 205.87 ms.

[![Grafana trace waterfall of a product page](../assets/screenshots/grafana/trace-waterfall.webp)](../assets/screenshots/grafana/trace-waterfall.webp)

Log records in Loki: a volume chart of errors and warnings, then the lines with the transaction name and the trace id next to each message.

[![Grafana logs of a WordPress shop](../assets/screenshots/grafana/logs.webp)](../assets/screenshots/grafana/logs.webp)

A dashboard built on the metrics: requests per second, response time, PHP CPU time, peak memory, SQL queries per request, server errors, object cache hit ratio, slowest queries, outgoing calls, a table of transactions, plugin load times and block render times.

[![Grafana dashboard of a WordPress shop](../assets/screenshots/grafana/dashboard.webp)](../assets/screenshots/grafana/dashboard.webp)
