<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit;

use n5s\WpObservability\Tests\Support\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The end-of-request sequence only runs when PHP shuts down, so it is observed in a child PHP process
 * that loads the Composer autoloader only (the ConstantsTest pattern). Infection cannot see this
 * coverage; handleShutdown() mutants stay uncovered by design rather than through a test-only API.
 */
final class BootstrapShutdownTest extends TestCase
{
    /** @return iterable<string, array{int, bool, string, string, list<array{event: string}>}> */
    public static function responses(): iterable
    {
        $fpm = [['event' => 'fastcgi_finish_request']];
        yield 'a server error under PHP-FPM' => [500, true, 'fpm', 'Error', $fpm];
        yield 'a client error leaves the status unset' => [499, true, 'fpm', 'Unset', $fpm];
        yield 'the LiteSpeed fallback' => [500, true, 'litespeed', 'Error', [['event' => 'litespeed_finish_request']]];
        yield 'the finish-request call turned off' => [500, false, 'fpm', 'Error', []];
        yield 'no finish-request function' => [500, true, 'none', 'Error', []];
    }

    /** @param list<array{event: string}> $finishRequest the finish-request call, between the last onEnd() and the flush */
    #[Test]
    #[DataProvider('responses')]
    public function theTraceEndsAfterEveryShutdownFunctionThenIsFlushed(int $status, bool $enabled, string $server, string $statusCode, array $finishRequest): void
    {
        $this->assertSame(
            [
                ['event' => 'plugin-shutdown'],
                // No REQUEST_METHOD under the CLI: the root span keeps the request context as its name.
                ['event' => 'onEnd', 'name' => 'front', 'status_code' => $status, 'status' => $statusCode],
                ...$finishRequest,
                ['event' => 'forceFlush'],
            ],
            $this->runChild((string) $status, $enabled ? '1' : '0', '0', $server),
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function contexts(): iterable
    {
        yield 'rest' => ['rest', 'POST rest'];
        yield 'cron' => ['cron', 'POST cron'];
        yield 'ajax' => ['ajax', 'POST ajax'];
        yield 'admin' => ['admin', 'POST admin'];
        // The function_exists() guard: without pluggable.php the action is not looked up.
        yield 'admin-post' => ['admin-post', 'POST admin-post'];
        yield 'xmlrpc' => ['xmlrpc', 'POST xmlrpc'];
        yield 'login' => ['login', 'POST login.login'];
        // The has_filter() guard: without plugin.php an action outside the default list falls back to login.
        yield 'login with an unknown action' => ['login-unknown-action', 'POST login.login'];
    }

    #[Test]
    #[DataProvider('contexts')]
    public function theNamerOfTheRequestContextNamesTheRootAtTheEnd(string $context, string $name): void
    {
        $this->assertSame(
            [
                ['event' => 'plugin-shutdown'],
                ['event' => 'onEnd', 'name' => $name, 'status_code' => 200, 'status' => 'Unset'],
                ['event' => 'forceFlush'],
            ],
            $this->runChild('200', '0', '0', 'none', '0', $context),
            'handleShutdown() ran the namers and the one owning the context acted',
        );
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function headNames(): iterable
    {
        yield 'admin' => ['admin', 'admin', 'POST admin'];
        yield 'login' => ['login', 'login.login', 'POST login.login'];
    }

    /** With the name meta, the namers run when the head prints, then again in handleShutdown(): the name does not change. */
    #[Test]
    #[DataProvider('headNames')]
    public function theNameOfTheHeadIsTheNameAtTheEnd(string $context, string $meta, string $name): void
    {
        $this->assertSame(
            [
                ['event' => 'head', 'html' => '<meta name="transaction-name" content="' . $meta . '">' . "\n"],
                ['event' => 'plugin-shutdown'],
                ['event' => 'onEnd', 'name' => $name, 'status_code' => 200, 'status' => 'Unset'],
                ['event' => 'forceFlush'],
            ],
            $this->runChild('200', '0', '0', 'none', '0', $context, '0', '0', '1'),
        );
    }

    /** A name set after the head renames the server root at the end; the meta printed keeps the head's name. */
    #[Test]
    public function aNameSetAfterTheHeadIsTheNameAtTheEnd(): void
    {
        $this->assertSame(
            [
                ['event' => 'head', 'html' => '<meta name="transaction-name" content="login.login">' . "\n"],
                ['event' => 'plugin-shutdown'],
                ['event' => 'onEnd', 'name' => 'account.sign-in', 'status_code' => 200, 'status' => 'Unset'],
                ['event' => 'forceFlush'],
            ],
            $this->runChild('200', '0', '0', 'none', '0', 'login', '0', '0', '2'),
        );
    }

    #[Test]
    public function theOpenPhaseIsClosedWhenTheShutdownActionNeverFired(): void
    {
        [$lines, $bounds] = $this->spans($this->runChild('200', '0', '0', 'none', '0', '', '1'));

        $this->assertSame(
            [
                ['event' => 'plugin-shutdown'],
                // A page-cache hit exits inside advanced-cache.php: wp.bootstrap runs to the end of the request.
                ['event' => 'onEnd', 'name' => 'wp.bootstrap', 'status_code' => null, 'status' => 'Unset'],
                ['event' => 'onEnd', 'name' => 'front', 'status_code' => 200, 'status' => 'Unset'],
                ['event' => 'forceFlush'],
            ],
            $lines,
        );
        $this->assertSame($bounds['front'][0], $bounds['wp.bootstrap'][0], 'wp.bootstrap starts at the root start');
        $this->assertLessThanOrEqual($bounds['front'][1], $bounds['wp.bootstrap'][1], 'and ends at or before the root end');
    }

    #[Test]
    public function aPageCacheHitClosesTheDropinSpanFirstSoThatWpBootstrapAdoptsIt(): void
    {
        [$lines, $bounds, $ids] = $this->spans($this->runChild('200', '0', '0', 'none', '0', '', '1', '1'));

        $this->assertSame(
            [
                ['event' => 'plugin-shutdown'],
                ['event' => 'onEnd', 'name' => 'advanced-cache.php', 'status_code' => null, 'status' => 'Unset'],
                ['event' => 'onEnd', 'name' => 'wp.bootstrap', 'status_code' => null, 'status' => 'Unset'],
                ['event' => 'onEnd', 'name' => 'front', 'status_code' => 200, 'status' => 'Unset'],
                ['event' => 'forceFlush'],
            ],
            $lines,
            'handleShutdown() closed the drop-in span, then wp.bootstrap',
        );
        $this->assertSame($ids['wp.bootstrap'][0], $ids['advanced-cache.php'][1], 'wp.bootstrap adopted it');
        $this->assertSame($ids['front'][0], $ids['wp.bootstrap'][1]);
        $this->assertGreaterThanOrEqual($bounds['wp.bootstrap'][0], $bounds['advanced-cache.php'][0]);
        $this->assertLessThanOrEqual($bounds['wp.bootstrap'][1], $bounds['advanced-cache.php'][1]);
    }

    /**
     * @param list<mixed> $lines
     * @return array{list<mixed>, array<string, array{mixed, mixed}>, array<string, array{mixed, mixed}>} the lines
     *         without their bounds and ids, then name => [start, end] and name => [span id, parent span id]
     */
    private function spans(array $lines): array
    {
        $bounds = [];
        $ids = [];
        foreach ($lines as $index => $line) {
            $this->assertIsArray($line);
            if (isset($line['start'], $line['end'])) {
                $bounds[$line['name']] = [$line['start'], $line['end']];
                $ids[$line['name']] = [$line['span_id'], $line['parent_span_id']];
                unset($line['start'], $line['end'], $line['span_id'], $line['parent_span_id']);
                $lines[$index] = $line;
            }
        }

        return [$lines, $bounds, $ids];
    }

    #[Test]
    public function aRootSpanEndedByTheIntegratorIsLeftAloneWithoutAnError(): void
    {
        $this->assertSame(
            [
                ['event' => 'onEnd', 'name' => 'front', 'status_code' => null, 'status' => 'Unset'],
                ['event' => 'plugin-shutdown'],
                ['event' => 'forceFlush'],
            ],
            $this->runChild('500', '1', '1', 'none'),
            'no log line: the final step does not touch a root span that has ended',
        );
    }

    #[Test]
    public function aThrowingProcessorKeepsNeitherTheSpansNorTheFlushFromTheNextOne(): void
    {
        $lines = $this->runChild('200', '1', '0', 'none', '1');

        $this->assertSame(['plugin-shutdown', 'onEnd', 'log', 'forceFlush', 'log'], \array_column($lines, 'event'));
        // Two failures: onEnd(), rethrown by Tracer::end() into its rescue step and logged, then forceFlush(),
        // in a later step of the same request, only counted.
        $this->assertSame('error', $lines[2]['level']);
        $this->assertStringContainsString('onEnd failure', (string) $lines[2]['message']);
        $this->assertSame(['event' => 'log', 'level' => 'warning', 'message' => '[wp-observability] 1 further failure(s) dropped in this request.'], $lines[4]);
    }

    /** @return iterable<string, array{string, list<array{event: string}>}> */
    public static function servers(): iterable
    {
        yield 'under PHP-FPM' => ['fpm', [['event' => 'fastcgi_finish_request']]];
        yield 'without a finish-request function' => ['none', []];
    }

    /** @param list<array{event: string}> $finishRequest */
    #[Test]
    #[DataProvider('servers')]
    public function theLogRecordProcessorsFlushBeforeTheSpanProcessorsAfterTheResponse(string $server, array $finishRequest): void
    {
        $this->assertSame(
            [
                ['event' => 'plugin-shutdown'],
                ['event' => 'onEnd', 'name' => 'front'],
                ...$finishRequest,
                ['event' => 'forceFlush', 'processor' => 'log'],
                ['event' => 'forceFlush', 'processor' => 'span'],
            ],
            $this->runScript('errors/shutdown.php', $server),
        );
    }

    #[Test]
    public function aThrowingLogRecordProcessorKeepsNeitherTheNextOneNorTheSpansFromFlushing(): void
    {
        $lines = $this->runScript('errors/shutdown.php', 'fpm', '1');

        $this->assertSame(['plugin-shutdown', 'onEnd', 'fastcgi_finish_request', 'log', 'forceFlush', 'forceFlush'], \array_column($lines, 'event'));
        $this->assertSame(['log', 'span'], \array_column(\array_slice($lines, 4), 'processor'));
        $this->assertSame('error', $lines[3]['level'] ?? null);
        $this->assertStringContainsString('log forceFlush failure', (string) ($lines[3]['message'] ?? ''));
    }

    /** @return list<mixed> the JSON lines the child printed, decoded */
    private function runChild(string ...$arguments): array
    {
        return $this->runScript('bootstrap-shutdown.php', ...$arguments);
    }

    /**
     * @param string $script the child, relative to tests/fixtures
     * @return list<mixed> the JSON lines it printed, decoded
     */
    private function runScript(string $script, string ...$arguments): array
    {
        [$exitCode, $output, $errors] = $this->startChild($script, ...$arguments);

        $this->assertSame(0, $exitCode, $errors . $output); // the child explains an exit(1) on stdout
        $this->assertSame('', $errors);

        return \array_map(
            static fn (string $line): mixed => \json_decode($line, true, flags: \JSON_THROW_ON_ERROR),
            \explode("\n", \trim($output)),
        );
    }

    /** @return array{int, string, string} exit code, stdout, stderr */
    private function startChild(string $script, string ...$arguments): array
    {
        $root = \dirname(__DIR__, 2);

        // -n: no php.ini, so a host setting (Xdebug's start_with_request) cannot interfere.
        return Process::run([\PHP_BINARY, '-n', '-d', 'display_errors=stderr', $root . '/tests/fixtures/' . $script, $root . '/vendor/autoload.php', ...$arguments]);
    }
}
