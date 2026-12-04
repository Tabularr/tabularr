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
use App\Core\Utils\DbClock;

/**
 * Adds `connection_versions` and gives every existing connection a row with no version seen.
 *
 * A row with no version means a connection from before the table, so its first probe raises
 * every version refresh its service already meets. A connection added later has no row, and
 * its first probe raises none, because its first scan reads the service fresh.
 */
final class V146ConnectionVersions implements MigrationStep
{
    private const string CATEGORY = self::class;

    /** The table as this step made it, under the name it had then. */
    private const string TABLE = <<<'SQL'
CREATE TABLE IF NOT EXISTS connection_versions (
    connection_key     TEXT NOT NULL PRIMARY KEY,
    version            TEXT NOT NULL DEFAULT '',
    met_refreshes_json TEXT NOT NULL DEFAULT '[]',
    seen_at            TEXT NOT NULL
);
SQL;

    public function targetVersion(): int
    {
        return 146;
    }

    public function describe(): string
    {
        return 'Adding the version each connection was last seen at';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ($db->exec(self::TABLE) === false) {
            return Result::databaseFailure('Could not create connection_versions: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        if (!$ddl->columnExists('connections', 'config_key')) {
            return Result::success('No connections to seed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $statement = $db->prepare(
            "INSERT OR IGNORE INTO connection_versions (connection_key, version, met_refreshes_json, seen_at)
             SELECT config_key, '', '[]', :seen_at FROM connections WHERE deleted_at IS NULL",
        );
        if ($statement === false) {
            return Result::databaseFailure('Could not prepare the connection version seed: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $statement->bindValue(':seen_at', DbClock::now(), SQLITE3_TEXT);
        $result = $statement->execute();
        if ($result === false) {
            $error = $db->lastErrorMsg();
            $statement->close();
            return Result::databaseFailure('Could not seed the connection versions: ' . $error)->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $result->finalize();
        $statement->close();

        return Result::success('Connection versions are present.')->withCategory(LogCategory::forClass(self::CATEGORY));
    }
}
