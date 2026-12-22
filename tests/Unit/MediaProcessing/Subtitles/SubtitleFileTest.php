<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles;

use App\MediaProcessing\Subtitles\SubtitleChangeReason;
use App\MediaProcessing\Subtitles\SubtitleCleanerFileData;
use App\MediaProcessing\Subtitles\SubtitleCleanerLineData;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleLine;
use PHPUnit\Framework\TestCase;

final class SubtitleFileTest extends TestCase
{
    private SubtitleFile $file;

    protected function setUp(): void
    {
        $this->file = new SubtitleFile('/media/subs/Show.S01E01.eng.srt', new SubtitleCleanerFileData());
    }

    // -------------------------------------------------------------------------
    // Path parsing on construction
    // -------------------------------------------------------------------------

    public function testGetRealPath(): void
    {
        $this->assertSame('/media/subs/Show.S01E01.eng.srt', $this->file->getRealPath());
    }

    public function testGetDirName(): void
    {
        $this->assertSame('/media/subs', $this->file->getDirName());
    }

    public function testGetBaseName(): void
    {
        $this->assertSame('Show.S01E01.eng.srt', $this->file->getBaseName());
    }

    public function testGetFileName(): void
    {
        $this->assertSame('Show.S01E01.eng', $this->file->getFileName());
    }

    public function testGetExtensionIsLowerCased(): void
    {
        $file = new SubtitleFile('/tmp/SUB.ASS', new SubtitleCleanerFileData());
        $this->assertSame('ass', $file->getExtension());
    }

    /** A subtitle file that waits for its place is of the format its name gives before the waiting ending. */
    public function testAWaitingFileIsOfTheFormatBeforeItsEnding(): void
    {
        $file = new SubtitleFile('/media/subs/.tmp/.received-1.ASS.tabularr-part', new SubtitleCleanerFileData());

        $this->assertSame('ass', $file->getExtension());
        $this->assertSame('.received-1', $file->getFileName());
        $this->assertSame('.received-1.ASS.tabularr-part', $file->getBaseName());
    }

    // -------------------------------------------------------------------------
    // Path edge cases (same bug class as TaskRunFile. Now fixed)
    // -------------------------------------------------------------------------

    public function testFileWithNoExtensionYieldsEmptyExtension(): void
    {
        // A path with no dot has no extension: getExtension() must be '' (not the
        // filename, and not a warning from a missing pathinfo['extension'] key).
        $file = new SubtitleFile('/tmp/noextension', new SubtitleCleanerFileData());

        $this->assertSame('', $file->getExtension());
        $this->assertSame('noextension', $file->getFileName());
    }

    public function testFileWithMultipleDots(): void
    {
        $file = new SubtitleFile('/tmp/show.s01e01.eng.srt', new SubtitleCleanerFileData());
        $this->assertSame('srt', $file->getExtension());
        $this->assertSame('show.s01e01.eng', $file->getFileName());
    }

    // -------------------------------------------------------------------------
    // updateFilePath
    // -------------------------------------------------------------------------

    public function testUpdateFilePathChangesRealPath(): void
    {
        $this->file->updateFilePath('/new/path/sub.ass');
        $this->assertSame('/new/path/sub.ass', $this->file->getRealPath());
        $this->assertSame('ass', $this->file->getExtension());
    }

    // -------------------------------------------------------------------------
    // Defaults
    // -------------------------------------------------------------------------

    public function testDefaultContentsIsEmpty(): void
    {
        $this->assertSame('', $this->file->getContents());
    }

    public function testDefaultLinesIsEmpty(): void
    {
        $this->assertEmpty($this->file->getLines());
    }

    public function testDefaultModifiedIsFalse(): void
    {
        $this->assertFalse($this->file->isModified());
    }

    public function testDefaultHeaderIsEmpty(): void
    {
        $this->assertSame('', $this->file->getHeader());
    }

    public function testDefaultFooterIsEmpty(): void
    {
        $this->assertSame('', $this->file->getFooter());
    }

    // -------------------------------------------------------------------------
    // Line management. AddLine / removeLine
    // -------------------------------------------------------------------------

