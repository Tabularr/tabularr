<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Subtitles;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\MovLanguageRefusal;
use App\MediaProcessing\Subtitles\Editing\EditedTrackWriter;
use App\MediaProcessing\Subtitles\Embedding\EmbeddedTrackRewriter;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\TrackRewrite;
use App\MediaProcessing\Subtitles\Extraction\SubtitleTrackText;
use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\MediaProcessing\Subtitles\Inventory\WaitingVideoTrack;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Plans\StagedTrackEditPlan;
use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\Staging\StagedCopyReplacer;
use App\Tasks\User\Subtitles\EditSubtitleTracksInStagedFiles;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\Subtitles\SubtitleCleanerFactory;
use Tests\Support\Subtitles\WaitingTracks;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Edit Subtitle Tracks in Staged Files writes the cues a person left in the Edit step into a new
 * copy, which takes the place of the copy that waits in Staged Files, and never touches the video
 * in the library. A copy that changed since the step read it, or that no longer waits, is left.
 */
#[AllowMockObjectsWithoutExpectations]
#[CoversClass(EditSubtitleTracksInStagedFiles::class)]
final class EditSubtitleTracksInStagedFilesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string ASS = "[Script Info]\nScriptType: v4.00+\n\n[V4+ Styles]\n"
        . "Format: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding\n"
        . "Style: Default,Arial,20,&H00FFFFFF,&H000000FF,&H00000000,&H00000000,0,0,0,0,100,100,0,0,1,2,0,2,10,10,10,1\n\n"
        . "[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
        . "Dialogue: 0,0:00:01.00,0:00:03.00,Default,,0,0,0,,the lamp is lit , friend .\n"
        . "Dialogue: 0,0:00:04.00,0:00:06.00,Default,,0,0,0,,Meet me at the dock\n";

    /** @var Result<null>|null What the rewriter answers a dry run's question, success when null. */
    private ?Result $dryRunRefusal = null;

    private string $dir = '';
    private string $video = '';
    private string $copy = '';
    /** @var list<WaitingVideoTrack> */
    private array $waiting = [];
    private TaskPlanRegistry $plans;
    /** @var list<array{list<TrackRewrite>, ?string, string}> each mux asked for: its rewrites, the file it was an output of, and the text of the first track */
    private array $muxes = [];
    /** @var list<array{int, string, string}> each copy put in a row's place */
    private array $replaced = [];
    /** How far from 0 the copy's clock starts, in milliseconds, as the track reader takes it off. */
    private int $shiftMs = 0;

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('edit-staged-tracks');
        mkdir($this->dir . '/.tmp');
        $this->video = $this->dir . '/Show - S01E01.mkv';
        $this->copy = $this->dir . '/.tmp/Show - S01E01.mkv';
        file_put_contents($this->video, 'the video in the library');
        file_put_contents($this->copy, 'the copy that waits');
        touch($this->copy, 1_790_000_000);
        $this->waiting = [new WaitingVideoTrack(41, 12, $this->video, $this->copy, 1, 'Signs', 'eng', 'en', 'ass', false, false, new SourceFingerprint(19, 1_790_000_000))];
        $this->plans = new TaskPlanRegistry();
    }

    public function testThePersonsCuesGoIntoANewCopyInTheRowsPlaceAndTheLibraryVideoStaysAsItIs(): void
    {
        $before = hash_file('sha256', $this->video);
        $cues = $this->cues();
        $this->givenPlan([[...$cues[0], 'text' => 'The lamp is lit, friend.'], $cues[1]]);

        $result = $this->task()->processItem(new TaskRunFile($this->copy));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->changed);
        self::assertFalse($outcome->isStaged());
        self::assertSame("Wrote 2 cues as they were edited into 1 subtitle track of the copy that waits in \u{2061}Staged Files\u{2062}", $outcome->report?->summary);
        self::assertCount(1, $this->muxes);
        [$rewrites, $outputFor, $text] = $this->muxes[0];
        self::assertSame([1], array_map(static fn(TrackRewrite $rewrite): ?int => $rewrite->subtitleOrdinal, $rewrites));
        self::assertSame($this->video, $outputFor, 'The new copy is written where the copy it replaces waits.');
        self::assertStringContainsString('Dialogue: 0,0:00:01.00,0:00:03.00,Default,,0,0,0,,The lamp is lit, friend.', $text);
        self::assertStringContainsString('Meet me at the dock', $text);
        self::assertSame([[41, $this->copy, $this->dir . '/.tmp/new.mkv']], $this->replaced);
        self::assertSame($before, hash_file('sha256', $this->video), 'No byte of the video in the library changed.');
        self::assertFileDoesNotExist($rewrites[0]->contentPath ?? '', 'The track written for the mux is removed.');
    }

    /** A dry run over a copy the rewrite would skip for a language its table lacks says so, as the real run skips it. */
    public function testADryRunOverACopyTheRewriteWouldSkipIsTheRefusal(): void
    {
        $cues = $this->cues();
        $this->givenPlan([[...$cues[0], 'text' => 'The lamp is lit, friend.'], $cues[1]]);
        $this->dryRunRefusal = Result::invalidArgumentFailure('A MOV file cannot hold the language code "fil". Convert this video to MKV first', LogLevel::Info, MovLanguageRefusal::NotHeld);

        $result = $this->task(dryRun: true)->processItem(new TaskRunFile($this->copy));

        self::assertNotNull(MovLanguageRefusal::in($result), $result->getMessage());
        self::assertSame([], $this->muxes);
    }

    public function testACopyThatChangedAfterTheStepReadItIsLeftAsItIs(): void
    {
        $cues = $this->cues();
        $this->givenPlan([[...$cues[0], 'text' => 'Edited']]);
        file_put_contents($this->copy, 'another copy now');

        $result = $this->task()->processItem(new TaskRunFile($this->copy));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue($result->getValue()->isSkipped());
        self::assertSame([], $this->muxes);
        self::assertSame([], $this->replaced);
    }

    public function testACopyThatNoLongerWaitsIsLeftAsItIs(): void
    {
        $cues = $this->cues();
        $this->givenPlan([[...$cues[0], 'text' => 'Edited']]);
        $this->waiting = [];

        $result = $this->task()->processItem(new TaskRunFile($this->copy));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame("The copy no longer waits in \u{2061}Staged Files\u{2062}, because it was accepted or rejected", $result->getValue()->report?->summary, 'A skip reason carries its marks as the invisible characters the report draws.');
        self::assertSame([], $this->muxes);
    }

    public function testCuesThatAreTheTracksOwnWriteNothing(): void
    {
        $this->givenPlan($this->cues());

        $result = $this->task()->processItem(new TaskRunFile($this->copy));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFalse($result->getValue()->hasEffect());
        self::assertSame([], $this->muxes);
    }

    /**
     * A copy whose clock starts 599.979 seconds from 0, as an MKV cut out of a longer recording,
     * shows its cues on the clock the player shows, and the edit is written on the copy's own
     * clock, so the cue the person left keeps the time the copy holds to the millisecond.
     */
    public function testAnEditOfACopyWhoseClockStartsFarFromZeroIsWrittenOnTheCopysOwnClock(): void
    {
        $this->shiftMs = 599_979;
        $cues = $this->cues(self::shown());
        $this->givenPlan([[...$cues[0], 'text' => 'The lamp is lit, friend.'], $cues[1]]);

        $result = $this->task()->processItem(new TaskRunFile($this->copy));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertCount(1, $this->muxes);
        $text = $this->muxes[0][2];
        self::assertStringContainsString("Dialogue: 0,0:10:01.00,0:10:03.00,Default,,0,0,0,,The lamp is lit, friend.\n", $text);
        self::assertStringContainsString("Dialogue: 0,0:10:04.00,0:10:06.00,Default,,0,0,0,,Meet me at the dock\n", $text);
    }

    /** The track on the copy's own clock, which starts 599.979 seconds from 0. */
    private static function onFileClock(): string
    {
        return str_replace(['0:00:01.00,0:00:03.00', '0:00:04.00,0:00:06.00'], ['0:10:01.00,0:10:03.00', '0:10:04.00,0:10:06.00'], self::ASS);
    }

    /** The same track on the clock the player shows, as ffmpeg writes ASS to the hundredth. */
    private static function shown(): string
    {
        return str_replace(['0:00:01.00,0:00:03.00', '0:00:04.00,0:00:06.00'], ['0:00:01.02,0:00:03.02', '0:00:04.02,0:00:06.02'], self::ASS);
    }

    /** @return list<array{start: int, end: int, text: string, from: string}> the track's cues as the Edit step reads them */
    private function cues(string $text = self::ASS): array
    {
        return array_map(
            static fn(array $cue): array => ['start' => $cue['start'], 'end' => $cue['end'], 'text' => $cue['text'], 'from' => $cue['key']],
            SubtitleCleanerFactory::cueEditor()->cues($text, 'track.ass')->getValue(),
        );
    }

    /** @param list<array{start: int, end: int, text: string, from: string}> $cues */
    private function givenPlan(array $cues): void
    {
        $plan = StagedTrackEditPlan::fromArray(['version' => 1, 'entries' => [[
            'staged_id' => 41,
            'video_id' => 12,
            'path' => $this->copy,
            'fingerprint' => ['size' => 19, 'mtime' => 1_790_000_000],
            'tracks' => [['track' => 1, 'format' => 'ass', 'cues' => $cues]],
        ]]]);
        self::assertTrue($plan->isSuccess(), $plan->getMessage());
        $this->plans->initialize($plan->getValue(), [$this->copy => $plan->getValue()->entries()[0]]);
    }

    private function task(bool $dryRun = false): EditSubtitleTracksInStagedFiles
    {
        $logger = self::createStub(LoggerInterface::class);
        $config = self::createStub(Config::class);
        $options = new RunOptions([]);
        $options->setScriptDefaults(['dry_run' => $dryRun]);
        $config->method('runOptions')->willReturn($options);
        $trackText = self::createStub(SubtitleTrackText::class);
        $trackText->method('read')->willReturnCallback(fn(string $path, int $track, string $format, bool $onFileClock = false): Result => $path === $this->copy && $track === 1 && $format === 'ass'
            ? Result::successWithString($this->shiftMs === 0 ? self::ASS : ($onFileClock ? self::onFileClock() : self::shown()))
            : Result::commandFailure('No such track'));
        $trackText->method('shiftMs')->willReturnCallback(fn(string $path): int => $path === $this->copy ? $this->shiftMs : 0);
        $rewriter = self::createStub(EmbeddedTrackRewriter::class);
        $rewriter->method('checkInADryRun')->willReturnCallback(fn(): Result => $this->dryRunRefusal ?? Result::success());
        $rewriter->method('rewrite')->willReturnCallback(function (TaskRunFile $video, array $rewrites, ?string $outputFor = null): Result {
            /** @var list<TrackRewrite> $rewrites */
            self::assertSame($this->copy, $video->getRealPath());
            $this->muxes[] = [$rewrites, $outputFor, (string) file_get_contents((string) $rewrites[0]->contentPath)];
            file_put_contents($this->dir . '/.tmp/new.mkv', 'the edited copy');

            return Result::successWithString($this->dir . '/.tmp/new.mkv');
        });
        $replacer = self::createStub(StagedCopyReplacer::class);
        $replacer->method('replace')->willReturnCallback(function (int $id, string $old, string $new): Result {
            $this->replaced[] = [$id, $old, $new];

            return Result::success();
        });
        $temps = self::createStub(OutputTempPathProvider::class);
        $count = 0;
        $temps->method('forSource')->willReturnCallback(function (string $source, ?string $extension = null) use (&$count): Result {
            self::assertSame($this->video, $source, 'The track for the mux is written where the copies wait.');

            return Result::successWithString($this->dir . '/.tmp/track-' . ++$count . '.' . $extension);
        });

        return new EditSubtitleTracksInStagedFiles(
            $config,
            $logger,
            new ResultHandler($logger),
            $this->plans,
            new WaitingTracks($this->waiting),
            new EditedTrackWriter($trackText, SubtitleCleanerFactory::cueEditor(), $temps, FileTransferFactory::sameDevice(), $logger, new ResultHandler($logger)),
            $rewriter,
            $replacer,
            self::createStub(SubtitleHelper::class),
        );
    }
}
