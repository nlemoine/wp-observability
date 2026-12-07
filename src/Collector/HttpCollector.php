<?php

declare(strict_types=1);

namespace n5s\WpObservability\Collector;

use n5s\WpObservability\Clock\ClockInterface;
use n5s\WpObservability\Hook\HooksInterface;
use n5s\WpObservability\Http\UrlRedactor;
use n5s\WpObservability\Logs\Channel;
use n5s\WpObservability\Logs\ChannelLogger;
use n5s\WpObservability\Logs\Severity;
use n5s\WpObservability\Metrics\Histogram;
use n5s\WpObservability\Metrics\Meter;
use n5s\WpObservability\Metrics\SpanMetricsProcessor;
use n5s\WpObservability\Propagation\TraceContextPropagator;
use n5s\WpObservability\Request\Request;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\ErrorType;
use n5s\WpObservability\Trace\ExceptionMessageSanitizer;
use n5s\WpObservability\Trace\SpanContext;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\SpansLimit;
use n5s\WpObservability\Trace\StatusData;
use n5s\WpObservability\Trace\Tracer;

/**
 * Times each outgoing call of the WordPress HTTP API once, for two consumers, each optional: a client span, on an
 * exported trace (the spans limit given), and a point of http.client.request.duration, whenever the boot exports
 * metrics (the meter given). A third consumer, the http log channel (the recorder given), reads the outcome of each
 * call and times nothing. With a propagator it also writes the trace context into each call's headers, sampled or
 * not, span or not: see inject(). It starts last on pre_http_request, when nothing intercepted the request, and ends on
 * http_api_debug, which every other return path of WP_Http::request() fires. Calls are synchronous: a stack pairs
 * starts and ends, matched by URL, so a request launched while another one runs closes first. One launched from a
 * pre_http_request callback (WordPress Beta Tester, FAIR) has usually ended before this start runs for the outer one;
 * Query Monitor, which starts earlier, pairs it with a key injected into the arguments, a change a side effect cannot
 * make. Named after Laps' Http_Collector.
 *
 * - One measurement: the point's value is the span's end minus its start, in seconds, so the two cannot disagree. The
 *   limit decides the span only: a call it refuses is still measured, and a measured call that makes no span takes
 *   no backtrace and redacts nothing.
 * - A point carries the bounded method, server.address, server.port, the status code and error.type, as the span
 *   does, and nothing else: no URL, no original method, no caller. A URL without a host gives no point.
 * - One outcome: what the span and the point call an error (error.type: a WP_Error, a 4xx, a 5xx) is the channel's
 *   failure, but for Query Monitor's two silent codes. Without a span or a point to feed, a call is paired and
 *   neither described nor timed: one that succeeds costs its two callbacks.
 * - Nothing once the tracer has ended: the package's own exports through a client built on the HTTP API are never
 *   measured.
 */
final class HttpCollector implements CollectorInterface
{
    private const array INFRASTRUCTURE_CLASSES = ['WP_Http'];

    /** WP_Http's wrappers, Query Monitor's list without the VIP ones. */
    private const array INFRASTRUCTURE_FUNCTIONS = [
        'wp_remote_request',
        'wp_remote_get',
        'wp_remote_post',
        'wp_remote_head',
        'wp_safe_remote_request',
        'wp_safe_remote_get',
        'wp_safe_remote_post',
        'wp_safe_remote_head',
        'wp_remote_fopen',
        'download_url',
    ];

    /**
     * Open entries kept at most, after json_decode()'s $depth and Symfony Serializer's max_depth: real nesting is one
     * to three deep, anything above is entries never closed.
     */
    private const int MAX_DEPTH = 32;

    /** The longest host a span's name carries, a DNS name's 253 characters: what a caller wrote must not go unbounded. */
    private const int MAX_HOST_LENGTH = 253;

    /**
     * The WP_Error codes the channel leaves out, Query Monitor's silent_http_errors: a request the site's own block list
     * refused (WP_HTTP_BLOCK_EXTERNAL), and airplane mode. The span and the point still call them errors.
     */
    private const array SILENT_ERROR_CODES = ['http_request_not_executed', 'airplane_mode_enabled'];

