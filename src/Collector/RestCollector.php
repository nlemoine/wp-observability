<?php

declare(strict_types=1);

namespace n5s\WpObservability\Collector;

use n5s\WpObservability\Exception\LogicException;
use n5s\WpObservability\Hook\HooksInterface;
use n5s\WpObservability\Logs\Channel;
use n5s\WpObservability\Logs\ChannelLogger;
use n5s\WpObservability\Logs\Severity;
use n5s\WpObservability\Phase\Boundary;
use n5s\WpObservability\Phase\Mark;
use n5s\WpObservability\Phase\Marks;
use n5s\WpObservability\Request\Request;
use n5s\WpObservability\Request\RequestContext;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\ErrorType;
use n5s\WpObservability\Trace\ExceptionMessageSanitizer;
use n5s\WpObservability\Trace\Span;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\StatusData;
use n5s\WpObservability\Trace\Tracer;
use n5s\WpObservability\Transaction\HttpRoute;
use n5s\WpObservability\Transaction\TransactionName;
use n5s\WpObservability\Transaction\TransactionNamerInterface;

/**
 * The REST API: the REST takeover of the phase chain (wp.main, wp.rest.init, wp.rest), one wp.rest.dispatch span per
 * WP_REST_Server::dispatch() (served requests, block-editor preloads, _embed, /batch/v1), the Rest
 * context and the transaction name from the matched route. Construction and register() call no
 * WordPress function; WordPress objects are only read inside the callbacks, behind instanceof.
 *
 * A dispatch span is found again by its request object. serve_batch_request_v1() is the exception: it
 * gives rest_pre_dispatch a clone of each sub-request and the later hooks the original, so a request the
 * storage does not hold is matched to the most recently started stored dispatch whose request has the
 * same method and route (the clone keeps both; only its URL params, attributes and defaults are reset). A
 * request whose span has already ended is never matched that way: the second end hook of a dispatch
 * (rest_post_dispatch after rest_request_after_callbacks) is a no-op, whatever else is open.
 */
final class RestCollector implements CollectorInterface, TransactionNamerInterface
{
    private ?Tracer $tracer = null;

    private bool $named = false;

    /**
     * WordPress serves this request through the REST server: rest_pre_serve_request fired, or a takeover boundary was
     * accepted (REST_REQUEST defined).
     */
    private bool $served = false;

    /**
     * The matched route as http.route, captured when the request is served, from the served response or else
     * the one rest_post_dispatch saw for the same request; null when no route matched.
     */
    private ?string $route = null;

    /**
     * Read and written through ArrayAccess: contains(), attach() and detach() are deprecated since PHP 8.5.
     *
     * @var \SplObjectStorage<\WP_REST_Request, Span> open dispatch spans, by request object
     */
    private \SplObjectStorage $dispatches;

    /**
     * The hook requests whose dispatch span endDispatch() has ended. Weak, so it keeps no ended request
     * alive and needs no reset.
     *
     * @var \WeakMap<\WP_REST_Request, true>
     */
    private \WeakMap $ended;

    /**
     * The request dispatch() is matching to a route: its rest_pre_dispatch result was empty, and neither
     * rest_request_before_callbacks (a route matched) nor an end came yet. A rest_no_route error ends it only then.
     */
    private ?\WP_REST_Request $matching = null;

    /**
     * The route of each request's response as rest_post_dispatch saw it, before serve_request() replaces it
     * with its ?_envelope wrapper, a new response that matched no route. Weak, so it keeps no request alive.
     *
     * @var \WeakMap<\WP_REST_Request, string>
     */
    private \WeakMap $routes;

    /** @var \Closure(\WP_Error): mixed */
    private readonly \Closure $convertError;

