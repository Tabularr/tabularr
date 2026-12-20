<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Events\EventRecorder;
use App\Core\Events\EventType;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Process\LeaseRole;
use App\Core\Process\ProcessLeaseRepository;
use App\Core\Process\ProcessLeaseStatus;
use App\Core\Utils\Cast;
use App\Core\Utils\DbClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercureSettings;
use App\Realtime\Mercure\MercureTopics;
use App\Scheduling\AutomaticScheduleInterval;
use App\Scheduling\Models\Schedule;
use App\Scheduling\Models\ScheduleCadence;
use App\Scheduling\ScheduleClock;
use App\Scheduling\ScheduledTaskLauncher;
use App\Scheduling\ScheduleIntervalFloor;
use App\Scheduling\ScheduleRepository;
use App\Scheduling\ScheduleSeeder;
use App\Scheduling\TitleTagSyncScheduleSkips;
use App\Scheduling\UnschedulableTaskSchedules;
use App\Tasks\Execution\BackgroundTaskRoom;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Convert\EditTracks;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\TaskChoiceOptions;
use App\Web\Presenters\TaskPresetMenuOption;
use App\Web\Security\CsrfService;
use App\Web\Templating\ViewRenderer;

/**
 * The Schedules and System Schedules settings pages, which manage the recurring, self-running
 * task triggers.
 *
 * A seeded system schedule can be enabled, disabled and re-timed but not renamed or
 * deleted, and a user schedule supports full CRUD. Every mutation returns the re-rendered
 * list partial for an HTMX swap, so there is no page reload and no polling. The page also
 * subscribes to the /tasks Mercure topic to refresh "last run" on a terminal task event.
 */
class ScheduleController
{
    /**
     * system_key of the seeded backup schedule (see ScheduleSeeder).
     * The Database settings page manages this one schedule by key.
     */
    private const string BACKUP_SYSTEM_KEY = 'database-backup';

    /** What the System Schedules page posts as `list`, so its own list answers. */
    private const string SYSTEM_LIST = 'system';

    /**
     * The one scalar setting this page owns. It is not part of {@see \App\Web\Config\SettingsPage}
     * because this page is an HTMX CRUD shell with no settings form to hang it on. The
     * toggle saves itself through the generic `/settings/save` endpoint, the way the memory
     * widget's auto-release switch does.
     */
    private const string RUN_MISSED_SETTING_KEY = 'schedules.run_missed_on_startup';

    /**
     * The shortest cadence a schedule may be saved with, in minutes. The floor is
     * enforced here rather than in {@see ScheduleCadence}, which is the next-occurrence
     * math and holds no policy.
     */
    private const string MINIMUM_INTERVAL_SETTING_KEY = ScheduleIntervalFloor::SETTING;

    public function __construct(
        private readonly ScheduleRepository       $scheduleRepository,
        private readonly ScheduleSeeder           $scheduleSeeder,
        private readonly ScheduledTaskLauncher         $scheduleLauncher,
        private readonly ProcessLeaseRepository $leaseRepository,
        private readonly TaskRegistry             $taskRegistry,
        private readonly TaskPresetRepository     $taskPresetRepository,
        private readonly ViewRenderer             $viewRenderer,
        private readonly CsrfService              $csrfService,
        private readonly Config                   $config,
        private readonly ResultHandler            $resultHandler,
        private readonly LoggerInterface           $logger,
        private readonly MercureSettings          $mercureSettings,
        private readonly EventRecorder            $eventRecorder,
        private readonly TitleTagSyncScheduleSkips $tagSyncSkips,
        private readonly AutomaticScheduleInterval $automaticInterval,
        private readonly ScheduleClock $scheduleClock,
        private readonly UnschedulableTaskSchedules $unschedulable,
        private readonly BackgroundTaskRoom $backgroundRoom,
    ) {}

