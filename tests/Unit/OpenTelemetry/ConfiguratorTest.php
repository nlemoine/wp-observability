<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\OpenTelemetry;

use ColinODell\PsrTestLogger\TestLogger;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\BacktraceFactory;
use n5s\WpObservability\Collector\CustomCollector;
use n5s\WpObservability\Exception\RuntimeException;
use n5s\WpObservability\Metrics\CustomMeter;
use n5s\WpObservability\Metrics\Meter;
use n5s\WpObservability\OpenTelemetry\Configurator;
use n5s\WpObservability\OpenTelemetry\Counter;
use n5s\WpObservability\OpenTelemetry\Histogram;
use n5s\WpObservability\OpenTelemetry\Meter as BridgeMeter;
use n5s\WpObservability\OpenTelemetry\MeterProvider;
use n5s\WpObservability\OpenTelemetry\Span;
use n5s\WpObservability\OpenTelemetry\SpanBuilder;
use n5s\WpObservability\OpenTelemetry\Tracer as BridgeTracer;
use n5s\WpObservability\OpenTelemetry\TracerProvider;
use n5s\WpObservability\Phase\Marks;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Tests\Fixtures\OpenTelemetry\FinalSpan;
use n5s\WpObservability\Tests\Fixtures\OpenTelemetry\GrownCounterInterface;
use n5s\WpObservability\Tests\Fixtures\OpenTelemetry\GrownMeterInterface;
use n5s\WpObservability\Tests\Fixtures\OpenTelemetry\GrownSpan;
use n5s\WpObservability\Tests\Fixtures\OpenTelemetry\GrownSpanBuilderInterface;
use n5s\WpObservability\Tests\Fixtures\OpenTelemetry\GrownTracerInterface;
use n5s\WpObservability\Tests\Fixtures\OpenTelemetry\KnownSpan;
use n5s\WpObservability\Tests\Fixtures\OpenTelemetry\StaticTracerInterface;
use n5s\WpObservability\Tests\Fixtures\OpenTelemetry\WiderSpan;
use n5s\WpObservability\Tests\Support\OpenTelemetryState;
use n5s\WpObservability\Tests\Support\Process;
use n5s\WpObservability\Trace\AttributesFactory;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\SpansLimit;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\LoggerHolder;
use OpenTelemetry\API\Metrics\CounterInterface;
use OpenTelemetry\API\Metrics\HistogramInterface;
use OpenTelemetry\API\Metrics\MeterInterface;
use OpenTelemetry\API\Metrics\MeterProviderInterface;
use OpenTelemetry\API\Metrics\Noop\NoopMeterProvider;
use OpenTelemetry\API\Trace as API;
use OpenTelemetry\Context\Context;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class ConfiguratorTest extends TestCase
{
    /** The class of the bridge implementing each type of the API. */
    private const array BRIDGE = [
        API\TracerProviderInterface::class => TracerProvider::class,
        API\TracerInterface::class => BridgeTracer::class,
        API\SpanBuilderInterface::class => SpanBuilder::class,
        API\Span::class => Span::class,
    ];

    /** The class of the bridge implementing each metrics type of the API. */
    private const array METER_BRIDGE = [
        MeterProviderInterface::class => MeterProvider::class,
        MeterInterface::class => BridgeMeter::class,
        CounterInterface::class => Counter::class,
        HistogramInterface::class => Histogram::class,
    ];

    private TestClock $clock;

    private Tracer $tracer;

    private TestLogger $logger;

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../fixtures/opentelemetry/types.php';
    }

    protected function setUp(): void
    {
        $this->clock = new TestClock(10_000_000_000);
        $this->logger = new TestLogger();
    }

    protected function tearDown(): void
    {
        OpenTelemetryState::reset();
    }

    private function configurator(bool $sampled = true, bool $exported = true, ?TestLogger $logger = null, ?CustomMeter $meter = null): Configurator
    {
        $this->tracer = new Tracer($this->clock, TraceId::generate(), $sampled);
        $this->tracer->startSpan('GET', SpanKind::Server);
        $collector = null;
        if ($exported) {
            $collector = new CustomCollector(new Marks(), $this->clock, new SpansLimit(), new BacktraceFactory());
            $collector->register($this->tracer);
        }

        return new Configurator($this->tracer, $collector, $this->clock, new Rescue($this->logger), $logger, meter: $meter);
    }

    private function meter(): CustomMeter
    {
        return new CustomMeter(new Meter($this->clock), new AttributesFactory(), new Rescue($this->logger));
    }

    #[Test]
    public function theInstalledApiAsksForNothingTheBridgeDoesNotImplement(): void
    {
        $this->expectNotToPerformAssertions();

        Configurator::checkMethods(Configurator::METHODS);
    }

    #[Test]
    public function theMapHoldsWhatTheInstalledApiAsksFor(): void
    {
        $methods = [];
        foreach (\array_keys(Configurator::METHODS) as $type) {
            foreach ((new \ReflectionClass($type))->getMethods() as $method) {
                if ($method->isAbstract()) {
                    $methods[$type][$method->getName()] = $method->getNumberOfParameters();
                }
            }
        }

        // The bridge's span also declares __clone(), which the API's does not.
        $methods[API\Span::class]['__clone'] = 0;
        // Whatever order the installed version declares them in.
        $this->assertEquals(Configurator::METHODS, $methods);
    }

    #[Test]
    public function theBridgeDeclaresWhatTheMapSaysEachParameterOptionalWithoutAVariadicTail(): void
    {
        foreach (Configurator::METHODS as $type => $methods) {
            $bridge = new \ReflectionClass(self::BRIDGE[$type]);
            $this->assertTrue($bridge->isSubclassOf($type), $bridge->getName());
            foreach ($methods as $name => $count) {
                $method = $bridge->getMethod($name);
                $this->assertSame($bridge->getName(), $method->getDeclaringClass()->getName(), $name);
                $this->assertSame($count, $method->getNumberOfParameters(), $bridge->getName() . '::' . $name);
                $this->assertFalse($method->isVariadic(), $bridge->getName() . '::' . $name);
                $this->assertSame(0, $method->getNumberOfRequiredParameters(), $bridge->getName() . '::' . $name . ' has a default for every parameter');
            }
        }
    }

    #[Test]
    public function theInstalledApisMetricsInterfacesAskForNothingTheBridgeDoesNotImplement(): void
    {
        $this->expectNotToPerformAssertions();

        Configurator::checkMethods(Configurator::METER_METHODS);
    }

    #[Test]
    public function theMeterMapHoldsWhatTheInstalledApiAsksFor(): void
    {
        $methods = [];
        foreach (\array_keys(Configurator::METER_METHODS) as $type) {
            foreach ((new \ReflectionClass($type))->getMethods() as $method) {
                $methods[$type][$method->getName()] = $method->getNumberOfParameters();
            }
        }

        $this->assertEquals(Configurator::METER_METHODS, $methods);
        // The meter's eight: batchObserve() and seven create*() methods.
        $this->assertSame(13, \array_sum(\array_map(\count(...), Configurator::METER_METHODS)), 'four types, thirteen methods');
    }

    /** Each parameter optional; a variadic tail only where the API's method has one, which a child must keep. */
    #[Test]
    public function theMeterBridgeDeclaresWhatTheMapSaysEachParameterOptional(): void
    {
        foreach (Configurator::METER_METHODS as $type => $methods) {
            $bridge = new \ReflectionClass(self::METER_BRIDGE[$type]);
            $this->assertTrue($bridge->isSubclassOf($type), $bridge->getName());
            foreach ($methods as $name => $count) {
                $method = $bridge->getMethod($name);
                $this->assertSame($bridge->getName(), $method->getDeclaringClass()->getName(), $name);
                $this->assertSame($count, $method->getNumberOfParameters(), $bridge->getName() . '::' . $name);
                $this->assertSame((new \ReflectionMethod($type, $name))->isVariadic(), $method->isVariadic(), $bridge->getName() . '::' . $name);
                $this->assertSame(0, $method->getNumberOfRequiredParameters(), $bridge->getName() . '::' . $name . ' has a default for every parameter');
            }
        }
    }

    /** @return iterable<string, array{class-string, class-string, string}> */
    public static function grownMeterTypes(): iterable
    {
        yield 'a meter with one more method' => [GrownMeterInterface::class, MeterInterface::class, 'GrownMeterInterface::createExponentialHistogram() is not implemented by the bridge.'];
        yield 'a counter whose add() takes one more parameter' => [GrownCounterInterface::class, CounterInterface::class, 'GrownCounterInterface::add() takes more parameters than the bridge\'s.'];
    }

    /**
     * @param class-string $grown
     * @param class-string $type
     */
    #[Test]
    #[DataProvider('grownMeterTypes')]
    public function aGrownMetricsTypeIsRefused(string $grown, string $type, string $message): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);

        Configurator::checkMethods([$type => Configurator::METER_METHODS[$type], $grown => Configurator::METER_METHODS[$type]]);
    }

    #[Test]
    public function aBootThatExportsMetricsGetsTheBridgesMeterProviderBesideItsTracerProvider(): void
    {
        $this->configurator(meter: $this->meter())->activate();

        $this->assertInstanceOf(MeterProvider::class, Globals::meterProvider());
        $this->assertInstanceOf(TracerProvider::class, Globals::tracerProvider());
        $this->assertSame([], $this->logger->records);
    }

    #[Test]
    public function aTraceNobodyReceivesStillGetsTheMeterProvider(): void
    {
        $this->configurator(sampled: false, exported: false, meter: $this->meter())->activate();

        $this->assertInstanceOf(MeterProvider::class, Globals::meterProvider());
        $this->assertNotInstanceOf(TracerProvider::class, Globals::tracerProvider());
    }

    #[Test]
    public function withoutAMeterNoMeterProviderIsInstalled(): void
    {
        $this->configurator()->activate();

        $this->assertNotInstanceOf(MeterProvider::class, Globals::meterProvider());
        $this->assertSame([], $this->logger->records);
    }

    /** @return iterable<string, array{string, list<class-string>, class-string}> the child's mode, the classes loaded, the meter provider */
    public static function installedApis(): iterable
    {
        yield 'a boot without metrics' => ['installed', [TracerProvider::class], NoopMeterProvider::class];
        yield 'a boot with metrics' => ['installed-meter', [TracerProvider::class, MeterProvider::class], MeterProvider::class];
    }

    /**
     * On the installed API, in a child process whose autoloader shows what loads: without a meter nothing of the meter
     * side is loaded; with one, its provider alone, until a meter is asked for.
     *
     * @param list<class-string> $loaded
     * @param class-string $provider
     */
    #[Test]
    #[DataProvider('installedApis')]
    public function theMeterSideLoadsOnlyWithAMeter(string $mode, array $loaded, string $provider): void
    {
        [$exitCode, $output, $errors] = $this->child($mode);

        $this->assertSame(0, $exitCode, $errors . $output);
        $this->assertSame('', $errors);
        $this->assertSame(
            [
                ['event' => 'activated', 'loaded' => $loaded],
                ['event' => 'providers', 'tracer' => TracerProvider::class, 'meter' => $provider],
            ],
            $this->lines($output),
        );
    }

    #[Test]
    public function detachRemovesTheMeterProviderToo(): void
    {
        $configurator = $this->configurator(meter: $this->meter());
        $configurator->activate();
        $configurator->detach();

        $this->assertNotInstanceOf(MeterProvider::class, Globals::meterProvider());
        $this->assertNull(Context::storage()->scope());
    }

    #[Test]
    public function theBridgesSpanOverridesNoneOfTheAbstractSpansMethods(): void
    {
        foreach ((new \ReflectionClass(API\Span::class))->getMethods() as $method) {
            if ($method->isAbstract()) {
                continue;
            }
            $this->assertSame(API\Span::class, (new \ReflectionMethod(Span::class, $method->getName()))->getDeclaringClass()->getName(), $method->getName());
        }
    }

    /** @return iterable<string, array{class-string, class-string, string}> */
    public static function grownTypes(): iterable
    {
        yield 'one more method' => [GrownTracerInterface::class, API\TracerInterface::class, 'GrownTracerInterface::newMethod() is not implemented by the bridge.'];
        yield 'one more parameter' => [GrownSpanBuilderInterface::class, API\SpanBuilderInterface::class, 'GrownSpanBuilderInterface::setSpanKind() takes more parameters than the bridge\'s.'];
        yield 'one more abstract method' => [GrownSpan::class, API\Span::class, 'GrownSpan::getAttribute() is not implemented by the bridge.'];
        yield 'a known method made final' => [FinalSpan::class, API\Span::class, 'FinalSpan::end() is final; the bridge declares it.'];
        yield 'a known method given one more parameter' => [WiderSpan::class, API\Span::class, 'WiderSpan::end() takes more parameters than the bridge\'s.'];
        yield 'a known method made static' => [StaticTracerInterface::class, API\TracerInterface::class, 'StaticTracerInterface::isEnabled() is static; the bridge declares it.'];
    }

    /**
     * @param class-string $grown
     * @param class-string $type
     */
    #[Test]
    #[DataProvider('grownTypes')]
    public function aGrownTypeIsRefused(string $grown, string $type, string $message): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);

        Configurator::checkMethods([$type => Configurator::METHODS[$type], $grown => Configurator::METHODS[$type]]);
    }

    #[Test]
    public function aTypeThatGrewNothingIsAccepted(): void
    {
        $this->expectNotToPerformAssertions();

        Configurator::checkMethods([KnownSpan::class => Configurator::METHODS[API\Span::class]]);
    }

    #[Test]
    public function aMissingTypeIsRefused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('OpenTelemetry\API\Trace\Missing was not found; the bridge needs open-telemetry/api 1.1 or later.');

        Configurator::checkMethods([API\TracerInterface::class => Configurator::METHODS[API\TracerInterface::class], 'OpenTelemetry\API\Trace\Missing' => []]);
    }

    #[Test]
    public function theConstantsTheBridgeReadsExist(): void
    {
        $this->expectNotToPerformAssertions();

        Configurator::checkConstants(Configurator::CONSTANTS);
    }

    #[Test]
    public function aMissingConstantIsRefused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('OpenTelemetry\API\Trace\SpanKind::KIND_UNKNOWN does not exist.');

        Configurator::checkConstants([API\SpanKind::class => ['KIND_CLIENT', 'KIND_UNKNOWN']]);
    }

    #[Test]
    public function theTypeOfAConstantMustExist(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('OpenTelemetry\API\Trace\Missing was not found; the bridge needs open-telemetry/api 1.1 or later.');

        Configurator::checkConstants([API\SpanKind::class => [], 'OpenTelemetry\API\Trace\Missing' => ['KIND_CLIENT']]);
    }

    #[Test]
    public function aFailingInstallCostsTheBridgeOnlyWithOneWarning(): void
    {
        // A tracer without a root span: the install fails reading it.
        $this->tracer = new Tracer($this->clock, TraceId::generate(), true);
        $configurator = new Configurator($this->tracer, null, $this->clock, new Rescue($this->logger, true));

        $configurator->activate();

        $this->assertTrue($this->logger->hasWarning('[wp-observability] The OpenTelemetry bridge is off: No span has been started yet.'));
        $this->assertCount(1, $this->logger->records);
        $this->assertNull(Context::storage()->scope());
        $this->assertFalse(LoggerHolder::isSet());
    }

    #[Test]
    public function theApisOwnImplementersComeFromTheCopyTheGuardChecked(): void
    {
        [$exitCode, $output, $errors] = Process::run([\PHP_BINARY, '-n', '-d', 'display_errors=stderr', \dirname(__DIR__, 3) . '/tests/fixtures/opentelemetry/two-copies.php', \dirname(__DIR__, 3) . '/vendor/autoload.php']);

        $this->assertSame(0, $exitCode, $errors . $output);
        $this->assertSame('', $errors);
        $this->assertSame(
            [
                ['event' => 'request', 'tracer' => 'site', 'span' => 'site'],
                ['event' => 'finished', 'tracer' => 'site', 'span' => 'site'],
            ],
            $this->lines($output),
        );
    }

    #[Test]
    public function anExportedTraceGetsTheRootsIdsAsTheLocalRootAndTheBridgesProvider(): void
    {
        $this->configurator()->activate();

        $current = API\Span::getCurrent();
        $context = $current->getContext();
        $this->assertSame($this->tracer->getTraceId()->toString(), $context->getTraceId());
        $this->assertSame($this->tracer->getRootSpan()->getSpanId()->toString(), $context->getSpanId());
        $this->assertTrue($context->isSampled());
        $this->assertFalse($context->isRemote());
        $this->assertFalse($current->isRecording());
        $this->assertSame($current, API\LocalRootSpan::current());
        $this->assertInstanceOf(TracerProvider::class, Globals::tracerProvider());
        $this->assertSame([], $this->logger->records);
    }

    #[Test]
    public function aTraceNobodyReceivesGetsTheIdsWithoutTheSampledFlagAndNoProvider(): void
    {
        $this->configurator(sampled: false, exported: false)->activate();

        $context = API\Span::getCurrent()->getContext();
        $this->assertSame($this->tracer->getTraceId()->toString(), $context->getTraceId());
        $this->assertSame($this->tracer->getRootSpan()->getSpanId()->toString(), $context->getSpanId());
        $this->assertFalse($context->isSampled());
        $this->assertNotInstanceOf(TracerProvider::class, Globals::tracerProvider());
        // What Object Cache Pro checks before it turns itself off.
        $this->assertInstanceOf(API\NoopTracer::class, Globals::tracerProvider()->getTracer('Redis'));
    }

    #[Test]
    public function aSampledTraceWithoutTheCollectorGetsNoProvider(): void
    {
        $this->configurator(exported: false)->activate();

        $this->assertTrue(API\Span::getCurrent()->getContext()->isSampled());
        $this->assertNotInstanceOf(TracerProvider::class, Globals::tracerProvider());
    }

    #[Test]
    public function theApiGetsTheBootstrapsLogger(): void
    {
        $logger = new TestLogger();
        $this->configurator(logger: $logger)->activate();

        $this->assertSame($logger, LoggerHolder::get());
    }

    #[Test]
    public function theApiGetsANullLoggerWithoutOne(): void
    {
        $this->configurator()->activate();

        $this->assertInstanceOf(NullLogger::class, LoggerHolder::get());
    }

    #[Test]
    public function aLoggerSetBeforeIsKept(): void
    {
        $existing = new TestLogger();
        LoggerHolder::set($existing);
        $this->configurator(logger: new TestLogger())->activate();

        $this->assertSame($existing, LoggerHolder::get());
    }

    #[Test]
    public function detachRemovesWhatActivateAttached(): void
    {
        $configurator = $this->configurator();
        $configurator->activate();
        $configurator->detach();

        $this->assertFalse(API\Span::getCurrent()->getContext()->isValid());
        $this->assertNotInstanceOf(TracerProvider::class, Globals::tracerProvider());
        $this->assertNull(Context::storage()->scope());
        $configurator->detach();
        $this->assertNull(Context::storage()->scope(), 'a second detach() changes nothing');
    }

    #[Test]
    public function aSecondActivateAttachesNothingMore(): void
    {
        $configurator = $this->configurator();
        $configurator->activate();
        $configurator->activate();
        $configurator->detach();

        $this->assertNotInstanceOf(TracerProvider::class, Globals::tracerProvider());
        $this->assertNull(Context::storage()->scope());
        $this->assertSame([], $this->logger->records);
    }

    #[Test]
    public function detachRemovesItsScopeUnderAThirdPartysWithoutANotice(): void
    {
        $configurator = $this->configurator();
        $configurator->activate();
        $span = API\Span::wrap(API\SpanContext::create('0af7651916cd43dd8448eb211c80319c', 'b7ad6b7169203331'));
        $theirs = Context::storage()->attach($span->storeInContext(Context::getCurrent()));
        $configurator->detach();

        // open-telemetry/context 1.0 wraps each scope it returns in a new object: compared by what it holds.
        $this->assertSame($theirs->context(), Context::storage()->scope()?->context(), 'the third party\'s scope stays on top');
        $theirs->detach();
        $this->assertNull(Context::storage()->scope(), 'ours is gone');
    }

    #[Test]
    public function detachBeforeActivateDoesNothing(): void
    {
        $this->configurator()->detach();

        $this->assertNull(Context::storage()->scope());
    }

    /** @return iterable<string, array{string, string}> */
    public static function guardCases(): iterable
    {
        yield 'no API installed' => ['', 'OpenTelemetry\API\Trace\TracerProviderInterface was not found; the bridge needs open-telemetry/api 1.1 or later.'];
        yield 'an interface with one more method' => ['grown-method', 'OpenTelemetry\API\Trace\TracerInterface::newMethod() is not implemented by the bridge.'];
        yield 'an interface with one more parameter' => ['grown-parameter', 'OpenTelemetry\API\Trace\SpanBuilderInterface::setSpanKind() takes more parameters than the bridge\'s.'];
        yield 'an abstract Span with one more abstract method' => ['grown-abstract', 'OpenTelemetry\API\Trace\Span::getAttribute() is not implemented by the bridge.'];
    }

    #[Test]
    #[DataProvider('guardCases')]
    public function theGuardLogsOneWarningAndLoadsNoClassOfTheBridge(string $api, string $message): void
    {
        [$exitCode, $output, $errors] = $this->child($api);

        $this->assertSame(0, $exitCode, $errors . $output);
        $this->assertSame('', $errors);
        $this->assertSame(
            [
                ['event' => 'log', 'level' => 'warning', 'message' => '[wp-observability] The OpenTelemetry bridge is off: ' . $message],
                ['event' => 'activated', 'loaded' => []],
            ],
            $this->lines($output),
        );
    }

    /**
     * The installed API with a MeterInterface grown by one method, on a boot that exports metrics: one warning, no meter
     * provider and no class of the meter side loaded, while the tracing side is installed as without it.
     */
    #[Test]
    public function aGrownMeterInterfaceTurnsTheMeterSideOffAndKeepsTracing(): void
    {
        [$exitCode, $output, $errors] = $this->child('grown-meter');

        $this->assertSame(0, $exitCode, $errors . $output);
        $this->assertSame('', $errors);
        $this->assertSame(
            [
                ['event' => 'log', 'level' => 'warning', 'message' => '[wp-observability] The OpenTelemetry bridge\'s meter is off: OpenTelemetry\API\Metrics\MeterInterface::createExponentialHistogram() is not implemented by the bridge.'],
                ['event' => 'activated', 'loaded' => [TracerProvider::class]],
                ['event' => 'providers', 'tracer' => TracerProvider::class, 'meter' => NoopMeterProvider::class],
            ],
            $this->lines($output),
        );
    }

    #[Test]
    public function loadingTheBridgesMeterOverAGrownMeterInterfaceIsAFatalError(): void
    {
        [$exitCode, $output] = $this->child('grown-meter', 'load');

        $this->assertSame(255, $exitCode, 'the control: what the meter side\'s guard spares the site');
        $this->assertStringContainsString('abstract method', $output);
        $this->assertStringNotContainsString('"event":"loaded"', $output);
    }

    #[Test]
    public function loadingTheBridgesSpanOverAGrownAbstractSpanIsAFatalError(): void
    {
        [$exitCode, $output] = $this->child('grown-abstract', 'load');

        $this->assertSame(255, $exitCode, 'the control: what the guard spares the site');
        $this->assertStringContainsString('abstract method', $output);
        $this->assertStringNotContainsString('"event":"loaded"', $output);
    }

    /** @return array{int, string, string} exit code, stdout, stderr */
    private function child(string ...$arguments): array
    {
        $root = \dirname(__DIR__, 3);

        // -n: no php.ini; display_errors on stdout, so that the control's fatal error is read with its output.
        $settings = [];
        foreach (['display_errors=stdout', ...$this->ctypeSettings()] as $setting) {
            $settings[] = '-d';
            $settings[] = $setting;
        }

        return Process::run([\PHP_BINARY, '-n', ...$settings, $root . '/tests/fixtures/opentelemetry/configurator.php', $root, ...$arguments]);
    }

    /**
     * The installed API validates trace and span ids with ctype. Where ctype is a shared extension (the distributions'
     * packages), -n does not load it, and the child's own autoloader does not load Composer's polyfill either: the
     * bridge would then turn itself off on an undefined function.
     *
     * @return list<string>
     */
    private function ctypeSettings(): array
    {
        $file = \ini_get('extension_dir') . '/ctype.' . \PHP_SHLIB_SUFFIX;

        return \extension_loaded('ctype') && \is_file($file) ? ['extension=' . $file] : [];
    }

    /** @return list<mixed> */
    private function lines(string $output): array
    {
        return \array_map(
            static fn (string $line): mixed => \json_decode($line, true, flags: \JSON_THROW_ON_ERROR),
            \explode("\n", \trim($output)),
        );
    }
}
