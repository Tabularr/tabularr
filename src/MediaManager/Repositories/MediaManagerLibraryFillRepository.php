<?php

declare(strict_types=1);

namespace App\MediaManager\Repositories;

use App\Config\Model\LibraryKind;
use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\RowCast;
use App\MediaManager\MediaManagerLibraryBindingSql;

/**
 * The libraries each media manager has been asked about, in `runtime.mediamanager_library_fills`,
 * one row per library and manager, and the reads of the main database that name what a manager
 * still owes. See {@see \App\MediaManager\MediaManagerLibraryFills}.
 *
 * A manager serves a library when it is enabled, holds an API key and a live path of the library
 * is bound to it, which is the binding {@see MediaManagerLibraryBindingSql} resolves.
 */
class MediaManagerLibraryFillRepository
{
    /** The pairs of a library and a media manager that serves it, as the FROM and WHERE clauses of a read. */
    private static function served(): string
    {
        return 'FROM library_paths lp
              JOIN libraries l ON l.id = lp.library_id AND l.deleted_at IS NULL AND l.kind = :kind
              JOIN connections c ON c.id = lp.media_manager_connection_id AND ' . ConnectionInUseSql::canBeAskedRow('c') . '
             WHERE lp.deleted_at IS NULL';
    }

    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        MainDatabase        $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        LoggerInterface     $logger,
    ) {
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * The media managers each live library is bound to, keyed by connection id, with each
     * connection's config key and type, and each library's config key.
     *
     * @return Result<array<int, array{key: string, type: string, libraries: array<int, string>}>>
     */
    public function servedLibraries(): Result
    {
        // It carries `/* bulk-read-allow */` because it returns one row per library and media
        // manager bound to it, a few dozen on the reference library.
        $fetch = $this->sqliteStatementRunner->fetchAll(
            /* sql-identifier: served() gives literal SQL and the authority's static condition */
            'SELECT /* bulk-read-allow */ DISTINCT lp.library_id, lp.media_manager_connection_id AS connection_id, c.config_key, c.type, l.config_key AS library_key ' . self::served()
            . ' ORDER BY connection_id, lp.library_id',
            [':kind' => [LibraryKind::Library->value, SQLITE3_TEXT]],
            'servedLibraries',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return $fetch;
        }
        $served = [];
        foreach ($fetch->getValue() as $row) {
            $connectionId = RowCast::int($row['connection_id'] ?? null);
            $served[$connectionId] ??= [
                'key'       => RowCast::string($row['config_key'] ?? null),
                'type'      => RowCast::string($row['type'] ?? null),
                'libraries' => [],
            ];
            $served[$connectionId]['libraries'][RowCast::int($row['library_id'] ?? null)] = RowCast::string($row['library_key'] ?? null);
        }

        return Result::successWithArray($served);
    }

    /**
     * The libraries with a live file that a media manager serves and has no row for, keyed by
     * connection id.
     *
     * @return Result<array<int, list<int>>>
     */
    public function unfilledLibraries(): Result
    {
        // It carries `/* bulk-read-allow */` because it returns one row per library and media
        // manager bound to it.
        $fetch = $this->sqliteStatementRunner->fetchAll(
            /* sql-identifier: served() gives literal SQL and the authority's static condition */
            'SELECT /* bulk-read-allow */ DISTINCT lp.library_id, lp.media_manager_connection_id AS connection_id ' . self::served() . '
                AND NOT EXISTS (SELECT 1 FROM "runtime"."mediamanager_library_fills" f
                                 WHERE f.library_id = lp.library_id AND f.connection_id = lp.media_manager_connection_id)
                AND EXISTS (SELECT 1 FROM media_files mf WHERE mf.library_id = lp.library_id AND mf.deleted_at IS NULL)
              ORDER BY connection_id, lp.library_id',
            [':kind' => [LibraryKind::Library->value, SQLITE3_TEXT]],
            'unfilledLibraries',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return $fetch;
        }
        $libraries = [];
        foreach ($fetch->getValue() as $row) {
            $libraries[RowCast::int($row['connection_id'] ?? null)][] = RowCast::int($row['library_id'] ?? null);
        }

        return Result::successWithArray($libraries);
    }

    /**
     * The title folders of the library's live files that resolve to the media manager and that
     * it holds no title row for, leaving out a folder already owed a read. These are what the
     * manager's first fill of the library asks about.
     *
     * @return Result<list<string>>
     */
    public function unansweredTitlePaths(int $libraryId, int $connectionId): Result
    {
        $binding = MediaManagerLibraryBindingSql::forTitlePath('t.title_path');
        // It carries `/* bulk-read-allow */` because it returns one row per title of one
        // library the manager has not answered for, up to every title of the library for a
        // manager bound after its first scan. The rows stream.
        $paths = [];
        $read = $this->sqliteStatementRunner->fetchUntil(
            /* sql-identifier: the binding fragment is a literal subquery and its kind is bound */
            'SELECT /* bulk-read-allow */ t.title_path
               FROM media_titles t
              WHERE t.id IN (SELECT mi.media_title_id
                               FROM media_files mf
                               JOIN media_items mi ON mi.id = mf.media_item_id
                              WHERE mf.library_id = :library AND mf.deleted_at IS NULL)
                AND NOT EXISTS (SELECT 1 FROM mediamanager_titles mt WHERE mt.media_title_id = t.id AND mt.connection_id = :connection)
                AND NOT EXISTS (SELECT 1 FROM scan_owed_work_items o WHERE o.reason = \'media-manager-read\' AND o.subject_path = t.title_path)
                AND ' . $binding->sql . ' = :connection',
            [':library' => [$libraryId, SQLITE3_INTEGER], ':connection' => [$connectionId, SQLITE3_INTEGER], ...$binding->bindings],
            'unansweredTitlePaths',
            static function (array $row) use (&$paths): bool {
                $paths[] = RowCast::string($row['title_path'] ?? null);

                return true;
            },
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }

        return Result::successWithArray($paths);
    }

    /**
     * Deletes the row of each library and media manager the manager no longer serves, because
     * it is off, removed or no path of the library is bound to it any more.
     *
     * @return Result<int> the rows deleted
     */
    public function forgetUnserved(): Result
    {
        return $this->sqliteStatementRunner->execute(
            /* sql-identifier: served() gives literal SQL and the authority's static condition */
            'DELETE FROM "runtime"."mediamanager_library_fills"
              WHERE NOT EXISTS (SELECT 1 ' . self::served() . '
                       AND lp.library_id = "runtime"."mediamanager_library_fills".library_id
                       AND lp.media_manager_connection_id = "runtime"."mediamanager_library_fills".connection_id)',
            [':kind' => [LibraryKind::Library->value, SQLITE3_TEXT]],
            'forgetUnserved',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Deletes the row of each library and media manager pair.
     *
     * @param array<int, list<int>> $libraryIdsByConnection
     * @return Result<int> the rows deleted
     */
    public function forget(array $libraryIdsByConnection): Result
    {
        $deleted = 0;
        foreach ($libraryIdsByConnection as $connectionId => $libraryIds) {
            foreach ($libraryIds as $libraryId) {
                $result = $this->sqliteStatementRunner->execute(
                    'DELETE FROM "runtime"."mediamanager_library_fills" WHERE library_id = :library AND connection_id = :connection',
                    [':library' => [$libraryId, SQLITE3_INTEGER], ':connection' => [$connectionId, SQLITE3_INTEGER]],
                    'forget',
                    LogCategory::forClass(self::class),
                );
                if ($result->isFailure()) {
                    return $result;
                }
                $deleted += $result->getValue();
            }
        }

        return Result::successWithInt($deleted, 'Forgot ' . CountFormatter::withNoun($deleted, 'media-manager library fill', 'media-manager library fills') . '.', LogLevel::Debug);
    }

    /**
     * Records each library as asked about now with each media manager.
     *
     * @param array<int, list<int>> $libraryIdsByConnection
     * @return Result<int> the rows written
     */
    public function record(array $libraryIdsByConnection, string $now): Result
    {
        $written = 0;
        foreach ($libraryIdsByConnection as $connectionId => $libraryIds) {
            foreach ($libraryIds as $libraryId) {
                $result = $this->sqliteStatementRunner->execute(
                    'INSERT INTO "runtime"."mediamanager_library_fills" (library_id, connection_id, filled_at) VALUES (:library, :connection, :now)
                     ON CONFLICT(library_id, connection_id) DO UPDATE SET filled_at = excluded.filled_at',
                    [':library' => [$libraryId, SQLITE3_INTEGER], ':connection' => [$connectionId, SQLITE3_INTEGER], ':now' => [$now, SQLITE3_TEXT]],
                    'record',
                    LogCategory::forClass(self::class),
                );
                if ($result->isFailure()) {
                    return $result;
                }
                $written += $result->getValue();
            }
        }

        return Result::successWithInt($written, 'Recorded ' . CountFormatter::withNoun($written, 'media-manager library fill', 'media-manager library fills') . '.', LogLevel::Debug);
    }
}
