<?php

/**
 * Child process of BufferHandlerShutdownTest: boots the way wp-config.php does, with an HTTP client that prints each
 * request it is sent (its path and its decoded body) instead of sending it, then logs through a Monolog BufferHandler
 * around the package's Monolog handler. BufferHandler registers its close() as a PHP shutdown function at its first
 * record; the package ends the request from a shutdown function it registers when PHP starts running them. Every line is
 * a JSON object on stdout; PHP prints its own errors on stderr.
 *
 * Arguments: the Composer autoloader; the case:
 *
 * - request: two records written during the request, released when PHP runs the shutdown functions;
 * - shutdown: a record of the PSR-3 logger during the request, then two records written from a shutdown function of the
 *   site, the BufferHandler's first record then;
 * - flushed: the request case, the buffer flushed by the site before the end of the request.
 */

declare(strict_types=1);

use Monolog\Handler\BufferHandler;
use Monolog\Logger;
use n5s\WpObservability\Bootstrap;
use n5s\WpObservability\Monolog\Handler;
use n5s\WpObservability\Observability;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\AbstractLogger;

require $argv[1];

$wpobs_case = $argv[2];

function wpobs_buffer_print(array $line): void
{
    echo \json_encode($line, \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE), "\n";
}

$wpobs_client = new class implements ClientInterface {
    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        wpobs_buffer_print(['event' => 'request', 'path' => $request->getUri()->getPath(), 'body' => \json_decode((string) $request->getBody(), true)]);

        return new Response(200);
    }
};

$wpobs_tracer = Bootstrap::fromEnvironment(static fn (string $name): ?string => ['OTEL_EXPORTER_OTLP_LOGS_ENDPOINT' => 'https://collector.example/v1/logs'][$name] ?? null)
    ->withHttpClient($wpobs_client, new Psr17Factory(), new Psr17Factory())
    ->withErrorHandler(false)
    ->withLogger(new class extends AbstractLogger {
        /** @param array<mixed> $context */
        public function log(mixed $level, string|\Stringable $message, array $context = []): void
        {
            wpobs_buffer_print(['event' => 'log', 'level' => $level, 'message' => (string) $message]);
        }
    })
    ->boot();
if ($wpobs_tracer === null) {
    exit(1);
}

$wpobs_handler = new Handler();
// Prints when the BufferHandler releases a record to the package's Monolog handler.
$wpobs_handler->pushProcessor(static function (mixed $record): mixed {
    wpobs_buffer_print(['event' => 'released', 'message' => $record['message']]);

    return $record;
});
$wpobs_logger = new Logger('orders', [new BufferHandler($wpobs_handler)]);

switch ($wpobs_case) {
    case 'request':
    case 'flushed':
        $wpobs_logger->info('Order placed');
        $wpobs_logger->warning('Stock low');
        if ($wpobs_case === 'flushed') {
            $wpobs_logger->close();
        }
        wpobs_buffer_print(['event' => 'end-of-script']);
        break;
    case 'shutdown':
        // A record of the request, through the PSR-3 logger: the logs request that carries it shows the final step ran.
        Observability::get()->getLogger()->info('Request served');
        \register_shutdown_function(static function () use ($wpobs_logger): void {
            wpobs_buffer_print(['event' => 'site-shutdown']);
            $wpobs_logger->info('Order placed');
            $wpobs_logger->warning('Stock low');
        });
        break;
}
