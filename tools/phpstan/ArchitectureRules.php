<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tools\PHPStan;

use n5s\WpObservability\Bootstrap;
use n5s\WpObservability\Collector\Collectors;
use n5s\WpObservability\Collector\CustomCollector;
use n5s\WpObservability\Collector\DropinCollector;
use n5s\WpObservability\Collector\ErrorCollector;
use n5s\WpObservability\Collector\ExceptionDataFactory;
use n5s\WpObservability\Collector\PhaseCollector;
use n5s\WpObservability\Collector\SqlCollector;
use n5s\WpObservability\Container;
use n5s\WpObservability\Exception\ExceptionInterface;
use n5s\WpObservability\Export\Otlp\Deadline;
use n5s\WpObservability\Export\Otlp\ExporterOptions;
use n5s\WpObservability\Export\Otlp\LogRecordExporter;
use n5s\WpObservability\Export\Otlp\MetricExporter;
use n5s\WpObservability\Export\Otlp\Signal;
use n5s\WpObservability\Export\Otlp\SpanExporter;
use n5s\WpObservability\Hook\HooksInterface;
use n5s\WpObservability\Hook\WpCliHooksInterface;
use n5s\WpObservability\Logs\Channel;
use n5s\WpObservability\Logs\Severity;
use n5s\WpObservability\Metrics\CustomCounter;
use n5s\WpObservability\Metrics\CustomHistogram;
use n5s\WpObservability\Metrics\CustomMeter;
use n5s\WpObservability\Metrics\Meter;
use n5s\WpObservability\Observability;
use n5s\WpObservability\OpenTelemetry\Configurator;
use n5s\WpObservability\Options;
use n5s\WpObservability\Propagation\MetaEmitter;
use n5s\WpObservability\Propagation\TraceContextPropagator;
use n5s\WpObservability\Request\RequestContext;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\ServerTiming\ServerTimingEmitter;
use n5s\WpObservability\ShutdownHandler;
use n5s\WpObservability\Spool\CronScheduler;
use n5s\WpObservability\Spool\FlushCommand;
use n5s\WpObservability\Spool\RedisSpool;
use n5s\WpObservability\Spool\SpoolInterface;
use PHPat\Selector\Selector;
use PHPat\Selector\SelectorInterface;
use PHPat\Test\Builder\Rule;
use PHPat\Test\PHPat;
use Psr\Cache\CacheException;
use Symfony\Component\Cache\Adapter\AbstractAdapter;

/**
 * Dependency direction of the package: one rule per namespace of src/, each listing what it may depend on, plus the
 * WordPress and OTel SDK bans (the OpenTelemetry bridge alone reaches the OTel API). Class dependencies only; functions, constants and globals are covered
 * by DisallowedWordPressSymbolsRule. PHP's own classes are ignored (ignore_built_in_classes).
 * Exception may be used from every namespace. Bootstrap and Container, the composition root, may depend on
 * everything but the Monolog namespace, which only the site loads; nothing but Bootstrap may depend on Container,
 * and nothing on Bootstrap.
 */
final class ArchitectureRules
{
    private const string ROOT = 'n5s\WpObservability';

