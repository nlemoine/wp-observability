<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Integration;

use Composer\InstalledVersions;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Export\Otlp\Signal;
use n5s\WpObservability\Spool\FileSpool;
use n5s\WpObservability\Tests\Support\Process;
use n5s\WpObservability\Trace\ResourceInfo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The real WP-CLI on a minimal install (tests/fixtures/wp-cli/): each test runs `wp` in a child process and reads
 * the JSON lines the fixture prints. The child is isolated from the developer's WP-CLI setup (its own HOME,
 * config file, packages and cache directories, a working directory with no wp-cli.yml above it). Infection cannot
 * see this coverage: Bootstrap's CLI branch and WpCliCollector's default resolver and putenv() stay unmutated by
 * design rather than through a test-only API (BootstrapShutdownTest's precedent).
 */
final class WpCliRequestTest extends TestCase
{
    private const string TRACE = '4bf92f3577b34da6a3ce929d0e0e4736';

    private const string PARENT = '00f067aa0ba902b7';

    /** The endpoint a case sets for the fixture's client, which prints each request and never sends it. */
    private const string ENDPOINT = 'http://collector.test:4318';

    private string $home;

    protected function setUp(): void
    {
        parent::setUp();
        $this->home = \sys_get_temp_dir() . '/wpobs-wp-cli-' . \bin2hex(\random_bytes(4));
        \mkdir($this->home . '/packages', 0777, true); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- a test's temporary directory, not a WordPress file.
        \touch($this->home . '/config.yml'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- a test's temporary directory, not a WordPress file.
    }

    protected function tearDown(): void
    {
        $paths = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->home, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_PATHNAME),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($paths as $path) {
            if (\is_dir($path)) {
                \rmdir($path); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- a test's temporary directory, not a WordPress file.
                continue;
            }
            \unlink($path); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- a test's temporary directory, not a WordPress file.
        }
        \rmdir($this->home); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- a test's temporary directory, not a WordPress file.
        parent::tearDown();
    }

    /**
     * @param list<string>          $arguments after the global ones
     * @param array<string, string> $env       added to the isolated environment
     * @param list<string>          $settings  PHP ini settings ("name=value") for this process only, each passed with
     *                                         -d: a runcommand() child does not inherit them
     * @param bool                  $logs      whether the case expects lines of the package's logger, which it then
     *                                         asserts itself
     * @return array{int, list<array<string, mixed>>, string, string} exit code, the decoded JSON lines, stderr, the rest
     *         of stdout
     */
    private function wp(array $arguments, array $env = [], array $settings = [], bool $logs = false): array
    {
        $root = \dirname(__DIR__, 2);
        $fixture = $root . '/tests/fixtures/wp-cli';
        // The fixture's wp-includes/plugin.php requires the test WordPress install's own file.
        if (!\is_file($root . '/tmp/wordpress/wp-includes/plugin.php')) {
            self::fail('tmp/wordpress is missing: run this test through the Mantle bootstrap (composer test), which installs WordPress there.');
        }
        $parameters = [];
        foreach ($settings as $setting) {
            $parameters[] = '-d';
            $parameters[] = $setting;
        }
        // The ini files PHP is told to load, as in the test process: WP-CLI needs the extensions they enable.
        $ini = [];
        foreach (['PHPRC', 'PHP_INI_SCAN_DIR'] as $name) {
            $value = \getenv($name);
            if (\is_string($value)) {
                $ini[$name] = $value;
            }
        }
        [$exitCode, $output, $errors] = Process::run(
            // No -n, unlike the other child-process tests: WP-CLI needs the extensions php.ini loads.
            [\PHP_BINARY, '-d', 'display_errors=stderr', ...$parameters, $root . '/vendor/wp-cli/wp-cli/php/boot-fs.php', '--path=' . $fixture, '--require=' . $fixture . '/commands.php', ...$arguments],
            [
                'HOME' => $this->home,
                'PATH' => (string) \getenv('PATH'),
                ...$ini,
                // Xdebug, when loaded, must not start a debug session for each run. The variable rather than
                // -d xdebug.mode=off: runcommand() starts its child without this process's -d flags, and Xdebug 3
                // lets the variable win over the ini setting.
                'XDEBUG_MODE' => 'off',
                'WP_CLI_CONFIG_PATH' => $this->home . '/config.yml',
                'WP_CLI_PACKAGES_DIR' => $this->home . '/packages',
                'WP_CLI_CACHE_DIR' => $this->home . '/cache',
                'WP_CLI_DISABLE_AUTO_CHECK_UPDATE' => '1',
                ...$env,
            ],
            $this->home,
        );
        // A warning from the package's own code reaching PHP: a failure the package did not contain.
        $this->assertStringNotContainsString($root . '/src/', $errors, 'no uncontained package warning');
        $lines = [];
        $text = '';
        foreach (\explode("\n", $output) as $line) {
            if (\str_starts_with($line, '{')) {
                $lines[] = \json_decode($line, true, flags: \JSON_THROW_ON_ERROR);
                continue;
            }
            $text .= $line . "\n";
            // WP-CLI's "Success:" lines, and the notices of a launched runcommand() child, which runs without
            // -d display_errors=stderr: the package's own warnings would land here.
            $this->assertStringNotContainsString($root . '/src/', $line, 'no uncontained package warning in a launched child');
        }
        // The fixture prints every line of the package's logger: no other case may log, whatever it asserts next.
        if (!$logs) {
            $this->assertSame([], $this->events($lines, 'log'), "no failure logged\n" . $errors);
        }

        return [$exitCode, $lines, $errors, $text];
    }

    /**
     * @param list<array<string, mixed>> $lines
     * @return list<array<string, mixed>>
     */
    private function events(array $lines, string $event): array
    {
        return \array_values(\array_filter($lines, static fn (array $line): bool => $line['event'] === $event));
    }

    /**
     * @param list<array<string, mixed>> $spans
     * @return array<string, mixed>
     */
    private function span(array $spans, string $name): array
    {
        foreach ($spans as $span) {
            if ($span['name'] === $name) {
                return $span;
            }
        }
        self::fail(\sprintf('No span named "%s" in: %s', $name, \implode(', ', \array_column($spans, 'name'))));
    }

    /**
     * @param list<array<string, mixed>> $spans
     * @return list<array<string, mixed>> every span named $name
     */
    private function spans(array $spans, string $name): array
    {
        return \array_values(\array_filter($spans, static fn (array $span): bool => $span['name'] === $name));
    }

    #[Test]
    public function aRunIsNamedAfterItsCommandWithoutItsArguments(): void
    {
        // A forwarded header left in the environment, which the CLI's $_SERVER holds: the fixture lists it.
        [$exitCode, $lines, $errors] = $this->wp(['wpobs-test', 'ok', 'secret-value', '--token=secret-option'], ['HTTP_X_FORWARDED_FOR' => '198.51.100.1']);

        $this->assertSame(0, $exitCode, $errors);
        $spans = $this->events($lines, 'span');
        $root = $this->span($spans, 'wp wpobs-test ok');
        $this->assertSame('Internal', $root['kind']);
        $this->assertNull($root['parent_span_id']);
        $attributes = $root['attributes'];
        $this->assertIsArray($attributes);
        $this->assertSame('wpcli', $attributes['wp.context']);
        $this->assertSame('wpobs-test ok', $attributes['wp.cli.command']);
        $this->assertSame($root['pid'], $attributes['process.pid']);
        // The fixture turns on withClientAddress() and lists user-agent and x-forwarded-for.
        foreach (['http.request.method', 'http.request.method_original', 'url.path', 'url.scheme', 'server.address', 'server.port', 'http.response.status_code', 'client.address', 'user_agent.original', 'http.request.header.user-agent', 'http.request.header.x-forwarded-for'] as $absent) {
            $this->assertArrayNotHasKey($absent, $attributes, 'WP-CLI fakes an HTTP request; the root does not describe it');
        }
        $this->assertStringNotContainsString('198.51.100.1', \json_encode($spans, \JSON_THROW_ON_ERROR));
        $command = $this->span($spans, 'wp.cli');
        $this->assertSame('Internal', $command['kind']);
        $this->assertSame($root['span_id'], $command['parent_span_id'], 'WordPress never loads: wp.bootstrap reserves no phase id');
        $this->assertStringNotContainsString('secret', \json_encode($spans, \JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function theUrlGivesTheHostButNotThePort(): void
    {
        [$exitCode, $lines, $errors] = $this->wp(['--url=https://shop.example.com', 'wpobs-test', 'ok']);

        $this->assertSame(0, $exitCode, $errors);
        $attributes = $this->span($this->events($lines, 'span'), 'wp wpobs-test ok')['attributes'];
        $this->assertIsArray($attributes);
        $this->assertSame('shop.example.com', $attributes['server.address']);
        $this->assertArrayNotHasKey('server.port', $attributes, 'WP-CLI sets SERVER_PORT to 80 for any --url without a port');
    }

    #[Test]
    public function serverTimingBuildsNothingForARun(): void
    {
        // The fixture's wp-config.php calls withServerTiming(), as the README's example does.
        [$exitCode, $lines, $errors] = $this->wp(['wpobs-test', 'ok']);

        $this->assertSame(0, $exitCode, $errors);
        $boots = $this->events($lines, 'boot');
        $this->assertCount(1, $boots);
        $this->assertSame([], $boots[0]['processors'], 'no header can leave a WP-CLI run: no ServerTimingProcessor');
    }

    #[Test]
    public function aRunSendsNoTraceContextHeaderAndPrintsNoMeta(): void
    {
        // The fixture's wp-config.php also calls both meta options, and records what the boot passes to header().
        [$exitCode, $lines, $errors] = $this->wp(['wpobs-test', 'ok'], ['OTEL_EXPERIMENTAL_RESPONSE_PROPAGATORS' => 'servertiming']);

        $this->assertSame(0, $exitCode, $errors);
        $boots = $this->events($lines, 'boot');
        $this->assertCount(1, $boots);
        $this->assertSame([], $boots[0]['headers'], 'no header can leave a WP-CLI run');
        $this->assertFalse($boots[0]['meta'], 'a WP-CLI run has no head');
    }

    #[Test]
    public function anIncomingTraceparentParentsTheRun(): void
    {
        [$exitCode, $lines, $errors] = $this->wp(['wpobs-test', 'ok'], ['TRACEPARENT' => '00-' . self::TRACE . '-' . self::PARENT . '-01']);

        $this->assertSame(0, $exitCode, $errors);
        $root = $this->span($this->events($lines, 'span'), 'wp wpobs-test ok');
        $this->assertSame(self::TRACE, $root['trace_id']);
        $this->assertSame(self::PARENT, $root['parent_span_id']);
    }

    #[Test]
    public function anHttpTraceparentVariableDoesNotParentTheRun(): void
    {
        // The CLI copies the environment into $_SERVER, where Request reads HTTP_TRACEPARENT: a WP-CLI run ignores it.
        $trace = '0af7651916cd43dd8448eb211c80319c';
        [$exitCode, $lines, $errors] = $this->wp(['wpobs-test', 'ok'], ['HTTP_TRACEPARENT' => '00-' . $trace . '-b7ad6b7169203331-01']);

        $this->assertSame(0, $exitCode, $errors);
        $root = $this->span($this->events($lines, 'span'), 'wp wpobs-test ok');
        $this->assertNull($root['parent_span_id']);
        $this->assertNotSame($trace, $root['trace_id']);
    }

    #[Test]
    public function aStatusSetByTheCommandIsNotReported(): void
    {
        [$exitCode, $lines, $errors] = $this->wp(['wpobs-test', 'status']);

        $this->assertSame(0, $exitCode, $errors);
        $root = $this->span($this->events($lines, 'span'), 'wp wpobs-test status');
        $this->assertIsArray($root['attributes']);
        $this->assertArrayNotHasKey('http.response.status_code', $root['attributes'], 'a WP-CLI run is no HTTP request');
        $this->assertNotSame('Error', $root['status']);
    }

    #[Test]
    public function aFailingCommandIsStillExported(): void
    {
        [$exitCode, $lines, $errors] = $this->wp(['wpobs-test', 'fail']);

        $this->assertSame(1, $exitCode, $errors);
        $spans = $this->events($lines, 'span');
        $root = $this->span($spans, 'wp wpobs-test fail');
        $command = $this->span($spans, 'wp.cli');
        $this->assertSame($root['span_id'], $command['parent_span_id']);
        $this->assertSame($root['end'], $command['end'], 'wp.cli closed with the root by Tracer::end()');
    }

    #[Test]
    public function wpShutdownOpensUnderTheRootOnceWpCliHasEnded(): void
    {
        [$exitCode, $lines, $errors] = $this->wp(['wpobs-test', 'shutdown']);

        $this->assertSame(1, $exitCode, $errors);
        $spans = $this->events($lines, 'span');
        $root = $this->span($spans, 'wp wpobs-test shutdown');
        $command = $this->span($spans, 'wp.cli');
        $shutdown = $this->span($spans, 'wp.shutdown');
        $this->assertSame($root['span_id'], $command['parent_span_id']);
        $this->assertSame($root['span_id'], $shutdown['parent_span_id'], 'wp.cli closed on shutdown:start before wp.shutdown opened');
        $this->assertLessThanOrEqual($shutdown['start'], $command['end']);
        $this->assertIsArray($root['attributes']);
        $this->assertIsInt($root['attributes']['php.memory.peak_bytes'] ?? null, 'the root counters are written under WP-CLI too, at the end of the shutdown action');
        $this->assertArrayNotHasKey('wp.db.num_queries', $root['attributes'], 'no wpdb: the fixture never loads WordPress');
        if (!\ZEND_THREAD_SAFE) {
            // A float on the root; the fixture's JSON line writes a whole number of milliseconds without its fraction.
            $this->assertContains(\get_debug_type($root['attributes']['php.cpu.time_ms'] ?? null), ['float', 'int'], 'the CPU time too');
        }
    }

    /**
     * `wp eval` and `wp eval-file` load WordPress from their own callback: the package boots inside the running
     * command, after before_run_command and its invoke hooks fired. The command then runs another one in process,
     * whose before_run_command must not name the run.
     */
    #[Test]
    public function aCommandThatLoadsWordPressItselfIsNamedAndBracketed(): void
    {
        [$exitCode, $lines, $errors] = $this->wp(['wpobs-late']);

        $this->assertSame(0, $exitCode, $errors);
        $this->assertCount(1, $this->events($lines, 'runcommand'), 'the nested command ran and returned');
        $spans = $this->events($lines, 'span');
        $this->assertNotContains('wp wpobs-test ok', \array_column($spans, 'name'), 'the nested command does not name the run');
        $root = $this->span($spans, 'wp wpobs-late');
        $this->assertIsArray($root['attributes']);
        $this->assertSame('wpobs-late', $root['attributes']['wp.cli.command']);
        $commands = $this->spans($spans, 'wp.cli');
        $this->assertCount(1, $commands);
        $this->assertSame($root['span_id'], $commands[0]['parent_span_id'], 'started at the boot, before any phase reserved its id');
        $this->assertLessThan($root['end'], $commands[0]['end'], 'closed at after_invoke:wpobs-late, not by Tracer::end()');
    }

    #[Test]
    public function anAliasIsNamedAfterTheRegisteredCommand(): void
    {
        [$exitCode, $lines, $errors] = $this->wp(['wpobs-test', 'okay']);

        $this->assertSame(0, $exitCode, $errors);
        $spans = $this->events($lines, 'span');
        $root = $this->span($spans, 'wp wpobs-test ok');
        $this->assertIsArray($root['attributes']);
        $this->assertSame('wpobs-test ok', $root['attributes']['wp.cli.command']);
        $commands = $this->spans($spans, 'wp.cli');
        $this->assertCount(1, $commands, 'the invoke hooks carry the registered path, not the alias');
        $this->assertSame($root['span_id'], $commands[0]['parent_span_id']);
        $this->assertStringNotContainsString('okay', \json_encode($spans, \JSON_THROW_ON_ERROR), 'the typed form never leaks');
    }

    #[Test]
    public function theRootStartsAtRequestTimeFloat(): void
    {
        [$exitCode, $lines, $errors] = $this->wp(['wpobs-test', 'ok']);

        $this->assertSame(0, $exitCode, $errors);
        $boots = $this->events($lines, 'boot');
        $this->assertCount(1, $boots);
        $this->assertIsInt($boots[0]['request_time']);
        $this->assertSame($boots[0]['request_time'], $this->span($this->events($lines, 'span'), 'wp wpobs-test ok')['start'], 'the process start, not the boot');
    }

    #[Test]
    public function anUnknownSubcommandKeepsTheBareName(): void
    {
        [$exitCode, $lines, $errors] = $this->wp(['wpobs-test', 'nope']);

        $this->assertSame(1, $exitCode, $errors);
        $this->assertStringContainsString('is not a registered subcommand', $errors, 'WP-CLI resolved nothing');
        $spans = $this->events($lines, 'span');
        $this->assertSame(['wp'], \array_column($spans, 'name'));
        $this->assertIsArray($spans[0]['attributes']);
        $this->assertArrayNotHasKey('wp.cli.command', $spans[0]['attributes']);
    }

    /**
     * WP-CLI rebuilds the child's command line with $GLOBALS['argv'][0] unescaped (class-wp-cli.php, runcommand()):
     * a checkout path containing a space breaks this case, a WP-CLI limitation.
     */
    #[Test]
    public function aLaunchedChildJoinsTheTraceUnderWpCli(): void
    {
        [$exitCode, $lines, $errors] = $this->wp(['wpobs-test', 'spawn']);

        $this->assertSame(0, $exitCode, $errors);
        // The child prints first (proc_close() blocks the parent, which prints at its own shutdown): group by pid.
        $byProcess = [];
        foreach ($this->events($lines, 'span') as $span) {
            $byProcess[$span['pid']][] = $span;
        }
        $this->assertCount(2, $byProcess, "the parent and the child each export\n" . $errors);
        [$first, $second] = \array_values($byProcess);
        [$parent, $child] = \in_array('wp wpobs-test spawn', \array_column($first, 'name'), true) ? [$first, $second] : [$second, $first];
        $parentRoot = $this->span($parent, 'wp wpobs-test spawn');
        $childRoot = $this->span($child, 'wp wpobs-test ok');
        $this->assertSame($parentRoot['trace_id'], $childRoot['trace_id']);
        $this->assertSame($this->span($parent, 'wp.cli')['span_id'], $childRoot['parent_span_id']);
    }

    /**
     * The child processes of a spawn run, grouped by pid: the parent's spans and boot line, then the child's.
     *
     * @param list<array<string, mixed>> $lines
     * @return array{list<array<string, mixed>>, list<array<string, mixed>>, array<string, mixed>, array<string, mixed>} the parent's spans, the child's, the parent's boot line, the child's
     */
    private function spawned(array $lines, string $errors): array
    {
        $spans = [];
        foreach ($this->events($lines, 'span') as $span) {
            $spans[$span['pid']][] = $span;
        }
        $this->assertCount(2, $spans, "the parent and the child each export\n" . $errors);
        $boots = \array_column($this->events($lines, 'boot'), null, 'pid');
        $parentPid = $this->span($this->events($lines, 'span'), 'wp wpobs-test spawn')['pid'];
        $childPid = $this->span($this->events($lines, 'span'), 'wp wpobs-test ok')['pid'];
        $this->assertNotSame($parentPid, $childPid);
        $this->assertIsArray($boots[$parentPid] ?? null);
        $this->assertIsArray($boots[$childPid] ?? null);

        return [$spans[$parentPid], $spans[$childPid], $boots[$parentPid], $boots[$childPid]];
    }

    /** OTEL_PROPAGATORS=none: TRACEPARENT is neither read nor written, OpenTelemetry's one propagator for the environment. */
    #[Test]
    public function withoutTraceContextARunIsNoChildAndHasNoLinkedChild(): void
    {
        $traceparent = '00-' . self::TRACE . '-' . self::PARENT . '-01';
        [$exitCode, $lines, $errors] = $this->wp(['wpobs-test', 'spawn'], ['OTEL_PROPAGATORS' => 'none', 'TRACEPARENT' => $traceparent, 'TRACESTATE' => 'vendor=value']);

        $this->assertSame(0, $exitCode, $errors);
        [$parent, $child, , $childBoot] = $this->spawned($lines, $errors);
        $this->assertSame(['TRACEPARENT' => $traceparent, 'TRACESTATE' => 'vendor=value'], $childBoot['environment'], 'neither the run nor its child wrote over the case\'s values');
        $parentRoot = $this->span($parent, 'wp wpobs-test spawn');
        $childRoot = $this->span($child, 'wp wpobs-test ok');
        $this->assertNull($parentRoot['parent_span_id'], 'the incoming TRACEPARENT is not read');
        $this->assertNotSame(self::TRACE, $parentRoot['trace_id']);
        // The child inherits the case's TRACEPARENT, which the parent did not overwrite, and OTEL_PROPAGATORS with it.
        $this->assertNull($childRoot['parent_span_id'], 'nothing written links them');
        $this->assertNotContains($childRoot['trace_id'], [self::TRACE, $parentRoot['trace_id']]);
    }

    /** W3C §3.5: the run forwards the tracestate it received, and its child receives it with the run's traceparent. */
    #[Test]
    public function theTraceStateReachesTheChild(): void
    {
        [$exitCode, $lines, $errors] = $this->wp(['wpobs-test', 'spawn'], ['TRACEPARENT' => '00-' . self::TRACE . '-' . self::PARENT . '-01', 'TRACESTATE' => 'vendor=value,other=2']);

        $this->assertSame(0, $exitCode, $errors);
        [$parent, $child, $parentBoot, $childBoot] = $this->spawned($lines, $errors);
        $this->assertSame('vendor=value,other=2', $parentBoot['trace_state']);
        $this->assertSame('vendor=value,other=2', $childBoot['trace_state']);
        $childRoot = $this->span($child, 'wp wpobs-test ok');
        $this->assertSame(['TRACEPARENT' => '00-' . self::TRACE . '-' . $childRoot['span_id'] . '-01', 'TRACESTATE' => 'vendor=value,other=2'], $childBoot['environment'], 'the child\'s own root, written over its parent\'s value by its boot');
        $this->assertSame(self::TRACE, $childRoot['trace_id']);
        $this->assertSame($this->span($parent, 'wp.cli')['span_id'], $childRoot['parent_span_id']);
    }

    /**
     * A TRACESTATE without a TRACEPARENT is discarded (W3C §4.2), and the run clears it for its child: the environment is
     * a reused carrier.
     */
    #[Test]
    public function aTraceStateAloneIsNeitherReadNorPassedOn(): void
    {
        [$exitCode, $lines, $errors] = $this->wp(['wpobs-test', 'spawn'], ['TRACESTATE' => 'vendor=value']);

        $this->assertSame(0, $exitCode, $errors);
        [$parent, $child, $parentBoot, $childBoot] = $this->spawned($lines, $errors);
        $this->assertNull($parentBoot['trace_state']);
        $this->assertNull($childBoot['trace_state'], 'cleared before the child started');
        $this->assertSame($this->span($parent, 'wp.cli')['span_id'], $this->span($child, 'wp wpobs-test ok')['parent_span_id']);
    }

    /**
     * Some hosts list putenv() in disable_functions: the run still exports, nothing is logged, and its child, which
     * does not inherit the -d flag, starts a trace of its own.
     */
    #[Test]
    public function aHostWithoutPutenvExportsBothRunsUnlinked(): void
    {
        [$exitCode, $lines, $errors] = $this->wp(['wpobs-test', 'spawn'], settings: ['disable_functions=putenv']);

        $this->assertSame(0, $exitCode, $errors);
        $spans = $this->events($lines, 'span');
        $parentRoot = $this->span($spans, 'wp wpobs-test spawn');
        $childRoot = $this->span($spans, 'wp wpobs-test ok');
        $this->assertNotSame($parentRoot['pid'], $childRoot['pid'], "the parent and the child each export\n" . $errors);
        $this->assertNull($childRoot['parent_span_id']);
        $this->assertNotSame($parentRoot['trace_id'], $childRoot['trace_id'], 'no TRACEPARENT written, nothing links them');
    }

    /**
     * The command with the package and without it, never booted: the same exit code, the same output on stderr and
     * stdout.
     *
     * @param list<string> $arguments
     * @return list<array<string, mixed>> the JSON lines of the run with the package
     */
    private function wpWithAndWithout(array $arguments): array
    {
        [$exitWithout, $linesWithout, $errorsWithout, $textWithout] = $this->wp($arguments, ['WPOBS_NO_PACKAGE' => '1']);
        [$exit, $lines, $errors, $text] = $this->wp($arguments);

        $this->assertSame([], \array_values(\array_filter($linesWithout, static fn (array $line): bool => \in_array($line['event'], ['span', 'record', 'log'], true))), 'nothing recorded without the package');
        $this->assertSame([$exitWithout, $errorsWithout, $textWithout], [$exit, $errors, $text]);

        return $lines;
    }

    /**
     * WP-CLI 3 catches the Exception a command throws and prints it as its own error. WP-CLI 2.12 meant to, but its
     * Runner imports WP_CLI\Iterators\Exception under that name and catches nothing else.
     */
    private static function isExceptionCaught(): bool
    {
        return \version_compare((string) InstalledVersions::getVersion('wp-cli/wp-cli'), '3.0.0', '>=');
    }

    /** @return iterable<string, array{string, string}> the subcommand, the class it throws */
    public static function throwingCommands(): iterable
    {
        yield 'an Error' => ['error', 'Error'];
        if (!self::isExceptionCaught()) {
            yield 'an Exception' => ['exception', 'RuntimeException'];
        }
    }

    #[Test]
    #[DataProvider('throwingCommands')]
    public function aThrowableWpCliDoesNotCatchIsAFatalRecordAndFailsTheRun(string $subcommand, string $class): void
    {
        $lines = $this->wpWithAndWithout(['wpobs-test', $subcommand]);

        $records = $this->events($lines, 'record');
        $this->assertCount(1, $records);
        $this->assertSame(21, $records[0]['severity']);
        $this->assertStringStartsWith('Uncaught ' . $class . ': a command ', (string) $records[0]['body']);
        $spans = $this->events($lines, 'span');
        $root = $this->span($spans, 'wp wpobs-test ' . $subcommand);
        $command = $this->span($spans, 'wp.cli');
        $this->assertSame($command['span_id'], $records[0]['span_id']);
        $this->assertSame([$class], $command['events']);
        foreach ([$root, $command] as $span) {
            $this->assertSame('Error', $span['status']);
            $this->assertIsArray($span['attributes']);
            $this->assertSame($class, $span['attributes']['error.type']);
        }
    }

    /**
     * Once WordPress loaded, its fatal error handler ends the run from a shutdown function: wp_die(), which WP-CLI
     * replaces with WP_CLI::error(), an exit after which PHP runs no other shutdown function. The final step does not
     * wait for it. The fixture's command registers that handler's stand-in; the real one is the HTTP suite's case.
     */
    #[Test]
    public function aFatalErrorIsExportedBeforeAShutdownFunctionEndsTheRun(): void
    {
        $lines = $this->wpWithAndWithout(['wpobs-test', 'fatal']);

        $records = $this->events($lines, 'record');
        $this->assertCount(1, $records);
        $this->assertSame(21, $records[0]['severity']);
        $this->assertStringStartsWith('Uncaught Error: a command error', (string) $records[0]['body']);
        $spans = $this->events($lines, 'span');
        foreach ([$this->span($spans, 'wp wpobs-test fatal'), $this->span($spans, 'wp.cli')] as $span) {
            $this->assertSame('Error', $span['status']);
        }
    }

    /**
     * The Exception never reaches PHP's exception handler: the run fails as one that calls WP_CLI::error(), with
     * WP-CLI's line on stderr, and the package records nothing of it.
     */
    #[Test]
    public function anExceptionWpCliCatchesIsItsOwnErrorAndNoRecord(): void
    {
        if (!self::isExceptionCaught()) {
            self::markTestSkipped('WP-CLI 2 does not catch the Exception a command throws: it is a fatal record there.');
        }

        $lines = $this->wpWithAndWithout(['wpobs-test', 'exception']);
        [$exitCode, , $errors] = $this->wp(['wpobs-test', 'exception']);

        $this->assertSame(1, $exitCode, $errors);
        $this->assertSame("Error: RuntimeException: a command exception\n", $errors);
        $this->assertSame([], $this->events($lines, 'record'));
        $spans = $this->events($lines, 'span');
        $root = $this->span($spans, 'wp wpobs-test exception');
        $command = $this->span($spans, 'wp.cli');
        $this->assertSame([], $command['events']);
        foreach ([$root, $command] as $span) {
            $this->assertNotSame('Error', $span['status']);
            $this->assertIsArray($span['attributes']);
            $this->assertArrayNotHasKey('error.type', $span['attributes']);
        }
    }

    #[Test]
    public function aWarningInACommandIsAnEventOnWpCli(): void
    {
        $lines = $this->wpWithAndWithout(['wpobs-test', 'warning']);

        $records = $this->events($lines, 'record');
        $this->assertSame(['Warning: a command warning'], \array_column($records, 'body'));
        $command = $this->span($this->events($lines, 'span'), 'wp.cli');
        $this->assertSame($command['span_id'], $records[0]['span_id']);
        $this->assertSame(['E_USER_WARNING'], $command['events']);
        $this->assertSame('Unset', $command['status']);
        $this->assertNotSame('Error', $this->span($this->events($lines, 'span'), 'wp wpobs-test warning')['status']);
    }

    /**
     * `wp eval` with an error handler of its own, registered before it loads WordPress: the package, booted inside the
     * command, is on top at once, calls that handler, and records the warning once, on wp.cli.
     */
    #[Test]
    public function aLateBootIsOnTopAtOnce(): void
    {
        $lines = $this->wpWithAndWithout(['wpobs-eval']);

        $this->assertSame(['n5s\WpObservability\ErrorHandler\ErrorHandler'], \array_column($this->events($lines, 'top'), 'class'));
        $this->assertSame(['a warning in eval'], \array_column($this->events($lines, 'handler'), 'message'), 'the command\'s handler, called once');
        $records = $this->events($lines, 'record');
        $this->assertSame(['Warning: a warning in eval'], \array_column($records, 'body'));
        $this->assertSame($this->span($this->events($lines, 'span'), 'wp.cli')['span_id'], $records[0]['span_id']);
    }

    /**
     * @param list<array<string, mixed>> $lines
     * @return list<array{string, list<mixed>}> each request's signal and its items (record bodies, span names), in order
     */
    private function requests(array $lines): array
    {
        return \array_map(static function (array $line): array {
            $items = $line['items'];
            self::assertIsArray($items);

            return [\basename((string) $line['path']), \array_values($items)];
        }, $this->events($lines, 'request'));
    }

    /** @return list<string> record 0 to record $count - 1 */
    private static function bodies(int $from, int $count): array
    {
        return \array_map(static fn (int $index): string => 'record ' . $index, $count === 0 ? [] : \range($from, $from + $count - 1));
    }

    /**
     * @return iterable<string, array{list<string>, array<string, string>, list<int>, list<string>}> the arguments, the
     *     variables, the records of each logs request, the bodies in order
     */
    public static function loggingCommands(): iterable
    {
        yield 'the default batch size' => [['wpobs-test', 'log', '3000'], [], [512, 512, 512, 512, 512, 440], self::bodies(0, 3000)];
        yield 'a batch size of 1,000' => [['wpobs-test', 'log', '3000'], ['OTEL_BLRP_MAX_EXPORT_BATCH_SIZE' => '1000'], [1000, 1000, 1000], self::bodies(0, 3000)];
        // A throwable takes its place in the budget when it is recorded, its record reaching the exporter in the final
        // step: the first send carries 511 records, the last one the throwable's after the rest.
        yield 'a throwable recorded after the hundredth record' => [['wpobs-test', 'log', '3000', '--exception'], [], [511, 512, 512, 512, 512, 442], [...self::bodies(0, 3000), 'RuntimeException: recorded']];
        // Each record estimated at about 2.6 KB (its value cut at 2,000 bytes): the 4 MiB budget sends before the count.
        yield 'the size budget before a batch of 2,048' => [['wpobs-test', 'log', '3000', '--payload=20000'], ['OTEL_BLRP_MAX_EXPORT_BATCH_SIZE' => '2048'], [1617, 1383], self::bodies(0, 3000)];
    }

    /**
     * A command logging more records than a web request keeps: they leave each time the logs batch size or the size
     * budget is reached, in order, none dropped and nothing logged; the spans leave at the end, after the last records.
     *
     * @param list<string>          $arguments
     * @param array<string, string> $env
     * @param list<int>             $batches
     * @param list<string>          $bodies
     */
    #[Test]
    #[DataProvider('loggingCommands')]
    public function aCommandSendsItsRecordsEachTimeABatchIsFull(array $arguments, array $env, array $batches, array $bodies): void
    {
        [$exitCode, $lines, $errors] = $this->wp($arguments, ['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT, ...$env]);

        $this->assertSame(0, $exitCode, $errors);
        $requests = $this->requests($lines);
        $this->assertSame([...\array_fill(0, \count($batches), 'logs'), 'traces'], \array_column($requests, 0), 'the spans after the last records');
        $logs = \array_slice($requests, 0, \count($batches));
        $this->assertSame($batches, \array_map(static fn (array $request): int => \count($request[1]), $logs));
        $this->assertSame($bodies, \array_merge(...\array_column($logs, 1)), 'every record once, in order');
        $this->assertContains('wp.cli', $requests[\count($batches)][1]);
        $boots = $this->events($lines, 'boot');
        $this->assertCount(1, $boots);
        $this->assertSame(['n5s\WpObservability\Export\Otlp\SpanExporter'], $boots[0]['processors']);
    }

    /**
     * No visitor waits for a WP-CLI run: its sends retry, though no finish-request function exists under the CLI. Every
     * logs request answered 503 under a timeout of 25 ms: far above what the package spends building a batch, below the
     * smallest first wait (50 ms), so every batch is attempted, nothing sleeps, and the line says the wait would pass the
     * timeout, never that no retry was left. The send made while the command runs and the one at its end alike.
     */
    #[Test]
    public function aRunRetriesItsSendsWithoutAFinishFunction(): void
    {
        [$exitCode, $lines, $errors] = $this->wp(['wpobs-test', 'log', '600'], ['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT, 'OTEL_EXPORTER_OTLP_LOGS_TIMEOUT' => '25', 'WPOBS_FAIL' => 'logs-503'], logs: true);

        $this->assertSame(0, $exitCode, $errors);
        $this->assertSame([['logs', 512], ['logs', 88], ['traces', 1]], \array_map(static fn (array $request): array => [$request[0], $request[0] === 'logs' ? \count($request[1]) : 1], \array_slice($this->requests($lines), 0, 3)));
        $messages = \array_column($this->events($lines, 'log'), 'message');
        $this->assertCount(2, $messages, 'the first failure, then the summary');
        $this->assertMatchesRegularExpression('#^\[wp-observability\] 512 log record\(s\) lost: OTLP export to ' . \preg_quote(self::ENDPOINT, '#') . '/v1/logs returned HTTP 503\. 1 attempt in \d+ ms, the next wait would pass the export timeout\.$#', (string) $messages[0]);
        $this->assertSame('[wp-observability] Log record export: 2 request(s) failed, 0 not attempted, 600 log record(s) lost, 0 rejected by the receiver, 0 receiver message(s) without rejected log records.', $messages[1]);
    }

    /**
     * The records sent while the command runs carry the command's name, as the last ones and the trace do: the root is
     * named once the command is resolved, before it runs.
     */
    #[Test]
    public function aRecordSentWhileTheCommandRunsCarriesTheCommandsName(): void
    {
        [$exitCode, $lines, $errors] = $this->wp(['wpobs-test', 'log', '1100'], ['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT]);

        $this->assertSame(0, $exitCode, $errors);
        $logs = \array_values(\array_filter($this->events($lines, 'request'), static fn (array $line): bool => \str_ends_with((string) $line['path'], '/v1/logs')));
        $this->assertCount(3, $logs, 'two requests while the command runs, one at its end');
        foreach ($logs as $request) {
            $attributes = $request['attributes'];
            $this->assertIsArray($attributes);
            $this->assertSame('wp wpobs-test log', $attributes['wp.transaction.name'] ?? null);
            $this->assertSame('wpobs-test log', $attributes['wp.cli.command'] ?? null);
            $this->assertSame('wpcli', $attributes['wp.context'] ?? null);
        }
    }

    /**
     * A name the site gave while WordPress loaded, before WP-CLI resolved the command, wins at every send as it does at
     * the end: every logs request and the root carry it, beside the command.
     */
    #[Test]
    public function aNameTheSiteGaveBeforeTheCommandIsResolvedIsOnEveryRequest(): void
    {
        [$exitCode, $lines, $errors] = $this->wp(['wpobs-test', 'log', '1100'], ['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT, 'WPOBS_NAME' => 'nightly import']);

        $this->assertSame(0, $exitCode, $errors);
        $logs = \array_values(\array_filter($this->events($lines, 'request'), static fn (array $line): bool => \str_ends_with((string) $line['path'], '/v1/logs')));
        $this->assertCount(3, $logs, 'two requests while the command runs, one at its end');
        foreach ($logs as $request) {
            $attributes = $request['attributes'];
            $this->assertIsArray($attributes);
            $this->assertSame('nightly import', $attributes['wp.transaction.name'] ?? null);
            $this->assertSame('wpobs-test log', $attributes['wp.cli.command'] ?? null);
        }
        $roots = \array_values(\array_filter($this->events($lines, 'span'), static fn (array $span): bool => $span['parent_span_id'] === null));
        $this->assertSame(['nightly import'], \array_column($roots, 'name'));
        $this->assertSame('wpobs-test log', $roots[0]['attributes']['wp.cli.command'] ?? null);
    }

    /**
     * Without an endpoint the records go to the site's processor only, and the limits still make room each time a batch
     * is full: none is dropped past the 2,048 a web request keeps.
     */
    #[Test]
    public function aCommandWithoutAnEndpointDropsNoRecordPastTheLimitOfARequest(): void
    {
        [$exitCode, $lines, $errors] = $this->wp(['wpobs-test', 'log', '3000']);

        $this->assertSame(0, $exitCode, $errors);
        $this->assertSame([], $this->events($lines, 'request'));
        $this->assertSame(self::bodies(0, 3000), \array_column($this->events($lines, 'record'), 'body'));
    }

    /** @return iterable<string, array{array<string, string>, int}> the logger's variables, the records the site's processor gets */
    public static function failingEndpoints(): iterable
    {
        yield 'a logger that writes' => [[], 3000];
        // The first line comes while a send started by a record runs: neither kept nor counted. The summary comes once
        // the final step flushed: a record that no send carries, and no send starts.
        yield 'a logger feeding the package' => [['WPOBS_LOGGER' => 'forward'], 3001];
    }

    /**
     * Every logs request answered 400: one error line at the first failure, one summary at the end, every later send
     * still tried, the spans still exported, and the command's exit code and output those of a run without the
     * package.
     *
     * @param array<string, string> $env
     */
    #[Test]
    #[DataProvider('failingEndpoints')]
    public function aFailingLogsEndpointIsOneLineAtTheFirstFailureAndOneSummaryAtTheEnd(array $env, int $records): void
    {
        $arguments = ['wpobs-test', 'log', '3000'];
        [$exitWithout, , $errorsWithout, $textWithout] = $this->wp($arguments, ['WPOBS_NO_PACKAGE' => '1']);
        [$exitCode, $lines, $errors, $text] = $this->wp($arguments, ['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT, 'WPOBS_FAIL' => 'logs', ...$env], logs: true);

        $this->assertSame([$exitWithout, $errorsWithout, $textWithout], [$exitCode, $errors, $text]);
        $sequence = \array_values(\array_map(static fn (array $line): string => $line['event'] === 'request' ? \basename((string) $line['path']) : (string) $line['level'], \array_filter($lines, static fn (array $line): bool => \in_array($line['event'], ['request', 'log'], true))));
        $this->assertSame(['logs', 'error', 'logs', 'logs', 'logs', 'logs', 'logs', 'traces', 'warning'], $sequence, 'the first line at the first failure, the summary after the last request');
        $messages = \array_column($this->events($lines, 'log'), 'message');
        $this->assertMatchesRegularExpression('#^\[wp-observability\] 512 log record\(s\) lost: OTLP export to ' . \preg_quote(self::ENDPOINT, '#') . '/v1/logs returned HTTP 400\. 1 attempt in \d+ ms\.$#', (string) $messages[0]);
        $this->assertSame('[wp-observability] Log record export: 6 request(s) failed, 0 not attempted, 3000 log record(s) lost, 0 rejected by the receiver, 0 receiver message(s) without rejected log records.', $messages[1]);
        $this->assertCount($records, $this->events($lines, 'record'));
    }

    /**
     * @return iterable<string, array{array<string, string>, list<string>}> the variables, the processors the boot built
     */
    public static function metricsSettings(): iterable
    {
        $metrics = ['OTEL_METRICS_EXPORTER' => 'otlp'];
        $processors = ['n5s\WpObservability\Export\Otlp\SpanExporter', 'n5s\WpObservability\Metrics\SpanMetricsProcessor'];
        yield 'the generic endpoint' => [[...$metrics, 'OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT], $processors];
        yield 'an endpoint of their own' => [[...$metrics, 'OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT, 'OTEL_EXPORTER_OTLP_METRICS_ENDPOINT' => self::ENDPOINT . '/v1/metrics'], $processors];
    }

    /**
     * A command recording metrics of the site's code with OTEL_METRICS_EXPORTER=otlp: one metrics request at the end of
     * the run, after its spans, holding the site's counter and histogram and nothing of the package's own, its resource
     * without service.instance.id: the identity a web request turns on stays off in a run unless the site asks.
     *
     * @param array<string, string> $env
     * @param list<string>          $processors
     */
    #[Test]
    #[DataProvider('metricsSettings')]
    public function aRunSendsTheSitesMetricsInOneRequestAtItsEnd(array $env, array $processors): void
    {
        [$exitCode, $lines, $errors] = $this->wp(['wpobs-test', 'count', '12'], $env);

        $this->assertSame(0, $exitCode, $errors);
        $this->assertSame(['traces', 'metrics'], \array_column($this->requests($lines), 0));
        $metrics = $this->events($lines, 'request')[1];
        $this->assertSame(['posts.imported', 'import.duration'], $metrics['items']);
        $this->assertSame(['posts.imported' => ['value' => '12', 'sum' => null, 'attributes' => ['source' => 'csv']], 'import.duration' => ['value' => '1', 'sum' => 2.5, 'attributes' => []]], $metrics['points']);
        $boots = $this->events($lines, 'boot');
        $this->assertCount(1, $boots);
        $this->assertSame($processors, $boots[0]['processors']);
        foreach ($this->events($lines, 'request') as $request) {
            $this->assertIsArray($request['resource']);
            $this->assertArrayNotHasKey('service.instance.id', $request['resource'], (string) $request['path']);
        }
    }

    /** The counter action records into the same meter in a run. */
    #[Test]
    public function aCounterGivenThroughTheActionLeavesAtTheEndOfTheRun(): void
    {
        [$exitCode, $lines, $errors] = $this->wp(['wpobs-test', 'count', '5', '--action'], ['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT, 'OTEL_METRICS_EXPORTER' => 'otlp']);

        $this->assertSame(0, $exitCode, $errors);
        $this->assertSame(['traces', 'metrics'], \array_column($this->requests($lines), 0));
        $points = $this->events($lines, 'request')[1]['points'];
        $this->assertIsArray($points);
        $this->assertSame(['value' => '5', 'sum' => null, 'attributes' => ['source' => 'csv']], $points['posts.imported'] ?? null);
    }

    /** withServiceInstance() in a run: the metrics request carries the identity of the run's process, as the spans do. */
    #[Test]
    public function aRunAskedForTheIdentitySendsItsMetricsWithIt(): void
    {
        [$exitCode, $lines, $errors] = $this->wp(['wpobs-test', 'count', '1'], ['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT, 'OTEL_METRICS_EXPORTER' => 'otlp', 'WPOBS_INSTANCE' => '1']);

        $this->assertSame(0, $exitCode, $errors);
        $requests = $this->events($lines, 'request');
        $this->assertSame(['traces', 'metrics'], \array_column($this->requests($lines), 0));
        $host = \gethostname();
        $this->assertIsString($host);
        foreach ($requests as $request) {
            $this->assertIsInt($request['pid']);
            $this->assertIsArray($request['resource']);
            $this->assertSame(ResourceInfo::createServiceInstanceId($host, $request['pid']), $request['resource']['service.instance.id'] ?? null, (string) $request['path']);
        }
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function runsRecordingNothing(): iterable
    {
        yield 'metrics off' => [['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT]];
        yield 'metrics on' => [['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT, 'OTEL_METRICS_EXPORTER' => 'otlp']];
    }

    /**
     * A run whose code records no metric sends no metrics request, metrics on or off: nothing of the package's own is
     * measured in a run.
     *
     * @param array<string, string> $env
     */
    #[Test]
    #[DataProvider('runsRecordingNothing')]
    public function aRunThatRecordsNothingSendsNoMetrics(array $env): void
    {
        [$exitCode, $lines, $errors] = $this->wp(['wpobs-test', 'log', '3'], $env);

        $this->assertSame(0, $exitCode, $errors);
        $this->assertSame(['logs', 'traces'], \array_column($this->requests($lines), 0));
        $this->assertSame(self::bodies(0, 3), \array_column($this->events($lines, 'record'), 'body'));
    }

    /** Metrics off, a command recording through the meter: nothing is sent, nothing is said. */
    #[Test]
    public function withMetricsOffARunRecordingMetricsSendsNone(): void
    {
        [$exitCode, $lines, $errors] = $this->wp(['wpobs-test', 'count', '3'], ['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT]);

        $this->assertSame(0, $exitCode, $errors);
        $this->assertSame(['traces'], \array_column($this->requests($lines), 0));
    }

    /** @return iterable<string, array{array<string, string>, string}> the variables, the one line */
    public static function halfConfiguredRuns(): iterable
    {
        $metrics = ['OTEL_METRICS_EXPORTER' => 'otlp'];
        yield 'no endpoint, no client' => [$metrics, '[wp-observability] OTEL_METRICS_EXPORTER=otlp is ignored: no valid metrics endpoint is set (OTEL_EXPORTER_OTLP_METRICS_ENDPOINT, or OTEL_EXPORTER_OTLP_ENDPOINT), so no metric is exported.'];
        yield 'a metrics endpoint alone, no client' => [[...$metrics, 'OTEL_EXPORTER_OTLP_METRICS_ENDPOINT' => self::ENDPOINT . '/v1/metrics'], '[wp-observability] An OTLP endpoint is set but no HTTP client was given (Bootstrap::withHttpClient()); nothing will be exported.'];
    }

    /**
     * A run sends metrics, so a half-configured export is said as a web request says it, once, and the command runs.
     *
     * @param array<string, string> $env
     */
    #[Test]
    #[DataProvider('halfConfiguredRuns')]
    public function aHalfConfiguredRunIsSaidOnce(array $env, string $line): void
    {
        [$exitCode, $lines, $errors] = $this->wp(['wpobs-test', 'count', '3'], $env, logs: true);

        $this->assertSame(0, $exitCode, $errors);
        $this->assertSame([], $this->events($lines, 'request'));
        $this->assertSame([$line], \array_column($this->events($lines, 'log'), 'message'));
    }

    /** @return iterable<string, array{array<string, string>}> the variables beside the endpoint */
    public static function metricsOffAndOn(): iterable
    {
        yield 'metrics off' => [[]];
        yield 'metrics on' => [['OTEL_METRICS_EXPORTER' => 'otlp']];
    }

    /**
     * A host that lists getmypid() in disable_functions: the run boots, exports and logs nothing, its root without
     * process.pid, where calling the disabled function would have been an Error failing the boot. With metrics on the
     * identity stays off in a run, so nothing tells that it cannot be read.
     *
     * @param array<string, string> $env
     */
    #[Test]
    #[DataProvider('metricsOffAndOn')]
    public function aHostWithoutGetmypidBootsARunWithoutItsProcessId(array $env): void
    {
        [$exitCode, $lines, $errors] = $this->wp(['wpobs-test', 'ok'], ['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT, ...$env], ['disable_functions=getmypid']);

        $this->assertSame(0, $exitCode, $errors);
        $spans = $this->events($lines, 'span');
        $root = $this->span($spans, 'wp wpobs-test ok');
        $this->assertNull($root['pid'], 'the fixture could not read it either');
        $this->assertIsArray($root['attributes']);
        $this->assertArrayNotHasKey('process.pid', $root['attributes']);
        $this->assertSame('wpcli', $root['attributes']['wp.context']);
        $this->assertSame($root['span_id'], $this->span($spans, 'wp.cli')['parent_span_id']);
        $this->assertSame(['traces'], \array_column($this->requests($lines), 0));
    }

    /**
     * withServiceInstance() in a run, with metrics off or on: the records and the spans carry one identity, that of the
     * run's process.
     *
     * @param array<string, string> $env
     */
    #[Test]
    #[DataProvider('metricsOffAndOn')]
    public function aRunCarriesTheIdentityOfItsProcess(array $env): void
    {
        [$exitCode, $lines, $errors] = $this->wp(['wpobs-test', 'log', '3'], ['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT, 'WPOBS_INSTANCE' => '1', ...$env]);

        $this->assertSame(0, $exitCode, $errors);
        $requests = $this->events($lines, 'request');
        $this->assertSame(['logs', 'traces'], \array_column($this->requests($lines), 0));
        $host = \gethostname();
        $this->assertIsString($host);
        foreach ($requests as $request) {
            $this->assertIsInt($request['pid']);
            $this->assertIsArray($request['resource']);
            $this->assertSame(ResourceInfo::createServiceInstanceId($host, $request['pid']), $request['resource']['service.instance.id'] ?? null, (string) $request['path']);
        }
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', (string) $requests[0]['resource']['service.instance.id']);
    }

    /** The identity needs the process id: without getmypid() one warning says the option is ignored, and the run goes on. */
    #[Test]
    public function aRunWithoutGetmypidIgnoresTheIdentityWithOneWarning(): void
    {
        [$exitCode, $lines, $errors] = $this->wp(['wpobs-test', 'log', '3'], ['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT, 'WPOBS_INSTANCE' => '1'], ['disable_functions=getmypid'], logs: true);

        $this->assertSame(0, $exitCode, $errors);
        $this->assertSame([['warning', '[wp-observability] Bootstrap::withServiceInstance() is ignored: the host name or the process id cannot be read (gethostname() or getmypid() is disabled or failed), so no service.instance.id is added.']], \array_map(static fn (array $line): array => [$line['level'], $line['message']], $this->events($lines, 'log')));
        $requests = $this->events($lines, 'request');
        $this->assertSame(['logs', 'traces'], \array_column($this->requests($lines), 0));
        foreach ($requests as $request) {
            $this->assertIsArray($request['resource']);
            $this->assertArrayNotHasKey('service.instance.id', $request['resource'], (string) $request['path']);
        }
    }

    /** @return iterable<string, array{array<string, string>, list<string>}> the variables beside metrics and the switch, the SQL spans */
    public static function sqlMetricsRuns(): iterable
    {
        yield 'not drawn for SQL' => [[], []];
        yield 'drawn for SQL' => [['WPOBS_SQL' => '1'], ['SELECT wpobs_0', 'SELECT wpobs_1']];
    }

    /**
     * The SQL metric asked for in a run with metrics on: a run measures no query, so the switch builds nothing, defines
     * nothing and says nothing, and no metrics request leaves; a run drawn for SQL keeps its SQL spans and the SAVEQUERIES
     * they define.
     *
     * @param array<string, string> $env
     * @param list<string>          $spans
     */
    #[Test]
    #[DataProvider('sqlMetricsRuns')]
    public function aRunWithTheSqlMetricSendsNoMetricsAndKeepsItsSqlSpans(array $env, array $spans): void
    {
        [$exitCode, $lines, $errors] = $this->wp(['wpobs-test', 'query', '2'], ['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT, 'OTEL_METRICS_EXPORTER' => 'otlp', 'WPOBS_SQL_METRICS' => '1', ...$env]);

        $this->assertSame(0, $exitCode, $errors);
        $this->assertSame(['traces'], \array_column($this->requests($lines), 0));
        $this->assertSame(
            [[$spans !== [], $spans === [] ? null : true]],
            \array_map(static fn (array $line): array => [$line['defined'], $line['value']], $this->events($lines, 'savequeries')),
        );
        $this->assertSame($spans, \array_values(\array_filter(\array_column($this->events($lines, 'span'), 'name'), static fn (mixed $name): bool => \is_string($name) && \str_starts_with($name, 'SELECT '))));
    }

    /** Seconds since the epoch of the windows a case writes: long over. */
    private const int SPOOLED_AT = 1_700_000_000;

    /**
     * The spool of the fixture's WPOBS_SPOOL, in the case's HOME, holding what a request served over HTTP wrote long
     * ago: a record, a span and a counter point, each in its signal's window.
     */
    private function spool(): string
    {
        $directory = $this->home . '/spool';
        $spool = new FileSpool($directory, clock: new TestClock(self::SPOOLED_AT * 1_000_000_000));
        $resource = '"resource":{"attributes":[{"key":"service.name","value":{"stringValue":"shop"}}]}';
        $spool->push(Signal::Logs, '{"resourceLogs":[{' . $resource . ',"scopeLogs":[{"scope":{"name":"s"},"logRecords":[{"body":{"stringValue":"spooled record"}}]}]}]}');
        $spool->push(Signal::Traces, '{"resourceSpans":[{' . $resource . ',"scopeSpans":[{"scope":{"name":"s"},"spans":[{"name":"spooled span"}]}]}]}');
        $spool->push(Signal::Metrics, '{"resourceMetrics":[{' . $resource . ',"scopeMetrics":[{"scope":{"name":"s"},"metrics":[{"name":"spooled.counter","sum":{"aggregationTemporality":1,"isMonotonic":true,"dataPoints":[{"asInt":"3"}]}}]}]}]}');

        return $directory;
    }

    /** @return list<string> the signals of the segments the spool still holds */
    private function waiting(string $directory): array
    {
        $spool = new FileSpool($directory);
        $waiting = [];
        foreach (Signal::cases() as $signal) {
            foreach ($spool->getSegments($signal) as $segment) {
                $waiting[] = $segment->signal->value;
            }
        }

        return $waiting;
    }

    /**
     * @param list<array<string, mixed>> $lines
     * @return list<array{string, list<mixed>}> the requests of the drain, those whose items were spooled
     */
    private function drained(array $lines): array
    {
        return \array_values(\array_filter($this->requests($lines), static fn (array $request): bool => \array_intersect($request[1], ['spooled record', 'spooled span', 'spooled.counter']) !== []));
    }

    /** One line per signal, in the drain's order, as the command's text trimmed. */
    private function counts(int $logs, int $traces, int $metrics, string $logsTail = '0 request(s) failed, 0 log record(s) lost, 0 rejected by the receiver, 0 unreadable entry(ies), 0 window(s) left.'): string
    {
        return \sprintf("logs: %d request(s) sent with %d log record(s); %s\ntraces: %d request(s) sent with %d span(s); 0 request(s) failed, 0 span(s) lost, 0 rejected by the receiver, 0 unreadable entry(ies), 0 window(s) left.\nmetrics: %d request(s) sent with %d data point(s); 0 request(s) failed, 0 data point(s) lost, 0 rejected by the receiver, 0 unreadable entry(ies), 0 window(s) left.", $logs, $logs, $logsTail, $traces, $traces, $metrics, $metrics);
    }

    /** The command exists only where the boot has a drain: a spool, an endpoint and a client. */
    #[Test]
    public function theFlushCommandIsRegisteredOnlyWithASpool(): void
    {
        [$exitCode, , $errors] = $this->wp(['observability', 'flush'], ['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT]);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString("'observability' is not a registered wp command", $errors);

        [$exitCode, , $errors] = $this->wp(['help', 'observability'], ['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT, 'WPOBS_SPOOL' => $this->home . '/spool']);

        $this->assertSame(0, $exitCode, $errors);
    }

    /**
     * What a request wrote is sent by the command, each signal in its request, one line per signal, exit 0. The run's
     * own telemetry leaves directly at its end, after the drain, and nothing is written to the spool.
     */
    #[Test]
    public function theCommandSendsWhatRequestsWroteAndItsOwnTelemetryDirectly(): void
    {
        $directory = $this->spool();

        [$exitCode, $lines, $errors, $text] = $this->wp(['observability', 'flush'], ['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT, 'OTEL_METRICS_EXPORTER' => 'otlp', 'WPOBS_SPOOL' => $directory]);

        $this->assertSame(0, $exitCode, $errors);
        $this->assertSame([['logs', ['spooled record']], ['traces', ['spooled span']], ['metrics', ['spooled.counter']]], $this->drained($lines));
        $requests = $this->events($lines, 'request');
        $this->assertSame(['shop'], \array_values(\array_unique(\array_map(static fn (array $request): mixed => \is_array($request['resource']) ? ($request['resource']['service.name'] ?? null) : null, \array_slice($requests, 0, 3)))), 'the writer\'s resource');
        $this->assertSame(['value' => '3', 'sum' => null, 'attributes' => []], $requests[2]['points']['spooled.counter'] ?? null);
        $own = \array_slice($this->requests($lines), 3);
        $this->assertSame([['traces', ['wp.cli', 'wp observability flush']]], $own, 'the run\'s own spans, sent directly once the drain ran');
        $this->assertSame($this->counts(1, 1, 1), \trim($text));
        $this->assertSame([], $this->waiting($directory));
        $this->assertSame([], \glob($directory . '/*.jsonl'), 'the run wrote nothing');
    }

    /**
     * Under withRecording(false) the command still exists and sends what requests wrote, and the run records nothing:
     * the drain's three requests and no other. Another command of such a run sends nothing and keeps its exit code, and
     * neither it nor the child it launches touches the trace context: both hold the TRACEPARENT and the TRACESTATE the
     * run received, where a run that records hands its child its own span.
     */
    #[Test]
    public function theCommandDrainsInARunThatRecordsNothing(): void
    {
        $directory = $this->spool();
        $env = ['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT, 'OTEL_METRICS_EXPORTER' => 'otlp', 'WPOBS_SPOOL' => $directory, 'WPOBS_NO_RECORDING' => '1'];

        [$exitCode, $lines, $errors, $text] = $this->wp(['observability', 'flush'], $env);

        $this->assertSame(0, $exitCode, $errors);
        $this->assertSame([['logs', ['spooled record']], ['traces', ['spooled span']], ['metrics', ['spooled.counter']]], $this->requests($lines), 'the drain\'s requests and no other');
        $this->assertSame($this->counts(1, 1, 1), \trim($text));
        $this->assertSame([], $this->waiting($directory));

        $context = ['TRACEPARENT' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01', 'TRACESTATE' => 'vendor=value'];
        [$exitCode, $lines, $errors] = $this->wp(['wpobs-test', 'spawn'], [...$env, ...$context]);

        $this->assertSame(0, $exitCode, $errors);
        $this->assertSame([], $this->requests($lines), 'nothing sent by the run or its child');
        $environments = $this->events($lines, 'environment');
        $this->assertCount(2, \array_unique(\array_column($environments, 'pid')), 'the run and its child');
        $this->assertSame([$context, $context], \array_column($environments, 'environment'), 'the context received, untouched');
        $this->assertCount(2, $lines, 'and nothing else of the package');
    }

    /**
     * A logs endpoint answering 503: exit 1, the line says the records wait, the other signals are delivered; the next
     * run delivers the records.
     */
    #[Test]
    public function aTransientFailureExitsOneAndTheNextRunDelivers(): void
    {
        $directory = $this->spool();
        $env = ['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT, 'OTEL_METRICS_EXPORTER' => 'otlp', 'OTEL_EXPORTER_OTLP_LOGS_TIMEOUT' => '1', 'WPOBS_SPOOL' => $directory];

        [$exitCode, $lines, $errors, $text] = $this->wp(['observability', 'flush'], [...$env, 'WPOBS_FAIL' => 'logs-503'], logs: true);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Error: Not everything was sent: the lines above say what waits or was lost.', $errors);
        $this->assertSame($this->counts(0, 1, 1, '1 request(s) failed, 0 log record(s) lost, 0 rejected by the receiver, 0 unreadable entry(ies), 1 window(s) left.'), \trim($text));
        $this->assertSame([['logs', ['spooled record']], ['traces', ['spooled span']], ['metrics', ['spooled.counter']]], $this->drained($lines), 'the logs attempted once');
        $messages = \array_column($this->events($lines, 'log'), 'message');
        $this->assertCount(1, $messages);
        $this->assertMatchesRegularExpression('#^\[wp-observability\] Spool: 1 log record\(s\) kept for a later run: OTLP export to ' . \preg_quote(self::ENDPOINT, '#') . '/v1/logs returned HTTP 503\. 1 attempt in \d+ ms, the (next wait would pass the export timeout|export timeout was spent)\.$#', (string) $messages[0]);
        $this->assertSame(['logs'], $this->waiting($directory));

        [$exitCode, $lines, $errors, $text] = $this->wp(['observability', 'flush'], $env);

        $this->assertSame(0, $exitCode, $errors);
        $this->assertSame([['logs', ['spooled record']]], $this->drained($lines));
        $this->assertSame($this->counts(1, 0, 0), \trim($text));
        $this->assertSame([], $this->waiting($directory));
    }

    /** A logs endpoint answering 400: exit 1, the records lost and said, nothing left. */
    #[Test]
    public function aRefusalForGoodExitsOneAndLeavesNothing(): void
    {
        $directory = $this->spool();

        [$exitCode, $lines, $errors, $text] = $this->wp(['observability', 'flush'], ['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT, 'OTEL_METRICS_EXPORTER' => 'otlp', 'WPOBS_SPOOL' => $directory, 'WPOBS_FAIL' => 'logs'], logs: true);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Error: Not everything was sent', $errors);
        $this->assertSame($this->counts(0, 1, 1, '1 request(s) failed, 1 log record(s) lost, 0 rejected by the receiver, 0 unreadable entry(ies), 0 window(s) left.'), \trim($text));
        $messages = \array_column($this->events($lines, 'log'), 'message');
        $this->assertCount(1, $messages);
        $this->assertStringStartsWith('[wp-observability] Spool: 1 log record(s) lost: OTLP export to ' . self::ENDPOINT . '/v1/logs returned HTTP 400.', (string) $messages[0]);
        $this->assertSame([], $this->waiting($directory));
    }

    /** Another drain holds the spool: exit 0, it says so, nothing is read. */
    #[Test]
    public function aSecondDrainLeavesTheWorkToTheFirst(): void
    {
        $directory = $this->spool();
        $first = new FileSpool($directory);
        $this->assertTrue($first->acquire());

        try {
            [$exitCode, $lines, $errors, $text] = $this->wp(['observability', 'flush'], ['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT, 'WPOBS_SPOOL' => $directory]);
        } finally {
            $first->release();
        }

        $this->assertSame(0, $exitCode, $errors);
        $this->assertSame('Another drain holds the spool: it sends what waits.', \trim($text));
        $this->assertSame([], $this->drained($lines));
        $this->assertSame(['traces', 'logs', 'metrics'], $this->waiting($directory), 'in the enum\'s order');
    }

    /** A spool the command's user cannot read: exit 1 and why, nothing sent. */
    #[Test]
    public function aSpoolTheUserCannotReadExitsOne(): void
    {
        $directory = $this->spool();
        \chmod($directory, 0); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- a test's temporary directory, not a WordPress file.
        if (\is_readable($directory)) {
            \chmod($directory, 0700); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- a test's temporary directory, not a WordPress file.
            self::markTestSkipped('The test runs as a user that reads any directory.');
        }

        try {
            [$exitCode, $lines, $errors, $text] = $this->wp(['observability', 'flush'], ['OTEL_EXPORTER_OTLP_ENDPOINT' => self::ENDPOINT, 'WPOBS_SPOOL' => $directory], logs: true);
        } finally {
            \chmod($directory, 0700); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- a test's temporary directory, not a WordPress file.
        }

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Error: The drain stopped: ', $errors);
        $this->assertSame('', \trim($text), 'no line of counts: nothing was read');
        $this->assertSame([], $this->drained($lines));
        $messages = \array_column($this->events($lines, 'log'), 'message');
        $this->assertCount(1, $messages);
        $this->assertStringStartsWith('[wp-observability] Spool: the drain stopped: ', (string) $messages[0]);
    }
}
