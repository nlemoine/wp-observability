<?php

/**
 * The flags of the HTTP suite that a plugin acts on, from the WPOBS_FLAGS constant wp-config.php defines (it refuses
 * the unknown ones). Each acts on this request: nothing is activated, no option is written (wp-config.php says what a
 * flag leaves in the server's temporary directory).
 */

declare(strict_types=1);

$wpobs_flags = \defined('WPOBS_FLAGS') ? (array) \constant('WPOBS_FLAGS') : [];

// Query Monitor for this request only: added to the active plugins as they are read, never activated.
if (\in_array('query-monitor', $wpobs_flags, true)) {
    \add_filter('option_active_plugins', static fn (mixed $plugins): array => \array_values(\array_unique([...(array) $plugins, 'query-monitor/query-monitor.php'])));
}

// A record to export.
if (\in_array('warning', $wpobs_flags, true)) {
    \add_action('wp_loaded', static function (): void {
        \trigger_error('wpobs-flags warning', \E_USER_WARNING);
    });
}

// A session file locked until PHP ends the request.
if (\in_array('session', $wpobs_flags, true)) {
    \add_action('init', static function (): void {
        \session_start();
        $_SESSION['wpobs'] = true;
    });
}

// What a failure flag made fail, in X-Wpobs-Failed, one header line each, while headers can still be sent: the proof
// that a case asserting an absence did meet the failure.
$wpobs_failed = static function (string $name): void {
    if (\PHP_SAPI !== 'cli' && !\headers_sent()) {
        \header('X-Wpobs-Failed: ' . $name, false);
    }
};

// One outgoing call, to the one host the site may reach; the query value is what the export must redact.
if (\in_array('http', $wpobs_flags, true)) {
    \add_action('wp_loaded', static function (): void {
        \wp_remote_get('http://receiver:4318/ping?token=wpobs-flags');
    });
}

// One outgoing call that fails: nothing listens on the receiver's port 4319, a refused connection inside the stack.
// After the http flag's when both are given.
if (\in_array('http-unreachable', $wpobs_flags, true)) {
    \add_action('wp_loaded', static function () use ($wpobs_failed): void {
        if (\is_wp_error(\wp_remote_get('http://receiver:4319/'))) {
            $wpobs_failed('http');
        }
    });
}

// One outgoing call the receiver stores with its headers (its /anything route), its query carrying the trace id of the
// traceparent this request received, so that a case finds the call when it carries no header.
if (\in_array('http-anything', $wpobs_flags, true)) {
    \add_action('wp_loaded', static function (): void {
        $traceparent = (string) (\PHP_SAPI === 'cli' ? \getenv('TRACEPARENT') : ($_SERVER['HTTP_TRACEPARENT'] ?? ''));
        \wp_remote_get('http://receiver:4318/anything?token=' . \rawurlencode(\substr($traceparent, 3, 32)));
    });
}

// The site calling itself through its web server, under a Host the site serves: PHP-FPM reaches it as nginx, Apache as
// localhost in its own container. http-self asks for the front page and waits; http-cron makes spawn_cron()'s call, a
// non-blocking POST to wp-cron.php with its arguments, which does not wait for the answer.
if (\PHP_SAPI !== 'cli' && \array_intersect(['http-self', 'http-cron'], $wpobs_flags) !== []) {
    \add_action('wp_loaded', static function () use ($wpobs_flags): void {
        $site = \PHP_SAPI === 'fpm-fcgi' ? 'http://nginx' : 'http://localhost';
        if (\in_array('http-self', $wpobs_flags, true)) {
            \wp_remote_get($site . '/', ['headers' => ['Host' => 'localhost']]);
        }
        if (\in_array('http-cron', $wpobs_flags, true)) {
            \wp_remote_post($site . '/wp-cron.php?doing_wp_cron=' . \sprintf('%.22F', \microtime(true)), [
                'timeout' => 0.01,
                'blocking' => false,
                'sslverify' => false,
                'headers' => ['Host' => 'localhost'],
            ]);
        }
    });
}

// One query that fails: a table that does not exist, MySQL's error 1146, with wpdb's own error output suppressed.
if (\in_array('sql-error', $wpobs_flags, true)) {
    \add_action('wp_loaded', static function () use ($wpobs_failed): void {
        $suppressed = $GLOBALS['wpdb']->suppress_errors();
        if ($GLOBALS['wpdb']->query('SELECT * FROM wpobs_missing') === false) {
            $wpobs_failed('sql');
        }
        $GLOBALS['wpdb']->suppress_errors($suppressed);
    });
}

