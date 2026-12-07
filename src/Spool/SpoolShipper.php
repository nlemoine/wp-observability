<?php

declare(strict_types=1);

namespace n5s\WpObservability\Spool;

use n5s\WpObservability\Clock\ClockInterface;
use n5s\WpObservability\Exception\ExceptionInterface;
use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Exception\TransportException;
use n5s\WpObservability\Export\Otlp\ExportRequest;
use n5s\WpObservability\Export\Otlp\PartialSuccess;
use n5s\WpObservability\Export\Otlp\RequestMerger;
use n5s\WpObservability\Export\Otlp\Signal;
use n5s\WpObservability\Export\Otlp\TransportInterface;
use n5s\WpObservability\Rescue;

/**
 * One run of the drain, after cboxdk's SpoolShipper, shared by WP-Cron and the WP-CLI command: it takes the spool, then
 * for each signal, in the order of the final step (log records, spans, metrics), sends the closed segments oldest first
 * in the requests RequestMerger builds from them.
 *
 * - A request accepted settles its entries; a partial success is counted and never sent again.
 * - A request refused for good loses its items, counted, and the next request is attempted.
 * - A request given up for a reason that may pass (TransportException::isRetryable()) leaves its segment with what was
 *   not delivered (requeue()), and its signal is not attempted again in this run; the other signals go on.
 * - A segment whose requests are all settled is deleted; one that held only unreadable entries too.
 * - The time limit is checked before each segment and before each request; past it what is left waits.
 * - A signal without a transport in this process (its exporter off, or no endpoint where the drain runs) is not sent:
 *   its segments are counted as left, and said, since no later run with the same configuration sends them.
 * - The spool's own failure (it cannot be read, rewritten or deleted, any package exception it throws) stops the run;
 *   it is in the result and told once.
 * - Another throwable (one of the client) leaves the run once the spool is released and the summary said; the
 *   windows of its signal it leaves in the spool are counted as left. The signals it never read are not.
 * - A run that leaves a segment on a failure after some of its requests were settled (a throwable of the client, the
 *   spool's own failure) writes back what was not settled, as best it can, so that a later run does not send the
 *   settled ones again.
 *
 * At least once: a run killed between an accepted request and its segment's delete() or requeue() sends those entries
 * again. The lines go through Rescue's error() and warning(), never thrown: an endpoint's state is not a package
 * failure.
 */
final class SpoolShipper
{
    /** The order of the final step, which the drain keeps, and the command's lines with it. */
    public const array SIGNALS = [Signal::Logs, Signal::Traces, Signal::Metrics];

    private const int NANOSECONDS_PER_SECOND = 1_000_000_000;

    private const array NO_COUNTS = ['failed' => 0, 'lost' => 0, 'rejected' => 0, 'unreadable' => 0, 'windows' => 0];

    private readonly RequestMerger $merger;

    /** @var array<string, array{requests: int, items: int, failed: int, lost: int, rejected: int, unreadable: int, windows: int}> this run's counts by signal value */
    private array $counts = [];

    /** @var array{failed: int, lost: int, rejected: int, unreadable: int, windows: int} what this run's lines said; no line tells unreadable entries */
    private array $reportedCounts = self::NO_COUNTS;

    /** @var array<string, array<string, bool>> the first lines this run logged, by signal value and kind */
    private array $loggedLines = [];

    private int $startEpochNanos = 0;

    private int $timeLimit = 0;

    /**
     * @param int $tracesMaxExportBatchSize the spans of one request at most (OTEL_BSP_MAX_EXPORT_BATCH_SIZE)
     * @param int $logsMaxExportBatchSize   the log records of one request at most (OTEL_BLRP_MAX_EXPORT_BATCH_SIZE)
     * @param ?TransportInterface $tracesTransport  null: the spans' segments are counted as left
     * @param ?TransportInterface $logsTransport    null: the log records' segments are counted as left
     * @param ?TransportInterface $metricsTransport null: the metrics' segments are counted as left
     */
    public function __construct(
        private readonly SpoolInterface $spool,
        private readonly Rescue $rescue,
        private readonly ClockInterface $clock,
        private readonly int $tracesMaxExportBatchSize,
        private readonly int $logsMaxExportBatchSize,
        private readonly ?TransportInterface $tracesTransport = null,
        private readonly ?TransportInterface $logsTransport = null,
        private readonly ?TransportInterface $metricsTransport = null,
    ) {

        foreach ([$tracesMaxExportBatchSize, $logsMaxExportBatchSize] as $size) {
            if ($size < 1) {
                throw new InvalidArgumentException(\sprintf('The batch size must be at least 1, %d given.', $size));
            }
        }
        $this->merger = new RequestMerger();
    }

