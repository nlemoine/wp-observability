<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Support;

use n5s\WpObservability\Exception\TransportException;
use n5s\WpObservability\Tests\Support\RecordingTransport;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RecordingTransportTest extends TestCase
{
    #[Test]
    public function everyPayloadIsRecordedInOrderWithItsContentType(): void
    {
        $transport = new RecordingTransport();

        $transport->send('a', 'application/json');
        $transport->send('b', 'application/x-protobuf');

        $this->assertSame([['a', 'application/json'], ['b', 'application/x-protobuf']], $transport->sent);
    }

    #[Test]
    public function withoutAQueueEverySendAnswersNull(): void
    {
        $this->assertNull((new RecordingTransport())->send('a', 'application/json'));
    }

    #[Test]
    public function theQueueIsAnsweredInOrderThenNull(): void
    {
        $transport = new RecordingTransport();
        $transport->addResponse('{"partialSuccess":{}}');
        $transport->addResponse(null);
        $transport->addResponse('{}');

        $answers = [];
        foreach (['a', 'b', 'c', 'd'] as $payload) {
            $answers[] = $transport->send($payload, 'application/json');
        }

        $this->assertSame(['{"partialSuccess":{}}', null, '{}', null], $answers);
        $this->assertCount(4, $transport->sent);
    }

    #[Test]
    public function aQueuedThrowableIsThrownAfterThePayloadWasRecorded(): void
    {
        $transport = new RecordingTransport();
        $failure = new TransportException('down');
        $transport->addResponse($failure);
        $transport->addResponse('{}');

        try {
            $transport->send('a', 'application/json');
            $this->fail('the queued throwable is thrown');
        } catch (TransportException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame([['a', 'application/json']], $transport->sent);
        $this->assertSame('{}', $transport->send('b', 'application/json'), 'thrown once, the queue moves on');
    }

    #[Test]
    public function aQueuedClosureIsCalledWithThePayloadOnceItIsRecordedAndItsResultAnswers(): void
    {
        $transport = new RecordingTransport();
        $seen = [];
        $transport->addResponse(static function (string $payload, string $contentType) use ($transport, &$seen): string {
            $seen = [$payload, $contentType, \count($transport->sent)];

            return '{}';
        });

        $this->assertSame('{}', $transport->send('a', 'application/json'));
        $this->assertSame(['a', 'application/json', 1], $seen, 'the payload recorded before the closure runs');
        $this->assertNull($transport->send('b', 'application/json'), 'called once');
    }

    #[Test]
    public function aQueuedClosureMaySendAgainAndThrow(): void
    {
        $transport = new RecordingTransport();
        $transport->addResponse(static function () use ($transport): never {
            $transport->send('nested', 'application/json');

            throw new TransportException('down');
        });

        try {
            $transport->send('a', 'application/json');
            $this->fail('the closure\'s throwable reaches the caller');
        } catch (TransportException) {
            // Expected.
        }

        $this->assertSame(['a', 'nested'], \array_column($transport->sent, 0));
    }

    #[Test]
    public function anyThrowableCanBeQueued(): void
    {
        $transport = new RecordingTransport();
        $transport->addResponse(new \Error('not a transport failure'));

        $this->expectException(\Error::class);

        $transport->send('a', 'application/json');
    }
}
