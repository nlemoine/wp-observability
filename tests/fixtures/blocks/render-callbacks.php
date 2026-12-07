<?php

/**
 * Render callbacks of every form BlockCollector attributes, declared in this file: required by its tests, never
 * autoloaded (tests/fixtures is no PSR-4 directory).
 */

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Fixtures\Blocks;

/** A render callback given as a function name. */
function render(): string
{
    return '';
}

/** A closure binding $template_path, declared outside wp-includes/blocks.php: attributed to this file. */
function create_render_closure(mixed $template_path): \Closure
{
    return static function () use ($template_path): string {
        return \is_string($template_path) ? $template_path : '';
    };
}

/** WooCommerce's shape: [$block, 'render_callback'], a method its abstract base class declares. */
abstract class AbstractBlock
{
    public function render_callback(): string
    {
        return '';
    }
}

/** A Class::method string, or [$class, 'method']. */
final class StaticBlock
{
    public static function render(): string
    {
        return '';
    }
}

/** A static method called on its trait, 'RenderTrait::render': deprecated by PHP 8.1, still callable. */
trait RenderTrait
{
    public static function render(): string
    {
        return '';
    }
}

/** An invokable object. */
final class InvokableBlock
{
    public function __invoke(): string
    {
        return '';
    }
}

/** A proxy: its render methods exist only through __call() and __callStatic(). */
final class ProxyBlock
{
    public function __call(string $name, array $arguments): string
    {
        return '';
    }

    public static function __callStatic(string $name, array $arguments): string
    {
        return '';
    }
}
