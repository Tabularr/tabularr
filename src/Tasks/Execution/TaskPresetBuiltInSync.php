<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Tasks\Execution\Models\BuiltInTaskPreset;

/**
 * Keeps the built-in rows of `task_presets` equal to what the tasks declare. A missing
 * built-in is inserted, and a present one takes the declared name, description and options.
 * A built-in that leaves the code loses its key and stays as a user preset, so no schedule
 * or trigger loses its row. When a declared built-in lists it under `replaces`, every
 * schedule and trigger that ran it runs that built-in instead, and its row goes.
 *
 * Preset names are unique within a task. A user preset of the built-in's task holding its name
 * takes a suffix, as in `Standard Fix (2)`. Two built-ins of one task sharing a name are a
 * declaration mistake, which BuiltInPresetContractTest catches, and the second is left out here.
 *
 * The web kernel and the background runner call {@see sync()} when they boot, before either
 * launches a task with a preset. It writes only when the stored rows differ, so a boot of an
 * unchanged install costs one read.
 */
class TaskPresetBuiltInSync
{
    private const int JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    private readonly SqliteStatementRunner $statementRunner;
    private readonly SqliteTransactionRunner $transactionRunner;

    public function __construct(
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
        private readonly TaskRegistry $taskRegistry,
    ) {
        $db = $mainDatabase->getDb();
        $this->statementRunner = $sqliteRunnerFactory->createStatementRunner($db, $logger, SqliteRetryPolicy::defaultWrite());
        $this->transactionRunner = $sqliteRunnerFactory->createTransactionRunner($db, $logger, SqliteRetryPolicy::defaultWrite());
    }

