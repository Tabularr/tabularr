<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\ResultStatus;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\PathGuard;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\AlbumsWithoutMediaCleaner;
use App\Library\Cleanup\LibraryDataPurger;
use App\Library\Libraries\LibraryRepository;
use App\Library\OwedRefreshes\OwedRefreshSettler;
use App\Library\Services\FilmExtraItemMover;
use App\Library\Services\FilmPartRenumberer;
use App\Library\Services\UnparsedNameRereader;
use App\Library\Statistics\LibraryStatisticsCache;
use App\Library\ValueObjects\ScanGates;
use App\MediaServer\MediaServerService;
use App\MediaServer\Notify\RescanConnections;
use App\Realtime\Mercure\Events\TaskProgressEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\RereadMediaInfoSystemTask;
use App\Tasks\User\Manage\AskConnectionsToRescan;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Services\LibraryScanService;

/**
 * Library-scoped maintenance endpoints: scans (all / library / folders),
 * force-refresh of mediainfo, Servarr and each media server, and the data-purge routines
 * (purge scanned data for a path/library, purge orphaned files).
 *
 * It is split out of {@see LibraryController}, which keeps the settings pages, the CRUD
 * routes and the stats panel, so the maintenance domain owns its own class. The path-scoped
 * siblings of these endpoints, such as scan-path and ask-connections-to-rescan, live here
 * too.
 */
class LibraryMaintenanceController
{
    /** The label a purge outcome event carries. A purge is not a task run and has no task key. */
    private const string PURGE_LABEL = 'Library Purge';

    public function __construct(
        private readonly LibraryScanService          $libraryScanService,
        private readonly TaskHandler                 $taskHandler,
        private readonly LibraryRepository           $libraryRepository,
        private readonly LibraryDataPurger           $libraryDataPurger,
        private readonly UnparsedNameRereader        $unparsedNameRereader,
        private readonly FilmExtraItemMover          $filmExtraItemMover,
        private readonly FilmPartRenumberer          $filmPartRenumberer,
        private readonly LibraryStatisticsCache $libraryStatisticsCache,
        private readonly MercurePublisher            $mercurePublisher,
        private readonly ResultHandler               $resultHandler,
        private readonly LoggerInterface              $logger,
        private readonly OwedRefreshSettler           $owedRefreshSettler,
        private readonly TaskRegistry $taskRegistry,
        private readonly UnreachableRootGuard $rootGuard,
        private readonly RescanConnections $rescanConnections,
        private readonly AlbumsWithoutMediaCleaner $albumsWithoutMedia,
    ) {}

    public function scanAll(Request $request): Response
    {
        $gates = $this->readScanGates($request, 'scan');
        $this->logger->debug('scanAll: gates=' . LogText::name($gates->presetName()), LogCategory::forClass(self::class));
        return $this->libraryScanService->queueScansForPaths(null, $gates);
    }

    public function scanFolders(Request $request): Response
    {
        $data = $request->getBodyParams();
        $raw = $data['paths'] ?? null;
        if (is_array($raw)) {
            $paths = $raw;
        } elseif (is_string($raw)) {
            $paths = [$raw];
        } else {
            $paths = [];
        }

        $pathsTrimmed = array_values(array_unique(array_filter(
            array_map(static fn($p) => trim(Cast::toString($p)), $paths),
            static fn($p) => $p !== '',
        )));

        if ($pathsTrimmed === []) {
            $this->logger->notice('scanFolders no folder paths provided', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'No folder paths provided.'], 400);
        }

        $gates = $this->readScanGates($request, 'scan-and-update');
        $gatesString = $gates->presetName();

        $launchResult = $this->libraryScanService->launchForFolders($pathsTrimmed, $gates, 'manual');

        if ($launchResult->isFailureOrNoOp()) {
            // getStatus() not isFailure(): the isFailureOrNoOp() narrowing to never
            // trips phpstan's ImpossibleCheckType analysis of isFailure().
            if ($launchResult->getStatus() === ResultStatus::Failure) {
                $this->logger->notice('scanFolders task launch failed error=' . $launchResult->getMessage(), LogCategory::forClass(self::class));
                return Response::json(['ok' => false, 'error' => ReaderMessage::of($launchResult)], 500);
            }
            $this->logger->info('A scan is already running for these paths.', LogCategory::forClass(self::class));
            return Response::json([
                'ok'    => false,
                'error' => 'Scan already running for these paths.',
                'data'  => ['queued' => [], 'scanned_paths' => $pathsTrimmed],
            ], 409);
        }

        $launch = $launchResult->getValue();
        $deduplicated = $launch->deduplicated;

