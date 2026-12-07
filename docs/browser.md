# Browser trace context

A RUM SDK the site already runs (Better Stack, Sentry, Grafana Faro, Splunk RUM, OpenTelemetry and others) can join the WordPress request: the page load becomes part of the server trace, or links to it. The package writes the trace context into the response and ships no JavaScript; some SDKs need a few lines of the site's own ([SDK recipes](browser-sdks.md)).

The context has the W3C `traceparent` format, `00-{trace-id}-{span-id}-{flags}`:

- trace id: the request's trace, the incoming `traceparent`'s when there was one;
- span id: the root span's own id, never the incoming parent's, so the browser's spans become children (or links) of the request;
- flags: the boot's sampling decision, `01` when sampled, `00` otherwise, whether or not anything is exported (`OTEL_TRACES_EXPORTER=none`, no endpoint, no HTTP client).

An SDK that follows its parent (Sentry, or OpenTelemetry under a parent-based sampler) records nothing of a page load marked `00`, so the server sampler also decides which page loads are recorded. Other SDKs ignore the flags.

The ids are not secret, but every visitor gets them: anyone can read the trace id of their own request.

## The header

Set the response propagator in the environment:

```bash
OTEL_EXPERIMENTAL_RESPONSE_PROPAGATORS=servertiming
```

Every response then carries:

```
Server-Timing: traceparent;desc="00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01"
```

- It is sent once, as the last step of a successful `boot()` in `wp-config.php`, before any output, on every response PHP serves: pages, REST and ajax, redirects, early exits, `advanced-cache.php` hits.
- It is not sent under WP-CLI, after output has started (`headers_sent()`), or when the boot is disabled (`OTEL_SDK_DISABLED=true`) or fails.
- It ignores `OTEL_PROPAGATORS`: with `none` it is still sent, with the trace the site started for itself.
- The variable is a comma-separated list. `servertiming` is the only value written; unset, empty or `none` means no header. Other values (`traceresponse` included), and `none` next to `servertiming`, are ignored with a warning.
- It is added beside other `Server-Timing` fields, such as the gated durations of [`withServerTiming()`](server-timing.md). A later `header('Server-Timing: …')` with PHP's default `replace` removes it.
- No `Timing-Allow-Origin` is needed: a page reads its own navigation entry.

## The meta

`withTracePropagationMeta()` prints the same value in the page head, for the SDKs that read it from the document:

```php
$tracer = Bootstrap::fromEnvironment()
    // other with*() calls
    ->withTracePropagationMeta()
    ->boot();
```

```html
<meta name="traceparent" content="00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01">
```

- Off by default, and independent of the header: use either or both.
- Printed once per head, before the head scripts: on `wp_print_scripts` on the front, the login screen and embeds, on `admin_print_scripts` on admin screens. Not in WP-CLI, cron, XML-RPC, admin-ajax and REST requests, which serve no page.
- On block editor screens and in the Customizer with block widgets, the editor iframe's head scripts get a meta too, besides the admin head's.
- A front page that builds block-editor settings before its head (Blocks Everywhere on bbPress, for example) gets no meta: core prints the head scripts into the editor's buffered assets first. The header is not affected.
- wp-sentry prints a `traceparent` meta of its own. Keep one source.

## The transaction name

Most RUM SDKs name the page load after its URL (`/`, `/?s=hello`). `withTransactionNameMeta()` prints the WordPress name of the request in the head, for the site's JavaScript to hand to the SDK ([recipes](browser-sdks.md#naming-the-page-load)):

```php
$tracer = Bootstrap::fromEnvironment()
    // other with*() calls
    ->withTransactionNameMeta()
    ->boot();
```

```html
<meta name="transaction-name" content="single.post">
```

- The value is the root span's name without the request's HTTP method (`GET single.post` gives `single.post`), so server and browser roots never show identical names with different durations. A name set with `setTransactionName()` is printed as given: `GET /shop` set on a POST request stays `GET /shop`.
- Off by default, and independent of `withTracePropagationMeta()`; with both on, `traceparent` comes first. Printed where and when the `traceparent` meta is, whether the trace is sampled or not.
- No meta while the request has no name yet. A front-end plugin calling `wp_print_scripts()` before `wp` leaves the page without one, and the SDK keeps its own name.
- Admin and login screens are named when the head prints, so the server root gets the same name; a later `set_current_screen()` no longer renames the request.
- A name set after the head (from a template or a block) renames the server root only. Call `setTransactionName()` on `wp` or `template_redirect` to reach both.
- It names the page load only. After an Interactivity API router navigation the meta still holds the first page's name: do not apply it to navigation spans.
- Every visitor can read the name. Built-in names hold only values WordPress bounded (template types, post types, screen ids); a name the site sets is escaped and printed as it is.

## Page caches

The header comes from the request that runs PHP. The metas are part of the body, and a cache stores them.

| Page served by | PHP runs | Header | `traceparent` meta | `transaction-name` meta |
|---|---|---|---|---|
| WordPress | yes | fresh | fresh | fresh |
| `advanced-cache.php` hit | yes, with its own trace | fresh | frozen: the request that filled the cache | frozen, still the page's name |
| nginx `fastcgi_cache`, Varnish, a CDN | no | frozen with the body, unless the cache drops it | frozen | frozen, still the page's name |
| a static file served by a web-server rewrite | no | absent | frozen | frozen, still the page's name |

- A frozen `traceparent` fails silently: browser traces join the wrong server trace. It can even be a context one client sent, then handed to every visitor of the cache entry. Behind a page cache, keep `withTracePropagationMeta()` off and [copy the header into the meta](browser-sdks.md#reading-the-context-in-javascript) in JavaScript.
- A cache that stores headers should drop `Server-Timing`. No SDK checks how old the context is.
- Keep `withTransactionNameMeta()` on: the name follows the URL the entry is keyed by, unless the site sets it per role or experiment (then the first visitor's value sticks). On an `advanced-cache.php` hit the server root keeps its provisional name `GET`, while the page load gets the cached name.
- Cache Enabler, WP Super Cache and W3 Total Cache keep the header fresh on hits PHP serves; their rewrite-served static files carry none.
