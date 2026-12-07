<?php

declare(strict_types=1);

namespace n5s\WpObservability\OpenTelemetry;

use n5s\WpObservability\Clock\ClockInterface;
use n5s\WpObservability\Collector\CustomCollector;
use n5s\WpObservability\Collector\ExceptionDataFactory;
use n5s\WpObservability\Exception\RuntimeException;
use n5s\WpObservability\Metrics\CustomMeter;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Trace\AttributesFactory;
use n5s\WpObservability\Trace\ExceptionMessageSanitizer;
use n5s\WpObservability\Trace\Tracer;
use OpenTelemetry\API\Instrumentation;
use OpenTelemetry\API\LoggerHolder;
use OpenTelemetry\API\Metrics\CounterInterface;
use OpenTelemetry\API\Metrics\HistogramInterface;
use OpenTelemetry\API\Metrics\MeterInterface;
use OpenTelemetry\API\Metrics\MeterProviderInterface;
use OpenTelemetry\API\Metrics\Noop\NoopCounter;
use OpenTelemetry\API\Metrics\Noop\NoopGauge;
use OpenTelemetry\API\Metrics\Noop\NoopHistogram;
use OpenTelemetry\API\Metrics\Noop\NoopMeter;
use OpenTelemetry\API\Metrics\Noop\NoopMeterProvider;
use OpenTelemetry\API\Metrics\Noop\NoopObservableCallback;
use OpenTelemetry\API\Metrics\Noop\NoopObservableCounter;
use OpenTelemetry\API\Metrics\Noop\NoopObservableGauge;
use OpenTelemetry\API\Metrics\Noop\NoopObservableUpDownCounter;
use OpenTelemetry\API\Metrics\Noop\NoopUpDownCounter;
use OpenTelemetry\API\Trace as API;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ScopeInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Installs the OpenTelemetry bridge for one request, and removes it: the only class of the bridge Bootstrap names. It
 * implements no interface of open-telemetry/api and extends none of its classes, so loading it loads nothing of the
 * API. A class implementing an interface that gained a method is a fatal error when it loads, which no catch contains:
 * before it touches one of the classes that do, activate() checks by reflection, on the API's side only, that the API is
 * installed and that the types the bridge implements ask for no method and no parameter the bridge does not know. Else
 * one warning and no bridge. The meter side has a guard of its own (METER_METHODS): when it fails, one warning and no
 * meter provider, the tracing side installed as without it. Every name of the API is written ::class here, which loads
 * nothing. After the API's own Instrumentation\Configurator, which "configures the global instrumentation instances"
 * and is activated.
 *
 * @internal installed by Bootstrap's boot when withOpenTelemetry() asked for it
 */
final class Configurator
{
    /**
     * Per type of the API the bridge implements, the methods it implements and how many parameters each declares: an
     * interface's methods; the abstract methods of the abstract Span, and the __clone() the bridge's span declares.
     * Compared by checkMethods() with what the installed API declares. Every parameter of the bridge's has a default:
     * a parameter the API makes optional keeps the count, and a required one in the bridge would then be a fatal error
     * at class load, where a child may always make a parameter optional.
     *
     * @internal for the guard and its tests
     */
    public const array METHODS = [
        API\TracerProviderInterface::class => ['getTracer' => 4],
        API\TracerInterface::class => ['spanBuilder' => 1, 'isEnabled' => 0],
        API\SpanBuilderInterface::class => [
            'setParent' => 1,
            'addLink' => 2,
            'setAttribute' => 2,
            'setAttributes' => 1,
            'setStartTimestamp' => 1,
            'setSpanKind' => 1,
            'startSpan' => 0,
        ],
        API\Span::class => [
            'getContext' => 0,
            'isRecording' => 0,
            'setAttribute' => 2,
            'setAttributes' => 1,
            'addLink' => 2,
            'addEvent' => 3,
            'recordException' => 2,
            'updateName' => 1,
            'setStatus' => 2,
            'end' => 1,
            '__clone' => 0,
        ],
    ];

    /**
     * The meter side's map, after METHODS: the provider, the meter's eight methods (batchObserve() and seven create*()),
     * and the add() or record() and the
     * inherited isEnabled() of the two instruments the bridge implements. The other kinds a meter creates are the API's
     * own no-ops, which ask the bridge for nothing.
     *
     * @internal for the guard and its tests
     */
    public const array METER_METHODS = [
        MeterProviderInterface::class => ['getMeter' => 4],
        MeterInterface::class => [
            'batchObserve' => 3,
            'createCounter' => 4,
            'createObservableCounter' => 5,
            'createHistogram' => 4,
            'createGauge' => 4,
            'createObservableGauge' => 5,
            'createUpDownCounter' => 4,
            'createObservableUpDownCounter' => 5,
        ],
        CounterInterface::class => ['add' => 3, 'isEnabled' => 0],
        HistogramInterface::class => ['record' => 3, 'isEnabled' => 0],
    ];

