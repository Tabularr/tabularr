<?php

declare(strict_types=1);

namespace App\MediaServer\Repositories;

use App\Core\Database\MainDatabase;
use App\Core\Database\SharedStrings;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteBinder;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Database\UpsertChangeGuard;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\MediaServer\MediaServerService;
use App\MediaServer\Support\MediaServerAnotherWork;

/**
 * Writes `mediaserver_entries`, one row per canonical entry per media-server connection,
 * which is an episode or a track.
 *
 * @phpstan-type MediaServerEntryData = array{
 *     remote_id: string, remote_library_id?: string|null, guid?: string|null,
 *     tmdb_id?: int|null, tvdb_id?: int|null, imdb_id?: string|null, title?: string|null,
 *     group_number?: int|null, member_number?: int|null, originally_available_at?: string|null,
 *     rating_audience?: float|null, summary?: string|null, has_intro_marker?: bool|null,
 *     has_credits_marker?: bool|null, chapter_source?: string|null,
 *     remote_added_at?: string|null, remote_updated_at?: string|null
 * }
 */
class MediaServerEntryRepository
{
    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $sqliteStatementRunner;
    private readonly SqliteTransactionRunner $transactions;

    public function __construct(
        MainDatabase                     $mainDatabase,
        SqliteRunnerFactory              $sqliteRunnerFactory,
        private readonly LoggerInterface $logger,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($this->db, $this->logger, SqliteRetryPolicy::defaultWrite());
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner($this->db, $this->logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Upserts a mediaserver_entries row keyed (connection_id, remote_id). The overview is
     * interned in `shared_strings` in the same transaction as the row. An
     * existing row is written only when a value differs, and a written row and an unchanged
     * one are both recorded in {@see MediaServerSeenRows}, as
     * {@see MediaServerFileRepository::upsertFile()} says.
     *
     * @param MediaServerEntryData $data
     * @return Result<int>
     */
    public function upsertEntry(int $connectionId, MediaServerService $service, ?int $mediaEntryId, array $data, string $now, bool $updates = true): Result
    {
        return $this->transactions->runSavepoint(
            fn(): Result => $this->writeEntry($connectionId, $service, $mediaEntryId, $data, $now, $updates),
            'upsertEntry',
        );
    }

    /**
     * @param MediaServerEntryData $data
     * @return Result<int>
     */
    private function writeEntry(int $connectionId, MediaServerService $service, ?int $mediaEntryId, array $data, string $now, bool $updates): Result
    {
        $summaryId = SharedStrings::intern($this->sqliteStatementRunner, SharedStrings::KIND_OVERVIEW, $data['summary'] ?? null);
        if ($summaryId->isFailure()) {
            return $summaryId;
        }

        // An episode of an item the judge set aside is not written, because the judge deletes
        // it after the walk, see MediaServerAnotherWork::setsAside().
        /* sql-identifier: UpsertChangeGuard assigns literal column names, and the set-aside condition is static SQL over bound placeholders */
        $stmt = $this->db->prepare(
            'INSERT INTO mediaserver_entries
                (media_entry_id, connection_id, service, remote_library_id, remote_id, guid, tmdb_id, tvdb_id, imdb_id, title, volume_number, entry_number,
                 originally_available_at, rating_audience, summary_id, has_intro_marker, has_credits_marker, chapter_source,
                 remote_added_at, remote_updated_at, created_at, updated_at)
             SELECT
                 :media_entry_id, :connection_id, :service, :remote_library_id, :remote_id, :guid, :tmdb_id, :tvdb_id, :imdb_id, :title, :volume_number, :entry_number,
                 :originally_available_at, :rating_audience, :summary_id, :has_intro_marker, :has_credits_marker, :chapter_source,
                 :remote_added_at, :remote_updated_at, :created_at, :updated_at
              WHERE NOT ' . MediaServerAnotherWork::setsAside('(SELECT c.media_title_id FROM media_entries c WHERE c.id = :media_entry_id)', ':connection_id', ':remote_library_id') . '
             ON CONFLICT(connection_id, remote_id) DO UPDATE ' . UpsertChangeGuard::set('mediaserver_entries', [
                ...UpsertChangeGuard::incoming([
                    'media_entry_id', 'remote_library_id', 'guid', 'tmdb_id', 'tvdb_id', 'imdb_id', 'title', 'volume_number', 'entry_number',
                    'originally_available_at', 'rating_audience', 'summary_id', 'chapter_source', 'remote_added_at', 'remote_updated_at',
                ]),
                // A listing says nothing about markers, so a row keeps the answer a read of the
                // item's details or segments gave, which is asked for once, see
                // episodesWithUnknownMarkers().
                'has_intro_marker' => 'COALESCE(excluded.has_intro_marker, mediaserver_entries.has_intro_marker)',
                'has_credits_marker' => 'COALESCE(excluded.has_credits_marker, mediaserver_entries.has_credits_marker)',
            ], onlyWhen: ':updates = 1'),
        );
        if ($stmt === false) {
            $this->logger->error('upsertEntry prepare failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return Result::databaseFailure('upsertEntry prepare failed: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        SqliteBinder::bindIntOrNull($stmt, ':media_entry_id', $mediaEntryId !== null && $mediaEntryId > 0 ? $mediaEntryId : null);
        $stmt->bindValue(':connection_id', $connectionId, SQLITE3_INTEGER);
        $stmt->bindValue(':service', $service->value, SQLITE3_TEXT);
        SqliteBinder::bindTextOrNull($stmt, ':remote_library_id', $data['remote_library_id'] ?? null);
        $stmt->bindValue(':remote_id', $data['remote_id'], SQLITE3_TEXT);
        SqliteBinder::bindTextOrNull($stmt, ':guid', $data['guid'] ?? null);
        SqliteBinder::bindIntOrNull($stmt, ':tmdb_id', $data['tmdb_id'] ?? null);
        SqliteBinder::bindIntOrNull($stmt, ':tvdb_id', $data['tvdb_id'] ?? null);
        SqliteBinder::bindTextOrNull($stmt, ':imdb_id', $data['imdb_id'] ?? null);
        SqliteBinder::bindTextOrNull($stmt, ':title', $data['title'] ?? null);
        SqliteBinder::bindIntOrNull($stmt, ':volume_number', $data['group_number'] ?? null);
        SqliteBinder::bindIntOrNull($stmt, ':entry_number', $data['member_number'] ?? null);
        SqliteBinder::bindTextOrNull($stmt, ':originally_available_at', $data['originally_available_at'] ?? null);
        SqliteBinder::bindFloatOrNull($stmt, ':rating_audience', $data['rating_audience'] ?? null);
        SqliteBinder::bindIntOrNull($stmt, ':summary_id', $summaryId->getValue());
        SqliteBinder::bindBoolAsIntOrNull($stmt, ':has_intro_marker', $data['has_intro_marker'] ?? null);
        SqliteBinder::bindBoolAsIntOrNull($stmt, ':has_credits_marker', $data['has_credits_marker'] ?? null);
        SqliteBinder::bindTextOrNull($stmt, ':chapter_source', $data['chapter_source'] ?? null);
        SqliteBinder::bindTextOrNull($stmt, ':remote_added_at', $data['remote_added_at'] ?? null);
        SqliteBinder::bindTextOrNull($stmt, ':remote_updated_at', $data['remote_updated_at'] ?? null);
        $stmt->bindValue(':created_at', $now, SQLITE3_TEXT);
        $stmt->bindValue(':updates', $updates ? 1 : 0, SQLITE3_INTEGER);
        $stmt->bindValue(':updated_at', $now, SQLITE3_TEXT);
        $result = $this->sqliteStatementRunner->executePreparedWrite($stmt, 'upsertEntry', LogCategory::forClass(self::class));
        if ($result->isFailure()) {
            $this->logger->error('Failed upsertEntry: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return $result;
        }
        // A written row is recorded too, because a pass on the same connection that writes it
        // again stamps it with its own marker, and this pass would then take it for stale.
        $seen = MediaServerSeenRows::record($this->sqliteStatementRunner, 'mediaserver_entries', $connectionId, $data['remote_id'], $now);

        return $seen->isFailure() ? $seen : $result;
    }

    /**
     * Removes the rows of connection `$connectionId` on entry `$entryId`, other than the row of
     * `$keptRemoteId`, whose episode number is not the entry's own, and returns how many it removed.
     *
     * Such a row is one a server's leaf left on the entry of its file when its number named no
     * entry of the file, as a file of two episodes that the server lists as two leaves and the app
     * reads as one episode leaves its second leaf there. Once the leaf whose number names the entry
     * decorates it, the other row would put another episode's name, numbers, and watch state on this
     * one. See {@see \App\MediaServer\Sync\MediaServerSatelliteWriter::selectCanonicalEntry()}.
     *
     * @return Result<int>
     */
    public function removeRowsNamingAnotherEpisode(int $connectionId, int $entryId, string $keptRemoteId): Result
    {
        return $this->sqliteStatementRunner->execute(
            'DELETE FROM mediaserver_entries
              WHERE media_entry_id = :entry_id AND connection_id = :connection_id AND remote_id IS NOT :remote_id
                AND entry_number IS NOT (SELECT me.number FROM media_entries me WHERE me.id = :entry_id)',
            [
                ':entry_id'      => [$entryId, SQLITE3_INTEGER],
                ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                ':remote_id'     => [$keptRemoteId, SQLITE3_TEXT],
            ],
            'removeRowsNamingAnotherEpisode',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Takes what the media servers show of a file along to the episodes the file is on now, and returns
     * how many rows moved. A server numbers the file as before, so its sync may not name the file again,
     * and the rows would stay on an episode the file left. The sync attaches a row the same way, see
     * {@see \App\MediaServer\Sync\MediaServerSatelliteWriter::selectCanonicalEntry()}.
     *
     * A row a server also plays another live file of that episode for, as Plex does for two versions,
     * stays on the episode, because the server has one row for both.
     *
     * @param array<int, int> $entries The entry the file is on now by the one it left.
     * @return Result<int>
     */
    public function followFile(int $mediaFileId, array $entries, string $now): Result
    {
        $moved = 0;
        foreach ($entries as $from => $to) {
            if ($from === $to) {
                continue;
            }
            $written = $this->sqliteStatementRunner->execute(
                'UPDATE mediaserver_entries SET media_entry_id = :to, updated_at = :now
                  WHERE media_entry_id = :from
                    AND EXISTS (SELECT 1 FROM mediaserver_files f WHERE f.media_file_id = :file AND f.connection_id = mediaserver_entries.connection_id AND f.remote_id = mediaserver_entries.remote_id)
                    AND NOT EXISTS (SELECT 1 FROM mediaserver_files f
                                      JOIN media_files mf ON mf.id = f.media_file_id AND mf.deleted_at IS NULL
                                      JOIN media_entry_items mei ON mei.media_item_id = mf.media_item_id AND mei.media_entry_id = :from
                                     WHERE f.connection_id = mediaserver_entries.connection_id AND f.remote_id = mediaserver_entries.remote_id AND f.media_file_id <> :file)',
                [
                    ':to'   => [$to, SQLITE3_INTEGER],
                    ':from' => [$from, SQLITE3_INTEGER],
                    ':file' => [$mediaFileId, SQLITE3_INTEGER],
                    ':now'  => [$now, SQLITE3_TEXT],
                ],
                'followFile',
                LogCategory::forClass(self::class),
            );
            if ($written->isFailure()) {
                return $written;
            }
            $moved += $written->getValue();
        }

        return Result::successWithInt($moved, 'Media server rows moved.', LogLevel::Debug);
    }

    /**
     * Fills a `mediaserver_entries` row's intro and credits marker flags when one differs. Both are plain
     * bools. {@see \App\Connections\Plex\Support\PlexItemMapper::extractMarkers()} says why a
     * marker-enabled fetch answers the question rather than leaving it open.
     *
     * @return list<int> the entries whose row changed
     */
    public function updateEntryMarkers(int $connectionId, string $remoteId, bool $hasIntro, bool $hasCredits, string $now): array
    {
        $stmt = $this->db->prepare(
            'UPDATE mediaserver_entries SET
                has_intro_marker = :has_intro_marker, has_credits_marker = :has_credits_marker,
                updated_at = :updated_at
             WHERE connection_id = :connection_id AND remote_id = :remote_id
               AND (has_intro_marker IS NOT :has_intro_marker OR has_credits_marker IS NOT :has_credits_marker)',
        );
        if ($stmt === false) {
            $this->logger->error('updateEntryMarkers prepare failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return [];
        }

        $stmt->bindValue(':has_intro_marker', $hasIntro ? 1 : 0, SQLITE3_INTEGER);
        $stmt->bindValue(':has_credits_marker', $hasCredits ? 1 : 0, SQLITE3_INTEGER);
        $stmt->bindValue(':updated_at', $now, SQLITE3_TEXT);
        $stmt->bindValue(':connection_id', $connectionId, SQLITE3_INTEGER);
        $stmt->bindValue(':remote_id', $remoteId, SQLITE3_TEXT);

        $written = $this->sqliteStatementRunner->executePreparedWrite($stmt, 'updateEntryMarkers', LogCategory::forClass(self::class));
        if ($written->isFailure()) {
            $this->logger->error('Failed updateEntryMarkers: ' . $written->getMessage(), LogCategory::forClass(self::class));
            return [];
        }
        if ($written->getValue() === 0) {
            return [];
        }
        $entries = $this->sqliteStatementRunner->fetchColumnList(
            // bounded: the entries of one remote item
            'SELECT /* bulk-read-allow */ media_entry_id FROM mediaserver_entries WHERE connection_id = :connection_id AND remote_id = :remote_id AND media_entry_id IS NOT NULL',
            [':connection_id' => [$connectionId, SQLITE3_INTEGER], ':remote_id' => [$remoteId, SQLITE3_TEXT]],
            'updateEntryMarkers entries',
            LogCategory::forClass(self::class),
        );

        return $entries->isSuccess() ? $entries->getValue() : [];
    }

    /**
     * The connection's episodes whose intro and credits markers no read has answered yet, in the
     * libraries named or of the titles named, so a pass asks the server about each episode once.
     * Each is keyed by the server's ID for the episode and gives the title that holds it, or null
     * for an episode Tabularr places on no title, so a plain pass can leave out the titles
     * outside its scope. A failed read gives none, so nothing is asked.
     *
     * With `$orNeither`, an episode answered with neither marker is among them too, because the
     * server can make its segments after it answered, as Jellyfin does when its Media Segment
     * Scan reaches the episode.
     *
     * @param list<string> $libraryIds remote library ids
     * @param list<int> $titleIds media title ids, for a pass that read titles by their ids
     * @return array<array-key, int|null> a numeric remote ID arrives as an int key
     */
    public function episodesWithUnknownMarkers(int $connectionId, array $libraryIds, array $titleIds = [], bool $orNeither = false): array
    {
        if ($libraryIds === [] && $titleIds === []) {
            return [];
        }
        $allocator = new SqlPlaceholderAllocator();
        // An empty list reads as a condition no row meets, so either list may be empty.
        $libraries = SqlFragment::inList('e.remote_library_id', $libraryIds, $allocator);
        $titles = SqlFragment::inList('me.media_title_id', array_map(strval(...), $titleIds), $allocator);
        $rows = $this->sqliteStatementRunner->fetchAll(
            // bounded: the episodes of the libraries or titles one pass read
            'SELECT /* bulk-read-allow */ e.remote_id, me.media_title_id FROM mediaserver_entries e
               LEFT JOIN media_entries me ON me.id = e.media_entry_id
              WHERE e.connection_id = :connection_id
                AND (e.has_intro_marker IS NULL OR (:or_neither = 1 AND e.has_intro_marker = 0 AND e.has_credits_marker = 0))
                AND (' . $libraries->sql . ' OR ' . $titles->sql . ')
              ORDER BY e.remote_id',
            $libraries->bindings + $titles->bindings + [':connection_id' => [$connectionId, SQLITE3_INTEGER], ':or_neither' => [$orNeither ? 1 : 0, SQLITE3_INTEGER]],
            'episodesWithUnknownMarkers',
            LogCategory::forClass(self::class),
        );

        $episodes = [];
        foreach ($rows->isSuccess() ? $rows->getValue() : [] as $row) {
            $episodes[RowCast::string($row['remote_id'] ?? null)] = RowCast::nullableInt($row['media_title_id'] ?? null);
        }

        return $episodes;
    }
}
