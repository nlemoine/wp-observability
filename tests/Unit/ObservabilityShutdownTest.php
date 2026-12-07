<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit;

use n5s\WpObservability\Tests\Support\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A callback that exits ends the request inside trace(): the call is observed in a child PHP process that loads the
 * Composer autoloader only, with the phase chain on (tests/fixtures/observability-shutdown.php). Where the cut span lands
 * proves that CustomCollector is wired on an exported trace only, and ahead of the phase collector, on the start of
 * shutdown as in handleShutdown(). Infection cannot see this coverage.
 */
final class ObservabilityShutdownTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function actions(): iterable
    {
        yield 'with the shutdown action' => ['1'];
        yield 'before WordPress registers the shutdown action' => ['0'];
    }

    #[Test]
    #[DataProvider('actions')]
    public function aCallbackThatExitsIsRecordedOnceInsideThePhaseItRanIn(string $action): void
    {
        $spans = $this->spans($this->runChild('exit', $action));

        $this->assertSame('wp.bootstrap', $spans['outer']['parent'], 'recorded before the phase closed, which adopts it');
        $this->assertGreaterThanOrEqual($spans['wp.bootstrap']['start'], $spans['outer']['start']);
        // Without the action handleShutdown() reads the clock for each end, the call's first; with it, both end at the mark.
        $this->assertLessThanOrEqual($spans['wp.bootstrap']['end'], $spans['outer']['end']);
        if ($action === '1') {
            $this->assertSame($spans['wp.bootstrap']['end'], $spans['outer']['end'], 'ended at the mark the phase closed on');
        }
    }

    #[Test]
    #[DataProvider('actions')]
    public function nestedCallsThatExitAreRecordedInnermostFirstAndNest(string $action): void
    {
        $lines = $this->runChild('nested', $action);
        $spans = $this->spans($lines);

        $this->assertSame('outer', $spans['inner']['parent']);
        $this->assertSame('wp.bootstrap', $spans['outer']['parent']);
        $this->assertSame($spans['outer']['end'], $spans['inner']['end']);
        $names = \array_column(\array_filter($lines, static fn (array $line): bool => $line['event'] === 'onEnd'), 'name');
        $this->assertLessThan(\array_search('outer', $names, true), \array_search('inner', $names, true), 'innermost first');
    }

    #[Test]
    #[DataProvider('actions')]
    public function aCallThatExitsInsideALiveWorkSpanIsRecordedInIt(string $action): void
    {
        $spans = $this->spans($this->runChild('work', $action));

        $this->assertSame('wp.rest.dispatch', $spans['outer']['parent']);
    }

    #[Test]
    public function aCallbackThatFiresTheShutdownActionThenReturnsIsCutAtTheAction(): void
    {
        $lines = $this->runChild('by-hand', '1');
        $spans = $this->spans($lines);

        $this->assertContains(['event' => 'callback-returned'], $lines);
        $this->assertSame('wp.bootstrap', $spans['outer']['parent']);
        $this->assertSame($spans['wp.bootstrap']['end'], $spans['outer']['end'], 'not at its return');
    }

    #[Test]
    public function aCallMadeDuringTheShutdownActionIsRecordedInIt(): void
    {
        $spans = $this->spans($this->runChild('during', '1'));

        $this->assertSame('wp.shutdown', $spans['during']['parent']);
    }

    #[Test]
    #[DataProvider('actions')]
    public function aCallMadeAfterTheFinalStepRunsItsCallbackAndRecordsNothing(string $action): void
    {
        $lines = $this->runChild('after-finish', $action);

        $this->assertSame(['event' => 'late-callback'], \end($lines));
        $this->assertArrayNotHasKey('late', $this->spans($lines));
    }

    #[Test]
    public function onATraceNobodyReceivesACallThatExitsRecordsNothing(): void
    {
        $spans = $this->spans($this->runChild('exit', '1', '1'));

        $this->assertArrayHasKey('wp.bootstrap', $spans);
        $this->assertArrayNotHasKey('outer', $spans);
    }

    /** @return iterable<string, array{string}> */
    public static function contexts(): iterable
    {
        yield 'a front request' => [''];
        yield 'rest' => ['rest'];
        yield 'cron' => ['cron'];
        yield 'ajax' => ['ajax'];
        yield 'admin' => ['admin'];
        yield 'xmlrpc' => ['xmlrpc'];
        yield 'login' => ['login'];
    }

    #[Test]
    #[DataProvider('contexts')]
    public function theNameTheSiteSetWinsOverTheNamerOfTheContextAtTheEnd(string $context): void
    {
        $lines = $this->runChild('named', '1', '0', $context);

        $root = \array_values(\array_filter($lines, static fn (array $line): bool => $line['event'] === 'onEnd' && $line['parent_span_id'] === null));
        $this->assertCount(1, $root);
        $this->assertSame('x', $root[0]['name'], 'Observability names the root after every built-in namer');
        $this->assertSame('/x', $root[0]['route']);
    }

    #[Test]
    public function onAPageCacheHitACallThatExitsLandsInsideTheDropinSpan(): void
    {
        $spans = $this->spans($this->runChild('page-cache', '0'));

        $this->assertSame('advanced-cache.php', $spans['cached-page']['parent'], 'closed first, so the drop-in span adopts it');
        $this->assertSame('wp.bootstrap', $spans['advanced-cache.php']['parent']);
    }

    #[Test]
    public function aFailingRecordOfTheOpenCallsInTheFinalStepIsContained(): void
    {
        $lines = $this->runChild('failing-end', '0', allowLogs: true);

        $logs = \array_values(\array_filter($lines, static fn (array $line): bool => $line['event'] === 'log'));
        $this->assertCount(1, $logs);
        $this->assertSame('error', $logs[0]['level']);
        $this->assertStringContainsString('inner failure', (string) $logs[0]['message']);
        $this->assertContains(['event' => 'forceFlush'], $lines, 'the final step went on');
        $spans = $this->spans($lines);
        $this->assertSame('outer', $spans['inner']['parent']);
        $this->assertArrayHasKey('wp.bootstrap', $spans);
    }

    /**
     * @param list<array<string, mixed>> $lines
     * @return array<string, array{start: int, end: int, parent: ?string}> each span by name, with its parent's name
     */
    private function spans(array $lines): array
    {
        $names = [];
        foreach ($lines as $line) {
            if ($line['event'] === 'onEnd') {
                $names[$line['span_id']] = $line['name'];
            }
        }
        $spans = [];
        foreach ($lines as $line) {
            if ($line['event'] !== 'onEnd') {
                continue;
            }
            $this->assertArrayNotHasKey($line['name'], $spans, $line['name'] . ' recorded once');
            $spans[$line['name']] = ['start' => $line['start'], 'end' => $line['end'], 'parent' => $names[$line['parent_span_id'] ?? ''] ?? null];
        }

        return $spans;
    }

    /** @return list<array<string, mixed>> the JSON lines the child printed, decoded; none of them a log record */
    private function runChild(string $scenario, string $action, string $unsampled = '0', string $context = '', bool $allowLogs = false): array
    {
        $root = \dirname(__DIR__, 2);
        // -n: no php.ini, so a host setting (Xdebug's start_with_request) cannot interfere.
        [$exitCode, $output, $errors] = Process::run([\PHP_BINARY, '-n', '-d', 'display_errors=stderr', $root . '/tests/fixtures/observability-shutdown.php', $root . '/vendor/autoload.php', $scenario, $action, $unsampled, $context]);

        $this->assertSame(0, $exitCode, $errors . $output);
        $this->assertSame('', $errors);
        $lines = [];
        foreach (\explode("\n", \trim($output)) as $line) {
            $decoded = \json_decode($line, true, flags: \JSON_THROW_ON_ERROR);
            $this->assertIsArray($decoded);
            if (!$allowLogs) {
                $this->assertNotSame('log', $decoded['event'] ?? null, $line);
            }
            $lines[] = $decoded;
        }

        return $lines;
    }
}
