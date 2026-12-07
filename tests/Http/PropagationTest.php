<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Http;

use n5s\WpObservability\Tests\Support\Receiver;
use n5s\WpObservability\Trace\SpanContext;
use n5s\WpObservability\Trace\SpanId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

/**
 * The trace context the package sends out, as docs/browser.md and docs/propagation.md state it, on both servers: the
 * boot's Server-Timing traceparent field on every response PHP serves, the two metas in the page head, and the
 * traceparent and tracestate headers on the site's outgoing calls, its calls to itself included.
 *
 * @phpstan-import-type StoredRequest from Receiver
 */
final class PropagationTest extends WebTestCase
{
    /**
     * One case per kind of response and server: the request, then the response's status.
     *
     * @return iterable<string, array{string, string, string, array<string, string>, ?string, int}>
     */
    public static function responses(): iterable
    {
        $responses = [
            'a page' => ['GET', '/', [], null, 200],
            'a REST route' => ['GET', '/wp-json/wp/v2/posts', [], null, 200],
            'admin-ajax.php' => ['POST', '/wp-admin/admin-ajax.php', ['Content-Type' => 'application/x-www-form-urlencoded'], 'action=heartbeat', 200],
            // auth_redirect() exits before admin_init.
            'a redirect' => ['GET', '/wp-admin/', [], null, 302],
            'a 404' => ['GET', '/wpobs-nothing-matches/', [], null, 404],
        ];
        foreach (self::servers() as $label => [$server]) {
            foreach ($responses as $response => $case) {
                yield $label . ', ' . $response => [$server, ...$case];
            }
        }
    }

    /** @param array<string, string> $headers */
    #[Test]
    #[DataProvider('responses')]
    public function everyResponseCarriesTheRootContext(string $server, string $method, string $uri, array $headers, ?string $body, int $status): void
    {
        $parent = self::createSpanContext();

        $response = $this->request($server, $method, $uri, parent: $parent, headers: $headers, body: $body);

        $this->assertSame($status, $response->getStatusCode());
        $root = self::root(self::spans($this->waitFor($parent)), $parent);
        $this->assertIsString($root['spanId'] ?? null);
        $this->assertSame(
            [\sprintf('traceparent;desc="00-%s-%s-01"', $parent->traceId->toString(), $root['spanId'])],
            $response->getHeader('Server-Timing'),
            'one field, the sent trace id and the stored root',
        );
    }

    #[Test]
    #[DataProvider('servers')]
    public function anUnsampledRequestCarriesTheUnsampledFlag(string $server): void
    {
        $parent = self::createSpanContext(sampled: false);

        $response = $this->request($server, 'GET', '/', parent: $parent);

        $this->assertSame(200, $response->getStatusCode());
        $lines = $response->getHeader('Server-Timing');
        $this->assertCount(1, $lines);
        $this->assertMatchesRegularExpression(\sprintf('/^traceparent;desc="00-%s-[0-9a-f]{16}-00"$/', $parent->traceId->toString()), $lines[0]);
        $this->assertNotSame($parent->spanId->toString(), $this->getContext($response)->spanId->toString(), "the root's own id, not the parent's");
    }

    #[Test]
    #[DataProvider('servers')]
    public function noFieldWithoutTheResponsePropagator(string $server): void
    {
        $parent = self::createSpanContext();

        $response = $this->request($server, 'GET', '/', ['no-propagator'], $parent);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([], $response->getHeader('Server-Timing'));
        // The package booted: the request is exported.
        self::root(self::spans($this->waitFor($parent)), $parent);
    }

    #[Test]
    #[DataProvider('servers')]
    public function theHeadCarriesBothMetasOnce(string $server): void
    {
        $parent = self::createSpanContext();

        $response = $this->request($server, 'GET', '/', ['meta'], $parent);

        $this->assertSame(200, $response->getStatusCode());
        $body = (string) $response->getBody();
        $this->assertSame($parent->traceId->toString(), $this->getContext($response)->traceId->toString());
        $traceparent = \sprintf('<meta name="traceparent" content="%s">', self::getTraceparent($response));
        $transactionName = '<meta name="transaction-name" content="frontpage">';
        $this->assertSame(1, \substr_count($body, '<meta name="traceparent"'), 'one traceparent meta');
        $this->assertSame(1, \substr_count($body, '<meta name="transaction-name"'), 'one transaction-name meta');
        $this->assertSame(1, \substr_count($body, $traceparent . "\n" . $transactionName . "\n"), "the header's value, then the name");
        $metas = \strpos($body, $traceparent);
        $head = \strpos($body, '<head>');
        $headEnd = \strpos($body, '</head>');
        $script = \strpos($body, '<script');
        $this->assertNotFalse($metas);
        $this->assertNotFalse($head, 'the page has a head');
        $this->assertNotFalse($headEnd, 'the page has a head');
        $this->assertNotFalse($script, 'the page has scripts');
        $this->assertGreaterThan($head, $metas, 'in the head');
        $this->assertLessThan($headEnd, $metas, 'in the head');
        $this->assertLessThan($script, $metas, 'before the head scripts');
    }

