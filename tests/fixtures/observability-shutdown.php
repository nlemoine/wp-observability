<?php

/**
 * Child process of ObservabilityShutdownTest: boots the way wp-config.php does, with the phase chain on ($timestart set
 * after the boot, as timer_start() does), then runs one scenario of Observability::trace() and lets PHP shut down. Every
 * span delivered, every log record and every step prints one JSON line on stdout.
 *
 * Arguments: the Composer autoloader; the scenario ("exit", "nested", "work", "by-hand", "during", "after-finish",
 * "named", "page-cache", "failing-end"); "1" to fire the shutdown action from a shutdown function, as WordPress's
 * shutdown_action_hook() does, or "0" for a request that exits before WordPress registers it; "1" for a trace nobody
 * receives (OTEL_TRACES_SAMPLER=always_off); optionally a context, set up before the boot as its entry script would
 * ("rest", "cron", "ajax", "admin", "xmlrpc", "login"), so that a built-in namer acts at the end.
 */

declare(strict_types=1);

use n5s\WpObservability\Bootstrap;
use n5s\WpObservability\Observability;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanProcessorInterface;
use Psr\Log\AbstractLogger;

require $argv[1];
// The hook runner, and the remove_filter() a *Last() arming calls once it has armed.
require __DIR__ . '/hooks.php';

[, , $scenario, $action, $unsampled] = $argv;

// The namers' guards keep the child free of WordPress: each of these acts without it (see bootstrap-shutdown.php).
$contexts = [
    'cron' => ['constant' => 'DOING_CRON'],
    'ajax' => ['constant' => 'DOING_AJAX'],
    'admin' => ['constant' => 'WP_ADMIN'],
    'xmlrpc' => ['constant' => 'XMLRPC_REQUEST'],
    'login' => ['script' => '/wp-login.php'],
    'rest' => ['uri' => '/wp-json/wp/v2/types'],
];
$context = $contexts[$argv[5] ?? ''] ?? null;
if ($context !== null) {
    if (isset($context['constant'])) {
        \define($context['constant'], true);
    }
    if (isset($context['script'])) {
        $_SERVER['SCRIPT_NAME'] = $context['script'];
    }
    if (isset($context['uri'])) {
        $_SERVER['REQUEST_URI'] = $context['uri'];
    }
    $_SERVER['REQUEST_METHOD'] = 'POST';
}


function wpobs_print(array $line): void
{
    echo \json_encode($line), "\n";
}

$tracer = Bootstrap::fromEnvironment(static fn (string $name): ?string => $name === 'OTEL_TRACES_SAMPLER' && $unsampled === '1' ? 'always_off' : null)
    ->withLogger(new class extends AbstractLogger {
        /** @param array<mixed> $context */
        public function log(mixed $level, string|\Stringable $message, array $context = []): void
        {
            wpobs_print(['event' => 'log', 'level' => $level, 'message' => (string) $message]);
        }
    })
    ->withFastcgiFinishRequest(false)
    ->boot();
if ($tracer === null) {
    exit(1);
}
if ($scenario === 'failing-end') {
    // Ahead of the printing processor: refuses the span the cut call adopts at the end.
    $tracer->addSpanProcessor(new class implements SpanProcessorInterface {
        public function onEnd(SpanData $span): void
        {
            if ($span->name === 'inner') {
                throw new \RuntimeException('inner failure');
            }
        }

        public function forceFlush(): void
        {
        }
    });
}
$tracer->addSpanProcessor(new class implements SpanProcessorInterface {
    public function onEnd(SpanData $span): void
    {
        wpobs_print(['event' => 'onEnd', 'name' => $span->name, 'start' => $span->startEpochNanos, 'end' => $span->endEpochNanos, 'span_id' => $span->spanId->toString(), 'parent_span_id' => $span->parentSpanId?->toString(), 'route' => $span->attributes->get('http.route')]);
    }

    public function forceFlush(): void
    {
        wpobs_print(['event' => 'forceFlush']);
    }
});
$GLOBALS['timestart'] = \microtime(true);

if ($action === '1') {
    \register_shutdown_function(static function (): void {
        wpobs_print(['event' => 'shutdown-action']);
        wpobs_do_action('shutdown', null);
    });
}

$observability = Observability::get();
switch ($scenario) {
    case 'exit':
        $observability->trace('outer', static function (): never {
            exit(0);
        });
    case 'nested':
        $observability->trace('outer', static function () use ($observability): never {
            $observability->trace('inner', static function (): never {
                exit(0);
            });
        });
    case 'work':
        // A live work span the call starts in, left open by the exit, as a REST dispatch would be.
        $tracer->startSpan('wp.rest.dispatch');
        $observability->trace('outer', static function (): never {
            exit(0);
        });
    case 'by-hand':
        // The callback fires the shutdown action itself, then returns: the call is cut at the action.
        $observability->trace('outer', static function (): void {
            wpobs_do_action('shutdown', null);
            wpobs_print(['event' => 'callback-returned']);
        });
        break;
    case 'during':
        // A call made from a callback of the shutdown action, which returns.
        $GLOBALS['wp_filter']['shutdown'][10][] = ['function' => static function () use ($observability): void {
            $observability->trace('during', static fn (): null => null);
        }, 'accepted_args' => 0];
        break;
    case 'named':
        // A built-in namer acts at the end; the name the site set wins.
        $observability->setTransactionName('x', '/x');
        break;
    case 'page-cache':
        // advanced-cache.php serves the page from a trace() call and exits.
        \define('WP_CONTENT_DIR', __DIR__ . '/wp-content');
        wpobs_apply_filters('enable_loading_advanced_cache_dropin', true);
        $observability->trace('cached-page', static function (): never {
            exit(0);
        });
    case 'failing-end':
        // The cut call adopts a span waiting under the root, which a processor refuses: its record fails in handleShutdown().
        $observability->trace('outer', static function () use ($tracer, $observability): never {
            $start = $observability->getClock()->now();
            $tracer->recordSpan('inner', $start, $observability->getClock()->now());
            exit(0);
        });
    case 'after-finish':
        // Registered from a shutdown function: it runs after the package's final step.
        \register_shutdown_function(static function () use ($observability): void {
            \register_shutdown_function(static function () use ($observability): void {
                $observability->trace('late', static function (): void {
                    wpobs_print(['event' => 'late-callback']);
                });
            });
        });
        break;
}
