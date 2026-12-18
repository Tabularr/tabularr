<?php

declare(strict_types=1);

namespace App\Scheduling;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Library\ValueObjects\ScanGates;
use App\Scheduling\Models\Schedule;
use App\Scheduling\Models\ScheduleCadence;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Naming\GeneratedName;
use App\Tasks\System\BackUpDatabaseSystemTask;
use App\Tasks\System\DatabaseOptimizeSystemTask;
use App\Tasks\System\FileCleanupSystemTask;
use App\Tasks\System\PruneHistoryAndLogsSystemTask;
use App\Tasks\System\ReadDetailedMediaInfoSystemTask;
use App\Tasks\System\RecentChangesSyncSystemTask;
use App\Tasks\System\SyncTitleTagsSystemTask;
use App\Tasks\System\UpdateCheckSystemTask;

/**
 * Idempotently ensures the built-in system schedules exist.
 *
 * Each definition is keyed on a stable `system_key`, and an insert happens only when that
 * key is absent. A row that already exists is never overwritten, so a user's edited cadence
 * and enabled state survive re-seeding. It is called at scheduler startup and as a backstop
 * when the Schedules settings page loads.
 *
 * The three scan schedules target distinct scan-family tasks, so the task log shows whether
 * discovery, ordinary refresh or explicit deep reconciliation ran.
 *
 * Routine housekeeping is deliberately grouped rather than split per chore, so a new small
 * cleanup becomes a step inside an existing task rather than another schedule to manage.
 * There are two such rows, split by what they can damage rather than by what they do.
 * 'maintenance' runs PruneHistoryAndLogsSystemTask and prunes database rows and rotated log
 * archives. 'file-cleanup' runs FileCleanupSystemTask and deletes files. Keeping them apart
 * lets a user run the filesystem half on a different cadence, or not at all, without giving
 * up job-history pruning.
 *
 * VACUUM is not one of those steps. It exclusive-locks the whole database file, so it is a
 * weekly schedule of its own, `database-optimize`, and is never chained off adding or
 * removing a library, a scan, a purge or a large ingest. Those are the moments the lock
 * would hurt most, and it is the Plex pattern this install refuses.
 *
 * {@see DatabaseOptimizeExpediter} is not an exception to that. After an upgrade that
 * rebuilt a table it moves this row's `next_due_at` to the row's own next anchor slot, so
 * the lock still lands in the quiet window the schedule was given rather than on the boot.
 *
 * A weekly or monthly seeded schedule names its own day, and the every-3-days backup counts
 * from {@see BACKUP_START_DATE}, so every install runs them on the same days whatever day it
 * was installed on. None is seeded Automatic, because an Automatic interval is a count of days
 * and cannot name one. A person can turn Automatic on for a scan schedule in its editor.
 *
 * Each pass also settles the days of the rows already there. An every-N-days row with a time of
 * day and no start date gets the local date of its next run as its start date, so it goes on
 * running on the days it runs on, and a row whose due time is empty or cannot be read gets its
 * next run worked out from now. Schema step 250 leaves an empty due time on the seeded rows it
 * moved to their new days, because their next run depends on the Timezone setting, which only
 * this class can read. The scheduler seeds before it reads a due time, so it never makes up a
 * run for a row the step moved.
 */
class ScheduleSeeder
{
    /** The system key of the daily metadata provider refresh. */
    public const string METADATA_PROVIDER_REFRESH = 'metadata-provider-refresh';

    /** The system key of the recurring read of each connection's recent changes. */
    public const string RECENT_CHANGES = 'recent-changes';

    /** The time of day the seeded Library Scan runs, as `HH:MM`. */
    public const string LIBRARY_SCAN_TIME = '02:00';

    /**
     * The date every install's database backup counts its days from, so two installs back up
     * on the same nights. Schema step 250 writes the same date.
     */
    public const string BACKUP_START_DATE = '2026-01-01';

    /** The system key of the background read of Detailed MediaInfo. */
    public const string READ_DETAILED_MEDIAINFO = 'read-detailed-mediainfo';

    /** The system key of the weekly Optimize Databases. */
    public const string DATABASE_OPTIMIZE = 'database-optimize';

    /** The system key of the database backup. */
    public const string DATABASE_BACKUP = 'database-backup';

    public function __construct(
        private readonly ScheduleRepository $scheduleRepository,
        private readonly ResultHandler      $resultHandler,
        private readonly LoggerInterface    $logger,
        private readonly TaskRegistry $taskRegistry,
        private readonly ScheduleClock $scheduleClock,
    ) {}

