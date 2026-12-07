<?php

declare(strict_types=1);

use n5s\WpObservability\Observability;

// Code of a site calling the API, outside the package: trace() on line 11, recordSpan() on line 16.
return new class () {
    public function checkout(Observability $observability, callable $callback): mixed
    {
        return $observability->trace('checkout', $callback);
    }

    public function refund(Observability $observability, int $start, int $end): void
    {
        $observability->recordSpan('refund', $start, $end);
    }
};
