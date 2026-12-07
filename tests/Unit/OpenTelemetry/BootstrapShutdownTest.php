<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\OpenTelemetry;

use n5s\WpObservability\Tests\Support\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * ShutdownHandler::handleShutdown() detaches the bridge once the trace has ended, and nothing of the bridge raises a notice under PHP
 * assertions, where Context::activate() would return a DebugScope: observed in a child process, since only a real
 * shutdown runs handleShutdown(). Without the option, a boot loads nothing of the bridge nor of the API; without metrics,
 * nothing of the site's meter until Observability::getMeter().
 */
final class BootstrapShutdownTest extends TestCase
{
    /** @return iterable<string, array{string, bool}> */
    public static function endings(): iterable
    {
        yield 'a request that ends normally' => ['end', false];
        yield 'a third party leaving a scope attached' => ['leave', true];
        yield 'a third party leaving a scope attached, then an exit' => ['exit', true];
    }

    #[Test]
    #[DataProvider('endings')]
    public function theFinalStepDetachesTheBridgeAfterTheTracersEndWithoutANotice(string $ending, bool $left): void
    {
        [$exitCode, $output, $errors] = $this->child($ending);

        $this->assertSame(0, $exitCode, $errors . $output);
        $this->assertSame('', $errors);
        $this->assertSame(
            [
                ['event' => 'booted', 'trace' => true, 'root' => true, 'provider' => true],
                // While the tracer ends, the root's ids are still OpenTelemetry's current context.
                ['event' => 'root-ended', 'valid' => true],
                ['event' => 'finished', 'left' => $left, 'valid' => false, 'provider' => false],
            ],
            $this->lines($output),
        );
    }

    #[Test]
    public function withoutTheOptionABootLoadsNoClassOfTheBridgeNorOfTheApi(): void
    {
        [$exitCode, $output, $errors] = $this->child('off');

        $this->assertSame(0, $exitCode, $errors . $output);
        $this->assertSame(
            [
                ['event' => 'off', 'loaded' => []],
                // Metrics off: nothing of the site's meter until getMeter(), which builds the inert one alone.
                ['event' => 'meter', 'before' => []],
                ['event' => 'meter', 'after' => ['n5s\\WpObservability\\Metrics\\CustomMeter']],
            ],
            $this->lines($output),
        );
    }

    /** @return array{int, string, string} exit code, stdout, stderr */
    private function child(string $ending): array
    {
        $root = \dirname(__DIR__, 3);

        // -n: no php.ini; assertions on and every error displayed, so a DebugScope notice would reach stderr.
        return Process::run([\PHP_BINARY, '-n', '-d', 'zend.assertions=1', '-d', 'error_reporting=-1', '-d', 'display_errors=stderr', $root . '/tests/fixtures/opentelemetry/bootstrap-shutdown.php', $root . '/vendor/autoload.php', $ending]);
    }

    /** @return list<mixed> */
    private function lines(string $output): array
    {
        return \array_map(
            static fn (string $line): mixed => \json_decode($line, true, flags: \JSON_THROW_ON_ERROR),
            \explode("\n", \trim($output)),
        );
    }
}
