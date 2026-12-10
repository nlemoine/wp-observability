<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Http;

use n5s\WpObservability\Tests\Support\Receiver;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

/**
 * The harness's own rules: a value that is not a list of known flags is refused, by a web request and under WP-CLI,
 * and each known flag is accepted; the metrics flag writes the request's trace id on the resource, the instance flag
 * turns the per-process identity on and no-instance off, and either metrics or instance names the process in
 * X-Wpobs-Pid; the http-unreachable flag makes one call that fails, after the http flag's; under metrics or sql-metrics
 * X-Wpobs-Savequeries says what SAVEQUERIES is, sql-metrics with metrics defining it and no-savequeries defining it as
 * false; the sql-error flag runs one query that fails; the site-metrics flag is accepted, on the web and under WP-CLI; a
 * web request for
 * another host than the loopback is refused; loginUser() opens an administrator's session; the receiver files a body
 * without a trace id under its `wpobs.trace_id` attribute, answers what a test queued, once each, to the right trace and
 * signal, then the default, stores the status it answered, and stores a gzip body decoded; restart() leaves the
 * Collector reachable where it now listens; waitForLoggerLines() takes the lines a case made the package log; the spool
 * flags are accepted, on the web and under WP-CLI, and drain() runs a server's drain until what it waits for arrives,
 * the command draining the Redis spool for both servers.
 *
 * @phpstan-import-type StoredRequest from Receiver
 */
final class WebTestCaseTest extends WebTestCase
{
    /** The flags that give the boot a spool. */
    private const array SPOOL_FLAGS = ['spool', 'spool-unwritable', 'spool-redis', 'spool-redis-unreachable'];

    /** service.instance.id as withServiceInstance() writes it: a UUID of version 5, lowercase. */
    private const string UUID_V5 = '/^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

    /**
     * One case per refused value and server: the flags sent, then the name the refusal gives.
     *
     * @return iterable<string, array{string, list<string>, string}>
     */
    public static function refusedFlags(): iterable
    {
        $values = [
            'an unknown flag' => [['warning', 'wpobs-unknown'], 'wpobs-unknown'],
            // PHP's empty('0') is true: a value array_filter() would drop.
            'a zero' => [['0'], '0'],
            'an empty item' => [['warning', ''], '""'],
        ];
        foreach (self::servers() as $label => [$server]) {
            foreach ($values as $value => $case) {
                yield $label . ', ' . $value => [$server, ...$case];
            }
        }
    }

    /** @param list<string> $flags */
    #[Test]
    #[DataProvider('refusedFlags')]
    public function anUnknownFlagIsRefusedWithItsName(string $server, array $flags, string $name): void
    {
        $response = $this->request($server, 'GET', '/', $flags);

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('Unknown flag: ' . $name . "\n", (string) $response->getBody(), 'a typo cannot pass as a test of nothing');
    }

    #[Test]
    public function anUnknownFlagMakesAWpCliCommandFailWithItsName(): void
    {
        [$exitCode, $output, $errors] = self::getCompose()->exec('wpcli', ['wp', 'option', 'get', 'blogname'], ['WPOBS_FLAGS' => 'warning,wpobs-unknown']);

        $this->assertSame(1, $exitCode);
        $this->assertSame('', $output);
        $this->assertSame("Unknown flag: wpobs-unknown\n", $errors);
    }

    /** The site's home comes from the Host header: another name would get it, and the administrator's login. */
    #[Test]
    #[DataProvider('servers')]
    public function aRequestForAnotherHostIsRefused(string $server): void
    {
        $response = $this->request($server, 'GET', '/wp-login.php', headers: ['Host' => 'wpobs.example']);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame("Unknown host\n", (string) $response->getBody());
        $this->assertSame([], $response->getHeader('Server-Timing'), 'refused before the boot');
    }

    #[Test]
    #[DataProvider('servers')]
    public function theSessionOfLoginUserIsAnAdministrators(string $server): void
    {
        $response = $this->request($server, 'GET', '/wp-admin/', headers: ['Cookie' => $this->loginUser($server)]);

        $this->assertSame(200, $response->getStatusCode());
        // The Plugins menu: shown to a user who can activate plugins only.
        $this->assertStringContainsString('id="menu-plugins"', (string) $response->getBody());
    }

    /**
     * The flags of the export's own cases, one case per flag and server.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function exportFlags(): iterable
    {
        foreach (self::servers() as $label => [$server]) {
            foreach (['gzip', 'batches', 'timeout', 'unreachable'] as $flag) {
                yield $label . ', ' . $flag => [$server, $flag];
            }
        }
    }

    /** Accepted, not acted on: no-package boots nothing, so the flag's variable reaches no export here. */
    #[Test]
    #[DataProvider('exportFlags')]
    public function anExportFlagIsAccepted(string $server, string $flag): void
    {
        $response = $this->request($server, 'GET', '/', [$flag, 'no-package']);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
    }

