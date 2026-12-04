<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Naming;

use App\MediaProcessing\Subtitles\Naming\SubtitleRoleChoice;
use PHPUnit\Framework\TestCase;

final class SubtitleRoleChoiceTest extends TestCase
{
    public function testARoleSetsOneMarkAndClearsTheOther(): void
    {
        self::assertSame([true, false], [SubtitleRoleChoice::Forced->forced(false), SubtitleRoleChoice::Forced->default(true)]);
        self::assertSame([false, true], [SubtitleRoleChoice::Default->forced(true), SubtitleRoleChoice::Default->default(false)]);
        self::assertSame([false, false], [SubtitleRoleChoice::None->forced(true), SubtitleRoleChoice::None->default(true)]);
    }

    public function testKeepLeavesBothMarks(): void
    {
        self::assertSame([true, false], [SubtitleRoleChoice::Keep->forced(true), SubtitleRoleChoice::Keep->default(false)]);
        self::assertSame([false, true], [SubtitleRoleChoice::Keep->forced(false), SubtitleRoleChoice::Keep->default(true)]);
    }
}
