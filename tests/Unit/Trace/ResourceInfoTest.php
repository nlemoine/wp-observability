<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Trace;

use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\InstrumentationScope;
use n5s\WpObservability\Trace\ResourceInfo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ResourceInfoTest extends TestCase
{
    #[Test]
    public function defaultResourceIdentifiesTheServiceAndTheSdk(): void
    {
        $resource = ResourceInfo::defaultResource('shop', '1.2.3');

        $this->assertSame([
            'service.name' => 'shop',
            'telemetry.sdk.name' => 'n5s/wp-observability',
            'telemetry.sdk.language' => 'php',
            'telemetry.sdk.version' => '1.2.3',
        ], $resource->attributes->toArray());
    }

    #[Test]
    public function mergeOverridesAndAdds(): void
    {
        $resource = ResourceInfo::defaultResource('shop', '1.2.3')->merge(Attributes::create([
            'service.name' => 'shop-eu',
            'deployment.environment.name' => 'production',
        ]));

        $this->assertSame('shop-eu', $resource->attributes->get('service.name'));
        $this->assertSame('production', $resource->attributes->get('deployment.environment.name'));
        $this->assertSame('php', $resource->attributes->get('telemetry.sdk.language'));
    }

    #[Test]
    public function theScopeNamesThePackage(): void
    {
        $scope = new InstrumentationScope(ResourceInfo::PACKAGE, '1.2.3');

        $this->assertSame('n5s/wp-observability', $scope->name);
        $this->assertSame('1.2.3', $scope->version);
    }

    /** @return iterable<string, array{?string, ?string}> */
    public static function environments(): iterable
    {
        yield 'local' => ['local', 'local'];
        yield 'development' => ['development', 'development'];
        yield 'staging' => ['staging', 'staging'];
        yield 'production' => ['production', 'production'];
        // Core falls back to production for any other value: the package never uses that default.
        yield 'another value' => ['qa', null];
        yield 'another case' => ['Staging', null];
        yield 'with spaces' => [' staging', null];
        yield 'empty' => ['', null];
        yield 'none' => [null, null];
    }

    #[Test]
    #[DataProvider('environments')]
    public function theEnvironmentIsKeptOnlyWhenItIsOneOfCoresFourTypes(?string $environment, ?string $expected): void
    {
        $resource = ResourceInfo::defaultResource('shop', '1.2.3', $environment);

        $this->assertSame($expected, $resource->attributes->get('deployment.environment.name'));
        $this->assertCount($expected === null ? 4 : 5, $resource->attributes);
    }

    #[Test]
    public function aConfiguredEnvironmentWinsWhenMergedAfter(): void
    {
        $resource = ResourceInfo::defaultResource('shop', '1.2.3', 'staging')->merge(Attributes::create(['deployment.environment.name' => 'eu-prod']));

        $this->assertSame('eu-prod', $resource->attributes->get('deployment.environment.name'));
    }

    /**
     * Literals computed by two implementations the package does not use, never required by the tests:
     *
     *     python3 -I -c 'import uuid; print(uuid.uuid5(uuid.UUID("4d63009a-8d0f-11ee-aad7-4c796ed8e320"), "web-1-4242"))'
     *     php -r 'require "vendor/autoload.php"; echo Ramsey\Uuid\Uuid::uuid5("4d63009a-8d0f-11ee-aad7-4c796ed8e320", "web-1-4242");'
     *
     * The bytes that are not UTF-8 with Python's hashlib (the SHA-1 of the namespace's bytes and the name, the version
     * and variant bits set by hand), and with ramsey/uuid, which hashes the string as given.
     *
     * @return iterable<string, array{string, int, string}>
     */
    public static function serviceInstanceIds(): iterable
    {
        yield 'a host and a process id' => ['web-1', 4242, 'f58664dc-5b6c-543a-b6fb-c87065680d05'];
        yield 'the next process id' => ['web-1', 4243, '3aab554c-ac8a-514e-ad3d-ac87e379af09'];
        yield 'another host, the same process id' => ['web-2', 4242, 'bf0b82fe-e5cc-5e91-8698-2f970bbae84e'];
        yield 'a dotted host, process id 1' => ['db.example.test', 1, 'f3b7d08d-135a-519e-9a88-2f9b964ccef6'];
        yield 'a host in UTF-8 that is not ASCII' => ['hôte', 7, '73ef4363-e8d7-5d1a-a170-44a4b56148b8'];
        yield 'a host with a byte that is not UTF-8' => ["host\xFF", 9, '350aff48-a538-596a-aa38-c179ce1380f7'];
    }

    #[Test]
    #[DataProvider('serviceInstanceIds')]
    public function theServiceInstanceIdIsTheConventionsUuidVersion5OfTheHostAndTheProcessId(string $host, int $pid, string $expected): void
    {
        $id = ResourceInfo::createServiceInstanceId($host, $pid);

        $this->assertSame($expected, $id);
        // Lower case, 8-4-4-4-12, version 5, the RFC 4122 variant.
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $id);
    }

    /**
     * The id of a host, for a boot that spools: the name alone, computed as the literals above.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function hostServiceInstanceIds(): iterable
    {
        yield 'a host' => ['web-1', '8b75369e-af10-5718-b46a-cb8683e12958'];
        yield 'another host' => ['web-2', '52b01fb5-43ae-590a-94f0-b738d5746733'];
        yield 'a host in UTF-8 that is not ASCII' => ['é-host', 'c1bb5d7c-02e0-555e-b595-5bfd5b9493e2'];
    }

    #[Test]
    #[DataProvider('hostServiceInstanceIds')]
    public function withoutAProcessIdTheServiceInstanceIdIsTheUuidVersion5OfTheHostAlone(string $host, string $expected): void
    {
        $id = ResourceInfo::createServiceInstanceId($host);

        $this->assertSame($expected, $id);
        $this->assertSame($expected, ResourceInfo::createServiceInstanceId($host));
        $this->assertNotSame(ResourceInfo::createServiceInstanceId($host, 4242), $id, 'not the id of one of its processes');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $id);
    }

    #[Test]
    public function theSameHostAndProcessIdGiveTheSameServiceInstanceId(): void
    {
        $this->assertSame(ResourceInfo::createServiceInstanceId('web-1', 4242), ResourceInfo::createServiceInstanceId('web-1', 4242));
        $this->assertNotSame(ResourceInfo::createServiceInstanceId('web-1', 4242), ResourceInfo::createServiceInstanceId('web-1', 4243));
        $this->assertNotSame(ResourceInfo::createServiceInstanceId('web-1', 4242), ResourceInfo::createServiceInstanceId('web-2', 4242));
        // The last hyphen ends the host: a process id holds none, so no two pairs share a name.
        $this->assertNotSame(ResourceInfo::createServiceInstanceId('web-14', 242), ResourceInfo::createServiceInstanceId('web-1', 4242));
    }

    #[Test]
    public function theDefaultResourceWritesNoServiceInstanceIdWithoutOne(): void
    {
        $this->assertFalse(ResourceInfo::defaultResource('shop', '1.2.3', 'staging')->attributes->has('service.instance.id'));
    }

    #[Test]
    public function theDefaultResourceWritesTheServiceInstanceIdItIsGiven(): void
    {
        $resource = ResourceInfo::defaultResource('shop', '1.2.3', 'staging', 'f58664dc-5b6c-543a-b6fb-c87065680d05');

        $this->assertSame([
            'service.name' => 'shop',
            'service.instance.id' => 'f58664dc-5b6c-543a-b6fb-c87065680d05',
            'telemetry.sdk.name' => 'n5s/wp-observability',
            'telemetry.sdk.language' => 'php',
            'telemetry.sdk.version' => '1.2.3',
            'deployment.environment.name' => 'staging',
        ], $resource->attributes->toArray());
    }

    #[Test]
    public function theDefaultResourceWritesTheServiceVersionItIsGivenAfterTheName(): void
    {
        $resource = ResourceInfo::defaultResource('shop', '1.2.3', 'staging', 'f58664dc-5b6c-543a-b6fb-c87065680d05', '2026.11.3');

        $this->assertSame([
            'service.name' => 'shop',
            'service.version' => '2026.11.3',
            'service.instance.id' => 'f58664dc-5b6c-543a-b6fb-c87065680d05',
            'telemetry.sdk.name' => 'n5s/wp-observability',
            'telemetry.sdk.language' => 'php',
            'telemetry.sdk.version' => '1.2.3',
            'deployment.environment.name' => 'staging',
        ], $resource->attributes->toArray());
        $this->assertFalse(ResourceInfo::defaultResource('shop', '1.2.3')->attributes->has('service.version'));
    }

    #[Test]
    public function aConfiguredServiceVersionWinsWhenMergedAfter(): void
    {
        $resource = ResourceInfo::defaultResource('shop', '1.2.3', serviceVersion: '2026.11.3')->merge(Attributes::create(['service.version' => 'from-the-environment']));

        $this->assertSame('from-the-environment', $resource->attributes->get('service.version'));
    }

    #[Test]
    public function aConfiguredServiceInstanceIdWinsWhenMergedAfter(): void
    {
        $resource = ResourceInfo::defaultResource('shop', '1.2.3', null, 'f58664dc-5b6c-543a-b6fb-c87065680d05')->merge(Attributes::create(['service.instance.id' => 'eu-1']));

        $this->assertSame('eu-1', $resource->attributes->get('service.instance.id'));
    }

    #[Test]
    public function theDefaultResourceWritesTheHostNameItIsGivenLast(): void
    {
        $resource = ResourceInfo::defaultResource('shop', '1.2.3', 'staging', hostName: 'web-1');

        $this->assertSame([
            'service.name' => 'shop',
            'telemetry.sdk.name' => 'n5s/wp-observability',
            'telemetry.sdk.language' => 'php',
            'telemetry.sdk.version' => '1.2.3',
            'deployment.environment.name' => 'staging',
            'host.name' => 'web-1',
        ], $resource->attributes->toArray());
        $this->assertFalse(ResourceInfo::defaultResource('shop', '1.2.3')->attributes->has('host.name'));
    }

    #[Test]
    public function aConfiguredHostNameWinsWhenMergedAfter(): void
    {
        $resource = ResourceInfo::defaultResource('shop', '1.2.3', hostName: 'web-1')->merge(Attributes::create(['host.name' => 'front-a']));

        $this->assertSame('front-a', $resource->attributes->get('host.name'));
    }
}
