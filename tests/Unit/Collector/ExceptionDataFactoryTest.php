<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Collector;

use n5s\WpObservability\Collector\BacktraceFactory;
use n5s\WpObservability\Collector\ExceptionDataFactory;
use n5s\WpObservability\Component\Frame;
use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Tests\Support\SensitiveAttributes;
use n5s\WpObservability\Trace\ExceptionData;
use n5s\WpObservability\Trace\ExceptionMessageSanitizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Runs with and without WordPress loaded: the files the frames name lie outside the install, so every path is
 * absolute. The frames of an error are written as the probe of the frame convention printed them (PHP 8.3 to 8.5).
 */
final class ExceptionDataFactoryTest extends TestCase
{
    private const string FILE = '/srv/app/src/Checkout.php';

    private function factory(bool $messages = true): ExceptionDataFactory
    {
        return new ExceptionDataFactory(new BacktraceFactory(), new ExceptionMessageSanitizer($messages));
    }

    /** Throws from $depth calls down, each given the secret, which the message never holds. */
    private function raise(string $secret, int $depth): never
    {
        if ($depth > 0) {
            $this->raise($secret, $depth - 1);
        }

        throw new \RuntimeException('Payment refused');
    }

    private function caught(string $secret, int $depth): \Throwable
    {
        try {
            $this->raise($secret, $depth);
        } catch (\Throwable $throwable) {
            return $throwable;
        }
    }

    /** The depth of a chain: the data itself, then each previous one. */
    private function depth(ExceptionData $data): int
    {
        $depth = 1;
        while ($data->previous instanceof ExceptionData) {
            $data = $data->previous;
            ++$depth;
        }

        return $depth;
    }

    /** @return iterable<string, array{\Closure(): \Throwable, string}> */
    public static function throwables(): iterable
    {
        yield 'a class of PHP' => [static fn (): \Throwable => new \RuntimeException('boom'), 'RuntimeException'];
        yield 'a namespaced class' => [static fn (): \Throwable => new InvalidArgumentException('boom'), InvalidArgumentException::class];
        yield 'an Error' => [static fn (): \Throwable => new \TypeError('boom'), 'TypeError'];
        yield 'an anonymous class' => [self::anonymous(...), 'RuntimeException@anonymous'];
    }

    /** A closure would hold the anonymous class: phpcbf breaks one returned from an arrow function. */
    private static function anonymous(): \Throwable
    {
        return new class ('boom') extends \RuntimeException {
        };
    }

    /** @param \Closure(): \Throwable $throwable */
    #[Test]
    #[DataProvider('throwables')]
    public function theTypeOfAThrowableIsItsClass(\Closure $throwable, string $type): void
    {
        $this->assertSame($type, $this->factory()->createFromThrowable($throwable(), 0)->type);
    }

    #[Test]
    public function theFirstFrameOfAThrowableIsWhereItWasThrownThenItsTraceOutwards(): void
    {
        $line = __LINE__ + 1;
        $throwable = $this->caught('x', 1);

        $frames = $this->factory()->createFromThrowable($throwable, 16)->frames;

        $file = \str_replace('\\', '/', __FILE__);
        $this->assertEquals([
            // Thrown in raise(), called by raise() itself, called by caught(), called by this test.
            new Frame('raise', $file, 38, self::class, '->'),
            new Frame('raise', $file, 35, self::class, '->'),
            new Frame('caught', $file, 44, self::class, '->'),
            new Frame(__FUNCTION__, $file, $line, self::class, '->'),
        ], \array_slice($frames, 0, 4));
        // How deep PHPUnit's own stack is depends on how it was started (a suite, files, Infection's subsets).
        $this->assertGreaterThan(4, \count($frames), 'PHPUnit\'s own frames follow');
        $this->assertLessThanOrEqual(16, \count($frames), 'up to the limit');
    }

