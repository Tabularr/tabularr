<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Check;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Library\Cleanup\TrashPathProvider;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Embedding\BlankSubtitleFormat;
use App\MediaProcessing\Subtitles\Extraction\SubtitleExtractorUsingFfmpeg;
use App\MediaProcessing\Subtitles\Extraction\SubtitleExtractorUsingMkvMerge;
use App\MediaProcessing\Subtitles\Metadata\ContainerSubtitleTracks;
use App\MediaProcessing\Subtitles\Metadata\ContainerTrackFailure;
use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackProvider;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Results\BlockedReasons;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\User\Check\CheckSubtitleLanguages;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\BuildsMislabeledSubtitleTask;

/**
 * CheckSubtitleLanguages flags a subtitle when its text reads reliably as a language
 * other than its tag, or as any language when it has no tag. Embedded tracks, the subtitle
 * files beside a video and a subtitle file on its own are all checked, each once per run.
 */
final class CheckSubtitleLanguagesTest extends TestCase
{
    use BuildsMislabeledSubtitleTask;

    private const string SHORT_TEXT = "1\n00:00:01,000 --> 00:00:02,000\nHello there.\n";

    private static function assertFlagged(?ProcessOutcome $outcome, string $summary): void
    {
        self::assertNotNull($outcome);
        self::assertTrue($outcome->matched, 'the item is flagged');
        self::assertSame($summary, $outcome->report?->summary);
    }

    private static function assertNotFlagged(?ProcessOutcome $outcome, string $message = ''): void
    {
        self::assertNotNull($outcome);
        self::assertFalse($outcome->matched, $message);
        self::assertNotSame(ItemResolution::Failed, $outcome->resolution, $message);
    }

    public function testAnEnglishTrackWhoseTextIsSpanishIsFlagged(): void
    {
        $video = $this->file('Movie.mkv');
        $task = $this->task(tracks: [$this->track(3, 'eng', self::spanish())]);

        self::assertFlagged($this->runOne($task, $video), 'Track 3: Tagged English, but the text reads as Spanish');
    }

    public function testAnEnglishTrackWhoseTextIsEnglishIsNotFlagged(): void
    {
        $video = $this->file('Movie.mkv');
        $task = $this->task(tracks: [$this->track(3, 'eng', self::english())]);

        self::assertNotFlagged($this->runOne($task, $video));
    }

    /** A Spanish track tagged Spanish beside the English one is not a mislabeled track. */
    public function testACorrectlyTaggedForeignTrackDoesNotFlagTheFile(): void
    {
        $video = $this->file('Movie.mkv');
        $tracks = [$this->track(2, 'eng', self::english()), $this->track(3, 'spa', self::spanish())];

        self::assertNotFlagged($this->runOne($this->task(tracks: $tracks), $video), 'default languages leave spa unchecked');
        self::assertNotFlagged($this->runOne($this->task(['languages' => []], $tracks), $video), 'checked, and it reads as tagged');
    }

    public function testAnUntaggedTrackIsFlaggedWithTheLanguageItReadsAs(): void
    {
        $video = $this->file('Movie.mkv');
        $task = $this->task(tracks: [$this->track(2, 'und', self::english())]);

        self::assertFlagged($this->runOne($task, $video), 'Track 2: Has no language tag, and the text reads as English');
    }

    public function testATrackTooShortToJudgeIsNotFlagged(): void
    {
        $video = $this->file('Movie.mkv');
        $task = $this->task(['languages' => []], [$this->track(2, 'fre', self::SHORT_TEXT)]);

        self::assertNotFlagged($this->runOne($task, $video));
    }

    /** No detection can agree with a tag the detector cannot read, so the tag is not compared. */
    public function testATagTheDetectorCannotReadIsNotFlagged(): void
    {
        $video = $this->file('Movie.mkv');
        $task = $this->task(['languages' => []], [$this->track(2, 'swa', self::english())]);

        self::assertNotFlagged($this->runOne($task, $video));
    }

    public function testEveryFlaggedTrackIsListed(): void
    {
        $video = $this->file('Movie.mkv');
        $tracks = [$this->track(2, 'eng', self::spanish()), $this->track(4, 'und', self::english())];

        self::assertFlagged($this->runOne($this->task(tracks: $tracks), $video), 'Track 2: Tagged English, but the text reads as Spanish; Track 4: Has no language tag, and the text reads as English');
    }

    public function testAnImageTrackIsNotRead(): void
    {
        $video = $this->file('Movie.mkv');
        $task = $this->task(tracks: [$this->track(2, 'eng', self::spanish(), 'sup')]);

        self::assertNotFlagged($this->runOne($task, $video));
    }

