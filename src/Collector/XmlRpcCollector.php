<?php

declare(strict_types=1);

namespace n5s\WpObservability\Collector;

use n5s\WpObservability\Exception\LogicException;
use n5s\WpObservability\Request\RequestContext;
use n5s\WpObservability\Trace\Tracer;
use n5s\WpObservability\Transaction\TransactionName;
use n5s\WpObservability\Transaction\TransactionNamerInterface;

/**
 * xmlrpc.php: the name "xmlrpc[.{method}]" from the parsed message, the method being kept only when the
 * server knows it (hasMethod(), the same test IXR_Server::call() makes before dispatching). No hook: the
 * context is constant-decided and the message is read at the end of the request.
 */
final class XmlRpcCollector implements CollectorInterface, TransactionNamerInterface
{
    private ?Tracer $tracer = null;

    private bool $named = false;

    public function register(Tracer $tracer): void
    {
        $this->tracer = $tracer;
    }

    public function nameTransaction(): void
    {
        if ($this->named) {
            return;
        }
        $root = $this->tracer()->getRootSpan();
        // The integrator ended the root span, directly or through Tracer::end(): no misuse to report.
        if (!$root->isRecording() || RequestContext::fromSpan($root) !== RequestContext::XmlRpc) {
            return;
        }
        $method = $root->getAttributes()->get('http.request.method');
        $methodName = $this->methodName();
        $root->updateName(TransactionName::format(\is_string($method) ? $method : null, 'xmlrpc', $methodName));
        if ($methodName !== null) {
            $root->setAttribute('wp.xmlrpc.method', $methodName);
        }
        $this->named = true;
    }

    /**
     * The method name, when the message carries one in a methodCall (IXR_Server::serve() answers any other
     * message type -32600 without dispatching) and the server registers that method (system.* included).
     */
    private function methodName(): ?string
    {
        $server = $GLOBALS['wp_xmlrpc_server'] ?? null;
        if (!$server instanceof \wp_xmlrpc_server) {
            return null;
        }
        $message = $server->message;
        if (!$message instanceof \IXR_Message || $message->messageType !== 'methodCall') {
            return null;
        }
        $name = $message->methodName;

        return \is_string($name) && $server->hasMethod($name) ? $name : null;
    }

    private function tracer(): Tracer
    {
        return $this->tracer ?? throw new LogicException('XmlRpcCollector is not registered.');
    }
}
