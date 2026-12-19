<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Auth\UserRepository;
use App\Backup\BackupService;
use App\Backup\LibraryList\LibraryListArchive;
use App\Backup\LibraryList\LibraryListFolder;
use App\Backup\RestoreReportService;
use App\Backup\SetAsideFiles;
use App\Backup\SetAsideFolder;
use App\Backup\SettingsBundle\SettingsBundleService;
use App\Backup\SupportExport\SupportExportFiles;
use App\Backup\SupportExport\SupportLogExportService;
use App\Core\Events\EventRecorder;
use App\Core\Events\EventType;
use App\Core\Http\RequestJson;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Realtime\Mercure\Events\TaskProgressEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\BackUpDatabaseSystemTask;
use App\Tasks\System\CreateSupportExportSystemTask;
use App\Tasks\System\DatabaseOptimizeSystemTask;
use App\Tasks\System\LibraryListExportSystemTask;
use App\Tasks\System\SupportLogsExportSystemTask;
use App\Web\Http\ApiResponder;
use App\Web\Http\JsonResponseHeader;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\TaskLaunchNotice;
use App\Web\Security\AuthPolicyFactory;
use App\Web\Security\CurrentPasswordCheck;
use App\Web\Security\DownloadTicket;
use App\Web\Security\KnownBrowser;
use App\Web\Security\NetworkAccessGuard;
use App\Web\Security\PlainHttpVisitor;
use App\Web\Services\DatabaseStorageService;
use App\Web\Services\SupportExportListing;
use App\Web\Templating\ViewRenderer;

/**
 * Handles the "settings data in/out & maintenance" tools split out of
 * SettingsController: system backup create/restore/list, database optimize,
 * and the settings bundle export/import. All of these share the
 * `settings-tools-status.php` partial and the same handful of collaborators.
 *
 * The bundle format lives in {@see SettingsBundleService}, and this controller adapts it
 * to HTTP. That split matters, because a copy each of the export shape and the import loop
 * in the JSON API and the HTMX dialog drifts until a bundle produced by one is half-ignored
 * by the other.
 *
 * @phpstan-import-type BundleSummary from SettingsBundleService
 */
class SettingsBackupController
{
    /** The label a restore outcome event carries. A restore is not a task run and has no task key. */
    private const string RESTORE_LABEL = 'Database Restore';

    /** The most backups the history table lists. */
    private const int BACKUP_LIST_ROWS = 100;

    /** Shown when an encrypted export is asked for without the current password. */
    private const string CURRENT_PASSWORD_FOR_EXPORT = "Type the current password to export Secrets or This Machine's Settings.";

    /** Shown when a backup download is asked for without the current password. */
    private const string CURRENT_PASSWORD_FOR_DOWNLOAD = 'Type the current password to download a backup.';

    /**
     * The answer for a support file that is not in the support folder now, because a newer
     * export replaced it or the folder was removed, which names the button that writes a new one.
     */
    private const string SUPPORT_FILE_GONE = 'That support file is gone from the support folder. Choose %s in the ' . NameMark::OPEN . 'Support' . NameMark::CLOSE . ' section of the ' . NameMark::OPEN . 'Logs' . NameMark::CLOSE . ' page in ' . NameMark::OPEN . 'Settings' . NameMark::CLOSE . ' to write a new one.';

    /** The refusal of a support export download without the current password while sign-in is on. */
    private const string CURRENT_PASSWORD_FOR_SUPPORT_DOWNLOAD = 'Type the current password to download a support export.';

    /** Shown when an encrypted import is asked for without the current password. */
    private const string CURRENT_PASSWORD_FOR_IMPORT = "Type the current password to import Secrets or This Machine's Settings.";

    public function __construct(
        private readonly ViewRenderer          $viewRenderer,
        private readonly ResultHandler         $resultHandler,
        private readonly BackupService         $backupService,
        private readonly TaskHandler           $taskHandler,
        private readonly MercurePublisher      $mercurePublisher,
        private readonly LoggerInterface       $logger,
        private readonly SettingsBundleService $settingsBundleService,
        private readonly DatabaseStorageService $databaseStorageService,
        private readonly ByteFormatter         $byteFormatter,
        private readonly RestoreReportService  $restoreReportService,
        private readonly EventRecorder         $eventRecorder,
        private readonly TaskRegistry $taskRegistry,
        private readonly NetworkAccessGuard $networkAccessGuard,
        private readonly LibraryListArchive $libraryListArchive,
        private readonly LibraryListFolder $libraryListFolder,
        private readonly PlainHttpVisitor $plainHttpVisitor,
        private readonly CurrentPasswordCheck $currentPasswordCheck,
        private readonly KnownBrowser $knownBrowser,
        private readonly UserRepository $userRepository,
        private readonly AuthPolicyFactory $authPolicyFactory,
        private readonly DownloadTicket $downloadTicket,
        private readonly SupportExportFiles $supportExportFiles,
        private readonly SupportExportListing $supportExportListing,
        private readonly SetAsideFiles $setAsideFiles,
    ) {}

    /**
     * GET /partials/settings/set-aside-files draws the files Tabularr set aside, or an empty,
     * hidden card when there are none.
     */
    public function setAsideFilesPartial(Request $request): Response
    {
        return Response::html($this->renderSetAsideFiles(''));
    }

    /**
     * POST /ui/settings/set-aside-files/delete deletes the set-aside file that `folder` and
     * `name` name, with its sidecars, and draws the list again, with the reason above it when
     * the file was not deleted.
     */
    public function setAsideFileDeletePartial(Request $request): Response
    {
        $folder = SetAsideFolder::tryFrom($request->getStringInput('folder'));
        $name = $request->getStringInput('name');
        $deleted = $folder === null
            ? Result::invalidArgumentFailure(LogText::name($name) . ' is not a file that Tabularr set aside, so it was not deleted.')
                ->withCategory(LogCategory::forClass(self::class))
            : $this->setAsideFiles->delete($folder, $name);
        $deleted = $deleted->log($this->resultHandler, __METHOD__);

        return Response::html($this->renderSetAsideFiles($deleted->isFailure() ? ReaderMessage::of($deleted) : ''));
    }

