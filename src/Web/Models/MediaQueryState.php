<?php

declare(strict_types=1);

namespace App\Web\Models;

use App\Config\SettingsRegistry;
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;
use App\MediaTable\Fields\FilterValueParser;
use App\MediaTable\Fields\MediaTableMetadata;
use App\MediaTable\Presets\AdditionalFiles;
use App\MediaTable\Presets\MediaControlRegistry;
use App\Web\Http\Request;
use App\Web\Query\FilterMembership;
use App\Web\Query\TaskResultColumnSql;

class MediaQueryState
{
    public string $q;
    public string $type;
    /** The sort key, which a request without one reads as the path, as normalizeSortKey() does. */
    public string $sort = 'file.file_path';
    public string $dir;
    /**
     * True when the request named its own `sort`. When false, $sort and $dir hold the
     * saved default and the active column preset's sort may replace them
     * ({@see \App\Web\Services\MediaTableContextResolver}).
     */
    public bool $sortExplicit = false;
    /**
     * True when text sorts by {@see \App\Core\Database\NaturalCollation}, from
     * `ui.table_natural_sort`. It is never parsed from the request, and it is absent from
     * {@see self::cacheKey()}, because it orders rows rather than choosing them.
     */
    public bool $naturalSort = false;
    public int $page;
    public ?int $perPage;
    public string $view;
    /**
     * Whether the chosen view is Posters. The request then reads as Folder view in every statement,
     * so a selection, a copy, and a task are what Folder view makes of them, and only the table's
     * own rows are titles. Inside a title they are its files, see
     * {@see \App\Web\Services\TitleCards::showsTitles()}.
     */
    public bool $postersView = false;
    /** Whether this request's rows are titles. {@see \App\Web\Services\MediaTableService} sets it. */
    public bool $showsTitles = false;
    /**
     * The test that a file waits for the value the table sorts by, which the order puts after every
     * other file, or null while no file waits for it. {@see \App\Web\Services\MediaTableService} sets
     * it, see {@see \App\Web\Query\WaitingMediaInfo}.
     */
    public ?string $waitingSortSql = null;
    /**
     * The key of the column the Posters view sorts by, apart from the sort of the other views. Empty
     * in a request that names none, until {@see \App\Web\Services\MediaTableContextResolver} takes
     * the column preset's own.
     */
    public string $postersSort = '';
    public string $postersDirection = 'asc';
    /** Whether the page that asks shows titles in this sort already, so it does not wait for newer values. */
    public bool $postersSortHeld = false;
    /**
     * The key of the column Folder view's folders are in the order of, apart from the sort of the
     * files in each. Empty for folders by name, as the page opens.
     */
    public string $folderSort = '';
    public string $folderDirection = 'asc';
    /** Whether the page that asks shows folders in this order already, so it does not wait for newer values. */
    public bool $folderSortHeld = false;
    /** What the order of the folders depends on, which {@see \App\Web\Query\FolderSetMaterializer} writes. */
    public string $folderSetKey = '';
    /** Whether this worker holds the folders in that order, which the same class writes. */
    public bool $folderSetHeld = false;
    /** The column preset of the Posters view, which its headers are. */
    public ?string $postersColumnPresetId = null;
    public string $path;
    /** @var int[] Active library IDs (multiple can be active at once). Empty array means all libraries. */
    public array $activeLibraryIds = [];
    /**
     * The work folder this request shows alone, from `work_folder_id`. It replaces the
     * library scope, and {@see \App\Web\Services\MediaTableContextResolver} drops an id
     * that names no work folder.
     */
    public ?int $workFolderId = null;
    /**
     * The work folders whose files this request hides. Only
     * {@see \App\Web\Services\MediaTableContextResolver} sets it, and it is never parsed
     * from the request. Empty on an install with no work folders, so the table's SQL is
     * unchanged there.
     *
     * @var list<int>
     */
    public array $hiddenLibraryIds = [];
    public ?string $filterPresetId;
    public ?string $columnPresetId;
    /**
     * The tab's unsaved change to the column preset's columns, in the form
     * {@see \App\MediaTable\Presets\ColumnDraft} reads, or '' for the preset as saved.
     */
    public string $columnDraft = '';
    /** @var string[] Active style preset ids (multiple can be active at once). */
    public array $activeStylePresetIds = [];
    public ?int $taskResultJobId = null;
    /**
     * The recorded values of the run a results view shows, which its result columns sort
     * and its result rules filter by. Only {@see \App\Web\Services\MediaTableContextResolver}
     * sets it, from the run's own columns, and it is null on any other view, where a result
     * rule matches nothing. A copy that drops $taskResultJobId keeps it, because its
     * rows still sort by the run.
     */
    public ?TaskResultColumnSql $taskResultColumns = null;
    /**
     * Whether the run a results view shows lists the files it settled, those gone from the
     * library included. Only {@see \App\Web\Services\MediaTableContextResolver} sets it,
     * from the run's snapshot. Read it through {@see listsRemovedFiles()}, which also needs
     * the job.
     */
    public bool $taskResultListsRemovedFiles = false;
    public string $mode;
    /**
     * The raw `temp_filters` parameter, a JSON array of ad-hoc filter rules carried
     * verbatim so the view can echo it back into the form and the chip.
     * {@see \App\Web\Services\TempFilterRuleParser} decodes it and logs malformed input,
     * because this model is a plain data holder, and
     * {@see \App\Web\Services\MediaFilterRuleResolver} merges it into $filterRules.
     */
    public string $tempFiltersRaw = '';
    /** View-local projection of both operands used by active field comparisons. */
    public bool $showComparisonColumns = false;
    /** Current task context is visible unless this result view explicitly hides it. */
    public bool $showTaskContextColumns = true;
    /**
     * @var array<int, array<string, mixed>> Resolved from the active filter preset,
     * AND-merged with any temporary rules from $tempFiltersRaw. This is the single
     * rule list every consumer compiles, plans joins from, and fingerprints.
     */
    public array $filterRules = [];
    /**
     * Which files the table shows around its filter's matches, from `additional_files`. It changes
     * nothing until {@see self::additionalFilesApplies()} is true.
     */
    public AdditionalFiles $additionalFiles = AdditionalFiles::MatchingFiles;
    /**
     * False only for a full page load that names no `additional_files`. The resolved filter preset's
     * default then replaces $additionalFiles ({@see \App\Web\Services\MediaTableContextResolver}).
     * A partial fetch with no `additional_files` means Matching files.
     */
    public bool $additionalFilesExplicit = true;

