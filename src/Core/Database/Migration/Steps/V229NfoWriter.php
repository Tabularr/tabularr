<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\NfoSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v228 to v229: what Write NFO Files records of a file, and the media server items that repeat one.
 *
 * No file was written before, so every row starts at 0. A server library's answer whether it reads NFO
 * files arrives with its next walk, and until then it is taken to read them.
 */
final class V229NfoWriter implements MigrationStep
{
    public function targetVersion(): int
    {
        return 229;
    }

    public function describe(): string
    {
        return 'Recording the NFO files Tabularr writes';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $ddl->addColumnIfMissing('nfo_files', 'written_sources_json', NfoSchema::WRITTEN_SOURCES);
        foreach (CurrentSchema::MEDIASERVER_ECHO_TABLES as $table) {
            $ddl->addColumnIfMissing($table, 'echoes_nfo', CurrentSchema::MEDIASERVER_ECHOES_NFO);
        }
        $ddl->addColumnIfMissing('mediaserver_libraries', 'reads_nfo', CurrentSchema::MEDIASERVER_READS_NFO);
        /* sql-identifier: a literal of NfoSchema */
        if ($db->exec(NfoSchema::WRITTEN_INDEX) === false) {
            return Result::databaseFailure('Could not index the NFO files Tabularr wrote: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('NFO files can be written.', LogLevel::Debug);
    }
}
