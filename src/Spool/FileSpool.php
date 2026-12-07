<?php

declare(strict_types=1);

namespace n5s\WpObservability\Spool;

use n5s\WpObservability\Clock\ClockInterface;
use n5s\WpObservability\Clock\NativeClock;
use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Exception\RuntimeException;
use n5s\WpObservability\Export\Otlp\Signal;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * The spool as a directory of files, after Swiftmailer's `Swift_FileSpool`: one file per signal and per window, in the
 * OTLP file exporter's format (JSON lines, one OTLP request per line, one kind of data per file, `.jsonl`), named
 * `{signal}-{start}-{end}.jsonl` with the window's bounds in Unix seconds, so that a listing sorts by age. Nothing is
 * renamed or deleted while it can still be written: a writer appends under the file's lock and checks the clock under
 * it, so nothing is added to a window once it is over, and the drain takes the lock once before it reads a closed
 * window, so a writer that passed that check has finished. Those times are compared between processes: the clock is the
 * wall clock, read at each call, so that every process agrees on it even after the system's time was corrected.
 *
 * The bounds are a size for every segment the directory holds and an age for each closed window. The process that
 * creates a window's file deletes the windows past the age, then the oldest closed windows until the total fits, and
 * says so, and warns when too many windows of its signal wait for a drain; it also removes the temporary files a killed
 * process left. A single file may not pass the limit either. The site gives the directory, created with mode 0700 when
 * it is missing, its files with mode 0600; construction touches nothing on disk. No PHP warning leaves the class: the
 * calls that may raise one run under a scoped error handler that keeps the message for the exception, never under `@`,
 * and a check of a path that warns (open_basedir) is a failure, not a missing file.
 *
 * The names are predictable, so another account that can write into the directory could plant a file or a link under
 * the next window's. The store writes only into a file it made: it creates a file under a random name and links it
 * into place, never opens a name for writing with a mode that creates, and checks what it opened under the lock (a
 * regular file of mode 0600 that the name still gives without a link), refusing anything else. It reads what it finds,
 * and does not check who owns the directory.
 */
final class FileSpool implements SpoolInterface, LoggerAwareInterface
{
    /** 128 MiB. */
    public const int DEFAULT_MAX_SIZE = 134_217_728;

    /** One minute: one metric point per series and per minute, what the SDK's periodic reader sends. */
    public const int DEFAULT_INTERVAL = 60;

    /** A day, in seconds: backends refuse data hours old anyway, and a drain that never runs leaves a day of files. */
    public const int DEFAULT_MAX_AGE = 86_400;

    /** A day: a window must end before Unix nanoseconds leave the integer range. */
    private const int MAX_INTERVAL = 86_400;

    private const int NANOSECONDS_PER_SECOND = 1_000_000_000;

    private const string LOCK_FILE = 'spool.lock';

    private const string PATTERN = '/^(traces|logs|metrics)-(\d{10,})-(\d{10,})\.jsonl\z/';

    /** A file tempnam() makes beside a segment or the lock file, before it is linked or renamed into place. */
    private const string TEMPORARY_PATTERN = '/^(?:(?:traces|logs|metrics)-\d{10,}-\d{10,}\.jsonl|spool\.lock)\.[0-9a-f]{16}\.tmp\z/';

    /**
     * Seconds after which a temporary file is one a killed process left: a file is linked into place as soon as it is
     * made, a requeue()'s copy renamed as soon as it is written, and the segment it was rewriting is still whole.
     */
    private const int TEMPORARY_FILE_AGE = 300;

    /** More closed windows of one signal than this, and the creator of a window's file warns. */
    private const int WAITING_WINDOW_LIMIT = 15;

    private readonly string $directory;

    private readonly ClockInterface $clock;

    private LoggerInterface $logger;

    /** @var resource|null the lock file of acquire(), held until release() */
    private $lock;

    private bool $isAcquired = false;

    /** The last message the scoped error handler caught. */
    private string $error = '';

    /** @var list<array{string, string, int}> level, message and count of the lines the housekeeping has to say */
    private array $lines = [];

    /** Whether the first push compared the directory with the document root: one store per request, one warning. */
    private bool $isDocumentRootChecked = false;

