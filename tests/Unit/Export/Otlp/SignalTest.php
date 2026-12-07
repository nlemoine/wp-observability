<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Export\Otlp;

use n5s\WpObservability\Export\Otlp\Signal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SignalTest extends TestCase
{
    /** @return iterable<string, array{Signal, string, string}> the signal, its items' label, its partial success's field */
    public static function words(): iterable
    {
        yield 'traces' => [Signal::Traces, 'span(s)', 'rejectedSpans'];
        yield 'logs' => [Signal::Logs, 'log record(s)', 'rejectedLogRecords'];
        yield 'metrics' => [Signal::Metrics, 'data point(s)', 'rejectedDataPoints'];
    }

    #[Test]
    #[DataProvider('words')]
    public function eachSignalHasItsItemsLabelAndItsRejectedField(Signal $signal, string $label, string $field): void
    {
        $this->assertSame($label, $signal->getItemLabel());
        $this->assertSame($field, $signal->getRejectedField());
    }
}
