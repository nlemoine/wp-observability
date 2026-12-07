<?php

declare(strict_types=1);

namespace n5s\WpObservability\Metrics;

use n5s\WpObservability\Rescue;
use n5s\WpObservability\Trace\AttributesFactory;
use n5s\WpObservability\Trace\InstrumentationScope;

/**
 * The meter third-party code gets: Observability::getMeter() returns it, the wp_observability/counter and
 * wp_observability/histogram actions and the OpenTelemetry bridge call it. One entry onto the boot's Meter, which stays
 * the one place a measurement is aggregated and exported; this class only adds the rules a caller's input goes through:
 *
 * - Plain arrays in: a caller's attributes go through AttributesFactory::create(), the one rule of what third-party code
 *   may export (128 entries, cut texts and lists, statements and credentials dropped, URLs redacted).
 * - Get-or-create by name, so a call may be chained each time: the first definition of a name wins. A later call of the
 *   same kind gets the instrument the name has, the package's own included, and records into it whatever unit,
 *   description or boundaries it gives; a unit or boundaries it leaves out say nothing, and a unit or boundaries it
 *   gives that differ are ignored with one warning per name and request. A name that is the other kind is refused.
 *   The rule holds inside one instrumentation scope: the OpenTelemetry bridge gives its meter's, under which a name,
 *   one of the package's included, is an instrument of its own, with its own warning. As the specification's
 *   duplicate instrument registration (a functional instrument, a warning, the first-seen one), keepsuit's and
 *   cboxdk's registries; the model's Meter stays strict for the package's own callers.
 * - A histogram created without boundaries gets DEFAULT_EXPLICIT_BUCKET_BOUNDARIES.
 * - Containment: every call to the model runs inside the Rescue it is given, the one class of Metrics granted it. A
 *   refused creation (a name, a unit or boundaries Instrument refuses, a name taken
 *   with another kind, unit or boundaries, a spent budget) returns an inert instrument; a refused amount (negative, NAN,
 *   INF) records nothing. Each is the request's first failure, logged, or a counted one, thrown at the caller only
 *   under withRethrow().
 * - Inert without a meter (before a boot, a disabled or failed boot, metrics not exported): each create*() returns an
 *   instrument whose methods return at once; nothing is validated, built, logged or thrown.
 *
 * Its methods are the OpenTelemetry API's MeterInterface::createCounter() and createHistogram(), typed. Named after
 * CustomCollector and the custom span type: what the site records itself.
 */
final class CustomMeter
{
    /**
     * The specification's default boundaries of an explicit bucket histogram (metrics/sdk.md), as the OpenTelemetry API
     * and SDKs give them. They suit values between 5 and 10,000: durations in seconds below 5 fall in the first two
     * buckets, so give boundaries for those.
     */
    public const array DEFAULT_EXPLICIT_BUCKET_BOUNDARIES = [0, 5, 10, 25, 50, 75, 100, 250, 500, 750, 1000, 2500, 5000, 7500, 10000];

    /**
     * @param ?Meter $meter the boot's when it exports metrics; null, the meter is inert
     * @param AttributesFactory $attributesFactory the boot's
     * @param ?Rescue $rescue contains a failure of the model and says a definition given that is ignored; null, a
     *                       failure reaches the caller and nothing is said
     */
    public function __construct(
        private readonly ?Meter $meter = null,
        private readonly AttributesFactory $attributesFactory = new AttributesFactory(),
        private readonly ?Rescue $rescue = null,
    ) {
    }

    /**
     * @var array<string, true> the names, in lower case, after their scope's key for a scoped one, whose ignored
     *     definition was said in this request
     */
    private array $warned = [];

    /**
     * The counter of that name, created at the first call: an instrument that only goes up (orders placed, mails sent).
     * Inert when the meter is, or when the creation is refused.
     *
     * @param ?InstrumentationScope $instrumentationScope internal, the OpenTelemetry bridge's alone: its meter's scope;
     *                                                    null, the package's, the one site code uses
     */
    public function createCounter(string $name, ?string $unit = null, ?string $description = null, ?InstrumentationScope $instrumentationScope = null): CustomCounter
    {
        $meter = $this->meter;
        if (!$meter instanceof Meter) {
            return new CustomCounter();
        }
        $existing = $meter->get($name, $instrumentationScope);
        if ($existing instanceof Counter) {
            $this->checkDefinition($existing, $unit, null);
        }
        $counter = $existing instanceof Counter ? $existing : $this->run(static fn (): Counter => $meter->createCounter($name, $unit, $description, $instrumentationScope));
        if (!$counter instanceof Counter) {
            return new CustomCounter();
        }
        $attributesFactory = $this->attributesFactory;

        return new CustomCounter($this->wrap(static function (int|float $amount, array $attributes) use ($counter, $attributesFactory): void {
            $counter->add($amount, $attributesFactory->create($attributes));
        }));
    }