    /**
     * @param ?ChannelLogger $logger the rest channel's recorder, when the channel is on
     * @param ExceptionMessageSanitizer $sanitizer the message rule, for the description of a failed dispatch and its
     *                                             record
     * @param ?callable(\WP_Error): mixed $convertError the response WordPress answers for an error, whose status the
     *                                                  dispatch has; defaults to rest_convert_error_to_response(), a
     *                                                  seam for the unit suite, which runs without WordPress
     */
    public function __construct(
        private readonly Marks $marks,
        private readonly HooksInterface $hooks,
        private readonly ?ChannelLogger $logger = null,
        private readonly ExceptionMessageSanitizer $sanitizer = new ExceptionMessageSanitizer(),
        ?callable $convertError = null,
    ) {

        $this->dispatches = new \SplObjectStorage();
        $this->ended = new \WeakMap();
        $this->routes = new \WeakMap();
        $this->convertError = $convertError === null ? static fn (\WP_Error $error): mixed => \rest_convert_error_to_response($error) : $convertError(...);
    }

    /**
     * The REST takeover closes the neutral stretch after wp_loaded as wp.main: at the start of rest_api_init when
     * REST_REQUEST is defined then (rest_api_loaded() defines it right before rest_get_server() builds the server), else
     * on rest_jsonp_enabled, the first filter serve_request() applies, when the server was built earlier (a plugin
     * calling rest_get_server() on init): wp.rest.init then does not exist. REST_REQUEST is required for both:
     * rest_api_init also fires for preloads outside REST, and wp_is_jsonp_request() applies rest_jsonp_enabled too.
     * Both also need a front or rest context, the only ones WordPress serves REST from: a WP-CLI command defining
     * REST_REQUEST moves nothing. wp.rest runs to the shutdown.
     *
     * @return list<Boundary>
     */
    public function boundaries(): array
    {
        $contexts = [RequestContext::Front->value, RequestContext::Rest->value];

        return [
            Boundary::start('rest_api_init')
                ->withFrom(null)
                ->withConstant('REST_REQUEST')
                ->withContexts(...$contexts)
                ->withName('wp.main')
                ->withTo('wp.rest.init'),
            Boundary::startFilter('rest_jsonp_enabled')
                ->withFrom(null)
                ->withConstant('REST_REQUEST')
                ->withContexts(...$contexts)
                ->withName('wp.main')
                ->withTo('wp.rest'),
            Boundary::end('rest_api_init')
                ->withFrom('wp.rest.init')
                ->withTo('wp.rest'),
        ];
    }

