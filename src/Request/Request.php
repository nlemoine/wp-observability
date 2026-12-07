<?php

declare(strict_types=1);

namespace n5s\WpObservability\Request;

/**
 * What the bootstrap knows about the request before WordPress loads, read the way WordPress and
 * Symfony read it. Tolerates the CLI, where REQUEST_METHOD, REQUEST_URI, HTTPS and HTTP_HOST are
 * absent (WP-CLI, Mantle's bootstrap). $host never carries the port and is lowercased (Symfony's
 * getHost(), semconv's server.address); $port is null when neither HTTP_HOST nor SERVER_PORT gives
 * one in 1-65535. $method is REQUEST_METHOD uppercased (Symfony's getMethod()); $methodOriginal is
 * REQUEST_METHOD as the client sent it (semconv's http.request.method_original). $traceparent and
 * $tracestate are the W3C headers as received, unparsed. $clientAddress is REMOTE_ADDR when it is an IP
 * address, the one address a caller cannot choose: no forwarded header is read for it. $userAgent is
 * HTTP_USER_AGENT as received. $headers holds the headers the caller names, lower-case name to the value
 * PHP received, read by key: $_SERVER is never scanned.
 */
final readonly class Request
{
    /**
     * The HTTP methods semconv knows. REQUEST_METHOD is client-controlled: any other value is reported as
     * http.request.method "_OTHER", the raw value in http.request.method_original.
     */
    public const array KNOWN_METHODS = ['CONNECT', 'DELETE', 'GET', 'HEAD', 'OPTIONS', 'PATCH', 'POST', 'PUT', 'TRACE'];

    /**
     * The headers PHP's CGI rule passes without the HTTP_ prefix; the unprefixed key is read first, as
     * Symfony's ServerBag and core's WP_REST_Server::get_headers() list them.
     */
    private const array UNPREFIXED_HEADERS = ['content-type' => 'CONTENT_TYPE', 'content-length' => 'CONTENT_LENGTH', 'content-md5' => 'CONTENT_MD5'];

    /**
     * @param array<int|string, string> $headers lower-case name => value as received; an all-digit name ("123") is an
     *                                        int key of PHP's array
     */
    public function __construct(
        public ?string $method,
        public ?string $methodOriginal,
        public string $scheme,
        public string $host,
        public ?int $port,
        public string $path,
        public string $query,
        public string $scriptName,
        public ?string $traceparent,
        public ?string $tracestate = null,
        public ?string $clientAddress = null,
        public ?string $userAgent = null,
        public array $headers = [],
    ) {
    }

    /**
     * @param string ...$headerNames the headers to read, any case; a name gives one $_SERVER key (HTTP_ and the name
     *                               in upper case, "-" as "_"), the unprefixed key first for Content-Type,
     *                               Content-Length and Content-MD5. A header absent, empty or not a string is left
     *                               out.
     */
    public static function createFromGlobals(string ...$headerNames): self
    {
        $server = $_SERVER;
        [$path, $query] = self::splitRequestUri(\is_string($server['REQUEST_URI'] ?? null) ? $server['REQUEST_URI'] : '');
        [$host, $port] = \is_string($server['HTTP_HOST'] ?? null)
            ? self::splitHost($server['HTTP_HOST'])
            : [\is_string($server['SERVER_NAME'] ?? null) ? $server['SERVER_NAME'] : '', null];
        $method = \is_string($server['REQUEST_METHOD'] ?? null) ? $server['REQUEST_METHOD'] : null;

        return new self(
            method: $method === null ? null : \strtoupper($method),
            methodOriginal: $method,
            scheme: self::isSecure($server['HTTPS'] ?? null, $server['SERVER_PORT'] ?? null) ? 'https' : 'http',
            host: \strtolower($host),
            port: self::port($port) ?? self::port($server['SERVER_PORT'] ?? null),
            path: $path,
            query: $query,
            scriptName: \is_string($server['SCRIPT_NAME'] ?? null) ? $server['SCRIPT_NAME'] : '',
            traceparent: \is_string($server['HTTP_TRACEPARENT'] ?? null) ? $server['HTTP_TRACEPARENT'] : null,
            tracestate: \is_string($server['HTTP_TRACESTATE'] ?? null) ? $server['HTTP_TRACESTATE'] : null,
            clientAddress: self::clientAddress($server['REMOTE_ADDR'] ?? null),
            userAgent: \is_string($server['HTTP_USER_AGENT'] ?? null) && $server['HTTP_USER_AGENT'] !== '' ? $server['HTTP_USER_AGENT'] : null,
            headers: $headerNames === [] ? [] : self::headers($server, $headerNames),
        );
    }

    /**
     * REMOTE_ADDR when it is an IPv4 or IPv6 address, else null: a UNIX socket path, or a list a wp-config.php copied
     * from a forwarded header, is no address. Symfony's getClientIps() validates each entry the same way.
     */
    private static function clientAddress(mixed $address): ?string
    {
        return \is_string($address) && \filter_var($address, \FILTER_VALIDATE_IP) !== false ? $address : null;
    }

    /**
     * @param array<mixed> $server
     * @param array<string> $names
     * @return array<int|string, string>
     */
    private static function headers(array $server, array $names): array
    {
        $headers = [];
        foreach ($names as $name) {
            $name = \strtolower($name);
            $key = 'HTTP_' . \strtoupper(\str_replace('-', '_', $name));
            $value = $server[self::UNPREFIXED_HEADERS[$name] ?? $key] ?? $server[$key] ?? null;
            if (\is_string($value) && $value !== '') {
                $headers[$name] = $value;
            }
        }

        return $headers;
    }

    public function getQueryParameter(string $name): ?string
    {
        \parse_str($this->query, $parameters);
        $value = $parameters[$name] ?? null;

        return \is_string($value) ? $value : null;
    }

    /**
     * Symfony's Request::prepareRequestUri(): an origin-form URI is split by hand, since parse_url()
     * reads "//wp-json/x" as a host and fails on "/a:80/"; only an absolute-form URI goes through it.
     *
     * @return array{string, string} path, query
     */
    private static function splitRequestUri(string $uri): array
    {
        if (\str_starts_with($uri, '/')) {
            [$path, $query] = \explode('?', \explode('#', $uri, 2)[0], 2) + [1 => ''];

            return [$path, $query];
        }
        $parts = $uri === '' ? false : \parse_url($uri);
        $path = \is_array($parts) && isset($parts['path']) && $parts['path'] !== '' ? $parts['path'] : '/';
        $query = \is_array($parts) && isset($parts['query']) ? $parts['query'] : '';

        return [$path, $query];
    }

    /** @return array{string, ?string} host without the port, the port digits when HTTP_HOST carries some */
    private static function splitHost(string $httpHost): array
    {
        // A bracketed IPv6 literal keeps its colons; otherwise the port follows the only colon, and an
        // empty port ("shop.test:") is dropped with its colon. Anything else is kept whole.
        if (\preg_match('/^(\[[^\]]*\]|[^:]*)(?::(\d*))?\z/', $httpHost, $matches) !== 1) {
            return [$httpHost, null];
        }

        return [$matches[1], ($matches[2] ?? '') === '' ? null : $matches[2]];
    }

    /** A TCP port in 1-65535, else null; a digit string too long for one never reaches the int cast. */
    private static function port(mixed $port): ?int
    {
        if (\is_string($port) && \ctype_digit($port)) {
            $port = \ltrim($port, '0');
            $port = \strlen($port) <= 5 ? (int) $port : null;
        }

        return \is_int($port) && $port >= 1 && $port <= 65535 ? $port : null;
    }

    /**
     * WordPress's is_ssl(), casts included: a scalar HTTPS equal to "on" (any case) or "1" as a string;
     * SERVER_PORT, as a string equal to "443", is only consulted when HTTPS is absent.
     */
    private static function isSecure(mixed $https, mixed $serverPort): bool
    {
        if ($https !== null) {
            return \is_scalar($https) && (\strtolower((string) $https) === 'on' || (string) $https === '1');
        }

        return \is_scalar($serverPort) && (string) $serverPort === '443';
    }
}
