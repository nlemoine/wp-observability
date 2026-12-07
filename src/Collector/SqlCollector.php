<?php

declare(strict_types=1);

namespace n5s\WpObservability\Collector;

use n5s\WpObservability\Clock\ClockInterface;
use n5s\WpObservability\Database\SqlStatementInfo;
use n5s\WpObservability\Database\SqlStatementSanitizer;
use n5s\WpObservability\Hook\HooksInterface;
use n5s\WpObservability\Logs\Channel;
use n5s\WpObservability\Logs\ChannelLogger;
use n5s\WpObservability\Logs\Severity;
use n5s\WpObservability\Metrics\Histogram;
use n5s\WpObservability\Metrics\Meter;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\ErrorType;
use n5s\WpObservability\Trace\ExceptionMessageSanitizer;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\SpansLimit;
use n5s\WpObservability\Trace\StatusData;
use n5s\WpObservability\Trace\Tracer;

/**
 * Reads each SQL query once, for two consumers, each optional: a span, on the SQL-sampled fraction of exported traces
 * (the spans limit given), and a point of db.client.operation.duration, on every request when the site asked for the
 * SQL metric (the meter given). Durations exist only under SAVEQUERIES: when it is undefined at the boot, it is defined
 * there, in wp-config.php, where a site defines it; a define() written below the boot call comes too late (PHP's
 * "already defined" warning, the package's value stays). Every query is then read from log_query_custom_data, which
 * core's wpdb::log_query() fires with the SQL and its duration. The text is sanitized, the span attributed to the code that ran the query. A database drop-in
 * that never calls log_query() (SQLite Database Integration before 2.2.0) produces no span and no point; the root's
 * query count stays exact. From 2.2.0 on that drop-in calls it, on a handle that is no mysqli (db.system.name
 * other_sql). Named after Laps' Sql_Collector.
 *
 * - One measurement: the point's value is the span's end minus its start, in seconds, so the two cannot disagree. The
 *   limit and the db minimum decide the span only: a query they refuse is still measured, and a measured query that
 *   makes no span takes no backtrace and consumes nothing.
 * - A point carries db.system.name, db.namespace, the summary, the operation, the single table and, for a failed query,
 *   the error number, as the span does, and nothing else: no text, no server, no caller.
 * - With the metric, a SAVEQUERIES defined as false above the boot call stops it, and one warning says so.
 * - Nothing once the tracer has ended.
 * - The db log channel (the recorder given) reads nothing per query: end() reads, once, what WordPress kept of the
 *   failed queries and of its connection. Built for the channel alone, the collector registers no hook and leaves
 *   SAVEQUERIES as it is.
 */
final class SqlCollector implements CollectorInterface
{
    /** wpdb and its subclasses (QM_DB, HyperDB, LudicrousDB, a db.php class) are never the caller. */
    private const array INFRASTRUCTURE_CLASSES = ['wpdb'];

    /**
     * The charsets MySQL flags escape_with_backslash_is_dangerous: a multibyte character may end in 0x5C, which the
     * sanitizer, reading bytes, would take for an escape, and the value after it would be exported.
     */
    private const array DANGEROUS_CHARSETS = ['big5', 'cp932', 'gb18030', 'gbk', 'sjis'];

    /** What a point keeps of the connection: no server.*, which repeats the resource on every point. */
    private const array POINT_CONNECTION_KEYS = ['db.system.name' => true, 'db.namespace' => true];

    /** The convention's boundaries for db.client.operation.duration, in seconds (semantic conventions, main). */
    public const array EXPLICIT_BUCKET_BOUNDARIES = [0.001, 0.0025, 0.005, 0.01, 0.025, 0.05, 0.1, 0.25, 0.5, 1, 2.5, 5, 10];

