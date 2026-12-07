<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Phase;

use n5s\WpObservability\Phase\Boundary;
use n5s\WpObservability\Phase\Mark;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class BoundaryTest extends TestCase
{
    #[Test]
    public function theNamedConstructorsTakeTheEdgeOfMark(): void
    {
        $this->assertEquals(Mark::start('init'), Boundary::start('init')->mark);
        $this->assertEquals(Mark::startFilter('do_parse_request'), Boundary::startFilter('do_parse_request')->mark);
        $this->assertEquals(Mark::end('wp'), Boundary::end('wp')->mark);
    }

    #[Test]
    public function aNewBoundaryIsAcceptedFromNoStateClosesNothingAndHasNoGuard(): void
    {
        $boundary = Boundary::end('wp');

        $this->assertSame([], $boundary->from);
        $this->assertFalse($boundary->isClosing);
        $this->assertNull($boundary->to);
        $this->assertNull($boundary->constant);
        $this->assertSame([], $boundary->contexts);
        $this->assertNull($boundary->name);
        $this->assertNull($boundary->timestamp);
    }

    #[Test]
    public function everyModifierReturnsACopyAndKeepsTheOtherFields(): void
    {
        $timestamp = static fn (): int => 42;
        $original = Boundary::end('wp');

        $boundary = $original
            ->withFrom(null, 'wp.main')
            ->withTo('wp.template')
            ->withConstant('REST_REQUEST')
            ->withContexts('front', 'rest')
            ->withName('wp.main')
            ->withTimestamp($timestamp);

        $this->assertEquals(Boundary::end('wp'), $original, 'the original is left untouched');
        $this->assertEquals(Mark::end('wp'), $boundary->mark);
        $this->assertSame([null, 'wp.main'], $boundary->from);
        $this->assertTrue($boundary->isClosing);
        $this->assertSame('wp.template', $boundary->to);
        $this->assertSame('REST_REQUEST', $boundary->constant);
        $this->assertSame(['front', 'rest'], $boundary->contexts);
        $this->assertSame('wp.main', $boundary->name);
        $this->assertSame(42, ($boundary->timestamp ?? static fn (): null => null)());

        // Applied in the reverse order, each modifier keeps what the earlier ones set.
        $reversed = $original
            ->withTimestamp($timestamp)
            ->withName('wp.main')
            ->withContexts('front', 'rest')
            ->withConstant('REST_REQUEST')
            ->withTo('wp.template')
            ->withFrom(null, 'wp.main');
        $this->assertEquals($boundary, $reversed);
    }

    #[Test]
    public function theStatesAreAListEvenFromNamedArguments(): void
    {
        $this->assertSame(['wp.main', null], Boundary::end('wp')->withFrom(...['a' => 'wp.main', 'b' => null])->from);
    }

    #[Test]
    public function withToNullClosesIntoTheUnnamedState(): void
    {
        $boundary = Boundary::end('wp_loaded')->withTo('wp.loaded')->withTo(null);

        $this->assertTrue($boundary->isClosing);
        $this->assertNull($boundary->to);
    }

    #[Test]
    public function theContextsAreAListEvenFromNamedArguments(): void
    {
        $boundary = Boundary::end('wp')->withContexts(...['a' => 'front', 'b' => 'rest']);

        $this->assertNull($boundary->constant);
        $this->assertSame(['front', 'rest'], $boundary->contexts);
    }
}
