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
 * v105 to v106: a `libraries` row records whether it is a library or a work folder.
 *
 * Every existing row is a library, which is the column default. The config sync writes the
 * kind from config.json from then on. See docs/LIBRARY_ACCESS.md "Tasks outside libraries".
 */
final class V106LibraryKind implements MigrationStep
{
    private const string CATEGORY = self::class;

    public const string KIND_DEFINITION = "TEXT NOT NULL DEFAULT 'library' CHECK (kind IN ('library', 'work_folder'))";

    public function targetVersion(): int
    {
        return 106;
    }

    public function describe(): string
    {
        return 'Adding kind to libraries';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ($ddl->columnExists('libraries', 'kind')) {
            return Result::success('The library kind column is already present.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        if (!$db->exec('ALTER TABLE libraries ADD COLUMN kind ' . self::KIND_DEFINITION)) {
            return Result::databaseFailure('Could not add the library kind column: ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        return Result::success('The library kind column was added.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }
}
