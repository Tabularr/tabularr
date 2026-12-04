<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\AppSettingsRepository;
use App\Config\Model\MediaKind;
use App\Config\Registry\LibraryRegistry;
use App\Config\SettingsRegistry;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\PathGuard;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaManager\MediaManagerTitleEditService;
use App\MediaManager\Models\MediaManagerTitleEditConnection;
use App\Web\Config\Icon;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\EpisodeOrderPanel;
use App\Web\Presenters\GrowthMeasures;
use App\Web\Presenters\LibraryPeekCard;
use App\Web\Presenters\MediaComparisonTable;
use App\Web\Presenters\MediaCopyValues;
use App\Web\Presenters\MediaDetailFilePanels;
use App\Web\Presenters\MediaDetailTitlePanel;
use App\Web\Presenters\MediaFolderFilesTable;
use App\Web\Presenters\MediaFolderSummary;
use App\Web\Presenters\MediaHistoryPresenter;
use App\Web\Presenters\MediaTrackTotals;
use App\Web\Presenters\MetadataChoicesPanel;
use App\Web\Presenters\TitleBackdrop;
use App\Web\Presenters\TitleTagStrip;
use App\Web\Repositories\AlbumArtistTextRepository;
use App\Web\Repositories\AlbumArtistTexts;
use App\Web\Repositories\FolderEventsRepository;
use App\Web\Repositories\FolderGrowthBasis;
use App\Web\Repositories\MediaComparisonFile;
use App\Web\Repositories\MediaComparisonRepository;
use App\Web\Repositories\MediaCopyRow;
use App\Web\Repositories\MediaFolderFile;
use App\Web\Repositories\MediaTitleCommandsRepository;
use App\Web\Repositories\TitleCastRepository;
use App\Web\Repositories\TitleDetailsRepository;
use App\Web\Services\EpisodeOrderChoices;
use App\Web\Services\MediaDetailTextLists;
use App\Web\Services\MediaTableService;
use App\Web\Services\MetadataChoicePanels;
use App\Web\Services\SelectionRequest;
use App\Web\Services\SetEpisodeOrderPreview;
use App\Web\Templating\ViewRenderer;

/**
 * The media detail-panel domain: title/file detail rendering, file & folder
 * history (HTML partials + JSON feeds), and the per-file live-task partial.
 *
 * It is split out of {@see MediaTableController}, which keeps the table page, the
 * selection and the row-render surface, so the detail and history endpoints own their own
 * class. The routes, response shapes and rendered views are unchanged.
 */
class MediaDetailController
{
    public function __construct(
        private readonly MediaTableService   $mediaTableService,
        private readonly ViewRenderer          $viewRenderer,
        private readonly ResultHandler         $resultHandler,
        private readonly LoggerInterface        $logger,
        private readonly MediaHistoryPresenter $mediaHistoryPresenter,
        private readonly LibraryRepository     $libraryRepository,
        private readonly AppSettingsRepository $appSettingsRepository,
        private readonly MediaInfoRepository  $mediaInfoRepository,
        private readonly TitleDetailsRepository $titleDetailsRepository,
        private readonly ByteFormatter        $byteFormatter,
        private readonly LanguageUtils        $languageUtils,
        private readonly TitleCastRepository $titleCastRepository,
        private readonly TitleTagStrip $titleTagStrip,
        private readonly MediaManagerTitleEditService $titleEdits,
        private readonly MediaComparisonRepository $comparisonRepository,
        private readonly MediaTitleCommandsRepository $titleCommands,
        private readonly LibraryRegistry $libraryRegistry,
        private readonly UnreachableRootGuard $rootGuard,
        private readonly EpisodeOrderChoices $episodeOrders,
        private readonly SetEpisodeOrderPreview $orderPreview,
        private readonly FolderEventsRepository $folderEventsRepository,
        private readonly MetadataChoicePanels $metadataChoicePanels,
        private readonly AlbumArtistTextRepository $albumArtistTexts,
    ) {}

    public function titleDetailFromMediaFileId(Request $request): Response
    {
        $mediaFileId = max($request->getIntRoute('id', 0), 0);
        if ($mediaFileId < 1) {
            return $this->detailErrorResponse($request, 'Invalid media file ID.');
        }

        $detailResult = $this->mediaTableService->fetchDetail($mediaFileId)->log($this->resultHandler, __METHOD__);
        if ($detailResult->isFailure()) {
            return $this->detailErrorResponse($request, ReaderMessage::of($detailResult), self::failureStatus($detailResult));
        }

        $payload = $detailResult->getValue();
        /** @var array<string, mixed> $payload */
        if ($request->wantsJson()) {
            return Response::json(['ok' => true, 'data' => $payload]);
        }

        $html = $this->viewRenderer->render('partials/media-detail-panel.php', [
            'detail'             => $payload,
            'detailTextLists'    => $this->detailTextLists($payload),
            'filePanels'         => $this->filePanels($mediaFileId, $payload),
            'titleTagLaneHtml'   => $this->titleTagLaneHtml($payload),
            'titleEditConnections' => $this->titleEditConnections($payload),
            'titleEpisodeOrders' => $this->hasEpisodeOrders($payload),
            'titleFolderCounts'  => $this->titleFolderCounts($payload),
            'libraryFolders'     => $this->libraryFolders($payload),
            'albumArtists'       => $this->albumArtists(self::mediaTitleId($payload), Cast::toString($payload['kind'] ?? '')),
            'showPoster'         => $this->readBoolSetting('ui.show_poster_in_detail', true),
            'compactIds'         => $this->readBoolSetting('ui.external_ids_compact_in_detail'),
            'backdrop'           => $this->backdrop($payload),
            'metadataChoices'    => $this->metadataChoices($payload),
        ]);

        return Response::html($html);
    }

