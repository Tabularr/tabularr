<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\System\LibraryScanSystemTask;
use App\Tasks\User\Manage\JoinVideoParts;
use App\Tasks\User\Metadata\WritePlexmatchFiles;
use App\Tasks\User\Rename\RenameFilesInMediaManager;
use App\Web\Presenters\SeriesRun;
use App\Web\Services\SeriesRuns;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\Support\LibraryMutationDatabaseTest;

/** The runs a series' card names, read from the runs' own records in the real schema. */
#[CoversClass(SeriesRuns::class)]
final class SeriesRunsTest extends LibraryMutationDatabaseTest
{
    private const array FOLDERS = [1 => '/tv/Some Show', 2 => '/tv/Some Show 2'];

    /** A run is named on the card of the series whose folder or files it was started on, from its queue to its end, and on no other. */
    public function testARunIsNamedOnItsOwnSeriesUntilItEnds(): void
    {
        $this->job(1, RenameFilesInMediaManager::class, 'running', ['/tv/Some Show/Season 01/S01E01.mkv', '/tv/Some Show/Season 01/S01E02.mkv']);
        $this->job(2, JoinVideoParts::class, 'queued', ['/tv/Some Show/Season 01/S01E01 - part1.mkv']);
        $this->job(3, WritePlexmatchFiles::class, 'queued', ['/tv/Some Show 2']);
        $this->job(4, RenameFilesInMediaManager::class, 'completed', ['/tv/Some Show 2']);

        $runs = $this->runs()->of(self::FOLDERS);

        self::assertSame([[1, false], [2, true]], array_map(static fn(SeriesRun $run): array => [$run->jobId, $run->waits], $runs[1]));
        self::assertSame([[3, true]], array_map(static fn(SeriesRun $run): array => [$run->jobId, $run->waits], $runs[2]));
        self::assertStringContainsString('role="status" data-card-run="1"', $runs[1][0]->html());
        self::assertStringContainsString('Rename Files in Media Manager</span> is running for this series.', $runs[1][0]->html());
        self::assertStringContainsString('Join Video Parts</span> is queued for this series.', $runs[1][1]->html());

        $this->exec("UPDATE jobs SET status = 'failed' WHERE id = 1");
        self::assertSame([2], array_map(static fn(SeriesRun $run): int => $run->jobId, $this->runs()->of(self::FOLDERS)[1]), 'A run that failed has ended too.');
    }

    /** A preview renames nothing, and a run whose start time is ahead is not supposed to run yet. A run on the library or on a folder above covers each series. */
    public function testAPreviewAndARunThatWaitsForItsStartTimeAreNotNamedAndARunOnTheLibraryIs(): void
    {
        $this->job(1, RenameFilesInMediaManager::class, 'running', ['/tv/Some Show'], '{"dry_run":true}');
        $this->job(2, RenameFilesInMediaManager::class, 'queued', ['/tv/Some Show']);
        $this->exec("UPDATE jobs SET not_before = datetime('now', '+1 hour') WHERE id = 2");
        self::assertSame([], $this->runs()->of(self::FOLDERS));

        $this->job(3, RenameFilesInMediaManager::class, 'running', []);
        $this->job(4, RenameFilesInMediaManager::class, 'running', ['/tv']);
        self::assertSame([1 => [3, 4], 2 => [3, 4]], array_map(static fn(array $runs): array => array_map(static fn(SeriesRun $run): int => $run->jobId, $runs), $this->runs()->of(self::FOLDERS)));
    }

    /** The reads of a rename follow its run, unless the run asks the media servers nothing, and those of a rename a scan found follow the scan. */
    public function testTheStartOfARenameAndOfAScanAreReadApart(): void
    {
        $this->job(1, RenameFilesInMediaManager::class, 'running', ['/tv/Some Show'], '{"ask_connections_to_rescan":false}');
        $this->job(2, WritePlexmatchFiles::class, 'running', ['/tv/Some Show']);
        self::assertSame([], $this->runs()->renamingSince(self::FOLDERS));
        self::assertSame([], $this->runs()->scanningSince(self::FOLDERS));

        $this->job(3, RenameFilesInMediaManager::class, 'running', ['/tv/Some Show']);
        $this->job(4, LibraryScanSystemTask::class, 'running', []);
        self::assertSame([1], array_keys($this->runs()->renamingSince(self::FOLDERS)));
        self::assertSame([1, 2], array_keys($this->runs()->scanningSince(self::FOLDERS)));
    }

    /** @param list<string> $paths */
    private function job(int $id, string $taskClass, string $status, array $paths, string $options = '{}'): void
    {
        $registry = new TaskRegistry();
        $key = $taskClass === LibraryScanSystemTask::class ? $registry->scanFamily()[0]->getKey() : $registry->keyFor($taskClass);
        $started = $status === 'queued' ? 'NULL' : "'" . DbClock::now() . "'";
        $this->exec("INSERT INTO jobs (id, task_key, status, options_json, started_at) VALUES ({$id}, '{$key}', '{$status}', '{$options}', {$started})");
        $this->paths($id, $paths);
    }

    /** @param list<string> $paths */
    private function paths(int $jobId, array $paths): void
    {
        if ($paths !== []) {
            $json = json_encode($paths, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $count = count($paths);
            $this->exec("INSERT INTO job_inputs (job_id, target_paths_json) VALUES ({$jobId}, '{$json}')");
            $this->exec("UPDATE jobs SET target_count = {$count} WHERE id = {$jobId}");
        }
    }

    private function runs(): SeriesRuns
    {
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishEvent')->willReturn(Result::success());
        $handler = new ResultHandler($this->logger);

        return new SeriesRuns(new TaskJobRepository(new SystemMonotonicClock(), $this->main, $this->factory, $this->logger, $handler, new TaskRegistry()), new TaskRegistry(), $publisher, $handler);
    }
}