    /**
     * The metrics flag alone, beside another flag and beside the instance flag, one case per server: the flags, then the
     * signals whose resource must carry the attribute.
     *
     * @return iterable<string, array{string, list<string>, list<'traces'|'logs'|'metrics'>}>
     */
    public static function metricsFlags(): iterable
    {
        foreach (self::servers() as $label => [$server]) {
            yield $label . ', alone' => [$server, ['metrics'], ['traces', 'metrics']];
            yield $label . ', with warning' => [$server, ['metrics', 'warning'], ['logs', 'traces', 'metrics']];
            yield $label . ', with instance' => [$server, ['metrics', 'instance'], ['traces', 'metrics']];
        }
    }

    /**
     * The resource is shared by every signal: the request's own trace id is on each request's, the metrics request's
     * included, which the receiver files under it.
     *
     * @param list<string>                      $flags
     * @param list<'traces'|'logs'|'metrics'>   $signals
     */
    #[Test]
    #[DataProvider('metricsFlags')]
    public function theMetricsFlagWritesTheRequestsTraceIdOnTheResource(string $server, array $flags, array $signals): void
    {
        $parent = self::createSpanContext();

        $response = $this->request($server, 'GET', '/', $flags, $parent);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertMatchesRegularExpression('/^[1-9]\d*$/', $response->getHeaderLine('X-Wpobs-Pid'), 'the process, whose identity metrics turn on');
        $requests = $this->waitFor($parent, static fn (array $requests): bool => \array_filter(
            $signals,
            static fn (string $signal): bool => \array_filter(self::filter($requests, $signal), static fn (array $request): bool => $request['answered_at'] !== null) === [],
        ) === []);
        foreach ($signals as $signal) {
            $this->assertSame($parent->traceId->toString(), $this->getResourceAttribute($requests, $signal, 'wpobs.trace_id'), 'the ' . $signal . ' resource');
        }
    }

    #[Test]
    public function theMetricsFlagWritesTheRunsTraceIdOnTheResourceUnderWpCli(): void
    {
        $parent = self::createSpanContext();

        [$exitCode, $output, $errors] = self::getCompose()->exec('wpcli', ['wp', 'option', 'get', 'blogname'], ['WPOBS_FLAGS' => 'metrics', 'TRACEPARENT' => $parent->toTraceparent()]);

        $this->assertSame([0, "wpobs-http\n", ''], [$exitCode, $output, $errors]);
        $requests = $this->waitFor($parent);
        $this->assertSame($parent->traceId->toString(), $this->getResourceAttribute($requests, 'traces', 'wpobs.trace_id'));
    }

    /**
     * The instance flag alone and with metrics, one case per server.
     *
     * @return iterable<string, array{string, list<string>}>
     */
    public static function instanceFlags(): iterable
    {
        foreach (self::servers() as $label => [$server]) {
            yield $label . ', alone' => [$server, ['instance']];
            yield $label . ', with metrics' => [$server, ['instance', 'metrics']];
        }
    }

    /**
     * The flag turns withServiceInstance() on, and the response names the PHP process that served it.
     *
     * @param list<string> $flags
     */
    #[Test]
    #[DataProvider('instanceFlags')]
    public function theInstanceFlagGivesTheResourceAnIdentityAndTheResponseItsProcess(string $server, array $flags): void
    {
        $parent = self::createSpanContext();

        $response = $this->request($server, 'GET', '/', $flags, $parent);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertMatchesRegularExpression('/^[1-9]\d*$/', $response->getHeaderLine('X-Wpobs-Pid'));
        $this->assertMatchesRegularExpression(self::UUID_V5, (string) $this->getResourceAttribute($this->waitFor($parent), 'traces', 'service.instance.id'));
    }

    /**
     * Every kind of response carries the process id: the header is sent before WordPress loads, so a page-cache hit, a
     * fatal error's page and a request that boots no package carry it too; without the flag, none does.
     *
     * @return iterable<string, array{string, string, list<string>, int}>
     */
    public static function responsesWithAProcess(): iterable
    {
        foreach (self::servers() as $label => [$server]) {
            yield $label . ', a 404' => [$server, '/wpobs-nothing-here/', [], 404];
            yield $label . ', a fatal error' => [$server, '/', ['fatal'], 500];
            yield $label . ', a page-cache hit' => [$server, '/?wpobs-pid=' . \bin2hex(\random_bytes(8)), ['cache'], 200];
            yield $label . ', without the package' => [$server, '/', ['no-package'], 200];
        }
    }

