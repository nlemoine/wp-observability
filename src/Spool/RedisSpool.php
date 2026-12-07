<?php

declare(strict_types=1);

namespace n5s\WpObservability\Spool;

use n5s\WpObservability\Clock\ClockInterface;
use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Exception\RuntimeException;
use n5s\WpObservability\Export\Otlp\Signal;
use Predis\ClientInterface;
use Predis\Connection\Cluster\ClusterInterface;
use Predis\PredisException;
use Predis\Response\ErrorInterface;
use Psr\Cache\CacheException;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\AbstractAdapter;

/**
 * The spool on one Redis server, through the site's own client: ext-redis's `\Redis` or a Predis client, as Symfony
 * Lock's `RedisStore` takes it. Under the prefix: one list per segment (`{prefix}:{signal}-{start}-{end}`, the window's
 * bounds in Unix seconds), one sorted set per signal naming its segments by the end of their window (Redis cannot list
 * keys cheaply), one hash of each segment's payload bytes, the drain's lock, and the copy requeue() writes before it
 * replaces a segment.
 *
 * Every call is one Lua script sent with `EVAL` and the prefix as its only key, so Redis runs it whole, a client's own
 * key prefix covers every key, and the payloads come back byte for byte whatever serializer or compression the client
 * carries: `EVAL`'s arguments and replies are not touched by either. The scripts build the other keys' names from the
 * prefix, which Redis Cluster would refuse: one server only. Inside the script the window is named from the Redis
 * server's clock (`TIME`, Redis 5.0 or later), which every web host and the drain share, so nothing is added to a
 * window once it is over; a clock given to the constructor (the tests') sends its seconds instead.
 *
 * The bounds are those of FileSpool, enforced by the push that opens a window: the windows past the age, then the
 * oldest closed windows until the payloads' bytes fit the size. The entries, the indexes and the sizes carry no
 * lifetime, so a `volatile-*` eviction policy never takes them; the drain's lock and requeue()'s copy do, and such a
 * policy may take those (`volatile-ttl` first, since they end soonest): the holder then stops at its next call, and
 * requeue() fails with the segment whole. The drain warns when the policy is `allkeys-*` on a Redis with a memory limit,
 * and says when windows the index names have vanished. The lock is a token with a lifetime that each of the holder's
 * calls renews; a holder that lost it fails at its next call. Construction sends nothing to Redis.
 *
 * A Redis at its memory limit under `noeviction` refuses the pushes, but can still be drained, which is what frees its
 * memory: the drain's scripts start with a write that needs no memory (Redis then runs the whole script, see ACQUIRE).
 */
final class RedisSpool implements SpoolInterface, LoggerAwareInterface
{
    /** 32 MiB: memory of the site's Redis, which other uses share. */
    public const int DEFAULT_MAX_SIZE = 33_554_432;

    /** One minute: one metric point per series and per minute, what the SDK's periodic reader sends. */
    public const int DEFAULT_INTERVAL = 60;

    /** A day, in seconds: backends refuse data hours old anyway, and a drain that never runs leaves a day of windows. */
    public const int DEFAULT_MAX_AGE = 86_400;

    /** A day: a window must end before Unix nanoseconds leave the integer range. */
    private const int MAX_INTERVAL = 86_400;

    private const int NANOSECONDS_PER_SECOND = 1_000_000_000;

    private const string PATTERN = '/^(traces|logs|metrics)-(\d{10,})-(\d{10,})\z/';

    /**
     * Milliseconds the lock lasts after the holder's last call: a run lasts at most 60 seconds with the default export
     * timeout, and a killed drain keeps the spool for this long.
     */
    private const int LOCK_TTL = 120_000;

    /** Milliseconds requeue()'s copy lasts after its last write: what a killed drain leaves ends by itself. */
    private const int TEMPORARY_TTL = 300_000;

    /** Entries per read of a segment and per write of requeue()'s copy. */
    private const int BATCH_SIZE = 32;