    /**
     * The entries of $EZSQL_ERROR end() reads at most, the distinct failures the recorder keeps: a loop of failing
     * queries fills the global without bound, and each entry read is one pass of the statement sanitizer.
     */
    private const int ERROR_COUNT_LIMIT = ChannelLogger::RECORD_COUNT_LIMIT;

    /**
     * The bytes of a failed statement end() sanitizes, eight times the text it exports, the message rule's
     * ExceptionMessageSanitizer::MAX_INPUT_LENGTH: a bulk insert of a megabyte that fails a hundred times would cost a
     * second before the response is handed over. The tables come first in a statement, so the summary keeps them; a
     * literal the cut opens is read as a literal to the end, so nothing of its value is exported. Two statements that
     * differ only past it are one failure, as two that differ past the exported text already were.
     */
    private const int MAX_INPUT_LENGTH = 8 * SqlStatementSanitizer::MAX_TEXT_LENGTH;

    /** @var \Closure(string): bool */
    private readonly \Closure $defined;

    /** @var \Closure(string, bool): mixed */
    private readonly \Closure $define;

    /** @var \Closure(mixed): int */
    private readonly \Closure $errno;

    /** @var \Closure(string): mixed */
    private readonly \Closure $constant;

    /** @var \Closure(): array{int, string} */
    private readonly \Closure $connectError;

    /** The request's, given at register(): end() records under its root. */
    private ?Tracer $tracer = null;

    /** db.client.operation.duration, without a meter none. */
    private readonly ?Histogram $duration;

    /** @var ?array<string, int|string> the connection's attributes, read at the first query */
    private ?array $connection = null;

    /** Whether the connection's charset is one of DANGEROUS_CHARSETS, read with the connection: no statement is exported. */
    private bool $isCharsetDangerous = false;

    /**
     * @param ?SpansLimit $limit the span consumer, without it no span
     * @param ?Meter $meter the metric consumer, without it no measurement
     * @param ?callable(string): bool $defined defaults to defined()
     * @param ?callable(string, bool): mixed $define defaults to define(); both injectable: a constant defined in a test process stays for every later test
     * @param ?callable(mixed): int $errno the error number of the last query on a connection handle; defaults to mysqli_errno() on a mysqli, else 0
     * @param ?callable(string): mixed $constant defaults to constant(), read only for a defined SAVEQUERIES with a meter
     * @param ?Rescue $rescue says the line for a false SAVEQUERIES with a meter; without it nothing is said
     * @param ?ChannelLogger $logger the db channel's recorder, when the channel is on
     * @param ExceptionMessageSanitizer $messageSanitizer the message rule, for MySQL's text in a record of the channel
     * @param ?callable(): array{int, string} $connectError the error number and text of the last connection attempt;
     *                                                     defaults to mysqli_connect_errno() and mysqli_connect_error(),
     *                                                     the ones wpdb::bail() reads, 0 and '' without mysqli
     */
    public function __construct(
        private readonly HooksInterface $hooks,
        private readonly ClockInterface $clock,
        private readonly ?SpansLimit $limit,
        private readonly BacktraceFactory $backtraces,
        ?Meter $meter = null,
        private readonly SqlStatementSanitizer $sanitizer = new SqlStatementSanitizer(),
        ?callable $defined = null,
        ?callable $define = null,
        ?callable $errno = null,
        ?callable $constant = null,
        private readonly ?Rescue $rescue = null,
        private readonly ?ChannelLogger $logger = null,
        private readonly ExceptionMessageSanitizer $messageSanitizer = new ExceptionMessageSanitizer(),
        ?callable $connectError = null,
    ) {

        $this->defined = $defined === null ? \defined(...) : $defined(...);
        $this->define = $define === null ? \define(...) : $define(...);
        $this->errno = $errno === null
            ? static fn (mixed $dbh): int => $dbh instanceof \mysqli ? \mysqli_errno($dbh) : 0 // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_errno -- the error of the query wpdb just ran; wpdb has no getter for it before query() returns.
            : $errno(...);
        $this->constant = $constant === null ? \constant(...) : $constant(...);
        $this->duration = $meter?->createHistogram('db.client.operation.duration', self::EXPLICIT_BUCKET_BOUNDARIES, 's', 'Duration of database client operations.');
        $this->connectError = $connectError === null
            ? static fn (): array => \function_exists('mysqli_connect_errno') ? [\mysqli_connect_errno(), (string) \mysqli_connect_error()] : [0, ''] // phpcs:ignore WordPress.DB.RestrictedFunctions -- what wpdb::bail() reads of a connection that failed; wpdb keeps no number.
            : $connectError(...);
    }

