<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Repositories;

use App\Config\SettingsRegistry;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Utils\Cast;
use App\MediaServer\MediaServerService;
use PHPUnit\Framework\TestCase;
use Tests\Support\MediaServerSatelliteDatabase;

final class MediaServerTargetRepositoryTest extends TestCase
{
    use MediaServerSatelliteDatabase;

    private string $now = '2026-07-10 00:00:00';

    /** The newest file id when the walk's listing started: Kept, Old, and Listed were tracked before it. */
    private const int TRACKED_BEFORE_THE_LISTING = 3;

    protected function setUp(): void
    {
        $this->setUpSatelliteDatabase();
        self::assertTrue($this->db()->exec("ATTACH DATABASE ':memory:' AS runtime"));
        (new RuntimeSchema())->ensure($this->db());
    }

    /**
     * The guid match takes the first title by id whose folder a served path holds, through
     * the id precedence, and remembers it as served.
     */
    public function testResolveTitleIdByGuidsTakesOnlyATitleUnderAServedPath(): void
    {
        $this->seedTitleChain(10, '/other/Show', '/other/Show/s01e01.mkv');
        $this->seedTitleChain(11, '/media/Show', '/media/Show/s01e01.mkv');
        self::assertTrue($this->db()->exec('UPDATE media_titles SET tvdb_id = 77 WHERE id IN (10, 11)'));
        $served = \App\MediaServer\Sync\MediaServerServedPaths::of(['/media']);

        self::assertSame(11, $this->targets()->resolveTitleIdByGuids(null, 77, null, $served));
        self::assertTrue($served->titleAnswer(11));
        self::assertNull($this->targets()->resolveTitleIdByGuids(null, 77, null, \App\MediaServer\Sync\MediaServerServedPaths::of(['/elsewhere'])));
    }

    public function testTitlePathReadsTheFolderAndNullForAnUnknownTitle(): void
    {
        $this->seedTitleChain(10, '/media/Show', '/media/Show/s01e01.mkv');

        self::assertSame('/media/Show', $this->targets()->titlePath(10));
        self::assertNull($this->targets()->titlePath(99));
    }

    // Targeted scoped sync

    public function testResolveInScopeTitlesIncludesTheCanonicalNameAndKindWithoutASatellite(): void
    {
        $this->seedTitleChain(10, '/media/Scrubs', '/media/Scrubs/s01e01.mkv');
        self::assertTrue($this->db()->exec("UPDATE media_titles SET title = 'Scrubs', kind = 'series' WHERE id = 10"));

        self::assertSame([10 => ['title' => 'Scrubs', 'kind' => 'series', 'title_path' => '/media/Scrubs', 'remote_items' => [], 'tvdb_id' => null, 'tmdb_id' => null]], $this->targets()->resolveInScopeTitles(1, MediaServerService::from('plex'), ['/media/Scrubs']));
    }

    /** A title's TMDB ID comes with it, because Emby is asked for a title by its TMDB ID before its name. */
    public function testResolveInScopeTitlesCarriesTheTmdbId(): void
    {
        $this->seedTitleChain(10, '/media/Heat', '/media/Heat/heat.mkv');
        self::assertTrue($this->db()->exec("UPDATE media_titles SET title = 'Heat', kind = 'movie', tmdb_id = 949 WHERE id = 10"));

        self::assertSame(949, $this->targets()->resolveInScopeTitles(1, MediaServerService::from('emby'), ['/media/Heat'])[10]['tmdb_id'] ?? null);
    }

    public function testResolveInScopeTitlesReturnsTitlesUnderPathWithRatingKey(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'plex-1', 'Plex', 'plex')");
        // Title 10. Synced (has a mediaserver_titles.remote_id), one file directly AT the scope path.
        $this->seedTitleChain(10, '/media/Show A', '/media/Show A/Season 01/s01e01.mkv');
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (10, 1, 'plex', 1, 555, 'series', '{$this->now}', '{$this->now}')");
        // Title 11. Synced, files BENEATH a scope path (prefix match).
        $this->seedTitleChain(11, '/media/Show B', '/media/Show B/Season 02/s02e03.mkv');
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (11, 1, 'plex', 1, 556, 'series', '{$this->now}', '{$this->now}')");
        // Title 12. Tracked but never synced (no mediaserver_titles row) → remote_id null.
        $this->seedTitleChain(12, '/media/Show C', '/media/Show C/s01e01.mkv');
        // Title 13. Outside scope (different root) → not returned.
        $this->seedTitleChain(13, '/other/Show D', '/other/Show D/s01e01.mkv');
        // Title 14. Under a path with a literal underscore; must not over-match.
        $this->seedTitleChain(14, '/media/Show_E', '/media/Show_E/s01e01.mkv');
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (14, 1, 'plex', 1, 557, 'series', '{$this->now}', '{$this->now}')");

