<?php

declare(strict_types=1);

namespace n5s\WpObservability\Collector;

use n5s\WpObservability\Exception\LogicException;
use n5s\WpObservability\Hook\WpCliHooksInterface;
use n5s\WpObservability\Phase\Mark;
use n5s\WpObservability\Phase\Marks;
use n5s\WpObservability\Propagation\TraceContextPropagator;
use n5s\WpObservability\Request\RequestContext;
use n5s\WpObservability\Trace\Span;
use n5s\WpObservability\Trace\SpanContext;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\Tracer;
use n5s\WpObservability\Transaction\TransactionNamerInterface;
use WP_CLI\Dispatcher\CompositeCommand;
use WP_CLI\Runner;

use function WP_CLI\Dispatcher\get_path;

/**
 * WP-CLI: the run is named after the resolved command ("wp post list"), a wp.cli span brackets the command
 * callback, and with a propagator TRACEPARENT (and TRACESTATE) is written to the environment so that a child process
 * launched by WP_CLI::runcommand() joins the trace. WP-CLI's own hooks, not WordPress's: before_run_command gives the
 * arguments, the command's before_invoke / after_invoke hooks bracket its callback. The command path comes
 * from the registered command tree, never from the arguments. A command that loads WordPress from its own
 * callback (wp eval, wp eval-file) boots the package while it runs, after those hooks fired: a late boot, which
 * the seam's replay of before_run_command handles inside a hook callback, contained like any other.
 */
final class WpCliCollector implements CollectorInterface, TransactionNamerInterface
{
    /** The environment variable carrying the W3C traceparent between processes, read by Bootstrap too. */
    public const string TRACEPARENT = 'TRACEPARENT';

    /** The environment variable carrying the W3C tracestate beside it, read by Bootstrap too. */
    public const string TRACESTATE = 'TRACESTATE';

    private ?Tracer $tracer = null;

    private bool $named = false;

    /** Only the first before_run_command counts, replayed or not: nested in-process commands fire it again. */
    private bool $runCommandSeen = false;

    private ?string $command = null;

    /**
     * A command that re-runs itself in process fires its invoke hooks again: only the outer level gets the span. An
     * inner run that exits under runcommand(…, ['launch' => false, 'exit_error' => false]) throws ExitException
     * before its after_invoke, so the counter stays above 0 and wp.cli closes at shutdown:start or with the root:
     * late, never early.
     */
    private int $depth = 0;

    private ?Span $span = null;

    /** @var \Closure(list<string>): ?string */
    private readonly \Closure $resolve;

    /** @var ?\Closure(string): mixed */
    private readonly ?\Closure $putenv;

    /**
     * @param ?callable(list<string>): ?string $resolve the registered path of the command the positional arguments
     *                                                  name, null for an unknown or disabled one; defaults to WP-CLI's
     *                                                  resolution
     * @param ?callable(string): mixed         $putenv  writes the outgoing TRACEPARENT and TRACESTATE; defaults to
     *                                                  putenv() unless the host disabled it, in which case nothing is
     *                                                  written
     * @param ?TraceContextPropagator          $propagator writes the trace context into the environment, without it
     *                                                     nothing is written (OTEL_PROPAGATORS without tracecontext)
     */
    public function __construct(
        private readonly Marks $marks,
        private readonly WpCliHooksInterface $cliHooks,
        ?callable $resolve = null,
        ?callable $putenv = null,
        private readonly ?TraceContextPropagator $propagator = null,
    ) {

        $this->resolve = $resolve === null ? $this->findCommandToRun(...) : $resolve(...);
        $this->putenv = $putenv === null ? $this->defaultPutenv() : $putenv(...);
    }

    public function register(Tracer $tracer): void
    {
        $this->tracer = $tracer;
        // Inert outside a WP-CLI run: Collectors::add() is public, and a TRACEPARENT written in a web request would
        // name a web root to getenv() and to every process the request launches. wpcli comes from the WP_CLI
        // constant and is never corrected, so this one check covers every later write; the namer keeps its own.
        if (RequestContext::fromSpan($tracer->getRootSpan()) !== RequestContext::WpCli) {
            return;
        }
        // A command that exits (WP_CLI::error(), halt()) never reaches after_invoke: wp.cli then ends at the start of
        // WordPress's shutdown hook, before wp.shutdown opens, and Tracer::end() closes it when WordPress never loaded.
        $this->marks->addListener(Mark::start('shutdown')->name, function (int $epochNanos): void {
            $this->endSpan($epochNanos);
        });
        // Before the replay below, which may start wp.cli and name it in the environment.
        $this->inject($tracer, $tracer->getRootSpan());
        // Replayed when before_run_command fired before the boot: on a late boot (the command loaded WordPress from
        // its own callback), or after WP-CLI's early help path (wp help a b …), where the package boots normally. The
        // callback then runs at once with the arguments that hook received, the first resolution, so a nested
        // in-process command does not name the run. One parameter: WP-CLI also passes the associative arguments and
        // the options, ignored on purpose.
        $this->cliHooks->addHook('before_run_command', function (mixed $args) use ($tracer): void {
            $this->beforeRunCommand($tracer, $args);
        }, replay: true);
    }

