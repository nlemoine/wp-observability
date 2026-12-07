<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit;

use n5s\WpObservability\Clock\ClockInterface;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\ErrorHandler\ErrorHandler;
use n5s\WpObservability\Export\Otlp\Deadline;
use n5s\WpObservability\Logs\ChannelLogger;
use n5s\WpObservability\Logs\Logger;
use n5s\WpObservability\Logs\LogRecord;
use n5s\WpObservability\Logs\LogRecordLimits;
use n5s\WpObservability\Logs\LogRecordProcessorInterface;
use n5s\WpObservability\Logs\PsrLogger;
use n5s\WpObservability\Metrics\Data\Metric;
use n5s\WpObservability\Metrics\Meter;
use n5s\WpObservability\Metrics\MetricExporterInterface;
use n5s\WpObservability\OpenTelemetry\Configurator;
use n5s\WpObservability\Request\RequestContext;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\ShutdownHandler;
use n5s\WpObservability\Tests\Support\OpenTelemetryState;
use n5s\WpObservability\Tests\Support\RecordingMetricExporter;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\ExceptionData;
use n5s\WpObservability\Trace\Span;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\SpanProcessorInterface;
use n5s\WpObservability\Trace\StatusCode;
use n5s\WpObservability\Trace\StatusData;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use n5s\WpObservability\Transaction\TransactionNamerInterface;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextStorageScopeInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * The final step of the request, in process: handleShutdown() called directly on a handler built with recording
 * doubles, every one of which writes what it is asked into one list of calls. The ends and the exporters are duck-typed
 * objects (end(), reportDropped()): the classes the step closes are final. register() and the finish-request call are
 * proven by the child processes of BootstrapShutdownTest and ErrorExportShutdownTest, which run real shutdown functions.
 */
final class ShutdownHandlerTest extends TestCase
{
    /** @var list<string> what every double was asked, in order */
    private array $calls = [];

    private TestClock $clock;

    private Tracer $tracer;

    private Rescue $rescue;

    protected function setUp(): void
    {
        $this->clock = new TestClock(1_700_000_000_000_000_000);
        $this->tracer = new Tracer($this->clock, TraceId::generate(), true);
        $this->rescue = new Rescue($this->recordingLogger());
    }

    protected function tearDown(): void
    {
        OpenTelemetryState::reset();
    }

    /**
     * The whole step, in order: the memory raise first; the status code and the namers while the root records; the ends
     * in order; the trace ended; the bridge detached after it; the budget started; the log records' processors flushed
     * before the tracer's; the metrics collected last; the summaries in order.
     */
    #[Test]
    public function theFinalStepRunsInItsOrder(): void
    {
        $errorHandler = new ErrorHandler();
        $deadline = new Deadline($this->clock);
        $this->tracer->startSpan('GET', SpanKind::Server, attributes: Attributes::create([RequestContext::ATTRIBUTE => RequestContext::Front->value]));
        $configurator = new Configurator($this->tracer, null, $this->clock, $this->rescue);
        $configurator->activate();
        $this->assertInstanceOf(ContextStorageScopeInterface::class, Context::storage()->scope(), 'the bridge attached');
        $logger = new Logger();
        $logger->addLogRecordProcessor($this->logRecordProcessor('logs', $deadline));
        $this->tracer->addSpanProcessor($this->spanProcessor('spans', $deadline));
        $limits = new LogRecordLimits();
        $limits->drop();
        $channelLogger = new ChannelLogger($this->rescue, $this->clock, $logger, $this->tracer);
        $channelLogger->drop();
        $meter = $this->meter();
        $meter->addMetricExporter($this->metricExporter('metrics'));

        $this->handler(
            namers: [$this->namer('first', $errorHandler), $this->namer('second', $errorHandler)],
            ends: [$this->end('first'), $this->end('second')],
            logger: $logger,
            psrLogger: $this->psrLogger($logger, $limits),
            exporters: [$this->exporter('logs'), $this->exporter('spans'), $this->exporter('metrics')],
            deadline: $deadline,
            meter: $meter,
            channelLogger: $channelLogger,
            openTelemetry: $configurator,
            errorHandler: $errorHandler,
        )->handleShutdown();

        $this->assertSame([
            'status code read, reserve freed',
            'namer first, reserve freed',
            'namer second, reserve freed',
            'end first, root recording',
            'end second, root recording',
            'span GET ended, bridge attached, budget not started',
            'logs flushed, bridge detached, budget started',
            'spans flushed, bridge detached, budget started',
            'metrics exported: wp.db.queries',
            'log: [wp-observability] 1 log record(s) past the limit of 2048 records or 4194304 bytes dropped in this request.',
            'log: [wp-observability] Log channels: 1 failure(s) not recorded, repeats included, once 100 distinct failures were kept.',
            'summary logs',
            'summary spans',
            'summary metrics',
        ], $this->calls);
        $this->assertTrue($this->tracer->hasEnded());
        $this->assertNull(Context::storage()->scope());
    }

