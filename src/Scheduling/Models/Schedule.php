<?php

declare(strict_types=1);

namespace App\Scheduling\Models;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Core\Utils\StoredJsonProblem;
use App\Tasks\Naming\GeneratedName;

/**
 * Typed model for a row in the `schedules` table, which is a recurring, self-running
 * trigger for a task.
 *
 * A 'system' schedule is seeded by code, keyed on systemKey, and only its cadence and
 * enabled state are user-editable. A 'user' schedule runs zero or more ordered task
 * presets, or the task defaults when presetIds is empty, and supports create, read, update
 * and delete.
 *
 * The scheduler never executes work from this row directly. It fires the row's task through
 * the normal task engine, TaskHandler::launch. lastJobId links the schedule to the most
 * recent job it launched, so the job rows are its run history.
 */
final readonly class Schedule
{
    public const string KIND_SYSTEM = 'system';
    public const string KIND_USER = 'user';
    public const string MODE_FIXED = 'fixed';
    public const string MODE_AUTOMATIC = 'automatic';

    public function __construct(
        public int     $id,
        public string  $scheduleName,
        public string  $kind,
        public ?string $systemKey,
        public string  $taskKey,
        /** @var list<int> */
        public array   $presetIds,
        /** @var array<string, mixed> */
        public array   $options,
        /** @var list<string> */
        public array   $targetPaths,
        public int     $intervalValue,
        public string  $intervalUnit,
        public ?string $anchorTime,
        public bool    $enabled,
        public string  $nextDueAt,
        public ?string $lastRunAt,
        public ?int    $lastJobId,
        public string  $createdAt,
        public string  $updatedAt,
        public string  $intervalMode = self::MODE_FIXED,
        /** The weekdays of a weekly schedule or the day of a monthly one, see {@see ScheduleCadence::$runDays}. */
        public ?string $runDays = null,
        /** The local date a days schedule counts from, as YYYY-MM-DD. */
        public ?string $startDate = null,
        /** Why Tabularr turned the schedule off, which its row shows until a person turns it on, or null. */
        public ?string $offReason = null,
        /** The name Tabularr made from the task's label, or null for a name a person gave. */
        public ?GeneratedName $generatedName = null,
        /**
         * The version of the options {@see $options} was saved in, or null for a query that does
         * not read it. See {@see \App\Tasks\Execution\TaskOptionHistory}.
         */
        public ?int $optionsVersion = null,
    ) {
        $this->presetId = $presetIds[0] ?? null;
    }

    /** A read alias for a caller compiled against schema v26. */
    public readonly ?int $presetId;

    /**
     * @param array<string, mixed> $row raw SQLite ASSOC row
     * @return Result<self>
     */
    public static function fromRow(array $row): Result
    {
        $problems = [];
        $options = RowCast::jsonToMap($row['options_json'] ?? null, $problem);
        if ($problem !== null) {
            $problems[] = StoredJsonProblem::row('schedules', 'options_json', RowCast::int($row['id'] ?? null), $problem, 'no options');
        }
        $targetPaths = self::decodeStringList($row['target_paths_json'] ?? null, $problem);
        if ($problem !== null) {
            $problems[] = StoredJsonProblem::row('schedules', 'target_paths_json', RowCast::int($row['id'] ?? null), $problem, 'no target paths');
        }

        $model = new self(
            id           : RowCast::int($row['id'] ?? null),
            scheduleName : RowCast::string($row['schedule_name'] ?? null),
            kind         : RowCast::string($row['kind'] ?? null),
            systemKey    : RowCast::nullableString($row['system_key'] ?? null),
            taskKey       : RowCast::string($row['task_key'] ?? null),
            presetIds    : Cast::toPositiveIntList($row['preset_ids'] ?? null, digitsOnly: true),
            options      : $options,
            targetPaths  : $targetPaths,
            intervalValue: RowCast::int($row['interval_value'] ?? null),
            intervalUnit : RowCast::string($row['interval_unit'] ?? null),
            anchorTime   : RowCast::nullableString($row['anchor_time'] ?? null),
            enabled      : RowCast::bool($row['enabled'] ?? null),
            nextDueAt    : RowCast::string($row['next_due_at'] ?? null),
            lastRunAt    : RowCast::nullableString($row['last_run_at'] ?? null),
            lastJobId    : RowCast::nullableInt($row['last_job_id'] ?? null),
            createdAt    : RowCast::string($row['created_at'] ?? null),
            updatedAt    : RowCast::string($row['updated_at'] ?? null),
            intervalMode : RowCast::string($row['interval_mode'] ?? self::MODE_FIXED),
            runDays      : RowCast::nullableString($row['run_days'] ?? null),
            startDate    : RowCast::nullableString($row['start_date'] ?? null),
            offReason    : RowCast::nullableString($row['off_reason'] ?? null),
            generatedName: GeneratedName::fromStored($row['name_kind'] ?? null, $row['name_prefix'] ?? null, $row['name_suffix'] ?? null),
            optionsVersion: array_key_exists('options_version', $row) ? RowCast::int($row['options_version']) : null,
        );
        return Result::successWithObject($model, implode(' ', $problems), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }

    public function isSystem(): bool
    {
        return $this->kind === self::KIND_SYSTEM;
    }

    /** Whether AutomaticScheduleInterval sets this schedule's day count. */
    public function isAutomatic(): bool
    {
        return $this->intervalMode === self::MODE_AUTOMATIC;
    }

    /** The cadence value object carrying this schedule's next-occurrence math. */
    public function cadence(): ScheduleCadence
    {
        return new ScheduleCadence($this->intervalValue, $this->intervalUnit, $this->anchorTime, $this->runDays, $this->startDate);
    }

    /**
     * The cadence an Automatic interval of $days gives this schedule: every $days days at its
     * time, counted from its start date, so a new day count never moves the day it counts from.
     */
    public function automaticCadence(int $days): ScheduleCadence
    {
        return $this->cadence()->withDayCount($days);
    }

    /**
     * Whether it already runs at this cadence and mode. An Automatic schedule's day count is
     * derived here, so only its anchor and start date count. A start date the other cadence does
     * not name is not a difference, because a file written before start dates names none.
     */
    public function runsAt(ScheduleCadence $cadence, string $mode): bool
    {
        $ownStart = ScheduleCadence::normalizeStartDate($this->startDate);
        $otherStart = ScheduleCadence::normalizeStartDate($cadence->startDate);

        return $this->intervalMode === $mode
            && ScheduleCadence::normalizeAnchorTime($this->anchorTime) === ScheduleCadence::normalizeAnchorTime($cadence->anchorTime)
            && ($otherStart === null || $ownStart === $otherStart)
            && ($mode === self::MODE_AUTOMATIC
                || ($this->intervalValue === $cadence->intervalValue
                    && $this->intervalUnit === $cadence->intervalUnit
                    && ScheduleCadence::normalizeRunDays($this->intervalUnit, $this->runDays) === ScheduleCadence::normalizeRunDays($cadence->intervalUnit, $cadence->runDays)));
    }

    /**
     * Decode a JSON TEXT column holding a list of strings, dropping any non-string or empty
     * entry.
     *
     * @return list<string>
     */
    private static function decodeStringList(mixed $value, ?string &$problem): array
    {
        $problem = null;
        if (!is_string($value) || trim($value) === '') {
            return [];
        }
        $decoded = Json::decodeStored($value, $jsonError);
        if ($jsonError !== null || !is_array($decoded)) {
            $problem = $jsonError ?? 'Expected an array or object.';
        }
        if (!is_array($decoded)) {
            return [];
        }
        return Cast::toTrimmedNonEmptyStringList($decoded);
    }

}
