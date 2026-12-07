<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Support;

use n5s\WpObservability\Export\Otlp\Signal;
use n5s\WpObservability\Spool\Segment;
use n5s\WpObservability\Spool\SpoolInterface;

/**
 * A spool that records each call to the spool it wraps, as "method" or "method:signal", and throws, once, what
 * failOn() was given for a method instead of calling it.
 */
final class RecordingSpool implements SpoolInterface
{
    /** @var list<string> */
    public array $calls = [];

    /** @var array<string, \Throwable> */
    private array $failures = [];

    public function __construct(private readonly SpoolInterface $spool)
    {
    }

    public function failOn(string $method, \Throwable $throwable): void
    {
        $this->failures[$method] = $throwable;
    }

    public function push(Signal $signal, string $payload): void
    {
        $this->record('push:' . $signal->value, 'push');
        $this->spool->push($signal, $payload);
    }

    public function acquire(): bool
    {
        $this->record('acquire', 'acquire');

        return $this->spool->acquire();
    }

    public function release(): void
    {
        $this->record('release', 'release');
        $this->spool->release();
    }

    public function getSegments(Signal $signal): iterable
    {
        $this->record('getSegments:' . $signal->value, 'getSegments');

        return $this->spool->getSegments($signal);
    }

    public function delete(Segment $segment): void
    {
        $this->record('delete:' . $segment->signal->value, 'delete');
        $this->spool->delete($segment);
    }

    public function requeue(Segment $segment, iterable $payloads): void
    {
        $this->record('requeue:' . $segment->signal->value, 'requeue');
        $this->spool->requeue($segment, $payloads);
    }

    private function record(string $call, string $method): void
    {
        $this->calls[] = $call;
        $failure = $this->failures[$method] ?? null;
        if ($failure === null) {
            return;
        }
        unset($this->failures[$method]);

        throw $failure;
    }
}
