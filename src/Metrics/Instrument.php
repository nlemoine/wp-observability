<?php

declare(strict_types=1);

namespace n5s\WpObservability\Metrics;

use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\ExceptionMessageSanitizer;
use n5s\WpObservability\Trace\InstrumentationScope;

/**
 * What an instrument is: its type, its name, unit and description, and a histogram's bucket boundaries. Checked here, as
 * SpanData checks itself, for every caller, the package's instruments and the site's alike, by the specification's
 * rules (metrics/api.md, "Instrument name syntax", "Instrument unit"):
 *
 * - A name starts with an ASCII letter, then ASCII letters, digits, "_", ".", "-" and "/", MAX_NAME_LENGTH characters at
 *   most. Meter compares names without case; the spelling kept is the first one's.
 * - A unit is ASCII, MAX_UNIT_LENGTH characters at most. An empty unit or description counts as none.
 * - A description is cut at MAX_DESCRIPTION_LENGTH bytes, never inside a UTF-8 sequence: the length the specification
 *   asks an API to support, kept rather than refused.
 * - A histogram needs boundaries, a list of finite numbers in strictly increasing order, an empty list being one bucket
 *   as the proto reads it; a counter has none.
 * - An instrument belongs to an instrumentation scope: null for the package's own and those of
 *   Observability::getMeter() and the actions, a meter's of the OpenTelemetry bridge otherwise. Its identity is its
 *   scope and its name.
 *
 * After the OTel PHP SDK's Instrument, the boundaries a typed argument instead of an advisory array.
 */
final readonly class Instrument
{
    public const int MAX_NAME_LENGTH = 255;

    public const int MAX_UNIT_LENGTH = 63;

    public const int MAX_DESCRIPTION_LENGTH = 1023;

    /** The specification's syntax, its length included: one letter, then up to 254 of the others. */
    private const string NAME_PATTERN = '#\A[A-Za-z][A-Za-z0-9_./-]{0,254}\z#';

    private const string UNIT_PATTERN = '#\A[\x00-\x7F]{0,63}\z#';

    public ?string $unit;

    public ?string $description;

    /** @var list<int|float>|null the upper bounds of the buckets, null for a counter */
    public ?array $explicitBucketBoundaries;

    /**
     * @param array<mixed>|null $explicitBucketBoundaries
     * @param ?InstrumentationScope $instrumentationScope the bridge meter's that created it; null for the package's
     *                                                    scope
     */
    public function __construct(
        public InstrumentType $type,
        public string $name,
        ?string $unit = null,
        ?string $description = null,
        ?array $explicitBucketBoundaries = null,
        public ?InstrumentationScope $instrumentationScope = null,
    ) {

        if (\preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new InvalidArgumentException(\sprintf('An instrument name starts with a letter, then letters, digits, "_", ".", "-" or "/", %d characters at most: "%s" given.', self::MAX_NAME_LENGTH, ExceptionMessageSanitizer::truncate($name, self::MAX_NAME_LENGTH + 1)));
        }
        if ($unit !== null && \preg_match(self::UNIT_PATTERN, $unit) !== 1) {
            throw new InvalidArgumentException(\sprintf('The unit of "%s" is ASCII, %d characters at most.', $name, self::MAX_UNIT_LENGTH));
        }
        $this->unit = $unit === '' ? null : $unit;
        $this->description = $description === null || $description === '' ? null : ExceptionMessageSanitizer::truncate($description, self::MAX_DESCRIPTION_LENGTH);
        $this->explicitBucketBoundaries = $type === InstrumentType::Counter
            ? $this->checkCounter($name, $explicitBucketBoundaries)
            : $this->checkBoundaries($name, $explicitBucketBoundaries);
    }

    /**
     * The estimated bytes the instrument holds for as long as its meter lives: MetricLimits::INSTRUMENT_SIZE, the bytes
     * of its name, unit and description, Attributes::VALUE_SIZE per boundary, and its scope's bytes as they are held,
     * counted and never cut: the name and version, and the key the scope and the meter's index share. The unit of
     * MetricLimits, as Attributes::getSize() is the unit of the spans' and the records' budgets.
     */
    public function getSize(): int
    {
        return MetricLimits::INSTRUMENT_SIZE
            + \strlen($this->name)
            + \strlen($this->unit ?? '')
            + \strlen($this->description ?? '')
            + \strlen($this->instrumentationScope->name ?? '')
            + \strlen($this->instrumentationScope->version ?? '')
            + \strlen($this->instrumentationScope?->getKey() ?? '')
            + Attributes::VALUE_SIZE * \count($this->explicitBucketBoundaries ?? []);
    }

    /**
     * Whether these boundaries are this instrument's: the same count, each pair numerically equal, so that [1, 5] and
     * [1.0, 5.0] are one definition (boundaries decoded from JSON or an option come as floats). Null is a counter's.
     * Anything that is not a finite number is another definition.
     *
     * @param array<mixed>|null $boundaries
     */
    public function hasSameBoundaries(?array $boundaries): bool
    {
        $own = $this->explicitBucketBoundaries;
        if ($own === null || $boundaries === null) {
            return $own === $boundaries;
        }
        if (\count($own) !== \count($boundaries) || !\array_is_list($boundaries)) {
            return false;
        }
        foreach ($own as $index => $boundary) {
            $other = $boundaries[$index];
            if ((!\is_int($other) && !\is_float($other)) || (float) $boundary !== (float) $other) {
                return false;
            }
        }

        return true;
    }

    /** @param array<mixed>|null $boundaries */
    private function checkCounter(string $name, ?array $boundaries): null
    {
        if ($boundaries !== null) {
            throw new InvalidArgumentException(\sprintf('Counter "%s" takes no bucket boundaries.', $name));
        }

        return null;
    }

    /**
     * @param array<mixed>|null $boundaries
     * @return list<int|float>
     */
    private function checkBoundaries(string $name, ?array $boundaries): array
    {
        if ($boundaries === null) {
            throw new InvalidArgumentException(\sprintf('Histogram "%s" needs its bucket boundaries.', $name));
        }
        if (!\array_is_list($boundaries)) {
            throw new InvalidArgumentException(\sprintf('The bucket boundaries of "%s" must be a list.', $name));
        }
        $checked = [];
        $previous = null;
        foreach ($boundaries as $boundary) {
            if (!\is_int($boundary) && (!\is_float($boundary) || !\is_finite($boundary))) {
                throw new InvalidArgumentException(\sprintf('The bucket boundaries of "%s" must be finite numbers.', $name));
            }
            if ($previous !== null && $boundary <= $previous) {
                throw new InvalidArgumentException(\sprintf('The bucket boundaries of "%s" must increase strictly.', $name));
            }
            $checked[] = $boundary;
            $previous = $boundary;
        }

        return $checked;
    }
}
