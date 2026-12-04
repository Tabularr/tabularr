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
 * Keys the owed fetch record by metadata provider connection, so one provider's answer no
 * longer settles a fetch another still owes.
 *
 * Each owed title is copied to every TMDB and TheTVDB connection the main database holds,
 * because the old row named no connection. A table that already has the column is left as it is.
 * The rebuild runs inside one savepoint, so a failed step leaves the old table for the next boot.
 */
final class R45OwedFetchesPerConnection implements RuntimeMigrationStep
{
    private const array STATEMENTS = [
        'CREATE TABLE "runtime"."metadataprovider_owed_fetches_r45" (
            connection_id  INTEGER NOT NULL,
            media_title_id INTEGER NOT NULL,
            owed_at        TEXT    NOT NULL,
            PRIMARY KEY (connection_id, media_title_id)
        ) WITHOUT ROWID',
        'COPY',
        'DROP TABLE "runtime"."metadataprovider_owed_fetches"',
        'ALTER TABLE "runtime"."metadataprovider_owed_fetches_r45" RENAME TO "metadataprovider_owed_fetches"',
    ];

    private const string COPY = 'INSERT OR IGNORE INTO "runtime"."metadataprovider_owed_fetches_r45" (connection_id, media_title_id, owed_at)
        SELECT c.id, o.media_title_id, o.owed_at
          FROM "runtime"."metadataprovider_owed_fetches" o
          JOIN "main"."connections" c ON c.type IN (\'themoviedb\', \'thetvdb\') AND c.deleted_at IS NULL';

    public function targetVersion(): int
    {
        return 45;
    }

    public function describe(): string
    {
        return 'Keying the owed metadata provider fetches by connection';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ($ddl->columnExists($main, 'metadataprovider_owed_fetches', 'connection_id')) {
            return Result::success('The owed fetch record is already keyed by connection.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $hasConnections = (int) $main->querySingle("SELECT COUNT(*) FROM \"main\".sqlite_master WHERE type = 'table' AND name = 'connections'") > 0;
        $main->exec('SAVEPOINT r45_owed_fetches');
        foreach (self::STATEMENTS as $sql) {
            if ($sql === 'COPY') {
                if (!$hasConnections) {
                    continue;
                }
                $sql = self::COPY;
            }
            /* sql-identifier: every statement is a literal above */
            if (!$main->exec($sql)) {
                $message = 'Could not key the owed fetch record by connection: ' . $main->lastErrorMsg();
                $main->exec('ROLLBACK TO r45_owed_fetches');
                $main->exec('RELEASE r45_owed_fetches');

                return Result::databaseFailure($message)->withCategory(LogCategory::forClass(self::class));
            }
        }
        $main->exec('RELEASE r45_owed_fetches');

        return Result::success('The owed fetch record is keyed by connection.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
