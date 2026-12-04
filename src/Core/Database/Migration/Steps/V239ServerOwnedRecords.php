<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v238 to v239: the app's records of what it did on a media server belong to that server. A metadata
 * lock is kept apart for each server, so another server's item of the same number has its own row.
 * An episode order change names its server, which an existing row takes from what its connection last
 * answered as: the server its data came from where the connection noted another since, else the one it
 * reached last. A row whose connection noted none keeps '' until the connection is reached. No row goes.
 */
final class V239ServerOwnedRecords implements MigrationStep
{
    public function targetVersion(): int
    {
        return 239;
    }

    public function describe(): string
    {
        return 'Keeping the metadata locks and episode order changes of each media server apart';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $orders = $db->querySingle("SELECT COUNT(*) FROM pragma_table_info('mediaserver_order_changes') WHERE name = 'server_id'") === 1;
        $locks = $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'mediaserver_field_locks' AND sql LIKE '%server_id, remote_id%'") === 1;
        if ($orders && $locks) {
            return Result::success('Media server records are kept by server.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $statements = [];
        if (!$orders) {
            array_push(
                $statements,
                'ALTER TABLE mediaserver_order_changes RENAME TO mediaserver_order_changes_v238',
                CurrentSchema::MEDIA_SERVER_ORDER_CHANGES_DDL,
                '/* plan-audit-allow */ INSERT INTO mediaserver_order_changes (id, connection_id, server_id, guid, title, order_before, order_before_name, order_after, order_after_name, outcome, outcome_kind, changed_at)
                 SELECT o.id, o.connection_id, ' . self::lastServer() . ', o.guid, o.title, o.order_before, o.order_before_name, o.order_after, o.order_after_name, o.outcome, o.outcome_kind, o.changed_at
                   FROM mediaserver_order_changes_v238 o LEFT JOIN connections k ON k.id = o.connection_id',
                'DROP TABLE mediaserver_order_changes_v238',
            );
        }
        if (!$locks) {
            array_push(
                $statements,
                'ALTER TABLE mediaserver_field_locks RENAME TO mediaserver_field_locks_v238',
                CurrentSchema::MEDIA_SERVER_FIELD_LOCKS_DDL,
                '/* plan-audit-allow */ INSERT INTO mediaserver_field_locks (id, connection_id, server_id, show_remote_id, remote_id, kind, field, text_hash, job_id, locked_at)
                 SELECT id, connection_id, server_id, show_remote_id, remote_id, kind, field, text_hash, job_id, locked_at FROM mediaserver_field_locks_v238',
                'DROP TABLE mediaserver_field_locks_v238',
                CurrentSchema::MEDIA_SERVER_FIELD_LOCKS_SHOW_INDEX,
                CurrentSchema::MEDIA_SERVER_FIELD_LOCKS_JOB_INDEX,
            );
        }
        // A row may name a connection or a run that a delete outside the app left behind. The copy
        // keeps it, so the check is off for the rebuild, which SQLite allows only outside a transaction.
        $foreignKeys = $db->querySingle('PRAGMA foreign_keys') === 1;
        if ($foreignKeys && $db->exec('PRAGMA foreign_keys = OFF') === false) {
            return self::failure('Could not turn foreign keys off: ' . $db->lastErrorMsg());
        }
        try {
            return self::rebuild($db, $statements);
        } finally {
            if ($foreignKeys) {
                $db->exec('PRAGMA foreign_keys = ON');
            }
        }
    }

    /**
     * @param list<string> $statements
     * @return Result<null>
     */
    private static function rebuild(SqliteConnection $db, array $statements): Result
    {
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return self::failure('Could not begin transaction: ' . $db->lastErrorMsg());
        }
        foreach ($statements as $sql) {
            /* sql-identifier: literals of this class and CurrentSchema's own DDL */
            if ($db->exec($sql) === false) {
                $error = $db->lastErrorMsg();
                $db->exec('ROLLBACK');

                return self::failure('Could not keep the media server records by server: ' . $error);
            }
        }
        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return self::failure('Could not commit transaction: ' . $error);
        }

        return Result::success('Media server records are kept by server.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The server a connection's data came from where it noted another since, else the one it answered as
     * last, else ''. The keys are those of `ConnectionProperty` today: the noted server, Plex's machine
     * identifier, and the id of Jellyfin and Emby.
     */
    private static function lastServer(): string
    {
        $of = static fn(string $key): string => "NULLIF(CASE WHEN json_valid(k.properties_json) THEN json_extract(k.properties_json, '$.\"" . $key . "\"') END, '')";

        return 'COALESCE(' . $of('mediaserver.changed_from') . ', ' . $of('plex.machine_identifier') . ', ' . $of('mediaserver.server_id') . ", '')";
    }

    /** @return Result<null> */
    private static function failure(string $message): Result
    {
        return Result::databaseFailure($message)->withCategory(LogCategory::forClass(self::class));
    }
}
