<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\Config;
use App\Config\Loading\ConfigNormalizer;
use App\Config\Model\Library;
use App\Config\Model\LibraryDefaultView;
use App\Config\Model\LibraryIds;
use App\Config\Model\LibraryPath;
use App\Config\Model\MediaKind;
use App\Config\Registry\LibraryRegistry;
use App\Config\Registry\ProviderAvailability;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Files\AppFileBoundary;
use App\Core\Files\DirectoryWriteProbe;
use App\Core\Files\DirectoryWriteProbeRepository;
use App\Core\Files\NetworkShareLookup;
use App\Core\Files\PathAnswerProbe;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Files\WriteProbeKind;
use App\Core\Files\WriteProbeStatus;
use App\Core\Http\RequestJson;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\PathReachability;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Access\LibraryRootWriteVerifier;
use App\Library\Cleanup\LibraryDataPurger;
use App\Library\Libraries\LibraryEditLock;
use App\Library\Libraries\LibraryRepository;
use App\Library\Services\LibraryConfigSyncService;
use App\Library\Statistics\LibraryStatisticsService;
use App\Library\Watch\WatchScopeRecord;
use App\Realtime\Mercure\MercureTopics;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Web\Config\Icon;
use App\Web\Http\JsonResponseHeader;
use App\Web\Http\QueuedReadEvent;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\MediaInfoWaitingCallout;
use App\Web\Presenters\OwedRefreshCallout;
use App\Web\Presenters\PathStatusPresenter;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\ConnectionFirstFill;
use App\Web\Services\LibraryPathMetadata;
use App\Web\Services\LibraryPathMetadataFields;
use App\Web\Services\LibraryPathMetadataSaved;
use App\Web\Services\LibraryPathMoveFollowUp;
use App\Web\Services\MediaServerFolderCheck;
use App\Web\Services\RebuildTitleMetadataTaskLauncher;
use App\Web\Services\SelectedLibraryPaths;
use App\Web\Services\TitleFolderList;
use App\Web\Setup\SetupConnections;
use App\Web\Templating\ViewRenderer;

/**
 * The Libraries settings page: the libraries, their paths, and the live checks the path
 * dialog shows while it is typed into.
 *
 * Every save goes through {@see LibraryConfigSyncService} and answers with the page's master
 * and detail partial.
 */
class LibraryController
{
    /**
     * The last finding produced for a path, keyed by path.
     *
     * Instance state is correct on the long-lived object a FrankenPHP worker holds,
     * because {@see UnreachableRootGuard} owns the expiry: an entry is replaced the next
     * time that root is probed, and read only while the guard is refusing to probe it.
     *
     * @var array<string, string>
     */
    private array $lastVerdict = [];

    /** The answer header of a library save that names the id of the library it saved. */
    public const string SAVED_KEY_HEADER = 'X-Library-Key';

    /**
     * The config-only path keys a path save keeps from the stored entry when the request
     * does not post them. The dialog never posts `episode_notations`, and posts
     * `title_folder_exceptions` as JSON.
     *
     * @var list<string>
     */
    private const array UNPOSTED_PATH_KEYS = ['episode_notations', 'title_folder_exceptions', 'episode_order', ...LibraryPath::METADATA_KEYS];

    public function __construct(
        private readonly LibraryRepository                         $libraryRepository,
        private readonly LibraryStatisticsService                  $libraryStatisticsService,
        private readonly ViewRenderer                              $viewRenderer,
        private readonly ResultHandler                             $resultHandler,
        private readonly TaskHandler                               $taskHandler,
        private readonly LibraryConfigSyncService                  $libraryConfigSyncService,
        private readonly LoggerInterface                            $logger,
        private readonly ConnectionRegistry                        $connectionRegistry,
        private readonly LibraryRegistry                            $libraryRegistry,
        private readonly \App\Realtime\Mercure\MercureSettings     $mercureSettings,
        private readonly \App\Library\Watch\WatcherCapability $watcherCapability,
        private readonly LibraryDataPurger                         $libraryDataPurger,
        private readonly Config                                    $config,
        private readonly ProviderAvailability                      $providerAvailability,
        private readonly UnreachableRootGuard                      $rootGuard,
        private readonly LibraryRootWriteVerifier                  $libraryRootWriteVerifier,
        private readonly DirectoryWriteProbeRepository             $directoryWriteProbes,
        private readonly OwedRefreshCallout                        $owedRefreshCallout,
        private readonly MediaServerFolderCheck                    $mediaServerFolderCheck,
        private readonly TaskRegistry $taskRegistry,
        private readonly TitleFolderList                           $titleFolderList,
        private readonly PathAnswerProbe                           $pathAnswerProbe,
        private readonly WatchScopeRecord                          $watchScopeRecord,
        private readonly NetworkShareLookup                        $networkShareLookup,
        private readonly ConnectionFirstFill                       $connectionFirstFill,
        private readonly LibraryPathMetadata                       $pathMetadata,
        private readonly RebuildTitleMetadataTaskLauncher                 $rebuildTitleMetadataTaskLauncher,
        private readonly MediaInfoWaitingCallout                   $mediaInfoWaiting,
        private readonly LibraryPathMoveFollowUp                   $libraryPathMoveFollowUp,
        private readonly LibraryEditLock                           $libraryEditLock,
    ) {}

    public function index(Request $request): Response
    {
        $result = $this->libraryRepository->listLibrariesWithPaths()->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->warning('index listLibrariesWithPaths failed error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 500);
        }

        // The database config_key stays in step with config.json on every boot and save,
        // because LibraryRepository::upsertLibraryFromConfig() binds it to the config id,
        // so it is rendered directly and needs no name-matching overlay.
        $libraries = $result->getValue();
        $libraries = $this->mergeConfigOnlyKeys($libraries);

        $payload = [
            'libraries'                  => $libraries,
            // Usable only, not every connection: this page BINDS paths to connections,
            // and a path bound to a disabled or keyless one syncs nothing forever. See
            // {@see usableConnectionArrays()}.
            'connections'                => $this->usableConnectionArrays(),
            // The unfiltered list sits beside it for labeling only. A path bound before
            // its connection was disabled keeps that binding visible and intact. The
            // dropdowns never offer an unusable connection, and a path dialog that omitted
            // the one already stored renders an empty-looking field, so the media-server
            // cards, which post their checked boxes, drop the stored id on the next save of
            // an unrelated field.
            'all_connections'            => $this->connectionArrays(),
            'enabled_provider_services'  => $this->providerAvailability->sourceKeys(),
            'library_stats'              => $this->libraryStatsByKey($libraries),
            'connection_names'           => $this->connectionNames(),
            'connection_types'           => $this->connectionTypes(),
            'inotify_supported'          => $this->watcherCapability->isSupported(),
            'inotify_unsupported_reason' => $this->watcherCapability->unsupportedReason(),
            'unwritable_paths'           => $this->unwritablePaths(),
            'watch_scope'                => $this->watchScope(),
            'path_metadata'              => $this->pathMetadataSummaries(),
        ];

        if ($request->wantsJson()) {
            return Response::json(['ok' => true, 'data' => $payload]);
        }

        // The callout belongs to the page, so the JSON twin of this route leaves it out.
        $payload['owed_refresh_groups'] = $this->owedRefreshCallout->groups();
        // Counting the files that wait for MediaInfo reads every live file row, so the page only
        // says whether to load the callout, and the callout counts once the page has painted.
        $payload['mediainfo_waiting_shown'] = $this->mediaInfoWaiting->isShown();
        // The NFO reading a path added in the dialog starts with, which Setup's Connections step sets.
        $payload['new_path_reads_nfo'] = $this->config->settingBool(SetupConnections::READ_NFO);
        $content = $this->viewRenderer->render('pages/settings/libraries.php', $payload);
        $html = $this->viewRenderer->render('layout.php', [
            'pageTitle'  => 'Library Settings',
            'activeNav'  => 'libraries',
            'contentHtml'    => $content,
            'mercureUrl' => $this->mercureSettings->subscribeUrl([MercureTopics::tasks(), MercureTopics::mem()]),
        ]);

        return Response::html($html);
    }

    public function verifyPath(Request $request): Response
    {
        $data = $request->getBodyParams();
        $candidatePath = Cast::toString($data['path'] ?? $request->getStringInput('path', ''));

        $result = $this->libraryConfigSyncService->verifyLibraryPath($candidatePath)->asAnswer()->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->notice('verifyPath verification failed error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 400);
        }

        $payload = $result->getValue();
        if (!($payload['exists'] ?? false)) {
            $this->logger->notice('verifyPath path does not exist on disk path=' . Cast::toString($payload['path'] ?? $candidatePath), LogCategory::forClass(self::class));
            return Response::json([
                'ok'    => false,
                'error' => 'Path does not exist on disk: ' . Cast::toString($payload['path'] ?? $candidatePath),
                'data'  => $payload,
            ], 400);
        }

        return Response::json([
            'ok'      => true,
            'message' => 'Path exists on disk.',
            'data'    => $payload,
        ]);
    }

