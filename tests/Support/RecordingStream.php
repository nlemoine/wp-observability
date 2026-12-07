<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Support;

/**
 * A stream wrapper over the real filesystem that records its calls and can shorten writes, for what a temporary
 * directory cannot show: the order of a lock and a read, a write a full disk cuts short. `wpobs-recording:///tmp/x` is
 * `/tmp/x`. The calls of PHP's userspace wrapper protocol, named as the manual names them; each records its name (with
 * the mode or the lock operation) and the path.
 */
// phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps, WordPress.WP.AlternativeFunctions -- PHP's stream wrapper protocol names the methods; the calls are its real files.
final class RecordingStream
{
    public const string SCHEME = 'wpobs-recording';

    /** @var list<array{string, string}> each call and its path */
    public static array $calls = [];

    /** How many bytes the writes may still take before every write takes none, as on a full disk; null for no limit. */
    public static ?int $writeLimit = null;

    /** @var ?\Closure(string, int): void called with the path and the operation before each lock, as another process would act */
    public static ?\Closure $beforeLock = null;

    /** @var resource|null set by PHP */
    public $context;

    /** @var resource|null */
    private $handle;

    /** @var resource|null */
    private $directory;

    private string $path = '';

    public static function register(): void
    {
        if (!\in_array(self::SCHEME, \stream_get_wrappers(), true)) {
            \stream_wrapper_register(self::SCHEME, self::class);
        }
        self::$calls = [];
        self::$writeLimit = null;
        self::$beforeLock = null;
    }

    public static function unregister(): void
    {
        self::$beforeLock = null;
        if (\in_array(self::SCHEME, \stream_get_wrappers(), true)) {
            \stream_wrapper_unregister(self::SCHEME);
        }
    }

    public static function url(string $path): string
    {
        return self::SCHEME . '://' . $path;
    }

    private function path(string $url): string
    {
        return \substr($url, \strlen(self::SCHEME) + 3);
    }

    private function record(string $call, string $path): void
    {
        self::$calls[] = [$call, $path];
    }

    public function stream_open(string $url, string $mode): bool
    {
        $this->path = $this->path($url);
        $this->record('open ' . $mode, $this->path);
        $handle = \fopen($this->path, $mode);
        if ($handle === false) {
            return false;
        }
        $this->handle = $handle;

        return true;
    }

    public function stream_write(string $data): int
    {
        $this->record('write', $this->path);
        if (self::$writeLimit !== null) {
            $data = \substr($data, 0, self::$writeLimit);
            self::$writeLimit -= \strlen($data);
        }

        return (int) \fwrite($this->handle(), $data);
    }

    public function stream_read(int $count): string|false
    {
        $this->record('read', $this->path);

        return \fread($this->handle(), \max(1, $count));
    }

    public function stream_eof(): bool
    {
        return \feof($this->handle());
    }

    public function stream_seek(int $offset, int $whence): bool
    {
        return \fseek($this->handle(), $offset, $whence) === 0;
    }

    public function stream_tell(): int
    {
        return (int) \ftell($this->handle());
    }

    /** @return array<int|string, int>|false */
    public function stream_stat(): array|false
    {
        return \fstat($this->handle());
    }

    public function stream_lock(int $operation): bool
    {
        $this->record('lock ' . $operation, $this->path);
        if (self::$beforeLock instanceof \Closure) {
            (self::$beforeLock)($this->path, $operation);
        }

        return \flock($this->handle(), $operation);
    }

    public function stream_truncate(int $size): bool
    {
        $this->record('truncate ' . $size, $this->path);

        return \ftruncate($this->handle(), \max(0, $size));
    }

    public function stream_flush(): bool
    {
        return \fflush($this->handle());
    }

    public function stream_close(): void
    {
        $this->record('close', $this->path);
        \fclose($this->handle());
        $this->handle = null;
    }

    public function stream_set_option(): bool
    {
        return false;
    }

    public function stream_metadata(string $url, int $option, mixed $value): bool
    {
        $path = $this->path($url);
        if ($option === \STREAM_META_ACCESS && \is_int($value)) {
            $this->record('chmod ' . \decoct($value), $path);

            return \chmod($path, $value);
        }

        return false;
    }

    /** @return array<int|string, int>|false */
    public function url_stat(string $url, int $flags): array|false
    {
        $path = $this->path($url);
        // lstat() and is_link() ask for the link itself, as PHP's own wrapper answers them.
        $isLink = ($flags & \STREAM_URL_STAT_LINK) !== 0;
        if (!\file_exists($path) && (!$isLink || !\is_link($path))) {
            if (($flags & \STREAM_URL_STAT_QUIET) === 0) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error, WordPress.Security.EscapeOutput.OutputNotEscaped -- the warning PHP's own wrapper raises, never printed.
                \trigger_error(\sprintf('stat(): stat failed for %s', $url), \E_USER_WARNING);
            }

            return false;
        }

        return $isLink ? \lstat($path) : \stat($path);
    }

    public function unlink(string $url): bool
    {
        $path = $this->path($url);
        $this->record('unlink', $path);

        return \unlink($path);
    }

    public function rename(string $from, string $to): bool
    {
        $this->record('rename ' . $this->path($to), $this->path($from));

        return \rename($this->path($from), $this->path($to));
    }

    public function mkdir(string $url, int $mode, int $options): bool
    {
        $path = $this->path($url);
        $this->record('mkdir ' . \decoct($mode), $path);

        return \mkdir($path, $mode, ($options & \STREAM_MKDIR_RECURSIVE) !== 0);
    }

    public function dir_opendir(string $url): bool
    {
        $path = $this->path($url);
        $this->record('opendir', $path);
        $directory = \opendir($path);
        if ($directory === false) {
            return false;
        }
        $this->directory = $directory;

        return true;
    }

    public function dir_readdir(): string|false
    {
        return $this->directory === null ? false : \readdir($this->directory);
    }

    public function dir_rewinddir(): bool
    {
        if ($this->directory !== null) {
            \rewinddir($this->directory);
        }

        return true;
    }

    public function dir_closedir(): bool
    {
        if ($this->directory !== null) {
            \closedir($this->directory);
            $this->directory = null;
        }

        return true;
    }

    /** @return resource */
    private function handle(): mixed
    {
        if ($this->handle === null) {
            throw new \LogicException('The stream is not open.');
        }

        return $this->handle;
    }
}

// phpcs:enable
