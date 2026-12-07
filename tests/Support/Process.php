<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Support;

/**
 * A child process for the tests that need a fresh one (constants, the end of the request, WP-CLI), started
 * without a shell. Named after Symfony's Process, keeping only what the tests use. stdin is /dev/null, so a child
 * that prompts gets end-of-file at once instead of waiting for the deadline. Both pipes are drained while the child
 * runs, so a talkative child never blocks on a full pipe; stream_set_timeout() has no effect on pipes, hence the
 * deadline.
 */
final class Process
{
    private const int TIMEOUT_SECONDS = 20;

    /**
     * @param list<string>           $command
     * @param ?array<string, string> $env     null: the test process's own environment
     * @param int                    $timeout seconds, as Symfony's Process takes it: a first `docker compose up` pulls
     *                                        images for longer than the default
     * @return array{int, string, string} exit code, stdout, stderr
     */
    public static function run(array $command, ?array $env = null, ?string $cwd = null, int $timeout = self::TIMEOUT_SECONDS): array
    {
        $pipes = [];
        // A program that does not exist is a warning of proc_open(): the exception below says it instead.
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open, WordPress.PHP.NoSilencedErrors.Discouraged -- test-only child process, run without a shell.
        $process = @\proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, $env);
        if (!\is_resource($process)) {
            throw new \RuntimeException(\sprintf('The child process did not start: %s (%s)', \implode(' ', $command), \error_get_last()['message'] ?? 'no reason given'));
        }
        \stream_set_blocking($pipes[1], false);
        \stream_set_blocking($pipes[2], false);
        $output = '';
        $errors = '';
        $deadline = \hrtime(true) + $timeout * 1_000_000_000;
        // Only the first status after the exit holds the exit code.
        $status = \proc_get_status($process);
        while ($status['running']) {
            $output .= (string) \stream_get_contents($pipes[1]);
            $errors .= (string) \stream_get_contents($pipes[2]);
            if (\hrtime(true) > $deadline) {
                \proc_terminate($process);
                self::close($process, $pipes);
                // The last 2000 bytes of stderr: where the child was stuck.
                throw new \RuntimeException(\sprintf("The child process did not exit within %d seconds. End of stderr:\n%s", $timeout, \substr($errors, -2000)));
            }
            \usleep(10_000);
            $status = \proc_get_status($process);
        }
        $output .= (string) \stream_get_contents($pipes[1]);
        $errors .= (string) \stream_get_contents($pipes[2]);
        self::close($process, $pipes);

        return [$status['exitcode'], $output, $errors];
    }

    /**
     * The pipes first: proc_close() waits for the child, which may still be writing to them.
     *
     * @param resource             $process
     * @param array<int, resource> $pipes
     */
    private static function close($process, array $pipes): void // phpcs:ignore Syde.Functions.ArgumentTypeDeclaration.NoArgumentType -- a resource has no native type.
    {
        foreach ($pipes as $pipe) {
            \fclose($pipe); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- a proc_open() pipe, not a file.
        }
        \proc_close($process);
    }
}
