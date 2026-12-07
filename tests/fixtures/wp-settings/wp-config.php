<?php

/**
 * The wp-config.php of WpSettingsRequestTest: a real load of the test install's wp-settings.php, in a child process,
 * as a front request. The first argument is the case's own WP_CONTENT_DIR, holding its must-use plugins, its drop-ins,
 * an empty theme and a db.php on a copy of the SQLite database; the second, comma-separated flags:
 *
 * - cache: WP_CACHE on;
 * - content-url: WP_CONTENT_URL defined, as Bedrock does, so pre_option_siteurl is no candidate;
 * - abspath-first: ABSPATH defined before the boot, so wp-hook-kit loads plugin.php there; by default it is defined
 *   after the boot, as a stock wp-config.php does, and wp-hook-kit writes plain arrays to $wp_filter;
 * - shortinit: SHORTINIT on;
 * - advanced-cache-off: a filter turning enable_loading_advanced_cache_dropin off, as WP-CLI does;
 * - front: wp-blog-header.php's work after wp-settings.php, wp() then the template loader, on the empty theme;
 * - sql: SQL spans on every trace (withSqlQueriesSampleRate(1.0));
 * - no-spans: a spans limit of 0 (withSpansLimit(0));
 * - head: a HEAD request;
 * - records: one JSON line per log record too, and each span's events and status; every line the package's side prints
 *   is kept until the end of the request, so that the page core prints (its error page) starts the output as it does
 *   without the package;
 * - no-package: the package never booted, to compare what the visitor gets without it;
 * - no-debug: WP_DEBUG off;
 * - admin: WP_ADMIN on, a protected endpoint for core's recovery mode;
 * - channels: every log channel on (withLogChannels(...Channel::cases()));
 * - db-unreachable: DB_HOST on a port of the loopback nothing listens on, for a case whose WP_CONTENT_DIR has no db.php:
 *   core's own wpdb then fails to connect.
 *
 * A third argument, when given, is the request URI (default /).
 *
 * Prints one JSON line per ended span and per log record, then, once the package has finished, one "filters" line:
 * the entries the markers use, every $wp_filter entry that is not a WP_Hook, the callbacks at PHP_INT_MIN on the
 * bootstrap boundary's candidate hooks, and the response code. A case's must-use plugins may print their own "probe"
 * lines, or add them to $GLOBALS['wpobs_probes'], printed before the filters line.
 */

declare(strict_types=1);

$wpobs_root = \dirname(__DIR__, 3);
require $wpobs_root . '/vendor/autoload.php';

$wpobs_flags = \explode(',', $argv[2] ?? '');
\define('WP_CONTENT_DIR', $argv[1]);
\define('WPMU_PLUGIN_DIR', $argv[1] . '/mu-plugins');
if (\in_array('content-url', $wpobs_flags, true)) {
    \define('WP_CONTENT_URL', 'https://example.org/wp-content');
}
if (\in_array('cache', $wpobs_flags, true)) {
    \define('WP_CACHE', true);
}
if (\in_array('admin', $wpobs_flags, true)) {
    \define('WP_ADMIN', true);
}
if (\in_array('shortinit', $wpobs_flags, true)) {
    \define('SHORTINIT', true);
}
if (\in_array('abspath-first', $wpobs_flags, true)) {
    \define('ABSPATH', $wpobs_root . '/tmp/wordpress/');
}

// tmp/wordpress/wp-tests-config.php's constants.
\define('DB_NAME', 'wordpress_unit_tests');
\define('DB_USER', 'root');
\define('DB_PASSWORD', 'root');
\define('DB_HOST', \in_array('db-unreachable', $wpobs_flags, true) ? '127.0.0.1:1' : 'localhost');
\define('DB_CHARSET', 'utf8');
\define('DB_COLLATE', '');
\define('WP_DEBUG', !\in_array('no-debug', $wpobs_flags, true));
// Left to the command line (stderr): WP_DEBUG_DISPLAY true would print notices among the JSON lines.
\define('WP_DEBUG_DISPLAY', null);
\define('DISABLE_WP_CRON', true);
$table_prefix = 'wptests_';

$_SERVER['HTTP_HOST'] = 'example.org';
$_SERVER['SERVER_NAME'] = 'example.org';
$_SERVER['REQUEST_URI'] = $argv[3] ?? '/';
// The CLI SAPI fills neither: WP::parse_request() reads the query variables from $_GET.
$_SERVER['QUERY_STRING'] = (string) \parse_url($_SERVER['REQUEST_URI'], \PHP_URL_QUERY);
\parse_str($_SERVER['QUERY_STRING'], $_GET);
$_SERVER['REQUEST_METHOD'] = \in_array('head', $wpobs_flags, true) ? 'HEAD' : 'GET';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';

$wpobs_records = \in_array('records', $wpobs_flags, true);
$wpobs_boots = !\in_array('no-package', $wpobs_flags, true);
/** @var list<string> $wpobs_lines the lines printed at the end of the request, under the records flag */
$wpobs_lines = [];
$wpobs_print = static function (array $line) use ($wpobs_records, &$wpobs_lines): void {
    $encoded = \json_encode($line, \JSON_INVALID_UTF8_SUBSTITUTE);
    if ($wpobs_records) {
        $wpobs_lines[] = $encoded;

        return;
    }
    echo $encoded, "\n";
};
// The cases' must-use plugins load in microseconds, under the default minimum of 1 ms: keep every load.
$wpobs_bootstrap = \n5s\WpObservability\Bootstrap::fromEnvironment(static fn (string $name): ?string => null)
    ->withSpanMinDuration(0.0, 'plugin');
