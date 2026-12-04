<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v203 to v204: a trigger Setup made names the connection it is for.
 *
 * `triggers.connection_key` holds the `connections.config_key`, which a rename of the
 * connection or of the trigger leaves as it is. A trigger that still has the name Setup gives
 * it and the connection's source takes that connection's key, and every other one stays NULL.
 */
final class V204TriggerConnection implements MigrationStep
{
    public function targetVersion(): int
    {
        return 204;
    }

    public function describe(): string
    {
        return 'Recording which connection a trigger Setup made is for';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        $ddl->addColumnIfMissing('triggers', 'connection_key', 'TEXT');
        if (!$ddl->columnExists('triggers', 'connection_key')) {
            return Result::databaseFailure('Could not add triggers.connection_key: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $named = $db->exec(
            "UPDATE triggers
                SET connection_key = (
                    SELECT connections.config_key FROM connections
                     WHERE connections.deleted_at IS NULL
                       AND connections.type = triggers.source
                       AND connections.name || ': Library Scan' = triggers.name COLLATE NOCASE
                     ORDER BY connections.id LIMIT 1
                )
              WHERE connection_key IS NULL",
        );
        if (!$named) {
            return Result::databaseFailure('Could not fill triggers.connection_key: ' . $db->lastErrorMsg())->withCategory($category);
        }

        return Result::success('Triggers Setup made name their connection.', LogLevel::Debug)->withCategory($category);
    }
}
