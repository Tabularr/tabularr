<?php

declare(strict_types=1);

namespace App\Core\Database\Schema;

use App\Connections\Registry\ConnectionInUseSql;

/**
 * The seeds a fresh runtime.db over an existing library writes into the library fill tables.
 *
 * A pair of a library and a connection that serves it counts as filled when the connection
 * holds a title under a path of that library that it serves. A connection that holds none has
 * never been asked about the library, so the next plain scan gives it a first fill.
 */
final class LibraryFillSeeds
{
    /** Every media server pair with a title the server holds, filled now and not open. */
    public static function mediaServers(): string
    {
        return 'INSERT OR IGNORE INTO "runtime"."mediaserver_library_fills" (library_id, connection_id, filled_at)
            SELECT DISTINCT lp.library_id, lpms.connection_id, strftime(\'%Y-%m-%d %H:%M:%S\', \'now\')
              FROM "main"."library_paths" lp
              JOIN "main"."libraries" l ON l.id = lp.library_id AND l.deleted_at IS NULL AND l.kind = \'library\'
              JOIN "main"."library_path_media_servers" lpms ON lpms.library_path_id = lp.id
              JOIN "main"."connections" c ON c.id = lpms.connection_id AND ' . ConnectionInUseSql::row('c') . '
             WHERE lp.deleted_at IS NULL
               AND EXISTS (SELECT 1
                     FROM "main"."media_titles" t
                     JOIN "main"."mediaserver_titles" mst ON mst.media_title_id = t.id AND mst.connection_id = lpms.connection_id
                    WHERE t.title_path = lp.path OR (t.title_path >= lp.path || \'/\' AND t.title_path < lp.path || \'0\'))';
    }

    /** Every media manager pair with a title the manager holds, filled now. */
    public static function mediaManagers(): string
    {
        return 'INSERT OR IGNORE INTO "runtime"."mediamanager_library_fills" (library_id, connection_id, filled_at)
            SELECT DISTINCT lp.library_id, lp.media_manager_connection_id, strftime(\'%Y-%m-%d %H:%M:%S\', \'now\')
              FROM "main"."library_paths" lp
              JOIN "main"."libraries" l ON l.id = lp.library_id AND l.deleted_at IS NULL AND l.kind = \'library\'
              JOIN "main"."connections" c ON c.id = lp.media_manager_connection_id AND ' . ConnectionInUseSql::canBeAskedRow('c') . '
             WHERE lp.deleted_at IS NULL
               AND EXISTS (SELECT 1
                     FROM "main"."media_titles" t
                     JOIN "main"."mediamanager_titles" mt ON mt.media_title_id = t.id AND mt.connection_id = lp.media_manager_connection_id
                    WHERE t.title_path = lp.path OR (t.title_path >= lp.path || \'/\' AND t.title_path < lp.path || \'0\'))';
    }
}