    /** @return Result<null> */
    public function ensureSystemSchedules(): Result
    {
        $now = $this->scheduleClock->now();
        $failed = false;

        // Retire a seeded row whose system_key no longer exists in the definitions. A
        // leftover row points at an unregistered task and could never run. A connection's
        // tag sync schedule is not seeded, and its settings own it.
        $definedKeys = array_map(static fn(array $definition): string => $definition['system_key'], $this->definitions());
        $this->scheduleRepository->deleteSystemSchedulesNotIn($definedKeys, [TitleTagSyncSchedules::KEY_PREFIX])
            ->log($this->resultHandler, __METHOD__);

        foreach ($this->definitions() as $definition) {
            $systemKey = $definition['system_key'];

            $existsResult = $this->scheduleRepository->existsBySystemKey($systemKey)
                ->log($this->resultHandler, __METHOD__);
            if ($existsResult->isFailure()) {
                $failed = true;
                continue;
            }
            if ($existsResult->getValue()) {
                // The row is already present, so the user's cadence and enabled state are
                // never overwritten. A drifted task_key is realigned, such as a "Scan and
                // Update" row seeded before the scan family was split. It is a no-op when
                // the id matches.
                $this->scheduleRepository->alignSystemScheduleTaskKey($systemKey, $definition['task_key'])
                    ->log($this->resultHandler, __METHOD__);
                continue;
            }

            /** @var ScheduleCadence $cadence */
            $cadence = $definition['cadence'];
            if ($cadence->intervalUnit === ScheduleCadence::UNIT_DAYS && $cadence->startDate === null) {
                // A daily schedule counts from the day it is seeded, which no run comes before.
                $cadence = $cadence->withStartDate($now->format('Y-m-d'));
            }
            $insertResult = $this->scheduleRepository->insertSystemSchedule(
                $systemKey,
                $this->taskRegistry->get($definition['task_key'])?->getLabel() ?? $systemKey,
                $definition['task_key'],
                $definition['options'],
                $cadence,
                $cadence->nextDueUtcAfter($now),
                generatedName: GeneratedName::seededSchedule(),
            )->log($this->resultHandler, __METHOD__);
            if ($insertResult->isFailure()) {
                $failed = true;
                continue;
            }

            $this->logger->debug('Seeded system schedule: ' . $systemKey, LogCategory::forClass(self::class));
        }

        if (!$this->settleCalendars($now)) {
            $failed = true;
        }

        if ($failed) {
            return Result::databaseFailure('One or more system schedules failed to seed.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('System schedules ensured.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The cadence and mode a seeded schedule has now, when $cadence and $mode are the ones it
     * was seeded with before the seeded schedules named their days, or null when they are not.
     *
     * Schema step 250 moves an install's own rows by the same rules, and a settings file from
     * before that step carries the old cadence, so its import moves the same rows the same way.
     * Every 7 days at 07:00 for Optimize Databases, every 7 days or Automatic at 03:00 for Scan &
     * Update, every 30 days or Automatic at 05:00 for Deep Scan & Update, and every 3 days at
     * 01:00 for Back Up Database are those cadences. Any other is one a person chose.
     *
     * @return array{0: ScheduleCadence, 1: string}|null
     */
    public static function currentSeedFor(string $systemKey, ScheduleCadence $cadence, string $mode): ?array
    {
        if ($cadence->intervalUnit !== ScheduleCadence::UNIT_DAYS) {
            return null;
        }
        $anchor = ScheduleCadence::normalizeAnchorTime($cadence->anchorTime);
        $fixed = $mode === Schedule::MODE_FIXED;
        $automatic = $mode === Schedule::MODE_AUTOMATIC;

        return match (true) {
            $systemKey === self::DATABASE_OPTIMIZE && $fixed && $cadence->intervalValue === 7 && $anchor === '07:00'
                => [new ScheduleCadence(1, ScheduleCadence::UNIT_WEEKS, '00:30', '1'), Schedule::MODE_FIXED],
            $systemKey === 'scan-and-update' && $anchor === '03:00' && ($automatic || $cadence->intervalValue === 7)
                => [new ScheduleCadence(1, ScheduleCadence::UNIT_WEEKS, '03:00', '1'), Schedule::MODE_FIXED],
            $systemKey === 'deep-scan-and-update' && $anchor === '05:00' && ($automatic || $cadence->intervalValue === 30)
                => [new ScheduleCadence(1, ScheduleCadence::UNIT_MONTHS, '05:00', '1'), Schedule::MODE_FIXED],
            $systemKey === self::DATABASE_BACKUP && $fixed && $cadence->intervalValue === 3 && $anchor === '01:00' && $cadence->startDate === null
                => [$cadence->withStartDate(self::BACKUP_START_DATE), Schedule::MODE_FIXED],
            default => null,
        };
    }

    /**
     * Gives each every-N-days row with a time of day its start date, and works out from now the
     * next run of each row whose due time is empty or cannot be read, user rows included.
     *
     * The start date is the local date of the row's next run, so a schedule that ran every 7 days
     * on Thursdays goes on running on Thursdays. A row whose due time cannot be read counts from
     * today.
     *
     * @return bool false when a row could not be read or written, which the log names
     */
    private function settleCalendars(\DateTimeImmutable $now): bool
    {
        $listed = $this->scheduleRepository->listAll()->log($this->resultHandler, __METHOD__);
        if ($listed->isFailure()) {
            return false;
        }
        $settled = true;
        foreach ($listed->getValue() as $schedule) {
            $dueTs = DbClock::parse($schedule->nextDueAt);
            $cadence = $schedule->cadence();
            $counted = $cadence->intervalUnit === ScheduleCadence::UNIT_DAYS && ScheduleCadence::normalizeAnchorTime($cadence->anchorTime) !== null;
            if ($counted && ScheduleCadence::normalizeStartDate($schedule->startDate) === null) {
                $startDate = ($dueTs === null ? $now : $now->setTimestamp($dueTs))->format('Y-m-d');
                $pinned = $this->scheduleRepository->pinStartDate($schedule->id, $startDate)->log($this->resultHandler, __METHOD__);
                $settled = $settled && $pinned->isSuccess();
                $cadence = $cadence->withStartDate($startDate);
            }
            if ($dueTs !== null) {
                continue;
            }
            $nextDue = $cadence->nextDueUtcAfter($now);
            $advanced = $this->scheduleRepository->advanceNextDue($schedule->id, $nextDue)->log($this->resultHandler, __METHOD__);
            if ($advanced->isFailure()) {
                $settled = false;
                continue;
            }
            $this->logger->verbose(sprintf(
                '"%s" had no due time it could be read from, so its next run is %s UTC, %s.',
                LogText::name($schedule->scheduleName),
                $nextDue,
                lcfirst($cadence->describe()),
            ), LogCategory::forClass(self::class));
        }

        return $settled;
    }

    /**
     * The built-in system schedule definitions. A schedule takes its task's name.
     *
     * @return list<array{system_key: string, task_key: string, options: array<string, mixed>, cadence: ScheduleCadence}>
     */
    private function definitions(): array
    {
        return [
            [
                // An empty target_paths means every active library. ScheduledTaskLauncher
                // resolves them fresh at each run, through the scan-all path. scan_gates
                // carries the scan depth.
                'system_key' => 'library-scan',
                'task_key'   => $this->taskRegistry->scanKeyFor('scan'),
                'options'    => ['scan_gates' => 'scan'],
                'cadence'    => new ScheduleCadence(1, ScheduleCadence::UNIT_DAYS, self::LIBRARY_SCAN_TIME),
            ],
            [
                'system_key' => 'scan-and-update',
                'task_key'   => $this->taskRegistry->scanKeyFor('scan-and-update'),
                'options'    => ['scan_gates' => 'scan-and-update'],
                'cadence'    => new ScheduleCadence(1, ScheduleCadence::UNIT_WEEKS, '03:00', '1'),
            ],
            [
                'system_key' => 'deep-scan-and-update',
                'task_key'   => $this->taskRegistry->scanKeyFor('deep-scan-and-update'),
                'options'    => ['scan_gates' => 'deep-scan-and-update'],
                'cadence'    => new ScheduleCadence(1, ScheduleCadence::UNIT_MONTHS, '05:00', '1'),
            ],
            [
                // It reads each metadata provider's change feed, one request per page of a
                // day's changes, and is skipped while no provider connection is usable. 06:30
                // follows the overnight scans, whose titles it then sees with their ids.
                'system_key' => self::METADATA_PROVIDER_REFRESH,
                'task_key'   => $this->taskRegistry->scanKeyFor(ScanGates::REFRESH_METADATA_PROVIDERS),
                'options'    => ['scan_gates' => ScanGates::REFRESH_METADATA_PROVIDERS],
                'cadence'    => new ScheduleCadence(1, ScheduleCadence::UNIT_DAYS, '06:30'),
            ],
            [
                // It asks each media manager and media server what changed since its last
                // run, one request each when nothing did, and reads or scans what did. The
                // anchor puts it at 5, 20, 35 and 50 past the hour, clear of the hourly
                // and overnight slots. It skips while a scan of whole libraries runs,
                // because that scan's own passes cover it and the cursors wait.
                'system_key' => self::RECENT_CHANGES,
                'task_key'   => $this->taskRegistry->keyFor(RecentChangesSyncSystemTask::class),
                'options'    => [],
                'cadence'    => new ScheduleCadence(SettingsRegistry::RECENT_CHANGES_INTERVAL_MINUTES, ScheduleCadence::UNIT_MINUTES, '00:05'),
            ],
            [
                // The read a fast scan leaves for later. It is skipped while no file waits, while
                // a library scan runs or waits, and while Detailed MediaInfo is set to Fast Scan
                // Only, and a run still at work is never started twice. The anchor puts it at
                // 10, 25, 40 and 55 past the hour, clear of the recent changes.
                'system_key' => self::READ_DETAILED_MEDIAINFO,
                'task_key'   => $this->taskRegistry->keyFor(ReadDetailedMediaInfoSystemTask::class),
                'options'    => [],
                'cadence'    => new ScheduleCadence(SettingsRegistry::READ_DETAILED_MEDIAINFO_INTERVAL_MINUTES, ScheduleCadence::UNIT_MINUTES, '00:10'),
            ],
            [
                // One row covers every routine housekeeping chore. Task-history pruning,
                // jobs pruning and log-file compression and retention are steps inside
                // PruneHistoryAndLogsSystemTask rather than schedules of their own. The
                // deleteSystemSchedulesNotIn() call above sweeps the retired
                // 'task-db-prune' and 'jobs-db-prune' rows.
                'system_key' => 'maintenance',
                'task_key'   => $this->taskRegistry->keyFor(PruneHistoryAndLogsSystemTask::class),
                'options'    => [],
                'cadence'    => new ScheduleCadence(1, ScheduleCadence::UNIT_DAYS, '04:00'),
            ],
            [
                // The filesystem half of housekeeping. It is seeded at 03:30, half an hour
                // before maintenance. The two are independent, and running the sweeps first
                // keeps maintenance's log-archive pass from competing with them for the
                // same disk on the one night a week something large expires.
                'system_key' => 'file-cleanup',
                'task_key'   => $this->taskRegistry->keyFor(FileCleanupSystemTask::class),
                'options'    => [],
                'cadence'    => new ScheduleCadence(1, ScheduleCadence::UNIT_DAYS, '03:30'),
            ],
            [
                // VACUUM exclusive-locks the whole database file. That is why this is a
                // weekly schedule of its own rather than a step inside maintenance, and
                // why it never fires after a library is added, removed or heavily
                // rewritten. Plex chains optimize onto those moments, and this app does
                // not, because the lock then lands when the library is busiest. The manual
                // run stays on Settings, Database. Monday at 00:30 is while people are
                // asleep and before the overnight cluster that starts with the backup at
                // 01:00. The two conflict in the task registry, so a backup due while it
                // still runs waits in the queue for it.
                'system_key' => self::DATABASE_OPTIMIZE,
                'task_key'   => $this->taskRegistry->keyFor(DatabaseOptimizeSystemTask::class),
                'options'    => [],
                'cadence'    => new ScheduleCadence(1, ScheduleCadence::UNIT_WEEKS, '00:30', '1'),
            ],
            [
                // The `backups.retention_count` setting on Settings, Backups governs
                // retention, applied inside createBackup(), so the schedule carries no
                // retention option of its own. Its three days count from one date that
                // every install shares.
                'system_key' => self::DATABASE_BACKUP,
                'task_key'   => $this->taskRegistry->keyFor(BackUpDatabaseSystemTask::class),
                'options'    => [],
                'cadence'    => new ScheduleCadence(3, ScheduleCadence::UNIT_DAYS, '01:00', null, self::BACKUP_START_DATE),
            ],
            [
                // The backstop under the tag system. A scan reconciles the mappings of the
                // titles it touched and each media-server sync reconciles its own, but
                // nothing walks the whole catalog, so a remote tag that moved on a title no
                // scan visited would stay stale. This row is the sweep that closes that,
                // and it drains the changed-title rule queue in the same run.
                //
                // It runs at 04:00, beside maintenance and after the overnight scans,
                // because it reconciles what those wrote.
                'system_key' => 'title-tag-reconcile',
                'task_key'   => $this->taskRegistry->keyFor(SyncTitleTagsSystemTask::class),
                'options'    => [],
                'cadence'    => new ScheduleCadence(1, ScheduleCadence::UNIT_DAYS, '04:00'),
            ],
            [
                // This reads the release feed and downloads and installs nothing. In a source
                // tree, which follows no feed, and where config.json says `off`, the task
                // finds nothing to do and says so, costing a row in the task log and no
                // network traffic.
                //
                // It runs daily, at an hour nothing else uses. It is a few hundred bytes,
                // and its value is that the answer is never more than a day stale.
                // Disabling this row is how an operator turns update checking off, and
                // there is deliberately no second switch in Settings.
                'system_key' => 'update-check',
                'task_key'   => $this->taskRegistry->keyFor(UpdateCheckSystemTask::class),
                'options'    => [],
                'cadence'    => new ScheduleCadence(1, ScheduleCadence::UNIT_DAYS, '06:00'),
            ],
        ];
    }
}
