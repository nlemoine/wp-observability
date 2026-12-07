<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Support;

use n5s\WpObservability\Spool\SpoolInterface;
use n5s\WpObservability\Tests\Support\ArraySpool;
use n5s\WpObservability\Tests\Support\SpoolTestCase;

final class ArraySpoolTest extends SpoolTestCase
{
    protected function createSpool(): SpoolInterface
    {
        return new ArraySpool($this->clock);
    }
}
