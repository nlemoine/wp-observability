<?php

declare(strict_types=1);

namespace n5s\WpObservability\Trace;

use n5s\WpObservability\Exception\InvalidArgumentException;

/**
 * A W3C trace context, read from an incoming traceparent value or rendered as an outgoing one (OTel's
 * SpanContext: trace id, span id, sampled flag, and the tracestate that travels with them). Tolerant:
 * anything unusable yields null, never an exception, because the header comes from the network.
 * Uppercase hex is accepted on purpose (W3C requires lowercase, real senders do not always comply) and
 * normalised by the id types.
 */
final readonly class SpanContext
{
    private const string PATTERN = '/^([0-9a-f]{2})-([0-9a-f]{32})-([0-9a-f]{16})-([0-9a-f]{2})(-.*)?\z/i';

    /** @param ?TraceState $traceState the vendors' entries carried with the context, null when there are none */
    public function __construct(
        public TraceId $traceId,
        public SpanId $spanId,
        public bool $sampled,
        public ?TraceState $traceState = null,
    ) {
    }

    /** A context without trace state: traceparent alone carries none (TraceContextPropagator::extract() adds it). */
    public static function fromTraceparent(string $header): ?self
    {
        $header = \trim($header);
        if (\preg_match(self::PATTERN, $header, $matches) !== 1) {
            return null;
        }
        $version = \strtolower($matches[1]);
        if ($version === 'ff') {
            return null;
        }
        if ($version === '00' && isset($matches[5])) {
            return null;
        }

        try {
            $traceId = TraceId::fromString($matches[2]);
            $spanId = SpanId::fromString($matches[3]);
        } catch (InvalidArgumentException) {
            return null;
        }

        return new self($traceId, $spanId, (\hexdec($matches[4]) & 0x01) === 0x01);
    }

    /**
     * The W3C traceparent value of this context, version 00, trace flags 01 or 00: the inverse of fromTraceparent().
     */
    public function toTraceparent(): string
    {
        return \sprintf('00-%s-%s-%s', $this->traceId->toString(), $this->spanId->toString(), $this->sampled ? '01' : '00');
    }
}
