<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V340CopiesMatchedAgain;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Database\EpisodeMapOnTheProviderRow;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V340CopiesMatchedAgain.php
 *
 * 681 3 A-COPY-FROM-BEFORE-THE-UPDATE-WAITS-FOR-ITS-SERIES-TO-CHANGE: V340 clears the episode map key
 * of each series a media item of which holds two live video files, on every provider row, so Rebuild
 * Episode Matches builds those series alone again after the update. A series whose second file is a
 * subtitle, or was deleted, keeps its key, and no match changes.
 */
final class V340CopiesMatchedAgainTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string NOW = '2026-12-16 00:00:00';

    private MainDatabase $main;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('copies-matched-again');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $logger = self::createStub(LoggerInterface::class);
        $this->main = new MainDatabase(new SystemMonotonicClock(), $config, $logger);
        $this->db = $this->main->getDb();
        (new CurrentSchema($this->main, new SchemaDdlOperations($this->main, $logger)))->create();
        // The step was written against the provider row that held the episode map's key until V373.
        EpisodeMapOnTheProviderRow::main($this->db);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTheStepClearsTheKeyOfEachSeriesWhoseItemHoldsTwoVideoFilesAndNoOther(): void
    {
        // Series 1 holds a 1080p and a 720p file of one episode, series 2 a file and its subtitle, and series 3 a copy that was deleted.
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, 'tmdb-3', 'TMDB', 'themoviedb'), (4, 'tvdb-4', 'TheTVDB', 'thetvdb')");
        $second = [1 => ['mp4', null], 2 => ['srt', null], 3 => ['MKV', "'" . self::NOW . "'"]];
        foreach ($second as $id => [$extension, $deleted]) {
            $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES ({$id}, 'Show {$id}', '/tv/Show {$id}', 'series', '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES ({$id}, {$id}, '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ({$id}0, {$id}, '/tv/Show {$id}/a.mkv', 'a.mkv', 'mkv', 1, 1, '" . self::NOW . "')");
            $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at) VALUES ({$id}1, {$id}, '/tv/Show {$id}/b.{$extension}', 'b.{$extension}', '{$extension}', 1, 1, '" . self::NOW . "', " . ($deleted ?? 'NULL') . ')');
            foreach ([['themoviedb', 3], ['thetvdb', 4]] as [$service, $connection]) {
                $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, episode_map_key, created_at, updated_at)
                    VALUES ({$id}, {$connection}, '{$service}', '{$id}', 'source_id', 'v11:key{$id}', '" . self::NOW . "', '" . self::NOW . "')");
            }
        }
        $step = new V340CopiesMatchedAgain();
        self::assertSame(340, $step->targetVersion());

        self::assertTrue($this->apply($step));
        self::assertSame([[1, null], [1, null], [2, 'v11:key2'], [2, 'v11:key2'], [3, 'v11:key3'], [3, 'v11:key3']], $this->keys());

        self::assertTrue($this->apply($step), 'A second run changes nothing more.');
        self::assertSame([[1, null], [1, null], [2, 'v11:key2'], [2, 'v11:key2'], [3, 'v11:key3'], [3, 'v11:key3']], $this->keys());
    }

    /** @return list<array{int, string|null}> */
    private function keys(): array
    {
        $result = $this->db->query('SELECT media_title_id, episode_map_key FROM metadataprovider_titles ORDER BY media_title_id, connection_id');
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = [RowCast::int($row[0]), RowCast::nullableString($row[1])];
        }

        return $rows;
    }

    private function apply(V340CopiesMatchedAgain $step): bool
    {
        $logger = self::createStub(LoggerInterface::class);

        return $step->apply($this->db, new SchemaDdlOperations($this->main, $logger), $logger)->isSuccess();
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }
}