        $resolved = $this->targets()->resolveInScopeTitles(1, MediaServerService::from('plex'), ['/media/Show A/Season 01', '/media/Show B', '/media/Show C']);

        // Titles 10 (exact), 11 (prefix), 12 (prefix, null remote_id), and NOT 13.
        self::assertSame([10, 11, 12], array_keys($resolved));
        self::assertSame(self::resolved('/media/Show A', ['555', 'series', '1']), $resolved[10]);
        self::assertSame(self::resolved('/media/Show B', ['556', 'series', '1']), $resolved[11]);
        // A never-synced title has no satellite row at all, so it has no remote item. Its
        // `title_path` is the only handle the split dispatch has for narrowing the fallback
        // walk to the library that actually holds it.
        self::assertSame(
            self::resolved('/media/Show C'),
            $resolved[12],
            'Never-synced title → no remote item, but a usable canonical path.',
        );

        // The literal-underscore title is NOT matched by a bare /media/Show prefix
        // (the `_` is escaped, so /media/Show_E requires /media/Show_E explicitly).
        $underscoreResolved = $this->targets()->resolveInScopeTitles(1, MediaServerService::from('plex'), ['/media/Show']);
        self::assertArrayNotHasKey(14, $underscoreResolved, 'A `_` in the scope path must not over-match as a wildcard.');
    }

    /** A fenced scan finds a title the server never named by its provider ids, so they come with the title. */
    public function testResolveInScopeTitlesCarriesTheProviderIdsOfTheTitle(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'jellyfin-1', 'Jellyfin', 'jellyfin')");
        $this->seedTitleChain(10, '/media/009-1 (2006)', '/media/009-1 (2006)/Season 01/s01e01.mkv');
        $db->exec('UPDATE media_titles SET tvdb_id = 80814, tmdb_id = 31337 WHERE id = 10');

        $resolved = $this->targets()->resolveInScopeTitles(1, MediaServerService::from('jellyfin'), ['/media/009-1 (2006)/Season 01']);

        self::assertSame(80814, $resolved[10]['tvdb_id'] ?? null);
        self::assertSame(31337, $resolved[10]['tmdb_id'] ?? null);
    }

    public function testResolveInScopeTitlesScopesToConnection(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'plex-1', 'Plex', 'plex')");
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (2, 'plex-2', 'Plex2', 'plex')");
        $this->seedTitleChain(10, '/media/Show', '/media/Show/s01e01.mkv');
        // Synced only for connection 1 → connection 2 sees remote_id null.
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (10, 1, 'plex', 1, 555, 'series', '{$this->now}', '{$this->now}')");

        $forConn1 = $this->targets()->resolveInScopeTitles(1, MediaServerService::from('plex'), ['/media']);
        self::assertSame(self::resolved('/media/Show', ['555', 'series', '1']), $forConn1[10] ?? null);

        $forConn2 = $this->targets()->resolveInScopeTitles(2, MediaServerService::from('plex'), ['/media']);
        self::assertSame(
            self::resolved('/media/Show'),
            $forConn2[10] ?? null,
            'Other connection → no remote item.',
        );
    }

    /**
     * The app-side staleness signal behind the section watermark gate: a section
     * Plex reports as unchanged still needs a walk when we started tracking files
     * beneath it after the last one.
     *
     * Its path predicate is a half-open range now, not `file_path LIKE :pattern`
     * (which scanned all 137k live rows, about 19 ms, once per section per scan), so
     * these pin the corners the range has to keep: the prefix boundary, the
     * literal underscore LIKE would have read as a wildcard, and the `deleted_at`
     * and `created_at` filters riding alongside it.
     */
    public function testHasLiveFilesAddedSinceMatchesOnlyTheSubtreeAndOnlyNewerRows(): void
    {
        $this->seedTitleChain(10, '/media/Show A', '/media/Show A/Season 01/s01e01.mkv');

        $before = '2000-01-01 00:00:00';
        $after = '2099-01-01 00:00:00';

        self::assertTrue($this->targets()->hasLiveFilesAddedSince('/media/Show A', $before));
        self::assertTrue($this->targets()->hasLiveFilesAddedSince('/media', $before), 'an ancestor prefix matches');
        self::assertTrue($this->targets()->hasLiveFilesAddedSince('/media/Show A/', $before), 'a trailing slash is normalized away');
        self::assertFalse($this->targets()->hasLiveFilesAddedSince('/media/Show A', $after), 'nothing was added after the watermark');
        self::assertFalse($this->targets()->hasLiveFilesAddedSince('/media/Show', $before), 'the range stops at the folder boundary');
        self::assertFalse($this->targets()->hasLiveFilesAddedSince('/other', $before));
        self::assertFalse($this->targets()->hasLiveFilesAddedSince('', $before), 'an empty prefix never means "everything"');
        self::assertFalse($this->targets()->hasLiveFilesAddedSince('/media/Show A', ''), 'an empty watermark is not a match-all');
    }

    /**
     * Each title's oldest live file, over every live file of the title. A deleted file does not
     * count, a title whose files are all deleted is absent, and so is an id no title has.
     */
    public function testOldestLiveFileMtimesTakesTheOldestLiveFileOfEachTitle(): void
    {
        $this->seedTitleChain(10, '/media/Music/A/One', '/media/Music/A/One/01.flac');
        $this->seedTitleChain(11, '/media/Music/A/Two', '/media/Music/A/Two/01.flac');
        $this->seedTitleChain(12, '/media/Music/A/Gone', '/media/Music/A/Gone/01.flac');
        $db = $this->db();
        $db->exec("UPDATE media_files SET file_mtime = 500 WHERE file_path = '/media/Music/A/One/01.flac'");
        $db->exec("INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                   VALUES ((SELECT id FROM media_items WHERE media_title_id = 10), '/media/Music/A/One/02.flac', '02.flac', 'flac', 1, 300, '{$this->now}')");
        $db->exec("INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at)
                   VALUES ((SELECT id FROM media_items WHERE media_title_id = 10), '/media/Music/A/One/03.flac', '03.flac', 'flac', 1, 100, '{$this->now}', '{$this->now}')");
        $db->exec("UPDATE media_files SET file_mtime = 700 WHERE file_path = '/media/Music/A/Two/01.flac'");
        $db->exec("UPDATE media_files SET deleted_at = '{$this->now}' WHERE file_path = '/media/Music/A/Gone/01.flac'");

        $oldest = $this->targets()->oldestLiveFileMtimes([10, 11, 12, 99]);
        ksort($oldest);

        self::assertSame([10 => 300, 11 => 700], $oldest);
        self::assertSame([], $this->targets()->oldestLiveFileMtimes([]));
    }

    /**
     * An album is short when one of its live tracks holds no file row of the connection. A cover
     * image, a deleted track, and a row of another connection do not count, and the oldest
     * missing track gives the mtime. Each folder that holds a missing track names one track the
     * connection does list in it, which is null when the folder holds none, so a title of two
     * discs names the disc its missing track is on.
     */
    public function testAlbumsWithUnlistedTracksNamesEachAlbumShortOfATrackOnTheConnection(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'emby-1', 'Emby', 'emby'), (2, 'jellyfin-1', 'Jellyfin', 'jellyfin')");
        $this->seedTitleChain(10, '/media/Music/A/Short', '/media/Music/A/Short/01.flac');
        $this->seedTitleChain(11, '/media/Music/A/Whole', '/media/Music/A/Whole/01.flac');
        $this->seedTitleChain(12, '/media/Music/A/Unknown', '/media/Music/A/Unknown/01.flac');
        $this->seedTitleChain(13, '/media/Music/A/Two Discs', '/media/Music/A/Two Discs/Disc 1/01.flac');
        $add = function (int $titleId, string $path, string $extension, int $mtime, bool $deleted = false): void {
            $deletedAt = $deleted ? "'{$this->now}'" : 'NULL';
            $this->db()->exec("INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at)
                               VALUES ((SELECT id FROM media_items WHERE media_title_id = {$titleId}), '{$path}', '" . basename($path) . "', '{$extension}', 1, {$mtime}, '{$this->now}', {$deletedAt})");
        };
        $add(10, '/media/Music/A/Short/02.flac', 'flac', 400);
        $add(10, '/media/Music/A/Short/03.flac', 'flac', 200);
        $add(10, '/media/Music/A/Short/04.flac', 'flac', 100, deleted: true);
        $add(11, '/media/Music/A/Whole/cover.jpg', 'jpg', 50);
        $add(13, '/media/Music/A/Two Discs/Disc 2/01.flac', 'flac', 900);
        $add(13, '/media/Music/A/Two Discs/Disc 2/02.flac', 'flac', 300);
        $db->exec("UPDATE media_files SET file_mtime = 900 WHERE filename = '01.flac'");
        $listed = function (int $connectionId, string $path, string $remoteId): void {
            $this->db()->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_id, remote_file_id, created_at, updated_at)
                               SELECT id, {$connectionId}, 'emby', '{$remoteId}', 'f-{$remoteId}', '{$this->now}', '{$this->now}' FROM media_files WHERE file_path = '{$path}'");
        };
        $listed(1, '/media/Music/A/Short/01.flac', 'trk-short');
        $listed(1, '/media/Music/A/Whole/01.flac', 'trk-whole');
        $listed(1, '/media/Music/A/Two Discs/Disc 1/01.flac', 'trk-disc-1');
        $listed(1, '/media/Music/A/Two Discs/Disc 2/01.flac', 'trk-disc-2');
        $listed(2, '/media/Music/A/Short/02.flac', 'jf-02');
        $listed(2, '/media/Music/A/Short/03.flac', 'jf-03');

        $short = $this->targets()->albumsWithUnlistedTracks(1, [10, 11, 12, 13, 99]);
        self::assertNotNull($short);
        ksort($short);

        self::assertSame([
            10 => ['oldest' => 200, 'newest_listed' => 900, 'listed_beside' => ['trk-short']],
            12 => ['oldest' => 900, 'newest_listed' => null, 'listed_beside' => null],
            13 => ['oldest' => 300, 'newest_listed' => 900, 'listed_beside' => ['trk-disc-2']],
        ], $short);
        self::assertSame([], $this->targets()->albumsWithUnlistedTracks(1, []));

        $db->exec("UPDATE media_files SET created_at = '2026-07-12 00:00:00' WHERE file_path = '/media/Music/A/Short/02.flac'");
        self::assertSame(
            [10 => ['oldest' => 400, 'newest_listed' => 900, 'listed_beside' => ['trk-short']]],
            $this->targets()->albumsWithUnlistedTracks(1, [10, 11, 12], '2026-07-11 00:00:00'),
            'a track tracked before the last full walk does not count, because that walk settled it',
        );
    }

    public function testHasLiveFilesAddedSinceIgnoresSoftDeletedRows(): void
    {
        $this->seedTitleChain(10, '/media/Gone', '/media/Gone/s01e01.mkv');
        $this->db()->exec("UPDATE media_files SET deleted_at = '{$this->now}' WHERE file_path = '/media/Gone/s01e01.mkv'");

        self::assertFalse($this->targets()->hasLiveFilesAddedSince('/media/Gone', '2000-01-01 00:00:00'));
    }

    public function testHasLiveFilesAddedSinceTreatsAnUnderscoreAsALiteral(): void
    {
        $this->seedTitleChain(14, '/media/Show_E', '/media/Show_E/s01e01.mkv');

        self::assertTrue($this->targets()->hasLiveFilesAddedSince('/media/Show_E', '2000-01-01 00:00:00'));
        self::assertFalse(
            $this->targets()->hasLiveFilesAddedSince('/media/ShowXE', '2000-01-01 00:00:00'),
            'a `_` in the stored path must not be readable as a single-character wildcard',
        );
    }

    /**
     * A `'0'` remote id or library id is a placeholder, not an identifier, and the scoped
     * dispatch keys off exactly these three fields to choose between fetching a title
     * directly and walking its whole library.
     *
     * Kills the two `LogicalAnd` mutants of `resolveInScopeTitles()`. A
     * title that reported `remote_id = '0'` as resolvable would be fetched by rating key
     * `0`, which answers nothing, and the title would then be silently dropped from the
     * run instead of falling back to the walk that can find it.
     */
    public function testAZeroRemoteOrLibraryIdReadsAsUnresolvedRatherThanAsAnIdentifier(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'plex-1', 'Plex', 'plex')");
        $this->seedTitleChain(10, '/media/Show A', '/media/Show A/s01e01.mkv');
        $this->seedTitleChain(11, '/media/Show B', '/media/Show B/s01e01.mkv');
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (10, 1, 'plex', '1', '0', 'series', '{$this->now}', '{$this->now}')");
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (11, 1, 'plex', '0', '556', 'series', '{$this->now}', '{$this->now}')");

        $resolved = $this->targets()->resolveInScopeTitles(1, MediaServerService::from('plex'), ['/media']);

        self::assertSame(
            self::resolved('/media/Show A'),
            $resolved[10],
            "remote_id '0' is not a rating key",
        );
        self::assertSame(
            self::resolved('/media/Show B', ['556', 'series', null]),
            $resolved[11],
            "library_id '0' is not a library",
        );
    }

    /**
     * A folder that is a location of two server libraries gives one title a remote item in
     * each. Both come back, in library order, so a targeted refresh fetches both and its
     * sweep never deletes the rows of the library it did not know about.
     */
    public function testATitleInTwoLibrariesReturnsBothRemoteItemsInLibraryOrder(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'plex-1', 'Plex', 'plex')");
        $this->seedTitleChain(10, '/media/Documentary', '/media/Documentary/s01e01.mkv');
        // Inserted in the reverse of the expected order, so the sort is what orders them.
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (10, 1, 'plex', '5', '1595748', 'series', '{$this->now}', '{$this->now}')");
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (10, 1, 'plex', '4', '1595753', 'series', '{$this->now}', '{$this->now}')");

        // Two overlapping scope paths repeat the title's rows. Each remote item comes back once.
        $resolved = $this->targets()->resolveInScopeTitles(1, MediaServerService::from('plex'), ['/media', '/media/Documentary']);

        self::assertSame([10], array_keys($resolved));
        self::assertSame(
            self::resolved('/media/Documentary', ['1595753', 'series', '4'], ['1595748', 'series', '5']),
            $resolved[10],
        );
    }

    /**
     * A server can split one title into two items in one library. Both come back, ordered
     * by remote id as an integer, so 9 sorts before 10.
     */
    public function testTwoItemsInOneLibraryAreOrderedByNumericRemoteId(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'plex-1', 'Plex', 'plex')");
        $this->seedTitleChain(10, '/media/Show', '/media/Show/s01e01.mkv');
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (10, 1, 'plex', '6', '10', 'series', '{$this->now}', '{$this->now}')");
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (10, 1, 'plex', '6', '9', 'series', '{$this->now}', '{$this->now}')");

        $resolved = $this->targets()->resolveInScopeTitles(1, MediaServerService::from('plex'), ['/media']);

        self::assertSame(self::resolved('/media/Show', ['9', 'series', '6'], ['10', 'series', '6']), $resolved[10]);
    }

    /**
     * The expected resolver entry for one title.
     *
     * @param array{0: string, 1: string|null, 2: string|null} ...$items remote id, library type and library id
     * @return array{title: string|null, kind: string|null, title_path: string|null, remote_items: list<array{remote_id: string, library_type: string|null, remote_library_id: string|null}>, tmdb_id: int|null}
     */
    private static function resolved(?string $titlePath, array ...$items): array
    {
        $remoteItems = [];
        foreach ($items as [$remoteId, $libraryType, $libraryId]) {
            $remoteItems[] = ['remote_id' => $remoteId, 'library_type' => $libraryType, 'remote_library_id' => $libraryId];
        }

        return ['title' => null, 'kind' => null, 'title_path' => $titlePath, 'remote_items' => $remoteItems, 'tvdb_id' => null, 'tmdb_id' => null];
    }

    /** A combined file resolves both linked entries and the primary volume without creating identity. */
    public function testAFileTargetRetainsTheCompleteCanonicalEntryChain(): void
    {
        $this->seedTitleChain(1, '/media/Show', '/media/Show/combined.mkv');
        $db = $this->db();
        $entry = (int) $db->querySingle('SELECT id FROM media_entries WHERE media_title_id = 1');
        $volume = (int) $db->querySingle('SELECT id FROM media_volumes WHERE media_title_id = 1');
        $item = (int) $db->querySingle('SELECT id FROM media_items WHERE media_title_id = 1');
        $db->exec("INSERT INTO media_entries (media_title_id, media_volume_id, number, created_at, updated_at) VALUES (1, {$volume}, 2, '2000-01-01 00:00:00', '2000-01-01 00:00:00')");
        $second = (int) $db->lastInsertRowID();
        $db->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES ({$entry}, {$item}, 1, 1, '2000-01-01 00:00:00'), ({$second}, {$item}, 1, 2, '2000-01-01 00:00:00')");

        $target = $this->targets()->resolveFileTarget('/media/Show/combined.mkv');
        self::assertNotNull($target);
        self::assertSame(1, $target['media_title_id']);
        self::assertSame([$entry, $second], $target['media_entry_ids']);
        self::assertSame($entry, $target['primary_media_entry_id']);
        self::assertSame($volume, $target['media_volume_id']);
        self::assertSame($target, $this->targets()->resolveFileTargetAmong(['/missing.mkv', '/media/Show/combined.mkv']));
        self::assertNull($this->targets()->resolveFileTarget('/media/Show/missing.mkv'));
        self::assertNull($this->targets()->findEntryIdByVolumeAndNumber($volume, 99));
    }

    /**
     * A library's size is the files a walk reads: a show counts its episodes, a movie counts
     * one, and only the asked libraries of the asked connection are counted.
     */
    public function testLibraryFileCountsSumEpisodesAndMoviesPerLibrary(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'plex-1', 'Plex', 'plex'), (2, 'plex-2', 'Plex 2', 'plex')");
        foreach ([10, 11, 12, 13, 14] as $titleId) {
            $this->seedTitleChain($titleId, "/media/T{$titleId}", "/media/T{$titleId}/f.mkv");
        }
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, leaf_count, created_at, updated_at) VALUES
            (10, 1, 'plex', '4', '100', 'series', 24, '{$this->now}', '{$this->now}'),
            (11, 1, 'plex', '4', '101', 'series', 0, '{$this->now}', '{$this->now}'),
            (12, 1, 'plex', '8', '102', 'movie', NULL, '{$this->now}', '{$this->now}'),
            (13, 1, 'plex', '9', '103', 'movie', NULL, '{$this->now}', '{$this->now}'),
            (14, 2, 'plex', '4', '104', 'series', 500, '{$this->now}', '{$this->now}')");

        self::assertEquals(['4' => 25, '8' => 1], $this->targets()->libraryFileCounts(1, ['4', '8', '77']));
        self::assertSame([], $this->targets()->libraryFileCounts(1, []));
    }

    /**
     * A proven walk keeps a file Tabularr tracked before the walk's listing started and wrote after the
     * watermark the walk read from, by more than the clock margin, and that holds no row of the
     * server. A file tracked after the listing started, a file written before that time, and a file
     * the server lists are not kept. A second walk keeps the older watermark, and the coverage
     * check leaves the kept file out after the watermark passes its modified time.
     */
    public function testAProvenWalkKeepsTheFilesTheServerHasNotScanned(): void
    {
        $watermark = 1_780_000_000;
        $written = $watermark + SettingsRegistry::MEDIASERVER_WALK_NEW_FILE_CLOCK_MARGIN_SECONDS + 1;
        $this->seedAbsenceCandidates($written);
        $targets = $this->targets();

        self::assertSame(1, $targets->recordFileAbsences(1, MediaServerService::from('jellyfin'), '/media', '2026-07-01 00:00:00', $watermark, self::TRACKED_BEFORE_THE_LISTING, $watermark + 100_000)->getValue());
        self::assertSame([['/media/Kept/k.mkv', $watermark]], $this->absences());

        self::assertSame(0, $targets->recordFileAbsences(1, MediaServerService::from('jellyfin'), '/media', '2026-07-01 00:00:00', $watermark + 50_000, $targets->newestMediaFileId()->getValue(), $watermark + 100_000)->getValue());
        self::assertSame([['/media/Kept/k.mkv', $watermark]], $this->absences(), 'The older proof stays.');

        $laterWatermark = $written + 50_000;
        self::assertFalse(
            $targets->hasUndecoratedFilesAddedSince(1, MediaServerService::from('jellyfin'), '/media/Kept', '2026-07-01 00:00:00', $laterWatermark, $watermark + 100_000),
            'The kept file sends no walk to the full walk after the watermark passes it.',
        );
        self::assertTrue(
            $targets->hasUndecoratedFilesAddedSince(1, MediaServerService::from('jellyfin'), '/media/Late', '2026-07-01 00:00:00', $laterWatermark, $watermark + 100_000),
            'A file no walk proved absent still counts.',
        );
    }

    /**
     * The rows of a file the server lists now or that is no longer live go at the next walk,
     * and the no-match check ends every row of its connection.
     */
    public function testAbsencesEndWhenTheServerListsTheFileOrTheConnectionMatchesNothing(): void
    {
        $watermark = 1_780_000_000;
        $this->seedAbsenceCandidates($watermark + SettingsRegistry::MEDIASERVER_WALK_NEW_FILE_CLOCK_MARGIN_SECONDS + 1);
        $targets = $this->targets();
        $record = fn(): mixed => $targets->recordFileAbsences(1, MediaServerService::from('jellyfin'), '/media', '2026-07-01 00:00:00', $watermark, self::TRACKED_BEFORE_THE_LISTING, $watermark + 100_000)->getValue();
        $record();
        self::assertCount(1, $this->absences());

        $this->db()->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at)
                           SELECT id, 1, 'jellyfin', 'jf-k', '{$this->now}', '{$this->now}' FROM media_files WHERE file_path = '/media/Kept/k.mkv'");
        $record();
        self::assertSame([], $this->absences(), 'The server lists the file now.');

        $this->db()->exec("DELETE FROM mediaserver_files WHERE remote_file_id = 'jf-k'");
        $record();
        $this->db()->exec("UPDATE media_files SET deleted_at = '{$this->now}' WHERE file_path = '/media/Kept/k.mkv'");
        $record();
        self::assertSame([], $this->absences(), 'The file is no longer live.');

        $this->db()->exec("UPDATE media_files SET deleted_at = NULL WHERE file_path = '/media/Kept/k.mkv'");
        $record();
        self::assertSame(1, $targets->forgetFileAbsences(1)->getValue());
        self::assertSame([], $this->absences());
    }

    /**
     * Five live videos under /media, tracked in this order: one the walk proves absent, one
     * written long before the watermark, one the server lists, and two Tabularr tracked after the
     * walk's listing started, which have the greater ids.
     */
    private function seedAbsenceCandidates(int $written): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'jellyfin-1', 'Jellyfin', 'jellyfin')");
        $this->seedTitleChain(10, '/media/Kept', '/media/Kept/k.mkv');
        $this->seedTitleChain(12, '/media/Old', '/media/Old/o.mkv');
        $this->seedTitleChain(13, '/media/Listed', '/media/Listed/l.mkv');
        self::assertSame(self::TRACKED_BEFORE_THE_LISTING, $this->targets()->newestMediaFileId()->getValue());
        $this->seedTitleChain(11, '/media/After', '/media/After/a.mkv');
        $this->seedTitleChain(14, '/media/Late', '/media/Late/late.mkv');
        $db->exec("UPDATE media_files SET file_mtime = {$written}");
        $db->exec("UPDATE media_files SET file_mtime = 1500000000 WHERE file_path = '/media/Old/o.mkv'");
        $db->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at)
                   SELECT id, 1, 'jellyfin', 'jf-l', '{$this->now}', '{$this->now}' FROM media_files WHERE file_path = '/media/Listed/l.mkv'");
    }

    /** @return list<array{string, int}> each kept file's path and the watermark that proved it absent */
    private function absences(): array
    {
        $result = $this->db()->query('SELECT mf.file_path, fa.read_from FROM runtime.mediaserver_file_absences fa JOIN media_files mf ON mf.id = fa.media_file_id ORDER BY mf.file_path');
        $rows = [];
        while ($result !== false && ($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = [Cast::toString($row[0]), Cast::toInt($row[1])];
        }

        return $rows;
    }
}
