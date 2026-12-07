<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Support;

use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;

// phpcs:disable WordPress.WP.AlternativeFunctions -- the suite's client is ext-curl, on the host: no WordPress there.

/**
 * A request HttpClient::requestAsync() sent and nobody waits for, after Guzzle's promise: its state, what has arrived of
 * it, and wait(). Its transfer moves whenever its client is used, this promise asked something included.
 */
final class Promise
{
    public const string PENDING = 'pending';

    public const string FULFILLED = 'fulfilled';

    public const string REJECTED = 'rejected';

    private string $state = self::PENDING;

    /** @var list<string> the header lines of the last response, the status line first */
    private array $headerLines = [];

    private string $body = '';

    private ?ResponseInterface $response = null;

    private string $error = '';

    public function __construct(
        private readonly HttpClient $client,
        private readonly \CurlHandle $handle,
    ) {

        \curl_setopt_array($this->handle, [
            \CURLOPT_HEADERFUNCTION => function (\CurlHandle $handle, string $line): int {
                // A status line starts a response: an interim 100 Continue leaves none of its headers behind.
                if (\str_starts_with($line, 'HTTP/')) {
                    $this->headerLines = [];
                }
                if (\trim($line) !== '') {
                    $this->headerLines[] = \trim($line);
                }

                return \strlen($line);
            },
            \CURLOPT_WRITEFUNCTION => function (\CurlHandle $handle, string $data): int {
                $this->body .= $data;

                return \strlen($data);
            },
        ]);
    }

    /** @return self::PENDING|self::FULFILLED|self::REJECTED */
    public function getState(): string
    {
        $this->client->tick();

        return $this->state;
    }

    /**
     * What curl knows of the transfer so far, as Symfony's ResponseInterface::getInfo() gives it: `size_download` is the
     * number of body bytes arrived, `http_code` the status once the headers are in.
     *
     * @return ($type is null ? array<string, mixed> : mixed)
     */
    public function getInfo(?string $type = null): mixed
    {
        $this->client->tick();
        $info = \curl_getinfo($this->handle);

        return $type === null ? $info : ($info[$type] ?? null);
    }

    /** @throws \RuntimeException when the transfer failed (curl's own 30 s timeout included) */
    public function wait(): ResponseInterface
    {
        while ($this->state === self::PENDING) {
            $this->client->tick(0.05);
        }
        if (!$this->response instanceof ResponseInterface) {
            throw new \RuntimeException('The request failed: ' . $this->error);
        }

        return $this->response;
    }

    /**
     * Called by the client once the transfer ended, with curl's result code.
     *
     * @internal
     */
    public function settle(int $result): void
    {
        if ($result !== \CURLE_OK) {
            $this->state = self::REJECTED;
            $this->error = \curl_error($this->handle) !== '' ? \curl_error($this->handle) : (string) \curl_strerror($result);

            return;
        }
        $this->state = self::FULFILLED;
        $this->response = $this->createResponse();
    }

    private function createResponse(): ResponseInterface
    {
        $statusLine = \explode(' ', $this->headerLines[0] ?? '', 3);
        $headers = [];
        foreach (\array_slice($this->headerLines, 1) as $line) {
            [$name, $value] = \explode(':', $line, 2) + [1 => ''];
            $headers[\trim($name)][] = \trim($value);
        }

        return new Response(
            \curl_getinfo($this->handle, \CURLINFO_RESPONSE_CODE),
            $headers,
            $this->body,
            \substr($statusLine[0], 5) !== '' ? \substr($statusLine[0], 5) : '1.1',
            $statusLine[2] ?? null,
        );
    }
}

// phpcs:enable