    public function register(Tracer $tracer): void
    {
        $this->tracer = $tracer;
        // An accepted takeover: REST_REQUEST is certain, so the context is Rest even when the URL guessed Front (a custom
        // rest_url_prefix) and the endpoint exits before rest_pre_serve_request.
        foreach ([Mark::start('rest_api_init'), Mark::startFilter('rest_jsonp_enabled')] as $mark) {
            $this->marks->addListener($mark->name, function () use ($tracer): void {
                $this->served = true;
                $root = $tracer->getRootSpan();
                // The integrator may have ended the root span: no misuse to report.
                if ($root->isRecording()) {
                    RequestContext::Rest->correct($root);
                }
            });
        }
        // First, with the result: a plugin serving at priority 10 may echo and exit before later callbacks run.
        $this->hooks->addFilterSideEffect('rest_pre_serve_request', function (mixed $served, mixed $result, mixed $request) use ($tracer): void {
            $this->served = true;
            $this->route = $this->matchedRoute($result) ?? $this->rememberedRoute($request);
            $root = $tracer->getRootSpan();
            // The integrator may have ended the root span: no misuse to report.
            if ($root->isRecording()) {
                RequestContext::Rest->correct($root);
            }
        }, \PHP_INT_MIN, 3);
        // A served REST request exits inside parse_request, so `wp` firing proves a Rest guessed from the URL
        // was wrong (a page under /wp-json/, a custom rest_url_prefix), unless a takeover proved it right. Container::getCollectors() queues this
        // collector before the template one, whose naming runs on the same hook and priority.
        $this->hooks->addAction('wp', function () use ($tracer): void {
            $root = $tracer->getRootSpan();
            if (!$this->served && $root->isRecording() && RequestContext::fromSpan($root) === RequestContext::Rest) {
                RequestContext::Front->correct($root);
            }
        }, \PHP_INT_MAX, 0);
        $this->hooks->addFilterSideEffect('rest_pre_dispatch', function (mixed $result, mixed $server, mixed $request) use ($tracer): void {
            $this->startDispatch($tracer, $request);
        }, \PHP_INT_MIN, 3);
        $this->hooks->addFilterSideEffect('rest_dispatch_request', function (mixed $result, mixed $request, mixed $route): void {
            $dispatched = $this->dispatchedRequest($request);
            $span = $dispatched instanceof \WP_REST_Request ? $this->dispatches[$dispatched] : null;
            // Tracer::end() closes the open spans but they stay stored until shutdown:start.
            if ($span instanceof Span && $span->isRecording() && \is_string($route) && $route !== '') {
                $span->setAttribute('http.route', HttpRoute::fromRestRoute($route));
            }
        }, \PHP_INT_MIN, 3);
        // A non-empty rest_pre_dispatch result is what dispatch() returns, right after the filter (empty() is its
        // test): the span ends after the last callback, which did the work.
        $this->hooks->addFilterSideEffectLast('rest_pre_dispatch', function (mixed $result, mixed $server, mixed $request): void {
            $this->endShortCircuited($result, $request);
        }, 3);
        // An unknown route: match_request_to_handler() builds a rest_no_route WP_Error, then dispatch() returns it. A
        // matched route fires rest_request_before_callbacks first: the matching is over.
        $this->hooks->addAction('wp_error_added', $this->endUnmatched(...), \PHP_INT_MAX, 1);
        $this->hooks->addFilterSideEffect('rest_request_before_callbacks', function (): void {
            $this->matching = null;
        }, \PHP_INT_MIN, 1);
        // dispatch() fires rest_request_after_callbacks for a matched route; its callers apply rest_post_dispatch
        // afterwards. The first of the two ends the span, the second finds nothing. A dispatch whose handler throws
        // fires neither: shutdown:start ends it. Last: the response is the one WordPress answers, whatever a callback
        // replaced it with. A failure to read it still ends the span.
        $this->hooks->addFilterSideEffect('rest_request_after_callbacks', function (mixed $response, mixed $handler, mixed $request): void {
            try {
                $this->recordFailure($response, $request);
            } finally {
                $this->endDispatch($request);
            }
        }, \PHP_INT_MAX, 3);
        $this->hooks->addFilterSideEffect('rest_post_dispatch', function (mixed $result, mixed $server, mixed $request): void {
            $this->rememberRoute($result, $request);
            $this->endDispatch($request);
        }, \PHP_INT_MAX, 3);
        $this->marks->addListener(Mark::start('shutdown')->name, $this->endDispatches(...));
    }

    /** Names the root span after the matched route when the request's context is rest; "rest" alone without a route. */
    public function nameTransaction(): void
    {
        if ($this->named) {
            return;
        }
        $root = $this->tracer()->getRootSpan();
        // The integrator ended the root span, directly or through Tracer::end(): no misuse to report.
        if (!$root->isRecording() || RequestContext::fromSpan($root) !== RequestContext::Rest) {
            return;
        }
        $method = $root->getAttributes()->get('http.request.method');
        $root->updateName(TransactionName::format(\is_string($method) ? $method : null, $this->route ?? 'rest'));
        if ($this->route !== null) {
            $root->setAttribute('http.route', $this->route);
        }
        $this->named = true;
    }

    /**
     * The registered route of a response as http.route; null when the result is no WP_REST_Response
     * or no route matched (get_matched_route() is empty for a 404 and for a rest_pre_dispatch short-circuit).
     */
    private function matchedRoute(mixed $result): ?string
    {
        if (!$result instanceof \WP_REST_Response) {
            return null;
        }
        $route = $result->get_matched_route();

        return \is_string($route) && $route !== '' ? HttpRoute::fromRestRoute($route) : null;
    }

