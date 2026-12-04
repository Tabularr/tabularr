<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager\Models;

use App\MediaManager\Models\MediaManagerRenameAdjustments;
use PHPUnit\Framework\TestCase;

/** Verifies each independent reason for adjusting a suggested filename. */
final class MediaManagerRenameAdjustmentsTest extends TestCase
{
    public function testEachAdjustmentEnablesLocalRenaming(): void
    {
        self::assertFalse((new MediaManagerRenameAdjustments())->any());
        self::assertTrue((new MediaManagerRenameAdjustments(stripSpecialCharacters: true))->any());
        self::assertTrue((new MediaManagerRenameAdjustments(removeRepeatedYear: true))->any());
        self::assertTrue((new MediaManagerRenameAdjustments(true, true))->any());
    }
}
