<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeMigrationStep;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/** Adds `runtime.api_idempotency_keys`, the answers a v1 write gave each `Idempotency-Key`. */
final class R33ApiIdempotencyKeys implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 33;
    }

    public function describe(): string
    {
        return 'Recording the answers given to each API idempotency key';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (RuntimeSchema::apiIdempotencyKeyStatements() as $sql) {
            /* sql-identifier: apiIdempotencyKeyStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create runtime.api_idempotency_keys: ' . $main->lastErrorMsg())
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('runtime.api_idempotency_keys created.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
