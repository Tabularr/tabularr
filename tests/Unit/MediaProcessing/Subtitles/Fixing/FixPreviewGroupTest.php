<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Fixing;

use App\MediaProcessing\Subtitles\Fixing\FixChangeKind;
use App\MediaProcessing\Subtitles\Fixing\FixPreviewGroup;
use App\MediaProcessing\Subtitles\Fixing\FixReason;
use PHPUnit\Framework\TestCase;

final class FixPreviewGroupTest extends TestCase
{
    public function testItHoldsWhatItWasGiven(): void
    {
        $group = new FixPreviewGroup([2, 3], [2], [FixReason::FastLinesMerged], [FixChangeKind::Merged], true);

        self::assertSame([2, 3], $group->before);
        self::assertSame([2], $group->after);
        self::assertSame([FixReason::FastLinesMerged], $group->reasons);
        self::assertSame([FixChangeKind::Merged], $group->kinds);
        self::assertTrue($group->changed);
    }
}