    /** The boundaries of http.server.request.duration, which the convention gives this histogram too, in seconds. */
    public const array EXPLICIT_BUCKET_BOUNDARIES = SpanMetricsProcessor::EXPLICIT_BUCKET_BOUNDARIES;

    /**
     * Open requests, innermost last: the URL that pairs the end; the start when a consumer took the call; the point's
     * attributes when the call is measured; the span's name and own attributes when it makes a span.
     *
     * @var list<array{url: ?string, start: ?int, point: ?array<string, int|string>, span: ?array{name: string, attributes: array<string, int|string>}, id: ?SpanId}>
     */
    private array $open = [];

    /**
     * The span ids written into a call's traceparent and not taken yet, keyed by that traceparent, oldest first: a call's
     * pre_http_request finds its own there, and a traceparent written by anyone else never names a span. Kept only when
     * the calls make spans, bounded as the open entries are.
     *
     * @var array<string, SpanId>
     */
    private array $spanIds = [];

    /** @var ?array<string, true> the hosts that get the header, lowercased; null for every host */
    private readonly ?array $targets;

    /** http.client.request.duration, without a meter none. */
    private readonly ?Histogram $duration;

    /**
     * @param ?SpansLimit $limit the span consumer, without it no span
     * @param ?Meter $meter the metric consumer, without it no measurement
     * @param ?TraceContextPropagator $propagator writes the trace context into the calls, without it nothing is written
     * @param ?list<string> $targets the hosts whose calls get it, compared in lowercase; null for every call, an empty
     *                               list for none (Sentry's trace_propagation_targets); checked by Options
     * @param ?ChannelLogger $logger the http channel's recorder, when the channel is on
     * @param ExceptionMessageSanitizer $sanitizer the message rule, for the text of a failure the channel records
     */
    public function __construct(
        private readonly HooksInterface $hooks,
        private readonly ClockInterface $clock,
        private readonly ?SpansLimit $limit,
        private readonly BacktraceFactory $backtraces,
        ?Meter $meter = null,
        private readonly ?TraceContextPropagator $propagator = null,
        ?array $targets = null,
        private readonly UrlRedactor $redactor = new UrlRedactor(),
        private readonly ?ChannelLogger $logger = null,
        private readonly ExceptionMessageSanitizer $sanitizer = new ExceptionMessageSanitizer(),
    ) {

        $this->duration = $meter?->createHistogram('http.client.request.duration', self::EXPLICIT_BUCKET_BOUNDARIES, 's', 'Duration of HTTP client requests.');
        $this->targets = $targets === null ? null : \array_fill_keys(\array_map(\strtolower(...), $targets), true);
    }

    public function register(Tracer $tracer): void
    {
        // Last: the site's own callbacks have set their headers, and the header carries the context as late as the
        // arguments can take it. Not for an empty list of targets, which no call matches.
        $propagator = $this->propagator;
        if ($propagator instanceof TraceContextPropagator && $this->targets !== []) {
            $this->hooks->addFilter('http_request_args', fn (mixed $args, mixed $url = null): mixed => $this->inject($tracer, $propagator, $args, $url), \PHP_INT_MAX, 2);
        }
        // Nothing to feed: no hook.
        if (!$this->limit instanceof SpansLimit && !$this->duration instanceof Histogram && !$this->logger instanceof ChannelLogger) {
            return;
        }
        // Last: a plugin that intercepts the request (a mock, a cache) has had its say, and an intercepted request
        // makes no network call and never reaches http_api_debug. The arguments are the preemptive value (the
        // filtered value, left as it is), the request arguments and the URL as the caller gave it. The channel needs it
        // too: for a URL wp_safe_remote_*() refuse, http_api_debug gets false, and only the start knows the host.
        $this->hooks->addFilterSideEffectLast('pre_http_request', function (mixed ...$arguments) use ($tracer): void {
            $this->start($tracer, $arguments[0] ?? null, $arguments[1] ?? null, $arguments[2] ?? null);
        }, 3);
        // First: the clock is read closest to the end of the call, and the channel reads the error as WordPress built
        // it. The arguments are the response, the context, the transport class, the request arguments and the URL
        // WordPress validated.
        $this->hooks->addAction('http_api_debug', function (mixed ...$arguments) use ($tracer): void {
            $this->end($tracer, $arguments[0] ?? null, $arguments[1] ?? null, $arguments[3] ?? null, $arguments[4] ?? null);
        }, \PHP_INT_MIN, 5);
    }

