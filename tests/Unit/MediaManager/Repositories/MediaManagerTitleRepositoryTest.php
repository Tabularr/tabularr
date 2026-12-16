<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager\Repositories;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Library\TitleNames\TitleName;
use App\Library\TitleNames\TitleNameKind;
use App\Library\TitleNames\TitleNameRepository;
use App\MediaManager\Models\MediaManagerTitleEditConnection;
use App\MediaManager\Models\MediaManagerTitleState;
use App\MediaManager\Repositories\MediaManagerTitleRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** @phpstan-import-type MediaManagerTitleData from MediaManagerTitleRepository */
final class MediaManagerTitleRepositoryTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    private string $tempDir;
    private string $now = '2026-07-10 00:00:00';

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('servarr-title');
        $this->runMigration();
    }

    public function testUpsertInsertsThenUpdatesOnConflict(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'radarr-1', 'Radarr', 'radarr')");
        $db->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES (1, '/lib/Movie', '{$this->now}', '{$this->now}')");

        $repo = $this->repository();

        $insertResult = $repo->upsertTitle(1, 1, [
            'remote_id' => 55, 'title' => 'Inception', 'studio' => 'WB',
            'tvdb_id' => 123, 'tmdb_id' => 456, 'imdb_id' => 'tt1375666',
            'genres' => ['Sci-Fi', 'Thriller'], 'tags' => [3, 7],
            'rating_imdb' => 8.8, 'rating_rt_critic' => 87, 'monitored' => true,
            'artwork_flags' => 5,
        ], $this->now);
        self::assertTrue($insertResult->isSuccess());

        self::assertSame(1, (int) $db->querySingle('SELECT COUNT(*) FROM mediamanager_titles'));
        $row = $this->row($db);
        self::assertSame('Inception', $row['title']);
        self::assertSame('radarr', $row['service'], 'the service is the connection type');
        self::assertSame('55', $row['remote_id'], 'the remote id is stored as TEXT');
        self::assertSame('WB', $row['studio']);
        self::assertSame('["Sci-Fi","Thriller"]', $row['genres_json']);
        self::assertSame('[3,7]', $row['tags_json']);
        self::assertSame(123, Cast::toInt($row['tvdb_id']));
        self::assertSame(456, Cast::toInt($row['tmdb_id']));
        self::assertSame('tt1375666', $row['imdb_id']);
        self::assertSame(8.8, Cast::toFloat($row['rating_imdb']));
        self::assertSame(1, Cast::toInt($row['monitored']));
        self::assertSame(5, Cast::toInt($row['artwork_flags']));

        // Second upsert for the same (media_title_id, connection_id) updates in place.
        $updateResult = $repo->upsertTitle(1, 1, ['remote_id' => 55, 'title' => 'Inception (Remaster)', 'studio' => 'WB', 'monitored' => false], $this->now);
        self::assertTrue($updateResult->isSuccess());

        self::assertSame(1, (int) $db->querySingle('SELECT COUNT(*) FROM mediamanager_titles'), 'Conflict updates, never duplicates.');
        $row = $this->row($db);
        self::assertSame('Inception (Remaster)', $row['title']);
        self::assertSame(0, Cast::toInt($row['monitored']));
        self::assertNull($row['tvdb_id'], 'A later source payload may truthfully clear an omitted ID on the satellite row.');
        self::assertNull($row['tmdb_id'], 'Canonical fallback belongs to MetadataMergeService, not this repository.');
        self::assertNull($row['imdb_id']);
        self::assertNull($row['artwork_flags'], 'An absent claim must round-trip as unknown, not zero.');
    }

    /** A held title takes the ID its manager holds it by now, and a title the connection does not hold gets no row. */
    public function testAHeldTitleTakesTheIdItsManagerHoldsItBy(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'radarr-1', 'Radarr', 'radarr')");
        $db->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES (1, '/lib/Movie', '{$this->now}', '{$this->now}'), (2, '/lib/Other', '{$this->now}', '{$this->now}')");
        $repo = $this->repository();
        self::assertTrue($repo->upsertTitle(1, 1, ['remote_id' => 55, 'title' => 'Inception'], $this->now)->isSuccess());

        self::assertSame([true, false, false], [
            $repo->adoptRemoteId(1, 1, '77')->getValue(),
            $repo->adoptRemoteId(1, 1, '77')->getValue(),
            $repo->adoptRemoteId(2, 1, '88')->getValue(),
        ]);
        self::assertSame('77', $this->row($db)['remote_id']);
        self::assertSame(1, (int) $db->querySingle('SELECT COUNT(*) FROM mediamanager_titles'));
    }

    /**
     * A title whose manager holds it by a new ID, as after the manager's database was built anew,
     * loses the file, episode, and season rows of that connection, whose IDs may name another
     * title's files there, and keeps its title row. Another connection's rows, another title's rows,
     * and a title whose ID did not change keep theirs.
     */
    public function testATitleThatTakesANewIdLosesItsFileEpisodeAndSeasonRows(): void
    {
        $db = $this->db();
        $now = $this->now;
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr-1', 'Sonarr', 'sonarr'), (2, 'sonarr-2', 'Sonarr 4K', 'sonarr')");
        $db->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES (1, '/lib/Show', '{$now}', '{$now}'), (2, '/lib/Other', '{$now}', '{$now}')");
        $repo = $this->repository();
        foreach ([[1, 1, 55], [1, 2, 60], [2, 1, 56]] as [$title, $connection, $id]) {
            self::assertTrue($repo->upsertTitle($title, $connection, ['remote_id' => $id, 'title' => 'Show ' . $title], $now)->isSuccess());
        }
        foreach ([1, 2] as $title) {
            $db->exec("INSERT INTO media_volumes (id, media_title_id, created_at, updated_at) VALUES ({$title}, {$title}, '{$now}', '{$now}')");
            $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES ({$title}, {$title}, {$title}, 1, '{$now}', '{$now}')");
            $db->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES ({$title}, {$title}, '{$now}', '{$now}')");
            $db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ({$title}, {$title}, '/lib/f{$title}.mkv', 'f{$title}.mkv', 'mkv', 1, 1, '{$now}')");
            foreach ([1, 2] as $connection) {
                $db->exec("INSERT INTO mediamanager_volumes (media_volume_id, connection_id, service, created_at, updated_at) VALUES ({$title}, {$connection}, 'sonarr', '{$now}', '{$now}')");
                $db->exec("INSERT INTO mediamanager_entries (media_entry_id, connection_id, service, created_at, updated_at) VALUES ({$title}, {$connection}, 'sonarr', '{$now}', '{$now}')");
            }
            // A file has one manager's row, which the first connection holds here.
            $db->exec("INSERT INTO mediamanager_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES ({$title}, 1, 'sonarr', '{$title}', '{$now}', '{$now}')");
        }
        $db->exec("INSERT INTO mediamanager_custom_formats (id, connection_id, remote_id, name, include_when_renaming) VALUES (1, 1, 1, 'x265', 0)");
        $db->exec('INSERT INTO mediamanager_file_custom_formats (mediamanager_file_id, mediamanager_custom_format_id, position) SELECT id, 1, 0 FROM mediamanager_files');
        $rows = static fn(string $table, string $where): int => (int) $db->querySingle("SELECT COUNT(*) FROM {$table} WHERE {$where}");

        self::assertSame([false, true], [$repo->adoptRemoteId(2, 1, '56')->getValue(), $repo->adoptRemoteId(1, 1, '77')->getValue()], 'an ID that did not change changes nothing');

        self::assertSame(
            ['files' => 0, 'episodes' => 0, 'seasons' => 0],
            ['files' => $rows('mediamanager_files', 'media_file_id = 1 AND connection_id = 1'), 'episodes' => $rows('mediamanager_entries', 'media_entry_id = 1 AND connection_id = 1'), 'seasons' => $rows('mediamanager_volumes', 'media_volume_id = 1 AND connection_id = 1')],
        );
        self::assertSame(
            ['files' => 1, 'episodes' => 3, 'seasons' => 3, 'formats' => 1, 'title' => 1],
            [
                'files'    => $rows('mediamanager_files', '1'),
                'episodes' => $rows('mediamanager_entries', '1'),
                'seasons'  => $rows('mediamanager_volumes', '1'),
                'formats'  => $rows('mediamanager_file_custom_formats', '1'),
                'title'    => $rows('mediamanager_titles', "media_title_id = 1 AND connection_id = 1 AND remote_id = '77'"),
            ],
            'the title row stays with its new ID, and the other connection\'s and the other title\'s rows stay',
        );
    }

    public function testATitleForAConnectionOfAnotherRoleIsRefused(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'plex-1', 'Plex', 'plex')");
        $db->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES (1, '/lib/Movie', '{$this->now}', '{$this->now}')");

        $repo = $this->repository();

        $result = $repo->upsertTitle(1, 1, ['remote_id' => 55, 'title' => 'Inception'], $this->now);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('mediamanager_titles.service', $result->getMessage());
        self::assertSame(0, (int) $db->querySingle('SELECT COUNT(*) FROM mediamanager_titles'));
    }

    public function testTitleVariantsRoundTripAndClearOnALaterPayload(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'radarr-1', 'Radarr', 'radarr')");
        $db->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES (1, '/lib/Movie', '{$this->now}', '{$this->now}')");

        $repo = $this->repository();

        self::assertTrue($repo->upsertTitle(1, 1, [
            'title'          => '[REC]³ Genesis',
            'title_sort'     => 'rec genesis',
            'original_title' => '[REC]³ Génesis',
            'names'          => [
                new TitleName(TitleNameKind::Original, '[REC]³ Génesis'),
                new TitleName(TitleNameKind::Alternate, 'Репортаж Бытие'),
                new TitleName(TitleNameKind::Translation, 'REC レック3 ジェネシス', 'Japanese'),
            ],
        ], $this->now)->isSuccess());

        $row = $this->row($db);
        self::assertSame('rec genesis', $row['title_sort']);
        self::assertSame('[REC]³ Génesis', $row['original_title']);
        self::assertSame(
            [
                ['kind' => 'original', 'language' => null, 'name' => '[REC]³ Génesis', 'name_normalized' => '[rec]³ genesis'],
                ['kind' => 'alternate', 'language' => null, 'name' => 'Репортаж Бытие', 'name_normalized' => 'reportaz bytie'],
                ['kind' => 'translation', 'language' => 'Japanese', 'name' => 'REC レック3 ジェネシス', 'name_normalized' => 'rec rekku3 jeneshisu'],
            ],
            $this->names($db),
            'Non-ASCII names keep their spelling, and the search key folds them to Latin.',
        );
        self::assertSame('1', $this->scalar($db, "SELECT group_concat(n.media_title_id) FROM fts5_search_title_names JOIN media_title_names n ON n.id = fts5_search_title_names.rowid WHERE fts5_search_title_names MATCH '\"reportaz\"*'"));

        // A series has no original title, and a title can lose its names upstream.
        self::assertTrue($repo->upsertTitle(1, 1, ['title' => 'A Series', 'title_sort' => 'series'], $this->now)->isSuccess());

        $row = $this->row($db);
        self::assertNull($row['original_title']);
        self::assertSame([], $this->names($db));
        self::assertNull($this->scalar($db, "SELECT group_concat(n.media_title_id) FROM fts5_search_title_names JOIN media_title_names n ON n.id = fts5_search_title_names.rowid WHERE fts5_search_title_names MATCH '\"reportaz\"*'"), 'The search index forgets a removed name.');
    }

    /** A sync replaces only its own connection's names, so a second source's survive. */
    public function testANamesWriteLeavesAnotherConnectionsNames(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr-4', 'Sonarr 4', 'sonarr'), (2, 'sonarr-5', 'Sonarr 5', 'sonarr')");
        $db->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES (1, '/lib/Haruhi', '{$this->now}', '{$this->now}')");
        $repo = $this->repository();

        self::assertTrue($repo->upsertTitle(1, 1, ['title' => 'Haruhi', 'names' => [new TitleName(TitleNameKind::Alternate, 'Suzumiya Haruhi no Yuuutsu')]], $this->now)->isSuccess());
        self::assertTrue($repo->upsertTitle(1, 2, ['title' => 'Haruhi', 'episode_order' => 'official', 'episode_order_name' => 'Aired Order', 'metadata_language' => 'English', 'names' => [new TitleName(TitleNameKind::Translation, 'Die Melancholie der Haruhi Suzumiya', 'German')]], $this->now)->isSuccess());
        self::assertTrue($repo->upsertTitle(1, 2, ['title' => 'Haruhi', 'episode_order' => 'official', 'episode_order_name' => 'Aired Order', 'metadata_language' => 'English', 'names' => [new TitleName(TitleNameKind::Translation, 'La Mélancolie de Haruhi Suzumiya', 'French')]], $this->now)->isSuccess());

        self::assertSame(
            ['1:Suzumiya Haruhi no Yuuutsu', '2:La Mélancolie de Haruhi Suzumiya'],
            array_map(static fn(array $row): string => Cast::toString($row['connection_id']) . ':' . Cast::toString($row['name']), $this->names($db, true)),
        );
        self::assertSame(
            ['official', 'Aired Order', 'English'],
            array_values((array) $db->querySingle('SELECT episode_order, episode_order_name, metadata_language FROM mediamanager_titles WHERE connection_id = 2', true)),
        );
    }

    /** A title whose names changed is not held, though its row is, so the sync counts it changed. */
    public function testChangedNamesMeanTheTitleIsNotHeld(): void
    {
        $repo = $this->repositoryWithOneLidarrAlbum();
        $album = $this->lidarrAlbum();
        $album['names'] = [new TitleName(TitleNameKind::Alternate, 'Shades')];

        self::assertFalse($repo->holdsTitle(1, 1, $album)->getValue());
        self::assertTrue($repo->upsertTitle(1, 1, $album, $this->now)->isSuccess());
        self::assertTrue($repo->holdsTitle(1, 1, $album)->getValue());
        $album['names'] = [new TitleName(TitleNameKind::Alternate, 'Shades', 'English')];
        self::assertFalse($repo->holdsTitle(1, 1, $album)->getValue(), 'A language counts.');
    }

    /** Titles at, inside, and around the folders count once each, in one statement. */
    public function testTheTitlesOverFoldersAreCountedOnce(): void
    {
        $db = $this->db();
        $titles = ['/media/Movies/A (2020)', '/media/Movies/B (2021)', '/media/Moviesx/C', '/media/Series/Show', '/Root Title'];
        foreach ($titles as $index => $path) {
            $db->exec('INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES (' . ($index + 1) . ", '{$path}', '{$this->now}', '{$this->now}')");
        }
        $repo = $this->repository();

        self::assertSame(2, $repo->countTitlesOver(['/media/Movies'])->getValue(), 'a sibling that shares the prefix is not inside');
        self::assertSame(1, $repo->countTitlesOver(['/media/Movies/A (2020)'])->getValue());
        self::assertSame(1, $repo->countTitlesOver(['/media/Series/Show/Season 01/a.mkv'])->getValue(), 'a title around the folder');
        self::assertSame(3, $repo->countTitlesOver(['/media/Movies', '/media/Movies/A (2020)', '/media/Series/Show/Season 01'])->getValue());
        self::assertSame(1, $repo->countTitlesOver(['/Root Title/a.mkv'])->getValue());
        self::assertSame(0, $repo->countTitlesOver(['/media/Music', ''])->getValue());
        self::assertSame(0, $repo->countTitlesOver([])->getValue());
    }

    public function testUpsertIgnoresInvalidIds(): void
    {
        $repo = $this->repository();
        $invalidTitleResult = $repo->upsertTitle(0, 1, ['title' => 'x'], $this->now);
        $invalidConnectionResult = $repo->upsertTitle(1, 0, ['title' => 'x'], $this->now);
        self::assertTrue($invalidTitleResult->isInvalidArgumentFailure());
        self::assertTrue($invalidConnectionResult->isInvalidArgumentFailure());
        self::assertSame(0, (int) $this->db()->querySingle('SELECT COUNT(*) FROM mediamanager_titles'));
    }

    /**
     * A sync that would write the row it read skips the write. The values are compared as the
     * upsert binds them, so a remote id stored as TEXT, a REAL duration and an absent value
     * stored as NULL all read as held.
     */
    public function testARowHoldsTheDataItWasWrittenWith(): void
    {
        $repo = $this->repositoryWithOneLidarrAlbum();

        $held = $repo->holdsTitle(1, 1, $this->lidarrAlbum());

        self::assertTrue($held->isSuccess());
        self::assertTrue($held->getValue());
    }

    public function testAnyChangedColumnMeansTheRowDoesNotHoldTheData(): void
    {
        $repo = $this->repositoryWithOneLidarrAlbum();
        $variants = [];
        $album = $this->lidarrAlbum();
        $album['title'] = 'Shades of Purple (Deluxe)';
        $variants['title'] = $album;
        $album = $this->lidarrAlbum();
        $album['duration'] = 2400.5;
        $variants['duration'] = $album;
        $album = $this->lidarrAlbum();
        $album['genres'] = ['Pop', 'Dance'];
        $variants['genres'] = $album;
        $album = $this->lidarrAlbum();
        $album['monitored'] = false;
        $variants['monitored'] = $album;
        $album = $this->lidarrAlbum();
        $album['artwork_flags'] = null;
        $variants['artwork_flags'] = $album;
        $album = $this->lidarrAlbum();
        $album['sub_type'] = 'EP';
        $variants['sub_type'] = $album;

        foreach ($variants as $column => $variant) {
            self::assertFalse($repo->holdsTitle(1, 1, $variant)->getValue(), $column . ' changed');
        }
    }

    /** A withdrawn stamp must be written back, so a row without one never holds anything. */
    public function testARowWithItsStampWithdrawnHoldsNothing(): void
    {
        $repo = $this->repositoryWithOneLidarrAlbum();
        self::assertTrue($repo->markTitleSyncIncomplete(1, 1)->isSuccess());

        self::assertFalse($repo->holdsTitle(1, 1, $this->lidarrAlbum())->getValue());
    }

    public function testTheEditTargetIsTheRowOfAnEnabledConnectionWithAnItemId(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr-1', 'Sonarr Main', 'sonarr'), (2, 'sonarr-2', 'Sonarr 4K', 'sonarr')");
        $db->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES (1, '/lib/Show', '{$this->now}', '{$this->now}'), (2, '/lib/Other', '{$this->now}', '{$this->now}')");
        $repo = $this->repository();
        self::assertTrue($repo->upsertTitle(1, 1, ['remote_id' => 101, 'tags' => [44, 3]], $this->now)->isSuccess());
        self::assertTrue($repo->upsertTitle(1, 2, ['remote_id' => 201], $this->now)->isSuccess());
        self::assertTrue($repo->upsertTitle(2, 1, [], $this->now)->isSuccess());

        $target = $repo->findEditTarget(1, 1)->getValue();
        self::assertNotNull($target);
        self::assertSame(
            [1, 1, 'Sonarr Main', 'sonarr', '101', ['3', '44'], '/lib/Show'],
            [$target->mediaTitleId, $target->connectionId, $target->connectionName, $target->type, $target->remoteId, $target->tagIds, $target->titlePath],
        );

        $db->exec('UPDATE connections SET enabled = 0 WHERE id = 2');
        self::assertNull($repo->findEditTarget(1, 2)->getValue(), 'A disabled connection is not offered.');
        self::assertNull($repo->findEditTarget(2, 1)->getValue(), 'A row with no item id is not offered.');
        self::assertNull($repo->findEditTarget(3, 1)->getValue());

        $db->exec("UPDATE connections SET deleted_at = '{$this->now}' WHERE id = 1");
        self::assertNull($repo->findEditTarget(1, 1)->getValue(), 'A deleted connection is not offered.');
    }

    public function testTheEditConnectionsAreTheEnabledHoldersWithAnItemIdByName(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr-1', 'Sonarr Main', 'sonarr'), (2, 'sonarr-2', 'Sonarr 4K', 'sonarr'), (3, 'radarr', 'Radarr', 'radarr')");
        $db->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES (1, '/lib/Show', '{$this->now}', '{$this->now}')");
        $repo = $this->repository();
        self::assertTrue($repo->upsertTitle(1, 1, ['remote_id' => 101], $this->now)->isSuccess());
        self::assertTrue($repo->upsertTitle(1, 2, ['remote_id' => 201], $this->now)->isSuccess());
        self::assertTrue($repo->upsertTitle(1, 3, [], $this->now)->isSuccess());

        $connections = $repo->findEditConnections(1);
        self::assertTrue($connections->isSuccess());
        self::assertSame(
            ['Sonarr 4K', 'Sonarr Main'],
            array_map(static fn(MediaManagerTitleEditConnection $connection): string => $connection->name, $connections->getValue()),
            'A row with no item id is not offered.',
        );

        $db->exec('UPDATE connections SET enabled = 0 WHERE id = 2');
        $db->exec("UPDATE connections SET deleted_at = '{$this->now}' WHERE id = 1");
        self::assertSame([], $repo->findEditConnections(1)->getValue(), 'A disabled or deleted connection is not offered.');
        self::assertSame([], $repo->findEditConnections(9)->getValue());
    }

    public function testEditedFieldsReachEveryRowOfTheItemAndNoOtherColumn(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr-1', 'Sonarr', 'sonarr'), (2, 'sonarr-2', 'Sonarr 4K', 'sonarr')");
        $db->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES (1, '/lib/Show', '{$this->now}', '{$this->now}'), (2, '/lib/Show 2', '{$this->now}', '{$this->now}')");
        $repo = $this->repository();
        $data = ['remote_id' => 101, 'title' => 'Show', 'monitored' => true, 'quality_profile' => 'HD', 'metadata_language' => 'English', 'episode_order' => 'official', 'episode_order_name' => 'Aired', 'series_type' => 'standard', 'tags' => [3]];
        self::assertTrue($repo->upsertTitle(1, 1, $data, $this->now)->isSuccess());
        self::assertTrue($repo->upsertTitle(2, 1, $data, $this->now)->isSuccess());
        self::assertTrue($repo->upsertTitle(1, 2, $data, $this->now)->isSuccess());

        $updated = $repo->updateEditedFields(1, '101', new MediaManagerTitleState(false, 'Ultra-HD', null, 'dvd', 'DVD', 'anime', ['9']), '2026-10-25 12:00:00');

        self::assertSame(2, $updated->getValue());
        self::assertSame(
            '1:0 Ultra-HD - dvd DVD anime [3] Show 2026-10-25 12:00:00,1:1 HD English official Aired standard [3] Show 2026-07-10 00:00:00,2:0 Ultra-HD - dvd DVD anime [3] Show 2026-10-25 12:00:00',
            $this->scalar($db, "SELECT group_concat(media_title_id || ':' || monitored || ' ' || quality_profile || ' ' || COALESCE(metadata_language, '-') || ' '
                                    || episode_order || ' ' || episode_order_name || ' ' || series_type || ' ' || tags_json || ' ' || title || ' ' || updated_at, ',')
                                  FROM (SELECT * FROM mediamanager_titles ORDER BY media_title_id, connection_id)"),
        );
    }

    /** A row from before the type was kept does not hold the series, so the next sync of it writes its type. */
    public function testARowWithoutASeriesTypeIsWrittenByTheNextSync(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr-1', 'Sonarr', 'sonarr')");
        $db->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES (1, '/lib/Show', '{$this->now}', '{$this->now}')");
        $repo = $this->repository();
        $data = ['remote_id' => 101, 'title' => 'Show', 'series_type' => 'daily'];
        self::assertTrue($repo->upsertTitle(1, 1, $data, $this->now)->isSuccess());
        self::assertTrue($repo->holdsTitle(1, 1, $data)->getValue());

        $db->exec('UPDATE mediamanager_titles SET series_type = NULL');
        self::assertFalse($repo->holdsTitle(1, 1, $data)->getValue());
        self::assertTrue($repo->upsertTitle(1, 1, $data, $this->now)->isSuccess());
        self::assertSame('daily', $this->scalar($db, 'SELECT series_type FROM mediamanager_titles'));
    }

    /** The held titles of a connection are the ones it has an ID of its own for, and no other connection's. */
    public function testTheHeldTitlesAreTheTitlesOfTheConnectionsRowsWithAnIdOfItsOwn(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'radarr-1', 'Radarr', 'radarr'), (2, 'radarr-2', 'Radarr 4K', 'radarr')");
        foreach ([1, 2, 3, 4] as $id) {
            $db->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES ({$id}, '/lib/Movie {$id}', '{$this->now}', '{$this->now}')");
        }
        $repo = $this->repository();
        self::assertTrue($repo->upsertTitle(1, 1, ['remote_id' => 11, 'title' => 'One'], $this->now)->isSuccess());
        self::assertTrue($repo->upsertTitle(3, 1, ['remote_id' => 13, 'title' => 'Three'], $this->now)->isSuccess());
        self::assertTrue($repo->upsertTitle(2, 2, ['remote_id' => 12, 'title' => 'Two'], $this->now)->isSuccess());
        self::assertTrue($repo->upsertTitle(4, 1, ['title' => 'Only looked up'], $this->now)->isSuccess());

        $held = $repo->heldTitleIds(1)->getValue();
        sort($held);

        self::assertSame([1, 3], $held);
        self::assertSame([], $repo->heldTitleIds(3)->getValue());
    }

    public function testAPairWithNoRowHoldsNothing(): void
    {
        $repo = $this->repositoryWithOneLidarrAlbum();

        self::assertFalse($repo->holdsTitle(1, 2, $this->lidarrAlbum())->getValue());
    }

    /** The holder is the listed title whose row already carries the album, or 0 for none. */
    public function testTheHolderIsTheListedTitleThatAlreadyCarriesTheAlbum(): void
    {
        $repo = $this->repositoryWithOneLidarrAlbum();

        self::assertSame(1, $repo->findHolderAmong(1, '86588', [3, 1, 2])->getValue());
        self::assertSame(0, $repo->findHolderAmong(1, '86588', [2, 3])->getValue(), 'title 1 is not among them');
        self::assertSame(0, $repo->findHolderAmong(1, '99999', [1])->getValue(), 'another album');
        self::assertSame(0, $repo->findHolderAmong(2, '86588', [1])->getValue(), 'another connection');
        self::assertSame(0, $repo->findHolderAmong(1, '86588', [0, -1])->getValue());
    }

    private function repositoryWithOneLidarrAlbum(): MediaManagerTitleRepository
    {
        $db = $this->db();
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'lidarr-1', 'Lidarr', 'lidarr')");
        $db->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES (1, '/lib/Music/M2M/Shades', '{$this->now}', '{$this->now}')");
        $repo = $this->repository();
        self::assertTrue($repo->upsertTitle(1, 1, $this->lidarrAlbum(), $this->now)->isSuccess());

        return $repo;
    }

    /** @return MediaManagerTitleData */
    private function lidarrAlbum(): array
    {
        return [
            'artwork_flags' => 3, 'remote_id' => 86588, 'title' => 'Shades of Purple', 'slug' => null,
            'status' => 'ended', 'year' => 2000, 'release_date' => '2000-03-07', 'duration' => 2398.25,
            'certification' => null, 'genres' => ['Pop'], 'tags' => [4], 'studio' => null,
            'original_language' => null, 'summary' => null, 'monitored' => true,
            'quality_profile' => 'Lossless', 'rating_community' => 7.5,
            'remote_added_at' => '2024-01-02 03:04:05', 'sub_type' => 'Album', 'artist_title' => 'M2M',
            'artist_remote_id' => 12, 'musicbrainz_release_group_id' => 'rg-1', 'musicbrainz_artist_id' => 'ar-1',
        ];
    }

    /**
     * Every names row, as the columns a test compares.
     *
     * @return list<array<string, mixed>>
     */
    private function names(SqliteConnection $db, bool $withConnection = false): array
    {
        $columns = $withConnection ? 'connection_id, name' : 'kind, language, name, name_normalized';
        $res = $db->query('SELECT ' . $columns . ' FROM media_title_names ORDER BY connection_id, id');
        self::assertNotFalse($res);
        $rows = [];
        while (($row = $res->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = $row;
        }
        $res->finalize();

        return $rows;
    }

    private function scalar(SqliteConnection $db, string $sql): mixed
    {
        return $db->querySingle($sql);
    }

    /** One repository pair on one connection, as the container builds it. */
    private function repository(): MediaManagerTitleRepository
    {
        $main = $this->createMainDatabase();
        $logger = self::createStub(LoggerInterface::class);

        return new MediaManagerTitleRepository($main, $logger, new SqliteRunnerFactory(), new TitleNameRepository($main, $logger, new SqliteRunnerFactory()));
    }

    /** @return array<string, mixed> */
    private function row(SqliteConnection $db): array
    {
        $res = $db->query('SELECT * FROM mediamanager_titles LIMIT 1');
        self::assertNotFalse($res);
        $row = $res->fetchArray(SQLITE3_ASSOC);
        self::assertIsArray($row);
        return $row;
    }

    private function db(): SqliteConnection
    {
        return $this->createMainDatabase()->getDb();
    }

    private function runMigration(): void
    {
        $taskDb = self::createStub(RuntimeDatabase::class);
        $taskDb->method('ensureAttached')->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));
        $cacheDb = self::createStub(CacheSchema::class);
        $cacheDb->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));
        (new SchemaMigrator(new \App\Core\Utils\SystemMonotonicClock(), $this->createMainDatabase(), self::createStub(LoggerInterface::class), $taskDb, $cacheDb, MigrationStates::temporary(), MigrationStates::temporaryLock()))->migrate();
    }

    private function createMainDatabase(): MainDatabase
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tempDir);
        return new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
    }

    public function testAFolderThatIsNotUtf8IsCounted(): void
    {
        $insert = $this->db()->prepare("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES (1, :path, '{$this->now}', '{$this->now}')");
        self::assertNotFalse($insert);
        $insert->bindValue(':path', "/media/Am\xE9lie", SQLITE3_TEXT);
        $insert->execute();

        self::assertSame(1, $this->repository()->countTitlesOver(["/media/Am\xE9lie/a.mkv", '/media/Other'])->getValue());
        self::assertSame(0, $this->repository()->countTitlesOver(["/media/Am\xE8lie/a.mkv"])->getValue());
    }
}