    /** Without handlers, a bridge, a meter or a recorder, the rest of the step runs as it does with them. */
    #[Test]
    public function theStepRunsWithoutItsOptionalParts(): void
    {
        $this->tracer->startSpan('GET', SpanKind::Server);
        $this->tracer->addSpanProcessor($this->spanProcessor('spans', null));

        $this->handler(namers: [$this->namer('first')], ends: [$this->end('first')], exporters: [$this->exporter('spans')])->handleShutdown();

        $this->assertSame(['status code read', 'namer first', 'end first, root recording', 'span GET ended, bridge detached, budget not started', 'spans flushed, bridge detached, budget not started', 'summary spans'], $this->calls);
    }

    /**
     * Each namer, end, processor and export in its own rescue: a failing one is logged (the first) or counted (the
     * rest), and the next one runs. The count is the last line, after every summary.
     */
    #[Test]
    public function aFailureIsContainedAndTheNextStepRuns(): void
    {
        $logger = new Logger();
        $logger->addLogRecordProcessor($this->logRecordProcessor('logs', null, fail: true));
        $logger->addLogRecordProcessor($this->logRecordProcessor('more logs', null));
        $this->tracer->startSpan('GET', SpanKind::Server);
        $this->tracer->addSpanProcessor($this->spanProcessor('spans', null, fail: true, failOnEnd: true));
        $this->tracer->addSpanProcessor($this->spanProcessor('more spans', null));
        $meter = $this->meter();
        $meter->addMetricExporter($this->metricExporter('metrics', fail: true));
        $meter->addMetricExporter($this->metricExporter('more metrics'));

        $this->handler(
            namers: [$this->namer('first', fail: true), $this->namer('second')],
            ends: [$this->end('first', fail: true), $this->end('second')],
            logger: $logger,
            exporters: [$this->exporter('logs')],
            meter: $meter,
            httpResponseCode: function (): int {
                $this->calls[] = 'status code read';

                throw new \RuntimeException('status code failed');
            },
        )->handleShutdown();

        $this->assertSame([
            'status code read',
            'log: [wp-observability] RuntimeException: status code failed in ' . __FILE__ . ':%d',
            'namer first',
            'namer second',
            'end first, root recording',
            'end second, root recording',
            'span GET ended, bridge detached, budget not started',
            'span GET ended, bridge detached, budget not started',
            'logs flushed, bridge detached, budget not started',
            'more logs flushed, bridge detached, budget not started',
            'spans flushed, bridge detached, budget not started',
            'more spans flushed, bridge detached, budget not started',
            'metrics exported: wp.db.queries',
            'more metrics exported: wp.db.queries',
            'summary logs',
            'log: [wp-observability] 6 further failure(s) dropped in this request.',
        ], \array_map(static fn (string $line): string => (string) \preg_replace('/:\d+$/', ':%d', $line), $this->calls));
        $this->assertTrue($this->tracer->hasEnded());
    }

