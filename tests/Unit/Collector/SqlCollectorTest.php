<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Collector;

use ColinODell\PsrTestLogger\TestLogger;
use n5s\WpObservability\Clock\ClockInterface;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\BacktraceFactory;
use n5s\WpObservability\Collector\SqlCollector;
use n5s\WpObservability\Logs\ChannelLogger;
use n5s\WpObservability\Logs\Logger;
use n5s\WpObservability\Logs\LogRecord;
use n5s\WpObservability\Logs\Severity;
use n5s\WpObservability\Metrics\Data\Histogram as HistogramData;
use n5s\WpObservability\Metrics\Data\HistogramDataPoint;
use n5s\WpObservability\Metrics\Meter;
use n5s\WpObservability\Metrics\MetricAggregator;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Tests\Support\Process;
use n5s\WpObservability\Tests\Support\RecordingHooks;
use n5s\WpObservability\Tests\Support\RecordingLogRecordProcessor;
use n5s\WpObservability\Tests\Support\RecordingProcessor;
use n5s\WpObservability\Trace\ExceptionMessageSanitizer;
use n5s\WpObservability\Trace\Span;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\SpansLimit;
use n5s\WpObservability\Trace\StatusCode;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SqlCollectorTest extends TestCase // phpcs:ignore Syde.Classes.PropertyLimit.TooManyProperties -- the fixtures of two consumers and what the collector's seams received.
{
    private const string QUERY = "SELECT option_value FROM wp_options WHERE option_name = 'siteurl'";

    private mixed $wpdb = null;

    private bool $hadWpdb = false;

    private RecordingHooks $hooks;

    private TestClock $clock;

    private RecordingProcessor $processor;

    private Tracer $tracer;

    /** @var list<array{string, bool}> */
    private array $defines = [];

    private Meter $meter;

    /** @var array<string, mixed> the constants the site defined, as the defined() and constant() seams of measured() read them */
    private array $constants = [];

    /** @var list<string> the constants the constant() seam of measured() was asked for */
    private array $constantReads = [];

    /** What the Rescue of measured() logged. */
    private TestLogger $warningLog;

    /** The db channel's recorder, when channel() built the collector. */
    private ?ChannelLogger $channels = null;

    private ?RecordingLogRecordProcessor $channelProcessor = null;

    private TestLogger $channelLog;

    /** The failed queries WordPress kept before the test (the install's, under Mantle): put back in tearDown(). */
    private mixed $errors = null;

    private bool $hadErrors = false;

    protected function setUp(): void
    {
        $this->meter = new Meter(new TestClock(1));
        $this->channelLog = new TestLogger();
        $this->warningLog = new TestLogger();
        $this->hadErrors = \array_key_exists('EZSQL_ERROR', $GLOBALS);
        $this->errors = $GLOBALS['EZSQL_ERROR'] ?? null;
        // Under the Mantle bootstrap this is the real connection: put back in tearDown().
        $this->hadWpdb = \array_key_exists('wpdb', $GLOBALS);
        $this->wpdb = $GLOBALS['wpdb'] ?? null;
        $GLOBALS['wpdb'] = $this->connection();
        $this->hooks = new RecordingHooks();
        $this->clock = new TestClock(10_000_000_000);
        $this->processor = new RecordingProcessor();
        $this->tracer = new Tracer($this->clock, TraceId::generate(), true);
        $this->tracer->addSpanProcessor($this->processor);
        $this->tracer->startSpan('GET', SpanKind::Server, 9_000_000_000);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wpdb'], $GLOBALS['EZSQL_ERROR']);
        if ($this->hadWpdb) {
            $GLOBALS['wpdb'] = $this->wpdb;
        }
        if ($this->hadErrors) {
            $GLOBALS['EZSQL_ERROR'] = $this->errors;
        }
    }

    /**
     * A connection shaped like core's wpdb: dbh, dbname and dbhost protected, read and written through __get() and
     * __set(), charset public, and the two methods the collector calls, by their WordPress names.
     *
     * @param array{string, ?int, ?string, bool}|false $host what parse_db_host() returns: the port as an int, like core
     * @param string|\Closure(): string $server what db_server_info() returns, or computes
     */
    private function connection(
        mixed $dbh = null,
        array|false $host = ['db', 3306, null, false],
        string|\Closure $server = '8.0.36',
        string $charset = 'utf8mb4',
    ): object {

        return new class ($dbh, $host, $server, $charset) {
            /** What wpdb::bail() keeps when it does not die. */
            public mixed $error = null;

            protected string $dbname = 'site';

            protected string $dbhost = 'db:3306';

            /**
             * @param array{string, ?int, ?string, bool}|false $host
             * @param string|\Closure(): string $server
             */
            public function __construct(
                protected mixed $dbh,
                private readonly array|false $host,
                private readonly string|\Closure $server,
                public string $charset,
            ) {
            }

            public function __get(string $name): mixed
            {
                return $this->$name;
            }

            public function __set(string $name, mixed $value): void
            {
                $this->$name = $value;
            }

            /** @return array{string, ?int, ?string, bool}|false */
            public function parse_db_host(string $host): array|false // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- wpdb's method name.
            {
                return $this->host;
            }

            public function db_server_info(): string // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- wpdb's method name.
            {
                return \is_string($this->server) ? $this->server : ($this->server)();
            }
        };
    }

    /**
     * A connection with a handle and a database name, protected as in wpdb, that records the reads __get() serves.
     *
     * @return object{read: list<string>}
     */
    private function recordingConnection(): object
    {
        return new class {
            /** @var list<string> the protected properties read through __get(), in order */
            public array $read = [];

            protected mixed $dbh = null;

            protected string $dbname = 'site';

            public function __get(string $name): mixed
            {
                $this->read[] = $name;

                return $this->$name;
            }
        };
    }

    /** @param ?\Closure(mixed): int $errno the error number of the last query on the handle; 0 by default */
    private function collector(?SpansLimit $limit = null, bool $defined = false, ?\Closure $errno = null): SqlCollector
    {
        $collector = new SqlCollector(
            $this->hooks,
            $this->clock,
            $limit ?? new SpansLimit(),
            new BacktraceFactory(),
            defined: static fn (string $name): bool => $defined && $name === 'SAVEQUERIES',
            define: function (string $name, bool $value): bool {
                $this->defines[] = [$name, $value];

                return true;
            },
            errno: $errno ?? static fn (mixed $dbh): int => 0,
        );
        $collector->register($this->tracer);

        return $collector;
    }

    private function query(string $sql, int|float $seconds = 0.002): void
    {
        // log_query_custom_data's arguments: data, query, time, callstack, start.
        $this->hooks->fire('log_query_custom_data', null, [], $sql, $seconds, 'caller', 123.0);
    }

    private function exported(string $name): SpanData
    {
        $this->tracer->end();
        $span = $this->processor->get($name);
        $this->assertInstanceOf(SpanData::class, $span);

        return $span;
    }

    /** @return list<string> the names of the exported spans */
    private function names(): array
    {
        return \array_map(static fn (SpanData $span): string => $span->name, $this->processor->spans);
    }

    #[Test]
    public function itReadsFirstAtItsPriority(): void
    {
        $this->collector();

        $this->assertSame([], $this->hooks->priorities('enable_loading_object_cache_dropin'), 'SAVEQUERIES waits for no hook');
        $this->assertSame([\PHP_INT_MIN], $this->hooks->priorities('log_query_custom_data'));
        $this->assertSame([3], $this->hooks->acceptedArgs('log_query_custom_data'));
    }

    #[Test]
    public function itDefinesSaveQueriesAtRegistrationWhenItIsUndefined(): void
    {
        $this->collector(defined: false);

        $this->assertSame([['SAVEQUERIES', true]], $this->defines);
    }

    #[Test]
    public function itLeavesASaveQueriesDefinedBeforeIt(): void
    {
        $this->collector(defined: true);

        $this->assertSame([], $this->defines);
    }

    #[Test]
    public function aQueryBecomesASanitizedClientSpanThatWaitsUnderTheRoot(): void
    {
        $this->collector();

        $this->query(self::QUERY);

        $this->assertSame([], $this->processor->spans, 'it waits for a phase to adopt it');
        $span = $this->exported('SELECT wp_options');
        $this->assertSame(SpanKind::Client, $span->kind);
        $this->assertSame(10_000_000_000, $span->endEpochNanos);
        $this->assertSame(9_998_000_000, $span->startEpochNanos);
        $this->assertSame(StatusCode::Unset, $span->status->code);
        $this->assertTrue($span->parentSpanId?->equals($this->tracer->getRootSpan()->getSpanId()) ?? false);
        $this->assertSame([
            'db.system.name' => 'other_sql',
            'db.namespace' => 'site',
            'server.address' => 'db',
            'server.port' => 3306,
            'db.query.text' => 'SELECT option_value FROM wp_options WHERE option_name = ?',
            'db.query.summary' => 'SELECT wp_options',
            'db.operation.name' => 'SELECT',
            'db.collection.name' => 'wp_options',
        ], $span->attributes->toArray(), 'no component: the caller is this test');
    }

    #[Test]
    public function aSlowQueryMeasuredByASlewedWallClockStaysInsideTheWorkSpanItRanIn(): void
    {
        $this->collector();
        $cron = $this->tracer->startSpan('cron.my_hook', startEpochNanos: 9_999_500_000);

        // wpdb's microtime() says 600 µs; the package clock saw 500 µs since the work span started.
        $this->query(self::QUERY, 0.0006);
        $cron->end(10_001_000_000);

        $span = $this->exported('SELECT wp_options');
        $this->assertSame(9_999_500_000, $span->startEpochNanos, 'clamped to the start of the work span');
        $this->assertSame(10_000_000_000, $span->endEpochNanos);
        $this->assertTrue($span->parentSpanId?->equals($cron->getSpanId()) ?? false);
    }

    #[Test]
    public function aQueryUnderAWorkSpanStartedAfterTheClockStartsAtItsEnd(): void
    {
        $this->collector();
        // A work span given an explicit start the clock has not reached yet: the clamp never passes the query's end.
        $later = $this->tracer->startSpan('cron.my_hook', startEpochNanos: 10_000_500_000);

        $this->query(self::QUERY, 0.0006);
        $later->end(10_001_000_000);

        $this->tracer->end();
        $span = $this->processor->get('SELECT wp_options');
        $this->assertInstanceOf(SpanData::class, $span);
        $this->assertSame([10_000_000_000, 10_000_000_000], [$span->startEpochNanos, $span->endEpochNanos]);
    }

    #[Test]
    public function aQueryInsideTheRootAloneKeepsItsMeasuredStart(): void
    {
        $this->collector();

        $this->query(self::QUERY, 0.0006);

        $this->assertSame(9_999_400_000, $this->exported('SELECT wp_options')->startEpochNanos);
    }

    #[Test]
    public function aQueryLoggedOnceTheRootEndedDirectlyKeepsItsMeasuredStart(): void
    {
        $this->collector();
        $this->tracer->getRootSpan()->end(9_500_000_000);

        $this->query(self::QUERY, 0.0006);

        $this->assertSame(9_999_400_000, $this->exported('SELECT wp_options')->startEpochNanos);
    }

    #[Test]
    public function aQueryWithoutSummaryIsNamedAfterTheSystemWithoutEmptyAttributes(): void
    {
        $this->collector();

        $this->query('-- nothing but a comment');

        $attributes = $this->exported('other_sql')->attributes;
        $this->assertFalse($attributes->has('db.query.text'));
        $this->assertFalse($attributes->has('db.query.summary'));
        $this->assertFalse($attributes->has('db.operation.name'));
        $this->assertFalse($attributes->has('db.collection.name'));
    }

    /** @return iterable<string, array{string}> */
    public static function charsetsHidingEscapesInTrailBytes(): iterable
    {
        yield 'big5' => ['big5'];
        yield 'cp932' => ['cp932'];
        yield 'gb18030' => ['gb18030'];
        yield 'gbk' => ['gbk'];
        yield 'SJIS, in capitals' => ['SJIS'];
    }

    #[Test]
    #[DataProvider('charsetsHidingEscapesInTrailBytes')]
    public function aCharsetWhoseTrailBytesCanBeABackslashExportsNoStatement(string $charset): void
    {
        $GLOBALS['wpdb'] = $this->connection(charset: $charset);
        $this->collector();

        // 0x95 0x5C is one character there: the quote after it closes the string, but a byte reader sees an escape.
        $this->query("UPDATE wp_users SET display_name = '\x95\x5C' WHERE user_email = 'bob@example.com'");

        $attributes = $this->exported('other_sql')->attributes;
        $this->assertFalse($attributes->has('db.query.text'));
        $this->assertFalse($attributes->has('db.query.summary'));
        $this->assertFalse($attributes->has('db.operation.name'));
        $this->assertFalse($attributes->has('db.collection.name'));
    }

    #[Test]
    public function aUtf8mb4ConnectionExportsTheStatement(): void
    {
        $GLOBALS['wpdb'] = $this->connection(charset: 'utf8mb4');
        $this->collector();

        $this->query(self::QUERY);

        $this->assertSame(
            'SELECT option_value FROM wp_options WHERE option_name = ?',
            $this->exported('SELECT wp_options')->attributes->get('db.query.text'),
        );
    }

    #[Test]
    public function theCharsetIsReadWithTheConnectionAtTheFirstQueryOnly(): void
    {
        $connection = $this->connection(charset: 'utf8mb4');
        $GLOBALS['wpdb'] = $connection;
        $this->collector();
        $this->query(self::QUERY);
        $connection->charset = 'sjis';

        $this->query('SELECT ID FROM wp_posts');

        $this->assertSame('SELECT ID FROM wp_posts', $this->exported('SELECT wp_posts')->attributes->get('db.query.text'));
    }

    #[Test]
    public function theCharsetIsReadBeforeAConnectionThatFailsToDescribeItself(): void
    {
        if (!\function_exists('mysqli_init')) {
            $this->markTestSkipped('ext-mysqli is not loaded.');
        }
        $GLOBALS['wpdb'] = $this->connection(\mysqli_init(), server: static function (): string { // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_init -- a fake connection for the test.
            throw new \RuntimeException('The connection is closed.');
        }, charset: 'gbk');
        $this->collector();
        try {
            // Rescue contains it in production; the recording hooks let it through.
            $this->query(self::QUERY);
            $this->fail('db_server_info() threw');
        } catch (\RuntimeException) {
        }

        $this->query("SELECT ID FROM wp_users WHERE user_email = 'bob@example.com'");

        $this->assertFalse($this->exported('other_sql')->attributes->has('db.query.text'), 'the next queries still export no text');
    }

    #[Test]
    public function aQueryOnSeveralTablesHasNoCollectionName(): void
    {
        $this->collector();

        $this->query('SELECT * FROM wp_posts JOIN wp_postmeta ON wp_posts.ID = wp_postmeta.post_id');

        $this->assertFalse($this->exported('SELECT wp_posts wp_postmeta')->attributes->has('db.collection.name'));
    }

    /** @return iterable<string, array{SpansLimit}> */
    public static function refusingLimits(): iterable
    {
        yield 'past the limit' => [new SpansLimit(0)];
        yield 'under the db minimum' => [new SpansLimit(10, ['db' => \PHP_INT_MAX])];
    }

    #[Test]
    #[DataProvider('refusingLimits')]
    public function aRefusedQueryReadsNothingButTheErrorNumber(SpansLimit $limit): void
    {
        $connection = $this->recordingConnection();
        $GLOBALS['wpdb'] = $connection;
        $errors = 0;
        $this->collector($limit, errno: static function () use (&$errors): int {
            ++$errors;

            return 0;
        });

        $this->query(self::QUERY);

        $this->assertSame(['dbh'], $connection->read, 'the handle for the error number, then neither the connection nor the statement');
        $this->assertSame(1, $errors);
        $this->tracer->end();
        $this->assertSame(['GET'], $this->names(), 'nothing but the root');
        $this->assertSame(['db' => 1], $limit->getDroppedCounts());
    }

    #[Test]
    public function aKeptQueryReadsTheConnectionAfterTheErrorNumber(): void
    {
        $connection = $this->recordingConnection();
        $GLOBALS['wpdb'] = $connection;
        $this->collector(new SpansLimit(10, ['db' => 0]));

        $this->query(self::QUERY);

        $this->assertSame(['dbh', 'dbh', 'dbname'], $connection->read, 'the error number, then the system and the namespace');
    }

    #[Test]
    public function aQueryShorterThanTheDbMinimumGivesNoSpanTakesNoPlaceAndIsCounted(): void
    {
        // Room for one span, which the query at the minimum takes.
        $limit = new SpansLimit(1, ['db' => 2_000_000]);
        $this->collector($limit);

        $this->query('SELECT ID FROM wp_posts', 0.0019);
        $this->query(self::QUERY, 0.002);

        $span = $this->exported('SELECT wp_options');
        $this->assertSame(2_000_000, $span->endEpochNanos - $span->startEpochNanos, 'exactly at the minimum: kept');
        $this->assertSame(['SELECT wp_options', 'GET'], $this->names());
        $this->assertSame(['db' => 1], $limit->getDroppedCounts());
    }

    /** @return iterable<string, array{int|float}> durations in seconds, as wpdb measures them */
    public static function negativeDurations(): iterable
    {
        yield 'a wall-clock step of half a second' => [-0.5];
        yield 'a step that rounds to 0 ns' => [-1e-12];
        yield 'an integer' => [-1];
    }

    #[Test]
    #[DataProvider('negativeDurations')]
    public function aQueryWhoseMeasureIsNegativeIsUnmeasuredNotShort(int|float $seconds): void
    {
        $limit = new SpansLimit(1, ['db' => 1]);
        $this->collector($limit);

        $this->query(self::QUERY, $seconds);
        $this->query('SELECT ID FROM wp_posts', $seconds);

        $span = $this->exported('SELECT wp_options');
        $this->assertSame(0, $span->endEpochNanos - $span->startEpochNanos, 'kept, with no duration');
        $this->assertSame(['SELECT wp_options', 'GET'], $this->names(), 'the second one is past the limit');
        $this->assertSame(['db' => 1], $limit->getDroppedCounts());
    }

    #[Test]
    public function aQueryOfZeroSecondsIsUnderAMinimum(): void
    {
        $limit = new SpansLimit(10, ['db' => 1]);
        $this->collector($limit);

        $this->query(self::QUERY, 0);
        $this->query('SELECT ID FROM wp_posts', 0.0);

        $this->tracer->end();
        $this->assertSame(['GET'], $this->names(), 'nothing but the root');
        $this->assertSame(['db' => 2], $limit->getDroppedCounts());
    }

    #[Test]
    public function aFailedQueryUnderTheMinimumIsKeptAndTakesAPlace(): void
    {
        $limit = new SpansLimit(1, ['db' => \PHP_INT_MAX]);
        $this->collector($limit, errno: static fn (): int => 1146);

        $this->query(self::QUERY, 0.0);
        $this->query('SELECT ID FROM wp_posts', 0.0);

        $span = $this->exported('SELECT wp_options');
        $this->assertSame(StatusCode::Error, $span->status->code);
        $this->assertSame(['SELECT wp_options', 'GET'], $this->names(), 'the second error is past the limit');
        $this->assertSame(['db' => 1], $limit->getDroppedCounts());
    }

    #[Test]
    public function anErrorNumberMarksTheSpanAsAnErrorWithoutTheMessage(): void
    {
        $handle = new \stdClass();
        $GLOBALS['wpdb'] = $this->connection($handle);
        $this->collector(errno: static fn (mixed $dbh): int => $dbh === $handle ? 1062 : 0);

        $this->query("INSERT INTO wp_users (user_email) VALUES ('bob@example.com')");

        $span = $this->exported('INSERT wp_users');
        $this->assertSame(StatusCode::Error, $span->status->code);
        $this->assertSame('', $span->status->description);
        $this->assertSame('1062', $span->attributes->get('db.response.status_code'));
        $this->assertSame('1062', $span->attributes->get('error.type'));
    }

    #[Test]
    public function theErrorNumberIsReadBeforeAnythingElseCanUseTheConnection(): void
    {
        if (!\function_exists('mysqli_init')) {
            $this->markTestSkipped('ext-mysqli is not loaded.');
        }
        $calls = [];
        $GLOBALS['wpdb'] = $this->connection(\mysqli_init(), server: static function () use (&$calls): string { // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_init -- a fake connection for the test.
            $calls[] = 'db_server_info';

            return '8.0.36';
        });
        $this->collector(errno: static function () use (&$calls): int {
            $calls[] = 'errno';

            return 0;
        });

        $this->query(self::QUERY);

        $this->assertSame(['errno', 'db_server_info'], $calls);
    }

    #[Test]
    public function aConnectionThatFailsToDescribeItselfCostsOneSpanOnly(): void
    {
        if (!\function_exists('mysqli_init')) {
            $this->markTestSkipped('ext-mysqli is not loaded.');
        }
        $calls = 0;
        $GLOBALS['wpdb'] = $this->connection(\mysqli_init(), server: static function () use (&$calls): string { // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_init -- a fake connection for the test.
            ++$calls;

            throw new \RuntimeException('The connection is closed.');
        });
        $this->collector();
        try {
            // Rescue contains it in production; the recording hooks let it through.
            $this->query(self::QUERY);
            $this->fail('db_server_info() threw');
        } catch (\RuntimeException $exception) {
            $this->assertSame('The connection is closed.', $exception->getMessage());
        }

        $this->query('SELECT ID FROM wp_posts');
        $this->query('SELECT ID FROM wp_users');

        $this->assertSame(1, $calls, 'never asked again');
        $this->assertSame('other_sql', $this->exported('SELECT wp_posts')->attributes->get('db.system.name'));
        $this->assertInstanceOf(SpanData::class, $this->processor->get('SELECT wp_users'));
        $this->assertNull($this->processor->get('SELECT wp_options'));
    }

    #[Test]
    public function withoutAMysqliHandleTheDefaultErrorReaderFindsNoError(): void
    {
        $collector = new SqlCollector(
            $this->hooks,
            $this->clock,
            new SpansLimit(),
            new BacktraceFactory(),
            define: static fn (): bool => true, // no constant is defined in the test process
        );
        $collector->register($this->tracer);

        $this->query(self::QUERY);

        $span = $this->exported('SELECT wp_options');
        $this->assertSame(StatusCode::Unset, $span->status->code);
        $this->assertFalse($span->attributes->has('error.type'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function servers(): iterable
    {
        yield 'MySQL' => ['8.0.36', 'mysql'];
        yield 'MariaDB' => ['10.11.6-MariaDB-log', 'mariadb'];
    }

    #[Test]
    #[DataProvider('servers')]
    public function aMysqliConnectionIsMysqlOrMariadb(string $server, string $system): void
    {
        if (!\function_exists('mysqli_init')) {
            $this->markTestSkipped('ext-mysqli is not loaded.');
        }
        // An unconnected handle: enough for the collector to see a mysqli.
        $GLOBALS['wpdb'] = $this->connection(\mysqli_init(), server: $server); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_init -- a fake connection for the test.
        $this->collector();

        $this->query(self::QUERY);

        $this->assertSame($system, $this->exported('SELECT wp_options')->attributes->get('db.system.name'));
    }

    #[Test]
    public function aSocketIsTheServerAddressWhenThereIsNoHost(): void
    {
        $GLOBALS['wpdb'] = $this->connection(host: ['', null, '/var/run/mysqld/mysqld.sock', false]);
        $this->collector();

        $this->query(self::QUERY);

        $attributes = $this->exported('SELECT wp_options')->attributes;
        $this->assertSame('/var/run/mysqld/mysqld.sock', $attributes->get('server.address'));
        $this->assertFalse($attributes->has('server.port'));
    }

    #[Test]
    public function theHostWinsOverTheSocket(): void
    {
        // DB_HOST "localhost:/tmp/mysql.sock".
        $GLOBALS['wpdb'] = $this->connection(host: ['localhost', null, '/tmp/mysql.sock', false]);
        $this->collector();

        $this->query(self::QUERY);

        $this->assertSame('localhost', $this->exported('SELECT wp_options')->attributes->get('server.address'));
    }

    #[Test]
    public function anEmptyDatabaseNameGivesNoNamespace(): void
    {
        $connection = $this->connection();
        $connection->dbname = '';
        $GLOBALS['wpdb'] = $connection;
        $this->collector();

        $this->query(self::QUERY);

        $this->assertFalse($this->exported('SELECT wp_options')->attributes->has('db.namespace'));
    }

    #[Test]
    public function aDropInDeclaringPublicPropertiesIsReadTheSameWay(): void
    {
        // A db.php class of its own, with a parse_db_host() that keeps the port as a string.
        $GLOBALS['wpdb'] = new class {
            public mixed $dbh = null;

            public string $dbname = 'site';

            public string $dbhost = 'db:3306';

            /** @return array{string, string, null, false} */
            public function parse_db_host(string $host): array // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- wpdb's method name.
            {
                return ['db', '3306', null, false];
            }
        };
        $this->collector();

        $this->query(self::QUERY);

        $attributes = $this->exported('SELECT wp_options')->attributes;
        $this->assertSame('site', $attributes->get('db.namespace'));
        $this->assertSame('db', $attributes->get('server.address'));
        $this->assertSame(3306, $attributes->get('server.port'));
    }

    #[Test]
    public function aConnectionWithoutTheWpdbMethodsGivesTheSystemOnly(): void
    {
        if (!\function_exists('mysqli_init')) {
            $this->markTestSkipped('ext-mysqli is not loaded.');
        }
        $GLOBALS['wpdb'] = (object) ['dbh' => \mysqli_init(), 'dbhost' => 'db:3306']; // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_init -- a fake connection for the test.
        $this->collector();

        $this->query(self::QUERY);

        $attributes = $this->exported('SELECT wp_options')->attributes;
        $this->assertSame('other_sql', $attributes->get('db.system.name'), 'db_server_info() cannot be asked');
        $this->assertFalse($attributes->has('server.address'), 'parse_db_host() cannot be asked');
    }

    #[Test]
    public function anUnparsableHostGivesNoServerAttribute(): void
    {
        $GLOBALS['wpdb'] = $this->connection(host: false);
        $this->collector();

        $this->query(self::QUERY);

        $attributes = $this->exported('SELECT wp_options')->attributes;
        $this->assertFalse($attributes->has('server.address'));
        $this->assertFalse($attributes->has('server.port'));
    }

    #[Test]
    public function withoutAConnectionTheSystemIsOtherSql(): void
    {
        $GLOBALS['wpdb'] = null;
        $this->collector();

        $this->query(self::QUERY);

        $attributes = $this->exported('SELECT wp_options')->attributes;
        $this->assertSame('other_sql', $attributes->get('db.system.name'));
        $this->assertFalse($attributes->has('db.namespace'));
        $this->assertFalse($attributes->has('server.address'));
    }

    #[Test]
    public function theConnectionIsReadAtTheFirstQueryOnly(): void
    {
        $this->collector();
        $this->query(self::QUERY);
        $GLOBALS['wpdb'] = $this->connection(host: false);

        $this->query('SELECT ID FROM wp_posts');

        $this->assertSame('db', $this->exported('SELECT wp_posts')->attributes->get('server.address'));
    }

    #[Test]
    public function anEndedTracerRecordsNothing(): void
    {
        $limit = new SpansLimit(0);
        $this->collector($limit);
        $this->tracer->end();
        $spans = $this->processor->spans;

        $this->query(self::QUERY);

        $this->assertSame($spans, $this->processor->spans);
        $this->assertSame([], $limit->getDroppedCounts(), 'nothing consumed');
    }

    /** @return iterable<string, array{mixed, mixed}> log_query_custom_data's query and duration, one of them malformed */
    public static function malformedCalls(): iterable
    {
        yield 'a query that is no string' => [null, 0.002];
        yield 'a duration that is no number' => [self::QUERY, 'not a duration'];
    }

    #[Test]
    #[DataProvider('malformedCalls')]
    public function aMalformedCallConsumesNothing(mixed $query, mixed $seconds): void
    {
        $limit = new SpansLimit(1);
        $this->collector($limit);

        $this->hooks->fire('log_query_custom_data', null, [], $query, $seconds);
        $this->query(self::QUERY);

        $this->assertInstanceOf(SpanData::class, $this->exported('SELECT wp_options'));
        $this->assertSame([], $limit->getDroppedCounts());
    }

    /** @return iterable<string, array{float}> */
    public static function nonFiniteDurations(): iterable
    {
        yield 'NAN' => [\NAN];
        yield 'INF' => [\INF];
    }

    #[Test]
    #[DataProvider('nonFiniteDurations')]
    public function aNonFiniteDurationConsumesNothing(float $seconds): void
    {
        $limit = new SpansLimit(0);
        $this->collector($limit);

        $this->query(self::QUERY, $seconds);

        $this->tracer->end();
        $this->assertSame(['GET'], $this->names(), 'nothing but the root');
        $this->assertSame([], $limit->getDroppedCounts());
    }

    /** @return iterable<string, array{int|float, int}> the duration in seconds and the start it gives, the end being 10 s */
    public static function durations(): iterable
    {
        yield 'an integer' => [0, 10_000_000_000];
        yield 'rounded down to the nanosecond' => [1.4e-9, 9_999_999_999];
        yield 'rounded up to the nanosecond' => [1.6e-9, 9_999_999_998];
        // A wall-clock step backwards during the query makes wpdb's duration negative.
        yield 'negative' => [-0.5, 10_000_000_000];
        // Bounded by the epoch for the cast, then by the start of the current span, the root here.
        yield 'longer than the epoch' => [1e20, 9_000_000_000];
    }

    #[Test]
    #[DataProvider('durations')]
    public function theStartIsTheRoundedDurationBeforeTheEndAndNeverBeforeTheCurrentSpan(int|float $seconds, int $start): void
    {
        $this->collector();

        $this->query(self::QUERY, $seconds);

        $span = $this->exported('SELECT wp_options');
        $this->assertSame($start, $span->startEpochNanos);
        $this->assertSame(10_000_000_000, $span->endEpochNanos);
    }

    /** The point's attributes the conventions give db.client.operation.duration, in their order. */
    private const array POINT_KEYS = ['db.system.name', 'db.namespace', 'db.query.summary', 'db.operation.name', 'db.collection.name', 'db.response.status_code', 'error.type'];

    /**
     * The collector with the boot's meter: beside a spans limit (an exported trace drawn for SQL), or alone when $limit
     * is null (the metric-only shape), as SqlCollector reads its own argument; without the meter when $hasMeter is
     * false. SAVEQUERIES is what $constants holds.
     *
     * @param ?\Closure(mixed): int $errno the error number of the last query on the handle; 0 by default
     */
    private function measured(?SpansLimit $limit = new SpansLimit(), ?ClockInterface $clock = null, ?\Closure $errno = null, bool $hasMeter = true): SqlCollector
    {
        $collector = new SqlCollector(
            $this->hooks,
            $clock ?? $this->clock,
            $limit,
            new BacktraceFactory(),
            $hasMeter ? $this->meter : null,
            defined: fn (string $name): bool => \array_key_exists($name, $this->constants),
            define: function (string $name, bool $value): bool {
                $this->defines[] = [$name, $value];

                return true;
            },
            errno: $errno ?? static fn (mixed $dbh): int => 0,
            constant: function (string $name): mixed {
                $this->constantReads[] = $name;

                return $this->constants[$name];
            },
            rescue: new Rescue($this->warningLog),
        );
        $collector->register($this->tracer);

        return $collector;
    }

    /** @return list<string> the lines the Rescue of measured() logged */
    private function warnings(): array
    {
        return \array_values(\array_map(static fn (array $record): string => (string) $record['message'], $this->warningLog->records));
    }

    /** An unsampled tracer whose root started at 9 s, as setUp() builds the sampled one: the metric-only shape's. */
    private function unsampled(): void
    {
        $this->tracer = new Tracer($this->clock, TraceId::generate(), false);
        $this->tracer->addSpanProcessor($this->processor);
        $this->tracer->startSpan('GET', SpanKind::Server, 9_000_000_000);
    }

    /** @return list<HistogramDataPoint> the points of db.client.operation.duration, collected now */
    private function points(): array
    {
        foreach ($this->meter->collect() as $metric) {
            if ($metric->name === 'db.client.operation.duration') {
                $this->assertInstanceOf(HistogramData::class, $metric->data);

                return $metric->data->dataPoints;
            }
        }

        return [];
    }

    /** The only point of db.client.operation.duration, collected now. */
    private function point(): HistogramDataPoint
    {
        $points = $this->points();
        $this->assertCount(1, $points);

        return $points[0];
    }

    /** @return list<SpanData> the client spans, after the tracer ended */
    private function clientSpans(): array
    {
        $this->tracer->end();

        return \array_values(\array_filter($this->processor->spans, static fn (SpanData $span): bool => $span->kind === SpanKind::Client));
    }

    /**
     * The test clock, calling $onRead before each read.
     *
     * @param \Closure(): void $onRead
     */
    private function countingClock(\Closure $onRead): ClockInterface
    {
        return new readonly class ($this->clock, $onRead) implements ClockInterface {
            /** @param \Closure(): void $onRead */
            public function __construct(
                private TestClock $clock,
                private \Closure $onRead,
            ) {
            }

            public function now(): int
            {
                ($this->onRead)();

                return $this->clock->now();
            }
        };
    }

    /**
     * Where the query runs: under the root alone (started at 9 s), inside a work span whose start a slewed wall clock
     * passes, inside a work span given a start the clock has not reached, once the root ended directly.
     *
     * @return ?Span the work span, for the test to end after the query
     */
    private function arrange(string $arrangement): ?Span
    {
        if ($arrangement === 'an ended root') {
            $this->tracer->getRootSpan()->end(9_500_000_000);
        }

        return match ($arrangement) {
            'a work span the wall clock passes' => $this->tracer->startSpan('cron.my_hook', startEpochNanos: 9_999_500_000),
            'a work span started after the clock' => $this->tracer->startSpan('cron.my_hook', startEpochNanos: 10_000_500_000),
            default => null,
        };
    }

    /**
     * @return iterable<string, array{int|float, string, int}> wpdb's duration in seconds, where the query runs, the start
     *                                                        its span gets, the end being 10 s
     */
    public static function measures(): iterable
    {
        foreach (self::durations() as $name => [$seconds, $start]) {
            yield $name => [$seconds, 'the root', $start];
        }
        yield 'a slewed wall clock inside a work span' => [0.0006, 'a work span the wall clock passes', 9_999_500_000];
        yield 'a work span started after the clock' => [0.0006, 'a work span started after the clock', 10_000_000_000];
        yield 'the root alone' => [0.0006, 'the root', 9_999_400_000];
        yield 'a root ended directly' => [0.0006, 'an ended root', 9_999_400_000];
    }

    /**
     * One measurement, two consumers: the point's sum is the span's end minus its start in seconds, to the nanosecond,
     * clamp included.
     */
    #[Test]
    #[DataProvider('measures')]
    public function aPointIsItsSpansDurationToTheNanosecond(int|float $seconds, string $arrangement, int $start): void
    {
        $this->measured();
        $work = $this->arrange($arrangement);

        $this->query(self::QUERY, $seconds);
        $work?->end(10_001_000_000);

        $point = $this->point();
        $spans = $this->clientSpans();
        $this->assertCount(1, $spans);
        $this->assertSame([$start, 10_000_000_000], [$spans[0]->startEpochNanos, $spans[0]->endEpochNanos]);
        $this->assertSame([1, ($spans[0]->endEpochNanos - $spans[0]->startEpochNanos) / 1e9], [$point->count, $point->sum]);
        $this->assertSame([$point->sum, $point->sum], [$point->min, $point->max]);
    }

    #[Test]
    #[DataProvider('measures')]
    public function anUnsampledTraceMeasuresTheSameQueryWithoutASpan(int|float $seconds, string $arrangement, int $start): void
    {
        $this->unsampled();
        $this->measured(null);
        $work = $this->arrange($arrangement);

        $this->query(self::QUERY, $seconds);
        $work?->end(10_001_000_000);

        $point = $this->point();
        $this->assertSame([1, (10_000_000_000 - $start) / 1e9], [$point->count, $point->sum]);
        $this->assertSame([], $this->clientSpans());
    }

    #[Test]
    #[DataProvider('refusingLimits')]
    public function aSpanRefusedByTheLimitOrTheMinimumIsStillMeasured(SpansLimit $limit): void
    {
        $this->measured($limit);

        $this->query(self::QUERY, 0.004);

        $point = $this->point();
        $this->assertSame([1, 0.004], [$point->count, $point->sum]);
        $this->assertSame([], $this->clientSpans());
        $this->assertSame(['db' => 1], $limit->getDroppedCounts(), 'the dropped count is still written');
    }

    /** @return iterable<string, array{?SpansLimit, bool}> the span consumer, and whether the query takes a backtrace */
    public static function spanWork(): iterable
    {
        yield 'no span consumer' => [null, false];
        yield 'a span refused by the limit' => [new SpansLimit(0), false];
        // The probe itself: a span does take a backtrace.
        yield 'a span' => [new SpansLimit(1), true];
    }

    /** A measured query that makes no span takes no backtrace, which resolves the theme roots: a NUL byte makes it throw. */
    #[Test]
    #[DataProvider('spanWork')]
    public function aMeasuredQueryWithoutASpanTakesNoBacktrace(?SpansLimit $limit, bool $isSpanWork): void
    {
        $this->measured($limit);
        $hadThemeRoots = \array_key_exists('wp_theme_directories', $GLOBALS);
        $themeRoots = $GLOBALS['wp_theme_directories'] ?? null;
        $GLOBALS['wp_theme_directories'] = ["\0"];
        try {
            $this->query(self::QUERY);
            $this->assertFalse($isSpanWork, 'the query takes a backtrace');
        } catch (\ValueError $error) {
            $this->assertTrue($isSpanWork, 'a query without a span takes no backtrace: ' . $error->getMessage());
        } finally {
            unset($GLOBALS['wp_theme_directories']);
            if ($hadThemeRoots) {
                $GLOBALS['wp_theme_directories'] = $themeRoots;
            }
        }
        $this->assertCount(1, $this->points(), 'measured before the span work');
    }

    #[Test]
    public function theMetricAloneRecordsNoSpanAndConsumesNothing(): void
    {
        $this->unsampled();
        $this->measured(null);

        $this->query(self::QUERY);
        $this->query('SELECT ID FROM wp_posts', 0.0);

        $this->assertCount(2, $this->points());
        $this->tracer->end();
        $this->assertSame(['GET'], $this->names(), 'nothing but the root reaches the processors');
    }

    /** @return iterable<string, array{?SpansLimit, bool}> the spans limit, and whether the boot's meter is given */
    public static function consumers(): iterable
    {
        yield 'the span alone' => [new SpansLimit(1), false];
        yield 'the metric alone' => [null, true];
        yield 'the span and the metric' => [new SpansLimit(1), true];
        yield 'the metric and a span refused by the limit' => [new SpansLimit(0), true];
    }

    #[Test]
    #[DataProvider('consumers')]
    public function aQueryReadsTheClockOnce(?SpansLimit $limit, bool $hasMeter): void
    {
        $reads = 0;
        $clock = $this->countingClock(static function () use (&$reads): void {
            ++$reads;
        });
        (new SqlCollector($this->hooks, $clock, $limit, new BacktraceFactory(), $hasMeter ? $this->meter : null, define: static fn (): bool => true, errno: static fn (): int => 0))->register($this->tracer);

        $this->query(self::QUERY);
        $this->query('SELECT ID FROM wp_posts');

        $this->assertSame(2, $reads);
    }

    /**
     * The error number first, before anything can use the handle; then, at the first query a consumer takes, the
     * connection (the system and the namespace), never again.
     */
    #[Test]
    #[DataProvider('consumers')]
    public function theErrorNumberComesFirstAndTheConnectionIsReadOnce(?SpansLimit $limit, bool $hasMeter): void
    {
        $connection = $this->recordingConnection();
        $GLOBALS['wpdb'] = $connection;
        $errno = static function () use ($connection): int {
            $connection->read[] = 'errno';

            return 0;
        };
        (new SqlCollector($this->hooks, $this->clock, $limit, new BacktraceFactory(), $hasMeter ? $this->meter : null, define: static fn (): bool => true, errno: $errno))->register($this->tracer);

        $this->query(self::QUERY);
        $this->query('SELECT ID FROM wp_posts');

        $this->assertSame(['dbh', 'errno', 'dbh', 'dbname', 'dbh', 'errno'], $connection->read);
    }

    #[Test]
    public function aConnectionThatFailsToDescribeItselfCostsOnePointOnly(): void
    {
        if (!\function_exists('mysqli_init')) {
            $this->markTestSkipped('ext-mysqli is not loaded.');
        }
        $calls = 0;
        $GLOBALS['wpdb'] = $this->connection(\mysqli_init(), server: static function () use (&$calls): string { // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_init -- a fake connection for the test.
            ++$calls;

            throw new \RuntimeException('The connection is closed.');
        });
        $this->unsampled();
        $this->measured(null);
        try {
            // Rescue contains it in production; the recording hooks let it through.
            $this->query(self::QUERY);
            $this->fail('db_server_info() threw');
        } catch (\RuntimeException $exception) {
            $this->assertSame('The connection is closed.', $exception->getMessage());
        }

        $this->query('SELECT ID FROM wp_posts');
        $this->query('SELECT ID FROM wp_users');

        $this->assertSame(1, $calls, 'never asked again');
        $this->assertSame(
            [['db.system.name' => 'other_sql', 'db.query.summary' => 'SELECT wp_posts', 'db.operation.name' => 'SELECT', 'db.collection.name' => 'wp_posts'], ['db.system.name' => 'other_sql', 'db.query.summary' => 'SELECT wp_users', 'db.operation.name' => 'SELECT', 'db.collection.name' => 'wp_users']],
            \array_map(static fn (HistogramDataPoint $point): array => $point->attributes->toArray(), $this->points()),
            'the failed query has no point, and the namespace was never read',
        );
    }

    /** @return iterable<string, array{string, array<string, string>}> a statement and its point's attributes, on the default connection */
    public static function statements(): iterable
    {
        $site = ['db.system.name' => 'other_sql', 'db.namespace' => 'site'];

        yield 'a single table' => [self::QUERY, [...$site, 'db.query.summary' => 'SELECT wp_options', 'db.operation.name' => 'SELECT', 'db.collection.name' => 'wp_options']];
        yield 'a join' => ['SELECT * FROM wp_posts JOIN wp_postmeta ON wp_posts.ID = wp_postmeta.post_id', [...$site, 'db.query.summary' => 'SELECT wp_posts wp_postmeta', 'db.operation.name' => 'SELECT']];
        yield 'a self-join' => ['SELECT a.ID FROM wp_posts a JOIN wp_posts b ON a.ID = b.post_parent', [...$site, 'db.query.summary' => 'SELECT wp_posts', 'db.operation.name' => 'SELECT', 'db.collection.name' => 'wp_posts']];
        yield 'no table' => ['SELECT FOUND_ROWS()', [...$site, 'db.query.summary' => 'SELECT', 'db.operation.name' => 'SELECT']];
        yield 'an empty statement' => ['', $site];
        yield 'a comment alone' => ['-- nothing but a comment', $site];
    }

    /**
     * The point carries the span's own attributes among decision 8's, in the conventions' order, each a string, and
     * never the text, the server or the caller.
     *
     * @param array<string, string> $expected
     */
    #[Test]
    #[DataProvider('statements')]
    public function aPointCarriesTheStatementAttributesOfItsSpan(string $query, array $expected): void
    {
        $this->measured();

        $this->query($query);

        $point = $this->point();
        $this->assertSame($expected, $point->attributes->toArray());
        [$span] = $this->clientSpans();
        $this->assertSame(\array_intersect_key($span->attributes->toArray(), \array_flip(self::POINT_KEYS)), $point->attributes->toArray());
        $this->assertTrue($span->attributes->has('server.address'), 'the span has its server, the point none');
    }

    /** @return iterable<string, array{string, int, array<string, string>}> the charset, the error number, the point's attributes */
    public static function charsetsAndErrors(): iterable
    {
        $site = ['db.system.name' => 'other_sql', 'db.namespace' => 'site'];
        $failed = ['db.response.status_code' => '1146', 'error.type' => '1146'];
        $statement = ['db.query.summary' => 'UPDATE wp_users', 'db.operation.name' => 'UPDATE', 'db.collection.name' => 'wp_users'];

        foreach (self::charsetsHidingEscapesInTrailBytes() as $name => [$charset]) {
            yield $name => [$charset, 0, $site];
            yield $name . ', a failed query' => [$charset, 1146, [...$site, ...$failed]];
        }
        yield 'utf8mb4' => ['utf8mb4', 0, [...$site, ...$statement]];
        yield 'utf8mb4, a failed query' => ['utf8mb4', 1146, [...$site, ...$statement, ...$failed]];
    }

    /** @param array<string, string> $expected */
    #[Test]
    #[DataProvider('charsetsAndErrors')]
    public function aPointCarriesNothingOfAStatementOnACharsetThatHidesEscapesAndTheErrorNumberLast(string $charset, int $errno, array $expected): void
    {
        $handle = new \stdClass();
        $GLOBALS['wpdb'] = $this->connection($handle, charset: $charset);
        $this->unsampled();
        $this->measured(null, errno: static fn (mixed $dbh): int => $dbh === $handle ? $errno : 0);

        $this->query("UPDATE wp_users SET display_name = '\x95\x5C' WHERE user_email = 'bob@example.com'");

        $this->assertSame($expected, $this->point()->attributes->toArray());
    }

    #[Test]
    public function anEmptyDatabaseNameGivesAPointWithoutNamespace(): void
    {
        $connection = $this->connection();
        $connection->dbname = '';
        $GLOBALS['wpdb'] = $connection;
        $this->measured(null);

        $this->query(self::QUERY);

        $this->assertSame(['db.system.name' => 'other_sql', 'db.query.summary' => 'SELECT wp_options', 'db.operation.name' => 'SELECT', 'db.collection.name' => 'wp_options'], $this->point()->attributes->toArray());
    }

    #[Test]
    public function withoutAConnectionThePointHasTheSystemOtherSql(): void
    {
        $GLOBALS['wpdb'] = null;
        $this->measured(null);

        $this->query('');

        $this->assertSame(['db.system.name' => 'other_sql'], $this->point()->attributes->toArray());
    }

    #[Test]
    #[DataProvider('servers')]
    public function aPointOnAMysqliConnectionIsMysqlOrMariadb(string $server, string $system): void
    {
        if (!\function_exists('mysqli_init')) {
            $this->markTestSkipped('ext-mysqli is not loaded.');
        }
        $GLOBALS['wpdb'] = $this->connection(\mysqli_init(), server: $server); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_init -- a fake connection for the test.
        $this->measured(null);

        $this->query('');

        $this->assertSame(['db.system.name' => $system, 'db.namespace' => 'site'], $this->point()->attributes->toArray());
    }

    #[Test]
    public function noValueOfTheStatementReachesThePoint(): void
    {
        $this->measured(null);

        $this->query("UPDATE wp_users SET user_pass = '\$P\$BxyzHASH', user_email = 'bob@example.com' WHERE ID = 4242");

        $encoded = \json_encode($this->point()->attributes->toArray(), \JSON_THROW_ON_ERROR);
        foreach (['bob', 'example.com', '4242', 'HASH', '?', 'user_pass', 'WHERE'] as $part) {
            $this->assertStringNotContainsString($part, $encoded);
        }
    }

    #[Test]
    public function queriesOfOneShapeAndOutcomeAreOnePoint(): void
    {
        $errors = [0, 0, 0, 1146, 1146, 1054];
        $this->measured(null, errno: static function () use (&$errors): int {
            return \array_shift($errors) ?? 0;
        });

        $this->query("SELECT * FROM wp_options WHERE option_name = 'a'", 0.001);
        $this->query("SELECT * FROM wp_options WHERE option_name = 'b'", 0.003);
        $this->query('SELECT ID FROM wp_posts', 0.005);
        $this->query("SELECT * FROM wp_options WHERE option_name = 'c'", 0.007);
        $this->query("SELECT * FROM wp_options WHERE option_name = 'd'", 0.009);
        $this->query("SELECT * FROM wp_options WHERE option_name = 'e'", 0.011);

        $this->assertSame(
            [
                ['SELECT wp_options', null, 2, 0.004, 0.001, 0.003],
                ['SELECT wp_posts', null, 1, 0.005, 0.005, 0.005],
                ['SELECT wp_options', '1146', 2, 0.016, 0.007, 0.009],
                ['SELECT wp_options', '1054', 1, 0.011, 0.011, 0.011],
            ],
            \array_map(static fn (HistogramDataPoint $point): array => [$point->attributes->get('db.query.summary'), $point->attributes->get('error.type'), $point->count, $point->sum, $point->min, $point->max], $this->points()),
        );
    }

    /** @return iterable<string, array{mixed, mixed}> log_query_custom_data's query and duration, never measured */
    public static function unmeasuredCalls(): iterable
    {
        yield from self::malformedCalls();
        foreach (self::nonFiniteDurations() as $name => [$seconds]) {
            yield $name => [self::QUERY, $seconds];
        }
    }

    #[Test]
    #[DataProvider('unmeasuredCalls')]
    public function aMalformedCallOrANonFiniteDurationIsNotMeasured(mixed $query, mixed $seconds): void
    {
        $this->measured();

        $this->hooks->fire('log_query_custom_data', null, [], $query, $seconds);

        $this->assertSame([], $this->points());
    }

    #[Test]
    public function anEndedTracerMeasuresNothing(): void
    {
        $this->measured(null);
        $this->tracer->end();

        $this->query(self::QUERY);

        $this->assertSame([], $this->points());
    }

    /** @return iterable<string, array{int|float}> durations in seconds, as wpdb measures them, that are no time */
    public static function durationsOfZero(): iterable
    {
        yield from self::negativeDurations();
        yield 'zero' => [0];
        yield 'zero, a float' => [0.0];
    }

    /** A negative measure is recorded as zero: the count stays exact. */
    #[Test]
    #[DataProvider('durationsOfZero')]
    public function aNegativeOrZeroMeasureIsRecordedAsZero(int|float $seconds): void
    {
        $this->measured(null);

        $this->query(self::QUERY, $seconds);

        $point = $this->point();
        $this->assertSame([1, 0.0, 0.0, 0.0], [$point->count, $point->sum, $point->min, $point->max]);
    }

    #[Test]
    public function queriesOnMoreTablesThanTheLimitOverflowWithoutTouchingTheSpans(): void
    {
        $this->measured(new SpansLimit(3000));
        $queries = MetricAggregator::CARDINALITY_LIMIT;

        for ($index = 0; $index < $queries; ++$index) {
            $this->query('SELECT * FROM t' . $index);
        }

        $points = $this->points();
        $this->assertCount(MetricAggregator::CARDINALITY_LIMIT, $points);
        $this->assertSame('t' . ($queries - 2), $points[$queries - 2]->attributes->get('db.collection.name'));
        $this->assertSame(['otel.metric.overflow' => true], $points[$queries - 1]->attributes->toArray());
        $this->assertSame($queries, \array_sum(\array_map(static fn (HistogramDataPoint $point): int => $point->count, $points)));
        $this->assertCount($queries, $this->clientSpans());
    }

    /** @return iterable<string, array{?SpansLimit, bool, int}> the spans limit, whether the meter is given, the query callbacks and the defines */
    public static function armings(): iterable
    {
        yield 'no consumer' => [null, false, 0];
        yield 'the span alone' => [new SpansLimit(), false, 1];
        yield 'the metric alone' => [null, true, 1];
        yield 'both' => [new SpansLimit(), true, 1];
    }

    #[Test]
    #[DataProvider('armings')]
    public function eachShapeWithAConsumerDefinesAndReadsOnceAndNoneWithout(?SpansLimit $limit, bool $hasMeter, int $callbacks): void
    {
        $define = function (string $name, bool $value): bool {
            $this->defines[] = [$name, $value];

            return true;
        };
        (new SqlCollector($this->hooks, $this->clock, $limit, new BacktraceFactory(), $hasMeter ? $this->meter : null, defined: static fn (string $name): bool => false, define: $define))->register($this->tracer);

        $this->assertCount($callbacks, $this->defines);
        $this->assertCount($callbacks, $this->hooks->priorities('log_query_custom_data'));
    }

    #[Test]
    public function withTheMetricAnUndefinedSaveQueriesIsDefinedWithoutReadingIt(): void
    {
        $this->measured(null);

        $this->assertSame([['SAVEQUERIES', true]], $this->defines);
        $this->assertSame([], $this->constantReads);
        $this->assertSame([], $this->warnings());
    }

    /** @return iterable<string, array{mixed}> */
    public static function truthyValues(): iterable
    {
        yield 'true' => [true];
        yield 'one' => [1];
        yield 'a string' => ['yes'];
        yield 'a float' => [0.5];
    }

    #[Test]
    #[DataProvider('truthyValues')]
    public function withTheMetricASaveQueriesDefinedTrueIsLeftAndSaysNothing(mixed $value): void
    {
        $this->constants['SAVEQUERIES'] = $value;
        $this->measured(null);

        $this->assertSame([], $this->defines);
        $this->assertSame(['SAVEQUERIES'], $this->constantReads);
        $this->assertSame([], $this->warnings());
    }

    /** @return iterable<string, array{mixed}> */
    public static function falsyValues(): iterable
    {
        yield 'false' => [false];
        yield 'zero' => [0];
        yield 'an empty string' => [''];
        yield 'null' => [null];
    }

    #[Test]
    #[DataProvider('falsyValues')]
    public function withTheMetricASaveQueriesDefinedFalseIsSaidOnce(mixed $value): void
    {
        $this->constants['SAVEQUERIES'] = $value;
        $this->measured(null);

        $this->assertSame([], $this->defines);
        $this->assertSame(['[wp-observability] Bootstrap::withSqlQueriesMetrics() is ignored: SAVEQUERIES is defined as false, so WordPress logs no query and db.client.operation.duration is not sent.'], $this->warnings());
    }

    #[Test]
    #[DataProvider('falsyValues')]
    public function theSpanAloneSaysNothingOfASaveQueriesDefinedFalse(mixed $value): void
    {
        $this->constants['SAVEQUERIES'] = $value;
        $this->measured(hasMeter: false);

        $this->assertSame([], $this->defines);
        $this->assertSame([], $this->constantReads, 'the value is not even read');
        $this->assertSame([], $this->warnings());
    }

    #[Test]
    public function theHistogramIsCreatedWithTheCollectorAndSharedByASecondOne(): void
    {
        new SqlCollector($this->hooks, $this->clock, null, new BacktraceFactory(), $this->meter);

        $boundaries = [0.001, 0.0025, 0.005, 0.01, 0.025, 0.05, 0.1, 0.25, 0.5, 1, 2.5, 5, 10];
        $instrument = $this->meter->createHistogram('db.client.operation.duration', $boundaries, 's')->instrument;
        $this->assertSame(['db.client.operation.duration', 's', 'Duration of database client operations.', $boundaries], [$instrument->name, $instrument->unit, $instrument->description, $instrument->explicitBucketBoundaries]);

        // Two collectors on one meter and one hook seam: one instrument, both measurements in one series.
        $this->measured(null);
        $this->measured(null);
        $this->query(self::QUERY);

        $this->assertSame(2, $this->point()->count);
    }

    /**
     * A collector built for the db channel alone, registered, its recorder in $this->channels.
     *
     * @param array{int, string} $connectError what the connection seam answers
     */
    private function channel(array $connectError = [0, ''], bool $messages = true, ?SpansLimit $limit = null): SqlCollector
    {
        $logger = new Logger();
        $this->channelProcessor = new RecordingLogRecordProcessor();
        $logger->addLogRecordProcessor($this->channelProcessor);
        $this->channelLog = new TestLogger();
        $this->channels = new ChannelLogger(new Rescue($this->channelLog), $this->clock, $logger, $this->tracer);
        $collector = new SqlCollector(
            $this->hooks,
            $this->clock,
            $limit,
            new BacktraceFactory(),
            defined: static fn (string $name): bool => false,
            define: function (string $name, bool $value): bool {
                $this->defines[] = [$name, $value];

                return true;
            },
            errno: static fn (mixed $dbh): int => 0,
            logger: $this->channels,
            messageSanitizer: new ExceptionMessageSanitizer($messages),
            connectError: static fn (): array => $connectError,
        );
        $collector->register($this->tracer);

        return $collector;
    }

    /** @return list<LogRecord> the records of the db channel, once the collector and its recorder ended */
    private function ended(SqlCollector $collector): array
    {
        $this->assertInstanceOf(ChannelLogger::class, $this->channels);
        $this->assertInstanceOf(RecordingLogRecordProcessor::class, $this->channelProcessor);
        $collector->end();
        $this->channels->end();

        return $this->channelProcessor->records;
    }

    /** A wpdb on a MySQL handle, never connected: the one connection whose error texts the db channel exports. */
    private function mysqlConnection(string $charset = 'utf8mb4'): object
    {
        return $this->connection(\mysqli_init(), charset: $charset); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_init -- a handle of the class wpdb holds, never connected.
    }

    /** A wpdb with an error kept by bail(), and the handle given. */
    private function failedConnection(mixed $error, mixed $dbh = null): object
    {
        $wpdb = $this->connection($dbh);
        $wpdb->error = $error;

        return $wpdb;
    }

    #[Test]
    public function theChannelAloneRegistersNoHookAndArmsNothing(): void
    {
        $this->channel();

        $this->assertSame([], $this->hooks->priorities('log_query_custom_data'));
        $this->assertSame([], $this->defines, 'SAVEQUERIES left as it is');
    }

    #[Test]
    public function aFailedQueryIsOneRecordUnderTheRootAtTheEnd(): void
    {
        $GLOBALS['wpdb'] = $this->mysqlConnection();
        $collector = $this->channel();
        $this->tracer->startSpan('cron.acme');
        $GLOBALS['EZSQL_ERROR'] = [['query' => "INSERT INTO wp_users (user_email) VALUES ('bob@example.com')", 'error_str' => "Duplicate entry 'bob@example.com' for key 'user_email'"]];
        $this->clock->advance(7);

        [$record] = $this->ended($collector);

        $this->assertSame(Severity::Error, $record->severity);
        $this->assertSame('error', $record->severityText);
        $this->assertSame('db', $record->scopeName);
        $this->assertSame("WordPress database error Duplicate entry 'bob@example.com' for key 'user_email' for query INSERT INTO wp_users (user_email) VALUES (?)", $record->body, 'MySQL\'s text through the message rule, the statement sanitized');
        $this->assertSame([
            'db.system.name' => 'mysql',
            'db.namespace' => 'site',
            'db.query.text' => 'INSERT INTO wp_users (user_email) VALUES (?)',
            'db.query.summary' => 'INSERT wp_users',
            'db.operation.name' => 'INSERT',
            'db.collection.name' => 'wp_users',
        ], $record->attributes->toArray(), 'no number, no server, no caller; the statement\'s value never');
        $this->assertTrue($this->tracer->getRootSpan()->getSpanId()->equals($record->spanId ?? SpanId::generate()), 'the root, not the span open at the end');
        $this->assertSame(10_000_000_007, $record->epochNanos, 'the end of the request');
    }

    #[Test]
    public function queriesThatDifferByTheirValuesAreOneFailure(): void
    {
        $GLOBALS['wpdb'] = $this->mysqlConnection();
        $collector = $this->channel();
        $GLOBALS['EZSQL_ERROR'] = [
            ['query' => "INSERT INTO wp_log (msg) VALUES ('a')", 'error_str' => "Table 'site.wp_log' doesn't exist"],
            ['query' => "INSERT INTO wp_log (msg) VALUES ('b')", 'error_str' => "Table 'site.wp_log' doesn't exist"],
            ['query' => 'SELECT * FROM wp_missing', 'error_str' => "Table 'site.wp_missing' doesn't exist"],
            ['query' => "INSERT INTO wp_log (msg) VALUES ('c')", 'error_str' => 'Lost connection'],
        ];

        $records = $this->ended($collector);

        $this->assertCount(2, $records);
        $this->assertSame(3, $records[0]->attributes->get('log_count'), 'the statement is the failure, the first text kept');
        $this->assertStringContainsString("Table 'site.wp_log' doesn't exist", $records[0]->body);
        $this->assertFalse($records[1]->attributes->has('log_count'));
    }

    /** @return iterable<string, array{mixed}> */
    public static function ignoredErrors(): iterable
    {
        yield 'no global' => [null];
        yield 'a string' => ['error'];
        yield 'an empty list' => [[]];
        yield 'entries of the wrong shape' => [[
            'error',
            ['query' => 'SELECT 1'],
            ['error_str' => 'Syntax error'],
            ['query' => 1, 'error_str' => 'Syntax error'],
            ['query' => 'SELECT 1', 'error_str' => ['Syntax error']],
            new \ArrayObject(['query' => 'SELECT 1', 'error_str' => 'Syntax error']),
        ],
        ];
    }

    #[Test]
    #[DataProvider('ignoredErrors')]
    public function aGlobalOfAnotherShapeGivesNothing(mixed $errors): void
    {
        $collector = $this->channel();
        unset($GLOBALS['EZSQL_ERROR']);
        if ($errors !== null) {
            $GLOBALS['EZSQL_ERROR'] = $errors;
        }

        $this->assertSame([], $this->ended($collector));
        $this->assertInstanceOf(ChannelLogger::class, $this->channels);
        $this->channels->reportDropped();
        $this->assertSame([], $this->channelLog->records, 'nothing dropped either');
    }

    #[Test]
    public function anEntryOfTheWrongShapeIsSkippedAndTheNextOneRead(): void
    {
        $collector = $this->channel();
        $GLOBALS['EZSQL_ERROR'] = [['query' => 'SELECT 1'], ['query' => 'SELECT * FROM wp_missing', 'error_str' => 'error']];

        $records = $this->ended($collector);

        $this->assertSame(['WordPress database error for query SELECT * FROM wp_missing'], \array_map(static fn (LogRecord $record): string => $record->body, $records));
    }

    #[Test]
    public function theFirstHundredEntriesAreReadAndTheOthersDropped(): void
    {
        $GLOBALS['wpdb'] = $this->mysqlConnection();
        $collector = $this->channel();
        $errors = [];
        for ($index = 0; $index < 150; ++$index) {
            $errors[] = ['query' => 'SELECT * FROM wp_table_' . $index, 'error_str' => 'error ' . $index];
        }
        $GLOBALS['EZSQL_ERROR'] = $errors;

        $records = $this->ended($collector);
        $this->assertInstanceOf(ChannelLogger::class, $this->channels);
        $this->channels->reportDropped();

        $this->assertCount(100, $records);
        $this->assertSame('WordPress database error error 99 for query SELECT * FROM wp_table_99', $records[99]->body);
        $this->assertTrue($this->channelLog->hasWarningThatContains('[wp-observability] Log channels: 50 failure(s) not recorded, repeats included, once 100 distinct failures were kept.'));
    }

    #[Test]
    public function aHundredEntriesDropNothing(): void
    {
        $collector = $this->channel();
        $GLOBALS['EZSQL_ERROR'] = \array_fill(0, 100, ['query' => 'SELECT 1', 'error_str' => 'error']);

        $records = $this->ended($collector);
        $this->assertInstanceOf(ChannelLogger::class, $this->channels);
        $this->channels->reportDropped();

        $this->assertSame(100, $records[0]->attributes->get('log_count'));
        $this->assertSame([], $this->channelLog->records);
    }

    #[Test]
    public function onADangerousCharsetNothingOfTheStatementLeaves(): void
    {
        $GLOBALS['wpdb'] = $this->mysqlConnection('SJIS');
        $collector = $this->channel();
        $GLOBALS['EZSQL_ERROR'] = [
            ['query' => "SELECT * FROM wp_users WHERE user_login = 'planted'", 'error_str' => 'Syntax error near SELECT'],
            ['query' => "SELECT * FROM wp_users WHERE user_login = 'other'", 'error_str' => 'Syntax error near SELECT'],
            ['query' => "SELECT * FROM wp_posts WHERE post_name = 'planted'", 'error_str' => 'Unknown column'],
        ];

        $records = $this->ended($collector);

        $this->assertSame(['WordPress database error Syntax error near SELECT', 'WordPress database error Unknown column'], \array_map(static fn (LogRecord $record): string => $record->body, $records));
        $this->assertSame(['db.system.name' => 'mysql', 'db.namespace' => 'site', 'log_count' => 2], $records[0]->attributes->toArray(), 'MySQL\'s text is the failure');
    }

    /**
     * Another driver's text is not MySQL's: SQLite Database Integration writes the statement as sent, its bound
     * parameters and a backtrace there. Nothing of it leaves; the sanitized statement says which query failed.
     */
    #[Test]
    public function anotherDriversTextIsLeftOut(): void
    {
        $collector = $this->channel();
        $GLOBALS['EZSQL_ERROR'] = [
            ['query' => "SELECT * FROM wp_missing WHERE secret = 'planted'", 'error_str' => "MySQL query:\nSELECT * FROM wp_missing WHERE secret = 'planted'\nExecuting: SELECT * FROM wp_missing WHERE secret = :param0 | parameters: planted\n#0 /srv/planted/class-wp-sqlite-db.php(287)"],
            ['query' => "SELECT * FROM wp_missing WHERE secret = 'other'", 'error_str' => 'other text'],
        ];

        $records = $this->ended($collector);

        $this->assertCount(1, $records);
        $this->assertSame('WordPress database error for query SELECT * FROM wp_missing WHERE secret = ?', $records[0]->body);
        $this->assertSame('other_sql', $records[0]->attributes->get('db.system.name'));
        $this->assertSame(2, $records[0]->attributes->get('log_count'));
    }

    #[Test]
    public function withoutMessagesTheBodyKeepsTheStatement(): void
    {
        $collector = $this->channel(messages: false);
        $GLOBALS['EZSQL_ERROR'] = [['query' => "DELETE FROM wp_posts WHERE ID = 'planted'", 'error_str' => "Unknown column 'planted'"]];

        [$record] = $this->ended($collector);

        $this->assertSame('WordPress database error for query DELETE FROM wp_posts WHERE ID = ?', $record->body);
    }

    /**
     * On a MySQL connection, whose text the channel exports with messages on: with them off, neither a statement's
     * values (0x706c616e746564 is "planted" in hex, searched in both forms) nor MySQL's text leave.
     */
    #[Test]
    public function noPlantedValueOfAStatementLeavesTheHost(): void
    {
        $GLOBALS['wpdb'] = $this->mysqlConnection();
        $collector = $this->channel(messages: false);
        $GLOBALS['EZSQL_ERROR'] = [
            ['query' => "UPDATE wp_users SET user_pass = 'planted-hash', user_email = \"planted@example.com\" WHERE ID = 0x706c616e746564", 'error_str' => 'planted'],
            ['query' => "SELECT * FROM wp_options WHERE option_name IN ('planted-a', 'planted-b') -- planted comment", 'error_str' => 'planted'],
            ['query' => "INSERT INTO wp_postmeta VALUES (1, 'planted\\' escaped', /* planted */ 2)", 'error_str' => 'planted'],
        ];

        $records = $this->ended($collector);

        $this->assertCount(3, $records);
        $this->assertSame('mysql', $records[0]->attributes->get('db.system.name'), 'a connection whose text would leave with messages on');
        $exported = \json_encode(\array_map(static fn (LogRecord $record): array => [$record->body, $record->attributes->toArray()], $records), \JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('planted', $exported);
        $this->assertStringNotContainsString('706c616e746564', $exported);
    }

    /** MariaDB is MySQL's text too: it leaves through the message rule, as on a MySQL connection. */
    #[Test]
    public function aMariadbConnectionExportsItsText(): void
    {
        $GLOBALS['wpdb'] = $this->connection(\mysqli_init(), server: '10.11.6-MariaDB'); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_init -- a handle of the class wpdb holds, never connected.
        $collector = $this->channel();
        $GLOBALS['EZSQL_ERROR'] = [['query' => 'SELECT * FROM wp_missing', 'error_str' => "Table 'site.wp_missing' doesn't exist"]];

        [$record] = $this->ended($collector);

        $this->assertSame('mariadb', $record->attributes->get('db.system.name'));
        $this->assertSame("WordPress database error Table 'site.wp_missing' doesn't exist for query SELECT * FROM wp_missing", $record->body);
    }

    /**
     * A mysqli handle a plugin closed with mysqli_close(): db_server_info() throws. The connection and the queries are
     * still recorded, as on a connection of no known driver (no MySQL text), and the failure is thrown afterwards for
     * the caller's Rescue.
     */
    #[Test]
    public function aHandleClosedBehindWordPressStillGivesEveryRecordWithoutMysqlsText(): void
    {
        $wpdb = $this->connection(\mysqli_init(), server: static fn (): never => throw new \Error('mysqli object is already closed')); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_init -- a handle of the class wpdb holds, never connected.
        $wpdb->error = new \WP_Error('db_select_fail', 'Cannot select');
        $GLOBALS['wpdb'] = $wpdb;
        $collector = $this->channel();
        $GLOBALS['EZSQL_ERROR'] = [['query' => "SELECT * FROM t WHERE a = 'planted'", 'error_str' => "Table 'site.t' doesn't exist, planted"]];

        $thrown = null;
        try {
            $collector->end();
        } catch (\Error $error) {
            $thrown = $error;
        }
        $this->assertInstanceOf(ChannelLogger::class, $this->channels);
        $this->channels->end();

        $this->assertInstanceOf(\Error::class, $thrown);
        $this->assertSame('mysqli object is already closed', $thrown->getMessage());
        $this->assertInstanceOf(RecordingLogRecordProcessor::class, $this->channelProcessor);
        $records = $this->channelProcessor->records;
        $this->assertSame(['Error establishing a database connection: Cannot select', 'WordPress database error for query SELECT * FROM t WHERE a = ?'], \array_map(static fn (LogRecord $record): string => $record->body, $records));
        $this->assertSame('other_sql', $records[1]->attributes->get('db.system.name'));
        $this->assertStringNotContainsString('planted', \serialize($records));
    }

    /**
     * A statement longer than the bytes end() sanitizes, cut inside a string literal: the literal runs to the end of what
     * is read, so a value planted just before the cut and one just after it never leave.
     */
    #[Test]
    public function aLongStatementIsSanitizedFromABoundedPrefixWhoseOpenLiteralLeavesNothing(): void
    {
        $GLOBALS['wpdb'] = $this->mysqlConnection();
        $collector = $this->channel();
        $head = "INSERT INTO wp_postmeta (meta_key, meta_value) VALUES ('k', '";
        $value = \str_repeat('x', 16_000 - \strlen($head) - 14) . 'planted-before' . 'planted-after' . \str_repeat('y', 1_000_000) . "')";
        $this->assertSame('planted-before', \substr($head . $value, 16_000 - 14, 14), 'the cut falls right after it');
        $GLOBALS['EZSQL_ERROR'] = [['query' => $head . $value, 'error_str' => "Got a packet bigger than 'max_allowed_packet' bytes"]];

        [$record] = $this->ended($collector);

        $this->assertSame("WordPress database error Got a packet bigger than 'max_allowed_packet' bytes for query INSERT INTO wp_postmeta (meta_key, meta_value) VALUES (?, ?", $record->body, 'what follows the cut is never read');
        $this->assertSame('INSERT wp_postmeta', $record->attributes->get('db.query.summary'));
        $this->assertStringNotContainsString('planted', \serialize($record));
        $this->assertStringNotContainsString('xxx', \serialize($record));
    }

    /** @return iterable<string, array{string, string}> the bytes before the cut, the bytes after it */
    public static function cuts(): iterable
    {
        // 0x706c616e746564 is "planted".
        yield 'inside a hex literal' => ['SELECT * FROM wp_users WHERE ID = 0x706c616e7465', '64'];
        yield 'after a backslash in a literal' => ["SELECT * FROM wp_users WHERE user_login = 'planted\\", "' OR 1"];
        yield 'inside a doubled quote' => ["SELECT * FROM wp_users WHERE user_login = 'planted'", "'planted'"];
        yield 'inside a double-quoted literal' => ['SELECT * FROM wp_users WHERE user_login = "planted', 'planted"'];
        yield 'inside a bit literal' => ["SELECT * FROM wp_users WHERE flags = b'0111", "0000'"];
        yield 'inside an executable comment' => ["SELECT /*!50000 'planted", "' */ 1 FROM wp_users"];
        yield 'inside a backticked name' => ['SELECT * FROM `planted', '` WHERE 1'];
    }

    /** Whatever token the cut opens, nothing of the value around it leaves: the sanitizer reads it as a literal. */
    #[Test]
    #[DataProvider('cuts')]
    public function aCutInsideAValueLeavesNothingOfIt(string $before, string $after): void
    {
        $GLOBALS['wpdb'] = $this->mysqlConnection();
        $collector = $this->channel(messages: false);
        $padding = '/*' . \str_repeat(' ', 16_000 - \strlen($before) - 4) . '*/';
        $query = $padding . $before . $after;
        $this->assertSame($padding . $before, \substr($query, 0, 16_000));
        $GLOBALS['EZSQL_ERROR'] = [['query' => $query, 'error_str' => 'error']];

        [$record] = $this->ended($collector);

        // Only what the query can reach: the record's ids are random hex, and one may hold "0111".
        $exported = \serialize([$record->body, $record->attributes, $record->exception]);
        $this->assertStringNotContainsString('planted', $exported);
        $this->assertStringNotContainsString('706c616e', $exported);
        $this->assertStringNotContainsString('0111', $exported);
    }

    #[Test]
    public function twoStatementsThatDifferOnlyPastTheBoundAreOneFailure(): void
    {
        $GLOBALS['wpdb'] = $this->mysqlConnection();
        $collector = $this->channel();
        $query = 'SELECT * FROM wp_posts WHERE ID IN (' . \str_repeat('1, ', 6_000);
        $GLOBALS['EZSQL_ERROR'] = [
            ['query' => $query . '1) AND post_type = ?', 'error_str' => 'error'],
            ['query' => $query . '1) AND post_status = ?', 'error_str' => 'error'],
        ];

        $records = $this->ended($collector);

        $this->assertCount(1, $records);
        $this->assertSame(2, $records[0]->attributes->get('log_count'));
    }

    #[Test]
    public function withoutTheChannelTheEndReadsNothing(): void
    {
        $collector = $this->collector();
        $GLOBALS['EZSQL_ERROR'] = [['query' => 'SELECT 1', 'error_str' => 'error']];

        $collector->end();

        $this->assertSame([], $this->names(), 'no span, no record: nothing to record into');
    }

    #[Test]
    public function anEndBeforeTheRegistrationRecordsNothing(): void
    {
        $logger = new Logger();
        $processor = new RecordingLogRecordProcessor();
        $logger->addLogRecordProcessor($processor);
        $channels = new ChannelLogger(new Rescue(), $this->clock, $logger, $this->tracer);
        $collector = new SqlCollector($this->hooks, $this->clock, null, new BacktraceFactory(), logger: $channels, connectError: static fn (): array => [2002, 'Connection refused']);
        $GLOBALS['EZSQL_ERROR'] = [['query' => 'SELECT 1', 'error_str' => 'error']];

        $collector->end();
        $channels->end();

        $this->assertSame([], $processor->records);
    }

    /** @return iterable<string, array{mixed, array{int, string}, ?array<string, int|string>, ?string}> the wpdb, the seam's answer, the attributes and body of the record (none for no record) */
    public static function connections(): iterable
    {
        yield 'no wpdb, the constructor died' => [null, [2002, 'Connection refused'], ['db.response.status_code' => '2002', 'error.type' => '2002'], 'Error establishing a database connection: Connection refused'];
        yield 'an empty handle and a number' => ['empty', [2002, 'php_network_getaddresses: getaddrinfo for planted-host failed'], ['db.response.status_code' => '2002', 'error.type' => '2002', 'server.address' => 'db', 'server.port' => 3306], 'Error establishing a database connection: php_network_getaddresses: getaddrinfo for planted-host failed'];
        yield 'no wpdb and no number (WP-CLI before WordPress loads)' => [null, [0, ''], null, null];
        yield 'a number while a connection is up' => ['connected', [2002, 'Connection refused'], null, null];
        yield 'an error whose code is a number' => [new \WP_Error(1049, 'Unknown database'), [0, ''], ['error.type' => '1049', 'server.address' => 'db', 'server.port' => 3306], 'Error establishing a database connection: Unknown database'];
        yield 'no number and no error' => ['empty', [0, ''], null, null];
        yield 'the error bail() kept, no number' => [
            new \WP_Error('db_select_fail', "<h1>Cannot select database</h1>\n<p>We were able to connect to the database server but not able to select the <code>site</code> database.</p>"),
            [0, ''],
            ['error.type' => 'db_select_fail', 'server.address' => 'db', 'server.port' => 3306],
            "Error establishing a database connection: Cannot select database\nWe were able to connect to the database server but not able to select the site database.",
        ];
        yield 'the error bail() kept with a number while connected' => [new \WP_Error('db_select_fail', 'Cannot select'), [1049, 'Unknown database'], ['error.type' => 'db_select_fail', 'server.address' => 'db', 'server.port' => 3306], 'Error establishing a database connection: Cannot select'];
        yield 'an error without a code' => [new \WP_Error(), [0, ''], ['error.type' => '_OTHER', 'server.address' => 'db', 'server.port' => 3306], 'Error establishing a database connection'];
        yield 'an error whose code is a sentence' => [new \WP_Error('Cannot select planted for user planted@10.0.0.5', 'Cannot select'), [0, ''], ['error.type' => '_OTHER', 'server.address' => 'db', 'server.port' => 3306], 'Error establishing a database connection: Cannot select'];
        yield 'an error whose message is an array' => [new \WP_Error('db_select_fail', ['first', 'second']), [0, ''], ['error.type' => 'db_select_fail', 'server.address' => 'db', 'server.port' => 3306], 'Error establishing a database connection'];
        yield 'an error whose message is an int' => [new \WP_Error('db_select_fail', 42), [0, ''], ['error.type' => 'db_select_fail', 'server.address' => 'db', 'server.port' => 3306], 'Error establishing a database connection'];
        yield 'an error that is a string, WP_Error not loaded' => ['Cannot select', [0, ''], ['error.type' => '_OTHER', 'server.address' => 'db', 'server.port' => 3306], 'Error establishing a database connection: Cannot select'];
        yield 'an empty string' => ['', [0, ''], null, null];
    }

    /**
     * @param array{int, string} $connectError
     * @param ?array<string, int|string> $attributes
     */
    #[Test]
    #[DataProvider('connections')]
    public function theConnectionTable(mixed $wpdb, array $connectError, ?array $attributes, ?string $body): void
    {
        $GLOBALS['wpdb'] = match (true) {
            $wpdb === null => null,
            $wpdb === 'empty' => $this->connection(),
            $wpdb === 'connected' => $this->connection(new \stdClass()),
            $wpdb instanceof \WP_Error && $connectError[0] !== 0 => $this->failedConnection($wpdb, new \stdClass()),
            default => $this->failedConnection($wpdb),
        };
        if ($wpdb === null) {
            unset($GLOBALS['wpdb']);
        }
        $collector = $this->channel($connectError);
        unset($GLOBALS['EZSQL_ERROR']);

        $records = $this->ended($collector);

        if ($attributes === null) {
            $this->assertSame([], $records);

            return;
        }
        $this->assertCount(1, $records);
        $this->assertSame(Severity::Error2, $records[0]->severity);
        $this->assertSame('critical', $records[0]->severityText);
        $this->assertSame($attributes, $records[0]->attributes->toArray());
        $this->assertSame($body, $records[0]->body);
        $this->assertTrue($this->tracer->getRootSpan()->getSpanId()->equals($records[0]->spanId ?? SpanId::generate()));
    }

    #[Test]
    public function theConnectionComesBeforeTheQueriesAndIsOneRecord(): void
    {
        $GLOBALS['wpdb'] = $this->connection();
        $collector = $this->channel([2006, 'MySQL server has gone away']);
        $GLOBALS['EZSQL_ERROR'] = [['query' => 'SELECT 1', 'error_str' => 'MySQL server has gone away']];

        $records = $this->ended($collector);

        $this->assertSame(['Error establishing a database connection: MySQL server has gone away', 'WordPress database error for query SELECT ?'], \array_map(static fn (LogRecord $record): string => $record->body, $records), 'no handle left: the text of no known driver');
    }

    #[Test]
    public function withoutMessagesAConnectionKeepsItsFixedPart(): void
    {
        unset($GLOBALS['wpdb']);
        $collector = $this->channel([2002, 'Connection refused'], messages: false);

        [$record] = $this->ended($collector);

        $this->assertSame('Error establishing a database connection', $record->body);
    }

    /**
     * In a child PHP process: mysqli keeps the last connection error for the process, and later tests would read it.
     * Not #[RunInSeparateProcess]: its child loads the configured bootstrap, and under Mantle WordPress's PHP 8.5
     * deprecations on stderr fail the test. Not -n either: where mysqli is a shared extension (setup-php, Ubuntu's
     * packages) the child would lose it.
     */
    #[Test]
    public function theDefaultReaderAsksMysqli(): void
    {
        $root = \dirname(__DIR__, 3);
        [$exitCode, $output, $errors] = Process::run([\PHP_BINARY, '-d', 'error_reporting=-1', '-d', 'display_errors=stderr', '-d', 'log_errors=0', $root . '/tests/fixtures/sql/connect-error.php', $root . '/vendor/autoload.php']);

        $this->assertSame(0, $exitCode, $errors);
        $this->assertStringNotContainsString($root . '/src/', $errors);
        $this->assertSame([['2002', 'Error establishing a database connection: Connection refused']], \json_decode($output, true, 512, \JSON_THROW_ON_ERROR));
    }
}
