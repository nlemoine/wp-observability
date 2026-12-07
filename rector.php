<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;
use Rector\CodeQuality\Rector\Catch_\ThrowWithPreviousExceptionRector;
use Rector\CodingStyle\Rector\ArrowFunction\ArrowFunctionDelegatingCallToFirstClassCallableRector;
use Rector\Php81\Rector\Array_\ArrayToFirstClassCallableRector;

return RectorConfig::configure()
    ->withPaths([
        __DIR__ . '/src',
        __DIR__ . '/tests',
        __DIR__ . '/tools',
    ])
    ->withRootFiles()
    ->withCache(__DIR__ . '/tmp/rector')
    // PHP version comes from the "php" constraint in composer.json.
    ->withPhpSets()
    ->withPreparedSets(
        deadCode: true,
        codeQuality: true,
        typeDeclarations: true,
        instanceOf: true,
        earlyReturn: true,
        phpunitCodeQuality: true,
        phpunitNarrowAsserts: true,
    )
    // PHPUnit migration rules, bound to the PHPUnit version in composer.lock.
    ->withComposerBased(phpunit: true)
    // phpstan.neon.dist minus the phpat layer rules, which Rector's embedded PHPStan cannot load.
    ->withPhpstanConfigs([__DIR__ . '/phpstan-rector.neon'])
    ->withImportNames(importShortClasses: false, removeUnusedImports: true)
    ->withSkip([
        // OTLP/JSON fixtures are data, not code.
        __DIR__ . '/tests/fixtures',
        __DIR__ . '/tests/Support/stubs',
        // These tests pass core's own array callback, [$registry, 'invalidate_mo_files_cache'], which the bootstrap
        // marker recognises: a first-class callable would be another callback.
        // BlockCollectorTest attributes each callback form, and an array callback is not the closure Rector makes of it.
        ArrayToFirstClassCallableRector::class => [
            __DIR__ . '/tests/Integration/PreinitializedHookTest.php',
            __DIR__ . '/tests/Unit/Collector/BlockCollectorTest.php',
            __DIR__ . '/tests/Unit/Collector/CoreCollectorTest.php',
        ],
        // The transport never chains the client's exception: its raw message may quote the endpoint's credentials. Nor
        // does the Redis spool: a Predis connection exception holds its connection, whose parameters hold the password.
        ThrowWithPreviousExceptionRector::class => [
            __DIR__ . '/src/Export/Otlp/PsrTransport.php',
            __DIR__ . '/src/Spool/RedisSpool.php',
        ],
        // Its default encoder looks gzencode() up when a body is compressed: a first-class callable would look it up at
        // construction, and throw on every boot without zlib.
        ArrowFunctionDelegatingCallToFirstClassCallableRector::class => [
            __DIR__ . '/src/Export/Otlp/PsrTransport.php',
        ],
    ]);
