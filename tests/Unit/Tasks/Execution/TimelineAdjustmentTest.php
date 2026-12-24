<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Core\Files\UnreachableRootGuard;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Execution\History\TaskFileHistoryRepository;
use App\Tasks\Execution\StagedRerun;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TimelineAdjustment;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\Staging\StagedOutput;
use App\Tasks\Staging\StagedOutputRepository;
use App\Tasks\User\Convert\ConvertToMkv;
use App\Tasks\User\Manage\JoinVideoParts;
use App\Tasks\User\Manage\SplitMultiEpisodeFile;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Tasks\TaskKeys;

/**
 * Adjust Cuts and Choose Where to Cut open on the timeline the split's report carries, with the
 * cuts it used and every place it found in each cut's window, and Apply runs the split with a plan
 * of the person's cuts in milliseconds, under the Finished Output the person chose beside Apply.
 */
final class TimelineAdjustmentTest extends TestCase
{
    use AssertsResults;

    private const array TIMELINE = [
        'kind' => 'timeline', 'duration' => 2700.0, 'cuts' => [1350.2], 'expected' => [1350.0],
        'windows' => [[1215.0, 1485.0]], 'blacks' => [[1300.0, 1301.5], [1350.0, 1350.4]], 'chapters' => [1320.0],
        'faint' => [[1400.0, 1400.1]], 'scenes' => [1410.5],
        'season' => 1, 'parts' => [1, 2], 'episodes' => [['number' => 1, 'title' => 'Pilot'], ['number' => 2, 'title' => 'Second'], ['number' => 3, 'title' => '']],
    ];

    /** @var list<array<string, mixed>> */
    private array $launches = [];

    /** @var list<array{array<mixed>, array<mixed>, array<mixed>}> The staged IDs, options, and plan of each rerun, as StagedRerun received them. */
    private array $reruns = [];

    public function testAStagedSplitOpensOnItsCutsWithEveryPlaceFound(): void
    {
        $dialog = self::assertSucceeded($this->adjustment($this->stagedRow(self::TIMELINE))->forStaged(4));

        self::assertSame('Adjust Cuts', $dialog['title']);
        self::assertSame([1350.2], $dialog['cuts']);
        self::assertSame([[1300.0, 1301.5], [1350.0, 1350.4]], $dialog['blacks']);
        self::assertSame([1320.0], $dialog['chapters']);
        self::assertSame([[1400.0, 1400.1]], $dialog['faint']);
        self::assertSame([1410.5], $dialog['scenes']);
        self::assertSame([1, 2], $dialog['parts']);
        self::assertIsArray($dialog['episodes']);
        self::assertCount(3, $dialog['episodes']);
        self::assertTrue($dialog['adds']);
        self::assertTrue($dialog['keyframes']);
        self::assertSame(['file_id' => 40, 'staged_id' => 4, 'index' => null, 'ext' => 'mkv'], $dialog['play']);
    }

    public function testARowStagedWithoutATimelineSaysSo(): void
    {
        $result = $this->adjustment($this->stagedRow([]))->forStaged(4);

        self::assertTrue($result->isFailure());
        self::assertStringStartsWith('This output was staged before Split Multi-Episode Files kept its timeline', $result->getMessage());
    }

    public function testApplyRunsTheSplitAgainWithThePersonsCutsAndChoice(): void
    {
        self::assertSucceeded($this->adjustment($this->stagedRow(self::TIMELINE))->applyStaged(4, [1300500, 2000000], [1, 2, 3], TimelineAdjustment::THEN_INSTALL));

        [$ids, $options, $plan] = $this->reruns[0];
        self::assertSame([4], $ids);
        self::assertSame(['finished_output' => 'install'], $options);
        self::assertSame([1300500, 2000000], self::at($plan, 'entries', 0, 'cuts_ms'));
        self::assertSame([1, 2, 3], self::at($plan, 'entries', 0, 'episodes'));
        self::assertSame(40, self::at($plan, 'entries', 0, 'media_file_id'));
        self::assertSame([[1300.0, 1301.5], [1350.0, 1350.4]], self::at($plan, 'entries', 0, 'hints', 'blacks'));
        self::assertSame([[1400.0, 1400.1]], self::at($plan, 'entries', 0, 'hints', 'faint'));
        self::assertSame([1410.5], self::at($plan, 'entries', 0, 'hints', 'scenes'));
    }

