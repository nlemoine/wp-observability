<?php

/**
 * Child process of the capture tests: boots the way wp-config.php does (or not at all, to compare), registers a stand-in
 * for core's fatal error handler (a shutdown function reading error_get_last(), registered after the boot as
 * wp-settings.php does), loads WordPress's hook API, then runs one case. Prints one JSON line on stdout per thing seen:
 * the package's log records ("record", printed when emitted) and spans ("span", those with an event or a status), what
 * the stand-in saw ("stand-in"), the bootstrap logger's lines ("log"), and the case's own lines. PHP prints its errors
 * on stderr and logs them to the error_log given with -d.
 *
 * Arguments: the Composer autoloader; "package" (boot, then the stand-in), "late" (the stand-in, then the boot) or
 * "none" (no boot); the case.
 */

declare(strict_types=1);

use Monolog\ErrorHandler as MonologErrorHandler;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Logger;
use n5s\WpObservability\Bootstrap;
use n5s\WpObservability\Logs\LogRecord;
use n5s\WpObservability\Logs\LogRecordProcessorInterface;
use n5s\WpObservability\Observability;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanEvent;
use n5s\WpObservability\Trace\SpanProcessorInterface;
use n5s\WpObservability\Trace\StatusCode;
use Psr\Log\AbstractLogger;
use Symfony\Component\ErrorHandler\ErrorHandler as SymfonyErrorHandler;

require $argv[1];
require __DIR__ . '/functions.php';
require __DIR__ . '/heap.php';

[, , $mode, $case] = $argv;

function wpobs_errors_print(array $line): void
{
    echo \json_encode($line, \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE), "\n";
}

function wpobs_errors_boot(): void
{
    $tracer = Bootstrap::fromEnvironment(static fn (string $name): ?string => null)
        ->withLogger(new class extends AbstractLogger {
            public function log(mixed $level, string|\Stringable $message, array $context = []): void
            {
                wpobs_errors_print(['event' => 'log', 'level' => $level, 'message' => (string) $message]);
            }
        })
        ->boot();
    if ($tracer === null) {
        exit(1);
    }
    $GLOBALS['wpobs_errors_tracer'] = $tracer;
    Observability::get()->addLogRecordProcessor(new class implements LogRecordProcessorInterface {
        public function onEmit(LogRecord $record): void
        {
            wpobs_errors_print([
                'event' => 'record',
                'severity' => $record->severity->value,
                'text' => $record->severityText,
                'body' => $record->body,
                'type' => $record->exception?->type,
                'frames' => \count($record->exception->frames ?? []),
                'attributes' => $record->attributes->toArray(),
                'span' => $record->spanId?->toString(),
                'serialized' => \serialize($record),
            ]);
        }

        public function forceFlush(): void
        {
        }
    });
    $tracer->addSpanProcessor(new class implements SpanProcessorInterface {
        public function onEnd(SpanData $span): void
        {
            if ($span->events === [] && $span->status->code === StatusCode::Unset && $span->parentSpanId !== null) {
                return;
            }
            wpobs_errors_print([
                'event' => 'span',
                'name' => $span->name,
                'id' => $span->spanId->toString(),
                'status' => $span->status->code->name,
                'description' => $span->status->description,
                'attributes' => $span->attributes->toArray(),
                'events' => \array_map(static fn (SpanEvent $event): array => [$event->exception?->type, $event->exception?->message, \count($event->exception->frames ?? [])], $span->events),
                'serialized' => \serialize($span),
            ]);
        }

        public function forceFlush(): void
        {
        }
    });
}

