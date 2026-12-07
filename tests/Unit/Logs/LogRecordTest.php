<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Logs;

use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Logs\LogRecord;
use n5s\WpObservability\Logs\Severity;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\ExceptionData;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\TraceId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class LogRecordTest extends TestCase
{
    #[Test]
    public function aCapturedErrorHoldsItsTraceContextItsEventNameAndItsData(): void
    {
        $traceId = TraceId::generate();
        $spanId = SpanId::generate();
        $exception = new ExceptionData('E_WARNING', 'Undefined array key "x"');
        $attributes = Attributes::create(['log_count' => 3]);

        $record = new LogRecord(1_500, Severity::Warn, 'Warning', 'Warning: Undefined array key "x"', $attributes, $traceId, $spanId, true, 'exception', $exception);

        $this->assertSame(
            [1_500, Severity::Warn, 'Warning', 'Warning: Undefined array key "x"', $attributes, $traceId, $spanId, true, 'exception', $exception],
            [$record->epochNanos, $record->severity, $record->severityText, $record->body, $record->attributes, $record->traceId, $record->spanId, $record->sampled, $record->eventName, $record->exception],
        );
    }

    #[Test]
    public function aRecordTheSiteLoggedHasNoEventNameAndMayStandAlone(): void
    {
        $record = new LogRecord(0, Severity::Info, 'info', '', Attributes::create());

        $this->assertSame([null, null, false, null, null, ''], [$record->traceId, $record->spanId, $record->sampled, $record->eventName, $record->exception, $record->body], 'an empty body is legal');
        $this->assertNull((new LogRecord(1, Severity::Info, 'info', 'x', Attributes::create(), TraceId::generate()))->spanId, 'a trace id alone: the root\'s span unknown');
        $this->assertNull($record->scopeName, 'the exporter\'s scope by default');
    }

    #[Test]
    public function aRecordKeepsTheScopeNameItIsGivenWhole(): void
    {
        $name = 'app.' . \str_repeat('é', 5000);

        $record = new LogRecord(1, Severity::Warn, 'WARNING', 'x', Attributes::create(), scopeName: $name);

        $this->assertSame($name, $record->scopeName, 'never cut');
        $this->assertSame('0', (new LogRecord(1, Severity::Warn, 'WARNING', 'x', Attributes::create(), scopeName: '0'))->scopeName);
    }

    /** @return iterable<string, array{\Closure(): LogRecord, string}> */
    public static function refused(): iterable
    {
        yield 'a time before the epoch' => [static fn (): LogRecord => new LogRecord(-1, Severity::Info, 'info', 'x', Attributes::create()), 'A log record cannot happen before the epoch (-1).'];
        yield 'an empty event name' => [static fn (): LogRecord => new LogRecord(1, Severity::Info, 'info', 'x', Attributes::create(), eventName: ''), 'An event name is not empty: null gives the record none.'];
        yield 'a span id without a trace id' => [static fn (): LogRecord => new LogRecord(1, Severity::Info, 'info', 'x', Attributes::create(), spanId: SpanId::generate()), 'A span id or the sampled flag needs a trace id.'];
        yield 'the sampled flag without a trace id' => [static fn (): LogRecord => new LogRecord(1, Severity::Info, 'info', 'x', Attributes::create(), sampled: true), 'A span id or the sampled flag needs a trace id.'];
        yield 'an empty scope name' => [static fn (): LogRecord => new LogRecord(1, Severity::Info, 'info', 'x', Attributes::create(), scopeName: ''), 'A scope name is not empty: null gives the record the exporter\'s scope.'];
    }

    /** @param \Closure(): LogRecord $record */
    #[Test]
    #[DataProvider('refused')]
    public function whatNoRecordCanBeIsRefused(\Closure $record, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $record();
    }
}
