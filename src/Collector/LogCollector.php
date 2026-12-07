<?php

declare(strict_types=1);

namespace n5s\WpObservability\Collector;

use n5s\WpObservability\Hook\HooksInterface;
use n5s\WpObservability\Logs\PsrLogger;
use n5s\WpObservability\Logs\Severity;
use n5s\WpObservability\Trace\Tracer;

/**
 * The PSR-3 logger as an action, for code that cannot depend on the package:
 * do_action('wp_observability/log', $level, $message, $context) is one PsrLogger::log() call, with its minimum level,
 * guards and bounds, under the package's scope. Without the package the action has no listener. Read first on the
 * action, as the stopwatch reads its stop. The arguments of an action are untyped, and a plugin's mistake must not fill
 * the site's log: a level that is not a string naming one of PSR-3's eight (a Stringable is not read), or a message
 * that is neither a string nor a Stringable, makes the call do nothing, without a log and without a throw; a context
 * that is not an array counts as none. After Query
 * Monitor's qm/log, which throws for an unknown level where this does nothing.
 */
final readonly class LogCollector implements CollectorInterface
{
    public function __construct(
        private HooksInterface $hooks,
        private PsrLogger $logger,
    ) {
    }

    public function register(Tracer $tracer): void
    {
        $this->hooks->addAction('wp_observability/log', function (mixed $level = null, mixed $message = null, mixed $context = []): void {
            $this->log($level, $message, $context);
        }, \PHP_INT_MIN, 3);
    }

    private function log(mixed $level, mixed $message, mixed $context): void
    {
        // A string alone, as the Monolog handler reads a level name: a Stringable's __toString() would be the site's
        // code, run before any guard.
        if (!\is_string($level) || !Severity::tryFromPsr3($level) instanceof Severity || !\is_string($message) && !$message instanceof \Stringable) {
            return;
        }
        $this->logger->log($level, $message, \is_array($context) ? $context : []);
    }
}
