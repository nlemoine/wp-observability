<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Support;

use ColinODell\PsrTestLogger\TestLogger;
use n5s\WpObservability\Exception\RuntimeException;
use n5s\WpObservability\Export\Otlp\Signal;
use n5s\WpObservability\Spool\RedisSpool;
use n5s\WpObservability\Spool\Segment;
use n5s\WpObservability\Spool\SpoolInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Predis\ClientInterface;
use Psr\Log\AbstractLogger;

/**
 * RedisSpool on a real server, run once per client (as Symfony Lock's AbstractRedisStoreTestCase runs once per client):
 * the contract, then what only Redis has (prefixes, the server's clock, the lock's lifetime, eviction, a full server).
 * The server is REDIS_HOST, `host:port` (the HTTP suite's `redis` service publishes one); a test skips without it, and
 * fails instead when CI is set. Each test works under a prefix of its own and deletes its keys.
 *
 * The tests that change a setting of the whole server (configSet(), after PHPUnit's iniSet(): maxmemory, the eviction
 * policy, a password) are in the group "redis-config". Infection, which runs tests in parallel processes on one Redis,
 * excludes that group, so no process sees another's setting. The settings go back to fixed values, the server's
 * defaults, after each such test, and at the first test of every process too, so a run killed inside one leaves nothing
 * set for the next.
 */
abstract class RedisSpoolTestCase extends SpoolTestCase
{
    protected const string LOST_LOCK = 'The spool lost its lock: it ended after 120 seconds without a call of this drain, Redis deleted it (a restart, or an eviction policy that takes keys with a lifetime), or another drain took it. This drain stops here, and the next run goes on.';

    /** A port nothing listens on. */
    protected const string CLOSED = '127.0.0.1:1';

    private const string FIRST = 'traces-1800000000-1800000060';

    /** The values configSet() puts back: a plain redis-server's. */
    private const array DEFAULT_SETTINGS = ['maxmemory' => '0', 'maxmemory-policy' => 'noeviction', 'requirepass' => ''];

    /** The password the tests set on the server, known to whatever puts the settings back. */
    private const string PASSWORD = 'wpobs-test-0ne';

    /** Whether this process put the server's settings back already. */
    private static bool $isReset = false;

    /** @var list<string> the settings this test changed */
    private array $settings = [];

    protected string $prefix;

    private \Redis|ClientInterface $redis;

    /** A client without options, for the test's own reads and writes. */
    private \Redis|ClientInterface $plain;

    /**
     * A client of REDIS_HOST, or of $host, connecting at its first command.
     *
     * @param string $prefix the client's own key prefix
     */
    abstract protected function createRedis(string $prefix = '', ?string $host = null): \Redis|ClientInterface;

    /** A client of REDIS_HOST that authenticates with this password, connecting at its first command. */
    abstract protected function createAuthenticatedRedis(string $password): \Redis|ClientInterface;

    /** The client a DSN gives this test's client class, or an exception when it gives another. */
    abstract protected static function assertClient(object $redis): void;

    /** The query string that makes symfony/cache build this test's client class. */
    abstract protected static function getDsnQuery(): string;

    /** The client's name for the fixtures: phpredis or predis. */
    abstract protected static function getClientName(): string;

    /** Whether the client can run here; the reason when it cannot. */
    abstract protected static function getMissingReason(): ?string;

    /** @param string ...$arguments a command and its arguments, sent as they are */
    abstract protected static function command(\Redis|ClientInterface $redis, string ...$arguments): mixed;

    /** @return array{string, int} */
    protected static function getHost(?string $host = null): array
    {
        $host ??= (string) \getenv('REDIS_HOST');
        $parts = \explode(':', $host, 2);

        return [$parts[0], (int) ($parts[1] ?? 6379)];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireRedis();
        if (!self::$isReset) {
            $this->resetSettings(\array_keys(self::DEFAULT_SETTINGS));
            self::$isReset = true;
        }
        $this->redis = $this->createRedis();
        $this->prefix = 'wpobs-test:' . \bin2hex(\random_bytes(6));
    }

    protected function tearDown(): void
    {
        if (isset($this->plain, $this->prefix)) {
            $this->resetSettings($this->settings);
            foreach (['', 'site:'] as $clientPrefix) {
                $keys = $this->keys($clientPrefix . $this->prefix);
                if ($keys !== []) {
                    static::command($this->plain, 'DEL', ...$keys);
                }
            }
        }
    }

    /**
     * Skips unless the client can run and REDIS_HOST answers, and fails instead when CI is set, as RedisSpoolTest's
     * requireExtension(). A server left with the tests' password by a killed run answers once authenticated.
     */
    private function requireRedis(): void
    {
        $reason = static::getMissingReason();
        if ($reason === null && (string) \getenv('REDIS_HOST') === '') {
            $reason = 'REDIS_HOST is not set: RedisSpool\'s tests need a Redis server (composer test:http starts one).';
        }
        if ($reason === null) {
            try {
                $this->plain = $this->createRedis();
                if (!$this->ping()) {
                    static::command($this->plain, 'AUTH', self::PASSWORD);
                }
                if (!$this->ping()) {
                    $reason = \sprintf('Redis does not answer PING at %s.', (string) \getenv('REDIS_HOST'));
                }
            } catch (\Throwable $exception) {
                $reason = \sprintf('Redis does not answer at %s: %s', (string) \getenv('REDIS_HOST'), $exception->getMessage());
            }
        }
        if ($reason === null) {
            return;
        }
        if ((string) \getenv('CI') !== '') {
            self::fail($reason);
        }
        self::markTestSkipped($reason);
    }

