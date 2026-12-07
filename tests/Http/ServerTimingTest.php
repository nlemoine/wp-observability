<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

/**
 * withServerTiming() on the wire, as docs/server-timing.md states it, on both servers: behind the default gate an
 * administrator gets the finished phases in a Server-Timing line of their own, next to the boot's traceparent field; an
 * anonymous visitor gets the traceparent field alone.
 */
final class ServerTimingTest extends WebTestCase
{
    #[Test]
    #[DataProvider('servers')]
    public function anAdministratorGetsThePhasesOfATemplateRequest(string $server): void
    {
        $response = $this->request($server, 'GET', '/', ['server-timing'], headers: ['Cookie' => $this->loginUser($server)]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(
            [...self::TRUNK, 'wp.main'],
            $this->getPhases($response),
        );
    }

    #[Test]
    #[DataProvider('servers')]
    public function anAdministratorGetsThePhasesOfAnAdminScreen(string $server): void
    {
        $response = $this->request($server, 'GET', '/wp-admin/', ['server-timing'], headers: ['Cookie' => $this->loginUser($server)]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(
            [...self::TRUNK, 'wp.admin.menu', 'wp.admin.init'],
            $this->getPhases($response),
        );
    }

    #[Test]
    #[DataProvider('servers')]
    public function anAnonymousVisitorGetsTheTraceparentFieldAlone(string $server): void
    {
        $parent = self::createSpanContext();

        $response = $this->request($server, 'GET', '/', ['server-timing'], $parent);

        $this->assertSame(200, $response->getStatusCode());
        $lines = $response->getHeader('Server-Timing');
        $this->assertCount(1, $lines);
        $this->assertStringStartsWith(\sprintf('traceparent;desc="00-%s-', $parent->traceId->toString()), $lines[0]);
    }

    /**
     * The phase names of the response's second Server-Timing line, the first being the boot's traceparent field; each
     * entry a duration in milliseconds with two decimals.
     *
     * @return list<string>
     */
    private function getPhases(ResponseInterface $response): array
    {
        $lines = $response->getHeader('Server-Timing');
        $this->assertCount(2, $lines, 'two lines as sent: ' . \implode(' | ', $lines));
        $this->assertStringStartsWith('traceparent;desc="00-', $lines[0]);
        $this->assertStringNotContainsString('traceparent', $lines[1]);
        $names = [];
        foreach (\explode(', ', $lines[1]) as $entry) {
            $this->assertMatchesRegularExpression('/^[a-z.-]+;dur=\d+\.\d{2}$/', $entry);
            $names[] = \explode(';', $entry, 2)[0];
        }

        return $names;
    }
}
