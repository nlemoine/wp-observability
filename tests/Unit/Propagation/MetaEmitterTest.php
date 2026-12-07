<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Propagation;

use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Propagation\MetaEmitter;
use n5s\WpObservability\Propagation\MetaPresenterInterface;
use n5s\WpObservability\Propagation\TraceparentPresenter;
use n5s\WpObservability\Request\RequestContext;
use n5s\WpObservability\Tests\Support\RecordingHooks;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MetaEmitterTest extends TestCase
{
    private const string TRACE = '4bf92f3577b34da6a3ce929d0e0e4736';

    private const string PARENT = '00f067aa0ba902b7';

    private RecordingHooks $hooks;

    /** @var list<string> what the adapter printed */
    private array $printed = [];

    protected function setUp(): void
    {
        $this->hooks = new RecordingHooks();
    }

    private function tracer(bool $sampled = true, ?RequestContext $context = RequestContext::Front): Tracer
    {
        $tracer = new Tracer(new TestClock(1_000), TraceId::fromString(self::TRACE), $sampled, SpanId::fromString(self::PARENT));
        $attributes = $context instanceof RequestContext ? [RequestContext::ATTRIBUTE => $context->value] : [];
        $tracer->startSpan('GET', SpanKind::Server, null, Attributes::create($attributes));

        return $tracer;
    }

    /** @param ?list<MetaPresenterInterface> $presenters defaults to the traceparent presenter alone */
    private function register(Tracer $tracer, ?array $presenters = null): void
    {
        $meta = new MetaEmitter($this->hooks, $presenters ?? [new TraceparentPresenter($tracer)], function (string $html): void {
            $this->printed[] = $html;
        });
        $meta->register($tracer);
    }

    #[Test]
    public function itRegistersFirstOnBothScriptHooksWithoutArguments(): void
    {
        $this->register($this->tracer());

        // First: before a plugin that prints a script on the same hook.
        $this->assertSame([\PHP_INT_MIN], $this->hooks->priorities('wp_print_scripts'));
        $this->assertSame([0], $this->hooks->acceptedArgs('wp_print_scripts'));
        $this->assertSame([\PHP_INT_MIN], $this->hooks->priorities('admin_print_scripts'));
        $this->assertSame([0], $this->hooks->acceptedArgs('admin_print_scripts'));
        $this->assertSame([], $this->printed, 'nothing before a hook fires');
    }

    /** @return iterable<string, array{bool, string}> */
    public static function flags(): iterable
    {
        yield 'sampled' => [true, '01'];
        yield 'not sampled' => [false, '00'];
    }

    #[Test]
    #[DataProvider('flags')]
    public function itPrintsTheRootContextAsATraceparentMeta(bool $sampled, string $flags): void
    {
        $tracer = $this->tracer($sampled);
        $this->register($tracer);

        $this->hooks->fire('wp_print_scripts');

        $root = $tracer->getRootSpan()->getSpanId()->toString();
        $this->assertNotSame(self::PARENT, $root);
        // The root's id, never the incoming parent's.
        $this->assertSame([\sprintf('<meta name="traceparent" content="00-%s-%s-%s">' . "\n", self::TRACE, $root, $flags)], $this->printed);
    }

    /** @return iterable<string, array{list<string>, int}> */
    public static function firings(): iterable
    {
        yield 'the front head' => [['wp_print_scripts'], 1];
        yield 'an admin head' => [['admin_print_scripts'], 1];
        // wp_print_scripts() fires its hook on every call: a plugin printing a script in the body fires it again.
        yield 'the front hook twice' => [['wp_print_scripts', 'wp_print_scripts'], 1];
        yield 'the admin hook twice' => [['admin_print_scripts', 'admin_print_scripts'], 1];
        // An admin head: print_head_scripts(), at priority 20, fires wp_print_scripts after admin_print_scripts.
        yield 'admin first' => [['admin_print_scripts', 'wp_print_scripts'], 1];
        yield 'admin first, every hook twice' => [['admin_print_scripts', 'wp_print_scripts', 'admin_print_scripts', 'wp_print_scripts'], 1];
        // A block editor screen: _wp_get_iframed_editor_assets() fires wp_print_scripts into the iframe's assets
        // before admin-header.php, whose admin_print_scripts still prints in the real head.
        yield 'front first' => [['wp_print_scripts', 'admin_print_scripts'], 2];
        yield 'front first, every hook twice' => [['wp_print_scripts', 'admin_print_scripts', 'wp_print_scripts', 'admin_print_scripts'], 2];
    }

    /** @param list<string> $hooks */
    #[Test]
    #[DataProvider('firings')]
    public function wpPrintScriptsPrintsFirstOnlyAndAdminPrintScriptsOnce(array $hooks, int $count): void
    {
        $this->register($this->tracer());

        foreach ($hooks as $hook) {
            $this->hooks->fire($hook);
        }

        $this->assertCount($count, $this->printed);
        $this->assertCount(1, \array_unique($this->printed), 'the same value each time');
    }

    #[Test]
    public function nothingIsPrintedOnceTheTracerHasEnded(): void
    {
        $tracer = $this->tracer();
        $this->register($tracer);
        $tracer->end();

        $this->hooks->fire('wp_print_scripts');
        $this->hooks->fire('admin_print_scripts');

        $this->assertSame([], $this->printed);
    }

    #[Test]
    public function aTracerEndedAfterTheFrontPrintStopsTheAdminPrint(): void
    {
        $tracer = $this->tracer();
        $this->register($tracer);

        $this->hooks->fire('wp_print_scripts');
        $tracer->end();
        $this->hooks->fire('admin_print_scripts');

        $this->assertCount(1, $this->printed);
    }

    #[Test]
    public function aRootEndedByAnIntegratorStillGivesItsIds(): void
    {
        // The ids stay valid once the root has ended: only the tracer's end stops the meta.
        $tracer = $this->tracer();
        $this->register($tracer);
        $tracer->getRootSpan()->end();

        $this->hooks->fire('wp_print_scripts');

        $this->assertCount(1, $this->printed);
    }

    #[Test]
    public function theDefaultOutputEchoes(): void
    {
        $tracer = $this->tracer();
        (new MetaEmitter($this->hooks, [new TraceparentPresenter($tracer)]))->register($tracer);

        \ob_start();
        $this->hooks->fire('wp_print_scripts');
        $output = \ob_get_clean();

        $this->assertSame(\sprintf('<meta name="traceparent" content="00-%s-%s-01">' . "\n", self::TRACE, $tracer->getRootSpan()->getSpanId()->toString()), $output);
    }

    /** @return iterable<string, array{RequestContext}> */
    public static function contextsWithoutAPage(): iterable
    {
        yield 'WP-CLI' => [RequestContext::WpCli];
        yield 'cron' => [RequestContext::Cron];
        yield 'XML-RPC' => [RequestContext::XmlRpc];
        // admin-ajax's parse-embed prints scripts, and fires wp_print_scripts, into its JSON.
        yield 'ajax' => [RequestContext::Ajax];
    }

    #[Test]
    #[DataProvider('contextsWithoutAPage')]
    public function aContextWithoutAPageRegistersNothing(RequestContext $context): void
    {
        $this->register($this->tracer(context: $context));

        $this->assertFalse($this->hooks->has('wp_print_scripts'));
        $this->assertFalse($this->hooks->has('admin_print_scripts'));
    }

    /** @return iterable<string, array{?RequestContext}> */
    public static function contextsWithAPage(): iterable
    {
        yield 'front' => [RequestContext::Front];
        yield 'admin' => [RequestContext::Admin];
        yield 'login' => [RequestContext::Login];
        yield 'no context on the root' => [null];
    }

    #[Test]
    #[DataProvider('contextsWithAPage')]
    public function aContextThatMayServeAPagePrintsTheMeta(?RequestContext $context): void
    {
        $this->register($this->tracer(context: $context));

        $this->hooks->fire('admin_print_scripts');

        $this->assertCount(1, $this->printed);
    }

    /** @return iterable<string, array{string}> */
    public static function scriptHooks(): iterable
    {
        yield 'front' => ['wp_print_scripts'];
        yield 'admin' => ['admin_print_scripts'];
    }

    /**
     * The REST route /wp-block-editor/v1/settings runs _wp_get_iframed_editor_assets(), which fires wp_print_scripts
     * into its JSON. The context is read when the hook fires: a URL guessed as REST may still be corrected to a page.
     */
    #[Test]
    #[DataProvider('scriptHooks')]
    public function aRestRequestPrintsNothingAndKeepsTheMetaForAPage(string $hook): void
    {
        $tracer = $this->tracer(context: RequestContext::Rest);
        $this->register($tracer);

        $this->hooks->fire($hook);
        $this->assertSame([], $this->printed);

        RequestContext::Front->correct($tracer->getRootSpan());
        $this->hooks->fire($hook);
        $this->assertCount(1, $this->printed, 'the REST firing used nothing up');
    }

    /**
     * A presenter giving the tags of a list, one per rendering, then ''; $calls counts the renderings.
     *
     * @param list<string> $tags
     */
    private function presenter(array $tags, int &$calls = 0): MetaPresenterInterface
    {
        $render = static function () use (&$tags, &$calls): string {
            ++$calls;

            return \array_shift($tags) ?? '';
        };

        return new readonly class ($render) implements MetaPresenterInterface {
            /** @param \Closure(): string $render */
            public function __construct(private \Closure $render)
            {
            }

            public function __toString(): string
            {
                return ($this->render)();
            }
        };
    }

    #[Test]
    public function everyTagIsPrintedInOneGoInThePresentersOrder(): void
    {
        $this->register($this->tracer(), [$this->presenter(['<meta name="a">']), $this->presenter(['<meta name="b">'])]);

        $this->hooks->fire('wp_print_scripts');

        $this->assertSame(['<meta name="a">' . "\n" . '<meta name="b">' . "\n"], $this->printed);
    }

    #[Test]
    public function aPresenterGivingAnEmptyStringIsLeftOut(): void
    {
        $this->register($this->tracer(), [$this->presenter(['']), $this->presenter(['<meta name="b">'])]);

        $this->hooks->fire('wp_print_scripts');

        $this->assertSame(['<meta name="b">' . "\n"], $this->printed);
    }

    /** @return iterable<string, array{list<string>}> */
    public static function emptyFirings(): iterable
    {
        yield 'front' => [['wp_print_scripts', 'wp_print_scripts']];
        yield 'admin' => [['admin_print_scripts', 'admin_print_scripts']];
        yield 'front then admin' => [['wp_print_scripts', 'admin_print_scripts']];
    }

    /**
     * A firing where every presenter gives '' (the name before the request is named) prints nothing and leaves both
     * latches: the next firing of the same hook prints.
     *
     * @param list<string> $hooks
     */
    #[Test]
    #[DataProvider('emptyFirings')]
    public function aFiringWithoutTagsLeavesTheLatches(array $hooks): void
    {
        $this->register($this->tracer(), [$this->presenter(['', '<meta name="a">']), $this->presenter(['', ''])]);

        foreach ($hooks as $hook) {
            $this->hooks->fire($hook);
        }

        $this->assertSame(['<meta name="a">' . "\n"], $this->printed);
    }

    /** @return iterable<string, array{string}> */
    public static function bothHooks(): iterable
    {
        yield 'front' => ['wp_print_scripts'];
        yield 'admin' => ['admin_print_scripts'];
    }

    #[Test]
    #[DataProvider('bothHooks')]
    public function aPresenterIsNotRenderedOnceTheTracerHasEnded(string $hook): void
    {
        $tracer = $this->tracer();
        $calls = 0;
        $this->register($tracer, [$this->presenter(['<meta name="a">'], $calls)]);
        $tracer->end();

        $this->hooks->fire($hook);

        $this->assertSame(0, $calls);
        $this->assertSame([], $this->printed);
    }

    #[Test]
    #[DataProvider('bothHooks')]
    public function aPresenterIsNotRenderedInARestRequest(string $hook): void
    {
        $calls = 0;
        $this->register($this->tracer(context: RequestContext::Rest), [$this->presenter(['<meta name="a">'], $calls)]);

        $this->hooks->fire($hook);

        $this->assertSame(0, $calls);
        $this->assertSame([], $this->printed);
    }

    /**
     * One latch for every presenter: a front firing that prints one tag closes it for the others, even when they had
     * nothing to print yet (the name before the request is named). A known limit; the front head fires
     * wp_print_scripts only when it never fired anyway.
     */
    #[Test]
    public function aPartialPrintClosesTheFrontLatchForEveryPresenter(): void
    {
        $this->register($this->tracer(), [$this->presenter(['<meta name="a">', '<meta name="a">']), $this->presenter(['', '<meta name="b">'])]);

        $this->hooks->fire('wp_print_scripts');
        $this->hooks->fire('wp_print_scripts');

        $this->assertSame(['<meta name="a">' . "\n"], $this->printed);
    }

    #[Test]
    public function withoutPresentersNothingIsPrinted(): void
    {
        $this->register($this->tracer(), []);

        $this->hooks->fire('wp_print_scripts');
        $this->hooks->fire('admin_print_scripts');

        $this->assertSame([], $this->printed);
    }
}