    /**
     * One run, of at most $timeLimit seconds before a segment or a request starts: a request already started ends
     * within its transport's timeout.
     */
    public function ship(int $timeLimit): ShipResult
    {
        if ($timeLimit < 0) {
            throw new InvalidArgumentException(\sprintf('The time limit cannot be negative, %d given.', $timeLimit));
        }
        $this->startEpochNanos = $this->clock->now();
        $this->timeLimit = $timeLimit;
        $this->counts = [];
        $this->reportedCounts = self::NO_COUNTS;
        $this->loggedLines = [];
        try {
            if (!$this->spool->acquire()) {
                return new ShipResult(false);
            }
        } catch (ExceptionInterface $exception) {
            return $this->createResult(false, $this->reportStoreFailure($exception));
        }
        $failure = null;
        try {
            $this->shipSignals();
        } catch (ExceptionInterface $exception) {
            $failure = $this->reportStoreFailure($exception);
        } finally {
            $this->spool->release();
            // Also on the way out of a throwable of the client, which leaves the run once its losses are told.
            $this->reportSummary();
        }

        return $this->createResult(true, $failure);
    }

    /** @throws ExceptionInterface the spool's */
    private function shipSignals(): void
    {
        foreach (self::SIGNALS as $signal) {
            $segments = \iterator_to_array($this->spool->getSegments($signal), false);
            $transport = $this->getTransport($signal);
            if ($transport instanceof TransportInterface) {
                $this->shipSegments($signal, $transport, $segments);
            } elseif ($segments !== []) {
                $this->reportUnexported($signal, \count($segments));
            }
        }
    }

    private function getTransport(Signal $signal): ?TransportInterface
    {
        return match ($signal) {
            Signal::Traces => $this->tracesTransport,
            Signal::Logs => $this->logsTransport,
            Signal::Metrics => $this->metricsTransport,
        };
    }

    /**
     * A signal's segments, oldest first, until one stops the signal; once the time ran out, each signal's segments are
     * only counted.
     *
     * @param list<Segment> $segments
     * @throws ExceptionInterface the spool's
     */
    private function shipSegments(Signal $signal, TransportInterface $transport, array $segments): void
    {
        foreach ($segments as $index => $segment) {
            $left = \count($segments) - $index;
            $status = $this->isTimedOut() ? SegmentStatus::TimedOut : $this->shipSegment($signal, $transport, $segment, $left);
            if ($status === SegmentStatus::Settled) {
                continue;
            }
            $this->count($signal, 'windows', $left);
            if ($status === SegmentStatus::Kept) {
                // The line of the request that stopped the signal said these windows wait.
                $this->reportedCounts['windows'] += $left;
            }

            return;
        }
    }

