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
use App\Core\Utils\Cast;
use App\Core\Utils\RowCast;

/**
 * v315 to v316: Rename Temporary Episode Names is Rename Temporary Episode Titles, because an
 * episode's name is its episode title everywhere a person reads it. The task keeps its key, so its
 * schedules, triggers, and presets keep working, and this step gives the new name to what Tabularr
 * named after the old one: a preset named `Default - <name>` or `Schedule - <name> - <stamp>`, and a
 * trigger named `<source>: <name>`, numbered from 2 when the name was taken. A name a person gave
 * stays, and so does a preset whose new name another preset of the task already has, because two
 * presets of one task cannot share a name. Nothing is deleted. R109TemporaryEpisodeTitlesHandle
 * gives the task's events the new handle in runtime.db.
 */
final class V316TemporaryEpisodeTitlesTaskName implements MigrationStep
{
    /**
     * The task's key with its name before and after this version.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const array TASK_LABELS = [
        'b5c1ca5e' => ['Rename Temporary Episode Names', 'Rename Temporary Episode Titles'],
    ];

    public function targetVersion(): int
    {
        return 316;
    }

    public function describe(): string
    {
        return 'Naming the presets and triggers Tabularr named after Rename Temporary Episode Names after Rename Temporary Episode Titles';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return self::failure('Could not begin transaction: ' . $db->lastErrorMsg());
        }
        $broken = self::renameTriggers($db, $ddl) ?? self::renamePresets($db, $ddl);
        if ($broken !== null) {
            $db->exec('ROLLBACK');

            return $broken;
        }
        if ($db->exec('COMMIT') === false) {
            $message = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return self::failure('Could not commit the new task name: ' . $message);
        }

        /** @var Result<null> */
        return Result::success('The presets and triggers named after Rename Temporary Episode Names take its new name.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** The name a preset Tabularr named after the task takes, or null when Tabularr did not name it. */
    public static function presetName(string $taskKey, string $name): ?string
    {
        [$old, $new] = self::TASK_LABELS[$taskKey] ?? ['', ''];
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

    /**
     * A trigger the trigger wizard made is named `<source>: <name>`, numbered from 2 when the name is
     * taken, so only that name and that number change.
     *
     * @return Result<null>|null the failure, or null when every rename was done
     */
    private static function renameTriggers(SqliteConnection $db, SchemaDdlOperations $ddl): ?Result
    {
        if (!$ddl->columnExists('triggers', 'task_key')) {
            return null;
        }
        foreach (self::TASK_LABELS as $key => [$old, $new]) {
            $failed = self::write($db, "UPDATE triggers SET name = substr(name, 1, instr(name, ': ' || :old) + 1) || :new || substr(name, instr(name, ': ' || :old) + 2 + length(:old))
                WHERE task_key = :key AND instr(name, ': ' || :old) > 1
                  AND (substr(name, instr(name, ': ' || :old) + 2 + length(:old)) = '' OR substr(name, instr(name, ': ' || :old) + 2 + length(:old)) GLOB ' [2-9]' OR substr(name, instr(name, ': ' || :old) + 2 + length(:old)) GLOB ' [1-9][0-9]*' AND substr(name, instr(name, ': ' || :old) + 3 + length(:old)) NOT GLOB '*[^0-9]*')", [
                ':key' => $key, ':old' => $old, ':new' => $new,
            ]);
            if ($failed !== null) {
                return $failed;
            }
        }

        return null;
    }

    /** @return Result<null>|null the failure, or null when every rename was done */
    private static function renamePresets(SqliteConnection $db, SchemaDdlOperations $ddl): ?Result
    {
        if (!$ddl->columnExists('task_presets', 'task_key')) {
            return null;
        }
        $read = $db->prepare('SELECT id, task_key, preset_name FROM task_presets ORDER BY id');
        if ($read === false) {
            return Result::databaseFailure('Could not prepare the read of the task presets: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        $rows = $read->execute();
        if ($rows === false) {
            $read->close();

            return self::failure('Could not read the task presets: ' . $db->lastErrorMsg());
        }
        $fetched = $rows->fetchAll(SQLITE3_ASSOC);
        $rows->finalize();
        $read->close();
        $presets = [];
        foreach ($fetched === false ? [] : $fetched as $row) {
            $presets[] = Cast::toStringKeyedArray($row);
        }
        $names = [];
        foreach ($presets as $row) {
            $names[RowCast::string($row['task_key'] ?? null) . "\n" . mb_strtolower(RowCast::string($row['preset_name'] ?? null))] = true;
        }
        foreach ($presets as $row) {
            $key = RowCast::string($row['task_key'] ?? null);
            $name = self::presetName($key, RowCast::string($row['preset_name'] ?? null));
            if ($name === null || isset($names[$key . "\n" . mb_strtolower($name)])) {
                continue;
            }
            $names[$key . "\n" . mb_strtolower($name)] = true;
            $failed = self::write($db, 'UPDATE task_presets SET preset_name = :name WHERE id = :id', [':name' => $name, ':id' => RowCast::int($row['id'] ?? null)]);
            if ($failed !== null) {
                return $failed;
            }
        }

        return null;
    }

    /**
     * @param array<string, string|int> $bindings
     * @return Result<null>|null the failure, or null when the write was done
     */
    private static function write(SqliteConnection $db, string $sql, array $bindings): ?Result
    {
        $statement = $db->prepare($sql);
        if ($statement === false) {
            return Result::databaseFailure('Could not prepare a rename of the presets and triggers of Rename Temporary Episode Titles: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        foreach ($bindings as $name => $value) {
            $statement->bindValue($name, $value, is_int($value) ? SQLITE3_INTEGER : SQLITE3_TEXT);
        }
        $done = $statement->execute();
        $statement->close();

        return $done === false ? self::failure('Could not follow the renamed task: ' . $db->lastErrorMsg()) : null;
    }

    /** @return Result<null> */
    private static function failure(string $message): Result
    {
        /** @var Result<null> */
        return Result::databaseFailure($message)->withCategory(LogCategory::forClass(self::class));
    }
}
