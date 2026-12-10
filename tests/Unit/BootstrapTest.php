<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit;

use ColinODell\PsrTestLogger\TestLogger;
use Composer\InstalledVersions;
use Http\Mock\Client;
use n5s\WpObservability\Bootstrap;
use n5s\WpObservability\Collector\CollectorInterface;
use n5s\WpObservability\Collector\CronCollector;
use n5s\WpObservability\Collector\CustomCollector;
use n5s\WpObservability\Collector\ErrorCollector;
use n5s\WpObservability\Collector\HttpCollector;
use n5s\WpObservability\Collector\MailCollector;
use n5s\WpObservability\Collector\OverviewCollector;
use n5s\WpObservability\Collector\PreinitializedHook;
use n5s\WpObservability\Collector\RestCollector;
use n5s\WpObservability\Collector\SqlCollector;
use n5s\WpObservability\Collector\UpdateCollector;
use n5s\WpObservability\Collector\WpCliCollector;
use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Exception\InvalidLogLevelException;
use n5s\WpObservability\Exception\LogicException;
use n5s\WpObservability\Export\Otlp\Deadline;
use n5s\WpObservability\Export\Otlp\LogRecordExporter;
use n5s\WpObservability\Export\Otlp\MetricExporter;
use n5s\WpObservability\Export\Otlp\PsrTransport;
use n5s\WpObservability\Export\Otlp\SpanExporter;
use n5s\WpObservability\Logs\Channel;
use n5s\WpObservability\Logs\ChannelLogger;
use n5s\WpObservability\Logs\LogRecord;
use n5s\WpObservability\Logs\Severity;
use n5s\WpObservability\Metrics\Meter;
use n5s\WpObservability\Metrics\SpanMetricsProcessor;
use n5s\WpObservability\Observability;
use n5s\WpObservability\OpenTelemetry\MeterProvider;
use n5s\WpObservability\OpenTelemetry\TracerProvider;
use n5s\WpObservability\Request\RequestContext;
use n5s\WpObservability\ServerTiming\ServerTimingProcessor;
use n5s\WpObservability\Tests\Support\ErrorHandlerState;
use n5s\WpObservability\Tests\Support\OpenTelemetryState;
use n5s\WpObservability\Tests\Support\Process;
use n5s\WpObservability\Tests\Support\RecordingLogRecordProcessor;
use n5s\WpObservability\Tests\Support\RecordingProcessor;
use n5s\WpObservability\Tests\Support\WpCliState;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\ExceptionData;
use n5s\WpObservability\Trace\ResourceInfo;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanEvent;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\SpansLimit;
use n5s\WpObservability\Trace\StatusData;
use n5s\WpObservability\Trace\Tracer;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\LoggerHolder;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\Context\ContextStorageInterface;
use OpenTelemetry\Context\ContextStorageScopeInterface;
use OpenTelemetry\Context\ExecutionContextAwareInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\WithoutErrorHandler;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;

final class BootstrapTest extends TestCase
{
    private const string ENDPOINT = 'http://collector.test:4318';

    private const array DETAIL_HOOKS = ['log_query_custom_data', 'enable_loading_advanced_cache_dropin', 'enable_loading_object_cache_dropin', 'pre_http_request', 'plugin_loaded', 'mu_plugin_loaded', 'shutdown', 'wp_head', 'the_content', 'interactivity_process_directives', 'render_block', 'wp_observability/start', 'wp_observability/stop', 'wp_observability/log', ...ErrorCollector::HOOKS];

    private mixed $filters;

    /** @var array<string, mixed> */
    private array $server;

    /** @var array<string, string|false> the getenv() values a test removed, put back by tearDown() */
    private array $environment = [];

    /** WordPress's $timestart, live under the Mantle bootstrap: unset for each boot, as before wp-settings.php. */
    private mixed $timestart = null;

    /** @var list<array{string, bool}> what the header seam of bootstrap() received: the header and the replace flag */
    private array $headers = [];

    /** How many times the boot asked the headers_sent() seam of bootstrap(). */
    private int $headersSentCalls = 0;

    /** @var list<array{string, bool}> what a boot built by bootstrap() asked define() for */
    private array $defines = [];

    /** How many times a boot called the getrusage() seam getrusage() built. */
    private int $readings = 0;

    public static function setUpBeforeClass(): void
    {
        // Without WordPress (composer test:unit) the REST classes are these stubs; under Mantle the real ones.
        require_once __DIR__ . '/../Support/stubs/wordpress.php';
        // The armings fired by hand remove themselves through remove_filter().
        require_once __DIR__ . '/../Support/stubs/plugin.php';
    }

    protected function setUp(): void
    {
        // boot() registers hooks through wp-hook-kit, which writes $wp_filter even without WordPress;
        // under the Mantle bootstrap that global is live for the whole process. Under Mantle it holds
        // WP_Hook objects that add_filter() mutates in place, hence the clones (as Mantle's own backup does).
        $filters = $GLOBALS['wp_filter'] ?? null;
        $this->filters = \is_array($filters)
            ? \array_map(static fn (mixed $hook): mixed => \is_object($hook) ? clone $hook : $hook, $filters)
            : $filters;
        $this->server = $_SERVER;
        // A neutral request: under the Mantle bootstrap a request test may have left its URI behind, and a /wp-json/
        // path would make every boot here a REST request.
        unset($_SERVER['REQUEST_URI'], $_SERVER['QUERY_STRING']);
        $this->timestart = $GLOBALS['timestart'] ?? null;
        unset($GLOBALS['timestart']);
        // Under the Mantle bootstrap the process boot wired the accessor, which would refuse every builder here.
        Observability::set(null);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wp_filter']);
        if ($this->filters !== null) {
            $GLOBALS['wp_filter'] = $this->filters;
        }
        $_SERVER = $this->server;
        // A test may set it, as timer_start() would after the boot.
        unset($GLOBALS['timestart']);
        if ($this->timestart !== null) {
            $GLOBALS['timestart'] = $this->timestart;
        }
        // Every boot sets the accessor: none is left for the next test.
        Observability::set(null);
        foreach ($this->environment as $name => $value) {
            \putenv(\is_string($value) ? $name . '=' . $value : $name); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv -- restores what the test removed.
        }
        // handleShutdown() never runs in-process: what a boot with the bridge wrote into OpenTelemetry's static state.
        OpenTelemetryState::reset();
        // Every default boot registers the package's handlers on both stacks.
        ErrorHandlerState::reset();
        // A boot under WP-CLI adds the WP-CLI collector's callbacks to WP_CLI::$hooks.
        WpCliState::reset();
    }

    /**
     * @param array<string, string> $variables
     * @return \Closure(string): ?string
     */
    private function env(array $variables): \Closure
    {
        return static fn (string $name): ?string => $variables[$name] ?? null;
    }

    private function warningCount(TestLogger $logger): int
    {
        return \count($logger->recordsByLevel[LogLevel::WARNING] ?? []);
    }

    /**
     * The callbacks registered on a hook at a priority, whether wp-hook-kit wrote them before WordPress
     * loaded (plain arrays) or through add_filter() under the Mantle bootstrap (a WP_Hook object).
     *
     * @return list<mixed>
     */
    private function callbacks(string $hook, int $priority): array
    {
        $filters = $GLOBALS['wp_filter'] ?? [];
        $registered = \is_array($filters) ? ($filters[$hook] ?? []) : [];
        $byPriority = \is_object($registered) && \property_exists($registered, 'callbacks') ? $registered->callbacks : $registered;
        $callbacks = \is_array($byPriority) && \is_array($byPriority[$priority] ?? null) ? $byPriority[$priority] : [];

        return \array_values(\array_column($callbacks, 'function'));
    }

    /** The callback at $index among those registered on the hook at $priority, the last one by default. */
    private function registered(string $hook, int $priority, ?int $index = null): callable
    {
        $callbacks = $this->callbacks($hook, $priority);
        $callback = $index === null ? \end($callbacks) : ($callbacks[$index] ?? null);
        $this->assertIsCallable($callback);

        return $callback;
    }

    /** Art4's adapter shape: one object that is the PSR-18 client and both PSR-17 factories. */
    private function clientWithFactories(): ClientInterface&RequestFactoryInterface&StreamFactoryInterface
    {
        // phpcs:ignore PHPCompatibility.Keywords.ForbiddenNames.implementsFound -- false positive: a readonly anonymous class (PHP 8.3).
        return new readonly class implements ClientInterface, RequestFactoryInterface, StreamFactoryInterface {
            private Psr17Factory $factory;

            private Client $client;

            public function __construct()
            {
                $this->factory = new Psr17Factory();
                $this->client = new Client($this->factory);
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                return $this->client->sendRequest($request);
            }

            // phpcs:ignore SlevomatCodingStandard.TypeHints.ParameterTypeHint.MissingNativeTypeHint -- PSR-17 declares $uri untyped; a type here would narrow it.
            public function createRequest(string $method, $uri): RequestInterface
            {
                return $this->factory->createRequest($method, $uri);
            }

            public function createStream(string $content = ''): StreamInterface
            {
                return $this->factory->createStream($content);
            }

            public function createStreamFromFile(string $filename, string $mode = 'r'): StreamInterface
            {
                return $this->factory->createStreamFromFile($filename, $mode);
            }

            // phpcs:ignore SlevomatCodingStandard.TypeHints.ParameterTypeHint.MissingNativeTypeHint -- PSR-17 declares $resource untyped; a type here would narrow it.
            public function createStreamFromResource($resource): StreamInterface
            {
                return $this->factory->createStreamFromResource($resource);
            }
        };
    }

    /** @return CollectorInterface&object{registeredWith: list<Tracer>} */
    private function recordingCollector(): CollectorInterface
    {
        return new class implements CollectorInterface {
            /** @var list<Tracer> */
            public array $registeredWith = [];

            public function register(Tracer $tracer): void
            {
                $this->registeredWith[] = $tracer;
            }
        };
    }

    /** @return array<string, int> the callbacks the boot added at PHP_INT_MIN, by hook */
    private function bootAndCount(Bootstrap $bootstrap): array
    {
        $before = [];
        foreach (self::DETAIL_HOOKS as $hook) {
            $before[$hook] = \count($this->callbacks($hook, \PHP_INT_MIN));
        }
        $tracer = $bootstrap->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);
        $added = [];
        foreach (self::DETAIL_HOOKS as $hook) {
            $added[$hook] = \count($this->callbacks($hook, \PHP_INT_MIN)) - $before[$hook];
        }
        $tracer->end();
        // Each count stands for the boot of its own process: the next builder of the test is not refused.
        Observability::set(null);