    /**
     * Whether a schedule missed while the app was down gets a make-up run.
     *
     * Read per request, never memoized: this controller lives on a long-lived kernel, and
     * the toggle it renders posts straight back to this page.
     */
    private function runMissedOnStartup(): bool
    {
        return $this->config->settingBool(self::RUN_MISSED_SETTING_KEY);
    }

    /**
     * The shortest cadence a schedule may be saved with, in minutes.
     *
     * Read per request for the same reason {@see runMissedOnStartup()} is: the kernel is
     * long-lived, and the field that sets this posts back to this page.
     */
    private function minimumIntervalMinutes(): int
    {
        return $this->config->settingInt(self::MINIMUM_INTERVAL_SETTING_KEY);
    }

    /**
     * Why $cadence cannot be saved, or an empty string when it can.
     *
     * The sentence names Settings → System Schedules, where the floor is set, because Schedules
     * and the backup card on Backups save a cadence through here too.
     */
    private function cadenceRefusal(ScheduleCadence $cadence): string
    {
        if (!$cadence->isComplete()) {
            return $cadence->intervalUnit === ScheduleCadence::UNIT_WEEKS
                ? 'A weekly schedule needs at least one weekday. Check the days it runs on.'
                : 'A monthly schedule needs the day of the month it runs on.';
        }

        return ScheduleIntervalFloor::refusal($cadence, $this->minimumIntervalMinutes());
    }

    /** GET /settings/schedules, a person's own schedules. */
    public function index(Request $request): Response
    {
        return $this->page('pages/settings/schedules.php', 'Schedule Settings', 'schedules', [
            'listHtml'        => $this->renderList(system: false),
            'taskKinds'       => TaskChoiceOptions::kinds(TaskChoiceOptions::tasks($this->schedulableTasks()), 'Add Schedule', TaskChoiceOptions::SCHEDULE_LINES),
            'presetOptions'   => $this->presetOptions(),
            'minimumInterval' => $this->minimumIntervalMinutes(),
        ]);
    }

    /** GET /settings/system-schedules, the app's own schedules. */
    public function systemIndex(Request $request): Response
    {
        // Safety-net seed so the page is populated even if the scheduler has not
        // yet run. The seed is idempotent and never overwrites an edited row.
        $this->scheduleSeeder->ensureSystemSchedules()->log($this->resultHandler, __METHOD__);

        return $this->page('pages/settings/system-schedules.php', 'System Schedule Settings', 'system-schedules', [
            'listHtml'        => $this->renderList(system: true),
            // The schedule modal's interval field carries the same floor the save is checked against.
            'minimumInterval' => $this->minimumIntervalMinutes(),
        ]);
    }

    /** @param array<string, mixed> $data */
    private function page(string $view, string $title, string $activeNav, array $data): Response
    {
        $csrfToken = $this->csrfService->ensureSessionToken();

        return Response::html($this->viewRenderer->render('layout.php', [
            'pageTitle'   => $title,
            'activeNav'   => $activeNav,
            'contentHtml' => $this->viewRenderer->render($view, [...$data, 'csrfToken' => $csrfToken]),
            'csrfToken'   => $csrfToken,
            'mercureUrl'  => $this->mercureSettings->subscribeUrl([MercureTopics::tasks(), MercureTopics::mem()]),
        ]));
    }

    public function listPartial(Request $request): Response
    {
        return Response::html($this->renderList(system: false));
    }

    public function systemListPartial(Request $request): Response
    {
        return Response::html($this->renderList(system: true));
    }

    /**
     * GET /settings/schedules/backup-card returns the compact backup schedule
     * summary the Backups settings page shows. It seeds first, the safety net index() uses,
     * so the card is populated before the scheduler has run once.
     */
    public function backupScheduleCard(Request $request): Response
    {
        $this->scheduleSeeder->ensureSystemSchedules()->log($this->resultHandler, __METHOD__);

        return Response::html($this->renderBackupCard());
    }

