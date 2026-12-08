<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit;

use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Exception\ExceptionInterface;
use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Logs\Channel;
use n5s\WpObservability\Logs\Severity;
use n5s\WpObservability\Options;
use n5s\WpObservability\Tests\Support\ArraySpool;
use n5s\WpObservability\Tests\Support\DefaultOptions;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LogLevel;
use Psr\Log\NullLogger;

/**
 * What the site stated, checked, without a boot: each check's table at the value, the order in which the checks speak
 * when several options are bad, and the three values held resolved. The boot-level cases (a failure contained by
 * Rescue, the inert accessor it leaves, a disabled site checking nothing) are BootstrapTest's.
 */
final class OptionsTest extends TestCase
{
    /** The default minimums in nanoseconds: 1 ms for plugin loads, blocks and otel spans, none for the others. */
    private const array DEFAULT_MIN_DURATIONS = ['db' => 0, 'plugin' => 1_000_000, 'theme' => 0, 'block' => 1_000_000, 'custom' => 0, 'otel' => 1_000_000];

    /** @param array<string, mixed> $arguments named arguments over the defaults */
    private function options(array $arguments = []): Options
    {
        return new Options(...[...DefaultOptions::getArguments(), ...$arguments]);
    }

    /** @param array<string, mixed> $arguments */
    private function failure(array $arguments): string
    {
        try {
            $this->options($arguments);
        } catch (InvalidArgumentException $exception) {
            $this->assertInstanceOf(ExceptionInterface::class, $exception, 'the package exception');

            return $exception->getMessage();
        }
        $this->fail('The options were accepted.');
    }

    #[Test]
    public function theDefaultsAreAcceptedAndResolved(): void
    {
        $options = $this->options();

        $this->assertSame(self::DEFAULT_MIN_DURATIONS, $options->minDurations);
        $this->assertNull($options->tracePropagationTargets, 'every host');
        $this->assertSame(Severity::Debug, $options->minimumSeverity);
    }

    #[Test]
    public function theOtherOptionsAreHeldAsGiven(): void
    {
        $logger = new NullLogger();
        $errorLogger = new NullLogger();
        $gate = static fn (): bool => true;
        $client = new class implements ClientInterface {
            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                throw new \LogicException('Never sent.');
            }
        };
        $factory = new Psr17Factory();
        $spool = new ArraySpool(new TestClock(1));
        $given = [
            'logger' => $logger,
            'serverTiming' => true,
            'serverTimingGate' => $gate,
            'httpClient' => $client,
            'requestFactory' => $factory,
            'streamFactory' => $factory,
            'fastcgiFinishRequest' => false,
            'spool' => $spool,
            'sqlQueriesSampleRate' => 0.25,
            'sqlQueriesMetrics' => true,
            'spansLimit' => 7,
            'openTelemetry' => true,
            'serviceInstance' => false,
            'serviceVersion' => '1.2.3',
            'clientAddress' => true,
            'tracePropagationMeta' => true,
            'transactionNameMeta' => true,
            'exceptionMessages' => false,
            'errorHandler' => false,
            'errorLevels' => \E_WARNING,
            'errorsLimit' => 3,
            'errorLogger' => $errorLogger,
            'logChannels' => ['mail' => Channel::Mail],
        ];

        $options = $this->options($given);

