<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Trace;

use n5s\WpObservability\Exception\InvalidArgumentException;
use n5s\WpObservability\Trace\SpanKind;
use n5s\WpObservability\Trace\StatusCode;
use n5s\WpObservability\Trace\StatusData;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class StatusDataTest extends TestCase
{
    #[Test]
    public function enumsCarryTheOtlpIntegers(): void
    {
        $this->assertSame(1, SpanKind::Internal->value);
        $this->assertSame(2, SpanKind::Server->value);
        $this->assertSame(3, SpanKind::Client->value);
        $this->assertSame(4, SpanKind::Producer->value);
        $this->assertSame(5, SpanKind::Consumer->value);
        $this->assertSame(0, StatusCode::Unset->value);
        $this->assertSame(1, StatusCode::Ok->value);
        $this->assertSame(2, StatusCode::Error->value);
    }

    #[Test]
    public function unsetAndOkHaveNoDescription(): void
    {
        $this->assertSame(StatusCode::Unset, StatusData::unset()->code);
        $this->assertSame('', StatusData::unset()->description);
        $this->assertSame(StatusCode::Ok, StatusData::ok()->code);
    }

    #[Test]
    public function errorCarriesAnOptionalDescription(): void
    {
        $this->assertSame('', StatusData::error()->description);
        $this->assertSame('boom', StatusData::error('boom')->description);
        $this->assertSame(StatusCode::Error, StatusData::error('boom')->code);
    }

    #[Test]
    public function aDescriptionIsOnlyAllowedWithError(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new StatusData(StatusCode::Ok, 'not allowed');
    }
}