    public function testWaitIsTheChoiceUnlessInstallIsChosen(): void
    {
        $adjustment = $this->adjustment($this->stagedRow(self::TIMELINE));
        self::assertSucceeded($adjustment->applyStaged(4, [1300500], [1, 2], TimelineAdjustment::THEN_WAIT));
        self::assertSucceeded($adjustment->applyStaged(4, [1300500], [1, 2], 'anything'));

        self::assertSame('always-wait', $this->reruns[0][1]['finished_output']);
        self::assertSame('always-wait', $this->reruns[1][1]['finished_output']);
    }

    public function testASkippedFileOpensOnTheCutsTheRunExpected(): void
    {
        $dialog = self::assertSucceeded($this->adjustment(null, self::TIMELINE + ['label' => 'Choose Where to Cut'])->forSkipped(9, 40));

        self::assertSame('Choose Where to Cut', $dialog['title']);
        self::assertSame('skipped', $dialog['source']);
        self::assertSame([1350.2], $dialog['cuts']);
    }

    /**
     * The file menu names no run, so it opens the split that waits in Staged Files for the file
     * when there is one, and the latest run that left a timeline when there is none. The row of an
     * earlier run that skipped the file opens the waiting split too, because Apply must replace it.
     */
    public function testAFileWhoseSplitWaitsOpensThatSplit(): void
    {
        $staged = self::assertSucceeded($this->adjustment($this->stagedRow(self::TIMELINE), self::TIMELINE + ['label' => 'Choose Where to Cut'], waiting: true)->forSkipped(0, 40));
        $fromRow = self::assertSucceeded($this->adjustment($this->stagedRow(self::TIMELINE), self::TIMELINE + ['label' => 'Choose Where to Cut'], waiting: true)->forSkipped(9, 40));
        $skipped = self::assertSucceeded($this->adjustment(null, self::TIMELINE + ['label' => 'Choose Where to Cut'])->forSkipped(0, 40));

        self::assertSame(['staged', 4, 'Adjust Cuts'], [$staged['source'], $staged['staged_id'], $staged['title']]);
        self::assertSame(['staged', 4], [$fromRow['source'], $fromRow['staged_id']]);
        self::assertSame(['skipped', 9, 'Choose Where to Cut'], [$skipped['source'], $skipped['job_id'], $skipped['title']]);
    }

    /** The file menu on a video no split has left whole yet says what opens the dialog. */
    public function testAFileNoRunLeftWholeSaysHowToGetItsCuts(): void
    {
        $result = $this->adjustment(null, latestJob: 0)->forSkipped(0, 40);

        self::assertTrue($result->isFailure());
        self::assertSame(NameMark::fromStars('No run of *Split Multi-Episode Files* has left cuts to choose from for this file yet. Run the task on it, and a file it leaves whole because it finds no break opens here.'), $result->getMessage());
    }

    public function testApplyOnASkippedFileRunsTheSplitWithThePlanOnItsPathNow(): void
    {
        self::assertSucceeded($this->adjustment(null, self::TIMELINE)->applySkipped(9, 40, [1350000], [1, 2], TimelineAdjustment::THEN_WAIT));

        $launch = $this->launches[0];
        self::assertSame(['/tv/Show/Show S01E01-E02.mkv'], $launch['target_paths']);
        self::assertSame('always-wait', self::at($launch, 'options', 'finished_output'));
        self::assertFalse(self::at($launch, 'options', 'allow_unconfirmed_cuts'));
        self::assertSame([1350000], self::at($launch, 'plan', 'entries', 0, 'cuts_ms'));
        self::assertSame('manual', $launch['origin']);
    }