    /** @param list<string> $flags */
    #[Test]
    #[DataProvider('responsesWithAProcess')]
    public function everyKindOfResponseNamesItsProcessUnderTheInstanceFlag(string $server, string $uri, array $flags, int $status): void
    {
        // A page-cache hit is the second request for its URI.
        $responses = \in_array('cache', $flags, true) ? [$this->request($server, 'GET', $uri, $flags), $this->request($server, 'GET', $uri, ['instance', ...$flags])] : [$this->request($server, 'GET', $uri, ['instance', ...$flags])];
        $response = $responses[\count($responses) - 1];
        $without = $this->request($server, 'GET', $uri, $flags);

        $this->assertSame($status, $response->getStatusCode());
        if (\in_array('cache', $flags, true)) {
            $this->assertSame(['hit'], $response->getHeader('X-Wpobs-Cache'));
        }
        $this->assertMatchesRegularExpression('/^[1-9]\d*$/', $response->getHeaderLine('X-Wpobs-Pid'));
        $this->assertSame([], $without->getHeader('X-Wpobs-Pid'), 'without the flag');
    }

    /** withServiceInstance(false): none of the three requests carries an identity. */
    #[Test]
    #[DataProvider('servers')]
    public function theNoInstanceFlagTurnsTheIdentityOff(string $server): void
    {
        $parent = self::createSpanContext();

        $response = $this->request($server, 'GET', '/', ['metrics', 'no-instance', 'warning'], $parent);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $requests = $this->waitFor($parent, static fn (array $requests): bool => \array_filter(self::filter($requests, 'metrics'), static fn (array $request): bool => $request['answered_at'] !== null) !== []);
        foreach (['logs', 'traces', 'metrics'] as $signal) {
            $this->assertNull($this->getResourceAttribute($requests, $signal, 'service.instance.id'), $signal);
        }
    }

    /** host.name is the name of the container that served the request, on the three signals, without a flag. */
    #[Test]
    #[DataProvider('servers')]
    public function theHostsNameIsOnEverySignalsResource(string $server): void
    {
        $parent = self::createSpanContext();

        $response = $this->request($server, 'GET', '/', ['metrics', 'warning'], $parent);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $requests = $this->waitFor($parent, static fn (array $requests): bool => \array_filter(self::filter($requests, 'metrics'), static fn (array $request): bool => $request['answered_at'] !== null) !== []);
        $host = $this->getHostName($server);
        $this->assertNotSame('', $host);
        foreach (['logs', 'traces', 'metrics'] as $signal) {
            $this->assertSame($host, $this->getResourceAttribute($requests, $signal, 'host.name'), $signal);
        }
    }

    /** withHostName(false): none of the three requests names its host. */
    #[Test]
    #[DataProvider('servers')]
    public function theNoHostFlagTurnsTheHostsNameOff(string $server): void
    {
        $parent = self::createSpanContext();

        $response = $this->request($server, 'GET', '/', ['metrics', 'no-host', 'warning'], $parent);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $requests = $this->waitFor($parent, static fn (array $requests): bool => \array_filter(self::filter($requests, 'metrics'), static fn (array $request): bool => $request['answered_at'] !== null) !== []);
        foreach (['logs', 'traces', 'metrics'] as $signal) {
            $this->assertNull($this->getResourceAttribute($requests, $signal, 'host.name'), $signal);
        }
    }

    #[Test]
    public function theInstanceFlagIsAcceptedAloneAndWithMetricsUnderWpCli(): void
    {
        foreach (['instance', 'instance,metrics'] as $flags) {
            $parent = self::createSpanContext();

            [$exitCode, $output, $errors] = self::getCompose()->exec('wpcli', ['wp', 'option', 'get', 'blogname'], ['WPOBS_FLAGS' => $flags, 'TRACEPARENT' => $parent->toTraceparent()]);

            $this->assertSame([0, "wpobs-http\n", ''], [$exitCode, $output, $errors], $flags);
            $this->assertMatchesRegularExpression(self::UUID_V5, (string) $this->getResourceAttribute($this->waitFor($parent), 'traces', 'service.instance.id'), $flags);
        }
    }

    /**
     * The http-unreachable flag alone and beside http, one case per server: the flags, then each call's port and
     * error.type, in the order the calls started.
     *
     * @return iterable<string, array{string, list<string>, list<array{int, ?string}>}>
     */
    public static function unreachableFlags(): iterable
    {
        foreach (self::servers() as $label => [$server]) {
            yield $label . ', alone' => [$server, ['http-unreachable'], [[4319, 'http_request_failed']]];
            yield $label . ', with http' => [$server, ['http', 'http-unreachable'], [[4318, null], [4319, 'http_request_failed']]];
        }
    }

    /**
     * The flag makes one call to the receiver's port 4319, where nothing listens: a refused connection, after the http
     * flag's call when both are given, and nothing logged (the end-of-class check).
     *
     * @param list<string>               $flags
     * @param list<array{int, ?string}>  $calls
     */
    #[Test]
    #[DataProvider('unreachableFlags')]
    public function theHttpUnreachableFlagMakesOneCallThatFails(string $server, array $flags, array $calls): void
    {
        $parent = self::createSpanContext();

        $response = $this->request($server, 'GET', '/', $flags, $parent);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame($calls, $this->getCalls($this->waitFor($parent)));
    }

