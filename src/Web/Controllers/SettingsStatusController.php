<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Backup\BackupService;
use App\Backup\WaitingRestore;
use App\Config\AppDataRoot;
use App\Config\Writing\ConfigJsonStore;
use App\Connections\Registry\ProviderProjectKeys;
use App\Core\AppVersion;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Diagnostics\DirectorySizeReport;
use App\Core\Health\HealthIssue;
use App\Core\Health\SystemHealthService;
use App\Core\Logging\BootErrorLog;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Notices\NoticeKind;
use App\Core\Notices\NoticeRepository;
use App\Core\Platform\HostSystem;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\Library\Health\BulkDeletionGuardHealthCheck;
use App\Realtime\Mercure\MercureSettings;
use App\Realtime\Mercure\MercureTopics;
use App\Scheduling\Models\Schedule;
use App\Scheduling\ScheduleRepository;
use App\Tasks\Execution\FailedTaskAlertRuns;
use App\Tasks\Execution\HealthDismissReview;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\InstallUpdateSystemTask;
use App\Tasks\System\MeasureFolderSizesSystemTask;
use App\Tasks\System\UpdateCheckSystemTask;
use App\Tools\Provisioning\HostPackageManager;
use App\Updates\UpdateAvailability;
use App\Updates\UpdateService;
use App\Updates\UpdateSettings;
use App\Web\About\ProjectCredits;
use App\Web\Config\Icon;
use App\Web\Http\JsonResponseHeader;
use App\Web\Http\QueuedReadEvent;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\StatusCallout;
use App\Web\Presenters\TaskLaunchNotice;
use App\Web\Presenters\ViewEscape;
use App\Web\Security\CsrfService;
use App\Web\Security\RelayedVisitors;
use App\Web\Services\HeldLibrariesAnswers;
use App\Web\Setup\SetupWebhookPortMove;
use App\Web\Templating\ViewRenderer;

/**
 * The Status settings page, which describes this instance and answers what Sonarr's own
 * Status page answers. It carries the health list, the version identity of the app, the
 * database schema and the config schema, the runtime facts of PHP, SQLite, server mode and
 * OS, and the storage facts of the database path and size, the backup directory and the
 * latest backup.
 *
 * Everything except the health section is display-only. Five actions live here.
 * {@see clearBootErrors()} resolves the boot-error log rather than dismissing it,
 * {@see dismissHealth()} acknowledges a dismissable occurrence, {@see cancelRestore()}
 * removes a restore that waits for the next start, {@see settleHeldLibraries()} ends a held
 * removal of libraries, and {@see updateSetupWebhooks()} moves the webhooks Setup added to the port
 * a person changed. Without a way to clear a
 * startup error, a fault fixed months ago keeps the topbar badge red forever, which is how
 * a badge stops being read.
 */
class SettingsStatusController
{
    /** The system schedule that checks for updates once a day, as ScheduleSeeder seeds it. */
    private const string UPDATE_CHECK_SYSTEM_KEY = 'update-check';

    public function __construct(
        private readonly MainDatabase           $mainDatabase,
        private readonly BackupService             $backupService,
        private readonly ViewRenderer              $viewRenderer,
        private readonly CsrfService               $csrfService,
        private readonly MercureSettings           $mercureSettings,
        private readonly ResultHandler             $resultHandler,
        private readonly ByteFormatter             $byteFormatter,
        private readonly DirectorySizeReport       $directorySizeReport,
        private readonly SystemHealthService       $systemHealth,
        private readonly NoticeRepository          $notices,
        private readonly BootErrorLog              $bootErrorLog,
        private readonly UpdateService             $updates,
        private readonly UpdateSettings            $updateSettings,
        private readonly TaskHandler               $taskHandler,
        private readonly HostPackageManager        $packageManager,
        private readonly FailedTaskAlertRuns       $alertRuns,
        private readonly TaskRegistry $taskRegistry,
        private readonly WaitingRestore $waitingRestore,
        private readonly HeldLibrariesAnswers $heldLibraries,
        private readonly SetupWebhookPortMove $webhookPortMove,
        private readonly LoggerInterface $logger,
        private readonly ScheduleRepository $schedules,
        private readonly RelayedVisitors $relayedVisitors = new RelayedVisitors(),
    ) {}

