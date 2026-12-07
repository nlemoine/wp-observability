<?php

/**
 * Code outside the package's namespace, so that its frames are kept as a site's would be: the tests' own classes are
 * in that namespace, and the frames above an error that belong to it are cut with the handler's.
 */

declare(strict_types=1);

/** Calls $callback($argument) $depth frames down: a stack whose every frame holds the argument. */
function wpobs_errors_deep(int $depth, callable $callback, string $argument): void
{
    if ($depth === 0) {
        $callback($argument);

        return;
    }
    wpobs_errors_deep($depth - 1, $callback, $argument);
}

/** An owner's error handler, as Symfony's and Whoops' are: every error becomes an ErrorException. */
function wpobs_errors_owner(int $level, string $message, string $file, int $line): never
{
    throw new \ErrorException('Warning: ' . $message, 0, $level, $file, $line);
}
