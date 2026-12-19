<?php

declare(strict_types=1);

namespace Tests\Integration\MediaServer\Repositories;

use App\Core\Database\SqliteRunnerFactory;
use App\MediaServer\Repositories\MediaServerItemCopyRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MediaServerSatelliteDatabase;

final class MediaServerItemCopyRepositoryTest extends TestCase
{
    use MediaServerSatelliteDatabase;

    private const string NOW = '2026-11-24 12:00:00';

    private MediaServerItemCopyRepository $repository;
    private SpyLogger $logger;
    private int $nextId = 1;

    protected function setUp(): void
    {
        $this->setUpSatelliteDatabase();
        $this->logger = new SpyLogger();
        $this->repository = new MediaServerItemCopyRepository($this->mainDatabase(), new SqliteRunnerFactory(), $this->logger);
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'plex', 'Plex', 'plex'), (2, 'other', 'Other', 'plex')");
    }

    /**
     * @return iterable<string, array{array<string, string|int>, array<string, string|int>, bool}>
     */
    public static function works(): iterable
    {
        foreach (['tvdb_id' => 5, 'tmdb_id' => 5, 'imdb_id' => 'tt5'] as $column => $value) {
            yield 'one ' . $column => [['kind' => 'movie', $column => $value], ['kind' => 'movie', $column => $value], true];
        }
        yield 'one id of two kinds' => [['kind' => 'movie', 'tmdb_id' => 5], ['kind' => 'series', 'tmdb_id' => 5], false];
        yield 'one release group' => [['kind' => 'album', 'musicbrainz_release_group_id' => 'ab'], ['kind' => 'album', 'musicbrainz_release_group_id' => 'AB'], true];
        $film = ['kind' => 'movie', 'title_normalized' => 'film', 'release_year' => 2000];
        yield 'one name and year' => [$film, $film, true];
        yield 'one name and year, one with an id' => [$film, [...$film, 'tmdb_id' => 5], true];
        yield 'one name and year, two ids' => [[...$film, 'tmdb_id' => 4], [...$film, 'tmdb_id' => 5], false];
        yield 'one name and year, the one asked about with an id' => [[...$film, 'tmdb_id' => 5], $film, false];
        yield 'one name, two years' => [$film, [...$film, 'release_year' => 2001], false];
        yield 'one name, no year' => [['kind' => 'movie', 'title_normalized' => 'film'], ['kind' => 'movie', 'title_normalized' => 'film'], false];
        $album = ['kind' => 'album', 'title_normalized' => 'first', 'release_year' => 2000];
        yield 'one album name of two artists' => [[...$album, 'artist' => 'A'], [...$album, 'artist' => 'B'], false];
        yield 'nothing shared' => [['kind' => 'movie', 'tmdb_id' => 4], ['kind' => 'movie', 'tmdb_id' => 5], false];
    }

    /**
     * @param array<string, string|int> $one
     * @param array<string, string|int> $other
     */
    #[DataProvider('works')]
    public function testTwoTitlesOfOneWorkHoldCopiesOfEachOther(array $one, array $other, bool $same): void
    {
        // A song is a track of its album, and a film holds its whole title.
        $track = static fn(array $title): array => $title['kind'] === 'album' ? [[1, 1]] : [];
        $this->file($this->title('/a/One', $one), '/a/One/one.mkv', $track($one));
        $this->file($this->title('/b/One', $other), '/b/One/one.mkv', $track($other));

        self::assertSame($same ? ['/a/One/one.mkv' => ['/b/One/one.mkv']] : [], $this->copies('/a/One/one.mkv'));
    }

    /** A season that one folder alone holds has no copy, though the show has another folder. */
    public function testAnEpisodesCopyHasItsSeasonAndNumber(): void
    {
        $one = $this->title('/a/Show', ['kind' => 'series', 'tvdb_id' => 5]);
        $two = $this->title('/b/Show', ['kind' => 'series', 'tvdb_id' => 5]);
        $this->file($one, '/a/Show/S1/e1.mkv', [[1, 1]]);
        $this->file($one, '/a/Show/S1/e2.mkv', [[1, 2]]);
        $this->file($one, '/a/Show/S1/e3-e4.mkv', [[1, 3], [1, 4]]);
        $this->file($one, '/a/Show/unnumbered.mkv', kind: 'media');
        $this->file($two, '/b/Show/unnumbered.mkv', kind: 'media');
        $this->file($two, '/b/Show/S1/e1.mkv', [[1, 1]]);
        $this->file($two, '/b/Show/S2/e2.mkv', [[2, 2]]);
        $this->file($two, '/b/Show/S1/e4.mkv', [[1, 4]]);

        self::assertSame(
            ['/a/Show/S1/e1.mkv' => ['/b/Show/S1/e1.mkv'], '/a/Show/S1/e3-e4.mkv' => ['/b/Show/S1/e4.mkv']],
            $this->copies('/a/Show/S1/e1.mkv', '/a/Show/S1/e2.mkv', '/a/Show/S1/e3-e4.mkv', '/a/Show/unnumbered.mkv'),
        );
    }

    /** Two files a server lists as one item are copies, whatever the app calls their titles. */
    public function testTwoFilesOfOneServerItemAreCopies(): void
    {
        $one = $this->file($this->title('/a/One'), '/a/One/one.mkv');
        $two = $this->file($this->title('/b/Uno'), '/b/Uno/uno.mkv');
        $far = $this->file($this->title('/c/Other'), '/c/Other/other.mkv');
        $this->link(1, $one, '77', 'p1');
        $this->link(1, $two, '77', 'p2');
        $this->link(2, $far, '77', 'p3');

        self::assertSame(['/a/One/one.mkv' => ['/b/Uno/uno.mkv']], $this->copies('/a/One/one.mkv'));
        $this->db()->exec("UPDATE media_files SET deleted_at = '" . self::NOW . "' WHERE id = {$two}");
        self::assertSame([], $this->copies('/a/One/one.mkv'));
    }

    /** The file itself may be deleted already, and only a live video or audio file is a copy. */
    public function testOnlyALivePlayableFileIsACopy(): void
    {
        $one = $this->file($this->title('/a/One', ['kind' => 'movie', 'tmdb_id' => 5]), '/a/One/one.mkv');
        $two = $this->title('/b/One', ['kind' => 'movie', 'tmdb_id' => 5]);
        $video = $this->file($two, '/b/One/one.mkv');
        $this->file($two, '/b/One/one.en.srt');
        $this->db()->exec("UPDATE media_files SET deleted_at = '" . self::NOW . "' WHERE id = {$one}");

        self::assertSame(['/a/One/one.mkv' => ['/b/One/one.mkv']], $this->copies('/a/One/one.mkv'));
        self::assertSame([], $this->copies('/b/One/one.en.srt'), 'A subtitle is no copy to lose.');
        $this->db()->exec("UPDATE media_files SET deleted_at = '" . self::NOW . "' WHERE id = {$video}");
        self::assertSame([], $this->copies('/a/One/one.mkv'));
    }

    /** A path that held two titles over time is the newest one's. */
    public function testAPathAnswersForItsNewestRow(): void
    {
        $old = $this->file($this->title('/a/Old', ['kind' => 'movie', 'tmdb_id' => 4]), '/a/x.mkv');
        $this->db()->exec("UPDATE media_files SET deleted_at = '" . self::NOW . "' WHERE id = {$old}");
        $this->file($this->title('/a/New', ['kind' => 'movie', 'tmdb_id' => 5]), '/a/x.mkv');
        $this->file($this->title('/b/Old', ['kind' => 'movie', 'tmdb_id' => 4]), '/b/old.mkv');
        $this->file($this->title('/b/New', ['kind' => 'movie', 'tmdb_id' => 5]), '/b/new.mkv');

        self::assertSame(['/a/x.mkv' => ['/b/new.mkv']], $this->copies('/a/x.mkv'));
    }

    public function testEveryPathOfALongListIsAnswered(): void
    {
        $two = $this->title('/b/Show', ['kind' => 'series', 'tvdb_id' => 5]);
        $one = $this->title('/a/Show', ['kind' => 'series', 'tvdb_id' => 5]);
        $paths = [];
        $this->db()->exec('BEGIN');
        foreach (range(1, 501) as $n) {
            $paths[] = "/a/Show/e{$n}.mkv";
            $this->file($one, "/a/Show/e{$n}.mkv", [[1, $n]]);
        }
        $this->file($two, '/b/Show/e501.mkv', [[1, 501]]);
        $this->db()->exec('COMMIT');

        self::assertSame(['/a/Show/e501.mkv' => ['/b/Show/e501.mkv']], $this->copies(...$paths));
        self::assertSame([], $this->copies());
    }

    /** @return iterable<string, array{string}> */
    public static function tables(): iterable
    {
        foreach (['media_files', 'mediaserver_files', 'media_titles', 'media_entry_items'] as $table) {
            yield $table => [$table];
        }
    }

    #[DataProvider('tables')]
    public function testAFailedReadIsAFailure(string $table): void
    {
        $this->file($this->title('/a/One', ['kind' => 'movie', 'tmdb_id' => 5]), '/a/One/one.mkv');
        $this->file($this->title('/b/One', ['kind' => 'movie', 'tmdb_id' => 5]), '/b/One/one.mkv');
        $this->db()->exec('PRAGMA legacy_alter_table = ON');
        $this->db()->exec("ALTER TABLE {$table} RENAME TO taken_away");

        self::assertTrue($this->repository->copiesOf(['/a/One/one.mkv'])->isFailure());
    }

    /** @return array<string, list<string>> */
    private function copies(string ...$paths): array
    {
        $result = $this->repository->copiesOf(array_values($paths));
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    /** @param array<string, string|int> $columns */
    private function title(string $path, array $columns = []): int
    {
        $id = $this->nextId++;
        $values = ['id' => $id, 'title_path' => $path, 'created_at' => self::NOW, 'updated_at' => self::NOW, ...$columns];
        $this->db()->exec('INSERT INTO media_titles (' . implode(', ', array_keys($values)) . ') VALUES ('
            . implode(', ', array_map(static fn(string|int $value): string => is_int($value) ? (string) $value : "'" . $value . "'", $values)) . ')');

        return $id;
    }

    /** @param list<array{int, int}> $episodes Season and episode numbers. */
    private function file(int $titleId, string $path, array $episodes = [], string $kind = 'media'): int
    {
        $id = $this->nextId++;
        $now = self::NOW;
        $db = $this->db();
        $kind = $episodes === [] ? $kind : 'media';
        $db->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES ({$id}, {$titleId}, '{$kind}', '{$now}', '{$now}')");
        foreach ($episodes as $position => [$season, $episode]) {
            $db->exec("INSERT INTO media_volumes (media_title_id, number, created_at, updated_at)
                SELECT {$titleId}, {$season}, '{$now}', '{$now}' WHERE NOT EXISTS (SELECT 1 FROM media_volumes WHERE media_title_id = {$titleId} AND number = {$season})");
            $volume = (int) $db->querySingle("SELECT id FROM media_volumes WHERE media_title_id = {$titleId} AND number = {$season}");
            $db->exec("INSERT OR IGNORE INTO media_entries (media_volume_id, media_title_id, number, created_at, updated_at) VALUES ({$volume}, {$titleId}, {$episode}, '{$now}', '{$now}')");
            $entry = (int) $db->querySingle("SELECT id FROM media_entries WHERE media_volume_id = {$volume} AND number = {$episode}");
            $db->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES ({$entry}, {$id}, {$titleId}, " . ($position + 1) . ", '{$now}')");
        }
        $extension = pathinfo($path, PATHINFO_EXTENSION);
        $db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ({$id}, {$id}, '{$path}', '" . basename($path) . "', '{$extension}', 1, 1, '{$now}')");

        return $id;
    }

    private function link(int $connectionId, int $fileId, string $remoteId, string $partId): void
    {
        $now = self::NOW;
        $this->db()->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_id, remote_file_id, created_at, updated_at) VALUES ({$fileId}, {$connectionId}, 'plex', '{$remoteId}', '{$partId}', '{$now}', '{$now}')");
    }
}