    /**
     * GET /settings/status renders the page.
     */
    public function index(Request $request): Response
    {
        $db = $this->mainDatabase->getDb();
        $dbPath = $this->mainDatabase->getDatabasePath();
        $dbSize = is_file($dbPath) ? (int) filesize($dbPath) : 0;

        // This is the latest backup line: the newest backup a restore takes, so "None" here
        // means no restorable backup exists.
        $latestResult = $this->backupService->latestRestorable()->log($this->resultHandler, __METHOD__);
        $latestBackup = $latestResult->isSuccess() ? $latestResult->getValue() : null;

        $sqliteVersion = \SQLite3::version();

        $content = $this->viewRenderer->render('pages/settings/status.php', [
            'appVersion'          => AppVersion::display(),
            'appChannel'          => AppVersion::CHANNEL,
            // Handed over raw, and turned into "dev" by the view rather than here. These
            // are empty in a checkout and stamped by the packaging scripts, so PHPStan
            // folds the constants (treatPhpDocTypesAsCertain is off) and a `=== ''` test
            // in this file would be reported as an impossible condition. The view reads
            // them back as ordinary runtime strings, where the comparison is legal, which
            // is the route the channel's "stable" fallback takes.
            'appBuild'            => AppVersion::build(),
            'appCommit'           => AppVersion::commit(),
            // A checkout carries no keys either, and its "dev" build already says what it is.
            'appWithoutProviderKeys' => AppVersion::isPackaged() && (ProviderProjectKeys::theMovieDb() === '' || ProviderProjectKeys::theTvdb() === ''),
            'dbSchemaVersion'     => (int) $db->querySingle('PRAGMA user_version'),
            // The number the running code expects. Shown beside the live one because a
            // bare "v54" means something only to a reader who knows what it should be,
            // which makes a stuck migration invisible on the one page that displays the
            // evidence for it.
            'expectedSchemaVersion' => SchemaMigrator::SCHEMA_VERSION,
            'configSchemaVersion' => ConfigJsonStore::SCHEMA_VERSION,
            'phpVersion'          => PHP_VERSION,
            'phpSapi'             => PHP_SAPI,
            'sqliteVersion'       => $sqliteVersion['versionString'],
            // On Windows this is the edition and build of Windows' own About page, which
            // HostSystem says why PHP cannot be asked for.
            'os'                  => HostSystem::label(),
            // The name alone for the page subtitle, where the release and the
            // architecture would crowd out the version beside it.
            'osName'              => HostSystem::name(),
            'dataRoot'            => AppDataRoot::resolve(),
            'visitorRelay'        => $this->relayedVisitors->relayName(),
            'dbPath'              => $dbPath,
            'dbSizeLabel'         => $this->byteFormatter->format($dbSize),
            'backupDir'           => $this->backupService->getBackupDir(),
            'latestBackupName'    => $latestBackup->backupName ?? '',
            'latestBackupAt'      => $latestBackup->createdAt ?? '',
            // The stored measurement, never a live walk: the trash directory alone can be
            // terabytes on a media filesystem, and a page render must not go looking.
            // Null until the Clean Up Tabularr Data task has run once, which the view says plainly
            // rather than showing zeroes. Sizes arrive pre-formatted, like dbSizeLabel
            // above, because the view renders strings and never builds a formatter of its
            // own.
            'directorySizes'      => $this->directorySizeRows($directorySizesUnread),
            // A report that is there but does not read is not a measurement still to come, so
            // the section says it could not be read, as the Trash folder's Not checked row does.
            'directorySizesUnread' => $directorySizesUnread,
            'healthSectionHtml'   => $this->renderHealthSection(),
            'updateCardHtml'      => $this->renderUpdateCard(),
        ]);

        $html = $this->viewRenderer->render('layout.php', [
            'pageTitle'  => 'Status',
            'activeNav'  => 'status',
            'contentHtml'    => $content,
            'csrfToken'  => $this->csrfService->ensureSessionToken(),
            // The webhook jobs Update Webhooks starts end on their own topic, and the health section
            // draws itself again each time one ends.
            'mercureUrl' => $this->mercureSettings->subscribeUrl([MercureTopics::tasks(), MercureTopics::mem(), MercureTopics::setupWebhooks()]),
        ]);

        return Response::html($html);
    }

