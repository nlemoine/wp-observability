<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Export\Otlp;

use ColinODell\PsrTestLogger\TestLogger;
use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Exception\LogicException;
use n5s\WpObservability\Exception\TransportException;
use n5s\WpObservability\Export\Otlp\ExportReport;
use n5s\WpObservability\Export\Otlp\Signal;
use n5s\WpObservability\Rescue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * The rule of the telling at the report's own door: each row is a list of steps, what the exporter tells the report,
 * and every line they give, word for word, with its level and its context.
 *
 * Steps: ['fail', retryable, items, items not attempted after it], ['answer', body or null, items], ['drop', items],
 * ['report']. A failure's message is E400, or E503 when it may pass.
 *
 * @phpstan-type Step array{0: 'fail', 1: bool, 2: int, 3: int}|array{0: 'answer', 1: ?string, 2: int}|array{0: 'drop', 1: int}|array{0: 'report'}
 * @phpstan-type Line array{string, string, array<mixed>}
 */
final class ExportReportTest extends TestCase
{
    private const string P = '[wp-observability] ';

    private const string MESSAGE = '{"partialSuccess":{"errorMessage":"slow down"}}';

    private TestLogger $logger;

    protected function setUp(): void
    {
        $this->logger = new TestLogger();
    }

    /** A partial success rejecting $rejected items in $field, with a message when one is given. */
    private static function partial(string $field, int $rejected, ?string $message = null): string
    {
        return \json_encode(['partialSuccess' => [$field => (string) $rejected] + ($message === null ? [] : ['errorMessage' => $message])], \JSON_THROW_ON_ERROR);
    }

    /** @return Line the log records' summary */
    private static function logsSummary(int $failed, int $skipped, int $lost, int $rejected, int $messages): array
    {
        return [
            'warning',
            self::P . \sprintf('Log record export: %d request(s) failed, %d not attempted, %d log record(s) lost, %d rejected by the receiver, %d receiver message(s) without rejected log records.', $failed, $skipped, $lost, $rejected, $messages),
            ['count' => $lost + $rejected],
        ];
    }

    /** @param list<Step> $steps */
    private function tell(ExportReport $report, array $steps): void
    {
        foreach ($steps as $step) {
            match ($step[0]) {
                'fail' => $report->reportFailure(new TransportException($step[1] ? 'E503' : 'E400', $step[1]), $step[2], $step[3]),
                'answer' => $report->readResponse($step[1], $step[2]),
                'drop' => $report->drop($step[1]),
                'report' => $report->reportDropped(),
            };
        }
    }

    /** @return list<Line> each line said: level, message, context */
    private function lines(): array
    {
        return \array_map(static fn (array $record): array => [(string) $record['level'], (string) $record['message'], $record['context']], $this->logger->records);
    }

