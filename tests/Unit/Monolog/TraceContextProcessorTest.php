<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Monolog;

use Monolog\Handler\TestHandler;
use Monolog\Logger as MonologLogger;
use Monolog\LogRecord;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\Collectors;
use n5s\WpObservability\Monolog\TraceContextProcessor;
use n5s\WpObservability\Observability;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Tests\Support\Process;
use n5s\WpObservability\Tests\Support\RecordingHooks;
use n5s\WpObservability\Trace\Span;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * On a real Monolog logger with a TestHandler, read through the accessors Monolog 2 and 3 share (array access on the
 * records), so the same tests run on both majors: Monolog 2 in the main suite, 3 in the monolog-3 CI job.
 */
final class TraceContextProcessorTest extends TestCase
{
    private TestClock $clock;

    private TestHandler $handler;

    protected function setUp(): void
    {
        $this->clock = new TestClock(10_000_000_000);
        $this->handler = new TestHandler();
        // Under the Mantle bootstrap the suite's own boot set the accessor: "before any boot" starts from none.
        Observability::set(null);
    }

    protected function tearDown(): void
    {
        Observability::set(null);
    }

    private function tracer(bool $sampled = true): Tracer
    {
        $tracer = new Tracer($this->clock, TraceId::generate(), $sampled);
        $tracer->startSpan('GET');

        return $tracer;
    }

    private function observability(?Tracer $tracer): Observability
    {
        $rescue = new Rescue();

        return new Observability($rescue, $this->clock, new Collectors(), new RecordingHooks(), $tracer);
    }

    private function monolog(TraceContextProcessor $processor = new TraceContextProcessor()): MonologLogger
    {
        $logger = new MonologLogger('site', [$this->handler]);
        $logger->pushProcessor($processor);

        return $logger;
    }

    /**
     * @return array<mixed> the extra of each record the handler kept
     */
    private function extras(): array
    {
        $extras = [];
        foreach ($this->handler->getRecords() as $record) {
            $extras[] = $record['extra'];
        }

        return $extras;
    }

    /** @return array{trace_id: string, span_id: string, trace_flags: string} */
    private function fields(Tracer $tracer, Span $span, string $flags): array
    {
        return ['trace_id' => $tracer->getTraceId()->toString(), 'span_id' => $span->getSpanId()->toString(), 'trace_flags' => $flags];
    }

    #[Test]
    public function aRecordGetsTheThreeFieldsOfTheMoment(): void
    {
        $tracer = $this->tracer();
        Observability::set($this->observability($tracer));

        $this->monolog()->info('Order paid');

        $this->assertSame([$this->fields($tracer, $tracer->getRootSpan(), '01')], $this->extras());
        $extra = $this->extras()[0];
        $this->assertIsArray($extra);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $extra['trace_id']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $extra['span_id']);
    }

    #[Test]
    public function anUnsampledTraceGivesFlags00(): void
    {
        $tracer = $this->tracer(sampled: false);
        Observability::set($this->observability($tracer));

        $this->monolog()->info('Order paid');

        $this->assertSame([$this->fields($tracer, $tracer->getRootSpan(), '00')], $this->extras());
    }

    #[Test]
    public function theExtraTheRecordAlreadyHadIsKept(): void
    {
        $tracer = $this->tracer();
        Observability::set($this->observability($tracer));
        $logger = $this->monolog();
        // Monolog runs the processor pushed last first.
        $logger->pushProcessor(static function (array|LogRecord $record): array|LogRecord {
            $record['extra'] = ['request_id' => 'r-1'];

            return $record;
        });

        $logger->info('Order paid');

        $this->assertSame([['request_id' => 'r-1', ...$this->fields($tracer, $tracer->getRootSpan(), '01')]], $this->extras());
    }

    #[Test]
    public function twoRecordsInTwoSpansCarryTwoSpanIds(): void
    {
        $tracer = $this->tracer();
        Observability::set($this->observability($tracer));
        $logger = $this->monolog();

        $logger->info('before');
        $work = $tracer->startSpan('wp.rest.dispatch');
        $logger->info('inside');
        $work->end();

        $this->assertSame([$this->fields($tracer, $tracer->getRootSpan(), '01'), $this->fields($tracer, $work, '01')], $this->extras());
    }

    #[Test]
    public function withoutASpanContextNothingIsAddedAndNothingThrown(): void
    {
        $this->monolog()->info('before any boot');
        Observability::set($this->observability(null));
        $this->monolog()->info('on a disabled site');

        $this->assertSame([[], []], $this->extras());
    }

    #[Test]
    public function aProcessorBuiltBeforeTheBootReadsTheContextOfTheBoot(): void
    {
        $logger = $this->monolog();
        $logger->info('before the boot');
        $tracer = $this->tracer();
        Observability::set($this->observability($tracer));

        $logger->info('after the boot');

        $this->assertSame([[], $this->fields($tracer, $tracer->getRootSpan(), '01')], $this->extras());
    }

    #[Test]
    public function anObservabilityGivenToTheConstructorIsUsedInsteadOfTheAccessor(): void
    {
        Observability::set($this->observability($this->tracer()));
        $given = $this->tracer();

        $this->monolog(new TraceContextProcessor($this->observability($given)))->info('Order paid');

        $this->assertSame([$this->fields($given, $given->getRootSpan(), '01')], $this->extras());
    }

    #[Test]
    public function aPlainArrayGivenByHandGetsTheFields(): void
    {
        $tracer = $this->tracer();
        $processor = new TraceContextProcessor($this->observability($tracer));
        $fields = $this->fields($tracer, $tracer->getRootSpan(), '01');

        $this->assertSame(['message' => 'x', 'extra' => ['order' => 12, ...$fields]], $processor(['message' => 'x', 'extra' => ['order' => 12]]));
        $this->assertSame(['message' => 'x', 'extra' => $fields], $processor(['message' => 'x']), 'a record without extra');
        $this->assertSame(['extra' => $fields], $processor(['extra' => 'not an array']), 'an extra that is no array is replaced');
        $this->assertSame(['extra' => ['trace_id' => 'theirs']], (new TraceContextProcessor($this->observability(null)))(['extra' => ['trace_id' => 'theirs']]));
    }

    #[Test]
    public function theProcessorLoadsAndRunsWithoutMonolog(): void
    {
        $root = \dirname(__DIR__, 3);
        [$exitCode, $output, $errors] = Process::run([\PHP_BINARY, '-n', '-d', 'display_errors=stderr', $root . '/tests/fixtures/monolog/trace-context-processor.php', $root]);

        $this->assertSame(0, $exitCode, $errors . $output);
        $this->assertSame('', $errors);
        $result = \json_decode($output, true, flags: \JSON_THROW_ON_ERROR);
        $this->assertIsArray($result);
        $this->assertSame(['message' => 'Order paid', 'context' => [], 'extra' => ['order' => 12]], $result['before']);
        $this->assertIsArray($result['after']);
        $this->assertIsArray($result['after']['extra']);
        $this->assertSame(['order', 'trace_id', 'span_id', 'trace_flags'], \array_keys($result['after']['extra']));
        $this->assertSame('0af7651916cd43dd8448eb211c80319c', $result['after']['extra']['trace_id']);
        $this->assertSame([], $result['monolog'], 'nothing of Monolog loaded');
    }
}
