<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Http;

use n5s\WpObservability\Spool\CronScheduler;
use n5s\WpObservability\Tests\Support\Compose;
use n5s\WpObservability\Tests\Support\HttpClient;
use n5s\WpObservability\Tests\Support\Promise;
use n5s\WpObservability\Tests\Support\Receiver;
use n5s\WpObservability\Trace\SpanContext;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\TraceId;
use PHPUnit\Framework\Attributes\AfterClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * The base class of the HTTP suite, after Symfony's WebTestCase: its tests send real requests to one WordPress site
 * served by nginx with PHP-FPM and by Apache mod_php (tests/fixtures/http), and read what the package exported from the
 * fake receiver, by the trace id each request sends in its traceparent. A metrics body carries no trace id: under the
 * metrics flag the site writes that trace id on the resource (`wpobs.trace_id`), and the receiver files it under it.
 *
 * The stack starts once per PHPUnit process (or is reused), the site is installed when it is not, and the receiver is
 * cleared, once a server's volume is known to hold its image's WordPress. Without the docker command or its Compose v2
 * plugin every test is skipped, and fails instead when the CI variable is not empty. A stack that cannot start fails
 * every test with the reason and the end of its logs, a stopped Docker daemon included (`docker compose version`
 * answers without it). Each class fails once at its end when the fixture's logger file of a PHP service gained a line:
 * the package reported a failure of its own. A line logged after a class's last read is counted for the next class,
 * and after the last class it is not read.
 *
 * @phpstan-import-type StoredRequest from Receiver
 * @phpstan-type LoggerLine array{level: string, message: string, exception: ?string, uri: ?string}
 */
abstract class WebTestCase extends TestCase
{
    /** The phases every context but a late boot starts with, in order (docs/phases.md). */
    protected const array TRUNK = ['wp.bootstrap', 'wp.plugins', 'wp.theme', 'wp.init', 'wp.loaded'];

    /** What the shutdown flag prints at the end of the body: the shutdown action's last callback, then a plugin's shutdown function. */
    protected const string SHUTDOWN_MARKERS = "\n<!-- wpobs:shutdown-action -->\n<!-- wpobs:shutdown-function -->";

    /** Where the spool flag's spool writes: one volume in fpm and wpcli, another in apache (compose.yaml). */
    protected const string SPOOL_DIRECTORY = '/var/spool/wpobs';

    /** The services whose PHP boots the package, each writing the fixture's logger into its own LOGGER_FILE. */
    private const array PHP_SERVICES = ['fpm', 'apache', 'wpcli'];

    private const string LOGGER_FILE = '/tmp/wpobs.log';

    private const int POLL_INTERVAL_MICROSECONDS = 20_000;

    /** How long the start waits for the Collector's health_check, polled from the host after `up --wait`. */
    private const float HEALTH_CHECK_TIMEOUT_SECONDS = 30.0;

    protected HttpClient $client;

    protected Receiver $receiver;

    private static ?Compose $compose = null;

    /** Why the stack cannot serve this process: a skip without Docker, a failure otherwise; null once it started. */
    private static ?string $skipped = null;

    private static ?string $failure = null;

    /** @var array<string, string> `127.0.0.1:{port}` by service */
    private static array $addresses = [];

    /** @var array<string, int> the lines of each PHP service's logger file, as last read */
    private static array $loggerLines = [];

    /** @var array<string, string> an administrator's Cookie header, by class and server */
    private static array $cookies = [];

    /**
     * The two servers, by name: their addresses are read when the test runs, since PHPUnit calls a provider before any
     * fixture method.
     *
     * @return array<string, array{string}>
     */
    public static function servers(): array
    {
        return [
            'nginx' => ['nginx'],
            'apache' => ['apache'],
        ];
    }