    /** @return iterable<string, array{Signal, ?int, list<Step>, list<Line>}> */
    public static function rows(): iterable
    {
        $p = self::P;
        $summary = self::logsSummary(...);
        $partial = self::partial(...);
        yield 'nothing happened: nothing said' => [Signal::Logs, 2, [['report']], []];
        yield 'a full success and no answer: nothing said' => [Signal::Logs, 2, [['answer', null, 2], ['answer', '{}', 600], ['report']], []];
        yield 'an answer that is no partial success: nothing said' => [Signal::Logs, 2, [
            ['answer', 'OK', 2],
            ['answer', '{"partialSuccess":{}}', 2],
            ['answer', '"partialSuccess"', 2],
            ['answer', $partial('rejectedLogRecords', 0), 2],
            ['report'],
        ], [],];
        yield 'another signal\'s field is not this one\'s' => [Signal::Logs, 2, [['answer', $partial('rejectedSpans', 1), 2], ['report']], []];
        yield 'one refusal says everything in its line' => [Signal::Logs, 2, [['fail', false, 2, 0], ['report']], [['error', $p . '2 log record(s) lost: E400', ['count' => 2]]]];
        yield 'a failure that may pass names what was not attempted' => [Signal::Logs, 2, [['fail', true, 2, 3], ['report']], [['error', $p . '5 log record(s) lost, 3 of them in 2 request(s) not attempted after this one: E503', ['count' => 5]]]];
        yield 'a failure that may pass on the last request: nothing not attempted' => [Signal::Logs, 2, [['fail', true, 1, 0], ['report']], [['error', $p . '1 log record(s) lost: E503', ['count' => 1]]]];
        yield 'later failures are counted, then said once' => [Signal::Logs, 1, [
            ['fail', false, 1, 0],
            ['fail', false, 1, 0],
            ['fail', true, 1, 0],
            ['report'],
            ['report'],
        ], [['error', $p . '1 log record(s) lost: E400', ['count' => 1]], $summary(3, 0, 3, 0, 0)],];
        yield 'the requests not attempted add up' => [Signal::Logs, 2, [['fail', true, 2, 4], ['fail', true, 1, 1], ['report']], [
            ['error', $p . '6 log record(s) lost, 4 of them in 2 request(s) not attempted after this one: E503', ['count' => 6]],
            $summary(2, 3, 8, 0, 0),
        ],];
        yield 'a partial success with a message' => [Signal::Logs, 2, [['answer', $partial('rejectedLogRecords', 1, 'bad item'), 2], ['report']], [['error', $p . '1 of 2 log record(s) rejected by the receiver: "bad item"', ['count' => 1]]]];
        yield 'a partial success without a message ends with a full stop' => [Signal::Logs, 2, [['answer', $partial('rejectedLogRecords', 1), 2]], [['error', $p . '1 of 2 log record(s) rejected by the receiver.', ['count' => 1]]]];
        yield 'a rejected count is capped at the request' => [Signal::Logs, 2, [['answer', '{"partialSuccess":{"rejectedLogRecords":9}}', 5]], [['error', $p . '5 of 5 log record(s) rejected by the receiver.', ['count' => 5]]]];
        yield 'a receiver\'s message with a line break stays one line' => [Signal::Logs, 2, [['answer', $partial('rejectedLogRecords', 1, "bad\n" . $p . 'forged'), 2]], [['error', $p . '1 of 2 log record(s) rejected by the receiver: "bad\n' . $p . 'forged"', ['count' => 1]]]];
        yield 'later partial successes are counted, then said once' => [Signal::Logs, 2, [
            ['answer', $partial('rejectedLogRecords', 1, 'first'), 2],
            ['answer', $partial('rejectedLogRecords', 2, 'second'), 2],
            ['report'],
            ['report'],
        ], [['error', $p . '1 of 2 log record(s) rejected by the receiver: "first"', ['count' => 1]], $summary(0, 0, 0, 3, 0)],];
        yield 'messages alone are said once and never make the summary speak' => [Signal::Logs, 2, [
            ['answer', self::MESSAGE, 2],
            ['answer', '{"partialSuccess":{"rejectedLogRecords":"0","errorMessage":"again"}}', 1],
            ['report'],
        ], [['warning', $p . 'The receiver accepted 2 log record(s) with a message: "slow down"', ['count' => 0]]],];
        yield 'the summary counts the messages when it speaks' => [Signal::Logs, 1, [
            ['answer', self::MESSAGE, 1],
            ['answer', self::MESSAGE, 1],
            ['fail', false, 1, 0],
            ['fail', false, 1, 0],
            ['report'],
        ], [
            ['warning', $p . 'The receiver accepted 1 log record(s) with a message: "slow down"', ['count' => 0]],
            ['error', $p . '1 log record(s) lost: E400', ['count' => 1]],
            $summary(2, 0, 2, 0, 2),
        ],];
        yield 'a failure and a partial success each said by their line leave no summary' => [Signal::Logs, 2, [
            ['fail', false, 2, 0],
            ['answer', $partial('rejectedLogRecords', 1), 2],
            ['answer', self::MESSAGE, 2],
            ['report'],
        ], [
            ['error', $p . '2 log record(s) lost: E400', ['count' => 2]],
            ['error', $p . '1 of 2 log record(s) rejected by the receiver.', ['count' => 1]],
            ['warning', $p . 'The receiver accepted 2 log record(s) with a message: "slow down"', ['count' => 0]],
        ],];
        yield 'items dropped without a request are said by the summary alone' => [Signal::Logs, 2, [['drop', 3], ['report'], ['report']], [$summary(0, 0, 3, 0, 0)]];
        yield 'dropped after a failure: the summary adds them' => [Signal::Logs, 2, [['fail', false, 2, 0], ['drop', 3], ['report']], [['error', $p . '2 log record(s) lost: E400', ['count' => 2]], $summary(1, 0, 5, 0, 0)]];
        yield 'dropped before the first failure: the line does not hide them' => [Signal::Logs, 2, [['drop', 3], ['fail', false, 1, 0], ['report']], [['error', $p . '1 log record(s) lost: E400', ['count' => 1]], $summary(1, 0, 4, 0, 0)]];
        yield 'dropped before a first failure that leaves requests not attempted' => [Signal::Logs, 1, [['drop', 3], ['fail', true, 1, 2], ['report']], [
            ['error', $p . '3 log record(s) lost, 2 of them in 2 request(s) not attempted after this one: E503', ['count' => 3]],
            $summary(1, 2, 6, 0, 0),
        ],];
        yield 'dropped twice before the first failure' => [Signal::Logs, 1, [['drop', 1], ['drop', 2], ['fail', false, 1, 0], ['report']], [['error', $p . '1 log record(s) lost: E400', ['count' => 1]], $summary(1, 0, 4, 0, 0)]];
        yield 'a partial success, dropped, then the first failure' => [Signal::Logs, 1, [
            ['answer', $partial('rejectedLogRecords', 1), 1],
            ['drop', 3],
            ['fail', false, 1, 0],
            ['report'],
        ], [
            ['error', $p . '1 of 1 log record(s) rejected by the receiver.', ['count' => 1]],
            ['error', $p . '1 log record(s) lost: E400', ['count' => 1]],
            $summary(1, 0, 4, 1, 0),
        ],];
        yield 'dropped before the first partial success' => [Signal::Logs, 2, [['drop', 3], ['answer', $partial('rejectedLogRecords', 1), 2], ['report']], [
            ['error', $p . '1 of 2 log record(s) rejected by the receiver.', ['count' => 1]],
            $summary(0, 0, 3, 1, 0),
        ],];
        yield 'dropped, said by a summary, then the first failure: nothing more to say' => [Signal::Logs, 2, [['drop', 3], ['report'], ['fail', true, 2, 1], ['report']], [
            $summary(0, 0, 3, 0, 0),
            ['error', $p . '3 log record(s) lost, 1 of them in 1 request(s) not attempted after this one: E503', ['count' => 3]],
        ],];
        yield 'dropped between two summaries' => [Signal::Logs, 1, [['fail', false, 1, 0], ['fail', false, 1, 0], ['report'], ['drop', 2], ['report'], ['report']], [
            ['error', $p . '1 log record(s) lost: E400', ['count' => 1]],
            $summary(2, 0, 2, 0, 0),
            $summary(2, 0, 4, 0, 0),
        ],];
        yield 'a summary is said again only after a new loss' => [Signal::Logs, 2, [
            ['fail', false, 1, 0],
            ['fail', false, 1, 0],
            ['report'],
            ['report'],
            ['answer', self::MESSAGE, 2],
            ['report'],
            ['fail', false, 1, 0],
            ['report'],
        ], [
            ['error', $p . '1 log record(s) lost: E400', ['count' => 1]],
            $summary(2, 0, 2, 0, 0),
            ['warning', $p . 'The receiver accepted 2 log record(s) with a message: "slow down"', ['count' => 0]],
            $summary(3, 0, 3, 0, 1),
        ],];
        yield 'a rejection after a summary speaks again' => [Signal::Logs, 2, [['drop', 1], ['report'], ['answer', $partial('rejectedLogRecords', 1), 2], ['answer', $partial('rejectedLogRecords', 2), 2], ['report']], [
            $summary(0, 0, 1, 0, 0),
            ['error', $p . '1 of 2 log record(s) rejected by the receiver.', ['count' => 1]],
            $summary(0, 0, 1, 3, 0),
        ],];
    }

