<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Integration;

use Mantle\Testkit\TestCase;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\CoreCollector;
use n5s\WpObservability\Collector\XmlRpcCollector;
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
use PHPUnit\Framework\Attributes\Test;

/**
 * xmlrpc.php loads the IXR and server classes itself and serve_request() exits: the server is built here with
 * its callbacks set the way IXR_Server::__construct() sets them, and the message parsed the way serve() parses it.
 */
final class XmlRpcRequestTest extends TestCase
{
    private mixed $server;

    private Tracer $tracer;

    protected function setUp(): void
    {
        parent::setUp();
        if (!\class_exists(\wp_xmlrpc_server::class)) {
            require_once \ABSPATH . \WPINC . '/class-IXR.php';
            require_once \ABSPATH . \WPINC . '/class-wp-xmlrpc-server.php';
        }
        $this->server = $GLOBALS['wp_xmlrpc_server'] ?? null;
        unset($GLOBALS['wp_xmlrpc_server']);
        $this->tracer = new Tracer(new TestClock(10_000_000_000), TraceId::generate(), true);
        $this->tracer->startSpan('POST', SpanKind::Server, null, Attributes::create([
            'http.request.method' => 'POST',
            RequestContext::ATTRIBUTE => RequestContext::XmlRpc->value,
        ]));
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wp_xmlrpc_server']);
        if ($this->server !== null) {
            $GLOBALS['wp_xmlrpc_server'] = $this->server;
        }
        parent::tearDown();
    }

    /** The server as IXR_Server::serve() finds it: callbacks set, no message yet. */
    private function server(): \wp_xmlrpc_server
    {
        $server = new \wp_xmlrpc_server();
        $server->callbacks = $server->methods; // what IXR_Server::__construct($callbacks) does before serving
        $server->setCallbacks(); // adds the system.* methods
        $GLOBALS['wp_xmlrpc_server'] = $server;

        return $server;
    }

    private function serve(string $xml): void
    {
        $message = new \IXR_Message($xml);
        $message->parse();
        $this->server()->message = $message;
    }

    private function transactionName(): string
    {
        $collector = new XmlRpcCollector();
        $collector->register($this->tracer);
        $collector->nameTransaction();

        return $this->tracer->getRootSpan()->getName();
    }

    private function methodCall(string $method): string
    {
        return '<?xml version="1.0"?><methodCall><methodName>' . $method . '</methodName><params></params></methodCall>';
    }

    #[Test]
    public function theNeutralStretchIsWpXmlRpcUpToTheShutdown(): void
    {
        $clock = new TestClock(10_000_000_000);
        $processor = new RecordingProcessor();
        $hooks = new RecordingHooks();
        $marks = new Marks();
        $tracer = new Tracer($clock, TraceId::generate(), true);
        $tracer->addSpanProcessor($processor);
        $tracer->startSpan('POST', SpanKind::Server, 9_000_000_000, Attributes::create([RequestContext::ATTRIBUTE => RequestContext::XmlRpc->value]));
        $core = new CoreCollector($marks, $hooks, $clock, new RecordingHookRegistry());
        TestBoundary::collector($core->boundaries(), $marks, $clock, $hooks)->register($tracer);
        $core->register($tracer);

        // serve_request() exits after the response: the shutdown action closes the stretch.
        foreach ([TestBoundary::HOOK, 'shutdown'] as $hook) {
            $clock->advance(1_000_000);
            $hooks->fire($hook);
        }

        $this->assertSame([TestBoundary::STATE, 'wp.xmlrpc'], \array_map(static fn (SpanData $span): string => $span->name, $processor->spans));
        $this->assertSame([10_001_000_000, 10_002_000_000], [$processor->spans[1]->startEpochNanos, $processor->spans[1]->endEpochNanos]);
    }

    #[Test]
    public function aKnownMethodNamesTheRequest(): void
    {
        $this->serve($this->methodCall('wp.getPosts'));

        $this->assertSame('POST xmlrpc.wp.getPosts', $this->transactionName());
        $this->assertSame('wp.getPosts', $this->tracer->getRootSpan()->getAttributes()->get('wp.xmlrpc.method'));
    }

    #[Test]
    public function aMulticallIsNamedMulticall(): void
    {
        $this->serve($this->methodCall('system.multicall'));

        $this->assertSame('POST xmlrpc.system.multicall', $this->transactionName());
    }

    #[Test]
    public function anUnknownMethodIsNotAName(): void
    {
        $this->serve($this->methodCall('acme.nope'));

        $this->assertSame('POST xmlrpc', $this->transactionName());
        $this->assertNull($this->tracer->getRootSpan()->getAttributes()->get('wp.xmlrpc.method'));
    }

    #[Test]
    public function anUnparsableMessageIsNotAName(): void
    {
        $this->serve('<nope');

        $this->assertSame('POST xmlrpc', $this->transactionName());
    }

    #[Test]
    public function aMethodResponseIsNotAName(): void
    {
        // parse() keeps the methodName of any root tag; serve() answers what is not a methodCall -32600 undispatched.
        $this->serve('<?xml version="1.0"?><methodResponse><methodName>wp.getPosts</methodName><params></params></methodResponse>');

        $this->assertSame('POST xmlrpc', $this->transactionName());
        $this->assertNull($this->tracer->getRootSpan()->getAttributes()->get('wp.xmlrpc.method'));
    }

    #[Test]
    public function aServerWithoutAMessageIsNotAName(): void
    {
        // serve() answers anything but a POST with a 405 before it builds the message.
        $this->server();

        $this->assertSame('POST xmlrpc', $this->transactionName());
    }

    #[Test]
    public function withoutAServerTheTypeStandsAlone(): void
    {
        $this->assertSame('POST xmlrpc', $this->transactionName());
    }
}
