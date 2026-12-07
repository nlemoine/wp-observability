<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Support;

use n5s\WpObservability\Bootstrap;
use n5s\WpObservability\Options;

/**
 * The arguments of Options a site that calls no with*() method gives, read from a builder nobody configured: each
 * constructor parameter of Options is the Bootstrap property of the same name, so a default changed in Bootstrap is the
 * default the tests build from. Tests merge their own named arguments over them.
 */
final class DefaultOptions
{
    /** @return array<string, mixed> by parameter name */
    public static function getArguments(): array
    {
        $bootstrap = Bootstrap::fromEnvironment(static fn (string $name): ?string => null);
        $arguments = [];
        foreach ((new \ReflectionMethod(Options::class, '__construct'))->getParameters() as $parameter) {
            $arguments[$parameter->getName()] = (new \ReflectionProperty(Bootstrap::class, $parameter->getName()))->getValue($bootstrap);
        }

        return $arguments;
    }
}
