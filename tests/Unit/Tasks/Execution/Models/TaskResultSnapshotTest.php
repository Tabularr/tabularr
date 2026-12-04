<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\Models;

use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\Models\TaskResultSnapshot;
use App\Tasks\Execution\Models\TaskResultWording;
use App\Tasks\Jobs\TaskJob;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/** A run's stored profile, words and layout read back as they were written. */
final class TaskResultSnapshotTest extends TestCase
{
    use AssertsResults;

    public function testAFinderSnapshotRoundTripsThroughItsStoredShape(): void
    {
        $snapshot = new TaskResultSnapshot(
            TaskResultProfile::Finder,
            TaskResultWording::forProfile(TaskResultProfile::Finder, resultWords: ['match' => 'Untracked', 'not_match' => 'Tracked']),
            [['column' => 'file.filename'], ['result' => 'tracked_file']],
        );

        self::assertSame([
            'profile' => 'finder',
            'words'   => ['processed' => 'checked', 'changed' => 'untracked', 'match' => 'Untracked', 'related' => 'Related', 'not_match' => 'Tracked'],
            'layout'  => [['column' => 'file.filename'], ['result' => 'tracked_file']],
        ], $snapshot->toArray());
        $read = TaskResultSnapshot::fromStored((string) json_encode($snapshot->toArray()), $problem);
        self::assertNull($problem);
        self::assertEquals($snapshot, $read);
        self::assertSame($read?->wording, $read?->finderWording());
    }

    /** A finder's own words for a run that found nothing outlive the run, so a finished run reads "No skips". */
    public function testTheWordsOfARunThatFoundNothingSurviveTheStoredShape(): void
    {
        $snapshot = new TaskResultSnapshot(
            TaskResultProfile::Finder,
            TaskResultWording::forProfile(TaskResultProfile::Finder, resultWords: ['match' => 'Skips', 'not_match' => 'Within limit', 'none' => 'No skips']),
            [],
        );

        $read = TaskResultSnapshot::fromStored((string) json_encode($snapshot->toArray()), $problem);
        self::assertNull($problem);
        self::assertSame('No skips', $read?->wording->noneClause());
        self::assertSame('No skips', TaskResultWording::fromDefinitionArray($snapshot->overDefinitionArray([]))->noneClause());
        self::assertArrayNotHasKey('none', TaskResultSnapshot::forProfile(TaskResultProfile::Finder)->toArray()['words']);
    }

    public function testAResultsViewOfRemovedFilesSurvivesTheStoredShape(): void
    {
        $snapshot = new TaskResultSnapshot(TaskResultProfile::Finder, TaskResultWording::forProfile(TaskResultProfile::Finder), [], true);

        self::assertTrue($snapshot->toArray()['lists_removed_files'] ?? false);
        self::assertTrue(TaskResultSnapshot::fromStored((string) json_encode($snapshot->toArray()), $problem)?->listsRemovedFiles);
        self::assertArrayNotHasKey('lists_removed_files', TaskResultSnapshot::forProfile(TaskResultProfile::Finder)->toArray());
    }

    public function testAMutationSnapshotKeepsItsVerbsAndAddsNoResultColumn(): void
    {
        $snapshot = new TaskResultSnapshot(TaskResultProfile::Mutation, TaskResultWording::forProfile(TaskResultProfile::Mutation, 'copied'));
        $read = TaskResultSnapshot::fromStored((string) json_encode($snapshot->toArray()), $problem);

        self::assertNull($problem);
        self::assertNotNull($read);
        self::assertSame('copied', $read->wording->changed);
        self::assertSame('processed', $read->wording->processed);
        self::assertNull($read->finderWording());
    }