    /**
     * @param int             $maxAge seconds a closed window may wait, from its end; the housekeeping deletes it after
     * @param ?ClockInterface $clock  the wall clock by default (NativeClock); a test's otherwise
     */
    public function __construct(
        string $directory,
        private readonly int $maxSize = self::DEFAULT_MAX_SIZE,
        private readonly int $interval = self::DEFAULT_INTERVAL,
        private readonly int $maxAge = self::DEFAULT_MAX_AGE,
        ?ClockInterface $clock = null,
    ) {

        $directory = \rtrim($directory, '/');
        if ($directory === '') {
            throw new InvalidArgumentException('The spool needs a directory other than the root.');
        }
        if ($maxSize < 1) {
            throw new InvalidArgumentException(\sprintf('The spool\'s limit must be at least 1 byte, %d given.', $maxSize));
        }
        if ($interval < 1 || $interval > self::MAX_INTERVAL) {
            throw new InvalidArgumentException(\sprintf('The spool\'s window must be from 1 to %d seconds, %d given.', self::MAX_INTERVAL, $interval));
        }
        if ($maxAge < 1) {
            throw new InvalidArgumentException(\sprintf('The spool\'s age limit must be at least 1 second, %d given.', $maxAge));
        }
        $this->directory = $directory;
        $this->clock = $clock ?? new NativeClock();
        $this->logger = new NullLogger();
    }

    public function setLogger(LoggerInterface $logger): void
    {
        $this->logger = $logger;
    }

    /**
     * @throws RuntimeException when the directory or the file cannot be written, the file would pass the limit, or the
     *                          payload holds a line break (an entry is one line)
     */
    public function push(Signal $signal, string $payload): void
    {
        if (\str_contains($payload, "\n")) {
            throw new RuntimeException('A spool entry is one line: a payload holding a line break is refused.');
        }
        $this->catchErrors();
        try {
            $this->write($signal, $payload);
        } finally {
            if (!$this->isDocumentRootChecked) {
                $this->isDocumentRootChecked = true;
                $this->checkDocumentRoot();
            }
            \restore_error_handler();
            $this->report();
        }
    }

    /** @throws RuntimeException when the directory cannot be checked, or the lock file cannot be opened or locked */
    public function acquire(): bool
    {
        if ($this->isAcquired) {
            return false;
        }
        // No directory, nothing to drain: the lock is taken by getSegments() if one appears meanwhile. Creating it here
        // would give it to the drain's user, which may not be the web server's.
        if ($this->isDirectory() && !$this->lock()) {
            return false;
        }
        $this->isAcquired = true;

        return true;
    }

    public function release(): void
    {
        if ($this->lock !== null) {
            \flock($this->lock, \LOCK_UN);
            // phpcs:ignore WordPress.WP.AlternativeFunctions -- the spool's own files, written before WordPress loads.
            \fclose($this->lock);
            $this->lock = null;
        }
        $this->isAcquired = false;
    }

    /**
     * Each closed window's file is locked once and let go before it is handed out: a writer that checked the clock
     * just before the window ended has then written its entry. A file deleted meanwhile is handed out without entries.
     *
     * @return list<Segment>
     * @throws RuntimeException when the directory or a file cannot be read
     */
    public function getSegments(Signal $signal): array
    {
        if (!$this->isDirectory() || ($this->isAcquired && $this->lock === null && !$this->lock())) {
            return [];
        }
        $this->catchErrors();
        try {
            [$files] = $this->getFiles();
        } finally {
            \restore_error_handler();
        }
        $now = $this->clock->now();
        $segments = [];
        foreach ($files as [$name, $fileSignal, $start, $end]) {
            if ($fileSignal === $signal && $end * self::NANOSECONDS_PER_SECOND <= $now) {
                $this->wait($name);
                $segments[] = $this->createSegment($name, $signal, $start, $end);
            }
        }

        return $segments;
    }

    /**
     * @throws InvalidArgumentException for a segment this store did not hand out
     * @throws RuntimeException         when the file is there and cannot be removed
     */
    public function delete(Segment $segment): void
    {
        $path = $this->getPath($segment);
        // phpcs:ignore WordPress.WP.AlternativeFunctions -- the spool's own files, written before WordPress loads.
        $isDeleted = $this->box(static fn (): bool => \unlink($path));
        if (!$isDeleted && $this->exists($path)) {
            throw new RuntimeException(\sprintf('The spool cannot delete %s%s', $path, $this->getReason()));
        }
    }

