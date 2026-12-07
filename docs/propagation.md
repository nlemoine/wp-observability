# Trace propagation

Propagation puts two services in one trace: the caller tells the callee which trace and span a call belongs to. The standard format is W3C Trace Context, a `traceparent` header (`00-{trace id}-{span id}-{flags}`, the flags saying whether the caller records the trace) and an optional `tracestate` header for vendor data. The package reads the context a caller sends, and writes one on the calls the site makes.

## What the site reads

- A web request's `traceparent` header makes the root span a child of the caller's span. An invalid value is ignored: the request starts its own trace.
- Under WP-CLI the `TRACEPARENT` environment variable replaces the headers ([WP-CLI](wp-cli.md#trace-context)).
- The parent-based samplers, the default among them, follow the caller's sampled flag: any client can ask for a recorded trace, or for none ([Sampling](configuration.md#sampling)).
- A `tracestate` header (`TRACESTATE` under WP-CLI) is passed on wherever the `traceparent` goes, normalised as OpenTelemetry does: blanks around entries removed, empty entries and repeated keys' later values dropped, the whole value dropped beyond 32 keys. It is ignored without a valid `traceparent`; a malformed one is dropped alone.
- A `tracestate` over 512 characters is cut to 512 as W3C Trace Context says, removing whole entries, those over 128 characters first, then from the end. This stops a client from making every outgoing call carry a header too large for the callee.

## What the site sends

Every call made through the WordPress HTTP API (`wp_remote_get()`, `wp_remote_post()`, `wp_safe_remote_*()`, `WP_Http::request()`) gets a `traceparent` header:

```
traceparent: 00-4bf92f3577b34da6a3ce929d0e0e4736-b7ad6b7169203331-01
```

- The trace id is the request's.
- The span id is new for each call, and is the id of the call's [HTTP span](detail-spans.md#http-spans) when there is one: a traced callee's root becomes its child.
- The flags are `01` when the request is recorded, `00` otherwise. The header is sent either way, so a callee following its caller records nothing of an unrecorded call.
- A `tracestate` header goes with it when the request received one.
- A `traceparent` or `tracestate` the site's code already set, in any letter case, is replaced.
- The header is written at the last priority of the `http_request_args` filter, so headers a plugin sets there are kept.
- The export at the end of the request carries none.

The receiver learns the trace id (random, the same for every call of one request, the caller's own when the request continued a trace), a span id, whether the trace is recorded, and the `tracestate` the site received. Every host the site calls gets it, third parties included, unless you restrict it.

## The hosts that get it

`withTracePropagationTargets()` restricts the header to some hosts, after Sentry's option of the same name:

```php
Bootstrap::fromEnvironment()
    ->withTracePropagationTargets(['api.example.com', 'shop.example.com'])
    ->boot();
```

- Not called, or `null`: every call gets the header.
- An empty list, `[]`: no call gets it.
- A list: only the calls whose URL has one of these hosts.

A target is a host name, compared exactly and case-insensitively with the host of the call's URL; port, path and scheme play no part (`localhost` covers `http://localhost:8080/`). There is no pattern or subdomain match: `example.com` does not cover `api.example.com`, so a multisite on subdomains lists each host. Write IPv6 in brackets, `[::1]`. An entry with a `*`, or that is not a bare host name (scheme, port, path, credentials, space), fails the boot like any invalid option.

The targets apply to outgoing HTTP calls only: an incoming `traceparent` is still read, and WP-CLI still writes `TRACEPARENT` for child processes.

## WordPress calling itself

WordPress's requests to itself carry the header too, so they join the trace of the request that made them: Site Health's loopback checks, the editors' checks, plugins posting to their own `admin-ajax.php` or REST API, and WP-Cron. A page that spawns WP-Cron (`spawn_cron()`, a non-blocking `POST` to `wp-cron.php`) is the parent of the run (its root is a child of the page's `POST` span), which usually ends after the page, by minutes for long events. Under a parent-based sampler, an unrecorded page spawns an unrecorded run.

To keep these runs in their own traces, list every host that should get the header in `withTracePropagationTargets()` except the site's own. Or run WP-Cron from a system cron (`DISABLE_WP_CRON` in `wp-config.php`, and `wp cron event run --due-now` or a request to `wp-cron.php` from the crontab): those runs have no parent.

## OTEL_PROPAGATORS

`OTEL_PROPAGATORS` is the standard switch for both directions. The package reads it as the OpenTelemetry SDK does:

| Value | Result |
| --- | --- |
| unset or empty | `tracecontext,baggage`, the default |
| a list holding `tracecontext` | the trace context is read and written |
| `baggage` | accepted, changes nothing: the package has no baggage to send |
| `none` | nothing is read or written |
| `none` beside another entry | `none` is ignored with a warning, the other entries count |
| `b3`, `b3multi`, `jaeger`, `xray`, `ottrace`, anything else | a warning per entry, ignored; the other entries count |

Without `tracecontext` in the list (`none`, `baggage` alone, `b3` alone):

- an incoming `traceparent` (or `TRACEPARENT` under WP-CLI) is not read, and every request starts its own trace;
- no header is added to outgoing calls, and WP-CLI writes no `TRACEPARENT`;
- unchanged: the [`Server-Timing` response header](browser.md#the-header), which has its own variable, the two metas, and `Observability::get()->getSpanContext()`.

To keep clients from deciding whether a request is recorded, use a sampler that is not parent-based (`traceidratio`, `always_on`, `always_off`): the request still joins the caller's trace. `OTEL_PROPAGATORS=none` also stops clients joining a trace, and cuts every link.

## Limits

- Calls that bypass the WordPress HTTP API (Guzzle, a PSR-18 client, `curl_*()`, `Requests::request()` called directly) get no header: [add it yourself](#other-http-clients).
- A redirect keeps the first request's headers: the host redirected to gets the header too, even outside the targets.
- Headers passed as a string (`'headers' => "Accept: text/html"`) get no header, and keep the ones they had.
- A call whose span is dropped by the [spans limit](detail-spans.md#spans-limit) still sends the header: the callee's root names a parent the backend never receives.

## Other HTTP clients

For other clients, write the header from the span open at the time of the call (the root span or a work span):

```php
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use n5s\WpObservability\Observability;
use Psr\Http\Message\RequestInterface;

$stack = HandlerStack::create();
$stack->push(Middleware::mapRequest(static function (RequestInterface $request): RequestInterface {
    $context = Observability::get()->getSpanContext();
    if ($context === null) {
        return $request;
    }
    $request = $request->withHeader('traceparent', $context->toTraceparent());

    return $context->traceState === null ? $request->withoutHeader('tracestate') : $request->withHeader('tracestate', $context->traceState->toString());
}));
$client = new \GuzzleHttp\Client(['handler' => $stack]);
```

The callee's root then becomes a child of that span, not of a span of the call. This recipe ignores `OTEL_PROPAGATORS` and the targets: check the host yourself if the client calls third parties.