    #[Test]
    public function theFramesOfAThrowableAreCutAtTheLimitAndNoneForZero(): void
    {
        $throwable = $this->caught('x', 60);
        $factory = $this->factory();

        $this->assertCount(16, $factory->createFromThrowable($throwable, 16)->frames);
        $this->assertCount(50, $factory->createFromThrowable($throwable, 50)->frames);
        $this->assertSame([], $factory->createFromThrowable($throwable, 0)->frames);
        $this->assertSame([], $factory->createFromThrowable($throwable, -1)->frames);
        $last = $factory->createFromThrowable($throwable, 2)->frames[1];
        $this->assertSame(['raise', 35], [$last->function, $last->line], 'the last frame kept still names its function');
    }

    #[Test]
    public function noArgumentOfAFrameIsRead(): void
    {
        // A production php.ini keeps the arguments out of every trace: the test would then prove nothing.
        $ignored = \ini_set('zend.exception_ignore_args', '0'); // phpcs:ignore WordPress.PHP.IniSet.Risky -- restored below.
        try {
            $throwable = $this->caught(SensitiveAttributes::SECRET, 3);
        } finally {
            \ini_set('zend.exception_ignore_args', (string) $ignored); // phpcs:ignore WordPress.PHP.IniSet.Risky -- restores the setting.
        }
        $this->assertStringContainsString(SensitiveAttributes::SECRET, \serialize(\array_column($throwable->getTrace(), 'args')), 'the trace holds it');

        $data = $this->factory()->createFromThrowable($throwable, 50);

        $this->assertStringNotContainsString(SensitiveAttributes::SECRET, \serialize($data));
    }

    #[Test]
    public function thePreviousThrowablesAreKeptTenDeepAtMostEachWithItsFrames(): void
    {
        $throwable = null;
        for ($index = 11; $index >= 1; --$index) {
            $throwable = new \RuntimeException('level ' . $index, 0, $throwable);
        }
        $this->assertInstanceOf(\Throwable::class, $throwable);

        $data = $this->factory()->createFromThrowable($throwable, 2);

        $this->assertSame(ExceptionDataFactory::MAX_DEPTH, $this->depth($data));
        $this->assertSame(10, ExceptionDataFactory::MAX_DEPTH);
        $innermost = $data;
        while ($innermost->previous instanceof ExceptionData) {
            $innermost = $innermost->previous;
            $this->assertCount(2, $innermost->frames);
        }
        $this->assertSame(['level 1', 'level 10'], [$data->message, $innermost->message]);
        $this->assertSame(1, $this->depth($this->factory()->createFromThrowable(new \RuntimeException('alone'), 0)));
        $this->assertSame(10, $this->depth($this->factory()->createFromThrowable($throwable->getPrevious() ?? $throwable, 0)), 'ten given, ten kept');
    }

    #[Test]
    public function theMessageOfAThrowableGoesThroughTheMessageRule(): void
    {
        $throwable = new \RuntimeException('cURL error 28 for https://user:hunter2@api.example.com/v1/charge?token=hunter2', 0, new \LogicException('<b>inner</b>'));

        $data = $this->factory()->createFromThrowable($throwable, 0);

        $this->assertSame('cURL error 28 for https://api.example.com/v1/charge', $data->message);
        $this->assertSame('inner', $data->previous?->message);
    }

    #[Test]
    public function messagesOffLeaveTheTypeAndTheLocation(): void
    {
        $throwable = new \RuntimeException('Payment refused for john.doe@example.com', 0, new \LogicException('inner'));

        $data = $this->factory(false)->createFromThrowable($throwable, 1);

        $this->assertSame(['RuntimeException', ''], [$data->type, $data->message]);
        $this->assertSame('', $data->previous?->message);
        $this->assertSame(\str_replace('\\', '/', __FILE__), $data->frames[0]->file);
    }

