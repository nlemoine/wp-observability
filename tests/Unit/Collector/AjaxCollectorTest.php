<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Collector;

use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\AjaxCollector;
use n5s\WpObservability\Exception\LogicException;
use n5s\WpObservability\Request\RequestContext;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AjaxCollectorTest extends TestCase
{
    private Tracer $tracer;

    protected function setUp(): void
    {
        $this->tracer = new Tracer(new TestClock(10_000_000_000), TraceId::generate(), true);
        $this->tracer->startSpan('POST', SpanKind::Server, 9_000_000_000, Attributes::create([
            'http.request.method' => 'POST',
            RequestContext::ATTRIBUTE => RequestContext::Front->value,
        ]));
    }

    private function collector(): AjaxCollector
    {
        $collector = new AjaxCollector();
        $collector->register($this->tracer);

        return $collector;
    }

    #[Test]
    public function theNamerLeavesAnotherContextAlone(): void
    {
        $this->collector()->nameTransaction();

        $this->assertSame('POST', $this->tracer->getRootSpan()->getName());
    }

    #[Test]
    public function theNamerLeavesAnEndedRootAlone(): void
    {
        $this->tracer->getRootSpan()->setAttribute(RequestContext::ATTRIBUTE, RequestContext::Ajax->value);
        $collector = $this->collector();
        $this->tracer->getRootSpan()->end();

        $collector->nameTransaction(); // no LogicException from updateName()

        $this->assertSame('POST', $this->tracer->getRootSpan()->getName());
    }

    #[Test]
    public function anAjaxRequestIsNamedBeforeWordpressFinishedLoading(): void
    {
        // DOING_AJAX is defined before wp-load.php: a request that dies in maintenance mode still reaches the
        // end-of-request naming without is_user_logged_in() or has_action(). Without WordPress (composer
        // test:unit) this is the real situation; under the Mantle bootstrap no handler is registered and
        // the name is the same.
        $this->tracer->getRootSpan()->setAttribute(RequestContext::ATTRIBUTE, RequestContext::Ajax->value);
        $request = $_REQUEST; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- test isolation, restored below.
        $_REQUEST['action'] = 'heartbeat';
        try {
            $this->collector()->nameTransaction();
        } finally {
            $_REQUEST = $request;
        }

        $this->assertSame('POST ajax', $this->tracer->getRootSpan()->getName());
        $this->assertNull($this->tracer->getRootSpan()->getAttributes()->get('wp.ajax.action'));
    }

    #[Test]
    public function theNamerNamesOnce(): void
    {
        $this->tracer->getRootSpan()->setAttribute(RequestContext::ATTRIBUTE, RequestContext::Ajax->value);
        $collector = $this->collector();
        $collector->nameTransaction();
        $this->tracer->getRootSpan()->updateName('POST checkout');

        $collector->nameTransaction();

        $this->assertSame('POST checkout', $this->tracer->getRootSpan()->getName());
    }

    #[Test]
    public function theNamerCannotRunBeforeRegister(): void
    {
        $this->expectException(LogicException::class);

        (new AjaxCollector())->nameTransaction();
    }
}
