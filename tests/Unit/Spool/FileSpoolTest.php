<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Spool;

use ColinODell\PsrTestLogger\TestLogger;
use n5s\WpObservability\Clock\ClockInterface;
use n5s\WpObservability\Clock\NativeClock;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Exception\RuntimeException;
use n5s\WpObservability\Export\Otlp\Signal;
use n5s\WpObservability\Spool\FileSpool;
use n5s\WpObservability\Spool\Segment;
use n5s\WpObservability\Spool\SpoolInterface;
use n5s\WpObservability\Tests\Support\RecordingStream;
use n5s\WpObservability\Tests\Support\SpoolTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\AbstractLogger;

// phpcs:disable WordPress.WP.AlternativeFunctions -- the files of a test's temporary directory, not WordPress's.
final class FileSpoolTest extends SpoolTestCase
{
    private const string FIRST = 'traces-1800000000-1800000060.jsonl';

    private string $root;

    private string $directory;

    /** @var list<string> the PHP warnings, notices and deprecations raised during a test */
    private array $errors = [];

    /** @var array<mixed> */
    private array $server = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = \sys_get_temp_dir() . '/wpobs-spool-' . \bin2hex(\random_bytes(6));
        \mkdir($this->root, 0700);
        $this->directory = $this->root . '/spool';
        $this->server = $_SERVER;
        // The command line's, which no test may inherit: each test that needs one sets it.
        unset($_SERVER['DOCUMENT_ROOT']);
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- records what the spool lets through, restored in tearDown().
        \set_error_handler(function (int $level, string $message): bool {
            $this->errors[] = $message;

            return true;
        });
    }

    protected function tearDown(): void
    {
        \restore_error_handler();
        $_SERVER = $this->server;
        RecordingStream::unregister();
        self::remove($this->root);
        $this->assertSame([], $this->errors, 'no PHP warning leaves the spool');
    }

    private static function remove(string $path): void
    {
        if (\is_link($path) || \is_file($path)) {
            \unlink($path);

            return;
        }
        if (!\is_dir($path)) {
            return;
        }
        \chmod($path, 0700);
        foreach (\scandir($path) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                self::remove($path . '/' . $name);
            }
        }
        \rmdir($path);
    }

    protected function createSpool(): SpoolInterface
    {
        return new FileSpool($this->directory, clock: $this->clock);
    }

    private function spool(int $maxSize = FileSpool::DEFAULT_MAX_SIZE, ?string $directory = null, ?ClockInterface $clock = null, int $maxAge = FileSpool::DEFAULT_MAX_AGE): FileSpool
    {
        return new FileSpool($directory ?? $this->directory, $maxSize, FileSpool::DEFAULT_INTERVAL, $maxAge, $clock ?? $this->clock);
    }

    private function read(string $name): string
    {
        return (string) \file_get_contents($this->directory . '/' . $name);
    }

    /** @return list<string> the spool's files, sorted */
    private function files(): array
    {
        $names = \array_values(\array_diff(\scandir($this->directory) ?: [], ['.', '..']));
        \sort($names);

        return $names;
    }

    private function file(string $signal, int $minute): string
    {
        return \sprintf('%s-%d-%d.jsonl', $signal, self::START + $minute * 60, self::START + $minute * 60 + 60);
    }

    /** @return list<array{string, string, int}> each line: level, message, count */
    private function lines(TestLogger $logger): array
    {
        return \array_map(static fn (array $record): array => [(string) $record['level'], (string) $record['message'], $record['context']['count'] ?? null], $logger->records);
    }

    private function isRoot(): bool
    {
        return \function_exists('posix_geteuid') && \posix_geteuid() === 0;
    }

    /**
     * Asserts that the stream calls hold $expected in this order, other calls between them allowed: the order a
     * contract needs, not every call the implementation makes.
     *
     * @param list<array{string, string}> $expected
     * @param list<array{string, string}> $calls
     */
    private function assertInOrder(array $expected, array $calls, string $message = ''): void
    {
        $position = 0;
        foreach ($expected as $call) {
            $found = \array_search($call, \array_slice($calls, $position), true);
            $this->assertIsInt($found, \sprintf('%s %s after the call %d of %s', $message, \json_encode($call), $position, \json_encode($calls)));
            $position += $found + 1;
        }
    }

    #[Test]
    public function constructionTouchesNothingOnDisk(): void
    {
        $spool = $this->spool();

        $this->assertDirectoryDoesNotExist($this->directory);
        $this->assertSame([], $spool->getSegments(Signal::Traces));
        $this->assertDirectoryDoesNotExist($this->directory, 'reading a missing spool creates nothing');
    }

    /** @return iterable<string, array{string, int, int, int, string}> */
    public static function invalidArguments(): iterable
    {
        yield 'no directory' => ['', 1, 60, 1, 'The spool needs a directory other than the root.'];
        yield 'the root' => ['//', 1, 60, 1, 'The spool needs a directory other than the root.'];
        yield 'a limit of zero' => ['/tmp/x', 0, 60, 1, 'The spool\'s limit must be at least 1 byte, 0 given.'];
        yield 'a window of zero' => ['/tmp/x', 1, 0, 1, 'The spool\'s window must be from 1 to 86400 seconds, 0 given.'];
        yield 'a window over a day' => ['/tmp/x', 1, 86_401, 1, 'The spool\'s window must be from 1 to 86400 seconds, 86401 given.'];
        yield 'an age limit of zero' => ['/tmp/x', 1, 60, 0, 'The spool\'s age limit must be at least 1 second, 0 given.'];
    }

    #[Test]
    #[DataProvider('invalidArguments')]
    public function theConstructorRefusesWhatCannotWork(string $directory, int $maxSize, int $interval, int $maxAge, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new FileSpool($directory, $maxSize, $interval, $maxAge);
    }

    #[Test]
    public function theLimitsOfTheArgumentsAreAccepted(): void
    {
        $spool = new FileSpool($this->directory . '/', 1, 86_400, 1, $this->clock);
        $spool->push(Signal::Traces, '');

        $this->assertSame(["traces-1799971200-1800057600.jsonl"], $this->files(), 'a trailing slash is dropped; a window of a day starts at midnight');
        $this->assertSame("\n", $this->read('traces-1799971200-1800057600.jsonl'));
    }

    #[Test]
    public function aWindowOfTwoSecondsCutsTheFilesThatWay(): void
    {
        $spool = new FileSpool($this->directory, interval: 2, clock: $this->clock);
        $this->advance(3);
        $spool->push(Signal::Logs, 'a');

        $this->assertSame(['logs-1800000002-1800000004.jsonl'], $this->files());
        $this->advance(1);
        $segments = $spool->getSegments(Signal::Logs);
        $this->assertCount(1, $segments);
        $this->assertSame([(self::START + 2) * self::NANOSECONDS, (self::START + 4) * self::NANOSECONDS], [$segments[0]->startEpochNanos, $segments[0]->epochNanos]);
    }

    #[Test]
    public function theFirstPushCreatesTheDirectoryAndTheFileForTheirOwnerOnly(): void
    {
        $umask = \umask(0);
        try {
            $this->spool()->push(Signal::Traces, '{"resourceSpans":[]}');
        } finally {
            \umask($umask);
        }

        $this->assertSame(0700, \fileperms($this->directory) & 0777);
        $this->assertSame([self::FIRST], $this->files());
        $this->assertSame(0600, \fileperms($this->directory . '/' . self::FIRST) & 0777);
        $this->assertSame("{\"resourceSpans\":[]}\n", $this->read(self::FIRST));
    }

    #[Test]
    public function aDirectoryGivenIsKeptAsItIs(): void
    {
        \mkdir($this->directory, 0750);
        \chmod($this->directory, 0750);

        $this->spool()->push(Signal::Traces, 'a');

        $this->assertSame(0750, \fileperms($this->directory) & 0777);
    }

    #[Test]
    public function eachEntryIsOneLine(): void
    {
        $spool = $this->spool();
        $spool->push(Signal::Metrics, 'a');
        $spool->push(Signal::Metrics, 'b');

        $this->assertSame("a\nb\n", $this->read($this->file('metrics', 0)));
    }

    #[Test]
    public function aPayloadHoldingALineBreakIsRefused(): void
    {
        $spool = $this->spool();
        $spool->push(Signal::Traces, 'a');

        try {
            $spool->push(Signal::Traces, "b\nc");
            $this->fail('A line break was taken.');
        } catch (RuntimeException $exception) {
            $this->assertSame('A spool entry is one line: a payload holding a line break is refused.', $exception->getMessage());
        }
        $this->assertSame("a\n", $this->read(self::FIRST));
    }

    #[Test]
    public function aWindowThatEndsWhileTheLockIsAwaitedSendsTheEntryToTheNextOne(): void
    {
        // The clock is read for the window, then under the lock: there the window is over. It keeps its last time.
        $times = [self::START + 59, self::START + 60];
        $clock = new class ($times) implements ClockInterface {
            /** @param non-empty-list<int> $times */
            public function __construct(private array $times)
            {
            }

            public function now(): int
            {
                $now = $this->times[0];
                if (\count($this->times) > 1) {
                    \array_shift($this->times);
                }

                return $now * 1_000_000_000;
            }
        };

        $this->spool(clock: $clock)->push(Signal::Logs, 'a');

        $this->assertSame([$this->file('logs', 0), $this->file('logs', 1)], $this->files());
        $this->assertSame('', $this->read($this->file('logs', 0)));
        $this->assertSame("a\n", $this->read($this->file('logs', 1)));
    }

    #[Test]
    public function aLastLineThatDoesNotEndIsClosedBeforeTheNextEntry(): void
    {
        $spool = $this->spool();
        $spool->push(Signal::Traces, '{"a":1}');
        \file_put_contents($this->directory . '/' . self::FIRST, '{"b":', \FILE_APPEND);

        $spool->push(Signal::Traces, '{"c":3}');
        $this->advance(60);

        $this->assertSame(['{"a":1}', '{"b":', '{"c":3}'], self::entries(self::first($spool, Signal::Traces)));
    }

    #[Test]
    public function aLastLineThatDoesNotEndIsHandedOutAsItIs(): void
    {
        $spool = $this->spool();
        $spool->push(Signal::Traces, '{"a":1}');
        \file_put_contents($this->directory . '/' . self::FIRST, '{"b":', \FILE_APPEND);
        $this->advance(60);

        $this->assertSame(['{"a":1}', '{"b":'], self::entries(self::first($spool, Signal::Traces)));
    }

    #[Test]
    public function anEntryThatWouldPassTheLimitIsRefusedAndTheFileKept(): void
    {
        $spool = $this->spool(10);
        $spool->push(Signal::Traces, 'abc');

        try {
            $spool->push(Signal::Traces, 'abcdef');
            $this->fail('The limit was passed.');
        } catch (RuntimeException $exception) {
            $this->assertSame('The spool refused an entry of 6 bytes: ' . self::FIRST . ' would pass the limit of 10 bytes.', $exception->getMessage());
        }
        $spool->push(Signal::Traces, 'abcde');

        $this->assertSame("abc\nabcde\n", $this->read(self::FIRST), 'a file may reach the limit, never pass it');
    }

    #[Test]
    public function anEntryLargerThanTheLimitIsRefusedInAnEmptyFile(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The spool refused an entry of 10 bytes: ' . self::FIRST . ' would pass the limit of 10 bytes.');

        $this->spool(10)->push(Signal::Traces, '0123456789');
    }

    #[Test]
    public function aShortWriteIsUndone(): void
    {
        RecordingStream::register();
        $directory = RecordingStream::url($this->directory);
        $spool = $this->spool(directory: $directory);
        $spool->push(Signal::Traces, 'a');
        RecordingStream::$writeLimit = 3;

        try {
            $spool->push(Signal::Traces, 'bcdef');
            $this->fail('A short write was taken.');
        } catch (RuntimeException $exception) {
            $this->assertStringStartsWith('The spool wrote 3 of 6 bytes to ' . self::FIRST . ', undone', $exception->getMessage());
        }
        $this->assertSame("a\n", $this->read(self::FIRST));
        RecordingStream::$writeLimit = null;
        $spool->push(Signal::Traces, 'g');
        $this->assertSame("a\ng\n", $this->read(self::FIRST));
    }

    #[Test]
    public function aWriteThatFailsIsUndone(): void
    {
        RecordingStream::register();
        $spool = $this->spool(directory: RecordingStream::url($this->directory));
        $spool->push(Signal::Traces, 'a');
        RecordingStream::$writeLimit = 0;

        try {
            $spool->push(Signal::Traces, 'b');
            $this->fail('A failed write was taken.');
        } catch (RuntimeException $exception) {
            $this->assertStringStartsWith('The spool wrote 0 of 2 bytes to ' . self::FIRST . ', undone', $exception->getMessage());
        }
        $this->assertSame("a\n", $this->read(self::FIRST));
    }

    #[Test]
    public function theDrainTakesTheLockOfAFileOnceBeforeItReadsIt(): void
    {
        RecordingStream::register();
        $spool = $this->spool(directory: RecordingStream::url($this->directory));
        $spool->push(Signal::Traces, 'a');
        $this->advance(60);
        RecordingStream::$calls = [];

        $segment = self::first($spool, Signal::Traces);
        $handedOut = RecordingStream::$calls;
        RecordingStream::$calls = [];
        $entries = self::entries($segment);

        $path = $this->directory . '/' . self::FIRST;
        $this->assertInOrder([['opendir', $this->directory], ['open rb', $path], ['lock ' . \LOCK_EX, $path], ['lock ' . \LOCK_UN, $path], ['close', $path]], $handedOut);
        $this->assertSame(['a'], $entries);
        $this->assertContains(['open rb', $path], RecordingStream::$calls, 'the entries are read when they are iterated');
        $this->assertNotContains(['lock ' . \LOCK_EX, $path], RecordingStream::$calls, 'the lock is taken once, before the segment is handed out');
    }

    #[Test]
    public function aWriterAppendsUnderTheFilesLock(): void
    {
        RecordingStream::register();
        $spool = $this->spool(directory: RecordingStream::url($this->directory));
        $spool->push(Signal::Traces, 'a');
        RecordingStream::$calls = [];

        $spool->push(Signal::Traces, 'b');

        $path = $this->directory . '/' . self::FIRST;
        $this->assertInOrder([['open r+b', $path], ['lock ' . \LOCK_EX, $path], ['write', $path], ['close', $path]], RecordingStream::$calls);
        $this->assertNotContains(['opendir', $this->directory], RecordingStream::$calls, 'the file\'s creator did the housekeeping');
        $this->assertSame([], \array_filter(RecordingStream::$calls, static fn (array $call): bool => \str_starts_with($call[0], 'open') && !\in_array($call[0], ['open r+b', 'open rb'], true)), 'no open that creates');
    }

    /** The name a call of the recording stream gave a temporary file, the first one it opened. */
    private function getTemporary(string $path): string
    {
        foreach (RecordingStream::$calls as [$call, $name]) {
            if ($call === 'open xb') {
                $this->assertMatchesRegularExpression('/^' . \preg_quote($path, '/') . '\.[0-9a-f]{16}\.tmp$/', $name);

                return $name;
            }
        }
        self::fail('No temporary file was opened: ' . \json_encode(RecordingStream::$calls));
    }

    /**
     * The first writer makes the file under a random name, gives it its mode, then its name (rename() here: a stream
     * wrapper has no link()), and only then opens it as every writer does.
     */
    #[Test]
    public function theFirstWriterOfAFileCreatesItThenAppends(): void
    {
        RecordingStream::register();
        $spool = $this->spool(directory: RecordingStream::url($this->directory));
        \mkdir($this->directory, 0700);

        $spool->push(Signal::Traces, 'a');

        $path = $this->directory . '/' . self::FIRST;
        $temporary = $this->getTemporary($path);
        $this->assertInOrder([['open xb', $temporary], ['chmod 600', $temporary], ['rename ' . $path, $temporary], ['open r+b', $path], ['lock ' . \LOCK_EX, $path], ['write', $path], ['close', $path]], RecordingStream::$calls);
        $this->assertNotContains(['open xb', $path], RecordingStream::$calls, 'never opened under its name with a mode that creates');
        $this->assertSame([self::FIRST], $this->files());
    }

    #[Test]
    public function requeueWritesAnotherFileAndRenamesItOverTheSegment(): void
    {
        RecordingStream::register();
        $spool = $this->spool(directory: RecordingStream::url($this->directory));
        $spool->push(Signal::Logs, 'a');
        $spool->push(Signal::Logs, 'b');
        $this->advance(60);
        $segment = self::first($spool, Signal::Logs);
        RecordingStream::$calls = [];

        $spool->requeue($segment, ['b']);

        $path = $this->directory . '/' . $this->file('logs', 0);
        $temporary = $this->getTemporary($path);
        $this->assertInOrder([['open xb', $temporary], ['chmod 600', $temporary], ['write', $temporary], ['close', $temporary], ['rename ' . $path, $temporary]], RecordingStream::$calls);
        $this->assertNotContains(['write', $path], RecordingStream::$calls, 'the segment itself is never written');
        $this->assertSame("b\n", $this->read($this->file('logs', 0)));
        $this->assertSame(0600, \fileperms($this->directory . '/' . $this->file('logs', 0)) & 0777);
    }

    #[Test]
    public function aRequeueThatFailsLeavesTheSegmentAsItWas(): void
    {
        $spool = $this->spool();
        $spool->push(Signal::Logs, 'a');
        $spool->push(Signal::Logs, 'b');
        $this->advance(60);
        $segment = self::first($spool, Signal::Logs);

        try {
            $spool->requeue($segment, (static function (): \Generator {
                yield 'b';

                throw new \LogicException('the caller failed');
            })());
            $this->fail('The failure was swallowed.');
        } catch (\LogicException $exception) {
            $this->assertSame('the caller failed', $exception->getMessage());
        }

        $this->assertSame([$this->file('logs', 0)], $this->files(), 'no temporary file left');
        $this->assertSame(['a', 'b'], self::entries(self::first($spool, Signal::Logs)));
    }

    #[Test]
    public function aWarningOfTheCallersPayloadsIsNotTheSpools(): void
    {
        $spool = $this->spool();
        $spool->push(Signal::Logs, 'a');
        $this->advance(60);

        $spool->requeue(self::first($spool, Signal::Logs), (static function (): \Generator {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error -- the caller's own warning, which the spool must let through.
            \trigger_error('the caller warned', \E_USER_WARNING);

            yield 'b';
        })());

        $this->assertSame(['the caller warned'], $this->errors);
        $this->errors = [];
        $this->assertSame("b\n", $this->read(self::file('logs', 0)));
    }

    #[Test]
    public function aRequeuedPayloadHoldingALineBreakIsRefused(): void
    {
        $spool = $this->spool();
        $spool->push(Signal::Logs, 'a');
        $this->advance(60);

        try {
            $spool->requeue(self::first($spool, Signal::Logs), ["b\nc"]);
            $this->fail('A line break was taken.');
        } catch (RuntimeException $exception) {
            $this->assertSame('A spool entry is one line: a payload holding a line break is refused.', $exception->getMessage());
        }

        $this->assertSame("a\n", $this->read($this->file('logs', 0)));
        $this->assertSame([$this->file('logs', 0)], $this->files());
    }

    #[Test]
    public function aReaderHoldingTheSegmentKeepsWhatItOpened(): void
    {
        $spool = $this->spool();
        $spool->push(Signal::Logs, 'a');
        $spool->push(Signal::Logs, 'b');
        $this->advance(60);
        $segment = self::first($spool, Signal::Logs);
        $entries = $segment->entries;
        $this->assertInstanceOf(\IteratorAggregate::class, $entries);
        $iterator = $entries->getIterator();
        $this->assertSame('a', $iterator->current());

        $spool->requeue($segment, ['z']);
        $iterator->next();

        $this->assertSame('b', $iterator->current());
        $this->assertSame(['z'], self::entries(self::first($spool, Signal::Logs)));
    }

    #[Test]
    public function aSegmentDeletedMeanwhileReadsAsEmpty(): void
    {
        $spool = $this->spool();
        $spool->push(Signal::Logs, 'a');
        $this->advance(60);
        $segment = self::first($spool, Signal::Logs);
        \unlink($this->directory . '/' . $this->file('logs', 0));

        $this->assertSame([], self::entries($segment));
    }

    #[Test]
    public function theDirectoryHoldsOnlyTheSpoolsFilesInItsListing(): void
    {
        $spool = $this->spool();
        $spool->push(Signal::Traces, 'a');
        $this->assertTrue($spool->acquire());
        foreach (['README', self::FIRST . '.tmp', 'traces-1-2.jsonl', 'spans-1800000000-1800000060.jsonl', 'traces-1800000000-1800000060.json'] as $name) {
            \file_put_contents($this->directory . '/' . $name, "x\n");
        }
        $this->advance(60);

        $this->assertSame([[self::START, self::START + 60, ['a']]], self::describe($spool, Signal::Traces));
        $spool->release();
    }

    /** @return iterable<string, array{Segment}> */
    public static function foreignSegments(): iterable
    {
        yield 'another store\'s id' => [new Segment(Signal::Traces, 0, 60, [], 'traces-0')];
        yield 'a path' => [new Segment(Signal::Traces, 0, 60, [], '../' . self::FIRST)];
        yield 'another signal' => [new Segment(Signal::Logs, 0, 60, [], self::FIRST)];
    }

    #[Test]
    #[DataProvider('foreignSegments')]
    public function aSegmentItDidNotHandOutIsRefused(Segment $segment): void
    {
        $spool = $this->spool();
        $spool->push(Signal::Traces, 'a');

        try {
            $spool->delete($segment);
            $this->fail('A foreign segment was deleted.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame(\sprintf('The segment "%s" is not one a FileSpool hands out.', $segment->id), $exception->getMessage());
        }
        try {
            $spool->requeue($segment, ['b']);
            $this->fail('A foreign segment was rewritten.');
        } catch (InvalidArgumentException) {
        }
        $this->assertSame("a\n", $this->read(self::FIRST));
    }

    #[Test]
    public function aSegmentThatCannotBeDeletedThrows(): void
    {
        if ($this->isRoot()) {
            $this->markTestSkipped('root ignores the directory\'s mode.');
        }
        $spool = $this->spool();
        $spool->push(Signal::Traces, 'a');
        $this->advance(60);
        $segment = self::first($spool, Signal::Traces);
        \chmod($this->directory, 0500);

        try {
            $spool->delete($segment);
            $this->fail('The failure was swallowed.');
        } catch (RuntimeException $exception) {
            $this->assertStringStartsWith('The spool cannot delete ' . $this->directory . '/' . self::FIRST . ': ', $exception->getMessage());
            $this->assertStringContainsString('Permission denied', $exception->getMessage());
        }
        try {
            $spool->requeue($segment, ['b']);
            $this->fail('The failure was swallowed.');
        } catch (RuntimeException $exception) {
            $this->assertStringStartsWith('The spool cannot create ' . $this->directory . '/' . self::FIRST . '.', $exception->getMessage());
            $this->assertStringContainsString('Permission denied', $exception->getMessage());
        }
        \chmod($this->directory, 0700);
        $this->assertSame("a\n", $this->read(self::FIRST));
    }

    #[Test]
    public function anUnreadableDirectoryThrowsAndRaisesNoWarning(): void
    {
        if ($this->isRoot()) {
            $this->markTestSkipped('root ignores the directory\'s mode.');
        }
        $spool = $this->spool();
        $spool->push(Signal::Traces, 'a');
        $this->advance(60);
        \chmod($this->directory, 0000);

        try {
            $spool->getSegments(Signal::Traces);
            $this->fail('The failure was swallowed.');
        } catch (RuntimeException $exception) {
            $this->assertStringStartsWith('The spool cannot read its directory ' . $this->directory . ': ', $exception->getMessage());
        }
        try {
            $spool->push(Signal::Traces, 'b');
            $this->fail('The failure was swallowed.');
        } catch (RuntimeException $exception) {
            $this->assertStringStartsWith('The spool cannot create ' . $this->directory . '/' . $this->file('traces', 1) . '.', $exception->getMessage());
            $this->assertStringContainsString('Permission denied', $exception->getMessage());
        }
        try {
            $spool->acquire();
            $this->fail('The failure was swallowed.');
        } catch (RuntimeException $exception) {
            $this->assertStringStartsWith('The spool cannot create ' . $this->directory . '/spool.lock.', $exception->getMessage());
            $this->assertStringContainsString('Permission denied', $exception->getMessage());
        }
    }

    #[Test]
    public function anUnreadableFileThrowsWhenTheDrainTakesIt(): void
    {
        if ($this->isRoot()) {
            $this->markTestSkipped('root ignores the file\'s mode.');
        }
        $spool = $this->spool();
        $spool->push(Signal::Traces, 'a');
        $this->advance(60);
        \chmod($this->directory . '/' . self::FIRST, 0000);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The spool cannot read ' . $this->directory . '/' . self::FIRST . ': ');

        $spool->getSegments(Signal::Traces);
    }

    #[Test]
    public function aFileThatBecomesUnreadableThrowsWhenItsEntriesAreRead(): void
    {
        if ($this->isRoot()) {
            $this->markTestSkipped('root ignores the file\'s mode.');
        }
        $spool = $this->spool();
        $spool->push(Signal::Traces, 'a');
        $this->advance(60);
        $segment = self::first($spool, Signal::Traces);
        \chmod($this->directory . '/' . self::FIRST, 0000);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The spool cannot read ' . $this->directory . '/' . self::FIRST . ': ');

        self::entries($segment);
    }

    #[Test]
    public function aDirectoryThatCannotBeCreatedThrowsAndRaisesNoWarning(): void
    {
        \file_put_contents($this->directory, 'a file');
        $spool = $this->spool(directory: $this->directory . '/spool');

        try {
            $spool->push(Signal::Traces, 'a');
            $this->fail('The failure was swallowed.');
        } catch (RuntimeException $exception) {
            $this->assertStringStartsWith('The spool cannot create its directory ' . $this->directory . '/spool: ', $exception->getMessage());
        }
        $this->assertTrue($spool->acquire(), 'a missing directory has nothing to drain');
        $this->assertSame([], $spool->getSegments(Signal::Traces));
    }

    #[Test]
    public function aMissingDirectoryIsCreatedWithItsParents(): void
    {
        $spool = $this->spool(directory: $this->directory . '/a/b');

        $spool->push(Signal::Traces, 'a');

        $this->assertFileExists($this->directory . '/a/b/' . self::FIRST);
        $this->assertSame(0700, \fileperms($this->directory . '/a') & 0777);
    }

    #[Test]
    public function acquireWithoutADirectoryCreatesNothingAndTakesTheLockWhenOneAppears(): void
    {
        $first = $this->spool();
        $this->assertTrue($first->acquire());
        $this->assertDirectoryDoesNotExist($this->directory);

        $this->spool()->push(Signal::Traces, 'a');
        $this->advance(60);
        $second = $this->spool();
        $this->assertTrue($second->acquire(), 'the first drain holds no lock yet');

        $this->assertSame([], $first->getSegments(Signal::Traces), 'the second drain has the spool');
        $this->assertCount(1, $second->getSegments(Signal::Traces));
        $second->release();
        $this->assertCount(1, $first->getSegments(Signal::Traces), 'the first drain takes the lock once it is free');
        $this->assertFalse($second->acquire());
        $first->release();
        $this->assertTrue($second->acquire());
        $second->release();
    }

    #[Test]
    public function twoSpoolsOnOneDirectoryExcludeEachOther(): void
    {
        $first = $this->spool();
        $second = $this->spool();
        $first->push(Signal::Traces, 'a');

        $this->assertTrue($first->acquire());
        $this->assertFalse($second->acquire());
        $first->release();
        $this->assertTrue($second->acquire());
        $this->assertFalse($first->acquire());
        $second->release();
        $this->assertSame(0600, \fileperms($this->directory . '/spool.lock') & 0777);
    }

    #[Test]
    public function aSpoolLetsItsLockGoWhenItIsDestroyed(): void
    {
        $first = $this->spool();
        $first->push(Signal::Traces, 'a');
        $this->assertTrue($first->acquire());
        unset($first);

        $this->assertTrue($this->spool()->acquire());
    }

    #[Test]
    public function theOldestClosedWindowsAreDeletedToStayUnderTheLimit(): void
    {
        $logger = new TestLogger();
        $spool = $this->spool(20);
        $spool->setLogger($logger);
        $spool->push(Signal::Traces, \str_repeat('a', 9));
        $this->advance(60);
        $spool->push(Signal::Logs, \str_repeat('b', 9));
        $this->advance(60);
        $spool->push(Signal::Metrics, \str_repeat('c', 9));
        $this->assertSame([], $logger->records, 'twenty bytes fit the limit');

        $this->advance(60);
        $spool->push(Signal::Traces, 'd');

        $this->assertSame([$this->file('logs', 1), $this->file('metrics', 2), $this->file('traces', 3)], $this->files());
        $this->assertSame([['error', '[wp-observability] The spool deleted its 1 oldest window(s) to stay under its limit of 20 bytes.', 1]], $this->lines($logger));
    }

    #[Test]
    public function everyClosedWindowMayGoButNeverACurrentOne(): void
    {
        $logger = new TestLogger();
        $spool = $this->spool(10);
        $spool->setLogger($logger);
        $spool->push(Signal::Traces, \str_repeat('a', 9));
        $spool->push(Signal::Logs, \str_repeat('b', 9));
        $this->advance(30);
        $spool->push(Signal::Metrics, 'c');
        $this->assertSame([], $logger->records, 'the current window is never deleted');

        $this->advance(30);
        $spool->push(Signal::Metrics, 'd');

        // Twenty-two bytes, then twelve, then ten: logs, then metrics, at one start in the order of their names.
        $this->assertSame([$this->file('metrics', 1), $this->file('traces', 0)], $this->files());
        $this->assertSame([['error', '[wp-observability] The spool deleted its 2 oldest window(s) to stay under its limit of 10 bytes.', 2]], $this->lines($logger));
    }

    /** The creator of a window's file does the housekeeping; a push into a file that exists leaves the directory alone. */
    #[Test]
    public function theHousekeepingRunsOncePerFile(): void
    {
        $logger = new TestLogger();
        $spool = $this->spool(20);
        $spool->setLogger($logger);
        $spool->push(Signal::Traces, 'a');
        $this->advance(60);
        $spool->push(Signal::Logs, 'b');
        // Past the limit, but in the closed window, behind the housekeeping's back.
        \file_put_contents($this->directory . '/' . self::FIRST, \str_repeat('x', 30) . "\n", \FILE_APPEND);

        $spool->push(Signal::Logs, 'c');
        $this->assertSame([], $logger->records, 'a push into a file that exists does no housekeeping');
        $this->assertContains(self::FIRST, $this->files());

        $spool->push(Signal::Traces, 'd');
        $this->assertNotContains(self::FIRST, $this->files(), 'the creator of the traces\' file of the window did');
        $this->assertSame([['error', '[wp-observability] The spool deleted its 1 oldest window(s) to stay under its limit of 20 bytes.', 1]], $this->lines($logger));
    }

    #[Test]
    public function windowsThatPileUpAreToldOncePerWindowAndSignal(): void
    {
        $logger = new TestLogger();
        $spool = $this->spool();
        $spool->setLogger($logger);
        for ($minute = 0; $minute < 16; ++$minute) {
            $spool->push(Signal::Traces, 'a');
            $this->advance(60);
        }
        $this->assertSame([], $logger->records, 'fifteen windows waiting say nothing');

        $spool->push(Signal::Traces, 'b');
        $spool->push(Signal::Traces, 'c');
        $spool->push(Signal::Logs, 'd');
        $this->advance(60);
        $spool->push(Signal::Traces, 'e');

        $this->assertSame([
            ['warning', '[wp-observability] 16 window(s) of traces wait in the spool: is the drain running?', 16],
            ['warning', '[wp-observability] 17 window(s) of traces wait in the spool: is the drain running?', 17],
        ], $this->lines($logger));
    }

    #[Test]
    public function aFailingLoggerIsNotTheSpoolsFailure(): void
    {
        $spool = $this->spool(5);
        $spool->setLogger(new class extends AbstractLogger {
            public function log(mixed $level, string|\Stringable $message, array $context = []): void
            {
                throw new \LogicException('the logger failed');
            }
        });
        $spool->push(Signal::Traces, 'abc');
        $spool->push(Signal::Logs, 'a');
        $this->advance(60);

        $spool->push(Signal::Traces, 'def');

        $this->assertSame([$this->file('traces', 0), $this->file('traces', 1)], $this->files(), 'the logs went to make room');
        $this->assertSame("def\n", $this->read($this->file('traces', 1)));
    }

    #[Test]
    public function aWindowThatCannotBeDeletedIsTold(): void
    {
        $logger = new TestLogger();
        $spool = $this->spool(2);
        $spool->setLogger($logger);
        // A directory under a segment's name: listed, measured, never unlinked.
        \mkdir($this->directory . '/' . self::FIRST, 0700, true);
        $this->advance(60);

        $spool->push(Signal::Logs, 'x');

        $lines = $this->lines($logger);
        $this->assertCount(1, $lines);
        $this->assertSame('warning', $lines[0][0]);
        $this->assertStringStartsWith('[wp-observability] The spool could not delete 1 window(s) to stay under its limit: unlink(', $lines[0][1]);
        $this->assertSame(1, $lines[0][2]);
        $this->assertSame("x\n", $this->read($this->file('logs', 1)));
    }

    /** A window goes once it ended the age limit ago, not a nanosecond before, whatever its signal and the size. */
    #[Test]
    public function aWindowOlderThanTheAgeLimitIsDeleted(): void
    {
        $logger = new TestLogger();
        $spool = $this->spool(maxAge: 120);
        $spool->setLogger($logger);
        $spool->push(Signal::Traces, 'a');
        $this->advance(60);
        $spool->push(Signal::Logs, 'b');
        $this->advance(60);
        $this->clock->advance(60 * self::NANOSECONDS - 1);

        // The first window ended 119.999999999 seconds ago.
        $spool->push(Signal::Metrics, 'c');
        $this->assertSame([], $logger->records);
        $this->assertSame([$this->file('logs', 1), $this->file('metrics', 2), $this->file('traces', 0)], $this->files());

        $this->clock->advance(1);
        $spool->push(Signal::Logs, 'd');

        $this->assertSame([$this->file('logs', 1), $this->file('logs', 3), $this->file('metrics', 2)], $this->files());
        $this->assertSame([['error', '[wp-observability] The spool deleted 1 window(s) older than its age limit of 120 seconds.', 1]], $this->lines($logger));
    }

    #[Test]
    public function theDefaultAgeLimitIsADay(): void
    {
        $logger = new TestLogger();
        $spool = $this->spool();
        $spool->setLogger($logger);
        $spool->push(Signal::Traces, 'a');
        $this->advance(60);
        $spool->push(Signal::Traces, 'b');
        $this->advance(86_400 - 60);
        $spool->push(Signal::Traces, 'c');
        $this->assertSame([], $logger->records, 'a day minus a minute after the first window ended');

        $this->advance(60);
        $spool->push(Signal::Traces, 'd');

        $this->assertSame([['error', '[wp-observability] The spool deleted 1 window(s) older than its age limit of 86400 seconds.', 1]], $this->lines($logger));
        $this->assertNotContains(self::FIRST, $this->files());
        $this->assertSame(86_400, FileSpool::DEFAULT_MAX_AGE);
    }

    /**
     * The age goes first: what it deleted no longer counts toward the size, and the size deletes the oldest of what is
     * left, each said in its own line. A window past the age is not one that waits for a drain either.
     */
    #[Test]
    public function theAgeLimitGoesBeforeTheSizeLimit(): void
    {
        $logger = new TestLogger();
        $spool = $this->spool(14, maxAge: 120);
        $spool->setLogger($logger);
        $spool->push(Signal::Traces, \str_repeat('a', 4));
        $this->advance(60);
        $spool->push(Signal::Logs, \str_repeat('b', 4));
        $this->advance(60);
        $spool->push(Signal::Metrics, 'c');
        // Into a file that exists: no housekeeping.
        $spool->push(Signal::Metrics, \str_repeat('c', 9));
        $this->assertSame([], $logger->records);
        $this->advance(60);

        // Twenty-two bytes: the traces' five go for their age, then the logs' five for the size.
        $spool->push(Signal::Metrics, 'd');

        $this->assertSame([$this->file('metrics', 2), $this->file('metrics', 3)], $this->files());
        $this->assertSame([
            ['error', '[wp-observability] The spool deleted 1 window(s) older than its age limit of 120 seconds.', 1],
            ['error', '[wp-observability] The spool deleted its 1 oldest window(s) to stay under its limit of 14 bytes.', 1],
        ], $this->lines($logger));
    }

    /** Within the size limit, the age alone deletes: no size line. */
    #[Test]
    public function aWindowPastTheAgeGoesWithinTheSizeLimit(): void
    {
        $logger = new TestLogger();
        $spool = $this->spool(10, maxAge: 60);
        $spool->setLogger($logger);
        $spool->push(Signal::Traces, \str_repeat('a', 8));
        $this->advance(120);

        $spool->push(Signal::Traces, 'b');

        $this->assertSame([$this->file('traces', 2)], $this->files());
        $this->assertSame([['error', '[wp-observability] The spool deleted 1 window(s) older than its age limit of 60 seconds.', 1]], $this->lines($logger));
    }

    /** Past the age and not deletable: told in its own line, and still counted toward the size. */
    #[Test]
    public function aWindowPastTheAgeThatCannotBeDeletedIsTold(): void
    {
        $logger = new TestLogger();
        $spool = $this->spool(3, maxAge: 120);
        $spool->setLogger($logger);
        // A directory under a segment's name: listed, measured, never unlinked.
        \mkdir($this->directory . '/' . self::FIRST, 0700, true);
        // Three bytes: the size limit alone would keep them.
        \file_put_contents($this->directory . '/' . $this->file('logs', 1), "bb\n");
        $this->advance(180);

        $spool->push(Signal::Logs, 'x');

        $lines = $this->lines($logger);
        $this->assertCount(2, $lines);
        $this->assertSame('warning', $lines[0][0]);
        $this->assertStringStartsWith('[wp-observability] The spool could not delete 1 window(s) older than its age limit: unlink(', $lines[0][1]);
        $this->assertSame(1, $lines[0][2]);
        $this->assertSame(['error', '[wp-observability] The spool deleted its 1 oldest window(s) to stay under its limit of 3 bytes.', 1], $lines[1]);
        $this->assertSame([$this->file('logs', 3), self::FIRST], $this->files());
    }

    #[Test]
    public function aDirectoryThatCannotBeListedIsToldAndTheEntryKept(): void
    {
        if ($this->isRoot()) {
            $this->markTestSkipped('root ignores the directory\'s mode.');
        }
        $logger = new TestLogger();
        $spool = $this->spool();
        $spool->setLogger($logger);
        \mkdir($this->directory, 0700);
        \chmod($this->directory, 0300);

        $spool->push(Signal::Logs, 'x');

        \chmod($this->directory, 0700);
        $lines = $this->lines($logger);
        $this->assertCount(1, $lines);
        $this->assertSame('warning', $lines[0][0]);
        $this->assertStringStartsWith('[wp-observability] The spool cannot list its directory to stay under its limit: The spool cannot read its directory ' . $this->directory . ': ', $lines[0][1]);
        $this->assertSame("x\n", $this->read($this->file('logs', 0)));
    }

    /**
     * Starts a fixture script of tests/fixtures/spool.
     *
     * @param list<string> $arguments
     * @param list<string> $settings php.ini settings, each "name=value"
     * @return array{resource, array<int, resource>}
     */
    private function start(string $script, array $arguments, array $settings = []): array
    {
        $pipes = [];
        $options = [];
        foreach ($settings as $setting) {
            $options[] = '-d';
            $options[] = $setting;
        }
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- test-only child process, run without a shell.
        $process = \proc_open([\PHP_BINARY, ...$options, \dirname(__DIR__, 2) . '/fixtures/spool/' . $script, ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);

        return [$process, $pipes];
    }

    /**
     * A child's output, both pipes read and closed, its exit code asserted.
     *
     * @param resource $process
     * @param array<int, resource> $pipes
     */
    private function finish(mixed $process, array $pipes): string
    {
        $output = \stream_get_contents($pipes[1]) . \stream_get_contents($pipes[2]);
        \fclose($pipes[1]);
        \fclose($pipes[2]);
        $this->assertSame(0, \proc_close($process), $output);

        return $output;
    }

    /**
     * A writer in another process that checked the clock under the file's lock just before its window ended still holds
     * the lock when the drain takes the window: the drain waits for it, so the segment it hands out holds the writer's
     * entry, and nothing is appended to the segment once it is handed out.
     */
    #[Test]
    public function aWindowTakenWhileAWriterHoldsItsLockHandsOutTheWritersEntry(): void
    {
        $spool = $this->spool();
        $spool->push(Signal::Traces, 'a');
        [$process, $pipes] = $this->start('hold.php', [$this->directory, (string) (self::START + 59), 'b', '500']);
        try {
            $this->assertSame("locked\n", \fgets($pipes[1]));
            $this->advance(60);

            $segments = $spool->getSegments(Signal::Traces);

            $this->assertCount(1, $segments);
            $this->assertSame(['a', 'b'], self::entries($segments[0]));
        } finally {
            $this->assertSame('', $this->finish($process, $pipes));
        }
        $this->assertSame(['a', 'b'], self::entries($segments[0]), 'nothing added once handed out');
    }

    /**
     * A directory open_basedir puts out of reach answers false to is_dir() with a warning: no warning leaves the spool,
     * and the drain is told why instead of finding an empty spool.
     */
    #[Test]
    public function aDirectoryOutOfOpenBasedirThrowsAndRaisesNoWarning(): void
    {
        [$process, $pipes] = $this->start('basedir.php', [$this->directory], ['open_basedir=' . \dirname(__DIR__, 3)]);
        $lines = \array_map(
            static fn (string $line): mixed => \json_decode($line, true, flags: \JSON_THROW_ON_ERROR),
            \array_filter(\explode("\n", $this->finish($process, $pipes)), static fn (string $line): bool => $line !== ''),
        );

        $this->assertSame(['push', 'acquire', 'getSegments'], \array_column($lines, 'call'));
        $directory = 'The spool cannot read its directory ' . $this->directory . ': is_dir(): open_basedir restriction in effect.';
        foreach ($lines as $line) {
            $this->assertIsArray($line);
            $this->assertSame([], $line['warnings'], 'no PHP warning');
            $this->assertSame(RuntimeException::class, $line['threw'] ?? null, (string) \json_encode($line));
            $this->assertIsString($line['message']);
            $this->assertStringStartsWith($directory, $line['message']);
        }
        $this->assertDirectoryDoesNotExist($this->directory);
    }

    #[Test]
    public function theDefaultClockIsTheWallClock(): void
    {
        // Times are compared between processes: a clock calibrated once per process would keep a correction out.
        $this->assertInstanceOf(NativeClock::class, (new \ReflectionProperty(FileSpool::class, 'clock'))->getValue(new FileSpool($this->directory)));
    }

    #[Test]
    public function aNameWhoseWindowDoesNotEndAfterItStartsIsNoSegment(): void
    {
        $logger = new TestLogger();
        $spool = $this->spool(5);
        $spool->setLogger($logger);
        $spool->push(Signal::Traces, 'a');
        foreach (['traces-1800000060-1800000000.jsonl', 'traces-1800000000-1800000000.jsonl'] as $name) {
            \file_put_contents($this->directory . '/' . $name, "{}\n");
        }
        $this->advance(120);

        $this->assertSame([[self::START, self::START + 60, ['a']]], self::describe($spool, Signal::Traces));
        $spool->push(Signal::Logs, 'b');
        $this->assertSame([], $logger->records, 'neither counted nor deleted by the housekeeping');
    }

    /**
     * A process killed between making a temporary file and giving it its name, or a drain killed during requeue(),
     * leaves the temporary file; the segment it rewrote is still whole. The next housekeeping removes one older than
     * five minutes and counts a younger one, which a process may be writing.
     */
    #[Test]
    public function theHousekeepingRemovesTheCopiesAKilledDrainLeft(): void
    {
        $logger = new TestLogger();
        $spool = $this->spool(10);
        $spool->setLogger($logger);
        $spool->push(Signal::Traces, 'a');
        $stale = self::FIRST . '.0123456789abcdef.tmp';
        $lock = 'spool.lock.0123456789abcdef.tmp';
        $young = $this->file('logs', 0) . '.fedcba9876543210.tmp';
        foreach ([$stale => 301, $lock => 301, $young => 300] as $name => $age) {
            \file_put_contents($this->directory . '/' . $name, \str_repeat('z', $name === $young ? 9 : 100));
            \touch($this->directory . '/' . $name, self::START + 60 - $age);
        }
        $this->advance(60);

        $spool->push(Signal::Traces, 'b');

        $this->assertSame([$young, $this->file('traces', 1)], $this->files());
        $this->assertSame([['error', '[wp-observability] The spool deleted its 1 oldest window(s) to stay under its limit of 10 bytes.', 1]], $this->lines($logger), 'the young copy counts');
    }

    #[Test]
    public function writersAtOnceLeaveEveryEntryWhole(): void
    {
        $start = (string) (\microtime(true) + 1.0);
        $children = [];
        for ($writer = 0; $writer < 8; ++$writer) {
            $children[] = $this->start('push.php', [$this->directory, (string) $writer, '250', '1', '20000', $start]);
        }
        foreach ($children as [$process, $pipes]) {
            $output = \stream_get_contents($pipes[1]) . \stream_get_contents($pipes[2]);
            \fclose($pipes[1]);
            \fclose($pipes[2]);
            $this->assertSame(0, \proc_close($process), $output);
            $this->assertSame('', $output);
        }

        // A day later every window is over.
        $spool = new FileSpool($this->directory, clock: new TestClock((\time() + 86_400) * self::NANOSECONDS));
        $seen = [];
        foreach ($spool->getSegments(Signal::Traces) as $segment) {
            foreach ($segment->entries as $entry) {
                $decoded = \json_decode($entry, true, flags: \JSON_THROW_ON_ERROR);
                $this->assertIsArray($decoded);
                $this->assertSame($decoded['crc'], \hash('crc32b', (string) $decoded['padding']));
                $seen[] = $decoded['writer'] . ':' . $decoded['rank'];
            }
        }
        $this->assertCount(2000, $seen);
        $this->assertCount(2000, \array_unique($seen));
    }

    #[Test]
    public function aKilledDrainLeavesNoLockBehind(): void
    {
        $spool = $this->spool();
        $spool->push(Signal::Traces, 'a');
        [$process, $pipes] = $this->start('acquire.php', [$this->directory]);
        try {
            $this->assertSame("acquired\n", \fgets($pipes[1]));
            $this->assertFalse($spool->acquire(), 'another process holds the spool');
        } finally {
            // Killed whatever the assertions above said: a child left sleeping would keep its lock.
            \proc_terminate($process, 9);
            for ($status = \proc_get_status($process); $status['running']; $status = \proc_get_status($process)) {
                \usleep(1000);
            }
            \fclose($pipes[1]);
            \fclose($pipes[2]);
            \proc_close($process);
        }

        $this->assertSame(9, $status['termsig']);
        $this->assertTrue($spool->acquire(), 'the kernel let the killed process\'s lock go');
        $spool->release();
    }

    private function getRefusal(string $name, string $reason): string
    {
        return \sprintf('The spool refused %s/%s: %s. Its directory must be one only the site\'s user can write into.', $this->directory, $name, $reason);
    }

    /** @return iterable<string, array{bool}> whether the link leads to a file */
    public static function plantedLinks(): iterable
    {
        yield 'a link to a file of the site' => [true];
        yield 'a link that leads nowhere' => [false];
    }

    /**
     * Another account planted a link under the next window's name: the push is refused, nothing is written through
     * the link, and what a link that leads nowhere names is not created.
     */
    #[Test]
    #[DataProvider('plantedLinks')]
    public function aLinkUnderAWindowsNameIsRefused(bool $hasTarget): void
    {
        \mkdir($this->directory, 0700);
        $target = $this->root . '/site.php';
        if ($hasTarget) {
            \file_put_contents($target, "<?php // a file of the site\n");
        }
        \symlink($target, $this->directory . '/' . self::FIRST);
        $spool = $this->spool();

        try {
            $spool->push(Signal::Traces, '{"url.path":"/<?php echo 1; ?>"}');
            $this->fail('The link was written through.');
        } catch (RuntimeException $exception) {
            $this->assertSame($this->getRefusal(self::FIRST, 'it is a symbolic link'), $exception->getMessage());
        }

        \clearstatcache();
        $this->assertSame($hasTarget ? "<?php // a file of the site\n" : null, \is_file($target) ? \file_get_contents($target) : null, 'nothing written through the link, nothing created');
        $this->assertTrue(\is_link($this->directory . '/' . self::FIRST), 'left as it is');
    }

    /** A file another account made under the next window's name, which it can read: refused, left empty. */
    #[Test]
    #[TestWith([0666])]
    #[TestWith([0644])]
    #[TestWith([0640])]
    public function aFileOfAnotherModeUnderAWindowsNameIsRefused(int $mode): void
    {
        \mkdir($this->directory, 0700);
        $path = $this->directory . '/' . self::FIRST;
        \touch($path);
        \chmod($path, $mode);

        try {
            $this->spool()->push(Signal::Traces, '{"a":1}');
            $this->fail('The file was written into.');
        } catch (RuntimeException $exception) {
            $this->assertSame($this->getRefusal(self::FIRST, \sprintf('its mode is %04o, not the 0600 the spool gives its files', $mode)), $exception->getMessage());
        }

        \clearstatcache();
        $this->assertSame(0, \filesize($path));
        $this->assertSame($mode, \fileperms($path) & 0777);
    }

    /** The same for the lock file, which the drain opens and locks without writing. */
    #[Test]
    #[DataProvider('plantedLinks')]
    public function aLinkUnderTheLockFilesNameIsRefused(bool $hasTarget): void
    {
        \mkdir($this->directory, 0700);
        $target = $this->root . '/site.php';
        if ($hasTarget) {
            \file_put_contents($target, 'x');
            \chmod($target, 0600);
        }
        \symlink($target, $this->directory . '/spool.lock');
        $spool = $this->spool();

        try {
            $spool->acquire();
            $this->fail('The link was locked.');
        } catch (RuntimeException $exception) {
            $this->assertSame($this->getRefusal('spool.lock', 'it is a symbolic link'), $exception->getMessage());
        }

        \clearstatcache();
        $this->assertSame($hasTarget, \file_exists($target), 'not created');
    }

    #[Test]
    public function aLockFileOfAnotherModeIsRefused(): void
    {
        \mkdir($this->directory, 0700);
        \touch($this->directory . '/spool.lock');
        \chmod($this->directory . '/spool.lock', 0644);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($this->getRefusal('spool.lock', 'its mode is 0644, not the 0600 the spool gives its files'));

        $this->spool()->acquire();
    }

    /**
     * What a writer opened is what it checks: a file renamed over the window's name between the open and the lock is
     * not the one it holds, and the entry is refused, whatever the new file is.
     */
    #[Test]
    public function aFileReplacedWhileItIsOpenedIsRefused(): void
    {
        RecordingStream::register();
        $spool = $this->spool(directory: RecordingStream::url($this->directory));
        $spool->push(Signal::Traces, 'a');
        $path = $this->directory . '/' . self::FIRST;
        RecordingStream::$beforeLock = static function (string $locked, int $operation) use ($path): void {
            if ($locked === $path && $operation === \LOCK_EX) {
                \file_put_contents($path . '.new', '');
                \chmod($path . '.new', 0600);
                \rename($path . '.new', $path);
            }
        };

        try {
            $spool->push(Signal::Traces, 'b');
            $this->fail('The entry went to a file no name gives.');
        } catch (RuntimeException $exception) {
            $this->assertSame(
                \sprintf('The spool refused %s/%s: it was replaced while it was opened. Its directory must be one only the site\'s user can write into.', RecordingStream::url($this->directory), self::FIRST),
                $exception->getMessage(),
            );
        }

        RecordingStream::$beforeLock = null;
        $this->assertSame('', $this->read(self::FIRST));
    }

    /** A file the store made, of mode 0600 under the umask the process has, is written into as before. */
    #[Test]
    public function theStoresOwnFilesAreWrittenIntoWhateverTheUmask(): void
    {
        $umask = \umask(0);
        try {
            $spool = $this->spool();
            $spool->push(Signal::Traces, 'a');
            $spool->push(Signal::Traces, 'b');
        } finally {
            \umask($umask);
        }

        $this->assertSame("a\nb\n", $this->read(self::FIRST));
        $this->assertSame(0600, \fileperms($this->directory . '/' . self::FIRST) & 0777);
        $this->assertSame([self::FIRST], $this->files(), 'no temporary file left');
    }

    /** @return iterable<string, array{string, string, bool}> the document root, the spool's directory under the root, whether a warning comes */
    public static function documentRoots(): iterable
    {
        yield 'the spool inside' => ['public', 'public/spool', true];
        yield 'the spool is the document root' => ['public', 'public', true];
        yield 'the spool beside' => ['public', 'spool', false];
        yield 'a name that only starts like the root' => ['public', 'public-spool', false];
        yield 'the root through a link' => ['current', 'releases/1/spool', true];
    }

    /**
     * A directory inside the web server's document root is said once, on resolved paths: a document root reached
     * through a link (a deploy's `current` pointing at a release) catches the directory given by its real path.
     */
    #[Test]
    #[DataProvider('documentRoots')]
    public function aDirectoryInsideTheDocumentRootIsToldOnce(string $root, string $directory, bool $isWarned): void
    {
        \mkdir($this->root . '/releases/1', 0700, true);
        \symlink($this->root . '/releases/1', $this->root . '/current');
        \mkdir($this->root . '/public', 0700);
        $_SERVER['DOCUMENT_ROOT'] = $this->root . '/' . $root;
        $logger = new TestLogger();
        $spool = $this->spool(directory: $this->root . '/' . $directory);
        $spool->setLogger($logger);

        $spool->push(Signal::Traces, 'a');
        $spool->push(Signal::Logs, 'b');

        $real = (string) \realpath($this->root);
        $expected = \sprintf(
            '[wp-observability] The spool\'s directory %s is inside the web server\'s document root %s: whoever guesses a file\'s name can download the telemetry it holds (URLs, SQL summaries, error messages). Give FileSpool a directory outside it.',
            $real . '/' . ($root === 'current' ? 'releases/1/spool' : $directory),
            $real . '/' . ($root === 'current' ? 'releases/1' : $root),
        );
        $this->assertSame($isWarned ? [['warning', $expected, 0]] : [], $this->lines($logger));
    }

    /** @return iterable<string, array{mixed}> */
    public static function noDocumentRoots(): iterable
    {
        yield 'the command line: none' => [null];
        yield 'empty' => [''];
        yield 'not a string' => [['/']];
        yield 'a root that does not resolve' => ['/nonexistent-wpobs-root'];
    }

    #[Test]
    #[DataProvider('noDocumentRoots')]
    public function withoutADocumentRootNothingIsTold(mixed $root): void
    {
        if ($root !== null) {
            $_SERVER['DOCUMENT_ROOT'] = $root;
        }
        $logger = new TestLogger();
        $spool = $this->spool();
        $spool->setLogger($logger);

        $spool->push(Signal::Traces, 'a');

        $this->assertSame([], $logger->records);
    }

    /** The directory is compared once it exists: a first push that could not create it says nothing either. */
    #[Test]
    public function aDirectoryThatDoesNotResolveIsNotTold(): void
    {
        $_SERVER['DOCUMENT_ROOT'] = $this->root;
        \file_put_contents($this->root . '/file', 'a file where a directory should be');
        $logger = new TestLogger();
        $spool = $this->spool(directory: $this->root . '/file/spool');
        $spool->setLogger($logger);

        try {
            $spool->push(Signal::Traces, 'a');
            $this->fail('A file is no directory.');
        } catch (RuntimeException) {
            // The push's own failure, said by the exporters.
        }

        $this->assertSame([], $logger->records);
    }
}

// phpcs:enable
