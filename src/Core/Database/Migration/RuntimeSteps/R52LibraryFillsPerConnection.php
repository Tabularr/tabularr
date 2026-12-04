<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeMigrationStep;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Records a library's first fill once per connection, for the media servers and the media
 * managers, so a connection added after a library's first scan still gets its first fill.
 *
 * A media server's settled library stays settled for each server that serves it and holds a
 * title of it, with its time and any open stamp. A media manager's library is recorded as filled
 * for each manager bound to it that holds a title of it. A connection that holds no title of a
 * library it serves has not filled it, so the next plain scan does.
 */
final class R52LibraryFillsPerConnection implements RuntimeMigrationStep
{
    /** The media server each live library path names, by library. */
    private const string MEDIA_SERVER_PAIRS = 'SELECT DISTINCT lp.library_id, lpms.connection_id
          FROM "main"."library_paths" lp
          JOIN "main"."libraries" l ON l.id = lp.library_id AND l.deleted_at IS NULL AND l.kind = \'library\'
          JOIN "main"."library_path_media_servers" lpms ON lpms.library_path_id = lp.id
          JOIN "main"."connections" c ON c.id = lpms.connection_id AND c.deleted_at IS NULL AND c.enabled = 1
         WHERE lp.deleted_at IS NULL';

    /** Whether the pair's server holds a title under a path of the library that names it. */
    private const string MEDIA_SERVER_EVIDENCE = 'EXISTS (SELECT 1
          FROM "main"."library_paths" ep
          JOIN "main"."library_path_media_servers" els ON els.library_path_id = ep.id AND els.connection_id = p.connection_id
          JOIN "main"."media_titles" t ON t.title_path = ep.path OR (t.title_path >= ep.path || \'/\' AND t.title_path < ep.path || \'0\')
          JOIN "main"."mediaserver_titles" mst ON mst.media_title_id = t.id AND mst.connection_id = p.connection_id
         WHERE ep.library_id = p.library_id AND ep.deleted_at IS NULL)';

    /** The media manager each live library path is bound to, by library. */
    private const string MEDIA_MANAGER_PAIRS = 'SELECT DISTINCT lp.library_id, lp.media_manager_connection_id AS connection_id
          FROM "main"."library_paths" lp
          JOIN "main"."libraries" l ON l.id = lp.library_id AND l.deleted_at IS NULL AND l.kind = \'library\'
          JOIN "main"."connections" c ON c.id = lp.media_manager_connection_id AND c.deleted_at IS NULL AND c.enabled = 1 AND c.api_key <> \'\'
         WHERE lp.deleted_at IS NULL';

    /** Whether the pair's manager holds a title under a path of the library bound to it. */
    private const string MEDIA_MANAGER_EVIDENCE = 'EXISTS (SELECT 1
          FROM "main"."library_paths" ep
          JOIN "main"."media_titles" t ON t.title_path = ep.path OR (t.title_path >= ep.path || \'/\' AND t.title_path < ep.path || \'0\')
          JOIN "main"."mediamanager_titles" mt ON mt.media_title_id = t.id AND mt.connection_id = p.connection_id
         WHERE ep.library_id = p.library_id AND ep.deleted_at IS NULL AND ep.media_manager_connection_id = p.connection_id)';

    public function targetVersion(): int
    {
        return 52;
    }

    public function describe(): string
    {
        return 'Recording each library\'s first fill per connection';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        $hasOld = (int) $main->querySingle("SELECT COUNT(*) FROM \"runtime\".sqlite_master WHERE type = 'table' AND name = 'mediaserver_library_fills'") > 0;
        if ($hasOld && $ddl->columnExists($main, 'mediaserver_library_fills', 'connection_id')) {
            $hasOld = false;
        } elseif ($hasOld && !$main->exec('ALTER TABLE "runtime"."mediaserver_library_fills" RENAME TO "mediaserver_library_fills_r51"')) {
            return Result::databaseFailure('Could not set the media-server library fills aside: ' . $main->lastErrorMsg())->withCategory($category);
        }
        $managerFresh = (int) $main->querySingle("SELECT COUNT(*) FROM \"runtime\".sqlite_master WHERE type = 'table' AND name = 'mediamanager_library_fills'") === 0;

        if (!$main->exec('CREATE TABLE IF NOT EXISTS "runtime"."mediaserver_library_fills" (
                library_id    INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                filled_at     TEXT    NOT NULL,
                open_since    TEXT,
                PRIMARY KEY (library_id, connection_id)
            ) WITHOUT ROWID')
            || !$main->exec('CREATE TABLE IF NOT EXISTS "runtime"."mediamanager_library_fills" (
                library_id    INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                filled_at     TEXT    NOT NULL,
                PRIMARY KEY (library_id, connection_id)
            ) WITHOUT ROWID')) {
            return Result::databaseFailure('Could not create the library fill tables: ' . $main->lastErrorMsg())->withCategory($category);
        }

        $mainReady = (int) $main->querySingle("SELECT COUNT(*) FROM \"main\".sqlite_master WHERE type = 'table'
            AND name IN ('libraries', 'library_paths', 'library_path_media_servers', 'connections', 'media_titles', 'mediaserver_titles', 'mediamanager_titles')") === 7;

        /* sql-identifier: the pair and evidence fragments are literals above */
        if ($hasOld && $mainReady && !$main->exec('INSERT OR IGNORE INTO "runtime"."mediaserver_library_fills" (library_id, connection_id, filled_at, open_since)
                SELECT f.library_id, p.connection_id, f.filled_at, f.open_since
                  FROM "runtime"."mediaserver_library_fills_r51" f
                  JOIN (' . self::MEDIA_SERVER_PAIRS . ') p ON p.library_id = f.library_id
                 WHERE ' . self::MEDIA_SERVER_EVIDENCE)) {
            return Result::databaseFailure('Could not carry the media-server library fills over: ' . $main->lastErrorMsg())->withCategory($category);
        }
        if ($hasOld && !$main->exec('DROP TABLE "runtime"."mediaserver_library_fills_r51"')) {
            return Result::databaseFailure('Could not drop the old media-server library fills: ' . $main->lastErrorMsg())->withCategory($category);
        }

        /* sql-identifier: the pair and evidence fragments are literals above */
        if ($managerFresh && $mainReady && !$main->exec('INSERT OR IGNORE INTO "runtime"."mediamanager_library_fills" (library_id, connection_id, filled_at)
                SELECT p.library_id, p.connection_id, strftime(\'%Y-%m-%d %H:%M:%S\', \'now\')
                  FROM (' . self::MEDIA_MANAGER_PAIRS . ') p
                 WHERE ' . self::MEDIA_MANAGER_EVIDENCE)) {
            return Result::databaseFailure('Could not record the media-manager library fills: ' . $main->lastErrorMsg())->withCategory($category);
        }

        return Result::success('Library fills are recorded per connection.', LogLevel::Debug)->withCategory($category);
    }
}
