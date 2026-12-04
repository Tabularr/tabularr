<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Cues;

use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Cues\CueFactory;
use App\MediaProcessing\Subtitles\Cues\CueListAdapter;
use App\MediaProcessing\Subtitles\Fixing\CueAnalyzer;
use App\MediaProcessing\Subtitles\SubtitleCleanerFileData;
use App\MediaProcessing\Subtitles\SubtitleCleanerLineData;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleLine;
use PHPUnit\Framework\TestCase;

final class CueListAdapterTest extends TestCase
{
    private CueListAdapter $adapter;

    protected function setUp(): void
    {
        $this->adapter = new CueListAdapter(new CueFactory(new CueAnalyzer()));
    }

    public function testReadsASubtitleFileInSecondsAsMilliseconds(): void
    {
        $file = new SubtitleFile('/x/Show.srt', new SubtitleCleanerFileData());
        $file->setLines([self::line(3, 1.5, 2.25, '<i>One</i>'), self::line(4, 61.0, 62.0005, 'Two')]);

        $cues = $this->adapter->fromSubtitleFile($file);

        self::assertSame([3, 4], array_map(static fn(Cue $cue): int => $cue->index, $cues->cues));
        self::assertSame(1500, $cues->cues[0]->startMs);
        self::assertSame(2250, $cues->cues[0]->endMs);
        self::assertTrue($cues->cues[0]->italic);
        self::assertSame(62001, $cues->cues[1]->endMs);
    }

    public function testAnUnparsedTimeReadsAsTheStartOfTheFile(): void
    {
        $file = new SubtitleFile('/x/Show.srt', new SubtitleCleanerFileData());
        $file->setLines([self::line(1, null, null, 'Lost')]);

        $cue = $this->adapter->fromSubtitleFile($file)->cues[0];

        self::assertSame(0, $cue->startMs);
        self::assertSame(0, $cue->endMs);
    }

    public function testReadsTheOriginalLinesSeparatelyFromTheCurrentOnes(): void
    {
        $file = new SubtitleFile('/x/Show.srt', new SubtitleCleanerFileData());
        $file->setOriginalLines([self::line(1, 1.0, 2.0, 'Buy now at example.com'), self::line(2, 3.0, 4.0, 'Hello')]);
        $file->setLines([self::line(2, 3.0, 4.0, 'Hello')]);

        self::assertSame(2, $this->adapter->fromOriginalLines($file)->count());
        self::assertSame(1, $this->adapter->fromSubtitleFile($file)->count());
        self::assertSame('Buy now at example.com', $this->adapter->fromOriginalLines($file)->cues[0]->text);
    }

    private static function line(int $index, ?float $start, ?float $end, string $text): SubtitleLine
    {
        $line = new SubtitleLine(new SubtitleCleanerLineData());
        $line->setIndex($index);
        $line->setStartTime($start);
        $line->setEndTime($end);
        $line->setText($text);

        return $line;
    }
}
