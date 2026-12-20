<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;
use App\Library\TitleTags\TitleTagRepository;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\MediaTableMetadata;
use App\MediaTable\Fields\TaskResultFields;
use App\MediaTable\Presets\AdditionalFiles;
use App\MediaTable\Presets\ColumnDraft;
use App\MediaTable\Presets\ColumnShowsFor;
use App\MediaTable\Presets\StylePresetRepository;
use App\MediaTable\Presets\UiPreset;
use App\MediaTable\Presets\UiPresetRepository;
use App\Tasks\Execution\History\TaskFileHistoryRepository;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\Models\TaskResultSnapshot;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Staging\StagedOutputRepository;
use App\Tasks\User\Rename\TitleFolderReport;
use App\Web\Config\TaskResultColumns;
use App\Web\Models\MediaQueryState;
use App\Web\Presenters\TaskResultPresenter;
use App\Web\Query\FolderColumnValues;
use App\Web\Query\PostersViewColumns;
use App\Web\Query\TaskResultColumnSql;
use App\Web\Query\TitleColumnValues;
use App\Web\Repositories\MediaManagerLookupRepository;

/**
 * Resolves the Media Table context: the active column, filter and style presets,
 * the visible column keys and configs, the task-result column block included, and the built
 * {@see StyleEvaluator}. It also resolves the filter-lookup data payload the builder
 * dropdowns consume.
 *
 * It lives apart from MediaTableService so the concern of turning request state into a
 * rendering context is testable on its own. The service delegates to it and keeps its
 * public surface unchanged.
 */
class MediaTableContextResolver
{
    public function __construct(
        private readonly ResultHandler           $resultHandler,
        private readonly UiPresetRepository      $uiPresetRepository,
        private readonly StylePresetRepository   $stylePresetRepository,
        private readonly TaskJobRepository       $taskJobRepository,
        private readonly TaskResultColumns       $taskResultColumns,
        private readonly LibraryRepository       $libraryRepository,
        private readonly MediaManagerLookupRepository $mediaManagerLookupRepository,
        private readonly TempFilterRuleParser    $tempFilterRuleParser,
        private readonly StyleEvaluatorFactory      $styleEvaluatorFactory,
        private readonly MediaResultLayoutComposer $resultLayoutComposer,
        private readonly Config                  $config,
        private readonly TaskRegistry            $taskRegistry,
        private readonly TaskResultPresenter     $taskResultPresenter,
        private readonly TaskFileHistoryRepository $taskFileHistoryRepository,
        private readonly StagedOutputRepository  $stagedOutputs,
        private readonly ?TitleTagRepository     $titleTagRepository = null,
    ) {}

    /**
     * The kind of each library path the view reads, for {@see ColumnShowsFor::shown()}. A
     * library this list does not hold, such as a work folder, can hold any file, so it counts as
     * a path with no kind.
     *
     * @return list<MediaKind|null>
     */
    private function pathKindsInView(MediaQueryState $state, string $contextMethod): array
    {
        $libraries = $this->libraryRepository->listLibrariesWithPaths()->log($this->resultHandler, $contextMethod);
        if ($libraries->isFailure()) {
            return [];
        }
        $inView = $state->scopeLibraryIds();
        $kinds = [];
        $found = [];
        foreach ($libraries->getValue() as $library) {
            $id = Cast::toInt($library['id'] ?? 0);
            if ($inView !== [] && !in_array($id, $inView, true)) {
                continue;
            }
            $found[] = $id;
            foreach (Cast::toList($library['paths'] ?? null) as $path) {
                $kinds[] = MediaKind::fromPathType(Cast::toString(Cast::toStringKeyedArray($path)['media_type'] ?? ''));
            }
        }
        if (array_diff($inView, $found) !== []) {
            $kinds[] = null;
        }

        return $kinds;
    }

