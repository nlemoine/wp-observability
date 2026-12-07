<?php

declare(strict_types=1);

namespace n5s\WpObservability\Trace;

use n5s\WpObservability\Exception\InvalidArgumentException;

final readonly class StatusData
{
    public function __construct(
        public StatusCode $code,
        public string $description = '',
    ) {

        if ($description !== '' && $code !== StatusCode::Error) {
            throw new InvalidArgumentException('Only an error status carries a description.');
        }
    }

    public static function unset(): self
    {
        return new self(StatusCode::Unset);
    }

    public static function ok(): self
    {
        return new self(StatusCode::Ok);
    }

    public static function error(string $description = ''): self
    {
        return new self(StatusCode::Error, $description);
    }
}