    /** GET /settings/about: the projects the app is built on, the ones it learned from, and its licenses. */
    public function about(Request $request): Response
    {
        return Response::html($this->viewRenderer->render('layout.php', [
            'pageTitle'   => 'About',
            'activeNav'   => 'about',
            'contentHtml' => $this->viewRenderer->render('pages/settings/about.php', []),
            'csrfToken'   => $this->csrfService->ensureSessionToken(),
            'mercureUrl'  => $this->mercureSettings->subscribeUrl([MercureTopics::tasks(), MercureTopics::mem()]),
        ]));
    }

    /**
     * GET /settings/about/notices: the `THIRD-PARTY-NOTICES.txt` at the root of this install,
     * as plain text. A checkout and every package carry it, so a missing file answers 404.
     */
    public function notices(Request $request): Response
    {
        $path = dirname(__DIR__, 3) . '/' . ProjectCredits::NOTICES_FILE;
        if (!is_file($path)) {
            return Response::html(StatusCallout::error('This install has no ' . ProjectCredits::NOTICES_FILE . '.'), 404);
        }

        return Response::serveFile($path, 'text/plain; charset=UTF-8');
    }

    /**
     * POST /settings/status/clear-boot-errors discards the recorded startup errors and
     * swaps the health section back in.
     *
     * It returns the re-rendered section rather than redirecting, because the operator has
     * just read a stack trace on this page and bouncing them to the top of a reloaded
     * document is a poor reward for it.
     *
     * There is no cache to invalidate. {@see SystemHealthService} reads its checks live,
     * and the boot-error check is an `is_file()`, so the section this response renders
     * already reflects the cleared log, in this worker and every other.
     */
    public function clearBootErrors(Request $request): Response
    {
        $this->bootErrorLog->clear()->log($this->resultHandler, __METHOD__);

        return Response::html($this->refreshedHealthSection());
    }

    /**
     * POST /settings/status/dismiss-health acknowledges the current occurrence of a
     * dismissable health issue and swaps the health section, plus the topbar badge out of
     * band.
     *
     * The client sends the issue key only. The live fingerprint is read from
     * {@see SystemHealthService::issue()}, so a request cannot dismiss a future occurrence.
     * A missing, empty or sticky key is a no-op 200 that re-renders rather than a 400,
     * because a double-click after the first swap must not error. A task failure item also
     * settles its runs first, through {@see settleAlertRuns()}.
     */
    public function dismissHealth(Request $request): Response
    {
        $key = trim($request->getStringInput('key'));
        if ($key === '') {
            return Response::html($this->refreshedHealthSection());
        }

        $issue = $this->systemHealth->issue($key);
        if ($issue === null || !$issue->dismissable) {
            return Response::html($this->refreshedHealthSection());
        }

        $outcome = null;
        if ($this->alertRuns->covers($issue->key)) {
            $outcome = $this->settleAlertRuns($request, $issue->key, (int) $issue->fingerprint);
            if ($outcome['failed']) {
                return Response::html($this->refreshedHealthSection($outcome));
            }
        }

        $this->notices->dismiss(NoticeKind::Health, $issue->key, $issue->fingerprint)
            ->log($this->resultHandler, __METHOD__);

        return Response::html($this->refreshedHealthSection($outcome));
    }

    /**
     * POST /settings/status/cancel-restore removes the waiting restore the row showed, and swaps
     * the health section back in with what became of it. A start may have put it in place, or a
     * newer one may wait, since the page was rendered.
     */
    public function cancelRestore(Request $request): Response
    {
        $canceled = $this->waitingRestore->cancel($request->getStringInput('restore'))->log($this->resultHandler, __METHOD__);

        return Response::html($this->refreshedHealthSection(note: $canceled));
    }

