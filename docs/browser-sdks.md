# Browser SDK recipes

How each browser RUM or error SDK joins the WordPress request through the [trace context](browser.md), with a few lines of the site's JavaScript when the SDK expects another format. The join is one of:

- **parent**: the SDK's page-load span is a child of the server's root span, in the same trace;
- **link**: the SDK keeps its own trace and records the server's ids on a span or an event;
- **tag**: the site adds the trace id as an attribute, which the backend may or may not use to find the trace.

SDKs change often: check a recipe against the version you run.

| SDK | Reads | Site JavaScript | Join | Unsampled server trace (`00`) |
|---|---|---|---|---|
| [Better Stack](#better-stack) | meta, then header | none | parent | no page load; errors keep the trace id |
| [Sentry, GlitchTip](#sentry-and-glitchtip) | its own `sentry-trace` | write a `sentry-trace` meta | parent | no page load; errors keep the trace id |
| [Grafana Faro](#grafana-faro) | header | none | link (one event) | ids attached anyway |
| [Splunk RUM](#splunk-rum) | header, meta | copy the header into the meta for a parent | link, or parent | page load recorded anyway |
| [OpenTelemetry JS](#opentelemetry-js) | meta | copy the header into the meta | parent | page load not recorded |
| [Honeycomb](#honeycomb) | meta | copy the header into the meta | parent | page load recorded anyway |
| [Dash0](#dash0) | meta, then header | none | link (log records) | ids attached anyway |
| [Elastic RUM](#elastic-rum) | init options | pass the ids to `init()` | parent | page load recorded anyway |
| [Datadog](#datadog) | its own `dd-trace-*` metas | write them | link (one event) | ids attached anyway |
| [OpenObserve](#openobserve) | its own `o2-trace-*` metas | write them | link (one event); fetch and XHR: parent | ids attached anyway |
| [New Relic, PostHog](#new-relic-and-posthog) | nothing | add an attribute | tag | n/a |
| [OpenTelemetry browser SDK, Elastic EDOT Browser](#opentelemetry-browser-sdk) | nothing yet | none possible | none | n/a |

## Reading the context in JavaScript

Recipes that need JavaScript read the header from the page's navigation entry. Put this in the head, before the SDK's script:

```html
<script>
function readTraceparent() {
  var entry = performance.getEntriesByType('navigation')[0];
  var field = entry && entry.serverTiming && entry.serverTiming.find(function (e) { return e.name === 'traceparent'; });
  var match = field && /^00-([0-9a-f]{32})-([0-9a-f]{16})-([0-9a-f]{2})$/.exec(field.description);
  return match ? { value: field.description, traceId: match[1], spanId: match[2], sampled: (parseInt(match[3], 16) & 1) === 1 } : null;
}
</script>
```

Browsers expose these entries in secure contexts (HTTPS) only, Safari from 16.4. Behind a page cache the header can be absent or frozen ([page caches](browser.md#page-caches)).

For SDKs that read only `<meta name="traceparent">`, copy the header into the meta, after `readTraceparent()` and before the SDK:

```html
<script>
(function () {
  var context = readTraceparent();
  if (context && !document.querySelector('meta[name="traceparent"]')) {
    var meta = document.createElement('meta');
    meta.name = 'traceparent';
    meta.content = context.value;
    document.head.appendChild(meta);
  }
})();
</script>
```

Behind a page cache this replaces [`withTracePropagationMeta()`](browser.md#the-meta); without one, either works.

## Better Stack

Better Stack's JavaScript tag reads `<meta name="traceparent">`, else the header: set `OTEL_EXPERIMENTAL_RESPONSE_PROPAGATORS=servertiming`, nothing else. The meta wins, so behind a page cache do not print it. JavaScript errors carry the same trace id; with the server traces sent to Better Stack too, request and page load are one trace.

The tag is built on Sentry's browser SDK and shares the global `Sentry` instance: do not load a Sentry SDK on the same page.

## Sentry and GlitchTip

Sentry's page load reads `sentry-trace` (and `baggage`), never `traceparent`. Write a `sentry-trace` meta (`{trace-id}-{span-id}-{1|0}`) before the SDK:

```html
<script>
(function () {
  var context = readTraceparent();
  if (context) {
    var meta = document.createElement('meta');
    meta.name = 'sentry-trace';
    meta.content = context.traceId + '-' + context.spanId + (context.sampled ? '-1' : '-0');
    document.head.appendChild(meta);
  }
})();
</script>
<script src="https://browser.sentry-cdn.com/11.12.0/bundle.tracing.min.js" crossorigin="anonymous"></script>
<script>
Sentry.init({
  dsn: '…',
  integrations: [Sentry.browserTracingIntegration()],
  tracesSampleRate: 1,
});
</script>
```

- JavaScript errors carry the same trace id as long as the page lives.
- To let Sentry sample unsampled requests' page loads by its own rate, leave the flag out (`context.sampled ? '-1' : ''`); they then link to a server trace never exported.
- A W3C value in the `sentry-trace` meta does not parse: Sentry starts a new trace.
- Sentry's trace view shows the server trace only if the server spans go to Sentry too.
- Sentry's `propagateTraceparent` option adds `traceparent` to the browser's outgoing requests, which then carry the browser's sampling decision to a `parentbased_*` sampler.
- wp-sentry prints a `sentry-trace` meta for the Sentry PHP trace. Keep one source.

GlitchTip takes the same SDK. It silently drops the span stream Sentry 11 sends by default: add `traceLifecycle: 'static'` to `Sentry.init()`. It keeps transactions as aggregates without their trace id; error events keep it, so from an error the server trace is found by id in the trace backend.

## Grafana Faro

Faro's default instrumentations read the header: nothing to add, `@grafana/faro-web-tracing` not needed. The ids go on the `faro.performance.navigation` event only, even for an unsampled trace. No span becomes a child of the server span; errors and Web Vitals are tied to the session.

## Splunk RUM

Splunk reads the header and records the server's ids as `link.traceId` and `link.spanId` on its `documentFetch` span: nothing to add. For a parent, also [copy the header into the meta](#reading-the-context-in-javascript): the `documentLoad` span becomes a child of the server's root span, and the link stays. Its default sampler records every page load, whatever the flags. Web Vitals and errors are separate traces, tied to the session.

## OpenTelemetry JS

`@opentelemetry/instrumentation-document-load` reads `<meta name="traceparent">` only, after the `load` event: [copy the header into the meta](#reading-the-context-in-javascript) before then. Its `documentLoad` span becomes a child of the server's root span.

The meta is read through the global propagator, so a W3C trace context propagator and a context manager must be registered: `WebTracerProvider.register()` does it in the 2.x SDK; from 3.x call `propagation.setGlobalPropagator()` and `context.setGlobalContextManager()`.

## Honeycomb

Honeycomb's web SDK gets the page load from the OpenTelemetry document-load instrumentation (`getWebAutoInstrumentations()`), with its propagator registered: [copy the header into the meta](#reading-the-context-in-javascript). Its default sampler is not parent-based, so the page load is exported even when the server trace was not. Errors and Web Vitals are separate traces, tied to the session.

## Dash0

Dash0's web SDK reads `<meta name="traceparent">`, else the header: nothing to add. The ids go on the page-load and page-view log records, not on a span, and the flags are ignored. Its `setParentTraceContext()` applies to fetch and XHR spans, not to the page load.

## Elastic RUM

The Elastic APM RUM agent reads nothing by itself: pass the ids to `init()`.

```html
<script src="https://unpkg.com/@elastic/apm-rum@5.17.5/dist/bundles/elastic-apm-rum.umd.min.js" crossorigin="anonymous"></script>
<script>
(function () {
  var context = readTraceparent();
  var config = { serviceName: '…', serverUrl: '…' };
  if (context) {
    config.pageLoadTraceId = context.traceId;
    config.pageLoadParentId = context.spanId;
    config.pageLoadSampled = context.sampled;
  }
  elasticApm.init(config);
})();
</script>
```

- Web Vitals are fields of the `page-load` transaction; errors carry its trace only while it is open.
- Never pass the server's span id as `pageLoadSpanId`: that option sets the id of the browser's own document request span.
- `pageLoadSampled: false` is ignored: `transactionSampleRate` decides. To follow the server, set it to `0` when the context is not sampled.
- `pageLoadParentId` (agent 5.16.2 and later) is missing from the TypeScript declarations.

## Datadog

Datadog reads only its own metas, `dd-trace-id` and `dd-trace-time`, drops a context older than two minutes, and gives the id to the navigation resource only. Write both metas before the SDK:

```js
var context = readTraceparent();
if (context) {
  [['dd-trace-id', BigInt('0x' + context.traceId.slice(16)).toString()], ['dd-trace-time', String(Date.now())]].forEach(function (pair) {
    var meta = document.createElement('meta');
    meta.name = pair[0];
    meta.content = pair[1];
    document.head.appendChild(meta);
  });
}
```

The low 64 bits in decimal is how the SDK writes its own ids, not a documented rule for traces received over OTLP: check the join on your account. The time is the browser's, so the two-minute check no longer catches a header a cache froze.

## OpenObserve

OpenObserve's browser SDK (`@openobserve/browser-rum`) is built on Datadog's and reads only its own metas, `o2-trace-id` and `o2-trace-time`. Unlike Datadog it takes the trace id as is, in hex. It drops a context older than two minutes and gives the id to the navigation resource only. Write both metas before the SDK:

```js
var context = readTraceparent();
if (context) {
  [['o2-trace-id', context.traceId], ['o2-trace-time', String(Date.now())]].forEach(function (pair) {
    var meta = document.createElement('meta');
    meta.name = pair[0];
    meta.content = pair[1];
    document.head.appendChild(meta);
  });
}
```

With the server traces sent to OpenObserve too, the page load's resource and the request share the trace id. The time is the browser's, so the two-minute check no longer catches a header a cache froze.

Calls the page makes to the site with `fetch()` or `XMLHttpRequest` can join as children: list the site in `allowedTracingUrls` with the `tracecontext` propagator, and each call sends a `traceparent` header the package reads ([What the site reads](propagation.md#what-the-site-reads)):

```js
O2_RUM.init({
  // your other options
  allowedTracingUrls: [{ match: location.origin, propagatorTypes: ['tracecontext'] }],
});
```

## New Relic and PostHog

Neither reads a server context. Add the trace id as an event attribute, right after the SDK's snippet:

```js
var context = readTraceparent();
if (context) {
  newrelic.setCustomAttribute('trace.id', context.traceId); // New Relic
  posthog.register({ trace_id: context.traceId });            // PostHog
}
```

The id can be searched or joined in a query; whether the backend links it to a trace is not known.

## OpenTelemetry browser SDK

`@opentelemetry/browser-sdk` and Elastic's EDOT Browser, built on it, read no server context yet. They are expected to read the meta only ([copy the header](#reading-the-context-in-javascript)).

## Naming the page load

[`withTransactionNameMeta()`](browser.md#the-transaction-name) prints the WordPress name of the request (`single.post`, `search`, `admin.edit-post`) for the site's JavaScript to read:

```html
<script>
function readTransactionName() {
  var meta = document.querySelector('meta[name="transaction-name"]');
  return meta ? meta.content : null;
}
</script>
```

- The meta is printed with the head scripts (`wp_head` at priority 9, `admin_print_scripts` in an admin screen). A script printed earlier finds nothing when the SDK starts: enqueue it with `wp_enqueue_script()`, or read the meta when the page load is sent (as the Better Stack recipe does). This matters when the name goes into start options: Sentry's `beforeStartSpan` runs inside `init()`; Elastic, Faro and Splunk read theirs at `init()`.
- The meta can be [missing](browser.md#the-transaction-name): every example then keeps the SDK's own name. Apply it to the page load only.
- Where the SDK has no page-load name, the examples use the attribute `wp.transaction.name`. OpenTelemetry has no convention for it; it is the key the package writes on every [log record](logs.md#export), so a backend can join browser data and request records on it. Pick another key if you prefer.
- Some vendor Web Vitals views group pages by URL whatever is sent (Better Stack's does); the name then shows only in trace views and lists of browser roots.

### Better Stack

The tag passes its `sentry` options to its bundled Sentry 10. Rename the page-load transaction when it is sent, in a call placed before `betterstack('init', …)`:

```html
<script>
betterstack('config', {
  sentry: {
    beforeSendTransaction: function (event) {
      var name = readTransactionName();
      if (name && event.contexts && event.contexts.trace && event.contexts.trace.op === 'pageload') {
        event.transaction = name;
      }
      return event;
    },
  },
});
</script>
```

- The URL stays in `url.path`. The meta is read after the page has loaded, so the script can stand anywhere in the head.
- It relies on Sentry 10 sending the page load as a transaction: Sentry 11 streams spans by default and never calls `beforeSendTransaction`. `beforeStartSpan` is out of reach, since the tag builds `browserTracingIntegration()` itself.
- Errors keep the URL path as their transaction: the rename touches the sent event only, not the scope.

### Sentry and GlitchTip

Rename the page load when it starts, in `browserTracingIntegration()` (Sentry 11.12):

```js
Sentry.init({
  dsn: '…',
  integrations: [Sentry.browserTracingIntegration({
    beforeStartSpan: function (options) {
      var name = readTransactionName();
      return name && options.op === 'pageload' ? Object.assign({}, options, { name: name }) : options;
    },
  })],
  tracesSampleRate: 1,
});
```

- `beforeStartSpan` runs inside `Sentry.init()`: the meta must be printed before this script ([above](#naming-the-page-load)).
- Sentry marks the name `sentry.segment.name.source: custom` (`sentry.source` in Sentry 10); Web Vitals measured on the page load carry it.
- Errors keep the URL path as their transaction: Sentry 11 names the scope before `beforeStartSpan` runs, on purpose, since errors are grouped by it.

### Other SDKs

One line each, from the SDK's source. `name` is `readTransactionName()`, and each line acts only when it is set:

- Elastic RUM: `if (name) { config.pageLoadTransactionName = name; }` before `elasticApm.init(config)`.
- Datadog: `if (name) { DD_RUM.setViewName(name); }`, the view's name.
- OpenObserve: `if (name) { O2_RUM.setViewName(name); }`, the view's name.
- New Relic: `if (name) { newrelic.setPageViewName(name); }`, before the `load` event.
- Grafana Faro: `pageTracking: name ? { page: { id: name } } : undefined` in the `initializeFaro()` options; `page.id` is how Faro groups pages.
- OpenTelemetry JS document-load: `applyCustomAttributesOnSpan: { documentLoad: function (span) { if (name) { span.setAttribute('wp.transaction.name', name); } } }`. The span keeps its fixed `documentLoad` name.
- Splunk RUM: `globalAttributes: name ? { 'wp.transaction.name': name } : {}` in the `SplunkRum.init()` options; group by it once it is indexed as a custom tag.
- Honeycomb: a span processor setting `wp.transaction.name` in `onStart()` when `name` is set, passed in `spanProcessors`. Leave `page.route`, its path field, alone.
- Dash0: `additionalSignalAttributes: name ? { 'wp.transaction.name': name } : {}` in the `init()` options, or `dash0('addSignalAttribute', 'wp.transaction.name', name)` queued before `init`.
- PostHog: right after `init`, `name ? posthog.register({ 'wp.transaction.name': name }) : posthog.unregister('wp.transaction.name')`. `register()` persists across pages: a page without the meta would otherwise keep the previous page's name.
- OpenTelemetry browser SDK (0.8), Elastic EDOT Browser (0.5): `resourceAttributes: name ? { 'wp.transaction.name': name } : {}` in the start options. Passing your own log processors in `logs.processors` replaces the default OTLP one unless `exportConfig` is set.
