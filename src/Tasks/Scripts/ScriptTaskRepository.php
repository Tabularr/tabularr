<?php

declare(strict_types=1);

namespace App\Tasks\Scripts;

use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;

/**
 * SQL owner for `script_tasks`, one row per file the tasks folder has held.
 *
 * A row is user configuration, because switching a script on is the user's act. A probe's
 * answer moves the row's state by {@see ScriptTaskState::afterProbe()}, and a file that left
 * the folder becomes Missing while its row keeps the label and the state it had. Every write
 * bumps {@see CacheNamespace::SCRIPT_TASKS}, which {@see ScriptTaskCatalog} reads through.
 * {@see ScriptTaskSwitch} makes every write that can move a row out of On.
 */
class ScriptTaskRepository
{
    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $runner;
    private readonly SqliteTransactionRunner $transactions;

    public function __construct(
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        LoggerInterface $logger,
        private readonly VersionedCache $cache,
        private readonly ResultHandler $resultHandler,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->runner = $sqliteRunnerFactory->createStatementRunner($this->db, $logger, SqliteRetryPolicy::defaultWrite());
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner($this->db, $logger);
    }

    /**
     * Every row, by file name.
     *
     * @return Result<list<ScriptTask>>
     */
    public function all(): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT * FROM script_tasks ORDER BY file_name, id',
            [],
            'all',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        /** @var Result<list<ScriptTask>> $result */
        $result = Result::successWithArray(array_map(ScriptTask::fromRow(...), $rows->getValue()), 'Script tasks read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /** @return Result<ScriptTask|null> */
    public function find(string $fileName): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT * FROM script_tasks WHERE file_name = :file_name',
            [':file_name' => [$fileName, SQLITE3_TEXT]],
            'find',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue();

        return Result::successWithNullableObject(
            $found === null ? null : ScriptTask::fromRow($found),
            ScriptTask::class,
            'Script task read.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Stores a probe's answer for its file and answers the move it made. A Missing row's answer
     * moves it from the state it had before its file left.
     *
     * @return Result<ScriptTaskStateMove>
     */
    public function recordProbe(ScriptTaskProbeAnswer $answer): Result
    {
        $definitionJson = null;
        if ($answer->declaration !== null) {
            $definitionJson = Json::encodeValue($answer->declaration->toArray(), ScriptTaskProbeAnswer::JSON_FLAGS);
            if ($definitionJson === null) {
                return Result::invalidArgumentFailure('The declaration of ' . LogText::name($answer->fileName) . ' cannot be stored as JSON.', LogLevel::Error)
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }

        $error = '';
        $state = null;
        $before = null;
        $recorded = $this->transactions->runImmediate(function () use ($answer, $definitionJson, &$error, &$state, &$before): bool {
            $existing = $this->find($answer->fileName);
            if ($existing->isFailure()) {
                $error = $existing->getMessage();
                return false;
            }
            $row = $existing->getValue();
            $before = $row?->state;
            $current = $row?->state === ScriptTaskState::Missing ? $row->stateBeforeMissing : $row?->state;
            $state = ScriptTaskState::afterProbe($current, $row?->approvedSha256, $answer->sha256, $answer->isAccepted());
            $written = $row === null
                ? $this->insertProbe($answer, $definitionJson, $state)
                : $this->updateProbe($row, $answer, $definitionJson, $state);
            if ($written->isFailure()) {
                $error = $written->getMessage();
                return false;
            }

            return true;
        }, 'ScriptTaskRepository recordProbe');
        if ($recorded !== true || !$state instanceof ScriptTaskState) {
            return Result::databaseFailure('Could not record the check of ' . LogText::name($answer->fileName) . ': ' . $error)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $this->bump();

        /** @var Result<ScriptTaskStateMove> $result */
        $result = Result::successWithObject(
            new ScriptTaskStateMove($answer->fileName, $before instanceof ScriptTaskState ? $before : null, $state),
            'Recorded the check of ' . LogText::name($answer->fileName) . ' as ' . $state->value . '.',
            LogLevel::Info,
        )->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * Marks every row whose file is not among $present as Missing, keeping the state it had,
     * and answers each move.
     *
     * @param list<string> $present The names the folder holds now.
     * @return Result<list<ScriptTaskStateMove>>
     */
    public function markMissing(array $present): Result
    {
        $rows = $this->all();
        if ($rows->isFailure()) {
            return $rows;
        }

        $moves = [];
        foreach ($rows->getValue() as $row) {
            if ($row->state === ScriptTaskState::Missing || in_array($row->fileName, $present, true)) {
                continue;
            }
            $updated = $this->runner->execute(
                'UPDATE script_tasks SET state_before_missing = state, state = :state, state_changed_at = :now WHERE id = :id',
                [
                    ':state' => [ScriptTaskState::Missing->value, SQLITE3_TEXT],
                    ':now'   => [DbClock::now(), SQLITE3_TEXT],
                    ':id'    => [$row->id, SQLITE3_INTEGER],
                ],
                'markMissing',
                LogCategory::forClass(self::class),
            );
            if ($updated->isFailure()) {
                return $updated;
            }
            $moves[] = new ScriptTaskStateMove($row->fileName, $row->state, ScriptTaskState::Missing);
        }
        if ($moves !== []) {
            $this->bump();
        }

        return Result::successWithArray($moves, count($moves) . ' script task files are missing.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Gives a Missing row back the state it had when its file left, when the file returned with
     * the fingerprint its latest check answered. The approval belongs to that fingerprint, so
     * an On row stays On. A row from before the column existed returns as New.
     *
     * @return Result<null>
     */
    public function markReturned(string $fileName, string $sha256): Result
    {
        $updated = $this->runner->execute(
            'UPDATE script_tasks
                SET state = COALESCE(state_before_missing, :new), state_before_missing = NULL, state_changed_at = :now
              WHERE file_name = :file_name AND state = :missing AND probe_sha256 = :sha256',
            [
                ':new'       => [ScriptTaskState::New->value, SQLITE3_TEXT],
                ':missing'   => [ScriptTaskState::Missing->value, SQLITE3_TEXT],
                ':now'       => [DbClock::now(), SQLITE3_TEXT],
                ':file_name' => [$fileName, SQLITE3_TEXT],
                ':sha256'    => [$sha256, SQLITE3_TEXT],
            ],
            'markReturned',
            LogCategory::forClass(self::class),
        );

        return $this->afterStateWrite($updated, $fileName . ' is back in the folder.', $fileName . ' is not missing with this fingerprint.');
    }

    /**
     * Moves an On script to Failed with $reason as its check's error, for a script the registry
     * leaves out because a built-in task holds its key or name.
     *
     * @return Result<null>
     */
    public function markFailed(string $fileName, string $reason): Result
    {
        $updated = $this->runner->execute(
            'UPDATE script_tasks SET state = :failed, probe_error = :reason, state_changed_at = :now
              WHERE file_name = :file_name AND state = :on',
            [
                ':failed'    => [ScriptTaskState::Failed->value, SQLITE3_TEXT],
                ':on'        => [ScriptTaskState::On->value, SQLITE3_TEXT],
                ':reason'    => [$reason, SQLITE3_TEXT],
                ':now'       => [DbClock::now(), SQLITE3_TEXT],
                ':file_name' => [$fileName, SQLITE3_TEXT],
            ],
            'markFailed',
            LogCategory::forClass(self::class),
        );

        return $this->afterStateWrite($updated, $fileName . ' failed: ' . $reason, $fileName . ' is not on.');
    }

    /**
     * Switches a script on, approving the latest probe's declaration and fingerprint together,
     * so the definition the registry serves describes the code that runs. Only a row whose
     * latest probe accepted the file, with the fingerprint the user was shown, is switched on.
     *
     * @return Result<null>
     */
    public function switchOn(string $fileName, string $sha256): Result
    {
        $now = DbClock::now();
        $updated = $this->runner->execute(
            'UPDATE script_tasks
                SET state = :on, approved_sha256 = probe_sha256, approved_definition_json = probe_definition_json,
                    approved_at = :now, state_changed_at = CASE WHEN state = :on THEN state_changed_at ELSE :now END
              WHERE file_name = :file_name AND probe_error IS NULL AND probe_sha256 = :sha256
                AND probe_definition_json IS NOT NULL AND state IN (:new, :off, :changed, :on)',
            [
                ':on'        => [ScriptTaskState::On->value, SQLITE3_TEXT],
                ':new'       => [ScriptTaskState::New->value, SQLITE3_TEXT],
                ':off'       => [ScriptTaskState::Off->value, SQLITE3_TEXT],
                ':changed'   => [ScriptTaskState::Changed->value, SQLITE3_TEXT],
                ':now'       => [$now, SQLITE3_TEXT],
                ':file_name' => [$fileName, SQLITE3_TEXT],
                ':sha256'    => [$sha256, SQLITE3_TEXT],
            ],
            'switchOn',
            LogCategory::forClass(self::class),
        );

        return $this->afterStateWrite($updated, $fileName . ' is switched on.', $fileName . ' cannot be switched on, because its latest check did not accept this version of it.');
    }

    /**
     * Switches a script off at the user's request.
     *
     * @return Result<null>
     */
    public function switchOff(string $fileName): Result
    {
        return $this->moveState($fileName, ScriptTaskState::On, ScriptTaskState::Off, 'switchOff', $fileName . ' is switched off.');
    }

    /**
     * Switches an On script off as Changed, because its file no longer matches the approved
     * fingerprint.
     *
     * @return Result<null>
     */
    public function markChanged(string $fileName): Result
    {
        return $this->moveState($fileName, ScriptTaskState::On, ScriptTaskState::Changed, 'markChanged', $fileName . ' changed on disk and is switched off.');
    }

    /**
     * Deletes the row of a file that left the folder. Only a Missing row is removed, so a file
     * the folder still holds keeps its record.
     *
     * @return Result<null>
     */
    public function remove(string $fileName): Result
    {
        $deleted = $this->runner->execute(
            'DELETE FROM script_tasks WHERE file_name = :file_name AND state = :missing',
            [
                ':file_name' => [$fileName, SQLITE3_TEXT],
                ':missing'   => [ScriptTaskState::Missing->value, SQLITE3_TEXT],
            ],
            'remove',
            LogCategory::forClass(self::class),
        );

        return $this->afterStateWrite($deleted, $fileName . ' is removed.', $fileName . ' is not missing, so its record stays.');
    }

    /** @return Result<null> */
    private function moveState(string $fileName, ScriptTaskState $from, ScriptTaskState $to, string $operation, string $message): Result
    {
        $updated = $this->runner->execute(
            'UPDATE script_tasks SET state = :to, state_changed_at = :now WHERE file_name = :file_name AND state = :from',
            [
                ':to'        => [$to->value, SQLITE3_TEXT],
                ':from'      => [$from->value, SQLITE3_TEXT],
                ':now'       => [DbClock::now(), SQLITE3_TEXT],
                ':file_name' => [$fileName, SQLITE3_TEXT],
            ],
            $operation,
            LogCategory::forClass(self::class),
        );

        return $this->afterStateWrite($updated, $message, $fileName . ' is not ' . $from->value . '.');
    }

    /**
     * A success that bumps the cache when the write moved its row, or a no-op that says why
     * the row did not move.
     *
     * @param Result<int> $updated
     * @return Result<null>
     */
    private function afterStateWrite(Result $updated, string $moved, string $unmoved): Result
    {
        if ($updated->isFailure()) {
            return $updated;
        }
        if ($updated->getValue() < 1) {
            return Result::noOp($unmoved, LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
        }
        $this->bump();

        return Result::success($moved, LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
    }

    /** Tells every worker the rows changed. A failed bump is logged and never fails the write. */
    private function bump(): void
    {
        $this->cache->bump(CacheNamespace::SCRIPT_TASKS)->log($this->resultHandler, __METHOD__);
    }

    /** @return Result<int> */
    private function insertProbe(ScriptTaskProbeAnswer $answer, ?string $definitionJson, ScriptTaskState $state): Result
    {
        $now = DbClock::now();

        return $this->runner->execute(
            'INSERT INTO script_tasks
                (file_name, task_key, state, probe_sha256, probe_definition_json, probe_error, probed_at, state_changed_at, created_at)
             VALUES (:file_name, :task_key, :state, :probe_sha256, :probe_definition_json, :probe_error, :now, :now, :now)',
            [
                ':file_name'             => [$answer->fileName, SQLITE3_TEXT],
                ':task_key'              => self::nullableText($answer->declaration?->task->key),
                ':state'                 => [$state->value, SQLITE3_TEXT],
                ':probe_sha256'          => self::nullableText($answer->sha256),
                ':probe_definition_json' => self::nullableText($definitionJson),
                ':probe_error'           => self::nullableText($answer->error),
                ':now'                   => [$now, SQLITE3_TEXT],
            ],
            'recordProbe insert',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Rewrites the probe columns. A refused answer keeps the row's task key, so the history
     * still names the task the file declared before.
     *
     * @return Result<int>
     */
    private function updateProbe(ScriptTask $row, ScriptTaskProbeAnswer $answer, ?string $definitionJson, ScriptTaskState $state): Result
    {
        $now = DbClock::now();

        return $this->runner->execute(
            'UPDATE script_tasks
                SET task_key = :task_key, state = :state, probe_sha256 = :probe_sha256,
                    probe_definition_json = :probe_definition_json, probe_error = :probe_error, probed_at = :now,
                    state_before_missing = NULL, state_changed_at = CASE WHEN state = :state THEN state_changed_at ELSE :now END
              WHERE id = :id',
            [
                ':task_key'              => self::nullableText($answer->declaration?->task->key ?? $row->taskKey),
                ':state'                 => [$state->value, SQLITE3_TEXT],
                ':probe_sha256'          => self::nullableText($answer->sha256),
                ':probe_definition_json' => self::nullableText($definitionJson),
                ':probe_error'           => self::nullableText($answer->error),
                ':now'                   => [$now, SQLITE3_TEXT],
                ':id'                    => [$row->id, SQLITE3_INTEGER],
            ],
            'recordProbe update',
            LogCategory::forClass(self::class),
        );
    }

    /** @return array{0: string|null, 1: int} */
    private static function nullableText(?string $value): array
    {
        return $value === null ? [null, SQLITE3_NULL] : [$value, SQLITE3_TEXT];
    }
}
