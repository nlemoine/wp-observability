<?php

declare(strict_types=1);

namespace n5s\WpObservability\Trace;

final class CoreUsesOtherSymbols
{
    public function run(): void
    {
        $length = \strlen('x');
        $object = new \ArrayObject();
        $copy = \DeepCopy\deep_copy($object);
        $level = \Psr\Log\LogLevel::ERROR;
    }
}
