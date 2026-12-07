<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Integration;

use Mantle\Testing\Concerns\Reset_Server;
use Mantle\Testing\Test_Response;
use Mantle\Testkit\TestCase;
use n5s\WpObservability\Clock\SystemClock;
use n5s\WpObservability\Collector\CoreCollector;
use n5s\WpObservability\Collector\RestCollector;
use n5s\WpObservability\Collector\TemplateRequestCollector;
use n5s\WpObservability\Hook\WpHookKitHooks;
use n5s\WpObservability\Phase\Marks;
use n5s\WpObservability\Request\RequestContext;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\ServerTiming\ServerTimingEmitter;
use n5s\WpObservability\ServerTiming\ServerTimingProcessor;
use n5s\WpObservability\Tests\Support\RecordingHookRegistry;
use n5s\WpObservability\Tests\Support\RecordingProcessor;
use n5s\WpObservability\Tests\Support\TestBoundary;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\Test;

/** Served REST requests through Mantle's in-process simulation, and REST dispatches inside a template request. */
final class RestRequestTest extends TestCase
{
    // A Mantle request leaves its REQUEST_URI and query in $_SERVER: reset before each test and after the class, so a
    // later boot never reads the last request (a /wp-json/ path makes it a REST request).
    use Reset_Server;

    private Tracer $tracer;

    private RecordingProcessor $processor;

    private Marks $marks;

    private RestCollector $rest;

    private TemplateRequestCollector $template;

    /** @var list<string> headers the emitter sent */
    private array $sent = [];

    /** What the phase collector reads as REST_REQUEST, which rest_api_loaded() defines and Mantle never does. */
    private bool $restRequest = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->set_permalink_structure('/%postname%/');
        // rest_get_server() creates the server once per process and fires rest_api_init then only: a fresh
        // server per test makes the REST takeover on rest_api_init observable whatever the test order.
        unset($GLOBALS['wp_rest_server']);

