<?php

declare(strict_types=1);

namespace Tests\Integration\Tasks\Jobs;

use App\Config\SettingsRegistry;
use App\Tasks\Jobs\FolderTaskTotals;
use App\Tasks\Jobs\JobFolderProgressRepository;
use App\Tasks\User\Convert\EditTracks;
use Tests\Support\Tasks\ListsSeededJobFiles;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * A run's totals per folder, read from `runtime.job_listed_files` over a migrated library: a title with
 * two season folders and a Specials folder, one file each run leaves queued, and another run.
 *
 * Mirrors: src/Tasks/Jobs/JobFolderProgressRepository.php
 */
final class JobFolderProgressRepositoryTest extends ControllerDatabaseTest
{
    use ListsSeededJobFiles;
    private string $show;

    protected function setUp(): void
    {
        parent::setUp();
        $this->show = $this->libraryPath . '/Show';
        $files = [
            10 => '/Season 01/a.mkv', 11 => '/Season 01/b.mkv', 12 => '/Season 01/c.mkv',
            20 => '/Season 02/a.mkv', 21 => '/Season 02/b.mkv',
            30 => '/Specials/a.mkv',
        ];
        foreach ($files as $id => $path) {
            $this->seedFile($id, 1, $this->show . $path);
        }
        $this->insert('jobs', ['id' => 7, 'task_key' => TaskKeys::of(EditTracks::class), 'status' => 'running']);
        $this->insert('jobs', ['id' => 8, 'task_key' => TaskKeys::of(EditTracks::class), 'status' => 'completed']);
        foreach ([10 => 'evaluated', 11 => 'failed', 12 => 'processing', 20 => 'skipped', 21 => 'queued'] as $fileId => $status) {
            $this->insert('runtime.job_files', ['job_id' => 7, 'media_file_id' => $fileId, 'status' => $status]);
        }
        $this->insert('runtime.job_files', ['job_id' => 8, 'media_file_id' => 30, 'status' => 'evaluated']);
        $this->listSeededJobFiles($this->db);
    }

    public function testAFolderCountsTheRunsFilesInItsOwnDirectory(): void
    {
        $totals = $this->totals(7, [$this->show . '/Season 01', $this->show . '/Season 02', $this->show . '/Specials', $this->show], false);

        self::assertSame([
            $this->show . '/Season 01' => ['total' => 3, 'finished' => 2, 'failed' => 1],
            $this->show . '/Season 02' => ['total' => 2, 'finished' => 1, 'failed' => 0],
        ], $totals->byFolder);
        self::assertSame([TaskKeys::of(EditTracks::class), true, false, true], [$totals->taskKey, $totals->active, $totals->tooLarge, $totals->holdsFiles]);
    }

    public function testATreeFolderCountsItsWholeSubtree(): void
    {
        $totals = $this->totals(7, [$this->show, $this->libraryPath, $this->show . '/Specials'], true);

        self::assertSame([
            $this->show => ['total' => 5, 'finished' => 3, 'failed' => 1],
            $this->libraryPath => ['total' => 5, 'finished' => 3, 'failed' => 1],
        ], $totals->byFolder);
    }

    public function testAnotherRunsFilesStayOut(): void
    {
        $totals = $this->totals(8, [$this->show . '/Season 01', $this->show . '/Specials'], false);

        self::assertSame([$this->show . '/Specials' => ['total' => 1, 'finished' => 1, 'failed' => 0]], $totals->byFolder);
        self::assertFalse($totals->active);
    }

    public function testARunOverTheCapReportsNoFolders(): void
    {
        $this->db->exec('BEGIN');
        $statement = $this->db->prepare('INSERT INTO "runtime"."job_files" (job_id, media_file_id, status) VALUES (9, :id, \'queued\')');
        self::assertNotFalse($statement);
        for ($id = 1000; $id <= 1000 + SettingsRegistry::FOLDER_TASK_TOTAL_MAX_JOB_FILES; $id++) {
            $statement->bindValue(':id', $id, SQLITE3_INTEGER);
            $statement->execute();
            $statement->reset();
        }
        $this->db->exec('COMMIT');
        $this->listSeededJobFiles($this->db);
        $this->insert('jobs', ['id' => 9, 'task_key' => TaskKeys::of(EditTracks::class), 'status' => 'running']);

        $totals = $this->totals(9, [$this->show . '/Season 01'], false);

        self::assertSame([true, []], [$totals->tooLarge, $totals->byFolder]);
    }

    /** A scan names files in its events and keeps no file list. */
    public function testARunWithNoFileListHoldsNoFiles(): void
    {
        $this->insert('jobs', ['id' => 10, 'task_key' => TaskKeys::of(EditTracks::class), 'status' => 'running']);

        $totals = $this->totals(10, [$this->show . '/Season 01'], false);

        self::assertSame([false, []], [$totals->holdsFiles, $totals->byFolder]);
    }

    public function testAMissingRunIsNotFound(): void
    {
        $result = $this->service(JobFolderProgressRepository::class)->folderTotals(404, [$this->show], false);

        self::assertTrue($result->isFileNotFoundFailure());
    }

    /** @param list<string> $folders */
    private function totals(int $jobId, array $folders, bool $subtree): FolderTaskTotals
    {
        $result = $this->service(JobFolderProgressRepository::class)->folderTotals($jobId, $folders, $subtree);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }
}
