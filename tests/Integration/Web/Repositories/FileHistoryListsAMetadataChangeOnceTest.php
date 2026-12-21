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
use App\Web\Repositories\FileHistoryIdentities;
use App\Web\Repositories\FileHistoryRepository;
use App\Web\Repositories\FolderEventsRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A run that changed only the records about a file, such as Record File Checksums, writes the
 * change's own row and no row of the run beside it, and that row carries the run's sentence. File
 * History lists the run once, with its sentence, after the run's own rows are pruned, and the
 * folder's history still names the change by its detail rather than by the run's sentence.
 */
final class FileHistoryListsAMetadataChangeOnceTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    private MainDatabase $main;
    private LoggerInterface $logger;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('history-metadata-once');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $this->logger = self::createStub(LoggerInterface::class);
        $this->main = new MainDatabase(new SystemMonotonicClock(), $config, $this->logger);
        $db = $this->main->getDb();
        (new CurrentSchema($this->main, new SchemaDdlOperations($this->main, $this->logger)))->create();
        self::assertSucceeded((new RuntimeDatabase($this->logger, $dir))->ensureAttached($db));
        $then = '2026-12-01 10:00:00';
        foreach ([
            "INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'Show', '/m/Show', 'series', '{$then}', '{$then}')",
            "INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES (1, 1, 'media', '{$then}', '{$then}')",
            "INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, edge_hash, created_at)
                VALUES (1, 1, '/m/Show/Show E01.mkv', 'Show E01.mkv', 'mkv', 100, 1, 'A', '{$then}')",
            "INSERT INTO jobs (id, task_key, status, created_at) VALUES (9, '1ef99d2f', 'completed', '2026-12-02 10:00:00')",
            "INSERT INTO media_file_events (media_file_id, new_media_file_id, job_id, task_key, kind, details_json, created_at)
                VALUES (1, NULL, 9, '1ef99d2f', 'checksum_recorded', '{\"detail\":\"xxh128 ab12\",\"summary\":\"Recorded the checksum\"}', '2026-12-02 10:00:00')",
            "INSERT INTO \"runtime\".\"job_listed_files\" (job_id, seq, media_file_id, state) VALUES (9, 1, 1, 3)",
        ] as $sql) {
            self::assertTrue($db->exec($sql), $db->lastErrorMsg());
        }
    }

    public function testFileHistoryListsTheRunOnceWithItsSentence(): void
    {
        $history = new FileHistoryRepository(new SystemMonotonicClock(), $this->main, $this->logger, new SqliteRunnerFactory(), new FileHistoryIdentities($this->main, $this->logger, new SqliteRunnerFactory()));

        $rows = array_map(
            static fn(array $row): array => [$row['task_job_id'], $row['result_status'], $row['report_summary']],
            self::assertSucceeded($history->fetchFileHistoryByMediaFileId(1))['task_rows'],
        );

        self::assertSame([[9, 'checksum_recorded', 'Recorded the checksum']], $rows);
    }

    public function testTheFoldersHistoryNamesTheChangeByItsDetail(): void
    {
        $changes = self::assertSucceeded((new FolderEventsRepository($this->main, $this->logger, new SqliteRunnerFactory()))->changes([1]));

        self::assertCount(1, $changes);
        self::assertSame('xxh128 ab12', $changes[0]->detail);
    }
}
