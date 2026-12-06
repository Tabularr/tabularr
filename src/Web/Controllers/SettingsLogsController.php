<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Backup\SupportExport\SupportExportService;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Config\SettingsStoreReader;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogDirectoryLister;
use App\Core\Logging\LogFileInfo;
use App\Core\Logging\LogFileScope;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogOrigin;
use App\Core\Logging\LogPaths;
use App\Core\Logging\LogTailChunk;
use App\Core\Logging\LogTailReader;
use App\Core\Logging\LogText;
use App\Core\Logging\LogThreshold;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercureSettings;
use App\Realtime\Mercure\MercureTopics;
use App\Tasks\Execution\TaskRegistry;
use App\Web\Config\SettingsPage;
use App\Web\Http\ApiResponder;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\LogViewerToolbar;
use App\Web\Security\CsrfService;
use App\Web\Security\CurrentPasswordCheck;
use App\Web\Services\SupportExportListing;
use App\Web\Templating\ViewRenderer;

/**
 * The Logs settings page, which views and downloads log files the way Plex's log viewer
 * does.
 *
 * It is read-only over the log directory. It offers a live-tail viewer for `.log` files,
 * which polls rather than using Mercure for the reason the tail endpoint gives, a listing
 * of everything log-shaped in the directory, and per-file downloads. An archive is
 * download-only, and the viewer tails live logs. The logging controls live here as the
 * domain page's scalar form and save through SettingsController.
 *
 * Every file access resolves through {@see LogDirectoryLister::resolve()} (basename +
 * listing membership + realpath confinement); nothing here accepts a path.
 */
class SettingsLogsController
{
    public function __construct(
        private readonly Config             $config,
        private readonly LogDirectoryLister $lister,
        private readonly LogTailReader      $tailReader,
        private readonly ViewRenderer       $viewRenderer,
        private readonly CsrfService        $csrfService,
        private readonly MercureSettings    $mercureSettings,
        private readonly ResultHandler      $resultHandler,
        private readonly ByteFormatter      $byteFormatter,
        private readonly LogViewerToolbar   $toolbar,
        private readonly LoggerInterface    $logger,
        private readonly SettingsStoreReader $settingsStoreReader,
        private readonly TaskRegistry       $taskRegistry,
        private readonly SupportExportService $supportExportService,
        private readonly SupportExportListing $supportExportListing,
        private readonly CurrentPasswordCheck $currentPasswordCheck,
    ) {}

    /**
     * GET /settings/logs renders the page.
     */
    public function index(Request $request): Response
    {
        $logDir = $this->config->getLogDir();
        $files = $this->lister->listIn($logDir);
        $toolbar = $this->toolbarState($files);
        $scope = LogFileScope::fromQuery($request->getStringQuery('state'));
        $search = trim($request->getStringQuery('q'));
        $inventory = $this->fileInventory(
            $this->inScope($files, $scope, $search),
            $request->getIntQuery('page', 1),
            $request->getIntQuery('per_page', SettingsRegistry::LOG_FILES_PAGE_SIZE),
        );

        $content = $this->viewRenderer->render('pages/settings/logs.php', [
            // Forms must display the raw configured value from each key's owning store.
            // A resolved Config getter would turn an implicit default into an explicit
            // stored value the next time an unrelated field on this form is saved.
            'values' => $this->settingsStoreReader->loadForPage(SettingsPage::Logs->keys()),
            'defaults' => SettingsRegistry::SETTING_DEFAULTS,
            'showAdvancedSettings' => $this->config->settingBool('ui.show_advanced_settings'),
            'logDirConfigured' => $logDir !== '',
            'logDir'           => $logDir,
            'supportExportDir' => PathNormalizer::forDisplay($this->supportExportService->getExportDir()),
            'supportDatabaseFiles' => $this->supportExportListing->database(),
            'supportLogFiles'  => $this->supportExportListing->logs(),
            'currentPasswordNeeded' => $this->currentPasswordCheck->applies(),
            'fileOptions'      => $toolbar['files'],
            'levelOptions'     => $toolbar['levels'],
            'defaultFile'      => $toolbar['defaultFile'],
            'defaultLevel'     => $toolbar['defaultLevel'],
            'fileInventory'    => $inventory,
            'fileRows'         => $inventory['fileRows'],
            'logFileCount'     => count($files),
            'fileScope'        => $scope->value,
            'fileSearch'       => $search,
            'fileScopeOptions' => LogFileScope::options(),
        ]);

        $html = $this->viewRenderer->render('layout.php', [
            'pageTitle'  => 'Logs',
            'activeNav'  => 'logs',
            'contentHtml'    => $content,
            'csrfToken'  => $this->csrfService->ensureSessionToken(),
            'mercureUrl' => $this->mercureSettings->subscribeUrl([MercureTopics::tasks(), MercureTopics::mem()]),
        ]);

        return Response::html($html);
    }