    /** More closed windows of one signal than this, and the push that opens a window warns. */
    private const int WAITING_WINDOW_LIMIT = 15;

    /** The status of a script whose holder lost the lock: written into HOLD, read by evaluate(). */
    private const int LOST = -1;

    /** Seconds between two warnings of an eviction policy that takes any key: Sidekiq warns once, at its start. */
    private const int WARNING_TTL = 3600;

    /*
     * Every script gets the prefix as KEYS[1], then in ARGV the time in seconds ('' for the server's clock), this
     * object's lock token ('' when it holds none) and the lock's lifetime, then its own arguments. It answers a list
     * whose first item is an integer status: never nil, false or a status reply, so that phpredis's false is a failure.
     */

    /** The time in seconds: the one given, or the Redis server's. */
    private const string NOW = <<<'LUA'
        local now = tonumber(ARGV[1]) or tonumber(redis.call('TIME')[1])
        LUA;

    /** For the holder of the lock: stops when the lock is no longer its own, renews its lifetime otherwise. */
    private const string HOLD = <<<'LUA'
        if ARGV[2] ~= '' then
            local lock = KEYS[1] .. ':lock'
            if redis.call('GET', lock) ~= ARGV[2] then
                return {
        LUA . self::LOST . <<<'LUA'
        }
            end
            redis.call('PEXPIRE', lock, ARGV[3])
        end
        LUA;

    /**
     * ARGV[4] signal, [5] interval, [6] size limit, [7] payload. Answers {0, id} when the segment would pass the limit,
     * {1, id} after an append, {2, id} when this call created the segment.
     */
    private const string PUSH = self::NOW . "\n" . <<<'LUA'
        local interval = tonumber(ARGV[5])
        local start = now - now % interval
        local id = string.format('%s-%010.0f-%010.0f', ARGV[4], start, start + interval)
        local key, sizes = KEYS[1] .. ':' .. id, KEYS[1] .. ':sizes'
        local length = string.len(ARGV[7])
        if redis.call('HINCRBY', sizes, id, length) > tonumber(ARGV[6]) then
            if redis.call('EXISTS', key) == 0 then
                redis.call('HDEL', sizes, id)
            else
                redis.call('HINCRBY', sizes, id, -length)
            end
            return {0, id}
        end
        local count = redis.call('RPUSH', key, ARGV[7])
        redis.call('ZADD', KEYS[1] .. ':' .. ARGV[4], start + interval, id)
        if count == 1 then
            return {2, id}
        end
        return {1, id}
        LUA;

    /**
     * ARGV[4] signal, [5] age limit, [6] size limit. Deletes the windows past the age, then the oldest closed windows
     * (at one end, in the order of the signals' names) until the bytes fit. Answers {expired, deleted, waiting}, the
     * first two counting the windows whose list was still there.
     */
    private const string PRUNE = self::NOW . "\n" . <<<'LUA'
        local sizes = KEYS[1] .. ':sizes'
        local signals = {'logs', 'metrics', 'traces'}
        local total = 0
        for _, size in ipairs(redis.call('HVALS', sizes)) do
            total = total + tonumber(size)
        end
        -- Answers 1 when the window's list was there, 0 when an eviction had already taken it.
        local function remove(signal, id)
            total = total - (tonumber(redis.call('HGET', sizes, id)) or 0)
            local count = redis.call('DEL', KEYS[1] .. ':' .. id)
            redis.call('ZREM', KEYS[1] .. ':' .. signal, id)
            redis.call('HDEL', sizes, id)
            return count
        end
        local expired = 0
        for _, signal in ipairs(signals) do
            for _, id in ipairs(redis.call('ZRANGEBYSCORE', KEYS[1] .. ':' .. signal, '-inf', now - tonumber(ARGV[5]))) do
                expired = expired + remove(signal, id)
            end
        end
        local deleted = 0
        while total > tonumber(ARGV[6]) do
            local oldest
            for _, signal in ipairs(signals) do
                local head = redis.call('ZRANGEBYSCORE', KEYS[1] .. ':' .. signal, '-inf', now, 'WITHSCORES', 'LIMIT', 0, 1)
                if head[1] and (not oldest or tonumber(head[2]) < oldest[3]) then
                    oldest = {signal, head[1], tonumber(head[2])}
                end
            end
            if not oldest then
                break
            end
            deleted = deleted + remove(oldest[1], oldest[2])
        end
        return {expired, deleted, redis.call('ZCOUNT', KEYS[1] .. ':' .. ARGV[4], '-inf', now)}
        LUA;