    /**
     * POST /settings/schedules/backup-card-save updates the seeded backup schedule's
     * cadence and enabled state from the shared schedule modal, and returns the re-rendered
     * card for an HTMX swap. The target schedule is resolved on the server by its stable
     * system_key, so a client can edit only the backup schedule and never another row
     * through a forged id.
     */
    public function saveBackupSchedule(Request $request): Response
    {
        $scheduleResult = $this->scheduleRepository->getBySystemKey(self::BACKUP_SYSTEM_KEY)
            ->log($this->resultHandler, __METHOD__);
        if ($scheduleResult->isFailure()) {
            return $this->refusal(self::unreadSchedule($scheduleResult));
        }
        $schedule = $scheduleResult->getValue();

        $enabled = $request->getBoolInput('enabled', true);
        $cadence = $this->cadenceFromRequest($request);
        $refusal = $this->cadenceRefusal($cadence);
        if ($refusal !== '') {
            return $this->refusal($refusal);
        }
        $nextDue = $cadence->nextDueUtcAfter($this->scheduleClock->now());

        $updated = $this->scheduleRepository->updateSystemCadence($schedule->id, $cadence, $enabled, $nextDue)
            ->log($this->resultHandler, __METHOD__);
        if ($updated->isFailure()) {
            return $this->refusal('Backup schedule could not be updated.');
        }

        // This is the event any other schedule edit records, because the card is a second
        // way in.
        $this->recordScheduleChange($schedule->id, 'Schedule "%s" was changed.');

        return Response::html($this->renderBackupCard());
    }

