<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Http;

use n5s\WpObservability\Logs\Channel;
use n5s\WpObservability\Tests\Support\Receiver;
use n5s\WpObservability\Trace\SpanContext;
use n5s\WpObservability\Trace\StatusCode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * The log channels behind real servers, as docs/log-channels.md states them, with every channel on (the channels flag):
 * a mail that fails, an outgoing call refused, a query that fails on MySQL, a database that cannot be reached and one
 * lost during the request, a REST route that answers 500, a cron event whose schedule is gone; each one record under its
 * channel's scope, sent with the request's other records, never what the site gave beside the failure; nothing under
 * the six scopes without the option; and a WP-CLI run.
 *
 * @phpstan-import-type StoredRequest from Receiver
 */
final class LogChannelsTest extends WebTestCase
{
    /**
     * Each server, sampled and unsampled: the server, whether the request is sampled.
     *
     * @return iterable<string, array{string, bool}>
     */
    public static function serversAndSampling(): iterable
    {
        foreach (self::servers() as $label => [$server]) {
            yield $label => [$server, true];
            yield $label . ', unsampled' => [$server, false];
        }
    }

    /**
     * The records under the six channels' scopes, each with its scope's name under "scope".
     *
     * @param list<StoredRequest> $requests
     * @return list<array<string, mixed>>
     */
    private function channelRecords(array $requests): array
    {
        $channels = \array_column(Channel::cases(), 'value');
        $records = [];
        foreach ($this->scopeLogs($requests) as $scope) {
            $name = \is_array($scope['scope'] ?? null) ? ($scope['scope']['name'] ?? null) : null;
            if (!\in_array($name, $channels, true)) {
                continue;
            }
            $this->assertSame(['name' => $name], $scope['scope'], 'a channel\'s scope has a name and no version');
            foreach ((array) ($scope['logRecords'] ?? []) as $record) {
                $this->assertIsArray($record);
                $records[] = ['scope' => $name, ...$record];
            }
        }

        return $records;
    }

    /**
     * The scopeLogs entries of the logs requests from the package, in their order.
     *
     * @param list<StoredRequest> $requests
     * @return list<array<mixed>>
     */
    private function scopeLogs(array $requests): array
    {
        $scopes = [];
        foreach (self::filter($requests, 'logs') as $request) {
            $this->assertIsArray($request['body']);
            foreach ((array) ($request['body']['resourceLogs'] ?? []) as $resource) {
                $this->assertIsArray($resource);
                foreach ((array) ($resource['scopeLogs'] ?? []) as $scope) {
                    $this->assertIsArray($scope);
                    $scopes[] = $scope;
                }
            }
        }

        return $scopes;
    }

    /**
     * The one record of a channel.
     *
     * @param list<StoredRequest> $requests
     * @return array<string, mixed>
     */
    private function channelRecord(array $requests, string $channel): array
    {
        $records = \array_values(\array_filter($this->channelRecords($requests), static fn (array $record): bool => $record['scope'] === $channel));
        $this->assertCount(1, $records, (string) \json_encode($this->channelRecords($requests)));

        return $records[0];
    }

    /**
     * The record's attributes without those of its request, which every record carries (wp.transaction.name, wp.context,
     * url.path, and the method and route unless the channel writes its own), sorted by key: a record made from a span lists them
     * in the span's order.
     *
     * @param array<string, mixed> $record
     * @param array<string, mixed> $expected
     */
    private function assertChannelAttributes(array $expected, array $record): void
    {
        $request = ['wp.transaction.name' => true, 'wp.context' => true, 'url.path' => true];
        foreach (['http.request.method', 'http.route'] as $key) {
            if (!\array_key_exists($key, $expected)) {
                $request[$key] = true;
            }
        }
        $actual = \array_diff_key(self::attributes($record), $request);
        \ksort($actual);
        \ksort($expected);
        $this->assertSame($expected, $actual);
    }

    /** @param array<string, mixed> $record */
    private static function body(array $record): string
    {
        $body = \is_array($record['body'] ?? null) ? ($record['body']['stringValue'] ?? null) : null;
        self::assertIsString($body);

        return $body;
    }