    public function testOnlyTheTracksToCheckAreExtracted(): void
    {
        $video = $this->file('Movie.mkv');
        $english = $this->track(2, 'eng', self::spanish());
        $tracks = [$english, $this->track(3, 'spa', self::spanish()), $this->track(4, 'eng', '', 'sup')];

        $extractor = $this->createMock(SubtitleExtractorUsingMkvMerge::class);
        $extractor->expects(self::once())
            ->method('extractSubtitles')
            ->with(self::anything(), self::callback(
                static fn(SubtitleTrackCollection $selected): bool => array_map(
                    static fn(SubtitleTrack $track): int => $track->getId(),
                    $selected->toArray(),
                ) === [2],
            ))
            ->willReturn(Result::success());

        self::assertFlagged($this->runOne($this->task(tracks: $tracks, mkvMergeExtractor: $extractor), $video), 'Track 2: Tagged English, but the text reads as Spanish');
    }

    public function testAMatroskaVideoIsExtractedByMkvextractAndAnyOtherByFfmpeg(): void
    {
        foreach (['Movie.mkv' => true, 'Movie.mp4' => false] as $name => $matroska) {
            $video = $this->file($name);
            $mkvMerge = $this->createMock(SubtitleExtractorUsingMkvMerge::class);
            $mkvMerge->expects($matroska ? self::once() : self::never())->method('extractSubtitles')->willReturn(Result::success());
            $ffmpeg = $this->createMock(SubtitleExtractorUsingFfmpeg::class);
            $ffmpeg->expects($matroska ? self::never() : self::once())->method('extractSubtitles')->willReturn(Result::success());

            $task = $this->task(tracks: [$this->track(2, 'eng', self::spanish())], mkvMergeExtractor: $mkvMerge, ffmpegExtractor: $ffmpeg);

            self::assertFlagged($this->runOne($task, $video), 'Track 2: Tagged English, but the text reads as Spanish');
        }
    }

    /**
     * An MP4 or an M4V is read through its container's subtitle streams, as every other embedded
     * subtitle task reads it, because mkvmerge gives an MP4's timed text track no format, which
     * Subtitle Formats to Check would leave out, and numbers it by its track ID, where FFmpeg
     * extracts by the place among the subtitle streams. Two text tracks of different languages
     * are both read, the one whose text is not its tag is flagged under its stream's number, and
     * FFmpeg extracts each by its place.
     */
    public function testAnMp4OrM4vIsReadThroughItsContainerSubtitleStreams(): void
    {
        foreach (['Movie.mp4', 'Movie.m4v'] as $name) {
            $video = $this->file($name);
            // What mkvmerge reads in the file: two timed text tracks with no format, by track ID.
            $mkvmergeTracks = [$this->track(2, 'eng', self::english(), ''), $this->track(3, 'spa', self::spanish(), '')];
            $containerTracks = $this->createMock(ContainerSubtitleTracks::class);
            $containerTracks->expects(self::once())->method('read')->willReturn(Result::successWithObject(new SubtitleTrackCollection([
                $this->track(0, 'eng', self::english(), 'srt', 2),
                $this->track(1, 'eng', self::spanish(), 'srt', 3),
            ])));
            $extracted = [];
            $ffmpeg = $this->createMock(SubtitleExtractorUsingFfmpeg::class);
            $ffmpeg->expects(self::once())->method('extractSubtitles')->willReturnCallback(static function (TaskRunFile $file, SubtitleTrackCollection $tracks) use (&$extracted): Result {
                $extracted = array_map(static fn(SubtitleTrack $track): int => $track->getId(), iterator_to_array($tracks));

                return Result::success();
            });

            $task = $this->task(tracks: $mkvmergeTracks, ffmpegExtractor: $ffmpeg, containerTracks: $containerTracks);

            self::assertFlagged($this->runOne($task, $video), 'Track 3: Tagged English, but the text reads as Spanish');
            self::assertSame([0, 1], array_values($extracted), $name . ' is extracted by the place of each track among the subtitle streams.');
        }
    }

    /** An MP4 whose stored MediaInfo is older than the file is held back with the reason, as the other embedded tasks hold it. */
    public function testAnMp4WhoseStoredMediaInfoIsOlderThanTheFileIsHeldBack(): void
    {
        $video = $this->file('Movie.mp4');
        $containerTracks = self::createStub(ContainerSubtitleTracks::class);
        $containerTracks->method('read')->willReturn(Result::invalidMetadataFailure('stale')->withFailureReason(ContainerTrackFailure::StaleMediaInfo));

        $outcome = $this->runOne($this->task(options: ['subtitle_source' => 'embedded'], containerTracks: $containerTracks), $video);

        self::assertNotNull($outcome);
        self::assertTrue($outcome->isSkipped());
        self::assertSame('The stored media information is older than the file', $outcome->report?->summary);
    }

    public function testAFailedExtractionFailsTheVideo(): void
    {
        $video = $this->file('Movie.mkv');
        $extractor = self::createStub(SubtitleExtractorUsingMkvMerge::class);
        $extractor->method('extractSubtitles')->willReturn(Result::dependencyFailure('mkvextract failed'));
        $task = $this->task(tracks: [$this->track(2, 'eng', self::spanish())], mkvMergeExtractor: $extractor);

        $outcome = $this->runOne($task, $video);

        self::assertSame(ItemResolution::Failed, $outcome?->resolution);
        self::assertSame('Could not extract the subtitles', $outcome->report?->summary);
    }

