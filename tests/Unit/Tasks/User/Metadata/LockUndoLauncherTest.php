<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Metadata;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaServer\MetadataLocks\FieldLockRepository;
use App\MediaServer\MetadataLocks\LockedCounts;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\User\Metadata\LockMetadataInPlex;
use App\Tasks\User\Metadata\LockUndoLauncher;
use App\Tasks\User\Metadata\UnlockMetadataInPlex;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Tasks\TaskKeys;

/** Undo Lock runs Unlock over the series one run locked, and over that run's locks alone. */
final class LockUndoLauncherTest extends TestCase
{
    use AssertsResults;

    /** @var list<array<array-key, mixed>> */
    private array $launched = [];

    public function testItLaunchesUnlockOverTheRunsSeriesWhateverTheSavedDefaultsAre(): void
    {
        $payload = self::assertSucceeded($this->launcher()->launch(41));

        self::assertSame([7, 2], [$payload['job_id'], $payload['undone_series']]);
        self::assertSame([[
            'task_key'       => TaskKeys::of(UnlockMetadataInPlex::class),
            'target_paths'   => ['/tv/A', '/tv/B'],
            'options'        => ['undo_of_run' => 41, 'unlock_titles' => true, 'unlock_summaries' => true, 'dry_run' => false],
            'trigger_source' => 'manual',
        ]], $this->launched);
    }

    public function testARunThatLockedNothingOrIsNotOverHasNoUndo(): void
    {
        foreach ([
            'locked nothing'     => $this->launcher(taskKey: TaskKeys::of(UnlockMetadataInPlex::class)),
            'is still running'   => $this->launcher(status: 'running'),
            'has no locks'       => $this->launcher(counts: []),
            'is in the library'  => $this->launcher(folders: []),
        ] as $says => $launcher) {
            $refused = $launcher->launch(41);
            self::assertTrue($refused->isFailure());
            self::assertStringContainsString($says, $refused->getMessage());
        }
        self::assertSame([], $this->launched);
    }

    /**
     * @param array<int, LockedCounts>|null $counts
     * @param list<string> $folders
     */
    private function launcher(?string $taskKey = null, string $status = 'completed', ?array $counts = null, array $folders = ['/tv/A', '/tv/B']): LockUndoLauncher
    {
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('getById')->willReturn(TaskJob::fromRow(['id' => 41, 'task_key' => $taskKey ?? TaskKeys::of(LockMetadataInPlex::class), 'status' => $status]));
        $records = self::createStub(FieldLockRepository::class);
        $records->method('countsOfRuns')->willReturn(Result::successWithArray($counts ?? [41 => new LockedCounts(2, 0, 3, 3, ['episode' => 3])]));
        $records->method('titlePathsOfRun')->willReturn(Result::successWithArray($folders));
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(function (array $input): Result {
            $this->launched[] = $input;

            return Result::successWithArray(['job_id' => 7]);
        });

        return new LockUndoLauncher($jobs, $records, $handler, new TaskRegistry(), new ResultHandler(new SpyLogger()));
    }
}
