<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Editing;

use App\Core\Files\OutputTempPathProvider;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Cues\EditedCue;
use App\MediaProcessing\Subtitles\Editing\EditedTrack;
use App\MediaProcessing\Subtitles\Editing\EditedTrackWriter;
use App\MediaProcessing\Subtitles\Editing\WrittenTracks;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\TrackRewrite;
use App\MediaProcessing\Subtitles\Extraction\SubtitleTrackText;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\Subtitles\SubtitleCleanerFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** The text a person's cues make of a video's tracks, and the files the mux reads it from. */
#[CoversClass(EditedTrackWriter::class)]
#[CoversClass(WrittenTracks::class)]
final class EditedTrackWriterTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string SRT = "1\n00:00:01,000 --> 00:00:02,000\nOne\n\n2\n00:00:03,000 --> 00:00:04,000\nTwo\n\n3\n00:00:05,000 --> 00:00:06,000\nThree\n";

    private const string VTT = "WEBVTT - kept\n\nSTYLE\n::cue { color: red }\n\nfirst\n00:01.000 --> 00:02.000 line:10%\n<v Ann>One</v>\n\nNOTE kept\n\n00:03.000 --> 00:04.000\nTwo\n";

    private string $dir = '';

    /** How far from 0 the video's clock starts, in milliseconds. */
    private int $shiftMs = 0;

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('edited-track-writer');
    }

    public function testSeveralTracksAreWrittenEachInItsOwnFormatAndATrackNobodyChangedIsLeft(): void
    {
        $srt = $this->cues(self::SRT, 'srt');
        $vtt = $this->cues(self::VTT, 'vtt');

        $written = $this->write('/tv/Show.mkv', [
            new EditedTrack(0, 'srt', [self::with($srt[0], text: 'Edited'), $srt[1], $srt[2]], TrackRewrite::atStreamIndex(2, '22')),
            new EditedTrack(1, 'srt', $srt, TrackRewrite::atStreamIndex(3, '33')),
            new EditedTrack(2, 'vtt', [$vtt[0], self::with($vtt[1], text: 'Salt & pepper --> now')], TrackRewrite::atStreamIndex(4, '44')),
        ], [self::SRT, self::SRT, self::VTT]);

        self::assertSame([2, 4], array_map(static fn(TrackRewrite $rewrite): ?int => $rewrite->streamIndex, $written->rewrites));
        self::assertSame($written->paths, array_map(static fn(TrackRewrite $rewrite): ?string => $rewrite->contentPath, $written->rewrites));
        self::assertSame(str_replace("\nOne\n", "\nEdited\n", self::SRT), file_get_contents($written->paths[0]));
        self::assertSame(str_replace("\nTwo\n", "\nSalt &amp; pepper --&gt; now\n", self::VTT), file_get_contents($written->paths[1]));
        self::assertSame([5, 0, 0], [$written->cues, $written->shortened, $written->joined]);
    }

    /** An MKV keeps overlapping cues, and an MP4 gets one cue at a time, with the count of what changed. */
    public function testOverlappingCuesStayInAnMkvAndAreShortenedAndJoinedForAnMp4(): void
    {
        $srt = $this->cues(self::SRT, 'srt');
        $tracks = [new EditedTrack(0, 'srt', [self::with($srt[0], end: 3500), $srt[1], self::with($srt[2], start: 3000)], TrackRewrite::atStreamIndex(2, '22'))];

        $mkv = $this->write('/tv/Show.mkv', $tracks, [self::SRT]);
        $mov = $this->write('/tv/Show.MOV', $tracks, [self::SRT]);

        self::assertSame([3, 0, 0], [$mkv->cues, $mkv->shortened, $mkv->joined]);
        self::assertStringContainsString('00:00:01,000 --> 00:00:03,500', (string) file_get_contents($mkv->paths[0]));
        self::assertSame([2, 1, 1], [$mov->cues, $mov->shortened, $mov->joined]);
        self::assertSame("1\n00:00:01,000 --> 00:00:03,000\nOne\n\n2\n00:00:03,000 --> 00:00:06,000\nTwo\nThree\n", file_get_contents($mov->paths[0]));
    }

    /** A track holds no cue that ends before it starts, and a video can lose an SRT cue of no length, so both keep their text in the track. */
    public function testACueThatEndsBeforeItStartsEndsWhereItStarts(): void
    {
        $srt = $this->cues(self::SRT, 'srt');
        $vtt = $this->cues(self::VTT, 'vtt');

        $mkv = $this->write('/tv/Show.mkv', [
            new EditedTrack(0, 'srt', [self::with($srt[0], end: 500), self::with($srt[1], end: 3000), $srt[2]], TrackRewrite::atStreamIndex(2, '22')),
            new EditedTrack(1, 'vtt', [$vtt[0], self::with($vtt[1], end: 1)], TrackRewrite::atStreamIndex(3, '33')),
        ], [self::SRT, self::VTT]);
        $mp4 = $this->write('/tv/Show.mp4', [new EditedTrack(0, 'srt', [self::with($srt[0], end: 500), $srt[1], $srt[2]], TrackRewrite::atStreamIndex(2, '22'))], [self::SRT]);

        self::assertSame(str_replace(['00:00:02,000', '00:00:04,000'], ['00:00:01,001', '00:00:03,001'], self::SRT), file_get_contents($mkv->paths[0]));
        self::assertSame(str_replace('00:04.000', '00:03.000', self::VTT), file_get_contents($mkv->paths[1]));
        self::assertSame(str_replace('00:00:02,000', '00:00:01,001', self::SRT), file_get_contents($mp4->paths[0]));
    }

    /** The cues of a video whose clock starts late are joined on the video's own clock. */
    public function testCuesAreShortenedOnTheClockTheTrackKeeps(): void
    {
        $this->shiftMs = 600_000;
        $srt = $this->cues(self::SRT, 'srt');

        $written = $this->write('/tv/Show.mp4', [new EditedTrack(0, 'srt', [self::with($srt[0], end: 3500), $srt[1], $srt[2]], TrackRewrite::atStreamIndex(2, '22'))], [self::SRT]);

        self::assertSame([3, 1, 0], [$written->cues, $written->shortened, $written->joined]);
        self::assertStringStartsWith("1\n00:10:01,000 --> 00:10:03,000\nOne\n\n2\n00:10:03,000 --> 00:10:04,000\nTwo\n", (string) file_get_contents($written->paths[0]));
    }

    public function testADryRunCountsTheCuesAndWritesNoFile(): void
    {
        $srt = $this->cues(self::SRT, 'srt');

        $written = $this->write('/tv/Show.mkv', [new EditedTrack(0, 'srt', [$srt[0]], TrackRewrite::atStreamIndex(2, '22'))], [self::SRT], dryRun: true);

        self::assertCount(1, $written->rewrites);
        self::assertSame([1, []], [$written->cues, $written->paths]);
        self::assertSame([], glob($this->dir . '/*'));
    }

    public function testATrackThatCannotBeReadRemovesTheFilesWrittenBeforeIt(): void
    {
        $srt = $this->cues(self::SRT, 'srt');
        $edited = [self::with($srt[0], text: 'Edited')];

        $written = $this->writer([self::SRT])->write('/tv/Show.mkv', '/tv/Show.mkv', [
            new EditedTrack(0, 'srt', $edited, TrackRewrite::atStreamIndex(2, '22')),
            new EditedTrack(1, 'srt', $edited, TrackRewrite::atStreamIndex(3, '33')),
        ], false);

        self::assertTrue($written->isFailure());
        self::assertSame("Could not read a subtitle track of the video\nsubtitle track 2", $written->getMessage());
        self::assertSame([], glob($this->dir . '/*'));
    }

    /**
     * @param list<EditedTrack> $tracks
     * @param list<string> $texts
     */
    private function write(string $video, array $tracks, array $texts, bool $dryRun = false): WrittenTracks
    {
        $written = $this->writer($texts)->write($video, $video, $tracks, $dryRun);
        self::assertTrue($written->isSuccess(), $written->getMessage());

        return $written->getValue();
    }

    /** @param list<string> $texts The text of each track as the player shows it. */
    private function writer(array $texts): EditedTrackWriter
    {
        $trackText = self::createStub(SubtitleTrackText::class);
        $trackText->method('shiftMs')->willReturn($this->shiftMs);
        $trackText->method('read')->willReturnCallback(static function (string $video, int $track, string $format, bool $onFileClock = false) use ($texts): Result {
            if (!isset($texts[$track])) {
                return Result::commandFailure('No such track');
            }

            return Result::successWithString($onFileClock ? str_replace('00:00:0', '00:10:0', $texts[$track]) : $texts[$track]);
        });
        $temps = self::createStub(OutputTempPathProvider::class);
        $temps->method('forSource')->willReturnCallback(fn(string $source, ?string $extension = null): Result => Result::successWithString($this->dir . '/track-' . uniqid() . '.' . $extension));
        $logger = FileTransferFactory::silentLogger();

        return new EditedTrackWriter($trackText, SubtitleCleanerFactory::cueEditor(), $temps, FileTransferFactory::sameDevice(), $logger, new ResultHandler($logger));
    }

    /** @return list<EditedCue> */
    private function cues(string $text, string $format): array
    {
        return array_map(
            static fn(array $cue): EditedCue => new EditedCue($cue['start'], $cue['end'], $cue['text'], $cue['key']),
            SubtitleCleanerFactory::cueEditor()->cues($text, 'track.' . $format)->getValue(),
        );
    }

    private static function with(EditedCue $cue, ?int $start = null, ?int $end = null, ?string $text = null): EditedCue
    {
        return new EditedCue($start ?? $cue->startMs, $end ?? $cue->endMs, $text ?? $cue->text, $cue->from);
    }
}
