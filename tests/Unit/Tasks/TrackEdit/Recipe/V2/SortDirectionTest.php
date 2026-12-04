<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Recipe\V2;

use App\Tasks\TrackEdit\Recipe\V2\SortDirection;
use PHPUnit\Framework\TestCase;

final class SortDirectionTest extends TestCase
{
    public function testStoredValues(): void
    {
        self::assertSame(
            ['descending', 'ascending', 'first', 'last'],
            array_map(static fn(SortDirection $direction): string => $direction->value, SortDirection::cases()),
        );
    }
}