    /**
     * The file menu shows Episode Cuts only on a video whose split waits in Staged Files or whose
     * latest split skipped it, so it asks once the menu is open.
     */
    public function testEpisodeCutsIsOfferedOnlyWhereASplitWaitsOrSkipped(): void
    {
        self::assertTrue(self::assertSucceeded($this->adjustment($this->stagedRow(self::TIMELINE), waiting: true)->offeredFor(40)));
        self::assertTrue(self::assertSucceeded($this->adjustment(null, latestSkipped: true)->offeredFor(40)));
        self::assertFalse(self::assertSucceeded($this->adjustment(null)->offeredFor(40)));
        self::assertFalse(self::assertSucceeded($this->adjustment($this->stagedRow(self::TIMELINE), waiting: true)->offeredFor(41)));
        self::assertFalse(self::assertSucceeded($this->adjustment(null, latestSkipped: true)->offeredFor(0)));
    }

    /** A join carries its parts for Choose Parts and its timeline for Trim at the Joins, the joined file's with a mark at each join. */
    private const array JOIN_ADJUSTMENT = [
        'kind' => 'choose-items',
        'items' => [
            ['id' => 'part:1', 'label' => 'Part 1', 'detail' => '', 'kept' => true, 'fixed' => true],
            ['id' => 'part:3', 'label' => 'Part 3', 'detail' => '', 'kept' => true, 'fixed' => false],
            ['id' => 'part:2', 'label' => 'Part 2', 'detail' => '', 'kept' => true, 'fixed' => false],
        ],
        'also' => [[
            'kind' => 'timeline', 'duration' => 1800.0, 'joins' => [600.0, 1200.0], 'kept' => [[0.0, 300.0], [320.0, 1820.0]], 'trims' => [[300000, 320000]],
            'cuts' => [], 'expected' => [], 'windows' => [], 'blacks' => [], 'chapters' => [],
        ]],
    ];

    /**
     * Trim at the Joins opens on the joined file, the output that waits, with a mark at each join and
     * no mark set, so it picks no stretch for the person, and plays and reads keyframes from the
     * joined file.
     */
    public function testTrimAtTheJoinsOpensOnTheJoinedFileWithItsJoins(): void
    {
        $dialog = self::assertSucceeded($this->adjustment($this->joinRow())->forStaged(5));

        self::assertSame('Trim at the Joins', $dialog['title']);
        self::assertTrue($dialog['removes']);
        self::assertSame([600.0, 1200.0], $dialog['joins']);
        self::assertSame([], $dialog['cuts']);
        self::assertSame(1800.0, $dialog['duration']);
        self::assertSame(['file_id' => 0, 'staged_id' => 5, 'index' => 0, 'ext' => 'mkv'], $dialog['play']);
    }

    /**
     * Apply runs the join again with its parts as the output has them and each stretch to cut out in
     * the time of the parts joined whole, so a stretch marked on an output that already lost one is
     * moved past it, and the earlier one stays cut out.
     */
    public function testApplyRunsTheJoinAgainWithItsPartsAndEveryStretchToCutOut(): void
    {
        self::assertSucceeded($this->adjustment($this->joinRow())->applyStaged(5, [], [], TimelineAdjustment::THEN_WAIT, [[590000, 610000]]));

        [$ids, $options, $plan] = $this->reruns[0];
        self::assertSame([5], $ids);
        self::assertSame(['finished_output' => 'always-wait'], $options);
        self::assertSame([['id' => 'part:1', 'kept' => true], ['id' => 'part:3', 'kept' => true], ['id' => 'part:2', 'kept' => true]], self::at($plan, 'entries', 0, 'items'));
        self::assertSame([[300000, 320000], [610000, 630000]], self::at($plan, 'entries', 0, 'trims_ms'));
    }

    /** @return iterable<string, array{list<array{int, int}>, string}> */
    public static function refusedTrims(): iterable
    {
        yield 'no stretch' => [[], 'Mark a stretch to cut out, so Join Video Parts has something to trim.'];
        yield 'a stretch under a second' => [[[600000, 600500]], 'A stretch to cut out is at least a second long, and the one at 10:00.00 is shorter.'];
        yield 'the whole file' => [[[0, 1800000]], 'Keep some of the joined file, because cutting out all of it leaves nothing.'];
        yield 'past the end' => [[[1700000, 1900000]], 'A stretch to cut out ends within the joined file, which is 30:00 long.'];
    }

