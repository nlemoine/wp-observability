<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Collector;

use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\CoreCollector;
use n5s\WpObservability\Collector\PhaseCollector;
use n5s\WpObservability\Collector\RestCollector;
use n5s\WpObservability\Exception\LogicException;
use n5s\WpObservability\Logs\ChannelLogger;
use n5s\WpObservability\Logs\Logger;
use n5s\WpObservability\Logs\LogRecord;
use n5s\WpObservability\Logs\Severity;
use n5s\WpObservability\Phase\Boundary;
use n5s\WpObservability\Phase\Mark;
use n5s\WpObservability\Phase\Marks;
use n5s\WpObservability\Request\RequestContext;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Tests\Support\RecordingHookRegistry;
use n5s\WpObservability\Tests\Support\RecordingHooks;
use n5s\WpObservability\Tests\Support\RecordingLogRecordProcessor;
use n5s\WpObservability\Tests\Support\RecordingProcessor;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\ExceptionMessageSanitizer;
use n5s\WpObservability\Trace\Span;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\SpanProcessorInterface;
use n5s\WpObservability\Trace\StatusCode;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RestCollectorTest extends TestCase
{
    private const string POSTS_ROUTE = '/wp/v2/posts/(?P<id>[\d]+)';

    private RecordingHooks $hooks;

    private RecordingProcessor $processor;

    private Marks $marks;

    private TestClock $clock;

    private Tracer $tracer;

    private RestCollector $collector;

    private RecordingLogRecordProcessor $logProcessor;

    public static function setUpBeforeClass(): void
    {
        // Without WordPress (composer test:unit) the REST classes are these stubs; under Mantle the real ones.
        require_once \dirname(__DIR__, 2) . '/Support/stubs/wordpress.php';
    }

    protected function setUp(): void
    {
        $this->clock = new TestClock(10_000_000_000);
        $this->hooks = new RecordingHooks();
        $this->processor = new RecordingProcessor();
        $this->marks = new Marks();
        $this->tracer = new Tracer($this->clock, TraceId::generate(), true);
        $this->tracer->addSpanProcessor($this->processor);
        $this->tracer->startSpan('GET', SpanKind::Server, 9_000_000_000, Attributes::create([
            'http.request.method' => 'GET',
            RequestContext::ATTRIBUTE => RequestContext::Front->value,
        ]));
        $this->collector = new RestCollector($this->marks, $this->hooks);
        $this->collector->register($this->tracer);
    }

    private function response(string $matchedRoute): \WP_REST_Response
    {
        $response = new \WP_REST_Response();
        $response->set_matched_route($matchedRoute);

        return $response;
    }

    /** What WP_REST_Server::serve_request() applies: rest_pre_serve_request($served, $result, $request, $server). */
    private function serve(mixed $result, ?\WP_REST_Request $request = null): void
    {
        $this->hooks->fire('rest_pre_serve_request', null, false, $result, $request ?? new \WP_REST_Request('GET', '/wp/v2/posts/12'), null);
    }

    private function context(): mixed
    {
        return $this->tracer->getRootSpan()->getAttributes()->get(RequestContext::ATTRIBUTE);
    }

    /** @return list<string> */
    private function spanNames(): array
    {
        return \array_map(static fn (SpanData $span): string => $span->name, $this->processor->spans);
    }

    #[Test]
    public function itRegistersItsHooksWithoutTouchingWordpress(): void
    {
        $this->assertSame([\PHP_INT_MIN], $this->hooks->priorities('rest_pre_serve_request'));
        $this->assertSame([3], $this->hooks->acceptedArgs('rest_pre_serve_request'));
        $this->assertSame([\PHP_INT_MAX], $this->hooks->priorities('wp'));
        $this->assertSame([0], $this->hooks->acceptedArgs('wp'));
        $this->assertSame([\PHP_INT_MIN], $this->hooks->priorities('rest_pre_dispatch'));
        $this->assertSame([3, 1], $this->hooks->acceptedArgs('rest_pre_dispatch'), 'the start, then the arming of the short-circuit check, which runs last');
        $this->assertSame([\PHP_INT_MAX], $this->hooks->priorities('wp_error_added'));
        $this->assertSame([1], $this->hooks->acceptedArgs('wp_error_added'));
        $this->assertSame([\PHP_INT_MIN], $this->hooks->priorities('rest_request_before_callbacks'));
        $this->assertSame([1], $this->hooks->acceptedArgs('rest_request_before_callbacks'));
        $this->assertSame([\PHP_INT_MIN], $this->hooks->priorities('rest_dispatch_request'));
        $this->assertSame([3], $this->hooks->acceptedArgs('rest_dispatch_request'));
        $this->assertSame([\PHP_INT_MAX], $this->hooks->priorities('rest_request_after_callbacks'));
        $this->assertSame([3], $this->hooks->acceptedArgs('rest_request_after_callbacks'));
        $this->assertSame([\PHP_INT_MAX], $this->hooks->priorities('rest_post_dispatch'));
        $this->assertSame([3], $this->hooks->acceptedArgs('rest_post_dispatch'));
    }

    #[Test]
    public function theTakeoverBoundariesNeedRestRequestAndAFrontOrRestContextAndCloseTheNeutralStretchAsWpMain(): void
    {
        $this->assertSame(
            [
                ['rest_api_init:start', false, [null], 'wp.rest.init', 'REST_REQUEST', ['front', 'rest'], 'wp.main'],
                ['rest_jsonp_enabled:start', true, [null], 'wp.rest', 'REST_REQUEST', ['front', 'rest'], 'wp.main'],
                ['rest_api_init:end', false, ['wp.rest.init'], 'wp.rest', null, [], null],
            ],
            \array_map(
                static fn (Boundary $boundary): array => [$boundary->mark->name, $boundary->mark->filter, $boundary->from, $boundary->to, $boundary->constant, $boundary->contexts, $boundary->name],
                $this->collector->boundaries(),
            ),
        );
        foreach ($this->collector->boundaries() as $boundary) {
            $this->assertTrue($boundary->isClosing);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function takeoverMarks(): iterable
    {
        yield 'rest_api_init' => [Mark::start('rest_api_init')->name];
        yield 'rest_jsonp_enabled' => [Mark::startFilter('rest_jsonp_enabled')->name];
    }

    #[Test]
    #[DataProvider('takeoverMarks')]
    public function anAcceptedTakeoverCorrectsTheContextAndTheWpActionKeepsIt(string $mark): void
    {
        // A custom rest_url_prefix: the URL guessed Front.
        $this->marks->record($mark, 10_000_000_000);
        $this->assertSame('rest', $this->context());

        $this->hooks->fire('wp');

        $this->assertSame('rest', $this->context(), 'the un-guess does not undo a takeover');
    }

    #[Test]
    public function aTakeoverLeavesAConstantDecidedContextAndAnEndedRootAlone(): void
    {
        $this->tracer->getRootSpan()->setAttribute(RequestContext::ATTRIBUTE, RequestContext::Ajax->value);
        $this->marks->record(Mark::start('rest_api_init')->name, 10_000_000_000);
        $this->assertSame('ajax', $this->context());

        $this->tracer->getRootSpan()->end();
        $this->marks->record(Mark::startFilter('rest_jsonp_enabled')->name, 10_000_000_000); // no LogicException from setAttribute()

        $this->assertSame('ajax', $this->processor->spans[0]->attributes->get(RequestContext::ATTRIBUTE));
    }

    #[Test]
    public function servingCorrectsTheContextAndNamesAfterTheMatchedRoute(): void
    {
        $this->serve($this->response(self::POSTS_ROUTE));
        $this->collector->nameTransaction();

        $root = $this->tracer->getRootSpan();
        $this->assertSame('rest', $this->context());
        $this->assertSame('GET /wp/v2/posts/{id}', $root->getName());
        $this->assertSame('/wp/v2/posts/{id}', $root->getAttributes()->get('http.route'));
    }

    #[Test]
    public function anUnmatchedRouteNamesRestAlone(): void
    {
        $this->serve($this->response(''));
        $this->collector->nameTransaction();

        $this->assertSame('GET rest', $this->tracer->getRootSpan()->getName());
        $this->assertNull($this->tracer->getRootSpan()->getAttributes()->get('http.route'));
    }

    #[Test]
    public function anEnvelopedResponseIsNamedAfterTheRouteItsRequestMatched(): void
    {
        // ?_envelope: serve_request() replaces the response after rest_post_dispatch by a new one, which matched no route.
        $request = new \WP_REST_Request('GET', '/wp/v2/posts/12');
        $this->hooks->fire('rest_pre_dispatch', null, null, null, $request);
        $this->hooks->fire('rest_post_dispatch', null, $this->response(self::POSTS_ROUTE), null, $request);

        $this->serve($this->response(''), $request);
        $this->collector->nameTransaction();

        $root = $this->tracer->getRootSpan();
        $this->assertSame('GET /wp/v2/posts/{id}', $root->getName());
        $this->assertSame('/wp/v2/posts/{id}', $root->getAttributes()->get('http.route'));
    }

    #[Test]
    public function theRouteOfAnotherRequestIsNeverTaken(): void
    {
        // An internal dispatch (a preload, an _embed) matched a route; the served request matched none. The internal
        // request stays referenced, so its route is still remembered when the served one is looked up.
        $internal = new \WP_REST_Request('GET', '/wp/v2/types');
        $this->hooks->fire('rest_post_dispatch', null, $this->response('/wp/v2/types'), null, $internal);

        $this->serve($this->response(''), new \WP_REST_Request('GET', '/acme/v1/nothing'));
        $this->collector->nameTransaction();

        $this->assertSame('GET rest', $this->tracer->getRootSpan()->getName());
        $this->assertNull($this->tracer->getRootSpan()->getAttributes()->get('http.route'));
    }

    #[Test]
    public function theServedResponseRouteWinsOverTheRememberedOne(): void
    {
        // A served response that carries its own route is named after it, whatever rest_post_dispatch saw.
        $request = new \WP_REST_Request('GET', '/wp/v2/posts/12');
        $this->hooks->fire('rest_post_dispatch', null, $this->response('/wp/v2/types'), null, $request);

        $this->serve($this->response(self::POSTS_ROUTE), $request);
        $this->collector->nameTransaction();

        $this->assertSame('GET /wp/v2/posts/{id}', $this->tracer->getRootSpan()->getName());
        $this->assertSame('/wp/v2/posts/{id}', $this->tracer->getRootSpan()->getAttributes()->get('http.route'));
    }

    #[Test]
    public function aResultThatIsNoResponseStillCorrectsTheContext(): void
    {
        $this->serve('served by someone else');
        $this->collector->nameTransaction();

        $this->assertSame('rest', $this->context());
        $this->assertSame('GET rest', $this->tracer->getRootSpan()->getName());
    }

    #[Test]
    public function theNamerLeavesAnotherContextAlone(): void
    {
        $this->tracer->getRootSpan()->setAttribute(RequestContext::ATTRIBUTE, RequestContext::Ajax->value);

        $this->collector->nameTransaction();

        $this->assertSame('GET', $this->tracer->getRootSpan()->getName());
    }

    #[Test]
    public function theNamerLeavesAnEndedRootAlone(): void
    {
        $this->serve($this->response(self::POSTS_ROUTE));
        $this->tracer->getRootSpan()->end();

        $this->collector->nameTransaction(); // no LogicException from updateName()

        $this->assertSame('GET', $this->processor->spans[0]->name);
    }

    #[Test]
    public function theNamerCannotRunBeforeRegister(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('RestCollector is not registered.');

        (new RestCollector($this->marks, $this->hooks))->nameTransaction();
    }

    #[Test]
    public function theNamerNamesOnce(): void
    {
        $this->serve($this->response(''));
        $this->collector->nameTransaction();
        $this->tracer->getRootSpan()->updateName('GET checkout');

        $this->collector->nameTransaction();

        $this->assertSame('GET checkout', $this->tracer->getRootSpan()->getName());
    }

    #[Test]
    public function theWpActionCorrectsAUrlGuessedRestContextBackToFront(): void
    {
        $this->tracer->getRootSpan()->setAttribute(RequestContext::ATTRIBUTE, RequestContext::Rest->value);

        $this->hooks->fire('wp');

        $this->assertSame('front', $this->context());
    }

    #[Test]
    public function theWpActionKeepsARestContextThatServingConfirmed(): void
    {
        // Mantle's in-process REST requests do not exit after serving: WP::main() goes on and fires `wp`.
        $this->serve($this->response(''));

        $this->hooks->fire('wp');

        $this->assertSame('rest', $this->context());
    }

    #[Test]
    public function theWpActionLeavesTheOtherContextsAlone(): void
    {
        $this->tracer->getRootSpan()->setAttribute(RequestContext::ATTRIBUTE, RequestContext::Login->value);

        $this->hooks->fire('wp');

        $this->assertSame('login', $this->context());
    }

    #[Test]
    public function theCorrectionsLeaveAnEndedRootAlone(): void
    {
        $this->tracer->getRootSpan()->setAttribute(RequestContext::ATTRIBUTE, RequestContext::Rest->value);
        $this->tracer->getRootSpan()->end();

        // `wp` first: once serving has been recorded, the un-guess returns before its own guard.
        $this->hooks->fire('wp'); // no LogicException from setAttribute()
        $this->serve($this->response(''));

        $this->assertSame('rest', $this->processor->spans[0]->attributes->get(RequestContext::ATTRIBUTE));
    }

    #[Test]
    public function aDispatchIsASpanFromPreDispatchToAfterCallbacks(): void
    {
        $request = new \WP_REST_Request('GET', '/wp/v2/posts/12');

        $this->hooks->fire('rest_pre_dispatch', null, null, null, $request);
        $span = $this->tracer->getCurrentSpan();
        $this->clock->advance(2_000_000);
        $this->hooks->fire('rest_dispatch_request', null, null, $request, self::POSTS_ROUTE, []);
        $this->hooks->fire('rest_request_after_callbacks', null, null, [], $request);
        $this->hooks->fire('rest_post_dispatch', null, null, null, $request);

        $this->assertSame('wp.rest.dispatch', $span->getName());
        $this->assertTrue($span->getParentSpanId()?->equals($this->tracer->getRootSpan()->getSpanId()) ?? false);
        $this->assertSame(['wp.rest.dispatch'], $this->spanNames(), 'ended once, by the first of the two end hooks');
        $dispatch = $this->processor->spans[0];
        $this->assertSame(10_000_000_000, $dispatch->startEpochNanos);
        $this->assertSame(10_002_000_000, $dispatch->endEpochNanos);
        $this->assertSame('GET', $dispatch->attributes->get('http.request.method'));
        $this->assertSame('/wp/v2/posts/{id}', $dispatch->attributes->get('http.route'));
    }

    #[Test]
    public function anUnmatchedDispatchEndsOnPostDispatchWithoutARoute(): void
    {
        $request = new \WP_REST_Request('GET', '/acme/v1/nothing');

        $this->hooks->fire('rest_pre_dispatch', null, null, null, $request);
        $this->hooks->fire('rest_post_dispatch', null, null, null, $request);

        $this->assertSame(['wp.rest.dispatch'], $this->spanNames());
        $this->assertNull($this->processor->spans[0]->attributes->get('http.route'));
    }

    #[Test]
    public function anUnknownRestMethodIsBounded(): void
    {
        $request = new \WP_REST_Request('PURGE', '/wp/v2/posts');

        $this->hooks->fire('rest_pre_dispatch', null, null, null, $request);
        $this->hooks->fire('rest_post_dispatch', null, null, null, $request);

        $this->assertSame('_OTHER', $this->processor->spans[0]->attributes->get('http.request.method'));
    }

    #[Test]
    public function aDispatchFromAHandlerIsAChildThatEndsOnItsOwn(): void
    {
        // A handler calling rest_do_request(): the inner dispatch starts and ends while the outer one is open.
        $outer = new \WP_REST_Request('POST', '/acme/v1/import');
        $inner = new \WP_REST_Request('GET', '/wp/v2/posts');

        $this->hooks->fire('rest_pre_dispatch', null, null, null, $outer);
        $outerSpan = $this->tracer->getCurrentSpan();
        $this->hooks->fire('rest_pre_dispatch', null, null, null, $inner);
        $innerSpan = $this->tracer->getCurrentSpan();
        $this->hooks->fire('rest_request_after_callbacks', null, null, [], $inner);

        $this->assertTrue($innerSpan->getParentSpanId()?->equals($outerSpan->getSpanId()) ?? false);
        $this->assertSame(['wp.rest.dispatch'], $this->spanNames(), 'only the inner one ended');
        $this->assertSame($outerSpan, $this->tracer->getCurrentSpan(), 'the outer dispatch is still open');

        $this->hooks->fire('rest_request_after_callbacks', null, null, [], $outer);

        $this->assertCount(2, $this->processor->spans);
    }

    #[Test]
    public function aBatchSubRequestIsMatchedThroughItsClone(): void
    {
        // serve_batch_request_v1() gives rest_pre_dispatch a clone of each sub-request and the later hooks the original.
        $batch = new \WP_REST_Request('POST', '/batch/v1');
        $request = new \WP_REST_Request('POST', '/wp/v2/posts');
        $this->hooks->fire('rest_pre_dispatch', null, null, null, $batch);
        $batchSpan = $this->tracer->getCurrentSpan();

        $this->hooks->fire('rest_pre_dispatch', null, null, null, clone $request);
        $span = $this->tracer->getCurrentSpan();
        $this->hooks->fire('rest_dispatch_request', null, null, $request, '/wp/v2/posts', []);
        $this->hooks->fire('rest_request_after_callbacks', null, null, [], $request);
        $this->hooks->fire('rest_post_dispatch', null, null, null, $request);

        $this->assertNotSame($batchSpan, $span);
        $this->assertSame(['wp.rest.dispatch'], $this->spanNames(), 'the sub-request ended once, the batch is still open');
        $this->assertTrue($this->processor->spans[0]->parentSpanId?->equals($batchSpan->getSpanId()) ?? false);
        $this->assertSame('/wp/v2/posts', $this->processor->spans[0]->attributes->get('http.route'));
        $this->assertSame($batchSpan, $this->tracer->getCurrentSpan());
    }

    #[Test]
    public function aCloneIsMatchedToTheMostRecentOpenDispatch(): void
    {
        $outer = new \WP_REST_Request('GET', '/wp/v2/posts');
        $request = new \WP_REST_Request('GET', '/wp/v2/posts');
        $this->hooks->fire('rest_pre_dispatch', null, null, null, $outer);
        $outerSpan = $this->tracer->getCurrentSpan();
        $this->hooks->fire('rest_pre_dispatch', null, null, null, clone $request);

        $this->hooks->fire('rest_request_after_callbacks', null, null, [], $request);

        $this->assertTrue($this->processor->spans[0]->parentSpanId?->equals($outerSpan->getSpanId()) ?? false, 'the inner span ended');
        $this->assertSame($outerSpan, $this->tracer->getCurrentSpan());
    }

    #[Test]
    public function aSecondEndHookNeverEndsAnotherDispatchOnTheSameRoute(): void
    {
        $outer = new \WP_REST_Request('POST', '/acme/v1/items');
        $inner = new \WP_REST_Request('POST', '/acme/v1/items');
        $this->hooks->fire('rest_pre_dispatch', null, null, null, $outer);
        $outerSpan = $this->tracer->getCurrentSpan();
        $this->hooks->fire('rest_pre_dispatch', null, null, null, $inner);

        $this->hooks->fire('rest_request_after_callbacks', null, null, [], $inner);
        $this->hooks->fire('rest_post_dispatch', null, null, null, $inner);

        $this->assertSame(['wp.rest.dispatch'], $this->spanNames(), 'only the inner dispatch ended');
        $this->assertTrue($outerSpan->isRecording());
        $this->assertSame($outerSpan, $this->tracer->getCurrentSpan());
    }

    #[Test]
    public function aRequestNeverDispatchedTakesNoRoute(): void
    {
        $request = new \WP_REST_Request('GET', '/wp/v2/posts/12');
        $this->hooks->fire('rest_pre_dispatch', null, null, null, $request);

        // Neither is a clone of the dispatched request: another route, another method.
        $this->hooks->fire('rest_dispatch_request', null, null, new \WP_REST_Request('GET', '/wp/v2/types'), '/wp/v2/types', []);
        $this->hooks->fire('rest_dispatch_request', null, null, new \WP_REST_Request('POST', '/wp/v2/posts/12'), self::POSTS_ROUTE, []);
        $this->hooks->fire('rest_request_after_callbacks', null, null, [], $request);

        $this->assertSame(['wp.rest.dispatch'], $this->spanNames());
        $this->assertNull($this->processor->spans[0]->attributes->get('http.route'));
    }

    #[Test]
    public function aRequestDispatchedTwiceGetsTwoSpans(): void
    {
        $request = new \WP_REST_Request('GET', '/wp/v2/posts');

        $this->hooks->fire('rest_pre_dispatch', null, null, null, $request);
        $this->hooks->fire('rest_request_after_callbacks', null, null, [], $request);
        $this->hooks->fire('rest_pre_dispatch', null, null, null, $request);
        $this->hooks->fire('rest_request_after_callbacks', null, null, [], $request);

        $this->assertSame(['wp.rest.dispatch', 'wp.rest.dispatch'], $this->spanNames());
    }

    #[Test]
    public function aDispatchEndedWithTheTracerTakesNoRoute(): void
    {
        $request = new \WP_REST_Request('GET', '/wp/v2/posts/12');
        $this->hooks->fire('rest_pre_dispatch', null, null, null, $request);
        $this->tracer->end(10_100_000_000);

        $this->hooks->fire('rest_dispatch_request', null, null, $request, self::POSTS_ROUTE, []); // no LogicException from setAttribute()

        $this->assertNull($this->processor->spans[0]->attributes->get('http.route'));
    }

    #[Test]
    public function aFailingProcessorAtShutdownStillEndsEveryDispatch(): void
    {
        $this->tracer->addSpanProcessor(new class implements SpanProcessorInterface {
            public function onEnd(SpanData $span): void
            {
                $method = $span->attributes->get('http.request.method');

                throw new \RuntimeException('The collector is down: ' . (\is_string($method) ? $method : '?'));
            }

            public function forceFlush(): void
            {
            }
        });
        $this->hooks->fire('rest_pre_dispatch', null, null, null, new \WP_REST_Request('POST', '/acme/v1/import'));
        $request = new \WP_REST_Request('GET', '/wp/v2/posts');
        $this->hooks->fire('rest_pre_dispatch', null, null, null, $request);

        try {
            $this->marks->record(Mark::start('shutdown')->name, 10_500_000_000);
            $this->fail('the first failure is rethrown after the loop');
        } catch (\RuntimeException $exception) {
            $this->assertSame('The collector is down: GET', $exception->getMessage(), 'the first failure: the inner GET span ends first');
        }

        $this->assertSame(['wp.rest.dispatch', 'wp.rest.dispatch'], $this->spanNames(), 'innermost first, both ended');
        $this->assertSame('GET', $this->processor->spans[0]->attributes->get('http.request.method'));
        $this->hooks->fire('rest_pre_dispatch', null, null, null, $request);
        $this->assertSame('wp.rest.dispatch', $this->tracer->getCurrentSpan()->getName(), 'the storage was reset: the request starts a new span');
    }

    #[Test]
    public function aDispatchStillOpenAtShutdownEndsAtTheMark(): void
    {
        $this->hooks->fire('rest_pre_dispatch', null, null, null, new \WP_REST_Request('GET', '/acme/v1/nothing'));

        $this->marks->record(Mark::start('shutdown')->name, 10_500_000_000);

        $this->assertSame(['wp.rest.dispatch'], $this->spanNames());
        $this->assertSame(10_500_000_000, $this->processor->spans[0]->endEpochNanos);
    }

    /**
     * A dispatch whose handler throws, caught by the plugin that called rest_do_request() on init, fires no end hook:
     * it keeps the phase it started in as parent and ends at the shutdown, long after that phase, which never extends.
     */
    #[Test]
    public function aDispatchLeftOpenOutlivesThePhaseItStartedIn(): void
    {
        $core = new CoreCollector($this->marks, $this->hooks, $this->clock, new RecordingHookRegistry());
        $reads = 0;
        (new PhaseCollector($core->boundaries(), [], $this->marks, $this->clock, $this->hooks, 'wp.theme', static function () use (&$reads): ?float {
            return $reads++ === 0 ? null : 1.0;
        }))->register($this->tracer);
        $core->register($this->tracer);
        $this->clock->advance(1_000_000);
        $this->hooks->fire('after_setup_theme'); // wp.init opens and reserves its id

        $this->hooks->fire('rest_pre_dispatch', null, null, null, new \WP_REST_Request('GET', '/acme/v1/throws'));
        $this->clock->advance(1_000_000);
        $this->hooks->fire('init');
        $this->clock->advance(1_000_000);
        $this->hooks->fire('shutdown', \PHP_INT_MIN);

        $init = $this->processor->get('wp.init');
        $dispatch = $this->processor->get('wp.rest.dispatch');
        $this->assertInstanceOf(SpanData::class, $init);
        $this->assertInstanceOf(SpanData::class, $dispatch);
        $this->assertTrue($dispatch->parentSpanId?->equals($init->spanId) ?? false);
        $this->assertSame([10_001_000_000, 10_002_000_000], [$init->startEpochNanos, $init->endEpochNanos], 'ends at its boundary');
        $this->assertSame(10_003_000_000, $dispatch->endEpochNanos, 'ends at the shutdown');
        $this->assertSame('wp.shutdown', $this->tracer->getCurrentSpan()->getName());
        $this->assertTrue($this->tracer->getCurrentSpan()->getParentSpanId()?->equals($this->tracer->getRootSpan()->getSpanId()) ?? false);
    }

    /** WP_REST_Server::dispatch() returns the result of a non-empty rest_pre_dispatch without any other hook. */
    #[Test]
    public function aShortCircuitedDispatchEndsAfterTheLastPreDispatchCallback(): void
    {
        $request = new \WP_REST_Request('GET', '/acme/v1/cached');
        $this->hooks->addFilterSideEffect('rest_pre_dispatch', function (): void {
            $this->clock->advance(2_000_000); // a cache plugin building its response
        }, 10, 1);

        $this->hooks->fire('rest_pre_dispatch', null, ['cached' => true], null, $request);
        $this->clock->advance(1_000_000);
        $this->hooks->fire('rest_post_dispatch', null, null, null, $request); // serve_request() applies it, once ended

        $this->assertSame(['wp.rest.dispatch'], $this->spanNames());
        $this->assertSame([\PHP_INT_MIN, 10, \PHP_INT_MAX], $this->hooks->priorities('rest_pre_dispatch'));
        // The start at PHP_INT_MIN, the cache plugin, the end; the arming left once it had armed.
        $this->assertSame([3, 1, 3], $this->hooks->acceptedArgs('rest_pre_dispatch'), 'the end, last, takes the request');
        $this->assertSame(2_000_000, $this->processor->spans[0]->endEpochNanos - $this->processor->spans[0]->startEpochNanos);
        $this->assertSame($this->tracer->getRootSpan(), $this->tracer->getCurrentSpan());
    }

    /** @return iterable<string, array{mixed}> */
    public static function emptyPreDispatchResults(): iterable
    {
        yield 'null' => [null];
        yield 'false' => [false];
        yield 'an empty array' => [[]];
        yield 'an empty string' => [''];
        yield 'zero' => [0];
    }

    #[Test]
    #[DataProvider('emptyPreDispatchResults')]
    public function anEmptyPreDispatchResultLeavesTheDispatchOpen(mixed $result): void
    {
        $this->hooks->fire('rest_pre_dispatch', null, $result, null, new \WP_REST_Request('GET', '/wp/v2/posts'));

        $this->assertSame([], $this->processor->spans, 'dispatch() goes on: empty() is its test');
        $this->assertSame('wp.rest.dispatch', $this->tracer->getCurrentSpan()->getName());
    }

    /** match_request_to_handler() builds a rest_no_route WP_Error, then dispatch() returns it without any other hook. */
    #[Test]
    public function anUnknownRouteDispatchEndsWhenItsNoRouteErrorIsBuilt(): void
    {
        $request = new \WP_REST_Request('GET', '/acme/v1/nothing');
        $this->hooks->fire('rest_pre_dispatch', null, null, null, $request);
        $this->clock->advance(3_000_000);

        $this->hooks->fire('wp_error_added', null, 'rest_no_route', 'No route was found matching the URL and request method.', ['status' => 404], null);
        $this->clock->advance(1_000_000);
        $this->hooks->fire('wp_error_added', null, 'rest_no_route', 'again', [], null); // nothing left to end

        $this->assertSame(['wp.rest.dispatch'], $this->spanNames());
        $this->assertSame(3_000_000, $this->processor->spans[0]->endEpochNanos - $this->processor->spans[0]->startEpochNanos);
        $this->assertSame($this->tracer->getRootSpan(), $this->tracer->getCurrentSpan());
    }

    /** The innermost dispatch is the one being matched: a nested rest_do_request() runs inside a matched handler. */
    #[Test]
    public function aNoRouteErrorEndsTheInnermostDispatchOnly(): void
    {
        $outer = new \WP_REST_Request('GET', '/wp/v2/posts');
        $this->hooks->fire('rest_pre_dispatch', null, null, null, $outer);
        $outer->set_attributes(['callback' => 'handler']); // matched
        $this->hooks->fire('rest_pre_dispatch', null, null, null, new \WP_REST_Request('GET', '/acme/v1/nothing'));

        $this->hooks->fire('wp_error_added', null, 'rest_no_route', 'No route', [], null);

        $this->assertSame(['wp.rest.dispatch'], $this->spanNames());
        $this->assertSame('wp.rest.dispatch', $this->tracer->getCurrentSpan()->getName(), 'the outer one is still open');
    }

    /** serve_batch_request_v1() matches every sub-request while the batch itself, already matched, is the open dispatch. */
    #[Test]
    public function aNoRouteErrorLeavesAMatchedDispatchOpen(): void
    {
        $batch = new \WP_REST_Request('POST', '/batch/v1');
        $this->hooks->fire('rest_pre_dispatch', null, null, null, $batch);
        $batch->set_attributes(['callback' => 'serve_batch_request_v1']);

        $this->hooks->fire('wp_error_added', null, 'rest_no_route', 'No route', [], null);

        $this->assertSame([], $this->processor->spans);
    }

    /** A rest_pre_dispatch callback building the error, then returning null: dispatch() has not started matching. */
    #[Test]
    public function aNoRouteErrorBuiltByAPreDispatchCallbackEndsNothing(): void
    {
        $this->hooks->addFilterSideEffect('rest_pre_dispatch', function (): void {
            $this->hooks->fire('wp_error_added', null, 'rest_no_route', 'Built by a plugin', [], null);
        }, 10, 1);

        $this->hooks->fire('rest_pre_dispatch', null, null, null, new \WP_REST_Request('GET', '/wp/v2/posts'));

        $this->assertSame([], $this->processor->spans);
        $this->assertSame('wp.rest.dispatch', $this->tracer->getCurrentSpan()->getName());
    }

    /** A route matched (rest_request_before_callbacks): an error its handler builds is the handler's, not the match's. */
    #[Test]
    public function aNoRouteErrorBuiltByAMatchedHandlerEndsNothing(): void
    {
        $request = new \WP_REST_Request('GET', '/wp/v2/posts');
        $this->hooks->fire('rest_pre_dispatch', null, null, null, $request);
        $this->hooks->fire('rest_request_before_callbacks', null, null, null, $request);

        $this->hooks->fire('wp_error_added', null, 'rest_no_route', 'Built by the handler', [], null);

        $this->assertSame([], $this->processor->spans);
    }

    /**
     * serve_batch_request_v1() stores a clean clone, attributes empty for its whole life, and runs the handler on the
     * original: an error that handler builds leaves the clone open, and a dispatch the handler runs is its child.
     */
    #[Test]
    public function aNoRouteErrorBuiltByAHandlerUnderABatchCloneEndsNothing(): void
    {
        $batch = new \WP_REST_Request('POST', '/batch/v1');
        $this->hooks->fire('rest_pre_dispatch', null, null, null, $batch);
        $batch->set_attributes(['callback' => 'serve_batch_request_v1']);
        $this->hooks->fire('rest_request_before_callbacks', null, null, null, $batch);
        $original = new \WP_REST_Request('POST', '/wp/v2/posts');
        $original->set_attributes(['callback' => 'create_item']); // matched while the batch validated it
        $clone = new \WP_REST_Request('POST', '/wp/v2/posts');
        $this->hooks->fire('rest_pre_dispatch', null, null, null, $clone);
        $sub = $this->tracer->getCurrentSpan();
        $this->hooks->fire('rest_request_before_callbacks', null, null, null, $original);

        $this->hooks->fire('wp_error_added', null, 'rest_no_route', 'Built by the handler', [], null);
        $this->hooks->fire('rest_pre_dispatch', null, null, null, new \WP_REST_Request('GET', '/wp/v2/types'));

        $this->assertSame([], $this->processor->spans, 'the sub-request is still open');
        $this->assertTrue($this->tracer->getCurrentSpan()->getParentSpanId()?->equals($sub->getSpanId()) ?? false, 'the nested dispatch is its child, not the batch\'s');
    }

    /**
     * A short-circuited sub-request with the method and route of the dispatch around the batch: core then applies
     * rest_post_dispatch to the original, which must not end that matched dispatch.
     */
    #[Test]
    public function aShortCircuitedBatchSubRequestLeavesTheMatchedDispatchAroundItOpen(): void
    {
        $outer = new \WP_REST_Request('POST', '/acme/v1/items');
        $this->hooks->fire('rest_pre_dispatch', null, null, null, $outer);
        $outer->set_attributes(['callback' => 'handler']);
        $clone = new \WP_REST_Request('POST', '/acme/v1/items');
        $this->hooks->fire('rest_pre_dispatch', null, ['cached' => true], null, $clone);

        $this->hooks->fire('rest_post_dispatch', null, null, null, new \WP_REST_Request('POST', '/acme/v1/items'));

        $this->assertSame(['wp.rest.dispatch'], $this->spanNames(), 'the clone, short-circuited');
        $this->assertSame('wp.rest.dispatch', $this->tracer->getCurrentSpan()->getName(), 'the outer one is still open');
        $this->hooks->fire('rest_post_dispatch', null, null, null, $outer);
        $this->assertCount(2, $this->processor->spans);
    }

    /** Its end clears the matching marker: dispatched again, the request is not taken as matching before its time. */
    #[Test]
    public function aRequestDispatchedAgainAfterItsUnknownRouteEndIsNotMatchingYet(): void
    {
        $request = new \WP_REST_Request('GET', '/acme/v1/nothing');
        $this->hooks->fire('rest_pre_dispatch', null, null, null, $request);
        $this->hooks->fire('wp_error_added', null, 'rest_no_route', 'No route', [], null);
        $this->hooks->addFilterSideEffect('rest_pre_dispatch', function (): void {
            $this->hooks->fire('wp_error_added', null, 'rest_no_route', 'Built by a plugin', [], null);
        }, 10, 1);

        $this->hooks->fire('rest_pre_dispatch', null, null, null, $request);

        $this->assertCount(1, $this->processor->spans, 'the second dispatch is still open');
        $this->assertSame('wp.rest.dispatch', $this->tracer->getCurrentSpan()->getName());
    }

    #[Test]
    public function anotherErrorLeavesTheDispatchOpen(): void
    {
        $this->hooks->fire('rest_pre_dispatch', null, null, null, new \WP_REST_Request('GET', '/wp/v2/posts'));

        $this->hooks->fire('wp_error_added', null, 'rest_forbidden', 'Sorry', [], null);
        $this->hooks->fire('wp_error_added', null, 404, 'An int code', [], null);

        $this->assertSame([], $this->processor->spans);
    }

    #[Test]
    public function aNoRouteErrorWithoutAnOpenDispatchDoesNothing(): void
    {
        $this->hooks->fire('wp_error_added', null, 'rest_no_route', 'No route', [], null); // no failure

        $this->assertSame([], $this->processor->spans);
    }

    /**
     * rest_do_request() on an unknown route and a short-circuited one, both on init: each ends where dispatch() returns,
     * so the dispatch WordPress serves later is a child of wp.rest, not of a dangling dispatch.
     */
    #[Test]
    public function dispatchesWithoutAnEndHookOnInitLeaveTheServedOneUnderWpRest(): void
    {
        $this->tracer->getRootSpan()->setAttribute(RequestContext::ATTRIBUTE, RequestContext::Rest->value);
        $core = new CoreCollector($this->marks, $this->hooks, $this->clock, new RecordingHookRegistry());
        $reads = 0;
        (new PhaseCollector([...$core->boundaries(), ...$this->collector->boundaries()], [], $this->marks, $this->clock, $this->hooks, 'wp.theme', static function () use (&$reads): ?float {
            return $reads++ === 0 ? null : 1.0;
        }, static fn (string $name): bool => $name === 'REST_REQUEST'))->register($this->tracer);
        $core->register($this->tracer);
        $this->clock->advance(1_000_000);
        $this->hooks->fire('after_setup_theme'); // wp.init opens and reserves its id

        $this->hooks->fire('rest_pre_dispatch', null, null, null, new \WP_REST_Request('GET', '/acme/v1/nothing'));
        $this->clock->advance(1_000_000);
        $this->hooks->fire('wp_error_added', null, 'rest_no_route', 'No route', [], null);
        $this->hooks->fire('rest_pre_dispatch', null, ['cached' => true], null, new \WP_REST_Request('GET', '/acme/v1/cached'));
        $this->clock->advance(1_000_000);
        $this->hooks->fire('init');
        $this->hooks->fire('wp_loaded');
        $this->hooks->fire('rest_api_init');
        $served = new \WP_REST_Request('GET', '/wp/v2/types');
        $this->hooks->fire('rest_pre_dispatch', null, null, null, $served);
        $this->hooks->fire('rest_post_dispatch', null, null, null, $served);

        $dispatches = \array_values(\array_filter($this->processor->spans, static fn (SpanData $span): bool => $span->name === 'wp.rest.dispatch'));
        $this->assertCount(3, $dispatches);
        [$unknown, $cached, $servedSpan] = $dispatches;
        $init = $this->processor->get('wp.init');
        $this->assertInstanceOf(SpanData::class, $init);
        foreach ([$unknown, $cached] as $span) {
            $this->assertTrue($span->parentSpanId?->equals($init->spanId) ?? false);
            $this->assertLessThanOrEqual($init->endEpochNanos, $span->endEpochNanos, 'ended inside wp.init');
        }
        $this->assertSame(10_002_000_000, $unknown->endEpochNanos);
        $reserved = $this->tracer->getActiveSpanId();
        $this->assertInstanceOf(SpanId::class, $reserved);
        $this->assertTrue($servedSpan->parentSpanId?->equals($reserved) ?? false, 'a child of the open wp.rest');
        $this->assertNull($this->processor->get('wp.rest'), 'still open');
    }

    #[Test]
    public function dispatchesEndedWithTheTracerAreLeftAlone(): void
    {
        $served = new \WP_REST_Request('GET', '/wp/v2/posts');
        $this->hooks->fire('rest_pre_dispatch', null, null, null, $served);
        $this->hooks->fire('rest_pre_dispatch', null, null, null, new \WP_REST_Request('GET', '/acme/v1/nothing'));
        $this->tracer->end(10_100_000_000);

        $this->hooks->fire('rest_post_dispatch', null, null, null, $served); // no LogicException from Span::end()
        $this->marks->record(Mark::start('shutdown')->name, 10_500_000_000);

        $this->assertSame(['wp.rest.dispatch', 'wp.rest.dispatch', 'GET'], $this->spanNames(), 'each ended once, by Tracer::end()');
    }

    #[Test]
    public function anEndedTracerOrAForeignArgumentStartsNothing(): void
    {
        $this->hooks->fire('rest_pre_dispatch', null, null, null, 'not a request');
        $this->tracer->end(10_100_000_000);

        $this->hooks->fire('rest_pre_dispatch', null, null, null, new \WP_REST_Request('GET', '/wp/v2/posts'));

        $this->assertSame(['GET'], $this->spanNames());
    }

    #[Test]
    public function aForeignRequestArgumentRemembersNoRoute(): void
    {
        $this->hooks->fire('rest_post_dispatch', null, $this->response(self::POSTS_ROUTE), null, 'not a request');

        $this->hooks->fire('rest_pre_serve_request', null, false, $this->response(''), 'not a request', null);
        $this->collector->nameTransaction();

        $this->assertSame('GET rest', $this->tracer->getRootSpan()->getName());
        $this->assertNull($this->tracer->getRootSpan()->getAttributes()->get('http.route'));
    }

    /**
     * A collector on hooks of its own, with the rest channel's recorder when asked, and a stand-in for
     * rest_convert_error_to_response(): core's status rule, the last numeric status of the error's data, 500 without one.
     */
    private function failing(?ChannelLogger $channels = null, bool $messages = true): RecordingHooks
    {
        $hooks = new RecordingHooks();
        $convert = static function (\WP_Error $error): \WP_REST_Response {
            $status = 500;
            foreach ($error->error_data as $data) {
                if (\is_array($data) && \is_numeric($data['status'] ?? null)) {
                    $status = (int) $data['status'];
                }
            }
            $response = new \WP_REST_Response();
            $response->set_status($status);

            return $response;
        };
        (new RestCollector($this->marks, $hooks, $channels, new ExceptionMessageSanitizer($messages), $convert))->register($this->tracer);

        return $hooks;
    }

    private function channels(): ChannelLogger
    {
        $logger = new Logger();
        $this->logProcessor = new RecordingLogRecordProcessor();
        $logger->addLogRecordProcessor($this->logProcessor);

        return new ChannelLogger(new Rescue(), $this->clock, $logger, $this->tracer);
    }

    /** @return list<LogRecord> */
    private function logRecords(ChannelLogger $channels): array
    {
        $channels->end();

        return $this->logProcessor->records;
    }

    /** A dispatch from its start to rest_request_after_callbacks, answering $response; its span. */
    private function dispatch(RecordingHooks $hooks, mixed $response, ?\WP_REST_Request $request = null, ?string $route = self::POSTS_ROUTE): Span
    {
        $request ??= new \WP_REST_Request('POST', '/wp/v2/posts/12');
        $hooks->fire('rest_pre_dispatch', null, null, null, $request);
        $span = $this->tracer->getCurrentSpan();
        if ($route !== null) {
            $hooks->fire('rest_dispatch_request', null, null, $request, $route, []);
        }
        $hooks->fire('rest_request_after_callbacks', null, $response, [], $request);

        return $span;
    }

    /** @return iterable<string, array{\Closure(): mixed, ?int, ?string, string}> */
    public static function answers(): iterable
    {
        // A data provider runs before setUpBeforeClass().
        require_once \dirname(__DIR__, 2) . '/Support/stubs/wordpress.php';
        yield 'an error without a status' => [static fn (): \WP_Error => new \WP_Error('acme_failed', 'The import failed.'), 500, 'acme_failed', 'The import failed.'];
        yield 'an error with a 503' => [static fn (): \WP_Error => new \WP_Error('acme_busy', 'Try later.', ['status' => 503]), 503, 'acme_busy', 'Try later.'];
        yield 'an error with a 400' => [static fn (): \WP_Error => new \WP_Error('rest_invalid_param', 'Invalid parameter.', ['status' => 400]), null, null, ''];
        yield 'an error with a 499' => [static fn (): \WP_Error => new \WP_Error('acme', 'x', ['status' => 499]), null, null, ''];
        yield 'an error without a code' => [static fn (): \WP_Error => new \WP_Error(), 500, '_OTHER', ''];
        yield 'a response with a 502' => [static fn (): \WP_REST_Response => self::createResponse(502), 502, '502', ''];
        yield 'a response with a 500' => [static fn (): \WP_REST_Response => self::createResponse(500), 500, '500', ''];
        yield 'a response with a 404' => [static fn (): \WP_REST_Response => self::createResponse(404), null, null, ''];
        yield 'a response with a 200' => [static fn (): \WP_REST_Response => self::createResponse(200), null, null, ''];
        yield 'an array' => [static fn (): array => ['id' => 12], null, null, ''];
        yield 'null' => [static fn (): null => null, null, null, ''];
    }

    private static function createResponse(int $status): \WP_REST_Response
    {
        $response = new \WP_REST_Response();
        $response->set_status($status);

        return $response;
    }

    /** @param \Closure(): mixed $answer */
    #[Test]
    #[DataProvider('answers')]
    public function aDispatchAnswering500OrMoreFailsItsSpanWithoutTheChannel(\Closure $answer, ?int $status, ?string $type, string $description): void
    {
        $hooks = $this->failing();

        $this->dispatch($hooks, $answer());

        $span = $this->processor->spans[0];
        $this->assertSame('wp.rest.dispatch', $span->name);
        if ($status === null) {
            $this->assertSame(StatusCode::Unset, $span->status->code);
            $this->assertSame(['http.request.method', 'http.route'], \array_keys($span->attributes->toArray()));

            return;
        }
        $this->assertSame(StatusCode::Error, $span->status->code);
        $this->assertSame($description, $span->status->description);
        $this->assertSame($type, $span->attributes->get('error.type'));
        $this->assertSame($status, $span->attributes->get('http.response.status_code'));
    }

    /** @param \Closure(): mixed $answer */
    #[Test]
    #[DataProvider('answers')]
    public function withTheChannelAFailedDispatchIsOneErrorUnderItsSpan(\Closure $answer, ?int $status, ?string $type, string $description): void
    {
        $channels = $this->channels();
        $hooks = $this->failing($channels);

        $span = $this->dispatch($hooks, $answer());

        $records = $this->logRecords($channels);
        if ($status === null) {
            $this->assertSame([], $records);

            return;
        }
        $this->assertCount(1, $records);
        $this->assertSame('rest', $records[0]->scopeName);
        $this->assertSame(Severity::Error, $records[0]->severity);
        $this->assertSame($description === '' ? $type : $type . ': ' . $description, $records[0]->body);
        $this->assertSame(['http.request.method' => 'POST', 'http.route' => '/wp/v2/posts/{id}', 'error.type' => $type, 'http.response.status_code' => $status], $records[0]->attributes->toArray());
        $this->assertTrue($span->getSpanId()->equals($records[0]->spanId ?? SpanId::generate()));
    }

    #[Test]
    public function theFirstCodeAndMessageOfAnErrorWithSeveralAreRead(): void
    {
        $channels = $this->channels();
        $hooks = $this->failing($channels);
        $error = new \WP_Error('acme_failed', 'The import failed.');
        $error->add('acme_detail', 'planted second message', ['status' => 502]);

        $this->dispatch($hooks, $error);

        $records = $this->logRecords($channels);
        $this->assertSame('acme_failed: The import failed.', $records[0]->body);
        $this->assertSame(502, $records[0]->attributes->get('http.response.status_code'), 'the status of the last data that has one, as core reads it');
        $this->assertStringNotContainsString('planted', \serialize([$records, $this->processor->spans]));
    }

    #[Test]
    public function theErrorsDataAndTheRequestNeverLeave(): void
    {
        $channels = $this->channels();
        $hooks = $this->failing($channels);
        // A route under a path that holds a value: the requested path is never exported, the registered route is.
        $request = new \WP_REST_Request('POST', '/acme/v1/users/planted-user');

        $this->dispatch($hooks, new \WP_Error('acme_failed', 'Failed.', ['status' => 500, 'email' => 'planted@example.org', 'params' => ['password' => 'planted']]), $request, '/acme/v1/users/(?P<name>[\w-]+)');

        $this->assertStringNotContainsString('planted', \serialize([$this->logRecords($channels), $this->processor->spans]));
    }

    #[Test]
    public function theMessageGoesThroughTheMessageRuleOnTheSpanAndTheRecord(): void
    {
        $channels = $this->channels();
        $hooks = $this->failing($channels);

        $this->dispatch($hooks, new \WP_Error('acme_failed', '<b>Failed</b> calling https://api.example.org/?key=planted'));

        $this->assertSame('Failed calling https://api.example.org/', $this->processor->spans[0]->status->description);
        $this->assertSame('acme_failed: Failed calling https://api.example.org/', $this->logRecords($channels)[0]->body);
    }

    #[Test]
    public function withoutMessagesTheSpanHasNoDescriptionAndTheBodyIsTheCode(): void
    {
        $channels = $this->channels();
        $hooks = $this->failing($channels, false);

        $this->dispatch($hooks, new \WP_Error('acme_failed', 'The import failed.'));

        $this->assertSame(StatusCode::Error, $this->processor->spans[0]->status->code);
        $this->assertSame('', $this->processor->spans[0]->status->description);
        $this->assertSame('acme_failed', $this->logRecords($channels)[0]->body);
    }

    #[Test]
    public function theKeyIsTheMethodTheRouteAndTheErrorType(): void
    {
        $channels = $this->channels();
        $hooks = $this->failing($channels);

        $this->dispatch($hooks, new \WP_Error('acme_failed', 'one'));
        $this->dispatch($hooks, new \WP_Error('acme_failed', 'another message'));
        $this->dispatch($hooks, new \WP_Error('acme_other', 'one'));
        $this->dispatch($hooks, new \WP_Error('acme_failed', 'one'), new \WP_REST_Request('GET', '/wp/v2/posts/12'));
        $this->dispatch($hooks, new \WP_Error('acme_failed', 'one'), null, '/wp/v2/pages/(?P<id>[\d]+)');

        $records = $this->logRecords($channels);

        $this->assertCount(4, $records);
        $this->assertSame(2, $records[0]->attributes->get('log_count'));
    }

    #[Test]
    public function theRouteAndTheErrorTypeAreKeptApartInTheKey(): void
    {
        $channels = $this->channels();
        $hooks = $this->failing($channels);

        $this->dispatch($hooks, new \WP_Error('bc', 'one'), null, '/a');
        $this->dispatch($hooks, new \WP_Error('c', 'one'), null, '/ab');

        $this->assertCount(2, $this->logRecords($channels));
    }

    #[Test]
    public function anIntegerCodeIsWrittenAsAString(): void
    {
        $channels = $this->channels();
        $hooks = $this->failing($channels);

        $this->dispatch($hooks, new \WP_Error(42, 'one'));

        $this->assertSame('42', $this->logRecords($channels)[0]->attributes->get('error.type'));
        $this->assertSame('42', $this->processor->spans[0]->attributes->get('error.type'));
    }

    /** A sentence passed as the code, a known misuse: the code is no identifier, so nothing of it leaves. */
    private const string SENTENCE_CODE = 'Sync failed for planted@example.com: https://user:planted-secret@crm.example.com/api?token=planted-token';

    #[Test]
    public function aCodeThatIsASentenceLeavesAsOtherOnTheSpanWithoutTheChannelAndMessages(): void
    {
        $hooks = $this->failing(null, false);

        $this->dispatch($hooks, new \WP_Error(self::SENTENCE_CODE));

        $span = $this->processor->spans[0];
        $this->assertSame(StatusCode::Error, $span->status->code);
        $this->assertSame('_OTHER', $span->attributes->get('error.type'));
        $this->assertStringNotContainsString('planted', \serialize($this->processor->spans));
    }

    #[Test]
    public function aCodeThatIsASentenceLeavesAsOtherOnTheRecord(): void
    {
        $channels = $this->channels();
        $hooks = $this->failing($channels);

        $this->dispatch($hooks, new \WP_Error(self::SENTENCE_CODE));
        $this->dispatch($hooks, new \WP_Error(\str_repeat('a', 256)));

        $records = $this->logRecords($channels);
        $this->assertCount(1, $records, 'both are _OTHER on the same route: one failure');
        $this->assertSame('_OTHER', $records[0]->body);
        $this->assertSame('_OTHER', $records[0]->attributes->get('error.type'));
        $this->assertSame(2, $records[0]->attributes->get('log_count'));
        $this->assertStringNotContainsString('planted', \serialize([$records, $this->processor->spans]));
    }

    /** @return iterable<string, array{mixed}> */
    public static function messagesThatAreNoString(): iterable
    {
        yield 'an array' => [['first', 'second']];
        yield 'an int' => [42];
    }

    /**
     * core stores what the error was built with: a message that is no string is none, the span still fails and the
     * record is still kept.
     */
    #[Test]
    #[DataProvider('messagesThatAreNoString')]
    public function aMessageThatIsNoStringIsNone(mixed $message): void
    {
        $channels = $this->channels();
        $hooks = $this->failing($channels);

        $this->dispatch($hooks, new \WP_Error('acme_failed', $message, ['status' => 500]));

        $span = $this->processor->spans[0];
        $this->assertSame(StatusCode::Error, $span->status->code);
        $this->assertSame('', $span->status->description);
        $this->assertSame('acme_failed', $span->attributes->get('error.type'));
        $records = $this->logRecords($channels);
        $this->assertCount(1, $records);
        $this->assertSame('acme_failed', $records[0]->body);
    }

    #[Test]
    public function aFailingInnerDispatchIsRecordedUnderItsOwnSpan(): void
    {
        $channels = $this->channels();
        $hooks = $this->failing($channels);
        $outer = new \WP_REST_Request('POST', '/acme/v1/import');
        $inner = new \WP_REST_Request('GET', '/wp/v2/posts');

        $hooks->fire('rest_pre_dispatch', null, null, null, $outer);
        $outerSpan = $this->tracer->getCurrentSpan();
        $innerSpan = $this->dispatch($hooks, new \WP_Error('acme_failed', 'Inner failed.'), $inner, '/wp/v2/posts');
        $hooks->fire('rest_request_after_callbacks', null, ['ok' => true], [], $outer);

        $records = $this->logRecords($channels);
        $this->assertCount(1, $records);
        $this->assertTrue($innerSpan->getSpanId()->equals($records[0]->spanId ?? SpanId::generate()));
        $this->assertSame('GET', $records[0]->attributes->get('http.request.method'));
        $this->assertSame([StatusCode::Error, StatusCode::Unset], \array_map(static fn (SpanData $span): StatusCode => $span->status->code, $this->processor->spans), 'the inner fails, the outer does not');
        $this->assertTrue($outerSpan->getSpanId()->equals($this->processor->spans[1]->spanId));
    }

    #[Test]
    public function aFailingBatchSubRequestIsRecordedUnderTheSpanOfItsClone(): void
    {
        $channels = $this->channels();
        $hooks = $this->failing($channels);
        $batch = new \WP_REST_Request('POST', '/batch/v1');
        $request = new \WP_REST_Request('POST', '/wp/v2/posts');
        $hooks->fire('rest_pre_dispatch', null, null, null, $batch);

        $hooks->fire('rest_pre_dispatch', null, null, null, clone $request);
        $span = $this->tracer->getCurrentSpan();
        $hooks->fire('rest_dispatch_request', null, null, $request, '/wp/v2/posts', []);
        $hooks->fire('rest_request_after_callbacks', null, new \WP_Error('acme_failed', 'Failed.'), [], $request);

        $records = $this->logRecords($channels);
        $this->assertTrue($span->getSpanId()->equals($records[0]->spanId ?? SpanId::generate()));
        $this->assertSame('/wp/v2/posts', $records[0]->attributes->get('http.route'));
        $this->assertSame(StatusCode::Error, $this->processor->spans[0]->status->code);
    }

    #[Test]
    public function aRequestWithoutASpanIsRecordedWithItsBoundedMethodAndNoRoute(): void
    {
        $channels = $this->channels();
        $hooks = $this->failing($channels);

        $hooks->fire('rest_request_after_callbacks', null, new \WP_Error('acme_failed', 'Failed.'), [], new \WP_REST_Request('PURGE', '/acme/v1/planted'));
        $hooks->fire('rest_request_after_callbacks', null, new \WP_Error('acme_other', 'Failed.'), [], 'not a request');

        $records = $this->logRecords($channels);
        $this->assertSame([
            ['http.request.method' => '_OTHER', 'error.type' => 'acme_failed', 'http.response.status_code' => 500],
            ['error.type' => 'acme_other', 'http.response.status_code' => 500],
        ], \array_map(static fn (LogRecord $record): array => $record->attributes->toArray(), $records));
        $this->assertTrue($this->tracer->getRootSpan()->getSpanId()->equals($records[0]->spanId ?? SpanId::generate()), 'the span open then');
    }

    #[Test]
    public function aConversionThatThrowsStillEndsTheSpan(): void
    {
        $hooks = new RecordingHooks();
        (new RestCollector($this->marks, $hooks, null, new ExceptionMessageSanitizer(), static function (): never {
            throw new \RuntimeException('conversion failed');
        }))->register($this->tracer);

        try {
            $this->dispatch($hooks, new \WP_Error('acme_failed', 'Failed.'));
            $this->fail('RecordingHooks has no Rescue: the failure reaches the test.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('conversion failed', $exception->getMessage());
        }

        $this->assertSame(['wp.rest.dispatch'], $this->spanNames());
    }

    #[Test]
    public function anEndedTracerTakesNoStatusButTheChannelStillRecords(): void
    {
        $channels = $this->channels();
        $hooks = $this->failing($channels);
        $request = new \WP_REST_Request('POST', '/wp/v2/posts/12');
        $hooks->fire('rest_pre_dispatch', null, null, null, $request);
        $this->tracer->end(10_100_000_000);

        $hooks->fire('rest_request_after_callbacks', null, new \WP_Error('acme_failed', 'Failed.'), [], $request); // no LogicException from setStatus()

        $this->assertSame(StatusCode::Unset, $this->processor->spans[0]->status->code);
        $this->assertCount(1, $this->logRecords($channels));
    }
}
