<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Integration;

use Mantle\Testkit\TestCase;
use n5s\WpObservability\Bootstrap;
use n5s\WpObservability\Request\RequestContext;
use n5s\WpObservability\Tests\Support\ProcessTracer;
use n5s\WpObservability\Tests\Support\RecordingProcessor;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\Test;

final class ProcessTracerTest extends TestCase
{
    #[Test]
    public function loadTimePhasesWereRecordedOnceForTheProcess(): void
    {
        $processor = ProcessTracer::$processor;
        $tracer = ProcessTracer::$tracer;
        $this->assertInstanceOf(RecordingProcessor::class, $processor);
        $this->assertInstanceOf(Tracer::class, $tracer);

        $root = $tracer->getRootSpan();
        // The trunk is contiguous from the root's start: the package booted before wp-settings.php.
        $previousEnd = $root->getStartEpochNanos();
        foreach (['wp.bootstrap', 'wp.plugins', 'wp.theme', 'wp.init', 'wp.loaded'] as $phase) {
            $span = $processor->get($phase);
            $this->assertInstanceOf(SpanData::class, $span, $phase . ' should have been recorded while WordPress loaded');
            $this->assertTrue($span->parentSpanId?->equals($root->getSpanId()) ?? false);
            $this->assertSame($previousEnd, $span->startEpochNanos, $phase . ' starts where the previous phase ended');
            $this->assertGreaterThan($span->startEpochNanos, $span->endEpochNanos);
            $previousEnd = $span->endEpochNanos;
        }
        $this->assertNull($processor->get('wp.core'));
        // A candidate fixed the end of wp.bootstrap before the must-use plugin loop (the install has none): earlier
        // than muplugins_loaded, where it would end without one. The probe's clock, calibrated next to the package's,
        // agrees with it within a microsecond.
        $bootstrap = $processor->get('wp.bootstrap');
        $this->assertIsInt(ProcessTracer::$muPluginsLoaded);
        $this->assertLessThan(ProcessTracer::$muPluginsLoaded - 1_000, $bootstrap?->endEpochNanos ?? \PHP_INT_MAX);
        // Asserted on the snapshot taken right after boot(): the live root span is shared by the whole process, and
        // the REST, admin and ajax tests fire hooks registered before load (rest_pre_serve_request, current_screen).
        $this->assertSame(RequestContext::Front->value, ProcessTracer::$bootContext);
    }

    #[Test]
    public function theBootstrapExposesTheCollectorRegistry(): void
    {
        $this->assertInstanceOf(Bootstrap::class, ProcessTracer::$bootstrap);
        ProcessTracer::$bootstrap->getCollectors(); // does not throw after boot()
    }
}