    /**
     * The constants of the API the bridge reads, by type: a missing one is an uncaught Error where it is read.
     *
     * @internal for the guard and its tests
     */
    public const array CONSTANTS = [
        API\SpanKind::class => ['KIND_INTERNAL', 'KIND_CLIENT', 'KIND_SERVER', 'KIND_PRODUCER', 'KIND_CONSUMER'],
        API\StatusCode::class => ['STATUS_UNSET', 'STATUS_OK', 'STATUS_ERROR'],
        API\TraceFlags::class => ['SAMPLED', 'DEFAULT'],
    ];

    /**
     * The API's own implementers of the guarded types, loaded once the guard passed, from the copy it checked: a plugin
     * bundling another, unprefixed copy registers its autoloader later, prepended as Composer does, and its NoopTracer
     * written against older interfaces would be a fatal error the first time the API falls back to its no-op (every
     * request nobody receives, and after the bridge is detached).
     */
    private const array NOOP_CLASSES = [
        API\NoopTracerProvider::class,
        API\NoopTracer::class,
        API\NoopSpanBuilder::class,
        API\NonRecordingSpan::class,
    ];

    /** The meter side's, as NOOP_CLASSES: what the bridge's meter returns for the kinds it does not record. */
    private const array METER_NOOP_CLASSES = [
        NoopMeterProvider::class,
        NoopMeter::class,
        NoopCounter::class,
        NoopHistogram::class,
        NoopGauge::class,
        NoopUpDownCounter::class,
        NoopObservableCounter::class,
        NoopObservableGauge::class,
        NoopObservableUpDownCounter::class,
        NoopObservableCallback::class,
    ];

    private ?ScopeInterface $scope = null;

    /**
     * @param ?CustomCollector $collector the collector of the trace's third-party spans, null for a trace nobody
     *                                    receives: then no tracer provider is installed, and the API's no-op answers
     * @param ?LoggerInterface $logger the bootstrap's, handed to the API for its own messages
     * @param ExceptionDataFactory $exceptions what the exception events of recordException() are built with
     * @param AttributesFactory $attributesFactory what third-party attributes may export
     * @param ExceptionMessageSanitizer $sanitizer the message rule, for the description of an error status
     * @param ?CustomMeter $meter the site's meter when the boot exports metrics, sampled trace or not: then a meter
     *                           provider is installed too, else the API's no-op answers
     */
    public function __construct(
        private readonly Tracer $tracer,
        private readonly ?CustomCollector $collector,
        private readonly ClockInterface $clock,
        private readonly Rescue $rescue,
        private readonly ?LoggerInterface $logger = null,
        private readonly ExceptionDataFactory $exceptions = new ExceptionDataFactory(),
        private readonly AttributesFactory $attributesFactory = new AttributesFactory(),
        private readonly ExceptionMessageSanitizer $sanitizer = new ExceptionMessageSanitizer(),
        private readonly ?CustomMeter $meter = null,
    ) {
    }

    /**
     * Attaches to OpenTelemetry's context a non-recording span carrying the trace id, the root's span id and the trace's
     * sampled flag, stored as the local root, for a trace that is exported, the bridge's tracer provider, and, for a boot
     * that exports metrics, the bridge's meter provider, once the meter side's guard passed. Attached
     * through the storage rather than activated: under PHP assertions Context::activate() returns a DebugScope, which
     * raises notices when the request exits, or when a third party leaves a scope attached, before detach(). The API's
     * logger gets the bootstrap's logger, a NullLogger without one, unless a logger was set already. A failure, the
     * guard's or any other (a copy of the API without its context, an older LoggerHolder), costs the bridge only: one
     * warning, nothing left attached, and the boot goes on. A second call before detach() does nothing: one detach()
     * removes what was attached.
     */
    public function activate(): void
    {
        if ($this->scope instanceof ScopeInterface) {
            return;
        }
        try {
            self::checkMethods(self::METHODS);
            self::checkConstants(self::CONSTANTS);
            foreach (self::NOOP_CLASSES as $class) {
                \class_exists($class);
            }
            $this->install($this->meter instanceof CustomMeter && $this->checkMeter());
        } catch (\Throwable $throwable) {
            $this->rescue->warning('[wp-observability] The OpenTelemetry bridge is off: ' . $throwable->getMessage());
            try {
                $this->detach();
            } catch (\Throwable) {
                // The scope stays where the failure left it: nothing more can be done for it.
                $this->scope = null;
            }
        }
    }

