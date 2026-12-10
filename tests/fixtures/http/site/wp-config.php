<?php

/**
 * The wp-config.php of the HTTP suite's site, mounted over the install's in the fpm, apache and wpcli services. WP-CLI
 * evaluates it too, so it has no declare and no use. It boots the package as a site does, through fromEnvironment()
 * and the site's own Composer autoloader (its path in WPOBS_AUTOLOAD).
 *
 * The case's options are flags, a comma-separated list: the X-Wpobs-Flags header of a web request, the WPOBS_FLAGS
 * variable under WP-CLI. This file is their one reader: it refuses a value that is not a list of known flags, naming
 * what it does not know (status 500, or exit code 1 under WP-CLI), acts on the boot's own, and leaves the others in the
 * WPOBS_FLAGS constant for the must-use plugin. A flag activates nothing and writes no option. What it leaves is in the
 * server's temporary directory: a session file (session), a page-cache entry under the request's URI (cache), lines
 * in debug.log (warning, fatal, memory); and in the spool's volume or the stack's Redis, the entries a drain has not
 * sent yet (spool, spool-redis). With a
 * spool the package itself schedules its drain's single cron event, in the cron option every server shares, and each
 * run of it schedules the next one a minute ahead. A wp-cron.php request without the spool that finds it due runs it
 * without a callback, and it is gone.
 */