    /**
     * The host name PHP reads in $server's service: the resource's host.name, and what a spooled resource's identity is
     * computed from.
     */
    protected function getHostName(string $server): string
    {
        [$exitCode, $output, $errors] = self::getCompose()->exec($server === 'nginx' ? 'fpm' : 'apache', ['php', '-r', 'echo gethostname();']);
        $this->assertSame(0, $exitCode, $errors);

        return $output;
    }

    /** The stack of this checkout, started. */
    protected static function getCompose(): Compose
    {
        self::start();

        return self::$compose ?? throw new \LogicException('The stack did not start.');
    }

    /** A random sampled or unsampled trace context: what a test sends as the parent of the request it reads. */
    protected static function createSpanContext(bool $sampled = true): SpanContext
    {
        return new SpanContext(TraceId::generate(), SpanId::generate(), $sampled);
    }

    /**
     * The spans of the traces requests from one source, in their order.
     *
     * @param list<StoredRequest>       $requests
     * @param 'package'|'collector'     $source
     * @return list<array<string, mixed>>
     */
    protected static function spans(array $requests, string $source = 'package'): array
    {
        return self::getItems($requests, $source, 'traces', 'resourceSpans', 'scopeSpans', 'spans');
    }

    /**
     * The log records of the logs requests from one source, in their order.
     *
     * @param list<StoredRequest>   $requests
     * @param 'package'|'collector' $source
     * @return list<array<string, mixed>>
     */
    protected static function records(array $requests, string $source = 'package'): array
    {
        return self::getItems($requests, $source, 'logs', 'resourceLogs', 'scopeLogs', 'logRecords');
    }

    /**
     * The metrics of the metrics requests from one source, in their order: each with its name, its unit and its data
     * points under `histogram` or `sum`. The Collector forwards a running total several times and not always in order:
     * read a forwarded series by its largest count, never by its last arrival.
     *
     * @param list<StoredRequest>   $requests
     * @param 'package'|'collector' $source
     * @return list<array<string, mixed>>
     */
    protected static function metrics(array $requests, string $source = 'package'): array
    {
        return self::getItems($requests, $source, 'metrics', 'resourceMetrics', 'scopeMetrics', 'metrics');
    }

    /**
     * The resources of one signal's requests from one source, each as its attribute map, in their order.
     *
     * @param list<StoredRequest>         $requests
     * @param 'traces'|'logs'|'metrics'   $signal
     * @param 'package'|'collector'       $source
     * @return list<array<string, mixed>>
     */
    protected static function resources(array $requests, string $signal, string $source = 'package'): array
    {
        $key = ['traces' => 'resourceSpans', 'logs' => 'resourceLogs', 'metrics' => 'resourceMetrics'][$signal];
        $resources = [];
        foreach (self::filter($requests, $signal, $source) as $request) {
            self::assertIsArray($request['body']);
            foreach ((array) ($request['body'][$key] ?? []) as $resource) {
                self::assertIsArray($resource);
                $resources[] = self::attributes((array) ($resource['resource'] ?? []));
            }
        }

        return $resources;
    }

    /**
     * The OTLP attributes of a span, a record or a resource as a map: int64 values as integers, arrays as lists.
     *
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    protected static function attributes(array $item): array
    {
        return \array_map(self::decodeValue(...), self::getRawAttributes($item));
    }

    /**
     * The OTLP attributes of a span, a record or a resource as a map of their AnyValue, undecoded.
     *
     * @param array<string, mixed> $item
     * @return array<string, array<mixed>>
     */
    protected static function getRawAttributes(array $item): array
    {
        $attributes = [];
        foreach ((array) ($item['attributes'] ?? []) as $attribute) {
            self::assertIsArray($attribute);
            self::assertIsString($attribute['key'] ?? null);
            self::assertIsArray($attribute['value'] ?? null);
            $attributes[$attribute['key']] = $attribute['value'];
        }

        return $attributes;
    }

