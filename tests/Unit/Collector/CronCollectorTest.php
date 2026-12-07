<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Collector;

use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\CronCollector;
use n5s\WpObservability\Exception\LogicException;
use n5s\WpObservability\Logs\ChannelLogger;
use n5s\WpObservability\Logs\Logger;
use n5s\WpObservability\Logs\LogRecord;
use n5s\WpObservability\Logs\Severity;
use n5s\WpObservability\Phase\Marks;
use n5s\WpObservability\Request\Constants;
use n5s\WpObservability\Request\RequestContext;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Tests\Support\RecordingHooks;
use n5s\WpObservability\Tests\Support\RecordingLogRecordProcessor;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\ExceptionMessageSanitizer;
use n5s\WpObservability\Trace\SpanId;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CronCollectorTest extends TestCase
{
    private RecordingHooks $hooks;

    private Tracer $tracer;

    private RecordingLogRecordProcessor $processor;

    public static function setUpBeforeClass(): void
    {
        // Without WordPress (composer test:unit) WP_Error is this stub; under Mantle the real one.
        require_once \dirname(__DIR__, 2) . '/Support/stubs/wordpress.php';
    }

    protected function setUp(): void
    {
        $this->processor = new RecordingLogRecordProcessor();
        $this->hooks = new RecordingHooks();
        $this->tracer = new Tracer(new TestClock(10_000_000_000), TraceId::generate(), true);
        $this->tracer->startSpan('POST', SpanKind::Server, 9_000_000_000, Attributes::create([
            'http.request.method' => 'POST',
            RequestContext::ATTRIBUTE => RequestContext::Front->value,
        ]));
    }

    private function collector(Constants $constants): CronCollector
    {
        $collector = new CronCollector(new Marks(), $this->hooks, static fn (): Constants => $constants);
        $collector->register($this->tracer);

        return $collector;
    }

    #[Test]
    public function itWatchesWpLoadedFirstWithoutTouchingWordpress(): void
    {
        $this->collector(new Constants(doingCron: true));

        $this->assertSame([\PHP_INT_MIN], $this->hooks->priorities('wp_loaded'));
        $this->assertSame([0], $this->hooks->acceptedArgs('wp_loaded'));
    }

    #[Test]
    public function outsideCronTheSnapshotIsSkipped(): void
    {
        // Neither DOING_CRON nor ALTERNATE_WP_CRON. Without WordPress, wp_get_ready_cron_jobs() does not exist:
        // reaching it would be an Error, so a silent firing proves the gate (observable under composer test:unit).
        $this->expectNotToPerformAssertions();
        $this->collector(new Constants(admin: true));

        $this->hooks->fire('wp_loaded');
    }

    #[Test]
    public function theNamerLeavesAnotherContextAlone(): void
    {
        $this->collector(new Constants(doingCron: true))->nameTransaction();

        $this->assertSame('POST', $this->tracer->getRootSpan()->getName());
    }

    #[Test]
    public function theNamerLeavesAnEndedRootAlone(): void
    {
        $this->tracer->getRootSpan()->setAttribute(RequestContext::ATTRIBUTE, RequestContext::Cron->value);
        $collector = $this->collector(new Constants(doingCron: true));
        $this->tracer->getRootSpan()->end();

        $collector->nameTransaction(); // no LogicException from updateName()

        $this->assertSame('POST', $this->tracer->getRootSpan()->getName());
    }

    #[Test]
    public function aCronRequestIsNamedCronOnce(): void
    {
        $this->tracer->getRootSpan()->setAttribute(RequestContext::ATTRIBUTE, RequestContext::Cron->value);
        $collector = $this->collector(new Constants(doingCron: true));

        $collector->nameTransaction();
        $this->assertSame('POST cron', $this->tracer->getRootSpan()->getName());

        $this->tracer->getRootSpan()->updateName('POST checkout');
        $collector->nameTransaction();
        $this->assertSame('POST checkout', $this->tracer->getRootSpan()->getName(), 'an integrator\'s later name is kept');
    }

    #[Test]
    public function theNamerCannotRunBeforeRegister(): void
    {
        $this->expectException(LogicException::class);

        (new CronCollector(new Marks(), new RecordingHooks(), static fn (): Constants => new Constants()))->nameTransaction();
    }

    /** A collector with the cron channel's recorder, which end() empties into the processor. */
    private function channel(bool $messages = true): ChannelLogger
    {
        $logger = new Logger();
        $logger->addLogRecordProcessor($this->processor);
        $channels = new ChannelLogger(new Rescue(), new TestClock(10_000_000_000), $logger, $this->tracer);
        (new CronCollector(new Marks(), $this->hooks, static fn (): Constants => new Constants(doingCron: true), $channels, new ExceptionMessageSanitizer($messages)))->register($this->tracer);

        return $channels;
    }

    /** @return list<LogRecord> */
    private function records(ChannelLogger $channels): array
    {
        $channels->end();

        return $this->processor->records;
    }

    /** What wp-cron.php gives the action: the error, the hook, and the event with its arguments planted. */
    private function fireError(string $action, mixed $error, mixed $hook = 'acme_sync'): void
    {
        $this->hooks->fire($action, null, $error, $hook, ['schedule' => 'hourly', 'args' => ['planted-argument'], 'interval' => 3600]);
    }

    #[Test]
    public function withoutTheChannelNoErrorActionIsListenedTo(): void
    {
        $this->collector(new Constants(doingCron: true));

        $this->assertFalse($this->hooks->has('cron_reschedule_event_error'));
        $this->assertFalse($this->hooks->has('cron_unschedule_event_error'));
    }

    #[Test]
    public function withTheChannelBothErrorActionsAreReadFirstWithoutTheEvent(): void
    {
        $this->channel();

        foreach (['cron_reschedule_event_error', 'cron_unschedule_event_error'] as $action) {
            $this->assertSame([\PHP_INT_MIN], $this->hooks->priorities($action));
            $this->assertSame([2], $this->hooks->acceptedArgs($action), 'the event, the third argument, is never taken');
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function errorActions(): iterable
    {
        yield 'reschedule' => ['cron_reschedule_event_error', 'reschedule'];
        yield 'unschedule' => ['cron_unschedule_event_error', 'unschedule'];
    }

    #[Test]
    #[DataProvider('errorActions')]
    public function anEventThatCannotBeRescheduledOrUnscheduledIsOneErrorOfTheCronChannel(string $action, string $operation): void
    {
        $channels = $this->channel();

        $this->fireError($action, new \WP_Error('could_not_set', 'The cron event list could not be saved.'));

        $records = $this->records($channels);
        $this->assertCount(1, $records);
        $this->assertSame('cron', $records[0]->scopeName);
        $this->assertSame(Severity::Error, $records[0]->severity);
        $this->assertSame(\sprintf('Cron %s event error for hook: acme_sync, Error code: could_not_set, Error message: The cron event list could not be saved.', $operation), $records[0]->body);
        $this->assertSame(['error.type' => 'could_not_set', 'wp.cron.hook' => 'acme_sync'], $records[0]->attributes->toArray());
        $this->assertTrue($this->tracer->getRootSpan()->getSpanId()->equals($records[0]->spanId ?? SpanId::generate()), 'fired before the event runs: the span open then');
        $this->assertStringNotContainsString('planted', \serialize($records));
    }

    #[Test]
    public function theKeyIsTheOperationTheHookAndTheCode(): void
    {
        $channels = $this->channel();

        $this->fireError('cron_reschedule_event_error', new \WP_Error('could_not_set', 'one'));
        $this->fireError('cron_reschedule_event_error', new \WP_Error('could_not_set', 'another sentence'));
        $this->fireError('cron_unschedule_event_error', new \WP_Error('could_not_set', 'one'));
        $this->fireError('cron_reschedule_event_error', new \WP_Error('invalid_schedule', 'one'));
        $this->fireError('cron_reschedule_event_error', new \WP_Error('could_not_set', 'one'), 'acme_other');

        $records = $this->records($channels);

        $this->assertCount(4, $records);
        $this->assertSame(2, $records[0]->attributes->get('log_count'), 'the message is no part of the key');
    }

    #[Test]
    public function theHookAndTheCodeAreKeptApartInTheKey(): void
    {
        $channels = $this->channel();

        $this->fireError('cron_unschedule_event_error', new \WP_Error('bc', 'one'), 'a');
        $this->fireError('cron_unschedule_event_error', new \WP_Error('c', 'one'), 'ab');

        $this->assertCount(2, $this->records($channels));
    }

    #[Test]
    public function anIntegerCodeIsWrittenAsAString(): void
    {
        $channels = $this->channel();

        $this->fireError('cron_unschedule_event_error', new \WP_Error(42, 'one'));

        $this->assertSame('42', $this->records($channels)[0]->attributes->get('error.type'));
    }

    #[Test]
    public function aNumericHookNameIsReadAsAString(): void
    {
        $channels = $this->channel();

        $this->fireError('cron_unschedule_event_error', new \WP_Error('could_not_set', 'one'), 123);

        $this->assertSame('123', $this->records($channels)[0]->attributes->get('wp.cron.hook'));
    }

    #[Test]
    public function withoutMessagesTheBodyKeepsItsFixedPart(): void
    {
        $channels = $this->channel(false);

        $this->fireError('cron_unschedule_event_error', new \WP_Error('could_not_set', 'The cron event list could not be saved.'));

        $this->assertSame('Cron unschedule event error for hook: acme_sync, Error code: could_not_set', $this->records($channels)[0]->body);
    }

    #[Test]
    public function anErrorWithoutCodeIsTypedOther(): void
    {
        $channels = $this->channel();

        $this->fireError('cron_unschedule_event_error', new \WP_Error());

        $records = $this->records($channels);
        $this->assertSame('_OTHER', $records[0]->attributes->get('error.type'));
        $this->assertSame('Cron unschedule event error for hook: acme_sync, Error code: _OTHER', $records[0]->body);
    }

    #[Test]
    public function aCodeThatIsASentenceIsTypedOther(): void
    {
        $channels = $this->channel();

        $this->fireError('cron_unschedule_event_error', new \WP_Error('Sync of planted@example.com failed at https://user:planted@api.example.com/?token=planted', 'one'));

        $records = $this->records($channels);
        $this->assertSame('_OTHER', $records[0]->attributes->get('error.type'));
        $this->assertSame('Cron unschedule event error for hook: acme_sync, Error code: _OTHER, Error message: one', $records[0]->body);
        $this->assertStringNotContainsString('planted', \serialize($records));
    }

    /** @return iterable<string, array{mixed}> */
    public static function messagesThatAreNoString(): iterable
    {
        yield 'an array' => [['first', 'second']];
        yield 'an int' => [42];
    }

    #[Test]
    #[DataProvider('messagesThatAreNoString')]
    public function aMessageThatIsNoStringIsNone(mixed $message): void
    {
        $channels = $this->channel();

        $this->fireError('cron_unschedule_event_error', new \WP_Error('could_not_set', $message));

        $records = $this->records($channels);
        $this->assertCount(1, $records);
        $this->assertSame('Cron unschedule event error for hook: acme_sync, Error code: could_not_set', $records[0]->body);
    }

    /** @return iterable<string, array{mixed, mixed}> */
    public static function badArguments(): iterable
    {
        yield 'no error' => [null, 'acme_sync'];
        yield 'an error that is a string' => ['could_not_set', 'acme_sync'];
        yield 'an error that is another object' => [new \stdClass(), 'acme_sync'];
        yield 'no hook' => ['error', null];
        yield 'a hook that is an array' => ['error', ['acme_sync']];
        yield 'a hook that is a float' => ['error', 1.5];
    }

    #[Test]
    #[DataProvider('badArguments')]
    public function badArgumentsDoNothing(mixed $error, mixed $hook): void
    {
        $channels = $this->channel();
        $error = $error === 'error' ? new \WP_Error('could_not_set', 'one') : $error;

        $this->fireError('cron_reschedule_event_error', $error, $hook);
        $this->hooks->fire('cron_unschedule_event_error');

        $this->assertSame([], $this->records($channels));
    }
}