        foreach ($given as $name => $value) {
            $this->assertSame($value, $options->{$name}, $name);
        }
    }

    /** @return iterable<string, array{float}> */
    public static function validRates(): iterable
    {
        yield 'zero' => [0.0];
        yield 'one' => [1.0];
        yield 'between' => [0.5];
    }

    #[Test]
    #[DataProvider('validRates')]
    public function aRateFromZeroToOneIsAccepted(float $rate): void
    {
        $this->assertSame($rate, $this->options(['sqlQueriesSampleRate' => $rate])->sqlQueriesSampleRate);
    }

    /** @return iterable<string, array{float, string}> the rate, then how the message writes it */
    public static function invalidRates(): iterable
    {
        yield 'above one' => [1.5, '1.5'];
        yield 'just above one' => [1.0000001, '1.0000001'];
        yield 'below zero' => [-0.1, '-0.1'];
        yield 'just below zero' => [-\PHP_FLOAT_EPSILON, '-2.220446049250313E-16'];
        // A cast to string would warn under PHP 8.5.
        yield 'not a number' => [\NAN, 'NAN'];
        yield 'infinity' => [\INF, 'INF'];
    }

    #[Test]
    #[DataProvider('invalidRates')]
    public function anInvalidSqlRateIsRefused(float $rate, string $written): void
    {
        $this->assertSame(\sprintf('withSqlQueriesSampleRate() takes a rate between 0 and 1, %s given.', $written), $this->failure(['sqlQueriesSampleRate' => $rate]));
    }

    /**
     * @return iterable<string, array{?float, array<string, float>, array<string, int>}> the minimum without a type, those
     *         given with a type, then each type's minimum in nanoseconds
     */
    public static function spanMinDurations(): iterable
    {
        $half = ['db' => 500_000, 'plugin' => 500_000, 'theme' => 500_000];
        $defaults = self::DEFAULT_MIN_DURATIONS;
        yield 'the defaults' => [null, [], $defaults];
        yield 'a value without a type, which lowers the plugin, block and otel defaults and raises the others' => [0.5, [], [...$half, 'block' => 500_000, 'custom' => 500_000, 'otel' => 500_000]];
        yield "a type's own value over the value without a type" => [0.5, ['db' => 2.0], [...$half, 'db' => 2_000_000, 'block' => 500_000, 'custom' => 500_000, 'otel' => 500_000]];
        yield "a type's own value of 0 over the value without a type" => [5.0, ['block' => 0.0], ['db' => 5_000_000, 'plugin' => 5_000_000, 'theme' => 5_000_000, 'block' => 0, 'custom' => 5_000_000, 'otel' => 5_000_000]];
        yield 'a value without a type of 0' => [0.0, [], ['db' => 0, 'plugin' => 0, 'theme' => 0, 'block' => 0, 'custom' => 0, 'otel' => 0]];
        yield 'rounded down to the nearest nanosecond' => [0.0000014, [], ['db' => 1, 'plugin' => 1, 'theme' => 1, 'block' => 1, 'custom' => 1, 'otel' => 1]];
        yield 'rounded up to the nearest nanosecond' => [null, ['theme' => 0.0000015], [...$defaults, 'theme' => 2]];
        yield 'more than an int holds, clamped' => [null, ['db' => 1e300], [...$defaults, 'db' => \PHP_INT_MAX]];
        yield 'PHP_INT_MAX as a float, one past the int range, clamped' => [null, ['plugin' => \PHP_INT_MAX / 1_000_000], [...$defaults, 'plugin' => \PHP_INT_MAX]];
        yield 'just under the int range, kept' => [null, ['plugin' => 9_000_000_000_000.0], [...$defaults, 'plugin' => 9_000_000_000_000_000_000]];
        yield 'a minimum for the spans a caller names' => [null, ['custom' => 0.5], [...$defaults, 'custom' => 500_000]];
        yield 'the otel default lowered to 0' => [null, ['otel' => 0.0], [...$defaults, 'otel' => 0]];
        yield 'the plugin default lowered to 0' => [null, ['plugin' => 0.0], [...$defaults, 'plugin' => 0]];
        yield 'the two types of third-party spans, each with its own value over the value without a type' => [2.0, ['custom' => 0.25, 'otel' => 5.0], ['db' => 2_000_000, 'plugin' => 2_000_000, 'theme' => 2_000_000, 'block' => 2_000_000, 'custom' => 250_000, 'otel' => 5_000_000]];
    }

    /**
     * @param array<string, float> $byType
     * @param array<string, int> $expected
     */
    #[Test]
    #[DataProvider('spanMinDurations')]
    public function eachTypeTakesItsOwnMinimumElseTheOneWithoutATypeElseItsDefault(?float $default, array $byType, array $expected): void
    {
        $this->assertSame($expected, $this->options(['spanMinDuration' => $default, 'spanMinDurations' => $byType])->minDurations);
    }

    /** @return iterable<string, array{?float, array<string, float>, string}> */
    public static function invalidSpanMinDurations(): iterable
    {
        $type = 'withSpanMinDuration() takes one of the types db, plugin, theme, block, custom, otel; "%s" given.';
        $duration = 'withSpanMinDuration() takes a duration of 0 or more milliseconds, %s given.';
        yield 'http, whose spans take their place before they end' => [null, ['http' => 1.0], \sprintf($type, 'http')];
        yield 'dropin, whose page-cache hit would vanish uncounted' => [null, ['dropin' => 1.0], \sprintf($type, 'dropin')];
        yield 'an unknown type' => [null, ['sql' => 1.0], \sprintf($type, 'sql')];
        yield 'a type in another case' => [null, ['DB' => 1.0], \sprintf($type, 'DB')];
        yield 'an unknown type after a valid one' => [null, ['db' => 1.0, 'sql' => 1.0], \sprintf($type, 'sql')];
        yield 'a negative value' => [-0.5, [], \sprintf($duration, '-0.5')];
        yield 'a negative value for a type' => [null, ['theme' => -1.0], \sprintf($duration, '-1.0')];
        yield 'the smallest negative value' => [-\PHP_FLOAT_MIN, [], \sprintf($duration, '-2.2250738585072014E-308')];
        yield 'NAN' => [\NAN, [], \sprintf($duration, 'NAN')];
        yield 'INF for a type' => [null, ['block' => \INF], \sprintf($duration, 'INF')];
        yield '-INF' => [-\INF, [], \sprintf($duration, '-INF')];
        yield 'a bad value after a valid one' => [null, ['db' => 1.0, 'block' => -1.0], \sprintf($duration, '-1.0')];
        yield 'a bad value without a type, after valid ones for types' => [-2.0, ['db' => 1.0], \sprintf($duration, '-2.0')];
        // Every type is checked before any value.
        yield 'an unknown type with a good value, after a bad value for a known type' => [null, ['db' => -1.0, 'sql' => 1.0], \sprintf($type, 'sql')];
    }

    /** @param array<string, float> $byType */
    #[Test]
    #[DataProvider('invalidSpanMinDurations')]
    public function anInvalidMinimumIsRefused(?float $default, array $byType, string $message): void
    {
        $this->assertSame($message, $this->failure(['spanMinDuration' => $default, 'spanMinDurations' => $byType]));
    }

    /** @return iterable<string, array{string}> */
    public static function validTargets(): iterable
    {
        yield 'a host name' => ['api.example.com'];
        yield 'a single label' => ['localhost'];
        yield 'capitals' => ['API.Example.COM'];
        yield 'an IPv4 address' => ['127.0.0.1'];
        yield 'an IPv6 literal' => ['[::1]'];
        yield 'a punycode name' => ['xn--bcher-kva.example'];
        yield 'a service name' => ['receiver'];
    }

    #[Test]
    #[DataProvider('validTargets')]
    public function aBareHostIsAccepted(string $target): void
    {
        $this->assertSame(['example.org', $target], $this->options(['tracePropagationTargets' => ['example.org', $target]])->tracePropagationTargets);
    }

    #[Test]
    public function theTargetsBecomeAListAndAnEmptyOneStaysEmpty(): void
    {
        $this->assertSame(['example.org', 'api.example.com'], $this->options(['tracePropagationTargets' => [3 => 'example.org', 'x' => 'api.example.com']])->tracePropagationTargets);
        $this->assertSame([], $this->options(['tracePropagationTargets' => []])->tracePropagationTargets, 'no host at all');
    }

    /** @return iterable<string, array{string}> */
    public static function wildcardTargets(): iterable
    {
        yield 'a leading wildcard' => ['*.example.com'];
        yield 'a wildcard alone' => ['*'];
        yield 'a trailing wildcard' => ['api.*'];
    }

    /** A pattern is the likeliest programmer error, the form Sentry's JavaScript SDK takes: it would match no host. */
    #[Test]
    #[DataProvider('wildcardTargets')]
    public function aTargetWithAWildcardIsRefused(string $target): void
    {
        $this->assertSame(\sprintf('withTracePropagationTargets() takes host names, not patterns: list each host, "%s" given.', $target), $this->failure(['tracePropagationTargets' => ['example.org', $target]]));
    }

    /** @return iterable<string, array{string, string}> the target, then how the message writes it */
    public static function invalidTargets(): iterable
    {
        yield 'an empty string' => ['', '""'];
        yield 'a scheme' => ['https://api.example.com', '"https://api.example.com"'];
        yield 'a port' => ['localhost:8080', '"localhost:8080"'];
        yield 'a path' => ['example.com/api', '"example.com/api"'];
        yield 'a trailing slash' => ['example.com/', '"example.com/"'];
        yield 'credentials' => ['user@example.com', '"user@example.com"'];
        yield 'a query' => ['example.com?x=1', '"example.com?x=1"'];
        yield 'a fragment' => ['example.com#top', '"example.com#top"'];
        yield 'a space' => ['example .com', '"example .com"'];
        yield 'a space around' => [' example.com', '" example.com"'];
        yield 'a tab' => ["example\t.com", '"example\t.com"'];
        yield 'a line break' => ["example.com\n", '"example.com\n"'];
        yield 'a NUL byte' => ["example.com\0", '"example.com\u0000"'];
        // json_encode() leaves DEL as it is.
        yield 'DEL' => ["example.com\x7F", "\"example.com\x7F\""];
        yield 'an IPv6 literal without brackets' => ['::1', '"::1"'];
    }

    /** Sentry checks the type only; a list here is a programmer error, refused as a bad SQL rate is. */
    #[Test]
    #[DataProvider('invalidTargets')]
    public function anInvalidTargetIsRefused(string $target, string $written): void
    {
        $this->assertSame('withTracePropagationTargets() takes bare host names such as "api.example.com" (no scheme, port, path or credentials), ' . $written . ' given.', $this->failure(['tracePropagationTargets' => ['example.org', $target]]));
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function targetsThatAreNoString(): iterable
    {
        yield 'null' => [null, 'null'];
        yield 'an integer' => [42, 'int'];
        yield 'a list' => [['example.org'], 'array'];
        yield 'an object' => [new \stdClass(), 'stdClass'];
    }

    #[Test]
    #[DataProvider('targetsThatAreNoString')]
    public function aTargetThatIsNoStringIsRefused(mixed $target, string $type): void
    {
        $this->assertSame(\sprintf('withTracePropagationTargets() takes host names, %s given.', $type), $this->failure(['tracePropagationTargets' => ['example.org', $target]]));
    }

    /** @return iterable<string, array{string, Severity}> the level given, then the minimum held */
    public static function logLevels(): iterable
    {
        yield 'debug' => [LogLevel::DEBUG, Severity::Debug];
        yield 'warning' => [LogLevel::WARNING, Severity::Warn];
        yield 'in upper case' => ['WARNING', Severity::Warn];
        yield 'capitalized' => ['Info', Severity::Info];
        yield 'the highest' => [LogLevel::EMERGENCY, Severity::Fatal];
    }

    #[Test]
    #[DataProvider('logLevels')]
    public function theLogLevelIsHeldAsTheMinimumSeverity(string $level, Severity $expected): void
    {
        $this->assertSame($expected, $this->options(['logLevel' => $level])->minimumSeverity);
    }

    /** @return iterable<string, array{string}> */
    public static function unknownLogLevels(): iterable
    {
        yield 'another word' => ['verbose'];
        yield 'an empty one' => [''];
        yield 'padded' => [' error'];
        yield 'Monolog\'s number' => ['400'];
    }

    #[Test]
    #[DataProvider('unknownLogLevels')]
    public function anUnknownLogLevelIsRefused(string $level): void
    {
        $this->assertSame(\sprintf('withLogLevel() takes one of the eight PSR-3 levels, "%s" given.', $level), $this->failure(['logLevel' => $level]));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}> several bad options, then the start of the message
     *         said: the first check in the order of the constructor
     */
    public static function severalBadOptions(): iterable
    {
        $rate = 'withSqlQueriesSampleRate()';
        $minimum = 'withSpanMinDuration()';
        $target = 'withTracePropagationTargets()';
        $level = 'withLogLevel()';
        $bad = [
            'sqlQueriesSampleRate' => 2.0,
            'spanMinDuration' => -1.0,
            'tracePropagationTargets' => ['*'],
            'logLevel' => 'verbose',
        ];
        yield 'all four: the rate' => [$bad, $rate];
        yield 'the minimum, the target and the level: the minimum' => [[...$bad, 'sqlQueriesSampleRate' => 0.5], $minimum];
        yield 'the target and the level: the target' => [[...$bad, 'sqlQueriesSampleRate' => 0.5, 'spanMinDuration' => 1.0], $target];
        yield 'the level alone' => [['logLevel' => 'verbose'], $level];
        yield 'the rate and the level: the rate' => [['sqlQueriesSampleRate' => 2.0, 'logLevel' => 'verbose'], $rate];
        yield 'the minimum and the level: the minimum' => [['spanMinDurations' => ['sql' => 1.0], 'logLevel' => 'verbose'], $minimum];
    }

    /** @param array<string, mixed> $arguments */
    #[Test]
    #[DataProvider('severalBadOptions')]
    public function theFirstBadOptionInTheOrderOfTheChecksIsTheOneSaid(array $arguments, string $prefix): void
    {
        $this->assertStringStartsWith($prefix . ' takes ', $this->failure($arguments));
    }

    /**
     * A negative limit is refused here, after the four other checks and the spans limit first, so that a boot that
     * builds neither SpansLimit nor ErrorCollector (withRecording(false)) refuses it as any other; 0 is a limit. The
     * error levels are a mask, which nothing checks.
     */
    #[Test]
    public function aNegativeLimitIsRefusedAfterTheOtherChecks(): void
    {
        $this->assertSame('withSpansLimit() takes a spans limit of 0 or more, -1 given.', $this->failure(['spansLimit' => -1, 'errorsLimit' => -1]));
        $this->assertSame('withErrorsLimit() takes 0 or more errors, -2 given.', $this->failure(['errorsLimit' => -2]));
        $this->assertStringStartsWith('withLogLevel() takes ', $this->failure(['logLevel' => 'verbose', 'spansLimit' => -1]));

        $options = $this->options(['spansLimit' => 0, 'errorsLimit' => 0, 'errorLevels' => 0]);

        $this->assertSame([0, 0, 0], [$options->spansLimit, $options->errorsLimit, $options->errorLevels]);
    }
}