    #[Test]
    public function theHttpUnreachableFlagIsAcceptedAloneAndWithHttpUnderWpCli(): void
    {
        foreach (['http-unreachable' => [[4319, 'http_request_failed']], 'http,http-unreachable' => [[4318, null], [4319, 'http_request_failed']]] as $flags => $calls) {
            $parent = self::createSpanContext();

            [$exitCode, $output, $errors] = self::getCompose()->exec('wpcli', ['wp', 'option', 'get', 'blogname'], ['WPOBS_FLAGS' => $flags, 'TRACEPARENT' => $parent->toTraceparent()]);

            $this->assertSame([0, "wpobs-http\n", ''], [$exitCode, $output, $errors], $flags);
            $this->assertSame($calls, $this->getCalls($this->waitFor($parent)), $flags);
        }
    }

    /**
     * What X-Wpobs-Savequeries says, one case per set of flags and server: the flags, then the header's lines, none
     * without metrics or sql-metrics. no-package boots nothing, so sql-metrics is accepted there and defines nothing.
     *
     * @return iterable<string, array{string, list<string>, list<string>}>
     */
    public static function savequeriesFlags(): iterable
    {
        $cases = [
            'metrics' => [['metrics'], ['undefined']],
            'metrics and sql-metrics' => [['metrics', 'sql-metrics'], ['true']],
            'metrics and no-savequeries' => [['metrics', 'no-savequeries'], ['false']],
            'sql-metrics without the package' => [['sql-metrics', 'no-package'], ['undefined']],
            'the three together without the package' => [['metrics', 'sql-metrics', 'sql-error', 'no-savequeries', 'no-package'], ['false']],
            'neither metrics nor sql-metrics' => [['sql'], []],
        ];
        foreach (self::servers() as $label => [$server]) {
            foreach ($cases as $case => [$flags, $lines]) {
                yield $label . ', ' . $case => [$server, $flags, $lines];
            }
        }
    }

    /**
     * Under metrics or sql-metrics the response says whether SAVEQUERIES is defined once WordPress loaded, and its
     * value; no-savequeries defines it as false above the boot call, sql-metrics with metrics defines it. Nothing
     * logged (the end-of-class check): sql-metrics without a meter is said only by a package that booted.
     *
     * @param list<string> $flags
     * @param list<string> $lines
     */
    #[Test]
    #[DataProvider('savequeriesFlags')]
    public function theSavequeriesHeaderSaysWhatTheRequestDefined(string $server, array $flags, array $lines): void
    {
        $response = $this->request($server, 'GET', '/', $flags);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame($lines, $response->getHeader('X-Wpobs-Savequeries'));
    }

    /** The sql-error flag runs one query on a table that does not exist: one SQL span fails, with MySQL's 1146. */
    #[Test]
    #[DataProvider('servers')]
    public function theSqlErrorFlagRunsOneQueryThatFails(string $server): void
    {
        $parent = self::createSpanContext();

        $response = $this->request($server, 'GET', '/', ['sql', 'sql-error'], $parent);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame([['SELECT wpobs_missing', '1146']], $this->getFailedQueries($this->waitFor($parent)));
    }

    /**
     * The three flags under WP-CLI, alone and together: accepted, the run unchanged. sql-error's query fails under the
     * SQL draw; with no-savequeries WordPress logs no query, so the draw has none to record.
     */
    #[Test]
    public function theSqlFlagsAreAcceptedAloneAndTogetherUnderWpCli(): void
    {
        $cases = [
            'sql-metrics' => [],
            'no-savequeries' => [],
            'sql,sql-error' => [['SELECT wpobs_missing', '1146']],
            'sql,sql-error,sql-metrics,no-savequeries' => [],
        ];
        foreach ($cases as $flags => $queries) {
            $parent = self::createSpanContext();

            [$exitCode, $output, $errors] = self::getCompose()->exec('wpcli', ['wp', 'option', 'get', 'blogname'], ['WPOBS_FLAGS' => $flags, 'TRACEPARENT' => $parent->toTraceparent()]);

            $this->assertSame([0, "wpobs-http\n", ''], [$exitCode, $output, $errors], $flags);
            $this->assertSame($queries, $this->getFailedQueries($this->waitFor($parent)), $flags);
        }
    }

    /** Accepted without the package: the site's meter is inert, nothing is sent and nothing logged. */
    #[Test]
    #[DataProvider('servers')]
    public function theSiteMetricsFlagIsAcceptedWithoutThePackage(string $server): void
    {
        $response = $this->request($server, 'GET', '/', ['site-metrics', 'no-package']);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
    }

