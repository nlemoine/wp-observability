<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Spool;

use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Export\Otlp\Signal;
use n5s\WpObservability\Export\Otlp\TransportParams;
use n5s\WpObservability\Spool\SpoolTransport;
use n5s\WpObservability\Spool\SpoolTransportFactory;
use n5s\WpObservability\Tests\Support\ArraySpool;
use n5s\WpObservability\Tests\Support\RecordingSpool;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SpoolTransportFactoryTest extends TestCase
{
    /** @return iterable<string, array{Signal}> */
    public static function signals(): iterable
    {
        foreach (Signal::cases() as $signal) {
            yield $signal->value => [$signal];
        }
    }

    /**
     * The transport keeps each body under the signal given, whatever the endpoint, the headers, the compression and the
     * timeout: those are the drain's.
     */
    #[Test]
    #[DataProvider('signals')]
    public function theTransportPushesUnderTheSignalGivenWhateverTheRest(Signal $signal): void
    {
        $spool = new RecordingSpool(new ArraySpool(new TestClock(1_800_000_000_000_000_000)));
        $factory = new SpoolTransportFactory($spool);

        $first = $factory->create($signal, new TransportParams('http://collector.test:4318/v1/' . $signal->value, ['X-Key' => 'k'], true, 1));
        $second = $factory->create($signal, new TransportParams('not an endpoint', [], false, 10_000));
        $this->assertInstanceOf(SpoolTransport::class, $first);
        $this->assertNull($first->send('{"a":1}', 'application/json'));
        $this->assertNull($second->send('{"b":2}', 'application/json'));

        $this->assertSame(['push:' . $signal->value, 'push:' . $signal->value], $spool->calls);
    }
}
