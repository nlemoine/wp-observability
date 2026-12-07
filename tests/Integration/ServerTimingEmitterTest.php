<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Integration;

use Mantle\Testing\Concerns\Reset_Server;
use Mantle\Testkit\TestCase;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\TemplateRequestCollector;
use n5s\WpObservability\Hook\WpHookKitHooks;
use n5s\WpObservability\Phase\Marks;
use n5s\WpObservability\Request\RequestContext;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\ServerTiming\ServerTimingEmitter;
use n5s\WpObservability\ServerTiming\ServerTimingProcessor;
use n5s\WpObservability\Tests\Support\TestBoundary;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\Test;

/** The default gate, current_user_can('manage_options'), against real WordPress users, on a front request carrying wp.main. */
final class ServerTimingEmitterTest extends TestCase
{
    // A Mantle request leaves its REQUEST_URI and query in $_SERVER: reset before each test and after the class, so a
    // later boot never reads the last request (a /wp-json/ path makes it a REST request).
    use Reset_Server;

    /** @var list<string> headers the emitter sent */
    private array $sent = [];

    private Tracer $tracer;

    private TestClock $clock;

    protected function setUp(): void
    {
        parent::setUp();

        $processor = new ServerTimingProcessor();
        $clock = new TestClock(1_000);
        $this->clock = $clock;
        $tracer = new Tracer($clock, TraceId::generate(), true);
        $this->tracer = $tracer;
        $tracer->addSpanProcessor($processor);
        $tracer->startSpan('GET', SpanKind::Server, 0, Attributes::create([RequestContext::ATTRIBUTE => RequestContext::Front->value]));
        $hooks = new WpHookKitHooks(new Rescue(rethrow: true));
        // The phase collector first, as in Bootstrap: wp.main closes at the end of wp, before template_redirect.
        TestBoundary::collector((new TemplateRequestCollector($hooks))->boundaries(), new Marks(), $clock, $hooks)->register($tracer);
        // No gate: the default one. Mantle resets the current user after each test.
        $emitter = new ServerTimingEmitter($processor, $hooks, null, function (string $header): void {
            $this->sent[] = $header;
        });
        $emitter->register($tracer);
        $clock->advance(2_000_000);
        \do_action(TestBoundary::HOOK);
        // The test clock stands still: wp.main lasts 3 ms whatever the request does.
        \add_filter('do_parse_request', static function (bool $parse) use ($clock): bool {
            $clock->advance(3_000_000);

            return $parse;
        });
    }

    #[Test]
    public function anAnonymousVisitorGetsNoHeader(): void
    {
        $this->get('/')->assertOk();

        $this->assertSame([], $this->sent);
    }

    #[Test]
    public function anAdministratorGetsTheHeader(): void
    {
        \wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));

        $this->get('/')->assertOk();

        $this->assertSame(['Server-Timing: wp.loaded;dur=2.00, wp.main;dur=3.00'], $this->sent);
    }

    /** wp.template opens unnamed at the end of wp and is named, and reserved, when template_redirect starts. */
    #[Test]
    public function theHeaderCarriesAWorkSpanFinishedInsideTheOpenPhase(): void
    {
        \wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        \add_action('template_redirect', function (): void {
            $span = $this->tracer->startSpan('acme.work');
            $this->clock->advance(4_000_000);
            $span->end();
        });

        $this->get('/')->assertOk();

        $this->assertSame(['Server-Timing: wp.loaded;dur=2.00, wp.main;dur=3.00, acme.work;dur=4.00'], $this->sent);
    }
}
