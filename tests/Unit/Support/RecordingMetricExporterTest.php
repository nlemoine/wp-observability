<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Support;

use n5s\WpObservability\Metrics\Data\Metric;
use n5s\WpObservability\Metrics\Data\NumberDataPoint;
use n5s\WpObservability\Metrics\Data\Sum;
use n5s\WpObservability\Metrics\Data\Temporality;
use n5s\WpObservability\Tests\Support\RecordingMetricExporter;
use n5s\WpObservability\Trace\Attributes;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RecordingMetricExporterTest extends TestCase
{
    #[Test]
    public function eachBatchIsKeptInOrder(): void
    {
        $exporter = new RecordingMetricExporter();
        $first = [$this->metric('a'), $this->metric('b')];
        $second = [$this->metric('c')];

        $exporter->export($first);
        $exporter->export([]);
        $exporter->export($second);

        $this->assertSame([$first, [], $second], $exporter->batches);
    }

    #[Test]
    public function aGeneratorIsKeptAsAList(): void
    {
        $exporter = new RecordingMetricExporter();
        $a = $this->metric('a');
        $b = $this->metric('b');
        $generator = (static function () use ($a, $b): \Generator {
            yield 'first' => $a;
            yield 'first' => $b;
        })();

        $exporter->export($generator);

        $this->assertSame([[$a, $b]], $exporter->batches, 'every metric kept, the keys dropped');
    }

    #[Test]
    public function aListWithHolesIsKeptAsAList(): void
    {
        $exporter = new RecordingMetricExporter();
        $a = $this->metric('a');
        $b = $this->metric('b');

        $exporter->export([3 => $a, 7 => $b]);

        $this->assertSame([[$a, $b]], $exporter->batches);
    }

    #[Test]
    public function nothingIsSharedBetweenTwoExporters(): void
    {
        $one = new RecordingMetricExporter();
        $two = new RecordingMetricExporter();

        $one->export([$this->metric('a')]);

        $this->assertCount(1, $one->batches);
        $this->assertSame([], $two->batches);
    }

    private function metric(string $name): Metric
    {
        return new Metric($name, null, null, new Sum([new NumberDataPoint(1, Attributes::create(), null, 1)], Temporality::Delta, true));
    }
}
