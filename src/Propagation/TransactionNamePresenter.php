<?php

declare(strict_types=1);

namespace n5s\WpObservability\Propagation;

use n5s\WpObservability\Trace\Tracer;

/**
 * <meta name="transaction-name" content="…">: the root span's name without its HTTP method, for the site's JavaScript
 * to name the browser's page load after the WordPress request (GET single.post gives single.post). After New Relic's
 * NREUM.info.transactionName, as an HTML meta name; the method dropped as Sentry's Next.js SDK names a page load
 * /route next to the server's GET /route, so the browser root never carries the server root's exact name.
 */
final readonly class TransactionNamePresenter implements MetaPresenterInterface
{
    /**
     * @param \Closure(): string $name the root's name, once the request is named: Bootstrap's closure runs the namers
     *                                 ShutdownHandler::handleShutdown() runs, in the same order, each contained, so the
     *                                 request is named at the head instead of at its end
     */
    public function __construct(
        private Tracer $tracer,
        private \Closure $name,
    ) {
    }

    /**
     * Nothing for a root that still has its provisional name, the method alone (before any namer could act), nor for an
     * empty name. The prefix is the one TransactionName::format() writes: the method, HTTP for the semconv placeholder
     * _OTHER. A name without it (one the site set) is kept as is. Escaped with htmlspecialchars(), not esc_attr(): the
     * adapter needs no WordPress function, and a name the site set can hold anything, invalid UTF-8 included. The charset is
     * given: htmlspecialchars() otherwise follows default_charset.
     */
    public function __toString(): string
    {
        $name = ($this->name)();
        $method = $this->tracer->getRootSpan()->getAttributes()->get('http.request.method');
        if (\is_string($method)) {
            $verb = $method === '_OTHER' ? 'HTTP' : $method;
            // The method alone, with or without a trailing space, leaves an empty name.
            $name = \str_starts_with($name . ' ', $verb . ' ') ? \substr($name, \strlen($verb) + 1) : $name;
        }
        if ($name === '') {
            return '';
        }

        return \sprintf('<meta name="transaction-name" content="%s">', \htmlspecialchars($name, \ENT_QUOTES | \ENT_SUBSTITUTE | \ENT_HTML5, 'UTF-8'));
    }
}