    public function register(Tracer $tracer): void
    {
        $this->tracer = $tracer;
        // Nothing to feed: no hook, and SAVEQUERIES stays as the site left it.
        if (!$this->limit instanceof SpansLimit && !$this->duration instanceof Histogram) {
            return;
        }
        // At the boot, not on a hook: a wp-config.php that defines SAVEQUERIES as false below the boot call would
        // otherwise turn the detail off. A constant defined above it, true or false, wins.
        if (!($this->defined)('SAVEQUERIES')) {
            ($this->define)('SAVEQUERIES', true);
        } elseif ($this->duration instanceof Histogram && !($this->constant)('SAVEQUERIES')) {
            // core's own test (wpdb::_do_query()): a falsy value logs no query, and the metric gets none.
            $this->rescue?->warning('[wp-observability] Bootstrap::withSqlQueriesMetrics() is ignored: SAVEQUERIES is defined as false, so WordPress logs no query and db.client.operation.duration is not sent.');
        }
        // First at its priority: the clock is read closest to the end of the query. The arguments are the custom
        // data (the filtered value, left as it is), the SQL and its duration in seconds.
        $this->hooks->addFilterSideEffect('log_query_custom_data', function (mixed ...$arguments) use ($tracer): void {
            $this->record($tracer, $arguments[1] ?? null, $arguments[2] ?? null);
        }, \PHP_INT_MIN, 3);
    }

    /**
     * Called among the ends of ShutdownHandler::handleShutdown(), before the recorder's: with the db channel, the
     * connection that could not be made or was lost, then the failed queries, each recorded at the end of the request under the root.
     * WordPress fires no hook for either, and a database that cannot be reached ends the request before any plugin
     * loads: the package, booted from wp-config.php, is the only code that sees it. Nothing without the channel.
     */
    public function end(): void
    {
        $logger = $this->logger;
        $tracer = $this->tracer;
        if (!$logger instanceof ChannelLogger || !$tracer instanceof Tracer) {
            return;
        }
        $wpdb = $GLOBALS['wpdb'] ?? null;
        $spanId = $tracer->getRootSpan()->getSpanId();
        // The connection read first: a handle closed by a direct mysqli_close() makes db_server_info() throw. Its
        // attributes are then other_sql, kept before the handle was asked, so both reads still run without MySQL's
        // text, and the failure is told once the records are kept.
        try {
            $this->connection($wpdb);
        } finally {
            $this->logConnectionError($logger, $wpdb, $spanId);
            $this->logQueryErrors($logger, $wpdb, $spanId);
        }
    }

    /**
     * WordPress has no connection while the last attempt failed (no wpdb, the constructor died with the drop-in
     * db-error.php or under WP_DEBUG_DISPLAY; or an empty handle, a first connection or a reconnection that failed), or
     * wpdb kept the error of its bail(), core's own test before dead_db() (a database it could not select). One record
     * at the Error2 severity, critical: error.type and db.response.status_code are the connection's error number, as on
     * a SQL span; error.type alone is the WP_Error's code when there is no number. The server as wpdb holds it.
     */
    private function logConnectionError(ChannelLogger $logger, mixed $wpdb, SpanId $spanId): void
    {
        $failure = $this->getConnectionFailure($wpdb);
        if ($failure === null) {
            return;
        }
        [$attributes, $text] = $failure;
        $server = \is_object($wpdb) ? \array_diff_key($this->connection($wpdb), self::POINT_CONNECTION_KEYS) : [];
        $message = $this->messageSanitizer->sanitize($text);
        $body = 'Error establishing a database connection' . ($message === '' ? '' : ': ' . $message);
        $logger->log(Channel::Db, Severity::Error2, $body, Attributes::create([...$attributes, ...$server]), 'connection', $spanId);
    }

