<?php

declare(strict_types=1);

/**
 * Test commands of WpCliRequestTest, loaded with --require. The wpobs-test commands run at after_wp_config_load, so
 * the minimal install needs no database; wpobs-late runs before_wp_load and loads the stub WordPress itself. One
 * command class: WP_CLI::add_command() defers a leaf whose parent is missing, and a deferred command is never
 * registered for early invocation.
 */
final class WpObsTestCommand
{
    /**
     * Succeeds. Its arguments must never reach a span, nor its alias.
     *
     * ## OPTIONS
     *
     * [<value>]
     * : Any value.
     *
     * [--token=<token>]
     * : Any value.
     *
     * @alias okay
     */
    public function ok(): void
    {
        \WP_CLI::success('ok');
    }

    /** Fails the way commands do: WP_CLI::error() exits with code 1. */
    public function fail(): void
    {
        \WP_CLI::error('failure');
    }

    /**
     * Fails with WordPress's shutdown action still to run: registered after the boot, the action runs between
     * Bootstrap's first shutdown function and its nested handleShutdown(), as shutdown_action_hook() does once WordPress
     * loaded. The hook API is the test install's own (wp-includes/plugin.php).
     */
    public function shutdown(): void
    {
        \register_shutdown_function(static fn () => \do_action('shutdown'));
        \WP_CLI::error('failure');
    }

    /** Sets a status the way wp_redirect() does through status_header(): a WP-CLI root does not report it. */
    public function status(): void
    {
        \http_response_code(500);
        if (\http_response_code() !== 500) {
            \WP_CLI::error('The status was not set.');
        }
    }

    /** Throws an Error, which WP-CLI does not catch. */
    public function error(): never
    {
        throw new \Error('a command error');
    }

    /**
     * Throws an Error with core's fatal error handler still to run, as it is once WordPress loaded: a shutdown function
     * registered after the boot, which reads the fatal error and ends in WP_CLI::error(), what WP-CLI makes of the
     * handler's wp_die(). Without the handler's own test on the output: this fixture echoes the lines of the export,
     * which a real export does not, so the stand-in of tests/fixtures/errors/export.php is the one that mirrors it.
     */
    public function fatal(): never
    {
        \register_shutdown_function(static function (): void {
            if ((\error_get_last()['type'] ?? null) === \E_ERROR) {
                \WP_CLI::error('There has been a critical error on this website.');
            }
        });

        throw new \Error('a command error');
    }

    /** Throws an Exception, which WP-CLI 3 catches and prints as its error; WP-CLI 2.12 catches WP_CLI\Iterators\Exception only. */
    public function exception(): never
    {
        throw new \RuntimeException('a command exception');
    }

    /** Raises a warning and succeeds. */
    public function warning(): void
    {
        \trigger_error('a command warning', \E_USER_WARNING);
        \WP_CLI::success('warned');
    }

    /**
     * Logs records through the package's PSR-3 logger, each body naming its index.
     *
     * ## OPTIONS
     *
     * <count>
     * : How many records.
     *
     * [--payload=<bytes>]
     * : A context value of that many bytes on each record.
     *
     * [--exception]
     * : Records a throwable after the hundredth record.
     *
     * @param list<string>          $args
     * @param array<string, string|bool> $assocArgs
     */
    public function log(array $args, array $assocArgs): void
    {
        $logger = \n5s\WpObservability\Observability::get()->getLogger();
        $payload = \str_repeat('p', (int) ($assocArgs['payload'] ?? 0));
        for ($index = 0; $index < (int) $args[0]; ++$index) {
            if ($index === 100 && isset($assocArgs['exception'])) {
                \n5s\WpObservability\Observability::get()->recordException(new \RuntimeException('recorded'));
            }
            $logger->info('record ' . $index, $payload === '' ? [] : ['payload' => $payload]);
        }
        \WP_CLI::success('logged');
    }

