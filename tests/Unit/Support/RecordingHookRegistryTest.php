<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Support;

use n5s\WpObservability\Collector\PreinitializedHook;
use n5s\WpObservability\Tests\Support\RecordingHookRegistry;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RecordingHookRegistryTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../Support/stubs/wordpress.php';
    }

    #[Test]
    public function theRebuildLeavesWpHooksAloneAndTurnsArraysAndMarkersIntoWpHooks(): void
    {
        $registry = new RecordingHookRegistry();
        $kept = new \WP_Hook();
        $registry->entries = [
            'kept' => $kept,
            'array' => [10 => [['function' => 'strlen', 'accepted_args' => 1]]],
            'scalar' => 'left alone',
        ];
        $registry->set('marker');

        $registry->rebuild();

        $this->assertSame($kept, $registry->get('kept'));
        $array = $registry->get('array');
        $this->assertInstanceOf(\WP_Hook::class, $array);
        $this->assertSame(10, $array->has_filter('array', 'strlen'));
        $this->assertSame('left alone', $registry->get('scalar'));
        $marker = $registry->get('marker');
        $this->assertInstanceOf(\WP_Hook::class, $marker);
        $this->assertFalse($marker->has_filters());
    }

    #[Test]
    public function aSwapRecordsItsCallbacksAndPutsTheWpHookInPlace(): void
    {
        $registry = new RecordingHookRegistry();
        $registry->set('marker');
        $this->assertInstanceOf(PreinitializedHook::class, $registry->get('marker'));

        $hook = $registry->swap('marker', [10 => [['function' => 'trim', 'accepted_args' => 1]]]);

        $this->assertSame($hook, $registry->get('marker'));
        $this->assertSame([['marker', [10 => [['function' => 'trim', 'accepted_args' => 1]]]]], $registry->swaps);
        $registry->remove('marker');
        $this->assertNull($registry->get('marker'));
    }
}
