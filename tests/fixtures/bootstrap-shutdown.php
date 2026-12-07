<?php

/**
 * Child process of BootstrapShutdownTest: boots the way wp-config.php does, registers a "plugin"
 * shutdown function after the boot, sets the response status and lets PHP shut down. Every step,
 * and every log record, prints one JSON line on stdout.
 *
 * Arguments: the Composer autoloader, the response status, "1" or "0" for withFastcgiFinishRequest(),
 * "1" when the integrator ends the root span directly before the request ends, the server the
 * finish-request functions stand for: "fpm" (fastcgi_finish_request()), "litespeed"
 * (litespeed_finish_request() only) or "none", optionally "1" to add, before the printing
 * processor, one that throws from onEnd() and forceFlush(), and optionally a seventh argument, a key
 * of $contexts below ("rest", "cron", "ajax", "admin", "admin-post", "xmlrpc", "login" or
 * "login-unknown-action"), to make the child that kind of request ("" for none), and optionally "1" to
 * set WordPress's $timestart after the boot, as timer_start() does, so that the phase chain exists; the
 * shutdown action never fires, as on a page-cache hit, and each onEnd line also carries the span's start, end and
 * ids; and optionally "1" to make that a page-cache hit: WordPress applies enable_loading_advanced_cache_dropin,
 * with WP_CONTENT_DIR holding an advanced-cache.php (tests/fixtures/wp-content), which sends the page and exits; and
 * optionally "1" to boot withTransactionNameMeta() and print a head before the end of the request: the emitter's
 * admin_print_scripts and wp_print_scripts callbacks run, and what they print is one "head" line; "2" does the same,
 * then sets the name account.sign-in through Observability, as a template would while the page renders.
 */

declare(strict_types=1);

use n5s\WpObservability\Bootstrap;
use n5s\WpObservability\Observability;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanProcessorInterface;
use Psr\Log\AbstractLogger;

require $argv[1];

// A non-template request, set up before the boot: the constant its entry script defines before wp-load.php,
// the script name or the URI the server gives, the action parameter; always a POST. The namers' guards keep
// the child free of WordPress: the rest, cron, ajax, admin, xmlrpc and login namers act without it, one case
// each, and together prove that handleShutdown() calls each of these namers; admin-post and an unknown login action
// reach the guards in front of WordPress functions.
$contexts = [
    'cron' => ['constant' => 'DOING_CRON'],
    'ajax' => ['constant' => 'DOING_AJAX'],
    'admin' => ['constant' => 'WP_ADMIN'],
    'admin-post' => ['constant' => 'WP_ADMIN', 'script' => '/wp-admin/admin-post.php', 'action' => 'wpo_save'],
    'xmlrpc' => ['constant' => 'XMLRPC_REQUEST'],
    'login' => ['script' => '/wp-login.php'],
    'login-unknown-action' => ['script' => '/wp-login.php', 'action' => 'wpo_custom'],
    'rest' => ['uri' => '/wp-json/wp/v2/types'],
];
$context = $contexts[$argv[7] ?? ''] ?? null;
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
    if (isset($context['action'])) {
        $_REQUEST['action'] = $context['action'];
    }
    $_SERVER['REQUEST_METHOD'] = 'POST';
}

// The CLI has neither function: declare the one PHP-FPM or LiteSpeed would provide.
if ($argv[5] === 'fpm') {
    function fastcgi_finish_request(): bool
    {
        echo \json_encode(['event' => 'fastcgi_finish_request']), "\n";

        return true;
    }
} elseif ($argv[5] === 'litespeed') {
    function litespeed_finish_request(): bool
    {
        echo \json_encode(['event' => 'litespeed_finish_request']), "\n";

        return true;
    }
}

$tracer = Bootstrap::fromEnvironment(static fn (string $name): ?string => null)
    ->withLogger(new class extends AbstractLogger {
        /** @param array<mixed> $context */
        public function log(mixed $level, string|\Stringable $message, array $context = []): void
        {
            echo \json_encode(['event' => 'log', 'level' => $level, 'message' => (string) $message]), "\n";
        }
    })
    ->withFastcgiFinishRequest($argv[3] === '1')
    ->withTransactionNameMeta(($argv[10] ?? '0') !== '0')
    ->boot();
if ($tracer === null) {
    exit(1);
}

if (($argv[6] ?? '0') === '1') {
    $tracer->addSpanProcessor(new class implements SpanProcessorInterface {
        public function onEnd(SpanData $span): void
        {
            throw new \RuntimeException('onEnd failure');
        }

        public function forceFlush(): void
        {
            throw new \RuntimeException('forceFlush failure');
        }
    });
}

$chain = ($argv[8] ?? '0') === '1';
$tracer->addSpanProcessor(new class ($chain) implements SpanProcessorInterface {
    public function __construct(private readonly bool $chain)
    {
    }

    public function onEnd(SpanData $span): void
    {
        $line = [
            'event' => 'onEnd',
            'name' => $span->name,
            'status_code' => $span->attributes->get('http.response.status_code'),
            'status' => $span->status->code->name,
        ];
        // The phase chain case also prints the span's bounds.
        if ($this->chain) {
            $line += ['start' => $span->startEpochNanos, 'end' => $span->endEpochNanos, 'span_id' => $span->spanId->toString(), 'parent_span_id' => $span->parentSpanId?->toString()];
        }
        echo \json_encode($line), "\n";
    }

    public function forceFlush(): void
    {
        echo \json_encode(['event' => 'forceFlush']), "\n";
    }
});

\register_shutdown_function(static function (): void {
    echo \json_encode(['event' => 'plugin-shutdown']), "\n";
});

if ($chain) {
    $GLOBALS['timestart'] = \microtime(true);
}

// apply_filters() without WordPress; a *Last() arming removes itself through remove_filter() once it has armed.
require __DIR__ . '/hooks.php';

if (($argv[9] ?? '0') === '1') {
    \define('WP_CONTENT_DIR', __DIR__ . '/wp-content');
    wpobs_apply_filters('enable_loading_advanced_cache_dropin', true);
}

\http_response_code((int) $argv[2]);

// After the status: the head is output.
if (($argv[10] ?? '0') !== '0') {
    \ob_start();
    foreach (['admin_print_scripts', 'wp_print_scripts'] as $hook) {
        foreach ($GLOBALS['wp_filter'][$hook][\PHP_INT_MIN] ?? [] as $callback) {
            $callback['function']();
        }
    }
    echo \json_encode(['event' => 'head', 'html' => \ob_get_clean()]), "\n";
    if ($argv[10] === '2') {
        Observability::get()->setTransactionName('account.sign-in');
    }
}

if ($argv[4] === '1') {
    $tracer->getRootSpan()->end();
}