    /** @param list<array{int, int}> $trims */
    #[\PHPUnit\Framework\Attributes\DataProvider('refusedTrims')]
    public function testATrimThatCutsNothingOrEverythingIsRefused(array $trims, string $message): void
    {
        $result = $this->adjustment($this->joinRow())->applyStaged(5, [], [], TimelineAdjustment::THEN_WAIT, $trims);

        self::assertTrue($result->isFailure());
        self::assertSame($message, $result->getMessage());
        self::assertSame([], $this->reruns);
    }

    /** The dialog's Exact Cuts switch starts at the option of the run that staged the output or skipped the file, which is on unless the run turned it off. */
    public function testTheExactCutsSwitchStartsAtTheRunsOption(): void
    {
        self::assertTrue(self::assertSucceeded($this->adjustment($this->stagedRow(self::TIMELINE))->forStaged(4))['exact_cuts']);
        self::assertFalse(self::assertSucceeded($this->adjustment($this->stagedRow(self::TIMELINE), jobOptions: ['exact_cuts' => false])->forStaged(4))['exact_cuts']);
        self::assertFalse(self::assertSucceeded($this->adjustment(null, self::TIMELINE + ['label' => 'Choose Where to Cut'], jobOptions: ['exact_cuts' => false])->forSkipped(9, 40))['exact_cuts']);
        self::assertTrue(self::assertSucceeded($this->adjustment($this->joinRow())->forStaged(5))['exact_cuts']);
    }

    /** Apply runs the task with the switch as the dialog sent it, and with the run's own option when it sent none. */
    public function testApplyRunsWithTheExactCutsSwitch(): void
    {
        self::assertSucceeded($this->adjustment($this->stagedRow(self::TIMELINE))->applyStaged(4, [1300500], [1, 2], TimelineAdjustment::THEN_WAIT, exactCuts: false));
        self::assertSucceeded($this->adjustment($this->stagedRow(self::TIMELINE))->applyStaged(4, [1300500], [1, 2], TimelineAdjustment::THEN_WAIT));
        self::assertSucceeded($this->adjustment($this->joinRow())->applyStaged(5, [], [], TimelineAdjustment::THEN_WAIT, [[590000, 610000]], true));
        self::assertSucceeded($this->adjustment(null, self::TIMELINE + ['label' => 'Choose Where to Cut'])->applySkipped(9, 40, [1350000], [1, 2], TimelineAdjustment::THEN_WAIT, false));

        self::assertSame(['finished_output' => 'always-wait', 'exact_cuts' => false], $this->reruns[0][1]);
        self::assertSame(['finished_output' => 'always-wait'], $this->reruns[1][1]);
        self::assertSame(['finished_output' => 'always-wait', 'exact_cuts' => true], $this->reruns[2][1]);
        self::assertFalse(self::at($this->launches[0], 'options', 'exact_cuts'));
    }

    /** The keyframes near a mark come with why the file keeps the cuts a copy makes, which the dialog's callout says. */
    public function testTheKeyframesSayWhyAFileKeepsTheCutsACopyMakes(): void
    {
        $refusal = 'because the video of this file is interlaced, which Exact Cuts does not re-encode';

        $read = self::assertSucceeded($this->adjustment($this->stagedRow(self::TIMELINE), exactCutter: \Tests\Support\ExactCutterFactory::refusing($refusal), ffprobe: $this->packetReader())->keyframes(4, 0, 1350.0));

        self::assertSame(['times' => [1348.0, 1352.0], 'frame' => 0.04, 'video_start' => 0.5, 'exact_refusal' => $refusal, 'lost_before' => [], 'reencoded_from' => [], 'exact_places' => [], 'indexed' => null], $read);
    }

