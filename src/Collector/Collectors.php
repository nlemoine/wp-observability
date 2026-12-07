<?php

declare(strict_types=1);

namespace n5s\WpObservability\Collector;

use n5s\WpObservability\Exception\LogicException;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Trace\Tracer;

/**
 * Late-registration registry: a collector added after attach() is registered at once and
 * observes everything from that point on, inside the Rescue given at construction, so a
 * throwing register() is logged, not thrown into the caller. A throwing collector does not stop
 * attach() from registering the others; the first failure is rethrown afterwards, to the boot.
 */
final class Collectors
{
    /** @var list<CollectorInterface> */
    private array $pending = [];

    private ?Tracer $tracer = null;

    /** @param ?Rescue $rescue contains a late register(); none by default */
    public function __construct(private readonly ?Rescue $rescue = null)
    {
    }

    public function add(CollectorInterface $collector): void
    {
        $tracer = $this->tracer;
        if ($tracer instanceof Tracer) {
            $register = static fn () => $collector->register($tracer);
            $this->rescue instanceof Rescue ? $this->rescue->run($register) : $register();

            return;
        }
        $this->pending[] = $collector;
    }

    public function attach(Tracer $tracer): void
    {
        if ($this->tracer instanceof Tracer) {
            throw new LogicException('Collectors are already attached to a tracer.');
        }
        $this->tracer = $tracer;
        $pending = $this->pending;
        $this->pending = [];
        $failure = null;
        foreach ($pending as $collector) {
            try {
                $collector->register($tracer);
            } catch (\Throwable $e) {
                $failure ??= $e;
            }
        }
        if ($failure instanceof \Throwable) {
            throw $failure;
        }
    }
}