    #[Test]
    public function theSiteMetricsFlagIsAcceptedUnderWpCli(): void
    {
        $parent = self::createSpanContext();

        [$exitCode, $output, $errors] = self::getCompose()->exec('wpcli', ['wp', 'option', 'get', 'blogname'], ['WPOBS_FLAGS' => 'site-metrics', 'TRACEPARENT' => $parent->toTraceparent()]);

        $this->assertSame([0, "wpobs-http\n", ''], [$exitCode, $output, $errors]);
        $this->assertSame(['traces'], \array_column($this->waitFor($parent), 'signal'), 'metrics off: nothing more');
    }

    #[Test]
    public function aBodyWithoutATraceIdIsFiledUnderItsTraceIdAttribute(): void
    {
        $traceId = self::createSpanContext()->traceId->toString();

        $response = $this->export('metrics', \strtoupper($traceId));

        $this->assertSame(200, $response->getStatusCode());
        $requests = $this->receiver->getRequests($traceId);
        $this->assertCount(1, $requests);
        $this->assertSame([$traceId], $requests[0]['trace_ids'], 'lowercased, as the trace ids of a body');
        $this->assertSame(\json_decode($this->createBody('metrics', \strtoupper($traceId)), true), $requests[0]['body']);
    }

    #[Test]
    public function aBodyFiledUnderItsAttributeIsHeldByAHoldOnThatTrace(): void
    {
        $parent = self::createSpanContext();
        $traceId = $parent->traceId->toString();
        $this->receiver->hold($traceId);

        $this->exportAsync('metrics', $this->createBody('metrics', $traceId));

        $requests = $this->waitFor($parent, static fn (array $requests): bool => self::filter($requests, 'metrics') !== []);
        $this->assertNull($requests[0]['answered_at'], 'stored, its answer held');
        $this->receiver->release($traceId);
        $requests = $this->waitFor($parent, static fn (array $requests): bool => \array_filter(self::filter($requests, 'metrics'), static fn (array $request): bool => $request['answered_at'] !== null) !== []);
        $this->assertSame([200], \array_column($requests, 'status'), 'answered once released');
    }

    #[Test]
    public function aBodyFiledUnderItsAttributeIsGivenTheAnswerQueuedForItsTraceAndSignal(): void
    {
        $traceId = self::createSpanContext()->traceId->toString();
        $this->receiver->addResponse($traceId, 'traces', new Response(400));
        $this->receiver->addResponse($traceId, 'metrics', new Response(503, [], '{"message":"down"}'));

        $first = $this->export('metrics', $traceId);
        $second = $this->export('metrics', $traceId);

        $this->assertSame([503, '{"message":"down"}'], [$first->getStatusCode(), (string) $first->getBody()]);
        $this->assertSame([200, '{}'], [$second->getStatusCode(), (string) $second->getBody()], 'the queue is empty; the traces answer is not given');
        $this->assertSame([503, 200], \array_column($this->receiver->getRequests($traceId), 'status'));
    }

    #[Test]
    public function aBodyWithNeitherATraceIdNorTheAttributeCarriesNone(): void
    {
        $marker = \bin2hex(\random_bytes(8));
        $body = (string) \json_encode(['resourceMetrics' => [['resource' => ['attributes' => [['key' => 'service.name', 'value' => ['stringValue' => $marker]]]]]]]);

        $this->assertSame(200, $this->export('metrics', '', $body)->getStatusCode());

        $marked = \array_values(\array_filter($this->getRequestsWithoutTraceId(), static fn (array $request): bool => \str_contains((string) \json_encode($request['body']), $marker)));
        $this->assertCount(1, $marked);
        $this->assertSame([], $marked[0]['trace_ids']);
    }

    /** The attribute is read only where no "traceId" key is: a span's trace id wins over it. */
    #[Test]
    public function aTracesBodyIsFiledUnderItsTraceIdsOnly(): void
    {
        $traceId = self::createSpanContext()->traceId->toString();
        $other = self::createSpanContext()->traceId->toString();
        $resourceSpans = [
            'resource' => ['attributes' => [['key' => 'wpobs.trace_id', 'value' => ['stringValue' => $other]]]],
            'scopeSpans' => [['spans' => [['traceId' => $traceId]]]],
        ];
        $body = (string) \json_encode(['resourceSpans' => [$resourceSpans]]);

        $this->assertSame(200, $this->export('traces', $traceId, $body)->getStatusCode());

        $this->assertSame([[$traceId]], \array_column($this->receiver->getRequests($traceId), 'trace_ids'));
        $this->assertSame([], $this->receiver->getRequests($other));
    }

