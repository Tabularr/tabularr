<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Naming;

use App\MediaProcessing\Subtitles\Naming\SubtitleFlagChoice;
use PHPUnit\Framework\TestCase;

final class SubtitleFlagChoiceTest extends TestCase
{
    public function testOnAndOffSetTheFlagAndKeepLeavesIt(): void
    {
        self::assertSame([true, true], [SubtitleFlagChoice::On->applyTo(false), SubtitleFlagChoice::On->applyTo(true)]);
        self::assertSame([false, false], [SubtitleFlagChoice::Off->applyTo(false), SubtitleFlagChoice::Off->applyTo(true)]);
        self::assertSame([false, true], [SubtitleFlagChoice::Keep->applyTo(false), SubtitleFlagChoice::Keep->applyTo(true)]);
    }
}
