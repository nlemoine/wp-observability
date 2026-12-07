<?php

declare(strict_types=1);

namespace n5s\WpObservability\ServerTiming;

final class ServerTimingUsesWordPress
{
    public function run(): void
    {
        \get_option('home');
        global $wp_query;
        $x = $GLOBALS['wp'];
        new \WP_Query();
        $option = \get_option(...);
        $instance = \WP_Post::get_instance(...);
        \WP_Post::get_instance(1);
        $class = \WP_Query::class;
        $isQuery = $x instanceof \WP_Query;
        $block = \WP_Block_Supports::$block_to_render;
    }
}