    private function rememberRoute(mixed $result, mixed $request): void
    {
        $route = $this->matchedRoute($result);
        if ($route !== null && $request instanceof \WP_REST_Request) {
            $this->routes[$request] = $route;
        }
    }

    /** The route rest_post_dispatch saw for this request; null when it saw none or the request is no WP_REST_Request. */
    private function rememberedRoute(mixed $request): ?string
    {
        return $request instanceof \WP_REST_Request ? $this->routes[$request] ?? null : null;
    }

    private function startDispatch(Tracer $tracer, mixed $request): void
    {
        // An integrator may end the tracer early: that is no misuse to report.
        if ($tracer->hasEnded() || !$request instanceof \WP_REST_Request || isset($this->dispatches[$request])) {
            return;
        }
        // The REST method honours _method and X-HTTP-Method-Override, both client-controlled: bounded like the root's.
        $method = $request->get_method();
        $this->dispatches[$request] = $tracer->startSpan('wp.rest.dispatch', SpanKind::Internal, null, Attributes::create([
            'http.request.method' => \in_array($method, Request::KNOWN_METHODS, true) ? $method : '_OTHER',
        ]));
    }

    private function endDispatch(mixed $request): void
    {
        $dispatched = $this->dispatchedRequest($request);
        if (!$request instanceof \WP_REST_Request || !$dispatched instanceof \WP_REST_Request) {
            return;
        }
        $span = $this->dispatches[$dispatched];
        unset($this->dispatches[$dispatched]);
        $this->ended[$request] = true;
        if ($this->matching === $dispatched) {
            $this->matching = null;
        }
        if ($span->isRecording()) {
            $span->end();
        }
    }

    /**
     * A dispatch whose answer has a status of 500 or more, on every boot, the channel on or off: its span gets the Error
     * status, error.type and http.response.status_code, and with the channel a record of the rest channel carries the
     * span's id. The status is the one WordPress answers: for a WP_Error, the response rest_convert_error_to_response()
     * builds (the last numeric status of its data, 500 without one); for a response, its own; anything else is a
     * success. error.type is the error's first code through ErrorType's rule, or the status for a response. A WP_Error's
     * first message goes through the message rule into the span's description and the record's body (a message that is
     * no string is none); its data, which can hold submitted values, and the request's parameters are never read.
     */
    private function recordFailure(mixed $response, mixed $request): void
    {
        $error = $response instanceof \WP_Error ? $response : null;
        if ($error instanceof \WP_Error) {
            $response = ($this->convertError)($error);
        }
        $status = $response instanceof \WP_HTTP_Response ? $response->get_status() : null;
        if (!\is_int($status) || $status < 500) {
            return;
        }
        $type = $error instanceof \WP_Error ? ErrorType::fromCode($error->get_error_code()) : (string) $status;
        // A message that is no string is none.
        $message = $error instanceof \WP_Error ? $error->get_error_message() : '';
        $message = \is_string($message) ? $this->sanitizer->sanitize($message) : '';
        $body = $message === '' ? $type : $type . ': ' . $message;
        $dispatched = $this->dispatchedRequest($request);
        $span = $dispatched instanceof \WP_REST_Request ? $this->dispatches[$dispatched] : null;
        $outcome = ['error.type' => $type, 'http.response.status_code' => $status];
        if ($span instanceof Span && $span->isRecording()) {
            $span->setStatus(StatusData::error($message));
            $span->setAttributes(Attributes::create($outcome));
        }
        $logger = $this->logger;
        if (!$logger instanceof ChannelLogger) {
            return;
        }
        $attributes = [...$this->describe($span, $request), ...$outcome];
        $logger->log(Channel::Rest, Severity::Error, $body, Attributes::create($attributes), ($attributes['http.request.method'] ?? '') . "\0" . ($attributes['http.route'] ?? '') . "\0" . $type, $span?->getSpanId());
    }

