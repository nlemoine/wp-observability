<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Export\Otlp;

use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Exception\TransportException;
use n5s\WpObservability\Export\Otlp\Deadline;
use n5s\WpObservability\Export\Otlp\PsrTransport;
use n5s\WpObservability\Export\Otlp\PsrTransportFactory;
use n5s\WpObservability\Export\Otlp\Signal;
use n5s\WpObservability\Export\Otlp\TransportInterface;
use n5s\WpObservability\Export\Otlp\TransportParams;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Each argument of create() reaches the transport it builds, read through what the transport does: the request it
 * sends, and, on a test clock that each request moves by one millisecond, the reason a 503 is given up for, which
 * the timeout and the retries decide without a wait.
 */
final class PsrTransportFactoryTest extends TestCase
{
    private const string ENDPOINT = 'http://collector.test:4318/v1/logs';

    private TestClock $clock;

    protected function setUp(): void
    {
        $this->clock = new TestClock(1_800_000_000_000_000_000);
    }

    /**
     * A client keeping every request, each moving the clock by one millisecond and answered with the statuses given, in
     * order, the last one repeated.
     *
     * @return ClientInterface&object{requests: list<RequestInterface>}
     */
    private function client(int ...$statuses): ClientInterface
    {
        return new class ($this->clock, $statuses === [] ? [200] : \array_values($statuses)) implements ClientInterface {
            /** @var list<RequestInterface> */
            public array $requests = [];

            /** @param non-empty-list<int> $statuses */
            public function __construct(
                private readonly TestClock $clock,
                private readonly array $statuses,
            ) {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->requests[] = $request;
                $this->clock->advance(1_000_000);

                return new Response($this->statuses[\count($this->requests) - 1] ?? $this->statuses[\count($this->statuses) - 1]);
            }
        };
    }

    private function factory(ClientInterface $client, ?Deadline $deadline = null, int $maxRetries = 3): PsrTransportFactory
    {
        $factory = new Psr17Factory();

        return new PsrTransportFactory($client, $factory, $factory, $this->clock, $deadline ?? new Deadline($this->clock), $maxRetries);
    }

    /** The message of the exception the transport gives up with. */
    private function failure(TransportInterface $transport): string
    {
        try {
            $transport->send('{}', 'application/json');
        } catch (TransportException $exception) {
            return $exception->getMessage();
        }
        $this->fail('The 503 was taken for a success.');
    }

    #[Test]
    public function theEndpointTheHeadersAndTheCompressionReachTheRequest(): void
    {
        $client = $this->client();

        $transport = $this->factory($client)->create(Signal::Logs, new TransportParams(self::ENDPOINT, ['X-Key' => 'k'], true, 10_000));
        $transport->send('{"resourceLogs":[]}', 'application/json');

        $this->assertInstanceOf(PsrTransport::class, $transport);
        $this->assertCount(1, $client->requests);
        $request = $client->requests[0];
        $this->assertSame(self::ENDPOINT, (string) $request->getUri());
        $this->assertSame('k', $request->getHeaderLine('X-Key'));
        $this->assertSame('gzip', $request->getHeaderLine('Content-Encoding'));
        $this->assertSame('{"resourceLogs":[]}', \gzdecode((string) $request->getBody()));
    }

    #[Test]
    public function withoutCompressionTheBodyLeavesPlain(): void
    {
        $client = $this->client();

        $this->factory($client)->create(Signal::Traces, new TransportParams(self::ENDPOINT, [], false, 10_000))->send('{}', 'application/json');

        $this->assertSame('', $client->requests[0]->getHeaderLine('Content-Encoding'));
        $this->assertSame('{}', (string) $client->requests[0]->getBody());
    }

    /** @return iterable<string, array{int, int, string}> the timeout, the retries, how the line ends */
    public static function giveUps(): iterable
    {
        yield 'no retry' => [10_000, 0, 'no retry left'];
        yield 'no retry, the shortest timeout' => [1, 0, 'no retry left'];
        yield 'retries, a timeout the first attempt spends' => [1, 3, 'the export timeout was spent'];
        yield 'retries, a timeout no wait fits in' => [40, 3, 'the next wait would pass the export timeout'];
        yield 'one retry, a timeout no wait fits in' => [40, 1, 'the next wait would pass the export timeout'];
    }

    /**
     * The timeout and the retries given decide why a 503 is given up after its one attempt: no retry left, the budget
     * spent by the attempt, or a first wait (50 ms at least) that does not fit in what is left.
     */
    #[Test]
    #[DataProvider('giveUps')]
    public function theTimeoutAndTheRetriesReachTheTransport(int $timeout, int $maxRetries, string $reason): void
    {
        $client = $this->client(503);

        $message = $this->failure($this->factory($client, maxRetries: $maxRetries)->create(Signal::Logs, new TransportParams(self::ENDPOINT, [], false, $timeout)));

        $this->assertSame('OTLP export to ' . self::ENDPOINT . ' returned HTTP 503. 1 attempt in 1 ms, ' . $reason . '.', $message);
        $this->assertCount(1, $client->requests);
    }

    /** @return iterable<string, array{int, int}> the retries given, the attempts */
    public static function retryCounts(): iterable
    {
        yield 'one retry' => [1, 2];
        yield 'three retries' => [3, 4];
    }

    /**
     * The retries given are the transport's exactly: a 503 every time under the default timeout, retried after real
     * waits of 50 to 100 ms, then 100 to 200 ms and 200 to 400 ms (the clock the budget reads moves 1 ms per request).
     */
    #[Test]
    #[DataProvider('retryCounts')]
    public function theRetriesGivenAreTheTransportsExactly(int $maxRetries, int $attempts): void
    {
        $client = $this->client(503);

        $message = $this->failure($this->factory($client, maxRetries: $maxRetries)->create(Signal::Logs, new TransportParams(self::ENDPOINT, [], false, 10_000)));

        $this->assertStringEndsWith(\sprintf('. %d attempts in %d ms, no retry left.', $attempts, $attempts), $message);
        $this->assertCount($attempts, $client->requests);
    }

    /**
     * Every transport of one factory shares its budget: once the deadline the factory holds has started and passed the
     * timeout, every transport gives up before any attempt.
     */
    #[Test]
    public function twoTransportsOfOneFactoryShareItsDeadline(): void
    {
        $client = $this->client();
        $deadline = new Deadline($this->clock);
        $factory = $this->factory($client, $deadline);
        $traces = $factory->create(Signal::Traces, new TransportParams(self::ENDPOINT, [], false, 5));
        $logs = $factory->create(Signal::Logs, new TransportParams(self::ENDPOINT, [], false, 5));
        $deadline->start();
        $this->clock->advance(5_000_000);

        foreach ([$traces, $logs] as $transport) {
            $this->assertSame('OTLP export to ' . self::ENDPOINT . ' failed: the export timeout was spent. 0 attempts in 0 ms.', $this->failure($transport));
        }
        $this->assertSame([], $client->requests);
    }

    #[Test]
    public function aDeadlineThatNeverStartsLetsEachSendCountFromItsOwnStart(): void
    {
        $client = $this->client();
        $factory = $this->factory($client);
        $transport = $factory->create(Signal::Traces, new TransportParams(self::ENDPOINT, [], false, 5));
        $this->clock->advance(5_000_000);

        $this->assertNull($transport->send('{}', 'application/json'));
        $this->assertNull($factory->create(Signal::Logs, new TransportParams(self::ENDPOINT, [], false, 5))->send('{}', 'application/json'));
        $this->assertCount(2, $client->requests);
    }
}