    /**
     * POST /settings/status/update-setup-webhooks starts a background job for each app whose webhook
     * Setup added, which moves it to the port Tabularr serves now, and swaps the health section back in
     * at once. Each app's result shows in the section when its job ends.
     */
    public function updateSetupWebhooks(Request $request): Response
    {
        // Released before the jobs start, so no request of the same browser waits on this one.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $moved = $this->webhookPortMove->move()->log($this->resultHandler, __METHOD__);

        return Response::html($this->refreshedHealthSection(note: $moved));
    }

    /**
     * POST /settings/status/held-libraries settles the hold the row showed, and swaps the health
     * section back in with what became of it. A hold that changed since the page was drawn is shown
     * again as it is now.
     */
    public function settleHeldLibraries(Request $request): Response
    {
        $answer = $this->heldLibraries->answer($request)->log($this->resultHandler, __METHOD__);
        $queued = $answer->isSuccess() ? $answer->getValue() : [];
        $response = Response::html($this->refreshedHealthSection(note: $answer));
        $events = QueuedReadEvent::of('The libraries are settled', $queued, QueuedReadEvent::READ_LIBRARIES);

        return $events === [] ? $response : JsonResponseHeader::apply($response, $events, $this->logger);
    }

    /**
     * Reviews or keeps the runs a task failure item counted, before its dismissal moves the cursor.
     *
     * The upper bound is the fingerprint the page rendered, never above the live one, so a run
     * that failed after the render stays unreviewed. The dialog posts a `choice` and may ask to
     * remember it. A button with no dialog posts none, and the stored choice decides, with `Ask`
     * read as keep. A failed review leaves the item undismissed so the user can try again.
     *
     * @return array{choice: HealthDismissReview, count: int, remembered: bool, failed: bool}
     */
    private function settleAlertRuns(Request $request, string $key, int $liveFingerprint): array
    {
        $posted = HealthDismissReview::tryFrom($request->getStringInput('choice'));
        if ($posted === HealthDismissReview::Ask) {
            $posted = null;
        }
        if ($posted !== null && $request->getStringInput('remember') === '1') {
            $this->alertRuns->remember($posted)->log($this->resultHandler, __METHOD__);
        }
        $stored = $posted === null ? $this->alertRuns->storedChoice() : null;
        $choice = $posted ?? ($stored === HealthDismissReview::Review ? HealthDismissReview::Review : HealthDismissReview::Keep);
        $throughId = min(max(0, $request->getIntInput('fingerprint')), $liveFingerprint);

        $result = $choice === HealthDismissReview::Review
            ? $this->alertRuns->review($key, $throughId)->log($this->resultHandler, __METHOD__)
            : $this->alertRuns->runIds($key, $throughId)->log($this->resultHandler, __METHOD__);
        $count = 0;
        if ($result->isSuccess()) {
            $value = $result->getValue();
            $count = is_int($value) ? $value : count($value);
        }

        return [
            'choice'     => $choice,
            'count'      => $count,
            'remembered' => $stored !== null && $stored !== HealthDismissReview::Ask,
            'failed'     => $choice === HealthDismissReview::Review && $result->isFailure(),
        ];
    }

    /**
     * GET /partials/settings/update re-renders the update card.
     *
     * Reads persisted state only; it never fetches the feed. That is what lets it be a
     * plain GET the front end can fire whenever a check finishes, without an outbound HTTP
     * call ending up in the page's critical path.
     */
    /**
     * GET /partials/settings/status-health renders the health section again, which the page asks for
     * each time a webhook job of Update Webhooks ends.
     */
    public function healthPartial(Request $request): Response
    {
        return Response::html($this->refreshedHealthSection());
    }

    /**
     * GET /partials/topbar-health renders the top bar's health badge again, for a page that
     * stays open while a run fails or a run is reviewed.
     */
    public function topbarHealthPartial(Request $request): Response
    {
        return Response::html($this->viewRenderer->render('partials/topbar-health.php', [
            'healthIssues' => $this->systemHealth->issues(),
            'oob'          => false,
        ]));
    }

    public function updatePartial(Request $request): Response
    {
        return Response::html($this->renderUpdateCard());
    }