    /**
     * The entries go into a temporary file (tempnam()) renamed over the segment's: a failure leaves the segment as it
     * was. A segment the limit deleted meanwhile stays deleted. The payloads are the caller's: they are read without
     * the spool's error handler.
     *
     * @throws InvalidArgumentException for a segment this store did not hand out
     * @throws RuntimeException         when the file cannot be rewritten, or a payload holds a line break
     */
    public function requeue(Segment $segment, iterable $payloads): void
    {
        $path = $this->getPath($segment);
        if (!$this->exists($path)) {
            return;
        }
        [$handle, $temporary] = $this->tempnam($path);
        // phpcs:disable WordPress.WP.AlternativeFunctions -- the spool's own files, written before WordPress loads.
        try {
            if ($this->put($handle, $temporary, $payloads) === 0) {
                $this->box(static fn (): bool => \unlink($temporary));
                $this->delete($segment);

                return;
            }
            if (!$this->box(static fn (): bool => \rename($temporary, $path))) {
                throw new RuntimeException(\sprintf('The spool cannot replace %s%s', $path, $this->getReason()));
            }
        } catch (\Throwable $exception) {
            $this->box(static fn (): bool => \unlink($temporary));

            throw $exception;
        }
        // phpcs:enable
    }

    /**
     * Appends to the current window's file under its lock, starting again with the next window's when the clock says
     * the window ended while the lock was awaited.
     */
    private function write(Signal $signal, string $payload): void
    {
        while (true) {
            [$start, $end] = $this->getWindow($this->clock->now());
            $path = $this->directory . '/' . $this->getName($signal, $start, $end);
            $handle = $this->open($path, $signal);
            try {
                if (!\flock($handle, \LOCK_EX)) {
                    throw new RuntimeException(\sprintf('The spool cannot lock %s%s', $path, $this->getReason()));
                }
                if ($this->clock->now() < $end * self::NANOSECONDS_PER_SECOND) {
                    $this->append($handle, $path, $payload, $this->checkFile($handle, $path));

                    return;
                }
            } finally {
                // Closing the file lets its lock go.
                // phpcs:ignore WordPress.WP.AlternativeFunctions -- the spool's own files, written before WordPress loads.
                \fclose($handle);
            }
        }
    }

    /**
     * Opens a window's file for reading and writing, never creating it through that open: a link planted under its
     * name, even one that leads nowhere, creates nothing. The first writer creates the file, which exactly one process
     * wins, and does the housekeeping once for it. What was opened is checked under the file's lock (checkFile()).
     *
     * @return resource
     */
    private function open(string $path, Signal $signal): mixed
    {
        // phpcs:disable WordPress.WP.AlternativeFunctions -- the spool's own files, written before WordPress loads.
        $handle = \fopen($path, 'r+b');
        if ($handle === false) {
            if ($this->create($path)) {
                $this->prune($signal);
            }
            $handle = \fopen($path, 'r+b');
        }
        // phpcs:enable
        if ($handle === false) {
            throw new RuntimeException($this->isLink($path) ? $this->getRefusal($path, 'it is a symbolic link') : \sprintf('The spool cannot open %s%s', $path, $this->getReason()));
        }

        return $handle;
    }

    /**
     * Whether this call created the file, and the directory before it when it was missing. The file is made under a
     * name nobody can foresee (tempnam()), then given its own with link(), which takes a name only when nothing has it
     * and never follows a link: no open ever goes through what another account planted, and no other writer sees the
     * file before its mode is 0600. Where link() cannot work (a filesystem without hard links), rename() gives the name
     * once nothing has it, which two creators at once could both pass.
     *
     * @throws RuntimeException when it cannot be created
     */
    private function create(string $path): bool
    {
        // phpcs:disable WordPress.WP.AlternativeFunctions -- the spool's own files, written before WordPress loads.
        if (!$this->isDirectory() && !$this->box(fn (): bool => \mkdir($this->directory, 0700, true)) && !$this->isDirectory()) {
            throw new RuntimeException(\sprintf('The spool cannot create its directory %s%s', $this->directory, $this->getReason()));
        }
        if ($this->isLink($path) || $this->exists($path)) {
            return false;
        }
        [$handle, $temporary] = $this->tempnam($path);
        \fclose($handle);
        try {
            if ($this->box(static fn (): bool => \link($temporary, $path))) {
                return true;
            }
            if ($this->isLink($path) || $this->exists($path)) {
                return false;
            }
            if (!$this->box(static fn (): bool => \rename($temporary, $path))) {
                throw new RuntimeException(\sprintf('The spool cannot create %s%s', $path, $this->getReason()));
            }

            return true;
        } finally {
            // Gone after rename(): unlink() then warns, which box() keeps.
            $this->box(static fn (): bool => \unlink($temporary));
        }
        // phpcs:enable
    }

