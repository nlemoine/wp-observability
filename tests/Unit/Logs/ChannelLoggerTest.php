<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Logs;

use ColinODell\PsrTestLogger\TestLogger;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Logs\Channel;
use n5s\WpObservability\Logs\ChannelLogger;
use n5s\WpObservability\Logs\Logger;
use n5s\WpObservability\Logs\LogRecord;
use n5s\WpObservability\Logs\LogRecordProcessorInterface;
use n5s\WpObservability\Logs\Severity;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Tests\Support\RecordingLogRecordProcessor;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ChannelLoggerTest extends TestCase
{
    private TestClock $clock;

    private Tracer $tracer;

    private Logger $logger;

    private RecordingLogRecordProcessor $processor;

    private TestLogger $log;

    private ChannelLogger $channels;

    protected function setUp(): void
    {
        $this->clock = new TestClock(10_000_000_000);
        $this->tracer = new Tracer($this->clock, TraceId::generate(), true);
        $this->tracer->startSpan('GET', SpanKind::Server);
        $this->logger = new Logger();
        $this->processor = new RecordingLogRecordProcessor();
        $this->logger->addLogRecordProcessor($this->processor);
        $this->log = new TestLogger();
        $this->channels = new ChannelLogger(new Rescue($this->log), $this->clock, $this->logger, $this->tracer);
    }

    /** @return list<LogRecord> */
    private function end(): array
    {
        $this->channels->end();

        return $this->processor->records;
    }

    #[Test]
    public function aFailureIsOneRecordUnderItsChannelsScope(): void
    {
        $span = $this->tracer->startSpan('cron.acme');
        $this->channels->log(Channel::Mail, Severity::Error, 'wp_mail_failed: Could not instantiate mail function.', Attributes::create(['error.type' => 'wp_mail_failed']), 'key');
        $this->clock->advance(5);

        $records = $this->end();

        $this->assertCount(1, $records);
        $record = $records[0];
        $this->assertSame(10_000_000_000, $record->epochNanos, 'the time of the failure, not of the end');
        $this->assertSame(Severity::Error, $record->severity);
        $this->assertSame('error', $record->severityText);
        $this->assertSame('wp_mail_failed: Could not instantiate mail function.', $record->body);
        $this->assertSame(['error.type' => 'wp_mail_failed'], $record->attributes->toArray());
        $this->assertSame($this->tracer->getTraceId(), $record->traceId);
        $this->assertTrue($span->getSpanId()->equals($record->spanId ?? SpanId::generate()), 'the innermost open span when no span is given');
        $this->assertTrue($record->sampled);
        $this->assertNull($record->eventName);
        $this->assertNull($record->exception);
        $this->assertSame('mail', $record->scopeName);
    }

    #[Test]
    public function theSpanReadIsTheOneOpenAtTheCall(): void
    {
        $span = $this->tracer->startSpan('cron.acme');
        $this->channels->log(Channel::Cron, Severity::Error, 'body', Attributes::create(), 'key');
        $span->end();

        $this->assertTrue($span->getSpanId()->equals($this->end()[0]->spanId ?? SpanId::generate()));
    }

    #[Test]
    public function aGivenSpanWins(): void
    {
        $this->tracer->startSpan('cron.acme');
        $given = SpanId::generate();
        $this->channels->log(Channel::Rest, Severity::Error, 'body', Attributes::create(), 'key', $given);

        $this->assertTrue($given->equals($this->end()[0]->spanId ?? SpanId::generate()));
    }

    #[Test]
    public function anUnsampledTraceStillRecordsWithItsFlag(): void
    {
        $tracer = new Tracer($this->clock, TraceId::generate(), false);
        $tracer->startSpan('GET');
        $channels = new ChannelLogger(new Rescue(), $this->clock, $this->logger, $tracer);
        $channels->log(Channel::Mail, Severity::Error, 'body', Attributes::create(), 'key');
        $channels->end();

        $this->assertCount(1, $this->processor->records);
        $this->assertFalse($this->processor->records[0]->sampled);
        $this->assertTrue($tracer->getRootSpan()->getSpanId()->equals($this->processor->records[0]->spanId ?? SpanId::generate()));
    }

    /** @return iterable<string, array{Severity, string}> */
    public static function severities(): iterable
    {
        yield 'warning' => [Severity::Warn, 'warning'];
        yield 'error' => [Severity::Error, 'error'];
        yield 'critical' => [Severity::Error2, 'critical'];
    }

    #[Test]
    #[DataProvider('severities')]
    public function theSeverityTextIsItsPsr3Level(Severity $severity, string $text): void
    {
        $this->channels->log(Channel::Http, $severity, 'body', Attributes::create(), 'key');

        $this->assertSame($text, $this->end()[0]->severityText);
    }

    #[Test]
    public function aRepeatIsCountedOnTheFirstOccurrence(): void
    {
        $this->channels->log(Channel::Mail, Severity::Error, 'first', Attributes::create(['n' => 1]), 'key');
        $this->clock->advance(10);
        $this->channels->log(Channel::Mail, Severity::Warn, 'second', Attributes::create(['n' => 2]), 'key');
        $this->channels->log(Channel::Mail, Severity::Error, 'third', Attributes::create(['n' => 3]), 'key');

        $records = $this->end();

        $this->assertCount(1, $records);
        $this->assertSame('first', $records[0]->body);
        $this->assertSame(10_000_000_000, $records[0]->epochNanos);
        $this->assertSame(['n' => 1, 'log_count' => 3], $records[0]->attributes->toArray());
    }

    #[Test]
    public function theSameKeyOnTwoChannelsIsTwoFailures(): void
    {
        $this->channels->log(Channel::Mail, Severity::Error, 'mail', Attributes::create(), 'key');
        $this->channels->log(Channel::Cron, Severity::Error, 'cron', Attributes::create(), 'key');
        $this->channels->log(Channel::Cron, Severity::Error, 'other', Attributes::create(), 'other');

        $records = $this->end();

        $this->assertSame(['mail', 'cron', 'other'], \array_map(static fn (LogRecord $record): string => $record->body, $records), 'in the order they came');
        $this->assertSame(['mail', 'cron', 'cron'], \array_map(static fn (LogRecord $record): ?string => $record->scopeName, $records));
        foreach ($records as $record) {
            $this->assertFalse($record->attributes->has('log_count'), 'no count on a failure seen once');
        }
    }

    #[Test]
    public function aLongKeyIsHashedAndStillTellsFailuresApart(): void
    {
        $long = \str_repeat('a', 2_001);
        $this->channels->log(Channel::Mail, Severity::Error, 'one', Attributes::create(), $long);
        $this->channels->log(Channel::Mail, Severity::Error, 'repeat', Attributes::create(), $long);
        $this->channels->log(Channel::Mail, Severity::Error, 'two', Attributes::create(), $long . 'b');
        // A key of exactly the limit is kept as it is: not the same failure as the longer one.
        $this->channels->log(Channel::Mail, Severity::Error, 'three', Attributes::create(), \str_repeat('a', 2_000));

        $records = $this->end();

        $this->assertSame(['one', 'two', 'three'], \array_map(static fn (LogRecord $record): string => $record->body, $records));
        $this->assertSame(2, $records[0]->attributes->get('log_count'));
    }

    #[Test]
    public function incrementCountsARepeatOfAKeptFailureOnly(): void
    {
        $this->assertFalse($this->channels->increment(Channel::Http, 'key'), 'nothing kept yet');
        $this->channels->log(Channel::Http, Severity::Error, 'first', Attributes::create(['n' => 1]), 'key');

        $this->assertTrue($this->channels->increment(Channel::Http, 'key'));
        $this->assertTrue($this->channels->increment(Channel::Http, 'key'));
        $this->assertFalse($this->channels->increment(Channel::Mail, 'key'), 'another channel\'s key');
        $this->assertFalse($this->channels->increment(Channel::Http, 'other'));
        $records = $this->end();

        $this->assertCount(1, $records);
        $this->assertSame(['n' => 1, 'log_count' => 3], $records[0]->attributes->toArray());
    }

    #[Test]
    public function incrementFindsALongKeyByItsHash(): void
    {
        $long = \str_repeat('a', 2_001);
        $this->channels->log(Channel::Http, Severity::Error, 'one', Attributes::create(), $long);

        $this->assertTrue($this->channels->increment(Channel::Http, $long));
        $this->assertFalse($this->channels->increment(Channel::Http, \str_repeat('a', 2_000)));
        $this->assertSame(2, $this->end()[0]->attributes->get('log_count'));
    }

    #[Test]
    public function incrementCountsNothingOnceEnded(): void
    {
        $this->channels->log(Channel::Http, Severity::Error, 'one', Attributes::create(), 'key');
        $this->channels->end();

        $this->assertFalse($this->channels->increment(Channel::Http, 'key'));
        $this->assertFalse($this->processor->records[0]->attributes->has('log_count'));
    }

    #[Test]
    public function incrementLeavesAFailurePastTheLimitToLog(): void
    {
        for ($index = 0; $index < ChannelLogger::RECORD_COUNT_LIMIT; ++$index) {
            $this->channels->log(Channel::Http, Severity::Error, (string) $index, Attributes::create(), (string) $index);
        }

        $this->assertFalse($this->channels->increment(Channel::Http, 'past'), 'never kept: log() counts it as dropped');
        $this->channels->log(Channel::Http, Severity::Error, 'past', Attributes::create(), 'past');
        $this->end();
        $this->channels->reportDropped();

        $this->assertTrue($this->log->hasWarningThatContains('Log channels: 1 failure(s) not recorded'));
    }

    #[Test]
    public function aBodyIsCutAtTwoThousandBytes(): void
    {
        $this->channels->log(Channel::Mail, Severity::Error, \str_repeat('é', 1_500), Attributes::create(), 'key');

        $body = $this->end()[0]->body;

        $this->assertSame(2_000, \strlen($body));
        $this->assertTrue(\mb_check_encoding($body, 'UTF-8'));
    }

    /** A host, a cron hook or a component name has no bound of its own: every string value is cut as a body is. */
    #[Test]
    public function everyStringAttributeIsCutAtTwoThousandBytes(): void
    {
        $this->channels->log(Channel::Http, Severity::Error, 'body', Attributes::create([
            'server.address' => \str_repeat('a', 5_000),
            'wp.cron.hook' => \str_repeat('é', 2_500),
            'wp.component.name' => \str_repeat('c', 2_000),
            'server.port' => 443,
        ]), 'key');

        $attributes = $this->end()[0]->attributes;

        $this->assertSame(\str_repeat('a', 2_000), $attributes->get('server.address'));
        $hook = $attributes->get('wp.cron.hook');
        $this->assertIsString($hook);
        $this->assertSame(2_000, \strlen($hook));
        $this->assertTrue(\mb_check_encoding($hook, 'UTF-8'), 'never inside a UTF-8 sequence');
        $this->assertSame(\str_repeat('c', 2_000), $attributes->get('wp.component.name'), 'a value at the bound is kept whole');
        $this->assertSame(443, $attributes->get('server.port'));
    }

    #[Test]
    public function pastTheLimitAFailureIsDroppedAndARepeatStillCounted(): void
    {
        for ($index = 0; $index < ChannelLogger::RECORD_COUNT_LIMIT; ++$index) {
            $this->channels->log(Channel::Http, Severity::Error, (string) $index, Attributes::create(), (string) $index);
        }
        $this->channels->log(Channel::Mail, Severity::Error, 'past', Attributes::create(), 'past');
        $this->channels->log(Channel::Http, Severity::Error, 'repeat', Attributes::create(), '0');

        $records = $this->end();
        $this->channels->reportDropped();

        $this->assertSame(100, ChannelLogger::RECORD_COUNT_LIMIT);
        $this->assertCount(100, $records);
        $this->assertSame('0', $records[0]->body);
        $this->assertSame(2, $records[0]->attributes->get('log_count'), 'a repeat is never refused');
        $this->assertSame('99', $records[99]->body);
        $this->assertTrue($this->log->hasWarning(['message' => '[wp-observability] Log channels: 1 failure(s) not recorded, repeats included, once 100 distinct failures were kept.', 'context' => ['count' => 1]]));
    }

    #[Test]
    public function dropCountsFailuresNobodyRead(): void
    {
        $this->channels->drop();
        $this->channels->drop(49);
        $this->channels->drop(0);
        $this->channels->drop(-3);
        $this->channels->reportDropped();
        $this->channels->reportDropped();

        $this->assertSame([], $this->end(), 'a dropped failure makes no record');
        $this->assertCount(1, $this->log->records, 'said once');
        $this->assertTrue($this->log->hasWarning(['message' => '[wp-observability] Log channels: 50 failure(s) not recorded, repeats included, once 100 distinct failures were kept.', 'context' => ['count' => 50]]));
    }

    #[Test]
    public function nothingDroppedSaysNothing(): void
    {
        $this->channels->log(Channel::Mail, Severity::Error, 'body', Attributes::create(), 'key');
        $this->channels->reportDropped();

        $this->assertSame([], $this->log->records);
    }

    #[Test]
    public function endRunsOnceAndNothingIsTakenAfterIt(): void
    {
        $this->channels->log(Channel::Mail, Severity::Error, 'before', Attributes::create(), 'key');
        $this->channels->end();
        $this->channels->log(Channel::Mail, Severity::Error, 'after', Attributes::create(), 'after');
        $this->channels->log(Channel::Mail, Severity::Error, 'repeat', Attributes::create(), 'key');
        $this->channels->drop(5);
        $this->channels->end();
        $this->channels->reportDropped();

        $this->assertCount(1, $this->processor->records);
        $this->assertSame('before', $this->processor->records[0]->body);
        $this->assertFalse($this->processor->records[0]->attributes->has('log_count'));
        $this->assertSame([], $this->log->records);
    }

    #[Test]
    public function aNewFailureAfterTheEndIsNotEvenCountedAsDropped(): void
    {
        for ($index = 0; $index < ChannelLogger::RECORD_COUNT_LIMIT; ++$index) {
            $this->channels->log(Channel::Http, Severity::Error, (string) $index, Attributes::create(), (string) $index);
        }
        $this->channels->end();

        $this->channels->log(Channel::Mail, Severity::Error, 'after', Attributes::create(), 'after');
        $this->channels->reportDropped();

        $this->assertSame([], $this->log->records);
    }

    #[Test]
    public function nothingIsEmittedWithoutAProcessorNorAfterOneIsAddedOnceEnded(): void
    {
        $logger = new Logger();
        $channels = new ChannelLogger(new Rescue(), $this->clock, $logger, $this->tracer);
        $channels->log(Channel::Mail, Severity::Error, 'body', Attributes::create(), 'key');

        $channels->end();
        $logger->addLogRecordProcessor($this->processor);
        $channels->end();

        $this->assertSame([], $this->processor->records);
    }

    #[Test]
    public function aProcessorAddedBeforeTheEndGetsTheFailuresLoggedBeforeIt(): void
    {
        $logger = new Logger();
        $channels = new ChannelLogger(new Rescue(), $this->clock, $logger, $this->tracer);
        $channels->log(Channel::Mail, Severity::Error, 'body', Attributes::create(), 'key');
        $logger->addLogRecordProcessor($this->processor);

        $channels->end();

        $this->assertCount(1, $this->processor->records);
    }

    #[Test]
    public function aFailingProcessorCostsNoOtherRecordAndTheFirstFailureIsRethrownAfterTheLast(): void
    {
        $failing = new class implements LogRecordProcessorInterface {
            public int $calls = 0;

            public function onEmit(LogRecord $record): void
            {
                ++$this->calls;

                throw new \RuntimeException('failure ' . $this->calls);
            }

            public function forceFlush(): void
            {
            }
        };
        $logger = new Logger();
        $logger->addLogRecordProcessor($failing);
        $logger->addLogRecordProcessor($this->processor);
        $channels = new ChannelLogger(new Rescue(), $this->clock, $logger, $this->tracer);
        $channels->log(Channel::Mail, Severity::Error, 'one', Attributes::create(), 'one');
        $channels->log(Channel::Mail, Severity::Error, 'two', Attributes::create(), 'two');

        try {
            $channels->end();
            $this->fail('The failure is rethrown.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('failure 1', $exception->getMessage());
        }

        $this->assertSame(2, $failing->calls);
        $this->assertCount(2, $this->processor->records);
    }

    #[Test]
    public function theChannelsAreTheSixWordsOfTheOption(): void
    {
        $this->assertSame(['db', 'http', 'mail', 'cron', 'rest', 'update'], \array_map(static fn (Channel $channel): string => $channel->value, Channel::cases()));
    }
}