    /**
     * Waits until the request's records are answered: the logs request of a sampled request leaves before its traces,
     * so a sampled one waits for the traces too.
     *
     * @return list<StoredRequest>
     */
    private function waitForRecords(SpanContext $parent): array
    {
        $signal = $parent->sampled ? 'traces' : 'logs';

        return $this->waitFor($parent, static fn (array $requests): bool => \array_filter(
            self::filter($requests, $signal),
            static fn (array $request): bool => $request['answered_at'] !== null,
        ) !== []);
    }

    /**
     * No value the site gave beside the failure is in what left: every stored body, spans included.
     *
     * @param list<StoredRequest> $requests
     */
    private function assertNothingPlanted(array $requests): void
    {
        foreach ($requests as $request) {
            $this->assertStringNotContainsString('planted', (string) \json_encode($request['body']));
        }
    }

    /**
     * wp_mail() fails before any transport (no valid recipient): one record of the mail channel, at error, attributed
     * to the must-use plugin that called wp_mail(); the subject, the body and the header are never read.
     */
    #[Test]
    #[DataProvider('servers')]
    public function aFailedMailIsARecordOfTheMailChannel(string $server): void
    {
        $parent = self::createSpanContext();

        $response = $this->request($server, 'GET', '/', ['channels', 'mail-failure'], $parent);

        $this->assertSame(200, $response->getStatusCode());
        $requests = $this->waitForRecords($parent);
        $record = $this->channelRecord($requests, 'mail');
        $this->assertSame(['error', 17], [$record['severityText'] ?? null, $record['severityNumber'] ?? null]);
        $this->assertSame('wp_mail_failed: You must provide at least one recipient email address.', self::body($record));
        $attributes = self::attributes($record);
        $this->assertSame(['wp_mail_failed', 'mu-plugin', 'wpobs-flags.php'], [$attributes['error.type'] ?? null, $attributes['wp.component.type'] ?? null, $attributes['wp.component.name'] ?? null]);
        $this->assertSame($parent->traceId->toString(), $record['traceId'] ?? null);
        $this->assertNothingPlanted($requests);
    }

    /**
     * A call to a port nobody listens on: one record of the http channel, at error, with the call's method, server and
     * redacted URL, attributed to the must-use plugin. Sampled, it names the call's client span, exported with the
     * same error.type; unsampled, it is sent all the same.
     */
    #[Test]
    #[DataProvider('serversAndSampling')]
    public function aRefusedCallIsARecordOfTheHttpChannel(string $server, bool $isSampled): void
    {
        $parent = self::createSpanContext($isSampled);

        $this->request($server, 'GET', '/', ['channels', 'http-unreachable'], $parent);

        $requests = $this->waitForRecords($parent);
        $record = $this->channelRecord($requests, 'http');
        $this->assertSame('error', $record['severityText'] ?? null);
        $this->assertStringStartsWith('cURL error 7: ', self::body($record));
        $this->assertStringEndsWith(': GET receiver', self::body($record));
        $attributes = self::attributes($record);
        $expected = [
            'http.request.method' => 'GET',
            'server.address' => 'receiver',
            'server.port' => 4319,
            'url.full' => 'http://receiver:4319/',
            'error.type' => 'http_request_failed',
            'wp.component.type' => 'mu-plugin',
            'wp.component.name' => 'wpobs-flags.php',
        ];
        // Beside the caller's file and function, which name the must-use plugin.
        foreach ($expected as $key => $value) {
            $this->assertSame($value, $attributes[$key] ?? null, $key);
        }
        $this->assertArrayNotHasKey('http.response.status_code', $attributes, 'no answer, no status');
        $this->assertSame($isSampled ? 1 : 0, ((int) ($record['flags'] ?? 0)) & 1, 'the trace\'s sampled flag');
        if (!$isSampled) {
            $this->assertSame([], self::filter($requests, 'traces'));

            return;
        }
        $calls = \array_values(\array_filter(self::spans($requests), static fn (array $span): bool => (self::attributes($span)['url.full'] ?? null) === 'http://receiver:4319/'));
        $this->assertCount(1, $calls);
        $this->assertSame($calls[0]['spanId'], $record['spanId'] ?? null, 'the call\'s client span');
        $this->assertSame('http_request_failed', self::attributes($calls[0])['error.type'] ?? null);
    }

