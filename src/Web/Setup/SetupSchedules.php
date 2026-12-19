<?php

declare(strict_types=1);

namespace App\Web\Setup;

use App\Config\Config;
use App\Config\Registry\LibraryRegistry;
use App\Core\Events\EventRecorder;
use App\Core\Events\EventType;
use App\Core\Files\NetworkShareLookup;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\MessageAudience;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryEditLock;
use App\Library\Services\LibrariesAndConnectionsSave;
use App\Library\Watch\WatcherCapability;
use App\Scheduling\Models\Schedule;
use App\Scheduling\Models\ScheduleCadence;
use App\Scheduling\ScheduleClock;
use App\Scheduling\ScheduleIntervalFloor;
use App\Scheduling\ScheduleRepository;
use App\Scheduling\ScheduleSeeder;
use App\Scheduling\UnschedulableTaskSchedules;

/**
 * The schedules half of Setup's Automation step: Library Scan, Watch Library Folders, Sync
 * Recent Changes, Back Up Database and Check for Updates.
 *
 * Each row reads the seeded system schedule or the library folders, and a save writes only the
 * rows whose posted value differs from what the step showed, through the repository and the
 * floor Settings → System Schedules uses and the library save Settings → Libraries uses.
 */
final readonly class SetupSchedules
{
    /** The seeded schedule that scans every library. */
    public const string LIBRARY_SCAN = 'library-scan';

    /** The seeded schedule that backs up the database. */
    public const string DATABASE_BACKUP = 'database-backup';

    /** The seeded schedule that looks for a newer release. */
    public const string UPDATE_CHECK = 'update-check';

    /** The value of a choice that switches its schedule off. */
    public const string OFF = 'off';

    /** Library Scan's value for its stored cadence when that is not daily. */
    public const string KEEP = 'keep';

    /** Library Scan's value for once a day. */
    public const string DAILY = 'daily';

    /** The intervals Get Recent Changes from Managers and Servers offers, as `<value>-<unit>`. */
    private const array RECENT_CHANGES_CHOICES = ['15-minutes', '30-minutes', '1-hours', '6-hours'];

    /** The intervals Back Up Database offers, as `<value>-<unit>`. */
    private const array BACKUP_CHOICES = ['1-days', '3-days', '7-days'];

    public function __construct(
        private ScheduleRepository       $scheduleRepository,
        private ScheduleSeeder           $scheduleSeeder,
        private LibraryRegistry          $libraryRegistry,
        private LibrariesAndConnectionsSave $librariesAndConnectionsSave,
        private NetworkShareLookup       $networkShareLookup,
        private WatcherCapability        $watcherCapability,
        private Config                   $config,
        private EventRecorder            $eventRecorder,
        private ScheduleClock            $scheduleClock,
        private ResultHandler            $resultHandler,
        private UnschedulableTaskSchedules $unschedulable,
        private LibraryEditLock          $libraryEditLock,
    ) {}

    /**
     * What the step shows, read from the schedules and the library folders.
     *
     * @return array{
     *     timezone: string,
     *     libraryScan: array{value: string, time: string, options: array<string, string>, timed: bool},
     *     watch: array{on: bool, paths: int, watched: int, libraries: int, onShares: int, shareNote: string, supported: bool, reason: string},
     *     recentChanges: array{value: string, options: array<string, string>},
     *     recentChangesNeeds: string,
     *     backups: array{value: string, options: array<string, string>},
     *     backupsKept: int,
     *     updates: bool,
     * }
     */
    public function view(): array
    {
        $this->scheduleSeeder->ensureSystemSchedules()->log($this->resultHandler, __METHOD__);
        $scan = $this->schedule(self::LIBRARY_SCAN);
        $recent = $this->schedule(ScheduleSeeder::RECENT_CHANGES);
        $backup = $this->schedule(self::DATABASE_BACKUP);
        $update = $this->schedule(self::UPDATE_CHECK);

        return [
            'timezone'      => $this->scheduleClock->zoneName(),
            'libraryScan'   => $this->libraryScanView($scan),
            'watch'         => $this->watchView(),
            'recentChanges' => $this->intervalView($recent, self::RECENT_CHANGES_CHOICES),
            // What Get Recent Changes from Managers and Servers needs while nothing it asks is
            // connected, as System Schedules says it on the schedule's row, or ''.
            'recentChangesNeeds' => $recent === null ? '' : $this->unschedulable->connectionReason($recent),
            'backups'       => $this->intervalView($backup, self::BACKUP_CHOICES),
            'backupsKept'   => $this->config->settingInt('backups.retention_count'),
            'updates'       => $update !== null && $update->enabled,
        ];
    }

    /**
     * Writes each row whose posted value differs from {@see view()}, and refuses the whole save
     * before writing when a posted value is not one the step offers. A row that cannot be
     * written puts back the rows written before it.
     *
     * @param array<string, string> $posted `library_scan`, `library_scan_time`, `watch_folders`,
     *        `recent_changes`, `backups`, and `update_check`, as the form posts them
     * @return Result<list<string>> a line for each row it changed
     */
    public function save(array $posted): Result
    {
        $view = $this->view();
        $plans = [];

        $scan = $this->schedule(self::LIBRARY_SCAN);
        $scanValue = $posted['library_scan'] ?? $view['libraryScan']['value'];
        $scanTime = ScheduleCadence::normalizeAnchorTime($posted['library_scan_time'] ?? $view['libraryScan']['time']);
        if ($scan !== null && ($scanValue !== $view['libraryScan']['value'] || ($scanTime !== null && $scanTime !== $view['libraryScan']['time'] && $scanValue !== self::OFF))) {
            if (!isset($view['libraryScan']['options'][$scanValue])) {
                return Result::invalidArgumentFailure(NameMark::fromStars('*Library Scan* takes ') . implode(' or ', $view['libraryScan']['options']) . '.', LogLevel::Notice);
            }
            if ($scanTime === null && ($scanValue === self::DAILY || $view['libraryScan']['timed'])) {
                return Result::invalidArgumentFailure(NameMark::fromStars('*Library Scan* needs a time such as 02:00.'), LogLevel::Notice);
            }
            $plans[] = [$scan, ...$this->libraryScanPlan($scan, $scanValue, $scanTime)];
        }

        foreach ([[ScheduleSeeder::RECENT_CHANGES, 'recent_changes', 'recentChanges'], [self::DATABASE_BACKUP, 'backups', 'backups']] as [$key, $field, $viewKey]) {
            $schedule = $this->schedule($key);
            $value = $posted[$field] ?? $view[$viewKey]['value'];
            if ($schedule === null || $value === $view[$viewKey]['value']) {
                continue;
            }
            if (!isset($view[$viewKey]['options'][$value])) {
                return Result::invalidArgumentFailure(LogText::name($schedule->scheduleName) . ' takes one of the intervals the step lists.', LogLevel::Notice);
            }
            $plans[] = [$schedule, ...$this->intervalPlan($schedule, $value)];
        }

        $update = $this->schedule(self::UPDATE_CHECK);
        $updatesOn = ($posted['update_check'] ?? '') === '1';
        if ($update !== null && $updatesOn !== $view['updates']) {
            $plans[] = [$update, $update->cadence(), $updatesOn];
        }

        $floor = $this->config->settingInt(ScheduleIntervalFloor::SETTING);
        foreach ($plans as [$schedule, $cadence, $enabled]) {
            $refusal = $enabled ? ScheduleIntervalFloor::refusal($cadence, $floor) : '';
            if ($refusal !== '') {
                return Result::invalidArgumentFailure(LogText::name($schedule->scheduleName) . ': ' . $refusal, LogLevel::Notice);
            }
        }

        $changed = [];
        $written = [];
        foreach ($plans as [$schedule, $cadence, $enabled]) {
            $updated = $this->scheduleRepository->updateSystemCadence($schedule->id, $cadence, $enabled, $cadence->nextDueUtcAfter($this->scheduleClock->now()))->log($this->resultHandler, __METHOD__);
            if ($updated->isFailure()) {
                $this->putBack($written);

                return Result::databaseFailure(LogText::name($schedule->scheduleName) . ' could not be saved.')->withFailureReason(MessageAudience::Reader);
            }
            $written[] = $schedule;
            $changed[] = $enabled ? sprintf('%s %s.', $schedule->scheduleName, lcfirst($cadence->describe())) : sprintf('%s off.', $schedule->scheduleName);
        }

        $watchOn = ($posted['watch_folders'] ?? '') === '1';
        if ($view['watch']['paths'] > 0 && $view['watch']['supported'] && $watchOn !== $view['watch']['on']) {
            $watched = $this->setMonitoring($watchOn);
            if ($watched->isFailure()) {
                $this->putBack($written);

                return $watched;
            }
            $changed[] = $watchOn ? 'Monitoring on for every library folder.' : 'Monitoring off for every library folder.';
        }
        foreach ($written as $schedule) {
            $this->eventRecorder->record(EventType::ScheduleChanged, sprintf(NameMark::fromStars('Schedule "%s" was changed in *Setup*.'), $schedule->scheduleName));
        }

        return Result::successWithArray($changed, $changed === [] ? 'No schedule changed.' : implode(' ', $changed), LogLevel::Info);
    }

    /**
     * Writes each schedule back as it was read, its due time included.
     *
     * @param list<Schedule> $schedules
     */
    private function putBack(array $schedules): void
    {
        foreach ($schedules as $schedule) {
            $this->scheduleRepository->updateSystemCadence($schedule->id, $schedule->cadence(), $schedule->enabled, $schedule->nextDueAt)
                ->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * Library Scan's row. `timed` says whether {@see KEEP} takes the time beside it, which a
     * cadence of minutes or hours does not.
     *
     * @return array{value: string, time: string, options: array<string, string>, timed: bool}
     */
    private function libraryScanView(?Schedule $scan): array
    {
        if ($scan === null) {
            return ['value' => self::OFF, 'time' => ScheduleSeeder::LIBRARY_SCAN_TIME, 'options' => [self::DAILY => 'Daily', self::OFF => 'Off'], 'timed' => true];
        }
        $cadence = $scan->cadence();
        $daily = $cadence->intervalUnit === ScheduleCadence::UNIT_DAYS && $cadence->intervalValue === 1;
        $options = $daily ? [] : [self::KEEP => $cadence->describeInterval()];
        $options += [self::DAILY => 'Daily', self::OFF => 'Off'];

        return [
            'value'   => !$scan->enabled ? self::OFF : ($daily ? self::DAILY : self::KEEP),
            'time'    => ScheduleCadence::normalizeAnchorTime($cadence->anchorTime) ?? ScheduleSeeder::LIBRARY_SCAN_TIME,
            'options' => $options,
            'timed'   => !in_array($cadence->intervalUnit, [ScheduleCadence::UNIT_MINUTES, ScheduleCadence::UNIT_HOURS], true),
        ];
    }

    /** @return array{0: ScheduleCadence, 1: bool} */
    private function libraryScanPlan(Schedule $scan, string $value, ?string $time): array
    {
        $cadence = $scan->cadence();

        $timed = !in_array($cadence->intervalUnit, [ScheduleCadence::UNIT_MINUTES, ScheduleCadence::UNIT_HOURS], true);

        return match ($value) {
            self::OFF => [$cadence, false],
            self::DAILY => [new ScheduleCadence(1, ScheduleCadence::UNIT_DAYS, $time ?? ScheduleSeeder::LIBRARY_SCAN_TIME, null, $cadence->startDate ?? $this->today()), true],
            default => [new ScheduleCadence($cadence->intervalValue, $cadence->intervalUnit, $timed ? ($time ?? $cadence->anchorTime) : $cadence->anchorTime, $cadence->runDays, $cadence->startDate), true],
        };
    }

    /**
     * @param list<string> $choices
     * @return array{value: string, options: array<string, string>}
     */
    private function intervalView(?Schedule $schedule, array $choices): array
    {
        $options = [];
        foreach ($choices as $choice) {
            $options[$choice] = self::cadenceOf($choice)->describeInterval();
        }
        if ($schedule === null) {
            return ['value' => self::OFF, 'options' => $options + [self::OFF => 'Off']];
        }
        $current = $schedule->intervalValue . '-' . $schedule->intervalUnit;
        if (!isset($options[$current])) {
            $options = [$current => $schedule->cadence()->describeInterval()] + $options;
        }

        return ['value' => $schedule->enabled ? $current : self::OFF, 'options' => $options + [self::OFF => 'Off']];
    }

    /** @return array{0: ScheduleCadence, 1: bool} */
    private function intervalPlan(Schedule $schedule, string $value): array
    {
        if ($value === self::OFF) {
            return [$schedule->cadence(), false];
        }
        $chosen = self::cadenceOf($value);
        // A days interval keeps the row's start date, so Back Up Database goes on counting from
        // the date every install shares, and a row that had none counts from today.
        $startDate = $chosen->intervalUnit === ScheduleCadence::UNIT_DAYS ? ($schedule->startDate ?? $this->today()) : null;

        return [new ScheduleCadence($chosen->intervalValue, $chosen->intervalUnit, $schedule->anchorTime, null, $startDate), true];
    }

    /** Today in the zone the schedules' times of day are read in. */
    private function today(): string
    {
        return $this->scheduleClock->now()->format('Y-m-d');
    }

    /** The cadence a `<value>-<unit>` choice names. */
    private static function cadenceOf(string $choice): ScheduleCadence
    {
        [$value, $unit] = array_pad(explode('-', $choice, 2), 2, '');
        $unit = ScheduleCadence::isValidUnit($unit) ? $unit : ScheduleCadence::UNIT_DAYS;

        return new ScheduleCadence(max(1, (int) $value), $unit);
    }

    /**
     * Folder watching across the library folders, and how many libraries hold a folder on a
     * network share, which sends no change events.
     *
     * @return array{on: bool, paths: int, watched: int, libraries: int, onShares: int, shareNote: string, supported: bool, reason: string}
     */
    private function watchView(): array
    {
        $paths = 0;
        $watched = 0;
        $onShares = 0;
        $libraries = $this->libraryRegistry->getLibraries();
        foreach ($libraries as $library) {
            $shared = false;
            foreach ($library->paths as $path) {
                $paths++;
                $watched += $path->inotifyEnabled ? 1 : 0;
                $shared = $shared || $this->networkShareLookup->isNetworkShare($path->path);
            }
            $onShares += $shared ? 1 : 0;
        }

        return [
            'on'        => $paths > 0 && $watched === $paths,
            'paths'     => $paths,
            'watched'   => $watched,
            'libraries' => count($libraries),
            'onShares'  => $onShares,
            // The path dialog's note on a share says the same of each platform.
            'shareNote' => HostPlatform::current()->isWindows()
                ? 'A network share reports changes only when its server supports change notification.'
                : 'A network share does not report changes another machine makes.',
            'supported' => $this->watcherCapability->isSupported(),
            'reason'    => $this->watcherCapability->unsupportedReason(),
        ];
    }

    /**
     * Turns Monitoring on or off for every library folder through the library save, which
     * starts the background runner that watches them. It holds the edit lock of the libraries
     * from their read to their save, as an edit on the Settings → Libraries page does, so a
     * library another page adds or changes in the same moment is not saved over.
     *
     * @return Result<mixed>
     */
    private function setMonitoring(bool $on): Result
    {
        return $this->libraryEditLock->hold(fn(): Result => $this->setMonitoringUnderLock($on));
    }

    /**
     * {@see setMonitoring()} once it holds the edit lock.
     *
     * @return Result<mixed>
     */
    private function setMonitoringUnderLock(bool $on): Result
    {
        $libraries = [];
        foreach ($this->libraryRegistry->getLibraries() as $library) {
            $entry = $library->toConfigArray();
            $paths = [];
            foreach (is_array($entry['paths'] ?? null) ? $entry['paths'] : [] as $path) {
                if (is_array($path)) {
                    $path['inotify_enabled'] = $on;
                    $paths[] = $path;
                }
            }
            $entry['paths'] = $paths;
            $libraries[] = $entry;
        }

        return $this->librariesAndConnectionsSave->saveLibraries($libraries)->asAnswer()->log($this->resultHandler, __METHOD__);
    }

    private function schedule(string $systemKey): ?Schedule
    {
        $found = $this->scheduleRepository->getBySystemKey($systemKey)->log($this->resultHandler, __METHOD__);

        return $found->isSuccess() ? $found->getValue() : null;
    }
}
