<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Integration;

use n5s\WpObservability\Tests\Support\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What a test process cannot survive, in child processes (tests/fixtures/errors/capture.php): each case runs with the
 * package booted and without it, and what the site sees must not change: the same stderr, the same lines in the
 * error_log, the same exit code, the same error_get_last() for the stand-in of core's fatal handler. Then the package's
 * own side: its records and spans. PHP runs with -n and its settings as -d, whatever binary runs the suite.
 *
 * The cases load WordPress's hook API from tmp/wordpress, the install of the Mantle bootstrap: hence this suite.
 *
 * @phpstan-type Run array{exit: int, lines: list<array<string, mixed>>, stderr: string, log: string}
 */
final class ErrorHandlerShutdownTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!\is_file(\dirname(__DIR__, 2) . '/tmp/wordpress/wp-includes/plugin.php')) {
            self::fail('tmp/wordpress is missing: run this test through the Mantle bootstrap (composer test), which installs WordPress there.');
        }
    }

    /**
     * Symfony's CLI renderer measures strings with mbstring, or with iconv through the polyfill. Where both are shared
     * extensions (the distributions' packages), -n loads neither and the renderer ends the child on an undefined function.
     *
     * @return list<string>
     */
    private function mbstringSettings(): array
    {
        $file = \ini_get('extension_dir') . '/mbstring.' . \PHP_SHLIB_SUFFIX;

        return \extension_loaded('mbstring') && \is_file($file) ? ['extension=' . $file] : [];
    }

    /**
     * @return Run
     */
    private function runCase(string $mode, string $case, string ...$settings): array
    {
        $root = \dirname(__DIR__, 2);
        $log = (string) \tempnam(\sys_get_temp_dir(), 'wpobs-errors-');
        $arguments = [];
        foreach (['display_errors=stderr', 'log_errors=1', 'error_log=' . $log, 'error_reporting=-1', ...$settings] as $setting) {
            $arguments[] = '-d';
            $arguments[] = $setting;
        }
        try {
            [$exit, $output, $errors] = Process::run([\PHP_BINARY, '-n', ...$arguments, $root . '/tests/fixtures/errors/capture.php', $root . '/vendor/autoload.php', $mode, $case]);
            $written = (string) \file_get_contents($log); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local temporary file.
        } finally {
            \unlink($log); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- a local temporary file.
        }
        $lines = [];
        foreach (\explode("\n", \trim($output)) as $line) {
            $decoded = \str_starts_with($line, '{') ? \json_decode($line, true, flags: \JSON_THROW_ON_ERROR) : ['event' => 'output', 'text' => $line];
            $this->assertIsArray($decoded);
            /** @var array<string, mixed> $decoded */
            $lines[] = $decoded;
        }

        // The time PHP writes at the start of each log line.
        return ['exit' => $exit, 'lines' => $lines, 'stderr' => $errors, 'log' => (string) \preg_replace('~^\[[^]]+\] ~m', '', $written)];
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
     * @return array<string, mixed>
     */
    private function root(array $run): array
    {
        $spans = \array_values(\array_filter($this->lines($run, 'span'), static fn (array $span): bool => $span['name'] === 'front'));
        $this->assertCount(1, $spans);

        return $spans[0];
    }

    /**
     * Runs the case with and without the package and asserts what the site sees is the same.
     *
     * @return Run the run with the package
     */
    private function assertTransparent(string $case, string ...$settings): array
    {
        $without = $this->runCase('none', $case, ...$settings);
        $with = $this->runCase('package', $case, ...$settings);

        $this->assertSame($without['exit'], $with['exit'], 'the exit code');
        $this->assertSame($without['stderr'], $with['stderr'], 'what PHP prints');
        $this->assertSame($without['log'], $with['log'], 'what PHP logs');
        $this->assertSame(\array_column($this->lines($without, 'stand-in'), 'error'), \array_column($this->lines($with, 'stand-in'), 'error'), 'what the stand-in of core\'s handler reads');
        $this->assertSame($this->lines($without, 'output'), $this->lines($with, 'output'), 'what the case prints');
        $this->assertSame([], $this->lines($with, 'log'), 'no failure of the package');

        return $with;
    }

    /**
     * @param Run $run
     * @return list<string>
     */
    private function bodies(array $run): array
    {
        return \array_map(static fn (array $record): string => (string) $record['body'], $this->lines($run, 'record'));
    }

    #[Test]
    public function anUncaughtExceptionIsRecordedAndFailsTheRoot(): void
    {
        $run = $this->assertTransparent('uncaught');

        $this->assertSame(255, $run['exit']);
        $this->assertSame(['Uncaught RuntimeException: uncaught'], $this->bodies($run));
        $this->assertSame(21, $this->lines($run, 'record')[0]['severity']);
        $root = $this->root($run);
        $this->assertSame('Error', $root['status']);
        $this->assertSame('uncaught', $root['description']);
        $this->assertSame(['RuntimeException', 'uncaught', 5], \is_array($root['events']) ? $root['events'][0] : null);
    }

    #[Test]
    public function anOwnerThatRendersAndReturnsKeepsTheRequestSilent(): void
    {
        $run = $this->assertTransparent('owner-renders');

        $this->assertSame(0, $run['exit']);
        $this->assertSame('', $run['log']);
        $this->assertSame('', $run['stderr']);
        $this->assertCount(1, $this->lines($run, 'owner'));
        $this->assertSame(['Uncaught RuntimeException: rendered by the owner'], $this->bodies($run));
        $this->assertSame('Error', $this->root($run)['status']);
    }

    #[Test]
    public function aRecordedExceptionArrivingUncaughtIsOneRecord(): void
    {
        $run = $this->assertTransparent('recorded');

        $this->assertSame(['RuntimeException: recorded, then uncaught'], $this->bodies($run));
        $this->assertSame(17, $this->lines($run, 'record')[0]['severity']);
        $this->assertSame('Error', $this->root($run)['status']);
    }

    /**
     * Without the package Monolog's exception handler logs, then exits 255 itself: PHP logs nothing. With the package
     * below it, Monolog calls it, it rethrows the same object, and PHP's own handling runs: the line in the log and
     * core's page (design §16, the decided shape).
     */
    #[Test]
    public function underMonologThePackageBelowHandsTheExceptionBackToPhp(): void
    {
        $without = $this->runCase('none', 'monolog');
        $with = $this->runCase('package', 'monolog');

        $this->assertSame(255, $without['exit']);
        $this->assertSame(255, $with['exit']);
        $this->assertSame('', $without['log']);
        $this->assertStringStartsWith('PHP Fatal error:  Uncaught RuntimeException: under Monolog in ', $with['log']);
        $this->assertCount(1, $this->lines($without, 'monolog'));
        $this->assertSame(['Uncaught RuntimeException: under Monolog'], $this->bodies($with));
    }

    /** @return iterable<string, array{string, string, string}> the case, the type of its record, its body's start */
    public static function fatalCases(): iterable
    {
        yield 'an undefined function' => ['undefined-function', 'Error', 'Uncaught Error: Call to undefined function wpobs_errors_undefined_function()'];
        yield 'a parse error on include' => ['parse-error', 'ParseError', 'Uncaught ParseError: '];
        yield 'a compile error on include' => ['compile-error', 'E_COMPILE_ERROR', 'Fatal error: \'break\' not in the \'loop\' or \'switch\' context'];
        yield 'a timeout' => ['timeout', 'E_ERROR', 'Fatal error: Maximum execution time of 1 second exceeded'];
    }

    #[Test]
    #[DataProvider('fatalCases')]
    public function aFatalErrorIsOneRecordAndFailsTheRoot(string $case, string $type, string $body): void
    {
        $run = $this->assertTransparent($case);

        $this->assertSame(255, $run['exit']);
        $records = $this->lines($run, 'record');
        $this->assertCount(1, $records);
        $this->assertSame($type, $records[0]['type']);
        $this->assertStringStartsWith($body, (string) $records[0]['body']);
        $this->assertSame(21, $records[0]['severity']);
        $root = $this->root($run);
        $this->assertSame('Error', $root['status']);
        $this->assertSame($type, \is_array($root['attributes']) ? $root['attributes']['error.type'] : null);
    }

    #[Test]
    public function aUserErrorIsOneRecordOfSeverityErrorAndFailsTheRoot(): void
    {
        $run = $this->assertTransparent('user-error');

        $records = \array_values(\array_filter($this->lines($run, 'record'), static fn (array $record): bool => $record['type'] === 'E_USER_ERROR'));
        $this->assertCount(1, $records);
        $this->assertSame(17, $records[0]['severity']);
        $this->assertSame('Error: a user error', $records[0]['body']);
        // PHP 8.4 deprecates trigger_error() with E_USER_ERROR: the handler first receives an E_DEPRECATED.
        $this->assertCount(\PHP_VERSION_ID >= 80400 ? 2 : 1, $this->lines($run, 'record'));
        $root = $this->root($run);
        $this->assertSame('Error', $root['status']);
        $this->assertSame('E_USER_ERROR', \is_array($root['attributes']) ? $root['attributes']['error.type'] : null);
    }

    /** @return iterable<string, array{string}> */
    public static function outOfMemoryCases(): iterable
    {
        yield 'large allocations' => ['memory'];
        yield 'small allocations only' => ['memory-tight'];
    }

    #[Test]
    #[DataProvider('outOfMemoryCases')]
    public function anOutOfMemoryErrorIsRecordedAfterTheStandInAndRaisesTheLimitOnce(string $case): void
    {
        $run = $this->assertTransparent($case, 'memory_limit=32M');

        $this->assertSame(255, $run['exit']);
        $this->assertCount(1, $this->lines($run, 'stand-in'));
        $records = $this->lines($run, 'record');
        $this->assertCount(1, $records);
        $this->assertStringStartsWith('Fatal error: Allowed memory size of 33554432 bytes exhausted', (string) $records[0]['body']);
        $this->assertSame('Error', $this->root($run)['status']);
        $this->assertSame([(string) (37 * 1024 * 1024)], \array_column($this->lines($run, 'last'), 'memory_limit'));
    }

    /**
     * The worst an exhaustion leaves: the heap full to its last page and small bin when the fatal read starts (a shutdown
     * function registered before the boot fills it), and full again after core's handler, the stand-in filling it once
     * it has printed. The first half of the reserve is what the read and the registration of the final step have; the
     * second, what the final step has until it raises the limit. Without the reserve, with a first half smaller than the
     * read needs, with the reserve freed after error_get_last(), or with the limit raised after the ends, a second fatal
     * error kills the request and nothing leaves.
     */
    #[Test]
    public function anOutOfMemoryErrorOnAFullHeapIsStillRecordedAndTheLimitRaised(): void
    {
        $without = $this->runCase('none', 'memory-full', 'memory_limit=32M');
        $with = $this->runCase('package', 'memory-full', 'memory_limit=32M');

        $this->assertSame([], $this->lines($without, 'stand-in'), 'without the package, core\'s handler finds nothing left either');
        $this->assertSame(255, $with['exit']);
        $this->assertSame(1, \substr_count($with['stderr'], 'Fatal error: '), 'no second fatal error: ' . $with['stderr']);
        $this->assertSame([\E_ERROR], \array_column(\array_column($this->lines($with, 'stand-in'), 'error'), 'type'), 'what the read leaves is core\'s handler\'s');
        $records = $this->lines($with, 'record');
        $this->assertCount(1, $records);
        $this->assertStringStartsWith('Fatal error: Allowed memory size of 33554432 bytes exhausted', (string) $records[0]['body']);
        $this->assertSame('Error', $this->root($with)['status']);
        // The heap's size when the stand-in filled it, plus the raise.
        $limit = (int) \array_column($this->lines($with, 'last'), 'memory_limit')[0];
        $this->assertGreaterThan(37 * 1024 * 1024, $limit);
    }

    /** With ini_set() disabled, the raise fails inside Rescue: logged once, and the record still leaves. */
    #[Test]
    public function aDisabledIniSetIsLoggedAndTheOutOfMemoryRecordStillLeaves(): void
    {
        $run = $this->runCase('package', 'memory', 'memory_limit=32M', 'disable_functions=ini_set');

        $this->assertSame(255, $run['exit']);
        $logs = $this->lines($run, 'log');
        $this->assertCount(1, $logs);
        $this->assertStringContainsString('Call to undefined function ini_set()', (string) $logs[0]['message']);
        $this->assertCount(1, $this->lines($run, 'record'));
        $this->assertSame(['32M'], \array_column($this->lines($run, 'last'), 'memory_limit'));
    }

    /** The captured errors end last: what a site's span processor raises while the final step closes a phase is kept. */
    #[Test]
    public function anErrorRaisedWhileTheFinalStepClosesAPhaseIsRecorded(): void
    {
        $run = $this->runCase('package', 'warning-at-phase-end');

        $this->assertSame(0, $run['exit']);
        $this->assertSame(['Warning: raised while the phase ends'], $this->bodies($run));
        $this->assertSame([], $this->lines($run, 'log'));
    }

    /**
     * Symfony's handler registered after the boot, the package registered again above it: the warning becomes its
     * ErrorException, thrown through the package's frame. Symfony takes the package's exception handler below it for a
     * custom one in charge of logging, which it calls; that one rethrows, and Symfony renders without writing PHP's log
     * line it writes as the root handler (a limit of the design, §16).
     */
    #[Test]
    public function anOwnerInTheMiddleTurnsTheWarningIntoItsExceptionAndTheRequestFails(): void
    {
        $without = $this->runCase('none', 'owner-middle', ...$this->mbstringSettings());
        $with = $this->runCase('package', 'owner-middle', ...$this->mbstringSettings());

        $this->assertSame($without['exit'], $with['exit']);
        $this->assertSame(\array_column($this->lines($without, 'stand-in'), 'error'), \array_column($this->lines($with, 'stand-in'), 'error'));
        $this->assertStringStartsWith('PHP Fatal error:  Uncaught ErrorException: Warning: Undefined array key "missing"', $without['log']);
        $this->assertSame('', $with['log']);
        $records = $this->lines($with, 'record');
        $this->assertCount(1, $records);
        $this->assertSame(['Warning: Undefined array key "missing"', 13], [$records[0]['body'], $records[0]['severity']]);
        $root = $this->root($with);
        $this->assertSame('Error', $root['status']);
        $this->assertSame('Warning: Undefined array key "missing"', $root['description']);
        $this->assertSame('ErrorException', \is_array($root['attributes']) ? $root['attributes']['error.type'] : null);
    }

    /**
     * The owner's exit leaves no finally to run: what a later shutdown function raises is still captured.
     */
    #[Test]
    public function afterAnExceptionHandlerThatExitsTheShutdownCodeIsStillCaptured(): void
    {
        $run = $this->assertTransparent('owner-exits');

        $this->assertSame(255, $run['exit']);
        $this->assertCount(1, $this->lines($run, 'owner'));
        $this->assertSame(['Uncaught RuntimeException: handed to an owner that exits', 'Warning: raised at shutdown'], $this->bodies($run));
    }

    /**
     * Symfony's shutdown function runs after the fatal read and hands the same fatal error to the exception handlers, the
     * package's among them, as its FatalError: one record, and the root keeps the error's type.
     */
    #[Test]
    public function aFatalErrorAnOwnerHandsOnAgainIsOneRecord(): void
    {
        $without = $this->runCase('none', 'owner-fatal', ...$this->mbstringSettings());
        $with = $this->runCase('package', 'owner-fatal', ...$this->mbstringSettings());

        $this->assertSame($without['exit'], $with['exit']);
        $this->assertSame(\array_column($this->lines($without, 'stand-in'), 'error'), \array_column($this->lines($with, 'stand-in'), 'error'));
        $records = $this->lines($with, 'record');
        $this->assertCount(1, $records);
        $this->assertSame('E_COMPILE_ERROR', $records[0]['type']);
        $root = $this->root($with);
        $this->assertSame('Error', $root['status']);
        $this->assertSame('E_COMPILE_ERROR', \is_array($root['attributes']) ? $root['attributes']['error.type'] : null);
        $this->assertSame(1, \is_array($root['attributes']) ? $root['attributes']['php.error.count'] : null);
    }

    #[Test]
    public function aThirdPartyPoppingTheTopIsFollowedByARegistrationAtTheNextCheck(): void
    {
        $run = $this->assertTransparent('pop-top');

        $this->assertSame([true], \array_column($this->lines($run, 'top'), 'closure'));
        $this->assertCount(1, $this->lines($run, 'link'));
        $records = $this->lines($run, 'record');
        $this->assertSame(['Warning: after the pop'], $this->bodies($run));
        $this->assertArrayNotHasKey('log_count', \is_array($records[0]['attributes']) ? $records[0]['attributes'] : []);
    }

    /**
     * Pins a hazard the package shares with every persistent handler (Query Monitor's, Sentry's): a handler pushed for a
     * moment around a point where the package registers again is popped blindly, which removes the package's
     * registration, and the temporary handler stays for the rest of the request. Hers swallows: the later warning is
     * neither printed nor recorded. No repair: guessing which handler a third party meant to pop would remove handlers
     * the package does not own (docs/errors.md, Limits).
     */
    #[Test]
    public function aTemporaryHandlerSpanningARegistrationStaysForTheRestOfTheRequest(): void
    {
        $without = $this->runCase('none', 'temporary-handler');
        $with = $this->runCase('package', 'temporary-handler');

        $this->assertStringContainsString('Warning: after the temporary handler', $without['stderr']);
        $this->assertSame('', $with['stderr']);
        $this->assertSame('', $with['log']);
        $this->assertSame([], $this->lines($with, 'record'));
        $this->assertSame([], $this->lines($with, 'log'));
    }

    #[Test]
    public function aLateBootIsOnTopAtOnceAndReadsTheFatalAfterTheStandIn(): void
    {
        $early = $this->runCase('package', 'compile-error');
        $late = $this->runCase('late', 'compile-error');
        $without = $this->runCase('none', 'compile-error');

        $this->assertSame(['Error'], \array_column($this->lines($early, 'stand-in'), 'root'), 'booted first, the fatal read runs before the stand-in');
        $this->assertSame(['Unset'], \array_column($this->lines($late, 'stand-in'), 'root'), 'booted late, it runs after');
        $this->assertSame([$without['exit'], $without['stderr'], $without['log']], [$late['exit'], $late['stderr'], $late['log']]);
        $this->assertCount(1, $this->lines($late, 'record'));
        $this->assertSame(['Warning: a warning'], $this->bodies($this->runCase('late', 'warning')));
    }

    /** @return iterable<string, array{string, int}> */
    public static function laterShutdownFunctions(): iterable
    {
        yield 'an exit' => ['exit-later', 3];
        yield 'a fatal error' => ['fatal-later', 255];
        yield 'an uncaught exception' => ['uncaught-later', 255];
    }

    #[Test]
    #[DataProvider('laterShutdownFunctions')]
    public function aLaterShutdownFunctionThatEndsTheScriptCostsTheExportOnly(string $case, int $exit): void
    {
        $run = $this->assertTransparent($case);

        $this->assertSame($exit, $run['exit']);
        $this->assertSame([], $this->lines($run, 'record'));
        $this->assertSame([], $this->lines($run, 'span'));
    }

    #[Test]
    public function anArgumentReachesPhpsLogAsWithoutThePackageAndNothingThePackageExports(): void
    {
        $run = $this->assertTransparent('arguments', 'zend.exception_ignore_args=0');

        $this->assertStringContainsString('p4ssw0rd-secret', $run['log']);
        $this->assertSame(['Warning: a warning down the stack', 'Uncaught RuntimeException: uncaught down the stack'], $this->bodies($run));
        $exported = [...$this->lines($run, 'record'), ...$this->lines($run, 'span')];
        $this->assertCount(3, $exported);
        $this->assertStringNotContainsString('p4ssw0rd-secret', \json_encode($exported, \JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function theBootChangesNoSetting(): void
    {
        $without = $this->runCase('none', 'settings');
        $with = $this->assertTransparent('settings');

        $settings = static fn (array $run): array => \array_map(
            static fn (array $line): array => \array_diff_key($line, ['error_log' => true]),
            \array_values(\array_filter($run['lines'], static fn (array $line): bool => $line['event'] === 'settings')),
        );
        $this->assertSame($settings($without), $settings($with));
        $this->assertSame(['Warning: a warning'], $this->bodies($with));
    }
}