    /** A file whose frames near the cut have no time is cut on keyframes by the run, so the dialog says so too, from the same read. */
    public function testTheKeyframesSayThatFramesWithNoTimeKeepTheCutsACopyMakes(): void
    {
        $read = self::assertSucceeded($this->adjustment($this->stagedRow(self::TIMELINE), exactCutter: self::createStub(\App\MediaProcessing\Splitting\ExactCutter::class), ffprobe: $this->packetReader(untimed: 3))->keyframes(4, 0, 1350.0));

        self::assertSame(\App\MediaProcessing\Splitting\ExactCutEncoder::untimed(), $read['exact_refusal']);
        self::assertSame([[], []], [$read['reencoded_from'], $read['exact_places']]);
    }

    /** One read of the packets also says how far back an exact cut at each frame re-encodes, so the dialog asks nothing more as a cut moves. */
    public function testTheKeyframesSayWhichFramesBeforeACutAreReencodedFromTheSameRead(): void
    {
        $read = self::assertSucceeded($this->adjustment($this->stagedRow(self::TIMELINE), exactCutter: self::createStub(\App\MediaProcessing\Splitting\ExactCutter::class), ffprobe: $this->packetReader())->keyframes(4, 0, 1350.0));

        self::assertNull($read['exact_refusal']);
        self::assertSame([[1348.0, 1348.0], [1348.04, 1348.04], [1348.08, 1348.04], [1352.0, 1352.0]], $read['reencoded_from']);
        // Each place up to the last frame is cut exactly, and past it the run finds no frame to cut at.
        self::assertSame([[1334.999, 1352.0, null, null], [1352.0, 1365.0, 'because no keyframe lies within 15 seconds after the cut at {cut}', null]], $read['exact_places']);
    }

    /** A place the read around a mark cannot tell is read from twice as far, and a mark near the start from the file's first packet, as the run reads it. */
    public function testTheKeyframesAreReadFromTwiceAsFarOrFromTheFirstPacket(): void
    {
        $asked = [];
        $ffprobe = self::createStub(FfprobeClient::class);
        $ffprobe->method('videoPackets')->willReturnCallback(static function (string $path, ?float $from, float $to) use (&$asked): Result {
            $asked[] = [$from, $to];

            return Result::successWithArray(['start' => 0.0, 'fileStart' => 0.0, 'frame' => 0.04, 'packets' => array_map(static fn(int $frame): array => [round($frame * 0.04, 3), $frame === 500], range(500, 1475)), 'untimed' => 0]);
        });
        $adjustment = $this->adjustment($this->stagedRow(self::TIMELINE), exactCutter: self::createStub(\App\MediaProcessing\Splitting\ExactCutter::class), ffprobe: $ffprobe);

        $wide = self::assertSucceeded($adjustment->keyframes(4, 0, 40.0, true, true));
        self::assertSucceeded($adjustment->keyframes(4, 0, 12.0));

        self::assertSame([[10.0, 70.0], [null, 27.0]], $asked);
        self::assertTrue($wide['indexed']);
        // The file ends at 59.04 seconds, so a cut near its end is exact, and its part is re-encoded to there.
        self::assertSame([[24.999, 45.0, 'because no keyframe lies within 15 seconds after the cut at {cut}', null], [45.0, 55.0, null, 59.04]], $wide['exact_places']);
    }

    /** The start of an MP4 can keep the whole file on keyframes, which the dialog asks once, with the read it opens with. */
    public function testTheReadTheDialogOpensWithAsksAboutTheStartOfTheFile(): void
    {
        $cutter = $this->createMock(\App\MediaProcessing\Splitting\ExactCutter::class);
        $cutter->expects(self::once())->method('openingRefusal')->willReturn('because no keyframe lies within the first 15 seconds of the file');
        $read = fn(bool $opens): array => self::assertSucceeded($this->adjustment($this->stagedRow(self::TIMELINE), exactCutter: $cutter, ffprobe: $this->packetReader())->keyframes(4, 0, 1350.0, opens: $opens));

        $first = $read(true);
        self::assertSame(['because no keyframe lies within the first 15 seconds of the file', []], [$first['exact_refusal'], $first['exact_places']]);
        self::assertNull($read(false)['exact_refusal']);
    }