    public function testOnlyTheAdapterKnowsWordPress(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace(self::ROOT))
            ->excluding(
                $this->layer('Collector'),
                $this->layer('Hook'),
                Selector::classname(ServerTimingEmitter::class),
                Selector::classname(CronScheduler::class),
                Selector::classname(FlushCommand::class),
            )
            ->shouldNot()
            ->dependOn()
            ->classes(Selector::inNamespace('n5s\WpHookKit'), $this->wordPress(), $this->wpCli())
            ->because('Only Collector, Hook, ServerTimingEmitter, CronScheduler and FlushCommand may reference WordPress, WP-CLI or wp-hook-kit: the rest of the package runs without WordPress.');
    }

    public function testClockDependsOnNothing(): Rule
    {
        return PHPat::rule()
            ->classes($this->layer('Clock'))
            ->canOnly()
            ->dependOn()
            ->classes($this->layer('Clock'))
            ->because('Clock may depend on nothing.');
    }

    public function testExceptionDependsOnPsrLog(): Rule
    {
        return PHPat::rule()
            ->classes($this->layer('Exception'))
            ->canOnly()
            ->dependOn()
            // psr/log: the exception of an unknown log level extends PSR-3's own.
            ->classes($this->layer('Exception'), Selector::inNamespace('Psr\Log'))
            ->because('Exception may depend on psr/log only: every namespace may use it.');
    }

    public function testTraceDependsOnClock(): Rule
    {
        return PHPat::rule()
            ->classes($this->layer('Trace'))
            ->canOnly()
            ->dependOn()
            ->classes(
                $this->layer('Trace'),
                $this->layer('Clock'),
                $this->layer('Component'),
                // URL redaction, for the attributes and the messages third-party code and errors export.
                $this->layer('Http'),
                $this->layer('Exception'),
                // symfony/polyfill-time (Time\Duration), a runtime dependency of the model.
                Selector::inNamespace('Time'),
            )
            ->because('Trace, the span model, may depend on Clock, on Component (the frames of a captured error) and on Http (the redaction of what it exports) only.');
    }

    public function testLogsDependsOnTraceAndPsrLog(): Rule
    {
        return PHPat::rule()
            ->classes($this->layer('Logs'))
            ->canOnly()
            ->dependOn()
            ->classes(
                $this->layer('Logs'),
                $this->layer('Trace'),
                $this->layer('Clock'),
                $this->layer('Exception'),
                Selector::classname(Rescue::class),
                Selector::inNamespace('Psr\Log'),
            )
            ->because('Logs, the log record model, may depend on Trace, Clock, Rescue and psr/log only.');
    }

    public function testMetricsDependsOnTraceAndClock(): Rule
    {
        return PHPat::rule()
            ->classes($this->layer('Metrics'))
            ->excluding(Selector::classname(CustomMeter::class))
            ->canOnly()
            ->dependOn()
            ->classes($this->layer('Metrics'), $this->layer('Trace'), $this->layer('Clock'), $this->layer('Exception'))
            ->because('Metrics, the metric model, may depend on Trace and Clock only.');
    }

    public function testCustomMeterDependsOnMetricsAndRescue(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::classname(CustomMeter::class))
            ->canOnly()
            ->dependOn()
            ->classes(
                $this->layer('Metrics'),
                $this->layer('Trace'),
                $this->layer('Clock'),
                $this->layer('Exception'),
                Selector::classname(Rescue::class),
            )
            ->because('CustomMeter, the meter third-party code calls, may depend on Metrics, Trace, Clock and Rescue only: it is the one class of Metrics that contains a failure.');
    }

    public function testConfigurationDependsOnTrace(): Rule
    {
        return PHPat::rule()
            ->classes($this->layer('Configuration'))
            ->canOnly()
            ->dependOn()
            ->classes($this->layer('Configuration'), $this->layer('Trace'), $this->layer('Exception'))
            ->because('Configuration may depend on Trace only.');
    }

    public function testRequestDependsOnTrace(): Rule
    {
        return PHPat::rule()
            ->classes($this->layer('Request'))
            ->canOnly()
            ->dependOn()
            ->classes($this->layer('Request'), $this->layer('Trace'), $this->layer('Exception'))
            ->because('Request may depend on Trace only.');
    }

    public function testPhaseDependsOnNothing(): Rule
    {
        return PHPat::rule()
            ->classes($this->layer('Phase'))
            ->canOnly()
            ->dependOn()
            ->classes($this->layer('Phase'), $this->layer('Exception'))
            ->because('Phase, the phase vocabulary, may depend on nothing.');
    }

    public function testTransactionDependsOnNothing(): Rule
    {
        return PHPat::rule()
            ->classes($this->layer('Transaction'))
            ->canOnly()
            ->dependOn()
            ->classes($this->layer('Transaction'), $this->layer('Exception'))
            ->because('Transaction, the root naming, may depend on nothing.');
    }

    public function testDatabaseDependsOnNothing(): Rule
    {
        return PHPat::rule()
            ->classes($this->layer('Database'))
            ->canOnly()
            ->dependOn()
            ->classes($this->layer('Database'), $this->layer('Exception'))
            ->because('Database may depend on nothing.');
    }

    public function testHttpDependsOnNothing(): Rule
    {
        return PHPat::rule()
            ->classes($this->layer('Http'))
            ->canOnly()
            ->dependOn()
            ->classes($this->layer('Http'), $this->layer('Exception'))
            ->because('Http may depend on nothing.');
    }

    public function testComponentDependsOnNothing(): Rule
    {
        return PHPat::rule()
            ->classes($this->layer('Component'))
            ->canOnly()
            ->dependOn()
            ->classes($this->layer('Component'), $this->layer('Exception'))
            ->because('Component may depend on nothing.');
    }

    public function testErrorHandlerDependsOnNothing(): Rule
    {
        return PHPat::rule()
            ->classes($this->layer('ErrorHandler'))
            ->canOnly()
            ->dependOn()
            ->classes($this->layer('ErrorHandler'), $this->layer('Exception'))
            ->because('ErrorHandler, the PHP handlers, may depend on nothing: what a captured error becomes is the listeners\' job.');
    }

    public function testHookDependsOnRescueWpHookKitAndWpCli(): Rule
    {
        return PHPat::rule()
            ->classes($this->layer('Hook'))
            ->canOnly()
            ->dependOn()
            ->classes(
                $this->layer('Hook'),
                $this->layer('Exception'),
                Selector::classname(Rescue::class),
                Selector::inNamespace('n5s\WpHookKit'),
                $this->wpCli(),
            )
            ->because('Hook, the seam to WordPress hooks, may depend on Rescue, wp-hook-kit and WP-CLI only.');
    }

    public function testCollectorDependsOnTheProducerNamespaces(): Rule
    {
        return PHPat::rule()
            ->classes($this->layer('Collector'))
            ->canOnly()
            ->dependOn()
            ->classes(
                $this->layer('Collector'),
                $this->layer('Trace'),
                $this->layer('Clock'),
                $this->layer('Request'),
                $this->layer('Hook'),
                $this->layer('Phase'),
                $this->layer('Transaction'),
                $this->layer('Database'),
                $this->layer('Http'),
                $this->layer('Component'),
                $this->layer('Logs'),
                // The instruments a collector records into, beside its spans.
                $this->layer('Metrics'),
                $this->layer('ErrorHandler'),
                $this->layer('Exception'),
                // What contains a listener or a call that runs outside any hook callback.
                Selector::classname(Rescue::class),
                // The trace context the HTTP and WP-CLI collectors write out: the propagator, by name, not the layer,
                // which holds MetaEmitter.
                Selector::classname(TraceContextPropagator::class),
                Selector::inNamespace('Psr\Log'),
                $this->wordPress(),
                $this->wpCli(),
            )
            ->because('Collector may depend on Trace, Clock, Request, Hook, Phase, Transaction, Database, Http, Component, Logs, Metrics, ErrorHandler, Rescue, TraceContextPropagator, psr/log, WordPress and WP-CLI only.');
    }

    public function testServerTimingDependsOnTrace(): Rule
    {
        return PHPat::rule()
            ->classes($this->layer('ServerTiming'))
            ->excluding(Selector::classname(ServerTimingEmitter::class))
            ->canOnly()
            ->dependOn()
            ->classes($this->layer('ServerTiming'), $this->layer('Trace'), $this->layer('Exception'))
            ->because('ServerTiming may depend on Trace only.');
    }

    public function testServerTimingEmitterDependsOnHook(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::classname(ServerTimingEmitter::class))
            ->canOnly()
            ->dependOn()
            ->classes(
                $this->layer('ServerTiming'),
                $this->layer('Trace'),
                $this->layer('Hook'),
                $this->layer('Exception'),
            )
            ->because('ServerTimingEmitter, the WordPress side of ServerTiming, may also depend on Hook.');
    }

    public function testPropagationDependsOnTrace(): Rule
    {
        return PHPat::rule()
            ->classes($this->layer('Propagation'))
            ->excluding(Selector::classname(MetaEmitter::class))
            ->canOnly()
            ->dependOn()
            ->classes($this->layer('Propagation'), $this->layer('Trace'), $this->layer('Exception'))
            ->because('Propagation, the trace context the package sends out (to the browser, to the services it calls, to child processes), may depend on Trace only.');
    }

    public function testMetaEmitterDependsOnHook(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::classname(MetaEmitter::class))
            ->canOnly()
            ->dependOn()
            ->classes(
                $this->layer('Propagation'),
                $this->layer('Trace'),
                $this->layer('Request'),
                $this->layer('Hook'),
                $this->layer('Exception'),
            )
            ->because('MetaEmitter, the WordPress side of Propagation, may also depend on Request and Hook.');
    }

    public function testExportDependsOnTraceAndPsrHttp(): Rule
    {
        return PHPat::rule()
            ->classes($this->layer('Export'))
            ->excluding(Selector::classname(ExporterOptions::class))
            ->canOnly()
            ->dependOn()
            ->classes(
                $this->layer('Export'),
                $this->layer('Trace'),
                $this->layer('Logs'),
                $this->layer('Metrics'),
                $this->layer('Component'),
                $this->layer('Http'),
                $this->layer('Clock'),
                $this->layer('Exception'),
                Selector::classname(Rescue::class),
                Selector::inNamespace('Psr\Http'),
            )
            ->because('Export may depend on Trace, Logs, Metrics, Component, Http, Clock, Rescue and the PSR HTTP interfaces only.');
    }

    public function testExporterOptionsDependsOnConfiguration(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::classname(ExporterOptions::class))
            ->canOnly()
            ->dependOn()
            ->classes($this->layer('Export'), $this->layer('Configuration'), $this->layer('Exception'))
            ->because('ExporterOptions, which decides what a boot exports, may depend on Export and Configuration only: it is the one class of Export that reads the configuration.');
    }

    public function testSpoolDependsOnExport(): Rule
    {
        return PHPat::rule()
            ->classes($this->layer('Spool'))
            ->excluding(Selector::classname(CronScheduler::class), Selector::classname(FlushCommand::class), Selector::classname(RedisSpool::class))
            ->canOnly()
            ->dependOn()
            ->classes(
                $this->layer('Spool'),
                $this->layer('Export'),
                $this->layer('Clock'),
                $this->layer('Exception'),
                Selector::classname(Rescue::class),
                // The store's own lines, through the logger LoggerAwareInterface hands it.
                Selector::inNamespace('Psr\Log'),
            )
            ->because('Spool, the path through a buffer that a drain empties, may depend on Export, Clock, Rescue and psr/log only.');
    }

    /**
     * ext-redis's \Redis and \RedisException are not covered: phpat takes them for built-in classes
     * (ignore_built_in_classes), whether the extension is loaded or PHPStan knows them from its stubs.
     */
    public function testRedisSpoolDependsOnSpoolAndPredis(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::classname(RedisSpool::class))
            ->canOnly()
            ->dependOn()
            ->classes(
                $this->layer('Spool'),
                Selector::classname(Signal::class),
                $this->layer('Clock'),
                $this->layer('Exception'),
                Selector::inNamespace('Psr\Log'),
                Selector::inNamespace('Predis'),
                // fromDsn()'s connection, and what symfony/cache's lazy client throws when it cannot connect.
                Selector::classname(AbstractAdapter::class),
                Selector::classname(CacheException::class),
            )
            ->because('RedisSpool, the spool on Redis, may depend on Spool, Signal, Clock, psr/log, Predis, symfony/cache\'s AbstractAdapter and PSR-6\'s CacheException only.');
    }

    public function testOnlyRedisSpoolNamesPredisOrSymfonyCache(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace(self::ROOT))
            // The PHPStan tools name them to select them.
            ->excluding(Selector::classname(RedisSpool::class), $this->layer('Tools'))
            ->shouldNot()
            ->dependOn()
            ->classes(Selector::inNamespace('Predis'), Selector::inNamespace('Symfony\Component\Cache'), Selector::inNamespace('Psr\Cache'))
            ->because('predis/predis and symfony/cache are optional: only RedisSpool may name one of their classes.');
    }

    public function testCronSchedulerDependsOnHook(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::classname(CronScheduler::class))
            ->canOnly()
            ->dependOn()
            ->classes($this->layer('Spool'), Selector::classname(HooksInterface::class), $this->wordPress())
            ->because('CronScheduler, the WP-Cron side of the spool, may depend on Spool, the hook seam and WordPress only.');
    }

    public function testFlushCommandDependsOnWpCli(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::classname(FlushCommand::class))
            ->canOnly()
            ->dependOn()
            ->classes(
                $this->layer('Spool'),
                // The signals its lines name.
                Selector::classname(Signal::class),
                Selector::classname(WpCliHooksInterface::class),
                Selector::classname(ExceptionInterface::class),
                Selector::classname(Rescue::class),
                $this->wpCli(),
            )
            ->because('FlushCommand, the WP-CLI side of the spool, may depend on Spool, Signal, the WP-CLI hook seam, Rescue and WP-CLI only.');
    }

    public function testNothingButTheBootDependsOnSpool(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace(self::ROOT))
            // The two PHPStan tools name the spool's two adapter classes to select them.
            ->excluding(
                $this->layer('Spool'),
                Selector::classname(Bootstrap::class),
                Selector::classname(Container::class),
                Selector::classname(Options::class),
                Selector::classname(self::class),
                Selector::classname(DisallowedWordPressSymbolsRule::class),
            )
            ->shouldNot()
            ->dependOn()
            ->classes($this->layer('Spool'))
            ->because('The spool is wired by the boot alone (Bootstrap, Container, Options): Export never names it, so a boot without a spool loads none of its classes.');
    }

    public function testRescueDependsOnPsrLog(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::classname(Rescue::class))
            ->canOnly()
            ->dependOn()
            ->classes($this->layer('Exception'), Selector::inNamespace('Psr\Log'))
            ->because('Rescue may depend on psr/log only.');
    }

    public function testObservabilityDependsOnTheModelAndTheSeams(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::classname(Observability::class))
            ->canOnly()
            ->dependOn()
            ->classes(
                $this->layer('Trace'),
                $this->layer('Clock'),
                // The collectors it hands the site's calls to, and their registry: no other collector.
                Selector::classname(Collectors::class),
                Selector::classname(CustomCollector::class),
                Selector::classname(ErrorCollector::class),
                Selector::classname(ExceptionDataFactory::class),
                // The meter it hands the site's measurements to: no other class of the metric model.
                Selector::classname(CustomMeter::class),
                $this->layer('Hook'),
                $this->layer('Transaction'),
                $this->layer('Logs'),
                $this->layer('Exception'),
                Selector::classname(Rescue::class),
                Selector::inNamespace('Psr\Log'),
            )
            ->because('Observability, the API of the site\'s code, may depend on Trace, Clock, the collector registry, CustomCollector, ErrorCollector, ExceptionDataFactory, CustomMeter, Hook, Transaction, Logs, Rescue and psr/log only.');
    }

    public function testShutdownHandlerDependsOnTheModelAndTheEnds(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::classname(ShutdownHandler::class))
            ->canOnly()
            ->dependOn()
            ->classes(
                $this->layer('Trace'),
                $this->layer('Logs'),
                $this->layer('Transaction'),
                $this->layer('ErrorHandler'),
                // The collectors that have something to close at the end of the request: no other collector.
                Selector::classname(CustomCollector::class),
                Selector::classname(DropinCollector::class),
                Selector::classname(PhaseCollector::class),
                Selector::classname(SqlCollector::class),
                Selector::classname(ErrorCollector::class),
                // The export budget and the three exporters, whose losses it reports: nothing else of the export.
                Selector::classname(Deadline::class),
                Selector::classname(LogRecordExporter::class),
                Selector::classname(SpanExporter::class),
                Selector::classname(MetricExporter::class),
                Selector::classname(Meter::class),
                Selector::classname(RequestContext::class),
                Selector::classname(Configurator::class),
                Selector::classname(Rescue::class),
            )
            ->because('ShutdownHandler, the final step of the request, may depend on Trace, Logs, Transaction, ErrorHandler, the five collectors that have an end, the export budget and the three exporters, the meter, RequestContext, the OpenTelemetry bridge\'s Configurator and Rescue only.');
    }

    public function testNothingButContainerDependsOnShutdownHandler(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace(self::ROOT))
            // The PHPStan tools name ShutdownHandler to select it.
            ->excluding(Selector::classname(ShutdownHandler::class), Selector::classname(Container::class), $this->layer('Tools'))
            ->shouldNot()
            ->dependOn()
            ->classes(Selector::classname(ShutdownHandler::class))
            ->because('ShutdownHandler is built by Container alone, once per boot, and registered by the boot: nothing else may depend on it.');
    }

    public function testOptionsDependsOnLogsSpoolAndPsr(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::classname(Options::class))
            ->canOnly()
            ->dependOn()
            ->classes(
                $this->layer('Exception'),
                Selector::classname(Channel::class),
                Selector::classname(Severity::class),
                Selector::classname(SpoolInterface::class),
                Selector::inNamespace('Psr\Log'),
                Selector::inNamespace('Psr\Http\Client'),
                Selector::inNamespace('Psr\Http\Message'),
            )
            ->because('Options, what the site stated through Bootstrap, may depend on the log channels and severities, the spool\'s interface, psr/log and the PSR HTTP interfaces only: the values the site gives.');
    }

    public function testNothingButTheBootDependsOnOptions(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace(self::ROOT))
            // The PHPStan tools name Options to select it.
            ->excluding(Selector::classname(Options::class), Selector::classname(Bootstrap::class), Selector::classname(Container::class), $this->layer('Tools'))
            ->shouldNot()
            ->dependOn()
            ->classes(Selector::classname(Options::class))
            ->because('Options is built by Bootstrap and read by Container, once per boot: nothing else may depend on it.');
    }

    public function testNothingButBootstrapDependsOnContainer(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace(self::ROOT))
            // The PHPStan tools name Container to select it.
            ->excluding(Selector::classname(Container::class), Selector::classname(Bootstrap::class), $this->layer('Tools'))
            ->shouldNot()
            ->dependOn()
            ->classes(Selector::classname(Container::class))
            ->because('Container builds the objects of one boot for Bootstrap alone: nothing else may depend on it.');
    }

    public function testOpenTelemetryDependsOnTraceAndTheOtelApi(): Rule
    {
        return PHPat::rule()
            ->classes($this->layer('OpenTelemetry'))
            ->canOnly()
            ->dependOn()
            ->classes(
                $this->layer('OpenTelemetry'),
                $this->layer('Trace'),
                $this->layer('Clock'),
                // The collector its spans are recorded through, and the builder of their exception events.
                Selector::classname(CustomCollector::class),
                Selector::classname(ExceptionDataFactory::class),
                // The meter and instruments its meters record through: no other class of the metric model.
                Selector::classname(CustomMeter::class),
                Selector::classname(CustomCounter::class),
                Selector::classname(CustomHistogram::class),
                $this->layer('Exception'),
                Selector::classname(Rescue::class),
                // The logger handed to the API for its own messages.
                Selector::inNamespace('Psr\Log'),
                Selector::inNamespace('OpenTelemetry\API'),
                Selector::inNamespace('OpenTelemetry\Context'),
            )
            ->because('OpenTelemetry, the optional bridge, may depend on Trace, Clock, CustomCollector, ExceptionDataFactory, CustomMeter and its instruments, Rescue, psr/log and the OTel API and context only: never the SDK.');
    }

    public function testMonologDependsOnObservabilityLogsAndTrace(): Rule
    {
        return PHPat::rule()
            ->classes($this->layer('Monolog'))
            ->canOnly()
            ->dependOn()
            ->classes(
                $this->layer('Monolog'),
                $this->layer('Logs'),
                $this->layer('Trace'),
                $this->layer('Exception'),
                Selector::classname(Observability::class),
                // The Monolog handler's default level.
                Selector::inNamespace('Psr\Log'),
                Selector::inNamespace('Monolog'),
            )
            ->because('Monolog, the processor and the Monolog handler of the site\'s Monolog logger, may depend on Observability, Logs, Trace, psr/log and Monolog only.');
    }

    public function testOnlyMonologNamesMonolog(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace(self::ROOT))
            ->excluding($this->layer('Monolog'))
            ->shouldNot()
            ->dependOn()
            ->classes(Selector::inNamespace('Monolog'))
            ->because('monolog/monolog is optional: only the Monolog namespace may name one of its classes.');
    }

    public function testNothingDependsOnBootstrap(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace(self::ROOT))
            // The PHPStan tools name Bootstrap to select it.
            ->excluding(Selector::classname(Bootstrap::class), $this->layer('Tools'))
            ->shouldNot()
            ->dependOn()
            ->classes(Selector::classname(Bootstrap::class))
            ->because('Bootstrap is the composition root: nothing may depend on it.');
    }

    public function testNothingDependsOnMonolog(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace(self::ROOT))
            ->excluding($this->layer('Monolog'))
            ->shouldNot()
            ->dependOn()
            ->classes($this->layer('Monolog'))
            ->because('The Monolog namespace is the site\'s to load: the package never loads it, so it never needs monolog/monolog.');
    }

    public function testNothingDependsOnTheOtelSdk(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace(self::ROOT))
            // The bridge's own rule lets it reach the API and the context, and nothing else of OTel.
            ->excluding($this->layer('OpenTelemetry'))
            ->shouldNot()
            ->dependOn()
            ->classes(Selector::inNamespace('OpenTelemetry'), Selector::inNamespace('Opentelemetry'))
            ->because('The OTel SDK and the generated protobuf classes are dev dependencies, for tests only; the API is the OpenTelemetry bridge\'s alone.');
    }

    private function layer(string $namespace): SelectorInterface
    {
        return Selector::inNamespace(self::ROOT . '\\' . $namespace);
    }

    private function wordPress(): SelectorInterface
    {
        return Selector::withFilepath('#[/\\\\]php-stubs[/\\\\]wordpress-stubs[/\\\\]#', true);
    }

    /**
     * Every package under vendor/wp-cli/: WP-CLI and the packages it ships with (php-cli-tools' cli\ classes,
     * Mustache, Spyc), all fatal outside WP-CLI. Anchored on vendor/ so that tests/fixtures/wp-cli/ never matches;
     * PHPStan names a class file the way Composer's autoloader does, vendor/composer/../wp-cli/…, hence the optional
     * segment. Classes only, like every phpat selector: their functions are DisallowedWordPressSymbolsRule's job.
     */
    private function wpCli(): SelectorInterface
    {
        return Selector::withFilepath('#[/\\\\]vendor[/\\\\](composer[/\\\\]\.\.[/\\\\])?wp-cli[/\\\\]#', true);
    }
}
