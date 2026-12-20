<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Repositories;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\FileLineageSplit;
use App\Core\Database\Migration\LineageStatements;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\SystemMonotonicClock;
use App\Web\Repositories\FileHistoryIdentities;
use App\Web\Repositories\FileHistoryRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Before each file had a line of versions of its own, one item held every file of a title no episode
 * was matched for. The update of such a library gives each file its own line, so the history of the
 * one episode still on the disk never lists the episodes that left it.
 */
final class FileHistoryOfAnUnlinkedItemTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    public function testTheEpisodesOneItemHeldKeepHistoriesOfTheirOwn(): void
    {
        $dir = $this->createTemporaryDirectory('unlinked-item');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $logger = self::createStub(LoggerInterface::class);
        $main = new MainDatabase(new SystemMonotonicClock(), $config, $logger);
        $db = $main->getDb();
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        self::assertSucceeded((new RuntimeDatabase($logger, $dir))->ensureAttached($db));
        $then = '2026-11-01 10:00:00';
        foreach ([
            "INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'Show', '/m/Show', 'series', '{$then}', '{$then}')",
            "INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES (1, 1, 'media', '{$then}', '{$then}')",
        ] as $sql) {
            self::assertTrue($db->exec($sql), $db->lastErrorMsg());
        }
        foreach ([
            1 => ['Show E01.mkv', 'A', $then, '2026-11-02 10:00:00', 'missing'],
            2 => ['Show E02.mkv', 'B', $then, '2026-11-03 10:00:00', 'missing'],
            3 => ['Show E03.mkv', 'C', $then, '2026-11-04 10:00:00', 'processed'],
            4 => ['Show E03 [v2].mkv', 'D', '2026-11-04 10:00:00', null, null],
        ] as $id => [$name, $content, $created, $deleted, $reason]) {
            self::assertTrue($db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, edge_hash, created_at, deleted_at, deleted_reason)
                VALUES ({$id}, 1, '/m/Show/{$name}', '{$name}', 'mkv', 100, 1, '{$content}', '{$created}', " . ($deleted === null ? 'NULL, NULL' : "'{$deleted}', '{$reason}'") . ')'), $db->lastErrorMsg());
        }
        $runner = new SqliteStatementRunner($db, $logger);
        self::assertSucceeded((new FileLineageSplit($runner, new LineageStatements($runner), sideFilesApart: false))->run('2026-12-01 10:00:00'));

        $history = new FileHistoryRepository(new SystemMonotonicClock(), $main, $logger, new SqliteRunnerFactory(), new FileHistoryIdentities($main, $logger, new SqliteRunnerFactory()));
        $own = [];
        foreach ([1, 2, 3, 4] as $id) {
            $files = self::assertSucceeded($history->fetchFileHistoryByMediaFileId($id))['files'];
            $own[$id] = array_column(array_filter($files, static fn(array $file): bool => $file['line'] === FileHistoryIdentities::OWN_LINE), 'id');
            sort($own[$id]);
        }

        self::assertSame([1 => [1], 2 => [2], 3 => [3, 4], 4 => [3, 4]], $own);
    }
}