    /**
     * Applies the filter wp_start_object_cache() applies without an object-cache.php, prints whether SAVEQUERIES is
     * then defined and its value, then logs queries as wpdb::log_query() does, one table each.
     * The hook API is the test install's own (wp-includes/plugin.php).
     *
     * ## OPTIONS
     *
     * <count>
     * : How many queries.
     *
     * @param list<string> $args
     */
    public function query(array $args): void
    {
        \apply_filters('enable_loading_object_cache_dropin', false);
        echo \json_encode(['pid' => \getmypid(), 'event' => 'savequeries', 'defined' => \defined('SAVEQUERIES'), 'value' => \defined('SAVEQUERIES') ? \constant('SAVEQUERIES') : null]), "\n";
        for ($index = 0; $index < (int) $args[0]; ++$index) {
            // log_query_custom_data's arguments: the custom data, the query, its duration, the caller, its start.
            \apply_filters('log_query_custom_data', [], 'SELECT ID FROM wpobs_' . $index, 0.001, 'caller', \microtime(true));
        }
        \WP_CLI::success('queried');
    }

    /**
     * Records metrics of the site's own: a counter through the meter of Observability::getMeter(), or through the
     * wp_observability/counter action with --action, then a histogram. The hook API is the test install's own.
     *
     * ## OPTIONS
     *
     * <amount>
     * : What the counter adds.
     *
     * [--action]
     * : Through the action instead of the meter.
     *
     * @param list<string>               $args
     * @param array<string, string|bool> $assocArgs
     */
    public function count(array $args, array $assocArgs): void
    {
        if (isset($assocArgs['action'])) {
            \do_action('wp_observability/counter', 'posts.imported', (int) $args[0], ['source' => 'csv']);
        } else {
            \n5s\WpObservability\Observability::get()->getMeter()->createCounter('posts.imported')->add((int) $args[0], ['source' => 'csv']);
        }
        \n5s\WpObservability\Observability::get()->getMeter()->createHistogram('import.duration', 's', null, [1, 10])->record(2.5);
        \WP_CLI::success('counted');
    }

    /** Launches `wpobs-test ok` in a child process, WP_CLI::runcommand()'s default. */
    public function spawn(): void
    {
        \WP_CLI::runcommand('wpobs-test ok');
    }
}

\WP_CLI::add_command('wpobs-test', WpObsTestCommand::class, ['when' => 'after_wp_config_load']);

/**
 * Loads WordPress from its own callback, as `wp eval` and `wp eval-file` do, so the package boots inside the
 * running command; then runs another command in process and prints a line once it returned. Not a wpobs-test
 * subcommand: load_wordpress() early-invokes the after_wp_config_load command the arguments start with
 * (wpobs-test), which would run it a second time. Its WordPress is the two stubs next to wp-config.php.
 */
\WP_CLI::add_command(
    'wpobs-late',
    static function (): void {
        \WP_CLI::get_runner()->load_wordpress();
        \WP_CLI::runcommand('wpobs-test ok', ['launch' => false]);
        echo \json_encode(['pid' => \getmypid(), 'event' => 'runcommand', 'command' => 'wpobs-test ok']), "\n";
    },
    ['when' => 'before_wp_load'],
);

/**
 * `wp eval` with a handler of its own: registers an error handler that calls the one it replaced, loads WordPress, so
 * that the package boots inside the running command, prints the class of the error handler on top, then raises a
 * warning.
 */
\WP_CLI::add_command(
    'wpobs-eval',
    static function (): void {
        $GLOBALS['wpobs_previous'] = \set_error_handler(static function (int $level, string $message, string $file = '', int $line = 0): bool {
            echo \json_encode(['pid' => \getmypid(), 'event' => 'handler', 'message' => $message]), "\n";
            $previous = $GLOBALS['wpobs_previous'];

            return \is_callable($previous) && $previous($level, $message, $file, $line) !== false;
        });
        \WP_CLI::get_runner()->load_wordpress();
        $top = \set_error_handler(static fn (): bool => false);
        \restore_error_handler();
        echo \json_encode(['pid' => \getmypid(), 'event' => 'top', 'class' => $top instanceof \Closure ? (new \ReflectionFunction($top))->getClosureScopeClass()?->getName() : null]), "\n";
        \trigger_error('a warning in eval', \E_USER_WARNING);
    },
    ['when' => 'before_wp_load'],
);
