<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit;

use ColinODell\PsrTestLogger\TestLogger;
use n5s\WpObservability\Bootstrap;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Export\Otlp\Deadline;
use n5s\WpObservability\Export\Otlp\Signal;
use n5s\WpObservability\Metrics\Meter;
use n5s\WpObservability\Metrics\SpanMetricsProcessor;
use n5s\WpObservability\Observability;
use n5s\WpObservability\Spool\CronScheduler;
use n5s\WpObservability\Spool\Segment;
use n5s\WpObservability\Spool\SpoolInterface;
use n5s\WpObservability\Tests\Support\ArraySpool;
use n5s\WpObservability\Tests\Support\ErrorHandlerState;
use n5s\WpObservability\Tests\Support\HookState;
use n5s\WpObservability\Tests\Support\Process;
use n5s\WpObservability\Tests\Support\RecordingLogRecordProcessor;
use n5s\WpObservability\Tests\Support\RecordingSpool;
use n5s\WpObservability\Tests\Support\WpCliState;
use n5s\WpObservability\Trace\Tracer;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Psr\Log\NullLogger;

/**
 * Bootstrap::withSpool() in process (design 9B §10, §11, §5.2): who writes to the spool and who sends, the half-configured
 * line, the identity of a host, the drain the triggers run. The final step is replayed as BootstrapTest replays it; what
 * the request's end does in a real process is ErrorExportShutdownTest's, the command WpCliRequestTest's.
 */
final class BootstrapSpoolTest extends TestCase
{
    private const string ENDPOINT = 'http://collector.test:4318';

    private const int NANOSECONDS = 1_000_000_000;

    private const array METRICS = ['OTEL_METRICS_EXPORTER' => 'otlp'];

    /** The id of the host web-1 alone (ResourceInfoTest). */
    private const string HOST_ID = '8b75369e-af10-5718-b46a-cb8683e12958';

    private const string SPOOL_WITHOUT_ENDPOINT = '[wp-observability] A spool was given (Bootstrap::withSpool()) but no OTLP endpoint is set (OTEL_EXPORTER_OTLP_ENDPOINT, or a signal\'s own); nothing will be exported.';

    private const string HOST_UNREADABLE = '[wp-observability] Bootstrap::withServiceInstance() is ignored: the host name cannot be read (gethostname() is disabled or failed), so no service.instance.id is added.';

    private const string HOST_UNREADABLE_BY_DEFAULT = '[wp-observability] No service.instance.id could be added to the resource: the host name cannot be read (gethostname() is disabled or failed), so the spooled metrics of several hosts share one series.';

    private const string SERVICE_INSTANCE_IGNORED = '[wp-observability] Bootstrap::withServiceInstance() is ignored: service.instance.id is set in OTEL_RESOURCE_ATTRIBUTES, which wins.';

    private mixed $filters;

    /** @var array<string, mixed> */
    private array $server;

    private mixed $timestart = null;

    private TestClock $clock;

    private ArraySpool $arraySpool;

    private RecordingSpool $spool;

    /** @var list<string> the identity seams called, in order */
    private array $calls = [];

