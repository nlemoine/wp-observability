<?php

declare(strict_types=1);

namespace n5s\WpObservability\Spool;

use n5s\WpObservability\Exception\ExceptionInterface;
use n5s\WpObservability\Export\Otlp\Signal;

/**
 * What one run of the drain did, per signal, for a command to print and to decide its exit code on; after cboxdk's
 * ShipResult. The counts are keyed by a signal's value; a signal the run did not touch counts zero everywhere.
 *
 * - Requests and items sent: what a receiver accepted, a partial success included (its rejected items are counted
 *   apart).
 * - Failed requests: given up, for a reason that may pass (their entries wait) or for good (their items are lost).
 * - Unreadable entries: entries that were no request of the expected shape, dropped.
 * - Remaining windows: segments still in the spool at the end of the run, because a failure that may pass stopped
 *   their signal, the time ran out, or the process that drains does not export their signal.
 */
final readonly class ShipResult
{
    /**
     * @param bool                $isAcquired            false when another drain held the spool, or the spool could
     *                                                   not be reached: nothing was read
     * @param array<string, int>  $requestCounts         requests a receiver accepted
     * @param array<string, int>  $itemCounts            spans, log records or data points in those requests
     * @param array<string, int>  $failedRequestCounts   requests given up
     * @param array<string, int>  $lostCounts            items of the requests given up for good
     * @param array<string, int>  $rejectedCounts        items a receiver rejected in a partial success
     * @param array<string, int>  $unreadableCounts      entries dropped as unreadable
     * @param array<string, int>  $remainingWindowCounts segments left in the spool
     * @param ?ExceptionInterface $exception             the spool's failure that stopped the run, when one did
     */
    public function __construct(
        public bool $isAcquired,
        private array $requestCounts = [],
        private array $itemCounts = [],
        private array $failedRequestCounts = [],
        private array $lostCounts = [],
        private array $rejectedCounts = [],
        private array $unreadableCounts = [],
        private array $remainingWindowCounts = [],
        public ?ExceptionInterface $exception = null,
    ) {
    }

    public function getRequestCount(Signal $signal): int
    {
        return $this->requestCounts[$signal->value] ?? 0;
    }

    public function getItemCount(Signal $signal): int
    {
        return $this->itemCounts[$signal->value] ?? 0;
    }

    public function getFailedRequestCount(Signal $signal): int
    {
        return $this->failedRequestCounts[$signal->value] ?? 0;
    }

    public function getLostCount(Signal $signal): int
    {
        return $this->lostCounts[$signal->value] ?? 0;
    }

    public function getRejectedCount(Signal $signal): int
    {
        return $this->rejectedCounts[$signal->value] ?? 0;
    }

    public function getUnreadableCount(Signal $signal): int
    {
        return $this->unreadableCounts[$signal->value] ?? 0;
    }

    public function getRemainingWindowCount(Signal $signal): int
    {
        return $this->remainingWindowCounts[$signal->value] ?? 0;
    }

    /**
     * True when nothing failed, was lost, rejected or dropped, nothing is left waiting, and the spool did not fail: a
     * run that found the spool held by another drain is one.
     */
    public function isSuccessful(): bool
    {
        if ($this->exception instanceof ExceptionInterface) {
            return false;
        }
        foreach ([$this->failedRequestCounts, $this->lostCounts, $this->rejectedCounts, $this->unreadableCounts, $this->remainingWindowCounts] as $counts) {
            if (\array_sum($counts) !== 0) {
                return false;
            }
        }

        return true;
    }
}
