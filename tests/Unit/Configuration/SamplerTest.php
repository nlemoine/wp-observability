<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Configuration;

use n5s\WpObservability\Configuration\Sampler;
use n5s\WpObservability\Configuration\TracesExporter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SamplerTest extends TestCase
{
    #[Test]
    public function valuesAreTheOtelNames(): void
    {
        $this->assertSame('parentbased_always_on', Sampler::ParentBasedAlwaysOn->value);
        $this->assertSame('parentbased_traceidratio', Sampler::ParentBasedTraceIdRatio->value);
        $this->assertSame('traceidratio', Sampler::TraceIdRatio->value);
        $this->assertSame('otlp', TracesExporter::Otlp->value);
        $this->assertSame('none', TracesExporter::None->value);
    }

    #[Test]
    public function onlyRatioBasedSamplersReadTheRate(): void
    {
        $this->assertTrue(Sampler::TraceIdRatio->isRatioBased());
        $this->assertTrue(Sampler::ParentBasedTraceIdRatio->isRatioBased());
        $this->assertFalse(Sampler::AlwaysOn->isRatioBased());
        $this->assertFalse(Sampler::ParentBasedAlwaysOff->isRatioBased());
    }

    #[Test]
    public function onlyParentBasedSamplersFollowTheParent(): void
    {
        $this->assertTrue(Sampler::ParentBasedAlwaysOn->isParentBased());
        $this->assertTrue(Sampler::ParentBasedTraceIdRatio->isParentBased());
        $this->assertFalse(Sampler::AlwaysOn->isParentBased());
        $this->assertFalse(Sampler::TraceIdRatio->isParentBased());
    }

    /** @return iterable<string, array{Sampler, ?bool, float, float, bool}> */
    public static function decisions(): iterable
    {
        yield 'always on' => [Sampler::AlwaysOn, null, 1.0, 0.99, true];
        yield 'always off' => [Sampler::AlwaysOff, null, 1.0, 0.0, false];
        yield 'always on ignores an unsampled parent' => [Sampler::AlwaysOn, false, 1.0, 0.5, true];
        yield 'ratio below rate' => [Sampler::TraceIdRatio, null, 0.25, 0.2, true];
        yield 'ratio at or above rate' => [Sampler::TraceIdRatio, null, 0.25, 0.25, false];
        yield 'ratio ignores the parent' => [Sampler::TraceIdRatio, true, 0.0, 0.5, false];
        yield 'parent based follows a sampled parent' => [Sampler::ParentBasedAlwaysOff, true, 1.0, 0.5, true];
        yield 'parent based follows an unsampled parent' => [Sampler::ParentBasedAlwaysOn, false, 1.0, 0.5, false];
        yield 'parent based falls back to its base' => [Sampler::ParentBasedTraceIdRatio, null, 0.5, 0.4, true];
        yield 'parent based always on without a parent' => [Sampler::ParentBasedAlwaysOn, null, 1.0, 0.5, true];
        yield 'parent based always off without a parent' => [Sampler::ParentBasedAlwaysOff, null, 1.0, 0.5, false];
    }

    #[Test]
    #[DataProvider('decisions')]
    public function itDecides(Sampler $sampler, ?bool $parentSampled, float $rate, float $random, bool $expected): void
    {
        $this->assertSame($expected, $sampler->shouldSample($parentSampled, $rate, $random));
    }
}
