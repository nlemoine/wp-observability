<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\OpenTelemetry;

use ColinODell\PsrTestLogger\TestLogger;
use n5s\WpObservability\Clock\ClockInterface;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\BacktraceFactory;
use n5s\WpObservability\Collector\CustomCollector;
use n5s\WpObservability\Collector\ExceptionDataFactory;
use n5s\WpObservability\OpenTelemetry\Configurator;
use n5s\WpObservability\OpenTelemetry\Span;
use n5s\WpObservability\OpenTelemetry\SpanBuilder;
use n5s\WpObservability\OpenTelemetry\Tracer as BridgeTracer;
use n5s\WpObservability\OpenTelemetry\TracerProvider;
use n5s\WpObservability\Phase\Marks;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Tests\Fixtures\OpenTelemetry\ThrowingSpan;
use n5s\WpObservability\Tests\Support\Memory;
use n5s\WpObservability\Tests\Support\OpenTelemetryState;
use n5s\WpObservability\Tests\Support\RecordingProcessor;
use n5s\WpObservability\Tests\Support\SensitiveAttributes;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\AttributesFactory;
use n5s\WpObservability\Trace\ExceptionData;
use n5s\WpObservability\Trace\ExceptionMessageSanitizer;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanEvent;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\SpanProcessorInterface;
use n5s\WpObservability\Trace\SpansLimit;
use n5s\WpObservability\Trace\StatusCode;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace as API;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextStorageScopeInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function OpenTelemetry\API\Trace\trace;

/**
 * The bridge's spans against the real open-telemetry/api classes. Windows are in milliseconds after T0, the root started
 * one second before; the otel minimum is 1 ms, as Bootstrap's default. A span ended from a test is attributed to
 * PHPUnit (a test is package code, never the caller): the attribution tests end their spans from a theme file instead.
 */
final class SpanTest extends TestCase
{
    private const int T0 = 10_000_000_000;

    private const int MS = 1_000_000;

    /** A message whose secret lies in a URL: the message rule removes it, as it would from a real one. */
    private const string SECRET = 'Refused by https://user:hunter2@api.example.com/v1/charge?token=hunter2';

    /** SECRET once the message rule ran. */
    private const string SANITIZED = 'Refused by https://api.example.com/v1/charge';

    /**
     * End a span, run the API's trace() helper on it, or let the API's WithSpanHandler end one, from a plugin or theme
     * file: end() on line 7, trace() on line 12, WithSpanHandler::post() on line 18, for a span the handler names
     * Acme\Billing::charge.
     */
    private const string CALL_SITES = <<<'PHP'
        <?php

        return new class () {
            public function end(\OpenTelemetry\API\Trace\SpanInterface $span): void
            {
                // The call the span is attributed to.
                $span->end();
            }

            public function trace(\OpenTelemetry\API\Trace\SpanInterface $span): int
            {
                return \OpenTelemetry\API\Trace\trace($span, static fn (): int => 42);
            }

            public function withSpan(): void
            {
                \OpenTelemetry\API\Instrumentation\WithSpanHandler::pre(null, [], 'Acme\Billing', 'charge', __FILE__, 17);
                \OpenTelemetry\API\Instrumentation\WithSpanHandler::post(null, [], null, null);
            }
        };

        PHP;

    private TestClock $clock;

    /** Whether watchedIterable() was iterated. */
    private bool $iterated = false;

    private RecordingProcessor $processor;

    private Tracer $tracer;

    private TestLogger $logger;

    private string $dir = '';

