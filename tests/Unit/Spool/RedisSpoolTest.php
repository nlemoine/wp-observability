<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Spool;

use ColinODell\PsrTestLogger\TestLogger;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Exception\RuntimeException;
use n5s\WpObservability\Export\Otlp\Signal;
use n5s\WpObservability\Spool\RedisSpool;
use n5s\WpObservability\Spool\Segment;
use n5s\WpObservability\Tests\Support\Process;
use n5s\WpObservability\Tests\Support\RecordingRedisConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Predis\Client;
use Predis\ClientException;
use Predis\ClientInterface;
use Predis\Connection\Cluster\PredisCluster;
use Predis\Connection\Cluster\RedisCluster;
use Predis\Response\Error;
use Predis\Response\ServerException;
use Symfony\Component\Cache\Exception\InvalidArgumentException as CacheInvalidArgumentException;

/**
 * RedisSpool without a server: what it sends each client and what it makes of each reply, on clients that record the
 * calls and answer from a queue. phpredis's cases need the extension (skipped without it, failed on CI); Predis's run
 * everywhere.
 */
final class RedisSpoolTest extends TestCase
{
    private const int NANOSECONDS = 1_000_000_000;

    private const int START = 1_800_000_000;

    private const string FIRST = 'traces-1800000000-1800000060';

    private ?RecordingRedisConnection $connection = null;

    private ?\Redis $phpredis = null;

    /** @return iterable<string, array{string}> */
    public static function clients(): iterable
    {
        yield 'Predis' => ['predis'];
        yield 'Predis without exceptions' => ['predis-quiet'];
        yield 'phpredis' => ['phpredis'];
    }

    /** @param list<mixed> $replies each reply, a throwable to throw, or a Predis Error for a server's error */
    private function client(string $name, array $replies = []): \Redis|ClientInterface
    {
        if ($name !== 'phpredis') {
            $this->connection = new RecordingRedisConnection($replies);

            return new Client($this->connection, ['exceptions' => $name === 'predis']);
        }
        $this->requireExtension();
        $this->phpredis = new class ($replies) extends \Redis {
            /** @var list<list<mixed>> */
            public array $calls = [];

            /** @var list<?string> the last error each call found */
            public array $errors = [];

            private ?string $error = null;

            /** @param list<mixed> $replies */
            public function __construct(private array $replies)
            {
            }

            /** @param array<mixed> $args */
            public function eval(string $script, array $args = [], int $numKeys = 0): mixed
            {
                $this->calls[] = [$script, $numKeys, ...$args];
                $this->errors[] = $this->error;
                $reply = \array_shift($this->replies);
                if ($reply instanceof \Throwable) {
                    throw $reply;
                }
                if ($reply instanceof Error) {
                    $this->error = $reply->getMessage();

                    return false;
                }

                return $reply;
            }

            public function getLastError(): ?string
            {
                return $this->error;
            }

            public function clearLastError(): bool
            {
                $this->error = null;

                return true;
            }
        };

        return $this->phpredis;
    }

    /** @param list<mixed> $replies */
    private function spool(string $client, array $replies = [], int $maxSize = RedisSpool::DEFAULT_MAX_SIZE, bool $hasClock = true): RedisSpool
    {
        return new RedisSpool($this->client($client, $replies), 'p', $maxSize, clock: $hasClock ? new TestClock(self::START * self::NANOSECONDS) : null);
    }

    /** @return list<list<string>> each call: the script, the number of keys, the prefix, then ARGV */
    private function calls(): array
    {
        $calls = $this->phpredis instanceof \Redis ? $this->phpredis->calls : [];
        foreach ($this->connection->commands ?? [] as [$id, $arguments]) {
            $this->assertSame('EVAL', $id);
            $calls[] = $arguments;
        }

        return \array_map(static fn (array $call): array => \array_map(\strval(...), $call), $calls);
    }

    private function script(string $name): string
    {
        $script = (new \ReflectionClassConstant(RedisSpool::class, $name))->getValue();
        $this->assertIsString($script);

        return $script;
    }

    /** Skips without ext-redis, fails instead when CI is set. */
    private function requireExtension(): void
    {
        if (\extension_loaded('redis')) {
            return;
        }
        if ((string) \getenv('CI') !== '') {
            $this->fail('The redis extension is not loaded.');
        }
        $this->markTestSkipped('The redis extension is not loaded.');
    }

