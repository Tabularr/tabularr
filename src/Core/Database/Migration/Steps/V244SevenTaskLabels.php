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
use App\Core\Utils\CountFormatter;
use App\Core\Utils\RowCast;

/**
 * v243 to v244: the names the app stored for seven system tasks follow their new labels.
 *
 * The seeded `maintenance` schedule takes its task's new name, and so does a task preset the
 * app named `Default - <label>` or `Schedule - <label> - <stamp>` after one of the seven. A
 * name someone gave is kept, and so is a preset whose new name another preset of its task
 * already has. No run's stage list names these tasks. See docs/TASK_ENGINE.md "Task identity".
 */
final class V244SevenTaskLabels implements MigrationStep
{
    /** @var array<string, array{0: string, 1: string}> System key to the seeded name and the task's new one. */
    public const array SCHEDULE_NAMES = [
        'maintenance' => ['System Maintenance', 'Prune History and Logs'],
    ];

    /** @var array<string, array{0: string, 1: string}> Each renamed task's key to its label before and after this version. */
    public const array LABELS = [
        '748b6b6d' => ['System Maintenance', 'Prune History and Logs'],
        'ea85805a' => ['Rebuild Canonical Metadata', 'Rebuild Title Metadata'],
        'aaae34bd' => ['Media Server Follow-Up Reads', 'Finish Media Server Reads'],
        '8e1ef84d' => ['Restore Completion', 'Finish Restores'],
        '82dce7a0' => ['Upgrade Replacement Cleanup', 'Clean Up After Upgrades'],
        '82ba9f5d' => ['Measure Directory Sizes', 'Measure Folder Sizes'],
        '07c478db' => ['Record Trash Volumes', 'Find Trash Folders'],
    ];

    public function targetVersion(): int
    {
        return 244;
    }

    public function describe(): string
    {
        return 'Naming the schedule and presets Tabularr stored after seven renamed system tasks';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory($category);
        }

        $schedules = $this->renameSchedules($db, $ddl, $category);
        $presets = $schedules->isSuccess() ? $this->renamePresets($db, $ddl, $category) : $schedules;
        if ($presets->isFailure()) {
            $db->exec('ROLLBACK');
            return $presets;
        }
        $kept = $presets->getValue();

        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory($category);
        }
        if (is_int($kept) && $kept > 0) {
            $logger->info(sprintf('%s keep the former name of their task, because their task has a preset of the new name.', CountFormatter::withNoun($kept, 'task preset', 'task presets')), $category);
        }

        return Result::success('Stored task names follow the labels.', LogLevel::Debug)->withCategory($category);
    }

    /** The name a preset the app named takes, or null when the app did not name it. */
    public static function presetName(string $taskKey, string $name): ?string
    {
        [$old, $new] = self::LABELS[$taskKey] ?? ['', ''];
        if ($old === '') {
            return null;
        }
        if ($name === 'Default - ' . $old) {
            return 'Default - ' . $new;
        }
        if (preg_match('/^Schedule - ' . preg_quote($old, '/') . '( - \d{8}-\d{6})$/', $name, $match) === 1) {
            return 'Schedule - ' . $new . $match[1];
        }

        return null;
    }

    /** @return Result<null> */
    private function renameSchedules(SqliteConnection $db, SchemaDdlOperations $ddl, string $category): Result
    {
        if (!$ddl->columnExists('schedules', 'system_key')) {
            return Result::success('schedules absent.', LogLevel::Debug)->withCategory($category);
        }
        $statement = $db->prepare("UPDATE schedules SET schedule_name = :new WHERE kind = 'system' AND system_key = :key AND schedule_name = :old");
        if ($statement === false) {
            return Result::databaseFailure('Could not prepare the schedule rename: ' . $db->lastErrorMsg())->withCategory($category);
        }
        foreach (self::SCHEDULE_NAMES as $key => [$old, $new]) {
            $statement->reset();
            $statement->bindValue(':key', $key, SQLITE3_TEXT);
            $statement->bindValue(':old', $old, SQLITE3_TEXT);
            $statement->bindValue(':new', $new, SQLITE3_TEXT);
            if ($statement->execute() === false) {
                $message = $db->lastErrorMsg();
                $statement->close();
                return Result::databaseFailure('Could not rename the ' . $key . ' schedule: ' . $message)->withCategory($category);
            }
        }
        $statement->close();

        return Result::success('Schedules renamed.', LogLevel::Debug)->withCategory($category);
    }

    /** @return Result<int> How many presets kept their name because their task has one of the new name. */
    private function renamePresets(SqliteConnection $db, SchemaDdlOperations $ddl, string $category): Result
    {
        if (!$ddl->columnExists('task_presets', 'task_key')) {
            return Result::successWithInt(0, 'task_presets absent.', LogLevel::Debug)->withCategory($category);
        }
        $statement = $db->prepare('SELECT id, task_key, preset_name FROM task_presets WHERE task_key IN (' . implode(', ', array_fill(0, count(self::LABELS), '?')) . ') ORDER BY id');
        if ($statement === false) {
            return Result::databaseFailure('Could not read the task presets: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $position = 1;
        foreach (array_keys(self::LABELS) as $key) {
            $statement->bindValue($position++, $key, SQLITE3_TEXT);
        }
        $rows = $statement->execute();
        if ($rows === false) {
            $message = $db->lastErrorMsg();
            $statement->close();
            return Result::databaseFailure('Could not read the task presets: ' . $message)->withCategory($category);
        }
        $presets = $rows->fetchAll(SQLITE3_ASSOC);
        $rows->finalize();
        $statement->close();
        if ($presets === false) {
            return Result::databaseFailure('Could not read the task presets: ' . $db->lastErrorMsg())->withCategory($category);
        }

        $names = [];
        foreach ($presets as $row) {
            $names[RowCast::string($row['task_key'] ?? null) . "\n" . mb_strtolower(RowCast::string($row['preset_name'] ?? null))] = true;
        }
        $update = $db->prepare('UPDATE task_presets SET preset_name = :name WHERE id = :id');
        if ($update === false) {
            return Result::databaseFailure('Could not prepare the preset rename: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $kept = 0;
        foreach ($presets as $row) {
            $key = RowCast::string($row['task_key'] ?? null);
            $name = self::presetName($key, RowCast::string($row['preset_name'] ?? null));
            if ($name === null) {
                continue;
            }
            if (isset($names[$key . "\n" . mb_strtolower($name)])) {
                $kept++;
                continue;
            }
            $names[$key . "\n" . mb_strtolower($name)] = true;
            $update->reset();
            $update->bindValue(':name', $name, SQLITE3_TEXT);
            $update->bindValue(':id', RowCast::int($row['id'] ?? null), SQLITE3_INTEGER);
            if ($update->execute() === false) {
                $message = $db->lastErrorMsg();
                $update->close();
                return Result::databaseFailure('Could not rename a task preset: ' . $message)->withCategory($category);
            }
        }
        $update->close();

        return Result::successWithInt($kept, 'Task presets renamed.', LogLevel::Debug)->withCategory($category);
    }
}
