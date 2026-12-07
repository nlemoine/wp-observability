<?php

declare(strict_types=1);

namespace n5s\WpObservability\OpenTelemetry;

use n5s\WpObservability\Metrics\CustomHistogram;
use OpenTelemetry\API\Metrics as API;

/**
 * A histogram of the bridge: each record() is one CustomHistogram::record() with the caller's attributes, under the
 * meter's instrumentation scope, which the instrument carries. The context is ignored: a measurement is not tied to a
 * span. Never throws, withRethrow() included.
 *
 * @internal the bridge is reached through open-telemetry/api, never by name
 */
final readonly class Histogram implements API\HistogramInterface
{
    public function __construct(private CustomHistogram $histogram)
    {
    }

    /**
     * @param mixed $amount a finite number of zero or more; any other records nothing
     * @param mixed $attributes an iterable, of which the first 128 entries are read
     * @param mixed $context ignored
     */
    public function record(mixed $amount = null, mixed $attributes = [], mixed $context = null): void
    {
        if (!\is_int($amount) && !\is_float($amount)) {
            return;
        }
        try {
            $this->histogram->record($amount, Meter::createAttributes($attributes));
        } catch (\Throwable) {
            // Logged by CustomMeter's Rescue, which rethrows it under withRethrow(): the API promises no exception.
        }
    }

    /** Whether a measurement is recorded: false when the creation was refused. */
    public function isEnabled(): bool
    {
        return $this->histogram->isEnabled();
    }
}
