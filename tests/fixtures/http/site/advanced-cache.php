<?php

/**
 * The HTTP suite's page cache, loaded by wp-settings.php when the cache flag defines WP_CACHE. A GET is keyed by its
 * host and request URI: a hit sends X-Wpobs-Cache: hit, prints the stored page and exits before WordPress loads; a miss
 * sends X-Wpobs-Cache: miss and stores the page when its status is 200. The files live in the server's own temporary
 * directory, so each server has its own entries. A test uses a URI of its own.
 */

declare(strict_types=1);

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    return;
}

$wpobs_cache_file = \sys_get_temp_dir() . '/wpobs-cache-' . \md5(($_SERVER['HTTP_HOST'] ?? '') . ($_SERVER['REQUEST_URI'] ?? '')) . '.html';

if (\is_file($wpobs_cache_file)) {
    \header('X-Wpobs-Cache: hit');
    \readfile($wpobs_cache_file);
    exit;
}

\header('X-Wpobs-Cache: miss');
\ob_start(static function (string $buffer, int $phase) use ($wpobs_cache_file): string {
    static $page = '';
    $page .= $buffer;
    if (($phase & \PHP_OUTPUT_HANDLER_FINAL) !== 0 && \http_response_code() === 200 && $page !== '') {
        // Written aside then renamed: a concurrent hit reads a whole page or none.
        \file_put_contents($wpobs_cache_file . '.' . \getmypid(), $page);
        \rename($wpobs_cache_file . '.' . \getmypid(), $wpobs_cache_file);
    }

    return $buffer;
});

unset($wpobs_cache_file);