    /** @return iterable<string, array{int, string}> */
    public static function levels(): iterable
    {
        yield 'E_ERROR' => [\E_ERROR, 'E_ERROR'];
        yield 'E_WARNING' => [\E_WARNING, 'E_WARNING'];
        yield 'E_PARSE' => [\E_PARSE, 'E_PARSE'];
        yield 'E_NOTICE' => [\E_NOTICE, 'E_NOTICE'];
        yield 'E_CORE_ERROR' => [\E_CORE_ERROR, 'E_CORE_ERROR'];
        yield 'E_CORE_WARNING' => [\E_CORE_WARNING, 'E_CORE_WARNING'];
        yield 'E_COMPILE_ERROR' => [\E_COMPILE_ERROR, 'E_COMPILE_ERROR'];
        yield 'E_COMPILE_WARNING' => [\E_COMPILE_WARNING, 'E_COMPILE_WARNING'];
        yield 'E_USER_ERROR' => [\E_USER_ERROR, 'E_USER_ERROR'];
        yield 'E_USER_WARNING' => [\E_USER_WARNING, 'E_USER_WARNING'];
        yield 'E_USER_NOTICE' => [\E_USER_NOTICE, 'E_USER_NOTICE'];
        // The constant is deprecated since PHP 8.4: its value.
        yield 'E_STRICT' => [2048, 'E_STRICT'];
        yield 'E_RECOVERABLE_ERROR' => [\E_RECOVERABLE_ERROR, 'E_RECOVERABLE_ERROR'];
        yield 'E_DEPRECATED' => [\E_DEPRECATED, 'E_DEPRECATED'];
        yield 'E_USER_DEPRECATED' => [\E_USER_DEPRECATED, 'E_USER_DEPRECATED'];
        yield 'an unknown level' => [3, 'E_UNKNOWN'];
        yield 'E_ALL' => [\E_ALL, 'E_UNKNOWN'];
    }

    #[Test]
    #[DataProvider('levels')]
    public function theTypeOfAnErrorIsTheNameOfItsLevelsConstant(int $level, string $type): void
    {
        $this->assertSame($type, $this->factory()->createFromError($level, 'boom', self::FILE, 1, [], 0)->type);
    }

    /**
     * The handler's frame, then $outer: what debug_backtrace() lists in the package's handler.
     *
     * @param array{file?: string, line?: int} $location the handler frame's location: the error's for an error raised
     *                                                   in code, none inside an internal function
     * @param list<array{function: string, class?: string, type?: string, file?: string, line?: int}> $outer
     * @return list<array{function: string, class?: string, type?: string, file?: string, line?: int}>
     */
    private function handled(array $location, array $outer): array
    {
        return [
            // The listener the collector added, reached through Rescue and the handler's closure.
            ['function' => '{closure}', 'class' => 'n5s\WpObservability\Collector\ErrorCollector', 'type' => '->', 'file' => '/srv/app/vendor/n5s/wp-observability/src/Rescue.php', 'line' => 53],
            ['function' => '{closure}', 'class' => 'n5s\WpObservability\Rescue', 'type' => '->', 'file' => '/srv/app/vendor/n5s/wp-observability/src/ErrorHandler/ErrorHandler.php', 'line' => 90],
            ['function' => '{closure}', 'class' => 'n5s\WpObservability\ErrorHandler\ErrorHandler', 'type' => '->', ...$location],
            ...$outer,
        ];
    }

    #[Test]
    public function anErrorRaisedInCodeStartsWhereItWasRaisedInTheFunctionItWasRaisedIn(): void
    {
        $frames = $this->handled(['file' => self::FILE, 'line' => 5], [
            ['function' => 'App\f', 'file' => self::FILE, 'line' => 7],
        ]);

        $this->assertEquals([
            new Frame('App\f', self::FILE, 5),
            new Frame(null, self::FILE, 7),
        ], $this->factory()->createFromError(\E_WARNING, 'Undefined array key "x"', self::FILE, 5, $frames, 16)->frames);
    }