        $this->processor = new RecordingProcessor();
        $this->marks = new Marks();
        $clock = new SystemClock();
        $serverTiming = new ServerTimingProcessor();
        $this->tracer = new Tracer($clock, TraceId::generate(), true);
        $this->tracer->addSpanProcessor($this->processor);
        $this->tracer->addSpanProcessor($serverTiming);
        $this->tracer->startSpan('GET', SpanKind::Server, null, Attributes::create([
            'http.request.method' => 'GET',
            RequestContext::ATTRIBUTE => RequestContext::Front->value,
        ]));
        $hooks = new WpHookKitHooks(new Rescue(rethrow: true));
        $core = new CoreCollector($this->marks, $hooks, $clock, new RecordingHookRegistry());
        $this->template = new TemplateRequestCollector($hooks);
        $this->rest = new RestCollector($this->marks, $hooks);
        TestBoundary::collector(
            [...$core->boundaries(), ...$this->template->boundaries(), ...$this->rest->boundaries()],
            $this->marks,
            $clock,
            $hooks,
            fn (string $name): bool => $name === 'REST_REQUEST' ? $this->restRequest : \defined($name),
        )->register($this->tracer);
        // Bootstrap's order: the REST un-guess before the template naming, the core collector, then the emitter.
        $this->rest->register($this->tracer);
        $this->template->register($this->tracer);
        $core->register($this->tracer);
        (new ServerTimingEmitter($serverTiming, $hooks, static fn (): bool => true, function (string $header): void {
            $this->sent[] = $header;
        }))->register($this->tracer);
        \do_action(TestBoundary::HOOK); // the end of wp_loaded: the neutral stretch opens
    }

    /** A served REST request: rest_api_loaded() defines REST_REQUEST before it builds the server. */
    private function rest(string $uri): Test_Response
    {
        $this->restRequest = true;

        return $this->get($uri);
    }

    /** @return array{int, int} */
    private function window(string $name): array
    {
        $span = $this->processor->get($name);
        $this->assertInstanceOf(SpanData::class, $span, $name . ' was emitted');
        $this->assertTrue($span->parentSpanId?->equals($this->tracer->getRootSpan()->getSpanId()) ?? false, $name . ' is a root child');

        return [$span->startEpochNanos, $span->endEpochNanos];
    }

    /** What ShutdownHandler::handleShutdown() does at the end of the request. */
    private function finish(): void
    {
        $this->template->nameTransaction();
        $this->rest->nameTransaction();
    }

    /** @return list<SpanData> */
    private function dispatches(): array
    {
        return \array_values(\array_filter($this->processor->spans, static fn (SpanData $span): bool => $span->name === 'wp.rest.dispatch'));
    }

    #[Test]
    public function aServedRequestIsNamedAfterItsMatchedRoute(): void
    {
        $post = self::factory()->post->create();

        $this->rest('/wp-json/wp/v2/posts/' . $post)->assertOk();
        $this->finish();

        $root = $this->tracer->getRootSpan();
        $this->assertSame('rest', $root->getAttributes()->get(RequestContext::ATTRIBUTE));
        $this->assertSame('GET /wp/v2/posts/{id}', $root->getName());
        $this->assertSame('/wp/v2/posts/{id}', $root->getAttributes()->get('http.route'));
        $this->assertNull($root->getAttributes()->get('wp.template.type'), 'the template namer left this request alone');
    }

    #[Test]
    public function anEnvelopedResponseKeepsItsMatchedRoute(): void
    {
        $post = self::factory()->post->create();

        // serve_request() wraps the response after rest_post_dispatch in a new one that matched no route.
        $this->rest('/wp-json/wp/v2/posts/' . $post . '?_envelope')->assertOk();
        $this->finish();

        $root = $this->tracer->getRootSpan();
        $this->assertSame('GET /wp/v2/posts/{id}', $root->getName());
        $this->assertSame('/wp/v2/posts/{id}', $root->getAttributes()->get('http.route'));
    }

    #[Test]
    public function aServedRequestHasADispatchSpanAndTheRestPhases(): void
    {
        $post = self::factory()->post->create();

        $this->rest('/wp-json/wp/v2/posts/' . $post)->assertOk();

        $dispatches = $this->dispatches();
        $this->assertCount(1, $dispatches);
        $this->assertSame('/wp/v2/posts/{id}', $dispatches[0]->attributes->get('http.route'));
        $this->assertSame('GET', $dispatches[0]->attributes->get('http.request.method'));
        $takeover = $this->marks->get('rest_api_init:start');
        $this->assertSame([$this->window(TestBoundary::STATE)[1], $takeover], $this->window('wp.main'), 'from the end of wp_loaded to the takeover');
        $this->assertSame([$takeover, $this->marks->get('rest_api_init:end')], $this->window('wp.rest.init'));
        $this->assertNull($this->processor->get('wp.rest'), 'no shutdown in-process, the phase is still open');
        $reserved = $this->tracer->getActiveSpanId();
        $this->assertInstanceOf(SpanId::class, $reserved);
        $this->assertTrue($dispatches[0]->parentSpanId?->equals($reserved) ?? false, 'the dispatch started inside wp.rest, still open');

        $this->marks->record('shutdown:start', (new SystemClock())->now()); // what the shutdown action's start mark does

        $this->assertTrue($this->processor->get('wp.rest')?->spanId->equals($reserved) ?? false, 'wp.rest is emitted under the id its dispatch names');
    }

    #[Test]
    public function aRestRouteQueryParameterIsTakenOverToo(): void
    {
        $post = self::factory()->post->create();
        // Plain permalinks: ?rest_route= is the only way in. The root's Front stands for a wrong URL guess.
        $this->set_permalink_structure('');

        $this->rest('/?rest_route=/wp/v2/posts/' . $post)->assertOk();
        $this->finish();

        $this->window('wp.main');
        $this->window('wp.rest.init');
        $this->assertSame('rest', $this->tracer->getRootSpan()->getAttributes()->get(RequestContext::ATTRIBUTE));
        $this->assertSame('GET /wp/v2/posts/{id}', $this->tracer->getRootSpan()->getName());
    }

    #[Test]
    public function wpRestRunsFromTheEndOfRestApiInitToTheShutdown(): void
    {
        $this->rest('/wp-json/wp/v2/types')->assertOk();
        $this->marks->record('shutdown:start', (new SystemClock())->now()); // what the shutdown action's start mark does

        $this->assertSame([$this->marks->get('rest_api_init:end'), $this->marks->get('shutdown:start')], $this->window('wp.rest'));
        $this->assertNull($this->processor->get('wp.template'), 'Mantle fires wp after serving: wp:end found the state moved');
    }

    #[Test]
    public function theHeaderIsSentWhenTheRequestIsServedAndCarriesTheDispatch(): void
    {
        $post = self::factory()->post->create();

        $this->rest('/wp-json/wp/v2/posts/' . $post)->assertOk();

        $this->assertCount(1, $this->sent);
        $this->assertStringContainsString('wp.rest.dispatch;dur=', $this->sent[0], 'a child of the open wp.rest, rendered through the active parent');
        $this->assertStringContainsString('wp.main;dur=', $this->sent[0]);
        $this->assertStringContainsString('wp.rest.init;dur=', $this->sent[0]);
        $this->assertStringNotContainsString('wp.rest;', $this->sent[0], 'still open when the header leaves');
    }

    #[Test]
    public function anUnknownRouteIsNamedRestWithoutARoute(): void
    {
        $this->rest('/wp-json/acme/v1/nothing')->assertNotFound();
        $this->finish();

        $root = $this->tracer->getRootSpan();
        $this->assertSame('GET rest', $root->getName());
        $this->assertNull($root->getAttributes()->get('http.route'));
        $dispatches = $this->dispatches();
        $this->assertCount(1, $dispatches, 'rest_post_dispatch ended it');
        $this->assertNull($dispatches[0]->attributes->get('http.route'));
    }

    #[Test]
    public function anInternalDispatchInATemplateRequestIsASpanOnly(): void
    {
        $this->get('/')->assertOk();
        \rest_do_request(new \WP_REST_Request('GET', '/wp/v2/types'));
        $this->finish();

        $root = $this->tracer->getRootSpan();
        $this->assertSame('front', $root->getAttributes()->get(RequestContext::ATTRIBUTE));
        $this->assertSame('GET frontpage', $root->getName());
        $dispatches = $this->dispatches();
        $this->assertCount(1, $dispatches);
        $this->assertSame('/wp/v2/types', $dispatches[0]->attributes->get('http.route'));
        $this->assertNotNull($this->marks->get('wp:end'));
        $this->assertNull($this->marks->get('rest_api_init:start'), 'a preload outside REST is no takeover');
        $this->assertNull($this->processor->get('wp.rest.init'));
    }

    /**
     * Neither dispatch fires rest_request_after_callbacks or rest_post_dispatch: the unknown route ends when its
     * rest_no_route error is built, the short-circuited one after the last rest_pre_dispatch callback. The dispatch
     * served afterwards is then a child of wp.rest, not of a dangling dispatch.
     */
    #[Test]
    public function dispatchesWithoutAnEndHookEndInsideDispatchAndLeaveTheServedOneUnderWpRest(): void
    {
        $post = self::factory()->post->create();
        \add_filter('rest_pre_dispatch', static fn (mixed $result, \WP_REST_Server $server, \WP_REST_Request $request): mixed => $request->get_route() === '/acme/v1/cached' ? ['cached' => true] : $result, 10, 3);

        $unknown = \rest_do_request(new \WP_REST_Request('GET', '/acme/v1/nothing'));
        $cached = \rest_do_request(new \WP_REST_Request('GET', '/acme/v1/cached'));

        $this->assertSame(404, $unknown->get_status());
        $this->assertSame(['cached' => true], $cached->get_data());
        $this->assertCount(2, $this->dispatches(), 'both ended inside dispatch()');
        $this->assertSame($this->tracer->getRootSpan(), $this->tracer->getCurrentSpan(), 'nothing left on the tracer stack');

        $this->rest('/wp-json/wp/v2/posts/' . $post)->assertOk();

        $served = $this->dispatches()[2] ?? null;
        $this->assertInstanceOf(SpanData::class, $served);
        $this->assertSame('/wp/v2/posts/{id}', $served->attributes->get('http.route'));
        $reserved = $this->tracer->getActiveSpanId();
        $this->assertInstanceOf(SpanId::class, $reserved);
        $this->assertTrue($served->parentSpanId?->equals($reserved) ?? false, 'a child of the open wp.rest');
    }

    /** serve_batch_request_v1() matches the sub-requests first: the unknown one's rest_no_route error ends no batch. */
    #[Test]
    public function anUnknownBatchSubRequestLeavesTheBatchOpenUntilItEnds(): void
    {
        $this->acting_as('administrator');
        $batch = new \WP_REST_Request('POST', '/batch/v1');
        $batch->set_body_params([
            'requests' => [
                ['method' => 'POST', 'path' => '/acme/v1/nothing'],
                ['method' => 'POST', 'path' => '/wp/v2/posts', 'body' => ['title' => 'Kept', 'status' => 'draft']],
            ],
        ]);

        \rest_do_request($batch);

        $dispatches = $this->dispatches();
        $this->assertCount(3, $dispatches);
        [$unknown, $created, $outer] = $dispatches;
        $this->assertSame('/batch/v1', $outer->attributes->get('http.route'), 'the batch ends last');
        foreach ([$unknown, $created] as $sub) {
            $this->assertTrue($sub->parentSpanId?->equals($outer->spanId) ?? false);
        }
    }

    /**
     * serve_batch_request_v1() runs the handler on the original sub-request while its clone, never matched, holds the
     * span: a rest_no_route error the handler builds ends nothing, and its own rest_do_request() nests under it.
     */
    #[Test]
    public function aNoRouteErrorBuiltByABatchedHandlerLeavesItsSubRequestOpen(): void
    {
        \add_action('rest_api_init', static function (): void {
            \register_rest_route('acme/v1', '/proxy', [
                'methods' => 'POST',
                'callback' => static function (): \WP_REST_Response {
                    new \WP_Error('rest_no_route', 'Not proxied');
                    \rest_do_request(new \WP_REST_Request('GET', '/wp/v2/types'));

                    return new \WP_REST_Response(['proxied' => false]);
                },
                'permission_callback' => '__return_true',
                'allow_batch' => ['v1' => true],
            ]);
        });
        $batch = new \WP_REST_Request('POST', '/batch/v1');
        $batch->set_body_params(['requests' => [['method' => 'POST', 'path' => '/acme/v1/proxy']]]);

        \rest_do_request($batch);

        $dispatches = $this->dispatches();
        $this->assertCount(3, $dispatches);
        [$nested, $sub, $outer] = $dispatches;
        $this->assertSame('/wp/v2/types', $nested->attributes->get('http.route'));
        $this->assertTrue($nested->parentSpanId?->equals($sub->spanId) ?? false, 'the nested dispatch is under the sub-request');
        $this->assertTrue($sub->parentSpanId?->equals($outer->spanId) ?? false);
        $this->assertSame('/batch/v1', $outer->attributes->get('http.route'));
    }

    /** The clone of a sub-request short-circuited by rest_pre_dispatch ends there; the batch ends last. */
    #[Test]
    public function aShortCircuitedBatchSubRequestEndsInsideTheBatch(): void
    {
        $this->acting_as('administrator');
        \add_filter('rest_pre_dispatch', static fn (mixed $result, \WP_REST_Server $server, \WP_REST_Request $request): mixed => $request->get_route() === '/acme/v1/cached' ? ['cached' => true] : $result, 10, 3);
        $batch = new \WP_REST_Request('POST', '/batch/v1');
        $batch->set_body_params([
            'requests' => [
                ['method' => 'POST', 'path' => '/acme/v1/cached'],
                ['method' => 'POST', 'path' => '/wp/v2/posts', 'body' => ['title' => 'Kept', 'status' => 'draft']],
            ],
        ]);

        \rest_do_request($batch);

        $dispatches = $this->dispatches();
        $this->assertCount(3, $dispatches);
        [$cached, $created, $outer] = $dispatches;
        $this->assertSame('/batch/v1', $outer->attributes->get('http.route'), 'the batch ends last');
        foreach ([$cached, $created] as $sub) {
            $this->assertTrue($sub->parentSpanId?->equals($outer->spanId) ?? false);
        }
        $this->assertSame($this->tracer->getRootSpan(), $this->tracer->getCurrentSpan());
    }

    #[Test]
    public function batchSubRequestsAreChildrenOfTheBatchDispatch(): void
    {
        // Batch v1 takes no GET sub-request: two posts created as an administrator.
        $this->acting_as('administrator');
        $batch = new \WP_REST_Request('POST', '/batch/v1');
        $batch->set_body_params([
            'requests' => [
                ['method' => 'POST', 'path' => '/wp/v2/posts', 'body' => ['title' => 'First', 'status' => 'draft']],
                ['method' => 'POST', 'path' => '/wp/v2/posts', 'body' => ['title' => 'Second', 'status' => 'draft']],
            ],
        ]);

        $response = \rest_do_request($batch);

        $this->assertSame(207, $response->get_status());
        $dispatches = $this->dispatches();
        $this->assertCount(3, $dispatches, 'every dispatch closed: the batch and its two sub-requests');
        [$first, $second, $outer] = $dispatches;
        $this->assertSame('/batch/v1', $outer->attributes->get('http.route'));
        foreach ([$first, $second] as $sub) {
            $this->assertTrue($sub->parentSpanId?->equals($outer->spanId) ?? false, 'a child of the batch, not of the previous sub-request');
            $this->assertSame('/wp/v2/posts', $sub->attributes->get('http.route'));
            $this->assertSame('POST', $sub->attributes->get('http.request.method'));
        }
        $this->assertSame($this->tracer->getRootSpan(), $this->tracer->getCurrentSpan(), 'nothing left on the tracer stack');
    }

    #[Test]
    public function aRestGuessIsCorrectedWhenWpFiresAndTheTemplateThenNames(): void
    {
        // Simulates the bootstrap having guessed Rest from the URL; `wp` firing proves it was a template request.
        $this->tracer->getRootSpan()->setAttribute(RequestContext::ATTRIBUTE, RequestContext::Rest->value);

        $this->get('/')->assertOk();

        $this->assertSame('front', $this->tracer->getRootSpan()->getAttributes()->get(RequestContext::ATTRIBUTE));
        $this->assertSame('GET frontpage', $this->tracer->getRootSpan()->getName(), 'the un-guess ran before the template naming');
    }
}