// A mail that fails whatever the image can send: PHPMailer refuses the recipient before any transport. The subject,
// the body and the header are what the mail channel must never read.
if (\in_array('mail-failure', $wpobs_flags, true)) {
    \add_action('wp_loaded', static function () use ($wpobs_failed): void {
        if (!\wp_mail('wpobs-invalid-recipient', 'planted-subject', 'planted-body', ['X-Planted: planted-header'])) {
            $wpobs_failed('mail');
        }
    });
}

// A REST route that answers 500: a WP_Error whose data holds a status and a value the rest channel must never read.
if (\in_array('rest-error', $wpobs_flags, true)) {
    \add_action('rest_api_init', static function (): void {
        \register_rest_route('wpobs/v1', '/error', [
            'methods' => ['GET', 'POST'],
            'callback' => static fn (): \WP_Error => new \WP_Error('wpobs_route_failed', 'The route failed.', ['status' => 500, 'planted' => 'planted-data']),
            'permission_callback' => '__return_true',
        ]);
    });
}

// The connection lost once template_redirect fired: MySQL kills it, the host becomes one nothing listens on, and the
// next query reconnects once (core's check_connection(), one try so that it sleeps one second only), fails, and returns
// false, too late for dead_db(). No try after that, so that the queries of the shutdown action do not wait. Then the
// request ends, saying in X-Wpobs-Dbh the type of what wpdb holds as its handle.
if (\in_array('db-lost', $wpobs_flags, true)) {
    \add_action('template_redirect', static function (): void {
        $wpdb = $GLOBALS['wpdb'];
        $wpdb->dbhost = 'database:3307';
        $wpdb->reconnect_retries = 1;
        $wpdb->query('KILL CONNECTION_ID()');
        $wpdb->query('SELECT 1');
        $wpdb->reconnect_retries = 0;
        \header('X-Wpobs-Dbh: ' . \get_debug_type($wpdb->dbh));
        exit;
    }, \PHP_INT_MAX);
}

// The site's own metrics, once WordPress loaded: a counter through Observability::getMeter(), a counter through the
// counter action and a histogram through the histogram action. The package's class is there whatever the flags: the
// site's autoloader loads it, and without a boot its meter does nothing.
if (\in_array('site-metrics', $wpobs_flags, true)) {
    \add_action('wp_loaded', static function (): void {
        \n5s\WpObservability\Observability::get()->getMeter()->createCounter('wpobs.orders', '{order}', 'Orders placed.')->add(2, ['payment.method' => 'card']);
        \do_action('wp_observability/counter', 'wpobs.mails', 1, ['list' => 'weekly']);
        \do_action('wp_observability/histogram', 'wpobs.import.duration', 4.5, [], 's', [1, 10]);
    });
}

// Whether SAVEQUERIES is defined and its value (true, false, or undefined), once WordPress loaded:
// in X-Wpobs-Savequeries, under metrics or sql-metrics. Only while headers can still be sent: wp-cron.php has sent
// them by then, and a warning there would become a log record.
if (\PHP_SAPI !== 'cli' && \array_intersect(['metrics', 'sql-metrics'], $wpobs_flags) !== []) {
    \add_action('wp_loaded', static function (): void {
        if (!\headers_sent()) {
            \header('X-Wpobs-Savequeries: ' . (\defined('SAVEQUERIES') ? \var_export(\constant('SAVEQUERIES'), true) : 'undefined'));
        }
    });
}

// Two markers at the end of the body: the shutdown action's last callback, then a shutdown function registered during
// the request.
if (\in_array('shutdown', $wpobs_flags, true)) {
    \add_action('shutdown', static function (): void {
        echo "\n<!-- wpobs:shutdown-action -->";
    }, \PHP_INT_MAX);
    \register_shutdown_function(static function (): void {
        echo "\n<!-- wpobs:shutdown-function -->";
    });
}

// An exit in a shutdown function registered during the request.
if (\in_array('exit', $wpobs_flags, true)) {
    \register_shutdown_function(static function (): void {
        exit;
    });
}

// A fatal error: a call to a function that does not exist.
if (\in_array('fatal', $wpobs_flags, true)) {
    \add_action('wp_loaded', static function (): void {
        \wpobs_undefined_function();
    });
}

// An out-of-memory error under a 64 MB limit set for this request.
if (\in_array('memory', $wpobs_flags, true)) {
    \add_action('wp_loaded', static function (): void {
        \ini_set('memory_limit', '64M');
        $blocks = [];
        while (true) {
            $blocks[] = \str_repeat('x', 1024 * 1024);
        }
    });
}

unset($wpobs_flags, $wpobs_failed);
