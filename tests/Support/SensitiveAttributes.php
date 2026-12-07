<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Support;

/**
 * Attributes third-party code may give that carry the secret "hunter2", each key the package drops or redacts, and the
 * database keys it keeps; GIVEN is what an entry is given, EXPORTED what the span or the event then holds, in order.
 * The exception message carries its secret in a URL, as a real one would: the message rule leaves MESSAGE, and with
 * messages off the key is dropped.
 */
final class SensitiveAttributes
{
    public const string SECRET = 'hunter2';

    public const array GIVEN = [
        'exception.message' => 'Login failed for https://user:hunter2@api.example.com/v1/login?token=hunter2',
        'exception.stacktrace' => '#0 /srv/app/src/Login.php(12): check(\'hunter2\')',
        'db.query.text' => "SELECT * FROM wp_users WHERE user_pass = 'hunter2'",
        'db.statement' => 'AUTH default hunter2',
        'db.query.parameter.0' => 'hunter2',
        'db.operation.parameter.key' => 'session:hunter2',
        'db.redis.args' => ['SET', 'session:hunter2'],
        'db.connection_string' => 'redis://:hunter2@cache:6379',
        'url.query' => 'token=hunter2',
        'http.target' => '/charge?token=hunter2',
        'http.request.header.authorization' => ['Bearer hunter2'],
        'http.request.header.proxy-authorization' => ['Basic hunter2'],
        'http.request.header.cookie' => ['wordpress_logged_in=hunter2'],
        'http.response.header.set-cookie' => ['sid=hunter2'],
        'url.full' => 'https://user:hunter2@api.example.com/v1/charge?token=hunter2',
        'url.original' => '/charge?token=hunter2',
        'http.url' => ['https://api.example.com/v1/charge?token=hunter2'],
        'db.system' => 'redis',
        'db.system.name' => 'redis',
        'db.operation.name' => 'SET',
        'db.collection.name' => 'sessions',
        'db.namespace' => '0',
        'db.query.summary' => 'SET sessions',
    ];

    /** What exception.message becomes. */
    public const string MESSAGE = 'Login failed for https://api.example.com/v1/login';

    /** url.original has no host: the redactor cannot tell its query string, and replaces it whole. */
    public const array EXPORTED = [
        'exception.message' => self::MESSAGE,
        'url.full' => 'https://REDACTED:REDACTED@api.example.com/v1/charge?token=REDACTED',
        'url.original' => 'REDACTED',
        'db.system' => 'redis',
        'db.system.name' => 'redis',
        'db.operation.name' => 'SET',
        'db.collection.name' => 'sessions',
        'db.namespace' => '0',
        'db.query.summary' => 'SET sessions',
    ];
}