    /** @return Result<int> The number of rows written, 0 when every built-in already matched. */
    public function sync(): Result
    {
        $wanted = $this->declared();
        if ($wanted === null) {
            return Result::invalidJsonFailure('A built-in task preset\'s options could not be encoded.')->withCategory(LogCategory::forClass(self::class));
        }
        $stored = $this->readStored();
        if ($stored->isFailure()) {
            return $stored;
        }
        if ($this->matches($wanted, $stored->getValue())) {
            return Result::successWithInt(0, 'Built-in task presets match the tasks.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        // Another process may have written them since the read, so the rows are read again
        // under the write lock.
        $written = $this->transactionRunner->runSavepoint(function () use ($wanted): Result {
            $stored = $this->readStored();
            return $stored->isFailure() ? $stored : $this->write($wanted, $stored->getValue());
        }, 'syncBuiltInPresets')->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            return $written;
        }

        $this->logger->info('Wrote ' . CountFormatter::withNoun($written->getValue(), 'built-in task preset change', 'built-in task preset changes') . '.', LogCategory::forClass(self::class));
        return $written;
    }

    /**
     * Every declared built-in by stored key, with its options as stored JSON, or null when
     * one cannot be encoded.
     *
     * @return array<string, array{preset: BuiltInTaskPreset, json: string}>|null
     */
    private function declared(): ?array
    {
        $wanted = [];
        foreach ($this->taskRegistry->all() as $definition) {
            foreach ($definition->getBuiltInPresets() as $preset) {
                $json = Json::encodeValue($preset->options, self::JSON_FLAGS);
                if ($json === null) {
                    return null;
                }
                $wanted[$preset->storedKey()] = ['preset' => $preset, 'json' => $json];
            }
        }
        return $wanted;
    }

    /** @return Result<array<string, array{id: int, name: string, description: string, json: string}>> */
    private function readStored(): Result
    {
        $rows = $this->statementRunner->fetchAll(
            'SELECT id, builtin_key, preset_name, description, options_json FROM task_presets WHERE builtin_key IS NOT NULL',
            [],
            'readBuiltIns',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $stored = [];
        foreach ($rows->getValue() as $row) {
            $stored[RowCast::string($row['builtin_key'] ?? null)] = [
                'id'          => RowCast::int($row['id'] ?? null),
                'name'        => RowCast::string($row['preset_name'] ?? null),
                'description' => RowCast::string($row['description'] ?? null),
                'json'        => RowCast::string($row['options_json'] ?? null),
            ];
        }
        /** @var Result<array<string, array{id: int, name: string, description: string, json: string}>> $result */
        $result = Result::successWithArray($stored, 'Built-in task presets read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * @param array<string, array{preset: BuiltInTaskPreset, json: string}> $wanted
     * @param array<string, array{id: int, name: string, description: string, json: string}> $stored
     */
    private function matches(array $wanted, array $stored): bool
    {
        if (array_diff_key($stored, $wanted) !== []) {
            return false;
        }
        foreach ($wanted as $key => $entry) {
            if (!isset($stored[$key]) || !$this->rowMatches($entry, $stored[$key])) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param array{preset: BuiltInTaskPreset, json: string} $entry
     * @param array{id: int, name: string, description: string, json: string} $row
     */
    private function rowMatches(array $entry, array $row): bool
    {
        return $row['name'] === $entry['preset']->name
            && $row['description'] === $entry['preset']->description
            && $row['json'] === $entry['json'];
    }

    /**
     * @param array<string, array{preset: BuiltInTaskPreset, json: string}> $wanted
     * @param array<string, array{id: int, name: string, description: string, json: string}> $stored
     * @return Result<int>
     */
    private function write(array $wanted, array $stored): Result
    {
        $written = 0;
        $successors = self::successors($wanted);
        foreach (array_diff_key($stored, $wanted) as $key => $row) {
            // A built-in that another takes the place of is moved over after the writes below,
            // which give the successor its row.
            if (isset($successors[$key])) {
                continue;
            }
            $released = $this->statementRunner->execute(
                'UPDATE task_presets SET builtin_key = NULL, updated_at = CURRENT_TIMESTAMP WHERE id = :id',
                [':id' => [$row['id'], SQLITE3_INTEGER]],
                'releaseBuiltIn',
                LogCategory::forClass(self::class),
            );
            if ($released->isFailure()) {
                return $released;
            }
            $this->logger->info(sprintf('No task declares the built-in preset "%s" (%s) now, so it stays as a user preset.', LogText::name($row['name']), $key), LogCategory::forClass(self::class));
            $written++;
        }

        foreach ($wanted as $key => $entry) {
            $row = $stored[$key] ?? null;
            if ($row !== null && $this->rowMatches($entry, $row)) {
                continue;
            }
            $preset = $entry['preset'];
            $free = $this->freeName($preset->name, $preset->taskKey, $row['id'] ?? 0);
            if ($free->isFailure()) {
                return $free;
            }
            if (!$free->getValue()) {
                $this->logger->warning(sprintf('The built-in preset "%s" (%s) was left out, because another built-in preset has its name.', LogText::name($preset->name), $key), LogCategory::forClass(self::class));
                continue;
            }
            $bindings = [
                ':name'        => [$preset->name, SQLITE3_TEXT],
                ':description' => [$preset->description, SQLITE3_TEXT],
                ':options'     => [$entry['json'], SQLITE3_TEXT],
                ':options_version' => [TaskOptionHistory::VERSION, SQLITE3_INTEGER],
            ];
            $saved = $row === null
                ? $this->statementRunner->execute(
                    'INSERT INTO task_presets (preset_name, task_key, description, options_json, options_version, builtin_key, uid, created_at, updated_at)
                     VALUES (:name, :task_key, :description, :options, :options_version, :builtin_key, :uid, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)',
                    [...$bindings, ':task_key' => [$preset->taskKey, SQLITE3_TEXT], ':builtin_key' => [$key, SQLITE3_TEXT], ':uid' => [TaskPresetUid::generate(), SQLITE3_TEXT]],
                    'insertBuiltIn',
                    LogCategory::forClass(self::class),
                )
                : $this->statementRunner->execute(
                    'UPDATE task_presets SET preset_name = :name, description = :description, options_json = :options,
                            options_version = :options_version, updated_at = CURRENT_TIMESTAMP
                      WHERE id = :id',
                    [...$bindings, ':id' => [$row['id'], SQLITE3_INTEGER]],
                    'rewriteBuiltIn',
                    LogCategory::forClass(self::class),
                );
            if ($saved->isFailure()) {
                return $saved;
            }
            $written++;
        }

        foreach (array_intersect_key(array_diff_key($stored, $wanted), $successors) as $key => $row) {
            $moved = $this->moveToSuccessor($key, $row, $successors[$key]);
            if ($moved->isFailure()) {
                return $moved;
            }
            $written++;
        }

        return Result::successWithInt($written, 'Built-in task presets written.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The stored key of each built-in that left the code, with the stored key of the declared
     * built-in that takes its place.
     *
     * @param array<string, array{preset: BuiltInTaskPreset, json: string}> $wanted
     * @return array<string, string>
     */
    private static function successors(array $wanted): array
    {
        $successors = [];
        foreach ($wanted as $key => $entry) {
            foreach ($entry['preset']->replacedStoredKeys() as $replaced) {
                $successors[$replaced] = $key;
            }
        }

        return $successors;
    }

    /**
     * Points every schedule and trigger that names a built-in which left the code at the
     * built-in that takes its place, then deletes the old row. A schedule or trigger that
     * already runs the successor keeps it once. When the successor has no row, because a
     * name clash left it out, the old row stays as a user preset, as a built-in with no
     * successor does.
     *
     * @param array{id: int, name: string, description: string, json: string} $row
     * @return Result<mixed>
     */
    private function moveToSuccessor(string $key, array $row, string $successorKey): Result
    {
        $successor = $this->statementRunner->fetchOne(
            'SELECT id, preset_name FROM task_presets WHERE builtin_key = :key',
            [':key' => [$successorKey, SQLITE3_TEXT]],
            'findSuccessor',
            LogCategory::forClass(self::class),
        );
        if ($successor->isFailure()) {
            return $successor;
        }
        $found = $successor->getValue();
        if ($found === null) {
            return $this->statementRunner->execute(
                'UPDATE task_presets SET builtin_key = NULL, updated_at = CURRENT_TIMESTAMP WHERE id = :id',
                [':id' => [$row['id'], SQLITE3_INTEGER]],
                'releaseBuiltIn',
                LogCategory::forClass(self::class),
            );
        }
        $bindings = [':old' => [$row['id'], SQLITE3_INTEGER], ':new' => [RowCast::int($found['id'] ?? null), SQLITE3_INTEGER]];
        foreach (['schedule_task_presets', 'trigger_task_presets'] as $table) {
            foreach ([
                'UPDATE OR IGNORE ' . $table . ' SET preset_id = :new WHERE preset_id = :old',
                'DELETE FROM ' . $table . ' WHERE preset_id = :old',
            ] as $sql) {
                $done = $this->statementRunner->execute($sql, $bindings, 'moveToSuccessor', LogCategory::forClass(self::class));
                if ($done->isFailure()) {
                    return $done;
                }
            }
        }
        $deleted = $this->statementRunner->execute(
            'DELETE FROM task_presets WHERE id = :old',
            [':old' => [$row['id'], SQLITE3_INTEGER]],
            'deleteReplacedBuiltIn',
            LogCategory::forClass(self::class),
        );
        if ($deleted->isSuccess()) {
            $this->logger->info(sprintf('The built-in preset "%s" (%s) left the code, so every schedule and trigger that ran it runs "%s" now.', LogText::name($row['name']), $key, RowCast::string($found['preset_name'] ?? null)), LogCategory::forClass(self::class));
        }

        return $deleted;
    }

    /**
     * Frees a built-in's name in its task, renaming a user preset of that task that holds it
     * with the first free suffix. False when another built-in of the task holds it.
     *
     * @return Result<bool>
     */
    private function freeName(string $name, string $taskKey, int $builtInId): Result
    {
        $holder = $this->statementRunner->fetchOne(
            'SELECT id, preset_name, builtin_key FROM task_presets WHERE task_key = :task_key AND preset_name = :name COLLATE NOCASE AND id <> :id',
            [':task_key' => [$taskKey, SQLITE3_TEXT], ':name' => [$name, SQLITE3_TEXT], ':id' => [$builtInId, SQLITE3_INTEGER]],
            'findNameHolder',
            LogCategory::forClass(self::class),
        );
        if ($holder->isFailure()) {
            return $holder;
        }
        $row = $holder->getValue();
        if ($row === null) {
            return Result::successWithBool(true, 'The name is free.', LogLevel::Debug);
        }
        if (RowCast::nullableString($row['builtin_key'] ?? null) !== null) {
            return Result::successWithBool(false, 'A built-in preset holds the name.', LogLevel::Debug);
        }

        $held = RowCast::string($row['preset_name'] ?? null);
        for ($suffix = 2; ; $suffix++) {
            $candidate = $held . ' (' . $suffix . ')';
            $taken = $this->statementRunner->exists(
                'SELECT 1 FROM task_presets WHERE task_key = :task_key AND preset_name = :name COLLATE NOCASE',
                [':task_key' => [$taskKey, SQLITE3_TEXT], ':name' => [$candidate, SQLITE3_TEXT]],
                'findFreeSuffix',
                LogCategory::forClass(self::class),
            );
            if ($taken->isFailure()) {
                return $taken;
            }
            if (!$taken->getValue()) {
                break;
            }
        }
        $renamed = $this->statementRunner->execute(
            // The new name is no longer one Tabularr made from the task's label.
            "UPDATE task_presets SET preset_name = :name, name_kind = NULL, name_prefix = '', name_suffix = '', updated_at = CURRENT_TIMESTAMP WHERE id = :id",
            [':name' => [$candidate, SQLITE3_TEXT], ':id' => [RowCast::int($row['id'] ?? null), SQLITE3_INTEGER]],
            'renameNameHolder',
            LogCategory::forClass(self::class),
        );
        if ($renamed->isFailure()) {
            return $renamed;
        }
        $this->logger->info(sprintf('Renamed the preset "%s" to "%s", because a built-in preset takes its name.', $held, $candidate), LogCategory::forClass(self::class));
        return Result::successWithBool(true, 'The name is free.', LogLevel::Debug);
    }
}
