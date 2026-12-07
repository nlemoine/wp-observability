<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Collector;

use n5s\WpObservability\Clock\TestClock;
use n5s\WpObservability\Collector\TemplateRequestCollector;
use n5s\WpObservability\Exception\LogicException;
use n5s\WpObservability\Phase\Boundary;
use n5s\WpObservability\Tests\Support\RecordingHooks;
use n5s\WpObservability\Trace\TraceId;
use n5s\WpObservability\Trace\Tracer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TemplateRequestCollectorTest extends TestCase
{
    private RecordingHooks $hooks;

    protected function setUp(): void
    {
        $this->hooks = new RecordingHooks();
        // register() only keeps the tracer and adds the hook: no root span is read.
        (new TemplateRequestCollector($this->hooks))->register(new Tracer(new TestClock(10_000_000_000), TraceId::generate(), true));
    }

    #[Test]
    public function itRegistersTheNamingHookWithoutTouchingWordpress(): void
    {
        $this->assertSame([\PHP_INT_MAX], $this->hooks->priorities('wp'));
        $this->assertSame([0], $this->hooks->acceptedArgs('wp'));
        $this->assertFalse($this->hooks->has('rest_pre_serve_request'), 'the REST correction belongs to RestCollector');
        $this->assertFalse($this->hooks->has('current_screen'), 'the Admin correction belongs to AdminCollector');
        $this->assertFalse($this->hooks->has('login_init'), 'the Login correction belongs to LoginCollector');
    }

    #[Test]
    public function theNamerCannotRunBeforeRegister(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('TemplateRequestCollector is not registered.');

        (new TemplateRequestCollector(new RecordingHooks()))->nameTransaction();
    }

    #[Test]
    public function wpMainIsNamedOnDoParseRequestAndEndsWithWpThenWpTemplateIsNamedOnTemplateRedirect(): void
    {
        $boundaries = (new TemplateRequestCollector(new RecordingHooks()))->boundaries();

        $this->assertSame(
            [
                ['do_parse_request:start', true, [null], false, null, ['front', 'rest'], 'wp.main'],
                ['wp:end', false, [null], true, 'wp.template', ['front', 'rest'], 'wp.main'],
                ['template_redirect:start', false, ['wp.template'], false, null, [], 'wp.template'],
            ],
            \array_map(static fn (Boundary $boundary): array => [$boundary->mark->name, $boundary->mark->filter, $boundary->from, $boundary->isClosing, $boundary->to, $boundary->contexts, $boundary->name], $boundaries),
        );
        foreach ($boundaries as $boundary) {
            $this->assertNull($boundary->constant);
        }
    }
}