    /**
     * The trace context in the call's headers: the fields already there removed whatever their case, then traceparent
     * with a new span id, and tracestate when the trace has one (OTel's Guzzle and PSR-18 instrumentations, W3C's rule
     * that a participant sends its own operation as the parent). A new id for every call, sampled or not, span or not
     * (the OTel SDK's rule); the call's span takes it at pre_http_request. Only a call to a target, and only for arguments
     * that are an array whose headers are an array, null or an empty string (what core makes an array a few lines later):
     * any other value, string headers included, is returned as it is. Nothing once the tracer has ended: the package's
     * own exports carry no header.
     */
    private function inject(Tracer $tracer, TraceContextPropagator $propagator, mixed $args, mixed $url): mixed
    {
        if (!\is_array($args) || $tracer->hasEnded() || !$this->isTarget($url)) {
            return $args;
        }
        $headers = $args['headers'] ?? null;
        if ($headers === null || $headers === '') {
            $headers = [];
        }
        if (!\is_array($headers)) {
            return $args;
        }
        foreach (\array_keys($headers) as $name) {
            if (\is_string($name) && \in_array(\strtolower($name), TraceContextPropagator::FIELDS, true)) {
                unset($headers[$name]);
            }
        }
        $spanId = SpanId::generate();
        $fields = [];
        $propagator->inject($fields, new SpanContext($tracer->getTraceId(), $spanId, $tracer->isSampled(), $tracer->getTraceState()));
        foreach ($fields as $name => $value) {
            $headers[$name] = $value;
        }
        $args['headers'] = $headers;
        // Only the calls that make spans read it back.
        if ($this->limit instanceof SpansLimit) {
            $this->spanIds[$fields[TraceContextPropagator::TRACEPARENT]] = $spanId;
            if (\count($this->spanIds) > self::MAX_DEPTH) {
                unset($this->spanIds[\array_key_first($this->spanIds)]);
            }
        }

        return $args;
    }

    /**
     * Whether the call goes to a target: every call without a list; with one, a call whose URL, as the caller gave it,
     * has a host in the list, compared in lowercase, port, path and scheme left out (Sentry PHP's rule). A URL without
     * a host matches no list.
     */
    private function isTarget(mixed $url): bool
    {
        if ($this->targets === null) {
            return true;
        }
        $url = $url instanceof \Stringable ? (string) $url : $url;
        $host = \is_string($url) ? \parse_url(\trim($url), \PHP_URL_HOST) : null;

        return \is_string($host) && isset($this->targets[\strtolower($host)]);
    }

    /**
     * The span id inject() wrote into these arguments, taken out of the list so that it names one span at most; null
     * when the traceparent there is not one it issued (none, rewritten by a later callback, written by anyone else).
     * The header is found whatever the letter case of its key: a later callback may only have re-keyed it.
     */
    private function takeSpanId(mixed $args): ?SpanId
    {
        if (!\is_array($args) || !\is_array($args['headers'] ?? null)) {
            return null;
        }
        foreach ($args['headers'] as $name => $traceparent) {
            if (!\is_string($name) || \strcasecmp($name, TraceContextPropagator::TRACEPARENT) !== 0 || !\is_string($traceparent) || !isset($this->spanIds[$traceparent])) {
                continue;
            }
            $spanId = $this->spanIds[$traceparent];
            unset($this->spanIds[$traceparent]);

            return $spanId;
        }

        return null;
    }

