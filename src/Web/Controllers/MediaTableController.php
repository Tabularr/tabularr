<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\AppSettingsRepository;
use App\Config\Registry\ProviderAvailability;
use App\Config\SettingsRegistry;
use App\Core\AppVersion;
use App\Core\Files\FileExtension;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Http\RequestJson;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatterFactory;
use App\Core\Utils\Json;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathGuard;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;
use App\MediaTable\Presets\AdditionalFiles;
use App\MediaTable\Presets\MediaControlRegistry;
use App\Realtime\Mercure\MercureSettings;
use App\Realtime\Mercure\MercureTopics;
use App\Tasks\Execution\TaskRegistry;
use App\Web\Config\GeneralSearchTypeCatalog;
use App\Web\Config\WebSettingsReader;
use App\Web\Http\JsonResponseHeader;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Models\MediaQueryState;
use App\Web\Models\StyleDecoration;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\IconSpecRenderer;
use App\Web\Presenters\JumpLinks;
use App\Web\Presenters\MediaComparisonTable;
use App\Web\Presenters\MediaFolderFilesTable;
use App\Web\Presenters\MediaGridRows;
use App\Web\Presenters\StatusCallout;
use App\Web\Presenters\TaskDefinitionPresenter;
use App\Web\Presenters\ViewEscape;
use App\Web\Repositories\PathNavRepository;
use App\Web\Security\CsrfService;
use App\Web\Services\FileIconService;
use App\Web\Services\LibraryViews;
use App\Web\Services\MediaDiskCheck;
use App\Web\Services\MediaTableService;
use App\Web\Services\MediaTreeService;
use App\Web\Services\PinnedTasks\PinnedTaskService;
use App\Web\Services\SelectionFolderCoverage;
use App\Web\Services\SelectionRequest;
use App\Web\Services\TitleCards;
use App\Web\Templating\ViewRenderer;