    /**
     * GET /partials/logs/files returns the file-table inventory, its rows and its pager,
     * for the scope filter, the name search, the HTMX refresh button and the page links.
     */
    public function filesPartial(Request $request): Response
    {
        $files = $this->lister->listIn($this->config->getLogDir());
        $scope = LogFileScope::fromQuery($request->getStringQuery('state'));
        $search = trim($request->getStringQuery('q'));

        return Response::html($this->viewRenderer->render(
            'partials/logs-file-inventory.php',
            $this->fileInventory(
                $this->inScope($files, $scope, $search),
                $request->getIntQuery('page', 1),
                $request->getIntQuery('per_page', SettingsRegistry::LOG_FILES_PAGE_SIZE),
            ),
        ));
    }

    /**
     * GET /ui/logs/state returns what the viewer's two dropdowns should offer.
     *
     * The toolbar is rendered into the page once and then lives inside a modal that is
     * opened and closed without a navigation, so both of its lists outlive the state they
     * describe: a log file created since the page loaded is missing from the File
     * dropdown, and a `minimum_log_level` changed in Log Settings leaves the
     * Min level dropdown still graying out (or still offering) the wrong levels. Both were
     * only fixable by reloading the page, which is not something the UI ever suggested.
     *
     * It is JSON rather than an HTMX partial. Re-swapping the toolbar's markup replaces
     * the two combobox elements, and with them the change subscriptions the viewer wires to
     * them at init, so the filter stops working with no sign of it. The client updates the
     * live combobox instances in place instead. This is
     * the same sanctioned-exception class as the tail poll above: the viewer is the one
     * JS-driven component on the page.
     */
    public function state(Request $request): Response
    {
        return ApiResponder::ok($this->toolbarState($this->lister->listIn($this->config->getLogDir())));
    }

    /**
     * The viewer toolbar's two option lists, built once for both call sites.
     *
     * @param list<LogFileInfo> $files
     * @return array{
     *     files: list<array{value: string, label: string}>,
     *     levels: list<array{value: string, label: string, disabled: bool, title: string}>,
     *     defaultFile: string,
     *     defaultLevel: string,
     *     minLevel: string
     * }
     */
    private function toolbarState(array $files): array
    {
        $liveNames = [];
        foreach ($files as $info) {
            if (!$info->isArchive) {
                $liveNames[] = $info->name;
            }
        }

        // The viewer filters what the files already contain, and the files contain
        // nothing below `minimum_log_level`, the write-side threshold. Offering the
        // levels underneath it as live choices promises a detail the log physically
        // cannot hold, so the toolbar is told where the floor is and marks them
        // unavailable. Unknown/blank falls back to the registry default, `info`.
        $floor = LogThreshold::tryFromName($this->config->getMinimumLogLevel()) ?? LogThreshold::Info;

        return $this->toolbar->state($liveNames, basename($this->config->getMainLogFile()), $floor);
    }

    /**
     * GET /ui/logs/tail?file=BASENAME&offset=INT is one bounded read of a live log.
     *
     * It polls rather than using Mercure. A push event per log append feeds back, because
     * the publisher logs its own failures, and log volume is far beyond what the hub exists
     * for. The client polls only while the viewer is following and the tab is visible,
     * which is the sanctioned exception the task monitor's hub-down fallback poll also
     * takes. {@see LogTailReader} defines the offset protocol.
     */
    public function tail(Request $request): Response
    {
        $file = trim($request->getStringQuery('file'));
        if ($file === '') {
            $this->logger->notice('tail() missing file parameter', LogCategory::forClass(self::class));
            return ApiResponder::error('Missing file', 400, 'validation_error');
        }

        $logDir = $this->config->getLogDir();
        if ($logDir === '') {
            $this->logger->error('tail() log folder not configured', LogCategory::forClass(self::class));
            return ApiResponder::error('Log folder not configured', 500, 'server_error');
        }

        $info = $this->lister->resolve($logDir, $file);
        if ($info === null) {
            $this->logger->notice('tail() rejected or unknown file: ' . LogText::path($file), LogCategory::forClass(self::class));
            return ApiResponder::error('Log file not found', 404, 'not_found');
        }
        if ($info->isArchive) {
            $this->logger->notice('tail() archive is not tailable: ' . LogText::path($file), LogCategory::forClass(self::class));
            return ApiResponder::error('Archives are download-only', 400, 'validation_error');
        }

        $result = $this->tailReader->read($info->path, $request->getIntQuery('offset', -1), $request->getStringQuery('identity'))
            ->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            // Expected between polls: rotation renamed the file after resolve().
            $this->logger->notice('tail() file vanished mid-read: ' . LogText::path($file), LogCategory::forClass(self::class));
            return ApiResponder::error('Log file not found', 404, 'not_found');
        }

        /** @var LogTailChunk $chunk */
        $chunk = $result->getValue();