    public function testABlankWordReadsItsProfileDefaultAndAMalformedLayoutEntryIsDropped(): void
    {
        $read = TaskResultSnapshot::fromStored(
            '{"profile":"finder","words":{"match":" Abnormal ","related":" ","not_match":7},"layout":[{"column":" file.size "},{"result":""},"bad",{"other":"x"}]}',
            $problem,
        );

        self::assertNull($problem);
        self::assertNotNull($read);
        self::assertSame(['Abnormal', 'Related', '7'], [$read->wording->match, $read->wording->related, $read->wording->notMatch]);
        self::assertSame(['checked', 'abnormal'], [$read->wording->processed, $read->wording->changed]);
        self::assertSame([['column' => 'file.size']], $read->layout);
    }

    public function testALayoutSortSurvivesTheStoredShapeAndOpensTheResultsView(): void
    {
        $read = TaskResultSnapshot::fromStored(
            '{"profile":"finder","words":{},"layout":[{"column":"title.title","sort":"desc"},{"result":"priority","sort":"asc"},{"result":"folder","sort":"sideways"}]}',
            $problem,
        );

        self::assertNotNull($read);
        self::assertSame([['column' => 'title.title', 'sort' => 'desc'], ['result' => 'priority', 'sort' => 'asc'], ['result' => 'folder']], $read->layout);
        self::assertSame(['task_result.priority', 'asc'], $read->defaultSort());
        self::assertNull(TaskResultSnapshot::forProfile(TaskResultProfile::Finder)->defaultSort());
    }

    public function testAMissingValueIsNullAndAMalformedOneSaysWhy(): void
    {
        self::assertNull(TaskResultSnapshot::fromStored(null, $problem));
        self::assertNull($problem);
        self::assertNull(TaskResultSnapshot::fromStored('  ', $problem));
        self::assertNull($problem);

        self::assertNull(TaskResultSnapshot::fromStored('{broken', $problem));
        self::assertNotNull($problem);
        self::assertNull(TaskResultSnapshot::fromStored('"finder"', $problem));
        self::assertSame('Expected an object.', $problem);
        self::assertNull(TaskResultSnapshot::fromStored('{"profile":"retired"}', $problem));
        self::assertSame('Unknown result profile.', $problem);
    }

    public function testARunReadsItsOwnSnapshotThenItsTaskThenTheMutationDefaults(): void
    {
        $stored = new TaskResultSnapshot(TaskResultProfile::Finder, TaskResultWording::forProfile(TaskResultProfile::Finder, resultWords: ['match' => 'Untracked']));
        $current = new TaskResultSnapshot(TaskResultProfile::Finder, TaskResultWording::forProfile(TaskResultProfile::Finder, resultWords: ['match' => 'Orphaned']));
        $withSnapshot = self::assertSucceeded(TaskJob::fromRow(['id' => 1, 'result_snapshot_json' => json_encode($stored->toArray())]));
        $withoutSnapshot = self::assertSucceeded(TaskJob::fromRow(['id' => 2]));

        self::assertSame('Untracked', TaskResultSnapshot::ofJob($withSnapshot, $current)->wording->match);
        self::assertSame($current, TaskResultSnapshot::ofJob($withoutSnapshot, $current));
        self::assertEquals(TaskResultSnapshot::forProfile(TaskResultProfile::Mutation), TaskResultSnapshot::ofJob($withoutSnapshot, null));
    }

    public function testTheMonitorDefinitionTakesTheRunsWordsAndKeepsEverythingElse(): void
    {
        $snapshot = new TaskResultSnapshot(
            TaskResultProfile::Finder,
            TaskResultWording::forProfile(TaskResultProfile::Finder, resultWords: ['match' => 'Untracked', 'not_match' => 'Tracked']),
            [['result' => 'tracked_file']],
        );
        $definition = $snapshot->overDefinitionArray([
            'label' => 'Find Untracked Episode Files', 'result_profile' => 'mutation', 'change_verb' => 'orphaned',
        ]);

        self::assertSame('Find Untracked Episode Files', $definition['label']);
        self::assertSame([['result' => 'tracked_file']], $definition['result_layout']);
        self::assertEquals($snapshot->wording, TaskResultWording::fromDefinitionArray($definition));
    }
}
