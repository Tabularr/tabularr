<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Web\Services\SelectionHash;
use PHPUnit\Framework\TestCase;

/** Pins selection identity across numeric delivery orders. */
final class SelectionHashTest extends TestCase
{
    public function testNumericOrderDefinesTheHash(): void
    {
        self::assertSame(hash('sha256', '2,10,21'), SelectionHash::ofIds([21, 2, 10]));
        self::assertSame(SelectionHash::ofIds([10, 21, 2]), SelectionHash::ofIds([2, 10, 21]));
        self::assertNotSame(SelectionHash::ofIds([2, 10]), SelectionHash::ofIds([2, 21]));
        self::assertSame(hash('sha256', ''), SelectionHash::ofIds([]));
    }
}
