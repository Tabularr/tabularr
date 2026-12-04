<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Models;

use App\Web\Models\TaskRunLinks;
use PHPUnit\Framework\TestCase;

/** The related runs a history row links: its newest and first retry, and a later clean run. */
final class TaskRunLinksTest extends TestCase
{
    public function testARowLinksItsNewestRetryAndTheBadgeNamesItsFirst(): void
    {
        $links = new TaskRunLinks([7 => [30, 20, 10], 8 => [40]]);

        self::assertSame(30, $links->newestRetryOf(7));
        self::assertSame(10, $links->firstRetryOf(7));
        self::assertSame(40, $links->newestRetryOf(8));
        self::assertSame(40, $links->firstRetryOf(8));
    }

    public function testARunWithNoRetriesOrLaterSuccessLinksNothing(): void
    {
        $links = new TaskRunLinks([7 => [30]], [9 => 12]);

        self::assertNull($links->newestRetryOf(9));
        self::assertNull($links->firstRetryOf(9));
        self::assertNull($links->laterSuccessOf(7));
        self::assertSame(12, $links->laterSuccessOf(9));
        self::assertNull(TaskRunLinks::none()->newestRetryOf(7));
    }
}