    private function start(Tracer $tracer, mixed $preempt, mixed $args, mixed $url): void
    {
        // Taken first: a call answered in place of the network makes no span, and its id goes.
        $spanId = $this->spanIds === [] ? null : $this->takeSpanId($args);
        if ($preempt !== false || $tracer->hasEnded()) {
            return;
        }
        // Pushed whatever happens below (a URL that is no string, a refusal, a failure Rescue contains): this
        // request's http_api_debug must close this entry, not an outer one.
        $entry = ['url' => null, 'start' => null, 'point' => null, 'span' => null, 'id' => $spanId];
        try {
            // WordPress casts a Stringable URL in its first string function; cast here, a __toString() that throws
            // still leaves its entry.
            $url = $url instanceof \Stringable ? (string) $url : $url;
            if (!\is_string($url)) {
                return;
            }
            // WordPress sends the URL trimmed (wp_kses_bad_protocol()): url.full and server.* describe that one.
            $url = \trim($url);
            $entry['url'] = $this->normalize($url);
            // The limit decides the span only: a call it refuses is still measured.
            $isSpan = $this->limit?->consume('http') ?? false;
            [$entry['point'], $entry['span']] = $this->describe($isSpan, $args, $url);
            // The clock last, as the end reads it first: neither consumer counts the collector's own work. One read for
            // both, so that a point and its span cannot disagree.
            if ($entry['point'] !== null || $entry['span'] !== null) {
                $entry['start'] = $this->clock->now();
            }
        } finally {
            $this->open[] = $entry;
            // Entries never closed (a request intercepted after the start, a throwable WP_Http does not catch, such
            // as Requests' InvalidArgument) would pile up over a long run: the oldest goes, as Sentry's breadcrumbs.
            if (\count($this->open) > self::MAX_DEPTH) {
                \array_shift($this->open);
            }
        }
    }

    private function end(Tracer $tracer, mixed $response, mixed $context, mixed $args, mixed $url): void
    {
        if ($context !== 'response') {
            return;
        }
        $end = $this->clock->now();
        $entry = $this->close(\is_string($url) ? $this->normalize($url) : $url);
        if ($tracer->hasEnded()) {
            return;
        }
        $outcome = $this->outcome($response);
        $span = null;
        $spanId = null;
        if ($entry !== null && $entry['start'] !== null) {
            $start = $entry['start'];
            // The metric first, then the span work. Bounded at zero: a clock that stepped back is no negative duration.
            if ($entry['point'] !== null) {
                $this->duration?->record(\max(0, $end - $start) / 1e9, Attributes::create([...$entry['point'], ...$outcome]));
            }
            $span = $entry['span'];
            if ($span !== null) {
                // The id given now, not read back: a span that waits for adoption is recorded without a return value,
                // and the channel's record names it all the same.
                $spanId = $entry['id'] ?? SpanId::generate();
                $tracer->recordSpan($span['name'], $start, $end, SpanKind::Client, Attributes::create([...$span['attributes'], ...$outcome]), status: $this->status($outcome, $response, $url), spanId: $spanId);
            }
        }
        // The URL WordPress validated, else the one the call started with (false when wp_safe_remote_*() refused it).
        $this->log($outcome, $response, $args, \is_string($url) ? $url : $entry['url'] ?? null, $span, $spanId);
    }

    /**
     * A failed call for the http channel: a WP_Error and a 5xx at the Error severity, a 4xx at Warn (DecaLog's levels),
     * but for SILENT_ERROR_CODES; a call without a status (a non-blocking one) is no failure. The record carries what the
     * call's span carries (the bounded method, the server, url.full redacted, the caller), error.type and the status
     * code, and the id of that span when the call made one, else the innermost open span's. Its body is DecaLog's line
     * with the host in place of the URL, "{message}: {METHOD} {host}", the message being the span's description put
     * through the message rule, or the status code and its reason phrase. A failure is the method, the server and
     * error.type: a repeat costs one key lookup, no backtrace. The request's headers, body and cookies, and the
     * response's headers and body are never read.
     *
     * @param array<string, int|string> $outcome
     * @param ?array{name: string, attributes: array<string, int|string>} $span the call's span, when it made one
     */
    private function log(array $outcome, mixed $response, mixed $args, mixed $url, ?array $span, ?SpanId $spanId): void
    {
        $logger = $this->logger;
        $type = $outcome['error.type'] ?? null;
        if (!$logger instanceof ChannelLogger || $type === null || \in_array($type, self::SILENT_ERROR_CODES, true)) {
            return;
        }
        $url = \is_string($url) ? $url : null;
        $attributes = $span['attributes'] ?? [...$this->request($args)[0], ...($url === null ? [] : $this->server($url))];
        $method = (string) ($attributes['http.request.method'] ?? 'GET');
        $address = (string) ($attributes['server.address'] ?? '');
        $key = $method . "\0" . $address . ':' . ($attributes['server.port'] ?? '') . "\0" . $type;
        if ($logger->increment(Channel::Http, $key)) {
            return;
        }
        if ($span === null) {
            $attributes = [...$attributes, ...($url === null ? [] : ['url.full' => $this->redactor->redact($url)]), ...$this->caller()];
        }
        unset($attributes['http.request.method_original']);
        $status = $outcome['http.response.status_code'] ?? null;
        $message = $response instanceof \WP_Error ? $this->sanitizer->sanitize($this->getErrorMessage($response, $url)) : $this->reason($status, $response);
        $body = ($message === '' ? $type : $message) . ': ' . ($method === '_OTHER' ? 'HTTP' : $method) . ($address === '' ? '' : ' ' . $address);
        $severity = \is_int($status) && $status < 500 ? Severity::Warn : Severity::Error;
        $logger->log(Channel::Http, $severity, $body, Attributes::create([...$attributes, ...$outcome]), $key, $spanId);
    }

