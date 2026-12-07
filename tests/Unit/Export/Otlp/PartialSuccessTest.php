<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Export\Otlp;

use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Export\Otlp\PartialSuccess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PartialSuccessTest extends TestCase
{
    /** The fields of the three signals, each with its protobuf spelling and another signal's field. */
    private const array FIELDS = [
        'rejectedSpans' => ['rejected_spans', 'rejectedLogRecords'],
        'rejectedLogRecords' => ['rejected_log_records', 'rejectedDataPoints'],
        'rejectedDataPoints' => ['rejected_data_points', 'rejectedSpans'],
    ];

    /**
     * The answers the span and log record exporters' tests read, for a batch of 5. In each answer, "{field}" is the
     * signal's field, "{proto}" its protobuf spelling and "{other}" another signal's field.
     *
     * @return iterable<string, array{?string, int, ?string}> the answer, the count rejected and the message kept
     */
    public static function answers(): iterable
    {
        yield 'a count as a string and a message' => ['{"partialSuccess":{"{field}":"3","errorMessage":"bad span"}}', 3, 'bad span'];
        yield 'a count as a number' => ['{"partialSuccess":{"{field}":3}}', 3, null];
        yield 'the protobuf spelling' => ['{"partial_success":{"{proto}":"2","error_message":"bad"}}', 2, 'bad'];
        yield 'the spellings mixed' => ['{"partialSuccess":{"{proto}":2,"error_message":"bad"}}', 2, 'bad'];
        yield 'the spellings mixed the other way' => ['{"partial_success":{"{field}":2,"errorMessage":"bad"}}', 2, 'bad'];
        yield 'both spellings at once: the JSON one' => ['{"partialSuccess":{"{field}":1},"partial_success":{"{proto}":4}}', 1, null];
        yield 'both spellings inside: the JSON ones' => ['{"partialSuccess":{"{field}":1,"{proto}":4,"errorMessage":"json","error_message":"proto"}}', 1, 'json'];
        yield 'one written with a fraction' => ['{"partialSuccess":{"{field}":1.0}}', 1, null];
        yield 'a null object, then the other spelling' => ['{"partialSuccess":null,"partial_success":{"{proto}":4}}', 4, null];
        yield 'a null count, then the other spelling' => ['{"partialSuccess":{"{field}":null,"{proto}":4}}', 4, null];
        yield 'a null message, then the other spelling' => ['{"partialSuccess":{"errorMessage":null,"error_message":"proto"}}', 0, 'proto'];
        yield 'leading zeros' => ['{"partialSuccess":{"{field}":"03"}}', 3, null];
        yield 'zeros only' => ['{"partialSuccess":{"{field}":"000"}}', 0, null];
        yield 'a whole number written with a fraction' => ['{"partialSuccess":{"{field}":2.0}}', 2, null];
        yield 'more than the batch: the batch' => ['{"partialSuccess":{"{field}":9}}', 5, null];
        yield 'more than the batch as digits: the batch' => ['{"partialSuccess":{"{field}":"9"}}', 5, null];
        yield 'more than the batch with more digits: the batch' => ['{"partialSuccess":{"{field}":"10"}}', 5, null];
        yield 'more than the batch with leading zeros: the batch' => ['{"partialSuccess":{"{field}":"0009"}}', 5, null];
        yield 'more than any integer, as digits' => ['{"partialSuccess":{"{field}":"99999999999999999999999"}}', 5, null];
        yield 'more than any integer, as a number' => ['{"partialSuccess":{"{field}":1e30}}', 5, null];
        yield 'past the range of a float' => ['{"partialSuccess":{"{field}":1e400}}', 5, null];
        yield 'all of them' => ['{"partialSuccess":{"{field}":"5"}}', 5, null];
        yield 'all of them as a number' => ['{"partialSuccess":{"{field}":5}}', 5, null];
        yield 'a message alone' => ['{"partialSuccess":{"errorMessage":"slow down"}}', 0, 'slow down'];
        yield 'a count of zero and a message' => ['{"partialSuccess":{"{field}":"0","errorMessage":"slow down"}}', 0, 'slow down'];
        yield 'a negative count and a message' => ['{"partialSuccess":{"{field}":-2,"errorMessage":"odd"}}', 0, 'odd'];
        yield 'a message with invalid UTF-8 alone' => ["{\"partialSuccess\":{\"errorMessage\":\"bad \xff byte\"}}", 0, "bad \u{fffd} byte"];
        yield 'a message with invalid UTF-8, the count still read' => ["{\"partialSuccess\":{\"{field}\":2,\"errorMessage\":\"bad \xff byte\"}}", 2, "bad \u{fffd} byte"];
        yield 'a count of zero alone' => ['{"partialSuccess":{"{field}":0}}', 0, null];
        yield 'an empty message' => ['{"partialSuccess":{"{field}":0,"errorMessage":""}}', 0, null];
        yield 'an empty message beside a count' => ['{"partialSuccess":{"{field}":2,"errorMessage":""}}', 2, null];
        yield 'an empty object' => ['{}', 0, null];
        yield 'an empty partial success' => ['{"partialSuccess":{}}', 0, null];
        yield 'an empty body' => ['', 0, null];
        yield 'no body' => [null, 0, null];
        yield 'text that is not JSON' => ['OK', 0, null];
        yield 'a JSON list' => ['[{"partialSuccess":{"{field}":1}}]', 0, null];
        yield 'a JSON string' => ['"rejected"', 0, null];
        yield 'a JSON number' => ['3', 0, null];
        yield 'a partial success that is not an object' => ['{"partialSuccess":"3"}', 0, null];
        yield 'a partial success that is a list' => ['{"partialSuccess":[3]}', 0, null];
        yield 'another signal\'s field' => ['{"partialSuccess":{"{other}":3}}', 0, null];
        yield 'a negative count' => ['{"partialSuccess":{"{field}":-2}}', 0, null];
        yield 'a negative count as a string' => ['{"partialSuccess":{"{field}":"-2"}}', 0, null];
        yield 'a negative count written with a fraction' => ['{"partialSuccess":{"{field}":-2.0}}', 0, null];
        yield 'below any integer, as a number' => ['{"partialSuccess":{"{field}":-1e30}}', 0, null];
        yield 'a fractional count' => ['{"partialSuccess":{"{field}":1.5}}', 0, null];
        yield 'a fractional count as a string' => ['{"partialSuccess":{"{field}":"1.5"}}', 0, null];
        yield 'a count with a sign' => ['{"partialSuccess":{"{field}":"+2"}}', 0, null];
        yield 'a count with a space' => ['{"partialSuccess":{"{field}":" 2"}}', 0, null];
        yield 'a count that is a word' => ['{"partialSuccess":{"{field}":"abc"}}', 0, null];
        yield 'a count that starts with digits' => ['{"partialSuccess":{"{field}":"2abc"}}', 0, null];
        yield 'a count that is a boolean' => ['{"partialSuccess":{"{field}":true}}', 0, null];
        yield 'a count that is an object' => ['{"partialSuccess":{"{field}":{"value":2}}}', 0, null];
        yield 'an empty count' => ['{"partialSuccess":{"{field}":""}}', 0, null];
        yield 'a message that is not a string' => ['{"partialSuccess":{"errorMessage":["slow down"]}}', 0, null];
        yield 'a message that is a number' => ['{"partialSuccess":{"errorMessage":3}}', 0, null];
        yield 'nesting under the depth' => ['{"partialSuccess":{"{field}":1},"details":[1]}', 1, null];
        yield 'nesting at the depth' => ['{"partialSuccess":{"{field}":1},"details":[[1]]}', 1, null];
        yield 'nesting past the depth' => ['{"partialSuccess":{"{field}":1},"details":[[[1]]]}', 0, null];
    }

    /** @return iterable<string, array{string, string, string, ?string, int, ?string}> */
    public static function answersPerField(): iterable
    {
        foreach (self::FIELDS as $field => [$proto, $other]) {
            foreach (self::answers() as $label => [$answer, $rejected, $message]) {
                yield $field . ': ' . $label => [$field, $proto, $other, $answer, $rejected, $message];
            }
        }
    }

    #[Test]
    #[DataProvider('answersPerField')]
    public function anAnswerGivesTheCountRejectedAndTheMessage(string $field, string $proto, string $other, ?string $answer, int $rejected, ?string $message): void
    {
        $response = $answer === null ? null : \strtr($answer, ['{field}' => $field, '{proto}' => $proto, '{other}' => $other]);

        $partialSuccess = PartialSuccess::createFromResponse($response, $field, 5);

        $this->assertSame($rejected, $partialSuccess->rejectedCount);
        $this->assertSame($message, $partialSuccess->message);
    }

    /** @return iterable<string, array{string, string}> */
    public static function protobufSpellings(): iterable
    {
        foreach (self::FIELDS as $field => [$proto]) {
            yield $field => [$field, $proto];
        }
    }

    #[Test]
    #[DataProvider('protobufSpellings')]
    public function theProtobufSpellingIsReadAlone(string $field, string $proto): void
    {
        $answer = \sprintf('{"partial_success":{"%s":"2"}}', $proto);

        $this->assertSame(2, PartialSuccess::createFromResponse($answer, $field, 5)->rejectedCount);
    }

    /** @return iterable<string, array{string, string}> a signal's field, and the field of another signal */
    public static function otherFields(): iterable
    {
        foreach (\array_keys(self::FIELDS) as $field) {
            foreach (\array_keys(self::FIELDS) as $other) {
                if ($other !== $field) {
                    yield $field . ' answered with ' . $other => [$field, $other];
                }
            }
        }
    }

    /** Every other signal's field, in both spellings, is no count. */
    #[Test]
    #[DataProvider('otherFields')]
    public function anotherSignalsFieldIsNoCount(string $field, string $other): void
    {
        $answer = \sprintf('{"partialSuccess":{"%s":3,"%s":"3"}}', $other, self::FIELDS[$other][0]);

        $this->assertSame(0, PartialSuccess::createFromResponse($answer, $field, 5)->rejectedCount);
    }

    #[Test]
    public function aBatchOfZeroRejectsNothing(): void
    {
        $this->assertSame(0, PartialSuccess::createFromResponse('{"partialSuccess":{"rejectedSpans":"3"}}', 'rejectedSpans', 0)->rejectedCount);
        $this->assertSame(0, PartialSuccess::createFromResponse('{"partialSuccess":{"rejectedSpans":3}}', 'rejectedSpans', 0)->rejectedCount);
    }

    #[Test]
    public function theLargestBatchIsCountedWhole(): void
    {
        $answer = \sprintf('{"partialSuccess":{"rejectedSpans":"%d"}}', \PHP_INT_MAX);

        $this->assertSame(\PHP_INT_MAX, PartialSuccess::createFromResponse($answer, 'rejectedSpans', \PHP_INT_MAX)->rejectedCount);
    }

    /** @return iterable<string, array{string, string}> the receiver's message, and how a line quotes it */
    public static function messages(): iterable
    {
        yield 'a line break' => ["one\ntwo", '"one\ntwo"'];
        yield 'a forged line' => ["ok\n[wp-observability] 0 span(s) lost", '"ok\n[wp-observability] 0 span(s) lost"'];
        yield 'quotes and a backslash' => ['say "hi" \\', '"say \"hi\" \\\\"'];
        yield 'a slash' => ['a/b', '"a/b"'];
        // The text after a query string goes with it (UrlRedactor::redactMessage()).
        yield 'a URL with credentials and a key' => ['refused https://user:secret@collector.test/v1/traces?key=secret by policy', '"refused https://collector.test/v1/traces"'];
        yield 'a URL kept with its path' => ['see https://docs.example/limits', '"see https://docs.example/limits"'];
        yield 'exactly 200 bytes' => [\str_repeat('b', 200), '"' . \str_repeat('b', 200) . '"'];
        yield '201 bytes' => [\str_repeat('c', 201), '"' . \str_repeat('c', 200) . '"'];
        yield '200 bytes kept' => [\str_repeat('a', 300), '"' . \str_repeat('a', 200) . '"'];
        // Quoted as Configuration::quote() does: anything but ASCII escaped, so the line stays one line of ASCII.
        yield 'cut on a character boundary' => ['a' . \str_repeat("\u{e9}", 150), '"a' . \str_repeat('\\u00e9', 99) . '"'];
        yield 'a four-byte character across the cut' => [\str_repeat('a', 198) . "\u{1f600}", '"' . \str_repeat('a', 198) . '"'];
        yield 'a four-byte character before the cut' => [\str_repeat('a', 196) . "\u{1f600}b", '"' . \str_repeat('a', 196) . '\\ud83d\\ude00"'];
        // What a byte that is not UTF-8 became when the answer was read.
        yield 'a replacement character' => ["bad \u{fffd} byte", '"bad \\ufffd byte"'];
        yield 'a line separator' => ["one\u{2028}two", '"one\\u2028two"'];
        yield 'a long message' => [\str_repeat('m', 65536), '"' . \str_repeat('m', 200) . '"'];
    }

    #[Test]
    #[DataProvider('messages')]
    public function theReceiversMessageIsRedactedCutAndQuoted(string $message, string $quoted): void
    {
        $answer = \json_encode(['partialSuccess' => ['rejectedSpans' => 1, 'errorMessage' => $message]], \JSON_THROW_ON_ERROR);

        $partialSuccess = PartialSuccess::createFromResponse($answer, 'rejectedSpans', 1);

        $this->assertSame($quoted, $partialSuccess->getQuotedMessage());
        $this->assertSame($quoted, \json_encode($partialSuccess->message, \JSON_UNESCAPED_SLASHES), 'kept redacted and cut, never raw');
    }

    /** Redacted before it is cut: a cut inside the userinfo would hide the "@" the redaction looks for. */
    #[Test]
    public function credentialsAcrossTheCutAreRedactedFirst(): void
    {
        $answer = \json_encode(['partialSuccess' => ['rejectedSpans' => 1, 'errorMessage' => \str_repeat('x', 185) . ' https://ab:secretpw@collector.test/']], \JSON_THROW_ON_ERROR);

        $partialSuccess = PartialSuccess::createFromResponse($answer, 'rejectedSpans', 1);

        // Cut before redacting, the 200 bytes would end with " https://ab:sec".
        $this->assertSame(\str_repeat('x', 185) . ' https://collec', $partialSuccess->message);
    }

    #[Test]
    public function withoutAMessageNothingIsQuoted(): void
    {
        $this->assertNull(PartialSuccess::createFromResponse('{"partialSuccess":{"rejectedSpans":1}}', 'rejectedSpans', 1)->getQuotedMessage());
    }

    #[Test]
    public function aNegativeBatchIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The number of items sent cannot be negative, -1 given.');

        PartialSuccess::createFromResponse(null, 'rejectedSpans', -1);
    }

    #[Test]
    public function anEmptyFieldIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The field of the rejected count is not empty.');

        PartialSuccess::createFromResponse(null, '', 1);
    }
}
