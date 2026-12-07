<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Export\Otlp;

use ColinODell\PsrTestLogger\TestLogger;
use Http\Client\Exception\NetworkException;
use Http\Client\Exception\RequestException;
use Http\Client\Exception\TransferException;
use Http\Mock\Client;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Exception\TransportException;
use n5s\WpObservability\Export\Otlp\Deadline;
use n5s\WpObservability\Export\Otlp\PsrTransport;
use n5s\WpObservability\Rescue;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Request;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

final class PsrTransportTest extends TestCase
{
    private const string ENDPOINT = 'https://collector.test/v1/traces';

    /** 2026-07-14T03:33:20Z, a whole second. */
    private const int NOW = 1_784_000_000_000_000_000;

    private const int MS = 1_000_000;

    private const int SECOND = 1_000_000_000;

    private Client $client;

    private TestClock $clock;

    /** @var list<int> every wait the transport asked for, in nanoseconds */
    private array $waits = [];

    /** @var list<array{int, int}> every draw the transport asked for */
    private array $draws = [];

    /** Whether the draw returns its upper bound instead of its lower one. */
    private bool $isUpperDraw = false;

    /** @var list<RequestInterface> what the scripted client received */
    private array $requests = [];

    /** @var list<string> the body each request carried, read to its end as a client does */
    private array $bodies = [];

    private PsrTransport $transport;

    protected function setUp(): void
    {
        $this->client = new Client();
        $this->clock = new TestClock(self::NOW);
        $this->transport = $this->transport(headers: ['Authorization' => 'Bearer t']);
    }

    /** @param array<string, string> $headers */
    private function transport(
        string $endpoint = self::ENDPOINT,
        array $headers = [],
        ?ClientInterface $client = null,
        ?Deadline $deadline = null,
        int $timeout = 10_000,
        bool $compression = false,
        int $retryDelay = PsrTransport::DEFAULT_RETRY_DELAY,
        int $maxRetries = PsrTransport::DEFAULT_MAX_RETRIES,
        ?\Closure $sleep = null,
        ?\Closure $gzencode = null,
        ?RequestFactoryInterface $requestFactory = null,
    ): PsrTransport {

        $factory = new Psr17Factory();

        return new PsrTransport(
            $client ?? $this->client,
            $requestFactory ?? $factory,
            $factory,
            $endpoint,
            $this->clock,
            $deadline ?? new Deadline($this->clock),
            $timeout,
            headers: $headers,
            compression: $compression,
            retryDelay: $retryDelay,
            maxRetries: $maxRetries,
            sleep: $sleep ?? $this->sleep(...),
            random: $this->random(...),
            gzencode: $gzencode,
        );
    }

    private function sleep(int $nanoseconds): void
    {
        $this->waits[] = $nanoseconds;
        $this->clock->advance($nanoseconds);
    }

    private function random(int $min, int $max): int
    {
        $this->draws[] = [$min, $max];

        return $this->isUpperDraw ? $max : $min;
    }

    /**
     * A client that answers in the order given, then 200 without a body; a closure is called with the request.
     *
     * @param ResponseInterface|\Throwable|\Closure(RequestInterface): ResponseInterface ...$results
     */
    private function answering(ResponseInterface|\Throwable|\Closure ...$results): ClientInterface
    {
        $handler = function (RequestInterface $request) use (&$results): ResponseInterface {
            $this->requests[] = $request;
            // As a client does: from where the stream stands to its end.
            $this->bodies[] = $request->getBody()->getContents();
            $result = \array_shift($results) ?? new Response(200);
            if ($result instanceof \Throwable) {
                throw $result;
            }

            return $result instanceof \Closure ? $result($request) : $result;
        };

        return new readonly class ($handler) implements ClientInterface {
            public function __construct(private \Closure $handler)
            {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $response = ($this->handler)($request);
                Assert::assertInstanceOf(ResponseInterface::class, $response);

                return $response;
            }
        };
    }

