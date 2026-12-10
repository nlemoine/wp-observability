<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit;

use ColinODell\PsrTestLogger\TestLogger;
use Http\Mock\Client;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\AdminCollector;
use n5s\WpObservability\Collector\AjaxCollector;
use n5s\WpObservability\Collector\BlockCollector;
use n5s\WpObservability\Collector\CollectorInterface;
use n5s\WpObservability\Collector\Collectors;
use n5s\WpObservability\Collector\CoreCollector;
use n5s\WpObservability\Collector\CronCollector;
use n5s\WpObservability\Collector\CustomCollector;
use n5s\WpObservability\Collector\DropinCollector;
use n5s\WpObservability\Collector\ErrorCollector;
use n5s\WpObservability\Collector\HttpCollector;
use n5s\WpObservability\Collector\LogCollector;
use n5s\WpObservability\Collector\LoginCollector;
use n5s\WpObservability\Collector\MailCollector;
use n5s\WpObservability\Collector\MetricCollector;
use n5s\WpObservability\Collector\OverviewCollector;
use n5s\WpObservability\Collector\PhaseCollector;
use n5s\WpObservability\Collector\PluginLoadCollector;
use n5s\WpObservability\Collector\RestCollector;
use n5s\WpObservability\Collector\SqlCollector;
use n5s\WpObservability\Collector\StopwatchCollector;
use n5s\WpObservability\Collector\TemplateRequestCollector;
use n5s\WpObservability\Collector\ThemeCollector;
use n5s\WpObservability\Collector\UpdateCollector;
use n5s\WpObservability\Collector\WpCliCollector;
use n5s\WpObservability\Collector\XmlRpcCollector;
use n5s\WpObservability\Configuration\Configuration;
use n5s\WpObservability\Container;
use n5s\WpObservability\ErrorHandler\ErrorHandler;
use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Export\Otlp\LogRecordExporter;
use n5s\WpObservability\Export\Otlp\MetricExporter;
use n5s\WpObservability\Export\Otlp\Signal;
use n5s\WpObservability\Export\Otlp\SpanExporter;
use n5s\WpObservability\Logs\Channel;
use n5s\WpObservability\Logs\ChannelLogger;
use n5s\WpObservability\Logs\LogRecord;
use n5s\WpObservability\Logs\PsrLogger;
use n5s\WpObservability\Logs\Severity;
use n5s\WpObservability\Metrics\CustomMeter;
use n5s\WpObservability\Metrics\Meter;
use n5s\WpObservability\Observability;
use n5s\WpObservability\OpenTelemetry\Configurator;
use n5s\WpObservability\Options;
use n5s\WpObservability\Propagation\MetaEmitter;
use n5s\WpObservability\Propagation\TraceContextPropagator;
use n5s\WpObservability\Request\RequestContext;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\ServerTiming\ServerTimingEmitter;
use n5s\WpObservability\ServerTiming\ServerTimingProcessor;
use n5s\WpObservability\ShutdownHandler;
use n5s\WpObservability\Spool\CronScheduler;
use n5s\WpObservability\Spool\FlushCommand;
use n5s\WpObservability\Spool\Segment;
use n5s\WpObservability\Spool\SpoolInterface;
use n5s\WpObservability\Spool\SpoolShipper;
use n5s\WpObservability\Tests\Support\ArraySpool;
use n5s\WpObservability\Tests\Support\DefaultOptions;
use n5s\WpObservability\Tests\Support\ErrorHandlerState;
use n5s\WpObservability\Tests\Support\HookState;
use n5s\WpObservability\Tests\Support\OpenTelemetryState;
use n5s\WpObservability\Tests\Support\WpCliState;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\SpansLimit;
use n5s\WpObservability\Trace\Tracer;
use Nyholm\Psr7\Factory\Psr17Factory;
use OpenTelemetry\Context\Context;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use Psr\Log\LoggerInterface;

/**
 * The objects of one boot asked of the class itself, without a boot: which collector a kind of boot has and with which
 * consumers, the collectors', namers' and ends' classes in order, each line as data, each object a boot may not have in
 * both states, and that asking registers nothing. What a site, WordPress or a backend can tell of a whole boot, the order
 * of the lines and registrations included, is BootstrapTest's.
 */
final class ContainerTest extends TestCase
{
    private const string ENDPOINT = 'http://collector.test:4318';

    /** The collectors every boot holds, between the custom one and the detail collectors, in their order. */
    private const array CONTEXT_COLLECTORS = [RestCollector::class, AdminCollector::class, AjaxCollector::class, CronCollector::class];

    private const array LAST_CONTEXT_COLLECTORS = [LoginCollector::class, XmlRpcCollector::class, TemplateRequestCollector::class, OverviewCollector::class];

    private TestLogger $logger;

    /** @var array<string, mixed> */
    private array $server;

