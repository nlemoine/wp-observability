<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Spool;

use n5s\WpObservability\Export\Otlp\Signal;
use n5s\WpObservability\Spool\RedisSpool;
use n5s\WpObservability\Tests\Support\RedisSpoolTestCase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Predis\Client;
use Predis\ClientInterface;

/** RedisSpool through Predis, as Symfony Lock's PredisStoreWithExceptionsTest and PredisStoreWithoutExceptionsTest. */
final class PredisSpoolTest extends RedisSpoolTestCase
{
    protected function createRedis(string $prefix = '', ?string $host = null, bool $hasExceptions = true): ClientInterface
    {
        [$name, $port] = self::getHost($host);

        return new Client(['host' => $name, 'port' => $port, 'timeout' => 1.0], ['exceptions' => $hasExceptions] + ($prefix === '' ? [] : ['prefix' => $prefix]));
    }

    protected function createAuthenticatedRedis(string $password): ClientInterface
    {
        [$name, $port] = self::getHost();

        return new Client(['host' => $name, 'port' => $port, 'timeout' => 1.0, 'password' => $password]);
    }

    protected static function assertClient(object $redis): void
    {
        self::assertInstanceOf(ClientInterface::class, $redis);
    }

    protected static function getDsnQuery(): string
    {
        // symfony/cache builds a \Redis whenever ext-redis is loaded, unless the DSN names the class.
        return '?class=' . \rawurlencode(Client::class);
    }

    protected static function getClientName(): string
    {
        return 'predis';
    }

    protected static function getMissingReason(): ?string
    {
        return null;
    }

    protected static function command(\Redis|ClientInterface $redis, string ...$arguments): mixed
    {
        self::assertInstanceOf(ClientInterface::class, $redis);

        return $redis->executeRaw(\array_values($arguments));
    }

    /** symfony/cache builds its Predis clients with their exceptions off: an error comes back as a reply. */
    #[Test]
    #[Group('redis-config')]
    public function aClientWithItsExceptionsOffFailsTheSameWay(): void
    {
        $spool = new RedisSpool($this->createRedis(hasExceptions: false), $this->prefix, clock: $this->clock);
        $spool->push(Signal::Traces, 'a');

        $this->configSet('maxmemory-policy', 'noeviction');
        $this->configSet('maxmemory', '1');
        $this->assertPushIsRefused($spool);
        $this->configSet('maxmemory', '0');
        $this->advance(60);
        $this->assertSame(['a'], self::entries(self::first($spool, Signal::Traces)));
    }

    /**
     * TLS, the usual way to a managed Redis, to a server that does not speak it: PHP raises a warning in the handshake
     * that Predis does not silence (stream_socket_enable_crypto()). None reaches PHP's handlers.
     */
    #[Test]
    public function aFailedTlsHandshakeRaisesNoPhpWarning(): void
    {
        [$name, $port] = self::getHost();
        $redis = new Client(['scheme' => 'tls', 'host' => $name, 'port' => $port, 'timeout' => 0.5, 'ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]);

        $this->assertNoPhpWarning(new RedisSpool($redis, $this->prefix, clock: $this->clock));
    }
}
