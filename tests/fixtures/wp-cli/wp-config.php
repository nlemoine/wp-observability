<?php

/**
 * The wp-config.php of WpCliRequestTest's minimal install. WP-CLI evaluates it with the wp-settings.php require
 * stripped; the wpobs-test commands run at after_wp_config_load, and the load_wordpress() call of wpobs-late only
 * requires the empty stubs, so WordPress itself never loads. WP-CLI has already loaded the project's Composer
 * autoloader. Every ended span, every log record of the package (a "record"), every line its logger writes (a "log") and,
 * when the case sets an endpoint, every export request (a "request") prints one JSON line, with the pid (null when a case
 * disables getmypid()): a runcommand() child prints to the same stdout.
 */

if (!\defined('ABSPATH')) {
    \define('ABSPATH', __DIR__ . '/');
}

// A builder with a header() that records, since header() is silent under the CLI: Bootstrap's private constructor
// takes it, called from a closure bound to the class, as BootstrapTest does. The environment reader is
// fromEnvironment()'s default: getenv(), then $_SERVER.
$wpobs_headers = [];
$wpobs_header = static function (string $header) use (&$wpobs_headers): void {
    $wpobs_headers[] = $header;
};
$wpobs_bootstrap = \Closure::bind(
    static fn (): \n5s\WpObservability\Bootstrap => new \n5s\WpObservability\Bootstrap(
        static function (string $name): ?string {
            $value = \getenv($name);
            if (\is_string($value)) {
                return $value;
            }
            // Every run lists headers WP-CLI fakes or a parent process may leave in the environment: none may leave.
            if ($name === 'OTEL_INSTRUMENTATION_HTTP_SERVER_CAPTURE_REQUEST_HEADERS') {
                return 'user-agent,x-forwarded-for';
            }
            $server = $_SERVER[$name] ?? null;

            return \is_string($server) ? $server : null;
        },
        null,
        $wpobs_header,
    ),
    null,
    \n5s\WpObservability\Bootstrap::class,
)();
$wpobs_bootstrap
    // WPOBS_LOGGER=forward: the logger also hands each line to the package's own PSR-3 logger, as a site's Monolog
    // logger holding the package's handler does.
    ->withLogger(new class (\getenv('WPOBS_LOGGER') === 'forward') extends \Psr\Log\AbstractLogger {
        public function __construct(private readonly bool $forward)
        {
        }

        /** @param array<mixed> $context */
        public function log(mixed $level, string|\Stringable $message, array $context = []): void
        {
            echo \json_encode(['pid' => \function_exists('getmypid') ? \getmypid() : null, 'event' => 'log', 'level' => $level, 'message' => (string) $message]), "\n";
            if ($this->forward) {
                \n5s\WpObservability\Observability::get()->getLogger()->log($level, $message, $context);
            }
        }
    })
    ->withServerTiming()
    ->withTracePropagationMeta()
    ->withTransactionNameMeta()
    // WP-CLI fakes REMOTE_ADDR: the address stays off the run's root anyway.
    ->withClientAddress();
