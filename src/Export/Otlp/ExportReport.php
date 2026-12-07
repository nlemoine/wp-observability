<?php

declare(strict_types=1);

namespace n5s\WpObservability\Export\Otlp;

use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Exception\LogicException;
use n5s\WpObservability\Exception\TransportException;
use n5s\WpObservability\Rescue;

/**
 * What one signal's export lost in this process, and the lines that tell it, after cboxdk's ExportReport and Sentry
 * PHP's client report. It sends nothing: its exporter tells it what happened (a request did not go through, a receiver
 * answered, items were lost without a request). The first failed request, the first partial success and the first
 * message without rejected items are each logged at once; the rest is counted, and reportDropped() says the totals when
 * the lines did not say everything. A first line marks as said what it says, never the running total: items lost to a
 * throwable before it were said by no line.
 *
 * Every count, and what a line is about to say, is written before the logger is called: a line that comes back as a log
 * record and fails its own export is counted, never told. The lines go through Rescue's error() and warning(): a failed
 * export is never thrown.
 */
final class ExportReport
{
    private int $failedRequestCount = 0;

    private int $skippedRequestCount = 0;

    private int $droppedCount = 0;

    private int $rejectedCount = 0;

    private int $warningCount = 0;

    /** @var array{int, int, int, int} what the lines said so far: failed and skipped requests, dropped and rejected items */
    private array $reportedCounts = [0, 0, 0, 0];

    /** @param ?int $maxExportBatchSize the items of one request at most; null for an export that sends no batches */
    public function __construct(
        private readonly Signal $signal,
        private readonly Rescue $rescue,
        private readonly ?int $maxExportBatchSize = null,
    ) {

        if ($maxExportBatchSize !== null && $maxExportBatchSize < 1) {
            throw new InvalidArgumentException(\sprintf('The batch size must be at least 1, %d given.', $maxExportBatchSize));
        }
    }

    /**
     * A request of $count items that did not go through: they are lost, and with them the $skipped items of the
     * requests not attempted after it. The first is logged.
     */
    public function reportFailure(TransportException $exception, int $count, int $skipped = 0): void
    {
        $skippedRequests = 0;
        if ($skipped !== 0) {
            if ($this->maxExportBatchSize === null) {
                throw new LogicException('An export without batches leaves no request unattempted.');
            }
            $skippedRequests = \intdiv($skipped, $this->maxExportBatchSize) + ($skipped % $this->maxExportBatchSize === 0 ? 0 : 1);
        }
        ++$this->failedRequestCount;
        $this->skippedRequestCount += $skippedRequests;
        $this->droppedCount += $count + $skipped;
        if ($this->failedRequestCount > 1) {
            return;
        }
        // Before the first failure no request was counted; items may have been, lost to a throwable no line said.
        $this->reportedCounts[0] = 1;
        $this->reportedCounts[1] = $skippedRequests;
        $this->reportedCounts[2] += $count + $skipped;
        $label = $this->signal->getItemLabel();
        $message = $skipped === 0
            ? \sprintf('[wp-observability] %d %s lost: %s', $count, $label, $exception->getMessage())
            : \sprintf('[wp-observability] %d %s lost, %d of them in %d request(s) not attempted after this one: %s', $count + $skipped, $label, $skipped, $skippedRequests, $exception->getMessage());
        $this->rescue->error($message, ['count' => $count + $skipped]);
    }

    /**
     * A receiver's answer to a request of $count items: a partial success is counted, never sent again; the first is
     * logged, and the first message without rejected items.
     */
    public function readResponse(?string $response, int $count): void
    {
        $partialSuccess = PartialSuccess::createFromResponse($response, $this->signal->getRejectedField(), $count);
        $rejected = $partialSuccess->rejectedCount;
        $quoted = $partialSuccess->getQuotedMessage();
        if ($rejected !== 0) {
            $isFirst = $this->rejectedCount === 0;
            $this->rejectedCount += $rejected;
            if (!$isFirst) {
                return;
            }
            $this->reportedCounts[3] = $rejected;
            $this->rescue->error(
                \sprintf('[wp-observability] %d of %d %s rejected by the receiver%s', $rejected, $count, $this->signal->getItemLabel(), $quoted === null ? '.' : ': ' . $quoted),
                ['count' => $rejected],
            );

            return;
        }
        if ($quoted === null || ++$this->warningCount > 1) {
            return;
        }
        $this->rescue->warning(\sprintf('[wp-observability] The receiver accepted %d %s with a message: %s', $count, $this->signal->getItemLabel(), $quoted), ['count' => 0]);
    }

    /** Items no request carried, lost to a throwable that is no TransportException: the caller's Rescue tells it. */
    public function drop(int $count): void
    {
        $this->droppedCount += $count;
    }

    /** One line with the totals of the process, once, when the first lines did not say everything. */
    public function reportDropped(): void
    {
        $counts = [$this->failedRequestCount, $this->skippedRequestCount, $this->droppedCount, $this->rejectedCount];
        if ($counts === $this->reportedCounts) {
            return;
        }
        $this->reportedCounts = $counts;
        [$subject, $items] = match ($this->signal) {
            Signal::Traces => ['Span', 'spans'],
            Signal::Logs => ['Log record', 'log records'],
            Signal::Metrics => ['Metric', 'data points'],
        };
        $this->rescue->warning(
            \sprintf(
                '[wp-observability] %s export: %d request(s) failed, %s%d %s lost, %d rejected by the receiver, %d receiver message(s) without rejected %s.',
                $subject,
                $this->failedRequestCount,
                $this->maxExportBatchSize === null ? '' : \sprintf('%d not attempted, ', $this->skippedRequestCount),
                $this->droppedCount,
                $this->signal->getItemLabel(),
                $this->rejectedCount,
                $this->warningCount,
                $items,
            ),
            ['count' => $this->droppedCount + $this->rejectedCount],
        );
    }
}
