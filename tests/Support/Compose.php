<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Support;

/**
 * The HTTP suite's `docker compose` calls, run through Process: named after the tool, its methods after Compose's
 * commands. Every call passes the suite's Compose file and the project name of this checkout, `wpobs-http-` and a
 * short hash of the checkout's real path, as Query Monitor names its stack: a git worktree gets a stack of its own, and
 * nothing outside the project is ever touched. The name's rule lives here only; `composer test:stop` reaches it through
 * create().
 */
final readonly class Compose
{
    /** A first up pulls some 850 MB of images. */
    private const int UP_TIMEOUT_SECONDS = 600;

    public function __construct(
        private string $file,
        private string $projectName,
    ) {
    }

    /** The stack of this checkout. */
    public static function create(): self
    {
        $root = (string) \realpath(\dirname(__DIR__, 2));

        return new self($root . '/tests/fixtures/http/compose.yaml', 'wpobs-http-' . \substr(\md5($root), 0, 8));
    }

    /** Whether Docker answers with Compose v2, as Symfony's Process::isTtySupported() asks its own question. */
    public static function isSupported(): bool
    {
        try {
            [$exitCode] = Process::run(['docker', 'compose', 'version']);
        } catch (\RuntimeException) {
            return false;
        }

        return $exitCode === 0;
    }

    public function getProjectName(): string
    {
        return $this->projectName;
    }

    /**
     * Starts the stack, or what changed in it, and returns once every health check passes. The digest of the mounted
     * files is a label of each service that mounts them (compose.yaml), so a container whose files changed since it
     * started is recreated: a daemon reads its configuration once, and a file git replaced is gone from a single-file
     * mount.
     *
     * @throws \RuntimeException with the end of the stack's logs when it cannot start
     */
    public function up(): void
    {
        $env = [...\getenv(), 'WPOBS_FIXTURES_DIGEST' => $this->getFixturesDigest()];
        [$exitCode, $output, $errors] = Process::run($this->command('up', '--detach', '--wait', '--quiet-pull'), $env, timeout: self::UP_TIMEOUT_SECONDS);
        if ($exitCode !== 0) {
            throw new \RuntimeException(\sprintf("docker compose up failed (exit code %d):\n%s\nEnd of the stack's logs:\n%s", $exitCode, \trim($output . "\n" . $errors), $this->logs()));
        }
    }

    /**
     * Runs a command in a running service, without a TTY.
     *
     * @param list<string>          $command
     * @param array<string, string> $env     variables added to the service's environment
     * @return array{int, string, string} exit code, stdout, stderr
     */
    public function exec(string $service, array $command, array $env = []): array
    {
        $options = [];
        foreach ($env as $name => $value) {
            $options[] = '--env';
            $options[] = $name . '=' . $value;
        }

        return Process::run($this->command('exec', '--no-TTY', ...$options, ...[$service, ...$command]));
    }

    /**
     * The host address a service's port is published on.
     *
     * @return string `127.0.0.1:{port}`
     */
    public function port(string $service, int $port): string
    {
        [$exitCode, $output, $errors] = Process::run($this->command('port', $service, (string) $port));
        $address = \trim($output);
        if ($exitCode !== 0 || \preg_match('/^127\.0\.0\.1:\d+$/', $address) !== 1) {
            throw new \RuntimeException(\sprintf('No published address for %s:%d: %s', $service, $port, \trim($output . "\n" . $errors)));
        }

        return $address;
    }

    /**
     * Stops a service's containers and starts them again, as they are: their volumes are kept. A published port may
     * change: read it again with port().
     *
     * @throws \RuntimeException when Compose fails
     */
    public function restart(string $service): void
    {
        [$exitCode, $output, $errors] = Process::run($this->command('restart', $service), timeout: 120);
        if ($exitCode !== 0) {
            throw new \RuntimeException(\sprintf("docker compose restart %s failed (exit code %d):\n%s", $service, $exitCode, \trim($output . "\n" . $errors)));
        }
    }

    /** The last lines of every service's logs. */
    public function logs(int $tail = 30): string
    {
        [, $output, $errors] = Process::run($this->command('logs', '--no-color', '--tail', (string) $tail));

        return \trim($output . "\n" . $errors);
    }

    /** Removes the stack's containers, network and volumes. */
    public function down(): void
    {
        [$exitCode, $output, $errors] = Process::run($this->command('down', '--volumes', '--remove-orphans'), timeout: 120);
        if ($exitCode !== 0) {
            throw new \RuntimeException(\sprintf("docker compose down failed (exit code %d):\n%s", $exitCode, \trim($output . "\n" . $errors)));
        }
    }

    /**
     * A digest of what the services bind-mount: each file's path, inode, time and contents, each directory's path and
     * inode, and the files of a directory of the fixtures as files. A file replaced by git or by an editor gets a new
     * inode even when its contents come back the same.
     */
    private function getFixturesDigest(): string
    {
        $fixtures = \dirname($this->file);
        $lines = [];
        foreach ($this->getBindSources() as $source) {
            if (!\is_dir($source)) {
                $lines[] = $this->describe($source);
                continue;
            }
            $lines[] = $source . ' ' . (int) \fileinode($source);
            if (\str_starts_with($source . '/', $fixtures . '/')) {
                foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS)) as $file) {
                    $lines[] = $this->describe((string) $file);
                }
            }
        }
        \sort($lines);

        return \hash('xxh128', \implode("\n", $lines));
    }

    /**
     * The host paths the services bind-mount, as `docker compose config` resolves them.
     *
     * @return list<string>
     */
    private function getBindSources(): array
    {
        [$exitCode, $output, $errors] = Process::run($this->command('config', '--format', 'json'));
        if ($exitCode !== 0) {
            throw new \RuntimeException(\sprintf("docker compose config failed (exit code %d):\n%s", $exitCode, \trim($errors)));
        }
        $config = \json_decode($output, true, flags: \JSON_THROW_ON_ERROR);
        $sources = [];
        foreach ((array) ($config['services'] ?? []) as $service) {
            foreach ((array) ($service['volumes'] ?? []) as $volume) {
                if (($volume['type'] ?? null) === 'bind' && \is_string($volume['source'] ?? null)) {
                    $sources[] = $volume['source'];
                }
            }
        }

        return \array_values(\array_unique($sources));
    }

    /** A file's path, inode, modification time and contents' hash; a missing file as its path alone. */
    private function describe(string $file): string
    {
        if (!\is_file($file)) {
            return $file;
        }

        return \sprintf('%s %d %d %s', $file, (int) \fileinode($file), (int) \filemtime($file), (string) \hash_file('xxh128', $file));
    }

    /** @return list<string> */
    private function command(string ...$arguments): array
    {
        return ['docker', 'compose', '--file', $this->file, '--project-name', $this->projectName, ...\array_values($arguments)];
    }
}
