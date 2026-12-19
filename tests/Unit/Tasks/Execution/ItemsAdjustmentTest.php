<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Config\Config;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Execution\ItemsAdjustment;
use App\Tasks\Execution\StagedRerun;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TimelineAdjustment;
use App\Tasks\Staging\StagedOutput;
use App\Tasks\Staging\StagedOutputRepository;
use App\Tasks\User\Audio\AddStereoAacTrack;
use App\Tasks\User\Audio\RemoveNonEnglishAudio;
use App\Tasks\User\Convert\ConvertToMkv;
use App\Tasks\User\Manage\JoinVideoParts;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Tasks\TaskKeys;

/**
 * Keep Tracks and Choose Parts open on the items the task's report carries, and Apply runs the
 * task again with a plan of the person's items, in the person's order, under the Finished Output
 * chosen beside Apply. A choice that changes nothing, moves a fixed item, keeps every track a
 * removal took out, or names other items than the report's starts nothing.
 */
final class ItemsAdjustmentTest extends TestCase
{
    use AssertsResults;

    private const array TRACKS = [
        'kind' => 'choose-items',
        'items' => [
            ['id' => 'stream:2', 'label' => 'French, Track 3, AAC', 'detail' => 'Removed because its language is not in Audio Languages to Keep', 'kept' => false],
            ['id' => 'stream:3', 'label' => 'German, Track 4, AAC', 'detail' => 'Removed because its language is not in Audio Languages to Keep', 'kept' => false],
        ],
        ItemsAdjustment::KEEPING_ALL_IS_ORIGINAL => true,
    ];

    private const array PARTS = [
        'kind' => 'choose-items',
        'items' => [
            ['id' => 'part:1', 'label' => 'Film pt1.mkv', 'detail' => '0:10 long, and stays first because the joined file takes its place', 'kept' => true, 'fixed' => true],
            ['id' => 'part:2', 'label' => 'Film pt2.mkv', 'detail' => '0:20 long', 'kept' => true],
            ['id' => 'part:3', 'label' => 'Film pt3.mkv', 'detail' => 'Left out, so it stays in the folder', 'kept' => false],
        ],
    ];

    private const array ADDED = [
        'kind' => 'choose-items',
        'items' => [
            ['id' => 'stream:1', 'label' => 'Stereo AAC track from English, Audio 1, DTS', 'detail' => 'Added by the run', 'kept' => true],
            ['id' => 'stream:2', 'label' => 'Stereo AAC track from French, Audio 2, AC-3', 'detail' => 'Check it to add it too', 'kept' => false],
        ],
        ItemsAdjustment::KEEPING_NONE_IS_ORIGINAL => true,
    ];

    /** @var list<array{array<mixed>, array<mixed>, array<mixed>}> The staged IDs, options, and plan of each rerun. */
    private array $reruns = [];

    public function testTheDialogOpensOnTheTracksTheRemovalTookOut(): void
    {
        $dialog = self::assertSucceeded($this->adjustment($this->row(RemoveNonEnglishAudio::class, self::TRACKS))->forStaged(4));

        self::assertSame('Keep Tracks', $dialog['title']);
        self::assertSame('Remove Audio in Other Languages', $dialog['task_label']);
        self::assertSame(['track', 'tracks', false], [$dialog['item'], $dialog['items_name'], $dialog['orders']]);
        self::assertSame('Show S01E01.mkv', $dialog['file_name']);
        self::assertTrue($dialog['keeping_all_is_original']);
        self::assertSame(['Kept when you apply', 'Removed when you apply'], [$dialog['kept_line'], $dialog['left_line']]);
        self::assertIsArray($dialog['items']);
        self::assertSame(['stream:2', 'stream:3'], array_column($dialog['items'], 'id'));
        self::assertSame([false, false], array_column($dialog['items'], 'fixed'));
    }