    /** With handlers and a tracer ended early, no status or namer runs: the raise still ran, first. */
    #[Test]
    public function theMemoryIsRaisedEvenWhenTheTracerEndedEarly(): void
    {
        $errorHandler = new ErrorHandler();
        $this->tracer->startSpan('GET', SpanKind::Server);
        $this->tracer->end();

        $this->handler(namers: [$this->namer('first', $errorHandler)], ends: [$this->end('first')], errorHandler: $errorHandler)->handleShutdown();

        $this->assertSame(['end first, root not recording'], $this->calls);
        $this->assertTrue($this->isReserveFreed($errorHandler));
    }

    /** A tracer ended before the final step (an integrator, a test): no status, no name, no misuse error of its own. */
    #[Test]
    public function anEndedTracerIsNeitherGivenAStatusNorNamed(): void
    {
        $this->tracer->startSpan('GET', SpanKind::Server);
        $this->tracer->end();

        $this->handler(namers: [$this->namer('first')], ends: [$this->end('first')])->handleShutdown();

        $this->assertSame(['end first, root not recording'], $this->calls);
    }

    /** The tracer is asked first: one ended before any span started has no root to ask, and the step goes on. */
    #[Test]
    public function aTracerEndedWithoutARootIsNotAskedForIt(): void
    {
        $this->tracer->end();

        $this->handler(namers: [$this->namer('first')], exporters: [$this->exporter('spans')])->handleShutdown();

        $this->assertSame(['summary spans'], $this->calls);
    }

    /** A root ended directly, its tracer still open: the same, and the tracer ends with the step. */
    #[Test]
    public function aRootEndedDirectlyIsNeitherGivenAStatusNorNamed(): void
    {
        $this->tracer->startSpan('GET', SpanKind::Server)->end();

        $this->handler(namers: [$this->namer('first')], ends: [$this->end('first')])->handleShutdown();

        $this->assertSame(['end first, root not recording'], $this->calls);
        $this->assertTrue($this->tracer->hasEnded());
    }

    /**
     * One collection for every exporter, the batch given to the second although the first threw: each export is
     * contained on its own. Collected per exporter, the second would get an empty batch.
     */
    #[Test]
    public function theMetricsStepGivesEveryExporterTheOneCollectionAndContainsEachExport(): void
    {
        $meter = $this->meter();
        $meter->addMetricExporter($this->metricExporter('first', fail: true));
        $recording = new RecordingMetricExporter();
        $meter->addMetricExporter($recording);
        $this->tracer->startSpan('GET', SpanKind::Server);

        $this->handler(meter: $meter)->handleShutdown();

        $this->assertCount(1, $recording->batches);
        $this->assertSame(['wp.db.queries'], \array_map(static fn (Metric $metric): string => $metric->name, $recording->batches[0]));
        $this->assertSame(['status code read', 'first exported: wp.db.queries', 'log: [wp-observability] RuntimeException: first failed in ' . __FILE__ . ':%d'], \array_map(static fn (string $line): string => (string) \preg_replace('/:\d+$/', ':%d', $line), $this->calls));
        $this->assertSame([], $meter->collect(), 'collected once');
    }

    /** A collection that throws is contained, and nothing is exported: no exporter is called with what it did not give. */
    #[Test]
    public function aFailedCollectionExportsNothing(): void
    {
        $meter = new Meter($this->brokenClock());
        $meter->createCounter('wp.db.queries')->add(3);
        $recording = new RecordingMetricExporter();
        $meter->addMetricExporter($recording);
        $this->tracer->startSpan('GET', SpanKind::Server);

        $this->handler(meter: $meter)->handleShutdown();

        $this->assertSame([], $recording->batches);
        $this->assertCount(2, $this->calls, 'one failure, the collection, and no export attempted after it');
        $this->assertStringContainsString('The clock cannot be read.', $this->calls[1]);
    }

    /** A meter without an exporter recorded nothing, since it has no processor either: it is not even collected. */
    #[Test]
    public function aMeterWithoutAnExporterIsNotCollected(): void
    {
        $this->tracer->startSpan('GET', SpanKind::Server);

        $this->handler(meter: new Meter($this->brokenClock()))->handleShutdown();

        $this->assertSame(['status code read'], $this->calls);
    }

