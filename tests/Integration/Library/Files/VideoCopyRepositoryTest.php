<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Files;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Library\Files\VideoCopyRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The other live videos of a file's episodes or film, read on the migrated schema, and the search
 * condition that keeps exactly the files the read gives a copy. A part, an extra, a deleted file, and
 * a subtitle are never a copy, and a file of two episodes shares each of them.
 */
final class VideoCopyRepositoryTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const array VIDEO = ['mkv', 'mp4'];

    private string $directory;

    private MainDatabase $mainDatabase;

    private SqliteConnection $db;

    private VideoCopyRepository $repository;

    protected function setUp(): void
    {
        $this->directory = $this->createTemporaryDirectory('video-copies');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->directory);
        $this->mainDatabase = new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
        $this->db = $this->mainDatabase->getDb();
        $runtime = self::createStub(RuntimeDatabase::class);
        $runtime->method('ensureAttached')->willReturn(Result::success('attached', LogLevel::Debug));
        $cache = self::createStub(CacheSchema::class);
        $cache->method('ensure')->willReturn(Result::success('ensured', LogLevel::Debug));
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);
        (new SchemaMigrator(new \App\Core\Utils\SystemMonotonicClock(), $library, self::createStub(LoggerInterface::class), $runtime, $cache, MigrationStates::temporary(), MigrationStates::temporaryLock()))->migrate();
        $this->repository = new VideoCopyRepository($this->mainDatabase, self::createStub(LoggerInterface::class), new SqliteRunnerFactory());
        $this->seed();
    }

    protected function tearDown(): void
    {
        $this->mainDatabase->close();
    }

    public function testAnEpisodesOtherVideosAreItsCopies(): void
    {
        $copies = $this->repository->episodeCopies('/tv/Show/S01E01.mkv', self::VIDEO)->getValue();

        self::assertTrue($copies['placed']);
        self::assertSame(['/tv/Show/S01E01-E02.mkv', '/tv/Show/S01E01.mp4', '/tv/Show/S01E01.v2.mkv'], array_column($copies['copies'], 'path'));
    }

    public function testAFileOfTwoEpisodesSharesEachOfThem(): void
    {
        $copies = $this->repository->episodeCopies('/tv/Show/S01E01-E02.mkv', self::VIDEO)->getValue();

        self::assertSame(['/tv/Show/S01E01.mkv', '/tv/Show/S01E01.mp4', '/tv/Show/S01E01.v2.mkv', '/tv/Show/S01E02.mkv'], array_column($copies['copies'], 'path'));
    }

    public function testAnEpisodeOfOneFileHasNoCopies(): void
    {
        $copies = $this->repository->episodeCopies('/tv/Show/S01E03.mkv', self::VIDEO)->getValue();

        self::assertTrue($copies['placed']);
        self::assertSame([], $copies['copies']);
    }

    public function testAFileOnNoEpisodeIsNotPlaced(): void
    {
        self::assertFalse($this->repository->episodeCopies('/tv/Show/Unknown.mkv', self::VIDEO)->getValue()['placed']);
        self::assertFalse($this->repository->episodeCopies('/tv/Show/Gone.mkv', self::VIDEO)->getValue()['placed'], 'A path with no live row is not placed.');
    }

    public function testTheOtherPartOfAFilmIsNoCopyAndAnExtraIsNotTheFilm(): void
    {
        $copies = $this->repository->movieCopies('/movies/Film/Film.cd1.mkv', self::VIDEO)->getValue();

        self::assertTrue($copies['placed']);
        self::assertSame([], $copies['copies']);
        self::assertFalse($this->repository->movieCopies('/movies/Film/Film-trailer.mkv', self::VIDEO)->getValue()['placed']);
    }

    public function testAFilmsCopiesCarryTheirEditions(): void
    {
        $copies = $this->repository->movieCopies('/movies/Other/Other.mkv', self::VIDEO)->getValue();

        self::assertNull($copies['edition']);
        self::assertSame([
            ['path' => "/movies/Other/Other {edition-Director's Cut}.mkv", 'edition' => "Director's Cut"],
            ['path' => '/movies/Other/Other.mp4', 'edition' => 'Extended'],
        ], $copies['copies']);
    }

    /** The search keeps each live video the read gives a copy, and no other file. */
    public function testTheSearchKeepsExactlyTheFilesWithACopy(): void
    {
        self::assertSame([
            '/tv/Show/S01E01-E02.mkv', '/tv/Show/S01E01.mkv', '/tv/Show/S01E01.mp4', '/tv/Show/S01E01.v2.mkv', '/tv/Show/S01E02.mkv',
        ], $this->searched(VideoCopyRepository::episodeCopyCondition(...)));
        self::assertSame([
            "/movies/Other/Other {edition-Director's Cut}.mkv", '/movies/Other/Other.mkv', '/movies/Other/Other.mp4',
        ], $this->searched(VideoCopyRepository::movieCopyCondition(...)));
    }

    /**
     * @param \Closure(list<string>, SqlPlaceholderAllocator): \App\Core\Database\SqlFragment $condition
     * @return list<string>
     */
    private function searched(\Closure $condition): array
    {
        $allocator = new SqlPlaceholderAllocator();
        $fragment = $condition(self::VIDEO, $allocator);
        $statement = $this->db->prepare("SELECT mf.file_path FROM media_files mf WHERE mf.deleted_at IS NULL AND LOWER(mf.file_extension) IN ('mkv', 'mp4') AND " . $fragment->sql . ' ORDER BY mf.file_path');
        self::assertNotFalse($statement, $this->db->lastErrorMsg());
        foreach ($fragment->bindings as $name => [$value, $type]) {
            $statement->bindValue($name, $value, $type);
        }
        $rows = $statement->execute();
        self::assertNotFalse($rows);
        $paths = [];
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            self::assertIsString($row['file_path']);
            $paths[] = $row['file_path'];
        }

        return $paths;
    }

    private function seed(): void
    {
        $show = $this->insert('media_titles', ['title_path' => '/tv/Show', 'kind' => 'series']);
        $season = $this->insert('media_volumes', ['media_title_id' => $show, 'number' => 1]);
        $e1 = $this->insert('media_entries', ['media_volume_id' => $season, 'media_title_id' => $show, 'number' => 1]);
        $e2 = $this->insert('media_entries', ['media_volume_id' => $season, 'media_title_id' => $show, 'number' => 2]);
        $e3 = $this->insert('media_entries', ['media_volume_id' => $season, 'media_title_id' => $show, 'number' => 3]);
        $one = $this->item($show, [$e1]);
        $this->file($one, '/tv/Show/S01E01.mkv');
        $this->file($one, '/tv/Show/S01E01.v2.mkv');
        $this->file($this->insert('media_items', ['media_title_id' => $show, 'kind' => 'companion', 'video_item_id' => $one]), '/tv/Show/S01E01.en.srt');
        $this->file($one, '/tv/Show/S01E01.old.mkv', deleted: true);
        $this->file($this->item($show, [$e1]), '/tv/Show/S01E01.mp4');
        $this->file($this->item($show, [$e1, $e2]), '/tv/Show/S01E01-E02.mkv');
        $this->file($this->item($show, [$e2]), '/tv/Show/S01E02.mkv');
        $this->file($this->item($show, [$e3]), '/tv/Show/S01E03.mkv');
        $this->file($this->item($show, []), '/tv/Show/Unknown.mkv');

        $film = $this->insert('media_titles', ['title_path' => '/movies/Film', 'kind' => 'movie']);
        $this->file($this->item($film, [], 1), '/movies/Film/Film.cd1.mkv');
        $this->file($this->item($film, [], 2), '/movies/Film/Film.cd2.mkv');
        $this->file($this->item($film, [], 1, 'trailer:film'), '/movies/Film/Film-trailer.mkv');

        $other = $this->insert('media_titles', ['title_path' => '/movies/Other', 'kind' => 'movie']);
        $otherItem = $this->item($other, []);
        $this->file($otherItem, '/movies/Other/Other.mkv');
        $cut = $this->file($otherItem, "/movies/Other/Other {edition-Director's Cut}.mkv");
        $this->insert('media_file_releases', ['media_file_id' => $cut, 'edition' => "Director's Cut", 'parsed_from' => 'name', 'parser_version' => 1]);
        $extended = $this->file($otherItem, '/movies/Other/Other.mp4');
        $connection = $this->insert('connections', ['config_key' => 'plex-1', 'name' => 'Plex', 'type' => 'plex']);
        $this->insert('mediaserver_files', ['media_file_id' => $extended, 'connection_id' => $connection, 'service' => 'plex', 'remote_file_id' => '7', 'edition_title' => 'Extended']);
    }

    /**
     * A line of a video of the title, or of an extra of it when `$extraKey` names one, linked to
     * `$entries` in their order.
     *
     * @param list<int> $entries
     */
    private function item(int $title, array $entries, int $part = 1, ?string $extraKey = null): int
    {
        $extra = $extraKey === null ? [] : [
            'kind' => 'extra',
            'extra_key' => $extraKey,
            'media_title_extra_id' => $this->insert('media_title_extras', ['media_title_id' => $title, 'extra_key' => $extraKey]),
        ];
        $item = $this->insert('media_items', ['media_title_id' => $title, 'kind' => 'media', 'part_number' => $part, ...$extra]);
        foreach ($entries as $position => $entry) {
            $this->insert('media_entry_items', ['media_entry_id' => $entry, 'media_item_id' => $item, 'media_title_id' => $title, 'position' => $position + 1], false);
        }

        return $item;
    }

    private function file(int $item, string $path, bool $deleted = false): int
    {
        return $this->insert('media_files', [
            'media_item_id' => $item,
            'file_path' => $path,
            'filename' => basename($path),
            'file_extension' => pathinfo($path, PATHINFO_EXTENSION),
            'file_size' => 1000,
            'file_mtime' => 1,
            ...($deleted ? ['deleted_at' => '2026-11-01 00:00:00'] : []),
        ]);
    }

    /** @param array<string, int|string> $columns */
    private function insert(string $table, array $columns, bool $updated = true): int
    {
        $columns = ['created_at' => '2026-11-01 00:00:00', ...($updated && !in_array($table, ['media_files', 'connections'], true) ? ['updated_at' => '2026-11-01 00:00:00'] : []), ...$columns];
        $names = array_keys($columns);
        $statement = $this->db->prepare(sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $table,
            implode(', ', $names),
            implode(', ', array_map(static fn(string $column): string => ':' . $column, $names)),
        ));
        self::assertNotFalse($statement, $this->db->lastErrorMsg());
        foreach ($columns as $column => $value) {
            $statement->bindValue(':' . $column, $value);
        }
        self::assertNotFalse($statement->execute(), $this->db->lastErrorMsg());

        return $this->db->lastInsertRowID();
    }
}
