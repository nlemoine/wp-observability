<?php

/**
 * What register_block_type_from_metadata() (wp-includes/blocks.php) builds for a block.json "render" file: a closure
 * declared in a file named wp-includes/blocks.php that binds the render file as $template_path. Returns a function
 * building one, so the file declares nothing and can be required from several paths.
 */

declare(strict_types=1);

return static fn (mixed $template_path): \Closure => static function () use ($template_path): string {
    \ob_start();
    if (\is_string($template_path)) {
        require $template_path;
    }

    return (string) \ob_get_clean();
};