    /** Detaches what activate() attached, wherever it now sits among the scopes third parties attached. */
    public function detach(): void
    {
        $this->scope?->detach();
        $this->scope = null;
    }

    /**
     * Whether the installed API asks for nothing the bridge does not implement: each type exists, each of its abstract
     * methods is known, and each known method it declares takes no more parameters than the bridge's, and is neither
     * final nor static there. Reflection on the API's side only, which loads no class of the bridge.
     *
     * @internal for the guard and its tests
     * @param array<string, array<string, int>> $methods by type, the methods the bridge implements and their number of
     *                                                   parameters: self::METHODS
     * @throws RuntimeException naming the first thing the bridge cannot implement
     */
    public static function checkMethods(array $methods): void
    {
        foreach ($methods as $type => $known) {
            if (!\interface_exists($type) && !\class_exists($type)) {
                throw self::notFound($type);
            }
            foreach ((new \ReflectionClass($type))->getMethods() as $method) {
                self::checkMethod($type, $method, $known[$method->getName()] ?? null);
            }
        }
    }

    /** @throws RuntimeException */
    private static function checkMethod(string $type, \ReflectionMethod $method, ?int $count): void
    {
        $name = $method->getName();
        if ($count === null) {
            if ($method->isAbstract()) {
                throw new RuntimeException(\sprintf('%s::%s() is not implemented by the bridge.', $type, $name));
            }

            return;
        }
        if ($method->getNumberOfParameters() > $count) {
            throw new RuntimeException(\sprintf('%s::%s() takes more parameters than the bridge\'s.', $type, $name));
        }
        if ($method->isFinal() || $method->isStatic()) {
            throw new RuntimeException(\sprintf('%s::%s() is %s; the bridge declares it.', $type, $name, $method->isFinal() ? 'final' : 'static'));
        }
    }

    /**
     * Whether each constant the bridge reads exists.
     *
     * @internal for the guard and its tests
     * @param array<string, list<string>> $constants by type, the names the bridge reads: self::CONSTANTS
     * @throws RuntimeException naming the first one missing
     */
    public static function checkConstants(array $constants): void
    {
        foreach ($constants as $type => $names) {
            if (!\interface_exists($type) && !\class_exists($type)) {
                throw self::notFound($type);
            }
            foreach ($names as $name) {
                if (!\defined($type . '::' . $name)) {
                    throw new RuntimeException(\sprintf('%s::%s does not exist.', $type, $name));
                }
            }
        }
    }

    private static function notFound(string $type): RuntimeException
    {
        return new RuntimeException(\sprintf('%s was not found; the bridge needs open-telemetry/api 1.1 or later.', $type));
    }

    /**
     * Whether the meter side may be installed: its guard passed and the API's no-ops it returns were loaded from the
     * copy checked. Else one warning, and the tracing side goes on alone.
     */
    private function checkMeter(): bool
    {
        try {
            self::checkMethods(self::METER_METHODS);
            foreach (self::METER_NOOP_CLASSES as $class) {
                \class_exists($class);
            }
        } catch (\Throwable $throwable) {
            $this->rescue->warning('[wp-observability] The OpenTelemetry bridge\'s meter is off: ' . $throwable->getMessage());

            return false;
        }

        return true;
    }

    private function install(bool $hasMeter): void
    {
        $root = API\Span::wrap(API\SpanContext::create(
            $this->tracer->getTraceId()->toString(),
            $this->tracer->getRootSpan()->getSpanId()->toString(),
            $this->tracer->isSampled() ? API\TraceFlags::SAMPLED : API\TraceFlags::DEFAULT,
        ));
        $context = $root->storeInContext(Context::getCurrent());
        $configurator = Instrumentation\Configurator::create();
        if ($this->collector instanceof CustomCollector) {
            $configurator = $configurator->withTracerProvider(new TracerProvider($this->tracer, $this->collector, $this->clock, $this->rescue, $this->exceptions, $this->attributesFactory, $this->sanitizer));
        }
        if ($hasMeter && $this->meter instanceof CustomMeter) {
            $configurator = $configurator->withMeterProvider(new MeterProvider($this->meter));
        }
        $context = $configurator->storeInContext($context);
        $this->scope = Context::storage()->attach($context);
        if (!LoggerHolder::isSet()) {
            LoggerHolder::set($this->logger ?? new NullLogger());
        }
    }
}