    /**
     * The histogram of that name, created at the first call: the distribution of a value (the duration of an import,
     * the size of an upload). Inert when the meter is, or when the creation is refused.
     *
     * @param ?array<mixed> $explicitBucketBoundaries the upper bounds of the buckets, a list of finite numbers in
     *                                                strictly increasing order, else the creation is refused;
     *                                                DEFAULT_EXPLICIT_BUCKET_BOUNDARIES when null, and one bucket for
     *                                                an empty list
     * @param ?InstrumentationScope $instrumentationScope internal, the OpenTelemetry bridge's alone: its meter's scope;
     *                                                    null, the package's, the one site code uses
     */
    public function createHistogram(string $name, ?string $unit = null, ?string $description = null, ?array $explicitBucketBoundaries = null, ?InstrumentationScope $instrumentationScope = null): CustomHistogram
    {
        $meter = $this->meter;
        if (!$meter instanceof Meter) {
            return new CustomHistogram();
        }
        $existing = $meter->get($name, $instrumentationScope);
        if ($existing instanceof Histogram) {
            $this->checkDefinition($existing, $unit, $explicitBucketBoundaries);
        }
        $boundaries = $explicitBucketBoundaries ?? self::DEFAULT_EXPLICIT_BUCKET_BOUNDARIES;
        $histogram = $existing instanceof Histogram ? $existing : $this->run(static fn (): Histogram => $meter->createHistogram($name, $boundaries, $unit, $description, $instrumentationScope));
        if (!$histogram instanceof Histogram) {
            return new CustomHistogram();
        }
        $attributesFactory = $this->attributesFactory;

        return new CustomHistogram($this->wrap(static function (int|float $amount, array $attributes) use ($histogram, $attributesFactory): void {
            $histogram->record($amount, $attributesFactory->create($attributes));
        }));
    }

    /**
     * Says, once per scope, name and request, that a later call gave the instrument a unit or boundaries other than its
     * first definition, which is kept. What a call leaves out (null, or an empty unit) says nothing; boundaries are
     * compared as numbers.
     *
     * @param ?array<mixed> $boundaries
     */
    private function checkDefinition(Counter|Histogram $existing, ?string $unit, ?array $boundaries): void
    {
        $instrument = $existing->instrument;
        $isOther = ($unit !== null && $unit !== '' && $unit !== $instrument->unit)
            || ($boundaries !== null && !$instrument->hasSameBoundaries($boundaries));
        $key = ($instrument->instrumentationScope?->getKey() ?? '') . \strtolower($instrument->name);
        if (!$isOther || isset($this->warned[$key]) || !$this->rescue instanceof Rescue) {
            return;
        }
        $this->warned[$key] = true;
        $definition = $instrument->unit === null ? 'no unit' : \sprintf('the unit "%s"', $instrument->unit);
        if ($instrument->explicitBucketBoundaries !== null) {
            $definition .= \sprintf(', the bucket boundaries [%s]', \implode(', ', $instrument->explicitBucketBoundaries));
        }
        $this->rescue->warning(\sprintf('[wp-observability] Instrument "%s" keeps its first definition (%s): the other unit or bucket boundaries given later are ignored.', $instrument->name, $definition));
    }

    /** Runs the callback inside the Rescue: null when it failed. Without one it runs as it is. */
    private function run(\Closure $callback): mixed
    {
        return $this->rescue instanceof Rescue ? $this->rescue->run($callback) : $callback();
    }

    /**
     * The callback inside the Rescue, which returns null when the callback failed, or as it is without one: built once
     * per instrument, not per measurement.
     */
    private function wrap(\Closure $callback): \Closure
    {
        return $this->rescue instanceof Rescue ? $this->rescue->wrap($callback) : $callback;
    }
}
