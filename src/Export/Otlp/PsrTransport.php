<?php

declare(strict_types=1);

namespace n5s\WpObservability\Export\Otlp;

use n5s\WpObservability\Clock\ClockInterface;
use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Exception\TransportException;
use n5s\WpObservability\Http\UrlRedactor;
use n5s\WpObservability\Trace\ExceptionMessageSanitizer;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * Blocking POST through any PSR-18 client, with the OTLP retry rule: a 2xx is a success whose body is returned; 429,
 * 502, 503, 504 and a ClientExceptionInterface are retried after a backoff with jitter, at least the Retry-After of
 * the response, up to $maxRetries times; anything else fails at once, a redirect included, never followed. An attempt
 * starts and a wait is slept only while the timeout, counted from the shared Deadline once it has started, else from
 * the start of send(), has time left for it. An attempt in flight is the client's: its own timeout bounds it.
 */
final readonly class PsrTransport implements TransportInterface
{
    /** The bytes of a response body read: a partial success or a Status is a few hundred bytes. */
    public const int MAX_RESPONSE_BODY_SIZE = 65_536;

    /** Milliseconds before the first retry, doubled before each next one: the OpenTelemetry PHP SDK's. */
    public const int DEFAULT_RETRY_DELAY = 100;

    /** Retries after the first attempt: the OpenTelemetry PHP SDK's. */
    public const int DEFAULT_MAX_RETRIES = 3;

    /** The statuses OTLP retries; any other status that is not a 2xx fails at once. */
    private const array RETRYABLE_STATUSES = [429, 502, 503, 504];

    /** The longest timeout and retry delay, in milliseconds: the 32-bit range the specification's Timeout has. */
    private const int MAX_TIMEOUT = 2_147_483_647;

    /** A Retry-After of more digits is longer than the longest timeout: it is never multiplied. */
    private const int MAX_DELAY_SECONDS_DIGITS = 9;

    /** The bytes of a receiver's message kept in a failure's report. */
    private const int MAX_MESSAGE_LENGTH = 200;

    /** A Status body: the object, its details list, an Any, a map inside it, and one level more. */
    private const int MAX_DEPTH = 6;

    private const int NANOSECONDS_PER_MILLISECOND = 1_000_000;

    private const int NANOSECONDS_PER_SECOND = 1_000_000_000;

    /** The timeout, in nanoseconds. */
    private int $timeout;

    /** @var \Closure(int): mixed */
    private \Closure $sleep;

    /** @var \Closure(int, int): int */
    private \Closure $random;

    /** @var \Closure(string): (string|false) */
    private \Closure $gzencode;

    /**
     * @param int                     $timeout    milliseconds every attempt and wait of one send() share, 1 to 2^31 - 1
     * @param array<string, string>   $headers
     * @param bool                    $compression whether the body leaves gzipped, with Content-Encoding: gzip
     * @param int                     $retryDelay milliseconds before the first retry, 0 to 2^31 - 1
     * @param ?\Closure(int): mixed   $sleep      waits the nanoseconds given; time_nanosleep() by default
     * @param ?\Closure(int, int): int $random    a whole number between its two arguments; random_int() by default
     * @param ?\Closure(string): (string|false) $gzencode the body compressed, false on failure; gzencode() by default
     */
    public function __construct(
        private ClientInterface $client,
        private RequestFactoryInterface $requestFactory,
        private StreamFactoryInterface $streamFactory,
        private string $endpoint,
        private ClockInterface $clock,
        private Deadline $deadline,
        int $timeout,
        private array $headers = [],
        private bool $compression = false,
        private int $retryDelay = self::DEFAULT_RETRY_DELAY,
        private int $maxRetries = self::DEFAULT_MAX_RETRIES,
        ?\Closure $sleep = null,
        ?\Closure $random = null,
        ?\Closure $gzencode = null,
        private UrlRedactor $redactor = new UrlRedactor(),
    ) {

        if ($timeout < 1 || $timeout > self::MAX_TIMEOUT) {
            throw new InvalidArgumentException(\sprintf('The export timeout is 1 to %d milliseconds, %d given.', self::MAX_TIMEOUT, $timeout));
        }
        if ($retryDelay < 0 || $retryDelay > self::MAX_TIMEOUT) {
            throw new InvalidArgumentException(\sprintf('The retry delay is 0 to %d milliseconds, %d given.', self::MAX_TIMEOUT, $retryDelay));
        }
        if ($maxRetries < 0) {
            throw new InvalidArgumentException(\sprintf('The retry count cannot be negative, %d given.', $maxRetries));
        }
        $this->timeout = $timeout * self::NANOSECONDS_PER_MILLISECOND;
        // time_nanosleep(), the OpenTelemetry PHP SDK's call: a Retry-After can make a wait of several seconds, which
        // usleep() is not guaranteed to take past one.
        $this->sleep = $sleep ?? static function (int $nanoseconds): void {
            \time_nanosleep(\intdiv($nanoseconds, self::NANOSECONDS_PER_SECOND), $nanoseconds % self::NANOSECONDS_PER_SECOND);
        };
        $this->random = $random ?? \random_int(...);
        // Looked up when a body is compressed, not here: without zlib, gzencode(...) would throw on every boot.
        $this->gzencode = $gzencode ?? static fn (string $data): string|false => \gzencode($data);
    }

    /**
     * @return ?string the body of a 2xx, null when it is empty or cannot be read
     *
     * @throws TransportException once the export is given up; isRetryable() says whether for a reason that may pass
     */
    public function send(string $payload, string $contentType): ?string
    {
        // First, before anything else runs: the budget is the final step's, and the first send of a deadline of
        // its own starts it.
        $deadline = $this->deadline;
        if (!$deadline->hasStarted()) {
            $deadline = new Deadline($this->clock);
            $deadline->start();
        }
        $began = $this->clock->now();
        if ($deadline->getRemaining($this->timeout) === 0) {
            throw $this->exception('failed: the export timeout was spent', 0, $began, '', true);
        }
        // Once for every attempt: each gets a stream of its own over the same bytes, since a client reads it to its end.
        $body = $this->compression ? ($this->gzencode)($payload) : null;
        $request = $this->createRequest($contentType, \is_string($body));
        $body = \is_string($body) ? $body : $payload;
        for ($attempts = 1;; ++$attempts) {
            $outcome = $this->attempt($request, $body, $attempts, $began);
            // attempt() hands back a 2xx or what may pass by itself, nothing else.
            if ($outcome instanceof ResponseInterface && !\in_array($outcome->getStatusCode(), self::RETRYABLE_STATUSES, true)) {
                return $this->read($outcome, $attempts, $began);
            }
            $why = $this->wait($attempts, $outcome, $deadline);
            if ($why !== null) {
                throw $this->exception($outcome instanceof ResponseInterface ? $this->describeStatus($outcome) : $this->describe($outcome), $attempts, $began, $why, true);
            }
        }
    }

    /**
     * One request: a 2xx, a retryable status or a client failure is handed back; any other status or throwable fails
     * the export at once.
     */
    private function attempt(RequestInterface $request, string $body, int $attempts, int $began): ResponseInterface|ClientExceptionInterface
    {
        try {
            $response = $this->client->sendRequest($request->withBody($this->streamFactory->createStream($body)));
        } catch (ClientExceptionInterface $exception) {
            // Every PSR-18 client failure, not only NetworkExceptionInterface: the client the documentation recommends
            // reports a refused connection as a RequestExceptionInterface.
            return $exception;
        } catch (\Throwable $exception) {
            throw $this->exception($this->describe($exception), $attempts, $began, '', false);
        }
        $status = $response->getStatusCode();
        if (($status < 200 || $status >= 300) && !\in_array($status, self::RETRYABLE_STATUSES, true)) {
            throw $this->exception($this->describeStatus($response), $attempts, $began, '', false);
        }

        return $response;
    }

    /**
     * The request without its body. A factory failure (PSR-17's \InvalidArgumentException for an unparsable endpoint or
     * an invalid header) fails at once: the client was never called, and the same values would fail again.
     */
    private function createRequest(string $contentType, bool $isCompressed): RequestInterface
    {
        try {
            $request = $this->requestFactory->createRequest('POST', $this->endpoint);
            foreach ($this->headers as $name => $value) {
                $request = $request->withHeader($name, $value);
            }
            // The client must hand back a body the package can read without decoding it, unless the site asks otherwise.
            if (!$request->hasHeader('Accept-Encoding')) {
                $request = $request->withHeader('Accept-Encoding', 'identity');
            }
            // Set after the configured headers, so the body's own type and encoding always win.
            $request = $request->withHeader('Content-Type', $contentType);

            return $isCompressed ? $request->withHeader('Content-Encoding', 'gzip') : $request->withoutHeader('Content-Encoding');
        } catch (\Throwable $exception) {
            // Whatever a factory throws: PSR-7 and PSR-17 throw \InvalidArgumentException for an unparsable endpoint or
            // an invalid header, and an \Error may quote the endpoint as well.
            throw new TransportException(\sprintf('OTLP export to %s %s', $this->redactor->redactMessage($this->endpoint), $this->describe($exception)));
        }
    }

    /**
     * Sleeps before the next attempt, or says why there is none: the retries are spent, the timeout is, or the wait
     * would end on or past it. The clock is read again after the sleep, which a signal may cut short or a host stretch.
     */
    private function wait(int $attempts, ResponseInterface|ClientExceptionInterface $outcome, Deadline $deadline): ?string
    {
        if ($attempts > $this->maxRetries) {
            return ', no retry left';
        }
        $remaining = $deadline->getRemaining($this->timeout);
        if ($remaining === 0) {
            return ', the export timeout was spent';
        }
        $delay = $this->delay($attempts - 1, $outcome);
        if ($delay === null || $delay >= $remaining) {
            return ', the next wait would pass the export timeout';
        }
        ($this->sleep)($delay);

        return $deadline->getRemaining($this->timeout) === 0 ? ', the export timeout was spent' : null;
    }

    /**
     * The wait before retry $retry (from 0), in nanoseconds, as the OpenTelemetry PHP SDK's PsrUtils::retryDelay(): the
     * retry delay doubled $retry times, a random whole number of milliseconds between half of it and all of it, and at
     * least the response's Retry-After. Null when it is longer than the timeout. No overflow: a backoff whose half
     * passes the timeout ends the export, so the next one, at most four times the timeout, is never reached.
     */
    private function delay(int $retry, ResponseInterface|ClientExceptionInterface $outcome): ?int
    {
        $backoff = $this->retryDelay << $retry;
        $retryAfter = $outcome instanceof ResponseInterface ? $this->retryAfter($outcome) : 0;
        if ($retryAfter === null) {
            return null;
        }

        return \max(($this->random)($backoff >> 1, $backoff) * self::NANOSECONDS_PER_MILLISECOND, $retryAfter);
    }

    /**
     * The first Retry-After line, in nanoseconds: whole seconds when it is digits only (RFC 9110's delay-seconds), else
     * a date through strtotime() (the three HTTP-date forms) against the clock's own now, 0 for a date in the past or
     * a text that is neither, none at all or an empty one. Null when it passes the timeout, checked before it is
     * multiplied.
     */
    private function retryAfter(ResponseInterface $response): ?int
    {
        $value = \trim($response->getHeader('Retry-After')[0] ?? '', " \t");
        $seconds = \strspn($value, '0123456789') === \strlen($value) ? $this->delaySeconds($value) : $this->dateSeconds($value);

        return $seconds === null || $seconds > \intdiv($this->timeout, self::NANOSECONDS_PER_SECOND) ? null : $seconds * self::NANOSECONDS_PER_SECOND;
    }

    /** Digits only, '' included: null past nine digits once the leading zeros are gone, longer than any timeout. */
    private function delaySeconds(string $digits): ?int
    {
        $digits = \ltrim($digits, '0');

        return \strlen($digits) > self::MAX_DELAY_SECONDS_DIGITS ? null : (int) $digits;
    }

    /** The seconds from the clock's now to a date, 0 for a date in the past or a text strtotime() cannot read. */
    private function dateSeconds(string $date): int
    {
        $now = \intdiv($this->clock->now(), self::NANOSECONDS_PER_SECOND);
        $time = \strtotime($date, $now);

        // Compared before the subtraction, which cannot overflow then.
        return $time === false || $time <= $now ? 0 : $time - $now;
    }

    /**
     * The body of a 2xx, or null for an empty one or one that cannot be read: the receiver accepted the export, and the
     * body only tells a partial success. A body past the limit is a failure that is not retried: what the receiver kept
     * is then unknown.
     */
    private function read(ResponseInterface $response, int $attempts, int $began): ?string
    {
        $body = $this->readBody($response);
        if ($body === null) {
            throw $this->exception(\sprintf('returned HTTP %d, but the response was discarded: its body passes %d bytes', $response->getStatusCode(), self::MAX_RESPONSE_BODY_SIZE), $attempts, $began, '', false);
        }

        return $body === '' ? null : $body;
    }

    /**
     * At most MAX_RESPONSE_BODY_SIZE bytes: the declared size first, then in chunks, as the OpenTelemetry PHP SDK's
     * PsrUtils::readBody(). Rewound first when it can be: a client may hand the stream back at its end. '' for a body
     * that cannot be read, null for one past the limit.
     */
    private function readBody(ResponseInterface $response): ?string
    {
        try {
            $stream = $response->getBody();
            $size = $stream->getSize();
            if ($size !== null && $size > self::MAX_RESPONSE_BODY_SIZE) {
                return null;
            }
            if ($stream->isSeekable()) {
                $stream->rewind();
            }
            $body = '';
            while (\strlen($body) <= self::MAX_RESPONSE_BODY_SIZE && !$stream->eof()) {
                $chunk = $stream->read(self::MAX_RESPONSE_BODY_SIZE + 1 - \strlen($body));
                // A stream that gives nothing without being at its end would loop for ever.
                if ($chunk === '') {
                    break;
                }
                $body .= $chunk;
            }
        } catch (\Throwable) {
            return '';
        }

        return \strlen($body) > self::MAX_RESPONSE_BODY_SIZE ? null : $body;
    }

    /** The status, and the message of the receiver's Status when the body is one, quoted. */
    private function describeStatus(ResponseInterface $response): string
    {
        $status = \sprintf('returned HTTP %d', $response->getStatusCode());
        $body = $this->readBody($response);
        $decoded = $body === null ? null : \json_decode($body, true, self::MAX_DEPTH);
        $message = \is_array($decoded) ? $decoded['message'] ?? null : null;
        if (!\is_string($message) || $message === '') {
            return $status;
        }

        return $status . ': ' . $this->quote($message);
    }

    /**
     * The cause's type and its message, quoted. The cause is never attached as previous: its raw message may quote the
     * endpoint with its userinfo or a key in the query of a signal endpoint, and loggers serialise the whole chain
     * (get_debug_type(): no NUL byte and path for an anonymous class). Its code is not copied either: it may be a
     * string (PDOException style).
     */
    private function describe(\Throwable $exception): string
    {
        return \sprintf('failed: %s: %s', \get_debug_type($exception), $this->quote($exception->getMessage()));
    }

    /**
     * A text that is not the package's, the receiver's message or the client's, as a log line may carry it: redacted,
     * then cut at MAX_MESSAGE_LENGTH bytes on a character boundary, then JSON-quoted so that a line break cannot forge a
     * log line. Redacted before the cut, which could leave a URL's userinfo without the "@" the redactor finds it by. A
     * client's message may hold any bytes: one that is not UTF-8 is replaced.
     */
    private function quote(string $message): string
    {
        $message = ExceptionMessageSanitizer::truncate($this->redactor->redactMessage($message), self::MAX_MESSAGE_LENGTH);

        return \json_encode($message, \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR);
    }

    /** The endpoint and the cause each redacted on their own: the text after a query string is removed with it. */
    private function exception(string $what, int $attempts, int $began, string $why, bool $retryable): TransportException
    {
        return new TransportException(
            \sprintf(
                'OTLP export to %s %s. %d %s in %d ms%s.',
                $this->redactor->redactMessage($this->endpoint),
                $what,
                $attempts,
                $attempts === 1 ? 'attempt' : 'attempts',
                \intdiv($this->clock->now() - $began, self::NANOSECONDS_PER_MILLISECOND),
                $why,
            ),
            $retryable,
        );
    }
}
