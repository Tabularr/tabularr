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
 * v302 to v303: Rename to Episode Order is Rename Files to Episode Order, because the name says
 * what the task renames, so what Tabularr named after the task's former label takes the new one.
 *
 * A preset the app named `Default - <label>` or `Schedule - <label> - <stamp>`, and a trigger named
 * `<source>: <label>`, take the new label, but a preset whose new name its task already has keeps
 * its own. A name someone gave is kept. Past runs keep what they ran. See docs/TASK_ENGINE.md
 * "Task identity".
 */
final class V303RenameFilesTaskName implements MigrationStep
{
    /** @var array<string, array{0: string, 1: string}> Each renamed task's key to its label before and after this version. */
    public const array LABELS = [
        '3b3ffe32' => ['Rename to Episode Order', 'Rename Files to Episode Order'],
    ];

    public function targetVersion(): int
    {
        return 303;
    }

    public function describe(): string
    {
        return 'Naming the presets and triggers Tabularr stored after Rename Files to Episode Order, which was Rename to Episode Order';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return self::failure('Could not begin transaction: ' . $db->lastErrorMsg());
        }
        $renamed = $this->rename($db, $ddl);
        if ($renamed->isFailure()) {
            $db->exec('ROLLBACK');

            return $renamed;
        }
        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return self::failure('Could not commit transaction: ' . $error);
        }

        return Result::success('The names Tabularr stored follow the label of Rename Files to Episode Order.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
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
    private function rename(SqliteConnection $db, SchemaDdlOperations $ddl): Result
    {
        if ($ddl->columnExists('triggers', 'task_key')) {
            foreach (self::LABELS as $key => [$old, $new]) {
                // A trigger the trigger wizard made is named `<source>: <label>`, numbered from 2 when the name is taken.
                $done = $this->write($db, "UPDATE triggers SET name = substr(name, 1, instr(name, ': ' || :old) + 1) || :new || substr(name, instr(name, ': ' || :old) + 2 + length(:old))
                    WHERE task_key = :key AND instr(name, ': ' || :old) > 1
                      AND (substr(name, instr(name, ': ' || :old) + 2 + length(:old)) = '' OR substr(name, instr(name, ': ' || :old) + 2 + length(:old)) GLOB ' [2-9]' OR substr(name, instr(name, ': ' || :old) + 2 + length(:old)) GLOB ' [1-9][0-9]*' AND substr(name, instr(name, ': ' || :old) + 3 + length(:old)) NOT GLOB '*[^0-9]*')", [
                    ':key' => $key, ':old' => $old, ':new' => $new,
                ]);
                if ($done->isFailure()) {
                    return $done;
                }
            }
        }
        if (!$ddl->columnExists('task_presets', 'task_key')) {
            return Result::success('There are no task presets.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $read = $db->prepare('SELECT id, task_key, preset_name FROM task_presets ORDER BY id');
        if ($read === false) {
            return Result::databaseFailure('Could not prepare the read of the task presets: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        $rows = $read->execute();
        if ($rows === false) {
            $read->close();

            return Result::databaseFailure('Could not read the task presets: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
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
            $done = $this->write($db, 'UPDATE task_presets SET preset_name = :name WHERE id = :id', [':name' => $name, ':id' => RowCast::int($row['id'] ?? null)]);
            if ($done->isFailure()) {
                return $done;
            }
        }

        return Result::success('The names Tabularr stored follow the label.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param array<string, string|int> $bindings
     * @return Result<null>
     */
    private function write(SqliteConnection $db, string $sql, array $bindings): Result
    {
        $statement = $db->prepare($sql);
        if ($statement === false) {
            return Result::databaseFailure('Could not prepare a rename: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        foreach ($bindings as $name => $value) {
            $statement->bindValue($name, $value, is_int($value) ? SQLITE3_INTEGER : SQLITE3_TEXT);
        }
        $done = $statement->execute();
        $statement->close();

        return $done === false
            ? self::failure('Could not follow the renamed task: ' . $db->lastErrorMsg())
            : Result::success('Renamed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<null> */
    private static function failure(string $message): Result
    {
        return Result::databaseFailure($message)->withCategory(LogCategory::forClass(self::class));
    }
}
