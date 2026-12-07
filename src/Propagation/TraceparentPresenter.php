<?php

declare(strict_types=1);

namespace n5s\WpObservability\Propagation;

use n5s\WpObservability\Trace\SpanContext;
use n5s\WpObservability\Trace\Tracer;

/**
 * <meta name="traceparent" content="…">: the root's context, the value the Server-Timing header carries, for the browser
 * SDKs that read the trace context from the document (OTel's document-load instrumentation). After wp-sentry's
 * render_trace_propagation_meta().
 */
final readonly class TraceparentPresenter implements MetaPresenterInterface
{
    public function __construct(private Tracer $tracer)
    {
    }

    /**
     * The root's ids even once an integrator ended the root span: they stay valid. Not escaped: the value is hex digits
     * and dashes by construction (TraceId and SpanId hold validated lowercase hex).
     */
    public function __toString(): string
    {
        $context = new SpanContext($this->tracer->getTraceId(), $this->tracer->getRootSpan()->getSpanId(), $this->tracer->isSampled());

        return \sprintf('<meta name="traceparent" content="%s">', $context->toTraceparent());
    }
}