    /**
     * Whether `$sort` is the sort of a column the preset holds that the view left out, and of no
     * column it shows.
     *
     * @param array<int, array<string, mixed>> $presetColumns
     * @param array<int, array<string, mixed>> $shownColumns
     */
    private static function sortsByLeftOutColumn(string $sort, array $presetColumns, array $shownColumns): bool
    {
        $known = MediaColumnReferenceCatalog::columns();
        $sortedBy = static fn(array $column): bool => Cast::toString($known[Cast::toString($column['key'] ?? '')]['sort_key'] ?? '') === $sort;

        return array_any($presetColumns, $sortedBy) && !array_any($shownColumns, $sortedBy);
    }

    /** @return Result<array<mixed>> */
    public function resolveTableContext(MediaQueryState $state, string $contextMethod): Result
    {
        $scopeResult = $this->applyWorkFolderScope($state, $contextMethod);
        if ($scopeResult->isFailure()) {
            return $scopeResult;
        }
        $state->naturalSort = $this->config->settingBool('ui.table_natural_sort');

        $columnPresetStateResult = $this->uiPresetRepository->getColumnPresets()->log($this->resultHandler, $contextMethod);
        if ($columnPresetStateResult->isFailure()) {
            return $columnPresetStateResult;
        }

        $filterPresetStateResult = $this->uiPresetRepository->getFilterPresets()->log($this->resultHandler, $contextMethod);
        if ($filterPresetStateResult->isFailure()) {
            return $filterPresetStateResult;
        }

        $stylePresetStateResult = $this->stylePresetRepository->getStylePresets()->log($this->resultHandler, $contextMethod);
        if ($stylePresetStateResult->isFailure()) {
            return $stylePresetStateResult;
        }

        $stylePresetState = $stylePresetStateResult->getValue();
        /** @var array{presets: list<UiPreset>} $stylePresetState */

        $columnPresetState = $columnPresetStateResult->getValue();
        /** @var array{presets: list<UiPreset>} $columnPresetState */
        $filterPresetState = $filterPresetStateResult->getValue();
        /** @var array{presets: list<UiPreset>} $filterPresetState */

        $columnPresetIds = array_values(array_filter(array_map(
            static fn(UiPreset $preset): string => (string) $preset->id,
            $columnPresetState['presets'] ?? [],
        ), static fn(string $id): bool => $id !== ''));

        $filterPresetIds = array_values(array_filter(array_map(
            static fn(UiPreset $preset): string => (string) $preset->id,
            $filterPresetState['presets'] ?? [],
        ), static fn(string $id): bool => $id !== ''));

        // The Posters view has a column preset of its own, and with none, or one that is gone, it
        // opens with the built-in Default as the other views do.
        $resolvedColumnPresetId = $state->showsTitles ? $state->postersColumnPresetId : $state->columnPresetId;
        if ($resolvedColumnPresetId !== null && isset(MediaTableMetadata::BUILT_IN_COLUMN_PRESETS[$resolvedColumnPresetId])) {
            // Keep the explicit built-in selection.
        } elseif ($resolvedColumnPresetId !== null && in_array($resolvedColumnPresetId, $columnPresetIds, true)) {
            // Keep explicit saved preset selection.
        } else {
            $resolvedColumnPresetId = MediaTableMetadata::SIMPLE_COLUMN_PRESET_ID;
        }

        if ($state->filterPresetId === MediaTableMetadata::SHOW_ALL_FILTER_PRESET_ID) {
            $resolvedFilterPresetId = MediaTableMetadata::SHOW_ALL_FILTER_PRESET_ID;
        } elseif ($state->filterPresetId !== null && in_array($state->filterPresetId, $filterPresetIds, true)) {
            $resolvedFilterPresetId = $state->filterPresetId;
        } else {
            $resolvedFilterPresetId = MediaTableMetadata::SHOW_ALL_FILTER_PRESET_ID;
        }

        // A page load that names no Also Show mode opens in the preset's default, as the
        // column preset's sort below applies unless the request named a sort. A results view
        // opens on the run's findings whatever the preset's default.
        if (!$state->additionalFilesExplicit) {
            $state->additionalFiles = $state->taskResultJobId !== null
                ? AdditionalFiles::MatchingFiles
                : $this->filterPresetAdditionalFiles($filterPresetState['presets'] ?? [], $resolvedFilterPresetId);
            $state->additionalFilesExplicit = true;
        }

        $builtInColumns = MediaColumnReferenceCatalog::builtInColumnConfigs($resolvedColumnPresetId);
        $columnPresetNotice = '';
        if ($builtInColumns !== null) {
            // The built-in layout comes straight from the catalog that declares it. A
            // second hardcoded set here, alongside a seeded "Default" preset row holding
            // defaultColumnConfigs(), gives two answers to which columns are the defaults,
            // and the row is the one a fresh install sees. This is the single authority.
            $visibleColumnConfigs = MediaColumnReferenceCatalog::normalizePresetColumns($builtInColumns);
        } else {
            $selectedColumnPreset = $this->resolvePresetById($columnPresetState['presets'] ?? [], $resolvedColumnPresetId);
            /** @var array<int, array<string, bool|string>> $columns */
            $columns = $selectedColumnPreset->config;
            $visibleColumnConfigs = MediaColumnReferenceCatalog::normalizePresetColumns($columns, fallbackToDefault: false);
            // A stored preset whose columns do not read, or name no column this version knows,
            // still draws the default layout, so the table is never empty. The table says so,
            // because the default columns alone look like the preset's own.
            if ($visibleColumnConfigs === []) {
                $visibleColumnConfigs = MediaColumnReferenceCatalog::defaultColumnConfigs();
                $columnPresetNotice = self::unreadableColumnPresetNotice($selectedColumnPreset->name);
            }
        }
        // A tab's draft belongs to the preset it names. One of another preset, or of one that is
        // gone, applies to nothing.
        $columnDraft = ColumnDraft::ofPreset($state->columnDraft, $resolvedColumnPresetId);
        if ($columnDraft !== '') {
            $visibleColumnConfigs = ColumnDraft::apply($visibleColumnConfigs, $columnDraft);
        }
        // A column marked for one kind of file stays out of a view whose libraries cannot hold
        // that kind, before the keys, the widths and the sort are read from the columns, and a
        // sort by such a column falls back to the saved default.
        $presetColumns = $visibleColumnConfigs;
        $visibleColumnConfigs = ColumnShowsFor::shown($visibleColumnConfigs, $this->pathKindsInView($state, $contextMethod));
        if ($state->sortExplicit && self::sortsByLeftOutColumn($state->sort, $presetColumns, $visibleColumnConfigs)) {
            $state->useDefaultSort();
        }
        $visibleColumnKeys = MediaColumnReferenceCatalog::visibleColumnKeysFromPresetColumns($visibleColumnConfigs);
        $postersColumnConfigs = [];
        if ($state->showsTitles) {
            $postersColumnConfigs = PostersViewColumns::compose(array_values(array_filter($visibleColumnConfigs, static fn(array $column): bool => ($column['enabled'] ?? true) !== false)));
            self::resolvePostersSort($state, $postersColumnConfigs);
        }

        // A sort the request named wins, then the preset's sort, then the saved default the
        // state already holds. The state is written here rather than returned, because every
        // caller queries with the state it passed in, and a range selection must read rows in
        // the order the table shows them.
        $presetSort = MediaColumnReferenceCatalog::presetSort($visibleColumnConfigs);
        if ($presetSort !== null && !$state->sortExplicit) {
            $state->sort = $presetSort['sort'];
            $state->dir = $presetSort['dir'];
        } elseif (!$state->sortExplicit && self::sortsByLeftOutColumn($state->sort, $presetColumns, $visibleColumnConfigs)) {
            $state->useDefaultSort();
        }

        // Task context is composed for this view without rewriting the selected preset.
        if ($state->taskResultJobId !== null) {
            $jobResult = $this->taskJobRepository->getById($state->taskResultJobId)->log($this->resultHandler, $contextMethod);
            if ($jobResult->isSuccess()) {
                $job = $jobResult->getValue();
                // The run's own columns, layout and words, so an older run keeps its shape
                // after the task changes.
                $resultSnapshot = TaskResultSnapshot::ofJob($job, $this->taskRegistry->get($job->taskKey)?->getResultSnapshot());
                $resolvedResultColumns = $this->taskResultColumns->forJob($job);
                $taskResultColumns = $this->taskResultColumns->toPresetColumnsFor($resolvedResultColumns);
                $finderWording = $resultSnapshot->finderWording();
                $visibleColumnConfigs = $this->resultLayoutComposer->compose(
                    $visibleColumnConfigs,
                    $taskResultColumns,
                    $resultSnapshot->layout,
                    $finderWording,
                    $state->showTaskContextColumns,
                );
                $state->taskResultColumns = TaskResultColumnSql::forRun($job->id, $resolvedResultColumns, $finderWording !== null);
                $state->taskResultListsRemovedFiles = $resultSnapshot->listsRemovedFiles;
                // A run whose layout names a sort opens with it, unless the reader chose one.
                $runSort = $resultSnapshot->defaultSort();
                if ($runSort !== null && !$state->sortExplicit && $state->taskResultColumns->has(Cast::toString(TaskResultFields::fieldOfKey($runSort[0])))) {
                    [$state->sort, $state->dir] = $runSort;
                }
                $taskResultContext = $this->taskResultContext($job, $resultSnapshot, $resolvedResultColumns);
                $visibleColumnKeys = [];
                foreach ($visibleColumnConfigs as $config) {
                    if (($config['enabled'] ?? true) !== false) {
                        $visibleColumnKeys[] = Cast::toString($config['key'] ?? '');
                    }
                }
            }
        }

        // The folders' order is a column the headers show that a folder has one value of.
        if ($state->folderSort !== '' && ($state->view !== 'folder' || $state->showsTitles || !in_array($state->folderSort, $visibleColumnKeys, true) || !FolderColumnValues::canSort($state->folderSort))) {
            $state->folderSort = '';
        }

        // A result column sorts only on the results view of a run that recorded it. Any other
        // view reads the sort as unnamed, so the column preset's sort or the saved default
        // applies.
        $resultSortField = TaskResultFields::fieldOfKey($state->sort);
        if ($resultSortField !== null && !($state->taskResultColumns?->has($resultSortField) ?? false)) {
            $state->useDefaultSort();
            if ($presetSort !== null) {
                $state->sort = $presetSort['sort'];
                $state->dir = $presetSort['dir'];
            }
        }

        // A remembered choice, a link, or an open tab can name a style preset that is gone. It
        // draws nothing, and the toolbar would show its id.
        if ($state->activeStylePresetIds !== ['__all__']) {
            $styleIds = array_map(static fn(UiPreset $preset): string => (string) $preset->id, $stylePresetState['presets'] ?? []);
            $state->activeStylePresetIds = array_values(array_intersect($state->activeStylePresetIds, $styleIds));
        }

        // Build the style evaluator from active presets, see ActiveStylePresets.
        $styleEvaluator = $this->styleEvaluatorFactory->create(ActiveStylePresets::of($stylePresetState['presets'] ?? [], $state->activeStylePresetIds));

        $tempFilterResult = $this->tempFilterRuleParser->parseWithErrors($state->tempFiltersRaw);

        return Result::successWithArray([
            'resolved_column_preset_id' => $resolvedColumnPresetId,
            'column_draft'              => $columnDraft === '' ? '' : $state->columnDraft,
            'posters_column_configs'     => $postersColumnConfigs,
            'resolved_filter_preset_id' => $resolvedFilterPresetId,
            // Ad-hoc rules from ?temp_filters=. Carried on the context because the context
            // is what every MediaFilterRuleResolver call site already receives, so the
            // temporary rules reach the tree/subfolder/all-ids paths without new plumbing.
            'temp_filter_rules'         => $tempFilterResult['rules'],
            'temp_filter_errors'        => $tempFilterResult['errors'],
            'column_presets'            => $columnPresetState['presets'] ?? [],
            'filter_presets'            => $filterPresetState['presets'] ?? [],
            'style_presets'             => $stylePresetState['presets'] ?? [],
            'active_style_preset_ids'   => $state->activeStylePresetIds,
            'style_evaluator'           => $styleEvaluator,
            'visible_column_configs'    => $visibleColumnConfigs,
            'visible_column_keys'       => $visibleColumnKeys,
            'column_metadata'           => array_values(MediaTableMetadata::columns()),
            'task_result_context'       => $taskResultContext ?? null,
            'column_preset_notice'      => $columnPresetNotice,
        ], 'Media table context resolved.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * What the Posters view sorts by: the column the request names while the headers show it, then
     * the column the preset sorts by, then the title.
     *
     * @param list<array<string, mixed>> $columns the preset's shown columns
     */
    private static function resolvePostersSort(MediaQueryState $state, array $columns): void
    {
        $own = [TitleColumnValues::TITLE_COLUMN, 'asc'];
        foreach ($columns as $column) {
            $key = Cast::toString($column['key'] ?? '');
            if (!TitleColumnValues::canSort($key)) {
                continue;
            }
            if ($key === $state->postersSort) {
                return;
            }
            $direction = Cast::toString($column['sort'] ?? '');
            if ($direction === 'asc' || $direction === 'desc') {
                $own = [$key, $direction];
            }
        }
        [$state->postersSort, $state->postersDirection] = $own;
    }

    /**
     * Builds the results strip from the run's stored counters.
     * It also carries the run's recorded values as the condition group the builders offer.
     *
     * @param array<int, array{key: string, label: string, type: string, scope: string}> $resultColumns
     * @return array<string, mixed>
     */
    private function taskResultContext(TaskJob $job, TaskResultSnapshot $resultSnapshot, array $resultColumns): array
    {
        $definition = $this->taskRegistry->get($job->taskKey);
        $definitionArray = $definition?->toArray() ?? [];
        $newer = $this->taskJobRepository->newerCompletedForScope($job)->log($this->resultHandler, __METHOD__);
        $profile = $resultSnapshot->profile;
        $blocked = $this->taskFileHistoryRepository->blockedCountsForJobs([$job->id], $definition?->getClassName() ?? '')->log($this->resultHandler, __METHOD__);
        $staged = $this->stagedOutputs->countsByJob([$job->id])->log($this->resultHandler, __METHOD__);

        return [
            'job_id' => $job->id,
            'task_key' => $job->taskKey,
            'task_label' => $this->taskResultColumns->labelForTaskKey($job->taskKey),
            'run_at' => $job->finishedAt ?? $job->startedAt ?? $job->createdAt,
            'outcomes' => $this->taskResultPresenter->outcomesForJob(
                $job,
                $profile,
                $resultSnapshot->wording,
                $staged->isSuccess() ? ($staged->getValue()[$job->id] ?? 0) : 0,
                $blocked->isSuccess() ? ($blocked->getValue()[$job->id] ?? null) : null,
            ),
            'match_count' => $job->resultMatched,
            'is_finder' => $profile === TaskResultProfile::Finder,
            'result_words' => $resultSnapshot->wording->resultWords(),
            'newer_job_id' => $newer->isSuccess() ? $newer->getValue() : null,
            'can_retry' => $definition !== null && !JobLifecycle::isUnfinishedStatus($job->status),
            'writes_files' => (bool) ($definitionArray['writes_files'] ?? false),
            'condition_group' => $this->taskResultColumns->conditionGroupFor($resultColumns, $resultSnapshot->finderWording()),
            'result_tasks' => $this->resultTasks($definition),
            'keeps_folder_names' => $job->taskKey === $this->taskRegistry->keyFor(TitleFolderReport::class),
        ];
    }

    /**
     * The tasks a run's results view offers for the rows a user picks, each with its key, label
     * and icon. A class the registry no longer holds is left out.
     *
     * @return list<array{key: string, label: string, icon: string}>
     */
    private function resultTasks(?TaskDefinition $definition): array
    {
        $tasks = [];
        foreach ($definition?->getResultTasks() ?? [] as $class) {
            $task = $this->taskRegistry->forClass($class);
            if ($task !== null) {
                $tasks[] = ['key' => $task->getKey(), 'label' => $task->getLabel(), 'icon' => $task->getIcon()];
            }
        }

        return $tasks;
    }

    /**
     * Applies the optional field operand overlay after active preset and temporary rules
     * have been resolved. This mutates only the request context, never a column preset.
     *
     * @param array<string, mixed> $context
     * @param array<int, array<string, mixed>> $rules
     * @return array<string, mixed>
     */
    public function applyComparisonColumns(array $context, array $rules, bool $enabled): array
    {
        if (!$enabled) {
            return $context;
        }
        /** @var list<array<string, mixed>> $configs */
        $configs = is_array($context['visible_column_configs'] ?? null)
            ? array_values($context['visible_column_configs'])
            : [];
        $configs = $this->resultLayoutComposer->withComparisonColumns($configs, $rules);
        $context['visible_column_configs'] = $configs;
        $context['visible_column_keys'] = MediaColumnReferenceCatalog::visibleColumnKeysFromPresetColumns($configs);
        return $context;
    }

    /**
     * The default Also Show mode of the filter preset with this id. Show All and an unknown id
     * have none, which is Matching files.
     *
     * @param list<UiPreset> $presets
     */
    private function filterPresetAdditionalFiles(array $presets, string $presetId): AdditionalFiles
    {
        foreach ($presets as $preset) {
            if ((string) $preset->id === $presetId) {
                return $preset->additionalFiles();
            }
        }

        return AdditionalFiles::MatchingFiles;
    }

    /** The sentence the Media Table shows over a column preset whose stored columns cannot be read. */
    public static function unreadableColumnPresetNotice(string $presetName): string
    {
        return sprintf(
            NameMark::fromStars('The column preset "%s" could not be read, so the table shows *Built-In Columns* instead. Choose another')
            . NameMark::fromStars(' preset in the *Columns* menu, or choose the columns you want and save them as "%s" again.'),
            $presetName,
            $presetName,
        );
    }

    /**
     * @param list<UiPreset> $presets
     */
    private function resolvePresetById(array $presets, string $presetId): UiPreset
    {
        foreach ($presets as $preset) {
            if ((string) $preset->id === $presetId) {
                return $preset;
            }
        }

        $first = $presets[0] ?? null;
        if ($first !== null) {
            return $first;
        }

        // Fallback: return a synthetic default preset.
        return new UiPreset(
            id       : 0,
            type     : 'column',
            name     : MediaTableMetadata::BUILT_IN_COLUMN_PRESETS[MediaTableMetadata::SIMPLE_COLUMN_PRESET_ID],
            isSystem : true,
            isHidden : false,
            config   : MediaColumnReferenceCatalog::defaultColumnConfigs(),
            createdAt: '',
            updatedAt: '',
        );
    }

    /** @return Result<null> */
    private function applyWorkFolderScope(MediaQueryState $state, string $contextMethod): Result
    {
        $idsResult = $this->libraryRepository->listHiddenLibraryIds()->log($this->resultHandler, $contextMethod);
        if ($idsResult->isFailure()) {
            return $idsResult;
        }
        WorkFolderScope::apply($state, $idsResult->getValue());

        /** @var Result<null> */
        return Result::success(NameMark::fromStars('*Work folder* scope applied.'), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Builds the filterLookupData payload for the frontend bootstrap.
     *
     * @param array<int, array<string, mixed>> $libraries
     * @param array<string, array<int, string>>|null $tagMapsByType Pre-loaded per-type tag maps.
     * @param array<string, array<int, string>>|null $cfMapsByType Pre-loaded per-type custom-format maps.
     * @return array<string, list<array<string, mixed>>>
     */
    public function buildFilterLookupData(array $libraries, ?array $tagMapsByType = null, ?array $cfMapsByType = null): array
    {
        if ($tagMapsByType === null) {
            $r = $this->mediaManagerLookupRepository->loadTagMapsByType();
            $tagMapsByType = $r->isSuccess() ? $r->getValue() : [];
        }
        if ($cfMapsByType === null) {
            $r = $this->mediaManagerLookupRepository->loadCustomFormatMapsByType();
            $cfMapsByType = $r->isSuccess() ? $r->getValue() : [];
        }

        $foldersByLibraryId = [];
        $pathsResult = $this->libraryRepository->listLibrariesWithPaths();
        if ($pathsResult->isSuccess()) {
            foreach ($pathsResult->getValue() as $libWithPaths) {
                $libId = Cast::toInt($libWithPaths['id'] ?? 0);
                $paths = is_array($libWithPaths['paths'] ?? null) ? $libWithPaths['paths'] : [];
                $foldersByLibraryId[$libId] = array_map(
                    static fn($p): array => [
                        'id'   => Cast::toInt(is_array($p) ? ($p['id'] ?? 0) : 0),
                        'path' => Cast::toString(is_array($p) ? ($p['path'] ?? '') : ''),
                    ],
                    $paths,
                );
            }
        }

        $libs = [];
        // The Library Folder field's list, each folder by its id and path, under its library's name.
        $libraryFolders = [];
        foreach ($libraries as $lib) {
            if (isset($lib['id'], $lib['name'])) {
                $libId = Cast::toInt($lib['id']);
                $folders = $foldersByLibraryId[$libId] ?? [];
                $libs[] = [
                    'id'         => $libId,
                    'name'       => Cast::toString($lib['name']),
                    'root_paths' => array_column($folders, 'path'),
                    'folders'    => $folders,
                ];
                foreach ($folders as $folder) {
                    $libraryFolders[] = ['id' => $folder['id'], 'name' => $folder['path'], 'library_id' => $libId, 'group' => Cast::toString($lib['name'])];
                }
            }
        }

        $titleTags = [];
        $archivedTitleTags = [];
        if ($this->titleTagRepository !== null) {
            $titleTagResult = $this->titleTagRepository->listAssignable();
            if ($titleTagResult->isSuccess()) {
                foreach ($titleTagResult->getValue() as $titleTag) {
                    $titleTags[] = [
                        'id' => $titleTag->tagKey,
                        'name' => $titleTag->label,
                        'color' => $titleTag->color ?? '',
                        'icon' => $titleTag->icon ?? '',
                    ];
                }
            }
            $archivedResult = $this->titleTagRepository->listArchived();
            if ($archivedResult->isSuccess()) {
                foreach ($archivedResult->getValue() as $titleTag) {
                    $archivedTitleTags[] = ['id' => $titleTag->tagKey, 'name' => $titleTag->label];
                }
            }
        }

        return [
            'libraries'              => $libs,
            'library_folders'        => $libraryFolders,
            'title_tags'             => $titleTags,
            // A stored rule and a link may hold an archived tag, which no menu offers.
            'archived_title_tags'    => $archivedTitleTags,
            'mediamanager_tags'           => $this->dedupeLookupNames($tagMapsByType),
            'mediamanager_custom_formats' => $this->dedupeLookupNames($cfMapsByType),
        ];
    }

    /**
     * Flattens per-type lookup maps into a single de-duplicated, naturally sorted
     * list of `['name' => …]` entries for the builder dropdowns. Names are the
     * rule-value currency for tags/custom-formats (remote ids collide across
     * instance types), so a name shared by radarr and sonarr appears once and
     * intentionally matches both.
     *
     * @param array<string, array<int, string>> $mapsByType
     * @return list<array<string, string>>
     */
    private function dedupeLookupNames(array $mapsByType): array
    {
        $seen = [];
        $names = [];
        foreach ($mapsByType as $map) {
            foreach ($map as $name) {
                $trimmed = trim($name);
                if ($trimmed === '') {
                    continue;
                }
                $key = mb_strtolower($trimmed, 'UTF-8');
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $names[] = $trimmed;
            }
        }

        usort($names, 'strnatcasecmp');

        return array_map(static fn(string $name): array => ['name' => $name], $names);
    }
}
