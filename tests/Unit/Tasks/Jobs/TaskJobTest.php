<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Jobs;

use App\Tasks\Jobs\TaskJob;
use PHPUnit\Framework\TestCase;

final class TaskJobTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    use \Tests\Support\DataRoot\PinsADataRootForDiagnostics;

    public function testTargetPathsDeduplicateWithoutLeavingSparseKeys(): void
    {
        $job = self::assertSucceeded(TaskJob::fromRow(['target_paths_json' => '["/a", "/a", "", 123, null, "/b"]']));

        self::assertSame(['/a', '123', '/b'], $job->targetPaths);
    }

    public function testStoredColumnsAndPresetNamesNormalizeScalarValues(): void
    {
        $job = self::assertSucceeded(TaskJob::fromRow([
            'result_columns_json' => '[{"key":" first ","label":12,"type":" number ","scope":" job "},{"key":7,"type":" ","scope":" "},null,{"key":" "}]',
            'preset_names_json' => '[" First ", " ", 12, null, false]',
        ]));

        self::assertSame([
            ['key' => 'first', 'label' => '12', 'type' => 'number', 'scope' => 'job'],
            ['key' => '7', 'label' => '7', 'type' => 'text', 'scope' => 'file'],
        ], $job->resultColumns);
        self::assertSame(['First', '12'], $job->presetNames);
    }

    public function testOptionalConstructorCountsAndHandoverHaveEmptyDefaults(): void
    {
        $job = new TaskJob(1, 'scan', 'queued', 0, [], 'manual', null, null, 0, 0, 0, 0, 0, [], [], null, null, null, '', null, null, '', '');

        self::assertSame([0, 0, 0, false], [$job->resultMatched, $job->resultWouldChange, $job->scopeFileCount, $job->writerHandover]);
    }

    public function testScalarStoredSnapshotsAreRejectedAfterStringConversion(): void
    {
        $job = self::assertSucceeded(TaskJob::fromRow(['target_paths_json' => 123, 'result_columns_json' => 123, 'options_json' => 123, 'preset_names_json' => 123]));

        self::assertSame([[], [], [], []], [$job->targetPaths, $job->resultColumns, $job->options, $job->presetNames]);
    }

    public function testFromRowWithAllFields(): void
    {
        $row = [
            'id'                  => 42,
            'task_key'             => 'convert-mkv',
            'status'              => 'completed',
            'percent'             => 100,
            'target_paths_json'   => '["/data/movies/file1.mkv","/data/movies/file2.avi"]',
            'trigger_source'      => 'manual',
            'latest_log_line'     => 'Processing finished successfully.',
            'error_message'       => null,
            'scope_file_count'    => 8,
            'result_total'        => 2,
            'result_evaluated'    => 2,
            'result_changed'      => 2,
            'result_failed'       => 0,
            'result_skipped'      => 0,
            'result_matched'      => 1,
            'options_json'        => '{"update_version_tag":false}',
            'worker_pid'          => 12345,
            'cancel_requested_at' => null,
            'canceled_at'         => null,
            'queued_at'           => '2025-06-01 10:00:00',
            'started_at'          => '2025-06-01 10:00:05',
            'finished_at'         => '2025-06-01 10:15:00',
            'created_at'          => '2025-06-01 10:00:00',
            'updated_at'          => '2025-06-01 10:15:00',
        ];

        $job = self::assertSucceeded(TaskJob::fromRow($row));

        $this->assertSame(42, $job->id);
        $this->assertSame('convert-mkv', $job->taskKey);
        $this->assertSame('completed', $job->status);
        $this->assertSame(100, $job->percent);
        $this->assertSame(
            ['/data/movies/file1.mkv', '/data/movies/file2.avi'],
            $job->targetPaths,
        );
        $this->assertSame('manual', $job->triggerSource);
        $this->assertSame('Processing finished successfully.', $job->latestLogLine);
        $this->assertNull($job->errorMessage);
        $this->assertSame(8, $job->scopeFileCount);
        $this->assertSame(2, $job->resultTotal);
        $this->assertSame(2, $job->resultEvaluated);
        $this->assertSame(2, $job->resultChanged);
        $this->assertSame(0, $job->resultFailed);
        $this->assertSame(0, $job->resultSkipped);
        $this->assertSame(1, $job->resultMatched);
        $this->assertSame(['update_version_tag' => false], $job->options);
        $this->assertSame(12345, $job->workerPid);
        $this->assertNull($job->cancelRequestedAt);
        $this->assertNull($job->canceledAt);
        $this->assertSame('2025-06-01 10:00:00', $job->queuedAt);
        $this->assertSame('2025-06-01 10:00:05', $job->startedAt);
        $this->assertSame('2025-06-01 10:15:00', $job->finishedAt);
        $this->assertSame('2025-06-01 10:00:00', $job->createdAt);
        $this->assertSame('2025-06-01 10:15:00', $job->updatedAt);
    }

    public function testFromRowWithNullsAndEmpty(): void
    {
        $row = [
            'id'                  => 1,
            'task_key'             => 'simple-task',
            'status'              => 'queued',
            'percent'             => 0,
            'target_paths_json'   => null,
            'trigger_source'      => 'manual',
            'latest_log_line'     => null,
            'error_message'       => null,
            'result_total'        => 0,
            'result_processed'    => 0,
            'result_succeeded'    => 0,
            'result_failed'       => 0,
            'result_skipped'      => 0,
            'result_completed'    => 0,
            'worker_pid'          => null,
            'cancel_requested_at' => null,
            'canceled_at'         => null,
            'queued_at'           => '2025-01-01 00:00:00',
            'started_at'          => null,
            'finished_at'         => null,
            'created_at'          => '2025-01-01 00:00:00',
            'updated_at'          => '2025-01-01 00:00:00',
        ];

        $job = self::assertSucceeded(TaskJob::fromRow($row));

        $this->assertSame([], $job->targetPaths);
        $this->assertNull($job->latestLogLine);
        $this->assertNull($job->errorMessage);
        $this->assertNull($job->workerPid);
        $this->assertNull($job->cancelRequestedAt);
        $this->assertNull($job->canceledAt);
        $this->assertNull($job->startedAt);
        $this->assertNull($job->finishedAt);
        $this->assertSame(0, $job->scopeFileCount);
        // Absent options_json decodes to an empty override map.
        $this->assertSame([], $job->options);
    }

    public function testTypeCoercion(): void
    {
        $row = [
            'id'                  => '99',
            'task_key'             => 'convert-mp4',
            'status'              => 'running',
            'percent'             => '50',
            'target_paths_json'   => '[]',
            'trigger_source'      => 'batch',
            'latest_log_line'     => null,
            'error_message'       => null,
            'result_total'        => '10',
            'result_evaluated'    => '5',
            'result_changed'      => '4',
            'result_failed'       => '1',
            'result_skipped'      => '0',
            'result_matched'      => '2',
            'worker_pid'          => '9876',
            'cancel_requested_at' => null,
            'canceled_at'         => null,
            'queued_at'           => '2025-01-01',
            'started_at'          => null,
            'finished_at'         => null,
            'created_at'          => '2025-01-01',
            'updated_at'          => '2025-01-01',
        ];

        $job = self::assertSucceeded(TaskJob::fromRow($row));

        $this->assertSame(99, $job->id);
        $this->assertSame(50, $job->percent);
        $this->assertSame([], $job->targetPaths);
        $this->assertSame(10, $job->resultTotal);
        $this->assertSame(5, $job->resultEvaluated);
        $this->assertSame(4, $job->resultChanged);
        $this->assertSame(1, $job->resultFailed);
        $this->assertSame(0, $job->resultSkipped);
        $this->assertSame(2, $job->resultMatched);
        $this->assertSame(9876, $job->workerPid);
    }

    /**
     * The titles a person's decision queued a scan for are stored as [title id, folder] pairs,
     * because a key made only of digits turns into a number, and read back by title. A pair of
     * another shape is left out, and the run's task options leave the option out.
     */
    public function testTheDecidedTitlesRoundTripAsPairsAndStayOutOfTheTaskOptions(): void
    {
        $stored = TaskJob::decidedTitlesOption([4 => '/media/Movies/Heat (1995)']);

        $this->assertSame([[4, '/media/Movies/Heat (1995)']], $stored);
        $this->assertSame([4 => '/media/Movies/Heat (1995)'], TaskJob::decidedTitlesOf([TaskJob::DECIDED_TITLES_OPTION => [...$stored, [0, '/x'], ['5'], 'odd']]));
        $job = self::assertSucceeded(TaskJob::fromRow(['id' => 1, 'options_json' => '{"decided_titles":[[4,"/media/Movies/Heat (1995)"]],"dry_run":false}']));
        $this->assertSame(['dry_run' => false], $job->taskOptions());
    }

    /** A stored option is a JSON value, so a string or number spelling of true counts too. */
    public function testIsDryRunReadsTheDryRunOption(): void
    {
        $job = static fn(?string $options): TaskJob => self::assertSucceeded(TaskJob::fromRow(['id' => 1, 'options_json' => $options]));

        $this->assertTrue($job('{"dry_run":true}')->isDryRun());
        $this->assertTrue($job('{"dry_run":"1"}')->isDryRun());
        $this->assertTrue($job('{"dry_run":1}')->isDryRun());
        $this->assertFalse($job('{"dry_run":false}')->isDryRun());
        $this->assertFalse($job('{"dry_run":"0"}')->isDryRun());
        $this->assertFalse($job('{}')->isDryRun());
        $this->assertFalse($job(null)->isDryRun());
    }

    /**
     * A reader that asks only whether a run goes on, as the background runner does under its 128 MB,
     * pays for the text of the plan and not for its decoded entries, which take several times as much.
     */
    public function testARunReadFromItsRowHoldsItsPlanUndecodedUntilItIsAskedFor(): void
    {
        $entries = [];
        for ($i = 0; $i < 4000; $i++) {
            $entries[] = ['media_file_id' => $i, 'path' => '/media/Series/Show/Season 01/Episode ' . $i . '.mkv', 'new_path' => '/media/Anime/Show/Season 01/Episode ' . $i . '.mkv'];
        }
        $plan = ['version' => 1, 'entries' => $entries];
        $row = ['id' => 5, 'task_key' => 'move', 'status' => 'running', 'plan_json' => json_encode($plan, JSON_THROW_ON_ERROR)];
        unset($entries);

        $before = memory_get_usage();
        $job = TaskJob::fromRow($row)->getValue();
        $held = memory_get_usage() - $before;

        self::assertLessThan(strlen($row['plan_json']), $held, 'the row of the run already holds the text');
        self::assertSame($plan, $job->plan());
    }

    /** A launch, a retry, and an undo each ask for the plan several times, and one decode answers them all. */
    public function testThePlanOfARunIsDecodedOnce(): void
    {
        $entries = array_map(static fn(int $id): array => ['media_file_id' => $id, 'path' => '/media/Show/' . $id . '.mkv'], range(1, 4000));
        $job = TaskJob::fromRow(['id' => 5, 'task_key' => 'move', 'status' => 'queued', 'plan_json' => json_encode(['entries' => $entries], JSON_THROW_ON_ERROR)])->getValue();
        $first = $job->plan();

        $before = memory_get_usage();
        $again = $job->withOptions(['a' => 1])->plan();

        self::assertSame($first, $again);
        self::assertLessThan(10_000, memory_get_usage() - $before, 'a second array of the entries would take hundreds of kilobytes');
    }

    /** A plan that cannot be read still names the column, whenever the run is read. */
    public function testARunWhosePlanIsNoListNamesTheProblem(): void
    {
        foreach (['{"entries": [', '"text"'] as $stored) {
            $read = TaskJob::fromRow(['id' => 5, 'task_key' => 'move', 'status' => 'queued', 'plan_json' => $stored]);

            self::assertTrue($read->isSuccess(), $stored);
            self::assertStringContainsString('plan_json', $read->getMessage(), $stored);
            self::assertSame([], $read->getValue()->plan(), $stored);
        }
        self::assertSame([], TaskJob::fromRow(['id' => 5, 'task_key' => 'move', 'status' => 'queued', 'plan_json' => null])->getValue()->plan());
    }
}