    /**
     * Creates a file of mode 0600 beside $path, named after it with a random part and `.tmp`, after Symfony
     * Filesystem's tempnam(). Nobody can plant a link under a name nobody can foresee; the housekeeping removes one a
     * killed process left.
     *
     * @return array{resource, string} the file, opened for writing, and its path
     * @throws RuntimeException when it cannot be created
     */
    private function tempnam(string $path): array
    {
        $temporary = \sprintf('%s.%s.tmp', $path, \bin2hex(\random_bytes(8)));
        // phpcs:disable WordPress.WP.AlternativeFunctions -- the spool's own files, written before WordPress loads.
        $handle = $this->box(static fn (): mixed => \fopen($temporary, 'xb'));
        if ($handle === false) {
            throw new RuntimeException(\sprintf('The spool cannot create %s%s', $temporary, $this->getReason()));
        }
        if (!$this->box(static fn (): bool => \chmod($temporary, 0600))) {
            $exception = new RuntimeException(\sprintf('The spool cannot restrict %s to its owner%s', $temporary, $this->getReason()));
            \fclose($handle);
            $this->box(static fn (): bool => \unlink($temporary));

            throw $exception;
        }
        // phpcs:enable

        return [$handle, $temporary];
    }

    /**
     * What the handle holds, when it is a file the spool made: a file of mode 0600 that the path gives without
     * following a link. The handle is checked, not the path before it was opened, so a link or a file swapped in
     * meanwhile is caught.
     *
     * @param resource $handle
     * @return array<int|string, int> the handle's fstat()
     * @throws RuntimeException otherwise
     */
    private function checkFile(mixed $handle, string $path): array
    {
        $stat = \fstat($handle);
        if ($stat === false) {
            throw new RuntimeException(\sprintf('The spool cannot read the size of %s%s', \basename($path), $this->getReason()));
        }
        $link = $this->box(static fn (): array|false => \lstat($path));
        if ($link !== false && ($link['mode'] & 0170000) === 0120000) {
            throw new RuntimeException($this->getRefusal($path, 'it is a symbolic link'));
        }
        if ($link === false || $link['ino'] !== $stat['ino'] || $link['dev'] !== $stat['dev']) {
            throw new RuntimeException($this->getRefusal($path, 'it was replaced while it was opened'));
        }
        // A file another account made with mode 0600 does not open: the mode alone tells a file the spool made.
        if (($stat['mode'] & 0777) !== 0600) {
            throw new RuntimeException($this->getRefusal($path, \sprintf('its mode is %04o, not the 0600 the spool gives its files', $stat['mode'] & 0777)));
        }

        return $stat;
    }

    /** The message of a file the spool will not write into, and what to do about it. */
    private function getRefusal(string $path, string $reason): string
    {
        return \sprintf('The spool refused %s: %s. Its directory must be one only the site\'s user can write into.', $path, $reason);
    }

