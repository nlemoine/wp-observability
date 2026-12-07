<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Support;

use n5s\WpObservability\Export\Otlp\Signal;
use n5s\WpObservability\Export\Otlp\TransportFactoryInterface;
use n5s\WpObservability\Export\Otlp\TransportInterface;
use n5s\WpObservability\Export\Otlp\TransportParams;

/**
 * Keeps the signal and the settings of every create(), in order, and hands back a RecordingTransport, which sends nowhere: the double
 * a test of what each transport is given reads, as the OTel PHP SDK tests its exporter factories with a transport
 * factory whose arguments it asserts.
 */
final class RecordingTransportFactory implements TransportFactoryInterface
{
    /**
     * @var list<array{signal: Signal, endpoint: string, headers: array<string, string>, compression: bool, timeout: int}>
     */
    public array $created = [];

    /** @var list<RecordingTransport> each transport handed back, in order */
    public array $transports = [];

    public function create(Signal $signal, TransportParams $params): TransportInterface
    {
        $this->created[] = ['signal' => $signal, 'endpoint' => $params->endpoint, 'headers' => $params->headers, 'compression' => $params->compression, 'timeout' => $params->timeout];
        $transport = new RecordingTransport();
        $this->transports[] = $transport;

        return $transport;
    }
}