    /**
     * The membership an Also Show mode statement tests in place of the filter. Only
     * {@see self::withFilterMembership()} sets it, on a copy whose filter rules, search and
     * task results are empty, so every statement builder sees an unfiltered table plus this
     * one condition.
     */
    public ?FilterMembership $filterMembership = null;

    /**
     * How many files the request matches, once the flat view's count knows it, or null before.
     * {@see \App\Web\Repositories\MediaTableRepository::fetchRows()} sets it, and
     * {@see \App\Web\Query\MediaTableIndexHints::filterSeekIndex()} reads it to choose between
     * the filter's own index and the sort's. It is absent from {@see self::cacheKey()}, because
     * it changes which index a statement reads rather than which rows match.
     */
    public ?int $countedRows = null;

    /**
     * The index of the rule that matches the fewest files, when the filter has several rules
     * and one of them matches few enough to seek, or null when none does or nothing has asked.
     * {@see \App\Web\Repositories\MediaTableRepository::fetchRows()} sets it from the counts of
     * {@see \App\Web\Query\MediaTableQueryBuilder::buildRuleSeekCounts()}, because the count of
     * a whole filter does not bound what one of its rules matches. It is absent from
     * {@see self::cacheKey()} for the reason {@see self::$countedRows} is.
     */
    public ?string $narrowestRuleIndex = null;

    /**
     * The state whose whole WHERE finds the matches {@see self::$filterMembership} widens.
     * It is set together with the membership and null without one.
     */
    public ?self $membershipMatchState = null;

    /**
     * True when the path scope is a tree folder being expanded rather than where the table
     * looks. Whole title then finds a title's matches outside that folder, because the
     * tree's scope is its root. Only the tree's fetches set it.
     */
    public bool $pathIsTreeExpansion = false;

    /**
     * Restricts the rows to the files of every title with a file under this path, and to the
     * untitled files under it. Only {@see self::filterMatchState()} sets it, for a tree
     * expansion in Whole title, and it is never parsed from the request.
     */
    public ?string $titleExtentPath = null;