    #[Test]
    public function aQueuedResponseIsGivenOnceInOrderToItsTraceAndSignalThenTheDefault(): void
    {
        $traceId = self::createSpanContext()->traceId->toString();
        $other = self::createSpanContext()->traceId->toString();
        $this->receiver->addResponse($traceId, 'logs', new Response(503));
        $this->receiver->addResponse($traceId, 'logs', new Response(429, ['Retry-After' => '3600'], '{"message":"slow down"}'));

        $otherTrace = $this->export('logs', $other);
        $otherSignal = $this->export('traces', $traceId);
        $first = $this->export('logs', $traceId);
        $second = $this->export('logs', $traceId);
        $third = $this->export('logs', $traceId);

        $this->assertSame([200, '{}'], [$otherTrace->getStatusCode(), (string) $otherTrace->getBody()], 'another trace');
        $this->assertSame([200, '{}'], [$otherSignal->getStatusCode(), (string) $otherSignal->getBody()], 'another signal');
        $this->assertSame(503, $first->getStatusCode());
        $this->assertSame(429, $second->getStatusCode());
        $this->assertSame(['3600'], $second->getHeader('Retry-After'));
        $this->assertSame('{"message":"slow down"}', (string) $second->getBody());
        $this->assertSame([200, '{}'], [$third->getStatusCode(), (string) $third->getBody()], 'the queue is empty');
        $this->assertSame(
            [['traces', 200], ['logs', 503], ['logs', 429], ['logs', 200]],
            \array_map(static fn (array $request): array => [$request['signal'], $request['status']], $this->receiver->getRequests($traceId)),
            'the status answered is stored with each request',
        );
    }

    #[Test]
    public function theDefaultResponseAnswersOnceTheQueueIsEmpty(): void
    {
        $traceId = self::createSpanContext()->traceId->toString();
        $this->receiver->setDefaultResponse($traceId, 'traces', new Response(503, [], '{"message":"down"}'));
        $this->receiver->addResponse($traceId, 'traces', new Response(400));

        $statuses = \array_map(fn (): int => $this->export('traces', $traceId)->getStatusCode(), [1, 2, 3]);

        $this->assertSame([400, 503, 503], $statuses);
        $otherSignal = $this->export('logs', $traceId);
        $this->assertSame([200, '{}'], [$otherSignal->getStatusCode(), (string) $otherSignal->getBody()], 'another signal');
    }

    #[Test]
    public function resetLeavesTheUsualAnswer(): void
    {
        $traceId = self::createSpanContext()->traceId->toString();
        $other = self::createSpanContext()->traceId->toString();
        $this->receiver->addResponse($traceId, 'logs', new Response(503));
        $this->receiver->setDefaultResponse($traceId, 'traces', new Response(503));
        $this->receiver->addResponse($other, 'logs', new Response(400));

        $this->receiver->reset($traceId);

        $queued = $this->export('logs', $traceId);
        $this->assertSame([200, '{}'], [$queued->getStatusCode(), (string) $queued->getBody()], 'the queued answer is gone');
        $this->assertSame(200, $this->export('traces', $traceId)->getStatusCode(), 'the default answer is gone');
        $this->assertSame(400, $this->export('logs', $other)->getStatusCode(), 'another trace keeps its answer');
    }

    #[Test]
    public function aGzipBodyIsStoredDecodedWithItsReceivedSize(): void
    {
        $traceId = self::createSpanContext()->traceId->toString();
        $body = $this->createBody('logs', $traceId);
        $compressed = (string) \gzencode($body);

        $response = $this->export('logs', $traceId, $compressed, ['Content-Encoding' => 'gzip']);

        $this->assertSame(200, $response->getStatusCode());
        $requests = $this->receiver->getRequests($traceId);
        $this->assertCount(1, $requests, 'found by the trace id inside the compressed body');
        $this->assertSame(\json_decode($body, true), $requests[0]['body']);
        $this->assertSame(\strlen($compressed), $requests[0]['size'], 'the bytes received');
        $this->assertSame('gzip', $requests[0]['headers']['content-encoding'] ?? null);
    }

    #[Test]
    public function aRestartedCollectorForwardsFromItsNewAddress(): void
    {
        self::restart('collector');
        $parent = self::createSpanContext();

        $response = $this->request('nginx', 'GET', '/', ['collector'], $parent);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(200, $this->client->request('GET', 'http://' . self::getAddress('collector') . '/')->getStatusCode(), 'the health check at the address read again');
        $this->waitFor($parent, static fn (array $requests): bool => \array_filter(self::filter($requests, 'traces', 'collector'), static fn (array $request): bool => $request['status'] === 200) !== [], 15.0);
    }

    #[Test]
    #[DataProvider('servers')]
    public function waitForLoggerLinesTakesTheLinesARequestMadeThePackageLog(string $server): void
    {
        $parent = self::createSpanContext();
        // Not retried by any version of the transport: a failure the package logs at once.
        $this->receiver->addResponse($parent->traceId->toString(), 'traces', new Response(400));

        // Left pending: the wait for the lines moves it.
        $promise = $this->requestAsync($server, 'GET', '/?wpobs-logger-lines', parent: $parent);

        $lines = $this->waitForLoggerLines($server, static fn (array $lines): bool => \array_filter($lines, static fn (array $line): bool => \str_contains($line['message'] . $line['exception'], '400')) !== []);
        $this->assertSame(200, $promise->wait()->getStatusCode());
        $this->assertNotSame([], $lines);
        foreach ($lines as $line) {
            $this->assertSame('/?wpobs-logger-lines', $line['uri'], 'logged by this request');
        }
        // The end-of-class check now passes: the lines were taken as read.
    }

