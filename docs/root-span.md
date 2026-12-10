# Root span

## Name

The root span of a web request is named `{METHOD} {type}[.{object}]`. The object is added only when WordPress knows it (a registered post type, REST route, handler or method), which keeps names bounded.

| Context | Names | Object |
|---|---|---|
| `front` | `GET single.post`, `GET page`, `GET category`, `GET archive.product`, `GET 404` | The registered post type, taxonomy or feed type of the main query. Types follow `template-loader.php`. |
| `rest` | `GET /wp/v2/posts/{id}`, `GET rest` | The route the REST server matched, never the path the client sent. |
| `ajax` | `POST ajax.heartbeat`, `POST ajax` | The `action`, when a `wp_ajax_{action}` or `wp_ajax_nopriv_{action}` handler is registered. |
| `admin` | `GET admin.edit-post`, `POST admin-post.save_settings`, `GET admin` | The screen id; on `admin-post.php`, the action when a handler is registered. |
| `cron` | `POST cron` | None: each event has its own `cron.{hook}` span. |
| `login` | `GET login.login`, `POST login.logout` | The action `wp-login.php` resolves. |
| `xmlrpc` | `POST xmlrpc.wp.getPosts` | The method, when the XML-RPC server registers it. |
| `wpcli` | `wp post list`, `wp` | The command ([WP-CLI](wp-cli.md)). |

A template request that exits before the `wp` action keeps the method alone (`GET`). Other contexts are known from a constant, the URL or the script, so an early exit keeps the type (`GET rest`, `GET admin`).

The method follows the OpenTelemetry conventions: `post` is reported as `POST`, and an unknown method as `_OTHER`, with the span named `HTTP`. `http.request.method_original` keeps what the client sent.

