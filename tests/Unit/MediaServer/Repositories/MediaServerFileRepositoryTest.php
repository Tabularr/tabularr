<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Repositories;

use App\MediaServer\MediaServerService;
use App\MediaServer\ValueObjects\MediaServerLibraryState;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\MediaServerSatelliteDatabase;

final class MediaServerFileRepositoryTest extends TestCase
{
    use AssertsResults;
    use MediaServerSatelliteDatabase;

    private string $now = '2026-07-10 00:00:00';

    protected function setUp(): void
    {
        $this->setUpSatelliteDatabase();
    }

    // Shared-part upsert converges to the lowest remote_id

    /**
     * The identity columns converge on the lowest remote_id and stay there, and a re-sync
     * that changes nothing writes nothing. It records the row as seen instead, so the stale
     * sweep of that run keeps it. See {@see MediaServerFileRepository::upsertFile()}.
     */
    public function testUpsertFileSharedPartConvergesToLowestRatingKeyAndWritesOnlyAChange(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'plex-1', 'Plex', 'plex')");
        $db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (1, NULL, '/lib/Show/S01E01-E02.mkv', 'S01E01-E02.mkv', 'mkv', 1, 1, '{$this->now}')");

        // Sync E2 first (higher remote_id), then E1 (lower) over the SAME part.
        self::assertSucceeded($this->files()->upsertFile(1, MediaServerService::from('plex'), 1, $this->plexFile(partId: 500, ratingKey: 200, mediaId: 20, libraryId: 3, addedAt: '2026-01-02 00:00:00'), '2026-07-10 00:00:00'));
        self::assertSucceeded($this->files()->upsertFile(1, MediaServerService::from('plex'), 1, $this->plexFile(partId: 500, ratingKey: 100, mediaId: 10, libraryId: 3, addedAt: '2026-01-01 00:00:00'), '2026-07-10 01:00:00'));

        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM mediaserver_files'), 'One shared part = one row.');
        self::assertSame('100', $this->scalar('SELECT remote_id FROM mediaserver_files WHERE remote_file_id = 500'), 'Lowest remote_id (E1) wins.');
        self::assertSame('10', $this->scalar('SELECT remote_media_id FROM mediaserver_files WHERE remote_file_id = 500'), 'Identity columns follow the winner.');
        self::assertSame('2026-01-01 00:00:00', $this->scalar('SELECT remote_added_at FROM mediaserver_files WHERE remote_file_id = 500'));
        self::assertSame('2026-07-10 01:00:00', $this->scalar('SELECT updated_at FROM mediaserver_files WHERE remote_file_id = 500'), 'A change stamps the run.');

        // An identical re-sync writes nothing and records the part as seen by its run.
        $same = $this->files()->upsertFile(1, MediaServerService::from('plex'), 1, $this->plexFile(partId: 500, ratingKey: 100, mediaId: 10, libraryId: 3, addedAt: '2026-01-01 00:00:00'), '2026-07-11 09:00:00');
        self::assertSame(0, self::assertSucceeded($same));
        self::assertSame('2026-07-10 01:00:00', $this->scalar('SELECT updated_at FROM mediaserver_files WHERE remote_file_id = 500'), 'An identical re-sync leaves the row as it was.');
        self::assertSame(1, $this->rowCount("SELECT COUNT(*) FROM temp.mediaserver_seen_rows WHERE row_table = 'mediaserver_files' AND remote_key = '500' AND seen_at = '2026-07-11 09:00:00'"));

