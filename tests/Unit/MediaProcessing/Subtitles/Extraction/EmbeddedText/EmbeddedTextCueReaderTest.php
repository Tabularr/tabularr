<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Extraction\EmbeddedText;

use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Cues\CueList;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextCueReader;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrack;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrackKind;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\EmbeddedTextCueReaderFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Covers {@see EmbeddedTextCueReader} through the real cue loader, on the byte shapes
 * mkvextract writes: a UTF-8 BOM before SRT, ASS and WebVTT text.
 */
final class EmbeddedTextCueReaderTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string BOM = "\xEF\xBB\xBF";

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('etcues');
    }

    public function testSrtCuesAreReadInMilliseconds(): void
    {
        $cues = $this->read('t2.srt', self::BOM . "1\n00:00:01,000 --> 00:00:02,500\nHello there\n\n2\n01:02:03,004 --> 01:02:04,000\n<i>Second</i>\nline\n\n");

        self::assertCount(2, $cues);
        self::assertSame([1, 1000, 2500, 'Hello there'], [$cues[0]->index, $cues[0]->startMs, $cues[0]->endMs, $cues[0]->text]);
        self::assertSame([3723004, 3724000], [$cues[1]->startMs, $cues[1]->endMs]);
        self::assertSame("Second\nline", $cues[1]->text);
        self::assertSame("<i>Second</i>\nline", $cues[1]->markup);
    }

    public function testAssDialogueIsReadWithItsLineBreaks(): void
    {
        $ass = self::BOM . "[Script Info]\nScriptType: v4.00+\n\n[Events]\n"
            . "Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
            . "Dialogue: 0,0:00:01.50,0:00:02.00,Default,,0,0,0,,The enemy's base\\Nis finished.\n";

        $cues = $this->read('t3.ass', $ass);

        self::assertCount(1, $cues);
        self::assertSame([1500, 2000], [$cues[0]->startMs, $cues[0]->endMs]);
        self::assertSame("The enemy's base\nis finished.", $cues[0]->text);
    }

    public function testWebVttCuesAreRead(): void
    {
        $cues = $this->read('t5.vtt', self::BOM . "WEBVTT\n\n00:01.000 --> 00:02.000\nVTT cue\n\n");

        self::assertCount(1, $cues);
        self::assertSame([1000, 2000, 'VTT cue'], [$cues[0]->startMs, $cues[0]->endMs, $cues[0]->text]);
    }

    public function testTimingCuesCarryNoText(): void
    {
        file_put_contents($this->dir . '/t4.timing.json', '[[41,1501],[31072,34576]]');

        $result = $this->reader()->read($this->track('t4.timing.json', EmbeddedTextTrackKind::Timing), $this->dir . '/t4.timing.json');

        self::assertTrue($result->isSuccess());
        $cues = $result->getValue()->cues;
        self::assertSame(
            [[1, 41, 1501, ''], [2, 31072, 34576, '']],
            array_map(static fn(Cue $cue): array => [$cue->index, $cue->startMs, $cue->endMs, $cue->text], $cues),
        );
    }

    public function testMalformedTimingFails(): void
    {
        file_put_contents($this->dir . '/t4.timing.json', '[[41,"x"]]');

        self::assertTrue($this->reader()->read($this->track('t4.timing.json', EmbeddedTextTrackKind::Timing), $this->dir . '/t4.timing.json')->isFailure());
    }

    public function testMalformedTimingJsonIsAParsingFailure(): void
    {
        file_put_contents($this->dir . '/t4.timing.json', '{broken');
        $result = $this->reader()->read($this->track('t4.timing.json', EmbeddedTextTrackKind::Timing), $this->dir . '/t4.timing.json');
        self::assertTrue($result->isParsingFailure());
        self::assertStringContainsString('The cached timing cannot be read:', $result->getMessage());
    }

    public function testAnUnsupportedTrackHasNoCuesToRead(): void
    {
        self::assertTrue($this->reader()->read($this->track('', EmbeddedTextTrackKind::Unsupported), $this->dir)->isFailure());
    }

    public function testAMissingTextFileFails(): void
    {
        self::assertTrue($this->reader()->read($this->track('t9.srt', EmbeddedTextTrackKind::Text), $this->dir . '/t9.srt')->isFailure());
    }

    /** @return list<Cue> */
    private function read(string $fileName, string $contents): array
    {
        file_put_contents($this->dir . '/' . $fileName, $contents);

        $result = $this->reader()->read($this->track($fileName, EmbeddedTextTrackKind::Text), $this->dir . '/' . $fileName);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertInstanceOf(CueList::class, $result->getValue());

        return $result->getValue()->cues;
    }

    private function track(string $fileName, EmbeddedTextTrackKind $kind): EmbeddedTextTrack
    {
        return new EmbeddedTextTrack(2, null, 'S_TEXT/UTF8', $kind, $fileName, (string) pathinfo($fileName, PATHINFO_EXTENSION));
    }

    private function reader(): EmbeddedTextCueReader
    {
        return EmbeddedTextCueReaderFactory::real();
    }
}