    /**
     * The method and the registered route of a dispatch, as its span carries them; without a span, the request's method
     * bounded as the span's would be, and no route: the requested path is never one.
     *
     * @return array<string, string>
     */
    private function describe(?Span $span, mixed $request): array
    {
        if ($span instanceof Span) {
            $attributes = [];
            foreach (['http.request.method', 'http.route'] as $key) {
                $value = $span->getAttributes()->get($key);
                if (\is_string($value)) {
                    $attributes[$key] = $value;
                }
            }

            return $attributes;
        }
        if (!$request instanceof \WP_REST_Request) {
            return [];
        }
        $method = $request->get_method();

        return ['http.request.method' => \in_array($method, Request::KNOWN_METHODS, true) ? $method : '_OTHER'];
    }

    /**
     * dispatch() returns a non-empty rest_pre_dispatch result as it is: empty() is its test. An empty one sends a
     * stored request to match_request_to_handler().
     */
    private function endShortCircuited(mixed $result, mixed $request): void
    {
        if ((bool) $result) {
            $this->endDispatch($request);

            return;
        }
        if ($request instanceof \WP_REST_Request && isset($this->dispatches[$request])) {
            $this->matching = $request;
        }
    }

    /**
     * The request match_request_to_handler() failed to match, on a rest_no_route WP_Error: the one being matched, while
     * it is still the innermost open dispatch and unmatched. A rest_no_route error built anywhere else (a
     * rest_pre_dispatch callback, a matched handler, serve_batch_request_v1() matching its sub-requests, whose clones
     * stay unmatched) ends nothing.
     */
    private function endUnmatched(mixed $code): void
    {
        $matching = $this->matching;
        if ($code !== 'rest_no_route' || !$matching instanceof \WP_REST_Request) {
            return;
        }
        $innermost = null;
        foreach ($this->dispatches as $request) {
            $innermost = $request;
        }
        if ($innermost === $matching && $matching->get_attributes() === []) {
            $this->endDispatch($matching);
        }
    }

    /**
     * Ends every dispatch still open at shutdown:start, innermost first, the way Tracer::end() closes its
     * stack: the storage is reset before the loop and a failing processor stops no span from ending; the
     * first failure is rethrown afterwards.
     */
    private function endDispatches(int $epochNanos): void
    {
        $open = [];
        foreach ($this->dispatches as $request) {
            $open[] = $this->dispatches[$request];
        }
        $this->dispatches = new \SplObjectStorage();
        $this->matching = null;
        $failure = null;
        foreach (\array_reverse($open) as $span) {
            try {
                if ($span->isRecording()) {
                    $span->end($epochNanos);
                }
            } catch (\Throwable $throwable) {
                $failure ??= $throwable;
            }
        }
        if ($failure instanceof \Throwable) {
            throw $failure;
        }
    }

    /**
     * The stored request a hook's request stands for: itself when stored, else, for a batch sub-request
     * whose rest_pre_dispatch received a clone, the most recently stored clone with the same method and route.
     * A clone keeps no attributes (serve_batch_request_v1() resets them and matches the original), so a matched
     * dispatch with the same method and route around the batch is never taken for one. Null when nothing matches,
     * and for a request whose span has already ended. A stored span only stops recording through Tracer::end(), and
     * both callers check isRecording() before using it.
     */
    private function dispatchedRequest(mixed $request): ?\WP_REST_Request
    {
        if (!$request instanceof \WP_REST_Request) {
            return null;
        }
        if (isset($this->dispatches[$request])) {
            return $request;
        }
        if (isset($this->ended[$request])) {
            return null;
        }
        $match = null;
        foreach ($this->dispatches as $stored) {
            if ($stored->get_attributes() === [] && $stored->get_method() === $request->get_method() && $stored->get_route() === $request->get_route()) {
                $match = $stored;
            }
        }

        return $match;
    }

    private function tracer(): Tracer
    {
        return $this->tracer ?? throw new LogicException('RestCollector is not registered.');
    }
}
