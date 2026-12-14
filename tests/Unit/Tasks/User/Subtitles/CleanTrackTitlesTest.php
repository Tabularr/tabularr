<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Subtitles;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use App\MediaProcessing\Pipeline\Processors\MkvPropEditProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\TrackEdit\TrackPropertyRecorder;
use App\Tasks\User\Convert\CleanTrackTitles;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\LiveFileQueryFactory;

/**
 * This task had no tests at all, which is how it went unnoticed that it had never once
 * done the thing it is named for. collectTypedTrackUpdates() opened with
 * `method_exists($track, 'getTitle')` against `final readonly` models that expose public
 * properties and no getters, so it skipped every track on every file and only the
 * container title was ever cleaned. While the SQL went on selecting files *by* their
 * dirty track titles and each run reported nothing to do.
 *
 * The keyword list was a private property with "Add more keywords as needed" beside it.
 */
#[AllowMockObjectsWithoutExpectations]
final class CleanTrackTitlesTest extends TestCase
{
    /** The keywords a test runs with when it names none, since the task's own list starts empty. */
    private const array RELEASE_TAGS = ['rsg', 'd-z0n3', '-lolhd', 'framestor', 'rsg release team', '[rsg]'];

    /** @var MkvPropEditProcessor&MockObject */
    private MkvPropEditProcessor $mkvPropEdit;

    /** @var FfmpegProcessor&MockObject */
    private FfmpegProcessor $ffmpeg;

    private TaskRunOptions $taskRunOptions;

    private TrackPropertyRecorder $recorder;

    /** @var list<array{uid: string, title: string}> */
    private array $trackTitlesSet = [];

    /** @var list<string> */
    private array $containerTitlesSet = [];

    /**
 * The update list handed to the ffmpeg (non-Matroska) path, captured verbatim.
 *
 * @var list<array<array-key, mixed>>
 */
    private array $ffmpegUpdates = [];

    protected function setUp(): void
    {
        $this->taskRunOptions = new TaskRunOptions();
        $recorder = self::createStub(TrackPropertyRecorder::class);
        $recorder->method('read')->willReturn(Result::successWithArray([]));
        $this->recorder = $recorder;

        $this->mkvPropEdit = $this->createMock(MkvPropEditProcessor::class);
        $this->mkvPropEdit->method('setTrackTitle')->willReturnCallback(
            function (string $uid, string $title): MkvPropEditProcessor {
                $this->trackTitlesSet[] = ['uid' => $uid, 'title' => $title];
                return $this->mkvPropEdit;
            },
        );
        $this->mkvPropEdit->method('setContainerTitle')->willReturnCallback(
            function (string $title): MkvPropEditProcessor {
                $this->containerTitlesSet[] = $title;
                return $this->mkvPropEdit;
            },
        );
        $this->mkvPropEdit->method('applyTrackProperties')->willReturn(Result::success());

        $this->ffmpeg = $this->createMock(FfmpegProcessor::class);
        $this->ffmpeg->method('updateTrackTitles')->willReturnCallback(
            function (TaskRunFile $taskRunFile, array $updates): Result {
                // array_values(): the mock hands back a bare `array`, and the property is
                // the list shape the assertions index into.
                $this->ffmpegUpdates = array_values(array_map(
                    static fn(mixed $u): array => is_array($u) ? $u : [],
                    $updates,
                ));
                return Result::success();
            },
        );
        $this->ffmpeg->method('finalize')->willReturn(Result::success());
    }

    /**
 * @param array<string, mixed> $options
 * @return Result<mixed>
 */
    private function clean(MediaInfoRecord $record, string $path, array $options = [], bool $dryRun = false): Result
    {
        $mediainfoService = self::createStub(MediaInfoService::class);
        $mediainfoService->method('getMediaInfoWithInMemoryFallback')
            ->willReturn(Result::successWithObject($record, 'ok'));

        $config = self::createStub(Config::class);
        $masterOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($masterOptions);
        $masterOptions->method('isDryRun')->willReturn($dryRun);
        $masterOptions->method('isIgnoreErrors')->willReturn(false);
        $masterOptions->method('getDelaySeconds')->willReturn(0);

        $this->taskRunOptions->initialize($options + ['keywords' => self::RELEASE_TAGS]);

        return $this->task($config, $mediainfoService)->processItem(new TaskRunFile($path));
    }

    /**
 * The task under test. Both collaborators are optional so the cleanup test. Which
 * never reaches processItem() and therefore needs neither run flags nor mediainfo.
 * Can build one with nothing primed.
 */
    private function task(?Config $config = null, ?MediaInfoService $mediainfoService = null): CleanTrackTitles
    {
        if ($config === null) {
            $config = self::createStub(Config::class);
            $config->method('runOptions')->willReturn(self::createStub(RunOptions::class));
        }

        return new CleanTrackTitles(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $mediainfoService ?? self::createStub(MediaInfoService::class),
            $this->ffmpeg,
            $this->mkvPropEdit,
            LiveFileQueryFactory::create(),
            $this->taskRunOptions,
            $this->recorder,
        );
    }

