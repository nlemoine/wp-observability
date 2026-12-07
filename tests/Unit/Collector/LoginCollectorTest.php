<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Collector;

use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\LoginCollector;
use n5s\WpObservability\Exception\LogicException;
use n5s\WpObservability\Request\RequestContext;
use n5s\WpObservability\Tests\Support\RecordingHooks;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class LoginCollectorTest extends TestCase
{
    private RecordingHooks $hooks;

    private Tracer $tracer;

    private LoginCollector $collector;

    protected function setUp(): void
    {
        $this->hooks = new RecordingHooks();
        $this->tracer = new Tracer(new TestClock(10_000_000_000), TraceId::generate(), true);
        $this->tracer->startSpan('GET', SpanKind::Server, 9_000_000_000, Attributes::create([
            'http.request.method' => 'GET',
            RequestContext::ATTRIBUTE => RequestContext::Front->value,
        ]));
        $this->collector = new LoginCollector($this->hooks);
        $this->collector->register($this->tracer);
    }

    #[Test]
    public function itRegistersTheLoginCorrectionWithoutTouchingWordpress(): void
    {
        $this->assertSame([10], $this->hooks->priorities('login_init'));
        $this->assertSame([0], $this->hooks->acceptedArgs('login_init'));
    }

    #[Test]
    public function loginInitCorrectsTheFrontContextToLogin(): void
    {
        $this->hooks->fire('login_init');

        $this->assertSame('login', $this->tracer->getRootSpan()->getAttributes()->get(RequestContext::ATTRIBUTE));
    }

    #[Test]
    public function loginInitNeverOverwritesAConstantDecidedContext(): void
    {
        $this->tracer->getRootSpan()->setAttribute(RequestContext::ATTRIBUTE, RequestContext::XmlRpc->value);

        $this->hooks->fire('login_init');

        $this->assertSame('xmlrpc', $this->tracer->getRootSpan()->getAttributes()->get(RequestContext::ATTRIBUTE));
    }

    #[Test]
    public function loginInitLeavesAnEndedRootAlone(): void
    {
        $this->tracer->getRootSpan()->end();

        $this->hooks->fire('login_init'); // no LogicException from setAttribute()

        $this->assertSame('front', $this->tracer->getRootSpan()->getAttributes()->get(RequestContext::ATTRIBUTE));
    }

    #[Test]
    public function theNamerLeavesAnotherContextAlone(): void
    {
        $this->collector->nameTransaction();

        $this->assertSame('GET', $this->tracer->getRootSpan()->getName());
    }

    #[Test]
    public function theNamerLeavesAnEndedRootAlone(): void
    {
        $this->tracer->getRootSpan()->setAttribute(RequestContext::ATTRIBUTE, RequestContext::Login->value);
        $this->tracer->getRootSpan()->end();

        $this->collector->nameTransaction(); // no LogicException from updateName()

        $this->assertSame('GET', $this->tracer->getRootSpan()->getName());
    }

    #[Test]
    public function aLoginRequestIsNamedBeforeWordpressFinishedLoading(): void
    {
        // Without WordPress (composer test:unit) has_filter() does not exist: the action falls back to "login".
        // A real wp-login.php request dying before plugin.php is unlikely but costs one function_exists().
        // Under the Mantle bootstrap no login_form_wpo_custom filter is registered and the name is the same.
        $this->tracer->getRootSpan()->setAttribute(RequestContext::ATTRIBUTE, RequestContext::Login->value);
        $request = $_REQUEST; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- test isolation, restored below.
        $_REQUEST['action'] = 'wpo_custom';
        try {
            $this->collector->nameTransaction();
        } finally {
            $_REQUEST = $request;
        }

        $this->assertSame('GET login.login', $this->tracer->getRootSpan()->getName());
        $this->assertSame('login', $this->tracer->getRootSpan()->getAttributes()->get('wp.login.action'));
    }

    #[Test]
    public function aDefaultActionNeedsNoWordpress(): void
    {
        // The function_exists() check only protects has_filter(): a default action resolves without WordPress.
        $this->tracer->getRootSpan()->setAttribute(RequestContext::ATTRIBUTE, RequestContext::Login->value);
        $request = $_REQUEST; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- test isolation, restored below.
        $_REQUEST['action'] = 'logout';
        try {
            $this->collector->nameTransaction();
        } finally {
            $_REQUEST = $request;
        }

        $this->assertSame('GET login.logout', $this->tracer->getRootSpan()->getName());
        $this->assertSame('logout', $this->tracer->getRootSpan()->getAttributes()->get('wp.login.action'));
    }

    #[Test]
    public function theNamerNamesOnce(): void
    {
        $this->tracer->getRootSpan()->setAttribute(RequestContext::ATTRIBUTE, RequestContext::Login->value);
        $this->collector->nameTransaction();
        $this->tracer->getRootSpan()->updateName('GET checkout');

        $this->collector->nameTransaction();

        $this->assertSame('GET checkout', $this->tracer->getRootSpan()->getName());
    }

    #[Test]
    public function theNamerCannotRunBeforeRegister(): void
    {
        $this->expectException(LogicException::class);

        (new LoginCollector(new RecordingHooks()))->nameTransaction();
    }
}
