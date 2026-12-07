<?php

/**
 * Child process of the export tests: boots the way wp-config.php does, with an HTTP client that prints each request it
 * is sent instead of sending it (its path, its headers, its decoded body, the memory limit and the peak usage since the
 * previous request was printed, the fixture's own decoding left out) and answers 200, then runs one case. A stand-in for core's fatal error handler, registered after the boot,
 * prints what it reads; the finish-request function PHP-FPM would provide prints when it is called. Every line is a
 * JSON object on stdout; PHP prints its own errors on stderr.
 *
 * Arguments: the Composer autoloader; the case; a JSON object of options:
 *
 * - env: the variables the boot reads (OTEL_*, WP_ENVIRONMENT_TYPE);
 * - fail: "logs" for a client that answers 400 to the logs request, "all" for one that answers 400 to every request (a
 *   status the package never retries, so that no case waits), "throw" for one that throws a \RuntimeException at the
 *   logs request (no PSR-18 failure: never retried either);
 * - environment: a WP_ENVIRONMENT_TYPE constant defined after the boot;
 * - logger: "print" for a withErrorLogger() logger that prints what it gets, "forward" for one that hands it to
 *   Observability::getLogger();
 * - opentelemetry: true to boot withOpenTelemetry(), for the bridge's cases;
 * - length: the bytes of each string the span cases give, 2,000 when unset;
 * - calls: false to build what a span case or a nested-value case gives without giving it to the package: the request's
 *   own peak;
 * - delay: the milliseconds the finish-request function takes before it returns, as a slow client's response would;
 * - method: a REQUEST_METHOD set before the boot, which the CLI has none of: the root of a request served over HTTP,
 *   the one the metrics measure;
 * - resource: "throw" for an environment reader that throws when it reads WP_ENVIRONMENT_TYPE once a traces request
 *   was sent: the metrics' read of the resource, the last, so that the metric exporter loses its points without a
 *   failed request;
 * - instance: the value given to withServiceInstance(), not called when unset;
 * - http: one outgoing call through the WordPress HTTP API, its two hooks fired by hand over the arrays wp-hook-kit
 *   writes, as WP_Http::request() fires them: "request" before the case runs, "shutdown" from a shutdown function
 *   registered after the stand-in, so after the shutdown action and before the final step.
 *
 * - sql: true to boot withSqlQueriesSampleRate(1.0), so that an exported trace is drawn for its SQL spans;
 * - sql-metrics: true to boot withSqlQueriesMetrics();
 * - no-savequeries: true to define SAVEQUERIES as false before the boot, as a define() written above it in wp-config.php;
 * - queries: queries logged by hand before the case runs, over the arrays wp-hook-kit writes, as wp-settings.php and
 *   wpdb::log_query() fire their hooks: enable_loading_object_cache_dropin first, after which a "savequeries" line
 *   says whether SAVEQUERIES is defined and its value, then log_query_custom_data with core's five arguments, query i
 *   on the table wpobs_{i % 20}; 0 prints that line alone.
 *
 * fail also takes "metrics", for a client that answers 400 to the metrics request alone.
 *
 * spool: "print" to boot withSpool() on a spool that prints each entry it is given (a "push" line: its signal and the
 * decoded request), "throw" on one that refuses every entry with the package's RuntimeException, as a full disk does.
 *
 * A body sent with Content-Encoding: gzip is printed decoded, its size the bytes sent.
 *
 * channels: the values of the log channels to boot withLogChannels() with.
 *
 * wp-cli: true to define WP_CLI before the boot, as WP-CLI does before it evaluates wp-config.php: the root of a WP-CLI
 * run. exit: true for a stand-in that ends the run as core's handler does in a WP-CLI run, where WP-CLI replaces
 * wp_die() with WP_CLI::error(): an exit, for a level the handler handles, when nothing was sent to the output before
 * the stand-in ran or WP_ADMIN is true (is_admin() || !headers_sent()). output: true to echo a line before the case
 * runs. admin: true to define WP_ADMIN after the boot, as WP-CLI does for the commands of its admin context. handler:
 * false to boot withErrorHandler(false).
 */

