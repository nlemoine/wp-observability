<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Collector;

use n5s\WpObservability\Clock\ClockInterface;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\BacktraceFactory;
use n5s\WpObservability\Collector\CustomCollector;
use n5s\WpObservability\Collector\OverviewCollector;
use n5s\WpObservability\Phase\Mark;
use n5s\WpObservability\Phase\Marks;
use n5s\WpObservability\Tests\Support\RecordingHooks;
use n5s\WpObservability\Tests\Support\RecordingProcessor;
use n5s\WpObservability\Tests\Support\SensitiveAttributes;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\ExceptionData;
use n5s\WpObservability\Trace\InstrumentationScope;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanEvent;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\SpanProcessorInterface;
use n5s\WpObservability\Trace\SpansLimit;
use n5s\WpObservability\Trace\StatusCode;
use n5s\WpObservability\Trace\StatusData;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Windows are given in milliseconds after T0. A span is recorded with no frame unless a test gives some or lets the
 * collector read them: read from a test, they would end in PHPUnit, since a test is package infrastructure. The
 * directories a caller is classified by live in a temporary directory, outside ABSPATH, so the suite runs with and
 * without WordPress; a test changes them between two spans to tell a call site worked out from one that was kept.
 */
final class CustomCollectorTest extends TestCase
{
    private const int T0 = 10_000_000_000;

    private const int MS = 1_000_000;

    private const array GLOBALS = ['wp_theme_directories', 'wp_plugin_paths'];

    /**
     * Code that records spans, as a theme file: checkout() on line 8 and refund() on line 13 call the collector, sync()
     * on line 18 goes through the function declared on line 3.
     */
    private const string CALL_SITES = <<<'PHP'
        <?php

        function %1$s(\n5s\WpObservability\Collector\CustomCollector $collector, array $arguments): void { $collector->record(...$arguments); }

        return new class () {
            public function checkout(\n5s\WpObservability\Collector\CustomCollector $collector, array $arguments): void
            {
                $collector->record(...$arguments);
            }

            public function refund(\n5s\WpObservability\Collector\CustomCollector $collector, array $arguments): void
            {
                $collector->record(...$arguments);
            }

            public function sync(\n5s\WpObservability\Collector\CustomCollector $collector, array $arguments): void
            {
                \%1$s($collector, $arguments);
            }
        };

        PHP;

    private TestClock $clock;

    private RecordingProcessor $processor;

    private Tracer $tracer;

    private Marks $marks;

    private string $dir;

    /** The function the call sites declare, under a name of its own in each test. */
    private string $helper;

    /** @var array<string, mixed> */
    private array $globals = [];

    protected function setUp(): void
    {
        $this->clock = new TestClock(self::T0);
        $this->processor = new RecordingProcessor();
        $this->tracer = new Tracer($this->clock, TraceId::generate(), true);
        $this->tracer->addSpanProcessor($this->processor);
        $this->tracer->startSpan('GET', SpanKind::Server, 9_000_000_000);
        $this->marks = new Marks();
        foreach (self::GLOBALS as $name) {
            if (\array_key_exists($name, $GLOBALS)) {
                $this->globals[$name] = $GLOBALS[$name];
            }
            // Under the Mantle bootstrap the real ones: no theme root and no alias, until a test registers one.
            unset($GLOBALS[$name]);
        }
        $this->dir = \realpath(\sys_get_temp_dir()) . '/wpobs-custom-' . \bin2hex(\random_bytes(4));
        $this->helper = 'wpobs_custom_helper_' . \bin2hex(\random_bytes(4));
        \mkdir($this->dir . '/themes/my-theme', 0777, true); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- a test's temporary directory, not a WordPress file.
    }

    protected function tearDown(): void
    {
        foreach (self::GLOBALS as $name) {
            unset($GLOBALS[$name]);
            if (\array_key_exists($name, $this->globals)) {
                $GLOBALS[$name] = $this->globals[$name];
            }
        }
        foreach (\glob($this->dir . '/themes/my-theme/*') ?: [] as $file) {
            \unlink($file); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- a test's temporary directory, not a WordPress file.
        }
        foreach (['/themes/my-theme', '/themes', ''] as $dir) {
            \rmdir($this->dir . $dir); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- a test's temporary directory, not a WordPress file.
        }
    }

    private function collector(?SpansLimit $limit = null): CustomCollector
    {
        $collector = new CustomCollector($this->marks, $this->clock, $limit ?? new SpansLimit(), new BacktraceFactory());
        $collector->register($this->tracer);

        return $collector;
    }

    /**
     * The arguments of a custom span named checkout over [$start, $end], with no frame; $arguments replace them.
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function arguments(int $start, int $end, array $arguments = []): array
    {
        return [
            'type' => 'custom',
            'name' => 'checkout',
            'startEpochNanos' => self::T0 + $start * self::MS,
            'endEpochNanos' => self::T0 + $end * self::MS,
            'frames' => [],
            ...$arguments,
        ];
    }

    private function record(CustomCollector $collector, int $start, int $end, mixed ...$arguments): void
    {
        $collector->record(...$this->arguments($start, $end, $arguments));
    }

    /**
     * The two frames a call made at $file:$line inside $function gives the entry that reads them.
     *
     * @return list<array{function: string, class?: string, type?: string, file?: string, line?: int}>
     */
    private function frames(string $file, int $line = 12, string $function = 'my_theme_checkout'): array
    {
        return [
            ['function' => 'trace', 'class' => 'n5s\WpObservability\Observability', 'type' => '->', 'file' => $file, 'line' => $line],
            ['function' => $function, 'file' => '/srv/www/wp-includes/class-wp-hook.php', 'line' => 324],
        ];
    }

    /** The theme file the call sites live in; a frame of it need not exist. */
    private function file(): string
    {
        return $this->dir . '/themes/my-theme/functions.php';
    }

    /** From now on the temporary directory holds a theme root: its files belong to the theme my-theme. */
    private function registerThemeRoot(): void
    {
        $GLOBALS['wp_theme_directories'] = [$this->dir . '/themes'];
    }

    /** The plugins have loaded: from now on a call site keeps its attributes. */
    private function loadPlugins(): void
    {
        $this->marks->record(Mark::end('plugins_loaded')->name, self::T0);
    }

    /** @return object the call sites, written as the theme file and included */
    private function callSites(): object
    {
        \file_put_contents($this->file(), \sprintf(self::CALL_SITES, $this->helper)); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a test's temporary directory, not a WordPress file.
        $sites = include $this->file();
        $this->assertIsObject($sites);

        return $sites;
    }

    /**
     * Every span but the root, once the tracer has ended: its name, its parent's name, its start and its end in
     * milliseconds after T0; by start, the outer one first.
     *
     * @return list<array{string, string, int, int}>
     */
    private function spans(): array
    {
        $this->tracer->end();
        $names = [];
        foreach ($this->processor->spans as $span) {
            $names[$span->spanId->toString()] = $span->name;
        }
        $spans = [];
        foreach ($this->processor->spans as $span) {
            if (!$span->parentSpanId instanceof SpanId) {
                continue;
            }
            $spans[] = [
                $span->name,
                $names[$span->parentSpanId->toString()] ?? '',
                \intdiv($span->startEpochNanos - self::T0, self::MS),
                \intdiv($span->endEpochNanos - self::T0, self::MS),
            ];
        }
        \usort($spans, static fn (array $a, array $b): int => [$a[2], $b[3]] <=> [$b[2], $a[3]]);

        return $spans;
    }

    /** The span of that name, once the tracer has ended. */
    private function span(string $name = 'checkout'): SpanData
    {
        $this->tracer->end();
        $span = $this->processor->get($name);
        $this->assertInstanceOf(SpanData::class, $span, $name);

        return $span;
    }

    /** @return array<string, mixed> the attributes of the span of that name, once the tracer has ended */
    private function attributes(string $name = 'checkout'): array
    {
        return $this->span($name)->attributes->toArray();
    }

    /**
     * The attributes of a call made in the theme file, on $line inside $function.
     *
     * @return array<string, int|string>
     */
    private function code(int $line = 12, string $function = 'my_theme_checkout'): array
    {
        return ['code.function.name' => $function, 'code.file.path' => $this->file(), 'code.line.number' => $line];
    }

