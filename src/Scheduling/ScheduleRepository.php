<?php

declare(strict_types=1);

namespace App\Scheduling;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatement;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Scheduling\Models\Schedule;
use App\Scheduling\Models\ScheduleCadence;
use App\Tasks\Execution\TaskOptionHistory;
use App\Tasks\Naming\GeneratedName;

/**
 * Data access for the `schedules` table. Every read goes through
 * {@see SqliteStatementRunner}, and every write is prepared and bound and executed under
 * the busy and locked retry policy. Every method returns an annotated Result.
 *
 * A system row, meaning kind = 'system', can be disabled and have its cadence changed but
 * is never deleted. {@see delete()} is scoped to user rows at the SQL level, so a system
 * schedule can never be removed by id.
 */
class ScheduleRepository
{
    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        MainDatabase     $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        LoggerInterface     $logger,
        private readonly ResultHandler $resultHandler,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($this->db, $logger, SqliteRetryPolicy::defaultWrite());
    }

    /** @return Result<list<Schedule>> */
    public function listAll(): Result
    {
        return $this->listWhere('', [], 'listAll');
    }

    /** @return Result<list<Schedule>> */
    public function listEnabled(): Result
    {
        return $this->listWhere('WHERE enabled = 1', [], 'listEnabled');
    }

    /**
     * The system rows whose key starts with `$prefix`, such as the tag sync schedule of each
     * connection.
     *
     * @return Result<list<Schedule>>
     */
    public function listBySystemKeyPrefix(string $prefix): Result
    {
        return $this->listWhere(
            "WHERE kind = 'system' AND substr(system_key, 1, length(:prefix)) = :prefix",
            [':prefix' => [$prefix, SQLITE3_TEXT]],
            'listBySystemKeyPrefix',
        );
    }

    /** @return Result<Schedule> */
    public function getById(int $id): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT * FROM schedules WHERE id = :id',
            [':id' => [$id, SQLITE3_INTEGER]],
            'getById',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $row = $fetchResult->getValue();
        if ($row === null) {
            return Result::fileNotFoundFailure('Schedule not found: ' . $id, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        $presetIdsResult = $this->loadPresetIds(RowCast::int($row['id'] ?? null));
        if ($presetIdsResult->isFailure()) {
            return $presetIdsResult;
        }
        $row['preset_ids'] = $presetIdsResult->getValue();

        $decoded = Schedule::fromRow($row)->log($this->resultHandler, __METHOD__);
        if ($decoded->isFailure()) {
            return $decoded;
        }
        /** @var Result<Schedule> $result */
        $result = Result::successWithObject($decoded->getValue(), 'Schedule loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * Fetch a schedule by its stable system_key, such as 'database-backup'. A page that
     * manages one specific seeded system schedule uses it. The Database settings page edits
     * the backup schedule this way, without knowing its numeric id.
     *
     * @return Result<Schedule>
     */
    public function getBySystemKey(string $systemKey): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT * FROM schedules WHERE system_key = :key',
            [':key' => [$systemKey, SQLITE3_TEXT]],
            'getBySystemKey',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $row = $fetchResult->getValue();
        if ($row === null) {
            return Result::fileNotFoundFailure('System schedule not found: ' . $systemKey, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        $presetIdsResult = $this->loadPresetIds(RowCast::int($row['id'] ?? null));
        if ($presetIdsResult->isFailure()) {
            return $presetIdsResult;
        }
        $row['preset_ids'] = $presetIdsResult->getValue();

        $decoded = Schedule::fromRow($row)->log($this->resultHandler, __METHOD__);
        if ($decoded->isFailure()) {
            return $decoded;
        }
        /** @var Result<Schedule> $result */
        $result = Result::successWithObject($decoded->getValue(), 'System schedule loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * Turns off every enabled schedule that uses one of these task presets, and answers with the ones
     * it turned off. A settings import calls it before it gives a preset other options.
     *
     * @param list<int> $presetIds
     * @return Result<array<int, string>> schedule id to name
     */
    public function switchOffUsingPresets(array $presetIds): Result
    {
        if ($presetIds === []) {
            return Result::successWithArray([], 'No preset changed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $in = SqlFragment::placeholders($presetIds, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT s.id, s.schedule_name AS name FROM schedules s
              WHERE s.enabled = 1
                AND EXISTS (SELECT 1 FROM schedule_task_presets link
                             WHERE link.schedule_id = s.id AND link.preset_id IN (' . $in->sql . '))
              ORDER BY s.schedule_name COLLATE NOCASE ASC',
            $in->bindings,
            'switchOffUsingPresets',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $names = [];
        foreach ($rows->getValue() as $row) {
            $id = RowCast::int($row['id'] ?? null);
            $off = $this->setEnabled($id, false);
            if ($off->isFailure()) {
                return $off;
            }
            $names[$id] = RowCast::string($row['name'] ?? null);
        }

        return Result::successWithArray($names, 'Turned off ' . CountFormatter::withNoun(count($names), 'schedule', 'schedules') . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<bool> Whether a system schedule with this key already exists. */
    public function existsBySystemKey(string $systemKey): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT 1 AS present FROM schedules WHERE system_key = :key',
            [':key' => [$systemKey, SQLITE3_TEXT]],
            'existsBySystemKey',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        return Result::successWithBool($fetchResult->getValue() !== null, 'Existence checked.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Realign a seeded system schedule's task_key when it drifts from the current
     * definition. task_key is not user-editable for a system schedule, where only the
     * cadence and the enabled flag are, so correcting it never overrides a user's choice. It
     * is idempotent and touches only a row whose task_key differs.
     *
     * @return Result<int> number of rows realigned
     */
    public function alignSystemScheduleTaskKey(string $systemKey, string $taskKey): Result
    {
        $stmt = $this->db->prepare(
            "UPDATE schedules
                SET task_key = :task_key, updated_at = CURRENT_TIMESTAMP
              WHERE system_key = :key AND kind = 'system' AND task_key != :task_key",
        );
        if ($stmt === false) {
            return Result::databaseFailure('Failed to prepare alignSystemScheduleTaskKey.')->withCategory(LogCategory::forClass(self::class));
        }

        $stmt->bindValue(':task_key', $taskKey, SQLITE3_TEXT);
        $stmt->bindValue(':key', $systemKey, SQLITE3_TEXT);

        if ($this->sqliteStatementRunner->executeWrite($stmt, 'ScheduleRepository alignSystemScheduleTaskKey') === false) {
            return Result::databaseFailure('Failed to realign system schedule task_key.')->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithInt($this->db->changes(), 'System schedule task_key realigned.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Insert a seeded system schedule. The caller, ScheduleSeeder, guarantees it does not
     * already exist. `$generatedName` says the name is the task's label, which follows the task
     * when it is renamed.
     *
     * @param array<string, mixed> $options
     * @return Result<int>
     */
    public function insertSystemSchedule(
        string          $systemKey,
        string          $name,
        string          $taskKey,
        array           $options,
        ScheduleCadence $cadence,
        string          $nextDueAt,
        string          $intervalMode = Schedule::MODE_FIXED,
        bool            $enabled = true,
        ?GeneratedName  $generatedName = null,
    ): Result {
        $optionsJson = RowCast::mapToJson($options);
        if ($optionsJson === null) {
            return Result::invalidJsonFailure('Could not encode schedule options or target paths for storage.');
        }

        $stmt = $this->db->prepare(
            "INSERT INTO schedules
                (schedule_name, kind, system_key, task_key, options_json, options_version, name_kind, target_paths_json,
                 interval_value, interval_mode, interval_unit, anchor_time, run_days, start_date, enabled, next_due_at, created_at, updated_at)
             VALUES
                (:name, 'system', :system_key, :task_key, :options_json, :options_version, :name_kind, '[]',
                 :interval_value, :interval_mode, :interval_unit, :anchor_time, :run_days, :start_date, :enabled, :next_due_at, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)",
        );
        if ($stmt === false) {
            return Result::databaseFailure('Failed to prepare insertSystemSchedule.')->withCategory(LogCategory::forClass(self::class));
        }

        $stmt->bindValue(':interval_mode', $intervalMode, SQLITE3_TEXT);
        $stmt->bindValue(':enabled', $enabled ? 1 : 0, SQLITE3_INTEGER);
        $stmt->bindValue(':name', $name, SQLITE3_TEXT);
        $stmt->bindValue(':system_key', $systemKey, SQLITE3_TEXT);
        $stmt->bindValue(':task_key', $taskKey, SQLITE3_TEXT);
        $stmt->bindValue(':options_json', $optionsJson, SQLITE3_TEXT);
        $stmt->bindValue(':options_version', TaskOptionHistory::VERSION, SQLITE3_INTEGER);
        $stmt->bindValue(':name_kind', $generatedName?->kind->value, $generatedName === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $stmt->bindValue(':interval_value', max(1, $cadence->intervalValue), SQLITE3_INTEGER);
        $stmt->bindValue(':interval_unit', $cadence->intervalUnit, SQLITE3_TEXT);
        $this->bindCadenceDays($stmt, $cadence);
        $stmt->bindValue(':next_due_at', $nextDueAt, SQLITE3_TEXT);

        if ($this->sqliteStatementRunner->executeWrite($stmt, 'ScheduleRepository insertSystemSchedule') === false) {
            return Result::databaseFailure('Failed to insert system schedule.')->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithInt((int) $this->db->lastInsertRowID(), 'System schedule seeded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Delete a seeded system schedule whose system_key has been retired from the seeder's
     * definitions. A retired row points at a task key the registry no longer knows, so the
     * Schedules page would list a schedule that can never run. A user schedule, meaning
     * kind is not 'system', is never touched, and neither is a row whose key starts with one
     * of `$keepPrefixes`, which a feature other than the seeder owns.
     *
     * @param list<string> $keepKeys
     * @param list<string> $keepPrefixes
     * @return Result<int> number of rows removed
     */
    public function deleteSystemSchedulesNotIn(array $keepKeys, array $keepPrefixes = []): Result
    {
        if ($keepKeys === []) {
            return Result::successWithInt(0, 'No system keys defined; refusing a blanket delete.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $placeholders = [];
        $bindings = [];
        foreach (array_values($keepKeys) as $index => $key) {
            $placeholder = ':key' . $index;
            $placeholders[] = $placeholder;
            $bindings[$placeholder] = $key;
        }

        $prefixSql = '';
        foreach (array_values($keepPrefixes) as $index => $prefix) {
            $placeholder = ':prefix' . $index;
            $prefixSql .= ' AND substr(system_key, 1, length(' . $placeholder . ')) != ' . $placeholder;
            $bindings[$placeholder] = $prefix;
        }

        /* sql-identifier: runs of named placeholders, one per bound system key and kept prefix */
        $stmt = $this->db->prepare(
            "DELETE FROM schedules
              WHERE kind = 'system' AND system_key NOT IN (" . implode(', ', $placeholders) . ')' . $prefixSql,
        );
        if ($stmt === false) {
            return Result::databaseFailure('Failed to prepare deleteSystemSchedulesNotIn.')->withCategory(LogCategory::forClass(self::class));
        }
        foreach ($bindings as $placeholder => $key) {
            $stmt->bindValue($placeholder, $key, SQLITE3_TEXT);
        }

        if ($this->sqliteStatementRunner->executeWrite($stmt, 'ScheduleRepository deleteSystemSchedulesNotIn') === false) {
            return Result::databaseFailure('Failed to delete retired system schedules.')->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithInt($this->db->changes(), 'Retired system schedules removed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Rename a system schedule, such as a connection's tag sync schedule after the connection
     * was renamed.
     *
     * @return Result<null>
     */
    public function renameSystemSchedule(int $id, string $name): Result
    {
        $renamed = $this->sqliteStatementRunner->execute(
            "UPDATE schedules SET schedule_name = :name, name_kind = NULL, name_prefix = '', name_suffix = '', updated_at = CURRENT_TIMESTAMP WHERE id = :id AND kind = 'system'",
            [':name' => [$name, SQLITE3_TEXT], ':id' => [$id, SQLITE3_INTEGER]],
            'renameSystemSchedule',
            LogCategory::forClass(self::class),
        );

        return $renamed->isFailure()
            ? $renamed
            : Result::success('System schedule renamed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Delete one system schedule by its key. Only the feature that owns the key calls it, such
     * as a connection's tag sync settings when its schedule goes back to its app's sync.
     *
     * @return Result<null>
     */
    public function deleteSystemScheduleByKey(string $systemKey): Result
    {
        $deleted = $this->sqliteStatementRunner->execute(
            "DELETE FROM schedules WHERE system_key = :key AND kind = 'system'",
            [':key' => [$systemKey, SQLITE3_TEXT]],
            'deleteSystemScheduleByKey',
            LogCategory::forClass(self::class),
        );

        return $deleted->isFailure()
            ? $deleted
            : Result::success('System schedule deleted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Insert a user schedule.
     *
     * @param array<string, mixed> $options
     * @param list<string> $targetPaths
     * @param list<int>|int|null $presetIds
     * @return Result<int>
     */
    public function insertUserSchedule(
        string          $name,
        string          $taskKey,
        array|int|null  $presetIds,
        array           $options,
        array           $targetPaths,
        ScheduleCadence $cadence,
        bool            $enabled,
        string          $nextDueAt,
    ): Result {
        $name = trim($name);
        $taskKey = trim($taskKey);
        if ($name === '' || $taskKey === '') {
            return Result::invalidArgumentFailure('A schedule needs a name and a task.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $optionsJson = RowCast::mapToJson($options);
        $pathsJson = $this->encodeStringList($targetPaths);
        if ($optionsJson === null || $pathsJson === null) {
            return Result::invalidJsonFailure('Could not encode schedule options or target paths for storage.');
        }

        if ($this->db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Failed to begin schedule transaction.')->withCategory(LogCategory::forClass(self::class));
        }

        $stmt = $this->db->prepare(
            "INSERT INTO schedules
                (schedule_name, kind, system_key, task_key, options_json, options_version, target_paths_json,
                 interval_value, interval_unit, anchor_time, run_days, start_date, enabled, next_due_at, created_at, updated_at)
             VALUES
                (:name, 'user', NULL, :task_key, :options_json, :options_version, :target_paths_json,
                 :interval_value, :interval_unit, :anchor_time, :run_days, :start_date, :enabled, :next_due_at, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)",
        );
        if ($stmt === false) {
            $this->db->exec('ROLLBACK');
            return Result::databaseFailure('Failed to prepare insertUserSchedule.')->withCategory(LogCategory::forClass(self::class));
        }

        $stmt->bindValue(':name', $name, SQLITE3_TEXT);
        $stmt->bindValue(':task_key', $taskKey, SQLITE3_TEXT);
        $stmt->bindValue(':options_json', $optionsJson, SQLITE3_TEXT);
        $stmt->bindValue(':options_version', TaskOptionHistory::VERSION, SQLITE3_INTEGER);
        $stmt->bindValue(':target_paths_json', $pathsJson, SQLITE3_TEXT);
        $stmt->bindValue(':interval_value', max(1, $cadence->intervalValue), SQLITE3_INTEGER);
        $stmt->bindValue(':interval_unit', $cadence->intervalUnit, SQLITE3_TEXT);
        $this->bindCadenceDays($stmt, $cadence);
        $stmt->bindValue(':enabled', $enabled ? 1 : 0, SQLITE3_INTEGER);
        $stmt->bindValue(':next_due_at', $nextDueAt, SQLITE3_TEXT);

        if ($this->sqliteStatementRunner->executeWrite($stmt, 'ScheduleRepository insertUserSchedule') === false) {
            $this->db->exec('ROLLBACK');
            return Result::databaseFailure('Failed to insert user schedule.')->withCategory(LogCategory::forClass(self::class));
        }

        $scheduleId = (int) $this->db->lastInsertRowID();
        $linksResult = $this->replacePresetLinks($scheduleId, Cast::toUniquePositiveIntListFromScalarOrArray($presetIds));
        if ($linksResult->isFailure()) {
            $this->db->exec('ROLLBACK');
            return $linksResult;
        }
        if ($this->db->exec('COMMIT') === false) {
            $this->db->exec('ROLLBACK');
            return Result::databaseFailure('Failed to commit user schedule.')->withCategory(LogCategory::forClass(self::class));
        }
        return Result::successWithInt($scheduleId, 'Created schedule "' . LogText::name($name) . '".', LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Update every editable field of a user schedule. It is scoped to kind = 'user' at the
     * SQL level, so a system row cannot be reshaped through this path. A caller that read the
     * options through {@see \App\Tasks\Execution\SavedTaskOptions::forRun()} passes the version
     * they are in now, and one that passes the options the row holds passes null, so the row
     * keeps the version they were saved in.
     *
     * @param array<string, mixed> $options
     * @param list<string> $targetPaths
     * @param list<int>|int|null $presetIds
     * @return Result<null>
     */
    public function updateUserSchedule(
        int             $id,
        string          $name,
        string          $taskKey,
        array|int|null  $presetIds,
        array           $options,
        array           $targetPaths,
        ScheduleCadence $cadence,
        bool            $enabled,
        string          $nextDueAt,
        ?int            $optionsVersion = null,
    ): Result {
        $name = trim($name);
        $taskKey = trim($taskKey);
        if ($id <= 0 || $name === '' || $taskKey === '') {
            return Result::invalidArgumentFailure('A schedule needs a name and a task.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $optionsJson = RowCast::mapToJson($options);
        $pathsJson = $this->encodeStringList($targetPaths);
        if ($optionsJson === null || $pathsJson === null) {
            return Result::invalidJsonFailure('Could not encode schedule options or target paths for storage.');
        }

        if ($this->db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Failed to begin schedule transaction.')->withCategory(LogCategory::forClass(self::class));
        }

        $stmt = $this->db->prepare(
            "UPDATE schedules SET
                schedule_name = :name,
                task_key = :task_key,
                options_json = :options_json,
                -- A schedule keeps the version it was saved in, which a default it kept is read
                -- from, until it runs another task or the caller read its options as this version
                -- names them. SQLite reads task_key here as the row held it.
                options_version = CASE WHEN task_key = :task_key AND :keeps_version = 1 THEN options_version ELSE :options_version END,
                target_paths_json = :target_paths_json,
                interval_value = :interval_value,
                interval_unit = :interval_unit,
                anchor_time = :anchor_time,
                run_days = :run_days,
                start_date = :start_date,
                enabled = :enabled,
                -- The sentence names the task Tabularr turned the schedule off for, so it goes
                -- with that task as it goes when the schedule is turned on. SQLite reads task_key
                -- here as the row held it before this statement.
                off_reason = CASE WHEN :enabled = 1 OR task_key <> :task_key THEN NULL ELSE off_reason END,
                next_due_at = :next_due_at,
                updated_at = CURRENT_TIMESTAMP
             WHERE id = :id AND kind = 'user'",
        );
        if ($stmt === false) {
            $this->db->exec('ROLLBACK');
            return Result::databaseFailure('Failed to prepare updateUserSchedule.')->withCategory(LogCategory::forClass(self::class));
        }

        $stmt->bindValue(':name', $name, SQLITE3_TEXT);
        $stmt->bindValue(':task_key', $taskKey, SQLITE3_TEXT);
        $stmt->bindValue(':options_json', $optionsJson, SQLITE3_TEXT);
        $stmt->bindValue(':options_version', $optionsVersion ?? TaskOptionHistory::VERSION, SQLITE3_INTEGER);
        $stmt->bindValue(':keeps_version', $optionsVersion === null ? 1 : 0, SQLITE3_INTEGER);
        $stmt->bindValue(':target_paths_json', $pathsJson, SQLITE3_TEXT);
        $stmt->bindValue(':interval_value', max(1, $cadence->intervalValue), SQLITE3_INTEGER);
        $stmt->bindValue(':interval_unit', $cadence->intervalUnit, SQLITE3_TEXT);
        $this->bindCadenceDays($stmt, $cadence);
        $stmt->bindValue(':enabled', $enabled ? 1 : 0, SQLITE3_INTEGER);
        $stmt->bindValue(':next_due_at', $nextDueAt, SQLITE3_TEXT);
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);

        if ($this->sqliteStatementRunner->executeWrite($stmt, 'ScheduleRepository updateUserSchedule') === false) {
            $this->db->exec('ROLLBACK');
            return Result::databaseFailure('Failed to update user schedule.')->withCategory(LogCategory::forClass(self::class));
        }

        $linksResult = $this->replacePresetLinks($id, Cast::toUniquePositiveIntListFromScalarOrArray($presetIds));
        if ($linksResult->isFailure()) {
            $this->db->exec('ROLLBACK');
            return $linksResult;
        }
        if ($this->db->exec('COMMIT') === false) {
            $this->db->exec('ROLLBACK');
            return Result::databaseFailure('Failed to commit user schedule update.')->withCategory(LogCategory::forClass(self::class));
        }
        return Result::success('Updated schedule "' . LogText::name($name) . '".', LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Update the editable fields of a system schedule, which are the cadence, the enabled
     * flag and the recomputed next_due_at. The seed fixes the name, the task and the
     * options.
     *
     * @return Result<null>
     */
    public function updateSystemCadence(int $id, ScheduleCadence $cadence, bool $enabled, string $nextDueAt, ?string $intervalMode = null): Result
    {
        $stmt = $this->db->prepare(
            "UPDATE schedules SET
                interval_value = :interval_value,
                interval_mode = COALESCE(:interval_mode, interval_mode),
                interval_unit = :interval_unit,
                anchor_time = :anchor_time,
                run_days = :run_days,
                start_date = :start_date,
                enabled = :enabled,
                next_due_at = :next_due_at,
                updated_at = CURRENT_TIMESTAMP
             WHERE id = :id AND kind = 'system'",
        );
        if ($stmt === false) {
            return Result::databaseFailure('Failed to prepare updateSystemCadence.')->withCategory(LogCategory::forClass(self::class));
        }

        $stmt->bindValue(':interval_value', max(1, $cadence->intervalValue), SQLITE3_INTEGER);
        $stmt->bindValue(':interval_unit', $cadence->intervalUnit, SQLITE3_TEXT);
        $this->bindCadenceDays($stmt, $cadence);
        $stmt->bindValue(':enabled', $enabled ? 1 : 0, SQLITE3_INTEGER);
        $stmt->bindValue(':next_due_at', $nextDueAt, SQLITE3_TEXT);
        $this->bindNullableText($stmt, ':interval_mode', $intervalMode);
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);

        if ($this->sqliteStatementRunner->executeWrite($stmt, 'ScheduleRepository updateSystemCadence') === false) {
            return Result::databaseFailure('Failed to update system schedule.')->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('System schedule updated.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<null> */
    public function turnOffWithReason(int $id, string $reason): Result
    {
        $stmt = $this->db->prepare('UPDATE schedules SET enabled = 0, off_reason = :reason, updated_at = CURRENT_TIMESTAMP WHERE id = :id');
        if ($stmt === false) {
            return Result::databaseFailure('Failed to prepare turnOffWithReason.')->withCategory(LogCategory::forClass(self::class));
        }
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
        $stmt->bindValue(':reason', $reason, SQLITE3_TEXT);
        if ($this->sqliteStatementRunner->executeWrite($stmt, 'ScheduleRepository turnOffWithReason') === false) {
            return Result::databaseFailure('Failed to turn off schedule ' . $id . '.')->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Schedule turned off.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<null> */
    public function setEnabled(int $id, bool $enabled): Result
    {
        $stmt = $this->db->prepare('UPDATE schedules SET enabled = :enabled, off_reason = CASE WHEN :enabled = 1 THEN NULL ELSE off_reason END, updated_at = CURRENT_TIMESTAMP WHERE id = :id');
        if ($stmt === false) {
            return Result::databaseFailure('Failed to prepare setEnabled.')->withCategory(LogCategory::forClass(self::class));
        }
        $stmt->bindValue(':enabled', $enabled ? 1 : 0, SQLITE3_INTEGER);
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);

        if ($this->sqliteStatementRunner->executeWrite($stmt, 'ScheduleRepository setEnabled') === false) {
            return Result::databaseFailure('Failed to toggle schedule.')->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Schedule enabled state updated.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Record that a schedule fired. It stamps last_run_at and last_job_id and advances
     * next_due_at in one atomic write.
     *
     * @return Result<null>
     */
    public function markFired(int $id, string $nextDueAt, int $jobId, ?ScheduleCadence $cadence = null): Result
    {
        $stmt = $this->db->prepare(
            'UPDATE schedules SET
                last_run_at = :last_run_at,
                last_job_id = :last_job_id,
                next_due_at = :next_due_at,
                interval_value = COALESCE(:interval_value, interval_value),
                interval_unit = COALESCE(:interval_unit, interval_unit),
                updated_at = CURRENT_TIMESTAMP
             WHERE id = :id',
        );
        if ($stmt === false) {
            return Result::databaseFailure('Failed to prepare markFired.')->withCategory(LogCategory::forClass(self::class));
        }
        $stmt->bindValue(':last_run_at', DbClock::now(), SQLITE3_TEXT);
        $stmt->bindValue(':last_job_id', $jobId, SQLITE3_INTEGER);
        $stmt->bindValue(':next_due_at', $nextDueAt, SQLITE3_TEXT);
        $stmt->bindValue(':interval_value', $cadence?->intervalValue, $cadence === null ? SQLITE3_NULL : SQLITE3_INTEGER);
        $this->bindNullableText($stmt, ':interval_unit', $cadence?->intervalUnit);
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);

        if ($this->sqliteStatementRunner->executeWrite($stmt, 'ScheduleRepository markFired') === false) {
            return Result::databaseFailure('Failed to mark schedule fired.')->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Schedule marked fired.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Advance next_due_at without stamping a run. It is used when a due tick is skipped
     * because the schedule's previous job is still active, so a wedged job never causes a
     * storm of launches when it finishes.
     *
     * @return Result<null>
     */
    public function advanceNextDue(int $id, string $nextDueAt, ?ScheduleCadence $cadence = null): Result
    {
        $stmt = $this->db->prepare('UPDATE schedules SET next_due_at = :next_due_at,
                interval_value = COALESCE(:interval_value, interval_value),
                interval_unit = COALESCE(:interval_unit, interval_unit), updated_at = CURRENT_TIMESTAMP WHERE id = :id');
        if ($stmt === false) {
            return Result::databaseFailure('Failed to prepare advanceNextDue.')->withCategory(LogCategory::forClass(self::class));
        }
        $stmt->bindValue(':next_due_at', $nextDueAt, SQLITE3_TEXT);
        $stmt->bindValue(':interval_value', $cadence?->intervalValue, $cadence === null ? SQLITE3_NULL : SQLITE3_INTEGER);
        $this->bindNullableText($stmt, ':interval_unit', $cadence?->intervalUnit);
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);

        if ($this->sqliteStatementRunner->executeWrite($stmt, 'ScheduleRepository advanceNextDue') === false) {
            return Result::databaseFailure('Failed to advance next due.')->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Next due advanced.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Claim one occurrence of a schedule by moving next_due_at on from the value the caller
     * read, before anything is launched for it.
     *
     * The comparison is in the statement, so of two runners that read the same due time
     * only one moves the row. The other gets false and fires nothing.
     *
     * @return Result<bool> True when this call claimed the occurrence.
     */
    public function claimOccurrence(int $id, string $dueAt, string $nextDueAt): Result
    {
        $stmt = $this->db->prepare(
            'UPDATE schedules SET next_due_at = :next_due_at, updated_at = CURRENT_TIMESTAMP
             WHERE id = :id AND next_due_at = :due_at',
        );
        if ($stmt === false) {
            return Result::databaseFailure('Failed to prepare claimOccurrence.')->withCategory(LogCategory::forClass(self::class));
        }
        $stmt->bindValue(':next_due_at', $nextDueAt, SQLITE3_TEXT);
        $stmt->bindValue(':due_at', $dueAt, SQLITE3_TEXT);
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);

        if ($this->sqliteStatementRunner->executeWrite($stmt, 'ScheduleRepository claimOccurrence') === false) {
            return Result::databaseFailure('Failed to claim the schedule occurrence.')->withCategory(LogCategory::forClass(self::class));
        }

        /** @var Result<bool> $result */
        $result = Result::successWithBool(
            $this->db->changes() > 0,
            'Schedule occurrence claimed.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));

        return $result;
    }

    /**
     * Move next_due_at earlier, and only earlier.
     *
     * The comparison is in the statement rather than around it, so the row can never be
     * pushed further out by this path however it is called, and a concurrent tick that fires
     * the schedule between a read and a write cannot be undone by a stale value. The column
     * holds {@see DbClock::FORMAT}, which sorts as text in the same order as it does in time,
     * so `>` on the string is the comparison it looks like. An empty due time, which the schema
     * step that moved the seeded schedules to their calendar days leaves for the seeder to work
     * out, counts as later than any time, so an upgrade that also left free space still brings
     * Optimize Databases forward.
     *
     * Nothing here enables a disabled schedule or stamps a run. It changes when the next tick
     * is due and nothing else.
     *
     * @return Result<bool> True when the row moved, false when it was already due sooner.
     */
    public function bringNextDueForward(int $id, string $nextDueAt): Result
    {
        $stmt = $this->db->prepare(
            "UPDATE schedules SET next_due_at = :next_due_at, updated_at = CURRENT_TIMESTAMP
             WHERE id = :id AND (next_due_at > :next_due_at OR next_due_at = '')",
        );
        if ($stmt === false) {
            return Result::databaseFailure('Failed to prepare bringNextDueForward.')->withCategory(LogCategory::forClass(self::class));
        }
        $stmt->bindValue(':next_due_at', $nextDueAt, SQLITE3_TEXT);
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);

        if ($this->sqliteStatementRunner->executeWrite($stmt, 'ScheduleRepository bringNextDueForward') === false) {
            return Result::databaseFailure('Failed to bring the next due time forward.')->withCategory(LogCategory::forClass(self::class));
        }

        /** @var Result<bool> $result */
        $result = Result::successWithBool(
            $this->db->changes() > 0,
            'Next due brought forward.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));

        return $result;
    }

    /**
     * Delete a schedule. It is scoped to kind = 'user' at the SQL level, so a system
     * schedule can never be deleted through this path.
     *
     * @return Result<null>
     */
    public function delete(int $id): Result
    {
        $stmt = $this->db->prepare("DELETE FROM schedules WHERE id = :id AND kind = 'user'");
        if ($stmt === false) {
            return Result::databaseFailure('Failed to prepare delete.')->withCategory(LogCategory::forClass(self::class));
        }
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);

        if ($this->sqliteStatementRunner->executeWrite($stmt, 'ScheduleRepository delete') === false) {
            return Result::databaseFailure('Failed to delete schedule.')->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Schedule deleted.', LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param array<string, array{0: mixed, 1: int}> $bindings
     * @return Result<list<Schedule>>
     */
    private function listWhere(string $whereClause, array $bindings, string $context): Result
    {
        $sql = trim('SELECT * FROM schedules ' . $whereClause) . ' ORDER BY kind ASC, schedule_name COLLATE NOCASE ASC';
        /* sql-identifier: every caller's WHERE clause is a literal on this class, with its values bound */
        $fetchResult = $this->sqliteStatementRunner->fetchAll($sql, $bindings, $context, LogCategory::forClass(self::class));
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $schedules = [];
        foreach ($fetchResult->getValue() as $row) {
            $presetIdsResult = $this->loadPresetIds(RowCast::int($row['id'] ?? null));
            if ($presetIdsResult->isFailure()) {
                return $presetIdsResult;
            }
            $row['preset_ids'] = $presetIdsResult->getValue();
            $decoded = Schedule::fromRow($row)->log($this->resultHandler, __METHOD__);
            if ($decoded->isFailure()) {
                return $decoded;
            }
            $schedules[] = $decoded->getValue();
        }

        /** @var Result<list<Schedule>> $result */
        $result = Result::successWithArray($schedules, $context . ' loaded.', LogLevel::Debug);
        return $result;
    }

    /** @param list<string> $paths */
    private function encodeStringList(array $paths): ?string
    {
        $clean = array_values(array_filter(array_map('trim', $paths), static fn(string $p): bool => $p !== ''));
        return Json::encodeStored($clean);
    }

    /** @return Result<list<int>> */
    private function loadPresetIds(int $scheduleId): Result
    {
        $result = $this->sqliteStatementRunner->fetchAll(
            'SELECT preset_id FROM schedule_task_presets WHERE schedule_id = :schedule_id ORDER BY position ASC',
            [':schedule_id' => [$scheduleId, SQLITE3_INTEGER]],
            'loadPresetIds',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }

        $ids = [];
        foreach ($result->getValue() as $row) {
            $ids[] = RowCast::int($row['preset_id'] ?? null);
        }
        /** @var Result<list<int>> $success */
        $success = Result::successWithArray($ids, 'Preset links loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        return $success;
    }

    /**
     * @param list<int> $presetIds
     * @return Result<null>
     */
    private function replacePresetLinks(int $scheduleId, array $presetIds): Result
    {
        $normalizedIds = Cast::toUniquePositiveIntList($presetIds);
        $delete = $this->db->prepare('DELETE FROM schedule_task_presets WHERE schedule_id = :schedule_id');
        if ($delete === false) {
            return Result::databaseFailure('Failed to prepare preset link deletion.')->withCategory(LogCategory::forClass(self::class));
        }
        $delete->bindValue(':schedule_id', $scheduleId, SQLITE3_INTEGER);
        if ($this->sqliteStatementRunner->executeWrite($delete, 'ScheduleRepository replacePresetLinks delete') === false) {
            return Result::databaseFailure('Failed to clear preset links.')->withCategory(LogCategory::forClass(self::class));
        }

        $insert = $this->db->prepare(
            'INSERT INTO schedule_task_presets (schedule_id, position, preset_id) VALUES (:schedule_id, :position, :preset_id)',
        );
        if ($insert === false) {
            return Result::databaseFailure('Failed to prepare preset link insertion.')->withCategory(LogCategory::forClass(self::class));
        }
        foreach (array_values($normalizedIds) as $position => $presetId) {
            $insert->bindValue(':schedule_id', $scheduleId, SQLITE3_INTEGER);
            $insert->bindValue(':position', $position, SQLITE3_INTEGER);
            $insert->bindValue(':preset_id', $presetId, SQLITE3_INTEGER);
            if ($this->sqliteStatementRunner->executeWrite($insert, 'ScheduleRepository replacePresetLinks insert') === false) {
                return Result::databaseFailure('Failed to insert preset link.')->withCategory(LogCategory::forClass(self::class));
            }
            $insert->clear();
        }
        return Result::success('Preset links replaced.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** Binds a cadence's time of day, run days, and start date, each in its canonical form. */
    private function bindCadenceDays(SqliteStatement $stmt, ScheduleCadence $cadence): void
    {
        $this->bindNullableText($stmt, ':anchor_time', $cadence->anchorTime);
        $this->bindNullableText($stmt, ':run_days', ScheduleCadence::normalizeRunDays($cadence->intervalUnit, $cadence->runDays));
        $this->bindNullableText($stmt, ':start_date', ScheduleCadence::isCalendarUnit($cadence->intervalUnit) ? null : ScheduleCadence::normalizeStartDate($cadence->startDate));
    }

    /**
     * Gives a schedule the start date its days are counted from, when it has none yet. It is a
     * no-op for a row that already has one, so a second runner's pass changes nothing.
     *
     * @return Result<bool> True when the row took the date.
     */
    public function pinStartDate(int $id, string $startDate): Result
    {
        $stmt = $this->db->prepare('UPDATE schedules SET start_date = :start_date, updated_at = CURRENT_TIMESTAMP WHERE id = :id AND start_date IS NULL');
        if ($stmt === false) {
            return Result::databaseFailure('Failed to prepare pinStartDate.')->withCategory(LogCategory::forClass(self::class));
        }
        $stmt->bindValue(':start_date', $startDate, SQLITE3_TEXT);
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
        if ($this->sqliteStatementRunner->executeWrite($stmt, 'ScheduleRepository pinStartDate') === false) {
            return Result::databaseFailure('Failed to give the schedule its start date.')->withCategory(LogCategory::forClass(self::class));
        }

        /** @var Result<bool> $result */
        $result = Result::successWithBool($this->db->changes() > 0, 'Start date pinned.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));

        return $result;
    }

    private function bindNullableText(SqliteStatement $stmt, string $param, ?string $value): void
    {
        if ($value === null || $value === '') {
            $stmt->bindValue($param, null, SQLITE3_NULL);
            return;
        }
        $stmt->bindValue($param, $value, SQLITE3_TEXT);
    }
}