declare(strict_types=1);

use n5s\WpObservability\Bootstrap;
use n5s\WpObservability\Exception\RuntimeException;
use n5s\WpObservability\Export\Otlp\Signal;
use n5s\WpObservability\Logs\Channel;
use n5s\WpObservability\Observability;
use n5s\WpObservability\Spool\Segment;
use n5s\WpObservability\Spool\SpoolInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\AbstractLogger;

require $argv[1];
require __DIR__ . '/functions.php';
require __DIR__ . '/../hooks.php';

$wpobs_case = $argv[2];
/** @var array{env?: array<string, string>, fail?: string, environment?: string, logger?: string, opentelemetry?: bool, length?: int, calls?: bool, delay?: int, method?: string, resource?: string, instance?: bool, http?: string, sql?: bool, sql-metrics?: bool, no-savequeries?: bool, queries?: int, spool?: string, channels?: list<string>, wp-cli?: bool, exit?: bool, output?: bool, admin?: bool, handler?: bool} $wpobs_options */
$wpobs_options = \json_decode($argv[3] ?? '{}', true, flags: \JSON_THROW_ON_ERROR);
$GLOBALS['wpobs_delay'] = $wpobs_options['delay'] ?? 0;
// Set by the client once a traces request was sent, when the case asks for a reader that throws then.
$GLOBALS['wpobs_traces_sent'] = false;
if (isset($wpobs_options['method'])) {
    $_SERVER['REQUEST_METHOD'] = $wpobs_options['method'];
}
if ($wpobs_options['wp-cli'] ?? false) {
    \define('WP_CLI', true);
}