    /** Each keyframe that shows pictures before itself says how many a cut on it leaves out, unless the pictures play as they are. */
    public function testTheKeyframesSayHowManyFramesACutOnEachLeavesOut(): void
    {
        $packets = [[1348.0, true], [1347.92, false], [1347.96, false], [1348.2, false], [1352.0, true], [1351.96, false], [1352.2, false]];
        $lost = function (bool $need) use ($packets): mixed {
            $ffprobe = self::createStub(FfprobeClient::class);
            $ffprobe->method('videoPackets')->willReturn(Result::successWithArray(['start' => 0.5, 'fileStart' => 0.0, 'frame' => 0.04, 'untimed' => 0, 'packets' => $packets]));
            $leading = $this->createMock(\App\MediaProcessing\Splitting\LeadingPictures::class);
            $leading->expects(self::once())->method('needEarlier')->with(self::anything(), 1352.0, [1351.96], 0.5)->willReturn(Result::successWithArray([$need]));

            return self::assertSucceeded($this->adjustment($this->stagedRow(self::TIMELINE), exactCutter: self::createStub(\App\MediaProcessing\Splitting\ExactCutter::class), ffprobe: $ffprobe, leading: $leading)->keyframes(4, 0, 1350.5))['lost_before'];
        };

        self::assertSame([[1348.0, 2], [1352.0, 1]], $lost(true));
        self::assertSame([], $lost(false));
    }

    /** Reads, once, a keyframe out of reach, a keyframe, a frame decoded before the one shown before it, and a keyframe. */
    private function packetReader(int $untimed = 0): FfprobeClient
    {
        $ffprobe = $this->createMock(FfprobeClient::class);
        $ffprobe->expects(self::once())->method('videoPackets')->with(self::anything(), 1335.0, 1365.0)->willReturn(Result::successWithArray([
            'start' => 0.5, 'fileStart' => 0.0, 'frame' => 0.04, 'untimed' => $untimed,
            'packets' => [[1334.0, true], [1348.0, true], [1348.08, false], [1348.04, false], [1352.0, true]],
        ]));

        return $ffprobe;
    }

    public function testATaskWithoutATimelineIsRefused(): void
    {
        $row = new StagedOutput(4, 3, TaskKeys::of(ConvertToMkv::class), 40, '/tv/a.mp4', 8, 1, [], 4, '2026-12-01 10:00:00', FileReport::summary('Converted')->withAdjustment(self::TIMELINE));

        $result = $this->adjustment($row)->forStaged(4);

        self::assertTrue($result->isFailure());
        self::assertSame('Convert to MKV offers no timeline to adjust.', $result->getMessage());
    }

    /** @param array<string, mixed> $timeline */
    private function stagedRow(array $timeline): StagedOutput
    {
        $source = '/tv/Show/Show S01E01-E02.mkv';

        return new StagedOutput(4, 3, TaskKeys::of(SplitMultiEpisodeFile::class), 40, $source, 8, 1, [
            new StagedFile('/tv/Show/.tmp/a.mkv', '/tv/Show/Show S01E01.mkv', StagedFileRole::Part),
            new StagedFile($source, '/trash/Show S01E01-E02.mkv', StagedFileRole::Archive),
        ], 4, '2026-12-01 10:00:00', FileReport::summary('Split into 2 parts')->withAdjustment($timeline));
    }

    private function joinRow(): StagedOutput
    {
        $source = '/movies/Film (2020)/Film (2020) pt1.mkv';

        return new StagedOutput(5, 3, TaskKeys::of(JoinVideoParts::class), 40, $source, 8, 1, [
            new StagedFile('/movies/Film (2020)/.tmp/joined.mkv', '/movies/Film (2020)/Film (2020).mkv', StagedFileRole::Joined),
            new StagedFile('/movies/Film (2020)/Film (2020) pt2.mkv', '/trash/Film (2020) pt2.mkv', StagedFileRole::Archive),
        ], 4, '2026-12-01 10:00:00', FileReport::summary('Joined 3 parts')->withAdjustment(self::JOIN_ADJUSTMENT));
    }