        return Response::json([
            'ok'      => true,
            'message' => match (true) {
                $deduplicated   => 'This scan is already queued, so nothing was added.',
                $launch->joined => 'Added ' . CountFormatter::withNoun(count($pathsTrimmed), 'folder', 'folders') . ' to the scan already queued as job #' . $launch->jobId . '.',
                default         => 'Queued scan for ' . count($pathsTrimmed) . ' folder(s).',
            },
            'data'    => [
                'queued'              => [
                    [
                        'paths'  => $pathsTrimmed,
                        'job_id' => $launch->jobId,
                    ],
                ],
                'queued_count'        => $deduplicated ? 0 : 1,
                'scanned_paths_count' => count($pathsTrimmed),
                'task_key' => $this->taskRegistry->scanKeyFor($gatesString),
                'deduplicated'        => $deduplicated,
            ],
        ]);
    }

    /**
     * POST /ui/libraries/scan-library
     *
     * It scopes to one library, to the comma-separated 'library_ids' in one task, or to a
     * single path when 'path_id' names a configured library path. See
     * {@see resolveActionScope()} for the precedence and for why the path row alone is
     * enough.
     */
    public function scanLibrary(Request $request): Response
    {
        $data = $request->getBodyParams();
        $libraryId = Cast::toInt($data['library_id'] ?? $request->getIntInput('library_id', 0));
        $pathId = Cast::toInt($data['path_id'] ?? $request->getIntInput('path_id', 0));
        $libraryIds = Cast::toUniquePositiveIntList(explode(',', Cast::toString($data['library_ids'] ?? $request->getStringInput('library_ids'))));
        if ($libraryIds === [] && $libraryId > 0) {
            $libraryIds = [$libraryId];
        }
        if ($libraryIds === [] && $pathId <= 0) {
            $this->logger->notice('scanLibrary: library_id missing or invalid (raw=' . Json::encodeDisplayValue($data['library_id'] ?? null) . ')', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Library ID is required'], 400);
        }

        $scopedPath = null;
        if ($pathId > 0) {
            $scope = $this->resolveActionScope($request, 'scanLibrary');
            if ($scope instanceof Response) {
                return $scope;
            }
            $scopedPath = $scope['directories'][0];
            $libraryIds = [$scope['library_id']];
        }

        $gates = $this->readScanGates($request, 'scan');
        $this->logger->debug('scanLibrary: libraryIds=' . implode(',', $libraryIds) . ' path=' . (LogText::path($scopedPath ?? 'ALL')) . ' gates=' . LogText::name($gates->presetName()), LogCategory::forClass(self::class));
        $response = $this->libraryScanService->queueScansForPaths($libraryIds, $gates, $scopedPath);
        if ($response->getStatusCode() >= 400) {
            $this->logger->log($response->getStatusCode() >= 500 ? LogLevel::Warning : LogLevel::Notice, 'scanLibrary returned ' . $response->getStatusCode() . ': ' . $response->getBody(), LogCategory::forClass(self::class));
        }
        return $response;
    }

    /**
     * POST /ui/libraries/refresh-mediainfo
     *
     * Launches a force-refresh mediainfo task. It accepts an optional 'library_id' for a
     * library-scoped refresh, and 'path_id' to narrow it to one configured library path.
     * There is no file discovery and no Servarr sync, and every live file's mediainfo is
     * regenerated.
     */
    public function refreshMediaInfo(Request $request): Response
    {
        // Resolve library paths here, not in the task engine.
        // The task engine receives target_paths and never library_ids.
        $scope = $this->resolveActionScope($request, 'refreshMediaInfo');
        if ($scope instanceof Response) {
            return $scope;
        }
        $directories = $scope['directories'];

        $launchResult = $this->taskHandler->launch([
            'task_key'        => $this->taskRegistry->keyFor(RereadMediaInfoSystemTask::class),
            'target_paths'   => $directories,
            'trigger_source' => 'manual',
        ])->asAnswer()->log($this->resultHandler, __METHOD__);

        if ($launchResult->isFailureOrNoOp()) {
            // getStatus() not isFailure(): the isFailureOrNoOp() narrowing to never
            // trips phpstan's ImpossibleCheckType analysis of isFailure().
            if ($launchResult->getStatus() === ResultStatus::Failure) {
                $this->logger->notice('refreshMediaInfo task launch failed error=' . $launchResult->getMessage(), LogCategory::forClass(self::class));
                return Response::json(['ok' => false, 'error' => ReaderMessage::of($launchResult)], 500);
            }
            $this->logger->info('Re-read MediaInfo is already running.', LogCategory::forClass(self::class));
            return Response::json([
                'ok'    => false,
                'error' => 'Re-read MediaInfo is already running.',
            ], 409);
        }

        $jobData = $launchResult->getValue();
        /** @var array{job_id: int} $jobData */
        return Response::json([
            'ok'      => true,
            'message' => 'Re-read MediaInfo is queued.',
            'data'    => [
                'job_id' => Cast::toInt($jobData['job_id'] ?? 0),
            ],
        ]);
    }

    /**
     * POST /ui/libraries/force-servarr
     *
     * Launches a force-refresh Servarr task. It accepts an optional 'library_id' for a
     * library-scoped refresh, and 'path_id' to narrow it to one configured library path.
     * There is no file discovery and no mediainfo, and every title's Servarr data is
     * compared against the live API.
     */
    public function forceServarr(Request $request): Response
    {
        $scope = $this->resolveActionScope($request, 'forceServarr');
        if ($scope instanceof Response) {
            return $scope;
        }
        $directories = $scope['directories'];

        $this->logger->debug('forceServarr: libraryId=' . ($scope['library_id'] > 0 ? (string) $scope['library_id'] : 'ALL') . ' paths=' . count($directories), LogCategory::forClass(self::class));

        $launchResult = $this->taskHandler->launch([
            'task_key'        => $this->taskRegistry->scanKeyFor('force-populate-servarr'),
            'target_paths'   => $directories,
            'trigger_source' => 'manual',
            'scan_gates'     => 'force-populate-servarr',
        ])->asAnswer()->log($this->resultHandler, __METHOD__);

        if ($launchResult->isFailureOrNoOp()) {
            // getStatus() not isFailure(): the isFailureOrNoOp() narrowing to never
            // trips phpstan's ImpossibleCheckType analysis of isFailure().
            if ($launchResult->getStatus() === ResultStatus::Failure) {
                $this->logger->notice('forceServarr task launch failed error=' . $launchResult->getMessage(), LogCategory::forClass(self::class));
                return Response::json(['ok' => false, 'error' => ReaderMessage::of($launchResult)], 500);
            }
            $this->logger->info('Get Latest from Media Managers is already running.', LogCategory::forClass(self::class));
            return Response::json([
                'ok'    => false,
                'error' => 'Get Latest from Media Managers is already running.',
            ], 409);
        }

        $jobData = $launchResult->getValue();
        /** @var array{job_id?: int, deduplicated?: bool, joined?: bool} $jobData */
        $deduplicated = Cast::toBool($jobData['deduplicated'] ?? false);

        return Response::json([
            'ok'      => true,
            'message' => match (true) {
                $deduplicated                              => 'Get Latest from Media Managers is already queued, so nothing was added.',
                Cast::toBool($jobData['joined'] ?? false) => 'Added these folders to Get Latest from Media Managers, which was already queued.',
                default                                    => 'Get Latest from Media Managers is queued.',
            },
            'data'    => [
                'job_id'       => Cast::toInt($jobData['job_id'] ?? 0),
                'deduplicated' => $deduplicated,
            ],
        ]);
    }

    /**
     * POST /ui/libraries/force-media-server/{type}
     *
     * Launches the Get Latest task of the media server type the route names. It accepts an
     * optional 'library_id' for a library-scoped refresh, and 'path_id' to narrow it to one
     * configured library path. There is no file discovery and no mediainfo, and every
     * app-overlapping library of that server in scope is walked and swept. A type that is no
     * media server answers 404, as an unknown route does.
     */
    public function forceMediaServer(Request $request): Response
    {
        $service = $this->mediaServerFromRoute($request, __METHOD__);
        if ($service instanceof Response) {
            return $service;
        }

        return $this->launchMediaServerUpdate($request, $service);
    }

    /**
     * POST /ui/media/scan-path dispatches a path-scoped library scan when the user picks
     * a "Scan This Path" suggestion in the search bar. The scan task installs the Mercure
     * row-update publisher, which is presence-gated at publish time, so an open Media
     * Table receives per-file events on the media-rows topic.
     */
    public function scanPath(Request $request): Response
    {
        $normalized = $this->libraryFolder($request->getStringInput('path', ''), __METHOD__);
        if ($normalized instanceof Response) {
            return $normalized;
        }

        $gates = $this->readScanGates($request, 'scan-and-update');
        $gatesString = $gates->presetName();
        $result = $this->taskHandler->launch([
            'task_key'        => $this->taskRegistry->scanKeyFor($gatesString),
            'target_paths'   => [$normalized],
            'trigger_source' => 'search-bar',
            'scan_gates'     => $gatesString,
        ])->asAnswer()->log($this->resultHandler, __METHOD__);

        if ($result->isFailure()) {
            $this->logger->notice(__METHOD__ . ' Service call failed error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 400);
        }

        return Response::json(['ok' => true, 'data' => $result->getValue()]);
    }

    /**
     * POST /ui/media/ask-connections-to-rescan asks the connections that cover the scope to
     * rescan it. The scope is 'path', the list 'paths', or every library with 'all'. The answer
     * names the connections, and a scope no connection covers is refused.
     */
    public function askConnectionsToRescan(Request $request): Response
    {
        $body = $request->getBodyParams();
        $folders = [];
        if (Cast::toBool($body['all'] ?? false)) {
            $folders = array_column($this->rescanConnections->allPaths(), 'path');
        } else {
            $given = Cast::toNonEmptyStringList($body['paths'] ?? []);
            foreach ($given === [] ? [Cast::toString($body['path'] ?? '')] : $given as $path) {
                $folder = $this->libraryFolder($path, __METHOD__);
                if ($folder instanceof Response) {
                    return $folder;
                }
                $folders[] = $folder;
            }
        }

        $names = $this->rescanConnections->namesCovering($folders);
        if ($names === []) {
            $this->logger->notice('No connection covers ' . implode(', ', array_map(LogText::path(...), $folders)) . ', so none was asked to rescan.', LogCategory::forClass(self::class));
            return Response::json([
                'ok'    => false,
                'error' => count($folders) === 1 ? 'No connection covers this folder.' : 'No connection covers these folders.',
            ], 422);
        }

        $result = $this->taskHandler->launch([
            'task_key'        => $this->taskRegistry->keyFor(AskConnectionsToRescan::class),
            'target_paths'   => $folders,
            'trigger_source' => 'manual',
        ])->asAnswer()->log($this->resultHandler, __METHOD__);
        if ($result->isFailureOrNoOp()) {
            // getStatus() not isFailure(): the isFailureOrNoOp() narrowing to never
            // trips phpstan's ImpossibleCheckType analysis of isFailure().
            if ($result->getStatus() === ResultStatus::Failure) {
                $this->logger->notice(__METHOD__ . ' Service call failed error=' . $result->getMessage(), LogCategory::forClass(self::class));
                return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 400);
            }
            return Response::json(['ok' => false, 'error' => 'The connections are already being asked.'], 409);
        }

        $job = $result->getValue();
        $deduplicated = is_array($job) && Cast::toBool($job['deduplicated'] ?? false);

        return Response::json([
            'ok'      => true,
            'message' => $deduplicated
                ? 'Ask Connections to Rescan is already queued, so nothing was added.'
                : 'Asking connections to rescan.',
            'data'    => ['deduplicated' => $deduplicated, 'connections' => $names],
        ]);
    }

    /**
     * The folder a path-scoped endpoint acts on, or the response that ends the request. A
     * file path stands for its folder, and a path outside every library is refused.
     */
    private function libraryFolder(string $path, string $method): string|Response
    {
        $path = trim($path);
        if ($path === '') {
            $this->logger->notice($method . ' called with no path', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'path is required'], 400);
        }

        // A share is asked from a child, so a silent one ends the request at once.
        $stat = $this->rootGuard->stat($path);
        if ($stat === null) {
            $this->logger->warning($method . ' found the drive of ' . LogText::path($path) . ' not answering', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'The drive that holds this path is not answering.'], 503);
        }
        if ($stat !== false && $stat['type'] === 'file') {
            $path = dirname($path);
        }
        $normalized = PathNormalizer::normalize($path);
        if ($normalized === '' || $stat === false) {
            $this->logger->notice($method . ' path is not on disk: ' . LogText::path($path), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Path does not exist on disk.'], 400);
        }

        $pathsResult = $this->libraryRepository->listPathStrings(null)->log($this->resultHandler, $method);
        $libraryPaths = $pathsResult->isSuccess() ? $pathsResult->getValue() : [];
        if (!PathGuard::isAllowed($normalized, $libraryPaths)) {
            return Response::json(['ok' => false, 'error' => 'Path is outside any configured library.'], 403);
        }

        return $normalized;
    }

    /**
     * POST /ui/libraries/purge
     *
     * Hard-deletes all scanned data (media_files, mediainfo_*, mediamanager_files,
     * mediaserver_files, media_file_events, task_processed_files, runtime.job_files), then the identity rows and credits the scope owned outright
     * (media_items / media_entries / media_volumes / media_titles, their
     * `servarr_*` / `mediaserver_*` / people rows, and any `people` left with no
     * credit at all) for a library or a single library path. It is a restart from scratch
     * for that scope. Pass one of 'path_id' and 'library_id', and 'path_id' takes
     * precedence when both are present. The library and path configuration is never
     * touched, and neither is the job metadata history. Only the scanned data goes.
     */
    public function purgeData(Request $request): Response
    {
        $data = $request->getBodyParams();
        $pathId = Cast::toInt($data['path_id'] ?? $request->getIntInput('path_id', 0));
        $libraryId = Cast::toInt($data['library_id'] ?? $request->getIntInput('library_id', 0));
        $requestId = Cast::toString($data['request_id'] ?? $request->getStringInput('request_id', ''));

        if ($pathId > 0) {
            $pathResult = $this->libraryRepository->getPathById($pathId);
            $this->resultHandler->log($pathResult, __METHOD__);
            if ($pathResult->isFailure()) {
                $this->logger->notice('purgeData failed to resolve path_id=' . $pathId . ' error=' . $pathResult->getMessage(), LogCategory::forClass(self::class));
                $this->publishPurgeOutcome($requestId, 'failed', ReaderMessage::of($pathResult));
                return Response::json(['ok' => false, 'error' => ReaderMessage::of($pathResult)], 400);
            }
            $pathRow = $pathResult->getValue();
            if ($pathRow === []) {
                $this->logger->notice('purgeData path not found path_id=' . $pathId, LogCategory::forClass(self::class));
                $this->publishPurgeOutcome($requestId, 'failed', 'Path not found.');
                return Response::json(['ok' => false, 'error' => 'Path not found.'], 404);
            }
            /** @var array{id: int, library_id: int, path: string} $pathRow */
            $scopeLibraryId = Cast::toInt($pathRow['library_id']);
            $purgeResult = $this->libraryDataPurger->purgeByPath(Cast::toString($pathRow['path']))->log($this->resultHandler, __METHOD__);
        } elseif ($libraryId > 0) {
            $scopeLibraryId = $libraryId;
            $purgeResult = $this->libraryDataPurger->purgeByLibrary($libraryId)->log($this->resultHandler, __METHOD__);
        } else {
            $this->logger->notice('purgeData missing library_id or path_id', LogCategory::forClass(self::class));
            $this->publishPurgeOutcome($requestId, 'failed', 'library_id or path_id is required.');
            return Response::json(['ok' => false, 'error' => 'library_id or path_id is required.'], 400);
        }

        if ($purgeResult->isFailure()) {
            $this->logger->warning('purgeData failed error=' . $purgeResult->getMessage(), LogCategory::forClass(self::class));
            $this->publishPurgeOutcome($requestId, 'failed', ReaderMessage::of($purgeResult));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($purgeResult)], 500);
        }

        // This is best effort. A stale cached stats row otherwise still shows the purged
        // counts.
        $this->libraryStatisticsCache->invalidate($scopeLibraryId);

        $this->publishPurgeOutcome($requestId, 'completed', 'Purge complete.');

        return Response::json([
            'ok'      => true,
            'message' => 'Purge complete.',
            'data'    => $purgeResult->getValue(),
        ]);
    }

    /**
     * Purges every media_files row whose file_path no longer falls under a configured
     * library path, and every title with an empty `title_path` with its identity. See
     * {@see \App\Library\Cleanup\LibraryDataPurger::purgeOrphanedFiles()}.
     */
    public function purgeOrphaned(Request $request): Response
    {
        $data = $request->getBodyParams();
        $requestId = Cast::toString($data['request_id'] ?? $request->getStringInput('request_id', ''));

        $purgeResult = $this->libraryDataPurger->purgeOrphanedFiles()->log($this->resultHandler, __METHOD__);
        if ($purgeResult->isFailure()) {
            $this->logger->warning('purgeOrphaned failed error=' . $purgeResult->getMessage(), LogCategory::forClass(self::class));
            $this->publishPurgeOutcome($requestId, 'failed', ReaderMessage::of($purgeResult));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($purgeResult)], 500);
        }

        // Orphaned files by definition no longer belong to any configured
        // library, so there is no single library's cached stats row to
        // invalidate here (unlike purgeData()'s per-library/path scope).

        // A purge that removed nothing because it had no scope to measure orphanhood
        // against says so, in the sentence the dialog already showed. Silence there reads
        // as "there was nothing to clean up", which is the opposite of what happened.
        $message = ReaderMessage::of($purgeResult) !== '' ? ReaderMessage::of($purgeResult) : 'Purge complete.';

        $this->publishPurgeOutcome($requestId, 'completed', $message);

        return Response::json([
            'ok'      => true,
            'message' => $message,
            'data'    => $purgeResult->getValue(),
        ]);
    }

    /**
     * What the orphaned-file purge would remove, asked before the confirmation dialog
     * opens so the dialog can state the share of the library at stake.
     *
     * It is a read, so it carries no CSRF token. {@see \App\Web\Security\AuthGuard} has
     * already decided whether this session may be here. It is a separate endpoint fired by
     * the click rather than something the settings page loads, because the settings page
     * has no use for the numbers until the user asks to purge.
     */
    public function purgeOrphanedPreview(): Response
    {
        $previewResult = $this->libraryDataPurger->previewOrphanedFiles()->log($this->resultHandler, __METHOD__);
        if ($previewResult->isFailure()) {
            $this->logger->warning(
                'purgeOrphanedPreview failed error=' . $previewResult->getMessage(),
                LogCategory::forClass(self::class),
            );

            return Response::json(['ok' => false, 'error' => ReaderMessage::of($previewResult)], 500);
        }

        return Response::json(['ok' => true, 'data' => $previewResult->getValue()]);
    }

    /**
     * Removes the titles a move left holding nothing, which the user has confirmed.
     *
     * The same shape as {@see purgeOrphaned()}, and for the same reason: a destructive action
     * the user asked for, answered on Mercure so the dialog can close on the outcome rather
     * than on the response.
     */
    public function purgeTitlesEmptiedByMoves(Request $request): Response
    {
        $data = $request->getBodyParams();
        $requestId = Cast::toString($data['request_id'] ?? $request->getStringInput('request_id', ''));
        // The titles the person checked among those that hold their tags or choices, as ids separated by commas.
        $checked = array_values(array_filter(
            array_map(static fn(string $id): int => Cast::toInt(trim($id)), explode(',', Cast::toString($data['include_title_ids'] ?? ''))),
            static fn(int $id): bool => $id > 0,
        ));

        $purgeResult = $this->libraryDataPurger->purgeTitlesEmptiedByMoves($checked)->log($this->resultHandler, __METHOD__);
        if ($purgeResult->isFailure()) {
            $this->logger->warning(
                'purgeTitlesEmptiedByMoves failed error=' . $purgeResult->getMessage(),
                LogCategory::forClass(self::class),
            );
            $this->publishPurgeOutcome($requestId, 'failed', ReaderMessage::of($purgeResult));

            return Response::json(['ok' => false, 'error' => ReaderMessage::of($purgeResult)], 500);
        }

        $message = ReaderMessage::of($purgeResult) !== '' ? ReaderMessage::of($purgeResult) : 'The empty titles were removed.';
        $this->publishPurgeOutcome($requestId, 'completed', $message);

        return Response::json([
            'ok'      => true,
            'message' => $message,
            'data'    => $purgeResult->getValue(),
        ]);
    }

    /**
     * What {@see purgeTitlesEmptiedByMoves()} would remove, asked before the dialog opens.
     *
     * A read, so no CSRF token, on the same terms as {@see purgeOrphanedPreview()}.
     */
    public function purgeTitlesEmptiedByMovesPreview(): Response
    {
        $previewResult = $this->libraryDataPurger->previewTitlesEmptiedByMoves()->log($this->resultHandler, __METHOD__);
        if ($previewResult->isFailure()) {
            $this->logger->warning(
                'purgeTitlesEmptiedByMovesPreview failed error=' . $previewResult->getMessage(),
                LogCategory::forClass(self::class),
            );

            return Response::json(['ok' => false, 'error' => ReaderMessage::of($previewResult)], 500);
        }

        return Response::json(['ok' => true, 'data' => $previewResult->getValue()]);
    }

    /**
     * The albums whose files never held audio or video, each with the files it holds, asked
     * before the dialog that lets a person choose which to remove.
     *
     * A read, so no CSRF token, on the same terms as {@see purgeOrphanedPreview()}.
     */
    public function albumsWithoutMediaPreview(): Response
    {
        $albums = $this->albumsWithoutMedia->albums();
        if ($albums->isFailure()) {
            $this->logger->warning('albumsWithoutMediaPreview failed error=' . $albums->getMessage(), LogCategory::forClass(self::class));

            return Response::json(['ok' => false, 'error' => ReaderMessage::of($albums)], 500);
        }

        return Response::json(['ok' => true, 'data' => ['albums' => $albums->getValue()]]);
    }

    /**
     * Removes the chosen albums whose files never held audio or video, with their file records,
     * through {@see AlbumsWithoutMediaCleaner}. The files stay on disk, and the outcome is
     * answered on Mercure as the other purges answer theirs.
     */
    public function purgeAlbumsWithoutMedia(Request $request): Response
    {
        $requestId = $request->getStringInput('request_id', '');
        $titleIds = Cast::toPositiveIntList((array) $request->getBodyParam('title_ids', []));

        $purgeResult = $this->albumsWithoutMedia->remove($titleIds);
        if ($purgeResult->isFailure()) {
            $this->publishPurgeOutcome($requestId, 'failed', ReaderMessage::of($purgeResult));
            if ($purgeResult->isInvalidArgumentFailure()) {
                $this->logger->notice('purgeAlbumsWithoutMedia refused error=' . $purgeResult->getMessage(), LogCategory::forClass(self::class));

                return Response::json(['ok' => false, 'error' => ReaderMessage::of($purgeResult)], 409);
            }
            $this->logger->warning('purgeAlbumsWithoutMedia failed error=' . $purgeResult->getMessage(), LogCategory::forClass(self::class));

            return Response::json(['ok' => false, 'error' => ReaderMessage::of($purgeResult)], 500);
        }
        $this->libraryStatisticsCache->markAllStale()->log($this->resultHandler, __METHOD__);

        $removed = $purgeResult->getValue()['titles_deleted'];
        $message = CountFormatter::withNoun($removed, 'album', 'albums') . ' removed.';
        $this->publishPurgeOutcome($requestId, 'completed', $message);

        return Response::json([
            'ok'      => true,
            'message' => $message,
            'data'    => $purgeResult->getValue(),
        ]);
    }

    /**
     * Reads the unparsed names under a library or one of its paths again, and links the ones
     * that now resolve to an episode.
     *
     * It is the answer to a library path's episode notations being turned on after it was
     * scanned. The alternative was Purge Scanned Data, which deletes the identity chain and
     * every file's history. Pass one of 'path_id' and 'library_id', and 'path_id' wins.
     *
     * A film's extras indexed before extras had items move onto their own here too, and a
     * film's parts are renumbered by its folder, since both are reading a film folder's names
     * again.
     */
    public function rereadNames(Request $request): Response
    {
        $scope = $this->resolveActionScope($request, 'rereadNames');
        if ($scope instanceof Response) {
            return $scope;
        }

        $rereadResult = $this->unparsedNameRereader->rereadUnder($scope['directories'])
            ->log($this->resultHandler, __METHOD__);
        if ($rereadResult->isFailure()) {
            $this->logger->warning(
                'rereadNames failed error=' . $rereadResult->getMessage(),
                LogCategory::forClass(self::class),
            );

            return Response::json(['ok' => false, 'error' => ReaderMessage::of($rereadResult)], 500);
        }

        $extrasResult = $this->filmExtraItemMover->moveUnder($scope['directories'])
            ->log($this->resultHandler, __METHOD__);
        if ($extrasResult->isFailure()) {
            $this->logger->warning(
                'rereadNames could not move film extras error=' . $extrasResult->getMessage(),
                LogCategory::forClass(self::class),
            );

            return Response::json(['ok' => false, 'error' => ReaderMessage::of($extrasResult)], 500);
        }

        $partsResult = $this->filmPartRenumberer->renumberUnder($scope['directories'])
            ->log($this->resultHandler, __METHOD__);
        if ($partsResult->isFailure()) {
            $this->logger->warning(
                'rereadNames could not renumber film parts error=' . $partsResult->getMessage(),
                LogCategory::forClass(self::class),
            );

            return Response::json(['ok' => false, 'error' => ReaderMessage::of($partsResult)], 500);
        }

        // A title the extras or the parts could not finish keeps the refresh owed, so the
        // prompt to run Re-read Names stays until a run finishes it.
        $failed = $extrasResult->getValue()['failed'] + $partsResult->getValue()['failed'];
        if ($failed === 0) {
            $this->owedRefreshSettler->settleRereadNames($scope['directories']);
        }

        // Best effort. The episode counts a stats row holds move when files link, and a stale
        // row otherwise shows the counts from before the re-read.
        if ($scope['library_id'] > 0) {
            $this->libraryStatisticsCache->invalidate($scope['library_id']);
        }

        return Response::json([
            'ok'      => true,
            'message' => implode(' ', array_filter([
                ReaderMessage::of($rereadResult),
                ReaderMessage::of($extrasResult),
                ReaderMessage::of($partsResult),
                $failed === 0 ? '' : 'Could not finish ' . CountFormatter::withNoun($failed, 'film', 'films') . ', so Re-read Names is still owed.',
            ])),
            'data'    => $rereadResult->getValue() + ['extras' => $extrasResult->getValue(), 'parts' => $partsResult->getValue()],
        ]);
    }

    /**
     * Best-effort Mercure notification so the "Purge Scanned Data" confirm modal
     * (which submits the request and then waits on Mercure, not the fetch
     * response, per docs/CODING_STANDARDS.md's "use Mercure" rule) can
     * close itself or surface the error. $requestId is a client-generated
     * correlation id (there is no real TaskJobRepository job behind a purge),
     * carried in `extra` since TaskProgressEvent::make() expects an int jobId.
     */
    private function publishPurgeOutcome(string $requestId, string $status, string $message): void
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
            taskLabel: self::PURGE_LABEL,
        );

        $this->mercurePublisher->publishEvent(MercureTopics::tasks(), $event)
            ->log($this->resultHandler, __METHOD__);
    }

    // Scan-gates helpers

    /**
     * @return ScanGates
     */
    /**
     * Resolve the directories a maintenance action should target.
     *
     * The task engine receives `target_paths` only, so a scope always comes down to a list
     * of directories. Three inputs land here.
     *
     *   - `path_id` names one configured library_paths row. It wins over `library_id`, the
     *     precedence {@see purgeData()} uses, and carries its owning library with it, so a
     *     caller that knows the path need not send both. This is what the per-path action
     *     menu on /settings/libraries sends.
     *   - `library_id` names every active path in that library.
     *   - Neither names every active path in every library.
     *
     * `path_id` is the identity here rather than the path string, because it names a
     * configuration row this app owns. Unlike the `/ui/media/*-path` endpoints, which take
     * a user-supplied path and run it past PathGuard, there is nothing to guard against,
     * because a library path is inside a library by definition.
     *
     * @param string $context  Calling method name, for log lines.
     * @return array{directories: non-empty-list<string>, library_id: int}|Response
     *         The resolved scope, or an error Response to return unchanged.
     */
    private function resolveActionScope(Request $request, string $context): array|Response
    {
        $data = $request->getBodyParams();
        $pathId = Cast::toInt($data['path_id'] ?? $request->getIntInput('path_id', 0));
        $libraryId = Cast::toInt($data['library_id'] ?? $request->getIntInput('library_id', 0));

        if ($pathId > 0) {
            $pathResult = $this->libraryRepository->getPathById($pathId);
            $this->resultHandler->log($pathResult, __METHOD__);
            if ($pathResult->isFailure()) {
                $this->logger->notice($context . ' failed to resolve path_id=' . $pathId . ' error=' . $pathResult->getMessage(), LogCategory::forClass(self::class));
                return Response::json(['ok' => false, 'error' => ReaderMessage::of($pathResult)], 400);
            }

            $pathRow = $pathResult->getValue();
            // getPathById() answers with [] when there is no such active row. A deleted
            // path, or a deleted library, must not widen the action to the whole library,
            // so this is a 404 rather than a fallthrough.
            $path = $pathRow === [] ? '' : trim(Cast::toString($pathRow['path'] ?? ''));
            if ($path === '') {
                $this->logger->notice($context . ' path not found path_id=' . $pathId, LogCategory::forClass(self::class));
                return Response::json(['ok' => false, 'error' => 'Path not found.'], 404);
            }

            /** @var array{id: int, library_id: int, path: string} $pathRow */
            return ['directories' => [$path], 'library_id' => Cast::toInt($pathRow['library_id'])];
        }

        $pathsResult = $this->libraryRepository->listActivePaths($libraryId > 0 ? [$libraryId] : null);
        $this->resultHandler->log($pathsResult, __METHOD__);
        $directories = [];
        if ($pathsResult->isSuccess()) {
            $directories = array_values(array_filter(
                array_map(static fn(mixed $p): string => trim(Cast::toString($p)), $pathsResult->getValue()),
                static fn(string $p): bool => $p !== '',
            ));
        }
        if ($directories === []) {
            $this->logger->notice($context . ' no active library paths found', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'No active library paths found.'], 400);
        }

        return ['directories' => $directories, 'library_id' => $libraryId];
    }

    /**
     * The media server the route's `{type}` names, or the 404 an unknown route gets when it
     * names no media server type.
     */
    private function mediaServerFromRoute(Request $request, string $method): MediaServerService|Response
    {
        $type = $request->getStringRoute('type');
        $service = MediaServerService::tryFrom($type);
        if ($service === null) {
            $this->logger->notice($method . ' names no media server type: "' . $type . '"', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Route not found'], 404);
        }

        return $service;
    }

    /**
     * Launch one media server's Get Latest task over a library or configured path.
     */
    private function launchMediaServerUpdate(Request $request, MediaServerService $service): Response
    {
        $label = $service->label();
        $context = 'force' . $label;
        $scope = $this->resolveActionScope($request, $context);
        if ($scope instanceof Response) {
            return $scope;
        }

        $preset = ScanGates::mediaServerPreset($service->value);
        $this->logger->debug(
            $context
            . ': libraryId=' . ($scope['library_id'] > 0 ? (string) $scope['library_id'] : 'ALL')
            . ' paths=' . count($scope['directories']),
            LogCategory::forClass(self::class),
        );

        $launchResult = $this->taskHandler->launch([
            'task_key'        => $this->taskRegistry->scanKeyFor($preset),
            'target_paths'   => $scope['directories'],
            'trigger_source' => 'manual',
            'scan_gates'     => $preset,
        ])->asAnswer()->log($this->resultHandler, __METHOD__);

        if ($launchResult->isFailureOrNoOp()) {
            if ($launchResult->getStatus() === ResultStatus::Failure) {
                $this->logger->notice($context . ' task launch failed error=' . $launchResult->getMessage(), LogCategory::forClass(self::class));
                return Response::json(['ok' => false, 'error' => ReaderMessage::of($launchResult)], 500);
            }
            $message = 'Get Latest from ' . $label . ' is already running.';
            $this->logger->info($message, LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => $message], 409);
        }

        $jobData = $launchResult->getValue();
        /** @var array{job_id?: int, deduplicated?: bool, joined?: bool} $jobData */
        $deduplicated = Cast::toBool($jobData['deduplicated'] ?? false);

        return Response::json([
            'ok'      => true,
            'message' => match (true) {
                $deduplicated                              => 'Get Latest from ' . $label . ' is already queued, so nothing was added.',
                Cast::toBool($jobData['joined'] ?? false) => 'Added these folders to Get Latest from ' . $label . ', which was already queued.',
                default                                    => 'Get Latest from ' . $label . ' is queued.',
            },
            'data'    => [
                'job_id'       => Cast::toInt($jobData['job_id'] ?? 0),
                'deduplicated' => $deduplicated,
            ],
        ]);
    }

    private function readScanGates(Request $request, string $default): ScanGates
    {
        $data = $request->getBodyParams();
        $raw = is_string($data['scan_gates'] ?? null) ? trim($data['scan_gates']) : '';
        if ($raw !== '') {
            return ScanGates::fromString($raw);
        }
        return ScanGates::fromString($default);
    }
}
