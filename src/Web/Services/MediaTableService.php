<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Config\Model\MetadataSource;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\MessageAudience;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathGuard;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\StageTimer;
use App\Core\Utils\StoredJsonProblem;
use App\Library\Libraries\LibraryRepository;
use App\Library\Models\ArtworkKind;
use App\Library\Paths\TitlePathResolver;
use App\MediaInfo\Display\MediaInfoDisplayLabels;
use App\MediaServer\MediaServerService;
use App\MediaTable\Fields\FieldValueNames;
use App\MediaTable\Fields\MediaTableMetadata;
use App\MediaTable\Presets\AdditionalFiles;
use App\MetadataProvider\MetadataProviderDeclines;
use App\MetadataProvider\MetadataProviderGoneMatches;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\MetadataProviderAnchor;
use App\MetadataProvider\Models\MetadataProviderMatchKind;
use App\MetadataProvider\NfoIds\NfoIdSources;
use App\MetadataProvider\Support\MetadataProviderColumnGroups;
use App\MetadataProvider\Support\MetadataProviderTitlePage;
use App\Tasks\Execution\TaskCatalogRepository;
use App\Web\Config\DetailPanelLink;
use App\Web\Config\GeneralSearchTypeCatalog;
use App\Web\Http\Request;
use App\Web\Models\GeneralSearchResult;
use App\Web\Models\MediaQueryState;
use App\Web\Models\MediaTableRow;
use App\Web\Presenters\DeclinedIdLinks;
use App\Web\Presenters\GeneralSearchResultPresenter;
use App\Web\Presenters\ProviderSourceFacts;
use App\Web\Query\MediaTableOrdering;
use App\Web\Query\WaitingMediaInfo;
use App\Web\Repositories\DistinctFilterValueRepository;
use App\Web\Repositories\FieldPopulationRepository;
use App\Web\Repositories\FileHistoryRepository;
use App\Web\Repositories\FolderGrowthBasis;
use App\Web\Repositories\FolderGrowthRepository;
use App\Web\Repositories\GeneralSearchRepository;
use App\Web\Repositories\MediaDetailRepository;
use App\Web\Repositories\MediaManagerLookupRepository;
use App\Web\Repositories\MediaSelectionTotals;
use App\Web\Repositories\MediaTableRepository;
use App\Web\Repositories\WaitingMediaInfoRepository;

class MediaTableService
{
    /**
     * Safety cap for fetchAllDescendants and fetchDirectChildren. It stops one query
     * materializing hundreds of thousands of rows when the user navigates into a deep
     * directory tree.
     */
    private const int DESCENDANTS_CAP = 2_000;

    /** What the filter's notice says a media manager that cannot be used costs it, up to the files it names. */
    private const string FILTER_MISSES_MANAGERS = 'The filter\'s conditions on the media manager columns match none of';

    /** What the styles' notice says a media manager that cannot be used costs them, up to the files it names. */
    private const string STYLES_MISS_MANAGERS = 'The styles on the media manager columns mark none of';

    public function __construct(
        private readonly LoggerInterface            $logger,
        private readonly ResultHandler              $resultHandler,
        private readonly MediaTableRepository       $mediaTableRepository,
        private readonly MediaDetailRepository      $mediaDetailRepository,
        private readonly FileHistoryRepository      $fileHistoryRepository,
        private readonly FolderGrowthRepository     $folderGrowthRepository,
        private readonly DistinctFilterValueRepository $distinctFilterValueRepository,
        private readonly LibraryRepository          $libraryRepository,
        private readonly TaskCatalogRepository      $taskCatalogRepository,
        private readonly MediaManagerLookupRepository    $mediaManagerLookupRepository,
        private readonly TitlePathResolver          $titlePathResolver,
        private readonly MediaFilterRuleResolver    $mediaFilterRuleResolver,
        private readonly MediaRowEnricher           $mediaRowEnricher,
        private readonly MediaTableContextResolver  $mediaTableContextResolver,
        private readonly FilterVocabularyProvider   $filterVocabularyProvider,
        private readonly FieldPopulationRepository  $fieldPopulationRepository,
        private readonly GeneralSearchRepository     $generalSearchRepository,
        private readonly StyleEvaluatorFactory $styleEvaluatorFactory,
        private readonly Config                      $config,
        private readonly UnreachableRootGuard $rootGuard,
        private readonly TitleArtworkUrls $titleArtworkUrls,
        private readonly ConnectionRegistry $connectionRegistry,
        private readonly NfoIdSources $nfoIdSources,
        private readonly FolderValues $folderValues,
        private readonly TitleCards $titleCards,
        private readonly MetadataProviderGoneMatches $goneMatches,
        private readonly MetadataProviderDeclines $declines,
        private readonly ?NfoTitleSource $nfoTitleSource = null,
        private readonly ?WaitingMediaInfoRepository $waitingMediaInfo = null,
    ) {}

    /**
     * Returns the shared condition builder vocabulary on demand.
     *
     * @return array<int, array<string, mixed>>
     */
    public function conditionCatalog(): array
    {
        return $this->filterVocabularyProvider->catalog();
    }

    /**
     * Returns the full column builder vocabulary on demand.
     *
     * @return array{metadata: list<array<string, mixed>>, groups: array<int, array<string, mixed>>}
     */
    public function columnCatalog(): array
    {
        return ['metadata' => $this->filterVocabularyProvider->columns(), 'groups' => $this->filterVocabularyProvider->columnGroups()];
    }

    /**
     * Per-column population for one group, for the lazy client fetch. This is the one
     * entry point into {@see FieldPopulationRepository} from this service.
     *
     * Nothing on the `/media` render path may call that repository. A `groupPresence()`
     * probe embedded in the payload builders below became a 533 ms full scan on every page
     * load once the V52 media-server unification landed. The hints are decorative and
     * fetched lazily, so keeping them off the render path is the fence, and
     * `MediaTableServiceTest` fails the build if a probe reappears there.
     *
     * The group name is allowlisted inside the repository, and an unknown one is a
     * failure.
     *
     * @return Result<array<string, bool>>
     */
    public function fetchGroupFieldPopulation(string $group): Result
    {
        return $this->fieldPopulationRepository->groupFieldPopulation($group)->log($this->resultHandler, __METHOD__);
    }