    /**
     * What WordPress's connection failed with, if it did: the number and text of the last attempt while it has no
     * handle, else the error wpdb::bail() kept (a WP_Error, or its message alone when WP_Error was not loaded yet).
     *
     * @return ?array{array<string, string>, string} the attributes and the text
     */
    private function getConnectionFailure(mixed $wpdb): ?array
    {
        [$errno, $text] = ($this->connectError)();
        $dbh = \is_object($wpdb) && \property_exists($wpdb, 'dbh') ? $wpdb->dbh : null;
        if ($errno !== 0 && ($dbh === null || $dbh === false)) {
            return [['db.response.status_code' => (string) $errno, 'error.type' => (string) $errno], $text];
        }
        $error = \is_object($wpdb) && \property_exists($wpdb, 'error') ? $wpdb->error : null;
        if (!$error instanceof \WP_Error) {
            return \is_string($error) && $error !== '' ? [['error.type' => ErrorType::OTHER], $error] : null;
        }
        // A message that is no string is none.
        $message = $error->get_error_message();

        return [['error.type' => ErrorType::fromCode($error->get_error_code())], \is_string($message) ? $message : ''];
    }

    /**
     * The failed queries wpdb::print_error() kept in $EZSQL_ERROR, the first ERROR_COUNT_LIMIT of them, the others
     * dropped unread: each at the Error severity, with its statement sanitized as on a SQL span, db.system.name and
     * db.namespace, and MySQL's text through the message rule, in core's own line. A failure is its sanitized statement,
     * MySQL's text when nothing of the statement can be exported. The global holds no number, no time and no caller,
     * and the queries a caller had suppressed errors for are among them. The text only on a MySQL or MariaDB connection:
     * a db.php drop-in writes its own there (SQLite Database Integration's holds the whole statement, its bound
     * parameters and a backtrace).
     */
    private function logQueryErrors(ChannelLogger $logger, mixed $wpdb, SpanId $spanId): void
    {
        $errors = $GLOBALS['EZSQL_ERROR'] ?? null;
        if (!\is_array($errors)) {
            return;
        }
        $logger->drop(\count($errors) - self::ERROR_COUNT_LIMIT);
        $isMysql = \in_array($this->connection($wpdb)['db.system.name'] ?? null, ['mysql', 'mariadb'], true);
        foreach (\array_slice($errors, 0, self::ERROR_COUNT_LIMIT) as $error) {
            $query = \is_array($error) ? ($error['query'] ?? null) : null;
            $text = \is_array($error) ? ($error['error_str'] ?? null) : null;
            if (!\is_string($query) || !\is_string($text)) {
                continue;
            }
            // A bounded prefix: the sanitizer's cost follows the length, and the text it exports is cut far below this.
            $statement = $this->statement($this->sanitize($wpdb, \substr($query, 0, self::MAX_INPUT_LENGTH)));
            $message = $isMysql ? $this->messageSanitizer->sanitize($text) : '';
            $parts = \array_filter(['WordPress database error', $message, isset($statement['db.query.text']) ? 'for query ' . $statement['db.query.text'] : ''], static fn (string $part): bool => $part !== '');
            $attributes = [...\array_intersect_key($this->connection($wpdb), self::POINT_CONNECTION_KEYS), ...$statement];
            $logger->log(Channel::Db, Severity::Error, \implode(' ', $parts), Attributes::create($attributes), 'query' . "\0" . ($statement['db.query.text'] ?? $message), $spanId);
        }
    }

