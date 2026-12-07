<?php

declare(strict_types=1);

namespace n5s\WpObservability\Metrics;

/**
 * A histogram third-party code holds, created by CustomMeter::createHistogram(): each record() is one value of the
 * series its attributes name, through the attribute rule and the containment of CustomMeter. Inert when its meter is or
 * when its creation was refused: record() then returns at once. After the OpenTelemetry API's HistogramInterface.
 */
final readonly class CustomHistogram
{
    /** @param ?\Closure $record called with the amount and the attributes: the measurement, contained; null for an inert histogram */
    public function __construct(private ?\Closure $record = null)
    {
    }

    /**
     * Records a finite value of zero or more; any other value records nothing.
     *
     * @param array<mixed> $attributes as CustomCounter::add() takes them
     */
    public function record(int|float $amount, array $attributes = []): void
    {
        if ($this->record instanceof \Closure) {
            ($this->record)($amount, $attributes);
        }
    }

    /**
     * Whether record() records: false when the meter is inert or the creation was refused, so that a caller may skip
     * building what it would measure. The OpenTelemetry API's Instrument::isEnabled().
     */
    public function isEnabled(): bool
    {
        return $this->record instanceof \Closure;
    }
}
