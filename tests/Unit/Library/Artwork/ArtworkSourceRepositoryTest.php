<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Artwork;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Library\Artwork\ArtworkSourceRepository;
use App\MediaServer\MediaServerService;
use PHPUnit\Framework\TestCase;
use SQLite3;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Covers {@see ArtworkSourceRepository}. The per-source artwork-coordinate resolver
 * (docs/METADATA_SOURCES.md "The merge rule"). The load-bearing behavior is the
 * deterministic "winning row" selection when a canonical title has several satellite
 * rows: for Servarr the lowest `connection_id`; for a media server the full
 * {@see \App\MediaServer\Support\MediaServerWinningRow} tiebreak (connection to kind-matches-section
 * to library_id to id). Also the guards: a non-positive id, no rows, a NULL source id,
 * and a NULL resolved id all resolve to `null`.
 *
 * Runs against a real, fully-migrated temp SQLite database, so the ORDER BY tiebreak is
 * exercised by SQLite itself rather than asserted in the abstract. Each seed row adds the
 * connection it names, turned on, because a connection that is off or deleted gives no artwork.
 */
final class ArtworkSourceRepositoryTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir;
    private SqliteConnection $db;
    private ArtworkSourceRepository $repository;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('artsrc');

        $this->db = new SqliteConnection($this->tempDir . '/library.db');
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $this->migrate($this->db);
        $this->db->exec('PRAGMA foreign_keys = OFF');

        $this->repository = new ArtworkSourceRepository(
            $mainDatabase,
            new SqliteRunnerFactory(),
            self::createStub(LoggerInterface::class),
        );
    }

    protected function tearDown(): void
    {
        $this->db->close();
        @unlink($this->tempDir . '/library.db');
    }

    // resolveServarrSource

    public function testResolveServarrSourceRejectsNonPositiveId(): void
    {
        self::assertNull($this->repository->resolveServarrSource(0));
    }

    public function testResolveServarrSourceReturnsNullWhenNoRows(): void
    {
        $this->seedTitle(1, 'movie');

        self::assertNull($this->repository->resolveServarrSource(1));
    }

    public function testResolveServarrSourcePicksTheLowestConnectionId(): void
    {
        $this->seedTitle(1, 'movie');
        $this->seedServarr(1, connectionId: 3, servarrTitleId: 300);
        $this->seedServarr(1, connectionId: 1, servarrTitleId: 100);

        self::assertSame(
            ['servarr_title_id' => 100, 'servarr_artist_id' => null, 'connection_id' => 1, 'artwork_flags' => null],
            $this->repository->resolveServarrSource(1),
        );
    }

    public function testResolveServarrSourcePassesOverAConnectionThatIsOff(): void
    {
        $this->seedTitle(1, 'movie');
        $this->seedServarr(1, connectionId: 3, servarrTitleId: 300);
        $this->seedServarr(1, connectionId: 1, servarrTitleId: 100);
        $this->db->exec('UPDATE connections SET enabled = 0 WHERE id = 1');

        self::assertSame(
            ['servarr_title_id' => 300, 'servarr_artist_id' => null, 'connection_id' => 3, 'artwork_flags' => null],
            $this->repository->resolveServarrSource(1),
        );

        $this->db->exec("UPDATE connections SET deleted_at = '2026-11-30 00:00:00' WHERE id = 3");

        self::assertNull($this->repository->resolveServarrSource(1));
    }

    public function testResolveServarrSourceIncludesTheArtistCoverIdForLidarrFanart(): void
    {
        $this->seedTitle(1, 'album');
        $this->seedServarr(1, connectionId: 1, servarrTitleId: 4707, servarrArtistId: 3166, artworkFlags: 9);

        self::assertSame(
            ['servarr_title_id' => 4707, 'servarr_artist_id' => 3166, 'connection_id' => 1, 'artwork_flags' => 9],
            $this->repository->resolveServarrSource(1),
        );
    }

    public function testResolveServarrSourceSkipsRowsWithNullSourceId(): void
    {
        $this->seedTitle(1, 'movie');
        // The lower connection has a NULL servarr_title_id to excluded by the WHERE.
        $this->seedServarr(1, connectionId: 1, servarrTitleId: null);
        $this->seedServarr(1, connectionId: 2, servarrTitleId: 200);

        self::assertSame(
            ['servarr_title_id' => 200, 'servarr_artist_id' => null, 'connection_id' => 2, 'artwork_flags' => null],
            $this->repository->resolveServarrSource(1),
        );
    }

    // resolveMediaServerSource for Plex

    public function testResolveMediaServerSourceForPlexRejectsNonPositiveId(): void
    {
        self::assertNull($this->repository->resolveMediaServerSource(-1, MediaServerService::from('plex')));
    }

    public function testResolveMediaServerSourceForPlexReturnsNullWhenNoRows(): void
    {
        $this->seedTitle(1, 'series');

        self::assertNull($this->repository->resolveMediaServerSource(1, MediaServerService::from('plex')));
    }

    public function testResolveMediaServerSourceForPlexPrefersSectionTypeMatchingTheKindWithinAConnection(): void
    {
        // Same connection to the kind-match tiebreak decides: 'series' matches 'series'.
        $this->seedTitle(1, 'series');
        $this->seedPlex(1, connectionId: 1, ratingKey: 900, sectionType: 'movie', sectionId: 10);
        $this->seedPlex(1, connectionId: 1, ratingKey: 901, sectionType: 'series', sectionId: 11, artworkFlags: 5);

        self::assertSame(
            ['remote_id' => '901', 'artist_remote_id' => null, 'connection_id' => 1, 'artwork_flags' => 5, 'remote_updated_at' => null],
            $this->repository->resolveMediaServerSource(1, MediaServerService::from('plex')),
        );
    }

    public function testResolveMediaServerSourceForPlexConnectionIdOutranksTheKindMatch(): void
    {
        // connection_id is the primary key of the tiebreak. The lower connection wins
        // even though its library_type does NOT match the kind.
        $this->seedTitle(1, 'series');
        $this->seedPlex(1, connectionId: 1, ratingKey: 900, sectionType: 'movie', sectionId: 10);
        $this->seedPlex(1, connectionId: 2, ratingKey: 901, sectionType: 'series', sectionId: 11);

        self::assertSame(
            ['remote_id' => '900', 'artist_remote_id' => null, 'connection_id' => 1, 'artwork_flags' => null, 'remote_updated_at' => null],
            $this->repository->resolveMediaServerSource(1, MediaServerService::from('plex')),
        );
    }

    // helpers

    private function seedTitle(int $id, string $kind): void
    {
        $this->db->exec(sprintf(
            "INSERT INTO media_titles (id, title_path, kind, created_at, updated_at)
             VALUES (%d, '/t%d', '%s', '2026-01-01 00:00:00', '2026-01-01 00:00:00')",
            $id,
            $id,
            SQLite3::escapeString($kind),
        ));
    }

    private function seedServarr(
        int $mediaTitleId,
        int $connectionId,
        ?int $servarrTitleId,
        ?int $servarrArtistId = null,
        ?int $artworkFlags = null,
    ): void {
        $this->db->exec(sprintf(
            "INSERT INTO mediamanager_titles (
                media_title_id, connection_id, remote_id, artist_remote_id, artwork_flags, created_at, updated_at, service) VALUES (%d, %d, %s, %s, %s, '2026-01-01 00:00:00', '2026-01-01 00:00:00', 'sonarr')",
            $mediaTitleId,
            $connectionId,
            $servarrTitleId === null ? 'NULL' : (string) $servarrTitleId,
            $servarrArtistId === null ? 'NULL' : (string) $servarrArtistId,
            $artworkFlags === null ? 'NULL' : (string) $artworkFlags,
        ));
        $this->connectionOn($connectionId, 'sonarr');
    }

    private function connectionOn(int $id, string $type): void
    {
        $this->db->exec(sprintf(
            "INSERT OR IGNORE INTO connections (id, config_key, name, type, created_at, updated_at)
             VALUES (%d, '%s-%d', '%s', '%s', '2026-01-01 00:00:00', '2026-01-01 00:00:00')",
            $id,
            $type,
            $id,
            $type,
            $type,
        ));
    }

    private function seedPlex(int $mediaTitleId, int $connectionId, ?int $ratingKey, ?string $sectionType, int $sectionId, ?int $artworkFlags = null): void
    {
        $this->db->exec(sprintf(
            "INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, library_type, remote_library_id, artwork_flags, created_at, updated_at)
             VALUES (%d, %d, 'plex', %s, %s, %d, %s, '2026-01-01 00:00:00', '2026-01-01 00:00:00')",
            $mediaTitleId,
            $connectionId,
            $ratingKey === null ? 'NULL' : (string) $ratingKey,
            $sectionType === null ? 'NULL' : "'" . SQLite3::escapeString($sectionType) . "'",
            $sectionId,
            $artworkFlags === null ? 'NULL' : (string) $artworkFlags,
        ));
        $this->connectionOn($connectionId, 'plex');
    }

    private function migrate(SqliteConnection $db): void
    {
        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('getDb')->willReturn($db);

        $taskDb = self::createStub(RuntimeDatabase::class);
        $taskDb->method('ensureAttached')->willReturn(Result::success('attached', LogLevel::Debug));
        $cacheDb = self::createStub(CacheSchema::class);
        $cacheDb->method('ensure')->willReturn(Result::success('ensured', LogLevel::Debug));

        (new SchemaMigrator(new \App\Core\Utils\SystemMonotonicClock(), $libraryDb, self::createStub(LoggerInterface::class), $taskDb, $cacheDb, MigrationStates::temporary(), MigrationStates::temporaryLock()))->migrate();
    }

    /** Remote and connection ids accept one and reject zero independently. */
    public function testArtworkCoordinatesRespectThePositiveIdBoundaries(): void
    {
        $this->seedTitle(1, 'movie');
        $this->seedServarr(1, 1, 1, 0);
        $this->seedPlex(1, 1, 1, 'movie', 1);
        self::assertSame(['servarr_title_id' => 1, 'servarr_artist_id' => null, 'connection_id' => 1, 'artwork_flags' => null], $this->repository->resolveServarrSource(1));
        self::assertSame(['remote_id' => '1', 'artist_remote_id' => null, 'connection_id' => 1, 'artwork_flags' => null, 'remote_updated_at' => null], $this->repository->resolveMediaServerSource(1, MediaServerService::from('plex')));
        foreach (['remote_id', 'connection_id'] as $column) {
            self::assertTrue($this->db->exec("UPDATE mediamanager_titles SET remote_id = '1', connection_id = 1, $column = 0"));
            self::assertTrue($this->db->exec("UPDATE mediaserver_titles SET remote_id = '1', connection_id = 1, $column = 0"));
            self::assertNull($this->repository->resolveServarrSource(1));
            self::assertNull($this->repository->resolveMediaServerSource(1, MediaServerService::from('plex')));
        }
    }

    /** An album's row names its artist's id, and a blank or zero artist id reads as none. */
    public function testAnAlbumsMediaServerCoordinatesNameItsArtist(): void
    {
        $this->seedTitle(1, 'album');
        $this->seedPlex(1, 1, 3001, 'artist', 1, 5);
        self::assertTrue($this->db->exec("UPDATE mediaserver_titles SET artist_remote_id = '2001'"));
        self::assertSame(
            ['remote_id' => '3001', 'artist_remote_id' => '2001', 'connection_id' => 1, 'artwork_flags' => 5, 'remote_updated_at' => null],
            $this->repository->resolveMediaServerSource(1, MediaServerService::from('plex')),
        );
        foreach (["''", "'0'", 'NULL'] as $none) {
            self::assertTrue($this->db->exec("UPDATE mediaserver_titles SET artist_remote_id = $none"));
            self::assertNull($this->repository->resolveMediaServerSource(1, MediaServerService::from('plex'))['artist_remote_id'] ?? null);
        }
    }

    /** A database failure produces no artwork coordinates. */
    public function testFailedArtworkQueriesReturnNull(): void
    {
        self::assertTrue($this->db->exec('DROP TABLE mediamanager_titles'));
        self::assertTrue($this->db->exec('DROP TABLE mediaserver_titles'));
        self::assertNull($this->repository->resolveServarrSource(1));
        self::assertNull($this->repository->resolveMediaServerSource(1, MediaServerService::from('plex')));
        self::assertNull($this->repository->resolveMediaServerSource(1, MediaServerService::from('jellyfin')));
    }

    /** Media-server coordinates preserve hexadecimal ids and remain service scoped. */
    public function testMediaServerCoordinatesPreserveTextIdsAndRejectPlaceholders(): void
    {
        $this->seedTitle(1, 'movie');
        $this->seedPlex(1, 1, 123, 'movie', 1);
        self::assertTrue($this->db->exec("INSERT INTO mediaserver_titles
            (media_title_id, connection_id, service, remote_id, library_type, remote_library_id, artwork_flags, created_at, updated_at)
            VALUES (1, 2, 'jellyfin', '  abcdef1234567890  ', 'movie', 'library', 7, '2026-10-10 00:00:00', '2026-10-10 00:00:00')"));
        $this->connectionOn(2, 'jellyfin');
        $service = MediaServerService::from('jellyfin');
        self::assertSame(['remote_id' => 'abcdef1234567890', 'artist_remote_id' => null, 'connection_id' => 2, 'artwork_flags' => 7, 'remote_updated_at' => null], $this->repository->resolveMediaServerSource(1, $service));
        self::assertNull($this->repository->resolveMediaServerSource(0, $service));
        self::assertNull($this->repository->resolveMediaServerSource(99, $service));
        self::assertNull($this->repository->resolveMediaServerSource(1, MediaServerService::from('emby')));
        foreach (["remote_id = ''", "remote_id = '0'", "remote_id = '   '", "remote_id = 'valid', connection_id = 0"] as $assignment) {
            self::assertTrue($this->db->exec("UPDATE mediaserver_titles SET $assignment WHERE service = 'jellyfin'"));
            self::assertNull($this->repository->resolveMediaServerSource(1, $service));
        }
    }

}