    /** Whether the server answers PING: phpredis throws NOAUTH where Predis returns it. */
    private function ping(): bool
    {
        try {
            return \in_array(static::command($this->plain, 'PING'), ['PONG', true], true);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Changes a setting of the whole server for this test, as PHPUnit's iniSet() does for PHP's: put back to its default
     * in tearDown(). Only in the group "redis-config". A password is always the tests' own.
     */
    protected function configSet(string $name, string $value): void
    {
        $this->assertArrayHasKey($name, self::DEFAULT_SETTINGS);
        $this->assertTrue($name !== 'requirepass' || $value === self::PASSWORD, 'the tests\' password, which resetSettings() knows');
        $this->settings[] = $name;
        // Predis answers a status with its text, phpredis with true.
        $this->assertContains(static::command($this->plain, 'CONFIG', 'SET', $name, $value), ['OK', true]);
    }

    /**
     * Puts settings back to their defaults. Before Redis 6 a password locks the connection that set it as well: this
     * one authenticates first, and a refused AUTH (no password set) changes nothing.
     *
     * @param list<string> $names
     */
    private function resetSettings(array $names): void
    {
        if ($names === []) {
            return;
        }
        if (\in_array('requirepass', $names, true)) {
            try {
                static::command($this->plain, 'AUTH', self::PASSWORD);
            } catch (\Throwable) {
                // No password set: nothing to put back for it.
            }
        }
        foreach (\array_unique($names) as $name) {
            $this->assertContains(static::command($this->plain, 'CONFIG', 'SET', $name, self::DEFAULT_SETTINGS[$name]), ['OK', true], 'the server\'s ' . $name . ' is set back');
        }
    }

    protected function createSpool(): SpoolInterface
    {
        return $this->spool();
    }

    private function spool(int $maxSize = RedisSpool::DEFAULT_MAX_SIZE, int $maxAge = RedisSpool::DEFAULT_MAX_AGE, ?\Redis $redis = null, ?ClientInterface $predis = null): RedisSpool
    {
        return new RedisSpool($redis ?? $predis ?? $this->redis, $this->prefix, $maxSize, RedisSpool::DEFAULT_INTERVAL, $maxAge, $this->clock);
    }

    /** @return list<string> the keys under a prefix, sorted */
    private function keys(string $prefix): array
    {
        $keys = static::command($this->plain, 'KEYS', $prefix . '*');
        $this->assertIsArray($keys);
        $keys = \array_map(\strval(...), $keys);
        \sort($keys);

        return $keys;
    }

    private function key(string $name): string
    {
        return $this->prefix . ':' . $name;
    }

    private function id(string $signal, int $minute): string
    {
        return \sprintf('%s-%d-%d', $signal, self::START + $minute * 60, self::START + $minute * 60 + 60);
    }

    /** @return list<array{string, string, int}> each line: level, message, count */
    private function lines(TestLogger $logger): array
    {
        return \array_map(static fn (array $record): array => [(string) $record['level'], (string) $record['message'], $record['context']['count'] ?? null], $logger->records);
    }

    /** @return list<string> the windows the index names, oldest first, every signal */
    private function windows(): array
    {
        $windows = [];
        foreach (Signal::cases() as $signal) {
            $ids = static::command($this->plain, 'ZRANGE', $this->key($signal->value), '0', '-1');
            $this->assertIsArray($ids);
            foreach ($ids as $id) {
                $windows[] = (string) $id;
            }
        }
        \sort($windows);

        return $windows;
    }

    private function getSize(string $id): mixed
    {
        return static::command($this->plain, 'HGET', $this->key('sizes'), $id);
    }

    private function ttl(string $key): int
    {
        $ttl = static::command($this->plain, 'PTTL', $key);
        $this->assertIsInt($ttl);

        return $ttl;
    }

    #[Test]
    public function everyKeyIsUnderThePrefixAndNoneIsLeftOnceTheSegmentsAreDeleted(): void
    {
        $spool = $this->spool();
        $spool->push(Signal::Traces, 't');
        $spool->push(Signal::Logs, 'l');
        $spool->push(Signal::Metrics, 'm');
        $this->advance(60);
        $this->assertTrue($spool->acquire());

        $this->assertSame([
            $this->key('lock'),
            $this->key('logs'),
            $this->key('logs-1800000000-1800000060'),
            $this->key('metrics'),
            $this->key('metrics-1800000000-1800000060'),
            $this->key('sizes'),
            $this->key('traces'),
            $this->key(self::FIRST),
        ], $this->keys($this->prefix));
        foreach (Signal::cases() as $signal) {
            foreach ($spool->getSegments($signal) as $segment) {
                $spool->delete($segment);
            }
        }
        $spool->release();
        $this->assertSame([], $this->keys($this->prefix));
    }

    #[Test]
    public function theClientsOwnPrefixComesBeforeEveryKey(): void
    {
        $spool = new RedisSpool($this->createRedis('site:'), $this->prefix, clock: $this->clock);
        $spool->push(Signal::Traces, 'a');
        $this->advance(60);

        $this->assertSame([], $this->keys($this->prefix));
        $this->assertSame(['site:' . $this->key('sizes'), 'site:' . $this->key('traces'), 'site:' . $this->key(self::FIRST)], $this->keys('site:' . $this->prefix));
        $this->assertSame([[self::START, self::START + 60, ['a']]], self::describe($spool, Signal::Traces));
    }

    #[Test]
    public function twoPrefixesAreBlindToEachOther(): void
    {
        $spool = $this->spool();
        $other = new RedisSpool($this->redis, $this->prefix . ':other', clock: $this->clock);
        $spool->push(Signal::Traces, 'a');
        $other->push(Signal::Traces, 'b');
        $this->advance(60);

        $this->assertTrue($spool->acquire());
        $this->assertTrue($other->acquire(), 'each prefix has its own lock');
        $this->assertSame([[self::START, self::START + 60, ['a']]], self::describe($spool, Signal::Traces));
        $this->assertSame([[self::START, self::START + 60, ['b']]], self::describe($other, Signal::Traces));
        $spool->release();
        $other->release();
    }

    #[Test]
    public function aPayloadHoldingLineBreaksIsKeptWhole(): void
    {
        $spool = $this->spool();
        $spool->push(Signal::Logs, "a\nb\r\n");
        $spool->push(Signal::Logs, "\n");
        $this->advance(60);

        $this->assertSame(["a\nb\r\n", "\n"], self::entries(self::first($spool, Signal::Logs)));
    }

    #[Test]
    public function thePayloadsAreStoredAsTheyAre(): void
    {
        $spool = new RedisSpool($this->createRedis('site:'), $this->prefix, clock: $this->clock);
        $spool->push(Signal::Metrics, "\0\x01\xff");

        $this->assertSame(["\0\x01\xff"], static::command($this->plain, 'LRANGE', 'site:' . $this->key('metrics-1800000000-1800000060'), '0', '-1'));
        $this->assertSame('3', (string) static::command($this->plain, 'HGET', 'site:' . $this->key('sizes'), 'metrics-1800000000-1800000060'));
    }

    /**
     * Without a clock, the Redis server's names the window: the entry is withheld while the server's second lasts, and
     * comes out once it is over. The first part needs a push and a getSegments() inside one second of the server's,
     * which a few attempts give.
     */
    #[Test]
    public function theServersClockNamesTheWindows(): void
    {
        for ($attempt = 0; $attempt < 10; ++$attempt) {
            $spool = new RedisSpool($this->redis, $this->prefix . ':' . $attempt, interval: 1);
            $before = $this->getServerTime();
            $spool->push(Signal::Traces, 'a');
            $segments = $spool->getSegments(Signal::Traces);
            if ($this->getServerTime() === $before) {
                break;
            }
        }
        $this->assertLessThan(10, $attempt, 'ten attempts, none inside one second');
        $this->assertSame([], $segments, 'withheld while its window lasts');

        $deadline = \microtime(true) + 5;
        do {
            $segments = $spool->getSegments(Signal::Traces);
        } while ($segments === [] && \microtime(true) < $deadline && \usleep(20_000) === null);
        $now = $this->getServerTime();

        $this->assertCount(1, $segments);
        $this->assertSame(['a'], self::entries($segments[0]));
        $this->assertSame(self::NANOSECONDS, $segments[0]->epochNanos - $segments[0]->startEpochNanos);
        $this->assertSame($before, \intdiv($segments[0]->startEpochNanos, self::NANOSECONDS), 'the window of the push, by the server\'s clock');
        $this->assertLessThanOrEqual($now, \intdiv($segments[0]->epochNanos, self::NANOSECONDS), 'handed out once over');
    }

    /** The Redis server's time, in whole seconds. */
    private function getServerTime(): int
    {
        $time = static::command($this->plain, 'TIME');
        $this->assertIsArray($time);

        return (int) $time[0];
    }

    #[Test]
    public function theOldestClosedWindowsAreDeletedToStayUnderTheLimit(): void
    {
        $logger = new TestLogger();
        $spool = $this->spool(27);
        $spool->setLogger($logger);
        $spool->push(Signal::Traces, \str_repeat('a', 9));
        $this->advance(60);
        $spool->push(Signal::Logs, \str_repeat('b', 9));
        $this->advance(60);
        $spool->push(Signal::Metrics, \str_repeat('c', 9));
        $this->assertSame([], $logger->records, 'twenty-seven bytes fit the limit');

        $this->advance(60);
        $spool->push(Signal::Traces, 'd');

        $this->assertSame([$this->id('logs', 1), $this->id('metrics', 2), $this->id('traces', 3)], $this->windows());
        $this->assertNull($this->getSize($this->id('traces', 0)));
        $this->assertSame([['error', '[wp-observability] The spool deleted its 1 oldest window(s) to stay under its limit of 27 bytes.', 1]], $this->lines($logger));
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

        // The housekeeping runs once the opening entry is in: twenty bytes, then eleven, then ten. Logs, then metrics,
        // at one end in the order of their names.
        $this->assertSame([$this->id('metrics', 1), $this->id('traces', 0)], $this->windows());
        $this->assertSame([$this->key('metrics'), $this->key($this->id('metrics', 1)), $this->key('sizes'), $this->key('traces'), $this->key(self::FIRST)], $this->keys($this->prefix));
        $this->assertSame([['error', '[wp-observability] The spool deleted its 2 oldest window(s) to stay under its limit of 10 bytes.', 2]], $this->lines($logger));
    }

    /** The push that opens a window does the housekeeping; a push into a window that exists leaves the others alone. */
    #[Test]
    public function theHousekeepingRunsOncePerWindow(): void
    {
        $logger = new TestLogger();
        $spool = $this->spool(20);
        $spool->setLogger($logger);
        $spool->push(Signal::Traces, 'a');
        $this->advance(60);
        $spool->push(Signal::Logs, 'b');
        // Past the limit, in the closed window, behind the housekeeping's back.
        static::command($this->plain, 'HINCRBY', $this->key('sizes'), self::FIRST, '30');

        $spool->push(Signal::Logs, 'c');
        $this->assertSame([], $logger->records, 'a push into a window that exists does no housekeeping');
        $this->assertContains(self::FIRST, $this->windows());

        $spool->push(Signal::Traces, 'd');
        $this->assertNotContains(self::FIRST, $this->windows(), 'the push that opened the traces\' window did');
        $this->assertSame([['error', '[wp-observability] The spool deleted its 1 oldest window(s) to stay under its limit of 20 bytes.', 1]], $this->lines($logger));
    }

    #[Test]
    public function anEntryThatWouldPassTheLimitIsRefusedAndTheSizeKept(): void
    {
        $spool = $this->spool(10);
        $spool->push(Signal::Traces, \str_repeat('a', 6));

        try {
            $spool->push(Signal::Traces, \str_repeat('b', 5));
            $this->fail('the entry passes the limit');
        } catch (RuntimeException $exception) {
            $this->assertSame('The spool refused an entry of 5 bytes: ' . self::FIRST . ' would pass the limit of 10 bytes.', $exception->getMessage());
        }
        $this->assertSame('6', (string) $this->getSize(self::FIRST));

        try {
            $spool->push(Signal::Logs, \str_repeat('c', 11));
            $this->fail('the entry passes the limit alone');
        } catch (RuntimeException) {
            // Asserted below.
        }
        $this->assertNull($this->getSize('logs-1800000000-1800000060'), 'a refused first entry leaves no size behind');
        $this->assertSame([self::FIRST], $this->windows());
        $spool->push(Signal::Traces, \str_repeat('d', 4));
        $this->advance(60);
        $this->assertSame([\str_repeat('a', 6), \str_repeat('d', 4)], self::entries(self::first($spool, Signal::Traces)));
    }

    /** A window goes once it ended the age limit ago, not a second before, whatever its signal and the size. */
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
        $this->assertSame([$this->id('logs', 1), $this->id('metrics', 2), $this->id('traces', 0)], $this->windows());

        $this->clock->advance(1);
        $spool->push(Signal::Logs, 'd');

        $this->assertSame([$this->id('logs', 1), $this->id('logs', 3), $this->id('metrics', 2)], $this->windows());
        $this->assertNull($this->getSize(self::FIRST));
        $this->assertSame([['error', '[wp-observability] The spool deleted 1 window(s) older than its age limit of 120 seconds.', 1]], $this->lines($logger));
    }

    /** A window whose list an eviction took is forgotten by the housekeeping, not counted as one it deleted. */
    #[Test]
    public function aWindowWhoseListWasEvictedIsNotCountedAsDeleted(): void
    {
        $logger = new TestLogger();
        $spool = $this->spool(10, maxAge: 120);
        $spool->setLogger($logger);
        $spool->push(Signal::Traces, 'a');
        $this->advance(60);
        $spool->push(Signal::Logs, \str_repeat('b', 8));
        static::command($this->plain, 'DEL', $this->key(self::FIRST), $this->key($this->id('logs', 1)));
        $this->advance(120);

        $spool->push(Signal::Metrics, 'ccc');

        $this->assertSame([], $this->lines($logger), 'the traces\' window past the age, the logs\' past the size: neither was there');
        $this->assertSame([$this->id('metrics', 3)], $this->windows());
        $this->assertNull($this->getSize(self::FIRST));
        $this->assertNull($this->getSize($this->id('logs', 1)));
    }

    /** The age goes first: what it deleted no longer counts toward the size, each said in its own line. */
    #[Test]
    public function theAgeLimitGoesBeforeTheSizeLimit(): void
    {
        $logger = new TestLogger();
        $spool = $this->spool(11, maxAge: 120);
        $spool->setLogger($logger);
        $spool->push(Signal::Traces, \str_repeat('a', 4));
        $this->advance(60);
        $spool->push(Signal::Logs, \str_repeat('b', 4));
        $this->advance(60);
        $spool->push(Signal::Metrics, 'c');
        $spool->push(Signal::Metrics, \str_repeat('c', 6));
        $this->assertSame([], $logger->records);
        $this->advance(60);

        // Sixteen bytes: the traces' four go for their age, then the logs' four for the size.
        $spool->push(Signal::Metrics, 'd');

        $this->assertSame([$this->id('metrics', 2), $this->id('metrics', 3)], $this->windows());
        $this->assertSame([
            ['error', '[wp-observability] The spool deleted 1 window(s) older than its age limit of 120 seconds.', 1],
            ['error', '[wp-observability] The spool deleted its 1 oldest window(s) to stay under its limit of 11 bytes.', 1],
        ], $this->lines($logger));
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
        $spool = $this->spool(6);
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

        $this->assertSame([$this->id('traces', 0), $this->id('traces', 1)], $this->windows(), 'the logs went to make room');
    }

    #[Test]
    public function acquireIsRefusedToAnotherStoreUntilReleasedOrEnded(): void
    {
        $spool = $this->spool();
        $other = $this->spool();
        $this->assertTrue($spool->acquire());
        $ttl = $this->ttl($this->key('lock'));
        $this->assertGreaterThan(110_000, $ttl);
        $this->assertLessThanOrEqual(120_000, $ttl);
        $this->assertFalse($other->acquire());

        $spool->release();
        $this->assertTrue($other->acquire());
        $this->assertFalse($spool->acquire());

        // The holder vanished: the lock ends with its lifetime, shortened here.
        static::command($this->plain, 'PEXPIRE', $this->key('lock'), '1');
        $deadline = \microtime(true) + 5;
        while (static::command($this->plain, 'EXISTS', $this->key('lock')) === 1 && \microtime(true) < $deadline) {
            \usleep(1000);
        }
        $this->assertTrue($spool->acquire());
        $spool->release();
    }

    #[Test]
    public function eachCallOfTheHolderRenewsTheLock(): void
    {
        $spool = $this->spool();
        $spool->push(Signal::Logs, 'a');
        $spool->push(Signal::Traces, 'b');
        $this->advance(60);
        $this->assertTrue($spool->acquire());
        // Taken before: getSegments() renews the lock itself, which would hide the other calls'.
        $logs = self::first($spool, Signal::Logs);
        $traces = self::first($spool, Signal::Traces);
        $calls = [
            'getSegments' => static fn (): array => $spool->getSegments(Signal::Logs),
            'a read of entries' => static fn (): array => self::entries($logs),
            'requeue' => static fn () => $spool->requeue($logs, ['c']),
            'delete' => static fn () => $spool->delete($traces),
        ];
        foreach ($calls as $name => $call) {
            static::command($this->plain, 'PEXPIRE', $this->key('lock'), '5000');
            $call();
            $this->assertGreaterThan(110_000, $this->ttl($this->key('lock')), $name);
        }
        $spool->release();
    }

    #[Test]
    public function aHolderWhoseLockWasTakenStopsAtItsNextCall(): void
    {
        $spool = $this->spool();
        $spool->push(Signal::Logs, 'a');
        $this->advance(60);
        $this->assertTrue($spool->acquire());
        $segment = self::first($spool, Signal::Logs);
        // The lock ended while the holder waited, and another drain took it.
        static::command($this->plain, 'DEL', $this->key('lock'));
        $other = $this->spool();
        $this->assertTrue($other->acquire());

        $calls = [
            'getSegments' => static fn (): array => $spool->getSegments(Signal::Logs),
            'a read of entries' => static fn (): array => self::entries($segment),
            'delete' => static fn () => $spool->delete($segment),
            'requeue' => static fn () => $spool->requeue($segment, ['b']),
        ];
        foreach ($calls as $name => $call) {
            try {
                $call();
                $this->fail($name . ' went on without the lock');
            } catch (RuntimeException $exception) {
                $this->assertSame(self::LOST_LOCK, $exception->getMessage(), $name);
            }
        }
        $this->assertSame(['a'], self::entries(self::first($other, Signal::Logs)), 'the segment as it was');

        $spool->release();
        $this->assertSame(1, static::command($this->plain, 'EXISTS', $this->key('lock')), 'the other drain\'s lock stays');
        $this->assertFalse($this->spool()->acquire());
        $other->release();
    }

    #[Test]
    public function callsWithoutTheLockCheckNothing(): void
    {
        $spool = $this->spool();
        $spool->push(Signal::Logs, 'a');
        $this->advance(60);
        $other = $this->spool();
        $this->assertTrue($other->acquire());

        $this->assertSame(['a'], self::entries(self::first($spool, Signal::Logs)));
        $spool->delete(self::first($spool, Signal::Logs));
        $this->assertSame([], $spool->getSegments(Signal::Logs));
        $other->release();
    }

    #[Test]
    public function requeueWritesACopyInBatchesAndReplacesTheSegmentWithIt(): void
    {
        $spool = $this->spool();
        $payloads = [];
        for ($rank = 0; $rank < 70; ++$rank) {
            $payloads[] = \sprintf('{"rank":%d}', $rank);
            $spool->push(Signal::Logs, $payloads[$rank]);
        }
        $this->advance(60);
        $segment = self::first($spool, Signal::Logs);

        $spool->requeue($segment, $segment->entries);
        $this->assertSame($payloads, self::entries(self::first($spool, Signal::Logs)), 'its own entries, read while the copy is written');

        $kept = \array_slice($payloads, 5, 40);
        $spool->requeue($segment, $kept);
        $this->assertSame($kept, self::entries(self::first($spool, Signal::Logs)));
        $id = 'logs-1800000000-1800000060';
        $this->assertSame(-1, $this->ttl($this->key($id)), 'the segment carries no lifetime');
        $this->assertSame((string) \array_sum(\array_map(\strlen(...), $kept)), (string) $this->getSize($id));
        $this->assertSame([$this->key('logs'), $this->key($id), $this->key('sizes')], $this->keys($this->prefix), 'no copy left');
    }

    #[Test]
    public function aRequeueThatFailsLeavesTheSegmentWholeAndItsCopyEnding(): void
    {
        $spool = $this->spool();
        $spool->push(Signal::Logs, 'a');
        $spool->push(Signal::Logs, 'b');
        $this->advance(60);
        $segment = self::first($spool, Signal::Logs);

        try {
            $spool->requeue($segment, (static function (): \Generator {
                for ($rank = 0; $rank < 40; ++$rank) {
                    yield 'x' . $rank;
                }
                throw new \LogicException('the caller failed');
            })());
            $this->fail('the caller\'s failure goes through');
        } catch (\LogicException $exception) {
            $this->assertSame('the caller failed', $exception->getMessage());
        }

        $this->assertSame(['a', 'b'], self::entries(self::first($spool, Signal::Logs)));
        $copies = \array_values(\array_filter($this->keys($this->prefix), fn (string $key): bool => \str_starts_with($key, $this->key('logs-1800000000-1800000060:'))));
        $this->assertCount(1, $copies);
        $ttl = $this->ttl($copies[0]);
        $this->assertGreaterThan(290_000, $ttl);
        $this->assertLessThanOrEqual(300_000, $ttl);
    }

    /**
     * A copy that an eviction takes between two appends: the next append makes it again with the later entries only. The
     * swap sees fewer entries than requeue() wrote, keeps the segment whole and drops the copy.
     */
    #[Test]
    public function aCopyThatLostItsFirstBatchesLeavesTheSegmentWhole(): void
    {
        $spool = $this->spool();
        $payloads = [];
        for ($rank = 0; $rank < 70; ++$rank) {
            $payloads[] = 'entry-' . $rank;
            $spool->push(Signal::Logs, $payloads[$rank]);
        }
        $this->advance(60);
        $segment = self::first($spool, Signal::Logs);
        $copies = fn (): array => \array_values(\array_filter($this->keys($this->prefix), fn (string $key): bool => \str_starts_with($key, $this->key('logs-1800000000-1800000060:'))));

        try {
            $spool->requeue($segment, (function () use ($payloads, $copies): \Generator {
                foreach ($payloads as $rank => $payload) {
                    if ($rank === 32) {
                        // The first batch is in the copy: deleted, as an eviction does.
                        $this->assertCount(1, $copies());
                        static::command($this->plain, 'DEL', ...$copies());
                    }
                    yield $payload;
                }
            })());
            $this->fail('the partial copy replaced the segment');
        } catch (RuntimeException $exception) {
            $this->assertSame('The spool\'s copy of logs-1800000000-1800000060 lost entries before it replaced the segment, which keeps all its entries: is its Redis deleting keys when it is full (maxmemory-policy)?', $exception->getMessage());
        }

        $this->assertSame($payloads, self::entries(self::first($spool, Signal::Logs)));
        $this->assertSame((string) \array_sum(\array_map(\strlen(...), $payloads)), (string) $this->getSize('logs-1800000000-1800000060'));
        $this->assertSame([], $copies(), 'the copy dropped');
    }

    /** The copy gone whole between its last append and the swap: one full batch, deleted once the iterator ends. */
    #[Test]
    public function aCopyThatVanishedLeavesTheSegmentWhole(): void
    {
        $spool = $this->spool();
        $spool->push(Signal::Logs, 'a');
        $this->advance(60);
        $segment = self::first($spool, Signal::Logs);

        try {
            $spool->requeue($segment, (function (): \Generator {
                for ($rank = 0; $rank < 32; ++$rank) {
                    yield 'b' . $rank;
                }
                $copies = \array_values(\array_filter($this->keys($this->prefix), fn (string $key): bool => \str_starts_with($key, $this->key('logs-1800000000-1800000060:'))));
                $this->assertCount(1, $copies, 'the batch is written');
                static::command($this->plain, 'DEL', ...$copies);
            })());
            $this->fail('the segment was replaced by nothing');
        } catch (RuntimeException $exception) {
            $this->assertStringStartsWith('The spool\'s copy of logs-1800000000-1800000060 lost entries', $exception->getMessage());
        }
        $this->assertSame(['a'], self::entries(self::first($spool, Signal::Logs)));
    }

    #[Test]
    public function aWindowWhoseListVanishedIsToldOnceAndForgotten(): void
    {
        $logger = new TestLogger();
        $spool = $this->spool();
        $spool->setLogger($logger);
        $spool->push(Signal::Traces, 'a');
        $spool->push(Signal::Traces, 'b');
        $this->advance(60);
        $spool->push(Signal::Traces, 'c');
        $this->advance(60);
        static::command($this->plain, 'DEL', $this->key(self::FIRST));

        $this->assertSame([[self::START + 60, self::START + 120, ['c']]], self::describe($spool, Signal::Traces));
        $this->assertSame([['error', '[wp-observability] 1 window(s) of traces vanished from the spool before a drain took them: is its Redis deleting keys when it is full (maxmemory-policy)?', 1]], $this->lines($logger));
        $this->assertNull($this->getSize(self::FIRST));

        $logger->reset();
        $this->assertCount(1, $spool->getSegments(Signal::Traces));
        $this->assertSame([], $logger->records);
    }

    /** On a server with a memory limit, which is when a policy evicts anything. */
    #[Test]
    #[Group('redis-config')]
    public function aPolicyThatEvictsAnyKeyIsToldWhenTheSpoolIsTaken(): void
    {
        $this->configSet('maxmemory', '536870912');
        $policies = ['allkeys-lru' => true, 'allkeys-random' => true, 'noeviction' => false, 'volatile-lru' => false, 'volatile-ttl' => false];
        foreach ($policies as $policy => $isWarned) {
            $this->configSet('maxmemory-policy', $policy);
            $logger = new TestLogger();
            $spool = $this->spool();
            $spool->setLogger($logger);
            $this->assertTrue($spool->acquire());
            $spool->release();
            $expected = $isWarned ? [$this->getPolicyLine($policy)] : [];
            $this->assertSame($expected, $this->lines($logger), $policy);
            static::command($this->plain, 'DEL', $this->key('warning'));
        }
    }

    /** A Redis without a memory limit, a plain redis-server's default, never evicts: no warning, whatever its policy. */
    #[Test]
    #[Group('redis-config')]
    public function aServerWithoutAMemoryLimitIsNeverWarnedOf(): void
    {
        $this->configSet('maxmemory', '0');
        $this->configSet('maxmemory-policy', 'allkeys-lru');
        $logger = new TestLogger();
        $spool = $this->spool();
        $spool->setLogger($logger);

        $this->assertTrue($spool->acquire());

        $this->assertSame([], $this->lines($logger));
        $this->assertSame([$this->key('lock')], $this->keys($this->prefix), 'no mark of a warning');
        $spool->release();
    }

    /** A drain every minute warns once an hour: a key with a lifetime under the prefix marks the last warning. */
    #[Test]
    #[Group('redis-config')]
    public function thePolicyIsToldAtMostOnceAnHour(): void
    {
        $this->configSet('maxmemory', '536870912');
        $this->configSet('maxmemory-policy', 'allkeys-lru');
        $logger = new TestLogger();
        $spool = $this->spool();
        $spool->setLogger($logger);

        $this->assertTrue($spool->acquire());
        $spool->release();
        $ttl = $this->ttl($this->key('warning'));
        $this->assertGreaterThan(3_590_000, $ttl);
        $this->assertLessThanOrEqual(3_600_000, $ttl);
        $this->assertTrue($spool->acquire());
        $spool->release();
        $other = $this->spool();
        $other->setLogger($logger);
        $this->assertTrue($other->acquire(), 'another drain, within the hour');
        $other->release();
        $this->assertSame([$this->getPolicyLine('allkeys-lru')], $this->lines($logger), 'once');

        // The hour is over.
        static::command($this->plain, 'DEL', $this->key('warning'));
        $this->assertTrue($spool->acquire());
        $spool->release();
        $this->assertSame([$this->getPolicyLine('allkeys-lru'), $this->getPolicyLine('allkeys-lru')], $this->lines($logger));
    }

    /** @return array{string, string, int} */
    private function getPolicyLine(string $policy): array
    {
        return ['warning', \sprintf('[wp-observability] The spool\'s Redis deletes any key when it is full (maxmemory-policy %s), what waits in the spool included. Give it noeviction or a volatile-* policy.', $policy), 0];
    }

    #[Test]
    #[Group('redis-config')]
    public function aFullServerRefusesThePushAndNothingIsHalfWritten(): void
    {
        $spool = $this->spool();
        $spool->push(Signal::Traces, 'a');
        $this->configSet('maxmemory-policy', 'noeviction');
        $this->configSet('maxmemory', '1');

        $this->assertPushIsRefused($spool);

        $this->assertSame([$this->key('sizes'), $this->key('traces'), $this->key(self::FIRST)], $this->keys($this->prefix), 'no key of the logs\' window');
        $this->assertSame('1', (string) $this->getSize(self::FIRST));
        $this->assertSame([self::FIRST], $this->windows());
        $this->advance(60);
        $this->assertSame(['a'], self::entries(self::first($spool, Signal::Traces)));
    }

    /**
     * A full Redis under noeviction, which only a drain empties: the lock is taken, the windows are read and deleted,
     * and the lock is released. requeue()'s copy needs memory and is refused, the segment whole; the drain then stops and
     * the next run sends the window again.
     */
    #[Test]
    #[Group('redis-config')]
    public function aFullServerCanStillBeDrained(): void
    {
        $spool = $this->spool();
        $spool->push(Signal::Traces, 'a');
        $spool->push(Signal::Traces, 'b');
        $spool->push(Signal::Logs, 'c');
        $this->advance(60);
        $this->configSet('maxmemory-policy', 'noeviction');
        $this->configSet('maxmemory', '1');
        $this->assertPushIsRefused($spool);

        $this->assertTrue($spool->acquire());
        $traces = self::first($spool, Signal::Traces);
        $this->assertSame(['a', 'b'], self::entries($traces));
        try {
            $spool->requeue($traces, ['b']);
            $this->fail('a full server takes the copy');
        } catch (RuntimeException $exception) {
            $this->assertStringStartsWith('The spool\'s call to Redis failed: ', $exception->getMessage());
            // Redis 5 wraps it in the script's error.
            $this->assertStringContainsString('OOM command not allowed', $exception->getMessage());
        }
        $this->assertSame(['a', 'b'], self::entries(self::first($spool, Signal::Traces)), 'the segment whole');
        $spool->delete($traces);
        $spool->delete(self::first($spool, Signal::Logs));
        $this->assertSame([], $spool->getSegments(Signal::Traces));
        $spool->release();

        $this->assertSame([], $this->keys($this->prefix), 'the lock released, nothing left but what requeue() did not write');
    }

    protected function assertPushIsRefused(RedisSpool $spool): void
    {
        foreach ([Signal::Traces, Signal::Logs] as $signal) {
            try {
                $spool->push($signal, 'b');
                $this->fail('a full server takes the entry');
            } catch (RuntimeException $exception) {
                $this->assertStringStartsWith('The spool\'s call to Redis failed: ', $exception->getMessage());
                $this->assertStringContainsString('OOM', $exception->getMessage());
            }
        }
    }

    #[Test]
    public function aServerNobodyListensOnFailsEachCallWithThePackagesException(): void
    {
        $spool = new RedisSpool($this->createRedis(host: self::CLOSED), $this->prefix, clock: $this->clock);
        $segment = new Segment(Signal::Traces, self::START * self::NANOSECONDS, (self::START + 60) * self::NANOSECONDS, [], self::FIRST);
        $calls = [
            'push' => static fn () => $spool->push(Signal::Traces, 'a'),
            'acquire' => $spool->acquire(...),
            'getSegments' => static fn (): array => $spool->getSegments(Signal::Traces),
            'delete' => static fn () => $spool->delete($segment),
            'requeue' => static fn () => $spool->requeue($segment, ['a']),
        ];
        foreach ($calls as $name => $call) {
            try {
                $call();
                $this->fail($name . ' reached a server');
            } catch (RuntimeException $exception) {
                $this->assertStringStartsWith('The spool\'s call to Redis failed: ', $exception->getMessage(), $name);
            }
        }
        // A drain whose lock was taken before Redis went away: release() fails and says nothing.
        (new \ReflectionProperty($spool, 'token'))->setValue($spool, 'a-token');
        $spool->release();
        $this->assertNull((new \ReflectionProperty($spool, 'token'))->getValue($spool));
    }

    /**
     * A host name that does not resolve, as a Redis that is down often looks in Docker or Kubernetes: phpredis raises a
     * PHP warning beside its exception (Predis silences its own). No warning reaches PHP's handlers, so none reaches the
     * site's output or log; the push fails with the package's exception.
     */
    #[Test]
    public function aHostThatDoesNotResolveRaisesNoPhpWarning(): void
    {
        $this->assertNoPhpWarning(new RedisSpool($this->createRedis(host: 'no-such-host.invalid:6379'), $this->prefix, clock: $this->clock));
    }

    /** The push fails with the package's exception, and no PHP error reaches the handler on top of PHP's stack. */
    protected function assertNoPhpWarning(RedisSpool $spool): void
    {
        $errors = [];
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- the test's own handler, restored below.
        \set_error_handler(static function (int $level, string $message) use (&$errors): bool {
            $errors[] = $message;

            return true;
        });
        try {
            $spool->push(Signal::Traces, 'a');
            $this->fail('the push reached a server');
        } catch (RuntimeException $exception) {
            $this->assertStringStartsWith('The spool\'s call to Redis failed: ', $exception->getMessage());
        } finally {
            \restore_error_handler();
        }
        $this->assertSame([], $errors);
    }

    #[Test]
    public function aDsnGivesTheSpoolALazyClient(): void
    {
        [$host, $port] = self::getHost();
        $spool = RedisSpool::fromDsn(\sprintf('redis://%s:%d%s', $host, $port, static::getDsnQuery()), $this->prefix, clock: $this->clock);
        static::assertClient((new \ReflectionProperty($spool, 'redis'))->getValue($spool));
        $spool->push(Signal::Traces, "a\0");
        $this->advance(60);

        $this->assertTrue($spool->acquire());
        $this->assertSame([[self::START, self::START + 60, ["a\0"]]], self::describe($spool, Signal::Traces));
        $spool->release();
    }

    /** Built in wp-config.php on every request: a Redis that is down costs nothing until a call, which fails without the password. */
    #[Test]
    public function aDsnOfAServerNobodyListensOnConnectsAtTheFirstCall(): void
    {
        $spool = RedisSpool::fromDsn(\sprintf('redis://:s3cret-word@%s%s', self::CLOSED, static::getDsnQuery()), $this->prefix, clock: $this->clock);

        try {
            $spool->push(Signal::Traces, 'a');
            $this->fail('the push reached a server');
        } catch (RuntimeException $exception) {
            $this->assertStringStartsWith('The spool\'s call to Redis failed: ', $exception->getMessage());
            $this->assertStringNotContainsString('s3cret', $exception->getMessage());
        }
    }

    /**
     * A server that asks for a password (a user without one takes any): the wrong one, through a DSN and through a
     * client built by hand, is in no message.
     */
    #[Test]
    #[Group('redis-config')]
    public function aWrongPasswordIsNotInTheMessage(): void
    {
        [$host, $port] = self::getHost();
        $this->configSet('requirepass', self::PASSWORD);
        $spools = [
            'a DSN' => RedisSpool::fromDsn(\sprintf('redis://:s3cret-word@%s:%d%s', $host, $port, static::getDsnQuery()), $this->prefix, clock: $this->clock),
            'a client' => new RedisSpool($this->createAuthenticatedRedis('s3cret-word'), $this->prefix, clock: $this->clock),
        ];
        foreach ($spools as $name => $spool) {
            try {
                $spool->push(Signal::Traces, 'a');
                $this->fail($name . ': the wrong password was taken');
            } catch (RuntimeException $exception) {
                $this->assertStringStartsWith('The spool\'s call to Redis failed: ', $exception->getMessage(), $name);
                $this->assertStringNotContainsString('s3cret', $exception->getMessage(), $name);
            }
        }
    }

    /**
     * Writers in other processes push on one-second windows named by the server while this one drains: every entry is
     * read exactly once, so none was added to a window after it was handed out. The writers run under E_ALL, their
     * errors on stderr; only a line naming the package's src/ fails the test, since Predis 2.0 raises deprecations of its
     * own on PHP 8.2 and later (as WpCliRequestTest reads a child's stderr). The children are ended whatever happens.
     */
    #[Test]
    public function writersAndADrainAtOnceSeeEveryEntryOnce(): void
    {
        $start = (string) (\microtime(true) + 1.0);
        $children = [];
        $seen = [];
        $output = ['', ''];
        // A status read once the child ended holds its exit code, which proc_close() then no longer gives.
        $exitCodes = [];
        try {
            for ($writer = 0; $writer < 6; ++$writer) {
                $pipes = [];
                // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- test-only child process, run without a shell.
                $process = \proc_open([\PHP_BINARY, '-d', 'error_reporting=' . \E_ALL, '-d', 'display_errors=stderr', __DIR__ . '/../fixtures/spool/redis-push.php', static::getClientName(), (string) \getenv('REDIS_HOST'), $this->prefix, (string) $writer, '1500', $start], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
                $this->assertIsResource($process);
                \stream_set_blocking($pipes[1], false);
                \stream_set_blocking($pipes[2], false);
                $children[] = [$process, $pipes];
            }
            $drain = new RedisSpool($this->redis, $this->prefix, interval: 1);
            $deadline = \microtime(true) + 60;
            $lastWindow = $deadline;
            $writing = true;
            do {
                if ($writing) {
                    $output = $this->poll($children, $exitCodes, $output);
                    $writing = \count($exitCodes) < \count($children);
                    // The last write's window ends within a second of the server's clock.
                    $lastWindow = \microtime(true) + 2.5;
                }
                $seen = [...$seen, ...$this->drain($drain)];
                \usleep(10_000);
            } while (($writing || \microtime(true) < $lastWindow) && \microtime(true) < $deadline);
        } finally {
            $output = $this->poll($children, $exitCodes, $output);
            foreach ($children as [$process, $pipes]) {
                \proc_terminate($process);
                // phpcs:disable WordPress.WP.AlternativeFunctions -- the child's pipes, not files.
                \fclose($pipes[1]);
                \fclose($pipes[2]);
                // phpcs:enable
                \proc_close($process);
            }
        }

        $this->assertSame('', $output[0]);
        $this->assertStringNotContainsString(\dirname(__DIR__, 2) . '/src/', $output[1], 'no warning of the package');
        \ksort($exitCodes);
        $this->assertSame(\array_fill(0, \count($children), 0), $exitCodes, 'every writer ended without a failure: ' . $output[1]);
        $this->assertCount(9000, $seen);
        $this->assertCount(9000, \array_unique($seen));
        $this->assertSame([], $this->windows(), 'nothing waits');
    }

    /**
     * What the children printed so far, stdout then stderr; the exit code of each that ended since, by writer.
     *
     * @param list<array{resource, array<int, resource>}> $children
     * @param array<int, int>                             $exitCodes
     * @param array{string, string}                       $output
     * @return array{string, string}
     */
    private function poll(array $children, array &$exitCodes, array $output): array
    {
        foreach ($children as $writer => [$process, $pipes]) {
            $output[0] .= \stream_get_contents($pipes[1]);
            $output[1] .= \stream_get_contents($pipes[2]);
            $status = \proc_get_status($process);
            if (!$status['running'] && !isset($exitCodes[$writer])) {
                $exitCodes[$writer] = $status['exitcode'];
            }
        }

        return $output;
    }

    /**
     * One run of a drain: every closed window's entries, each window deleted once read.
     *
     * @return list<string>
     */
    private function drain(RedisSpool $spool): array
    {
        $entries = [];
        $this->assertTrue($spool->acquire());
        foreach ($spool->getSegments(Signal::Traces) as $segment) {
            $entries = [...$entries, ...self::entries($segment)];
            $spool->delete($segment);
        }
        $spool->release();

        return $entries;
    }
}