    /**
     * Warns when the directory is inside the web server's document root, compared on resolved paths, so that a root
     * reached through a link (a deploy's `current`) counts. Nothing on the command line, which has no document root,
     * nor when either path cannot be resolved (the directory not created yet). It blocks nothing.
     */
    private function checkDocumentRoot(): void
    {
        $root = $_SERVER['DOCUMENT_ROOT'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- a path set by the web server, compared, never printed elsewhere.
        if (!\is_string($root) || $root === '') {
            return;
        }
        $directory = \realpath($this->directory);
        $root = \realpath($root);
        if ($directory === false || $root === false || ($directory !== $root && !\str_starts_with($directory, \rtrim($root, '/') . '/'))) {
            return;
        }
        $this->lines[] = ['warning', \sprintf('[wp-observability] The spool\'s directory %s is inside the web server\'s document root %s: whoever guesses a file\'s name can download the telemetry it holds (URLs, SQL summaries, error messages). Give FileSpool a directory outside it.', $directory, $root), 0];
    }

    /**
     * One write of the entry and its line break, at the end of the file. A last line that does not end, left by a
     * process killed during its write, gets its line break first, so that only that entry is lost. A short write (a full
     * disk, a quota) is undone.
     *
     * @param resource               $handle
     * @param array<int|string, int> $stat   the handle's fstat(), from checkFile()
     */
    private function append(mixed $handle, string $path, string $payload, array $stat): void
    {
        // A size is never negative: max() only tells PHPStan so, for ftruncate().
        $size = \max(0, $stat['size']);
        $data = $payload . "\n";
        // phpcs:ignore WordPress.WP.AlternativeFunctions -- the spool's own files, written before WordPress loads.
        if ($size > 0 && \fseek($handle, $size - 1) === 0 && \fread($handle, 1) !== "\n") {
            $data = "\n" . $data;
        }
        $length = \strlen($data);
        if ($size + $length > $this->maxSize) {
            throw new RuntimeException(\sprintf('The spool refused an entry of %d bytes: %s would pass the limit of %d bytes.', \strlen($payload), \basename($path), $this->maxSize));
        }
        // Not opened for appending, which would create the file: its end is found under the lock.
        \fseek($handle, $size);
        // phpcs:ignore WordPress.WP.AlternativeFunctions -- the spool's own files, written before WordPress loads.
        $written = \fwrite($handle, $data);
        if ($written !== $length) {
            \ftruncate($handle, $size);

            throw new RuntimeException(\sprintf('The spool wrote %d of %d bytes to %s, undone%s', (int) $written, $length, \basename($path), $this->getReason()));
        }
    }

    /**
     * Writes the payloads one per line into the file tempnam() made, and closes it.
     *
     * @param resource         $handle
     * @param iterable<string> $payloads
     * @return int how many were written
     */
    private function put(mixed $handle, string $path, iterable $payloads): int
    {
        // phpcs:disable WordPress.WP.AlternativeFunctions -- the spool's own files, written before WordPress loads.
        try {
            $count = 0;
            foreach ($payloads as $payload) {
                if (\str_contains($payload, "\n")) {
                    throw new RuntimeException('A spool entry is one line: a payload holding a line break is refused.');
                }
                $data = $payload . "\n";
                if ($this->box(static fn (): int|false => \fwrite($handle, $data)) !== \strlen($data)) {
                    throw new RuntimeException(\sprintf('The spool cannot write %s%s', $path, $this->getReason()));
                }
                ++$count;
            }
        } finally {
            \fclose($handle);
        }
        // phpcs:enable

        return $count;
    }

    /**
     * Removes the temporary files a killed drain left, deletes the windows older than the age limit, then the oldest
     * closed windows, whatever their signal, until what the directory holds fits the size limit, then counts the closed
     * windows of this signal that wait. The lines are said once the error handler is gone.
     */
    private function prune(Signal $signal): void
    {
        try {
            [$files, $temporaryFiles] = $this->getFiles();
        } catch (RuntimeException $exception) {
            $this->lines[] = ['warning', \sprintf('[wp-observability] The spool cannot list its directory to stay under its limit: %s', $exception->getMessage()), 0];

            return;
        }
        $now = $this->clock->now();
        $total = 0;
        foreach ($temporaryFiles as [$name, $size, $time]) {
            if ($time >= \intdiv($now, self::NANOSECONDS_PER_SECOND) - self::TEMPORARY_FILE_AGE || !$this->remove($this->directory . '/' . $name)) {
                $total += $size;
            }
        }
        foreach ($files as $file) {
            $total += $file[4];
        }
        [$files, $total] = $this->deleteExpired($files, $total, $now);
        $closed = \array_values(\array_filter($files, static fn (array $file): bool => $file[3] * self::NANOSECONDS_PER_SECOND <= $now));
        $closed = $this->deleteOldest($closed, $total);
        $waiting = \count(\array_filter($closed, static fn (array $file): bool => $file[1] === $signal));
        if ($waiting > self::WAITING_WINDOW_LIMIT) {
            $this->lines[] = ['warning', \sprintf('[wp-observability] %d window(s) of %s wait in the spool: is the drain running?', $waiting, $signal->value), $waiting];
        }
    }

    /**
     * Deletes the windows that ended $maxAge seconds ago or longer, whatever their signal, and says so. One that cannot
     * be deleted is told and still counts toward the size.
     *
     * @param list<array{string, Signal, int, int, int}> $files the segments as getFiles() lists them
     * @return array{list<array{string, Signal, int, int, int}>, int} the segments left, and the bytes the directory holds
     */
    private function deleteExpired(array $files, int $total, int $now): array
    {
        // In seconds, so that no age limit overflows.
        $expiry = \intdiv($now, self::NANOSECONDS_PER_SECOND) - $this->maxAge;
        $left = [];
        $deleted = 0;
        $failed = 0;
        $failure = '';
        foreach ($files as $file) {
            if ($file[3] > $expiry) {
                $left[] = $file;

                continue;
            }
            if ($this->remove($this->directory . '/' . $file[0])) {
                $total -= $file[4];
                ++$deleted;

                continue;
            }
            ++$failed;
            $failure = $this->getReason();
        }
        if ($deleted > 0) {
            $this->lines[] = ['error', \sprintf('[wp-observability] The spool deleted %d window(s) older than its age limit of %d seconds.', $deleted, $this->maxAge), $deleted];
        }
        if ($failed > 0) {
            $this->lines[] = ['warning', \sprintf('[wp-observability] The spool could not delete %d window(s) older than its age limit%s', $failed, $failure), $failed];
        }

        return [$left, $total];
    }

    /**
     * Deletes the oldest closed windows, whatever their signal, until what the directory holds fits the size limit, and
     * says so.
     *
     * @param list<array{string, Signal, int, int, int}> $closed the closed segments, oldest first
     * @return list<array{string, Signal, int, int, int}> the closed segments left
     */
    private function deleteOldest(array $closed, int $total): array
    {
        $deleted = 0;
        $failed = 0;
        $failure = '';
        while ($total > $this->maxSize && $closed !== []) {
            [$name, , , , $size] = \array_shift($closed);
            if ($this->remove($this->directory . '/' . $name)) {
                $total -= $size;
                ++$deleted;

                continue;
            }
            ++$failed;
            $failure = $this->getReason();
        }
        if ($deleted > 0) {
            $this->lines[] = ['error', \sprintf('[wp-observability] The spool deleted its %d oldest window(s) to stay under its limit of %d bytes.', $deleted, $this->maxSize), $deleted];
        }
        if ($failed > 0) {
            $this->lines[] = ['warning', \sprintf('[wp-observability] The spool could not delete %d window(s) to stay under its limit%s', $failed, $failure), $failed];
        }

        return $closed;
    }

    /** Whether the file is gone, removed now or by another process; why not is in getReason(). */
    private function remove(string $path): bool
    {
        try {
            // phpcs:ignore WordPress.WP.AlternativeFunctions -- the spool's own files, written before WordPress loads.
            return $this->box(static fn (): bool => \unlink($path)) || !$this->exists($path);
        } catch (RuntimeException) {
            return false;
        }
    }

    /**
     * The directory's segments, oldest first, with their size, and its temporary files with their size and time; a
     * file deleted while it is listed is left out, and so is a name whose window does not end after it starts.
     *
     * @return array{list<array{string, Signal, int, int, int}>, list<array{string, int, int}>} the segments' name,
     *         signal, start and end in seconds and size; the temporary files' name, size and modification time in seconds
     * @throws RuntimeException when the directory cannot be listed
     */
    private function getFiles(): array
    {
        \clearstatcache();
        $names = \scandir($this->directory);
        if ($names === false) {
            throw new RuntimeException(\sprintf('The spool cannot read its directory %s%s', $this->directory, $this->getReason()));
        }
        $files = [];
        $temporaryFiles = [];
        foreach ($names as $name) {
            $path = $this->directory . '/' . $name;
            if (\preg_match(self::TEMPORARY_PATTERN, $name) === 1) {
                $size = \filesize($path);
                $time = \filemtime($path);
                if ($size !== false && $time !== false) {
                    $temporaryFiles[] = [$name, $size, $time];
                }

                continue;
            }
            if (\preg_match(self::PATTERN, $name, $matches) !== 1 || (int) $matches[2] >= (int) $matches[3]) {
                continue;
            }
            $size = \filesize($path);
            if ($size !== false) {
                $files[] = [$name, Signal::from($matches[1]), (int) $matches[2], (int) $matches[3], $size];
            }
        }
        \usort($files, static fn (array $a, array $b): int => [$a[2], $a[0]] <=> [$b[2], $b[0]]);

        return [$files, $temporaryFiles];
    }

    /**
     * Takes the lock of a closed window's file once and lets it go: a writer still holding it finishes first. Nothing
     * when the file was deleted meanwhile.
     *
     * @throws RuntimeException when the file is there and cannot be opened
     */
    private function wait(string $name): void
    {
        $path = $this->directory . '/' . $name;
        $this->catchErrors();
        try {
            // phpcs:ignore WordPress.WP.AlternativeFunctions -- the spool's own files, written before WordPress loads.
            $handle = \fopen($path, 'rb');
            if ($handle === false) {
                if ($this->exists($path)) {
                    throw new RuntimeException(\sprintf('The spool cannot read %s%s', $path, $this->getReason()));
                }

                return;
            }
            \flock($handle, \LOCK_EX);
            \flock($handle, \LOCK_UN);
            // phpcs:ignore WordPress.WP.AlternativeFunctions -- the spool's own files, written before WordPress loads.
            \fclose($handle);
        } finally {
            \restore_error_handler();
        }
    }

    private function createSegment(string $name, Signal $signal, int $start, int $end): Segment
    {
        $path = $this->directory . '/' . $name;
        $entries = new /** @implements \IteratorAggregate<int, string> */
        readonly class ($this->read(...), $path) implements \IteratorAggregate {
            /** @param \Closure(string): \Generator<int, string> $read */
            public function __construct(
                private \Closure $read,
                private string $path,
            ) {
            }

            /** @return \Traversable<int, string> */
            public function getIterator(): \Traversable
            {
                return ($this->read)($this->path);
            }
        };

        return new Segment($signal, $start * self::NANOSECONDS_PER_SECOND, $end * self::NANOSECONDS_PER_SECOND, $entries, $name);
    }

    /**
     * The file's lines without their line break, a last line that does not end as it is (the drain drops what it cannot
     * read). Nothing when the file was deleted. The error handler is set around each call only: a generator hands
     * control back to its reader between lines.
     *
     * @return \Generator<int, string>
     * @throws RuntimeException when the file is there and cannot be read
     */
    private function read(string $path): \Generator
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions -- the spool's own files, written before WordPress loads.
        $handle = $this->box(static fn (): mixed => \fopen($path, 'rb'));
        if ($handle === false && $this->exists($path)) {
            throw new RuntimeException(\sprintf('The spool cannot read %s%s', $path, $this->getReason()));
        }
        if ($handle !== false) {
            try {
                for ($line = $this->readLine($handle, $path); $line !== null; $line = $this->readLine($handle, $path)) {
                    yield $line;
                }
            } finally {
                // phpcs:ignore WordPress.WP.AlternativeFunctions -- the spool's own files, written before WordPress loads.
                \fclose($handle);
            }
        }
    }

