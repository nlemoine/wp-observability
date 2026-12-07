<?php

declare(strict_types=1);

namespace n5s\WpObservability\Metrics;

use n5s\WpObservability\Clock\ClockInterface;
use n5s\WpObservability\Exception\LogicException;
use n5s\WpObservability\Exception\RuntimeException;
use n5s\WpObservability\Metrics\Data\Metric;
use n5s\WpObservability\Trace\ExceptionMessageSanitizer;
use n5s\WpObservability\Trace\InstrumentationScope;

/**
 * Per-boot recorder of metrics: creates the instruments, owns their aggregation, hands out what was recorded, holds the
 * exporters. One instance per PHP request, built by the bootstrap; never static. After the OTel SDK's Meter and
 * MeterProvider in one, as Tracer and Logger are.
 *
 * - An instrument is created once per instrumentation scope and name, the name compared without case as the
 *   specification asks: asking again in the same scope with the same type, unit and boundaries (compared as numbers)
 *   returns it, the first spelling, description and boundaries kept; anything else is the package's LogicException.
 *   One name in two scopes is two instruments, each with its own definition, as the OTel SDK registers them. A null
 *   scope is the package's. Instrument checks what each is given.
 * - One budget (MetricLimits) for everything the meter holds: a new instrument takes its estimate for good, and is the
 *   package's RuntimeException once the budget is spent; a new series takes its own until the next collection.
 * - collect() reads the clock once: each point ends at that instant and starts where the previous collection ended.
 *   The points of a process's first collection have no start, which a request cannot know.
 */
final class Meter
{
    /** @var list<array{Counter|Histogram, MetricAggregator}> in order of creation */
    private array $instruments = [];

    /**
     * @var array<string, array<string, Counter|Histogram>> by the scope's key, '' for the package's (a key is never
     *     empty), then by name in lower case. A scope's key is held here as the very string the scope holds, never a
     *     copy: Instrument::getSize() counts the scope's bytes for its name and version and for that key.
     */
    private array $index = [];

    /** @var list<MetricExporterInterface> */
    private array $exporters = [];

    /** Where the next collection's points start: null until a first collection, the start a request cannot know. */
    private ?int $startEpochNanos = null;

    public function __construct(
        private readonly ClockInterface $clock,
        private readonly MetricLimits $limits = new MetricLimits(),
    ) {
    }

    public function createCounter(string $name, ?string $unit = null, ?string $description = null, ?InstrumentationScope $instrumentationScope = null): Counter
    {
        $instrument = new Instrument(InstrumentType::Counter, $name, $unit, $description, null, $instrumentationScope);
        $existing = $this->find($instrument);
        if ($existing instanceof Counter) {
            return $existing;
        }
        $aggregator = $this->createAggregator($instrument);
        $counter = new Counter($instrument, $aggregator);
        $this->add($counter, $aggregator);

        return $counter;
    }

    /** @param array<mixed> $explicitBucketBoundaries the upper bounds of the buckets, strictly increasing, which Instrument checks */
    public function createHistogram(string $name, array $explicitBucketBoundaries, ?string $unit = null, ?string $description = null, ?InstrumentationScope $instrumentationScope = null): Histogram
    {
        $instrument = new Instrument(InstrumentType::Histogram, $name, $unit, $description, $explicitBucketBoundaries, $instrumentationScope);
        $existing = $this->find($instrument);
        if ($existing instanceof Histogram) {
            return $existing;
        }
        $aggregator = $this->createAggregator($instrument);
        $histogram = new Histogram($instrument, $aggregator);
        $this->add($histogram, $aggregator);

        return $histogram;
    }

    /**
     * One metric per instrument that recorded something since the last call, in order of creation; then everything is
     * forgotten, and the series give their room in the budget back. An instrument that recorded nothing gives no metric.
     *
     * @return list<Data\Metric>
     */
    public function collect(): array
    {
        $epochNanos = $this->clock->now();
        $metrics = [];
        foreach ($this->instruments as [$instrument, $aggregator]) {
            $data = $aggregator->collect($this->startEpochNanos, $epochNanos);
            if ($data !== null) {
                $metrics[] = new Metric($instrument->instrument->name, $instrument->instrument->unit, $instrument->instrument->description, $data, $instrument->instrument->instrumentationScope);
            }
        }
        $this->startEpochNanos = $epochNanos;
        $this->limits->reset();

        return $metrics;
    }

    public function addMetricExporter(MetricExporterInterface $exporter): void
    {
        $this->exporters[] = $exporter;
    }

    /** @return list<MetricExporterInterface> every exporter added so far, in order of addition */
    public function getMetricExporters(): array
    {
        return $this->exporters;
    }

    /**
     * The instrument a name already has in that scope, in any case, or null: what a caller that keeps the first
     * definition of a name (CustomMeter) records into. A null scope finds the package's scope only. After Marks::get()
     * and HookRegistry::get().
     */
    public function get(string $name, ?InstrumentationScope $instrumentationScope = null): Counter|Histogram|null
    {
        // Names are ASCII (Instrument): strtolower() is the specification's comparison. A name given here is not
        // checked, and only ever looks inside its own scope.
        return $this->index[$instrumentationScope?->getKey() ?? ''][\strtolower($name)] ?? null;
    }

    /** Files a new instrument under its scope's key and its name, and keeps the order of creation. */
    private function add(Counter|Histogram $instrument, MetricAggregator $aggregator): void
    {
        $this->instruments[] = [$instrument, $aggregator];
        $this->index[$instrument->instrument->instrumentationScope?->getKey() ?? ''][\strtolower($instrument->instrument->name)] = $instrument;
    }

    /**
     * How a refusal names an instrument: its name, and its scope's name and version when it has one, cut as a name is
     * (a scope's name and version are not bounded) before they reach a log line.
     */
    private function describe(Instrument $instrument): string
    {
        $scope = $instrument->instrumentationScope;
        if (!$scope instanceof InstrumentationScope) {
            return \sprintf('Instrument "%s"', $instrument->name);
        }
        $version = $scope->version === null || $scope->version === '' ? '' : \sprintf(' version "%s"', ExceptionMessageSanitizer::truncate($scope->version, Instrument::MAX_NAME_LENGTH));

        return \sprintf('Instrument "%s" of the scope "%s"%s', $instrument->name, ExceptionMessageSanitizer::truncate($scope->name, Instrument::MAX_NAME_LENGTH), $version);
    }

    /** The aggregator of a new instrument, once the budget took what it holds for good. */
    private function createAggregator(Instrument $instrument): MetricAggregator
    {
        $aggregator = new MetricAggregator($instrument, $this->limits);
        if (!$this->limits->consumeSize($aggregator->getSize(), isKept: true)) {
            throw new RuntimeException(\sprintf('%s is refused: the meter reached its size limit.', $this->describe($instrument)));
        }

        return $aggregator;
    }

    /**
     * The instrument of that name in any case, or null; the package's LogicException when it differs from the one asked
     * for.
     */
    private function find(Instrument $asked): Counter|Histogram|null
    {
        $existing = $this->get($asked->name, $asked->instrumentationScope);
        if ($existing === null) {
            return null;
        }
        $instrument = $existing->instrument;
        if ($instrument->type !== $asked->type || $instrument->unit !== $asked->unit || !$instrument->hasSameBoundaries($asked->explicitBucketBoundaries)) {
            throw new LogicException(\sprintf('%s already exists with another type, unit or bucket boundaries.', $this->describe($asked)));
        }

        return $existing;
    }
}
