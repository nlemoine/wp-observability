<?php

/**
 * Minimal WP_REST_Request, WP_HTTP_Response, WP_REST_Response, WP_Error, WP_Post, WP_Query, WP_Term, WP_Block_Type and WP_Block for the
 * unit suite, which runs without WordPress: only the surface RestCollector, HttpCollector, ThemeCollector and
 * BlockCollector touch, and the public properties of a WP_Error that json_encode() writes. Under the Mantle bootstrap wp-settings.php loads the real classes before any test runs and the
 * guards keep these out. Required by the tests that need them, never autoloaded: the Composer autoloader runs before
 * WordPress in both modes and would declare the stubs first.
 */

declare(strict_types=1);

if (!\class_exists(\WP_REST_Request::class)) {
    class WP_REST_Request
    {
        /** @var array<string, mixed> the matched handler, set by WP_REST_Server::match_request_to_handler() */
        private array $attributes = [];

        public function __construct(private string $method = '', private string $route = '')
        {
        }

        public function get_method(): string
        {
            return $this->method;
        }

        public function get_route(): string
        {
            return $this->route;
        }

        /** @return array<string, mixed> */
        public function get_attributes(): array
        {
            return $this->attributes;
        }

        /** @param array<string, mixed> $attributes */
        public function set_attributes(array $attributes): void
        {
            $this->attributes = $attributes;
        }
    }
}

if (!\class_exists(\WP_HTTP_Response::class)) {
    class WP_HTTP_Response
    {
        /** Core's default and its constructor's. */
        private int $status = 200;

        public function set_status(int $code): void
        {
            $this->status = $code;
        }

        public function get_status(): int
        {
            return $this->status;
        }
    }
}

if (!\class_exists(\WP_REST_Response::class)) {
    class WP_REST_Response extends WP_HTTP_Response
    {
        private string $matchedRoute = '';

        public function set_matched_route(string $route): void
        {
            $this->matchedRoute = $route;
        }

        public function get_matched_route(): string
        {
            return $this->matchedRoute;
        }
    }
}

if (!\class_exists(\WP_Error::class)) {
    class WP_Error
    {
        /** @var array<int|string, list<mixed>> core's public messages by code, which json_encode() writes; core stores any value */
        public array $errors = [];

        /** @var array<int|string, mixed> core's public data by code */
        public array $error_data = [];

        /** Filled as core's constructor and add() fill them: one message and, when not empty, the data of the code. */
        public function __construct(private int|string $code = '', private mixed $message = '', mixed $data = '')
        {
            if ($code === '' || $code === 0) {
                return;
            }
            $this->errors[$code][] = $message;
            if ($data !== '' && $data !== null && $data !== []) {
                $this->error_data[$code] = $data;
            }
        }

        /** Core's add(): another code, or another message of a code; the first code and message stay the error's. */
        public function add(int|string $code, mixed $message, mixed $data = ''): void
        {
            if ($this->code === '' || $this->code === 0) {
                $this->code = $code;
                $this->message = $message;
            }
            $this->errors[$code][] = $message;
            if ($data !== '' && $data !== null && $data !== []) {
                $this->error_data[$code] = $data;
            }
        }

        public function get_error_code(): int|string
        {
            return $this->code;
        }

        /** What the error was built with, as core returns it: a string, or anything a caller gave. */
        public function get_error_message(): mixed
        {
            return $this->message;
        }
    }
}

if (!\class_exists(\WP_Post::class)) {
    final class WP_Post
    {
        /** Untyped in WordPress: a post built by hand may carry anything. */
        public mixed $ID = 0;

        public mixed $post_type = 'post';

        /** WordPress's constructor: copies the fields of a row. */
        public function __construct(object $post)
        {
            foreach (\get_object_vars($post) as $key => $value) {
                $this->{$key} = $value;
            }
        }
    }
}

if (!\class_exists(\WP_Query::class)) {
    class WP_Query
    {
        /** Untyped in WordPress: a plugin may leave anything there. */
        public mixed $post_count = 0;

        /** WordPress's test: the query is the main one when it is $wp_the_query. Untyped in WordPress, as here. */
        public function is_main_query(): mixed
        {
            return ($GLOBALS['wp_the_query'] ?? null) === $this;
        }
    }
}

if (!\class_exists(\WP_Term::class)) {
    final class WP_Term
    {
        /** Untyped in WordPress: a term built by hand may carry anything. */
        public mixed $term_id = 0;

        /** WordPress's constructor: copies the fields of a row. */
        public function __construct(object $term)
        {
            foreach (\get_object_vars($term) as $key => $value) {
                $this->{$key} = $value;
            }
        }
    }
}

if (!\class_exists(\WP_Block_Type::class)) {
    class WP_Block_Type
    {
        /** Untyped in WordPress: a plugin may leave anything there. */
        public $name;

        /** @var callable|null */
        public $render_callback = null;

        /** WordPress's constructor: the name, then the type's settings, the render callback among them. */
        public function __construct(string $block_type, array $args = [])
        {
            $this->name = $block_type;
            $this->render_callback = $args['render_callback'] ?? null;
        }

        /** WordPress's test: a type is dynamic when its render callback is callable. */
        public function is_dynamic(): bool
        {
            return \is_callable($this->render_callback);
        }
    }
}

if (!\class_exists(\WP_Block::class)) {
    /** Only the properties BlockCollector reads; untyped in WordPress, as here. Built without its constructor. */
    class WP_Block
    {
        public $parsed_block;

        public $name;

        public $block_type;
    }
}

if (!\class_exists(\WP_Hook::class)) {
    /** The surface the marker tests and the fake registry touch: WP_Hook::$callbacks and the methods reading it. */
    final class WP_Hook
    {
        /** @var array<int, list<array{function: mixed, accepted_args: int}>> */
        public array $callbacks = [];

        public function add_filter(string $hook_name, mixed $callback, int $priority, int $accepted_args): void
        {
            $this->callbacks[$priority][] = ['function' => $callback, 'accepted_args' => $accepted_args];
            \ksort($this->callbacks, \SORT_NUMERIC);
        }

        public function has_filter(string $hook_name = '', mixed $callback = false): bool|int
        {
            if ($callback === false) {
                return $this->has_filters();
            }
            foreach ($this->callbacks as $priority => $callbacks) {
                foreach ($callbacks as $registered) {
                    if ($registered['function'] === $callback) {
                        return $priority;
                    }
                }
            }

            return false;
        }

        public function has_filters(): bool
        {
            foreach ($this->callbacks as $callbacks) {
                if ($callbacks !== []) {
                    return true;
                }
            }

            return false;
        }
    }
}

if (!\class_exists(\WP_Textdomain_Registry::class)) {
    /** Only its type: the bootstrap marker records an add whose callback object is one. */
    class WP_Textdomain_Registry
    {
        public function invalidate_mo_files_cache(): void
        {
        }
    }
}
