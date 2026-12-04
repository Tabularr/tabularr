<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Libraries;

use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Models\ResultSubtype;
use App\Library\Libraries\WorkFolderSummary;
use App\Library\Libraries\WorkFolderSummaryRepository;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\Tasks\TaskKeys;

/** Pins work folder selection and last use with an in-memory runtime schema. */
final class WorkFolderSummaryRepositoryTest extends LibraryMutationDatabaseTest
{
    public function testSummariesExcludeRemovedPathsAndFilesAndRetainBothUseSources(): void
    {
        $this->exec("ATTACH DATABASE ':memory:' AS runtime");
        (new RuntimeSchema())->ensure($this->db);
        $this->exec("INSERT INTO libraries (id, config_key, name, kind) VALUES
            (1, 'work-a', 'alpha', 'work_folder'), (2, 'work-z', 'Zebra', 'work_folder'),
            (3, 'library', 'Library', 'library'), (4, 'removed', 'Removed', 'work_folder'),
            (5, 'removed-path', 'Removed path', 'work_folder')");
        $this->exec("INSERT INTO library_paths (id, library_id, path) VALUES
            (1, 1, '/work/a'), (2, 2, '/work/z'), (3, 3, '/media'), (4, 4, '/old'), (5, 5, '/old-path')");
        $this->exec("UPDATE libraries SET deleted_at = '2026-01-01 00:00:00' WHERE id = 4");
        $this->exec("UPDATE library_paths SET deleted_at = '2026-01-01 00:00:00' WHERE id = 5");
        $this->exec("INSERT INTO media_files (id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            VALUES (1, 1, '/work/a/a.srt', 'a.srt', 'srt', 1, 1, '2026-01-01 00:00:00'),
                   (2, 1, '/work/a/b.srt', 'b.srt', 'srt', 1, 1, '2026-01-01 00:00:00'),
                   (3, 2, '/work/z/a.srt', 'a.srt', 'srt', 1, 1, '2026-01-01 00:00:00')");
        $this->exec("UPDATE media_files SET deleted_at = '2026-01-01 00:00:00' WHERE id = 2");
        $this->exec("INSERT INTO task_processed_files (task_key, media_file_id, status, updated_at)
            VALUES ('" . TaskKeys::of(CleanSubtitleFiles::class) . "', 1, 'success', '2026-01-03 00:00:00'), ('" . TaskKeys::of(CleanSubtitleFiles::class) . "', 2, 'success', '2026-01-09 00:00:00')");
        $this->exec("INSERT INTO jobs (id, task_key, status, started_at, created_at) VALUES
            (1, 'clean', 'completed', '2026-01-02 00:00:00', '2026-01-01 00:00:00'),
            (2, 'clean', 'queued', NULL, '2026-01-04 00:00:00')");
        $this->exec('INSERT INTO runtime.job_listed_files (job_id, seq, media_file_id, state)
            VALUES (1, 1, 1, 3), (1, 2, 2, 3), (2, 1, 3, 0)');

        self::assertEquals([
            new WorkFolderSummary(1, 'work-a', 'alpha', '/work/a', 1, '2026-01-03 00:00:00'),
            new WorkFolderSummary(2, 'work-z', 'Zebra', '/work/z', 1, '2026-01-04 00:00:00'),
        ], self::assertSucceeded($this->repository()->listSummaries()));
    }

    public function testMissingRuntimeSchemaReturnsADatabaseFailure(): void
    {
        self::assertSame(ResultSubtype::DatabaseFailure, $this->repository()->listSummaries()->getSubtype());
    }

    private function repository(): WorkFolderSummaryRepository
    {
        return new WorkFolderSummaryRepository($this->main, $this->factory, $this->logger);
    }
}