    /**
     * The span whose parent is the span the test sent: the root.
     *
     * @param list<array<string, mixed>> $spans
     * @return array<string, mixed>
     */
    protected static function root(array $spans, SpanContext $parent): array
    {
        $roots = \array_values(\array_filter($spans, static fn (array $span): bool => ($span['parentSpanId'] ?? null) === $parent->spanId->toString()));
        self::assertCount(1, $roots, 'one span has the sent span as its parent');

        return $roots[0];
    }

    /**
     * The children of a span, in the order they started.
     *
     * @param list<array<string, mixed>> $spans
     * @param array<string, mixed>       $parent
     * @return list<array<string, mixed>>
     */
    protected static function children(array $spans, array $parent): array
    {
        $children = \array_values(\array_filter($spans, static fn (array $span): bool => ($span['parentSpanId'] ?? null) === $parent['spanId']));
        \usort($children, static fn (array $first, array $second): int => (int) $first['startTimeUnixNano'] <=> (int) $second['startTimeUnixNano']);

        return $children;
    }

    /**
     * The one span named $name.
     *
     * @param list<array<string, mixed>> $spans
     * @return array<string, mixed>
     */
    protected static function span(array $spans, string $name): array
    {
        $named = \array_values(\array_filter($spans, static fn (array $span): bool => ($span['name'] ?? null) === $name));
        self::assertCount(1, $named, 'one span named ' . $name);

        return $named[0];
    }

    /**
     * @param list<array<string, mixed>> $spans
     * @return list<mixed> their names, in their order
     */
    protected static function names(array $spans): array
    {
        return \array_column($spans, 'name');
    }

    /**
     * The stored requests from one source, of one signal or of all.
     *
     * @param list<StoredRequest>   $requests
     * @param 'package'|'collector' $source
     * @return list<StoredRequest>
     */
    protected static function filter(array $requests, ?string $signal = null, string $source = 'package'): array
    {
        return \array_values(\array_filter($requests, static fn (array $request): bool => $request['source'] === $source && ($signal === null || $request['signal'] === $signal)));
    }

    /**
     * Whether a source's traces and logs requests are both stored and answered.
     *
     * @param list<StoredRequest>   $requests
     * @param 'package'|'collector' $source
     */
    protected static function isAnswered(array $requests, string $source): bool
    {
        foreach (['traces', 'logs'] as $signal) {
            $answered = \array_filter(self::filter($requests, $signal, $source), static fn (array $request): bool => $request['answered_at'] !== null);
            if ($answered === []) {
                return false;
            }
        }

        return true;
    }

    /** The `traceparent` field of the response's Server-Timing header, read from its lines as sent; null without one. */
    protected static function getTraceparent(ResponseInterface $response): ?string
    {
        foreach ($response->getHeader('Server-Timing') as $line) {
            if (\preg_match('/(?:^|,)\s*traceparent;desc="([^"]*)"/', $line, $matches) === 1) {
                return $matches[1];
            }
        }

        return null;
    }

    protected function setUp(): void
    {
        self::start();
        $this->client = new HttpClient();
        $this->receiver = new Receiver($this->client, 'http://' . self::$addresses['receiver']);
    }

    protected function tearDown(): void
    {
        if (isset($this->receiver)) {
            $this->receiver->release();
            // A Collector that never gives up would otherwise keep a queued refusal coming back.
            $this->receiver->reset();
        }
    }

    /**
     * Fails the class once, at its end, when a PHP service's logger file gained a line since it was last read: the
     * package logged a failure of its own while the class ran.
     */
    #[AfterClass]
    public static function assertLoggerFilesUnchanged(): void
    {
        if (!self::$compose instanceof Compose) {
            return;
        }
        $lines = [];
        foreach (self::PHP_SERVICES as $service) {
            $logged = self::readLoggerFile($service);
            $lines = [...$lines, ...\array_map(static fn (string $line): string => $service . ': ' . $line, \array_slice($logged, self::$loggerLines[$service] ?? 0))];
            self::$loggerLines[$service] = \count($logged);
        }
        self::assertSame([], $lines, 'The package logged while ' . static::class . ' ran.');
    }