// Before anything else: the site's home comes from the Host header and its administrator's password is in this suite,
// so a web request is served only under the loopback names the tests use.
if (\PHP_SAPI !== 'cli' && !\in_array(\preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')), ['127.0.0.1', 'localhost'], true)) {
    \http_response_code(400);
    \header('Content-Type: text/plain');
    echo "Unknown host\n";
    exit;
}

\define('WPOBS_FLAGS', (static function (): array {
    $flags = (string) ($_SERVER['HTTP_X_WPOBS_FLAGS'] ?? \getenv('WPOBS_FLAGS'));

    return $flags === '' ? [] : \array_map('trim', \explode(',', $flags));
})());

(static function (): void {
    $unknown = \array_diff(WPOBS_FLAGS, [
        // Read here, before the boot.
        'cache', 'server-timing', 'meta', 'sql', 'no-finish', 'no-package', 'collector', 'no-propagator',
        'gzip', 'batches', 'timeout', 'unreachable', 'metrics', 'instance', 'no-instance', 'no-host', 'sql-metrics', 'no-savequeries',
        'spool', 'spool-unwritable', 'spool-redis', 'spool-redis-unreachable',
        'no-tracecontext', 'targets-receiver', 'targets-other', 'channels', 'db-unreachable',
        'client-address', 'capture-headers', 'no-recording',
        // Read by the must-use plugin.
        'query-monitor', 'warning', 'session', 'http', 'http-unreachable', 'shutdown', 'exit', 'fatal', 'memory',
        'sql-error', 'site-metrics', 'http-anything', 'http-self', 'http-cron', 'mail-failure', 'rest-error', 'db-lost',
    ]);
    if ($unknown === []) {
        return;
    }
    // An empty item ("warning,,sql") is named too.
    $message = 'Unknown flag: ' . \implode(', ', \array_map(static fn (string $flag): string => $flag === '' ? '""' : $flag, $unknown)) . "\n";
    if (\PHP_SAPI === 'cli') {
        \fwrite(\STDERR, $message);
        exit(1);
    }
    \http_response_code(500);
    \header('Content-Type: text/plain');
    echo $message;
    exit;
})();

// Under instance, and under metrics, which turns the identity on by default, every kind of response says which PHP
// process served it: sent before WordPress loads, so a page-cache hit, an error page and a redirect carry it too.
if (\PHP_SAPI !== 'cli' && \array_intersect(['instance', 'metrics'], WPOBS_FLAGS) !== []) {
    \header('X-Wpobs-Pid: ' . \getmypid());
}

\define('DB_NAME', 'wordpress');
\define('DB_USER', 'wordpress');
\define('DB_PASSWORD', 'wordpress');
// db-unreachable: a port of the database's host nothing listens on, a refused connection inside the stack.
\define('DB_HOST', \in_array('db-unreachable', WPOBS_FLAGS, true) ? 'database:3307' : 'database');
\define('DB_CHARSET', 'utf8mb4');
\define('DB_COLLATE', '');
$table_prefix = 'wp_';

\define('AUTH_KEY', 'wpobs-http-auth-key');
\define('SECURE_AUTH_KEY', 'wpobs-http-secure-auth-key');
\define('LOGGED_IN_KEY', 'wpobs-http-logged-in-key');
\define('NONCE_KEY', 'wpobs-http-nonce-key');
\define('AUTH_SALT', 'wpobs-http-auth-salt');
\define('SECURE_AUTH_SALT', 'wpobs-http-secure-auth-salt');
\define('LOGGED_IN_SALT', 'wpobs-http-logged-in-salt');
\define('NONCE_SALT', 'wpobs-http-nonce-salt');

// One database, two servers on two ports: the site's address is the one the request came to.
\define('WP_HOME', 'http://' . ($_SERVER['HTTP_HOST'] ?? 'localhost'));
\define('WP_SITEURL', WP_HOME);
\define('DISABLE_WP_CRON', true);
\define('AUTOMATIC_UPDATER_DISABLED', true);
// No request leaves the stack: the receiver is the one host a plugin may reach, with the site's own web server, which
// the fpm service reaches as nginx (core lets localhost through, the address the apache service calls itself at).
\define('WP_HTTP_BLOCK_EXTERNAL', true);
\define('WP_ACCESSIBLE_HOSTS', 'receiver,nginx');
\define('WP_DEBUG', true);
\define('WP_DEBUG_DISPLAY', false);
\define('WP_DEBUG_LOG', '/tmp/debug.log');
if (\in_array('cache', WPOBS_FLAGS, true)) {
    \define('WP_CACHE', true);
}

// Above the boot call, as a site writing its own define() before it: the package defines SAVEQUERIES at the boot and
// leaves a constant that exists.
if (\in_array('no-savequeries', WPOBS_FLAGS, true)) {
    \define('SAVEQUERIES', false);
}

require (string) \getenv('WPOBS_AUTOLOAD');

if (!\in_array('no-package', WPOBS_FLAGS, true)) {
    (static function (): void {
        $has = static fn (string $flag): bool => \in_array($flag, WPOBS_FLAGS, true);
        // Some flags change variables for this request: a reader that answers them, then getenv(), which the reader's
        // contract allows. Without them the default reader runs, the path a site takes. Nothing listens on the
        // receiver's port 4319: unreachable is a refused connection inside the stack.
        // A metrics body carries no trace id: under metrics, the resource carries the request's own, which the receiver
        // files it under and the Collector keeps when it forwards (a series of its own per trace id, too).
        $traceparent = (string) (\PHP_SAPI === 'cli' ? \getenv('TRACEPARENT') : ($_SERVER['HTTP_TRACEPARENT'] ?? ''));
        $traceId = \preg_match('/^[0-9a-f]{2}-([0-9a-f]{32})-[0-9a-f]{16}-[0-9a-f]{2}$/', \strtolower(\trim($traceparent)), $matches) === 1 ? $matches[1] : null;
        $resourceAttributes = (string) \getenv('OTEL_RESOURCE_ATTRIBUTES');
        $variables = \array_filter([
            'OTEL_EXPORTER_OTLP_ENDPOINT' => match (true) {
                $has('unreachable') => 'http://receiver:4319',
                $has('collector') => 'http://collector:4318',
                default => null,
            },
            'OTEL_EXPERIMENTAL_RESPONSE_PROPAGATORS' => $has('no-propagator') ? 'none' : null,
            'OTEL_PROPAGATORS' => $has('no-tracecontext') ? 'none' : null,
            'OTEL_EXPORTER_OTLP_COMPRESSION' => $has('gzip') ? 'gzip' : null,
            'OTEL_BSP_MAX_EXPORT_BATCH_SIZE' => $has('batches') ? '5' : null,
            'OTEL_BLRP_MAX_EXPORT_BATCH_SIZE' => $has('batches') ? '5' : null,
            'OTEL_EXPORTER_OTLP_TIMEOUT' => $has('timeout') ? '1' : null,
            'OTEL_METRICS_EXPORTER' => $has('metrics') ? 'otlp' : null,
            // The headers the request-data cases send: one sent twice, one with an underscore in its name, a body's type,
            // credentials, a URL and a forwarded chain.
            'OTEL_INSTRUMENTATION_HTTP_SERVER_CAPTURE_REQUEST_HEADERS' => $has('capture-headers') ? 'x-wpobs-repeat,x-wpobs-under,content-type,content-length,authorization,referer,x-forwarded-for' : null,
            'OTEL_RESOURCE_ATTRIBUTES' => $has('metrics') && $traceId !== null
                ? \ltrim($resourceAttributes . ',wpobs.trace_id=' . $traceId, ',')
                : null,
        ]);
        $bootstrap = $variables === []
            ? \n5s\WpObservability\Bootstrap::fromEnvironment()
            : \n5s\WpObservability\Bootstrap::fromEnvironment(static fn (string $name): mixed => $variables[$name] ?? \getenv($name));
        $bootstrap
            // One JSON line per call: a line in this file is a failure the package reported (WebTestCase reads it).
            ->withLogger(new class extends \Psr\Log\AbstractLogger {
                public function log($level, string|\Stringable $message, array $context = []): void
                {
                    $exception = $context['exception'] ?? null;
                    \file_put_contents('/tmp/wpobs.log', \json_encode([
                        'level' => $level,
                        'message' => (string) $message,
                        'exception' => $exception instanceof \Throwable ? $exception::class . ': ' . $exception->getMessage() : null,
                        'uri' => $_SERVER['REQUEST_URI'] ?? null,
                    ], \JSON_INVALID_UTF8_SUBSTITUTE) . "\n", \FILE_APPEND | \LOCK_EX);
                }
            })
            // Test values, above the 5 s a test waits for an export: production wants 1 to 2 s.
            ->withHttpClient(new \Art4\Requests\Psr\HttpClient(['timeout' => 10, 'connect_timeout' => 2]))
            // The site's must-use plugin loads in microseconds, under the default minimum of 1 ms: keep every load.
            ->withSpanMinDuration(0.0, 'plugin');
        if ($has('server-timing')) {
            $bootstrap->withServerTiming();
        }
        if ($has('meta')) {
            $bootstrap->withTracePropagationMeta()->withTransactionNameMeta();
        }
        if ($has('sql')) {
            $bootstrap->withSqlQueriesSampleRate(1.0);
        }
        if ($has('no-finish')) {
            $bootstrap->withFastcgiFinishRequest(false);
        }
        if ($has('instance')) {
            $bootstrap->withServiceInstance();
        }
        if ($has('no-instance')) {
            $bootstrap->withServiceInstance(false);
        }
        if ($has('no-host')) {
            $bootstrap->withHostName(false);
        }
        if ($has('sql-metrics')) {
            $bootstrap->withSqlQueriesMetrics();
        }
        if ($has('client-address')) {
            $bootstrap->withClientAddress();
        }
        if ($has('channels')) {
            $bootstrap->withLogChannels(...\n5s\WpObservability\Logs\Channel::cases());
        }
        // The hosts that get the trace context on an outgoing call: the receiver, or another host only.
        if ($has('targets-receiver')) {
            $bootstrap->withTracePropagationTargets(['receiver']);
        }
        if ($has('targets-other')) {
            $bootstrap->withTracePropagationTargets(['example.org']);
        }
        // The spool in its volume, one per web server (compose.yaml), with windows of one second so that a case waits
        // for one to close by running the drain until it holds what the case looks for; spool-unwritable gives a
        // directory that cannot be created, under a file.
        if ($has('spool') || $has('spool-unwritable')) {
            $bootstrap->withSpool(new \n5s\WpObservability\Spool\FileSpool($has('spool-unwritable') ? '/dev/null/wpobs-spool' : '/var/spool/wpobs', interval: 1));
        }
        // The Redis spool, one for every server and the wpcli service, as docs/spool.md builds it: spool-redis from a DSN
        // through symfony/cache (a lazy Predis client, the images having no ext-redis), spool-redis-unreachable with a
        // Predis client of the site's on a port nothing listens on, with a password no line may show. Both lazy: the
        // boot sends nothing to Redis.
        if ($has('spool-redis')) {
            $bootstrap->withSpool(\n5s\WpObservability\Spool\RedisSpool::fromDsn('redis://redis:6379?timeout=1&read_timeout=1', 'wpobs-http:spool', interval: 1));
        }
        if ($has('spool-redis-unreachable')) {
            $bootstrap->withSpool(new \n5s\WpObservability\Spool\RedisSpool(new \Predis\Client('tcp://redis:6380?password=wpobs-http-secret&timeout=1&read_write_timeout=1'), 'wpobs-http:spool', interval: 1));
        }
        // The boot records nothing and keeps the drain's triggers, when it has a spool.
        if ($has('no-recording')) {
            $bootstrap->withRecording(false);
        }
        $bootstrap->boot();
    })();
}

if (!\defined('ABSPATH')) {
    \define('ABSPATH', __DIR__ . '/');
}

require_once ABSPATH . 'wp-settings.php';