    /**
     * POST /partials/settings/check-update queues a check and hands back the banner.
     *
     * It is queued rather than performed, because a settings page that makes an outbound
     * request while rendering holds PHP's session lock for the round trip and freezes every
     * other tab in that browser. The banner carries the job id, which lets the page
     * correlate the Mercure progress events that follow. It is the contract the tool
     * install uses.
     */
    public function checkUpdate(Request $request): Response
    {
        return $this->launchUpdateTask(
            $request,
            $this->taskRegistry->keyFor(UpdateCheckSystemTask::class),
            'Checking for updates…',
            'The update check is queued.',
            'The update check could not be queued: ',
        );
    }

    /**
     * POST /partials/settings/apply-update queues the download, verify and install run.
     *
     * The pre-flight lives in the task, not here. This route's job is to start it and
     * return; every reason it might refuse (wrong platform, no feed, already current, a
     * release with no Windows artifact) is a sentence the task writes into a job the user
     * can read, and duplicating those checks here would give two places for them to
     * disagree.
     */
    public function applyUpdate(Request $request): Response
    {
        return $this->launchUpdateTask(
            $request,
            $this->taskRegistry->keyFor(InstallUpdateSystemTask::class),
            'Downloading and verifying the update…',
            'The update is queued.',
            'The update could not be queued: ',
        );
    }