    /** @return iterable<string, array{?RequestContext, int, ?StatusCode}> */
    public static function statuses(): iterable
    {
        yield 'front, 200' => [RequestContext::Front, 200, null];
        yield 'front, 302' => [RequestContext::Front, 302, null];
        yield 'front, 499' => [RequestContext::Front, 499, null];
        yield 'front, 500' => [RequestContext::Front, 500, StatusCode::Error];
        yield 'rest, 503' => [RequestContext::Rest, 503, StatusCode::Error];
        yield 'no context, 500' => [null, 500, StatusCode::Error];
    }

    #[Test]
    #[DataProvider('statuses')]
    public function theStatusCodeIsWrittenAndA5xxIsAnError(?RequestContext $context, int $status, ?StatusCode $code): void
    {
        $root = $this->root($context);

        $this->handleShutdownWithStatus($status);

        $this->assertSame($status, $root->getAttributes()->get('http.response.status_code'));
        $this->assertSame($code ?? StatusCode::Unset, $root->getStatus()->code);
        // The step's own error carries no description: the response says nothing more.
        $this->assertSame('', $root->getStatus()->description);
        $this->assertSame(['status code read'], $this->calls);
    }

    #[Test]
    public function aWpCliRunIsNoHttpRequest(): void
    {
        // http_response_code() answers under WP-CLI once status_header() ran (wp_redirect() does).
        $root = $this->root(RequestContext::WpCli);

        $this->handleShutdownWithStatus(500);

        $this->assertFalse($root->getAttributes()->has('http.response.status_code'));
        $this->assertSame(StatusCode::Unset, $root->getStatus()->code);
        $this->assertSame([], $this->calls, 'not asked');
    }

    /** @return iterable<string, array{bool}> */
    public static function noStatus(): iterable
    {
        // false under the CLI without a status; true when PHP has none to report but was asked to set one.
        yield 'false' => [false];
        yield 'true' => [true];
    }

    #[Test]
    #[DataProvider('noStatus')]
    public function aStatusThatIsNoNumberWritesNothing(bool $status): void
    {
        $root = $this->root(RequestContext::Front);

        $this->handleShutdownWithStatus($status);

        $this->assertFalse($root->getAttributes()->has('http.response.status_code'));
        $this->assertSame(StatusCode::Unset, $root->getStatus()->code);
    }

    #[Test]
    public function anErrorStatusAlreadySetKeepsItsDescription(): void
    {
        // An error that ended the request set it, with its message.
        $root = $this->root(RequestContext::Front);
        $root->setStatus(StatusData::error('Call to undefined function wpobs()'));

        $this->handleShutdownWithStatus(500);

        $this->assertSame(500, $root->getAttributes()->get('http.response.status_code'));
        $this->assertSame(StatusCode::Error, $root->getStatus()->code);
        $this->assertSame('Call to undefined function wpobs()', $root->getStatus()->description);
    }

    #[Test]
    public function anOkStatusGivesWayToA5xx(): void
    {
        $root = $this->root(RequestContext::Front);
        $root->setStatus(StatusData::ok());

        $this->handleShutdownWithStatus(500);

        $this->assertSame(StatusCode::Error, $root->getStatus()->code);
        $this->assertSame('', $root->getStatus()->description);
    }

    #[Test]
    public function anErrorStatusIsKeptUnderA4xx(): void
    {
        $root = $this->root(RequestContext::Front);
        $root->setStatus(StatusData::error('boom'));

        $this->handleShutdownWithStatus(404);

        $this->assertSame(404, $root->getAttributes()->get('http.response.status_code'));
        $this->assertSame('boom', $root->getStatus()->description);
    }