    /** @return iterable<string, array{string, string}> */
    public static function spoolFlags(): iterable
    {
        foreach (self::servers() as $label => [$server]) {
            foreach (self::SPOOL_FLAGS as $flag) {
                yield $label . ', ' . $flag => [$server, $flag];
            }
        }
    }

    /** Accepted, not acted on: no-package boots nothing, so no spool is written or failed. */
    #[Test]
    #[DataProvider('spoolFlags')]
    public function aSpoolFlagIsAccepted(string $server, string $flag): void
    {
        $response = $this->request($server, 'GET', '/', [$flag, 'no-package']);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
    }

    /**
     * Accepted under WP-CLI, where a run sends directly whatever the spool: its spans reach the receiver, and nothing is
     * logged (the end-of-class check), the spool that cannot be written and the Redis nothing listens for included.
     */
    #[Test]
    public function theSpoolFlagsAreAcceptedUnderWpCli(): void
    {
        foreach (self::SPOOL_FLAGS as $flag) {
            $parent = self::createSpanContext();

            [$exitCode, $output, $errors] = self::getCompose()->exec('wpcli', ['wp', 'option', 'get', 'blogname'], ['WPOBS_FLAGS' => $flag, 'TRACEPARENT' => $parent->toTraceparent()]);

            $this->assertSame([0, "wpobs-http\n", ''], [$exitCode, $output, $errors], $flag);
            $this->assertSame(['traces'], \array_column($this->receiver->getRequests($parent->traceId->toString()), 'signal'), $flag);
        }
    }

    /**
     * drain() runs its server's drain until the request's spans arrive, the window of the spool flag closing meanwhile:
     * the command's runs on nginx, the last one sending them; wp-cron.php on apache, which has no command's output.
     */
    #[Test]
    #[DataProvider('servers')]
    public function drainRunsTheDrainUntilWhatItWaitsForArrives(string $server): void
    {
        $parent = self::createSpanContext();
        $this->assertSame(200, $this->request($server, 'GET', '/', ['spool'], $parent)->getStatusCode());

        [$requests, $runs] = $this->drain($server, $parent);

        $this->assertNotSame([], \array_filter(self::filter($requests, 'traces'), static fn (array $request): bool => $request['status'] === 200));
        if ($server === 'apache') {
            $this->assertSame([], $runs);

            return;
        }
        $this->assertNotSame([], $runs);
        [$exitCode, $output] = \end($runs);
        $this->assertSame(0, $exitCode);
        $this->assertMatchesRegularExpression('/^traces: [1-9]\d* request\(s\) sent with [1-9]\d* span\(s\);/m', $output);
    }

    /**
     * drain() with the Redis spool runs the command for Apache's requests too: the wpcli service reaches the Redis every
     * server writes to.
     */
    #[Test]
    public function drainRunsTheCommandForApacheOnTheRedisSpool(): void
    {
        $parent = self::createSpanContext();
        $this->assertSame(200, $this->request('apache', 'GET', '/', ['spool-redis'], $parent)->getStatusCode());

        [$requests, $runs] = $this->drain('apache', $parent, spool: 'spool-redis');

        $this->assertNotSame([], \array_filter(self::filter($requests, 'traces'), static fn (array $request): bool => $request['status'] === 200));
        $this->assertNotSame([], $runs, 'the command ran');
        [$exitCode, $output] = \end($runs);
        $this->assertSame(0, $exitCode, $output);
        $this->assertMatchesRegularExpression('/^traces: [1-9]\d* request\(s\) sent with [1-9]\d* span\(s\);/m', $output);
    }

    /** drain() with wp-cron.php on nginx too, whose response PHP-FPM hands over before the drain runs. */
    #[Test]
    public function drainRunsWpCronOnNginxWhenAsked(): void
    {
        $parent = self::createSpanContext();
        $this->assertSame(200, $this->request('nginx', 'GET', '/', ['spool'], $parent)->getStatusCode());

        [$requests, $runs] = $this->drain('nginx', $parent, cron: true);

        $this->assertNotSame([], self::filter($requests, 'traces'));
        $this->assertSame([], $runs, 'no command ran');
    }

    /** drain() fails, naming what the receiver holds and what the commands said, when what it waits for never comes. */
    #[Test]
    public function drainFailsWhenWhatItWaitsForNeverArrives(): void
    {
        $parent = self::createSpanContext();

        try {
            $this->drain('nginx', $parent, timeout: 0.5);
        } catch (AssertionFailedError $failure) {
            $this->assertStringStartsWith('Drained nginx for 0.5 s and waited for the requests of trace ' . $parent->traceId->toString() . '; the receiver holds: []; the commands said: [[0,"logs: ', $failure->getMessage());

            return;
        }
        $this->fail('drain() returned');
    }