    /**
     * The master and detail of the Libraries page, which every library and path endpoint
     * answers with so the page redraws from one partial.
     *
     * @param array<int, array<string, mixed>> $libraries
     */
    private function libraryListHtml(array $libraries): string
    {
        return $this->viewRenderer->render('partials/settings/libraries/master-detail.php', [
            'libraries'                  => $libraries,
            'library_stats'              => $this->libraryStatsByKey($libraries),
            'connection_names'           => $this->connectionNames(),
            'connection_types'           => $this->connectionTypes(),
            'inotify_supported'          => $this->watcherCapability->isSupported(),
            'inotify_unsupported_reason' => $this->watcherCapability->unsupportedReason(),
            'enabled_provider_services'  => $this->providerAvailability->sourceKeys(),
            'unwritable_paths'           => $this->unwritablePaths(),
            'watch_scope'                => $this->watchScope(),
            'path_metadata'              => $this->pathMetadataSummaries(),
        ]);
    }

    /**
     * What each library path's metadata choices are, as its dialog's row says them, keyed on the
     * normalized path.
     *
     * @return array<string, string>
     */
    private function pathMetadataSummaries(): array
    {
        $summaries = [];
        foreach ($this->libraryRegistry->getLibraries() as $library) {
            foreach ($library->paths as $path) {
                $summaries[PathNormalizer::normalize($path->path)] = $this->pathMetadata->summary($path);
            }
        }

        return $summaries;
    }

    /**
     * What the watcher's last fill found about each library path, keyed on the normalized path,
     * for the Watch column and the path dialog's folder count. A record read and never a walk.
     *
     * @return array<string, array{state: string, directories: int, complete: bool}>
     */
    private function watchScope(): array
    {
        $read = $this->watchScopeRecord->read()->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return [];
        }

        $scope = [];
        foreach (WatchScopeRecord::byNormalizedPath($read->getValue()) as $path => $measure) {
            $scope[$path] = [
                'state'       => $measure->state->value,
                'directories' => $measure->directories,
                'complete'    => $measure->complete,
            ];
        }