    private function dirtyVideoRecord(string $title = 'Some.Show.S01E01.1080p-RSG'): MediaInfoRecord
    {
        return new MediaInfoRecord(
            general: new MediaInfoGeneral(title: 'Clean Container Title'),
            videoTracks: [new MediaInfoVideo(uniqueId: '111', streamOrder: 0, title: $title)],
        );
    }

    // the bug: track titles were never collected

    /**
 * The headline. Reverting the `method_exists` guard makes this fail. Which is the
 * whole point, because for the life of the task it *did* fail, silently.
 */
    public function testADirtyVideoTrackTitleIsActuallyCleaned(): void
    {
        $result = $this->clean($this->dirtyVideoRecord(), '/library/Show/S01E01.mkv');

        self::assertTrue($result->isSuccess(), 'a file with a dirty track title must be changed');
        self::assertSame(
            [['uid' => '111', 'title' => 'Some.Show.S01E01.1080p']],
            $this->trackTitlesSet,
            'the -RSG suffix must be stripped and the trailing dash trimmed',
        );
    }

    public function testDirtyAudioAndSubtitleTrackTitlesAreCleanedToo(): void
    {
        $record = new MediaInfoRecord(
            audioTracks: [new MediaInfoAudio(uniqueId: '222', streamOrder: 1, title: 'RSG')],
            textTracks: [new MediaInfoText(uniqueId: '333', streamOrder: 2, title: 'D-Z0N3 HD SUB')],
        );

        self::assertTrue($this->clean($record, '/library/Show/S01E01.mkv')->isSuccess());

        self::assertSame(
            [['uid' => '222', 'title' => ''], ['uid' => '333', 'title' => 'HD SUB']],
            $this->trackTitlesSet,
            'a title that is nothing but a keyword cleans down to empty',
        );
    }

    /** The one thing that did work must keep working. */
    public function testTheContainerTitleIsCleanedWhenTheRunTurnsItOn(): void
    {
        $record = new MediaInfoRecord(
            general: new MediaInfoGeneral(title: 'Some.Movie.2019.1080p-framestor'),
        );

        self::assertTrue($this->clean($record, '/library/Movie/Movie.mkv', ['clean_container_title' => true])->isSuccess());

        self::assertSame(['Some.Movie.2019.1080p'], $this->containerTitlesSet);
    }

    public function testAFileWithNothingToCleanIsANoOp(): void
    {
        $record = new MediaInfoRecord(
            general: new MediaInfoGeneral(title: 'Perfectly Fine'),
            videoTracks: [new MediaInfoVideo(uniqueId: '111', streamOrder: 0, title: 'Also Fine')],
        );

        self::assertTrue($this->clean($record, '/library/Show/S01E01.mkv')->isSuccess());
        self::assertSame([], $this->trackTitlesSet);
    }

    // mkv edits in place, everything else rewrites

    /**
 * A title lives in the header. Rewriting a 600 MB file to change it. Which is what
 * the ffmpeg path does, stream-copy into a temp then install a new version. Is the
 * expensive way to do a job mkvpropedit does in place in milliseconds. Every file in
 * the real library that this task selects is an mkv.
 */
    public function testAnMkvIsEditedInPlaceAndNeverHandedToFfmpeg(): void
    {
        $this->ffmpeg->expects($this->never())->method('updateTrackTitles');
        $this->ffmpeg->expects($this->never())->method('finalize');
        // expects()->method() replaces setUp's stub, so the return value must come along.
        $this->mkvPropEdit->expects($this->once())->method('applyTrackProperties')
            ->willReturn(Result::success());

        self::assertTrue($this->clean($this->dirtyVideoRecord(), '/library/Show/S01E01.mkv')->isSuccess());
    }

    /** An in-place edit keeps no copy, so the old titles are read first and stored after. */
    public function testAnMkvEditReadsTheTitlesFirstAndRecordsThemAfter(): void
    {
        $before = ['segment' => ['title' => 'Some.Show-RSG']];
        $order = [];
        $recorder = $this->createMock(TrackPropertyRecorder::class);
        $recorder->expects(self::once())->method('read')->with('/library/Show/S01E01.mkv')
            ->willReturnCallback(static function () use ($before, &$order): Result {
                $order[] = 'read';
                return Result::successWithArray($before);
            });
        $recorder->expects(self::once())->method('recordEdit')->with(self::isInstanceOf(TaskRunFile::class), $before)
            ->willReturnCallback(static function () use (&$order): void {
                $order[] = 'record';
            });
        $this->mkvPropEdit->expects($this->once())->method('applyTrackProperties')
            ->willReturnCallback(static function () use (&$order): Result {
                $order[] = 'apply';
                return Result::success();
            });
        $this->recorder = $recorder;

        self::assertTrue($this->clean($this->dirtyVideoRecord(), '/library/Show/S01E01.mkv')->isSuccess());
        self::assertSame(['read', 'apply', 'record'], $order);
    }

