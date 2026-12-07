<?php

declare(strict_types=1);

namespace n5s\WpObservability\Spool;

use n5s\WpObservability\Exception\RuntimeException;
use n5s\WpObservability\Exception\TransportException;
use n5s\WpObservability\Export\Otlp\Signal;
use n5s\WpObservability\Export\Otlp\TransportInterface;

/**
 * The transport of a request that spools: each export request, the serialized OTLP/JSON body its exporter built, is
 * kept in the spool under its signal instead of being sent, after the OTel PHP SDK's StreamTransport, which writes the
 * body to a stream. Nothing leaves the host, so there is no answer to read: null, which the exporters take for a full
 * success.
 */
final readonly class SpoolTransport implements TransportInterface
{
    private const string CONTENT_TYPE = 'application/json';

    public function __construct(
        private SpoolInterface $spool,
        private Signal $signal,
    ) {
    }

    /**
     * A spool that cannot take the entry gives a TransportException that may pass (a full disk, a Redis that is down
     * or full): the exporter counts the rest of its flush with it, as for an endpoint that is down. Its message says why,
     * never the entry.
     *
     * @throws TransportException
     */
    public function send(string $payload, string $contentType): ?string
    {
        if ($contentType !== self::CONTENT_TYPE) {
            throw new TransportException(\sprintf('the spool keeps OTLP/JSON only, %s given.', $contentType));
        }
        try {
            $this->spool->push($this->signal, $payload);
        } catch (RuntimeException $exception) {
            throw new TransportException(\sprintf('the spool did not take the entry: %s', $exception->getMessage()), true);
        }

        return null;
    }
}
