<?php

declare(strict_types=1);

namespace n5s\WpObservability\Export\Otlp;

use n5s\WpObservability\Clock\ClockInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * The factory of the transports that send: the client, its PSR-17 factories, the clock, the budget and the retries
 * every transport of one sender shares, the request's (whose retries depend on whether a visitor waits,
 * ExporterOptions::maxRetries()) or the drain's. After the OTel PHP SDK's PsrTransportFactory.
 */
final readonly class PsrTransportFactory implements TransportFactoryInterface
{
    /** @param int $maxRetries retries after the first attempt, for every transport it builds */
    public function __construct(
        private ClientInterface $client,
        private RequestFactoryInterface $requestFactory,
        private StreamFactoryInterface $streamFactory,
        private ClockInterface $clock,
        private Deadline $deadline,
        private int $maxRetries,
    ) {
    }

    public function create(Signal $signal, TransportParams $params): TransportInterface
    {
        return new PsrTransport($this->client, $this->requestFactory, $this->streamFactory, $params->endpoint, $this->clock, $this->deadline, $params->timeout, $params->headers, $params->compression, maxRetries: $this->maxRetries);
    }
}
