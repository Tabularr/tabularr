<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Models;

use App\Library\TitleTags\Models\AppTagWriteStatus;
use PHPUnit\Framework\TestCase;

/** Pins the status values the Save answer carries to the modal. */
final class AppTagWriteStatusTest extends TestCase
{
    public function testTheValuesAreTheOnesTheModalReads(): void
    {
        self::assertSame(
            ['kept', 'reverted', 'failed', 'undone_by_link'],
            array_map(static fn(AppTagWriteStatus $status): string => $status->value, AppTagWriteStatus::cases()),
        );
    }
}
