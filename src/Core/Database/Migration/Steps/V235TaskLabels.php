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
 * v234 to v235: the names the app stored for a task follow its label without "System: ".
 *
 * A seeded system schedule takes its task's new name, and so does a task preset the app named
 * `Default - System: …` or `Schedule - System: … - <stamp>`. A finished run's stage checklist
 * spells MediaInfo. A name someone gave is kept, and so is a preset whose new name another
 * preset of its task already has. See docs/TASK_ENGINE.md "Task identity".
 */
final class V235TaskLabels implements MigrationStep
{
    /** @var array<string, array{0: string, 1: string}> System key to the seeded name and the task's new one. */
    public const array SCHEDULE_NAMES = [
        'database-optimize' => ['Database Optimize', 'Optimize Databases'],
        'database-backup'   => ['Database Backup', 'Back Up Database'],
    ];

    /** @var array<string, string> Each system task whose label once began with "System: ", to its label at this version. */
    public const array LABELS = [
        '8edff3d9' => 'Back Up Database',
        '67c2f357' => 'Check for Updates',
        'a7825133' => 'Create Support Export',
        '46b98506' => 'Deep Scan & Update',
        'f1a3180f' => 'Export Library List',
        'd1f1d7e4' => 'Export Support Logs',
        'aa11a5b7' => 'File Cleanup',
        'b299c95a' => 'Get Latest from Emby',
        '73a56416' => 'Get Latest from Jellyfin',
        '0a44d5f0' => 'Get Latest from Media Managers',
        '035ebe58' => 'Get Latest from Plex',
        '34c8eda0' => 'Install External Tools',
        'a41edb3f' => 'Install Update',
        'bb3ab062' => 'Library Scan',
        '82ba9f5d' => 'Measure Directory Sizes',
        'aaae34bd' => 'Media Server Follow-Up Reads',
        'a5f0a296' => 'Optimize Databases',
        '0f412423' => 'Re-read Absolute Numbers',
        '3dd385ff' => 'Re-read MediaInfo',
        '05b7ea32' => 'Re-read Release Facts',
        'ea85805a' => 'Rebuild Canonical Metadata',
        'e6bac94b' => 'Rebuild Music Credits',
        '8e1ef84d' => 'Restore Completion',
        'df67aee3' => 'Scan & Update',
        '17fdcb5c' => 'Sync Emby Metadata',
        '506e6fc9' => 'Sync Jellyfin Metadata',
        'a3596770' => 'Sync MediaInfo',
        'e2c0a608' => 'Sync Plex Metadata',
        '15411cb5' => 'Sync Title Tags',
        '748b6b6d' => 'System Maintenance',
        '02abd637' => 'Update Library Statistics',
    ];

    /** @var array{0: string, 1: string} The stage token of `jobs.progress_stages_json`, old and new, as the JSON stores it. */
    public const array STAGE_TOKEN = ['"key":"mediainfo","label":"Mediainfo"', '"key":"mediainfo","label":"MediaInfo"'];

    public function targetVersion(): int
    {
        return 235;
    }

    public function describe(): string
    {
        return 'Naming the schedules, presets, and stages Tabularr stored without "System: "';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory($category);
        }

        $presets = $this->renameSchedules($db, $ddl, $category);
        if ($presets->isSuccess()) {
            $presets = $this->renamePresets($db, $ddl, $category);
        }
        $stages = $presets->isSuccess() ? $this->renameStages($db, $ddl, $category) : $presets;
        if ($stages->isFailure()) {
            $db->exec('ROLLBACK');
            return $stages;
        }
        $kept = $presets->getValue();

        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory($category);
        }
        if (is_int($kept) && $kept > 0) {
            $logger->info(sprintf('%s keep a name with "System: ", because their task has a preset of the new name.', CountFormatter::withNoun($kept, 'task preset', 'task presets')), $category);
        }

        return Result::success('Stored task names follow the labels.', LogLevel::Debug)->withCategory($category);
    }

    /** The name a preset the app named takes, or null when the app did not name it. */
    public static function presetName(string $taskKey, string $name): ?string
    {
        $label = self::LABELS[$taskKey] ?? null;
        if ($label === null) {
            return null;
        }
        if (str_starts_with($name, 'Default - System: ')) {
            return 'Default - ' . $label;
        }
        if (preg_match('/^Schedule - System: .+( - \d{8}-\d{6})$/', $name, $match) === 1) {
            return 'Schedule - ' . $label . $match[1];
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
                $statement->close();
                return Result::databaseFailure('Could not rename the ' . $key . ' schedule: ' . $db->lastErrorMsg())->withCategory($category);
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
        $rows = $db->query('SELECT id, task_key, preset_name FROM task_presets ORDER BY id');
        if ($rows === false) {
            return Result::databaseFailure('Could not read the task presets: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $presets = $rows->fetchAll(SQLITE3_ASSOC);
        $rows->finalize();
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
                $update->close();
                return Result::databaseFailure('Could not rename a task preset: ' . $db->lastErrorMsg())->withCategory($category);
            }
        }
        $update->close();

        return Result::successWithInt($kept, 'Task presets renamed.', LogLevel::Debug)->withCategory($category);
    }

    /** @return Result<null> */
    private function renameStages(SqliteConnection $db, SchemaDdlOperations $ddl, string $category): Result
    {
        if (!$ddl->columnExists('jobs', 'progress_stages_json')) {
            return Result::success('jobs.progress_stages_json absent.', LogLevel::Debug)->withCategory($category);
        }
        $statement = $db->prepare('UPDATE jobs SET progress_stages_json = replace(progress_stages_json, :old, :new) WHERE instr(progress_stages_json, :old) > 0');
        if ($statement === false) {
            return Result::databaseFailure('Could not prepare the stage rename: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $statement->bindValue(':old', self::STAGE_TOKEN[0], SQLITE3_TEXT);
        $statement->bindValue(':new', self::STAGE_TOKEN[1], SQLITE3_TEXT);
        $ok = $statement->execute() !== false;
        $statement->close();
        if (!$ok) {
            return Result::databaseFailure('Could not rename the MediaInfo stage: ' . $db->lastErrorMsg())->withCategory($category);
        }

        return Result::success('Stages renamed.', LogLevel::Debug)->withCategory($category);
    }
}
