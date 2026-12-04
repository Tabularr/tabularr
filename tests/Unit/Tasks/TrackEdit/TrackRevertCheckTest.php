<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit;

use App\Tasks\TrackEdit\TrackRevertCheck;
use PHPUnit\Framework\TestCase;

final class TrackRevertCheckTest extends TestCase
{
    /** The task monitor reads the blocker, so a row with no readable record is never offered. */
    public function testTheBlockerNamesTheRefusalOrTheMissingRecord(): void
    {
        self::assertSame('The file has changed.', TrackRevertCheck::refused('The file has changed.')->blocker());
        self::assertSame('No track properties are stored for this version, so none can be written back.', TrackRevertCheck::none()->blocker());
    }
}
