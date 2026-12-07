<?php

/**
 * Child process of the errors slice: boots the way wp-config.php does, adds through Observability a recording log
 * processor (and optionally, before it, one that throws), adds a span processor, then lets PHP shut down. Every step,
 * and every line the bootstrap's logger writes, prints one JSON line on stdout.
 *
 * Arguments: the Composer autoloader; the server the finish-request function stands for, "fpm"
 * (fastcgi_finish_request()) or "none"; optionally "1" to add, before the recording log processor, one that throws from
 * onEmit() and forceFlush().
 */

declare(strict_types=1);

use n5s\WpObservability\Bootstrap;
use n5s\WpObservability\Logs\LogRecord;
use n5s\WpObservability\Logs\LogRecordProcessorInterface;
use n5s\WpObservability\Observability;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanProcessorInterface;
use Psr\Log\AbstractLogger;

require $argv[1];

// The CLI has no finish-request function: declare the one PHP-FPM would provide.
if ($argv[2] === 'fpm') {
    function fastcgi_finish_request(): bool
    {
        echo \json_encode(['event' => 'fastcgi_finish_request']), "\n";

        return true;
    }
}

$tracer = Bootstrap::fromEnvironment(static fn (string $name): ?string => null)
    ->withLogger(new class extends AbstractLogger {
        /** @param array<mixed> $context */
        public function log(mixed $level, string|\Stringable $message, array $context = []): void
        {
            echo \json_encode(['event' => 'log', 'level' => $level, 'message' => (string) $message]), "\n";
        }
    })
    ->boot();
if ($tracer === null) {
    exit(1);
}

if (($argv[3] ?? '0') === '1') {
    Observability::get()->addLogRecordProcessor(new class implements LogRecordProcessorInterface {
        public function onEmit(LogRecord $record): void
        {
            throw new \RuntimeException('onEmit failure');
        }

        public function forceFlush(): void
        {
            throw new \RuntimeException('log forceFlush failure');
        }
    });
}

Observability::get()->addLogRecordProcessor(new class implements LogRecordProcessorInterface {
    public function onEmit(LogRecord $record): void
    {
        echo \json_encode(['event' => 'onEmit', 'body' => $record->body]), "\n";
    }

    public function forceFlush(): void
    {
        echo \json_encode(['event' => 'forceFlush', 'processor' => 'log']), "\n";
    }
});

$tracer->addSpanProcessor(new class implements SpanProcessorInterface {
    public function onEnd(SpanData $span): void
    {
        echo \json_encode(['event' => 'onEnd', 'name' => $span->name]), "\n";
    }

    public function forceFlush(): void
    {
        echo \json_encode(['event' => 'forceFlush', 'processor' => 'span']), "\n";
    }
});

\register_shutdown_function(static function (): void {
    echo \json_encode(['event' => 'plugin-shutdown']), "\n";
});