    /**
     * The status code and its reason phrase as the server sent it, the phrase put through the message rule: the server
     * writes it, and withExceptionMessages(false) removes it.
     */
    private function reason(mixed $status, mixed $response): string
    {
        $reason = \is_array($response) && \is_array($response['response'] ?? null) ? ($response['response']['message'] ?? null) : null;
        $reason = \is_string($reason) ? $this->sanitizer->sanitize($reason) : '';

        return \trim(\sprintf('%s %s', \is_int($status) ? $status : '', $reason));
    }

    /**
     * The entry for this URL nearest the top; the entries above it were never closed (a request intercepted after
     * the arming, a throwable WP_Http does not catch) and are dropped. The top entry when none matches: WordPress
     * passes the URL it validated, or false when wp_safe_remote_*() reject it.
     *
     * @return ?array{url: ?string, start: ?int, point: ?array<string, int|string>, span: ?array{name: string, attributes: array<string, int|string>}, id: ?SpanId}
     */
    private function close(mixed $url): ?array
    {
        for ($index = \count($this->open) - 1; $index >= 0; --$index) {
            if ($this->open[$index]['url'] === $url) {
                $entry = $this->open[$index];
                $this->open = \array_slice($this->open, 0, $index);

                return $entry;
            }
        }

        return \array_pop($this->open);
    }

    /**
     * The URL as wp_kses_bad_protocol() hands it to http_api_debug: trimmed, its scheme lowercased. Both sides of the
     * match go through it; url.full keeps the scheme as the caller wrote it. After Guzzle's UriNormalizer::normalize().
     */
    private function normalize(string $url): string
    {
        $url = \trim($url);
        $scheme = \parse_url($url, \PHP_URL_SCHEME);

        return \is_string($scheme) ? \substr_replace($url, \strtolower($scheme), 0, \strlen($scheme)) : $url;
    }

    /**
     * What each consumer that takes the call needs, described once: for the point, the method bounded as for the root
     * span (semconv's _OTHER) and the server, only when the URL has a host (server.address is required); for the span,
     * its name, the same method with the original beside it, the URL redacted, the server and the caller. The span-only
     * work (the redaction, the backtrace) only for a span. The name is the method and the host ("GET api.wordpress.org",
     * as Elastic APM's agents and cboxdk name the span): the conventions ask for the method alone without a
     * low-cardinality target and forbid the path, and a site calls few hosts. The method alone without a host, or with
     * one longer than a DNS name can be.
     *
     * @return array{?array<string, int|string>, ?array{name: string, attributes: array<string, int|string>}}
     */
    private function describe(bool $isSpan, mixed $args, string $url): array
    {
        if (!$isSpan && !$this->duration instanceof Histogram) {
            return [null, null];
        }
        [$request, $original] = $this->request($args);
        $server = $this->server($url);
        $point = $server !== [] && $this->duration instanceof Histogram ? [...$request, ...$server] : null;
        if (!$isSpan) {
            return [$point, null];
        }
        $attributes = $request;
        if ($original !== $request['http.request.method']) {
            $attributes['http.request.method_original'] = $original;
        }
        $attributes['url.full'] = $this->redactor->redact($url);
        $name = $request['http.request.method'] === '_OTHER' ? 'HTTP' : $request['http.request.method'];
        $address = (string) ($server['server.address'] ?? '');
        if ($address !== '' && \strlen($address) <= self::MAX_HOST_LENGTH) {
            $name .= ' ' . $address;
        }

        return [$point, ['name' => $name, 'attributes' => [...$attributes, ...$server, ...$this->caller()]]];
    }

