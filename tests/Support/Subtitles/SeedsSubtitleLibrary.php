<?php

declare(strict_types=1);

namespace Tests\Support\Subtitles;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use Tests\Support\MigrationStates;

/**
 * A library database built by the production {@see SchemaMigrator}, with helpers that seed a
 * title, its episode videos, their stored text tracks and runtimes, and indexed files.
 *
 * The subtitle inventory's behavior lives in its SQL joins, so its tests run against the
 * real schema rather than a double.
 */
trait SeedsSubtitleLibrary
{
    private string $libraryDbDir = '';
    /** @var list<MainDatabase> */
    private array $openedLibraryDatabases = [];
    private string $seededAt = '2026-09-27 10:00:00';

    private function libraryDatabase(string $dbDir): MainDatabase
    {
        $this->libraryDbDir = $dbDir;
        if (!is_dir($dbDir)) {
            mkdir($dbDir, 0777, true);
        }
        $database = $this->openLibraryDatabase();

        $runtime = self::createStub(RuntimeDatabase::class);
        $runtime->method('ensureAttached')->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));
        $cache = self::createStub(CacheSchema::class);
        $cache->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));

        (new SchemaMigrator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->openLibraryDatabase(),
            self::createStub(LoggerInterface::class),
            $runtime,
            $cache,
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        ))->migrate();

        return $database;
    }

    private function openLibraryDatabase(): MainDatabase
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->libraryDbDir);

        $database = new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
        $this->openedLibraryDatabases[] = $database;

        return $database;
    }

    /** Close every connection this trait opened, so the temporary directory can be removed. */
    private function closeLibraryDatabases(): void
    {
        foreach ($this->openedLibraryDatabases as $database) {
            $database->close();
        }
        $this->openedLibraryDatabases = [];
    }

    /**
     * A title and its one season.
     *
     * @return array{0: int, 1: int} the title id and the volume id
     */
    private function seedShow(SqliteConnection $db, string $name, string $titlePath, int $season = 1): array
    {
        $this->insert($db, 'media_titles', ['title' => $name, 'title_path' => $titlePath, 'kind' => 'series', 'created_at' => $this->seededAt, 'updated_at' => $this->seededAt]);
        $titleId = (int) $db->lastInsertRowID();
        $this->insert($db, 'media_volumes', ['media_title_id' => $titleId, 'number' => $season, 'created_at' => $this->seededAt, 'updated_at' => $this->seededAt]);

        return [$titleId, (int) $db->lastInsertRowID()];
    }

    /**
     * A video linked to one or more episodes of a season, or to none when `$episodes` is
     * empty. Returns the `media_files` id.
     *
     * @param array{0: int, 1: int} $show
     * @param list<int> $episodes
     */
    private function seedVideo(SqliteConnection $db, array $show, string $path, array $episodes, string $episodeName = '', int $size = 1000, int $mtime = 1_700_000_000): int
    {
        [$titleId, $volumeId] = $show;
        $this->insert($db, 'media_items', ['media_title_id' => $titleId, 'created_at' => $this->seededAt, 'updated_at' => $this->seededAt]);
        $itemId = (int) $db->lastInsertRowID();
        foreach ($episodes as $position => $number) {
            $this->insert($db, 'media_entries', ['media_volume_id' => $volumeId, 'media_title_id' => $titleId, 'number' => $number, 'name' => $episodeName, 'created_at' => $this->seededAt, 'updated_at' => $this->seededAt]);
            $this->insert($db, 'media_entry_items', ['media_entry_id' => (int) $db->lastInsertRowID(), 'media_item_id' => $itemId, 'media_title_id' => $titleId, 'position' => $position + 1, 'created_at' => $this->seededAt]);
        }

        return $this->seedFile($db, $path, $itemId, $size, $mtime);
    }

    /** An indexed file with no identity of its own, such as a subtitle. Returns its id. */
    private function seedFile(SqliteConnection $db, string $path, ?int $itemId = null, int $size = 10, int $mtime = 1_700_000_000, ?string $deletedAt = null): int
    {
        $this->insert($db, 'media_files', [
            'media_item_id' => $itemId,
            'file_path' => $path,
            'filename' => basename($path),
            'file_extension' => strtolower(pathinfo($path, PATHINFO_EXTENSION)),
            'file_size' => $size,
            'file_mtime' => $mtime,
            'created_at' => $this->seededAt,
            'deleted_at' => $deletedAt,
        ]);

        return (int) $db->lastInsertRowID();
    }

    /** @param array<string, int|string|null> $columns */
    private function seedTextTrack(SqliteConnection $db, int $videoId, array $columns): void
    {
        $this->insert($db, 'mediainfo_text_tracks', ['media_file_id' => $videoId] + $columns);
    }

    private function seedRuntime(SqliteConnection $db, int $videoId, float $seconds): void
    {
        $this->insert($db, 'mediainfo_general_tracks', ['media_file_id' => $videoId, 'source_mtime' => 1, 'source_size' => 1, 'duration' => $seconds]);
    }

    /** @param array<string, int|string|float|null> $columns */
    private function insert(SqliteConnection $db, string $table, array $columns): void
    {
        $names = array_keys($columns);
        $statement = $db->prepare(sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $table,
            implode(', ', array_map(static fn(string $name): string => '"' . $name . '"', $names)),
            implode(', ', array_map(static fn(string $name): string => ':' . $name, $names)),
        ));
        self::assertNotFalse($statement, $db->lastErrorMsg());
        foreach ($columns as $name => $value) {
            $statement->bindValue(':' . $name, $value, match (true) {
                $value === null => SQLITE3_NULL,
                is_int($value) => SQLITE3_INTEGER,
                is_float($value) => SQLITE3_FLOAT,
                default => SQLITE3_TEXT,
            });
        }
        self::assertNotFalse($statement->execute(), $db->lastErrorMsg());
    }
}