    /**
     * A handler with the given parts, the others empty: no namer, no end, no exporter, no meter, no recorder, no bridge,
     * no handlers, no finish call; the status read journaled and 200.
     *
     * @param list<TransactionNamerInterface> $namers
     * @param list<object> $ends
     * @param list<object> $exporters
     * @param ?\Closure(): (int|bool) $httpResponseCode
     */
    private function handler(
        array $namers = [],
        array $ends = [],
        ?Logger $logger = null,
        ?PsrLogger $psrLogger = null,
        array $exporters = [],
        ?Deadline $deadline = null,
        ?Meter $meter = null,
        ?ChannelLogger $channelLogger = null,
        ?Configurator $openTelemetry = null,
        ?ErrorHandler $errorHandler = null,
        ?\Closure $httpResponseCode = null,
    ): ShutdownHandler {

        $logger ??= new Logger();

        return new ShutdownHandler(
            $this->rescue,
            $this->tracer,
            $namers,
            $ends,
            $logger,
            $psrLogger ?? $this->psrLogger($logger, new LogRecordLimits()),
            $exporters,
            $deadline ?? new Deadline($this->clock),
            $meter,
            $channelLogger,
            $openTelemetry,
            $errorHandler,
            // The test process has no finish-request function: the call is the child processes' to prove.
            true,
            $httpResponseCode ?? function () use ($errorHandler): int {
                $this->calls[] = 'status code read' . ($errorHandler instanceof ErrorHandler ? ($this->isReserveFreed($errorHandler) ? ', reserve freed' : ', reserve held') : '');

                return 200;
            },
        );
    }

    private function root(?RequestContext $context): Span
    {
        $attributes = $context instanceof RequestContext ? Attributes::create([RequestContext::ATTRIBUTE => $context->value]) : null;

        return $this->tracer->startSpan('GET', SpanKind::Server, attributes: $attributes);
    }

    private function handleShutdownWithStatus(int|bool $status): void
    {
        $this->handler(httpResponseCode: function () use ($status): int|bool {
            $this->calls[] = 'status code read';

            return $status;
        })->handleShutdown();
    }

    private function recordingLogger(): AbstractLogger
    {
        return new class (function (string $line): void {
            $this->calls[] = $line;
        }) extends AbstractLogger {
            /** @param \Closure(string): void $write */
            public function __construct(private readonly \Closure $write)
            {
            }

            public function log(mixed $level, string|\Stringable $message, array $context = []): void
            {
                ($this->write)('log: ' . $message);
            }
        };
    }

    /** Whether the handlers' reserve is freed, read through a closure bound to the class: nothing exposes it. */
    private function isReserveFreed(ErrorHandler $errorHandler): bool
    {
        $read = \Closure::bind(static fn (ErrorHandler $handler): array => $handler->reservedMemory, null, ErrorHandler::class);
        $this->assertInstanceOf(\Closure::class, $read);

        return $read($errorHandler) === [];
    }

    private function namer(string $name, ?ErrorHandler $errorHandler = null, bool $fail = false): TransactionNamerInterface
    {
        return new readonly class (function () use ($name, $errorHandler, $fail): void {
            $this->calls[] = 'namer ' . $name . ($errorHandler instanceof ErrorHandler ? ($this->isReserveFreed($errorHandler) ? ', reserve freed' : ', reserve held') : '');
            if ($fail) {
                throw new \RuntimeException('namer ' . $name . ' failed');
            }
        }) implements TransactionNamerInterface {
            /** @param \Closure(): void $callback */
            public function __construct(private \Closure $callback)
            {
            }

            public function nameTransaction(): void
            {
                ($this->callback)();
            }
        };
    }

    /** One of the ends, duck-typed: whether the root still records when it is closed. */
    private function end(string $name, bool $fail = false): object
    {
        return new readonly class (function () use ($name, $fail): void {
            $this->calls[] = 'end ' . $name . ($this->tracer->getRootSpan()->isRecording() ? ', root recording' : ', root not recording');
            if ($fail) {
                throw new \RuntimeException('end ' . $name . ' failed');
            }
        }) {
            /** @param \Closure(): void $callback */
            public function __construct(private \Closure $callback)
            {
            }

            public function end(): void
            {
                ($this->callback)();
            }
        };
    }

