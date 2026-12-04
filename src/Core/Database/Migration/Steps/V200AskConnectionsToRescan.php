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
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * v199 to v200: the two rescan tasks and the two after-run options become one of each.
 *
 * Rescan in Media Servers folds into Rescan in Media Manager's key, and each stored row of
 * either keeps asking the half it asked, through the option of the other half. A trigger holds
 * no options, and saving a schedule clears its own, so one with no preset gets a preset that
 * holds them. `update_media_manager` and
 * `notify_media_servers` become `ask_connections_to_rescan`, on when either was on, and the two
 * stages of a finished run's checklist become one. A settings bundle written before is rewritten
 * the same way as it is imported. See docs/MEDIA_MANAGERS.md "Rescan and rename".
 */
final class V200AskConnectionsToRescan implements MigrationStep
{
    private const string TASK = 'eb7dd9e5';
    private const string RETIRED_TASK = '3cde026f';

    /** The options of a stored row and the half it did not ask. */
    private const array OTHER_HALF = [
        self::TASK         => 'ask_media_servers',
        self::RETIRED_TASK => 'ask_media_managers',
    ];

    /** The preset a trigger or schedule of each task gets when it has none. */
    private const array PRESET_NAMES = [
        self::TASK         => 'Media Managers Only',
        self::RETIRED_TASK => 'Media Servers Only',
    ];

    /** What names presets: its table, the table of its presets, that table's key, and its rows a person made. */
    private const array PRESET_HOLDERS = [
        ['triggers', 'trigger_task_presets', 'trigger_id', '1'],
        ['schedules', 'schedule_task_presets', 'schedule_id', "kind = 'user'"],
    ];

    /** The tables that store a task key with its options. */
    private const array OPTION_TABLES = ['jobs', 'schedules', 'task_presets', 'job_preset_snapshots'];

    /** The tasks whose media manager half was hidden, so a row of one without it never asked it. */
    private const array SERVERS_ALONE = ['b03d51b3', 'cff71ed8', 'b5c1ca5e', '79c42c09'];

    /** A stored value that means off, as a text or a number. */
    private const string OFF_VALUES = "(0, '0', '', 'false', 'off', 'no')";

    private const string PINNED_TASKS = 'task_picker.pinned_tasks';

    private const string STAGE_KEY = 'connections';
    private const string STAGE_LABEL = 'Ask Connections to Rescan';

    /** The state a merged stage takes, the first one either stage holds. */
    private const array STAGE_STATES = ['active', 'done', 'pending', 'skipped'];

    public function targetVersion(): int
    {
        return 200;
    }

    public function describe(): string
    {
        return 'Joining the two rescan tasks and the two rescan options into Ask Connections to Rescan';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory($category);
        }

