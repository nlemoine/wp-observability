<?php

declare(strict_types=1);

namespace n5s\WpObservability\Transaction;

/**
 * Names the root span after the request, at the end of the request. Implementations are idempotent and
 * do nothing when the request's final context is not theirs, so at most one of them acts: the context
 * names the request, never the last writer. One exception, explicit: Observability, the last namer
 * ShutdownHandler::handleShutdown() calls, applies the name the site's code gave setTransactionName(), whatever the
 * context, and does nothing until it was given one.
 */
interface TransactionNamerInterface
{
    public function nameTransaction(): void;
}
