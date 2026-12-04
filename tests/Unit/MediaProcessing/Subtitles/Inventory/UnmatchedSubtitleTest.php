<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Inventory;

use App\MediaProcessing\Subtitles\Inventory\MatchOutcome;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Inventory\SubtitleNameTags;
use App\MediaProcessing\Subtitles\Inventory\UnmatchedSubtitle;
use App\MediaProcessing\Subtitles\Inventory\VideoMatch;
use PHPUnit\Framework\TestCase;

final class UnmatchedSubtitleTest extends TestCase
{
    public function testNamesItsFileAndFormat(): void
    {
        $tags = new SubtitleNameTags('idx', '', '', false, false, false, false);
        $file = new UnmatchedSubtitle('/tv/Show/subs_final.idx', $tags, VideoMatch::unmatched(MatchOutcome::NoEvidence, 'No episode number in the name.'), 12);

        self::assertSame('subs_final.idx', $file->fileName());
        self::assertSame(SubtitleFormat::VobSub, $file->format());
        self::assertSame('No episode number in the name.', $file->match->reason);
        self::assertSame(12, $file->subtitleFileId);
    }
}
