<?php

declare(strict_types=1);

namespace n5s\WpObservability\Logs;

/**
 * A WordPress subsystem whose failures that raise no PHP error the package can record as log records, one channel per
 * subsystem: the unit Bootstrap::withLogChannels() turns on, and the instrumentation scope name of its records. The
 * values are the codebase's own words for these subsystems (the db and http span types, the cron and rest request
 * contexts). After Wonolog's Channels and the channel of a Monolog logger.
 */
enum Channel: string
{
    /** A failing query, a database connection that cannot be made. */
    case Db = 'db';

    /** An outgoing call of the WordPress HTTP API in error. */
    case Http = 'http';

    /** wp_mail_failed. */
    case Mail = 'mail';

    /** WP-Cron's reschedule and unschedule errors in wp-cron.php. */
    case Cron = 'cron';

    /** A REST dispatch that answers 500 or more. */
    case Rest = 'rest';

    /** An automatic update that failed. */
    case Update = 'update';
}
