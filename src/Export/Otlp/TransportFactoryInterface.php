<?php

declare(strict_types=1);

namespace n5s\WpObservability\Export\Otlp;

/**
 * Builds the transport of one signal: what every transport of one sender shares stays in the factory (for the sending
 * one its budget and its retries), the signal's settings are given at each call. After the OTel PHP SDK's TransportFactoryInterface::create(),
 * without a content type, which this package's transports take at each send(), with the signal first, which the spool
 * keeps its entries by, and the settings as one value, as the FriendsOfOpenTelemetry bundle's factory takes them.
 */
interface TransportFactoryInterface
{
    public function create(Signal $signal, TransportParams $params): TransportInterface;
}
