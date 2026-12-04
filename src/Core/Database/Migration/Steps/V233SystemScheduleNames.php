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
 * v232 to v233: names each seeded schedule as its task. A row that holds another name than the
 * seeded one keeps it.
 */
final class V233SystemScheduleNames implements MigrationStep
{
    /** @var array<string, array{string, string}> system key to the seeded name and the task's */
    private const array NAMES = [
        'title-tag-reconcile' => ['Reconcile Title Tags', 'Sync Title Tags'],
        'database-optimize'   => ['Optimize Databases', 'Database Optimize'],
        'database-backup'     => ['Database Backups', 'Database Backup'],
    ];

    public function targetVersion(): int
    {
        return 233;
    }

    public function describe(): string
    {
        return 'Naming each of Tabularr\'s own schedules as its task';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach (self::NAMES as $key => [$seeded, $task]) {
            $stmt = $db->prepare("UPDATE schedules SET schedule_name = :task WHERE kind = 'system' AND system_key = :key AND schedule_name = :seeded");
            if ($stmt === false) {
                return Result::databaseFailure('Could not name the system schedules: ' . $db->lastErrorMsg())->withCategory($category);
            }
            $stmt->bindValue(':task', $task, SQLITE3_TEXT);
            $stmt->bindValue(':key', $key, SQLITE3_TEXT);
            $stmt->bindValue(':seeded', $seeded, SQLITE3_TEXT);
            if ($stmt->execute() === false) {
                return Result::databaseFailure('Could not name the system schedules: ' . $db->lastErrorMsg())->withCategory($category);
            }
        }

        return Result::success('System schedules named as their tasks.', LogLevel::Debug)->withCategory($category);
    }
}