    /**
     * The dialog names each track's format as the media table does while that setting is on, TrueHD
     * for MediaInfo's "MLP FBA", and a refusal names the track the same way.
     */
    public function testTheDialogNamesTheFormatsAsTheMediaTableDoes(): void
    {
        $added = [...self::ADDED, 'items' => [
            ['id' => 'stream:1', 'label' => 'Stereo AAC track from English, Audio 1, MLP FBA', 'detail' => 'Added by the run', 'kept' => true],
            ['id' => 'stream:2', 'label' => 'Stereo AAC track from French, Audio 2, AC-3', 'detail' => 'Check it to add it too', 'kept' => false],
        ], ItemsAdjustment::FORMATS => [['kind' => 'audio', 'format' => 'MLP FBA', 'profile' => ''], ['kind' => 'audio', 'format' => 'AC-3', 'profile' => '']]];

        $named = self::assertSucceeded($this->adjustment($this->row(AddStereoAacTrack::class, $added), friendlyLabels: true)->forStaged(4));
        $raw = self::assertSucceeded($this->adjustment($this->row(AddStereoAacTrack::class, $added))->forStaged(4));

        self::assertIsArray($named['items']);
        self::assertIsArray($raw['items']);
        self::assertSame(['Stereo AAC track from English, Audio 1, TrueHD', 'Stereo AAC track from French, Audio 2, AC-3'], array_column($named['items'], 'label'));
        self::assertSame(['Stereo AAC track from English, Audio 1, MLP FBA', 'Stereo AAC track from French, Audio 2, AC-3'], array_column($raw['items'], 'label'));
    }

    public function testChoosePartsSaysAPartIsJoinedOrLeftOutWhenYouApply(): void
    {
        $dialog = self::assertSucceeded($this->adjustment($this->row(JoinVideoParts::class, self::PARTS))->forStaged(4));

        self::assertSame(['Joined when you apply', 'Left out when you apply, so it stays in the folder'], [$dialog['kept_line'], $dialog['left_line']]);
    }

    /**
     * Choose Parts runs the join again with no stretch cut out, so on a join Trim at the Joins
     * trimmed the dialog names each stretch the new output keeps, and says nothing on one it did
     * not trim.
     */
    public function testChoosePartsNamesTheStretchesTrimAtTheJoinsCutOut(): void
    {
        $trimmed = [...self::PARTS, 'also' => [['kind' => 'timeline', 'duration' => 106.0, 'whole' => 120.064, 'joins' => [36.0, 76.022],
            'kept' => [[0.0, 36.0], [40.021, 110.0], [114.0, 120.064]], 'trims' => [[35043, 40021], [110000, 114000]]]]];

        $dialog = self::assertSucceeded($this->adjustment($this->row(JoinVideoParts::class, $trimmed))->forStaged(4));
        self::assertSame('Trim at the Joins cut out 0:36 to 0:40 and 1:50 to 1:54, and the new output keeps those stretches.', $dialog['trim_line']);

        $atTheEnds = [...self::PARTS, 'also' => [['kind' => 'timeline', 'duration' => 110.0, 'whole' => 120.0, 'kept' => [[5.0, 115.0]], 'trims' => [[0, 5000], [115000, 120000]]]]];
        $dialog = self::assertSucceeded($this->adjustment($this->row(JoinVideoParts::class, $atTheEnds))->forStaged(4));
        self::assertSame('Trim at the Joins cut out 0:00 to 0:05 and 1:55 to 2:00, and the new output keeps those stretches.', $dialog['trim_line']);

        $one = [...self::PARTS, 'also' => [['kind' => 'timeline', 'duration' => 116.0, 'whole' => 120.064, 'kept' => [[0.0, 36.0], [40.021, 120.064]], 'trims' => [[35043, 40021]]]]];
        $dialog = self::assertSucceeded($this->adjustment($this->row(JoinVideoParts::class, $one))->forStaged(4));
        self::assertSame('Trim at the Joins cut out 0:36 to 0:40, and the new output keeps that stretch.', $dialog['trim_line']);

        $untrimmed = [...self::PARTS, 'also' => [['kind' => 'timeline', 'duration' => 120.064, 'whole' => 120.064, 'kept' => [], 'trims' => []]]];
        self::assertSame('', self::assertSucceeded($this->adjustment($this->row(JoinVideoParts::class, $untrimmed))->forStaged(4))['trim_line']);
        self::assertSame('', self::assertSucceeded($this->adjustment($this->row(JoinVideoParts::class, self::PARTS))->forStaged(4))['trim_line']);
    }

    public function testApplyRunsTheTaskAgainWithAPlanOfThePersonsItems(): void
    {
        $chosen = [['id' => 'stream:2', 'kept' => true], ['id' => 'stream:3', 'kept' => false]];
        self::assertSucceeded($this->adjustment($this->row(RemoveNonEnglishAudio::class, self::TRACKS))->applyStaged(4, $chosen, TimelineAdjustment::THEN_WAIT));

        [$ids, $options, $plan] = $this->reruns[0];
        self::assertSame([4], $ids);
        self::assertSame(['finished_output' => 'always-wait'], $options);
        self::assertSame(['version' => 1, 'entries' => [['media_file_id' => 40, 'path' => '/tv/Show/Show S01E01.mkv', 'items' => $chosen]]], $plan);
    }