    /**
     * Sends a request with the case's flags (the X-Wpobs-Flags header) and a traceparent, $parent's or a random one, and
     * waits for the whole response.
     *
     * @param list<string>            $flags
     * @param array<string, string>   $headers
     */
    protected function request(string $server, string $method, string $uri, array $flags = [], ?SpanContext $parent = null, array $headers = [], ?string $body = null): ResponseInterface
    {
        return $this->requestAsync($server, $method, $uri, $flags, $parent, $headers, $body)->wait();
    }

    /**
     * The same request, left pending.
     *
     * @param list<string>            $flags
     * @param array<string, string>   $headers
     */
    protected function requestAsync(string $server, string $method, string $uri, array $flags = [], ?SpanContext $parent = null, array $headers = [], ?string $body = null): Promise
    {
        $headers['traceparent'] = ($parent ?? self::createSpanContext())->toTraceparent();
        if ($flags !== []) {
            $headers['X-Wpobs-Flags'] = \implode(',', $flags);
        }

        return $this->client->requestAsync($method, 'http://' . self::getAddress($server) . $uri, $headers, $body);
    }

    /**
     * An administrator's session on $server, opened through wp-login.php once per class: the value of a Cookie header.
     * Each server has its own site address, so its own cookies.
     */
    protected function loginUser(string $server): string
    {
        $key = static::class . ' ' . $server;
        if (!isset(self::$cookies[$key])) {
            $response = $this->request($server, 'POST', '/wp-login.php', headers: [
                'Content-Type' => 'application/x-www-form-urlencoded',
                'Cookie' => 'wordpress_test_cookie=WP%20Cookie%20check',
            ], body: \http_build_query(['log' => 'admin', 'pwd' => 'password', 'testcookie' => '1', 'redirect_to' => '/wp-admin/']));
            $this->assertSame(302, $response->getStatusCode(), 'the login redirects: ' . \substr((string) $response->getBody(), 0, 500));
            $cookies = [];
            foreach ($response->getHeader('Set-Cookie') as $line) {
                [$pair] = \explode(';', $line, 2);
                [$name, $value] = \explode('=', $pair, 2) + [1 => ''];
                if (!\in_array($value, ['', '+', 'deleted'], true)) {
                    $cookies[$name] = $name . '=' . $value;
                }
            }
            $this->assertNotSame([], \array_filter(\array_keys($cookies), static fn (string $name): bool => \str_starts_with($name, 'wordpress_logged_in_')), 'the login sets the logged-in cookie');
            self::$cookies[$key] = \implode('; ', $cookies);
        }

        return self::$cookies[$key];
    }

    /**
     * Polls the receiver for the requests of $parent's trace every 20 ms until $until accepts them, and fails after
     * $timeout seconds. Without $until: until a traces request from the package is stored and answered. $until may
     * look at anything else that moves meanwhile, a pending response for one.
     *
     * @param ?callable(list<StoredRequest>): bool $until
     * @return list<StoredRequest>
     */
    protected function waitFor(SpanContext $parent, ?callable $until = null, float $timeout = 5.0): array
    {
        $until ??= static fn (array $requests): bool => \array_filter(
            self::filter($requests, 'traces'),
            static fn (array $request): bool => $request['answered_at'] !== null,
        ) !== [];
        $deadline = \hrtime(true) + (int) ($timeout * 1e9);
        do {
            $requests = $this->receiver->getRequests($parent->traceId->toString());
            if ($until($requests)) {
                return $requests;
            }
            \usleep(self::POLL_INTERVAL_MICROSECONDS);
        } while (\hrtime(true) < $deadline);

        self::fail(\sprintf(
            'Waited %.1f s for the requests of trace %s; the receiver holds: %s',
            $timeout,
            $parent->traceId->toString(),
            \json_encode(\array_map(static fn (array $request): string => \sprintf('%s %s %s', $request['source'], $request['signal'], $request['answered_at'] === null ? 'held' : 'answered'), $requests)),
        ));
    }

