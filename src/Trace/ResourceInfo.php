<?php

declare(strict_types=1);

namespace n5s\WpObservability\Trace;

/** The entity producing telemetry: service identity plus whatever OTEL_RESOURCE_ATTRIBUTES adds. */
final readonly class ResourceInfo
{
    public const string PACKAGE = 'n5s/wp-observability';

    /** The environment types wp_get_environment_type() accepts; for any other value it falls back to production. */
    private const array ENVIRONMENT_TYPES = ['local', 'development', 'staging', 'production'];

    /** The namespace the semantic conventions give for a service.instance.id derived as a UUID version 5. */
    private const string SERVICE_INSTANCE_NAMESPACE = '4d63009a-8d0f-11ee-aad7-4c796ed8e320';

    public function __construct(public Attributes $attributes)
    {
    }

    /**
     * @param ?string $environment the site's WP_ENVIRONMENT_TYPE, kept as deployment.environment.name only when it is one
     *                             of core's four types: core's own default, production, would label a site that never
     *                             chose it. OTEL_RESOURCE_ATTRIBUTES, merged after, wins.
     * @param ?string $serviceInstanceId written as service.instance.id when given; OTEL_RESOURCE_ATTRIBUTES, merged
     *                                   after, wins over it too
     * @param ?string $serviceVersion written as service.version when given; OTEL_RESOURCE_ATTRIBUTES, merged after,
     *                                wins over it too
     * @param ?string $hostName written as host.name when given; OTEL_RESOURCE_ATTRIBUTES, merged after, wins over it too
     */
    public static function defaultResource(
        string $serviceName,
        string $packageVersion,
        ?string $environment = null,
        ?string $serviceInstanceId = null,
        ?string $serviceVersion = null,
        ?string $hostName = null,
    ): self {

        $attributes = ['service.name' => $serviceName];
        if ($serviceVersion !== null) {
            $attributes['service.version'] = $serviceVersion;
        }
        if ($serviceInstanceId !== null) {
            $attributes['service.instance.id'] = $serviceInstanceId;
        }
        $attributes += [
            'telemetry.sdk.name' => self::PACKAGE,
            'telemetry.sdk.language' => 'php',
            'telemetry.sdk.version' => $packageVersion,
        ];
        if (\in_array($environment, self::ENVIRONMENT_TYPES, true)) {
            $attributes['deployment.environment.name'] = $environment;
        }
        if ($hostName !== null) {
            $attributes['host.name'] = $hostName;
        }

        return new self(Attributes::create($attributes));
    }

    /**
     * The service.instance.id of one PHP process: the UUID version 5 (RFC 9562) of the host name, a hyphen and the
     * process id, under the semantic conventions' namespace. Opaque, stable for the life of the process, different on
     * two hosts, and computed without state or a random draw. The two values are hashed as given, whatever their bytes.
     * Without a process id, the id of the host: the UUID version 5 of the host name alone, the one writer of a host whose
     * requests a spool's drain adds up (cboxdk's "whatever holds the counters"). A host named "web-1-4242" gets the id
     * of the process 4242 on web-1: two hosts named so, one spooling and one not, are not a case worth a second scheme.
     */
    public static function createServiceInstanceId(string $host, ?int $pid = null): string
    {
        $namespace = \hex2bin(\str_replace('-', '', self::SERVICE_INSTANCE_NAMESPACE));
        $bytes = \substr(\sha1($namespace . $host . ($pid === null ? '' : '-' . $pid), true), 0, 16);
        // The version in the high nibble of the seventh byte, the variant in the two high bits of the ninth.
        $bytes[6] = \chr(\ord($bytes[6]) & 0x0F | 0x50);
        $bytes[8] = \chr(\ord($bytes[8]) & 0x3F | 0x80);
        $hex = \bin2hex($bytes);

        return \substr($hex, 0, 8) . '-' . \substr($hex, 8, 4) . '-' . \substr($hex, 12, 4) . '-' . \substr($hex, 16, 4) . '-' . \substr($hex, 20);
    }

    public function merge(Attributes $attributes): self
    {
        return new self($this->attributes->merge($attributes));
    }
}