    /**
     * When true, path-scoped queries return only direct children of the path rather than
     * all descendants. It is set programmatically and never parsed from the request.
     */
    public bool $directChildrenOnly = false;

    /**
     * When set, a path-scoped query returns only the files directly in these folders, for a
     * tree's Expand All that stopped partway. It is set programmatically and never parsed from
     * the request.
     *
     * @var list<string>|null
     */
    public ?array $directories = null;

    /**
     * When true, calculated-field derived rollups are joined as per-connection TEMP
     * tables instead of inline GROUP BY subqueries. Only
     * {@see \App\Web\Query\CalculatedRollupMaterializer} sets it, after creating those
     * tables for this request. It is never parsed from the request, and it is absent from
     * {@see self::cacheKey()} because it changes how rows are computed rather than which
     * rows match.
     */
    public bool $useMaterializedCalcRollups = false;

    /**
     * Filter units whose matching `media_files` keys this request read into a TEMP table,
     * as fingerprint to table name. Only {@see \App\Web\Query\FilterSetMaterializer} sets
     * it, after creating those tables. It is never parsed from the request, and it is
     * absent from {@see self::cacheKey()} for the reason
     * {@see self::$useMaterializedCalcRollups} is: it picks a query plan rather than a row
     * set.
     *
     * @var array<string, string>
     */
    public array $materializedFilterSets = [];

    /**
     * Whether the search finds few files, so a page of rows reads the files the search may find
     * from indexes, {@see \App\Web\Query\MediaTableSearchCandidates}, rather than walking the
     * table's order until a page is full. Only {@see \App\Web\Repositories\SearchFileEstimate}
     * sets it, from the request's search and the database. Like {@see self::$materializedFilterSets},
     * it is never parsed from the request and is absent from {@see self::cacheKey()}, because it
     * picks a query plan rather than a row set.
     */
    public bool $searchFindsFewFiles = false;

    /** @var list<int>|null File ids selected by the flat sort index for this request. */
    public ?array $sortedPageIds = null;

    /**
     * The only files this request's rows may be, read in the table's order with no count and
     * no folder rows, or null for every file the table matches. A copy of the selected rows
     * sets it. It is never parsed from the request, and like {@see self::$sortedPageIds} it is
     * absent from {@see self::cacheKey()}.
     *
     * @var list<int>|null
     */
    public ?array $onlyFileIds = null;

    /**
     * Whether this request's path scope names a live file rather than a directory, which
     * decides the directory band the folder group queries seek. True means one file and no
     * descendants, so the band is an equality on the file's parent directory. False means
     * the scope is a directory, so the band is a range over its subtree. Null means
     * unresolved, and the queries then emit no band and keep the plan they had.
     *
     * Only {@see \App\Web\Repositories\FolderInterleavedPaginator} sets it, from
     * {@see \App\Web\Query\FolderGroupQueryBuilder::buildPathScopeShapeQuery()}, and it is
     * never parsed from the request. Like {@see self::$useMaterializedCalcRollups} it is
     * absent from {@see self::cacheKey()}, because it picks a query plan rather than a row
     * set and two requests differing only here share one cached count.
     */
    public ?bool $pathScopeIsFile = null;

    /**
     * The row total the canvas grid already holds, sent back with each block it fetches so
     * the flat view reports it rather than counting the filtered set again. It is null on a
     * request that is neither HTMX nor XHR, and for a non-positive value.
     *
     * It is a request parameter, unlike the plan flags above, and
     * {@see \App\Web\Repositories\MediaTableRepository::fetchRows()} is the only reader.
     * It is absent from {@see self::cacheKey()}, because it changes what a request reports
     * rather than which rows match, and the folder view's cached group count never
     * consults it.
     */
    public ?int $knownTotalRows = null;

    /**
     * Whether a Folder view page that renders lists its folders before the view is counted when
     * no count of it is kept. The page then reports that it was not counted, and the grid's next
     * request for rows carries no total, so it counts the view and keeps the count, see
     * {@see \App\Web\Repositories\FolderInterleavedPaginator::fetch()}. Only a table that renders
     * sets it, and it is absent from {@see self::cacheKey()} for the reason knownTotalRows is.
     */
    public bool $countsAfterPage = false;

