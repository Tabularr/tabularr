<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v192 to v193: deletes the `tasks.max_parallel_workers` row from app_settings.
 *
 * The key moved to config.json so it can be Automatic, and config.json alone owns it now.
 * A row left behind would be a second store for one key. A stored value other than the old
 * fixed default of 4 was somebody's choice, so it is logged as a warning that names it,
 * and the Events page shows it.
 */
final class V193ParallelTasksAutomatic implements MigrationStep
{
    public const string KEY = 'tasks.max_parallel_workers';

    /** The fixed value every install had before Automatic. A row holding it chose nothing. */
    private const string VALUE_BEFORE_AUTOMATIC = '4';

    public function targetVersion(): int
    {
        return 193;
    }

    public function describe(): string
    {
        return 'Making Max Parallel Workers an Automatic setting';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        $runner = new SqliteStatementRunner($db, $logger);
        $bindings = [':key' => [self::KEY, SQLITE3_TEXT]];

        $read = $runner->fetchOne(
            'SELECT setting_value FROM app_settings WHERE setting_key = :key AND deleted_at IS NULL',
            $bindings,
            'Read the parallel task setting',
            $category,
        );
        if ($read->isFailure()) {
            return Result::databaseFailure('Could not read the parallel task setting: ' . $read->getMessage())->withCategory($category);
        }
        $row = $read->getValue();
        $value = is_array($row) ? ($row['setting_value'] ?? null) : null;
        $stored = is_scalar($value) ? trim((string) $value) : null;

        $deleted = $runner->execute(
            'DELETE FROM app_settings WHERE setting_key = :key',
            $bindings,
            'Delete the parallel task setting',
            $category,
        );
        if ($deleted->isFailure()) {
            return Result::databaseFailure('Could not delete the parallel task setting: ' . $deleted->getMessage())->withCategory($category);
        }

        if ($stored !== null && $stored !== self::VALUE_BEFORE_AUTOMATIC) {
            $logger->warning(sprintf(
                'Max Parallel Workers was set to %s and is now Automatic. Set it again on the Tasks settings page to keep %s.',
                $stored,
                $stored,
            ), $category);
        }

        return Result::success('Max Parallel Workers moved to config.json as Automatic.', LogLevel::Debug)->withCategory($category);
    }
}
