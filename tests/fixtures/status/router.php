<?php

/**
 * The router of the PHP built-in server Integration/HttpCollectorTest starts: answers the status its path names (/503,
 * /404), 200 for anything else, with a cookie, a header and a body that the http log channel must never read.
 */

declare(strict_types=1);

$status = (int) \trim((string) \parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), \PHP_URL_PATH), '/');
\http_response_code($status >= 200 && $status < 600 ? $status : 200);
\header('Set-Cookie: session=planted-response-cookie');
\header('X-Planted: planted-response-header');
echo 'planted-response-body';