    /** Queues a directory measurement and returns the job id for completion feedback. */
    public function measureFolderSizes(Request $request): Response
    {
        // The session lock is otherwise held for the whole request, and the queued
        // worker's first act is to load settings.
        // LibraryStatsController::libraryStatsRecalculate() closes it for the same reason.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $result = $this->taskHandler->launch([
            'task_key'        => $this->taskRegistry->keyFor(MeasureFolderSizesSystemTask::class),
            'trigger_source' => 'manual',
        ])->asAnswer()->log($this->resultHandler, __METHOD__);

        if ($result->isFailure()) {
            return Response::html($this->dirStatusHtml('The measurement could not be queued: ' . ReaderMessage::of($result), false));
        }

        $payload = $result->getValue();
        $jobId = is_array($payload) ? Cast::toInt($payload['job_id'] ?? 0) : 0;

        return Response::html($this->viewRenderer->render('partials/settings/directory-measure-status.php', [
            'jobId' => $jobId,
        ]));
    }

    /**
     * The shared launch: validate, queue, answer with the status banner.
     *
     * A rejected CSRF token answers 403, unlike the failures below it, which answer 200. A
     * rejected token is the request being thrown out rather than an answer to it, and the
     * front end relies on the status code, treating it as a transport failure through
     * `htmx:responseError` so the buttons re-arm instead of waiting for progress events
     * that never come.
     */
    private function launchUpdateTask(
        Request $request,
        string $taskKey,
        string $runningMessage,
        string $queuedMessage,
        string $failurePrefix,
    ): Response {
        $result = $this->taskHandler->launch([
            'task_key'        => $taskKey,
            'trigger_source' => 'manual',
            'options'        => [],
        ])->asAnswer()->log($this->resultHandler, __METHOD__);

        if ($result->isFailure()) {
            return Response::html($this->updateStatusHtml($failurePrefix . ReaderMessage::of($result), 'error'));
        }

        /** @var array<string, mixed> $payload */
        $payload = $result->getValue();
        $jobId = Cast::toInt($payload['job_id'] ?? 0);
        $state = TaskLaunchNotice::state($payload);

        return Response::html($this->updateStatusHtml($state === 'queued' ? $queuedMessage : $runningMessage, $state, $jobId));
    }

    /** The shared settings status banner, scoped to the update card. */
    private function updateStatusHtml(string $message, string $state, int $jobId = 0): string
    {
        return $this->viewRenderer->render('partials/settings-tools-status.php', [
            'message'  => $message,
            'isError'  => $state === 'error',
            'state'    => $state,
            'targetId' => 'update-status',
            'action'   => 'update',
            'jobId'    => $jobId,
        ]);
    }

    /**
     * The system schedule that checks for updates once a day, which the Scheduled Check row
     * describes, or null when it cannot be read and the row says the time is unknown.
     */
    private function dailyUpdateCheck(): ?Schedule
    {
        $scheduleResult = $this->schedules->getBySystemKey(self::UPDATE_CHECK_SYSTEM_KEY)->log($this->resultHandler, __METHOD__);
        $schedule = $scheduleResult->isSuccess() ? $scheduleResult->getValue() : null;

        return $schedule instanceof Schedule ? $schedule : null;
    }

    /**
     * The update card's inner HTML, rendered in one place so the page and the refresh
     * cannot disagree about what it looks like.
     */
    private function renderUpdateCard(): string
    {
        $status = $this->updates->status();

        return $this->viewRenderer->render('partials/settings/status/update-card.php', [
            'state'          => $status->state->value,
            'currentVersion' => $status->currentVersion,
            'latestVersion'  => $status->latestVersion,
            'channel'        => $status->channel,
            'checkedAt'      => $status->checkedAt,
            'notesUrl'       => $status->releaseNotesUrl(),
            'error'          => $status->error,
            'refusal'        => $status->refusal,
            'canApply'       => $status->canApply,
            'byHandOff'      => $status->appliesByHandOff,
            'manualUpdate'   => $this->packageManager->appUpdate($status->fileUrl, $status->fileSha256),
            'configured'     => $status->state !== UpdateAvailability::NotConfigured,
            'turnedOff'      => $this->updateSettings->isTurnedOff(),
            'feedHost'       => $this->updateSettings->feedHost(),
            // The pin decides whether No release listed points at Update Channel on the General
            // page, because a pinned channel is the usual reason a feed lists nothing for it.
            'channelPin'     => $this->updateSettings->pin(),
            'dailyCheck'     => $this->dailyUpdateCheck(),

            'csrfToken'      => $this->csrfService->ensureSessionToken(),
        ]);
    }

    /**
     * The stored directory measurement, with every number already turned into the string
     * the view prints.
     *
     * "at least" rather than a bare size when the walk stopped at its entry budget: the
     * figure is a lower bound, and presenting it as a total would be the one dishonest
     * thing this panel could do.
     *
     * `share` is the directory's size as a whole percentage of the largest one, for the
     * bar the table draws beside each row, so the trash at hundreds of gigabytes reads
     * without the numbers. The largest is 100 and an empty directory 0.
     *
     * `$unread` is set true when the report is there but does not read, which is not the same
     * as a report never written.
     *
     * @param-out bool $unread
     * @return array{measured_at: int, directories: list<array{key: string, label: string, path: string, sizeLabel: string, filesLabel: string, share: int}>}|null
     */
    private function directorySizeRows(?bool &$unread = null): ?array
    {
        $report = $this->directorySizeReport->read($problem);
        $unread = $report === null && $problem !== null;
        Result::success($problem ?? '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);
        if ($report === null) {
            return null;
        }

        $largest = 0;
        foreach ($report['directories'] as $entry) {
            $largest = max($largest, $entry['bytes']);
        }

        $rows = [];
        foreach ($report['directories'] as $entry) {
            $rows[] = [
                'key'        => $entry['key'],
                'label'      => $entry['label'],
                'path'       => $entry['path'],
                'sizeLabel'  => ($entry['complete'] ? '' : 'at least ')
                    . $this->byteFormatter->format($entry['bytes']),
                // This is the whole phrase, noun included, because the raw count is in
                // scope only here. The view would otherwise append " files" and print
                // "1 files" for a directory holding one.
                'filesLabel' => CountFormatter::withNoun($entry['files'], 'file', 'files'),
                'share'      => $largest > 0 ? (int) round($entry['bytes'] * 100 / $largest) : 0,
            ];
        }

        return ['measured_at' => $report['measured_at'], 'directories' => $rows];
    }

    /**
     * The health section on its own, for the initial page render. It is the whole
     * `<section>`, header included, because the header's sentence counts the items.
     *
     * It omits the out-of-band badge {@see refreshedHealthSection} appends. layout.php has
     * already rendered the real `#topbar-health` in the corner, and shipping a second copy
     * inside the page puts a duplicate id in the document. The out-of-band marker is inert
     * on a full navigation, so the spare node would sit inside the page where nothing
     * swaps it. A dismissal passes what it did to the runs, which the section states.
     *
     * @param array{choice: HealthDismissReview, count: int, remembered: bool, failed: bool}|null $dismissOutcome
     * @param Result<mixed>|null $note What an action other than a dismissal did, which the section states.
     */
    private function renderHealthSection(?array $dismissOutcome = null, ?Result $note = null): string
    {
        $report = $this->systemHealth->report();
        $issues = $report->issues;
        // What the last Update Webhooks did shows until another action says something, so a person
        // who left the page while its apps were asked reads each result when they come back.
        $note ??= $this->webhookPortMove->outcome();

        return $this->viewRenderer->render('partials/settings/status/health.php', [
            'healthIssues'    => $issues,
            'healthDismissed' => $report->dismissed,
            'bootErrorPath' => $this->bootErrorLog->path(),
            'bootErrorTail' => $this->bootErrorLog->tail(),
            // Handed over as the raw mtime. DateFormatter takes an int timestamp
            // directly, so the view can render it under the user's date-format and
            // timezone settings without this controller pre-formatting anything.
            'bootErrorAt'   => $this->bootErrorLog->lastWrittenAt() ?? 0,
            'csrfToken'     => $this->csrfService->ensureSessionToken(),
            'alertRunCounts' => $this->alertRunCounts($issues),
            'dismissOutcome' => $dismissOutcome,
            'heldPanel'      => array_any($issues, static fn(HealthIssue $issue): bool => $issue->key === BulkDeletionGuardHealthCheck::KEY) ? $this->heldLibraries->panel() : null,
            'actionNote'     => $note === null ? '' : ReaderMessage::of($note),
            'actionFailed'   => $note?->isFailure() ?? false,
        ]);
    }

    /**
     * The run count of each task failure item whose dismiss button asks first, keyed by item.
     *
     * A key with no entry dismisses at once, because the stored choice already answers.
     *
     * @param list<\App\Core\Health\HealthIssue> $issues
     * @return array<string, int>
     */
    private function alertRunCounts(array $issues): array
    {
        if ($this->alertRuns->storedChoice() !== HealthDismissReview::Ask) {
            return [];
        }

        $counts = [];
        foreach ($issues as $issue) {
            if (!$issue->dismissable || !$this->alertRuns->covers($issue->key)) {
                continue;
            }
            $ids = $this->alertRuns->runIds($issue->key, (int) $issue->fingerprint)->log($this->resultHandler, __METHOD__);
            $counts[$issue->key] = $ids->isSuccess() ? count($ids->getValue()) : 0;
        }

        return $counts;
    }

    /**
     * The health section plus an OOB copy of the topbar badge, for the HTMX swaps.
     *
     * The badge rides along so a dismiss or a Clear that empties the list does not leave a
     * stale corner count until the next full navigation. Only a swap can use it: HTMX acts
     * on `hx-swap-oob` in a RESPONSE, so the same markup in a whole-document render is
     * nothing but a duplicate id.
     *
     * @param array{choice: HealthDismissReview, count: int, remembered: bool, failed: bool}|null $dismissOutcome
     * @param Result<mixed>|null $note
     */
    private function refreshedHealthSection(?array $dismissOutcome = null, ?Result $note = null): string
    {
        return $this->renderHealthSection($dismissOutcome, $note) . $this->viewRenderer->render('partials/topbar-health.php', [
            'healthIssues' => $this->systemHealth->issues(),
            'oob'          => true,
        ]);
    }

    /** The one-line status fragment the settings pages swap into a `.dir-status` slot. */
    private function dirStatusHtml(string $message, bool $ok): string
    {
        $icon = $ok ? Icon::ActionSucceeded : Icon::StatusNegative;

        return '<span class="' . ($ok ? 'dir-status--ok' : 'dir-status--error') . '">'
            . '<i class="' . $icon->classes() . '"></i> '
            . ViewEscape::escape($message)
            . '</span>';
    }
}