    /**
     * @param list<Step> $steps
     * @param list<Line> $expected
     */
    #[Test]
    #[DataProvider('rows')]
    public function theStepsGiveTheseLines(Signal $signal, ?int $batchSize, array $steps, array $expected): void
    {
        $this->tell(new ExportReport($signal, new Rescue($this->logger), $batchSize), $steps);

        $this->assertSame($expected, $this->lines());
    }

    /** @return iterable<string, array{Signal, ?int, list<Line>}> */
    public static function words(): iterable
    {
        $p = self::P;
        yield 'traces' => [Signal::Traces, 2, [
            ['error', $p . '3 span(s) lost, 1 of them in 1 request(s) not attempted after this one: E503', ['count' => 3]],
            ['error', $p . '1 of 2 span(s) rejected by the receiver: "too old"', ['count' => 1]],
            ['warning', $p . 'The receiver accepted 2 span(s) with a message: "slow down"', ['count' => 0]],
            ['warning', $p . 'Span export: 2 request(s) failed, 1 not attempted, 5 span(s) lost, 1 rejected by the receiver, 1 receiver message(s) without rejected spans.', ['count' => 6]],
        ],];
        yield 'logs' => [Signal::Logs, 2, [
            ['error', $p . '3 log record(s) lost, 1 of them in 1 request(s) not attempted after this one: E503', ['count' => 3]],
            ['error', $p . '1 of 2 log record(s) rejected by the receiver: "too old"', ['count' => 1]],
            ['warning', $p . 'The receiver accepted 2 log record(s) with a message: "slow down"', ['count' => 0]],
            ['warning', $p . 'Log record export: 2 request(s) failed, 1 not attempted, 5 log record(s) lost, 1 rejected by the receiver, 1 receiver message(s) without rejected log records.', ['count' => 6]],
        ],];
        // No batch: nothing is ever "not attempted", and the summary does not say it.
        yield 'metrics' => [Signal::Metrics, null, [
            ['error', $p . '2 data point(s) lost: E503', ['count' => 2]],
            ['error', $p . '1 of 2 data point(s) rejected by the receiver: "too old"', ['count' => 1]],
            ['warning', $p . 'The receiver accepted 2 data point(s) with a message: "slow down"', ['count' => 0]],
            ['warning', $p . 'Metric export: 2 request(s) failed, 4 data point(s) lost, 1 rejected by the receiver, 1 receiver message(s) without rejected data points.', ['count' => 5]],
        ],];
        yield 'traces without a batch size' => [Signal::Traces, null, [
            ['error', $p . '2 span(s) lost: E503', ['count' => 2]],
            ['error', $p . '1 of 2 span(s) rejected by the receiver: "too old"', ['count' => 1]],
            ['warning', $p . 'The receiver accepted 2 span(s) with a message: "slow down"', ['count' => 0]],
            ['warning', $p . 'Span export: 2 request(s) failed, 4 span(s) lost, 1 rejected by the receiver, 1 receiver message(s) without rejected spans.', ['count' => 5]],
        ],];
    }