    /** The context of the response's traceparent field. */
    private function getContext(ResponseInterface $response): SpanContext
    {
        $context = SpanContext::fromTraceparent((string) self::getTraceparent($response));
        $this->assertInstanceOf(SpanContext::class, $context, 'the response carries a traceparent field');

        return $context;
    }

    /** The kind of a client span in OTLP/JSON. */
    private const int CLIENT = 3;

    /**
     * The site's calls among the stored requests.
     *
     * @param list<StoredRequest> $requests
     * @return list<StoredRequest>
     */
    private function calls(array $requests): array
    {
        return self::filter($requests, null, 'site');
    }

    /**
     * The one call the site made for the request sent with $parent, found by the token in its query when it carries no
     * traceparent.
     *
     * @return StoredRequest
     */
    private function getCallWithoutHeader(SpanContext $parent): array
    {
        $calls = \array_values(\array_filter(
            $this->calls($this->getRequestsWithoutTraceId()),
            static fn (array $call): bool => ($call['query']['token'] ?? null) === $parent->traceId->toString(),
        ));
        $this->assertCount(1, $calls, 'the call, stored without a trace id');

        return $calls[0];
    }

    /**
     * The client spans among $spans whose url.full starts with $url.
     *
     * @param list<array<string, mixed>> $spans
     * @return list<array<string, mixed>>
     */
    private function clientSpans(array $spans, string $url): array
    {
        return \array_values(\array_filter($spans, static fn (array $span): bool => ($span['kind'] ?? null) === self::CLIENT && \str_starts_with((string) (self::attributes($span)['url.full'] ?? ''), $url)));
    }

    /** @return string the span id of the call's traceparent, after checking its trace id and its flags */
    private function getHeaderSpanId(array $call, SpanContext $parent, string $flags = '01'): string
    {
        $traceparent = $call['headers']['traceparent'] ?? null;
        $this->assertIsString($traceparent, 'the call carries a traceparent');
        $this->assertMatchesRegularExpression(\sprintf('/^00-%s-[0-9a-f]{16}-%s$/', $parent->traceId->toString(), $flags), $traceparent);

        return \substr($traceparent, 36, 16);
    }

    /** The standard link: the receiver's side would be a child of the client span the call's header names. */
    #[Test]
    #[DataProvider('servers')]
    public function anOutgoingCallCarriesItsClientSpan(string $server): void
    {
        $parent = self::createSpanContext();

        $response = $this->request($server, 'GET', '/', ['http-anything'], $parent);

        $this->assertSame(200, $response->getStatusCode());
        $requests = $this->waitFor($parent);
        $calls = $this->calls($requests);
        $this->assertCount(1, $calls, 'the call, filed under the trace id of its header');
        $this->assertSame('GET', $calls[0]['method'] ?? null);
        $this->assertArrayNotHasKey('tracestate', $calls[0]['headers'], 'no tracestate for a trace without one');
        $spans = self::spans($requests);
        $client = $this->clientSpans($spans, 'http://receiver:4318/anything');
        $this->assertCount(1, $client);
        $this->assertSame($this->getHeaderSpanId($calls[0], $parent), $client[0]['spanId'] ?? null);
        $this->assertSame(self::root($spans, $parent)['traceId'] ?? null, $client[0]['traceId'] ?? null);
    }

    /** No span on either side for a parent-based callee; the header goes all the same, with 00. */
    #[Test]
    #[DataProvider('servers')]
    public function anUnsampledRequestsCallCarriesTheUnsampledFlag(string $server): void
    {
        $parent = self::createSpanContext(sampled: false);

        $this->assertSame(200, $this->request($server, 'GET', '/', ['http-anything'], $parent)->getStatusCode());

        // The call is blocking: stored before the response ended.
        $calls = $this->calls($this->receiver->getRequests($parent->traceId->toString()));
        $this->assertCount(1, $calls);
        $this->assertNotSame($parent->spanId->toString(), $this->getHeaderSpanId($calls[0], $parent, '00'), "the call's own id, not the parent's");
    }

