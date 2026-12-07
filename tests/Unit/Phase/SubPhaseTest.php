<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Phase;

use n5s\WpObservability\Phase\Mark;
use n5s\WpObservability\Phase\SubPhase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SubPhaseTest extends TestCase
{
    #[Test]
    public function aSubPhaseCarriesItsNameItsEdgesAndItsPhaseAndIsCuttableByDefault(): void
    {
        $subPhase = new SubPhase('wp.query', Mark::end('parse_request'), Mark::startFilter('pre_handle_404'), 'wp.main');

        $this->assertSame('wp.query', $subPhase->name);
        $this->assertEquals(Mark::end('parse_request'), $subPhase->start);
        $this->assertEquals(Mark::startFilter('pre_handle_404'), $subPhase->end);
        $this->assertSame('wp.main', $subPhase->phase);
        $this->assertTrue($subPhase->isCuttable);
    }

    #[Test]
    public function aSubPhaseMayBeDroppedRatherThanCut(): void
    {
        $subPhase = new SubPhase('wp.template_include', Mark::end('template_redirect'), Mark::endFilter('template_include'), 'wp.template', isCuttable: false);

        $this->assertFalse($subPhase->isCuttable);
    }

    #[Test]
    public function endFilterIsTheEndOfAFilterObservedAsASideEffect(): void
    {
        $mark = Mark::endFilter('template_include');

        $this->assertSame('template_include:end', $mark->name);
        $this->assertSame('template_include', $mark->hook);
        $this->assertSame(\PHP_INT_MAX, $mark->priority);
        $this->assertTrue($mark->filter);
        $this->assertSame(Mark::end('template_include')->name, $mark->name, 'named as the end of an action');
    }
}
