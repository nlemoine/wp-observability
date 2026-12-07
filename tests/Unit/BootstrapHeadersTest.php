<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit;

use n5s\WpObservability\Tests\Support\Process;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The header the boot sends through PHP's own headers_sent() and header(), which BootstrapTest replaces: a php-cgi
 * child (tests/fixtures/bootstrap-headers.php) prints its response headers, which the CLI drops. Skipped where no
 * php-cgi sits next to the PHP binary, failed instead when the CI variable is set.
 */
final class BootstrapHeadersTest extends TestCase
{
    /** @return array{string, string} the response headers, the body */
    private function request(bool $outputFirst): array
    {
        $cgi = \dirname(\PHP_BINARY) . '/php-cgi';
        if (!\is_executable($cgi)) {
            // Only locally: in CI a skip would leave PHP's own headers_sent() and header() untested unnoticed.
            if (\getenv('CI') !== false) {
                $this->fail('No php-cgi next to ' . \PHP_BINARY . ' in CI.');
            }
            $this->markTestSkipped('No php-cgi next to ' . \PHP_BINARY . '.');
        }
        $root = \dirname(__DIR__, 2);
        $script = $root . '/tests/fixtures/bootstrap-headers.php';
        [$exitCode, $output, $errors] = Process::run([$cgi, '-n', '-d', 'display_errors=stderr', '-d', 'error_reporting=-1'], [
            'SCRIPT_FILENAME' => $script,
            'REDIRECT_STATUS' => '200',
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/',
            'SERVER_NAME' => 'example.test',
            'WPOBS_AUTOLOAD' => $root . '/vendor/autoload.php',
            'WPOBS_OUTPUT_FIRST' => $outputFirst ? '1' : '0',
            'OTEL_EXPERIMENTAL_RESPONSE_PROPAGATORS' => 'servertiming',
        ]);

        $this->assertSame(0, $exitCode, $errors);
        // php-cgi writes warnings into the body, display_errors=stderr or not.
        $this->assertSame('', $errors);
        $this->assertStringNotContainsString('Warning', $output, 'no warning: header() is never called once the output has started');
        $parts = \preg_split('/\r?\n\r?\n/', $output, 2);
        $this->assertIsArray($parts);
        $this->assertCount(2, $parts, $output);

        return [$parts[0], $parts[1]];
    }

    /** @return array{trace_id: string, span_id: string} */
    private function ids(string $body): array
    {
        $lines = \array_values(\array_filter(\explode("\n", $body), static fn (string $line): bool => \str_starts_with($line, '{')));
        $this->assertCount(1, $lines, $body);
        $ids = \json_decode($lines[0], true);
        $this->assertIsArray($ids);
        $this->assertIsString($ids['trace_id'] ?? null);
        $this->assertIsString($ids['span_id'] ?? null);

        return ['trace_id' => $ids['trace_id'], 'span_id' => $ids['span_id']];
    }

    #[Test]
    public function aResponseCarriesTheRootContext(): void
    {
        [$headers, $body] = $this->request(false);

        $ids = $this->ids($body);
        $this->assertStringContainsString(\sprintf("\nServer-Timing: traceparent;desc=\"00-%s-%s-01\"", $ids['trace_id'], $ids['span_id']), "\n" . $headers);
    }

    #[Test]
    public function nothingIsSentOnceTheOutputHasStarted(): void
    {
        [$headers, $body] = $this->request(true);

        $this->assertStringNotContainsString('Server-Timing', $headers);
        $this->assertStringStartsWith('output before the boot', $body);
        $this->ids($body);
    }
}
