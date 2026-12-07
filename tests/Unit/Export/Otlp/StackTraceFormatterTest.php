<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Export\Otlp;

use n5s\WpObservability\Collector\BacktraceFactory;
use n5s\WpObservability\Collector\ExceptionDataFactory;
use n5s\WpObservability\Component\Frame;
use n5s\WpObservability\Export\Otlp\StackTraceFormatter;
use n5s\WpObservability\Trace\ExceptionData;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class StackTraceFormatterTest extends TestCase
{
    /**
     * The frames of a throw inside Cart::total(), called by checkout(), called from file-scope code of index.php.
     *
     * @return list<Frame>
     */
    private function frames(): array
    {
        return [
            new Frame('total', 'wp-content/plugins/shop/src/Cart.php', 42, 'Shop\\Cart', '->'),
            new Frame('checkout', 'wp-content/plugins/shop/shop.php', 12),
            new Frame(null, 'index.php', 17),
        ];
    }

    #[Test]
    public function itWritesPhpsOwnLayoutWithTheFunctionOfEachCallItsClassAndItsCallType(): void
    {
        $text = StackTraceFormatter::format(new ExceptionData('RuntimeException', 'Payment refused', $this->frames()));

        $this->assertSame(
            "RuntimeException: Payment refused in wp-content/plugins/shop/src/Cart.php:42\n"
            . "Stack trace:\n"
            . "#0 wp-content/plugins/shop/shop.php(12): Shop\\Cart->total()\n"
            . "#1 index.php(17): checkout()\n"
            . '#2 {main}',
            $text,
        );
    }

    #[Test]
    public function aStaticCallKeepsItsCallType(): void
    {
        $text = StackTraceFormatter::format(new ExceptionData('E_WARNING', 'x', [
            new Frame('boot', '/srv/a.php', 3, 'Plugin', '::'),
            new Frame(null, '/srv/b.php', 9),
        ]));

        $this->assertStringContainsString("#0 /srv/b.php(9): Plugin::boot()\n#1 {main}", $text);
    }

    #[Test]
    public function aFrameWithoutAFileIsAnInternalFunction(): void
    {
        $text = StackTraceFormatter::format(new ExceptionData('Error', 'x', [
            new Frame('{closure}', '/srv/a.php', 3),
            new Frame('array_map', '', null),
            new Frame(null, '/srv/a.php', 5),
        ]));

        $this->assertSame("Error: x in /srv/a.php:3\nStack trace:\n#0 [internal function]: {closure}()\n#1 /srv/a.php(5): array_map()\n#2 {main}", $text);
    }

    #[Test]
    public function aCallFromFileScopeCodeInTheMiddleIsItsLocationAlone(): void
    {
        // PHP would print include('…') or require_once('…'): the model keeps no function for file-scope code.
        $text = StackTraceFormatter::format(new ExceptionData('Error', 'x', [
            new Frame('run', '/srv/plugin.php', 3),
            new Frame(null, '/srv/wp-settings.php', 700),
            new Frame(null, '/srv/wp-config.php', 100),
        ]));

        $this->assertSame("Error: x in /srv/plugin.php:3\nStack trace:\n#0 /srv/wp-settings.php(700): run()\n#1 /srv/wp-config.php(100)\n#2 {main}", $text);
    }

    #[Test]
    public function aFrameWithoutALineHasLineZeroAsPhpPrintsIt(): void
    {
        $text = StackTraceFormatter::format(new ExceptionData('Error', 'x', [new Frame('f', '/srv/a.php', null), new Frame(null, '/srv/b.php', null)]));

        $this->assertSame("Error: x in /srv/a.php:0\nStack trace:\n#0 /srv/b.php(0): f()\n#1 {main}", $text);
    }

    #[Test]
    public function withoutAMessageTheHeaderIsTheTypeAndTheLocation(): void
    {
        $text = StackTraceFormatter::format(new ExceptionData('RuntimeException', '', $this->frames()));

        $this->assertStringStartsWith("RuntimeException in wp-content/plugins/shop/src/Cart.php:42\nStack trace:\n#0 ", $text);
    }

    #[Test]
    public function aFatalReadAtShutdownHasItsSingleFrame(): void
    {
        $text = StackTraceFormatter::format(new ExceptionData('E_ERROR', 'Allowed memory size exhausted', [new Frame(null, 'wp-includes/class-wpdb.php', 2350)]));

        $this->assertSame("E_ERROR: Allowed memory size exhausted in wp-includes/class-wpdb.php:2350\nStack trace:\n#0 {main}", $text);
    }

    #[Test]
    public function withoutAFrameTheHeaderHasNoLocation(): void
    {
        $this->assertSame("Error: x\nStack trace:\n#0 {main}", StackTraceFormatter::format(new ExceptionData('Error', 'x')));
    }

    #[Test]
    public function eachPreviousThrowableComesFirstAndTheOneItCausedUnderNext(): void
    {
        $inner = new ExceptionData('PDOException', 'gone', [new Frame('query', '/srv/db.php', 5), new Frame(null, '/srv/a.php', 1)]);
        $middle = new ExceptionData('LogicException', 'no row', [new Frame('find', '/srv/repo.php', 8), new Frame(null, '/srv/a.php', 2)], $inner);
        $outer = new ExceptionData('RuntimeException', 'checkout failed', [new Frame(null, '/srv/a.php', 3)], $middle);

        $this->assertSame(
            "PDOException: gone in /srv/db.php:5\nStack trace:\n#0 /srv/a.php(1): query()\n#1 {main}"
            . "\n\nNext LogicException: no row in /srv/repo.php:8\nStack trace:\n#0 /srv/a.php(2): find()\n#1 {main}"
            . "\n\nNext RuntimeException: checkout failed in /srv/a.php:3\nStack trace:\n#0 {main}",
            StackTraceFormatter::format($outer),
        );
    }

    /**
     * The layout is PHP's: a real chain, flattened by the factory with every frame, against PHP's own text once the
     * arguments are set aside and each include line reduced to its location (the model has no function for file-scope
     * code). The files lie outside any component, so their paths stay absolute, as PHP prints them.
     */
    #[Test]
    public function aRealThrowableReadsAsPhpWritesItWithoutTheArguments(): void
    {
        $throwable = $this->chained('order 42');

        $text = StackTraceFormatter::format((new ExceptionDataFactory(new BacktraceFactory()))->createFromThrowable($throwable, 1_000));

        $expected = (string) $throwable;
        $expected = (string) \preg_replace('~^(#\d+ .+?: .+?)(\((?:[^()]++|(?2))*\))$~m', '$1()', $expected);
        $expected = (string) \preg_replace('~^(#\d+ \S+\(\d+\)): (?:include|include_once|require|require_once)\(\)$~m', '$1', $expected);
        $this->assertSame($expected, $text);
        $this->assertStringNotContainsString('order 42', $text, 'no argument');
    }

    private function chained(string $secret): \Throwable
    {
        try {
            \array_map($this->checkout(...), [$secret]);
        } catch (\Throwable $throwable) {
            return $throwable;
        }
    }

    private function checkout(string $secret): never
    {
        try {
            $this->refuse();
        } catch (\LogicException $exception) {
            throw new \RuntimeException('Checkout failed', 0, $exception);
        }
    }

    private function refuse(): never
    {
        throw new \LogicException('No order');
    }
}