    /**
     * A query on a table that does not exist, its errors suppressed by the caller: one record of the db channel at the
     * end of the request, under the root, with MySQL's text and the statement sanitized.
     */
    #[Test]
    #[DataProvider('servers')]
    public function aFailedQueryIsARecordOfTheDbChannel(string $server): void
    {
        $parent = self::createSpanContext();

        $this->request($server, 'GET', '/', ['channels', 'sql-error'], $parent);

        $requests = $this->waitForRecords($parent);
        $record = $this->channelRecord($requests, 'db');
        $this->assertSame('error', $record['severityText'] ?? null);
        $this->assertSame("WordPress database error Table 'wordpress.wpobs_missing' doesn't exist for query SELECT * FROM wpobs_missing", self::body($record)); // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- the suite's database name.
        // No error.type: the global holds no number.
        $this->assertChannelAttributes([
            'db.system.name' => 'mysql',
            'db.namespace' => 'wordpress',
            'db.query.text' => 'SELECT * FROM wpobs_missing',
            'db.query.summary' => 'SELECT wpobs_missing',
            'db.operation.name' => 'SELECT',
            'db.collection.name' => 'wpobs_missing',
        ], $record);
        $this->assertSame(self::root(self::spans($requests), $parent)['spanId'], $record['spanId'] ?? null);
    }

    /**
     * A database host nothing answers on: the request dies in wp-settings.php with core's 500 page, before any plugin
     * and without the shutdown action; the package's final step still sends one critical record of the db channel,
     * beside PHP's warning (WP_DEBUG is on in the suite's site), and the root fails with the 500.
     */
    #[Test]
    #[DataProvider('servers')]
    public function aDatabaseThatCannotBeReachedSendsItsRecord(string $server): void
    {
        $parent = self::createSpanContext();

        $response = $this->request($server, 'GET', '/', ['channels', 'db-unreachable'], $parent);

        $this->assertSame(500, $response->getStatusCode());
        $this->assertStringContainsString('Error establishing a database connection', (string) $response->getBody());
        $requests = $this->waitForRecords($parent);
        $record = $this->channelRecord($requests, 'db');
        $this->assertSame(['critical', 18], [$record['severityText'] ?? null, $record['severityNumber'] ?? null]);
        $this->assertSame('Error establishing a database connection: Connection refused', self::body($record));
        $this->assertChannelAttributes(['db.response.status_code' => '2002', 'error.type' => '2002', 'server.address' => 'database', 'server.port' => 3307], $record);
        $root = self::root(self::spans($requests), $parent);
        $this->assertSame($root['spanId'], $record['spanId'] ?? null);
        $this->assertSame(StatusCode::Error->value, $root['status']['code'] ?? null);
        $warnings = \array_values(\array_filter(self::records($requests), static fn (array $item): bool => \str_contains(self::body($item), 'mysqli_real_connect()')));
        $this->assertCount(1, $warnings, 'PHP\'s warning, captured under WP_DEBUG');
    }

    /**
     * The connection killed after template_redirect, the host gone: core's one reconnection fails and the query returns
     * false, too late for dead_db(). One critical record of the db channel; wpdb is left without a handle.
     */
    #[Test]
    #[DataProvider('servers')]
    public function aConnectionLostDuringTheRequestIsRecorded(string $server): void
    {
        $parent = self::createSpanContext();

        $response = $this->request($server, 'GET', '/', ['channels', 'db-lost'], $parent);

        $this->assertSame(200, $response->getStatusCode(), 'the request goes on');
        $this->assertSame('null', $response->getHeaderLine('X-Wpobs-Dbh'), 'what wpdb holds after the failed reconnection');
        $requests = $this->waitForRecords($parent);
        $connection = \array_values(\array_filter($this->channelRecords($requests), static fn (array $record): bool => $record['scope'] === 'db' && ($record['severityText'] ?? null) === 'critical'));
        $this->assertCount(1, $connection, (string) \json_encode($this->channelRecords($requests)));
        $this->assertSame('Error establishing a database connection: Connection refused', self::body($connection[0]));
        $this->assertChannelAttributes(['db.response.status_code' => '2002', 'error.type' => '2002', 'server.address' => 'database', 'server.port' => 3307], $connection[0]);
    }

