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
 * v171 to v172: `process_leases.server_pid` and `server_start_mark` name the web server the
 * lease holder belongs to, as {@see \App\Core\Process\ServerProcess}. An existing row names
 * none until its runner next claims it.
 */
final class V172LeaseServerProcess implements MigrationStep
{
    public function targetVersion(): int
    {
        return 172;
    }

    public function describe(): string
    {
        return 'Recording which web server each background runner belongs to';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $ddl->addColumnIfMissing('process_leases', 'server_pid', 'INTEGER NOT NULL DEFAULT 0');
        $ddl->addColumnIfMissing('process_leases', 'server_start_mark', "TEXT NOT NULL DEFAULT ''");

        return Result::success('Columns ensured.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