    public function upsert(Request $request): Response
    {
        $id = $request->getIntInput('id', 0);
        $name = trim($request->getStringInput('schedule_name'));
        $taskKey = trim($request->getStringInput('task_key'));
        $presetIds = $this->parsePresetIds($request);
        $enabled = $request->getBoolInput('enabled', true);
        $targetPaths = $this->parseTargetPaths($request->getStringInput('target_paths'));
        $mode = $request->getStringInput('interval_mode', Schedule::MODE_FIXED);
        if (!in_array($mode, [Schedule::MODE_FIXED, Schedule::MODE_AUTOMATIC], true)) {
            return $this->refusal('Invalid interval mode.');
        }
        $cadence = $this->cadenceFromRequest($request);
        if ($mode === Schedule::MODE_AUTOMATIC) {
            $existing = $this->scheduleRepository->getById($id)->log($this->resultHandler, __METHOD__);
            if ($existing->isFailure() || !$this->automaticInterval->isEligible($existing->getValue())) {
                return $this->refusal(NameMark::fromStars('Automatic is available only for *Scan & Update* and *Deep Scan & Update* system schedules.'));
            }
            $resolved = $this->automaticInterval->resolve($existing->getValue())->log($this->resultHandler, __METHOD__);
            if ($resolved->isFailure()) {
                return $this->refusal('Automatic interval could not be calculated.');
            }
            $cadence = $cadence->withDayCount($resolved->getValue()->asInt());
        }
        $refusal = $this->cadenceRefusal($cadence);
        if ($refusal !== '') {
            return $this->refusal($refusal);
        }
        $nextDue = $cadence->nextDueUtcAfter($this->scheduleClock->now());

        // Resolve the complete ordered selection before saving. The first preset
        // is not authoritative: mixed-task selections must be rejected now.
        $selectedPresets = [];
        if ($presetIds !== []) {
            $presetResult = $this->taskPresetRepository->getByIdsOrdered($presetIds)->log($this->resultHandler, __METHOD__);
            if ($presetResult->isFailure()) {
                return $this->refusal(ReaderMessage::of($presetResult));
            }
            $selectedPresets = $presetResult->getValue();
            $resolvedTaskKey = $taskKey !== '' ? $taskKey : (isset($selectedPresets[0]) ? $selectedPresets[0]->taskKey : '');
            foreach ($selectedPresets as $preset) {
                if ($preset->taskKey !== $resolvedTaskKey) {
                    return $this->refusal('All selected presets must belong to the same task.');
                }
            }
            if ($resolvedTaskKey !== $this->taskRegistry->keyFor(EditTracks::class) && count($selectedPresets) > 1) {
                return $this->refusal(NameMark::fromStars('Only *Edit Tracks* schedules may use multiple presets.'));
            }
            $taskKey = $resolvedTaskKey;
        }

        // Editing an existing system schedule: only cadence + enabled are mutable.
        if ($id > 0) {
            $existingResult = $this->scheduleRepository->getById($id)->log($this->resultHandler, __METHOD__);
            if ($existingResult->isFailure()) {
                return $this->refusal(self::unreadSchedule($existingResult));
            }
            $existing = $existingResult->getValue();
            if ($existing->isSystem()) {
                $updated = $this->scheduleRepository->updateSystemCadence($id, $cadence, $enabled, $nextDue, $mode)
                    ->log($this->resultHandler, __METHOD__);
                if ($updated->isFailure()) {
                    return $this->refusal('Schedule could not be updated.');
                }
                $this->recordScheduleChange($id, 'Schedule "%s" was changed.');

                return Response::html($this->renderList(self::listsSystem($request)));
            }

            if ($name === '' || $taskKey === '') {
                return $this->refusal('Name and task are required.');
            }
            $taskRefusal = $this->unschedulable->saveRefusal($taskKey, $selectedPresets);
            if ($taskRefusal !== null) {
                return $this->refusal($taskRefusal);
            }
            $updated = $this->scheduleRepository->updateUserSchedule(
                $id,
                $name,
                $taskKey,
                $presetIds,
                [],
                $targetPaths,
                $cadence,
                $enabled,
                $nextDue,
            )->log($this->resultHandler, __METHOD__);
            if ($updated->isFailure()) {
                return $this->refusal('Schedule could not be updated.');
            }
            // Named from the saved row, not from $name: a rename should read as the
            // schedule it is now, and the two agree for every other edit.
            $this->recordScheduleChange($id, 'Schedule "%s" was changed.');

            return Response::html($this->renderList(self::listsSystem($request)));
        }

        // New user schedule.
        if ($name === '' || $taskKey === '') {
            return $this->refusal('Name and task are required.');
        }
        $taskRefusal = $this->unschedulable->saveRefusal($taskKey, $selectedPresets);
        if ($taskRefusal !== null) {
            return $this->refusal($taskRefusal);
        }
        $inserted = $this->scheduleRepository->insertUserSchedule(
            $name,
            $taskKey,
            $presetIds,
            [],
            $targetPaths,
            $cadence,
            $enabled,
            $nextDue,
        )->log($this->resultHandler, __METHOD__);
        if ($inserted->isFailure()) {
            return $this->refusal('Schedule could not be created.');
        }

        $this->eventRecorder->record(EventType::ScheduleChanged, sprintf('Added the schedule "%s".', $name));

        return Response::html($this->renderList(self::listsSystem($request)));
    }

    public function toggle(Request $request): Response
    {
        $id = $request->getIntInput('id', 0);
        if ($id < 1) {
            $this->logger->notice('toggle missing ID.', LogCategory::forClass(self::class));
            return $this->errorList($request, 'Invalid schedule ID.');
        }
        $enabled = $request->getBoolInput('enabled', false);
        if ($enabled) {
            $offRefusal = $this->turnOnRefusal($id);
            if ($offRefusal !== '') {
                return $this->errorList($request, $offRefusal);
            }
        }
        $toggled = $this->scheduleRepository->setEnabled($id, $enabled)->log($this->resultHandler, __METHOD__);
        if ($toggled->isFailure()) {
            return $this->errorList($request, 'Schedule could not be updated.');
        }

        if ($enabled) {
            $this->restartCadenceIfOverdue($id);
        }

        $this->recordScheduleChange($id, $enabled ? 'Schedule "%s" turned on.' : 'Schedule "%s" turned off.');

        return Response::html($this->renderList(self::listsSystem($request)));
    }