    private function renderSetAsideFiles(string $problem): string
    {
        return $this->viewRenderer->render('partials/settings/backups/set-aside-files.php', [
            'files'   => $this->setAsideFiles->all(),
            'problem' => $problem,
        ]);
    }

    /**
     * GET /ui/settings/export
     *
     * `groups` (comma-separated, or repeated) narrows the bundle; omit it for the default
     * set. `download=1` asks for a save-as attachment, and without it the body is the same
     * JSON served inline so the Export dialog can show it.
     *
     * The body is the import payload, with no API envelope, so a downloaded file
     * round-trips back through the importer.
     */
    public function export(Request $request): Response
    {
        $result = $this->settingsBundleService->exportBundle(self::requestedGroups($request))->asAnswer()
            ->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->warning('export failed error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return ApiResponder::error(ReaderMessage::of($result), 500, 'settings_export_failed');
        }

        $response = Response::json($result->getValue());

        return $request->getBoolQuery('download')
            ? $response->withHeader('Content-Disposition', 'attachment; filename="' . self::exportFilename() . '"')
            : $response;
    }

    /**
     * POST /ui/settings/export writes the encrypted file for moving to a new installation.
     *
     * It is a POST so the password rides the body rather than a URL a log keeps. `sealed`
     * names the sealed groups and `groups` the shareable ones, as on the GET.
     */
    public function exportSealed(Request $request): Response
    {
        $password = $request->getStringInput('password');
        if ($password !== $request->getStringInput('password_confirm')) {
            $this->logger->notice('exportSealed refused: the two passwords differ.', LogCategory::forClass(self::class));
            return ApiResponder::error('The two passwords differ.', 400, 'validation_error');
        }
        $sealed = self::listInput($request, 'sealed');
        $refusal = $this->currentPasswordCheck->refusal($request, self::CURRENT_PASSWORD_FOR_EXPORT);
        if ($refusal !== null) {
            $this->logger->notice('exportSealed refused: ' . $refusal, LogCategory::forClass(self::class));
            return ApiResponder::error($refusal, 403, 'current_password_needed');
        }
        $result = $this->settingsBundleService->exportSealedBundle(self::requestedGroups($request), $sealed, $password)->asAnswer()
            ->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->notice('exportSealed refused error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return ApiResponder::error(ReaderMessage::of($result), 400, 'settings_export_failed');
        }
        $this->logger->notice('Exported an encrypted settings file with ' . implode(', ', $sealed) . '.', LogCategory::forClass(self::class));

        // no-store, because the file holds the installation's credentials, sealed or not.
        return Response::json($result->getValue())
            ->withHeader('Content-Disposition', 'attachment; filename="' . self::exportFilename('-encrypted') . '"')
            ->withHeader('Cache-Control', 'no-store');
    }

    /** POST /ui/settings/import */
    public function import(Request $request): Response
    {
        // Accept both a JSON body posted wholesale and a `bundle_json` form field, so the
        // API and the dialog hand the importer the same thing.
        $rawJson = trim($request->getStringInput('bundle_json'));
        $payload = $rawJson !== '' ? RequestJson::decodeValue($rawJson, $jsonError) : $request->getBodyParams();
        if (!is_array($payload)) {
            $this->logger->notice('import: the bundle is not valid JSON', LogCategory::forClass(self::class));

            return ApiResponder::error('Import JSON is invalid and could not be parsed.', 400, 'validation_error');
        }

        /** @var array<string, mixed> $payload */
        $refusal = $this->sealedImportRefusal($request, $payload);
        if ($refusal !== null) {
            return ApiResponder::error($refusal, 403, 'current_password_needed');
        }
        $result = $this->importBundle($request, $payload);
        if ($result->isFailure()) {
            $this->logger->notice('import failed error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return ApiResponder::error(ReaderMessage::of($result), 422, 'settings_import_failed');
        }

        /** @var array<string, mixed> $summary */
        $summary = $result->getValue();

        return ApiResponder::ok(['status' => 'imported', 'summary' => $summary]);
    }

    /**
     * POST /ui/settings/import/contents opens an encrypted file with `bundle_password` and
     * answers how much of each part it carries, so the import dialog can offer the parts
     * before anything is applied. It answers counts only.
     */
    public function importContents(Request $request): Response
    {
        $payload = RequestJson::decodeValue(trim($request->getStringInput('bundle_json')), $jsonError);
        if (!is_array($payload)) {
            $this->logger->notice('importContents: the file is not valid JSON', LogCategory::forClass(self::class));

            return ApiResponder::error('This is not a settings file, because its text is not valid JSON.', 400, 'validation_error');
        }

        /** @var array<string, mixed> $payload */
        $result = $this->settingsBundleService
            ->sealedContents($payload, $request->getStringInput('bundle_password'))->asAnswer()
            ->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return ApiResponder::error(ReaderMessage::of($result), 422, 'settings_file_unreadable');
        }

        return ApiResponder::ok(['groups' => (object) $result->getValue()])->withHeader('Cache-Control', 'no-store');
    }

    /**
     * The groups a request asks for, accepting `groups=a,b` and `groups[]=a&groups[]=b`
     * alike. A comma-joined list is friendlier in a URL, and the export dialog sends one.
     *
     * It is read from the body as well as the query, because both dialogs ask this question
     * and only one of them is a GET. The export scope rides the URL and the import scope
     * rides the form, and `getInputParam()` covers both.
     *
     * An empty list means everything at both ends. An export falls back to
     * {@see SettingsBundleService::defaultGroups()}, and an import applies whatever the
     * payload carries. That keeps a bookmarked call, an API client and a browser with
     * JavaScript off behaving as they did before the pickers existed.
     *
     * @return list<string>
     */
    private static function requestedGroups(Request $request): array
    {
        return self::listInput($request, 'groups');
    }