    /**
     * Each signal's words in its four lines and its summary: a failure that may pass (one item not attempted when the
     * export cuts batches), a partial success, a message, a refusal of two items, the summary.
     *
     * @param list<Line> $expected
     */
    #[Test]
    #[DataProvider('words')]
    public function eachSignalSaysItsOwnWords(Signal $signal, ?int $batchSize, array $expected): void
    {
        $this->tell(new ExportReport($signal, new Rescue($this->logger), $batchSize), [
            ['fail', true, 2, $batchSize === null ? 0 : 1],
            ['answer', self::partial($signal->getRejectedField(), 1, 'too old'), 2],
            ['answer', self::MESSAGE, 2],
            ['fail', false, 2, 0],
            ['report'],
        ]);

        $this->assertSame($expected, $this->lines());
    }

    /** @return iterable<string, array{int, int, int}> the batch size, the items not attempted, the requests they were */
    public static function requestsNotAttempted(): iterable
    {
        yield 'batches of 1' => [1, 3, 3];
        yield 'batches of 2, without a remainder' => [2, 4, 2];
        yield 'batches of 2, with a remainder' => [2, 5, 3];
        yield 'batches of 512, without a remainder' => [512, 1024, 2];
        yield 'batches of 512, with a remainder' => [512, 513, 2];
        yield 'batches of 512, fewer items than a batch' => [512, 1, 1];
        yield 'the largest batch size' => [\PHP_INT_MAX, 7, 1];
        yield 'the largest batch size, a million items' => [\PHP_INT_MAX, 1_000_000, 1];
    }