    private function clientException(string $client, string $message): \Throwable
    {
        if ($client !== 'phpredis') {
            return new ClientException($message);
        }
        $this->requireExtension();

        return new \RedisException($message);
    }

    private static function segment(string $id = self::FIRST, Signal $signal = Signal::Traces): Segment
    {
        return new Segment($signal, self::START * self::NANOSECONDS, (self::START + 60) * self::NANOSECONDS, [], $id);
    }

    /** @return list<array{string, string, int}> each line: level, message, count */
    private function lines(TestLogger $logger): array
    {
        return \array_map(static fn (array $record): array => [(string) $record['level'], (string) $record['message'], $record['context']['count'] ?? null], $logger->records);
    }

    /** @return iterable<string, array{string, int, int, int, string}> */
    public static function invalidArguments(): iterable
    {
        yield 'no prefix' => ['', 1, 60, 1, 'The spool needs a prefix for its keys.'];
        yield 'a limit of zero' => ['p', 0, 60, 1, 'The spool\'s limit must be at least 1 byte, 0 given.'];
        yield 'a window of zero' => ['p', 1, 0, 1, 'The spool\'s window must be from 1 to 86400 seconds, 0 given.'];
        yield 'a window over a day' => ['p', 1, 86_401, 1, 'The spool\'s window must be from 1 to 86400 seconds, 86401 given.'];
        yield 'an age limit of zero' => ['p', 1, 60, 0, 'The spool\'s age limit must be at least 1 second, 0 given.'];
    }

    #[Test]
    #[DataProvider('invalidArguments')]
    public function theConstructorRefusesWhatCannotWork(string $prefix, int $maxSize, int $interval, int $maxAge, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new RedisSpool($this->client('predis'), $prefix, $maxSize, $interval, $maxAge);
    }

    #[Test]
    public function theLimitsOfTheArgumentsAreAcceptedAndConstructionSendsNothing(): void
    {
        $spool = new RedisSpool($this->client('predis', [[2, 'traces-1799971200-1800057600'], [0, 0, 0]]), ' ', 1, 86_400, 1, new TestClock(self::START * self::NANOSECONDS));
        $this->assertSame([], $this->calls());

        $spool->push(Signal::Traces, '');

        $this->assertSame([$this->script('PUSH'), '1', ' ', '1800000000', '', '120000', 'traces', '86400', '1', ''], $this->calls()[0]);
        $this->assertSame([$this->script('PRUNE'), '1', ' ', '1800000000', '', '120000', 'traces', '1', '1'], $this->calls()[1]);
        $this->assertSame(33_554_432, RedisSpool::DEFAULT_MAX_SIZE);
        $this->assertSame(60, RedisSpool::DEFAULT_INTERVAL);
        $this->assertSame(86_400, RedisSpool::DEFAULT_MAX_AGE);
    }

    #[Test]
    #[DataProvider('clients')]
    public function eachCallIsOneScriptWithThePrefixAsItsOnlyKey(string $client): void
    {
        $spool = $this->spool($client, [[1, self::FIRST]], hasClock: false);

        $spool->push(Signal::Logs, "a\0\xff");

        $this->assertSame([[$this->script('PUSH'), '1', 'p', '', '', '120000', 'logs', '60', '33554432', "a\0\xff"]], $this->calls(), 'the server\'s clock: no time sent');
    }

    #[Test]
    #[DataProvider('clients')]
    public function aClientsFailureBecomesThePackagesException(string $client): void
    {
        $failures = [
            $this->clientException($client, 'Connection refused [tcp://127.0.0.1:1]'),
            new Error('OOM command not allowed when used memory > \'maxmemory\'.'),
            // symfony/cache's lazy client, when it cannot connect.
            new CacheInvalidArgumentException('Redis connection failed: (Connection refused).'),
        ];
        foreach ($failures as $failure) {
            $spool = $this->spool($client, [$failure]);
            try {
                $spool->push(Signal::Traces, 'a');
                $this->fail('the failure went through');
            } catch (RuntimeException $exception) {
                $message = $failure instanceof Error ? $failure->getMessage() : $failure->getMessage();
                $this->assertSame('The spool\'s call to Redis failed: ' . $message, $exception->getMessage());
            }
        }
    }