    /**
     * Why an import that may apply Secrets or This Machine's Settings is refused, or null when
     * it may go on. Either part can replace the account or weaken the sign-in rules, so it
     * needs the current password while sign-in is on.
     *
     * @param array<string, mixed> $payload
     */
    private function sealedImportRefusal(Request $request, array $payload): ?string
    {
        if (!SettingsBundleService::mayApplySealedGroups($payload, self::requestedGroups($request))) {
            return null;
        }
        $refusal = $this->currentPasswordCheck->refusal($request, self::CURRENT_PASSWORD_FOR_IMPORT);
        if ($refusal !== null) {
            $this->logger->notice('import refused: ' . $refusal, LogCategory::forClass(self::class));
        }

        return $refusal;
    }

    /**
     * Applies a settings file. One that replaces the sign-in account forgets every known
     * browser, as a password change on the Security page does, and keeps this one known, even
     * when a later part of the file fails.
     *
     * @param array<string, mixed> $payload
     * @return Result<BundleSummary>
     */
    private function importBundle(Request $request, array $payload): Result
    {
        $account = $this->accountState();
        $browserId = $this->knownBrowser->idFrom($request);
        $result = $this->settingsBundleService
            ->importBundle($payload, self::requestedGroups($request), $request->getStringInput('bundle_password'), $this->importerRefusal($request), !$this->plainHttpVisitor->requestIsEncrypted())->asAnswer()
            ->log($this->resultHandler, __METHOD__);
        if ($this->accountState() !== $account) {
            $this->knownBrowser->reissueAfterCredentialChange($browserId, $this->plainHttpVisitor->requestIsEncrypted(), $this->authPolicyFactory->current()->method);
        }

        return $result;
    }

    /** The account's name and session generation, which a new password or name moves. */
    private function accountState(): string
    {
        $user = $this->userRepository->findFirst()->log($this->resultHandler, __METHOD__);
        $value = $user->isSuccess() ? $user->getValue() : null;

        return $value === null ? '' : $value->username . "\n" . $value->sessionGeneration;
    }

    /**
     * Why sign-in and network rules from an imported file would refuse this request's device,
     * asked of the guard the Security page's save asks.
     *
     * @return \Closure(string, string, string, string): ?string
     */
    private function importerRefusal(Request $request): \Closure
    {
        return fn(string $method, string $access, string $proxies, string $networks): ?string
            => $this->networkAccessGuard->refusalUnder($request, $method, $access, $proxies, $networks);
    }

    /**
     * A list parameter sent as `name=a,b` or as repeated `name[]`.
     *
     * @return list<string>
     */
    private static function listInput(Request $request, string $name): array
    {
        $raw = $request->getInputParam($name, []);
        $values = is_array($raw) ? $raw : explode(',', Cast::toString($raw));

        $groups = [];
        foreach ($values as $value) {
            $group = trim(Cast::toString($value));
            if ($group !== '') {
                $groups[] = $group;
            }
        }

        return $groups;
    }

    private static function exportFilename(string $suffix = ''): string
    {
        return 'tabularr-settings-' . gmdate('Ymd-His') . $suffix . '.json';
    }

    public function backupList(Request $request): Response
    {
        $result = $this->backupService->listBackups(max(1, $request->getIntQuery('limit', 50)))->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->warning('backupList failed error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return ApiResponder::error(ReaderMessage::of($result), 500, 'backup_list_failed');
        }

        return ApiResponder::ok(['items' => $result->getValue()]);
    }

    public function backupCreate(Request $request): Response
    {
        $name = trim($request->getStringInput('name'));
        $result = $this->backupService->createBackup($name !== '' ? $name : null)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->warning('backupCreate failed error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return ApiResponder::error(ReaderMessage::of($result), 500, 'backup_create_failed');
        }

        $this->eventRecorder->record(EventType::BackupCreated, 'Backup created.');

        /** @var array<string, mixed> $payload */
        $payload = $result->getValue();
        return ApiResponder::ok($payload);
    }

    public function backupRestore(Request $request): Response
    {
        $backupId = $request->getIntInput('backup_id', 0);
        if ($backupId < 1) {
            $this->logger->notice('backupRestore missing backup_id', LogCategory::forClass(self::class));
            return ApiResponder::error('backup_id is required', 400, 'validation_error', ['field' => 'backup_id']);
        }

        $result = $this->backupService->restoreBackup($backupId)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->warning('backupRestore failed error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return ApiResponder::error(ReaderMessage::of($result), 500, 'backup_restore_failed');
        }

        /** @var array<string, mixed> $payload */
        $payload = $result->getValue();
        $this->recordRestore(($payload['deferred'] ?? false) === true);

        return ApiResponder::ok($payload);
    }

    // HTMX Partials