    public function testATrackListThatCannotBeReadFailsTheVideo(): void
    {
        $video = $this->file('Movie.mkv');
        $provider = self::createStub(SubtitleTrackProvider::class);
        $provider->method('getTrackCollection')->willReturn(Result::parsingFailure('no tracks'));

        $outcome = $this->runOne($this->task(trackProvider: $provider), $video);

        self::assertSame(ItemResolution::Failed, $outcome?->resolution);
    }

    public function testAVideoWithoutSubtitlesIsNotFlagged(): void
    {
        self::assertNotFlagged($this->runOne($this->task(), $this->file('Movie.mkv')));
    }

    public function testASubtitleFileBesideTheVideoIsChecked(): void
    {
        $video = $this->file('Movie.mkv');
        $this->file('Movie.en.srt', self::spanish());
        $this->file('Movie.es.srt', self::spanish());
        $this->file('Other.en.srt', self::spanish());

        self::assertFlagged($this->runOne($this->task(), $video), 'Movie.en.srt: Tagged English, but the text reads as Spanish');
    }

    /** A rival's mislabeled subtitle is reported through its owner in either processing order. */
    public function testARivalsMislabeledSubtitleIsReportedOnlyForItsOwnVideo(): void
    {
        $video = $this->file('Movie.mkv');
        $extended = $this->file('Movie.Extended.mkv');
        $this->file('Movie.en.srt', self::english());
        $this->file('Movie.Extended.en.srt', self::spanish());

        foreach ([[$video, $extended], [$extended, $video]] as $paths) {
            $outcomes = $this->runBatch($this->task(), $paths);

            self::assertNotFlagged($outcomes[$video]);
            self::assertFlagged($outcomes[$extended], 'Movie.Extended.en.srt: Tagged English, but the text reads as Spanish');
        }
    }

    public function testASubtitleFileOnItsOwnIsChecked(): void
    {
        $subtitle = $this->file('Course Overview-es.en.srt', self::spanish());

        self::assertFlagged($this->runOne($this->task(), $subtitle), 'Tagged English, but the text reads as Spanish');
    }

    public function testASubtitleFileWithNoLanguageInItsNameIsUntagged(): void
    {
        $subtitle = $this->file('Movie.srt', self::english());

        self::assertFlagged($this->runOne($this->task(), $subtitle), 'Has no language tag, and the text reads as English');
    }

    /** The walk can reach a sidecar before or after its video, and either way it is read once. */
    public function testASidecarIsCheckedOncePerRunWhicheverItemReachesItFirst(): void
    {
        $video = $this->file('Movie.mkv');
        $sidecar = $this->file('Movie.en.srt', self::spanish());

        $sidecarFirst = $this->runBatch($this->task(), [$sidecar, $video]);
        self::assertFlagged($sidecarFirst[$sidecar], 'Tagged English, but the text reads as Spanish');
        self::assertNotFlagged($sidecarFirst[$video], 'already checked through the sidecar item');
        self::assertSame(ItemResolution::Skipped, $sidecarFirst[$video]?->resolution);
        self::assertSame("A subtitle's text does not match its language tag, as listed under Movie.en.srt", $sidecarFirst[$video]->report?->summary);

        $videoFirst = $this->runBatch($this->task(), [$video, $sidecar]);
        self::assertFlagged($videoFirst[$video], 'Movie.en.srt: Tagged English, but the text reads as Spanish');
        self::assertNotFlagged($videoFirst[$sidecar], 'already checked through the video');
        self::assertSame(ItemResolution::Skipped, $videoFirst[$sidecar]?->resolution);
        self::assertSame("A subtitle's text does not match its language tag, as listed under Movie.mkv", $videoFirst[$sidecar]->report?->summary);
    }

    /** One processor drains many runs, so a sidecar checked in one run is checked again in the next. */
    public function testTheNextRunChecksTheSidecarAgain(): void
    {
        $video = $this->file('Movie.mkv');
        $this->file('Movie.en.srt', self::spanish());
        $task = $this->task();

        self::assertFlagged($this->runOne($task, $video), 'Movie.en.srt: Tagged English, but the text reads as Spanish');
        self::assertFlagged($this->runOne($task, $video), 'Movie.en.srt: Tagged English, but the text reads as Spanish');
    }

    public function testAnUnreadableSubtitleFileFailsItsItem(): void
    {
        $subtitle = $this->file('Movie.en.srt', self::spanish());
        $task = $this->task();
        unlink($subtitle);
        mkdir($subtitle);

        $outcome = $this->runOne($task, $subtitle);

        self::assertSame(ItemResolution::Failed, $outcome?->resolution);
        self::assertSame('Could not read the subtitle file', $outcome->report?->summary);
    }

