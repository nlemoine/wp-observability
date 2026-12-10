<?php

declare(strict_types=1);

namespace n5s\WpObservability;

use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Logs\Channel;
use n5s\WpObservability\Logs\Severity;
use n5s\WpObservability\Spool\SpoolInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;

/**
 * What the site stated through Bootstrap's with*() methods, checked, as one value read once by the boot: every option
 * but withRethrow(), which only Rescue reads. A bad value is a programmer error, so the constructor throws the package's
 * exception, which the boot contains; the first bad option, in the order of the checks below, is the one said. Three
 * options are held resolved: the minimum durations in nanoseconds, the propagation targets as a list of hosts, the log
 * level as a severity. Configuration is what the environment states and never throws; this is what the site's code
 * states. After Sentry PHP's Options, handed to its client builder.
 *
 * @internal built by Bootstrap's boot
 */
final readonly class Options
{
    /**
     * The types withSpanMinDuration() takes, each with its default minimum in milliseconds: configuration policy, kept
     * here rather than in SpansLimit. Not http: an outgoing call takes its place before it ends. Not dropin: on a
     * page-cache hit the advanced-cache.php span is the whole trace, and the hit writes no root counter. The spans
     * third-party code asks for: custom, a span asked for by name, is kept; otel, instrumentation the site did not
     * write (one span per Redis command with Object Cache Pro), needs 1 ms as a block does. So does plugin: a site
     * with many plugins loads most of them in microseconds, and the root's count still says how many loads are hidden.
     */
    private const array DEFAULT_SPAN_MIN_DURATIONS = ['db' => 0.0, 'plugin' => 1.0, 'theme' => 0.0, 'block' => 1.0, 'custom' => 0.0, 'otel' => 1.0];

    /** @var array<string, int> each type's minimum in nanoseconds, for SpansLimit */
    public array $minDurations;

    /** @var ?list<string> withTracePropagationTargets()'s hosts, null for every host */
    public ?array $tracePropagationTargets;

    /** withLogLevel()'s level, the lowest a call to the PSR-3 logger records */
    public Severity $minimumSeverity;

    /**
     * Called once, with named arguments, by Bootstrap's boot. The checks run in this order: the SQL rate, the minimum
     * durations, the propagation targets, the log level, the spans limit, the errors limit.
     *
     * @param ?\Closure(): bool $serverTimingGate
     * @param ?float $spanMinDuration the minimum given without a type, in milliseconds
     * @param array<string, float> $spanMinDurations the minimums given with a type, in milliseconds, by type
     * @param ?array<mixed> $tracePropagationTargets withTracePropagationTargets()'s list as given, null for every host
     * @param string $logLevel withLogLevel()'s level as given
     * @param array<string, Channel> $logChannels withLogChannels()'s channels, by value
     * @throws InvalidArgumentException for an option the boot must refuse
     */
    public function __construct(
        public ?LoggerInterface $logger,
        public bool $serverTiming,
        public ?\Closure $serverTimingGate,
        public ?ClientInterface $httpClient,
        public ?RequestFactoryInterface $requestFactory,
        public ?StreamFactoryInterface $streamFactory,
        public bool $fastcgiFinishRequest,
        public ?SpoolInterface $spool,
        public float $sqlQueriesSampleRate,
        public bool $sqlQueriesMetrics,
        public int $spansLimit,
        ?float $spanMinDuration,
        array $spanMinDurations,
        public bool $openTelemetry,
        public ?bool $serviceInstance,
        public ?bool $hostName,
        public string $serviceVersion,
        public bool $clientAddress,
        public bool $tracePropagationMeta,
        ?array $tracePropagationTargets,
        public bool $transactionNameMeta,
        public bool $exceptionMessages,
        public bool $errorHandler,
        public int $errorLevels,
        public int $errorsLimit,
        public ?LoggerInterface $errorLogger,
        string $logLevel,
        public array $logChannels,
    ) {

        $this->checkSqlQueriesSampleRate($sqlQueriesSampleRate);
        $this->checkSpanMinDurations($spanMinDuration, $spanMinDurations);
        $this->minDurations = $this->minDurations($spanMinDuration, $spanMinDurations);
        $this->tracePropagationTargets = $this->checkTracePropagationTargets($tracePropagationTargets);
        $this->minimumSeverity = Severity::tryFromPsr3($logLevel) ?? throw new InvalidArgumentException(\sprintf('withLogLevel() takes one of the eight PSR-3 levels, "%s" given.', $logLevel));
        $this->checkLimit($spansLimit, 'withSpansLimit() takes a spans limit of 0 or more, %d given.');
        $this->checkLimit($errorsLimit, 'withErrorsLimit() takes 0 or more errors, %d given.');
    }

    /**
     * A negative limit. SpansLimit and ErrorCollector refuse one too, for whoever builds them; checked here so that
     * every boot refuses it, the one that builds neither included (withRecording(false)).
     */
    private function checkLimit(int $limit, string $message): void
    {
        if ($limit < 0) {
            throw new InvalidArgumentException(\sprintf($message, $limit));
        }
    }

    /**
     * is_nan() first: NAN fails no comparison. The rate is written with var_export(): PHP 8.5 warns when NAN is cast to
     * a string.
     */
    private function checkSqlQueriesSampleRate(float $rate): void
    {
        if (\is_nan($rate) || $rate < 0.0 || $rate > 1.0) {
            throw new InvalidArgumentException(\sprintf('withSqlQueriesSampleRate() takes a rate between 0 and 1, %s given.', \var_export($rate, true))); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- formats the value for the message, not debug output.
        }
    }

    /**
     * A type withSpanMinDuration() does not take, or a value that is negative, NAN or INF.
     *
     * @param array<string, float> $byType
     */
    private function checkSpanMinDurations(?float $default, array $byType): void
    {
        foreach (\array_keys($byType) as $type) {
            if (!isset(self::DEFAULT_SPAN_MIN_DURATIONS[$type])) {
                throw new InvalidArgumentException(\sprintf(
                    'withSpanMinDuration() takes one of the types %s; "%s" given.',
                    \implode(', ', \array_keys(self::DEFAULT_SPAN_MIN_DURATIONS)),
                    $type,
                ));
            }
        }
        $values = $byType;
        if ($default !== null) {
            $values[] = $default;
        }
        foreach ($values as $milliseconds) {
            // is_finite() first: NAN fails no comparison. var_export(), as for the SQL rate: PHP 8.5 warns when NAN is
            // cast to a string.
            if (!\is_finite($milliseconds) || $milliseconds < 0.0) {
                throw new InvalidArgumentException(\sprintf('withSpanMinDuration() takes a duration of 0 or more milliseconds, %s given.', \var_export($milliseconds, true))); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- formats the value for the message, not debug output.
            }
        }
    }

    /**
     * Each type's minimum in nanoseconds: its own value, else the value given without a type, else its default. A minimum
     * past the int range (more than 292 years) is clamped: no span reaches it, and casting such a float to int gives an
     * arbitrary value (a warning under PHP 8.5).
     *
     * @param array<string, float> $byType
     * @return array<string, int>
     */
    private function minDurations(?float $default, array $byType): array
    {
        $minDurations = [];
        foreach (self::DEFAULT_SPAN_MIN_DURATIONS as $type => $typeDefault) {
            $nanoseconds = \round(($byType[$type] ?? $default ?? $typeDefault) * 1_000_000);
            $minDurations[$type] = $nanoseconds < \PHP_INT_MAX ? (int) $nanoseconds : \PHP_INT_MAX;
        }

        return $minDurations;
    }

    /**
     * An entry of withTracePropagationTargets() that is not a bare host, what parse_url() gives back as the host of
     * http://{target}/ and nothing more (no scheme, port, path, credentials, query or fragment; an IPv6 literal in its
     * brackets), with no space or control character, which parse_url() lets through. A "*" is refused on its own: a
     * pattern, the form Sentry's JavaScript SDK takes, would match no host. Sentry PHP checks the type only.
     *
     * @param ?array<mixed> $given
     * @return ?list<string> the targets, null for every host
     */
    private function checkTracePropagationTargets(?array $given): ?array
    {
        if ($given === null) {
            return null;
        }
        $targets = [];
        foreach ($given as $target) {
            if (!\is_string($target)) {
                throw new InvalidArgumentException(\sprintf('withTracePropagationTargets() takes host names, %s given.', \get_debug_type($target)));
            }
            if (\str_contains($target, '*')) {
                throw new InvalidArgumentException(\sprintf('withTracePropagationTargets() takes host names, not patterns: list each host, %s given.', \json_encode($target, \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE)));
            }
            if ($target === '' || \preg_match('/[\s\x00-\x1F\x7F]/', $target) !== 0 || \parse_url('http://' . $target . '/', \PHP_URL_HOST) !== $target) {
                throw new InvalidArgumentException(\sprintf('withTracePropagationTargets() takes bare host names such as "api.example.com" (no scheme, port, path or credentials), %s given.', \json_encode($target, \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE)));
            }
            $targets[] = $target;
        }

        return $targets;
    }
}
