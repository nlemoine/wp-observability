<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Support;

use OpenTelemetry\API\Behavior\Internal\Logging;
use OpenTelemetry\API\LoggerHolder;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextStorageScopeInterface;

/**
 * What the OpenTelemetry bridge writes into the API's static state, process-wide: the scopes attached to OTel's
 * context storage, the logger of LoggerHolder and the log writer the API memoizes from it. A test that installs the
 * bridge, or calls the API, resets the three afterwards: the order is random, and Infection runs subsets of the suite.
 * After Symfony's ResetInterface::reset() and the API's own Logging::reset().
 */
final class OpenTelemetryState
{
    public static function reset(): void
    {
        $storage = Context::storage();
        // The storage's public API only: detaching each scope from the top empties it, whichever version is installed.
        for ($scope = $storage->scope(); $scope instanceof ContextStorageScopeInterface; $scope = $storage->scope()) {
            $scope->detach();
        }
        LoggerHolder::set(null);
        Logging::reset();
    }
}