    /**
     * @param array<string, mixed> $skipTimeline
     * @param array<string, mixed> $jobOptions The options of the run that staged or skipped the file.
     */
    private function adjustment(?StagedOutput $row, array $skipTimeline = [], bool $waiting = false, bool $latestSkipped = false, int $latestJob = 9, array $jobOptions = [], ?\App\MediaProcessing\Splitting\ExactCutter $exactCutter = null, ?FfprobeClient $ffprobe = null, ?\App\MediaProcessing\Splitting\LeadingPictures $leading = null): TimelineAdjustment
    {
        $staged = self::createStub(StagedOutputRepository::class);
        $staged->method('find')->willReturn(Result::successWithNullableObject($row, StagedOutput::class));
        // The file menu asks for the file's own row, because reading every waiting row on each
        // menu open took 0.9 s and ran out of memory with 20,000 rows waiting on a lab guest.
        $staged->method('listWaiting')->willReturn(Result::databaseFailure('Every waiting row was read.'));
        $staged->method('findWaitingFor')->willReturnCallback(static fn(string $taskKey, int $mediaFileId): Result => Result::successWithNullableObject(
            $waiting && $row !== null && $row->taskKey === $taskKey && $row->mediaFileId === $mediaFileId ? $row : null,
            StagedOutput::class,
        ));
        $staged->method('idsBeingAccepted')->willReturn(Result::successWithArray([]));
        $history = self::createStub(TaskFileHistoryRepository::class);
        $history->method('findLatestTimelineJob')->willReturn(Result::successWithInt($latestJob));
        $history->method('latestTimelineSkipped')->willReturn(Result::successWithBool($latestSkipped));
        $history->method('findFileReport')->willReturn(Result::successWithArray([
            'path' => '/tv/Show/old name.mkv',
            'report' => FileReport::summary('No break between the episodes was found near 22:30, so the file is not split')->withAdjustment($skipTimeline),
        ]));
        $job = self::assertSucceeded(TaskJob::fromRow([
            'id' => 9, 'task_key' => TaskKeys::of(SplitMultiEpisodeFile::class), 'status' => 'completed',
            'trigger_source' => 'schedule', 'origin' => 'schedule', 'target_paths_json' => json_encode(['/tv']),
            'options_json' => json_encode(['allow_unconfirmed_cuts' => false, 'finished_output' => 'install'] + $jobOptions),
        ]));
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('getById')->willReturn(Result::successWithObject($job));
        $rerun = self::createStub(StagedRerun::class);
        $rerun->method('launch')->willReturnCallback(function (array $ids, array $options, array $presetIds = [], array $plan = []): Result {
            $this->reruns[] = [$ids, $options, $plan];

            return Result::successWithArray(['job_id' => 99]);
        });
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(function (array $input): Result {
            $launch = [];
            foreach ($input as $key => $value) {
                $launch[(string) $key] = $value;
            }
            $this->launches[] = $launch;

            return Result::successWithArray(['job_id' => 100]);
        });
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findLiveFilePathsByIds')->willReturn(Result::successWithArray([40 => '/tv/Show/Show S01E01-E02.mkv']));
        $guard = self::createStub(UnreachableRootGuard::class);
        $guard->method('fileExists')->willReturn(true);

        return new TimelineAdjustment($staged, $history, $jobs, new TaskRegistry(), $rerun, $handler, $files, $ffprobe ?? self::createStub(FfprobeClient::class), $guard, self::createStub(ResultHandler::class), $exactCutter ?? \Tests\Support\ExactCutterFactory::unread(), $leading ?? \Tests\Support\LeadingPicturesFactory::none());
    }

    /** The value at `$path` inside `$value`, asserting that each step on the way is an array. */
    private static function at(mixed $value, int|string ...$path): mixed
    {
        foreach ($path as $key) {
            self::assertIsArray($value);
            $value = $value[$key] ?? null;
        }

        return $value;
    }
}
