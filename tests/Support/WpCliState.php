<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Support;

use n5s\WpObservability\Hook\WpCliHooks;

/**
 * What a boot under WP-CLI writes into WP-CLI's static state, process-wide: WP_CLI is in Composer's classmap, so a unit
 * boot whose constants say WP_CLI builds the WP-CLI collector, which adds its callbacks to WP_CLI::$hooks through
 * WpCliHooks. A test that boots under WP-CLI removes them afterwards: they hold an ended boot's tracer, Rescue and
 * logger, and a later test firing the real hook would run them. Only the package's callbacks go, whatever the hook;
 * the others keep their order. After OpenTelemetryState::reset().
 */
final class WpCliState
{
    public static function reset(): void
    {
        if (!\class_exists('WP_CLI', false)) {
            return;
        }
        $property = new \ReflectionProperty(\WP_CLI::class, 'hooks');
        $hooks = $property->getValue();
        if (!\is_array($hooks)) {
            return;
        }
        foreach ($hooks as $when => $callbacks) {
            $kept = \array_values(\array_filter(\is_array($callbacks) ? $callbacks : [], static fn (mixed $callback): bool => !self::isPackage($callback)));
            if ($kept === []) {
                unset($hooks[$when]);

                continue;
            }
            $hooks[$when] = $kept;
        }
        $property->setValue(null, $hooks);
    }

    /** A callback WpCliHooks::addHook() built: a closure declared inside that class. */
    private static function isPackage(mixed $callback): bool
    {
        return $callback instanceof \Closure && (new \ReflectionFunction($callback))->getClosureScopeClass()?->getName() === WpCliHooks::class;
    }
}
