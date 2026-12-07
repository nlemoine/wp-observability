<?php

declare(strict_types=1);

namespace n5s\WpObservability\Metrics;

/**
 * A counter third-party code holds, created by CustomMeter::createCounter(): each add() is one measurement of the
 * series its attributes name, through the attribute rule and the containment of CustomMeter. Inert when its meter is or
 * when its creation was refused: add() then returns at once. After the OpenTelemetry API's CounterInterface.
 */
final readonly class CustomCounter
{
    /** @param ?\Closure $add called with the amount and the attributes: the measurement, contained; null for an inert counter */
    public function __construct(private ?\Closure $add = null)
    {
    }

    /**
     * Adds a finite amount of zero or more; any other amount records nothing.
     *
     * @param array<mixed> $attributes the series, kept when the model supports them (a string key, a scalar or a list of
     *                                 one scalar type), the first 128; an entry it refuses is dropped alone, and so is
     *                                 what third-party code may not export (AttributesFactory::create())
     */
    public function add(int|float $amount, array $attributes = []): void
    {
        if ($this->add instanceof \Closure) {
            ($this->add)($amount, $attributes);
        }
    }

    /**
     * Whether add() records: false when the meter is inert or the creation was refused, so that a caller may skip
     * building what it would measure. The OpenTelemetry API's Instrument::isEnabled().
     */
    public function isEnabled(): bool
    {
        return $this->add instanceof \Closure;
    }
}