        $runner = new SqliteStatementRunner($db, $logger);
        foreach ([
            fn(): Result => $this->givePresets($runner, $ddl),
            fn(): Result => $this->keepTheHalfEachRowAsked($runner, $ddl),
            fn(): Result => $this->makePresetNamesUnique($runner, $ddl),
            fn(): Result => $this->renameTask($runner, $ddl),
            fn(): Result => $this->mergePinnedTasks($runner, $ddl),
            fn(): Result => $this->mergeOptions($runner, $ddl),
            fn(): Result => $this->mergeStages($runner, $ddl),
        ] as $part) {
            $done = $part();
            if ($done->isFailure()) {
                $db->exec('ROLLBACK');

                return Result::databaseFailure('Could not join the rescan tasks and options: ' . $done->getMessage())->withCategory($category);
            }
        }

        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory($category);
        }

        return Result::success('The rescan tasks and options are one.', LogLevel::Debug)->withCategory($category);
    }

    /** @return Result<mixed> */
    private function givePresets(SqliteStatementRunner $runner, SchemaDdlOperations $ddl): Result
    {
        $holders = array_filter(self::PRESET_HOLDERS, static fn(array $holder): bool => $ddl->columnExists($holder[0], 'task_key') && $ddl->columnExists($holder[1], 'preset_id'));
        foreach (self::PRESET_NAMES as $task => $name) {
            $without = [];
            foreach ($holders as [$table, $links, $key, $users]) {
                $rows = $runner->fetchAll(
                    /* sql-identifier: every interpolated value comes from PRESET_HOLDERS */
                    "SELECT id FROM {$table} WHERE task_key = :task AND {$users} AND id NOT IN (SELECT {$key} FROM {$links}) ORDER BY id",
                    [':task' => [$task, SQLITE3_TEXT]],
                    'Read what asks for a rescan with no preset',
                    LogCategory::forClass(self::class),
                );
                if ($rows->isFailure()) {
                    return $rows;
                }
                if ($rows->getValue() !== []) {
                    $without[] = [$table, $links, $key, $users];
                }
            }
            if ($without === []) {
                continue;
            }
            $free = $this->freePresetName($runner, $name);
            if ($free->isFailure()) {
                return $free;
            }
            $name = Cast::toString($free->getValue());
            // The options the row gets are the empty object, which the next step fills as it
            // fills every preset of the task.
            $made = $this->write($runner, "INSERT INTO task_presets (preset_name, task_key, description, options_json, uid)
                VALUES (:name, :task, 'The connections asked before the rescan tasks became one.', '{}', lower(hex(randomblob(16))))", [
                ':name' => [$name, SQLITE3_TEXT],
                ':task' => [$task, SQLITE3_TEXT],
            ]);
            if ($made->isFailure()) {
                return $made;
            }
            foreach ($without as [$table, $links, $key, $users]) {
                /* sql-identifier: every interpolated value comes from PRESET_HOLDERS */
                $linked = $this->write($runner, "INSERT INTO {$links} ({$key}, position, preset_id)
                    SELECT id, 0, (SELECT max(id) FROM task_presets WHERE task_key = :task AND preset_name = :name)
                      FROM {$table}
                     WHERE task_key = :task AND {$users} AND id NOT IN (SELECT {$key} FROM {$links})", [
                    ':name' => [$name, SQLITE3_TEXT],
                    ':task' => [$task, SQLITE3_TEXT],
                ]);
                if ($linked->isFailure()) {
                    return $linked;
                }
            }
        }

        return self::nothingToDo();
    }

    /** @return Result<mixed> */
    private function keepTheHalfEachRowAsked(SqliteStatementRunner $runner, SchemaDdlOperations $ddl): Result
    {
        foreach (self::OPTION_TABLES as $table) {
            if (!$ddl->columnExists($table, 'options_json') || !$ddl->columnExists($table, 'task_key')) {
                continue;
            }
            $stored = "CASE WHEN json_valid(options_json) AND json_type(options_json) = 'object' THEN options_json ELSE '{}' END";
            foreach (self::OTHER_HALF as $task => $option) {
                /* sql-identifier: $table, $option and $stored come from this class */
                $kept = $this->write($runner, "UPDATE {$table}
                      SET options_json = json_set({$stored}, '$.{$option}', json('false'))
                    WHERE task_key = :task
                      AND json_type({$stored}, '$.ask_media_managers') IS NULL
                      AND json_type({$stored}, '$.ask_media_servers') IS NULL", [':task' => [$task, SQLITE3_TEXT]]);
                if ($kept->isFailure()) {
                    return $kept;
                }
            }
        }

        return self::nothingToDo();
    }

    /**
     * A preset name is unique within its task, so a preset of the retired task whose name the
     * other task holds takes a number after it.
     *
     * @return Result<mixed>
     */
    private function makePresetNamesUnique(SqliteStatementRunner $runner, SchemaDdlOperations $ddl): Result
    {
        if (!$ddl->columnExists('task_presets', 'preset_name')) {
            return self::nothingToDo();
        }
        $shared = $runner->fetchAll(
            'SELECT id, preset_name FROM task_presets WHERE task_key = :retired
                AND preset_name COLLATE NOCASE IN (SELECT preset_name FROM task_presets WHERE task_key = :task) ORDER BY id',
            [':retired' => [self::RETIRED_TASK, SQLITE3_TEXT], ':task' => [self::TASK, SQLITE3_TEXT]],
            'Read the rescan presets that share a name',
            LogCategory::forClass(self::class),
        );
        if ($shared->isFailure()) {
            return $shared;
        }
        foreach ($shared->getValue() as $row) {
            $free = $this->freePresetName($runner, RowCast::string($row['preset_name'] ?? null));
            if ($free->isFailure()) {
                return $free;
            }
            $renamed = $this->write($runner, 'UPDATE task_presets SET preset_name = :name WHERE id = :id', [
                ':name' => [Cast::toString($free->getValue()), SQLITE3_TEXT],
                ':id'   => [RowCast::int($row['id'] ?? null), SQLITE3_INTEGER],
            ]);
            if ($renamed->isFailure()) {
                return $renamed;
            }
        }

        return self::nothingToDo();
    }

    /**
     * The name, or the name with the first number after it that no preset of either task holds.
     *
     * @return Result<string>
     */
    private function freePresetName(SqliteStatementRunner $runner, string $name): Result
    {
        for ($number = 1; ; $number++) {
            $candidate = $number === 1 ? $name : $name . ' (' . $number . ')';
            $taken = $runner->exists(
                'SELECT 1 FROM task_presets WHERE task_key IN (:task, :retired) AND preset_name = :name COLLATE NOCASE',
                [
                    ':task'    => [self::TASK, SQLITE3_TEXT],
                    ':retired' => [self::RETIRED_TASK, SQLITE3_TEXT],
                    ':name'    => [$candidate, SQLITE3_TEXT],
                ],
                'Look up a preset name',
                LogCategory::forClass(self::class),
            );
            if ($taken->isFailure()) {
                return $taken;
            }
            if (!$taken->getValue()) {
                return Result::successWithString($candidate)->withCategory(LogCategory::forClass(self::class));
            }
        }
    }

    /** @return Result<mixed> */
    private function renameTask(SqliteStatementRunner $runner, SchemaDdlOperations $ddl): Result
    {
        foreach ([...self::OPTION_TABLES, 'triggers', 'task_processed_files'] as $table) {
            if (!$ddl->columnExists($table, 'task_key')) {
                continue;
            }
            // A file either task processed holds one row afterwards.
            $or = $table === 'task_processed_files' ? ' OR REPLACE' : '';
            /* sql-identifier: $table comes from this class's constants */
            $renamed = $this->write($runner, "UPDATE{$or} {$table} SET task_key = :task WHERE task_key = :retired", [
                ':task'    => [self::TASK, SQLITE3_TEXT],
                ':retired' => [self::RETIRED_TASK, SQLITE3_TEXT],
            ]);
            if ($renamed->isFailure()) {
                return $renamed;
            }
        }

        return self::nothingToDo();
    }

    /** @return Result<mixed> */
    private function mergePinnedTasks(SqliteStatementRunner $runner, SchemaDdlOperations $ddl): Result
    {
        if (!$ddl->columnExists('app_settings', 'setting_value')) {
            return self::nothingToDo();
        }
        $rows = $runner->fetchAll(
            'SELECT id, setting_value FROM app_settings WHERE setting_key = :key AND instr(setting_value, :retired) > 0',
            [':key' => [self::PINNED_TASKS, SQLITE3_TEXT], ':retired' => [self::RETIRED_TASK, SQLITE3_TEXT]],
            'Read the pinned tasks',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        foreach ($rows->getValue() as $row) {
            $pinned = Json::decodeObjectOrEmpty(RowCast::string($row['setting_value'] ?? null));
            $keys = array_map(
                static fn(string $key): string => $key === self::RETIRED_TASK ? self::TASK : $key,
                Cast::toStringList((array) ($pinned['task_keys'] ?? [])),
            );
            $pinned['task_keys'] = array_values(array_unique($keys));
            $saved = $this->write($runner, 'UPDATE app_settings SET setting_value = :value WHERE id = :id', [
                ':value' => [Json::encodeValue($pinned) ?? '', SQLITE3_TEXT],
                ':id'    => [RowCast::int($row['id'] ?? null), SQLITE3_INTEGER],
            ]);
            if ($saved->isFailure()) {
                return $saved;
            }
        }

        return self::nothingToDo();
    }

    /** @return Result<mixed> */
    private function mergeOptions(SqliteStatementRunner $runner, SchemaDdlOperations $ddl): Result
    {
        $off = self::OFF_VALUES;
        // An option a row leaves out took its default, which was on, and a plan's was off.
        $alone = "('" . implode("', '", self::SERVERS_ALONE) . "')";
        $columns = [['jobs', 'plan_json', '0', '0']];
        foreach (self::OPTION_TABLES as $table) {
            $columns[] = [$table, 'options_json', "CASE WHEN task_key IN {$alone} THEN 0 ELSE 1 END", '1'];
        }
        foreach ($columns as [$table, $column, $managersDefault, $serversDefault]) {
            if (!$ddl->columnExists($table, $column) || !$ddl->columnExists($table, 'task_key')) {
                continue;
            }
            /* sql-identifier: every interpolated value comes from this class's constants */
            $merged = $this->write($runner, "UPDATE {$table}
                  SET {$column} = json_remove(json_set({$column}, '$.ask_connections_to_rescan',
                          CASE WHEN COALESCE(json_extract({$column}, '$.update_media_manager'), {$managersDefault}) NOT IN {$off}
                                 OR COALESCE(json_extract({$column}, '$.notify_media_servers'), {$serversDefault}) NOT IN {$off}
                               THEN json('true') ELSE json('false') END),
                          '$.update_media_manager', '$.notify_media_servers')
                WHERE " . self::holdsAnOldOption($column));
            if ($merged->isFailure()) {
                return $merged;
            }
        }
        if (!$ddl->columnExists('job_settings', 'settings_json')) {
            return self::nothingToDo();
        }

        // A recorded default is an object of its value and the tier it came from.
        /* sql-identifier: $off comes from this class's constant */
        return $this->write($runner, "UPDATE job_settings
              SET settings_json = json_remove(json_set(settings_json, '$.ask_connections_to_rescan', json_object(
                      'value', CASE WHEN COALESCE(json_extract(settings_json, '$.update_media_manager.value'), 0) NOT IN {$off}
                                      OR COALESCE(json_extract(settings_json, '$.notify_media_servers.value'), 0) NOT IN {$off}
                                    THEN json('true') ELSE json('false') END,
                      'source', COALESCE(json_extract(settings_json, '$.update_media_manager.source'),
                                         json_extract(settings_json, '$.notify_media_servers.source')))),
                      '$.update_media_manager', '$.notify_media_servers')
            WHERE " . self::holdsAnOldOption('settings_json'));
    }

    /** @return Result<mixed> */
    private function mergeStages(SqliteStatementRunner $runner, SchemaDdlOperations $ddl): Result
    {
        if (!$ddl->columnExists('jobs', 'progress_stages_json')) {
            return self::nothingToDo();
        }
        // LIKE ignores case, because the checklists of older runs spell the labels in sentence case.
        $rows = $runner->fetchAll(
            'SELECT id, progress_stages_json FROM jobs WHERE progress_stages_json LIKE \'%"label":"Rescan in media%\'',
            [],
            'Read the checklists that name a rescan',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        foreach ($rows->getValue() as $row) {
            $merged = self::withOneStage(RowCast::string($row['progress_stages_json'] ?? null));
            if ($merged === null) {
                continue;
            }
            $saved = $this->write($runner, 'UPDATE jobs SET progress_stages_json = :stages WHERE id = :id', [
                ':stages' => [$merged, SQLITE3_TEXT],
                ':id'     => [RowCast::int($row['id'] ?? null), SQLITE3_INTEGER],
            ]);
            if ($saved->isFailure()) {
                return $saved;
            }
        }

        return self::nothingToDo();
    }

    /**
     * A task preset, schedule, or trigger row of a settings bundle as this step leaves a stored
     * one. A trigger's row holds no options, so it gains none.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function withJoinedTask(array $row): array
    {
        $task = Cast::toString($row['task_key'] ?? '');
        if (array_key_exists('options', $row) && (is_array($row['options']) || $row['options'] === null)) {
            $row['options'] = self::withJoinedOptions($task, Cast::toStringKeyedArray((array) $row['options']));
        }
        if ($task === self::RETIRED_TASK) {
            $row['task_key'] = self::TASK;
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private static function withJoinedOptions(string $task, array $options): array
    {
        $managers = $options['update_media_manager'] ?? null;
        $servers = $options['notify_media_servers'] ?? null;
        unset($options['update_media_manager'], $options['notify_media_servers']);
        if ($managers !== null || $servers !== null) {
            $options['ask_connections_to_rescan'] = Cast::toBool($managers ?? !in_array($task, self::SERVERS_ALONE, true)) || Cast::toBool($servers ?? true);
        }
        $otherHalf = self::OTHER_HALF[$task] ?? null;
        if ($otherHalf !== null && !isset($options['ask_media_managers']) && !isset($options['ask_media_servers'])) {
            $options[$otherHalf] = false;
        }

        return $options;
    }

    /** The checklist with its rescan stages as one, or null for one that cannot be read. */
    private static function withOneStage(string $json): ?string
    {
        $document = Json::decodeObjectOrEmpty($json);
        $stages = [];
        $rescans = [];
        foreach ((array) ($document['stages'] ?? []) as $stage) {
            $label = strtolower(Cast::toString(is_array($stage) ? $stage['label'] ?? '' : ''));
            if (!is_array($stage) || !in_array($label, ['rescan in media managers', 'rescan in media servers'], true)) {
                $stages[] = $stage;
                continue;
            }
            if ($rescans === []) {
                $stages[] = self::STAGE_KEY;
            }
            $rescans[] = $stage;
        }
        if ($rescans === []) {
            return null;
        }

        $states = array_map(static fn(array $stage): string => Cast::toString($stage['state'] ?? ''), $rescans);
        $one = ['key' => self::STAGE_KEY, 'label' => self::STAGE_LABEL] + $rescans[0];
        foreach (self::STAGE_STATES as $state) {
            if (in_array($state, $states, true)) {
                $one['state'] = $state;
                break;
            }
        }
        $document['stages'] = array_map(static fn(mixed $stage): mixed => $stage === self::STAGE_KEY ? $one : $stage, $stages);

        return Json::encodeValue($document);
    }

    private static function holdsAnOldOption(string $column): string
    {
        // instr() first, so a row without either key is never parsed.
        return "(instr({$column}, '\"update_media_manager\"') > 0 OR instr({$column}, '\"notify_media_servers\"') > 0)
                  AND json_valid({$column})
                  AND (json_type({$column}, '$.update_media_manager') IS NOT NULL OR json_type({$column}, '$.notify_media_servers') IS NOT NULL)";
    }

    /**
     * @param array<string, array{mixed, int}> $bindings
     * @return Result<mixed>
     */
    private function write(SqliteStatementRunner $runner, string $sql, array $bindings = []): Result
    {
        return $runner->execute($sql, $bindings, 'Join the rescan tasks and options', LogCategory::forClass(self::class));
    }

    /** @return Result<null> */
    private static function nothingToDo(): Result
    {
        return Result::success('Done.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