    /**
     * Work the request leaves for after its answer is sent, or null: the first block of a Flat view
     * that keeps its order sets the build of that order here when none is ready, so the block is
     * read as before and the next block reads the order, see {@see \App\Web\Query\KeptFlatOrders::keep()}, and a
     * block far down the Folder view sets the fill of the kept folders here when they are not filled, see
     * {@see \App\Web\Query\FolderStructureKeeper::fillAfterAnswer()}. The
     * controller that answers hands it to {@see \App\Web\Http\Response::afterSend()}. It is absent
     * from {@see self::cacheKey()}, because it changes no row the request shows.
     *
     * @var (\Closure(): void)|null
     */
    public ?\Closure $afterAnswer = null;

    public static function fromRequest(Request $request): self
    {
        $self = new self();
        $self->q = trim($request->getStringQuery('q', ''));
        $self->type = self::normalizeType($request->getStringQuery('type', 'all'));
        $self->sort = MediaTableMetadata::normalizeSortKey($request->getStringQuery('sort', SettingsRegistry::defaultFor('ui.default_sort_field')));
        $self->sortExplicit = trim($request->getStringQuery('sort', '')) !== '';

        $self->dir = strtolower($request->getStringQuery('dir', SettingsRegistry::defaultFor('ui.default_sort_direction'))) === 'asc' ? 'asc' : 'desc';
        $self->page = max($request->getIntQuery('page', 1), 1);

        $self->chooseView(self::normalizeView($request->getStringQuery('view', 'flat')));
        $self->postersSort = trim($request->getStringQuery('posters_sort', ''));
        $self->postersDirection = strtolower($request->getStringQuery('posters_dir', 'asc')) === 'desc' ? 'desc' : 'asc';
        $self->folderSort = trim($request->getStringQuery('folder_sort', ''));
        $self->folderDirection = strtolower($request->getStringQuery('folder_dir', 'asc')) === 'desc' ? 'desc' : 'asc';
        $self->folderSortHeld = $request->getStringQuery('folder_sort_held', '') === '1';
        $self->postersSortHeld = $request->getStringQuery('posters_sort_held', '') === '1';
        $self->path = PathNormalizer::toUnix(trim($request->getStringQuery('path', '')));

        $libraryIdsRaw = trim($request->getStringQuery('library_ids', ''));
        $self->activeLibraryIds = ($libraryIdsRaw !== '' && $libraryIdsRaw !== '__all__' && $libraryIdsRaw !== '__none__')
            ? array_values(array_filter(
                array_map(static fn(string $id): int => (int) trim($id), explode(',', $libraryIdsRaw)),
                static fn(int $id): bool => $id > 0,
            ))
            : [];

        $filterPresetId = trim($request->getStringQuery('filter_preset_id', ''));
        $filterPresetId = self::normalizePresetIdentifier($filterPresetId);
        $self->filterPresetId = $filterPresetId !== '' ? $filterPresetId : null;

        $columnPresetId = self::normalizePresetIdentifier(trim($request->getStringQuery('column_preset_id', '')));
        $self->columnPresetId = $columnPresetId !== '' ? $columnPresetId : null;
        $postersColumnPresetId = self::normalizePresetIdentifier(trim($request->getStringQuery('posters_column_preset_id', '')));
        $self->postersColumnPresetId = $postersColumnPresetId !== '' ? $postersColumnPresetId : null;
        $self->columnDraft = trim($request->getStringQuery('column_draft', ''));

        $stylePresetIdsRaw = strtolower(trim($request->getStringQuery('style_preset_ids', '')));
        if ($stylePresetIdsRaw === '__all__') {
            $self->activeStylePresetIds = ['__all__'];
        } elseif ($stylePresetIdsRaw !== '' && $stylePresetIdsRaw !== '__none__') {
            $self->activeStylePresetIds = array_values(array_filter(
                array_map(static fn(string $id): string => self::normalizePresetIdentifier(trim($id)), explode(',', $stylePresetIdsRaw)),
                static fn(string $id): bool => $id !== '',
            ));
        } else {
            $self->activeStylePresetIds = [];
        }

        $taskResultJobId = $request->getIntQuery('task_result_job_id', 0);
        $self->taskResultJobId = $taskResultJobId > 0 ? $taskResultJobId : null;

        $workFolderId = $request->getIntQuery('work_folder_id', 0);
        $self->workFolderId = $workFolderId > 0 ? $workFolderId : null;

        $self->tempFiltersRaw = trim($request->getStringQuery('temp_filters', ''));
        $self->additionalFiles = AdditionalFiles::fromRequestValue($request->getStringQuery('additional_files', ''));
        $self->showComparisonColumns = $request->getStringQuery('show_comparison_columns', '') === '1';
        $self->showTaskContextColumns = $request->getStringQuery('hide_task_context', '') !== '1';

        // The table pages in blocks of the grid's size, which the grid fetches as it scrolls.
        $self->mode = 'virtual';
        $self->perPage = MediaTableMetadata::GRID_BLOCK_ROWS;

        // The total the grid already holds, accepted only from the fetch that holds one.
        // Every first render of the table is a server-rendered shell swap, which recomputes
        // the total and resets the grid, so a block of page one carries the held total like
        // any other block. A non-positive value is no answer.
        //
        // Only the grid's block fetch adds the parameter, and it sets X-Requested-With, so
        // requiring it, or HX-Request, makes a bookmarked or hand-edited full-page URL unable
        // to pin the total at a value of its own choosing.
        $knownTotalRows = $request->getIntQuery('known_total_rows', 0);
        $isPartialRequest = $request->isHtmx()
            || strtolower((string) $request->getHeader('X-Requested-With', '')) === 'xmlhttprequest';
        $self->knownTotalRows = ($isPartialRequest && $knownTotalRows > 0)
            ? $knownTotalRows
            : null;

        return $self;
    }

