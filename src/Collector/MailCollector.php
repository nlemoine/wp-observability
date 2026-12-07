<?php

declare(strict_types=1);

namespace n5s\WpObservability\Collector;

use n5s\WpObservability\Hook\HooksInterface;
use n5s\WpObservability\Logs\Channel;
use n5s\WpObservability\Logs\ChannelLogger;
use n5s\WpObservability\Logs\Severity;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\ErrorType;
use n5s\WpObservability\Trace\ExceptionMessageSanitizer;
use n5s\WpObservability\Trace\Tracer;

/**
 * wp_mail(): each wp_mail_failed is a failure of the mail channel, at the Error severity, attributed to the code that
 * called wp_mail(). Built only when the channel is on. Read first on the action, before a later callback changes the
 * error, and only its code and message: never its data, which holds the recipients, the subject, the body, the headers
 * and the attachments. PHPMailer's text goes through the message rule, and leaves the host with what it quotes (a
 * recipient's address). A value that is no WP_Error does nothing. After Wonolog's MailerListener and cboxdk's
 * MailInstrumentation.
 */
final readonly class MailCollector implements CollectorInterface
{
    /** The function that fires the action: its frames are the mail subsystem, not its caller. */
    private const array INFRASTRUCTURE_FUNCTIONS = ['wp_mail'];

    public function __construct(
        private HooksInterface $hooks,
        private ChannelLogger $logger,
        private BacktraceFactory $backtraces,
        private ExceptionMessageSanitizer $sanitizer,
    ) {
    }

    public function register(Tracer $tracer): void
    {
        $this->hooks->addAction('wp_mail_failed', function (mixed $error = null): void {
            $this->log($error);
        }, \PHP_INT_MIN, 1);
    }

    private function log(mixed $error): void
    {
        if (!$error instanceof \WP_Error) {
            return;
        }
        $type = ErrorType::fromCode($error->get_error_code());
        // A message that is no string is none.
        $message = $error->get_error_message();
        $message = \is_string($message) ? $this->sanitizer->sanitize($message) : '';
        $key = $type . "\0" . $message;
        // A repeat costs no backtrace.
        if ($this->logger->increment(Channel::Mail, $key)) {
            return;
        }
        $body = $message === '' ? $type : $type . ': ' . $message;
        $attributes = ['error.type' => $type, ...$this->backtraces->create([], self::INFRASTRUCTURE_FUNCTIONS)->getAttributes()];
        $this->logger->log(Channel::Mail, Severity::Error, $body, Attributes::create($attributes), $key);
    }
}
