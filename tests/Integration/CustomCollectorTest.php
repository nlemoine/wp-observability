<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Integration;

use Composer\Autoload\ClassLoader;
use Mantle\Testkit\TestCase;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\BacktraceFactory;
use n5s\WpObservability\Collector\CustomCollector;
use n5s\WpObservability\Phase\Mark;
use n5s\WpObservability\Phase\Marks;
use n5s\WpObservability\Tests\Support\RecordingProcessor;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\SpansLimit;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * The caller of a span recorded from a callback of the real WP_Hook, with the frames the collector reads itself and the
 * directories of the real constants: the hook dispatch is skipped, and the caller is where the hook was fired. A call
 * made from a test is package infrastructure, so the listeners here stand for the package's own.
 */
final class CustomCollectorTest extends TestCase
{
    private const int T0 = 10_000_000_000;

    /** Fires the action on line 3, at file scope. */
    private const string PLUGIN = "<?php\n\n\\do_action('wpobs_custom_probe');\n";

    private RecordingProcessor $processor;

    private Tracer $tracer;

    private Marks $marks;

    private CustomCollector $collector;

    protected function setUp(): void
    {
        parent::setUp();
        $clock = new TestClock(self::T0);
        $this->processor = new RecordingProcessor();
        $this->tracer = new Tracer($clock, TraceId::generate(), true);
        $this->tracer->addSpanProcessor($this->processor);
        $this->tracer->startSpan('GET', SpanKind::Server, self::T0);
        $this->marks = new Marks();
        $this->collector = new CustomCollector($this->marks, $clock, new SpansLimit(), new BacktraceFactory(\array_keys(ClassLoader::getRegisteredLoaders())));
        $this->collector->register($this->tracer);
    }

    /** @return array<string, mixed> the attributes of the span of that name, once the tracer has ended */
    private function attributes(string $name): array
    {
        $this->tracer->end();
        $attributes = $this->processor->get($name)?->attributes->toArray();
        $this->assertIsArray($attributes, $name);

        return $attributes;
    }

    /** @return iterable<string, array{string, \Closure(): mixed, string, bool}> a hook, what fires it, the function that fires it, whether the plugins have loaded */
    public static function coreHooks(): iterable
    {
        foreach ([false, true] as $hasLoaded) {
            $when = $hasLoaded ? ', once the plugins have loaded' : ', before the plugins have loaded';
            yield 'a filter' . $when => ['bloginfo', static fn (): mixed => \get_bloginfo('name', 'display'), 'get_bloginfo', $hasLoaded];
            // No template part of that name exists: nothing is loaded.
            yield 'an action' . $when => ['get_template_part_wpobs', static fn (): mixed => \get_template_part('wpobs'), 'get_template_part', $hasLoaded];
        }
    }

    /** @param \Closure(): mixed $fire */
    #[Test]
    #[DataProvider('coreHooks')]
    public function aSpanRecordedFromAHookedCallbackIsAttributedToTheCoreFunctionThatFiredTheHook(string $hook, \Closure $fire, string $function, bool $hasLoaded): void
    {
        if ($hasLoaded) {
            $this->marks->record(Mark::end('plugins_loaded')->name, self::T0);
        }
        $calls = 0;
        \add_filter($hook, function (mixed $value) use (&$calls): mixed {
            ++$calls;
            $this->collector->record('custom', 'call ' . $calls, self::T0 + $calls, self::T0 + $calls + 1);

            return $value;
        });

        // Twice from the same call site: the second one is kept once the plugins have loaded.
        foreach ([1, 2] as $call) {
            $fire();
        }

        foreach (['call 1', 'call 2'] as $name) {
            $attributes = $this->attributes($name);
            $this->assertSame(['wp.component.type', 'code.function.name', 'code.file.path', 'code.line.number'], \array_keys($attributes));
            $this->assertSame('core', $attributes['wp.component.type']);
            $this->assertSame($function, $attributes['code.function.name']);
            $this->assertSame('wp-includes/general-template.php', $attributes['code.file.path']);
            $this->assertIsInt($attributes['code.line.number']);
        }
        $this->assertSame($this->attributes('call 1'), $this->attributes('call 2'));
    }

    #[Test]
    public function aSpanRecordedWhenAPluginFiresAnActionIsAttributedToThePluginFile(): void
    {
        $name = 'wpobs-custom-' . \bin2hex(\random_bytes(4));
        $dir = \WP_PLUGIN_DIR . '/' . $name;
        \add_action('wpobs_custom_probe', function (): void {
            $this->collector->record('custom', 'probe', self::T0 + 1, self::T0 + 2);
        });
        try {
            \mkdir($dir); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- a test's temporary directory, not a WordPress file.
            \file_put_contents($dir . '/plugin.php', self::PLUGIN); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a test's temporary directory, not a WordPress file.
            include $dir . '/plugin.php';
        } finally {
            if (\is_file($dir . '/plugin.php')) {
                \unlink($dir . '/plugin.php'); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- a test's temporary directory, not a WordPress file.
            }
            if (\is_dir($dir)) {
                \rmdir($dir); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- a test's temporary directory, not a WordPress file.
            }
        }

        // File-scope code has no function name.
        $this->assertSame([
            'wp.component.type' => 'plugin',
            'wp.component.name' => $name,
            'code.file.path' => 'wp-content/plugins/' . $name . '/plugin.php',
            'code.line.number' => 3,
        ], $this->attributes('probe'));
    }
}