    /**
     * @return Result<mixed>
     */
    public function fetchRows(MediaQueryState $state): Result
    {
        $timer = new StageTimer();
        $state->showsTitles = $this->titleCards->showsTitles($state);

        $tableResult = $this->resolveTable($state, $timer);
        if ($tableResult->isFailure()) {
            return $tableResult;
        }
        [
            'context' => $context,
            'libraries' => $libraries,
            'keys' => $visibleColumnKeys,
            'configs' => $visibleColumnConfigs,
            'filter_notice' => $filterNotice,
        ] = $tableResult->getValue();

        $state->waitingSortSql = $this->waitingSortSql($state);
        $waitingNotice = $this->waitingNotice($state);

        if ($this->titleCards->sortIsPending($state) || $this->folderValues->sortIsPending($state)) {
            return Result::successWithArray(['sort_pending' => true], 'The table waits for its sort.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $titles = null;
        if ($state->showsTitles) {
            $titlesResult = $timer->measure('titles_fetch', fn() => $this->titleCards->page($state));
            if ($titlesResult->isFailure()) {
                return Result::runtimeFailure(ReaderMessage::of($titlesResult))->withCause($titlesResult);
            }
            $titles = $titlesResult->getValue();
            $visibleColumnKeys = [];
            $visibleColumnConfigs = [];
        }
        $rowsResult = $titles !== null
            ? Result::successWithArray(['rows' => [], 'total_rows' => $titles['page']->totalTitles, 'total_files' => $titles['page']->totalMatches, 'total_matches' => null])
            : $timer->measure('table_fetch', fn(): Result => $this->mediaTableRepository->fetchRows($state, $visibleColumnKeys)->log($this->resultHandler, __METHOD__));
        if ($rowsResult->isFailure()) {
            return Result::runtimeFailure(ReaderMessage::of($rowsResult))->withCause($rowsResult);
        }

        $tableData = $rowsResult->getValue();
        /** @var array{rows: list<MediaTableRow>, total_rows: int, total_files: int, total_matches: int|null, folder_plan?: list<array{kind: string, group_label?: string, file_count?: int, count?: int, match_count?: int}>, counted?: bool} $tableData */
        $rows = $tableData['rows'] ?? [];
        $totalRows = $tableData['total_rows'] ?? 0;
        // A folder view interleaves a header per folder, which total_rows counts and the footer does not.
        $totalFiles = $tableData['total_files'] ?? $totalRows;
        // The number of matches among the files shown, set only while Additional files shows more.
        $totalMatches = $tableData['total_matches'] ?? null;
        $returnedFiles = count($rows);
        $folderPlan = $tableData['folder_plan'] ?? null;
        // A Posters view counts the files without a title apart, and those are matches in the libraries chosen.
        $allLibraryMatches = ($tableData['counted'] ?? true) && $totalFiles === 0 && ($titles === null || $titles['page']->untitledFiles === 0)
            ? $timer->measure('all_library_matches', fn(): ?int => $this->allLibraryMatches($state, $libraries))
            : null;

        [$mediaManagerTagMaps, $servarrCfMaps] = $timer->measure('servarr_maps', $this->mediaManagerMaps(...));
        $rows = $this->enrichRows($rows, $visibleColumnKeys, self::styleEvaluatorFrom($context), $mediaManagerTagMaps, $servarrCfMaps, $state, $timer);
        $rows = $timer->measure('waiting_values', fn(): array => $this->markWaitingValues($rows, $visibleColumnKeys));

        $rowArrays = $timer->measure('assemble', function () use ($rows, $folderPlan, $titles): array {
            if ($titles !== null) {
                return array_map(static fn(array $row): array => ['__row_type' => 'title', ...$row], $titles['rows']);
            }
            $rowArrays = array_map(static fn(MediaTableRow $r): array => $r->toArray(), $rows);
            return $folderPlan === null ? $rowArrays : $this->interleaveFolderPlan($rowArrays, $folderPlan);
        });

        // Every table load builds the table vocabulary and lookup data below, so the payload stage
        // times them.
        $timer->start('payload');
        $payload = [
            'rows'                      => $rowArrays,
            'meta'                      => [
                'page'          => $state->page,
                'per_page'      => $state->perPage,
                'total_rows'    => $totalRows,
                'total_files'   => $totalFiles,
                // False while a Folder view page lists its folders before the view is counted,
                // see MediaQueryState::$countsAfterPage.
                'counted'       => $tableData['counted'] ?? true,
                'returned_rows' => count($rowArrays),
                'returned_files' => $returnedFiles,
                'total_matches' => $totalMatches,
                'filter_narrows' => $state->filterNarrows(),
                'lists_removed_files' => $state->listsRemovedFiles(),
                'total_pages'   => $state->perPage === null ? 1 : max((int) ceil($totalRows / max($state->perPage, 1)), 1),
                'mode'          => $state->mode,
                'shows_titles'  => $titles !== null,
                'untitled_files' => $titles === null ? 0 : $titles['page']->untitledFiles,
                'albums_only'   => $titles !== null && $titles['page']->albumsOnly,
                // How many files the filters match in every library, set only for an empty table
                // the Libraries menu narrows, which the empty table's overlay names.
                'all_library_matches' => $allLibraryMatches,
            ],
            'state'                     => [
                'q'                  => $state->q,
                'type'               => $state->type,
                'sort'               => $state->sort,
                'dir'                => $state->dir,
                'view'               => $state->viewName(),
                'posters_sort'        => $state->postersSort,
                'posters_dir'         => $state->postersDirection,
                'folder_sort'        => $state->folderSort,
                'folder_dir'         => $state->folderDirection,
                'path'               => $state->path,
                'library_ids'        => implode(',', $state->activeLibraryIds),
                'filter_preset_id'   => $context['resolved_filter_preset_id'] ?? MediaTableMetadata::SHOW_ALL_FILTER_PRESET_ID,
                'column_preset_id'   => $context['resolved_column_preset_id'] ?? MediaTableMetadata::SIMPLE_COLUMN_PRESET_ID,
                'table_column_preset_id' => $state->columnPresetId ?? '',
                'posters_column_preset_id' => $state->postersColumnPresetId ?? '',
                'column_draft'       => $context['column_draft'] ?? '',
                'style_preset_ids'   => implode(',', $state->activeStylePresetIds),
                'task_result_job_id' => $state->taskResultJobId,
                'work_folder_id'     => $state->workFolderId,
                'temp_filters'       => $state->tempFiltersRaw,
                'additional_files'   => $state->additionalFiles->value,
                'show_comparison_columns' => $state->showComparisonColumns ? '1' : '',
                'hide_task_context' => $state->showTaskContextColumns ? '' : '1',
            ],
            'libraries'                 => $libraries,
            'filter_presets'            => $context['filter_presets'] ?? [],
            'column_presets'            => $context['column_presets'] ?? [],
            'style_presets'             => $context['style_presets'] ?? [],
            'active_style_preset_ids'   => $context['active_style_preset_ids'] ?? [],
            'style_evaluator'           => $context['style_evaluator'] ?? $this->styleEvaluatorFactory->create([]),
            'column_metadata'           => $this->filterVocabularyProvider->columns(),
            'column_sort_keys'          => $this->filterVocabularyProvider->columnSortKeys(),
            'filter_metadata'           => $this->filterVocabularyProvider->filterFields(),
            'condition_labels'          => $this->filterVocabularyProvider->conditionLabels(),
            'filter_lookup_data'        => $this->filterVocabularyProvider->lookupData($libraries, $mediaManagerTagMaps, $servarrCfMaps),
            'task_result_context'       => $context['task_result_context'] ?? null,
            'visible_column_keys'       => $visibleColumnKeys,
            'visible_column_configs'    => $visibleColumnConfigs,
            'posters_column_configs'     => $context['posters_column_configs'] ?? [],
            'defer_initial_table_fetch' => false,
            'work_folder_name'          => $this->workFolderName($state),
            ...self::notices($filterNotice, self::styleNotice(self::styleEvaluatorFrom($context), $visibleColumnKeys)),
            'column_notice'             => Cast::toString($context['column_preset_notice'] ?? ''),
            'waiting_notice'            => $waitingNotice,
        ];
        $timer->stop();

        $this->logger->verbose('Payload prepared rows=' . count($rows) . ' total=' . $totalRows . ' columns=' . count($visibleColumnKeys), LogCategory::forClass(self::class));
        $this->logger->debug('fetchRows breakdown ' . $timer->formatBreakdown(), LogCategory::forClass(self::class));

        /** @var array<string, mixed> $payload */
        return Result::successWithArray($payload, NameMark::fromStars('*Media Table* payload prepared.'), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * How many files the request's filters match in every library, or null when the count would
     * say nothing: the Libraries menu names every library, no filter preset or filter is on, the
     * table shows a work folder or a run's results, or the count failed. Only a table that shows
     * no row asks, so a page with rows costs nothing more.
     *
     * @param array<int, array<string, mixed>> $libraries every library the Libraries menu offers
     */
    private function allLibraryMatches(MediaQueryState $state, array $libraries): ?int
    {
        $offered = array_map(static fn(array $library): int => Cast::toInt($library['id'] ?? 0), $libraries);
        $narrowed = $state->activeLibraryIds !== [] && array_diff($offered, $state->activeLibraryIds) !== [];
        if (!$narrowed || $state->filterRules === [] || $state->workFolderId !== null || $state->taskResultJobId !== null) {
            return null;
        }
        $count = $this->mediaTableRepository->countInAllLibraries($state)->log($this->resultHandler, __METHOD__);

        return $count->isSuccess() ? $count->getValue() : null;
    }

    /**
     * Reads the values of the slow sort the request's table waits for, see
     * {@see \App\Web\Query\PreparedSortFiles::prepare()}.
     *
     * @return Result<string>
     */
    public function prepareSort(MediaQueryState $state, string $ticket): Result
    {
        $state->showsTitles = $this->titleCards->showsTitles($state);
        $tableResult = $this->resolveTable($state, new StageTimer());
        if ($tableResult->isFailure()) {
            return $tableResult;
        }

        return $state->showsTitles ? $this->titleCards->prepareSort($state->postersSort, $ticket) : $this->folderValues->prepareSort($state, $ticket);
    }

    /** Ends a sort the page no longer waits for. */
    public function endSort(string $ticket): void
    {
        $this->folderValues->endSort($ticket);
    }

    /**
     * The values the request's folders have of the visible columns, as the rows of one file of each,
     * which {@see \App\Web\Presenters\MediaGridRows::folderCells()} draws with the request's styles.
     *
     * A style that reads a file beyond the value, by an Only When group or a date's group, marks a
     * folder's value only when it marks every file the value stands for, see
     * {@see StyleEvaluator::valuesStandFor()}.
     *
     * @param list<string> $folders
     * @return Result<array{payload: array<string, mixed>, shown: array<string, array{file: int, columns: list<string>, values: array<string, int|float|string>}>}>
     */
    public function fetchFolderValues(MediaQueryState $state, array $folders): Result
    {
        $tableResult = $this->resolveTable($state, new StageTimer());
        if ($tableResult->isFailure()) {
            return $tableResult;
        }
        ['context' => $context, 'keys' => $keys] = $tableResult->getValue();
        $shown = $this->folderValues->of($state, $folders, $keys);
        if ($shown->isFailure()) {
            return $shown;
        }
        $valueFiles = [];
        if ((self::styleEvaluatorFrom($context)?->whenGroupsFor($keys) ?? []) !== []) {
            $read = $this->folderValues->valueFiles($state, $shown->getValue());
            if ($read->isFailure()) {
                return $read;
            }
            $valueFiles = $read->getValue();
        }
        $state->folderSort = '';
        $state->onlyFileIds = array_values(array_unique(array_column($shown->getValue(), 'file')));
        $rows = $this->fetchRows($state);
        if ($rows->isFailure()) {
            return $rows;
        }
        /** @var array<string, mixed> $payload */
        $payload = $rows->getValue();
        $evaluator = $payload['style_evaluator'] ?? null;
        if ($valueFiles !== [] && $evaluator instanceof StyleEvaluator) {
            $files = array_merge(...array_merge(...array_map(array_values(...), array_values($valueFiles))));
            $this->mediaRowEnricher->resolveStyleMatchesOf($files, $keys, $evaluator);
            $evaluator->valuesStandFor($valueFiles);
        }

        return Result::successWithArray(['payload' => $payload, 'shown' => $shown->getValue()], '', LogLevel::Debug);
    }

    /**
     * The request's table: its preset context, its libraries, and its visible columns, with the
     * filter rules resolved onto `$state`.
     *
     * @return Result<array{context: array<string, mixed>, libraries: array<int, array<string, mixed>>, keys: list<string>, configs: list<array<mixed>>, filter_notice: string}>
     */
    private function resolveTable(MediaQueryState $state, StageTimer $timer): Result
    {
        $contextResult = $timer->measure('context', fn(): Result => $this->mediaTableContextResolver->resolveTableContext($state, __METHOD__));
        if ($contextResult->isFailure()) {
            return Result::runtimeFailure(ReaderMessage::of($contextResult))->withCause($contextResult);
        }
        /** @var array{visible_column_keys: string[], visible_column_configs: array<string, mixed>} $context */
        $context = $contextResult->getValue();

        $libraries = $timer->measure('libraries', function (): array {
            $librariesResult = $this->libraryRepository->listLibraries()->log($this->resultHandler, __METHOD__);
            /** @var array<int, array<string, mixed>> $value */
            $value = $librariesResult->isSuccess() ? $librariesResult->getValue() : [];
            return $value;
        });

        $filterRulesResult = $this->applyFilterRules($state, $context, $libraries);
        if ($filterRulesResult->isFailure()) {
            return $filterRulesResult;
        }
        if ($state->showComparisonColumns) {
            $context = $this->mediaTableContextResolver->applyComparisonColumns(
                $context,
                $state->filterRules,
                true,
            );
        }

        $visibleColumnKeys = [];
        $rawVisibleColumnKeys = $context['visible_column_keys'] ?? null;
        if (is_array($rawVisibleColumnKeys)) {
            foreach ($rawVisibleColumnKeys as $key) {
                if (is_string($key) && $key !== '') {
                    $visibleColumnKeys[] = $key;
                }
            }
        }
        $visibleColumnConfigs = [];
        $rawVisibleColumnConfigs = $context['visible_column_configs'] ?? null;
        if (is_array($rawVisibleColumnConfigs)) {
            foreach ($rawVisibleColumnConfigs as $config) {
                if (is_array($config)) {
                    $visibleColumnConfigs[] = $config;
                }
            }
        }
        return Result::successWithArray([
            'context' => $context,
            'libraries' => $libraries,
            'keys' => $visibleColumnKeys,
            'configs' => $visibleColumnConfigs,
            'filter_notice' => $filterRulesResult->getValue(),
        ]);
    }

    /**
     * The media managers' tag and custom format names. They are loaded once, so the row lookups
     * and the filter lookup data do not each reload them, and they are keyed by service and then
     * by remote id, because ids collide across radarr and sonarr.
     *
     * @return array{0: array<string, array<int, string>>, 1: array<string, array<int, string>>}
     */
    private function mediaManagerMaps(): array
    {
        $tagResult = $this->mediaManagerLookupRepository->loadTagMapsByType();
        $cfResult = $this->mediaManagerLookupRepository->loadCustomFormatMapsByType();

        return [
            $tagResult->isSuccess() ? $tagResult->getValue() : [],
            $cfResult->isSuccess() ? $cfResult->getValue() : [],
        ];
    }

    /**
     * Fills what the visible columns show beyond the row's own statement: names for remote ids,
     * file lookups, track values, the fields not sent to Plex, style matches, and a results view's
     * recorded values.
     *
     * @param list<MediaTableRow> $rows
     * @param list<string> $visibleColumnKeys
     * @param array<string, array<int, string>> $tagMaps
     * @param array<string, array<int, string>> $customFormatMaps
     * @return list<MediaTableRow>
     */
    private function enrichRows(array $rows, array $visibleColumnKeys, ?StyleEvaluator $styleEvaluator, array $tagMaps, array $customFormatMaps, MediaQueryState $state, StageTimer $timer): array
    {
        $rows = $timer->measure('servarr_lookup', fn(): array => $this->mediaRowEnricher->resolveMediaManagerLookupColumns($rows, $visibleColumnKeys, $tagMaps, $customFormatMaps));
        $rows = $timer->measure('file_lookup', fn(): array => $this->mediaRowEnricher->resolveFileColumnLookups($rows, $visibleColumnKeys));
        $rows = $timer->measure('multi_track', fn(): array => $this->mediaRowEnricher->resolveMultiTrackColumns($rows, $visibleColumnKeys));
        $rows = $timer->measure('plex_not_sent', fn(): array => $this->mediaRowEnricher->resolvePlexNotSentColumns($rows, $visibleColumnKeys));
        $rows = $timer->measure('episode_order', fn(): array => $this->mediaRowEnricher->resolveEpisodeOrderColumn($rows, $visibleColumnKeys));
        $rows = $timer->measure('style_matches', fn(): array => $this->mediaRowEnricher->resolveStyleMatchSets($rows, $visibleColumnKeys, $styleEvaluator));

        // Decorate rows with task result values when viewing a result job.
        if ($state->taskResultJobId !== null && $rows !== []) {
            $this->mediaRowEnricher->decorateRowsWithTaskResults($rows, $state->taskResultJobId, $state->listsRemovedFiles());
        }

        return $rows;
    }

    /**
     * Hands every row of the table to `$onBlock`, `$blockRows` at a time and in the table's
     * order, with the number of files the table held when the read began. The rows are those of
     * one list read at that moment, so none is missed or doubled however the table changes while
     * they are read, and a file that leaves the library during the read still gets its row. The
     * first block is empty when the table is, and the read stops when `$onBlock` answers false.
     *
     * No statement outlasts the list or one block, so the read keeps no snapshot open. The
     * payload holds what {@see \App\Web\Presenters\MediaGridRows} reads of a table's.
     *
     * @param positive-int $blockRows
     * @param \Closure(array<string, mixed>, int): bool $onBlock
     * @return Result<int> The number of listed files whose rows were purged before they were read.
     */
    public function streamRows(MediaQueryState $state, int $blockRows, \Closure $onBlock): Result
    {
        $timer = new StageTimer();
        $tableResult = $this->resolveTable($state, $timer);
        if ($tableResult->isFailure()) {
            return $tableResult;
        }
        ['context' => $context, 'keys' => $visibleColumnKeys, 'configs' => $visibleColumnConfigs] = $tableResult->getValue();
        [$tagMaps, $customFormatMaps] = $this->mediaManagerMaps();
        $evaluator = self::styleEvaluatorFrom($context) ?? $this->styleEvaluatorFactory->create([]);
        $payload = [
            'state'                  => ['q' => $state->q],
            'column_metadata'        => $this->filterVocabularyProvider->columns(),
            'visible_column_keys'    => $visibleColumnKeys,
            'visible_column_configs' => $visibleColumnConfigs,
        ];

        try {
            $listResult = $timer->measure('list', fn(): Result => $this->mediaTableRepository->openRowList($state)->log($this->resultHandler, __METHOD__));
            if ($listResult->isFailure()) {
                return $listResult;
            }
            $total = $listResult->getValue();
            $purged = 0;
            $listed = 0;
            do {
                $idsResult = $this->mediaTableRepository->rowListIds($listed, $blockRows)->log($this->resultHandler, __METHOD__);
                if ($idsResult->isFailure()) {
                    return $idsResult;
                }
                $ids = $idsResult->getValue();
                if ($ids === [] && $listed < $total) {
                    return Result::databaseFailure('The list of rows was lost while it was read.')->withFailureReason(MessageAudience::Reader)->withCategory(LogCategory::forClass(self::class));
                }
                $rowsResult = $timer->measure('rows', fn(): Result => $this->mediaTableRepository->fetchListedRows($state, $ids, $visibleColumnKeys)->log($this->resultHandler, __METHOD__));
                if ($rowsResult->isFailure()) {
                    return $rowsResult;
                }
                $rows = $rowsResult->getValue();
                // The evaluator records each block's matches, so a block gets its own copy.
                $blockEvaluator = clone $evaluator;
                $rows = $this->enrichRows($rows, $visibleColumnKeys, $blockEvaluator, $tagMaps, $customFormatMaps, $state, $timer);
                $listed += count($ids);
                $purged += count($ids) - count($rows);
                $payload['rows'] = array_map(static fn(MediaTableRow $row): array => $row->toArray(), $rows);
                $payload['style_evaluator'] = $blockEvaluator;
                if (!$onBlock($payload, $total)) {
                    break;
                }
            } while ($listed < $total);
        } finally {
            $this->mediaTableRepository->closeRowList();
        }
        $this->logger->debug('streamRows breakdown ' . $timer->formatBreakdown(), LogCategory::forClass(self::class));

        return Result::successWithInt($purged, 'The table was read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The request's style evaluator, or null when the resolved context carries none.
     *
     * It has to be the SAME instance the payload hands to the renderer: the JSON match sets
     * {@see MediaRowEnricher::resolveStyleMatchSets()} records live on it, so a freshly
     * constructed stand-in would render the page with those rules undecided.
     *
     * @param array<string, mixed> $context
     */
    private static function styleEvaluatorFrom(array $context): ?StyleEvaluator
    {
        $evaluator = $context['style_evaluator'] ?? null;

        return $evaluator instanceof StyleEvaluator ? $evaluator : null;
    }

    /**
     * Resolves the context's filter onto `$state`, and returns what the page says of a filter
     * that applies in part: the services its conditions read that have no connection, and each
     * condition that cannot be read. It is empty for any other filter. A filter that cannot be
     * applied is a failure.
     *
     * The tree lists no run's results, so a condition on a recorded value cannot be read there.
     *
     * @param array<string, mixed> $context
     * @param array<int, array<string, mixed>> $libraries
     * @return Result<string>
     */
    private function applyFilterRules(MediaQueryState $state, array $context, array $libraries): Result
    {
        $run = $state->view === 'tree' && $state->q === '' ? null : $state->taskResultColumns;
        $resolved = $this->mediaFilterRuleResolver->resolveFilterRulesWithErrorsFromContext($context, $libraries, $run);
        if ($resolved['errors'] !== []) {
            return Result::invalidArgumentFailure(
                'Filter could not be applied. ' . implode(' ', $resolved['errors']),
                LogLevel::Notice,
            )->withCategory(LogCategory::forClass(self::class));
        }
        $state->filterRules = $resolved['rules'];
        $missing = $resolved['missing'];
        $notices = $missing === [] ? [] : ['Not connected: ' . ListWords::joined($missing) . '. The filter\'s conditions on '
            . (count($missing) === 1 ? 'it' : 'them') . ' match no file.'];
        $notices = [...$notices, ...self::unusableManagersNotice($resolved['unusable_managers'], self::FILTER_MISSES_MANAGERS)];
        foreach ($resolved['missing_details'] as $sentence) {
            $notices[] = $sentence . NameMark::fromStars(', so the filter\'s conditions on its *Details* group match no file.');
        }
        foreach ($resolved['unreadable'] as $clause) {
            $notices[] = 'The filter\'s ' . $clause;
        }

        return Result::successWithString(implode(' ', $notices), 'Filter rules resolved.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * What the page says of the active styles on its columns that mark nothing, because the
     * column's source has no usable connection, worded as the filter's notice is. The column
     * still shows its stored values, so without it the styles look broken. A column the table
     * does not show is not named, because a style preset such as Tabularr Default styles the
     * columns of every service.
     *
     * @param list<string> $columnKeys the columns the table shows
     */
    private static function styleNotice(?StyleEvaluator $evaluator, array $columnKeys): string
    {
        if ($evaluator === null) {
            return '';
        }
        ['missing' => $missing, 'missing_details' => $details] = MediaFilterRuleResolver::missingFrom($evaluator->unconnectedSourcesOn($columnKeys));
        $notices = $missing === [] ? [] : ['Not connected: ' . ListWords::joined($missing) . '. The styles on '
            . (count($missing) === 1 ? 'its' : 'their') . ' columns mark nothing.'];
        $notices = [...$notices, ...self::unusableManagersNotice($evaluator->unusableManagersOn($columnKeys), self::STYLES_MISS_MANAGERS)];
        foreach ($details as $sentence) {
            $notices[] = $sentence . NameMark::fromStars(', so the styles on its *Details* group mark nothing.');
        }

        return implode(' ', $notices);
    }

    /**
     * The test that a file waits for the value the table sorts by, while any file of the library waits
     * for it, so the order puts such files last, or null, which leaves the order as it is.
     */
    private function waitingSortSql(MediaQueryState $state): ?string
    {
        $key = MediaTableOrdering::sortedColumnKey($state->sort);
        if ($key === null || $this->waitingMediaInfo === null) {
            return null;
        }
        [$group, $field] = array_pad(explode('.', $key, 2), 2, '');
        $waitsSql = WaitingMediaInfo::waitsSql($group, $field);
        if ($waitsSql === null) {
            return null;
        }
        $waiting = $this->waitingMediaInfo->anyWaits([$key])->log($this->resultHandler, __METHOD__);

        return $waiting->isSuccess() && $waiting->getValue() === true ? $waitsSql : null;
    }

    /**
     * The line that says how many files the filter leaves out because Tabularr is working out a value
     * of theirs that one of its rules reads, or '' while none waits.
     */
    private function waitingNotice(MediaQueryState $state): string
    {
        if ($this->waitingMediaInfo === null) {
            return '';
        }
        $keys = [];
        foreach ($state->filterRules as $rule) {
            $pairs = [[Cast::toString($rule['source'] ?? ''), Cast::toString($rule['field'] ?? '')]];
            $other = $rule['compare_to'] ?? null;
            if (is_array($other)) {
                $pairs[] = [Cast::toString($other['source'] ?? ''), Cast::toString($other['field'] ?? '')];
            }
            foreach ($pairs as [$group, $field]) {
                if (WaitingMediaInfo::of($group, $field) !== null) {
                    $keys[$group . '.' . $field] = $group . '.' . $field;
                }
            }
        }
        if ($keys === []) {
            return '';
        }
        $waiting = $this->waitingMediaInfo->countWaiting(array_values($keys))->log($this->resultHandler, __METHOD__);
        if ($waiting->isFailure() || $waiting->getValue() === 0) {
            return '';
        }

        return WaitingMediaInfo::filterNotice($waiting->getValue(), array_values($keys));
    }

    /**
     * The rows with the column keys of each row whose value Tabularr is working out again, which the
     * presenter shows faded.
     *
     * @param list<MediaTableRow> $rows
     * @param list<string> $visibleColumnKeys
     * @return list<MediaTableRow>
     */
    private function markWaitingValues(array $rows, array $visibleColumnKeys): array
    {
        $keys = array_values(array_filter($visibleColumnKeys, static function (string $key): bool {
            [$group, $field] = array_pad(explode('.', $key, 2), 2, '');

            return WaitingMediaInfo::of($group, $field) !== null;
        }));
        if ($rows === [] || $keys === [] || $this->waitingMediaInfo === null) {
            return $rows;
        }
        $waiting = $this->waitingMediaInfo->waitingFields(array_map(static fn(MediaTableRow $row): int => $row->id, $rows), $keys)->log($this->resultHandler, __METHOD__);
        if ($waiting->isFailure()) {
            return $rows;
        }
        $byFile = $waiting->getValue();
        foreach ($rows as $row) {
            if (isset($byFile[$row->id])) {
                $row->extra[WaitingMediaInfo::ROW_KEY] = $byFile[$row->id];
            }
        }

        return $rows;
    }

    /**
     * The filter's notice and the styles' notice as the page shows them. When both name the same
     * media managers that cannot be used, the filter's sentence about them says what the styles
     * miss too, so the page names the managers once on one line, and the styles' notice keeps only
     * what else it says, or shows no more.
     *
     * @return array{filter_notice: string, style_notice: string}
     */
    private static function notices(string $filterNotice, string $styleNotice): array
    {
        $sentence = static fn(string $effect): string => '~Not connected: (.+?)\. ' . preg_quote($effect, '~') . ' (?:its|their) files\.~';
        if (preg_match($sentence(self::FILTER_MISSES_MANAGERS), $filterNotice, $filter) === 1
            && preg_match($sentence(self::STYLES_MISS_MANAGERS), $styleNotice, $styles) === 1
            && $filter[1] === $styles[1]
        ) {
            $filterNotice = str_replace($filter[0], substr($filter[0], 0, -1) . ', and the styles on those columns mark none of them.', $filterNotice);
            $styleNotice = trim((string) preg_replace('~\s{2,}~', ' ', str_replace($styles[0], '', $styleNotice)));
        }

        return ['filter_notice' => $filterNotice, 'style_notice' => $styleNotice];
    }

    /**
     * The sentence that names the media managers that cannot be used while another one can, whose
     * files the media manager columns are not read for, or none. `$effect` is the sentence's second
     * half up to the files it names.
     *
     * @param list<string> $managers
     * @return list<string>
     */
    private static function unusableManagersNotice(array $managers, string $effect): array
    {
        return $managers === [] ? [] : ['Not connected: ' . ListWords::joined($managers) . '. ' . $effect . ' '
            . (count($managers) === 1 ? 'its' : 'their') . ' files.'];
    }

    /**
     * Splice folder-header markers into a contiguous slice of file rows.
     *
     * The repository returns a flat window of file rows plus a folder plan describing
     * where folder headers sit within the interleaved window. This emits each header once,
     * at its canonical position, so the client needs no per-page folder dedup.
     *
     * @param array<int, array<string, mixed>> $rowArrays
     * @param list<array{kind: string, group_label?: string, file_count?: int, count?: int, match_count?: int}> $folderPlan
     * @return array<int, array<string, mixed>>
     */
    private function interleaveFolderPlan(array $rowArrays, array $folderPlan): array
    {
        $interleaved = [];
        $fileIndex = 0;
        foreach ($folderPlan as $entry) {
            if (($entry['kind'] ?? '') === 'folder') {
                $interleaved[] = [
                    '__row_type'  => 'folder',
                    'group_label' => $entry['group_label'] ?? '',
                    'file_count'  => $entry['file_count'] ?? 0,
                    'match_count' => $entry['match_count'] ?? null,
                ];
                continue;
            }
            $count = (int) ($entry['count'] ?? 0);
            for ($i = 0; $i < $count; $i++) {
                if (array_key_exists($fileIndex, $rowArrays)) {
                    $interleaved[] = $rowArrays[$fileIndex];
                    $fileIndex++;
                }
            }
        }

        return $interleaved;
    }

    /**
     * The page's context with no rows. `$withFilter` false leaves the filter rules unread, for
     * the page of a filter that is refused.
     *
     * @return Result<mixed>
     */
    public function fetchPageShell(MediaQueryState $state, bool $withFilter = true): Result
    {
        $state->showsTitles = $this->titleCards->showsTitles($state);
        $contextResult = $this->mediaTableContextResolver->resolveTableContext($state, __METHOD__);
        if ($contextResult->isFailure()) {
            return Result::runtimeFailure(ReaderMessage::of($contextResult))->withCause($contextResult);
        }
        /** @var array<string, mixed> $context */
        $context = $contextResult->getValue();
        $librariesResult = $this->libraryRepository->listLibraries()->log($this->resultHandler, __METHOD__);
        /** @var array<int, array<string, mixed>> $libraries */
        $libraries = $librariesResult->isSuccess() ? $librariesResult->getValue() : [];
        $filterRulesResult = $withFilter ? $this->applyFilterRules($state, $context, $libraries) : Result::successWithString('', '', LogLevel::Debug);
        if ($filterRulesResult->isFailure()) {
            return $filterRulesResult;
        }
        if ($state->showComparisonColumns) {
            $context = $this->mediaTableContextResolver->applyComparisonColumns(
                $context,
                $state->filterRules,
                true,
            );
        }

        return Result::successWithArray([
            'rows'                      => [],
            'meta'                      => [
                'page'          => $state->page,
                'per_page'      => $state->perPage,
                'total_rows'    => 0,
                'total_files'   => 0,
                'counted'       => true,
                'returned_rows' => 0,
                'returned_files' => 0,
                'total_matches' => null,
                'filter_narrows' => $state->filterNarrows(),
                'lists_removed_files' => $state->listsRemovedFiles(),
                'total_pages'   => 1,
                'mode'          => $state->mode,
                'shows_titles'  => $state->showsTitles,
                'untitled_files' => 0,
                'albums_only'   => false,
                'all_library_matches' => null,
            ],
            'state'                     => [
                'q'                  => $state->q,
                'type'               => $state->type,
                'sort'               => $state->sort,
                'dir'                => $state->dir,
                'view'               => $state->viewName(),
                'posters_sort'        => $state->postersSort,
                'posters_dir'         => $state->postersDirection,
                'folder_sort'        => $state->folderSort,
                'folder_dir'         => $state->folderDirection,
                'path'               => $state->path,
                'library_ids'        => implode(',', $state->activeLibraryIds),
                'filter_preset_id'   => $context['resolved_filter_preset_id'] ?? MediaTableMetadata::SHOW_ALL_FILTER_PRESET_ID,
                'column_preset_id'   => $context['resolved_column_preset_id'] ?? MediaTableMetadata::SIMPLE_COLUMN_PRESET_ID,
                'table_column_preset_id' => $state->columnPresetId ?? '',
                'posters_column_preset_id' => $state->postersColumnPresetId ?? '',
                'column_draft'       => $context['column_draft'] ?? '',
                'style_preset_ids'   => implode(',', $state->activeStylePresetIds),
                'task_result_job_id' => $state->taskResultJobId,
                'work_folder_id'     => $state->workFolderId,
                'temp_filters'       => $state->tempFiltersRaw,
                'additional_files'   => $state->additionalFiles->value,
                'show_comparison_columns' => $state->showComparisonColumns ? '1' : '',
                'hide_task_context' => $state->showTaskContextColumns ? '' : '1',
            ],
            'libraries'                 => $libraries,
            'filter_presets'            => $context['filter_presets'] ?? [],
            'column_presets'            => $context['column_presets'] ?? [],
            'style_presets'             => $context['style_presets'] ?? [],
            'active_style_preset_ids'   => $context['active_style_preset_ids'] ?? [],
            'style_evaluator'           => $context['style_evaluator'] ?? $this->styleEvaluatorFactory->create([]),
            'column_metadata'           => $this->filterVocabularyProvider->columns(),
            'column_sort_keys'          => $this->filterVocabularyProvider->columnSortKeys(),
            'filter_metadata'           => $this->filterVocabularyProvider->filterFields(),
            'condition_labels'          => $this->filterVocabularyProvider->conditionLabels(),
            'filter_lookup_data'        => $this->filterVocabularyProvider->lookupData($libraries),
            'task_result_context'       => $context['task_result_context'] ?? null,
            'visible_column_keys'       => $state->showsTitles ? [] : $context['visible_column_keys'] ?? [],
            'visible_column_configs'    => $state->showsTitles ? [] : $context['visible_column_configs'] ?? [],
            'posters_column_configs'     => $context['posters_column_configs'] ?? [],
            'defer_initial_table_fetch' => true,
            'work_folder_name'          => $this->workFolderName($state),
            ...self::notices($filterRulesResult->getValue(), $state->showsTitles ? '' : self::styleNotice(self::styleEvaluatorFrom($context), Cast::toStringList($context['visible_column_keys'] ?? []))),
            'column_notice'             => Cast::toString($context['column_preset_notice'] ?? ''),
            // The deferred page draws the line under the path bar from the shell, as the render does.
            'waiting_notice'            => $withFilter ? $this->waitingNotice($state) : '',
        ], NameMark::fromStars('*Media Table* shell payload prepared.'), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The name of the work folder the request shows alone, for the chip that stands where the
     * library dropdown does, or "" when it shows none. It is read only for that view.
     */
    private function workFolderName(MediaQueryState $state): string
    {
        if ($state->workFolderId === null) {
            return '';
        }

        $librariesResult = $this->libraryRepository->listLibraries(includeWorkFolders: true)->log($this->resultHandler, __METHOD__);
        if ($librariesResult->isFailure()) {
            return '';
        }
        foreach ($librariesResult->getValue() as $library) {
            if (is_array($library) && Cast::toInt($library['id'] ?? 0) === $state->workFolderId) {
                return Cast::toString($library['name'] ?? '');
            }
        }

        return '';
    }

    /**
     * Fetch ALL descendant files of a folder (not just immediate children).
     * Runs one SQL query returning every file whose path starts with $folderPath, with
     * filter rules applied. The caller parses the flat result into a tree structure.
     *
     * Unlike fetchDirectChildren, this does not restrict to directChildrenOnly, so it
     * returns files at any depth under the folder.
     *
     * @param string $folderPath The root folder whose descendants to fetch.
     * @param int[]|null $libraryIds Active library filter.
     * @param string[] $visibleColumnKeys Column keys from the active preset.
     * @param list<array<string, mixed>> $visibleColumnConfigs Per-column configs from the active preset.
     * @param array<int, array<string, mixed>> $filterRules Resolved filter rules.
     * @param string $sort Active sort column.
     * @param string $dir Active sort direction ('asc'|'desc').
     * @param StyleEvaluator|null $styleEvaluator Style evaluator for cell rendering (nullable for caller convenience).
     * @param AdditionalFiles $additionalFiles The files shown around the filter's matches.
     *
     * @return Result<array{rows: list<array<string, mixed>>, visible_column_keys: string[],
     *                       visible_column_configs: list<array<string, mixed>>, style_evaluator: StyleEvaluator}>
     */
    public function fetchAllDescendants(
        string          $folderPath,
        ?array          $libraryIds,
        array           $visibleColumnKeys,
        array           $visibleColumnConfigs,
        array           $filterRules,
        string          $sort,
        string          $dir,
        ?StyleEvaluator $styleEvaluator = null,
        AdditionalFiles   $additionalFiles = AdditionalFiles::MatchingFiles,
    ): Result {
        return $this->fetchSubtreeFiles($folderPath, null, self::DESCENDANTS_CAP, $libraryIds, $visibleColumnKeys, $visibleColumnConfigs, $filterRules, $sort, $dir, $styleEvaluator, $additionalFiles);
    }

    /**
     * The files directly in some folders below a folder, for a tree's Expand All, through the
     * same pipeline as fetchAllDescendants(), in one query. Null folders means every folder
     * below it. The rows stop at `$limit`, and `truncated` says when more matched.
     *
     * @param list<string>|null $directories
     * @param int[]|null $libraryIds
     * @param string[] $visibleColumnKeys
     * @param list<array<string, mixed>> $visibleColumnConfigs
     * @param array<int, array<string, mixed>> $filterRules
     *
     * @return Result<array{rows: list<array<string, mixed>>, visible_column_keys: string[],
     *                       visible_column_configs: list<array<string, mixed>>, style_evaluator: StyleEvaluator, truncated: bool}>
     */
    public function fetchFilesIn(
        string          $folderPath,
        ?array          $directories,
        int             $limit,
        ?array          $libraryIds,
        array           $visibleColumnKeys,
        array           $visibleColumnConfigs,
        array           $filterRules,
        string          $sort,
        string          $dir,
        ?StyleEvaluator $styleEvaluator,
        AdditionalFiles $additionalFiles,
    ): Result {
        return $this->fetchSubtreeFiles($folderPath, $directories, max(1, $limit), $libraryIds, $visibleColumnKeys, $visibleColumnConfigs, $filterRules, $sort, $dir, $styleEvaluator, $additionalFiles);
    }

    /**
     * The files below a folder, or only those directly in `$directories`, at most `$cap` of them.
     *
     * @param list<string>|null $directories
     * @param int[]|null $libraryIds
     * @param string[] $visibleColumnKeys
     * @param list<array<string, mixed>> $visibleColumnConfigs
     * @param array<int, array<string, mixed>> $filterRules
     *
     * @return Result<array{rows: list<array<string, mixed>>, visible_column_keys: string[],
     *                       visible_column_configs: list<array<string, mixed>>, style_evaluator: StyleEvaluator, truncated: bool}>
     */
    private function fetchSubtreeFiles(
        string          $folderPath,
        ?array          $directories,
        int             $cap,
        ?array          $libraryIds,
        array           $visibleColumnKeys,
        array           $visibleColumnConfigs,
        array           $filterRules,
        string          $sort,
        string          $dir,
        ?StyleEvaluator $styleEvaluator,
        AdditionalFiles $additionalFiles,
    ): Result {
        $state = new MediaQueryState();
        $state->path = rtrim($folderPath, '/') . '/'; // the trailing slash makes it LIKE 'prefix%'
        $state->directChildrenOnly = false;
        $state->directories = $directories;
        $state->view = 'flat';
        $state->naturalSort = $this->config->settingBool('ui.table_natural_sort');
        $state->perPage = $cap;
        $state->q = '';
        $state->type = 'all';
        $state->sort = $sort !== '' ? $sort : 'file.file_path';
        $state->dir = in_array($dir, ['asc', 'desc'], true) ? $dir : 'asc';
        $state->page = 1;
        $state->activeLibraryIds = $libraryIds ?? [];
        $state->filterPresetId = null;
        $state->columnPresetId = null;
        $state->activeStylePresetIds = [];
        $state->filterRules = $filterRules;
        $state->additionalFiles = $additionalFiles;
        $state->pathIsTreeExpansion = true;
        $state->mode = 'virtual'; // no pagination

        $rowsResult = $this->mediaTableRepository->fetchRows($state, $visibleColumnKeys);
        if ($rowsResult->isFailure()) {
            return Result::runtimeFailure(ReaderMessage::of($rowsResult))->withCause($rowsResult);
        }

        $tableData = $rowsResult->getValue();
        /** @var list<MediaTableRow> $rows */
        $rows = $tableData['rows'] ?? [];
        $totalRows = (int) ($tableData['total_rows'] ?? 0);
        $truncated = count($rows) >= $cap || $totalRows > $cap;

        // Enrich with servarr lookups (same as fetchRows / fetchDirectChildren).
        $tagResult = $this->mediaManagerLookupRepository->loadTagMapsByType();
        $cfResult = $this->mediaManagerLookupRepository->loadCustomFormatMapsByType();
        $mediaManagerTagMaps = $tagResult->isSuccess() ? $tagResult->getValue() : [];
        $servarrCfMaps = $cfResult->isSuccess() ? $cfResult->getValue() : [];

        $rows = $this->mediaRowEnricher->resolveMediaManagerLookupColumns($rows, $visibleColumnKeys, $mediaManagerTagMaps, $servarrCfMaps);
        $rows = $this->mediaRowEnricher->resolveFileColumnLookups($rows, $visibleColumnKeys);
        $rows = $this->mediaRowEnricher->resolveMultiTrackColumns($rows, $visibleColumnKeys);
        $rows = $this->mediaRowEnricher->resolveStyleMatchSets($rows, $visibleColumnKeys, $styleEvaluator);

        $rowArrays = array_map(static fn(MediaTableRow $r): array => $r->toArray(), $rows);

        return Result::successWithArray([
            'rows'                   => $rowArrays,
            'visible_column_keys'    => $visibleColumnKeys,
            'visible_column_configs' => $visibleColumnConfigs,
            'style_evaluator'        => $styleEvaluator ?? $this->styleEvaluatorFactory->create([]),
            'truncated'              => $truncated,
        ], 'All descendants fetched for ' . LogText::path($folderPath), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Fetch the direct files of a folder through the shared fetchRows pipeline, with
     * directChildrenOnly=true so only immediate children are returned. Tree view folder
     * expansion uses it, so tree file rows carry the same enriched columns as the flat and
     * folder views.
     *
     * @param string $folderPath The folder whose direct files to fetch.
     * @param int[]|null $libraryIds Active library filter.
     * @param string[] $visibleColumnKeys Column keys from the active preset.
     * @param list<array<string, mixed>> $visibleColumnConfigs Per-column configs from the active preset.
     * @param array<int, array<string, mixed>> $filterRules Resolved filter rules.
     * @param string $sort Active sort column.
     * @param string $dir Active sort direction ('asc'|'desc').
     * @param StyleEvaluator|null $styleEvaluator Style evaluator for cell rendering (nullable for caller convenience).
     * @param AdditionalFiles $additionalFiles The files shown around the filter's matches.
     *
     * @return Result<array{rows: list<array<string, mixed>>, visible_column_keys: string[],
     *                       visible_column_configs: list<array<string, mixed>>, style_evaluator: StyleEvaluator}>
     */
    public function fetchDirectChildren(
        string          $folderPath,
        ?array          $libraryIds,
        array           $visibleColumnKeys,
        array           $visibleColumnConfigs,
        array           $filterRules,
        string          $sort,
        string          $dir,
        ?StyleEvaluator $styleEvaluator = null,
        AdditionalFiles   $additionalFiles = AdditionalFiles::MatchingFiles,
    ): Result {
        $state = $this->directChildrenState($folderPath, $libraryIds, $filterRules, $sort, $dir, $additionalFiles, self::DESCENDANTS_CAP);

        $rowsResult = $this->mediaTableRepository->fetchRows($state, $visibleColumnKeys);
        if ($rowsResult->isFailure()) {
            return Result::runtimeFailure(ReaderMessage::of($rowsResult))->withCause($rowsResult);
        }

        $tableData = $rowsResult->getValue();
        /** @var array{rows: list<MediaTableRow>, total_rows: int, total_files: int} $tableData */
        $rows = $tableData['rows'] ?? [];
        $totalRows = (int) ($tableData['total_rows'] ?? 0);
        $truncated = count($rows) >= self::DESCENDANTS_CAP || $totalRows > self::DESCENDANTS_CAP;

        // Enrich with servarr lookups (same as fetchRows)
        $tagResult = $this->mediaManagerLookupRepository->loadTagMapsByType();
        $cfResult = $this->mediaManagerLookupRepository->loadCustomFormatMapsByType();
        $mediaManagerTagMaps = $tagResult->isSuccess() ? $tagResult->getValue() : [];
        $servarrCfMaps = $cfResult->isSuccess() ? $cfResult->getValue() : [];

        $rows = $this->mediaRowEnricher->resolveMediaManagerLookupColumns($rows, $visibleColumnKeys, $mediaManagerTagMaps, $servarrCfMaps);
        $rows = $this->mediaRowEnricher->resolveFileColumnLookups($rows, $visibleColumnKeys);
        $rows = $this->mediaRowEnricher->resolveMultiTrackColumns($rows, $visibleColumnKeys);
        $rows = $this->mediaRowEnricher->resolveStyleMatchSets($rows, $visibleColumnKeys, $styleEvaluator);

        $rowArrays = array_map(static fn(MediaTableRow $r): array => $r->toArray(), $rows);

        return Result::successWithArray([
            'rows'                   => $rowArrays,
            'visible_column_keys'    => $visibleColumnKeys,
            'visible_column_configs' => $visibleColumnConfigs,
            'style_evaluator'        => $styleEvaluator ?? $this->styleEvaluatorFactory->create([]),
            'truncated'              => $truncated,
        ], 'Direct children fetched for ' . LogText::path($folderPath), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Every folder Folder view lists for a request, in its order, each as its path and its file
     * count, which is where its row sits among the rows GET /ui/media/rows pages. A sort that
     * waits to be worked out answers `sort_pending` instead.
     *
     * @return Result<array{folders: list<array{label: string, count: int}>, sort_pending: bool}>
     */
    public function folderOutline(MediaQueryState $state): Result
    {
        $state->showsTitles = false;
        $tableResult = $this->resolveTable($state, new StageTimer());
        if ($tableResult->isFailure()) {
            return $tableResult;
        }
        if ($this->folderValues->sortIsPending($state)) {
            return Result::successWithArray(['folders' => [], 'sort_pending' => true], 'The folder outline waits for its sort.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $outline = $this->mediaTableRepository->folderOutline($state, $tableResult->getValue()['keys'])->log($this->resultHandler, __METHOD__);
        if ($outline->isFailure()) {
            return Result::runtimeFailure(ReaderMessage::of($outline))->withCause($outline);
        }

        return Result::successWithArray(['folders' => $outline->getValue(), 'sort_pending' => false], 'Folder outline read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * How many files of its own a folder lists in the tree, which fetchDirectChildren() returns
     * at most DESCENDANTS_CAP of. It reads the count and one row, so a part of an Expand All
     * that does not hold the folder's files learns their number without holding them.
     *
     * @param int[]|null $libraryIds
     * @param array<int, array<string, mixed>> $filterRules
     * @return Result<int>
     */
    public function countDirectChildren(
        string $folderPath,
        ?array $libraryIds,
        array $filterRules,
        AdditionalFiles $additionalFiles,
    ): Result {
        $state = $this->directChildrenState($folderPath, $libraryIds, $filterRules, '', '', $additionalFiles, 1);
        $rowsResult = $this->mediaTableRepository->fetchRows($state, []);
        if ($rowsResult->isFailure()) {
            return Result::runtimeFailure(ReaderMessage::of($rowsResult))->withCause($rowsResult);
        }
        $total = (int) ($rowsResult->getValue()['total_rows'] ?? 0);

        return Result::successWithInt(min(max(0, $total), self::DESCENDANTS_CAP), 'Direct children counted for ' . LogText::path($folderPath), LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The query state of a folder's direct files as the tree lists them, at most `$perPage` rows.
     *
     * @param int[]|null $libraryIds
     * @param array<int, array<string, mixed>> $filterRules
     */
    private function directChildrenState(
        string $folderPath,
        ?array $libraryIds,
        array $filterRules,
        string $sort,
        string $dir,
        AdditionalFiles $additionalFiles,
        int $perPage,
    ): MediaQueryState {
        $state = new MediaQueryState();
        $state->path = $folderPath;
        $state->directChildrenOnly = true;
        $state->view = 'flat';
        $state->naturalSort = $this->config->settingBool('ui.table_natural_sort');
        $state->perPage = $perPage;
        $state->q = '';
        $state->type = 'all';
        $state->sort = $sort !== '' ? $sort : 'created_at';
        $state->dir = in_array($dir, ['asc', 'desc'], true) ? $dir : 'desc';
        $state->page = 1;
        $state->activeLibraryIds = $libraryIds ?? [];
        $state->filterPresetId = null;
        $state->columnPresetId = null;
        $state->activeStylePresetIds = [];
        $state->filterRules = $filterRules;
        $state->additionalFiles = $additionalFiles;
        $state->pathIsTreeExpansion = true;
        $state->mode = 'virtual';

        return $state;
    }

    /**
     * Resolves only the column/preset context for a request (no row fetch).
     * Used by the tree view to obtain visible_column_keys and column_metadata
     * without running the full row query.
     *
     * @return Result<mixed>
     */
    public function resolveContextForRequest(Request $request): Result
    {
        $state = MediaQueryState::fromRequest($request);
        return $this->mediaTableContextResolver->resolveTableContext($state, __METHOD__);
    }

    /**
     * Returns every media_file id matching the current filters with no pagination.
     * The browser's select all uses it.
     *
     * @return Result<mixed> Array with keys: ids (int[]), total (int)
     */
    public function fetchAllIds(Request $request): Result
    {
        return $this->fetchIdsWithTableFilters(
            $request,
            fn(MediaQueryState $state): Result => $this->mediaTableRepository->fetchAllIds($state),
        )->log($this->resultHandler, __METHOD__);
    }

    /** @return Result<mixed> */
    public function fetchIdsInRange(Request $request, int $fromId, int $toId): Result
    {
        return $this->fetchIdsWithTableFilters(
            $request,
            fn(MediaQueryState $state): Result => $this->mediaTableRepository->fetchIdsInRange($state, $fromId, $toId),
        )->log($this->resultHandler, __METHOD__);
    }

    /**
     * Returns the path of every file matching the table's filters, for a copy of select all.
     *
     * @return Result<array{paths: array<int, string>, over_limit: bool}>
     */
    public function fetchMatchingPaths(Request $request, int $limit): Result
    {
        /** @var Result<array{paths: array<int, string>, over_limit: bool}> $result */
        $result = $this->fetchIdsWithTableFilters(
            $request,
            fn(MediaQueryState $state): Result => $this->mediaTableRepository->fetchMatchingPaths($state, $limit),
        )->log($this->resultHandler, __METHOD__);

        return $result;
    }

    /**
     * Returns the stored path of each live file among `$ids`, keyed by id.
     *
     * @param list<int> $ids
     * @return Result<array<int, string>>
     */
    public function fetchLivePathsByIds(array $ids): Result
    {
        return $this->mediaTableRepository->fetchLivePathsByIds($ids)->log($this->resultHandler, __METHOD__);
    }

    /**
     * Runs an id query under the same filter rules the table applies.
     *
     * Select all and a Shift range must see the rows the table shows, so both resolve their
     * scope here.
     * @param callable(MediaQueryState): Result<mixed> $fetch
     * @return Result<mixed>
     */
    private function fetchIdsWithTableFilters(Request $request, callable $fetch): Result
    {
        $state = MediaQueryState::fromRequest($request);
        $contextResult = $this->mediaTableContextResolver->resolveTableContext($state, __METHOD__);
        if ($contextResult->isFailure()) {
            return Result::runtimeFailure(ReaderMessage::of($contextResult))->withCause($contextResult);
        }
        /** @var array<string, mixed> $context */
        $context = $contextResult->getValue();
        $librariesResult = $this->libraryRepository->listLibraries();
        /** @var array<int, array<string, mixed>> $libraries */
        $libraries = $librariesResult->isSuccess() ? $librariesResult->getValue() : [];
        $filterRulesResult = $this->applyFilterRules($state, $context, $libraries);
        if ($filterRulesResult->isFailure()) {
            return $filterRulesResult;
        }

        return $fetch($state);
    }

    /**
     * Counts the distinct files covered by a selection (explicit file ids
     * plus every file under any of the given folder paths), scoped by the
     * current filters/library. Used by the selection band, context menu and task picker
     * selection readout so a file that is both individually selected and
     * covered by a selected ancestor folder is only counted once.
     *
     * @param int[] $fileIds
     * @param string[] $folderPaths
     * @return Result<int>
     */
    public function fetchSelectionCount(Request $request, array $fileIds, array $folderPaths): Result
    {
        $stateResult = $this->selectionState($request);
        if ($stateResult->isFailure()) {
            return $stateResult;
        }

        return $this->mediaTableRepository->fetchSelectionCount($stateResult->getValue(), $fileIds, $folderPaths)->log($this->resultHandler, __METHOD__);
    }

    /**
     * The selection's files, their size and the titles they belong to, under the same filters
     * as the count, with the first titles in table order for the selection band's chips.
     *
     * @param int[] $fileIds
     * @param string[] $folderPaths
     * @return Result<MediaSelectionTotals>
     */
    public function fetchSelectionTotals(Request $request, array $fileIds, array $folderPaths): Result
    {
        $stateResult = $this->selectionState($request);
        if ($stateResult->isFailure()) {
            return $stateResult;
        }

        return $this->mediaTableRepository->fetchSelectionTotals($stateResult->getValue(), $fileIds, $folderPaths)
            ->log($this->resultHandler, __METHOD__);
    }

    /**
     * The first `$limit` selected file ids in table order, under the same filters as the count.
     *
     * @param int[] $fileIds
     * @param string[] $folderPaths
     * @return Result<list<int>>
     */
    public function fetchSelectionPage(Request $request, array $fileIds, array $folderPaths, int $limit): Result
    {
        $stateResult = $this->selectionState($request);
        if ($stateResult->isFailure()) {
            return $stateResult;
        }

        return $this->mediaTableRepository->fetchSelectionPage($stateResult->getValue(), $fileIds, $folderPaths, $limit)->log($this->resultHandler, __METHOD__);
    }

    /**
     * The rows of a selection's files under the table's filters and in the table's order, for
     * a copy of the selected rows. With `$allMatching` the selection is every file the table
     * matches, as a select all is. A selection of more than `$limit` files reads no rows and
     * answers its count, so the caller can refuse it.
     *
     * @param int[] $fileIds
     * @param string[] $folderPaths
     * @return Result<array{over_limit: bool, files: int, payload: array<string, mixed>|null}>
     */
    public function fetchSelectionRows(MediaQueryState $state, Request $request, array $fileIds, array $folderPaths, bool $allMatching, int $limit): Result
    {
        $idsResult = $allMatching
            ? $this->fetchIdsWithTableFilters($request, fn(MediaQueryState $scoped): Result => $this->mediaTableRepository->fetchAllIds($scoped))
            : $this->fetchSelectionIds($request, $fileIds, $folderPaths);
        if ($idsResult->isFailure()) {
            return $idsResult;
        }
        $ids = self::idList($idsResult->getValue());
        if (count($ids) > $limit) {
            return Result::successWithArray(['over_limit' => true, 'files' => count($ids), 'payload' => null]);
        }

        $state->onlyFileIds = $ids;
        $rowsResult = $this->fetchRows($state);
        if ($rowsResult->isFailure()) {
            return $rowsResult;
        }
        /** @var array<string, mixed> $payload */
        $payload = $rowsResult->getValue();

        return Result::successWithArray(['over_limit' => false, 'files' => count($ids), 'payload' => $payload]);
    }

    /**
     * The file ids an ids query answered, from its list or from its `ids` field.
     *
     * @return list<int>
     */
    private static function idList(mixed $value): array
    {
        $raw = is_array($value) && array_key_exists('ids', $value) ? $value['ids'] : $value;
        $ids = [];
        foreach (is_array($raw) ? $raw : [] as $id) {
            $ids[] = Cast::toInt($id);
        }

        return $ids;
    }

    /**
     * The files a task launched on a selection acts on. While a filter, a search, or a run's
     * results narrow the table, a selected folder stands for the files of it the table shows,
     * as the selection band counts them, and `ids` lists them. Otherwise `narrows` is false,
     * and a folder stands for every file in it.
     *
     * @param int[] $fileIds
     * @param string[] $folderPaths
     * @return Result<array{narrows: bool, ids: list<int>}>
     */
    public function fetchTaskSelection(Request $request, array $fileIds, array $folderPaths): Result
    {
        return $this->fetchTaskSelectionOf($request, $fileIds, static fn(): Result => Result::successWithArray(array_values($folderPaths)));
    }

    /**
     * {@see fetchTaskSelection()} for folders `$folderPaths` reads only once the filters narrow
     * the table, so a dialog that asks about the folders its files are in reads them only when
     * the answer needs them.
     *
     * @param int[] $fileIds
     * @param callable(): Result<list<string>> $folderPaths
     * @return Result<array{narrows: bool, ids: list<int>}>
     */
    public function fetchTaskSelectionOf(Request $request, array $fileIds, callable $folderPaths): Result
    {
        $stateResult = $this->selectionState($request);
        if ($stateResult->isFailure()) {
            return $stateResult;
        }
        $state = $stateResult->getValue();
        if (!$state->filterNarrows()) {
            return Result::successWithArray(['narrows' => false, 'ids' => []]);
        }
        $foldersResult = $folderPaths();
        if ($foldersResult->isFailure()) {
            return $foldersResult;
        }
        $idsResult = $this->mediaTableRepository->fetchSelectionIds($state, $fileIds, $foldersResult->getValue())->log($this->resultHandler, __METHOD__);
        if ($idsResult->isFailure()) {
            return $idsResult;
        }

        return Result::successWithArray(['narrows' => true, 'ids' => $idsResult->getValue()]);
    }

    /**
     * Fetches the file ids matching the same selection filters as the count.
     *
     * @param int[] $fileIds
     * @param string[] $folderPaths
     * @return Result<list<int>>
     */
    public function fetchSelectionIds(Request $request, array $fileIds, array $folderPaths): Result
    {
        $stateResult = $this->selectionState($request);
        if ($stateResult->isFailure()) {
            return $stateResult;
        }

        return $this->mediaTableRepository->fetchSelectionIds($stateResult->getValue(), $fileIds, $folderPaths)->log($this->resultHandler, __METHOD__);
    }

    /** @return Result<MediaQueryState> */
    private function selectionState(Request $request): Result
    {
        $state = MediaQueryState::fromRequest($request);
        $contextResult = $this->mediaTableContextResolver->resolveTableContext($state, __METHOD__);
        if ($contextResult->isFailure()) {
            return Result::runtimeFailure(ReaderMessage::of($contextResult))->withCause($contextResult);
        }
        /** @var array<string, mixed> $context */
        $context = $contextResult->getValue();
        $librariesResult = $this->libraryRepository->listLibraries();
        /** @var array<int, array<string, mixed>> $libraries */
        $libraries = $librariesResult->isSuccess() ? $librariesResult->getValue() : [];
        $filterRulesResult = $this->applyFilterRules($state, $context, $libraries);
        if ($filterRulesResult->isFailure()) {
            return $filterRulesResult;
        }

        return Result::successWithObject($state);
    }

    /**
     * Fetch a single media-file row in the shape fetchRows() returns, with the current
     * column context. GET /ui/media/rows/{id} answers the grid's live row update with it
     * when a Mercure file.updated event arrives.
     *
     * @return Result<array<mixed>> Array with keys: row, visible_column_keys,
     *                visible_column_configs, column_metadata
     */
    public function fetchSingleRow(int $mediaFileId, Request $request): Result
    {
        if ($mediaFileId < 1) {
            return Result::invalidArgumentFailure('media_file_id must be > 0.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $state = MediaQueryState::fromRequest($request);
        $contextResult = $this->mediaTableContextResolver->resolveTableContext($state, __METHOD__);
        if ($contextResult->isFailure()) {
            return Result::runtimeFailure(ReaderMessage::of($contextResult))->withCause($contextResult);
        }
        /** @var array{visible_column_keys: string[], visible_column_configs: array<string, mixed>, column_metadata?: array<int, array<string, mixed>>} $context */
        $context = $contextResult->getValue();
        $librariesResult = $this->libraryRepository->listLibraries();
        /** @var array<int, array<string, mixed>> $libraries */
        $libraries = $librariesResult->isSuccess() ? $librariesResult->getValue() : [];
        $filterRulesResult = $this->applyFilterRules($state, $context, $libraries);
        if ($filterRulesResult->isFailure()) {
            return $filterRulesResult;
        }
        if ($state->showComparisonColumns) {
            $context = $this->mediaTableContextResolver->applyComparisonColumns($context, $state->filterRules, true);
        }
        $visibleColumnKeys = [];
        $rawVisibleColumnKeys = $context['visible_column_keys'] ?? [];
        if (is_array($rawVisibleColumnKeys)) {
            foreach ($rawVisibleColumnKeys as $key) {
                if (is_string($key) && $key !== '') {
                    $visibleColumnKeys[] = $key;
                }
            }
        }

        // An Also Show mode on a results view shows files outside the run, so only a Matching
        // files view refreshes a row it holds through the run's results.
        $rowResult = $this->mediaTableRepository
            ->fetchRowByMediaFileId($mediaFileId, $visibleColumnKeys, $state->additionalFilesApplies() ? null : $state->taskResultJobId, $state->listsRemovedFiles())
            ->log($this->resultHandler, __METHOD__);
        if ($rowResult->isFailure()) {
            // A row that is gone stays a not-found failure, which a caller tells apart from a
            // database failure, so a live update drops only a row that no longer exists.
            return $rowResult->isFileNotFoundFailure()
                ? Result::fileNotFoundFailure(ReaderMessage::of($rowResult), LogLevel::Debug)->withCause($rowResult)->withCategory(LogCategory::forClass(self::class))
                : Result::runtimeFailure(ReaderMessage::of($rowResult))->withCause($rowResult);
        }

        /** @var MediaTableRow $row */
        $row = $rowResult->getValue();
        $row->filterMatch = $this->mediaTableRepository->fetchFilterMatch($state, $mediaFileId);

        // Run servarr/file column lookups so the row carries the same enriched
        // data as the main table view (poster URLs, file-icon hints, etc).
        $rows = $this->mediaRowEnricher->resolveMediaManagerLookupColumns([$row], $visibleColumnKeys);
        $rows = $this->mediaRowEnricher->resolveFileColumnLookups($rows, $visibleColumnKeys);
        $rows = $this->mediaRowEnricher->resolveMultiTrackColumns($rows, $visibleColumnKeys);
        // Runs here too, or a JSON-column style badge would vanish the moment a Mercure
        // file.updated event swapped this one row's HTML back into a rendered table.
        $rows = $this->mediaRowEnricher->resolveStyleMatchSets($rows, $visibleColumnKeys, self::styleEvaluatorFrom($context));
        if ($state->taskResultJobId !== null && $rows !== []) {
            $this->mediaRowEnricher->decorateRowsWithTaskResults($rows, $state->taskResultJobId, $state->listsRemovedFiles());
        }
        $row = $rows[0] ?? $row;

        return Result::successWithArray([
            'row'                    => $row->toArray(),
            'visible_column_keys'    => $visibleColumnKeys,
            'visible_column_configs' => $context['visible_column_configs'] ?? [],
            'column_metadata'        => $this->filterVocabularyProvider->columns(),
            'style_evaluator'        => $context['style_evaluator'] ?? $this->styleEvaluatorFactory->create([]),
        ], 'Single row prepared.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The second part of the suggestions, the files whose names hold the query. It is its own
     * request, so the titles of the first never wait for the filenames.
     *
     * @return Result<array<mixed>>
     */
    public function fetchFileSuggestions(Request $request): Result
    {
        $term = trim($request->getStringQuery('q'));
        $queryParams = $request->getQueryParams();
        $types = GeneralSearchTypeCatalog::parse(array_key_exists('types', $queryParams) ? $request->getStringQuery('types') : null);
        $shown = array_slice(array_values(array_filter(
            array_map(intval(...), explode(',', $request->getStringQuery('shown'))),
            static fn(int $id): bool => $id > 0,
        )), 0, SettingsRegistry::MEDIA_TABLE_SUGGESTION_LIMIT);

        $found = $this->generalSearchRepository
            ->searchFiles($term, $types, SettingsRegistry::MEDIA_TABLE_SUGGESTION_LIMIT, $shown)
            ->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            return Result::runtimeFailure(ReaderMessage::of($found))->withCause($found);
        }
        $payload = $found->getValue();
        /** @var list<GeneralSearchResult> $files */
        $files = $payload['items'];

        return Result::successWithArray([
            'query' => $term,
            'items' => $this->suggestionItems($files),
            'has_more' => $payload['has_more'],
            'shown_count' => count($files),
            'stopped' => !$payload['complete'],
        ], 'File suggestions prepared.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The last part of the suggestions, the close matches of a misspelled query.
     *
     * @return Result<array<mixed>>
     */
    public function fetchCloseSuggestions(Request $request): Result
    {
        $term = trim($request->getStringQuery('q'));
        $queryParams = $request->getQueryParams();
        $types = GeneralSearchTypeCatalog::parse(array_key_exists('types', $queryParams) ? $request->getStringQuery('types') : null);
        $shown = array_slice(explode(',', $request->getStringQuery('shown')), 0, SettingsRegistry::MEDIA_TABLE_SUGGESTION_LIMIT);

        $found = $this->generalSearchRepository
            ->searchClose($term, $types, SettingsRegistry::MEDIA_TABLE_SUGGESTION_LIMIT, $shown)
            ->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            return Result::runtimeFailure(ReaderMessage::of($found))->withCause($found);
        }
        $items = $found->getValue()['items'];

        return Result::successWithArray([
            'query' => $term,
            'items' => $this->suggestionItems($items),
            'shown_count' => count($items),
        ], 'Close suggestions prepared.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The hits as the suggestions partial and the JSON answer read them. Artwork exists only for
     * hits backed by a title, and people and artists keep their type-icon fallback.
     *
     * @param list<GeneralSearchResult> $items
     * @return list<array<string, mixed>>
     */
    private function suggestionItems(array $items): array
    {
        $posters = $this->titleArtworkUrls->posters(array_values(array_filter(
            array_map(static fn(GeneralSearchResult $item): int => $item->mediaTitleId ?? 0, $items),
            static fn(int $id): bool => $id > 0,
        )));

        $places = GeneralSearchResultPresenter::places($items);

        return array_map(
            fn(GeneralSearchResult $item, int $index): array => $this->suggestionItem($item, $posters[$item->mediaTitleId ?? 0] ?? '')
                + ['place' => $places[$index] ?? null],
            $items,
            array_keys($items),
        );
    }

    /**
     * One hit as the suggestions partial and the JSON answer read it, with its title's poster.
     *
     * @return array<string, mixed>
     */
    private function suggestionItem(GeneralSearchResult $item, string $poster): array
    {
        return [
            'entity_type' => $item->entityType,
            'id' => $item->entityId,
            'media_title_id' => $item->mediaTitleId,
            // `title` stays the raw entity name, because it is what a title hit hands
            // the Media Table as a filter value. The two rendered lines belong to the
            // presenter, and only the view consumes them.
            'title' => $item->title,
            'display_title' => GeneralSearchResultPresenter::title($item),
            'display_meta' => GeneralSearchResultPresenter::meta($item),
            'title_path' => $item->titlePath,
            // The name of the title the hit opens, which an episode or a track takes from
            // its show or album.
            'title_name' => $item->parentTitle !== '' ? $item->parentTitle : $item->title,
            // Where a click goes: the entry's own file when it has one, the title's
            // folder otherwise. `title_path` stays the title's, so a consumer that
            // wants the title scope is not forced to re-derive it from a file path.
            'nav_path' => $item->navigationPath(),
            // The file a hit opens selected inside its title, 0 for a hit that names none.
            'nav_file_id' => $item->libraryFileId,
            // The kind of a file's title, which gives its artwork the shape the title's has.
            'title_kind' => $item->titleKind?->titleKind(),
            'in_library' => $item->inLibrary,
            'poster' => $poster,
            'tvdb_id' => $item->tvdbId,
            'tmdb_id' => $item->tmdbId,
            'imdb_id' => $item->imdbId,
            'release_year' => $item->releaseYear,
            'filter_rules' => $item->filterRules(),
        ];
    }

    /** @return Result<array<mixed>> */

    public function fetchSearchSuggestions(Request $request): Result
    {
        $term = trim($request->getStringQuery('q'));
        $queryParams = $request->getQueryParams();
        $rawTypes = array_key_exists('types', $queryParams)
            ? $request->getStringQuery('types')
            : null;
        $types = GeneralSearchTypeCatalog::parse($rawTypes);

        $suggestionsResult = $this->generalSearchRepository
            ->search($term, $types, SettingsRegistry::MEDIA_TABLE_SUGGESTION_LIMIT)
            ->log($this->resultHandler, __METHOD__);
        if ($suggestionsResult->isFailure()) {
            return Result::runtimeFailure(ReaderMessage::of($suggestionsResult))->withCause($suggestionsResult);
        }

        $payload = $suggestionsResult->getValue();
        /** @var list<GeneralSearchResult> $suggestions */
        $suggestions = $payload['items'];
        $hasMore = $payload['has_more'];
        $shownCount = count($suggestions);
        $items = $this->suggestionItems($suggestions);

        // Path-scan suggestion
        // If the user typed something that looks like a filesystem path AND
        // it exists on disk AND it falls inside a configured library path,
        // surface a "Scan This Path" pseudo-suggestion. The frontend renders
        // it differently and clicking it POSTs to /ui/media/scan-path which
        // dispatches a library-scan task scoped to that path.
        if ($term !== '' && (str_contains($term, '/') || str_contains($term, '\\'))) {
            $candidate = PathNormalizer::normalize($term);
            // Asked once, a share from a child, so a typed path on a silent share offers no
            // scan rather than holding the search for the mount's timeout.
            $stat = $candidate === '' ? null : $this->rootGuard->stat($candidate);
            if (is_array($stat) && ($stat['type'] === 'dir' || $stat['type'] === 'file')) {
                $pathsResult = $this->libraryRepository->listPathStrings(null)->log($this->resultHandler, __METHOD__);
                $libraryPaths = $pathsResult->isSuccess() ? $pathsResult->getValue() : [];
                if (PathGuard::isAllowed($candidate, $libraryPaths)) {
                    array_unshift($items, [
                        'kind'  => 'scan_path',
                        'path'  => $candidate,
                        'title' => $candidate,
                        'meta'  => $stat['type'] === 'dir' ? 'A folder no scan has read yet' : 'A file no scan has read yet',
                    ]);
                }
            }
        }

        return Result::successWithArray([
            'query'       => $term,
            'items'       => $items,
            'has_more'    => $hasMore,
            'shown_count' => $shownCount,
            'stopped'     => $payload['stopped'],
            // Close matches of a misspelled query follow in a request of their own.
            'close_search' => $payload['close_search'],
            // The files whose names hold the query elsewhere follow in a request of their own.
            'file_search' => $this->generalSearchRepository->walksFilenames($term, $types),
        ], 'Suggestions payload prepared.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<array<mixed>> */

    public function fetchDetail(int $mediaFileId): Result
    {
        $detailResult = $this->mediaDetailRepository->fetchDetailByMediaFileId($mediaFileId)->log($this->resultHandler, __METHOD__);
        if ($detailResult->isFailure()) {
            return $detailResult;
        }

        $tasksResult = $this->taskCatalogRepository->listLaunchableTasks()->log($this->resultHandler, __METHOD__);
        $detail = $detailResult->getValue();
        /** @var array{filename?: string, tvdb_id?: string, tmdb_id?: string, imdb_id?: string, tvmaze_id?: string, media_type?: string, kind?: string, title_slug?: string, connection_id?: int, servarr_title_id?: int, media_title_id?: int, plex_connection_id?: int, plex_rating_key?: int, file_path?: string, title_path?: string} $detail */

        // Resolve media_type from the configured library paths rather than the SQL
        // heuristic, which defaults to 'movie' when a media_item row exists without an
        // episode link. That is wrong for music, for uncategorized files and for
        // incorrectly linked series episodes.
        $resolvedType = $this->mediaRowEnricher->resolveMediaTypeFromPath(
            Cast::toString($detail['file_path'] ?? ''),
            Cast::toString($detail['title_path'] ?? ''),
        );
        if ($resolvedType !== '') {
            $detail['media_type'] = $resolvedType;
        }

        // The kind names the badge and the Season and Episode or Disc and Track words. The path's
        // kind decides, as it does for the scan. A path with no kind, such as a trash folder,
        // falls back to the kind of the title the file belongs to. An empty string is no kind.
        $kind = MediaKind::fromPathType(Cast::toString($detail['media_type'] ?? ''))
            ?? MediaKind::fromTitleKind(Cast::toString($detail['kind'] ?? ''));
        $detail['kind'] = $kind?->titleKind() ?? '';

        $detail['external_links'] = $this->externalLinks($detail, Cast::toInt($detail['media_title_id'] ?? 0));
        // MusicBrainz links for kind=album titles (recording/work from the file's tags,
        // artist/release-group/release from the canonical title). Empty ids are skipped.
        $mbIds = is_array($detail['musicbrainz_ids'] ?? null) ? $detail['musicbrainz_ids'] : [];
        $detail['musicbrainz_links'] = $this->mediaRowEnricher->buildMusicBrainzLinks([
            'artist'        => Cast::toString($mbIds['artist'] ?? ''),
            'release_group' => Cast::toString($mbIds['release_group'] ?? ''),
            'release'       => Cast::toString($mbIds['release'] ?? ''),
            'recording'     => Cast::toString($mbIds['recording'] ?? ''),
            'work'          => Cast::toString($mbIds['work'] ?? ''),
        ]);
        $connectionId = isset($detail['connection_id']) ? Cast::toInt($detail['connection_id']) : null;
        $servarrTitleId = isset($detail['servarr_title_id']) ? Cast::toInt($detail['servarr_title_id']) : null;
        $detail['media_manager_link'] = $this->mediaRowEnricher->buildMediaManagerLink(
            $connectionId,
            Cast::toString($detail['title_slug'] ?? ''),
            $servarrTitleId,
            isset($detail['lidarr_album_id']) ? Cast::toString($detail['lidarr_album_id']) : null,
        );
        $detail['media_manager_details'] = $this->withMediaManagerTagLabels(
            is_array($detail['media_manager_details'] ?? null) ? $detail['media_manager_details'] : [],
        );
        $detail = $this->withMediaServerLinks($detail);
        // The precedence artwork proxy is keyed by the canonical media_title_id, so a title
        // only a media server holds still shows artwork.
        $mediaTitleId = isset($detail['media_title_id']) ? Cast::toInt($detail['media_title_id']) : null;
        $detail = $this->withMetadataProviders($this->withNfoIdConflicts($detail, $mediaTitleId), $mediaTitleId);
        $detail['nfo'] = $this->nfoTitleSource?->forTitle($mediaTitleId, $mediaFileId);
        $detail = $this->withArtwork($detail, $mediaTitleId);
        $detail = $this->withEpisodeArtwork($detail, $mediaTitleId);
        $detail['tasks'] = $tasksResult->isSuccess() ? $tasksResult->getValue() : [];

        return Result::successWithArray($detail, 'Detail payload prepared for id=' . $mediaFileId, LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<mixed> */

    public function fetchFileHistory(int $mediaFileId): Result
    {
        return $this->fileHistoryRepository->fetchFileHistoryByMediaFileId($mediaFileId)->log($this->resultHandler, __METHOD__);
    }

    /** @return Result<mixed> */

    public function fetchFolderGrowth(string $folderPath, string $granularity, FolderGrowthBasis $basis): Result
    {
        return $this->folderGrowthRepository->fetchFolderGrowth($folderPath, $granularity, $basis)->log($this->resultHandler, __METHOD__);
    }

    /** @return Result<array<mixed>> */

    public function fetchDistinctFilterValues(string $source, string $field, int $limit = 100, string $q = ''): Result
    {
        $source = trim($source);
        $field = trim($field);
        $q = trim($q);
        $limit = max(1, min($limit, 500));

        $allowed = MediaTableMetadata::allowedFilterFields();
        if (!isset($allowed[$source]) || !in_array($field, $allowed[$source], true)) {
            return Result::invalidArgumentFailure(
                'Not an allowed filter field: ' . $source . '.' . $field,
                LogLevel::Notice,
            )->withCategory(LogCategory::forClass(self::class));
        }

        // A lookup field, meaning library, Servarr tags or custom formats, takes its
        // suggestions from the cached lookup pool rather than this endpoint, because a
        // DISTINCT here leaks raw numeric ids and JSON id-array strings. They are rejected
        // so the boundary cannot serve those as filter values.
        if (MediaTableMetadata::isLookupFilterField($source, $field)) {
            return Result::invalidArgumentFailure(
                'Lookup field values come from the lookup pool, not distinct-values: ' . $source . '.' . $field,
                LogLevel::Notice,
            )->withCategory(LogCategory::forClass(self::class));
        }

        // A `format` column's suggestions must read the way the table reads, so they are
        // translated through MediaInfoDisplayLabels. That is done here rather than in SQL
        // because the substring search has to run against the displayed name. Typing "SRT"
        // finds nothing against the stored "UTF-8". The whole distinct set is fetched
        // unfiltered, which is a handful of codec names per kind and nowhere near the 500
        // cap, then translated, de-duplicated, and only then matched and capped.
        if ($this->translatesFormatSuggestions($source, $field)) {
            return $this->fetchTranslatedFormatSuggestions($source, $field, $limit, $q);
        }

        return $this->distinctFilterValueRepository->fetchDistinctFilterValues($source, $field, $limit, $q)
            ->log($this->resultHandler, __METHOD__);
    }

    /** True when this field's suggestions are mediainfo formats AND the user wants them translated. */
    private function translatesFormatSuggestions(string $source, string $field): bool
    {
        return MediaInfoDisplayLabels::translates($source, $field)
            && $this->config->settingBool('ui.mediainfo_friendly_labels');
    }

    /**
     * @return Result<array<mixed>> Same shape as the repository's distinct-values payload.
     */
    private function fetchTranslatedFormatSuggestions(string $source, string $field, int $limit, string $q): Result
    {
        $fetchResult = $this->distinctFilterValueRepository->fetchDistinctFilterValues($source, $field, 500, '')
            ->log($this->resultHandler, __METHOD__);
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $payload = $fetchResult->getValue();
        $rawValues = is_array($payload['values'] ?? null) ? $payload['values'] : [];

        /** @var array<string, list<string>> $layered the labels each layered format's tracks can show */
        $layered = [];
        foreach (MediaInfoDisplayLabels::rules($source)['profiled'] as $rule) {
            $layered[$rule['format']][] = $rule['label'];
        }

        /** @var list<string> $labels */
        $labels = [];
        foreach ($rawValues as $rawValue) {
            $raw = Cast::toString($rawValue);
            foreach ($this->trackLabels($source, $raw, self::mayShow($source, $raw, $layered[$raw] ?? [], $q)) as $label) {
                if ($label === '' || in_array($label, $labels, true)) {
                    continue;
                }
                if ($q !== '' && stripos($label, $q) === false) {
                    continue;
                }
                $labels[] = $label;
            }
        }

        sort($labels, SORT_NATURAL | SORT_FLAG_CASE);

        $overLimit = count($labels) > $limit;
        if ($overLimit) {
            $labels = array_slice($labels, 0, $limit);
        }

        return Result::successWithArray([
            'values'     => $labels,
            'over_limit' => $overLimit,
            'limit'      => $limit,
        ], 'Translated format suggestions for ' . $source . '.' . $field, LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether the tracks of a layered format are read for their layers: when a label they can show
     * holds the typed text, so a key typed that no such label holds costs no read of every track.
     *
     * @param list<string> $layerLabels
     */
    private static function mayShow(string $source, string $raw, array $layerLabels, string $q): bool
    {
        if ($layerLabels === []) {
            return false;
        }
        if ($q === '') {
            return true;
        }

        return array_any(
            [...$layerLabels, MediaInfoDisplayLabels::label($source, $raw) ?? $raw],
            static fn(string $label): bool => stripos($label, $q) !== false,
        );
    }

    /**
     * The labels the tracks of one stored format show: one, or one per profile where the label comes
     * of the track's layer, as "MPEG Audio" shows MP3, MP2, and MP1. A failed read keeps the format.
     *
     * @return list<string>
     */
    private function trackLabels(string $source, string $raw, bool $layered): array
    {
        $profiles = $layered ? $this->distinctFilterValueRepository->fetchDistinctTrackProfiles($source, $raw)->log($this->resultHandler, __METHOD__) : null;
        $read = $profiles !== null && $profiles->isSuccess() ? $profiles->getValue() : [null];

        return array_values(array_unique(array_map(
            static fn(?string $profile): string => MediaInfoDisplayLabels::label($source, $raw, $profile) ?? '',
            $read,
        )));
    }

    /**
     * The detail panel's external links for a title, built from its ids and its kind.
     * `provider_enabled` marks a site whose metadata provider has an enabled connection, which
     * the band shows as a dot on the site's chip. The id of a provider the person marked the title
     * as not on is the media manager's, so its link names the manager, through {@see DeclinedIdLinks}.
     *
     * @param array<array-key, mixed> $detail
     * @return list<array{key: string, label: string, id: string, url: string, in_links_chip: bool, logo: string, found_by: string, provider_enabled: bool, named_by: string, declined_label: string}>
     */
    private function externalLinks(array $detail, int $titleId): array
    {
        $ids = [];
        foreach (['tvdb_id', 'tmdb_id', 'imdb_id', 'tvmaze_id'] as $column) {
            $ids[$column] = Cast::toString($detail[$column] ?? '');
        }

        $links = [];
        foreach (DetailPanelLink::linksFor($ids, MediaKind::fromTitleKind(Cast::toString($detail['kind'] ?? '')) === MediaKind::Movie) as $link) {
            $link['provider_enabled'] = ConnectionRole::forType($link['key']) === ConnectionRole::MetadataProvider
                && $this->connectionRegistry->getEnabledConnections($link['key']) !== [];
            $links[] = $link;
        }
        $declined = $titleId > 0 ? $this->declines->forTitle($titleId, Cast::toString($detail['title_path'] ?? '')) : [];
        $manager = is_array($detail['media_manager_details'] ?? null) ? $detail['media_manager_details'] : [];
        $managerType = Cast::toString($manager['type'] ?? '');

        return DeclinedIdLinks::mark(
            $links,
            $declined,
            $managerType === '' ? '' : ConnectionTypeCatalog::label($managerType),
            ['tmdb' => Cast::toString($manager['tmdb_id'] ?? ''), 'tvdb' => Cast::toString($manager['tvdb_id'] ?? '')],
        );
    }

    /**
     * The name and current folder of a title the Media Table is opened on, or an empty array
     * when no title has the id.
     *
     * @return Result<array{id: int, name: string, path: string, crumb: string}|array{}>
     */
    public function fetchTitlePlace(int $titleId): Result
    {
        return $this->mediaDetailRepository->fetchTitlePlace($titleId);
    }

    /**
     * A title's row with its poster, banner, and fanart URLs, without the rest of the detail
     * payload. A dialog about the title draws its header from it.
     *
     * @return Result<array<string, mixed>>
     */
    public function fetchTitleArtwork(int $titleId): Result
    {
        $result = $this->mediaDetailRepository->fetchTitleById($titleId)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return $result;
        }
        $data = $result->getValue();
        if (!is_array($data)) {
            return Result::runtimeFailure('Invalid title artwork payload.')->withCategory(LogCategory::forClass(self::class));
        }
        $row = [];
        foreach ($data as $key => $value) {
            if (is_string($key)) {
                $row[$key] = $value;
            }
        }

        return Result::successWithArray($this->withArtwork($row, $titleId), 'fetchTitleArtwork complete id=' . $titleId, LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<array<mixed>> */
    public function fetchTitleDetail(int $titleId): Result
    {
        $result = $this->mediaDetailRepository->fetchTitleById($titleId)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return $result;
        }
        $data = $result->getValue();
        if (!is_array($data)) {
            return Result::runtimeFailure('Invalid title detail payload.')->withCategory(LogCategory::forClass(self::class));
        }
        $titleDetail = [];
        foreach ($data as $key => $value) {
            if (is_string($key)) {
                $titleDetail[$key] = $value;
            }
        }
        $data = $titleDetail;

        // Resolve media_type from the title_path against library config
        // instead of trusting the SQL heuristic.
        $resolvedType = $this->mediaRowEnricher->resolveMediaTypeFromPath(
            '',
            Cast::toString($data['title_path'] ?? ''),
        );
        if ($resolvedType !== '') {
            $data['media_type'] = $resolvedType;
        }
        $resolvedKind = MediaKind::fromPathType(Cast::toString($data['media_type'] ?? ''))?->titleKind();
        if ($resolvedKind !== null) {
            $data['kind'] = $resolvedKind;
        }

        $connectionId = isset($data['connection_id']) ? Cast::toInt($data['connection_id']) : null;
        $servarrTitleId = isset($data['servarr_title_id']) ? Cast::toInt($data['servarr_title_id']) : null;
        $data = $this->withArtwork($data, $titleId);
        $data['external_links'] = $this->externalLinks($data, $titleId);
        $mbIds = is_array($data['musicbrainz_ids'] ?? null) ? $data['musicbrainz_ids'] : [];
        $data['musicbrainz_links'] = $this->mediaRowEnricher->buildMusicBrainzLinks([
            'artist'        => Cast::toString($mbIds['artist'] ?? ''),
            'release_group' => Cast::toString($mbIds['release_group'] ?? ''),
            'release'       => Cast::toString($mbIds['release'] ?? ''),
        ]);
        $data['media_manager_link'] = $this->mediaRowEnricher->buildMediaManagerLink(
            $connectionId,
            Cast::toString($data['title_slug'] ?? ''),
            $servarrTitleId,
            isset($data['lidarr_album_id']) ? Cast::toString($data['lidarr_album_id']) : null,
        );
        $data['media_manager_details'] = $this->withMediaManagerTagLabels(
            is_array($data['media_manager_details'] ?? null) ? $data['media_manager_details'] : [],
        );
        $data = $this->withMediaServerLinks($data);
        $data = $this->withMetadataProviders($this->withNfoIdConflicts($data, $titleId), $titleId);
        $data['nfo'] = $this->nfoTitleSource?->forTitle($titleId);
        return Result::successWithArray($data, 'fetchTitleDetail complete id=' . $titleId, LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Add the `<service>_link` deep link for every media server the title is linked to.
     *
     * The repository already emits a `<service>_details` payload per {@see
     * MediaServerService} case; this pairs each with its "open in …" link so the detail
     * panel can render Plex, Jellyfin and Emby side by side. `plex_link` keeps its name
     * and shape, and is one of several.
     *
     * @param array<string, mixed> $detail
     * @return array<string, mixed>
     */
    private function withMediaServerLinks(array $detail): array
    {
        foreach (MediaServerService::cases() as $service) {
            /** @var array<string, mixed> $details */
            $details = is_array($detail[$service->value . '_details'] ?? null)
                ? $detail[$service->value . '_details']
                : [];
            $detail[$service->value . '_link'] = $this->mediaRowEnricher->buildMediaServerLink(
                $service,
                isset($details['connection_id']) ? Cast::toInt($details['connection_id']) : null,
                Cast::toString($details['remote_id'] ?? ''),
            );
        }

        return $detail;
    }

    /**
     * Add `metadata_providers`, one entry per metadata provider holding a row for the title:
     * its type, label, the title's page on the provider's site and the winning row's fields.
     * The detail panel shows each as a source after the media servers.
     *
     * @param array<string, mixed> $detail
     * @return array<string, mixed>
     */
    private function withMetadataProviders(array $detail, ?int $titleId): array
    {
        $detail['metadata_providers'] = [];
        if ($titleId === null || $titleId < 1) {
            return $detail;
        }
        $rows = $this->mediaDetailRepository->fetchMetadataProviderDetails($titleId)->log($this->resultHandler, __METHOD__);
        if ($rows->isFailure()) {
            return $detail;
        }

        $nameList = static fn(mixed $json): array => array_values(array_filter(
            array_map(static fn(mixed $value): string => trim(Cast::toString($value)), Json::decodeArrayOrEmpty(Cast::toString($json))),
            static fn(string $value): bool => $value !== '',
        ));
        foreach ($rows->getValue() as $row) {
            $type = Cast::toString($row['service'] ?? '');
            $items = $this->mediaDetailRepository->fetchMetadataProviderDetailItems(Cast::toInt($row['id'] ?? 0), $type)->log($this->resultHandler, __METHOD__);
            $itemsByField = $items->isSuccess() && is_array($items->getValue()) ? $items->getValue() : [];
            $titleKind = MediaKind::tryFrom(Cast::toString($row['title_kind'] ?? ''));
            $gone = Cast::toString($row['match_kind'] ?? '') === MetadataProviderMatchKind::User->value && $titleKind !== null
                && $this->goneMatches->gone($type, [$titleId => ['kind' => $titleKind, 'id' => Cast::toString($row['provider_id'] ?? '')]]) !== [];
            $detail['metadata_providers'][] = [
                'type' => $type,
                'label' => MetadataProviderColumnGroups::typeLabel($type),
                'logo' => MetadataProviderColumnGroups::logo($type),
                'url' => MetadataProviderTitlePage::url($type, Cast::toString($row['title_kind'] ?? ''), Cast::toString($row['provider_id'] ?? '')),
                'details' => [
                    'connection_name' => Cast::toString($row['connection_name'] ?? ''),
                    'connection_in_use' => Cast::toInt($row['connection_in_use'] ?? 1) === 1,
                    'provider_id' => Cast::toString($row['provider_id'] ?? ''),
                    'match_method' => FieldValueNames::nameOf($type . '_title.match_method', Cast::toString($row['match_kind'] ?? '')),
                    'match_source' => self::matchSourceLabel($type, Cast::toString($row['match_source'] ?? ''), $detail),
                    'match_scheme' => Cast::toString($row['match_scheme'] ?? ''),
                    'match_score' => isset($row['match_score']) ? Cast::toFloat($row['match_score']) : null,
                    'id_conflict' => Cast::toInt($row['id_conflict'] ?? 0) === 1,
                    'id_conflict_note' => self::idConflictNote($row, $detail),
                    'title' => Cast::toString($row['title'] ?? ''),
                    'original_title' => Cast::toString($row['original_title'] ?? ''),
                    'year' => isset($row['year']) ? Cast::toInt($row['year']) : null,
                    'release_date' => Cast::toString($row['release_date'] ?? ''),
                    'original_language' => Cast::toString($row['original_language'] ?? ''),
                    'status' => Cast::toString($row['status'] ?? ''),
                    'duration' => isset($row['duration']) ? Cast::toFloat($row['duration']) : null,
                    'certification' => Cast::toString($row['certification'] ?? ''),
                    'studio' => Cast::toString($row['studio'] ?? ''),
                    'rating_tmdb' => isset($row['rating_tmdb']) ? Cast::toFloat($row['rating_tmdb']) : null,
                    'tvdb_id' => Cast::toString($row['tvdb_id'] ?? ''),
                    'tmdb_id' => Cast::toString($row['tmdb_id'] ?? ''),
                    'imdb_id' => Cast::toString($row['imdb_id'] ?? ''),
                    'genres' => $nameList($row['genres_json'] ?? null),
                    'origin_countries' => $nameList($row['origin_countries_json'] ?? null),
                    'spoken_languages' => $nameList($row['spoken_languages_json'] ?? null),
                    'episode_order_name' => Cast::toString($row['episode_order_name'] ?? ''),
                    'episode_order_fell_back' => Cast::toInt($row['episode_order_fell_back'] ?? 0) === 1,
                    'episodes_at_number' => isset($row['episodes_at_number'], $row['episodes_to_review']) ? Cast::toInt($row['episodes_at_number']) : null,
                    'episodes_at_another' => Cast::toInt($row['episodes_at_another'] ?? 0),
                    'episodes_without_match' => Cast::toInt($row['episodes_without_match'] ?? 0),
                    'episodes_to_review' => Cast::toInt($row['episodes_to_review'] ?? 0),
                    'fetched_at' => Cast::toString($row['fetched_at'] ?? ''),
                    'failure' => Cast::toString($row['failure'] ?? ''),
                    'gone_note' => $gone ? MetadataProviderGoneMatches::gist(MetadataProviderColumnGroups::typeLabel($type)) : '',
                    'summary' => Cast::toString($row['summary'] ?? ''),
                    'tagline' => Cast::toString($row['tagline'] ?? ''),
                    'collection' => Cast::toString($row['collection'] ?? ''),
                    'asked_language' => Cast::toString($row['asked_language'] ?? ''),
                    'asked_country' => Cast::toString($row['asked_country'] ?? ''),
                    'own_key' => isset($row['own_key']) ? Cast::toInt($row['own_key']) === 1 : null,
                ] + ProviderSourceFacts::of($type, $row, $itemsByField),
            ];
        }

        return $detail;
    }

    /**
     * Add `nfo_id_conflicts`: for each source that names another id than the title's NFO file, the
     * line its block shows. The folder's line is shown by the provider that stands on either id. The
     * block of NFO files shows the folder's and the providers'.
     *
     * @param array<string, mixed> $detail
     * @return array<string, mixed>
     */
    private function withNfoIdConflicts(array $detail, ?int $titleId): array
    {
        $detail['nfo_id_conflicts'] = [];
        if ($titleId === null || $titleId < 1) {
            return $detail;
        }
        $conflicts = $this->nfoIdSources->conflicts($titleId)->log($this->resultHandler, __METHOD__);
        if ($conflicts->isFailure()) {
            return $detail;
        }
        foreach ($conflicts->getValue() as $conflict) {
            $scheme = match ($conflict->scheme) {
                ExternalIdScheme::Tmdb => 'TMDB',
                ExternalIdScheme::Tvdb => 'TVDB',
                ExternalIdScheme::Imdb => 'IMDb',
            };
            if ($conflict->source === MetadataProviderAnchor::FOLDER_SOURCE) {
                $detail['nfo_id_conflicts'][$conflict->source] = ltrim(($detail['nfo_id_conflicts'][$conflict->source] ?? '') . sprintf(
                    ' The folder says %s ID %s, the NFO file %s.',
                    $scheme,
                    $conflict->sourceId,
                    $conflict->fileId,
                ));
                continue;
            }
            $named = self::managerLabel($conflict->source, $detail);
            $label = $named !== '' ? $named : (MetadataSource::tryFrom($conflict->source)?->label() ?? $conflict->source);
            if (MetadataSource::tryFrom($conflict->source)?->isMetadataProvider() === true) {
                $detail['nfo_id_conflicts'][$conflict->source] = sprintf(
                    $conflict->confirmed ? 'You confirmed %s ID %s, the NFO file says %s.' : 'The match is %s ID %s, the NFO file says %s.',
                    $scheme,
                    $conflict->sourceId,
                    $conflict->fileId,
                );
                continue;
            }
            $detail['nfo_id_conflicts'][$conflict->source] = ltrim(($detail['nfo_id_conflicts'][$conflict->source] ?? '') . sprintf(
                ' The NFO file’s %s ID %s is not used, because %s names %s.',
                $scheme,
                $conflict->fileId,
                $label,
                $conflict->sourceId,
            ));
        }

        return $detail;
    }

    /**
     * The provider block's ID Conflict line: set when the sources disagree on the id, when the row
     * stands on another id than the media manager's, which it then names, when it stands on the
     * folder's id or the NFO file's and the two differ, or when the NFO file names another id than the
     * row stands on. '' otherwise.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $detail
     */
    private static function idConflictNote(array $row, array $detail): string
    {
        $providerId = Cast::toString($row['provider_id'] ?? '');
        $managerId = '';
        foreach (['tvdb', 'tmdb'] as $scheme) {
            if ($providerId !== '' && Cast::toString($row[$scheme . '_id'] ?? '') === $providerId) {
                $managerId = Cast::toString($row['manager_' . $scheme . '_id'] ?? '');
            }
        }
        $differs = $managerId !== '' && $managerId !== $providerId;
        $folder = in_array(Cast::toString($row['match_source'] ?? ''), [MetadataProviderAnchor::FOLDER_SOURCE, MetadataProviderAnchor::NFO_SOURCE], true) && is_array($detail['nfo_id_conflicts'] ?? null)
            ? Cast::toString($detail['nfo_id_conflicts'][MetadataProviderAnchor::FOLDER_SOURCE] ?? '')
            : '';
        $file = is_array($detail['nfo_id_conflicts'] ?? null) ? Cast::toString($detail['nfo_id_conflicts'][Cast::toString($row['service'] ?? '')] ?? '') : '';
        if (!$differs && $folder !== '') {
            return trim($folder . ' ' . $file);
        }
        if (!$differs && Cast::toInt($row['id_conflict'] ?? 0) !== 1) {
            return $file;
        }

        return trim(($differs
            ? sprintf('Sources disagree on the ID. %s names %s.', self::matchSourceLabel(Cast::toString($row['service'] ?? ''), MetadataSource::SERVARR, $detail), $managerId)
            : 'Sources disagree on the ID' . ($file === '' ? '' : '.')) . ' ' . $file);
    }

    /**
     * The name of the source a match of the provider `$type` came from: the title's own media
     * manager where it has one, else the name the Match Source column shows.
     *
     * @param array<string, mixed> $detail
     */
    private static function matchSourceLabel(string $type, string $source, array $detail): string
    {
        $manager = self::managerLabel($source, $detail);

        return $manager !== '' ? $manager : FieldValueNames::nameOf($type . '_title.match_source', $source);
    }

    /**
     * The name of the title's own media manager, or '' for another source.
     *
     * @param array<string, mixed> $detail
     */
    private static function managerLabel(string $source, array $detail): string
    {
        return $source === MetadataSource::SERVARR && is_array($detail['media_manager_link'] ?? null)
            ? trim(Cast::toString($detail['media_manager_link']['label'] ?? ''))
            : '';
    }

    /**
     * Resolve a title's source-owned numeric Servarr tag ids into their display labels.
     * A lookup failure is best-effort: the popover keeps all other metadata and simply
     * omits the tag row.
     *
     * @param array<mixed> $details
     * @return array<mixed>
     */
    private function withMediaManagerTagLabels(array $details): array
    {
        $tagsJson = Cast::toString($details['tags'] ?? '');
        $tagIds = trim($tagsJson) === '' ? [] : Json::decodeValue($tagsJson, $jsonError);
        if (!is_array($tagIds)) {
            $this->logger->warning(StoredJsonProblem::row('mediamanager_titles', 'tags_json', Cast::toInt($details['id'] ?? 0), $jsonError ?? 'Expected an array or object.', 'no tag labels'), LogCategory::forClass(self::class));
            $tagIds = [];
        }
        $type = strtolower(Cast::toString($details['type'] ?? ''));
        if ($tagIds === [] || $type === '') {
            $details['tag_labels'] = [];
            return $details;
        }

        $mapsResult = $this->mediaManagerLookupRepository->loadTagMapsByType()
            ->log($this->resultHandler, __METHOD__);
        if ($mapsResult->isFailure()) {
            $details['tag_labels'] = [];
            return $details;
        }

        $map = $mapsResult->getValue()[$type] ?? [];
        $labels = [];
        foreach ($tagIds as $tagId) {
            $id = Cast::toInt($tagId);
            if ($id > 0 && isset($map[$id])) {
                $labels[] = $map[$id];
            }
        }
        $details['tag_labels'] = array_values(array_unique($labels));

        return $details;
    }

    /** @return Result<array<mixed>> */

    public function fetchTitleByPath(string $path): Result
    {
        // Resolve the canonical title path through TitlePathResolver, which handles
        // title_depth. Clicking "Season 01" resolves to the show folder rather than the
        // orphaned season-level title.
        $titlePath = $this->titlePathResolver->getTitlePath($path);
        if ($titlePath === '') {
            // The path is outside any configured library, so fall back to the raw path.
            $titlePath = $path;
        }

        $result = $this->mediaDetailRepository->fetchTitleByPath($titlePath)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return Result::runtimeFailure(ReaderMessage::of($result))->withCause($result);
        }
        /** @var array<int, array<string, mixed>> $items */
        $items = $result->getValue();
        $normalized = array_map(function (array $item) {
            // This is the resolution fetchTitleDetail() and fetchDetail() perform. The
            // repository hands back the SQL placeholder, and the library configuration,
            // rather than the query, knows whether this path is a series, a movie or an
            // album.
            $resolvedType = $this->mediaRowEnricher->resolveMediaTypeFromPath(
                '',
                Cast::toString($item['title_path'] ?? ''),
            );
            if ($resolvedType !== '') {
                $item['media_type'] = $resolvedType;
            }

            return $item;
        }, $items);
        return Result::successWithArray($normalized, 'fetchTitleByPath complete.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<array<mixed>> */

    public function pathExistsInDatabase(string $path): Result
    {
        $result = $this->mediaDetailRepository->pathExistsInDatabase($path)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return $result;
        }

        return Result::successWithArray($result->getValue(), 'pathExistsInDatabase complete.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Sets the row's `poster`, `banner` and `fanart` addresses through {@see TitleArtworkUrls}, and
     * none for a row with no title id.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function withArtwork(array $row, ?int $mediaTitleId): array
    {
        $artwork = $this->titleArtworkUrls->forTitle($mediaTitleId, [ArtworkKind::Poster, ArtworkKind::Banner, ArtworkKind::Fanart]);
        foreach (['poster', 'banner', 'fanart'] as $type) {
            $row[$type] = $artwork->url($type);
        }

        return $row;
    }

    /**
     * Shows a season folder's own poster in place of the title's, which stays as
     * `poster_fallback`. A season with no poster keeps the title's.
     *
     * @param array<string, mixed> $detail
     * @return array<string, mixed>
     */
    public function withSeasonArtwork(array $detail, int $mediaTitleId, int $seasonNumber): array
    {
        $season = $this->titleArtworkUrls->forSeason($mediaTitleId, $seasonNumber);
        if ($season->url('poster') === '') {
            return $detail;
        }
        $detail['poster_fallback'] = Cast::toString($detail['poster'] ?? '');
        $detail['poster'] = $season->url('poster');

        return $detail;
    }

    /**
     * Gives an episode file its season's poster and its own still, which the header shows
     * before the title's wide artwork.
     *
     * @param array<string, mixed> $detail
     * @return array<string, mixed>
     */
    private function withEpisodeArtwork(array $detail, ?int $mediaTitleId): array
    {
        $entries = is_array($detail['entries'] ?? null) ? $detail['entries'] : [];
        $entry = is_array($entries[0] ?? null) ? $entries[0] : [];
        $season = isset($entry['volume']) ? Cast::toInt($entry['volume']) : null;
        if ($mediaTitleId === null || $mediaTitleId < 1 || $season === null || Cast::toString($detail['kind'] ?? '') !== MediaKind::Series->titleKind()) {
            return $detail;
        }
        $detail = $this->withSeasonArtwork($detail, $mediaTitleId, $season);
        $episode = isset($entry['number']) ? Cast::toInt($entry['number']) : 0;
        $still = $this->titleArtworkUrls->forEpisode($mediaTitleId, $season, $episode);
        if ($still->url('still') === '') {
            return $detail;
        }
        $detail['still'] = $still->url('still');

        return $detail;
    }
}
