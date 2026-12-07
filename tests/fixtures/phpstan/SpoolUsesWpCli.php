<?php

declare(strict_types=1);

namespace n5s\WpObservability\Spool;

final class SpoolUsesWpCli
{
    public function run(): void
    {
        \WP_CLI::log('x');
        \WP_CLI\Utils\get_flag_value([], 'x');
        $class = \WP_CLI::class;
        \cli\line('x');
        $text = \cli\Colors::colorize('x');
    }
}
