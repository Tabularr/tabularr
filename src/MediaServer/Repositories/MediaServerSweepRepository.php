<?php

declare(strict_types=1);

namespace App\MediaServer\Repositories;

use App\Connections\Registry\ConnectionTypeChangePurge;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\RowCast;
use Override;

/**
 * Deletes media-server satellite rows across the four row tables: the stale sweeps a sync
 * runs after a complete walk, and the purge of everything one connection wrote.
 */
class MediaServerSweepRepository implements ConnectionTypeChangePurge
{
    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        MainDatabase                     $mainDatabase,
        SqliteRunnerFactory              $sqliteRunnerFactory,
        private readonly LoggerInterface $logger,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($this->db, $this->logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Deletes the connection's mediaserver_* satellite rows the current run did not see,
     * which are the items removed from the remote server. A row the run saw carries the run
     * marker in `updated_at` or in {@see MediaServerSeenRows}.
     *
     * Scoped to the libraries this run walked, because a scan that walks only some libraries
     * must not delete another library's still-valid rows. Rows in an unwalked library are
     * untouched, and canonical identity is never affected.
     *
     * Connection-scoped, and so service-safe on its own, because a connection has one
     * service and its type is immutable, so no `service` predicate is needed here.
     *
     * @param list<string> $walkedLibraryIds the library ids this run fetched
     * @return Result<int> total rows deleted across the satellite tables
     */
    public function sweepStale(int $connectionId, string $runNow, array $walkedLibraryIds): Result
    {
        $libraryIds = MediaServerLibraryRepository::distinctLibraryIds($walkedLibraryIds);
        if ($libraryIds === []) {
            return Result::successWithInt(0, 'sweepStale: no libraries walked — nothing swept.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        if (!MediaServerSeenRows::passIntact($this->sqliteStatementRunner, $connectionId, $runNow)) {
            return self::recordLost('sweepStale');
        }
        $in = SqlFragment::placeholders(array_values($libraryIds), new SqlPlaceholderAllocator(), SQLITE3_TEXT);
        $baseBindings = [':cid' => [$connectionId, SQLITE3_INTEGER], ':run' => [$runNow, SQLITE3_TEXT]];

        $deleted = 0;
        foreach (['mediaserver_titles', 'mediaserver_volumes', 'mediaserver_entries', 'mediaserver_files'] as $table) {
            /* sql-identifier: $table is one of four literal satellite tables, $in a bound placeholder run */
            $result = $this->sqliteStatementRunner->execute(
                'DELETE FROM ' . $table . ' WHERE connection_id = :cid AND remote_library_id IN (' . $in->sql . ')'
                . ' AND NOT ' . MediaServerSeenRows::seenBy($table, $table, ':run'),
                array_merge($baseBindings, $in->bindings),
                'sweepStale ' . $table,
                LogCategory::forClass(self::class),
            );
            if ($result->isSuccess()) {
                $deleted += $result->getValue();
            }
        }
        return Result::successWithInt($deleted, 'Swept ' . CountFormatter::withNoun($deleted, 'stale media-server row', 'stale media-server rows') . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether one library holds a satellite row the current run did not see, which is a row
     * {@see sweepStale()} would delete. A failed read answers true, the safe direction.
     *
     * It proves a sweepless walk left nothing behind. Every row of the connection is read
     * when none is stale, 3.5 s for a music library of 296,000 rows on the reference library.
     */
    public function hasStaleRows(int $connectionId, string $runNow, string $libraryId): bool
    {
        if (!MediaServerSeenRows::passIntact($this->sqliteStatementRunner, $connectionId, $runNow)) {
            return true;
        }
        $exists = static fn(string $table): string => 'SELECT EXISTS(SELECT 1 FROM ' . $table
            . ' WHERE connection_id = :cid AND remote_library_id = :lib AND NOT ' . MediaServerSeenRows::seenBy($table, $table, ':run') . ')';
        /* sql-identifier: $exists() names one of four literal satellite tables */
        $fetch = $this->sqliteStatementRunner->fetchAll(
            'SELECT (' . $exists('mediaserver_titles') . ') OR (' . $exists('mediaserver_volumes') . ')'
            . ' OR (' . $exists('mediaserver_entries') . ') OR (' . $exists('mediaserver_files') . ') AS stale',
            [':cid' => [$connectionId, SQLITE3_INTEGER], ':lib' => [$libraryId, SQLITE3_TEXT], ':run' => [$runNow, SQLITE3_TEXT]],
            'hasStaleRows',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return true;
        }

        return RowCast::int($fetch->getValue()[0]['stale'] ?? 1) !== 0;
    }

    /**
     * The libraries that hold a satellite row of the connection and are not among
     * `$reportedLibraryIds`, the server's whole list of libraries, which are the libraries
     * removed on the server. They are read from the rows rather than from
     * `mediaserver_libraries`, because a pass that does not sweep prunes a removed library's
     * registry row and leaves its satellite rows. An empty list names none, because a server that
     * reports no library is more likely starting or refusing the key than emptied, and so does a
     * failed read.
     *
     * @param list<string> $reportedLibraryIds
     * @return list<string>
     */
    public function removedLibraryIds(int $connectionId, array $reportedLibraryIds): array
    {
        if ($reportedLibraryIds === []) {
            return [];
        }
        $held = static fn(string $table): string => 'SELECT DISTINCT remote_library_id AS lib FROM ' . $table
            . ' WHERE connection_id = :cid AND remote_library_id IS NOT NULL';
        /* sql-identifier: $held() names one of four literal satellite tables */
        $fetch = $this->sqliteStatementRunner->fetchAll(
            $held('mediaserver_titles') . ' UNION ' . $held('mediaserver_volumes')
            . ' UNION ' . $held('mediaserver_entries') . ' UNION ' . $held('mediaserver_files'),
            [':cid' => [$connectionId, SQLITE3_INTEGER]],
            'removedLibraryIds',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return [];
        }
        $reported = array_fill_keys(array_map(strval(...), $reportedLibraryIds), true);
        $removed = [];
        foreach ($fetch->getValue() as $row) {
            $library = RowCast::string($row['lib'] ?? '');
            if ($library !== '' && !isset($reported[$library])) {
                $removed[] = $library;
            }
        }

        return $removed;
    }

    /**
     * The canonical title ids {@see sweepStale()} is about to strip rows from, being the
     * titles whose satellite data this run did not see inside the walked libraries.
     *
     * The post-walk merge is scoped to the titles a run touched. A title losing its
     * satellite rows to the sweep has also changed and must re-merge, and once the DELETEs
     * have run there is nothing left to identify it by, so the caller asks for this set
     * first and unions it into the merge scope. It runs on the sweep path only, because a
     * plain scan never sweeps, and uses the same four scoping joins as the deletes.
     *
     * @param list<string> $walkedLibraryIds
     * @return list<int>
     */
    public function titleIdsWithStaleRows(int $connectionId, string $runNow, array $walkedLibraryIds): array
    {
        $libraryIds = MediaServerLibraryRepository::distinctLibraryIds($walkedLibraryIds);
        if ($libraryIds === [] || !MediaServerSeenRows::passIntact($this->sqliteStatementRunner, $connectionId, $runNow)) {
            return [];
        }

        $placeholders = [];
        $bindings = [':cid' => [$connectionId, SQLITE3_INTEGER], ':run' => [$runNow, SQLITE3_TEXT]];
        foreach ($libraryIds as $i => $libraryId) {
            $key = ':s' . $i;
            $placeholders[] = $key;
            $bindings[$key] = [$libraryId, SQLITE3_TEXT];
        }
        $inClause = implode(',', $placeholders);
        /** Stale-row predicate for one satellite table, qualified by its alias. */
        $stale = static fn(string $table, string $alias): string => $alias . '.connection_id = :cid'
            . ' AND ' . $alias . '.remote_library_id IN (' . $inClause . ')'
            . ' AND NOT ' . MediaServerSeenRows::seenBy($table, $alias, ':run');

        /* sql-identifier: $stale() qualifies literal columns with a literal alias, over a bound placeholder run */
        $fetch = $this->sqliteStatementRunner->fetchAll(
            'SELECT /* bulk-read-allow: one id per title with stale rows, read by the media server worker as it sweeps */ pt.media_title_id AS title_id
               FROM mediaserver_titles pt
              WHERE ' . $stale('mediaserver_titles', 'pt') . ' AND pt.media_title_id IS NOT NULL
             UNION
             SELECT mv.media_title_id
               FROM mediaserver_volumes pv
               JOIN media_volumes mv ON mv.id = pv.media_volume_id
              WHERE ' . $stale('mediaserver_volumes', 'pv') . '
             UNION
             SELECT me.media_title_id
               FROM mediaserver_entries pe
               JOIN media_entries me ON me.id = pe.media_entry_id
              WHERE ' . $stale('mediaserver_entries', 'pe') . '
             UNION
             SELECT mi.media_title_id
               FROM mediaserver_files pf
               JOIN media_files mf ON mf.id = pf.media_file_id
               JOIN media_items mi ON mi.id = mf.media_item_id
              WHERE ' . $stale('mediaserver_files', 'pf'),
            $bindings,
            'titleIdsWithStaleRows',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return [];
        }

        $ids = [];
        foreach ($fetch->getValue() as $row) {
            $id = RowCast::int($row['title_id'] ?? null);
            if ($id > 0) {
                $ids[$id] = true;
            }
        }

        return array_keys($ids);
    }

    /**
     * The title-scoped analog of {@see sweepStale()}. It deletes the satellite rows this run
     * did not see of each fetched title inside the library it was fetched from, so a targeted
     * force refresh reconciles against the server without walking a whole library.
     *
     * The library predicate is the invariant. One title can live in two server libraries,
     * and a sweep keyed on the title alone deletes the rows of the library that was not
     * fetched; see docs/MEDIA_SERVERS.md "How the app reads a server". A row with no
     * `remote_library_id` is never swept, as in {@see sweepStale()}.
     *
     * The schema denormalizes `media_title_id` onto `media_volumes` and `media_entries`, and
     * `media_files` resolves through `media_items.media_title_id`, so the joins are direct.
     * Canonical identity is never touched. Returns the summed deleted count.
     *
     * @param list<array{media_title_id: int, remote_library_id: string}> $fetched
     * @return Result<int> total rows deleted across the satellite tables
     */
    public function sweepStaleForTitleLibraries(int $connectionId, string $runNow, array $fetched): Result
    {
        /** @var array<string, non-empty-array<int, true>> $titleIdsByLibrary */
        $titleIdsByLibrary = [];
        foreach ($fetched as $pair) {
            $libraryId = trim($pair['remote_library_id']);
            if ($pair['media_title_id'] < 1 || $libraryId === '' || $libraryId === '0') {
                continue;
            }
            $titleIdsByLibrary[$libraryId][$pair['media_title_id']] = true;
        }
        if ($titleIdsByLibrary === []) {
            return Result::successWithInt(0, 'sweepStaleForTitleLibraries: no titles with a library — nothing swept.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        if (!MediaServerSeenRows::passIntact($this->sqliteStatementRunner, $connectionId, $runNow)) {
            return self::recordLost('sweepStaleForTitleLibraries');
        }
        $deleted = 0;
        $titleCount = 0;
        foreach ($titleIdsByLibrary as $libraryId => $titleIds) {
            $titleCount += count($titleIds);
            $deleted += $this->sweepTitlesInLibrary($connectionId, $runNow, (string) $libraryId, array_keys($titleIds));
        }

        return Result::successWithInt(
            $deleted,
            sprintf(
                'Swept %s across %s in %s.',
                CountFormatter::withNoun($deleted, 'stale media-server row', 'stale media-server rows'),
                CountFormatter::withNoun($titleCount, 'title', 'titles'),
                CountFormatter::withNoun(count($titleIdsByLibrary), 'library', 'libraries'),
            ),
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Deletes the title rows of the connection whose remote id the server answered it no longer
     * holds, each only while it still belongs to the title that was read, and returns how many
     * it deleted. `$goneByTitle` holds those remote ids by title id.
     *
     * A read by id learns this when it asks for a stored id, so the row goes at once rather
     * than waiting for a full pass's sweep, and the next read of the title does not ask for the
     * gone id again. Only the title row goes, because it is the row a read by id starts from.
     * The title's volume, entry, and file rows carry ids of their own, which a read of the title
     * rewrites or a full pass sweeps, and canonical identity is never touched.
     *
     * @param array<int, list<string>> $goneByTitle
     * @return Result<int>
     */
    public function removeGoneTitleRows(int $connectionId, array $goneByTitle): Result
    {
        $deleted = 0;
        foreach ($goneByTitle as $titleId => $remoteIds) {
            foreach ($remoteIds as $remoteId) {
                if ($titleId < 1 || $remoteId === '') {
                    continue;
                }
                $result = $this->sqliteStatementRunner->execute(
                    'DELETE FROM mediaserver_titles WHERE connection_id = :cid AND remote_id = :rid AND media_title_id = :tid',
                    [':cid' => [$connectionId, SQLITE3_INTEGER], ':rid' => [$remoteId, SQLITE3_TEXT], ':tid' => [$titleId, SQLITE3_INTEGER]],
                    'removeGoneTitleRows',
                    LogCategory::forClass(self::class),
                );
                if ($result->isFailure()) {
                    return $result;
                }
                $deleted += $result->getValue();
            }
        }

        return Result::successWithInt($deleted, sprintf('Removed %s of titles the server no longer holds.', CountFormatter::withNoun($deleted, 'row', 'rows')), LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Deletes the rows of the given titles in one library that this run did not see, across
     * the four satellite tables, and returns the deleted count.
     *
     * @param non-empty-list<int> $titleIds
     */
    private function sweepTitlesInLibrary(int $connectionId, string $runNow, string $libraryId, array $titleIds): int
    {
        // The title-id IN-list placeholders and bindings are built once and reused across
        // the four deletes, each of which scopes to the targeted titles a different way.
        $in = SqlFragment::placeholders(array_values($titleIds), new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
        $baseBindings = [
            ':cid' => [$connectionId, SQLITE3_INTEGER],
            ':run' => [$runNow, SQLITE3_TEXT],
            ':lib' => [$libraryId, SQLITE3_TEXT],
        ];
        /** The rows of one table in the fetched library that this run did not see. */
        $scoped = static fn(string $table): string => 'connection_id = :cid AND remote_library_id = :lib AND NOT '
            . MediaServerSeenRows::seenBy($table, $table, ':run');

        $deletes = [
            // mediaserver_titles carries media_title_id directly.
            'DELETE FROM mediaserver_titles WHERE ' . $scoped('mediaserver_titles') . ' AND media_title_id IN (' . $in->sql . ')',
            // mediaserver_volumes resolves through media_volumes.media_title_id.
            'DELETE FROM mediaserver_volumes WHERE ' . $scoped('mediaserver_volumes') . ' AND media_volume_id IN (SELECT id FROM media_volumes WHERE media_title_id IN (' . $in->sql . '))',
            // mediaserver_entries resolves through media_entries.media_title_id.
            'DELETE FROM mediaserver_entries WHERE ' . $scoped('mediaserver_entries') . ' AND media_entry_id IN (SELECT id FROM media_entries WHERE media_title_id IN (' . $in->sql . '))',
            // mediaserver_files resolves through media_files into
            // media_items.media_title_id.
            'DELETE FROM mediaserver_files WHERE ' . $scoped('mediaserver_files') . ' AND media_file_id IN (SELECT mf.id FROM media_files mf JOIN media_items mi ON mi.id = mf.media_item_id WHERE mi.media_title_id IN (' . $in->sql . '))',
        ];

        $deleted = 0;
        foreach ($deletes as $sql) {
            /* sql-identifier: $in->sql is a run of named placeholders, one per bound library id */
            $result = $this->sqliteStatementRunner->execute(
                $sql,
                array_merge($baseBindings, $in->bindings),
                'sweepStaleForTitleLibraries',
                LogCategory::forClass(self::class),
            );
            if ($result->isSuccess()) {
                $deleted += $result->getValue();
            }
        }

        return $deleted;
    }

    /**
     * Opens the record of the rows a pass sees. See {@see MediaServerSeenRows::openPass()}.
     *
     * @return Result<int>
     */
    public function openSeenRows(int $connectionId, string $runNow): Result
    {
        return MediaServerSeenRows::openPass($this->sqliteStatementRunner, $connectionId, $runNow);
    }

    /**
     * The failure a sweep returns when the record of the rows its pass saw is gone, as after
     * a reopened connection. It deletes nothing, because every unchanged row would look stale.
     *
     * @return Result<int>
     */
    private static function recordLost(string $sweep): Result
    {
        return Result::databaseFailure($sweep . ': the record of the rows this pass saw is gone, so nothing is swept.')
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Forgets the volume, entry and file rows a finished pass recorded as seen, which nothing
     * after the pass reads. See {@see MediaServerSeenRows::forgetPass()}.
     *
     * @return Result<int>
     */
    public function forgetSeenRows(int $connectionId, string $runNow): Result
    {
        return MediaServerSeenRows::forgetPass($this->sqliteStatementRunner, $connectionId, $runNow);
    }

    /**
     * Deletes every satellite row a connection ever wrote, across all seven tables.
     *
     * This is the backstop for the immutable-connection-type invariant the sweeps rely on;
     * see the class docblock. Config sync can resurrect a soft-deleted connection row under
     * a new type while keeping its numeric id, through delete-and-recreate in the UI or a
     * hand-edited config.json. Without this purge the old service's rows are immortal,
     * because the new service's connection-scoped sweeps walk different library ids and
     * never touch them, so dead per-service data keeps surfacing in columns, filters and the
     * artwork proxy.
     *
     * Satellites are regenerable Tier-1 data and the canonical `media_*` chain is untouched,
     * so this is safe, and the next sync of the new type refills.
     *
     * @return Result<null>
     */
    #[Override]
    public function purgeConnection(int $connectionId): Result
    {
        $deleted = [];
        foreach ([
            'mediaserver_titles', 'mediaserver_volumes', 'mediaserver_entries',
            'mediaserver_files', 'mediaserver_labels', 'mediaserver_collections',
            'mediaserver_libraries',
        ] as $table) {
            $delete = $this->sqliteStatementRunner->execute(
                'DELETE FROM ' . $table . ' WHERE connection_id = :cid',
                [':cid' => [$connectionId, SQLITE3_INTEGER]],
                'purgeConnection ' . $table,
                LogCategory::forClass(self::class),
            );
            if ($delete->isFailure()) {
                return $delete;
            }
            $deleted[] = $delete->getValue() . ' ' . $table;
        }

        return Result::success(
            sprintf('Purged the media server rows of connection %d: %s.', $connectionId, implode(', ', $deleted)),
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }
}