    private function record(Tracer $tracer, mixed $query, mixed $seconds): void
    {
        if ($tracer->hasEnded()) {
            return;
        }
        // log_query() is public and the filter can be applied by anyone: a malformed call consumes nothing.
        if (!\is_string($query) || (!\is_int($seconds) && (!\is_float($seconds) || !\is_finite($seconds)))) {
            return;
        }
        // The package clock first, closest to the end of the query; not wpdb's microtime() start: a wall-clock step
        // would break containment in the phases.
        $end = $this->clock->now();
        $wpdb = $GLOBALS['wpdb'] ?? null;
        // The error of the query wpdb just ran, before anything else can use the handle.
        $errno = ($this->errno)(\is_object($wpdb) && \property_exists($wpdb, 'dbh') ? $wpdb->dbh : null);
        // wpdb measures with microtime(): a wall-clock step backwards makes the duration negative. Bounded by the time
        // since the epoch, the start stays a timestamp and the cast never meets a float out of the int range (a
        // warning under PHP 8.5). A negative measure is a duration of zero for the metric: its count stays exact.
        $duration = (int) \min(\max(0.0, \round($seconds * 1e9)), $end);
        $start = null;
        $statement = null;
        // The metric first, before the limit and the minimum: a query they refuse is measured. One start and one
        // reading of the statement, which the span reuses.
        if ($this->duration instanceof Histogram) {
            $start = $this->start($tracer, $end - $duration, $end);
            $statement = $this->statement($this->sanitize($wpdb, $query));
            $point = [...\array_intersect_key($this->connection($wpdb), self::POINT_CONNECTION_KEYS), ...$statement];
            unset($point['db.query.text']);
            $this->duration->record(($end - $start) / 1e9, Attributes::create([...$point, ...$this->error($errno)]));
        }
        // No duration, so no minimum, for a failed query and for a negative measure (a wall-clock step during the query:
        // unmeasured, not short). A refused query costs nothing more than its error number and its point.
        if (!$this->limit instanceof SpansLimit || !$this->limit->consume('db', $errno === 0 && $seconds >= 0 ? $duration : null)) {
            return;
        }
        $statement ??= $this->statement($this->sanitize($wpdb, $query));
        $attributes = [
            ...$this->connection($wpdb),
            ...$statement,
            ...$this->backtraces->create(self::INFRASTRUCTURE_CLASSES)->getAttributes(),
            ...$this->error($errno),
        ];
        // No summary without an operation (an empty or comment-only query, a PCRE failure): OTel's fallback name.
        $name = $statement['db.query.summary'] ?? (string) $attributes['db.system.name'];
        $status = $errno !== 0 ? StatusData::error() : null;
        $tracer->recordSpan($name, $start ?? $this->start($tracer, $end - $duration, $end), $end, SpanKind::Client, Attributes::create($attributes), status: $status);
    }

    /**
     * The statement read once per query, after the connection, whose charset decides whether it can be read at all:
     * nothing of it on a dangerous one.
     */
    private function sanitize(mixed $wpdb, string $query): SqlStatementInfo
    {
        $this->connection($wpdb);

        return $this->isCharsetDangerous ? new SqlStatementInfo('', '', null, null) : $this->sanitizer->sanitize($query);
    }

    /**
     * The error number of a failed query, as a string, under both of its names; nothing for a success. The number only:
     * MySQL copies values into its messages ("Duplicate entry 'bob@example.com'").
     *
     * @return array<string, string>
     */
    private function error(int $errno): array
    {
        return $errno !== 0 ? ['db.response.status_code' => (string) $errno, 'error.type' => (string) $errno] : [];
    }

