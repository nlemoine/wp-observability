# OpenTelemetry Collector

The [OpenTelemetry Collector](https://opentelemetry.io/docs/collector/) is a separate program that receives OTLP, queues it and forwards it to your backend. The package exports from the PHP worker at the end of each request and gives up after a few seconds ([End of request](end-of-request.md#the-export)). A Collector on the same host takes the data at once, keeps it on disk and retries the backend as long as you configure, so a PHP worker never waits for the backend.

A host that cannot run a Collector, shared hosting for example, can use the [spool](spool.md) instead. A site with a Collector does not need the spool.

## Pointing the package at it

Set the endpoint to the Collector, not to the backend:

```bash
OTEL_EXPORTER_OTLP_ENDPOINT=http://127.0.0.1:4318
```

- Leave compression off (`OTEL_EXPORTER_OTLP_COMPRESSION` unset or `none`): on the same host it costs CPU and saves nothing. The Collector compresses what it forwards.
- Move the backend's credentials (`OTEL_EXPORTER_OTLP_HEADERS`) from the site's environment to the Collector's.
- Give the HTTP client a timeout of about 1 second: a local Collector answers in far less, and refuses the connection at once when down.

## Configuration

A configuration for a Collector next to the site, with a queue on disk:

```yaml
extensions:
  file_storage:
    directory: /var/lib/otelcol/file_storage
    create_directory: true

receivers:
  otlp:
    protocols:
      http:
        endpoint: 127.0.0.1:4318

processors:
  memory_limiter:
    check_interval: 1s
    limit_mib: 256
    spike_limit_mib: 64
  delta_to_cumulative:
    max_stale: 5m
    max_streams: 10000

exporters:
  otlp_http:
    endpoint: https://otlp.example.com
    headers:
      Authorization: "Bearer ${env:BACKEND_TOKEN}"
    sending_queue:
      storage: file_storage
      queue_size: 5000
    retry_on_failure:
      initial_interval: 5s
      max_interval: 30s
      max_elapsed_time: 0s

service:
  extensions: [file_storage]
  pipelines:
    traces:
      receivers: [otlp]
      processors: [memory_limiter]
      exporters: [otlp_http]
    logs:
      receivers: [otlp]
      processors: [memory_limiter]
      exporters: [otlp_http]
    metrics:
      receivers: [otlp]
      processors: [memory_limiter, delta_to_cumulative]
      exporters: [otlp_http]
```

- `extensions.file_storage` holds the queue on disk. `create_directory: true` creates `file_storage` inside `/var/lib/otelcol`, which must exist and be writable by the Collector's user.
- `receivers.otlp` takes OTLP over HTTP on the loopback only, port 4318 (in a container, see [below](#which-distribution)).
- `processors.memory_limiter` refuses new data while the Collector's memory is above `limit_mib` minus `spike_limit_mib` (192 MiB here). Its documentation asks for it first in each pipeline.
- `processors.delta_to_cumulative` adds up the points each request sends into running totals ([Metrics](#metrics)). It does nothing until the site sets `OTEL_METRICS_EXPORTER=otlp`.
- `exporters.otlp_http` forwards to your backend: replace the endpoint and the header with what the backend asks for, and set `BACKEND_TOKEN` in the Collector's environment. It sends protobuf with gzip by default, which every OTLP backend takes.
- `sending_queue.storage` makes the queue persistent; the extension it names must also be listed under `service.extensions`. `queue_size` (default 1,000) counts requests, not spans: one per signal and batch the package sends, so one or two per page view that exports, plus one on every page view with metrics on.
- `retry_on_failure` writes out the default intervals but sets `max_elapsed_time` to `0s`: a batch is never dropped after five minutes of outage, so the queue size is what bounds an outage.

There is no `batch` processor: in front of a persistent queue it would hold data in memory, outside the queue. A site with much traffic can let the queue batch (`sending_queue.batch` in the Collector's exporter documentation).

`validate` checks a configuration without starting the Collector. It does not catch a `sending_queue.storage` that names an undeclared extension:

```bash
otelcol-contrib validate --config=collector.yaml
```

## Which distribution

The `file_storage` extension and the `delta_to_cumulative` processor are not in the core distribution (`otelcol`, image `otel/opentelemetry-collector`). Use the contrib distribution (`otelcol-contrib`, image `otel/opentelemetry-collector-contrib`) or a build of your own that includes them.

With Docker, the official contrib image runs as user 10001, which cannot write under `/var`. The configuration validates, but the Collector does not start until `/var/lib/otelcol` is a volume that user can write. A named volume is created owned by root, so give it to the user once before the Collector starts. The receiver must also listen on every interface, or the published port reaches nothing: set `receivers.otlp.protocols.http.endpoint` to `0.0.0.0:4318` in the mounted `collector.yaml`, and publish the port to the site only. For example with Docker Compose, on the host's loopback:

```yaml
services:
  collector:
    image: otel/opentelemetry-collector-contrib:0.165.0
    command: ["--config=/etc/otelcol/config.yaml"]
    environment:
      BACKEND_TOKEN: ${BACKEND_TOKEN}
    volumes:
      # The configuration above, its receiver's endpoint set to 0.0.0.0:4318.
      - ./collector.yaml:/etc/otelcol/config.yaml:ro
      - collector-storage:/var/lib/otelcol
    ports:
      - "127.0.0.1:4318:4318"
    depends_on:
      volume-permissions:
        condition: service_completed_successfully
    restart: unless-stopped

  # Runs once, as root, before the Collector starts: gives the volume to the Collector's user.
  volume-permissions:
    image: alpine:3.23
    entrypoint: ["chown", "10001:10001", "/var/lib/otelcol"]
    volumes:
      - collector-storage:/var/lib/otelcol

volumes:
  collector-storage:
```

## Metrics

Each request sends delta points, what that one request measured ([Metrics](metrics.md#points-and-what-must-add-them-up)). Prometheus, Mimir and the other backends that store running totals expect totals instead. `delta_to_cumulative` keeps one running total per series, adds each point it receives, and forwards the total. A backend that adds delta points up itself does not need it ([Straight to a backend](metrics.md#straight-to-a-backend)); Prometheus's own OTLP receiver refuses delta points by default and does.

- It needs the contrib distribution, and its authors mark it alpha.
- The totals live in the Collector's memory, not in the queue on disk. A restart starts them from zero: the backend sees a counter reset, which rate queries handle. Every point of a series must reach the same Collector ([Several hosts](metrics.md#several-hosts)).
- `max_stale`: a series that received nothing for five minutes is forgotten, and starts again from zero at its next point. This also forgets the series of a recycled PHP worker.
- `max_streams` bounds the series tracked; above it, new series are dropped. With the [identity per PHP worker](metrics.md#one-identity-per-php-worker), a series counts once per worker process that sent a point within `max_stale`, recycled and respawned ones included. 10,000 holds, for example, 250 series ([Cardinality](metrics.md#cardinality)) written by 40 worker processes; calls to many hosts and the SQL metric mean more series per process. Raise it when the Collector's metric `otelcol_deltatocumulative_streams_tracked` nears it.
- The processor drops a point stamped earlier than one of its series it already took. With the identity nothing is lost; without it (`withServiceInstance(false)`), a tenth to a third of the points can be dropped once a few requests run at once. The Collector counts drops in `otelcol_deltatocumulative_datapoints`, with an `error` attribute; the package gets a 200 and never knows.

### With the identity off

Behind this processor, a site with the identity off can narrow the loss by stamping each point when the Collector receives it, with the `transform` processor before `delta_to_cumulative`. Add it to the configuration above:

```yaml
processors:
  transform:
    metric_statements:
      - statements:
          - set(datapoint.time, Now())

service:
  pipelines:
    metrics:
      receivers: [otlp]
      processors: [memory_limiter, transform, delta_to_cumulative]
      exporters: [otlp_http]
```

It is not exact: concurrent requests can still pass from the stamp to the conversion in another order. It lowers the loss to a few percent of the points; the identity loses none.

## What it changes, and what it does not

- A backend outage shorter than what the queue holds is absorbed: exports succeed, and the data reaches the backend once it is back. The queue survives a restart of the Collector.
- Delivery is at least once: an item being forwarded when the Collector stopped is sent again after the restart. Nothing deduplicates.
- The queue is bounded. When it is full, or when the memory limiter refuses data, the Collector answers HTTP 503 with no `Retry-After`: the package retries by its usual [rule](end-of-request.md#retries), then gives up and logs the loss. Data the Collector drops is counted in its own metrics, not in the site's log.
- With several exporters in one pipeline, the Collector answers with an error as soon as one of them refuses a batch, a full queue for example, even when the others took it. The package sends the batch again, and every backend that took it keeps each copy. One backend that throttles for a while can multiply the data at the others: size each exporter's queue for its own backend's outages, and remove an exporter whose backend keeps refusing.
- A Collector that is down makes every export fail fast: the connection is refused, the package retries briefly by the same rule, and what the request had to send is lost. Run the Collector under a supervisor (systemd, or a container restart policy).
- The package's own limits stay: what a request keeps, the batches, the export timeout. Nothing remembers a failed endpoint from one request to the next ([End of request](end-of-request.md#the-known-limit)), so with the Collector down each request tries and fails fast, and with the backend down the Collector does the waiting.
