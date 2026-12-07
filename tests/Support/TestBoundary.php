<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Support;

use n5s\WpObservability\Clock\ClockInterface;
use n5s\WpObservability\Collector\PhaseCollector;
use n5s\WpObservability\Hook\HooksInterface;
use n5s\WpObservability\Phase\Boundary;
use n5s\WpObservability\Phase\Marks;
use n5s\WpObservability\Phase\SubPhase;

/**
 * The phase chain of a tracer built after WordPress loaded (the Mantle tests): it never sees the trunk, so it starts in
 * the state standing for it, wp.loaded, and a test boundary on a test hook closes that state into the neutral one, where
 * the context boundaries are accepted. A boot before wp-settings.php is faked: $timestart reads null at register() and a time afterwards.
 * Mantle never defines REST_REQUEST: the defined() reader stands for it.
 */
final class TestBoundary
{
    public const string HOOK = 'wpobs_test_wp_loaded';

    public const string STATE = 'wp.loaded';

    public static function create(): Boundary
    {
        return Boundary::start(self::HOOK)->withFrom(self::STATE)->withTo(null);
    }

    /**
     * Not registered: the caller registers it first, as Bootstrap does, then fires HOOK.
     *
     * @param list<Boundary> $boundaries
     * @param ?callable(string): bool $defined defaults to defined()
     * @param list<SubPhase> $subPhases
     */
    public static function collector(array $boundaries, Marks $marks, ClockInterface $clock, HooksInterface $hooks, ?callable $defined = null, array $subPhases = []): PhaseCollector
    {
        $reads = 0;

        return new PhaseCollector(
            [self::create(), ...$boundaries],
            $subPhases,
            $marks,
            $clock,
            $hooks,
            self::STATE,
            // register() reads it once: unset there, as before wp-settings.php, set ever after.
            static function () use (&$reads): ?float {
                return $reads++ === 0 ? null : 1.0;
            },
            $defined,
        );
    }
}
