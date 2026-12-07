<?php

declare(strict_types=1);

namespace n5s\WpObservability\Database;

/** What SqlStatementSanitizer reads from a query; each field feeds the OTel attribute it is named after. */
final readonly class SqlStatementInfo
{
    public function __construct(
        public string $queryText,
        public string $querySummary,
        public ?string $operationName,
        public ?string $collectionName,
    ) {
    }
}