    /**
     * A REST route whose callback returns a WP_Error with a status of 500: one record of the rest channel under the
     * dispatch span, which fails with the error's message; the error's data and the request's parameters never leave.
     */
    #[Test]
    #[DataProvider('servers')]
    public function aRouteThatAnswers500IsARecordUnderItsDispatchSpan(string $server): void
    {
        $parent = self::createSpanContext();

        $response = $this->request($server, 'GET', '/wp-json/wpobs/v1/error?secret=planted-param', ['channels', 'rest-error'], $parent);

        $this->assertSame(500, $response->getStatusCode());
        $requests = $this->waitForRecords($parent);
        $record = $this->channelRecord($requests, 'rest');
        $this->assertSame('wpobs_route_failed: The route failed.', self::body($record));
        $this->assertChannelAttributes(['http.request.method' => 'GET', 'http.route' => '/wpobs/v1/error', 'error.type' => 'wpobs_route_failed', 'http.response.status_code' => 500], $record);
        $dispatch = self::span(self::spans($requests), 'wp.rest.dispatch');
        $this->assertSame($dispatch['spanId'], $record['spanId'] ?? null);
        $this->assertSame(['code' => StatusCode::Error->value, 'message' => 'The route failed.'], $dispatch['status'] ?? null);
        $this->assertNothingPlanted($requests);
    }

    /**
     * A POST to a REST route that makes a GET to a port nobody listens on, then answers 500: each record describes its own
     * HTTP operation, so neither carries the request's method, path or route, which the other records of the request
     * keep; wp.transaction.name and wp.context still say which request it was.
     */
    #[Test]
    #[DataProvider('servers')]
    public function aRecordWithItsOwnHttpMethodCarriesNoneOfTheRequests(string $server): void
    {
        $parent = self::createSpanContext();

        $this->request($server, 'POST', '/wp-json/wpobs/v1/error', ['channels', 'rest-error', 'http-unreachable', 'warning'], $parent);

        $requests = $this->waitForRecords($parent);
        $http = self::attributes($this->channelRecord($requests, 'http'));
        $this->assertSame(['GET', 'http://receiver:4319/', 'receiver'], [$http['http.request.method'] ?? null, $http['url.full'] ?? null, $http['server.address'] ?? null]);
        $rest = self::attributes($this->channelRecord($requests, 'rest'));
        $this->assertSame(['POST', '/wpobs/v1/error'], [$rest['http.request.method'] ?? null, $rest['http.route'] ?? null]);
        foreach ([$http, $rest] as $attributes) {
            $this->assertArrayNotHasKey('url.path', $attributes);
            $this->assertSame(['POST /wpobs/v1/error', 'rest'], [$attributes['wp.transaction.name'] ?? null, $attributes['wp.context'] ?? null]);
        }
        $this->assertArrayNotHasKey('http.route', $http);
        // The captured warning has no method of its own: it keeps the request's three.
        $warnings = \array_values(\array_filter(self::records($requests), static fn (array $record): bool => \str_contains(self::body($record), 'wpobs-flags warning')));
        $this->assertCount(1, $warnings);
        $warning = self::attributes($warnings[0]);
        $this->assertSame(['POST', '/wp-json/wpobs/v1/error', '/wpobs/v1/error'], [$warning['http.request.method'] ?? null, $warning['url.path'] ?? null, $warning['http.route'] ?? null]);
    }