        return $added;
    }

    #[Test]
    public function aDisabledSdkBootsToNullWithoutLogging(): void
    {
        $logger = new TestLogger();
        $tracer = Bootstrap::fromEnvironment(static fn (string $name): ?string => $name === 'OTEL_SDK_DISABLED' ? 'true' : null)
            ->withLogger($logger)
            ->boot();

        $this->assertNull($tracer);
        $this->assertSame([], $logger->records);
    }

    #[Test]
    public function anInvalidVariableIsLoggedAsAWarningAndTheSdkStillBoots(): void
    {
        $logger = new TestLogger();
        $tracer = Bootstrap::fromEnvironment(static fn (string $name): ?string => $name === 'OTEL_TRACES_SAMPLER' ? 'coin_flip' : null)
            ->withLogger($logger)
            ->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertTrue($logger->hasWarningThatContains('[wp-observability] OTEL_TRACES_SAMPLER:'));
        $this->assertFalse($logger->hasErrorRecords());
        $tracer->end(); // the test's own cleanup; the registered shutdown function then finds the tracer ended
    }

    /** @return iterable<string, array{array<string, string>, bool}> */
    public static function bootWarnings(): iterable
    {
        yield 'a configuration warning' => [['OTEL_TRACES_SAMPLER' => 'coin_flip'], false];
        yield 'an endpoint without a client' => [['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT], false];
        yield 'a client without an endpoint' => [[], true];
    }

    /** @param array<string, string> $variables */
    #[Test]
    #[DataProvider('bootWarnings')]
    public function aLoggerFailingOnABootWarningCannotAbortTheBoot(array $variables, bool $client): void
    {
        $bootstrap = Bootstrap::fromEnvironment($this->env($variables))
            ->withLogger(new class extends AbstractLogger {
                /** @param array<mixed> $context */
                public function log(mixed $level, string|\Stringable $message, array $context = []): void
                {
                    throw new \UnexpectedValueException('The stream could not be opened.');
                }
            })
            ->withRethrow(); // a warning is never rethrown, even in development
        if ($client) {
            $bootstrap->withHttpClient(new Client(new Psr17Factory()));
        }

        $tracer = $bootstrap->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $tracer->end();
    }

    #[Test]
    public function withRethrowABootFailureSurfaces(): void
    {
        $this->expectException(\RuntimeException::class);

        Bootstrap::fromEnvironment(static function (string $name): ?string {
            throw new \RuntimeException('env reader down');
        })
            ->withRethrow()
            ->boot();
    }

    #[Test]
    public function collectorsAreNotReachableBeforeBoot(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('boot()');

        Bootstrap::fromEnvironment(static fn (string $name): ?string => null)->getCollectors();
    }

    #[Test]
    public function aCollectorAddedAfterBootIsRegisteredAtOnce(): void
    {
        $bootstrap = Bootstrap::fromEnvironment($this->env([]));
        $tracer = $bootstrap->boot();
        $collector = $this->recordingCollector();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $bootstrap->getCollectors()->add($collector);

        $this->assertSame([$tracer], $collector->registeredWith);
        $tracer->end();
    }

    #[Test]
    public function collectorsStayUsableAfterADisabledBoot(): void
    {
        $bootstrap = Bootstrap::fromEnvironment($this->env(['OTEL_SDK_DISABLED' => 'true']));
        $collector = $this->recordingCollector();

        $this->assertNull($bootstrap->boot());
        $bootstrap->getCollectors()->add($collector); // the kill switch must not crash an integrator's mu-plugin

        $this->assertSame([], $collector->registeredWith, 'queued, nothing is attached');
    }

    #[Test]
    public function collectorsStayUsableAfterAFailedBoot(): void
    {
        $logger = new TestLogger();
        $bootstrap = Bootstrap::fromEnvironment(static function (string $name): ?string {
            throw new \RuntimeException('env reader down');
        })->withLogger($logger);
        $collector = $this->recordingCollector();

        $this->assertNull($bootstrap->boot());
        $bootstrap->getCollectors()->add($collector);

        $this->assertSame([], $collector->registeredWith, 'queued, nothing is attached');
        $this->assertTrue($logger->hasErrorThatContains('env reader down'));
    }

    #[Test]
    public function aSecondBootIsRefusedAndLogged(): void
    {
        $logger = new TestLogger();
        $bootstrap = Bootstrap::fromEnvironment($this->env([]))->withLogger($logger);
        $tracer = $bootstrap->boot();
        $collector = $this->recordingCollector();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertNull($bootstrap->boot(), 'a second pipeline would double the export and the Server-Timing entries');
        $this->assertTrue($logger->hasErrorThatContains('Bootstrap::boot() has already run: a second boot'));
        $bootstrap->getCollectors()->add($collector);
        $this->assertSame([$tracer], $collector->registeredWith, 'the first boot keeps its registry');
        $tracer->end();
    }

    #[Test]
    public function aSecondBootOfADisabledBuilderIsRefusedAndKeepsItsObservability(): void
    {
        // No tracer is wired here: the builder's own flag refuses the second boot, not the accessor.
        $logger = new TestLogger();
        $bootstrap = Bootstrap::fromEnvironment($this->env(['OTEL_SDK_DISABLED' => 'true']))->withLogger($logger);
        $this->assertNull($bootstrap->boot());
        $observability = Observability::get();

        $this->assertNull($bootstrap->boot());

        $this->assertTrue($logger->hasErrorThatContains('Bootstrap::boot() has already run: a second boot'));
        $this->assertSame($observability, Observability::get());
    }

    #[Test]
    public function aBootSetsTheObservabilityItWiredOnAnExportedTrace(): void
    {
        $bootstrap = Bootstrap::fromEnvironment($this->env([]));
        $tracer = $bootstrap->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);
        $processor = new RecordingProcessor();
        $tracer->addSpanProcessor($processor);

        $observability = Observability::get();
        $result = $observability->trace('checkout', static fn (): string => 'paid');

        $this->assertSame($observability, Observability::get(), 'kept');
        $this->assertSame($tracer, $observability->getTracer());
        $this->assertSame($bootstrap->getCollectors(), $observability->getCollectors());
        $this->assertSame('paid', $result);
        $tracer->end();
        $this->assertInstanceOf(SpanData::class, $processor->get('checkout'), 'the collector of third-party spans is wired');
    }

    /** @return iterable<string, array{\Closure(Bootstrap): Bootstrap, string}> withExceptionMessages() as called, and the message kept */
    public static function exceptionMessages(): iterable
    {
        $message = 'Refused by https://api.example.com/v1/charge';
        yield 'by default' => [static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap, $message];
        yield 'called without an argument' => [static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap->withExceptionMessages(), $message];
        yield 'on' => [static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap->withExceptionMessages(true), $message];
        yield 'off' => [static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap->withExceptionMessages(false), ''];
    }

    /** @param \Closure(Bootstrap): Bootstrap $configure */
    #[Test]
    #[DataProvider('exceptionMessages')]
    public function theMessageOptionReachesTheExceptionEventsOfTraceAndOfTheBridge(\Closure $configure, string $message): void
    {
        $tracer = $configure(Bootstrap::fromEnvironment($this->env([]))->withOpenTelemetry())->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);
        $processor = new RecordingProcessor();
        $tracer->addSpanProcessor($processor);
        $exception = new \RuntimeException('Refused by https://user:hunter2@api.example.com/v1/charge?token=hunter2');

        try {
            Observability::get()->trace('checkout', static fn (): never => throw $exception);
        } catch (\RuntimeException) {
            // Passed through.
        }
        $span = Globals::tracerProvider()->getTracer('acme')->spanBuilder('charge')->startSpan();
        $span->recordException($exception, ['exception.message' => $exception->getMessage()]);
        $span->setStatus(StatusCode::STATUS_ERROR, $exception->getMessage());
        $span->end();
        $tracer->end();

        $checkout = $processor->get('checkout');
        $charge = $processor->get('charge');
        $this->assertInstanceOf(SpanData::class, $checkout);
        $this->assertInstanceOf(SpanData::class, $charge);
        $this->assertSame(['RuntimeException', $message], [$checkout->events[0]->exception?->type, $checkout->events[0]->exception?->message]);
        $this->assertSame(['RuntimeException', $message], [$charge->events[0]->exception?->type, $charge->events[0]->exception?->message]);
        $this->assertSame($message === '' ? [] : ['exception.message' => $message], $charge->events[0]->attributes->toArray(), 'the attribute rule has the same switch');
        $this->assertSame($message, $charge->status->description);
        $this->assertStringNotContainsString('hunter2', \serialize($processor->spans));
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function samplingDecisions(): iterable
    {
        yield 'sampled' => [[]];
        yield 'not sampled' => [['OTEL_TRACES_SAMPLER' => 'always_off']];
    }

    /** @param array<string, string> $variables */
    #[Test]
    #[DataProvider('samplingDecisions')]
    public function everyBootHasALoggerWhoseProcessorsObservabilityTakes(array $variables): void
    {
        $tracer = Bootstrap::fromEnvironment($this->env($variables))->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);
        $processor = new RecordingLogRecordProcessor();

        $this->assertSame([], Observability::get()->getLogRecordProcessors(), 'none until the site adds one: nothing exports records yet');
        Observability::get()->addLogRecordProcessor($processor);

        $this->assertSame([$processor], Observability::get()->getLogRecordProcessors());
        $tracer->end();
    }

    /** @param array<string, string> $variables */
    #[Test]
    #[DataProvider('samplingDecisions')]
    public function everyBootWiresAPsrLoggerOnTheTraceAndTheRules(array $variables): void
    {
        $tracer = Bootstrap::fromEnvironment($this->env($variables))->withExceptionMessages(false)->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);
        $processor = new RecordingLogRecordProcessor();
        Observability::get()->addLogRecordProcessor($processor);
        $deep = static function (int $depth) use (&$deep): never {
            if ($depth === 0) {
                throw new \RuntimeException('Refused');
            }
            $deep($depth - 1);
        };
        try {
            $deep(30);
        } catch (\RuntimeException $exception) {
        }

        $logger = Observability::get()->getLogger();
        $logger->error('Checkout failed', ['exception' => $exception ?? null, 'exception.message' => 'Refused', 'order' => 12]);

        $this->assertSame($logger, Observability::get()->getLogger());
        $this->assertCount(1, $processor->records);
        $record = $processor->records[0];
        $this->assertTrue($record->traceId?->equals($tracer->getTraceId()) ?? false);
        $this->assertTrue($record->spanId?->equals($tracer->getRootSpan()->getSpanId()) ?? false);
        $this->assertSame($tracer->isSampled(), $record->sampled);
        $this->assertSame(['order' => 12], $record->attributes->toArray(), 'the attribute rule with the message option');
        $this->assertSame(['RuntimeException', ''], [$record->exception?->type, $record->exception?->message]);
        $this->assertCount(CustomCollector::FRAME_COUNT_LIMIT, $record->exception->frames ?? []);
        $tracer->end();
    }

    /**
     * @param array<string, string> $variables
     * @param ?callable(Bootstrap): void $configure
     */
    #[Test]
    #[DataProvider('inertBoots')]
    public function aBootThatRecordsNothingHasAnInertPsrLogger(array $variables, ?callable $configure): void
    {
        $logged = new TestLogger();
        $bootstrap = Bootstrap::fromEnvironment($this->env($variables))->withLogger($logged);
        if ($configure !== null) {
            $configure($bootstrap);
        }
        $this->assertNull($bootstrap->boot());
        $logged->records = [];

        $logger = Observability::get()->getLogger();
        $logger->critical('nothing', ['exception' => new \RuntimeException()]);

        $this->assertSame($logger, Observability::get()->getLogger());
        $this->assertNull(Observability::get()->getSpanContext());
        $this->assertSame([], $logged->records);
        $this->expectException(InvalidLogLevelException::class);
        $logger->log('verbose', 'nothing');
    }

    #[Test]
    public function aDisabledSiteHasNoLogger(): void
    {
        $this->assertNull(Bootstrap::fromEnvironment($this->env(['OTEL_SDK_DISABLED' => 'true']))->boot());

        Observability::get()->addLogRecordProcessor(new RecordingLogRecordProcessor());

        $this->assertSame([], Observability::get()->getLogRecordProcessors());
    }

    #[Test]
    public function onATraceNobodyReceivesTheObservabilityRecordsNothing(): void
    {
        $tracer = Bootstrap::fromEnvironment($this->env(['OTEL_TRACES_SAMPLER' => 'always_off']))->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);
        $processor = new RecordingProcessor();
        $tracer->addSpanProcessor($processor);

        $result = Observability::get()->trace('checkout', static fn (): string => 'paid');

        $this->assertSame($tracer, Observability::get()->getTracer());
        $this->assertSame('paid', $result);
        $tracer->end();
        $this->assertNull($processor->get('checkout'), 'no collector of third-party spans');
    }

    /** @return iterable<string, array{array<string, string>, ?callable(Bootstrap): void}> */
    public static function inertBoots(): iterable
    {
        yield 'a disabled boot' => [['OTEL_SDK_DISABLED' => 'true'], null];
        yield 'a failed boot' => [[], static function (Bootstrap $bootstrap): void {
            $bootstrap->withSqlQueriesSampleRate(2.0);
        },];
        yield 'a boot failed by its log level' => [[], static function (Bootstrap $bootstrap): void {
            $bootstrap->withLogLevel('verbose');
        },];
        yield 'a boot told to record nothing' => [[], static function (Bootstrap $bootstrap): void {
            $bootstrap->withRecording(false);
        },];
    }

    /**
     * @param array<string, string> $variables
     * @param ?callable(Bootstrap): void $configure
     */
    #[Test]
    #[DataProvider('inertBoots')]
    public function aBootThatRecordsNothingSetsAnInertObservability(array $variables, ?callable $configure): void
    {
        $bootstrap = Bootstrap::fromEnvironment($this->env($variables))->withLogger(new TestLogger());
        if ($configure !== null) {
            $configure($bootstrap);
        }

        $this->assertNull($bootstrap->boot());

        $observability = Observability::get();
        $this->assertSame($observability, Observability::get(), 'kept, unlike the one get() makes before any boot');
        $this->assertNull($observability->getTracer());
        $this->assertSame($bootstrap->getCollectors(), $observability->getCollectors());
        $this->assertSame(7, $observability->trace('checkout', static fn (): int => 7));
    }

    #[Test]
    public function aBootFailingInAttachLeavesTheInertObservability(): void
    {
        // A hook entry no collector can add to: under rethrow, a registration in attach() throws, and the boot fails.
        if (!\is_array($GLOBALS['wp_filter'] ?? null)) {
            $GLOBALS['wp_filter'] = [];
        }
        $GLOBALS['wp_filter']['shutdown'] = new \stdClass();
        $bootstrap = Bootstrap::fromEnvironment($this->env([]))->withLogger(new TestLogger())->withRethrow();

        $thrown = null;
        try {
            $bootstrap->boot();
        } catch (\Throwable $throwable) {
            $thrown = $throwable;
        }

        $this->assertInstanceOf(\Throwable::class, $thrown, 'attach() failed');
        $this->assertNull(Observability::get()->getTracer(), 'the wired object is set only once attach() returned');
        $this->assertSame($bootstrap->getCollectors(), Observability::get()->getCollectors(), 'the unattached registry of the inert object');
    }

    #[Test]
    public function aRefusedSecondBootKeepsTheObservabilityOfTheFirst(): void
    {
        $bootstrap = Bootstrap::fromEnvironment($this->env([]))->withLogger(new TestLogger());
        $tracer = $bootstrap->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);
        $first = Observability::get();

        $this->assertNull($bootstrap->boot());

        $this->assertSame($first, Observability::get());
        $this->assertSame($tracer, Observability::get()->getTracer());
        $tracer->end();
    }

    /** @return array<string, int> the callbacks registered at PHP_INT_MIN, by hook */
    private function countCallbacks(): array
    {
        $counts = [];
        foreach (self::DETAIL_HOOKS as $hook) {
            $counts[$hook] = \count($this->callbacks($hook, \PHP_INT_MIN));
        }

        return $counts;
    }

    #[Test]
    public function aSecondBuilderAfterASuccessfulBootIsRefusedAndLoggedOnce(): void
    {
        $first = Bootstrap::fromEnvironment($this->env([]))->withLogger(new TestLogger());
        $tracer = $first->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);
        $observability = Observability::get();
        $callbacks = $this->countCallbacks();
        $logger = new TestLogger();
        // Through the header seam: the refused builder would send its own traceparent field.
        $second = $this->bootstrap(['OTEL_EXPERIMENTAL_RESPONSE_PROPAGATORS' => 'servertiming'])->withLogger($logger);
        $collector = $this->recordingCollector();

        $this->assertNull($second->boot(), 'a second pipeline would double the export and the Server-Timing fields');

        $this->assertSame([], $this->headers, 'no second Server-Timing field');
        $this->assertSame(0, $this->headersSentCalls);

        $this->assertCount(1, $logger->records);
        $this->assertTrue($logger->hasErrorThatContains('Bootstrap::boot() has already run on another builder'));
        $this->assertInstanceOf(LogicException::class, $logger->records[0]['context']['exception'] ?? null);
        $this->assertSame($observability, Observability::get(), 'the wired object of the first boot is kept');
        $this->assertSame($callbacks, $this->countCallbacks(), 'no second set of hooks');
        $second->getCollectors()->add($collector);
        $this->assertSame([], $collector->registeredWith, 'the refused builder\'s registry is never attached');
        $this->assertNotSame($first->getCollectors(), $second->getCollectors());
        $tracer->end();
    }

    #[Test]
    public function aRefusedSecondBuilderIsRefusedAgainAndRethrowsUnderRethrow(): void
    {
        $tracer = Bootstrap::fromEnvironment($this->env([]))->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);
        $observability = Observability::get();
        $logger = new TestLogger();
        $second = Bootstrap::fromEnvironment($this->env([]))->withLogger($logger);

        $this->assertNull($second->boot());
        $this->assertNull($second->boot(), 'not taken for a first boot of its own');
        $errors = $logger->recordsByLevel[LogLevel::ERROR] ?? [];
        $this->assertCount(2, $errors);
        foreach ($errors as $error) {
            // Refused by the accessor both times: the builder's own flag was never set.
            $this->assertIsString($error['message']);
            $this->assertStringContainsString('Bootstrap::boot() has already run on another builder', $error['message']);
        }

        $thrown = null;
        try {
            Bootstrap::fromEnvironment($this->env([]))->withLogger(new TestLogger())->withRethrow()->boot();
        } catch (LogicException $exception) {
            $thrown = $exception;
        }
        $this->assertInstanceOf(LogicException::class, $thrown);
        $this->assertSame($observability, Observability::get());
        $tracer->end();
    }

    #[Test]
    public function aDisabledBuilderAfterASuccessfulBootIsRefusedLikeAnyOther(): void
    {
        // The refusal comes before the configuration is read: OTEL_SDK_DISABLED does not spare the error.
        $tracer = Bootstrap::fromEnvironment($this->env([]))->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);
        $observability = Observability::get();
        $logger = new TestLogger();

        $this->assertNull(Bootstrap::fromEnvironment($this->env(['OTEL_SDK_DISABLED' => 'true']))->withLogger($logger)->boot());

        $this->assertCount(1, $logger->records);
        $this->assertTrue($logger->hasErrorThatContains('Bootstrap::boot() has already run on another builder'));
        $this->assertSame($observability, Observability::get());
        $tracer->end();
    }

    #[Test]
    public function aBuilderAfterADisabledBootBootsAndSetsTheObservability(): void
    {
        $first = Bootstrap::fromEnvironment($this->env(['OTEL_SDK_DISABLED' => 'true']));
        $this->assertNull($first->boot());
        $second = Bootstrap::fromEnvironment($this->env([]));

        $tracer = $second->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertSame($tracer, Observability::get()->getTracer());
        $this->assertSame($second->getCollectors(), Observability::get()->getCollectors());
        $tracer->end();
    }

    #[Test]
    public function aBuilderAfterAFailedBootBootsAndSetsTheObservability(): void
    {
        $first = Bootstrap::fromEnvironment($this->env([]))->withSpansLimit(-1)->withLogger(new TestLogger());
        $this->assertNull($first->boot());
        $this->assertNull(Observability::get()->getTracer());
        $logger = new TestLogger();

        $tracer = Bootstrap::fromEnvironment($this->env([]))->withLogger($logger)->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertSame($tracer, Observability::get()->getTracer());
        $this->assertSame([], $logger->records);
        $tracer->end();
    }

    #[Test]
    public function aDisabledBuilderAfterADisabledBootSetsItsOwnInertObservability(): void
    {
        $this->assertNull(Bootstrap::fromEnvironment($this->env(['OTEL_SDK_DISABLED' => 'true']))->boot());
        $second = Bootstrap::fromEnvironment($this->env(['OTEL_SDK_DISABLED' => 'true']));

        $this->assertNull($second->boot());

        $this->assertNull(Observability::get()->getTracer());
        $this->assertSame($second->getCollectors(), Observability::get()->getCollectors());
    }

    #[Test]
    public function aLateCollectorThatThrowsIsLoggedNotThrown(): void
    {
        $logger = new TestLogger();
        $bootstrap = Bootstrap::fromEnvironment($this->env([]))->withLogger($logger);
        $tracer = $bootstrap->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);
        $collector = $this->recordingCollector();

        $bootstrap->getCollectors()->add(new class implements CollectorInterface {
            public function register(Tracer $tracer): void
            {
                throw new \RuntimeException('collector failure');
            }
        });
        Observability::get()->getCollectors()->add($collector);

        $this->assertTrue($logger->hasErrorThatContains('collector failure'));
        $this->assertSame([$tracer], $collector->registeredWith, 'the next one still registers');
        $tracer->end();
    }

    #[Test]
    public function theCallsOpenOnTheStartOfShutdownAreRecordedBeforeThePhaseClosesOnIt(): void
    {
        // Under the Mantle bootstrap the process boot has its own shutdown:start mark: this boot's comes last.
        $shutdown = \count($this->callbacks('shutdown', \PHP_INT_MIN));
        $tracer = Bootstrap::fromEnvironment($this->env([]))->withRethrow()->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);
        $processor = new RecordingProcessor();
        $tracer->addSpanProcessor($processor);
        // timer_start() after the boot: the phase chain exists.
        $GLOBALS['timestart'] = \microtime(true);
        $mark = $this->registered('shutdown', \PHP_INT_MIN, $shutdown);

        // A callback that fires the shutdown action by hand, then returns: cut at the action.
        Observability::get()->trace('cut', static function () use ($mark): void {
            $mark();
        });

        $tracer->end();
        $cut = $processor->get('cut');
        $phase = $processor->get('wp.bootstrap');
        $this->assertInstanceOf(SpanData::class, $cut);
        $this->assertInstanceOf(SpanData::class, $phase);
        $this->assertTrue($cut->parentSpanId?->equals($phase->spanId) ?? false, 'recorded ahead of the phase, which adopts it');
        $this->assertSame($phase->endEpochNanos, $cut->endEpochNanos, 'ended at the mark');
        $this->assertCount(1, \array_filter($processor->spans, static fn (SpanData $span): bool => $span->name === 'cut'), 'once');
    }

    #[Test]
    public function anEndpointWithoutAnHttpClientLogsOneWarningAndStillBoots(): void
    {
        $logger = new TestLogger();
        $tracer = Bootstrap::fromEnvironment($this->env(['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT]))
            ->withLogger($logger)
            ->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertSame(1, $this->warningCount($logger));
        $this->assertTrue($logger->hasWarningThatContains('withHttpClient'));
        $this->assertSame([], $tracer->getSpanProcessors());
        $tracer->end();
    }

    #[Test]
    public function aClientWithoutPsr17FactoriesFailsTheBoot(): void
    {
        $logger = new TestLogger();
        $tracer = Bootstrap::fromEnvironment($this->env(['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT]))
            ->withLogger($logger)
            ->withHttpClient(new Client(new Psr17Factory())) // the mock client implements neither factory
            ->boot();

        $this->assertNull($tracer);
        $this->assertTrue($logger->hasErrorThatContains('withHttpClient()'));
    }

    /**
     * The order around the client's factories, which ExporterOptions leaves to the boot: the half-configured lines
     * first, then the failure, and the zlib line never, since the export never gets that far. With no endpoint the same
     * client needs no factory and the boot goes on.
     */
    #[Test]
    public function aClientWithoutFactoriesFailsTheBootAfterTheHalfConfiguredLinesAndBeforeTheZlibLine(): void
    {
        $logger = new TestLogger();
        $asked = [];
        $variables = ['OTEL_METRICS_EXPORTER' => 'otlp', 'OTEL_EXPORTER_OTLP_COMPRESSION' => 'gzip'];

        $tracer = $this->bootstrap($variables + ['OTEL_EXPORTER_OTLP_TRACES_ENDPOINT' => self::ENDPOINT . '/v1/traces'], functionExists: $this->askedFor('gzencode', $asked))
            ->withLogger($logger)
            ->withHttpClient(new Client(new Psr17Factory()))
            ->boot();

        $this->assertNull($tracer);
        $messages = $this->messages($logger);
        $this->assertCount(2, $messages);
        $this->assertSame([LogLevel::WARNING, self::METRICS_WITHOUT_ENDPOINT], $messages[0]);
        $this->assertSame(LogLevel::ERROR, $messages[1][0]);
        $this->assertStringContainsString('withHttpClient() needs PSR-17 request and stream factories', (string) $messages[1][1]);
        $this->assertSame(['gzencode'], $asked, 'zlib was looked for, and its line still not said');

        Observability::set(null);
        $logger = new TestLogger();
        $tracer = $this->bootstrap($variables, functionExists: $this->askedFor('gzencode', $asked))->withLogger($logger)->withHttpClient(new Client(new Psr17Factory()))->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertSame([[LogLevel::WARNING, self::CLIENT_WITHOUT_ENDPOINT]], $this->messages($logger));
        $this->assertSame(['gzencode'], $asked, 'nothing exports: zlib is not looked for');
        $tracer->end();
    }

    #[Test]
    public function aMissingStreamFactoryFailsTheBoot(): void
    {
        $logger = new TestLogger();
        $factory = new Psr17Factory();
        $tracer = Bootstrap::fromEnvironment($this->env(['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT]))
            ->withLogger($logger)
            ->withHttpClient(new Client($factory), $factory) // a request factory, no stream factory
            ->boot();

        $this->assertNull($tracer);
        $this->assertTrue($logger->hasErrorThatContains('withHttpClient()'));
    }

    #[Test]
    public function aClientWithItsFactoriesRegistersTheExporter(): void
    {
        $factory = new Psr17Factory();
        $tracer = Bootstrap::fromEnvironment($this->env(['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT]))
            ->withHttpClient(new Client($factory), $factory, $factory)
            ->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertCount(1, $tracer->getSpanProcessors());
        $this->assertInstanceOf(SpanExporter::class, $tracer->getSpanProcessors()[0]);
        $tracer->end();
    }

    #[Test]
    public function aClientThatIsItsOwnFactoryRegistersTheExporterWithoutAWarning(): void
    {
        $logger = new TestLogger();
        $tracer = Bootstrap::fromEnvironment($this->env(['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT]))
            ->withLogger($logger)
            ->withHttpClient($this->clientWithFactories())
            ->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertSame([], $logger->records);
        $this->assertCount(1, $tracer->getSpanProcessors());
        $this->assertInstanceOf(SpanExporter::class, $tracer->getSpanProcessors()[0]);
        $tracer->end();
    }

    #[Test]
    public function theCollectorsAreAttachedAtBoot(): void
    {
        $wp = \count($this->callbacks('wp', \PHP_INT_MAX));
        $wpStart = \count($this->callbacks('wp', \PHP_INT_MIN));
        $doParseRequest = \count($this->callbacks('do_parse_request', \PHP_INT_MIN));
        $serve = \count($this->callbacks('rest_pre_serve_request', \PHP_INT_MIN));
        $dispatch = \count($this->callbacks('rest_pre_dispatch', \PHP_INT_MIN));
        $screen = \count($this->callbacks('current_screen', 10));
        $adminInit = \count($this->callbacks('admin_init', \PHP_INT_MIN));
        $adminInitEnd = \count($this->callbacks('admin_init', \PHP_INT_MAX));
        $wpLoaded = \count($this->callbacks('wp_loaded', \PHP_INT_MIN));
        $loginInit = \count($this->callbacks('login_init', 10));

        $tracer = Bootstrap::fromEnvironment($this->env([]))->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertCount($doParseRequest + 1, $this->callbacks('do_parse_request', \PHP_INT_MIN), 'the neutral stretch named wp.main');
        $this->assertCount($wp + 2, $this->callbacks('wp', \PHP_INT_MAX), 'the Rest un-guess, then the template naming');
        $this->assertCount($wpStart + 1, $this->callbacks('wp', \PHP_INT_MIN), 'the wp:end mark, armed when wp starts');
        $this->assertCount($serve + 1, $this->callbacks('rest_pre_serve_request', \PHP_INT_MIN), 'the REST context and route capture, no Server-Timing emitter unless asked');
        $this->assertCount($dispatch + 2, $this->callbacks('rest_pre_dispatch', \PHP_INT_MIN), 'the dispatch spans, then the arming of the short-circuit end');
        $this->assertCount($screen + 1, $this->callbacks('current_screen', 10), 'the Admin correction');
        $this->assertCount($adminInit, $this->callbacks('admin_init', \PHP_INT_MIN), 'no WP_ADMIN in this process: no admin boundary, and no Server-Timing emitter unless asked');
        $this->assertCount($adminInitEnd, $this->callbacks('admin_init', \PHP_INT_MAX), 'nothing at PHP_INT_MAX before admin_init starts');
        $this->assertCount($wpLoaded + 3, $this->callbacks('wp_loaded', \PHP_INT_MIN), 'the end of wp.loaded armed, then the cron snapshot, then the error handlers\' check');
        $this->assertCount($loginInit + 1, $this->callbacks('login_init', 10), 'the Login correction');
        $this->assertSame([], $this->callbacks('template_redirect', \PHP_INT_MAX), 'no Server-Timing emitter unless asked');
        $tracer->end();
    }

    #[Test]
    public function theRestUnGuessRunsBeforeTheTemplateNamingOnWp(): void
    {
        $before = \count($this->callbacks('wp', \PHP_INT_MAX));

        $tracer = Bootstrap::fromEnvironment($this->env([]))->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $root = $tracer->getRootSpan();
        $root->setAttribute(RequestContext::ATTRIBUTE, RequestContext::Rest->value);
        $callbacks = $this->callbacks('wp', \PHP_INT_MAX);
        $this->assertCount($before + 2, $callbacks, 'the Rest un-guess, then the template naming');
        $unGuess = $callbacks[\count($callbacks) - 2];
        $this->assertIsCallable($unGuess);
        $unGuess();
        // Same hook, same priority: registration order decides, and the template naming must see front.
        $this->assertSame('front', $root->getAttributes()->get(RequestContext::ATTRIBUTE), 'the second-to-last callback is the Rest un-guess');
        $tracer->end();
    }

    /**
     * The phases and the plugin loads both listen on mu_plugin_loaded at PHP_INT_MIN. A candidate fixed the end of
     * wp.bootstrap; the phases' callback records it on the first firing, and the first load starts there. A minimum no
     * load reaches makes the measured load show as one refused plugin span, without plugin_basename(): a load without
     * a start is never measured, so it would leave no count.
     */
    #[Test]
    public function theEndOfTheBootstrapIsFixedBeforeTheFirstMustUsePluginLoadIsMeasured(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $actions = $GLOBALS['wp_actions'] ?? null;
        $GLOBALS['wp_filter'] = [];
        require_once __DIR__ . '/../fixtures/hooks.php';
        [$doAction, $applyFilters] = \function_exists('do_action') ? ['do_action', 'apply_filters'] : ['wpobs_do_action', 'wpobs_apply_filters'];
        $tracer = $this->bootstrap([], constants: [])->withSpanMinDuration(1_000_000.0, 'plugin')->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);

        try {
            // WP_CONTENT_URL is undefined: the option read is a candidate for the end of wp.bootstrap.
            $applyFilters('pre_option_siteurl', false);
            $doAction('mu_plugin_loaded', '/srv/wp-content/mu-plugins/first.php');
            $doAction('shutdown');
        } finally {
            $GLOBALS['wp_actions'] = $actions;
        }

        $this->assertSame(1, $tracer->getRootSpan()->getAttributes()->get('wp.plugin.dropped_spans_count'), 'the first must-use plugin load has a start: the phases fixed the end of wp.bootstrap before it was measured');
        $this->assertIsFloat($tracer->getRootSpan()->getAttributes()->get('wp.plugin.dropped_spans_duration_ms'), 'and its time is on the root');
        $tracer->end();
    }

    /**
     * Marks of the phases each collector declares, none shared with another collector's phase, so that a
     * phase list left out of the PhaseCollector, or cut short, shows here (wp.query and wp.admin.init are
     * checked in theCollectorsAreAttachedAtBoot). An end mark is armed at PHP_INT_MIN: its PHP_INT_MAX callback
     * is added when the hook starts.
     *
     * @return iterable<string, array{string, int, int}>
     */
    public static function phaseMarks(): iterable
    {
        // On the five hooks of ErrorCollector::HOOKS, one more: the error handlers' check, armed last.
        yield 'wp.bootstrap ends at the latest when muplugins_loaded starts, its end is recorded' => ['muplugins_loaded', \PHP_INT_MIN, 3];
        yield 'wp.plugins_loaded starts, and wp.plugins ends' => ['plugins_loaded', \PHP_INT_MIN, 3];
        yield 'wp.theme starts where wp.plugins ended' => ['setup_theme', \PHP_INT_MIN, 0];
        yield 'wp.theme ends' => ['after_setup_theme', \PHP_INT_MIN, 2];
        yield 'wp.init ends' => ['init', \PHP_INT_MIN, 2];
        yield 'wp.init ends only once init starts' => ['init', \PHP_INT_MAX, 0];
        yield 'wp.loaded ends only once wp_loaded starts' => ['wp_loaded', \PHP_INT_MAX, 0];
        yield 'wp.template is named, then wp.template_redirect starts; its end is armed' => ['template_redirect', \PHP_INT_MIN, 2];
        yield 'wp.query starts at the end of parse_request, armed' => ['parse_request', \PHP_INT_MIN, 1];
        yield 'wp.query ends when pre_handle_404 starts' => ['pre_handle_404', \PHP_INT_MIN, 1];
        yield 'wp.template_include ends at the end of template_include, armed' => ['template_include', \PHP_INT_MIN, 1];
        yield 'wp.main ends at the end of wp, armed when wp starts' => ['wp', \PHP_INT_MIN, 1];
        yield 'the REST takeover on rest_api_init, then the end of wp.rest.init armed' => ['rest_api_init', \PHP_INT_MIN, 2];
        yield 'the REST takeover on rest_jsonp_enabled' => ['rest_jsonp_enabled', \PHP_INT_MIN, 1];
        yield 'wp.rest no longer starts on rest_authentication_errors' => ['rest_authentication_errors', \PHP_INT_MIN, 0];
        yield 'wp.admin.menu no longer starts on _admin_menu' => ['_admin_menu', \PHP_INT_MIN, 0];
        yield 'no admin boundary without WP_ADMIN' => ['admin_menu', \PHP_INT_MIN, 0];
    }

    #[Test]
    #[DataProvider('phaseMarks')]
    public function thePhasesOfEveryCollectorAreDeclaredAtBoot(string $hook, int $priority, int $added): void
    {
        $before = \count($this->callbacks($hook, $priority));

        $tracer = Bootstrap::fromEnvironment($this->env([]))->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertCount($before + $added, $this->callbacks($hook, $priority));
        $tracer->end();
    }

    /** @return iterable<string, array{array<string, mixed>, string, list<string>, list<string>}> the constants, the request's path, the hooks fired after the trunk, the phases expected between the trunk and wp.shutdown */
    public static function seamedPhases(): iterable
    {
        yield 'WP_ADMIN: the admin boundaries' => [['WP_ADMIN' => true], '/wp-admin/index.php', ['admin_menu', 'admin_init'], ['wp.admin.menu', 'wp.admin.init', 'wp.admin.screen']];
        // A boundary guarded by a constant, read by PhaseCollector when the hook fires.
        yield 'REST_REQUEST: the REST takeover' => [['REST_REQUEST' => true], '/wp-json/wp/v2/posts', ['rest_api_init'], ['wp.main', 'wp.rest.init', 'wp.rest']];
    }

    /**
     * The phases read the constants through the boot's readers: the hooks of a request fired over the boot's own
     * callbacks alone, through WordPress when it is loaded, else over wp-hook-kit's arrays.
     *
     * @param array<string, mixed> $constants
     * @param list<string> $hooks
     * @param list<string> $expected
     */
    #[Test]
    #[DataProvider('seamedPhases')]
    public function thePhasesReadTheConstantsThroughTheBootsReaders(array $constants, string $path, array $hooks, array $expected): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = $path;
        $actions = $GLOBALS['wp_actions'] ?? null;
        // Only the boot's callbacks: under Mantle, WordPress's own would run on init; tearDown() puts them back.
        $GLOBALS['wp_filter'] = [];
        require_once __DIR__ . '/../fixtures/hooks.php';
        $doAction = \function_exists('do_action') ? 'do_action' : 'wpobs_do_action';
        $tracer = $this->bootstrap([], constants: $constants)->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);
        $processor = new RecordingProcessor();
        $tracer->addSpanProcessor($processor);
        // wp-settings.php runs timer_start() after the boot; tearDown() unsets it.
        $GLOBALS['timestart'] = \microtime(true);

        try {
            foreach (['muplugins_loaded', 'plugins_loaded', 'setup_theme', 'after_setup_theme', 'init', 'wp_loaded', ...$hooks, 'shutdown'] as $hook) {
                $doAction($hook);
            }
            $tracer->end();
        } finally {
            $GLOBALS['wp_actions'] = $actions;
        }

        $names = \array_map(static fn (SpanData $span): string => $span->name, $processor->spans);
        $this->assertSame(['wp.bootstrap', 'wp.plugins_loaded', 'wp.plugins', 'wp.theme', 'wp.init', 'wp.loaded', ...$expected, 'wp.shutdown', 'GET'], $names);
    }

    /** @return iterable<string, array{array<string, mixed>, bool}> the constants, whether pre_option_siteurl ends wp.bootstrap */
    public static function contentUrls(): iterable
    {
        yield 'WP_CONTENT_URL undefined: the candidate counts' => [[], true];
        yield 'WP_CONTENT_URL defined: it does not' => [['WP_CONTENT_URL' => 'https://shop.test/wp-content'], false];
    }

    /**
     * The bootstrap boundary's pre_option_siteurl candidate reads WP_CONTENT_URL through the boot's readers: while it is
     * undefined, wp.bootstrap ends when the option is read; once defined, at muplugins_loaded.
     *
     * @param array<string, mixed> $constants
     */
    #[Test]
    #[DataProvider('contentUrls')]
    public function theBootstrapBoundaryReadsWpContentUrlThroughTheBootsReaders(array $constants, bool $isCandidate): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $actions = $GLOBALS['wp_actions'] ?? null;
        $GLOBALS['wp_filter'] = [];
        require_once __DIR__ . '/../fixtures/hooks.php';
        [$doAction, $applyFilters] = \function_exists('do_action') ? ['do_action', 'apply_filters'] : ['wpobs_do_action', 'wpobs_apply_filters'];
        $tracer = $this->bootstrap([], constants: $constants)->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);
        $processor = new RecordingProcessor();
        $tracer->addSpanProcessor($processor);

        try {
            $applyFilters('pre_option_siteurl', false);
            $between = Observability::get()->getClock()->now();
            $GLOBALS['timestart'] = \microtime(true);
            $doAction('muplugins_loaded');
            $tracer->end();
        } finally {
            $GLOBALS['wp_actions'] = $actions;
        }

        $bootstrap = $processor->get('wp.bootstrap');
        $this->assertInstanceOf(SpanData::class, $bootstrap);
        $this->assertSame($isCandidate, $bootstrap->endEpochNanos < $between);
    }

    /**
     * The cron collector reads DOING_CRON through the boot's readers: a due event fired after wp_loaded gets its span.
     * WordPress's cron functions are needed: under the Mantle bootstrap only.
     */
    #[Test]
    public function theCronCollectorReadsDoingCronThroughTheBootsReaders(): void
    {
        // Tests/Support/stubs/cron.php declares a few cron functions without WordPress: do_action() says it is loaded.
        if (!\function_exists('do_action') || !\function_exists('wp_get_ready_cron_jobs')) {
            $this->markTestSkipped('WordPress\'s cron functions are not loaded.');
        }
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $actions = $GLOBALS['wp_actions'] ?? null;
        \wp_schedule_single_event(\time() - 60, 'wpobs_seamed_event');
        $GLOBALS['wp_filter'] = [];
        $tracer = $this->bootstrap([], constants: ['DOING_CRON' => true])->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);
        $processor = new RecordingProcessor();
        $tracer->addSpanProcessor($processor);

        try {
            \do_action('wp_loaded');
            \do_action('wpobs_seamed_event');
            $tracer->end();
        } finally {
            $GLOBALS['wp_actions'] = $actions;
            \wp_clear_scheduled_hook('wpobs_seamed_event');
        }

        $this->assertInstanceOf(SpanData::class, $processor->get('cron.wpobs_seamed_event'));
    }

    /**
     * The attribution reads the directories' constants through the boot's readers: a trace() call from this file is a
     * plugin's when WP_PLUGIN_DIR names the tests' directory.
     */
    #[Test]
    public function theAttributionReadsTheDirectoriesThroughTheBootsReaders(): void
    {
        $tracer = $this->bootstrap([], constants: ['WP_PLUGIN_DIR' => \dirname(__DIR__)])->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);
        $processor = new RecordingProcessor();
        $tracer->addSpanProcessor($processor);

        // Called from a closure: the caller read is the frame that calls it, in this file.
        (static fn (): mixed => Observability::get()->trace('attributed', static fn (): null => null))();
        $tracer->end();

        $span = $processor->get('attributed');
        $this->assertInstanceOf(SpanData::class, $span);
        $this->assertSame(['plugin', 'Unit'], [$span->attributes->get('wp.component.type'), $span->attributes->get('wp.component.name')]);
    }

    #[Test]
    public function theCoreCollectorOpensTheShutdownSpanAtBoot(): void
    {
        // Under the Mantle bootstrap the process boot has its own shutdown:start mark: this boot's comes last.
        $shutdown = \count($this->callbacks('shutdown', \PHP_INT_MIN));

        $tracer = Bootstrap::fromEnvironment($this->env([]))->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        // A dispatch still open at shutdown: the REST collector, registered before the core one, closes it first.
        // The second-to-last: the last one arms the short-circuit end.
        $dispatches = $this->callbacks('rest_pre_dispatch', \PHP_INT_MIN);
        $dispatch = $dispatches[\count($dispatches) - 2] ?? null;
        $this->assertIsCallable($dispatch);
        $dispatch(null, null, new \WP_REST_Request('GET', '/wp/v2/posts'));
        $this->assertSame('wp.rest.dispatch', $tracer->getCurrentSpan()->getName());
        $marks = $this->callbacks('shutdown', \PHP_INT_MIN);
        $this->assertCount($shutdown + 2, $marks, "the shutdown:start mark, end of wp.template, then the root counters' arming");
        // The first callback this boot added: the PhaseCollector registers before the OverviewCollector.
        $mark = $marks[$shutdown] ?? null;
        $this->assertIsCallable($mark);
        $mark();
        $span = $tracer->getCurrentSpan();
        $this->assertSame('wp.shutdown', $span->getName());
        $this->assertTrue($span->getParentSpanId()?->equals($tracer->getRootSpan()->getSpanId()) ?? false);
        $tracer->end();
    }

    #[Test]
    public function theBootPlacesTheBootstrapMarkerAndItsCandidateCallbacksOnEveryRequest(): void
    {
        $filters = $GLOBALS['wp_filter'] ?? null;
        if (\is_array($filters)) {
            // Under Mantle the hook holds core's own callback, and a real hook is never replaced; tearDown() restores it.
            unset($GLOBALS['wp_filter']['upgrader_process_complete']);
        }
        $before = [];
        foreach (['wp_doing_ajax', 'ms_loaded', 'pre_option_siteurl'] as $hook) {
            $before[$hook] = \count($this->callbacks($hook, \PHP_INT_MIN));
        }

        $tracer = Bootstrap::fromEnvironment($this->env(['OTEL_TRACES_SAMPLER' => 'always_off']))->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $filters = $GLOBALS['wp_filter'] ?? null;
        $this->assertIsArray($filters);
        $this->assertInstanceOf(PreinitializedHook::class, $filters['upgrader_process_complete'] ?? null);
        foreach ($before as $hook => $count) {
            $this->assertCount($count + 1, $this->callbacks($hook, \PHP_INT_MIN), $hook);
        }
        $tracer->end();
    }

    #[Test]
    public function aLateBootPlacesNoMarkerAndRegistersNoCandidateNorDropinCallback(): void
    {
        if (\is_array($GLOBALS['wp_filter'] ?? null)) {
            unset($GLOBALS['wp_filter']['upgrader_process_complete']);
        }
        $GLOBALS['timestart'] = 9.5; // booted from a plugin: timer_start() ran
        $before = [];
        foreach (['wp_doing_ajax', 'pre_option_siteurl', 'enable_loading_advanced_cache_dropin'] as $hook) {
            $before[$hook] = \count($this->callbacks($hook, \PHP_INT_MIN));
        }

        $tracer = Bootstrap::fromEnvironment($this->env([]))->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $filters = $GLOBALS['wp_filter'] ?? [];
        $this->assertIsArray($filters);
        $this->assertArrayNotHasKey('upgrader_process_complete', $filters);
        foreach ($before as $hook => $count) {
            $this->assertCount($count, $this->callbacks($hook, \PHP_INT_MIN), $hook);
        }
        $tracer->end();
    }

    #[Test]
    public function anUnexportedTraceRegistersOnlyTheRootCounters(): void
    {
        $added = $this->bootAndCount(Bootstrap::fromEnvironment($this->env(['OTEL_TRACES_SAMPLER' => 'always_off']))->withSqlQueriesSampleRate(1.0));

        $this->assertSame([
            'log_query_custom_data' => 0,
            'enable_loading_advanced_cache_dropin' => 0,
            'enable_loading_object_cache_dropin' => 1, // the bootstrap marker placed again, on every request
            'pre_http_request' => 0,
            'plugin_loaded' => 0,
            'mu_plugin_loaded' => 2, // wp.bootstrap's end at the candidate's time and the arming of its fallback, on every request
            'shutdown' => 2, // the shutdown:start mark and the root counters' arming
            'wp_head' => 0,
            'the_content' => 0,
            'interactivity_process_directives' => 0,
            'render_block' => 0,
            'wp_observability/start' => 0,
            'wp_observability/stop' => 0,
            'wp_observability/log' => 1, // the action of the PSR-3 logger, on every boot
            // The error handlers' check is armed on every request, after the phases' callbacks.
            'muplugins_loaded' => 3,
            'plugins_loaded' => 3,
            'after_setup_theme' => 2,
            'init' => 2,
            'wp_loaded' => 3,
        ], $added);
    }

    #[Test]
    public function anExportedTraceAddsTheHttpPluginLoadThemeAndBlockCollectorsButNoSqlByDefault(): void
    {
        $added = $this->bootAndCount(Bootstrap::fromEnvironment($this->env([])));

        $this->assertSame([
            'log_query_custom_data' => 0,
            'enable_loading_advanced_cache_dropin' => 1, // the arming of the drop-in start, last
            'enable_loading_object_cache_dropin' => 2, // the bootstrap marker placed again, then the drop-in start's arming
            'pre_http_request' => 1, // the arming of the last callback
            'plugin_loaded' => 2, // the record and the arming of the boundary
            'mu_plugin_loaded' => 4, // wp.bootstrap's end and the arming of its fallback, then the record and the arming of the boundary
            'shutdown' => 2, // the shutdown:start mark and the root counters' arming
            'wp_head' => 2, // the start and the arming of the end
            'the_content' => 2,
            'interactivity_process_directives' => 1, // a block's start
            'render_block' => 1, // the arming of its end
            'wp_observability/start' => 1, // the arming of a timer's start, last
            'wp_observability/stop' => 1, // a timer's stop
            'wp_observability/log' => 1,
            'muplugins_loaded' => 3,
            'plugins_loaded' => 3,
            'after_setup_theme' => 2,
            'init' => 2,
            'wp_loaded' => 3,
        ], $added);
    }

    #[Test]
    public function aSqlRateOfOneAddsTheSqlCollector(): void
    {
        $added = $this->bootAndCount($this->bootstrap([])->withSqlQueriesSampleRate(1.0));

        // At the boot, where wp-config.php defines it, unless it is defined already (never by this suite itself).
        $this->assertSame(\defined('SAVEQUERIES') ? [] : [['SAVEQUERIES', true]], $this->defines);
        $this->assertSame([
            'log_query_custom_data' => 1,
            'enable_loading_advanced_cache_dropin' => 1,
            'enable_loading_object_cache_dropin' => 2, // the bootstrap marker, the drop-in start's arming: SAVEQUERIES waits for no hook
            'pre_http_request' => 1,
            'plugin_loaded' => 2,
            'mu_plugin_loaded' => 4,
            'shutdown' => 2,
            'wp_head' => 2,
            'the_content' => 2,
            'interactivity_process_directives' => 1,
            'render_block' => 1,
            'wp_observability/start' => 1,
            'wp_observability/stop' => 1,
            'wp_observability/log' => 1,
            'muplugins_loaded' => 3,
            'plugins_loaded' => 3,
            'after_setup_theme' => 2,
            'init' => 2,
            'wp_loaded' => 3,
        ], $added);
    }

    #[Test]
    public function anIncomingSampledFlagForcesTheExportButNotTheSqlDetailAtRateZero(): void
    {
        // With the default rate 0. A rate strictly between 0 and 1 would need an injectable draw to be tested
        // deterministically; the property holds by construction: the draw reads nothing from the request.
        $_SERVER['HTTP_TRACEPARENT'] = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';

        $added = $this->bootAndCount(Bootstrap::fromEnvironment($this->env(['OTEL_TRACES_SAMPLER' => 'parentbased_always_off'])));

        $this->assertSame([
            'log_query_custom_data' => 0, // the SQL draw is local
            'enable_loading_advanced_cache_dropin' => 1,
            'enable_loading_object_cache_dropin' => 2,
            'pre_http_request' => 1, // exported: the parent said so
            'plugin_loaded' => 2,
            'mu_plugin_loaded' => 4,
            'shutdown' => 2,
            'wp_head' => 2,
            'the_content' => 2,
            'interactivity_process_directives' => 1,
            'render_block' => 1,
            'wp_observability/start' => 1,
            'wp_observability/stop' => 1,
            'wp_observability/log' => 1,
            'muplugins_loaded' => 3,
            'plugins_loaded' => 3,
            'after_setup_theme' => 2,
            'init' => 2,
            'wp_loaded' => 3,
        ], $added);
    }

    #[Test]
    public function aTimerOfTheHookChannelIsRecordedOnTheTraceTheBootReturns(): void
    {
        // Under Mantle the package booted by tests/bootstrap.php listens too: its callbacks come first.
        $start = \count($this->callbacks('wp_observability/start', \PHP_INT_MIN));
        $stop = \count($this->callbacks('wp_observability/stop', \PHP_INT_MIN));

        $tracer = Bootstrap::fromEnvironment($this->env([]))->withRethrow()->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $processor = new RecordingProcessor();
        $tracer->addSpanProcessor($processor);
        // The arming of the start, which adds the start at PHP_INT_MAX, the start, then the stop.
        $this->registered('wp_observability/start', \PHP_INT_MIN, $start)();
        $this->registered('wp_observability/start', \PHP_INT_MAX)('checkout', ['order.id' => 7]);
        $this->registered('wp_observability/stop', \PHP_INT_MIN, $stop)('checkout', ['step' => 'paid']);
        $tracer->end();

        $span = $processor->get('checkout');
        $this->assertInstanceOf(SpanData::class, $span, 'the stopwatch records through the registry\'s CustomCollector');
        $this->assertSame(7, $span->attributes->get('order.id'));
        $this->assertSame('paid', $span->attributes->get('step'));
    }

    #[Test]
    public function theLogActionIsACallOfTheBootsPsrLoggerWithItsMinimumLevel(): void
    {
        // Under Mantle the package booted by tests/bootstrap.php listens too: its callback comes first.
        $index = \count($this->callbacks('wp_observability/log', \PHP_INT_MIN));

        $tracer = Bootstrap::fromEnvironment($this->env(['OTEL_TRACES_SAMPLER' => 'always_off']))->withRethrow()->withLogLevel('warning')->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $processor = new RecordingLogRecordProcessor();
        Observability::get()->addLogRecordProcessor($processor);
        $log = $this->registered('wp_observability/log', \PHP_INT_MIN, $index);
        $log('info', 'below the minimum');
        $log('ERROR', 'Payment refused', ['order.id' => 7]);
        $tracer->end();

        $this->assertCount(1, $processor->records);
        $record = $processor->records[0];
        $this->assertSame(['error', 'Payment refused', ['order.id' => 7]], [$record->severityText, $record->body, $record->attributes->toArray()]);
        $this->assertEquals($tracer->getTraceId(), $record->traceId, 'the trace the boot returned, unsampled');
    }

    /**
     * @param array<string, string> $variables
     * @param ?callable(Bootstrap): void $configure
     */
    #[Test]
    #[DataProvider('inertBoots')]
    public function aBootThatRecordsNothingListensToNoLogAction(array $variables, ?callable $configure): void
    {
        $before = \count($this->callbacks('wp_observability/log', \PHP_INT_MIN));
        $bootstrap = Bootstrap::fromEnvironment($this->env($variables))->withLogger(new TestLogger());
        if ($configure !== null) {
            $configure($bootstrap);
        }

        $this->assertNull($bootstrap->boot());

        $this->assertCount($before, $this->callbacks('wp_observability/log', \PHP_INT_MIN));
    }

    /** The table of rates is OptionsTest's; here, the boot that fails on one. */
    #[Test]
    public function anInvalidSqlRateFailsTheBootInsideTheRescue(): void
    {
        $logger = new TestLogger();

        $tracer = Bootstrap::fromEnvironment($this->env([]))->withLogger($logger)->withSqlQueriesSampleRate(1.5)->boot();

        $this->assertNull($tracer);
        $this->assertTrue($logger->hasErrorThatContains('withSqlQueriesSampleRate() takes a rate between 0 and 1, 1.5 given.'));
        $this->assertNull(Observability::get()->getTracer(), 'the inert accessor');
    }

    #[Test]
    public function aNegativeSpansLimitFailsTheBootInsideTheRescue(): void
    {
        $logger = new TestLogger();

        $tracer = Bootstrap::fromEnvironment($this->env([]))->withLogger($logger)->withSpansLimit(-1)->boot();

        $this->assertNull($tracer);
        $this->assertTrue($logger->hasErrorThatContains('spans limit'));
    }

    /** A site with a line of each kind to say before the collectors: the identity's, the exception signal's, the export's. */
    private function bootstrapWithEveryLine(): Bootstrap
    {
        return Bootstrap::fromEnvironment($this->env([
            'OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT,
            'OTEL_LOGS_EXPORTER' => 'none',
            'OTEL_SEMCONV_EXCEPTION_SIGNAL_OPT_IN' => 'logs',
            'OTEL_RESOURCE_ATTRIBUTES' => 'service.instance.id=mine',
        ]))->withServiceInstance();
    }

    #[Test]
    public function theLinesBeforeTheCollectorsAreSaidInTheirOrder(): void
    {
        $logger = new TestLogger();

        $tracer = $this->bootstrapWithEveryLine()->withLogger($logger)->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertSame([
            [LogLevel::WARNING, '[wp-observability] Bootstrap::withServiceInstance() is ignored: service.instance.id is set in OTEL_RESOURCE_ATTRIBUTES, which wins.'],
            [LogLevel::WARNING, '[wp-observability] OTEL_SEMCONV_EXCEPTION_SIGNAL_OPT_IN=logs is ignored: no log record is exported (no logs endpoint, or OTEL_LOGS_EXPORTER=none), so the exception events stay on the spans.'],
            [LogLevel::WARNING, '[wp-observability] An OTLP endpoint is set but no HTTP client was given (Bootstrap::withHttpClient()); nothing will be exported.'],
        ], $this->messages($logger));
        $tracer->end();
    }

    /** A negative spans limit fails the boot before any of those lines is said. */
    #[Test]
    public function aNegativeSpansLimitFailsTheBootBeforeAnyLine(): void
    {
        $logger = new TestLogger();

        $this->assertNull($this->bootstrapWithEveryLine()->withLogger($logger)->withSpansLimit(-1)->boot());

        $this->assertCount(1, $logger->records);
        $this->assertTrue($logger->hasErrorThatContains('spans limit'));
    }

    /**
     * The levels a boot reads and how each is resolved are OptionsTest's table; here, that the resolved minimum is the
     * PSR-3 logger's.
     *
     * @return iterable<string, array{?string, list<string>}> the level given, then the levels of the calls kept
     */
    public static function logLevels(): iterable
    {
        yield 'none: debug' => [null, [LogLevel::DEBUG, LogLevel::INFO, LogLevel::WARNING, LogLevel::EMERGENCY]];
        yield 'in upper case' => ['WARNING', [LogLevel::WARNING, LogLevel::EMERGENCY]];
    }

    /**
     * @param list<string> $kept
     */
    #[Test]
    #[DataProvider('logLevels')]
    public function theLogLevelIsTheMinimumOfThePsrLogger(?string $level, array $kept): void
    {
        $bootstrap = Bootstrap::fromEnvironment($this->env([]))->withRethrow();
        if ($level !== null) {
            $bootstrap->withLogLevel($level);
        }
        $tracer = $bootstrap->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);
        $processor = new RecordingLogRecordProcessor();
        Observability::get()->addLogRecordProcessor($processor);

        foreach ([LogLevel::DEBUG, LogLevel::INFO, LogLevel::WARNING, LogLevel::EMERGENCY] as $call) {
            Observability::get()->getLogger()->log($call, $call);
        }
        Observability::get()->getLogger()->emit(Severity::Debug, 'DEBUG', 'emit() reads no minimum');

        $this->assertSame([...$kept, 'emit() reads no minimum'], \array_map(static fn (LogRecord $record): string => $record->body, $processor->records));
        $tracer->end();
    }

    /** The table of unknown levels is OptionsTest's; here, the boot that fails on one. */
    #[Test]
    public function anUnknownLogLevelFailsTheBootInsideTheRescue(): void
    {
        $logger = new TestLogger();

        $tracer = Bootstrap::fromEnvironment($this->env([]))->withLogger($logger)->withLogLevel('verbose')->boot();

        $this->assertNull($tracer);
        $this->assertTrue($logger->hasErrorThatContains('withLogLevel() takes one of the eight PSR-3 levels, "verbose" given.'));
        $this->assertInstanceOf(InvalidArgumentException::class, $logger->records[0]['context']['exception'] ?? null, 'the package exception');
        $this->assertNull(Observability::get()->getTracer());
        $this->assertFalse(Observability::get()->getLogger()->isEnabled());
    }

    #[Test]
    public function anUnknownLogLevelIsThrownUnderRethrow(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('withLogLevel() takes one of the eight PSR-3 levels, "verbose" given.');

        Bootstrap::fromEnvironment($this->env([]))->withRethrow()->withLogLevel('verbose')->boot();
    }

    #[Test]
    public function aDisabledSiteDoesNotCheckTheLogLevel(): void
    {
        $logger = new TestLogger();

        $this->assertNull(Bootstrap::fromEnvironment($this->env(['OTEL_SDK_DISABLED' => 'true']))->withLogger($logger)->withLogLevel('verbose')->boot());

        $this->assertSame([], $logger->records, 'as for the other options');
    }

    #[Test]
    public function getLoggerGivesTheBootsPsrLoggerAndAnInertOneBeforeABoot(): void
    {
        $before = Observability::get()->getLogger();
        $this->assertFalse($before->isEnabled());
        $before->emit(Severity::Fatal, 'FATAL', 'nothing', ['a' => 1], new \RuntimeException());

        $tracer = Bootstrap::fromEnvironment($this->env([]))->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);
        $logger = Observability::get()->getLogger();
        $this->assertNotSame($before, $logger);
        $this->assertFalse($logger->isEnabled(), 'no processor yet: no exporter is configured');
        $processor = new RecordingLogRecordProcessor();
        Observability::get()->addLogRecordProcessor($processor);

        $this->assertTrue($logger->isEnabled());
        $logger->emit(Severity::Warn, 'WARNING', 'from another place', scopeName: 'app');
        $this->assertSame([['from another place', 'app']], \array_map(static fn (LogRecord $record): array => [$record->body, $record->scopeName], $processor->records));
        $tracer->end();
    }

    #[Test]
    public function theDetailCollectorsAndTheRootCountersShareTheGivenSpansLimit(): void
    {
        $http = \count($this->callbacks('pre_http_request', \PHP_INT_MIN));
        $mu = \count($this->callbacks('mu_plugin_loaded', \PHP_INT_MIN));
        $shutdown = \count($this->callbacks('shutdown', \PHP_INT_MIN));

        $tracer = Bootstrap::fromEnvironment($this->env([]))->withRethrow()->withSpansLimit(1)->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        // An outgoing call takes the only slot: its arming adds the start at PHP_INT_MAX, which then runs.
        $this->registered('pre_http_request', \PHP_INT_MIN, $http)(false);
        $this->registered('pre_http_request', \PHP_INT_MAX)(false, ['method' => 'GET'], 'https://api.example.com/');
        // A must-use plugin load is refused: the first one has no start, the second one has.
        // The callback after the bootstrap boundary and the arming of its fallback, which the PhaseCollector registers first.
        $this->registered('mu_plugin_loaded', \PHP_INT_MIN, $mu + 2)('/srv/wp-content/mu-plugins/first.php');
        $this->registered('mu_plugin_loaded', \PHP_INT_MIN, $mu + 2)('/srv/wp-content/mu-plugins/second.php');
        // The end of the shutdown action: the arming after the shutdown:start mark adds the root counters.
        $this->registered('shutdown', \PHP_INT_MIN, $shutdown + 1)();
        $this->registered('shutdown', \PHP_INT_MAX)();

        $attributes = $tracer->getRootSpan()->getAttributes();
        $this->assertSame(1, $attributes->get('wp.plugin.dropped_spans_count'));
        $this->assertFalse($attributes->has('wp.http.dropped_spans_count'));
        $tracer->end();
    }

    /**
     * Boots, then runs the end of the shutdown action, where the root counters are written; returns the root's
     * attributes. Null for a boot that built nothing.
     */
    private function bootToTheEndOfShutdown(Bootstrap $bootstrap): ?Attributes
    {
        $shutdown = \count($this->callbacks('shutdown', \PHP_INT_MIN));
        $tracer = $bootstrap->withRethrow()->boot();
        if (!$tracer instanceof Tracer) {
            return null;
        }
        // The arming after the shutdown:start mark adds the root counters at PHP_INT_MAX, which then runs.
        $this->registered('shutdown', \PHP_INT_MIN, $shutdown + 1)();
        $this->registered('shutdown', \PHP_INT_MAX)();
        $attributes = $tracer->getRootSpan()->getAttributes();
        $tracer->end();

        return $attributes;
    }

    /** @return \Closure(): array<string, int> answering $readings in turn, counting its calls in $this->readings */
    private function getrusage(array ...$readings): \Closure
    {
        return function () use (&$readings): array {
            ++$this->readings;
            $reading = \array_shift($readings);
            \assert(\is_array($reading));

            /** @var array<string, int> $reading */
            return $reading;
        };
    }

    #[Test]
    public function theCpuTimeIsReadAtTheBootThenAtTheEndOfShutdown(): void
    {
        $getrusage = $this->getrusage(
            ['ru_utime.tv_sec' => 3, 'ru_utime.tv_usec' => 0, 'ru_stime.tv_sec' => 1, 'ru_stime.tv_usec' => 0],
            ['ru_utime.tv_sec' => 3, 'ru_utime.tv_usec' => 400_000, 'ru_stime.tv_sec' => 1, 'ru_stime.tv_usec' => 100_000],
        );
        $shutdown = \count($this->callbacks('shutdown', \PHP_INT_MIN));

        $tracer = $this->bootstrap([], getrusage: $getrusage, isThreadSafe: false)->withRethrow()->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertSame(1, $this->readings, 'the first reading at the boot');
        $this->registered('shutdown', \PHP_INT_MIN, $shutdown + 1)();
        $this->registered('shutdown', \PHP_INT_MAX)();
        $this->assertSame(2, $this->readings, 'the second at the end of shutdown, no other');
        $this->assertEqualsWithDelta(500.0, $tracer->getRootSpan()->getAttributes()->get('php.cpu.time_ms'), \PHP_FLOAT_EPSILON);
        $tracer->end();
    }

    #[Test]
    public function theCpuTimeOfARealBootIsAFloat(): void
    {
        $attributes = $this->bootToTheEndOfShutdown($this->bootstrap([], isThreadSafe: false));

        $this->assertInstanceOf(Attributes::class, $attributes);
        $cpuTime = $attributes->get('php.cpu.time_ms');
        $this->assertIsFloat($cpuTime, 'getrusage() itself, when the test gives no reader');
        $this->assertGreaterThanOrEqual(0.0, $cpuTime);
    }

    /** @return iterable<string, array{bool, bool}> whether PHP is thread-safe, whether function_exists() finds getrusage() */
    public static function buildsWithoutACpuTime(): iterable
    {
        yield 'a thread-safe PHP' => [true, true];
        yield 'getrusage() disabled or missing' => [false, false];
    }

    #[Test]
    #[DataProvider('buildsWithoutACpuTime')]
    public function aBuildThatCannotReadTheRequestsCpuTimeNeverReadsIt(bool $isThreadSafe, bool $hasGetrusage): void
    {
        $asked = [];
        $functionExists = static function (string $name) use (&$asked, $hasGetrusage): bool {
            $asked[] = $name;

            return $name === 'getrusage' ? $hasGetrusage : \function_exists($name);
        };
        $getrusage = $this->getrusage(['ru_utime.tv_sec' => 0, 'ru_utime.tv_usec' => 0, 'ru_stime.tv_sec' => 0, 'ru_stime.tv_usec' => 0]);

        $attributes = $this->bootToTheEndOfShutdown($this->bootstrap([], functionExists: $functionExists, getrusage: $getrusage, isThreadSafe: $isThreadSafe));

        $this->assertInstanceOf(Attributes::class, $attributes);
        $this->assertSame(0, $this->readings);
        $this->assertFalse($attributes->has('php.cpu.time_ms'));
        $this->assertTrue($attributes->has('php.memory.peak_bytes'));
        $this->assertSame(!$isThreadSafe, \in_array('getrusage', $asked, true), 'a thread-safe PHP does not even ask');
    }

    #[Test]
    public function aDisabledBootReadsNoCpuTime(): void
    {
        $getrusage = $this->getrusage();

        $this->assertNull($this->bootToTheEndOfShutdown($this->bootstrap(['OTEL_SDK_DISABLED' => 'true'], getrusage: $getrusage, isThreadSafe: false)));
        $this->assertSame(0, $this->readings);
    }

    /** @return iterable<string, array{float, bool}> the block minimum in milliseconds, and whether a fast render is kept */
    public static function blockMinimums(): iterable
    {
        // Under the 1 ms default the render would be refused: a minimum of 0 is what keeps it.
        yield '0, below the default' => [0.0, true];
        // A minute: whatever the machine does between the two callbacks, the render is shorter.
        yield 'a minute' => [60_000.0, false];
    }

    #[Test]
    #[DataProvider('blockMinimums')]
    public function theBlockCollectorReadsTheBlockMinimumFromTheLimitTheRootCountersShare(float $milliseconds, bool $isKept): void
    {
        $start = \count($this->callbacks('interactivity_process_directives', \PHP_INT_MIN));
        $arming = \count($this->callbacks('render_block', \PHP_INT_MIN));
        $shutdown = \count($this->callbacks('shutdown', \PHP_INT_MIN));
        $block = (new \ReflectionClass(\WP_Block::class))->newInstanceWithoutConstructor();
        $block->name = 'acme/latest';
        $block->block_type = new \WP_Block_Type('acme/latest', ['render_callback' => 'strtoupper']);

        $tracer = Bootstrap::fromEnvironment($this->env([]))->withRethrow()->withSpanMinDuration($milliseconds, 'block')->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $processor = new RecordingProcessor();
        $tracer->addSpanProcessor($processor);
        // A render: its start, then the arming of its end, which adds the end at PHP_INT_MAX.
        $this->registered('interactivity_process_directives', \PHP_INT_MIN, $start)(true);
        $this->registered('render_block', \PHP_INT_MIN, $arming)('<p></p>');
        $this->registered('render_block', \PHP_INT_MAX)('<p></p>', [], $block);
        $this->registered('shutdown', \PHP_INT_MIN, $shutdown + 1)();
        $this->registered('shutdown', \PHP_INT_MAX)();

        $this->assertSame($isKept ? null : 1, $tracer->getRootSpan()->getAttributes()->get('wp.block.dropped_spans_count'));
        $tracer->end();
        $this->assertSame($isKept, $processor->get('acme/latest') instanceof SpanData);
    }

    #[Test]
    public function aSpansLimitOfZeroIsAccepted(): void
    {
        $tracer = Bootstrap::fromEnvironment($this->env([]))->withSpansLimit(0)->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $tracer->end();
    }

    /**
     * The collector of a class whose closure a hook callback wraps, at any depth: Rescue::wrap() and the arming of
     * addActionLast() each wrap the closure a collector gave in one of their own.
     *
     * @template T of object
     * @param class-string<T> $class
     * @return ?T
     */
    private function findCollector(\Closure $callback, string $class): ?object
    {
        $function = new \ReflectionFunction($callback);
        $object = $function->getClosureThis();
        if ($object instanceof $class) {
            return $object;
        }
        foreach ($function->getClosureUsedVariables() as $variable) {
            $collector = $variable instanceof \Closure ? $this->findCollector($variable, $class) : null;
            if ($collector !== null) {
                return $collector;
            }
        }

        return null;
    }

    /**
     * The minimum durations a boot gives its SpansLimit, read from the root counters' collector, which every boot
     * registers and which shares the limit with the detail collectors.
     *
     * @return array<string, int>
     */
    private function bootMinDurations(Bootstrap $bootstrap): array
    {
        $shutdown = \count($this->callbacks('shutdown', \PHP_INT_MIN));
        $tracer = $bootstrap->withRethrow()->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);
        // The root counters' arming, after the shutdown:start mark the PhaseCollector registers first.
        $overview = $this->findCollector(\Closure::fromCallable($this->registered('shutdown', \PHP_INT_MIN, $shutdown + 1)), OverviewCollector::class);
        $this->assertInstanceOf(OverviewCollector::class, $overview);
        $limit = (new \ReflectionProperty(OverviewCollector::class, 'limit'))->getValue($overview);
        $this->assertInstanceOf(SpansLimit::class, $limit);
        $minDurations = (new \ReflectionProperty(SpansLimit::class, 'minDurations'))->getValue($limit);
        $this->assertIsArray($minDurations);
        $tracer->end();

        /** @var array<string, int> $minDurations */
        return $minDurations;
    }

    /**
     * How the minimums resolve is OptionsTest's table; here, what the with*() calls leave for it, whatever their order,
     * and that the boot gives the result to the limit every detail collector shares.
     *
     * @return iterable<string, array{\Closure(Bootstrap): Bootstrap, array<string, int>}> the calls, then each type's
     *         minimum in nanoseconds
     */
    public static function spanMinDurations(): iterable
    {
        $half = ['db' => 500_000, 'plugin' => 500_000, 'theme' => 500_000];
        // Plugin loads, blocks and otel spans have a default of their own; a span a caller named is kept.
        $defaults = ['db' => 0, 'plugin' => 1_000_000, 'theme' => 0, 'block' => 1_000_000, 'custom' => 0, 'otel' => 1_000_000];
        yield 'the defaults: 1 ms for plugin loads, blocks and otel spans, none for the others' => [
            static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap,
            $defaults,
        ];
        yield "a type's own value over a value without a type given after it" => [
            static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap->withSpanMinDuration(2.0, 'db')->withSpanMinDuration(0.5),
            [...$half, 'db' => 2_000_000, 'block' => 500_000, 'custom' => 500_000, 'otel' => 500_000],
        ];
        yield 'the later value for a type' => [
            static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap->withSpanMinDuration(3.0, 'block')->withSpanMinDuration(0.25, 'block'),
            [...$defaults, 'block' => 250_000],
        ];
        yield 'the later value without a type' => [
            static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap->withSpanMinDuration(2.0)->withSpanMinDuration(0.0),
            ['db' => 0, 'plugin' => 0, 'theme' => 0, 'block' => 0, 'custom' => 0, 'otel' => 0],
        ];
    }

    /**
     * @param \Closure(Bootstrap): Bootstrap $configure
     * @param array<string, int> $expected
     */
    #[Test]
    #[DataProvider('spanMinDurations')]
    public function eachTypeTakesItsOwnMinimumElseTheOneWithoutATypeElseItsDefault(\Closure $configure, array $expected): void
    {
        $this->assertSame($expected, $this->bootMinDurations($configure(Bootstrap::fromEnvironment($this->env([])))));
    }

    /**
     * The table of bad minimums is OptionsTest's; here, the boot that fails on each kind: a type, a value.
     *
     * @return iterable<string, array{float, ?string, string}>
     */
    public static function invalidSpanMinDurations(): iterable
    {
        yield 'an unknown type' => [1.0, 'sql', 'withSpanMinDuration() takes one of the types db, plugin, theme, block, custom, otel; "sql" given.'];
        yield 'a negative value' => [-0.5, null, 'withSpanMinDuration() takes a duration of 0 or more milliseconds, -0.5 given.'];
    }

    #[Test]
    #[DataProvider('invalidSpanMinDurations')]
    public function anInvalidMinimumFailsTheBootInsideTheRescue(float $milliseconds, ?string $type, string $message): void
    {
        $logger = new TestLogger();

        $tracer = Bootstrap::fromEnvironment($this->env([]))->withLogger($logger)->withSpanMinDuration($milliseconds, $type)->boot();

        $this->assertNull($tracer);
        $this->assertTrue($logger->hasErrorThatContains($message));
        $this->assertInstanceOf(InvalidArgumentException::class, $logger->records[0]['context']['exception'] ?? null, 'the package exception');
    }

    #[Test]
    public function aLaterCallWithoutATypeLeavesAnInvalidValueOfATypeInPlace(): void
    {
        $logger = new TestLogger();

        $tracer = Bootstrap::fromEnvironment($this->env([]))
            ->withLogger($logger)
            ->withSpanMinDuration(\NAN, 'db')
            ->withSpanMinDuration(1.0)
            ->boot();

        $this->assertNull($tracer);
        $this->assertTrue($logger->hasErrorThatContains('withSpanMinDuration() takes a duration of 0 or more milliseconds, NAN given.'));
    }

    #[Test]
    public function aLaterCallForTheSameTypeReplacesAnInvalidValue(): void
    {
        $logger = new TestLogger();

        $tracer = Bootstrap::fromEnvironment($this->env([]))
            ->withLogger($logger)
            ->withSpanMinDuration(\NAN, 'db')
            ->withSpanMinDuration(1.0, 'db')
            ->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertFalse($logger->hasErrorRecords());
        $tracer->end();
    }

    #[Test]
    public function theDbMinimumReachesTheSqlSpansAndTheRootCounters(): void
    {
        $shutdown = \count($this->callbacks('shutdown', \PHP_INT_MIN));
        // Under Mantle the real connection would describe itself: an absent one gives other_sql and no error number.
        $wpdb = $GLOBALS['wpdb'] ?? null;
        unset($GLOBALS['wpdb']);
        try {
            $tracer = $this->bootstrap([])
                ->withRethrow()
                ->withSqlQueriesSampleRate(1.0)
                ->withSpanMinDuration(2.0, 'db')
                ->boot();
            $this->assertInstanceOf(Tracer::class, $tracer);
            $processor = new RecordingProcessor();
            $tracer->addSpanProcessor($processor);
            $query = $this->registered('log_query_custom_data', \PHP_INT_MIN);

            // log_query_custom_data's arguments: the custom data, the query, its duration in seconds.
            $query([], 'SELECT ID FROM wp_posts', 0.0019);
            $query([], 'SELECT option_value FROM wp_options', 0.002);
            $this->registered('shutdown', \PHP_INT_MIN, $shutdown + 1)();
            $this->registered('shutdown', \PHP_INT_MAX)();
        } finally {
            if ($wpdb !== null) {
                $GLOBALS['wpdb'] = $wpdb;
            }
        }

        $this->assertSame(1, $tracer->getRootSpan()->getAttributes()->get('wp.db.dropped_spans_count'));
        $this->assertEqualsWithDelta(1.9, $tracer->getRootSpan()->getAttributes()->get('wp.db.dropped_spans_duration_ms'), \PHP_FLOAT_EPSILON, 'the refused query only');
        $tracer->end();
        $this->assertInstanceOf(SpanData::class, $processor->get('SELECT wp_options'));
        $this->assertNull($processor->get('SELECT wp_posts'));
    }

    #[Test]
    public function phasesAndWorkSpansAreNeverFiltered(): void
    {
        $head = \count($this->callbacks('wp_head', \PHP_INT_MIN));
        $shutdown = \count($this->callbacks('shutdown', \PHP_INT_MIN));
        // Minimums no span reaches, for every type.
        $tracer = Bootstrap::fromEnvironment($this->env([]))->withRethrow()->withSpanMinDuration(1e12)->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);
        $processor = new RecordingProcessor();
        $tracer->addSpanProcessor($processor);
        // timer_start() runs after the boot: phases are recorded once it has.
        $GLOBALS['timestart'] = \microtime(true);

        // Two heads: the first is the page's and never filtered, the second one is a detail span under the minimum.
        // The first firing runs the start and the arming at PHP_INT_MIN, then the end the arming added at PHP_INT_MAX;
        // the arming leaves once it has armed, so the second firing runs the start and the end.
        $this->registered('wp_head', \PHP_INT_MIN, $head)();
        $this->registered('wp_head', \PHP_INT_MIN, $head + 1)();
        $this->registered('wp_head', \PHP_INT_MAX)();
        $this->registered('wp_head', \PHP_INT_MIN, $head)();
        $this->registered('wp_head', \PHP_INT_MAX)();
        // A REST dispatch, then the shutdown:start mark, which closes the open phase, wp.bootstrap, then the dispatch,
        // and opens wp.shutdown; then the root counters, at the end of the shutdown action.
        $dispatches = $this->callbacks('rest_pre_dispatch', \PHP_INT_MIN);
        $dispatch = $dispatches[\count($dispatches) - 2] ?? null;
        $this->assertIsCallable($dispatch);
        $dispatch(null, null, new \WP_REST_Request('GET', '/wp/v2/posts'));
        $this->registered('shutdown', \PHP_INT_MIN, $shutdown)();
        $this->registered('shutdown', \PHP_INT_MIN, $shutdown + 1)();
        $this->registered('shutdown', \PHP_INT_MAX)();

        $this->assertSame(1, $tracer->getRootSpan()->getAttributes()->get('wp.theme.dropped_spans_count'), 'the minimum was in force');
        $tracer->end();
        $names = \array_map(static fn (SpanData $span): string => $span->name, $processor->spans);
        $this->assertSame(['wp.head', 'wp.bootstrap', 'wp.rest.dispatch', 'wp.shutdown'], \array_slice($names, 0, 4), 'then the root');
    }

    #[Test]
    public function serverTimingRegistersTheEmitterBehindTheGivenGate(): void
    {
        $adminInit = \count($this->callbacks('admin_init', \PHP_INT_MIN));
        $adminInitEnd = \count($this->callbacks('admin_init', \PHP_INT_MAX));
        $logger = new TestLogger();
        $asked = 0;
        $tracer = Bootstrap::fromEnvironment($this->env([]))
            ->withLogger($logger)
            ->withServerTiming(static function () use (&$asked): bool {
                ++$asked;

                return false;
            })
            ->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $emitters = $this->callbacks('template_redirect', \PHP_INT_MAX);
        $this->assertCount(1, $emitters);
        $this->assertIsCallable($emitters[0]);
        $emitters[0]();
        $this->assertSame(1, $asked, 'the integrator gate decides, not the default current_user_can()');
        // No WP_ADMIN in this process: no admin boundary, so the emitter is alone on admin_init (its order after the
        // admin_init:end boundary is AjaxRequestTest's).
        $starts = $this->callbacks('admin_init', \PHP_INT_MIN);
        $this->assertCount($adminInit + 1, $starts, 'the emitter armed');
        $start = $starts[\array_key_last($starts)];
        $this->assertIsCallable($start);
        $start(); // admin_init starts
        $callbacks = $this->callbacks('admin_init', \PHP_INT_MAX);
        $this->assertCount($adminInitEnd + 1, $callbacks, 'the emitter');
        $last = $callbacks[\array_key_last($callbacks)];
        $this->assertIsCallable($last);
        $last();
        $this->assertSame(2, $asked);
        $this->assertSame([], $logger->records);
        $tracer->end();
    }

    /** @return iterable<string, array{string, bool}> */
    public static function ratios(): iterable
    {
        yield 'a ratio of one samples' => ['1', true];
        yield 'a ratio of zero does not' => ['0', false];
    }

    #[Test]
    #[DataProvider('ratios')]
    public function theTraceIdRatioSamplerUsesItsArgument(string $ratio, bool $sampled): void
    {
        $tracer = Bootstrap::fromEnvironment($this->env(['OTEL_TRACES_SAMPLER' => 'traceidratio', 'OTEL_TRACES_SAMPLER_ARG' => $ratio]))->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertSame($sampled, $tracer->isSampled());
        $tracer->end();
    }

    #[Test]
    public function aRatioOfOneSamplesEveryTrace(): void
    {
        // The draw is in [0, 1): a ratio of 1 keeps every trace, which one boot alone cannot tell from a draw
        // spread wider than that.
        for ($boot = 0; $boot < 32; ++$boot) {
            $tracer = Bootstrap::fromEnvironment($this->env(['OTEL_TRACES_SAMPLER' => 'traceidratio', 'OTEL_TRACES_SAMPLER_ARG' => '1']))->boot();

            $this->assertInstanceOf(Tracer::class, $tracer);
            $this->assertTrue($tracer->isSampled());
            $tracer->end();
            // Each boot stands for its own request: the next builder is not refused.
            Observability::set(null);
        }
    }

    #[Test]
    public function aRatioOfOneHalfSamplesAboutHalfTheTraces(): void
    {
        $sampled = 0;
        for ($boot = 0; $boot < 128; ++$boot) {
            $tracer = Bootstrap::fromEnvironment($this->env(['OTEL_TRACES_SAMPLER' => 'traceidratio', 'OTEL_TRACES_SAMPLER_ARG' => '0.5']))->boot();
            $this->assertInstanceOf(Tracer::class, $tracer);
            $sampled += (int) $tracer->isSampled();
            $tracer->end();
            // Each boot stands for its own request: the next builder is not refused.
            Observability::set(null);
        }

        // 64 expected, standard deviation 5.7: both bounds lie more than five deviations away.
        $this->assertGreaterThan(32, $sampled);
        $this->assertLessThan(96, $sampled);
    }

    #[Test]
    public function theDefaultEnvironmentReaderFallsBackToServer(): void
    {
        // The real environment must not decide the outcome: an exported OTEL_SDK_DISABLED=true would turn the
        // boot off, a valid OTEL_TRACES_SAMPLER would win over $_SERVER. The CLI also copies the environment
        // into $_SERVER, so both are cleared; tearDown() restores them.
        foreach (['OTEL_SDK_DISABLED', 'OTEL_TRACES_SAMPLER'] as $name) {
            $this->environment[$name] = \getenv($name);
            \putenv($name); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv -- test isolation, undone in tearDown().
            unset($_SERVER[$name]);
        }
        $_SERVER['OTEL_TRACES_SAMPLER'] = 'coin_flip';
        $logger = new TestLogger();

        $tracer = Bootstrap::fromEnvironment()->withLogger($logger)->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertTrue($logger->hasWarningThatContains('OTEL_TRACES_SAMPLER'));
        $tracer->end();
    }

    #[Test]
    public function theFinishRequestOptOutIsAccepted(): void
    {
        // Its effect is only observable at shutdown: see BootstrapShutdownTest.
        $tracer = Bootstrap::fromEnvironment($this->env([]))->withFastcgiFinishRequest(false)->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $tracer->end();
    }

    #[Test]
    public function serverTimingAddsItsProcessor(): void
    {
        $tracer = Bootstrap::fromEnvironment($this->env([]))
            ->withServerTiming(static fn (): bool => true)
            ->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        // A web request; WpCliRequestTest proves that a WP-CLI run builds no processor.
        $this->assertNotSame(RequestContext::WpCli, RequestContext::fromSpan($tracer->getRootSpan()));
        $this->assertCount(1, $tracer->getSpanProcessors());
        $this->assertInstanceOf(ServerTimingProcessor::class, $tracer->getSpanProcessors()[0]);
        $tracer->end();
    }

    /** @return iterable<string, array{string, bool}> */
    public static function traceFlags(): iterable
    {
        yield 'a sampled parent' => ['01', true];
        yield 'an unsampled parent' => ['00', false];
    }

    #[Test]
    #[DataProvider('traceFlags')]
    public function anIncomingTraceparentIsContinuedWithItsSamplingDecision(string $flags, bool $sampled): void
    {
        $_SERVER['HTTP_TRACEPARENT'] = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-' . $flags;

        $tracer = Bootstrap::fromEnvironment($this->env([]))->boot(); // the default sampler is parent-based

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertSame('4bf92f3577b34da6a3ce929d0e0e4736', $tracer->getTraceId()->toString());
        $this->assertSame('00f067aa0ba902b7', $tracer->getRootSpan()->getParentSpanId()?->toString());
        $this->assertSame($sampled, $tracer->isSampled());
        $tracer->end();
    }

    #[Test]
    public function theTraceparentVariableIsIgnoredOutsideWpCli(): void
    {
        // Set in a PHP-FPM pool, it would make every request a child of one trace: only a WP-CLI run reads it.
        unset($_SERVER['HTTP_TRACEPARENT']);

        $tracer = Bootstrap::fromEnvironment($this->env(['TRACEPARENT' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01']))->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertNull($tracer->getRootSpan()->getParentSpanId());
        $this->assertNotSame('4bf92f3577b34da6a3ce929d0e0e4736', $tracer->getTraceId()->toString());
        $tracer->end();
    }

    #[Test]
    public function aWebRequestWritesNoTraceparent(): void
    {
        // Only a WP-CLI run builds the collector that writes it for child processes: a web request leaves the
        // environment of its PHP worker alone. tearDown() restores the variable.
        $this->environment['TRACEPARENT'] = \getenv('TRACEPARENT');
        \putenv('TRACEPARENT'); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv -- test isolation, undone in tearDown().

        $tracer = Bootstrap::fromEnvironment($this->env([]))->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertNotSame(RequestContext::WpCli, RequestContext::fromSpan($tracer->getRootSpan()));
        $this->assertFalse(\getenv('TRACEPARENT'));
        $tracer->end();
    }

    private const string INCOMING = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-';

    /** @return iterable<string, array{string, string, bool}> the incoming flags, the sampler, the decision it takes alone */
    public static function samplersWithoutAParent(): iterable
    {
        yield 'a sampled parent the sampler does not follow' => ['01', 'parentbased_always_off', false];
        yield 'an unsampled parent the sampler does not follow' => ['00', 'parentbased_always_on', true];
    }

    /** OTEL_PROPAGATORS=none: no parent read, so a parent-based sampler falls back to its own rule (W3C's restart). */
    #[Test]
    #[DataProvider('samplersWithoutAParent')]
    public function withoutTraceContextAnIncomingTraceparentStartsANewTrace(string $flags, string $sampler, bool $sampled): void
    {
        $_SERVER['HTTP_TRACEPARENT'] = self::INCOMING . $flags;
        $_SERVER['HTTP_TRACESTATE'] = 'vendor=value';

        $tracer = Bootstrap::fromEnvironment($this->env(['OTEL_PROPAGATORS' => 'none', 'OTEL_TRACES_SAMPLER' => $sampler]))->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertNotSame('4bf92f3577b34da6a3ce929d0e0e4736', $tracer->getTraceId()->toString());
        $this->assertNull($tracer->getRootSpan()->getParentSpanId());
        $this->assertNull($tracer->getTraceState());
        $this->assertSame($sampled, $tracer->isSampled());
        $tracer->end();
    }

    /** @return iterable<string, array{string}> lists that leave tracecontext out, each an SDK's no-op too */
    public static function propagatorsWithoutTraceContext(): iterable
    {
        yield 'none' => ['none'];
        yield 'baggage alone' => ['baggage'];
        yield 'b3 alone' => ['b3'];
    }

    #[Test]
    #[DataProvider('propagatorsWithoutTraceContext')]
    public function aListWithoutTraceContextReadsNoParent(string $propagators): void
    {
        $_SERVER['HTTP_TRACEPARENT'] = self::INCOMING . '01';

        $tracer = Bootstrap::fromEnvironment($this->env(['OTEL_PROPAGATORS' => $propagators]))->withLogger(new TestLogger())->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertNotSame('4bf92f3577b34da6a3ce929d0e0e4736', $tracer->getTraceId()->toString());
        $tracer->end();
    }

    /** @return iterable<string, array{string}> */
    public static function propagatorsWithTraceContext(): iterable
    {
        yield 'the default written out' => ['tracecontext,baggage'];
        yield 'tracecontext alone' => ['tracecontext'];
        yield 'beside an unknown format' => ['b3, TraceContext'];
    }

    #[Test]
    #[DataProvider('propagatorsWithTraceContext')]
    public function aListWithTraceContextContinuesTheTrace(string $propagators): void
    {
        $_SERVER['HTTP_TRACEPARENT'] = self::INCOMING . '01';

        $tracer = Bootstrap::fromEnvironment($this->env(['OTEL_PROPAGATORS' => $propagators]))->withLogger(new TestLogger())->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertSame('4bf92f3577b34da6a3ce929d0e0e4736', $tracer->getTraceId()->toString());
        $this->assertSame('00f067aa0ba902b7', $tracer->getRootSpan()->getParentSpanId()?->toString());
        $tracer->end();
    }

    /** The response header keeps its own variable, as in the SDK. */
    #[Test]
    public function withoutTraceContextTheResponseHeaderIsStillSent(): void
    {
        $_SERVER['HTTP_TRACEPARENT'] = self::INCOMING . '01';

        $tracer = $this->bootstrap(['OTEL_PROPAGATORS' => 'none', 'OTEL_EXPERIMENTAL_RESPONSE_PROPAGATORS' => 'servertiming'])->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertSame([['Server-Timing: traceparent;desc="00-' . $tracer->getTraceId()->toString() . '-' . $tracer->getRootSpan()->getSpanId()->toString() . '-01"', false]], $this->headers);
        $this->assertStringNotContainsString('4bf92f3577b34da6a3ce929d0e0e4736', $this->headers[0][0]);
        $tracer->end();
    }

    /** W3C §3.5: a participant forwards the tracestate it received; an invalid one is dropped alone (§3.3). */
    #[Test]
    public function anIncomingTraceStateIsCarriedWithTheParent(): void
    {
        $_SERVER['HTTP_TRACEPARENT'] = self::INCOMING . '01';
        $_SERVER['HTTP_TRACESTATE'] = 'vendor=value, other=2';

        $tracer = Bootstrap::fromEnvironment($this->env([]))->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertSame('vendor=value,other=2', $tracer->getTraceState()?->toString());
        $tracer->end();
    }

    #[Test]
    public function anInvalidTraceStateNeverCostsTheTraceparent(): void
    {
        $_SERVER['HTTP_TRACEPARENT'] = self::INCOMING . '01';
        $_SERVER['HTTP_TRACESTATE'] = "vendor=value\r\nX-Injected: 1";

        $tracer = Bootstrap::fromEnvironment($this->env([]))->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertSame('4bf92f3577b34da6a3ce929d0e0e4736', $tracer->getTraceId()->toString());
        $this->assertNull($tracer->getTraceState());
        $tracer->end();
    }

    #[Test]
    public function aTraceStateWithoutTraceparentIsDiscarded(): void
    {
        unset($_SERVER['HTTP_TRACEPARENT']);
        $_SERVER['HTTP_TRACESTATE'] = 'vendor=value';

        $tracer = Bootstrap::fromEnvironment($this->env([]))->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertNull($tracer->getTraceState());
        $tracer->end();
    }

    /**
     * Under WP-CLI the carrier is the environment, read through the boot's reader: TRACEPARENT and TRACESTATE, never the
     * request's headers. The same inputs outside WP-CLI give the request's.
     */
    #[Test]
    public function underWpCliTheCarrierIsTheEnvironment(): void
    {
        $_SERVER['HTTP_TRACEPARENT'] = '00-11111111111111111111111111111111-1111111111111111-01';
        $_SERVER['HTTP_TRACESTATE'] = 'request=1';
        $variables = ['TRACEPARENT' => self::INCOMING . '01', 'TRACESTATE' => 'vendor=value'];

        $tracer = $this->bootstrap($variables, constants: $this->wpCliConstants())->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertSame(RequestContext::WpCli, RequestContext::fromSpan($tracer->getRootSpan()));
        $this->assertSame('4bf92f3577b34da6a3ce929d0e0e4736', $tracer->getTraceId()->toString());
        $this->assertSame('00f067aa0ba902b7', $tracer->getRootSpan()->getParentSpanId()?->toString());
        $this->assertSame('vendor=value', $tracer->getTraceState()?->toString());
        $tracer->end();
        Observability::set(null);

        $tracer = $this->bootstrap($variables, constants: [])->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertSame('11111111111111111111111111111111', $tracer->getTraceId()->toString(), 'the request outside WP-CLI');
        $this->assertSame('request=1', $tracer->getTraceState()?->toString());
        $tracer->end();
    }

    /**
     * The header on every outgoing call of every boot: an unsampled one without metrics too, which builds the HTTP
     * collector for it alone.
     *
     * @return iterable<string, array{array<string, string>, ?\Closure(Bootstrap): void, int}> the variables, the option, the filters added
     */
    public static function outgoingHeaders(): iterable
    {
        yield 'an exported trace' => [[], null, 1];
        yield 'an unsampled trace without metrics' => [['OTEL_TRACES_SAMPLER' => 'always_off'], null, 1];
        yield 'an exported trace with no target' => [[], static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap->withTracePropagationTargets([]), 0];
        yield 'an unsampled trace with no target' => [['OTEL_TRACES_SAMPLER' => 'always_off'], static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap->withTracePropagationTargets([]), 0];
        yield 'an exported trace without tracecontext' => [['OTEL_PROPAGATORS' => 'none'], null, 0];
        yield 'an unsampled trace without tracecontext' => [['OTEL_PROPAGATORS' => 'none', 'OTEL_TRACES_SAMPLER' => 'always_off'], null, 0];
        yield 'targets reset to every host' => [['OTEL_TRACES_SAMPLER' => 'always_off'], static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap->withTracePropagationTargets([])->withTracePropagationTargets(null), 1];
        yield 'an unsampled trace with a target' => [['OTEL_TRACES_SAMPLER' => 'always_off'], static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap->withTracePropagationTargets(['example.org']), 1];
    }

    /** @param array<string, string> $variables */
    #[Test]
    #[DataProvider('outgoingHeaders')]
    public function theHttpCollectorIsBuiltForTheHeader(array $variables, ?\Closure $configure, int $filters): void
    {
        $before = \count($this->callbacks('http_request_args', \PHP_INT_MAX));
        $bootstrap = Bootstrap::fromEnvironment($this->env($variables));
        if ($configure instanceof \Closure) {
            $configure($bootstrap);
        }

        $tracer = $bootstrap->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertCount($before + $filters, $this->callbacks('http_request_args', \PHP_INT_MAX));
        if ($filters === 1) {
            $args = $this->registered('http_request_args', \PHP_INT_MAX)(['headers' => []], 'https://example.org/');
            $this->assertIsArray($args);
            $this->assertIsArray($args['headers']);
            $flags = $tracer->isSampled() ? '01' : '00';
            $this->assertMatchesRegularExpression('/^00-' . $tracer->getTraceId()->toString() . '-[0-9a-f]{16}-' . $flags . '\z/', $args['headers']['traceparent'] ?? null);
        }
        $tracer->end();
    }

    /** The collector writes the trace's tracestate, and only to the hosts of the targets, in any case. */
    #[Test]
    public function theTargetsAndTheTraceStateReachTheCollector(): void
    {
        $_SERVER['HTTP_TRACEPARENT'] = self::INCOMING . '01';
        $_SERVER['HTTP_TRACESTATE'] = 'vendor=value';
        $before = \count($this->callbacks('http_request_args', \PHP_INT_MAX));

        $tracer = Bootstrap::fromEnvironment($this->env([]))->withTracePropagationTargets(['API.example.com', 'localhost'])->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertCount($before + 1, $this->callbacks('http_request_args', \PHP_INT_MAX));
        $filter = $this->registered('http_request_args', \PHP_INT_MAX);
        $this->assertSame(['headers' => []], $filter(['headers' => []], 'https://example.com/'));
        $args = $filter(['headers' => []], 'http://localhost:8080/wp-cron.php');
        $this->assertIsArray($args);
        $this->assertSame(['traceparent', 'tracestate'], \array_keys($args['headers']));
        $this->assertSame('vendor=value', $args['headers']['tracestate']);
        $api = $filter(['headers' => []], 'https://api.example.com/');
        $this->assertIsArray($api);
        $this->assertIsArray($api['headers']);
        $this->assertArrayHasKey('traceparent', $api['headers'], 'a capital in the target matches');
        $tracer->end();
    }

    /** The unsampled branch, the production default, hands the collector the same targets as an exported trace. */
    #[Test]
    public function theTargetsHoldOnAnUnsampledBoot(): void
    {
        $_SERVER['HTTP_TRACEPARENT'] = self::INCOMING . '00';
        $_SERVER['HTTP_TRACESTATE'] = 'vendor=value';

        $tracer = Bootstrap::fromEnvironment($this->env([]))->withTracePropagationTargets(['example.org'])->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertFalse($tracer->isSampled());
        $filter = $this->registered('http_request_args', \PHP_INT_MAX);
        $this->assertSame(['headers' => []], $filter(['headers' => []], 'https://example.com/'), 'another host, unchanged');
        $args = $filter(['headers' => []], 'https://example.org/');
        $this->assertIsArray($args);
        $this->assertIsArray($args['headers']);
        $this->assertMatchesRegularExpression('/^00-' . $tracer->getTraceId()->toString() . '-[0-9a-f]{16}-00\z/', $args['headers']['traceparent'] ?? null);
        $this->assertSame('vendor=value', $args['headers']['tracestate'] ?? null);
        $tracer->end();
    }

    /**
     * The tables of the targets (patterns, what is no bare host, what is no string, what is accepted) are OptionsTest's;
     * here, the boot that fails on each kind and one that accepts a bare host.
     *
     * @return iterable<string, array{list<mixed>, string}> the targets, then the message
     */
    public static function invalidTargets(): iterable
    {
        yield 'a pattern, the likeliest programmer error' => [['example.org', '*.example.com'], 'withTracePropagationTargets() takes host names, not patterns: list each host, "*.example.com" given.'];
        yield 'a port' => [['example.org', 'localhost:8080'], 'withTracePropagationTargets() takes bare host names such as "api.example.com" (no scheme, port, path or credentials), "localhost:8080" given.'];
        yield 'no string' => [['example.org', 42], 'withTracePropagationTargets() takes host names, int given.'];
    }

    /** @param list<mixed> $targets */
    #[Test]
    #[DataProvider('invalidTargets')]
    public function anInvalidTargetFailsTheBootInsideTheRescue(array $targets, string $message): void
    {
        $logger = new TestLogger();

        // @phpstan-ignore argument.type (the type a caller without static analysis can pass)
        $tracer = Bootstrap::fromEnvironment($this->env([]))->withLogger($logger)->withTracePropagationTargets($targets)->boot();

        $this->assertNull($tracer);
        $this->assertTrue($logger->hasErrorThatContains($message), \json_encode($logger->records, \JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function aBareHostIsAccepted(): void
    {
        $logger = new TestLogger();

        $tracer = Bootstrap::fromEnvironment($this->env([]))->withLogger($logger)->withTracePropagationTargets(['[::1]'])->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertSame([], $logger->records);
        $tracer->end();
    }

    #[Test]
    public function aDisabledSiteDoesNotCheckTheTargets(): void
    {
        $logger = new TestLogger();

        $this->assertNull(Bootstrap::fromEnvironment($this->env(['OTEL_SDK_DISABLED' => 'true']))->withLogger($logger)->withTracePropagationTargets(['https://x'])->boot());
        $this->assertSame([], $logger->records);
    }

    #[Test]
    public function theRootSpanIsAServerSpan(): void
    {
        $tracer = Bootstrap::fromEnvironment($this->env([]))->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertSame(SpanKind::Server, $tracer->getRootSpan()->getKind());
        $tracer->end();
    }

    /**
     * The OTLP variables of an exporting site, the mock client keeping what the exporter sends.
     *
     * @param array<string, string> $variables
     */
    private function bootExporting(Client $client, array $variables = []): Tracer
    {
        $factory = new Psr17Factory();
        $tracer = Bootstrap::fromEnvironment($this->env($variables + [
            'OTEL_EXPORTER_OTLP_ENDPOINT' => 'http://collector:4318',
            'OTEL_EXPORTER_OTLP_HEADERS' => 'X-Key=k',
            'OTEL_SERVICE_NAME' => 'shop',
            'OTEL_RESOURCE_ATTRIBUTES' => 'deployment.environment.name=prod',
        ]))
            ->withHttpClient($client, $factory, $factory)
            ->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);
        // What handleShutdown() does once the request has ended.
        $tracer->end();
        foreach ($tracer->getSpanProcessors() as $processor) {
            $processor->forceFlush();
        }

        return $tracer;
    }

    #[Test]
    public function theExporterSendsTheTraceWhereTheEnvironmentSays(): void
    {
        $client = new Client(new Psr17Factory());

        $tracer = $this->bootExporting($client);

        $this->assertCount(1, $client->getRequests());
        $request = $client->getRequests()[0];
        $this->assertSame('http://collector:4318/v1/traces', (string) $request->getUri());
        $this->assertSame('k', $request->getHeaderLine('X-Key'));
        $body = \json_decode((string) $request->getBody(), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertIsArray($body);
        $resourceSpans = $body['resourceSpans'][0];
        $attributes = \array_column($resourceSpans['resource']['attributes'], 'value', 'key');
        $this->assertSame(['stringValue' => 'shop'], $attributes['service.name']);
        $this->assertSame(['stringValue' => 'prod'], $attributes['deployment.environment.name']);
        $spans = $resourceSpans['scopeSpans'][0]['spans'];
        $this->assertCount(1, $spans);
        $this->assertSame($tracer->getRootSpan()->getName(), $spans[0]['name']);
    }

    #[Test]
    public function theResourceAndTheScopeCarryThePackageVersion(): void
    {
        $client = new Client(new Psr17Factory());

        $this->bootExporting($client);

        $version = InstalledVersions::getPrettyVersion(ResourceInfo::PACKAGE);
        $this->assertIsString($version, 'the package is installed through Composer');
        $body = \json_decode((string) $client->getRequests()[0]->getBody(), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertIsArray($body);
        $resourceSpans = $body['resourceSpans'][0];
        $attributes = \array_column($resourceSpans['resource']['attributes'], 'value', 'key');
        $this->assertSame(['stringValue' => $version], $attributes['telemetry.sdk.version']);
        $this->assertSame($version, $resourceSpans['scopeSpans'][0]['scope']['version']);
    }

    /** @return iterable<string, array{string, string, ?string}> the option's value, OTEL_RESOURCE_ATTRIBUTES, the service.version exported */
    public static function serviceVersions(): iterable
    {
        yield 'the option alone' => ['2026.11.3', 'deployment.environment.name=prod', '2026.11.3'];
        yield 'trimmed, as a file a deployment wrote' => [" 4176f7d1b5088a9a65dc8c72dc5236d95e3903fa\n", '', '4176f7d1b5088a9a65dc8c72dc5236d95e3903fa'];
        yield 'the variable wins' => ['2026.11.3', 'service.version=from-the-environment', 'from-the-environment'];
        yield 'an empty variable counts as none' => ['2026.11.3', 'service.version=,deployment.environment.name=prod', '2026.11.3'];
        yield 'an empty option writes nothing' => ['', 'deployment.environment.name=prod', null];
        yield 'a blank option writes nothing' => [" \n", '', null];
        yield 'an empty option leaves the variable' => ['', 'service.version=from-the-environment', 'from-the-environment'];
    }

    #[Test]
    #[DataProvider('serviceVersions')]
    public function theServiceVersionIsOnTheResourceUnlessTheEnvironmentSetsOne(string $option, string $resourceAttributes, ?string $expected): void
    {
        $client = new Client(new Psr17Factory());
        $factory = new Psr17Factory();
        $logger = new TestLogger();
        $tracer = Bootstrap::fromEnvironment($this->env(['OTEL_EXPORTER_OTLP_ENDPOINT' => 'http://collector:4318', 'OTEL_RESOURCE_ATTRIBUTES' => $resourceAttributes]))
            ->withLogger($logger)
            ->withHttpClient($client, $factory, $factory)
            ->withServiceVersion($option)
            ->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);
        $tracer->end();
        foreach ($tracer->getSpanProcessors() as $processor) {
            $processor->forceFlush();
        }

        $body = \json_decode((string) $client->getRequests()[0]->getBody(), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertIsArray($body);
        $attributes = $this->resourceAttributes($body);
        $this->assertSame($expected === null ? null : ['stringValue' => $expected], $attributes['service.version'] ?? null);
        if ($expected === \trim($option)) {
            $this->assertSame(['service.name', 'service.version'], \array_slice(\array_keys($attributes), 0, 2), 'the option writes it beside the name');
        }
        $this->assertSame([], $logger->records, 'the environment decides without a line');
    }

    #[Test]
    public function factoriesGivenWithTheClientWinOverItsOwn(): void
    {
        $sent = new Client(new Psr17Factory());
        $client = new readonly class ($sent) implements ClientInterface, RequestFactoryInterface, StreamFactoryInterface {
            public function __construct(private Client $sent)
            {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                return $this->sent->sendRequest($request);
            }

            // phpcs:ignore SlevomatCodingStandard.TypeHints.ParameterTypeHint.MissingNativeTypeHint -- PSR-17 declares $uri untyped; a type here would narrow it.
            public function createRequest(string $method, $uri): RequestInterface
            {
                throw new \LogicException('The request factory given to withHttpClient() must be used.');
            }

            public function createStream(string $content = ''): StreamInterface
            {
                throw new \LogicException('The stream factory given to withHttpClient() must be used.');
            }

            public function createStreamFromFile(string $filename, string $mode = 'r'): StreamInterface
            {
                throw new \LogicException('The stream factory given to withHttpClient() must be used.');
            }

            // phpcs:ignore SlevomatCodingStandard.TypeHints.ParameterTypeHint.MissingNativeTypeHint -- PSR-17 declares $resource untyped; a type here would narrow it.
            public function createStreamFromResource($resource): StreamInterface
            {
                throw new \LogicException('The stream factory given to withHttpClient() must be used.');
            }
        };
        $factory = new Psr17Factory();
        $tracer = Bootstrap::fromEnvironment($this->env(['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT]))
            ->withHttpClient($client, $factory, $factory)
            ->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $tracer->end();
        foreach ($tracer->getSpanProcessors() as $processor) {
            $processor->forceFlush();
        }

        $this->assertCount(1, $sent->getRequests());
    }

    /**
     * A boot whose environment the test may change after it, through $variables, and the log record exporter it built,
     * reached as a site would through Observability.
     *
     * @param array<string, string> $variables
     * @return array{Tracer, ?LogRecordExporter}
     */
    private function bootLogging(Client $client, array &$variables, ?TestLogger $logger = null): array
    {
        $factory = new Psr17Factory();
        $tracer = Bootstrap::fromEnvironment(static function (string $name) use (&$variables): ?string {
            return $variables[$name] ?? null;
        })
            ->withHttpClient($client, $factory, $factory)
            ->withLogger($logger ?? new TestLogger())
            ->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);
        $exporters = \array_values(\array_filter(Observability::get()->getLogRecordProcessors(), static fn (object $processor): bool => $processor instanceof LogRecordExporter));
        $this->assertLessThan(2, \count($exporters));

        return [$tracer, $exporters[0] ?? null];
    }

    /** One record, then the final step's flushes: the log records first, then the spans. */
    private function flushLogging(Tracer $tracer, LogRecordExporter $exporter): void
    {
        $exporter->onEmit(new LogRecord(5, Severity::Warn, 'Warning', 'Warning: x', Attributes::create(['code.line.number' => 3]), $tracer->getTraceId(), $tracer->getRootSpan()->getSpanId(), $tracer->isSampled(), 'exception'));
        $tracer->end();
        foreach ([...Observability::get()->getLogRecordProcessors(), ...$tracer->getSpanProcessors()] as $processor) {
            $processor->forceFlush();
        }
    }

    /**
     * @return array<string, array{uri: string, headers: array<string, list<string>>, body: array<string, mixed>}> each
     *                                                                                                          request
     *                                                                                                          sent, by
     *                                                                                                          signal
     */
    private function sent(Client $client): array
    {
        $sent = [];
        foreach ($client->getRequests() as $request) {
            $body = \json_decode((string) $request->getBody(), true, flags: \JSON_THROW_ON_ERROR);
            $this->assertIsArray($body);
            $signal = match (true) {
                isset($body['resourceLogs']) => 'logs',
                isset($body['resourceMetrics']) => 'metrics',
                default => 'traces',
            };
            $sent[$signal] = ['uri' => (string) $request->getUri(), 'headers' => $request->getHeaders(), 'body' => $body];
        }

        return $sent;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, array<string, mixed>>
     */
    private function resourceAttributes(array $body): array
    {
        $resource = ($body['resourceLogs'] ?? $body['resourceSpans'])[0]['resource']['attributes'];

        return \array_column($resource, 'value', 'key');
    }

    #[Test]
    public function theGenericEndpointGivesALogExporterPostingToTheLogsPathWithTheLogsHeaders(): void
    {
        $client = new Client(new Psr17Factory());
        $variables = ['OTEL_EXPORTER_OTLP_ENDPOINT' => 'http://collector:4318', 'OTEL_EXPORTER_OTLP_HEADERS' => 'X-Key=k', 'OTEL_EXPORTER_OTLP_LOGS_HEADERS' => 'X-Logs=l'];
        $logger = new TestLogger();

        [$tracer, $exporter] = $this->bootLogging($client, $variables, $logger);
        $this->assertInstanceOf(LogRecordExporter::class, $exporter);
        $this->flushLogging($tracer, $exporter);

        $sent = $this->sent($client);
        $this->assertSame(['logs', 'traces'], \array_keys($sent), 'the logs first');
        $this->assertSame('http://collector:4318/v1/logs', $sent['logs']['uri']);
        $this->assertSame(['l'], $sent['logs']['headers']['X-Logs']);
        $this->assertArrayNotHasKey('X-Key', $sent['logs']['headers']);
        $this->assertSame(['application/json'], $sent['logs']['headers']['Content-Type']);
        $this->assertSame('http://collector:4318/v1/traces', $sent['traces']['uri']);
        $this->assertSame(['k'], $sent['traces']['headers']['X-Key']);
        $records = $sent['logs']['body']['resourceLogs'][0]['scopeLogs'][0]['logRecords'];
        $this->assertSame([['stringValue' => 'Warning: x']], \array_column($records, 'body'));
        $this->assertSame([], $logger->records);
    }

    #[Test]
    public function anUnsampledRequestStillExportsItsRecords(): void
    {
        $client = new Client(new Psr17Factory());
        $variables = ['OTEL_EXPORTER_OTLP_ENDPOINT' => 'http://collector:4318', 'OTEL_TRACES_SAMPLER' => 'always_off'];

        [$tracer, $exporter] = $this->bootLogging($client, $variables);
        $this->assertInstanceOf(LogRecordExporter::class, $exporter);
        $this->flushLogging($tracer, $exporter);

        $this->assertSame(['logs'], \array_keys($this->sent($client)));
    }

    #[Test]
    public function aLogsEndpointAloneNeedsTheFactoriesToo(): void
    {
        $logger = new TestLogger();

        $tracer = Bootstrap::fromEnvironment($this->env(['OTEL_EXPORTER_OTLP_LOGS_ENDPOINT' => self::ENDPOINT]))->withLogger($logger)->withHttpClient(new Client(new Psr17Factory()))->boot();

        $this->assertNull($tracer);
        $this->assertTrue($logger->hasErrorThatContains('withHttpClient()'));
    }

    #[Test]
    public function theEnvironmentTypeIsReadAtFlushForBothSignals(): void
    {
        $client = new Client(new Psr17Factory());
        $variables = ['OTEL_EXPORTER_OTLP_ENDPOINT' => 'http://collector:4318'];

        [$tracer, $exporter] = $this->bootLogging($client, $variables);
        $this->assertInstanceOf(LogRecordExporter::class, $exporter);
        // Defined after the boot, as a wp-config.php may: the WP_ENVIRONMENT_TYPE variable here, the constant in a child
        // process (end-to-end tests).
        $variables['WP_ENVIRONMENT_TYPE'] = 'staging';
        $this->flushLogging($tracer, $exporter);

        foreach ($this->sent($client) as $signal => $request) {
            $this->assertSame(['stringValue' => 'staging'], $this->resourceAttributes($request['body'])['deployment.environment.name'] ?? null, $signal);
        }
        $this->assertCount(2, $this->sent($client));
    }

    /** @return iterable<string, array{array<string, string>, ?string}> */
    public static function environments(): iterable
    {
        yield 'none set' => [[], null];
        yield 'one of core\'s types' => [['WP_ENVIRONMENT_TYPE' => 'development'], 'development'];
        yield 'another type, ignored' => [['WP_ENVIRONMENT_TYPE' => 'qa'], null];
        yield 'an empty one, ignored' => [['WP_ENVIRONMENT_TYPE' => ''], null];
        yield 'a configured resource attribute wins' => [['WP_ENVIRONMENT_TYPE' => 'staging', 'OTEL_RESOURCE_ATTRIBUTES' => 'deployment.environment.name=eu-prod'], 'eu-prod'];
        yield 'a configured resource attribute without the type' => [['OTEL_RESOURCE_ATTRIBUTES' => 'deployment.environment.name=eu-prod'], 'eu-prod'];
    }

    /** @param array<string, string> $environment */
    #[Test]
    #[DataProvider('environments')]
    public function theEnvironmentTypeNamesTheDeploymentUnlessConfigured(array $environment, ?string $expected): void
    {
        $client = new Client(new Psr17Factory());
        $variables = $environment + ['OTEL_EXPORTER_OTLP_ENDPOINT' => 'http://collector:4318'];

        [$tracer, $exporter] = $this->bootLogging($client, $variables);
        $this->assertInstanceOf(LogRecordExporter::class, $exporter);
        $this->flushLogging($tracer, $exporter);

        $sent = $this->sent($client);
        $this->assertSame($expected, $this->resourceAttributes($sent['logs']['body'])['deployment.environment.name']['stringValue'] ?? null);
        $this->assertSame($expected, $this->resourceAttributes($sent['traces']['body'])['deployment.environment.name']['stringValue'] ?? null);
    }

    #[Test]
    public function theRequestsAttributesAreReadFromTheRootAtFlush(): void
    {
        $client = new Client(new Psr17Factory());
        $variables = ['OTEL_EXPORTER_OTLP_LOGS_ENDPOINT' => 'http://collector:4318/v1/logs'];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/checkout?step=2';

        [$tracer, $exporter] = $this->bootLogging($client, $variables);
        $this->assertInstanceOf(LogRecordExporter::class, $exporter);
        // What a namer does at the end of the request, after the record was emitted.
        $exporter->onEmit(new LogRecord(5, Severity::Warn, 'Warning', 'x', Attributes::create(['url.path' => '/mine']), $tracer->getTraceId()));
        $tracer->getRootSpan()->updateName('POST page.checkout');
        $tracer->getRootSpan()->setAttribute('http.route', '/checkout');
        $tracer->getRootSpan()->setAttribute('wp.cli.command', 'not read from a web root, but read when set');
        $tracer->end();
        $exporter->forceFlush();

        $record = $this->sent($client)['logs']['body']['resourceLogs'][0]['scopeLogs'][0]['logRecords'][0];
        $this->assertSame([
            'wp.transaction.name' => ['stringValue' => 'POST page.checkout'],
            'wp.context' => ['stringValue' => RequestContext::fromSpan($tracer->getRootSpan())->value],
            'http.request.method' => ['stringValue' => 'POST'],
            'url.path' => ['stringValue' => '/mine'],
            'http.route' => ['stringValue' => '/checkout'],
            'wp.cli.command' => ['stringValue' => 'not read from a web root, but read when set'],
        ], \array_column($record['attributes'], 'value', 'key'), 'the record\'s own url.path wins');
    }

    #[Test]
    public function aRootWithoutTheOptionalAttributesGivesTheNameAndTheContext(): void
    {
        $client = new Client(new Psr17Factory());
        $variables = ['OTEL_EXPORTER_OTLP_LOGS_ENDPOINT' => 'http://collector:4318/v1/logs'];
        unset($_SERVER['REQUEST_METHOD']);

        [$tracer, $exporter] = $this->bootLogging($client, $variables);
        $this->assertInstanceOf(LogRecordExporter::class, $exporter);
        $exporter->onEmit(new LogRecord(5, Severity::Warn, 'Warning', 'x', Attributes::create()));
        $exporter->forceFlush();

        $record = $this->sent($client)['logs']['body']['resourceLogs'][0]['scopeLogs'][0]['logRecords'][0];
        $root = $tracer->getRootSpan();
        $this->assertSame([
            'wp.transaction.name' => ['stringValue' => $root->getName()],
            'wp.context' => ['stringValue' => RequestContext::fromSpan($root)->value],
            'url.path' => ['stringValue' => $root->getAttributes()->get('url.path')],
        ], \array_column($record['attributes'], 'value', 'key'));
        $tracer->end();
    }

    /** @return iterable<string, array{0: array<string, string>, 1: int, 2: list<string>, 3?: bool}> the variables, the events on the span, the lines, a client */
    public static function exceptionSignals(): iterable
    {
        $logs = ['OTEL_EXPORTER_OTLP_LOGS_ENDPOINT' => 'http://collector:4318/v1/logs'];
        $ignored = ['[wp-observability] OTEL_SEMCONV_EXCEPTION_SIGNAL_OPT_IN=logs is ignored: no log record is exported (no logs endpoint, or OTEL_LOGS_EXPORTER=none), so the exception events stay on the spans.'];
        yield 'unset: both signals' => [$logs, 1, []];
        yield 'logs/dup' => [['OTEL_SEMCONV_EXCEPTION_SIGNAL_OPT_IN' => 'logs/dup'] + $logs, 1, []];
        yield 'logs' => [['OTEL_SEMCONV_EXCEPTION_SIGNAL_OPT_IN' => 'logs'] + $logs, 0, []];
        yield 'logs without a logs endpoint' => [['OTEL_SEMCONV_EXCEPTION_SIGNAL_OPT_IN' => 'logs'], 1, $ignored];
        yield 'logs with the logs exporter off' => [['OTEL_SEMCONV_EXCEPTION_SIGNAL_OPT_IN' => 'logs', 'OTEL_LOGS_EXPORTER' => 'none'] + $logs, 1, $ignored];
        // The line reads whether the logs have an endpoint, not whether they leave: without a client the one line is
        // the client's.
        yield 'logs with a logs endpoint, no client' => [['OTEL_SEMCONV_EXCEPTION_SIGNAL_OPT_IN' => 'logs'] + $logs, 0, ['[wp-observability] An OTLP endpoint is set but no HTTP client was given (Bootstrap::withHttpClient()); nothing will be exported.'], false];
    }

    /**
     * @param array<string, string> $variables
     * @param list<string> $warnings
     */
    #[Test]
    #[DataProvider('exceptionSignals')]
    public function theExceptionSignalReachesTheSpanConverterWhenALogsExporterStandsForTheEvents(array $variables, int $events, array $warnings, bool $hasClient = true): void
    {
        $client = new Client(new Psr17Factory());
        $logger = new TestLogger();
        $variables += ['OTEL_EXPORTER_OTLP_TRACES_ENDPOINT' => 'http://collector:4318/v1/traces'];
        if (!$hasClient) {
            $tracer = Bootstrap::fromEnvironment($this->env($variables))->withLogger($logger)->boot();
            $this->assertInstanceOf(Tracer::class, $tracer);
            $this->assertSame($warnings, \array_column($logger->records, 'message'));
            $this->assertSame([], $tracer->getSpanProcessors(), 'nothing leaves');
            $tracer->end();

            return;
        }

        [$tracer] = $this->bootLogging($client, $variables, $logger);
        $this->assertSame($warnings, \array_column($logger->records, 'message'));
        $tracer->getRootSpan()->recordException(new ExceptionData('RuntimeException', 'x'));
        $tracer->getRootSpan()->setStatus(StatusData::error('x'));
        $tracer->end();
        foreach ($tracer->getSpanProcessors() as $processor) {
            $processor->forceFlush();
        }

        $spans = $this->sent($client)['traces']['body']['resourceSpans'][0]['scopeSpans'][0]['spans'];
        $this->assertCount(1, $spans);
        $this->assertCount($events, $spans[0]['events']);
        $this->assertSame(2, $spans[0]['status']['code'], 'the status stays');
    }

    #[Test]
    public function anUnsampledTraceSendsNothing(): void
    {
        $client = new Client(new Psr17Factory());

        $this->bootExporting($client, ['OTEL_TRACES_SAMPLER' => 'always_off']);

        $this->assertSame([], $client->getRequests());
    }

    /**
     * A client keeping every request and answering each signal's path with the status given for it, 200 otherwise.
     *
     * @param array<string, int> $statuses by signal, "logs" or "traces"
     * @return ClientInterface&object{requests: list<RequestInterface>}
     */
    private function answering(array $statuses = []): ClientInterface
    {
        return new class ($statuses) implements ClientInterface {
            /** @var list<RequestInterface> */
            public array $requests = [];

            /** @param array<string, int> $statuses */
            public function __construct(private readonly array $statuses)
            {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->requests[] = $request;

                return new Response($this->statuses[\basename($request->getUri()->getPath())] ?? 200);
            }
        };
    }

    /**
     * A boot exporting both signals to ENDPOINT through the client, the PSR-3 logger of Observability::getLogger() giving
     * the records.
     *
     * @param array<string, string> $variables added to the endpoint
     * @param ?\Closure(string): bool $functionExists
     */
    private function bootSending(ClientInterface $client, array $variables, TestLogger $logger, ?\Closure $functionExists = null): Tracer
    {
        $factory = new Psr17Factory();
        $tracer = $this->bootstrap($variables + ['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT], functionExists: $functionExists)
            ->withHttpClient($client, $factory, $factory)
            ->withLogger($logger)
            ->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);

        return $tracer;
    }

    /**
     * The seam's function_exists(), saying no to every function and noting each time $name is asked for: the boot also
     * asks for the finish-request functions.
     *
     * @param list<string> $asked
     * @return \Closure(string): bool
     */
    private function askedFor(string $name, array &$asked): \Closure
    {
        return static function (string $function) use ($name, &$asked): bool {
            if ($function === $name) {
                $asked[] = $function;
            }

            return false;
        };
    }

    /**
     * The seam's function_exists(), with these functions too: the test process has no finish-request function.
     *
     * @param list<string> $functions
     * @return \Closure(string): bool
     */
    private function existing(array $functions): \Closure
    {
        return static fn (string $name): bool => \in_array($name, $functions, true) || \function_exists($name);
    }

    /**
     * What the final step does with what the boot built once the request has ended: the tracer ended, then each
     * processor flushed, the logs' first, then, when metrics run, the boot's meter collected once and given to each of
     * its exporters. Without the step's rescues: a failure fails the test. The step itself is ShutdownHandlerTest's.
     */
    private function flushAll(Tracer $tracer): void
    {
        $tracer->end();
        foreach ([...Observability::get()->getLogRecordProcessors(), ...$tracer->getSpanProcessors()] as $processor) {
            $processor->forceFlush();
        }
        $meter = $this->meter($tracer);
        if ($meter instanceof Meter) {
            $metrics = $meter->collect();
            foreach ($meter->getMetricExporters() as $exporter) {
                $exporter->export($metrics);
            }
        }
    }

    /**
     * The boot's meter, read from its SpanMetricsProcessor through a closure bound to the class: nothing exposes the
     * meter yet. Null when metrics do not run.
     */
    private function meter(Tracer $tracer): ?Meter
    {
        $processors = \array_values(\array_filter($tracer->getSpanProcessors(), static fn (object $processor): bool => $processor instanceof SpanMetricsProcessor));
        $this->assertLessThan(2, \count($processors));
        if ($processors === []) {
            return null;
        }
        $read = \Closure::bind(static fn (SpanMetricsProcessor $processor): Meter => $processor->meter, null, SpanMetricsProcessor::class);
        $this->assertInstanceOf(\Closure::class, $read);
        $this->assertInstanceOf(SpanMetricsProcessor::class, $processors[0]);

        return $read($processors[0]);
    }

    /**
     * @param list<RequestInterface> $requests
     * @return list<array{string, string, int}> each request's signal, its Content-Encoding and the items its body holds
     *                                          once decoded: records, spans or metrics
     */
    private function batches(array $requests): array
    {
        return \array_map(function (RequestInterface $request): array {
            $signal = \basename($request->getUri()->getPath());
            $encoding = $request->getHeaderLine('Content-Encoding');
            $body = (string) $request->getBody();
            $body = $encoding === 'gzip' ? \gzdecode($body) : $body;
            $this->assertIsString($body);
            $decoded = \json_decode($body, true, flags: \JSON_THROW_ON_ERROR);
            $this->assertIsArray($decoded);
            $group = match ($signal) {
                'logs' => $decoded['resourceLogs'][0]['scopeLogs'],
                'metrics' => $decoded['resourceMetrics'][0]['scopeMetrics'],
                default => $decoded['resourceSpans'][0]['scopeSpans'],
            };
            $this->assertIsArray($group);
            $items = 0;
            foreach ($group as $scope) {
                $this->assertIsArray($scope);
                $list = $scope[match ($signal) {
                    'logs' => 'logRecords',
                    'metrics' => 'metrics',
                    default => 'spans',
                }];
                $this->assertIsArray($list);
                $items += \count($list);
            }

            return [$signal, $encoding, $items];
        }, $requests);
    }

    #[Test]
    public function withoutZlibGzipIsIgnoredOnceAndBothBodiesLeavePlain(): void
    {
        $client = $this->answering();
        $logger = new TestLogger();
        $asked = [];
        $tracer = $this->bootSending($client, ['OTEL_EXPORTER_OTLP_LOGS_COMPRESSION' => 'gzip', 'OTEL_EXPORTER_OTLP_TRACES_COMPRESSION' => 'gzip'], $logger, $this->askedFor('gzencode', $asked));

        Observability::get()->getLogger()->info('order paid');
        $this->flushAll($tracer);

        $this->assertSame(['gzencode'], $asked, 'asked once for both signals');
        $this->assertSame([['logs', '', 1], ['traces', '', 1]], $this->batches($client->requests));
        $this->assertSame([[LogLevel::WARNING, '[wp-observability] OTEL_EXPORTER_OTLP_COMPRESSION=gzip (or a signal\'s own) is ignored: the zlib extension is not loaded, so the exports leave uncompressed.']], \array_map(static fn (array $record): array => [$record['level'], $record['message']], $logger->records));
    }

    #[Test]
    public function eachSignalsBatchSizeReachesItsExporter(): void
    {
        $client = $this->answering();
        $logger = new TestLogger();
        $tracer = $this->bootSending($client, ['OTEL_BSP_MAX_EXPORT_BATCH_SIZE' => '2', 'OTEL_BLRP_MAX_EXPORT_BATCH_SIZE' => '1'], $logger);

        for ($index = 0; $index < 3; ++$index) {
            Observability::get()->getLogger()->info('order paid', ['index' => $index]);
        }
        // With the root, three spans.
        $start = $tracer->getRootSpan()->getStartEpochNanos();
        Observability::get()->recordSpan('a', $start + 1, $start + 2);
        Observability::get()->recordSpan('b', $start + 1, $start + 2);
        $this->flushAll($tracer);

        $this->assertSame([['logs', '', 1], ['logs', '', 1], ['logs', '', 1], ['traces', '', 2], ['traces', '', 1]], $this->batches($client->requests));
        $this->assertSame([], $logger->records);
    }

    /** @return iterable<string, array{array<string, int>, list<string>}> the statuses by signal, how each line starts */
    public static function failedExports(): iterable
    {
        yield 'the logs' => [['logs' => 400], ['[wp-observability] 1 log record(s) lost: ']];
        yield 'the traces' => [['traces' => 400], ['[wp-observability] 1 span(s) lost: ']];
        yield 'both' => [['logs' => 400, 'traces' => 400], ['[wp-observability] 1 log record(s) lost: ', '[wp-observability] 1 span(s) lost: ']];
    }

    /**
     * A collector that refuses the export is the state of the site's surroundings, not a failure of the package: one
     * error line per signal, thrown under withRethrow() no more than without it.
     *
     * @param array<string, int> $statuses
     * @param list<string> $lines
     */
    #[Test]
    #[DataProvider('failedExports')]
    public function aFailedExportUnderRethrowIsOneErrorLinePerSignalAndNothingThrown(array $statuses, array $lines): void
    {
        $client = $this->answering($statuses);
        $logger = new TestLogger();
        $factory = new Psr17Factory();
        $tracer = $this->bootstrap(['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT])->withHttpClient($client, $factory, $factory)->withLogger($logger)->withRethrow()->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);

        Observability::get()->getLogger()->info('order paid');
        $this->flushAll($tracer);

        $this->assertCount(2, $client->requests);
        $this->assertSame(\array_fill(0, \count($lines), LogLevel::ERROR), \array_column($logger->records, 'level'));
        foreach ($lines as $index => $line) {
            $this->assertStringStartsWith($line, (string) $logger->records[$index]['message']);
            $this->assertStringContainsString(' returned HTTP 400. 1 attempt in ', (string) $logger->records[$index]['message']);
        }
    }

    /**
     * A web request keeps its records for the final step: 2,048 at most, nothing sent before, and the summary names the
     * limits of a request.
     */
    #[Test]
    public function aWebBootKeepsTheRequestsBoundsAndSendsNothingBeforeTheFinalStep(): void
    {
        $client = $this->answering();
        $logger = new TestLogger();
        $tracer = $this->bootSending($client, [], $logger);

        for ($index = 0; $index < 2049; ++$index) {
            Observability::get()->getLogger()->info('order paid', ['index' => $index]);
        }
        $this->assertSame([], $client->requests, 'nothing leaves before the final step');
        $this->flushAll($tracer);
        Observability::get()->getLogger()->reportDropped();

        $this->assertSame([['logs', '', 512], ['logs', '', 512], ['logs', '', 512], ['logs', '', 512], ['traces', '', 1]], $this->batches($client->requests));
        $this->assertSame(['[wp-observability] 1 log record(s) past the limit of 2048 records or 4194304 bytes dropped in this request.'], \array_column($logger->records, 'message'));
    }

    private const string METRICS_WITHOUT_ENDPOINT = '[wp-observability] OTEL_METRICS_EXPORTER=otlp is ignored: no valid metrics endpoint is set (OTEL_EXPORTER_OTLP_METRICS_ENDPOINT, or OTEL_EXPORTER_OTLP_ENDPOINT), so no metric is exported.';

    private const string CLIENT_WITHOUT_ENDPOINT = '[wp-observability] An HTTP client was given but no OTLP endpoint is set (OTEL_EXPORTER_OTLP_ENDPOINT, or a signal\'s own); nothing will be exported.';

    /**
     * @param list<RequestInterface> $requests
     * @return array<string, mixed> the one metrics request's body, decoded
     */
    private function metricsBody(array $requests): array
    {
        $metrics = \array_values(\array_filter($requests, static fn (RequestInterface $request): bool => \basename($request->getUri()->getPath()) === 'metrics'));
        $this->assertCount(1, $metrics);
        $body = \json_decode((string) $metrics[0]->getBody(), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertIsArray($body);

        return $body;
    }

    /** @return list<class-string> the class of each span processor, in order */
    private function spanProcessorClasses(Tracer $tracer): array
    {
        return \array_map(static fn (object $processor): string => $processor::class, $tracer->getSpanProcessors());
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function metricsOff(): iterable
    {
        $variables = [
            'OTEL_EXPORTER_OTLP_METRICS_ENDPOINT' => 'http://metrics.test:4318/v1/metrics',
            'OTEL_EXPORTER_OTLP_METRICS_HEADERS' => 'X-Metrics=m',
            'OTEL_EXPORTER_OTLP_METRICS_TIMEOUT' => '0',
            'OTEL_EXPORTER_OTLP_METRICS_COMPRESSION' => 'gzip',
            'OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE' => 'cumulative',
            'OTEL_EXPORTER_OTLP_METRICS_DEFAULT_HISTOGRAM_AGGREGATION' => 'base2_exponential_bucket_histogram',
        ];

        yield 'unset' => [[]];
        yield 'none' => [['OTEL_METRICS_EXPORTER' => 'none']];
        yield 'unset, every other metrics variable set' => [$variables];
        yield 'none, every other metrics variable set' => [['OTEL_METRICS_EXPORTER' => 'none'] + $variables];
    }

    /**
     * Unset means off: the tracer's processors are those of a boot before metrics, nothing is collected or sent for them,
     * and their other variables, valid or not, say nothing. A request method is set: a root without one records nothing.
     *
     * @param array<string, string> $variables
     */
    #[Test]
    #[DataProvider('metricsOff')]
    public function metricsOffBuildNothingSendNothingAndSayNothing(array $variables): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $client = $this->answering();
        $logger = new TestLogger();
        $asked = [];
        $tracer = $this->bootSending($client, $variables, $logger, $this->askedFor('gzencode', $asked));

        $this->assertSame([SpanExporter::class], $this->spanProcessorClasses($tracer));
        Observability::get()->getLogger()->info('order paid');
        // The site's meter is inert: even a mistake is not checked.
        Observability::get()->getMeter()->createCounter('orders.placed')->add(1);
        Observability::get()->getMeter()->createCounter('0 not a name')->add(-1);
        $this->flushAll($tracer);

        $this->assertSame([['logs', '', 1], ['traces', '', 1]], $this->batches($client->requests));
        $this->assertSame([], $asked, 'the metrics compression asks for no zlib');
        $this->assertSame([], $logger->records);
    }

    /**
     * On with an endpoint and a client: one more processor, after the span exporter; the replay of the final step sends
     * the root's histogram last, to the generic endpoint's metrics path, with the generic headers.
     */
    #[Test]
    public function metricsOnSendTheRootsDurationLastToTheMetricsPath(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $client = $this->answering();
        $logger = new TestLogger();
        $tracer = $this->bootSending($client, ['OTEL_METRICS_EXPORTER' => 'otlp', 'OTEL_EXPORTER_OTLP_HEADERS' => 'X-Key=k'], $logger);

        $this->assertSame([SpanExporter::class, SpanMetricsProcessor::class], $this->spanProcessorClasses($tracer));
        Observability::get()->getLogger()->info('order paid');
        $this->flushAll($tracer);

        $this->assertSame([['logs', '', 1], ['traces', '', 1], ['metrics', '', 1]], $this->batches($client->requests));
        $request = $client->requests[2];
        $this->assertSame(self::ENDPOINT . '/v1/metrics', (string) $request->getUri());
        $this->assertSame('k', $request->getHeaderLine('X-Key'));
        $this->assertSame('application/json', $request->getHeaderLine('Content-Type'));
        $body = $this->metricsBody($client->requests);
        $metric = $body['resourceMetrics'][0]['scopeMetrics'][0]['metrics'][0];
        $this->assertSame(['http.server.request.duration', 's'], [$metric['name'], $metric['unit']]);
        $point = $metric['histogram']['dataPoints'][0];
        $traces = \json_decode((string) $client->requests[1]->getBody(), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertIsArray($traces);
        $root = $traces['resourceSpans'][0]['scopeSpans'][0]['spans'][0];
        $this->assertSame('1', $point['count']);
        $this->assertEquals(((int) $root['endTimeUnixNano'] - (int) $root['startTimeUnixNano']) / 1e9, $point['sum'], 'the root span\'s duration');
        $attributes = \array_column($point['attributes'], 'value', 'key');
        $this->assertSame(['stringValue' => $root['name']], $attributes['wp.transaction.name']);
        $this->assertSame(['stringValue' => 'GET'], $attributes['http.request.method']);
        $this->assertSame(\array_column($root['attributes'], 'value', 'key')['wp.context'], $attributes['wp.context']);
        $this->assertSame([], $logger->records);
    }

    /**
     * The site's meter records into the boot's: its counter and its histogram leave in the metrics request, after the
     * request's own metric, created at the boot, with the attributes the rule kept and nothing of the request added.
     */
    #[Test]
    public function aSitesCounterAndHistogramLeaveAfterTheRequestsOwnMetric(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $client = $this->answering();
        $logger = new TestLogger();
        $tracer = $this->bootSending($client, ['OTEL_METRICS_EXPORTER' => 'otlp'], $logger);

        $meter = Observability::get()->getMeter();
        $meter->createCounter('orders.placed', '{order}', 'Orders placed.')->add(2, ['payment.method' => 'card', 'db.statement' => 'SELECT 1']);
        $meter->createHistogram('import.duration', 's', null, [1, 10])->record(4.5);
        $this->assertSame($meter, Observability::get()->getMeter(), 'one object per boot');
        $this->flushAll($tracer);

        $metrics = $this->metricsBody($client->requests)['resourceMetrics'][0]['scopeMetrics'][0]['metrics'];
        $this->assertSame(['http.server.request.duration', 'orders.placed', 'import.duration'], \array_column($metrics, 'name'));
        $this->assertSame(['{order}', 'Orders placed.'], [$metrics[1]['unit'], $metrics[1]['description']]);
        $point = $metrics[1]['sum']['dataPoints'][0];
        $this->assertSame('2', $point['asInt']);
        $this->assertSame([['key' => 'payment.method', 'value' => ['stringValue' => 'card']]], $point['attributes'], 'no statement, nothing of the request');
        $histogram = $metrics[2]['histogram']['dataPoints'][0];
        $this->assertSame(['1', 4.5, ['0', '1', '0']], [$histogram['count'], $histogram['sum'], $histogram['bucketCounts']]);
        $this->assertSame([], $logger->records);
    }

    /** @return iterable<string, array{array<string, string>, bool, int}> the variables, a client, the listeners on each action */
    public static function metricActionBoots(): iterable
    {
        $on = ['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT, 'OTEL_METRICS_EXPORTER' => 'otlp'];
        yield 'metrics off' => [['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT], true, 0];
        yield 'metrics on without a client' => [$on, false, 0];
        yield 'metrics on, an unsampled request' => [$on + ['OTEL_TRACES_SAMPLER' => 'always_off'], true, 1];
        yield 'metrics on' => [$on, true, 1];
    }

    /**
     * The two actions get a listener, first on each, only when the boot exports metrics, sampled trace or not.
     *
     * @param array<string, string> $variables
     */
    #[Test]
    #[DataProvider('metricActionBoots')]
    public function theMetricActionsAreListenedToOnlyWhenTheBootExportsMetrics(array $variables, bool $hasClient, int $listeners): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $bootstrap = $this->bootstrap($variables);
        if ($hasClient) {
            $factory = new Psr17Factory();
            $bootstrap->withHttpClient($this->answering(), $factory, $factory);
        }
        $before = [\count($this->callbacks('wp_observability/counter', \PHP_INT_MIN)), \count($this->callbacks('wp_observability/histogram', \PHP_INT_MIN))];

        $tracer = $bootstrap->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertSame([$before[0] + $listeners, $before[1] + $listeners], [\count($this->callbacks('wp_observability/counter', \PHP_INT_MIN)), \count($this->callbacks('wp_observability/histogram', \PHP_INT_MIN))]);
        $tracer->end();
    }

    /** The counter action records into the meter whose metrics the request sends. */
    #[Test]
    public function aCounterGivenThroughTheActionLeavesWithTheRequestsMetrics(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $client = $this->answering();
        $tracer = $this->bootSending($client, ['OTEL_METRICS_EXPORTER' => 'otlp'], new TestLogger());

        $listener = $this->registered('wp_observability/counter', \PHP_INT_MIN);
        $listener('mails.sent', 3, ['newsletter' => 'weekly']);
        $this->flushAll($tracer);

        $metrics = $this->metricsBody($client->requests)['resourceMetrics'][0]['scopeMetrics'][0]['metrics'];
        $this->assertSame(['http.server.request.duration', 'mails.sent'], \array_column($metrics, 'name'));
        $this->assertSame('3', $metrics[1]['sum']['dataPoints'][0]['asInt']);
    }

    /** The boot's meter says, through withLogger(), another definition given later; the measurement is recorded. */
    #[Test]
    public function aSiteHistogramUnderThePackagesNameWithOtherBoundariesRecordsWithOneWarning(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $client = $this->answering();
        $logger = new TestLogger();
        $tracer = $this->bootSending($client, ['OTEL_METRICS_EXPORTER' => 'otlp'], $logger);

        Observability::get()->getMeter()->createHistogram('http.server.request.duration', 's', null, [1, 2])->record(0.5, ['wp.context' => 'site']);
        $this->flushAll($tracer);

        $metrics = $this->metricsBody($client->requests)['resourceMetrics'][0]['scopeMetrics'][0]['metrics'];
        $this->assertSame(['http.server.request.duration'], \array_column($metrics, 'name'));
        $this->assertCount(2, $metrics[0]['histogram']['dataPoints'], 'the request\'s point and the site\'s, one histogram');
        $this->assertSame([LogLevel::WARNING], \array_column($logger->records, 'level'));
        $this->assertStringStartsWith('[wp-observability] Instrument "http.server.request.duration" keeps its first definition', (string) $logger->records[0]['message']);
    }

    #[Test]
    public function aSitesMistakeWithMetricsOnIsLoggedOnceAndCostsNothingElse(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $client = $this->answering();
        $logger = new TestLogger();
        $tracer = $this->bootSending($client, ['OTEL_METRICS_EXPORTER' => 'otlp'], $logger);

        Observability::get()->getMeter()->createCounter('http.server.request.duration')->add(1);
        Observability::get()->getMeter()->createCounter('orders')->add(-1);
        $this->flushAll($tracer);

        $this->assertSame(['http.server.request.duration'], \array_column($this->metricsBody($client->requests)['resourceMetrics'][0]['scopeMetrics'][0]['metrics'], 'name'));
        $this->assertCount(1, $logger->records, 'the first failure; the second is counted');
        $this->assertStringContainsString('Instrument "http.server.request.duration" already exists', (string) $logger->records[0]['message']);
    }

    /** @return iterable<string, array{array<string, string>, bool, list<string>}> the variables, whether a record is logged, the requests' signals */
    public static function unsampledMetrics(): iterable
    {
        yield 'nothing logged' => [[], false, ['metrics']];
        yield 'a record logged' => [[], true, ['logs', 'metrics']];
        yield 'the traces exporter off' => [['OTEL_TRACES_EXPORTER' => 'none'], false, ['metrics']];
    }

    /**
     * Metrics count every request: an unsampled one sends its metrics, and no traces request.
     *
     * @param array<string, string> $variables
     * @param list<string> $signals
     */
    #[Test]
    #[DataProvider('unsampledMetrics')]
    public function anUnsampledRequestSendsItsMetrics(array $variables, bool $isLogged, array $signals): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $client = $this->answering();
        $logger = new TestLogger();
        $tracer = $this->bootSending($client, $variables + ['OTEL_METRICS_EXPORTER' => 'otlp', 'OTEL_TRACES_SAMPLER' => 'always_off'], $logger);

        if ($isLogged) {
            Observability::get()->getLogger()->info('order paid');
        }
        $this->flushAll($tracer);

        $this->assertSame($signals, \array_column($this->batches($client->requests), 0));
        $this->assertSame([], $logger->records);
    }

    #[Test]
    public function aRootWithoutARequestMethodSendsNoMetrics(): void
    {
        // Another script run from the command line: a web context without a method.
        unset($_SERVER['REQUEST_METHOD']);
        $client = $this->answering();
        $logger = new TestLogger();
        $calls = [];
        [$gethostname, $getmypid] = $this->serviceInstanceSeams($calls);
        $factory = new Psr17Factory();
        $tracer = $this->bootstrap(['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT, 'OTEL_METRICS_EXPORTER' => 'otlp'], gethostname: $gethostname, getmypid: $getmypid)
            ->withHostName(false)
            ->withHttpClient($client, $factory, $factory)
            ->withLogger($logger)
            ->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);

        $this->assertSame([SpanExporter::class, SpanMetricsProcessor::class], $this->spanProcessorClasses($tracer));
        $this->flushAll($tracer);

        $this->assertSame([['traces', '', 1]], $this->batches($client->requests));
        // The identity follows the metrics of a request served over HTTP: a script, a new process at each run, has none.
        $this->assertSame(['traces' => null], $this->resourceIds($client->requests));
        $this->assertSame([], $calls, 'no identity read');
        $this->assertSame([], $logger->records);
    }

    /**
     * An outgoing call through the HTTP API, fired through the callbacks the boot registered: the arming, the start it
     * adds at PHP_INT_MAX, then the end.
     *
     * @param array{int, int} $before the callbacks on pre_http_request and http_api_debug at PHP_INT_MIN before the boot
     */
    private function call(array $before, string $url, int $code): void
    {
        $this->registered('pre_http_request', \PHP_INT_MIN, $before[0])(false);
        $this->registered('pre_http_request', \PHP_INT_MAX)(false, ['method' => 'GET'], $url);
        $this->registered('http_api_debug', \PHP_INT_MIN, $before[1])(['response' => ['code' => $code, 'message' => 'OK']], 'response', 'WpOrg\Requests\Requests', ['method' => 'GET'], $url);
    }

    /**
     * @param list<RequestInterface> $requests
     * @return array<string, mixed> the client span of the traces request, decoded
     */
    private function clientSpan(array $requests): array
    {
        $traces = \array_values(\array_filter($requests, static fn (RequestInterface $request): bool => \basename($request->getUri()->getPath()) === 'traces'));
        $this->assertCount(1, $traces);
        $body = \json_decode((string) $traces[0]->getBody(), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertIsArray($body);
        $spans = \array_values(\array_filter($body['resourceSpans'][0]['scopeSpans'][0]['spans'], static fn (array $span): bool => $span['kind'] === SpanKind::Client->value));
        $this->assertCount(1, $spans);

        return $spans[0];
    }

    /** @return iterable<string, array{array<string, string>, bool}> the variables, whether the trace is exported */
    public static function measuredCalls(): iterable
    {
        yield 'unsampled' => [['OTEL_TRACES_SAMPLER' => 'always_off'], false];
        yield 'sampled' => [[], true];
    }

    /**
     * With metrics on, a call is measured whether the trace is exported or not: the metrics request carries the
     * request's own metric, then http.client.request.duration; an exported trace also carries the span, of the same
     * duration as the point.
     *
     * @param array<string, string> $variables
     */
    #[Test]
    #[DataProvider('measuredCalls')]
    public function anOutgoingCallIsMeasuredAfterTheRequestsOwnMetric(array $variables, bool $isSampled): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $before = [\count($this->callbacks('pre_http_request', \PHP_INT_MIN)), \count($this->callbacks('http_api_debug', \PHP_INT_MIN))];
        $client = $this->answering();
        $logger = new TestLogger();
        $tracer = $this->bootSending($client, $variables + ['OTEL_METRICS_EXPORTER' => 'otlp'], $logger);
        $processor = new RecordingProcessor();
        $tracer->addSpanProcessor($processor);

        $this->call($before, 'https://api.example.com/v1/items?key=secret', 200);
        $this->flushAll($tracer);

        // An unsampled trace records no span for the call: nobody would export it.
        $clientSpans = \array_filter($processor->spans, static fn (SpanData $span): bool => $span->kind === SpanKind::Client);
        $this->assertCount($isSampled ? 1 : 0, $clientSpans);

        $this->assertSame([...($isSampled ? [['traces', '', 2]] : []), ['metrics', '', 2]], $this->batches($client->requests));
        $metrics = $this->metricsBody($client->requests)['resourceMetrics'][0]['scopeMetrics'][0]['metrics'];
        $this->assertSame(['http.server.request.duration', 'http.client.request.duration'], \array_column($metrics, 'name'));
        $this->assertSame(['s', 'Duration of HTTP client requests.', 1], [$metrics[1]['unit'], $metrics[1]['description'], $metrics[1]['histogram']['aggregationTemporality']]);
        $point = $metrics[1]['histogram']['dataPoints'][0];
        $this->assertSame('1', $point['count']);
        $this->assertSame([
            ['key' => 'http.request.method', 'value' => ['stringValue' => 'GET']],
            ['key' => 'server.address', 'value' => ['stringValue' => 'api.example.com']],
            ['key' => 'server.port', 'value' => ['intValue' => '443']],
            ['key' => 'http.response.status_code', 'value' => ['intValue' => '200']],
        ], $point['attributes']);
        if ($isSampled) {
            $span = $this->clientSpan($client->requests);
            $this->assertSame(((int) $span['endTimeUnixNano'] - (int) $span['startTimeUnixNano']) / 1e9, $point['sum'], 'the span\'s duration');
        }
        $this->assertSame([], $logger->records);
    }

    #[Test]
    public function aRequestWithoutACallSendsNoClientMetric(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $client = $this->answering();
        $logger = new TestLogger();
        $tracer = $this->bootSending($client, ['OTEL_METRICS_EXPORTER' => 'otlp', 'OTEL_TRACES_SAMPLER' => 'always_off'], $logger);

        $this->flushAll($tracer);

        $this->assertSame(['http.server.request.duration'], \array_column($this->metricsBody($client->requests)['resourceMetrics'][0]['scopeMetrics'][0]['metrics'], 'name'));
    }

    /** A script run from a shell: the span on an exported trace, no client metric, so no metrics request at all. */
    #[Test]
    public function aRootWithoutAMethodMeasuresNoCall(): void
    {
        unset($_SERVER['REQUEST_METHOD']);
        $before = [\count($this->callbacks('pre_http_request', \PHP_INT_MIN)), \count($this->callbacks('http_api_debug', \PHP_INT_MIN))];
        $client = $this->answering();
        $logger = new TestLogger();
        $tracer = $this->bootSending($client, ['OTEL_METRICS_EXPORTER' => 'otlp'], $logger);

        $this->call($before, 'https://api.example.com/', 200);
        $this->flushAll($tracer);

        $this->assertSame([['traces', '', 2]], $this->batches($client->requests));
        $this->assertSame('api.example.com', \array_column($this->clientSpan($client->requests)['attributes'], 'value', 'key')['server.address']['stringValue'] ?? null);
        $this->assertSame([], $logger->records);
    }

    private const string SQL_QUERIES_METRICS_IGNORED = '[wp-observability] Bootstrap::withSqlQueriesMetrics() is ignored: no metric is exported (it needs a metrics endpoint and an HTTP client), so db.client.operation.duration is not sent and SAVEQUERIES is not defined for it.';

    /**
     * When the switch's line is said is ContainerTest's table; here, where a boot says it: after the export's own line.
     */
    #[Test]
    public function theSwitchsLineIsSaidAfterTheExportsLine(): void
    {
        $logger = new TestLogger();

        $tracer = $this->bootstrap(['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT, 'OTEL_METRICS_EXPORTER' => 'otlp'])->withSqlQueriesMetrics()->withLogger($logger)->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertSame([
            [LogLevel::WARNING, '[wp-observability] An OTLP endpoint is set but no HTTP client was given (Bootstrap::withHttpClient()); nothing will be exported.'],
            [LogLevel::WARNING, self::SQL_QUERIES_METRICS_IGNORED],
        ], $this->messages($logger));
        $this->assertSame([], $this->defines, 'SAVEQUERIES left as the site left it');
        $tracer->end();
    }

    /** @return iterable<string, array{list<bool>, bool}> the calls of withSqlQueriesMetrics(), then whether the switch is on */
    public static function sqlQueriesMetricsCalls(): iterable
    {
        yield 'turned on' => [[true], true];
        yield 'turned on, then off' => [[true, false], false];
    }

    /**
     * The last call of withSqlQueriesMetrics() decides, on a boot that exports metrics: off, no query is measured and
     * SAVEQUERIES is not defined.
     *
     * @param list<bool> $calls
     */
    #[Test]
    #[DataProvider('sqlQueriesMetricsCalls')]
    public function theLastCallOfTheSqlSwitchDecides(array $calls, bool $isOn): void
    {
        // A request served over HTTP: the only boot whose queries the switch measures.
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $logger = new TestLogger();
        $bootstrap = $this->bootstrap(['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT, 'OTEL_METRICS_EXPORTER' => 'otlp'])->withHttpClient($this->clientWithFactories())->withLogger($logger);
        foreach ($calls as $enabled) {
            $bootstrap->withSqlQueriesMetrics($enabled);
        }
        $before = \count($this->callbacks('log_query_custom_data', \PHP_INT_MIN));

        $tracer = $bootstrap->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertCount($before + ($isOn ? 1 : 0), $this->callbacks('log_query_custom_data', \PHP_INT_MIN));
        $this->assertSame($isOn ? [['SAVEQUERIES', true]] : [], $this->defines);
        $this->assertSame([], $logger->records);
        $tracer->end();
    }

    /** @return iterable<string, array{list<bool>, bool}> the calls of withRethrow(), then whether a failure is rethrown */
    public static function rethrowCalls(): iterable
    {
        yield 'turned on' => [[true], true];
        yield 'turned on, then off' => [[true, false], false];
    }

    /**
     * The last call of withRethrow() decides: off, a boot that fails returns null and logs the failure.
     *
     * @param list<bool> $calls
     */
    #[Test]
    #[DataProvider('rethrowCalls')]
    public function theLastCallOfRethrowDecides(array $calls, bool $isRethrown): void
    {
        $logger = new TestLogger();
        $bootstrap = Bootstrap::fromEnvironment($this->env([]))->withLogger($logger)->withSqlQueriesSampleRate(2.0);
        foreach ($calls as $rethrow) {
            $bootstrap->withRethrow($rethrow);
        }
        if ($isRethrown) {
            $this->expectException(InvalidArgumentException::class);
        }

        $this->assertNull($bootstrap->boot());
        $this->assertTrue($logger->hasErrorThatContains('withSqlQueriesSampleRate()'));
    }

    /**
     * Queries logged through the callback the boot registered (never its arming, whose define() would stay for the
     * process), without a connection: other_sql, no error number.
     *
     * @param list<array{string, float}> $queries the SQL and its duration in seconds
     */
    private function logQueries(int $before, array $queries): void
    {
        $query = $this->registered('log_query_custom_data', \PHP_INT_MIN, $before);
        $wpdb = $GLOBALS['wpdb'] ?? null;
        unset($GLOBALS['wpdb']);
        try {
            foreach ($queries as [$sql, $seconds]) {
                // log_query_custom_data's arguments: the custom data, the query, its duration in seconds.
                $query([], $sql, $seconds);
            }
        } finally {
            if ($wpdb !== null) {
                $GLOBALS['wpdb'] = $wpdb;
            }
        }
    }

    /**
     * What the root counters write at the end of shutdown, among them each type's dropped spans; without WordPress's
     * own counters, which under the Mantle bootstrap the real connection and cache would add to the request's metrics.
     */
    private function writeRootCounters(int $shutdown): void
    {
        $globals = \array_intersect_key($GLOBALS, ['wpdb' => true, 'wp_object_cache' => true]);
        unset($GLOBALS['wpdb'], $GLOBALS['wp_object_cache']);
        try {
            $this->registered('shutdown', \PHP_INT_MIN, $shutdown + 1)();
            $this->registered('shutdown', \PHP_INT_MAX)();
        } finally {
            foreach ($globals as $name => $value) {
                $GLOBALS[$name] = $value;
            }
        }
    }

    /**
     * @param list<RequestInterface> $requests
     * @return list<array<string, mixed>> the metrics of the one metrics request
     */
    private function metricsOf(array $requests): array
    {
        $metrics = $this->metricsBody($requests)['resourceMetrics'][0]['scopeMetrics'][0]['metrics'];
        $this->assertIsArray($metrics);

        return $metrics;
    }

    /**
     * @param list<RequestInterface> $requests
     * @return list<array<string, mixed>> the spans of the one traces request carrying db.system.name
     */
    private function sqlSpans(array $requests): array
    {
        $traces = \array_values(\array_filter($requests, static fn (RequestInterface $request): bool => \basename($request->getUri()->getPath()) === 'traces'));
        $this->assertCount(1, $traces);
        $body = \json_decode((string) $traces[0]->getBody(), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertIsArray($body);

        return \array_values(\array_filter($body['resourceSpans'][0]['scopeSpans'][0]['spans'], static fn (array $span): bool => \in_array('db.system.name', \array_column($span['attributes'], 'key'), true)));
    }

    /** @return iterable<string, array{array<string, string>, bool}> the variables, whether the boot makes an outgoing call too */
    public static function measuredQueries(): iterable
    {
        yield 'unsampled' => [['OTEL_TRACES_SAMPLER' => 'always_off'], false];
        yield 'unsampled, with an outgoing call' => [['OTEL_TRACES_SAMPLER' => 'always_off'], true];
        // The default SQL rate: the draw fails.
        yield 'sampled, not drawn for SQL' => [[], false];
        yield 'sampled, not drawn for SQL, with an outgoing call' => [[], true];
    }

    /**
     * With the switch, every query is measured whether the trace is exported or not, and no span is recorded where the
     * draw gave none: a spans limit of zero would count each one refused on the root. The metrics request carries the
     * request's own metrics, the outgoing call's when there is one, then db.client.operation.duration.
     *
     * @param array<string, string> $variables
     */
    #[Test]
    #[DataProvider('measuredQueries')]
    public function aQueryIsMeasuredWithoutASpanWhereTheDrawGaveNone(array $variables, bool $hasCall): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $before = \count($this->callbacks('log_query_custom_data', \PHP_INT_MIN));
        $http = [\count($this->callbacks('pre_http_request', \PHP_INT_MIN)), \count($this->callbacks('http_api_debug', \PHP_INT_MIN))];
        $shutdown = \count($this->callbacks('shutdown', \PHP_INT_MIN));
        $client = $this->answering();
        $logger = new TestLogger();
        $factory = new Psr17Factory();
        // A millisecond of CPU time between the two readings, whatever the machine does: its histogram is always sent.
        $getrusage = $this->getrusage(
            ['ru_utime.tv_sec' => 0, 'ru_utime.tv_usec' => 0, 'ru_stime.tv_sec' => 0, 'ru_stime.tv_usec' => 0],
            ['ru_utime.tv_sec' => 0, 'ru_utime.tv_usec' => 1_000, 'ru_stime.tv_sec' => 0, 'ru_stime.tv_usec' => 0],
        );
        $tracer = $this->bootstrap($variables + ['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT, 'OTEL_METRICS_EXPORTER' => 'otlp'], getrusage: $getrusage, isThreadSafe: false)
            ->withHttpClient($client, $factory, $factory)
            ->withLogger($logger)
            ->withSpansLimit(0)
            ->withSqlQueriesMetrics()
            ->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);
        $processor = new RecordingProcessor();
        $tracer->addSpanProcessor($processor);

        if ($hasCall) {
            $this->call($http, 'https://api.example.com/', 200);
        }
        $this->logQueries($before, [["SELECT * FROM wp_options WHERE option_name = 'a'", 0.001], ["SELECT * FROM wp_options WHERE option_name = 'b'", 0.002], ['SELECT ID FROM wp_posts', 0.004]]);
        $this->writeRootCounters($shutdown);
        $this->flushAll($tracer);

        $this->assertSame([], \array_values(\array_filter($processor->spans, static fn (SpanData $span): bool => $span->attributes->has('db.system.name'))), 'no SQL span recorded');
        $this->assertNull($tracer->getRootSpan()->getAttributes()->get('wp.db.dropped_spans_count'), 'nothing refused: nothing asked');
        $metrics = $this->metricsOf($client->requests);
        $this->assertSame(['http.server.request.duration', 'php.memory.peak', 'php.cpu.time', ...($hasCall ? ['http.client.request.duration'] : []), 'db.client.operation.duration'], \array_column($metrics, 'name'));
        $sql = \end($metrics);
        $this->assertSame(['s', 'Duration of database client operations.', 1], [$sql['unit'], $sql['description'], $sql['histogram']['aggregationTemporality']]);
        $this->assertSame([0.001, 0.0025, 0.005, 0.01, 0.025, 0.05, 0.1, 0.25, 0.5, 1, 2.5, 5, 10], $sql['histogram']['dataPoints'][0]['explicitBounds']);
        $this->assertSame(
            [['2', ['db.system.name' => ['stringValue' => 'other_sql'], 'db.query.summary' => ['stringValue' => 'SELECT wp_options'], 'db.operation.name' => ['stringValue' => 'SELECT'], 'db.collection.name' => ['stringValue' => 'wp_options']]], ['1', ['db.system.name' => ['stringValue' => 'other_sql'], 'db.query.summary' => ['stringValue' => 'SELECT wp_posts'], 'db.operation.name' => ['stringValue' => 'SELECT'], 'db.collection.name' => ['stringValue' => 'wp_posts']]]],
            \array_map(static fn (array $point): array => [$point['count'], \array_column($point['attributes'], 'value', 'key')], $sql['histogram']['dataPoints']),
        );
        if ($variables === []) {
            $this->assertSame([], $this->sqlSpans($client->requests), 'the traces body holds no SQL span');
        }
        $this->assertSame([], $logger->records);
    }

    /**
     * Drawn for SQL and switched on: the spans and the points of one reading, the sum of each point the duration of its
     * span to the nanosecond.
     */
    #[Test]
    public function aQueryDrawnForItsSpanIsMeasuredWithItsSpansDuration(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $before = \count($this->callbacks('log_query_custom_data', \PHP_INT_MIN));
        $client = $this->answering();
        $logger = new TestLogger();
        $factory = new Psr17Factory();
        $tracer = $this->bootstrap(['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT, 'OTEL_METRICS_EXPORTER' => 'otlp'])
            ->withHttpClient($client, $factory, $factory)
            ->withLogger($logger)
            ->withSqlQueriesSampleRate(1.0)
            ->withSqlQueriesMetrics()
            ->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);

        $this->logQueries($before, [['SELECT ID FROM wp_posts', 0.0012345], ['SELECT ID FROM wp_users', 0.0067891]]);
        $this->flushAll($tracer);

        $spans = [];
        foreach ($this->sqlSpans($client->requests) as $span) {
            $spans[$span['name']] = ((int) $span['endTimeUnixNano'] - (int) $span['startTimeUnixNano']) / 1e9;
        }
        $metrics = $this->metricsOf($client->requests);
        $this->assertSame(['http.server.request.duration', 'db.client.operation.duration'], \array_column($metrics, 'name'));
        $points = [];
        foreach ($metrics[1]['histogram']['dataPoints'] as $point) {
            $points[\array_column($point['attributes'], 'value', 'key')['db.query.summary']['stringValue']] = $point['sum'];
        }
        \ksort($spans);
        \ksort($points);
        $this->assertSame(['SELECT wp_posts' => 0.0012345, 'SELECT wp_users' => 0.0067891], $spans);
        $this->assertSame($spans, $points);
        $this->assertSame([], $logger->records);
    }

    /** With the switch off, a trace drawn for SQL carries its spans and no SQL metric is sent. */
    #[Test]
    public function withoutTheSwitchADrawnTraceHasItsSpansAndNoSqlMetric(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $before = \count($this->callbacks('log_query_custom_data', \PHP_INT_MIN));
        $client = $this->answering();
        $logger = new TestLogger();
        $factory = new Psr17Factory();
        $tracer = $this->bootstrap(['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT, 'OTEL_METRICS_EXPORTER' => 'otlp'])
            ->withHttpClient($client, $factory, $factory)
            ->withLogger($logger)
            ->withSqlQueriesSampleRate(1.0)
            ->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);

        $this->logQueries($before, [['SELECT ID FROM wp_posts', 0.001], ['SELECT ID FROM wp_users', 0.002]]);
        $this->flushAll($tracer);

        $this->assertSame(['SELECT wp_posts', 'SELECT wp_users'], \array_column($this->sqlSpans($client->requests), 'name'));
        $this->assertSame(['http.server.request.duration'], \array_column($this->metricsOf($client->requests), 'name'));
        $this->assertSame([], $logger->records);
    }

    /** A script run from a shell, drawn for SQL with the switch: its SQL spans, no metric, so no metrics request, no line. */
    #[Test]
    public function aRootWithoutAMethodDrawnForSqlHasItsSpansAndNoMetric(): void
    {
        unset($_SERVER['REQUEST_METHOD']);
        $before = \count($this->callbacks('log_query_custom_data', \PHP_INT_MIN));
        $client = $this->answering();
        $logger = new TestLogger();
        $factory = new Psr17Factory();
        $tracer = $this->bootstrap(['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT, 'OTEL_METRICS_EXPORTER' => 'otlp'])
            ->withHttpClient($client, $factory, $factory)
            ->withLogger($logger)
            ->withSqlQueriesSampleRate(1.0)
            ->withSqlQueriesMetrics()
            ->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);

        $this->logQueries($before, [['SELECT ID FROM wp_posts', 0.001]]);
        $this->flushAll($tracer);

        $this->assertSame([['traces', '', 2]], $this->batches($client->requests));
        $this->assertSame(['SELECT wp_posts'], \array_column($this->sqlSpans($client->requests), 'name'));
        $this->assertSame([], $logger->records);
    }

    #[Test]
    public function theMetricsOwnEndpointAndHeadersReachTheirRequestOnly(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $client = $this->answering();
        $logger = new TestLogger();
        $tracer = $this->bootSending($client, [
            'OTEL_METRICS_EXPORTER' => 'otlp',
            'OTEL_EXPORTER_OTLP_HEADERS' => 'X-Key=k',
            'OTEL_EXPORTER_OTLP_METRICS_ENDPOINT' => 'http://metrics.test:4318/custom',
            'OTEL_EXPORTER_OTLP_METRICS_HEADERS' => 'X-Metrics=m',
        ], $logger);

        Observability::get()->getLogger()->info('order paid');
        $this->flushAll($tracer);

        $this->assertSame(
            [
                [self::ENDPOINT . '/v1/logs', 'k', ''],
                [self::ENDPOINT . '/v1/traces', 'k', ''],
                ['http://metrics.test:4318/custom', '', 'm'],
            ],
            \array_map(static fn (RequestInterface $request): array => [(string) $request->getUri(), $request->getHeaderLine('X-Key'), $request->getHeaderLine('X-Metrics')], $client->requests),
        );
        $this->assertSame([], $logger->records);
    }

    /** @return iterable<string, array{?string, list<string>, bool, int}> the request method, the finish functions, withFastcgiFinishRequest(), the retries */
    public static function scriptRetries(): iterable
    {
        yield 'a script run from a shell' => [null, [], true, PsrTransport::DEFAULT_MAX_RETRIES];
        yield 'a script that sets a request method itself' => ['GET', [], true, 0];
        yield 'a web request handed over' => ['GET', ['fastcgi_finish_request'], true, PsrTransport::DEFAULT_MAX_RETRIES];
        yield 'a web request, PHP-FPM, the finish call turned off' => ['GET', ['fastcgi_finish_request'], false, 0];
    }

    /**
     * The retry rule's three facts as the boot reads them, its verdict reaching every signal's transport alike: no
     * visitor waits for a script run from a shell, nor for a web request whose response is handed over. The rule itself
     * is ExporterOptionsTest's.
     *
     * @param list<string> $functions
     */
    #[Test]
    #[DataProvider('scriptRetries')]
    public function aScriptRunFromAShellRetriesItsSends(?string $method, array $functions, bool $finish, int $retries): void
    {
        unset($_SERVER['REQUEST_METHOD']);
        if ($method !== null) {
            $_SERVER['REQUEST_METHOD'] = $method;
        }
        $factory = new Psr17Factory();
        $tracer = $this->bootstrap(['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT, 'OTEL_METRICS_EXPORTER' => 'otlp'], functionExists: $this->existing($functions))
            ->withHttpClient($this->answering(), $factory, $factory)
            ->withFastcgiFinishRequest($finish)
            ->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);

        $meter = $this->meter($tracer);
        $this->assertInstanceOf(Meter::class, $meter);
        $exporters = [...Observability::get()->getLogRecordProcessors(), $tracer->getSpanProcessors()[0], ...$meter->getMetricExporters()];
        $this->assertCount(3, $exporters);
        foreach ($exporters as $exporter) {
            $transport = (fn (): mixed => $this->transport)->call($exporter);
            $this->assertSame($retries, (fn (): mixed => $this->maxRetries)->call($transport), $exporter::class);
        }
        $tracer->end();
    }

    /**
     * A line of Configuration, then ExporterOptions' line for metrics asked for without a valid endpoint, said once. No
     * metric leaves, so the identity that follows them stays off: nothing is read for it, and the traces that leave
     * carry none. The other half-configured cases are ExporterOptionsTest's.
     */
    #[Test]
    public function aHalfConfiguredMetricsExportIsSaidOnce(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $logger = new TestLogger();
        $calls = [];
        [$gethostname, $getmypid] = $this->serviceInstanceSeams($calls);
        $answering = $this->answering();
        $factory = new Psr17Factory();
        $variables = ['OTEL_METRICS_EXPORTER' => 'otlp', 'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT' => self::ENDPOINT . '/v1/traces', 'OTEL_EXPORTER_OTLP_METRICS_ENDPOINT' => 'collector:4318'];

        $tracer = $this->bootstrap($variables, gethostname: $gethostname, getmypid: $getmypid)->withHostName(false)->withLogger($logger)->withHttpClient($answering, $factory, $factory)->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertSame([
            [LogLevel::WARNING, '[wp-observability] OTEL_EXPORTER_OTLP_METRICS_ENDPOINT is not an absolute http or https URL with a host; no endpoint is taken from it.'],
            [LogLevel::WARNING, self::METRICS_WITHOUT_ENDPOINT],
        ], $this->messages($logger));
        $this->assertSame([SpanExporter::class], $this->spanProcessorClasses($tracer));
        $this->assertSame([], Observability::get()->getLogRecordProcessors());
        $this->flushAll($tracer);
        $this->assertSame([], $calls, 'no identity read');
        $this->assertSame(['traces' => null], $this->resourceIds($answering->requests));
    }

    /**
     * The same case on a host that disables gethostname() and getmypid(): the identity is not on, so no line says the
     * metrics of concurrent workers share one series.
     */
    #[Test]
    public function aHalfConfiguredMetricsExportSaysNothingOfAnUnreadableIdentity(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $logger = new TestLogger();
        $functionExists = static fn (string $name): bool => !\in_array($name, ['gethostname', 'getmypid'], true) && \function_exists($name);
        $factory = new Psr17Factory();

        $tracer = $this->bootstrap(['OTEL_METRICS_EXPORTER' => 'otlp', 'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT' => self::ENDPOINT . '/v1/traces'], functionExists: $functionExists)
            ->withLogger($logger)
            ->withHttpClient($this->answering(), $factory, $factory)
            ->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertSame([[LogLevel::WARNING, self::METRICS_WITHOUT_ENDPOINT]], $this->messages($logger));
        $this->assertSame([SpanExporter::class], $this->spanProcessorClasses($tracer));
        $tracer->end();
    }

    #[Test]
    public function anUnsupportedMetricsExporterIsConfigurationsWarningAndBuildsNothing(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $client = $this->answering();
        $logger = new TestLogger();
        $calls = [];
        [$gethostname, $getmypid] = $this->serviceInstanceSeams($calls);
        $factory = new Psr17Factory();
        $tracer = $this->bootstrap(['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT, 'OTEL_METRICS_EXPORTER' => 'prometheus'], gethostname: $gethostname, getmypid: $getmypid)
            ->withHostName(false)
            ->withHttpClient($client, $factory, $factory)
            ->withLogger($logger)
            ->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);

        $this->assertSame([SpanExporter::class], $this->spanProcessorClasses($tracer));
        $this->flushAll($tracer);

        $this->assertSame([['traces', '', 1]], $this->batches($client->requests));
        $this->assertSame(['traces' => null], $this->resourceIds($client->requests));
        $this->assertSame([], $calls, 'no identity read');
        $this->assertSame([[LogLevel::WARNING, '[wp-observability] OTEL_METRICS_EXPORTER: "prometheus" is not supported (expected one of otlp, none), using none.']], $this->messages($logger));
    }

    #[Test]
    public function aDisabledSdkBuildsNoMetricsEither(): void
    {
        $logger = new TestLogger();

        $tracer = Bootstrap::fromEnvironment($this->env(['OTEL_SDK_DISABLED' => 'true', 'OTEL_METRICS_EXPORTER' => 'otlp', 'OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT]))
            ->withLogger($logger)
            ->withHttpClient($this->answering())
            ->boot();

        $this->assertNull($tracer);
        $this->assertSame([], $logger->records);
    }

    #[Test]
    public function theServerTimingProcessorComesAfterTheMetricsProcessor(): void
    {
        $factory = new Psr17Factory();

        $tracer = $this->bootstrap(['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT, 'OTEL_METRICS_EXPORTER' => 'otlp'])->withHttpClient($this->answering(), $factory, $factory)->withServerTiming()->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertSame([SpanExporter::class, SpanMetricsProcessor::class, ServerTimingProcessor::class], $this->spanProcessorClasses($tracer));
        $tracer->end();
    }

    /**
     * The deadline the final step starts is the boot's one, which the metrics' transport shares with the two others:
     * whatever the first sends spend, the metrics' send counts from the same instant. Read through closures bound to the
     * exporters and to the transport, which expose neither.
     */
    #[Test]
    public function theThreeTransportsShareTheBootsDeadline(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $tracer = $this->bootSending($this->answering(), ['OTEL_METRICS_EXPORTER' => 'otlp'], new TestLogger());
        $meter = $this->meter($tracer);
        $this->assertInstanceOf(Meter::class, $meter);
        $exporters = [...Observability::get()->getLogRecordProcessors(), $tracer->getSpanProcessors()[0], ...$meter->getMetricExporters()];
        $this->assertSame([LogRecordExporter::class, SpanExporter::class, MetricExporter::class], \array_map(static fn (object $exporter): string => $exporter::class, $exporters));

        $deadlines = [];
        foreach ($exporters as $exporter) {
            $transport = (fn (): mixed => $this->transport)->call($exporter);
            $this->assertInstanceOf(PsrTransport::class, $transport);
            $deadline = (fn (): mixed => $this->deadline)->call($transport);
            $this->assertInstanceOf(Deadline::class, $deadline);
            $deadlines[] = $deadline;
        }

        $this->assertSame($deadlines[0], $deadlines[1]);
        $this->assertSame($deadlines[0], $deadlines[2]);
        $this->assertFalse($deadlines[0]->hasStarted(), 'the final step starts it');
        $tracer->end();
    }

    #[Test]
    public function theServiceInstanceIsOnTheMetricsResourceToo(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $calls = [];
        [$gethostname, $getmypid] = $this->serviceInstanceSeams($calls);
        $logger = new TestLogger();

        $ids = $this->bootServiceInstance(static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap->withServiceInstance(), $logger, ['OTEL_METRICS_EXPORTER' => 'otlp'], gethostname: $gethostname, getmypid: $getmypid);

        $this->assertSame(['logs' => self::SERVICE_INSTANCE_ID, 'traces' => self::SERVICE_INSTANCE_ID, 'metrics' => self::SERVICE_INSTANCE_ID], $ids);
        $this->assertSame(['gethostname', 'getmypid'], $calls, 'read once for the three signals');
        $this->assertSame([], $logger->records);
    }

    /** A receiver refusing the metrics is one error line, thrown under withRethrow() no more than the two others. */
    #[Test]
    public function aFailedMetricsExportUnderRethrowIsOneErrorLineAndNothingThrown(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $client = $this->answering(['metrics' => 400]);
        $logger = new TestLogger();
        $factory = new Psr17Factory();
        $tracer = $this->bootstrap(['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT, 'OTEL_METRICS_EXPORTER' => 'otlp'])->withHttpClient($client, $factory, $factory)->withLogger($logger)->withRethrow()->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);

        $this->flushAll($tracer);

        $this->assertSame([['traces', '', 1], ['metrics', '', 1]], $this->batches($client->requests));
        $this->assertSame([
            [LogLevel::ERROR, '[wp-observability] 1 data point(s) lost: OTLP export to ' . self::ENDPOINT . '/v1/metrics returned HTTP 400. 1 attempt in %d ms.'],
        ], \array_map(static fn (array $record): array => [$record['level'], (string) \preg_replace('#in \d+ ms#', 'in %d ms', (string) $record['message'])], $logger->records));
    }

    /** @return iterable<string, array{string, string, string, ?string}> */
    public static function methods(): iterable
    {
        yield 'a known method' => ['POST', 'POST', 'POST', null];
        // Semconv requires method_original whenever the reported value differs from what the client sent.
        yield 'a known method in another case is canonicalised' => ['post', 'POST', 'POST', 'post'];
        yield 'an unknown method' => ['BREW', 'HTTP', '_OTHER', 'BREW'];
        yield 'an unknown method keeps its case in method_original' => ['brew', 'HTTP', '_OTHER', 'brew'];
    }

    #[Test]
    #[DataProvider('methods')]
    public function theMethodNamesTheRootSpanTheSemconvWay(string $sent, string $name, string $method, ?string $original): void
    {
        $_SERVER['REQUEST_METHOD'] = $sent;

        $tracer = Bootstrap::fromEnvironment($this->env([]))->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $root = $tracer->getRootSpan();
        $this->assertSame($name, $root->getName());
        $this->assertSame($method, $root->getAttributes()->get('http.request.method'));
        $this->assertSame($original, $root->getAttributes()->get('http.request.method_original'));
        $tracer->end();
    }

    #[Test]
    public function withoutAMethodTheRootSpanIsNamedAfterTheContext(): void
    {
        unset($_SERVER['REQUEST_METHOD']);

        $tracer = Bootstrap::fromEnvironment($this->env([]))->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $root = $tracer->getRootSpan();
        $this->assertSame($root->getAttributes()->get('wp.context'), $root->getName());
        $this->assertFalse($root->getAttributes()->has('http.request.method'));
        $tracer->end();
    }

    #[Test]
    public function theRootSpanStartsAtRequestTimeFloat(): void
    {
        $_SERVER['REQUEST_TIME_FLOAT'] = 1_700_000_000.5; // exactly representable once in nanoseconds

        $tracer = Bootstrap::fromEnvironment($this->env([]))->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertSame(1_700_000_000_500_000_000, $tracer->getRootSpan()->getStartEpochNanos());
        $tracer->end();
    }

    /** @return iterable<string, array{float, int}> */
    public static function requestTimes(): iterable
    {
        // At today's epoch the product is above 2**53 and already integral; only a small value shows the
        // rounding. 1.0000000006 * 1e9 is 1000000000.6000000238 and 1.0000000004 * 1e9 is 1000000000.4.
        yield 'a fraction above one half rounds up' => [1.0000000006, 1_000_000_001];
        yield 'a fraction below one half rounds down' => [1.0000000004, 1_000_000_000];
    }

    #[Test]
    #[DataProvider('requestTimes')]
    public function requestTimeFloatIsRoundedToTheNearestNanosecond(float $requestTime, int $nanoseconds): void
    {
        $_SERVER['REQUEST_TIME_FLOAT'] = $requestTime;

        $tracer = Bootstrap::fromEnvironment($this->env([]))->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertSame($nanoseconds, $tracer->getRootSpan()->getStartEpochNanos());
        $tracer->end();
    }

    #[Test]
    public function theRootSpanCarriesTheRequestAttributes(): void
    {
        $_SERVER['HTTP_HOST'] = 'Shop.test:8443';
        $_SERVER['HTTPS'] = 'on';
        $_SERVER['REQUEST_URI'] = '/hello-world/?x=1';

        $tracer = Bootstrap::fromEnvironment($this->env([]))->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $attributes = $tracer->getRootSpan()->getAttributes();
        $this->assertSame('/hello-world/', $attributes->get('url.path'));
        $this->assertSame('https', $attributes->get('url.scheme'));
        $this->assertSame('shop.test', $attributes->get('server.address'));
        $this->assertSame(8443, $attributes->get('server.port'));
        $tracer->end();
    }

    /** The $_SERVER of a request served over HTTP from a proxied visitor, every header the tests below may capture. */
    private function setVisitorRequest(): void
    {
        // Whole: under the Mantle bootstrap $_SERVER holds a port and the headers of its own requests.
        $_SERVER = [
            'REQUEST_METHOD' => 'POST',
            'HTTP_HOST' => 'shop.test',
            'REQUEST_URI' => '/checkout/',
            'SCRIPT_NAME' => '/index.php',
            'REMOTE_ADDR' => '203.0.113.7',
            'HTTP_USER_AGENT' => 'Mozilla/5.0 Firefox/133.0',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.1, 10.0.0.1',
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            'HTTP_AUTHORIZATION' => 'Bearer planted-secret-4f7a',
            'HTTP_REFERER' => 'https://shop.test/cart/?coupon=planted-secret-4f7a',
        ];
    }

    /**
     * @param array<string, string> $variables
     * @return array<string, mixed> the root's attributes
     */
    private function bootRoot(array $variables, ?bool $clientAddress = null): array
    {
        $bootstrap = Bootstrap::fromEnvironment($this->env($variables));
        if ($clientAddress !== null) {
            $bootstrap->withClientAddress($clientAddress);
        }
        $tracer = $bootstrap->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);
        $attributes = $tracer->getRootSpan()->getAttributes()->toArray();
        $tracer->end();
        // A second boot in the same test.
        Observability::set(null);

        return $attributes;
    }

    #[Test]
    public function withNothingOnTheRootKeepsItsKeysAndGainsTheUserAgent(): void
    {
        $this->setVisitorRequest();
        unset($_SERVER['HTTP_USER_AGENT']);

        $this->assertSame(['url.path', 'url.scheme', 'wp.context', 'http.request.method', 'server.address'], \array_keys($this->bootRoot([])));

        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 Firefox/133.0';
        $this->assertSame(['url.path', 'url.scheme', 'wp.context', 'http.request.method', 'user_agent.original', 'server.address'], \array_keys($this->bootRoot([])));
    }

    /** @return iterable<string, array{array<string, string>, ?bool, array<string, mixed>}> */
    public static function requestData(): iterable
    {
        $headers = ['OTEL_INSTRUMENTATION_HTTP_SERVER_CAPTURE_REQUEST_HEADERS' => 'x-forwarded-for,content-type,authorization,referer,accept'];
        $captured = [
            'http.request.header.x-forwarded-for' => ['198.51.100.1, 10.0.0.1'],
            'http.request.header.content-type' => ['application/x-www-form-urlencoded'],
            'http.request.header.authorization' => ['REDACTED'],
            'http.request.header.referer' => ['https://shop.test/cart/?coupon=REDACTED'],
        ];
        yield 'the user agent alone, always' => [[], null, ['user_agent.original' => 'Mozilla/5.0 Firefox/133.0']];
        yield 'the address turned off' => [[], false, ['user_agent.original' => 'Mozilla/5.0 Firefox/133.0']];
        yield 'the address' => [[], true, ['client.address' => '203.0.113.7', 'user_agent.original' => 'Mozilla/5.0 Firefox/133.0']];
        yield 'the headers' => [$headers, null, ['user_agent.original' => 'Mozilla/5.0 Firefox/133.0', ...$captured]];
        yield 'all three' => [$headers, true, ['client.address' => '203.0.113.7', 'user_agent.original' => 'Mozilla/5.0 Firefox/133.0', ...$captured]];
    }

    /**
     * @param array<string, string> $variables
     * @param array<string, mixed> $expected
     */
    #[Test]
    #[DataProvider('requestData')]
    public function theRootCarriesWhoAsked(array $variables, ?bool $clientAddress, array $expected): void
    {
        $this->setVisitorRequest();

        $attributes = $this->bootRoot($variables, $clientAddress);

        $this->assertSame($expected, \array_diff_key($attributes, \array_flip(['url.path', 'url.scheme', 'wp.context', 'http.request.method', 'server.address'])));
        $this->assertStringNotContainsString('planted-secret-4f7a', \serialize($attributes));
    }

    #[Test]
    public function anUnsampledRootCarriesThemToo(): void
    {
        $this->setVisitorRequest();

        $attributes = $this->bootRoot(['OTEL_TRACES_SAMPLER' => 'always_off', 'OTEL_INSTRUMENTATION_HTTP_SERVER_CAPTURE_REQUEST_HEADERS' => 'x-forwarded-for'], true);

        $this->assertSame('203.0.113.7', $attributes['client.address'] ?? null);
        $this->assertSame(['198.51.100.1, 10.0.0.1'], $attributes['http.request.header.x-forwarded-for'] ?? null);
    }

    /** @return iterable<string, array{mixed}> */
    public static function hostileRemoteAddresses(): iterable
    {
        yield 'a forwarded list' => ['198.51.100.1, 10.0.0.1'];
        yield 'a socket path' => ['/run/php/php-fpm.sock'];
        yield 'an array' => [['203.0.113.7']];
        yield 'text' => ['<script>'];
    }

    #[Test]
    #[DataProvider('hostileRemoteAddresses')]
    public function aRemoteAddrThatIsNoAddressWritesNone(mixed $address): void
    {
        $this->setVisitorRequest();
        $_SERVER['REMOTE_ADDR'] = $address;

        $this->assertArrayNotHasKey('client.address', $this->bootRoot([], true));
    }

    #[Test]
    public function aLongUserAgentIsCutOnACharacterBoundary(): void
    {
        $this->setVisitorRequest();
        $_SERVER['HTTP_USER_AGENT'] = \str_repeat('a', 1999) . "\u{20AC}" . \str_repeat('b', 100_000);

        $this->assertSame(\str_repeat('a', 1999), $this->bootRoot([])['user_agent.original'] ?? null);
    }

    #[Test]
    public function aScriptRunFromAShellGetsNoneOfThem(): void
    {
        // A shell's $_SERVER holds its environment: HTTP_PROXY there is no header, and no request has an address.
        $_SERVER = ['SCRIPT_NAME' => 'bin/script.php', 'HTTP_PROXY' => 'http://proxy.test:3128', 'HTTP_USER_AGENT' => 'set-by-the-shell', 'REMOTE_ADDR' => '127.0.0.1'];

        $attributes = $this->bootRoot(['OTEL_INSTRUMENTATION_HTTP_SERVER_CAPTURE_REQUEST_HEADERS' => 'proxy'], true);

        $this->assertArrayNotHasKey('http.request.method', $attributes);
        $this->assertArrayNotHasKey('client.address', $attributes);
        $this->assertArrayNotHasKey('user_agent.original', $attributes);
        $this->assertArrayNotHasKey('http.request.header.proxy', $attributes);
    }

    #[Test]
    public function aWpCliRunCarriesNoneOfThemWithEverythingOn(): void
    {
        // What WP-CLI's own wp-cli.php fakes, and a header listed.
        $_SERVER = ['REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'WP CLI 2.12.0', 'HTTP_X_FORWARDED_FOR' => '198.51.100.1', 'SERVER_NAME' => 'shop.test'];
        $bootstrap = $this->bootstrap(['OTEL_INSTRUMENTATION_HTTP_SERVER_CAPTURE_REQUEST_HEADERS' => 'x-forwarded-for'], constants: $this->wpCliConstants())->withClientAddress();

        $attributes = $this->rootAttributes($bootstrap);

        $this->assertSame([RequestContext::ATTRIBUTE, 'process.pid', 'server.address'], \array_keys($attributes));
    }

    #[Test]
    public function aSensitiveHeaderLeavesNowhereInTheExport(): void
    {
        $this->setVisitorRequest();
        $_SERVER['HTTP_X_API_KEY'] = 'planted-secret-4f7a';
        $_SERVER['HTTP_COOKIE'] = 'wordpress_logged_in=planted-secret-4f7a';
        $client = new Client(new Psr17Factory());
        $factory = new Psr17Factory();
        $tracer = Bootstrap::fromEnvironment($this->env([
            'OTEL_EXPORTER_OTLP_ENDPOINT' => 'http://collector:4318',
            'OTEL_INSTRUMENTATION_HTTP_SERVER_CAPTURE_REQUEST_HEADERS' => 'authorization,referer,x-api-key,cookie',
        ]))->withClientAddress()->withHttpClient($client, $factory, $factory)->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);
        Observability::get()->getLogger()->error('A record of the request.');
        $tracer->end();
        foreach ([...Observability::get()->getLogRecordProcessors(), ...$tracer->getSpanProcessors()] as $processor) {
            $processor->forceFlush();
        }

        $bodies = \array_map(static fn (RequestInterface $request): string => (string) $request->getBody(), $client->getRequests());
        $this->assertCount(2, $bodies, 'the log records, then the spans');
        $this->assertStringNotContainsString('planted-secret-4f7a', \implode("\n", $bodies));
        $this->assertStringNotContainsString('203.0.113.7', $bodies[0], 'nothing of who asked on a log record');
        $this->assertStringContainsString('"client.address"', $bodies[1]);
        $this->assertStringContainsString('"http.request.header.authorization","value":{"arrayValue":{"values":[{"stringValue":"REDACTED"}]}}', $bodies[1]);
    }

    #[Test]
    public function alwaysOffIsNotSampled(): void
    {
        $tracer = Bootstrap::fromEnvironment($this->env(['OTEL_TRACES_SAMPLER' => 'always_off']))->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertFalse($tracer->isSampled());
        $tracer->end();
    }

    /** @return iterable<string, array{?bool}> */
    public static function openTelemetryOff(): iterable
    {
        yield 'by default' => [null];
        yield 'turned off' => [false];
    }

    #[Test]
    #[DataProvider('openTelemetryOff')]
    public function theOpenTelemetryBridgeIsOffUnlessAskedFor(?bool $enabled): void
    {
        $bootstrap = Bootstrap::fromEnvironment($this->env([]));
        if ($enabled !== null) {
            $bootstrap->withOpenTelemetry($enabled);
        }
        $tracer = $bootstrap->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertFalse(Span::getCurrent()->getContext()->isValid());
        $this->assertNotInstanceOf(TracerProvider::class, Globals::tracerProvider());
        $this->assertFalse(LoggerHolder::isSet());
        $tracer->end();
    }

    #[Test]
    public function withOpenTelemetryABootInstallsTheBridge(): void
    {
        $logger = new TestLogger();
        $tracer = Bootstrap::fromEnvironment($this->env([]))->withLogger($logger)->withOpenTelemetry()->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $context = Span::getCurrent()->getContext();
        $this->assertSame($tracer->getTraceId()->toString(), $context->getTraceId());
        $this->assertSame($tracer->getRootSpan()->getSpanId()->toString(), $context->getSpanId());
        $this->assertTrue($context->isSampled());
        $this->assertInstanceOf(TracerProvider::class, Globals::tracerProvider(), 'an exported trace gets the provider');
        $this->assertSame($logger, LoggerHolder::get());
        $tracer->end();
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function bridgeMetricBoots(): iterable
    {
        yield 'a sampled trace' => [[]];
        yield 'an unsampled trace' => [['OTEL_TRACES_SAMPLER' => 'always_off']];
    }

    /**
     * With metrics exported the bridge also installs its meter provider, sampled trace or not: a counter created through
     * Globals::meterProvider() leaves in the request's metrics, with its scope.
     *
     * @param array<string, string> $variables
     */
    #[Test]
    #[DataProvider('bridgeMetricBoots')]
    public function withOpenTelemetryAndMetricsTheBridgesMeterRecordsIntoTheRequestsMetrics(array $variables): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $client = $this->answering();
        $factory = new Psr17Factory();
        $tracer = $this->bootstrap($variables + ['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT, 'OTEL_METRICS_EXPORTER' => 'otlp'])
            ->withHttpClient($client, $factory, $factory)
            ->withOpenTelemetry()
            ->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);

        $this->assertInstanceOf(MeterProvider::class, Globals::meterProvider());
        Globals::meterProvider()->getMeter('acme/shop', '1.2.0')->createCounter('orders.placed')->add(2);
        $this->flushAll($tracer);

        $scopes = $this->metricsBody($client->requests)['resourceMetrics'][0]['scopeMetrics'];
        $this->assertSame([ResourceInfo::PACKAGE, 'acme/shop'], \array_column(\array_column($scopes, 'scope'), 'name'), 'the package\'s entry, then the meter\'s');
        $this->assertSame(['name' => 'acme/shop', 'version' => '1.2.0'], $scopes[1]['scope']);
        $this->assertSame(['http.server.request.duration'], \array_column($scopes[0]['metrics'], 'name'));
        $this->assertSame(['orders.placed'], \array_column($scopes[1]['metrics'], 'name'));
        $point = $scopes[1]['metrics'][0]['sum']['dataPoints'][0];
        $this->assertSame('2', $point['asInt']);
        $this->assertSame([], $point['attributes'], 'no scope attribute');
    }

    /**
     * A bridge span among the package's own: the traces request holds the package's scopeSpans entry, then the tracer's,
     * and no otel.scope.* attribute.
     */
    #[Test]
    public function aBridgeSpanLeavesUnderItsTracersScope(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $client = $this->answering();
        $factory = new Psr17Factory();
        $tracer = $this->bootstrap(['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT])
            ->withHttpClient($client, $factory, $factory)
            ->withOpenTelemetry()
            ->withSpanMinDuration(0.0, 'otel')
            ->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);

        Globals::tracerProvider()->getTracer('Redis', '6.3.0')->spanBuilder('HGET')->setAttribute('db.system.name', 'redis')->startSpan()->end();
        Observability::get()->recordSpan('checkout', $tracer->getRootSpan()->getStartEpochNanos(), $tracer->getRootSpan()->getStartEpochNanos());
        Observability::get()->trace('traced', static fn (): null => null);
        // The hook channel, through WordPress when it is loaded, else over wp-hook-kit's arrays.
        require_once __DIR__ . '/../fixtures/hooks.php';
        $doAction = \function_exists('do_action') ? 'do_action' : 'wpobs_do_action';
        $doAction('wp_observability/start', 'timed');
        $doAction('wp_observability/stop', 'timed');
        $this->flushAll($tracer);

        $traces = \array_values(\array_filter($client->requests, static fn (RequestInterface $request): bool => \basename($request->getUri()->getPath()) === 'traces'));
        $this->assertCount(1, $traces);
        $body = \json_decode((string) $traces[0]->getBody(), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertIsArray($body);
        $scopes = $body['resourceSpans'][0]['scopeSpans'];
        $this->assertSame([ResourceInfo::PACKAGE, 'Redis'], \array_column(\array_column($scopes, 'scope'), 'name'));
        $this->assertSame('6.3.0', $scopes[1]['scope']['version']);
        $own = \array_column($scopes[0]['spans'], 'name');
        $this->assertContains('checkout', $own, 'a recorded span stays under the package\'s scope');
        $this->assertContains('traced', $own, 'so does a span of trace()');
        $this->assertContains('timed', $own, 'and one of the hook channel');
        $this->assertSame(['HGET'], \array_column($scopes[1]['spans'], 'name'));
        $this->assertStringNotContainsString('otel.scope.', (string) $traces[0]->getBody());
    }

    #[Test]
    public function withOpenTelemetryAndMetricsOffNoMeterProviderIsInstalled(): void
    {
        $tracer = Bootstrap::fromEnvironment($this->env([]))->withOpenTelemetry()->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertNotInstanceOf(MeterProvider::class, Globals::meterProvider());
        $tracer->end();
    }

    #[Test]
    public function withOpenTelemetryATraceNobodyReceivesGetsItsIdsAndNoProvider(): void
    {
        $tracer = Bootstrap::fromEnvironment($this->env(['OTEL_TRACES_SAMPLER' => 'always_off']))->withOpenTelemetry()->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $context = Span::getCurrent()->getContext();
        $this->assertSame($tracer->getTraceId()->toString(), $context->getTraceId());
        $this->assertFalse($context->isSampled());
        $this->assertNotInstanceOf(TracerProvider::class, Globals::tracerProvider());
        $tracer->end();
    }

    #[Test]
    public function aBootThatFailedInstallsNoBridge(): void
    {
        $tracer = Bootstrap::fromEnvironment($this->env([]))->withSqlQueriesSampleRate(2.0)->withOpenTelemetry()->boot();

        $this->assertNull($tracer);
        $this->assertFalse(Span::getCurrent()->getContext()->isValid());
        $this->assertNotInstanceOf(TracerProvider::class, Globals::tracerProvider());
    }

    #[Test]
    public function aFailingBridgeCostsTheBridgeOnlyAndTheBootGoesOn(): void
    {
        $original = Context::storage();
        Context::setStorage(new class implements ContextStorageInterface, ExecutionContextAwareInterface {
            public function scope(): ?ContextStorageScopeInterface
            {
                return null;
            }

            public function current(): ContextInterface
            {
                return Context::getRoot();
            }

            public function attach(ContextInterface $context): ContextStorageScopeInterface
            {
                throw new \RuntimeException('storage down');
            }

            public function fork(int|string $id): void
            {
            }

            public function switch(int|string $id): void
            {
            }

            public function destroy(int|string $id): void
            {
            }
        });
        try {
            $logger = new TestLogger();
            $tracer = Bootstrap::fromEnvironment($this->env([]))->withLogger($logger)->withRethrow()->withOpenTelemetry()->boot();
        } finally {
            Context::setStorage($original);
        }

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertTrue($logger->hasWarning('[wp-observability] The OpenTelemetry bridge is off: storage down'));
        $this->assertFalse($logger->hasErrorRecords());
        $processor = new RecordingProcessor();
        $tracer->addSpanProcessor($processor);
        $tracer->end();
        $this->assertSame([$tracer->getRootSpan()->getSpanId()->toString()], \array_map(static fn (SpanData $span): string => $span->spanId->toString(), $processor->spans), 'the trace still records');
    }

    #[Test]
    public function aBootFailingWhileTheCollectorsAttachInstallsNoBridge(): void
    {
        // wp-hook-kit cannot write a hook into this: under rethrow, the first collector's registration throws inside
        // attach(), and the boot fails before the bridge's turn.
        $GLOBALS['wp_filter'] = 'broken';

        $thrown = null;
        try {
            Bootstrap::fromEnvironment($this->env([]))->withRethrow()->withOpenTelemetry()->boot();
        } catch (\Throwable $throwable) {
            $thrown = $throwable;
        }

        $this->assertInstanceOf(\Throwable::class, $thrown, 'attach() failed');
        $this->assertFalse(Span::getCurrent()->getContext()->isValid());
    }

    private const string SERVICE_INSTANCE_IGNORED = '[wp-observability] Bootstrap::withServiceInstance() is ignored: service.instance.id is set in OTEL_RESOURCE_ATTRIBUTES, which wins.';

    private const string SERVICE_INSTANCE_UNREADABLE = '[wp-observability] Bootstrap::withServiceInstance() is ignored: the host name or the process id cannot be read (gethostname() or getmypid() is disabled or failed), so no service.instance.id is added.';

    private const string SERVICE_INSTANCE_UNREADABLE_BY_DEFAULT = '[wp-observability] No service.instance.id could be added to the resource: the host name or the process id cannot be read (gethostname() or getmypid() is disabled or failed), so the metrics of concurrent PHP workers share one series.';

    /** The id of the host web-1 and the process 4242, computed by two other implementations (ResourceInfoTest). */
    private const string SERVICE_INSTANCE_ID = 'f58664dc-5b6c-543a-b6fb-c87065680d05';

    /**
     * A boot exporting both signals to ENDPOINT, a record logged, then flushed as handleShutdown() does: the service.instance.id
     * of each request's resource, by signal, null where it has none. host.name is turned off before the options, so
     * that the identity alone reads the host's name: the reads counted are its own.
     *
     * @param \Closure(Bootstrap): Bootstrap $configure the builder's options, withServiceInstance() among them
     * @param array<string, string> $variables added to the endpoint
     * @param ?\Closure(string): bool $functionExists
     * @param ?\Closure(): (string|false) $gethostname
     * @param ?\Closure(): (int|false) $getmypid
     * @param ?array<string, mixed> $constants the WordPress constants the boot sees, see bootstrap()
     * @return array<string, mixed>
     */
    private function bootServiceInstance(\Closure $configure, TestLogger $logger, array $variables = [], ?\Closure $functionExists = null, ?\Closure $gethostname = null, ?\Closure $getmypid = null, ?array $constants = null): array
    {
        return $this->bootResourceAttribute('service.instance.id', static fn (Bootstrap $bootstrap): Bootstrap => $configure($bootstrap->withHostName(false)), $logger, $variables, $functionExists, $gethostname, $getmypid, $constants);
    }

    /**
     * The same boot for any resource attribute: its value on each request's resource, by signal, null where it has none.
     *
     * @param \Closure(Bootstrap): Bootstrap $configure the builder's options
     * @param array<string, string> $variables added to the endpoint
     * @param ?\Closure(string): bool $functionExists
     * @param ?\Closure(): (string|false) $gethostname
     * @param ?\Closure(): (int|false) $getmypid
     * @param ?array<string, mixed> $constants the WordPress constants the boot sees, see bootstrap()
     * @return array<string, mixed>
     */
    private function bootResourceAttribute(string $key, \Closure $configure, TestLogger $logger, array $variables = [], ?\Closure $functionExists = null, ?\Closure $gethostname = null, ?\Closure $getmypid = null, ?array $constants = null): array
    {
        $client = $this->answering();
        $factory = new Psr17Factory();
        $bootstrap = $this->bootstrap($variables + ['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT], functionExists: $functionExists, gethostname: $gethostname, getmypid: $getmypid, constants: $constants);
        $tracer = $configure($bootstrap)->withHttpClient($client, $factory, $factory)->withLogger($logger)->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);
        Observability::get()->getLogger()->info('order paid');
        $this->flushAll($tracer);
        // The next boot of the test is another process's.
        Observability::set(null);

        return $this->serviceInstanceIds($client->requests, $key);
    }

    /**
     * @param list<RequestInterface> $requests
     * @return array<string, mixed> the service.instance.id of each request's resource, by signal, null where it has none:
     *                              the logs and the traces, then the metrics when they run
     */
    private function serviceInstanceIds(array $requests, string $key = 'service.instance.id'): array
    {
        $ids = $this->resourceIds($requests, $key);
        $this->assertContains(\array_keys($ids), [['logs', 'traces'], ['logs', 'traces', 'metrics']]);

        return $ids;
    }

    /**
     * @param list<RequestInterface> $requests
     * @return array<string, mixed> the service.instance.id of each request's resource, by signal, null where it has none
     */
    private function resourceIds(array $requests, string $key = 'service.instance.id'): array
    {
        $ids = [];
        foreach ($requests as $request) {
            $signal = \basename($request->getUri()->getPath());
            $body = \json_decode((string) $request->getBody(), true, flags: \JSON_THROW_ON_ERROR);
            $this->assertIsArray($body);
            $resource = match ($signal) {
                'logs' => $body['resourceLogs'][0]['resource'],
                'metrics' => $body['resourceMetrics'][0]['resource'],
                default => $body['resourceSpans'][0]['resource'],
            };
            $attributes = \array_column($resource['attributes'], 'value', 'key');
            $ids[$signal] = $attributes[$key]['stringValue'] ?? null;
        }

        return $ids;
    }

    /**
     * The two seams, each noting its call in $calls.
     *
     * @param list<string> $calls
     * @return array{\Closure(): (string|false), \Closure(): (int|false)}
     */
    private function serviceInstanceSeams(array &$calls, string|false $host = 'web-1', int|false $pid = 4242): array
    {
        return [
            static function () use (&$calls, $host): string|false {
                $calls[] = 'gethostname';

                return $host;
            },
            static function () use (&$calls, $pid): int|false {
                $calls[] = 'getmypid';

                return $pid;
            },
        ];
    }

    /** @return list<array{mixed, mixed}> each record's level and message */
    private function messages(TestLogger $logger): array
    {
        return \array_map(static fn (array $record): array => [$record['level'], $record['message']], $logger->records);
    }

    /** @return array<string, \Closure(Bootstrap): Bootstrap> the three states of the option, and the last call winning */
    private static function serviceInstanceOptions(): array
    {
        return [
            'not called' => static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap,
            'turned on' => static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap->withServiceInstance(),
            'turned on with true' => static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap->withServiceInstance(true),
            'turned off' => static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap->withServiceInstance(false),
            'turned on, then off' => static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap->withServiceInstance()->withServiceInstance(false),
            'turned off, then on' => static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap->withServiceInstance(false)->withServiceInstance(),
        ];
    }

    /** Whether the identity is on, by option, when the request does not export metrics and when it does. */
    private const array SERVICE_INSTANCE_ON = [
        'not called' => [false, true],
        'turned on' => [true, true],
        'turned on with true' => [true, true],
        'turned off' => [false, false],
        'turned on, then off' => [false, false],
        'turned off, then on' => [true, true],
    ];

    /** @return iterable<string, array{\Closure(Bootstrap): Bootstrap, bool, bool}> the option, whether metrics run, whether the identity is on */
    public static function serviceInstances(): iterable
    {
        foreach (self::serviceInstanceOptions() as $option => $configure) {
            foreach ([false, true] as $metrics) {
                yield $option . ', metrics ' . ($metrics ? 'on' : 'off') => [$configure, $metrics, self::SERVICE_INSTANCE_ON[$option][(int) $metrics]];
            }
        }
    }

    /**
     * Not called, the option follows the metrics; false and true win over them. The id is on the resource of every
     * request the boot sends or on none, and the seams are called, and asked for, only when it is on.
     *
     * @param \Closure(Bootstrap): Bootstrap $configure
     */
    #[Test]
    #[DataProvider('serviceInstances')]
    public function theIdFollowsTheMetricsUnlessTheSiteChose(\Closure $configure, bool $metrics, bool $isOn): void
    {
        // A root with a method: the metrics request leaves only with a point to send.
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $logger = new TestLogger();
        $calls = [];
        [$gethostname, $getmypid] = $this->serviceInstanceSeams($calls);
        $asked = [];
        $functionExists = static function (string $name) use (&$asked): bool {
            $asked[] = $name;

            return \function_exists($name);
        };

        $ids = $this->bootServiceInstance($configure, $logger, $metrics ? ['OTEL_METRICS_EXPORTER' => 'otlp'] : [], $functionExists, $gethostname, $getmypid);

        $id = $isOn ? self::SERVICE_INSTANCE_ID : null;
        $this->assertSame($metrics ? ['logs' => $id, 'traces' => $id, 'metrics' => $id] : ['logs' => $id, 'traces' => $id], $ids);
        $this->assertSame($isOn ? ['gethostname', 'getmypid'] : [], $calls);
        $this->assertSame($isOn ? ['gethostname', 'getmypid'] : [], \array_values(\array_intersect($asked, ['gethostname', 'getmypid'])));
        $this->assertSame([], $logger->records);
    }

    /** @return iterable<string, array{\Closure(Bootstrap): Bootstrap, bool}> the option, whether the identity is on */
    public static function wpCliServiceInstances(): iterable
    {
        foreach (self::serviceInstanceOptions() as $option => $configure) {
            yield $option => [$configure, self::SERVICE_INSTANCE_ON[$option][0]];
        }
    }

    /**
     * A WP-CLI run, a new process at each run, records no metric of the package's own: with OTEL_METRICS_EXPORTER=otlp
     * and a client, so with a meter, the option not called stays off there, and true still turns it on.
     *
     * @param \Closure(Bootstrap): Bootstrap $configure
     */
    #[Test]
    #[DataProvider('wpCliServiceInstances')]
    public function underWpCliTheIdIsOnOnlyWhenTheSiteAsked(\Closure $configure, bool $isOn): void
    {
        $logger = new TestLogger();
        $calls = [];
        [$gethostname, $getmypid] = $this->serviceInstanceSeams($calls);

        $ids = $this->bootServiceInstance($configure, $logger, ['OTEL_METRICS_EXPORTER' => 'otlp'], gethostname: $gethostname, getmypid: $getmypid, constants: $this->wpCliConstants());

        $id = $isOn ? self::SERVICE_INSTANCE_ID : null;
        $this->assertSame(['logs' => $id, 'traces' => $id], $ids);
        // getmypid() once for the root's process.pid, which every WP-CLI root reads.
        $this->assertSame($isOn ? ['getmypid', 'gethostname', 'getmypid'] : ['getmypid'], $calls);
        $this->assertSame([], $logger->records);
    }

    /** @return iterable<string, array{\Closure(Bootstrap): Bootstrap, bool, bool}> the option, whether metrics run, whether the site asked with true */
    public static function siteServiceInstances(): iterable
    {
        foreach (self::serviceInstanceOptions() as $option => $configure) {
            foreach ([false, true] as $metrics) {
                yield $option . ', metrics ' . ($metrics ? 'on' : 'off') => [$configure, $metrics, self::SERVICE_INSTANCE_ON[$option][0]];
            }
        }
    }

    /**
     * The site's own service.instance.id wins in every case, nothing is read for it, and only a site that asked for the
     * identity is told that it is ignored.
     *
     * @param \Closure(Bootstrap): Bootstrap $configure
     */
    #[Test]
    #[DataProvider('siteServiceInstances')]
    public function aServiceInstanceIdInTheEnvironmentWinsAndNothingIsRead(\Closure $configure, bool $metrics, bool $isAsked): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $logger = new TestLogger();
        $calls = [];
        [$gethostname, $getmypid] = $this->serviceInstanceSeams($calls);
        $asked = [];
        $functionExists = static function (string $name) use (&$asked): bool {
            $asked[] = $name;

            return \function_exists($name);
        };
        $variables = ['OTEL_RESOURCE_ATTRIBUTES' => 'service.instance.id=site-1'] + ($metrics ? ['OTEL_METRICS_EXPORTER' => 'otlp'] : []);

        $ids = $this->bootServiceInstance($configure, $logger, $variables, $functionExists, $gethostname, $getmypid);

        $this->assertSame($metrics ? ['logs' => 'site-1', 'traces' => 'site-1', 'metrics' => 'site-1'] : ['logs' => 'site-1', 'traces' => 'site-1'], $ids);
        $this->assertSame($isAsked ? [[LogLevel::WARNING, self::SERVICE_INSTANCE_IGNORED]] : [], $this->messages($logger));
        $this->assertStringNotContainsString('site-1', self::SERVICE_INSTANCE_IGNORED);
        $this->assertStringNotContainsString('web-1', self::SERVICE_INSTANCE_IGNORED);
        $this->assertSame([], $calls);
        $this->assertNotContains('gethostname', $asked);
        $this->assertNotContains('getmypid', $asked);
    }

    /**
     * An empty service.instance.id in the environment (a template whose variable is unset) counts as none: the identity,
     * when it is on, replaces it without a word; off, the resource is what the site wrote.
     *
     * @param \Closure(Bootstrap): Bootstrap $configure
     */
    #[Test]
    #[DataProvider('serviceInstances')]
    public function anEmptyServiceInstanceIdInTheEnvironmentCountsAsNone(\Closure $configure, bool $metrics, bool $isOn): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $logger = new TestLogger();
        $calls = [];
        [$gethostname, $getmypid] = $this->serviceInstanceSeams($calls);
        $variables = ['OTEL_RESOURCE_ATTRIBUTES' => 'service.instance.id=,team=a'] + ($metrics ? ['OTEL_METRICS_EXPORTER' => 'otlp'] : []);

        $ids = $this->bootServiceInstance($configure, $logger, $variables, gethostname: $gethostname, getmypid: $getmypid);

        $id = $isOn ? self::SERVICE_INSTANCE_ID : '';
        $this->assertSame($metrics ? ['logs' => $id, 'traces' => $id, 'metrics' => $id] : ['logs' => $id, 'traces' => $id], $ids);
        $this->assertSame($isOn ? ['gethostname', 'getmypid'] : [], $calls);
        $this->assertSame([], $logger->records);
    }

    /**
     * The resource reads WP_ENVIRONMENT_TYPE when an exporter flushes, through the same reader as the boot: a
     * wp-config.php may define it after the boot call.
     */
    #[Test]
    public function theResourceReadsTheEnvironmentTypeThroughTheBootsReader(): void
    {
        $client = $this->answering();
        $factory = new Psr17Factory();
        $tracer = $this->bootstrap(['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT], constants: ['WP_ENVIRONMENT_TYPE' => 'staging'])->withHttpClient($client, $factory, $factory)->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);

        $this->flushAll($tracer);

        $this->assertCount(1, $client->requests);
        $body = \json_decode((string) $client->requests[0]->getBody(), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertIsArray($body);
        $attributes = \array_column($body['resourceSpans'][0]['resource']['attributes'], 'value', 'key');
        $this->assertSame(['stringValue' => 'staging'], $attributes['deployment.environment.name'] ?? null);
    }

    /**
     * The SQL collector reads SAVEQUERIES through the boot's reader: defined as false above the boot call, the metric's
     * switch says so and nothing is defined.
     */
    #[Test]
    public function theSqlCollectorReadsSavequeriesThroughTheBootsReader(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $factory = new Psr17Factory();
        $logger = new TestLogger();
        $boot = function (array $constants) use ($factory, $logger): void {
            $tracer = $this->bootstrap(['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT, 'OTEL_METRICS_EXPORTER' => 'otlp'], constants: $constants)
                ->withHttpClient($this->answering(), $factory, $factory)
                ->withSqlQueriesMetrics()
                ->withLogger($logger)
                ->boot();
            $this->assertInstanceOf(Tracer::class, $tracer);
            $tracer->end();
            Observability::set(null);
        };

        $boot(['SAVEQUERIES' => false]);

        $this->assertSame([], $this->defines);
        $this->assertSame([[LogLevel::WARNING, '[wp-observability] Bootstrap::withSqlQueriesMetrics() is ignored: SAVEQUERIES is defined as false, so WordPress logs no query and db.client.operation.duration is not sent.']], $this->messages($logger));

        $boot([]);

        $this->assertSame([['SAVEQUERIES', true]], $this->defines);
    }

    /** @param \Closure(Bootstrap): Bootstrap $configure */
    #[Test]
    #[DataProvider('wpCliServiceInstances')]
    public function underWpCliTheSiteIsToldItsIdWinsOnlyWhenItAsked(\Closure $configure, bool $isAsked): void
    {
        $logger = new TestLogger();
        $calls = [];
        [$gethostname, $getmypid] = $this->serviceInstanceSeams($calls);
        $variables = ['OTEL_METRICS_EXPORTER' => 'otlp', 'OTEL_RESOURCE_ATTRIBUTES' => 'service.instance.id=site-1'];

        $ids = $this->bootServiceInstance($configure, $logger, $variables, gethostname: $gethostname, getmypid: $getmypid, constants: $this->wpCliConstants());

        $this->assertSame(['logs' => 'site-1', 'traces' => 'site-1'], $ids);
        $this->assertSame($isAsked ? [[LogLevel::WARNING, self::SERVICE_INSTANCE_IGNORED]] : [], $this->messages($logger));
        // getmypid() once for the root's process.pid, which every WP-CLI root reads; nothing for the identity.
        $this->assertSame(['getmypid'], $calls);
    }

    #[Test]
    public function theOptionPutsTheIdOfTheHostAndTheProcessOnTheResourceOfBothSignals(): void
    {
        $logger = new TestLogger();
        $calls = [];
        [$gethostname, $getmypid] = $this->serviceInstanceSeams($calls);

        $ids = $this->bootServiceInstance(static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap->withServiceInstance(), $logger, gethostname: $gethostname, getmypid: $getmypid);

        $this->assertSame(['logs' => self::SERVICE_INSTANCE_ID, 'traces' => self::SERVICE_INSTANCE_ID], $ids);
        $this->assertSame(['gethostname', 'getmypid'], $calls, 'read once per boot, for both signals');
        $this->assertSame([], $logger->records);
    }

    #[Test]
    public function twoBootsOfOneProcessShareTheIdAndAnotherProcessHasItsOwn(): void
    {
        $calls = [];
        $configure = static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap->withServiceInstance();
        [$gethostname, $getmypid] = $this->serviceInstanceSeams($calls);
        [, $getotherpid] = $this->serviceInstanceSeams($calls, pid: 4243);

        $first = $this->bootServiceInstance($configure, new TestLogger(), gethostname: $gethostname, getmypid: $getmypid);
        $second = $this->bootServiceInstance($configure, new TestLogger(), gethostname: $gethostname, getmypid: $getmypid);
        $other = $this->bootServiceInstance($configure, new TestLogger(), gethostname: $gethostname, getmypid: $getotherpid);

        $this->assertSame(['logs' => self::SERVICE_INSTANCE_ID, 'traces' => self::SERVICE_INSTANCE_ID], $first);
        $this->assertSame($first, $second, 'computed again at each boot, the same value');
        // ResourceInfoTest's literal for web-1 and 4243.
        $this->assertSame(['logs' => '3aab554c-ac8a-514e-ad3d-ac87e379af09', 'traces' => '3aab554c-ac8a-514e-ad3d-ac87e379af09'], $other);
    }

    #[Test]
    public function theOptionGivenBeforeOrAfterTheClientGivesTheSameId(): void
    {
        $calls = [];
        [$gethostname, $getmypid] = $this->serviceInstanceSeams($calls);
        $before = $this->bootServiceInstance(static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap->withServiceInstance(), new TestLogger(), gethostname: $gethostname, getmypid: $getmypid);
        $client = $this->answering();
        $factory = new Psr17Factory();

        $tracer = $this->bootstrap(['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT], gethostname: $gethostname, getmypid: $getmypid)
            ->withHttpClient($client, $factory, $factory)
            ->withServiceInstance()
            ->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);
        Observability::get()->getLogger()->info('order paid');
        $this->flushAll($tracer);

        $this->assertSame(['logs' => self::SERVICE_INSTANCE_ID, 'traces' => self::SERVICE_INSTANCE_ID], $before);
        $this->assertSame($before, $this->serviceInstanceIds($client->requests));
    }

    /** @return iterable<string, array{list<string>, string|false, int|false, list<string>}> the missing functions, the seams' results, the seams called */
    private static function unreadableIdentities(): iterable
    {
        yield 'gethostname() missing' => [['gethostname'], 'web-1', 4242, []];
        yield 'getmypid() missing' => [['getmypid'], 'web-1', 4242, ['gethostname']];
        yield 'both missing' => [['gethostname', 'getmypid'], 'web-1', 4242, []];
        yield 'gethostname() failing' => [[], false, 4242, ['gethostname']];
        yield 'an empty host name' => [[], '', 4242, ['gethostname']];
        yield 'getmypid() failing' => [[], 'web-1', false, ['gethostname', 'getmypid']];
    }

    /**
     * The line an unreadable identity writes, by option, when the request does not export metrics and when it does:
     * the site that asked is told its call is ignored, a default identity is told in words that name no method.
     */
    private const array UNREADABLE_IDENTITY_MESSAGES = [
        'not called' => [null, self::SERVICE_INSTANCE_UNREADABLE_BY_DEFAULT],
        'turned on' => [self::SERVICE_INSTANCE_UNREADABLE, self::SERVICE_INSTANCE_UNREADABLE],
        'turned on with true' => [self::SERVICE_INSTANCE_UNREADABLE, self::SERVICE_INSTANCE_UNREADABLE],
        'turned off' => [null, null],
        'turned on, then off' => [null, null],
        'turned off, then on' => [self::SERVICE_INSTANCE_UNREADABLE, self::SERVICE_INSTANCE_UNREADABLE],
    ];

    /** @return iterable<string, array{\Closure(Bootstrap): Bootstrap, bool, list<string>, string|false, int|false, list<string>, ?string}> */
    public static function unreadableServiceInstances(): iterable
    {
        foreach (self::serviceInstanceOptions() as $option => $configure) {
            foreach ([false, true] as $metrics) {
                foreach (self::unreadableIdentities() as $failure => [$missing, $host, $pid, $called]) {
                    $message = self::UNREADABLE_IDENTITY_MESSAGES[$option][(int) $metrics];
                    yield $option . ', metrics ' . ($metrics ? 'on' : 'off') . ', ' . $failure => [$configure, $metrics, $missing, $host, $pid, $message === null ? [] : $called, $message];
                }
            }
        }
    }

    /**
     * No id, and one warning per boot only when the identity was on; the seams called up to the first failure only.
     *
     * @param \Closure(Bootstrap): Bootstrap $configure
     * @param list<string> $missing
     * @param list<string> $called
     */
    #[Test]
    #[DataProvider('unreadableServiceInstances')]
    public function anUnreadableHostOrProcessIdAddsNoId(\Closure $configure, bool $metrics, array $missing, string|false $host, int|false $pid, array $called, ?string $message): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $logger = new TestLogger();
        $calls = [];
        [$gethostname, $getmypid] = $this->serviceInstanceSeams($calls, $host, $pid);
        $functionExists = static fn (string $name): bool => !\in_array($name, $missing, true) && \function_exists($name);

        $ids = $this->bootServiceInstance($configure, $logger, $metrics ? ['OTEL_METRICS_EXPORTER' => 'otlp'] : [], $functionExists, $gethostname, $getmypid);

        $this->assertSame($metrics ? ['logs' => null, 'traces' => null, 'metrics' => null] : ['logs' => null, 'traces' => null], $ids);
        $this->assertSame($called, $calls);
        $this->assertSame($message === null ? [] : [[LogLevel::WARNING, $message]], $this->messages($logger));
    }

    #[Test]
    public function theDefaultWarningNamesNoMethodAndNoHost(): void
    {
        $this->assertStringNotContainsString('withServiceInstance', self::SERVICE_INSTANCE_UNREADABLE_BY_DEFAULT);
        $this->assertStringNotContainsString('Bootstrap', self::SERVICE_INSTANCE_UNREADABLE_BY_DEFAULT);
        $this->assertStringNotContainsString('web-1', self::SERVICE_INSTANCE_UNREADABLE_BY_DEFAULT);
        $this->assertStringContainsString('service.instance.id', self::SERVICE_INSTANCE_UNREADABLE_BY_DEFAULT);
    }

    /**
     * @param \Closure(Bootstrap): Bootstrap $configure
     * @param list<string> $missing
     */
    #[Test]
    #[DataProvider('wpCliUnreadableServiceInstances')]
    public function underWpCliAnUnreadableIdentityIsToldOnlyWhenTheSiteAsked(\Closure $configure, array $missing, ?string $message): void
    {
        $logger = new TestLogger();
        $calls = [];
        [$gethostname, $getmypid] = $this->serviceInstanceSeams($calls, pid: false);
        $functionExists = static fn (string $name): bool => !\in_array($name, $missing, true) && \function_exists($name);

        $ids = $this->bootServiceInstance($configure, $logger, ['OTEL_METRICS_EXPORTER' => 'otlp'], $functionExists, $gethostname, $getmypid, $this->wpCliConstants());

        $this->assertSame(['logs' => null, 'traces' => null], $ids);
        $this->assertSame($message === null ? [] : [[LogLevel::WARNING, $message]], $this->messages($logger));
    }

    /** @return iterable<string, array{\Closure(Bootstrap): Bootstrap, list<string>, ?string}> */
    public static function wpCliUnreadableServiceInstances(): iterable
    {
        foreach (self::serviceInstanceOptions() as $option => $configure) {
            foreach (['getmypid() failing' => [], 'both missing' => ['gethostname', 'getmypid']] as $failure => $missing) {
                yield $option . ', ' . $failure => [$configure, $missing, self::UNREADABLE_IDENTITY_MESSAGES[$option][0]];
            }
        }
    }

    /** @return iterable<string, array{\Closure(Bootstrap): Bootstrap, array<string, string>, string}> the option, the variables, the warning */
    public static function throwingIdentityReads(): iterable
    {
        yield 'turned on' => [static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap->withServiceInstance(), [], self::SERVICE_INSTANCE_UNREADABLE];
        yield 'turned on, metrics on' => [static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap->withServiceInstance(), ['OTEL_METRICS_EXPORTER' => 'otlp'], self::SERVICE_INSTANCE_UNREADABLE];
        yield 'not called, metrics on' => [static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap, ['OTEL_METRICS_EXPORTER' => 'otlp'], self::SERVICE_INSTANCE_UNREADABLE_BY_DEFAULT];
    }

    /**
     * @param \Closure(Bootstrap): Bootstrap $configure
     * @param array<string, string> $variables
     */
    #[Test]
    #[DataProvider('throwingIdentityReads')]
    public function aThrowingReadCostsTheIdOnly(\Closure $configure, array $variables, string $warning): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $logger = new TestLogger();
        // A site's error handler throwing on the warning gethostname() raises when it fails.
        $gethostname = static fn (): string => throw new \ErrorException('gethostname(): Unable to fetch host [22]: Invalid argument');

        $ids = $this->bootServiceInstance($configure, $logger, $variables, gethostname: $gethostname, getmypid: static fn (): int => 4242);

        $this->assertSame($variables === [] ? ['logs' => null, 'traces' => null] : ['logs' => null, 'traces' => null, 'metrics' => null], $ids);
        $messages = $this->messages($logger);
        $this->assertCount(2, $messages);
        $this->assertSame(LogLevel::ERROR, $messages[0][0]);
        $this->assertIsString($messages[0][1]);
        $this->assertStringStartsWith('[wp-observability] ErrorException: gethostname(): Unable to fetch host', $messages[0][1]);
        $this->assertSame([LogLevel::WARNING, $warning], $messages[1]);
    }

    /** @return iterable<string, array{\Closure(Bootstrap): Bootstrap, array<string, string>, list<array{string, string}>}> */
    public static function missingIdentityFunctions(): iterable
    {
        yield 'without the option' => [static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap, [], []];
        yield 'with the option' => [static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap->withServiceInstance(), [], [[LogLevel::WARNING, self::SERVICE_INSTANCE_UNREADABLE]]];
        yield 'without the option, metrics on' => [static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap, ['OTEL_METRICS_EXPORTER' => 'otlp'], [[LogLevel::WARNING, self::SERVICE_INSTANCE_UNREADABLE_BY_DEFAULT]]];
        yield 'turned off, metrics on' => [static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap->withServiceInstance(false), ['OTEL_METRICS_EXPORTER' => 'otlp'], []];
    }

    /**
     * A host that disables gethostname() and getmypid(): the constructor resolves no seam of theirs, so the builder is
     * built and boots as without them, PHP's own functions behind the seams.
     *
     * @param \Closure(Bootstrap): Bootstrap $configure
     * @param array<string, string> $variables
     * @param list<array{string, string}> $messages
     */
    #[Test]
    #[DataProvider('missingIdentityFunctions')]
    public function aHostWithoutGethostnameAndGetmypidBootsAsWithThem(\Closure $configure, array $variables, array $messages): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $logger = new TestLogger();
        $functionExists = static fn (string $name): bool => !\in_array($name, ['gethostname', 'getmypid'], true) && \function_exists($name);

        $ids = $this->bootServiceInstance($configure, $logger, $variables, $functionExists);

        $this->assertSame($variables === [] ? ['logs' => null, 'traces' => null] : ['logs' => null, 'traces' => null, 'metrics' => null], $ids);
        $this->assertSame($messages, $this->messages($logger));
    }

    /** @return iterable<string, array{\Closure(Bootstrap, ClientInterface, Psr17Factory, TestLogger): Bootstrap}> the option turned off, before and after every other call */
    public static function serviceInstanceTurnedOff(): iterable
    {
        yield 'first' => [static fn (Bootstrap $bootstrap, ClientInterface $client, Psr17Factory $factory, TestLogger $logger): Bootstrap => $bootstrap->withServiceInstance(false)->withHttpClient($client, $factory, $factory)->withLogger($logger)->withErrorHandler()];
        yield 'between' => [static fn (Bootstrap $bootstrap, ClientInterface $client, Psr17Factory $factory, TestLogger $logger): Bootstrap => $bootstrap->withHttpClient($client, $factory, $factory)->withServiceInstance(false)->withLogger($logger)];
        yield 'last' => [static fn (Bootstrap $bootstrap, ClientInterface $client, Psr17Factory $factory, TestLogger $logger): Bootstrap => $bootstrap->withHttpClient($client, $factory, $factory)->withLogger($logger)->withErrorHandler()->withServiceInstance(false)];
    }

    /**
     * withServiceInstance(false) turns the default off wherever it stands among the builder's calls.
     *
     * @param \Closure(Bootstrap, ClientInterface, Psr17Factory, TestLogger): Bootstrap $configure
     */
    #[Test]
    #[DataProvider('serviceInstanceTurnedOff')]
    public function theOptionTurnedOffAnywhereInTheBuilderKeepsTheIdOffWithMetrics(\Closure $configure): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $calls = [];
        [$gethostname, $getmypid] = $this->serviceInstanceSeams($calls);
        $client = $this->answering();
        $logger = new TestLogger();

        $tracer = $configure($this->bootstrap(['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT, 'OTEL_METRICS_EXPORTER' => 'otlp'], gethostname: $gethostname, getmypid: $getmypid)->withHostName(false), $client, new Psr17Factory(), $logger)->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);
        Observability::get()->getLogger()->info('order paid');
        $this->flushAll($tracer);

        $this->assertSame(['logs' => null, 'traces' => null, 'metrics' => null], $this->serviceInstanceIds($client->requests));
        $this->assertSame([], $calls);
        $this->assertSame([], $logger->records);
    }

    private const string HOST_NAME_UNREADABLE = '[wp-observability] Bootstrap::withHostName() is ignored: the host name cannot be read (gethostname() is disabled or failed), so no host.name is added.';

    /** @return iterable<string, array{\Closure(Bootstrap): Bootstrap, bool}> the builder's options, then whether the name is written */
    public static function hostNames(): iterable
    {
        yield 'not called' => [static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap, true];
        yield 'turned on' => [static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap->withHostName(), true];
        yield 'turned off' => [static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap->withHostName(false), false];
        yield 'turned off, then on' => [static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap->withHostName(false)->withHostName(), true];
        yield 'turned on, then off' => [static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap->withHostName()->withHostName(false), false];
    }

    /**
     * host.name is what gethostname() answers, on the resource of the three signals, unless the site turned it off. The
     * identity is off here: the one read is the name's own, and there is none when the name is off.
     *
     * @param \Closure(Bootstrap): Bootstrap $configure
     */
    #[Test]
    #[DataProvider('hostNames')]
    public function theHostsNameIsOnEverySignalsResourceUnlessTurnedOff(\Closure $configure, bool $isOn): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $logger = new TestLogger();
        $calls = [];
        [$gethostname, $getmypid] = $this->serviceInstanceSeams($calls);

        $names = $this->bootResourceAttribute('host.name', static fn (Bootstrap $bootstrap): Bootstrap => $configure($bootstrap->withServiceInstance(false)), $logger, ['OTEL_METRICS_EXPORTER' => 'otlp'], gethostname: $gethostname, getmypid: $getmypid);

        $name = $isOn ? 'web-1' : null;
        $this->assertSame(['logs' => $name, 'traces' => $name, 'metrics' => $name], $names);
        $this->assertSame($isOn ? ['gethostname'] : [], $calls, 'read once for the three signals');
        $this->assertSame([], $logger->records);
    }

    #[Test]
    public function theHostsNameIsReadOnceForItselfAndForTheIdentity(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $calls = [];
        [$gethostname, $getmypid] = $this->serviceInstanceSeams($calls);
        $configure = static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap;

        $names = $this->bootResourceAttribute('host.name', $configure, new TestLogger(), ['OTEL_METRICS_EXPORTER' => 'otlp'], gethostname: $gethostname, getmypid: $getmypid);
        $this->assertSame(['gethostname', 'getmypid'], $calls);
        $ids = $this->bootResourceAttribute('service.instance.id', $configure, new TestLogger(), ['OTEL_METRICS_EXPORTER' => 'otlp'], gethostname: $gethostname, getmypid: $getmypid);

        $this->assertSame(['logs' => 'web-1', 'traces' => 'web-1', 'metrics' => 'web-1'], $names);
        $this->assertSame(['logs' => self::SERVICE_INSTANCE_ID, 'traces' => self::SERVICE_INSTANCE_ID, 'metrics' => self::SERVICE_INSTANCE_ID], $ids, 'the identity beside it, from the same name');
    }

    /** A WP-CLI run has no identity unless asked, and names its host as a request does. */
    #[Test]
    public function underWpCliTheHostsNameIsWrittenToo(): void
    {
        $logger = new TestLogger();
        $calls = [];
        [$gethostname, $getmypid] = $this->serviceInstanceSeams($calls);

        $names = $this->bootResourceAttribute('host.name', static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap, $logger, gethostname: $gethostname, getmypid: $getmypid, constants: $this->wpCliConstants());

        $this->assertSame(['logs' => 'web-1', 'traces' => 'web-1'], $names);
        // getmypid() for the root's process.pid, which every WP-CLI root reads.
        $this->assertSame(['getmypid', 'gethostname'], $calls);
        $this->assertSame([], $logger->records);
    }

    /** @return iterable<string, array{\Closure(Bootstrap): Bootstrap}> */
    public static function siteHostNames(): iterable
    {
        yield 'not called' => [static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap];
        yield 'turned on' => [static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap->withHostName()];
        yield 'turned off' => [static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap->withHostName(false)];
    }

    /**
     * The site's own host.name wins whatever the option, nothing is read and nothing is said: the environment decides.
     *
     * @param \Closure(Bootstrap): Bootstrap $configure
     */
    #[Test]
    #[DataProvider('siteHostNames')]
    public function aHostNameInTheEnvironmentWinsAndNothingIsReadOrSaid(\Closure $configure): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $logger = new TestLogger();
        $calls = [];
        [$gethostname, $getmypid] = $this->serviceInstanceSeams($calls);
        // No gethostname() either: a site that names its hosts itself is told nothing about it.
        $functionExists = static fn (string $name): bool => $name !== 'gethostname' && \function_exists($name);

        $names = $this->bootResourceAttribute('host.name', static fn (Bootstrap $bootstrap): Bootstrap => $configure($bootstrap->withServiceInstance(false)), $logger, ['OTEL_RESOURCE_ATTRIBUTES' => 'host.name=front-a'], $functionExists, $gethostname, $getmypid);

        $this->assertSame(['logs' => 'front-a', 'traces' => 'front-a'], $names);
        $this->assertSame([], $calls);
        $this->assertSame([], $logger->records);
    }

    /** An empty value (a template whose variable is unset) counts as none: the host's own name replaces it. */
    #[Test]
    public function anEmptyHostNameInTheEnvironmentCountsAsNone(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $logger = new TestLogger();
        $calls = [];
        [$gethostname, $getmypid] = $this->serviceInstanceSeams($calls);

        $on = $this->bootResourceAttribute('host.name', static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap, $logger, ['OTEL_RESOURCE_ATTRIBUTES' => 'host.name=,team=a'], gethostname: $gethostname, getmypid: $getmypid);
        $off = $this->bootResourceAttribute('host.name', static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap->withHostName(false), $logger, ['OTEL_RESOURCE_ATTRIBUTES' => 'host.name=,team=a'], gethostname: $gethostname, getmypid: $getmypid);

        $this->assertSame(['logs' => 'web-1', 'traces' => 'web-1'], $on);
        $this->assertSame(['logs' => '', 'traces' => ''], $off, 'turned off, the empty value is the site\'s own');
        $this->assertSame(['gethostname'], $calls);
        $this->assertSame([], $logger->records);
    }

    /** @return iterable<string, array{\Closure(Bootstrap): Bootstrap, list<string>, string|false, list<string>, ?string}> */
    public static function unreadableHostNames(): iterable
    {
        $options = [
            'not called' => [static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap, null],
            'turned on' => [static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap->withHostName(), self::HOST_NAME_UNREADABLE],
        ];
        foreach ($options as $option => [$configure, $message]) {
            yield $option . ', gethostname() missing' => [$configure, ['gethostname'], 'web-1', [], $message];
            yield $option . ', gethostname() failing' => [$configure, [], false, ['gethostname'], $message];
            yield $option . ', an empty host name' => [$configure, [], '', ['gethostname'], $message];
        }
        yield 'turned off, gethostname() missing' => [static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap->withHostName(false), ['gethostname'], 'web-1', [], null];
    }

    /**
     * A host that cannot name itself gets no host.name, read once at most. Only the site that called withHostName()
     * is told: by default the name is a bonus, and a shared host that disables gethostname() must not log on each request.
     *
     * @param \Closure(Bootstrap): Bootstrap $configure
     * @param list<string> $missing
     * @param list<string> $called
     */
    #[Test]
    #[DataProvider('unreadableHostNames')]
    public function anUnreadableHostNameIsLeftOutAndSaidOnlyToASiteThatAsked(\Closure $configure, array $missing, string|false $host, array $called, ?string $message): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $logger = new TestLogger();
        $calls = [];
        [$gethostname, $getmypid] = $this->serviceInstanceSeams($calls, $host);
        $functionExists = static fn (string $name): bool => !\in_array($name, $missing, true) && \function_exists($name);

        $names = $this->bootResourceAttribute('host.name', static fn (Bootstrap $bootstrap): Bootstrap => $configure($bootstrap->withServiceInstance(false)), $logger, ['OTEL_METRICS_EXPORTER' => 'otlp'], $functionExists, $gethostname, $getmypid);

        $this->assertSame(['logs' => null, 'traces' => null, 'metrics' => null], $names);
        $this->assertSame($called, $calls);
        $this->assertSame($message === null ? [] : [[LogLevel::WARNING, $message]], $this->messages($logger));
    }

    /** @return iterable<string, array{\Closure(Bootstrap): Bootstrap, int}> the builder's options, then the lines said */
    public static function throwingHostNameReads(): iterable
    {
        yield 'not called' => [static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap, 1];
        yield 'turned on' => [static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap->withHostName(), 2];
    }

    /**
     * A read that throws costs the name only: the failure is the package's, logged once by its Rescue, and the request
     * exports without host.name.
     *
     * @param \Closure(Bootstrap): Bootstrap $configure
     */
    #[Test]
    #[DataProvider('throwingHostNameReads')]
    public function aThrowingReadCostsTheHostNameOnly(\Closure $configure, int $lines): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $logger = new TestLogger();
        // A site's error handler throwing on the warning gethostname() raises when it fails.
        $gethostname = static fn (): string => throw new \ErrorException('gethostname(): Unable to fetch host [22]: Invalid argument');

        $names = $this->bootResourceAttribute('host.name', $configure, $logger, ['OTEL_METRICS_EXPORTER' => 'otlp'], gethostname: $gethostname, getmypid: static fn (): int => 4242);

        $this->assertSame(['logs' => null, 'traces' => null, 'metrics' => null], $names);
        $messages = $this->messages($logger);
        // The identity, on with the metrics, shares the read: its own line follows.
        $this->assertCount($lines + 1, $messages);
        $this->assertSame(LogLevel::ERROR, $messages[0][0]);
        $this->assertIsString($messages[0][1]);
        $this->assertStringStartsWith('[wp-observability] ErrorException: gethostname(): Unable to fetch host', $messages[0][1]);
        $this->assertSame([LogLevel::WARNING, self::SERVICE_INSTANCE_UNREADABLE_BY_DEFAULT], $messages[1]);
        $this->assertSame($lines === 2 ? [LogLevel::WARNING, self::HOST_NAME_UNREADABLE] : null, $messages[2] ?? null);
    }

    /**
     * The constants of a WP-CLI run, for bootstrap(), which saves what such a boot writes into the environment.
     *
     * @return array<string, mixed>
     */
    private function wpCliConstants(): array
    {
        return ['WP_CLI' => true];
    }

    /**
     * The root's attributes of the boot, which ends at once.
     *
     * @return array<string, mixed>
     */
    private function rootAttributes(Bootstrap $bootstrap): array
    {
        $tracer = $bootstrap->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);
        $attributes = $tracer->getRootSpan()->getAttributes()->toArray();
        $tracer->end();
        Observability::set(null);

        return $attributes;
    }

    /** @return iterable<string, array{list<string>, int|false, list<string>, ?int}> the missing functions, the seam's result, the seams called, the pid */
    public static function wpCliProcessIds(): iterable
    {
        yield 'getmypid() present' => [[], 4242, ['getmypid'], 4242];
        yield 'getmypid() missing (disable_functions)' => [['getmypid'], 4242, [], null];
        yield 'getmypid() failing' => [[], false, ['getmypid'], null];
    }

    /**
     * process.pid on a WP-CLI root only when getmypid() exists and answers: a host that disables it builds the root
     * without the attribute, as one where it fails always did, and says nothing.
     *
     * @param list<string> $missing
     * @param list<string> $called
     */
    #[Test]
    #[DataProvider('wpCliProcessIds')]
    public function theWpCliRootCarriesTheProcessIdOnlyWhenGetmypidAnswers(array $missing, int|false $pid, array $called, ?int $expected): void
    {
        $calls = [];
        [$gethostname, $getmypid] = $this->serviceInstanceSeams($calls, pid: $pid);
        $functionExists = static fn (string $name): bool => !\in_array($name, $missing, true) && \function_exists($name);

        $attributes = $this->rootAttributes($this->bootstrap([], functionExists: $functionExists, gethostname: $gethostname, getmypid: $getmypid, constants: $this->wpCliConstants()));

        $this->assertSame($expected, $attributes['process.pid'] ?? null);
        $this->assertSame(RequestContext::WpCli->value, $attributes[RequestContext::ATTRIBUTE]);
        $this->assertSame($called, $calls);
    }

    #[Test]
    public function theWpCliRootReadsThisProcessesIdByDefault(): void
    {
        $this->assertSame(\getmypid(), $this->rootAttributes($this->bootstrap([], constants: $this->wpCliConstants()))['process.pid']);
    }

    /**
     * The real call under disable_functions=getmypid, in a child process that defines WP_CLI for real: PHP removes a
     * disabled function, so calling it is an Error that failed the WP-CLI boot, which no seam can show. The builder is
     * built by fromEnvironment(), PHP's own seams behind it; its reader answers nothing, so that the parent's
     * environment cannot turn the boot off.
     */
    #[Test]
    public function aHostDisablingGetmypidBuildsTheWpCliRootWithoutTheProcessId(): void
    {
        $code = 'require $argv[1]; \define("WP_CLI", true);'
            . '$tracer = \n5s\WpObservability\Bootstrap::fromEnvironment(static fn (string $name): ?string => null)->boot();'
            . 'echo \json_encode([\function_exists("getmypid"), $tracer?->getRootSpan()->getAttributes()->toArray()]);';

        [$exit, $output, $errors] = Process::run([\PHP_BINARY, '-d', 'disable_functions=getmypid', '-r', $code, '--', \dirname(__DIR__, 2) . '/vendor/autoload.php']);

        $this->assertSame(0, $exit, $errors);
        $this->assertSame('', $errors);
        $this->assertSame([false, [RequestContext::ATTRIBUTE => RequestContext::WpCli->value]], \json_decode($output, true, flags: \JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function theOptionReadsThisProcessesHostAndIdByDefault(): void
    {
        $logger = new TestLogger();
        $host = \gethostname();
        $pid = \getmypid();
        $this->assertIsString($host);
        $this->assertIsInt($pid);

        $ids = $this->bootServiceInstance(static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap->withServiceInstance(), $logger);

        $id = ResourceInfo::createServiceInstanceId($host, $pid);
        $this->assertSame(['logs' => $id, 'traces' => $id], $ids);
        $this->assertSame([], $logger->records);
    }

    /**
     * A builder whose header seam records what the boot sends: Bootstrap's private constructor takes headers_sent() and
     * header() for the tests, called from a closure bound to the class; fromEnvironment() leaves PHP's own.
     *
     * @param array<string, string> $variables
     * @param ?\Closure(string): bool $functionExists the function_exists() seam, PHP's own by default
     * @param ?\Closure(): (string|false) $gethostname the gethostname() seam, PHP's own by default
     * @param ?\Closure(): (int|false) $getmypid the getmypid() seam, PHP's own by default
     * @param ?array<string, mixed> $constants the WordPress constants the boot sees, by name, through the defined() and
     *                                         constant() seams: the context, the resource, the phases, the bootstrap
     *                                         boundary, the cron collector, SAVEQUERIES and the directories of the
     *                                         attribution. Still read from the process: the drop-in collector's
     *                                         WP_CONTENT_DIR, and whatever WordPress itself reads (under Mantle, a
     *                                         real install). Null for the process's own
     */
    private function bootstrap(array $variables, bool $headersSent = false, ?\Closure $header = null, ?\Closure $functionExists = null, ?\Closure $gethostname = null, ?\Closure $getmypid = null, ?\Closure $getrusage = null, bool $isThreadSafe = \ZEND_THREAD_SAFE, ?array $constants = null): Bootstrap
    {
        // A boot under WP-CLI builds the WP-CLI collector, which writes TRACEPARENT and TRACESTATE into the process's
        // environment for child processes: tearDown() puts both back.
        if ((bool) ($constants['WP_CLI'] ?? false)) {
            foreach ([WpCliCollector::TRACEPARENT, WpCliCollector::TRACESTATE] as $name) {
                if (!\array_key_exists($name, $this->environment)) {
                    $this->environment[$name] = \getenv($name);
                }
            }
        }
        $defined = $constants === null ? null : static fn (string $name): bool => \array_key_exists($name, $constants);
        $constant = $constants === null ? null : static fn (string $name): mixed => $constants[$name] ?? null;
        // The define() seam: a boot that builds the SQL collector defines SAVEQUERIES, which would stay in the process.
        $define = function (string $name, bool $value): bool {
            $this->defines[] = [$name, $value];

            return true;
        };
        $create = \Closure::bind(static fn (\Closure $env, \Closure $headersSent, \Closure $header, ?\Closure $functionExists, ?\Closure $gethostname, ?\Closure $getmypid): Bootstrap => new Bootstrap($env, $headersSent, $header, $functionExists, $gethostname, $getmypid, $define, $defined, $constant, $getrusage, $isThreadSafe), null, Bootstrap::class);
        $this->assertInstanceOf(\Closure::class, $create);

        return $create(
            $this->env($variables),
            function () use ($headersSent): bool {
                ++$this->headersSentCalls;

                return $headersSent;
            },
            $header ?? function (string $value, bool $replace): void {
                $this->headers[] = [$value, $replace];
            },
            $functionExists,
            $gethostname,
            $getmypid,
        );
    }

    #[Test]
    public function theHeaderIsTheLastStepOfASuccessfulBoot(): void
    {
        // Sent once the boot cannot fail any more: the wired Observability is already set.
        $tracers = [];
        $tracer = $this->bootstrap(['OTEL_EXPERIMENTAL_RESPONSE_PROPAGATORS' => 'servertiming'], header: static function () use (&$tracers): void {
            $tracers[] = Observability::get()->getTracer();
        })->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertSame([$tracer], $tracers);
        $tracer->end();
    }

    #[Test]
    public function aBootFailingAfterTheRootStartedSendsNothing(): void
    {
        // A hook entry no collector can add to: under rethrow, a registration in attach() throws, and the boot fails
        // after the root started. No trace will be exported, so no context is sent for one.
        if (!\is_array($GLOBALS['wp_filter'] ?? null)) {
            $GLOBALS['wp_filter'] = [];
        }
        $GLOBALS['wp_filter']['shutdown'] = new \stdClass();
        $thrown = null;

        try {
            $this->bootstrap(['OTEL_EXPERIMENTAL_RESPONSE_PROPAGATORS' => 'servertiming'])->withLogger(new TestLogger())->withRethrow()->boot();
        } catch (\Throwable $throwable) {
            $thrown = $throwable;
        }

        $this->assertInstanceOf(\Throwable::class, $thrown, 'attach() failed');
        $this->assertSame([], $this->headers);
        $this->assertSame(0, $this->headersSentCalls);
    }

    #[Test]
    public function theServerTimingPropagatorSendsTheRootContextOnceAtBoot(): void
    {
        $tracer = $this->bootstrap(['OTEL_EXPERIMENTAL_RESPONSE_PROPAGATORS' => 'servertiming'])->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $value = \sprintf('Server-Timing: traceparent;desc="00-%s-%s-01"', $tracer->getTraceId()->toString(), $tracer->getRootSpan()->getSpanId()->toString());
        // Not replacing: a field next to the one withServerTiming() or a plugin writes.
        $this->assertSame([[$value, false]], $this->headers);
        $this->assertSame(1, $this->headersSentCalls);
        $tracer->end();
    }

    /** @return iterable<string, array{array<string, string>, string, string}> */
    public static function propagatedFlags(): iterable
    {
        // The flag says what the boot decided, which a parent-based sampler takes from the incoming traceparent.
        yield 'parent-based, unsampled parent' => [[], '00', '00'];
        yield 'parent-based, sampled parent' => [[], '01', '01'];
        yield 'parent-based always off, sampled parent' => [['OTEL_TRACES_SAMPLER' => 'parentbased_always_off'], '01', '01'];
        yield 'always on, unsampled parent' => [['OTEL_TRACES_SAMPLER' => 'always_on'], '00', '01'];
        yield 'always off, sampled parent' => [['OTEL_TRACES_SAMPLER' => 'always_off'], '01', '00'];
        yield 'ratio of zero, sampled parent' => [['OTEL_TRACES_SAMPLER' => 'traceidratio', 'OTEL_TRACES_SAMPLER_ARG' => '0'], '01', '00'];
        yield 'parent-based ratio of zero, sampled parent' => [['OTEL_TRACES_SAMPLER' => 'parentbased_traceidratio', 'OTEL_TRACES_SAMPLER_ARG' => '0'], '01', '01'];
    }

    /** @param array<string, string> $variables */
    #[Test]
    #[DataProvider('propagatedFlags')]
    public function theFieldCarriesTheInheritedTraceIdTheRootIdAndTheBootDecision(array $variables, string $incoming, string $flags): void
    {
        $_SERVER['HTTP_TRACEPARENT'] = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-' . $incoming;

        $tracer = $this->bootstrap($variables + ['OTEL_EXPERIMENTAL_RESPONSE_PROPAGATORS' => 'servertiming'])->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $root = $tracer->getRootSpan()->getSpanId()->toString();
        $this->assertNotSame('00f067aa0ba902b7', $root);
        // The root's own id, never the incoming parent's: the browser's spans become children of this request.
        $this->assertSame([[\sprintf('Server-Timing: traceparent;desc="00-4bf92f3577b34da6a3ce929d0e0e4736-%s-%s"', $root, $flags), false]], $this->headers);
        $tracer->end();
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function responsePropagatorsOff(): iterable
    {
        yield 'unset' => [[]];
        yield 'none' => [['OTEL_EXPERIMENTAL_RESPONSE_PROPAGATORS' => 'none']];
        yield 'an entry the package does not write' => [['OTEL_EXPERIMENTAL_RESPONSE_PROPAGATORS' => 'traceresponse']];
        yield 'malformed' => [['OTEL_EXPERIMENTAL_RESPONSE_PROPAGATORS' => ' , ;servertiming']];
    }

    /** @param array<string, string> $variables */
    #[Test]
    #[DataProvider('responsePropagatorsOff')]
    public function withoutTheServerTimingPropagatorNothingIsSent(array $variables): void
    {
        $tracer = $this->bootstrap($variables)->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertSame([], $this->headers);
        $this->assertSame(0, $this->headersSentCalls);
        $tracer->end();
    }

    #[Test]
    public function withServerTimingAloneSendsNothingAtBoot(): void
    {
        // The phase durations go through their emitter, behind its gate; the boot itself sends nothing.
        $tracer = $this->bootstrap([])->withServerTiming(static fn (): bool => true)->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertSame([], $this->headers);
        $tracer->end();
    }

    #[Test]
    public function nothingIsSentOnceTheHeadersHaveBeenSent(): void
    {
        $logger = new TestLogger();
        $tracer = $this->bootstrap(['OTEL_EXPERIMENTAL_RESPONSE_PROPAGATORS' => 'servertiming'], headersSent: true)->withLogger($logger)->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertSame(1, $this->headersSentCalls);
        $this->assertSame([], $this->headers);
        $this->assertSame([], $logger->records);
        $tracer->end();
    }

    #[Test]
    public function aDisabledBootSendsNothing(): void
    {
        $tracer = $this->bootstrap(['OTEL_SDK_DISABLED' => 'true', 'OTEL_EXPERIMENTAL_RESPONSE_PROPAGATORS' => 'servertiming'])->boot();

        $this->assertNull($tracer);
        $this->assertSame(0, $this->headersSentCalls);
        $this->assertSame([], $this->headers);
    }

    #[Test]
    public function aBootFailingBeforeTheRootStartsSendsNothing(): void
    {
        $tracer = $this->bootstrap(['OTEL_EXPERIMENTAL_RESPONSE_PROPAGATORS' => 'servertiming'])->withSpansLimit(-1)->withLogger(new TestLogger())->boot();

        $this->assertNull($tracer);
        $this->assertSame([], $this->headers);
    }

    #[Test]
    public function aFailingHeaderCostsTheHeaderOnly(): void
    {
        // A site error handler that turns header()'s warning into an exception.
        $logger = new TestLogger();
        $tracer = $this->bootstrap(['OTEL_EXPERIMENTAL_RESPONSE_PROPAGATORS' => 'servertiming'], header: static function (): never {
            throw new \ErrorException('Cannot modify header information');
        })->withLogger($logger)->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertTrue($logger->hasErrorThatContains('Cannot modify header information'));
        $this->assertSame($tracer, Observability::get()->getTracer(), 'the boot went on');
        $tracer->end();
    }

    #[Test]
    public function theFieldIsSentInARestRequestToo(): void
    {
        $_SERVER['REQUEST_URI'] = '/wp-json/wp/v2/posts';

        $tracer = $this->bootstrap(['OTEL_EXPERIMENTAL_RESPONSE_PROPAGATORS' => 'servertiming'])->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertSame(RequestContext::Rest, RequestContext::fromSpan($tracer->getRootSpan()));
        $this->assertCount(1, $this->headers);
        $tracer->end();
    }

    #[Test]
    public function fromEnvironmentSendsThroughPhpsOwnFunctions(): void
    {
        // header() is silent under the CLI, before any output: the default seam runs without a warning.
        $logger = new TestLogger();
        $tracer = Bootstrap::fromEnvironment($this->env(['OTEL_EXPERIMENTAL_RESPONSE_PROPAGATORS' => 'servertiming']))->withLogger($logger)->boot();

        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertSame([], $logger->records);
        $tracer->end();
    }

    /** @return array<string, int> the callbacks at PHP_INT_MIN on the two script hooks, by hook */
    private function scriptHookCallbacks(): array
    {
        return [
            'wp_print_scripts' => \count($this->callbacks('wp_print_scripts', \PHP_INT_MIN)),
            'admin_print_scripts' => \count($this->callbacks('admin_print_scripts', \PHP_INT_MIN)),
        ];
    }

    /** @return iterable<string, array{?bool, ?bool, int}> */
    public static function metaOptions(): iterable
    {
        yield 'neither called' => [null, null, 0];
        yield 'the trace context on' => [true, null, 1];
        yield 'the name on' => [null, true, 1];
        // One emitter prints both: one callback per hook.
        yield 'both on' => [true, true, 1];
        yield 'both turned off' => [false, false, 0];
        yield 'the name turned off' => [true, false, 1];
        yield 'the trace context turned off' => [false, true, 1];
    }

    #[Test]
    #[DataProvider('metaOptions')]
    public function theMetaOptionsRegisterOneEmitterOnBothScriptHooks(?bool $tracePropagation, ?bool $transactionName, int $added): void
    {
        $withoutTheOptions = $this->bootAndCount(Bootstrap::fromEnvironment($this->env([])));
        $before = $this->scriptHookCallbacks();
        $bootstrap = Bootstrap::fromEnvironment($this->env([]));
        if ($tracePropagation !== null) {
            $bootstrap->withTracePropagationMeta($tracePropagation);
        }
        if ($transactionName !== null) {
            $bootstrap->withTransactionNameMeta($transactionName);
        }

        $detailHooks = $this->bootAndCount($bootstrap);

        $after = $this->scriptHookCallbacks();
        $this->assertSame($added, $after['wp_print_scripts'] - $before['wp_print_scripts']);
        $this->assertSame($added, $after['admin_print_scripts'] - $before['admin_print_scripts']);
        $this->assertSame($withoutTheOptions, $detailHooks, 'the detail collectors as without the options');
    }

    #[Test]
    public function theEmittersAreRegisteredOnlyOnceTheCollectorsAreAttached(): void
    {
        // A boot whose attach() fails registers no emitter: no meta or header for a trace nobody will end.
        $before = [...$this->scriptHookCallbacks(), 'template_redirect' => \count($this->callbacks('template_redirect', \PHP_INT_MAX))];
        if (!\is_array($GLOBALS['wp_filter'] ?? null)) {
            $GLOBALS['wp_filter'] = [];
        }
        $GLOBALS['wp_filter']['shutdown'] = new \stdClass();
        $thrown = null;

        try {
            $this->bootstrap([])
                ->withServerTiming(static fn (): bool => true)
                ->withTracePropagationMeta()
                ->withTransactionNameMeta()
                ->withLogger(new TestLogger())
                ->withRethrow()
                ->boot();
        } catch (\Throwable $throwable) {
            $thrown = $throwable;
        }

        $this->assertInstanceOf(\Throwable::class, $thrown, 'attach() failed');
        $this->assertSame($before, [...$this->scriptHookCallbacks(), 'template_redirect' => \count($this->callbacks('template_redirect', \PHP_INT_MAX))]);
    }

    /** The login screen: its namer needs no WordPress for the default action, and names it login.login. */
    private function loginRequest(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['SCRIPT_NAME'] = '/wp-login.php';
        $_SERVER['REQUEST_URI'] = '/wp-login.php';
    }

    /** What the emitter registered on a script hook prints when it fires. */
    private function printHead(string $hook = 'wp_print_scripts'): string
    {
        $emitter = $this->registered($hook, \PHP_INT_MIN);
        \ob_start();
        $emitter();

        return (string) \ob_get_clean();
    }

    /** @return iterable<string, array{bool}> */
    public static function sampled(): iterable
    {
        yield 'sampled' => [true];
        yield 'not sampled' => [false];
    }

    #[Test]
    #[DataProvider('sampled')]
    public function theNameMetaNamesTheRequestAtTheHead(bool $sampled): void
    {
        $this->loginRequest();
        $tracer = $this->bootstrap($sampled ? [] : ['OTEL_TRACES_SAMPLER' => 'always_off'])->withTransactionNameMeta()->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->assertSame($sampled, $tracer->isSampled());
        $this->assertSame('GET', $tracer->getRootSpan()->getName(), 'named at the end of the request without the meta');

        $printed = $this->printHead();

        $this->assertSame('<meta name="transaction-name" content="login.login">' . "\n", $printed);
        $this->assertSame('GET login.login', $tracer->getRootSpan()->getName(), 'the namers ran at the head');
        $this->assertSame('login', $tracer->getRootSpan()->getAttributes()->get('wp.login.action'));
        $tracer->end();
    }

    #[Test]
    public function theNameTheSiteSetIsAppliedAfterTheBuiltInNamersAtTheHead(): void
    {
        // As in handleShutdown(): the login namer acts, then Observability gives back the name the site set.
        $this->loginRequest();
        $tracer = $this->bootstrap([])->withTransactionNameMeta()->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);
        Observability::get()->setTransactionName('account.sign-in');

        $printed = $this->printHead('admin_print_scripts');

        $this->assertSame('<meta name="transaction-name" content="account.sign-in">' . "\n", $printed);
        $this->assertSame('account.sign-in', $tracer->getRootSpan()->getName());
        $tracer->end();
    }

    #[Test]
    public function bothMetasArePrintedTheTraceContextFirst(): void
    {
        $this->loginRequest();
        $tracer = $this->bootstrap([])->withTransactionNameMeta()->withTracePropagationMeta()->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);

        $printed = $this->printHead();

        $traceparent = \sprintf('00-%s-%s-01', $tracer->getTraceId()->toString(), $tracer->getRootSpan()->getSpanId()->toString());
        $this->assertSame('<meta name="traceparent" content="' . $traceparent . '">' . "\n" . '<meta name="transaction-name" content="login.login">' . "\n", $printed);
        $tracer->end();
    }

    #[Test]
    public function aFiringBeforeTheRequestIsNamedPrintsNothingAndLeavesTheLatch(): void
    {
        // A front request before `wp`: the template namer has nothing to name, the root keeps its method. Under the
        // Mantle bootstrap an earlier test may have fired `wp`.
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $wp = $GLOBALS['wp_actions']['wp'] ?? null;
        unset($GLOBALS['wp_actions']['wp']);
        try {
            $tracer = $this->bootstrap([])->withTransactionNameMeta()->boot();
            $this->assertInstanceOf(Tracer::class, $tracer);
            $this->assertSame(RequestContext::Front, RequestContext::fromSpan($tracer->getRootSpan()));

            $this->assertSame('', $this->printHead());
            Observability::get()->setTransactionName('GET shop');

            $this->assertSame('<meta name="transaction-name" content="shop">' . "\n", $this->printHead(), 'the latch was left');
            $tracer->end();
        } finally {
            if ($wp !== null) {
                $GLOBALS['wp_actions']['wp'] = $wp;
            }
        }
    }

    #[Test]
    public function theMetaPrintsTheContextTheHeaderSends(): void
    {
        $tracer = $this->bootstrap(['OTEL_EXPERIMENTAL_RESPONSE_PROPAGATORS' => 'servertiming'])->withTracePropagationMeta()->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);
        $meta = $this->registered('wp_print_scripts', \PHP_INT_MIN);

        \ob_start();
        $meta();
        $printed = (string) \ob_get_clean();

        $this->assertCount(1, $this->headers);
        $this->assertSame(1, \preg_match('/desc="([^"]+)"/', $this->headers[0][0], $header));
        $this->assertSame(\sprintf('<meta name="traceparent" content="%s">' . "\n", $header[1]), $printed);
        $tracer->end();
    }

    #[Test]
    public function theMetaNeedsNoResponsePropagator(): void
    {
        $tracer = $this->bootstrap([])->withTracePropagationMeta()->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);
        $meta = $this->registered('admin_print_scripts', \PHP_INT_MIN);

        \ob_start();
        $meta();
        $printed = (string) \ob_get_clean();

        $this->assertSame([], $this->headers);
        $this->assertStringStartsWith('<meta name="traceparent" content="00-' . $tracer->getTraceId()->toString() . '-', $printed);
        $tracer->end();
    }

    /** @param array<string, string> $variables */
    #[Test]
    #[DataProvider('samplingDecisions')]
    public function everyBootRegistersTheHandlersOnBothStacksAndChecksAtFiveHooks(array $variables): void
    {
        $errors = \count(ErrorHandlerState::getErrorHandlers());
        $exceptions = \count(ErrorHandlerState::getExceptionHandlers());
        $without = $this->bootAndCount(Bootstrap::fromEnvironment($this->env($variables))->withErrorHandler(false));
        $this->assertCount($errors, ErrorHandlerState::getErrorHandlers());
        $this->assertCount($exceptions, ErrorHandlerState::getExceptionHandlers());

        $with = $this->bootAndCount(Bootstrap::fromEnvironment($this->env($variables)));

        $handlers = ErrorHandlerState::getErrorHandlers();
        $this->assertCount($errors + 1, $handlers);
        $this->assertTrue(ErrorHandlerState::isPackage(\end($handlers)));
        $this->assertCount($exceptions + 1, ErrorHandlerState::getExceptionHandlers());
        $expected = $without;
        foreach (ErrorCollector::HOOKS as $hook) {
            ++$expected[$hook];
        }
        $this->assertSame($expected, $with);
    }

    #[Test]
    public function withoutTheHandlersRecordExceptionStillRecords(): void
    {
        $tracer = Bootstrap::fromEnvironment($this->env([]))->withRethrow()->withErrorHandler(false)->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);
        $processor = new RecordingProcessor();
        $tracer->addSpanProcessor($processor);

        Observability::get()->recordException(new \RuntimeException('handled'));
        $tracer->end();

        $root = $processor->spans[\count($processor->spans) - 1];
        $this->assertSame(['handled'], \array_map(static fn (SpanEvent $event): ?string => $event->exception?->message, $root->events));
    }

    #[Test]
    #[WithoutErrorHandler]
    public function theLevelsTheLimitAndTheSitesLoggerReachTheCapture(): void
    {
        \set_error_handler(static fn (): bool => true); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- a bottom handler of the test's own, which ErrorHandlerState::reset() keeps: popped below.
        $site = new TestLogger();
        $reporting = \error_reporting(\E_ALL); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting -- restored below.
        try {
            $tracer = Bootstrap::fromEnvironment($this->env([]))->withRethrow()->withErrorLevels(\E_USER_WARNING)->withErrorsLimit(1)->withErrorLogger($site)->boot();
            $this->assertInstanceOf(Tracer::class, $tracer);
            $processor = new RecordingProcessor();
            $tracer->addSpanProcessor($processor);
            $top = \set_error_handler(static fn (): bool => false); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- reads the top.
            \restore_error_handler();
            $this->assertIsCallable($top);

            $top(\E_USER_NOTICE, 'outside the levels', '/srv/www/file.php', 1);
            $top(\E_USER_WARNING, 'captured', '/srv/www/file.php', 2);
            $top(\E_USER_WARNING, 'past the limit', '/srv/www/file.php', 3);
            $tracer->end();
        } finally {
            \error_reporting($reporting); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting -- restores the mask.
            ErrorHandlerState::reset();
            \restore_error_handler();
        }

        $root = $processor->spans[\count($processor->spans) - 1];
        $this->assertSame(['captured'], \array_map(static fn (SpanEvent $event): ?string => $event->exception?->message, $root->events));
        $this->assertSame(['captured'], \array_column($site->records, 'message'));
    }

    /**
     * A site's logger that hands every record to the package's PSR-3 logger, as a Monolog handler forwarding to
     * Observability::getLogger() would: a captured error reaches the package once, as the collector's record, never a
     * second time through the logger it fed. The loop guard is the collector's flag, which Bootstrap passes to the
     * PsrLogger it builds.
     */
    #[Test]
    #[WithoutErrorHandler]
    public function aSitesLoggerForwardingToThePackagesLoggerGivesOneRecordPerCapturedError(): void
    {
        \set_error_handler(static fn (): bool => true); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- a bottom handler of the test's own, which ErrorHandlerState::reset() keeps: popped below.
        $site = new class extends AbstractLogger {
            public int $calls = 0;

            /** @param array<mixed> $context */
            public function log(mixed $level, string|\Stringable $message, array $context = []): void
            {
                ++$this->calls;
                Observability::get()->getLogger()->log($level, $message, $context);
            }
        };
        $records = new RecordingLogRecordProcessor();
        $reporting = \error_reporting(\E_ALL); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting -- restored below.
        try {
            $tracer = Bootstrap::fromEnvironment($this->env([]))->withRethrow()->withErrorLogger($site)->boot();
            $this->assertInstanceOf(Tracer::class, $tracer);
            Observability::get()->addLogRecordProcessor($records);
            $top = \set_error_handler(static fn (): bool => false); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- reads the top.
            \restore_error_handler();
            $this->assertIsCallable($top);

            $top(\E_USER_WARNING, 'first', '/srv/www/file.php', 1);
            $top(\E_USER_NOTICE, 'second', '/srv/www/file.php', 2);
            $top(\E_USER_WARNING, 'first', '/srv/www/file.php', 1);
            $this->assertSame([], $records->records, 'nothing came back through the package\'s logger while the site\'s logger was called');
            // What ShutdownHandler::handleShutdown() does in the final step, which never runs in-process.
            $errors = (new \ReflectionProperty(Observability::class, 'errors'))->getValue(Observability::get());
            $this->assertInstanceOf(ErrorCollector::class, $errors);
            $errors->end();
            Observability::get()->getLogger()->info('outside a captured error');
            $tracer->end();
        } finally {
            \error_reporting($reporting); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting -- restores the mask.
            ErrorHandlerState::reset();
            \restore_error_handler();
        }

        $this->assertSame(2, $site->calls, 'the repeat is not logged again');
        $this->assertSame(['Warning: first', 'Notice: second', 'outside a captured error'], \array_map(static fn (LogRecord $record): string => $record->body, $records->records));
        $this->assertSame([SpanEvent::EXCEPTION_EVENT_NAME, SpanEvent::EXCEPTION_EVENT_NAME, null], \array_map(static fn (LogRecord $record): ?string => $record->eventName, $records->records));
        $this->assertSame(2, $records->records[0]->attributes->get('log_count'));
    }

    #[Test]
    public function aNegativeErrorsLimitFailsTheBootInsideRescue(): void
    {
        $logger = new TestLogger();
        $errors = \count(ErrorHandlerState::getErrorHandlers());

        $tracer = Bootstrap::fromEnvironment($this->env([]))->withLogger($logger)->withErrorsLimit(-1)->boot();

        $this->assertNull($tracer);
        $this->assertTrue($logger->hasErrorThatContains('withErrorsLimit() takes 0 or more errors, -1 given.'));
        $this->assertCount($errors, ErrorHandlerState::getErrorHandlers());
    }

    /**
     * The hooks only a log channel listens to, each at PHP_INT_MIN. The http and db channels have none of their own:
     * they are consumers of the HTTP and SQL collectors (theHttpChannelIsAConsumerOfTheOneHttpCollector(),
     * theDbChannelAloneAddsNoHookAndDefinesNothing()).
     */
    private const array CHANNEL_HOOKS = ['wp_mail_failed', 'automatic_updates_complete', 'cron_reschedule_event_error', 'cron_unschedule_event_error'];

    /**
     * The callbacks a boot added at PHP_INT_MIN on the hooks of the log channels, by hook; and the recorder the REST
     * collector was given, read through a closure bound to the class.
     *
     * @return array{array<string, int>, ?ChannelLogger}
     */
    private function bootChannels(Bootstrap $bootstrap): array
    {
        $before = [];
        foreach (self::CHANNEL_HOOKS as $hook) {
            $before[$hook] = \count($this->callbacks($hook, \PHP_INT_MIN));
        }
        $tracer = $bootstrap->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);
        $added = [];
        foreach (self::CHANNEL_HOOKS as $hook) {
            $added[$hook] = \count($this->callbacks($hook, \PHP_INT_MIN)) - $before[$hook];
        }
        $rest = $this->findCollector(\Closure::fromCallable($this->registered('rest_request_after_callbacks', \PHP_INT_MAX)), RestCollector::class);
        $this->assertInstanceOf(RestCollector::class, $rest);
        $tracer->end();
        Observability::set(null);

        return [$added, $this->getChannelLogger($rest)];
    }

    /** The recorder a collector holds, read through a closure bound to its class. */
    private function getChannelLogger(object $collector): ?ChannelLogger
    {
        $read = \Closure::bind(static fn (object $collector): mixed => $collector->logger, null, $collector::class);
        $this->assertInstanceOf(\Closure::class, $read);
        $logger = $read($collector);
        $this->assertTrue($logger === null || $logger instanceof ChannelLogger);

        return $logger;
    }

    #[Test]
    public function withoutLogChannelsNothingListensToTheirHooks(): void
    {
        [$added, $rest] = $this->bootChannels(Bootstrap::fromEnvironment($this->env([])));

        $this->assertSame(\array_fill_keys(self::CHANNEL_HOOKS, 0), $added);
        $this->assertNull($rest, 'the REST collector still fails a dispatch\'s span, and records nothing');
    }

    #[Test]
    public function withLogChannelsCalledWithoutAChannelTurnsNothingOn(): void
    {
        [$added, $rest] = $this->bootChannels(Bootstrap::fromEnvironment($this->env([]))->withLogChannels(Channel::Mail)->withLogChannels());

        $this->assertSame(\array_fill_keys(self::CHANNEL_HOOKS, 0), $added, 'a later call replaces an earlier one');
        $this->assertNull($rest);
    }

    /** @return iterable<string, array{list<Channel>, array<string, int>, bool}> */
    public static function logChannels(): iterable
    {
        $none = \array_fill_keys(self::CHANNEL_HOOKS, 0);
        yield 'mail' => [[Channel::Mail], \array_replace($none, ['wp_mail_failed' => 1]), false];
        yield 'update' => [[Channel::Update], \array_replace($none, ['automatic_updates_complete' => 1]), false];
        yield 'cron' => [[Channel::Cron], \array_replace($none, ['cron_reschedule_event_error' => 1, 'cron_unschedule_event_error' => 1]), false];
        yield 'rest' => [[Channel::Rest], $none, true];
        yield 'db and http' => [[Channel::Db, Channel::Http], $none, false];
        yield 'mail given twice, then cron' => [[Channel::Mail, Channel::Mail, Channel::Cron], \array_replace($none, ['wp_mail_failed' => 1, 'cron_reschedule_event_error' => 1, 'cron_unschedule_event_error' => 1]), false];
        yield 'every channel' => [Channel::cases(), \array_fill_keys(self::CHANNEL_HOOKS, 1), true];
    }

    /**
     * @param list<Channel> $channels
     * @param array<string, int> $expected
     */
    #[Test]
    #[DataProvider('logChannels')]
    public function eachLogChannelListensOnlyToItsOwnHooks(array $channels, array $expected, bool $isRest): void
    {
        [$added, $rest] = $this->bootChannels(Bootstrap::fromEnvironment($this->env([]))->withLogChannels(...$channels));

        $this->assertSame($expected, $added);
        $this->assertSame($isRest, $rest instanceof ChannelLogger);
    }

    #[Test]
    public function theLogChannelsWorkOnAnUnsampledBoot(): void
    {
        [$added, $rest] = $this->bootChannels(Bootstrap::fromEnvironment($this->env(['OTEL_TRACES_SAMPLER' => 'always_off']))->withLogChannels(...Channel::cases()));

        $this->assertSame(\array_fill_keys(self::CHANNEL_HOOKS, 1), $added);
        $this->assertInstanceOf(ChannelLogger::class, $rest);
    }

    #[Test]
    public function aFailedMailReachesTheBootsLoggerThroughTheRecorderEnd(): void
    {
        $tracer = Bootstrap::fromEnvironment($this->env([]))->withLogChannels(Channel::Mail, Channel::Rest)->withRethrow()->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);
        $processor = new RecordingLogRecordProcessor();
        Observability::get()->addLogRecordProcessor($processor);
        $listener = $this->registered('wp_mail_failed', \PHP_INT_MIN);
        $mail = $this->findCollector(\Closure::fromCallable($listener), MailCollector::class);
        $this->assertInstanceOf(MailCollector::class, $mail);
        $channels = $this->getChannelLogger($mail);
        $this->assertInstanceOf(ChannelLogger::class, $channels);
        $rest = $this->findCollector(\Closure::fromCallable($this->registered('rest_request_after_callbacks', \PHP_INT_MAX)), RestCollector::class);
        $this->assertInstanceOf(RestCollector::class, $rest);

        $listener(new \WP_Error('wp_mail_failed', 'Could not instantiate mail function.'));
        $channels->end();

        $this->assertSame($channels, $this->getChannelLogger($rest), 'one recorder per boot');
        $this->assertCount(1, $processor->records);
        $this->assertSame('mail', $processor->records[0]->scopeName);
        $this->assertSame('wp_mail_failed: Could not instantiate mail function.', $processor->records[0]->body);
        $this->assertSame($tracer->getTraceId(), $processor->records[0]->traceId);
        $tracer->end();
    }

    /** @return iterable<string, array{Channel, string}> each channel and the body of its record without messages */
    public static function channelsWithoutMessages(): iterable
    {
        yield 'mail' => [Channel::Mail, 'wp_mail_failed'];
        yield 'update' => [Channel::Update, 'download_failed'];
        yield 'cron' => [Channel::Cron, 'Cron reschedule event error for hook: acme_sync, Error code: could_not_set'];
        yield 'rest' => [Channel::Rest, 'acme_failed'];
        yield 'http' => [Channel::Http, 'http_request_failed: GET api.example.com'];
        yield 'db' => [Channel::Db, 'WordPress database error for query SELECT * FROM wp_missing WHERE secret = ?'];
    }

    /**
     * Through a real boot with withExceptionMessages(false): every channel's collector got the configured message rule,
     * so the message a failure carries never leaves, on the record nor on the REST dispatch span. Each failure is fired
     * through the boot's own listener; db's end() reads a MySQL connection's text.
     */
    #[Test]
    #[DataProvider('channelsWithoutMessages')]
    public function withoutMessagesNoChannelExportsTheMessageOfAFailure(Channel $channel, string $body): void
    {
        if ($channel === Channel::Rest && !\function_exists('rest_convert_error_to_response')) {
            $this->markTestSkipped('The REST channel reads the status through WordPress\'s rest_convert_error_to_response().');
        }
        $tracer = $this->bootstrap([])->withExceptionMessages(false)->withLogChannels($channel)->withSqlQueriesSampleRate(1.0)->withRethrow()->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);
        $spans = new RecordingProcessor();
        $tracer->addSpanProcessor($spans);
        $processor = new RecordingLogRecordProcessor();
        Observability::get()->addLogRecordProcessor($processor);
        $message = 'planted message https://user:planted@api.example.com/?token=planted';
        $wpdb = $GLOBALS['wpdb'] ?? null;
        $errors = $GLOBALS['EZSQL_ERROR'] ?? null;

        try {
            $collector = match ($channel) {
                Channel::Mail => $this->fire('wp_mail_failed', \PHP_INT_MIN, MailCollector::class, new \WP_Error('wp_mail_failed', $message)),
                Channel::Update => $this->fire('automatic_updates_complete', \PHP_INT_MIN, UpdateCollector::class, ['plugin' => [(object) ['item' => (object) ['slug' => 'akismet'], 'result' => new \WP_Error('download_failed', $message)]]]),
                Channel::Cron => $this->fire('cron_reschedule_event_error', \PHP_INT_MIN, CronCollector::class, new \WP_Error('could_not_set', $message), 'acme_sync'),
                Channel::Rest => $this->failDispatch($message),
                Channel::Http => $this->fire('http_api_debug', \PHP_INT_MIN, HttpCollector::class, new \WP_Error('http_request_failed', $message), 'response', 'WpOrg\Requests\Requests', ['method' => 'GET'], 'https://api.example.com/'),
                Channel::Db => $this->failQuery($message),
            };
            $channels = $this->getChannelLogger($collector);
            $this->assertInstanceOf(ChannelLogger::class, $channels);
            $channels->end();
            $tracer->end();
        } finally {
            $GLOBALS['wpdb'] = $wpdb;
            $GLOBALS['EZSQL_ERROR'] = $errors;
        }

        $this->assertCount(1, $processor->records);
        $this->assertSame($channel->value, $processor->records[0]->scopeName);
        $this->assertSame($body, $processor->records[0]->body);
        $this->assertStringNotContainsString('planted', \serialize($processor->records));
        if ($channel === Channel::Rest) {
            $dispatch = \array_values(\array_filter($spans->spans, static fn (SpanData $span): bool => $span->name === 'wp.rest.dispatch'));
            $this->assertCount(1, $dispatch);
            $this->assertSame(['Error', ''], [$dispatch[0]->status->code->name, $dispatch[0]->status->description]);
        }
    }

    /**
     * Calls the boot's listener on a hook with the arguments given, and returns the collector behind it.
     *
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    private function fire(string $hook, int $priority, string $class, mixed ...$arguments): object
    {
        $listener = $this->registered($hook, $priority);
        $collector = $this->findCollector(\Closure::fromCallable($listener), $class);
        $this->assertInstanceOf($class, $collector);
        $listener(...$arguments);

        return $collector;
    }

    /** A dispatch whose route answers a WP_Error without a status, through the boot's two REST listeners. */
    private function failDispatch(string $message): RestCollector
    {
        $request = new \WP_REST_Request('POST', '/acme/v1/import');
        // The boot's two callbacks at PHP_INT_MIN: the start of the dispatch, then the arming of its short-circuit end.
        $callbacks = $this->callbacks('rest_pre_dispatch', \PHP_INT_MIN);
        $start = $callbacks[\count($callbacks) - 2] ?? null;
        $this->assertIsCallable($start);
        $start(null, null, $request);

        return $this->fire('rest_request_after_callbacks', \PHP_INT_MAX, RestCollector::class, new \WP_Error('acme_failed', $message), [], $request);
    }

    /** A failed query on a MySQL connection, its text planted, read by the end of the boot's SQL collector. */
    private function failQuery(string $message): SqlCollector
    {
        $collector = $this->findCollector(\Closure::fromCallable($this->registered('log_query_custom_data', \PHP_INT_MIN)), SqlCollector::class);
        $this->assertInstanceOf(SqlCollector::class, $collector);
        $GLOBALS['wpdb'] = new class (\mysqli_init()) { // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_init -- a handle of the class wpdb holds, never connected.
            public mixed $error = null;

            public string $charset = 'utf8mb4';

            public string $dbname = 'site';

            public function __construct(public mixed $dbh)
            {
            }

            public function db_server_info(): string // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- wpdb's method name.
            {
                return '8.0.36';
            }
        };
        $GLOBALS['EZSQL_ERROR'] = [['query' => "SELECT * FROM wp_missing WHERE secret = 'planted'", 'error_str' => $message]];
        $collector->end();

        return $collector;
    }

    /**
     * The db channel on sampled boots: the SQL collector built for the drawn trace, and the one built for the SQL metric
     * on a trace not drawn, hold the recorder.
     *
     * @return iterable<string, array{\Closure(Bootstrap): Bootstrap}>
     */
    public static function sampledDbChannelBoots(): iterable
    {
        yield 'drawn for SQL' => [static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap->withSqlQueriesSampleRate(1.0)];
        yield 'not drawn, with the SQL metric' => [static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap->withSqlQueriesSampleRate(0.0)->withSqlQueriesMetrics()];
    }

    /** @param \Closure(Bootstrap): Bootstrap $configure */
    #[Test]
    #[DataProvider('sampledDbChannelBoots')]
    public function onASampledBootTheSqlCollectorHoldsTheDbChannel(\Closure $configure): void
    {
        // A request served over HTTP: without the Mantle bootstrap, which sets one, the CLI has no method, and the
        // collectors of a root without one get no meter, so the SQL metric would not arm its filter.
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $factory = new Psr17Factory();
        $bootstrap = $configure($this->bootstrap(['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT, 'OTEL_METRICS_EXPORTER' => 'otlp']))->withHttpClient($this->answering(), $factory, $factory);
        $tracer = $bootstrap->withLogChannels(Channel::Db)->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);
        $sql = $this->findCollector(\Closure::fromCallable($this->registered('log_query_custom_data', \PHP_INT_MIN)), SqlCollector::class);
        $tracer->end();
        Observability::set(null);

        $this->assertInstanceOf(SqlCollector::class, $sql);
        $this->assertInstanceOf(ChannelLogger::class, $this->getChannelLogger($sql));
    }

    /** The db channel alone, on an unsampled boot: the SQL collector it builds listens to no query and defines nothing. */
    #[Test]
    public function theDbChannelAloneAddsNoHookAndDefinesNothing(): void
    {
        $before = \count($this->callbacks('log_query_custom_data', \PHP_INT_MIN));

        $tracer = $this->bootstrap(['OTEL_TRACES_SAMPLER' => 'always_off'])->withLogChannels(Channel::Db)->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);
        $tracer->end();
        Observability::set(null);

        $this->assertCount($before, $this->callbacks('log_query_custom_data', \PHP_INT_MIN));
        $this->assertSame([], $this->defines, 'SAVEQUERIES left as the site left it');
    }

    /** The http channel on an unsampled boot: a failed call reaches the boot's logger, the recorder shared with every channel. */
    #[Test]
    public function aFailedCallReachesTheBootsLoggerThroughTheRecorderEnd(): void
    {
        $tracer = $this->bootstrap(['OTEL_TRACES_SAMPLER' => 'always_off', 'OTEL_PROPAGATORS' => 'none'])->withLogChannels(Channel::Http, Channel::Mail)->withRethrow()->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);
        $processor = new RecordingLogRecordProcessor();
        Observability::get()->addLogRecordProcessor($processor);
        $listener = $this->registered('http_api_debug', \PHP_INT_MIN);
        $http = $this->findCollector(\Closure::fromCallable($listener), HttpCollector::class);
        $this->assertInstanceOf(HttpCollector::class, $http);
        $channels = $this->getChannelLogger($http);
        $this->assertInstanceOf(ChannelLogger::class, $channels);
        $mail = $this->findCollector(\Closure::fromCallable($this->registered('wp_mail_failed', \PHP_INT_MIN)), MailCollector::class);
        $this->assertInstanceOf(MailCollector::class, $mail);

        $listener(new \WP_Error('http_request_failed', 'cURL error 7: Failed to connect'), 'response', 'WpOrg\Requests\Requests', ['method' => 'GET'], 'https://api.example.com/');
        $channels->end();
        $tracer->end();
        Observability::set(null);

        $this->assertSame($channels, $this->getChannelLogger($mail), 'one recorder per boot');
        $this->assertCount(1, $processor->records);
        $this->assertSame('http', $processor->records[0]->scopeName);
        $this->assertSame('cURL error 7: Failed to connect: GET api.example.com', $processor->records[0]->body);
        $this->assertFalse($processor->records[0]->sampled);
    }
}