    /**
     * Programmatic unpaged state for independently-owned filter rules such as
     * Auto Tagging rules.
     *
     * @param array<int, array<string, mixed>> $filterRules
     */
    public static function forFilterRules(array $filterRules): self
    {
        $self = new self();
        $self->q = '';
        $self->type = 'all';
        $self->sort = 'file.file_path';
        $self->dir = 'asc';
        $self->page = 1;
        $self->perPage = null;
        $self->view = 'flat';
        $self->path = '';
        $self->filterPresetId = null;
        $self->columnPresetId = null;
        $self->mode = 'paged';
        $self->filterRules = $filterRules;

        return $self;
    }

    /**
     * The Folder view as the Media page first opens it, with every library, no filter preset, and
     * no search, as {@see \App\MediaTable\Presets\MediaControlRegistry} defaults them. The work
     * folders and removed libraries still have to be hidden, see
     * {@see \App\Web\Services\WorkFolderScope::apply()}, before its {@see cacheKey()} is the
     * page's.
     */
    public static function folderViewDefault(): self
    {
        $self = self::forFilterRules([]);
        $self->sort = MediaTableMetadata::normalizeSortKey(SettingsRegistry::defaultFor('ui.default_sort_field'));
        $self->dir = strtolower(SettingsRegistry::defaultFor('ui.default_sort_direction')) === 'asc' ? 'asc' : 'desc';
        $self->chooseView('folder');
        $self->mode = 'virtual';
        $self->perPage = MediaTableMetadata::GRID_BLOCK_ROWS;

        return $self;
    }

    /**
     * Reads the sort as one the request did not name: the saved default, which the active
     * column preset's sort may then replace.
     */
    public function useDefaultSort(): void
    {
        $this->sort = MediaTableMetadata::normalizeSortKey(SettingsRegistry::defaultFor('ui.default_sort_field'));
        $this->dir = strtolower(SettingsRegistry::defaultFor('ui.default_sort_direction')) === 'asc' ? 'asc' : 'desc';
        $this->sortExplicit = false;
    }

    /**
     * Whether a filter rule, the search or a task's results narrow the table, which is what a
     * match is measured against. On a results view the run's result collection is the match.
     */
    public function filterNarrows(): bool
    {
        return $this->filterRules !== [] || $this->q !== '' || $this->taskResultJobId !== null;
    }

    /** Whether this request shows the files around its matches rather than the matches alone. */
    public function additionalFilesApplies(): bool
    {
        return $this->additionalFiles !== AdditionalFiles::MatchingFiles
            && $this->filterMembership === null
            && $this->filterNarrows();
    }