    public function testAnMkvThatCannotBeReadIsNotEdited(): void
    {
        $recorder = self::createStub(TrackPropertyRecorder::class);
        $recorder->method('read')->willReturn(Result::commandFailure('mkvmerge said no'));
        $this->recorder = $recorder;
        $this->mkvPropEdit->expects($this->never())->method('applyTrackProperties');

        $result = $this->clean($this->dirtyVideoRecord(), '/library/Show/S01E01.mkv');

        self::assertTrue($result->isFailure());
        self::assertSame('Could not read the track titles before the edit', $result->getMessage());
    }

    public function testADryRunReadsAndRecordsNothing(): void
    {
        $recorder = $this->createMock(TrackPropertyRecorder::class);
        $recorder->expects(self::never())->method('read');
        $recorder->expects(self::never())->method('recordEdit');
        $this->recorder = $recorder;

        self::assertTrue($this->clean($this->dirtyVideoRecord(), '/library/Show/S01E01.mkv', [], true)->isSuccess());
    }

    /** mkvpropedit is Matroska-only, so the other containers still take the long road. */
    public function testANonMkvStillGoesThroughFfmpeg(): void
    {
        $this->mkvPropEdit->expects($this->never())->method('applyTrackProperties');
        $this->ffmpeg->expects($this->once())->method('updateTrackTitles')
            ->willReturn(Result::success());
        $this->ffmpeg->expects($this->once())->method('finalize')
            ->willReturn(Result::success());

        self::assertTrue($this->clean($this->dirtyVideoRecord(), '/library/Show/S01E01.mp4')->isSuccess());
    }

    public function testTheInPlacePathAddressesTracksByUidNotIndex(): void
    {
        $record = new MediaInfoRecord(
            // streamOrder 0 but UID 987. If the task used the index these would differ.
            videoTracks: [new MediaInfoVideo(uniqueId: '987', streamOrder: 0, title: 'x-lolhd')],
        );

        self::assertTrue($this->clean($record, '/library/Show/S01E01.mkv')->isSuccess());

        self::assertSame([['uid' => '987', 'title' => 'x']], $this->trackTitlesSet);
    }

    /**
 * Without a UID there is nothing for mkvpropedit to address. Better to say so than
 * to edit the wrong track or claim success.
 */
    public function testATrackWithNoUidIsReportedRatherThanSilentlySkipped(): void
    {
        $record = new MediaInfoRecord(
            videoTracks: [new MediaInfoVideo(uniqueId: null, streamOrder: 0, title: 'x-RSG')],
        );

        $result = $this->clean($record, '/library/Show/S01E01.mkv');

        self::assertTrue($result->isFailure(), 'nothing could be edited, so this is not a success');
        self::assertSame([], $this->trackTitlesSet);
    }

    // keywords

    public function testTheKeywordsOptionStripsSomethingTheDefaultLeavesAlone(): void
    {
        self::assertTrue($this->clean(
            $this->dirtyVideoRecord('Some.Show.S01E01.1080p-NTb'),
            '/library/Show/S01E01.mkv',
            ['keywords' => ['-ntb']],
        )->isSuccess());

        self::assertSame([['uid' => '111', 'title' => 'Some.Show.S01E01.1080p']], $this->trackTitlesSet);
    }

    public function testTheKeywordsOptionReplacesTheDefaultRatherThanAddingToIt(): void
    {
        // 'RSG' is in the shipped default but not in this run's list.
        $result = $this->clean(
            $this->dirtyVideoRecord('Some.Show.S01E01.1080p-RSG'),
            '/library/Show/S01E01.mkv',
            ['keywords' => ['framestor']],
        );

        self::assertTrue($result->isSuccess(), 'RSG must survive a run that did not ask for it');
        self::assertInstanceOf(ProcessOutcome::class, $result->getValue());
        self::assertFalse($result->getValue()->changed);
        self::assertFalse($result->getValue()->wouldChange);
        self::assertSame([], $this->trackTitlesSet);
    }

    /** Matching is case-insensitive, so the option does not have to guess the casing. */
    public function testKeywordMatchingIgnoresCase(): void
    {
        self::assertTrue($this->clean(
            $this->dirtyVideoRecord('Some.Show-FrAmEsToR'),
            '/library/Show/S01E01.mkv',
            ['keywords' => ['FRAMESTOR']],
        )->isSuccess());

        self::assertSame([['uid' => '111', 'title' => 'Some.Show']], $this->trackTitlesSet);
    }

    // dry run

