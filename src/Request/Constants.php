<?php

declare(strict_types=1);

namespace n5s\WpObservability\Request;

/**
 * The WordPress constants that decide a request context before any hook fires. `alternateCron` does not
 * decide a context: under `ALTERNATE_WP_CRON` the events run inside any GET request whose context is
 * correctable (template, admin, REST, login), which `CronCollector` corrects to `cron` when an event starts
 * once wp-cron.php has defined `DOING_CRON`. `environmentType` is `WP_ENVIRONMENT_TYPE` when it is a string, as it
 * was defined: which values count is the resource's rule.
 */
final readonly class Constants
{
    public function __construct(
        public bool $admin = false,
        public bool $doingAjax = false,
        public bool $doingCron = false,
        public bool $cli = false,
        public bool $xmlrpc = false,
        public bool $alternateCron = false,
        public ?string $environmentType = null,
    ) {
    }

    /**
     * The constants as they are defined now, read through the two readers: a seam for the tests, where a constant
     * defined in the process would stay for every later test. The names are SqlCollector's.
     *
     * @param ?callable(string): bool $defined defaults to defined()
     * @param ?callable(string): mixed $constant defaults to constant(), read only for a defined constant
     */
    public static function createFromDefined(?callable $defined = null, ?callable $constant = null): self
    {
        $defined = $defined === null ? \defined(...) : $defined(...);
        $constant = $constant === null ? \constant(...) : $constant(...);
        $read = static fn (string $name): mixed => $defined($name) ? $constant($name) : null;
        $environmentType = $read('WP_ENVIRONMENT_TYPE');

        return new self(
            admin: (bool) $read('WP_ADMIN'),
            doingAjax: (bool) $read('DOING_AJAX'),
            doingCron: (bool) $read('DOING_CRON'),
            cli: (bool) $read('WP_CLI'),
            xmlrpc: (bool) $read('XMLRPC_REQUEST'),
            alternateCron: (bool) $read('ALTERNATE_WP_CRON'),
            environmentType: \is_string($environmentType) ? $environmentType : null,
        );
    }
}