// WPOBS_INSTANCE set: the identity per worker on the resource.
if (\getenv('WPOBS_INSTANCE') !== false) {
    $wpobs_bootstrap->withServiceInstance();
}
// WPOBS_SPOOL set: a FileSpool in that directory, which `wp observability flush` drains; the run itself sends directly.
if (\is_string(\getenv('WPOBS_SPOOL'))) {
    $wpobs_bootstrap->withSpool(new \n5s\WpObservability\Spool\FileSpool(\getenv('WPOBS_SPOOL')));
}
// WPOBS_NO_RECORDING set: the boot records nothing and keeps the drain's triggers. Such a run prints, at its end, the
// trace context its environment holds: what it received, which its child processes inherit.
if (\getenv('WPOBS_NO_RECORDING') !== false) {
    $wpobs_bootstrap->withRecording(false);
    \register_shutdown_function(static function (): void {
        echo \json_encode([
            'pid' => \function_exists('getmypid') ? \getmypid() : null,
            'event' => 'environment',
            'environment' => \array_map(static fn (string $name): ?string => \getenv($name) === false ? null : \getenv($name), ['TRACEPARENT' => 'TRACEPARENT', 'TRACESTATE' => 'TRACESTATE']),
        ]), "\n";
    });
}
// WPOBS_SQL set: every exported trace drawn for its SQL spans; WPOBS_SQL_METRICS set: the SQL metric asked for.
if (\getenv('WPOBS_SQL') !== false) {
    $wpobs_bootstrap->withSqlQueriesSampleRate(1.0);
}
if (\getenv('WPOBS_SQL_METRICS') !== false) {
    $wpobs_bootstrap->withSqlQueriesMetrics();
}
// An endpoint set by the case: a client that prints each request instead of sending it (its path, the bodies of its log
// records, the names of its spans or its metrics, the attributes of its first record, the first point of each metric,
// its resource's string attributes) and answers
// 200, or to the logs requests 400
// under WPOBS_FAIL=logs, a status the package never retries, or 503 under WPOBS_FAIL=logs-503, which a case pairs with a
// timeout of 1 ms so that no retry waits. Only then: every other case boots without a client, as a site that exports
// nothing.
if (\is_string(\getenv('OTEL_EXPORTER_OTLP_ENDPOINT'))) {
    $wpobs_bootstrap->withHttpClient(
        new class (['logs' => 400, 'logs-503' => 503][(string) \getenv('WPOBS_FAIL')] ?? 200) implements \Psr\Http\Client\ClientInterface {
            public function __construct(private readonly int $logsStatus)
            {
            }

            public function sendRequest(\Psr\Http\Message\RequestInterface $request): \Psr\Http\Message\ResponseInterface
            {
                $path = $request->getUri()->getPath();
                $body = \json_decode((string) $request->getBody(), true, flags: \JSON_THROW_ON_ERROR);
                $items = [];
                $attributes = [];
                $resource = [];
                $points = [];
                foreach ($body['resourceLogs'][0]['resource']['attributes'] ?? $body['resourceSpans'][0]['resource']['attributes'] ?? $body['resourceMetrics'][0]['resource']['attributes'] ?? [] as $attribute) {
                    $resource[$attribute['key']] = $attribute['value']['stringValue'] ?? null;
                }
                foreach ($body['resourceLogs'][0]['scopeLogs'] ?? $body['resourceSpans'][0]['scopeSpans'] ?? [] as $scope) {
                    foreach ($scope['logRecords'] ?? [] as $record) {
                        $items[] = $record['body']['stringValue'] ?? null;
                        if (\count($items) > 1) {
                            continue;
                        }
                        foreach ($record['attributes'] ?? [] as $attribute) {
                            $attributes[$attribute['key']] = $attribute['value']['stringValue'] ?? null;
                        }
                    }
                    foreach ($scope['spans'] ?? [] as $span) {
                        $items[] = $span['name'];
                    }
                }
                // A metric's first point: a sum's value, a histogram's count and sum, and its attributes.
                foreach ($body['resourceMetrics'][0]['scopeMetrics'] ?? [] as $scope) {
                    foreach ($scope['metrics'] ?? [] as $metric) {
                        $items[] = $metric['name'];
                        $point = $metric['sum']['dataPoints'][0] ?? $metric['histogram']['dataPoints'][0] ?? [];
                        $pointAttributes = [];
                        foreach ($point['attributes'] ?? [] as $attribute) {
                            $pointAttributes[$attribute['key']] = $attribute['value']['stringValue'] ?? null;
                        }
                        $points[$metric['name']] = ['value' => $point['asInt'] ?? $point['asDouble'] ?? $point['count'] ?? null, 'sum' => $point['sum'] ?? null, 'attributes' => $pointAttributes];
                    }
                }
                // The attributes of the request's first record, those of its request among them, and its resource's.
                echo \json_encode(['pid' => \function_exists('getmypid') ? \getmypid() : null, 'event' => 'request', 'path' => $path, 'items' => $items, 'attributes' => $attributes, 'points' => $points, 'resource' => $resource]), "\n";

                return new \Nyholm\Psr7\Response(\str_ends_with($path, '/v1/logs') ? $this->logsStatus : 200);
            }
        },
        new \Nyholm\Psr7\Factory\Psr17Factory(),
        new \Nyholm\Psr7\Factory\Psr17Factory(),
    );
}
// WPOBS_NO_PACKAGE set: the package is never booted, the run WpCliRequestTest compares with.
$wpobs_tracer = \getenv('WPOBS_NO_PACKAGE') === false ? $wpobs_bootstrap->boot() : null;
if ($wpobs_tracer !== null && \is_string(\getenv('WPOBS_NAME'))) {
    // WPOBS_NAME set: the site names the run while WordPress loads, before WP-CLI resolves the command.
    \n5s\WpObservability\Observability::get()->setTransactionName(\getenv('WPOBS_NAME'));
}
if ($wpobs_tracer !== null) {
    // What the boot built, read before the printing processor below joins the list, REQUEST_TIME_FLOAT in nanoseconds,
    // converted as Bootstrap converts it, the headers the boot sent, whether the meta hooked and the trace's state; printed at shutdown,
    // because output sent now would keep the status command from setting a response code.
    $wpobs_request_time = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;
    $wpobs_filters = $GLOBALS['wp_filter'] ?? [];
    $wpobs_boot = [
        'pid' => \function_exists('getmypid') ? \getmypid() : null,
        'event' => 'boot',
        'processors' => \array_map(static fn (object $processor): string => $processor::class, $wpobs_tracer->getSpanProcessors()),
        'request_time' => \is_float($wpobs_request_time) ? (int) \round($wpobs_request_time * 1e9) : null,
        'headers' => $wpobs_headers,
        'meta' => \is_array($wpobs_filters) && (isset($wpobs_filters['wp_print_scripts']) || isset($wpobs_filters['admin_print_scripts'])),
        // The tracestate the run received, which it hands to its children.
        'trace_state' => $wpobs_tracer->getTraceState()?->toString(),
        // TRACEPARENT and TRACESTATE in the environment once the boot is done, its own writes included.
        'environment' => \array_map(static fn (string $name): ?string => \getenv($name) === false ? null : \getenv($name), ['TRACEPARENT' => 'TRACEPARENT', 'TRACESTATE' => 'TRACESTATE']),
    ];
    \register_shutdown_function(static function () use ($wpobs_boot): void {
        echo \json_encode($wpobs_boot), "\n";
    });
    $wpobs_tracer->addSpanProcessor(new class implements \n5s\WpObservability\Trace\SpanProcessorInterface {
        public function onEnd(\n5s\WpObservability\Trace\SpanData $span): void
        {
            echo \json_encode([
                'pid' => \function_exists('getmypid') ? \getmypid() : null,
                'event' => 'span',
                'name' => $span->name,
                'kind' => $span->kind->name,
                'trace_id' => $span->traceId->toString(),
                'span_id' => $span->spanId->toString(),
                'parent_span_id' => $span->parentSpanId?->toString(),
                'start' => $span->startEpochNanos,
                'end' => $span->endEpochNanos,
                'attributes' => $span->attributes->toArray(),
                'status' => $span->status->code->name,
                'events' => \array_map(static fn (\n5s\WpObservability\Trace\SpanEvent $event): ?string => $event->exception?->type, $span->events),
            ]), "\n";
        }

        public function forceFlush(): void
        {
        }
    });
    \n5s\WpObservability\Observability::get()->addLogRecordProcessor(new class implements \n5s\WpObservability\Logs\LogRecordProcessorInterface {
        public function onEmit(\n5s\WpObservability\Logs\LogRecord $record): void
        {
            echo \json_encode([
                'pid' => \function_exists('getmypid') ? \getmypid() : null,
                'event' => 'record',
                'severity' => $record->severity->value,
                'body' => $record->body,
                'attributes' => $record->attributes->toArray(),
                'span_id' => $record->spanId?->toString(),
            ]), "\n";
        }

        public function forceFlush(): void
        {
        }
    });
}

require_once ABSPATH . 'wp-settings.php';