    /**
     * The state whose whole WHERE finds this request's matches: its filter, its search and
     * its scopes. A tree expansion in Whole title trades the folder for the extent of the
     * titles under it, so a title's match outside the folder still counts.
     */
    public function filterMatchState(): self
    {
        $match = clone $this;
        $match->filterMembership = null;
        $match->membershipMatchState = null;
        $match->sortedPageIds = null;
        if ($this->additionalFiles === AdditionalFiles::WholeTitle && $this->pathIsTreeExpansion && $this->path !== '') {
            $match->titleExtentPath = rtrim($this->path, '/');
            $match->path = '';
            $match->directChildrenOnly = false;
            $match->pathScopeIsFile = null;
        }

        return $match;
    }

    /**
     * A copy whose rules read the database's own tables rather than the TEMP tables this request
     * filled, the sets of {@see self::$materializedFilterSets} and the rollups of
     * {@see self::$useMaterializedCalcRollups}. It matches the same files, because each of those
     * picks a plan rather than a row set.
     */
    public function withoutTempTables(): self
    {
        $copy = clone $this;
        $copy->materializedFilterSets = [];
        $copy->useMaterializedCalcRollups = false;

        return $copy;
    }

    /**
     * A copy that tests `$membership` in place of the filter rules, the search and the task
     * results, which `$match` carries. The scopes stay, so the rows shown keep them. The
     * caller's state keeps its job, which the Result cells read.
     */
    public function withFilterMembership(FilterMembership $membership, self $match): self
    {
        $table = clone $this;
        $table->filterRules = [];
        $table->q = '';
        $table->taskResultJobId = null;
        $table->materializedFilterSets = [];
        $table->filterMembership = $membership;
        $table->membershipMatchState = $match;

        return $table;
    }

    /**
     * Whether the rows are a run's settled files, removed ones included, rather than live
     * files. Such a query has no `mf.deleted_at IS NULL` term, so it names no partial index.
     */
    public function listsRemovedFiles(): bool
    {
        return $this->taskResultJobId !== null && $this->taskResultListsRemovedFiles;
    }

    public function offset(): int
    {
        if ($this->perPage === null) {
            return 0;
        }

        return ($this->page - 1) * $this->perPage;
    }

    /**
     * Whether the WHERE reads only file, path, library and identity data with persistent invalidation.
     * Filter rules and context membership can read satellite tables whose writers do not invalidate counts.
     * Search reads title external ids that can change without invalidation.
     * Task result membership reads job results that have no count invalidation.
     */
    public function isPersistable(): bool
    {
        return $this->filterRules === []
            && $this->filterMembership === null
            && $this->q === ''
            && $this->taskResultJobId === null;
    }

    /**
     * Stable fingerprint of every field that drives MediaTableWhereBuilder::buildWhere()
     * for a non-paginated aggregate query, meaning a group count or group structure. That
     * is everything except page, perPage, sort and dir, which do not change which rows
     * match. Persistent counts and the worker memo both use this key.
     * Identical fingerprints describe the same total_files and total_dirs.
     */
    public function cacheKey(): string
    {
        $libraryIds = $this->activeLibraryIds;
        sort($libraryIds);

        $values = [
            // A folder count counts folders by their exact names. A count stored under another
            // rule has another key.
            'folders'              => 'exact',
            'view'                 => $this->view,
            'q'                    => $this->q,
            'path'                 => $this->path,
            'direct_children_only' => $this->directChildrenOnly,
            'directories'          => $this->directories,
            'type'                 => $this->type,
            'library_ids'          => $libraryIds,
            'work_folder_id'       => $this->workFolderId,
            'hidden_library_ids'   => $this->hiddenLibraryIds,
            'task_result_job_id'   => $this->taskResultJobId,
            'filter_rules'         => $this->filterRules,
            'title_extent_path'    => $this->titleExtentPath,
            'additional_files'       => $this->filterMembership === null ? null : [
                'mode'  => $this->filterMembership->mode->value,
                'match' => $this->membershipMatchState?->cacheKey(),
            ],
        ];
        return hash('sha256', Json::encodeValue($values) ?? serialize($values));
    }

    /**
     * The key a count or a set kept between requests is found under: {@see cacheKey()}, with the
     * times the filter's dates name at `$now` when a date names a time by how far it is from now,
     * such as `90 minutes ago` or `today`. Such a filter finds other files as time passes while no
     * table changes, so a result kept on change counts holds only while those times do, and a
     * count read before a time moved past some files is never shown after it.
     */
    public function keptKey(int $now): string
    {
        $times = self::timesFromNow([$this->filterRules, $this->membershipMatchState->filterRules ?? []], $now);

        return $times === [] ? $this->cacheKey() : $this->cacheKey() . ' at ' . implode(',', $times);
    }