    /** @return array<string, string> */
    private function theme(): array
    {
        return ['wp.component.type' => 'theme', 'wp.component.name' => 'my-theme'];
    }

    #[Test]
    public function aSpanIsRecordedWithItsNameItsWindowItsKindAndTheCallersAttributes(): void
    {
        $collector = $this->collector();

        $this->record($collector, 1, 4, kind: SpanKind::Client, attributes: ['order.id' => 7, 'order.items' => ['a', 'b']]);
        $this->record($collector, 5, 6, name: 'refund');

        $this->assertSame([['checkout', 'GET', 1, 4], ['refund', 'GET', 5, 6]], $this->spans());
        $this->assertSame(SpanKind::Client, $this->span()->kind);
        $this->assertSame(['order.id' => 7, 'order.items' => ['a', 'b']], $this->attributes());
        $this->assertSame(StatusCode::Unset, $this->span()->status->code);
        $this->assertSame([], $this->span()->events);
        $this->assertSame(SpanKind::Internal, $this->span('refund')->kind);
        $this->assertSame([], $this->attributes('refund'));
    }

    #[Test]
    public function itRegistersNothingButTheTracer(): void
    {
        $collector = new CustomCollector($this->marks, $this->clock, new SpansLimit(), new BacktraceFactory());

        $this->record($collector, 1, 2);
        $collector->register($this->tracer);
        $this->record($collector, 3, 4);

        $this->assertSame([['checkout', 'GET', 3, 4]], $this->spans(), 'before it has a tracer it records nothing');
    }

    #[Test]
    public function aSpanAskedForBeforeTheCollectorIsRegisteredTakesNoPlace(): void
    {
        $limit = new SpansLimit(0);
        $collector = new CustomCollector($this->marks, $this->clock, $limit, new BacktraceFactory());

        $this->record($collector, 1, 2);

        $this->assertSame([], $limit->getDroppedCounts());
    }

    #[Test]
    public function nothingIsRecordedOnceTheTracerHasEnded(): void
    {
        $limit = new SpansLimit(0);
        $collector = $this->collector($limit);
        $this->tracer->end();

        $this->record($collector, 1, 2);

        $this->assertSame([], $this->spans());
        $this->assertSame([], $limit->getDroppedCounts(), 'it asked for no place');
    }

    #[Test]
    public function nothingIsRecordedWhileTheTracerEndsItsOpenSpans(): void
    {
        // A consumer asks for a span when a work span reaches it, as the tracer ends: the root still records then,
        // and the tracer would throw.
        $limit = new SpansLimit(0);
        $collector = $this->collector($limit);
        $this->tracer->startSpan('wp.shutdown', startEpochNanos: self::T0);
        $this->tracer->addSpanProcessor(new readonly class ($collector, $this->arguments(1, 2)) implements SpanProcessorInterface {
            /** @param array<string, mixed> $arguments */
            public function __construct(
                private CustomCollector $collector,
                private array $arguments,
            ) {
            }

            public function onEnd(SpanData $span): void
            {
                $this->collector->record(...$this->arguments);
            }

            public function forceFlush(): void
            {
            }
        });

        $this->tracer->end();

        $this->assertSame([['wp.shutdown', 'GET', 0, 0]], $this->spans());
        $this->assertSame([], $limit->getDroppedCounts(), 'it asked for no place');
    }

    #[Test]
    public function nothingIsRecordedOnceTheRootHasStoppedRecording(): void
    {
        // An integrator ended the root directly: the tracer has not ended, and would take the span.
        $limit = new SpansLimit(0);
        $collector = $this->collector($limit);
        $this->tracer->getRootSpan()->end();

        $this->record($collector, 1, 2);

        $this->assertFalse($this->tracer->hasEnded());
        $this->assertSame([], $this->spans());
        $this->assertSame([], $limit->getDroppedCounts(), 'it asked for no place');
    }

    #[Test]
    public function anEmptyNameIsRefusedBeforeAnyPlaceIsTaken(): void
    {
        $limit = new SpansLimit(1);
        $collector = $this->collector($limit);

        $this->record($collector, 1, 2, name: '');
        $this->record($collector, 3, 4);

        $this->assertSame([['checkout', 'GET', 3, 4]], $this->spans(), 'the only place was still free');
        $this->assertSame([], $limit->getDroppedCounts());
    }

    #[Test]
    public function aWindowThatEndsBeforeItStartsIsRefusedBeforeAnyPlaceIsTaken(): void
    {
        $limit = new SpansLimit(2);
        $collector = $this->collector($limit);

        $this->record($collector, 2, 1);
        $collector->record('custom', 'instant', self::T0 + 3 * self::MS, self::T0 + 3 * self::MS, frames: []);
        $collector->record('custom', 'backwards', self::T0 + 3 * self::MS, self::T0 + 3 * self::MS - 1, frames: []);
        $this->record($collector, 5, 6);

        $this->assertSame([['instant', 'GET', 3, 3], ['checkout', 'GET', 5, 6]], $this->spans(), 'a window may be empty, not inverted');
        $this->assertSame([], $limit->getDroppedCounts());
    }

    #[Test]
    public function eachTypeHasItsOwnMinimumAndItsOwnCount(): void
    {
        // The defaults of the bootstrap: a custom span is kept whatever its duration, an otel one from 1 ms.
        $limit = new SpansLimit(10, ['custom' => 0, 'otel' => self::MS]);
        $collector = $this->collector($limit);

        $this->record($collector, 1, 1, name: 'custom instant');
        $collector->record('otel', 'otel under', self::T0 + 2 * self::MS, self::T0 + 3 * self::MS - 1, frames: []);
        $this->record($collector, 4, 5, type: 'otel', name: 'otel at');
        $this->record($collector, 6, 8, type: 'otel', name: 'otel above');

        $this->assertSame([['custom instant', 'GET', 1, 1], ['otel at', 'GET', 4, 5], ['otel above', 'GET', 6, 8]], $this->spans());
        $this->assertSame(['otel' => 1], $limit->getDroppedCounts());
    }

    #[Test]
    public function aCustomMinimumAppliesToCustomSpansOnly(): void
    {
        $limit = new SpansLimit(10, ['custom' => 2 * self::MS]);
        $collector = $this->collector($limit);

        $this->record($collector, 1, 2, name: 'custom under');
        $this->record($collector, 3, 5, name: 'custom at');
        $this->record($collector, 6, 7, type: 'otel', name: 'otel');

        $this->assertSame([['custom at', 'GET', 3, 5], ['otel', 'GET', 6, 7]], $this->spans());
        $this->assertSame(['custom' => 1], $limit->getDroppedCounts());
    }

    #[Test]
    public function pastTheLimitASpanIsRefusedAndTheRootCountsItUnderItsType(): void
    {
        $limit = new SpansLimit(1);
        $collector = $this->collector($limit);
        $hooks = new RecordingHooks();
        (new OverviewCollector($hooks, $limit))->register($this->tracer);

        $this->record($collector, 1, 2);
        $this->record($collector, 3, 4);
        $this->record($collector, 5, 6, type: 'otel');
        $this->record($collector, 7, 8, type: 'otel');
        $this->record($collector, 9, 10, type: 'otel');
        $hooks->fire('shutdown');

        $root = $this->tracer->getRootSpan()->getAttributes();
        $this->assertSame(1, $root->get('wp.custom.dropped_spans_count'));
        $this->assertSame(3, $root->get('wp.otel.dropped_spans_count'));
        $this->assertSame([['checkout', 'GET', 1, 2]], $this->spans());
    }