    /** @var array<string, mixed> the globals of the directories a caller is classified by, put back by tearDown() */
    private array $globals = [];

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../fixtures/opentelemetry/types.php';
    }

    protected function setUp(): void
    {
        $this->clock = new TestClock(self::T0);
        $this->processor = new RecordingProcessor();
        $this->tracer = new Tracer($this->clock, TraceId::generate(), true);
        $this->tracer->addSpanProcessor($this->processor);
        $this->tracer->startSpan('GET', SpanKind::Server, self::T0 - 1_000 * self::MS);
        $this->logger = new TestLogger();
        foreach (['wp_theme_directories', 'wp_plugin_paths'] as $name) {
            if (\array_key_exists($name, $GLOBALS)) {
                $this->globals[$name] = $GLOBALS[$name];
            }
        }
    }

    protected function tearDown(): void
    {
        OpenTelemetryState::reset();
        foreach (['wp_theme_directories', 'wp_plugin_paths'] as $name) {
            unset($GLOBALS[$name]);
            if (\array_key_exists($name, $this->globals)) {
                $GLOBALS[$name] = $this->globals[$name];
            }
        }
        if ($this->dir === '') {
            return;
        }
        foreach (\glob($this->dir . '/*/*/*.php') ?: [] as $file) {
            \unlink($file); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- a test's temporary directory, not a WordPress file.
        }
        foreach (['/themes/my-theme', '/themes', '/plugins/my-plugin', '/plugins', ''] as $dir) {
            \rmdir($this->dir . $dir); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- a test's temporary directory, not a WordPress file.
        }
    }

    /** @param bool $messages for the span's own attributes, which the collector filters */
    private function collector(?SpansLimit $limit = null, bool $messages = true): CustomCollector
    {
        $attributes = new AttributesFactory(new ExceptionMessageSanitizer($messages));
        $collector = new CustomCollector(new Marks(), $this->clock, $limit ?? new SpansLimit(SpansLimit::DEFAULT_LIMIT, ['otel' => self::MS]), new BacktraceFactory(), $attributes);
        $collector->register($this->tracer);

        return $collector;
    }

    private function provider(?ClockInterface $clock = null, bool $rethrow = false, ?CustomCollector $collector = null, bool $messages = true): TracerProvider
    {
        $sanitizer = new ExceptionMessageSanitizer($messages);
        $exceptions = new ExceptionDataFactory(new BacktraceFactory(), $sanitizer);

        return new TracerProvider($this->tracer, $collector ?? $this->collector(), $clock ?? $this->clock, new Rescue($this->logger, $rethrow), $exceptions, new AttributesFactory($sanitizer), $sanitizer);
    }

    private function tracer(?ClockInterface $clock = null, bool $rethrow = false): API\TracerInterface
    {
        return $this->provider($clock, $rethrow)->getTracer('acme', '1.2.3');
    }

    /** A builder typed as the bridge's, whose parameters take what the API's types would not. */
    private function builder(string $name = 'get'): SpanBuilder
    {
        $builder = $this->tracer()->spanBuilder($name);
        $this->assertInstanceOf(SpanBuilder::class, $builder);

        return $builder;
    }

    /** A span typed as the bridge's, started at T0. */
    private function start(string $name = 'get'): Span
    {
        $span = $this->builder($name)->startSpan();
        $this->assertInstanceOf(Span::class, $span);

        return $span;
    }

    /** The bridge installed as Bootstrap installs it on an exported trace: Globals::tracerProvider() answers it. */
    private function install(?SpansLimit $limit = null): void
    {
        (new Configurator($this->tracer, $this->collector($limit), $this->clock, new Rescue($this->logger)))->activate();
    }

    /** @return list<SpanData> every span but the root, once the tracer has ended */
    private function recorded(): array
    {
        $this->tracer->end();

        return \array_values(\array_filter($this->processor->spans, static fn (SpanData $span): bool => $span->name !== 'GET'));
    }

    private function span(string $name): SpanData
    {
        $this->tracer->end();
        $span = $this->processor->get($name);
        $this->assertInstanceOf(SpanData::class, $span, $name);

        return $span;
    }

    /**
     * The attributes of the span of that name but the attribution's (code.*, wp.component.*), which name PHPUnit for a
     * span ended from a test.
     *
     * @return array<string, mixed>
     */
    private function attributes(string $name): array
    {
        return \array_filter(
            $this->span($name)->attributes->toArray(),
            static fn (string $key): bool => !\str_starts_with($key, 'code.') && !\str_starts_with($key, 'wp.component.'),
            \ARRAY_FILTER_USE_KEY,
        );
    }

    /** @return array{?string, ?string} the name and version of the scope the span of that name was recorded under */
    private function scope(string $name): array
    {
        $scope = $this->span($name)->instrumentationScope;

        return [$scope?->name, $scope?->version];
    }

    /** @return API\SpanInterface a span started at T0 and ended after $milliseconds */
    private function endAfter(API\SpanBuilderInterface $builder, int $milliseconds): API\SpanInterface
    {
        $span = $builder->startSpan();
        $this->clock->advance($milliseconds * self::MS);
        $span->end();

        return $span;
    }

    /**
     * The call sites, written as a file of the plugin my-plugin (known through $wp_plugin_paths, as WordPress registers a
     * plugin's real path) or of the theme my-theme, and included.
     *
     * @return array{object, string} the call sites and their file
     */
    private function callSites(string $component = 'theme'): array
    {
        $this->dir = \realpath(\sys_get_temp_dir()) . '/wpobs-otel-' . \bin2hex(\random_bytes(4));
        foreach (['/themes/my-theme', '/plugins/my-plugin'] as $dir) {
            \mkdir($this->dir . $dir, 0777, true); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- a test's temporary directory, not a WordPress file.
        }
        $file = $component === 'theme' ? $this->dir . '/themes/my-theme/functions.php' : $this->dir . '/plugins/my-plugin/my-plugin.php';
        \file_put_contents($file, self::CALL_SITES); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a test's temporary directory, not a WordPress file.
        $GLOBALS['wp_theme_directories'] = [$this->dir . '/themes'];
        $GLOBALS['wp_plugin_paths'] = [$this->dir . '/plugins/my-plugin' => $this->dir . '/plugins/my-plugin'];
        $sites = include $file;
        $this->assertIsObject($sites);

        return [$sites, $file];
    }

    /** A clock that throws: what fails inside a bridge method. */
    private function failingClock(): ClockInterface
    {
        return new class implements ClockInterface {
            public function now(): int
            {
                throw new \RuntimeException('clock down');
            }
        };
    }

    #[Test]
    public function objectCacheProsSequenceRecordsAClientSpanUnderTheRoot(): void
    {
        $this->install();
        $tracer = Globals::tracerProvider()->getTracer('Redis', '6.2.0');
        $this->assertNotInstanceOf(API\NoopTracer::class, $tracer, 'Object Cache Pro turns itself off on a NoopTracer');

        $span = $tracer->spanBuilder('get')->setAttribute('db.system', 'redis')->setSpanKind(API\SpanKind::KIND_CLIENT)->startSpan();
        $this->clock->advance(2 * self::MS);
        $span->end();

        $recorded = $this->span('get');
        $this->assertSame(SpanKind::Client, $recorded->kind);
        $this->assertSame([self::T0, self::T0 + 2 * self::MS], [$recorded->startEpochNanos, $recorded->endEpochNanos]);
        $this->assertTrue($recorded->parentSpanId?->equals($this->tracer->getRootSpan()->getSpanId()));
        $this->assertSame(['db.system' => 'redis'], $this->attributes('get'));
        $this->assertSame(['Redis', '6.2.0'], $this->scope('get'));
        $this->assertSame(StatusCode::Unset, $recorded->status->code);
    }

    #[Test]
    public function aSpanNobodyReadIsFilteredUnderTheMinimum(): void
    {
        $limit = new SpansLimit(SpansLimit::DEFAULT_LIMIT, ['otel' => self::MS]);
        $tracer = $this->provider(collector: $this->collector($limit))->getTracer('Redis');

        $span = $tracer->spanBuilder('get')->startSpan();
        $this->clock->advance(self::MS - 1);
        $span->end();

        $this->assertSame([], $this->recorded());
        $this->assertSame(['otel' => 1], $limit->getDroppedCounts());
    }

    #[Test]
    public function aFailedSpanIsKeptUnderTheMinimumWithItsExceptionTypeAndMessage(): void
    {
        $span = $this->tracer()->spanBuilder('get')->startSpan();
        try {
            throw new \RuntimeException(self::SECRET);
        } catch (\RuntimeException $exception) {
            $span->recordException($exception);
        } finally {
            $span->end();
        }

        $recorded = $this->span('get');
        $this->assertCount(1, $recorded->events);
        $this->assertSame('exception', $recorded->events[0]->name);
        $this->assertSame([], $recorded->events[0]->attributes->toArray());
        $exception = $recorded->events[0]->exception;
        // The type and the message as the message rule leaves it, no frame: the exception may be caught further up.
        $this->assertSame([\RuntimeException::class, self::SANITIZED, [], null], [$exception?->type, $exception?->message, $exception?->frames, $exception?->previous]);
        $this->assertSame(StatusCode::Unset, $recorded->status->code, 'recordException() alone sets no status');
        $this->assertStringNotContainsString('hunter2', \serialize($this->processor->spans));
    }

    #[Test]
    public function withMessagesOffAnExceptionEventCarriesItsTypeAlone(): void
    {
        $span = $this->provider(messages: false)->getTracer('acme')->spanBuilder('get')->startSpan();
        $span->recordException(new \RuntimeException(self::SECRET, 0, new \LogicException(self::SECRET)));
        $span->end();

        $exception = $this->span('get')->events[0]->exception;
        $this->assertSame([\RuntimeException::class, '', \LogicException::class, ''], [$exception?->type, $exception?->message, $exception?->previous?->type, $exception?->previous?->message]);
    }

    #[Test]
    public function aChildActivatedUnderASpanNestsInItAndMarksIt(): void
    {
        $this->install();
        $tracer = Globals::tracerProvider()->getTracer('acme');
        $outer = $tracer->spanBuilder('outer')->startSpan();
        $outerScope = $outer->activate();
        $this->clock->advance(self::MS / 10);
        $inner = $tracer->spanBuilder('inner')->startSpan();
        $innerScope = $inner->activate();
        $this->assertSame($inner, API\Span::getCurrent());
        $this->clock->advance(self::MS / 10);
        $innerScope->detach();
        $inner->end();
        $this->assertSame($outer, API\Span::getCurrent());
        $this->clock->advance(self::MS / 10);
        $outerScope->detach();
        $outer->end();

        // Both are shorter than the minimum: the outer one is kept, because the inner one's activation read its
        // context; nobody read the inner one's.
        $this->assertSame(['outer'], \array_map(static fn (SpanData $span): string => $span->name, $this->recorded()));
        $this->assertSame($outer->getContext()->getSpanId(), $this->processor->get('outer')?->spanId->toString());
    }

    #[Test]
    public function spansActivatedInTurnNestByTheirWindow(): void
    {
        $this->install();
        $tracer = Globals::tracerProvider()->getTracer('acme');
        $outer = $tracer->spanBuilder('outer')->startSpan();
        $outerScope = $outer->activate();
        $this->clock->advance(self::MS);
        $inner = $tracer->spanBuilder('inner')->startSpan();
        $innerScope = $inner->activate();
        $this->clock->advance(2 * self::MS);
        $innerScope->detach();
        $inner->end();
        $this->clock->advance(self::MS);
        $outerScope->detach();
        $outer->end();

        $this->assertSame($outer->getContext()->getSpanId(), $this->span('inner')->parentSpanId?->toString());
        $this->assertSame(self::T0 + 4 * self::MS, $this->span('outer')->endEpochNanos);
    }

    #[Test]
    public function theApisTraceHelperRecordsTheSpanItRanWithTheExceptionMessageThroughTheMessageRule(): void
    {
        $span = $this->tracer()->spanBuilder('charge')->startSpan();

        try {
            trace($span, function (): never {
                $this->clock->advance(self::MS);

                throw new \DomainException(self::SECRET);
            });
        } catch (\DomainException) {
            // The helper rethrows the closure's exception.
        }

        $recorded = $this->span('charge');
        $this->assertSame(StatusCode::Error, $recorded->status->code);
        $this->assertSame(self::SANITIZED, $recorded->status->description, 'the description, the exception message, through the message rule');
        // open-telemetry/api 1.1.0's helper also passes exception.escaped, a caller's attribute like any other.
        $this->assertSame([\DomainException::class, self::SANITIZED], [$recorded->events[0]->exception?->type, $recorded->events[0]->exception?->message]);
        $this->assertStringNotContainsString('hunter2', \serialize($this->processor->spans));
    }

    #[Test]
    public function theContribPatternFindsTheSpanInTheScopeAndEndsIt(): void
    {
        $this->install();
        $span = Globals::tracerProvider()->getTracer('contrib')->spanBuilder('wp_head')->startSpan();
        Context::storage()->attach($span->storeInContext(Context::getCurrent()));
        $this->clock->advance(2 * self::MS);

        $scope = Context::storage()->scope();
        $this->assertInstanceOf(ContextStorageScopeInterface::class, $scope);
        $found = API\Span::fromContext($scope->context());
        $scope->detach();
        $found->end();

        $this->assertSame($span, $found);
        $this->assertSame(self::T0 + 2 * self::MS, $this->span('wp_head')->endEpochNanos);
    }

    #[Test]
    public function aContextReadKeepsTheSpanUnderTheMinimumUnderTheIdItReturned(): void
    {
        $span = $this->tracer()->spanBuilder('get')->startSpan();
        $context = $span->getContext();
        $this->assertSame($context, $span->getContext(), 'read twice, the same context');
        $span->end();

        $this->assertTrue($context->isValid());
        $this->assertTrue($context->isSampled());
        $this->assertSame($this->tracer->getTraceId()->toString(), $context->getTraceId());
        $this->assertSame($context->getSpanId(), $this->span('get')->spanId->toString(), 'read twice, still the recorded id');
    }

    #[Test]
    public function explicitTimestampsAreHonouredAsGiven(): void
    {
        $span = $this->tracer()->spanBuilder('batch')->setStartTimestamp(self::T0 - 5 * self::MS)->startSpan();
        $span->addEvent('flushed', [], self::T0 - 3 * self::MS);
        $span->end(self::T0 + 7 * self::MS);

        $recorded = $this->span('batch');
        $this->assertSame([self::T0 - 5 * self::MS, self::T0 + 7 * self::MS], [$recorded->startEpochNanos, $recorded->endEpochNanos]);
        $this->assertSame(self::T0 - 3 * self::MS, $recorded->events[0]->epochNanos);
    }

    #[Test]
    public function anInvertedWindowRecordsNothing(): void
    {
        $span = $this->tracer()->spanBuilder('batch')->setStartTimestamp(self::T0)->startSpan();
        $span->getContext(); // kept whatever its duration, but not a window that ends before it starts
        $span->end(self::T0 - 1);

        $this->assertSame([], $this->recorded());
        $this->assertSame([], $this->logger->records);
    }

    #[Test]
    public function aSecondEndIsIgnoredAndSoIsEverySetterAfterTheFirst(): void
    {
        $span = $this->tracer()->spanBuilder('get')->startSpan();
        $this->clock->advance(2 * self::MS);
        $span->end();
        $this->assertFalse($span->isRecording());
        $span->setAttribute('late', 1)->setAttributes(['later' => 2])->updateName('renamed')->setStatus(API\StatusCode::STATUS_ERROR);
        $span->addEvent('late')->recordException(new \RuntimeException());
        $this->clock->advance(self::MS);
        $span->end();

        $recorded = $this->recorded();
        $this->assertCount(1, $recorded);
        $this->assertSame(['get', self::T0 + 2 * self::MS, [], StatusCode::Unset], [$recorded[0]->name, $recorded[0]->endEpochNanos, $recorded[0]->events, $recorded[0]->status->code]);
        $this->assertSame([], $this->attributes('get'));
        $this->assertSame(['acme', '1.2.3'], $this->scope('get'));
    }

    #[Test]
    public function aSpanNeverEndedIsNeverRecorded(): void
    {
        $span = $this->tracer()->spanBuilder('open')->startSpan();
        $this->clock->advance(5 * self::MS);
        $span->getContext();

        $this->assertTrue($span->isRecording());
        $this->assertSame([], $this->recorded());
    }

    /** The scope is the model's, never an attribute: a caller's own otel.scope.name stays his and changes no scope. */
    #[Test]
    public function aCallersOwnScopeAttributeStaysHisAndTheScopeIsTheTracers(): void
    {
        $this->endAfter($this->tracer()->spanBuilder('get')->setAttributes(['db.system' => 'redis', 'otel.scope.name' => 'mine']), 2);

        $this->assertSame(['db.system' => 'redis', 'otel.scope.name' => 'mine'], $this->attributes('get'));
        $this->assertSame(['acme', '1.2.3'], $this->scope('get'));
    }

    #[Test]
    public function theScopeIsWrittenAsNoAttribute(): void
    {
        $this->endAfter($this->tracer()->spanBuilder('get')->setAttribute('db.system', 'redis'), 2);

        $attributes = $this->span('get')->attributes->toArray();
        $this->assertSame([], \array_filter($attributes, static fn (string $key): bool => \str_starts_with($key, 'otel.'), \ARRAY_FILTER_USE_KEY));
    }

    #[Test]
    public function aTracerWithoutAVersionHasAScopeWithoutOne(): void
    {
        $this->endAfter($this->provider()->getTracer('acme')->spanBuilder('get'), 2);

        $this->assertSame(['acme', null], $this->scope('get'));
        $this->assertSame([], $this->attributes('get'));
    }

    #[Test]
    public function anEmptyVersionIsKeptAsGiven(): void
    {
        $this->endAfter($this->provider()->getTracer('acme', '')->spanBuilder('get'), 2);

        $this->assertSame(['acme', ''], $this->scope('get'));
    }

    /** A name that is no string gives an empty name, as the OTel SDK gives it; a version that is no string none. */
    #[Test]
    public function aNameOrAVersionThatIsNoStringIsIgnored(): void
    {
        $this->endAfter($this->provider()->getTracer(42, 3)->spanBuilder('get'), 2);

        $this->assertSame(['', null], $this->scope('get'));
        $this->assertSame([], $this->attributes('get'));
    }

    #[Test]
    public function aTracerAskedWithoutANameHasAScopeWithAnEmptyName(): void
    {
        $this->endAfter($this->provider()->getTracer()->spanBuilder('get'), 2);

        $this->assertSame(['', null], $this->scope('get'));
    }

    /** Two tracers of one name share no state, and their spans carry equal scopes, which the export writes as one. */
    #[Test]
    public function twoTracersOfOneNameGiveEqualScopes(): void
    {
        $provider = $this->provider();
        $first = $provider->getTracer('Redis', '6.3.0');
        $second = $provider->getTracer('Redis', '6.3.0');
        $this->assertNotSame($first, $second);

        $this->endAfter($first->spanBuilder('first'), 2);
        $this->endAfter($second->spanBuilder('second'), 2);

        $this->assertEquals($this->span('first')->instrumentationScope, $this->span('second')->instrumentationScope);
        $this->assertSame(['Redis', '6.3.0'], $this->scope('second'));
    }

    /** @return iterable<string, array{int, SpanKind}> */
    public static function kinds(): iterable
    {
        yield 'internal' => [API\SpanKind::KIND_INTERNAL, SpanKind::Internal];
        yield 'client' => [API\SpanKind::KIND_CLIENT, SpanKind::Client];
        yield 'server' => [API\SpanKind::KIND_SERVER, SpanKind::Server];
        yield 'producer' => [API\SpanKind::KIND_PRODUCER, SpanKind::Producer];
        yield 'consumer' => [API\SpanKind::KIND_CONSUMER, SpanKind::Consumer];
    }

    #[Test]
    #[DataProvider('kinds')]
    public function theApisKindBecomesTheModelsKind(int $apiKind, SpanKind $kind): void
    {
        // Set after another kind: each kind is mapped, none is the leftover default.
        $builder = $this->tracer()->spanBuilder('get')->setSpanKind($apiKind === API\SpanKind::KIND_CLIENT ? API\SpanKind::KIND_SERVER : API\SpanKind::KIND_CLIENT);
        $this->endAfter($builder->setSpanKind($apiKind), 2);

        $this->assertSame($kind, $this->span('get')->kind);
    }

    #[Test]
    public function anUnknownKindKeepsTheKindSetBefore(): void
    {
        $builder = $this->builder();
        $builder->setSpanKind(API\SpanKind::KIND_PRODUCER);
        $builder->setSpanKind(9);
        $builder->setSpanKind('client');
        $this->endAfter($builder, 2);

        $this->assertSame(SpanKind::Producer, $this->span('get')->kind);
    }

    #[Test]
    public function theDefaultKindIsInternal(): void
    {
        $this->endAfter($this->tracer()->spanBuilder('get'), 2);

        $this->assertSame(SpanKind::Internal, $this->span('get')->kind);
    }

    /** @return iterable<string, array{list<string>, StatusCode}> */
    public static function statuses(): iterable
    {
        yield 'none' => [[], StatusCode::Unset];
        yield 'error' => [[API\StatusCode::STATUS_ERROR], StatusCode::Error];
        yield 'ok' => [[API\StatusCode::STATUS_OK], StatusCode::Ok];
        yield 'unset is ignored' => [[API\StatusCode::STATUS_ERROR, API\StatusCode::STATUS_UNSET], StatusCode::Error];
        yield 'ok is final' => [[API\StatusCode::STATUS_OK, API\StatusCode::STATUS_ERROR], StatusCode::Ok];
        yield 'ok overrides an error' => [[API\StatusCode::STATUS_ERROR, API\StatusCode::STATUS_OK], StatusCode::Ok];
        yield 'an unknown code is ignored' => [[API\StatusCode::STATUS_ERROR, 'Broken'], StatusCode::Error];
    }

    /** @param list<string> $codes */
    #[Test]
    #[DataProvider('statuses')]
    public function theStatusFollowsTheOtelRulesAnErrorKeepingItsDescriptionThroughTheMessageRule(array $codes, StatusCode $status): void
    {
        $span = $this->tracer()->spanBuilder('get')->startSpan();
        foreach ($codes as $code) {
            $span->setStatus($code, self::SECRET);
        }
        $this->clock->advance(2 * self::MS);
        $span->end();

        $recorded = $this->span('get');
        $this->assertSame($status, $recorded->status->code);
        $this->assertSame($status === StatusCode::Error ? self::SANITIZED : '', $recorded->status->description);
        $this->assertStringNotContainsString('hunter2', \serialize($this->processor->spans));
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function descriptions(): iterable
    {
        yield 'none' => [null, ''];
        yield 'not a string' => [42, ''];
        yield 'markup' => ['Payment <b>refused</b>', 'Payment refused'];
        yield 'a trace alone' => ["Stack trace:\n#0 shop.php(3): shop_login('hunter2')", ''];
    }

    #[Test]
    #[DataProvider('descriptions')]
    public function anErrorDescriptionIsAStringThroughTheMessageRule(mixed $description, string $kept): void
    {
        $span = $this->tracer()->spanBuilder('get')->startSpan();
        $span->setStatus(API\StatusCode::STATUS_ERROR, $description);
        $span->end();

        $this->assertSame([StatusCode::Error, $kept], [$this->span('get')->status->code, $this->span('get')->status->description]);
    }

    #[Test]
    public function withMessagesOffAnErrorDescriptionIsDropped(): void
    {
        $span = $this->provider(messages: false)->getTracer('acme')->spanBuilder('get')->startSpan();
        $span->setStatus(API\StatusCode::STATUS_ERROR, 'Payment refused');
        $span->end();

        $this->assertSame([StatusCode::Error, ''], [$this->span('get')->status->code, $this->span('get')->status->description]);
    }

    #[Test]
    public function anErrorStatusKeepsTheSpanUnderTheMinimum(): void
    {
        $span = $this->tracer()->spanBuilder('get')->startSpan();
        $span->setStatus(API\StatusCode::STATUS_ERROR)->end();

        $this->assertSame(StatusCode::Error, $this->span('get')->status->code);
    }

    #[Test]
    public function updateNameRenamesTheSpanUnlessTheNameIsEmptyOrNoString(): void
    {
        $span = $this->start();
        $span->updateName('mget');
        $span->updateName('');
        $span->updateName(42);
        $this->clock->advance(2 * self::MS);
        $span->end();

        $this->assertSame(['mget'], \array_map(static fn (SpanData $span): string => $span->name, $this->recorded()));
    }

    #[Test]
    public function aSpanWithoutANameIsNeverRecorded(): void
    {
        $tracer = $this->tracer();
        $this->assertInstanceOf(BridgeTracer::class, $tracer);
        $this->endAfter($tracer->spanBuilder(''), 2);
        $this->endAfter($tracer->spanBuilder(42), 2);

        $this->assertSame([], $this->recorded());
    }

    #[Test]
    public function aNullAttributeRemovesItsKeyOnTheBuilderAndOnTheSpan(): void
    {
        $span = $this->tracer()->spanBuilder('get')
            ->setAttribute('db.system', 'redis')
            ->setAttributes(['db.namespace' => '0', 'db.operation.name' => 'GET'])
            ->setAttribute('db.system', null)
            ->startSpan();
        $span->setAttribute('db.namespace', null)->setAttributes(['db.operation.name' => null, 'server.port' => 6379]);
        $this->clock->advance(2 * self::MS);
        $span->end();

        $this->assertSame(['server.port' => 6379], $this->attributes('get'));
    }

    #[Test]
    public function aKeyThatIsNoStringAndAValueTheModelRefusesAreDroppedAlone(): void
    {
        $builder = $this->builder();
        $builder->setAttribute(7, 'seven');
        $span = $builder->setAttributes([8 => 'eight', 'kept' => true, 'object' => new \stdClass()])->startSpan();
        $span->setAttribute(null, 'none')->setAttributes(new \ArrayIterator(['mixed' => [1, 'a'], 'also.kept' => 1.5]))->setAttributes('no iterable');
        $this->clock->advance(2 * self::MS);
        $span->end();

        $this->assertSame(['kept' => true, 'also.kept' => 1.5], $this->attributes('get'));
    }

    #[Test]
    public function aParentAndLinksAreIgnored(): void
    {
        $tracer = $this->tracer();
        $other = $tracer->spanBuilder('other')->startSpan();
        $parent = $other->storeInContext(Context::getCurrent());
        $this->clock->advance(self::MS);
        $builder = $tracer->spanBuilder('get')->setParent($parent)->addLink($other->getContext(), ['link' => 1]);
        $span = $builder->startSpan();
        $span->addLink($other->getContext(), ['link' => 2]);
        $this->clock->advance(2 * self::MS);
        $span->end();

        // other was never ended: get waited under the root, the span that contains it in time.
        $recorded = $this->span('get');
        $this->assertTrue($recorded->parentSpanId?->equals($this->tracer->getRootSpan()->getSpanId()));
        $this->assertSame([], $this->attributes('get'));
        $this->assertSame(['acme', '1.2.3'], $this->scope('get'));
    }

    #[Test]
    public function anEventCarriesItsFilteredAttributesAndItsTimestamp(): void
    {
        $span = $this->start();
        $this->clock->advance(self::MS);
        $span->addEvent('retry', ['attempt' => 2, 'object' => new \stdClass(), 3 => 'three']);
        $span->addEvent('');
        $span->addEvent(42);
        $this->clock->advance(self::MS);
        $span->end();

        $events = $this->span('get')->events;
        $this->assertCount(1, $events);
        $this->assertSame(['retry', self::T0 + self::MS, ['attempt' => 2]], [$events[0]->name, $events[0]->epochNanos, $events[0]->attributes->toArray()]);
        $this->assertSame([], $this->logger->records, 'an event without a name is ignored, not a failure');
    }

    #[Test]
    public function anEventHoldsAtMostTheAttributeLimit(): void
    {
        $values = [];
        for ($index = 0; $index <= AttributesFactory::ATTRIBUTE_COUNT_LIMIT; ++$index) {
            $values['a' . $index] = $index;
        }
        $span = $this->tracer()->spanBuilder('get')->startSpan();
        $span->addEvent('big', $values);
        $span->recordException(new \LogicException(), $values);
        $this->clock->advance(2 * self::MS);
        $span->end();

        $events = $this->span('get')->events;
        $this->assertCount(AttributesFactory::ATTRIBUTE_COUNT_LIMIT, $events[0]->attributes->toArray());
        $this->assertCount(AttributesFactory::ATTRIBUTE_COUNT_LIMIT, $events[1]->attributes->toArray(), 'the type is no attribute: every place is the caller\'s');
        $this->assertSame(\LogicException::class, $events[1]->exception?->type);
    }

    #[Test]
    public function theEventLimitAppliesWhenAnEventIsAdded(): void
    {
        $span = $this->tracer()->spanBuilder('get')->startSpan();
        for ($index = 1; $index <= CustomCollector::EVENT_COUNT_LIMIT; ++$index) {
            $span->addEvent('event ' . $index);
        }
        $span->addEvent('one too many')->recordException(new \RuntimeException());
        $this->clock->advance(2 * self::MS);
        $span->end();

        $events = $this->span('get')->events;
        $this->assertCount(CustomCollector::EVENT_COUNT_LIMIT, $events);
        $this->assertSame('event ' . CustomCollector::EVENT_COUNT_LIMIT, $events[CustomCollector::EVENT_COUNT_LIMIT - 1]->name);
    }

    #[Test]
    public function recordExceptionKeepsTheCallersAttributesButTheStackTrace(): void
    {
        $span = $this->tracer()->spanBuilder('get')->startSpan();
        $this->clock->advance(self::MS);
        $span->recordException(new class (self::SECRET) extends \RuntimeException {
        }, ['exception.escaped' => true, 'exception.message' => self::SECRET, 'exception.stacktrace' => self::SECRET, 'retry' => 1]);
        $span->recordException('no throwable');
        $this->clock->advance(self::MS);
        $span->end();

        $events = $this->span('get')->events;
        $this->assertCount(1, $events);
        $this->assertSame(['exception', self::T0 + self::MS], [$events[0]->name, $events[0]->epochNanos]);
        // A caller's exception.message stays an attribute, through the message rule: it wins over the data's when rendered.
        $this->assertSame(['exception.escaped' => true, 'exception.message' => self::SANITIZED, 'retry' => 1], $events[0]->attributes->toArray());
        $this->assertSame(['RuntimeException@anonymous', self::SANITIZED], [$events[0]->exception?->type, $events[0]->exception?->message]);
        $this->assertStringNotContainsString('hunter2', \serialize($this->processor->spans));
        $this->assertSame([], $this->logger->records, 'what is no throwable is ignored, not a failure');
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function components(): iterable
    {
        yield 'a plugin file' => ['plugin', 'plugin', 'my-plugin'];
        yield 'a theme file' => ['theme', 'theme', 'my-theme'];
    }

    #[Test]
    #[DataProvider('components')]
    public function aSpanEndedFromAPluginOrThemeFileIsAttributedToIt(string $component, string $type, string $name): void
    {
        [$sites, $file] = $this->callSites($component);
        $span = $this->tracer()->spanBuilder('get')->startSpan();
        $this->clock->advance(2 * self::MS);
        $sites->end($span);

        $attributes = $this->span('get')->attributes->toArray();
        $this->assertSame($type, $attributes['wp.component.type'] ?? null);
        $this->assertSame($name, $attributes['wp.component.name'] ?? null);
        $this->assertSame($file, $attributes['code.file.path'] ?? null);
        $this->assertSame(7, $attributes['code.line.number'] ?? null);
    }

    #[Test]
    public function aSpanEndedByTheApisTraceHelperIsAttributedToTheHelpersCaller(): void
    {
        [$sites, $file] = $this->callSites('plugin');
        $span = $this->tracer()->spanBuilder('get')->startSpan();
        $span->getContext(); // kept although instant

        $this->assertSame(42, $sites->trace($span));

        $attributes = $this->span('get')->attributes->toArray();
        $this->assertSame($file, $attributes['code.file.path'] ?? null);
        $this->assertSame(12, $attributes['code.line.number'] ?? null);
        $this->assertStringEndsWith('->trace', (string) ($attributes['code.function.name'] ?? ''));
    }

    #[Test]
    public function aSpanEndedByTheApisWithSpanHandlerIsAttributedToTheHandlersCaller(): void
    {
        // No minimum: the handler's span is instant.
        $this->install(new SpansLimit());
        [$sites, $file] = $this->callSites('plugin');

        $sites->withSpan();

        $this->tracer->end();
        $span = $this->processor->get('Acme\Billing::charge');
        $this->assertInstanceOf(SpanData::class, $span);
        $attributes = $span->attributes->toArray();
        $this->assertSame($file, $attributes['code.file.path'] ?? null);
        $this->assertSame(18, $attributes['code.line.number'] ?? null);
        // The handler's own code.filepath, code.lineno, code.function and code.namespace, deprecated, are dropped.
        $this->assertSame([], \array_diff_key($attributes, \array_flip(['code.file.path', 'code.line.number', 'code.function.name', 'wp.component.type', 'wp.component.name'])));
    }

    #[Test]
    public function aLongValueIsCutOnASpanAndItsEvents(): void
    {
        $long = ['body' => \str_repeat('b', 5000), 'ids' => \range(1, 200)];
        $cut = ['body' => \str_repeat('b', 2000), 'ids' => \range(1, 128)];
        $span = $this->tracer()->spanBuilder('span')->setAttributes($long)->startSpan();
        $span->setAttribute('names', \array_fill(0, 3, \str_repeat('n', 2001)));
        $span->addEvent('retry', $long);
        $span->recordException(new \RuntimeException(), $long);
        $this->clock->advance(2 * self::MS);
        $span->end();

        $this->assertSame([...$cut, 'names' => \array_fill(0, 3, \str_repeat('n', 2000))], $this->attributes('span'));
        $events = $this->span('span')->events;
        $this->assertSame($cut, $events[0]->attributes->toArray());
        $this->assertSame($cut, $events[1]->attributes->toArray());
    }

    /** A span whose size passes the trace's size limit is not recorded, and counted under otel. */
    #[Test]
    public function aSpanPastTheSizeLimitIsCountedUnderOtel(): void
    {
        $limit = new SpansLimit(SpansLimit::DEFAULT_LIMIT, [], 100_000);
        $tracer = $this->provider(collector: $this->collector($limit))->getTracer('acme');
        $span = $tracer->spanBuilder('heavy')->startSpan();
        for ($index = 0; $index < 128; ++$index) {
            $span->addEvent('event', ['payload' => \str_repeat('p', 2000)]);
        }
        $this->clock->advance(2 * self::MS);
        $span->end();
        $this->endAfter($tracer->spanBuilder('light'), 2);

        $this->assertSame(['light'], \array_map(static fn (SpanData $span): string => $span->name, $this->recorded()));
        $this->assertSame(['otel' => 1], $limit->getDroppedCounts());
    }

    /** @return iterable<string, array{int, bool}> the bytes past what is left of the size limit, and whether the event is kept */
    public static function eventsAtTheSizeLimit(): iterable
    {
        yield 'exactly what is left' => [0, true];
        yield 'one byte more' => [1, false];
    }

    /**
     * The events a pending span holds are bounded by SpansLimit::SIZE_LIMIT: an event that would pass it is not kept, as
     * one past the count is not, and a smaller one still is. The span records what it kept, under a size limit that
     * would admit more.
     */
    #[Test]
    #[DataProvider('eventsAtTheSizeLimit')]
    public function anEventPastTheSizeLimitOfTheEventsIsNotKept(int $past, bool $isKept): void
    {
        $tracer = $this->provider(collector: $this->collector(new SpansLimit(SpansLimit::DEFAULT_LIMIT, ['otel' => self::MS], \PHP_INT_MAX)))->getTracer('acme');
        $lists = [];
        for ($index = 0; $index < 16; ++$index) {
            $lists['list.' . $index] = \array_fill(0, 128, \str_repeat('l', 2000));
        }
        $big = (new SpanEvent('big', 0, (new AttributesFactory())->create($lists)))->getSize();
        // An event without attributes costs Attributes::VALUE_SIZE and its name: the name fills what is left.
        $left = SpansLimit::SIZE_LIMIT - $big - Attributes::VALUE_SIZE;
        $span = $tracer->spanBuilder('span')->startSpan();

        $span->addEvent('big', $lists);
        $span->addEvent(\str_repeat('x', $left + $past));
        $span->addEvent('y');
        $span->recordException(new \RuntimeException('kept'));
        $this->clock->advance(2 * self::MS);
        $span->end();

        $names = \array_map(static fn (SpanEvent $event): string => \substr($event->name, 0, 9), $this->span('span')->events);
        $this->assertSame($isKept ? ['big', 'xxxxxxxxx'] : ['big', 'y', 'exception'], $names);
    }

    /**
     * An exception event takes its size as any event: one that fits exactly what is left is kept, one byte more is not,
     * and the sizes add up, so a second one finds no room.
     */
    #[Test]
    #[DataProvider('eventsAtTheSizeLimit')]
    public function anExceptionEventTakesItsSizeAmongTheEvents(int $past, bool $isKept): void
    {
        $tracer = $this->provider(collector: $this->collector(new SpansLimit(SpansLimit::DEFAULT_LIMIT, ['otel' => self::MS], \PHP_INT_MAX)))->getTracer('acme');
        $exception = (new SpanEvent(SpanEvent::EXCEPTION_EVENT_NAME, 0, Attributes::create(), new ExceptionData(\RuntimeException::class, 'kept')))->getSize();
        $span = $tracer->spanBuilder('span')->startSpan();

        // A first event whose name leaves room for one exception event.
        $span->addEvent(\str_repeat('x', SpansLimit::SIZE_LIMIT - $exception - Attributes::VALUE_SIZE + $past));
        $span->recordException(new \RuntimeException('kept'));
        $span->recordException(new \RuntimeException('kept'));
        $span->end();

        $names = \array_map(static fn (SpanEvent $event): string => \substr($event->name, 0, 9), $this->span('span')->events);
        $this->assertSame($isKept ? ['xxxxxxxxx', 'exception'] : ['xxxxxxxxx'], $names);
    }

    /** An exception past the events a span holds keeps the span whatever its duration, without its event. */
    #[Test]
    public function anExceptionPastTheSizeLimitOfTheEventsStillKeepsTheSpan(): void
    {
        $tracer = $this->provider(collector: $this->collector(new SpansLimit(SpansLimit::DEFAULT_LIMIT, ['otel' => self::MS], \PHP_INT_MAX)))->getTracer('acme');
        $lists = [];
        for ($index = 0; $index < 17; ++$index) {
            $lists['list.' . $index] = \array_fill(0, 128, \str_repeat('l', 2000));
        }
        $span = $tracer->spanBuilder('instant')->startSpan();

        $span->recordException(new \RuntimeException('too large'), $lists);
        $span->end();

        $this->assertSame([], $this->span('instant')->events);
    }

    /** A builder and a span hold 128 keys at most, as the OTel SDK's: a million rows set one by one cost 128 entries. */
    #[Test]
    public function aBuilderAndASpanHoldTheirFirst128Keys(): void
    {
        $builder = $this->tracer()->spanBuilder('builder');
        for ($index = 0; $index < 1_000; ++$index) {
            $builder->setAttribute('builder.' . $index, $index);
        }
        $span = $builder->startSpan();
        $before = \memory_get_usage();
        for ($index = 0; $index < 1_000_000; ++$index) {
            $span->setAttribute('item.' . $index, $index);
        }
        $this->assertLessThan(64 * 1024, \memory_get_usage() - $before);
        $span->setAttribute('builder.0', 'overwritten');
        $this->clock->advance(2 * self::MS);
        $span->end();

        $attributes = $this->attributes('builder');
        $this->assertCount(128, $attributes, 'the builder\'s first keys, all of them: the scope takes none');
        $this->assertSame(['overwritten', 127], [$attributes['builder.0'], $attributes['builder.127']]);
        $this->assertArrayNotHasKey('item.0', $attributes);
    }

    /** @return iterable<string, array{?SpansLimit}> */
    public static function sizeLimits(): iterable
    {
        yield 'recorded' => [new SpansLimit(SpansLimit::DEFAULT_LIMIT, ['otel' => self::MS], \PHP_INT_MAX)];
        yield 'refused by its size' => [new SpansLimit(SpansLimit::DEFAULT_LIMIT, ['otel' => self::MS], 0)];
    }

    /**
     * An ended span holds neither its attributes nor its events, recorded or not: a caller keeping ended spans keeps none
     * of the package's cut copies.
     */
    #[Test]
    #[DataProvider('sizeLimits')]
    public function anEndedSpanReleasesItsAttributesAndItsEvents(SpansLimit $limit): void
    {
        $tracer = $this->provider(collector: $this->collector($limit))->getTracer('acme');
        // The classes a first span loads are not what is measured.
        $warm = $tracer->spanBuilder('warm')->startSpan();
        $warm->addEvent('event', ['values' => [\str_repeat('w', 3000)]]);
        $this->clock->advance(2 * self::MS);
        $warm->end();
        Memory::prepareMeasure();
        $before = \memory_get_usage();
        $span = $tracer->spanBuilder('released')->startSpan();
        for ($index = 0; $index < 4; ++$index) {
            $values = [];
            for ($item = 0; $item < 128; ++$item) {
                $values[] = \str_repeat('v', 3000) . $item;
            }
            // Each event holds 128 cuts of 2,000 bytes, its own copies: 256 kB.
            $span->addEvent('event', ['values' => $values]);
            $span->setAttribute('values.' . $index, $values);
        }
        unset($values);
        $this->clock->advance(2 * self::MS);

        $span->end();
        // What was recorded leaves with the trace: what stays is what the span object holds.
        $this->tracer->end();
        $this->processor->spans = [];

        $this->assertLessThan(16 * 1024, \memory_get_usage() - $before, 'the span object is kept, its data is not');
        $this->assertFalse($span->isRecording());
    }

    #[Test]
    public function whatThirdPartyCodeMayNotExportIsDroppedOrRedactedOnASpanAndItsEvents(): void
    {
        $builder = $this->tracer()->spanBuilder('builder')->setAttributes(SensitiveAttributes::GIVEN);
        $this->endAfter($builder, 2);
        $span = $this->tracer()->spanBuilder('span')->startSpan();
        $span->setAttributes(SensitiveAttributes::GIVEN);
        $span->addEvent('retry', SensitiveAttributes::GIVEN);
        $span->recordException(new \RuntimeException(), SensitiveAttributes::GIVEN);
        $this->clock->advance(2 * self::MS);
        $span->end();

        $this->assertSame(SensitiveAttributes::EXPORTED, $this->attributes('builder'));
        $this->assertSame(SensitiveAttributes::EXPORTED, $this->attributes('span'));
        $events = $this->span('span')->events;
        $this->assertSame(SensitiveAttributes::EXPORTED, $events[0]->attributes->toArray());
        $this->assertSame(SensitiveAttributes::EXPORTED, $events[1]->attributes->toArray());
        $this->assertSame(\RuntimeException::class, $events[1]->exception?->type);
        $this->assertStringNotContainsString(SensitiveAttributes::SECRET, \serialize($this->processor->spans));
    }

    #[Test]
    public function onceThePackagesTracerHasEndedAStartedSpanIsNonRecording(): void
    {
        $tracer = $this->tracer();
        $pending = $tracer->spanBuilder('pending')->startSpan();
        $this->assertTrue($tracer->isEnabled());
        $this->tracer->end();

        $this->assertFalse($tracer->isEnabled());
        $span = $tracer->spanBuilder('late')->startSpan();
        $this->assertNotInstanceOf(Span::class, $span);
        $this->assertFalse($span->isRecording());
        $this->assertFalse($span->getContext()->isValid());
        $pending->end();
        $this->assertSame([], $this->logger->records, 'nothing to report: the collector refuses quietly');
    }

    #[Test]
    public function onceTheRootHasStoppedRecordingTheTracerIsDisabled(): void
    {
        $tracer = $this->tracer();
        $this->tracer->getRootSpan()->end();

        $this->assertFalse($tracer->isEnabled());
        $this->assertNotInstanceOf(Span::class, $tracer->spanBuilder('late')->startSpan());
    }

    #[Test]
    public function aTracerWithoutARootIsDisabledAndReportsIt(): void
    {
        $this->tracer = new Tracer($this->clock, TraceId::generate(), true);
        $tracer = $this->tracer();

        $this->assertFalse($tracer->isEnabled());
        $this->assertNotInstanceOf(Span::class, $tracer->spanBuilder('get')->startSpan());
        $this->assertTrue($this->logger->hasErrorThatContains('No span has been started yet.'));
    }

    /** @return iterable<string, array{bool}> */
    public static function rethrow(): iterable
    {
        yield 'without rethrow' => [false];
        yield 'with rethrow' => [true];
    }

    #[Test]
    #[DataProvider('rethrow')]
    public function aFailingStartReturnsANonRecordingSpanAndThrowsNothing(bool $rethrow): void
    {
        $span = $this->tracer($this->failingClock(), $rethrow)->spanBuilder('get')->startSpan();

        $this->assertNotInstanceOf(Span::class, $span);
        $this->assertFalse($span->isRecording());
        $this->assertTrue($this->logger->hasErrorThatContains('clock down'));
    }

    #[Test]
    #[DataProvider('rethrow')]
    public function aFailingEndThrowsNothingAndRecordsNothing(bool $rethrow): void
    {
        $span = $this->tracer($this->failingClock(), $rethrow)->spanBuilder('get')->setStartTimestamp(self::T0)->startSpan();
        $span->end();

        $this->assertSame([], $this->recorded());
        $this->assertTrue($this->logger->hasErrorThatContains('clock down'));
    }

    /** @return iterable<string, array{\Closure(API\SpanInterface): void, bool}> */
    public static function failingEvents(): iterable
    {
        foreach (['without rethrow' => false, 'with rethrow' => true] as $name => $rethrow) {
            yield 'addEvent() ' . $name => [static function (API\SpanInterface $span): void {
                $span->addEvent('retry');
            }, $rethrow,];
            yield 'recordException() ' . $name => [static function (API\SpanInterface $span): void {
                $span->recordException(new \RuntimeException());
            }, $rethrow,];
        }
    }

    /** @param \Closure(API\SpanInterface): void $add */
    #[Test]
    #[DataProvider('failingEvents')]
    public function aFailingEventThrowsNothingAndIsReported(\Closure $add, bool $rethrow): void
    {
        $span = $this->tracer($this->failingClock(), $rethrow)->spanBuilder('get')->setStartTimestamp(self::T0)->startSpan();
        $add($span);

        $this->assertCount(1, $this->logger->records);
        $this->assertTrue($this->logger->hasErrorThatContains('clock down'));
    }

    #[Test]
    #[DataProvider('rethrow')]
    public function failuresAfterTheFirstAreCountedNotLogged(bool $rethrow): void
    {
        $span = $this->tracer($this->failingClock(), $rethrow)->spanBuilder('get')->setStartTimestamp(self::T0)->startSpan();
        $span->addEvent('retry');
        $span->recordException(new \RuntimeException());
        $span->end();

        $this->assertCount(1, $this->logger->records);
    }

    /** A generator that yields one attribute, then throws. */
    private function failingIterable(): \Generator
    {
        yield 'first' => 1;

        throw new \RuntimeException('iterator down');
    }

    #[Test]
    #[DataProvider('rethrow')]
    public function aFailingIterableGivenToTheBuilderIsIgnored(bool $rethrow): void
    {
        $this->endAfter($this->tracer(rethrow: $rethrow)->spanBuilder('get')->setAttributes($this->failingIterable()), 2);

        // Read whole before any is stored: an iterable that fails stores nothing, and is the caller's mistake.
        $this->assertSame([], $this->attributes('get'));
        $this->assertSame(['acme', '1.2.3'], $this->scope('get'));
        $this->assertSame([], $this->logger->records);
    }

    #[Test]
    #[DataProvider('rethrow')]
    public function aFailingIterableGivenToTheSpanIsIgnored(bool $rethrow): void
    {
        $span = $this->tracer(rethrow: $rethrow)->spanBuilder('get')->startSpan();
        $span->setAttributes($this->failingIterable());
        $this->clock->advance(2 * self::MS);
        $span->end();

        $this->assertSame([], $this->attributes('get'));
        $this->assertSame(['acme', '1.2.3'], $this->scope('get'));
        $this->assertSame([], $this->logger->records);
    }

    #[Test]
    #[DataProvider('rethrow')]
    public function aFailingRecordThrowsNothing(bool $rethrow): void
    {
        $this->tracer->addSpanProcessor(new class implements SpanProcessorInterface {
            public function onEnd(SpanData $span): void
            {
                throw new \RuntimeException('processor down');
            }

            public function forceFlush(): void
            {
            }
        });
        $collector = $this->collector();
        $tracer = $this->provider(rethrow: $rethrow, collector: $collector)->getTracer('acme');
        $span = $tracer->spanBuilder('outer')->startSpan();
        $this->clock->advance(self::MS);
        // A span waiting under the root inside the outer window: the outer span adopts it and dispatches it, and the
        // processor throws from inside record().
        $collector->record('custom', 'inner', self::T0, self::T0 + self::MS);
        $this->clock->advance(self::MS);
        $span->end();

        $this->assertTrue($this->logger->hasErrorThatContains('processor down'));
    }

    /** An iterable that notes it was read. */
    private function watchedIterable(): \Generator
    {
        $this->iterated = true;

        yield 'attempt' => 1;
    }

    /** @return iterable<string, array{bool, array<string, string>}> whether messages are on, and the message kept */
    public static function messageModes(): iterable
    {
        yield 'messages on: through the message rule' => [true, ['exception.message' => self::SANITIZED]];
        yield 'messages off: dropped' => [false, []];
    }

    /** @param array<string, string> $message */
    #[Test]
    #[DataProvider('messageModes')]
    public function anExceptionMessageGoesThroughTheMessageRuleAndAStackTraceNeverReachesASpanNorAnEvent(bool $messages, array $message): void
    {
        $leaks = ['exception.message' => self::SECRET, 'exception.stacktrace' => self::SECRET];
        $builder = $this->provider(collector: $this->collector(messages: $messages), messages: $messages)->getTracer('acme', '1.2.3')->spanBuilder('get');
        $this->assertInstanceOf(SpanBuilder::class, $builder);
        $builder->setAttribute('exception.message', self::SECRET);
        $builder->setAttributes([...$leaks, 'kept' => 1]);
        $span = $builder->startSpan();
        $span->setAttribute('exception.stacktrace', self::SECRET);
        $span->setAttributes($leaks);
        $span->addEvent('retry', [...$leaks, 'attempt' => 1]);
        $span->addEvent('log', $leaks);
        $this->clock->advance(2 * self::MS);
        $span->end();

        $this->assertSame([...$message, 'kept' => 1], $this->attributes('get'));
        $events = $this->span('get')->events;
        $this->assertSame([[...$message, 'attempt' => 1], $message], [$events[0]->attributes->toArray(), $events[1]->attributes->toArray()]);
        $this->assertStringNotContainsString('hunter2', \serialize($this->processor->spans));
    }

    #[Test]
    public function aContextFirstReadAfterTheEndReturnsTheRecordedId(): void
    {
        $span = $this->tracer()->spanBuilder('get')->startSpan();
        $this->clock->advance(2 * self::MS);
        $span->end();

        $this->assertSame($this->span('get')->spanId->toString(), $span->getContext()->getSpanId());
    }

    #[Test]
    public function aSpanEndedBeforeItsDetachGivesTheCurrentContextItsRecordedId(): void
    {
        $this->install();
        $span = Globals::tracerProvider()->getTracer('acme')->spanBuilder('get')->startSpan();
        $scope = $span->activate();
        $this->clock->advance(2 * self::MS);
        $span->end();
        $current = API\Span::getCurrent()->getContext()->getSpanId();
        $scope->detach();

        $this->assertSame($this->span('get')->spanId->toString(), $current);
    }

    #[Test]
    public function aParentEndedBeforeItsDetachThenReadByAChildsActivationKeepsItsRecordedId(): void
    {
        $this->install();
        $tracer = Globals::tracerProvider()->getTracer('acme');
        $parent = $tracer->spanBuilder('parent')->startSpan();
        $parentScope = $parent->activate();
        $this->clock->advance(2 * self::MS);
        $parent->end();
        $child = $tracer->spanBuilder('child')->startSpan();
        // The API reads the parent's context here, to decide whether the child is a local root.
        $child->activate()->detach();
        $child->end();
        $parentScope->detach();

        $this->assertSame($this->span('parent')->spanId->toString(), $parent->getContext()->getSpanId());
    }

    #[Test]
    public function anExceptionPastTheEventLimitStillKeepsTheSpan(): void
    {
        $span = $this->tracer()->spanBuilder('get')->startSpan();
        for ($index = 1; $index <= CustomCollector::EVENT_COUNT_LIMIT; ++$index) {
            $span->addEvent('event ' . $index);
        }
        $span->recordException(new \RuntimeException());
        $span->end();

        $events = $this->span('get')->events;
        $this->assertCount(CustomCollector::EVENT_COUNT_LIMIT, $events, 'instant, yet kept; the exception event itself is not');
        $this->assertSame('event ' . CustomCollector::EVENT_COUNT_LIMIT, $events[CustomCollector::EVENT_COUNT_LIMIT - 1]->name);
    }

    /** @return iterable<string, array{int}> */
    public static function startsBeforeTheRoot(): iterable
    {
        yield 'just before the root' => [self::T0 - 1_000 * self::MS - 1];
        yield 'hrtime() instead of the Unix time' => [1_000_000];
        yield 'a negative timestamp' => [-5];
    }

    #[Test]
    #[DataProvider('startsBeforeTheRoot')]
    public function aWindowStartingBeforeTheRootIsNotRecorded(int $start): void
    {
        $span = $this->tracer()->spanBuilder('get')->setStartTimestamp($start)->startSpan();
        $span->getContext();
        $span->end();

        $this->assertSame([], $this->recorded());
        $this->assertSame([], $this->logger->records);
    }

    #[Test]
    public function aWindowStartingWithTheRootIsRecorded(): void
    {
        $span = $this->tracer()->spanBuilder('get')->setStartTimestamp(self::T0 - 1_000 * self::MS)->startSpan();
        $span->end();

        $this->assertSame(self::T0 - 1_000 * self::MS, $this->span('get')->startEpochNanos);
    }

    #[Test]
    public function aTimestampThatIsNoIntegerIsIgnored(): void
    {
        $builder = $this->builder();
        $builder->setStartTimestamp((float) (self::T0 - 5 * self::MS));
        $builder->setStartTimestamp('9000000000');
        $span = $builder->startSpan();
        $this->assertInstanceOf(Span::class, $span);
        $this->clock->advance(self::MS);
        $span->addEvent('retry', [], '1');
        $this->clock->advance(self::MS);
        $span->end((float) self::T0);

        $recorded = $this->span('get');
        $this->assertSame([self::T0, self::T0 + 2 * self::MS, self::T0 + self::MS], [$recorded->startEpochNanos, $recorded->endEpochNanos, $recorded->events[0]->epochNanos]);
    }

    /** @return iterable<string, array{int, bool}> an event timestamp for a span started at T0, and whether it is kept */
    public static function eventTimestamps(): iterable
    {
        yield 'the span\'s start' => [self::T0, true];
        yield 'after the start' => [self::T0 + self::MS / 2, true];
        yield 'just before the start' => [self::T0 - 1, false];
        yield 'hrtime() instead of the Unix time' => [1_000_000, false];
        yield 'the epoch' => [0, false];
        yield 'a negative timestamp' => [-5, false];
    }

    #[Test]
    #[DataProvider('eventTimestamps')]
    public function anEventTimestampBeforeTheSpansStartIsReplacedByTheClock(int $timestamp, bool $isKept): void
    {
        $span = $this->start();
        $this->clock->advance(self::MS);
        $span->addEvent('retry', [], $timestamp);
        $this->clock->advance(self::MS);
        $span->end();

        $this->assertSame($isKept ? $timestamp : self::T0 + self::MS, $this->span('get')->events[0]->epochNanos);
    }

    #[Test]
    public function aClonedSpanNeverRecords(): void
    {
        $span = $this->tracer()->spanBuilder('get')->startSpan();
        $copy = clone $span;
        $this->clock->advance(2 * self::MS);
        $copy->end();
        $span->end();
        $copy->end();

        $this->assertFalse($copy->isRecording());
        $this->assertCount(1, $this->recorded());
    }

    #[Test]
    public function aSpanStartedOnceTheTracerEndedCarriesTheCurrentIds(): void
    {
        $this->install();
        $tracer = Globals::tracerProvider()->getTracer('acme');
        $this->tracer->end();

        $span = $tracer->spanBuilder('late')->startSpan();
        $scope = $span->activate();

        $this->assertFalse($span->isRecording());
        $this->assertSame($this->tracer->getTraceId()->toString(), API\Span::getCurrent()->getContext()->getTraceId());
        $this->assertSame($this->tracer->getRootSpan()->getSpanId()->toString(), $span->getContext()->getSpanId());
        $scope->detach();
    }

    #[Test]
    public function aSpanThatFailedToStartCarriesTheCurrentIds(): void
    {
        (new Configurator($this->tracer, $this->collector(), $this->failingClock(), new Rescue($this->logger)))->activate();

        $span = Globals::tracerProvider()->getTracer('acme')->spanBuilder('get')->startSpan();

        $this->assertNotInstanceOf(Span::class, $span);
        $this->assertSame($this->tracer->getRootSpan()->getSpanId()->toString(), $span->getContext()->getSpanId());
    }

    #[Test]
    public function aCurrentSpanWhoseContextCannotBeReadGivesAnInvalidFallback(): void
    {
        $this->tracer->end();
        $scope = Context::storage()->attach((new ThrowingSpan())->storeInContext(Context::getCurrent()));

        $span = $this->tracer()->spanBuilder('late')->startSpan();
        $scope->detach();

        $this->assertFalse($span->getContext()->isValid());
        $this->assertSame([], $this->logger->records, 'a third party\'s failure, not the package\'s');
    }

    #[Test]
    public function the129thEventReadsNothingOfItsAttributes(): void
    {
        $span = $this->start();
        for ($index = 1; $index <= CustomCollector::EVENT_COUNT_LIMIT; ++$index) {
            $span->addEvent('event ' . $index);
        }
        $span->addEvent('one too many', $this->watchedIterable());
        $span->recordException(new \RuntimeException(), $this->watchedIterable());

        $this->assertFalse($this->iterated);
    }

    #[Test]
    public function anEventAfterTheEndReadsNothingOfItsAttributes(): void
    {
        $span = $this->start();
        $span->end();
        $span->addEvent('late', $this->watchedIterable());
        $span->recordException(new \RuntimeException(), $this->watchedIterable());
        $span->setAttributes($this->watchedIterable());

        $this->assertFalse($this->iterated);
    }

    #[Test]
    public function aSpanStartedButNotActivatedLeavesTheActivatedSpanUnmarked(): void
    {
        $this->install();
        $tracer = Globals::tracerProvider()->getTracer('acme');
        $outer = $tracer->spanBuilder('outer')->startSpan();
        $scope = $outer->activate();
        $inner = $tracer->spanBuilder('inner')->setParent(Context::getCurrent())->startSpan();
        $inner->end();
        $scope->detach();
        $outer->end();

        $this->assertSame([], $this->recorded(), 'both instant, and nobody read the outer one\'s context');
    }

    #[Test]
    public function isRecordingMarksNothing(): void
    {
        $span = $this->tracer()->spanBuilder('get')->startSpan();
        $this->assertTrue($span->isRecording());
        $span->end();

        $this->assertSame([], $this->recorded());
    }

    #[Test]
    public function theSchemaUrlAndTheAttributesOfATracerAreIgnored(): void
    {
        $this->endAfter($this->provider()->getTracer('acme', '1.2.3', 'https://opentelemetry.io/schemas/1.25.0', ['tracer.attribute' => 1])->spanBuilder('get'), 2);

        $this->assertSame([], $this->attributes('get'));
        $this->assertSame(['acme', '1.2.3'], $this->scope('get'));
    }

    #[Test]
    public function aNonIterableGivenAsAttributesIsIgnored(): void
    {
        $builder = $this->builder();
        $builder->setAttributes('no iterable');
        $span = $builder->startSpan();
        $this->assertInstanceOf(Span::class, $span);
        $span->addEvent('retry', 'no iterable');
        $span->recordException(new \RuntimeException(), 42);
        $this->clock->advance(2 * self::MS);
        $span->end();

        $recorded = $this->span('get');
        $this->assertSame([[], [], \RuntimeException::class], [$recorded->events[0]->attributes->toArray(), $recorded->events[1]->attributes->toArray(), $recorded->events[1]->exception?->type]);
        $this->assertSame([], $this->logger->records);
    }

    #[Test]
    public function isEnabledThrowsNothingUnderRethrow(): void
    {
        $this->tracer = new Tracer($this->clock, TraceId::generate(), true);

        $this->assertFalse($this->tracer(rethrow: true)->isEnabled());
        $this->assertTrue($this->logger->hasErrorThatContains('No span has been started yet.'));
    }

    #[Test]
    public function aWriteToTheBuilderAfterTheStartDoesNotReachTheSpan(): void
    {
        $builder = $this->tracer()->spanBuilder('get')->setAttribute('early', 1);
        $span = $builder->startSpan();
        $builder->setAttribute('late', 2);
        $this->clock->advance(2 * self::MS);
        $span->end();

        $this->assertSame(['early' => 1], $this->attributes('get'));
    }
}
