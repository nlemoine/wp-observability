<?php

/**
 * Child process of RedisSpoolTest, run with `php -n`: RedisSpool where ext-redis and symfony/cache are missing. The
 * autoloader serves the package's src/, psr/log and Predis only, so a load of anything of symfony/cache finds nothing.
 * Prints one JSON line: whether ext-redis is loaded, whether a store was constructed on a Predis client, what fromDsn()
 * threw, and the symfony/cache classes loaded.
 *
 * Argument: the repository's root.
 */

declare(strict_types=1);

use n5s\WpObservability\Spool\RedisSpool;

$root = $argv[1];
$directories = [
    'n5s\\WpObservability\\' => $root . '/src/',
    'Psr\\Log\\' => $root . '/vendor/psr/log/src/',
    'Predis\\' => $root . '/vendor/predis/predis/src/',
];
spl_autoload_register(static function (string $class) use ($directories): void {
    foreach ($directories as $prefix => $path) {
        if (str_starts_with($class, $prefix)) {
            $file = $path . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) {
                require $file;
            }
        }
    }
});

$spool = new RedisSpool(new Predis\Client(['host' => '127.0.0.1', 'port' => 1]), 'p');
try {
    RedisSpool::fromDsn('redis://127.0.0.1:1', 'p');
    $dsn = null;
} catch (Throwable $exception) {
    $dsn = [$exception::class, $exception->getMessage()];
}

$symfony = array_values(array_filter(
    [...get_declared_classes(), ...get_declared_interfaces()],
    static fn (string $class): bool => str_starts_with($class, 'Symfony\\Component\\Cache\\'),
));
echo json_encode(['redis' => extension_loaded('redis'), 'constructed' => $spool instanceof RedisSpool, 'dsn' => $dsn, 'symfony' => $symfony], \JSON_THROW_ON_ERROR), "\n";
