<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Collector;

use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\XmlRpcCollector;
use n5s\WpObservability\Exception\LogicException;
use n5s\WpObservability\Request\RequestContext;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class XmlRpcCollectorTest extends TestCase
{
    private Tracer $tracer;

    private XmlRpcCollector $collector;

    protected function setUp(): void
    {
        $this->tracer = new Tracer(new TestClock(10_000_000_000), TraceId::generate(), true);
        $this->tracer->startSpan('POST', SpanKind::Server, 9_000_000_000, Attributes::create([
            'http.request.method' => 'POST',
            RequestContext::ATTRIBUTE => RequestContext::Front->value,
        ]));
        $this->collector = new XmlRpcCollector();
        $this->collector->register($this->tracer);
    }

    #[Test]
    public function theNamerLeavesAnotherContextAlone(): void
    {
        $this->collector->nameTransaction();

        $this->assertSame('POST', $this->tracer->getRootSpan()->getName());
    }

    #[Test]
    public function theNamerLeavesAnEndedRootAlone(): void
    {
        $this->tracer->getRootSpan()->setAttribute(RequestContext::ATTRIBUTE, RequestContext::XmlRpc->value);
        $this->tracer->getRootSpan()->end();

        $this->collector->nameTransaction(); // no LogicException from updateName()

        $this->assertSame('POST', $this->tracer->getRootSpan()->getName());
    }

    #[Test]
    public function withoutAServerTheTypeStandsAlone(): void
    {
        // xmlrpc.php builds the server after wp-load.php: a request that died before has none.
        $this->tracer->getRootSpan()->setAttribute(RequestContext::ATTRIBUTE, RequestContext::XmlRpc->value);
        $exists = \array_key_exists('wp_xmlrpc_server', $GLOBALS);
        $server = $GLOBALS['wp_xmlrpc_server'] ?? null;
        unset($GLOBALS['wp_xmlrpc_server']);
        try {
            $this->collector->nameTransaction();
        } finally {
            if ($exists) {
                $GLOBALS['wp_xmlrpc_server'] = $server;
            }
        }

        $this->assertSame('POST xmlrpc', $this->tracer->getRootSpan()->getName());
        $this->assertNull($this->tracer->getRootSpan()->getAttributes()->get('wp.xmlrpc.method'));
    }

    #[Test]
    public function theNamerNamesOnce(): void
    {
        $this->tracer->getRootSpan()->setAttribute(RequestContext::ATTRIBUTE, RequestContext::XmlRpc->value);
        $this->collector->nameTransaction();
        $this->tracer->getRootSpan()->updateName('POST checkout');

        $this->collector->nameTransaction();

        $this->assertSame('POST checkout', $this->tracer->getRootSpan()->getName());
    }

    #[Test]
    public function theNamerCannotRunBeforeRegister(): void
    {
        $this->expectException(LogicException::class);

        (new XmlRpcCollector())->nameTransaction();
    }
}
