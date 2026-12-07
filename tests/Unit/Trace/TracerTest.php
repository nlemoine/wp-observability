<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Trace;

use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Component\Frame;
use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Exception\LogicException;
use n5s\WpObservability\Tests\Support\RecordingProcessor;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\ExceptionData;
use n5s\WpObservability\Trace\InstrumentationScope;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanEvent;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\SpanProcessorInterface;
use n5s\WpObservability\Trace\StatusCode;
use n5s\WpObservability\Trace\StatusData;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use n5s\WpObservability\Trace\TraceState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TracerTest extends TestCase
{
    private TestClock $clock;

    private RecordingProcessor $processor;

    protected function setUp(): void
    {
        $this->clock = new TestClock(1_000);
        $this->processor = new RecordingProcessor();
    }

    /** @param ?SpanProcessorInterface $first a processor registered before $this->processor */
    private function tracer(?SpanId $incomingParent = null, bool $sampled = true, ?SpanProcessorInterface $first = null): Tracer
    {
        $tracer = new Tracer($this->clock, TraceId::generate(), $sampled, $incomingParent);
        if ($first instanceof SpanProcessorInterface) {
            $tracer->addSpanProcessor($first);
        }
        $tracer->addSpanProcessor($this->processor);

        return $tracer;
    }

    private function throwingProcessor(string $message): SpanProcessorInterface
    {
        return new readonly class ($message) implements SpanProcessorInterface {
            public function __construct(private string $message)
            {
            }

            public function onEnd(SpanData $span): void
            {
                throw new \RuntimeException($this->message);
            }

            public function forceFlush(): void
            {
            }
        };
    }

    /** @return list<string> */
    private function names(RecordingProcessor $processor): array
    {
        return \array_map(static fn (SpanData $span): string => $span->name, $processor->spans);
    }

    private function catching(\Closure $call): ?\Throwable
    {
        try {
            $call();
        } catch (\Throwable $throwable) {
            return $throwable;
        }

        return null;
    }

    private function endCatching(Tracer $tracer): ?\Throwable
    {
        return $this->catching($tracer->end(...));
    }

    #[Test]
    public function theFirstSpanIsTheRootAndTakesTheIncomingParent(): void
    {
        $incoming = SpanId::generate();
        $tracer = $this->tracer($incoming);

        $root = $tracer->startSpan('GET', SpanKind::Server, 500);

        $this->assertSame($root, $tracer->getRootSpan());
        $this->assertSame($root, $tracer->getCurrentSpan());
        $this->assertTrue($root->getParentSpanId()?->equals($incoming) ?? false);
        $this->assertSame(500, $root->getStartEpochNanos());
        $this->assertTrue($root->getTraceId()->equals($tracer->getTraceId()));
    }

    #[Test]
    public function withoutAnIncomingContextTheRootHasNoParent(): void
    {
        $this->assertNull($this->tracer()->startSpan('GET')->getParentSpanId());
    }

    #[Test]
    public function childrenTakeTheActiveSpanAsParent(): void
    {
        $tracer = $this->tracer();
        $root = $tracer->startSpan('GET');
        $child = $tracer->startSpan('child');
        $grandchild = $tracer->startSpan('grandchild');

        $this->assertTrue($child->getParentSpanId()?->equals($root->getSpanId()) ?? false);
        $this->assertTrue($grandchild->getParentSpanId()?->equals($child->getSpanId()) ?? false);
        $this->assertSame($grandchild, $tracer->getCurrentSpan());
    }

    #[Test]
    public function startingASpanWithoutANameThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->tracer()->startSpan('');
    }

    #[Test]
    public function endingASpanOutOfOrderDoesNotCascade(): void
    {
        $tracer = $this->tracer();
        $root = $tracer->startSpan('GET');
        $child = $tracer->startSpan('child');
        $grandchild = $tracer->startSpan('grandchild');

        $child->end();

        $this->assertSame($grandchild, $tracer->getCurrentSpan());
        $this->assertTrue($grandchild->isRecording());
        $this->assertSame(['child'], $this->names($this->processor));
        $this->assertSame($root, $tracer->getRootSpan());
    }

    #[Test]
    public function endClosesWhatAnOutOfOrderEndLeftOpen(): void
    {
        $tracer = $this->tracer();
        $tracer->startSpan('GET');
        $child = $tracer->startSpan('child');
        $tracer->startSpan('grandchild');

        $child->end();
        $tracer->end();

        $this->assertSame(['child', 'grandchild', 'GET'], $this->names($this->processor));
    }

    #[Test]
    public function endingTheTopSpanMakesItsParentCurrent(): void
    {
        $tracer = $this->tracer();
        $root = $tracer->startSpan('GET');
        $tracer->startSpan('child')->end();

        $this->assertSame($root, $tracer->getCurrentSpan());
    }

    #[Test]
    public function aSpanStartedAfterTheRootEndedIsParentedToTheRoot(): void
    {
        $tracer = $this->tracer(SpanId::generate());
        $root = $tracer->startSpan('GET');
        $tracer->getRootSpan()->end();

        $span = $tracer->startSpan('x');

        $this->assertTrue($span->getParentSpanId()?->equals($root->getSpanId()) ?? false);
    }

    #[Test]
    public function aSpanStartedWithOnlyTheRootOpenTakesTheActiveParent(): void
    {
        $tracer = $this->tracer();
        $tracer->startSpan('GET');
        $phase = SpanId::generate();

        $tracer->activate($phase);
        $span = $tracer->startSpan('wp.rest.dispatch');

        $this->assertTrue($span->getParentSpanId()?->equals($phase) ?? false);
        $this->assertSame($phase, $tracer->getActiveSpanId());
    }

    #[Test]
    public function aSpanStartedInsideAnotherKeepsItAsParentWhileAParentIsActive(): void
    {
        $tracer = $this->tracer();
        $tracer->startSpan('GET');
        $tracer->activate(SpanId::generate());
        $outer = $tracer->startSpan('wp.rest.dispatch');

        $inner = $tracer->startSpan('wp.rest.dispatch');

        $this->assertTrue($inner->getParentSpanId()?->equals($outer->getSpanId()) ?? false);
    }

    #[Test]
    public function detachGivesTheRootBackAsTheParent(): void
    {
        $tracer = $this->tracer();
        $root = $tracer->startSpan('GET');
        $this->assertNull($tracer->getActiveSpanId(), 'nothing is active at first');
        $tracer->activate(SpanId::generate());

        $tracer->detach();
        $span = $tracer->startSpan('wp.shutdown');

        $this->assertTrue($span->getParentSpanId()?->equals($root->getSpanId()) ?? false);
        $this->assertNull($tracer->getActiveSpanId());
    }

    #[Test]
    public function theFirstSpanIgnoresTheActiveParent(): void
    {
        $incoming = SpanId::generate();
        $tracer = $this->tracer($incoming);
        $tracer->activate(SpanId::generate());

        $root = $tracer->startSpan('GET');

        $this->assertTrue($root->getParentSpanId()?->equals($incoming) ?? false);
    }

    #[Test]
    public function theActiveParentIsIgnoredOnceTheRootEndedDirectly(): void
    {
        $tracer = $this->tracer();
        $root = $tracer->startSpan('GET');
        $tracer->activate(SpanId::generate());
        $tracer->getRootSpan()->end();

        $span = $tracer->startSpan('x');

        $this->assertTrue($span->getParentSpanId()?->equals($root->getSpanId()) ?? false, 'the stack is empty, not the root alone');
    }

    #[Test]
    public function theActiveParentIsIgnoredWhenTheRootEndedDirectlyUnderAnOpenSpan(): void
    {
        $tracer = $this->tracer();
        $tracer->startSpan('GET');
        $work = $tracer->startSpan('wp.cli');
        $tracer->activate(SpanId::generate());
        $tracer->getRootSpan()->end();

        $span = $tracer->startSpan('x');

        $this->assertTrue($span->getParentSpanId()?->equals($work->getSpanId()) ?? false, 'one open span, but not the root');
    }

    #[Test]
    public function aRetroactiveSpanWaitsUnderTheRootWhileAParentIsActiveAndTheSpanRecordedWithItsIdAdoptsIt(): void
    {
        $tracer = $this->tracer();
        $root = $tracer->startSpan('GET');
        $phase = SpanId::generate();
        $tracer->activate($phase);

        $this->assertNull($tracer->recordSpan('SELECT a', 2_000, 3_000), 'it waits under the root, as without an active parent');
        $recorded = $tracer->recordSpan('wp.rest', 1_000, 4_000, parentSpanId: $root->getSpanId(), spanId: $phase);

        $this->assertSame($phase, $recorded?->spanId);
        $this->assertSame(['SELECT a', 'wp.rest'], $this->names($this->processor));
        $this->assertTrue($this->processor->spans[0]->parentSpanId?->equals($phase) ?? false, 'adopted by the span recorded under that id');
    }

    #[Test]
    public function recordSpanGeneratesAnIdWhenNoneIsGiven(): void
    {
        $tracer = $this->tracer();
        $root = $tracer->startSpan('GET');

        $first = $tracer->recordSpan('wp.init', 1, 2, parentSpanId: $root->getSpanId());
        $second = $tracer->recordSpan('wp.loaded', 2, 3, parentSpanId: $root->getSpanId());

        $this->assertInstanceOf(SpanData::class, $first);
        $this->assertFalse($first->spanId->equals($second?->spanId ?? $first->spanId));
    }

    #[Test]
    public function endClosesOpenSpansTopDownWithOneTimestampAndIsIdempotent(): void
    {
        $tracer = $this->tracer();
        $tracer->startSpan('GET');
        $tracer->startSpan('wp.shutdown');
        $this->clock->advance(1_000);

        $tracer->end();
        $tracer->end();

        $this->assertTrue($tracer->hasEnded());
        $this->assertSame(['wp.shutdown', 'GET'], $this->names($this->processor));
        $this->assertSame(2_000, $this->processor->spans[0]->endEpochNanos);
        $this->assertSame(2_000, $this->processor->spans[1]->endEpochNanos);
        $this->assertSame(0, $this->processor->flushes, 'end() never flushes; the bootstrap does');
    }

    #[Test]
    public function endNeverEndsASpanBeforeItStarted(): void
    {
        $tracer = $this->tracer();
        $tracer->startSpan('GET');

        $tracer->end(500);

        $this->assertSame(1_000, $this->processor->get('GET')?->endEpochNanos);
    }

    #[Test]
    public function endClampsEachSpanToItsOwnStart(): void
    {
        $tracer = $this->tracer();
        $tracer->startSpan('GET');
        $tracer->startSpan('wp.shutdown', startEpochNanos: 3_000);

        $tracer->end(2_000);

        $this->assertSame(3_000, $this->processor->get('wp.shutdown')?->endEpochNanos);
        $this->assertSame(2_000, $this->processor->get('GET')?->endEpochNanos);
    }

    #[Test]
    public function aThrowingProcessorDoesNotStopEndFromClosingEverySpan(): void
    {
        $tracer = $this->tracer();
        $tracer->addSpanProcessor(new class () implements SpanProcessorInterface {
            public function onEnd(SpanData $span): void
            {
                if ($span->name === 'wp.shutdown') {
                    throw new \RuntimeException('processor failure');
                }
            }

            public function forceFlush(): void
            {
            }
        });
        $tracer->startSpan('GET');
        $tracer->startSpan('wp.shutdown');

        $thrown = $this->endCatching($tracer);

        $this->assertInstanceOf(\RuntimeException::class, $thrown);
        $this->assertSame('processor failure', $thrown->getMessage());
        $this->assertTrue($tracer->hasEnded());
        $this->assertSame(['wp.shutdown', 'GET'], $this->names($this->processor));
    }

    #[Test]
    public function endRethrowsTheFirstFailure(): void
    {
        $tracer = $this->tracer();
        $tracer->addSpanProcessor(new class () implements SpanProcessorInterface {
            public function onEnd(SpanData $span): void
            {
                throw new \RuntimeException($span->name);
            }

            public function forceFlush(): void
            {
            }
        });
        $tracer->startSpan('GET');
        $tracer->startSpan('wp.shutdown');

        $thrown = $this->endCatching($tracer);

        $this->assertInstanceOf(\RuntimeException::class, $thrown);
        $this->assertSame('wp.shutdown', $thrown->getMessage());
    }

    #[Test]
    public function endDeliversEverySpanToTheProcessorsAfterAThrowingOne(): void
    {
        $tracer = $this->tracer(first: $this->throwingProcessor('processor failure'));
        $tracer->startSpan('GET');
        $tracer->startSpan('wp.shutdown');

        $thrown = $this->endCatching($tracer);

        $this->assertInstanceOf(\RuntimeException::class, $thrown);
        $this->assertSame('processor failure', $thrown->getMessage());
        $this->assertTrue($tracer->hasEnded());
        $this->assertSame(['wp.shutdown', 'GET'], $this->names($this->processor));
    }

    #[Test]
    public function recordSpanDeliversTheSpanToTheProcessorsAfterAThrowingOneThenThrows(): void
    {
        $tracer = $this->tracer(first: $this->throwingProcessor('processor failure'));
        $root = $tracer->startSpan('GET');

        $thrown = $this->catching(static fn (): ?SpanData => $tracer->recordSpan('wp.bootstrap', 100, 200, parentSpanId: $root->getSpanId()));

        $this->assertInstanceOf(\RuntimeException::class, $thrown);
        $this->assertSame('processor failure', $thrown->getMessage());
        $this->assertSame(['wp.bootstrap'], $this->names($this->processor));
    }

    #[Test]
    public function aDirectEndDeliversTheSpanToTheProcessorsAfterAThrowingOneThenThrows(): void
    {
        $tracer = $this->tracer(first: $this->throwingProcessor('processor failure'));
        $root = $tracer->startSpan('GET');
        $child = $tracer->startSpan('child');

        $thrown = $this->catching($child->end(...));

        $this->assertInstanceOf(\RuntimeException::class, $thrown);
        $this->assertSame('processor failure', $thrown->getMessage());
        $this->assertSame(['child'], $this->names($this->processor));
        $this->assertFalse($child->isRecording());
        $this->assertSame($root, $tracer->getCurrentSpan());
    }

    #[Test]
    public function theFirstOfSeveralProcessorFailuresIsRethrown(): void
    {
        $tracer = $this->tracer(first: $this->throwingProcessor('first'));
        $tracer->addSpanProcessor($this->throwingProcessor('second'));
        $root = $tracer->startSpan('GET');

        $thrown = $this->catching(static fn (): ?SpanData => $tracer->recordSpan('wp.bootstrap', 100, 200, parentSpanId: $root->getSpanId()));

        $this->assertInstanceOf(\RuntimeException::class, $thrown);
        $this->assertSame('first', $thrown->getMessage());
    }

    #[Test]
    public function aProcessorStartingASpanFromOnEndMakesEndThrowAfterClosingEverySpan(): void
    {
        $tracer = $this->tracer();
        $tracer->addSpanProcessor(new class ($tracer) implements SpanProcessorInterface {
            private bool $started = false;

            public function __construct(private readonly Tracer $tracer)
            {
            }

            public function onEnd(SpanData $span): void
            {
                // Once only, so a regression fails the test instead of looping forever.
                if (!$this->started) {
                    $this->started = true;
                    $this->tracer->startSpan('late');
                }
            }

            public function forceFlush(): void
            {
            }
        });
        $tracer->startSpan('GET');
        $tracer->startSpan('wp.shutdown');

        $thrown = $this->endCatching($tracer);

        $this->assertInstanceOf(LogicException::class, $thrown);
        $this->assertTrue($tracer->hasEnded());
        $this->assertSame(['wp.shutdown', 'GET'], $this->names($this->processor));
    }

    #[Test]
    public function startingAfterEndThrows(): void
    {
        $tracer = $this->tracer();
        $tracer->startSpan('GET');
        $tracer->end();

        $this->expectException(LogicException::class);
        $tracer->startSpan('late');
    }

    #[Test]
    public function recordingAfterEndThrows(): void
    {
        $tracer = $this->tracer();
        $tracer->startSpan('GET');
        $tracer->end();

        $this->expectException(LogicException::class);
        $tracer->recordSpan('late', 1, 2);
    }

    #[Test]
    public function recordSpanWithTheRootAsParentIsDispatchedAtOnce(): void
    {
        $tracer = $this->tracer();
        $root = $tracer->startSpan('GET');

        $phase = $tracer->recordSpan('wp.bootstrap', 100, 200, parentSpanId: $root->getSpanId());

        $this->assertInstanceOf(SpanData::class, $phase);
        $this->assertSame('wp.bootstrap', $phase->name);
        $this->assertSame(SpanKind::Internal, $phase->kind);
        $this->assertTrue($phase->parentSpanId?->equals($root->getSpanId()) ?? false);
        $this->assertSame([$phase], $this->processor->spans);
    }

    #[Test]
    public function recordSpanAcceptsAnExplicitParent(): void
    {
        $tracer = $this->tracer();
        $tracer->startSpan('GET');
        $parent = SpanId::generate();

        $this->assertTrue($tracer->recordSpan('x', 1, 2, parentSpanId: $parent)?->parentSpanId?->equals($parent) ?? false);
    }

    #[Test]
    public function startSpanKeepsTheGivenAttributes(): void
    {
        $span = $this->tracer()->startSpan('x', attributes: Attributes::create(['k' => 'v']));

        $this->assertSame(['k' => 'v'], $span->getAttributes()->toArray());
    }

    #[Test]
    public function recordSpanKeepsTheGivenAttributes(): void
    {
        $tracer = $this->tracer();
        $tracer->startSpan('GET');

        $phase = $tracer->recordSpan('x', 1, 2, attributes: Attributes::create(['k' => 'v']), parentSpanId: $tracer->getRootSpan()->getSpanId());

        $this->assertSame(['k' => 'v'], $phase?->attributes->toArray());
    }

    #[Test]
    public function aLateProcessorOnlySeesLaterSpans(): void
    {
        $tracer = $this->tracer();
        $tracer->startSpan('GET');
        $tracer->recordSpan('early', 1, 2, parentSpanId: $tracer->getRootSpan()->getSpanId());
        $late = new RecordingProcessor();
        $tracer->addSpanProcessor($late);
        $tracer->recordSpan('later', 3, 4, parentSpanId: $tracer->getRootSpan()->getSpanId());

        $this->assertSame(['later'], $this->names($late));
    }

    #[Test]
    public function aRetroactiveSpanWithoutAParentWaitsUnderTheRootUntilTheTracerEnds(): void
    {
        $tracer = $this->tracer();
        $root = $tracer->startSpan('GET');

        $this->assertNull($tracer->recordSpan('SELECT wp_options', 100, 200));
        $this->assertSame([], $this->processor->spans);

        $tracer->end();

        $this->assertSame(['SELECT wp_options', 'GET'], $this->names($this->processor));
        $this->assertTrue($this->processor->get('SELECT wp_options')?->parentSpanId?->equals($root->getSpanId()) ?? false);
    }

    #[Test]
    public function aRetroactiveSpanWaitsWhenTheRootWasEndedDirectly(): void
    {
        $tracer = $this->tracer();
        $root = $tracer->startSpan('GET');
        $root->end();

        $this->assertNull($tracer->recordSpan('SELECT wp_options', 100, 200));
        $tracer->end();

        $this->assertTrue($this->processor->get('SELECT wp_options')?->parentSpanId?->equals($root->getSpanId()) ?? false);
    }

    #[Test]
    public function aRetroactiveSpanUnderAWorkSpanWaitsUntilTheWorkSpanEnds(): void
    {
        $tracer = $this->tracer();
        $tracer->startSpan('GET', startEpochNanos: 0);
        $work = $tracer->startSpan('cron.wp_version_check', startEpochNanos: 50);

        $this->assertNull($tracer->recordSpan('SELECT wp_options', 100, 200, SpanKind::Client));
        $this->assertSame([], $this->processor->spans);

        $work->end();

        $this->assertSame(['SELECT wp_options', 'cron.wp_version_check'], $this->names($this->processor));
        $span = $this->processor->get('SELECT wp_options');
        $this->assertInstanceOf(SpanData::class, $span);
        $this->assertTrue($span->parentSpanId?->equals($work->getSpanId()) ?? false);
        $this->assertSame(SpanKind::Client, $span->kind);
    }

    #[Test]
    public function aRecordedSpanAdoptsTheWaitingSpansInsideItsWindowAndIsDispatchedAfterThem(): void
    {
        $tracer = $this->tracer();
        $root = $tracer->startSpan('GET');
        $tracer->recordSpan('SELECT wp_options', 110, 120);

        $phase = $tracer->recordSpan('wp.init', 100, 200, parentSpanId: $root->getSpanId());

        $this->assertInstanceOf(SpanData::class, $phase);
        $this->assertSame(['SELECT wp_options', 'wp.init'], $this->names($this->processor));
        $this->assertTrue($this->processor->get('SELECT wp_options')?->parentSpanId?->equals($phase->spanId) ?? false);
    }

    #[Test]
    public function anAdoptedSpanKeepsEverythingButItsParent(): void
    {
        $tracer = $this->tracer();
        $root = $tracer->startSpan('GET');
        $tracer->recordSpan('POST', 110, 120, SpanKind::Client, Attributes::create(['url.full' => 'https://x.test/', 'http.response.status_code' => 500]), status: StatusData::error('Internal Server Error'));

        $phase = $tracer->recordSpan('wp.init', 100, 200, parentSpanId: $root->getSpanId());

        $this->assertInstanceOf(SpanData::class, $phase);
        $span = $this->processor->get('POST');
        $this->assertInstanceOf(SpanData::class, $span);
        $this->assertTrue($span->parentSpanId?->equals($phase->spanId) ?? false);
        $this->assertTrue($span->traceId->equals($tracer->getTraceId()));
        $this->assertFalse($span->spanId->equals($phase->spanId));
        $this->assertSame(SpanKind::Client, $span->kind);
        $this->assertSame([110, 120], [$span->startEpochNanos, $span->endEpochNanos]);
        $this->assertSame(['url.full' => 'https://x.test/', 'http.response.status_code' => 500], $span->attributes->toArray());
        $this->assertSame([StatusCode::Error, 'Internal Server Error'], [$span->status->code, $span->status->description]);
        $this->assertSame([], $span->events);
    }

    #[Test]
    public function adoptionBoundsAreInclusive(): void
    {
        $tracer = $this->tracer();
        $root = $tracer->startSpan('GET');
        $tracer->recordSpan('SELECT wp_options', 100, 200);

        $phase = $tracer->recordSpan('wp.init', 100, 200, parentSpanId: $root->getSpanId());

        $this->assertInstanceOf(SpanData::class, $phase);
        $this->assertTrue($this->processor->get('SELECT wp_options')?->parentSpanId?->equals($phase->spanId) ?? false);
    }

    #[Test]
    public function aPartialOverlapIsNotAdopted(): void
    {
        $tracer = $this->tracer();
        $root = $tracer->startSpan('GET');
        $tracer->recordSpan('SELECT wp_options', 90, 120);

        $tracer->recordSpan('wp.init', 100, 200, parentSpanId: $root->getSpanId());
        $tracer->end();

        $this->assertTrue($this->processor->get('SELECT wp_options')?->parentSpanId?->equals($root->getSpanId()) ?? false);
    }

    #[Test]
    public function theSmallestContainerWins(): void
    {
        $tracer = $this->tracer();
        $root = $tracer->startSpan('GET');
        $tracer->recordSpan('SELECT wp_woocommerce_sessions', 110, 120);
        $this->assertNull($tracer->recordSpan('woocommerce/woocommerce.php', 100, 150));

        $plugins = $tracer->recordSpan('wp.plugins', 50, 300, parentSpanId: $root->getSpanId());

        $this->assertInstanceOf(SpanData::class, $plugins);
        $plugin = $this->processor->get('woocommerce/woocommerce.php');
        $this->assertInstanceOf(SpanData::class, $plugin);
        $this->assertSame(['SELECT wp_woocommerce_sessions', 'woocommerce/woocommerce.php', 'wp.plugins'], $this->names($this->processor));
        $this->assertTrue($this->processor->get('SELECT wp_woocommerce_sessions')?->parentSpanId?->equals($plugin->spanId) ?? false);
        $this->assertTrue($plugin->parentSpanId?->equals($plugins->spanId) ?? false);
    }

    #[Test]
    public function aWaitingSpanEndingAfterTheWindowDoesNotStopTheScan(): void
    {
        // Kept sorted by end: "outside" (end 300) is the most recent, "inside" (end 150) sits before it.
        $tracer = $this->tracer();
        $root = $tracer->startSpan('GET');
        $tracer->recordSpan('outside', 100, 300);
        $tracer->recordSpan('inside', 100, 150);

        $phase = $tracer->recordSpan('wp.init', 100, 200, parentSpanId: $root->getSpanId());
        $tracer->end();

        $this->assertInstanceOf(SpanData::class, $phase);
        $this->assertTrue($this->processor->get('inside')?->parentSpanId?->equals($phase->spanId) ?? false);
        $this->assertTrue($this->processor->get('outside')?->parentSpanId?->equals($root->getSpanId()) ?? false);
    }

    #[Test]
    public function adoptionDeliversTheWholeBatchToTheProcessorsAfterAThrowingOne(): void
    {
        $tracer = $this->tracer(first: $this->throwingProcessor('processor failure'));
        $root = $tracer->startSpan('GET');
        $tracer->recordSpan('SELECT a', 110, 120);
        $tracer->recordSpan('SELECT b', 130, 140);

        $thrown = $this->catching(static fn (): ?SpanData => $tracer->recordSpan('wp.init', 100, 200, parentSpanId: $root->getSpanId()));

        $this->assertInstanceOf(\RuntimeException::class, $thrown);
        $this->assertSame(['SELECT a', 'SELECT b', 'wp.init'], $this->names($this->processor));
        // The adopted spans left the waiting list before the dispatch: the end does not deliver them twice.
        $this->endCatching($tracer);
        $this->assertSame(['SELECT a', 'SELECT b', 'wp.init', 'GET'], $this->names($this->processor));
    }

    #[Test]
    public function endDeliversTheWaitingSpansAndClosesTheStackWhenAProcessorThrows(): void
    {
        $tracer = $this->tracer(first: new class () implements SpanProcessorInterface {
            public function onEnd(SpanData $span): void
            {
                throw new \RuntimeException($span->name);
            }

            public function forceFlush(): void
            {
            }
        });
        $tracer->startSpan('GET');
        $tracer->recordSpan('SELECT a', 110, 120);

        $thrown = $this->endCatching($tracer);

        // The flush runs first: its failure wins over the stack's.
        $this->assertInstanceOf(\RuntimeException::class, $thrown);
        $this->assertSame('SELECT a', $thrown->getMessage());
        $this->assertSame(['SELECT a', 'GET'], $this->names($this->processor));
        $this->assertTrue($tracer->hasEnded());
    }

    #[Test]
    public function aSpanRecordedOutOfEndOrderWaitsInEndOrder(): void
    {
        $tracer = $this->tracer();
        $root = $tracer->startSpan('GET');
        $tracer->recordSpan('late-end', 150, 300);
        $tracer->recordSpan('early-end', 50, 60);

        $container = $tracer->recordSpan('container', 140, 310, parentSpanId: $root->getSpanId());
        $tracer->end();

        $this->assertInstanceOf(SpanData::class, $container);
        $this->assertTrue($this->processor->get('late-end')?->parentSpanId?->equals($container->spanId) ?? false);
        $this->assertTrue($this->processor->get('early-end')?->parentSpanId?->equals($root->getSpanId()) ?? false);
    }

    #[Test]
    public function aSpanEndingBeforeSeveralWaitingOnesKeepsThemAll(): void
    {
        $tracer = $this->tracer();
        $tracer->startSpan('GET');
        $tracer->recordSpan('a', 100, 110);
        $tracer->recordSpan('b', 120, 130);
        $tracer->recordSpan('c', 140, 150);
        $tracer->recordSpan('early', 50, 60);

        $tracer->end();

        $this->assertSame(['early', 'a', 'b', 'c', 'GET'], $this->names($this->processor));
    }

    #[Test]
    public function theFirstFailureOfAnAdoptedBatchIsRethrown(): void
    {
        $tracer = $this->tracer(first: new class () implements SpanProcessorInterface {
            public function onEnd(SpanData $span): void
            {
                throw new \RuntimeException($span->name);
            }

            public function forceFlush(): void
            {
            }
        });
        $root = $tracer->startSpan('GET');
        $tracer->recordSpan('SELECT a', 110, 120);
        $tracer->recordSpan('SELECT b', 130, 140);

        $thrown = $this->catching(static fn (): ?SpanData => $tracer->recordSpan('wp.init', 100, 200, parentSpanId: $root->getSpanId()));

        $this->assertInstanceOf(\RuntimeException::class, $thrown);
        $this->assertSame('SELECT a', $thrown->getMessage());
        $this->assertSame(['SELECT a', 'SELECT b', 'wp.init'], $this->names($this->processor));
    }

    #[Test]
    public function anInstantSpanAtTheStartOfTheWindowIsAdopted(): void
    {
        $tracer = $this->tracer();
        $root = $tracer->startSpan('GET');
        $tracer->recordSpan('instant', 100, 100);

        $phase = $tracer->recordSpan('wp.init', 100, 200, parentSpanId: $root->getSpanId());

        $this->assertInstanceOf(SpanData::class, $phase);
        $this->assertTrue($this->processor->get('instant')?->parentSpanId?->equals($phase->spanId) ?? false);
    }

    #[Test]
    public function waitingSpansEndingTogetherKeepTheirRecordingOrder(): void
    {
        $tracer = $this->tracer();
        $tracer->startSpan('GET');
        $tracer->recordSpan('a', 100, 150);
        $tracer->recordSpan('b', 120, 150);

        $tracer->end();

        $this->assertSame(['a', 'b', 'GET'], $this->names($this->processor));
    }

    #[Test]
    public function aSpanLeftWaitingByAnAdoptionIsStillScannedAndDelivered(): void
    {
        $tracer = $this->tracer();
        $root = $tracer->startSpan('GET');
        $tracer->recordSpan('kept', 90, 150);
        $tracer->recordSpan('inside', 110, 120);
        $phase = $tracer->recordSpan('wp.init', 100, 200, parentSpanId: $root->getSpanId());

        $this->assertNull($tracer->recordSpan('next', 400, 500));
        $tracer->end();

        $this->assertInstanceOf(SpanData::class, $phase);
        $this->assertSame(['inside', 'wp.init', 'kept', 'next', 'GET'], $this->names($this->processor));
        $this->assertTrue($this->processor->get('inside')?->parentSpanId?->equals($phase->spanId) ?? false);
        $this->assertTrue($this->processor->get('kept')?->parentSpanId?->equals($root->getSpanId()) ?? false);
        $this->assertTrue($this->processor->get('next')?->parentSpanId?->equals($root->getSpanId()) ?? false);
    }

    #[Test]
    public function aSpanRecordedUnderAWorkSpanAdoptsTheSpansWaitingUnderIt(): void
    {
        $tracer = $this->tracer();
        $tracer->startSpan('GET', startEpochNanos: 0);
        $dispatch = $tracer->startSpan('wp.rest.dispatch', startEpochNanos: 100);
        $tracer->recordSpan('SELECT wp_posts', 110, 120);

        $this->assertNull($tracer->recordSpan('wp.content', 100, 150), 'an adopter under a work span keeps waiting');
        $dispatch->end();

        $this->assertSame(['SELECT wp_posts', 'wp.content', 'wp.rest.dispatch'], $this->names($this->processor));
        $content = $this->processor->get('wp.content');
        $this->assertInstanceOf(SpanData::class, $content);
        $this->assertTrue($this->processor->get('SELECT wp_posts')?->parentSpanId?->equals($content->spanId) ?? false);
        $this->assertTrue($content->parentSpanId?->equals($dispatch->getSpanId()) ?? false);
    }

    #[Test]
    public function aSpanUnderAWorkSpanDoesNotAdoptTheSpansWaitingUnderTheRoot(): void
    {
        $tracer = $this->tracer();
        $root = $tracer->startSpan('GET', startEpochNanos: 0);
        $tracer->recordSpan('SELECT wp_options', 110, 120);
        $dispatch = $tracer->startSpan('wp.rest.dispatch', startEpochNanos: 100);

        $tracer->recordSpan('wp.content', 100, 150);
        $dispatch->end();
        $tracer->end();

        $this->assertTrue($this->processor->get('SELECT wp_options')?->parentSpanId?->equals($root->getSpanId()) ?? false, 'it waits under another parent');
        $this->assertTrue($this->processor->get('wp.content')?->parentSpanId?->equals($dispatch->getSpanId()) ?? false);
    }

    #[Test]
    public function aPhaseRecordedUnderTheRootLeavesTheSpansWaitingUnderAWorkSpan(): void
    {
        $tracer = $this->tracer();
        $root = $tracer->startSpan('GET', startEpochNanos: 0);
        $cron = $tracer->startSpan('cron.wp_version_check', startEpochNanos: 100);
        $tracer->recordSpan('SELECT wp_options', 110, 120);

        $tracer->recordSpan('wp.init', 100, 200, parentSpanId: $root->getSpanId());
        $cron->end();

        $this->assertSame(['wp.init', 'SELECT wp_options', 'cron.wp_version_check'], $this->names($this->processor));
        $this->assertTrue($this->processor->get('SELECT wp_options')?->parentSpanId?->equals($cron->getSpanId()) ?? false);
    }

    #[Test]
    public function aSpanWithAnExplicitParentAdoptsTheSpansWaitingUnderThatParent(): void
    {
        $tracer = $this->tracer();
        $tracer->startSpan('GET', startEpochNanos: 0);
        $cron = $tracer->startSpan('cron.wp_version_check', startEpochNanos: 100);
        $tracer->recordSpan('SELECT wp_options', 110, 120);

        $span = $tracer->recordSpan('wp_version_check', 100, 200, parentSpanId: $cron->getSpanId());

        $this->assertInstanceOf(SpanData::class, $span, 'an explicit parent: dispatched at once');
        $this->assertSame(['SELECT wp_options', 'wp_version_check'], $this->names($this->processor));
        $this->assertTrue($this->processor->get('SELECT wp_options')?->parentSpanId?->equals($span->spanId) ?? false);
    }

    #[Test]
    public function theRootEndedDirectlyDispatchesTheSpansWaitingUnderItBeforeItself(): void
    {
        $tracer = $this->tracer();
        $root = $tracer->startSpan('GET');
        $tracer->recordSpan('SELECT wp_options', 100, 200);

        $root->end();

        $this->assertSame(['SELECT wp_options', 'GET'], $this->names($this->processor));
        $this->assertTrue($this->processor->get('SELECT wp_options')?->parentSpanId?->equals($root->getSpanId()) ?? false);
    }

    #[Test]
    public function endDispatchesWhatWaitsUnderTheRootThenWhatWaitsUnderEachOpenSpanBeforeIt(): void
    {
        $tracer = $this->tracer();
        $tracer->startSpan('GET', startEpochNanos: 0);
        $tracer->recordSpan('SELECT root', 10, 20);
        $cli = $tracer->startSpan('wp.cli', startEpochNanos: 25);
        $tracer->recordSpan('SELECT cli', 30, 40);

        $tracer->end();

        $this->assertSame(['SELECT root', 'SELECT cli', 'wp.cli', 'GET'], $this->names($this->processor));
        $this->assertTrue($this->processor->get('SELECT cli')?->parentSpanId?->equals($cli->getSpanId()) ?? false);
    }

    #[Test]
    public function aWorkSpanEndedOutOfOrderTakesItsWaitingSpansWithIt(): void
    {
        $tracer = $this->tracer();
        $tracer->startSpan('GET', startEpochNanos: 0);
        $outer = $tracer->startSpan('cron.outer', startEpochNanos: 100);
        $tracer->recordSpan('SELECT a', 100, 110);
        $inner = $tracer->startSpan('cron.inner', startEpochNanos: 115);
        $tracer->recordSpan('SELECT b', 120, 130);

        $outer->end();
        $this->assertSame(['SELECT a', 'cron.outer'], $this->names($this->processor), 'the inner span keeps its own');
        $tracer->recordSpan('SELECT c', 140, 150);
        $tracer->end();

        $this->assertSame(['SELECT a', 'cron.outer', 'SELECT b', 'SELECT c', 'cron.inner', 'GET'], $this->names($this->processor));
        $this->assertTrue($this->processor->get('SELECT a')?->parentSpanId?->equals($outer->getSpanId()) ?? false);
        $this->assertTrue($this->processor->get('SELECT c')?->parentSpanId?->equals($inner->getSpanId()) ?? false);
    }

    #[Test]
    public function aSpanThatEndsDeliversItsWaitingSpansAndItselfAfterAThrowingProcessor(): void
    {
        $tracer = $this->tracer(first: $this->throwingProcessor('processor failure'));
        $root = $tracer->startSpan('GET', startEpochNanos: 0);
        $cron = $tracer->startSpan('cron.wp_version_check', startEpochNanos: 100);
        $tracer->recordSpan('SELECT a', 110, 120);
        $tracer->recordSpan('SELECT b', 130, 140);

        $thrown = $this->catching($cron->end(...));

        $this->assertInstanceOf(\RuntimeException::class, $thrown);
        $this->assertSame('processor failure', $thrown->getMessage());
        $this->assertSame(['SELECT a', 'SELECT b', 'cron.wp_version_check'], $this->names($this->processor));
        $this->assertFalse($cron->isRecording());
        $this->assertSame($root, $tracer->getCurrentSpan());
        // The batch left its list before the dispatch: the end does not deliver it twice.
        $this->endCatching($tracer);
        $this->assertSame(['SELECT a', 'SELECT b', 'cron.wp_version_check', 'GET'], $this->names($this->processor));
    }

    #[Test]
    public function theFirstFailureOfAFlushedBatchIsRethrown(): void
    {
        $tracer = $this->tracer(first: new class () implements SpanProcessorInterface {
            public function onEnd(SpanData $span): void
            {
                throw new \RuntimeException($span->name);
            }

            public function forceFlush(): void
            {
            }
        });
        $tracer->startSpan('GET', startEpochNanos: 0);
        $cron = $tracer->startSpan('cron.wp_version_check', startEpochNanos: 100);
        $tracer->recordSpan('SELECT a', 110, 120);

        $thrown = $this->catching($cron->end(...));

        $this->assertInstanceOf(\RuntimeException::class, $thrown);
        $this->assertSame('SELECT a', $thrown->getMessage());
        $this->assertSame(['SELECT a', 'cron.wp_version_check'], $this->names($this->processor), 'the batch goes on after the throw');
    }

    #[Test]
    public function recordSpanKeepsTheGivenStatus(): void
    {
        $tracer = $this->tracer();
        $root = $tracer->startSpan('GET');

        $span = $tracer->recordSpan('SELECT a', 1, 2, SpanKind::Client, null, $root->getSpanId(), StatusData::error());

        $this->assertSame(StatusCode::Error, $span?->status->code);
    }

    /** @return list<SpanEvent> an exception event carrying its captured error, then an ordinary one */
    private function events(): array
    {
        return [
            new SpanEvent('exception', 115, Attributes::create(['retry' => 2]), new ExceptionData('RuntimeException', 'boom', [new Frame('pay', 'wp-content/plugins/shop/shop.php', 12, 'Shop\Cart', '->')])),
            new SpanEvent('retry', 118, Attributes::create()),
        ];
    }

    #[Test]
    public function recordSpanKeepsTheGivenEvents(): void
    {
        $tracer = $this->tracer();
        $root = $tracer->startSpan('GET');
        $events = $this->events();

        $with = $tracer->recordSpan('checkout', 110, 120, parentSpanId: $root->getSpanId(), events: $events);
        $without = $tracer->recordSpan('cart', 130, 140, parentSpanId: $root->getSpanId());

        $this->assertSame($events, $with?->events);
        $this->assertSame([], $without?->events);
    }

    #[Test]
    public function aWaitingSpanKeepsItsEventsThroughAdoption(): void
    {
        $tracer = $this->tracer();
        $root = $tracer->startSpan('GET');
        $events = $this->events();
        $this->assertNull($tracer->recordSpan('checkout', 110, 120, events: $events), 'it waits under the root');

        $phase = $tracer->recordSpan('wp.init', 100, 200, parentSpanId: $root->getSpanId());

        $this->assertInstanceOf(SpanData::class, $phase);
        $span = $this->processor->get('checkout');
        $this->assertInstanceOf(SpanData::class, $span);
        $this->assertTrue($span->parentSpanId?->equals($phase->spanId) ?? false, 'adopted by the phase');
        $this->assertSame($events, $span->events);
    }

    #[Test]
    public function aWaitingSpanKeepsItsEventsUntilItsParentEnds(): void
    {
        $tracer = $this->tracer();
        $tracer->startSpan('GET');
        $events = $this->events();
        $tracer->recordSpan('checkout', 110, 120, events: $events);

        $tracer->end();

        $this->assertSame($events, $this->processor->get('checkout')?->events);
    }

    #[Test]
    public function recordSpanHandsTheInstrumentationScopeToTheProcessors(): void
    {
        $tracer = $this->tracer();
        $root = $tracer->startSpan('GET');
        $scope = new InstrumentationScope('Redis', '6.3.0');

        $with = $tracer->recordSpan('HGET', 110, 120, parentSpanId: $root->getSpanId(), instrumentationScope: $scope);
        $without = $tracer->recordSpan('cart', 130, 140, parentSpanId: $root->getSpanId());

        $this->assertSame($scope, $with?->instrumentationScope);
        $this->assertSame($scope, $this->processor->get('HGET')?->instrumentationScope);
        $cart = $this->processor->get('cart');
        $this->assertInstanceOf(SpanData::class, $cart);
        $this->assertNull($cart->instrumentationScope);
        $this->assertSame($cart, $without);
    }

    #[Test]
    public function aWaitingSpanKeepsItsInstrumentationScopeThroughAdoption(): void
    {
        $tracer = $this->tracer();
        $root = $tracer->startSpan('GET');
        $scope = new InstrumentationScope('Redis', '6.3.0');
        $this->assertNull($tracer->recordSpan('HGET', 110, 120, instrumentationScope: $scope), 'it waits under the root');

        $phase = $tracer->recordSpan('wp.init', 100, 200, parentSpanId: $root->getSpanId());

        $this->assertInstanceOf(SpanData::class, $phase);
        $this->assertNull($phase->instrumentationScope, 'the adopter keeps none');
        $span = $this->processor->get('HGET');
        $this->assertInstanceOf(SpanData::class, $span);
        $this->assertTrue($span->parentSpanId?->equals($phase->spanId) ?? false, 'adopted by the phase');
        $this->assertSame($scope, $span->instrumentationScope);
    }

    #[Test]
    public function aWaitingSpanKeepsItsInstrumentationScopeUntilItsParentEnds(): void
    {
        $tracer = $this->tracer();
        $tracer->startSpan('GET');
        $work = $tracer->startSpan('wp.rest.dispatch', SpanKind::Internal, 105);
        $scope = new InstrumentationScope('Redis');
        $tracer->recordSpan('HGET', 110, 120, instrumentationScope: $scope);

        $work->end(130);

        $span = $this->processor->get('HGET');
        $this->assertSame($scope, $span?->instrumentationScope);
        $this->assertTrue($span->parentSpanId?->equals($work->getSpanId()) ?? false);
    }

    #[Test]
    public function aLiveSpanHasNoInstrumentationScope(): void
    {
        $tracer = $this->tracer();
        $tracer->startSpan('GET')->end();

        $span = $this->processor->get('GET');
        $this->assertInstanceOf(SpanData::class, $span, 'the processor received the live span');
        $this->assertNull($span->instrumentationScope);
    }

    #[Test]
    public function getSpanProcessorsListsEveryProcessorInOrderOfAddition(): void
    {
        $tracer = $this->tracer();
        $late = new RecordingProcessor();
        $tracer->addSpanProcessor($late);

        $this->assertSame([$this->processor, $late], $tracer->getSpanProcessors());
    }

    #[Test]
    public function theRootSpanThrowsBeforeTheFirstSpan(): void
    {
        $this->expectException(LogicException::class);
        $this->tracer()->getRootSpan();
    }

    #[Test]
    public function theCurrentSpanThrowsBeforeTheFirstSpan(): void
    {
        $this->expectException(LogicException::class);
        $this->tracer()->getCurrentSpan();
    }

    #[Test]
    public function theSpanContextIsTheInnermostOpenSpansThenTheRootsOnceNoneIsOpen(): void
    {
        $tracer = $this->tracer(sampled: false);
        $root = $tracer->startSpan('GET', startEpochNanos: 0);
        $context = $tracer->getSpanContext();
        $this->assertTrue($context->traceId->equals($tracer->getTraceId()));
        $this->assertTrue($context->spanId->equals($root->getSpanId()));
        $this->assertFalse($context->sampled);

        $tracer->activate(SpanId::generate());
        $this->assertTrue($tracer->getSpanContext()->spanId->equals($root->getSpanId()), 'the activated id is no open span');
        $work = $tracer->startSpan('wp.rest.dispatch', startEpochNanos: 10);
        $this->assertTrue($tracer->getSpanContext()->spanId->equals($work->getSpanId()));
        $work->end(20);
        $this->assertTrue($tracer->getSpanContext()->spanId->equals($root->getSpanId()));

        $root->end(30);
        $this->assertTrue($tracer->getSpanContext()->spanId->equals($root->getSpanId()), 'the root ended directly');
        $tracer->end(40);
        $this->assertTrue($tracer->getSpanContext()->spanId->equals($root->getSpanId()), 'the tracer ended');
    }

    #[Test]
    public function theSpanContextCarriesTheSampledFlag(): void
    {
        $tracer = $this->tracer();
        $tracer->startSpan('GET', startEpochNanos: 0);

        $this->assertTrue($tracer->getSpanContext()->sampled);
    }

    #[Test]
    public function theTraceStateIsTheTracesAndEverySpanContextCarriesIt(): void
    {
        $state = TraceState::fromString('rojo=00f067aa0ba902b7,congo=t61rcWkgMzE');
        $tracer = new Tracer($this->clock, TraceId::generate(), true, SpanId::generate(), $state);
        $root = $tracer->startSpan('GET', startEpochNanos: 0);

        $this->assertSame($state, $tracer->getTraceState());
        $this->assertSame($state, $tracer->getSpanContext()->traceState);
        $tracer->startSpan('wp.rest.dispatch', startEpochNanos: 10);
        $this->assertSame($state, $tracer->getSpanContext()->traceState, 'an inner span carries it too');
        $tracer->getCurrentSpan()->end(20);
        $root->end(30);
        $tracer->end(40);
        $this->assertSame($state, $tracer->getSpanContext()->traceState, 'after the end');
    }

    #[Test]
    public function aTraceWithoutStateCarriesNone(): void
    {
        $tracer = $this->tracer(SpanId::generate());
        $tracer->startSpan('GET', startEpochNanos: 0);

        $this->assertNull($tracer->getTraceState());
        $this->assertNull($tracer->getSpanContext()->traceState);
    }

    #[Test]
    public function theSpanContextThrowsBeforeTheFirstSpan(): void
    {
        $this->expectException(LogicException::class);
        $this->tracer()->getSpanContext();
    }

    #[Test]
    public function samplingIsFixedAtConstruction(): void
    {
        $this->assertTrue($this->tracer()->isSampled());
        $this->assertFalse($this->tracer(sampled: false)->isSampled());
    }

    /** The name of the parent of the span of that name, among the spans delivered; null when it has none there. */
    private function parentName(string $name): ?string
    {
        $parent = $this->processor->get($name)?->parentSpanId;
        foreach ($this->processor->spans as $span) {
            if ($parent instanceof SpanId && $span->spanId->equals($parent)) {
                return $span->name;
            }
        }

        return null;
    }

    #[Test]
    public function aSpanStartedBeforeAWorkSpanAndEndedInsideItWaitsUnderTheRoot(): void
    {
        $tracer = $this->tracer();
        $tracer->startSpan('GET', startEpochNanos: 0);
        // A timer started on init and stopped inside a REST dispatch.
        $dispatch = $tracer->startSpan('wp.rest.dispatch', startEpochNanos: 100);

        $this->assertNull($tracer->recordSpan('timer', 50, 150));
        $this->assertNull($tracer->recordSpan('SELECT wp_posts', 120, 130));
        $dispatch->end(200);
        $tracer->end(300);

        $this->assertSame('GET', $this->parentName('timer'), 'not the top of the stack: the dispatch began after it');
        $this->assertSame('wp.rest.dispatch', $this->parentName('SELECT wp_posts'));
        $this->assertSame(['SELECT wp_posts', 'wp.rest.dispatch', 'timer', 'GET'], $this->names($this->processor), 'it waits under the root until the root ends');
    }

    #[Test]
    public function aSpanStartedInOneWorkSpanAndEndedInTheNextWaitsUnderTheRoot(): void
    {
        $tracer = $this->tracer();
        $tracer->startSpan('GET', startEpochNanos: 0);
        $first = $tracer->startSpan('cron.first', startEpochNanos: 100);
        $first->end(200);
        $tracer->startSpan('cron.second', startEpochNanos: 200);

        $tracer->recordSpan('timer', 150, 250);
        $tracer->end(300);

        $this->assertSame('GET', $this->parentName('timer'));
    }

    /** @return iterable<string, array{string}> */
    public static function laterLiveSpans(): iterable
    {
        yield 'the shutdown action' => ['wp.shutdown'];
        yield 'a WP-CLI command' => ['wp.cli'];
    }

    #[Test]
    #[DataProvider('laterLiveSpans')]
    public function aSpanEndedDuringALaterLiveSpanWaitsUnderTheRoot(string $live): void
    {
        $tracer = $this->tracer();
        $tracer->startSpan('GET', startEpochNanos: 0);
        // A timer started in a phase and stopped from a shutdown callback, or inside a WP-CLI command.
        $tracer->startSpan($live, startEpochNanos: 200);

        $tracer->recordSpan('timer', 100, 250);
        $tracer->recordSpan('inside', 220, 230);
        $tracer->end(300);

        $this->assertSame('GET', $this->parentName('timer'));
        $this->assertSame($live, $this->parentName('inside'));
    }

    #[Test]
    public function aSpanStartedAtTheVeryStartOfALiveSpanIsInsideIt(): void
    {
        $tracer = $this->tracer();
        $tracer->startSpan('GET', startEpochNanos: 0);
        $tracer->startSpan('cron.event', startEpochNanos: 100);

        $tracer->recordSpan('at the start', 100, 150);
        $tracer->recordSpan('just before', 99, 150);
        $tracer->end(300);

        $this->assertSame('cron.event', $this->parentName('at the start'));
        $this->assertSame('GET', $this->parentName('just before'));
    }

    #[Test]
    public function aSpanStartedBeforeTheRootWaitsUnderTheRoot(): void
    {
        $tracer = $this->tracer();
        $root = $tracer->startSpan('GET', startEpochNanos: 100);
        $tracer->startSpan('cron.event', startEpochNanos: 200);

        $this->assertNull($tracer->recordSpan('early', 50, 250));
        $tracer->end(300);

        $this->assertTrue($this->processor->get('early')?->parentSpanId?->equals($root->getSpanId()) ?? false);
    }

    #[Test]
    public function aSpanRecordedWithAnEmptyStackWaitsUnderTheRootWhateverItsStart(): void
    {
        $tracer = $this->tracer();
        $root = $tracer->startSpan('GET', startEpochNanos: 100);
        $root->end(200);

        $tracer->recordSpan('before', 50, 60);
        $tracer->recordSpan('after', 150, 160);
        $tracer->end(300);

        $this->assertTrue($this->processor->get('before')?->parentSpanId?->equals($root->getSpanId()) ?? false);
        $this->assertTrue($this->processor->get('after')?->parentSpanId?->equals($root->getSpanId()) ?? false);
    }

    #[Test]
    public function aSpanWaitingUnderAnOuterSpanIsAdoptedByALaterSpanResolvingToIt(): void
    {
        $tracer = $this->tracer();
        $tracer->startSpan('GET', startEpochNanos: 0);
        $outer = $tracer->startSpan('cron.outer', startEpochNanos: 100);
        $tracer->startSpan('wp.rest.dispatch', startEpochNanos: 200);

        $this->assertNull($tracer->recordSpan('inner timer', 150, 250));
        $this->assertNull($tracer->recordSpan('outer timer', 120, 260), 'it waits under the outer span');
        $this->assertSame(['inner timer'], $this->names($this->processor), 'adopted, so dispatched');
        // Ended out of order, before the dispatch: it takes its waiting spans with it.
        $outer->end(280);

        $this->assertSame(['inner timer', 'outer timer', 'cron.outer'], $this->names($this->processor));
        $this->assertSame('outer timer', $this->parentName('inner timer'));
        $this->assertSame('cron.outer', $this->parentName('outer timer'));
    }

    #[Test]
    public function aSpanWaitingUnderAnOuterSpanIsDispatchedWhenThatSpanEnds(): void
    {
        $tracer = $this->tracer();
        $tracer->startSpan('GET', startEpochNanos: 0);
        $outer = $tracer->startSpan('cron.outer', startEpochNanos: 100);
        $dispatch = $tracer->startSpan('wp.rest.dispatch', startEpochNanos: 200);

        $tracer->recordSpan('timer', 150, 250);
        $dispatch->end(260);
        $this->assertSame(['wp.rest.dispatch'], $this->names($this->processor), 'not the dispatch\'s');
        $outer->end(280);

        $this->assertSame(['wp.rest.dispatch', 'timer', 'cron.outer'], $this->names($this->processor));
        $this->assertSame('cron.outer', $this->parentName('timer'));
    }

    #[Test]
    public function theActivatedIdPlaysNoPartInTheDefaultParent(): void
    {
        $tracer = $this->tracer();
        $root = $tracer->startSpan('GET', startEpochNanos: 0);
        $tracer->activate(SpanId::generate());

        $tracer->recordSpan('SELECT wp_options', 50, 60);
        $tracer->end(300);

        $this->assertTrue($this->processor->get('SELECT wp_options')?->parentSpanId?->equals($root->getSpanId()) ?? false);
    }

    #[Test]
    public function onceTheRootEndedDirectlyTheOpenSpanAtTheBottomOfTheStackStillParents(): void
    {
        $tracer = $this->tracer();
        $root = $tracer->startSpan('GET', startEpochNanos: 0);
        $tracer->startSpan('wp.cli', startEpochNanos: 100);
        $root->end(150);

        $tracer->recordSpan('inside', 200, 250);
        $tracer->recordSpan('before', 50, 250);
        $tracer->end(300);

        $this->assertSame('wp.cli', $this->parentName('inside'));
        $this->assertTrue($this->processor->get('before')?->parentSpanId?->equals($root->getSpanId()) ?? false);
    }
}
