<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Controllers;

use App\Config\SettingsRegistry;
use App\Tasks\User\Convert\EditTracks;
use App\Web\Controllers\TasksController;
use App\Web\Http\Request;
use Tests\Support\Tasks\ListsSeededJobFiles;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * The folder task totals a media table's folder rows ask for, over a migrated library.
 *
 * Mirrors: src/Web/Controllers/TasksController.php
 */
final class TasksControllerFolderTotalsTest extends ControllerDatabaseTest
{
    use ListsSeededJobFiles;
    public function testItAnswersTheRunsTotalsWithItsTaskLabel(): void
    {
        $this->insert('jobs', ['id' => 7, 'task_key' => TaskKeys::of(EditTracks::class), 'status' => 'running']);
        $this->insert('runtime.job_files', ['job_id' => 7, 'media_file_id' => 1, 'status' => 'evaluated']);
        $this->insert('runtime.job_files', ['job_id' => 7, 'media_file_id' => 3, 'status' => 'queued']);
        $this->listSeededJobFiles($this->db);
        $folder = $this->libraryPath . '/Example';

        $this->assertJsonResponse($this->folderTotals(7, ['folders' => [$folder, $this->libraryPath], 'subtree' => false]), 200, [
            'ok'   => true,
            'data' => [
                'task_label'  => 'Edit Tracks',
                'active'      => true,
                'too_large'   => false,
                'holds_files' => true,
                'folders'     => [$folder => ['total' => 2, 'finished' => 1, 'failed' => 0]],
            ],
        ]);
    }

    public function testARunWithNoFilesInTheFoldersAnswersAnEmptyObject(): void
    {
        $this->insert('jobs', ['id' => 7, 'task_key' => TaskKeys::of(EditTracks::class), 'status' => 'completed']);

        $response = $this->folderTotals(7, ['folders' => [$this->libraryPath]]);

        self::assertSame([200, true, false], [
            $response->getStatusCode(),
            str_contains($response->getBody(), '"folders":{}'),
            $this->responseValue($response, 'data.active'),
        ]);
    }

    public function testAMissingRunIsNotFound(): void
    {
        self::assertSame(404, $this->folderTotals(404, ['folders' => [$this->libraryPath]])->getStatusCode());
    }

    public function testTooManyFoldersAreRefused(): void
    {
        $folders = array_map(static fn(int $i): string => '/media/' . $i, range(0, SettingsRegistry::FOLDER_TASK_TOTAL_MAX_FOLDERS));

        $this->assertJsonResponse($this->folderTotals(7, ['folders' => $folders]), 422, ['ok' => false, 'error' => 'Too many folders.']);
    }

    /** The page asks in parts no larger than the cap, so a deep tree still gets its totals. */
    public function testThePageAsksInPartsTheCapAccepts(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/js/app/folder-task-totals.js');

        if (preg_match('/const FOLDERS_PER_REQUEST = (\d+);/', $source, $match) !== 1) {
            self::fail('folder-task-totals.js declares no FOLDERS_PER_REQUEST.');
        }
        self::assertSame(SettingsRegistry::FOLDER_TASK_TOTAL_MAX_FOLDERS, (int) $match[1]);
    }

    /** @param array<string, mixed> $body */
    private function folderTotals(int $jobId, array $body): \App\Web\Http\Response
    {
        $request = new Request('POST', '/ui/tasks/' . $jobId . '/folder-totals', body: $body, routeParams: ['id' => (string) $jobId]);

        return $this->service(TasksController::class)->folderTotals($request);
    }
}
