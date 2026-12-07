<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Support;

use n5s\WpObservability\Export\Otlp\Signal;
use n5s\WpObservability\Export\Otlp\TransportParams;
use n5s\WpObservability\Tests\Support\RecordingTransport;
use n5s\WpObservability\Tests\Support\RecordingTransportFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RecordingTransportFactoryTest extends TestCase
{
    #[Test]
    public function everyCreateIsRecordedInOrderWithItsArguments(): void
    {
        $factory = new RecordingTransportFactory();

        $factory->create(Signal::Logs, new TransportParams('http://a.test/v1/logs', ['X-Key' => 'k'], true, 1));
        $factory->create(Signal::Traces, new TransportParams('http://b.test/v1/traces', [], false, 10_000));

        $this->assertSame([
            ['signal' => Signal::Logs, 'endpoint' => 'http://a.test/v1/logs', 'headers' => ['X-Key' => 'k'], 'compression' => true, 'timeout' => 1],
            ['signal' => Signal::Traces, 'endpoint' => 'http://b.test/v1/traces', 'headers' => [], 'compression' => false, 'timeout' => 10_000],
        ], $factory->created);
    }

    #[Test]
    public function eachCreateHandsBackANewRecordingTransportItKeeps(): void
    {
        $factory = new RecordingTransportFactory();

        $first = $factory->create(Signal::Traces, new TransportParams('http://a.test', [], false, 1));
        $second = $factory->create(Signal::Traces, new TransportParams('http://a.test', [], false, 1));

        $this->assertInstanceOf(RecordingTransport::class, $first);
        $this->assertNotSame($first, $second);
        $this->assertSame([$first, $second], $factory->transports);
        $this->assertNull($first->send('{}', 'application/json'), 'it sends nowhere');
        $this->assertSame([['{}', 'application/json']], $factory->transports[0]->sent);
    }
}