    /**
     * One segment's requests, in order. What is not settled yet is the entries of $offsets and every one from
     * $nextOffset on: it is what a request that is not delivered leaves, and what a failure writes back.
     *
     * @param int $left this segment and those after it, the windows a throwable of the client leaves
     * @throws ExceptionInterface the spool's
     */
    private function shipSegment(Signal $signal, TransportInterface $transport, Segment $segment, int $left): SegmentStatus
    {
        $requests = match ($signal) {
            Signal::Traces => $this->merger->mergeTraces($segment->entries, $this->tracesMaxExportBatchSize),
            Signal::Logs => $this->merger->mergeLogs($segment->entries, $this->logsMaxExportBatchSize),
            Signal::Metrics => $this->merger->mergeMetrics($segment->entries, $segment->startEpochNanos, $segment->epochNanos),
        };
        $settledCount = 0;
        $offsets = [];
        $nextOffset = 0;
        try {
            foreach ($requests as $request) {
                $offsets = $request->offsets;
                $nextOffset = $request->nextOffset;
                $this->count($signal, 'unreadable', $request->unreadableCount);
                if ($this->isTimedOut()) {
                    $this->spool->requeue($segment, $this->getUndelivered($segment, $offsets, $nextOffset));

                    return SegmentStatus::TimedOut;
                }
                try {
                    $response = $transport->send($request->body, RequestMerger::CONTENT_TYPE);
                } catch (TransportException $exception) {
                    $this->count($signal, 'failed', 1);
                    if ($exception->isRetryable()) {
                        // Told first: a spool that cannot rewrite the segment keeps it whole, kept all the same.
                        $this->reportKept($signal, $request, $exception);
                        $this->spool->requeue($segment, $this->getUndelivered($segment, $offsets, $nextOffset));

                        return SegmentStatus::Kept;
                    }
                    $this->reportLost($signal, $request, $exception);
                    ++$settledCount;
                    $offsets = [];

                    continue;
                }
                $this->count($signal, 'requests', 1);
                $this->count($signal, 'items', $request->itemCount);
                $this->readResponse($signal, $request, $response);
                ++$settledCount;
                $offsets = [];
            }
            $this->count($signal, 'unreadable', $requests->getReturn());
            $this->spool->delete($segment);
        } catch (\Throwable $exception) {
            $isLeft = true;
            if ($settledCount > 0) {
                $isLeft = $this->writeBack($segment, $offsets, $nextOffset);
            }
            if (!$exception instanceof ExceptionInterface) {
                // A throwable of the client ends the run: the windows it leaves in the spool (this one, unless the
                // write-back emptied it, and those after it) are counted as left. No line said them.
                $this->count($signal, 'windows', $isLeft ? $left : $left - 1);
            }

            throw $exception;
        }

        return SegmentStatus::Settled;
    }

    /**
     * What is not settled goes back to the segment, as best it can: the failure being thrown is the one to tell, and a
     * spool that failed may fail again. Whether the segment still holds entries: a requeue() with none deletes it.
     *
     * @param list<int> $offsets
     */
    private function writeBack(Segment $segment, array $offsets, int $nextOffset): bool
    {
        $count = 0;
        $payloads = (function () use ($segment, $offsets, $nextOffset, &$count): \Generator {
            foreach ($this->getUndelivered($segment, $offsets, $nextOffset) as $payload) {
                ++$count;
                yield $payload;
            }
        })();
        try {
            $this->spool->requeue($segment, $payloads);
        } catch (\Throwable) {
            // The segment then stays whole: its settled requests are sent again, at least once, as for a killed run.
            return true;
        }

        return $count > 0;
    }

    /** Whole seconds against a limit in whole seconds: the run is over once the limit is reached. */
    private function isTimedOut(): bool
    {
        return \intdiv($this->clock->now() - $this->startEpochNanos, self::NANOSECONDS_PER_SECOND) >= $this->timeLimit;
    }

    /**
     * The entries a segment keeps when what was not settled waits: those of $offsets, and every one from $nextOffset
     * on. The unreadable ones before $nextOffset are gone.
     *
     * @param list<int> $offsets
     * @return \Generator<int, string>
     */
    private function getUndelivered(Segment $segment, array $offsets, int $nextOffset): \Generator
    {
        $carried = \array_flip($offsets);
        $offset = 0;
        foreach ($segment->entries as $entry) {
            if (isset($carried[$offset]) || $offset >= $nextOffset) {
                yield $entry;
            }
            ++$offset;
        }
    }

    /**
     * @param 'requests'|'items'|'failed'|'lost'|'rejected'|'unreadable'|'windows' $measure
     */
    private function count(Signal $signal, string $measure, int $count): void
    {
        $this->counts[$signal->value] ??= ['requests' => 0, 'items' => 0, 'failed' => 0, 'lost' => 0, 'rejected' => 0, 'unreadable' => 0, 'windows' => 0];
        $this->counts[$signal->value][$measure] += $count;
    }

