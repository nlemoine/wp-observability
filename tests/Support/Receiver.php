<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Support;

use Psr\Http\Message\ResponseInterface;

/**
 * The read API of the HTTP suite's fake OTLP receiver (tests/fixtures/http/receiver/index.php), named after the
 * OpenTelemetry word for what accepts OTLP. Everything is keyed by trace id. A hold makes the receiver store the requests
 * of a trace and keep their answer waiting until release(), or for 15 s at most. Once no hold applies, a request is
 * answered with the first answer addResponse() queued for its trace and signal, each given once, then with the one
 * setDefaultResponse() set, then with 200 {}, as php-http's mock client answers. This object remembers the holds and
 * the answers it made, so that release() and reset() without a trace id end them all.
 *
 * A call the site makes to the receiver's /anything route is stored too, with the source `site`, no signal, its method,
 * path and query, filed under the trace id of its traceparent header.
 *
 * @phpstan-type StoredRequest array{source: 'package'|'collector'|'site', signal: 'traces'|'logs'|'metrics'|null, headers: array<string, string>, size: int, trace_ids: list<string>, received_at: int, answered_at: ?int, status: ?int, body: mixed, method?: string, path?: string, query?: array<string, mixed>}
 */
final class Receiver
{
    /** @var array<string, true> the trace ids of the holds this object made and has not released */
    private array $holds = [];

    /** @var array<string, true> the trace ids this object queued or set an answer for and has not reset */
    private array $responses = [];

    /** @param string $baseUri `http://127.0.0.1:{port}` */
    public function __construct(
        private readonly HttpClient $client,
        private readonly string $baseUri,
    ) {
    }

    /**
     * The stored requests carrying $traceId, those carrying no trace id for '', or every stored request for null, in
     * order of arrival. `received_at`
     * and `answered_at` (null while held) are hrtime() nanoseconds of one clock; `status` is the one answered (null
     * while held); `headers` have lowercase names; `body` is the decoded JSON, of the decompressed body when it was
     * sent with `Content-Encoding: gzip`, and `size` the bytes received; `trace_ids` is empty for a request that
     * carries none, an export with nothing in it.
     *
     * @return list<StoredRequest>
     */
    public function getRequests(?string $traceId = null): array
    {
        /** @var list<StoredRequest> */
        return $this->send('GET', '/requests' . ($traceId === null ? '' : '?trace_id=' . $traceId));
    }

    /** Holds the answer to every request of the trace, from now on. */
    public function hold(string $traceId): void
    {
        $this->send('PUT', '/hold?trace_id=' . $traceId);
        $this->holds[$traceId] = true;
    }

    /** Ends the hold of a trace, or, without one, every hold this object made. */
    public function release(?string $traceId = null): void
    {
        foreach ($traceId === null ? \array_keys($this->holds) : [$traceId] as $heldTraceId) {
            $this->send('DELETE', '/hold?trace_id=' . $heldTraceId);
            unset($this->holds[$heldTraceId]);
        }
    }

    /**
     * Queues the answer to the next request of $signal carrying $traceId that has no answer queued before it: its
     * status, headers and body. Each queued answer is given once.
     *
     * @param 'traces'|'logs'|'metrics' $signal
     */
    public function addResponse(string $traceId, string $signal, ResponseInterface $response): void
    {
        $this->send('POST', '/responses?' . \http_build_query(['trace_id' => $traceId, 'signal' => $signal]), $response);
        $this->responses[$traceId] = true;
    }

    /**
     * Sets the answer to every request of $signal carrying $traceId once no queued answer is left, instead of 200 {}.
     *
     * @param 'traces'|'logs'|'metrics' $signal
     */
    public function setDefaultResponse(string $traceId, string $signal, ResponseInterface $response): void
    {
        $this->send('PUT', '/default-response?' . \http_build_query(['trace_id' => $traceId, 'signal' => $signal]), $response);
        $this->responses[$traceId] = true;
    }

    /** Forgets the answers queued or set for a trace, or, without one, for every trace this object gave one. */
    public function reset(?string $traceId = null): void
    {
        foreach ($traceId === null ? \array_keys($this->responses) : [$traceId] as $answeredTraceId) {
            $this->send('DELETE', '/responses?trace_id=' . $answeredTraceId);
            unset($this->responses[$answeredTraceId]);
        }
    }

    /** Forgets every stored request, every hold and every answer queued or set. */
    public function clear(): void
    {
        $this->send('DELETE', '/requests');
        $this->holds = [];
        $this->responses = [];
    }

    private function send(string $method, string $path, ?ResponseInterface $answer = null): mixed
    {
        $payload = $answer instanceof ResponseInterface ? \json_encode([
            'status' => $answer->getStatusCode(),
            'headers' => $answer->getHeaders(),
            'body' => (string) $answer->getBody(),
        ], \JSON_THROW_ON_ERROR) : null;
        $response = $this->client->request($method, $this->baseUri . $path, $payload === null ? [] : ['Content-Type' => 'application/json'], $payload);
        $body = (string) $response->getBody();
        if ($response->getStatusCode() !== 200) {
            throw new \RuntimeException(\sprintf('The receiver answered %s %s with %d: %s', $method, $path, $response->getStatusCode(), $body));
        }

        return \json_decode($body, true, flags: \JSON_THROW_ON_ERROR);
    }
}