    /**
     * The method of the call bounded as for the root span (semconv's _OTHER), and as the arguments give it, GET when
     * they give none.
     *
     * @return array{array{'http.request.method': string}, string}
     */
    private function request(mixed $args): array
    {
        $original = \is_array($args) && \is_string($args['method'] ?? null) ? $args['method'] : 'GET';
        $method = \strtoupper($original);

        return [['http.request.method' => \in_array($method, Request::KNOWN_METHODS, true) ? $method : '_OTHER'], $original];
    }

    /**
     * The attribution of the call, read now: inside WP_Http::request(), at its start or at its end, the caller is the
     * same frame.
     *
     * @return array<string, int|string>
     */
    private function caller(): array
    {
        return $this->backtraces->create(self::INFRASTRUCTURE_CLASSES, self::INFRASTRUCTURE_FUNCTIONS)->getAttributes();
    }

    /**
     * The host lowercased (PSR-7's getHost(), the root's server.address) and the port (from the URL, else from the
     * scheme; port 0 is no TCP port, as for the root, and named in the URL it leaves no default); nothing without a
     * host.
     *
     * @return array<string, int|string>
     */
    private function server(string $url): array
    {
        $parts = \parse_url($url);
        $host = \is_array($parts) ? ($parts['host'] ?? '') : '';
        if ($host === '') {
            return [];
        }
        $server = ['server.address' => \strtolower($host)];
        $port = $parts['port'] ?? match (\strtolower($parts['scheme'] ?? '')) {
            'https' => 443,
            'http' => 80,
            default => null,
        };
        if ($port !== null && $port > 0) {
            $server['server.port'] = $port;
        }

        return $server;
    }

    /**
     * What both consumers read of the response: the status code received, and error.type for a WP_Error or a 4xx /
     * 5xx (the conventions' client rule).
     *
     * @return array<string, int|string>
     */
    private function outcome(mixed $response): array
    {
        if ($response instanceof \WP_Error) {
            return ['error.type' => ErrorType::fromCode($response->get_error_code())];
        }
        $code = \is_array($response) && \is_array($response['response'] ?? null) ? ($response['response']['code'] ?? null) : null;
        if (!\is_int($code)) {
            return [];
        }
        if ($code < 400) {
            return ['http.response.status_code' => $code];
        }

        return ['http.response.status_code' => $code, 'error.type' => (string) $code];
    }

    /**
     * The span's status: an error for what outcome() calls one. A WP_Error message copies URLs with their query string:
     * they are redacted.
     *
     * @param array<string, int|string> $outcome
     */
    private function status(array $outcome, mixed $response, mixed $url): ?StatusData
    {
        if (!$response instanceof \WP_Error) {
            return isset($outcome['error.type']) ? StatusData::error() : null;
        }

        return StatusData::error($this->getErrorMessage($response, $url));
    }

    /**
     * The message of a WP_Error with its URLs redacted: the span's description, and the text the channel puts through
     * the message rule. A message that is no string is none.
     */
    private function getErrorMessage(\WP_Error $error, mixed $url): string
    {
        $message = $error->get_error_message();
        if (!\is_string($message)) {
            return '';
        }
        // WordPress copies the URL unencoded ("User has blocked requests through HTTP to the URL: %s"): a space in its
        // query would end redactMessage()'s match, and what follows would leak. It copies one only after its scheme
        // check (class-wp-http.php l.294): a URL without one ("a") is no part of the message.
        if (\is_string($url) && \is_string(\parse_url($url, \PHP_URL_SCHEME))) {
            $message = \str_replace($url, $this->redactor->redact($url), $message);
        }

        return $this->redactor->redactMessage($message);
    }
}