    /**
     * Why a schedule cannot be turned on, because its task can no longer run on one or its preset
     * sets an option the task refuses on a schedule, or an empty string. A schedule that cannot be
     * read is left to the toggle's own failure.
     */
    private function turnOnRefusal(int $id): string
    {
        $scheduleResult = $this->scheduleRepository->getById($id)->log($this->resultHandler, __METHOD__);
        if ($scheduleResult->isFailure() || $scheduleResult->getValue()->isSystem()) {
            return '';
        }
        $schedule = $scheduleResult->getValue();

        return $this->taskRegistry->retiredRefusal($schedule->taskKey)
            ?? $this->taskRegistry->get($schedule->taskKey)?->scheduleRefusal()
            ?? $this->unschedulable->optionReason($schedule);
    }

    /**
     * The tasks Add Schedule offers: each one whose own answer lets a person's schedule run it.
     *
     * @return list<TaskDefinition>
     */
    private function schedulableTasks(): array
    {
        return array_values(array_filter(
            $this->taskRegistry->all(),
            static fn(TaskDefinition $definition): bool => $definition->scheduleRefusal() === null,
        ));
    }

    /**
     * Turning a schedule back on restarts its cadence from now.
     *
     * `enabled` and `next_due_at` are independent columns, so a schedule switched off ten
     * days ago comes back ten days overdue. Left alone it fires on the next scheduler tick,
     * making a full library scan the immediate consequence of flicking a switch, and it
     * reads as missed to {@see \App\Scheduling\SchedulingDuty}, which holds a missed run
     * for an hour and tells the user it was missed while the app was down, when the app was
     * up the whole time and the schedule was off.
     *
     * Both readings are wrong for the same reason: a disabled schedule was never waiting
     * to run, so it has nothing to catch up on. Someone who does want it to run now has
     * "Run Now" a line above in the same menu.
     *
     * Best-effort: a schedule that cannot be re-read or re-timed is still enabled, which
     * is what the user asked for, and the scheduler's own missed handling is a safe net
     * under it.
     */
    private function restartCadenceIfOverdue(int $id): void
    {
        $scheduleResult = $this->scheduleRepository->getById($id)->log($this->resultHandler, __METHOD__);
        if ($scheduleResult->isFailure()) {
            return;
        }

        $schedule = $scheduleResult->getValue();
        $dueTs = DbClock::parse($schedule->nextDueAt);
        if ($dueTs !== null && $dueTs > time()) {
            return; // already waiting for a future run, so leave the user's timing alone
        }

        $nextDue = $schedule->cadence()->nextDueUtcAfter($this->scheduleClock->now());
        $this->scheduleRepository->advanceNextDue($id, $nextDue)->log($this->resultHandler, __METHOD__);
        $this->logger->verbose(sprintf(
            'Re-enabled "%s" was %s; cadence restarted from now (next run %s UTC).',
            LogText::name($schedule->scheduleName),
            $dueTs === null ? 'carrying an unusable due time' : 'overdue from before it was disabled',
            $nextDue,
        ), LogCategory::forClass(self::class));
    }

    public function delete(Request $request): Response
    {
        $id = $request->getIntInput('id', 0);
        if ($id < 1) {
            $this->logger->notice('delete missing id.', LogCategory::forClass(self::class));
            return $this->errorList($request, 'Invalid schedule ID.');
        }
        // Read the name while the row exists, because the event has to say which one.
        $doomed = $this->scheduleRepository->getById($id)->log($this->resultHandler, __METHOD__);
        $doomedName = $doomed->isSuccess() ? $doomed->getValue()->scheduleName : '';

        // The repository scopes DELETE to user schedules, so a system row cannot be
        // removed.
        $deleted = $this->scheduleRepository->delete($id)->log($this->resultHandler, __METHOD__);
        if ($deleted->isFailure()) {
            return $this->errorList($request, 'Schedule could not be deleted.');
        }

        if ($doomedName !== '') {
            $this->eventRecorder->record(EventType::ScheduleChanged, sprintf('Removed the schedule "%s".', $doomedName));
        }

        return Response::html($this->renderList(self::listsSystem($request)));
    }

