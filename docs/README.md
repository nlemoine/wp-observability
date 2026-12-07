# Documentation

## Getting started

- [Configuration](configuration.md): environment variables, endpoint and sampling rules, builder methods.

## Reading a trace

- [Root span](root-span.md): request names and attributes.
- [Phases](phases.md): the phase chain, sub-phases, work spans, drop-ins, page-cache hits.
- [Detail spans](detail-spans.md): SQL, HTTP, plugin loads, theme and block spans, spans limit, minimum duration.

## Errors and logs

- [Errors](errors.md): PHP errors, uncaught exceptions and fatal errors, what leaves the host.
- [Logs](logs.md): the log records the package emits and exports, the Monolog handler, the PSR-3 logger, context values and what leaves the host.
- [Log channels](log-channels.md): the failures WordPress reports without a PHP error (database, outgoing calls, mail, WP-Cron, REST, automatic updates), as log records.

## Metrics

- [Metrics](metrics.md): what each request sends and what it costs, metrics of your own code, delta points and what adds them up, the identity per PHP worker, backends.

## Instrumentation

- [Instrumenting your own code](instrumentation.md): PHP API, hook channel, collectors, consumers, transaction names.
- [OpenTelemetry bridge](opentelemetry.md): OpenTelemetry API code and Object Cache Pro.

## Browser

- [Browser trace context](browser.md): the `traceparent` header and meta for a RUM SDK, the transaction name meta, page caches.
- [Browser SDK recipes](browser-sdks.md): Better Stack, Sentry and GlitchTip, Faro, Splunk, OpenTelemetry, Elastic and others.

## Runtime

- [WP-CLI](wp-cli.md): commands, `TRACEPARENT`, limits.
- [Trace propagation](propagation.md): the `traceparent` the site reads and the one it sends on its outgoing calls, WordPress calling itself, `OTEL_PROPAGATORS`.
- [Server-Timing](server-timing.md): the response header.
- [End of request and failure containment](end-of-request.md): when the export runs, batches, retries, the export timeout, how a failed export is told, how failures are contained.
- [OpenTelemetry Collector](collector.md): a Collector next to the site, with a queue on disk, as the asynchronous path to the backend, and the step that adds the metrics up.
- [Spool](spool.md): each request writes its telemetry to local files or to a Redis server, sent later by WP-Cron or a system cron, for a host that cannot run a Collector.
