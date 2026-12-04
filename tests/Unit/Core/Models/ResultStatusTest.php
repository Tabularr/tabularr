<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Models;

use App\Core\Models\ResultStatus;
use PHPUnit\Framework\TestCase;

final class ResultStatusTest extends TestCase
{
    public function testEnumCases(): void
    {
        self::assertSame('success', ResultStatus::Success->value);
        self::assertSame('no_op', ResultStatus::NoOp->value);
        self::assertSame('failure', ResultStatus::Failure->value);
    }

    public function testEnumCount(): void
    {
        self::assertCount(3, ResultStatus::cases());
    }

    public function testFromAndTryFrom(): void
    {
        self::assertSame(ResultStatus::Success, ResultStatus::from('success'));
        self::assertSame(ResultStatus::NoOp, ResultStatus::from('no_op'));
        self::assertSame(ResultStatus::Failure, ResultStatus::from('failure'));
        self::assertNull(ResultStatus::tryFrom('unknown'));
    }
}