    public function testADryRunReportsWithoutEditingAnything(): void
    {
        $this->mkvPropEdit->expects($this->never())->method('applyTrackProperties');
        $this->ffmpeg->expects($this->never())->method('updateTrackTitles');

        $result = $this->clean($this->dirtyVideoRecord(), '/library/Show/S01E01.mkv', [], dryRun: true);

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->wouldChange);
        self::assertSame('Would clean 1 track title', $outcome->report?->summary);
    }

    /**
     * A track whose whole title is the word becomes a track with no title, and the report names
     * the title it had as well as the title it has, so the task monitor says what was cleaned
     * rather than "Audio: no title".
     */
    public function testTheReportNamesTheTitleItCleanedAndWhatItBecame(): void
    {
        $record = new MediaInfoRecord(
            general: new MediaInfoGeneral(title: ''),
            audioTracks: [new MediaInfoAudio(uniqueId: '222', streamOrder: 1, title: 'Hindi')],
            textTracks: [new MediaInfoText(uniqueId: '333', streamOrder: 2, title: 'English Dialogue')],
        );

        foreach ([true, false] as $dryRun) {
            $outcome = $this->clean($record, '/library/Show/S01E01.mkv', ['keywords' => ['hindi', 'dialogue']], dryRun: $dryRun)->getValue();
            self::assertInstanceOf(ProcessOutcome::class, $outcome);
            $tags = array_column($outcome->report?->details[0]->items ?? [], 'text');
            self::assertSame(['Audio: Hindi → no title', 'Text: English Dialogue → English'], $tags, $dryRun ? 'dry run' : 'real run');
        }
    }

    // run-option wiring

    /**
 * The dry-run test above proves the task stops early when asked to. It cannot prove
 * the opposite direction: that a REAL run hands the processor the run options. Both
 * processors are long-lived container singletons, so a missing setIsDryRun() does
 * not default to "off". It leaves whatever the previous item set. Deleting any of
 * these four lines left all 60 tests green until this test existed.
 */
    public function testARealRunHandsTheRunOptionsToMkvPropEdit(): void
    {
        $this->mkvPropEdit->expects($this->once())->method('setIsDryRun')->with(false);
        $this->mkvPropEdit->expects($this->once())->method('setIsIgnoreErrors')->with(false);
        // Finalize is the task's own decision, not a run option, and it is TRUE. See
        // testTheInPlacePathFinalizesSoTheEditIsRecorded() for what false costs.
        $this->mkvPropEdit->expects($this->once())->method('setFinalize')->with(true);
        $this->mkvPropEdit->expects($this->once())->method('clearTrackArguments');

        self::assertTrue($this->clean($this->dirtyVideoRecord(), '/library/Show/S01E01.mkv')->isSuccess());
    }

    /**
 * The in-place path finalizes, because finalizing is what records the edit.
 *
 * `MkvPropEditProcessor::finalize()` is {@see \App\MediaProcessing\Pipeline\Services\FileInstaller::renameInPlace()}: the
 * version-tag bump when renaming is on, and the file transition either way. With
 * `setFinalize(false)` mkvpropedit rewrote the header and nothing was recorded, so
 * the item reported `changed` while declaring no replacement, no output and no
 * metadata change. And {@see \App\Tasks\Batch\Processors\OutputFileReconciler} errors exactly that shape. Every
 * mkv the task successfully cleaned was therefore counted as a failed file, and the
 * run ended `completed_with_errors`. Measured in the lab on 0.1.0.2954-beta, round
 * five's cell 30.
 */
    public function testTheInPlacePathFinalizesSoTheEditIsRecorded(): void
    {
        $this->mkvPropEdit->expects($this->once())->method('setFinalize')->with(true);

        self::assertTrue($this->clean($this->dirtyVideoRecord(), '/library/Show/S01E01.mkv')->isSuccess());
    }

    /** The same wiring on the non-Matroska path, which goes through ffmpeg instead. */
    public function testARealRunHandsTheRunOptionsToFfmpeg(): void
    {
        $this->ffmpeg->expects($this->once())->method('setIsDryRun')->with(false);
        $this->ffmpeg->expects($this->once())->method('setIsIgnoreErrors')->with(false);
        // An mp4 must come back an mp4. Without this the processor is free to remux.
        $this->ffmpeg->expects($this->once())->method('setPreserveContainer')->with(true);
        $this->ffmpeg->expects($this->once())->method('setFinalize')->with(false);

        self::assertTrue($this->clean($this->dirtyVideoRecord(), '/library/Show/S01E01.mp4')->isSuccess());
    }

    // one file, many dirty titles

    /**
 * Round 2 of the mutation pass found the whole `foreach` in applyWithMkvPropEdit()
 * unheld past its first iteration: every test fed the task exactly one *kind* of
 * update, so turning `continue` into `break`. Or `$queued++` into `$queued--`.
 * Changed nothing any test asked about. A real release-group tag is in the container
 * title AND in each track title, which is the case that catches all three.
 */
    public function testAContainerTitleAndATrackTitleAreBothCleanedInOneFile(): void
    {
        $record = new MediaInfoRecord(
            general: new MediaInfoGeneral(title: 'Some.Movie.2019-RSG'),
            videoTracks: [new MediaInfoVideo(uniqueId: '111', streamOrder: 0, title: 'Some.Movie.2019-RSG')],
        );

        self::assertTrue($this->clean($record, '/library/Movie/Movie.mkv', ['clean_container_title' => true])->isSuccess());

        self::assertSame(['Some.Movie.2019'], $this->containerTitlesSet, 'the container title must be queued');
        self::assertSame(
            [['uid' => '111', 'title' => 'Some.Movie.2019']],
            $this->trackTitlesSet,
            'the container edit must not end the loop before the track edits',
        );
    }

    /**
 * A track with no UID is skipped with a warning. But only that track. Breaking out
 * of the loop instead would leave every track behind it dirty while the run still
 * reported success, which is worse than the thing the warning exists to report.
 */
    public function testATrackWithNoUidDoesNotAbandonTheTracksBehindIt(): void
    {
        $record = new MediaInfoRecord(
            videoTracks: [
                new MediaInfoVideo(uniqueId: null, streamOrder: 0, title: 'first-RSG'),
                new MediaInfoVideo(uniqueId: '222', streamOrder: 1, title: 'second-RSG'),
            ],
        );

        self::assertTrue($this->clean($record, '/library/Show/S01E01.mkv')->isSuccess());

        self::assertSame([['uid' => '222', 'title' => 'second']], $this->trackTitlesSet);
    }

    /**
 * The same shape one level up, in collection: a track whose title is already clean is
 * skipped, and skipping it must not end the scan of the tracks behind it.
 */
    public function testAnAlreadyCleanTrackDoesNotAbandonTheDirtyOnesBehindIt(): void
    {
        $record = new MediaInfoRecord(
            videoTracks: [
                new MediaInfoVideo(uniqueId: '111', streamOrder: 0, title: 'Perfectly Fine'),
                new MediaInfoVideo(uniqueId: '222', streamOrder: 1, title: 'second-RSG'),
            ],
        );

        self::assertTrue($this->clean($record, '/library/Show/S01E01.mkv')->isSuccess());

        self::assertSame([['uid' => '222', 'title' => 'second']], $this->trackTitlesSet);
    }

    /** Every dirty track of one type is collected, not just the first one found. */
    public function testEveryDirtyTrackOfTheSameTypeIsCleanedNotJustTheFirst(): void
    {
        $record = new MediaInfoRecord(
            videoTracks: [
                new MediaInfoVideo(uniqueId: '111', streamOrder: 0, title: 'first-RSG'),
                new MediaInfoVideo(uniqueId: '222', streamOrder: 1, title: 'second-RSG'),
            ],
        );

        self::assertTrue($this->clean($record, '/library/Show/S01E01.mkv')->isSuccess());

        self::assertSame(
            [['uid' => '111', 'title' => 'first'], ['uid' => '222', 'title' => 'second']],
            $this->trackTitlesSet,
        );
    }

    // the stream index

    /**
 * `^\d+$` is anchored at BOTH ends, and the leading anchor is the load-bearing one:
 * a negative StreamOrder is not an index, and without the caret `-1` would pass the
 * guard and then cast to the negative index `-1`. An ffmpeg `-metadata:s:v:-1`.
 */
    public function testANegativeStreamOrderIsRejectedRatherThanCastToANegativeIndex(): void
    {
        $record = new MediaInfoRecord(
            videoTracks: [new MediaInfoVideo(uniqueId: '111', streamOrder: -1, title: 'x-RSG')],
        );

        self::assertTrue($this->clean($record, '/library/Show/S01E01.mkv')->isSuccess());
        self::assertSame([], $this->trackTitlesSet);
    }

    /** Rejecting one unusable stream order must not abandon the tracks behind it either. */
    public function testAnUnusableStreamOrderDoesNotAbandonTheTracksBehindIt(): void
    {
        $record = new MediaInfoRecord(
            videoTracks: [
                new MediaInfoVideo(uniqueId: '111', streamOrder: -1, title: 'first-RSG'),
                new MediaInfoVideo(uniqueId: '222', streamOrder: 1, title: 'second-RSG'),
            ],
        );

        self::assertTrue($this->clean($record, '/library/Show/S01E01.mkv')->isSuccess());

        self::assertSame([['uid' => '222', 'title' => 'second']], $this->trackTitlesSet);
    }

    /** mediainfo omits StreamOrder for some containers; that is not index 0. */
    public function testAMissingStreamOrderIsRejectedRatherThanTreatedAsZero(): void
    {
        $record = new MediaInfoRecord(
            videoTracks: [new MediaInfoVideo(uniqueId: '111', streamOrder: null, title: 'x-RSG')],
        );

        self::assertTrue($this->clean($record, '/library/Show/S01E01.mkv')->isSuccess());
        self::assertSame([], $this->trackTitlesSet);
    }

    /**
 * The ffmpeg path builds `-metadata:s:v:<index>` from this value, so it must reach the
 * processor as an INT. The array shape says so, and a string would only be caught by
 * whatever re-casts it downstream.
 */
    public function testTheFfmpegPathIsHandedAnIntegerStreamIndex(): void
    {
        self::assertTrue($this->clean($this->dirtyVideoRecord(), '/library/Show/S01E01.mp4')->isSuccess());

        self::assertCount(1, $this->ffmpegUpdates);
        self::assertSame(0, $this->ffmpegUpdates[0]['streamIndex'] ?? null);
        self::assertSame('v', $this->ffmpegUpdates[0]['streamType'] ?? null);
    }

    // what "clean" leaves behind

    /**
 * Three trims in a row look redundant and are not: the dash strip only sees the ends
 * of the string, so the whitespace has to come off FIRST or a leading `- ` survives
 * the strip and ships as the new title.
 */
    public function testAKeywordAtTheFrontLeavesNoDanglingDash(): void
    {
        self::assertTrue($this->clean(
            $this->dirtyVideoRecord('RSG - Some.Show.S01E01'),
            '/library/Show/S01E01.mkv',
        )->isSuccess());

        self::assertSame([['uid' => '111', 'title' => 'Some.Show.S01E01']], $this->trackTitlesSet);
    }

    /** `[rsg]` comes out whole, because the longer keywords go first. */
    public function testABracketedTagComesOutWhole(): void
    {
        self::assertTrue($this->clean(
            $this->dirtyVideoRecord('English [RSG]'),
            '/library/Show/S01E01.mkv',
        )->isSuccess());

        self::assertSame([['uid' => '111', 'title' => 'English']], $this->trackTitlesSet);
    }

    /** `rsg release team` is tried before `rsg` can leave "Release Team" behind. */
    public function testTheLongerKeywordIsRemovedBeforeTheShorterOne(): void
    {
        self::assertTrue($this->clean(
            $this->dirtyVideoRecord('English - RSG Release Team'),
            '/library/Show/S01E01.mkv',
        )->isSuccess());

        self::assertSame([['uid' => '111', 'title' => 'English']], $this->trackTitlesSet);
    }

    /** Brackets a removal empties go, and the spaces around them close up. */
    public function testEmptiedBracketsInsideATitleGoAndTheSpacesCloseUp(): void
    {
        self::assertTrue($this->clean(
            $this->dirtyVideoRecord('English (RSG) SDH'),
            '/library/Show/S01E01.mkv',
            ['keywords' => ['RSG']],
        )->isSuccess());

        self::assertSame([['uid' => '111', 'title' => 'English SDH']], $this->trackTitlesSet);
    }

    /** And the last trim is what removes the space the dash strip uncovers at the end. */
    public function testAKeywordAtTheEndLeavesNoTrailingSpace(): void
    {
        self::assertTrue($this->clean(
            $this->dirtyVideoRecord('Some.Show.S01E01 - RSG'),
            '/library/Show/S01E01.mkv',
        )->isSuccess());

        self::assertSame([['uid' => '111', 'title' => 'Some.Show.S01E01']], $this->trackTitlesSet);
    }

    /**
 * The per-item cleanup must hand the shared processor back in the state it found
 * it. `preserveContainer` false means "write Matroska", and FfmpegProcessor is a
 * container singleton one worker reuses for every job it drains. So a cleanup that
 * left it false made the NEXT task's finalize() install an mp4 as an mkv. Nothing
 * in this task ever wants false; true is the processor's own default.
 */
    public function testCleanupRestoresTheProcessorsContainerDefaultForTheNextTask(): void
    {
        $this->ffmpeg->expects($this->once())->method('setPreserveContainer')->with(true);
        $this->ffmpeg->expects($this->once())->method('cleanup');
        $this->mkvPropEdit->expects($this->once())->method('clearTrackArguments');

        $this->task()->processItemCleanup(new TaskRunFile('/library/Show/S01E01.mkv'));
    }

    /**
 * The Matroska check lowercases the extension before comparing. Without that, a
 * file named `.MKV`. Which Windows hands over verbatim. Silently takes the ffmpeg
 * remux path instead of the in-place mkvpropedit one.
 */
    public function testUppercaseMkvStillTakesTheMkvPropEditPath(): void
    {
        // Re-states the return value: setting an expectation replaces setUp's stub.
        $this->mkvPropEdit->expects($this->once())->method('applyTrackProperties')
            ->willReturn(Result::success());
        $this->ffmpeg->expects($this->never())->method('updateTrackTitles');

        self::assertTrue($this->clean($this->dirtyVideoRecord(), '/library/Show/S01E01.MKV')->isSuccess());
    }

    // clean_*_titles

    private function everyTypeDirty(): MediaInfoRecord
    {
        return new MediaInfoRecord(
            general: new MediaInfoGeneral(title: 'Movie-RSG'),
            videoTracks: [new MediaInfoVideo(uniqueId: '111', streamOrder: 0, title: 'Video-RSG')],
            audioTracks: [new MediaInfoAudio(uniqueId: '222', streamOrder: 1, title: 'Audio-RSG')],
            textTracks: [new MediaInfoText(uniqueId: '333', streamOrder: 2, title: 'Text-RSG')],
        );
    }

    /** The file's own title is not a track title, so the defaults clean every track title and leave it. */
    public function testEveryTrackTitleIsCleanedByDefaultAndTheContainerTitleIsNot(): void
    {
        self::assertTrue($this->clean($this->everyTypeDirty(), '/library/Movie.mkv')->isSuccess());

        self::assertSame([], $this->containerTitlesSet);
        self::assertSame(['111', '222', '333'], array_column($this->trackTitlesSet, 'uid'));
    }

    public function testATitleTypeTurnedOffIsLeftAlone(): void
    {
        $options = ['clean_container_title' => false, 'clean_audio_titles' => false];
        self::assertTrue($this->clean($this->everyTypeDirty(), '/library/Movie.mkv', $options)->isSuccess());

        self::assertSame([], $this->containerTitlesSet);
        self::assertSame(['111', '333'], array_column($this->trackTitlesSet, 'uid'));
    }

    /** The list starts empty, so a run that names no keyword finds no file and cleans no title. */
    public function testARunWithNoKeywordCleansNothing(): void
    {
        self::assertSame([], CleanTrackTitles::DEFAULT_KEYWORDS);

        $this->taskRunOptions->initialize([]);
        self::assertStringNotContainsString('LIKE', (string) $this->task()->getSearchQuery()?->sql, 'no keyword matches no file');

        self::assertTrue($this->clean($this->dirtyVideoRecord('English [RSG]'), '/library/Show/S01E01.mkv', ['keywords' => []])->isSuccess());
        self::assertSame([], $this->trackTitlesSet);
    }

    public function testEveryTitleTypeOffIsANoOp(): void
    {
        $off = ['clean_container_title' => false, 'clean_video_titles' => false, 'clean_audio_titles' => false, 'clean_subtitle_titles' => false];

        self::assertTrue($this->clean($this->everyTypeDirty(), '/library/Movie.mkv', $off)->isSuccess());
    }

    public function testTheCandidateQueryReadsOnlyTheTitleTypesTurnedOn(): void
    {
        $this->taskRunOptions->initialize(['clean_container_title' => false, 'clean_video_titles' => false]);
        $sql = (string) $this->task()->getSearchQuery()?->sql;
        self::assertStringNotContainsString('(mg.title IS NOT NULL', $sql);
        self::assertStringNotContainsString('(mv.title IS NOT NULL', $sql);
        self::assertStringContainsString('(ma.title IS NOT NULL', $sql);

        $this->taskRunOptions->initialize(['clean_container_title' => false, 'clean_video_titles' => false, 'clean_audio_titles' => false, 'clean_subtitle_titles' => false]);
        self::assertStringContainsString('(1=0)', (string) $this->task()->getSearchQuery()?->sql, 'nothing to clean matches no file');
    }
    /** Candidate selection binds each keyword and excludes clean, deleted, and disabled title types. */
    public function testCandidateQuerySelectsOnlyLiveFilesWithEnabledDirtyTitles(): void
    {
        $this->taskRunOptions->initialize(['keywords' => ['RSG'], 'clean_container_title' => false, 'clean_video_titles' => false, 'clean_subtitle_titles' => false]);
        $database = new \SQLite3(':memory:');
        self::assertTrue($database->exec("CREATE TABLE media_files (id INTEGER, file_path TEXT, deleted_at TEXT)"));
        foreach (['general', 'video', 'audio', 'text'] as $type) {
            self::assertTrue($database->exec('CREATE TABLE mediainfo_' . $type . '_tracks (media_file_id INTEGER, title TEXT)'));
        }
        self::assertTrue($database->exec("INSERT INTO media_files VALUES (1, 'dirty.mkv', NULL), (2, 'clean.mkv', NULL), (3, 'deleted.mkv', 'today'), (4, 'disabled.mkv', NULL)"));
        self::assertTrue($database->exec("INSERT INTO mediainfo_audio_tracks VALUES (1, 'Audio-RSG'), (2, 'Commentary'), (3, 'Audio-RSG')"));
        self::assertTrue($database->exec("INSERT INTO mediainfo_video_tracks VALUES (4, 'Video-RSG')"));
        $query = $this->task()->getSearchQuery();
        self::assertNotNull($query);
        self::assertNotEmpty($query->bindings);
        $statement = $database->prepare($query->sql);
        self::assertNotFalse($statement);
        foreach ($query->bindings as $name => [$value, $type]) {
            self::assertTrue($statement->bindValue($name, $value, $type));
        }
        $result = $statement->execute();
        self::assertNotFalse($result);
        self::assertSame(['file_path' => 'dirty.mkv'], $result->fetchArray(SQLITE3_ASSOC));
        self::assertFalse($result->fetchArray(SQLITE3_ASSOC));
        $database->close();
    }


    /** @return iterable<string, array{string, string, bool, bool, bool, list<array{string, FileReportTagTone}>}> */
    public static function reportPaths(): iterable
    {
        yield 'unchanged' => ['clean', 'No track title to clean', false, false, false, []];
        yield 'mkv changed' => ['mkv', 'Cleaned 1 track title', true, false, false, [['Cleaned', FileReportTagTone::Changed]]];
        yield 'mp4 changed' => ['mp4', 'Cleaned 1 track title', true, false, false, [['Cleaned', FileReportTagTone::Changed]]];
        yield 'missing UID' => ['missing-uid', 'Could not write the track titles', false, false, true, []];
        yield 'partial edit' => ['partial', 'Cleaned 1 track title', true, false, false, [['Cleaned', FileReportTagTone::Changed], ['No track UID', FileReportTagTone::Kept]]];
        yield 'dry' => ['dry', 'Would clean 1 track title', false, true, false, [['Would clean', FileReportTagTone::Changed]]];
        yield 'media' => ['media', 'Could not read the MediaInfo', false, false, true, []];
        yield 'mkv write' => ['mkv-fail', 'Could not write the track titles', false, false, true, []];
        yield 'mp4 write' => ['mp4-fail', 'Could not write the track titles', false, false, true, []];
        yield 'finalize' => ['finalize', 'Could not install the edited file', false, false, true, []];
    }

    /** @param list<array{string, FileReportTagTone}> $tags */
    #[\PHPUnit\Framework\Attributes\DataProvider('reportPaths')]
    public function testEachResultCarriesItsReport(string $path, string $summary, bool $changed, bool $dry, bool $failure, array $tags): void
    {
        if ($path === 'mkv-fail') {
            $this->mkvPropEdit = $this->createMock(MkvPropEditProcessor::class);
            $this->mkvPropEdit->method('applyTrackProperties')->willReturn(Result::commandFailure('/private/input tool detail'));
        }
        if (in_array($path, ['mp4-fail', 'finalize'], true)) {
            $this->ffmpeg = $this->createMock(FfmpegProcessor::class);
            $this->ffmpeg->method('updateTrackTitles')->willReturn($path === 'mp4-fail' ? Result::commandFailure('/private/input tool detail') : Result::success());
            $this->ffmpeg->method('finalize')->willReturn(Result::fileSystemFailure('/private/input tool detail'));
        }
        if ($path === 'media') {
            $service = self::createStub(MediaInfoService::class);
            $service->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::commandFailure('/private/input tool detail'));
            $result = $this->task(mediainfoService: $service)->processItem(new TaskRunFile('/private/input.mkv'));
        } else {
            $result = $this->clean(
                match ($path) {
                    'clean' => new MediaInfoRecord(),
                    'missing-uid' => new MediaInfoRecord(videoTracks: [new MediaInfoVideo(streamOrder: 0, title: 'First-RSG')]),
                    'partial' => new MediaInfoRecord(videoTracks: [new MediaInfoVideo(streamOrder: 0, title: 'First-RSG'), new MediaInfoVideo(streamOrder: 1, uniqueId: '222', title: 'Second-RSG')]),
                    default => $this->dirtyVideoRecord(),
                },
                '/private/input.' . (in_array($path, ['mp4', 'mp4-fail', 'finalize'], true) ? 'mp4' : 'mkv'),
                dryRun: $dry,
            );
        }

        if ($failure) {
            self::assertTrue($result->isFailure());
            $report = FileReport::failure($result);
            self::assertSame($summary, $report->summary);
            self::assertStringNotContainsString('/private/', $report->summary);
            self::assertStringNotContainsString('tool detail', $report->summary);
            self::assertStringNotContainsString($summary, $report->details[0]->text, 'The cause appears once.');
            self::assertStringContainsString($path === 'missing-uid' ? 'No track titles could be addressed' : 'tool detail', $report->details[0]->text);
            return;
        }
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame(ItemResolution::Evaluated, $outcome->resolution);
        self::assertSame($changed, $outcome->changed);
        self::assertSame($dry, $outcome->wouldChange);
        self::assertFalse($outcome->matched);
        self::assertNotNull($outcome->report);
        self::assertSame($summary, $outcome->report->summary);
        $actual = [];
        foreach ($outcome->report->details as $detail) {
            if ($detail->kind === 'tags') {
                $actual[] = [$detail->label, $detail->tone];
                self::assertNotEmpty($detail->items);
            }
        }
        self::assertSame($tags, $actual);
    }

}
