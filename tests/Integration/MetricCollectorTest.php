<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Integration;

use ColinODell\PsrTestLogger\TestLogger;
use Mantle\Testkit\TestCase;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\MetricCollector;
use n5s\WpObservability\Hook\WpHookKitHooks;
use n5s\WpObservability\Metrics\CustomMeter;
use n5s\WpObservability\Metrics\Data\Histogram as HistogramData;
use n5s\WpObservability\Metrics\Data\Metric;
use n5s\WpObservability\Metrics\Data\Sum;
use n5s\WpObservability\Metrics\Meter;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Trace\AttributesFactory;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\Test;

/**
 * The two actions fired by the real do_action() on the real WP_Hook, through the seam the package registers with and
 * its Rescue.
 */
final class MetricCollectorTest extends TestCase
{
    private const string COUNTER = 'wp_observability/counter';

    private const string HISTOGRAM = 'wp_observability/histogram';

    private Meter $meter;

    private TestLogger $logged;

    protected function setUp(): void
    {
        parent::setUp();
        $this->meter = new Meter(new TestClock(1));
        $this->logged = new TestLogger();
        $rescue = new Rescue($this->logged);
        // Whatever the boot of tests/bootstrap.php registered is removed; Mantle's per-test restore puts it back.
        \remove_all_actions(self::COUNTER);
        \remove_all_actions(self::HISTOGRAM);
        (new MetricCollector(new WpHookKitHooks($rescue), new CustomMeter($this->meter, new AttributesFactory(), $rescue)))->register(new Tracer(new TestClock(1), TraceId::generate(), true));
    }

    #[Test]
    public function bothActionsRecordThroughTheRealDoAction(): void
    {
        \do_action(self::COUNTER, 'mails.sent', 1, [], '{mail}');
        // The shorthand leaves the unit out: the counter keeps its first definition.
        \do_action(self::COUNTER, 'mails.sent', 2, ['newsletter' => 'weekly']);
        \do_action(self::HISTOGRAM, 'import.duration', 42.5, ['source' => 'csv'], 's', [10, 60]);

        $metrics = $this->meter->collect();

        $this->assertSame([['mails.sent', '{mail}'], ['import.duration', 's']], \array_map(static fn (Metric $metric): array => [$metric->name, $metric->unit], $metrics));
        $this->assertInstanceOf(Sum::class, $metrics[0]->data);
        $this->assertSame([1, 2], [$metrics[0]->data->dataPoints[0]->value, $metrics[0]->data->dataPoints[1]->value]);
        $this->assertSame(['newsletter' => 'weekly'], $metrics[0]->data->dataPoints[1]->attributes->toArray());
        $this->assertInstanceOf(HistogramData::class, $metrics[1]->data);
        $this->assertSame([0, 1, 0], $metrics[1]->data->dataPoints[0]->bucketCounts);
        $this->assertSame([], $this->logged->records);
    }

    #[Test]
    public function aCallWithoutArgumentsDoesNothing(): void
    {
        // do_action() passes an empty string when it is given no argument.
        \do_action(self::COUNTER);
        \do_action(self::HISTOGRAM);

        $this->assertSame([], $this->meter->collect());
        $this->assertSame([], $this->logged->records);
    }

    #[Test]
    public function aRefusedNameIsLoggedAndTheOtherListenersStillRun(): void
    {
        $seen = [];
        \add_action(self::COUNTER, static function (mixed $name) use (&$seen): void {
            $seen[] = $name;
        });

        \do_action(self::COUNTER, 'orders placed');

        $this->assertSame(['orders placed'], $seen);
        $this->assertSame([], $this->meter->collect());
        $this->assertCount(1, $this->logged->records);
        $this->assertStringContainsString('An instrument name starts with a letter', (string) $this->logged->records[0]['message']);
    }
}