    /**
     * Record a change to an existing schedule, named by the schedule rather than by its
     * id. Silent when the row cannot be read: a history entry is never worth failing a
     * save the user already made.
     */
    private function recordScheduleChange(int $id, string $sentenceFormat): void
    {
        $scheduleResult = $this->scheduleRepository->getById($id)->log($this->resultHandler, __METHOD__);
        if ($scheduleResult->isFailure()) {
            return;
        }

        $this->eventRecorder->record(
            EventType::ScheduleChanged,
            sprintf($sentenceFormat, $scheduleResult->getValue()->scheduleName),
        );
    }

    public function runNow(Request $request): Response
    {
        $id = $request->getIntInput('id', 0);
        if ($id < 1) {
            $this->logger->notice('runNow missing ID.', LogCategory::forClass(self::class));
            return $this->errorList($request, 'Invalid schedule ID.');
        }

        $scheduleResult = $this->scheduleRepository->getById($id)->log($this->resultHandler, __METHOD__);
        if ($scheduleResult->isFailure()) {
            return $this->errorList($request, self::unreadSchedule($scheduleResult));
        }
        $schedule = $scheduleResult->getValue();

        $launchResult = $this->scheduleLauncher->launch($schedule, ScheduledTaskLauncher::TRIGGER_MANUAL)->asAnswer()->log($this->resultHandler, __METHOD__);
        if ($launchResult->isFailure()) {
            return $this->errorList($request, 'Failed to run schedule: ' . ReaderMessage::of($launchResult));
        }

        // Realign next_due from now and stamp the run when a job was actually launched.
        $nextDue = $schedule->cadence()->nextDueUtcAfter($this->scheduleClock->now());
        $jobId = $launchResult->getValue();
        if ($jobId > 0) {
            $marked = $this->scheduleRepository->markFired($id, $nextDue, $jobId)->log($this->resultHandler, __METHOD__);
        } else {
            $marked = $this->scheduleRepository->advanceNextDue($id, $nextDue)->log($this->resultHandler, __METHOD__);
        }
        if ($marked->isFailure()) {
            return $this->errorList($request, 'Schedule run state could not be updated.');
        }

        return Response::html($this->renderList(self::listsSystem($request)));
    }

    // Helpers

    /** @param Result<mixed> $read */
    private static function unreadSchedule(Result $read): string
    {
        return $read->isFileNotFoundFailure() ? 'This schedule no longer exists.' : 'The schedule could not be read. The log has the reason.';
    }

    /** Whether the page that posted lists the system schedules, so its own list answers. */
    private static function listsSystem(Request $request): bool
    {
        return $request->getStringInput('list') === self::SYSTEM_LIST;
    }

    /**
     * One page's list section with the scheduler status, and `$error` shown above it.
     */
    private function renderList(bool $system, string $error = ''): string
    {
        $schedulesResult = $this->scheduleRepository->listAll()->log($this->resultHandler, __METHOD__);
        $schedules = $schedulesResult->isSuccess() ? $schedulesResult->getValue() : [];

        $automaticIntervals = $this->automaticInterval->resolveEligible($schedules);

        return $this->viewRenderer->render('partials/settings/schedules/schedule-list.php', [
            'system'             => $system,
            'schedules'          => $schedules,
            'automaticIntervals' => $automaticIntervals,
            'lease'              => $this->backgroundLease(),
            'staleSeconds'       => SettingsRegistry::BACKGROUND_STALE_SECONDS,
            'runMissedOnStartup' => $this->runMissedOnStartup(),
            'writingTasks'       => $this->writingTaskMap(),
            'skipNotes'          => $this->skipNotes($schedules),
            'needNotes'          => $this->unschedulable->connectionReasons($schedules),
            'offNotes'           => $this->unschedulable->turnedOffReasons($schedules),
            'taskLabels'         => $this->taskLabelMap(),
            'scheduleNow'        => $this->scheduleClock->now(),
            'csrfToken'          => $this->csrfService->ensureSessionToken(),
            'error'              => $error !== '' ? $error : ($schedulesResult->isFailure() ? ReaderMessage::of($schedulesResult) : ''),
        ]);
    }