    /**
     * POST /partials/settings/import applies a pasted or loaded bundle.
     *
     * There is no matching `exportPartial`. The Export dialog previews and downloads the
     * same `/ui/settings/export` body, so the bytes on screen and the bytes saved are the
     * same by construction rather than by two code paths agreeing.
     *
     * The success response carries a report and no `HX-Refresh`. Answering `HX-Refresh:
     * true` with a one-line banner destroys the banner with the reload it asks for.
     * Everything the import could not do verbatim, such as a library path that does not
     * exist on this machine or a connection that arrived without its key, is then readable
     * only in the log, hours later and without the context that it came from an import.
     *
     * So the banner is now followed by {@see \App\Backup\SettingsBundle\ImportOutcome}'s dialog, and
     * the reload is the dialog's Done button (settings-bundle.js). Unlike a restore, none
     * of this has to be parked on disk first: an import restarts nothing, so its own
     * response is still there to be read.
     */
    public function importPartial(Request $request): Response
    {
        // `bundle_json` is what the dialog posts; `import_json` was the old inline
        // textarea's name and is still accepted so a bookmarked call keeps working.
        $rawJson = trim($request->getStringInput('bundle_json'));
        if ($rawJson === '') {
            $rawJson = trim($request->getStringInput('import_json'));
        }
        if ($rawJson === '') {
            return Response::html($this->renderImportStatus('No settings file to import. Load one or paste it first.', true));
        }

        $payload = RequestJson::decodeValue($rawJson, $jsonError);
        if (!is_array($payload)) {
            return Response::html($this->renderImportStatus('This is not a settings file, because its text is not valid JSON.', true));
        }

        /** @var array<string, mixed> $payload */
        $refusal = $this->sealedImportRefusal($request, $payload);
        if ($refusal !== null) {
            return Response::html($this->renderImportStatus($refusal, true));
        }
        $result = $this->importBundle($request, $payload);
        if ($result->isFailure()) {
            return Response::html($this->renderImportStatus('Import failed: ' . ReaderMessage::of($result), true));
        }

        /** @var array<string, mixed> $summary */
        $summary = $result->getValue();
        $outcome = SettingsBundleService::outcomeOf($summary, $payload);

        // The banner stays: it is what remains on the page behind the dialog, and it is the
        // whole of the feedback for a browser that never opens the dialog at all.
        $status = $this->renderImportStatus($outcome->headline, false);
        $report = $this->viewRenderer->render('partials/import-report-modal.php', [
            'outcome' => $outcome,
        ]);

        return Response::html($status . $report);
    }

    private function renderImportStatus(string $message, bool $isError): string
    {
        return $this->viewRenderer->render('partials/settings-tools-status.php', [
            'message'  => $message,
            'isError'  => $isError,
            'targetId' => 'settings-import-status',
            'reload'   => false,
        ]);
    }

    public function backupCreatePartial(Request $request): Response
    {
        $result = $this->taskHandler->launch([
            'task_key'        => $this->taskRegistry->keyFor(BackUpDatabaseSystemTask::class),
            'trigger_source' => 'manual',
        ])->asAnswer()->log($this->resultHandler, __METHOD__);

        if ($result->isFailure()) {
            $html = $this->renderActionStatus(
                'The backup could not be queued: ' . ReaderMessage::of($result),
                true,
                'backup-actions-status',
                'backup',
                'error',
            );
            return Response::html($html);
        }

        /** @var array<string, mixed> $payload */
        $payload = $result->getValue();
        $jobId = Cast::toInt($payload['job_id'] ?? 0);
        $state = TaskLaunchNotice::state($payload);
        $html = $this->renderActionStatus(
            TaskLaunchNotice::sentence('The backup', $state),
            false,
            'backup-actions-status',
            'backup',
            $state,
            $jobId,
        );
        return Response::html($html);
    }

    /**
     * POST /partials/settings/support-export launches the sanitized-copy task.
     *
     * It is a launch rather than the work, because the export copies and compresses the
     * whole database, which is minutes on a large library. It has the shape
     * {@see backupCreatePartial()} has, so both buttons in Backup Actions behave alike and
     * the shared status banner and button-locking in settings-database.js need no special
     * case for this one.
     */
    public function supportExportPartial(Request $request): Response
    {
        $result = $this->taskHandler->launch([
            'task_key'        => $this->taskRegistry->keyFor(CreateSupportExportSystemTask::class),
            'trigger_source' => 'manual',
        ])->asAnswer()->log($this->resultHandler, __METHOD__);

        if ($result->isFailure()) {
            $this->logger->notice('supportExport failed to start error=' . $result->getMessage(), LogCategory::forClass(self::class));
            $html = $this->renderActionStatus(
                'The support export could not be queued: ' . ReaderMessage::of($result),
                true,
                'support-export-status',
                'support-export',
                'error',
            );
            return Response::html($html);
        }

        /** @var array<string, mixed> $payload */
        $payload = $result->getValue();
        $jobId = Cast::toInt($payload['job_id'] ?? 0);
        $state = TaskLaunchNotice::state($payload);
        $html = $this->renderActionStatus(
            TaskLaunchNotice::sentence('The support export', $state),
            false,
            'support-export-status',
            'support-export',
            $state,
            $jobId,
        );
        return Response::html($html);
    }

    /**
     * POST /partials/settings/library-list-export launches Export Library List from
     * the Export Library List dialog.
     *
     * `date` is the day to list, blank for today, and `removed_only` lists only what the
     * library has lost since. The task checks the day, so a refusal arrives as its failure.
     */
    public function libraryListExportPartial(Request $request): Response
    {
        $result = $this->taskHandler->launch([
            'task_key'       => $this->taskRegistry->keyFor(LibraryListExportSystemTask::class),
            'trigger_source' => 'manual',
            'options'        => [
                LibraryListExportSystemTask::OPTION_DATE => trim($request->getStringInput('date')),
                LibraryListExportSystemTask::OPTION_REMOVED_ONLY => $request->getStringInput('files') === 'removed',
            ],
        ])->asAnswer()->log($this->resultHandler, __METHOD__);

        if ($result->isFailure()) {
            $this->logger->notice('libraryListExport failed to start error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return Response::html($this->renderActionStatus(
                NameMark::fromStars('*Export Library List* could not be queued: ') . ReaderMessage::of($result),
                true,
                'backup-actions-status',
                'library-list',
                'error',
            ));
        }

        /** @var array<string, mixed> $payload */
        $payload = $result->getValue();
        $jobId = Cast::toInt($payload['job_id'] ?? 0);
        $state = TaskLaunchNotice::state($payload);

