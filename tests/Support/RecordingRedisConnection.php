<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Support;

use Predis\Command\CommandInterface;
use Predis\Connection\Parameters;
use Predis\Connection\StreamConnection;

/**
 * A Predis connection that never connects: it records each command's id and arguments, then answers from a queue (a
 * value, or a throwable it throws), as Symfony Lock's PredisStoreWithoutExceptionsTest answers with its own connection.
 */
final class RecordingRedisConnection extends StreamConnection
{
    /** @var list<array{string, list<mixed>}> */
    public array $commands = [];

    /** @param list<mixed> $responses */
    public function __construct(private array $responses = [])
    {
        parent::__construct(Parameters::create([]));
    }

    public function addResponse(mixed $response): void
    {
        $this->responses[] = $response;
    }

    public function executeCommand(CommandInterface $command): mixed
    {
        $this->commands[] = [$command->getId(), \array_values($command->getArguments())];
        $response = \array_shift($this->responses);
        if ($response instanceof \Throwable) {
            throw $response;
        }

        return $response;
    }
}
