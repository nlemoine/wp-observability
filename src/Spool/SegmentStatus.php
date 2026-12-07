<?php

declare(strict_types=1);

namespace n5s\WpObservability\Spool;

/**
 * What a run of the drain did with one segment, after PHPUnit's TestStatus and the codebase's StatusCode.
 *
 * @internal SpoolShipper's
 */
enum SegmentStatus
{
    /** Every request delivered or refused for good: the segment is deleted. */
    case Settled;

    /** A request given up for a reason that may pass: what was not delivered waits, and the signal stops. */
    case Kept;

    /** The time ran out: what was not delivered waits, and the run stops. */
    case TimedOut;
}