    /**
     * Sends $body, or a minimal one carrying $traceId, to the receiver's OTLP path for $signal, as an exporter would.
     *
     * @param 'traces'|'logs'|'metrics' $signal
     * @param array<string, string>     $headers
     */
    private function export(string $signal, string $traceId, ?string $body = null, array $headers = []): ResponseInterface
    {
        return $this->client->request('POST', 'http://' . self::getAddress('receiver') . '/v1/' . $signal, ['Content-Type' => 'application/json', ...$headers], $body ?? $this->createBody($signal, $traceId));
    }

    /**
     * The same as export(), left pending, as requestAsync() is to request(): $body is sent to the receiver's OTLP port
     * from the wpcli service, as the package sends it, in the background of the container. A request held on the port
     * the tests read from could keep a read waiting behind it, so a held request must come this way.
     *
     * @param 'traces'|'logs'|'metrics' $signal
     */
    private function exportAsync(string $signal, string $body): void
    {
        $post = '@file_get_contents("http://receiver:4318/v1/" . getenv("WPOBS_SIGNAL"), false, stream_context_create(["http" => ["method" => "POST", "header" => "Content-Type: application/json", "content" => getenv("WPOBS_BODY"), "timeout" => 20]]));';
        [$exitCode, , $errors] = self::getCompose()->exec('wpcli', ['sh', '-c', 'php -r ' . \escapeshellarg($post) . ' > /dev/null 2>&1 &'], ['WPOBS_SIGNAL' => $signal, 'WPOBS_BODY' => $body]);
        $this->assertSame(0, $exitCode, $errors);
    }

    /**
     * The smallest OTLP/JSON body of $signal that carries $traceId: in a span or a record, or for metrics, which have
     * none, in the resource attribute the site's metrics flag writes.
     */
    private function createBody(string $signal, string $traceId): string
    {
        $item = ['traceId' => $traceId];

        return (string) \json_encode(match ($signal) {
            'traces' => ['resourceSpans' => [['scopeSpans' => [['spans' => [$item]]]]]],
            'logs' => ['resourceLogs' => [['scopeLogs' => [['logRecords' => [$item]]]]]],
            default => ['resourceMetrics' => [['resource' => ['attributes' => [['key' => 'wpobs.trace_id', 'value' => ['stringValue' => $traceId]]]]]]],
        });
    }

    /**
     * The outgoing calls of the trace, by their client spans (those with url.full): each one's port and error.type, in
     * the order they started.
     *
     * @param list<StoredRequest> $requests
     * @return list<array{mixed, mixed}>
     */
    private function getCalls(array $requests): array
    {
        $calls = \array_values(\array_filter(self::spans($requests), static fn (array $span): bool => \array_key_exists('url.full', self::attributes($span))));
        \usort($calls, static fn (array $first, array $second): int => (int) $first['startTimeUnixNano'] <=> (int) $second['startTimeUnixNano']);

        return \array_map(static function (array $span): array {
            $attributes = self::attributes($span);

            return [$attributes['server.port'] ?? null, $attributes['error.type'] ?? null];
        }, $calls);
    }

    /**
     * The failed queries of the trace, by their SQL spans that carry error.type: each one's summary and error.type, in
     * the order they started.
     *
     * @param list<StoredRequest> $requests
     * @return list<array{mixed, mixed}>
     */
    private function getFailedQueries(array $requests): array
    {
        $queries = \array_values(\array_filter(self::spans($requests), static fn (array $span): bool => \array_key_exists('db.system.name', self::attributes($span)) && \array_key_exists('error.type', self::attributes($span))));
        \usort($queries, static fn (array $first, array $second): int => (int) $first['startTimeUnixNano'] <=> (int) $second['startTimeUnixNano']);

        return \array_map(static function (array $span): array {
            $attributes = self::attributes($span);

            return [$attributes['db.query.summary'] ?? null, $attributes['error.type'] ?? null];
        }, $queries);
    }

    /**
     * The string value of one attribute of the resource of the package's $signal requests, the same in each of them.
     *
     * @param list<StoredRequest>         $requests
     * @param 'traces'|'logs'|'metrics'   $signal
     */
    private function getResourceAttribute(array $requests, string $signal, string $key): ?string
    {
        $values = \array_map(static fn (array $resource): ?string => \is_string($resource[$key] ?? null) ? $resource[$key] : null, self::resources($requests, $signal));
        $this->assertNotSame([], $values, 'a ' . $signal . ' request with a resource');
        $this->assertCount(1, \array_unique($values, \SORT_REGULAR), 'one value in every resource');

        return $values[0];
    }
}