function wpobs_errors_stand_in(bool $isHeapFull): void
{
    \register_shutdown_function(static function () use ($isHeapFull): void {
        // Read from a global: a class to autoload would need memory an out-of-memory error leaves none of.
        $tracer = $GLOBALS['wpobs_errors_tracer'] ?? null;
        wpobs_errors_print([
            'event' => 'stand-in',
            'error' => \error_get_last(),
            // Whether the package's fatal read had run: it fails the root before the stand-in, unless the boot came late.
            'root' => $tracer !== null && !$tracer->hasEnded() ? $tracer->getRootSpan()->getStatus()->code->name : null,
        ]);
        // Registered now, it runs after every shutdown function registered so far, the package's final step included.
        \register_shutdown_function(static function (): void {
            wpobs_errors_print(['event' => 'last', 'memory_limit' => \ini_get('memory_limit')]);
        });
        // Core's handler may use whatever is left: the final step then starts with nothing free again.
        if ($isHeapFull) {
            wpobs_errors_fill_heap('final step');
        }
    });
}

if ($case === 'memory-full') {
    // First among the shutdown functions, after the out-of-memory error: the fatal read starts on a full heap.
    \register_shutdown_function(static function (): void {
        wpobs_errors_fill_heap('fatal read');
    });
}
if ($mode === 'package') {
    wpobs_errors_boot();
}
wpobs_errors_stand_in($case === 'memory-full');
if ($mode === 'late') {
    wpobs_errors_boot();
}
// What wp-settings.php loads after wp-config.php: the hook API, which turns the package's early callbacks into WP_Hook.
require \dirname(__DIR__, 3) . '/tmp/wordpress/wp-includes/plugin.php';

/** A site logger that prints what it gets (Monolog's records). */
function wpobs_errors_monolog(): Logger
{
    return new Logger('site', [new class extends AbstractProcessingHandler {
        protected function write(array|\Monolog\LogRecord $record): void
        {
            wpobs_errors_print(['event' => 'monolog', 'message' => (string) $record['message']]);
        }
    }]);
}