    #[Test]
    public function phpredisClearsItsLastErrorAroundEachCall(): void
    {
        $spool = $this->spool('phpredis', [[1, self::FIRST]]);
        $this->assertInstanceOf(\Redis::class, $this->phpredis);
        // An error of a call the site made, before the spool's.
        (new \ReflectionProperty($this->phpredis, 'error'))->setValue($this->phpredis, 'ERR the site\'s own');

        $spool->push(Signal::Traces, 'a');

        $this->assertSame([null], $this->phpredis->errors, 'cleared before the call: the site\'s error is not the spool\'s');
        $this->assertNull($this->phpredis->getLastError(), 'and after it');
    }

    #[Test]
    public function phpredisErrorOfTheCallIsClearedAfterIt(): void
    {
        $spool = $this->spool('phpredis', [new Error('OOM command not allowed')]);
        $this->assertInstanceOf(\Redis::class, $this->phpredis);

        try {
            $spool->push(Signal::Traces, 'a');
            $this->fail('the error was taken');
        } catch (RuntimeException) {
            // The message is asserted in aClientsFailureBecomesThePackagesException().
        }

        $this->assertNull($this->phpredis->getLastError(), 'the site\'s next call does not find the spool\'s error');
    }

    /** Predis's connection to Relay hands a server's error back as a ServerException object (Symfony's test). */
    #[Test]
    public function anErrorReturnedAsAnExceptionObjectIsAFailure(): void
    {
        $spool = $this->spool('predis-quiet', [new ServerException('READONLY You can\'t write against a read only replica.')]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The spool\'s call to Redis failed: READONLY You can\'t write against a read only replica.');

        $spool->push(Signal::Traces, 'a');
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function pushReplies(): iterable
    {
        yield 'nothing' => [null, 'null.'];
        yield 'a status' => ['OK', 'string.'];
        yield 'an empty list' => [[], 'array.'];
        yield 'a map' => [['status' => 1], 'array.'];
        yield 'a status that is no integer' => [['1', self::FIRST], 'array.'];
        yield 'no id' => [[0], 'null at 1.'];
        yield 'an id that is no string' => [[0, 12], 'int at 1.'];
    }

    #[Test]
    #[DataProvider('pushReplies')]
    public function aReplyOfAnotherShapeIsThePackagesException(mixed $reply, string $end): void
    {
        foreach (self::clients() as [$client]) {
            if ($client === 'phpredis' && !\extension_loaded('redis')) {
                // Fails on CI, where the extension must be there; Predis's cases still run here.
                $this->assertSame('', (string) \getenv('CI'), 'The redis extension is not loaded.');
                continue;
            }
            $spool = $this->spool($client, [$reply]);
            try {
                $spool->push(Signal::Traces, 'a');
                $this->fail($client . ': the reply was taken');
            } catch (RuntimeException $exception) {
                $this->assertSame('The spool got a reply of an unexpected shape from Redis: ' . $end, $exception->getMessage(), $client);
            }
        }
    }

    #[Test]
    public function phpredisFalseWithoutAnErrorIsAReplyOfAnotherShape(): void
    {
        $spool = $this->spool('phpredis', [false]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The spool got a reply of an unexpected shape from Redis: bool.');

        $spool->push(Signal::Traces, 'a');
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function segmentsReplies(): iterable
    {
        yield 'a count that is no integer' => [[1, '0', []], 'string at 1.'];
        yield 'no list' => [[1, 0, 'traces'], 'string at 2.'];
        yield 'a map' => [[1, 0, ['a' => self::FIRST]], 'array at 2.'];
        yield 'an id that is no string' => [[1, 0, [7]], 'int in the list at 2.'];
    }

    #[Test]
    #[DataProvider('segmentsReplies')]
    public function aListOfSegmentsOfAnotherShapeIsThePackagesException(mixed $reply, string $end): void
    {
        $spool = $this->spool('predis', [$reply]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The spool got a reply of an unexpected shape from Redis: ' . $end);

        $spool->getSegments(Signal::Traces);
    }

    #[Test]
    public function theIdsAreReadBackIntoSegments(): void
    {
        $spool = $this->spool('predis', [[1, 0, ['traces-1800000060-1800000120', 'logs-1800000000-1800000060', 'traces-1800000060-1800000060', 'traces-18-19', self::FIRST . '.jsonl', self::FIRST]]]);

        $segments = $spool->getSegments(Signal::Traces);

        $this->assertSame([[self::START + 60, self::START + 120, 'traces-1800000060-1800000120'], [self::START, self::START + 60, self::FIRST]], \array_map(static fn (Segment $segment): array => [\intdiv($segment->startEpochNanos, self::NANOSECONDS), \intdiv($segment->epochNanos, self::NANOSECONDS), $segment->id], $segments), 'what is not one of this signal\'s windows is left out');
        $this->assertSame([[$this->script('SEGMENTS'), '1', 'p', '1800000000', '', '120000', 'traces']], $this->calls());
    }

    #[Test]
    public function theEntriesAreReadInBatchesFromTheStartAtEachIteration(): void
    {
        $first = \array_map(static fn (int $rank): string => 'e' . $rank, \range(0, 31));
        $spool = $this->spool('predis', [[1, 0, [self::FIRST]], [1, $first], [1, ['e32', 'e33']], [1, $first], [1, []]]);
        $segment = $spool->getSegments(Signal::Traces)[0];

        $this->assertSame([...$first, 'e32', 'e33'], \iterator_to_array($segment->entries, false));
        $this->assertSame($first, \iterator_to_array($segment->entries, false), 'a full batch, then an empty one');
        $reads = \array_map(static fn (array $call): array => \array_slice($call, 6), \array_slice($this->calls(), 1));
        $this->assertSame([[self::FIRST, '0', '31'], [self::FIRST, '32', '63'], [self::FIRST, '0', '31'], [self::FIRST, '32', '63']], $reads);
        $this->assertSame($this->script('READ'), $this->calls()[1][0]);
    }

    #[Test]
    public function entriesOfAnotherShapeAreThePackagesException(): void
    {
        $spool = $this->spool('predis', [[1, 0, [self::FIRST]], [1, 'e0']]);
        $segment = $spool->getSegments(Signal::Traces)[0];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The spool got a reply of an unexpected shape from Redis: string at 1.');

        \iterator_to_array($segment->entries);
    }

    #[Test]
    public function aPushThatOpensAWindowTellsWhatTheHousekeepingDid(): void
    {
        $logger = new TestLogger();
        $spool = $this->spool('predis', [[2, self::FIRST], [3, 4, 16], [2, self::FIRST], [0, 0, 15], [1, self::FIRST]], 100);
        $spool->setLogger($logger);

        $spool->push(Signal::Traces, 'a');
        $this->assertSame([
            ['error', '[wp-observability] The spool deleted 3 window(s) older than its age limit of 86400 seconds.', 3],
            ['error', '[wp-observability] The spool deleted its 4 oldest window(s) to stay under its limit of 100 bytes.', 4],
            ['warning', '[wp-observability] 16 window(s) of traces wait in the spool: is the drain running?', 16],
        ], $this->lines($logger));
        $this->assertSame([$this->script('PRUNE'), '1', 'p', '1800000000', '', '120000', 'traces', '86400', '100'], $this->calls()[1]);

        $logger->reset();
        $spool->push(Signal::Traces, 'b');
        $spool->push(Signal::Traces, 'c');
        $this->assertSame([], $logger->records, 'nothing deleted, fifteen waiting; no housekeeping for an append');
        $this->assertCount(5, $this->calls());
    }

    #[Test]
    public function aHousekeepingThatFailsIsToldAndTheEntryKept(): void
    {
        $logger = new TestLogger();
        $spool = $this->spool('predis', [[2, self::FIRST], new ClientException('Connection lost'), [2, self::FIRST], [1, 'x', 0]]);
        $spool->setLogger($logger);

        $spool->push(Signal::Traces, 'a');
        $spool->push(Signal::Traces, 'b');

        $this->assertSame([
            ['warning', '[wp-observability] The spool cannot stay under its limit: The spool\'s call to Redis failed: Connection lost', 0],
            ['warning', '[wp-observability] The spool cannot stay under its limit: The spool got a reply of an unexpected shape from Redis: string at 1.', 0],
        ], $this->lines($logger));
    }

    #[Test]
    public function anEntryThatWouldPassTheLimitIsRefused(): void
    {
        $spool = $this->spool('predis', [[0, self::FIRST]], 10);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The spool refused an entry of 3 bytes: traces-1800000000-1800000060 would pass the limit of 10 bytes.');

        $spool->push(Signal::Traces, 'abc');
    }

    #[Test]
    public function aWindowThatVanishedIsTold(): void
    {
        $logger = new TestLogger();
        $spool = $this->spool('predis', [[1, 2, []], [1, 0, []]]);
        $spool->setLogger($logger);

        $this->assertSame([], $spool->getSegments(Signal::Logs));
        $this->assertSame([], $spool->getSegments(Signal::Logs));

        $this->assertSame([['error', '[wp-observability] 2 window(s) of logs vanished from the spool before a drain took them: is its Redis deleting keys when it is full (maxmemory-policy)?', 2]], $this->lines($logger));
    }

    #[Test]
    #[DataProvider('clients')]
    public function theLockIsATokenSentWithEachCallOfItsHolder(string $client): void
    {
        $spool = $this->spool($client, [[1, 0, []], [1, 'noeviction'], [1, 0, []], [1], [1, 0, []]]);

        $spool->getSegments(Signal::Traces);
        $this->assertTrue($spool->acquire());
        $this->assertFalse($spool->acquire(), 'refused without a call');
        $spool->getSegments(Signal::Traces);
        $spool->release();
        $spool->release();
        $spool->getSegments(Signal::Traces);

        $calls = $this->calls();
        $this->assertCount(5, $calls);
        [, $acquire, $held, $release, $after] = $calls;
        $this->assertSame($this->script('ACQUIRE'), $acquire[0]);
        $token = $acquire[6];
        $this->assertSame(44, \strlen($token), 'Symfony Lock\'s token: 32 random bytes in base64');
        $this->assertSame(32, \strlen((string) \base64_decode($token, true)));
        $this->assertSame('', $calls[0][4], 'no token before acquire()');
        $this->assertSame('', $acquire[4]);
        $this->assertSame($token, $held[4]);
        $this->assertSame([$this->script('RELEASE'), '1', 'p', '1800000000', $token, '120000'], $release);
        $this->assertSame('', $after[4], 'no token after release()');
    }

    #[Test]
    public function aLockHeldElsewhereIsRefusedAndNothingIsHeld(): void
    {
        $spool = $this->spool('predis', [[0, ''], [1, 'allkeys-lru']]);

        $this->assertFalse($spool->acquire());
        $spool->release();
        $this->assertTrue($spool->acquire(), 'a refusal keeps no token');
        $this->assertCount(2, $this->calls());
    }

    /** @return iterable<string, array{string, bool}> */
    public static function policies(): iterable
    {
        yield 'a policy the script names' => ['allkeys-lru', true];
        yield 'none' => ['', false];
    }

    /** The script decides (allkeys-*, a memory limit, no warning within the hour) and names the policy only then. */
    #[Test]
    #[DataProvider('policies')]
    public function aPolicyTheScriptNamesIsTold(string $policy, bool $isWarned): void
    {
        $logger = new TestLogger();
        $spool = $this->spool('predis', [[1, $policy]]);
        $spool->setLogger($logger);

        $this->assertTrue($spool->acquire());

        $expected = $isWarned ? [['warning', \sprintf('[wp-observability] The spool\'s Redis deletes any key when it is full (maxmemory-policy %s), what waits in the spool included. Give it noeviction or a volatile-* policy.', $policy), 0]] : [];
        $this->assertSame($expected, $this->lines($logger));
        $this->assertSame([$this->script('ACQUIRE'), '1', 'p', '1800000000', '', '120000', $this->calls()[0][6], '3600'], $this->calls()[0], 'the token, then an hour between two warnings');
    }

    /** The lost-lock status of HOLD and the one evaluate() reads are one constant. */
    #[Test]
    public function theLostLockStatusIsTheOneTheScriptsAnswer(): void
    {
        $lost = (new \ReflectionClassConstant(RedisSpool::class, 'LOST'))->getValue();
        $this->assertIsInt($lost);
        $this->assertStringContainsString("return {" . $lost . "}\n", $this->script('HOLD'));
        foreach (['SEGMENTS', 'READ', 'DELETE', 'REQUEUE'] as $name) {
            $this->assertStringStartsWith($this->script('HOLD') . "\n", $this->script($name), $name);
        }
    }

    #[Test]
    public function anAcquireOfAnotherShapeIsThePackagesException(): void
    {
        $spool = $this->spool('predis', [[1, 0]]);

        try {
            $spool->acquire();
            $this->fail('the reply was taken');
        } catch (RuntimeException $exception) {
            $this->assertSame('The spool got a reply of an unexpected shape from Redis: int at 1.', $exception->getMessage());
        }
    }

    #[Test]
    #[DataProvider('clients')]
    public function releaseSaysNothingWhenRedisFails(string $client): void
    {
        $logger = new TestLogger();
        $spool = $this->spool($client, [[1, ''], $this->clientException($client, 'Connection lost'), [1, ''], ['OK'], [1, '']]);
        $spool->setLogger($logger);
        $this->assertTrue($spool->acquire());

        $spool->release();
        $this->assertSame([], $logger->records, 'not a line either: the lock ends by itself');
        $this->assertTrue($spool->acquire(), 'the token is gone all the same');
        $spool->release();
        $this->assertTrue($spool->acquire());
        $this->assertCount(5, $this->calls());
    }

    #[Test]
    public function aHolderThatLostTheLockStops(): void
    {
        $spool = $this->spool('predis', [[1, ''], [-1]]);
        $this->assertTrue($spool->acquire());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The spool lost its lock: it ended after 120 seconds without a call of this drain, Redis deleted it (a restart, or an eviction policy that takes keys with a lifetime), or another drain took it. This drain stops here, and the next run goes on.');

        $spool->delete(self::segment());
    }

    #[Test]
    public function deleteNamesTheSegmentAndItsSignal(): void
    {
        $spool = $this->spool('predis', [[1]]);

        $spool->delete(self::segment('logs-1800000000-1800000060', Signal::Logs));

        $this->assertSame([[$this->script('DELETE'), '1', 'p', '1800000000', '', '120000', 'logs', 'logs-1800000000-1800000060']], $this->calls());
    }

    #[Test]
    public function requeueWritesTheCopyInBatchesThenReplacesTheSegment(): void
    {
        $payloads = \array_map(static fn (int $rank): string => \str_repeat('x', $rank), \range(0, 64));
        $spool = $this->spool('predis', [[1], [1], [1], [1]]);

        $spool->requeue(self::segment(), (static fn (): \Generator => yield from $payloads)());

        $calls = $this->calls();
        $this->assertCount(4, $calls);
        $copy = $calls[0][6];
        $this->assertMatchesRegularExpression('/^' . self::FIRST . ':[0-9a-f]{16}\z/', $copy);
        foreach ([[0, 32], [32, 32], [64, 1]] as $batch => [$offset, $length]) {
            $this->assertSame([$this->script('APPEND'), '1', 'p', '1800000000', '', '120000', $copy, '300000', ...\array_slice($payloads, $offset, $length)], $calls[$batch]);
        }
        $this->assertSame([$this->script('REQUEUE'), '1', 'p', '1800000000', '', '120000', 'traces', self::FIRST, $copy, '65', (string) \array_sum(\range(0, 64))], $calls[3]);
    }

    #[Test]
    public function requeueOfOneBatchOrNoneWritesWhatItHas(): void
    {
        $spool = $this->spool('predis', [[1], [1], [1]]);

        $spool->requeue(self::segment(), \array_fill(0, 32, 'a'));
        $spool->requeue(self::segment(), []);

        $calls = $this->calls();
        $this->assertSame([$this->script('APPEND'), $this->script('REQUEUE'), $this->script('REQUEUE')], \array_column($calls, 0));
        $this->assertCount(40, $calls[0]);
        $this->assertSame(['traces', self::FIRST, '0', '0'], [$calls[2][6], $calls[2][7], $calls[2][9], $calls[2][10]]);
        $this->assertNotSame($calls[1][8], $calls[2][8], 'one copy per requeue()');
    }

    #[Test]
    public function aCopyThatVanishedFailsTheRequeue(): void
    {
        $spool = $this->spool('predis', [[1], [2]]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The spool\'s copy of traces-1800000000-1800000060 lost entries before it replaced the segment, which keeps all its entries: is its Redis deleting keys when it is full (maxmemory-policy)?');

        $spool->requeue(self::segment(), ['a']);
    }

    /** @return iterable<string, array{Segment}> */
    public static function foreignSegments(): iterable
    {
        yield 'a FileSpool name' => [self::segment(self::FIRST . '.jsonl')];
        yield 'another signal' => [self::segment('logs-1800000000-1800000060')];
        yield 'short times' => [self::segment('traces-18-19')];
        yield 'a key of the spool' => [self::segment('lock')];
        yield 'a line break after it' => [self::segment(self::FIRST . "\n")];
    }

    #[Test]
    #[DataProvider('foreignSegments')]
    public function aSegmentItDidNotHandOutIsRefused(Segment $segment): void
    {
        $spool = $this->spool('predis');
        foreach (['delete' => static fn () => $spool->delete($segment), 'requeue' => static fn () => $spool->requeue($segment, ['a'])] as $name => $call) {
            try {
                $call();
                $this->fail($name . ' took it');
            } catch (InvalidArgumentException $exception) {
                $this->assertSame(\sprintf('The segment "%s" is not one a RedisSpool hands out.', $segment->id), $exception->getMessage());
            }
        }
        $this->assertSame([], $this->calls());
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidDsns(): iterable
    {
        // symfony/cache would give a PDO DSN back as it is.
        yield 'a database\'s' => ['mysql://user:s3cret@db/wordpress', 'The spool cannot connect from this DSN: it does not start with "redis[s]:" nor "valkey[s]:".'];
        yield 'a cache\'s' => ['memcached://user:s3cret@localhost', 'The spool cannot connect from this DSN: it does not start with "redis[s]:" nor "valkey[s]:".'];
        yield 'a scheme in capitals' => ['REDIS://:s3cret@localhost', 'The spool cannot connect from this DSN: it does not start with "redis[s]:" nor "valkey[s]:".'];
        yield 'no host' => ['redis://:s3cret@', 'The spool cannot connect from this DSN: Invalid Redis DSN.'];
        yield 'a database that is no number' => ['redis://:s3cret@localhost/wordpress', 'The spool cannot connect from this DSN: Invalid Redis DSN: parameter "dbindex" must be a number.'];
        yield 'a class that is no client' => ['redis://:s3cret@localhost?class=ArrayObject', 'The spool cannot connect from this DSN: "ArrayObject" is not a subclass of'];
        yield 'a class that does not exist' => ['valkeys://:s3cret@localhost?class=Nowhere', 'The spool cannot connect from this DSN: Class "Nowhere" does not exist.'];
    }

    #[Test]
    #[DataProvider('invalidDsns')]
    public function anInvalidDsnIsRefusedWithoutItsPassword(string $dsn, string $message): void
    {
        try {
            RedisSpool::fromDsn($dsn, 'p');
            $this->fail('the DSN was taken');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringStartsWith($message, $exception->getMessage());
            $this->assertStringNotContainsString('s3cret', $exception->getMessage());
        }
    }

    /** symfony/cache builds a lazy client: nothing connects, whatever the DSN names. */
    #[Test]
    public function aDsnWithTlsAndAPasswordBuildsWithoutAServer(): void
    {
        $spool = RedisSpool::fromDsn('rediss://wpobs:s3cret@redis.invalid:6380/2?timeout=0.5&read_timeout=1', 'p', 10, 1, 1);

        $redis = (new \ReflectionProperty($spool, 'redis'))->getValue($spool);
        $this->assertInstanceOf(\extension_loaded('redis') ? \Redis::class : ClientInterface::class, $redis, 'ext-redis\'s client when it is loaded, Predis\'s otherwise');
    }

    #[Test]
    public function aDsnAlsoTakesTheConstructorsArguments(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The spool needs a prefix for its keys.');

        RedisSpool::fromDsn('redis://localhost', '');
    }

    /** @return iterable<string, array{string, string}> */
    public static function unsupportedDsns(): iterable
    {
        yield 'several hosts' => ['redis://127.0.0.1:1?host[127.0.0.1:2]', 'RedisArray'];
        yield 'a cluster' => ['redis://127.0.0.1:1?redis_cluster=1', 'RedisCluster'];
    }

    /** With ext-redis, symfony/cache builds a \RedisArray or a \RedisCluster for these, which the spool does not take. */
    #[Test]
    #[DataProvider('unsupportedDsns')]
    public function aDsnOfSeveralServersIsRefused(string $dsn, string $type): void
    {
        $this->client('phpredis');

        try {
            RedisSpool::fromDsn($dsn, 'p');
            $this->fail('the client was taken');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringStartsWith('The spool takes one Redis server, through ext-redis or Predis: the DSN gives a ', $exception->getMessage());
            $this->assertStringContainsString($type, $exception->getMessage());
            $this->assertStringEndsWith(' (a cluster, several hosts or Relay).', $exception->getMessage());
        }
    }

    /** @return iterable<string, array{string}> */
    public static function lazyDsns(): iterable
    {
        yield 'lazy=0' => ['redis://127.0.0.1:1?lazy=0'];
        yield 'lazy=false after another option' => ['redis://:s3cret@127.0.0.1:1?timeout=1&lazy=false'];
        yield 'lazy=1' => ['rediss://127.0.0.1:1/2?lazy=1'];
        yield 'an empty lazy' => ['redis://127.0.0.1:1?lazy'];
        yield 'no host' => ['redis:?host[127.0.0.1:1]&lazy=0'];
    }

    /** symfony/cache's "lazy" in the DSN wins over the one fromDsn() passes: lazy=0 would connect in wp-config.php. */
    #[Test]
    #[DataProvider('lazyDsns')]
    public function aDsnThatSetsLazyIsRefused(string $dsn): void
    {
        try {
            RedisSpool::fromDsn($dsn, 'p');
            $this->fail('the DSN was taken');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('The spool cannot connect from this DSN: it sets "lazy", which the spool sets itself. Remove it: the client must connect at its first call, or a Redis that is down takes the site down from wp-config.php.', $exception->getMessage());
        }
    }

    /** A password holding what looks like the parameter is not the query string. */
    #[Test]
    public function aPasswordThatLooksLikeLazyIsNotTheParameter(): void
    {
        $spool = RedisSpool::fromDsn('redis://:%3Flazy%3D0@127.0.0.1:1?timeout=1&class=' . \rawurlencode(Client::class), 'p');

        $this->assertInstanceOf(ClientInterface::class, (new \ReflectionProperty($spool, 'redis'))->getValue($spool));
    }

    /** @return iterable<string, array{array<mixed>, array<string, mixed>, string}> */
    public static function predisClusters(): iterable
    {
        yield 'Redis Cluster' => [['tcp://127.0.0.1:1', 'tcp://127.0.0.1:2'], ['cluster' => 'redis'], RedisCluster::class];
        yield 'Predis\'s sharding over several hosts' => [['tcp://127.0.0.1:1', 'tcp://127.0.0.1:2'], ['cluster' => 'predis'], PredisCluster::class];
    }

    /** As Symfony's RedisTagAwareAdapter: the connection's type, read without connecting (nothing listens there). */
    #[Test]
    #[DataProvider('predisClusters')]
    public function aPredisClientOfSeveralServersIsRefused(array $parameters, array $options, string $connection): void
    {
        try {
            new RedisSpool(new Client($parameters, $options), 'p');
            $this->fail('the client was taken');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame(\sprintf('The spool takes one Redis server: the Predis client given spreads its keys over several (%s). Give it a client of one server, or of the primary of a replicated one.', $connection), $exception->getMessage());
        }
    }

    /** Through a DSN too, with Predis: several hosts and redis_cluster. */
    #[Test]
    public function aDsnOfAPredisClusterIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The spool takes one Redis server: the Predis client given spreads its keys over several (Predis\Connection\Cluster\RedisCluster).');

        RedisSpool::fromDsn('redis:?host[127.0.0.1:1]&host[127.0.0.1:2]&redis_cluster=1&class=' . \rawurlencode(Client::class), 'p');
    }

    /** A replication, Sentinel's included, is taken: one primary takes the writes. Not tested against a real one. */
    #[Test]
    public function aPredisClientOfAReplicationIsTaken(): void
    {
        $replication = new Client(['tcp://127.0.0.1:1?role=master', 'tcp://127.0.0.1:2'], ['replication' => 'predis']);
        $sentinel = new Client(['tcp://127.0.0.1:1'], ['replication' => 'sentinel', 'service' => 'mymaster']);

        $this->assertInstanceOf(RedisSpool::class, new RedisSpool($replication, 'p'));
        $this->assertInstanceOf(RedisSpool::class, new RedisSpool($sentinel, 'p'));
    }

    /**
     * In a PHP without ext-redis and without symfony/cache (php -n, and an autoloader serving the package, psr/log and
     * Predis only): the class loads and constructs, and fromDsn() says what to install. Under E_ALL, errors on stderr:
     * Predis 2.0 raises deprecations of its own on PHP 8.2 and later, so only a line naming the package's src/ fails.
     */
    #[Test]
    public function theClassNeedsNeitherTheExtensionNorSymfonyCache(): void
    {
        $root = \dirname(__DIR__, 3);
        [$exitCode, $output, $errors] = Process::run([\PHP_BINARY, '-n', '-d', 'error_reporting=' . \E_ALL, '-d', 'display_errors=stderr', $root . '/tests/fixtures/spool/redis-load.php', $root]);

        $this->assertSame(0, $exitCode, $output . $errors);
        $this->assertStringNotContainsString($root . '/src/', $errors);
        $this->assertSame([
            'redis' => false,
            'constructed' => true,
            'dsn' => [InvalidArgumentException::class, 'The spool needs symfony/cache to connect from a DSN. Try running "composer require symfony/cache", or give RedisSpool a client.'],
            'symfony' => [],
        ], \json_decode($output, true, flags: \JSON_THROW_ON_ERROR));
    }
}
