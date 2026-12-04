<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Identity;

use App\Core\Models\ResultSubtype;
use App\Library\Identity\MediaIdentityPurgeRepository;
use Tests\Support\LibraryMutationDatabaseTest;

/** Pins move scope, orphan references, dependent rows, and chunk totals in memory. */
final class MediaIdentityPurgeRepositoryTest extends LibraryMutationDatabaseTest
{
    public function testMoveCountsRetainReasonBindingsWhenNarrowedToTitleIds(): void
    {
        foreach ([1, 2, 3] as $id) {
            $this->seedTrack($id);
        }
        $this->exec("UPDATE media_files SET deleted_at = '2026-01-02 00:00:00', deleted_reason = 'moved' WHERE id = 1");
        $this->exec("UPDATE media_files SET deleted_at = '2026-01-02 00:00:00', deleted_reason = 'renamed' WHERE id = 2");
        $repo = $this->repository();
        self::assertSame([1, 2], self::assertSucceeded($repo->collectTitleIdsEmptiedByMoves()));
        self::assertSame(2, self::assertSucceeded($repo->countTitlesEmptiedByMoves([1, 2, 3, 1])));
        self::assertSame(0, self::assertSucceeded($repo->countTitlesEmptiedByMoves([3])));
        $this->exec('DROP TABLE media_files');
        self::assertSame(ResultSubtype::DatabaseFailure, $repo->collectTitleIdsEmptiedByMoves()->getSubtype());
    }

    public function testOrphanEntryAndVolumeDeletionPreservesReferencesAndAddsEveryChunk(): void
    {
        $this->seedTrack();
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'manager', 'Manager', 'sonarr'), (2, 'server', 'Server', 'plex')");
        $this->exec("WITH RECURSIVE ids(n) AS (VALUES(2) UNION ALL SELECT n + 1 FROM ids WHERE n < 503)
            INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at)
            SELECT n, 1, n, '2026-01-01 00:00:00', '2026-01-01 00:00:00' FROM ids");
        $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at)
            SELECT id, id, 1, id, '2026-01-01 00:00:00', '2026-01-01 00:00:00' FROM media_volumes WHERE id > 1");
        foreach (['mediamanager_entries', 'mediaserver_entries'] as $table) {
            $connection = $table === 'mediamanager_entries' ? 1 : 2;
            $service = $table === 'mediamanager_entries' ? 'sonarr' : 'plex';
            $this->exec("INSERT INTO {$table} (media_entry_id, connection_id, service, created_at, updated_at)
                SELECT id, {$connection}, '{$service}', '2026-01-01 00:00:00', '2026-01-01 00:00:00' FROM media_entries");
        }
        $this->exec("INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, created_at, updated_at)
            SELECT id, 'themoviedb', 'person', '2026-01-01 00:00:00', '2026-01-01 00:00:00' FROM media_entries");
        foreach (['mediamanager_volumes', 'mediaserver_volumes'] as $table) {
            $connection = $table === 'mediamanager_volumes' ? 1 : 2;
            $service = $table === 'mediamanager_volumes' ? 'sonarr' : 'plex';
            $this->exec("INSERT INTO {$table} (media_volume_id, connection_id, service, created_at, updated_at)
                SELECT id, {$connection}, '{$service}', '2026-01-01 00:00:00', '2026-01-01 00:00:00' FROM media_volumes");
        }
        $repo = $this->repository();
        self::assertSame(502, self::assertSucceeded($repo->deleteOrphanedMediaEntries(range(1, 503))));
        self::assertSame([['id' => 1]], $this->rows('SELECT id FROM media_entries'));
        self::assertSame([['media_entry_id' => 1]], $this->rows('SELECT media_entry_id FROM mediamanager_entries'));
        self::assertSame([['media_entry_id' => 1]], $this->rows('SELECT media_entry_id FROM mediaserver_entries'));
        self::assertSame([['media_entry_id' => 1]], $this->rows('SELECT media_entry_id FROM metadataprovider_entry_matches'));
        self::assertSame(502, self::assertSucceeded($repo->deleteOrphanedMediaVolumes(range(1, 503))));
        self::assertSame([['id' => 1]], $this->rows('SELECT id FROM media_volumes'));
        self::assertSame([['media_volume_id' => 1]], $this->rows('SELECT media_volume_id FROM mediamanager_volumes'));
        self::assertSame([['media_volume_id' => 1]], $this->rows('SELECT media_volume_id FROM mediaserver_volumes'));
        self::assertSame(0, self::assertSucceeded($repo->deleteOrphanedMediaEntries([])));
        self::assertSame(0, self::assertSucceeded($repo->deleteOrphanedMediaVolumes([])));
    }

    private function repository(): MediaIdentityPurgeRepository
    {
        return new MediaIdentityPurgeRepository($this->main, $this->logger, $this->factory);
    }
}
