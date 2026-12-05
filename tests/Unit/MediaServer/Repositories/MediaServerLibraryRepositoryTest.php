<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Repositories;

use App\MediaServer\MediaServerService;
use App\MediaServer\ValueObjects\MediaServerLibraryState;
use PHPUnit\Framework\TestCase;
use Tests\Support\MediaServerSatelliteDatabase;

final class MediaServerLibraryRepositoryTest extends TestCase
{
    use MediaServerSatelliteDatabase;

    private string $now = '2026-07-10 00:00:00';

    protected function setUp(): void
    {
        $this->setUpSatelliteDatabase();
    }

    /** Whether a library reads NFO files follows each listing, also one no walk followed. */
    public function testWhetherALibraryReadsNfoFilesIsStored(): void
    {
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, 'jellyfin-3', 'Jellyfin', 'jellyfin')");
        $state = static fn(?bool $reads): MediaServerLibraryState => new MediaServerLibraryState('1', 'u', 'Movies', 'movie', 1, 1, 1, readsNfo: $reads);
        $stored = fn(): mixed => $this->db()->querySingle('SELECT reads_nfo FROM mediaserver_libraries');
        self::assertTrue($this->libraries()->upsertLibraryState(3, MediaServerService::from('jellyfin'), $state(true), $this->now)->isSuccess());
        self::assertSame(1, $stored());
        self::assertTrue($this->libraries()->updateLibraryDisplayMetadata(3, $state(false), $this->now)->isSuccess());
        self::assertSame(0, $stored());
        self::assertTrue($this->libraries()->updateLibraryDisplayMetadata(3, $state(null), $this->now)->isSuccess());
        self::assertNull($stored());
    }

    /**
     * The order a library's series follow when they set none follows each listing, also one no walk
     * followed, and a listing that could not read it keeps the order stored before.
     */
    public function testTheEpisodeOrderALibraryFollowsIsStoredAndKeptWhenItWasNotRead(): void
    {
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, 'plex-3', 'Plex', 'plex')");
        $state = static fn(?string $order): MediaServerLibraryState => new MediaServerLibraryState('2', 'u', 'Series', 'show', 1, 1, 1, episodeOrder: $order);
        $stored = fn(): mixed => $this->db()->querySingle('SELECT episode_order FROM mediaserver_libraries');

        self::assertTrue($this->libraries()->upsertLibraryState(3, MediaServerService::from('plex'), $state('aired'), $this->now)->isSuccess());
        self::assertSame('aired', $stored());
        self::assertTrue($this->libraries()->updateLibraryDisplayMetadata(3, $state('tmdbAiring'), $this->now)->isSuccess());
        self::assertSame('tmdbAiring', $stored());
        self::assertTrue($this->libraries()->updateLibraryDisplayMetadata(3, $state(null), $this->now)->isSuccess());
        self::assertSame('tmdbAiring', $stored(), 'A listing that could not read the order keeps it.');
        self::assertTrue($this->libraries()->upsertLibraryState(3, MediaServerService::from('plex'), $state(null), $this->now)->isSuccess());
        self::assertSame('tmdbAiring', $stored(), 'A walk after such a listing keeps it too.');
    }

    public function testSectionStateRoundTripAndUpsertInPlace(): void
    {
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, 'plex-3', 'Plex', 'plex')");

        self::assertTrue($this->libraries()->upsertLibraryState(3, MediaServerService::from('plex'), new MediaServerLibraryState('1', 'uuid-a', 'Movies', 'movie', 1000, 900, 1000), $this->now)->isSuccess());

        $states = $this->libraries()->getLibraryStates(3);
        self::assertArrayHasKey(1, $states);
        $state = $states[1];
        self::assertSame('uuid-a', $state->uuid);
        self::assertSame('Movies', $state->title);
        self::assertSame('movie', $state->libraryType);
        self::assertSame(1000, $state->remoteUpdatedAt);
        self::assertSame(900, $state->remoteScannedAt);
        self::assertSame(1000, $state->remoteContentChangedAt);

        // A second upsert for the same (connection, section) updates in place. No dup row.
        self::assertTrue($this->libraries()->upsertLibraryState(3, MediaServerService::from('plex'), new MediaServerLibraryState('1', 'uuid-a', 'Movies', 'movie', 2000, 1900, 2000), '2026-07-11 00:00:00')->isSuccess());
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM mediaserver_libraries WHERE connection_id = 3'));
        self::assertSame(2000, $this->libraries()->getLibraryStates(3)[1]->remoteUpdatedAt);
        // created_at preserved across the update; updated_at advanced.
        self::assertSame($this->now, $this->scalar('SELECT created_at FROM mediaserver_libraries WHERE connection_id = 3 AND remote_library_id = 1'));
        self::assertSame('2026-07-11 00:00:00', $this->scalar('SELECT last_walked_at FROM mediaserver_libraries WHERE connection_id = 3 AND remote_library_id = 1'));
    }

    public function testSectionStateStoresNullEpochsAsNull(): void
    {
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type) VALUES (4, 'plex-4', 'Plex', 'plex')");

        self::assertTrue($this->libraries()->upsertLibraryState(4, MediaServerService::from('plex'), new MediaServerLibraryState('2', null, null, null, null, null, null), $this->now)->isSuccess());

        // NULL must round-trip as NULL, not be coerced to 0 (the nullableBinding contract).
        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM mediaserver_libraries WHERE connection_id = 4 AND remote_updated_at IS NOT NULL'));
        $state = $this->libraries()->getLibraryStates(4)[2];
        self::assertNull($state->uuid);
        self::assertNull($state->remoteUpdatedAt);
    }

    public function testDisplayMetadataRefreshPreservesWalkStateAndDoesNotCreateARegistryRow(): void
    {
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type) VALUES (5, 'plex-5', 'Plex', 'plex')");
        self::assertTrue($this->libraries()->upsertLibraryState(
            5,
            MediaServerService::from('plex'),
            new MediaServerLibraryState('1', 'uuid-a', 'Movies', 'movie', 1000, 900, 800, remoteSavedWatermark: 700, walkedEntryTotal: 42),
            $this->now,
        )->isSuccess());

        self::assertTrue($this->libraries()->updateLibraryDisplayMetadata(
            5,
            new MediaServerLibraryState('1', 'uuid-new', 'Cinema', 'show', 2000, 1900, 1800),
            '2026-07-11 00:00:00',
        )->isSuccess());

        $state = $this->libraries()->getLibraryStates(5)[1];
        self::assertSame('Cinema', $state->title);
        self::assertSame('show', $state->libraryType);
        self::assertSame('uuid-a', $state->uuid);
        self::assertSame(1000, $state->remoteUpdatedAt);
        self::assertSame($this->now, $state->lastWalkedAt);
        self::assertSame(700, $state->remoteSavedWatermark);
        self::assertSame(42, $state->walkedEntryTotal);

        self::assertTrue($this->libraries()->updateLibraryDisplayMetadata(
            5,
            new MediaServerLibraryState('2', null, 'New Library', 'movie', null, null, null),
            '2026-07-11 00:00:00',
        )->isSuccess());
        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM mediaserver_libraries WHERE connection_id = 5 AND remote_library_id = 2'));
    }

    /**
     * Every pass reads the library listing, so a refresh that changes nothing writes nothing, and
     * `updated_at` keeps the time a walk last wrote the row, which the incremental walk reads as
     * the time its baseline was recorded.
     */
    public function testAnUnchangedDisplayRefreshLeavesTheRowAsItWas(): void
    {
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type) VALUES (6, 'jellyfin-6', 'Jellyfin', 'jellyfin')");
        $state = new MediaServerLibraryState('1', null, 'Movies', 'movies', null, null, 800, remoteSavedWatermark: 700, walkedEntryTotal: 42);
        self::assertTrue($this->libraries()->upsertLibraryState(6, MediaServerService::from('jellyfin'), $state, $this->now)->isSuccess());

        $written = $this->libraries()->updateLibraryDisplayMetadata(6, $state, '2026-07-11 00:00:00');

        self::assertTrue($written->isSuccess());
        self::assertSame(0, $written->getValue());
        self::assertSame($this->now, $this->db()->querySingle('SELECT updated_at FROM mediaserver_libraries WHERE connection_id = 6'));
    }

    public function testPruneSectionsNotInKeepsReportedAndScopesToConnection(): void
    {
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type) VALUES (8, 'plex-8', 'Plex', 'plex')");
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type) VALUES (9, 'plex-9', 'Plex2', 'plex')");
        // Connection 8: sections 1, 2, 3. Connection 9: section 1 (must be untouched).
        foreach ([1, 2, 3] as $sid) {
            self::assertTrue($this->libraries()->upsertLibraryState(8, MediaServerService::from('plex'), new MediaServerLibraryState((string) $sid, "u{$sid}", "S{$sid}", 'movie', 100, 100, 100), $this->now)->isSuccess());
        }
        self::assertTrue($this->libraries()->upsertLibraryState(9, MediaServerService::from('plex'), new MediaServerLibraryState('1', 'u1', 'S1', 'movie', 100, 100, 100), $this->now)->isSuccess());

        // Plex now reports only sections 1 and 3 for connection 8 → section 2 is pruned.
        $deleted = $this->libraries()->pruneLibrariesNotIn(8, ['1', '3'])->getValue();
        self::assertSame(1, $deleted);
        self::assertSame([1, 3], array_keys($this->libraries()->getLibraryStates(8)));
        // The other connection's registry is never touched.
        self::assertSame([1], array_keys($this->libraries()->getLibraryStates(9)));

    }

    /**
     * A server that lists no library is more likely starting than emptied, so its empty list
     * removes no record, and the scan after it still knows when it read each library.
     */
    public function testAnEmptyListOfLibrariesRemovesNoRecord(): void
    {
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type) VALUES (8, 'plex-8', 'Plex', 'plex')");
        foreach ([1, 2] as $sid) {
            self::assertTrue($this->libraries()->upsertLibraryState(8, MediaServerService::from('plex'), new MediaServerLibraryState((string) $sid, "u{$sid}", "S{$sid}", 'movie', 100, 100, 100), $this->now)->isSuccess());
        }

        $pruned = $this->libraries()->pruneLibrariesNotIn(8, []);

        self::assertTrue($pruned->isSuccess());
        self::assertSame(0, $pruned->getValue());
        self::assertSame([1, 2], array_keys($this->libraries()->getLibraryStates(8)));
    }

    /** Library identifiers form a dense list after invalid and repeated entries are removed. */
    public function testLibraryIdsDeduplicateAndReturnAListAfterBlankEntries(): void
    {
        self::assertSame(['1', '2'], \App\MediaServer\Repositories\MediaServerLibraryRepository::distinctLibraryIds(['', '1', '1', '0', '2']));
    }
}