    /** A video whose only subtitle cannot be read has one, so it does not read as having none. */
    public function testAVideoWhoseOnlyTrackCannotBeReadFails(): void
    {
        $track = $this->track(3, 'eng', self::spanish());
        unlink($track->getSubtitleFile()->getRealPath());

        $outcome = $this->runOne($this->task(tracks: [$track]), $this->file('Movie.mkv'));

        self::assertSame(ItemResolution::Failed, $outcome?->resolution);
        self::assertSame('Could not read the subtitle track', $outcome->report?->summary);
    }

    /** A subtitle file whose text is in its tagged language says so in a whole sentence that names the language. */
    public function testASubtitleFileWhoseTextMatchesItsTagSaysSo(): void
    {
        $outcome = $this->runOne($this->task(), $this->file('Movie.en.srt', self::english()));

        self::assertNotFlagged($outcome);
        self::assertSame("The subtitle's text matches its English tag", $outcome?->report?->summary);
        self::assertSame([], $outcome->report->details);
    }

    /** Each subtitle of a video gets a line that answers whether its text matches its tag. */
    public function testAVideoWhoseSubtitlesAllMatchSaysSoForEach(): void
    {
        $video = $this->file('Movie.mkv');
        $this->file('Movie.es.srt', self::spanish());
        $tracks = [$this->track(2, 'eng', self::english()), $this->track(3, 'spa', self::spanish())];

        $outcome = $this->runOne($this->task(['languages' => []], $tracks), $video);

        self::assertNotFlagged($outcome);
        self::assertSame("Every subtitle's text matches its language tag", $outcome?->report?->summary);
        self::assertSame(
            ['Movie.es.srt: The text matches its Spanish tag', 'Track 2: The text matches its English tag', 'Track 3: The text matches its Spanish tag'],
            array_map(static fn($detail): string => $detail->text, $outcome->report->details),
        );
    }

    /** A subtitle the check cannot judge is named with the reason, and the answer covers only the others. */
    public function testASubtitleTheCheckCannotJudgeIsNamedWithTheReason(): void
    {
        $video = $this->file('Movie.mkv');
        $tracks = [$this->track(2, 'eng', self::english()), $this->track(3, 'swa', self::english()), $this->track(4, 'fre', self::SHORT_TEXT)];

        $outcome = $this->runOne($this->task(['languages' => []], $tracks), $video);

        self::assertNotFlagged($outcome);
        self::assertSame('The text matches its language tag in every subtitle the check could judge', $outcome?->report?->summary);
        self::assertSame(
            ['Track 2: The text matches its English tag', 'Track 3: Tagged Swahili, a language the check cannot read', 'Track 4: Tagged French, but the language of the text could not be told'],
            array_map(static fn($detail): string => $detail->text, $outcome->report->details),
        );
    }

    /**
     * A file none of whose subtitles could be judged names the cause they share, or counts them and
     * their causes, with a line for each, and is blocked either way.
     *
     * @param list<array{string, string}> $tagsAndTexts
     * @param list<string> $lines
     */
    #[\PHPUnit\Framework\Attributes\TestWith([[['fre', self::SHORT_TEXT]], 'The language of the text could not be told', ['Track 2: Tagged French, but the language of the text could not be told']])]
    #[\PHPUnit\Framework\Attributes\TestWith([[['swa', self::SHORT_TEXT], ['swa', self::SHORT_TEXT]], 'The tag names a language the check cannot read', ['Track 2: Tagged Swahili, a language the check cannot read', 'Track 3: Tagged Swahili, a language the check cannot read']])]
    #[\PHPUnit\Framework\Attributes\TestWith([[['swa', self::SHORT_TEXT], ['fre', self::SHORT_TEXT]], '2 subtitles could not be judged, for 2 different reasons', ['Track 2: Tagged Swahili, a language the check cannot read', 'Track 3: Tagged French, but the language of the text could not be told']])]
    public function testAFileNoneOfWhoseSubtitlesCouldBeJudgedNamesEveryCause(array $tagsAndTexts, string $summary, array $lines): void
    {
        $tracks = [];
        foreach ($tagsAndTexts as $index => [$tag, $text]) {
            $tracks[] = $this->track($index + 2, $tag, $text);
        }
        $outcome = $this->runOne($this->task(['languages' => []], $tracks), $this->file('Movie.mkv'));

        self::assertSame($summary, $outcome?->report?->summary);
        self::assertSame($lines, self::lines($outcome));
        self::assertTrue(BlockedReasons::contain(CheckSubtitleLanguages::class, $summary));
    }

    /** A video with one unreadable track among readable ones says so beside its verdict. */
    public function testACleanVideoSaysHowManySubtitlesCouldNotBeRead(): void
    {
        $unreadable = $this->track(3, 'eng', self::english());
        unlink($unreadable->getSubtitleFile()->getRealPath());

        $outcome = $this->runOne($this->task(tracks: [$this->track(2, 'eng', self::english()), $unreadable]), $this->file('Movie.mkv'));

        self::assertSame("The subtitle's text matches its English tag", $outcome?->report?->summary);
        self::assertSame('Could not read 1 subtitle', $outcome->report->details[0]->text ?? null);
    }

