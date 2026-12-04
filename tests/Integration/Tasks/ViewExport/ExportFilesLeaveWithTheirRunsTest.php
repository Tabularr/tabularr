<?php

declare(strict_types=1);

namespace Tests\Integration\Tasks\ViewExport;

use App\Config\AppDataRoot;
use App\Tasks\Housekeeping\JobsPruner;
use App\Tasks\System\ViewExport\ViewCsvFile;
use App\Web\Controllers\TasksController;
use App\Web\Http\Request;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * The file an Export Table View as CSV run saves under the data root's exports folder belongs to its run,
 * so it leaves the disk when Delete Runs or Prune History and Logs takes the run, and stays
 * while the run stays.
 */
final class ExportFilesLeaveWithTheirRunsTest extends ControllerDatabaseTest
{
    public function testDeletingARunRemovesTheFileItsExportSaved(): void
    {
        $this->insert('jobs', ['id' => 5, 'task_key' => 'bb3ab062', 'status' => 'completed']);
        $this->insert('jobs', ['id' => 6, 'task_key' => 'bb3ab062', 'status' => 'completed']);
        $this->saveExport(5);
        $this->saveExport(6);

        $response = $this->service(TasksController::class)->bulkDelete(
            new Request('POST', '/ui/tasks/bulk-delete', [], [], ['job_ids' => ['5']]),
        );

        self::assertSame(1, $this->responseValue($response, 'data.deleted'));
        self::assertFileDoesNotExist(ViewCsvFile::path(5));
        self::assertFileExists(ViewCsvFile::path(6), 'A run that stays keeps its file.');
    }

    public function testPruningOldRunsRemovesTheFilesTheirExportsSaved(): void
    {
        $this->insert('jobs', ['id' => 7, 'task_key' => 'bb3ab062', 'status' => 'completed', 'finished_at' => '2020-01-01 00:00:00']);
        $this->insert('jobs', ['id' => 8, 'task_key' => 'bb3ab062', 'status' => 'completed', 'finished_at' => gmdate('Y-m-d H:i:s')]);
        $this->saveExport(7);
        $this->saveExport(8);
        file_put_contents(AppDataRoot::exportsDir() . '/notes.csv', "a\r\n");

        $pruned = $this->service(JobsPruner::class)->run();

        self::assertTrue($pruned->isSuccess(), $pruned->getMessage());
        self::assertSame(1, $pruned->getValue());
        self::assertFileDoesNotExist(ViewCsvFile::path(7));
        self::assertFileExists(ViewCsvFile::path(8), 'A recent run keeps its file.');
        self::assertFileExists(AppDataRoot::exportsDir() . '/notes.csv', 'A file no run saved is not touched.');
    }

    private function saveExport(int $jobId): void
    {
        if (!is_dir(AppDataRoot::exportsDir())) {
            mkdir(AppDataRoot::exportsDir());
        }
        file_put_contents(ViewCsvFile::path($jobId), "title\r\nExample\r\n");
    }
}
