<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit;

use n5s\WpObservability\Tests\Support\Process;
use n5s\WpObservability\Trace\ResourceInfo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What leaves the host at the end of a request with an error, in child processes (tests/fixtures/errors/export.php): the
 * real exporters, their transports and the OTLP converters, over an HTTP client that prints each request instead of
 * sending it. Asserted on the payloads. The capture itself, and what the site sees, are ErrorHandlerShutdownTest's. The
 * bounds on what the site gives, log records and its own spans, are measured here too, against the request's memory.
 *
 * @phpstan-type Run array{exit: int, lines: list<array<string, mixed>>, stderr: string}
 */
final class ErrorExportShutdownTest extends TestCase
{
    private const string ENDPOINT = 'https://collector.example/otlp';

    /** Metrics asked for: the generic endpoint gives them /v1/metrics. */
    private const array METRICS = ['OTEL_METRICS_EXPORTER' => 'otlp'];

    /** The fixtures' directory, as the frames name it: no "..". */
    private function fixtures(): string
    {
        $root = \dirname(__DIR__, 2);

        return $root . '/tests/fixtures/errors';
    }

    /**
     * @param array<string, mixed> $options the fixture's options; env gets the generic endpoint unless it sets its own
     * @return Run
     */
    private function runCase(string $case, array $options = [], string ...$settings): array
    {
        $root = \dirname(__DIR__, 2);
        $options['env'] = [...['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT], ...(array) ($options['env'] ?? [])];
        $arguments = [];
        foreach (['display_errors=stderr', 'log_errors=0', 'error_reporting=-1', ...$settings] as $setting) {
            $arguments[] = '-d';
            $arguments[] = $setting;
        }
        [$exit, $output, $errors] = Process::run([\PHP_BINARY, '-n', ...$arguments, $root . '/tests/fixtures/errors/export.php', $root . '/vendor/autoload.php', $case, \json_encode($options, \JSON_THROW_ON_ERROR)]);
        $lines = [];
        foreach (\explode("\n", \trim($output)) as $line) {
            if ($line === '') {
                continue;
            }
            $decoded = \json_decode($line, true, flags: \JSON_THROW_ON_ERROR);
            $this->assertIsArray($decoded, $line);
            /** @var array<string, mixed> $decoded */
            $lines[] = $decoded;
        }

        return ['exit' => $exit, 'lines' => $lines, 'stderr' => $errors];
    }

    /**
     * @param Run $run
     * @return list<string> each line's event, in order, a request named after its signal
     */
    private function events(array $run): array
    {
        return \array_map(static function (array $line): string {
            $path = \is_string($line['path'] ?? null) ? $line['path'] : '';

            return $line['event'] === 'request' ? \basename($path) : (string) $line['event'];
        }, $run['lines']);
    }

    /**
     * @param Run $run
     * @return list<array<string, mixed>>
     */
    private function lines(array $run, string $event): array
    {
        return \array_values(\array_filter($run['lines'], static fn (array $line): bool => $line['event'] === $event));
    }

    /**
     * @param Run $run
     * @return list<array<string, mixed>> every request sent to the signal's path, in order: one per batch
     */
    private function requests(array $run, string $signal): array
    {
        return \array_values(\array_filter($this->lines($run, 'request'), static fn (array $line): bool => $line['path'] === '/otlp/v1/' . $signal));
    }

    /**
     * @param Run $run
     * @return array<string, mixed> the request sent to the signal's path, when the signal had one batch
     */
    private function request(array $run, string $signal): array
    {
        $requests = $this->requests($run, $signal);
        $this->assertCount(1, $requests, 'one request to /v1/' . $signal);

        return $requests[0];
    }

    /**
     * The peak of the request up to the signal's last request: the fixture prints each request's peak since it
     * printed the previous one, so the largest is the request's own.
     *
     * @param Run $run
     */
    private function peak(array $run, string $signal): int
    {
        $peaks = \array_map(\intval(...), \array_column($this->requests($run, $signal), 'peak'));
        $this->assertNotSame([], $peaks, 'a request to /v1/' . $signal);

        return \max($peaks);
    }

    /**
     * @param Run $run
     * @return list<int> the items of each of the signal's requests, in order
     */
    private function batches(array $run, string $signal): array
    {
        return \array_map(function (array $request) use ($signal): int {
            $scopes = $this->resourceGroup($request, $signal)[$signal === 'logs' ? 'scopeLogs' : 'scopeSpans'];
            $this->assertIsArray($scopes);
            $items = 0;
            foreach ($scopes as $scope) {
                $this->assertIsArray($scope);
                $list = $scope[$signal === 'logs' ? 'logRecords' : 'spans'];
                $this->assertIsArray($list);
                $items += \count($list);
            }

            return $items;
        }, $this->requests($run, $signal));
    }

    /** @param Run $run */
    private function assertEachRequestSmallerThan(int $size, array $run, string $signal): void
    {
        $requests = $this->requests($run, $signal);
        $this->assertNotSame([], $requests);
        foreach ($requests as $index => $request) {
            $this->assertLessThan($size, $request['size'], 'request ' . $index . ' to /v1/' . $signal);
        }
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    private function resourceGroup(array $request, string $signal): array
    {
        $body = $request['body'];
        $this->assertIsArray($body);
        $groups = $body[['logs' => 'resourceLogs', 'metrics' => 'resourceMetrics'][$signal] ?? 'resourceSpans'];
        $this->assertIsArray($groups);
        $this->assertCount(1, $groups);
        $this->assertIsArray($groups[0]);

        return $groups[0];
    }

    /**
     * @param Run $run
     * @return list<array<string, mixed>> the log records of the logs requests, request by request, in order
     */
    private function records(array $run): array
    {
        $records = [];
        foreach ($this->requests($run, 'logs') as $request) {
            $scopes = $this->resourceGroup($request, 'logs')['scopeLogs'];
            $this->assertIsArray($scopes);
            $this->assertIsArray($scopes[0]);
            $batch = $scopes[0]['logRecords'];
            $this->assertIsArray($batch);
            /** @var list<array<string, mixed>> $batch */
            $records = [...$records, ...$batch];
        }
        $this->assertNotSame([], $records, 'a request to /v1/logs');

        return $records;
    }

    /**
     * @param Run $run
     * @return list<array<string, mixed>> the spans of the traces requests, request by request, in order
     */
    private function spans(array $run): array
    {
        $spans = [];
        foreach ($this->requests($run, 'traces') as $request) {
            $scopes = $this->resourceGroup($request, 'traces')['scopeSpans'];
            $this->assertIsArray($scopes);
            // The package's own spans, then a bridge span under its tracer's scope.
            foreach ($scopes as $scope) {
                $this->assertIsArray($scope);
                $batch = $scope['spans'];
                $this->assertIsArray($batch);
                /** @var list<array<string, mixed>> $batch */
                $spans = [...$spans, ...$batch];
            }
        }
        $this->assertNotSame([], $spans, 'a request to /v1/traces');

        return $spans;
    }

    /**
     * @param array<string, mixed> $item a record, a span, a resource or an event
     * @return array<string, mixed> its OTLP attributes as a map, each value as JSON encodes it
     */
    private function attributes(array $item): array
    {
        $attributes = [];
        foreach ((array) ($item['attributes'] ?? []) as $attribute) {
            $this->assertIsArray($attribute);
            $value = $attribute['value'];
            $this->assertIsArray($value);
            $attributes[(string) $attribute['key']] = \reset($value);
        }

        return $attributes;
    }

    /**
     * @param list<array<string, mixed>> $spans
     * @return array<string, mixed>
     */
    private function root(array $spans): array
    {
        $roots = \array_values(\array_filter($spans, static fn (array $span): bool => !isset($span['parentSpanId'])));
        $this->assertCount(1, $roots);

        return $roots[0];
    }

    #[Test]
    public function aWarningLeavesInTwoRequestsTheLogsFirstAfterTheFinishRequestCall(): void
    {
        $run = $this->runCase('warning', ['env' => ['OTEL_EXPORTER_OTLP_HEADERS' => 'authorization=Bearer token']]);

        $this->assertSame(0, $run['exit'], $run['stderr']);
        $this->assertSame(['stand-in', 'finish-request', 'logs', 'traces'], $this->events($run));
        foreach (['logs', 'traces'] as $signal) {
            $headers = $this->request($run, $signal)['headers'];
            $this->assertIsArray($headers);
            $this->assertSame(['Bearer token'], $headers['authorization'] ?? null, 'the headers on the ' . $signal . ' request');
        }
        $records = $this->records($run);
        $this->assertCount(1, $records);
        $record = $records[0];
        $this->assertSame([13, 'Warning', ['stringValue' => 'Warning: a warning'], 'exception', 1], [$record['severityNumber'], $record['severityText'], $record['body'], $record['eventName'], $record['flags']]);
        $attributes = $this->attributes($record);
        $this->assertSame(['E_USER_WARNING', 'a warning'], [$attributes['exception.type'], $attributes['exception.message']]);
        $this->assertIsString($attributes['exception.stacktrace']);
        $this->assertStringStartsWith('E_USER_WARNING: a warning in ' . $this->fixtures() . '/export.php:', $attributes['exception.stacktrace']);
        $this->assertSame($this->fixtures() . '/export.php', $attributes['code.file.path']);
        $this->assertSame('trigger_error', $attributes['code.function.name'], 'raised inside an internal function: that function');
        $this->assertIsString($attributes['code.line.number']);
        $this->assertSame('shop', $attributes['wp.transaction.name'], 'the name the root has in the final step, given after the warning');
        $this->assertSame('front', $attributes['wp.context']);
        $root = $this->root($this->spans($run));
        $this->assertSame('shop', $root['name']);
        $this->assertSame([$root['traceId'], $root['spanId']], [$record['traceId'], $record['spanId']], 'the ids of a span the trace holds');
        $events = $root['events'];
        $this->assertIsArray($events);
        $this->assertCount(1, $events);
        $this->assertIsArray($events[0]);
        $this->assertSame($record['timeUnixNano'], $events[0]['timeUnixNano'], 'the event and the record carry one time');
        $this->assertSame(['exception.type' => 'E_USER_WARNING', 'exception.message' => 'a warning'], $this->attributes($events[0]), 'no stack trace on the event of an error the request survives');
        $this->assertSame([], $this->lines($run, 'log'), 'no failure of the package');
    }

    #[Test]
    public function anUnsampledRequestSendsTheLogsAloneWithoutTheSampledFlag(): void
    {
        $run = $this->runCase('warning', ['env' => ['OTEL_TRACES_SAMPLER' => 'always_off']]);

        $this->assertSame(['stand-in', 'finish-request', 'logs'], $this->events($run));
        $record = $this->records($run)[0];
        $this->assertSame(0, $record['flags'] ?? 0);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', (string) $record['traceId']);
        $this->assertSame('shop', $this->attributes($record)['wp.transaction.name']);
    }

    #[Test]
    public function anUncaughtExceptionIsAFatalRecordWithItsStackTraceAndFailsTheRoot(): void
    {
        $run = $this->runCase('uncaught');

        $this->assertSame(255, $run['exit']);
        $this->assertSame(['stand-in', 'finish-request', 'logs', 'traces'], $this->events($run));
        $records = $this->records($run);
        $this->assertCount(1, $records);
        $this->assertSame([21, 'Fatal error', ['stringValue' => 'Uncaught RuntimeException: uncaught']], [$records[0]['severityNumber'], $records[0]['severityText'], $records[0]['body']]);
        $stackTrace = $this->attributes($records[0])['exception.stacktrace'];
        $this->assertIsString($stackTrace);
        $this->assertStringStartsWith('RuntimeException: uncaught in ' . $this->fixtures() . '/export.php:', $stackTrace);
        $this->assertStringContainsString("\nStack trace:\n#0 " . $this->fixtures() . '/functions.php(14): ', $stackTrace);
        $this->assertStringContainsString('wpobs_errors_deep()', $stackTrace);
        $this->assertStringNotContainsString('argument', $stackTrace, 'never an argument');
        $root = $this->root($this->spans($run));
        $this->assertSame(['code' => 2, 'message' => 'uncaught'], $root['status']);
        $this->assertSame('RuntimeException', $this->attributes($root)['error.type']);
        $events = $root['events'];
        $this->assertIsArray($events);
        $this->assertIsArray($events[0]);
        $this->assertSame($stackTrace, $this->attributes($events[0])['exception.stacktrace'] ?? null, 'the event of an error that ends the request has the frames');

        $logs = $this->runCase('uncaught', ['env' => ['OTEL_SEMCONV_EXCEPTION_SIGNAL_OPT_IN' => 'logs']]);

        $this->assertSame(['stand-in', 'finish-request', 'logs', 'traces'], $this->events($logs), 'one request per signal');
        $root = $this->root($this->spans($logs));
        $this->assertSame([], $root['events'], 'logs: no exception event in the trace');
        $this->assertSame(['code' => 2, 'message' => 'uncaught'], $root['status'], 'the status stays');
        $this->assertSame('RuntimeException', $this->attributes($root)['error.type']);
        $this->assertSame($this->attributes($records[0]), $this->attributes($this->records($logs)[0]), 'the same record');
    }

    #[Test]
    public function anOutOfMemoryRequestExportsAfterTheStandInWithinTheRaise(): void
    {
        $run = $this->runCase('memory', [], 'memory_limit=32M');

        $this->assertSame(255, $run['exit']);
        $this->assertSame(['stand-in', 'finish-request', 'logs', 'traces'], $this->events($run));
        $this->assertSame([\E_ERROR], \array_column($this->lines($run, 'stand-in'), 'type'), 'core\'s handler reads the fatal');
        $raised = (string) (37 * 1024 * 1024);
        $this->assertSame([$raised, $raised], \array_column($this->lines($run, 'request'), 'memory_limit'), 'raised once, before the first payload');
        foreach ($this->lines($run, 'request') as $request) {
            $this->assertLessThanOrEqual((int) $raised, $request['peak']);
        }
        $records = $this->records($run);
        $this->assertCount(1, $records);
        $this->assertIsArray($records[0]['body']);
        $this->assertStringStartsWith('Fatal error: Allowed memory size of 33554432 bytes exhausted', (string) $records[0]['body']['stringValue']);
        $root = $this->root($this->spans($run));
        $this->assertSame(2, \is_array($root['status']) ? $root['status']['code'] : null);
        $this->assertSame('E_ERROR', $this->attributes($root)['error.type']);
        $this->assertIsArray($root['events'], 'the event the final step puts on the root');
    }

    /**
     * In a WP-CLI run core's fatal error handler ends in wp_die(), which WP-CLI replaces with WP_CLI::error(): an exit
     * inside a shutdown function, after which PHP runs none of those left. The final step does not wait for it: it runs
     * from the package's first shutdown function, before the stand-in, which here exits as that handler does.
     */
    #[Test]
    public function aWpCliRunThatEndsOnAFatalErrorIsExportedBeforeCoresHandlerExits(): void
    {
        $run = $this->runCase('uncaught', ['wp-cli' => true, 'exit' => true]);

        $this->assertSame(1, $run['exit'], 'the stand-in\'s exit');
        $this->assertSame(['finish-request', 'logs', 'traces', 'stand-in'], $this->events($run));
        $this->assertSame([\E_ERROR], \array_column($this->lines($run, 'stand-in'), 'type'), 'core\'s handler still reads the fatal');
        $records = $this->records($run);
        $this->assertCount(1, $records);
        $this->assertSame([21, ['stringValue' => 'Uncaught RuntimeException: uncaught']], [$records[0]['severityNumber'], $records[0]['body']]);
        $root = $this->root($this->spans($run));
        $this->assertSame(['code' => 2, 'message' => 'uncaught'], $root['status']);
        $this->assertSame('wpcli', $this->attributes($root)['wp.context']);
    }

    /** @return iterable<string, array{string, int}> the case, the level the run ends on */
    public static function fatalErrorTypes(): iterable
    {
        yield 'E_ERROR' => ['uncaught', \E_ERROR];
        yield 'E_USER_ERROR' => ['user-error', \E_USER_ERROR];
        yield 'E_PARSE' => ['parse-error', \E_PARSE];
        yield 'E_COMPILE_ERROR' => ['compile-error', \E_COMPILE_ERROR];
    }

    /** Every level core's handler handles and a script can raise; E_CORE_ERROR and E_RECOVERABLE_ERROR are not. */
    #[Test]
    #[DataProvider('fatalErrorTypes')]
    public function aWpCliRunIsExportedBeforeCoresHandlerExitsWhateverTheFatalLevel(string $case, int $type): void
    {
        $run = $this->runCase($case, ['wp-cli' => true, 'exit' => true]);

        $this->assertSame(['finish-request', 'logs', 'traces', 'stand-in'], $this->events($run));
        $this->assertSame([$type], \array_column($this->lines($run, 'stand-in'), 'type'));
    }

    /**
     * Core's handler displays the error, and so ends the run, only while nothing was sent to the output
     * (is_admin() || !headers_sent()). A run that printed before its fatal error goes on to its shutdown action: the
     * final step waits for the end, as it does elsewhere, and the stand-in, which mirrors the handler, does not exit.
     */
    #[Test]
    public function aWpCliRunThatPrintedBeforeItsFatalErrorStillWaitsForTheLastShutdownFunction(): void
    {
        $run = $this->runCase('uncaught', ['wp-cli' => true, 'exit' => true, 'output' => true]);

        $this->assertSame(255, $run['exit'], 'PHP\'s own exit code: nothing ended the run');
        $this->assertSame(['output', 'stand-in', 'finish-request', 'logs', 'traces'], $this->events($run));
    }

    /** In an admin context (WP_ADMIN, which WP-CLI defines for some commands) core's handler displays whatever was sent. */
    #[Test]
    public function aWpCliRunInAnAdminContextIsExportedBeforeCoresHandlerExitsEvenAfterOutput(): void
    {
        $run = $this->runCase('uncaught', ['wp-cli' => true, 'exit' => true, 'output' => true, 'admin' => true]);

        $this->assertSame(1, $run['exit']);
        $this->assertSame(['output', 'finish-request', 'logs', 'traces', 'stand-in'], $this->events($run));
    }

    /** Without the package's handlers nothing reads the error: the trace still leaves before core's handler exits. */
    #[Test]
    public function aWpCliRunWithoutTheErrorHandlersSendsItsTraceBeforeCoresHandlerExits(): void
    {
        $run = $this->runCase('uncaught', ['wp-cli' => true, 'exit' => true, 'handler' => false]);

        $this->assertSame(1, $run['exit']);
        $this->assertSame(['finish-request', 'traces', 'stand-in'], $this->events($run));
    }

    /** The control of the case above: outside a WP-CLI run the step still waits, and a handler that exits loses it. */
    #[Test]
    public function aRequestThatEndsOnAFatalErrorStillWaitsForTheLastShutdownFunction(): void
    {
        $lost = $this->runCase('uncaught', ['method' => 'GET', 'exit' => true]);

        $this->assertSame(['stand-in'], $this->events($lost), 'the limit docs/end-of-request.md states');

        $run = $this->runCase('uncaught', ['method' => 'GET']);

        $this->assertSame(['stand-in', 'finish-request', 'logs', 'traces'], $this->events($run));
    }

    /** No second final step from a nested shutdown function when core's handler returns: one request per signal. */
    #[Test]
    public function aWpCliRunThatEndsOnAFatalErrorRunsTheFinalStepOnce(): void
    {
        $run = $this->runCase('uncaught', ['wp-cli' => true]);

        $this->assertSame(255, $run['exit']);
        $this->assertSame(['finish-request', 'logs', 'traces', 'stand-in'], $this->events($run));
    }

    /** The memory raise comes with the step: the export of an out-of-memory run fits before core's handler exits. */
    #[Test]
    public function aWpCliRunOutOfMemoryIsExportedBeforeCoresHandlerExits(): void
    {
        $run = $this->runCase('memory', ['wp-cli' => true, 'exit' => true], 'memory_limit=32M');

        $this->assertSame(['finish-request', 'logs', 'traces', 'stand-in'], $this->events($run));
        $raised = (string) (37 * 1024 * 1024);
        $this->assertSame([$raised, $raised], \array_column($this->lines($run, 'request'), 'memory_limit'), 'raised once, before the first payload');
        $records = $this->records($run);
        $this->assertCount(1, $records);
        $this->assertIsArray($records[0]['body']);
        $this->assertStringStartsWith('Fatal error: Allowed memory size of 33554432 bytes exhausted', (string) $records[0]['body']['stringValue']);
    }

    /** A WP-CLI run that ends without a fatal error keeps the order of a request: the final step last. */
    #[Test]
    public function aWpCliRunWithoutAFatalErrorStillWaitsForTheLastShutdownFunction(): void
    {
        $run = $this->runCase('warning', ['wp-cli' => true, 'exit' => true]);

        $this->assertSame(0, $run['exit']);
        $this->assertSame(['stand-in', 'finish-request', 'logs', 'traces'], $this->events($run));
    }

    /** @return iterable<string, array{array<string, mixed>, ?string}> the fixture's options, the environment exported */
    public static function environments(): iterable
    {
        yield 'the constant, defined after the boot' => [['environment' => 'staging'], 'staging'];
        yield 'the environment variable alone' => [['env' => ['WP_ENVIRONMENT_TYPE' => 'development']], 'development'];
        yield 'the constant over the variable' => [['environment' => 'staging', 'env' => ['WP_ENVIRONMENT_TYPE' => 'development']], 'staging'];
        yield 'OTEL_RESOURCE_ATTRIBUTES over both' => [['environment' => 'staging', 'env' => ['WP_ENVIRONMENT_TYPE' => 'development', 'OTEL_RESOURCE_ATTRIBUTES' => 'deployment.environment.name=eu-prod']], 'eu-prod'];
        yield 'a variable core does not know' => [['env' => ['WP_ENVIRONMENT_TYPE' => 'qa']], null];
        yield 'a constant core does not know, over a variable it knows' => [['environment' => 'qa', 'env' => ['WP_ENVIRONMENT_TYPE' => 'development']], null];
        yield 'neither' => [[], null];
    }

    /** @param array<string, mixed> $options */
    #[Test]
    #[DataProvider('environments')]
    public function theEnvironmentTypeIsReadWhenThePayloadsAreBuilt(array $options, ?string $expected): void
    {
        $run = $this->runCase('warning', $options);

        foreach (['logs', 'traces'] as $signal) {
            $resource = $this->resourceGroup($this->request($run, $signal), $signal)['resource'];
            $this->assertIsArray($resource);
            $this->assertSame($expected, $this->attributes($resource)['deployment.environment.name'] ?? null, 'the ' . $signal . ' resource');
        }
    }

    #[Test]
    public function aClientFailingOnTheLogsRequestCostsTheLogsOnly(): void
    {
        $run = $this->runCase('warning', ['fail' => 'logs']);

        $this->assertSame(['stand-in', 'finish-request', 'logs', 'log', 'traces'], $this->events($run));
        $logs = $this->lines($run, 'log');
        $this->assertSame('error', $logs[0]['level']);
        $this->assertStringContainsString('/v1/logs returned HTTP 400.', (string) $logs[0]['message']);
        $this->assertStringStartsWith('[wp-observability] 1 log record(s) lost: ', (string) $logs[0]['message'], 'the logs exporter\'s line');
    }

    /**
     * A client that throws what is no PSR-18 failure (an adapter's own exception) fails the logs request at once, without
     * a retry or a wait: the failure is the logs exporter's line, nothing reaches PHP, and the traces still leave.
     */
    #[Test]
    public function aClientThrowingOnTheLogsRequestIsContainedAndTheTracesStillLeave(): void
    {
        $run = $this->runCase('warning', ['fail' => 'throw']);

        $this->assertSame(0, $run['exit'], $run['stderr']);
        $this->assertStringNotContainsString('the adapter failed', $run['stderr'], 'PHP sees the case\'s warning only');
        $this->assertSame(['stand-in', 'finish-request', 'logs', 'log', 'traces'], $this->events($run));
        $logs = $this->lines($run, 'log');
        $this->assertSame('error', $logs[0]['level']);
        $this->assertStringMatchesFormat('[wp-observability] 1 log record(s) lost: OTLP export to ' . self::ENDPOINT . '/v1/logs failed: RuntimeException: "the adapter failed". 1 attempt in %d ms.', (string) $logs[0]['message']);
        $this->assertSame('shop', $this->root($this->spans($run))['name']);
    }

    /**
     * Was aClientFailingOnEveryRequestLogsTheFirstFailureAndCountsTheRest: each exporter tells its own failure, outside
     * Rescue's first-failure rule, so the spans' failure is a line of its own and no longer one counted in a summary.
     */
    #[Test]
    public function aClientFailingOnEveryRequestLogsOneErrorPerSignal(): void
    {
        $run = $this->runCase('warning', ['fail' => 'all']);

        $this->assertSame(['stand-in', 'finish-request', 'logs', 'log', 'traces', 'log'], $this->events($run));
        $logs = $this->lines($run, 'log');
        $this->assertSame(['error', 'error'], \array_column($logs, 'level'));
        $this->assertStringStartsWith('[wp-observability] 1 log record(s) lost: ', (string) $logs[0]['message']);
        $this->assertStringContainsString('/v1/logs returned HTTP 400.', (string) $logs[0]['message']);
        $this->assertStringStartsWith('[wp-observability] 1 span(s) lost: ', (string) $logs[1]['message']);
        $this->assertStringContainsString('/v1/traces returned HTTP 400.', (string) $logs[1]['message']);
    }

    /** A signal endpoint may carry a key in its query: no line of the exporters quotes it. */
    #[Test]
    public function aKeyInTheQueryOfAnEndpointReachesNoLine(): void
    {
        $run = $this->runCase('warning', ['fail' => 'all', 'env' => [
            'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT' => 'https://collector.example/otlp/v1/traces?key=secret',
            'OTEL_EXPORTER_OTLP_LOGS_ENDPOINT' => 'https://collector.example/otlp/v1/logs?key=secret',
        ],]);

        $this->assertSame(['stand-in', 'finish-request', 'logs', 'log', 'traces', 'log'], $this->events($run));
        foreach ($this->lines($run, 'log') as $line) {
            $this->assertStringNotContainsString('secret', (string) $line['message']);
            $this->assertStringContainsString('https://collector.example/otlp/v1/', (string) $line['message'], 'the endpoint, without its query');
        }
    }

    #[Test]
    public function theSitesLoggerAloneCarriesTheRecordsWhenTheLogsExporterIsOff(): void
    {
        $run = $this->runCase('warning', ['logger' => 'print', 'env' => ['OTEL_LOGS_EXPORTER' => 'none']]);

        $this->assertSame(['site-logger', 'stand-in', 'finish-request', 'traces'], $this->events($run));
        $this->assertSame([['event' => 'site-logger', 'level' => 'warning', 'message' => 'a warning']], $this->lines($run, 'site-logger'));
    }

    #[Test]
    public function aSitesLoggerForwardingToThePackagesLoggerAddsNoRecord(): void
    {
        $run = $this->runCase('warnings', ['logger' => 'forward']);

        $this->assertSame(['a warning', 'a notice'], \array_column($this->lines($run, 'site-logger'), 'message'), 'a repeat is not logged again');
        $this->assertSame([2], $this->batches($run, 'logs'));
        $records = $this->records($run);
        $this->assertSame([['stringValue' => 'Warning: a warning'], ['stringValue' => 'Notice: a notice']], \array_column($records, 'body'));
        $this->assertSame('2', $this->attributes($records[0])['log_count']);
        $this->assertSame([], $this->lines($run, 'log'));
    }

    /**
     * A hundred thousand PSR-3 calls, each with a value of 20 KB: each value is cut at 2,000 bytes, the first records leave
     * while their estimated sizes stay within 4 MiB (2,876 bytes each: 1,458), in three requests, the others are counted
     * and said once, and the request stays far from its 128 MB.
     */
    #[Test]
    public function aRequestThatLogsTooMuchExportsItsFirstRecordsWithinBoundedMemory(): void
    {
        $run = $this->runCase('many-records');

        $this->assertSame(0, $run['exit']);
        $this->assertSame([512, 512, 434], $this->batches($run, 'logs'));
        $records = $this->records($run);
        $this->assertCount(1458, $records);
        $this->assertSame(2000, \strlen((string) $this->attributes($records[0])['payload']));
        $this->assertSame(\array_map(\strval(...), \range(0, 1457)), \array_map(fn (array $record): mixed => $this->attributes($record)['index'], $records), 'in order');
        $this->assertSame(['[wp-observability] 98542 log record(s) past the limit of 2048 records or 4194304 bytes dropped in this request.'], \array_column($this->lines($run, 'log'), 'message'));
        $this->assertEachRequestSmallerThan(4 * 1024 * 1024, $run, 'logs');
        $this->assertLessThan(32 * 1024 * 1024, $this->peak($run, 'logs'));
    }

    /**
     * As many small records as a request keeps leave in four requests of 512, in order, and the request's peak is not
     * above the one of the same records sent in one request, as they were before batches.
     */
    #[Test]
    public function aFullBudgetOfSmallRecordsLeavesInFourRequestsWithoutRaisingThePeak(): void
    {
        $run = $this->runCase('small-records');
        $oneRequest = $this->runCase('small-records', ['env' => ['OTEL_BLRP_MAX_EXPORT_BATCH_SIZE' => '2048']]);

        $this->assertSame(0, $run['exit'], $run['stderr']);
        $this->assertSame(['stand-in', 'finish-request', 'logs', 'logs', 'logs', 'logs', 'traces'], $this->events($run));
        $this->assertSame([512, 512, 512, 512], $this->batches($run, 'logs'));
        $this->assertSame(\array_map(\strval(...), \range(0, 2047)), \array_map(fn (array $record): mixed => $this->attributes($record)['index'], $this->records($run)), 'in order');
        $this->assertSame([2048], $this->batches($oneRequest, 'logs'));
        $this->assertLessThanOrEqual($this->peak($oneRequest, 'logs'), $this->peak($run, 'logs'));
        $this->assertSame([], $this->lines($run, 'log'));
    }

    /** The PSR-3 logger and recordException() share one budget, and its refusals are said together. */
    #[Test]
    public function aThrowableRecordedOnceTheLoggerSpentTheBudgetIsDroppedAndSaidWithTheOthers(): void
    {
        $run = $this->runCase('shared-budget');

        $this->assertSame([512, 512, 434], $this->batches($run, 'logs'));
        $records = $this->records($run);
        $this->assertCount(1458, $records);
        $this->assertSame([], \array_filter($records, static fn (array $record): bool => isset($record['eventName'])));
        $this->assertSame(['[wp-observability] 43 log record(s) past the limit of 2048 records or 4194304 bytes dropped in this request.'], \array_column($this->lines($run, 'log'), 'message'));
        $this->assertCount(1, $this->requests($run, 'traces'), 'one traces request');
        $this->assertSame('1', $this->attributes($this->root($this->spans($run)))['php.error.dropped_count'] ?? null);
    }

    /**
     * @return iterable<string, array{string, int, list<int>}> what a site logs that per-value cuts alone did not bound, the
     *     records kept, and the records of each request
     */
    public static function largeRecords(): iterable
    {
        yield '2,048 lists of 5,000 integers' => ['logged-lists', 881, [512, 369]];
        yield '2,048 records of 40 values of 1,500 bytes' => ['logged-values', 66, [66]];
        yield '100 recorded throwables with a body of a mebibyte' => ['recorded-bodies', 100, [100]];
    }

    /**
     * A request that ends at a few megabytes without the package: with it, under 128 MB, it still ends as it does, and
     * what it exports stays within the budget of its records.
     *
     * @param list<int> $batches
     */
    #[Test]
    #[DataProvider('largeRecords')]
    public function aRequestThatLogsLargeRecordsEndsWithinItsMemory(string $case, int $kept, array $batches): void
    {
        $run = $this->runCase($case, [], 'memory_limit=128M');

        $this->assertSame(0, $run['exit'], $run['stderr']);
        $this->assertSame('', $run['stderr']);
        $this->assertSame($batches, $this->batches($run, 'logs'));
        $this->assertCount($kept, $this->records($run));
        // The estimate errs on the large side of the payload: 4 MiB of records, and the request's attributes on each.
        $this->assertEachRequestSmallerThan(5 * 1024 * 1024, $run, 'logs');
        $this->assertLessThan(48 * 1024 * 1024, $this->peak($run, 'logs'));
    }

    /** @return iterable<string, array{string, string, int}> the case, how the JSON text of its first record starts, the records kept */
    public static function largeNestedValues(): iterable
    {
        // 1,618 records within the size budget; the 430 calls past it encode nothing.
        yield '2,048 calls with a nested value of a mebibyte of text' => ['logged-nested', '{"text":"xxx', 1618];
        yield '60 calls with a nested value of a mebibyte of NUL bytes' => ['logged-control-bytes', '{"bytes":"\u0000\u0000', 60];
    }

    /**
     * A nested value of the context is encoded whole, then cut (the boot gives the PSR-3 logger
     * AttributesFactory::createFromContext()): what one call takes while it encodes is freed when it returns, so the
     * request ends as it does without the calls, its peak within 16 MiB of theirs, the records kept and their export
     * included (measured on PHP 8.4: 11.6 MiB more for the text, 6 MiB, one encoding of the NUL bytes, for the other).
     */
    #[Test]
    #[DataProvider('largeNestedValues')]
    public function aRequestThatLogsLargeNestedValuesEndsWithinItsMemory(string $case, string $start, int $kept): void
    {
        $run = $this->runCase($case, [], 'memory_limit=128M');
        $without = $this->runCase($case, ['calls' => false], 'memory_limit=128M');

        $this->assertSame(0, $run['exit'], $run['stderr']);
        $this->assertSame('', $run['stderr']);
        $this->assertCount($kept, $this->records($run));
        $payload = $this->attributes($this->records($run)[0])['payload'] ?? null;
        $this->assertIsString($payload);
        $this->assertStringStartsWith($start, $payload, 'the JSON text of the nested value');
        $this->assertSame(2000, \strlen($payload));
        $this->assertSame($kept === 1618 ? [512, 512, 512, 82] : [$kept], $this->batches($run, 'logs'));
        $this->assertEachRequestSmallerThan(5 * 1024 * 1024, $run, 'logs');
        // The logs requests' peak, read before the fixture decodes their bodies.
        $this->assertLessThanOrEqual($this->peak($without, 'traces') + 16 * 1024 * 1024, $this->peak($run, 'logs'));
    }

    /**
     * A hundred warnings of a megabyte each: no more of each message than the message rule reads is kept, so the
     * request ends as it does without the package, and every record leaves.
     */
    #[Test]
    public function aHundredLongMessagesStayWithinTheRequestsMemory(): void
    {
        $run = $this->runCase('long-messages', [], 'memory_limit=64M');

        $this->assertSame(0, $run['exit']);
        $this->assertSame('', $run['stderr']);
        $this->assertCount(100, $this->records($run));
        $this->assertLessThan(32 * 1024 * 1024, $this->request($run, 'logs')['peak']);
    }

    /** @return iterable<string, array{string, array<string, mixed>, list<string>}> the case, its options, the spans exported but the root */
    public static function largeSpans(): iterable
    {
        $imports = [];
        for ($index = 0; $index < 60; ++$index) {
            $imports[] = 'import ' . $index;
        }
        yield '60 spans with an attribute of a mebibyte' => ['span-attributes', [], $imports];
        yield '1,000 spans with 128 lists of 128 strings of 2,000 bytes' => ['span-lists', [], []];
        yield 'the spans with strings of 2,001 bytes, each cut' => ['span-lists', ['length' => 2001], []];
        yield 'a bridge span with 128 events carrying the same' => ['span-events', ['opentelemetry' => true], ['events', 'after']];
        yield 'the events with strings of 2,001 bytes, each cut' => ['span-events', ['opentelemetry' => true, 'length' => 2001], ['events', 'after']];
        yield 'a bridge span given a million attributes one by one' => ['span-builder', ['opentelemetry' => true], ['rows']];
    }

    /**
     * Each text of a span's attributes, a list's included, at most 2,000 bytes.
     *
     * @param array<string, mixed> $span
     */
    private function assertTextsWithinTheLimit(array $span): void
    {
        foreach ($this->attributes($span) as $key => $value) {
            // A list is an arrayValue: its values, each an OTLP value of its own.
            $items = \is_array($value) && \is_array($value['values'] ?? null) ? $value['values'] : [[$value]];
            foreach ($items as $item) {
                $this->assertIsArray($item);
                $text = \reset($item);
                $this->assertLessThanOrEqual(2000, \strlen(\is_string($text) ? $text : ''), $key);
            }
        }
    }

    /**
     * What third-party code gives a span is cut, and a trace keeps third-party spans while their estimated sizes stay
     * within 4 MiB: a request that ends at a few megabytes without the package ends as it does with it, its peak within
     * 4 MiB (two of PHP's chunks) of the peak of the same request without the calls.
     *
     * @param array<string, mixed> $options
     * @param list<string> $exported
     */
    #[Test]
    #[DataProvider('largeSpans')]
    public function aRequestThatGivesSpansLargeValuesEndsWithinItsMemory(string $case, array $options, array $exported): void
    {
        $run = $this->runCase($case, $options, 'memory_limit=128M');
        $without = $this->runCase($case, [...$options, 'calls' => false], 'memory_limit=128M');

        $this->assertSame(0, $run['exit'], $run['stderr']);
        $this->assertSame('', $run['stderr']);
        $spans = $this->spans($run);
        $this->assertSame([\count($spans)], $this->batches($run, 'traces'), 'one traces request');
        $root = $this->root($spans);
        $children = \array_values(\array_filter($spans, static fn (array $span): bool => $span !== $root));
        $this->assertSame($exported, \array_column($children, 'name'));
        foreach ($children as $span) {
            $this->assertSame([], $span['events'], 'an event past the size limit is not kept');
            $this->assertTextsWithinTheLimit($span);
        }
        $this->assertEachRequestSmallerThan(5 * 1024 * 1024, $run, 'traces');
        $this->assertLessThanOrEqual($this->peak($without, 'traces') + 4 * 1024 * 1024, $this->peak($run, 'traces'));
    }

    /**
     * A thousand spans each holding 4,000 bytes of their own: the first ones are kept until their estimated sizes reach
     * 4 MiB, and the request exports them, at about that size, within 16 MiB of its peak without them (the spans kept,
     * then their JSON).
     */
    #[Test]
    public function aTraceFilledToItsBudgetExportsWhatItKept(): void
    {
        $run = $this->runCase('span-budget', [], 'memory_limit=128M');
        $without = $this->runCase('span-budget', ['calls' => false], 'memory_limit=128M');

        $this->assertSame(0, $run['exit'], $run['stderr']);
        $this->assertSame('', $run['stderr']);
        $spans = $this->spans($run);
        $root = $this->root($spans);
        $children = \array_values(\array_filter($spans, static fn (array $span): bool => $span !== $root));
        // Each span: 512, its name, two attributes of 2,000 bytes and their keys, 4 * 32: about 4,670 bytes.
        $this->assertGreaterThan(850, \count($children));
        $this->assertLessThan(950, \count($children));
        $this->assertSame(['order 0', 'order ' . (\count($children) - 1)], [$children[0]['name'], $children[\count($children) - 1]['name']], 'the first ones');
        foreach ($children as $span) {
            $this->assertTextsWithinTheLimit($span);
        }
        // About 4 MiB in all, in two requests of at most 512 spans.
        $this->assertSame([512, \count($spans) - 512], $this->batches($run, 'traces'));
        $this->assertGreaterThan(3 * 1024 * 1024, \array_sum(\array_column($this->requests($run, 'traces'), 'size')));
        $this->assertEachRequestSmallerThan(5 * 1024 * 1024, $run, 'traces');
        $this->assertLessThanOrEqual($this->peak($without, 'traces') + 16 * 1024 * 1024, $this->peak($run, 'traces'));
    }

    /**
     * Site code that records 10,000 sets of a 100-byte text on ten counters: the series are kept while their estimated
     * size stays within 4 MiB, every later set is counted in its counter's overflow point, the request's own duration
     * recorded at the root's end included, and the request exports them within 16 MiB of its peak without them.
     */
    #[Test]
    public function aMeterFilledToItsBudgetCountsTheRestUnderTheOverflowPoint(): void
    {
        $options = ['method' => 'GET', 'env' => [...self::METRICS, 'OTEL_TRACES_SAMPLER' => 'always_off']];
        $run = $this->runCase('metric-budget', $options, 'memory_limit=128M');
        $without = $this->runCase('metric-budget', [...$options, 'calls' => false], 'memory_limit=128M');

        $this->assertSame(0, $run['exit'], $run['stderr']);
        $this->assertSame('', $run['stderr']);
        $this->assertSame(['stand-in', 'finish-request', 'metrics'], $this->events($run));
        $this->assertSame([], $this->lines($run, 'log'), 'nothing refused, nothing logged');
        $points = $this->metricPoints($run);
        $overflow = ['otel.metric.overflow' => true];
        $this->assertSame([$overflow], \array_map($this->attributes(...), $points['http.server.request.duration']), 'the request\'s duration, recorded once the budget was spent');
        $total = 0;
        $kept = 0;
        for ($k = 0; $k < 10; ++$k) {
            foreach ($points['site.budget.' . $k] as $point) {
                $total += (int) $point['asInt'];
                $kept += $this->attributes($point) === $overflow ? 0 : 1;
            }
        }
        $this->assertSame(10_000, $total, 'every set counted once');
        // Each series: 768 and twice its attributes (32 + 10 + 32 + 100): about 1,116 bytes, under 4 MiB less the
        // eleven instruments.
        $this->assertGreaterThan(3_500, $kept);
        $this->assertLessThan(3_800, $kept);
        for ($k = 0; $k < 10; ++$k) {
            $this->assertCount(1, \array_filter($points['site.budget.' . $k], fn (array $point): bool => $this->attributes($point) === $overflow), 'one overflow point per counter: site.budget.' . $k);
        }
        $this->assertLessThanOrEqual($this->peak($without, 'metrics') + 16 * 1024 * 1024, $this->peak($run, 'metrics'));
    }

    /**
     * The final step's order: the finish-request call, then every request, then the summaries, the records refused
     * first, then what the logs exporter lost, then what the spans exporter lost, then the package's own failures.
     */
    #[Test]
    public function theSummariesFollowTheLastRequestInTheirOrder(): void
    {
        $run = $this->runCase('summaries', ['fail' => 'all', 'env' => ['OTEL_BSP_MAX_EXPORT_BATCH_SIZE' => '1']]);

        $this->assertSame(0, $run['exit'], $run['stderr']);
        $this->assertSame(['log', 'stand-in', 'finish-request', 'logs', 'log', 'logs', 'logs', 'logs', 'traces', 'log', 'traces', 'traces', 'log', 'log', 'log', 'log'], $this->events($run));
        $this->assertSame([
            ['error', 'a failure the package contains'],
            ['error', '[wp-observability] 512 log record(s) lost: OTLP export to ' . self::ENDPOINT . '/v1/logs returned HTTP 400. 1 attempt in '],
            ['error', '[wp-observability] 1 span(s) lost: OTLP export to ' . self::ENDPOINT . '/v1/traces returned HTTP 400. 1 attempt in '],
            ['warning', '[wp-observability] 1 log record(s) past the limit of 2048 records or 4194304 bytes dropped in this request.'],
            ['warning', '[wp-observability] Log record export: 4 request(s) failed, 0 not attempted, 2048 log record(s) lost, 0 rejected by the receiver, 0 receiver message(s) without rejected log records.'],
            ['warning', '[wp-observability] Span export: 3 request(s) failed, 0 not attempted, 3 span(s) lost, 0 rejected by the receiver, 0 receiver message(s) without rejected spans.'],
            ['warning', '[wp-observability] 1 further failure(s) dropped in this request.'],
        ], \array_map(static function (array $line): array {
            $message = (string) $line['message'];
            // The time the attempt took, and the start of Rescue's line: what precedes the expected text.
            $message = (string) \preg_replace('/(1 attempt in )\d+ ms\.$/', '$1', $message);

            return [$line['level'], \str_contains($message, 'a failure the package contains') ? 'a failure the package contains' : $message];
        }, $this->lines($run, 'log')));
    }

    /**
     * The log channels through the real final step: the failures of the mail channel leave in the logs request under
     * the scope "mail", 100 at most, a repeat counted, nothing of the mail itself, beside the captured warning under the
     * package's scope; the one past the limit is said after the request, before the exporters' summaries. A failure
     * fired after the final step costs nothing: the log lines are the summary alone. Whether the recorder would keep it
     * cannot be seen from here, the logs having left: ChannelLoggerTest proves log() does nothing after end().
     */
    #[Test]
    public function theLogChannelsFailuresLeaveWithTheRecordsAndTheirSummaryFollows(): void
    {
        $run = $this->runCase('mail-failures', ['channels' => ['mail']]);

        $this->assertSame(0, $run['exit'], $run['stderr']);
        $this->assertSame(['stand-in', 'finish-request', 'logs', 'traces', 'log', 'late'], $this->events($run));
        $scopes = $this->resourceGroup($this->request($run, 'logs'), 'logs')['scopeLogs'];
        $this->assertIsArray($scopes);
        $byScope = [];
        foreach ($scopes as $scope) {
            $this->assertIsArray($scope);
            $this->assertIsArray($scope['scope']);
            $this->assertIsArray($scope['logRecords']);
            $byScope[(string) $scope['scope']['name']] = $scope['logRecords'];
        }
        $this->assertSame([ResourceInfo::PACKAGE, 'mail'], \array_keys($byScope), 'the captured warning under the package\'s scope, then the channel\'s');
        $this->assertCount(1, $byScope[ResourceInfo::PACKAGE]);
        $this->assertCount(100, $byScope['mail']);
        $first = $byScope['mail'][0];
        $this->assertIsArray($first);
        $this->assertSame(['stringValue' => 'wp_mail_failed: SMTP Error: failure 0'], $first['body']);
        $this->assertSame('error', $first['severityText']);
        $this->assertStringContainsString('{"key":"log_count","value":{"intValue":"2"}}', (string) \json_encode($first));
        $this->assertStringNotContainsString('planted', (string) \json_encode($byScope));
        $this->assertSame(
            [['warning', '[wp-observability] Log channels: 1 failure(s) not recorded, repeats included, once 100 distinct failures were kept.']],
            \array_map(static fn (array $line): array => [$line['level'], $line['message']], $this->lines($run, 'log')),
        );
    }

    /**
     * The export timeout counts from after the finish-request call: a response that takes longer to leave than the whole
     * timeout still leaves the first request its attempt.
     */
    #[Test]
    public function aResponseSlowerThanTheExportTimeoutStillLeavesTheFirstRequest(): void
    {
        $run = $this->runCase('warning', ['delay' => 200, 'env' => ['OTEL_EXPORTER_OTLP_TIMEOUT' => '50']]);

        $this->assertSame(0, $run['exit'], $run['stderr']);
        $this->assertSame(['stand-in', 'finish-request', 'logs', 'traces'], $this->events($run));
        $this->assertSame([], $this->lines($run, 'log'));
    }

    /**
     * Gzipped, the same 2,048 records leave in four requests of 512 that decode to them, each smaller than its plain
     * twin, and the request's peak stays beside the plain one (each body and its compressed copy exist together).
     */
    #[Test]
    public function aFullBudgetOfSmallRecordsLeavesGzippedInFourRequests(): void
    {
        $run = $this->runCase('small-records', ['env' => ['OTEL_EXPORTER_OTLP_COMPRESSION' => 'gzip']]);
        $plain = $this->runCase('small-records');

        $this->assertSame(0, $run['exit'], $run['stderr']);
        $this->assertSame(['stand-in', 'finish-request', 'logs', 'logs', 'logs', 'logs', 'traces'], $this->events($run));
        $this->assertSame([512, 512, 512, 512], $this->batches($run, 'logs'));
        $this->assertSame(\array_map(\strval(...), \range(0, 2047)), \array_map(fn (array $record): mixed => $this->attributes($record)['index'], $this->records($run)), 'in order');
        foreach ($this->lines($run, 'request') as $index => $request) {
            $headers = $request['headers'];
            $this->assertIsArray($headers);
            $this->assertSame(['gzip'], $headers['Content-Encoding'] ?? null, 'request ' . $index);
            $this->assertLessThan($this->lines($plain, 'request')[$index]['size'], $request['size'], 'request ' . $index);
        }
        $this->assertLessThanOrEqual($this->peak($plain, 'logs') + 2 * 1024 * 1024, $this->peak($run, 'logs'));
        $this->assertSame([], $this->lines($run, 'log'));
    }

    /** gzencode() after an out-of-memory error: the bodies leave compressed within the raise, as they leave plain. */
    #[Test]
    public function anOutOfMemoryRequestExportsGzippedWithinTheRaise(): void
    {
        $run = $this->runCase('memory', ['env' => ['OTEL_EXPORTER_OTLP_COMPRESSION' => 'gzip']], 'memory_limit=32M');

        $this->assertSame(255, $run['exit']);
        $this->assertSame(['stand-in', 'finish-request', 'logs', 'traces'], $this->events($run));
        foreach ($this->lines($run, 'request') as $request) {
            $headers = $request['headers'];
            $this->assertIsArray($headers);
            $this->assertSame(['gzip'], $headers['Content-Encoding'] ?? null);
            $this->assertLessThanOrEqual(37 * 1024 * 1024, $request['peak']);
        }
        $this->assertCount(1, $this->records($run));
        $this->assertSame([], $this->lines($run, 'log'));
    }

    /**
     * A PHP without zlib (gzencode() disabled stands for it): gzip is ignored with one warning at boot, and every body
     * leaves plain rather than the export failing at its first send.
     */
    #[Test]
    public function withoutZlibGzipIsIgnoredWithOneWarningAndTheBodiesLeavePlain(): void
    {
        $run = $this->runCase('warning', ['env' => ['OTEL_EXPORTER_OTLP_COMPRESSION' => 'gzip']], 'disable_functions=gzencode');

        $this->assertSame(0, $run['exit'], $run['stderr']);
        $this->assertSame(['log', 'stand-in', 'finish-request', 'logs', 'traces'], $this->events($run));
        $this->assertSame([['level' => 'warning', 'message' => '[wp-observability] OTEL_EXPORTER_OTLP_COMPRESSION=gzip (or a signal\'s own) is ignored: the zlib extension is not loaded, so the exports leave uncompressed.']], \array_map(static fn (array $line): array => ['level' => $line['level'], 'message' => $line['message']], $this->lines($run, 'log')));
        foreach ($this->lines($run, 'request') as $request) {
            $headers = $request['headers'];
            $this->assertIsArray($headers);
            $this->assertArrayNotHasKey('Content-Encoding', $headers);
        }
        $this->assertCount(1, $this->records($run));
    }

    #[Test]
    public function anExitInALaterShutdownFunctionSendsNothing(): void
    {
        $run = $this->runCase('exit-later');

        $this->assertSame(3, $run['exit']);
        $this->assertSame(['stand-in'], $this->events($run));
    }

    /**
     * @param array<string, mixed> $options the case's, with metrics on for a request served over HTTP
     * @return array<string, mixed>
     */
    private function withMetrics(array $options = []): array
    {
        return [...$options, 'method' => 'GET', 'env' => [...self::METRICS, ...(array) ($options['env'] ?? [])]];
    }

    /**
     * @param Run $run
     * @return list<array<string, mixed>> the metrics of the one metrics request
     */
    private function metrics(array $run): array
    {
        $scopes = $this->resourceGroup($this->request($run, 'metrics'), 'metrics')['scopeMetrics'];
        $this->assertIsArray($scopes);
        $this->assertCount(1, $scopes);
        $this->assertIsArray($scopes[0]);
        $metrics = $scopes[0]['metrics'];
        $this->assertIsArray($metrics);
        /** @var list<array<string, mixed>> $metrics */
        return $metrics;
    }

    /**
     * The metrics of the request's scopeMetrics entry at $index, when it holds several scopes.
     *
     * @param Run $run
     * @return list<array<string, mixed>>
     */
    private function scopeMetrics(array $run, int $index): array
    {
        $scopes = $this->resourceGroup($this->request($run, 'metrics'), 'metrics')['scopeMetrics'];
        $this->assertIsArray($scopes);
        $this->assertIsArray($scopes[$index]);
        $metrics = $scopes[$index]['metrics'];
        $this->assertIsArray($metrics);
        /** @var list<array<string, mixed>> $metrics */
        return $metrics;
    }

    /**
     * The point of the request's duration, checked against the root of its trace: one count, no start, stamped after
     * the root's end, its sum the root's end minus its start, and the root's bounded attributes, its name among them.
     *
     * @param Run $run
     * @param array<string, mixed> $root
     */
    private function assertDurationOfTheRoot(array $run, array $root): void
    {
        $metrics = $this->metrics($run);
        $this->assertSame(['http.server.request.duration'], \array_column($metrics, 'name'), 'no counter: the fixture runs no query');
        $this->assertSame('s', $metrics[0]['unit']);
        $histogram = $metrics[0]['histogram'];
        $this->assertIsArray($histogram);
        $this->assertSame(1, $histogram['aggregationTemporality'], 'delta');
        $points = $histogram['dataPoints'];
        $this->assertIsArray($points);
        $this->assertCount(1, $points);
        $point = $points[0];
        $this->assertIsArray($point);
        $this->assertArrayNotHasKey('startTimeUnixNano', $point);
        $this->assertSame('1', $point['count']);
        $this->assertSame(((int) $root['endTimeUnixNano'] - (int) $root['startTimeUnixNano']) / 1e9, $point['sum'], 'the duration of the root in the traces body');
        $this->assertGreaterThanOrEqual((int) $root['endTimeUnixNano'], (int) $point['timeUnixNano'], 'collected once the root ended');
        $expected = \array_intersect_key($this->attributes($root), \array_flip(['http.request.method', 'url.scheme', 'http.response.status_code', 'http.route', 'error.type', 'wp.context']));
        $expected['wp.transaction.name'] = $root['name'];
        $actual = $this->attributes($point);
        \ksort($expected);
        \ksort($actual);
        $this->assertSame($expected, $actual, 'the root\'s attributes, and nothing else of it');
        $this->assertSame($this->resourceGroup($this->request($run, 'traces'), 'traces')['resource'], $this->resourceGroup($this->request($run, 'metrics'), 'metrics')['resource']);
        $this->assertServiceInstanceOnEveryResource($run);
    }

    /**
     * @param Run $run
     * @return list<mixed> the service.instance.id of each request's resource, in the order of the requests, null where
     *                     it has none
     */
    private function serviceInstanceIds(array $run): array
    {
        return \array_map(function (array $request): mixed {
            $path = $request['path'];
            $this->assertIsString($path);
            $resource = $this->resourceGroup($request, \basename($path))['resource'];
            $this->assertIsArray($resource);

            return $this->attributes($resource)['service.instance.id'] ?? null;
        }, $this->lines($run, 'request'));
    }

    /**
     * The identity metrics turn on: one UUID version 5 (the child's host and process, which the test cannot know), the
     * same on the resource of every request.
     *
     * @param Run $run
     */
    private function assertServiceInstanceOnEveryResource(array $run): void
    {
        $ids = $this->serviceInstanceIds($run);
        $this->assertNotSame([], $ids);
        $this->assertIsString($ids[0]);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $ids[0]);
        $this->assertSame(\array_fill(0, \count($ids), $ids[0]), $ids);
    }

    /** @return iterable<string, array{array<string, mixed>, list<string>, bool}> the options, the requests, whether the identity is on */
    public static function serviceInstances(): iterable
    {
        yield 'metrics off, the option not called' => [['method' => 'GET'], ['logs', 'traces'], false];
        yield 'metrics off, the option turned on' => [['method' => 'GET', 'instance' => true], ['logs', 'traces'], true];
        yield 'metrics on, the option not called' => [['method' => 'GET', 'env' => self::METRICS], ['logs', 'traces', 'metrics'], true];
        yield 'metrics on, the option turned off' => [['method' => 'GET', 'env' => self::METRICS, 'instance' => false], ['logs', 'traces', 'metrics'], false];
    }

    /**
     * Not called, withServiceInstance() follows the metrics; false and true win over them. One resource for the three
     * signals.
     *
     * @param array<string, mixed> $options
     * @param list<string> $requests
     */
    #[Test]
    #[DataProvider('serviceInstances')]
    public function theServiceInstanceFollowsTheMetricsUnlessTheSiteChose(array $options, array $requests, bool $isOn): void
    {
        $run = $this->runCase('warning', $options);

        $this->assertSame(0, $run['exit'], $run['stderr']);
        $this->assertSame(['stand-in', 'finish-request', ...$requests], $this->events($run));
        $this->assertSame([], $this->lines($run, 'log'));
        if ($isOn) {
            $this->assertServiceInstanceOnEveryResource($run);

            return;
        }
        $this->assertSame(\array_fill(0, \count($requests), null), $this->serviceInstanceIds($run));
    }

    /** @return iterable<string, array{string, array<string, mixed>, list<string>}> the disabled functions, the options, the lines */
    public static function disabledIdentityFunctions(): iterable
    {
        $default = '[wp-observability] No service.instance.id could be added to the resource: the host name or the process id cannot be read (gethostname() or getmypid() is disabled or failed), so the metrics of concurrent PHP workers share one series.';
        $asked = '[wp-observability] Bootstrap::withServiceInstance() is ignored: the host name or the process id cannot be read (gethostname() or getmypid() is disabled or failed), so no service.instance.id is added.';
        foreach (['gethostname', 'getmypid', 'gethostname,getmypid'] as $functions) {
            yield $functions . ', metrics off' => [$functions, ['method' => 'GET'], []];
            yield $functions . ', metrics on' => [$functions, ['method' => 'GET', 'env' => self::METRICS], [$default]];
            yield $functions . ', metrics on, the option turned on' => [$functions, ['method' => 'GET', 'env' => self::METRICS, 'instance' => true], [$asked]];
            yield $functions . ', metrics on, the option turned off' => [$functions, ['method' => 'GET', 'env' => self::METRICS, 'instance' => false], []];
        }
    }

    /**
     * A host that lists gethostname() or getmypid() in disable_functions: the request boots and exports as without
     * them, without an id, and only an identity that was on says, once, that it could not be read.
     *
     * @param array<string, mixed> $options
     * @param list<string> $messages
     */
    #[Test]
    #[DataProvider('disabledIdentityFunctions')]
    public function aHostDisablingGethostnameOrGetmypidExportsWithoutTheId(string $functions, array $options, array $messages): void
    {
        $run = $this->runCase('warning', $options, 'disable_functions=' . $functions);

        $this->assertSame(0, $run['exit'], $run['stderr']);
        $requests = isset($options['env']) ? ['logs', 'traces', 'metrics'] : ['logs', 'traces'];
        // The line at boot, before the request runs.
        $this->assertSame([...\array_map(static fn (): string => 'log', $messages), 'stand-in', 'finish-request', ...$requests], $this->events($run));
        $this->assertSame($messages, \array_column($this->lines($run, 'log'), 'message'));
        $this->assertSame(\array_fill(0, \count($requests), null), $this->serviceInstanceIds($run));
    }

    /** @return iterable<string, array{string, int, string|null}> the case, its exit code, the error type on the point */
    public static function measuredRequests(): iterable
    {
        yield 'a request that logged a warning' => ['warning', 0, null];
        yield 'a request ended by an uncaught exception' => ['uncaught', 255, 'RuntimeException'];
    }

    /**
     * With OTEL_METRICS_EXPORTER=otlp a request served over HTTP sends a third request, last, after the finish-request
     * call and the two others: the duration its trace holds, measured once.
     */
    #[Test]
    #[DataProvider('measuredRequests')]
    public function aSampledRequestSendsItsMetricsLastWithTheDurationOfItsRoot(string $case, int $exit, ?string $errorType): void
    {
        $run = $this->runCase($case, $this->withMetrics());

        $this->assertSame($exit, $run['exit'], $run['stderr']);
        $this->assertSame(['stand-in', 'finish-request', 'logs', 'traces', 'metrics'], $this->events($run));
        $root = $this->root($this->spans($run));
        $this->assertSame('GET', $this->attributes($root)['http.request.method'] ?? null);
        $this->assertDurationOfTheRoot($run, $root);
        $this->assertSame($errorType, $this->attributes($root)['error.type'] ?? null);
        $this->assertSame([], $this->lines($run, 'log'), 'no failure of the package');
    }

    /** @return iterable<string, array{string, list<string>}> the case, the events of the request */
    public static function unsampledRequests(): iterable
    {
        yield 'a request that logged nothing' => ['nothing', ['stand-in', 'finish-request', 'metrics']];
        yield 'a request that logged a warning' => ['warning', ['stand-in', 'finish-request', 'logs', 'metrics']];
    }

    /** @param list<string> $events */
    #[Test]
    #[DataProvider('unsampledRequests')]
    public function anUnsampledRequestStillSendsItsMetrics(string $case, array $events): void
    {
        $run = $this->runCase($case, $this->withMetrics(['env' => ['OTEL_TRACES_SAMPLER' => 'always_off']]));

        $this->assertSame(0, $run['exit'], $run['stderr']);
        $this->assertSame($events, $this->events($run));
        $this->assertSame(['http.server.request.duration'], \array_column($this->metrics($run), 'name'));
        $this->assertServiceInstanceOnEveryResource($run);
        $this->assertSame([], $this->lines($run, 'log'));
    }

    /** @return iterable<string, array{array<string, mixed>, list<string>}> the options, the events */
    public static function bridgeMetricRuns(): iterable
    {
        yield 'a sampled request' => [['opentelemetry' => true, 'method' => 'GET', 'env' => self::METRICS], ['stand-in', 'finish-request', 'traces', 'metrics']];
        yield 'an unsampled request' => [['opentelemetry' => true, 'method' => 'GET', 'env' => [...self::METRICS, 'OTEL_TRACES_SAMPLER' => 'always_off']], ['stand-in', 'finish-request', 'metrics']];
    }

    /**
     * Through the OpenTelemetry bridge: a counter and a histogram created from Globals::meterProvider() leave with the
     * request's metrics, under the meter's scope and without its attributes; the up-down counter, the API's no-op, leaves nothing.
     *
     * @param array<string, mixed> $options
     * @param list<string> $events
     */
    #[Test]
    #[DataProvider('bridgeMetricRuns')]
    public function theBridgesMetersRecordIntoTheRequestsMetrics(array $options, array $events): void
    {
        $run = $this->runCase('bridge-metrics', $options);

        $this->assertSame(0, $run['exit'], $run['stderr']);
        $this->assertSame($events, $this->events($run));
        $scopes = $this->resourceGroup($this->request($run, 'metrics'), 'metrics')['scopeMetrics'];
        $this->assertIsArray($scopes);
        $this->assertSame([ResourceInfo::PACKAGE, 'acme/shop'], \array_column(\array_column($scopes, 'scope'), 'name'), 'the package\'s entry, then the meter\'s');
        $this->assertIsArray($scopes[1]);
        $this->assertSame(['name' => 'acme/shop', 'version' => '1.2.0'], $scopes[1]['scope']);
        $this->assertSame(['http.server.request.duration'], \array_column($this->scopeMetrics($run, 0), 'name'));
        $this->assertSame(['orders.placed', 'import.duration'], \array_column($this->scopeMetrics($run, 1), 'name'));
        $points = $this->metricPoints($run, 1);
        $this->assertSame(['payment.method' => 'card'], $this->attributes($points['orders.placed'][0]), 'no scope attribute');
        $this->assertSame([], $this->attributes($points['import.duration'][0]));
        $this->assertSame(['1', 4.5, ['0', '1', '0']], [$points['import.duration'][0]['count'], $points['import.duration'][0]['sum'], $points['import.duration'][0]['bucketCounts']]);
        $this->assertSame([], $this->lines($run, 'log'));
    }

    /**
     * A PHP script run from the command line has no method: no point of its own, so no metrics request and no line. Its
     * context is not wpcli, so the meter is built; the identity, which follows the metrics of HTTP requests, is off.
     */
    #[Test]
    public function aScriptRunFromTheCommandLineSendsNoMetricsOfItsOwn(): void
    {
        $run = $this->runCase('warning', ['env' => self::METRICS]);

        $this->assertSame(0, $run['exit'], $run['stderr']);
        $this->assertSame(['stand-in', 'finish-request', 'logs', 'traces'], $this->events($run));
        $this->assertSame([null, null], $this->serviceInstanceIds($run));
        $this->assertSame([], $this->lines($run, 'log'));
    }

    /**
     * @param Run $run
     * @param ?int $scope the index of a scopeMetrics entry; null for a body with the package's scope alone
     * @return array<string, list<array<string, mixed>>> each metric's points by name, in the order of the body
     */
    private function metricPoints(array $run, ?int $scope = null): array
    {
        $points = [];
        foreach ($scope === null ? $this->metrics($run) : $this->scopeMetrics($run, $scope) as $metric) {
            $data = $metric['sum'] ?? $metric['histogram'];
            $this->assertIsArray($data);
            $this->assertIsArray($data['dataPoints']);
            $this->assertIsString($metric['name']);
            /** @var list<array<string, mixed>> $list */
            $list = $data['dataPoints'];
            $points[$metric['name']] = $list;
        }

        return $points;
    }

    /** @return iterable<string, array{array<string, mixed>, list<string>, list<string>}> the options, the events, the metrics */
    public static function siteMetricRuns(): iterable
    {
        $site = ['orders.placed', 'import.duration', 'orders.shutdown'];
        yield 'a sampled request' => [['method' => 'GET', 'env' => self::METRICS], ['stand-in', 'finish-request', 'traces', 'metrics', 'late'], ['http.server.request.duration', ...$site]];
        yield 'an unsampled request' => [['method' => 'GET', 'env' => [...self::METRICS, 'OTEL_TRACES_SAMPLER' => 'always_off']], ['stand-in', 'finish-request', 'metrics', 'late'], ['http.server.request.duration', ...$site]];
        yield 'a script run from a shell' => [['env' => self::METRICS], ['stand-in', 'finish-request', 'traces', 'metrics', 'late'], $site];
    }

    /**
     * The site's counter and histogram leave in the metrics request, after the package's own metric, on an unsampled
     * request too and from a script; a measurement made in a shutdown function the request registered is sent, one made
     * after the final step is not.
     *
     * @param array<string, mixed> $options
     * @param list<string> $events
     * @param list<string> $names
     */
    #[Test]
    #[DataProvider('siteMetricRuns')]
    public function theSitesMetricsLeaveInTheMetricsRequestAfterThePackagesOwn(array $options, array $events, array $names): void
    {
        $run = $this->runCase('site-metrics', $options);

        $this->assertSame(0, $run['exit'], $run['stderr']);
        $this->assertSame($events, $this->events($run));
        $points = $this->metricPoints($run);
        $this->assertSame($names, \array_keys($points));
        $this->assertSame('2', $points['orders.placed'][0]['asInt']);
        $this->assertSame(['payment.method' => 'card'], $this->attributes($points['orders.placed'][0]));
        $this->assertSame(['1', 4.5, ['0', '1', '0']], [$points['import.duration'][0]['count'], $points['import.duration'][0]['sum'], $points['import.duration'][0]['bucketCounts']]);
        $this->assertSame('1', $points['orders.shutdown'][0]['asInt']);
        $this->assertSame([], $this->lines($run, 'log'));
    }

    /** A web request collects once: the failed metrics request is its one line, and no summary repeats it. */
    #[Test]
    public function aClientFailingOnTheMetricsRequestCostsTheMetricsOnly(): void
    {
        $run = $this->runCase('warning', $this->withMetrics(['fail' => 'metrics']));

        $this->assertSame(0, $run['exit'], $run['stderr']);
        $this->assertSame(['stand-in', 'finish-request', 'logs', 'traces', 'metrics', 'log'], $this->events($run));
        $logs = $this->lines($run, 'log');
        $this->assertSame('error', $logs[0]['level']);
        $this->assertStringMatchesFormat('[wp-observability] 1 data point(s) lost: OTLP export to ' . self::ENDPOINT . '/v1/metrics returned HTTP 400. 1 attempt in %d ms.', (string) $logs[0]['message']);
        $this->assertCount(1, $this->records($run), 'the logs request complete');
        $this->assertSame('shop', $this->root($this->spans($run))['name'], 'the traces request complete');
    }

    #[Test]
    public function aClientFailingOnEveryRequestLogsOneErrorPerSignalTheMetricsLast(): void
    {
        $run = $this->runCase('warning', $this->withMetrics(['fail' => 'all']));

        $this->assertSame(['stand-in', 'finish-request', 'logs', 'log', 'traces', 'log', 'metrics', 'log'], $this->events($run));
        $logs = $this->lines($run, 'log');
        $this->assertSame(['error', 'error', 'error'], \array_column($logs, 'level'));
        $this->assertStringStartsWith('[wp-observability] 1 log record(s) lost: ', (string) $logs[0]['message']);
        $this->assertStringStartsWith('[wp-observability] 1 span(s) lost: ', (string) $logs[1]['message']);
        $this->assertStringStartsWith('[wp-observability] 1 data point(s) lost: ', (string) $logs[2]['message']);
        $this->assertStringContainsString('/v1/metrics returned HTTP 400.', (string) $logs[2]['message']);
    }

    /**
     * The summaries with metrics on, in the case where every summary speaks: a failed metrics request alone is said by
     * its first line, which leaves its summary nothing to add in a request that collects once, so the metrics' loss here
     * is a resource that cannot be read (counted as lost, thrown to Rescue). The metric exporter's summary comes after the
     * spans', before Rescue's, which counts that throw.
     */
    #[Test]
    public function theMetricExportersSummaryFollowsTheSpansOne(): void
    {
        $run = $this->runCase('summaries', $this->withMetrics(['fail' => 'all', 'resource' => 'throw', 'env' => ['OTEL_BSP_MAX_EXPORT_BATCH_SIZE' => '1']]));

        $this->assertSame(0, $run['exit'], $run['stderr']);
        $this->assertSame(['log', 'stand-in', 'finish-request', 'logs', 'log', 'logs', 'logs', 'logs', 'traces', 'log', 'traces', 'traces', 'log', 'log', 'log', 'log', 'log'], $this->events($run), 'no metrics request: its resource could not be read');
        $this->assertSame([
            ['error', 'a failure the package contains'],
            ['error', '[wp-observability] 512 log record(s) lost: OTLP export to ' . self::ENDPOINT . '/v1/logs returned HTTP 400. 1 attempt in '],
            ['error', '[wp-observability] 1 span(s) lost: OTLP export to ' . self::ENDPOINT . '/v1/traces returned HTTP 400. 1 attempt in '],
            ['warning', '[wp-observability] 1 log record(s) past the limit of 2048 records or 4194304 bytes dropped in this request.'],
            ['warning', '[wp-observability] Log record export: 4 request(s) failed, 0 not attempted, 2048 log record(s) lost, 0 rejected by the receiver, 0 receiver message(s) without rejected log records.'],
            ['warning', '[wp-observability] Span export: 3 request(s) failed, 0 not attempted, 3 span(s) lost, 0 rejected by the receiver, 0 receiver message(s) without rejected spans.'],
            ['warning', '[wp-observability] Metric export: 0 request(s) failed, 1 data point(s) lost, 0 rejected by the receiver, 0 receiver message(s) without rejected data points.'],
            ['warning', '[wp-observability] 2 further failure(s) dropped in this request.'],
        ], \array_map(static function (array $line): array {
            $message = (string) $line['message'];
            $message = (string) \preg_replace('/(1 attempt in )\d+ ms\.$/', '$1', $message);

            return [$line['level'], \str_contains($message, 'a failure the package contains') ? 'a failure the package contains' : $message];
        }, $this->lines($run, 'log')));
    }

    /**
     * The client span of a traces body and the point of http.client.request.duration in the metrics body: one point
     * of count 1, the span's duration as its sum, the conventions' four attributes of a success.
     *
     * @param Run $run
     */
    private function assertCallMeasured(array $run, bool $hasSpan): void
    {
        $metrics = $this->metrics($run);
        $this->assertSame(['http.server.request.duration', 'http.client.request.duration'], \array_column($metrics, 'name'), 'the request\'s own metric first');
        $histogram = $metrics[1]['histogram'];
        $this->assertIsArray($histogram);
        $points = $histogram['dataPoints'];
        $this->assertIsArray($points);
        $this->assertCount(1, $points);
        $point = $points[0];
        $this->assertIsArray($point);
        $this->assertSame('1', $point['count']);
        $this->assertSame(['http.request.method' => 'GET', 'server.address' => 'api.example.org', 'server.port' => '443', 'http.response.status_code' => '200'], $this->attributes($point));
        $clients = \array_values(\array_filter($this->requests($run, 'traces') === [] ? [] : $this->spans($run), static fn (array $span): bool => $span['kind'] === 3));
        if (!$hasSpan) {
            $this->assertSame([], $clients);

            return;
        }
        $this->assertCount(1, $clients);
        $this->assertSame(((int) $clients[0]['endTimeUnixNano'] - (int) $clients[0]['startTimeUnixNano']) / 1e9, $point['sum'], 'the duration of the client span in the traces body');
    }

    /** @return iterable<string, array{string, list<string>}> the case, the events of the request */
    public static function requestsWithACall(): iterable
    {
        yield 'a request that logged nothing' => ['nothing', ['http', 'stand-in', 'finish-request', 'traces', 'metrics']];
        yield 'a request that logged a warning' => ['warning', ['http', 'stand-in', 'finish-request', 'logs', 'traces', 'metrics']];
    }

    /**
     * An outgoing call on an exported trace: its span in the traces request, its point in the metrics request after
     * the request's own, of the span's duration.
     *
     * @param list<string> $events
     */
    #[Test]
    #[DataProvider('requestsWithACall')]
    public function aSampledRequestSendsItsCallsPointAfterItsOwnWithTheDurationOfItsSpan(string $case, array $events): void
    {
        $run = $this->runCase($case, $this->withMetrics(['http' => 'request']));

        $this->assertSame(0, $run['exit'], $run['stderr']);
        $this->assertSame($events, $this->events($run));
        $this->assertCallMeasured($run, true);
        $this->assertSame([], $this->lines($run, 'log'));
    }

    #[Test]
    public function anUnsampledRequestSendsItsCallsPointWithoutATracesRequest(): void
    {
        $run = $this->runCase('nothing', $this->withMetrics(['http' => 'request', 'env' => ['OTEL_TRACES_SAMPLER' => 'always_off']]));

        $this->assertSame(0, $run['exit'], $run['stderr']);
        $this->assertSame(['http', 'stand-in', 'finish-request', 'metrics'], $this->events($run));
        $this->assertCallMeasured($run, false);
        $this->assertSame([], $this->lines($run, 'log'));
    }

    /** A call from a shutdown function a plugin registered, after the shutdown action, before the final step. */
    #[Test]
    public function aCallMadeAtShutdownBeforeTheFinalStepIsMeasured(): void
    {
        $run = $this->runCase('nothing', $this->withMetrics(['http' => 'shutdown']));

        $this->assertSame(0, $run['exit'], $run['stderr']);
        $this->assertSame(['stand-in', 'http', 'finish-request', 'traces', 'metrics'], $this->events($run));
        $this->assertCallMeasured($run, true);
    }

    /** A script run from a shell: the call's span on the exported trace, no point, so no metrics request. */
    #[Test]
    public function aScriptRunFromTheCommandLineSendsItsCallsSpanAndNoMetrics(): void
    {
        $run = $this->runCase('nothing', ['http' => 'request', 'env' => self::METRICS]);

        $this->assertSame(0, $run['exit'], $run['stderr']);
        $this->assertSame(['http', 'stand-in', 'finish-request', 'traces'], $this->events($run));
        $clients = \array_values(\array_filter($this->spans($run), static fn (array $span): bool => $span['kind'] === 3));
        $this->assertCount(1, $clients);
        $this->assertSame('api.example.org', $this->attributes($clients[0])['server.address'] ?? null);
        $this->assertSame([], $this->lines($run, 'log'));
    }

    /**
     * The summaries of theMetricExportersSummaryFollowsTheSpansOne with a call added: the same lines, its span one more
     * traces request and one more span lost, its point one more data point lost, and nothing else.
     */
    #[Test]
    public function aCallAddsItsSpanAndItsPointToTheSummariesAndNoLine(): void
    {
        $run = $this->runCase('summaries', $this->withMetrics(['fail' => 'all', 'resource' => 'throw', 'http' => 'request', 'env' => ['OTEL_BSP_MAX_EXPORT_BATCH_SIZE' => '1']]));

        $this->assertSame(0, $run['exit'], $run['stderr']);
        $this->assertSame(['http', 'log', 'stand-in', 'finish-request', 'logs', 'log', 'logs', 'logs', 'logs', 'traces', 'log', 'traces', 'traces', 'traces', 'log', 'log', 'log', 'log', 'log'], $this->events($run));
        $this->assertSame([
            ['error', 'a failure the package contains'],
            ['error', '[wp-observability] 512 log record(s) lost: OTLP export to ' . self::ENDPOINT . '/v1/logs returned HTTP 400. 1 attempt in '],
            ['error', '[wp-observability] 1 span(s) lost: OTLP export to ' . self::ENDPOINT . '/v1/traces returned HTTP 400. 1 attempt in '],
            ['warning', '[wp-observability] 1 log record(s) past the limit of 2048 records or 4194304 bytes dropped in this request.'],
            ['warning', '[wp-observability] Log record export: 4 request(s) failed, 0 not attempted, 2048 log record(s) lost, 0 rejected by the receiver, 0 receiver message(s) without rejected log records.'],
            ['warning', '[wp-observability] Span export: 4 request(s) failed, 0 not attempted, 4 span(s) lost, 0 rejected by the receiver, 0 receiver message(s) without rejected spans.'],
            ['warning', '[wp-observability] Metric export: 0 request(s) failed, 2 data point(s) lost, 0 rejected by the receiver, 0 receiver message(s) without rejected data points.'],
            ['warning', '[wp-observability] 2 further failure(s) dropped in this request.'],
        ], \array_map(static function (array $line): array {
            $message = (string) $line['message'];
            $message = (string) \preg_replace('/(1 attempt in )\d+ ms\.$/', '$1', $message);

            return [$line['level'], \str_contains($message, 'a failure the package contains') ? 'a failure the package contains' : $message];
        }, $this->lines($run, 'log')));
    }

    #[Test]
    public function anExitInALaterShutdownFunctionSendsNoMetrics(): void
    {
        $run = $this->runCase('exit-later', $this->withMetrics());

        $this->assertSame(3, $run['exit']);
        $this->assertSame(['stand-in'], $this->events($run));
    }

    #[Test]
    public function anOutOfMemoryRequestSendsItsMetricsWithinTheRaise(): void
    {
        $run = $this->runCase('memory', $this->withMetrics(), 'memory_limit=32M');

        $this->assertSame(255, $run['exit']);
        $this->assertSame(['stand-in', 'finish-request', 'logs', 'traces', 'metrics'], $this->events($run));
        $raised = (string) (37 * 1024 * 1024);
        $this->assertSame([$raised, $raised, $raised], \array_column($this->lines($run, 'request'), 'memory_limit'));
        foreach ($this->lines($run, 'request') as $request) {
            $this->assertLessThanOrEqual((int) $raised, $request['peak']);
        }
        $root = $this->root($this->spans($run));
        $this->assertSame('E_ERROR', $this->attributes($root)['error.type']);
        $this->assertDurationOfTheRoot($run, $root);
    }

    /**
     * @param Run $run
     * @return array<string, mixed> the one savequeries line: whether SAVEQUERIES is defined once WordPress would have loaded, and its value
     */
    private function saveQueries(array $run): array
    {
        $lines = $this->lines($run, 'savequeries');
        $this->assertCount(1, $lines);

        return ['defined' => $lines[0]['defined'], 'value' => $lines[0]['value']];
    }

    /**
     * @param Run $run
     * @return list<array<string, mixed>> the points of db.client.operation.duration in the metrics request
     */
    private function sqlPoints(array $run): array
    {
        $metrics = $this->metrics($run);
        $this->assertSame('db.client.operation.duration', $metrics[\count($metrics) - 1]['name'], 'the last metric of the body');
        $histogram = $metrics[\count($metrics) - 1]['histogram'];
        $this->assertIsArray($histogram);
        $points = $histogram['dataPoints'];
        $this->assertIsArray($points);
        /** @var list<array<string, mixed>> $points */
        return $points;
    }

    /**
     * @param Run $run
     * @return list<array<string, mixed>> the spans of the traces requests that carry db.system.name
     */
    private function sqlSpans(array $run): array
    {
        return \array_values(\array_filter($this->spans($run), fn (array $span): bool => isset($this->attributes($span)['db.system.name'])));
    }

    /** @param Run $run */
    private function assertCountsAddUpTo(int $queries, array $run): void
    {
        $this->assertSame($queries, \array_sum(\array_map(static fn (array $point): int => (int) $point['count'], $this->sqlPoints($run))));
    }

    /** @return iterable<string, array{array<string, mixed>, list<string>, bool}> the options, the events, whether the trace has SQL spans */
    public static function sqlMetricRequests(): iterable
    {
        yield 'unsampled' => [['env' => ['OTEL_TRACES_SAMPLER' => 'always_off']], ['savequeries', 'stand-in', 'finish-request', 'metrics'], false];
        yield 'sampled, not drawn for SQL' => [[], ['savequeries', 'stand-in', 'finish-request', 'traces', 'metrics'], false];
        yield 'sampled, drawn for SQL' => [['sql' => true], ['savequeries', 'stand-in', 'finish-request', 'traces', 'metrics'], true];
    }

    /**
     * With the switch, the boot really defines SAVEQUERIES in the process, and every query logged is counted in the
     * last metric of the body, after the request's own, whether the trace is exported or drawn for SQL or not; a span
     * only where the draw gave one, of the same duration as its point.
     *
     * @param array<string, mixed> $options
     * @param list<string> $events
     */
    #[Test]
    #[DataProvider('sqlMetricRequests')]
    public function everyQueryIsCountedInTheLastMetricWhateverTheDraw(array $options, array $events, bool $hasSpans): void
    {
        $run = $this->runCase('nothing', $this->withMetrics([...$options, 'sql-metrics' => true, 'queries' => 30]));

        $this->assertSame(0, $run['exit'], $run['stderr']);
        $this->assertSame($events, $this->events($run));
        $this->assertSame(['defined' => true, 'value' => true], $this->saveQueries($run));
        $this->assertSame(['http.server.request.duration', 'db.client.operation.duration'], \array_column($this->metrics($run), 'name'));
        $points = $this->sqlPoints($run);
        $this->assertCount(20, $points, 'twenty tables');
        $this->assertCountsAddUpTo(30, $run);
        $this->assertSame(['db.system.name' => 'other_sql', 'db.query.summary' => 'SELECT wpobs_0', 'db.operation.name' => 'SELECT', 'db.collection.name' => 'wpobs_0'], $this->attributes($points[0]));
        $spans = $this->requests($run, 'traces') === [] ? [] : $this->sqlSpans($run);
        $this->assertCount($hasSpans ? 30 : 0, $spans);
        if ($hasSpans) {
            $durations = [];
            foreach ($spans as $span) {
                $durations[(string) $span['name']] = ((int) $span['endTimeUnixNano'] - (int) $span['startTimeUnixNano']) / 1e9;
            }
            $this->assertSame((float) $durations['SELECT wpobs_19'], $points[19]['sum'], 'one query on that table: its span\'s duration');
        }
        $this->assertSame([], $this->lines($run, 'log'));
    }

    #[Test]
    public function anOutgoingCallPutsItsHistogramBetweenTheRequestsOwnAndTheSqlOne(): void
    {
        $run = $this->runCase('nothing', $this->withMetrics(['sql-metrics' => true, 'queries' => 3, 'http' => 'request', 'env' => ['OTEL_TRACES_SAMPLER' => 'always_off']]));

        $this->assertSame(0, $run['exit'], $run['stderr']);
        $this->assertSame(['http.server.request.duration', 'http.client.request.duration', 'db.client.operation.duration'], \array_column($this->metrics($run), 'name'));
        $this->assertCountsAddUpTo(3, $run);
        $this->assertSame([], $this->lines($run, 'log'));
    }

    /** A script run from a shell: no metric consumer, so the switch arms nothing, and no metrics request leaves. */
    #[Test]
    public function aScriptRunFromTheCommandLineArmsNothingForTheSwitch(): void
    {
        $run = $this->runCase('nothing', ['env' => self::METRICS, 'sql-metrics' => true, 'queries' => 3]);

        $this->assertSame(0, $run['exit'], $run['stderr']);
        $this->assertSame(['savequeries', 'stand-in', 'finish-request', 'traces'], $this->events($run));
        $this->assertSame(['defined' => false, 'value' => null], $this->saveQueries($run));
        $this->assertSame([], $this->sqlSpans($run));
        $this->assertSame([], $this->lines($run, 'log'));
    }

    /**
     * SAVEQUERIES defined as false before the boot, as a define() written above it in wp-config.php: the line once, at
     * the boot, no SQL metric, the request's own metric sent.
     */
    #[Test]
    public function aSaveQueriesDefinedFalseBeforeTheBootIsSaidOnceAndSendsNoSqlMetric(): void
    {
        // No query logged: core logs none under a false SAVEQUERIES.
        $run = $this->runCase('nothing', $this->withMetrics(['sql-metrics' => true, 'no-savequeries' => true, 'queries' => 0, 'env' => ['OTEL_TRACES_SAMPLER' => 'always_off']]));

        $this->assertSame(0, $run['exit'], $run['stderr']);
        $this->assertSame(['log', 'savequeries', 'stand-in', 'finish-request', 'metrics'], $this->events($run));
        $this->assertSame(['defined' => true, 'value' => false], $this->saveQueries($run));
        $this->assertSame([['warning', '[wp-observability] Bootstrap::withSqlQueriesMetrics() is ignored: SAVEQUERIES is defined as false, so WordPress logs no query and db.client.operation.duration is not sent.']], \array_map(static fn (array $line): array => [$line['level'], $line['message']], $this->lines($run, 'log')));
        $this->assertSame(['http.server.request.duration'], \array_column($this->metrics($run), 'name'));
    }

    /** The switch without metrics asked for: nothing armed for it, nothing said, nothing else. */
    #[Test]
    public function theSwitchWithoutMetricsArmsNothingAndSaysNothing(): void
    {
        $run = $this->runCase('nothing', ['method' => 'GET', 'sql-metrics' => true, 'queries' => 3]);

        $this->assertSame(0, $run['exit'], $run['stderr']);
        $this->assertSame(['savequeries', 'stand-in', 'finish-request', 'traces'], $this->events($run));
        $this->assertSame([], $this->lines($run, 'log'));
        $this->assertSame(['defined' => false, 'value' => null], $this->saveQueries($run));
    }

    /**
     * The package keeps nothing per query: 200,000 queries of twenty shapes, under a memory limit that 100 bytes kept
     * per query (20 MB) would break, end in one metrics body whose counts add up to them.
     */
    #[Test]
    public function aRequestOfTwoHundredThousandQueriesKeepsNothingPerQuery(): void
    {
        $run = $this->runCase('nothing', $this->withMetrics(['sql-metrics' => true, 'queries' => 200_000, 'env' => ['OTEL_TRACES_SAMPLER' => 'always_off']]), 'memory_limit=16M');

        $this->assertSame(0, $run['exit'], $run['stderr']);
        $this->assertSame(['savequeries', 'stand-in', 'finish-request', 'metrics'], $this->events($run));
        $this->assertCount(20, $this->sqlPoints($run));
        $this->assertCountsAddUpTo(200_000, $run);
    }

    /**
     * @param Run $run
     * @return list<string> the signal of each entry the spool was given, in order
     */
    private function pushes(array $run): array
    {
        return \array_map(static fn (array $line): string => (string) $line['signal'], $this->lines($run, 'push'));
    }

    /** @return iterable<string, array{string, array<string, mixed>, list<string>, int, list<string>}> the case, the options, PHP's settings, the exit code, the signals written */
    public static function spoolingRequests(): iterable
    {
        $options = ['spool' => 'print', 'method' => 'GET', 'env' => self::METRICS];

        yield 'a request that logged' => ['warning', $options, [], 0, ['logs', 'traces', 'metrics']];
        yield 'an unsampled request' => ['warning', [...$options, 'env' => [...self::METRICS, 'OTEL_TRACES_SAMPLER' => 'always_off']], [], 0, ['logs', 'metrics']];
        yield 'an uncaught exception' => ['uncaught', $options, [], 255, ['logs', 'traces', 'metrics']];
        yield 'out of memory' => ['memory', $options, ['memory_limit=32M'], 255, ['logs', 'traces', 'metrics']];
    }

    /**
     * A request served over HTTP with a spool writes its three signals in the final step's order, after the response
     * was handed over, and makes no network call, a fatal error and an out-of-memory request included: the final step
     * runs as without a spool, appends in place of the requests.
     *
     * @param array<string, mixed> $options
     * @param list<string> $settings
     * @param list<string> $signals
     */
    #[Test]
    #[DataProvider('spoolingRequests')]
    public function aRequestThatSpoolsWritesItsSignalsInOrderAndSendsNothing(string $case, array $options, array $settings, int $exit, array $signals): void
    {
        $run = $this->runCase($case, $options, ...$settings);

        $this->assertSame($exit, $run['exit'], $run['stderr']);
        $this->assertSame(['stand-in', 'finish-request', ...\array_fill(0, \count($signals), 'push')], $this->events($run));
        $this->assertSame($signals, $this->pushes($run));
        $this->assertSame([], $this->lines($run, 'request'), 'no network call');
        $logs = $this->lines($run, 'push')[0]['body'];
        $this->assertIsArray($logs);
        $this->assertSame(['wp.context' => 'front'], \array_intersect_key($this->attributes($logs['resourceLogs'][0]['scopeLogs'][0]['logRecords'][0]), ['wp.context' => true]), 'a whole request, the request\'s attributes read in the final step');
        $this->assertSame([], $this->lines($run, 'log'));
    }

    /** A request whose spool takes nothing: one line per signal in the exporters' words, after the summaries' order. */
    #[Test]
    public function aSpoolThatRefusesEveryEntryIsToldOncePerSignal(): void
    {
        $run = $this->runCase('summaries', ['spool' => 'throw', 'method' => 'GET', 'env' => [...self::METRICS, 'OTEL_BSP_MAX_EXPORT_BATCH_SIZE' => '1']]);

        $this->assertSame(0, $run['exit'], $run['stderr']);
        $this->assertSame([], $this->lines($run, 'request'), 'nothing sent instead');
        $this->assertSame([
            ['error', 'a failure the package contains'],
            ['error', '[wp-observability] 2048 log record(s) lost, 1536 of them in 3 request(s) not attempted after this one: the spool did not take the entry: Cannot write /spool/logs.jsonl: No space left on device'],
            ['error', '[wp-observability] 3 span(s) lost, 2 of them in 2 request(s) not attempted after this one: the spool did not take the entry: Cannot write /spool/traces.jsonl: No space left on device'],
            ['error', '[wp-observability] 1 data point(s) lost: the spool did not take the entry: Cannot write /spool/metrics.jsonl: No space left on device'],
            ['warning', '[wp-observability] 1 log record(s) past the limit of 2048 records or 4194304 bytes dropped in this request.'],
            ['warning', '[wp-observability] 1 further failure(s) dropped in this request.'],
        ], \array_map(static function (array $line): array {
            $message = (string) $line['message'];

            return [$line['level'], \str_contains($message, 'a failure the package contains') ? 'a failure the package contains' : $message];
        }, $this->lines($run, 'log')));
    }

    /** A script run from a shell, no method on its root: it sends directly whatever the spool. */
    #[Test]
    public function aScriptRunFromAShellSendsDirectlyWithASpool(): void
    {
        $run = $this->runCase('warning', ['spool' => 'print']);

        $this->assertSame(0, $run['exit'], $run['stderr']);
        $this->assertSame(['stand-in', 'finish-request', 'logs', 'traces'], $this->events($run));
    }
}