function wpobs_export_print(array $line): void
{
    // Written to the stream, not echoed: the fixture's lines are not the script's output, so headers_sent() stays what
    // the case made it.
    \fwrite(\STDOUT, \json_encode($line, \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
}

// The CLI has no finish-request function: the one PHP-FPM would provide.
function fastcgi_finish_request(): bool
{
    wpobs_export_print(['event' => 'finish-request']);
    // The one real wait of the export tests, when a case asks for it: the time a response takes to leave.
    \usleep($GLOBALS['wpobs_delay'] * 1000);

    return true;
}

$wpobs_client = new class ($wpobs_options['fail'] ?? null) implements ClientInterface {
    public function __construct(private readonly ?string $fail)
    {
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $path = $request->getUri()->getPath();
        // The peak before the body is decoded, which costs the fixture several times the payload.
        $peak = \memory_get_peak_usage(true);
        $body = (string) $request->getBody();
        wpobs_export_print([
            'event' => 'request',
            'path' => $path,
            'headers' => $request->getHeaders(),
            'peak' => $peak,
            'size' => $request->getBody()->getSize(),
            'body' => \json_decode($request->getHeaderLine('Content-Encoding') === 'gzip' ? (string) \gzdecode($body) : $body, true),
            'memory_limit' => \ini_get('memory_limit'),
        ]);
        // What the fixture spent decoding and printing is not the request's: the next request's peak starts here, once
        // the chunks the decoding left in the allocator's cache are given back (a real peak never falls below them).
        \gc_mem_caches();
        \memory_reset_peak_usage();
        if ($this->fail === 'throw' && \str_ends_with($path, '/v1/logs')) {
            throw new \RuntimeException('the adapter failed');
        }
        if (\str_ends_with($path, '/v1/traces')) {
            $GLOBALS['wpobs_traces_sent'] = true;
        }
        if ($this->fail === 'all' || ($this->fail === 'logs' && \str_ends_with($path, '/v1/logs')) || ($this->fail === 'metrics' && \str_ends_with($path, '/v1/metrics'))) {
            return new Response(400);
        }

        return new Response(200);
    }
};

$wpobs_env = $wpobs_options['env'] ?? [];
$wpobs_throws = ($wpobs_options['resource'] ?? null) === 'throw';
$wpobs_bootstrap = Bootstrap::fromEnvironment(static function (string $name) use ($wpobs_env, $wpobs_throws): ?string {
    if ($wpobs_throws && $name === 'WP_ENVIRONMENT_TYPE' && $GLOBALS['wpobs_traces_sent'] === true) {
        throw new \RuntimeException('the reader failed');
    }

    return $wpobs_env[$name] ?? null;
})
    ->withHttpClient($wpobs_client, new Psr17Factory(), new Psr17Factory())
    ->withLogger(new class extends AbstractLogger {
        /** @param array<mixed> $context */
        public function log(mixed $level, string|\Stringable $message, array $context = []): void
        {
            wpobs_export_print(['event' => 'log', 'level' => $level, 'message' => (string) $message]);
        }
    });
if (($wpobs_options['logger'] ?? null) === 'print') {
    $wpobs_bootstrap->withErrorLogger(new class extends AbstractLogger {
        /** @param array<mixed> $context */
        public function log(mixed $level, string|\Stringable $message, array $context = []): void
        {
            wpobs_export_print(['event' => 'site-logger', 'level' => $level, 'message' => (string) $message]);
        }
    });
}
if (($wpobs_options['logger'] ?? null) === 'forward') {
    $wpobs_bootstrap->withErrorLogger(new class extends AbstractLogger {
        /** @param array<mixed> $context */
        public function log(mixed $level, string|\Stringable $message, array $context = []): void
        {
            wpobs_export_print(['event' => 'site-logger', 'level' => $level, 'message' => (string) $message]);
            Observability::get()->getLogger()->log($level, $message, $context);
        }
    });
}
if ($wpobs_options['opentelemetry'] ?? false) {
    $wpobs_bootstrap->withOpenTelemetry();
}
if (isset($wpobs_options['instance'])) {
    $wpobs_bootstrap->withServiceInstance($wpobs_options['instance']);
}
if ($wpobs_options['sql'] ?? false) {
    $wpobs_bootstrap->withSqlQueriesSampleRate(1.0);
}
if ($wpobs_options['sql-metrics'] ?? false) {
    $wpobs_bootstrap->withSqlQueriesMetrics();
}
if (isset($wpobs_options['spool'])) {
    $wpobs_bootstrap->withSpool(new class ($wpobs_options['spool'] === 'throw') implements SpoolInterface {
        public function __construct(private readonly bool $throws)
        {
        }

        public function push(Signal $signal, string $payload): void
        {
            if ($this->throws) {
                throw new RuntimeException('Cannot write /spool/' . $signal->value . '.jsonl: No space left on device');
            }
            wpobs_export_print(['event' => 'push', 'signal' => $signal->value, 'size' => \strlen($payload), 'body' => \json_decode($payload, true)]);
        }

        public function acquire(): bool
        {
            return false;
        }

        public function release(): void
        {
        }

        public function getSegments(Signal $signal): iterable
        {
            return [];
        }

        public function delete(Segment $segment): void
        {
        }

        public function requeue(Segment $segment, iterable $payloads): void
        {
        }
    });
}
if ($wpobs_options['no-savequeries'] ?? false) {
    \define('SAVEQUERIES', false);
}
if (isset($wpobs_options['channels'])) {
    $wpobs_bootstrap->withLogChannels(...\array_map(Channel::from(...), $wpobs_options['channels']));
}
if (($wpobs_options['handler'] ?? true) === false) {
    $wpobs_bootstrap->withErrorHandler(false);
}
if ($wpobs_bootstrap->boot() === null) {
    exit(1);
}
if (isset($wpobs_options['environment'])) {
    \define('WP_ENVIRONMENT_TYPE', $wpobs_options['environment']);
}

$wpobs_exits = $wpobs_options['exit'] ?? false;
\register_shutdown_function(static function () use ($wpobs_exits): void {
    $type = \error_get_last()['type'] ?? null;
    // Read before the stand-in's own line: core's handler displays, and under WP-CLI exits, only then.
    $displays = !\headers_sent() || (\defined('WP_ADMIN') && \constant('WP_ADMIN') === true);
    wpobs_export_print(['event' => 'stand-in', 'type' => $type]);
    // The levels WP_Fatal_Error_Handler::should_handle_error() takes.
    if ($wpobs_exits && $displays && \in_array($type, [\E_ERROR, \E_PARSE, \E_USER_ERROR, \E_COMPILE_ERROR, \E_RECOVERABLE_ERROR], true)) {
        exit(1);
    }
});
if ($wpobs_options['admin'] ?? false) {
    \define('WP_ADMIN', true);
}
if ($wpobs_options['output'] ?? false) {
    echo \json_encode(['event' => 'output']), "\n";
}

/** One outgoing call: pre_http_request with its three arguments, then http_api_debug with its five. */
function wpobs_export_call(): void
{
    $url = 'https://api.example.org/v1/items?key=secret';
    $args = ['method' => 'GET'];
    \wpobs_apply_filters('pre_http_request', false, $args, $url);
    \wpobs_do_action('http_api_debug', ['headers' => [], 'body' => '', 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null], 'response', 'WpOrg\Requests\Requests', $args, $url);
    wpobs_export_print(['event' => 'http']);
}

/** The filter wp_start_object_cache() applies, without an object-cache.php, then $count queries as wpdb logs them. */
function wpobs_export_queries(int $count): void
{
    \wpobs_apply_filters('enable_loading_object_cache_dropin', false);
    wpobs_export_print(['event' => 'savequeries', 'defined' => \defined('SAVEQUERIES'), 'value' => \defined('SAVEQUERIES') ? \constant('SAVEQUERIES') : null]);
    for ($i = 0; $i < $count; ++$i) {
        // log_query_custom_data's arguments: the custom data, the query, its duration, the caller, its start.
        \wpobs_apply_filters('log_query_custom_data', [], 'SELECT ID FROM wpobs_' . ($i % 20) . ' WHERE ID = ' . $i, 0.001, 'caller', \microtime(true));
    }
}

if (isset($wpobs_options['queries'])) {
    wpobs_export_queries($wpobs_options['queries']);
}
if (($wpobs_options['http'] ?? null) === 'request') {
    wpobs_export_call();
}
if (($wpobs_options['http'] ?? null) === 'shutdown') {
    \register_shutdown_function('wpobs_export_call');
}

switch ($wpobs_case) {
    case 'warning':
        \trigger_error('a warning', \E_USER_WARNING);
        // Named after the warning, at the end of the request: the record carries the name of the final step.
        \register_shutdown_function(static function (): void {
            Observability::get()->setTransactionName('shop');
        });
        break;
    case 'warnings':
        // The same warning twice (one line), then a notice.
        for ($wpobs_i = 0; $wpobs_i < 2; ++$wpobs_i) {
            \trigger_error('a warning', \E_USER_WARNING);
        }
        \trigger_error('a notice', \E_USER_NOTICE);
        break;
    case 'uncaught':
        \wpobs_errors_deep(2, static function (): never {
            throw new \RuntimeException('uncaught');
        }, 'argument');
        // no break: never reached.
    case 'user-error':
        // Fatal for PHP once no handler took it; the function is deprecated for this level since PHP 8.4.
        @\trigger_error('a user error', \E_USER_ERROR);
        // no break: never reached.
    case 'parse-error':
        require __DIR__ . '/parse-error.php';
        // no break: never reached.
    case 'compile-error':
        require __DIR__ . '/compile-error.php';
        // no break: never reached.
    case 'memory':
        $wpobs_chunks = [];
        while (true) {
            $wpobs_chunks[] = \str_repeat('x', 256 * 1024);
        }
    case 'many-records':
        // A request that logs far more than a request keeps.
        for ($wpobs_i = 0; $wpobs_i < 100_000; ++$wpobs_i) {
            Observability::get()->getLogger()->debug('a record among too many ' . \str_repeat('x', 200), ['index' => $wpobs_i, 'payload' => \str_repeat('p', 20_000)]);
        }
        break;
    case 'small-records':
        // As many small records as a request keeps.
        for ($wpobs_i = 0; $wpobs_i < 2048; ++$wpobs_i) {
            Observability::get()->getLogger()->info('order paid', ['index' => $wpobs_i]);
        }
        break;
    case 'logged-lists':
        // An import that logs the ids of each batch: lists of five thousand integers.
        for ($wpobs_i = 0; $wpobs_i < 2048; ++$wpobs_i) {
            Observability::get()->getLogger()->debug('batch imported', ['batch' => $wpobs_i, 'ids' => \range($wpobs_i * 5000, $wpobs_i * 5000 + 4999)]);
        }
        break;
    case 'logged-values':
        // Rows logged with their forty fields of 1,500 bytes.
        for ($wpobs_i = 0; $wpobs_i < 2048; ++$wpobs_i) {
            $wpobs_row = [];
            for ($wpobs_k = 0; $wpobs_k < 40; ++$wpobs_k) {
                $wpobs_row['field_' . $wpobs_k] = \str_repeat(\chr(97 + $wpobs_k % 26), 1500) . $wpobs_i;
            }
            Observability::get()->getLogger()->info('row', $wpobs_row);
        }
        break;
    case 'logged-nested':
        // An import that logs each row it read with the row's text of a mebibyte, nested: the whole value is encoded.
        for ($wpobs_i = 0; $wpobs_i < 2048; ++$wpobs_i) {
            $wpobs_value = ['text' => \str_repeat('x', 1 << 20) . $wpobs_i];
            if ($wpobs_options['calls'] ?? true) {
                Observability::get()->getLogger()->info('row read', ['payload' => $wpobs_value]);
            }
        }
        break;
    case 'logged-control-bytes':
        // Sixty binary payloads of a mebibyte of NUL bytes, nested: six bytes of JSON each.
        for ($wpobs_i = 0; $wpobs_i < 60; ++$wpobs_i) {
            $wpobs_value = ['bytes' => \str_repeat("\0", 1 << 20) . $wpobs_i];
            if ($wpobs_options['calls'] ?? true) {
                Observability::get()->getLogger()->info('payload received', ['payload' => $wpobs_value]);
            }
        }
        break;
    case 'recorded-bodies':
        // A hundred API failures recorded with the response body of a mebibyte.
        for ($wpobs_i = 0; $wpobs_i < 100; ++$wpobs_i) {
            Observability::get()->recordException(new \RuntimeException('api failed ' . $wpobs_i), ['response.body' => \str_repeat('r', 1 << 20) . $wpobs_i, 'ids' => \range(1, 5000)]);
        }
        break;
    case 'shared-budget':
        // The PSR-3 logger spends the budget, then a throwable is recorded: refused by the same budget.
        for ($wpobs_i = 0; $wpobs_i < 1500; ++$wpobs_i) {
            Observability::get()->getLogger()->debug('a record among too many ' . \str_repeat('x', 200), ['index' => $wpobs_i, 'payload' => \str_repeat('p', 20_000)]);
        }
        Observability::get()->recordException(new \RuntimeException('recorded past the budget ' . \str_repeat('m', 1500)));
        break;
    case 'long-messages':
        // A hundred distinct warnings of a megabyte, each message freed once raised; not displayed, which would print
        // a hundred megabytes.
        \ini_set('display_errors', '0');
        for ($wpobs_i = 0; $wpobs_i < 100; ++$wpobs_i) {
            \trigger_error(\str_repeat('m', 1 << 20) . $wpobs_i, \E_USER_WARNING);
        }
        break;
    case 'span-attributes':
        // Sixty spans, each with an attribute of a mebibyte built for it.
        for ($wpobs_i = 0; $wpobs_i < 60; ++$wpobs_i) {
            $wpobs_value = \str_repeat('x', 1 << 20) . $wpobs_i;
            if ($wpobs_options['calls'] ?? true) {
                Observability::get()->trace('import ' . $wpobs_i, static fn (): null => null, ['payload' => $wpobs_value]);
            }
        }
        break;
    case 'span-lists':
        // A thousand spans, each with 128 lists of 128 strings: one string, shared by every item.
        $wpobs_list = \array_fill(0, 128, \str_repeat('l', $wpobs_options['length'] ?? 2000));
        $wpobs_attributes = [];
        for ($wpobs_k = 0; $wpobs_k < 128; ++$wpobs_k) {
            $wpobs_attributes['list.' . $wpobs_k] = $wpobs_list;
        }
        for ($wpobs_i = 0; $wpobs_i < 1000; ++$wpobs_i) {
            if ($wpobs_options['calls'] ?? true) {
                Observability::get()->trace('batch ' . $wpobs_i, static fn (): null => null, $wpobs_attributes);
            }
        }
        break;
    case 'span-budget':
        // A thousand spans, each with two texts of 2,000 bytes of its own: the budget fills with spans that are kept.
        for ($wpobs_i = 0; $wpobs_i < 1000; ++$wpobs_i) {
            $wpobs_attributes = ['order.note' => \str_pad($wpobs_i . ' note ', 2000, 'n'), 'order.address' => \str_pad($wpobs_i . ' address ', 2000, 'a')];
            if ($wpobs_options['calls'] ?? true) {
                Observability::get()->trace('order ' . $wpobs_i, static fn (): null => null, $wpobs_attributes);
            }
        }
        break;
    case 'span-builder':
        // A million rows set one by one on a pending span of the bridge, ended at the end.
        if ($wpobs_options['calls'] ?? true) {
            $wpobs_span = \OpenTelemetry\API\Globals::tracerProvider()->getTracer('probe')->spanBuilder('rows')->startSpan();
            $wpobs_span->getContext();
        }
        for ($wpobs_i = 0; $wpobs_i < 1_000_000; ++$wpobs_i) {
            if ($wpobs_options['calls'] ?? true) {
                $wpobs_span->setAttribute('item.' . $wpobs_i, $wpobs_i);
            }
        }
        if ($wpobs_options['calls'] ?? true) {
            $wpobs_span->end();
        }
        break;
    case 'span-events':
        // One span of the bridge with 128 events, each with the attributes of span-lists.
        $wpobs_list = \array_fill(0, 128, \str_repeat('e', $wpobs_options['length'] ?? 2000));
        $wpobs_attributes = [];
        for ($wpobs_k = 0; $wpobs_k < 128; ++$wpobs_k) {
            $wpobs_attributes['list.' . $wpobs_k] = $wpobs_list;
        }
        if ($wpobs_options['calls'] ?? true) {
            $wpobs_span = \OpenTelemetry\API\Globals::tracerProvider()->getTracer('probe')->spanBuilder('events')->startSpan();
            // Kept whatever its duration: whether it is recorded depends on its size alone.
            $wpobs_span->getContext();
            for ($wpobs_i = 0; $wpobs_i < 128; ++$wpobs_i) {
                $wpobs_span->addEvent('event ' . $wpobs_i, $wpobs_attributes);
            }
            $wpobs_span->end();
            // A span after it, kept whatever its duration once its context is read.
            $wpobs_span = \OpenTelemetry\API\Globals::tracerProvider()->getTracer('probe')->spanBuilder('after')->startSpan();
            $wpobs_span->getContext();
            $wpobs_span->end();
        }
        break;
    case 'summaries':
        // Everything that ends in a summary: two failures of the package's own (the first logged, the second counted),
        // one record past the limit, and two spans beside the root.
        for ($wpobs_i = 0; $wpobs_i < 2; ++$wpobs_i) {
            Observability::get()->safe(static function (): never {
                throw new \RuntimeException('a failure the package contains');
            });
        }
        for ($wpobs_i = 0; $wpobs_i < 2049; ++$wpobs_i) {
            Observability::get()->getLogger()->info('order paid', ['index' => $wpobs_i]);
        }
        for ($wpobs_i = 0; $wpobs_i < 2; ++$wpobs_i) {
            Observability::get()->trace('import ' . $wpobs_i, static fn (): null => null);
        }
        break;
    case 'site-metrics':
        // The site's own counter and histogram, then one more from a shutdown function of the request, which runs before
        // the final step, and one from a shutdown function a shutdown function registers, which runs after it.
        Observability::get()->getMeter()->createCounter('orders.placed', '{order}')->add(2, ['payment.method' => 'card']);
        Observability::get()->getMeter()->createHistogram('import.duration', 's', null, [1, 10])->record(4.5);
        \register_shutdown_function(static function (): void {
            Observability::get()->getMeter()->createCounter('orders.shutdown')->add(1);
            \register_shutdown_function(static function (): void {
                Observability::get()->getMeter()->createCounter('orders.late')->add(1);
                wpobs_export_print(['event' => 'late']);
            });
        });
        break;
    case 'metric-budget':
        // Ten counters created first, then a thousand sets each with a text of 100 bytes: far more than the meter's
        // budget holds, which then sends each new set to its counter's overflow point.
        $wpobs_counters = [];
        for ($wpobs_k = 0; $wpobs_k < 10; ++$wpobs_k) {
            $wpobs_counters[] = Observability::get()->getMeter()->createCounter('site.budget.' . $wpobs_k);
        }
        for ($wpobs_i = 0; $wpobs_i < 1000; ++$wpobs_i) {
            foreach ($wpobs_counters as $wpobs_k => $wpobs_counter) {
                $wpobs_value = \str_pad($wpobs_k . '-' . $wpobs_i, 100, 'v');
                if ($wpobs_options['calls'] ?? true) {
                    $wpobs_counter->add(1, ['site.value' => $wpobs_value]);
                }
            }
        }
        break;
    case 'bridge-metrics':
        // A counter and a histogram through the OpenTelemetry API, which the bridge gives the site's meter.
        $wpobs_meter = \OpenTelemetry\API\Globals::meterProvider()->getMeter('acme/shop', '1.2.0');
        $wpobs_meter->createCounter('orders.placed')->add(2, ['payment.method' => 'card']);
        $wpobs_meter->createHistogram('import.duration', 's', null, ['ExplicitBucketBoundaries' => [1, 10]])->record(4.5);
        $wpobs_meter->createUpDownCounter('items.in_carts')->add(1);
        break;
    case 'mail-failures':
        // wp_mail_failed fired as wp_mail() fires it: 101 distinct failures, one repeated, then a warning PHP raises; and
        // one more failure from a shutdown function registered by a shutdown function, so after the final step.
        require_once __DIR__ . '/../../Support/stubs/wordpress.php';
        for ($wpobs_i = 0; $wpobs_i <= 100; ++$wpobs_i) {
            \wpobs_do_action('wp_mail_failed', new \WP_Error('wp_mail_failed', 'SMTP Error: failure ' . $wpobs_i, ['to' => ['planted@example.org']]));
        }
        \wpobs_do_action('wp_mail_failed', new \WP_Error('wp_mail_failed', 'SMTP Error: failure 0'));
        \trigger_error('a warning', \E_USER_WARNING);
        \register_shutdown_function(static function (): void {
            \register_shutdown_function(static function (): void {
                \wpobs_do_action('wp_mail_failed', new \WP_Error('wp_mail_failed', 'SMTP Error: too late'));
                wpobs_export_print(['event' => 'late']);
            });
        });
        break;
    case 'nothing':
        // A request that neither logs nor fails.
        break;
    case 'exit-later':
        \register_shutdown_function(static function (): never {
            exit(3);
        });
        \trigger_error('before an exit', \E_USER_WARNING);
        break;
}