    #[Test]
    public function anErrorRaisedInsideAnInternalFunctionStartsAtItsCall(): void
    {
        $frames = $this->handled([], [
            ['function' => 'file_get_contents', 'file' => self::FILE, 'line' => 6],
            ['function' => 'App\g', 'file' => self::FILE, 'line' => 8],
        ]);

        // PHP's own layout for the same error thrown: "#0 Checkout.php(6): file_get_contents()", "#1 Checkout.php(8): App\g()".
        $this->assertEquals([
            new Frame('file_get_contents', self::FILE, 6),
            new Frame('App\g', self::FILE, 6),
            new Frame(null, self::FILE, 8),
        ], $this->factory()->createFromError(\E_WARNING, 'file_get_contents(/nope): Failed to open stream', self::FILE, 6, $frames, 16)->frames);
    }

    #[Test]
    public function thePackagesLeadingFramesAreCutAndTheHookDispatchKept(): void
    {
        $plugin = '/srv/www/wp-content/plugins/shop/shop.php';
        $frames = $this->handled(['file' => $plugin, 'line' => 20], [
            ['function' => 'shop_render', 'file' => '/srv/www/wp-includes/class-wp-hook.php', 'line' => 324],
            ['function' => 'apply_filters', 'class' => 'WP_Hook', 'type' => '->', 'file' => '/srv/www/wp-includes/plugin.php', 'line' => 205],
            // A frame of the package further out is kept: only the leading ones are the handler's.
            ['function' => 'apply_filters', 'file' => '/srv/app/vendor/n5s/wp-hook-kit/src/Hooks.php', 'line' => 40],
            ['function' => 'run', 'class' => 'n5s\WpHookKit\Hooks', 'type' => '->', 'file' => '/srv/www/index.php', 'line' => 3],
        ]);

        $this->assertEquals([
            new Frame('shop_render', $plugin, 20),
            new Frame('apply_filters', '/srv/www/wp-includes/class-wp-hook.php', 324, 'WP_Hook', '->'),
            new Frame('apply_filters', '/srv/www/wp-includes/plugin.php', 205),
            new Frame('run', '/srv/app/vendor/n5s/wp-hook-kit/src/Hooks.php', 40, 'n5s\WpHookKit\Hooks', '->'),
            new Frame(null, '/srv/www/index.php', 3),
        ], $this->factory()->createFromError(\E_NOTICE, 'boom', $plugin, 20, $frames, 16)->frames);
    }

    #[Test]
    public function framesWithoutThePackageAreKeptWhole(): void
    {
        $frames = [
            ['function' => 'App\f', 'file' => self::FILE, 'line' => 7],
            ['function' => 'App\main', 'file' => self::FILE, 'line' => 9],
        ];

        $this->assertEquals([
            new Frame('App\f', self::FILE, 5),
            new Frame('App\main', self::FILE, 7),
            new Frame(null, self::FILE, 9),
        ], $this->factory()->createFromError(\E_WARNING, 'boom', self::FILE, 5, $frames, 16)->frames);
        $this->assertEquals([new Frame(null, self::FILE, 5)], $this->factory()->createFromError(\E_WARNING, 'boom', self::FILE, 5, [], 16)->frames, 'no frame: the location alone');
        $this->assertEquals([new Frame(null, self::FILE, 5)], $this->factory()->createFromError(\E_WARNING, 'boom', self::FILE, 5, $this->handled([], []), 16)->frames, 'only the package\'s');
    }

    #[Test]
    public function theFramesOfAnErrorAreCutAtTheLimitAndReadForTheFiveKeysOnly(): void
    {
        $outer = [];
        for ($line = 1; $line <= 60; ++$line) {
            $outer[] = ['function' => 'App\level' . $line, 'file' => self::FILE, 'line' => $line, 'args' => [SensitiveAttributes::SECRET], 'object' => new \ArrayObject()];
        }
        $factory = $this->factory();

        $sixteen = $factory->createFromError(\E_WARNING, 'boom', self::FILE, 100, $this->handled([], $outer), 16)->frames;

        $this->assertCount(16, $sixteen);
        // The location, then the calls of level1 to level15: the one on line 15 was made inside level16.
        $this->assertSame(['App\level16', 15], [$sixteen[15]->function, $sixteen[15]->line]);
        $this->assertCount(50, $factory->createFromError(\E_WARNING, 'boom', self::FILE, 100, $outer, 50)->frames);
        $this->assertSame([], $factory->createFromError(\E_WARNING, 'boom', self::FILE, 100, $outer, 0)->frames);
        $this->assertStringNotContainsString(SensitiveAttributes::SECRET, \serialize($sixteen));
    }

