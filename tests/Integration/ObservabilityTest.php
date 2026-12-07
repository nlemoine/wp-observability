<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Integration;

use ColinODell\PsrTestLogger\TestLogger;
use Composer\Autoload\ClassLoader;
use Mantle\Testkit\TestCase;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\BacktraceFactory;
use n5s\WpObservability\Collector\CollectorInterface;
use n5s\WpObservability\Collector\Collectors;
use n5s\WpObservability\Collector\CustomCollector;
use n5s\WpObservability\Hook\WpHookKitHooks;
use n5s\WpObservability\Observability;
use n5s\WpObservability\Phase\Marks;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Tests\Support\RecordingProcessor;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\SpansLimit;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\Test;

/**
 * The API called from a plugin file of the real install, through Observability::get(), with the directories of the real
 * constants and the real WP_Hook. The object is set by each test and reset afterwards.
 */
final class ObservabilityTest extends TestCase
{
    private const int T0 = 10_000_000_000;

    private const int MS = 1_000_000;

    /** A plugin calling the API: trace() on line 5, recordSpan() on line 10. */
    private const string PLUGIN = <<<'PHP'
        <?php

        function %1$s_trace(callable $callback): void
        {
            \n5s\WpObservability\Observability::get()->trace('checkout', $callback);
        }

        function %1$s_record(int $start, int $end): void
        {
            \n5s\WpObservability\Observability::get()->recordSpan('refund', $start, $end);
        }

        PHP;

    private TestClock $clock;

    private RecordingProcessor $processor;

    private Tracer $tracer;

    private TestLogger $logger;

    private string $name;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new TestClock(self::T0);
        $this->processor = new RecordingProcessor();
        $this->tracer = new Tracer($this->clock, TraceId::generate(), true);
        $this->tracer->addSpanProcessor($this->processor);
        $this->tracer->startSpan('GET', SpanKind::Server, self::T0 - self::MS);
        $this->logger = new TestLogger();
        $rescue = new Rescue($this->logger);
        $collector = new CustomCollector(new Marks(), $this->clock, new SpansLimit(), new BacktraceFactory(\array_keys(ClassLoader::getRegisteredLoaders())));
        $collector->register($this->tracer);
        $collectors = new Collectors($rescue);
        $collectors->attach($this->tracer);
        $observability = new Observability($rescue, $this->clock, $collectors, new WpHookKitHooks($rescue), $this->tracer, $collector);
        Observability::set($observability);
        $this->name = 'wpobs_api_' . \bin2hex(\random_bytes(4));
        $this->dir = \WP_PLUGIN_DIR . '/' . \str_replace('_', '-', $this->name);
        \mkdir($this->dir); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- a test's temporary directory, not a WordPress file.
        \file_put_contents($this->dir . '/plugin.php', \sprintf(self::PLUGIN, $this->name)); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a test's temporary directory, not a WordPress file.
        require $this->dir . '/plugin.php';
    }

    protected function tearDown(): void
    {
        Observability::set(null);
        \unlink($this->dir . '/plugin.php'); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- a test's temporary directory, not a WordPress file.
        \rmdir($this->dir); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- a test's temporary directory, not a WordPress file.
        parent::tearDown();
    }

    private function span(string $name): SpanData
    {
        $this->tracer->end();
        $span = $this->processor->get($name);
        $this->assertInstanceOf(SpanData::class, $span, $name);

        return $span;
    }

    /** @return array<string, int|string> the attribution of a call made in the plugin file, on $line inside $function */
    private function plugin(string $function, int $line): array
    {
        return [
            'wp.component.type' => 'plugin',
            'wp.component.name' => \basename($this->dir),
            'code.function.name' => $function,
            'code.file.path' => 'wp-content/plugins/' . \basename($this->dir) . '/plugin.php',
            'code.line.number' => $line,
        ];
    }

    #[Test]
    public function aTraceAndARecordedSpanFromAPluginAreAttributedToItAndNestByAdoption(): void
    {
        $root = $this->tracer->getRootSpan()->getSpanId();
        $trace = $this->name . '_trace';
        $record = $this->name . '_record';

        // A block rendered from T0 + 1 ms to T0 + 6 ms, in the phase wp.template from T0 to T0 + 8 ms.
        $this->clock->advance(2 * self::MS);
        $trace(function (): void {
            $this->clock->advance(self::MS);
        });
        $record(self::T0 + 4 * self::MS, self::T0 + 5 * self::MS);
        $this->tracer->recordSpan('core/latest-posts', self::T0 + self::MS, self::T0 + 6 * self::MS);
        $this->tracer->recordSpan('wp.template', self::T0, self::T0 + 8 * self::MS, parentSpanId: $root);

        $checkout = $this->span('checkout');
        $refund = $this->span('refund');
        $block = $this->span('core/latest-posts');
        $phase = $this->span('wp.template');
        $this->assertSame($this->plugin($trace, 5), $checkout->attributes->toArray());
        $this->assertSame($this->plugin($record, 10), $refund->attributes->toArray());
        $this->assertTrue($checkout->parentSpanId?->equals($block->spanId) ?? false, 'inside the block');
        $this->assertTrue($refund->parentSpanId?->equals($block->spanId) ?? false);
        $this->assertTrue($block->parentSpanId?->equals($phase->spanId) ?? false, 'under the phase');
        $this->assertSame([], $this->logger->records);
    }

    #[Test]
    public function aLateCollectorRegistersThroughTheRegistryAndListensThroughTheSeam(): void
    {
        $hook = $this->name . '_order';
        $collector = new readonly class ($hook) implements CollectorInterface {
            public function __construct(private string $hook)
            {
            }

            public function register(Tracer $tracer): void
            {
                $observability = Observability::get();
                $observability->getHooks()->addAction($this->hook, static function () use ($observability): void {
                    $observability->trace('woocommerce.order', static fn (): null => null);
                }, 10, 0);
            }
        };

        Observability::get()->getCollectors()->add($collector);
        \do_action($hook);

        $this->assertInstanceOf(SpanData::class, $this->span('woocommerce.order'));
        $this->assertSame([], $this->logger->records);
    }
}