    /**
     * Schedule id to why the scheduler skips that row now, for a connection's own tag sync
     * whose connection is disabled or deleted, and for a schedule whose preset or own options set
     * an option its task refuses on a schedule. A schedule whose task needs a connection that no
     * usable one serves says so from `needNotes`, whose menu offers no Run Now. A schedule of a
     * retired task is off, and its row says so from the turned-off sentences instead. Read Detailed
     * MediaInfo says when it waits for memory, on a server that holds too few runs. A failed
     * read shows no sentence, because the rows are still right without it.
     *
     * @param list<Schedule> $schedules
     * @return array<int, string>
     */
    private function skipNotes(array $schedules): array
    {
        $reasons = $this->tagSyncSkips->reasons()->log($this->resultHandler, __METHOD__);

        $waits = [];
        foreach ($schedules as $schedule) {
            if ($schedule->systemKey === ScheduleSeeder::READ_DETAILED_MEDIAINFO && $this->backgroundRoom->isWaiting($schedule->taskKey)) {
                $waits[$schedule->id] = 'Waits until another task leaves enough memory for it.';
            }
        }

        return ($reasons->isSuccess() ? $reasons->getValue() : []) + $this->unschedulable->optionReasons($schedules) + $waits;
    }

    /**
     * A map of task key to whether that task writes the user's files.
     *
     * A row says so when library access refuses the task, because a schedule is a stored
     * intent that stays valid and would otherwise sit there naming a next run that cannot
     * happen. It is read per request rather than memoized, for the reason
     * {@see runMissedOnStartup()} gives.
     *
     * @return array<string, bool>
     */
    private function writingTaskMap(): array
    {
        $map = [];
        foreach ($this->taskRegistry->all() as $key => $definition) {
            $map[$key] = $definition->writesFiles();
        }
        return $map;
    }

    /**
     * Task key to label for every registered task, so the Edit Schedule dialog names a task its
     * picker no longer offers, such as one that can no longer run on a schedule.
     *
     * @return array<string, string>
     */
    private function taskLabelMap(): array
    {
        $map = [];
        foreach ($this->taskRegistry->all() as $key => $definition) {
            $map[$key] = $definition->getLabel();
        }
        return $map;
    }

    /**
     * The background runner's lease. It is what fires schedules, so its heartbeat is the
     * scheduler state the page reports.
     */
    private function backgroundLease(): ?ProcessLeaseStatus
    {
        $leaseResult = $this->leaseRepository->read(LeaseRole::Background)->log($this->resultHandler, __METHOD__);
        $lease = $leaseResult->isSuccess() ? $leaseResult->getValue() : null;

        return $lease instanceof ProcessLeaseStatus ? $lease : null;
    }

    /**
     * Render the compact backup-schedule card. Resolves the seeded backup
     * schedule by system_key; a lookup failure degrades to an empty card
     * carrying the supplied (or a generic) error, never a hard 500.
     */
    private function renderBackupCard(string $error = ''): string
    {
        $scheduleResult = $this->scheduleRepository->getBySystemKey(self::BACKUP_SYSTEM_KEY)
            ->log($this->resultHandler, __METHOD__);
        $schedule = $scheduleResult->isSuccess() ? $scheduleResult->getValue() : null;
        if ($schedule === null && $error === '') {
            $error = 'Backup schedule unavailable.';
        }

        return $this->viewRenderer->render('partials/backup-schedule-card.php', [
            'schedule' => $schedule,
            'error'    => $error,
        ]);
    }