    public function nameTransaction(): void
    {
        if ($this->named) {
            return;
        }
        $root = $this->tracer()->getRootSpan();
        // The integrator ended the root span, directly or through Tracer::end(): no misuse to report.
        if (!$root->isRecording() || RequestContext::fromSpan($root) !== RequestContext::WpCli) {
            return;
        }
        $root->updateName($this->command === null ? 'wp' : 'wp ' . $this->command);
        if ($this->command !== null) {
            $root->setAttribute('wp.cli.command', $this->command);
        }
        $this->named = true;
    }

    private function beforeRunCommand(Tracer $tracer, mixed $args): void
    {
        if ($this->runCommandSeen) {
            return;
        }
        $this->runCommandSeen = true;
        if (!\is_array($args)) {
            return;
        }
        // WP-CLI resolves a command from strings, its declared type since WP-CLI 3: anything else names none.
        $args = \array_values($args);
        if ($args !== \array_filter($args, \is_string(...))) {
            return;
        }
        $command = ($this->resolve)($args);
        // An empty path is the root command itself: a name never ends with a space.
        if ($command === null || $command === '') {
            return;
        }
        $this->command = $command;
        // Named now, not only at the end: the log records a run sends while the command runs read the root's name.
        $this->nameTransaction();
        $hasEnded = $this->cliHooks->addHook('after_invoke:' . $command, function () use ($tracer): void {
            $this->afterInvoke($tracer);
        });
        $hasStarted = $this->cliHooks->addHook('before_invoke:' . $command, function () use ($tracer): void {
            $this->beforeInvoke($tracer);
        });
        // A normal boot: neither hook fired yet. After the early help path: both fired, that run ended, and the real
        // run is bracketed by the hooks just added. A late boot: only before_invoke fired, the callback is running
        // now, and wp.cli starts at the boot.
        if ($hasStarted && !$hasEnded) {
            $this->beforeInvoke($tracer);
        }
    }

    private function beforeInvoke(Tracer $tracer): void
    {
        ++$this->depth;
        // An integrator may end the tracer early: that is no misuse to report.
        if ($this->depth !== 1 || $tracer->hasEnded()) {
            return;
        }
        $this->span = $tracer->startSpan('wp.cli', SpanKind::Internal);
        $this->inject($tracer, $this->span);
    }

    private function afterInvoke(Tracer $tracer): void
    {
        if ($this->depth === 0) {
            return;
        }
        --$this->depth;
        if ($this->depth > 0) {
            return;
        }
        // The root first: ending wp.cli dispatches to the processors, and the tracer rethrows their first
        // failure, which would leave TRACEPARENT naming an ended wp.cli.
        $root = $tracer->getRootSpan();
        if ($root->isRecording()) {
            $this->inject($tracer, $root);
        }
        $this->endSpan(null);
    }

    private function endSpan(?int $epochNanos): void
    {
        $span = $this->span;
        $this->span = null;
        if ($span instanceof Span && $span->isRecording()) {
            $span->end($epochNanos);
        }
    }

    /**
     * The OTel propagator's word: the span's context goes into the environment, the carrier a child process inherits,
     * each field under its upper-case name (OTel's environment carrier). The environment is reused: a field the context
     * does not fill, TRACESTATE for a trace without one, is cleared (the specification's fields() rule). Reached in a
     * WP-CLI run only: register() returns early for any other root.
     */
    private function inject(Tracer $tracer, Span $span): void
    {
        if (!$this->putenv instanceof \Closure || !$this->propagator instanceof TraceContextPropagator) {
            return;
        }
        $fields = [];
        $this->propagator->inject($fields, new SpanContext($tracer->getTraceId(), $span->getSpanId(), $tracer->isSampled(), $tracer->getTraceState()));
        foreach (TraceContextPropagator::FIELDS as $name) {
            // putenv('NAME') without "=" removes the variable.
            ($this->putenv)(isset($fields[$name]) ? \strtoupper($name) . '=' . $fields[$name] : \strtoupper($name));
        }
    }

    /**
     * WP-CLI's own resolution, the one run_command() makes next: the registered path of the command object, the
     * root command dropped, which is the {command} of before_invoke:{command}; null for an unknown or disabled
     * command. The words typed are not used: an alias would leak the typed form.
     *
     * @param list<string> $args
     */
    private function findCommandToRun(array $args): ?string
    {
        // get_runner() has no return type: PHPStan sees mixed.
        $runner = \WP_CLI::get_runner();
        if (!$runner instanceof Runner) {
            return null;
        }
        $found = $runner->find_command_to_run($args);
        $command = \is_array($found) ? ($found[0] ?? null) : null;
        if (!$command instanceof CompositeCommand) {
            return null;
        }

        return \implode(' ', \array_slice(get_path($command), 1));
    }

    /**
     * putenv(), unless the host lists it in disable_functions (CLI included on some hosts): creating the callable
     * would then throw inside Bootstrap::start() and lose the whole trace, not only the propagation.
     *
     * @return ?\Closure(string): mixed
     */
    private function defaultPutenv(): ?\Closure
    {
        return \function_exists('putenv') ? \putenv(...) : null; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv -- writes TRACEPARENT for child processes, CLI only.
    }

    private function tracer(): Tracer
    {
        return $this->tracer ?? throw new LogicException('WpCliCollector is not registered.');
    }
}
