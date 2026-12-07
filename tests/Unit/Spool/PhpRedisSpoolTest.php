<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Spool;

use n5s\WpObservability\Export\Otlp\Signal;
use n5s\WpObservability\Spool\RedisSpool;
use n5s\WpObservability\Tests\Support\RedisSpoolTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Predis\ClientInterface;

/** RedisSpool through ext-redis, as Symfony Lock's RedisStoreTest; skipped where the extension is missing, failed on CI. */
final class PhpRedisSpoolTest extends RedisSpoolTestCase
{
    protected function createRedis(string $prefix = '', ?string $host = null): \Redis
    {
        [$name, $port] = self::getHost($host);
        // The lazy form: it connects at the first command.
        $redis = new \Redis(['host' => $name, 'port' => $port, 'connectTimeout' => 1.0, 'readTimeout' => 5.0]);
        if ($prefix !== '') {
            $redis->setOption(\Redis::OPT_PREFIX, $prefix);
        }

        return $redis;
    }

    protected function createAuthenticatedRedis(string $password): \Redis
    {
        [$name, $port] = self::getHost();

        return new \Redis(['host' => $name, 'port' => $port, 'connectTimeout' => 1.0, 'auth' => $password]);
    }

    protected static function assertClient(object $redis): void
    {
        // symfony/cache's lazy proxy extends \Redis.
        self::assertInstanceOf(\Redis::class, $redis);
    }

    protected static function getDsnQuery(): string
    {
        return '';
    }

    protected static function getClientName(): string
    {
        return 'phpredis';
    }

    protected static function getMissingReason(): ?string
    {
        return \extension_loaded('redis') ? null : 'The redis extension is not loaded.';
    }

    protected static function command(\Redis|ClientInterface $redis, string ...$arguments): mixed
    {
        self::assertInstanceOf(\Redis::class, $redis);
        $reply = $redis->rawCommand(...\array_values($arguments));

        // phpredis answers a missing value with false.
        return $reply === false ? null : $reply;
    }

    /** @return iterable<string, array{array<int, int>}> each serializer and compression this build has, beside a prefix */
    public static function clientOptions(): iterable
    {
        yield 'a prefix' => [[]];
        // Without the extension, the test skips: its constants are not read.
        $serializers = ['php' => 'SERIALIZER_PHP', 'json' => 'SERIALIZER_JSON', 'igbinary' => 'SERIALIZER_IGBINARY', 'msgpack' => 'SERIALIZER_MSGPACK'];
        foreach ($serializers as $name => $constant) {
            if (\defined(\Redis::class . '::' . $constant)) {
                yield 'serializer ' . $name => [[\Redis::OPT_SERIALIZER => (int) \Redis::{$constant}]];
            }
        }
        $compressions = ['lzf' => 'COMPRESSION_LZF', 'zstd' => 'COMPRESSION_ZSTD', 'lz4' => 'COMPRESSION_LZ4'];
        foreach ($compressions as $name => $constant) {
            if (\defined(\Redis::class . '::' . $constant)) {
                yield 'compression ' . $name => [[\Redis::OPT_COMPRESSION => (int) \Redis::{$constant}]];
                yield 'compression ' . $name . ' and serializer php' => [[\Redis::OPT_COMPRESSION => (int) \Redis::{$constant}, \Redis::OPT_SERIALIZER => \Redis::SERIALIZER_PHP]];
            }
        }
    }

    /**
     * A site's object-cache client carries a serializer, a compression and a prefix: none touches EVAL's arguments or
     * its reply, so the bytes stored are the payload's, read back as they are by a client without options.
     *
     * @param array<int, int> $options
     */
    #[Test]
    #[DataProvider('clientOptions')]
    public function theClientsOptionsLeaveThePayloadsAsTheyAre(array $options): void
    {
        $redis = $this->createRedis('site:');
        foreach ($options as $option => $value) {
            $this->assertTrue($redis->setOption($option, $value));
        }
        $spool = new RedisSpool($redis, $this->prefix, clock: $this->clock);
        $payloads = ["\0\x01\xff", '{"resourceSpans":[]}', 's:3:"abc";', '', \str_repeat('é', 5000)];
        foreach ($payloads as $payload) {
            $spool->push(Signal::Logs, $payload);
        }
        $this->advance(60);

        $this->assertSame($payloads, self::entries(self::first($spool, Signal::Logs)));
        $this->assertSame($payloads, self::command($this->createRedis(), 'LRANGE', 'site:' . $this->prefix . ':logs-1800000000-1800000060', '0', '-1'));
    }
}