    #[Test]
    public function theMessageOfAnErrorGoesThroughTheMessageRule(): void
    {
        $this->assertSame('file_get_contents(https://api.example.com/v1/items): Failed to open stream', $this->factory()->createFromError(\E_WARNING, 'file_get_contents(https://u:hunter2@api.example.com/v1/items?k=hunter2): Failed to open stream', self::FILE, 1, [], 0)->message);
        $this->assertSame('', $this->factory(false)->createFromError(\E_WARNING, 'Undefined array key "billing_email"', self::FILE, 1, [], 0)->message);
    }

    /** @return iterable<string, array{int, string}> */
    public static function fatalLevels(): iterable
    {
        yield 'E_ERROR' => [\E_ERROR, 'E_ERROR'];
        yield 'E_PARSE' => [\E_PARSE, 'E_PARSE'];
        yield 'E_CORE_ERROR' => [\E_CORE_ERROR, 'E_CORE_ERROR'];
        yield 'E_COMPILE_ERROR' => [\E_COMPILE_ERROR, 'E_COMPILE_ERROR'];
    }

    #[Test]
    #[DataProvider('fatalLevels')]
    public function aFatalErrorReadAtShutdownHasItsLevelAndOneFrame(int $level, string $type): void
    {
        $data = $this->factory()->createFromLastError(['type' => $level, 'message' => 'Allowed memory size of 134217728 bytes exhausted (tried to allocate 20480 bytes)', 'file' => self::FILE, 'line' => 14], 50);

        $this->assertSame($type, $data->type);
        $this->assertSame('Allowed memory size of 134217728 bytes exhausted (tried to allocate 20480 bytes)', $data->message);
        // PHP 8.3 and 8.4: the location alone.
        $this->assertEquals([new Frame(null, self::FILE, 14)], $data->frames);
    }

    /** @return iterable<string, array{string, string, string}> PHP's text, the type, the message */
    public static function uncaughtTexts(): iterable
    {
        yield 'with a trace' => [
            "Uncaught RuntimeException: boom in /srv/app/src/Checkout.php:16\nStack trace:\n#0 /srv/app/src/Checkout.php(16): App\\t('hunter2')\n#1 {main}\n  thrown",
            'RuntimeException',
            'Uncaught RuntimeException: boom in /srv/app/src/Checkout.php:16',
        ];
        yield 'without a trace' => ['Uncaught RuntimeException: boom in /srv/app/src/Checkout.php:16', 'RuntimeException', 'Uncaught RuntimeException: boom in /srv/app/src/Checkout.php:16'];
        yield 'a namespaced class' => ["Uncaught App\\Checkout\\PaymentException: refused in /srv/app/src/Checkout.php:16\nStack trace:\n#0 {main}\n  thrown", 'App\Checkout\PaymentException', 'Uncaught App\Checkout\PaymentException: refused in /srv/app/src/Checkout.php:16'];
        yield 'an Error' => ["Uncaught Error: Call to undefined function wpobs_missing() in /srv/app/src/Checkout.php:3\nStack trace:\n#0 {main}\n  thrown", 'Error', 'Uncaught Error: Call to undefined function wpobs_missing() in /srv/app/src/Checkout.php:3'];
        yield 'no message' => ["Uncaught Exception in /srv/app/src/Checkout.php:4\nStack trace:\n#0 {main}\n  thrown", 'Exception', 'Uncaught Exception in /srv/app/src/Checkout.php:4'];
        yield 'an anonymous class' => ["Uncaught RuntimeException@anonymous\0/srv/app/src/Checkout.php:5\$0: boom in /srv/app/src/Checkout.php:5\nStack trace:\n#0 {main}\n  thrown", 'RuntimeException@anonymous', 'Uncaught RuntimeException@anonymous/srv/app/src/Checkout.php:5$0: boom in /srv/app/src/Checkout.php:5'];
        // PHP writes the innermost throwable of a chain first: its class and its message go together.
        yield 'a chain' => ["Uncaught RuntimeException: inner in /x.php:3\nStack trace:\n#0 {main}\n\nNext LogicException: outer in /x.php:3\nStack trace:\n#0 {main}\n  thrown", 'RuntimeException', 'Uncaught RuntimeException: inner in /x.php:3'];
        yield 'a text that does not parse' => ['Uncaught 42 is no class', 'E_ERROR', 'Uncaught 42 is no class'];
        yield 'a class name cut short' => ['Uncaught App\\', 'E_ERROR', 'Uncaught App\\'];
        yield 'not at the start' => ['PHP Uncaught RuntimeException: boom', 'E_ERROR', 'PHP Uncaught RuntimeException: boom'];
    }