    public function testAddLineIncreasesCount(): void
    {
        $this->file->addLine($this->makeLine());
        $this->assertCount(1, $this->file->getLines());
    }

    public function testRemoveLineDecreasesCount(): void
    {
        $line = $this->makeLine();
        $this->file->addLine($line);
        $this->file->removeLine($line);
        $this->assertCount(0, $this->file->getLines());
    }

    public function testRemoveLineReindexesArray(): void
    {
        $a = $this->makeLine();
        $b = $this->makeLine();
        $c = $this->makeLine();
        $this->file->addLine($a);
        $this->file->addLine($b);
        $this->file->addLine($c);

        $this->file->removeLine($b);

        $lines = $this->file->getLines();
        $this->assertCount(2, $lines);
        $this->assertArrayHasKey(0, $lines);
        $this->assertArrayHasKey(1, $lines);
        $this->assertSame($a, $lines[0]);
        $this->assertSame($c, $lines[1]);
    }

    public function testRemoveLineNotInCollectionDoesNotThrow(): void
    {
        $this->file->addLine($this->makeLine());
        $this->file->removeLine($this->makeLine()); // different instance. Not in list
        $this->assertCount(1, $this->file->getLines());
    }

    // -------------------------------------------------------------------------
    // Contents & modified
    // -------------------------------------------------------------------------

    public function testSetContents(): void
    {
        $this->file->setContents("1\n00:00:01,000 --> 00:00:02,000\nHello\n");
        $this->assertStringContainsString('Hello', $this->file->getContents());
    }

    public function testMarkModifiedSetsTheFlagAndRecordsTheReason(): void
    {
        $this->file->markModified(SubtitleChangeReason::LineEndingsNormalized);

        $this->assertTrue($this->file->isModified());
        $this->assertSame([SubtitleChangeReason::LineEndingsNormalized], $this->file->getChangeReasons());
    }

    /** One pass can conform a hundred cues; the summary says so once. */
    public function testMarkModifiedRecordsEachReasonOnce(): void
    {
        $this->file->markModified(SubtitleChangeReason::CueTextCorrected);
        $this->file->markModified(SubtitleChangeReason::LineEndingsNormalized);
        $this->file->markModified(SubtitleChangeReason::CueTextCorrected);

        $this->assertSame(
            [SubtitleChangeReason::CueTextCorrected, SubtitleChangeReason::LineEndingsNormalized],
            $this->file->getChangeReasons(),
        );
    }

    /**
     * The distinction the cleaner acts on: a subtitle that only needed LF endings and no
     * byte order mark is not a subtitle that needs cleaning, and re-muxing the video for
     * it is the whole library rewritten for nothing.
     */
    public function testNormalizationAloneIsNotASubstantiveChange(): void
    {
        $this->file->markModified(SubtitleChangeReason::ByteOrderMarkRemoved);
        $this->file->markModified(SubtitleChangeReason::LineEndingsNormalized);

        $this->assertTrue($this->file->isModified());
        $this->assertFalse($this->file->hasSubstantiveChange());

        $this->file->markModified(SubtitleChangeReason::CuesReordered);

        $this->assertTrue($this->file->hasSubstantiveChange());
    }

    /**
     * Converting an encoding is a substantive change on its own. It fires only on a
     * sidecar, because a Matroska text track is UTF-8 by specification, and a sidecar
     * left in Windows-1252 renders its accented characters as mojibake in a player.
     */
    public function testAnEncodingConversionAloneIsASubstantiveChange(): void
    {
        $this->file->markModified(SubtitleChangeReason::EncodingConverted);

        $this->assertTrue($this->file->hasSubstantiveChange());
    }

    // -------------------------------------------------------------------------
    // CleanerData is accessible
    // -------------------------------------------------------------------------

    public function testGetCleanerDataReturnsProvidedInstance(): void
    {
        $cleanerData = new SubtitleCleanerFileData();
        $file = new SubtitleFile('/tmp/sub.srt', $cleanerData);
        $this->assertSame($cleanerData, $file->getCleanerData());
    }

    // -------------------------------------------------------------------------
    // Helper
    // -------------------------------------------------------------------------

    private function makeLine(): SubtitleLine
    {
        return new SubtitleLine(new SubtitleCleanerLineData());
    }
}