    /**
     * The title's details under the detail sheet's Overview, which the sheet fetches on the
     * pane's first open.
     *
     * A failure renders an error line inside the panel rather than an empty one.
     */
    public function titleDetailsPanel(Request $request): Response
    {
        $titleId = max($request->getIntRoute('id', 0), 0);
        if ($titleId < 1) {
            return Response::html(self::errorLine('Invalid title ID.'), 400);
        }

        $result = $this->titleDetailsRepository->fetchSummary($titleId)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return self::panelFailure($result->isFileNotFoundFailure(), 'Title details');
        }

        return Response::html($this->viewRenderer->render('partials/media-detail-title-panel.php', [
            'panel' => MediaDetailTitlePanel::fromSummary($result->getValue(), $this->byteFormatter, $this->languageUtils),
            'metadataChoices' => $this->metadataChoicePanels->for($titleId, MediaKind::fromTitleKind($result->getValue()->kind)),
            'albumArtists' => $this->albumArtists($titleId, $result->getValue()->kind),
        ]));
    }

    /** The library band's card for a poster on its shelf, which the band fetches on the poster's first hover. */
    public function titlePeekCard(Request $request): Response
    {
        $titleId = $request->getRouteId();
        if ($titleId === null) {
            return Response::html(self::errorLine('Invalid title ID.'), 400);
        }

        $detailResult = $this->mediaTableService->fetchTitleDetail($titleId)->log($this->resultHandler, __METHOD__);
        if ($detailResult->isFailure()) {
            return self::panelFailure($detailResult->isFileNotFoundFailure(), 'The title');
        }
        /** @var array<string, mixed> $detail */
        $detail = $detailResult->getValue();
        // The card reads without the file totals when they fail, as the title details pane would not.
        $summaryResult = $this->titleDetailsRepository->fetchSummary($titleId)->log($this->resultHandler, __METHOD__);

        return Response::html($this->viewRenderer->render('partials/library-peek-card.php', [
            'card' => LibraryPeekCard::build(
                $detail,
                $summaryResult->isSuccess() ? $summaryResult->getValue() : null,
                $this->detailTextLists($detail),
                $this->byteFormatter,
            ),
        ]));
    }

    /** Loads the cast panel on the title icon's first hover or focus. */
    public function titleCastPanel(Request $request): Response
    {
        $titleId = $request->getRouteId();
        if ($titleId === null) {
            $this->logger->notice('Invalid cast panel title ID.', LogCategory::forClass(self::class));
            return Response::html(self::errorLine('Invalid title ID.'), 400);
        }

        $result = $this->titleCastRepository->fetchCast($titleId, SettingsRegistry::DETAIL_CAST_ROWS)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return self::panelFailure($result->isFileNotFoundFailure(), 'The cast');
        }

        return Response::html($this->viewRenderer->render('partials/media-detail-cast-panel.php', [
            'cast' => $result->getValue(),
        ]));
    }

    public function titleDetailFromTitleId(Request $request): Response
    {
        $titleId = max($request->getIntRoute('id', 0), 0);
        if ($titleId < 1) {
            return Response::html(self::errorLine('Invalid title ID.'), 400);
        }

        $result = $this->mediaTableService->fetchTitleDetail($titleId)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return Response::html(self::errorLine(ReaderMessage::of($result)), self::failureStatus($result));
        }

        /** @var array<string, mixed> $detail */
        $detail = $result->getValue();
        $folderSummary = $this->folderSummary($titleId, $detail, $request->getStringQuery('folder', ''));
        // A season's folder shows the season's poster.
        $titlePath = rtrim(Cast::toString($detail['title_path'] ?? ''), '/');
        if ($folderSummary?->volume !== null && $folderSummary->path !== $titlePath && Cast::toString($detail['kind'] ?? '') === MediaKind::Series->titleKind()) {
            $detail = $this->mediaTableService->withSeasonArtwork($detail, $titleId, $folderSummary->volume);
        }
        $html = $this->viewRenderer->render('partials/media-detail-panel.php', [
            'detail'             => $detail,
            'folderSummary'      => $folderSummary,
            'detailTextLists'    => $this->detailTextLists($detail),
            'titleTagLaneHtml'   => $this->titleTagLaneHtml($detail),
            'titleEditConnections' => $this->titleEditConnections($detail),
            'titleEpisodeOrders' => $this->hasEpisodeOrders($detail),
            'titleFolderCounts'  => $this->titleFolderCounts($detail),
            'libraryFolders'     => $this->libraryFolders($detail),
            'albumArtists'       => $this->albumArtists(self::mediaTitleId($detail), Cast::toString($detail['kind'] ?? '')),
            'showPoster'         => $this->readBoolSetting('ui.show_poster_in_detail', true),
            'compactIds'         => $this->readBoolSetting('ui.external_ids_compact_in_detail'),
            'backdrop'           => $this->backdrop($detail),
            'metadataChoices'    => $this->metadataChoices($detail),
        ]);

        return Response::html($html);
    }

    /**
     * A comparison of a title's files, which the Episodes and Tracklist panes and a folder's
     * Files pane fetch on their first open, or with `view=totals` what a folder's files hold
     * between them, for its Tracks pane, or with `view=files` every file under a folder, for
     * its Files pane. A row of either table opens its file in the panel.
     *
     * `file` marks the file the panel shows and opens on its volume, `library` keeps to that
     * file's library, so a title kept in two libraries does not list each episode twice, and
     * `folder` keeps to the files under one folder. `volume` picks the volume to show, and
     * `none` the files outside every volume, or for a folder's files the subfolder to show.
     */
    public function titleFilesPanel(Request $request): Response
    {
        $titleId = $request->getRouteId();
        if ($titleId === null) {
            return Response::html(self::errorLine('Invalid title ID.'), 400);
        }
        $folder = trim($request->getStringQuery('folder', ''));
        $libraryId = max($request->getIntQuery('library', 0), 0);
        if ($request->getStringQuery('view', '') === 'files') {
            return $this->folderFilesPanel($titleId, $libraryId, rtrim($folder, '/'), $request->getStringQuery('volume', ''));
        }
        $result = $this->comparisonRepository->listTitleFiles($titleId, $libraryId, $folder)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return self::panelFailure(false, 'The files');
        }
        $files = $result->getValue();

        if ($request->getStringQuery('view', '') === 'totals') {
            return Response::html($this->viewRenderer->render('partials/media-detail/totals.php', [
                'totals' => MediaTrackTotals::build($files, $this->languageUtils),
            ]));
        }

        $kind = MediaKind::fromTitleKind($request->getStringQuery('kind', ''));
        $fileId = max($request->getIntQuery('file', 0), 0);
        $volumes = MediaComparisonTable::volumes($files, $kind);
        $volume = MediaComparisonTable::openingVolume($request->getStringQuery('volume', ''), $files, $fileId, $volumes);
        $shown = count($volumes) < 2 ? $files : array_values(array_filter(
            $files,
            static fn(MediaComparisonFile $file): bool => ($file->volume === null ? 'none' : (string) $file->volume) === $volume,
        ));

        return Response::html($this->viewRenderer->render('partials/media-detail/comparison.php', [
            'files' => $shown,
            'columns' => MediaComparisonTable::chosenColumns($this->readStringSetting(MediaComparisonTable::settingKey(MediaComparisonTable::EPISODES))),
            'currentFileId' => $fileId,
            'kind' => $kind,
            'volumes' => count($volumes) < 2 ? [] : $volumes,
            'volume' => $volume,
            'source' => '/partials/title/' . $titleId . '/files?' . http_build_query(array_filter([
                'file' => $fileId > 0 ? $fileId : null,
                'library' => $libraryId > 0 ? $libraryId : null,
                'folder' => $folder !== '' ? $folder : null,
                'kind' => $kind?->titleKind(),
            ], static fn(mixed $value): bool => $value !== null)),
            'opensFiles' => true,
        ]));
    }

    /**
     * A folder's Files pane: every file under the folder, one of its subfolders at a time when
     * the files span several, under the columns of the Files pane's own setting.
     */
    private function folderFilesPanel(int $titleId, int $libraryId, string $folder, string $requestedGroup): Response
    {
        if ($folder === '') {
            return Response::html(self::errorLine('No folder was given.'), 400);
        }
        $result = $this->comparisonRepository->listFolderFiles($titleId, $libraryId, $folder)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return self::panelFailure(false, 'The files');
        }
        $files = $result->getValue();
        $groups = MediaFolderFilesTable::groups($files, $folder);
        $group = MediaFolderFilesTable::openingGroup($requestedGroup, $groups);
        $shown = $groups === [] ? $files : array_values(array_filter(
            $files,
            static fn(MediaFolderFile $file): bool => MediaFolderFilesTable::groupOf($file, $folder) === $group,
        ));

        return Response::html($this->viewRenderer->render('partials/media-detail/folder-files.php', [
            'files' => $shown,
            'columns' => MediaFolderFilesTable::chosenColumns($this->readStringSetting(MediaFolderFilesTable::SETTING)),
            'base' => $groups === [] || $group === MediaFolderFilesTable::HERE ? $folder : $folder . '/' . $group,
            'groups' => $groups,
            'group' => $group,
            'source' => '/partials/title/' . $titleId . '/files?' . http_build_query(array_filter([
                'library' => $libraryId > 0 ? $libraryId : null,
                'folder' => $folder,
                'view' => 'files',
            ], static fn(mixed $value): bool => $value !== null)),
        ]));
    }

    /**
     * The selection band's Files pane, a comparison of the selected files, or with
     * `view=totals` its Totals pane, what they hold between them.
     *
     * The body names the selection as the selection summary's does, and the query carries the
     * table's filters. Both panes read the first selected files in table order, at most
     * {@see SettingsRegistry::MEDIA_SELECTION_PANE_FILE_CAP}, and say so when there are more.
     */
    public function selectionFilesPanel(Request $request): Response
    {
        $selection = SelectionRequest::read($request, $this->appSettingsRepository);
        $cap = SettingsRegistry::MEDIA_SELECTION_PANE_FILE_CAP;
        $page = $this->mediaTableService->fetchSelectionPage($request, $selection['files'], $selection['folders'], $cap + 1)->log($this->resultHandler, __METHOD__);
        if ($page->isFailure()) {
            return self::panelFailure(false, 'The selected files');
        }
        $ids = $page->getValue();
        $capNote = '';
        if (count($ids) > $cap) {
            $ids = array_slice($ids, 0, $cap);
            $count = $this->mediaTableService->fetchSelectionCount($request, $selection['files'], $selection['folders'])->log($this->resultHandler, __METHOD__);
            $total = $count->isSuccess() ? $count->getValue() : 0;
            $capNote = $total > $cap
                ? 'The first ' . CountFormatter::format($cap) . ' of ' . CountFormatter::withNoun($total, 'selected file', 'selected files') . ', in table order.'
                : '';
        }
        $result = $this->comparisonRepository->listFiles($ids)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return self::panelFailure(false, 'The selected files');
        }
        $files = $result->getValue();

        if ($request->getStringQuery('view', '') === 'totals') {
            return Response::html($this->viewRenderer->render('partials/media-detail/totals.php', [
                'totals' => MediaTrackTotals::build($files, $this->languageUtils, withReleaseGroups: true),
                'capNote' => $capNote,
            ]));
        }

        // The rows are coded as the one kind of title they share, and as episodes otherwise.
        $kinds = array_values(array_unique(array_map(static fn(MediaComparisonFile $file): string => $file->titleKind, $files)));

        return Response::html($this->viewRenderer->render('partials/media-detail/comparison.php', [
            'files' => $files,
            'columns' => MediaComparisonTable::chosenColumns($this->readStringSetting(MediaComparisonTable::settingKey(MediaComparisonTable::SELECTION))),
            'currentFileId' => 0,
            'kind' => count($kinds) === 1 ? MediaKind::fromTitleKind($kinds[0]) : null,
            'volumes' => [],
            'volume' => '',
            'source' => '',
            'withVolume' => true,
            'capNote' => $capNote,
            'columnsMenu' => 'media-panel-selection-columns',
        ]));
    }

    /**
     * The title and ID values of a right-click menu's rows, for its Copy submenu, and the
     * titles behind them, for the title rows of its Edit submenu.
     *
     * The body names files by id under `files` and folders by path under `folders`. A row with
     * no title is left out. The connections that can edit a title are read only when every row
     * shares one title, because that is the only case the Edit submenu offers them.
     */
    public function copyValues(Request $request): Response
    {
        // The menu posts at most this many rows, and a post that holds more is read up to them,
        // because the titles of a selection of the whole table ran out of memory.
        $most = SettingsRegistry::MEDIA_COPY_VALUES_MAX_ROWS;
        $fileIds = [];
        foreach ((array) $request->getBodyParam('files', []) as $value) {
            $id = Cast::toInt($value);
            if ($id > 0 && count($fileIds) < $most) {
                $fileIds[$id] = $id;
            }
        }
        $fileIds = array_values($fileIds);
        $folderPaths = [];
        foreach ((array) $request->getBodyParam('folders', []) as $value) {
            $path = trim(Cast::toString($value));
            if ($path !== '' && count($fileIds) + count($folderPaths) < $most) {
                $folderPaths[$path] = $path;
            }
        }
        $folderPaths = array_values($folderPaths);

        $files = $this->titleCommands->fileRows($fileIds)->log($this->resultHandler, __METHOD__);
        $folders = $this->titleCommands->folderRows($folderPaths)->log($this->resultHandler, __METHOD__);
        if ($files->isFailure() || $folders->isFailure()) {
            return Response::json(['ok' => false, 'error' => 'The titles of these rows could not be read.'], 500);
        }
        $rows = [...$files->getValue(), ...$folders->getValue()];
        $titleIds = array_values(array_unique(array_map(static fn(MediaCopyRow $row): int => $row->titleId, $rows)));
        $titles = $this->titleCommands->titles($titleIds)->log($this->resultHandler, __METHOD__);
        if ($titles->isFailure()) {
            return Response::json(['ok' => false, 'error' => 'The titles of these rows could not be read.'], 500);
        }
        $connections = count($titleIds) === 1 ? [$titleIds[0] => $this->editConnections($titleIds[0])] : [];

        return Response::json(['ok' => true, 'data' => MediaCopyValues::payload($rows, $titles->getValue(), $connections, $this->orderPreview->titlesWithOrders($titleIds))]);
    }

    /** The Tags pane: the title's tags grouped by where they come from, on its first open. */
    public function titleTagGroupsPanel(Request $request): Response
    {
        $titleId = $request->getRouteId();
        if ($titleId === null) {
            return Response::html(self::errorLine('Invalid title ID.'), 400);
        }

        return $this->titleTagStrip->groupsResponse($titleId);
    }

    /**
     * A series' episode order for each metadata provider that serves its episodes, which the
     * Order pane fetches on its first open. Any other title answers nothing.
     */
    public function titleEpisodeOrderPanel(Request $request): Response
    {
        $titleId = $request->getRouteId();
        if ($titleId === null) {
            return Response::html(self::errorLine('Invalid title ID.'), 400);
        }
        $panels = $this->episodeOrders->panels($titleId)->log($this->resultHandler, __METHOD__);
        if ($panels->isFailure()) {
            return Response::html(self::errorLine('The episode order could not be read.'));
        }

        return Response::html($this->viewRenderer->render('partials/media-detail/episode-order.php', ['titleId' => $titleId, 'panels' => $panels->getValue()]));
    }

    /**
     * POST /ui/title/{id}/episode-order records a person's episode order for one metadata
     * provider, or Automatic, queues the series' refetch, and answers the choices again.
     */
    public function chooseEpisodeOrder(Request $request): Response
    {
        $titleId = $request->getRouteId();
        if ($titleId === null) {
            return Response::html(self::errorLine('Invalid title ID.'), 400);
        }
        $chosen = $this->episodeOrders->choose($titleId, $request->getStringInput('service'), $request->getStringInput('order'))
            ->log($this->resultHandler, __METHOD__);
        if ($chosen->isFailure()) {
            return Response::html(self::errorLine(ReaderMessage::of($chosen)), $chosen->isInvalidArgumentFailure() ? 400 : 500);
        }

        // The choice changes its own panel alone, and a list that cannot be read leaves the others out.
        $panels = $this->episodeOrders->panels($titleId)->log($this->resultHandler, __METHOD__);
        $shown = array_map(
            static fn(EpisodeOrderPanel $panel): EpisodeOrderPanel => $panel->service === $chosen->getValue()->service ? $chosen->getValue() : $panel,
            $panels->isSuccess() ? $panels->getValue() : [$chosen->getValue()],
        );
        $response = Response::html($this->viewRenderer->render('partials/media-detail/episode-order.php', ['titleId' => $titleId, 'panels' => $shown]));

        return $chosen->getValue()->undo === null ? $response : MetadataChoicesController::announceOrder($response, $titleId, $this->logger);
    }

    public function titleByPath(Request $request): Response
    {
        $path = trim($request->getStringQuery('path', ''));
        if ($path === '') {
            $this->logger->notice('titleByPath path is required', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'path is required'], 400);
        }

        // If the path is a file, strip the filename and navigate to the parent dir. A share
        // is asked from a child, so a silent one leaves the path as given. A path outside
        // every library is never asked about, so a request cannot make the server reach it.
        if ($this->isInsideLibraries($path) && $this->rootGuard->fileExists($path) === true) {
            $path = dirname($path);
        }

        $result = $this->mediaTableService->fetchTitleByPath($path)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->notice(__METHOD__ . ' Service call failed error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 500);
        }

        $existsResult = $this->mediaTableService->pathExistsInDatabase($path)->log($this->resultHandler, __METHOD__);
        if ($existsResult->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($existsResult)], 500);
        }

        $items = $result->getValue();
        $existsPayload = $existsResult->getValue();
        $pathExists = (bool) ($existsPayload['exists'] ?? false);
        return Response::json(['ok' => true, 'data' => $items, 'path_exists' => $pathExists]);
    }

    /** Whether `$path` is inside a configured library or work folder, read from the settings alone. */
    private function isInsideLibraries(string $path): bool
    {
        $libraryPathsResult = $this->libraryRepository->listPathStrings(null, includeWorkFolders: true)->log($this->resultHandler, __METHOD__);

        return $libraryPathsResult->isSuccess() && PathGuard::isAllowed($path, $libraryPathsResult->getValue());
    }

    public function fileHistory(Request $request): Response
    {
        $mediaFileId = max($request->getIntRoute('id', 0), 0);
        if ($mediaFileId < 1) {
            return Response::html($this->mediaHistoryPresenter->renderHistoryError('Invalid media file ID.'), 400);
        }

        $result = $this->mediaTableService->fetchFileHistory($mediaFileId)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return Response::html($this->mediaHistoryPresenter->renderHistoryError(ReaderMessage::of($result)), self::failureStatus($result));
        }

        $payload = $result->getValue();
        /** @var array<string, mixed> $payload */
        /** @phpstan-var array{files: array<int, array{id: int, deleted_at: string|null, filename: string, file_extension: string, file_size: int, file_mtime: string, created_at: string, deleted_reason: string|null}>, task_rows: array<int, array{media_file_id: int, task_key: string, task_job_id: int, result_status: string, created_at: string, task_file_history_id: int, task_job_status: string}>, selected_media_file_id: int, scope_path: string, media_item_id: int} $payload */
        $html = $this->viewRenderer->render('partials/history-file-table.php', $this->mediaHistoryPresenter->buildFileHistoryViewModel($payload));

        return Response::html($html);
    }

    public function fileHistoryJson(Request $request): Response
    {
        $mediaFileId = max($request->getIntRoute('id', 0), 0);
        if ($mediaFileId < 1) {
            $this->logger->notice('fileHistoryJson invalid media file ID', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Invalid media file ID.'], 400);
        }

        $result = $this->mediaTableService->fetchFileHistory($mediaFileId)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->notice(__METHOD__ . ' Service call failed error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], self::failureStatus($result));
        }

        return Response::json(['ok' => true, 'data' => $result->getValue()]);
    }

    public function fileHistoryTasks(Request $request): Response
    {
        $mediaFileId = max($request->getIntRoute('id', 0), 0);
        $targetMediaFileId = max($request->getIntQuery('media_file_id', 0), 0);
        if ($mediaFileId < 1 || $targetMediaFileId < 1) {
            return Response::html($this->mediaHistoryPresenter->renderHistoryTaskRow($targetMediaFileId, [], false, 'Invalid history row.'), 400);
        }

        $result = $this->mediaTableService->fetchFileHistory($mediaFileId)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return Response::html($this->mediaHistoryPresenter->renderHistoryTaskRow($targetMediaFileId, [], false, ReaderMessage::of($result)), self::failureStatus($result));
        }

        $payload = $result->getValue();
        /** @var array<string, mixed> $payload */
        // Map raw task rows through the presenter so the template receives
        // task_label / status_class (not the raw DB shape, which lacks them and
        // makes the view fall back to the literal "Unknown task").
        $taskRows = [];
        foreach ((array) ($payload['task_rows'] ?? []) as $row) {
            if (!is_array($row) || Cast::toInt($row['media_file_id'] ?? 0) !== $targetMediaFileId) {
                continue;
            }
            /** @var array{task_key: string, task_job_id: int, result_status: string, created_at: string, task_file_history_id: int, media_file_id: int, task_job_status: string} $row */
            $taskRows[] = $this->mediaHistoryPresenter->buildHistoryTaskViewModel($row);
        }

        return Response::html($this->mediaHistoryPresenter->renderHistoryTaskRow($targetMediaFileId, $taskRows, false));
    }

    public function folderHistory(Request $request): Response
    {
        $path = PathNormalizer::normalize(rawurldecode($request->getStringQuery('path', '')));
        if ($path === '') {
            return Response::html($this->mediaHistoryPresenter->renderHistoryError('Folder path is required.'), 400);
        }

        // If the path is a file, strip the filename and navigate to the parent dir. A share
        // is asked from a child, so a silent one leaves the path as given. A path outside
        // every library is never asked about, so a request cannot make the server reach it.
        if ($this->isInsideLibraries($path) && $this->rootGuard->fileExists($path) === true) {
            $path = dirname($path);
        }

        $libraryPathsResult = $this->libraryRepository->listPathStrings(null, includeWorkFolders: true)->log($this->resultHandler, __METHOD__);
        $libraryPaths = $libraryPathsResult->isSuccess() ? $libraryPathsResult->getValue() : [];
        if (!PathGuard::isAllowed($path, $libraryPaths)) {
            return Response::html($this->mediaHistoryPresenter->renderHistoryError('Path is outside any configured library.'), 403);
        }

        $granularity = strtolower(trim($request->getStringQuery('granularity', 'week')));
        $basis = FolderGrowthBasis::fromQuery($request->getStringQuery('basis', ''));
        $result = $this->mediaTableService->fetchFolderGrowth($path, $granularity, $basis)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return Response::html($this->mediaHistoryPresenter->renderHistoryError(ReaderMessage::of($result)), self::failureStatus($result));
        }

        $payload = $result->getValue();
        /** @var array<string, mixed> $payload */
        /** @phpstan-var array{granularity: string, basis: string, buckets: array<int, array{total_size_bytes: int, file_count: int, start_at_ts: int, end_at_ts: int, label?: string}>} $payload */
        $titleNoun = $this->libraryRegistry->getMediaKindForPath($path) === MediaKind::Music ? GrowthMeasures::ALBUMS : GrowthMeasures::TITLES;
        $viewModel = $this->mediaHistoryPresenter->buildFolderHistoryViewModel($payload, $path, $granularity, $titleNoun, $this->hasEvents($path));
        $html = $this->viewRenderer->render('partials/history-folder-chart.php', $viewModel);

        return Response::html($html);
    }

    /** Whether a folder is a title's or a season's. A failed read leaves the Events tab out. */
    private function hasEvents(string $path): bool
    {
        $scope = $this->folderEventsRepository->scopeOf($path)->log($this->resultHandler, __METHOD__);

        return $scope->isSuccess() && $scope->getValue() !== null;
    }

    public function folderHistoryJson(Request $request): Response
    {
        $path = PathNormalizer::normalize(rawurldecode($request->getStringQuery('path', '')));
        if ($path === '') {
            $this->logger->notice('folderHistoryJson folder path is required', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Folder path is required.'], 400);
        }

        // If the path is a file, strip the filename and navigate to the parent dir. A share
        // is asked from a child, so a silent one leaves the path as given. A path outside
        // every library is never asked about, so a request cannot make the server reach it.
        if ($this->isInsideLibraries($path) && $this->rootGuard->fileExists($path) === true) {
            $path = dirname($path);
        }

        $libraryPathsResult = $this->libraryRepository->listPathStrings(null, includeWorkFolders: true)->log($this->resultHandler, __METHOD__);
        $libraryPaths = $libraryPathsResult->isSuccess() ? $libraryPathsResult->getValue() : [];
        if (!PathGuard::isAllowed($path, $libraryPaths)) {
            return Response::json(['ok' => false, 'error' => 'Path is outside any configured library.'], 403);
        }

        $granularity = strtolower(trim($request->getStringQuery('granularity', 'week')));
        $basis = FolderGrowthBasis::fromQuery($request->getStringQuery('basis', ''));
        $result = $this->mediaTableService->fetchFolderGrowth($path, $granularity, $basis)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->notice(__METHOD__ . ' Service call failed error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], self::failureStatus($result));
        }

        return Response::json(['ok' => true, 'data' => $result->getValue()]);
    }

    /**
     * The images behind the band under the user's setting, which the browser tries in order.
     *
     * @param array<string, mixed> $detail
     */
    private function backdrop(array $detail): TitleBackdrop
    {
        return TitleBackdrop::fromDetail($detail, $this->readStringSetting('ui.show_banner_in_detail'));
    }

    /**
     * The File and Tracks panes' rows, from the file's stored MediaInfo.
     *
     * A file with no MediaInfo yet, or one whose read fails, still gets its size and dates.
     *
     * @param array<string, mixed> $detail
     */
    private function filePanels(int $mediaFileId, array $detail): MediaDetailFilePanels
    {
        $recordResult = $this->mediaInfoRepository->findRecordByMediaFileId($mediaFileId)->log($this->resultHandler, __METHOD__);
        $record = $recordResult->isSuccess() ? $recordResult->getValue() : null;

        return MediaDetailFilePanels::fromRecord(
            $record instanceof MediaInfoRecord ? $record : null,
            Cast::toString($detail['filename'] ?? ''),
            Cast::toInt($detail['file_size'] ?? 0),
            Cast::toInt($detail['file_mtime'] ?? 0),
            Cast::toInt($detail['added_at'] ?? 0),
            $this->byteFormatter,
            $this->languageUtils,
        );
    }

    /**
     * @param array<string, mixed> $detail
     * @return array<string, array<string, list<string>>>
     */
    private function detailTextLists(array $detail): array
    {
        $result = MediaDetailTextLists::fromDetail($detail)->log($this->resultHandler, __METHOD__);
        return $result->isSuccess() ? $result->getValue() : [];
    }

    private function detailErrorResponse(Request $request, string $message, int $status = 404): Response
    {
        $this->logger->log($status >= 500 ? LogLevel::Warning : LogLevel::Notice, 'detailErrorResponse ' . $message, LogCategory::forClass(self::class));
        if ($request->wantsJson()) {
            return Response::json(['ok' => false, 'error' => $message], $status);
        }

        return Response::html(self::errorLine($message), $status);
    }

    private function readBoolSetting(string $key, ?bool $default = null): bool
    {
        $fallback = $default ?? SettingsRegistry::defaultBool($key);
        $result = $this->appSettingsRepository->getByKey($key);
        if ($result->isFailure() || $result->getValue() === []) {
            return $fallback;
        }
        $value = $result->getValue()['value'] ?? null;
        if ($value === null) {
            return $fallback;
        }
        $raw = strtolower(trim(Cast::toString($value)));
        return in_array($raw, ['1', 'true', 'yes', 'on'], true);
    }

    private function readStringSetting(string $key, ?string $default = null): string
    {
        $fallback = $default ?? SettingsRegistry::defaultFor($key);
        $result = $this->appSettingsRepository->getByKey($key);
        if ($result->isFailure() || $result->getValue() === []) {
            return $fallback;
        }
        $value = $result->getValue()['value'] ?? null;
        if ($value === null || $value === '') {
            return $fallback;
        }
        return trim(Cast::toString($value));
    }

    /**
     * The title tag lane, rendered with the panel so its chips arrive with the header. The
     * title is the file's own in a file view and the panel's in a title view, as the view
     * decides it, and a detail with no title has no lane.
     *
     * @param array<string, mixed> $detail
     */
    private function titleTagLaneHtml(array $detail): string
    {
        $mediaTitleId = self::mediaTitleId($detail);

        return $mediaTitleId > 0 ? $this->titleTagStrip->laneHtml($mediaTitleId, self::isFileView($detail)) : '';
    }

    /**
     * The connections the title actions menu offers Edit Title for. A failed read offers none,
     * and the panel still renders.
     *
     * @param array<string, mixed> $detail
     * @return list<array{connection_id: int, name: string, type: string}>
     */
    private function titleEditConnections(array $detail): array
    {
        return $this->editConnections(self::mediaTitleId($detail));
    }

    /**
     * Whether a media server with episode orders holds the title as a series.
     *
     * @param array<string, mixed> $detail
     */
    private function hasEpisodeOrders(array $detail): bool
    {
        $titleId = self::mediaTitleId($detail);

        return $titleId > 0 && $this->orderPreview->titlesWithOrders([$titleId]) !== [];
    }

    /**
     * The connections that can edit one title. A failed read offers none.
     *
     * @return list<array{connection_id: int, name: string, type: string}>
     */
    private function editConnections(int $mediaTitleId): array
    {
        if ($mediaTitleId < 1) {
            return [];
        }
        $connections = $this->titleEdits->connections($mediaTitleId)->log($this->resultHandler, __METHOD__);

        return $connections->isSuccess()
            ? array_map(static fn(MediaManagerTitleEditConnection $connection): array => $connection->toArray(), $connections->getValue())
            : [];
    }

    /**
     * How many files the title's folder holds and how many volumes they fall in, which the
     * title commands' heading and Select All row name. A failed read counts none, and the
     * menu still opens.
     *
     * @param array<string, mixed> $detail
     * @return array{files: int, volumes: int}
     */
    private function titleFolderCounts(array $detail): array
    {
        $titleId = self::mediaTitleId($detail);
        $titlePath = trim(Cast::toString($detail['title_path'] ?? ''));
        if ($titleId < 1 || $titlePath === '') {
            return ['files' => 0, 'volumes' => 0];
        }
        $counts = $this->titleCommands->folderCounts($titleId, $titlePath)->log($this->resultHandler, __METHOD__);

        return $counts->isSuccess() ? $counts->getValue() : ['files' => 0, 'volumes' => 0];
    }

    /**
     * The folders between the library path's root and the title's folder, such as `Movies` in
     * `Videos/Movies/Dune`, which the band's location names after the library. A title at the
     * library's first level, or one no library path holds, has none.
     *
     * @param array<string, mixed> $detail
     * @return list<string>
     */
    private function libraryFolders(array $detail): array
    {
        $titlePath = rtrim(trim(Cast::toString($detail['title_path'] ?? '')), '/');
        $root = $titlePath !== '' ? rtrim($this->libraryRegistry->findLibraryPathForPath($titlePath)->path ?? '', '/') : '';
        if ($root === '' || !str_starts_with($titlePath, $root . '/')) {
            return [];
        }
        $folders = explode('/', substr($titlePath, strlen($root) + 1));
        array_pop($folders);

        return array_values(array_filter($folders, static fn(string $folder): bool => $folder !== ''));
    }

    /**
     * What the folder the panel stands for holds, when it shows a title rather than a file. The
     * folder is the one the table selected or is inside, or the title's own when the one asked
     * for is not under the title. A failed read leaves the summary out, and the panel still
     * renders.
     *
     * @param array<string, mixed> $detail
     */
    private function folderSummary(int $titleId, array $detail, string $requested): ?MediaFolderSummary
    {
        $titlePath = rtrim(Cast::toString($detail['title_path'] ?? ''), '/');
        $folder = rtrim(trim($requested), '/');
        if ($folder === '' || ($folder !== $titlePath && !str_starts_with($folder, $titlePath . '/'))) {
            $folder = $titlePath;
        }
        if ($folder === '') {
            return null;
        }
        $files = $this->comparisonRepository->listTitleFiles($titleId, 0, $folder)->log($this->resultHandler, __METHOD__);
        if ($files->isFailure()) {
            return null;
        }
        $summary = MediaFolderSummary::fromFiles($folder, $files->getValue());
        // The Files tab counts every file the Files pane lists, its subtitles and artwork too.
        $allFiles = $this->comparisonRepository->listFolderFiles($titleId, 0, $folder)->log($this->resultHandler, __METHOD__);
        if ($allFiles->isSuccess()) {
            $summary = $summary->withAllFileCount(count($allFiles->getValue()));
        }
        if ($summary->volume === null || $folder === $titlePath) {
            return $summary;
        }
        $text = $this->comparisonRepository->volumeText($titleId, $summary->volume)->log($this->resultHandler, __METHOD__);

        return $text->isSuccess() ? $summary->withVolumeText($text->getValue()['name'], $text->getValue()['summary']) : $summary;
    }

    /** @param array<string, mixed> $detail */
    private static function isFileView(array $detail): bool
    {
        $filePath = trim(Cast::toString($detail['file_path'] ?? ''));

        return $filePath !== '' && $filePath !== '-';
    }

    /** @param array<string, mixed> $detail */
    private function metadataChoices(array $detail): ?MetadataChoicesPanel
    {
        return $this->metadataChoicePanels->for(self::mediaTitleId($detail), MediaKind::fromTitleKind(Cast::toString($detail['kind'] ?? '')));
    }

    /** What the NFO files of an album's artists say, or nothing for any other title and for a failed read. */
    private function albumArtists(int $titleId, string $titleKind): AlbumArtistTexts
    {
        if ($titleId < 1 || MediaKind::fromTitleKind($titleKind) !== MediaKind::Music) {
            return new AlbumArtistTexts();
        }
        $texts = $this->albumArtistTexts->ofTitle($titleId)->log($this->resultHandler, __METHOD__);

        return $texts->isSuccess() ? $texts->getValue() : new AlbumArtistTexts();
    }

    /**
     * The panel's title, which a file view names by `media_title_id` and a title view by `id`.
     *
     * @param array<string, mixed> $detail
     */
    private static function mediaTitleId(array $detail): int
    {
        return Cast::toInt($detail[self::isFileView($detail) ? 'media_title_id' : 'id'] ?? 0);
    }

    /**
     * The error line a lazy title panel shows, 404 for a title that is gone and 500 for a
     * failed read. A read's own message stays in the log, because it can quote SQL.
     */
    private static function panelFailure(bool $notFound, string $subject): Response
    {
        return $notFound
            ? Response::html(self::errorLine('This title is no longer in the library.'), 404)
            : Response::html(self::errorLine($subject . ' could not be loaded.'), 500);
    }

    /**
     * The HTTP status for a failed read: 404 for a missing item, 400 for a bad request and
     * 500 for anything else, such as a database failure.
     *
     * @param Result<mixed> $result
     */
    private static function failureStatus(Result $result): int
    {
        return match (true) {
            $result->isFileNotFoundFailure() => 404,
            $result->isInvalidArgumentFailure() => 400,
            default => 500,
        };
    }

    /** What a panel shows when it cannot load: the empty state's error line. */
    private static function errorLine(string $message): string
    {
        return EmptyState::line($message, Icon::ErrorAlert, error: true, attributes: ['role' => 'alert']);
    }
}
