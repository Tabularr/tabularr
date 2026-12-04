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
 * v174 to v175: creates `title_folder_keeps`, which holds the title folders whose names the
 * user keeps on purpose.
 */
final class V175TitleFolderKeeps implements MigrationStep
{
    /** The table as this step made it, under the name it had then. */
    private const string TABLE = <<<'SQL'
CREATE TABLE IF NOT EXISTS title_folder_keeps (
    media_title_id INTEGER PRIMARY KEY,
    folder_name    TEXT    NOT NULL,
    manager_id     TEXT    NOT NULL,
    kept_at        TEXT    NOT NULL,
    FOREIGN KEY (media_title_id) REFERENCES media_titles(id)
)
SQL;

    public function targetVersion(): int
    {
        return 175;
    }

    public function describe(): string
    {
        return 'Holding the title folder names the user keeps on purpose';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if (!$db->exec(self::TABLE)) {
            return Result::databaseFailure('Could not create title_folder_keeps: ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Kept folder name table ensured.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