    public function testInstallIsTheChoiceOnlyWhenItIsChosen(): void
    {
        $chosen = [['id' => 'stream:2', 'kept' => true], ['id' => 'stream:3', 'kept' => false]];
        $adjustment = $this->adjustment($this->row(RemoveNonEnglishAudio::class, self::TRACKS));
        self::assertSucceeded($adjustment->applyStaged(4, $chosen, TimelineAdjustment::THEN_INSTALL));
        self::assertSucceeded($adjustment->applyStaged(4, $chosen, 'anything'));

        self::assertSame('install', $this->reruns[0][1]['finished_output']);
        self::assertSame('always-wait', $this->reruns[1][1]['finished_output']);
    }

    public function testKeepingEveryTrackARemovalTookOutIsRefused(): void
    {
        $result = $this->adjustment($this->row(RemoveNonEnglishAudio::class, self::TRACKS))
            ->applyStaged(4, [['id' => 'stream:2', 'kept' => true], ['id' => 'stream:3', 'kept' => true]], TimelineAdjustment::THEN_WAIT);

        self::assertTrue($result->isFailure());
        self::assertSame('Keeping every track leaves the original as it is, so reject the output instead.', $result->getMessage());
        self::assertSame([], $this->reruns);
    }

    /** Where the items are tracks the task added, keeping none of them is the original as it is. */
    public function testKeepingNoTrackATaskAddedIsRefused(): void
    {
        $adjustment = $this->adjustment($this->row(AddStereoAacTrack::class, self::ADDED));
        $dialog = self::assertSucceeded($adjustment->forStaged(4));
        self::assertTrue($dialog['keeping_none_is_original']);
        self::assertFalse($dialog['keeping_all_is_original']);

        $result = $adjustment->applyStaged(4, [['id' => 'stream:1', 'kept' => false], ['id' => 'stream:2', 'kept' => false]], TimelineAdjustment::THEN_WAIT);
        self::assertTrue($result->isFailure());
        self::assertSame('Keeping no new track leaves the original as it is, so reject the output instead.', $result->getMessage());
        self::assertSame([], $this->reruns);

        self::assertSucceeded($adjustment->applyStaged(4, [['id' => 'stream:1', 'kept' => true], ['id' => 'stream:2', 'kept' => true]], TimelineAdjustment::THEN_WAIT));
        self::assertCount(1, $this->reruns, 'keeping every new track is a choice of its own');
    }

    /** Every part of a join kept is the whole join, which is a choice of its own. */
    public function testKeepingEveryPartOfAJoinRunsIt(): void
    {
        $chosen = [['id' => 'part:1', 'kept' => true], ['id' => 'part:3', 'kept' => true], ['id' => 'part:2', 'kept' => true]];
        self::assertSucceeded($this->adjustment($this->row(JoinVideoParts::class, self::PARTS))->applyStaged(4, $chosen, TimelineAdjustment::THEN_WAIT));

        self::assertSame(['version' => 1, 'entries' => [['media_file_id' => 40, 'path' => '/tv/Show/Show S01E01.mkv', 'items' => $chosen]]], $this->reruns[0][2]);
    }

    public function testTheChoiceTheOutputAlreadyHasStartsNothing(): void
    {
        $result = $this->adjustment($this->row(JoinVideoParts::class, self::PARTS))
            ->applyStaged(4, [['id' => 'part:1', 'kept' => true], ['id' => 'part:2', 'kept' => true], ['id' => 'part:3', 'kept' => false]], TimelineAdjustment::THEN_WAIT);

        self::assertTrue($result->isFailure());
        self::assertSame('These are the parts the output already has, so nothing runs again.', $result->getMessage());
    }

    /** A left-out part's place in the list makes no join of its own. */
    public function testMovingALeftOutItemIsNoChange(): void
    {
        $result = $this->adjustment($this->row(JoinVideoParts::class, self::PARTS))
            ->applyStaged(4, [['id' => 'part:1', 'kept' => true], ['id' => 'part:3', 'kept' => false], ['id' => 'part:2', 'kept' => true]], TimelineAdjustment::THEN_WAIT);

        self::assertTrue($result->isFailure());
        self::assertSame('These are the parts the output already has, so nothing runs again.', $result->getMessage());
    }

