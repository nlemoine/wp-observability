<?php

declare(strict_types=1);

namespace n5s\WpObservability\Propagation;

use n5s\WpObservability\Trace\SpanContext;
use n5s\WpObservability\Trace\TraceState;

/**
 * The W3C Trace Context propagator, OTEL_PROPAGATORS' tracecontext: writes a context into a carrier and reads one back,
 * after the OTel API's TraceContextPropagator (its constants and method names). The carrier is a map of lowercase field
 * names, the headers of a request or the environment of a child process, mapped to and from it by the caller: no getter
 * or setter objects. Pure.
 */
final class TraceContextPropagator
{
    public const string TRACEPARENT = 'traceparent';

    public const string TRACESTATE = 'tracestate';

    /** The fields inject() may write: a caller reusing a carrier removes them first (the specification's fields()). */
    public const array FIELDS = [self::TRACEPARENT, self::TRACESTATE];

    /**
     * Writes traceparent, and tracestate when the context carries one; leaves every other field, and an existing
     * tracestate of a context that has none, as they are.
     *
     * @param array<string, string> $carrier
     */
    public function inject(array &$carrier, SpanContext $context): void
    {
        $carrier[self::TRACEPARENT] = $context->toTraceparent();
        if ($context->traceState instanceof TraceState) {
            $carrier[self::TRACESTATE] = $context->traceState->toString();
        }
    }

    /**
     * The context the carrier's traceparent names, with its tracestate when that parses; null without a usable
     * traceparent, whatever tracestate says (W3C §4.2). An invalid tracestate is dropped alone and never costs the
     * traceparent (W3C §3.3). Never throws: an unusable value is no parent.
     *
     * @param array<mixed> $carrier
     */
    public function extract(array $carrier): ?SpanContext
    {
        $traceparent = $carrier[self::TRACEPARENT] ?? null;
        $context = \is_string($traceparent) ? SpanContext::fromTraceparent($traceparent) : null;
        if (!$context instanceof SpanContext) {
            return null;
        }
        $tracestate = $carrier[self::TRACESTATE] ?? null;

        return new SpanContext($context->traceId, $context->spanId, $context->sampled, \is_string($tracestate) ? TraceState::fromString($tracestate) : null);
    }
}
