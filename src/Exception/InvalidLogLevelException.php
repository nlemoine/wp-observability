<?php

declare(strict_types=1);

namespace n5s\WpObservability\Exception;

use Psr\Log\InvalidArgumentException;

/**
 * A log level PSR-3 does not define: the exception LoggerInterface::log() must throw for one, which is a package
 * exception too. After Symfony's InvalidOptionException.
 */
final class InvalidLogLevelException extends InvalidArgumentException implements ExceptionInterface
{
}