    /** @return iterable<string, array{array<string, mixed>, bool}> the arguments of a span under its minimum, and whether it is kept */
    public static function shortSpans(): iterable
    {
        $exception = new SpanEvent(SpanEvent::EXCEPTION_EVENT_NAME, self::T0 + self::MS, Attributes::create(), new ExceptionData('RuntimeException', 'boom'));
        $event = new SpanEvent('cache.miss', self::T0 + self::MS, Attributes::create());
        yield 'an ordinary span' => [[], false];
        yield 'an error status' => [['status' => StatusData::error()], true];
        yield 'an error status with a description' => [['status' => StatusData::error('boom')], true];
        yield 'an ok status' => [['status' => StatusData::ok()], false];
        yield 'an unset status' => [['status' => StatusData::unset()], false];
        yield 'an exception event' => [['events' => [$exception]], true];
        yield 'an exception event after another' => [['events' => [$event, $exception]], true];
        yield 'another event' => [['events' => [$event]], false];
        yield 'a span kept whatever its duration' => [['isKept' => true], true];
        yield 'the flag turned off' => [['isKept' => false], false];
        yield 'an exception event past the events kept' => [['events' => [...\array_fill(0, CustomCollector::EVENT_COUNT_LIMIT, $event), $exception]], false];
        yield 'the last event kept, an exception' => [['events' => [...\array_fill(0, CustomCollector::EVENT_COUNT_LIMIT - 1, $event), $exception]], true];
    }