    /**
     * Polls the logger file of the PHP service behind $server (fpm for nginx) every 20 ms until the lines it gained
     * since it was last read satisfy $until, by default one line, then takes them as read, so that the end-of-class
     * check does not count them, and returns them decoded. Fails after $timeout seconds with the lines gained. For a
     * case that must make the package log; whether it logged nothing else is the end-of-class check's to say. Each poll
     * moves the test's pending requests too, as a receiver read does in waitFor(): reading the file does not use the
     * client.
     *
     * @param 'nginx'|'apache'|'wpcli'              $server
     * @param ?callable(list<LoggerLine>): bool $until
     * @return list<LoggerLine>
     */
    protected function waitForLoggerLines(string $server, ?callable $until = null, float $timeout = 5.0): array
    {
        $service = $server === 'nginx' ? 'fpm' : $server;
        $until ??= static fn (array $lines): bool => $lines !== [];
        $deadline = \hrtime(true) + (int) ($timeout * 1e9);
        do {
            $logged = self::readLoggerFile($service);
            $lines = \array_map(
                static fn (string $line): array => \json_decode($line, true, flags: \JSON_THROW_ON_ERROR),
                \array_slice($logged, self::$loggerLines[$service] ?? 0),
            );
            /** @var list<LoggerLine> $lines */
            if ($until($lines)) {
                self::$loggerLines[$service] = \count($logged);

                return $lines;
            }
            $this->client->tick();
            \usleep(self::POLL_INTERVAL_MICROSECONDS);
        } while (\hrtime(true) < $deadline);

        self::fail(\sprintf('Waited %.1f s for the lines of the logger of %s; it gained: %s', $timeout, $service, \json_encode($lines)));
    }

    /**
     * One `wp observability flush` in the wpcli service, which drains the fpm service's spool (the two share its volume),
     * or with $spool spool-redis the Redis spool every server writes to: the spool's flag, then $flags, which give the
     * drain its endpoint and its signals as they gave the requests theirs. Metrics are always on for a drain: the spool
     * holds what every case wrote, and a drain that exports no metrics leaves their windows and says so in the logger.
     * The run is a child of $parent through TRACEPARENT, else of a random context; it sends its own telemetry directly.
     *
     * @param list<string>          $flags
     * @param 'spool'|'spool-redis' $spool
     * @return array{int, string, string} exit code, stdout, stderr
     */
    protected function flush(array $flags = [], ?SpanContext $parent = null, string $spool = 'spool'): array
    {
        return self::getCompose()->exec('wpcli', ['wp', 'observability', 'flush'], [
            'WPOBS_FLAGS' => \implode(',', \array_unique([$spool, 'metrics', ...$flags])),
            'TRACEPARENT' => ($parent ?? self::createSpanContext())->toTraceparent(),
        ]);
    }

