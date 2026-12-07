<?php

declare(strict_types=1);

namespace OpenTelemetry\API\Metrics;

/** open-telemetry/api's interface grown by one method. */
interface MeterInterface
{
    public function batchObserve(callable $callback, AsynchronousInstrument $instrument, AsynchronousInstrument ...$instruments): ObservableCallbackInterface;

    public function createCounter(string $name, ?string $unit = null, ?string $description = null, array $advisory = []): CounterInterface;

    public function createObservableCounter(string $name, ?string $unit = null, ?string $description = null, array|callable $advisory = [], callable ...$callbacks): ObservableCounterInterface;

    public function createHistogram(string $name, ?string $unit = null, ?string $description = null, array $advisory = []): HistogramInterface;

    public function createGauge(string $name, ?string $unit = null, ?string $description = null, array $advisory = []): GaugeInterface;

    public function createObservableGauge(string $name, ?string $unit = null, ?string $description = null, array|callable $advisory = [], callable ...$callbacks): ObservableGaugeInterface;

    public function createUpDownCounter(string $name, ?string $unit = null, ?string $description = null, array $advisory = []): UpDownCounterInterface;

    public function createObservableUpDownCounter(string $name, ?string $unit = null, ?string $description = null, array|callable $advisory = [], callable ...$callbacks): ObservableUpDownCounterInterface;

    public function createExponentialHistogram(string $name, ?string $unit = null, ?string $description = null, array $advisory = []): HistogramInterface;
}
