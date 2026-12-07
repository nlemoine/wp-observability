<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Integration;

use Composer\Autoload\ClassLoader;
use Mantle\Testkit\TestCase;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\BacktraceFactory;
use n5s\WpObservability\Collector\CronCollector;
use n5s\WpObservability\Collector\ErrorCollector;
use n5s\WpObservability\Collector\ExceptionDataFactory;
use n5s\WpObservability\Collector\RestCollector;
use n5s\WpObservability\ErrorHandler\ErrorHandler;
use n5s\WpObservability\Hook\WpHookKitHooks;
use n5s\WpObservability\Logs\Logger;
use n5s\WpObservability\Logs\LogRecord;
use n5s\WpObservability\Phase\Marks;
use n5s\WpObservability\Request\Constants;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Tests\Support\ErrorHandlerState;
use n5s\WpObservability\Tests\Support\RecordingHooks;
use n5s\WpObservability\Tests\Support\RecordingLogRecordProcessor;
use n5s\WpObservability\Tests\Support\RecordingProcessor;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\Test;

// phpcs:disable WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler, WordPress.PHP.DevelopmentFunctions.error_log_trigger_error, WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting -- the handler stacks, the mask and the errors raised are what these tests drive.

/**
 * A collector of the test's own on the real WP_Hook, with the handlers registered above a bottom handler of the test
 * that returns true: WordPress and PHPUnit see none of the errors raised. Both stacks and the mask are put back.
 */
final class ErrorCollectorTest extends TestCase
{
    private const string CRON_HOOK = 'wpobs_errors_event';

    /** A plugin that raises a warning itself (line 5) and through core (line 10). */
    private const string PLUGIN = <<<'PHP'
        <?php

        function %1$s_warn(): void
        {
            \trigger_error('raised in the plugin', \E_USER_WARNING);
        }

        function %1$s_core(): void
        {
            \wp_trigger_error('%1$s_core', 'raised in core', \E_USER_WARNING);
        }

        PHP;

    private Tracer $tracer;

    private RecordingProcessor $spans;

    private RecordingLogRecordProcessor $records;

    private ErrorCollector $collector;

    private WpHookKitHooks $hooks;

    /** @var list<callable> */
    private array $errorHandlers = [];

    /** @var list<callable> */
    private array $exceptionHandlers = [];

    private int $errorReporting;

    protected function setUp(): void
    {
        parent::setUp();
        $this->errorHandlers = ErrorHandlerState::getErrorHandlers();
        $this->exceptionHandlers = ErrorHandlerState::getExceptionHandlers();
        // PHPUnit's handler narrows the mask while a test runs.
        $this->errorReporting = \error_reporting(\E_ALL);
        \set_error_handler(static fn (): bool => true);
        $clock = new TestClock(10_000_000_000);
        $this->spans = new RecordingProcessor();
        $this->records = new RecordingLogRecordProcessor();
        $this->tracer = new Tracer($clock, TraceId::generate(), true);
        $this->tracer->addSpanProcessor($this->spans);
        $this->tracer->startSpan('GET', SpanKind::Server);
        $logger = new Logger();
        $logger->addLogRecordProcessor($this->records);
        $rescue = new Rescue(rethrow: true);
        $this->hooks = new WpHookKitHooks($rescue);
        $backtraces = new BacktraceFactory(\array_keys(ClassLoader::getRegisteredLoaders()));
        $this->collector = new ErrorCollector($this->hooks, $clock, new ExceptionDataFactory($backtraces), $backtraces, $logger, $rescue, handler: new ErrorHandler());
        $this->collector->register($this->tracer);
    }

    protected function tearDown(): void
    {
        ErrorHandlerState::restore($this->errorHandlers, $this->exceptionHandlers);
        \error_reporting($this->errorReporting);
        \wp_unschedule_hook(self::CRON_HOOK);
        parent::tearDown();
    }

    private function span(string $name): SpanData
    {
        $span = $this->spans->get($name);
        $this->assertInstanceOf(SpanData::class, $span, $name);

        return $span;
    }

    #[Test]
    public function theFiveHooksHoldTheArmingOnTheRealHook(): void
    {
        foreach (ErrorCollector::HOOKS as $hook) {
            $registered = $GLOBALS['wp_filter'][$hook] ?? null;
            $this->assertInstanceOf(\WP_Hook::class, $registered, $hook);
            $this->assertArrayHasKey(\PHP_INT_MIN, $registered->callbacks, $hook);
        }
        // A theme's owner registered meanwhile: the end of after_setup_theme puts the package back on top.
        \set_error_handler(static fn (): bool => true);
        \do_action('after_setup_theme');

        $top = \set_error_handler(static fn (): bool => false);
        \restore_error_handler();
        $this->assertIsCallable($top);
        $this->assertTrue(ErrorHandlerState::isPackage($top));
    }

