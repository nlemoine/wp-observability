<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Collector;

use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\BacktraceFactory;
use n5s\WpObservability\Collector\MailCollector;
use n5s\WpObservability\Logs\ChannelLogger;
use n5s\WpObservability\Logs\Logger;
use n5s\WpObservability\Logs\LogRecord;
use n5s\WpObservability\Logs\Severity;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Tests\Support\RecordingHooks;
use n5s\WpObservability\Tests\Support\RecordingLogRecordProcessor;
use n5s\WpObservability\Trace\ExceptionMessageSanitizer;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MailCollectorTest extends TestCase
{
    private RecordingHooks $hooks;

    private RecordingLogRecordProcessor $processor;

    private ChannelLogger $channels;

    public static function setUpBeforeClass(): void
    {
        // Without WordPress (composer test:unit) WP_Error is this stub; under Mantle the real one.
        require_once \dirname(__DIR__, 2) . '/Support/stubs/wordpress.php';
    }

    protected function setUp(): void
    {
        $this->hooks = new RecordingHooks();
        $clock = new TestClock(10_000_000_000);
        $tracer = new Tracer($clock, TraceId::generate(), true);
        $tracer->startSpan('POST', SpanKind::Server);
        $logger = new Logger();
        $this->processor = new RecordingLogRecordProcessor();
        $logger->addLogRecordProcessor($this->processor);
        $this->channels = new ChannelLogger(new Rescue(), $clock, $logger, $tracer);
        $this->collector()->register($tracer);
    }

    private function collector(bool $messages = true): MailCollector
    {
        return new MailCollector($this->hooks, $this->channels, new BacktraceFactory(), new ExceptionMessageSanitizer($messages));
    }

    /** @return list<LogRecord> */
    private function records(): array
    {
        $this->channels->end();

        return $this->processor->records;
    }

    /** What wp_mail() builds: PHPMailer's message, and every part of the mail as the error's data. */
    private function error(string $message = 'SMTP Error: Could not connect to SMTP host.'): \WP_Error
    {
        return new \WP_Error('wp_mail_failed', $message, [
            'to' => ['planted-recipient@example.org'],
            'subject' => 'planted-subject',
            'message' => 'planted-body',
            'headers' => ['X-Planted: planted-header'],
            'attachments' => ['/tmp/planted-attachment.pdf'],
            'phpmailer_exception_code' => 2,
        ]);
    }

    #[Test]
    public function itListensFirstToTheFailureWithOneArgument(): void
    {
        $this->assertSame([\PHP_INT_MIN], $this->hooks->priorities('wp_mail_failed'));
        $this->assertSame([1], $this->hooks->acceptedArgs('wp_mail_failed'));
    }

    #[Test]
    public function aFailedMailIsOneErrorOfTheMailChannel(): void
    {
        $this->hooks->fire('wp_mail_failed', null, $this->error());

        $records = $this->records();
        $this->assertCount(1, $records);
        $this->assertSame('mail', $records[0]->scopeName);
        $this->assertSame(Severity::Error, $records[0]->severity);
        $this->assertSame('wp_mail_failed: SMTP Error: Could not connect to SMTP host.', $records[0]->body);
        $this->assertSame(['error.type' => 'wp_mail_failed'], $records[0]->attributes->toArray(), 'no component owns a test file: no caller');
    }

    #[Test]
    public function theMailItselfNeverLeaves(): void
    {
        $this->hooks->fire('wp_mail_failed', null, $this->error());

        $exported = \serialize($this->records());

        $this->assertStringNotContainsString('planted', $exported);
    }

    #[Test]
    public function theMessageGoesThroughTheMessageRule(): void
    {
        $this->hooks->fire('wp_mail_failed', null, $this->error('<strong>SMTP Error</strong>: see https://user:secret@smtp.example.org/?token=planted'));

        $body = $this->records()[0]->body;

        $this->assertStringStartsWith('wp_mail_failed: SMTP Error: see https://', $body);
        $this->assertStringNotContainsString('secret', $body);
        $this->assertStringNotContainsString('planted', $body);
        $this->assertStringNotContainsString('<strong>', $body);
    }

    #[Test]
    public function withoutMessagesTheBodyIsTheCode(): void
    {
        $hooks = new RecordingHooks();
        $tracer = new Tracer(new TestClock(1), TraceId::generate(), true);
        $tracer->startSpan('POST');
        (new MailCollector($hooks, $this->channels, new BacktraceFactory(), new ExceptionMessageSanitizer(false)))->register($tracer);

        $hooks->fire('wp_mail_failed', null, $this->error());

        $this->assertSame('wp_mail_failed', $this->records()[0]->body);
    }

    #[Test]
    public function oneReasonIsOneRecordWithItsCountAndAnotherReasonAnother(): void
    {
        $this->hooks->fire('wp_mail_failed', null, $this->error('one'));
        $this->hooks->fire('wp_mail_failed', null, $this->error('one'));
        $this->hooks->fire('wp_mail_failed', null, $this->error('two'));
        $this->hooks->fire('wp_mail_failed', null, new \WP_Error('other_code', 'one'));

        $records = $this->records();

        $this->assertSame(['wp_mail_failed: one', 'wp_mail_failed: two', 'other_code: one'], \array_map(static fn (LogRecord $record): string => $record->body, $records));
        $this->assertSame(2, $records[0]->attributes->get('log_count'));
    }

    #[Test]
    public function theCodeAndTheMessageAreKeptApartInTheKey(): void
    {
        $this->hooks->fire('wp_mail_failed', null, new \WP_Error('a', 'bc'));
        $this->hooks->fire('wp_mail_failed', null, new \WP_Error('ab', 'c'));

        $this->assertCount(2, $this->records());
    }

    #[Test]
    public function anErrorWithoutCodeIsTypedOther(): void
    {
        $this->hooks->fire('wp_mail_failed', null, new \WP_Error());

        $records = $this->records();

        $this->assertSame('_OTHER', $records[0]->attributes->get('error.type'));
        $this->assertSame('_OTHER', $records[0]->body);
    }

    #[Test]
    public function anIntegerCodeIsWrittenAsAString(): void
    {
        $this->hooks->fire('wp_mail_failed', null, new \WP_Error(42, 'answer'));

        $this->assertSame('42', $this->records()[0]->attributes->get('error.type'));
    }

    #[Test]
    public function aCodeThatIsASentenceIsTypedOther(): void
    {
        $this->hooks->fire('wp_mail_failed', null, new \WP_Error('Mail to planted@example.com failed: https://user:planted@smtp.example.com/?token=planted', 'x'));

        $records = $this->records();

        $this->assertSame('_OTHER', $records[0]->attributes->get('error.type'));
        $this->assertSame('_OTHER: x', $records[0]->body);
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
        $this->hooks->fire('wp_mail_failed', null, new \WP_Error('wp_mail_failed', $message));

        $records = $this->records();

        $this->assertCount(1, $records);
        $this->assertSame('wp_mail_failed', $records[0]->body);
    }

    /** @return iterable<string, array{mixed}> */
    public static function notErrors(): iterable
    {
        yield 'null' => [null];
        yield 'a string' => ['wp_mail_failed'];
        yield 'an array' => [['code' => 'wp_mail_failed']];
        yield 'an object' => [new \stdClass()];
    }

    #[Test]
    #[DataProvider('notErrors')]
    public function aValueThatIsNoErrorDoesNothing(mixed $value): void
    {
        $this->hooks->fire('wp_mail_failed', null, $value);

        $this->assertSame([], $this->records());
    }

    #[Test]
    public function aFiringWithoutArgumentDoesNothing(): void
    {
        $this->hooks->fire('wp_mail_failed');

        $this->assertSame([], $this->records());
    }
}