        return ApiResponder::ok([
            'file'        => $info->name,
            'chunk'       => $chunk->chunk,
            'startOffset' => $chunk->startOffset,
            'nextOffset'  => $chunk->nextOffset,
            'size'        => $chunk->fileSize,
            'reset'       => $chunk->reset,
            'truncated'   => $chunk->truncated,
            'identity'    => $chunk->identity,
        ]);
    }

    /**
     * GET /ui/logs/download?file=BASENAME streams the file as an attachment.
     *
     * A live log and a plain archive go out as text, and a compressed archive goes out as
     * gzip, which opens natively everywhere. See {@see \App\Core\Logging\LogArchive}. A
     * range request is honored, so a large download is resumable.
     */
    public function download(Request $request): Response
    {
        $file = trim($request->getStringQuery('file'));
        if ($file === '') {
            $this->logger->notice('download() missing file parameter', LogCategory::forClass(self::class));
            return ApiResponder::error('Missing file', 400, 'validation_error');
        }

        $logDir = $this->config->getLogDir();
        if ($logDir === '') {
            $this->logger->error('download() log folder not configured', LogCategory::forClass(self::class));
            return ApiResponder::error('Log folder not configured', 500, 'server_error');
        }

        $info = $this->lister->resolve($logDir, $file);
        if ($info === null) {
            $this->logger->notice('download() rejected or unknown file: ' . LogText::path($file), LogCategory::forClass(self::class));
            return ApiResponder::error('Log file not found', 404, 'not_found');
        }

        $contentType = $info->isCompressed ? 'application/gzip' : 'text/plain; charset=utf-8';
        $safeName = str_replace(['"', '\\'], '', $info->name);

        $this->logger->debug('download() file=' . LogText::name($info->name) . ' type=' . $contentType, LogCategory::forClass(self::class));

        $response = Response::serveFile($info->path, $contentType, 0, $request->getHeader('range'))
            ->withHeader('Content-Disposition', 'attachment; filename="' . $safeName . '"');

        if ($request->isMethod('HEAD')) {
            return new Response('', $response->getStatusCode(), $response->getHeaders());
        }

        return $response;
    }

    /**
     * The files the scope filter and the name search keep, in the lister's order. The
     * search matches anywhere in the name, ignoring case.
     *
     * @param list<LogFileInfo> $files
     * @return list<LogFileInfo>
     */
    private function inScope(array $files, LogFileScope $scope, string $search): array
    {
        return array_values(array_filter(
            $files,
            static fn(LogFileInfo $file): bool => $scope->includes($file)
                && ($search === '' || stripos($file->name, $search) !== false),
        ));
    }

    /**
     * One page of the file inventory, shared by the page and the HTMX partial.
     *
     * @param list<LogFileInfo> $files
     * @return array{
     *     fileRows: list<array{name: string, isArchive: bool, isCompressed: bool, sizeLabel: string, mtime: int, origin: string}>,
     *     page: int,
     *     perPage: int,
     *     total: int,
     *     totalPages: int,
     *     rangeStart: int,
     *     rangeEnd: int
     * }
     */
    private function fileInventory(array $files, int $page, int $perPage): array
    {
        $allRows = $this->fileRows($files);
        if ($perPage < 1) {
            $perPage = SettingsRegistry::LOG_FILES_PAGE_SIZE;
        }
        $perPage = min($perPage, SettingsRegistry::LOG_FILES_MAX_PER_PAGE);
        $total = count($allRows);
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($page, $totalPages));
        $offset = ($page - 1) * $perPage;
        $slice = array_slice($allRows, $offset, $perPage);
        $count = count($slice);

        return [
            'fileRows'   => $slice,
            'page'       => $page,
            'perPage'    => $perPage,
            'total'      => $total,
            'totalPages' => $totalPages,
            'rangeStart' => $count === 0 ? 0 : $offset + 1,
            'rangeEnd'   => $offset + $count,
        ];
    }

    /**
     * Display-ready rows for the file table, shared by the page and the partial.
     *
     * The rows are grouped by {@see LogOrigin}, in its order, and keep the lister's order
     * inside a group, so the table's group rows fall where the origin changes and a page
     * boundary never splits the sort.
     *
     * @param list<LogFileInfo> $files
     * @return list<array{name: string, isArchive: bool, isCompressed: bool, sizeLabel: string, mtime: int, origin: string}>
     */
    private function fileRows(array $files): array
    {
        $mainLogName = basename($this->config->getMainLogFile());
        $systemTaskLogNames = [];
        foreach ($this->taskRegistry->all() as $definition) {
            if ($definition->isSystemTask()) {
                $systemTaskLogNames[] = basename(LogPaths::taskLogFile('', $definition->handle()));
            }
        }
        /** @var list<array{order: array{int, int}, row: array{name: string, isArchive: bool, isCompressed: bool, sizeLabel: string, mtime: int, origin: string}}> $keyed */
        $keyed = [];
        foreach ($files as $position => $info) {
            $origin = LogOrigin::fromName($info->name, $mainLogName, $systemTaskLogNames);
            $keyed[] = [
                'order' => [$origin->order(), $position],
                'row'   => [
                    'name'         => $info->name,
                    'isArchive'    => $info->isArchive,
                    'isCompressed' => $info->isCompressed,
                    'sizeLabel'    => $this->byteFormatter->format($info->sizeBytes),
                    'mtime'        => $info->mtime,
                    'origin'       => $origin->value,
                ],
            ];
        }
        usort($keyed, static fn(array $a, array $b): int => $a['order'] <=> $b['order']);

        return array_map(static fn(array $entry): array => $entry['row'], $keyed);
    }
}