    #[Test]
    #[DataProvider('uncaughtTexts')]
    public function anUncaughtThrowableReadAtShutdownIsTypedByTheClassPhpNames(string $text, string $type, string $message): void
    {
        $data = $this->factory()->createFromLastError(['type' => \E_ERROR, 'message' => $text, 'file' => self::FILE, 'line' => 16], 1);

        $this->assertSame([$type, $message], [$data->type, $data->message]);
    }

    #[Test]
    public function theTraceOfAFatalErrorOnPhp85IsReadWithoutItsArguments(): void
    {
        // error_get_last() under fatal_error_backtraces: out of memory inside str_repeat(), called by App\deep().
        $error = [
            'type' => \E_ERROR,
            'message' => 'Allowed memory size of 4194304 bytes exhausted (tried to allocate 102400 bytes)',
            'file' => self::FILE,
            'line' => 14,
            'trace' => [
                ['file' => self::FILE, 'line' => 14, 'function' => 'str_repeat', 'args' => ['y', 100000]],
                ['file' => self::FILE, 'line' => 15, 'function' => 'App\deep', 'args' => [SensitiveAttributes::SECRET]],
                'not a frame',
            ],
        ];

        $data = $this->factory()->createFromLastError($error, 50);

        $this->assertEquals([
            new Frame('str_repeat', self::FILE, 14),
            new Frame('App\deep', self::FILE, 14),
            new Frame(null, self::FILE, 15),
        ], $data->frames);
        $this->assertStringNotContainsString(SensitiveAttributes::SECRET, \serialize($data));
        $this->assertEquals([new Frame('str_repeat', self::FILE, 14)], $this->factory()->createFromLastError($error, 1)->frames);
        $this->assertSame([], $this->factory()->createFromLastError($error, 0)->frames);
    }

    #[Test]
    public function aFrameWithKeysOfTheWrongTypeKeepsOnlyWhatItCanRead(): void
    {
        $error = [
            'type' => \E_ERROR,
            'message' => 'boom',
            'file' => self::FILE,
            'line' => 14,
            'trace' => [
                ['file' => 42, 'line' => '15', 'function' => ['App\deep'], 'class' => null, 'type' => 1],
                ['file' => self::FILE, 'line' => 16, 'function' => 'App\main', 'class' => 'App\Kernel', 'type' => '::'],
            ],
        ];

        $this->assertEquals([
            new Frame(null, self::FILE, 14),
            new Frame('App\main', '', null, 'App\Kernel', '::'),
            new Frame(null, self::FILE, 16),
        ], $this->factory()->createFromLastError($error, 50)->frames);
    }

    #[Test]
    public function messagesOffLeaveTheTypeOfAnUncaughtText(): void
    {
        $data = $this->factory(false)->createFromLastError(['type' => \E_ERROR, 'message' => 'Uncaught App\PaymentException: refused for john.doe@example.com in /x.php:3', 'file' => self::FILE, 'line' => 3], 1);

        $this->assertSame(['App\PaymentException', ''], [$data->type, $data->message]);
    }
}
