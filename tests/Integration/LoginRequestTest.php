<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Integration;

use Mantle\Testkit\TestCase;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\CoreCollector;
use n5s\WpObservability\Collector\LoginCollector;
use n5s\WpObservability\Phase\Marks;
use n5s\WpObservability\Request\RequestContext;
use n5s\WpObservability\Tests\Support\RecordingHookRegistry;
use n5s\WpObservability\Tests\Support\RecordingHooks;
use n5s\WpObservability\Tests\Support\RecordingProcessor;
use n5s\WpObservability\Tests\Support\TestBoundary;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * The action resolution of wp-login.php against the real has_filter(); Mantle restores filters after each test. The
 * phase is fired by hand through the recording fake, from the test boundary standing for the end of wp_loaded.
 */
final class LoginRequestTest extends TestCase
{
    /** @var array<mixed> */
    private array $request;

    /** @var array<mixed> */
    private array $get;

    private Tracer $tracer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->request = $_REQUEST; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- test isolation, restored in tearDown().
        $this->get = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- test isolation, restored in tearDown().
        $this->tracer = new Tracer(new TestClock(10_000_000_000), TraceId::generate(), true);
        $this->tracer->startSpan('POST', SpanKind::Server, null, Attributes::create([
            'http.request.method' => 'POST',
            RequestContext::ATTRIBUTE => RequestContext::Login->value,
        ]));
    }

    protected function tearDown(): void
    {
        $_REQUEST = $this->request;
        $_GET = $this->get;
        parent::tearDown();
    }

    private function transactionName(): string
    {
        $login = new LoginCollector(new RecordingHooks());
        $login->register($this->tracer);
        $login->nameTransaction();

        return $this->tracer->getRootSpan()->getName();
    }

    #[Test]
    public function theLoginCorrectionNamesTheNeutralStretchWpLoginAtTheShutdown(): void
    {
        // wp-login.php behind another path: guessed Front, corrected on login_init.
        $clock = new TestClock(10_000_000_000);
        $processor = new RecordingProcessor();
        $hooks = new RecordingHooks();
        $marks = new Marks();
        $tracer = new Tracer($clock, TraceId::generate(), true);
        $tracer->addSpanProcessor($processor);
        $tracer->startSpan('GET', SpanKind::Server, 9_000_000_000, Attributes::create([RequestContext::ATTRIBUTE => RequestContext::Front->value]));
        $core = new CoreCollector($marks, $hooks, $clock, new RecordingHookRegistry());
        TestBoundary::collector($core->boundaries(), $marks, $clock, $hooks)->register($tracer);
        (new LoginCollector($hooks))->register($tracer);
        $core->register($tracer);

        foreach ([TestBoundary::HOOK, 'login_init', 'shutdown'] as $hook) {
            $clock->advance(1_000_000);
            $hooks->fire($hook);
        }

        $this->assertSame([TestBoundary::STATE, 'wp.login'], \array_map(static fn (SpanData $span): string => $span->name, $processor->spans));
        $this->assertSame([10_001_000_000, 10_003_000_000], [$processor->spans[1]->startEpochNanos, $processor->spans[1]->endEpochNanos]);
        $this->assertSame('wp.shutdown', $tracer->getCurrentSpan()->getName());
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function actions(): iterable
    {
        yield 'a default action' => ['logout', 'POST login.logout'];
        yield 'lost password' => ['lostpassword', 'POST login.lostpassword'];
        yield 'the login form itself' => ['login', 'POST login.login'];
        yield 'no action is the login form' => [null, 'POST login.login'];
        yield 'an unknown action is the login form' => ['wpo_custom', 'POST login.login'];
        yield 'an array is the login form' => [['logout'], 'POST login.login'];
        yield 'recovery mode' => ['entered_recovery_mode', 'POST login.entered_recovery_mode'];
    }

    #[Test]
    #[DataProvider('actions')]
    public function theActionIsResolvedAsWpLoginDoes(mixed $action, string $expected): void
    {
        if ($action !== null) {
            $_REQUEST['action'] = $action;
        }

        $this->assertSame($expected, $this->transactionName());
        $this->assertSame(\substr($expected, \strlen('POST login.')), $this->tracer->getRootSpan()->getAttributes()->get('wp.login.action'));
    }

    /** @return iterable<string, array{string}> wp-login.php's $default_actions */
    public static function defaultActions(): iterable
    {
        foreach (['confirm_admin_email', 'postpass', 'logout', 'lostpassword', 'retrievepassword', 'resetpass', 'rp', 'register', 'checkemail', 'confirmaction', 'login', 'entered_recovery_mode'] as $action) {
            yield $action => [$action];
        }
    }

    #[Test]
    #[DataProvider('defaultActions')]
    public function everyDefaultActionNamesTheRequestWithoutAFilter(string $action): void
    {
        $_REQUEST['action'] = $action;

        $this->assertSame('POST login.' . $action, $this->transactionName());
    }

    #[Test]
    public function aLoginFormFilterMakesAnActionValid(): void
    {
        $_REQUEST['action'] = 'wpo_custom';
        \add_filter('login_form_wpo_custom', '__return_null');

        $this->assertSame('POST login.wpo_custom', $this->transactionName());
    }

    #[Test]
    public function aKeyForcesResetpass(): void
    {
        $_REQUEST['action'] = 'login';
        $_GET['key'] = 'abc';

        $this->assertSame('POST login.resetpass', $this->transactionName());
    }

    #[Test]
    public function checkemailForcesCheckemail(): void
    {
        $_GET['checkemail'] = 'confirm';

        $this->assertSame('POST login.checkemail', $this->transactionName());
    }

    #[Test]
    public function checkemailWinsOverAKey(): void
    {
        // wp-login.php tests ?checkemail= after ?key=: with both, the last assignment stands.
        $_GET['key'] = 'abc';
        $_GET['checkemail'] = 'confirm';

        $this->assertSame('POST login.checkemail', $this->transactionName());
    }
}