switch ($case) {
    case 'uncaught':
        \wpobs_errors_deep(2, static function (): never {
            throw new \RuntimeException('uncaught');
        }, 'argument');
        // no break: never reached.
    case 'owner-renders':
        \set_exception_handler(static function (\Throwable $throwable): void {
            wpobs_errors_print(['event' => 'owner', 'message' => $throwable->getMessage()]);
        });
        // The package registers again above the owner.
        \do_action('plugins_loaded');
        throw new \RuntimeException('rendered by the owner');
    case 'recorded':
        $exception = new \RuntimeException('recorded, then uncaught');
        Observability::get()->recordException($exception);
        throw $exception;
    case 'monolog':
        MonologErrorHandler::register(wpobs_errors_monolog());
        throw new \RuntimeException('under Monolog');
    case 'undefined-function':
        \wpobs_errors_undefined_function(); // @phpstan-ignore function.notFound (the case under test)
        break;
    case 'parse-error':
        require __DIR__ . '/parse-error.php';
        break;
    case 'compile-error':
        require __DIR__ . '/compile-error.php';
        break;
    case 'user-error':
        \trigger_error('a user error', \E_USER_ERROR);
        break;
    case 'timeout':
        \set_time_limit(1);
        // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedWhile -- burns CPU time until the timeout.
        while (true) {
        }
    case 'memory':
        $chunks = [];
        while (true) {
            $chunks[] = \str_repeat('x', 256 * 1024);
        }
    case 'memory-tight':
    case 'memory-full':
        if ($case === 'memory-full') {
            // The same heap at each run: a cycle collection at a varying point would leave it in another state.
            \gc_disable();
        }
        // Small allocations only, no array to grow: the heap is full to the last page when the limit is met.
        $list = null;
        while (true) {
            $list = [$list];
        }
    case 'owner-middle':
        SymfonyErrorHandler::register();
        \do_action('plugins_loaded');
        $values = [];
        echo $values['missing']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the warning under test.
        break;
    case 'owner-exits':
        // An exception handler that ends the request itself, as Monolog's does; the package registers again above it.
        \set_exception_handler(static function (\Throwable $throwable): never {
            wpobs_errors_print(['event' => 'owner', 'message' => $throwable->getMessage()]);
            exit(255);
        });
        \do_action('plugins_loaded');
        \register_shutdown_function(static function (): void {
            \trigger_error('raised at shutdown', \E_USER_WARNING);
        });
        throw new \RuntimeException('handed to an owner that exits');
    case 'owner-fatal':
        // Symfony's shutdown function hands the fatal error to the exception handlers as its FatalError.
        SymfonyErrorHandler::register();
        \do_action('plugins_loaded');
        require __DIR__ . '/compile-error.php';
        break;
    case 'pop-top':
        $previous = null;
        $previous = \set_error_handler(static function (mixed ...$arguments) use (&$previous): bool {
            wpobs_errors_print(['event' => 'link']);

            return \is_callable($previous) && $previous(...$arguments) !== false;
        });
        \do_action('plugins_loaded');
        // Query Monitor's teardown: the top popped blindly.
        \restore_error_handler();
        \restore_exception_handler();
        \do_action('init');
        $top = \set_error_handler(static fn (): bool => false);
        \restore_error_handler();
        wpobs_errors_print(['event' => 'top', 'closure' => $top instanceof \Closure && (new \ReflectionFunction($top))->getClosureScopeClass()?->getName() === \n5s\WpObservability\ErrorHandler\ErrorHandler::class]);
        \trigger_error('after the pop', \E_USER_WARNING);
        break;
    case 'temporary-handler':
        // A handler pushed for a moment, around a hook end where the package registers again, then popped blindly.
        \set_error_handler(static fn (): bool => true);
        \do_action('plugins_loaded');
        \restore_error_handler();
        \trigger_error('after the temporary handler', \E_USER_WARNING);
        break;
    case 'exit-later':
        \register_shutdown_function(static function (): never {
            exit(3);
        });
        \trigger_error('before an exit', \E_USER_WARNING);
        break;
    case 'fatal-later':
        \register_shutdown_function(static function (): void {
            \wpobs_errors_undefined_in_shutdown(); // @phpstan-ignore function.notFound (the case under test)
        });
        \trigger_error('before a fatal', \E_USER_WARNING);
        break;
    case 'uncaught-later':
        \register_shutdown_function(static function (): never {
            throw new \LogicException('thrown by a shutdown function');
        });
        \trigger_error('before an uncaught exception', \E_USER_WARNING);
        break;
    case 'arguments':
        \wpobs_errors_deep(3, static function (string $secret): void {
            \trigger_error('a warning down the stack', \E_USER_WARNING);
            throw new \RuntimeException('uncaught down the stack');
        }, 'p4ssw0rd-secret');
        break;
    case 'settings':
        wpobs_errors_print(['event' => 'settings', 'display_errors' => \ini_get('display_errors'), 'log_errors' => \ini_get('log_errors'), 'error_log' => \ini_get('error_log'), 'error_reporting' => \error_reporting()]);
        \trigger_error('a warning', \E_USER_WARNING);
        break;
    case 'warning':
        \trigger_error('a warning', \E_USER_WARNING);
        break;
    case 'warning-at-phase-end':
        // A processor of the site that raises a warning when the phase still open is closed by the final step.
        $GLOBALS['wpobs_errors_tracer']->addSpanProcessor(new class implements SpanProcessorInterface {
            public function onEnd(SpanData $span): void
            {
                if ($span->name === 'wp.plugins') {
                    \trigger_error('raised while the phase ends', \E_USER_WARNING);
                }
            }

            public function forceFlush(): void
            {
            }
        });
        // What wp-settings.php sets and fires: the phase chain moves past wp.bootstrap, and wp.plugins stays open for
        // the final step to close, the shutdown action never firing.
        $GLOBALS['timestart'] = \microtime(true);
        \do_action('muplugins_loaded');
        break;
}
