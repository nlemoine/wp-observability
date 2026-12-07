<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Integration;

use ColinODell\PsrTestLogger\TestLogger;
use Mantle\Testkit\TestCase;
use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\BacktraceFactory;
use n5s\WpObservability\Collector\MailCollector;
use n5s\WpObservability\Hook\WpHookKitHooks;
use n5s\WpObservability\Logs\ChannelLogger;
use n5s\WpObservability\Logs\Logger;
use n5s\WpObservability\Rescue;
use n5s\WpObservability\Tests\Support\RecordingLogRecordProcessor;
use n5s\WpObservability\Trace\ExceptionMessageSanitizer;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\Test;

/**
 * A real wp_mail() that fails, on Mantle's mailer: PHPMailer refuses the only recipient, so its send throws "You must
 * provide at least one recipient email address." and wp_mail() fires wp_mail_failed with the mail as the error's data.
 */
final class MailCollectorTest extends TestCase
{
    private RecordingLogRecordProcessor $processor;

    private TestLogger $logged;

    private ChannelLogger $channels;

    protected function setUp(): void
    {
        parent::setUp();
        $clock = new TestClock(10_000_000_000);
        $tracer = new Tracer($clock, TraceId::generate(), true);
        $tracer->startSpan('POST', SpanKind::Server);
        $logger = new Logger();
        $this->processor = new RecordingLogRecordProcessor();
        $logger->addLogRecordProcessor($this->processor);
        $this->logged = new TestLogger();
        $rescue = new Rescue($this->logged, rethrow: true);
        $this->channels = new ChannelLogger($rescue, $clock, $logger, $tracer);
        (new MailCollector(new WpHookKitHooks($rescue), $this->channels, new BacktraceFactory(), new ExceptionMessageSanitizer()))->register($tracer);
    }

    #[Test]
    public function aMailThatFailsIsOneRecordWithoutTheMail(): void
    {
        $sent = \wp_mail('planted-recipient', 'planted-subject', 'planted-body', ['X-Planted: planted-header']);

        $this->channels->end();

        $this->assertFalse($sent);
        $this->assertCount(1, $this->processor->records);
        $record = $this->processor->records[0];
        $this->assertSame('mail', $record->scopeName);
        $this->assertSame('error', $record->severityText);
        $this->assertSame('wp_mail_failed: You must provide at least one recipient email address.', $record->body);
        $this->assertSame('wp_mail_failed', $record->attributes->get('error.type'));
        $this->assertFalse($record->attributes->has('wp.component.type'), 'a test file belongs to no component');
        $this->assertStringNotContainsString('planted', \serialize($this->processor->records));
        $this->assertSame([], $this->logged->records);
    }

    #[Test]
    public function aMailCoreSendsIsAttributedToCore(): void
    {
        // The site's address list is the one wp_mail() refuses: core's own notification fails.
        \add_filter('wp_mail', static fn (array $mail): array => ['to' => 'planted-recipient'] + $mail);

        \wp_new_user_notification(1, null, 'admin');
        $this->channels->end();

        $this->assertCount(1, $this->processor->records);
        $attributes = $this->processor->records[0]->attributes;
        $this->assertSame('core', $attributes->get('wp.component.type'));
        $this->assertSame('wp-includes/pluggable.php', $attributes->get('code.file.path'));
        $this->assertSame('wp_new_user_notification', $attributes->get('code.function.name'), 'the caller of wp_mail(), never wp_mail() itself');
        $this->assertStringNotContainsString('planted', \serialize($this->processor->records));
    }

    #[Test]
    public function theSameFailureTwiceIsOneRecordWithItsCount(): void
    {
        \wp_mail('planted-recipient', 'one', 'body');
        \wp_mail('planted-other', 'two', 'body');

        $this->channels->end();

        $this->assertCount(1, $this->processor->records);
        $this->assertSame(2, $this->processor->records[0]->attributes->get('log_count'));
    }
}