    /**
     * A response the PSR-7 implementation would refuse to build, or whose header and body are given as they are.
     *
     * @param list<string> $retryAfter
     */
    private function response(int $status, array $retryAfter = [], ?StreamInterface $body = null): ResponseInterface
    {
        $response = $this->createStub(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn($status);
        $response->method('getHeader')->willReturnCallback(static fn (string $name): array => \strtolower($name) === 'retry-after' ? $retryAfter : []);
        $response->method('getBody')->willReturn($body ?? (new Psr17Factory())->createStream(''));

        return $response;
    }

    private function sendCatching(PsrTransport $transport, string $payload = '{}'): ?TransportException
    {
        try {
            $transport->send($payload, 'application/json');
        } catch (TransportException $exception) {
            return $exception;
        }

        return null;
    }

    private function assertFailure(string $message, bool $isRetryable, ?TransportException $thrown): void
    {
        $this->assertInstanceOf(TransportException::class, $thrown);
        $this->assertSame($message, $thrown->getMessage());
        $this->assertSame($isRetryable, $thrown->isRetryable());
        $this->assertNull($thrown->getPrevious(), 'the cause is never attached');
        $this->assertSame(0, $thrown->getCode());
    }

    // The request.

    #[Test]
    public function itPostsThePayloadWithContentTypeAndConfiguredHeaders(): void
    {
        $this->client->addResponse(new Response(200, body: '{"partialSuccess":{}}'));

        $this->assertSame('{"partialSuccess":{}}', $this->transport->send('{"resourceSpans":[]}', 'application/json'), 'the body of a 2xx is returned');

        $request = $this->client->getLastRequest();
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame(self::ENDPOINT, (string) $request->getUri());
        $this->assertSame('application/json', $request->getHeaderLine('Content-Type'));
        $this->assertSame('Bearer t', $request->getHeaderLine('Authorization'));
        $this->assertSame(['identity'], $request->getHeader('Accept-Encoding'), 'a body the package reads without decoding it');
        $this->assertFalse($request->hasHeader('Content-Encoding'));
        $this->assertSame('{"resourceSpans":[]}', (string) $request->getBody());
    }

    #[Test]
    public function aConfiguredContentTypeDoesNotOverrideThePayloadOne(): void
    {
        $this->client->addResponse(new Response(200));

        $this->transport(headers: ['content-type' => 'text/plain'])->send('{}', 'application/json');

        $this->assertSame(['application/json'], $this->client->getLastRequest()->getHeader('Content-Type'));
    }

    #[Test]
    public function aConfiguredAcceptEncodingInAnyCaseIsKept(): void
    {
        $this->transport(headers: ['accept-ENCODING' => 'gzip'])->send('{}', 'application/json');

        $this->assertSame(['gzip'], $this->client->getLastRequest()->getHeader('Accept-Encoding'));
    }

    #[Test]
    public function aConfiguredContentEncodingDoesNotLabelAPlainBody(): void
    {
        $this->transport(headers: ['Content-Encoding' => 'gzip'])->send('{}', 'application/json');

        $this->assertFalse($this->client->getLastRequest()->hasHeader('Content-Encoding'));
    }

    // The status table.

    /** @return iterable<string, array{int}> */
    public static function successes(): iterable
    {
        yield '200' => [200];
        yield '204' => [204];
        yield '299' => [299];
    }

    #[Test]
    #[DataProvider('successes')]
    public function a2xxIsASuccessAtTheFirstAttempt(int $status): void
    {
        $transport = $this->transport(client: $this->answering($this->response($status)));

        $this->assertNull($transport->send('{}', 'application/json'));
        $this->assertCount(1, $this->requests);
        $this->assertSame([], $this->waits);
    }

    /** @return iterable<string, array{int}> */
    public static function retryableStatuses(): iterable
    {
        yield '429' => [429];
        yield '502' => [502];
        yield '503' => [503];
        yield '504' => [504];
    }

    #[Test]
    #[DataProvider('retryableStatuses')]
    public function aRetryableStatusIsTriedFourTimesThenGivenUpAsRetryable(int $status): void
    {
        $this->client->setDefaultResponse(new Response($status));

        $thrown = $this->sendCatching($this->transport());

        $this->assertCount(4, $this->client->getRequests());
        $this->assertSame([50 * self::MS, 100 * self::MS, 200 * self::MS], $this->waits);
        $this->assertFailure(\sprintf('OTLP export to https://collector.test/v1/traces returned HTTP %d. 4 attempts in 350 ms, no retry left.', $status), true, $thrown);
    }

    /** @return iterable<string, array{int}> */
    public static function failedStatuses(): iterable
    {
        foreach ([400, 401, 403, 404, 408, 413, 500, 501, 505, 599, 300, 301, 302, 304, 307, 308, 100, 199, 600, 99, 0] as $status) {
            yield (string) $status => [$status];
        }
    }

    #[Test]
    #[DataProvider('failedStatuses')]
    public function anyOtherStatusFailsAtOnceAndIsNeverFollowed(int $status): void
    {
        $response = $this->createStub(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn($status);
        $response->method('getHeader')->willReturn(['https://elsewhere.test/v1/traces']);
        $response->method('getHeaderLine')->willReturn('https://elsewhere.test/v1/traces');
        $response->method('getBody')->willReturn((new Psr17Factory())->createStream(''));

        $thrown = $this->sendCatching($this->transport(client: $this->answering($response)));

        $this->assertCount(1, $this->requests, 'a Location is not requested');
        $this->assertSame(self::ENDPOINT, (string) $this->requests[0]->getUri());
        $this->assertSame([], $this->waits);
        $this->assertSame([], $this->draws);
        $this->assertFailure(\sprintf('OTLP export to https://collector.test/v1/traces returned HTTP %d. 1 attempt in 0 ms.', $status), false, $thrown);
    }

    // What the client throws.

    /** @return iterable<string, array{\Throwable, string}> */
    public static function clientExceptions(): iterable
    {
        $request = new Request('POST', self::ENDPOINT);
        yield 'a NetworkExceptionInterface' => [new NetworkException('Connection refused', $request), 'Http\\Client\\Exception\\NetworkException: "Connection refused"'];
        yield 'a RequestExceptionInterface (a refused connection through Art4\'s adapter)' => [new RequestException('cURL error 7: Failed to connect', $request), 'Http\\Client\\Exception\\RequestException: "cURL error 7: Failed to connect"'];
        yield 'a bare ClientExceptionInterface' => [new TransferException('down'), 'Http\\Client\\Exception\\TransferException: "down"'];
    }

    #[Test]
    #[DataProvider('clientExceptions')]
    public function everyClientExceptionIsRetried(\Throwable $exception, string $cause): void
    {
        $thrown = $this->sendCatching($this->transport(client: $this->answering($exception, $exception, $exception, $exception)));

        $this->assertCount(4, $this->requests);
        $this->assertFailure(\sprintf('OTLP export to https://collector.test/v1/traces failed: %s. 4 attempts in 350 ms, no retry left.', $cause), true, $thrown);
    }

    /** @return iterable<string, array{\Throwable}> */
    public static function clientExceptionsAlone(): iterable
    {
        foreach (self::clientExceptions() as $name => [$exception]) {
            yield $name => [$exception];
        }
    }

    #[Test]
    #[DataProvider('clientExceptionsAlone')]
    public function aClientExceptionThenASuccessIsASuccess(\Throwable $exception): void
    {
        $transport = $this->transport(client: $this->answering($exception, new Response(200, body: 'ok')));

        $this->assertSame('ok', $transport->send('{}', 'application/json'));
        $this->assertCount(2, $this->requests);
    }

    /** @return iterable<string, array{\Throwable, string}> */
    public static function otherFailures(): iterable
    {
        yield 'a RuntimeException of an adapter' => [new \RuntimeException('could not post'), 'RuntimeException: "could not post"'];
        yield 'an Error' => [new \TypeError('wrong type'), 'TypeError: "wrong type"'];
        yield 'an InvalidArgumentException' => [new \InvalidArgumentException('bad'), 'InvalidArgumentException: "bad"'];
    }

    #[Test]
    #[DataProvider('otherFailures')]
    public function anyOtherThrowableOfTheClientFailsAtOnce(\Throwable $failure, string $cause): void
    {
        $thrown = $this->sendCatching($this->transport(client: $this->answering($failure)));

        $this->assertCount(1, $this->requests);
        $this->assertSame([], $this->waits);
        $this->assertFailure(\sprintf('OTLP export to https://collector.test/v1/traces failed: %s. 1 attempt in 0 ms.', $cause), false, $thrown);
    }

    #[Test]
    public function aFactoryFailureFailsAtOnceWithoutAnAttempt(): void
    {
        $requestFactory = new class implements RequestFactoryInterface {
            public function createRequest(string $method, $uri): RequestInterface
            {
                throw new \InvalidArgumentException('Unable to parse URI');
            }
        };

        $thrown = $this->sendCatching($this->transport(client: $this->answering(), requestFactory: $requestFactory));

        $this->assertSame([], $this->requests);
        $this->assertFailure('OTLP export to https://collector.test/v1/traces failed: InvalidArgumentException: "Unable to parse URI"', false, $thrown);
    }

    #[Test]
    public function anInvalidHeaderValueIsATransportExceptionAndNothingIsSent(): void
    {
        $thrown = $this->sendCatching($this->transport(headers: ['X-Key' => "a\r\nb"]));

        $this->assertInstanceOf(TransportException::class, $thrown);
        $this->assertStringStartsWith('OTLP export to https://collector.test/v1/traces failed: InvalidArgumentException: "', $thrown->getMessage());
        $this->assertFalse($thrown->isRetryable());
        $this->assertNull($thrown->getPrevious());
        $this->assertSame([], $this->client->getRequests());
    }

    #[Test]
    public function anInvalidHeaderNameIsATransportException(): void
    {
        $thrown = $this->sendCatching($this->transport(headers: ['X Key' => 'a']));

        $this->assertInstanceOf(TransportException::class, $thrown);
        $this->assertSame([], $this->client->getRequests());
    }

    #[Test]
    public function anUnparsableEndpointIsATransportExceptionThatHidesTheCredentials(): void
    {
        $thrown = $this->sendCatching($this->transport('http://user:secret@:80/v1/traces'));

        $this->assertInstanceOf(TransportException::class, $thrown);
        $this->assertStringNotContainsString('secret', $thrown->getMessage());
        $this->assertSame([], $this->client->getRequests());
    }

    // The number of attempts.

    /** @return iterable<string, array{int}> */
    public static function laterSuccesses(): iterable
    {
        yield 'the second attempt' => [2];
        yield 'the third attempt' => [3];
        yield 'the fourth attempt' => [4];
    }

    #[Test]
    #[DataProvider('laterSuccesses')]
    public function aSuccessAfterRetriesIsASuccess(int $attempt): void
    {
        $answers = \array_fill(0, $attempt - 1, new Response(503));
        $answers[] = new Response(200, body: '{}');

        $this->assertSame('{}', $this->transport(client: $this->answering(...$answers))->send('{}', 'application/json'));
        $this->assertCount($attempt, $this->requests);
        $this->assertCount($attempt - 1, $this->waits);
    }

    #[Test]
    public function aRetryCountOfZeroIsOneAttempt(): void
    {
        $thrown = $this->sendCatching($this->transport(client: $this->answering(new Response(503)), maxRetries: 0));

        $this->assertCount(1, $this->requests);
        $this->assertSame([], $this->draws);
        $this->assertFailure('OTLP export to https://collector.test/v1/traces returned HTTP 503. 1 attempt in 0 ms, no retry left.', true, $thrown);
    }

    #[Test]
    public function theWaitsAreTheBackoffAtTheLowerBoundOfTheJitter(): void
    {
        $this->client->setDefaultResponse(new Response(503));

        $this->sendCatching($this->transport());

        $this->assertSame([[50, 100], [100, 200], [200, 400]], $this->draws, 'whole milliseconds, half of the backoff to all of it');
        $this->assertSame([50 * self::MS, 100 * self::MS, 200 * self::MS], $this->waits);
    }

    #[Test]
    public function theWaitsAreTheBackoffAtTheUpperBoundOfTheJitter(): void
    {
        $this->isUpperDraw = true;
        $this->client->setDefaultResponse(new Response(503));

        $thrown = $this->sendCatching($this->transport());

        $this->assertSame([100 * self::MS, 200 * self::MS, 400 * self::MS], $this->waits);
        $this->assertSame('OTLP export to https://collector.test/v1/traces returned HTTP 503. 4 attempts in 700 ms, no retry left.', $thrown?->getMessage());
    }

    #[Test]
    public function theRetryDelayIsTheFirstBackoff(): void
    {
        $this->client->setDefaultResponse(new Response(503));

        $this->sendCatching($this->transport(retryDelay: 30, maxRetries: 2));

        $this->assertSame([[15, 30], [30, 60]], $this->draws);
    }

    #[Test]
    public function aRetryDelayOfZeroRetriesAtOnce(): void
    {
        $this->client->setDefaultResponse(new Response(503));

        $this->sendCatching($this->transport(retryDelay: 0));

        $this->assertSame([[0, 0], [0, 0], [0, 0]], $this->draws);
        $this->assertSame([0, 0, 0], $this->waits);
        $this->assertCount(4, $this->client->getRequests());
    }

    #[Test]
    public function aClientExceptionUnderARetryDelayOfZeroWaitsNothing(): void
    {
        $this->sendCatching($this->transport(client: $this->answering(...\array_fill(0, 4, new TransferException('down'))), retryDelay: 0));

        $this->assertSame([0, 0, 0], $this->waits, 'a client failure has no Retry-After');
    }

    #[Test]
    public function theDefaultSleepAndDrawAreUsedWhenNoneIsGiven(): void
    {
        // A retry delay of 0: random_int(0, 0) and time_nanosleep(0, 0), so that nothing really waits.
        $factory = new Psr17Factory();
        $transport = new PsrTransport($this->answering(new Response(503), new Response(200, body: 'ok')), $factory, $factory, self::ENDPOINT, $this->clock, new Deadline($this->clock), 10_000, retryDelay: 0);

        $this->assertSame('ok', $transport->send('{}', 'application/json'));
        $this->assertCount(2, $this->requests);
        $this->assertFalse($this->requests[0]->hasHeader('Content-Encoding'), 'no compression by default');
        $this->assertSame(['{}', '{}'], $this->bodies);
    }

    #[Test]
    public function aBackoffLongerThanTheTimeoutEndsTheRetriesWithoutAnOverflow(): void
    {
        // A sleep that never advances the clock: only the backoff's growth stops the retries, at 50 × 2^8 ms > 10 s.
        $sleep = function (int $nanoseconds): void {
            $this->waits[] = $nanoseconds;
        };

        $thrown = $this->sendCatching($this->transport(client: $this->answering(...\array_fill(0, 64, new Response(503))), maxRetries: 64, sleep: $sleep));

        $this->assertCount(9, $this->requests);
        $this->assertSame(6_400 * self::MS, $this->waits[7]);
        $this->assertSame([12_800, 25_600], $this->draws[8]);
        $this->assertFailure('OTLP export to https://collector.test/v1/traces returned HTTP 503. 9 attempts in 0 ms, the next wait would pass the export timeout.', true, $thrown);
    }

    #[Test]
    public function theLongestRetryDelayIsGivenUpWithoutAnOverflow(): void
    {
        $thrown = $this->sendCatching($this->transport(client: $this->answering(new Response(503)), retryDelay: 2_147_483_647, maxRetries: 64));

        $this->assertCount(1, $this->requests);
        $this->assertSame([[1_073_741_823, 2_147_483_647]], $this->draws);
        $this->assertSame('OTLP export to https://collector.test/v1/traces returned HTTP 503. 1 attempt in 0 ms, the next wait would pass the export timeout.', $thrown?->getMessage());
    }

    // Retry-After.

    /**
     * The asctime form has no zone, and what strtotime() makes of "-5" or "1.5" depends on the default one: UTC, as
     * WordPress sets it.
     *
     * @template T
     *
     * @param \Closure(): T $callback
     *
     * @return T
     */
    private function inUtc(\Closure $callback): mixed
    {
        $timezone = \date_default_timezone_get();
        \date_default_timezone_set('UTC'); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.timezone_change_date_default_timezone_set -- what WordPress sets, restored below.
        try {
            return $callback();
        } finally {
            \date_default_timezone_set($timezone); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.timezone_change_date_default_timezone_set -- the test's own value back.
        }
    }

    /**
     * One 503 carrying the header, then a success: the one wait, in nanoseconds.
     *
     * @param list<string> $retryAfter
     */
    private function waitFor(array $retryAfter, int $status = 503, int $retryDelay = PsrTransport::DEFAULT_RETRY_DELAY): ?int
    {
        $this->sendCatching($this->transport(client: $this->answering($this->response($status, $retryAfter), new Response(200)), retryDelay: $retryDelay));

        return $this->waits[0] ?? null;
    }

    /** @return iterable<string, array{list<string>, int}> the header's lines, and the wait */
    public static function retryAfters(): iterable
    {
        yield 'seconds' => [['5'], 5 * self::SECOND];
        yield 'seconds with whitespace' => [[" \t5 "], 5 * self::SECOND];
        yield 'zero' => [['0'], 50 * self::MS];
        yield 'leading zeros past nine digits' => [['0000000005'], 5 * self::SECOND];
        yield 'nine digits of zeros' => [['000000000'], 50 * self::MS];
        yield 'an IMF-fixdate' => [['Tue, 14 Jul 2026 03:33:25 GMT'], 5 * self::SECOND];
        yield 'an RFC 850 date' => [['Tuesday, 14-Jul-26 03:33:25 GMT'], 5 * self::SECOND];
        yield 'an asctime date' => [['Tue Jul 14 03:33:25 2026'], 5 * self::SECOND];
        yield 'a date one second ahead' => [['Tue, 14 Jul 2026 03:33:21 GMT'], 1 * self::SECOND];
        yield 'a date at the clock\'s now' => [['Tue, 14 Jul 2026 03:33:20 GMT'], 50 * self::MS];
        yield 'a date in the past' => [['Tue, 14 Jul 2026 03:33:15 GMT'], 50 * self::MS];
        yield 'a date long past' => [['Sun, 06 Nov 1994 08:49:37 GMT'], 50 * self::MS];
        yield 'text that is neither' => [['soon'], 50 * self::MS];
        yield 'an empty value' => [[''], 50 * self::MS];
        yield 'two lines: the first one' => [['2', '7'], 2 * self::SECOND];
        yield 'two values on one line: neither' => [['2, 7'], 50 * self::MS];
        // What strtotime() reads although HTTP does not, pinned as it behaves.
        yield '"5 seconds", relative to the clock' => [['5 seconds'], 5 * self::SECOND];
        yield '"1.5", read as 01:05 today, in the past' => [['1.5'], 50 * self::MS];
        yield '"+1 sec"' => [['+1 sec'], 1 * self::SECOND];
    }

    /** @param list<string> $retryAfter */
    #[Test]
    #[DataProvider('retryAfters')]
    public function retryAfterIsHonoured(array $retryAfter, int $wait): void
    {
        $this->assertSame($wait, $this->inUtc(fn (): ?int => $this->waitFor($retryAfter)));
        $this->assertCount(2, $this->requests);
    }

    /** @return iterable<string, array{list<string>}> */
    public static function retryAftersPastTheTimeout(): iterable
    {
        yield 'ten digits' => [['1000000000']];
        yield 'twenty digits' => [['99999999999999999999']];
        yield 'nine digits' => [['999999999']];
        yield 'eleven seconds' => [['11']];
        yield 'a date an hour ahead' => [['Tue, 14 Jul 2026 04:33:20 GMT']];
        yield 'a date in the year 9999' => [['Fri, 31 Dec 9999 23:59:59 GMT']];
        yield 'a timestamp past any int multiplication' => [['@99999999999999999']];
        // Read by strtotime() as a zone of -05:00: five hours ahead in UTC.
        yield '"-5"' => [['-5']];
    }

    /** @param list<string> $retryAfter */
    #[Test]
    #[DataProvider('retryAftersPastTheTimeout')]
    public function aRetryAfterPastTheTimeoutIsGivenUpWithoutAWait(array $retryAfter): void
    {
        $thrown = $this->inUtc(fn (): ?TransportException => $this->sendCatching($this->transport(client: $this->answering($this->response(429, $retryAfter)))));

        $this->assertCount(1, $this->requests);
        $this->assertSame([], $this->waits);
        $this->assertSame([], $this->draws, 'nothing drawn for a wait that cannot be');
        $this->assertFailure('OTLP export to https://collector.test/v1/traces returned HTTP 429. 1 attempt in 0 ms, the next wait would pass the export timeout.', true, $thrown);
    }

    #[Test]
    public function aRetryAfterAtTheWholeTimeoutIsGivenUp(): void
    {
        // Ten seconds fit the conversion but end on the deadline.
        $thrown = $this->sendCatching($this->transport(client: $this->answering($this->response(503, ['10']))));

        $this->assertSame([], $this->waits);
        $this->assertSame('OTLP export to https://collector.test/v1/traces returned HTTP 503. 1 attempt in 0 ms, the next wait would pass the export timeout.', $thrown?->getMessage());
    }

    #[Test]
    public function aRetryAfterOfTheTimeoutsWholeSecondsFitsATimeoutWithAFraction(): void
    {
        $result = $this->transport(client: $this->answering($this->response(503, ['10']), new Response(200, body: 'ok')), timeout: 10_500)->send('{}', 'application/json');

        $this->assertSame('ok', $result);
        $this->assertSame([10 * self::SECOND], $this->waits);
    }

    #[Test]
    public function aRetryAfterBelowTheBackoffWaitsTheBackoff(): void
    {
        // A first backoff of 2 to 4 s.
        $this->assertSame(2 * self::SECOND, $this->waitFor(['1'], retryDelay: 4_000));
    }

    #[Test]
    public function aRetryAfterAboveTheBackoffWaitsTheHeader(): void
    {
        $this->assertSame(3 * self::SECOND, $this->waitFor(['3'], retryDelay: 4_000));
        $this->assertSame([[2_000, 4_000]], $this->draws);
    }

    #[Test]
    #[DataProvider('retryableStatuses')]
    public function retryAfterIsHonouredOnEachRetryableStatus(int $status): void
    {
        $this->assertSame(2 * self::SECOND, $this->waitFor(['2'], $status));
    }

    #[Test]
    public function retryAfterIsIgnoredOnAStatusThatIsNotRetried(): void
    {
        $this->assertNull($this->waitFor(['1'], 400));
        $this->assertCount(1, $this->requests);
    }

    #[Test]
    public function retryAfterIsIgnoredOnASuccess(): void
    {
        $this->assertNull($this->waitFor(['1'], 200));
        $this->assertCount(1, $this->requests);
    }

    #[Test]
    public function aClientExceptionWaitsTheBackoff(): void
    {
        $this->sendCatching($this->transport(client: $this->answering(new TransferException('down'))));

        $this->assertSame([50 * self::MS], $this->waits);
    }

    // The budget.

    #[Test]
    public function aWaitEndingOneNanosecondBeforeTheDeadlineIsSlept(): void
    {
        $attempt = function (): ResponseInterface {
            $this->clock->advance(950 * self::MS - 1);

            return new Response(503);
        };

        $result = $this->transport(client: $this->answering($attempt, new Response(200, body: 'ok')), timeout: 1_000)->send('{}', 'application/json');

        $this->assertSame('ok', $result);
        $this->assertSame([50 * self::MS], $this->waits);
        $this->assertCount(2, $this->requests);
    }

    #[Test]
    public function aWaitEndingOnTheDeadlineIsNotSlept(): void
    {
        $attempt = function (): ResponseInterface {
            $this->clock->advance(950 * self::MS);

            return new Response(503);
        };

        $thrown = $this->sendCatching($this->transport(client: $this->answering($attempt), timeout: 1_000));

        $this->assertSame([], $this->waits);
        $this->assertCount(1, $this->requests);
        $this->assertFailure('OTLP export to https://collector.test/v1/traces returned HTTP 503. 1 attempt in 950 ms, the next wait would pass the export timeout.', true, $thrown);
    }

    #[Test]
    public function noAttemptStartsOnceTheDeadlinePassedTheFirstIncluded(): void
    {
        $deadline = new Deadline($this->clock);
        $deadline->start();
        $this->clock->advance(10 * self::SECOND);

        $thrown = $this->sendCatching($this->transport(client: $this->answering(), deadline: $deadline));

        $this->assertSame([], $this->requests);
        $this->assertFailure('OTLP export to https://collector.test/v1/traces failed: the export timeout was spent. 0 attempts in 0 ms.', true, $thrown);
    }

    #[Test]
    public function anAttemptStartsOneNanosecondBeforeTheDeadline(): void
    {
        $deadline = new Deadline($this->clock);
        $deadline->start();
        $this->clock->advance(10 * self::SECOND - 1);

        $this->assertNull($this->transport(client: $this->answering(), deadline: $deadline)->send('{}', 'application/json'));
        $this->assertCount(1, $this->requests);
    }

    #[Test]
    public function anAttemptThatPassesTheDeadlineHasNoFurtherAttempt(): void
    {
        $attempt = function (): ResponseInterface {
            $this->clock->advance(10 * self::SECOND + 1);

            return new Response(503);
        };

        $thrown = $this->sendCatching($this->transport(client: $this->answering($attempt)));

        $this->assertCount(1, $this->requests);
        $this->assertSame([], $this->draws);
        $this->assertFailure('OTLP export to https://collector.test/v1/traces returned HTTP 503. 1 attempt in 10000 ms, the export timeout was spent.', true, $thrown);
    }

    #[Test]
    public function aSleepThatReturnsEarlyIsFollowedByTheAttempt(): void
    {
        // A signal cut it short: the clock did not move.
        $sleep = function (int $nanoseconds): void {
            $this->waits[] = $nanoseconds;
        };

        $result = $this->transport(client: $this->answering(new Response(503), new Response(200, body: 'ok')), sleep: $sleep)->send('{}', 'application/json');

        $this->assertSame('ok', $result);
        $this->assertCount(2, $this->requests);
    }

    #[Test]
    public function aSleepThatOutlastsTheDeadlineIsNotFollowedByAnAttempt(): void
    {
        $sleep = function (int $nanoseconds): void {
            $this->waits[] = $nanoseconds;
            $this->clock->advance(10 * self::SECOND);
        };

        $thrown = $this->sendCatching($this->transport(client: $this->answering(new Response(503)), sleep: $sleep));

        $this->assertSame([50 * self::MS], $this->waits);
        $this->assertCount(1, $this->requests);
        $this->assertFailure('OTLP export to https://collector.test/v1/traces returned HTTP 503. 1 attempt in 10000 ms, the export timeout was spent.', true, $thrown);
    }

    // The shared start.

    #[Test]
    public function twoTransportsOnOneStartedDeadlineStopAtTheirOwnTimeout(): void
    {
        $deadline = new Deadline($this->clock);
        $deadline->start();
        $this->clock->advance(3 * self::SECOND);
        $logs = $this->transport(client: $this->answering(), deadline: $deadline, timeout: 3_000);
        $traces = $this->transport(client: $this->answering(), deadline: $deadline, timeout: 10_000);

        $this->assertSame('OTLP export to https://collector.test/v1/traces failed: the export timeout was spent. 0 attempts in 0 ms.', $this->sendCatching($logs)?->getMessage());
        $this->assertNull($this->sendCatching($traces));
        $this->assertCount(1, $this->requests);
    }

    #[Test]
    public function aSharedDeadlineBoundsTheWaitsOfTheSecondTransport(): void
    {
        $deadline = new Deadline($this->clock);
        $deadline->start();
        $this->clock->advance(9_950 * self::MS);

        $thrown = $this->sendCatching($this->transport(client: $this->answering(new Response(503)), deadline: $deadline));

        $this->assertSame([], $this->waits, 'the 50 ms wait would end on the deadline');
        $this->assertSame('OTLP export to https://collector.test/v1/traces returned HTTP 503. 1 attempt in 0 ms, the next wait would pass the export timeout.', $thrown?->getMessage());
    }

    #[Test]
    public function withoutAStartedDeadlineEachSendCountsFromItsOwnStart(): void
    {
        $deadline = new Deadline($this->clock);
        $slow = (fn (ResponseInterface $response): \Closure => function () use ($response): ResponseInterface {
            $this->clock->advance(600 * self::MS);

            return $response;
        });
        $transport = $this->transport(client: $this->answering($slow(new Response(200)), $slow(new Response(503)), new Response(200, body: 'ok')), deadline: $deadline, timeout: 1_000);

        $this->assertNull($transport->send('{}', 'application/json'));
        // 1.2 s after the first send began: a budget counted from it would be spent.
        $this->assertSame('ok', $transport->send('{}', 'application/json'));
        $this->assertSame([50 * self::MS], $this->waits);
        $this->assertFalse($deadline->hasStarted(), 'the shared deadline is left to the final step');
    }

    #[Test]
    public function onceTheSharedDeadlineStartedTheNextSendCountsFromIt(): void
    {
        $deadline = new Deadline($this->clock);
        $transport = $this->transport(client: $this->answering(), deadline: $deadline, timeout: 1_000);
        $transport->send('{}', 'application/json');
        $deadline->start();
        $this->clock->advance(1_000 * self::MS);

        $this->assertSame('OTLP export to https://collector.test/v1/traces failed: the export timeout was spent. 0 attempts in 0 ms.', $this->sendCatching($transport)?->getMessage());
        $this->assertCount(1, $this->requests);
    }

    // The body.

    #[Test]
    public function eachAttemptReceivesTheSameBytes(): void
    {
        $this->sendCatching($this->transport(client: $this->answering(new Response(503), new Response(503), new Response(200))), '{"resourceSpans":[]}');

        $this->assertSame(['{"resourceSpans":[]}', '{"resourceSpans":[]}', '{"resourceSpans":[]}'], $this->bodies);
    }

    #[Test]
    public function aCompressedBodyIsGzippedOnceForEveryAttempt(): void
    {
        $calls = 0;
        $gzencode = static function (string $data) use (&$calls): string|false {
            ++$calls;

            return \gzencode($data);
        };
        $client = $this->answering(new Response(503), new Response(503), new Response(503), new Response(503));

        $this->sendCatching($this->transport(headers: ['content-encoding' => 'br'], client: $client, compression: true, gzencode: $gzencode), '{"resourceLogs":[]}');

        $this->assertSame(1, $calls);
        $this->assertCount(4, $this->bodies);
        foreach ($this->requests as $index => $request) {
            $this->assertSame(['gzip'], $request->getHeader('Content-Encoding'), 'set after the configured headers');
            $this->assertSame('{"resourceLogs":[]}', \gzdecode($this->bodies[$index]));
        }
    }

    #[Test]
    public function theDefaultEncoderIsGzencode(): void
    {
        $this->transport(client: $this->answering(), compression: true)->send('{"resourceSpans":[]}', 'application/json');

        $this->assertSame(['gzip'], $this->requests[0]->getHeader('Content-Encoding'));
        $this->assertSame('{"resourceSpans":[]}', \gzdecode($this->bodies[0]));
    }

    #[Test]
    public function aFailingEncoderSendsThePlainBodyWithoutTheHeader(): void
    {
        $gzencode = static fn (string $data): false => false;

        $this->transport(headers: ['Content-Encoding' => 'gzip'], client: $this->answering(), compression: true, gzencode: $gzencode)->send('{}', 'application/json');

        $this->assertSame(['{}'], $this->bodies);
        $this->assertFalse($this->requests[0]->hasHeader('Content-Encoding'));
    }

    #[Test]
    public function withoutCompressionTheEncoderIsNeverCalled(): void
    {
        $gzencode = static fn (string $data): never => throw new \LogicException('called');

        $this->transport(client: $this->answering(), gzencode: $gzencode)->send('{}', 'application/json');

        $this->assertSame(['{}'], $this->bodies);
        $this->assertFalse($this->requests[0]->hasHeader('Content-Encoding'));
    }

    // The response.

    #[Test]
    public function anEmptyBodyIsNull(): void
    {
        $this->assertNull($this->transport(client: $this->answering(new Response(200, body: '')))->send('{}', 'application/json'));
    }

    #[Test]
    public function aStreamHandedBackAtItsEndIsRewound(): void
    {
        $response = new Response(200, body: '{"partialSuccess":{"rejectedSpans":"1"}}');
        $response->getBody()->getContents();

        $this->assertSame('{"partialSuccess":{"rejectedSpans":"1"}}', $this->transport(client: $this->answering($response))->send('{}', 'application/json'));
    }

    /** @return iterable<string, array{int, bool}> the body's length, and whether it passes the limit */
    public static function bodySizes(): iterable
    {
        yield 'at the limit' => [PsrTransport::MAX_RESPONSE_BODY_SIZE, false];
        yield 'one byte past it' => [PsrTransport::MAX_RESPONSE_BODY_SIZE + 1, true];
    }

    #[Test]
    #[DataProvider('bodySizes')]
    public function theLimitByDeclaredSize(int $length, bool $isPast): void
    {
        $thrown = $this->sendCatching($this->transport(client: $this->answering(new Response(200, body: \str_repeat('a', $length)))));

        $this->assertSame($isPast ? 'OTLP export to https://collector.test/v1/traces returned HTTP 200, but the response was discarded: its body passes 65536 bytes. 1 attempt in 0 ms.' : null, $thrown?->getMessage());
        $this->assertSame($isPast ? false : null, $thrown?->isRetryable());
        $this->assertCount(1, $this->requests);
    }

    #[Test]
    public function aDeclaredSizePastTheLimitReadsNothing(): void
    {
        $stream = $this->createMock(StreamInterface::class);
        $stream->method('getSize')->willReturn(\PHP_INT_MAX);
        $stream->expects($this->never())->method('read');
        $stream->expects($this->never())->method('getContents');
        $stream->expects($this->never())->method('__toString');

        $thrown = $this->sendCatching($this->transport(client: $this->answering($this->response(200, body: $stream))));

        $this->assertSame('OTLP export to https://collector.test/v1/traces returned HTTP 200, but the response was discarded: its body passes 65536 bytes. 1 attempt in 0 ms.', $thrown?->getMessage());
    }

    /** A stream of unknown size, not seekable, that gives $length bytes in chunks of at most 1,024: the limit is 64 of them. */
    private function chunked(int $length): StreamInterface
    {
        $left = $length;
        $stream = $this->createStub(StreamInterface::class);
        $stream->method('getSize')->willReturn(null);
        $stream->method('isSeekable')->willReturn(false);
        $stream->method('eof')->willReturnCallback(static function () use (&$left): bool {
            return $left === 0;
        });
        $stream->method('read')->willReturnCallback(static function (int $wanted) use (&$left): string {
            $chunk = \min($wanted, 1024, $left);
            $left -= $chunk;

            return \str_repeat('a', $chunk);
        });

        return $stream;
    }

    #[Test]
    #[DataProvider('bodySizes')]
    public function theLimitByChunksWhenTheSizeIsUnknown(int $length, bool $isPast): void
    {
        $transport = $this->transport(client: $this->answering($this->response(200, body: $this->chunked($length))));

        if ($isPast) {
            $this->assertFailure('OTLP export to https://collector.test/v1/traces returned HTTP 200, but the response was discarded: its body passes 65536 bytes. 1 attempt in 0 ms.', false, $this->sendCatching($transport));

            return;
        }
        $this->assertSame(\str_repeat('a', $length), $transport->send('{}', 'application/json'));
    }

    #[Test]
    public function aChunkedBodyIsReadNoFurtherThanOneBytePastTheLimit(): void
    {
        $read = 0;
        $stream = $this->createStub(StreamInterface::class);
        $stream->method('getSize')->willReturn(null);
        $stream->method('eof')->willReturn(false);
        $stream->method('read')->willReturnCallback(static function (int $wanted) use (&$read): string {
            $chunk = \min($wanted, 40_000);
            $read += $chunk;

            return \str_repeat('a', $chunk);
        });

        $this->sendCatching($this->transport(client: $this->answering($this->response(200, body: $stream))));

        $this->assertSame(PsrTransport::MAX_RESPONSE_BODY_SIZE + 1, $read);
    }

    /** @return iterable<string, array{\Closure(): StreamInterface}> */
    public static function unreadableStreams(): iterable
    {
        yield 'a stream that throws while read' => [static function (): StreamInterface {
            $stream = self::createStub(StreamInterface::class);
            $stream->method('read')->willThrowException(new \RuntimeException('connection reset'));

            return $stream;
        },];
        yield 'an unreadable stream' => [static function (): StreamInterface {
            $stream = self::createStub(StreamInterface::class);
            $stream->method('isReadable')->willReturn(false);
            $stream->method('read')->willThrowException(new \RuntimeException('Cannot read from non-readable stream'));

            return $stream;
        },];
        yield 'a stream that throws while rewound' => [static function (): StreamInterface {
            $stream = self::createStub(StreamInterface::class);
            $stream->method('isSeekable')->willReturn(true);
            $stream->method('rewind')->willThrowException(new \RuntimeException('Unable to seek'));

            return $stream;
        },];
        yield 'a stream that throws an Error' => [static function (): StreamInterface {
            $stream = self::createStub(StreamInterface::class);
            $stream->method('getSize')->willThrowException(new \Error('detached'));

            return $stream;
        },];
        yield 'a non-seekable stream at its end' => [static function (): StreamInterface {
            $stream = self::createStub(StreamInterface::class);
            $stream->method('isSeekable')->willReturn(false);
            $stream->method('eof')->willReturn(true);
            $stream->method('read')->willThrowException(new \LogicException('read at the end'));

            return $stream;
        },];
        yield 'a stream that gives nothing without being at its end' => [static function (): StreamInterface {
            $stream = self::createStub(StreamInterface::class);
            $stream->method('eof')->willReturn(false);
            $stream->method('read')->willReturn('');

            return $stream;
        },];
    }

    /** @param \Closure(): StreamInterface $stream */
    #[Test]
    #[DataProvider('unreadableStreams')]
    public function a2xxWhoseBodyCannotBeReadIsASuccessWithoutABody(\Closure $stream): void
    {
        $this->assertNull($this->transport(client: $this->answering($this->response(200, body: $stream())))->send('{}', 'application/json'));
        $this->assertCount(1, $this->requests);
    }

    #[Test]
    public function nothingIsReadOnceTheStreamSaysItIsAtItsEnd(): void
    {
        $stream = $this->createStub(StreamInterface::class);
        $stream->method('eof')->willReturn(true);
        $stream->method('read')->willReturn('read past the end');

        $this->assertNull($this->transport(client: $this->answering($this->response(200, body: $stream)))->send('{}', 'application/json'));
    }

    #[Test]
    public function aNonSeekableStreamIsReadFromWhereItStands(): void
    {
        $this->assertSame(\str_repeat('a', 2500), $this->transport(client: $this->answering($this->response(200, body: $this->chunked(2500))))->send('{}', 'application/json'));
    }

    /** @param \Closure(): StreamInterface $stream */
    #[Test]
    #[DataProvider('unreadableStreams')]
    public function aFailureWhoseBodyCannotBeReadIsTheStatusAlone(\Closure $stream): void
    {
        $thrown = $this->sendCatching($this->transport(client: $this->answering($this->response(400, body: $stream()))));

        $this->assertSame('OTLP export to https://collector.test/v1/traces returned HTTP 400. 1 attempt in 0 ms.', $thrown?->getMessage());
    }

    // The failure's message.

    /** @return iterable<string, array{string, string}> a 400's body, and what the message says after the status */
    public static function failureBodies(): iterable
    {
        yield 'a Status' => ['{"code":3,"message":"invalid trace id"}', ': "invalid trace id"'];
        yield 'a Status with details' => ['{"code":3,"message":"bad","details":[{"@type":"type.googleapis.com/google.rpc.ErrorInfo","metadata":{"k":"v"}}]}', ': "bad"'];
        yield 'a URL in the message, redacted' => ['{"message":"see https://user:secret@collector.test/v1/traces?key=k for details"}', ': "see https://collector.test/v1/traces"'];
        yield 'a line break, quoted' => ['{"message":"bad\\nINFO forged line"}', ': "bad\\nINFO forged line"'];
        yield 'a quote, escaped' => ['{"message":"a \\"b\\""}', ': "a \\"b\\""'];
        yield 'a non-ASCII character, escaped' => ['{"message":"a\\u00e9"}', ': "a\\u00e9"'];
        yield 'nested at the depth' => ['{"message":"m","details":[{"a":{"b":{"c":1}}}]}', ': "m"'];
        yield 'not JSON' => ['Bad Request', ''];
        yield 'an empty body' => ['', ''];
        yield 'JSON without a message' => ['{"code":3}', ''];
        yield 'a message that is not a string' => ['{"message":3}', ''];
        yield 'an empty message' => ['{"message":""}', ''];
        yield 'a list' => ['["message"]', ''];
        yield 'a string' => ['"message"', ''];
        yield 'nested past the depth' => ['{"message":"m","details":[{"a":{"b":{"c":{"d":1}}}}]}', ''];
        yield 'larger than the limit' => ['{"message":"m","pad":"' . \str_repeat('a', PsrTransport::MAX_RESPONSE_BODY_SIZE) . '"}', ''];
    }

    #[Test]
    #[DataProvider('failureBodies')]
    public function theReceiversMessageJoinsTheStatus(string $body, string $message): void
    {
        $thrown = $this->sendCatching($this->transport(client: $this->answering(new Response(400, body: $body))));

        $this->assertFailure(\sprintf('OTLP export to https://collector.test/v1/traces returned HTTP 400%s. 1 attempt in 0 ms.', $message), false, $thrown);
    }

    #[Test]
    public function anInvalidUtf8MessageIsSubstituted(): void
    {
        $thrown = $this->sendCatching($this->transport(client: $this->answering(new Response(400, body: "{\"message\":\"a\xff\"}"))));

        $this->assertSame('OTLP export to https://collector.test/v1/traces returned HTTP 400. 1 attempt in 0 ms.', $thrown?->getMessage(), 'json_decode() refuses it: no message');
    }

    #[Test]
    public function theMessageIsCutAt200BytesOnACharacterBoundary(): void
    {
        // "é" takes bytes 199 and 200: the cut moves back before it.
        $message = \str_repeat('a', 199) . 'é' . \str_repeat('b', 50);

        $thrown = $this->sendCatching($this->transport(client: $this->answering(new Response(400, body: (string) \json_encode(['message' => $message])))));

        $this->assertSame(\sprintf('OTLP export to https://collector.test/v1/traces returned HTTP 400: "%s". 1 attempt in 0 ms.', \str_repeat('a', 199)), $thrown?->getMessage());
    }

    #[Test]
    public function aMessageOf200BytesIsKeptWhole(): void
    {
        $message = \str_repeat('a', 198) . 'é';

        $thrown = $this->sendCatching($this->transport(client: $this->answering(new Response(400, body: (string) \json_encode(['message' => $message])))));

        $this->assertSame(\sprintf('OTLP export to https://collector.test/v1/traces returned HTTP 400: "%s\\u00e9". 1 attempt in 0 ms.', \str_repeat('a', 198)), $thrown?->getMessage());
    }

    #[Test]
    public function aUrlPastTheCutIsRedactedBeforeIt(): void
    {
        // Cut first, the userinfo would lose the "@" the redactor finds it by.
        $message = \str_repeat('x', 180) . ' https://user:secretsecret@collector.test/v1/traces';

        $thrown = $this->sendCatching($this->transport(client: $this->answering(new Response(400, body: (string) \json_encode(['message' => $message])))));

        $this->assertSame(\sprintf('OTLP export to https://collector.test/v1/traces returned HTTP 400: "%s https://collector.t". 1 attempt in 0 ms.', \str_repeat('x', 180)), $thrown?->getMessage());
    }

    #[Test]
    public function theMessageOfTheLastRetryableAnswerIsReported(): void
    {
        $answers = [new Response(503, body: '{"message":"first"}'), new Response(503), new Response(503), new Response(503, body: '{"message":"overloaded"}')];

        $thrown = $this->sendCatching($this->transport(client: $this->answering(...$answers)));

        $this->assertFailure('OTLP export to https://collector.test/v1/traces returned HTTP 503: "overloaded". 4 attempts in 350 ms, no retry left.', true, $thrown);
    }

    #[Test]
    public function theBodyOfAFailureIsNeverReturned(): void
    {
        $this->assertInstanceOf(TransportException::class, $this->sendCatching($this->transport(client: $this->answering(new Response(400, body: '{"partialSuccess":{}}')))));
    }

    #[Test]
    public function aClientExceptionIsWrapped(): void
    {
        // HTTPlug's TransferException is a PSR-18 ClientExceptionInterface the mock client accepts without deprecation.
        $cause = new TransferException('down', 7);

        $thrown = $this->sendCatching($this->transport(client: $this->answering($cause), maxRetries: 0));

        $this->assertFailure('OTLP export to https://collector.test/v1/traces failed: Http\\Client\\Exception\\TransferException: "down". 1 attempt in 0 ms, no retry left.', true, $thrown);
    }

    #[Test]
    public function aPasswordContainingAnAtSignIsScrubbedUpToTheLastAtSign(): void
    {
        $this->client->addException(new TransferException('could not reach http://user:p@ss@collector/v1/traces'));

        $message = (string) $this->sendCatching($this->transport(maxRetries: 0))?->getMessage();

        $this->assertSame('OTLP export to https://collector.test/v1/traces failed: Http\\Client\\Exception\\TransferException: "could not reach http://collector/v1/traces". 1 attempt in 0 ms, no retry left.', $message);
        $this->assertStringNotContainsString('ss@', $message);
    }

    #[Test]
    public function messagesReportTheEndpointWithoutUserinfoOrQuery(): void
    {
        $transport = $this->transport('HTTPS://user:secret@Collector.Test:443/v1/traces?api_key=k', maxRetries: 0);
        // PSR-7 implementations normalise the URL they echo back: lowercase scheme and host, default port dropped.
        $cause = new TransferException('could not reach https://user:secret@collector.test/v1/traces?api_key=k');
        $this->client->addException($cause);

        $thrown = $this->sendCatching($transport);

        $message = (string) $thrown?->getMessage();
        $this->assertStringNotContainsString('secret', $message);
        $this->assertStringNotContainsString('api_key', $message);
        $this->assertSame('OTLP export to HTTPS://Collector.Test:443/v1/traces failed: Http\\Client\\Exception\\TransferException: "could not reach https://collector.test/v1/traces". 1 attempt in 0 ms, no retry left.', $message);
        $this->assertNull($thrown?->getPrevious());

        $this->client->addResponse(new Response(500));
        $this->assertSame('OTLP export to HTTPS://Collector.Test:443/v1/traces returned HTTP 500. 1 attempt in 0 ms.', $this->sendCatching($transport)?->getMessage());
    }

    #[Test]
    public function aCauseWithAStringCodeIsWrapped(): void
    {
        // PDOException-style: the code of an exception may be a string, which the int $code of a constructor rejects.
        // Based on HTTPlug's TransferException (a PSR-18 ClientExceptionInterface) so the mock client raises no deprecation.
        $cause = new class ('driver failure') extends TransferException {
            public function __construct(string $message)
            {
                parent::__construct($message);
                $this->code = 'HY000';
            }
        };
        $this->client->addException($cause);

        $thrown = $this->sendCatching($this->transport(maxRetries: 0));

        // get_debug_type(): an anonymous class is named after its parent, without the NUL byte and the path of ::class.
        $this->assertFailure('OTLP export to https://collector.test/v1/traces failed: Http\\Client\\Exception\\TransferException@anonymous: "driver failure". 1 attempt in 0 ms, no retry left.', true, $thrown);
    }

    /**
     * A client built on PHP's streams quotes the server's status line in its message, line break included: quoted, the
     * message cannot start a second line in the site's log.
     */
    #[Test]
    public function aLineBreakInTheClientsMessageCannotForgeALine(): void
    {
        $this->client->addException(new TransferException("HTTP request failed! HTTP/1.1 503 Busy\r\n[wp-observability] 0 log record(s) lost: forged"));

        $message = (string) $this->sendCatching($this->transport(maxRetries: 0))?->getMessage();

        $this->assertSame('OTLP export to https://collector.test/v1/traces failed: Http\\Client\\Exception\\TransferException: "HTTP request failed! HTTP/1.1 503 Busy\\r\\n[wp-observability] 0 log record(s) lost: forged". 1 attempt in 0 ms, no retry left.', $message);
        $this->assertStringNotContainsString("\n", $message);
        $this->assertStringNotContainsString("\r", $message);
    }

    /** @return iterable<string, array{string, string}> the client's message, what the failure quotes of it */
    public static function longClientMessages(): iterable
    {
        yield 'ASCII' => [\str_repeat('a', 3000), \str_repeat('a', 200)];
        // "é" is two bytes: the 200th byte would split it, so the cut moves before it.
        yield 'a character across the cut' => [\str_repeat('a', 199) . 'é' . \str_repeat('a', 100), \str_repeat('a', 199)];
        // Redacted first: a cut inside the userinfo would leave it without the "@" the redaction finds it by.
        yield 'a URL across the cut' => [\str_repeat('a', 180) . ' http://user:secret@collector.test/v1/traces?key=secret', \str_repeat('a', 180) . ' http://collector.te'];
    }

    #[Test]
    #[DataProvider('longClientMessages')]
    public function theClientsMessageIsRedactedThenCutAt200Bytes(string $cause, string $quoted): void
    {
        $this->client->addException(new TransferException($cause));

        $message = (string) $this->sendCatching($this->transport(maxRetries: 0))?->getMessage();

        $this->assertSame(\sprintf('OTLP export to https://collector.test/v1/traces failed: Http\\Client\\Exception\\TransferException: %s. 1 attempt in 0 ms, no retry left.', \json_encode($quoted, \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR)), $message);
    }

    #[Test]
    public function aBadByteInTheClientsMessageIsReplaced(): void
    {
        $this->client->addException(new TransferException("bad \xFF byte"));

        $message = (string) $this->sendCatching($this->transport(maxRetries: 0))?->getMessage();

        $this->assertSame('OTLP export to https://collector.test/v1/traces failed: Http\\Client\\Exception\\TransferException: "bad \\ufffd byte". 1 attempt in 0 ms, no retry left.', $message);
    }

    /** @return iterable<string, array{\Closure(self): ClientInterface}> a client per reason a send fails */
    public static function failingClients(): iterable
    {
        $message = 'could not post to https://user:secret@collector.test/v1/traces?key=secret';
        yield 'a status' => [static fn (self $test): ClientInterface => $test->answering(new Response(400, body: \sprintf('{"message":"%s"}', $message)))];
        yield 'retries spent' => [static fn (self $test): ClientInterface => $test->answering(...\array_fill(0, 4, new TransferException($message)))];
        yield 'a wait that does not fit' => [static fn (self $test): ClientInterface => $test->answering(new Response(429, ['Retry-After' => '3600'], \sprintf('{"message":"%s"}', $message)))];
        yield 'another throwable' => [static fn (self $test): ClientInterface => $test->answering(new \RuntimeException($message))];
        yield 'a body past the limit' => [static fn (self $test): ClientInterface => $test->answering(new Response(200, body: \str_repeat('a', PsrTransport::MAX_RESPONSE_BODY_SIZE + 1)))];
    }

    /** @param \Closure(self): ClientInterface $client */
    #[Test]
    #[DataProvider('failingClients')]
    public function aKeyInTheEndpointOrTheCauseReachesNoMessage(\Closure $client): void
    {
        $thrown = $this->sendCatching($this->transport('https://user:secret@collector.test/v1/traces?key=secret', client: $client($this)));

        $this->assertInstanceOf(TransportException::class, $thrown);
        $this->assertStringNotContainsString('secret', $thrown->getMessage());
        $this->assertStringNotContainsString('secret', (string) $thrown, 'the string form of a throwable prints its whole chain');
        $this->assertNull($thrown->getPrevious());
    }

    #[Test]
    public function aKeyInTheQueryOfASignalEndpointReachesNeitherTheExceptionNorTheLog(): void
    {
        // A signal-specific endpoint may carry a query (OTEL_EXPORTER_OTLP_TRACES_ENDPOINT=…?key=…), and a client may
        // quote the whole URL in its message.
        $endpoint = 'https://collector.test/v1/traces?key=secret';
        $this->client->addException(new TransferException(\sprintf('cURL error 28: Operation timed out for %s', $endpoint)));
        $logger = new TestLogger();
        $transport = $this->transport($endpoint, maxRetries: 0);

        (new Rescue($logger))->run(static fn (): ?string => $transport->send('{}', 'application/json'));

        $this->assertCount(1, $logger->records);
        $record = $logger->records[0];
        $exception = $record['context']['exception'] ?? null;
        $this->assertInstanceOf(TransportException::class, $exception);
        $this->assertSame('OTLP export to https://collector.test/v1/traces failed: Http\\Client\\Exception\\TransferException: "cURL error 28: Operation timed out for https://collector.test/v1/traces". 1 attempt in 0 ms, no retry left.', $exception->getMessage());
        $this->assertNull($exception->getPrevious());
        $this->assertIsString($record['message']);
        $this->assertStringNotContainsString('secret', $record['message']);
        // The string form of a throwable prints its whole chain.
        $this->assertStringNotContainsString('secret', (string) $exception);
    }

    #[Test]
    #[DataProvider('otherFailures')]
    public function anyFailureOfTheClientIsWrappedWithoutItsKey(\Throwable $failure, string $cause): void
    {
        $failure = new ($failure::class)('could not post to https://collector.test/v1/traces?key=secret');
        $transport = $this->transport('https://collector.test/v1/traces?key=secret', client: $this->answering($failure));
        $logger = new TestLogger();

        (new Rescue($logger))->run(static fn (): ?string => $transport->send('{}', 'application/json'));

        $this->assertCount(1, $logger->records);
        $record = $logger->records[0];
        $exception = $record['context']['exception'] ?? null;
        $this->assertInstanceOf(TransportException::class, $exception);
        $this->assertSame(\sprintf('OTLP export to https://collector.test/v1/traces failed: %s: "could not post to https://collector.test/v1/traces". 1 attempt in 0 ms.', \strstr($cause, ':', true)), $exception->getMessage());
        $this->assertNull($exception->getPrevious());
        $this->assertIsString($record['message']);
        $this->assertStringNotContainsString('secret', $record['message']);
        $this->assertStringNotContainsString('secret', (string) $exception);
    }

    #[Test]
    public function aKeyInTheQueryIsKeptOutOfAnInvalidArgumentCause(): void
    {
        $factory = new Psr17Factory();
        $requestFactory = new readonly class ($factory) implements RequestFactoryInterface {
            public function __construct(private Psr17Factory $factory)
            {
            }

            public function createRequest(string $method, $uri): RequestInterface
            {
                \assert(\is_string($uri));
                if (str_contains($uri, 'secret')) {
                    throw new \InvalidArgumentException(\sprintf('Unable to parse URI: %s', $uri));
                }

                return $this->factory->createRequest($method, $uri);
            }
        };
        $transport = $this->transport('https://collector.test/v1/traces?key=secret', requestFactory: $requestFactory);

        $thrown = $this->sendCatching($transport);

        $this->assertFailure('OTLP export to https://collector.test/v1/traces failed: InvalidArgumentException: "Unable to parse URI: https://collector.test/v1/traces"', false, $thrown);
        $this->assertStringNotContainsString('secret', (string) $thrown);
    }

    // The constructor's checks.

    /** @return iterable<string, array{array<string, int>, string}> */
    public static function invalidArguments(): iterable
    {
        yield 'a timeout of zero' => [['timeout' => 0], 'The export timeout is 1 to 2147483647 milliseconds, 0 given.'];
        yield 'a negative timeout' => [['timeout' => -1], 'The export timeout is 1 to 2147483647 milliseconds, -1 given.'];
        yield 'a timeout past the 32-bit range' => [['timeout' => 2_147_483_648], 'The export timeout is 1 to 2147483647 milliseconds, 2147483648 given.'];
        yield 'a negative retry delay' => [['retryDelay' => -1], 'The retry delay is 0 to 2147483647 milliseconds, -1 given.'];
        yield 'a retry delay past the 32-bit range' => [['retryDelay' => 2_147_483_648], 'The retry delay is 0 to 2147483647 milliseconds, 2147483648 given.'];
        yield 'a negative retry count' => [['maxRetries' => -1], 'The retry count cannot be negative, -1 given.'];
    }

    /** @param array<string, int> $arguments */
    #[Test]
    #[DataProvider('invalidArguments')]
    public function anArgumentThatCannotBeIsAProgrammerError(array $arguments, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $this->transport(...$arguments);
    }

    /** @return iterable<string, array{array<string, int>}> */
    public static function boundaryArguments(): iterable
    {
        yield 'a timeout of 1 ms' => [['timeout' => 1]];
        yield 'the longest timeout' => [['timeout' => 2_147_483_647]];
        yield 'a retry delay of zero' => [['retryDelay' => 0]];
        yield 'the longest retry delay' => [['retryDelay' => 2_147_483_647]];
        yield 'a retry count of zero' => [['maxRetries' => 0]];
    }

    /** @param array<string, int> $arguments */
    #[Test]
    #[DataProvider('boundaryArguments')]
    public function theBoundsOfEachArgumentAreAccepted(array $arguments): void
    {
        $this->assertNull($this->transport(...$arguments)->send('{}', 'application/json'));
    }

    #[Test]
    public function aTimeoutOfOneMillisecondStillMakesTheFirstAttempt(): void
    {
        $this->client->addResponse(new Response(503));

        $thrown = $this->sendCatching($this->transport(timeout: 1));

        $this->assertCount(1, $this->client->getRequests());
        $this->assertSame([], $this->waits);
        $this->assertSame('OTLP export to https://collector.test/v1/traces returned HTTP 503. 1 attempt in 0 ms, the next wait would pass the export timeout.', $thrown?->getMessage());
    }
}
