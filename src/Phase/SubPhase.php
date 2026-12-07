<?php

declare(strict_types=1);

namespace n5s\WpObservability\Phase;

/**
 * A span covering part of a phase, between two hook edges: plain data PhaseCollector records, as it records the phases.
 * It is recorded only while the open stretch carries the name of its phase, once per request: the first complete pair.
 * When its phase closes before its end mark (an exit), it is cut there, or dropped when it is not cuttable: a cut one
 * would hold the rest of the request under a name that says something narrower.
 */
final readonly class SubPhase
{
    /**
     * @param string $phase the name of the phase it lives in
     * @param bool $isCuttable false drops it when its phase closes first, rather than ending it there
     */
    public function __construct(
        public string $name,
        public Mark $start,
        public Mark $end,
        public string $phase,
        public bool $isCuttable = true,
    ) {
    }
}
