<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Logs;

use n5s\WpObservability\Logs\Logger;
use n5s\WpObservability\Logs\LogRecord;
use n5s\WpObservability\Logs\LogRecordProcessorInterface;
use n5s\WpObservability\Logs\Severity;
use n5s\WpObservability\Tests\Support\RecordingLogRecordProcessor;
use n5s\WpObservability\Trace\Attributes;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class LoggerTest extends TestCase
{
    private function record(string $body = 'x'): LogRecord
    {
        return new LogRecord(1, Severity::Info, 'info', $body, Attributes::create());
    }

    private function failing(string $message): LogRecordProcessorInterface
    {
        return new class ($message) implements LogRecordProcessorInterface {
            public int $flushes = 0;

            public function __construct(private readonly string $message)
            {
            }

            public function onEmit(LogRecord $record): void
            {
                throw new \RuntimeException($this->message);
            }

            public function forceFlush(): void
            {
                ++$this->flushes;
            }
        };
    }

    #[Test]
    public function everyProcessorGetsEveryRecordInOrderOfAddition(): void
    {
        $logger = new Logger();
        $first = new RecordingLogRecordProcessor();
        $second = new RecordingLogRecordProcessor();
        $logger->addLogRecordProcessor($first);
        $logger->addLogRecordProcessor($second);
        $records = [$this->record('a'), $this->record('b')];

        foreach ($records as $record) {
            $logger->emit($record);
        }

        $this->assertSame([$first, $second], $logger->getLogRecordProcessors());
        $this->assertSame($records, $first->records);
        $this->assertSame($records, $second->records);
    }

    #[Test]
    public function withoutAProcessorARecordGoesNowhere(): void
    {
        $logger = new Logger();
        $logger->emit($this->record());

        $this->assertSame([], $logger->getLogRecordProcessors());
    }

    #[Test]
    public function aThrowingProcessorKeepsNoneFromTheRecordAndTheFirstFailureIsRethrownAfterTheLast(): void
    {
        $logger = new Logger();
        $logger->addLogRecordProcessor($this->failing('first'));
        $recording = new RecordingLogRecordProcessor();
        $logger->addLogRecordProcessor($recording);
        $logger->addLogRecordProcessor($this->failing('second'));
        $last = new RecordingLogRecordProcessor();
        $logger->addLogRecordProcessor($last);
        $record = $this->record();

        try {
            $logger->emit($record);
            $this->fail('The failure must be rethrown.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('first', $exception->getMessage());
        }

        $this->assertSame([$record], $recording->records);
        $this->assertSame([$record], $last->records);
    }

    #[Test]
    public function emittingFlushesNothing(): void
    {
        $logger = new Logger();
        $processor = new RecordingLogRecordProcessor();
        $logger->addLogRecordProcessor($processor);

        $logger->emit($this->record());

        $this->assertSame(0, $processor->flushes, 'a flush is asked for, never a side effect of a record');
    }

    /**
     * A processor that writes its name into $calls when it is flushed, then runs $onFlush, the processor itself given.
     *
     * @param list<string> $calls
     * @param ?\Closure(LogRecordProcessorInterface): void $onFlush
     */
    private function flushing(array &$calls, string $name, ?\Closure $onFlush = null): LogRecordProcessorInterface
    {
        return new class ($calls, $name, $onFlush) implements LogRecordProcessorInterface {
            /** @var list<LogRecord> */
            public array $records = [];

            /**
             * @param list<string> $calls
             * @param ?\Closure(LogRecordProcessorInterface): void $onFlush
             */
            public function __construct(
                private array &$calls,
                private readonly string $name,
                private readonly ?\Closure $onFlush,
            ) {
            }

            public function onEmit(LogRecord $record): void
            {
                $this->records[] = $record;
            }

            public function forceFlush(): void
            {
                $this->calls[] = $this->name;
                if ($this->onFlush instanceof \Closure) {
                    ($this->onFlush)($this);
                }
            }
        };
    }

    #[Test]
    public function forceFlushReachesEveryProcessorOnceInOrderOfAddition(): void
    {
        $logger = new Logger();
        $calls = [];
        $logger->addLogRecordProcessor($this->flushing($calls, 'first'));
        $logger->addLogRecordProcessor($this->flushing($calls, 'second'));
        $logger->addLogRecordProcessor($this->flushing($calls, 'third'));

        $logger->forceFlush();

        $this->assertSame(['first', 'second', 'third'], $calls);
    }

    #[Test]
    public function withoutAProcessorForceFlushDoesNothing(): void
    {
        $logger = new Logger();

        $logger->forceFlush();

        $this->assertSame([], $logger->getLogRecordProcessors());
    }

    #[Test]
    public function forceFlushEmitsNothing(): void
    {
        $logger = new Logger();
        $processor = new RecordingLogRecordProcessor();
        $logger->addLogRecordProcessor($processor);

        $logger->forceFlush();
        $logger->forceFlush();

        $this->assertSame(2, $processor->flushes);
        $this->assertSame([], $processor->records);
    }

    #[Test]
    public function aThrowingFlushStopsNoOtherAndTheFirstFailureIsRethrownAfterTheLast(): void
    {
        $logger = new Logger();
        $calls = [];
        $logger->addLogRecordProcessor($this->flushing($calls, 'first', static fn (): never => throw new \RuntimeException('first')));
        $logger->addLogRecordProcessor($this->flushing($calls, 'second'));
        $logger->addLogRecordProcessor($this->flushing($calls, 'third', static fn (): never => throw new \LogicException('third')));
        $logger->addLogRecordProcessor($this->flushing($calls, 'last'));

        try {
            $logger->forceFlush();
            $this->fail('The failure must be rethrown.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('first', $exception->getMessage());
        }

        $this->assertSame(['first', 'second', 'third', 'last'], $calls);
    }

    #[Test]
    public function aFailedFlushLeavesTheNextOneWhole(): void
    {
        $logger = new Logger();
        $calls = [];
        $failures = 0;
        $logger->addLogRecordProcessor($this->flushing($calls, 'once', static function () use (&$failures): void {
            if (++$failures === 1) {
                throw new \RuntimeException('once');
            }
        }));
        $logger->addLogRecordProcessor($this->flushing($calls, 'other'));

        try {
            $logger->forceFlush();
        } catch (\RuntimeException) {
        }
        $logger->forceFlush();

        $this->assertSame(['once', 'other', 'once', 'other'], $calls);
    }

    /** A processor that flushes the logger from its own flush finds the whole list again, itself included. */
    #[Test]
    public function aNestedFlushFindsTheSameList(): void
    {
        $logger = new Logger();
        $calls = [];
        $isNested = false;
        $logger->addLogRecordProcessor($this->flushing($calls, 'first'));
        $logger->addLogRecordProcessor($this->flushing($calls, 'nesting', static function () use ($logger, &$isNested): void {
            if ($isNested) {
                return;
            }
            $isNested = true;
            $logger->forceFlush();
        }));
        $logger->addLogRecordProcessor($this->flushing($calls, 'last'));

        $logger->forceFlush();

        $this->assertSame(['first', 'nesting', 'first', 'nesting', 'last', 'last'], $calls);
    }

    /** A record emitted from a flush reaches every processor, those already flushed in this pass too. */
    #[Test]
    public function aRecordEmittedFromAFlushReachesEveryProcessor(): void
    {
        $logger = new Logger();
        $calls = [];
        $record = $this->record('from the flush');
        $first = $this->flushing($calls, 'first');
        $logger->addLogRecordProcessor($first);
        $logger->addLogRecordProcessor($this->flushing($calls, 'emitting', static fn () => $logger->emit($record)));
        $last = new RecordingLogRecordProcessor();
        $logger->addLogRecordProcessor($last);

        $logger->forceFlush();

        $this->assertSame([$record], $first->records);
        $this->assertSame([$record], $last->records);
        $this->assertSame(1, $last->flushes);
    }

    /** The list is the one of the call's start: a processor added by a flush waits for the next one. */
    #[Test]
    public function aProcessorAddedDuringAFlushIsFlushedByTheNextOne(): void
    {
        $logger = new Logger();
        $calls = [];
        $added = $this->flushing($calls, 'added');
        $isAdded = false;
        $logger->addLogRecordProcessor($this->flushing($calls, 'adding', static function () use ($logger, $added, &$isAdded): void {
            if (!$isAdded) {
                $isAdded = true;
                $logger->addLogRecordProcessor($added);
            }
        }));

        $logger->forceFlush();
        $this->assertSame(['adding'], $calls);

        $logger->forceFlush();
        $this->assertSame(['adding', 'adding', 'added'], $calls);
    }
}