    public function testAFixedItemThatMovesOrIsLeftOutIsRefused(): void
    {
        $adjustment = $this->adjustment($this->row(JoinVideoParts::class, self::PARTS));
        $moved = $adjustment->applyStaged(4, [['id' => 'part:2', 'kept' => true], ['id' => 'part:1', 'kept' => true], ['id' => 'part:3', 'kept' => false]], TimelineAdjustment::THEN_WAIT);
        $leftOut = $adjustment->applyStaged(4, [['id' => 'part:1', 'kept' => false], ['id' => 'part:2', 'kept' => true], ['id' => 'part:3', 'kept' => true]], TimelineAdjustment::THEN_WAIT);

        self::assertSame('Film pt1.mkv stays where it is and stays kept, so choose the other parts.', $moved->getMessage());
        self::assertSame('Film pt1.mkv stays where it is and stays kept, so choose the other parts.', $leftOut->getMessage());
        self::assertSame([], $this->reruns);
    }

    public function testItemsOtherThanTheReportsAreRefused(): void
    {
        $result = $this->adjustment($this->row(RemoveNonEnglishAudio::class, self::TRACKS))
            ->applyStaged(4, [['id' => 'stream:2', 'kept' => true], ['id' => 'stream:9', 'kept' => false]], TimelineAdjustment::THEN_WAIT);

        self::assertTrue($result->isFailure());
        self::assertSame('The tracks of this output changed since the dialog read them. Open it again.', $result->getMessage());
    }

    public function testARowStagedWithoutItemsSaysSo(): void
    {
        $result = $this->adjustment($this->row(RemoveNonEnglishAudio::class, []))->forStaged(4);

        self::assertTrue($result->isFailure());
        self::assertStringStartsWith('This output was staged before Remove Audio in Other Languages kept its tracks', $result->getMessage());
    }

    public function testATaskWithoutItemsIsRefused(): void
    {
        $result = $this->adjustment($this->row(ConvertToMkv::class, self::TRACKS))->forStaged(4);

        self::assertTrue($result->isFailure());
        self::assertSame('Convert to MKV offers no items to choose.', $result->getMessage());
    }

    public function testARowBeingInstalledIsRefused(): void
    {
        $result = $this->adjustment($this->row(RemoveNonEnglishAudio::class, self::TRACKS), installing: true)->forStaged(4);

        self::assertTrue($result->isFailure());
        self::assertSame('Show S01E01.mkv is being installed now, so it cannot be adjusted.', $result->getMessage());
    }

    public function testARowThatIsGoneSaysItWasAcceptedOrRejected(): void
    {
        $result = $this->adjustment(null)->forStaged(4);

        self::assertTrue($result->isFailure());
        self::assertSame(NameMark::fromStars('This file no longer waits in *Staged Files*, because it was accepted or rejected.'), $result->getMessage());
    }

    /**
     * @param class-string $task
     * @param array<string, mixed> $adjustment
     */
    private function row(string $task, array $adjustment): StagedOutput
    {
        return new StagedOutput(4, 3, TaskKeys::of($task), 40, '/tv/Show/Show S01E01.mkv', 8, 1, [], 4, '2026-12-01 10:00:00', FileReport::summary('Removed 2 audio tracks')->withAdjustment($adjustment));
    }

    private function adjustment(?StagedOutput $row, bool $installing = false, bool $friendlyLabels = false): ItemsAdjustment
    {
        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturnCallback(static fn(string $key): bool => $key === 'ui.mediainfo_friendly_labels' && $friendlyLabels);
        $staged = self::createStub(StagedOutputRepository::class);
        $staged->method('find')->willReturn(Result::successWithNullableObject($row, StagedOutput::class));
        $staged->method('idsBeingAccepted')->willReturn(Result::successWithArray($installing ? [4 => true] : []));
        $rerun = self::createStub(StagedRerun::class);
        $rerun->method('launch')->willReturnCallback(function (array $ids, array $options, array $presetIds = [], array $plan = []): Result {
            $this->reruns[] = [$ids, $options, $plan];

            return Result::successWithArray(['job_id' => 99]);
        });

        return new ItemsAdjustment($staged, new TaskRegistry(), $rerun, self::createStub(ResultHandler::class), $config);
    }
}
