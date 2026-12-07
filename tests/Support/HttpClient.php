<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Support;

use Psr\Http\Message\ResponseInterface;

// phpcs:disable WordPress.WP.AlternativeFunctions -- the suite's client is ext-curl, on the host: no WordPress there.

/**
 * The HTTP suite's client, over ext-curl as dd-trace-php drives its servers from PHPUnit: header lines as sent (a
 * repeated header stays several values), no redirect followed, no cookie kept, and a request the test can leave
 * pending. Named after Symfony's component, its two methods after Guzzle's. Every transfer runs on one curl multi
 * handle, as Guzzle's CurlMultiHandler runs them: any call of the client, a poll of the receiver for one, moves every
 * pending request.
 */
final class HttpClient
{
    /** Above a hold's own 15 s end, so a held response always completes before the client gives up. */
    private const int TIMEOUT_SECONDS = 30;

    private readonly \CurlMultiHandle $multiHandle;

    /** @var array<int, Promise> the pending requests, by curl handle */
    private array $promises = [];

    public function __construct()
    {
        $this->multiHandle = \curl_multi_init();
    }

    /**
     * Sends the request and waits for the whole response.
     *
     * @param array<string, string> $headers
     */
    public function request(string $method, string $url, array $headers = [], ?string $body = null): ResponseInterface
    {
        return $this->requestAsync($method, $url, $headers, $body)->wait();
    }

    /**
     * Sends the request and returns at once.
     *
     * @param array<string, string> $headers
     */
    public function requestAsync(string $method, string $url, array $headers = [], ?string $body = null): Promise
    {
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $handle = \curl_init($url);
        \curl_setopt_array($handle, [
            \CURLOPT_CUSTOMREQUEST => $method,
            \CURLOPT_HTTPHEADER => $lines,
            \CURLOPT_FOLLOWLOCATION => false,
            \CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
        ]);
        if ($body !== null) {
            \curl_setopt($handle, \CURLOPT_POSTFIELDS, $body);
        }
        $promise = new Promise($this, $handle);
        \curl_multi_add_handle($this->multiHandle, $handle);
        $this->promises[\spl_object_id($handle)] = $promise;
        $this->tick();

        return $promise;
    }

    /**
     * Moves every pending transfer as far as it can go, after waiting up to $timeout seconds for one to have
     * something, and settles the ones that ended. Guzzle's CurlMultiHandler::tick().
     */
    public function tick(float $timeout = 0.0): void
    {
        if ($timeout > 0.0 && $this->promises !== []) {
            \curl_multi_select($this->multiHandle, $timeout);
        }
        do {
            $status = \curl_multi_exec($this->multiHandle, $running);
        } while ($status === \CURLM_CALL_MULTI_PERFORM);
        $message = \curl_multi_info_read($this->multiHandle);
        while ($message !== false) {
            $handle = $message['handle'];
            \curl_multi_remove_handle($this->multiHandle, $handle);
            $promise = $this->promises[\spl_object_id($handle)] ?? null;
            unset($this->promises[\spl_object_id($handle)]);
            $promise?->settle($message['result']);
            $message = \curl_multi_info_read($this->multiHandle);
        }
    }
}

// phpcs:enable
