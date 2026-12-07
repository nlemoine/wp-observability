<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Monolog;

use n5s\WpObservability\Tests\Support\Process;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A Monolog BufferHandler around the package's Monolog handler, in child processes (tests/fixtures/monolog/buffer.php)
 * that end the way a request does. BufferHandler registers its close() as a PHP shutdown function at its first record;
 * the package ends the request from a shutdown function it registers once PHP runs them, after every one registered
 * during the request. Runs under the installed Monolog: 2 in the main suite, 3 in the monolog-3 CI job.
 *
 * @phpstan-type Run array{exit: int, lines: list<array<string, mixed>>, stderr: string}
 */
final class BufferHandlerShutdownTest extends TestCase
{
    /** @return Run */
    private function runCase(string $case): array
    {
        $root = \dirname(__DIR__, 3);
        [$exit, $output, $errors] = Process::run([\PHP_BINARY, '-n', '-d', 'display_errors=stderr', '-d', 'error_reporting=-1', $root . '/tests/fixtures/monolog/buffer.php', $root . '/vendor/autoload.php', $case]);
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
     * @return list<string>
     */
    private function events(array $run): array
    {
        return \array_map(static fn (array $line): string => (string) $line['event'], $run['lines']);
    }

    /**
     * @param Run $run
     * @return list<array<string, mixed>> each scope of the logs request: its scope and its records
     */
    private function scopeLogs(array $run): array
    {
        $requests = \array_values(\array_filter($run['lines'], static fn (array $line): bool => $line['event'] === 'request'));
        $this->assertCount(1, $requests);
        $this->assertSame('/v1/logs', $requests[0]['path']);
        $body = $requests[0]['body'];
        $this->assertIsArray($body);
        $this->assertIsArray($body['resourceLogs']);
        $this->assertIsArray($body['resourceLogs'][0]);
        $scopeLogs = $body['resourceLogs'][0]['scopeLogs'];
        $this->assertIsArray($scopeLogs);

        /** @var list<array<string, mixed>> $scopeLogs */
        return $scopeLogs;
    }

    /** @param Run $run */
    private function assertExported(array $run): void
    {
        $this->assertSame(0, $run['exit'], $run['stderr']);
        $this->assertSame('', $run['stderr']);
        $scopeLogs = $this->scopeLogs($run);
        $this->assertCount(1, $scopeLogs);
        $this->assertSame(['name' => 'orders'], $scopeLogs[0]['scope']);
        $records = $scopeLogs[0]['logRecords'];
        $this->assertIsArray($records);
        $this->assertSame(['INFO', 'WARNING'], \array_column($records, 'severityText'));
        $this->assertSame([['stringValue' => 'Order placed'], ['stringValue' => 'Stock low']], \array_column($records, 'body'));
        $this->assertSame([], \array_values(\array_filter($run['lines'], static fn (array $line): bool => $line['event'] === 'log')), 'no failure of the package');
    }

    #[Test]
    public function aBufferFilledDuringTheRequestIsReleasedBeforeTheFinalStepAndExported(): void
    {
        $run = $this->runCase('request');

        $this->assertSame(['end-of-script', 'released', 'released', 'request'], $this->events($run));
        $this->assertExported($run);
    }

    #[Test]
    public function aBufferTheSiteFlushesDuringTheRequestIsExportedToo(): void
    {
        $run = $this->runCase('flushed');

        $this->assertSame(['released', 'released', 'end-of-script', 'request'], $this->events($run));
        $this->assertExported($run);
    }

    /**
     * A BufferHandler whose first record comes from a shutdown function registers its close() after the package's final
     * step: its records are released once the export is done, and are not exported. The record the PSR-3 logger took
     * during the request is, which shows the final step ran before the release.
     */
    #[Test]
    public function aBufferFirstFilledDuringShutdownIsReleasedAfterTheFinalStepAndLost(): void
    {
        $run = $this->runCase('shutdown');

        $this->assertSame(0, $run['exit'], $run['stderr']);
        $this->assertSame('', $run['stderr']);
        $this->assertSame(['site-shutdown', 'request', 'released', 'released'], $this->events($run));
        $scopeLogs = $this->scopeLogs($run);
        $this->assertCount(1, $scopeLogs, 'the package\'s scope alone: no record of the channel');
        $this->assertSame([['stringValue' => 'Request served']], \array_column((array) $scopeLogs[0]['logRecords'], 'body'));
        $this->assertSame([], \array_values(\array_filter($run['lines'], static fn (array $line): bool => $line['event'] === 'log')), 'no failure of the package');
    }
}