    /** @var list<array{string, bool}> what a container asked define() for */
    private array $defines = [];

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../Support/stubs/wordpress.php';
    }

    protected function setUp(): void
    {
        $this->logger = new TestLogger();
        $this->server = $_SERVER;
        // A request served over HTTP, unless a test says otherwise.
        unset($_SERVER['REQUEST_URI'], $_SERVER['QUERY_STRING'], $_SERVER['HTTP_TRACEPARENT'], $_SERVER['HTTP_TRACESTATE']);
        $_SERVER['REQUEST_METHOD'] = 'GET';
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        Observability::set(null);
        ErrorHandlerState::reset();
        OpenTelemetryState::reset();
        WpCliState::reset();
    }

    /**
     * A container as Bootstrap::start() builds one, from the variables, the options over Bootstrap's defaults and the
     * constants the boot's reader answers (none: the process's).
     *
     * @param array<string, string> $variables
     * @param array<string, mixed> $options
     * @param ?array<string, mixed> $constants
     * @param ?\Closure(string): bool $functionExists
     */
    private function container(array $variables = [], array $options = [], ?array $constants = null, ?\Closure $functionExists = null, ?\Closure $gethostname = null): Container
    {
        $env = static fn (string $name): ?string => $variables[$name] ?? null;
        $define = function (string $name, bool $value): bool {
            $this->defines[] = [$name, $value];

            return true;
        };

        return new Container(
            new Options(...[...DefaultOptions::getArguments(), ...$options]),
            Configuration::fromEnvironment($env),
            new Rescue($this->logger),
            $env,
            $functionExists ?? \function_exists(...),
            $gethostname ?? static fn (): string => 'web-1',
            static fn (): int => 4242,
            $define,
            $constants === null ? null : static fn (string $name): bool => \array_key_exists($name, $constants),
            $constants === null ? null : static fn (string $name): mixed => $constants[$name] ?? null,
        );
    }

    /** @return array<string, mixed> the options of a boot that exports through a client and its factories */
    private function exporting(array $options = []): array
    {
        $factory = new Psr17Factory();

        return ['httpClient' => new Client($factory), 'requestFactory' => $factory, 'streamFactory' => $factory, ...$options];
    }

    /**
     * The collectors a registry holds, in the order they will register: read from its queue, which only attach()
     * empties, and which the registry has no reason to expose.
     *
     * @return list<CollectorInterface>
     */
    private function queued(Collectors $collectors): array
    {
        $queued = $this->read($collectors, 'pending');
        $this->assertIsArray($queued);

        return \array_values(\array_filter($queued, static fn (mixed $collector): bool => $collector instanceof CollectorInterface));
    }

    /**
     * The classes of the collectors a registry holds, in their order.
     *
     * @return list<class-string>
     */
    private function classes(Collectors $collectors): array
    {
        return \array_map(static fn (object $collector): string => $collector::class, $this->queued($collectors));
    }

    /** A private property of a collector, read through a closure bound to its class. */
    private function read(object $collector, string $property): mixed
    {
        $read = \Closure::bind(static fn (object $collector): mixed => $collector->{$property}, null, $collector::class);
        $this->assertInstanceOf(\Closure::class, $read);

        return $read($collector);
    }

    #[Test]
    public function theRequestsFactsAreReadByTheConstructor(): void
    {
        $this->assertSame(RequestContext::Front, $this->container()->context);
        $this->assertSame(RequestContext::WpCli, $this->container(constants: ['WP_CLI' => true])->context);
        $this->assertSame('GET', $this->container()->request->method);
    }

    /** @return iterable<string, array{array<string, string>, array<string, mixed>, ?array<string, mixed>, list<class-string>}> */
    public static function collectorBoots(): iterable
    {
        $details = [DropinCollector::class, HttpCollector::class, PluginLoadCollector::class, ThemeCollector::class, BlockCollector::class, StopwatchCollector::class];
        yield 'a web request, sampled' => [[], [], null, [
            CustomCollector::class, ErrorCollector::class, LogCollector::class, PhaseCollector::class, ...self::CONTEXT_COLLECTORS,
            ...self::LAST_CONTEXT_COLLECTORS, ...$details, CoreCollector::class,
        ],];
        // The HTTP collector for the outgoing header alone.
        yield 'a web request, unsampled' => [['OTEL_TRACES_SAMPLER' => 'always_off'], [], null, [
            ErrorCollector::class, LogCollector::class, PhaseCollector::class, ...self::CONTEXT_COLLECTORS,
            ...self::LAST_CONTEXT_COLLECTORS, HttpCollector::class, CoreCollector::class,
        ],];
        yield 'a web request, unsampled, without a propagator' => [['OTEL_TRACES_SAMPLER' => 'always_off', 'OTEL_PROPAGATORS' => 'none'], [], null, [
            ErrorCollector::class, LogCollector::class, PhaseCollector::class, ...self::CONTEXT_COLLECTORS,
            ...self::LAST_CONTEXT_COLLECTORS, CoreCollector::class,
        ],];
        yield 'a WP-CLI run' => [[], [], ['WP_CLI' => true], [
            CustomCollector::class, ErrorCollector::class, LogCollector::class, PhaseCollector::class, ...self::CONTEXT_COLLECTORS,
            WpCliCollector::class, ...self::LAST_CONTEXT_COLLECTORS, ...$details, CoreCollector::class,
        ],];
        yield 'every channel, metrics, the SQL draw and metric' => [['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT, 'OTEL_METRICS_EXPORTER' => 'otlp'], ['logChannels' => self::channels(), 'sqlQueriesSampleRate' => 1.0, 'sqlQueriesMetrics' => true, 'exporting' => true], null, [
            CustomCollector::class, ErrorCollector::class, LogCollector::class, MetricCollector::class, PhaseCollector::class, ...self::CONTEXT_COLLECTORS,
            ...self::LAST_CONTEXT_COLLECTORS, ...$details, SqlCollector::class, MailCollector::class, UpdateCollector::class, CoreCollector::class,
        ],];
        // Metrics give the HTTP collector, and the SQL one with the switch, a consumer on an unsampled boot; the other
        // detail collectors stay behind the sampling decision.
        $metrics = ['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT, 'OTEL_METRICS_EXPORTER' => 'otlp', 'OTEL_TRACES_SAMPLER' => 'always_off'];
        yield 'unsampled, metrics exported' => [$metrics, ['exporting' => true], null, [
            ErrorCollector::class, LogCollector::class, MetricCollector::class, PhaseCollector::class, ...self::CONTEXT_COLLECTORS,
            ...self::LAST_CONTEXT_COLLECTORS, HttpCollector::class, CoreCollector::class,
        ],];
        yield 'unsampled, metrics exported, the SQL metric on' => [$metrics, ['sqlQueriesMetrics' => true, 'exporting' => true], null, [
            ErrorCollector::class, LogCollector::class, MetricCollector::class, PhaseCollector::class, ...self::CONTEXT_COLLECTORS,
            ...self::LAST_CONTEXT_COLLECTORS, HttpCollector::class, SqlCollector::class, CoreCollector::class,
        ],];
        yield 'every channel, unsampled, without a propagator' => [['OTEL_TRACES_SAMPLER' => 'always_off', 'OTEL_PROPAGATORS' => 'none'], ['logChannels' => self::channels()], null, [
            ErrorCollector::class, LogCollector::class, PhaseCollector::class, ...self::CONTEXT_COLLECTORS,
            ...self::LAST_CONTEXT_COLLECTORS, HttpCollector::class, SqlCollector::class, MailCollector::class, UpdateCollector::class, CoreCollector::class,
        ],];
    }

    /** @return array<string, Channel> every channel, as withLogChannels() keeps them */
    private static function channels(): array
    {
        $channels = [];
        foreach (Channel::cases() as $channel) {
            $channels[$channel->value] = $channel;
        }

        return $channels;
    }

    /**
     * The collectors in the order they register: the custom one first, the phases before the context collectors and the
     * plugin loads, WP-CLI's before the core collector, the core collector last; the SQL collector last of the detail
     * collectors, then those born with a channel.
     *
     * @param array<string, string> $variables
     * @param array<string, mixed> $options
     * @param ?array<string, mixed> $constants
     * @param list<class-string> $expected
     */
    #[Test]
    #[DataProvider('collectorBoots')]
    public function theCollectorsAreQueuedInTheirOrder(array $variables, array $options, ?array $constants, array $expected): void
    {
        $isExporting = (bool) ($options['exporting'] ?? false);
        unset($options['exporting']);
        $container = $this->container($variables, $isExporting ? $this->exporting($options) : $options, $constants);

        $collectors = $container->getCollectors();

        $this->assertSame($expected, $this->classes($collectors));
        $this->assertSame($collectors, $container->getCollectors(), 'one registry per boot');
    }

    #[Test]
    public function theQueuedCollectorsAreTheOnesTheOtherMethodsGive(): void
    {
        $container = $this->container(['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT], $this->exporting(['logChannels' => self::channels(), 'sqlQueriesSampleRate' => 1.0]), ['WP_CLI' => true]);

        $queued = $this->queued($container->getCollectors());

        foreach ([$container->getCustomCollector(), $container->getErrorCollector(), $container->getPhaseCollector(), $container->getDropinCollector(), $container->getHttpCollector(), $container->getSqlCollector(), $container->getWpCliCollector()] as $collector) {
            $this->assertNotNull($collector);
            $this->assertCount(1, \array_filter($queued, static fn (object $queuedCollector): bool => $queuedCollector === $collector), $collector::class);
        }
    }

    /**
     * The objects two collaborators must share are one object: the hook registry of the drop-in markers and of the
     * bootstrap boundary, the records' budget of the captured errors and of the PSR-3 logger, the spans limit of every
     * detail collector and of the root counters, the Server-Timing processor of the tracer and of the emitter.
     */
    #[Test]
    public function theObjectsTwoCollaboratorsShareAreOne(): void
    {
        $container = $this->container(options: ['sqlQueriesSampleRate' => 1.0]);
        $queued = $this->queued($container->getCollectors());
        $byClass = [];
        foreach ($queued as $collector) {
            $byClass[$collector::class] = $collector;
        }
        $dropins = $container->getDropinCollector();
        $this->assertInstanceOf(DropinCollector::class, $dropins);

        $this->assertSame($this->read($byClass[CoreCollector::class], 'registry'), $this->read($dropins, 'registry'));
        $this->assertSame($this->read($container->getErrorCollector(), 'limits'), $this->read($container->getPsrLogger(), 'limits'));
        $limit = $container->getSpansLimit();
        foreach ([OverviewCollector::class, CustomCollector::class, DropinCollector::class, HttpCollector::class, SqlCollector::class] as $class) {
            $this->assertSame($limit, $this->read($byClass[$class], 'limit'), $class);
        }

        // The Server-Timing processor the boot adds to the tracer is the one the emitter renders from.
        $timed = $this->container(options: ['serverTiming' => true]);
        $emitter = $timed->createServerTimingEmitter();
        $this->assertInstanceOf(ServerTimingEmitter::class, $emitter);
        $this->assertSame($timed->getServerTimingProcessor(), $this->read($emitter, 'processor'));
    }

    /** @return iterable<string, array{?array<string, mixed>, list<class-string>}> */
    public static function namerBoots(): iterable
    {
        $contexts = [TemplateRequestCollector::class, RestCollector::class, AdminCollector::class, AjaxCollector::class, CronCollector::class, LoginCollector::class, XmlRpcCollector::class];
        yield 'a web request' => [null, [...$contexts, Observability::class]];
        yield 'a WP-CLI run' => [['WP_CLI' => true], [...$contexts, WpCliCollector::class, Observability::class]];
    }

    /**
     * One namer per context, then Observability, last: the one namer that overrides the context's.
     *
     * @param ?array<string, mixed> $constants
     * @param list<class-string> $expected
     */
    #[Test]
    #[DataProvider('namerBoots')]
    public function theNamersAreInTheirOrderObservabilityLast(?array $constants, array $expected): void
    {
        $container = $this->container(constants: $constants);

        $namers = $container->getNamers();

        $this->assertSame($expected, \array_map(static fn (object $namer): string => $namer::class, $namers));
        $this->assertSame($container->getObservability(), \end($namers));
    }

    /** @return iterable<string, array{array<string, string>, array<string, mixed>, list<class-string>}> */
    public static function endBoots(): iterable
    {
        $unsampled = ['OTEL_TRACES_SAMPLER' => 'always_off', 'OTEL_PROPAGATORS' => 'none'];
        yield 'a sampled boot' => [[], [], [CustomCollector::class, DropinCollector::class, PhaseCollector::class, ErrorCollector::class]];
        yield 'an unsampled boot' => [$unsampled, [], [PhaseCollector::class, ErrorCollector::class]];
        yield 'an unsampled boot with a channel' => [$unsampled, ['logChannels' => ['mail' => Channel::Mail]], [PhaseCollector::class, ChannelLogger::class, ErrorCollector::class]];
        yield 'an unsampled boot with the db channel: the failed queries read before the recorder ends' => [$unsampled, ['logChannels' => ['db' => Channel::Db]], [PhaseCollector::class, SqlCollector::class, ChannelLogger::class, ErrorCollector::class]];
        yield 'a sampled boot drawn for SQL, every channel' => [[], ['sqlQueriesSampleRate' => 1.0, 'logChannels' => self::channels()], [CustomCollector::class, DropinCollector::class, PhaseCollector::class, SqlCollector::class, ChannelLogger::class, ErrorCollector::class]];
    }

    /**
     * What the final step closes, in order: the trace() calls still open, a page-cache hit's drop-in span, the phases,
     * the failed queries, the channels' failures, the captured errors last; each the object the registry holds.
     *
     * @param array<string, string> $variables
     * @param array<string, mixed> $options
     * @param list<class-string> $expected
     */
    #[Test]
    #[DataProvider('endBoots')]
    public function theEndsAreInTheirOrder(array $variables, array $options, array $expected): void
    {
        $container = $this->container($variables, $options);

        $ends = $container->getEnds();

        $this->assertSame($expected, \array_map(static fn (object $end): string => $end::class, $ends));
        $this->assertSame(\array_values(\array_filter([$container->getCustomCollector(), $container->getDropinCollector(), $container->getPhaseCollector(), $container->getSqlCollector(), $container->getChannelLogger(), $container->getErrorCollector()])), $ends);
    }

    /**
     * @return iterable<string, array{array<string, string>, bool, bool, bool, bool}> the variables, a method, a client,
     *         then whether the HTTP collector has the spans limit and records the client metric
     */
    public static function clientMetricBoots(): iterable
    {
        $unsampled = ['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT, 'OTEL_TRACES_SAMPLER' => 'always_off'];
        $sampled = ['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT];
        $metrics = ['OTEL_METRICS_EXPORTER' => 'otlp'];

        yield 'unsampled without metrics' => [$unsampled, true, true, false, false];
        yield 'sampled without metrics' => [$sampled, true, true, true, false];
        yield 'unsampled with metrics and a method' => [$unsampled + $metrics, true, true, false, true];
        yield 'sampled with metrics and a method' => [$sampled + $metrics, true, true, true, true];
        yield 'unsampled with metrics and no method' => [$unsampled + $metrics, false, true, false, false];
        yield 'sampled with metrics and no method' => [$sampled + $metrics, false, true, true, false];
        yield 'unsampled with metrics asked for and no endpoint' => [['OTEL_TRACES_SAMPLER' => 'always_off'] + $metrics, true, true, false, false];
        yield 'unsampled with metrics asked for and no client' => [$unsampled + $metrics, true, false, false, false];
    }

    /**
     * The HTTP collector's consumers: the spans limit for an exported trace, the meter for a boot that exports metrics
     * and serves an HTTP request. The propagator builds the collector on every one of these boots; asking says nothing.
     *
     * @param array<string, string> $variables
     */
    #[Test]
    #[DataProvider('clientMetricBoots')]
    public function theHttpCollectorGetsTheLimitForItsSpansAndTheMeterForItsMetric(array $variables, bool $hasMethod, bool $hasClient, bool $hasSpans, bool $hasMetric): void
    {
        if (!$hasMethod) {
            unset($_SERVER['REQUEST_METHOD']);
        }
        $container = $this->container($variables, $hasClient ? $this->exporting() : []);

        $http = $container->getHttpCollector();

        $this->assertInstanceOf(HttpCollector::class, $http);
        $this->assertSame($hasSpans ? $container->getSpansLimit() : null, $this->read($http, 'limit'));
        $this->assertSame($hasMetric, $container->getMeter()?->get('http.client.request.duration') !== null);
        $this->assertSame($http, $container->getHttpCollector(), 'built once');
        $this->assertSame([], $this->logger->records);
    }

    /**
     * @return iterable<string, array{array<string, string>, bool, bool, float, bool, bool, bool, bool}> the variables, a
     *         method, a client, the SQL rate, the switch, then whether the collector has the spans limit and records the
     *         metric, and whether the switch's line is said
     */
    public static function sqlCollectorBoots(): iterable
    {
        $unsampled = ['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT, 'OTEL_TRACES_SAMPLER' => 'always_off'];
        $sampled = ['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT];
        $metrics = ['OTEL_METRICS_EXPORTER' => 'otlp'];

        // The nine rows of the combinations: exported (S), drawn for SQL (D), metrics (M), the switch (W). Without
        // metrics asked for the switch says nothing: OTEL_METRICS_EXPORTER decides per environment.
        yield 'S no, M no, W on' => [$unsampled, true, true, 0.0, true, false, false, false];
        yield 'S no, M yes, W off' => [$unsampled + $metrics, true, true, 0.0, false, false, false, false];
        yield 'S no, M yes, W on' => [$unsampled + $metrics, true, true, 0.0, true, false, true, false];
        yield 'S yes, D no, M no, W on' => [$sampled, true, true, 0.0, true, false, false, false];
        yield 'S yes, D no, M yes, W off' => [$sampled + $metrics, true, true, 0.0, false, false, false, false];
        yield 'S yes, D no, M yes, W on' => [$sampled + $metrics, true, true, 0.0, true, false, true, false];
        yield 'S yes, D yes, M no, W on' => [$sampled, true, true, 1.0, true, true, false, false];
        yield 'S yes, D yes, M yes, W off' => [$sampled + $metrics, true, true, 1.0, false, true, false, false];
        yield 'S yes, D yes, M yes, W on' => [$sampled + $metrics, true, true, 1.0, true, true, true, false];
        // A meter, and no method: no metric consumer, and nothing said.
        yield 'unsampled with metrics and no method, W on' => [$unsampled + $metrics, false, true, 0.0, true, false, false, false];
        yield 'drawn with metrics and no method, W on' => [$sampled + $metrics, false, true, 1.0, true, true, false, false];
        // Metrics asked for and not exported: the only boots that say the switch's line.
        yield 'metrics asked for without an endpoint, W on' => [['OTEL_TRACES_SAMPLER' => 'always_off'] + $metrics, true, true, 0.0, true, false, false, true];
        yield 'metrics asked for without a client, W on' => [$unsampled + $metrics, true, false, 0.0, true, false, false, true];
        yield 'metrics turned off, W on' => [['OTEL_METRICS_EXPORTER' => 'none'], true, true, 0.0, true, false, false, false];
    }

    /**
     * The SQL collector is built for its spans (an exported trace the draw passed) or for its metric (the switch, on a
     * boot that exports metrics, for a root with a method), with neither none at all; and the switch's line, as data,
     * only when metrics were asked for and cannot be exported.
     *
     * @param array<string, string> $variables
     */
    #[Test]
    #[DataProvider('sqlCollectorBoots')]
    public function theSqlCollectorIsBuiltForItsSpansOrForItsMetric(array $variables, bool $hasMethod, bool $hasClient, float $rate, bool $isOn, bool $hasSpans, bool $hasMetric, bool $isSaid): void
    {
        if (!$hasMethod) {
            unset($_SERVER['REQUEST_METHOD']);
        }
        $options = ['sqlQueriesSampleRate' => $rate, 'sqlQueriesMetrics' => $isOn];
        $container = $this->container($variables, $hasClient ? $this->exporting($options) : $options);

        $sql = $container->getSqlCollector();

        $this->assertSame($hasSpans || $hasMetric, $sql instanceof SqlCollector);
        if ($sql instanceof SqlCollector) {
            $this->assertSame($hasSpans ? $container->getSpansLimit() : null, $this->read($sql, 'limit'));
            $this->assertSame($sql, $container->getSqlCollector(), 'built once');
        }
        $this->assertSame($hasMetric, $container->getMeter()?->get('db.client.operation.duration') !== null);
        $this->assertSame($isSaid ? 'Bootstrap::withSqlQueriesMetrics() is ignored: no metric is exported (it needs a metrics endpoint and an HTTP client), so db.client.operation.duration is not sent and SAVEQUERIES is not defined for it.' : null, $container->getSqlQueriesMetricsWarning());
        $this->assertSame([], $this->logger->records, 'asking says nothing');
        $this->assertSame([], $this->defines, 'SAVEQUERIES is defined when the collector registers, not when it is built');
    }

    /** Nothing under WP-CLI, where no query is measured whatever the export. */
    #[Test]
    public function theSwitchsLineIsNotSaidUnderWpCli(): void
    {
        $variables = ['OTEL_METRICS_EXPORTER' => 'otlp'];

        $this->assertNull($this->container($variables, ['sqlQueriesMetrics' => true], ['WP_CLI' => true])->getSqlQueriesMetricsWarning());
        $this->assertNotNull($this->container($variables, ['sqlQueriesMetrics' => true])->getSqlQueriesMetricsWarning(), 'the same boot outside WP-CLI');
    }

    /**
     * @return iterable<string, array{array<string, string>, array<string, Channel>, bool, bool}> the variables, the
     *         channels, whether the HTTP collector is built, whether it holds the recorder
     */
    public static function httpChannelBoots(): iterable
    {
        $unsampled = ['OTEL_TRACES_SAMPLER' => 'always_off', 'OTEL_PROPAGATORS' => 'none'];
        yield 'unsampled without a header or a channel: no collector' => [$unsampled, [], false, false];
        yield 'unsampled without a header, the channel: built for it alone' => [$unsampled, ['http' => Channel::Http], true, true];
        yield 'unsampled without a header, other channels' => [$unsampled, ['db' => Channel::Db, 'mail' => Channel::Mail], false, false];
        yield 'unsampled with the header, the channel' => [['OTEL_TRACES_SAMPLER' => 'always_off'], ['http' => Channel::Http], true, true];
        yield 'sampled, the channel: one collector for both' => [[], ['http' => Channel::Http], true, true];
        yield 'sampled without the channel' => [[], [], true, false];
    }

    /**
     * The http channel is a consumer of the HTTP collector: built for it alone on an unsampled boot that has neither a
     * metric nor a header to write; on a sampled boot the same collector holds it. The recorder is the boot's one.
     *
     * @param array<string, string> $variables
     * @param array<string, Channel> $channels
     */
    #[Test]
    #[DataProvider('httpChannelBoots')]
    public function theHttpChannelIsAConsumerOfTheOneHttpCollector(array $variables, array $channels, bool $isBuilt, bool $hasLogger): void
    {
        $container = $this->container($variables, ['logChannels' => $channels]);

        $http = $container->getHttpCollector();

        $this->assertSame($isBuilt, $http instanceof HttpCollector);
        $this->assertSame($hasLogger ? $container->getChannelLogger() : null, $http instanceof HttpCollector ? $this->read($http, 'logger') : null);
    }

    /** The SQL collector is built for the db channel alone, with the recorder; without any consumer, none. */
    #[Test]
    public function theSqlCollectorIsBuiltForTheDbChannelAlone(): void
    {
        $unsampled = ['OTEL_TRACES_SAMPLER' => 'always_off'];
        $container = $this->container($unsampled, ['logChannels' => ['db' => Channel::Db]]);

        $sql = $container->getSqlCollector();

        $this->assertInstanceOf(SqlCollector::class, $sql);
        $this->assertSame($container->getChannelLogger(), $this->read($sql, 'logger'));
        $this->assertNull($this->read($sql, 'limit'));
        $this->assertNull($this->container($unsampled)->getSqlCollector());
    }

    /** @return iterable<string, array{array<string, Channel>, list<Channel>}> the channels on, then those that get the recorder */
    public static function channelLoggers(): iterable
    {
        yield 'none' => [[], []];
        yield 'one' => [['mail' => Channel::Mail], [Channel::Mail]];
        yield 'two' => [['db' => Channel::Db, 'rest' => Channel::Rest], [Channel::Db, Channel::Rest]];
        yield 'every channel' => [self::channels(), Channel::cases()];
    }

    /**
     * One recorder per boot, built when a channel is on; a collector of a channel gets it only when that channel is on.
     *
     * @param array<string, Channel> $channels
     * @param list<Channel> $expected
     */
    #[Test]
    #[DataProvider('channelLoggers')]
    public function theRecorderIsGivenToTheChannelsThatAreOn(array $channels, array $expected): void
    {
        $container = $this->container(options: ['logChannels' => $channels]);

        $recorder = $container->getChannelLogger();

        $this->assertSame($expected !== [], $recorder instanceof ChannelLogger);
        foreach (Channel::cases() as $channel) {
            $this->assertSame(\in_array($channel, $expected, true) ? $recorder : null, $container->getChannelLogger($channel), $channel->value);
        }
        $this->assertSame($recorder, $container->getChannelLogger());
    }

    #[Test]
    public function theRestAndCronCollectorsHoldTheirChannelsRecorder(): void
    {
        $container = $this->container(options: ['logChannels' => ['rest' => Channel::Rest]]);
        $queued = $this->queued($container->getCollectors());
        $byClass = [];
        foreach ($queued as $collector) {
            $byClass[$collector::class] = $collector;
        }

        $this->assertSame($container->getChannelLogger(), $this->read($byClass[RestCollector::class], 'logger'));
        $this->assertNull($this->read($byClass[CronCollector::class], 'logger'), 'cron is off');
    }

    /**
     * The identity's line, as data: none when the identity is off or given; the site that asked is told it is ignored;
     * a default identity that cannot be read is told in words of its own.
     *
     * @return iterable<string, array{array<string, string>, array<string, mixed>, list<string>, ?string}> the variables,
     *         the options, the functions missing, then the line
     */
    public static function serviceInstanceWarnings(): iterable
    {
        $metrics = ['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT, 'OTEL_METRICS_EXPORTER' => 'otlp'];
        yield 'off' => [[], [], [], null];
        yield 'asked for and given' => [[], ['serviceInstance' => true], [], null];
        yield 'on by default and given' => [$metrics, ['exporting' => true], [], null];
        yield 'asked for, the environment sets one' => [['OTEL_RESOURCE_ATTRIBUTES' => 'service.instance.id=mine'], ['serviceInstance' => true], [], 'Bootstrap::withServiceInstance() is ignored: service.instance.id is set in OTEL_RESOURCE_ATTRIBUTES, which wins.'];
        yield 'on by default, the environment sets one' => [$metrics + ['OTEL_RESOURCE_ATTRIBUTES' => 'service.instance.id=mine'], ['exporting' => true], [], null];
        yield 'asked for, unreadable' => [[], ['serviceInstance' => true], ['gethostname'], 'Bootstrap::withServiceInstance() is ignored: the host name or the process id cannot be read (gethostname() or getmypid() is disabled or failed), so no service.instance.id is added.'];
        yield 'on by default, unreadable' => [$metrics, ['exporting' => true], ['getmypid'], 'No service.instance.id could be added to the resource: the host name or the process id cannot be read (gethostname() or getmypid() is disabled or failed), so the metrics of concurrent PHP workers share one series.'];
        yield 'on by default with a spool, unreadable' => [$metrics, ['exporting' => true, 'spool' => true], ['gethostname'], 'No service.instance.id could be added to the resource: the host name cannot be read (gethostname() is disabled or failed), so the spooled metrics of several hosts share one series.'];
    }

    /**
     * @param array<string, string> $variables
     * @param array<string, mixed> $options
     * @param list<string> $missing
     */
    #[Test]
    #[DataProvider('serviceInstanceWarnings')]
    public function theIdentitysLineIsData(array $variables, array $options, array $missing, ?string $expected): void
    {
        if ((bool) ($options['spool'] ?? false)) {
            $options['spool'] = new ArraySpool(new TestClock(1_800_000_000 * 1_000_000_000));
        }
        $isExporting = (bool) ($options['exporting'] ?? false);
        unset($options['exporting']);
        $functionExists = static fn (string $name): bool => !\in_array($name, $missing, true) && \function_exists($name);

        $container = $this->container($variables, $isExporting ? $this->exporting($options) : $options, functionExists: $functionExists);

        $this->assertSame($expected, $container->getServiceInstanceWarning());
        $this->assertSame([], $this->logger->records, 'data, not said');
    }

    /** A read that throws costs the identity only, and is logged by its own Rescue, as a header that throws is. */
    #[Test]
    public function aThrowingIdentityReadIsLoggedByItsOwnRescue(): void
    {
        $container = $this->container(options: ['serviceInstance' => true], gethostname: static fn (): string => throw new \RuntimeException('planted'));

        $this->assertStringStartsWith('Bootstrap::withServiceInstance() is ignored: ', (string) $container->getServiceInstanceWarning());
        $this->assertTrue($this->logger->hasErrorThatContains('planted'));
    }

    /**
     * The host name's line, as data: only the site that asked for a name its host cannot give is told.
     *
     * @return iterable<string, array{array<string, string>, array<string, mixed>, list<string>, ?string}> the variables,
     *         the options, the functions missing, then the line
     */
    public static function hostNameWarnings(): iterable
    {
        $line = 'Bootstrap::withHostName() is ignored: the host name cannot be read (gethostname() is disabled or failed), so no host.name is added.';
        yield 'not called and given' => [[], [], [], null];
        yield 'not called, unreadable' => [[], [], ['gethostname'], null];
        yield 'asked for and given' => [[], ['hostName' => true], [], null];
        yield 'asked for, unreadable' => [[], ['hostName' => true], ['gethostname'], $line];
        yield 'asked for, unreadable, the environment sets one' => [['OTEL_RESOURCE_ATTRIBUTES' => 'host.name=front-a'], ['hostName' => true], ['gethostname'], null];
        yield 'asked for, unreadable, the environment sets an empty one' => [['OTEL_RESOURCE_ATTRIBUTES' => 'host.name='], ['hostName' => true], ['gethostname'], $line];
        yield 'turned off, unreadable' => [[], ['hostName' => false], ['gethostname'], null];
    }

    /**
     * @param array<string, string> $variables
     * @param array<string, mixed> $options
     * @param list<string> $missing
     */
    #[Test]
    #[DataProvider('hostNameWarnings')]
    public function theHostNamesLineIsData(array $variables, array $options, array $missing, ?string $expected): void
    {
        $functionExists = static fn (string $name): bool => !\in_array($name, $missing, true) && \function_exists($name);

        $container = $this->container($variables, $options, functionExists: $functionExists);

        $this->assertSame($expected, $container->getHostNameWarning());
        $this->assertSame([], $this->logger->records, 'data, not said');
    }

    /** @return iterable<string, array{?bool, array<string, string>, int}> the option, the variables, then the reads */
    public static function hostNameReads(): iterable
    {
        yield 'not called' => [null, [], 0];
        yield 'turned off' => [false, [], 0];
        yield 'asked for' => [true, [], 1];
        yield 'asked for, the environment sets one' => [true, ['OTEL_RESOURCE_ATTRIBUTES' => 'host.name=front-a'], 0];
    }

    /**
     * The line is asked for at every boot, a resource is built only by a boot that exports: the name is read for the
     * line only when the site asked for it, so a boot that exports nothing reads nothing.
     *
     * @param array<string, string> $variables
     */
    #[Test]
    #[DataProvider('hostNameReads')]
    public function theHostsNameIsNotReadForALineNobodyAskedFor(?bool $option, array $variables, int $reads): void
    {
        $calls = 0;
        $gethostname = static function () use (&$calls): string {
            ++$calls;

            return 'web-1';
        };
        $container = $this->container($variables, ['hostName' => $option], gethostname: $gethostname);

        $this->assertNull($container->getHostNameWarning());
        $this->assertNull($container->getHostNameWarning());
        $this->assertSame($reads, $calls);
    }

    /** @return iterable<string, array{array<string, string>, bool}> */
    public static function exceptionSignals(): iterable
    {
        yield 'the default' => [[], false];
        yield 'logs, without a logs endpoint' => [['OTEL_SEMCONV_EXCEPTION_SIGNAL_OPT_IN' => 'logs'], true];
        yield 'logs, with a logs endpoint' => [['OTEL_SEMCONV_EXCEPTION_SIGNAL_OPT_IN' => 'logs', 'OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT], false];
        yield 'logs, the logs exporter off' => [['OTEL_SEMCONV_EXCEPTION_SIGNAL_OPT_IN' => 'logs', 'OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT, 'OTEL_LOGS_EXPORTER' => 'none'], true];
        yield 'logs/dup, without a logs endpoint' => [['OTEL_SEMCONV_EXCEPTION_SIGNAL_OPT_IN' => 'logs/dup'], false];
    }

    /** @param array<string, string> $variables */
    #[Test]
    #[DataProvider('exceptionSignals')]
    public function theExceptionSignalsLineIsData(array $variables, bool $isSaid): void
    {
        $this->assertSame(
            $isSaid ? 'OTEL_SEMCONV_EXCEPTION_SIGNAL_OPT_IN=logs is ignored: no log record is exported (no logs endpoint, or OTEL_LOGS_EXPORTER=none), so the exception events stay on the spans.' : null,
            $this->container($variables)->getExceptionSignalWarning(),
        );
    }

    #[Test]
    public function aClientWithoutFactoriesIsRefusedWhenTheyAreAskedFor(): void
    {
        $container = $this->container(['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT], ['httpClient' => new Client(new Psr17Factory())]);
        $this->assertTrue($container->hasExport());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('withHttpClient() needs PSR-17 request and stream factories unless the client implements them.');

        $container->getFactories();
    }

    /** @return iterable<string, array{array<string, string>, bool, bool}> the variables, a client, then whether some signal is exported */
    public static function exports(): iterable
    {
        yield 'an endpoint and a client' => [['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT], true, true];
        yield 'an endpoint alone' => [['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT], false, false];
        yield 'a client alone' => [[], true, false];
        yield 'every signal off' => [['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT, 'OTEL_TRACES_EXPORTER' => 'none', 'OTEL_LOGS_EXPORTER' => 'none'], true, false];
    }

    /** @param array<string, string> $variables */
    #[Test]
    #[DataProvider('exports')]
    public function theExportersAndTheDrainNeedAnEndpointAndAClient(array $variables, bool $hasClient, bool $isExported): void
    {
        $container = $this->container($variables, $hasClient ? $this->exporting(['spool' => new ArraySpool(new TestClock(1))]) : []);

        $this->assertSame($isExported, $container->hasExport());
        $this->assertSame($isExported, $container->getSpanExporter() instanceof SpanExporter);
        $this->assertSame($isExported, $container->getLogRecordExporter() instanceof LogRecordExporter);
        $this->assertSame($isExported && $hasClient, $container->getShipper() instanceof SpoolShipper);
    }

    /**
     * Each object a boot may not have, in both states, and the same object at every call; the objects that are not shared
     * are built at each call.
     */
    #[Test]
    public function eachServiceABootMayNotHaveIsNullThenBuilt(): void
    {
        $off = $this->container(['OTEL_TRACES_SAMPLER' => 'always_off', 'OTEL_PROPAGATORS' => 'none'], ['errorHandler' => false]);
        foreach (['getPropagator', 'getMeter', 'getCustomMeter', 'getSpanExporter', 'getLogRecordExporter', 'getMetricExporter', 'getShipper', 'getServerTimingProcessor', 'getCustomCollector', 'getDropinCollector', 'getHttpCollector', 'getSqlCollector', 'getWpCliCollector', 'getChannelLogger', 'getErrorHandler', 'createServerTimingEmitter', 'createMetaEmitter', 'createCronScheduler', 'createFlushCommand', 'getConfigurator'] as $method) {
            $this->assertNull($off->{$method}(), $method);
            $this->assertNull($off->{$method}(), $method . ', asked again');
        }

        $spool = new ArraySpool(new TestClock(1_800_000_000 * 1_000_000_000));
        $on = $this->container(
            ['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT, 'OTEL_METRICS_EXPORTER' => 'otlp'],
            $this->exporting(['spool' => $spool, 'serverTiming' => true, 'sqlQueriesSampleRate' => 1.0, 'openTelemetry' => true, 'tracePropagationMeta' => true, 'logChannels' => self::channels()]),
            ['WP_CLI' => true],
        );
        $shared = [
            'getPropagator' => TraceContextPropagator::class,
            'getMeter' => Meter::class,
            'getCustomMeter' => CustomMeter::class,
            'getSpanExporter' => SpanExporter::class,
            'getLogRecordExporter' => LogRecordExporter::class,
            'getMetricExporter' => MetricExporter::class,
            'getShipper' => SpoolShipper::class,
            'getCustomCollector' => CustomCollector::class,
            'getDropinCollector' => DropinCollector::class,
            'getHttpCollector' => HttpCollector::class,
            'getSqlCollector' => SqlCollector::class,
            'getWpCliCollector' => WpCliCollector::class,
            'getChannelLogger' => ChannelLogger::class,
            'getErrorHandler' => ErrorHandler::class,
            'getConfigurator' => Configurator::class,
            'getTracer' => Tracer::class,
            'getSpansLimit' => SpansLimit::class,
            'getPsrLogger' => PsrLogger::class,
            'getErrorCollector' => ErrorCollector::class,
            'getPhaseCollector' => PhaseCollector::class,
            'getObservability' => Observability::class,
        ];
        foreach ($shared as $method => $class) {
            $object = $on->{$method}();
            $this->assertInstanceOf($class, $object, $method);
            $this->assertSame($object, $on->{$method}(), $method . ', shared');
        }
        // A WP-CLI run has no Server-Timing processor, whatever the option: no header leaves it.
        $this->assertNull($on->getServerTimingProcessor());
        $this->assertNull($on->createServerTimingEmitter());
        foreach (['createMetaEmitter' => MetaEmitter::class, 'createCronScheduler' => CronScheduler::class, 'createFlushCommand' => FlushCommand::class, 'createShutdownHandler' => ShutdownHandler::class] as $method => $class) {
            $object = $on->{$method}();
            $this->assertInstanceOf($class, $object, $method);
            $this->assertNotSame($object, $on->{$method}(), $method . ', not shared');
        }

        $web = $this->container(['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT], $this->exporting(['spool' => $spool, 'serverTiming' => true]));
        $this->assertInstanceOf(ServerTimingProcessor::class, $web->getServerTimingProcessor());
        $this->assertInstanceOf(ServerTimingEmitter::class, $web->createServerTimingEmitter());
        $this->assertInstanceOf(SpoolShipper::class, $web->getShipper(), 'a drain');
        $this->assertNull($web->createFlushCommand(), 'and no command outside WP-CLI');
    }

    /** The drain gives a spool that asks for one the logger of withLogger(): one of the named exceptions. */
    #[Test]
    public function theDrainGivesTheSpoolTheSitesLogger(): void
    {
        $spool = new class (new ArraySpool(new TestClock(1))) implements SpoolInterface, LoggerAwareInterface {
            use LoggerAwareTrait;

            public function __construct(private readonly ArraySpool $spool)
            {
            }

            public function push(Signal $signal, string $payload): void
            {
                $this->spool->push($signal, $payload);
            }

            public function acquire(): bool
            {
                return $this->spool->acquire();
            }

            public function release(): void
            {
                $this->spool->release();
            }

            public function getSegments(Signal $signal): array
            {
                return $this->spool->getSegments($signal);
            }

            public function delete(Segment $segment): void
            {
                $this->spool->delete($segment);
            }

            public function requeue(Segment $segment, iterable $entries): void
            {
                $this->spool->requeue($segment, $entries);
            }

            public function getLogger(): ?LoggerInterface
            {
                return $this->logger;
            }
        };
        $logger = new TestLogger();
        $container = $this->container(['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT], $this->exporting(['spool' => $spool, 'logger' => $logger]));
        $this->assertNull($spool->getLogger());

        $container->getShipper();

        $this->assertSame($logger, $spool->getLogger());
    }

    /**
     * Every method asked for, on a boot that has every object: nothing is registered (no hook, no WP-CLI hook, no
     * processor, no exporter on the meter, no handler, no accessor, nothing in OpenTelemetry's context), said, sent or
     * defined. The root span is started: the tracer's method is one of the named exceptions. The hooks are compared
     * by their callbacks, which a WP_Hook object hides from a comparison of the array. A shutdown function is not
     * checked: PHP lists none.
     */
    #[Test]
    public function askingRegistersNothing(): void
    {
        $callbacks = HookState::getCallbacks();
        $cliHooks = \class_exists('WP_CLI') ? (new \ReflectionProperty(\WP_CLI::class, 'hooks'))->getValue() : null;
        $errorHandlers = ErrorHandlerState::getErrorHandlers();
        $exceptionHandlers = ErrorHandlerState::getExceptionHandlers();
        // An accessor of its own: without one, get() builds a new inert object at each call.
        $observability = Observability::get();
        Observability::set($observability);
        $context = Context::getCurrent();
        $client = new Client(new Psr17Factory());
        $factory = new Psr17Factory();

        foreach ([null, ['WP_CLI' => true]] as $constants) {
            $container = $this->container(
                ['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT, 'OTEL_METRICS_EXPORTER' => 'otlp', 'OTEL_SEMCONV_EXCEPTION_SIGNAL_OPT_IN' => 'logs', 'OTEL_EXPORTER_OTLP_COMPRESSION' => 'gzip'],
                ['httpClient' => $client, 'requestFactory' => $factory, 'streamFactory' => $factory, 'spool' => new ArraySpool(new TestClock(1)), 'serverTiming' => true, 'sqlQueriesSampleRate' => 1.0, 'sqlQueriesMetrics' => true, 'openTelemetry' => true, 'serviceInstance' => true, 'tracePropagationMeta' => true, 'transactionNameMeta' => true, 'logChannels' => self::channels()],
                $constants,
            );
            foreach ((new \ReflectionClass(Container::class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->isConstructor() || $method->getNumberOfRequiredParameters() > 0) {
                    continue;
                }
                $method->invoke($container);
                $container->getChannelLogger(Channel::Http);
            }
            $tracer = $container->getTracer();

            $this->assertSame([], $tracer->getSpanProcessors(), 'no span processor');
            $this->assertSame([], $container->logger->getLogRecordProcessors(), 'no log record processor');
            $this->assertSame([], $container->getMeter()?->getMetricExporters(), 'no metric exporter');
            $this->assertTrue($tracer->getRootSpan()->isRecording(), 'the root span, started');
        }

        $this->assertSame($callbacks, HookState::getCallbacks(), 'no hook callback');
        $this->assertSame($cliHooks, \class_exists('WP_CLI') ? (new \ReflectionProperty(\WP_CLI::class, 'hooks'))->getValue() : null, 'no WP-CLI hook');
        $this->assertSame($errorHandlers, ErrorHandlerState::getErrorHandlers(), 'no error handler');
        $this->assertSame($exceptionHandlers, ErrorHandlerState::getExceptionHandlers(), 'no exception handler');
        $this->assertSame($observability, Observability::get(), 'the accessor left alone');
        $this->assertSame($context, Context::getCurrent(), 'nothing in OpenTelemetry\'s context');
        $this->assertSame([], $client->getRequests(), 'nothing sent');
        $this->assertSame([], $this->defines, 'nothing defined');
        $this->assertSame([], $this->logger->records, 'nothing said');
    }

    /**
     * The request's attributes a record carries are read from the root at the send: the name, the context, the method
     * and the path, never who asked (client.address, user_agent.original, a captured header).
     */
    #[Test]
    public function aLogRecordCarriesTheRequestButNotWhoAsked(): void
    {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.1';
        $_SERVER['REQUEST_URI'] = '/checkout/';
        $factory = new Psr17Factory();
        $client = new Client($factory);
        $container = $this->container(
            ['OTEL_EXPORTER_OTLP_LOGS_ENDPOINT' => 'http://collector:4318/v1/logs', 'OTEL_INSTRUMENTATION_HTTP_SERVER_CAPTURE_REQUEST_HEADERS' => 'x-forwarded-for'],
            ['httpClient' => $client, 'requestFactory' => $factory, 'streamFactory' => $factory, 'clientAddress' => true],
        );
        $tracer = $container->getTracer();
        $exporter = $container->getLogRecordExporter();
        $this->assertInstanceOf(LogRecordExporter::class, $exporter);

        $exporter->onEmit(new LogRecord(5, Severity::Warn, 'Warning', 'x', Attributes::create([]), $tracer->getTraceId()));
        $tracer->end();
        $exporter->forceFlush();

        $this->assertSame('203.0.113.7', $tracer->getRootSpan()->getAttributes()->get('client.address'));
        $this->assertCount(1, $client->getRequests());
        $body = \json_decode((string) $client->getRequests()[0]->getBody(), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertIsArray($body);
        $record = $body['resourceLogs'][0]['scopeLogs'][0]['logRecords'][0];
        $this->assertSame(['wp.transaction.name', 'wp.context', 'http.request.method', 'url.path'], \array_column($record['attributes'], 'key'));
    }

    /** Under WP-CLI the records leave while the command runs: the namers run before the root is read at each send. */
    #[Test]
    public function aWpCliRunNamesTheRootBeforeItsRecordsLeave(): void
    {
        $factory = new Psr17Factory();
        $client = new Client($factory);
        $container = $this->container(['OTEL_EXPORTER_OTLP_LOGS_ENDPOINT' => 'http://collector:4318/v1/logs'], ['httpClient' => $client, 'requestFactory' => $factory, 'streamFactory' => $factory], ['WP_CLI' => true]);
        $tracer = $container->getTracer();
        $exporter = $container->getLogRecordExporter();
        $this->assertInstanceOf(LogRecordExporter::class, $exporter);
        $container->getObservability()->setTransactionName('wp acme sync');
        // Renamed since: only the namers, run before the root is read, give the site's name back.
        $tracer->getRootSpan()->updateName('wp');

        $exporter->onEmit(new LogRecord(5, Severity::Warn, 'Warning', 'x', Attributes::create([]), $tracer->getTraceId()));
        $exporter->forceFlush();

        $body = \json_decode((string) $client->getRequests()[0]->getBody(), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertIsArray($body);
        $attributes = \array_column($body['resourceLogs'][0]['scopeLogs'][0]['logRecords'][0]['attributes'], 'value', 'key');
        $this->assertSame(['stringValue' => 'wp acme sync'], $attributes['wp.transaction.name']);
        $tracer->end();
    }
}