    #[Test]
    #[DataProvider('servers')]
    public function aCallOutsideTheTargetsCarriesNoHeader(string $server): void
    {
        $parent = self::createSpanContext();

        $this->assertSame(200, $this->request($server, 'GET', '/', ['http-anything', 'targets-other'], $parent)->getStatusCode());

        $call = $this->getCallWithoutHeader($parent);
        $this->assertArrayNotHasKey('traceparent', $call['headers']);
        $this->assertArrayNotHasKey('tracestate', $call['headers']);
        // The request itself is still continued and exported.
        self::root(self::spans($this->waitFor($parent)), $parent);
    }

    #[Test]
    #[DataProvider('servers')]
    public function aCallToATargetCarriesTheHeader(string $server): void
    {
        $parent = self::createSpanContext();

        $this->assertSame(200, $this->request($server, 'GET', '/', ['http-anything', 'targets-receiver'], $parent)->getStatusCode());

        $requests = $this->waitFor($parent);
        $calls = $this->calls($requests);
        $this->assertCount(1, $calls);
        $this->assertSame($this->clientSpans(self::spans($requests), 'http://receiver:4318/anything')[0]['spanId'] ?? null, $this->getHeaderSpanId($calls[0], $parent));
    }

    /** OTEL_PROPAGATORS=none: nothing read, nothing written; the response header keeps its own variable. */
    #[Test]
    #[DataProvider('servers')]
    public function withoutTraceContextNothingIsReadNorWritten(string $server): void
    {
        // Unsampled, so a sampler that followed the header would leave the trace unsampled.
        $parent = self::createSpanContext(sampled: false);

        $response = $this->request($server, 'GET', '/', ['http-anything', 'no-tracecontext'], $parent);

        $this->assertSame(200, $response->getStatusCode());
        $call = $this->getCallWithoutHeader($parent);
        $this->assertArrayNotHasKey('traceparent', $call['headers']);
        $context = SpanContext::fromTraceparent((string) self::getTraceparent($response));
        $this->assertInstanceOf(SpanContext::class, $context, 'the Server-Timing field is still sent');
        $this->assertNotSame($parent->traceId->toString(), $context->traceId->toString(), 'a trace of its own');
        $this->assertTrue($context->sampled, 'the default sampler, parent-based, falls back to its own rule');
    }

    /** W3C §3.5: a participant forwards the tracestate it received, unchanged. */
    #[Test]
    #[DataProvider('servers')]
    public function theTraceStateSentToTheSiteGoesOnItsCall(string $server): void
    {
        $parent = self::createSpanContext();

        $this->request($server, 'GET', '/', ['http-anything'], $parent, ['tracestate' => 'vendor=opaque-value,other=2']);

        $calls = $this->calls($this->receiver->getRequests($parent->traceId->toString()));
        $this->assertCount(1, $calls);
        $this->assertSame('vendor=opaque-value,other=2', $calls[0]['headers']['tracestate'] ?? null);
        $this->getHeaderSpanId($calls[0], $parent);
    }

    /** A malformed tracestate is dropped alone: the traceparent is continued, the call carries no tracestate. */
    #[Test]
    #[DataProvider('servers')]
    public function aMalformedTraceStateIsNotForwarded(string $server): void
    {
        $parent = self::createSpanContext();

        $this->request($server, 'GET', '/', ['http-anything'], $parent, ['tracestate' => 'vendor=value,Bad Key=1']);

        $calls = $this->calls($this->receiver->getRequests($parent->traceId->toString()));
        $this->assertCount(1, $calls);
        $this->assertArrayNotHasKey('tracestate', $calls[0]['headers']);
        $this->getHeaderSpanId($calls[0], $parent);
    }

