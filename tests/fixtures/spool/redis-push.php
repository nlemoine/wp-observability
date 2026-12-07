<?php

declare(strict_types=1);

/**
 * A writer of RedisSpoolTestCase's child processes: pushes <count> traces entries into the spool under <prefix> on the
 * Redis at <host> (`host:port`), through <client> (phpredis or predis), on windows of one second named by the server,
 * starting at the Unix time <start> so that every writer starts together. Each entry names its writer and its rank.
 *
 * php redis-push.php <client> <host> <prefix> <writer> <count> <start>
 */

use n5s\WpObservability\Export\Otlp\Signal;
use n5s\WpObservability\Spool\RedisSpool;

require \dirname(__DIR__, 3) . '/vendor/autoload.php';

[, $client, $host, $prefix, $writer, $count, $start] = $argv;
[$name, $port] = \explode(':', $host, 2);
$redis = $client === 'phpredis' ? new \Redis(['host' => $name, 'port' => (int) $port]) : new \Predis\Client(['host' => $name, 'port' => (int) $port]);
$spool = new RedisSpool($redis, $prefix, interval: 1);
while (\microtime(true) < (float) $start) {
    \usleep(100);
}
for ($rank = 0; $rank < (int) $count; ++$rank) {
    $spool->push(Signal::Traces, $writer . ':' . $rank . ':' . \str_repeat('x', 64));
}
