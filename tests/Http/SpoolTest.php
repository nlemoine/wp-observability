<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Http;

use n5s\WpObservability\Spool\CronScheduler;
use n5s\WpObservability\Tests\Support\Receiver;
use n5s\WpObservability\Trace\ResourceInfo;
use n5s\WpObservability\Trace\SpanContext;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\StatusCode;
use n5s\WpObservability\Trace\TraceId;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * The spool as docs/spool.md describes it, behind both servers: a request writes its log records, spans and metrics to
 * its server's spool and sends nothing, whatever the endpoint and however it ends; `wp observability flush` and
 * wp-cron.php send what waits, merged, a metric point per series and window and per host; the command's exit code says
 * what a system cron must know; a spool that cannot be written loses the telemetry and says so; one drain at a time; a
 * WP-CLI run sends its own telemetry directly. Through the Collector, the drain as the one writer of a series makes the
 * conversion to running totals exact.
 *
 * The spool flag gives each web server a spool of its own with windows of one second (compose.yaml, wp-config.php): a
 * case waits for a window to close by running the drain until the receiver holds what it looks for (drain()). The
 * wpcli service drains the fpm service's spool only, so the command's cases run on nginx; Apache's spool is drained by
 * its own wp-cron.php. The spools are shared by every case: a drain also sends what an earlier case left, which the
 * receiver files under that case's trace id, so every read here keeps the test's own trace.
 *
 * The spool-redis flag gives every server and the wpcli service one spool on the stack's Redis, built from a DSN, with
 * windows of one second: the command drains what both servers wrote. The cases of the store's own rules (the bounds,
 * the lock, eviction) run against a real Redis in the unit suite (tests/Support/RedisSpoolTestCase); here, what only the
 * stack shows: the site's construction, both servers on one spool, the Collector, and a Redis that does not answer.
 *
 * @phpstan-import-type StoredRequest from Receiver
 */
final class SpoolTest extends WebTestCase
{
    /** Through the Collector, a drain's request waits for its forwarding too. */
    private const float COLLECTOR_TIMEOUT_SECONDS = 30.0;

    /** The requests of the burst, all sent at once: more than PHP-FPM's eight workers, so some wait for one. */
    private const int BURST_SIZE = 40;

    private const int NANOSECONDS = 1_000_000_000;

    private const string HISTOGRAM = 'http.server.request.duration';

    /** The prefix of the spool-redis flags' spool (wp-config.php). */
    private const string REDIS_PREFIX = 'wpobs-http:spool';

    /** The requests each server serves in the cases of two servers on one Redis. */
    private const int NGINX_REQUESTS = 3;

    private const int APACHE_REQUESTS = 2;

    /**
     * A request with the spool writes its three signals to its server's spool, and the receiver holds nothing for its
     * trace: the metrics entry is the final step's last write, so once it is there, nothing was sent.
     */
    #[Test]
    #[DataProvider('servers')]
    public function aRequestWritesItsTelemetryToTheSpoolAndSendsNothing(string $server): void
    {
        $parent = self::createSpanContext();

        $response = $this->request($server, 'GET', '/', ['spool', 'metrics', 'warning'], $parent);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('</html>', (string) $response->getBody(), 'the whole page');
        $files = $this->waitForSpooled($server, $parent->traceId, static fn (array $files): bool => self::getSignals($files) === ['logs', 'metrics', 'traces']);
        foreach ($files as $file) {
            $this->assertMatchesRegularExpression('/^(logs|metrics|traces)-(\d{10})-(\d{10})\.jsonl$/', $file);
        }
        $this->assertSame([], $this->receiver->getRequests($parent->traceId->toString()), 'nothing sent by the request');
    }

    /**
     * `wp observability flush` sends what the request wrote once its window closed: its spans, its record and its
     * metrics, with a point whose window is the spool's second; it exits 0 with one line per signal, and the spool no
     * longer holds the trace.
     */
    #[Test]
    public function theCommandSendsWhatARequestWroteAndExitsZero(): void
    {
        $parent = self::createSpanContext();
        $this->assertSame(200, $this->request('nginx', 'GET', '/', ['spool', 'metrics', 'warning'], $parent)->getStatusCode());

        [$requests, $runs] = $this->drain('nginx', $parent, $this->hasAnswered(['logs', 'traces', 'metrics']), ['metrics']);

        // A second's end between the request's three writes splits them over two runs: the counts add up over the runs.
        $sent = ['logs' => 0, 'traces' => 0, 'metrics' => 0];
        foreach ($runs as [$exitCode, $output, $errors]) {
            $this->assertSame([0, ''], [$exitCode, $errors], $output . $errors);
            $this->assertSame(1, \preg_match(
                '/^logs: (\d+) request\(s\) sent with \d+ log record\(s\); 0 request\(s\) failed, 0 log record\(s\) lost, 0 rejected by the receiver, 0 unreadable entry\(ies\), 0 window\(s\) left\.\n'
                . 'traces: (\d+) request\(s\) sent with \d+ span\(s\); 0 request\(s\) failed, 0 span\(s\) lost, 0 rejected by the receiver, 0 unreadable entry\(ies\), 0 window\(s\) left\.\n'
                . 'metrics: (\d+) request\(s\) sent with \d+ data point\(s\); 0 request\(s\) failed, 0 data point\(s\) lost, 0 rejected by the receiver, 0 unreadable entry\(ies\), 0 window\(s\) left\.\n$/',
                $output,
                $matches,
            ), $output);
            $sent = ['logs' => $sent['logs'] + (int) $matches[1], 'traces' => $sent['traces'] + (int) $matches[2], 'metrics' => $sent['metrics'] + (int) $matches[3]];
        }
        $this->assertNotContains(0, $sent, 'each signal sent by a run: ' . \json_encode($sent));
        $this->assertSame('GET frontpage', self::root(self::spans($requests), $parent)['name'] ?? null);
        $this->assertSame([['stringValue' => 'Warning: wpobs-flags warning']], \array_column($this->getRecords($requests, $parent->traceId), 'body'));
        $points = self::getPoints($requests, $parent->traceId);
        $this->assertCount(1, $points);
        $this->assertSame('1', $points[0]['count'] ?? null);
        $this->assertSame(self::NANOSECONDS, (int) $points[0]['timeUnixNano'] - (int) $points[0]['startTimeUnixNano'], 'the window of the spool flag');
        $this->assertSame([], $this->getSpooled('nginx', $parent->traceId), 'the segments are deleted');
    }