        // Re-syncing the losing row (E2) never flips the winner back and changes nothing.
        self::assertSucceeded($this->sweeps()->openSeenRows(1, '2026-07-12 09:00:00'));
        $losing = $this->files()->upsertFile(1, MediaServerService::from('plex'), 1, $this->plexFile(partId: 500, ratingKey: 200, mediaId: 20, libraryId: 3, addedAt: '2026-01-02 00:00:00'), '2026-07-12 09:00:00');
        self::assertSame(0, self::assertSucceeded($losing));
        self::assertSame('100', $this->scalar('SELECT remote_id FROM mediaserver_files WHERE remote_file_id = 500'), 'The higher remote_id never flips the winner back.');
        self::assertSame('10', $this->scalar('SELECT remote_media_id FROM mediaserver_files WHERE remote_file_id = 500'), 'A losing re-sync never takes the identity columns.');
        self::assertSame(0, self::assertSucceeded($this->sweeps()->sweepStale(1, '2026-07-12 09:00:00', ['3'])), 'The part was seen, so the sweep keeps it.');
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM mediaserver_files'));

        // A file-status change writes the row and stamps the run.
        $changed = $this->files()->upsertFile(1, MediaServerService::from('plex'), 1, ['file_exists' => false] + $this->plexFile(partId: 500, ratingKey: 100, mediaId: 10, libraryId: 3, addedAt: '2026-01-01 00:00:00'), '2026-07-13 09:00:00');
        self::assertSame(1, self::assertSucceeded($changed));
        self::assertSame('2026-07-13 09:00:00', $this->scalar('SELECT updated_at FROM mediaserver_files WHERE remote_file_id = 500'));
    }

    /**
     * The regression this guards: an unchanged file row that the upsert declined to
     * re-stamp was then deleted by the very next sweep, because "not stamped this run"
     * is exactly how the sweep identifies a row Plex no longer has. A force refresh over
     * an untouched library wiped every mediaserver_files row it had just skipped.
     */
    public function testAnUnchangedFileRowSurvivesTheSweepThatFollowsItsResync(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'plex-1', 'Plex', 'plex')");
        $db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (1, NULL, '/lib/Movie/movie.mkv', 'movie.mkv', 'mkv', 1, 1, '{$this->now}')");

        $file = $this->plexFile(partId: 500, ratingKey: 100, mediaId: 10, libraryId: 3, addedAt: '2026-01-01 00:00:00');
        self::assertSucceeded($this->files()->upsertFile(1, MediaServerService::from('plex'), 1, $file, '2026-07-10 00:00:00'));

        // A later run re-syncs byte-identical data, then sweeps its own section.
        $secondRun = '2026-07-11 00:00:00';
        self::assertSucceeded($this->sweeps()->openSeenRows(1, $secondRun));
        self::assertSucceeded($this->files()->upsertFile(1, MediaServerService::from('plex'), 1, $file, $secondRun));
        self::assertSame(0, $this->sweeps()->sweepStale(1, $secondRun, ['3'])->getValue(), 'Nothing is stale — the row was just re-synced.');

        self::assertSame(
            1,
            $this->rowCount('SELECT COUNT(*) FROM mediaserver_files WHERE remote_file_id = 500'),
            'An unchanged row must survive the sweep of the run that just re-synced it.',
        );
    }

    /**
     * The text id regression the numeric-first CASE in {@see
     * MediaServerFileRepository::upsertFile()} exists to prevent. With `remote_id` stored as TEXT,
     * a plain `excluded.remote_id <= t.remote_id` compares lexicographically, so '9' reads as
     * GREATER than '100' and the shared-file identity columns land on the wrong episode. Rating key
     * 9 must win over 100 exactly as it did when the column was an INTEGER.
     */
    public function testSharedFileWinnerComparesRemoteIdsNumericallyNotLexicographically(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'plex-1', 'Plex', 'plex')");
        $db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (1, NULL, '/lib/Show/S01E01-E02.mkv', 'S01E01-E02.mkv', 'mkv', 1, 1, '{$this->now}')");

        // 100 first, then 9. Lexicographically '9' > '100', so a text compare would keep 100.
        self::assertSucceeded($this->files()->upsertFile(1, MediaServerService::from('plex'), 1, $this->plexFile(partId: 500, ratingKey: 100, mediaId: 20, libraryId: 3, addedAt: '2026-01-02 00:00:00'), '2026-07-10 00:00:00'));
        self::assertSucceeded($this->files()->upsertFile(1, MediaServerService::from('plex'), 1, $this->plexFile(partId: 500, ratingKey: 9, mediaId: 10, libraryId: 3, addedAt: '2026-01-01 00:00:00'), '2026-07-10 01:00:00'));

        self::assertSame('9', $this->scalar('SELECT remote_id FROM mediaserver_files WHERE remote_file_id = 500'));
        self::assertSame('10', $this->scalar('SELECT remote_media_id FROM mediaserver_files WHERE remote_file_id = 500'));
    }

    /**
     * A Plex file payload in the shape the shared repository takes: every remote id is
     * TEXT, stringified at the mapper boundary exactly as PlexSyncService does.
     *
     * @return array{remote_id: string, remote_media_id: string, remote_file_id: string, library_id: string, file_exists: bool, file_accessible: bool, has_preview_thumbnails: bool, remote_added_at: string, remote_updated_at: string}
     */
    private function plexFile(int $partId, int $ratingKey, int $mediaId, int $libraryId, string $addedAt): array
    {
        return [
            'remote_id'              => (string) $ratingKey,
            'remote_media_id'        => (string) $mediaId,
            'remote_file_id'         => (string) $partId,
            'library_id'             => (string) $libraryId,
            'file_exists'            => true,
            'file_accessible'        => true,
            'has_preview_thumbnails' => false,
            'remote_added_at'        => $addedAt,
            'remote_updated_at'      => $addedAt,
        ];
    }

    /** Every write stamps the caller's service onto the row. */
    public function testEveryUpsertStampsTheServiceDiscriminator(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'plex-1', 'Plex', 'plex')");
        $db->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES (1, '/lib/Movie', '{$this->now}', '{$this->now}')");
        $db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (1, NULL, '/lib/Movie/m.mkv', 'm.mkv', 'mkv', 1, 1, '{$this->now}')");

        self::assertSucceeded($this->titles()->upsertTitle(1, MediaServerService::from('plex'), 1, ['remote_id' => '99'], $this->now));
        self::assertSucceeded($this->files()->upsertFile(1, MediaServerService::from('plex'), 1, $this->plexFile(partId: 1, ratingKey: 99, mediaId: 1, libraryId: 1, addedAt: $this->now), $this->now));
        self::assertTrue($this->tags()->upsertLabels(1, MediaServerService::from('plex'), [7 => 'Favorite'])->isSuccess());
        self::assertTrue($this->libraries()->upsertLibraryState(1, MediaServerService::from('plex'), new MediaServerLibraryState('1', 'u', 'Movies', 'movie', 1, 1, 1), $this->now)->isSuccess());

        self::assertSame('plex', $this->scalar('SELECT service FROM mediaserver_titles WHERE remote_id = 99'));
        self::assertSame('plex', $this->scalar('SELECT service FROM mediaserver_files WHERE remote_file_id = 1'));
        self::assertSame('plex', $this->scalar('SELECT service FROM mediaserver_labels WHERE remote_tag_id = 7'));
        self::assertSame('plex', $this->scalar('SELECT service FROM mediaserver_libraries WHERE connection_id = 1'));
    }

    /** Flag updates address one connection and remote file with nullable boolean values. */
    public function testFileStatusFlagsAreScopedAndNullable(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'one', 'One', 'plex'), (2, 'two', 'Two', 'plex')");
        $db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (1, '/lib/a.mkv', 'a.mkv', 'mkv', 1, 1, '2026-07-10 00:00:00')");
        foreach ([[1, 'same'], [2, 'same'], [1, 'other']] as [$connection, $remote]) {
            self::assertSucceeded($this->files()->upsertFile($connection, MediaServerService::from('plex'), 1, ['remote_file_id' => $remote, 'file_exists' => true, 'file_accessible' => true], $this->now));
        }
        $this->files()->updateFileStatusFlags(1, 'same', false, null, '2026-07-11 00:00:00');
        self::assertSame(
            ['file_exists' => 0, 'file_accessible' => null, 'updated_at' => '2026-07-11 00:00:00'],
            $db->querySingle("SELECT file_exists, file_accessible, updated_at FROM mediaserver_files WHERE connection_id = 1 AND remote_file_id = 'same'", true),
        );
        self::assertSame(2, $this->rowCount("SELECT COUNT(*) FROM mediaserver_files WHERE file_exists = 1 AND file_accessible = 1 AND updated_at = '2026-07-10 00:00:00'"));
    }

    /** Chunked deletion removes all requested rows and retains a file outside the set. */
    public function testDeleteFileIdsCrossesTheChunkBoundary(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'one', 'One', 'plex')");
        $db->exec("WITH RECURSIVE ids(id) AS (SELECT 1 UNION ALL SELECT id + 1 FROM ids WHERE id < 502) INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at) SELECT id, '/lib/' || id || '.mkv', id || '.mkv', 'mkv', 1, 1, '2026-07-10 00:00:00' FROM ids");
        $db->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) SELECT id, 1, 'plex', CAST(id AS TEXT), '2026-07-10 00:00:00', '2026-07-10 00:00:00' FROM media_files");
        $result = $this->files()->deleteFilesByMediaFileIds(range(1, 501));
        if ($result->isFailure()) {
            self::fail($result->getMessage());
        }
        self::assertSame(501, $result->getValue());
        self::assertSame('502', $this->scalar('SELECT media_file_id FROM mediaserver_files'));
    }

    /** Scope deletion respects path boundaries, live rows and restored missing files. */
    public function testDeleteScopesKeepsProtectedAndUnrelatedRows(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'one', 'One', 'plex')");
        foreach ([
            [1, '/lib/a.mkv', '2020-01-01', 'missing'],
            [2, '/lib/nested/b.mkv', '2020-01-01', 'missing'],
            [3, '/library/c.mkv', '2020-01-01', 'missing'],
            [4, '/lib/live.mkv', null, null],
            [5, '/lib/restored.mkv', '2020-01-01', 'restored_from_missing'],
            [6, '/outside/exact.mkv', '2020-01-01', 'missing'],
            [7, '/outside/exact.mkv.extra', '2020-01-01', 'missing'],
        ] as [$id, $path, $deleted, $reason]) {
            $stmt = $db->prepare('INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at, deleted_reason) VALUES (:id, :path, :name, :ext, 1, 1, \'2026-07-10 00:00:00\', :deleted, :reason)');
            if ($stmt === false) {
                self::createStub(\App\Core\Logging\LoggerInterface::class)->error('Scope fixture preparation fails: ' . $db->lastErrorMsg(), 'Test');
                self::fail('Scope fixture preparation fails.');
            }
            $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
            $stmt->bindValue(':path', $path, SQLITE3_TEXT);
            $stmt->bindValue(':name', basename($path), SQLITE3_TEXT);
            $stmt->bindValue(':ext', 'mkv', SQLITE3_TEXT);
            $stmt->bindValue(':deleted', $deleted, $deleted === null ? SQLITE3_NULL : SQLITE3_TEXT);
            $stmt->bindValue(':reason', $reason, $reason === null ? SQLITE3_NULL : SQLITE3_TEXT);
            $stmt->execute();
        }
        $db->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) SELECT id, 1, 'plex', CAST(id AS TEXT), '2026-07-10 00:00:00', '2026-07-10 00:00:00' FROM media_files");
        $result = $this->files()->deleteFilesByScope(['/lib'], ['/outside/exact.mkv']);
        if ($result->isFailure()) {
            self::fail($result->getMessage());
        }
        self::assertSame(3, $result->getValue());
        self::assertSame('3,4,5,7', $this->scalar('SELECT GROUP_CONCAT(media_file_id) FROM (SELECT media_file_id FROM mediaserver_files ORDER BY media_file_id)'));
    }

    /** Empty deletion scopes and id sets produce a zero count without preparing SQL. */
    public function testEmptyDeletesNeedNoTable(): void
    {
        $db = $this->db();
        $db->exec('DROP TABLE mediaserver_files');
        $ids = $this->files()->deleteFilesByMediaFileIds([]);
        $scopes = $this->files()->deleteFilesByScope([], []);
        if ($ids->isFailure() || $scopes->isFailure()) {
            self::fail('Empty deletes require no table.');
        }
        self::assertSame([0, 0], [$ids->getValue(), $scopes->getValue()]);
    }

    /** Refused delete statements return a database failure. */
    #[\PHPUnit\Framework\Attributes\DataProvider('deleteFailureKinds')]
    public function testRefusedDeletesAreNotReportedAsSuccess(bool $byScope, bool $missingTable): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'one', 'One', 'plex')");
        $db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at, deleted_reason) VALUES (1, '/lib/a.mkv', 'a.mkv', 'mkv', 1, 1, '2026-07-10 00:00:00', '2020-01-01', 'missing')");
        self::assertSucceeded($this->files()->upsertFile(1, MediaServerService::from('plex'), 1, ['remote_file_id' => 'one'], $this->now));
        if ($missingTable) {
            $db->exec('DROP TABLE mediaserver_files');
        } else {
            $db->exec("CREATE TRIGGER refuse_delete BEFORE DELETE ON mediaserver_files BEGIN SELECT RAISE(ABORT, 'delete refused'); END");
        }
        $result = $byScope ? $this->files()->deleteFilesByScope(['/lib'], []) : $this->files()->deleteFilesByMediaFileIds([1]);
        self::assertTrue($result->isDatabaseFailure());
    }

    /**
     * Supplies preparation and execution failures for both delete methods.
     * @return iterable<string, array{bool, bool}>
     */
    public static function deleteFailureKinds(): iterable
    {
        foreach ([false, true] as $scope) {
            yield ($scope ? 'scope' : 'ids') . ' prepare' => [$scope, true];
            yield ($scope ? 'scope' : 'ids') . ' execute' => [$scope, false];
        }
    }

    /** Satellite writes log their own preparation and execution failures. */
    #[\PHPUnit\Framework\Attributes\DataProvider('voidWriteFailureKinds')]
    public function testVoidWriteFailuresAreLogged(string $method, bool $missingTable): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'one', 'One', 'plex')");
        $db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (1, '/lib/a.mkv', 'a.mkv', 'mkv', 1, 1, '2026-07-10 00:00:00')");
        self::assertSucceeded($this->files()->upsertFile(1, MediaServerService::from('plex'), 1, ['remote_file_id' => 'one'], $this->now));
        if ($missingTable) {
            $db->exec('DROP TABLE mediaserver_files');
        } else {
            $db->exec("CREATE TRIGGER refuse_void_write BEFORE UPDATE ON mediaserver_files BEGIN SELECT RAISE(ABORT, 'void write refused'); END");
        }
        $messages = [];
        $logger = self::createStub(\App\Core\Logging\LoggerInterface::class);
        $logger->method('error')->willReturnCallback(static function (string $message) use (&$messages): void {
            $messages[] = $message;
        });
        $repo = new \App\MediaServer\Repositories\MediaServerFileRepository($this->mainDatabase(), new \App\Core\Database\SqliteRunnerFactory(), $logger);
        if ($method === 'upsertFile') {
            // A value that differs, because an unchanged row runs no update for the trigger to refuse.
            self::assertTrue($repo->upsertFile(1, MediaServerService::from('plex'), 1, ['remote_file_id' => 'one', 'remote_library_id' => '9'], $this->now)->isFailure());
        } else {
            $repo->updateFileStatusFlags(1, 'one', false, false, $this->now);
        }
        $prefix = $missingTable ? $method . ' prepare failed:' : 'Failed ' . $method . ':';
        self::assertCount(1, array_filter($messages, static fn(string $message): bool => str_starts_with($message, $prefix)));
    }

    /**
     * Supplies both failure stages of each satellite write.
     * @return iterable<string, array{string, bool}>
     */
    public static function voidWriteFailureKinds(): iterable
    {
        foreach (['upsertFile', 'updateFileStatusFlags'] as $method) {
            yield $method . ' prepare' => [$method, true];
            yield $method . ' execute' => [$method, false];
        }
    }

    /** File status updates retain remote metadata and affect only the named connection. */
    public function testFileMetadataAndScopedStatusFlagsSurviveRefresh(): void
    {
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type) VALUES (91, 'emby-file', 'Emby', 'emby'), (92, 'other-file', 'Other', 'emby')");
        $this->seedTitleChain(1, '/media/Film', '/media/Film/file.mkv');
        $fileId = (int) $this->db()->querySingle('SELECT id FROM media_files');
        $data = [
            'remote_file_id' => 'file', 'remote_id' => 'item', 'remote_media_id' => 'media', 'remote_library_id' => 'library',
            'edition_title' => 'Extended', 'file_exists' => true, 'file_accessible' => false, 'has_preview_thumbnails' => true,
            'remote_added_at' => '2026-01-01 00:00:00', 'remote_updated_at' => '2026-02-01 00:00:00',
        ];
        $repository = $this->files();
        self::assertSucceeded($repository->upsertFile(91, MediaServerService::from('emby'), $fileId, $data, '2026-03-01 00:00:00'));
        self::assertSucceeded($repository->upsertFile(92, MediaServerService::from('emby'), $fileId, $data, '2026-03-01 00:00:00'));
        $repository->updateFileStatusFlags(91, 'file', false, true, '2026-04-01 00:00:00');
        self::assertSame([
            'service' => 'emby', 'remote_library_id' => 'library', 'remote_media_id' => 'media',
            'edition_title' => 'Extended', 'file_exists' => 0, 'file_accessible' => 1, 'has_preview_thumbnails' => 1,
            'remote_added_at' => '2026-01-01 00:00:00', 'remote_updated_at' => '2026-02-01 00:00:00',
            'updated_at' => '2026-04-01 00:00:00',
        ], $this->db()->querySingle('SELECT service, remote_library_id, remote_media_id, edition_title, file_exists, file_accessible, has_preview_thumbnails, remote_added_at, remote_updated_at, updated_at FROM mediaserver_files WHERE connection_id = 91', true));
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM mediaserver_files WHERE connection_id = 92 AND file_exists = 1 AND file_accessible = 0'));
    }

    /** Deleting several scope chunks reports the total number of satellite rows removed. */
    public function testScopeDeletionAccumulatesAcrossChunks(): void
    {
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type) VALUES (91, 'plex-delete', 'Plex', 'plex')");
        $this->seedTitleChain(1, '/media/A', '/media/A/file.mkv');
        $this->seedTitleChain(2, '/media/B', '/media/B/file.mkv');
        $db = $this->db();
        $db->exec("UPDATE media_files SET deleted_at = '2026-01-01 00:00:00', deleted_reason = 'missing'");
        foreach ([1, 2] as $id) {
            self::assertSucceeded($this->files()->upsertFile(91, MediaServerService::from('plex'), $id, ['remote_file_id' => (string) $id], $this->now));
        }
        $scopes = ['/media/A/file.mkv'];
        for ($i = 0; $i < \App\Config\SettingsRegistry::PATH_SCOPE_CHUNK_MAX_ENTRIES; $i++) {
            $scopes[] = '/missing/file-' . $i . '.mkv';
        }
        $scopes[] = '/media/B/file.mkv';
        $deleted = $this->files()->deleteFilesByScope([], $scopes);
        self::assertTrue($deleted->isSuccess(), $deleted->getMessage());
        self::assertSame(2, $deleted->getValue());
        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM mediaserver_files'));
    }
}