if (\in_array('sql', $wpobs_flags, true)) {
    $wpobs_bootstrap->withSqlQueriesSampleRate(1.0);
}
if (\in_array('no-spans', $wpobs_flags, true)) {
    $wpobs_bootstrap->withSpansLimit(0);
}
if (\in_array('channels', $wpobs_flags, true)) {
    $wpobs_bootstrap->withLogChannels(...\n5s\WpObservability\Logs\Channel::cases());
}
$wpobs_bootstrap->withLogger(new class ($wpobs_print) extends \Psr\Log\AbstractLogger {
    public function __construct(private readonly \Closure $print)
    {
    }

    /** @param array<mixed> $context */
    public function log(mixed $level, string|\Stringable $message, array $context = []): void
    {
        ($this->print)(['event' => 'log', 'level' => $level, 'message' => (string) $message]);
    }
});
// Without the package: no boot at all, not a disabled one.
$wpobs_tracer = $wpobs_boots ? $wpobs_bootstrap->boot() : null;
if ($wpobs_tracer !== null) {
    $wpobs_tracer->addSpanProcessor(new class ($wpobs_print, $wpobs_records) implements \n5s\WpObservability\Trace\SpanProcessorInterface {
        public function __construct(private readonly \Closure $print, private readonly bool $records)
        {
        }

        public function onEnd(\n5s\WpObservability\Trace\SpanData $span): void
        {
            $line = [
                'event' => 'span',
                'name' => $span->name,
                'span_id' => $span->spanId->toString(),
                'parent_span_id' => $span->parentSpanId?->toString(),
                'start' => $span->startEpochNanos,
                'end' => $span->endEpochNanos,
                'attributes' => $span->attributes->toArray(),
            ];
            if ($this->records) {
                $line['status'] = $span->status->code->name;
                $line['events'] = \array_map(static fn (\n5s\WpObservability\Trace\SpanEvent $event): array => ['time' => $event->epochNanos, 'type' => $event->exception?->type, 'message' => $event->exception?->message], $span->events);
            }
            ($this->print)($line);
        }

        public function forceFlush(): void
        {
        }
    });
}
if ($wpobs_records) {
    \n5s\WpObservability\Observability::get()->addLogRecordProcessor(new class ($wpobs_print) implements \n5s\WpObservability\Logs\LogRecordProcessorInterface {
        public function __construct(private readonly \Closure $print)
        {
        }

        public function onEmit(\n5s\WpObservability\Logs\LogRecord $record): void
        {
            ($this->print)([
                'event' => 'record',
                'severity' => $record->severity->value,
                'body' => $record->body,
                'type' => $record->exception?->type,
                'attributes' => $record->attributes->toArray(),
                'span_id' => $record->spanId?->toString(),
                'scope' => $record->scopeName,
            ]);
        }

        public function forceFlush(): void
        {
        }
    });
}
if (\in_array('advanced-cache-off', $wpobs_flags, true)) {
    \n5s\WpHookKit\Hook::addFilter('enable_loading_advanced_cache_dropin', static fn (): bool => false);
}
// Nested, so it runs after the shutdown action and after the package's own nested shutdown function.
\register_shutdown_function(static function () use (&$wpobs_lines): void {
    \register_shutdown_function(static function () use (&$wpobs_lines): void {
        foreach ($wpobs_lines as $line) {
            echo $line, "\n";
        }
        // A must-use plugin's probes that must not start the output during the request.
        foreach ((array) ($GLOBALS['wpobs_probes'] ?? []) as $probe) {
            echo \json_encode($probe), "\n";
        }
        $filters = \is_array($GLOBALS['wp_filter'] ?? null) ? $GLOBALS['wp_filter'] : [];
        $entries = [];
        foreach (['upgrader_process_complete', 'wp_observability_advanced_cache', 'wp_observability_object_cache'] as $hook) {
            $entry = $filters[$hook] ?? null;
            $entries[$hook] = \is_object($entry) ? $entry::class : \gettype($entry);
        }
        $foreign = [];
        foreach ($filters as $hook => $entry) {
            if (!$entry instanceof \WP_Hook) {
                $foreign[] = $hook;
            }
        }
        $candidates = [];
        foreach (['enable_loading_object_cache_dropin', 'wp_doing_ajax', 'ms_loaded', 'pre_option_siteurl'] as $hook) {
            $entry = $filters[$hook] ?? null;
            $candidates[$hook] = $entry instanceof \WP_Hook ? \count($entry->callbacks[\PHP_INT_MIN] ?? []) : 0;
        }
        echo \json_encode(['event' => 'filters', 'entries' => $entries, 'not_wp_hook' => $foreign, 'candidates' => $candidates, 'status' => \http_response_code()]), "\n";
    });
});

if (!\defined('ABSPATH')) {
    \define('ABSPATH', $wpobs_root . '/tmp/wordpress/');
}
require_once ABSPATH . 'wp-settings.php';
if (\in_array('front', $wpobs_flags, true)) {
    \define('WP_USE_THEMES', true);
    \wp();
    require_once ABSPATH . WPINC . '/template-loader.php';
}