    /** A preview the run log does not store at its default level shows the user nothing. */
    public function testThePreviewReachesTheRunLogAtItsDefaultLevel(): void
    {
        $messages = [];
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('info')->willReturnCallback(static function (mixed $message) use (&$messages): void {
            $messages[] = is_string($message) ? $message : '';
        });
        $video = $this->file('Movie.mkv');

        $this->runOne($this->task(['preview_lines' => 1, 'backup_to_trash' => false], [$this->track(3, 'eng', self::spanish())], logger: $logger), $video);

        self::assertCount(1, preg_grep('/^\d\d:\d\d:\d\d,\d{3}: /', $messages) ?: []);
    }

    public function testADryRunCopiesNoTrackToTheTrash(): void
    {
        $trash = $this->createTemporaryDirectory('mislabeled-dry-trash');
        $task = $this->task(tracks: [$this->track(3, 'eng', self::spanish())], trashDir: $trash);
        (new \ReflectionProperty(\App\Tasks\Batch\Processors\AbstractBatchProcessor::class, 'runOptions'))
            ->setValue($task, \Tests\Support\RunOptionsFactory::with(['dry_run' => true]));
        $item = new TaskRunFile($this->file('Movie.mkv'));
        $batch = new BatchContext([$item]);

        $task->processBatch($batch);

        self::assertFlagged($batch->getOutcome($item), 'Track 3: Tagged English, but the text reads as Spanish');
        self::assertNull($item->getItemDataValue('__trash_files'));
        self::assertSame([], array_values(array_diff(scandir($trash) ?: [], ['.', '..'])));
    }

    public function testAFlaggedTrackIsCopiedToTheTrashAndRecordedInTheLedger(): void
    {
        $trash = $this->createTemporaryDirectory('mislabeled-trash');
        $video = $this->file('Movie.mkv');
        $task = $this->task(['backup_to_trash' => true], [$this->track(3, 'eng', self::spanish())], trashDir: $trash);

        $item = new TaskRunFile($video);
        $task->processBatch(new BatchContext([$item]));

        /** @var list<array{role: string}> $recorded */
        $recorded = $item->getItemDataValue('__trash_files') ?? [];
        self::assertSame(['original_subtitle'], array_column($recorded, 'role'), 'a copy no ledger names is never expired');
        self::assertNotSame([], array_diff(scandir($trash) ?: [], ['.', '..']), 'the copy reached the trash');
    }

    /**
     * The copy of a flagged track is a courtesy, so a trash disk without the room an output needs
     * leaves it unwritten, and the track is still flagged.
     */
    public function testAFullTrashDiskWritesNoCopyAndTheTrackIsStillFlagged(): void
    {
        $trash = $this->createTemporaryDirectory('mislabeled-full-trash');
        $task = $this->task(['backup_to_trash' => true], [$this->track(3, 'eng', self::spanish())], trashDir: $trash, freeSpace: 10.0);
        $item = new TaskRunFile($this->file('Movie.mkv'));
        $batch = new BatchContext([$item]);

        $task->processBatch($batch);

        self::assertFlagged($batch->getOutcome($item), 'Track 3: Tagged English, but the text reads as Spanish');
        self::assertNull($item->getItemDataValue('__trash_files'));
        self::assertSame([], self::filesUnder($trash));
    }