    /**
     * The times the values of the rules name at `$now`, each that names a time by how far it is
     * from now, in the order the rules hold them.
     *
     * @param array<mixed> $rules
     * @return list<int>
     */
    private static function timesFromNow(array $rules, int $now): array
    {
        $times = [];
        foreach ($rules as $key => $value) {
            if ($key === 'values' && is_array($value)) {
                foreach ($value as $one) {
                    $time = is_string($one) ? FilterValueParser::timeFromNow($one, $now) : null;
                    if ($time !== null) {
                        $times[] = $time;
                    }
                }
            } elseif (is_array($value)) {
                array_push($times, ...self::timesFromNow($value, $now));
            }
        }

        return $times;
    }

    /**
     * The library ids this request is scoped to, which a cached count is stored under. A
     * work folder scope is its own id, and an empty list means every library.
     *
     * @return int[]
     */
    public function scopeLibraryIds(): array
    {
        return $this->workFolderId !== null ? [$this->workFolderId] : $this->activeLibraryIds;
    }

    /**
     * Applies a control value to the correct typed property by canonical key.
     *
     * It handles only persistent controls that map to MediaQueryState properties. The
     * load loop in applyUiSettingsToState() calls it.
     */
    public function applyControl(string $key, string $value): void
    {
        match ($key) {
            'view' => $this->chooseView(array_key_exists($value, MediaControlRegistry::VIEWS) ? $value : 'folder'),
            'column_preset' => $this->columnPresetId = $value !== '' ? $value : null,
            'posters_column_preset' => $this->postersColumnPresetId = $value !== '' ? $value : null,
            'filter_preset' => $this->filterPresetId = $value !== '' ? $value : null,
            'library' => $this->activeLibraryIds = ($value !== '' && $value !== '__all__' && $value !== '__none__')
                ? array_values(array_filter(
                    array_map(static fn(string $id): int => (int) trim($id), explode(',', $value)),
                    static fn(int $id): bool => $id > 0,
                ))
                : [],
            'styles' => match (true) {
                $value === '__all__' => $this->activeStylePresetIds = ['__all__'],
                $value !== '' && $value !== '__none__' => $this->activeStylePresetIds = array_values(array_filter(
                    array_map('trim', explode(',', $value)),
                    static fn(string $id): bool => $id !== '',
                )),
                default => $this->activeStylePresetIds = [],
            },
            default => null, // detail_visible has no state property
        };
    }

    /** The view the reader chose, which stays Posters inside a title. */
    public function viewName(): string
    {
        return $this->postersView ? 'posters' : $this->view;
    }

    private function chooseView(string $view): void
    {
        $this->postersView = $view === 'posters';
        $this->view = $this->postersView ? 'folder' : $view;
    }

    private static function normalizeType(string $type): string
    {
        $allowed = ['all', 'movie', 'episode', 'other'];
        $type = strtolower(trim($type));

        return in_array($type, $allowed, true) ? $type : 'all';
    }


    /**
     * The view an address names. `titles` is the Posters view's earlier name, which an address
     * kept in a bookmark or a note still holds, so it opens the Posters view.
     */
    private static function normalizeView(string $view): string
    {
        $view = strtolower(trim($view));
        if ($view === 'titles') {
            return 'posters';
        }

        return array_key_exists($view, MediaControlRegistry::VIEWS) ? $view : 'flat';
    }

    private static function normalizePresetIdentifier(string $rawId): string
    {
        $id = strtolower(trim($rawId));
        if ($id === '') {
            return '';
        }

        // Keep special/system IDs intact.
        if ($id === MediaTableMetadata::DEFAULT_FILTER_PRESET_ID
            || $id === MediaTableMetadata::DEFAULT_COLUMN_PRESET_ID
            || $id === MediaTableMetadata::SHOW_ALL_FILTER_PRESET_ID
            || isset(MediaTableMetadata::BUILT_IN_COLUMN_PRESETS[$id])
        ) {
            return $id;
        }

        $id = (string) preg_replace('/[^a-z0-9]/', '', $id);

        return $id;
    }
}