    #[Test]
    public function aWarningInsideARestCallbackLandsOnItsDispatchSpan(): void
    {
        unset($GLOBALS['wp_rest_server']);
        (new RestCollector(new Marks(), $this->hooks))->register($this->tracer);
        \add_action('rest_api_init', static function (): void {
            \register_rest_route('wpobs/v1', '/warn', [
                'methods' => 'GET',
                'permission_callback' => '__return_true',
                'callback' => static function (): array {
                    \trigger_error('raised in a REST callback', \E_USER_WARNING);

                    return [];
                },
            ]);
        });

        \rest_do_request(new \WP_REST_Request('GET', '/wpobs/v1/warn'));
        $this->collector->end();

        $dispatch = $this->span('wp.rest.dispatch');
        $this->assertCount(1, $dispatch->events);
        $this->assertSame('raised in a REST callback', $dispatch->events[0]->exception?->message);
        $this->assertCount(1, $this->records->records);
        $this->assertTrue($this->records->records[0]->spanId?->equals($dispatch->spanId));
    }

    #[Test]
    public function aWarningInsideACronEventLandsOnItsSpan(): void
    {
        $this->assertTrue(\wp_schedule_single_event(\time() - 60, self::CRON_HOOK));
        $hooks = new RecordingHooks();
        (new CronCollector(new Marks(), $hooks, static fn (): Constants => new Constants(doingCron: true)))->register($this->tracer);
        $hooks->fire('wp_loaded', \PHP_INT_MIN);

        $hooks->fire(self::CRON_HOOK, \PHP_INT_MIN);
        \trigger_error('raised in a cron event', \E_USER_NOTICE);
        $hooks->fire(self::CRON_HOOK, \PHP_INT_MAX);
        $this->collector->end();

        $event = $this->span('cron.' . self::CRON_HOOK);
        $this->assertSame('raised in a cron event', $event->events[0]->exception?->message);
        $this->assertTrue($this->records->records[0]->spanId?->equals($event->spanId));
    }

    #[Test]
    public function anErrorRaisedInAPluginOrInCoreCalledFromItIsAttributedToThePlugin(): void
    {
        $name = 'wpobs_errors_' . \bin2hex(\random_bytes(4));
        $dir = \WP_PLUGIN_DIR . '/' . \str_replace('_', '-', $name);
        \mkdir($dir); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- a test's temporary directory, not a WordPress file.
        \file_put_contents($dir . '/plugin.php', \sprintf(self::PLUGIN, $name)); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a test's temporary directory, not a WordPress file.
        try {
            require $dir . '/plugin.php';
            ($name . '_warn')();
            ($name . '_core')();
            // Raised at file scope, not inside an internal function: the plugin's one frame is where the error was raised.
            \file_put_contents($dir . '/load.php', "<?php\n\n\$values = [];\n\$values['missing'];\n"); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a test's temporary directory, not a WordPress file.
            require $dir . '/load.php';
            $this->collector->end();
        } finally {
            if (\is_file($dir . '/load.php')) {
                \unlink($dir . '/load.php'); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- a test's temporary directory, not a WordPress file.
            }
            \unlink($dir . '/plugin.php'); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- a test's temporary directory, not a WordPress file.
            \rmdir($dir); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- a test's temporary directory, not a WordPress file.
        }

        [$plugin, $core, $load] = $this->records->records;
        $this->assertInstanceOf(LogRecord::class, $load);
        foreach ([$plugin, $core, $load] as $record) {
            $this->assertSame('plugin', $record->attributes->get('wp.component.type'));
            $this->assertSame(\basename($dir), $record->attributes->get('wp.component.name'));
        }
        $this->assertSame('wp-content/plugins/' . \basename($dir) . '/plugin.php', $plugin->attributes->get('code.file.path'));
        $this->assertSame(5, $plugin->attributes->get('code.line.number'));
        // Raised inside an internal function: the first frame names it, as PHP's own layout does ("#0 plugin.php(5):
        // trigger_error()"), and the next one the function the call was made in.
        $this->assertSame('trigger_error', $plugin->attributes->get('code.function.name'));
        $this->assertSame($name . '_warn', $plugin->exception?->frames[1]->function);
        $this->assertSame('wp-includes/functions.php', $core->attributes->get('code.file.path'));
        $this->assertSame('trigger_error', $core->attributes->get('code.function.name'));
        $this->assertSame('wp_trigger_error', $core->exception?->frames[1]->function);
        $this->assertSame('wp-content/plugins/' . \basename($dir) . '/plugin.php', $core->exception->frames[2]->file);
    }
}

// phpcs:enable
