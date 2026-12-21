<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Repositories;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\SystemMonotonicClock;
use App\Web\Api\V1\Resources\FileHistoryResource;
use App\Web\Repositories\FileHistoryIdentities;
use App\Web\Repositories\FileHistoryRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A run writes a file's event only when it changed the file, so an event that moved, renamed, or
 * trashed the file in place, or brought it back, is a change in File History, its tabs, and the API,
 * as the task monitor's row of the same run says, while a run that read the file and changed
 * nothing, which has no event, stays No Change.
 */
final class FileHistoryCountsAMoveAsAChangeTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    public function testAnEventThatMovedTheFileIsAChangeAndACheckThatChangedNothingIsNot(): void
    {
        $dir = $this->createTemporaryDirectory('history-move-change');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $logger = self::createStub(LoggerInterface::class);
        $main = new MainDatabase(new SystemMonotonicClock(), $config, $logger);
        $db = $main->getDb();
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        self::assertSucceeded((new RuntimeDatabase($logger, $dir))->ensureAttached($db));
        $then = '2026-12-01 10:00:00';
        foreach ([
            "INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'Show', '/m/Show', 'series', '{$then}', '{$then}')",
            "INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES (1, 1, 'media', '{$then}', '{$then}')",
            "INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, edge_hash, created_at)
                VALUES (1, 1, '/m/Show/Show E01.mkv', 'Show E01.mkv', 'mkv', 100, 1, 'A', '{$then}')",
            "INSERT INTO jobs (id, task_key, status, created_at) VALUES (7, 'move', 'completed', '2026-12-02 10:00:00')",
            "INSERT INTO jobs (id, task_key, status, created_at) VALUES (8, 'check', 'completed', '2026-12-03 10:00:00')",
            "INSERT INTO media_file_events (media_file_id, new_media_file_id, job_id, task_key, kind, details_json, created_at)
                VALUES (1, NULL, 7, 'move', 'evaluated', '{\"summary\":\"Moved back to /m/Show\"}', '2026-12-02 10:00:00')",
            "INSERT INTO \"runtime\".\"job_listed_files\" (job_id, seq, media_file_id, state) VALUES (8, 1, 1, 3)",
        ] as $sql) {
            self::assertTrue($db->exec($sql), $db->lastErrorMsg());
        }

        $history = new FileHistoryRepository(new SystemMonotonicClock(), $main, $logger, new SqliteRunnerFactory(), new FileHistoryIdentities($main, $logger, new SqliteRunnerFactory()));
        $rows = [];
        foreach (self::assertSucceeded($history->fetchFileHistoryByMediaFileId(1))['task_rows'] as $row) {
            self::assertNotNull($row['task_job_id'], 'Each row here is of a run.');
            $rows[$row['task_job_id']] = [$row['result_status'], $row['effect'], FileHistoryResource::state($row['result_status'], $row['effect'])];
        }
        ksort($rows);

        self::assertSame([7 => ['evaluated', 'changed', 'changed'], 8 => ['evaluated', null, 'unchanged']], $rows);
    }
}