Your code can replace the name with [`setTransactionName()`](instrumentation.md#naming-the-transaction).

## Attributes

For a web request (WP-CLI has its own, see [WP-CLI](wp-cli.md)):

| Attribute | Value |
|---|---|
| `http.request.method`, `http.request.method_original` | See [Name](#name). |
| `http.response.status_code` | `http_response_code()` at the end of the request. 500 or above sets the status to `Error` (an error that ended the request keeps its description). |
| `http.route` | The matched rewrite rule with placeholders (`/category/{category_name}/page/{paged}`), `/` for the home page, or the REST route (`/wp/v2/posts/{id}`). Absent under plain permalinks. |
| `url.path`, `url.scheme`, `server.address`, `server.port` | From the request, read once at the boot. |
| `user_agent.original` | The `User-Agent` header, cut at 2,000 bytes ([Who asked](#who-asked)). |
| `client.address` | `REMOTE_ADDR`, only with `withClientAddress()` ([Who asked](#who-asked)). |
| `http.request.header.<name>` | The headers listed in `OTEL_INSTRUMENTATION_HTTP_SERVER_CAPTURE_REQUEST_HEADERS` ([Who asked](#who-asked)). |
| `wp.context` | `front`, `admin`, `ajax`, `rest`, `cron`, `wpcli`, `login` or `xmlrpc`, guessed at the boot and corrected by WordPress hooks. |
| `wp.template.type`, `wp.post_type`, `wp.taxonomy`, `wp.ajax.action`, `wp.admin.screen`, `wp.admin.action`, `wp.login.action`, `wp.xmlrpc.method` | The parts of the name, when there are some. |
| `wp.db.num_queries`, `php.memory.peak_bytes` | Query count and peak memory at the end of the `shutdown` action. |
| `php.cpu.time_ms` | CPU time (user and system) from the package's boot to the end of the `shutdown` action, in milliseconds (a float, to the microsecond). Absent on a thread-safe PHP build and where `getrusage()` is missing or disabled. |
| `wp.object_cache.hits`, `wp.object_cache.misses` | WordPress's object cache counters at the end of the `shutdown` action. Without a persistent object cache, a hit only means the value was already loaded in this request. Absent with an `object-cache.php` drop-in that does not keep core's `cache_hits` and `cache_misses` properties. |
| `wp.{type}.dropped_spans_count` | The detail spans of a type the trace does not hold ([Spans limit](detail-spans.md#spans-limit)). |
| `wp.db.dropped_spans_duration_ms`, `wp.plugin.dropped_spans_duration_ms` | The time those queries and plugin loads took, in milliseconds (a float, to the microsecond) ([Spans limit](detail-spans.md#spans-limit)). Absent when none of them was timed. |
| `php.error.count`, `php.error.dropped_count` | The [captured errors](errors.md#one-record-per-distinct-error) of the request (repeats and dropped ones included), and those past the limit. Absent at zero. |
| `error.type` | See [Errors](#errors). |

The counters read at the end of the `shutdown` action, and the error counts, are written on every request, exported or not. A request that never reaches that action (a page-cache hit, a WP-CLI command that does not load WordPress) has no query count, peak memory, CPU time or cache counters.

With [metrics](metrics.md#what-is-sent) on, the root span also feeds `http.server.request.duration`, `php.memory.peak`, `php.cpu.time`, `wp.object_cache.hits`, `wp.object_cache.misses` and `wp.db.queries` when it ends.

## Who asked

Three things on the root span say who sent the request. They are read once at the boot, on any request served over HTTP (page-cache hits included), never under WP-CLI or a shell script.

The user agent is always written, as OpenTelemetry's PHP instrumentations do: `user_agent.original`, the `User-Agent` header as sent, cut at 2,000 bytes. It tells bots from visitors.

The client address is off by default. Turn it on in `wp-config.php`:

```php
Bootstrap::fromEnvironment()->withClientAddress()->boot();
```

`client.address` is then `REMOTE_ADDR` when it is an IPv4 or IPv6 address (anything else writes nothing). It is personal data: it leaves with every exported trace, neither hashed nor shortened.

No forwarded header is read, since any caller can write `X-Forwarded-For`. Behind a reverse proxy, a load balancer or a CDN, `REMOTE_ADDR` is the proxy's address. To get the visitor's, restore it in the web server (nginx's `realip`, Apache's `mod_remoteip`) or set `$_SERVER['REMOTE_ADDR']` in `wp-config.php` above the boot call, as WordPress asks proxied sites to do. Check the trusted proxies: a module that trusts every private address lets any caller on a private network choose `client.address`. You can also capture `x-forwarded-for` as a header (below) to see the raw chain.

Request headers are captured only when you list them, in the variable the OpenTelemetry PHP SDK reads:

```
OTEL_INSTRUMENTATION_HTTP_SERVER_CAPTURE_REQUEST_HEADERS=referer,x-forwarded-for,accept-language
```

Each listed header the request has, not empty, becomes `http.request.header.<name>`: the name in lower case, the value a list of one string. Names are compared without case. An entry that is not letters, digits and hyphens is dropped with a warning. Values are cut at 2,000 bytes, and 128 headers at most are written.

Values leave as received, except:

- A header whose name contains `auth`, `token`, `secret`, `password`, `passwd`, `pwd`, `key`, `jwt`, `bearer`, `sso`, `saml`, `csrf`, `xsrf`, `credentials`, `session`, `sid`, `identity`, `remember`, `signature`, `cookie` or `nonce` is written as `["REDACTED"]`. So `authorization`, `cookie`, `x-api-key` and `x-wp-nonce` never leave.
- `referer` loses its fragment, and its credentials and every query-string value become `REDACTED`. A `referer` PHP cannot parse, a relative one (`/cart?x=1`) or one over 16,000 bytes is `REDACTED` whole. Other headers carrying a URL (`x-original-url`) keep their query string.

PHP does not see headers exactly as sent: a header sent twice arrives as one value, joined or reduced by the web server. A header sent as `X_Foo` would be read as `x-foo`, but nginx and Apache drop names with an underscore by default.

These attributes are on the root span only, so they leave only with an exported trace. They are never a metric attribute and never on a log record (a log record carries the trace id).

## Errors

An uncaught exception or a fatal error sets the root span's status to `Error`, with the message as description (none with `withExceptionMessages(false)`), and `error.type` to the exception's class or the level's constant (`E_ERROR`). The REST dispatch or cron event span it happened in gets the same. So does an exception that a handler like Symfony's or Whoops' threw for a warning and that ended the request; the warning keeps its own record. `http.response.status_code` stays what PHP reports: 500 when WordPress's error page could send it, 200 when the page had started.

Warnings, notices and deprecations leave the status alone (a page that rendered did not fail); they are counted and recorded ([Errors](errors.md)).

## Resource

The resource is the same on every span, log record and metric of a request. It carries `service.name`, `telemetry.sdk.*`, `host.name`, the attributes of `OTEL_RESOURCE_ATTRIBUTES`, [`service.version` and `deployment.environment.name`](errors.md#release-and-environment) when they are known, and `service.instance.id` when the [identity per PHP worker](metrics.md#one-identity-per-php-worker) is on (by default with metrics).

`host.name` is what `gethostname()` answers: the machine or the container that served the request or ran the WP-CLI command. It tells the hosts of a site apart where they all read the same environment.

- A non-empty `host.name` in `OTEL_RESOURCE_ATTRIBUTES` wins.
- `withHostName(false)` writes none.
- When `gethostname()` is disabled, fails or answers an empty name, none is written. Only a site that called `withHostName()` is told, with one warning:

```
[wp-observability] Bootstrap::withHostName() is ignored: the host name cannot be read (gethostname() is disabled or failed), so no host.name is added.
```

- A `gethostname()` that fails also raises PHP's own warning, at each boot that exports. The package does not silence it.
- For the spool's drain and for a Collector, a metric series is one resource: `host.name` keeps each host's points apart, as the identity already does where it is on. Hosts that share one spool on Redis add up in one set of series only with both off ([With a spool](metrics.md#with-a-spool)). Without a spool, keep the [identity](metrics.md#one-identity-per-php-worker) on: it is what keeps the points of concurrent PHP workers from being lost.