    /**
     * Runs the drain of $server's spool, one run at a time, until $until accepts the receiver's requests of $parent's
     * trace, and fails after $timeout seconds. A segment is handed out once its window is over (one second under the
     * spool flag), so the first runs may find nothing to send. On nginx a run is flush(), or with $cron a request to
     * wp-cron.php; on apache always a request to wp-cron.php, the wpcli service having no access to its spool, unless
     * $spool is spool-redis: one Redis spool for every server, which the command drains on both. Before
     * each wp-cron.php request the drain's event and core's cron lock are removed, so that the request's init schedules
     * the event due at once and the request runs it (each run schedules the next a minute ahead, which would not be due
     * yet). Under PHP-FPM wp-cron.php hands its response over before it runs anything: the run goes on while the next
     * poll reads the receiver. Without $until: until a traces request is stored and answered.
     *
     * @param 'nginx'|'apache'                     $server
     * @param ?callable(list<StoredRequest>): bool $until
     * @param list<string>                         $flags  the drain's, beside the spool's flag
     * @param 'spool'|'spool-redis'                 $spool  the spool's flag, which the requests were given
     * @return array{list<StoredRequest>, list<array{int, string, string}>} the requests, and each command's exit code,
     *                                                                       stdout and stderr in order (none for wp-cron.php)
     */
    protected function drain(string $server, SpanContext $parent, ?callable $until = null, array $flags = [], bool $cron = false, float $timeout = 10.0, string $spool = 'spool'): array
    {
        $until ??= static fn (array $requests): bool => \array_filter(
            self::filter($requests, 'traces'),
            static fn (array $request): bool => $request['answered_at'] !== null,
        ) !== [];
        $runs = [];
        $hasCommand = !$cron && ($server === 'nginx' || $spool === 'spool-redis');
        $deadline = \hrtime(true) + (int) ($timeout * 1e9);
        do {
            if ($hasCommand) {
                $runs[] = $this->flush($flags, spool: $spool);
            }
            if (!$hasCommand) {
                $this->runCron($server, $flags, $spool);
            }
            $requests = $this->receiver->getRequests($parent->traceId->toString());
            if ($until($requests)) {
                return [$requests, $runs];
            }
            \usleep(self::POLL_INTERVAL_MICROSECONDS);
        } while (\hrtime(true) < $deadline);

        self::fail(\sprintf(
            'Drained %s for %.1f s and waited for the requests of trace %s; the receiver holds: %s; the commands said: %s',
            $server,
            $timeout,
            $parent->traceId->toString(),
            \json_encode(\array_map(static fn (array $request): string => \sprintf('%s %s %s', $request['source'], $request['signal'], $request['answered_at'] === null ? 'held' : $request['status']), $requests)),
            \json_encode(\array_slice($runs, -2)),
        ));
    }

    /**
     * The stored requests that carry no trace id: what an export with no span and no record would leave. A case that
     * asserts a missing request counts them before and after, since the receiver indexes everything else by trace id.
     *
     * @return list<StoredRequest>
     */
    protected function getRequestsWithoutTraceId(): array
    {
        // Filtered by the receiver: every stored body would have to be decoded here otherwise.
        return $this->receiver->getRequests('');
    }

    /**
     * Restarts a service of the stack with its volumes (Compose::restart()), reads the published addresses again, since
     * a restart changes a published port, and returns once the Collector's health check answers. For the Collector: a
     * test's Receiver keeps the address it was built with.
     */
    protected static function restart(string $service): void
    {
        $compose = self::getCompose();
        $compose->restart($service);
        self::readAddresses($compose);
        self::waitForCollector(new HttpClient());
    }

    /**
     * Where a server, or another published service (receiver, collector), answers on the host.
     *
     * @return string `127.0.0.1:{port}`
     */
    protected static function getAddress(string $server): string
    {
        return self::$addresses[$server] ?? throw new \InvalidArgumentException(\sprintf('No server "%s": nginx or apache.', $server));
    }

    /**
     * Starts the stack once per process, or remembers why it cannot: a skip without Docker (a failure when the CI
     * variable is not empty), a failure for anything else.
     */
    private static function start(): void
    {
        if (!self::$compose instanceof Compose && self::$skipped === null && self::$failure === null) {
            try {
                self::$compose = self::createStack();
            } catch (\Throwable $exception) {
                self::$failure = $exception instanceof \RuntimeException ? $exception->getMessage() : $exception::class . ': ' . $exception->getMessage();
            }
        }
        if (self::$failure !== null) {
            self::fail(self::$failure);
        }
        if (self::$skipped !== null) {
            self::markTestSkipped(self::$skipped);
        }
    }