    /** @return list<string> */
    private static function filesUnder(string $folder): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo) {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }

    /** @return iterable<string, array{array<string, bool>}> */
    public static function runsThatCopyNothing(): iterable
    {
        yield 'Copy Flagged to Trash off' => [['backup_to_trash' => false]];
        yield 'the defaults, because copying is more than a check' => [[]];
    }

    /** @param array<string, bool> $options */
    #[DataProvider('runsThatCopyNothing')]
    public function testARunThatCopiesNothingLeavesTheTrashAndLedgerEmpty(array $options): void
    {
        $trash = $this->createTemporaryDirectory('mislabeled-disabled-trash');
        $video = $this->file('Movie.mkv');
        $provider = self::createMock(TrashPathProvider::class);
        $provider->expects(self::never())->method('getTrashVariantFile')
            ->willReturn(Result::invalidArgumentFailure('Backup is disabled.'));
        $task = $this->task(
            options: $options,
            tracks: [$this->track(3, 'eng', self::spanish())],
            trashDir: $trash,
            trashPathProvider: $provider,
        );
        $item = new TaskRunFile($video);
        $batch = new BatchContext([$item]);
        $task->processBatch($batch);

        self::assertFlagged($batch->getOutcome($item), 'Track 3: Tagged English, but the text reads as Spanish');
        self::assertNull($item->getItemDataValue('__trash_files'));
        self::assertSame([], array_values(array_diff(scandir($trash) ?: [], ['.', '..'])));
    }

    public function testAFlaggedSidecarIsNotCopied(): void
    {
        $trash = $this->createTemporaryDirectory('mislabeled-trash');
        $video = $this->file('Movie.mkv');
        $this->file('Movie.en.srt', self::spanish());

        $item = new TaskRunFile($video);
        $this->task(trashDir: $trash)->processBatch(new BatchContext([$item]));

        self::assertNull($item->getItemDataValue('__trash_files'));
        self::assertSame([], array_values(array_diff(scandir($trash) ?: [], ['.', '..'])));
    }

    public function testTheFlaggedTrackIsLoggedWithItsConfidenceAndRunnerUp(): void
    {
        $messages = [];
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('verbose')->willReturnCallback(static function (mixed $message) use (&$messages): void {
            $messages[] = is_string($message) ? $message : '';
        });
        $video = $this->file('Movie.mkv');

        $this->runOne($this->task(['preview_lines' => 0], [$this->track(3, 'eng', self::spanish())], logger: $logger), $video);

        self::assertMatchesRegularExpression(
            '/^Track 3 eng reads as Spanish, confidence \d+%, runner-up \w+\.$/',
            $messages[0] ?? '',
        );
    }

    public function testAnUppercaseSidecarExtensionIsStillChecked(): void
    {
        $subtitle = $this->file('Movie.en.SRT', self::spanish());

        self::assertFlagged($this->runOne($this->task(), $subtitle), 'Tagged English, but the text reads as Spanish');
    }

    public function testAnExcludedSidecarLanguageSkipsEvenWhenItsTextDisagrees(): void
    {
        $subtitle = $this->file('Movie.fr.srt', self::spanish());

        self::assertNotFlagged($this->runOne($this->task(['languages' => ['eng']]), $subtitle));
    }

    public function testNoSelectedEmbeddedTracksMakesNoExtractionRequest(): void
    {
        $extractor = $this->createMock(SubtitleExtractorUsingMkvMerge::class);
        $extractor->expects(self::never())->method('extractSubtitles');
        $video = $this->file('Movie.mkv');

        self::assertNotFlagged($this->runOne($this->task(
            tracks: [$this->track(2, 'spa', self::spanish())],
            mkvMergeExtractor: $extractor,
        ), $video));
    }


    /**
     * A file whose subtitles are all outside the languages or formats the run checks says so,
     * rather than that it has none, because a person reading "No subtitle found" beside a video
     * with a French track would think the check missed it.
     */
    public function testAVideoWhoseOnlySubtitleIsLeftOutSaysWhy(): void
    {
        $video = $this->file('Movie.mkv');

        $outcome = $this->runOne($this->task(['backup_to_trash' => false], [$this->track(2, 'fre', self::spanish())]), $video);

        self::assertNotNull($outcome);
        self::assertSame(ItemResolution::Skipped, $outcome->resolution);
        self::assertSame(NameMark::fromStars('The check leaves out the subtitle, because its language or format is not in *Tagged Languages to Check* or *Subtitle Formats to Check*'), $outcome->report?->summary);
    }

    public function testAVideoWhoseSubtitlesAreAllLeftOutSaysSoForEach(): void
    {
        $video = $this->file('Movie.mkv');
        $this->file('Movie.es.srt', self::spanish());

        $outcome = $this->runOne($this->task(['backup_to_trash' => false], [$this->track(2, 'fre', self::spanish()), $this->track(3, 'eng', self::english(), 'sup')]), $video);

        self::assertNotNull($outcome);
        self::assertSame(NameMark::fromStars("The check leaves out every subtitle, because each one's language or format is not in *Tagged Languages to Check* or *Subtitle Formats to Check*"), $outcome->report?->summary);
    }

    /** A clean answer that left subtitles out says how many, so "every subtitle" is not read as all of the file's. */
    public function testACleanVideoWithSubtitlesLeftOutNamesHowMany(): void
    {
        $video = $this->file('Movie.mkv');
        $this->file('Movie.es.srt', self::english());

        $outcome = $this->runOne($this->task(['backup_to_trash' => false], [$this->track(3, 'eng', self::english()), $this->track(4, 'fre', self::english())]), $video);

        self::assertNotNull($outcome);
        self::assertFalse($outcome->matched);
        self::assertSame("The subtitle's text matches its English tag", $outcome->report?->summary);
        self::assertSame(
            ['The check left out 2 subtitles, because their language or format is not in ' . NameMark::of('Tagged Languages to Check') . ' or ' . NameMark::of('Subtitle Formats to Check')],
            array_map(static fn(FileReportDetail $detail): string => $detail->text, $outcome->report->details),
        );
    }

    public function testASubtitleFileRunOnItsOwnInALanguageLeftOutSaysWhy(): void
    {
        $subtitle = $this->file('Movie.es.srt', self::spanish());

        $outcome = $this->runOne($this->task(['backup_to_trash' => false]), $subtitle);

        self::assertNotNull($outcome);
        self::assertSame(NameMark::fromStars('The check leaves out the subtitle, because its language or format is not in *Tagged Languages to Check* or *Subtitle Formats to Check*'), $outcome->report?->summary);
    }

    /** @return iterable<string, array{string, string}> */
    public static function reportPaths(): iterable
    {
        yield 'matching language' => ['clean', "The subtitle's text matches its English tag"];
        yield 'no subtitles' => ['empty', 'No subtitle found'];
        yield 'flagged language' => ['flagged', 'Track 3: Tagged English, but the text reads as Spanish'];
        yield 'dry run flagged language' => ['dry', 'Track 3: Tagged English, but the text reads as Spanish'];
        yield 'embedded only sidecar' => ['skip', 'This run checks embedded subtitles only'];
        yield 'unreadable tracks' => ['tracks', 'Could not read the subtitle tracks'];
        yield 'extraction failure' => ['extract', 'Could not extract the subtitles'];
        yield 'unreadable sidecar' => ['sidecar', 'Could not read the subtitle file'];
    }

    #[DataProvider('reportPaths')]
    public function testEachResultCarriesItsReport(string $mode, string $summary): void
    {
        $tracks = $mode === 'empty' || $mode === 'skip' || $mode === 'sidecar' ? [] : [$this->track(3, 'eng', $mode === 'clean' ? self::english() : self::spanish())];
        $provider = null;
        $extractor = null;
        if ($mode === 'tracks') {
            $provider = self::createStub(SubtitleTrackProvider::class);
            $provider->method('getTrackCollection')->willReturn(Result::parsingFailure('/library/episode.mkv: tool could not read tracks'));
        }
        if ($mode === 'extract') {
            $extractor = self::createStub(SubtitleExtractorUsingMkvMerge::class);
            $extractor->method('extractSubtitles')->willReturn(Result::dependencyFailure('/library/episode.mkv: tool could not extract tracks'));
        }
        $path = $this->file(in_array($mode, ['skip', 'sidecar'], true) ? 'Movie.en.srt' : 'Movie.mkv');
        if ($mode === 'sidecar') {
            unlink($path);
            mkdir($path);
        }
        $task = $this->task(['subtitle_source' => $mode === 'skip' ? 'embedded' : 'both', 'backup_to_trash' => false], $tracks, mkvMergeExtractor: $extractor, trackProvider: $provider);
        if ($mode === 'dry') {
            (new \ReflectionProperty(\App\Tasks\Batch\Processors\AbstractBatchProcessor::class, 'runOptions'))
                ->setValue($task, \Tests\Support\RunOptionsFactory::with(['dry_run' => true]));
        }
        if (in_array($mode, ['tracks', 'extract', 'sidecar'], true)) {
            $result = $task->processItem(new TaskRunFile($path));
            self::assertTrue($result->isFailure());
            $report = FileReport::failure($result);
            self::assertSame($summary, $report->summary);
            self::assertStringNotContainsString($path, $report->summary);
            self::assertNotEmpty($report->details);
            self::assertStringContainsString($mode === 'sidecar' ? 'Movie.en.srt' : '/library/episode.mkv: tool could not', $report->details[0]->text);
            return;
        }
        $outcome = $this->runOne($task, $path);
        self::assertNotNull($outcome);
        self::assertSame(in_array($mode, ['skip', 'empty'], true) ? ItemResolution::Skipped : ItemResolution::Evaluated, $outcome->resolution);
        self::assertSame([false, in_array($mode, ['flagged', 'dry'], true), false], [$outcome->changed, $outcome->matched, $outcome->wouldChange]);
        self::assertSame($summary, $outcome->report?->summary);
        self::assertSame([], $outcome->report->details);
    }


    /** The tracks are checked all the same, and a clean answer says the files beside the video were not. */
    public function testAFolderThatCannotBeListedIsSaidAndItsTracksAreChecked(): void
    {
        $video = $this->workDir() . '/gone/Movie.mkv';
        $tracks = fn(string $text): array => [$this->track(2, 'eng', $text)];

        $clean = $this->runOne($this->task(tracks: $tracks(self::english())), $video);
        self::assertNotNull($clean);
        self::assertFalse($clean->matched);
        self::assertContains('The folder could not be listed, so no subtitle file was checked', array_column($clean->report->details ?? [], 'text'));
        self::assertNotContains('Could not read 1 subtitle', array_column($clean->report->details ?? [], 'text'));

        $flagged = $this->runOne($this->task(tracks: $tracks(self::spanish())), $video);
        self::assertTrue($flagged?->matched);
    }

    public function testAFolderThatCannotBeListedFailsAVideoWithNoTrackToCheck(): void
    {
        $outcome = $this->runOne($this->task(), $this->workDir() . '/gone/Movie.mkv');

        self::assertNotNull($outcome);
        self::assertTrue($outcome->isFailed());
        self::assertStringContainsString('The folder could not be listed', (string) $outcome->report?->summary);
    }

    private const string BLANK = 'The track is blank, so it has no language to check';

    /** An SRT of markup and spaces another tool made, which is as blank as Tabularr's own. */
    private const string OTHER_BLANK_SRT = "1\n00:00:01,000 --> 00:00:02,000\n<i> </i>\n\n2\n00:00:05,000 --> 00:00:06,000\n\u{200B}\n";

    /** @return list<string> */
    private static function lines(?ProcessOutcome $outcome): array
    {
        return array_map(static fn($detail): string => $detail->text, $outcome?->report->details ?? []);
    }

    /** @return iterable<string, array{string, string}> */
    public static function blankTracks(): iterable
    {
        yield "Tabularr's own blank SRT" => [BlankSubtitleFormat::Srt->contents(), 'srt'];
        yield "Tabularr's own blank ASS" => [BlankSubtitleFormat::Ass->contents(), 'ass'];
        yield "Tabularr's own blank WebVTT" => [BlankSubtitleFormat::Vtt->contents(), 'vtt'];
        yield 'an SRT of markup and spaces' => [self::OTHER_BLANK_SRT, 'srt'];
    }

    /** A video whose only subtitle is blank is a skip, never blocked, and the detection never runs on it. */
    #[DataProvider('blankTracks')]
    public function testAVideoWhoseOnlySubtitleIsBlankIsSkippedAsBlank(string $contents, string $extension): void
    {
        $outcome = $this->runOne($this->task(tracks: [$this->track(2, 'eng', $contents, $extension)]), $this->file('Movie.mkv'));

        self::assertNotFlagged($outcome);
        self::assertSame(ItemResolution::Skipped, $outcome?->resolution, 'A file whose only subtitle is blank is not counted under Skipped.');
        self::assertSame('The subtitle is blank, so it has no language to check', $outcome->report?->summary);
        self::assertSame([], self::lines($outcome));
    }

    public function testAVideoWhoseSubtitlesAreAllBlankSaysSoForEach(): void
    {
        $video = $this->file('Movie.mkv');
        $this->file('Movie.en.srt', self::OTHER_BLANK_SRT);
        $tracks = [$this->track(2, 'eng', BlankSubtitleFormat::Ass->contents(), 'ass'), $this->track(3, 'fre', BlankSubtitleFormat::Vtt->contents(), 'vtt')];

        $outcome = $this->runOne($this->task(['languages' => []], $tracks), $video);

        self::assertSame(ItemResolution::Skipped, $outcome?->resolution);
        self::assertSame('Every subtitle is blank, so none has a language to check', $outcome->report?->summary);
        self::assertSame(['Movie.en.srt: ' . self::BLANK, 'Track 2: ' . self::BLANK, 'Track 3: ' . self::BLANK], self::lines($outcome));
    }

    public function testABlankSubtitleFileOnItsOwnIsSkippedAsBlank(): void
    {
        $outcome = $this->runOne($this->task(), $this->file('Movie.en.srt', BlankSubtitleFormat::Srt->contents()));

        self::assertSame(ItemResolution::Skipped, $outcome?->resolution);
        self::assertSame('The subtitle is blank, so it has no language to check', $outcome->report?->summary);
        self::assertSame([], self::lines($outcome));
    }

    /** A blank subtitle beside one that matches leaves the answer the matching one gives, and is named below it. */
    public function testABlankSubtitleBesideAMatchingOneLeavesItsAnswerAndIsNamed(): void
    {
        $video = $this->file('Movie.mkv');
        $this->file('Movie.en.srt', self::OTHER_BLANK_SRT);
        $tracks = [$this->track(2, 'eng', self::english()), $this->track(3, 'eng', BlankSubtitleFormat::Srt->contents())];

        $outcome = $this->runOne($this->task(tracks: $tracks), $video);

        self::assertNotFlagged($outcome);
        self::assertSame(ItemResolution::Evaluated, $outcome?->resolution);
        self::assertSame("The subtitle's text matches its English tag", $outcome->report?->summary);
        self::assertSame(['Movie.en.srt: ' . self::BLANK, 'Track 3: ' . self::BLANK], self::lines($outcome));
    }

    public function testABlankSubtitleBesideAMislabeledOneLeavesItFlaggedAndIsNamed(): void
    {
        $tracks = [$this->track(2, 'eng', self::spanish()), $this->track(3, 'eng', BlankSubtitleFormat::Srt->contents())];

        $outcome = $this->runOne($this->task(tracks: $tracks), $this->file('Movie.mkv'));

        self::assertFlagged($outcome, 'Track 2: Tagged English, but the text reads as Spanish');
        self::assertSame(['Track 3: ' . self::BLANK], self::lines($outcome));
    }

    /** A blank subtitle beside one the check could not judge leaves that answer as it is, with a line of its own. */
    public function testABlankSubtitleBesideOneTheCheckCouldNotJudgeLeavesThatAnswer(): void
    {
        $tracks = [$this->track(2, 'fre', self::SHORT_TEXT), $this->track(3, 'eng', BlankSubtitleFormat::Srt->contents())];

        $outcome = $this->runOne($this->task(['languages' => []], $tracks), $this->file('Movie.mkv'));

        self::assertSame('The language of the text could not be told', $outcome?->report?->summary);
        self::assertSame(['Track 2: Tagged French, but the language of the text could not be told', 'Track 3: ' . self::BLANK], self::lines($outcome));
    }
}
