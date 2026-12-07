<?php

declare(strict_types=1);

namespace n5s\WpObservability\Trace;

/**
 * The library a telemetry item comes from: the package itself, or a tracer or a meter of the OpenTelemetry bridge. Not
 * validated: the bridge builds one where nothing may throw. A null version is unknown, as in the OTel PHP SDK.
 */
final readonly class InstrumentationScope
{
    private string $key;

    public function __construct(
        public string $name,
        public ?string $version = null,
    ) {

        // Both fields serialized, as the OTel PHP SDK's Meter::instrumentationScopeId() does: no name can make two
        // pairs one, and the text is never empty. Computed once: a scope is built once per tracer or meter.
        $this->key = \serialize([$name, $version ?? '']);
    }

    /**
     * The string two scopes share when they are the same scope: the same bytes of name and of version, a null and an
     * empty version being the same. Never empty, and never a string PHP reads as an integer, so it can file a group
     * apart from any name. What the span and metric converters group by and what Meter files an instrument under.
     */
    public function getKey(): string
    {
        return $this->key;
    }
}
