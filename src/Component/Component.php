<?php

declare(strict_types=1);

namespace n5s\WpObservability\Component;

/** The code a span is attributed to: a type and, except for core, the plugin, theme or drop-in name (QM_Component). */
final readonly class Component
{
    public function __construct(
        public ComponentType $type,
        public ?string $name = null,
    ) {
    }
}