        return Response::html($this->renderActionStatus(
            TaskLaunchNotice::sentence('Export Library List', $state),
            false,
            'backup-actions-status',
            'library-list',
            $state,
            $jobId,
        ));
    }

    /** GET /partials/settings/library-lists, the Library Lists table on Settings, Backups. */
    public function libraryListTablePartial(Request $request): Response
    {
        $folder = $this->libraryListFolder->path();

        return Response::html($this->viewRenderer->render('partials/settings/backups/library-list-table.php', [
            'exports' => $this->libraryListArchive->exports(),
            'refusal' => $this->libraryListFolder->refusal($folder) ?? '',
        ]));
    }

    /**
     * GET /ui/settings/library-lists/{folder}/{file} downloads one file of a library list.
     *
     * Both names must match a file the export's manifest lists, so a request names nothing
     * else in the folder and nothing outside it.
     */
    public function libraryListDownload(Request $request): Response
    {
        $folder = $request->getStringRoute('folder');
        $file = $request->getStringRoute('file');
        $path = $this->libraryListArchive->downloadPath($folder, $file);
        if ($path === null) {
            $this->logger->notice('libraryListDownload: no library list file ' . LogText::path($folder) . '/' . LogText::path($file) . '.', LogCategory::forClass(self::class));
            return ApiResponder::error('That library list file is not there. It may have been deleted by retention.', 404, 'not_found');
        }

        $contentType = match (true) {
            str_ends_with($file, '.csv.gz') => 'application/gzip',
            str_ends_with($file, '.csv') => 'text/csv; charset=UTF-8',
            default => 'application/json',
        };

        return Response::serveFile($path, $contentType, 0, $request->getHeader('range'))
            ->withHeader('Content-Disposition', 'attachment; filename="' . $file . '"')
            ->withHeader('Cache-Control', 'no-store');
    }

    /**
     * POST /ui/system/backups/{id}/download asks to download one backup.
     *
     * A backup holds the account and every setting, so while sign-in is on the request checks the
     * current password, as an encrypted settings export does. The answer is the address of the
     * file with a ticket for that one backup, which the page then opens, so the browser saves the
     * file a piece at a time rather than through the page's memory. {@see DownloadTicket} says why.
     */
    public function backupDownloadTicket(Request $request): Response
    {
        $backupId = (int) $request->getStringRoute('id');
        $refusal = $this->currentPasswordCheck->refusal($request, self::CURRENT_PASSWORD_FOR_DOWNLOAD);
        if ($refusal !== null) {
            $this->logger->notice('backupDownloadTicket refused: ' . $refusal, LogCategory::forClass(self::class));
            return ApiResponder::error($refusal, 403, 'current_password_needed');
        }
        $found = $this->backupService->downloadableBackup($backupId)->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            return ApiResponder::error(ReaderMessage::of($found), 404, 'not_found');
        }
        $ticket = $this->downloadTicket->issue(self::downloadSubject($backupId), session_id() ?: '');
        if ($ticket === '') {
            $this->logger->warning('backupDownloadTicket: no key to sign the download with.', LogCategory::forClass(self::class));
            return ApiResponder::error(NameMark::fromStars('Tabularr could not sign the download, because it cannot write its key into the runtime folder. The *Events* page has the reason.'), 500, 'download_ticket_failed');
        }

        return ApiResponder::ok(['url' => '/ui/system/backups/' . $backupId . '/download?ticket=' . rawurlencode($ticket)]);
    }

    /**
     * GET /ui/system/backups/{id}/download?ticket=... sends the backup file as a download.
     *
     * Only a ticket that {@see backupDownloadTicket()} signed for this backup and this session in
     * the last minute opens it, so the address alone, from a browser history, a log, or another
     * signed-in browser, downloads nothing. Within that minute the ticket answers every request of
     * its session, the HEAD a download manager sends first and its requests for ranges of bytes
     * included, so a download manager and a download that resumes save the file.
     */
    public function backupDownload(Request $request): Response
    {
        $backupId = (int) $request->getStringRoute('id');
        if (!$this->downloadTicket->opens($request->getStringQuery('ticket'), self::downloadSubject($backupId), session_id() ?: '')) {
            $this->logger->notice('backupDownload refused backup ' . $backupId . ': the ticket is missing, expired, or for another file or session.', LogCategory::forClass(self::class));
            return ApiResponder::error(NameMark::fromStars('This download link has expired. Choose *Download* again on the *Backups* page of *Settings*.'), 403, 'download_ticket_refused');
        }
        $found = $this->backupService->downloadableBackup($backupId)->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            return ApiResponder::error(ReaderMessage::of($found), 404, 'not_found');
        }
        $path = $found->getValue()->backupPath;
        $fileName = basename($path);
        $this->logger->notice('Sent backup ' . LogText::name($fileName) . ' as a download.', LogCategory::forClass(self::class));

        // no-store, because the file is the whole database, the account and the keys included.
        return Response::serveFile($path, str_ends_with($fileName, '.gz') ? 'application/gzip' : 'application/vnd.sqlite3', 0, $request->getHeader('range'))
            ->withHeader('Content-Disposition', 'attachment; filename="' . $fileName . '"')
            ->withHeader('Cache-Control', 'no-store');
    }

    /** What a download ticket for one backup names, so it opens no other file. */
    private static function downloadSubject(int $backupId): string
    {
        return 'backup:' . $backupId;
    }

    /**
     * GET /partials/settings/support-exports/{kind}, the files of the newest support export of
     * one kind, `database` or `logs`, with a Download button each. The Logs page asks for it again
     * when an export finishes.
     */
    public function supportExportFilesPartial(Request $request): Response
    {
        $kind = $request->getStringRoute('kind') === 'logs' ? 'logs' : 'database';

        return Response::html($this->viewRenderer->render('partials/settings/logs/support-export-files.php', [
            'supportKind'  => $kind,
            'supportFiles' => $kind === 'logs' ? $this->supportExportListing->logs() : $this->supportExportListing->database(),
        ]));
    }

    /**
     * POST /ui/system/support-exports/{file}/download asks to download one file of a support export.
     *
     * A support export has its keys removed, but it still holds the paths and titles of the whole
     * library and the account name, so it is guarded as a backup is: while sign-in is on the
     * request checks the current password, and the answer is the address of the file with a ticket
     * for that one file and this session. {@see DownloadTicket} says why.
     */
    public function supportExportDownloadTicket(Request $request): Response
    {
        $name = $request->getStringRoute('file');
        $refusal = $this->currentPasswordCheck->refusal($request, self::CURRENT_PASSWORD_FOR_SUPPORT_DOWNLOAD);
        if ($refusal !== null) {
            $this->logger->notice('supportExportDownloadTicket refused: ' . $refusal, LogCategory::forClass(self::class));
            return ApiResponder::error($refusal, 403, 'current_password_needed');
        }
        if ($this->supportExportFiles->downloadPath($name) === null) {
            return ApiResponder::error(self::supportFileGone($name), 404, 'not_found');
        }
        $ticket = $this->downloadTicket->issue(self::supportDownloadSubject($name), session_id() ?: '');
        if ($ticket === '') {
            $this->logger->warning('supportExportDownloadTicket: no key to sign the download with.', LogCategory::forClass(self::class));
            return ApiResponder::error(NameMark::fromStars('Tabularr could not sign the download, because it cannot write its key into the runtime folder. The *Events* page has the reason.'), 500, 'download_ticket_failed');
        }

        return ApiResponder::ok(['url' => '/ui/system/support-exports/' . rawurlencode($name) . '/download?ticket=' . rawurlencode($ticket)]);
    }

    /**
     * GET /ui/system/support-exports/{file}/download?ticket=... sends one file of a support export.
     *
     * Only a ticket that {@see supportExportDownloadTicket()} signed for this file and this session
     * in the last minute opens it, and within that minute it answers every request of its session,
     * as a backup's ticket does, so a download manager and a download that resumes save the file.
     */
    public function supportExportDownload(Request $request): Response
    {
        $name = $request->getStringRoute('file');
        if (!$this->downloadTicket->opens($request->getStringQuery('ticket'), self::supportDownloadSubject($name), session_id() ?: '')) {
            $this->logger->notice('supportExportDownload refused ' . LogText::name($name) . ': the ticket is missing, expired, or for another file or session.', LogCategory::forClass(self::class));
            return ApiResponder::error(NameMark::fromStars('This download link has expired. Choose *Download* again in the *Support* section of the *Logs* page in *Settings*.'), 403, 'download_ticket_refused');
        }
        $path = $this->supportExportFiles->downloadPath($name);
        if ($path === null) {
            return ApiResponder::error(self::supportFileGone($name), 404, 'not_found');
        }
        $this->logger->notice('Sent the support export file ' . LogText::name($name) . ' as a download.', LogCategory::forClass(self::class));

        return Response::serveFile($path, str_ends_with($name, '.gz') ? 'application/gzip' : 'application/vnd.sqlite3', 0, $request->getHeader('range'))
            ->withHeader('Content-Disposition', 'attachment; filename="' . $name . '"')
            ->withHeader('Cache-Control', 'no-store');
    }

    /** The answer for a support file that is gone, with the button that writes a new one of its kind. */
    private static function supportFileGone(string $name): string
    {
        return sprintf(self::SUPPORT_FILE_GONE, str_starts_with($name, SupportLogExportService::NAME_PREFIX) ? 'Create Log Export' : 'Create Export');
    }

    /** What a download ticket for one support export file names, so it opens no other file. */
    private static function supportDownloadSubject(string $name): string
    {
        return 'support:' . $name;
    }

    /** POST /partials/settings/support-logs-export launches the bounded log archive task. */
    public function supportLogsExportPartial(Request $request): Response
    {
        $result = $this->taskHandler->launch([
            'task_key'        => $this->taskRegistry->keyFor(SupportLogsExportSystemTask::class),
            'trigger_source' => 'manual',
        ])->asAnswer()->log($this->resultHandler, __METHOD__);

        if ($result->isFailure()) {
            $this->logger->notice('supportLogsExport failed to start error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return Response::html($this->renderActionStatus(
                'The support log export could not be queued: ' . ReaderMessage::of($result),
                true,
                'support-logs-export-status',
                'support-logs-export',
                'error',
            ));
        }

        /** @var array<string, mixed> $payload */
        $payload = $result->getValue();
        $jobId = Cast::toInt($payload['job_id'] ?? 0);
        $state = TaskLaunchNotice::state($payload);

        return Response::html($this->renderActionStatus(
            TaskLaunchNotice::sentence('The support log export', $state),
            false,
            'support-logs-export-status',
            'support-logs-export',
            $state,
            $jobId,
        ));
    }

    public function backupRestoreLatestPartial(Request $request): Response
    {
        $requestId = trim($request->getStringInput('request_id'));

        // The newest backup that finished, so a stopped one newer than it is passed over.
        $latestResult = $this->backupService->latestRestorable()->log($this->resultHandler, __METHOD__);
        if ($latestResult->isFailure()) {
            $message = 'Could not load backup list: ' . ReaderMessage::of($latestResult);
            $this->publishRestoreOutcome($requestId, 'failed', $message);
            $html = $this->renderActionStatus($message, true, 'backup-actions-status', 'restore', 'error', 0, $requestId);
            return Response::html($html);
        }

        $latest = $latestResult->getValue();
        if ($latest === null || $latest->id < 1) {
            $message = 'No backups available to restore.';
            $this->publishRestoreOutcome($requestId, 'failed', $message);
            $html = $this->renderActionStatus($message, true, 'backup-actions-status', 'restore', 'error', 0, $requestId);
            return Response::html($html);
        }

        return $this->respondToRestore(
            $this->backupService->restoreBackup($latest->id)->log($this->resultHandler, __METHOD__),
            $requestId,
        );
    }

    public function databaseOptimizePartial(Request $request): Response
    {
        $result = $this->taskHandler->launch([
            'task_key'        => $this->taskRegistry->keyFor(DatabaseOptimizeSystemTask::class),
            'trigger_source' => 'manual',
        ])->asAnswer()->log($this->resultHandler, __METHOD__);

        if ($result->isFailure()) {
            $html = $this->renderActionStatus(
                NameMark::fromStars('*Optimize Databases* could not be queued: ') . ReaderMessage::of($result),
                true,
                'maintenance-actions-status',
                'optimize',
                'error',
            );
            return Response::html($html);
        }

        /** @var array<string, mixed> $payload */
        $payload = $result->getValue();
        $jobId = Cast::toInt($payload['job_id'] ?? 0);
        $state = TaskLaunchNotice::state($payload);
        $html = $this->renderActionStatus(
            TaskLaunchNotice::sentence('Optimize Databases', $state),
            false,
            'maintenance-actions-status',
            'optimize',
            $state,
            $jobId,
        );
        return Response::html($html);
    }

    /**
     * GET /partials/settings/database-size
     *
     * The "Database Storage" card on the Database settings page. It is read live off the
     * filesystem and the open connection on every request and never cached, because the
     * card exists to say whether a VACUUM or a purge reclaimed anything and a cached figure
     * answers that with the number from before the work ran.
     */
    public function databaseSizePartial(Request $request): Response
    {
        $usage = $this->databaseStorageService->usage();

        $rows = [];
        foreach ($usage as $entry) {
            $rows[] = [
                'label'       => $entry->label,
                'path'        => $entry->path,
                'exists'      => $entry->exists,
                'size'        => $this->byteFormatter->format($entry->bytes),
                // Empty string, not "0 B": a checkpointed WAL is the normal
                // state and has nothing to say.
                'wal'         => $entry->walBytes > 0 ? $this->byteFormatter->format($entry->walBytes) : '',
                // Empty string on both an unmeasurable and an already compact
                // database, for the same reason. A "0 B" of reclaimable space is
                // the state a user is trying to reach and reads as a finding.
                'reclaimable' => ($entry->reclaimableBytes ?? 0) > 0
                    ? $this->byteFormatter->format((int) $entry->reclaimableBytes)
                    : '',
            ];
        }

        $history = $this->databaseStorageService->fileHistory();
        $snapshots = $this->databaseStorageService->mediaInfoHistory();
        $html = $this->viewRenderer->render('partials/settings-database-size.php', [
            'rows'  => $rows,
            'total' => $this->byteFormatter->format($this->databaseStorageService->totalBytes($usage)),
            'history' => $history === null ? null : [
                'versions' => $history->historyCount,
                'count' => CountFormatter::withNoun($history->historyCount, 'earlier version', 'earlier versions'),
                'share' => self::shareText($history->sharePercent()),
                'size' => $this->byteFormatter->format($history->estimatedBytes()),
            ],
            'mediaInfoHistory' => $snapshots === null ? null : [
                'files'  => $snapshots->count,
                'count'  => CountFormatter::withNoun($snapshots->count, 'replaced file', 'replaced files'),
                'size'   => $this->byteFormatter->format($snapshots->estimatedBytes()),
                'oldest' => $snapshots->oldestCapturedAt,
            ],
            'mediaInfoHistoryDays' => $this->databaseStorageService->mediaInfoHistoryDays(),
        ]);

        return Response::html($html);
    }

    /**
     * A share of every file record to one decimal. A share that rounds to none is less than
     * 0.1%, and one that rounds to all is more than 99.9%, so neither end claims what is not so.
     */
    private static function shareText(float $percent): string
    {
        $text = number_format($percent, 1, '.', '');

        return match (true) {
            $percent > 0.0 && $text === '0.0' => 'less than 0.1%',
            $percent < 100.0 && $text === '100.0' => 'more than 99.9%',
            default => $text . '%',
        };
    }

    /**
     * POST /partials/settings/restore-report/dismiss records that the user has read it.
     *
     * Answers an empty body that replaces the dialog, so closing it removes the markup as
     * well as the stored report and a later `refresh` cannot resurrect either.
     */
    public function restoreReportDismissPartial(Request $request): Response
    {
        $this->restoreReportService->dismiss();

        return Response::html('');
    }

    public function backupListPartial(Request $request): Response
    {
        $result = $this->backupService->listBackups(self::BACKUP_LIST_ROWS)->log($this->resultHandler, __METHOD__);
        $items = $result->isSuccess() ? $result->getValue() : [];

        $html = $this->viewRenderer->render('partials/backup-list-table.php', [
            'items'     => $items,
            'limit'     => self::BACKUP_LIST_ROWS,
            'error'     => $result->isFailure() ? ReaderMessage::of($result) : '',
        ]);
        return Response::html($html);
    }

    public function backupRestorePartial(Request $request): Response
    {
        $requestId = trim($request->getStringInput('request_id'));

        $backupId = $request->getIntRoute('id', 0);
        if ($backupId < 1) {
            $message = 'Invalid backup ID.';
            $this->publishRestoreOutcome($requestId, 'failed', $message);
            $html = $this->renderActionStatus($message, true, 'backup-actions-status', 'restore', 'error', 0, $requestId);
            return Response::html($html);
        }

        return $this->respondToRestore(
            $this->backupService->restoreBackup($backupId)->log($this->resultHandler, __METHOD__),
            $requestId,
        );
    }

    /**
     * Turn a restore's Result into the status partial, for both entry points.
     *
     * There are three outcomes and three answers.
     *
     * - Applied. The page reloads, and by then the app is already on the restored database,
     *   because {@see \App\Backup\BackupService} reopens this worker's connection
     *   before returning. There is no restart and nothing for the user to do.
     * - Applied with the schema behind. The restored backup predates the running build, so
     *   the service handed the upgrade to a detached runner, and the reload lands on the
     *   migration page any schema upgrade shows.
     * - Deferred. The file could not be replaced while the app runs, which happens on
     *   Windows, where any open handle refuses the rename, so the incoming database is
     *   parked and applied at the next boot. When a supervisor is present the app is
     *   already restarting, and the page waits for it rather than reloading into a server
     *   that is about to stop. `app-restarting` raises the overlay that watches
     *   `/api/health` for a down-then-up.
     *
     * @param Result<array<mixed>> $result
     */
    private function respondToRestore(Result $result, string $requestId): Response
    {
        if ($result->isFailure()) {
            $message = 'Restore failed: ' . ReaderMessage::of($result);
            $this->publishRestoreOutcome($requestId, 'failed', $message);

            return Response::html(
                $this->renderActionStatus($message, true, 'backup-actions-status', 'restore', 'error', 0, $requestId),
            );
        }

        $value = is_array($result->getValue()) ? $result->getValue() : [];
        $deferred = ($value['deferred'] ?? false) === true;
        $restarting = ($value['restarting'] ?? false) === true;

        if ($deferred) {
            $message = $restarting
                ? 'The database is in use, so the restore waits for Tabularr to restart. Tabularr is restarting now to apply it.'
                : 'The database is in use, so the restore waits. It is applied the next time Tabularr starts, and until then the Cancel Restore button on the ' . NameMark::of(SettingsPath::Status->value) . ' page cancels it.';
            $this->eventRecorder->record(
                EventType::BackupRestored,
                'A restore waits. It replaces the database the next time Tabularr starts.',
            );
            $this->publishRestoreOutcome($requestId, 'completed', $message);

            $response = Response::html($this->renderActionStatus(
                $message,
                // This is not an error, because the restore is real and will land, and it
                // is not a finished job either, so it must not render as a green check mark over
                // a library that has not changed yet.
                !$restarting,
                'backup-actions-status',
                'restore',
                $restarting ? 'success' : 'error',
                0,
                $requestId,
            ));

            return $restarting ? JsonResponseHeader::apply($response, ['app-restarting' => null], $this->logger) : $response;
        }

        $message = ($value['migrating'] ?? false) === true
            ? 'Restore complete' . self::settingsSummary($value) . '. Updating the restored database to the current schema...'
            : 'Restore complete' . self::settingsSummary($value) . '. Reloading page...';

        // These are the things the restore could not put back verbatim, such as a library
        // path that does not exist on this machine or a connection whose key the backup did
        // not carry. The page is about to reload, so they are said here or not at all.
        foreach (self::restoreNotes($value) as $note) {
            $message .= ' ' . $note;
        }

        $this->recordRestore(deferred: false);
        $this->publishRestoreOutcome($requestId, 'completed', $message);

        return Response::html(
            $this->renderActionStatus($message, false, 'backup-actions-status', 'restore', 'success', 0, $requestId),
        )->withHeader('HX-Refresh', 'true');
    }

    /** Records the restore. A deferred one has replaced nothing yet, so its event says so. */
    private function recordRestore(bool $deferred): void
    {
        $this->eventRecorder->record(
            EventType::BackupRestored,
            $deferred
                ? 'A restore waits. It replaces the database the next time Tabularr starts.'
                : 'A backup was restored.',
        );
    }

    /**
     * A clause such as ", including 4 libraries and 5 connections", or nothing at all.
     *
     * It is named explicitly because a restore that brought the libraries back and one that
     * could not are otherwise the same screen, and the difference is the point of the
     * operation. Silence means the backup carried no settings, which happens for a
     * hand-made copy of the database or an archive predating config snapshots, and the
     * notes explain it.
     *
     * @param array<mixed> $value
     */
    private static function settingsSummary(array $value): string
    {
        $libraries = Cast::toInt($value['libraries'] ?? 0);
        $connections = Cast::toInt($value['connections'] ?? 0);
        if ($libraries === 0 && $connections === 0) {
            return '';
        }

        $parts = [];
        if ($libraries > 0) {
            $parts[] = CountFormatter::withNoun($libraries, 'library', 'libraries');
        }
        if ($connections > 0) {
            $parts[] = CountFormatter::withNoun($connections, 'connection', 'connections');
        }

        return ', including ' . implode(' and ', $parts);
    }

    /**
     * @param array<mixed> $value
     * @return list<string>
     */
    private static function restoreNotes(array $value): array
    {
        $notes = [];
        foreach (is_array($value['notes'] ?? null) ? $value['notes'] : [] as $note) {
            $note = trim(Cast::toString($note));
            if ($note !== '') {
                $notes[] = $note;
            }
        }

        return $notes;
    }

    private function renderActionStatus(
        string $message,
        bool $isError,
        string $targetId,
        string $action,
        string $state,
        int $jobId = 0,
        string $requestId = '',
    ): string {
        return $this->viewRenderer->render('partials/settings-tools-status.php', [
            'message'   => $message,
            'isError'   => $isError,
            'targetId'  => $targetId,
            'action'    => $action,
            'state'     => $state,
            'jobId'     => $jobId,
            'requestId' => $requestId,
            'reload'    => false,
        ]);
    }

    /** Publish the terminal restore outcome for the page-level Mercure listener. */
    private function publishRestoreOutcome(string $requestId, string $status, string $message): void
    {
        if ($requestId === '') {
            return;
        }

        $event = TaskProgressEvent::make(
            0,
            $status,
            $status === 'completed' ? 100 : 0,
            $message,
            null,
            '',
            ['request_id' => $requestId],
            taskLabel: self::RESTORE_LABEL,
        );

        $this->mercurePublisher->publishEvent(MercureTopics::tasks(), $event)
            ->log($this->resultHandler, __METHOD__);
    }
}