    /** One of the exporters, duck-typed: its summary. */
    private function exporter(string $name): object
    {
        return new readonly class (function () use ($name): void {
            $this->calls[] = 'summary ' . $name;
        }) {
            /** @param \Closure(): void $callback */
            public function __construct(private \Closure $callback)
            {
            }

            public function reportDropped(): void
            {
                ($this->callback)();
            }
        };
    }

    /** What the bridge and the budget are at a moment: the bridge attached or not, the budget started or not. */
    private function state(?Deadline $deadline): string
    {
        return (Context::storage()->scope() instanceof ContextStorageScopeInterface ? ', bridge attached' : ', bridge detached')
            . ($deadline?->hasStarted() === true ? ', budget started' : ', budget not started');
    }

    private function spanProcessor(string $name, ?Deadline $deadline, bool $fail = false, bool $failOnEnd = false): SpanProcessorInterface
    {
        return new readonly class (function (SpanData $span) use ($deadline, $failOnEnd): void {
            $this->calls[] = 'span ' . $span->name . ' ended' . $this->state($deadline);
            if ($failOnEnd) {
                throw new \RuntimeException('onEnd failed');
            }
        }, function () use ($name, $deadline, $fail): void {
            $this->calls[] = $name . ' flushed' . $this->state($deadline);
            if ($fail) {
                throw new \RuntimeException($name . ' failed');
            }
        }) implements SpanProcessorInterface {
            /**
             * @param \Closure(SpanData): void $onEnd
             * @param \Closure(): void $onFlush
             */
            public function __construct(
                private \Closure $onEnd,
                private \Closure $onFlush,
            ) {
            }

            public function onEnd(SpanData $span): void
            {
                ($this->onEnd)($span);
            }

            public function forceFlush(): void
            {
                ($this->onFlush)();
            }
        };
    }

    private function logRecordProcessor(string $name, ?Deadline $deadline, bool $fail = false): LogRecordProcessorInterface
    {
        return new readonly class (function () use ($name, $deadline, $fail): void {
            $this->calls[] = $name . ' flushed' . $this->state($deadline);
            if ($fail) {
                throw new \RuntimeException($name . ' failed');
            }
        }) implements LogRecordProcessorInterface {
            /** @param \Closure(): void $onFlush */
            public function __construct(private \Closure $onFlush)
            {
            }

            public function onEmit(LogRecord $record): void
            {
            }

            public function forceFlush(): void
            {
                ($this->onFlush)();
            }
        };
    }

    private function metricExporter(string $name, bool $fail = false): MetricExporterInterface
    {
        return new readonly class (function (iterable $batch) use ($name, $fail): void {
            $names = [];
            foreach ($batch as $metric) {
                $names[] = $metric->name;
            }
            $this->calls[] = $name . ' exported: ' . \implode(', ', $names);
            if ($fail) {
                throw new \RuntimeException($name . ' failed');
            }
        }) implements MetricExporterInterface {
            /** @param \Closure(iterable<Metric>): void $onExport */
            public function __construct(private \Closure $onExport)
            {
            }

            public function export(iterable $batch): void
            {
                ($this->onExport)($batch);
            }
        };
    }

    /** A meter holding one point, without an exporter yet. */
    private function meter(): Meter
    {
        $meter = new Meter($this->clock);
        $meter->createCounter('wp.db.queries')->add(3);

        return $meter;
    }

    private function psrLogger(Logger $logger, LogRecordLimits $limits): PsrLogger
    {
        return new PsrLogger(
            $this->rescue,
            $this->clock,
            static fn (array $context): Attributes => Attributes::create([]),
            // No record is emitted here: the logger only reports what its limits dropped.
            static fn (\Throwable $throwable): ExceptionData => throw $throwable,
            $logger,
            $this->tracer,
            limits: $limits,
        );
    }

    /** A clock that fails at every read: a collection that cannot be stamped. */
    private function brokenClock(): ClockInterface
    {
        return new class implements ClockInterface {
            public function now(): int
            {
                throw new \RuntimeException('The clock cannot be read.');
            }
        };
    }
}
