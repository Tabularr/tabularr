<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Conversion;

use App\MediaProcessing\Subtitles\Conversion\AssStyle;
use App\MediaProcessing\Subtitles\Conversion\SrtToAssFormatter;
use App\MediaProcessing\Subtitles\SubtitleCleanerFileData;
use App\MediaProcessing\Subtitles\SubtitleCleanerLineData;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleLine;
use PHPUnit\Framework\TestCase;

final class SrtToAssFormatterTest extends TestCase
{
    public function testOneStyleKeepsItalicsTopPositionAndColor(): void
    {
        $file = new SubtitleFile('/tmp/test.srt', new SubtitleCleanerFileData());
        $line = new SubtitleLine(new SubtitleCleanerLineData());
        $line->setStartTime(40.12);
        $line->setEndTime(41.53);
        $line->setText("{\an8}<i>Top</i>\nSecond");
        $file->setLines([$line]);

        $result = (new SrtToAssFormatter())->format($file, new AssStyle('Georgia', 52, '#55D5F5', 2.5, 1, 40));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $ass = $result->getValue();
        self::assertSame(1, substr_count($ass, 'Style: Default,'));
        self::assertStringContainsString('Style: Default,Georgia,52,&H00F5D555', $ass);
        self::assertStringContainsString('Dialogue: 0,0:00:40.12,0:00:41.53,Default,,0,0,0,,{\an8}{\i1}Top{\i0}\NSecond', $ass);
    }
}
