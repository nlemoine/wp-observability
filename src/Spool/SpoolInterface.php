<?php

declare(strict_types=1);

namespace n5s\WpObservability\Spool;

use n5s\WpObservability\Exception\RuntimeException;
use n5s\WpObservability\Export\Otlp\Signal;

/**
 * A buffer of serialized OTLP requests (a directory, a Redis server), written by the requests and emptied later by a
 * drain, after cboxdk's `Spool` and Swiftmailer's `Swift_Spool`. Not a durable queue: an entry may be lost at the write
 * and at the store's bound, and sent twice by a drain killed between a send and delete().
 *
 * Entries are kept per signal and per window of time: a segment is the entries of one signal written during one
 * window, handed out only once that window is over, so that nothing is added to it afterwards. What a store owns: its
 * bound and what goes when it is reached, keeping two drains apart, never handing out a window that can still grow.
 * What it does not own: OTLP, the endpoint, retries. A store with something to tell (it deleted entries to make room,
 * entries have waited long) implements PSR-3's `LoggerAwareInterface`.
 */
interface SpoolInterface
{
    /**
     * Keeps one entry in the segment of the current window. The request side's only call.
     *
     * @throws RuntimeException when the store cannot keep it (no room, a store it cannot write)
     */
    public function push(Signal $signal, string $payload): void;

    /**
     * Takes the spool for one drain; false at once when another holder has it, nothing waits. A second call before
     * release() is refused as well.
     *
     * @throws RuntimeException when the store cannot be reached
     */
    public function acquire(): bool;

    /** Gives the spool back; nothing when it was not taken. */
    public function release(): void;

    /**
     * The segments of this signal whose window is over, oldest first. A segment may hold no entry. Called by the holder
     * of acquire().
     *
     * @return iterable<Segment>
     * @throws RuntimeException when the store cannot be read
     */
    public function getSegments(Signal $signal): iterable;

    /**
     * The segment is settled, delivered or refused for good. A segment already gone is no failure.
     *
     * @throws RuntimeException when the store cannot remove it
     */
    public function delete(Segment $segment): void;

    /**
     * The segment keeps these entries only, in this order and under the same window, for a later drain; none deletes
     * it.
     *
     * @param iterable<string> $payloads
     * @throws RuntimeException when the store cannot rewrite it
     */
    public function requeue(Segment $segment, iterable $payloads): void;
}
