<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Integration;

use Mantle\Testkit\TestCase;
use n5s\WpObservability\Clock\SystemClock;
use n5s\WpObservability\Collector\BacktraceFactory;
use n5s\WpObservability\Collector\SqlCollector;
use n5s\WpObservability\Hook\WpHookKitHooks;
use n5s\WpObservability\Logs\ChannelLogger;
use n5s\WpObservability\Logs\Logger;
use n5s\WpObservability\Logs\Severity;
use n5s\WpObservability\Metrics\Data\Histogram as HistogramData;
use n5s\WpObservability\Metrics\Data\HistogramDataPoint;
use n5s\WpObservability\Metrics\Meter;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Tests\Support\RecordingLogRecordProcessor;
use n5s\WpObservability\Tests\Support\RecordingProcessor;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\SpansLimit;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * The real log_query_custom_data filter. SAVEQUERIES is not defined in the test process, where it would stay for every
 * later test, so wpdb logs no query itself and the tests do; what they log is taken back out of $wpdb->queries.
 * WpSettingsRequestTest reads the queries WordPress logs, in a child process.
 */
final class SqlCollectorTest extends TestCase
{
    private RecordingProcessor $processor;

    private Tracer $tracer;

    private Meter $meter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->processor = new RecordingProcessor();
        $this->meter = new Meter(new SystemClock());
    }

    /**
     * The collector on the real hook seam, with its spans limit on a sampled tracer, with the meter too when $hasMeter;
     * the metric alone on an unsampled tracer when $limit is null.
     */
    private function register(?SpansLimit $limit = new SpansLimit(), bool $hasMeter = false): void
    {
        $clock = new SystemClock();
        $this->tracer = new Tracer($clock, TraceId::generate(), $limit instanceof SpansLimit);
        $this->tracer->addSpanProcessor($this->processor);
        $this->tracer->startSpan('GET', SpanKind::Server);
        $collector = new SqlCollector(
            new WpHookKitHooks(new Rescue(rethrow: true)),
            $clock,
            $limit,
            new BacktraceFactory(),
            $hasMeter ? $this->meter : null,
            define: static fn (): bool => true,
        );
        $collector->register($this->tracer);
    }

    /** @return iterable<string, array{bool}> whether the collector also has the boot's meter */
    public static function meters(): iterable
    {
        yield 'the span alone' => [false];
        yield 'the span and the metric' => [true];
    }

    /**
     * Logs a query as core's wpdb::_do_query() does, then takes it back out of $wpdb->queries.
     *
     * @param array<string, string> $data
     * @return array<mixed> what wpdb stored for the query
     */
    private function logQuery(string $sql, array $data = []): array
    {
        global $wpdb;
        $queries = $wpdb->queries;
        try {
            $wpdb->log_query($sql, 0.001, 'test', \microtime(true), $data);
            $logged = \end($wpdb->queries);
        } finally {
            $wpdb->queries = $queries;
        }
        $this->assertIsArray($logged);

        return $logged;
    }

    private function exported(string $name): SpanData
    {
        $this->tracer->end();
        $span = $this->processor->get($name);
        $this->assertInstanceOf(SpanData::class, $span);

        return $span;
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

    /** @return array<string, string> the attributes of a point on the test install's connection, in their order */
    private function pointAttributes(string $summary, string $table): array
    {
        global $wpdb;
        $namespace = \is_string($wpdb->dbname) && $wpdb->dbname !== '' ? ['db.namespace' => $wpdb->dbname] : [];

        return ['db.system.name' => 'other_sql', ...$namespace, 'db.query.summary' => $summary, 'db.operation.name' => 'SELECT', 'db.collection.name' => $table];
    }

    #[Test]
    #[DataProvider('meters')]
    public function wpdbLogQueryGivesASanitizedClientSpanAndLeavesTheCustomData(bool $hasMeter): void
    {
        global $wpdb;
        $this->register(hasMeter: $hasMeter);

        $logged = $this->logQuery("SELECT option_value FROM {$wpdb->options} WHERE option_name = 'siteurl'", ['plugin' => 'data']);

        $this->assertSame(['plugin' => 'data'], $logged[4], 'the filtered value passes through unchanged');
        $span = $this->exported('SELECT ' . $wpdb->options);
        $this->assertSame(SpanKind::Client, $span->kind);
        $this->assertSame("SELECT option_value FROM {$wpdb->options} WHERE option_name = ?", $span->attributes->get('db.query.text'));
        $this->assertSame('other_sql', $span->attributes->get('db.system.name'), 'the SQLite drop-in handle is no mysqli');
    }

    #[Test]
    #[DataProvider('meters')]
    public function aQueryLoggedFromCoreIsAttributedToTheCoreFunctionNotToWpdb(bool $hasMeter): void
    {
        global $wpdb;
        $this->register(hasMeter: $hasMeter);
        // A test is package infrastructure: the query is logged from a callback core fires, as a plugin would.
        \add_filter('bloginfo', function (mixed $value) use ($wpdb): mixed {
            $this->logQuery("SELECT ID FROM {$wpdb->posts}");

            return $value;
        });

        \get_bloginfo('name', 'display');

        $attributes = $this->exported('SELECT ' . $wpdb->posts)->attributes;
        $this->assertSame('core', $attributes->get('wp.component.type'));
        $this->assertSame('get_bloginfo', $attributes->get('code.function.name'), 'wpdb and its subclasses are never the caller');
        $this->assertSame('wp-includes/general-template.php', $attributes->get('code.file.path'));
    }

    /**
     * With the meter, a logged query is one point with its span's statement attributes and duration; core's entry stays
     * in $wpdb->queries, nothing taken out of it.
     */
    #[Test]
    public function aLoggedQueryIsAPointBesideItsSpanAndWpdbKeepsItsEntry(): void
    {
        global $wpdb;
        $this->register(hasMeter: true);
        $before = $wpdb->queries;

        $wpdb->log_query("SELECT option_value FROM {$wpdb->options} WHERE option_name = 'siteurl'", 0.001, 'test', \microtime(true), ['plugin' => 'data']);
        $queries = $wpdb->queries;
        $wpdb->queries = $before;

        // Null until core appends a first entry.
        $kept = \is_array($before) ? $before : [];
        $this->assertIsArray($queries);
        $this->assertCount(\count($kept) + 1, $queries, 'core appended its entry, nothing removed');
        $this->assertSame(\array_values($kept), \array_slice($queries, 0, \count($kept)));
        $this->assertSame("SELECT option_value FROM {$wpdb->options} WHERE option_name = 'siteurl'", \end($queries)[0]);
        $points = $this->points();
        $this->assertCount(1, $points);
        $this->assertSame($this->pointAttributes('SELECT ' . $wpdb->options, $wpdb->options), $points[0]->attributes->toArray());
        $span = $this->exported('SELECT ' . $wpdb->options);
        $this->assertSame([1, ($span->endEpochNanos - $span->startEpochNanos) / 1e9], [$points[0]->count, $points[0]->sum]);
    }

    #[Test]
    public function anUnsampledTraceMeasuresTheQueryWithoutASpan(): void
    {
        global $wpdb;
        $this->register(null, true);

        $this->logQuery("SELECT ID FROM {$wpdb->posts}");

        $points = $this->points();
        $this->assertCount(1, $points);
        $this->assertSame($this->pointAttributes('SELECT ' . $wpdb->posts, $wpdb->posts), $points[0]->attributes->toArray());
        $this->tracer->end();
        $this->assertSame(['GET'], \array_map(static fn (SpanData $span): string => $span->name, $this->processor->spans));
    }

    /**
     * Without SAVEQUERIES, wpdb runs a query without log_query(): no point and no span.
     */
    #[Test]
    public function aQueryRunWithoutSavequeriesGivesNoPoint(): void
    {
        global $wpdb;
        $this->assertFalse(\defined('SAVEQUERIES') && \constant('SAVEQUERIES'));
        $this->register(hasMeter: true);

        $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts}");

        $this->assertSame([], $this->points());
        $this->tracer->end();
        $this->assertSame(['GET'], \array_map(static fn (SpanData $span): string => $span->name, $this->processor->spans));
    }

    /**
     * A query that fails on the suite's SQLite, whose drop-in fills $EZSQL_ERROR in core's shape: the db channel's
     * record at the end, its statement sanitized. The drop-in's text is no MySQL text (the statement as sent, its bound
     * parameters, a backtrace): left out. The collector built for the channel alone logs nothing per query; the
     * drop-in has no mysqli connection, so no connection record.
     */
    #[Test]
    public function aFailedQueryOnSqliteIsARecordOfTheDbChannel(): void
    {
        global $wpdb;
        $clock = new SystemClock();
        $this->tracer = new Tracer($clock, TraceId::generate(), false);
        $this->tracer->startSpan('GET', SpanKind::Server);
        $logger = new Logger();
        $records = new RecordingLogRecordProcessor();
        $logger->addLogRecordProcessor($records);
        $channels = new ChannelLogger(new Rescue(rethrow: true), $clock, $logger, $this->tracer);
        $collector = new SqlCollector(new WpHookKitHooks(new Rescue(rethrow: true)), $clock, null, new BacktraceFactory(), logger: $channels);
        $collector->register($this->tracer);
        $errors = $GLOBALS['EZSQL_ERROR'] ?? null;
        $GLOBALS['EZSQL_ERROR'] = [];
        $suppressed = $wpdb->suppress_errors();
        try {
            $wpdb->query("SELECT secret FROM wpobs_missing WHERE secret = 'planted-value'");
            $wpdb->query("SELECT secret FROM wpobs_missing WHERE secret = 'another-planted-value'");
            $collector->end();
        } finally {
            $wpdb->suppress_errors($suppressed);
            $GLOBALS['EZSQL_ERROR'] = $errors;
        }
        $channels->end();

        $this->assertCount(1, $records->records, 'one statement, one failure');
        $record = $records->records[0];
        $this->assertSame('db', $record->scopeName);
        $this->assertSame(Severity::Error, $record->severity);
        $this->assertSame(2, $record->attributes->get('log_count'));
        $this->assertSame('SELECT secret FROM wpobs_missing WHERE secret = ?', $record->attributes->get('db.query.text'));
        $this->assertSame('SELECT wpobs_missing', $record->attributes->get('db.query.summary'));
        $this->assertSame('WordPress database error for query SELECT secret FROM wpobs_missing WHERE secret = ?', $record->body);
        $this->assertFalse($record->attributes->has('error.type'), 'no number in the global');
        $this->assertStringNotContainsString('planted', \json_encode([$record->body, $record->attributes->toArray()], \JSON_THROW_ON_ERROR));
        $this->tracer->end();
    }
}