    /**
     * An event scheduled on a schedule a plugin no longer registers, run by wp-cron.php: core cannot reschedule it, and
     * one record of the cron channel names the hook.
     */
    #[Test]
    #[DataProvider('servers')]
    public function anEventWhoseScheduleIsGoneIsARecordOfTheCronChannel(string $server): void
    {
        $hook = 'wpobs_cron_' . \bin2hex(\random_bytes(4));
        // With the package off, so that the scheduling exports nothing; the schedule exists only while it runs.
        $script = \sprintf('add_filter("cron_schedules", static fn (array $schedules): array => $schedules + ["wpobs_gone" => ["interval" => 3600, "display" => "Gone"]]); wp_schedule_event(time() - 60, "wpobs_gone", "%s"); delete_transient("doing_cron");', $hook);
        [$exitCode, , $errors] = self::getCompose()->exec('wpcli', ['wp', 'eval', $script], ['OTEL_SDK_DISABLED' => 'true']);
        $this->assertSame(0, $exitCode, $errors);
        $parent = self::createSpanContext();

        $response = $this->request($server, 'GET', '/wp-cron.php', ['channels'], $parent);

        $this->assertSame(200, $response->getStatusCode());
        $requests = $this->waitForRecords($parent);
        $records = \array_values(\array_filter($this->channelRecords($requests), static fn (array $record): bool => $record['scope'] === 'cron' && \str_contains(self::body($record), $hook)));
        $this->assertCount(1, $records, (string) \json_encode($this->channelRecords($requests)));
        $this->assertSame('Cron reschedule event error for hook: ' . $hook . ', Error code: invalid_schedule, Error message: Event schedule does not exist.', self::body($records[0]));
        $this->assertChannelAttributes(['error.type' => 'invalid_schedule', 'wp.cron.hook' => $hook], $records[0]);
        $this->assertSame(self::root(self::spans($requests), $parent)['spanId'], $records[0]['spanId'] ?? null, 'before the event runs: no cron span open');
    }

    /**
     * Healthy requests of every kind with every channel on: no log record leaves. wp-cron.php is left out: the events
     * core schedules at install call wordpress.org, which the stack cannot reach, and that is a real failure.
     */
    #[Test]
    #[DataProvider('servers')]
    public function aHealthyRequestOfAnyKindSendsNoRecord(string $server): void
    {
        $paths = ['/', '/?p=1', '/wp-json/', '/wp-json/wp/v2/posts', '/wp-json/wp/v2/posts/999999', '/wp-json/wp/v2/users/me', '/wp-login.php', '/wp-admin/admin-ajax.php?action=heartbeat', '/does-not-exist/', '/?s=test', '/feed/', '/xmlrpc.php', '/wp-admin/'];
        $pending = [];
        foreach ($paths as $path) {
            $parent = self::createSpanContext();
            $pending[$path] = [$parent, $this->requestAsync($server, 'GET', $path, ['channels'], $parent)];
        }

        foreach ($pending as $path => [$parent, $promise]) {
            $status = $promise->wait()->getStatusCode();
            $this->assertLessThan(500, $status, $path);
            $requests = $this->waitFor($parent);
            $this->assertSame([], self::filter($requests, 'logs'), $path . ' answered ' . $status);
        }
    }

    /** The same failures without the option: nothing under any channel's scope. */
    #[Test]
    #[DataProvider('servers')]
    public function withoutTheOptionNoChannelRecordLeaves(string $server): void
    {
        $parent = self::createSpanContext();

        $response = $this->request($server, 'GET', '/', ['mail-failure', 'http-unreachable', 'sql-error'], $parent);

        $this->assertSame(['http', 'sql', 'mail'], $response->getHeader('X-Wpobs-Failed'), 'the three failures happened');
        // The records leave before the spans: once the traces are answered, any logs request is stored.
        $requests = $this->waitFor($parent);
        $this->assertSame([], $this->channelRecords($requests));
    }

    /** A WP-CLI run with the channels: the refused call and the failed query are records of the run, sent at its end. */
    #[Test]
    public function aWpCliRunRecordsItsFailures(): void
    {
        $parent = self::createSpanContext();

        [$exitCode, , $errors] = self::getCompose()->exec('wpcli', ['wp', 'option', 'get', 'blogname'], [
            'TRACEPARENT' => $parent->toTraceparent(),
            'WPOBS_FLAGS' => 'channels,http-unreachable,sql-error',
        ]);

        $this->assertSame(0, $exitCode, $errors);
        $requests = $this->waitForRecords($parent);
        $this->assertSame(['http', 'db'], \array_column($this->channelRecords($requests), 'scope'), 'in the order they came: the call on wp_loaded, the query read at the end');
        $this->assertStringEndsWith(': GET receiver', self::body($this->channelRecord($requests, 'http')));
        $this->assertSame('option get', self::attributes($this->channelRecord($requests, 'db'))['wp.cli.command'] ?? null, 'the run\'s command, as on every record of the run');
    }
}