        return $scope;
    }

    /**
     * What the operating system said about each library path the last write test could not write,
     * for the warning beside the path.
     *
     * A record read and never a probe, for the reason the health checks give: this renders on
     * the request path and a library path is a share. A folder the app cannot open is left out,
     * because the page names it above the list.
     *
     * @return array<string, string>
     */
    private function unwritablePaths(): array
    {
        $result = $this->directoryWriteProbes->all()->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return [];
        }

        $paths = [];
        foreach ($result->getValue() as $path => $record) {
            if ($record->kind === WriteProbeKind::Library
                && $record->status === WriteProbeStatus::NotWritable
                && $record->detail !== DirectoryWriteProbe::REFUSED_DETAIL) {
                $paths[$path] = $record->detail;
            }
        }

        return $paths;
    }

    /**
     * The cached statistics of each library, by config key, for the detail's tiles.
     *
     * A cache read only, never a computation: a stale entry is served with its flag and a
     * library that was never measured maps to null, so the page paints at once however
     * large the library is. The statistics task fills the cache.
     *
     * @param array<int, array<string, mixed>> $libraries
     * @return array<string, array{title_count: int, file_count: int, folder_count: int, total_size_bytes: int, recently_added_30d: int, missing_mediainfo_count: int, computed_at: string, stale: bool}|null>
     */
    private function libraryStatsByKey(array $libraries): array
    {
        $ttlSeconds = max(1, $this->config->settingInt('ui.library_stats_ttl_minutes')) * 60;
        $out = [];
        foreach ($libraries as $library) {
            $key = Cast::toString($library['config_key'] ?? '');
            $id = Cast::toInt($library['id'] ?? 0);
            if ($key === '' || $id <= 0) {
                continue;
            }
            $result = $this->libraryStatisticsService->getStats($id, allowStale: true, ttlSeconds: $ttlSeconds);
            $stats = $result->isSuccess() ? $result->getValue() : [];
            if (!is_array($stats) || Cast::toString($stats['computed_at'] ?? '') === '') {
                $out[$key] = null;
                continue;
            }
            $out[$key] = [
                'title_count'             => Cast::toInt($stats['title_count'] ?? 0),
                'file_count'              => Cast::toInt($stats['file_count'] ?? 0),
                'folder_count'            => Cast::toInt($stats['folder_count'] ?? 0),
                'total_size_bytes'        => Cast::toInt($stats['total_size_bytes'] ?? 0),
                'recently_added_30d'      => Cast::toInt($stats['recently_added_30d'] ?? 0),
                'missing_mediainfo_count' => Cast::toInt($stats['missing_mediainfo_count'] ?? 0),
                'computed_at'             => Cast::toString($stats['computed_at']),
                'stale'                   => !empty($stats['_is_stale']),
            ];
        }

        return $out;
    }

    /**
     * Connection config key to display name, for the labels a path's binding renders.
     *
     * @return array<string, string>
     */
    private function connectionNames(): array
    {
        $names = [];
        foreach ($this->connectionArrays() as $connection) {
            $id = Cast::toString($connection['id'] ?? '');
            if ($id !== '') {
                $names[$id] = Cast::toString($connection['name'] ?? $id);
            }
        }

        return $names;
    }

    /**
     * Connection config key to its lowercase type, for the brand marks of the Servers column.
     *
     * @return array<string, string>
     */
    private function connectionTypes(): array
    {
        $types = [];
        foreach ($this->connectionArrays() as $connection) {
            $id = Cast::toString($connection['id'] ?? '');
            if ($id !== '') {
                $types[$id] = strtolower(Cast::toString($connection['type'] ?? ''));
            }
        }

        return $types;
    }

    /**
     * Add a library, or change the name, description, and Default View of one, and return the
     * re-rendered list partial.
     *
     * The dialog has no field for the library's id. A new library takes its id from its name,
     * with a number added while another library or a work folder has it, and an edited library
     * keeps its id, which only config.json changes. The answer names the id in
     * {@see self::SAVED_KEY_HEADER}, so the page can select the library it saved.
     *
     * POST /settings/libraries/upsert
     */
    public function upsertLibrary(Request $request): Response
    {
        return $this->libraryEditLock->hold(fn(): Response => $this->upsertLibraryUnderLock($request));
    }

    /** {@see upsertLibrary()} once it holds the edit lock, so no other edit of the libraries runs beside it. */
    private function upsertLibraryUnderLock(Request $request): Response
    {
        $body = $request->getBodyParams();
        $name = trim(Cast::toString($body['name'] ?? ''));
        $description = Cast::toString($body['description'] ?? '');
        $prevId = Cast::toString($body['_prev_id'] ?? '');
        // The Default View, which a request without it leaves as it is.
        $defaultView = array_key_exists('default_view', $body) ? ['default_view' => LibraryDefaultView::fromConfig($body['default_view'])->value] : [];

        if ($name === '') {
            $this->logger->notice('upsertLibrary missing a name', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Enter a name for the library.'], 400);
        }
        $held = $this->refusedWhileHeld();
        if ($held !== null) {
            return $held;
        }

        $libraries = [];
        $libsResult = $this->libraryRepository->listLibrariesWithPaths();
        if ($libsResult->isSuccess()) {
            $libraries = $this->mergeConfigOnlyKeys($libsResult->getValue());
        }

        $taken = array_map(static fn(Library $library): string => $library->id, $this->libraryRegistry->getLibrariesAndWorkFolders());
        $edited = null;
        /** @var array{id?: int, config_key?: string} $lib */
        foreach ($libraries as $index => $lib) {
            $cfgKey = Cast::toString($lib['config_key'] ?? Cast::toString($lib['id'] ?? ''));
            $taken[] = $cfgKey;
            if ($prevId !== '' && $cfgKey === $prevId) {
                $edited = $index;
            }
        }

        if ($prevId !== '' && $edited === null) {
            $this->logger->notice('upsertLibrary unknown library id=' . $prevId, LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'The library was not found, because it was deleted. Reload the page.'], 400);
        }
        if ($edited !== null) {
            $id = $prevId;
            $libraries[$edited] = array_merge((array) $libraries[$edited], ['name' => $name, 'description' => $description], $defaultView);
        } else {
            $id = LibraryIds::fromName($name, array_values(array_unique($taken)));
            $libraries[] = ['config_key' => $id, 'name' => $name, 'description' => $description, 'paths' => []] + $defaultView;
        }

        $servingBefore = $this->connectionFirstFill->beforeSave();
        $result = $this->libraryConfigSyncService->saveLibraries($libraries)->asAnswer()
            ->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->notice('upsertLibrary saveLibraries failed error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 400);
        }
        $queued = $this->connectionFirstFill->afterSave($servingBefore);

        $libraries = [];
        $libsResult = $this->libraryRepository->listLibrariesWithPaths();
        if ($libsResult->isSuccess()) {
            $libraries = $this->mergeConfigOnlyKeys($libsResult->getValue());
        }

        return $this->sayingWhatIsQueued(Response::html($this->libraryListHtml($libraries)), 'The library is saved', $queued)
            ->withHeader(self::SAVED_KEY_HEADER, $id);
    }

    /**
     * Delete a library and return the re-rendered list partial.
     *
     * POST /settings/libraries/delete
     *
     * With `purge=1` the library's scanned data is destroyed first (the option
     * the delete dialog escalates into). Purge before delete is not a
     * preference: {@see LibraryDataPurger::purgeByLibrary()} finds its rows via
     * the library's own affinity, so once the config row is gone there is nothing left to
     * resolve them by, and the data is stranded rather than purged.
     */
    public function deleteLibrary(Request $request): Response
    {
        return $this->libraryEditLock->hold(fn(): Response => $this->deleteLibraryUnderLock($request));
    }

    /** {@see deleteLibrary()} once it holds the edit lock, so no other edit of the libraries runs beside it. */
    private function deleteLibraryUnderLock(Request $request): Response
    {
        $body = $request->getBodyParams();
        $deleteId = Cast::toString($body['_prev_id'] ?? $body['id'] ?? '');

        if ($deleteId === '') {
            $this->logger->notice('deleteLibrary missing library ID', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Library ID is required.'], 400);
        }
        // Asked before the purge, which cannot be undone when the save after it is refused.
        $held = $this->refusedWhileHeld();
        if ($held !== null) {
            return $held;
        }

        $libraries = [];
        $libsResult = $this->libraryRepository->listLibrariesWithPaths();
        if ($libsResult->isSuccess()) {
            $libraries = $this->mergeConfigOnlyKeys($libsResult->getValue());
        }

        $matchesDeleted = static function ($lib) use ($deleteId): bool {
            /** @var array{id?: int, config_key?: string} $lib */
            $cfgKey = Cast::toString($lib['config_key'] ?? Cast::toString($lib['id'] ?? ''));
            return $cfgKey === $deleteId;
        };

        $purged = false;
        if ($this->wantsPurge($request)) {
            $libraryDbId = 0;
            foreach ($libraries as $lib) {
                if ($matchesDeleted($lib)) {
                    /** @var array{id?: int} $lib */
                    $libraryDbId = Cast::toInt($lib['id'] ?? 0);
                    break;
                }
            }
            if ($libraryDbId <= 0) {
                $this->logger->notice('deleteLibrary purge requested for unknown library key=' . $deleteId, LogCategory::forClass(self::class));
                return Response::json(['ok' => false, 'error' => 'Unknown library.'], 404);
            }

            $purgeResult = $this->libraryDataPurger->purgeByLibrary($libraryDbId)
                ->log($this->resultHandler, __METHOD__);
            if ($purgeResult->isFailure()) {
                // Nothing has been deleted yet, so this is a clean stop.
                $this->logger->warning('deleteLibrary purge failed error=' . $purgeResult->getMessage(), LogCategory::forClass(self::class));
                return Response::json([
                    'ok'    => false,
                    'error' => 'Purge failed, and the library was not deleted. ' . ReaderMessage::of($purgeResult),
                ], 500);
            }
            $purged = true;
        }

        $libraries = array_values(array_filter(
            $libraries,
            static fn($lib): bool => !$matchesDeleted($lib),
        ));

        $result = $this->libraryConfigSyncService->saveLibraries($libraries)->asAnswer()
            ->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->notice('deleteLibrary saveLibraries failed error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return Response::json([
                'ok' => false,
                // The purge already happened and cannot be undone. Reporting a
                // bare "Delete failed" here would leave the user believing their
                // scanned data survived, so say plainly which half went through.
                'error' => $this->deleteFailedMessage($purged, 'library') . ReaderMessage::of($result),
            ], 400);
        }

        $libraries = [];
        $libsResult = $this->libraryRepository->listLibrariesWithPaths();
        if ($libsResult->isSuccess()) {
            $libraries = $this->mergeConfigOnlyKeys($libsResult->getValue());
        }

        $html = $this->libraryListHtml($libraries);

        return Response::html($html);
    }

    /**
     * Report, while the user types, whether a library path exists and is a folder.
     *
     * POST /settings/libraries/validate-path
     *
     * It is a preview of the save rather than a softer version of it. {@see upsertPath()}
     * enforces every case it reports, refusing a file directly and a missing path through
     * `saveLibraries(requirePathsExist: true)`, so the two have to agree. Inviting the user
     * to save anyway leaves the save refusing with a raw `[ConfigNormalizer]` line. A
     * settings bundle and a restore are the deployments that legitimately carry paths this
     * host cannot resolve, and those pass `requirePathsExist: false`. See
     * {@see \App\Backup\SettingsBundle\ConfigBundleSection::importLibraries()}. Somebody typing
     * into this dialog is looking at the machine they are configuring.
     *
     * When a path is unreachable, {@see \App\Core\Utils\PathReachability} supplies the
     * reason. On Windows that is usually a mapped network drive, which exists only inside
     * the login session that mapped it and never inside the app's service.
     *
     * It is CSRF-guarded like every other POST on this controller, even though it only
     * reads. The guard is the kernel's, in {@see \App\Web\Security\CsrfGuard}, so opting
     * out would mean an entry in {@see \App\Web\Security\CsrfExemptRouteRegistry} and an
     * argument for it. The token costs nothing here, because the layout's `hx-headers` on
     * `<body>` puts it on every HTMX request.
     */
    public function validatePath(Request $request): Response
    {
        $path = trim(Cast::toString($request->getBodyParams()['path'] ?? ''));

        if ($path === '') {
            return Response::html(
                '<span class="dir-status--muted">' . Icon::StatusInfo->html() . ' Enter a folder path</span>',
            );
        }

        // A share is named from the mount table before the path is asked anything, so the
        // dialog's monitoring note opens even while the share is silent.
        $shareMarker = $this->networkShareLookup->isNetworkShare($path) ? '<span data-network-share hidden></span>' : '';
        $answer = static fn(string $html): Response => Response::html($html . $shareMarker);

        // Asked first in a child, because a silent share or a Mac privacy prompt nobody has
        // answered holds the first stat in the kernel, and the line would stay blank as long.
        // The child's start gets the same patience, so the request holds a worker at most twice
        // that, and a child not started by then leaves the path unchecked rather than asked here.
        $patience = SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS;
        $answers = $this->pathAnswerProbe->await([$path], $patience, static fn(): bool => false, $patience);
        if ($answers->unchecked !== []) {
            $this->logger->notice(sprintf(
                'The process that asks whether %s answers did not start within %d s, so the library path field shows it as not checked yet.',
                LogText::path($path),
                (int) $patience,
            ), LogCategory::forClass(self::class));

            return $answer(PathStatusPresenter::notChecked());
        }
        if ($answers->unanswered !== []) {
            return $answer(PathStatusPresenter::silent(PathReachability::silentMessage($path, $patience)));
        }

        if (is_file($path)) {
            return $answer(
                '<span class="dir-status--error"><i class="' . Icon::StatusNegative->classes() . '"></i>'
                . ' That is a file, not a folder. A library path must be the folder that holds your media.</span>',
            );
        }

        if (!is_dir($path)) {
            return $answer(PathStatusPresenter::unreachable(PathReachability::verdict($path), $path));
        }

        $boundary = AppFileBoundary::folderRefusal($path, $this->config);
        if ($boundary !== null) {
            return $answer(
                '<span class="dir-status--error"><i class="' . Icon::StatusNegative->classes() . '"></i> '
                . ViewEscape::escape($boundary) . '</span>',
            );
        }

        $duplicate = $this->pathAlreadyConfigured($path, trim(Cast::toString($request->getBodyParams()['orig_path'] ?? '')));
        if ($duplicate !== '') {
            return $answer(
                '<span class="dir-status--warn"><i class="' . Icon::StatusWarning->classes() . '"></i>'
                . ' Folder exists, but it is already covered by <code>'
                . ViewEscape::escape($duplicate) . '</code>.</span>',
            );
        }

        // The two answers below carry `data-folder-exists`, which is how the dialog knows to ask
        // the media servers about this folder. A covered folder is refused on save, so it does not.
        //
        // Whether the app can write into it, asked by writing. The folder exists and is not
        // already covered, so this is the last thing left to say about it, and saying it
        // while the dialog is open is what stops a library being added that every task will
        // later refuse one job log at a time. The Access field is left alone: read only is a
        // choice the user makes, and the app pre-selecting it would hide the fault behind a
        // setting they never chose.
        $verified = $this->libraryConfigSyncService->verifyLibraryPath($path);
        $writable = $verified->isSuccess() ? ($verified->getValue()['writable'] ?? null) : null;
        if ($writable === false) {
            $detail = Cast::toString($verified->getValue()['detail'] ?? '');
            $fault = match ($detail) {
                DirectoryWriteProbe::UNDELETABLE_DETAIL => 'Tabularr can add files here and not delete them',
                ''                                      => 'this folder can be read and not written',
                default                                 => 'this folder can be read and not written: ' . $detail,
            };

            return $answer(
                '<span class="dir-status--warn" data-folder-exists><i class="' . Icon::StatusWarning->classes() . '"></i>'
                . ' Folder exists, but ' . ViewEscape::escape($fault)
                . '. Tabularr treats it as read only until that changes.</span>',
            );
        }

        return $answer(
            '<span class="dir-status--ok" data-folder-exists><i class="' . Icon::ActionSucceeded->classes() . '"></i> Folder exists</span>',
        );
    }

    /**
     * Which media servers hold the folder a library path names, one entry per usable server.
     *
     * POST /settings/libraries/media-server-folders
     *
     * The path dialog asks once validate-path reports that the folder exists, and checks the
     * servers that hold it. A server that does not answer is an `unknown` entry with its
     * reason rather than a failed request. It is CSRF-guarded for the reason
     * {@see validatePath()} gives.
     */
    public function mediaServerFolders(Request $request): Response
    {
        $path = trim(Cast::toString($request->getBodyParams()['path'] ?? ''));

        $result = $this->mediaServerFolderCheck->forPath($path)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->notice('mediaServerFolders refused path="' . LogText::path($path) . '" error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 400);
        }

        return Response::json(['ok' => true, 'path' => $path, 'servers' => $result->getValue()]);
    }

    /**
     * One page of the path dialog's title folder exceptions list.
     *
     * POST /settings/libraries/path/title-folders
     *
     * It reads the path, the Title Folders setting and the working exceptions as the dialog
     * holds them, unsaved, and answers with the list partial. It is CSRF-guarded for the
     * reason {@see validatePath()} gives.
     */
    public function titleFolders(Request $request): Response
    {
        $body = $request->getBodyParams();
        $titleDepth = max(1, Cast::toInt($body['title_depth'] ?? 1));
        $view = Cast::toString($body['view'] ?? '') === TitleFolderList::VIEW_ALL ? TitleFolderList::VIEW_ALL : TitleFolderList::VIEW_CHANGED;
        $search = Cast::toString($body['q'] ?? '');
        $data = [
            'folderPage'     => null,
            'folderView'     => $view,
            'folderSearch'   => $search,
            'pathTitleDepth' => $titleDepth,
            'folderError'    => '',
        ];

        $exceptions = self::postedExceptions($body['title_folder_exceptions'] ?? '[]', $titleDepth);
        if ($exceptions === null) {
            $data['folderError'] = 'The title folder exceptions could not be read.';

            return Response::html($this->viewRenderer->render('partials/settings/libraries/title-folder-exceptions-list.php', $data));
        }
        $depthByFolder = [];
        foreach ($exceptions as $exception) {
            $depthByFolder[$exception['folder']] = $exception['title_depth'];
        }

        $result = $this->titleFolderList
            ->page(Cast::toString($body['path'] ?? ''), $titleDepth, $depthByFolder, $view, $search, Cast::toInt($body['page'] ?? 1))
            ->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $data['folderError'] = ReaderMessage::of($result);
        } else {
            $data['folderPage'] = $result->getValue();
        }

        return Response::html($this->viewRenderer->render('partials/settings/libraries/title-folder-exceptions-list.php', $data));
    }

    /**
     * The title folder exceptions a request posts as a JSON list, or null when it is not one.
     *
     * An entry equal to what `$titleDepth` already gives is dropped, as the normalizer drops
     * it, so a no-op entry never reads as a change. The normalizer validates the names and
     * depths on save.
     *
     * @return list<array{folder: string, title_depth: int}>|null
     */
    private static function postedExceptions(mixed $raw, int $titleDepth): ?array
    {
        $decoded = RequestJson::decodeValue(Cast::toString($raw), $error);
        if ($error !== null || !is_array($decoded) || !array_is_list($decoded)) {
            return null;
        }

        $exceptions = [];
        foreach ($decoded as $entry) {
            if (!is_array($entry) || !is_string($entry['folder'] ?? null) || !is_int($entry['title_depth'] ?? null)) {
                return null;
            }
            if ($entry['title_depth'] + 1 === $titleDepth) {
                continue;
            }
            $exceptions[] = ['folder' => $entry['folder'], 'title_depth' => $entry['title_depth']];
        }

        return $exceptions;
    }

    /**
     * Exceptions in one order, so two lists that name the same folders at the same depths
     * compare equal.
     *
     * @param array<array-key, mixed> $exceptions
     * @return list<string>
     */
    private static function exceptionSet(array $exceptions): array
    {
        $set = [];
        foreach ($exceptions as $entry) {
            if (is_array($entry)) {
                $set[] = PathNormalizer::onDiskKey(Cast::toString($entry['folder'] ?? '')) . '=' . Cast::toInt($entry['title_depth'] ?? 0);
            }
        }
        sort($set);

        return $set;
    }

    /**
     * Which configured library paths this machine cannot open right now, and which of them
     * this pass did not check.
     *
     * POST /settings/libraries/reachability
     *
     * The page loads it after the list has painted, never during a render, because probing
     * an unreachable share costs about 30 s for a UNC whose host is not answering. Every
     * probe goes through {@see UnreachableRootGuard}, so an unanswering root costs one
     * timeout per {@see SettingsRegistry::UNREACHABLE_ROOT_RETRY_SECONDS} rather than one
     * per visit, and this request holds a PHP worker only for what it probes. One request
     * answers for every path; see {@see PathStatusPresenter::libraryReachability()}.
     *
     * An empty body means every path was checked and every one opened.
     */
    public function pathReachability(Request $request): Response
    {
        $result = $this->libraryRepository->listPathStrings()->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return Response::html('');
        }

        $paths = [];
        $seen = [];
        foreach ($result->getValue() as $configured) {
            $path = trim(Cast::toString($configured));
            if ($path !== '' && !isset($seen[$path])) {
                $seen[$path] = true;
                $paths[] = $path;
            }
        }

        if ($request->getBoolInput('retry')) {
            $this->rootGuard->retryNow($paths);
            foreach ($paths as $path) {
                unset($this->lastVerdict[$path]);
            }
        }

        $unreachable = [];
        $deferred = [];
        foreach ($paths as $path) {
            $exists = $this->rootGuard->directoryExists($path);
            if ($exists === true) {
                unset($this->lastVerdict[$path]);
                continue;
            }

            if ($exists === null) {
                // The guard is skipping this root, so this pass learned nothing about the
                // path. The finding it last produced stands until a probe replaces it,
                // which keeps the callout from flickering empty every time a dead share is
                // inside its retry window. A path with no earlier finding is reported as
                // unchecked, because dropping it from the answer reads as reachable.
                if (isset($this->lastVerdict[$path])) {
                    $unreachable[$path] = $this->lastVerdict[$path];
                    continue;
                }

                $deferred[$path] = $this->skipReason($path);
                continue;
            }

            $unreachable[$path] = $this->lastVerdict[$path] = $this->verdictFor($path);
        }

        return Response::html(PathStatusPresenter::libraryReachability($unreachable, $deferred));
    }

    /**
     * Why this pass did not check the path, said without probing storage.
     *
     * {@see UnreachableRootGuard::directoryExists()} answers null for a root inside its
     * retry window and for a request whose probing budget is spent, and the two are
     * different things to a reader deciding whether to look at the NAS.
     * {@see UnreachableRootGuard::markedRoots()} separates them from state this process
     * already holds.
     */
    private function skipReason(string $path): string
    {
        if (array_key_exists($this->rootGuard->rootOf($path), $this->rootGuard->markedRoots())) {
            return 'The storage holding this path answered too slowly, so it is left alone '
                . 'until the next check.';
        }

        return 'This check ran out of probing time before it reached this path.';
    }

    /**
     * Describes why a path cannot be opened without rechecking a marked slow root.
     *
     * A marked root already identifies slow storage. Other paths use
     * {@see PathReachability::verdict()} to distinguish missing and unreadable folders.
     */
    private function verdictFor(string $path): string
    {
        if (array_key_exists($this->rootGuard->rootOf($path), $this->rootGuard->markedRoots())) {
            return 'The storage holding this path answered too slowly to check. '
                . 'The machine or share it lives on is probably offline.';
        }

        return PathReachability::verdict($path)->message;
    }

    /**
     * The paths this submission may save despite being unopenable here, which is at most
     * the one the user was shown and clicked "Add anyway" on.
     *
     * The acknowledgment carries the path rather than a boolean, and is honored only while
     * it matches what is being saved. That keeps it scoped to one submission with no
     * server-side state. Editing the field after acknowledging makes the two disagree, so
     * the save refuses again, which is right, because the warning the user accepted was
     * about a different path. A `1` survives that edit and waves through whatever replaced
     * it.
     *
     * Nothing is remembered between saves, and there is no setting for this.
     *
     * @return list<string>
     */
    private function acknowledgedPaths(Request $request, string $pathValue): array
    {
        $acknowledged = trim(Cast::toString($request->getBodyParams()['allow_unreachable'] ?? ''));
        if ($acknowledged === '' || !PathNormalizer::equalsOnDisk($acknowledged, $pathValue)) {
            return [];
        }

        // Worth a line in the log: the library that follows will scan nothing until the
        // path becomes reachable, and this is the record that it was a choice rather
        // than a fault. ScanOutcomeSentence says the same thing at the other end.
        $this->logger->warning(
            'upsertPath saving a path this machine cannot open, acknowledged by the user path=' . $pathValue,
            LogCategory::forClass(self::class),
        );

        return [$acknowledged];
    }

    /**
     * The configured path that already covers `$candidate`, whether as itself, an ancestor
     * or a descendant, or '' when none does. `$origPath`, the path being edited, never
     * counts against itself.
     *
     * It is checked across every library, unlike the overlap rejection in
     * {@see upsertPath()}, which refuses an overlap only inside the same library. Two
     * libraries pointing at the same tree is a supported if unusual setup, so this reports
     * rather than blocks. Accepting a folder the scanner already walks under another name
     * is how a library ends up double-counting.
     */
    private function pathAlreadyConfigured(string $candidate, string $origPath): string
    {
        $normalized = PathNormalizer::normalize($candidate);
        $orig = PathNormalizer::normalize($origPath);
        if ($normalized === '' || $normalized === '/') {
            return '';
        }

        $result = $this->libraryRepository->listPathStrings()->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return '';
        }

        foreach ($result->getValue() as $existing) {
            $existingNorm = PathNormalizer::normalize(Cast::toString($existing));
            if ($existingNorm === '' || $existingNorm === '/' || $existingNorm === $orig) {
                continue;
            }
            if ($existingNorm === $normalized
                || str_starts_with($normalized, $existingNorm . '/')
                || str_starts_with($existingNorm, $normalized . '/')) {
                return $existingNorm;
            }
        }

        return '';
    }

    /**
     * Upsert a path within a library and return the re-rendered list partial.
     *
     * POST /settings/libraries/path/upsert
     */
    public function upsertPath(Request $request): Response
    {
        return $this->libraryEditLock->hold(fn(): Response => $this->upsertPathUnderLock($request));
    }

    /** {@see upsertPath()} once it holds the edit lock, so no other edit of the libraries runs beside it. */
    private function upsertPathUnderLock(Request $request): Response
    {
        $body = $request->getBodyParams();
        $targets = SelectedLibraryPaths::targets($body);
        if ($targets !== null) {
            return $this->updatePaths($request, $targets);
        }
        $libraryKey = trim(Cast::toString($body['library_config_key'] ?? ''));
        $origPath = PathNormalizer::normalize(Cast::toString($body['orig_path'] ?? ''));
        $isNew = $origPath === '';

        $pathValue = Cast::toString($body['path'] ?? '');
        $mediaType = Cast::toString($body['media_type'] ?? 'unknown');
        $connectionId = Cast::toString($body['connection_id'] ?? '');
        $titleDepth = max(1, Cast::toInt($body['title_depth'] ?? 1));
        $inotifyEnabled = (bool) ($body['inotify_enabled'] ?? false);
        // The dialog's Access field. It posts a value on every save, so an absent key is a
        // request from somewhere else and means read and write, which is what a path had
        // before the field existed.
        $readOnly = (bool) ($body['read_only'] ?? false);
        $readNfo = (bool) ($body['read_nfo'] ?? false);
        // The checked media-server cards. None checked posts no key, which is an empty list
        // and means None, so an absent key is never read as unchanged.
        $mediaServerIds = [];
        $rawMediaServerIds = $body['media_servers'] ?? [];
        foreach (is_array($rawMediaServerIds) ? $rawMediaServerIds : [$rawMediaServerIds] as $rawId) {
            $key = trim(Cast::toString($rawId));
            if ($key !== '' && !in_array($key, $mediaServerIds, true)) {
                $mediaServerIds[] = $key;
            }
        }
        sort($mediaServerIds);
        // The dialog's Title Folder Exceptions as a JSON list. A request that posts none keeps
        // the stored list, through UNPOSTED_PATH_KEYS below.
        $postedExceptions = null;
        if (array_key_exists('title_folder_exceptions', $body)) {
            $postedExceptions = self::postedExceptions($body['title_folder_exceptions'], $titleDepth);
            if ($postedExceptions === null) {
                $this->logger->notice('upsertPath title_folder_exceptions is not a list', LogCategory::forClass(self::class));
                return Response::json(['ok' => false, 'error' => 'The title folder exceptions could not be read.'], 400);
            }
        }

        // The dialog's Metadata fields. A request that posts none keeps the stored values.
        $postedMetadata = $this->pathMetadata->posted($body);
        if ($postedMetadata->isFailure()) {
            $this->logger->notice('upsertPath metadata choices refused: ' . $postedMetadata->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($postedMetadata)], 400);
        }

        if ($pathValue === '') {
            $this->logger->notice('upsertPath path is required', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Path is required.'], 400);
        }
        // A regular file is wrong on every host, so unlike "does not exist" (see
        // validatePath() for why that one stays advisory) it is refused here too. The
        // dialog's live warning can be typed straight past. A share is asked from a child, and a
        // silent one leaves the path to the advisory check.
        if ($this->rootGuard->fileExists($pathValue) === true) {
            $this->logger->notice('upsertPath path is a file path=' . $pathValue, LogCategory::forClass(self::class));
            return Response::json([
                'ok'    => false,
                'error' => 'That path is a file, not a folder. A library path must be the folder that holds your media.',
            ], 400);
        }
        if ($libraryKey === '') {
            $this->logger->notice('upsertPath library_config_key is required', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Library is required.'], 400);
        }
        // The dialog opens a new path with no type, so a person chooses one rather than saving a
        // movie folder as Other by mistake. A request that posts no type at all keeps Other.
        if (trim($mediaType) === '') {
            $this->logger->notice('upsertPath media_type is required', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => "Choose the path's Media Type: Movie, Series, Music, or Other."], 400);
        }

        $libraries = [];
        $libsResult = $this->libraryRepository->listLibrariesWithPaths();
        if ($libsResult->isSuccess()) {
            $libraries = $this->mergeConfigOnlyKeys($libsResult->getValue());
        }

        $libraryIndex = $this->findLibraryIndexByConfigKey($libraries, $libraryKey);
        if ($libraryIndex === null) {
            $this->logger->notice('upsertPath unknown library key=' . $libraryKey, LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Unknown library.'], 400);
        }

        /** @var array{paths?: array<int, array{path?: string, media_type?: string, title_depth?: int, connection_config_key?: string, inotify_enabled?: bool, read_only?: bool, media_servers?: list<string>, episode_notations?: string, title_folder_exceptions?: list<array{folder: string, title_depth: int}>, episode_order?: string, read_nfo?: bool, metadata_source?: string, provider_language?: string, certification_country?: string, use_original_title?: bool|null}>} $library */
        $library = &$libraries[$libraryIndex];
        if (!is_array($library['paths'] ?? null)) {
            $library['paths'] = [];
        }
        $paths = &$library['paths'];

        // Locate the path being edited by its original path string.
        $existingIdx = null;
        if (!$isNew) {
            foreach ($paths as $pIdx => $existing) {
                if (PathNormalizer::normalize(Cast::toString($existing['path'] ?? '')) === $origPath) {
                    $existingIdx = $pIdx;
                    break;
                }
            }
            if ($existingIdx === null) {
                $this->logger->notice('upsertPath edit target path not found path=' . LogText::path($origPath), LogCategory::forClass(self::class));
                return Response::json(['ok' => false, 'error' => 'The path being edited no longer exists.'], 400);
            }
        }

        // Normalize path separators for the overlap check.
        $normalized = PathNormalizer::normalize($pathValue);

        // Validate no overlap with the OTHER paths in the same library.
        if ($normalized !== '' && $normalized !== '/') {
            foreach ($paths as $pIdx => $existing) {
                if ($existingIdx !== null && $pIdx === $existingIdx) {
                    continue;
                }
                $existingNorm = PathNormalizer::normalize(Cast::toString($existing['path'] ?? ''));
                if ($existingNorm === ''
                    || $existingNorm === '/'
                    || ($existingNorm !== $normalized
                        && !str_starts_with($normalized, $existingNorm . '/')
                        && !str_starts_with($existingNorm, $normalized . '/'))) {
                    continue;
                }
                $this->logger->notice('upsertPath path overlap path=' . $normalized . ' overlaps=' . $existingNorm, LogCategory::forClass(self::class));
                return Response::json([
                    'ok'    => false,
                    'error' => 'Path overlaps with "' . $existingNorm . '". Paths must not be parent/child of each other.',
                ], 400);
            }
        }

        // The answer to the path dialog's question when the edit leaves indexed files at the
        // old path and the user says they moved. The entry keeps its stored path, so the rest
        // of the edit saves now, and the response opens the Change Media Location dialog with
        // the two paths. Its preview and task re-point the files and the path together.
        $movedTo = '';
        if ($existingIdx !== null && $normalized !== $origPath && Cast::toString($body['location_choice'] ?? '') === 'move') {
            $movedTo = $normalized;
            $pathValue = Cast::toString($paths[$existingIdx]['path'] ?? $origPath);
        }

        // Change detection: skip save + scan when nothing changed
        $changed = $isNew;
        if (!$isNew && $existingIdx !== null) {
            $old = $paths[$existingIdx] ?? [];
            $oldMediaServerIds = [];
            foreach ((array) ($old['media_servers'] ?? []) as $rawId) {
                $key = trim(Cast::toString($rawId));
                if ($key !== '') {
                    $oldMediaServerIds[] = $key;
                }
            }
            sort($oldMediaServerIds);

            $changed = Cast::toString($old['path'] ?? '') !== $pathValue
                || Cast::toString($old['media_type'] ?? 'unknown') !== $mediaType
                || Cast::toString($old['connection_config_key'] ?? '') !== $connectionId
                || max(1, Cast::toInt($old['title_depth'] ?? 1)) !== $titleDepth
                || (bool) ($old['inotify_enabled'] ?? false) !== $inotifyEnabled
                || (bool) ($old['read_only'] ?? false) !== $readOnly
                || (bool) ($old['read_nfo'] ?? false) !== $readNfo
                // Both sides are sorted, so this compares the SET rather than the order
                // the checkboxes happened to post in.
                || $oldMediaServerIds !== $mediaServerIds
                || ($postedExceptions !== null
                    && self::exceptionSet((array) ($old['title_folder_exceptions'] ?? [])) !== self::exceptionSet($postedExceptions))
                || array_any($postedMetadata->getValue(), static fn(string|bool|null $value, string $key): bool => ($old[$key] ?? (is_string($value) ? '' : null)) !== $value);
        }

        if (!$changed) {
            $this->resultHandler->log(
                Result::success('Nothing changed in the path, media type, depth, exceptions, metadata choices, access, monitoring, or connection, so the save was skipped.', LogLevel::Debug),
                __METHOD__,
            );

            return $this->pathSavedResponse($request, $libraries, $pathValue, $origPath, $movedTo);
        }

        // Build entry and save
        $pathEntry = [
            'path'            => $pathValue,
            'media_type'      => $mediaType,
            'title_depth'     => $titleDepth,
            'inotify_enabled' => $inotifyEnabled,
            'read_only'       => $readOnly,
            'read_nfo'        => $readNfo,
            'media_servers'   => $mediaServerIds,
            ...$postedMetadata->getValue(),
        ];
        if ($connectionId !== '') {
            $pathEntry['connection_config_key'] = $connectionId;
        }
        if ($postedExceptions !== null) {
            $pathEntry['title_folder_exceptions'] = $postedExceptions;
        }
        // A key the request did not post keeps its stored value on an edit, and a new path
        // takes the default the normalizer gives an absent key.
        if ($existingIdx !== null) {
            $pathEntry += array_intersect_key($paths[$existingIdx], array_flip(self::UNPOSTED_PATH_KEYS));
        }

        if ($isNew) {
            $paths[] = $pathEntry;
        } else {
            $paths[$existingIdx] = $pathEntry;
        }

        $storedPath = $this->pathMetadata->stored($origPath);
        $servingBefore = $this->connectionFirstFill->beforeSave();
        $readNfoBefore = $existingIdx !== null && $this->libraryRegistry->findLibraryPathForPath($origPath)?->readsNfo() === true;
        $result = $this->libraryConfigSyncService->saveLibraries($libraries, acknowledgedPaths: $this->acknowledgedPaths($request, $pathValue))->asAnswer()
            ->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->notice('upsertPath saveLibraries failed error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 400);
        }
        $queued = $this->connectionFirstFill->afterSave($servingBefore);
        $savedPath = $this->pathMetadata->stored($pathValue);
        $asked = $savedPath === null ? null : $this->pathMetadata->saved($this->pathMetadata->plan($storedPath, $savedPath));
        // The values its NFO files gave leave the titles, which a scan of the path no longer sees to.
        if ($readNfoBefore && $this->libraryRegistry->findLibraryPathForPath($pathValue)?->readsNfo() !== true) {
            $this->rebuildTitleMetadataTaskLauncher->launch()->log($this->resultHandler, __METHOD__);
        }

        // Whether the app can write into the path that was just saved. This is the only
        // place a library root is probed, because saving a path is the deliberate action the
        // answer belongs to, and a scan writing into the library wakes every watcher on it.
        // It also drops the row when
        // the save marked the path read only, which is how the health row clears without a
        // scan. The registry is read again inside, so it sees the access this save wrote.
        $this->libraryRootWriteVerifier->verify([$pathValue]);

        $libraries = [];
        $libsResult = $this->libraryRepository->listLibrariesWithPaths();
        if ($libsResult->isSuccess()) {
            $libraries = $this->mergeConfigOnlyKeys($libsResult->getValue());
        }

        return $this->sayingWhatIsQueued(
            $this->pathSavedResponse($request, $libraries, $pathValue, $origPath, $movedTo),
            'The path is saved',
            $queued,
            $asked,
        );
    }

    /**
     * Saves the fields the person changed in the dialog of several selected paths, to each of them, and
     * answers with the list and the number of paths it changed. A field the person did not change keeps
     * each path's own value. A metadata field reaches only the paths whose media type has it, and NFO
     * reading only the paths with a media type, as the dialog of one path offers them.
     *
     * @param list<array{library: string, path: string}> $targets
     */
    private function updatePaths(Request $request, array $targets): Response
    {
        $body = $request->getBodyParams();
        if ($targets === []) {
            $this->logger->notice('updatePaths named no path', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Select at least one path.'], 400);
        }
        $chosen = SelectedLibraryPaths::chosen($body);
        $postedMetadata = $this->pathMetadata->posted(array_intersect_key($chosen, array_flip(LibraryPathMetadataFields::KEYS)));
        if ($postedMetadata->isFailure()) {
            $this->logger->notice('updatePaths metadata choices refused: ' . $postedMetadata->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($postedMetadata)], 400);
        }
        $metadata = $postedMetadata->getValue();

        $libsResult = $this->libraryRepository->listLibrariesWithPaths();
        $libraries = $libsResult->isSuccess() ? $this->mergeConfigOnlyKeys($libsResult->getValue()) : [];

        /** @var array<string, array{0: int, 1: int, 2: array<array-key, mixed>}> $found Each selected path and where it is, by its folder. */
        $found = [];
        foreach ($targets as $target) {
            $libraryIndex = $this->findLibraryIndexByConfigKey($libraries, $target['library']);
            $paths = $libraryIndex === null ? [] : $libraries[$libraryIndex]['paths'] ?? [];
            $pathIndex = null;
            $stored = [];
            foreach (is_array($paths) ? $paths : [] as $index => $path) {
                if (is_array($path) && PathNormalizer::equalsOnDisk(Cast::toString($path['path'] ?? ''), $target['path'])) {
                    $pathIndex = (int) $index;
                    $stored = $path;
                    break;
                }
            }
            if ($libraryIndex === null || $pathIndex === null) {
                $this->logger->notice('updatePaths selected path not found path=' . LogText::path($target['path']), LogCategory::forClass(self::class));
                return Response::json([
                    'ok'    => false,
                    'error' => 'A selected path is no longer in ' . SettingsPath::Libraries->value . ': ' . $target['path'] . '. Close the dialog and select the paths again.',
                ], 400);
            }
            $found[$target['library'] . "\0" . PathNormalizer::onDiskKey($target['path'])] = [$libraryIndex, $pathIndex, $stored];
        }

        $changed = [];
        foreach ($found as [$libraryIndex, $pathIndex, $old]) {
            $new = $old;
            foreach (['read_only', 'inotify_enabled'] as $flag) {
                if (array_key_exists($flag, $chosen)) {
                    $new[$flag] = $chosen[$flag] !== '' && $chosen[$flag] !== '0';
                }
            }
            $kind = MediaKind::fromPathType(Cast::toString($old['media_type'] ?? ''));
            if ($kind !== null && array_key_exists('read_nfo', $chosen)) {
                $new['read_nfo'] = $chosen['read_nfo'] !== '';
            }
            foreach (LibraryPathMetadataFields::partsOfKind($kind) as $part) {
                $key = LibraryPathMetadataFields::KEYS[$part->value];
                if (array_key_exists($key, $metadata)) {
                    $new[$key] = $metadata[$key];
                }
            }
            $differs = array_any($new, static fn(mixed $value, int|string $key): bool => !array_key_exists($key, $old) || $old[$key] !== $value);
            if ($differs) {
                $libraryPaths = is_array($libraries[$libraryIndex]['paths'] ?? null) ? $libraries[$libraryIndex]['paths'] : [];
                $libraryPaths[$pathIndex] = $new;
                $libraries[$libraryIndex]['paths'] = $libraryPaths;
                $changed[] = Cast::toString($old['path'] ?? '');
            }
        }

        if ($changed === []) {
            return JsonResponseHeader::apply(
                Response::html($this->libraryListHtml($libraries)),
                [QueuedReadEvent::NAME => ['message' => 'No path is saved, because every selected path already had these settings.']],
                $this->logger,
            );
        }

        $before = [];
        $readNfoStopped = false;
        foreach ($changed as $path) {
            $before[$path] = $this->pathMetadata->stored($path);
        }
        $result = $this->libraryConfigSyncService->saveLibraries($libraries)->asAnswer()->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->notice('updatePaths saveLibraries failed error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 400);
        }
        $plans = [];
        foreach ($before as $path => $stored) {
            $saved = $this->pathMetadata->stored($path);
            if ($saved !== null) {
                $plans[] = $this->pathMetadata->plan($stored, $saved);
            }
            $readNfoStopped = $readNfoStopped || ($stored?->readsNfo() === true && $saved?->readsNfo() !== true);
        }
        $asked = $plans === [] ? null : $this->pathMetadata->savedAll($plans);
        if ($readNfoStopped) {
            $this->rebuildTitleMetadataTaskLauncher->launch()->log($this->resultHandler, __METHOD__);
        }
        if (array_key_exists('read_only', $chosen)) {
            $this->libraryRootWriteVerifier->verify($changed);
        }

        $libsResult = $this->libraryRepository->listLibrariesWithPaths();
        $libraries = $libsResult->isSuccess() ? $this->mergeConfigOnlyKeys($libsResult->getValue()) : $libraries;
        $count = count($changed);
        $saidSaved = $count === count($found)
            ? CountFormatter::withNoun($count, 'path', 'paths') . ($count === 1 ? ' is saved.' : ' are saved.')
            : $count . ' of the ' . count($found) . ' selected paths ' . ($count === 1 ? 'is' : 'are') . ' saved. The other '
                . (count($found) - $count === 1 ? 'path' : CountFormatter::withNoun(count($found) - $count, 'path', 'paths')) . ' already had these settings.';

        return JsonResponseHeader::apply(
            Response::html($this->libraryListHtml($libraries)),
            [QueuedReadEvent::NAME => [
                'message' => implode(' ', [$saidSaved, ...($asked->said ?? [])]),
                ...(($asked->warns ?? false) ? ['warns' => true] : []),
            ]],
            $this->logger,
        );
    }

    /**
     * The response, with the event that says which full read the save queued for a connection it
     * made serve its first library.
     *
     * @param list<string> $queued
     * @param LibraryPathMetadataSaved|null $also What else the save did.
     */
    private function sayingWhatIsQueued(Response $response, string $saved, array $queued, ?LibraryPathMetadataSaved $also = null): Response
    {
        $events = QueuedReadEvent::of($saved, $queued, QueuedReadEvent::READ_PATH_LIBRARIES, $also->said ?? [], $also->warns ?? false);

        return $events === [] ? $response : JsonResponseHeader::apply($response, $events, $this->logger);
    }

    /**
     * The path save's answer, which queues the scan Save and Scan asked for and says when it was
     * refused. A path that is stored as posted takes it too, so Save and Scan can be pressed again
     * after a refusal.
     *
     * Scan on save is opt-in through `scan_after_save`. Unconditionally, setting up a library
     * one path at a time queues a scan per path while the user is still configuring.
     *
     * @param array<int, array<string, mixed>> $libraries
     */
    private function pathSavedResponse(Request $request, array $libraries, string $pathValue, string $origPath, string $movedTo): Response
    {
        if ($movedTo === '' && $this->wantsScanAfterSave($request)) {
            $scanResult = $this->taskHandler->launch([
                'task_key'        => $this->taskRegistry->scanKeyFor('scan'),
                'target_paths'   => [$pathValue],
                'trigger_source' => 'manual',
            ]);
            $this->resultHandler->log($scanResult, __METHOD__);
            if (!$scanResult->isSuccess()) {
                return JsonResponseHeader::apply(
                    Response::html($this->libraryListHtml($libraries)),
                    ['library-path-scan-refused' => [
                        'path'    => $pathValue,
                        'message' => 'The path is saved, but its scan was not queued. ' . ReaderMessage::of($scanResult),
                    ]],
                    $this->logger,
                    'HX-Trigger-After-Settle',
                );
            }
        }

        return $this->openLocationMove(Response::html($this->libraryListHtml($libraries)), $origPath, $movedTo);
    }

    /**
     * The path save's response, carrying the event that opens the Change Media Location dialog
     * from `$oldPath` to `$movedTo` once the swap settles, or unchanged when nothing moved.
     */
    private function openLocationMove(Response $response, string $oldPath, string $movedTo): Response
    {
        if ($movedTo === '') {
            return $response;
        }

        return JsonResponseHeader::apply(
            $response,
            ['media-location-open' => ['old_prefix' => $oldPath, 'new_prefix' => $movedTo]],
            $this->logger,
            'HX-Trigger-After-Settle',
        );
    }

    /**
     * Add the config-only library and path keys to the database-backed settings projection.
     *
     * The library tables do not store the keys in {@see Library::CONFIG_ONLY_KEYS} and
     * {@see LibraryPath::CONFIG_ONLY_KEYS}, and config.json is the source of truth for each,
     * because the Media page, the watcher, the scan and
     * {@see \App\Library\Access\LibraryWriteAccess} read the same registry. Every library
     * save rebuilds config.json from this projection, so a key missing here resets to its
     * default on every library or every path.
     *
     * @param array<int, array<string, mixed>> $libraries
     * @return array<int, array<string, mixed>>
     */
    private function mergeConfigOnlyKeys(array $libraries): array
    {
        $flags = [];
        $libraryFlags = [];
        foreach ($this->libraryRegistry->getLibraries() as $library) {
            $libraryFlags[strtolower($library->id)] = array_intersect_key($library->toConfigArray(), array_flip(Library::CONFIG_ONLY_KEYS));
            foreach ($library->paths as $path) {
                $key = strtolower($library->id) . "\0" . PathNormalizer::onDiskKey($path->path);
                $flags[$key] = array_intersect_key($path->toConfigArray(), array_flip(LibraryPath::CONFIG_ONLY_KEYS));
            }
        }

        if ($libraryFlags === []) {
            return $libraries;
        }

        foreach ($libraries as &$library) {
            if (!is_array($library)) {
                continue;
            }
            $libraryKey = Cast::toString($library['config_key'] ?? Cast::toString($library['id'] ?? ''));
            $library = array_merge($library, $libraryFlags[strtolower($libraryKey)] ?? []);
            $paths = $library['paths'] ?? [];
            if (!is_array($paths)) {
                continue;
            }
            foreach ($paths as &$path) {
                if (!is_array($path)) {
                    continue;
                }
                $pathKey = strtolower($libraryKey) . "\0" . PathNormalizer::onDiskKey(Cast::toString($path['path'] ?? ''));
                if (array_key_exists($pathKey, $flags)) {
                    $path = array_merge($path, $flags[$pathKey]);
                }
            }
            unset($path);
            $library['paths'] = $paths;
        }
        unset($library);

        return $libraries;
    }

    /** The answer to a change of the libraries while a removal is held, or null when it may go on. */
    private function refusedWhileHeld(): ?Response
    {
        $held = $this->libraryConfigSyncService->heldRefusal();
        if ($held === null) {
            return null;
        }
        $held->asAnswer()->log($this->resultHandler, __METHOD__);
        $this->logger->notice('A change of the libraries was refused while a removal of libraries is held', LogCategory::forClass(self::class));

        return Response::json(['ok' => false, 'error' => ReaderMessage::of($held)], 409);
    }

    /**
     * Whether this delete should destroy the scanned data too.
     *
     * The flag is opt-in and defaults to false: a delete removes configuration
     * and keeps the files' records unless the user explicitly escalated in the
     * confirm dialog (see confirm.js `ConfirmEscalation`).
     */
    private function wantsPurge(Request $request): bool
    {
        $raw = strtolower(trim(Cast::toString($request->getBodyParams()['purge'] ?? '')));
        return in_array($raw, ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * Whether saving this path should also queue a scan of it.
     *
     * Opt-in, and absent means no: an unchecked checkbox posts nothing, and a
     * caller that never heard of the flag (the API, an older bookmarked form) is
     * better served by the quiet answer than by the one that starts work.
     */
    private function wantsScanAfterSave(Request $request): bool
    {
        $raw = strtolower(trim(Cast::toString($request->getBodyParams()['scan_after_save'] ?? '')));
        return in_array($raw, ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * Prefix for a delete failure, naming what the purge already destroyed.
     *
     * A purge that succeeded is not undone by a failed delete, so the two cases
     * cannot share a message: "Delete failed" alone would let the user assume
     * their scanned data is still there.
     */
    private function deleteFailedMessage(bool $purged, string $scope): string
    {
        if (!$purged) {
            return '';
        }
        return 'The scanned data for this ' . $scope . ' was purged, but the '
            . $scope . ' itself could not be removed: ';
    }

    /**
     * Find the index of the library with the given config key in the DB-sourced list,
     * or null when no library matches.
     *
     * @param array<mixed> $libraries
     */
    private function findLibraryIndexByConfigKey(array $libraries, string $configKey): ?int
    {
        foreach ($libraries as $index => $lib) {
            if (!is_array($lib)) {
                continue;
            }
            $cfgKey = Cast::toString($lib['config_key'] ?? Cast::toString($lib['id'] ?? ''));
            if ($cfgKey === $configKey) {
                return (int) $index;
            }
        }
        return null;
    }

    /**
     * Delete a path from a library and return the re-rendered list partial.
     *
     * POST /settings/libraries/path/delete
     *
     * With `purge=1` the path's scanned data is destroyed first. See
     * {@see deleteLibrary()} for why the purge cannot run afterwards.
     */
    public function deletePath(Request $request): Response
    {
        return $this->libraryEditLock->hold(fn(): Response => $this->deletePathUnderLock($request));
    }

    /** {@see deletePath()} once it holds the edit lock, so no other edit of the libraries runs beside it. */
    private function deletePathUnderLock(Request $request): Response
    {
        $body = $request->getBodyParams();
        $libraryKey = trim(Cast::toString($body['library_config_key'] ?? ''));
        $origPath = PathNormalizer::normalize(Cast::toString($body['orig_path'] ?? ''));

        if ($libraryKey === '' || $origPath === '') {
            $this->logger->notice('deletePath missing library key or path', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Library and path are required.'], 400);
        }
        // Asked before the purge, which cannot be undone when the save after it is refused.
        $held = $this->refusedWhileHeld();
        if ($held !== null) {
            return $held;
        }

        $libraries = [];
        $libsResult = $this->libraryRepository->listLibrariesWithPaths();
        if ($libsResult->isSuccess()) {
            $libraries = $this->mergeConfigOnlyKeys($libsResult->getValue());
        }

        $libraryIndex = $this->findLibraryIndexByConfigKey($libraries, $libraryKey);
        if ($libraryIndex === null) {
            $this->logger->notice('deletePath unknown library key=' . $libraryKey, LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Unknown library.'], 400);
        }

        /** @var array{paths?: array<int, array{path?: string}>} $library */
        $library = &$libraries[$libraryIndex];
        $paths = is_array($library['paths'] ?? null) ? $library['paths'] : [];

        // Keep the row's OWN path string: `$origPath` is a normalized match key,
        // but the purge matches media_files rows on the stored path as written.
        $matchedPath = '';
        foreach ($paths as $p) {
            if (PathNormalizer::normalize(Cast::toString($p['path'] ?? '')) === $origPath) {
                $matchedPath = trim(Cast::toString($p['path'] ?? ''));
                break;
            }
        }

        $before = count($paths);
        $paths = array_values(array_filter(
            $paths,
            fn(array $p): bool => PathNormalizer::normalize(Cast::toString($p['path'] ?? '')) !== $origPath,
        ));
        if (count($paths) === $before) {
            $this->logger->notice('deletePath path not found path=' . LogText::path($origPath), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Path not found.'], 400);
        }

        $purged = false;
        if ($this->wantsPurge($request)) {
            if ($matchedPath === '') {
                $this->logger->notice('deletePath purge requested but path row is blank path=' . LogText::path($origPath), LogCategory::forClass(self::class));
                return Response::json(['ok' => false, 'error' => 'Path not found.'], 400);
            }
            $purgeResult = $this->libraryDataPurger->purgeByPath($matchedPath)
                ->log($this->resultHandler, __METHOD__);
            if ($purgeResult->isFailure()) {
                // Nothing has been deleted yet, so this is a clean stop.
                $this->logger->warning('deletePath purge failed error=' . $purgeResult->getMessage(), LogCategory::forClass(self::class));
                return Response::json([
                    'ok'    => false,
                    'error' => 'Purge failed, and the path was not deleted. ' . ReaderMessage::of($purgeResult),
                ], 500);
            }
            $purged = true;
        }

        $library['paths'] = $paths;

        $result = $this->libraryConfigSyncService->saveLibraries($libraries)->asAnswer()
            ->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->notice('deletePath saveLibraries failed error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return Response::json([
                'ok'    => false,
                'error' => $this->deleteFailedMessage($purged, 'path') . ReaderMessage::of($result),
            ], 400);
        }

        // The write verdict goes with the path. Nothing reads a row for storage that is no
        // longer configured, so this is housekeeping, and it keeps the table the size of the
        // configuration rather than the size of its history.
        $this->libraryRootWriteVerifier->forget($matchedPath === '' ? $origPath : $matchedPath);

        $libraries = [];
        $libsResult = $this->libraryRepository->listLibrariesWithPaths();
        if ($libsResult->isSuccess()) {
            $libraries = $this->mergeConfigOnlyKeys($libsResult->getValue());
        }

        $html = $this->libraryListHtml($libraries);

        return Response::html($html);
    }

    /**
     * Moves a path from one library to another and answers with the re-rendered list.
     *
     * POST /settings/libraries/path/move
     *
     * One save takes the path, with its own settings, out of its library and adds it to the
     * other, so its files stay where they are and stay live, and keep their MediaInfo and their
     * media manager and media server rows. The path keeps its row and its first scan, see
     * {@see LibraryRepository::syncFromConfig()}. The save writes nothing on disk and sends
     * nothing to a connection, and the bracket around it queues no read of a connection that
     * served the path before. {@see LibraryPathMoveFollowUp} marks the figures of both libraries
     * stale and tells the open pages.
     */
    public function movePath(Request $request): Response
    {
        return $this->libraryEditLock->hold(fn(): Response => $this->movePathUnderLock($request));
    }

    /** {@see movePath()} once it holds the edit lock, so no other edit of the libraries runs beside it. */
    private function movePathUnderLock(Request $request): Response
    {
        $body = $request->getBodyParams();
        $libraryKey = trim(Cast::toString($body['library_config_key'] ?? ''));
        $origPath = PathNormalizer::normalize(Cast::toString($body['orig_path'] ?? ''));
        $targetKey = trim(Cast::toString($body['target_library_config_key'] ?? ''));

        if ($libraryKey === '' || $origPath === '') {
            $this->logger->notice('movePath missing library key or path', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Library and path are required.'], 400);
        }
        if ($targetKey === '') {
            $this->logger->notice('movePath named no library to move to', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Choose the library to move the path to.'], 400);
        }
        if ($targetKey === $libraryKey) {
            $this->logger->notice('movePath named the library the path is in key=' . $libraryKey, LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'The path is already in that library. Choose another library.'], 400);
        }
        $held = $this->refusedWhileHeld();
        if ($held !== null) {
            return $held;
        }

        $libraries = [];
        $libsResult = $this->libraryRepository->listLibrariesWithPaths();
        if ($libsResult->isSuccess()) {
            $libraries = $this->mergeConfigOnlyKeys($libsResult->getValue());
        }

        $sourceIndex = $this->findLibraryIndexByConfigKey($libraries, $libraryKey);
        if ($sourceIndex === null) {
            $this->logger->notice('movePath unknown library key=' . $libraryKey, LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Unknown library.'], 400);
        }
        // The list holds libraries alone, so a work folder is never a place to move a path to.
        $targetIndex = $this->findLibraryIndexByConfigKey($libraries, $targetKey);
        if ($targetIndex === null) {
            $this->logger->notice('movePath unknown target library key=' . $targetKey, LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'The library to move the path to was not found, because it was deleted. Reload the page.'], 400);
        }

        /** @var array{id?: mixed, paths?: list<array<string, mixed>>} $source */
        $source = &$libraries[$sourceIndex];
        $sourcePaths = is_array($source['paths'] ?? null) ? array_values($source['paths']) : [];
        $moved = null;
        foreach ($sourcePaths as $index => $path) {
            if (is_array($path) && PathNormalizer::normalize(Cast::toString($path['path'] ?? '')) === $origPath) {
                $moved = $path;
                unset($sourcePaths[$index]);
                break;
            }
        }
        if ($moved === null) {
            $this->logger->notice('movePath path not found path=' . LogText::path($origPath), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Path not found.'], 400);
        }
        $source['paths'] = array_values($sourcePaths);
        unset($source);
        /** @var array{id?: mixed, paths?: list<array<string, mixed>>} $target */
        $target = &$libraries[$targetIndex];
        $target['paths'] = [...(is_array($target['paths'] ?? null) ? array_values($target['paths']) : []), $moved];
        unset($target);

        $servingBefore = $this->connectionFirstFill->beforeSave();
        $result = $this->libraryConfigSyncService->saveLibraries($libraries, deferAffinity: true)->asAnswer()
            ->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->notice('movePath saveLibraries failed error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 400);
        }
        $queued = $this->connectionFirstFill->afterSave($servingBefore);
        $libraryIds = array_values(array_filter([
            Cast::toInt($libraries[$sourceIndex]['id'] ?? 0),
            Cast::toInt($libraries[$targetIndex]['id'] ?? 0),
        ], static fn(int $id): bool => $id > 0));
        $savedValue = $result->getValue();
        $affinityPaths = Cast::toStringList(is_array($savedValue) ? $savedValue['affinity_paths'] ?? [] : []);
        $configHash = Cast::toString(is_array($savedValue) ? $savedValue['config_hash'] ?? '' : '');
        $this->logger->info(sprintf('Moved the library path "%s" from the library "%s" to the library "%s".', LogText::path($origPath), $libraryKey, $targetKey), LogCategory::forClass(self::class));
        $targetName = Cast::toString($libraries[$targetIndex]['name'] ?? '');
        $saved = sprintf('The path "%s" is moved to the library "%s"', Cast::toString($moved['path'] ?? $origPath), $targetName !== '' ? $targetName : $targetKey);

        $libraries = [];
        $libsResult = $this->libraryRepository->listLibrariesWithPaths();
        if ($libsResult->isSuccess()) {
            $libraries = $this->mergeConfigOnlyKeys($libsResult->getValue());
        }

        // The dialog closes, so the page says what moved, and what was queued when anything was.
        $events = QueuedReadEvent::of($saved, $queued, QueuedReadEvent::READ_PATH_LIBRARIES);

        // The files under the path are pointed at the library they joined once the answer is
        // sent, see LibraryPathMoveFollowUp, which then tells the open pages.
        return JsonResponseHeader::apply(
            Response::html($this->libraryListHtml($libraries)),
            $events !== [] ? $events : [QueuedReadEvent::NAME => ['message' => $saved . '.']],
            $this->logger,
        )->afterSend(fn() => $this->libraryPathMoveFollowUp->afterMove($libraryIds, $affinityPaths, $configHash));
    }

    /**
     * Every connection in the shape a browser receives, which says whether a key is stored
     * and never carries one. The page and its JSON twin both print this list.
     *
     * @return list<array<string, mixed>>
     */
    private function connectionArrays(): array
    {
        return array_map(
            static fn(Connection $connection): array => $connection->toBrowserArray(),
            $this->connectionRegistry->getConnections(),
        );
    }

    /**
     * The connection list the two path dropdowns may offer, in the same browser shape
     * {@see connectionArrays()} produces.
     *
     * This is not the same list as {@see connectionArrays()}.
     * `/settings/connections` must render every connection including the disabled
     * and half-configured ones, because that page is where they get repaired.
     * `/settings/libraries` must not. Its "Servarr Manager" combo and its media-server
     * cards would take the unfiltered list and filter it by connection type alone, so a
     * disabled Sonarr is still offered as a path's manager and a keyless Plex is still
     * checkable. Binding a path to either produces a library path whose syncs do nothing.
     *
     * It filters per connection rather than per type, because an install with two Plex
     * servers, one of them keyless, has to keep offering the working one and stop offering
     * the other.
     *
     * @return list<array<string, mixed>>
     */
    private function usableConnectionArrays(): array
    {
        return array_values(array_map(
            static fn(Connection $connection): array => $connection->toBrowserArray(),
            array_filter(
                $this->connectionRegistry->getConnections(),
                static fn(Connection $connection): bool => $connection->isUsable(),
            ),
        ));
    }
}
