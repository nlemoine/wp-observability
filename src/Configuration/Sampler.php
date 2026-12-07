<?php

declare(strict_types=1);

namespace n5s\WpObservability\Configuration;

/**
 * OTEL_TRACES_SAMPLER values this slice supports. Parent-based samplers follow an incoming
 * traceparent decision and only consult their base without one.
 */
enum Sampler: string
{
    case AlwaysOn = 'always_on';
    case AlwaysOff = 'always_off';
    case TraceIdRatio = 'traceidratio';
    case ParentBasedAlwaysOn = 'parentbased_always_on';
    case ParentBasedAlwaysOff = 'parentbased_always_off';
    case ParentBasedTraceIdRatio = 'parentbased_traceidratio';

    public function isParentBased(): bool
    {
        return \str_starts_with($this->value, 'parentbased_');
    }

    public function isRatioBased(): bool
    {
        return \str_ends_with($this->value, 'traceidratio');
    }

    /**
     * @param ?bool $parentSampled the incoming traceparent flag, null without a usable header
     * @param float $rate the configured ratio, 0..1
     * @param float $random a draw in [0, 1), supplied by the caller so the decision is testable
     */
    public function shouldSample(?bool $parentSampled, float $rate, float $random): bool
    {
        if ($this->isParentBased() && $parentSampled !== null) {
            return $parentSampled;
        }

        return match ($this) {
            self::AlwaysOn, self::ParentBasedAlwaysOn => true,
            self::AlwaysOff, self::ParentBasedAlwaysOff => false,
            self::TraceIdRatio, self::ParentBasedTraceIdRatio => $random < $rate,
        };
    }
}