    /**
     * The next line without its line break; null at the end of the file.
     *
     * @param resource $handle
     * @throws RuntimeException when the file cannot be read
     */
    private function readLine(mixed $handle, string $path): ?string
    {
        $this->catchErrors();
        try {
            $line = \fgets($handle);
            $isEnd = $line === false && \feof($handle);
        } finally {
            \restore_error_handler();
        }
        if ($isEnd) {
            return null;
        }
        if ($line === false) {
            throw new RuntimeException(\sprintf('The spool cannot read %s%s', $path, $this->getReason()));
        }

        return \str_ends_with($line, "\n") ? \substr($line, 0, -1) : $line;
    }

    /**
     * Opens the lock file, created with mode 0600 when missing, and takes it without waiting.
     *
     * @throws RuntimeException when it cannot be opened, or the filesystem cannot lock
     */
    private function lock(): bool
    {
        $path = $this->directory . '/' . self::LOCK_FILE;
        $this->catchErrors();
        try {
            // phpcs:disable WordPress.WP.AlternativeFunctions -- the spool's own files, written before WordPress loads.
            $this->create($path);
            $handle = \fopen($path, 'rb');
            if ($handle === false) {
                throw new RuntimeException($this->isLink($path) ? $this->getRefusal($path, 'it is a symbolic link') : \sprintf('The spool cannot open its lock file %s%s', $path, $this->getReason()));
            }
            try {
                $this->checkFile($handle, $path);
            } catch (RuntimeException $exception) {
                \fclose($handle);

                throw $exception;
            }
            // phpcs:enable
            $wouldBlock = 0;
            if (!\flock($handle, \LOCK_EX | \LOCK_NB, $wouldBlock)) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions -- the spool's own files, written before WordPress loads.
                \fclose($handle);
                if ($wouldBlock !== 1) {
                    throw new RuntimeException(\sprintf('The spool cannot lock %s%s', $path, $this->getReason()));
                }

                return false;
            }
        } finally {
            \restore_error_handler();
        }
        $this->lock = $handle;

