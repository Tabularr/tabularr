<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Progress;

use App\Core\Progress\StageSnapshot;
use App\Tasks\Execution\Support\StepStages;
use App\Tasks\Execution\Support\TaskProgressReporter;
use PHPUnit\Framework\TestCase;

/** The list of what a run could not do rides the stored checklist and keeps its first rows. */
final class StageSnapshotFailedTest extends TestCase
{
    public function testTheListSurvivesTheStoredCopyAndAnUnfamiliarOneIsDropped(): void
    {
        $failed = ['title' => 'Marks Not Restored', 'columns' => ['Episode', 'Account', 'Why'], 'rows' => [['S01E01', 'Robin', 'The server did not keep it.']], 'more' => 0];
        $stored = (string) json_encode((new StageSnapshot([], '', [], $failed))->toArray());

        self::assertSame($failed, StageSnapshot::fromJson($stored, $problem)->failed);
        self::assertArrayNotHasKey('failed', (new StageSnapshot([]))->toArray(), 'A run with nothing failed stores no list.');
        self::assertSame([], StageSnapshot::fromArray(['stages' => [], 'failed' => 'not a list'])->failed);
    }

    public function testAStepListKeepsItsFirstRowsAndCountsTheRest(): void
    {
        $steps = StepStages::declare(['Restore marks'], self::createStub(TaskProgressReporter::class));
        $rows = array_map(static fn(int $row): array => ['S01E' . $row, 'Robin', 'The server did not keep it.'], range(1, StepStages::FAILED_ROWS + 3));

        $steps->listFailed('Marks Not Restored', ['Episode', 'Account', 'Why'], $rows);

        $failed = $steps->snapshot()->failed;
        self::assertCount(StepStages::FAILED_ROWS, $failed['rows'] ?? []);
        self::assertSame(3, $failed['more'] ?? null);
    }
}