    /**
     * A refused row action, answered with the whole list and the reason above it.
     *
     * The kebab swaps its answer into `#schedules-list`, so the rows are read again rather
     * than replaced by an empty list.
     */
    private function errorList(Request $request, string $message): Response
    {
        $this->logger->notice($message, LogCategory::forClass(self::class));
        return Response::html($this->renderList(self::listsSystem($request), $message));
    }

    /**
     * A refused save from the schedule dialog, as the 400 JSON the dialog's settle reads.
     *
     * `settleModalFormRequest()` keeps the dialog open and shows the error, and HTMX swaps no
     * error response into the list or the backup card, which is how the connection and
     * library dialogs refuse a save.
     */
    private function refusal(string $message): Response
    {
        $this->logger->notice($message, LogCategory::forClass(self::class));
        return Response::json(['ok' => false, 'error' => $message], 400);
    }

    /**
     * The cadence the schedule dialog posted. A weekly one takes the checked `run_weekdays[]`, a
     * monthly one `run_month_day`, and a days one `start_date`, which is today in the schedules'
     * zone when the dialog sent none it could read. A weekly or monthly cadence runs once on each
     * of its days, so its interval is 1 whatever number the hidden interval field still holds.
     */
    private function cadenceFromRequest(Request $request): ScheduleCadence
    {
        $unit = trim($request->getStringInput('interval_unit'));
        if (!ScheduleCadence::isValidUnit($unit)) {
            $unit = ScheduleCadence::UNIT_DAYS;
        }
        $value = ScheduleCadence::isCalendarUnit($unit) ? 1 : max(1, $request->getIntInput('interval_value', 1));
        $anchor = ScheduleCadence::normalizeAnchorTime($request->getStringInput('anchor_time'));
        $runDays = match ($unit) {
            ScheduleCadence::UNIT_WEEKS => ScheduleCadence::normalizeRunDays($unit, implode(',', Cast::toStringListFromScalarOrArray($request->getInputParam('run_weekdays')))),
            ScheduleCadence::UNIT_MONTHS => ScheduleCadence::normalizeRunDays($unit, $request->getStringInput('run_month_day')),
            default => null,
        };
        $startDate = $unit === ScheduleCadence::UNIT_DAYS
            ? ScheduleCadence::normalizeStartDate($request->getStringInput('start_date')) ?? $this->scheduleClock->now()->format('Y-m-d')
            : null;

        return new ScheduleCadence($value, $unit, $anchor, $runDays, $startDate);
    }

    /** @return list<string> */
    private function parseTargetPaths(string $raw): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $raw);
        if ($lines === false) {
            return [];
        }
        $paths = [];
        foreach ($lines as $line) {
            $path = trim($line);
            if ($path !== '') {
                $paths[] = $path;
            }
        }
        return $paths;
    }

    /** @return list<int> */
    private function parsePresetIds(Request $request): array
    {
        $raw = $request->getInputParam('preset_ids');
        $values = is_array($raw) ? $raw : [$raw];
        $parts = [];
        foreach ($values as $value) {
            array_push($parts, ...(is_string($value) ? explode(',', $value) : [$value]));
        }

        return Cast::toPositiveIntList($parts, unique: true, digitsOnly: true);
    }

    /**
     * Preset options for the dropdown, each labeled "name (task label)" and carrying its task.
     *
     * @return list<array<string, string>>
     */
    private function presetOptions(): array
    {
        $result = $this->taskPresetRepository->listAll()->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return [];
        }
        $options = [];
        foreach ($result->getValue() as $preset) {
            $task = $this->taskRegistry->nameOf($preset->taskKey);
            $options[] = [...TaskPresetMenuOption::of($preset, $preset->presetName . ' (' . $task . ')'), 'taskKey' => $preset->taskKey];
        }
        return $options;
    }
}