    /** @var list<string> the variables a builder of bootstrap() asked its environment for, in order */
    private array $asked = [];

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../Support/stubs/wordpress.php';
        // The armings fired by hand remove themselves through remove_filter().
        require_once __DIR__ . '/../Support/stubs/plugin.php';
        // The drain's event schedules its next run before it drains.
        require_once __DIR__ . '/../Support/stubs/cron.php';
    }

    protected function setUp(): void
    {
        // As BootstrapTest: the boot writes $wp_filter, live under the Mantle bootstrap, whose WP_Hook objects it mutates.
        $filters = $GLOBALS['wp_filter'] ?? null;
        $this->filters = \is_array($filters)
            ? \array_map(static fn (mixed $hook): mixed => \is_object($hook) ? clone $hook : $hook, $filters)
            : $filters;
        $this->server = $_SERVER;
        unset($_SERVER['REQUEST_URI'], $_SERVER['QUERY_STRING']);
        // A request served over HTTP unless a test says otherwise.
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $this->timestart = $GLOBALS['timestart'] ?? null;
        unset($GLOBALS['timestart']);
        Observability::set(null);
        $this->clock = new TestClock(1_800_000_000 * self::NANOSECONDS);
        $this->arraySpool = new ArraySpool($this->clock);
        $this->spool = new RecordingSpool($this->arraySpool);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wp_filter']);
        if ($this->filters !== null) {
            $GLOBALS['wp_filter'] = $this->filters;
        }
        $_SERVER = $this->server;
        unset($GLOBALS['timestart']);
        if ($this->timestart !== null) {
            $GLOBALS['timestart'] = $this->timestart;
        }
        Observability::set(null);
        ErrorHandlerState::reset();
        // A boot under WP-CLI that has a drain adds the command's registration to WP_CLI::$hooks.
        WpCliState::reset();
        // Under the Mantle bootstrap a fired event schedules its next run in the cron option the other tests read.
        \wp_clear_scheduled_hook(CronScheduler::HOOK);
    }

    /**
     * A builder by Bootstrap's private constructor, as BootstrapTest builds one: the identity seams note their calls,
     * define() does nothing.
     *
     * @param array<string, string> $variables
     * @param ?\Closure(string): bool $functionExists
     * @param ?array<string, mixed> $constants the WordPress constants the boot sees, through the defined() and
     *                                         constant() seams; null for the process's own
     */
    private function bootstrap(array $variables, ?\Closure $functionExists = null, string|false $host = 'web-1', ?array $constants = null): Bootstrap
    {
        $defined = $constants === null ? null : static fn (string $name): bool => \array_key_exists($name, $constants);
        $constant = $constants === null ? null : static fn (string $name): mixed => $constants[$name] ?? null;
        $create = \Closure::bind(static fn (\Closure $env, ?\Closure $functionExists, \Closure $gethostname, \Closure $getmypid): Bootstrap => new Bootstrap(
            $env,
            static fn (): bool => false,
            static function (): void {
            },
            $functionExists,
            $gethostname,
            $getmypid,
            static fn (): bool => true,
            $defined,
            $constant,
        ), null, Bootstrap::class);
        $this->assertInstanceOf(\Closure::class, $create);

        return $create(
            function (string $name) use ($variables): ?string {
                $this->asked[] = $name;

                return $variables[$name] ?? null;
            },
            $functionExists,
            function () use ($host): string|false {
                $this->calls[] = 'gethostname';

                return $host;
            },
            function (): int {
                $this->calls[] = 'getmypid';

                return 4242;
            },
        );
    }

    /**
     * A client keeping every request and answering each signal's path with the status given for it, 200 otherwise; with
     * $once, only the first request of that signal.
     *
     * @param array<string, int> $statuses by signal
     * @return ClientInterface&object{requests: list<RequestInterface>}
     */
    private function answering(array $statuses = [], bool $once = false): ClientInterface
    {
        return new class ($statuses, $once) implements ClientInterface {
            /** @var list<RequestInterface> */
            public array $requests = [];

            /** @param array<string, int> $statuses */
            public function __construct(
                private array $statuses,
                private readonly bool $once,
            ) {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->requests[] = $request;
                $signal = \basename($request->getUri()->getPath());
                $status = $this->statuses[$signal] ?? 200;
                if ($this->once) {
                    unset($this->statuses[$signal]);
                }

                return new Response($status);
            }
        };
    }

    /**
     * A boot sending through the client, with the spool, a record logged. host.name is turned off before the options,
     * so that the reads of the host's name counted are the identity's.
     *
     * @param array<string, string> $variables over the generic endpoint
     */
    private function boot(ClientInterface $client, array $variables = [], ?\Closure $configure = null, LoggerInterface $logger = new NullLogger(), ?SpoolInterface $spool = null): Tracer
    {
        $factory = new Psr17Factory();
        $bootstrap = $this->bootstrap($variables + ['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT])
            ->withHostName(false)
            ->withHttpClient($client, $factory, $factory)
            ->withLogger($logger)
            ->withSpool($spool ?? $this->spool);
        $tracer = ($configure ?? static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap)($bootstrap)->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);
        Observability::get()->getLogger()->info('order paid');

        return $tracer;
    }

    /**
     * What the final step does with what the boot built once the request has ended, as BootstrapTest::flushAll()
     * replays it: the tracer ended, each processor flushed, the logs' first, then the boot's meter, read from its
     * processor, collected once and given to each of its exporters.
     */
    private function flushAll(Tracer $tracer): void
    {
        $tracer->end();
        foreach ([...Observability::get()->getLogRecordProcessors(), ...$tracer->getSpanProcessors()] as $processor) {
            $processor->forceFlush();
        }
        $processors = \array_values(\array_filter($tracer->getSpanProcessors(), static fn (object $processor): bool => $processor instanceof SpanMetricsProcessor));
        if ($processors === []) {
            return;
        }
        $read = \Closure::bind(static fn (SpanMetricsProcessor $processor): Meter => $processor->meter, null, SpanMetricsProcessor::class);
        $this->assertInstanceOf(\Closure::class, $read);
        $this->assertInstanceOf(SpanMetricsProcessor::class, $processors[0]);
        $meter = $read($processors[0]);
        $metrics = $meter->collect();
        foreach ($meter->getMetricExporters() as $exporter) {
            $exporter->export($metrics);
        }
    }

    /**
     * The entries the spool holds, decoded, by signal; the current window closed first.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function entries(): array
    {
        $this->clock->advance(60 * self::NANOSECONDS);
        $entries = [];
        foreach (Signal::cases() as $signal) {
            foreach ($this->arraySpool->getSegments($signal) as $segment) {
                $this->assertInstanceOf(Segment::class, $segment);
                foreach ($segment->entries as $entry) {
                    $decoded = \json_decode($entry, true, flags: \JSON_THROW_ON_ERROR);
                    $this->assertIsArray($decoded);
                    /** @var array<string, mixed> $decoded */
                    $entries[$signal->value][] = $decoded;
                }
            }
        }

        return $entries;
    }

    /** @return array<string, mixed> the service.instance.id of each signal's first entry, null where its resource has none */
    private function entryIds(string $key = 'service.instance.id'): array
    {
        $ids = [];
        foreach ($this->entries() as $signal => $entries) {
            $group = $entries[0][['traces' => 'resourceSpans', 'logs' => 'resourceLogs', 'metrics' => 'resourceMetrics'][$signal]];
            $this->assertIsArray($group);
            $this->assertIsArray($group[0]);
            $resource = $group[0]['resource'];
            $this->assertIsArray($resource);
            $this->assertIsArray($resource['attributes']);
            $attributes = \array_column($resource['attributes'], 'value', 'key');
            $value = $attributes[$key] ?? null;
            $ids[$signal] = \is_array($value) ? ($value['stringValue'] ?? null) : null;
        }
        \ksort($ids);

        return $ids;
    }

    /** @return list<array{mixed, mixed}> each record's level and message */
    private function messages(TestLogger $logger): array
    {
        return \array_map(static fn (array $record): array => [$record['level'], $record['message']], $logger->records);
    }

    /**
     * The callbacks registered on a hook at a priority, wp-hook-kit's arrays or a WP_Hook under the Mantle bootstrap.
     *
     * @return list<callable>
     */
    private function callbacks(string $hook, int $priority = 10): array
    {
        $filters = $GLOBALS['wp_filter'] ?? [];
        $registered = \is_array($filters) ? ($filters[$hook] ?? []) : [];
        $byPriority = \is_object($registered) && \property_exists($registered, 'callbacks') ? $registered->callbacks : $registered;
        $callbacks = \is_array($byPriority) && \is_array($byPriority[$priority] ?? null) ? $byPriority[$priority] : [];

        /** @var list<callable> */
        return \array_values(\array_column($callbacks, 'function'));
    }

    /** @return iterable<string, array{array<string, string>, list<string>}> the variables, the spool's calls */
    public static function requests(): iterable
    {
        yield 'a sampled request' => [self::METRICS, ['push:logs', 'push:traces', 'push:metrics']];
        yield 'an unsampled request' => [[...self::METRICS, 'OTEL_TRACES_SAMPLER' => 'always_off'], ['push:logs', 'push:metrics']];
        yield 'without metrics' => [[], ['push:logs', 'push:traces']];
    }

    /**
     * A request served over HTTP writes each signal it has to the spool, in the final step's order, and sends nothing:
     * the whole serialized request, its resource and its record inside.
     *
     * @param array<string, string> $variables
     * @param list<string> $calls
     */
    #[Test]
    #[DataProvider('requests')]
    public function aRequestServedOverHttpWritesEachSignalToTheSpoolAndSendsNothing(array $variables, array $calls): void
    {
        $client = $this->answering();
        $logger = new TestLogger();

        $this->flushAll($this->boot($client, $variables, logger: $logger));

        $this->assertSame([], $client->requests, 'no network call in the final step');
        $this->assertSame($calls, $this->spool->calls);
        $entries = $this->entries();
        $record = $entries['logs'][0]['resourceLogs'][0]['scopeLogs'][0]['logRecords'][0] ?? null;
        $this->assertIsArray($record);
        $this->assertSame(['stringValue' => 'order paid'], $record['body']);
        $this->assertSame([], $logger->records);
    }

    /** A script run from a shell, no method on its root: it sends directly, as a WP-CLI run does, and writes nothing. */
    #[Test]
    public function aBootThatServesNoHttpRequestSendsDirectly(): void
    {
        unset($_SERVER['REQUEST_METHOD']);
        $client = $this->answering();
        $logger = new TestLogger();

        $this->flushAll($this->boot($client, self::METRICS, logger: $logger));

        $this->assertSame(['logs', 'traces'], \array_map(static fn (RequestInterface $request): string => \basename($request->getUri()->getPath()), $client->requests));
        $this->assertSame([], $this->spool->calls);
        $this->assertSame([], $logger->records);
    }

    /**
     * A spool given while neither an endpoint nor a client is: said once, in the words of the other half-configured
     * lines; nothing is written, no trigger registered. When each line is said is ExporterOptionsTest's.
     */
    #[Test]
    public function aSpoolThatCannotExportIsSaidOnce(): void
    {
        $logger = new TestLogger();
        $flushes = \count($this->callbacks(CronScheduler::HOOK));

        $tracer = $this->bootstrap([])->withLogger($logger)->withSpool($this->spool)->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);
        $this->flushAll($tracer);

        $this->assertSame([[LogLevel::WARNING, self::SPOOL_WITHOUT_ENDPOINT]], $this->messages($logger));
        $this->assertSame([], $this->spool->calls);
        $this->assertCount($flushes, $this->callbacks(CronScheduler::HOOK), 'no drain to run');
    }

    /** @return iterable<string, array{bool, ?string}> whether a spool is given, the request's method */
    public static function triggers(): iterable
    {
        yield 'no spool' => [false, 'GET'];
        yield 'a spool, a request served over HTTP' => [true, 'GET'];
        yield 'a spool, a script run from a shell' => [true, null];
    }

    /**
     * The WP-Cron trigger's two callbacks, registered by every boot that has a drain, whatever its context, and by no
     * other: a boot without a spool registers nothing more than it ever did.
     */
    #[Test]
    #[DataProvider('triggers')]
    public function theCronTriggerIsRegisteredWithASpoolOnly(bool $hasSpool, ?string $method): void
    {
        unset($_SERVER['REQUEST_METHOD']);
        if ($method !== null) {
            $_SERVER['REQUEST_METHOD'] = $method;
        }
        $hooks = ['init', CronScheduler::HOOK];
        $before = \array_map(fn (string $hook): int => \count($this->callbacks($hook)), $hooks);
        $factory = new Psr17Factory();
        $bootstrap = $this->bootstrap(['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT])->withHttpClient($this->answering(), $factory, $factory);
        if ($hasSpool) {
            $bootstrap->withSpool($this->spool);
        }

        $tracer = $bootstrap->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);
        $tracer->end();

        $after = \array_map(fn (string $hook): int => \count($this->callbacks($hook)), $hooks);
        $added = $hasSpool ? 1 : 0;
        $this->assertSame([$before[0] + $added, $before[1] + $added], $after);
        $this->assertSame([], $this->spool->calls, 'nothing read or written at the boot');
    }

    /**
     * The drain the WP-Cron event runs sends through the endpoints: their paths and headers, the batch sizes, and the
     * retries, since no visitor waits for it. The logs answered 503 once, under the default timeout: a second attempt
     * after the first wait (50 to 100 ms, slept for real) delivers them, and nothing is said.
     */
    #[Test]
    public function theDrainSendsThroughTheEndpointsWithTheirRetriesAndBatchSizes(): void
    {
        $client = $this->answering(['logs' => 503], once: true);
        $logger = new TestLogger();
        $variables = ['OTEL_EXPORTER_OTLP_HEADERS' => 'X-Key=k', 'OTEL_BSP_MAX_EXPORT_BATCH_SIZE' => '1'];
        // Two requests, each writing one record and one span.
        $this->flushAll($this->boot($client, $variables, logger: $logger));
        Observability::set(null);
        $this->flushAll($this->boot($client, $variables, logger: $logger));
        $this->assertSame([], $client->requests);
        $this->assertSame([], $logger->records);
        $this->clock->advance(60 * self::NANOSECONDS);

        $flushes = $this->callbacks(CronScheduler::HOOK);
        \end($flushes)();

        $this->assertSame(
            [['logs', 'k'], ['logs', 'k'], ['traces', 'k'], ['traces', 'k']],
            \array_map(static fn (RequestInterface $request): array => [\basename($request->getUri()->getPath()), $request->getHeaderLine('X-Key')], $client->requests),
            'the logs retried once, then one span per request',
        );
        $this->assertSame('http://collector.test:4318/v1/traces', (string) $client->requests[2]->getUri());
        $this->assertSame([], $this->messages($logger));
        $this->assertSame([], $this->arraySpool->getSegments(Signal::Logs), 'delivered at the second attempt');
        $this->assertSame([], $this->arraySpool->getSegments(Signal::Traces), 'settled');
    }

    /**
     * The drain's transports share a Deadline of their own, never the boot's, which the final step starts: in a boot
     * that sends directly and has a drain (a script run from a shell), the request's three transports share one, the
     * drain's three another, not started. Read through closures bound to the objects, which expose neither.
     */
    #[Test]
    public function theDrainsTransportsHaveADeadlineOfTheirOwn(): void
    {
        unset($_SERVER['REQUEST_METHOD']);
        $tracer = $this->boot($this->answering(), self::METRICS);
        $transport = static fn (object $exporter): object => (fn (): object => $this->transport)->call($exporter);
        $deadline = static fn (object $transport): object => (fn (): object => $this->deadline)->call($transport);
        $processors = \array_values(\array_filter($tracer->getSpanProcessors(), static fn (object $processor): bool => $processor instanceof SpanMetricsProcessor));
        $this->assertCount(1, $processors);
        $meter = (fn (): Meter => $this->meter)->call($processors[0]);
        $request = \array_map(static fn (object $exporter): object => $deadline($transport($exporter)), [...Observability::get()->getLogRecordProcessors(), $tracer->getSpanProcessors()[0], ...$meter->getMetricExporters()]);
        $callbacks = $this->callbacks(CronScheduler::HOOK);
        $event = (new \ReflectionFunction(\Closure::fromCallable(\end($callbacks))))->getClosureUsedVariables()['callback'];
        $this->assertInstanceOf(\Closure::class, $event);
        $scheduler = (new \ReflectionFunction($event))->getClosureThis();
        $this->assertInstanceOf(CronScheduler::class, $scheduler);
        $shipper = (fn (): object => $this->shipper)->call($scheduler);
        $drain = \array_map($deadline, (fn (): array => [$this->tracesTransport, $this->logsTransport, $this->metricsTransport])->call($shipper));

        $this->assertCount(3, $request);
        $this->assertSame([$request[0], $request[0]], [$request[1], $request[2]], 'the request\'s transports share the boot\'s');
        $this->assertSame([$drain[0], $drain[0]], [$drain[1], $drain[2]], 'the drain\'s share theirs');
        $this->assertNotSame($request[0], $drain[0]);
        $this->assertInstanceOf(Deadline::class, $drain[0]);
        $this->assertFalse($drain[0]->hasStarted());
        $tracer->end();
    }

    /**
     * Each request of the drain has the whole timeout of its signal: three requests of 60 ms under a timeout of 100 ms
     * are all delivered, where one budget for the run would refuse the third. The real clock: the boot's own.
     */
    #[Test]
    public function eachRequestOfTheDrainHasItsOwnTimeout(): void
    {
        $client = $this->answering();
        $logger = new TestLogger();
        $variables = ['OTEL_BSP_MAX_EXPORT_BATCH_SIZE' => '1', 'OTEL_EXPORTER_OTLP_TRACES_TIMEOUT' => '100', 'OTEL_LOGS_EXPORTER' => 'none'];
        for ($request = 0; $request < 3; ++$request) {
            Observability::set(null);
            $this->flushAll($this->boot($client, $variables, logger: $logger));
        }
        $this->clock->advance(60 * self::NANOSECONDS);
        $slow = new class implements ClientInterface {
            /** @var list<RequestInterface> */
            public array $requests = [];

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->requests[] = $request;
                \usleep(60_000);

                return new Response(200);
            }
        };
        Observability::set(null);
        $this->boot($slow, $variables, logger: $logger);

        $flushes = $this->callbacks(CronScheduler::HOOK);
        \end($flushes)();

        $this->assertCount(3, $slow->requests);
        $this->assertSame([], $this->messages($logger));
        $this->assertSame([], $this->arraySpool->getSegments(Signal::Traces), 'settled');
    }

    /** @return array<string, \Closure(Bootstrap): Bootstrap> the option's states */
    private static function serviceInstanceOptions(): array
    {
        return [
            'not called' => static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap,
            'turned on' => static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap->withServiceInstance(),
            'turned off' => static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap->withServiceInstance(false),
            'turned off, then on' => static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap->withServiceInstance(false)->withServiceInstance(),
        ];
    }

    /** Whether the identity is on, by option, without metrics and with them: BootstrapTest's table. */
    private const array SERVICE_INSTANCE_ON = [
        'not called' => [false, true],
        'turned on' => [true, true],
        'turned off' => [false, false],
        'turned off, then on' => [true, true],
    ];

    /** @return iterable<string, array{\Closure(Bootstrap): Bootstrap, bool, bool}> */
    public static function serviceInstances(): iterable
    {
        foreach (self::serviceInstanceOptions() as $option => $configure) {
            foreach ([false, true] as $metrics) {
                yield $option . ', metrics ' . ($metrics ? 'on' : 'off') => [$configure, $metrics, self::SERVICE_INSTANCE_ON[$option][(int) $metrics]];
            }
        }
    }

    /**
     * With a spool the identity names the host alone, under the same switches: on by default with metrics, forced, off;
     * the process id is never read. Every signal's entry carries it.
     *
     * @param \Closure(Bootstrap): Bootstrap $configure
     */
    #[Test]
    #[DataProvider('serviceInstances')]
    public function theIdentityOfABootThatSpoolsNamesTheHost(\Closure $configure, bool $metrics, bool $isOn): void
    {
        $logger = new TestLogger();

        $this->flushAll($this->boot($this->answering(), $metrics ? self::METRICS : [], $configure, $logger));

        $id = $isOn ? self::HOST_ID : null;
        $this->assertSame($metrics ? ['logs' => $id, 'metrics' => $id, 'traces' => $id] : ['logs' => $id, 'traces' => $id], $this->entryIds());
        $this->assertSame($isOn ? ['gethostname'] : [], $this->calls);
        $this->assertSame([], $logger->records);
    }

    /** Every signal's entry carries the name of the host that wrote it, read once with the identity of that host. */
    #[Test]
    public function theEntriesOfABootThatSpoolsCarryTheHostsName(): void
    {
        $logger = new TestLogger();

        $this->flushAll($this->boot($this->answering(), self::METRICS, static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap->withHostName(), $logger));

        $this->assertSame(['logs' => 'web-1', 'metrics' => 'web-1', 'traces' => 'web-1'], $this->entryIds('host.name'));
        $this->assertSame(['logs' => self::HOST_ID, 'metrics' => self::HOST_ID, 'traces' => self::HOST_ID], $this->entryIds());
        $this->assertSame(['gethostname'], $this->calls);
        $this->assertSame([], $logger->records);
    }

    /**
     * A script run from a shell with a spool sends directly: the identity the option asks for is the process's, as
     * without a spool.
     */
    #[Test]
    public function aBootThatSendsDirectlyKeepsTheIdentityOfItsProcess(): void
    {
        unset($_SERVER['REQUEST_METHOD']);
        $client = $this->answering();

        $this->flushAll($this->boot($client, [], static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap->withServiceInstance()));

        $this->assertSame(['gethostname', 'getmypid'], $this->calls);
        $body = \json_decode((string) $client->requests[0]->getBody(), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertIsArray($body);
        $this->assertStringContainsString('"f58664dc-5b6c-543a-b6fb-c87065680d05"', \json_encode($body, \JSON_THROW_ON_ERROR), 'web-1 and 4242');
    }

    /** @return iterable<string, array{\Closure(Bootstrap): Bootstrap, bool}> */
    public static function siteServiceInstances(): iterable
    {
        yield 'not called, metrics on' => [static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap, false];
        yield 'turned on' => [static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap->withServiceInstance(), true];
    }

    /**
     * The site's own service.instance.id wins over the host's, nothing is read, and only a site that asked is told.
     *
     * @param \Closure(Bootstrap): Bootstrap $configure
     */
    #[Test]
    #[DataProvider('siteServiceInstances')]
    public function theSitesOwnIdWinsOverTheHosts(\Closure $configure, bool $isAsked): void
    {
        $logger = new TestLogger();

        $this->flushAll($this->boot($this->answering(), [...self::METRICS, 'OTEL_RESOURCE_ATTRIBUTES' => 'service.instance.id=site-1'], $configure, $logger));

        $this->assertSame(['logs' => 'site-1', 'metrics' => 'site-1', 'traces' => 'site-1'], $this->entryIds());
        $this->assertSame([], $this->calls);
        $this->assertSame($isAsked ? [[LogLevel::WARNING, self::SERVICE_INSTANCE_IGNORED]] : [], $this->messages($logger));
    }

    /** @return iterable<string, array{\Closure(Bootstrap): Bootstrap, list<string>, string|false, ?string, list<string>, ?string}> */
    public static function hostReads(): iterable
    {
        $options = [
            'not called' => [static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap, self::HOST_UNREADABLE_BY_DEFAULT],
            'turned on' => [static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap->withServiceInstance(), self::HOST_UNREADABLE],
        ];
        foreach ($options as $option => [$configure, $line]) {
            yield $option . ', gethostname() missing' => [$configure, ['gethostname'], 'web-1', null, [], $line];
            yield $option . ', gethostname() failing' => [$configure, [], false, null, ['gethostname'], $line];
            yield $option . ', an empty host name' => [$configure, [], '', null, ['gethostname'], $line];
            // The process id is not the host's: a host that disables getmypid() still has its id.
            yield $option . ', getmypid() missing' => [$configure, ['getmypid'], 'web-1', self::HOST_ID, ['gethostname'], null];
        }
    }

    /**
     * A host name that cannot be read adds no id and is said in words of its own, which name the host name alone.
     *
     * @param \Closure(Bootstrap): Bootstrap $configure
     * @param list<string> $missing
     * @param list<string> $calls
     */
    #[Test]
    #[DataProvider('hostReads')]
    public function anUnreadableHostNameAddsNoId(\Closure $configure, array $missing, string|false $host, ?string $id, array $calls, ?string $line): void
    {
        $logger = new TestLogger();
        $factory = new Psr17Factory();
        $functionExists = static fn (string $name): bool => !\in_array($name, $missing, true) && \function_exists($name);
        $bootstrap = $this->bootstrap(['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT, ...self::METRICS], $functionExists, $host)
            ->withHttpClient($this->answering(), $factory, $factory)
            ->withLogger($logger)
            ->withSpool($this->spool);
        $tracer = $configure($bootstrap)->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);
        Observability::get()->getLogger()->info('order paid');

        $this->flushAll($tracer);

        $this->assertSame(['logs' => $id, 'metrics' => $id, 'traces' => $id], $this->entryIds());
        $this->assertSame($calls, $this->calls);
        $this->assertSame($line === null ? [] : [[LogLevel::WARNING, $line]], $this->messages($logger));
    }

    /** @return iterable<string, array{bool, ?string}> whether withLogger() is called, the method */
    public static function spoolLoggers(): iterable
    {
        yield 'withLogger(), a request served over HTTP' => [true, 'GET'];
        yield 'withLogger(), a script run from a shell' => [true, null];
        yield 'no withLogger()' => [false, 'GET'];
    }

    /**
     * A spool implementing LoggerAwareInterface gets the logger of withLogger(), at the boot, in every context its drain
     * may run in; without withLogger() it keeps its own.
     */
    #[Test]
    #[DataProvider('spoolLoggers')]
    public function aSpoolThatAsksForALoggerGetsTheSites(bool $hasLogger, ?string $method): void
    {
        unset($_SERVER['REQUEST_METHOD']);
        if ($method !== null) {
            $_SERVER['REQUEST_METHOD'] = $method;
        }
        $spool = new class ($this->spool) implements SpoolInterface, LoggerAwareInterface {
            /** @var list<LoggerInterface> */
            public array $loggers = [];

            public function __construct(private readonly SpoolInterface $spool)
            {
            }

            public function setLogger(LoggerInterface $logger): void
            {
                $this->loggers[] = $logger;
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

            public function getSegments(Signal $signal): iterable
            {
                return $this->spool->getSegments($signal);
            }

            public function delete(Segment $segment): void
            {
                $this->spool->delete($segment);
            }

            public function requeue(Segment $segment, iterable $payloads): void
            {
                $this->spool->requeue($segment, $payloads);
            }
        };
        $logger = new TestLogger();
        $factory = new Psr17Factory();
        $bootstrap = $this->bootstrap(['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT])->withHttpClient($this->answering(), $factory, $factory)->withSpool($spool);
        if ($hasLogger) {
            $bootstrap->withLogger($logger);
        }

        $tracer = $bootstrap->boot();
        $this->assertInstanceOf(Tracer::class, $tracer);
        $tracer->end();

        $this->assertSame($hasLogger ? [$logger] : [], $spool->loggers);
        $this->assertSame([], $this->spool->calls, 'given before anything is written');
    }

    /**
     * A drain that cannot be built (here a spool that refuses its logger) fails the boot with the exporters, before the
     * collectors attach: no hook callback, no handler, the inert accessor, and the failure logged.
     */
    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function aDrainThatCannotBeBuiltFailsTheBootBeforeAnythingIsRegistered(bool $recording): void
    {
        $spool = new readonly class ($this->spool) implements SpoolInterface, LoggerAwareInterface {
            public function __construct(private SpoolInterface $spool)
            {
            }

            public function setLogger(LoggerInterface $logger): void
            {
                throw new \RuntimeException('the spool refuses its logger');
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

            public function getSegments(Signal $signal): iterable
            {
                return $this->spool->getSegments($signal);
            }

            public function delete(Segment $segment): void
            {
                $this->spool->delete($segment);
            }

            public function requeue(Segment $segment, iterable $payloads): void
            {
                $this->spool->requeue($segment, $payloads);
            }
        };
        $logger = new TestLogger();
        $factory = new Psr17Factory();
        $bootstrap = $this->bootstrap(['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT])->withHttpClient($this->answering(), $factory, $factory)->withSpool($spool)->withLogger($logger)->withRecording($recording);
        $callbacks = HookState::getCallbacks();
        $errorHandlers = ErrorHandlerState::getErrorHandlers();
        $exceptionHandlers = ErrorHandlerState::getExceptionHandlers();

        $this->assertNull($bootstrap->boot());

        $this->assertTrue($logger->hasErrorThatContains('the spool refuses its logger'));
        $this->assertSame($callbacks, HookState::getCallbacks(), 'no hook callback');
        $this->assertSame($errorHandlers, ErrorHandlerState::getErrorHandlers(), 'no error handler');
        $this->assertSame($exceptionHandlers, ErrorHandlerState::getExceptionHandlers(), 'no exception handler');
        $this->assertNull(Observability::get()->getTracer(), 'the inert accessor');
        $this->assertFalse(Observability::get()->isBooted(), 'a later builder is not refused');
    }

    /** @return list<mixed> the callbacks WP-CLI holds for after_wp_config_load, where the command registers */
    private function cliCallbacks(): array
    {
        $hooks = \class_exists('WP_CLI', false) ? (new \ReflectionProperty(\WP_CLI::class, 'hooks'))->getValue() : [];
        $callbacks = \is_array($hooks) ? ($hooks['after_wp_config_load'] ?? []) : [];

        return \is_array($callbacks) ? \array_values($callbacks) : [];
    }

    /** @return iterable<string, array{?array<string, mixed>, int}> the constants, the WP-CLI hook callbacks added */
    public static function unrecordedContexts(): iterable
    {
        yield 'a request served over HTTP' => [null, 0];
        yield 'a WP-CLI run' => [['WP_CLI' => true], 1];
    }

    /**
     * withRecording(false) with a drain: the WP-Cron trigger's two callbacks and, in a WP-CLI run, the command's
     * registration, and nothing else. No tracer, no handler, no other hook callback, nothing written to the environment
     * or the spool, no line about the identity or about a host name that cannot be read, which is not read; the
     * accessor inert, and booted. The event then sends what a boot that records wrote.
     *
     * @param ?array<string, mixed> $constants
     */
    #[Test]
    #[DataProvider('unrecordedContexts')]
    public function aBootThatRecordsNothingRegistersTheDrainAlone(?array $constants, int $commands): void
    {
        $client = $this->answering();
        $this->flushAll($this->boot($client));
        Observability::set(null);
        $logger = new TestLogger();
        $factory = new Psr17Factory();
        $callbacks = HookState::getCallbacks();
        $cliCallbacks = \count($this->cliCallbacks());
        $errorHandlers = ErrorHandlerState::getErrorHandlers();
        $exceptionHandlers = ErrorHandlerState::getExceptionHandlers();
        $traceparent = \getenv('TRACEPARENT');
        $calls = $this->spool->calls;
        // An identity the site's variable overrides, and a host name asked for that cannot be read: a boot that records
        // says both, this one has no resource to write.
        $variables = ['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT, 'OTEL_RESOURCE_ATTRIBUTES' => 'service.instance.id=mine', 'TRACEPARENT' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01'];

        $tracer = $this->bootstrap($variables, host: false, constants: $constants)
            ->withHttpClient($client, $factory, $factory)
            ->withLogger($logger)
            ->withSpool($this->spool)
            ->withServiceInstance()
            ->withHostName()
            ->withRecording(false)
            ->boot();

        $this->assertNull($tracer);
        $added = [];
        foreach (HookState::getCallbacks() as $hook => $byPriority) {
            foreach ($byPriority as $priority => $entries) {
                $count = \count($entries) - \count($callbacks[$hook][$priority] ?? []);
                if ($count !== 0) {
                    $added[$hook][$priority] = $count;
                }
            }
        }
        $this->assertEquals(['init' => [10 => 1], CronScheduler::HOOK => [10 => 1]], $added, 'the WP-Cron trigger alone');
        $this->assertCount($cliCallbacks + $commands, $this->cliCallbacks(), 'the command, in a WP-CLI run only');
        $this->assertSame($errorHandlers, ErrorHandlerState::getErrorHandlers(), 'no error handler');
        $this->assertSame($exceptionHandlers, ErrorHandlerState::getExceptionHandlers(), 'no exception handler');
        $this->assertSame($traceparent, \getenv('TRACEPARENT'), 'the environment left alone');
        $this->assertSame([], $logger->records);
        $this->assertSame([], $this->calls, 'neither the host name nor the process id is read');
        $this->assertSame($calls, $this->spool->calls, 'nothing read or written at the boot');
        $this->assertNull(Observability::get()->getTracer(), 'the inert accessor');
        $this->assertTrue(Observability::get()->isBooted());
        // The accessor of the drain's boot: a wired one would hand the record to the processor at once.
        $records = new RecordingLogRecordProcessor();
        Observability::get()->addLogRecordProcessor($records);
        Observability::get()->getLogger()->info('never recorded');
        $this->assertSame([], $records->records, 'nothing is recorded');
        $this->assertSame([], Observability::get()->getLogRecordProcessors());
        $this->assertSame([], $client->requests);

        $this->clock->advance(60 * self::NANOSECONDS);
        $flushes = $this->callbacks(CronScheduler::HOOK);
        \end($flushes)();

        $this->assertSame(['logs', 'traces'], \array_map(static fn (RequestInterface $request): string => \basename($request->getUri()->getPath()), $client->requests));
        $this->assertSame([], $this->arraySpool->getSegments(Signal::Logs));
        $this->assertSame([], $this->arraySpool->getSegments(Signal::Traces));
        $this->assertSame([], $logger->records);
    }

    /**
     * The tracer is what reads the incoming trace context: in a WP-CLI run, TRACEPARENT and TRACESTATE from the
     * environment, which a boot that records asks for and then writes for its child processes. A boot that records
     * nothing builds no tracer: it asks for neither, and the environment keeps what it held. It still reads the
     * configuration.
     */
    #[Test]
    public function aWpCliBootThatRecordsNothingBuildsNoTracer(): void
    {
        $names = ['TRACEPARENT', 'TRACESTATE'];
        $environment = \array_map(\getenv(...), \array_combine($names, $names));
        $factory = new Psr17Factory();
        $create = fn (): Bootstrap => $this->bootstrap(['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT], constants: ['WP_CLI' => true])
            ->withHttpClient($this->answering(), $factory, $factory)
            ->withSpool($this->spool);

        try {
            $tracer = $create()->boot();
            $this->assertInstanceOf(Tracer::class, $tracer);
            $this->assertSame($names, \array_values(\array_intersect($this->asked, $names)), 'the control: a boot that records reads both');
            $written = \getenv('TRACEPARENT');
            $this->assertIsString($written, 'and writes its own context');
            $tracer->end();
            Observability::set(null);
            $this->asked = [];

            $this->assertNull($create()->withRecording(false)->boot());

            $this->assertContains('OTEL_EXPORTER_OTLP_ENDPOINT', $this->asked, 'the configuration is read');
            $this->assertSame([], \array_values(\array_intersect($this->asked, $names)), 'no tracer asked for the trace context');
            $this->assertSame($written, \getenv('TRACEPARENT'), 'the environment left as it was');
            $this->assertTrue(Observability::get()->isBooted());
        } finally {
            foreach ($environment as $name => $value) {
                \putenv(\is_string($value) ? $name . '=' . $value : $name); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv -- restores what the boot under WP-CLI wrote.
            }
        }
    }

    /**
     * Without a spool, a boot that records nothing does what a boot() left out does: no configuration read, no option
     * checked, nothing said, nothing registered, and nothing thrown under withRethrow(), for a site whose variables,
     * options and export would each make a boot that records speak or fail.
     */
    #[Test]
    public function withoutASpoolABootThatRecordsNothingReadsChecksAndSaysNothing(): void
    {
        $logger = new TestLogger();
        $callbacks = HookState::getCallbacks();
        // An unknown sampler (a warning), an endpoint without a client (a warning), two bad options (a failure).
        $create = fn (): Bootstrap => $this->bootstrap(['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT, 'OTEL_TRACES_SAMPLER' => 'sometimes'])
            ->withLogger($logger)
            ->withLogLevel('verbose')
            ->withSpansLimit(-1)
            ->withRethrow();

        $this->assertNull($create()->withRecording(false)->boot());

        $this->assertSame([], $logger->records);
        $this->assertSame([], $this->asked, 'no variable read');
        $this->assertSame($callbacks, HookState::getCallbacks());
        $this->assertFalse(Observability::get()->isBooted());

        // The control: the same site, recording, fails its boot on the first bad option, after the variable's warning.
        $thrown = null;
        try {
            $create()->boot();
        } catch (\InvalidArgumentException $exception) {
            $thrown = $exception;
        }
        $this->assertStringStartsWith('withLogLevel() takes ', (string) $thrown?->getMessage());
        $this->assertTrue($logger->hasWarningThatContains('OTEL_TRACES_SAMPLER'));
    }

    /** @return iterable<string, array{\Closure(Bootstrap): Bootstrap, string}> a bad option, what the boot says of it */
    public static function badOptions(): iterable
    {
        yield 'a negative spans limit' => [static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap->withSpansLimit(-1), 'withSpansLimit() takes a spans limit of 0 or more, -1 given.'];
        yield 'a negative errors limit' => [static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap->withErrorsLimit(-1), 'withErrorsLimit() takes 0 or more errors, -1 given.'];
        yield 'an unknown log level' => [static fn (Bootstrap $bootstrap): Bootstrap => $bootstrap->withLogLevel('verbose'), 'withLogLevel() takes one of the eight PSR-3 levels, "verbose" given.'];
    }

    /**
     * With a spool, a boot that records nothing checks the options as a boot that records does, the two limits
     * included, which it has no collector to refuse: the same site fails both boots, the web request's and the
     * command's, and registers no trigger.
     *
     * @param \Closure(Bootstrap): Bootstrap $configure
     */
    #[Test]
    #[DataProvider('badOptions')]
    public function aBadOptionFailsABootThatRecordsNothingAsAnyOther(\Closure $configure, string $message): void
    {
        $factory = new Psr17Factory();
        $callbacks = HookState::getCallbacks();

        foreach ([true, false] as $recording) {
            $logger = new TestLogger();
            $bootstrap = $this->bootstrap(['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT])->withHttpClient($this->answering(), $factory, $factory)->withLogger($logger)->withSpool($this->spool)->withRecording($recording);

            $this->assertNull($configure($bootstrap)->boot());

            $this->assertCount(1, $logger->records);
            $this->assertTrue($logger->hasErrorThatContains($message));
            $this->assertSame($callbacks, HookState::getCallbacks(), 'no trigger registered');
            $this->assertFalse(Observability::get()->isBooted());
        }
    }

    /**
     * The guard in the other order: once a boot that records ran, a builder that records nothing is refused as any
     * other, before it registers a second set of triggers.
     */
    #[Test]
    public function aBuilderThatRecordsNothingIsRefusedAfterABootThatRecords(): void
    {
        $tracer = $this->boot($this->answering());
        $observability = Observability::get();
        $callbacks = HookState::getCallbacks();
        $logger = new TestLogger();
        $factory = new Psr17Factory();

        $this->assertNull($this->bootstrap(['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT])->withHttpClient($this->answering(), $factory, $factory)->withLogger($logger)->withSpool($this->spool)->withRecording(false)->boot());

        $this->assertCount(1, $logger->records);
        $this->assertTrue($logger->hasErrorThatContains('Bootstrap::boot() has already run on another builder'));
        $this->assertSame($callbacks, HookState::getCallbacks(), 'no second set of triggers');
        $this->assertSame($observability, Observability::get(), 'the wired object is kept');
        $tracer->end();
    }

    /**
     * A boot that records nothing and has no drain registers nothing and says nothing, as a boot left out, and does not
     * block a later builder. One that registered the drain's triggers does: a second builder is refused, whether it
     * records or not.
     */
    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function aBootThatRecordsNothingBlocksALaterBuilderOnlyWithADrain(bool $recording): void
    {
        $factory = new Psr17Factory();
        $logger = new TestLogger();
        $variables = ['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT];
        $callbacks = HookState::getCallbacks();

        $this->assertNull($this->bootstrap($variables)->withHttpClient($this->answering(), $factory, $factory)->withLogger($logger)->withRecording(false)->boot());

        $this->assertSame($callbacks, HookState::getCallbacks(), 'no spool: nothing registered');
        $this->assertFalse(Observability::get()->isBooted());

        $this->assertNull($this->bootstrap($variables)->withHttpClient($this->answering(), $factory, $factory)->withLogger($logger)->withSpool($this->spool)->withRecording(false)->boot());

        $this->assertSame([], $logger->records, 'the first boot did not block the second');
        $this->assertTrue(Observability::get()->isBooted());
        $observability = Observability::get();
        $callbacks = HookState::getCallbacks();

        $this->assertNull($this->bootstrap($variables)->withHttpClient($this->answering(), $factory, $factory)->withLogger($logger)->withSpool($this->spool)->withRecording($recording)->boot());

        $this->assertCount(1, $logger->records);
        $this->assertTrue($logger->hasErrorThatContains('Bootstrap::boot() has already run on another builder'));
        $this->assertSame($callbacks, HookState::getCallbacks(), 'no second set of triggers');
        $this->assertSame($observability, Observability::get());
    }

    /**
     * What a boot that records nothing still says: the lines of a half-configured export, which its drain needs as a
     * boot that records does. Nothing under OTEL_SDK_DISABLED, which no line follows.
     */
    #[Test]
    public function aBootThatRecordsNothingStillSaysAHalfConfiguredExport(): void
    {
        $logger = new TestLogger();
        $callbacks = HookState::getCallbacks();

        $this->assertNull($this->bootstrap([])->withLogger($logger)->withSpool($this->spool)->withRecording(false)->boot());

        $this->assertSame([[LogLevel::WARNING, self::SPOOL_WITHOUT_ENDPOINT]], $this->messages($logger));

        $disabled = new TestLogger();
        $factory = new Psr17Factory();
        $this->assertNull($this->bootstrap(['OTEL_SDK_DISABLED' => 'true', 'OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT])->withHttpClient($this->answering(), $factory, $factory)->withLogger($disabled)->withSpool($this->spool)->withRecording(false)->boot());

        $this->assertSame([], $disabled->records);
        $this->assertSame($callbacks, HookState::getCallbacks(), 'no drain to run in either');
        $this->assertFalse(Observability::get()->isBooted());
    }

    /**
     * Without withSpool() no class of the spool is loaded, in a real process whose boot sends all three signals: the
     * classes PHP declared once the final step ran. With it, they are.
     */
    #[Test]
    public function aBootWithoutASpoolLoadsNoneOfItsClasses(): void
    {
        $directory = \sys_get_temp_dir() . '/wpobs-spool-' . \bin2hex(\random_bytes(4));
        $code = 'require $argv[1];'
            . '$_SERVER["REQUEST_METHOD"] = "GET";'
            . '$factory = new \Nyholm\Psr7\Factory\Psr17Factory();'
            . '$bootstrap = \n5s\WpObservability\Bootstrap::fromEnvironment(static fn (string $name): ?string => ["OTEL_EXPORTER_OTLP_ENDPOINT" => "http://collector.test:4318", "OTEL_METRICS_EXPORTER" => "otlp"][$name] ?? null)'
            . '->withHttpClient(new \Http\Mock\Client($factory), $factory, $factory);'
            . 'if ($argv[2] !== "") { $bootstrap->withSpool(new \n5s\WpObservability\Spool\FileSpool($argv[2])); }'
            . '$bootstrap->boot();'
            . '\n5s\WpObservability\Observability::get()->getLogger()->info("order paid");'
            // Registered after the boot's, so its own registration lands after the final step.
            . '\register_shutdown_function(static function (): void { \register_shutdown_function(static function (): void {'
            . 'echo \json_encode(\array_values(\array_filter([...\get_declared_classes(), ...\get_declared_interfaces()], static fn (string $name): bool => \str_starts_with($name, "n5s\\\\WpObservability\\\\Spool\\\\"))));'
            . '}); });';

        try {
            [$exitWithout, $without, $errorsWithout] = Process::run([\PHP_BINARY, '-r', $code, '--', \dirname(__DIR__, 2) . '/vendor/autoload.php', '']);
            [$exitWith, $with, $errorsWith] = Process::run([\PHP_BINARY, '-r', $code, '--', \dirname(__DIR__, 2) . '/vendor/autoload.php', $directory]);
        } finally {
            foreach (\glob($directory . '/*') ?: [] as $file) {
                \unlink($file); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- a test's temporary directory, not a WordPress file.
            }
            if (\is_dir($directory)) {
                \rmdir($directory); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- a test's temporary directory, not a WordPress file.
            }
        }

        $this->assertSame([0, ''], [$exitWithout, $errorsWithout]);
        $this->assertSame([], \json_decode($without, true, flags: \JSON_THROW_ON_ERROR));
        $this->assertSame([0, ''], [$exitWith, $errorsWith]);
        $loaded = \json_decode($with, true, flags: \JSON_THROW_ON_ERROR);
        $this->assertIsArray($loaded);
        $this->assertContains('n5s\WpObservability\Spool\SpoolTransport', $loaded, 'the control: a spool loads its classes');
        $this->assertContains('n5s\WpObservability\Spool\CronScheduler', $loaded);
        $this->assertNotContains('n5s\WpObservability\Spool\FlushCommand', $loaded, 'no command outside WP-CLI');
    }
}
