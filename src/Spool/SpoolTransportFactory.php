<?php

declare(strict_types=1);

namespace n5s\WpObservability\Spool;

use n5s\WpObservability\Export\Otlp\Signal;
use n5s\WpObservability\Export\Otlp\TransportFactoryInterface;
use n5s\WpObservability\Export\Otlp\TransportInterface;
use n5s\WpObservability\Export\Otlp\TransportParams;

/**
 * The factory of the transports of a request that spools: its transport reads the signal alone, under which the spool
 * keeps the entry. The settings are the drain's, which sends later.
 */
final readonly class SpoolTransportFactory implements TransportFactoryInterface
{
    public function __construct(private SpoolInterface $spool)
    {
    }

    public function create(Signal $signal, TransportParams $params): TransportInterface
    {
        return new SpoolTransport($this->spool, $signal);
    }
}
