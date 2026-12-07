<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Http;

use n5s\WpObservability\Trace\SpanContext;
use n5s\WpObservability\Trace\SpanKind;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * WP-CLI on the real WordPress of the HTTP suite (the wpcli service, on PHP-FPM's files), as docs/wp-cli.md states it:
 * the run is a child of the TRACEPARENT it is given, its root is named after the registered command, and wp.cli covers
 * the command; its log records leave each time a batch fills, its spans when it ends; no metric leaves a run, the SQL
 * metric's switch defines nothing there, and
 * withServiceInstance() gives it an identity of its own. The sibling of
 * tests/Integration/WpCliRequestTest, which keeps what a real install cannot isolate.
 */
final class WpCliRequestTest extends WebTestCase
{
    /** More than five batches of 512, the default batch size and the count a WP-CLI run keeps before it sends. */
    private const int RECORD_COUNT = 3000;

    #[Test]
    public function aCommandThatLoadsWordPressIsTracedAsTheCommand(): void
    {
        $parent = self::createSpanContext();

        [$exitCode, $output, $errors] = $this->wp(['option', 'get', 'blogname'], $parent);

        $this->assertSame(0, $exitCode, $errors);
        $this->assertSame([0, $output, $errors], self::getCompose()->exec('wpcli', ['wp', 'option', 'get', 'blogname'], ['OTEL_SDK_DISABLED' => 'true']), 'the same run without the package');
        $spans = self::spans($this->waitFor($parent));
        $root = self::root($spans, $parent);
        $this->assertSame('wp option get', $root['name'] ?? null);
        $this->assertSame(SpanKind::Internal->value, $root['kind'] ?? null);
        $attributes = self::attributes($root);
        $this->assertSame('wpcli', $attributes['wp.context'] ?? null);
        $this->assertSame('option get', $attributes['wp.cli.command'] ?? null);
        $this->assertIsInt($attributes['process.pid'] ?? null);
        $this->assertSame([], \array_values(\array_filter(\array_keys($attributes), static fn (string $key): bool => \str_starts_with($key, 'http.') || \str_starts_with($key, 'url.'))), 'no HTTP attribute');
        $this->assertSame(
            [...self::TRUNK, 'wp.cli', 'wp.shutdown'],
            self::names(self::children($spans, $root)),
            'the trunk phases, wp.cli, then wp.shutdown',
        );
    }

    /** @return iterable<string, array{list<string>, list<string>, string, string}> the arguments, the flags, how the record starts, the root's name */
    public static function fatalErrors(): iterable
    {
        yield 'while WordPress loads' => [['option', 'get', 'blogname'], ['fatal'], 'Uncaught Error: Call to undefined function wpobs_undefined_function()', 'wp'];
        yield 'out of memory while WordPress loads' => [['option', 'get', 'blogname'], ['memory'], 'Fatal error: Allowed memory size of 67108864 bytes exhausted', 'wp'];
        yield 'in the command' => [['eval', 'wpobs_undefined_in_command();'], [], 'Uncaught Error: Call to undefined function wpobs_undefined_in_command()', 'wp eval'];
    }

    /**
     * WordPress's fatal error handler ends in wp_die(), which WP-CLI replaces with a call to exit: inside a shutdown
     * function, so PHP runs none of those left. The final step runs before it, from the package's first shutdown
     * function: the record and the trace leave, on WP-CLI 2 and 3 alike, and WP-CLI still exits with 1.
     *
     * @param list<string> $arguments
     * @param list<string> $flags
     */
    #[Test]
    #[DataProvider('fatalErrors')]
    public function aFatalErrorInARunThatLoadedWordPressIsExported(array $arguments, array $flags, string $body, string $name): void
    {
        $parent = self::createSpanContext();

        [$exitCode, , $errors] = $this->wp($arguments, $parent, $flags);

        $this->assertSame(1, $exitCode, $errors);
        $requests = $this->waitFor($parent);
        $this->assertSame(['logs', 'traces'], \array_column($requests, 'signal'));
        $records = self::records($requests);
        $this->assertCount(1, $records);
        $this->assertSame(21, $records[0]['severityNumber'] ?? null);
        $this->assertIsArray($records[0]['body'] ?? null);
        $this->assertStringStartsWith($body, (string) ($records[0]['body']['stringValue'] ?? ''));
        $spans = self::spans($requests);
        $root = self::root($spans, $parent);
        $this->assertSame($name, $root['name'] ?? null);
        $this->assertSame(2, $root['status']['code'] ?? null, 'the run failed');
        $this->assertNotContains('wp.shutdown', self::names(self::children($spans, $root)), 'WordPress\'s handler ended the run before its shutdown action');
    }

    /**
     * WordPress's handler displays the error, and so ends the run, only while nothing was sent to the output. A command
     * that printed before its fatal error goes on to the shutdown action and ends with PHP's own exit code: the final
     * step waits for the end, and the whole run leaves.
     */
    #[Test]
    public function aFatalErrorAfterOutputIsExportedWithItsShutdownAction(): void
    {
        $parent = self::createSpanContext();

        [$exitCode, $output, $errors] = $this->wp(['eval', 'echo "printed\n"; wpobs_undefined_in_command();'], $parent);

        $this->assertSame(255, $exitCode, $errors);
        $this->assertStringStartsWith("printed\n", $output);
        $requests = $this->waitFor($parent);
        $this->assertSame(['logs', 'traces'], \array_column($requests, 'signal'));
        $records = self::records($requests);
        $this->assertCount(1, $records);
        $this->assertSame(21, $records[0]['severityNumber'] ?? null);
        $spans = self::spans($requests);
        $root = self::root($spans, $parent);
        $this->assertSame('wp eval', $root['name'] ?? null);
        $this->assertSame(2, $root['status']['code'] ?? null);
        $this->assertContains('wp.shutdown', self::names(self::children($spans, $root)));
        $this->assertIsInt(self::attributes($root)['php.memory.peak_bytes'] ?? null, 'the counters of the end of the shutdown action');
    }

    /** What the run prints and its exit code are those of the same run without the package. */
    #[Test]
    public function aFatalErrorInARunPrintsWhatItPrintsWithoutThePackage(): void
    {
        $run = $this->wp(['option', 'get', 'blogname'], self::createSpanContext(), ['fatal']);

        $this->assertSame(1, $run[0], $run[2]);
        $this->assertStringContainsString('Call to undefined function wpobs_undefined_function()', $run[2]);
        $this->assertSame($run, self::getCompose()->exec('wpcli', ['wp', 'option', 'get', 'blogname'], ['WPOBS_FLAGS' => 'fatal', 'OTEL_SDK_DISABLED' => 'true']));
    }

    #[Test]
    public function cronEventRunRecordsTheEventUnderWpCli(): void
    {
        // A hook of this test's own: the database is shared with the other cases and with both servers.
        $hook = 'wpobs_http_' . \bin2hex(\random_bytes(6));
        $disabled = ['OTEL_SDK_DISABLED' => 'true'];
        [$exitCode, , $errors] = self::getCompose()->exec('wpcli', ['wp', 'cron', 'event', 'schedule', $hook, 'now'], $disabled);
        $this->assertSame(0, $exitCode, $errors);
        $parent = self::createSpanContext();

        try {
            [$exitCode, , $errors] = $this->wp(['cron', 'event', 'run', $hook], $parent);
        } finally {
            // Run, the single event is gone; failed, it is removed here. Its exit code is not the case's.
            self::getCompose()->exec('wpcli', ['wp', 'cron', 'event', 'delete', $hook], $disabled);
        }

        $this->assertSame(0, $exitCode, $errors);
        $spans = self::spans($this->waitFor($parent));
        $root = self::root($spans, $parent);
        $this->assertSame('wp cron event run', $root['name'] ?? null);
        $cli = self::span($spans, 'wp.cli');
        $this->assertSame($root['spanId'], $cli['parentSpanId'] ?? null);
        $event = self::span($spans, 'cron.' . $hook);
        $this->assertSame($cli['spanId'], $event['parentSpanId'] ?? null, 'the event under wp.cli');
        $this->assertSame($hook, self::attributes($event)['wp.cron.hook'] ?? null);
    }

    #[Test]
    public function wpEvalIsOneWpCliOverTheLoad(): void
    {
        $parent = self::createSpanContext();

        [$exitCode, $output, $errors] = $this->wp(['eval', 'echo get_option("blogname");'], $parent);

        $this->assertSame(0, $exitCode, $errors);
        $this->assertSame('wpobs-http', $output);
        $spans = self::spans($this->waitFor($parent));
        $root = self::root($spans, $parent);
        $this->assertSame('wp eval', $root['name'] ?? null);
        $cli = self::span($spans, 'wp.cli');
        $this->assertSame($root['spanId'], $cli['parentSpanId'] ?? null);
        // WordPress loads from the command's own callback, so wp.cli starts at the boot, in wp.bootstrap.
        $this->assertSame(
            ['wp.bootstrap', 'wp.cli', 'wp.plugins', 'wp.theme', 'wp.init', 'wp.loaded', 'wp.shutdown'],
            self::names(self::children($spans, $root)),
        );
        // The load's spans nest under wp.cli, not under wp.plugins: the must-use plugin's load and the sub-phase.
        $this->assertSame($cli['spanId'], self::span($spans, 'wpobs-flags.php')['parentSpanId'] ?? null);
        $this->assertSame($cli['spanId'], self::span($spans, 'wp.plugins_loaded')['parentSpanId'] ?? null);
    }

    /** A call under WP-CLI carries the header too, its span id the client span's, in the run's trace. */
    #[Test]
    public function aCallFromWpEvalCarriesTheHeader(): void
    {
        $parent = self::createSpanContext();

        [$exitCode, , $errors] = $this->wp(['eval', '1;'], $parent, ['http-anything']);

        $this->assertSame(0, $exitCode, $errors);
        $requests = $this->waitFor($parent);
        $calls = self::filter($requests, null, 'site');
        $this->assertCount(1, $calls);
        $traceparent = $calls[0]['headers']['traceparent'] ?? null;
        $this->assertIsString($traceparent);
        $this->assertMatchesRegularExpression(\sprintf('/^00-%s-[0-9a-f]{16}-01$/', $parent->traceId->toString()), $traceparent);
        $spans = self::spans($requests);
        $client = \array_values(\array_filter($spans, static fn (array $span): bool => \str_starts_with((string) (self::attributes($span)['url.full'] ?? ''), 'http://receiver:4318/anything')));
        $this->assertCount(1, $client);
        $this->assertSame(\substr($traceparent, 36, 16), $client[0]['spanId'] ?? null);
        $this->assertSame(self::span($spans, 'wp.cli')['spanId'] ?? null, $client[0]['parentSpanId'] ?? null, 'nested in wp.cli, as a span of the run');
    }

    /**
     * The statuses of the logs requests, by the answers queued for the first send.
     *
     * @return \Iterator<string, array{list<int>, list<int>}>
     */
    public static function thresholdSends(): \Iterator
    {
        yield 'answered' => [[], [200, 200, 200, 200, 200, 200]];
        // A retry under WP-CLI, where no visitor waits: time_nanosleep() between the two attempts of the first send.
        yield 'first send answered 503' => [[503], [503, 200, 200, 200, 200, 200, 200]];
    }

    /**
     * 3,000 records through the action: each time 512 wait, they leave; the rest at the end, then the spans. None is
     * dropped, and the package logs nothing.
     *
     * @param list<int> $queued
     * @param list<int> $statuses
     */
    #[Test]
    #[DataProvider('thresholdSends')]
    public function aLongCommandSendsItsRecordsEachTimeABatchFills(array $queued, array $statuses): void
    {
        $parent = self::createSpanContext();
        foreach ($queued as $status) {
            $this->receiver->addResponse($parent->traceId->toString(), 'logs', new Response($status));
        }

        [$exitCode, $output, $errors] = $this->wp(['eval', 'for ($i = 0; $i < ' . self::RECORD_COUNT . '; ++$i) { do_action("wp_observability/log", "info", "wpobs record " . $i); }'], $parent);

        $this->assertSame(0, $exitCode, $errors);
        $this->assertSame('', $output);
        // The command has ended: every send is over.
        $requests = $this->receiver->getRequests($parent->traceId->toString());
        $logs = self::filter($requests, 'logs');
        $this->assertSame($statuses, \array_column($logs, 'status'));
        $accepted = \array_values(\array_filter($logs, static fn (array $request): bool => $request['status'] === 200));
        $this->assertSame([512, 512, 512, 512, 512, 440], \array_map(static fn (array $request): int => \count(self::records([$request])), $accepted), 'a full batch at each send, the rest at the end');
        if ($queued !== []) {
            $this->assertSame($logs[0]['body'], $logs[1]['body'], 'the refused send again, as it was');
        }
        $expected = \array_map(static fn (int $index): array => ['stringValue' => 'wpobs record ' . $index], \range(0, self::RECORD_COUNT - 1));
        $this->assertSame($expected, \array_column(self::records($accepted), 'body'), 'every record once, in order');
        $traces = self::filter($requests, 'traces');
        $this->assertCount(1, $traces, 'the spans at the end');
        $this->assertGreaterThan($logs[\count($logs) - 1]['answered_at'], $traces[0]['received_at'], 'after the last records');
        $this->assertSame('wp eval', self::root(self::spans($traces), $parent)['name'] ?? null);
    }

    /**
     * OTEL_METRICS_EXPORTER=otlp in a run whose code records no metric: no metrics request, filed under the run's trace id
     * like the others, and nothing logged (the end-of-class check). The package measures nothing of its own in a run. The
     * command has ended, so the absence is final.
     */
    #[Test]
    public function aCommandWithMetricsOnSendsNoMetrics(): void
    {
        $parent = self::createSpanContext();

        [$exitCode, $output, $errors] = $this->wp(['option', 'get', 'blogname'], $parent, ['metrics', 'warning']);

        // The warning flag's warning is read from its record, never from stderr: WP-CLI 2 always displays a PHP warning
        // there, WP-CLI 3 only under --debug or WP_DEBUG.
        $this->assertSame([0, "wpobs-http\n"], [$exitCode, $output], $errors);
        $requests = $this->receiver->getRequests($parent->traceId->toString());
        $this->assertSame(['logs', 'traces'], \array_column($requests, 'signal'));
        $this->assertSame([['stringValue' => 'Warning: wpobs-flags warning']], \array_column(self::records($requests), 'body'));
        $resources = self::resources($requests, 'traces');
        $this->assertSame([$parent->traceId->toString()], \array_unique(\array_column($resources, 'wpobs.trace_id')), 'the attribute the receiver would file a metrics request under');
        $this->assertSame([], \array_column($resources, 'service.instance.id'), 'no identity by default in a run');
    }

    /**
     * A run whose code records metrics (the site-metrics flag, on wp_loaded) sends them in one request at its end, after
     * its spans: the site's three instruments and nothing of the package's own, without the identity; with the instance
     * flag the identity is on its traces and its metrics alike.
     */
    #[Test]
    public function aCommandSendsTheSitesMetricsInOneRequestAtItsEnd(): void
    {
        foreach (['metrics,site-metrics' => false, 'metrics,site-metrics,instance' => true] as $flags => $hasIdentity) {
            $parent = self::createSpanContext();

            [$exitCode, $output, $errors] = $this->wp(['option', 'get', 'blogname'], $parent, \explode(',', $flags));

            $this->assertSame([0, "wpobs-http\n", ''], [$exitCode, $output, $errors], $flags);
            $requests = $this->receiver->getRequests($parent->traceId->toString());
            $this->assertSame(['traces', 'metrics'], \array_column($requests, 'signal'), $flags);
            $this->assertGreaterThan($requests[0]['answered_at'], $requests[1]['received_at'], 'after the spans');
            $this->assertSame(['wpobs.orders', 'wpobs.mails', 'wpobs.import.duration'], \array_column(self::metrics($requests), 'name'), $flags);
            $identities = [
                ...\array_column(self::resources($requests, 'traces'), 'service.instance.id'),
                ...\array_column(self::resources($requests, 'metrics'), 'service.instance.id'),
            ];
            if (!$hasIdentity) {
                $this->assertSame([], $identities, $flags);
                continue;
            }
            $this->assertCount(2, $identities, $flags);
            $this->assertSame($identities[0], $identities[1], 'one identity for the run');
            $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', (string) $identities[0]);
        }
    }

    /**
     * An outgoing call under WP-CLI with metrics on: the run's spans hold its HTTP span, and no metrics request leaves,
     * no client histogram either; nothing logged (the end-of-class check). The command has ended: the absence is final.
     */
    #[Test]
    public function aCommandThatMakesACallWithMetricsOnSendsItsSpanAndNoMetrics(): void
    {
        $parent = self::createSpanContext();

        [$exitCode, $output, $errors] = $this->wp(['option', 'get', 'blogname'], $parent, ['metrics', 'http']);

        $this->assertSame([0, "wpobs-http\n", ''], [$exitCode, $output, $errors]);
        $requests = $this->receiver->getRequests($parent->traceId->toString());
        $this->assertSame(['traces'], \array_column($requests, 'signal'));
        $calls = \array_values(\array_filter(self::spans($requests), static fn (array $span): bool => \array_key_exists('url.full', self::attributes($span))));
        $this->assertCount(1, $calls, 'one span for the one call');
        $attributes = self::attributes($calls[0]);
        $this->assertSame(['http://receiver:4318/ping?token=REDACTED', 4318, 200], [$attributes['url.full'] ?? null, $attributes['server.port'] ?? null, $attributes['http.response.status_code'] ?? null]);
    }

    /**
     * An outgoing call in a run whose code records metrics: the metrics request at its end holds the site's metrics and
     * no http.client.request.duration, which measures HTTP requests only.
     */
    #[Test]
    public function aCallInARunThatSendsMetricsIsNotMeasured(): void
    {
        $parent = self::createSpanContext();

        [$exitCode, $output, $errors] = $this->wp(['option', 'get', 'blogname'], $parent, ['metrics', 'http', 'site-metrics']);

        $this->assertSame([0, "wpobs-http\n", ''], [$exitCode, $output, $errors]);
        $requests = $this->receiver->getRequests($parent->traceId->toString());
        $this->assertSame(['traces', 'metrics'], \array_column($requests, 'signal'));
        $this->assertSame(['wpobs.orders', 'wpobs.mails', 'wpobs.import.duration'], \array_column(self::metrics($requests), 'name'));
    }

    /**
     * The SQL metric under WP-CLI with metrics on: a run measures no query, so the switch builds nothing and says nothing
     * (the end-of-class check). SAVEQUERIES stays undefined where the command reads it, after WordPress loaded, and no
     * metrics request leaves. The command has ended: the absence is final.
     */
    #[Test]
    public function aCommandWithTheSqlMetricLeavesSavequeriesUndefinedAndSendsNoMetrics(): void
    {
        $parent = self::createSpanContext();

        [$exitCode, $output, $errors] = $this->wp(['eval', 'echo defined("SAVEQUERIES") ? var_export(SAVEQUERIES, true) : "undefined";'], $parent, ['metrics', 'sql-metrics']);

        $this->assertSame([0, 'undefined', ''], [$exitCode, $output, $errors]);
        $this->assertSame(['traces'], \array_column($this->receiver->getRequests($parent->traceId->toString()), 'signal'));
    }

    /** withServiceInstance() under WP-CLI: the run's spans carry its identity, a UUID of version 5. */
    #[Test]
    public function aCommandWithTheIdentityCarriesItOnItsTraces(): void
    {
        $parent = self::createSpanContext();

        [$exitCode, , $errors] = $this->wp(['option', 'get', 'blogname'], $parent, ['instance']);

        $this->assertSame(0, $exitCode, $errors);
        $resources = self::resources($this->waitFor($parent), 'traces');
        $this->assertCount(1, $resources);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', (string) ($resources[0]['service.instance.id'] ?? ''));
    }

    /**
     * Runs `wp` in the wpcli service, a child of $parent through TRACEPARENT, as docs/wp-cli.md shows it, with the
     * suite's flags in WPOBS_FLAGS.
     *
     * @param list<string> $arguments
     * @param list<string> $flags
     * @return array{int, string, string} exit code, stdout, stderr
     */
    private function wp(array $arguments, SpanContext $parent, array $flags = []): array
    {
        $env = ['TRACEPARENT' => $parent->toTraceparent()];
        if ($flags !== []) {
            $env['WPOBS_FLAGS'] = \implode(',', $flags);
        }

        return self::getCompose()->exec('wpcli', ['wp', ...$arguments], $env);
    }
}
