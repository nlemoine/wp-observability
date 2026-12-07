<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Exception;

use n5s\WpObservability\Exception\ExceptionInterface;
use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Exception\InvalidLogLevelException;
use n5s\WpObservability\Exception\LogicException;
use n5s\WpObservability\Exception\RuntimeException;
use n5s\WpObservability\Exception\TransportException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ExceptionsTest extends TestCase
{
    /** @return iterable<string, array{\Throwable, class-string<\Throwable>}> */
    public static function exceptions(): iterable
    {
        yield 'invalid argument' => [new InvalidArgumentException('x'), \InvalidArgumentException::class];
        yield 'logic' => [new LogicException('x'), \LogicException::class];
        yield 'runtime' => [new RuntimeException('x'), \RuntimeException::class];
        yield 'transport' => [new TransportException('x'), RuntimeException::class];
        // PSR-3's own, which LoggerInterface::log() throws for an unknown level; an SPL InvalidArgumentException too.
        yield 'invalid log level' => [new InvalidLogLevelException('x'), \Psr\Log\InvalidArgumentException::class];
        yield 'invalid log level, SPL' => [new InvalidLogLevelException('x'), \InvalidArgumentException::class];
    }

    #[Test]
    #[DataProvider('exceptions')]
    public function everyExceptionIsAPackageExceptionAndKeepsItsSplParent(\Throwable $exception, string $parent): void
    {
        $this->assertInstanceOf(ExceptionInterface::class, $exception);
        $this->assertInstanceOf($parent, $exception);
    }

    #[Test]
    public function aTransportFailureIsNotRetryableByDefault(): void
    {
        $this->assertFalse((new TransportException('x'))->isRetryable());
        $this->assertFalse((new TransportException())->isRetryable());
    }

    #[Test]
    public function aTransportFailureBuiltRetryableSaysSo(): void
    {
        $exception = new TransportException('OTLP export failed.', retryable: true);

        $this->assertTrue($exception->isRetryable());
        $this->assertSame('OTLP export failed.', $exception->getMessage());
        $this->assertSame(0, $exception->getCode());
        $this->assertNull($exception->getPrevious(), 'a transport failure never carries its cause');
        $this->assertInstanceOf(ExceptionInterface::class, $exception);
        $this->assertInstanceOf(RuntimeException::class, $exception);
    }

    #[Test]
    public function aTransportFailureBuiltNotRetryableSaysSo(): void
    {
        $this->assertFalse((new TransportException('x', false))->isRetryable());
    }
}
