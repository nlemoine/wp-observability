<?php

declare(strict_types=1);

namespace n5s\WpObservability\Component;

/**
 * One frame of a call stack: the file and line of a call, and the function that call was made in. The function is the
 * bare name (null for file-scope code and for the outermost frame), its class and call type ("->" or "::") apart, null
 * for a function: the keys of debug_backtrace(), and of Symfony's FlattenException trace entries. The file is relative
 * to ABSPATH or to the parent of the content directory when a component owns it, absolute otherwise; empty for a frame
 * PHP gives no file (a callback an internal function ran).
 */
final readonly class Frame
{
    public function __construct(
        public ?string $function,
        public string $file,
        public ?int $line,
        public ?string $class = null,
        public ?string $type = null,
    ) {
    }
}