        return true;
    }

    /**
     * The window that holds a time, in Unix seconds.
     *
     * @return array{int, int} start and end
     */
    private function getWindow(int $epochNanos): array
    {
        $seconds = \intdiv($epochNanos, self::NANOSECONDS_PER_SECOND);
        $start = $seconds - $seconds % $this->interval;

        return [$start, $start + $this->interval];
    }

    private function getName(Signal $signal, int $start, int $end): string
    {
        return \sprintf('%s-%010d-%010d.jsonl', $signal->value, $start, $end);
    }

    /** @throws InvalidArgumentException for a segment this store did not hand out */
    private function getPath(Segment $segment): string
    {
        if (\preg_match(self::PATTERN, $segment->id, $matches) !== 1 || $matches[1] !== $segment->signal->value) {
            throw new InvalidArgumentException(\sprintf('The segment "%s" is not one a FileSpool hands out.', $segment->id));
        }

        return $this->directory . '/' . $segment->id;
    }

    /**
     * @phpstan-impure
     * @throws RuntimeException when the check warns
     */
    private function isDirectory(): bool
    {
        return $this->check(fn (): bool => \is_dir($this->directory), $this->directory);
    }

    /**
     * @phpstan-impure
     * @throws RuntimeException when the check warns
     */
    private function exists(string $path): bool
    {
        return $this->check(static fn (): bool => \file_exists($path), $path);
    }

    /**
     * Whether the path is a symbolic link, one that leads nowhere included, which exists() does not see.
     *
     * @phpstan-impure
     * @throws RuntimeException when the check warns
     */
    private function isLink(string $path): bool
    {
        return $this->check(static fn (): bool => \is_link($path), $path);
    }

    /**
     * A check of a path, read again from the filesystem, under its own error handler: false is a missing path; a
     * warning is a path PHP may not reach (open_basedir answers false with one), a failure. The reason of the call
     * before it is kept for its exception.
     *
     * @param \Closure(): bool $check
     * @throws RuntimeException when the check warns
     */
    private function check(\Closure $check, string $path): bool
    {
        \clearstatcache(true, $path);
        $reason = $this->error;
        $result = $this->box($check);
        if ($this->error !== '') {
            throw new RuntimeException(\sprintf('The spool cannot read %s%s%s', $path === $this->directory ? 'its directory ' : '', $path, $this->getReason()));
        }
        $this->error = $reason;

        return $result;
    }

    /**
     * Runs one file call under the scoped error handler, after Symfony Filesystem's box().
     *
     * @template T
     * @param \Closure(): T $call
     * @return T
     */
    private function box(\Closure $call): mixed
    {
        $this->catchErrors();
        try {
            return $call();
        } finally {
            \restore_error_handler();
        }
    }

    /** What the scoped error handler caught, as the end of a sentence. */
    private function getReason(): string
    {
        return $this->error === '' ? '.' : ': ' . $this->error;
    }

    private function catchErrors(): void
    {
        $this->error = '';
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- scoped to the spool's own file calls, restored after each, as Monolog's StreamHandler does.
        \set_error_handler(function (int $level, string $message): bool {
            $this->error = $message;

            return true;
        });
    }

    /** Says what the housekeeping found; a logger that fails is not the spool's failure. */
    private function report(): void
    {
        $lines = $this->lines;
        $this->lines = [];
        foreach ($lines as [$level, $message, $count]) {
            try {
                $this->logger->log($level, $message, ['count' => $count]);
            } catch (\Throwable) {
                // A failing logger has nowhere to be reported: dropped on purpose, as Rescue does.
            }
        }
    }
}
