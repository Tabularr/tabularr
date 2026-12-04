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
 * v83 to v84: `staged_outputs.review_reason` says why a task staged an output it was unsure
 * of, even with Auto-accept output on.
 *
 * NULL means the output waits only because auto-accept was off, which is what every
 * existing row records. The Staged Files page shows a row with a reason under its Needs a
 * look pill. See docs/TASK_ENGINE.md "Staged output".
 */
final class V84StagedOutputReviewReason implements MigrationStep
{
    public function targetVersion(): int
    {
        return 84;
    }

    public function describe(): string
    {
        return 'Adding staged_outputs.review_reason so a task can say why an output needs a look';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $ddl->addColumnIfMissing('staged_outputs', 'review_reason', 'TEXT');

        return Result::success('Column ensured.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