    #[Test]
    #[DataProvider('requestsNotAttempted')]
    public function theItemsNotAttemptedAreCountedInRequestsOfTheBatchSize(int $batchSize, int $skipped, int $requests): void
    {
        $report = new ExportReport(Signal::Traces, new Rescue($this->logger), $batchSize);

        $report->reportFailure(new TransportException('E503', true), 2, $skipped);
        $report->reportFailure(new TransportException('E503', true), 1, $skipped);
        $report->reportDropped();

        $this->assertSame([
            ['error', \sprintf('%s%d span(s) lost, %d of them in %d request(s) not attempted after this one: E503', self::P, $skipped + 2, $skipped, $requests), ['count' => $skipped + 2]],
            ['warning', \sprintf('%sSpan export: 2 request(s) failed, %d not attempted, %d span(s) lost, 0 rejected by the receiver, 0 receiver message(s) without rejected spans.', self::P, 2 * $requests, 2 * $skipped + 3), ['count' => 2 * $skipped + 3]],
        ], $this->lines());
    }

    /** @return iterable<string, array{int}> */
    public static function invalidBatchSizes(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-1];
        yield 'the smallest integer' => [\PHP_INT_MIN];
    }

    #[Test]
    #[DataProvider('invalidBatchSizes')]
    public function aBatchSizeBelowOneIsRefused(int $batchSize): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The batch size must be at least 1, ' . $batchSize . ' given.');

        new ExportReport(Signal::Traces, new Rescue(), $batchSize);
    }

    /** @return iterable<string, array{?int}> */
    public static function validBatchSizes(): iterable
    {
        yield 'none' => [null];
        yield 'one' => [1];
    }

    #[Test]
    #[DataProvider('validBatchSizes')]
    public function aBatchSizeOfOneOrNoneIsAccepted(?int $batchSize): void
    {
        $report = new ExportReport(Signal::Traces, new Rescue($this->logger), $batchSize);
        $report->reportFailure(new TransportException('E400'), 1);

        $this->assertSame([['error', self::P . '1 span(s) lost: E400', ['count' => 1]]], $this->lines());
    }

    #[Test]
    public function itemsNotAttemptedWithoutABatchSizeAreALogicError(): void
    {
        $report = new ExportReport(Signal::Metrics, new Rescue($this->logger));

        try {
            $report->reportFailure(new TransportException('E503', true), 1, 1);
            $this->fail('An export without batches has no request left unattempted.');
        } catch (LogicException $exception) {
            $this->assertSame('An export without batches leaves no request unattempted.', $exception->getMessage());
        }
        $report->reportDropped();
        $this->assertSame([], $this->lines(), 'nothing counted');
    }

    /**
     * @return iterable<string, array{list<Step>, Step, list<Step>, list<Step>, list<Line>}> the steps before, the step
     *     whose first line the logger answers, what the logger tells the report from inside that line, the steps after
     *     it, and every line said
     */
    public static function reentries(): iterable
    {
        $p = self::P;
        $partial = self::partial('rejectedLogRecords', 1);
        // The same event again from inside the line: counted, never told a second time.
        yield 'the failure\'s line tells a failure' => [[], ['fail', false, 2, 0], [['fail', false, 2, 0]], [['report']], [
            ['error', $p . '2 log record(s) lost: E400', ['count' => 2]],
            self::logsSummary(2, 0, 4, 0, 0),
        ],];
        yield 'the partial success\'s line tells a partial success' => [[], ['answer', $partial, 2], [['answer', $partial, 2]], [['report']], [
            ['error', $p . '1 of 2 log record(s) rejected by the receiver.', ['count' => 1]],
            self::logsSummary(0, 0, 0, 2, 0),
        ],];
        // Messages alone never make the summary speak: a later refusal does, and its summary counts both messages.
        yield 'the message\'s line tells a message' => [[], ['answer', self::MESSAGE, 2], [['answer', self::MESSAGE, 2]], [['fail', false, 1, 0], ['fail', false, 1, 0], ['report']], [
            ['warning', $p . 'The receiver accepted 2 log record(s) with a message: "slow down"', ['count' => 0]],
            ['error', $p . '1 log record(s) lost: E400', ['count' => 1]],
            self::logsSummary(2, 0, 2, 0, 2),
        ],];
        // What a line says is marked as said before the line: a summary asked from inside it has nothing to add, then
        // or at the end.
        yield 'the failure\'s line asks for the summary' => [[], ['fail', true, 2, 3], [['report']], [['report']], [
            ['error', $p . '5 log record(s) lost, 3 of them in 2 request(s) not attempted after this one: E503', ['count' => 5]],
        ],];
        yield 'the partial success\'s line asks for the summary' => [[], ['answer', $partial, 2], [['report']], [['report']], [
            ['error', $p . '1 of 2 log record(s) rejected by the receiver.', ['count' => 1]],
        ],];
        yield 'the message\'s line asks for the summary' => [[], ['answer', self::MESSAGE, 2], [['report']], [['report']], [
            ['warning', $p . 'The receiver accepted 2 log record(s) with a message: "slow down"', ['count' => 0]],
        ],];
        yield 'the summary\'s line asks for the summary' => [[['drop', 3]], ['report'], [['report']], [['report']], [
            self::logsSummary(0, 0, 3, 0, 0),
        ],];
    }

    /**
     * A line that comes back (a site logger handing it to the package, whose export fails at once, or a logger that asks
     * for the summary) and tells the report something from inside the line: the counts and what the line says are
     * written before the line, so the report neither says it twice nor finds anything left to say.
     *
     * @param list<Step> $before
     * @param Step $step
     * @param list<Step> $inside
     * @param list<Step> $after
     * @param list<Line> $expected
     */
    #[Test]
    #[DataProvider('reentries')]
    public function aLineThatComesBackIsCountedNotToldAgain(array $before, array $step, array $inside, array $after, array $expected): void
    {
        $logger = new class ($this->logger) extends AbstractLogger {
            public ?\Closure $onLine = null;

            private int $depth = 0;

            public function __construct(private readonly TestLogger $logger)
            {
            }

            /** @param array<mixed> $context */
            public function log(mixed $level, string|\Stringable $message, array $context = []): void
            {
                $this->logger->log($level, $message, $context);
                // Bounded: a report that counted after its line would come back here without end.
                if (!$this->onLine instanceof \Closure || $this->depth > 2) {
                    return;
                }
                ++$this->depth;
                ($this->onLine)();
                --$this->depth;
            }
        };
        $report = new ExportReport(Signal::Logs, new Rescue($logger), 2);
        $this->tell($report, $before);
        $logger->onLine = fn () => $this->tell($report, $inside);

        $this->tell($report, [$step]);
        $logger->onLine = null;
        $this->tell($report, $after);

        $this->assertSame($expected, $this->lines());
    }

    #[Test]
    public function nothingIsThrownUnderARescueThatRethrows(): void
    {
        $logger = new class extends AbstractLogger {
            /** @param array<mixed> $context */
            public function log(mixed $level, string|\Stringable $message, array $context = []): void
            {
                throw new \RuntimeException('The site\'s logger failed.');
            }
        };
        $report = new ExportReport(Signal::Logs, new Rescue($logger, true), 1);
        $rethrowing = new ExportReport(Signal::Logs, new Rescue($this->logger, true), 1);
        $steps = [
            ['fail', true, 1, 2],
            ['fail', false, 1, 0],
            ['answer', self::partial('rejectedLogRecords', 1, 'm'), 1],
            ['answer', self::MESSAGE, 1],
            ['drop', 1],
            ['report'],
        ];

        $this->tell($report, $steps);
        $this->tell($rethrowing, $steps);

        $this->assertSame([
            ['error', self::P . '3 log record(s) lost, 2 of them in 2 request(s) not attempted after this one: E503', ['count' => 3]],
            ['error', self::P . '1 of 1 log record(s) rejected by the receiver: "m"', ['count' => 1]],
            ['warning', self::P . 'The receiver accepted 1 log record(s) with a message: "slow down"', ['count' => 0]],
            self::logsSummary(2, 2, 5, 1, 1),
        ], $this->lines());
    }
}