    private static function createStack(): ?Compose
    {
        if (!Compose::isSupported()) {
            // Only locally: in CI a skip would leave the suite unrun unnoticed. CI= (empty) is not CI.
            if ((string) \getenv('CI') !== '') {
                throw new \RuntimeException('The HTTP suite needs Docker with Compose v2, and the CI variable is not empty.');
            }
            self::$skipped = 'The HTTP suite needs Docker with Compose v2.';

            return null;
        }
        if (!\is_file(__DIR__ . '/../../tmp/http/vendor/autoload.php')) {
            throw new \RuntimeException("The site's dependencies are not installed: run composer test:http, which installs them.");
        }
        $compose = Compose::create();
        $compose->up();
        try {
            self::readAddresses($compose);
            self::waitForCollector(new HttpClient());
            self::checkCore($compose);
            self::install($compose);
            (new Receiver(new HttpClient(), 'http://' . self::$addresses['receiver']))->clear();
            foreach (self::PHP_SERVICES as $service) {
                self::$loggerLines[$service] = \count(self::readLoggerFile($service, $compose));
            }
        } catch (\Throwable $exception) {
            $message = $exception instanceof \RuntimeException ? $exception->getMessage() : $exception::class . ': ' . $exception->getMessage();

            throw new \RuntimeException($message . "\nEnd of the stack's logs:\n" . $compose->logs(), $exception->getCode(), previous: $exception);
        }

        return $compose;
    }

    /** Where each published service answers on the host. The receiver's API port, not the one that holds OTLP requests. */
    private static function readAddresses(Compose $compose): void
    {
        foreach (['nginx' => 80, 'apache' => 80, 'receiver' => 8080, 'collector' => 13133] as $service => $port) {
            self::$addresses[$service] = $compose->port($service, $port);
        }
    }

    /**
     * Fails when a server's volume holds another WordPress than its image: the images copy core only into an empty
     * volume, so a stack started with another WP_VERSION or LOCAL_PHP keeps its first core. WP-CLI runs on the fpm
     * service's volume.
     */
    private static function checkCore(Compose $compose): void
    {
        $script = 'include "/usr/src/wordpress/wp-includes/version.php"; $image = $wp_version;'
            . ' include "/var/www/html/wp-includes/version.php"; echo $image, " ", $wp_version;'
            . ' exit(md5_file("/usr/src/wordpress/wp-includes/version.php") === md5_file("/var/www/html/wp-includes/version.php") ? 0 : 1);';
        foreach (['fpm', 'apache'] as $service) {
            [$exitCode, $output, $errors] = $compose->exec($service, ['php', '-r', $script]);
            if ($exitCode === 0) {
                continue;
            }
            [$image, $volume] = \explode(' ', $output, 2) + [1 => '?'];
            throw new \RuntimeException(\sprintf(
                "The %s service's volume holds WordPress %s, its image WordPress %s: the volume comes from a stack started with another WP_VERSION or LOCAL_PHP. Run composer test:stop, then the suite again.%s",
                $service,
                $volume,
                $image,
                $errors !== '' ? "\n" . $errors : '',
            ));
        }
    }

    /** The Collector has no shell for a Compose health check: its health_check extension answers once it is ready. */
    private static function waitForCollector(HttpClient $client): void
    {
        $deadline = \hrtime(true) + (int) (self::HEALTH_CHECK_TIMEOUT_SECONDS * 1e9);
        do {
            try {
                if ($client->request('GET', 'http://' . self::$addresses['collector'] . '/')->getStatusCode() === 200) {
                    return;
                }
            } catch (\RuntimeException) {
                // Not listening yet.
            }
            \usleep(self::POLL_INTERVAL_MICROSECONDS);
        } while (\hrtime(true) < $deadline);

        throw new \RuntimeException(\sprintf("The Collector's health check did not answer within %.0f s.", self::HEALTH_CHECK_TIMEOUT_SECONDS));
    }