    /**
     * A tracestate of about 16 KB over two header lines, each within the web server's 8 KB. nginx joins them into one
     * value; the site cuts it to 512 characters, so its call to itself is not refused by the same nginx and the inner
     * request runs. Apache refuses the joined header itself: PHP never runs and nothing is exported.
     */
    #[Test]
    #[DataProvider('servers')]
    public function aLargeTraceStateIsCutBeforeItGoesOnTheCalls(string $server): void
    {
        $parent = self::createSpanContext();
        // 16 members of 501 characters on each line, 8,031 bytes a line; every member is over 128 characters.
        $line = static fn (int $from): string => \implode(',', \array_map(
            static fn (int $i): string => \sprintf('k%02d%s=%s', $i, \str_repeat('a', 247), \str_repeat('v', 250)),
            \range($from, $from + 15),
        ));

        $response = $this->request($server, 'GET', '/', ['http-self', 'http-anything'], $parent, ['tracestate' => $line(0), 'Tracestate' => $line(16)]);

        if ($server === 'apache') {
            $this->assertSame(400, $response->getStatusCode(), 'Apache refuses the joined tracestate');
            $this->assertSame([], $this->receiver->getRequests($parent->traceId->toString()), 'PHP never ran');

            return;
        }
        $this->assertSame(200, $response->getStatusCode());
        $requests = $this->waitFor($parent, static fn (array $requests): bool => \count(\array_filter(self::filter($requests, 'traces'), static fn (array $request): bool => $request['answered_at'] !== null)) === 2);
        $spans = self::spans($requests);
        [$self] = $this->clientSpans($spans, 'http://nginx/');
        $this->assertSame(200, self::attributes($self)['http.response.status_code'] ?? null, 'the call to itself is not refused');
        self::root($spans, new SpanContext($parent->traceId, SpanId::fromString((string) $self['spanId']), true));
        $calls = $this->calls($requests);
        $this->assertCount(1, $calls);
        $traceState = (string) ($calls[0]['headers']['tracestate'] ?? '');
        $this->assertLessThanOrEqual(512, \strlen($traceState));
        $this->assertSame(\explode(',', $line(0))[0], $traceState, 'the members removed from the end, the first one left');
    }

    /**
     * WordPress calling itself through its web server joins the trace of the request that made the call: the receiver
     * holds two traces requests for the one trace id, and the inner request's root is the child of the outer client span.
     */
    #[Test]
    #[DataProvider('servers')]
    public function aRequestToItselfIsTheChildOfItsClientSpan(string $server): void
    {
        $parent = self::createSpanContext();

        $this->assertSame(200, $this->request($server, 'GET', '/', ['http-self'], $parent)->getStatusCode());

        $requests = $this->waitFor($parent, static fn (array $requests): bool => \count(\array_filter(self::filter($requests, 'traces'), static fn (array $request): bool => $request['answered_at'] !== null)) === 2);
        $spans = self::spans($requests);
        $outer = self::root($spans, $parent);
        [$client] = $this->clientSpans($spans, \sprintf('http://%s/', $server === 'nginx' ? 'nginx' : 'localhost'));
        $inner = self::root($spans, new SpanContext($parent->traceId, SpanId::fromString((string) $client['spanId']), true));
        $this->assertSame(self::span(self::children($spans, $outer), 'wp.loaded')['spanId'] ?? null, $client['parentSpanId'] ?? null, 'the call in the outer phase it ran in');
        $this->assertSame('GET frontpage', $inner['name'] ?? null);
        $this->assertSame('localhost', self::attributes($inner)['server.address'] ?? null);
        $this->assertSame([$parent->traceId->toString()], \array_values(\array_unique(\array_column($spans, 'traceId'))));
    }

    /**
     * spawn_cron()'s call, a non-blocking POST to wp-cron.php: the run is a child of the page that spawned it, sampled like
     * it, and may end after it.
     */
    #[Test]
    #[DataProvider('servers')]
    public function aCronSpawnIsTheChildOfThePage(string $server): void
    {
        $parent = self::createSpanContext();

        $this->assertSame(200, $this->request($server, 'GET', '/', ['http-cron'], $parent)->getStatusCode());

        $requests = $this->waitFor($parent, static fn (array $requests): bool => \count(\array_filter(self::filter($requests, 'traces'), static fn (array $request): bool => $request['answered_at'] !== null)) === 2);
        $spans = self::spans($requests);
        [$client] = $this->clientSpans($spans, \sprintf('http://%s/wp-cron.php?doing_wp_cron=', $server === 'nginx' ? 'nginx' : 'localhost'));
        $this->assertSame('POST ' . ($server === 'nginx' ? 'nginx' : 'localhost'), $client['name'] ?? null);
        $cron = self::root($spans, new SpanContext($parent->traceId, SpanId::fromString((string) $client['spanId']), true));
        $this->assertSame('cron', self::attributes($cron)['wp.context'] ?? null);
    }
}