class MediaTableController
{
    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        private readonly MediaTableService     $mediaTableService,
        private readonly ViewRenderer            $viewRenderer,
        private readonly ResultHandler           $resultHandler,
        private readonly LoggerInterface          $logger,
        // The render path only, for `ensureSessionToken()`. Refusing a request without
        // the token is the kernel's job now, in CsrfGuard, and no controller asks.
        private readonly CsrfService             $csrfService,
        private readonly FileIconService         $fileIconService,
        private readonly LibraryRepository       $libraryRepository,
        private readonly AppSettingsRepository   $appSettingsRepository,
        private readonly WebSettingsReader       $webSettings,
        private readonly PathNavRepository       $pathNavRepository,
        private readonly MediaTreeService        $mediaTreeService,
        private readonly MercureSettings         $mercureSettings,
        // This is required rather than `?T = null`, because PHP-DI does not autowire an
        // optional constructor parameter. It stays null and the picker loses the master
        // options section with no error anywhere.
        private readonly TaskDefinitionPresenter $taskDefinitionPresenter,
        private readonly ProviderAvailability    $providerAvailability,
        private readonly UnreachableRootGuard    $rootGuard,
        private readonly PinnedTaskService       $pinnedTaskService,
        // Required for the same reason, or the picker lists the built-in tasks alone.
        private readonly TaskRegistry            $taskRegistry,
        private readonly MediaGridRows           $gridRows,
        private readonly DateFormatterFactory    $dateFormatterFactory,
        private readonly MediaDiskCheck          $diskCheck,
        private readonly TitleCards              $titleCards,
        private readonly LibraryViews            $libraryViews,
        private readonly SelectionFolderCoverage $folderCoverage,
    ) {}

    /** Returns the shared condition catalog to an authenticated builder request. */
    public function conditionCatalog(Request $request): Response
    {
        return Response::json(['ok' => true, 'data' => $this->mediaTableService->conditionCatalog()]);
    }

    /** Returns column metadata and groups to an authenticated builder request. */
    public function columnCatalog(Request $request): Response
    {
        return Response::json(['ok' => true, 'data' => $this->mediaTableService->columnCatalog()]);
    }

    /**
     * GET /media/title/{id} and /media/title/{id}/{name}, the Media Table opened on one title.
     * The name segment is ignored, and an id that is not a positive number names no title.
     */
    public function titlePage(Request $request): Response
    {
        $request->withQueryParam('title_id', (string) ($request->getStrictRouteId() ?? 0));

        return $this->index($request);
    }

    public function index(Request $request): Response
    {
        $state = null;
        $response = $this->page($request, $state);

        return self::withAfterAnswer($response, $state);
    }

    /**
     * The response with the work the table's state leaves for after its answer, such as the build
     * of a Flat view's kept order, see {@see MediaQueryState::$afterAnswer}.
     */
    private static function withAfterAnswer(Response $response, ?MediaQueryState $state): Response
    {
        $work = $state?->afterAnswer;

        return $work === null ? $response : $response->afterSend($work);
    }

    /**
     * The Media page, or the part of it a partial fetch asks for, with the table's state it read
     * left in `$state` for {@see index()}.
     *
     * @param-out MediaQueryState $state
     */
    private function page(Request $request, ?MediaQueryState &$state): Response
    {
        $requestStartedAt = $this->monotonicClock->now();

        // A title is the path's place under a durable id, as docs/MEDIA_CONTROL_REGISTRY.md
        // "Places, lenses and view settings" defines it. It resolves to the folder the title
        // holds now, which the request's path then names, so a title that moved opens where
        // it lives.
        $titleRequested = trim($request->getStringQuery('title_id')) !== '';
        $titlePlace = $this->resolveTitlePlace($request);

        $queryParams = $request->getQueryParams();

        // The saved sort and direction fill in whatever the request left out. They are written before the state is built, because the state reads them.
        // A partial fetch already carries its current values.
        $this->applyDefaultQueryParams($request, $queryParams);
        $state = MediaQueryState::fromRequest($request);
        // A saved default sort is not one the request named, so the active column preset
        // may still replace it.
        $state->sortExplicit = trim(Cast::toString($queryParams['sort'] ?? '')) !== '';

        // If the user typed a file path (not a directory), strip the filename
        // and navigate to the parent directory instead.  Store the filename so
        // the frontend can auto-highlight the row after the table loads.
        $pendingFileHighlight = $titlePlace !== null
            ? $this->resolveSelectedTitleFile($request, $titlePlace)
            : $this->resolvePendingFileHighlight($state, $request);

        // Persisted control defaults exist to seed a fresh full-page navigation.
        // Partial fetches (HTMX table batches, JSON) describe an already-rendered
        // page whose state lives in the request - restoring DB state here would
        // let one tab's saved state bleed into another tab's in-flight fetches.
        $multipleLibrarySelection = $this->webSettings->bool('ui.multiple_library_selection');
        if (!$request->isHtmx() && !$request->wantsJson()) {
            // A page load opens in the filter preset's default Also Show mode unless the URL
            // names one. A partial fetch with no `context` means Matching files.
            $state->additionalFilesExplicit = isset($queryParams['additional_files']);
            $this->applyUiSettingsToState($state, $queryParams);
            if (!$multipleLibrarySelection) {
                $state->activeLibraryIds = array_slice($state->activeLibraryIds, 0, 1);
            }
            // The picked libraries show the view they name, which is never remembered as the
            // person's own. A view the address names wins, as it wins over every remembered one.
            $libraryView = $this->libraryViewOf($state, $queryParams);
            if ($libraryView !== null) {
                $state->applyControl('view', $libraryView['view']);
            }
        }

        // Tree view: build root folder rows when no text search is active.
        // Text search (q != '') falls through and renders flat results.
        $extraTableVars = [];
        $isTreeRoot = ($state->view === 'tree' && $state->q === '' && !$request->wantsJson());

        if ($isTreeRoot) {
            $treeResult = $this->mediaTreeService->buildTreeRootPayload($state)->log($this->resultHandler, __METHOD__);
            if ($treeResult->isInvalidArgumentFailure()) {
                return $this->refusedFilterResponse($request, $state, ReaderMessage::of($treeResult), $pendingFileHighlight, $multipleLibrarySelection, $titlePlace, $titleRequested && $titlePlace === null);
            }
            if ($treeResult->isFailure()) {
                return $this->errorResponse($request, 'Failed to load tree view context.');
            }
            $payload = $treeResult->getValue();
            /** @var array<string, mixed> $payload */
            /** @var array<string, mixed> $extraTableVars */
            $extraTableVars = $payload['tree_table_vars'] ?? [];
            $rowsFetchMs = 0.0;
        } else {
            $deferEnabled = $this->webSettings->bool('ui.defer_initial_table_load');
            $shouldDeferInitialFetch = $deferEnabled
                && !$request->wantsJson()
                && !$request->isHtmx()
                && count($queryParams) === 0;

            // A table that renders shows its first page before Folder view counts a view no
            // count of is kept, and the grid's next request counts it.
            $state->countsAfterPage = !$request->wantsJson();
            $rowsFetchStartedAt = $this->monotonicClock->now();
            $rowsResult = $shouldDeferInitialFetch
                ? $this->mediaTableService->fetchPageShell($state)->log($this->resultHandler, __METHOD__)
                : $this->mediaTableService->fetchRows($state)->log($this->resultHandler, __METHOD__);
            $rowsFetchMs = ($this->monotonicClock->now() - $rowsFetchStartedAt) * 1000;
            if ($rowsResult->isInvalidArgumentFailure()) {
                return $this->refusedFilterResponse($request, $state, ReaderMessage::of($rowsResult), $pendingFileHighlight, $multipleLibrarySelection, $titlePlace, $titleRequested && $titlePlace === null);
            }
            if ($rowsResult->isFailure()) {
                return $this->errorResponse($request, ReaderMessage::of($rowsResult));
            }
            $payload = $rowsResult->getValue();
            /** @var array<string, mixed> $payload */
            if (($payload['sort_pending'] ?? false) === true) {
                // The page reads the values of its sort by a request of its own and asks again.
                if ($request->isHtmx() || $request->wantsJson()) {
                    return Response::html('')->withHeader('HX-Reswap', 'none')->withHeader('X-Table-Sort-Pending', '1');
                }
                $shellResult = $this->mediaTableService->fetchPageShell($state)->log($this->resultHandler, __METHOD__);
                if ($shellResult->isFailure()) {
                    return $this->errorResponse($request, ReaderMessage::of($shellResult));
                }
                $payload = $shellResult->getValue();
                /** @var array<string, mixed> $payload */
            }
        }

        if ($request->wantsJson()) {
            return Response::json([
                'ok'   => true,
                'data' => $payload,
            ]);
        }

        if ($request->isHtmx()) {
            $target = $request->getHeader('HX-Target', '') ?? '';

            if ($target === 'top-search-suggestions') {
                return $this->searchSuggestions($request);
            }

            if ($target === 'column-preset-select-wrap') {
                $html = $this->viewRenderer->render('partials/column-preset-select.php', [
                    'columnPresets'         => $payload['column_presets'] ?? [],
                    'state'                 => $payload['state'] ?? [],
                ]);

                return Response::html($html);
            }

            $fragment = $this->renderTableFragment($request, $payload, $extraTableVars, $pendingFileHighlight, $rowsFetchMs, $requestStartedAt);

            // The tab learns the folder its title resolved to, or that the title is gone, so
            // its path bar follows a title that moved while it was open.
            return $titleRequested
                ? JsonResponseHeader::apply($fragment, $titlePlace ?? ['id' => 0], $this->logger, 'X-Media-Table-Title-Place')
                : $fragment;
        }

        return $this->renderFullPage(
            $request,
            $state,
            $payload,
            $extraTableVars,
            $pendingFileHighlight,
            $multipleLibrarySelection,
            $titlePlace,
            $titleRequested && $titlePlace === null,
        );
    }

    /**
     * The title a request names in `title_id`, with the folder it holds now, which the request's
     * path is set to. A title that no longer exists, or has no folder, names nothing, and
     * `title_id` is dropped so the rest of the request reads as a plain path.
     *
     * @return array{id: int, name: string, path: string, crumb: string}|null
     */
    private function resolveTitlePlace(Request $request): ?array
    {
        $titleId = $request->getIntQuery('title_id', 0);
        $place = $titleId > 0
            ? $this->mediaTableService->fetchTitlePlace($titleId)->log($this->resultHandler, __METHOD__)
            : null;
        $value = $place !== null && $place->isSuccess() ? $place->getValue() : [];
        if (!is_array($value) || !isset($value['id'], $value['name'], $value['path'], $value['crumb'])) {
            $request->withQueryParam('title_id', null);

            return null;
        }

        $request->withQueryParam('path', $value['path']);

        return ['id' => $value['id'], 'name' => $value['name'], 'path' => $value['path'], 'crumb' => $value['crumb']];
    }

    /**
     * The file a title link asks the page to select, from `select_file`, which an episode or a
     * track picked in the top search names. A file that is gone or lies outside the title's
     * folder selects nothing.
     *
     * @param array{id: int, name: string, path: string, crumb: string} $titlePlace
     * @return array{filename: string, fullPath: string, dirPath: string, fileId: int}|null
     */
    private function resolveSelectedTitleFile(Request $request, array $titlePlace): ?array
    {
        $fileId = $request->getIntQuery('select_file', 0);
        if ($fileId < 1) {
            return null;
        }
        $lookup = $this->mediaTableService->fetchLivePathsByIds([$fileId])->log($this->resultHandler, __METHOD__);
        $path = $lookup->isSuccess() ? ($lookup->getValue()[$fileId] ?? '') : '';
        if ($path === '' || !PathNormalizer::isDescendantOrSelf($path, $titlePlace['path'])) {
            return null;
        }

        return [
            'filename' => basename($path),
            'fullPath' => $path,
            'dirPath'  => $titlePlace['path'],
            'fileId'   => $fileId,
        ];
    }

    /**
     * If the requested path points at a file (or looks like one by extension),
     * retarget the state and request to the parent directory and return the
     * highlight info the frontend uses to auto-select the row after load.
     * Returns null when the path is empty or a real directory.
     *
     * @return array{filename: string, fullPath: string, dirPath: string}|null
     */
    private function resolvePendingFileHighlight(MediaQueryState $state, Request $request): ?array
    {
        if ($state->path === '') {
            return null;
        }
        // A path outside every library and work folder is never asked about, so a request
        // cannot make the server reach it, or a share on another computer it names.
        $roots = $this->libraryRepository->listPathStrings(null, true)->log($this->resultHandler, __METHOD__);
        if ($roots->isFailure() || !PathGuard::isAllowed($state->path, $roots->getValue())) {
            return null;
        }

        // Through the guard, because each call is its own timeout when the share is down.
        // PHP caches only a successful stat, so the three calls this replaced blocked three
        // times over on a path the user typed and nothing answers for.
        clearstatcache(true, $state->path);
        $pathIsFile = $this->rootGuard->fileExists($state->path);
        $this->logger->debug(sprintf(
            'path=%s len=%s is_file=%s',
            LogText::path($state->path),
            CountFormatter::format(strlen($state->path)),
            $pathIsFile === null ? 'not checked' : ($pathIsFile ? 'true' : 'false'),
        ), LogCategory::forClass(self::class));

        if ($pathIsFile === true) {
            return $this->retargetToParentDirectory($state, $request, 'FILE DETECTED');
        }
        if ($pathIsFile !== false || FileExtension::of($state->path) === '') {
            return null;
        }

        // A release-named folder carries an extension too, so this second probe is what
        // tells one from a file. A root the guard skipped answers null and the path is
        // left as the user typed it.
        if ($this->rootGuard->directoryExists($state->path) === false) {
            return $this->retargetToParentDirectory($state, $request, 'EXTENSION FALLBACK');
        }

        return null;
    }

    /**
     * Strip the filename from the current state path, point both the state and
     * the request at the parent directory, and return the highlight payload.
     *
     * @return array{filename: string, fullPath: string, dirPath: string}
     */
    private function retargetToParentDirectory(MediaQueryState $state, Request $request, string $reason): array
    {
        $fullPath = $state->path;
        $filename = basename($fullPath);
        $dirPath = dirname($fullPath);
        $highlight = [
            'filename' => $filename,
            'fullPath' => $fullPath,
            'dirPath'  => $dirPath,
        ];

        $state->path = $dirPath;
        $request->withQueryParam('path', $dirPath);
        $this->logger->debug(sprintf(
            '%s original=%s filename=%s dir=%s',
            $reason,
            LogText::path($fullPath),
            LogText::name($filename),
            LogText::path($dirPath),
        ), LogCategory::forClass(self::class));

        return $highlight;
    }

    /**
     * Restore default sort / dir query params from the persisted
     * `ui.default_*` settings when the request did not supply them explicitly.
     *
     * @param array<string, mixed> $queryParams
     */
    private function applyDefaultQueryParams(Request $request, array $queryParams): void
    {
        $specs = [
            'sort'     => ['setting' => 'ui.default_sort_field', 'normalize' => 'sortKey'],
            'dir'      => ['setting' => 'ui.default_sort_direction', 'normalize' => 'direction'],
        ];

        foreach ($specs as $param => $spec) {
            if (isset($queryParams[$param])) {
                continue;
            }

            $rawValue = $this->webSettings->storedValue($spec['setting']);
            $normalized = $this->normalizeDefaultParam($spec['normalize'], $rawValue);
            if ($normalized !== null) {
                $request->withQueryParam($param, $normalized);
            }
        }
    }

    /**
     * Normalize a persisted default setting value for a query param, returning
     * null when the value should be skipped (absent/invalid).
     */
    private function normalizeDefaultParam(string $normalizer, mixed $rawValue): ?string
    {
        return match ($normalizer) {
            'sortKey' => $this->normalizeDefaultSortKey($rawValue),
            'direction' => $this->normalizeDefaultDirection($rawValue),
            default => null,
        };
    }

    private function normalizeDefaultSortKey(mixed $rawValue): ?string
    {
        $sort = trim(Cast::toString($rawValue ?? ''));
        if ($sort === '') {
            return null;
        }
        return \App\MediaTable\Fields\MediaTableMetadata::normalizeSortKey($sort);
    }

    /**
     * The saved default sort, which a column preset that sets no sort falls back to. The
     * browser reads it when the user switches to such a preset.
     *
     * @return array{sort: string, dir: string}
     */
    private function savedDefaultSort(): array
    {
        return [
            'sort' => $this->normalizeDefaultSortKey($this->webSettings->string('ui.default_sort_field'))
                ?? \App\MediaTable\Fields\MediaTableMetadata::normalizeSortKey(SettingsRegistry::defaultFor('ui.default_sort_field')),
            'dir'  => $this->normalizeDefaultDirection($this->webSettings->string('ui.default_sort_direction'))
                ?? SettingsRegistry::defaultFor('ui.default_sort_direction'),
        ];
    }

    private function normalizeDefaultDirection(mixed $rawValue): ?string
    {
        $dir = strtolower(trim(Cast::toString($rawValue ?? 'asc')));
        return in_array($dir, ['asc', 'desc'], true) ? $dir : null;
    }

    /**
     * The view the picked libraries name and the libraries that name it, or null when the
     * person's own view applies: a view the address names, a work folder, and libraries that do
     * not agree on one view all leave it. See {@see LibraryViews::forSelection()}.
     *
     * @param array<string, mixed> $queryParams
     * @param array<int, array{view: string, name: string}>|null $byId
     * @return array{view: string, libraries: list<string>}|null
     */
    private function libraryViewOf(MediaQueryState $state, array $queryParams, ?array $byId = null): ?array
    {
        if (isset($queryParams['view']) || $state->workFolderId !== null || $state->activeLibraryIds === []) {
            return null;
        }

        return LibraryViews::forSelection(array_values($state->activeLibraryIds), $byId ?? $this->libraryViews->byId());
    }

    /**
     * What `app/library-view` needs to show each library's view and to keep it from the person's
     * own: the view and name of each library that names one, by id, the person's own view, and
     * whether the page shows a library's view.
     *
     * @return array{by_id: array<int, array{view: string, name: string}>, own: string, shown: bool}
     */
    private function libraryViewBootstrap(Request $request, MediaQueryState $state): array
    {
        $byId = $this->libraryViews->byId();
        $named = $request->isHtmx() || $request->wantsJson() ? null : $this->libraryViewOf($state, $request->getQueryParams(), $byId);

        return [
            'by_id' => $byId,
            'own'   => $this->ownView(),
            'shown' => $named !== null && $named['view'] === $state->viewName(),
        ];
    }

    /**
     * The person's own view: Settings, Media Table, Default View when it names a view, and
     * otherwise the last view they picked themselves, as {@see applyUiSettingsToState()} reads it
     * for a page with no library view.
     */
    private function ownView(): string
    {
        $descriptor = MediaControlRegistry::descriptor('view');
        $default = $descriptor['default'] ?? 'folder';
        $gate = $this->webSettings->string('ui.default_view_mode');
        $view = $gate === 'last_used'
            ? $this->webSettings->operationalString((string) ($descriptor['settingKey'] ?? ''), $default)
            : $gate;

        return array_key_exists($view, MediaControlRegistry::VIEWS) ? $view : $default;
    }

    /**
     * Apply user-persisted settings to seed a fresh full-page navigation.
     *
     * Only a persistent control whose gate is on is restored from the database. An
     * ephemeral control is never restored. A control already present in the request, which
     * the user chose, is not overwritten.
     *
     * @param array<string, mixed> $queryParams
     */
    private function applyUiSettingsToState(MediaQueryState $state, array $queryParams): void
    {
        // A link to a task's results or to a work folder is a jump, as docs/MEDIA_CONTROL_REGISTRY.md
        // "Places, lenses and view settings" defines it. It drops the remembered preset unless
        // Keep Filter Preset is on, which is what the jump in the page does.
        // Opening a title is a jump with its own switch.
        $jumpDropsPreset = (($state->taskResultJobId !== null || $state->workFolderId !== null)
                && !$this->pathNavRepository->jumpKeepsFilterPreset())
            || (isset($queryParams['title_id']) && !$this->pathNavRepository->titleKeepsFilterPreset());

        foreach (MediaControlRegistry::descriptors() as $d) {
            if ($d['scope'] !== 'persistent') {
                continue;
            }

            // Never overwrite a value the user explicitly passed.
            if (isset($queryParams[$d['queryParam']])) {
                continue;
            }

            // A task's results replace the library, so the remembered one does not apply.
            if (($state->taskResultJobId !== null && $d['key'] === 'library')
                || ($jumpDropsPreset && $d['key'] === 'filter_preset')) {
                $state->applyControl($d['key'], $d['default']);
                continue;
            }

            // Gate is ON when the setting value equals 'last_used'.
            $gateSetting = $d['gate'] === null ? 'last_used' : $this->webSettings->string($d['gate']);
            $gateOn = ($gateSetting === 'last_used');

            if ($d['key'] === 'detail_visible') {
                continue;
            }

            if ($gateOn) {
                $lastValue = $this->webSettings->operationalString((string) $d['settingKey'], $d['default']);
                if ($lastValue !== '') {
                    $state->applyControl($d['key'], $lastValue);
                }
            } else {
                $default = $gateSetting !== '' ? $gateSetting : $d['default'];
                $state->applyControl($d['key'], $default);
            }
        }

        // A named path is the narrower place, so a named or restored library that does not
        // hold it gives way to All libraries, as docs/MEDIA_CONTROL_REGISTRY.md "Places,
        // lenses and view settings" states for two places that contradict each other.
        if (isset($queryParams['path']) && $state->path !== '' && $state->activeLibraryIds !== []
            && !$this->librariesHoldPath($state->activeLibraryIds, $state->path)) {
            $state->activeLibraryIds = [];
        }
    }

    /**
     * Whether a root of one of the libraries holds the path, or lies inside it. A library
     * set whose roots cannot be read, or that has none, is taken to hold it.
     *
     * @param array<int> $libraryIds
     */
    private function librariesHoldPath(array $libraryIds, string $path): bool
    {
        $roots = $this->libraryRepository->listPathStrings($libraryIds, true)->log($this->resultHandler, __METHOD__);
        if ($roots->isFailure() || $roots->getValue() === []) {
            return true;
        }
        foreach ($roots->getValue() as $root) {
            if (PathNormalizer::isDescendantOrSelf($path, $root) || PathNormalizer::isDescendantOrSelf($root, $path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The band options, which the panel shell carries as data attributes so the band's CSS
     * shows or hides each part without a render per option.
     *
     * The sheet's columns of each family ride along, so each Columns menu opens with them
     * checked.
     *
     * @return array{band: string, ratings: bool, title_tags: bool, location: string, tab_summaries: bool, connections: bool, ids: bool, id_numbers: bool, copy_buttons: bool, keep_open: bool, episode_columns: list<string>, selection_columns: list<string>, folder_files_columns: list<string>}
     */
    private function mediaPanelOptions(): array
    {
        $band = $this->webSettings->string('ui.media_panel_band');
        $location = $this->webSettings->string('ui.media_panel_location');

        return [
            'band' => in_array($band, ['full', 'slim'], true) ? $band : 'full',
            'ratings' => $this->webSettings->bool('ui.media_panel_ratings'),
            'title_tags' => $this->webSettings->bool('ui.media_panel_title_tags'),
            'location' => in_array($location, ['short', 'full', 'off'], true) ? $location : 'short',
            'tab_summaries' => $this->webSettings->bool('ui.media_panel_tab_summaries'),
            'connections' => $this->webSettings->bool('ui.media_panel_connections'),
            'ids' => $this->webSettings->bool('ui.media_panel_ids'),
            'id_numbers' => !$this->webSettings->bool('ui.external_ids_compact_in_detail'),
            'copy_buttons' => $this->webSettings->bool('ui.media_panel_copy_buttons'),
            'keep_open' => $this->webSettings->bool('ui.media_panel_sheet_keep_open'),
            'episode_columns' => MediaComparisonTable::chosenColumns($this->webSettings->string(MediaComparisonTable::settingKey(MediaComparisonTable::EPISODES))),
            'selection_columns' => MediaComparisonTable::chosenColumns($this->webSettings->string(MediaComparisonTable::settingKey(MediaComparisonTable::SELECTION))),
            'folder_files_columns' => MediaFolderFilesTable::chosenColumns($this->webSettings->string(MediaFolderFilesTable::SETTING)),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function buildTaskDefinitionsForUi(): array
    {
        // Every task is exposed. The UI hides the ones whose launch the Run Task modal
        // cannot fully author, which `task_picker_eligible` decides on the server from the
        // task's own declaration rather than from its scope, and the ones that do not
        // support multi-select. The presenter summarizes the panel payload, including
        // whether the shared master-options section needs a configure step, and keeps the
        // list between requests.
        return $this->taskDefinitionPresenter->pageSummaries($this->taskRegistry);
    }

    /** Returns the panel catalog when the picker first opens in a tab. */
    public function taskDefinitions(Request $request): Response
    {
        return Response::json([
            'ok' => true,
            'data' => $this->taskDefinitionPresenter->presentAll($this->taskRegistry->all()),
        ]);
    }

    public function api(Request $request): Response
    {
        $state = MediaQueryState::fromRequest($request);
        $rowsResult = $this->mediaTableService->fetchRows($state)->log($this->resultHandler, __METHOD__);
        if ($rowsResult->isFailure()) {
            return Response::json([
                'ok'    => false,
                'error' => ReaderMessage::of($rowsResult),
            ], $rowsResult->isInvalidArgumentFailure() ? 422 : 500);
        }

        return self::withAfterAnswer(Response::json([
            'ok'   => true,
            'data' => $rowsResult->getValue(),
        ]), $state);
    }

    /**
     * Returns every media_file id matching the current filters (no pagination).
     * The browser's select all uses it.
     * GET /ui/media/ids
     */
    public function allIds(Request $request): Response
    {
        $this->scopeToRememberedLibrary($request);

        $result = $this->mediaTableService->fetchAllIds($request)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->notice(__METHOD__ . ' Service call failed error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return Response::json(
                ['ok' => false, 'error' => ReaderMessage::of($result)],
                $result->isInvalidArgumentFailure() ? 422 : 500,
            );
        }

        $data = $result->getValue();
        /** @var array<string, mixed> $data */
        return Response::json([
            'ok'    => true,
            'ids'   => $data['ids'] ?? [],
            'total' => $data['total'] ?? 0,
        ]);
    }

    /** Returns the flat table's file ids between two rows. */
    public function idsInRange(Request $request): Response
    {
        $this->scopeToRememberedLibrary($request);

        $result = $this->mediaTableService->fetchIdsInRange(
            $request,
            $request->getIntQuery('from_id'),
            $request->getIntQuery('to_id'),
        )->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], $result->isInvalidArgumentFailure() ? 422 : 500);
        }

        /** @var array<string, mixed> $data */
        $data = $result->getValue();
        return Response::json(['ok' => true, 'ids' => $data['ids'] ?? [], 'paths' => $data['paths'] ?? null]);
    }

    /**
     * Returns the stored path of each selected file, for a copy to the system clipboard.
     *
     * The body is `{files: number[]}`, or `{all_matching: true}` to read every file the
     * table's filters match, the way select all does. It answers
     * `{ok, files: [{id, path}], over_limit}`, and a soft-deleted or unknown id is absent.
     * POST /ui/media/selection/paths
     */
    public function selectionPaths(Request $request): Response
    {
        $limit = SettingsRegistry::SELECTION_PATHS_MAX;

        if ($request->getBoolInput('all_matching')) {
            $this->scopeToRememberedLibrary($request);
            $matching = $this->mediaTableService->fetchMatchingPaths($request, $limit);
            if ($matching->isFailure()) {
                $this->logger->error(__METHOD__ . ' Matching path lookup failed error=' . $matching->getMessage(), LogCategory::forClass(self::class));
                return Response::json(['ok' => false, 'error' => ReaderMessage::of($matching)], $matching->isInvalidArgumentFailure() ? 422 : 500);
            }

            $answer = $matching->getValue();

            return Response::json([
                'ok'         => true,
                'files'      => $this->idPathPairs($answer['paths']),
                'over_limit' => $answer['over_limit'],
            ]);
        }

        $fileIds = array_values(array_filter(
            array_map(static fn(mixed $v): int => Cast::toInt($v), (array) $request->getBodyParam('files', [])),
            static fn(int $id): bool => $id > 0,
        ));
        if (count($fileIds) > $limit) {
            $this->logger->notice(sprintf(
                '%s Refused %d IDs, more than the %s a path list carries.',
                __METHOD__,
                count($fileIds),
                CountFormatter::format($limit),
            ), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => sprintf('A path lookup takes at most %s files.', CountFormatter::format($limit)), 'over_limit' => true], 422);
        }

        $lookup = $this->mediaTableService->fetchLivePathsByIds($fileIds);
        if ($lookup->isFailure()) {
            $this->logger->error(__METHOD__ . ' Path lookup failed error=' . $lookup->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($lookup)], 500);
        }

        return Response::json([
            'ok'         => true,
            'files'      => $this->idPathPairs($lookup->getValue()),
            'over_limit' => false,
        ]);
    }

    /**
     * Returns an id-keyed path map as a list of pairs, because a map keyed 0 to n encodes as
     * a JSON array rather than an object.
     *
     * @param array<int, string> $paths
     * @return list<array{id: int, path: string}>
     */
    private function idPathPairs(array $paths): array
    {
        $pairs = [];
        foreach ($paths as $id => $path) {
            $pairs[] = ['id' => $id, 'path' => $path];
        }

        return $pairs;
    }

    /**
     * Adds the remembered library to an id request that names none.
     *
     * The table sends the library it shows, and that choice stands, an empty one meaning
     * every library. See {@see SelectionRequest::applyRememberedLibrary()}.
     */
    private function scopeToRememberedLibrary(Request $request): void
    {
        $libDesc = MediaControlRegistry::descriptor('library');
        $rememberedLib = $libDesc !== null
            ? $this->webSettings->operationalString((string) $libDesc['settingKey'], '')
            : '';
        SelectionRequest::applyRememberedLibrary($request, $rememberedLib);
    }

    /**
     * What a selection of the table stands for, under the table's filters. A checked folder
     * stands for the whole folder only while the table shows every file it holds, and otherwise
     * for the files of it the table shows. Body: `{files: number[], folders: string[]}`. It
     * answers `{ok, narrows, ids, folders, paths}`: `folders` holds the folders that stand whole,
     * `ids` the checked files the table shows and the shown files of every other folder, and
     * `paths` those folders' files by id. `narrows` is false when nothing narrows the table, where
     * every folder stands whole. The browser asks it as a folder is checked, and every action on
     * rows asks it again before it names a folder. See {@see SelectionFolderCoverage}.
     * POST /ui/media/selection/task-files
     */
    public function selectionTaskFiles(Request $request): Response
    {
        $selection = SelectionRequest::read($request, $this->appSettingsRepository);
        $result = $this->folderCoverage->cover($request, $selection['files'], $selection['folders'])->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->notice(__METHOD__ . ' Service call failed error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return Response::json(
                ['ok' => false, 'error' => ReaderMessage::of($result)],
                $result->isInvalidArgumentFailure() ? 422 : 500,
            );
        }
        $answer = $result->getValue();

        return Response::json([
            'ok' => true,
            'narrows' => $answer['narrows'],
            'ids' => $answer['ids'],
            'folders' => $answer['folders'],
            // An object keyed by id, which JSON keeps as an object even when it is empty.
            'paths' => (object) $answer['paths'],
        ]);
    }

    /**
     * Counts the distinct files covered by a selection (explicit file ids +
     * every file under any of the given folder paths), scoped by the current
     * filters/library. Body: { files: number[], folders: string[] }.
     * POST /ui/media/selection/summary
     *
     * It also answers the files' size on disk, which the selection band shows.
     */
    public function selectionSummary(Request $request): Response
    {
        $selection = SelectionRequest::read($request, $this->appSettingsRepository);
        $fileIds = $selection['files'];
        $folderPaths = $selection['folders'];

        $result = $this->mediaTableService->fetchSelectionTotals($request, $fileIds, $folderPaths)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->notice(__METHOD__ . ' Service call failed error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return Response::json(
                ['ok' => false, 'error' => ReaderMessage::of($result)],
                $result->isInvalidArgumentFailure() ? 422 : 500,
            );
        }
        $totals = $result->getValue();

        return Response::json([
            'ok'          => true,
            'files'       => $totals->files,
            'folders'     => count($folderPaths),
            'size_bytes'  => $totals->bytes,
            'size'        => (new ByteFormatter())->format($totals->bytes),
        ]);
    }

    public function filterDistinctValues(Request $request): Response
    {
        $source = trim($request->getStringQuery('source', ''));
        $field = trim($request->getStringQuery('field', ''));
        $limit = max(1, $request->getIntQuery('limit', 100));
        $q = trim($request->getStringQuery('q', ''));

        $result = $this->mediaTableService->fetchDistinctFilterValues($source, $field, $limit, $q)
            ->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->notice(__METHOD__ . ' Service call failed error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 400);
        }

        return Response::json(['ok' => true, 'data' => $result->getValue()]);
    }

    /**
     * GET /ui/media/field-population
     *
     * The tier-2 empty-field hints. It returns the per-column population map, shaped as
     * `{"group.column": bool}`, for one builder group, fetched lazily by the client. The
     * client fires and forgets, and a failure leaves the builder unmarked, so an unknown
     * group is a plain 400 logged as a client mistake.
     */
    public function fieldPopulation(Request $request): Response
    {
        $group = trim($request->getStringQuery('group', ''));

        $result = $this->mediaTableService->fetchGroupFieldPopulation($group)
            ->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->notice(__METHOD__ . ' rejected group=' . $group . ' error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 400);
        }

        // Object semantics are forced so an empty map serializes as {} rather than [],
        // because json_encode([]) yields [] and breaks the JS key lookups.
        return Response::json(['ok' => true, 'data' => (object) $result->getValue()]);
    }

    /**
     * GET /media/search, the top search's suggestions. With `part=files` it answers the files whose
     * names hold the query, and with `part=close` the close matches of a misspelled one, which the
     * first part asks for.
     */
    public function searchSuggestions(Request $request): Response
    {
        $part = $request->getStringQuery('part');
        $result = (match ($part) {
            'files' => $this->mediaTableService->fetchFileSuggestions($request),
            'close' => $this->mediaTableService->fetchCloseSuggestions($request),
            default => $this->mediaTableService->fetchSearchSuggestions($request),
        })->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            if ($request->wantsJson()) {
                return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 500);
            }

            return Response::html(EmptyState::line('Could not load suggestions.', error: true), 500);
        }

        $payload = $result->getValue();
        /** @var array<string, mixed> $payload */
        if ($request->wantsJson()) {
            return Response::json(['ok' => true, 'data' => $payload]);
        }

        $html = $this->viewRenderer->render('partials/top-search-suggestions.php', [
            'query'       => $payload['query'] ?? '',
            'items'       => $payload['items'] ?? [],
            'has_more'    => $payload['has_more'] ?? false,
            'shown_count' => $payload['shown_count'] ?? 0,
            'fileSearch'  => $payload['file_search'] ?? false,
            'closeSearch' => $payload['close_search'] ?? false,
            'part'        => $part,
            'followsHits' => $request->getStringQuery('follows') === '1',
            'stopped'     => $payload['stopped'] ?? false,
            // The rows' hrefs keep what a left click keeps from the tab that asked. The
            // tab's own search is left out, because every row replaces or clears it.
            'jumpLinks'   => new JumpLinks(
                array_diff_key(JumpLinks::tabFromRequest($request), ['q' => true]),
                $this->pathNavRepository->jumpKeepsFilterPreset(),
                $this->pathNavRepository->jumpKeepsSearch(),
                $this->pathNavRepository->jumpKeepsTempFilter(),
                $this->pathNavRepository->titleKeepsFilterPreset(),
                $this->pathNavRepository->titleKeepsTempFilter(),
            ),
        ]);

        return Response::html($html);
    }

    /** Names the browser tab for the title or the folder its URL opens, or the app's name when it names neither. */
    private static function documentTitle(Request $request, string $titleName = ''): string
    {
        $name = trim($titleName) !== '' ? trim($titleName) : basename(PathNormalizer::normalize(trim($request->getStringQuery('path'))));

        return $name === '' ? AppVersion::NAME : $name . ' - ' . AppVersion::NAME;
    }

    /**
     * The answer to a filter that cannot be applied. A page load gets the page itself with the
     * table's frame and no rows, the reason, and Clear Filter. A fetch gets the reason, because
     * the page it runs on keeps its rows.
     *
     * @param array{filename: string, fullPath: string, dirPath: string, fileId?: int}|null $pendingFileHighlight
     * @param array{id: int, name: string, path: string, crumb: string}|null $titlePlace
     */
    private function refusedFilterResponse(
        Request         $request,
        MediaQueryState $state,
        string          $reason,
        ?array          $pendingFileHighlight,
        bool            $multipleLibrarySelection,
        ?array          $titlePlace,
        bool            $titleGone,
    ): Response {
        if ($request->wantsJson() || $request->isHtmx()) {
            return $this->errorResponse($request, $reason, 422);
        }
        $shell = $this->mediaTableService->fetchPageShell($state, withFilter: false)->log($this->resultHandler, __METHOD__);
        if ($shell->isFailure()) {
            return $this->errorResponse($request, $reason, 422);
        }
        $this->logger->notice('The page opened with no rows. ' . $reason, LogCategory::forClass(self::class));
        /** @var array<string, mixed> $payload */
        $payload = $shell->getValue();
        $payload['filter_refusal'] = $reason;
        $payload['defer_initial_table_fetch'] = false;
        $tree = $state->view === 'tree' ? ['treeRows' => []] : [];

        return $this->renderFullPage($request, $state, $payload, $tree, $pendingFileHighlight, $multipleLibrarySelection, $titlePlace, $titleGone, 422);
    }

    private function errorResponse(Request $request, string $message, int $status = 500): Response
    {
        $this->logger->log($status >= 500 ? LogLevel::Warning : LogLevel::Notice, 'errorResponse ' . $message, LogCategory::forClass(self::class));
        if ($request->wantsJson() || $request->isHtmx()) {
            return Response::json(['ok' => false, 'error' => $message], $status);
        }

        $html = $this->viewRenderer->render('layout.php', [
            'pageTitle'  => self::documentTitle($request),
            'contentHtml'    => StatusCallout::error($message),
            'activeNav'  => 'media-table',
            'mercureUrl' => $this->mercureSettings->subscribeUrl([MercureTopics::tasks(), MercureTopics::mem(), MercureTopics::libraryStats(), MercureTopics::mediaRows(), MercureTopics::titleTags()]),
        ]);

        return Response::html($html, $status);
    }

    /**
     * GET /partials/style-deco-preview
     *
     * Returns the rendered .style-deco HTML for standalone style-preview
     * callers. The style builder renders its already-loaded rows locally so
     * opening a large preset does not create one request per style.
     */
    public function styleDecoPreview(Request $request): Response
    {
        $icon = trim($request->getStringQuery('icon', ''));
        $iconColor = trim($request->getStringQuery('iconColor', ''));
        $borderColor = trim($request->getStringQuery('borderColor', ''));
        $fillColor = trim($request->getStringQuery('fillColor', ''));
        $fillSoft = $request->getBoolQuery('fillSoft');
        $textColor = trim($request->getStringQuery('textColor', ''));
        $iconOnly = $request->getBoolQuery('iconOnly');

        $this->logger->debug('called: icon=' . $icon . ' iconColor=' . $iconColor . ' borderColor=' . $borderColor . ' fillColor=' . $fillColor . ' textColor=' . $textColor, LogCategory::forClass(self::class));

        // With nothing configured, show a dash.
        if ($icon === '' && $iconColor === '' && $borderColor === '' && $fillColor === '' && $textColor === '') {
            return Response::html('<span class="style-deco-empty">&mdash;</span>');
        }

        $decoration = new StyleDecoration($icon, $iconColor, $borderColor, $textColor, $iconOnly, $fillColor, $fillSoft);
        $styleVars = $decoration->inlineStyleVars();
        $decorationAttrs = $decoration->dataAttrs();

        // Icon rendering uses the Iconify SVG mask approach the JS uses.
        $iconHtml = '';
        if ($icon !== '') {
            $renderedIcon = $this->renderDecoIcon($icon);
            if ($renderedIcon !== '') {
                $iconHtml = '<span class="style-deco-icon-wrap">' . $renderedIcon . '</span>';
            }
        }

        $textHtml = 'Value';
        if ($iconHtml !== '') {
            $textHtml = $iconOnly ? '' : '<span class="style-deco-text">Value</span>';
        }
        $iconOnlyAttrs = $iconOnly && $iconHtml !== ''
            ? ' data-style-icon-only="true" data-tooltip="Value" aria-label="Value" role="img"'
            : '';

        $html = '<span class="style-deco" style="' . ViewEscape::escape($styleVars) . '"'
            . $decorationAttrs . $iconOnlyAttrs . '>'
            . $iconHtml
            . $textHtml
            . '</span>';

        return Response::html($html);
    }

    /**
     * Render a single icon spec to HTML. It matches SVG_ICONIFY_PREFIX in
     * style-builder.js, and every SVG icon set uses the Iconify mask.
     */
    private function renderDecoIcon(string $spec, ?string $title = null): string
    {
        return IconSpecRenderer::render($spec, $title, '');
    }

    /**
     * GET /ui/media/rows, one block of the media grid's rows as JSON, for the table state the
     * query names. It reads the state the way `/media` does, so `page` and `known_total_rows`
     * behave as they do there.
     */
    public function rows(Request $request): Response
    {
        $requestStartedAt = $this->monotonicClock->now();
        $queryParams = $request->getQueryParams();
        $this->applyDefaultQueryParams($request, $queryParams);
        $state = MediaQueryState::fromRequest($request);
        $state->sortExplicit = trim(Cast::toString($queryParams['sort'] ?? '')) !== '';
        // The tree view lists its folders as one list block. A text search in it pages flat
        // results as the flat view does.
        if ($state->view === 'tree' && $state->q === '') {
            $this->logger->notice('Grid rows were asked for in the tree view, which lists its rows itself.', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'The tree view lists its rows itself.'], 422);
        }

        $rowsFetchStartedAt = $this->monotonicClock->now();
        $rowsResult = $this->mediaTableService->fetchRows($state)->log($this->resultHandler, __METHOD__);
        $rowsFetchMs = ($this->monotonicClock->now() - $rowsFetchStartedAt) * 1000;
        if ($rowsResult->isFailure()) {
            return Response::json(
                ['ok' => false, 'error' => ReaderMessage::of($rowsResult)],
                $rowsResult->isInvalidArgumentFailure() ? 422 : 500,
            );
        }
        /** @var array<string, mixed> $payload */
        $payload = $rowsResult->getValue();

        $buildStartedAt = $this->monotonicClock->now();
        $libraryPaths = $this->libraryRepository->listPathStrings(null)->log($this->resultHandler, __METHOD__);
        $block = $this->gridBlock(
            $request,
            $payload,
            $this->fileIconService->buildExtensionMap(),
            $libraryPaths->isSuccess() ? $libraryPaths->getValue() : [],
        );
        $buildMs = ($this->monotonicClock->now() - $buildStartedAt) * 1000;
        $response = self::withAfterAnswer(Response::json(['ok' => true, 'data' => $block]), $state);

        $serverTiming = sprintf(
            'rows_fetch;dur=%.2f, rows_build;dur=%.2f, total;dur=%.2f',
            $rowsFetchMs,
            $buildMs,
            ($this->monotonicClock->now() - $requestStartedAt) * 1000,
        );
        $this->logger->debug(sprintf(
            'Grid rows server timing: %s (rows=%s).',
            $serverTiming,
            CountFormatter::format(count($block['rows'])),
        ), LogCategory::forClass(self::class));

        return $response->withHeader('Server-Timing', $serverTiming);
    }

    /**
     * GET /ui/media/folders, every folder Folder view lists for the table's query, in its order,
     * as `[path, file count]` pairs. A folder's row sits after the rows of the folders before it,
     * so Collapse All places every folder from this one answer without loading the files.
     */
    public function folderOutline(Request $request): Response
    {
        $queryParams = $request->getQueryParams();
        $this->applyDefaultQueryParams($request, $queryParams);
        $state = MediaQueryState::fromRequest($request);
        if ($state->view !== 'folder') {
            $this->logger->notice(NameMark::fromStars('A folder outline was asked for outside *Folder View*.'), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => NameMark::fromStars('Only *Folder View* lists its folders.')], 422);
        }
        $outline = $this->mediaTableService->folderOutline($state)->log($this->resultHandler, __METHOD__);
        if ($outline->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($outline)], $outline->isInvalidArgumentFailure() ? 422 : 500);
        }
        /** @var array{folders: list<array{label: string, count: int}>, sort_pending: bool} $value */
        $value = $outline->getValue();

        return Response::json(['ok' => true, 'data' => [
            'sort_pending' => $value['sort_pending'],
            'folders' => array_map(static fn(array $folder): array => [$folder['label'], $folder['count']], $value['folders']),
        ]]);
    }

    /**
     * One block of the media grid's rows with the totals the grid sizes itself from: what
     * `GET /ui/media/rows` answers, and what a rendered table carries as its first block.
     *
     * @param array<string, mixed>   $payload What `MediaTableService::fetchRows()` returns.
     * @param array<string, string>  $fileIconMap
     * @param array<array-key, mixed> $libraryPaths
     * @return array{total_rows: int, total_files: int, total_matches: int|null, counted: bool, page: int, per_page: int|null, column_keys: list<string>, rows: list<array{id: int|string, kind: string, attrs: array<string, mixed>, cells: list<string>}>}
     */
    private function gridBlock(Request $request, array $payload, array $fileIconMap, array $libraryPaths): array
    {
        /** @var array<string, mixed> $meta */
        $meta = is_array($payload['meta'] ?? null) ? $payload['meta'] : [];
        $paths = [];
        foreach ($libraryPaths as $path) {
            $paths[] = Cast::toString($path);
        }

        return [
            'total_rows' => Cast::toInt($meta['total_rows'] ?? 0),
            'total_files' => Cast::toInt($meta['total_files'] ?? $meta['total_rows'] ?? 0),
            'total_matches' => isset($meta['total_matches']) ? Cast::toInt($meta['total_matches']) : null,
            // A block that was not counted asks the grid to count the view with its next request.
            'counted' => ($meta['counted'] ?? true) !== false,
            'page' => Cast::toInt($meta['page'] ?? 1),
            'per_page' => isset($meta['per_page']) ? Cast::toInt($meta['per_page']) : null,
            'column_keys' => $this->gridRows->columns($payload)['keys'],
            'rows' => $this->gridRows->rows(
                $payload,
                $fileIconMap,
                $this->dateFormatterFactory->forBrowser((string) $request->getHeader('Accept-Language', '')),
                $paths,
            ),
        ];
    }

    /**
     * The first block of rows a rendered table carries. The tree view's root carries every
     * row it lists as a list block, which the grid holds and opens folders in; any other
     * table carries its first page.
     *
     * @param array<string, mixed>    $payload
     * @param array<string, mixed>    $extraTableVars
     * @param array<string, string>   $fileIconMap
     * @param array<array-key, mixed> $libraryPaths
     * @return array<string, mixed>
     */
    private function tableGridBlock(Request $request, array $payload, array $extraTableVars, array $fileIconMap, array $libraryPaths): array
    {
        $treeRows = $extraTableVars['treeRows'] ?? null;
        if (!is_array($treeRows)) {
            return $this->gridBlock($request, $payload, $fileIconMap, $libraryPaths);
        }
        $paths = [];
        foreach ($libraryPaths as $path) {
            $paths[] = Cast::toString($path);
        }
        $rows = [];
        foreach ($treeRows as $treeRow) {
            if (is_array($treeRow)) {
                /** @var array<string, mixed> $treeRow */
                $rows[] = $treeRow;
            }
        }
        $state = is_array($payload['state'] ?? null) ? $payload['state'] : [];
        $listed = $this->gridRows->treeRows(
            $rows,
            $payload,
            $fileIconMap,
            $this->dateFormatterFactory->forBrowser((string) $request->getHeader('Accept-Language', '')),
            $paths,
            AdditionalFiles::fromRequestValue(Cast::toString($state['additional_files'] ?? '')),
        );

        return [
            'source' => 'list',
            'total_rows' => count($listed),
            'total_files' => 0,
            'total_matches' => null,
            'page' => 1,
            'per_page' => null,
            'column_keys' => $this->gridRows->columns($payload)['keys'],
            'rows' => $listed,
            // What a folder's children request names besides the table state.
            'tree' => [
                'library_id' => Cast::toInt($extraTableVars['treeLibraryId'] ?? 0),
                'column_preset_id' => Cast::toString($extraTableVars['treeColumnPresetId'] ?? ''),
            ],
        ];
    }

    /**
     * GET /ui/media/rows/{id}, one file row of the media grid as JSON, for a live update. A
     * row that no longer exists answers `row: null`, and the grid drops it. Any other failure
     * answers an error, so the grid keeps a row it could not refresh.
     */
    public function gridRow(Request $request): Response
    {
        $mediaFileId = max($request->getIntRoute('id', 0), 0);
        if ($mediaFileId < 1) {
            $this->logger->notice('A grid row was asked for with no positive ID.', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'The row ID is not a positive number.'], 400);
        }

        $result = $this->mediaTableService->fetchSingleRow($mediaFileId, $request)
            ->log($this->resultHandler, __METHOD__);
        if ($result->isFileNotFoundFailure()) {
            return Response::json(['ok' => true, 'data' => ['id' => $mediaFileId, 'row' => null]]);
        }
        if ($result->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 500);
        }
        /** @var array<string, mixed> $payload */
        $payload = $result->getValue();
        $row = $this->gridRows->singleRow(
            $payload,
            $request->getStringQuery('view', 'flat'),
            $this->fileIconService->buildExtensionMap(),
            $this->dateFormatterFactory->forBrowser((string) $request->getHeader('Accept-Language', '')),
            trim($request->getStringQuery('q', '')),
            AdditionalFiles::fromRequestValue($request->getStringQuery('additional_files', '')),
        );

        return Response::json(['ok' => true, 'data' => ['id' => $mediaFileId, 'row' => $row]]);
    }

    /**
     * POST /ui/media/disk-check, Check Files on Disk for the rows in view. The body is
     * `{files, folders}`, the file ids and folder paths the grid shows. The answer names each
     * file `present`, `missing`, or `stale` and each folder `present` or `missing`, and leaves
     * out what the disk gave no answer about within the table's patience. It carries the badge a
     * missing folder's cell shows, which the grid adds to the cell. Each list is cut to the
     * check's cap before a value is read, and a list past four times its cap answers 422.
     */
    public function diskCheck(Request $request): Response
    {
        // Released before the share is asked, because this is a POST, which the kernel's own
        // release for GET and HEAD does not cover. Held, it made every block of rows from the
        // same browser wait out the check, up to 1.2 s on Windows during a scan, measured on
        // 2026-11-22. Nothing below writes the session.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $selection = SelectionRequest::capped($request, MediaDiskCheck::MAX_FILES, MediaDiskCheck::MAX_FOLDERS)->log($this->resultHandler, __METHOD__);
        if ($selection->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($selection)], 422);
        }
        /** @var array{files: list<int>, folders: list<string>} $asked */
        $asked = $selection->getValue();
        $result = $this->diskCheck->check($asked['files'], $asked['folders'])->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 500);
        }
        /** @var array{files: array<int, string>, folders: array<string, string>, changed: array<string, int|null>} $answers */
        $answers = $result->getValue();
        $changed = $answers['changed'];

        // Queued once the answer is sent, because the queue writes the main database, and a
        // writer holding it would hold the answer up to the busy timeout of 30 s.
        return Response::json(['ok' => true, 'data' => [
            'files' => (object) $answers['files'],
            'folders' => (object) $answers['folders'],
            'folder_missing_badge_html' => MediaGridRows::folderMissingBadgeHtml(),
        ]])->afterSend(fn() => $this->diskCheck->queueAutoScan($changed));
    }

    /**
     * POST /ui/media/title-folders, the folder of the title each named file belongs to, for the
     * task states the Posters view shows on its cards. The body is `{files}`, cut to
     * {@see TitleCards::TITLE_FILES_MAX}, and a file of no title is left out.
     */
    public function titleFolders(Request $request): Response
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $selection = SelectionRequest::capped($request, TitleCards::TITLE_FILES_MAX, 0)->log($this->resultHandler, __METHOD__);
        if ($selection->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($selection)], 422);
        }
        $result = $this->titleCards->foldersOfFiles($selection->getValue()['files'])->log($this->resultHandler, __METHOD__);

        return $result->isFailure()
            ? Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 500)
            : Response::json(['ok' => true, 'data' => ['folders' => (object) $result->getValue()]]);
    }

    /**
     * POST /ui/media/rows/selection, the selected files as Copy Rows as Text reads them: the
     * visible column keys, and a line of cell text a file in the table's order. The body is
     * `{files, folders}`, or `{all_matching: true}` for a select all, and the query is the
     * table's state, read as `GET /ui/media/rows` reads it, its library included. A folder row
     * gives no line. A selection past what a copy takes answers 422 with `over_limit`.
     */
    public function selectionRows(Request $request): Response
    {
        $queryParams = $request->getQueryParams();
        $this->applyDefaultQueryParams($request, $queryParams);
        $state = MediaQueryState::fromRequest($request);
        $state->sortExplicit = trim(Cast::toString($queryParams['sort'] ?? '')) !== '';
        if ($state->view === 'tree') {
            $this->logger->notice('Selected grid rows were asked for in the tree view, which has none.', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'The tree view has no grid rows.'], 422);
        }

        $selection = SelectionRequest::body($request);
        $limit = SettingsRegistry::SELECTION_PATHS_MAX;
        $result = $this->mediaTableService->fetchSelectionRows($state, $request, $selection['files'], $selection['folders'], $request->getBoolInput('all_matching'), $limit)
            ->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], $result->isInvalidArgumentFailure() ? 422 : 500);
        }
        /** @var array{over_limit: bool, files: int, payload: array<string, mixed>|null} $answer */
        $answer = $result->getValue();
        if ($answer['over_limit'] || $answer['payload'] === null) {
            return Response::json([
                'ok' => false,
                'over_limit' => true,
                'error' => sprintf(
                    'A copy of rows takes at most %s files, and the selection holds %s.',
                    CountFormatter::format($limit),
                    CountFormatter::format($answer['files']),
                ),
            ], 422);
        }

        return Response::json(['ok' => true, 'data' => [
            'column_keys' => $this->gridRows->columns($answer['payload'])['keys'],
            'lines' => $this->gridRows->textLines(
                $answer['payload'],
                $this->fileIconService->buildExtensionMap(),
                $this->dateFormatterFactory->forBrowser((string) $request->getHeader('Accept-Language', '')),
            ),
        ]]);
    }

    /**
     * Render the media-table partial for an HTMX request, attaching timing and
     * row-count headers.
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $extraTableVars
     * @param array{filename: string, fullPath: string, dirPath: string, fileId?: int}|null $pendingFileHighlight
     */
    private function renderTableFragment(
        Request $request,
        array   $payload,
        array   $extraTableVars,
        ?array  $pendingFileHighlight,
        float   $rowsFetchMs,
        float   $requestStartedAt,
    ): Response {
        $iconMapStartedAt = $this->monotonicClock->now();
        $fileIconMap = $this->fileIconService->buildExtensionMap();
        $iconMapMs = ($this->monotonicClock->now() - $iconMapStartedAt) * 1000;

        $libraryPathsStartedAt = $this->monotonicClock->now();
        $allPathsRes = $this->libraryRepository->listPathStrings(null)->log($this->resultHandler, __METHOD__);
        $allLibPaths = $allPathsRes->isSuccess() ? $allPathsRes->getValue() : [];
        $libraryPathsMs = ($this->monotonicClock->now() - $libraryPathsStartedAt) * 1000;

        $tableRenderStartedAt = $this->monotonicClock->now();
        $tableVars = array_merge([
            'rows'                 => $payload['rows'] ?? [],
            'meta'                 => $payload['meta'] ?? [],
            'state'                => $payload['state'] ?? [],
            'visibleColumnKeys'    => $payload['visible_column_keys'] ?? [],
            'visibleColumnConfigs' => $payload['visible_column_configs'] ?? [],
            'postersColumnConfigs'  => $payload['posters_column_configs'] ?? [],
            'columnMetadata'       => $payload['column_metadata'] ?? [],
            'fileIconMap'          => $fileIconMap,
            'libraryPaths'         => $allLibPaths,
            'styleEvaluator'       => $payload['style_evaluator'] ?? null,
            'filterNotice'         => Cast::toString($payload['filter_notice'] ?? ''),

            'waitingNotice'        => Cast::toString($payload['waiting_notice'] ?? ''),
            'styleNotice'          => Cast::toString($payload['style_notice'] ?? ''),
            'columnNotice'         => Cast::toString($payload['column_notice'] ?? ''),
            'task_result_context'  => $payload['task_result_context'] ?? null,
            'gridBlock'            => $this->tableGridBlock($request, $payload, $extraTableVars, $fileIconMap, $allLibPaths),
            'postersCardSize'       => $this->webSettings->string('ui.posters_card_size'),
        ], $extraTableVars);
        $tableHtml = $this->viewRenderer->render('partials/media-table.php', $tableVars);
        $tableRenderMs = ($this->monotonicClock->now() - $tableRenderStartedAt) * 1000;
        $totalRequestMs = ($this->monotonicClock->now() - $requestStartedAt) * 1000;
        $rowCount = is_array($tableVars['treeRows'] ?? null)
            ? count($tableVars['treeRows'])
            : (is_array($payload['rows'] ?? null) ? count($payload['rows']) : 0);
        /** @var array{view?: string, q?: string} $payloadState */
        $payloadState = (array) ($payload['state'] ?? []);
        $serverTiming = sprintf(
            'rows_fetch;dur=%.2f, icon_map;dur=%.2f, library_paths;dur=%.2f, table_render;dur=%.2f, total;dur=%.2f',
            $rowsFetchMs,
            $iconMapMs,
            $libraryPathsMs,
            $tableRenderMs,
            $totalRequestMs,
        );
        // It also goes to the log rather than only to the Server-Timing response header,
        // which browser devtools alone read, so this breakdown sits next to the
        // repository-level timing in the app log and needs no network panel.
        $this->logger->debug(sprintf(
            'Table fragment server timing: %s (rows=%s).',
            $serverTiming,
            CountFormatter::format($rowCount),
        ), LogCategory::forClass(self::class));

        $response = Response::html($tableHtml)
            ->withHeader('X-Media-Table-Rows-Fetch-Ms', number_format($rowsFetchMs, 2, '.', ''))
            ->withHeader('X-Media-Table-Icon-Map-Ms', number_format($iconMapMs, 2, '.', ''))
            ->withHeader('X-Media-Table-Library-Paths-Ms', number_format($libraryPathsMs, 2, '.', ''))
            ->withHeader('X-Media-Table-Render-Ms', number_format($tableRenderMs, 2, '.', ''))
            ->withHeader('X-Media-Table-Total-Server-Ms', number_format($totalRequestMs, 2, '.', ''))
            ->withHeader('X-Media-Table-Html-Bytes', (string) strlen($tableHtml))
            ->withHeader('X-Media-Table-Row-Count', (string) $rowCount)
            ->withHeader('X-Media-Table-View', Cast::toString($payloadState['view'] ?? ''))
            ->withHeader('Server-Timing', $serverTiming);

        if ($pendingFileHighlight !== null) {
            $response = JsonResponseHeader::apply(
                $response,
                $pendingFileHighlight,
                $this->logger,
                'X-Media-Table-Pending-File-Highlight',
            );
        }

        return $response;
    }

    /**
     * Render the full Media Table page (layout + body) for a non-HTMX request.
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $extraTableVars
     * @param array{filename: string, fullPath: string, dirPath: string, fileId?: int}|null $pendingFileHighlight
     * @param array{id: int, name: string, path: string, crumb: string}|null $titlePlace the title the page opens on
     * @param bool $titleGone true when the URL named a title that no longer exists
     */
    private function renderFullPage(
        Request         $request,
        MediaQueryState $state,
        array           $payload,
        array           $extraTableVars,
        ?array          $pendingFileHighlight,
        bool            $multipleLibrarySelection,
        ?array          $titlePlace,
        bool            $titleGone,
        int             $status = 200,
    ): Response {
        $fileIconMap = $this->fileIconService->buildExtensionMap();
        $allPathsRes2 = $this->libraryRepository->listPathStrings(null)->log($this->resultHandler, __METHOD__);
        $allLibPaths2 = $allPathsRes2->isSuccess() ? $allPathsRes2->getValue() : [];
        $pathSourcesRes = $this->libraryRepository->listPathSources()->log($this->resultHandler, __METHOD__);
        $pathSources = $pathSourcesRes->isSuccess() ? $pathSourcesRes->getValue() : [];

        $headerVisSetting = $this->webSettings->string('ui.default_header_visibility');
        $detailDesc = MediaControlRegistry::descriptor('detail_visible');
        if ($headerVisSetting === 'last_used' && $detailDesc !== null) {
            $mediaDetailShellVisible = $this->webSettings->operationalBool((string) $detailDesc['settingKey'], true);
        } elseif ($headerVisSetting === 'show') {
            $mediaDetailShellVisible = true;
        } elseif ($headerVisSetting === 'hide') {
            $mediaDetailShellVisible = false;
        } else {
            $mediaDetailShellVisible = true;
        }
        // The library band has nothing to show before a library holds a file, so the panel
        // waits folded and app/table-layout opens it when the first rows arrive. The stored
        // preference is untouched, and a failed probe shows the panel.
        $mediaPanelAwaitsFiles = false;
        if ($mediaDetailShellVisible) {
            $filesResult = $this->libraryRepository->hasLibraryFiles()->log($this->resultHandler, __METHOD__);
            $mediaPanelAwaitsFiles = $filesResult->isSuccess() && $filesResult->getValue() === false;
        }
        if ($mediaPanelAwaitsFiles) {
            $mediaDetailShellVisible = false;
        }

        $controlGates = [
            'ui.default_header_visibility' => $headerVisSetting,
            'ui.default_view_mode'         => $this->webSettings->string('ui.default_view_mode'),
            'ui.default_filter_preset'     => $this->webSettings->string('ui.default_filter_preset'),
            'ui.default_column_preset'     => $this->webSettings->string('ui.default_column_preset'),
            'ui.default_library'           => $this->webSettings->string('ui.default_library'),
            'ui.default_style_presets'     => $this->webSettings->string('ui.default_style_presets'),
        ];

        // The layout seeds appState from these and the Filter options menu renders its rows
        // from them. One reader per jump rule key, and PathNavRepository owns all four. The
        // bar's own controllers read the same preferences, and a second reader here is a
        // second answer waiting to drift from that one.
        $filterOptions = [
            'showFilterChipsInPathBar' => $this->webSettings->bool('path_nav.show_filter_chips'),
            'jumpKeepsFilterPreset'    => $this->pathNavRepository->jumpKeepsFilterPreset(),
            'jumpKeepsSearch'          => $this->pathNavRepository->jumpKeepsSearch(),
            'jumpKeepsTempFilter'      => $this->pathNavRepository->jumpKeepsTempFilter(),
            'titleKeepsFilterPreset'   => $this->pathNavRepository->titleKeepsFilterPreset(),
            'titleKeepsTempFilter'     => $this->pathNavRepository->titleKeepsTempFilter(),
            'tagsAllLibraries'         => $this->pathNavRepository->tagsAllLibraries(),
        ];

        $bodyVars = array_merge([
            'rows'                    => $payload['rows'] ?? [],
            'meta'                    => $payload['meta'] ?? [],
            'state'                   => $payload['state'] ?? [],
            'libraries'               => $payload['libraries'] ?? [],
            'filterPresets'           => $payload['filter_presets'] ?? [],
            'columnPresets'           => $payload['column_presets'] ?? [],
            'stylePresets'            => $payload['style_presets'] ?? [],
            'activeStylePresetIds'    => $payload['active_style_preset_ids'] ?? [],
            'activeLibraryIds'        => $state->activeLibraryIds,
            'multipleLibrarySelection' => $multipleLibrarySelection,
            'workFolderName'          => Cast::toString($payload['work_folder_name'] ?? ''),
            'columnMetadata'          => $payload['column_metadata'] ?? [],
            'columnSortKeys'          => $payload['column_sort_keys'] ?? [],
            'conditionLabels'         => $payload['condition_labels'] ?? [],
            'filterLookupData'        => $payload['filter_lookup_data'] ?? ['libraries' => [], 'mediamanager_tags' => [], 'mediamanager_custom_formats' => []],
            'postersColumnConfigs'     => $payload['posters_column_configs'] ?? [],
            'visibleColumnKeys'       => $payload['visible_column_keys'] ?? [],
            'visibleColumnConfigs'    => $payload['visible_column_configs'] ?? [],
            'mercureUrl'              => $this->mercureSettings->subscribeUrl([MercureTopics::tasks(), MercureTopics::mem(), MercureTopics::libraryStats(), MercureTopics::mediaRows(), MercureTopics::titleTags()]),
            'deferInitialTableFetch'  => (bool) ($payload['defer_initial_table_fetch'] ?? false),
            'folderRowStyle'          => SettingsRegistry::folderRowStyle($this->webSettings->string('ui.folder_row_style')),
            'treeGuideLines'          => $this->webSettings->bool('ui.tree_guide_lines'),
            'folderValues'            => $this->webSettings->bool('ui.folder_values'),
            'autoExpandColumns'       => $this->webSettings->bool('ui.table_auto_expand_columns'),
            'tableThinScrollbars'     => $this->webSettings->bool('ui.table_thin_scrollbars'),
            'tableGridLines'          => $this->webSettings->bool('ui.table_grid_lines'),
            'tableRowCheckboxes'      => $this->webSettings->bool('ui.table_row_checkboxes'),
            'naturalSort'             => $this->webSettings->bool('ui.table_natural_sort'),
            'postersCardSize'          => $this->webSettings->string('ui.posters_card_size'),
            'checkFilesOnDisk'        => $this->webSettings->bool('ui.check_file'),
            'treeDoubleClickNavigate' => $this->webSettings->bool('ui.tree_double_click_navigate'),
            'treeTitlePreExpandDepth' => (int) $this->webSettings->string('ui.tree_title_pre_expand_depth'),
            'treeExpandAllRows'       => SettingsRegistry::treeExpandAllRows($this->webSettings->int('ui.tree_expand_all_rows')),
            'taskDefinitions'         => $this->buildTaskDefinitionsForUi(),
            'pinnedTasks'             => $this->pinnedTaskService->current()->toArray(),
            'fileIconMap'             => $fileIconMap,
            'libraryPaths'            => $allLibPaths2,
            'libraryPathSources'      => $pathSources,
            'pendingFileHighlight'    => $pendingFileHighlight,
            'titlePlace'              => $titlePlace,
            'titleGone'               => $titleGone,
            'mediaDetailShellVisible' => $mediaDetailShellVisible,
            'mediaPanelAwaitsFiles'   => $mediaPanelAwaitsFiles,
            'mediaPanelOptions'     => $this->mediaPanelOptions(),
            'styleEvaluator'          => $payload['style_evaluator'] ?? null,
            'filterRefusal'           => Cast::toString($payload['filter_refusal'] ?? ''),
            'filterNotice'            => Cast::toString($payload['filter_notice'] ?? ''),

            'waitingNotice'           => Cast::toString($payload['waiting_notice'] ?? ''),
            'styleNotice'             => Cast::toString($payload['style_notice'] ?? ''),
            'columnNotice'            => Cast::toString($payload['column_notice'] ?? ''),
            'task_result_context'     => $payload['task_result_context'] ?? null,
            'gridBlock'               => $this->tableGridBlock($request, $payload, $extraTableVars, $fileIconMap, $allLibPaths2),
            'controlGates'            => $controlGates,
            'libraryView'             => $this->libraryViewBootstrap($request, $state),
            'defaultSort'             => $this->savedDefaultSort(),
            'enabledProviderServices' => $this->providerAvailability->sourceKeys(),
            'favoritePaths'           => array_column($this->pathNavRepository->loadFavorites(), 'path'),
        ], $filterOptions, $extraTableVars);

        $body = $this->viewRenderer->render('pages/media-table.php', $bodyVars);

        // For tree, the state's q is always empty; flat/folder use the payload state.
        $topSearchValue = $state->view === 'tree'
            ? ''
            : Cast::toString((is_array($payload['state'] ?? null) ? ($payload['state']['q'] ?? '') : ''));

        $html = $this->viewRenderer->render('layout.php', [
            'pageTitle'                   => self::documentTitle($request, $titlePlace['name'] ?? ''),
            'contentHtml'                     => $body,
            'activeNav'                   => 'media-table',
            'topSearchValue'              => $topSearchValue,
            'csrfToken'                   => $this->csrfService->ensureSessionToken(),
            'mercureUrl'                  => $this->mercureSettings->subscribeUrl([MercureTopics::tasks(), MercureTopics::mem(), MercureTopics::libraryStats(), MercureTopics::mediaRows(), MercureTopics::titleTags()]),
        ] + $filterOptions);

        return Response::html($html, $status);
    }

    // Remembered state persistence

    /**
     * POST /ui/media/remembered-state
     *
     * Persists the last-used view/column/filter/library/style so the server can
     * render the correct initial state without a JS redirect.
     *
     * Only persistent controls whose gate is ON are saved.  Multi-value controls
     * (styles) always write even when empty so a cleared selection is persisted.
     */
    public function rememberedState(Request $request): Response
    {
        foreach (MediaControlRegistry::descriptors() as $d) {
            if ($d['scope'] !== 'persistent') {
                continue;
            }

            if ($d['gate'] !== null && $this->webSettings->string($d['gate']) !== 'last_used') {
                continue;
            }

            $rawValue = $request->getStringInput($d['queryParam'], '');

            // detail_visible is stored as '1' / '0'; skip if no input.
            if ($d['key'] === 'detail_visible') {
                if ($rawValue === '') {
                    continue;
                }
                $value = $rawValue === '1' ? '1' : '0';
            } elseif ($d['multiValue']) {
                // A multi-value control is written only when the parameter is present in
                // the request. getInputParam() keeps an empty string, which is a user who
                // cleared the selection, from being coerced to null, because null means the
                // key was absent.
                $rawValue = $request->getInputParam($d['queryParam']);
                if ($rawValue === null) {
                    continue;
                }
                $value = Cast::toString($rawValue);
            } else {
                if ($rawValue === '') {
                    continue;
                }
                $value = Cast::toString($rawValue);
            }

            $this->appSettingsRepository->upsertRaw(
                (string) $d['settingKey'],
                $value,
            )->log($this->resultHandler, __METHOD__);
        }

        return Response::json(['ok' => true]);
    }

    /**
     * POST /ui/media/table-sort
     *
     * Reads the values a slow sort of the table the query names orders by: the titles of the Posters
     * view, or the folders of Folder view. `ticket` names the request, so the page can end it, and
     * the answer's `state` is `ready`, `busy`, or `ended`.
     */
    public function prepareTableSort(Request $request): Response
    {
        $ticket = trim(Cast::toString($request->getInputParam('ticket')));
        if ($ticket === '') {
            $this->logger->notice('A sort was asked for with no ticket.', LogCategory::forClass(self::class));

            return Response::json(['ok' => false, 'error' => 'The sort has no ticket.'], 400);
        }
        // The sort takes seconds, and the session's lock would hold every other request of the reader.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $prepared = $this->mediaTableService->prepareSort(MediaQueryState::fromRequest($request), $ticket)->log($this->resultHandler, __METHOD__);
        if ($prepared->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($prepared)], 500);
        }

        return Response::json(['ok' => true, 'state' => $prepared->getValue()]);
    }

    /** POST /ui/media/table-sort/end ends the sort a page asked for and no longer waits for. */
    public function endTableSort(Request $request): Response
    {
        $ticket = trim(Cast::toString($request->getInputParam('ticket')));
        if ($ticket !== '') {
            $this->mediaTableService->endSort($ticket);
        }

        return Response::json(['ok' => true]);
    }

    /**
     * POST /ui/media/folder-values
     *
     * The values the rows of some folders of Folder view show, for the table state the query names.
     * The body's `folders` is a JSON list of paths, and the answer holds each one's cells by column.
     */
    public function folderValues(Request $request): Response
    {
        // Released before the values are read, as diskCheck() releases it.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $folders = array_slice(Cast::toStringList(RequestJson::decodeArrayOrEmpty(Cast::toString($request->getInputParam('folders')))), 0, SettingsRegistry::FOLDER_VALUES_MAX);
        $read = $this->mediaTableService->fetchFolderValues(MediaQueryState::fromRequest($request), $folders)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($read)], 500);
        }
        $found = $read->getValue();

        return Response::json(['ok' => true, 'data' => ['folders' => $this->gridRows->folderCells(
            $found['payload'],
            $found['shown'],
            $this->fileIconService->buildExtensionMap(),
            $this->dateFormatterFactory->forBrowser((string) $request->getHeader('Accept-Language', '')),
        )]]);
    }

    /**
     * POST /ui/media/search-types
     *
     * Persists the top-search type filter so the layout can restore it on the
     * next page, in any browser. Empty is a real choice (every type off), not
     * a skip; missing the field is a bad request.
     */
    public function rememberSearchTypes(Request $request): Response
    {
        $raw = $request->getInputParam('types');
        if (!is_string($raw)) {
            $this->logger->notice('rememberSearchTypes missing types field', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Missing types'], 400);
        }

        $this->appSettingsRepository
            ->upsertRaw(
                GeneralSearchTypeCatalog::SETTING_KEY,
                GeneralSearchTypeCatalog::toStoredValue($raw),
            )
            ->log($this->resultHandler, __METHOD__);

        return Response::json(['ok' => true]);
    }
}