    /**
     * Installs the site when it is not, with the package disabled so that the install exports nothing: pretty
     * permalinks and Twenty Twenty-Five, since the default theme moves with WordPress. The database is never restored:
     * the tests write nothing they share.
     */
    private static function install(Compose $compose): void
    {
        $env = ['OTEL_SDK_DISABLED' => 'true'];
        [$exitCode, , $errors] = $compose->exec('wpcli', ['wp', 'core', 'is-installed'], $env);
        if ($exitCode === 0) {
            return;
        }
        if ($exitCode !== 1) {
            throw new \RuntimeException("wp core is-installed failed:\n" . $errors);
        }
        $commands = \implode(' && ', [
            'wp core install --url=http://localhost --title=wpobs-http --admin_user=admin --admin_password=password --admin_email=admin@example.org --skip-email',
            "wp rewrite structure '/%postname%/'",
            'wp theme activate twentytwentyfive',
        ]);
        [$exitCode, $output, $errors] = $compose->exec('wpcli', ['sh', '-c', $commands], $env);
        if ($exitCode !== 0) {
            throw new \RuntimeException(\sprintf("The site's install failed (exit code %d):\n%s", $exitCode, \trim($output . "\n" . $errors)));
        }
    }

    /**
     * One request to wp-cron.php on $server with the spool's flag and $flags, once the drain's event and core's cron lock
     * are gone from the database every server shares: removed by WP-CLI with the package off, so that the removal exports
     * nothing.
     *
     * @param list<string>          $flags
     * @param 'spool'|'spool-redis' $spool
     */
    private function runCron(string $server, array $flags, string $spool): void
    {
        $script = \sprintf('wp_clear_scheduled_hook("%s"); delete_transient("doing_cron");', CronScheduler::HOOK);
        [$exitCode, , $errors] = self::getCompose()->exec('wpcli', ['wp', 'eval', $script], ['OTEL_SDK_DISABLED' => 'true']);
        $this->assertSame(0, $exitCode, $errors);
        // Metrics always on, as for flush().
        $response = $this->request($server, 'GET', '/wp-cron.php', \array_values(\array_unique([$spool, 'metrics', ...$flags])));
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
    }

    /** @return list<string> the lines of a PHP service's logger file, none when it does not exist */
    private static function readLoggerFile(string $service, ?Compose $compose = null): array
    {
        [$exitCode, $output, $errors] = ($compose ?? self::getCompose())->exec($service, ['sh', '-c', 'if [ -f ' . self::LOGGER_FILE . ' ]; then cat ' . self::LOGGER_FILE . '; fi']);
        if ($exitCode !== 0) {
            throw new \RuntimeException(\sprintf("The logger file of %s could not be read:\n%s", $service, $errors));
        }

        return \array_values(\array_filter(\explode("\n", $output), static fn (string $line): bool => $line !== ''));
    }

    /**
     * @param list<StoredRequest> $requests
     * @return list<array<string, mixed>>
     */
    private static function getItems(array $requests, string $source, string $signal, string $resourceKey, string $scopeKey, string $itemKey): array
    {
        $items = [];
        foreach ($requests as $request) {
            if ($request['source'] !== $source || $request['signal'] !== $signal || !\is_array($request['body'])) {
                continue;
            }
            foreach ((array) ($request['body'][$resourceKey] ?? []) as $resource) {
                foreach ((array) ($resource[$scopeKey] ?? []) as $scope) {
                    foreach ((array) ($scope[$itemKey] ?? []) as $item) {
                        self::assertIsArray($item);
                        $items[] = $item;
                    }
                }
            }
        }

        return $items;
    }

    /** @param array<mixed> $value an OTLP AnyValue */
    private static function decodeValue(array $value): mixed
    {
        return match (\array_key_first($value)) {
            'intValue' => (int) $value['intValue'],
            'arrayValue' => \array_map(self::decodeValue(...), (array) ($value['arrayValue']['values'] ?? [])),
            default => \current($value),
        };
    }
}