    /**
     * The start is the one built-in start not read from the package clock: wpdb's microtime() duration, which drifts
     * from hrtime() (a slewed wall clock). Clamped to the start of the span current when the query is logged, which the
     * query cannot have begun before (no hook fires inside a query), so that a slow query inside a work span stays
     * under it rather than falling to the root by the tracer's parent rule; never after the end.
     */
    private function start(Tracer $tracer, int $start, int $end): int
    {
        if (!$tracer->getRootSpan()->isRecording()) {
            return $start;
        }

        return \min($end, \max($start, $tracer->getCurrentSpan()->getStartEpochNanos()));
    }

    /**
     * db.system.name, db.namespace, server.*, and the charset. The connection does not change: read at the first
     * query. Properties by duck typing: wpdb::__get() exposes the protected dbh, dbname and dbhost.
     *
     * @return array<string, int|string>
     */
    private function connection(mixed $wpdb): array
    {
        if ($this->connection !== null) {
            return $this->connection;
        }
        // Kept before the connection is asked: a db_server_info() that throws or queries (a subclass) then costs one
        // span, not every span, and cannot recurse.
        $this->connection = ['db.system.name' => 'other_sql'];
        if (\is_object($wpdb)) {
            // A property, read before the connection is asked: a db_server_info() that throws leaves it decided.
            $this->isCharsetDangerous = \in_array($this->charset($wpdb), self::DANGEROUS_CHARSETS, true);
            $this->connection = ['db.system.name' => $this->system($wpdb), ...$this->database($wpdb), ...$this->server($wpdb)];
        }

        return $this->connection;
    }

    /** The charset wpdb set on the connection (wpdb::set_charset()), lowercased: MySQL's names are case-insensitive. */
    private function charset(object $wpdb): ?string
    {
        $charset = \property_exists($wpdb, 'charset') ? $wpdb->charset : null;

        return \is_string($charset) ? \strtolower($charset) : null;
    }

    /** mysql or mariadb on a mysqli handle; other_sql otherwise, where db_server_info() would be a TypeError. */
    private function system(object $wpdb): string
    {
        $dbh = \property_exists($wpdb, 'dbh') ? $wpdb->dbh : null;
        if (!$dbh instanceof \mysqli || !\method_exists($wpdb, 'db_server_info')) {
            return 'other_sql';
        }
        $info = $wpdb->db_server_info();

        return \is_string($info) && \str_contains($info, 'MariaDB') ? 'mariadb' : 'mysql';
    }

    /** @return array<string, string> */
    private function database(object $wpdb): array
    {
        $name = \property_exists($wpdb, 'dbname') ? $wpdb->dbname : null;

        return \is_string($name) && $name !== '' ? ['db.namespace' => $name] : [];
    }

    /**
     * The host when there is one, else the socket (the conventions' "Unix domain socket name"); the port when given.
     *
     * @return array<string, int|string>
     */
    private function server(object $wpdb): array
    {
        $host = \property_exists($wpdb, 'dbhost') ? $wpdb->dbhost : null;
        if (!\is_string($host) || !\method_exists($wpdb, 'parse_db_host')) {
            return [];
        }
        $parsed = $wpdb->parse_db_host($host);
        if (!\is_array($parsed)) {
            return [];
        }
        $server = [];
        foreach ([$parsed[0] ?? null, $parsed[2] ?? null] as $address) {
            if (\is_string($address) && $address !== '') {
                $server['server.address'] = $address;

                break;
            }
        }
        $port = $parsed[1] ?? null;
        if (\is_numeric($port)) {
            $server['server.port'] = (int) $port;
        }

        return $server;
    }

    /**
     * The sanitized text, summary, operation and single table; an empty value is left out, not exported as "".
     *
     * @return array<string, string>
     */
    private function statement(SqlStatementInfo $info): array
    {
        return \array_filter([
            'db.query.text' => $info->queryText,
            'db.query.summary' => $info->querySummary,
            'db.operation.name' => $info->operationName ?? '',
            'db.collection.name' => $info->collectionName ?? '',
        ], static fn (string $value): bool => $value !== '');
    }
}