    /**
     * ARGV[4] signal. The closed windows of the signal, oldest first; an id whose list is gone is forgotten and
     * counted. Answers {1, vanished, ids}.
     */
    private const string SEGMENTS = self::HOLD . "\n" . self::NOW . "\n" . <<<'LUA'
        local index = KEYS[1] .. ':' .. ARGV[4]
        local ids, vanished = {}, 0
        for _, id in ipairs(redis.call('ZRANGEBYSCORE', index, '-inf', now)) do
            if redis.call('EXISTS', KEYS[1] .. ':' .. id) == 1 then
                ids[#ids + 1] = id
            else
                redis.call('ZREM', index, id)
                redis.call('HDEL', KEYS[1] .. ':sizes', id)
                vanished = vanished + 1
            end
        end
        return {1, vanished, ids}
        LUA;

    /** ARGV[4] id, [5] first index, [6] last index. Answers {1, entries}. */
    private const string READ = self::HOLD . "\n" . <<<'LUA'
        return {1, redis.call('LRANGE', KEYS[1] .. ':' .. ARGV[4], ARGV[5], ARGV[6])}
        LUA;

    /** ARGV[4] signal, [5] id. Answers {1}. */
    private const string DELETE = self::HOLD . "\n" . <<<'LUA'
        redis.call('DEL', KEYS[1] .. ':' .. ARGV[5])
        redis.call('ZREM', KEYS[1] .. ':' .. ARGV[4], ARGV[5])
        redis.call('HDEL', KEYS[1] .. ':sizes', ARGV[5])
        return {1}
        LUA;

    /** ARGV[4] the copy's name after the prefix, [5] its lifetime, [6…] payloads. Answers {1}. */
    private const string APPEND = <<<'LUA'
        local key = KEYS[1] .. ':' .. ARGV[4]
        redis.call('RPUSH', key, unpack(ARGV, 6))
        redis.call('PEXPIRE', key, ARGV[5])
        return {1}
        LUA;

    /**
     * ARGV[4] signal, [5] id, [6] the copy's name after the prefix, [7] its entries, [8] their bytes. Replaces the
     * segment with the copy, deletes it when the copy holds nothing, drops the copy when the segment is gone. Answers
     * {1}, or {2} when the copy does not hold every entry: it vanished, or vanished between two appends and the next
     * one made it again (an eviction), and it is dropped.
     */
    private const string REQUEUE = self::HOLD . "\n" . <<<'LUA'
        local index, segment, copy = KEYS[1] .. ':' .. ARGV[4], KEYS[1] .. ':' .. ARGV[5], KEYS[1] .. ':' .. ARGV[6]
        if not redis.call('ZSCORE', index, ARGV[5]) then
            redis.call('DEL', copy)
            return {1}
        end
        if ARGV[7] == '0' then
            redis.call('DEL', segment, copy)
            redis.call('ZREM', index, ARGV[5])
            redis.call('HDEL', KEYS[1] .. ':sizes', ARGV[5])
            return {1}
        end
        if redis.call('LLEN', copy) ~= tonumber(ARGV[7]) then
            redis.call('DEL', copy)
            return {2}
        end
        redis.call('RENAME', copy, segment)
        redis.call('PERSIST', segment)
        redis.call('HSET', KEYS[1] .. ':sizes', ARGV[5], ARGV[8])
        return {1}
        LUA;

    /**
     * ARGV[4] the new token, [5] the seconds between two warnings. Answers {0, ''} when another holder has the lock, else
     * {1, policy}: the server's maxmemory-policy when it takes any key (`allkeys-*`) on a server with a memory limit and
     * no warning was given for that long, '' otherwise and when INFO cannot be read.
     *
     * The first write is a DEL of a key the store never makes. Redis's rule for a script on a server past its maxmemory:
     * "the first write command encountered in the script that uses additional memory will cause the script to abort",
     * except "when the script's first write command does not use additional memory, as is the case with (for example,
     * DEL and LREM). In this case, Redis will allow all commands in the script to run to ensure atomicity"
     * (https://redis.io/docs/latest/develop/programmability/eval-intro/, "Execution under low memory conditions";
     * tested on Redis 5.0 and 8). Without it, a full Redis under noeviction refuses the lock, and nothing ever drains
     * what fills it. The holder's other scripts start with HOLD's PEXPIRE, RELEASE with a DEL, which use no memory
     * either; only requeue()'s copy needs memory, and is refused with the segment whole.
     */
    private const string ACQUIRE = <<<'LUA'
        redis.call('DEL', KEYS[1] .. ':none')
        if not redis.call('SET', KEYS[1] .. ':lock', ARGV[4], 'NX', 'PX', ARGV[3]) then
            return {0, ''}
        end
        local info = redis.pcall('INFO', 'memory')
        if type(info) ~= 'string' then
            return {1, ''}
        end
        local limit = tonumber(string.match(info, 'maxmemory:(%d+)')) or 0
        local policy = string.match(info, 'maxmemory_policy:([%w%-]+)') or ''
        if limit == 0 or string.sub(policy, 1, 8) ~= 'allkeys-' then
            return {1, ''}
        end
        if not redis.call('SET', KEYS[1] .. ':warning', '1', 'NX', 'EX', ARGV[5]) then
            return {1, ''}
        end
        return {1, policy}
        LUA;

    /** Deletes the lock when it still holds this object's token. Answers {1}. */
    private const string RELEASE = <<<'LUA'
        local lock = KEYS[1] .. ':lock'
        if redis.call('GET', lock) == ARGV[2] then
            redis.call('DEL', lock)
        end
        return {1}
        LUA;

    private LoggerInterface $logger;

    /** The token written under the lock by acquire(), until release(). */
    private ?string $token = null;

    /**
     * @param \Redis|ClientInterface $redis  a client of one server; a Predis client whose connection is a cluster (Redis
     *                                       Cluster, or Predis's own sharding over several hosts) is refused, one of a
     *                                       replication or of Sentinel is taken (not tested)
     * @param string          $prefix what every key of the spool starts with; the web servers and the drain give the
     *                                same, and two sites on one Redis database give two
     * @param int             $maxAge seconds a closed window may wait, from its end; the housekeeping deletes it after
     * @param ?ClockInterface $clock  the Redis server's clock by default; a test's otherwise
     * @throws InvalidArgumentException for an argument out of range, an empty prefix or a Predis cluster
     */
    public function __construct(
        private readonly \Redis|ClientInterface $redis,
        private readonly string $prefix,
        private readonly int $maxSize = self::DEFAULT_MAX_SIZE,
        private readonly int $interval = self::DEFAULT_INTERVAL,
        private readonly int $maxAge = self::DEFAULT_MAX_AGE,
        private readonly ?ClockInterface $clock = null,
    ) {

        if ($prefix === '') {
            throw new InvalidArgumentException('The spool needs a prefix for its keys.');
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
        // Symfony's RedisTagAwareAdapter tells a Predis cluster apart the same way; getConnection() connects nothing.
        if ($redis instanceof ClientInterface && $redis->getConnection() instanceof ClusterInterface) {
            throw new InvalidArgumentException(\sprintf('The spool takes one Redis server: the Predis client given spreads its keys over several (%s). Give it a client of one server, or of the primary of a replicated one.', \get_debug_type($redis->getConnection())));
        }
        $this->logger = new NullLogger();
    }

    /**
     * The spool on the Redis a DSN names (`redis://…`, `rediss://…`, options in its query string), through symfony/cache
     * as Symfony Lock's `StoreFactory` does: a lazy client, which connects at the first call. ext-redis's when it is
     * loaded, Predis's otherwise. The other arguments are the constructor's.
     *
     * @throws InvalidArgumentException when symfony/cache is missing, the DSN is invalid or sets "lazy", or it names a
     *                                  cluster or several hosts (with Predis too), or Relay
     */
    public static function fromDsn(
        #[\SensitiveParameter]
        string $dsn,
        string $prefix,
        int $maxSize = self::DEFAULT_MAX_SIZE,
        int $interval = self::DEFAULT_INTERVAL,
        int $maxAge = self::DEFAULT_MAX_AGE,
        ?ClockInterface $clock = null,
    ): self {

        // The schemes Symfony Lock's StoreFactory hands to symfony/cache for a Redis store: the others give a PDO DSN
        // back as it is, or another kind of connection.
        if (\preg_match('/^(?:redis|rediss|valkey|valkeys):/', $dsn) !== 1) {
            throw new InvalidArgumentException('The spool cannot connect from this DSN: it does not start with "redis[s]:" nor "valkey[s]:".');
        }
        // The query string as symfony/cache reads it, the credentials taken out first; its "lazy" would win over ours.
        $query = \parse_url((string) \preg_replace('#^[a-z]+:(//)?(?:[^@]*+@)?#', 'file:$1', $dsn), \PHP_URL_QUERY);
        if (\is_string($query)) {
            \parse_str($query, $parameters);
            if (\array_key_exists('lazy', $parameters)) {
                throw new InvalidArgumentException('The spool cannot connect from this DSN: it sets "lazy", which the spool sets itself. Remove it: the client must connect at its first call, or a Redis that is down takes the site down from wp-config.php.');
            }
        }
        if (!\class_exists(AbstractAdapter::class)) {
            throw new InvalidArgumentException('The spool needs symfony/cache to connect from a DSN. Try running "composer require symfony/cache", or give RedisSpool a client.');
        }
        try {
            $redis = AbstractAdapter::createConnection($dsn, ['lazy' => true]);
        } catch (\Throwable $exception) {
            throw new InvalidArgumentException(\sprintf('The spool cannot connect from this DSN: %s', $exception->getMessage()));
        }
        if (!$redis instanceof \Redis && !$redis instanceof ClientInterface) {
            throw new InvalidArgumentException(\sprintf('The spool takes one Redis server, through ext-redis or Predis: the DSN gives a %s (a cluster, several hosts or Relay).', \get_debug_type($redis)));
        }

        return new self($redis, $prefix, $maxSize, $interval, $maxAge, $clock);
    }

    public function setLogger(LoggerInterface $logger): void
    {
        $this->logger = $logger;
    }

    /** @throws RuntimeException when Redis cannot be reached or refuses the call, or the segment would pass the limit */
    public function push(Signal $signal, string $payload): void
    {
        $reply = $this->evaluate(self::PUSH, $signal->value, $this->interval, $this->maxSize, $payload);
        $status = $this->getInt($reply, 0);
        if ($status === 0) {
            throw new RuntimeException(\sprintf('The spool refused an entry of %d bytes: %s would pass the limit of %d bytes.', \strlen($payload), $this->getString($reply, 1), $this->maxSize));
        }
        if ($status === 2) {
            $this->prune($signal);
        }
    }

    /** @throws RuntimeException when Redis cannot be reached or refuses the call */
    public function acquire(): bool
    {
        if ($this->token !== null) {
            return false;
        }
        // Symfony Lock's token.
        $token = \base64_encode(\random_bytes(32));
        $reply = $this->evaluate(self::ACQUIRE, $token, self::WARNING_TTL);
        if ($this->getInt($reply, 0) !== 1) {
            return false;
        }
        $this->token = $token;
        $policy = $this->getString($reply, 1);
        if ($policy !== '') {
            $this->log('warning', \sprintf('[wp-observability] The spool\'s Redis deletes any key when it is full (maxmemory-policy %s), what waits in the spool included. Give it noeviction or a volatile-* policy.', $policy), 0);
        }

        return true;
    }

    /** The lock's lifetime lets it go when Redis cannot be reached. */
    public function release(): void
    {
        if ($this->token === null) {
            return;
        }
        try {
            $this->evaluate(self::RELEASE);
        } catch (RuntimeException) {
            // The lock ends with its lifetime: nothing to tell the caller, who is done with the spool.
        } finally {
            $this->token = null;
        }
    }

    /**
     * @return list<Segment>
     * @throws RuntimeException when Redis cannot be reached or refuses the call, or the holder lost the lock
     */
    public function getSegments(Signal $signal): array
    {
        $reply = $this->evaluate(self::SEGMENTS, $signal->value);
        $vanished = $this->getInt($reply, 1);
        if ($vanished > 0) {
            $this->log('error', \sprintf('[wp-observability] %d window(s) of %s vanished from the spool before a drain took them: is its Redis deleting keys when it is full (maxmemory-policy)?', $vanished, $signal->value), $vanished);
        }
        $segments = [];
        foreach ($this->getStrings($reply, 2) as $id) {
            if (\preg_match(self::PATTERN, $id, $matches) === 1 && $matches[1] === $signal->value && (int) $matches[2] < (int) $matches[3]) {
                $segments[] = $this->createSegment($id, $signal, (int) $matches[2], (int) $matches[3]);
            }
        }

        return $segments;
    }

    /**
     * @throws InvalidArgumentException for a segment this store did not hand out
     * @throws RuntimeException         when Redis cannot be reached or refuses the call, or the holder lost the lock
     */
    public function delete(Segment $segment): void
    {
        $this->evaluate(self::DELETE, $segment->signal->value, $this->getId($segment));
    }

    /**
     * The entries go into a copy with a lifetime, which then replaces the segment in one script: a failure leaves the
     * segment as it was. A segment deleted meanwhile stays deleted.
     *
     * @throws InvalidArgumentException for a segment this store did not hand out
     * @throws RuntimeException         when Redis cannot be reached or refuses the call, the copy lost entries (an
     *                                  eviction), or the holder lost the lock
     */
    public function requeue(Segment $segment, iterable $payloads): void
    {
        $id = $this->getId($segment);
        $copy = $id . ':' . \bin2hex(\random_bytes(8));
        $count = 0;
        $size = 0;
        $batch = [];
        foreach ($payloads as $payload) {
            $batch[] = $payload;
            ++$count;
            $size += \strlen($payload);
            if (\count($batch) === self::BATCH_SIZE) {
                $this->evaluate(self::APPEND, $copy, self::TEMPORARY_TTL, ...$batch);
                $batch = [];
            }
        }
        if ($batch !== []) {
            $this->evaluate(self::APPEND, $copy, self::TEMPORARY_TTL, ...$batch);
        }
        $reply = $this->evaluate(self::REQUEUE, $segment->signal->value, $id, $copy, $count, $size);
        if ($this->getInt($reply, 0) === 2) {
            throw new RuntimeException(\sprintf('The spool\'s copy of %s lost entries before it replaced the segment, which keeps all its entries: is its Redis deleting keys when it is full (maxmemory-policy)?', $id));
        }
    }

    /**
     * The housekeeping of the push that opened a window. A failure is told, not thrown: the entry is kept.
     */
    private function prune(Signal $signal): void
    {
        try {
            $reply = $this->evaluate(self::PRUNE, $signal->value, $this->maxAge, $this->maxSize);
            $expired = $this->getInt($reply, 0);
            $deleted = $this->getInt($reply, 1);
            $waiting = $this->getInt($reply, 2);
        } catch (RuntimeException $exception) {
            $this->log('warning', \sprintf('[wp-observability] The spool cannot stay under its limit: %s', $exception->getMessage()), 0);

            return;
        }
        if ($expired > 0) {
            $this->log('error', \sprintf('[wp-observability] The spool deleted %d window(s) older than its age limit of %d seconds.', $expired, $this->maxAge), $expired);
        }
        if ($deleted > 0) {
            $this->log('error', \sprintf('[wp-observability] The spool deleted its %d oldest window(s) to stay under its limit of %d bytes.', $deleted, $this->maxSize), $deleted);
        }
        if ($waiting > self::WAITING_WINDOW_LIMIT) {
            $this->log('warning', \sprintf('[wp-observability] %d window(s) of %s wait in the spool: is the drain running?', $waiting, $signal->value), $waiting);
        }
    }

    private function createSegment(string $id, Signal $signal, int $start, int $end): Segment
    {
        $entries = new /** @implements \IteratorAggregate<int, string> */
        readonly class ($this->read(...), $id) implements \IteratorAggregate {
            /** @param \Closure(string): \Generator<int, string> $read */
            public function __construct(
                private \Closure $read,
                private string $id,
            ) {
            }

            /** @return \Traversable<int, string> */
            public function getIterator(): \Traversable
            {
                return ($this->read)($this->id);
            }
        };

        return new Segment($signal, $start * self::NANOSECONDS_PER_SECOND, $end * self::NANOSECONDS_PER_SECOND, $entries, $id);
    }

    /**
     * The segment's entries from the start, a batch per call; nothing once its list is gone.
     *
     * @return \Generator<int, string>
     * @throws RuntimeException when Redis cannot be reached or refuses the call, or the holder lost the lock
     */
    private function read(string $id): \Generator
    {
        $offset = 0;
        do {
            $entries = $this->getStrings($this->evaluate(self::READ, $id, $offset, $offset + self::BATCH_SIZE - 1), 1);
            foreach ($entries as $entry) {
                yield $entry;
            }
            $offset += self::BATCH_SIZE;
        } while (\count($entries) === self::BATCH_SIZE);
    }

    /** @throws InvalidArgumentException for a segment this store did not hand out */
    private function getId(Segment $segment): string
    {
        if (\preg_match(self::PATTERN, $segment->id, $matches) !== 1 || $matches[1] !== $segment->signal->value) {
            throw new InvalidArgumentException(\sprintf('The segment "%s" is not one a RedisSpool hands out.', $segment->id));
        }

        return $segment->id;
    }

    /**
     * Runs one script with the prefix as its key, after the time, the lock's token and its lifetime, after Symfony Lock's
     * `RedisStore::evaluate()`, and checks the shape of its reply.
     *
     * @return non-empty-list<mixed> the script's reply, its status first
     * @throws RuntimeException when the client fails, Redis answers an error or a reply of another shape, or the holder
     *                          lost the lock
     */
    private function evaluate(string $script, int|string ...$arguments): array
    {
        $time = $this->clock instanceof ClockInterface ? \intdiv($this->clock->now(), self::NANOSECONDS_PER_SECOND) : '';
        $arguments = \array_map(\strval(...), [$time, $this->token ?? '', self::LOCK_TTL, ...\array_values($arguments)]);
        try {
            $reply = $this->command($script, $arguments);
        } catch (\RedisException | PredisException | CacheException $exception) {
            // CacheException: what symfony/cache's lazy client throws when it cannot connect.
            throw new RuntimeException(\sprintf('The spool\'s call to Redis failed: %s', $exception->getMessage()));
        }
        if (!\is_array($reply) || !\array_is_list($reply) || !\is_int($reply[0] ?? null)) {
            throw new RuntimeException(\sprintf('The spool got a reply of an unexpected shape from Redis: %s.', \get_debug_type($reply)));
        }
        if ($reply[0] === self::LOST) {
            throw new RuntimeException(\sprintf('The spool lost its lock: it ended after %d seconds without a call of this drain, Redis deleted it (a restart, or an eviction policy that takes keys with a lifetime), or another drain took it. This drain stops here, and the next run goes on.', \intdiv(self::LOCK_TTL, 1000)));
        }

        return $reply;
    }

    /**
     * The one call to the client, `EVAL` in each client's argument order: phpredis answers a server's error with false
     * and keeps its text, Predis throws it or, with its exceptions off, returns it. A PHP warning a client raises meanwhile
     * (phpredis's for a host name that does not resolve, PHP's TLS handshake under Predis) is caught by a handler scoped
     * to the call, as FileSpool does for its file calls: the client's exception or false says what failed.
     *
     * @param list<string> $arguments
     * @throws RuntimeException                          when Redis answers an error
     * @throws \RedisException|PredisException|CacheException when the client fails (CacheException: symfony/cache's lazy
     *                                                   client that cannot connect)
     */
    private function command(string $script, array $arguments): mixed
    {
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- scoped to the spool's one call to the client, restored after it, as FileSpool and Monolog's StreamHandler do.
        \set_error_handler(static fn (): bool => true);
        try {
            if ($this->redis instanceof ClientInterface) {
                $reply = $this->redis->eval($script, 1, $this->prefix, ...$arguments);
                if ($reply instanceof ErrorInterface) {
                    throw new RuntimeException(\sprintf('The spool\'s call to Redis failed: %s', $reply->getMessage()));
                }

                return $reply;
            }
            $this->redis->clearLastError();
            $reply = $this->redis->eval($script, [$this->prefix, ...$arguments], 1);
            $error = $this->redis->getLastError();
            $this->redis->clearLastError();
        } finally {
            \restore_error_handler();
        }
        if ($error !== null) {
            throw new RuntimeException(\sprintf('The spool\'s call to Redis failed: %s', $error));
        }

        return $reply;
    }

    /**
     * @param non-empty-list<mixed> $reply
     * @throws RuntimeException when the item is not an integer
     */
    private function getInt(array $reply, int $key): int
    {
        $value = $reply[$key] ?? null;
        if (!\is_int($value)) {
            throw new RuntimeException(\sprintf('The spool got a reply of an unexpected shape from Redis: %s at %d.', \get_debug_type($value), $key));
        }

        return $value;
    }

    /**
     * @param non-empty-list<mixed> $reply
     * @throws RuntimeException when the item is not a string
     */
    private function getString(array $reply, int $key): string
    {
        $value = $reply[$key] ?? null;
        if (!\is_string($value)) {
            throw new RuntimeException(\sprintf('The spool got a reply of an unexpected shape from Redis: %s at %d.', \get_debug_type($value), $key));
        }

        return $value;
    }

    /**
     * @param non-empty-list<mixed> $reply
     * @return list<string>
     * @throws RuntimeException when the item is not a list of strings
     */
    private function getStrings(array $reply, int $key): array
    {
        $values = $reply[$key] ?? null;
        if (!\is_array($values) || !\array_is_list($values)) {
            throw new RuntimeException(\sprintf('The spool got a reply of an unexpected shape from Redis: %s at %d.', \get_debug_type($values), $key));
        }
        $strings = [];
        foreach ($values as $value) {
            if (!\is_string($value)) {
                throw new RuntimeException(\sprintf('The spool got a reply of an unexpected shape from Redis: %s in the list at %d.', \get_debug_type($value), $key));
            }
            $strings[] = $value;
        }

        return $strings;
    }

    /** A logger that fails is not the spool's failure. */
    private function log(string $level, string $message, int $count): void
    {
        try {
            $this->logger->log($level, $message, ['count' => $count]);
        } catch (\Throwable) {
            // A failing logger has nowhere to be reported: dropped on purpose, as Rescue does.
        }
    }
}
