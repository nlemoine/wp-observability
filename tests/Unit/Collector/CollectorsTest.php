<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Collector;

use ColinODell\PsrTestLogger\TestLogger;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\CollectorInterface;
use n5s\WpObservability\Collector\Collectors;
use n5s\WpObservability\Exception\LogicException;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CollectorsTest extends TestCase
{
    /** @return array{CollectorInterface, \ArrayObject<int, Tracer>} */
    private function spy(): array
    {
        $seen = new \ArrayObject();
        $collector = new readonly class ($seen) implements CollectorInterface {
            /** @param \ArrayObject<int, Tracer> $seen */
            public function __construct(private \ArrayObject $seen)
            {
            }

            public function register(Tracer $tracer): void
            {
                $this->seen->append($tracer);
            }
        };

        return [$collector, $seen];
    }

    private function failing(string $message): CollectorInterface
    {
        return new readonly class ($message) implements CollectorInterface {
            public function __construct(private string $message)
            {
            }

            public function register(Tracer $tracer): void
            {
                throw new \RuntimeException($this->message);
            }
        };
    }

    #[Test]
    public function collectorsAddedBeforeAttachAreRegisteredOnAttach(): void
    {
        [$collector, $seen] = $this->spy();
        $tracer = new Tracer(new TestClock(1), TraceId::generate(), true);
        $collectors = new Collectors();
        $collectors->add($collector);

        $this->assertCount(0, $seen);
        $collectors->attach($tracer);
        $this->assertSame([$tracer], \iterator_to_array($seen));
    }

    #[Test]
    public function collectorsAddedAfterAttachAreRegisteredImmediately(): void
    {
        [$collector, $seen] = $this->spy();
        $tracer = new Tracer(new TestClock(1), TraceId::generate(), true);
        $collectors = new Collectors();
        $collectors->attach($tracer);

        $collectors->add($collector);

        $this->assertSame([$tracer], \iterator_to_array($seen));
    }

    #[Test]
    public function aThrowingCollectorDoesNotStopAttachFromRegisteringTheOthers(): void
    {
        [$first, $firstSeen] = $this->spy();
        [$last, $lastSeen] = $this->spy();
        $tracer = new Tracer(new TestClock(1), TraceId::generate(), true);
        $collectors = new Collectors();
        $collectors->add($first);
        $collectors->add(new readonly class () implements CollectorInterface {
            public function register(Tracer $tracer): void
            {
                throw new \RuntimeException('collector failure');
            }
        });
        $collectors->add($last);

        $thrown = null;
        try {
            $collectors->attach($tracer);
        } catch (\RuntimeException $exception) {
            $thrown = $exception;
        }

        $this->assertSame('collector failure', $thrown?->getMessage());
        $this->assertSame([$tracer], \iterator_to_array($firstSeen));
        $this->assertSame([$tracer], \iterator_to_array($lastSeen));

        [$later, $laterSeen] = $this->spy();
        $collectors->add($later);
        $this->assertSame([$tracer], \iterator_to_array($laterSeen));
    }

    #[Test]
    public function attachRethrowsTheFirstFailure(): void
    {
        [$recording, $seen] = $this->spy();
        $tracer = new Tracer(new TestClock(1), TraceId::generate(), true);
        $collectors = new Collectors();
        $collectors->add($this->failing('first failure'));
        $collectors->add($recording);
        $collectors->add($this->failing('second failure'));

        $thrown = null;
        try {
            $collectors->attach($tracer);
        } catch (\RuntimeException $exception) {
            $thrown = $exception;
        }

        $this->assertSame('first failure', $thrown?->getMessage());
        $this->assertSame([$tracer], \iterator_to_array($seen));
    }

    #[Test]
    public function aLateCollectorRegistersInsideTheRescueSoAThrowingOneIsContained(): void
    {
        [$before, $beforeSeen] = $this->spy();
        [$after, $afterSeen] = $this->spy();
        $tracer = new Tracer(new TestClock(1), TraceId::generate(), true);
        $logger = new TestLogger();
        $collectors = new Collectors(new Rescue($logger));
        $collectors->attach($tracer);

        $collectors->add($before);
        $collectors->add($this->failing('late failure'));
        $collectors->add($after);

        $this->assertCount(1, $logger->records);
        $this->assertSame('error', $logger->records[0]['level']);
        $this->assertStringStartsWith('[wp-observability] RuntimeException: late failure in ', (string) $logger->records[0]['message']);
        $this->assertSame([$tracer], \iterator_to_array($beforeSeen));
        $this->assertSame([$tracer], \iterator_to_array($afterSeen));
    }

    #[Test]
    public function aLateFailureIsThrownUnderRethrowOnceLogged(): void
    {
        $logger = new TestLogger();
        $collectors = new Collectors(new Rescue($logger, rethrow: true));
        $collectors->attach(new Tracer(new TestClock(1), TraceId::generate(), true));

        try {
            $collectors->add($this->failing('late failure'));
            $this->fail('the failure is rethrown');
        } catch (\RuntimeException $exception) {
            $this->assertSame('late failure', $exception->getMessage());
        }
        $this->assertCount(1, $logger->records);
    }

    #[Test]
    public function theRescuePlaysNoPartBeforeTheCollectorsAreAttached(): void
    {
        $logger = new TestLogger();
        $collectors = new Collectors(new Rescue($logger));
        $collectors->add($this->failing('attach failure'));

        $thrown = null;
        try {
            $collectors->attach(new Tracer(new TestClock(1), TraceId::generate(), true));
        } catch (\RuntimeException $exception) {
            $thrown = $exception;
        }

        $this->assertSame('attach failure', $thrown?->getMessage(), 'attach() keeps rethrowing the first failure');
        $this->assertCount(0, $logger->records, 'the Rescue saw nothing of attach()');
        [$late, $lateSeen] = $this->spy();
        $collectors->add($late);
        $this->assertCount(1, $lateSeen);
        $this->assertCount(0, $logger->records);
    }

    #[Test]
    public function withoutARescueALateFailureIsThrownIntoTheCaller(): void
    {
        $collectors = new Collectors();
        $collectors->attach(new Tracer(new TestClock(1), TraceId::generate(), true));

        $this->expectExceptionMessage('late failure');
        $collectors->add($this->failing('late failure'));
    }

    #[Test]
    public function attachingTwiceThrows(): void
    {
        $collectors = new Collectors();
        $collectors->attach(new Tracer(new TestClock(1), TraceId::generate(), true));

        $this->expectException(LogicException::class);
        $collectors->attach(new Tracer(new TestClock(1), TraceId::generate(), true));
    }
}
