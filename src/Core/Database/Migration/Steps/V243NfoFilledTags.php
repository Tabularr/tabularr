<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\NfoSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v242 to v243: the tags Fill Missing Tags adds to somebody else's NFO file.
 *
 * No tag was filled before, so every row starts empty, and nothing that is there changes.
 */
final class V243NfoFilledTags implements MigrationStep
{
    public function targetVersion(): int
    {
        return 243;
    }

    public function describe(): string
    {
        return 'Recording the tags Write NFO Files adds to files somebody else wrote';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $ddl->addColumnIfMissing('nfo_files', 'filled_json', NfoSchema::FILLED);

        return Result::success('NFO files can take filled tags.', LogLevel::Debug);
    }
}