    /** @param array<string, mixed> $arguments */
    #[Test]
    #[DataProvider('shortSpans')]
    public function aSpanUnderItsMinimumIsKeptOnlyWhenItFailedOrIsAskedFor(array $arguments, bool $isKept): void
    {
        $limit = new SpansLimit(10, ['custom' => 5 * self::MS, 'otel' => 5 * self::MS]);
        $collector = $this->collector($limit);

        $this->record($collector, 1, 2, ...$arguments);
        $this->record($collector, 3, 4, ...['type' => 'otel', 'name' => 'redis', ...$arguments]);

        $this->assertSame($isKept ? [['checkout', 'GET', 1, 2], ['redis', 'GET', 3, 4]] : [], $this->spans());
        $this->assertSame($isKept ? [] : ['custom' => 1, 'otel' => 1], $limit->getDroppedCounts());
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function keptSpans(): iterable
    {
        yield 'an error status' => [['status' => StatusData::error()]];
        yield 'an exception event' => [['events' => [new SpanEvent(SpanEvent::EXCEPTION_EVENT_NAME, self::T0 + self::MS, Attributes::create(), new ExceptionData('RuntimeException', 'boom'))]]];
        yield 'a span kept whatever its duration' => [['isKept' => true]];
    }

    /** @param array<string, mixed> $arguments */
    #[Test]
    #[DataProvider('keptSpans')]
    public function aSpanKeptWhateverItsDurationStillTakesAPlaceInTheLimit(array $arguments): void
    {
        $limit = new SpansLimit(1, ['custom' => 5 * self::MS]);
        $collector = $this->collector($limit);

        $this->record($collector, 1, 2, ...['name' => 'first', ...$arguments]);
        $this->record($collector, 3, 4, ...['name' => 'second', ...$arguments]);

        $this->assertSame([['first', 'GET', 1, 2]], $this->spans());
        $this->assertSame(['custom' => 1], $limit->getDroppedCounts());
    }

    #[Test]
    public function theStatusTheEventsAndTheGivenIdAreTheSpans(): void
    {
        $collector = $this->collector();
        $spanId = SpanId::generate();
        $events = [
            new SpanEvent('cache.miss', self::T0 + self::MS, Attributes::create(['cache.key' => 'cart'])),
            new SpanEvent(SpanEvent::EXCEPTION_EVENT_NAME, self::T0 + 2 * self::MS, Attributes::create(), new ExceptionData('RuntimeException', 'boom')),
        ];

        $this->record($collector, 1, 3, status: StatusData::error('boom'), events: $events, spanId: $spanId);
        $this->record($collector, 4, 5, name: 'first without an id');
        $this->record($collector, 6, 7, name: 'second without an id');

        $span = $this->span();
        $this->assertTrue($span->spanId->equals($spanId));
        $this->assertSame($events, $span->events);
        $this->assertSame([StatusCode::Error, 'boom'], [$span->status->code, $span->status->description]);
        $this->assertFalse($this->span('first without an id')->spanId->equals($spanId));
        $this->assertFalse($this->span('first without an id')->spanId->equals($this->span('second without an id')->spanId), 'each generated');
    }

    #[Test]
    public function theFirstHundredAndTwentyEightEventsAreKept(): void
    {
        $collector = $this->collector();
        $events = [];
        for ($index = 0; $index < 130; ++$index) {
            $events[] = new SpanEvent('event.' . $index, self::T0 + self::MS + $index, Attributes::create());
        }

        $this->record($collector, 1, 2, events: $events);
        $this->record($collector, 3, 4, name: 'at the limit', events: \array_slice($events, 0, 128));

        $this->assertSame(128, CustomCollector::EVENT_COUNT_LIMIT);
        $this->assertSame(\array_slice($events, 0, 128), $this->span()->events);
        $this->assertSame(\array_slice($events, 0, 128), $this->span('at the limit')->events);
    }

    /** @return iterable<string, array{array<string, mixed>, int}> a span's arguments, and its size past SPAN_SIZE and its name, checkout */
    public static function spanSizes(): iterable
    {
        $exception = new ExceptionData('RuntimeException', 'boom');
        yield 'nothing given' => [[], 0];
        yield 'an attribute' => [['attributes' => ['k' => 'v']], 2 * 32 + 1 + 1];
        yield 'an attribute as cut' => [['attributes' => ['k' => \str_repeat('v', 5000)]], 2 * 32 + 1 + 2000];
        yield 'a key, never cut' => [['attributes' => [\str_repeat('k', 5000) => 1]], 2 * 32 + 5000];
        yield 'an attribute the rule drops' => [['attributes' => ['db.statement' => \str_repeat('s', 5000)]], 0];
        yield 'a status description' => [['status' => StatusData::error(\str_repeat('d', 5000))], 5000];
        yield 'an ok status' => [['status' => StatusData::ok()], 0];
        yield 'an event' => [['events' => [new SpanEvent('cache.miss', self::T0 + self::MS, Attributes::create(['k' => 'vv']))]], 32 + 10 + 2 * 32 + 1 + 2];
        yield 'an exception event' => [['events' => [new SpanEvent('exception', self::T0 + self::MS, Attributes::create(), $exception)]], 32 + 9 + 32 + 16 + 4];
        yield 'the events kept only' => [['events' => \array_fill(0, 130, new SpanEvent('e', self::T0 + self::MS, Attributes::create()))], 128 * (32 + 1)];
        // A scope's bytes as they are held: its name and version, and its key.
        $redis = new InstrumentationScope('Redis', '6.3.0');
        $unversioned = new InstrumentationScope('Redis');
        $nameless = new InstrumentationScope('', '1');
        yield 'a scope' => [['instrumentationScope' => $redis], 5 + 5 + \strlen($redis->getKey())];
        yield 'a scope without a version' => [['instrumentationScope' => $unversioned], 5 + \strlen($unversioned->getKey())];
        yield 'a scope with an empty name' => [['instrumentationScope' => $nameless], 1 + \strlen($nameless->getKey())];
    }

    /**
     * A span's size is SPAN_SIZE, its name, its status description, its attributes as cut and its kept events: a size
     * limit of exactly that records it, one byte less refuses it, counted under its type.
     *
     * @param array<string, mixed> $arguments
     */
    #[Test]
    #[DataProvider('spanSizes')]
    public function aSpanTakesItsSizeInTheTracesSizeLimit(array $arguments, int $size): void
    {
        $this->assertSame(512, CustomCollector::SPAN_SIZE);
        $size += CustomCollector::SPAN_SIZE + \strlen('checkout');
        $kept = new SpansLimit(10, [], $size);
        $refused = new SpansLimit(10, [], $size - 1);

        $this->record($this->collector($kept), 1, 2, ...$arguments);
        $this->record($this->collector($refused), 1, 2, ...['type' => 'otel', ...$arguments]);

        $this->assertSame([['checkout', 'GET', 1, 2]], $this->spans());
        $this->assertSame([], $kept->getDroppedCounts());
        $this->assertSame(['otel' => 1], $refused->getDroppedCounts());
    }

    #[Test]
    public function theInstrumentationScopeReachesTheRecordedSpan(): void
    {
        $collector = $this->collector();
        $scope = new InstrumentationScope('Redis', '6.3.0');

        $this->record($collector, 1, 2, type: 'otel', instrumentationScope: $scope);
        $this->record($collector, 3, 4, name: 'refund');

        $this->assertSame($scope, $this->span()->instrumentationScope);
        $this->assertNull($this->span('refund')->instrumentationScope, 'a custom span is under the package\'s scope');
    }

    /**
     * A scope is counted whole, never cut: one larger than what is left of the budget refuses its span before any
     * attribute is built, counted under otel; a later span that fits is recorded.
     */
    #[Test]
    public function aScopeIsCountedNotCut(): void
    {
        $limit = new SpansLimit(10, [], SpansLimit::SIZE_LIMIT);
        $collector = $this->collector($limit);
        $attributes = [];
        for ($key = 0; $key < 16; ++$key) {
            for ($item = 0; $item < 128; ++$item) {
                $attributes['list.' . $key][] = \str_repeat('v', 3000) . $item;
            }
        }
        $scope = new InstrumentationScope('Redis', \str_repeat('v', 4 << 20));
        \memory_reset_peak_usage();
        $before = \memory_get_peak_usage();

        $this->record($collector, 1, 2, type: 'otel', attributes: $attributes, instrumentationScope: $scope);

        // Built, the attributes would hold 2,048 cuts of 2,000 bytes: 4 MiB.
        $this->assertLessThan(512 * 1024, \memory_get_peak_usage() - $before);
        $this->record($collector, 3, 4, type: 'otel', instrumentationScope: new InstrumentationScope('Redis', '6.3.0'));
        $this->assertSame([['checkout', 'GET', 3, 4]], $this->spans(), 'a version of 4 MiB costs its span, not the trace');
        $this->assertSame(['otel' => 1], $limit->getDroppedCounts());
    }

    /**
     * The budget follows what a scope holds: spans each under a scope of 64 KiB built for it hold about the 4 MiB
     * budget, not twice it (the name and the key).
     */
    #[Test]
    public function scopesOfManyKilobytesHoldAboutTheBudget(): void
    {
        $limit = new SpansLimit(SpansLimit::DEFAULT_LIMIT, []);
        $collector = $this->collector($limit);
        \gc_collect_cycles();
        $before = \memory_get_usage();

        for ($index = 0; $index < 400; ++$index) {
            $this->record($collector, 1, 2, type: 'otel', instrumentationScope: new InstrumentationScope(\str_repeat('x', 65_528) . \sprintf('%08d', $index)));
        }
        \gc_collect_cycles();
        $held = \memory_get_usage() - $before;

        $dropped = $limit->getDroppedCounts()['otel'] ?? 0;
        $this->assertGreaterThan(300, $dropped);
        $this->assertLessThan(400, $dropped);
        $this->assertLessThan((int) (1.15 * SpansLimit::SIZE_LIMIT), $held);
    }

    #[Test]
    public function aNameIsCountedNotCut(): void
    {
        $name = \str_repeat('n', 5 << 20);
        $limit = new SpansLimit(10, [], SpansLimit::SIZE_LIMIT);
        $collector = $this->collector($limit);

        $this->record($collector, 1, 2, name: $name);
        $this->record($collector, 3, 4);

        $this->assertSame([['checkout', 'GET', 3, 4]], $this->spans(), 'a name of 5 MiB costs its span, not the trace');
        $this->assertSame(['custom' => 1], $limit->getDroppedCounts());
    }

    /**
     * Past the size limit a span is not recorded, keeps the place it took and is counted under its type on the root; a
     * later span that fits is recorded.
     */
    #[Test]
    public function aSpanPastTheSizeLimitIsDroppedAndALaterOneThatFitsIsRecorded(): void
    {
        $small = CustomCollector::SPAN_SIZE + \strlen('checkout');
        $limit = new SpansLimit(4, [], 3 * $small);
        $collector = $this->collector($limit);
        $hooks = new RecordingHooks();
        (new OverviewCollector($hooks, $limit))->register($this->tracer);
        $heavy = ['payload' => \array_fill(0, 128, \str_repeat('p', 2000))];

        $this->record($collector, 1, 2);
        $this->record($collector, 3, 4, attributes: $heavy);
        $this->record($collector, 5, 6, type: 'otel', attributes: $heavy);
        $this->record($collector, 7, 8);
        $this->record($collector, 9, 10);
        $hooks->fire('shutdown');

        $this->assertSame([['checkout', 'GET', 1, 2], ['checkout', 'GET', 7, 8]], $this->spans(), 'the refused spans kept their places: the fourth was the last one');
        $root = $this->tracer->getRootSpan()->getAttributes();
        $this->assertSame(2, $root->get('wp.custom.dropped_spans_count'), 'one past the size limit, one past the limit');
        $this->assertSame(1, $root->get('wp.otel.dropped_spans_count'));
    }

    /** @return iterable<string, array{array<string, mixed>, int}> a span's arguments, and its size before its attributes */
    public static function sizesBeforeTheAttributes(): iterable
    {
        yield 'its name' => [[], 512 + 8];
        yield 'a status description' => [['status' => StatusData::error('boom')], 512 + 8 + 4];
        yield 'an event' => [['events' => [new SpanEvent('e', self::T0 + self::MS, Attributes::create())]], 512 + 8 + 32 + 1];
        $redis = new InstrumentationScope('Redis', '6.3.0');
        yield 'a scope' => [['instrumentationScope' => $redis], 512 + 8 + 5 + 5 + \strlen($redis->getKey())];
    }

    /**
     * Once what is left of the size limit cannot hold what the span costs before its attributes, it is refused before
     * they are built, counted under its type; the place it took stays taken. Exactly that size still goes on to its
     * attributes.
     *
     * @param array<string, mixed> $arguments
     */
    #[Test]
    #[DataProvider('sizesBeforeTheAttributes')]
    public function aSpanTheSpentBudgetCannotHoldIsRefusedBeforeItsAttributes(array $arguments, int $size): void
    {
        $full = new SpansLimit(2, [], $size - 1);
        $exact = new SpansLimit(2, [], $size);

        $this->record($this->collector($full), 1, 2, ...$arguments);
        $this->record($this->collector($exact), 1, 2, ...$arguments);

        $this->assertSame(['custom' => 1], $full->getDroppedCounts());
        $this->assertTrue($full->consume('custom'));
        $this->assertFalse($full->consume('custom'), 'the refused span kept its place');
        $this->assertSame([], $exact->getDroppedCounts());
        $this->assertCount(1, $this->spans());
    }

    #[Test]
    public function aSpanTheSpentBudgetCannotHoldBuildsNoAttribute(): void
    {
        $limit = new SpansLimit(10, [], CustomCollector::SPAN_SIZE);
        $collector = $this->collector($limit);
        $attributes = [];
        for ($key = 0; $key < 16; ++$key) {
            for ($item = 0; $item < 128; ++$item) {
                $attributes['list.' . $key][] = \str_repeat('v', 3000) . $item;
            }
        }
        \memory_reset_peak_usage();
        $before = \memory_get_peak_usage();

        $this->record($collector, 1, 2, attributes: $attributes);

        // Built, the attributes would hold 2,048 cuts of 2,000 bytes: 4 MiB.
        $this->assertLessThan(512 * 1024, \memory_get_peak_usage() - $before);
        $this->assertSame(['custom' => 1], $limit->getDroppedCounts());
    }

    #[Test]
    public function aSpanPastTheSizeLimitReadsNoFrameSoItsCallSiteKeepsNoAnswer(): void
    {
        $limit = new SpansLimit(10, [], CustomCollector::SPAN_SIZE + \strlen('checkout'));
        $collector = $this->collector($limit);
        $sites = $this->callSites();
        $this->loadPlugins();

        // Refused by its size: had its caller been worked out, the call site would keep that answer, without the theme.
        $sites->checkout($collector, $this->arguments(1, 2, ['attributes' => ['k' => 'v'], 'frames' => null]));
        $this->registerThemeRoot();
        $sites->checkout($collector, $this->arguments(3, 5, ['frames' => null]));

        $this->assertSame(['custom' => 1], $limit->getDroppedCounts());
        $this->assertSame([['checkout', 'GET', 3, 5]], $this->spans());
        $this->assertSame([...$this->theme(), ...$this->code(8, 'class@anonymous->checkout')], $this->attributes());
    }

    /** A string shared by every item costs each item: what is exported, not what PHP shares. */
    #[Test]
    public function aStringSharedAcrossSpansCostsEachSpan(): void
    {
        $shared = \str_repeat('s', 2000);
        $size = CustomCollector::SPAN_SIZE + \strlen('checkout') + 2 * 32 + 4 + 128 * (32 + 2000);
        $limit = new SpansLimit(10, [], 2 * $size);
        $collector = $this->collector($limit);

        for ($index = 0; $index < 3; ++$index) {
            $this->record($collector, 2 * $index + 1, 2 * $index + 2, attributes: ['list' => \array_fill(0, 200, $shared)]);
        }

        $this->assertCount(2, $this->spans());
        $this->assertSame(['custom' => 1], $limit->getDroppedCounts());
    }

    #[Test]
    public function aSpanWaitsWithoutAParentUntilASpanContainingItAdoptsIt(): void
    {
        $collector = $this->collector();
        $root = $this->tracer->getRootSpan();

        // A query inside the span, which adopts it; then the phase they both ran in, which adopts the span.
        $this->tracer->recordSpan('SELECT wp_posts', self::T0 + 2 * self::MS, self::T0 + 3 * self::MS, SpanKind::Client);
        $this->record($collector, 1, 4);
        $this->assertSame(['SELECT wp_posts'], \array_map(static fn (SpanData $span): string => $span->name, $this->processor->spans), 'the span itself waits under the root');
        $this->tracer->recordSpan('wp.init', self::T0, self::T0 + 5 * self::MS, parentSpanId: $root->getSpanId());

        $this->assertSame([
            ['wp.init', 'GET', 0, 5],
            ['checkout', 'wp.init', 1, 4],
            ['SELECT wp_posts', 'checkout', 2, 3],
        ], $this->spans());
    }

    #[Test]
    public function aSpanRecordedInsideAWorkSpanWaitsUnderIt(): void
    {
        $collector = $this->collector();
        $work = $this->tracer->startSpan('wp.rest.dispatch', startEpochNanos: self::T0);

        $this->record($collector, 1, 2);
        $work->end(self::T0 + 3 * self::MS);

        $this->assertSame([['wp.rest.dispatch', 'GET', 0, 3], ['checkout', 'wp.rest.dispatch', 1, 2]], $this->spans());
    }

    #[Test]
    public function aSpanRecordedWithSensitiveAttributesExportsThemNot(): void
    {
        $collector = $this->collector();

        $this->record($collector, 1, 2, attributes: SensitiveAttributes::GIVEN);

        $this->assertSame(SensitiveAttributes::EXPORTED, $this->attributes());
    }

    #[Test]
    public function aSpanKeepsTheCallersFirstAttributesAndTheCallerOnTopOfThem(): void
    {
        $collector = $this->collector();
        $values = ['order.coupon' => null];
        for ($index = 0; $index < 130; ++$index) {
            $values['key.' . $index] = $index;
        }

        $this->record($collector, 1, 2, attributes: $values, frames: $this->frames($this->file()));

        $attributes = $this->attributes();
        $this->assertCount(131, $attributes, 'the limit is the caller\'s: 128 entries, then the three of the call site');
        $this->assertSame($this->code(), \array_slice($attributes, 0, 3));
        $this->assertSame(127, $attributes['key.127'] ?? null);
        $this->assertArrayNotHasKey('key.128', $attributes);
        $this->assertArrayNotHasKey('order.coupon', $attributes);
    }

    #[Test]
    public function theCallersOwnAttributesWinOverThePackagesOnASharedKey(): void
    {
        $this->registerThemeRoot();
        $collector = $this->collector();

        $this->record($collector, 1, 2, frames: $this->frames($this->file()), attributes: [
            'code.function.name' => 'Shop\Cart::checkout',
            'wp.component.name' => 'shop',
            'order.id' => 7,
        ]);

        $this->assertSame([
            'wp.component.type' => 'theme',
            'wp.component.name' => 'shop',
            'code.function.name' => 'Shop\Cart::checkout',
            'code.file.path' => $this->file(),
            'code.line.number' => 12,
            'order.id' => 7,
        ], $this->attributes());
    }

    #[Test]
    public function theFramesGivenAreClassifiedNotTheStackOfTheRecord(): void
    {
        $this->registerThemeRoot();
        $collector = $this->collector();
        $sites = $this->callSites();

        // The same call site: its own stack, then frames read earlier and elsewhere.
        $sites->checkout($collector, $this->arguments(1, 2, ['name' => 'read', 'frames' => null]));
        $sites->checkout($collector, $this->arguments(3, 4, ['name' => 'given', 'frames' => $this->frames('/srv/app/src/Checkout.php', 31, 'pay')]));
        $sites->checkout($collector, $this->arguments(5, 6, ['name' => 'none']));

        $this->assertSame([...$this->theme(), ...$this->code(8, 'class@anonymous->checkout')], $this->attributes('read'));
        $this->assertSame(['code.function.name' => 'pay', 'code.file.path' => '/srv/app/src/Checkout.php', 'code.line.number' => 31], $this->attributes('given'));
        $this->assertSame([], $this->attributes('none'));
    }

    #[Test]
    public function withoutFramesTheCollectorReadsThemWhereItIsCalled(): void
    {
        $this->registerThemeRoot();
        $collector = $this->collector();
        $sites = $this->callSites();
        $arguments = $this->arguments(1, 2);
        unset($arguments['frames']);

        $sites->refund($collector, $arguments);

        $this->assertSame([...$this->theme(), ...$this->code(13, 'class@anonymous->refund')], $this->attributes());
    }

    #[Test]
    public function theEntrysInfrastructureIsSkippedInTheFramesTheCollectorReads(): void
    {
        $this->registerThemeRoot();
        $collector = $this->collector();
        $sites = $this->callSites();

        $sites->sync($collector, $this->arguments(1, 2, ['name' => 'unlisted', 'frames' => null]));
        $sites->sync($collector, $this->arguments(3, 4, ['name' => 'listed', 'frames' => null, 'functions' => [$this->helper]]));

        $this->assertSame([...$this->theme(), ...$this->code(3, $this->helper)], $this->attributes('unlisted'));
        $this->assertSame([...$this->theme(), ...$this->code(18, 'class@anonymous->sync')], $this->attributes('listed'), 'the code that called the helper');
    }

    #[Test]
    public function theEntrysInfrastructureIsSkippedInTheFramesGivenToo(): void
    {
        $collector = $this->collector();
        // A helper of a third-party API ended the span, called from a class of that API.
        $frames = [
            ['function' => 'end', 'class' => 'n5s\WpObservability\OpenTelemetry\Span', 'type' => '->', 'file' => '/srv/app/vendor/acme/api/functions.php', 'line' => 40],
            ['function' => 'Acme\Api\trace', 'file' => '/srv/app/vendor/acme/api/Scope.php', 'line' => 8],
            ['function' => 'close', 'class' => \RecursiveArrayIterator::class, 'type' => '->', 'file' => '/srv/app/src/Sync.php', 'line' => 21],
            ['function' => 'run', 'class' => 'App\Sync', 'type' => '->', 'file' => '/srv/app/web/index.php', 'line' => 3],
        ];

        $this->record($collector, 1, 2, name: 'unlisted', frames: $frames);
        $this->record($collector, 3, 4, name: 'function', frames: $frames, functions: ['Acme\Api\trace']);
        $this->record($collector, 5, 6, name: 'class', frames: $frames, functions: ['Acme\Api\trace'], classes: [\ArrayIterator::class]);
        // The same once the plugins have loaded, where the call site is named before it is classified.
        $this->loadPlugins();
        $this->record($collector, 7, 8, name: 'function, later', frames: $frames, functions: ['Acme\Api\trace']);
        $this->record($collector, 9, 10, name: 'class, later', frames: $frames, functions: ['Acme\Api\trace'], classes: [\ArrayIterator::class]);

        $scope = ['code.function.name' => 'RecursiveArrayIterator->close', 'code.file.path' => '/srv/app/vendor/acme/api/Scope.php', 'code.line.number' => 8];
        $sync = ['code.function.name' => 'App\Sync->run', 'code.file.path' => '/srv/app/src/Sync.php', 'code.line.number' => 21];
        $this->assertSame(['code.function.name' => 'Acme\Api\trace', 'code.file.path' => '/srv/app/vendor/acme/api/functions.php', 'code.line.number' => 40], $this->attributes('unlisted'));
        $this->assertSame($scope, $this->attributes('function'));
        $this->assertSame($sync, $this->attributes('class'));
        $this->assertSame($scope, $this->attributes('function, later'));
        $this->assertSame($sync, $this->attributes('class, later'));
    }

    #[Test]
    public function anActionFiredByAThemeIsAttributedToTheThemeBeforeAndAfterThePluginsLoaded(): void
    {
        $this->registerThemeRoot();
        $collector = $this->collector();
        // As a listener of the package reads them: the package, the hook dispatch, then the do_action() call.
        $frames = [
            ['function' => 'record', 'class' => CustomCollector::class, 'type' => '->', 'file' => '/srv/app/vendor/n5s/wp-observability/src/Rescue.php', 'line' => 55],
            ['function' => '{closure}', 'class' => 'n5s\WpObservability\Rescue', 'type' => '->', 'file' => '/srv/app/web/wp/wp-includes/class-wp-hook.php', 'line' => 324],
            ['function' => 'apply_filters', 'class' => 'WP_Hook', 'type' => '->', 'file' => '/srv/app/web/wp/wp-includes/class-wp-hook.php', 'line' => 348],
            ['function' => 'do_action', 'class' => 'WP_Hook', 'type' => '->', 'file' => '/srv/app/web/wp/wp-includes/plugin.php', 'line' => 517],
            ['function' => 'do_action', 'file' => $this->file(), 'line' => 12],
            ['function' => 'my_theme_checkout', 'file' => '/srv/app/web/wp/wp-includes/class-wp-hook.php', 'line' => 324],
        ];

        // The same dispatch, from another call: only the last two frames differ.
        $elsewhere = [
            ...\array_slice($frames, 0, 4),
            ['function' => 'do_action', 'file' => $this->file(), 'line' => 40],
            ['function' => 'my_theme_refund', 'file' => '/srv/app/web/wp/wp-includes/class-wp-hook.php', 'line' => 324],
        ];

        $this->record($collector, 1, 2, name: 'before', frames: $frames);
        $this->loadPlugins();
        $this->record($collector, 3, 4, name: 'after', frames: $frames);
        $this->record($collector, 5, 6, name: 'elsewhere', frames: $elsewhere);

        $this->assertSame([...$this->theme(), ...$this->code()], $this->attributes('before'));
        $this->assertSame([...$this->theme(), ...$this->code()], $this->attributes('after'));
        $this->assertSame([...$this->theme(), ...$this->code(40, 'my_theme_refund')], $this->attributes('elsewhere'), 'a call site of its own, not the dispatch');
    }

    #[Test]
    public function beforeThePluginsHaveLoadedACallSiteIsWorkedOutAtEachSpan(): void
    {
        $collector = $this->collector();
        $frames = $this->frames($this->file());

        // A file seen before its directory is defined must not keep that answer.
        $this->record($collector, 1, 2, name: 'before', frames: $frames);
        $this->registerThemeRoot();
        $this->record($collector, 3, 4, name: 'after', frames: $frames);

        $this->assertSame($this->code(), $this->attributes('before'));
        $this->assertSame([...$this->theme(), ...$this->code()], $this->attributes('after'));
    }

    #[Test]
    public function onceThePluginsHaveLoadedACallSiteKeepsItsAttributesForTheRequest(): void
    {
        $collector = $this->collector();
        $frames = $this->frames($this->file());
        $this->loadPlugins();

        $this->record($collector, 1, 2, name: 'first', frames: $frames);
        // Had the second span been worked out, it would carry the theme.
        $this->registerThemeRoot();
        $this->record($collector, 3, 4, name: 'second', frames: $frames);

        $this->assertSame($this->code(), $this->attributes('first'));
        $this->assertSame($this->code(), $this->attributes('second'));
    }

    #[Test]
    public function aCallSiteWorkedOutBeforeThePluginsLoadedIsWorkedOutAgainThenKept(): void
    {
        $collector = $this->collector();
        $frames = $this->frames($this->file());

        $this->record($collector, 1, 2, name: 'early', frames: $frames);
        $this->registerThemeRoot();
        $this->loadPlugins();
        $this->record($collector, 3, 4, name: 'loaded', frames: $frames);
        unset($GLOBALS['wp_theme_directories']);
        $this->record($collector, 5, 6, name: 'later', frames: $frames);

        $this->assertSame($this->code(), $this->attributes('early'));
        $this->assertSame([...$this->theme(), ...$this->code()], $this->attributes('loaded'), 'nothing was kept from before the mark');
        $this->assertSame([...$this->theme(), ...$this->code()], $this->attributes('later'), 'kept since the mark');
    }

    #[Test]
    public function aCallSiteIsItsFileItsLineAndItsEnclosingFunction(): void
    {
        $collector = $this->collector();
        $this->loadPlugins();
        $this->record($collector, 1, 2, name: 'kept', frames: $this->frames($this->file()));
        // From now on a call site worked out carries the theme: each of these differs from the first by one part.
        $this->registerThemeRoot();

        $this->record($collector, 3, 4, name: 'another line', frames: $this->frames($this->file(), 40));
        $this->record($collector, 5, 6, name: 'another function', frames: $this->frames($this->file(), 12, 'my_theme_refund'));
        $this->record($collector, 7, 8, name: 'another file', frames: $this->frames($this->dir . '/themes/my-theme/inc/cart.php'));
        $this->record($collector, 9, 10, name: 'no function', frames: [$this->frames($this->file())[0]]);
        $this->record($collector, 11, 12, name: 'the same', frames: $this->frames($this->file()));

        $this->assertSame($this->code(), $this->attributes('kept'));
        $this->assertSame([...$this->theme(), ...$this->code(40)], $this->attributes('another line'));
        $this->assertSame([...$this->theme(), ...$this->code(12, 'my_theme_refund')], $this->attributes('another function'));
        $this->assertSame([...$this->theme(), ...$this->code(), 'code.file.path' => $this->dir . '/themes/my-theme/inc/cart.php'], $this->attributes('another file'));
        $this->assertSame([...$this->theme(), 'code.file.path' => $this->file(), 'code.line.number' => 12], $this->attributes('no function'));
        $this->assertSame($this->code(), $this->attributes('the same'));
    }

    #[Test]
    public function twoClassesUsingOneTraitMethodAreTwoCallSites(): void
    {
        $collector = $this->collector();
        $this->loadPlugins();
        // The trait's file and line, in the method each class took from it: PHP names the class using the trait.
        $frames = fn (string $class): array => [
            ['function' => 'trace', 'class' => 'n5s\WpObservability\Observability', 'type' => '->', 'file' => $this->file(), 'line' => 12],
            ['function' => 'checkout', 'class' => $class, 'type' => '->', 'file' => '/srv/www/wp-includes/class-wp-hook.php', 'line' => 324],
        ];
        $this->record($collector, 1, 2, name: 'cart', frames: $frames('Shop\Cart'));
        // From now on a call site worked out carries the theme.
        $this->registerThemeRoot();

        $this->record($collector, 3, 4, name: 'order', frames: $frames('Shop\Order'));
        $this->record($collector, 5, 6, name: 'cart again', frames: $frames('Shop\Cart'));

        $this->assertSame($this->code(12, 'Shop\Cart->checkout'), $this->attributes('cart'));
        $this->assertSame([...$this->theme(), ...$this->code(12, 'Shop\Order->checkout')], $this->attributes('order'), 'a call site of its own');
        $this->assertSame($this->code(12, 'Shop\Cart->checkout'), $this->attributes('cart again'), 'kept');
    }

    #[Test]
    public function aCallSiteTheCollectorReadsIsKeptLikeOneItIsGiven(): void
    {
        $collector = $this->collector();
        $sites = $this->callSites();
        $this->loadPlugins();

        $sites->checkout($collector, $this->arguments(1, 2, ['name' => 'first', 'frames' => null]));
        $this->registerThemeRoot();
        $sites->checkout($collector, $this->arguments(3, 4, ['name' => 'second', 'frames' => null]));
        $sites->refund($collector, $this->arguments(5, 6, ['name' => 'elsewhere', 'frames' => null]));

        $this->assertSame($this->code(8, 'class@anonymous->checkout'), $this->attributes('first'));
        $this->assertSame($this->code(8, 'class@anonymous->checkout'), $this->attributes('second'), 'kept');
        $this->assertSame([...$this->theme(), ...$this->code(13, 'class@anonymous->refund')], $this->attributes('elsewhere'));
    }

    #[Test]
    public function aRefusedSpanReadsNoFrameSoItsCallSiteKeepsNoAnswer(): void
    {
        $limit = new SpansLimit(10, ['custom' => 2 * self::MS]);
        $collector = $this->collector($limit);
        $sites = $this->callSites();
        $this->loadPlugins();

        // 1 ms, refused: had its caller been worked out, the call site would keep that answer, without the theme.
        $sites->checkout($collector, $this->arguments(1, 2, ['name' => 'refused', 'frames' => null]));
        $this->registerThemeRoot();
        $sites->checkout($collector, $this->arguments(3, 5, ['frames' => null]));

        $this->assertSame(['custom' => 1], $limit->getDroppedCounts());
        $this->assertSame([['checkout', 'GET', 3, 5]], $this->spans());
        $this->assertSame([...$this->theme(), ...$this->code(8, 'class@anonymous->checkout')], $this->attributes());
    }

    #[Test]
    public function aCallWithoutACallerHasNoAttributeOfThePackage(): void
    {
        $this->registerThemeRoot();
        $collector = $this->collector();
        // A shutdown function: one frame, which PHP gives no file.
        $frames = [['function' => 'end', 'class' => 'n5s\WpObservability\OpenTelemetry\Span', 'type' => '->']];

        $this->record($collector, 1, 2, name: 'before', frames: $frames, attributes: ['order.id' => 7]);
        $this->loadPlugins();
        $this->record($collector, 3, 4, name: 'after', frames: $frames, attributes: ['order.id' => 8]);

        $this->assertSame(['order.id' => 7], $this->attributes('before'));
        $this->assertSame(['order.id' => 8], $this->attributes('after'));
    }

    /** @return iterable<string, array{bool}> */
    public static function pluginsLoaded(): iterable
    {
        yield 'before the plugins have loaded' => [false];
        yield 'once the plugins have loaded' => [true];
    }

    #[Test]
    #[DataProvider('pluginsLoaded')]
    public function aFailingAttributionStillRecordsTheSpanWithTheCallersAttributes(bool $hasLoaded): void
    {
        $limit = new SpansLimit(1);
        $collector = $this->collector($limit);
        if ($hasLoaded) {
            $this->loadPlugins();
        }
        // A class that is no string: the walk fails on it.
        $frames = [
            ['function' => 'trace', 'file' => '/srv/app/src/Checkout.php', 'line' => 31],
            ['function' => 'pay', 'class' => 42, 'type' => '->'],
        ];

        try {
            $this->record($collector, 1, 2, frames: $frames, attributes: ['order.id' => 7], status: StatusData::error(), spanId: SpanId::fromString('00f067aa0ba902b7'));
            $this->fail('the attribution failed');
        } catch (\TypeError) {
            // Rescue contains it in production.
        }
        $this->record($collector, 3, 4, name: 'next');

        $this->assertSame([['checkout', 'GET', 1, 2]], $this->spans(), 'the place was taken: the span is recorded');
        $this->assertSame(['order.id' => 7], $this->attributes());
        $this->assertSame(StatusCode::Error, $this->span()->status->code);
        $this->assertSame('00f067aa0ba902b7', $this->span()->spanId->toString());
        $this->assertSame(['custom' => 1], $limit->getDroppedCounts());
    }

    #[Test]
    public function aStartBeforeTheRootIsRefusedBeforeAnyPlaceIsTaken(): void
    {
        $limit = new SpansLimit(1);
        $collector = $this->collector($limit);
        $root = $this->tracer->getRootSpan()->getStartEpochNanos();
        $this->tracer->recordSpan('SELECT wp_posts', self::T0 + self::MS, self::T0 + 2 * self::MS, SpanKind::Client);

        $collector->record('custom', 'just before the root', $root - 1, self::T0 + 3 * self::MS, isKept: true, frames: []);
        $collector->record('custom', 'hrtime()', 1_000_000, self::T0 + 3 * self::MS, frames: []);
        $collector->record('custom', 'with the root', $root, self::T0, frames: []);

        $this->assertSame([], $limit->getDroppedCounts(), 'the one kept took the one place');
        $this->assertSame([['with the root', 'GET', -1000, 0], ['SELECT wp_posts', 'GET', 1, 2]], $this->spans(), 'the query waiting under the root adopted by nothing');
    }

    #[Test]
    public function aStartBeforeTheEpochIsRefusedUnderARootStartedBeforeIt(): void
    {
        $this->tracer = new Tracer($this->clock, TraceId::generate(), true);
        $this->tracer->addSpanProcessor($this->processor);
        $this->tracer->startSpan('GET', SpanKind::Server, -10);
        $limit = new SpansLimit(2);
        $collector = $this->collector($limit);

        $collector->record('custom', 'negative', -10, -5, frames: []);
        $collector->record('custom', 'across the epoch', -1, 5, frames: []);
        $collector->record('custom', 'at the epoch', 0, 5, frames: []);
        $collector->record('custom', 'widest', 0, \PHP_INT_MAX, frames: []);

        $this->assertSame([], $limit->getDroppedCounts(), 'the two kept took the two places');
        $this->tracer->end();
        $this->assertNull($this->processor->get('negative'));
        $this->assertNull($this->processor->get('across the epoch'));
        $this->assertInstanceOf(SpanData::class, $this->processor->get('at the epoch'));
        $this->assertInstanceOf(SpanData::class, $this->processor->get('widest'), 'a duration of PHP_INT_MAX fits');
    }

    #[Test]
    public function withoutFramesTheCollectorReadsABoundedNumberOfThem(): void
    {
        $collector = $this->collector();
        $arguments = $this->arguments(1, 2);
        unset($arguments['frames']);
        // Closures of this test, package infrastructure: none of them is ever the caller.
        $deep = static function (int $depth, string $name) use (&$deep, $collector, $arguments): void {
            if ($depth > 0) {
                $deep($depth - 1, $name);

                return;
            }
            $collector->record(...[...$arguments, 'name' => $name]);
        };

        // Within the bound the first frame outside the package is read (PHPUnit's); past it, the outermost frame read
        // stands in for the caller, one of these closures.
        $deep(2, 'shallow');
        $deep(CustomCollector::FRAME_COUNT_LIMIT, 'deep');

        $this->assertSame(16, CustomCollector::FRAME_COUNT_LIMIT);
        $this->assertStringContainsString('/vendor/phpunit/', (string) ($this->attributes('shallow')['code.file.path'] ?? ''));
        $this->assertSame(__FILE__, $this->attributes('deep')['code.file.path'] ?? null, 'the frames past the bound are not read');
    }

    /** Opens a call over [$start, ...] in milliseconds after T0, from $line of the theme file. */
    private function start(CustomCollector $collector, string $name, int $start, int $line = 12, array $attributes = []): int
    {
        return $collector->start($name, self::T0 + $start * self::MS, SpanKind::Internal, $attributes, $this->frames($this->file(), $line));
    }

    #[Test]
    public function aCallIsRecordedWhenItStopsWithTheEntrysAttributesAheadOfTheCallers(): void
    {
        $collector = $this->collector();
        $key = $collector->start('checkout', self::T0 + self::MS, SpanKind::Client, ['order.id' => 7, 'error.type' => 'mine'], []);
        $exception = new SpanEvent(SpanEvent::EXCEPTION_EVENT_NAME, self::T0 + 2 * self::MS, Attributes::create(), new ExceptionData('RuntimeException', 'boom'));

        $collector->stop($key, self::T0 + 3 * self::MS, ['error.type' => \RuntimeException::class, 'retry' => true], StatusData::error(), [$exception]);
        $collector->stop($key, self::T0 + 4 * self::MS);

        $this->assertSame([['checkout', 'GET', 1, 3]], $this->spans(), 'recorded once');
        $span = $this->span();
        $this->assertSame(SpanKind::Client, $span->kind);
        $this->assertSame(['error.type' => 'mine', 'retry' => true, 'order.id' => 7], $span->attributes->toArray());
        $this->assertSame(StatusCode::Error, $span->status->code);
        $this->assertSame([$exception], $span->events);
    }

    #[Test]
    public function aStopWithoutItsStartRecordsNothing(): void
    {
        $collector = $this->collector();

        $collector->stop(1, self::T0);
        $key = $collector->start('checkout', self::T0, SpanKind::Internal, [], []);
        $collector->stop($key + 1, self::T0 + self::MS);

        $this->assertSame([], $this->spans());
    }

    #[Test]
    public function theCallsStillOpenOnTheStartOfShutdownAreRecordedThenInnermostFirstAtTheMark(): void
    {
        $this->registerThemeRoot();
        $collector = $this->collector();
        $root = $this->tracer->getRootSpan();
        $outer = $this->start($collector, 'outer', 1, 12);
        $this->start($collector, 'middle', 2, 20);
        $closed = $this->start($collector, 'closed', 3, 25);
        $collector->stop($closed, self::T0 + 4 * self::MS);
        $inner = $this->start($collector, 'inner', 5, 30);
        // The listener runs after the clock moved on: the calls end at the mark, not at a later read.
        $this->clock->advance(5 * self::MS);
        $this->marks->record(Mark::start('shutdown')->name, self::T0 + 6 * self::MS);
        $this->clock->advance(5 * self::MS);
        // The phase closed on that mark, recorded afterwards, adopts the outermost one.
        $this->tracer->recordSpan('wp.template', self::T0, self::T0 + 6 * self::MS, parentSpanId: $root->getSpanId());
        $collector->stop($inner, self::T0 + 20 * self::MS);
        $collector->stop($outer, self::T0 + 21 * self::MS);
        $collector->end();

        $this->assertSame([
            ['wp.template', 'GET', 0, 6],
            ['outer', 'wp.template', 1, 6],
            ['middle', 'outer', 2, 6],
            ['closed', 'middle', 3, 4],
            ['inner', 'middle', 5, 6],
        ], $this->spans(), 'each once');
        $this->assertSame(['closed', 'inner', 'middle', 'outer', 'wp.template', 'GET'], \array_map(static fn (SpanData $span): string => $span->name, $this->processor->spans), 'innermost first');
        $this->assertSame([...$this->theme(), ...$this->code(30)], $this->attributes('inner'), 'the caller read at the call');
        $this->assertSame([...$this->theme(), ...$this->code(12)], $this->attributes('outer'));
    }

    #[Test]
    public function theCallsStillOpenAreRecordedByEndAtTheClock(): void
    {
        $collector = $this->collector();
        $this->start($collector, 'outer', 1);
        $this->start($collector, 'inner', 2);
        $this->clock->advance(7 * self::MS);

        $collector->end();
        $this->clock->advance(self::MS);
        $collector->end();
        $this->marks->record(Mark::start('shutdown')->name, self::T0 + 9 * self::MS);

        $this->assertSame([['outer', 'GET', 1, 7], ['inner', 'outer', 2, 7]], $this->spans(), 'each once');
    }

    #[Test]
    public function aCallOpenedDuringTheShutdownActionIsRecordedByItsOwnStopOrByEnd(): void
    {
        $collector = $this->collector();
        $this->marks->record(Mark::start('shutdown')->name, self::T0);
        $closed = $this->start($collector, 'closed', 1);
        $collector->stop($closed, self::T0 + 2 * self::MS);
        $this->start($collector, 'exited', 3);
        $this->clock->advance(4 * self::MS);

        $collector->end();

        $this->assertSame([['closed', 'GET', 1, 2], ['exited', 'GET', 3, 4]], $this->spans());
    }

    #[Test]
    public function anUnregisteredCollectorListensToNoMark(): void
    {
        $collector = new CustomCollector($this->marks, $this->clock, new SpansLimit(), new BacktraceFactory());
        $collector->start('checkout', self::T0, SpanKind::Internal, [], []);

        $this->marks->record(Mark::start('shutdown')->name, self::T0 + self::MS);
        $collector->register($this->tracer);
        $collector->end();

        $this->assertSame([['checkout', 'GET', 0, 0]], $this->spans(), 'recorded by end() at the clock, not at the mark');
    }

    #[Test]
    public function aFailingRecordDoesNotStopTheOtherOpenCallsFromBeingRecorded(): void
    {
        $collector = $this->collector();
        $this->start($collector, 'outer', 1);
        // The attribution of the inner call fails: a class that is no string.
        $collector->start('inner', self::T0 + 2 * self::MS, SpanKind::Internal, [], [
            ['function' => 'trace', 'file' => '/srv/app/src/Checkout.php', 'line' => 31],
            ['function' => 'pay', 'class' => 42, 'type' => '->'],
        ]);

        try {
            $this->marks->record(Mark::start('shutdown')->name, self::T0 + 3 * self::MS);
            $this->fail('the attribution failed');
        } catch (\TypeError) {
            // Rescue contains it in production.
        }
        // A window end() would accept: a call still open after its failed record would be recorded a second time.
        $this->clock->advance(5 * self::MS);
        $collector->end();

        $this->assertSame([['outer', 'GET', 1, 3], ['inner', 'outer', 2, 3]], $this->spans(), 'each once');
    }

    #[Test]
    public function endWithNothingOpenReadsNoClock(): void
    {
        $clock = new class () implements ClockInterface {
            public function now(): int
            {
                throw new \LogicException('the clock was read');
            }
        };
        $collector = new CustomCollector($this->marks, $clock, new SpansLimit(), new BacktraceFactory());
        $collector->register($this->tracer);

        $collector->end();

        $this->assertSame([], $this->spans());
    }

    #[Test]
    public function theFirstFailureAmongTheOpenCallsIsTheOneRethrown(): void
    {
        $collector = $this->collector();
        foreach (['outer' => 1, 'inner' => 2] as $name => $start) {
            $collector->start($name, self::T0 + $start * self::MS, SpanKind::Internal, [], [
                ['function' => 'trace', 'file' => '/srv/app/src/Checkout.php', 'line' => 31],
                ['function' => $name, 'class' => 42, 'type' => '->'],
            ]);
        }
        $collector->start('innermost', self::T0 + 3 * self::MS, SpanKind::Internal, [], [
            ['function' => 'trace', 'file' => '/srv/app/src/Checkout.php', 'line' => 31],
            ['function' => 'innermost', 'class' => new \stdClass(), 'type' => '->'],
        ]);

        $this->clock->advance(4 * self::MS);

        try {
            $collector->end();
            $this->fail('the attributions failed');
        } catch (\TypeError $error) {
            $this->assertStringContainsString('stdClass', $error->getMessage(), 'the innermost call, recorded first');
        }
    }

    #[Test]
    public function aCallOpenedInOnePhaseAndCutInALaterOneLandsUnderTheRoot(): void
    {
        $collector = $this->collector();
        $root = $this->tracer->getRootSpan()->getSpanId();
        $this->start($collector, 'checkout', 1);
        // The phase it began in closes while it is still open; the next phase closes on the start of shutdown.
        $this->tracer->recordSpan('wp.init', self::T0, self::T0 + 3 * self::MS, parentSpanId: $root);
        $this->marks->record(Mark::start('shutdown')->name, self::T0 + 6 * self::MS);
        $this->tracer->recordSpan('wp.template', self::T0 + 3 * self::MS, self::T0 + 6 * self::MS, parentSpanId: $root);

        $this->assertSame([['wp.init', 'GET', 0, 3], ['checkout', 'GET', 1, 6], ['wp.template', 'GET', 3, 6]], $this->spans());
    }
}