    /** wp-cron.php drains its server's spool: the same three signals, run by WP-Cron's event. */
    #[Test]
    #[DataProvider('servers')]
    public function wpCronSendsWhatARequestWrote(string $server): void
    {
        $parent = self::createSpanContext();
        $this->assertSame(200, $this->request($server, 'GET', '/', ['spool', 'metrics', 'warning'], $parent)->getStatusCode());

        [$requests] = $this->drain($server, $parent, $this->hasAnswered(['logs', 'traces', 'metrics']), ['metrics'], cron: true);

        $this->assertSame('GET frontpage', self::root(self::spans($requests), $parent)['name'] ?? null);
        $this->assertCount(1, $this->getRecords($requests, $parent->traceId));
        $this->assertSame(['1'], \array_column(self::getPoints($requests, $parent->traceId), 'count'));
        $this->assertSame([], $this->getSpooled($server, $parent->traceId), 'the segments are deleted');
    }

    /**
     * Three requests of one series sent at once, served by several PHP processes: the drain sends one point per window
     * of the spool, each a second wide on a whole second, one metrics request per window, and the points add up to the
     * three requests. One identity on every resource, the host's: no identity per process with a spool. Three requests
     * sent together usually end in one window; a second's end between them makes two points, both counted here.
     */
    #[Test]
    #[DataProvider('servers')]
    public function threeRequestsFromSeveralProcessesAreOnePointPerWindowWithTheHostsIdentity(string $server): void
    {
        $traceId = self::createSpanContext()->traceId;
        $parent = new SpanContext($traceId, SpanId::generate(), false);

        $sent = $this->sendFromSeveralProcesses($server, $traceId, 3, ['spool', 'metrics']);

        [$requests] = $this->drain($server, $parent, static fn (array $requests): bool => \array_sum(\array_map(static fn (array $point): int => (int) ($point['count'] ?? 0), self::getPoints($requests, $traceId))) === $sent, ['metrics'], cron: $server === 'apache');

        $windows = [];
        foreach (self::getPoints($requests, $traceId) as $point) {
            $start = (int) $point['startTimeUnixNano'];
            $this->assertSame(0, $start % self::NANOSECONDS, 'a window starts on a whole second');
            $this->assertSame($start + self::NANOSECONDS, (int) $point['timeUnixNano'], 'a window of one second');
            $windows[$start] = true;
        }
        $this->assertCount(\count($windows), self::getPoints($requests, $traceId), 'one point per window');
        $this->assertCount(\count($windows), self::filter($requests, 'metrics'), 'one metrics request per window');
        $identities = \array_unique(\array_column($this->getResources($requests, $traceId), 'service.instance.id'));
        $this->assertSame([ResourceInfo::createServiceInstanceId($this->getHostName($server))], \array_values($identities), "the host's identity, the same on every point");
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function fatalErrors(): iterable
    {
        foreach (self::servers() as $label => [$server]) {
            yield $label . ', fatal' => [$server, 'fatal', 'Call to undefined function wpobs_undefined_function()'];
            yield $label . ', memory' => [$server, 'memory', 'Allowed memory size of 67108864 bytes exhausted'];
        }
    }

    /**
     * A request that ends on a fatal error, or out of memory, runs its final step as any other: its spans and the
     * error's record are written, then sent by the drain, the root with the error status.
     */
    #[Test]
    #[DataProvider('fatalErrors')]
    public function aRequestThatEndsOnAFatalErrorIsWrittenAndSent(string $server, string $flag, string $message): void
    {
        $parent = self::createSpanContext();

        $this->assertSame(500, $this->request($server, 'GET', '/', ['spool', $flag], $parent)->getStatusCode());

        [$requests] = $this->drain($server, $parent, $this->hasAnswered(['logs', 'traces']));
        $root = self::root(self::spans($requests), $parent);
        $this->assertSame(StatusCode::Error->value, $root['status']['code'] ?? null);
        $records = $this->getRecords($requests, $parent->traceId);
        $this->assertCount(1, $records);
        $this->assertStringContainsString($message, (string) \json_encode($records[0]));
    }

    /**
     * An exit in a later shutdown function stops the package's last one, as without a spool (EndOfRequestTest): nothing
     * is written. The response ends with PHP: on nginx the package must not call the finish function, which would end
     * the response before the write, and an empty spool would prove nothing.
     *
     * @param list<string> $flags
     */
    #[Test]
    #[TestWith(['nginx', ['no-finish']], 'nginx no-finish')]
    #[TestWith(['apache', []], 'apache')]
    public function anExitInALaterShutdownFunctionWritesNothing(string $server, array $flags): void
    {
        $parent = self::createSpanContext();

        $response = $this->request($server, 'GET', '/', ['spool', 'exit', 'warning', ...$flags], $parent);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringEndsWith("</html>\n", (string) $response->getBody());
        $this->assertSame([], $this->getSpooled($server, $parent->traceId), 'nothing written');
        $this->assertSame([], $this->receiver->getRequests($parent->traceId->toString()), 'nothing sent either, by the request or a drain');
    }

    /**
     * A receiver answering 503 to the logs: the command keeps the records for a later run and says so in one line, sends
     * the spans, and exits 1; the next run, the receiver answering again, delivers the records and exits 0.
     */
    #[Test]
    public function aTransientRefusalKeepsTheRecordsForTheNextRun(): void
    {
        $parent = self::createSpanContext();
        $traceId = $parent->traceId->toString();
        $this->receiver->setDefaultResponse($traceId, 'logs', new Response(503));
        $this->assertSame(200, $this->request('nginx', 'GET', '/', ['spool', 'warning'], $parent)->getStatusCode());

        [$requests, $runs] = $this->drain('nginx', $parent);

        [$exitCode, $output, $errors] = \end($runs);
        $this->assertSame(1, $exitCode, $output);
        $this->assertMatchesRegularExpression('/^logs: \d+ request\(s\) sent with \d+ log record\(s\); 1 request\(s\) failed, 0 log record\(s\) lost, 0 rejected by the receiver, 0 unreadable entry\(ies\), [1-9]\d* window\(s\) left\.$/m', $output);
        $this->assertStringContainsString('Error: Not everything was sent', $errors);
        // A run per closed window until the spans' closed too: a second's end between the two entries makes two runs.
        $statuses = \array_column(self::filter($requests, 'logs'), 'status');
        $this->assertSame([503], \array_values(\array_unique($statuses)));
        $this->assertSame(0, \count($statuses) % 4, 'four attempts per run: no visitor waits for a drain');
        $lines = $this->waitForLoggerLines('wpcli');
        foreach ($lines as $line) {
            $this->assertSame('warning', $line['level']);
            $this->assertMatchesRegularExpression('/^\[wp-observability\] Spool: [1-9]\d* log record\(s\) kept for a later run: OTLP export to http:\/\/receiver:4318\/v1\/logs returned HTTP 503\./', $line['message']);
        }
        $this->assertCount(\count($runs) - \count(\array_filter($runs, static fn (array $run): bool => $run[0] === 0)), $lines, 'one line per run that kept the records');

        $this->receiver->reset($traceId);
        [$requests, $runs] = $this->drain('nginx', $parent, static fn (array $requests): bool => \in_array(200, \array_column(self::filter($requests, 'logs'), 'status'), true));

        $this->assertSame(0, \end($runs)[0], \implode("\n", \end($runs)));
        $this->assertCount(1, $this->getRecords(\array_values(\array_filter(self::filter($requests, 'logs'), static fn (array $request): bool => $request['status'] === 200)), $parent->traceId));
    }

    /**
     * A receiver answering 400 to the logs: the command drops the records, says so, and exits 1; nothing of the trace
     * is left in the spool, so a later run sends no logs request for it. The commands have ended: the absence is final.
     */
    #[Test]
    public function aRefusalForGoodDropsTheRecords(): void
    {
        $parent = self::createSpanContext();
        $traceId = $parent->traceId->toString();
        $this->receiver->setDefaultResponse($traceId, 'logs', new Response(400));
        $this->assertSame(200, $this->request('nginx', 'GET', '/', ['spool', 'warning'], $parent)->getStatusCode());

        [$requests, $runs] = $this->drain('nginx', $parent);

        [$exitCode, $output, $errors] = \end($runs);
        $this->assertSame(1, $exitCode, $output);
        $this->assertMatchesRegularExpression('/^logs: \d+ request\(s\) sent with \d+ log record\(s\); 1 request\(s\) failed, [1-9]\d* log record\(s\) lost, 0 rejected by the receiver, 0 unreadable entry\(ies\), 0 window\(s\) left\.$/m', $output);
        $this->assertStringContainsString('Error: Not everything was sent', $errors);
        $this->assertSame([400], \array_column(self::filter($requests, 'logs'), 'status'), 'one attempt: a refusal for good is not retried');
        $lines = $this->waitForLoggerLines('wpcli');
        $this->assertCount(1, $lines);
        $this->assertSame('error', $lines[0]['level']);
        $this->assertMatchesRegularExpression('/^\[wp-observability\] Spool: [1-9]\d* log record\(s\) lost: OTLP export to http:\/\/receiver:4318\/v1\/logs returned HTTP 400\./', $lines[0]['message']);
        $this->assertSame([], $this->getSpooled('nginx', $parent->traceId), 'nothing left');

        $this->receiver->reset($traceId);
        [$exitCode, $output, $errors] = $this->flush();

        $this->assertSame(0, $exitCode, $output . $errors);
        $this->assertSame([400], \array_column(self::filter($this->receiver->getRequests($traceId), 'logs'), 'status'), 'not sent again');
    }

    /**
     * An endpoint nothing listens on costs the request nothing: no attempt, so nothing logged (the end-of-class check),
     * and the page whole. The drain, with the reachable endpoint, then sends what the request wrote, which also shows
     * that its final step had run before the class's check reads the logger.
     */
    #[Test]
    #[DataProvider('servers')]
    public function anUnreachableEndpointCostsTheRequestNothing(string $server): void
    {
        $parent = self::createSpanContext();

        $response = $this->request($server, 'GET', '/', ['spool', 'unreachable'], $parent);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('</html>', (string) $response->getBody());
        $this->drain($server, $parent);
    }

    /**
     * A spool that cannot be written (its directory cannot be created, under a file): each signal's exporter says once
     * that its items are lost, the page is whole, no PHP warning reaches debug.log, and nothing is sent to the endpoint
     * instead. The lines are the final step's last work, so the receiver's absence is final.
     */
    #[Test]
    #[DataProvider('servers')]
    public function anUnwritableSpoolLosesTheTelemetryAndSaysSoOncePerSignal(string $server): void
    {
        $parent = self::createSpanContext();
        [, $count] = self::getCompose()->exec($server === 'nginx' ? 'fpm' : 'apache', ['sh', '-c', 'cat /tmp/debug.log 2>/dev/null | wc -l']);
        $debugLines = (int) \trim($count);

        $response = $this->request($server, 'GET', '/', ['spool-unwritable', 'metrics', 'warning'], $parent);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('</html>', (string) $response->getBody());
        $lines = $this->waitForLoggerLines($server, static fn (array $lines): bool => \count($lines) >= 3);
        $this->assertCount(3, $lines);
        $nouns = [];
        foreach ($lines as $line) {
            $this->assertSame('error', $line['level']);
            $this->assertMatchesRegularExpression('/^\[wp-observability\] [1-9]\d* (log record|span|data point)\(s\) lost: the spool did not take the entry: .*\/dev\/null\/wpobs-spool/', $line['message']);
            \preg_match('/ (log record|span|data point)\(s\) lost/', $line['message'], $matches);
            $nouns[] = $matches[1] ?? null;
        }
        $this->assertSame(['log record', 'span', 'data point'], $nouns, 'once per signal, in the final step\'s order');
        $this->assertSame([], $this->receiver->getRequests($parent->traceId->toString()), 'nothing sent instead');
        // A PHP warning of the spool names the file that raised it, not always the spool's directory (mkdir()'s does not).
        [, $warnings] = self::getCompose()->exec($server === 'nginx' ? 'fpm' : 'apache', ['sh', '-c', 'tail -n "+$WPOBS_LINE" /tmp/debug.log 2>/dev/null | grep -E "Spool|wpobs-spool"; true'], ['WPOBS_LINE' => (string) ($debugLines + 1)]);
        $this->assertSame('', $warnings, 'no PHP warning');
    }

    /**
     * One drain at a time: while a drain run by wp-cron.php waits for the receiver's answer, `wp observability flush`
     * returns at once, says another drain holds the spool, and exits 0. Then the first drain's request is answered. On
     * nginx only: the command cannot reach Apache's spool.
     */
    #[Test]
    public function aSecondDrainReturnsAtOnceWhileOneHoldsTheSpool(): void
    {
        $parent = self::createSpanContext();
        $traceId = $parent->traceId->toString();
        $this->assertSame(200, $this->request('nginx', 'GET', '/', ['spool'], $parent)->getStatusCode());
        $this->receiver->hold($traceId);

        // Under PHP-FPM wp-cron.php hands its response over first: the drain goes on, held, after the request returned.
        $this->drain('nginx', $parent, static fn (array $requests): bool => \array_filter($requests, static fn (array $request): bool => $request['answered_at'] === null) !== [], cron: true);
        [$exitCode, $output, $errors] = $this->flush();
        $this->receiver->release($traceId);

        $this->assertSame([0, "Another drain holds the spool: it sends what waits.\n", ''], [$exitCode, $output, $errors]);
        $this->waitFor($parent);
    }

    /**
     * wp-cron.php runs the drain's event and leaves one single event a minute ahead: the first run's request schedules
     * it due at once on init, its run schedules the next. An event overdue by an hour leaves the same, and a second
     * wp-cron.php meanwhile, the next run not due yet, adds none. The suite's DISABLE_WP_CRON with wp-cron.php fetched
     * by the test is a system cron's setup.
     */
    #[Test]
    #[DataProvider('servers')]
    public function wpCronLeavesOneEventAMinuteAhead(string $server): void
    {
        foreach (['none waiting' => '', 'overdue by an hour' => \sprintf('wp_schedule_single_event(time() - 3600, "%s");', CronScheduler::HOOK)] as $case => $script) {
            $this->evalWordPress(\sprintf('wp_clear_scheduled_hook("%s"); delete_transient("doing_cron"); %s', CronScheduler::HOOK, $script));

            $this->assertSame(200, $this->request($server, 'GET', '/wp-cron.php', ['spool', 'metrics'])->getStatusCode());

            // Under PHP-FPM wp-cron.php hands its response over before it runs the event.
            $events = $this->waitForFlushEvents(static fn (array $events): bool => \count($events) === 1 && $events[0][0] > 0);
            $this->assertEqualsWithDelta(CronScheduler::INTERVAL, $events[0][0], 5, $case);
            $this->assertFalse($events[0][1], $case . ': a single event');
        }
        $this->evalWordPress('delete_transient("doing_cron");');

        $this->assertSame(200, $this->request($server, 'GET', '/wp-cron.php', ['spool', 'metrics'])->getStatusCode());

        $this->assertCount(1, $this->waitForFlushEvents(static fn (array $events): bool => $events !== []), 'none added');
    }

    /**
     * An event left behind once the spool is off (no spool, or no package): the next wp-cron.php runs it without a
     * callback and it is gone, without a line in the PHP error log. A later request schedules nothing.
     *
     * @param list<string> $flags
     */
    #[Test]
    #[TestWith(['nginx', []])]
    #[TestWith(['apache', []])]
    #[TestWith(['nginx', ['no-package']])]
    public function anEventLeftBehindRunsOnceAndIsGone(string $server, array $flags): void
    {
        $this->evalWordPress(\sprintf('wp_clear_scheduled_hook("%1$s"); delete_transient("doing_cron"); wp_schedule_single_event(time() - 5, "%1$s");', CronScheduler::HOOK));
        $this->assertCount(1, $this->getFlushEvents());
        $service = $server === 'nginx' ? 'fpm' : 'apache';
        [, $count] = self::getCompose()->exec($service, ['sh', '-c', 'cat /tmp/debug.log 2>/dev/null | wc -l']);

        $this->assertSame(200, $this->request($server, 'GET', '/wp-cron.php', $flags)->getStatusCode());

        $this->waitForFlushEvents(static fn (array $events): bool => $events === []);
        [, $after] = self::getCompose()->exec($service, ['sh', '-c', 'cat /tmp/debug.log 2>/dev/null | wc -l']);
        $this->assertSame((int) \trim($count), (int) \trim($after), 'no line in debug.log');
        $this->evalWordPress('delete_transient("doing_cron");');
        $this->assertSame(200, $this->request($server, 'GET', '/', $flags)->getStatusCode());
        $this->assertSame([], $this->getFlushEvents());
    }

    /**
     * `wp cron event run` removes the event it runs, as wp-cron.php does: its run schedules the next one a minute
     * ahead, wherever the one it ran was.
     */
    #[Test]
    public function wpCronEventRunKeepsOneEventAMinuteAhead(): void
    {
        $this->evalWordPress(\sprintf('wp_clear_scheduled_hook("%1$s"); wp_schedule_single_event(time() + 300, "%1$s");', CronScheduler::HOOK));

        [$exitCode, $output, $errors] = self::getCompose()->exec('wpcli', ['wp', 'cron', 'event', 'run', CronScheduler::HOOK], ['WPOBS_FLAGS' => 'spool,metrics']);

        $this->assertSame(0, $exitCode, $errors);
        $this->assertStringContainsString("Executed the cron event '" . CronScheduler::HOOK . "'", $output);
        $events = $this->getFlushEvents();
        $this->assertCount(1, $events);
        $this->assertEqualsWithDelta(CronScheduler::INTERVAL, $events[0][0], 5);
    }

    /**
     * A WP-CLI run with the spool sends its own telemetry directly at its end, as without one: at the receiver once the
     * command returned, nothing of its trace in the spool.
     */
    #[Test]
    public function aWpCliRunSendsItsTelemetryWithoutADrain(): void
    {
        $parent = self::createSpanContext();

        [$exitCode, $output, $errors] = self::getCompose()->exec('wpcli', ['wp', 'option', 'get', 'blogname'], ['WPOBS_FLAGS' => 'spool,metrics', 'TRACEPARENT' => $parent->toTraceparent()]);

        $this->assertSame([0, "wpobs-http\n", ''], [$exitCode, $output, $errors]);
        $this->assertSame(['traces'], \array_column($this->receiver->getRequests($parent->traceId->toString()), 'signal'));
        $this->assertSame([], $this->getSpooled('nginx', $parent->traceId));
    }

    /**
     * Under withRecording(false) the command still drains what a request wrote, and the run sends nothing of its own:
     * the receiver holds nothing for the trace the run was given, where a run that records leaves its spans. Another
     * command of such a run sends nothing either, and prints what it prints without the package.
     */
    #[Test]
    public function theCommandDrainsInARunThatRecordsNothing(): void
    {
        $parent = self::createSpanContext();
        $this->assertSame(200, $this->request('nginx', 'GET', '/', ['spool', 'metrics', 'warning'], $parent)->getStatusCode());

        [$requests, $runs] = $this->drain('nginx', $parent, $this->hasAnswered(['logs', 'traces', 'metrics']), ['metrics', 'no-recording']);

        foreach ($runs as [$exitCode, $output, $errors]) {
            $this->assertSame([0, ''], [$exitCode, $errors], $output . $errors);
        }
        $this->assertSame('GET frontpage', self::root(self::spans($requests), $parent)['name'] ?? null);
        $this->assertSame([], $this->getSpooled('nginx', $parent->traceId), 'the segments are deleted');

        $recorded = self::createSpanContext();
        $unrecorded = self::createSpanContext();
        $this->assertSame(0, $this->flush([], $recorded)[0]);
        $this->assertSame(0, $this->flush(['no-recording'], $unrecorded)[0]);

        $this->assertSame(['traces'], \array_column($this->receiver->getRequests($recorded->traceId->toString()), 'signal'), 'the control: a run that records sends its spans');
        $this->assertSame([], $this->receiver->getRequests($unrecorded->traceId->toString()), 'nothing of the run');

        $command = self::createSpanContext();
        [$exitCode, $output, $errors] = self::getCompose()->exec('wpcli', ['wp', 'option', 'get', 'blogname'], ['WPOBS_FLAGS' => 'spool,metrics,no-recording', 'TRACEPARENT' => $command->toTraceparent()]);

        $this->assertSame([0, "wpobs-http\n", ''], [$exitCode, $output, $errors]);
        $this->assertSame([], $this->receiver->getRequests($command->traceId->toString()));
    }

    /**
     * Through the Collector with delta_to_cumulative: a burst of requests served by several processes, drained to the
     * Collector, ends as one cumulative series, the host's, whose count is exactly the number sent. Without the spool the
     * same burst needs one identity per process (CollectorTest): the drain is the one writer of the host's series and
     * sends its windows in order, so the conversion drops nothing.
     */
    #[Test]
    #[DataProvider('servers')]
    public function aBurstDrainedThroughTheCollectorAddsUpExactlyInOneSeries(string $server): void
    {
        $traceId = self::createSpanContext()->traceId;
        $parent = new SpanContext($traceId, SpanId::generate(), false);

        $sent = $this->sendFromSeveralProcesses($server, $traceId, self::BURST_SIZE, ['spool', 'collector', 'metrics']);

        [$requests] = $this->drain($server, $parent, static fn (array $requests): bool => \array_sum(self::getForwardedCounts($requests, $traceId)) >= $sent, ['collector', 'metrics'], timeout: self::COLLECTOR_TIMEOUT_SECONDS);

        $this->assertSame([], self::filter($requests), 'everything went through the Collector');
        $this->assertSame([ResourceInfo::createServiceInstanceId($this->getHostName($server)) => $sent], self::getForwardedCounts($requests, $traceId), "one series, the host's, counting every request");
    }

    /**
     * The Redis spool (spool-redis: built from a DSN through symfony/cache, a lazy Predis client): a request writes its
     * three signals to the Redis every server shares and sends nothing; `wp observability flush` in the wpcli service then
     * sends them and exits 0, for Apache's requests too, and the spool no longer holds the trace.
     */
    #[Test]
    #[DataProvider('servers')]
    public function aRequestWritesItsTelemetryToRedisAndTheCommandSendsIt(string $server): void
    {
        $parent = self::createSpanContext();

        $response = $this->request($server, 'GET', '/', ['spool-redis', 'metrics', 'warning'], $parent);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('</html>', (string) $response->getBody(), 'the whole page');
        $ids = $this->waitForRedisSpooled($parent->traceId, static fn (array $ids): bool => self::getSignals($ids) === ['logs', 'metrics', 'traces']);
        foreach ($ids as $id) {
            $this->assertMatchesRegularExpression('/^(logs|metrics|traces)-(\d{10})-(\d{10})$/', $id);
        }
        $this->assertSame([], $this->receiver->getRequests($parent->traceId->toString()), 'nothing sent by the request');

        [$requests, $runs] = $this->drain($server, $parent, $this->hasAnswered(['logs', 'traces', 'metrics']), ['metrics'], spool: 'spool-redis');

        $this->assertNotSame([], $runs, 'the command drained');
        foreach ($runs as [$exitCode, $output, $errors]) {
            $this->assertSame([0, ''], [$exitCode, $errors], $output . $errors);
            $this->assertMatchesRegularExpression('/^logs: \d+ request\(s\) sent with \d+ log record\(s\); 0 request\(s\) failed, 0 log record\(s\) lost, 0 rejected by the receiver, 0 unreadable entry\(ies\), 0 window\(s\) left\.\ntraces: \d+ request\(s\) sent with \d+ span\(s\); 0 request\(s\) failed, 0 span\(s\) lost, 0 rejected by the receiver, 0 unreadable entry\(ies\), 0 window\(s\) left\.\nmetrics: \d+ request\(s\) sent with \d+ data point\(s\); 0 request\(s\) failed, 0 data point\(s\) lost, 0 rejected by the receiver, 0 unreadable entry\(ies\), 0 window\(s\) left\.\n$/', $output);
        }
        $this->assertSame('GET frontpage', self::root(self::spans($requests), $parent)['name'] ?? null);
        $this->assertSame([['stringValue' => 'Warning: wpobs-flags warning']], \array_column($this->getRecords($requests, $parent->traceId), 'body'));
        $points = self::getPoints($requests, $parent->traceId);
        $this->assertCount(1, $points);
        $this->assertSame('1', $points[0]['count'] ?? null);
        $this->assertSame(self::NANOSECONDS, (int) $points[0]['timeUnixNano'] - (int) $points[0]['startTimeUnixNano'], 'the window of the spool flag');
        $this->assertSame([ResourceInfo::createServiceInstanceId($this->getHostName($server))], \array_values(\array_unique(\array_column($this->getResources($requests, $parent->traceId), 'service.instance.id'))), "the writer's host");
        $this->assertSame([], $this->getRedisSpooled($parent->traceId), 'the segments are deleted');
    }

    /**
     * Two web servers on one Redis, one drain: requests to both at once on one trace, a series per host, whose counts add
     * up to the requests each server served. One window holds requests of both hosts, still two points; and points of
     * one host in one window are one point.
     */
    #[Test]
    public function twoServersOnOneRedisAreDrainedOnceWithASeriesPerHost(): void
    {
        $apache = ResourceInfo::createServiceInstanceId($this->getHostName('apache'));
        $nginx = ResourceInfo::createServiceInstanceId($this->getHostName('nginx'));

        [$traceId, $requests] = $this->sendToBothServers([], static fn (array $windows): bool => \array_intersect_key($windows[$apache] ?? [], $windows[$nginx] ?? []) !== [] && self::getLargestCount($windows) > 1);

        $expected = [$apache => self::APACHE_REQUESTS, $nginx => self::NGINX_REQUESTS];
        // The identities are UUIDs of the containers' host names, new at each start of the stack: their order too.
        \ksort($expected);
        $this->assertSame($expected, self::getCountsByIdentity($requests, $traceId), 'a series per host');
        foreach ($this->getCountsByWindow($requests, $traceId) as $identity => $windows) {
            foreach ($windows as $start => $counts) {
                $this->assertCount(1, $counts, \sprintf('one point for %s in the window %s', $identity, $start));
            }
        }
    }

    /**
     * With the identity alone off, host.name still tells the two hosts' resources apart: the drain keeps a series per
     * host, two points in a window both served, and no point adds the two hosts up.
     */
    #[Test]
    public function twoServersOnOneRedisWithTheIdentityOffStayApartByTheirHostName(): void
    {
        $isShared = static fn (array $windows): bool => \array_filter($windows[''] ?? [], static fn (array $counts): bool => \count($counts) === 2) !== [];

        [$traceId, $requests] = $this->sendToBothServers(['no-instance'], $isShared);

        $this->assertSame(['' => self::NGINX_REQUESTS + self::APACHE_REQUESTS], self::getCountsByIdentity($requests, $traceId), 'no identity, every request counted');
        $windows = $this->getCountsByWindow($requests, $traceId);
        $this->assertLessThanOrEqual(self::NGINX_REQUESTS, self::getLargestCount($windows), 'no point holds both hosts\' requests');
        foreach ($windows[''] as $start => $counts) {
            $this->assertLessThanOrEqual(2, \count($counts), 'a point per host at most in the window ' . $start);
        }
    }

    /**
     * The same with the identity and host.name off: the two hosts' resources are equal, and the one drain adds their
     * points up into one series, a point per window, as its only writer. A point counting more than nginx's requests
     * holds Apache's too. With the identity alone off, host.name would still keep the two hosts apart.
     */
    #[Test]
    public function twoServersOnOneRedisWithTheIdentityOffAreOneSeries(): void
    {
        [$traceId, $requests] = $this->sendToBothServers(['no-instance', 'no-host'], static fn (array $windows): bool => self::getLargestCount($windows) > self::NGINX_REQUESTS);

        $this->assertSame(['' => self::NGINX_REQUESTS + self::APACHE_REQUESTS], self::getCountsByIdentity($requests, $traceId), 'one series, without an identity');
        foreach ($this->getCountsByWindow($requests, $traceId)[''] as $start => $counts) {
            $this->assertCount(1, $counts, 'one point in the window ' . $start);
        }
    }

    /**
     * Through the Collector with delta_to_cumulative, the Redis spool as the file one: a burst served by several
     * processes, drained by the command, ends as one cumulative series, the host's, counting every request.
     */
    #[Test]
    #[DataProvider('servers')]
    public function aBurstDrainedFromRedisThroughTheCollectorAddsUpExactlyInOneSeries(string $server): void
    {
        $traceId = self::createSpanContext()->traceId;
        $parent = new SpanContext($traceId, SpanId::generate(), false);

        $sent = $this->sendFromSeveralProcesses($server, $traceId, self::BURST_SIZE, ['spool-redis', 'collector', 'metrics']);

        [$requests] = $this->drain($server, $parent, static fn (array $requests): bool => \array_sum(self::getForwardedCounts($requests, $traceId)) >= $sent, ['collector', 'metrics'], timeout: self::COLLECTOR_TIMEOUT_SECONDS, spool: 'spool-redis');

        $this->assertSame([], self::filter($requests), 'everything went through the Collector');
        $this->assertSame([ResourceInfo::createServiceInstanceId($this->getHostName($server)) => $sent], self::getForwardedCounts($requests, $traceId), "one series, the host's, counting every request");
    }

    /**
     * A Redis nothing listens on (spool-redis-unreachable, a client of the site's): the boot, which sends nothing to
     * Redis, leaves the page whole; each signal's exporter says once that its items are lost, without the client's
     * password; no PHP warning reaches debug.log, and nothing is sent to the endpoint instead.
     */
    #[Test]
    #[DataProvider('servers')]
    public function anUnreachableRedisLosesTheTelemetryAndSaysSoOncePerSignal(string $server): void
    {
        $parent = self::createSpanContext();
        $service = $server === 'nginx' ? 'fpm' : 'apache';
        [, $count] = self::getCompose()->exec($service, ['sh', '-c', 'cat /tmp/debug.log 2>/dev/null | wc -l']);

        $response = $this->request($server, 'GET', '/', ['spool-redis-unreachable', 'metrics', 'warning'], $parent);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('</html>', (string) $response->getBody());
        $lines = $this->waitForLoggerLines($server, static fn (array $lines): bool => \count($lines) >= 3);
        $this->assertCount(3, $lines);
        $nouns = [];
        foreach ($lines as $line) {
            $this->assertSame('error', $line['level']);
            $this->assertMatchesRegularExpression('/^\[wp-observability\] [1-9]\d* (log record|span|data point)\(s\) lost: the spool did not take the entry: The spool\'s call to Redis failed: .*redis:6380/', $line['message']);
            $this->assertStringNotContainsString('wpobs-http-secret', $line['message'] . $line['exception'], 'no password');
            \preg_match('/ (log record|span|data point)\(s\) lost/', $line['message'], $matches);
            $nouns[] = $matches[1] ?? null;
        }
        $this->assertSame(['log record', 'span', 'data point'], $nouns, 'once per signal, in the final step\'s order');
        $this->assertSame([], $this->receiver->getRequests($parent->traceId->toString()), 'nothing sent instead');
        [, $warnings] = self::getCompose()->exec($service, ['sh', '-c', 'tail -n "+$WPOBS_LINE" /tmp/debug.log 2>/dev/null | grep -i -E "redis|predis|6380"; true'], ['WPOBS_LINE' => (string) ((int) \trim($count) + 1)]);
        $this->assertSame('', $warnings, 'no PHP warning');
    }

    /**
     * Sends NGINX_REQUESTS requests to nginx and APACHE_REQUESTS to Apache at once on a new trace, with the Redis spool,
     * metrics and $flags, then runs the command until the points under the trace count them all; again on a new trace,
     * three rounds at most, until the points by window satisfy $isShared: whether requests share a one-second window is
     * timing, which sending at once makes likely and a round does not promise.
     *
     * @param list<string>                                       $flags
     * @param callable(array<string, array<string, list<int>>>): bool $isShared
     * @return array{TraceId, list<StoredRequest>}
     */
    private function sendToBothServers(array $flags, callable $isShared): array
    {
        $sent = self::NGINX_REQUESTS + self::APACHE_REQUESTS;
        $windows = [];
        for ($round = 0; $round < 3; ++$round) {
            $traceId = self::createSpanContext()->traceId;
            $promises = [];
            foreach (['nginx' => self::NGINX_REQUESTS, 'apache' => self::APACHE_REQUESTS] as $server => $count) {
                for ($request = 0; $request < $count; ++$request) {
                    $promises[] = $this->requestAsync($server, 'GET', '/', ['spool-redis', 'metrics', ...$flags], new SpanContext($traceId, SpanId::generate(), false));
                }
            }
            foreach ($promises as $promise) {
                $this->assertSame(200, $promise->wait()->getStatusCode());
            }

            [$requests] = $this->drain('nginx', new SpanContext($traceId, SpanId::generate(), false), static fn (array $requests): bool => \array_sum(self::getCountsByIdentity($requests, $traceId)) === $sent, ['metrics'], spool: 'spool-redis');

            $windows = $this->getCountsByWindow($requests, $traceId);
            if ($isShared($windows)) {
                return [$traceId, $requests];
            }
        }

        self::fail('Three rounds sent at once, and no window held what the case needs: ' . \json_encode($windows));
    }

    /**
     * Sends $count requests at once on the trace, then again until the responses name two PHP processes or more: the
     * cases about several writers need them, which one round does not promise. Five rounds at most.
     *
     * @param list<string> $flags
     * @return int how many requests were sent
     */
    private function sendFromSeveralProcesses(string $server, TraceId $traceId, int $count, array $flags): int
    {
        $processes = [];
        $sent = 0;
        for ($round = 0; $round < 5 && \count($processes) < 2; ++$round) {
            $promises = [];
            for ($request = 0; $request < $count; ++$request) {
                $promises[] = $this->requestAsync($server, 'GET', '/', $flags, new SpanContext($traceId, SpanId::generate(), false));
            }
            foreach ($promises as $promise) {
                $response = $promise->wait();
                $this->assertSame(200, $response->getStatusCode());
                $processes[$response->getHeaderLine('X-Wpobs-Pid')] = true;
                ++$sent;
            }
        }
        $this->assertGreaterThan(1, \count($processes), \sprintf('%d requests at once in five rounds, one PHP process', $count));

        return $sent;
    }

    /**
     * A predicate of drain(): every one of $signals has a request stored and answered.
     *
     * @param list<'traces'|'logs'|'metrics'> $signals
     * @return callable(list<StoredRequest>): bool
     */
    private function hasAnswered(array $signals): callable
    {
        return static function (array $requests) use ($signals): bool {
            foreach ($signals as $signal) {
                if (\array_filter(self::filter($requests, $signal), static fn (array $request): bool => $request['answered_at'] !== null) === []) {
                    return false;
                }
            }

            return true;
        };
    }

    /**
     * The log records of the trace: a merged logs request also carries what other cases left in the spool.
     *
     * @param list<StoredRequest> $requests
     * @return list<array<string, mixed>>
     */
    private function getRecords(array $requests, TraceId $traceId): array
    {
        return \array_values(\array_filter(self::records($requests), static fn (array $record): bool => ($record['traceId'] ?? null) === $traceId->toString()));
    }

    /**
     * The resources of the package's metrics requests that carry the trace id, as attribute maps.
     *
     * @param list<StoredRequest> $requests
     * @return list<array<string, mixed>>
     */
    private function getResources(array $requests, TraceId $traceId): array
    {
        return \array_values(\array_filter(self::resources($requests, 'metrics'), static fn (array $resource): bool => ($resource['wpobs.trace_id'] ?? null) === $traceId->toString()));
    }

    /**
     * The points of the request histogram in the package's metrics requests, under the resources that carry the trace
     * id: a merged request also carries the series of what other cases left.
     *
     * @param list<StoredRequest> $requests
     * @return list<array<string, mixed>>
     */
    private static function getPoints(array $requests, TraceId $traceId): array
    {
        $points = [];
        foreach (self::filter($requests, 'metrics') as $request) {
            foreach (self::getResourceMetrics($request, $traceId) as $resource) {
                foreach (self::metrics([['body' => ['resourceMetrics' => [$resource]]] + $request]) as $metric) {
                    if ($metric['name'] !== self::HISTOGRAM) {
                        continue;
                    }
                    foreach ((array) ($metric['histogram']['dataPoints'] ?? []) as $point) {
                        self::assertIsArray($point);
                        $points[] = $point;
                    }
                }
            }
        }

        return $points;
    }

    /**
     * The counts of the request histogram's points in the package's metrics requests, added up by service.instance.id
     * ('' for none), under the resources that carry the trace id, sorted by identity.
     *
     * @param list<StoredRequest> $requests
     * @return array<string, int>
     */
    private static function getCountsByIdentity(array $requests, TraceId $traceId): array
    {
        $counts = [];
        foreach (self::getPointsByIdentity($requests, $traceId) as [$identity, $point]) {
            $counts[$identity] = ($counts[$identity] ?? 0) + (int) ($point['count'] ?? 0);
        }
        \ksort($counts);

        return $counts;
    }

    /**
     * The counts of the request histogram's points by service.instance.id ('' for none), then by window start: one count
     * per point, sorted by identity and window.
     *
     * @param list<StoredRequest> $requests
     * @return array<string, array<string, list<int>>>
     */
    private function getCountsByWindow(array $requests, TraceId $traceId): array
    {
        $windows = [];
        foreach (self::getPointsByIdentity($requests, $traceId) as [$identity, $point]) {
            $windows[$identity][(string) ($point['startTimeUnixNano'] ?? '')][] = (int) ($point['count'] ?? 0);
        }
        \ksort($windows);
        foreach ($windows as &$counts) {
            \ksort($counts);
        }

        return $windows;
    }

    /**
     * The largest count of one point, 0 for none.
     *
     * @param array<string, array<string, list<int>>> $windows what getCountsByWindow() gives
     */
    private static function getLargestCount(array $windows): int
    {
        $largest = 0;
        foreach ($windows as $counts) {
            foreach ($counts as $points) {
                $largest = \max($largest, ...$points);
            }
        }

        return $largest;
    }

    /**
     * The points of the request histogram in the package's metrics requests, each with its resource's
     * service.instance.id ('' for none), under the resources that carry the trace id.
     *
     * @param list<StoredRequest> $requests
     * @return list<array{string, array<mixed>}>
     */
    private static function getPointsByIdentity(array $requests, TraceId $traceId): array
    {
        $points = [];
        foreach (self::filter($requests, 'metrics') as $request) {
            foreach (self::getResourceMetrics($request, $traceId) as $resource) {
                $identity = (string) (self::attributes((array) ($resource['resource'] ?? []))['service.instance.id'] ?? '');
                foreach (self::metrics([['body' => ['resourceMetrics' => [$resource]]] + $request]) as $metric) {
                    if ($metric['name'] !== self::HISTOGRAM) {
                        continue;
                    }
                    foreach ((array) ($metric['histogram']['dataPoints'] ?? []) as $point) {
                        self::assertIsArray($point);
                        $points[] = [$identity, $point];
                    }
                }
            }
        }

        return $points;
    }

    /**
     * The largest count of each cumulative series of the request histogram the Collector forwarded, by
     * service.instance.id ('' for none), under the resources that carry the trace id: a running total arrives several
     * times and not always in order.
     *
     * @param list<StoredRequest> $requests
     * @return array<string, int>
     */
    private static function getForwardedCounts(array $requests, TraceId $traceId): array
    {
        $counts = [];
        foreach (self::filter($requests, 'metrics', 'collector') as $request) {
            foreach (self::getResourceMetrics($request, $traceId) as $resource) {
                $identity = (string) (self::attributes((array) ($resource['resource'] ?? []))['service.instance.id'] ?? '');
                foreach (self::metrics([['body' => ['resourceMetrics' => [$resource]]] + $request], 'collector') as $metric) {
                    if ($metric['name'] !== self::HISTOGRAM) {
                        continue;
                    }
                    self::assertSame(2, $metric['histogram']['aggregationTemporality'] ?? null, 'cumulative');
                    foreach ((array) ($metric['histogram']['dataPoints'] ?? []) as $point) {
                        self::assertIsArray($point);
                        $counts[$identity] = \max($counts[$identity] ?? 0, (int) ($point['count'] ?? 0));
                    }
                }
            }
        }

        return $counts;
    }

    /**
     * The resourceMetrics entries of one stored metrics request whose resource carries the trace id.
     *
     * @param StoredRequest $request
     * @return list<array<mixed>>
     */
    private static function getResourceMetrics(array $request, TraceId $traceId): array
    {
        self::assertIsArray($request['body']);
        $resources = [];
        foreach ((array) ($request['body']['resourceMetrics'] ?? []) as $resource) {
            self::assertIsArray($resource);
            if ((self::attributes((array) ($resource['resource'] ?? []))['wpobs.trace_id'] ?? null) === $traceId->toString()) {
                $resources[] = $resource;
            }
        }

        return $resources;
    }

    /**
     * The signals of spool files or of Redis segments, sorted, each once.
     *
     * @param list<string> $files
     * @return list<string>
     */
    private static function getSignals(array $files): array
    {
        $signals = \array_values(\array_unique(\array_map(static fn (string $file): string => \explode('-', $file, 2)[0], $files)));
        \sort($signals);

        return $signals;
    }

    /**
     * The files of $server's spool that hold the trace id, by name: read in its PHP service as root, the files being its
     * user's alone.
     *
     * @return list<string>
     */
    private function getSpooled(string $server, TraceId $traceId): array
    {
        [$exitCode, $output, $errors] = self::getCompose()->exec(
            $server === 'nginx' ? 'fpm' : 'apache',
            ['sh', '-c', 'cd ' . self::SPOOL_DIRECTORY . ' && grep -l -F -e "$WPOBS_TRACE_ID" -- *.jsonl 2>/dev/null; true'],
            ['WPOBS_TRACE_ID' => $traceId->toString()],
        );
        $this->assertSame(0, $exitCode, $errors);

        return \array_values(\array_filter(\explode("\n", $output), static fn (string $file): bool => $file !== ''));
    }

    /**
     * Polls $server's spool every 20 ms until its files that hold the trace id satisfy $until, and fails after 5 s.
     *
     * @param callable(list<string>): bool $until
     * @return list<string>
     */
    private function waitForSpooled(string $server, TraceId $traceId, callable $until): array
    {
        $deadline = \hrtime(true) + 5 * self::NANOSECONDS;
        do {
            $files = $this->getSpooled($server, $traceId);
            if ($until($files)) {
                return $files;
            }
            \usleep(20_000);
        } while (\hrtime(true) < $deadline);

        self::fail(\sprintf('Waited 5 s for the spool of %s; it holds for trace %s: %s', $server, $traceId->toString(), \json_encode($files)));
    }

    /**
     * The segments of the Redis spool that hold the trace id, by id: read with a script run by redis-cli in the redis
     * service, through the indexes the store keeps under its prefix.
     *
     * @return list<string>
     */
    private function getRedisSpooled(TraceId $traceId): array
    {
        $script = <<<'LUA'
            local found = {}
            for _, signal in ipairs({'logs', 'metrics', 'traces'}) do
                for _, id in ipairs(redis.call('ZRANGE', KEYS[1] .. ':' .. signal, 0, -1)) do
                    for _, entry in ipairs(redis.call('LRANGE', KEYS[1] .. ':' .. id, 0, -1)) do
                        if string.find(entry, ARGV[1], 1, true) then
                            found[#found + 1] = id
                            break
                        end
                    end
                end
            end
            return found
            LUA;
        [$exitCode, $output, $errors] = self::getCompose()->exec('redis', ['redis-cli', '--raw', 'EVAL', $script, '1', self::REDIS_PREFIX, $traceId->toString()]);
        $this->assertSame(0, $exitCode, $errors);

        return \array_values(\array_filter(\explode("\n", $output), static fn (string $id): bool => $id !== ''));
    }

    /**
     * Polls the Redis spool every 20 ms until its segments that hold the trace id satisfy $until, and fails after 5 s.
     *
     * @param callable(list<string>): bool $until
     * @return list<string>
     */
    private function waitForRedisSpooled(TraceId $traceId, callable $until): array
    {
        $deadline = \hrtime(true) + 5 * self::NANOSECONDS;
        do {
            $ids = $this->getRedisSpooled($traceId);
            if ($until($ids)) {
                return $ids;
            }
            \usleep(20_000);
        } while (\hrtime(true) < $deadline);

        self::fail(\sprintf('Waited 5 s for the Redis spool; it holds for trace %s: %s', $traceId->toString(), \json_encode($ids)));
    }

    /** Runs PHP in WordPress through WP-CLI with the package off, so that it exports nothing. */
    private function evalWordPress(string $script): string
    {
        [$exitCode, $output, $errors] = self::getCompose()->exec('wpcli', ['wp', 'eval', $script], ['OTEL_SDK_DISABLED' => 'true']);
        $this->assertSame(0, $exitCode, $errors);

        return $output;
    }

    /** @return list<array{int, mixed}> the drain's events in the cron option every server shares: seconds from now, schedule */
    private function getFlushEvents(): array
    {
        $output = $this->evalWordPress(\sprintf(
            '$events = []; foreach (_get_cron_array() as $time => $hooks) { foreach ($hooks["%s"] ?? [] as $event) { $events[] = [$time - time(), $event["schedule"]]; } } echo json_encode($events);',
            CronScheduler::HOOK,
        ));
        /** @var list<array{int, mixed}> */
        return \json_decode($output, true, flags: \JSON_THROW_ON_ERROR);
    }

    /**
     * @param callable(list<array{int, mixed}>): bool $until
     * @return list<array{int, mixed}>
     */
    private function waitForFlushEvents(callable $until): array
    {
        $deadline = \hrtime(true) + 10 * self::NANOSECONDS;
        do {
            $events = $this->getFlushEvents();
            if ($until($events)) {
                return $events;
            }
        } while (\hrtime(true) < $deadline);

        self::fail('Waited 10 s for the drain\'s events; the cron option holds: ' . \json_encode($events));
    }
}
