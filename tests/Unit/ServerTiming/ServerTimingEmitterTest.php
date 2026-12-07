<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\ServerTiming;

use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\ServerTiming\ServerTimingEmitter;
use n5s\WpObservability\ServerTiming\ServerTimingProcessor;
use n5s\WpObservability\Tests\Support\RecordingHooks;
use n5s\WpObservability\Trace\SpanData;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ServerTimingEmitterTest extends TestCase
{
    private RecordingHooks $hooks;

    private ServerTimingProcessor $processor;

    private Tracer $tracer;

    /** @var list<string> headers the emitter sent */
    private array $sent = [];

    protected function setUp(): void
    {
        $this->hooks = new RecordingHooks();
        $this->processor = new ServerTimingProcessor();
        $this->tracer = new Tracer(new TestClock(1_000), TraceId::generate(), true);
        $this->tracer->addSpanProcessor($this->processor);
        $this->tracer->startSpan('GET', SpanKind::Server);
    }

    private function register(bool $gate): void
    {
        $emitter = new ServerTimingEmitter($this->processor, $this->hooks, static fn (): bool => $gate, function (string $header): void {
            $this->sent[] = $header;
        });
        $emitter->register($this->tracer);
    }

    #[Test]
    public function itRegistersOnTemplateRedirectLastAndRendersThroughTheGate(): void
    {
        $this->tracer->recordSpan('wp.bootstrap', 0, 2_000_000, parentSpanId: $this->tracer->getRootSpan()->getSpanId());
        $this->register(true);

        $this->assertSame([\PHP_INT_MAX], $this->hooks->priorities('template_redirect'));
        $this->hooks->fire('template_redirect');
        $this->assertSame(['Server-Timing: wp.bootstrap;dur=2.00'], $this->sent);
    }

    #[Test]
    public function theHeaderCarriesTheFinishedChildrenOfTheActiveParent(): void
    {
        $root = $this->tracer->getRootSpan()->getSpanId();
        $phase = SpanId::generate();
        $this->tracer->recordSpan('wp.main', 0, 2_000_000, parentSpanId: $root);
        $this->tracer->activate($phase);
        $this->tracer->startSpan('wp.rest.dispatch', SpanKind::Internal, 2_000_000)->end(5_000_000);
        $this->tracer->recordSpan('other', 2_000_000, 3_000_000, parentSpanId: SpanId::generate());
        $this->register(true);

        $this->hooks->fire('rest_pre_serve_request', \PHP_INT_MIN, false);

        $this->assertSame(['Server-Timing: wp.main;dur=2.00, wp.rest.dispatch;dur=3.00'], $this->sent);
    }

    #[Test]
    public function aClosedGateSendsNothing(): void
    {
        $this->tracer->recordSpan('wp.bootstrap', 0, 2_000_000, parentSpanId: $this->tracer->getRootSpan()->getSpanId());
        $this->register(false);

        $this->hooks->fire('template_redirect');

        $this->assertSame([], $this->sent);
    }

    #[Test]
    public function anEmptyValueSendsNothing(): void
    {
        $this->register(true);

        $this->hooks->fire('template_redirect');

        $this->assertSame([], $this->sent);
    }

    #[Test]
    public function itRegistersTheThreeEmissionPoints(): void
    {
        $this->register(true);

        $this->assertSame([\PHP_INT_MAX], $this->hooks->priorities('template_redirect'));
        $this->assertSame([0], $this->hooks->acceptedArgs('template_redirect'));
        // First, not last: every dispatch span has ended by then, and a plugin serving at priority 10 may have sent the headers.
        $this->assertSame([\PHP_INT_MIN], $this->hooks->priorities('rest_pre_serve_request'));
        $this->assertSame([1], $this->hooks->acceptedArgs('rest_pre_serve_request'));
        // Armed when admin_init starts, so it runs after the admin_init:end mark armed before it.
        $this->assertSame([\PHP_INT_MIN], $this->hooks->priorities('admin_init'));
        $this->assertSame([0], $this->hooks->acceptedArgs('admin_init'));
    }

    #[Test]
    public function onAdminInitItRunsAfterTheCallbacksRegisteredBeforeTheHookStarts(): void
    {
        $this->tracer->recordSpan('wp.bootstrap', 0, 2_000_000, parentSpanId: $this->tracer->getRootSpan()->getSpanId());
        $this->register(true);
        // Stands for the admin_init:end mark, which closes wp.admin.init at PHP_INT_MAX.
        $this->hooks->addAction('admin_init', fn (): ?SpanData => $this->tracer->recordSpan('wp.admin.init', 2_000_000, 3_000_000, parentSpanId: $this->tracer->getRootSpan()->getSpanId()), \PHP_INT_MAX, 0);

        $this->hooks->fire('admin_init');
        $this->hooks->fire('admin_init');

        $this->assertSame(['Server-Timing: wp.bootstrap;dur=2.00, wp.admin.init;dur=1.00'], $this->sent);
        $this->assertSame([0, 0], $this->hooks->acceptedArgs('admin_init'), 'armed once: one emitter callback, not one per firing, and the arming gone');
    }

    #[Test]
    public function theRestAndAdminPointsSendTheHeader(): void
    {
        $this->tracer->recordSpan('wp.bootstrap', 0, 2_000_000, parentSpanId: $this->tracer->getRootSpan()->getSpanId());
        $this->register(true);

        $this->hooks->fire('rest_pre_serve_request', null, false);
        $this->assertSame(['Server-Timing: wp.bootstrap;dur=2.00'], $this->sent);

        $this->sent = [];
        $this->register(true); // a second emitter on the same fake: the first one has sent and stays silent
        $this->hooks->fire('admin_init');
        $this->assertSame(['Server-Timing: wp.bootstrap;dur=2.00'], $this->sent);
    }

    #[Test]
    public function theHeaderIsSentOncePerRequest(): void
    {
        $this->tracer->recordSpan('wp.bootstrap', 0, 2_000_000, parentSpanId: $this->tracer->getRootSpan()->getSpanId());
        $this->register(true);

        $this->hooks->fire('admin_init');
        $this->tracer->recordSpan('wp.admin.init', 2_000_000, 3_000_000, parentSpanId: $this->tracer->getRootSpan()->getSpanId());
        $this->hooks->fire('template_redirect');

        $this->assertSame(['Server-Timing: wp.bootstrap;dur=2.00'], $this->sent);
    }

    #[Test]
    public function anEmptyFirstPointDoesNotBlockTheNext(): void
    {
        $this->register(true);

        $this->hooks->fire('admin_init');
        $this->tracer->recordSpan('wp.bootstrap', 0, 2_000_000, parentSpanId: $this->tracer->getRootSpan()->getSpanId());
        $this->hooks->fire('template_redirect');

        $this->assertSame(['Server-Timing: wp.bootstrap;dur=2.00'], $this->sent);
    }

    #[Test]
    public function aClosedGateAtTheFirstPointDoesNotBlockTheNext(): void
    {
        // A closed gate is not a decision for the request: the gate is asked again at the next point.
        $this->tracer->recordSpan('wp.bootstrap', 0, 2_000_000, parentSpanId: $this->tracer->getRootSpan()->getSpanId());
        $open = false;
        $emitter = new ServerTimingEmitter($this->processor, $this->hooks, static function () use (&$open): bool {
            return $open;
        }, function (string $header): void {
            $this->sent[] = $header;
        });
        $emitter->register($this->tracer);

        $this->hooks->fire('admin_init');
        $open = true;
        $this->hooks->fire('template_redirect');

        $this->assertCount(1, $this->sent);
    }
}