    /** A partial success is counted, never sent again; the first of a signal is logged, and its first message without rejected items. */
    private function readResponse(Signal $signal, ExportRequest $request, ?string $response): void
    {
        $partialSuccess = PartialSuccess::createFromResponse($response, $signal->getRejectedField(), $request->itemCount);
        $quoted = $partialSuccess->getQuotedMessage();
        if ($partialSuccess->rejectedCount !== 0) {
            $this->count($signal, 'rejected', $partialSuccess->rejectedCount);
            if (!$this->hasLine($signal, 'rejected')) {
                $this->loggedLines[$signal->value]['rejected'] = true;
                $this->reportedCounts['rejected'] += $partialSuccess->rejectedCount;
                $this->rescue->error(
                    \sprintf('[wp-observability] Spool: %d of %d %s rejected by the receiver%s', $partialSuccess->rejectedCount, $request->itemCount, $signal->getItemLabel(), $quoted === null ? '.' : ': ' . $quoted),
                    ['count' => $partialSuccess->rejectedCount],
                );
            }

            return;
        }
        if ($quoted === null || $this->hasLine($signal, 'message')) {
            return;
        }
        $this->loggedLines[$signal->value]['message'] = true;
        $this->rescue->warning(\sprintf('[wp-observability] Spool: the receiver accepted %d %s with a message: %s', $request->itemCount, $signal->getItemLabel(), $quoted), ['count' => 0]);
    }

    /** The first request of a signal given up for a reason that may pass: nothing is lost, it says so. */
    private function reportKept(Signal $signal, ExportRequest $request, TransportException $exception): void
    {
        $this->reportedCounts['failed'] += 1;
        $this->rescue->warning(
            \sprintf('[wp-observability] Spool: %d %s kept for a later run: %s', $request->itemCount, $signal->getItemLabel(), $exception->getMessage()),
            ['count' => $request->itemCount],
        );
    }

    /** A request refused for good: its items are lost; the first of a signal is logged. */
    private function reportLost(Signal $signal, ExportRequest $request, TransportException $exception): void
    {
        $this->count($signal, 'lost', $request->itemCount);
        if ($this->hasLine($signal, 'lost')) {
            return;
        }
        $this->loggedLines[$signal->value]['lost'] = true;
        $this->reportedCounts['failed'] += 1;
        $this->reportedCounts['lost'] += $request->itemCount;
        $this->rescue->error(
            \sprintf('[wp-observability] Spool: %d %s lost: %s', $request->itemCount, $signal->getItemLabel(), $exception->getMessage()),
            ['count' => $request->itemCount],
        );
    }

    /** A signal this process does not export: its windows wait for a drain whose configuration has its endpoint. */
    private function reportUnexported(Signal $signal, int $count): void
    {
        $this->count($signal, 'windows', $count);
        $this->reportedCounts['windows'] += $count;
        $this->rescue->warning(\sprintf('[wp-observability] Spool: %d window(s) of %s left: this process exports no %s.', $count, $signal->value, $signal->value), ['count' => 0]);
    }

    private function reportStoreFailure(ExceptionInterface $exception): ExceptionInterface
    {
        $this->rescue->error(\sprintf('[wp-observability] Spool: the drain stopped: %s', $exception->getMessage()), ['count' => 0]);

        return $exception;
    }

    /** One line with the run's totals, when the first lines did not say everything. */
    private function reportSummary(): void
    {
        $totals = self::NO_COUNTS;
        foreach ($this->counts as $counts) {
            foreach ($totals as $measure => $total) {
                $totals[$measure] = $total + $counts[$measure];
            }
        }
        if ($totals === $this->reportedCounts) {
            return;
        }
        $this->rescue->warning(
            \sprintf(
                '[wp-observability] Spool: %d request(s) failed, %d item(s) lost, %d rejected by the receiver, %d unreadable entry(ies), %d window(s) left for a later run.',
                $totals['failed'],
                $totals['lost'],
                $totals['rejected'],
                $totals['unreadable'],
                $totals['windows'],
            ),
            ['count' => $totals['lost'] + $totals['rejected']],
        );
    }

    /** Whether a line of this kind was logged for this signal in this run. */
    private function hasLine(Signal $signal, string $kind): bool
    {
        return $this->loggedLines[$signal->value][$kind] ?? false;
    }

    private function createResult(bool $isAcquired, ?ExceptionInterface $exception): ShipResult
    {
        /** @var array<string, array<string, int>> $counts by measure, then signal value */
        $counts = [];
        foreach ($this->counts as $signal => $signalCounts) {
            foreach ($signalCounts as $measure => $count) {
                $counts[$measure][$signal] = $count;
            }
        }

        return new ShipResult(
            $isAcquired,
            $counts['requests'] ?? [],
            $counts['items'] ?? [],
            $counts['failed'] ?? [],
            $counts['lost'] ?? [],
            $counts['rejected'] ?? [],
            $counts['unreadable'] ?? [],
            $counts['windows'] ?? [],
            $exception,
        );
    }
}
