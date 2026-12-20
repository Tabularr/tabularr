<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\MediaTableMetadata;
use App\MediaTable\Presets\AdditionalFiles;
use App\Tasks\Execution\Models\TaskResultWording;
use App\Web\Config\Icon;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\HeaderLabelResolver;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\LibraryAccessLink;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\PostersHeader;
use App\Web\Presenters\PostersSummary;
use App\Web\Presenters\ViewEscape;
use App\Web\Query\FolderColumnValues;
use App\Web\Services\MediaResultLayoutComposer;
use App\Web\Services\TitleCards;

/**
 * Media table partial.
 *
 * The shell of the Media Table in the flat, folder and tree views: the header `<table>` the
 * canvas grid reads its columns from, the grid's body box and canvas, and its first block of
 * rows as JSON, which `MediaGridRows` builds. In the Posters view the header holds what the titles
 * sort by, and the layer the cards stand in takes the canvas's place. The grid draws every row, so the table holds no
 * body rows.
 *
 * Variables injected by the controller:
 *
 * @param array $state Current page state (view, sort, dir, etc.).
 * @param array $meta Paging metadata (page, total_rows, etc.).
 * @param string[] $visibleColumnKeys
 * @param array $visibleColumnConfigs
 * @param array $columnMetadata
 * @param array<string, mixed>|null $gridBlock The canvas grid's first block of rows.
 * @param string $filterRefusal Why the filter could not be applied, or "". The table then has no rows.
 * @param string $filterNotice What part of the filter matches nothing, or "".
 * @param string $waitingNotice How many files the filter leaves out while Tabularr works out a value they wait for, or "".
 * @param string $styleNotice Which services the styles on the shown columns need, or "".
 * @param string $columnNotice Why the table shows the default columns in place of the chosen preset's, or "".
 */

/** @var array<string, mixed> $state */
$state = $state ?? [];
/** @var array<string, mixed> $meta */
$meta = $meta ?? ['page' => 1, 'total_rows' => 0, 'returned_rows' => 0, 'total_pages' => 1];
/** @var string[] $visibleColumnKeys */
// One authority for the built-in layout: the catalog that declares it.
$visibleColumnKeys = $visibleColumnKeys ?? MediaColumnReferenceCatalog::defaultColumnKeys();
/** @var list<array<string, mixed>> $visibleColumnConfigs */
$visibleColumnConfigs = $visibleColumnConfigs ?? [];
/** @var list<array<string, mixed>> $columnMetadata */
$columnMetadata = $columnMetadata ?? [];

// The first block of the canvas grid's rows, which the controller builds for every view, the
// tree view's root as a list of every row it shows.
/** @var array<string, mixed> $gridBlock */
$gridBlock = is_array($gridBlock ?? null) ? $gridBlock : ['rows' => []];

$filterRefusal = Cast::toString($filterRefusal ?? '');
$filterNotice = Cast::toString($filterNotice ?? '');
$waitingNotice = Cast::toString($waitingNotice ?? '');
$styleNotice = Cast::toString($styleNotice ?? '');
$columnNotice = Cast::toString($columnNotice ?? '');

/** @var array<string, array<string, mixed>> $metadataByKey */
$metadataByKey = [];
foreach ($columnMetadata as $column) {
    $key = Cast::toString($column['key'] ?? '');
    if ($key !== '') {
        $metadataByKey[$key] = $column;
    }
}

/** @var \App\Core\Utils\DateFormatter|null $dateFormatter */
$dateFormatter = $dateFormatter ?? null;

// Inside a title the Posters view shows the title's files as Folder view does.
$showsTitles = (bool) ($meta['shows_titles'] ?? false);
$chosenView = Cast::toString($state['view'] ?? 'flat');
$view = $chosenView === 'posters' && !$showsTitles ? 'folder' : $chosenView;
$postersCardSize = TitleCards::cardSize(Cast::toString($postersCardSize ?? ''));
$currentSort = Cast::toString($state['sort'] ?? 'created_at');
$currentDir = strtolower(Cast::toString($state['dir'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';

// Settings -> Media Table -> Pinned Columns, offered in the table's options menu too. With it
// off no header cell is pinned. A ViewRenderer global, see WebRuntimeBootstrapper.
$pinnedColumns = (bool) ($tablePinnedColumns ?? true);
$developmentMode = (bool) ($developmentMode ?? false);

/** @var array<string, array<string, mixed>> $columnConfigByKey */
$columnConfigByKey = [];
foreach ($visibleColumnConfigs as $config) {
    $key = Cast::toString($config['key'] ?? '');
    if ($key === '') {
        continue;
    }
    if (isset($columnConfigByKey[$key])) {
        continue;
    }
    $columnConfigByKey[$key] = $config;
}

// Header labels are qualified only when two visible columns would otherwise show the
// same word ("V:Format" beside "A:Format"), and a label the user typed is never
// touched. Resolved per render, never stored. See HeaderLabelResolver.
$headerLabels = (new HeaderLabelResolver())->resolve(
    array_values($visibleColumnKeys),
    $columnConfigByKey,
    $metadataByKey,
);

// The Posters view's headers are its fixed columns, then the column preset's, and its cards show
// no column.
/** @var list<array<string, mixed>> $postersColumnConfigs */
$postersColumnConfigs = $postersColumnConfigs ?? [];
$postersColumns = PostersHeader::of($postersColumnConfigs, $metadataByKey);

$allColumnsNowrap = true;
foreach ($columnConfigByKey as $cfg) {
    if (!empty($cfg['wrap'])) {
        $allColumnsNowrap = false;
        break;
    }
}

// The Also Show mode the rows were loaded in. It applies while a filter narrows the table, and
// the shell carries both facts for app/row-status and the Also Show mode control.
$filterNarrows = (bool) ($meta['filter_narrows'] ?? false);
$additionalFiles = $filterNarrows
    ? AdditionalFiles::fromRequestValue(Cast::toString($state['additional_files'] ?? ''))
    : AdditionalFiles::MatchingFiles;
$totalMatches = isset($meta['total_matches']) ? Cast::toInt($meta['total_matches']) : null;

// The summary text for the footer. It counts files, never the folder headers a folder view
// interleaves, and the live row updates keep the two counts current through their data attributes.
$totalFiles = Cast::toInt($meta['total_files'] ?? $meta['total_rows'] ?? 0);
// A Folder view page shown before its view was counted says so, and app/table-footer-count puts
// the count in its place when the grid's next request brings it.
$counted = ($meta['counted'] ?? true) !== false;
$summaryHtml = $view === 'tree'
    ? 'Folder Tree'
    : ($showsTitles ? PostersSummary::html(Cast::toInt($meta['total_rows'] ?? 0), $totalFiles, Cast::toInt($meta['untitled_files'] ?? 0), $filterNarrows, $state)
        : (!$counted ? '<span data-footer-count="pending">Tabularr is counting the files.</span>'
            : 'Showing <strong data-footer-files="total">' . ViewEscape::escape(CountFormatter::format($totalFiles)) . '</strong>'
            . ' <span data-footer-files="noun">' . ViewEscape::escape(CountFormatter::noun($totalFiles, 'file', 'files')) . '</span>'));
// An Also Show mode shows files around the matches, so the footer also says how many matched,
// and the live row updates keep that count current too. On a results view the matches are the
// run's recorded files, which include files its header does not count as findings.
if ($view !== 'tree' && $totalMatches !== null) {
    $summaryHtml .= ', <strong data-footer-matches>' . ViewEscape::escape(CountFormatter::format($totalMatches)) . '</strong>'
            . (is_array($task_result_context ?? null) ? ' in the results' : ' matching');
}
?>
<?php if ($filterRefusal !== ''): ?>
    <?= Callout::html(
        ViewEscape::escape($filterRefusal),
        CalloutTone::Danger,
        Icon::StatusError,
        small: true,
        attributes: ['role' => 'alert', 'data-filter-refusal' => true],
        trailing: '<button type="button" class="btn btn--sm" data-action="media-table.clear-filter">' . Icon::RemoveItem->html() . ' Clear Filter</button>',
    ) ?>
<?php endif; ?>
<?php if ($columnNotice !== ''): ?>
    <?= Callout::html(
        OptionName::marked($columnNotice),
        CalloutTone::Warning,
        Icon::StatusWarning,
        small: true,
        attributes: ['role' => 'status', 'data-column-notice' => true],
    ) ?>
<?php endif; ?>
<?php if ($filterNotice !== ''): ?>
    <?= Callout::html(
        OptionName::marked($filterNotice),
        CalloutTone::Warning,
        Icon::StatusWarning,
        small: true,
        attributes: ['role' => 'status', 'data-filter-notice' => true],
    ) ?>
<?php endif; ?>
<?php if ($waitingNotice !== ''): ?>
    <?= Callout::html(
        OptionName::marked($waitingNotice),
        CalloutTone::Info,
        Icon::StatusInfo,
        small: true,
        attributes: ['role' => 'status', 'data-waiting-notice' => true],
    ) ?>
<?php endif; ?>
<?php if ($styleNotice !== ''): ?>
    <?= Callout::html(
        OptionName::marked($styleNotice),
        CalloutTone::Warning,
        Icon::StatusWarning,
        small: true,
        attributes: ['role' => 'status', 'data-style-notice' => true],
    ) ?>
<?php endif; ?>
<?php if (is_array($task_result_context ?? null)): ?>
    <?php
    $taskResultLabel = Cast::toString($task_result_context['task_label'] ?? $task_result_context['task_key'] ?? 'Task');
    $taskResultRunAt = Cast::toString($task_result_context['run_at'] ?? '');
    $taskResultJobId = Cast::toInt($task_result_context['job_id'] ?? 0);
    /** @var list<array{text: string, tone: BadgeTone, hint: string}> $taskResultOutcomes */
    $taskResultOutcomes = is_array($task_result_context['outcomes'] ?? null) ? $task_result_context['outcomes'] : [];
    $taskResultRan = $dateFormatter?->dateAndTime($taskResultRunAt);
    $taskResultMatchCount = Cast::toInt($task_result_context['match_count'] ?? 0);
    $taskResultWords = is_array($task_result_context['result_words'] ?? null) ? $task_result_context['result_words'] : [];
    $taskResultMatchWord = TaskResultWording::inSentence(Cast::toString($taskResultWords['match'] ?? TaskResultWording::DEFAULT_MATCH));
    $taskResultNewerJobId = Cast::toPositiveIntOrNull($task_result_context['newer_job_id'] ?? null);
    $taskResultCanRetry = (bool) ($task_result_context['can_retry'] ?? false);
    $taskResultRetryRefused = (bool) ($libraryReadOnly ?? false) && (bool) ($task_result_context['writes_files'] ?? false);
    /** @var list<array{key: string, label: string, icon: string}> $taskResultTasks */
    $taskResultTasks = is_array($task_result_context['result_tasks'] ?? null) ? $task_result_context['result_tasks'] : [];
    $taskResultKeepsNames = (bool) ($task_result_context['keeps_folder_names'] ?? false);
    // The run's recorded values, which the filter and style builders offer while it is shown.
    $taskResultConditionGroup = is_array($task_result_context['condition_group'] ?? null)
        ? (Json::encodeDisplayValue($task_result_context['condition_group']) ?? '')
        : '';
    ?>
    <aside class="task-result-context" aria-label="Task results"
           data-result-finder="<?= ($task_result_context['is_finder'] ?? false) ? '1' : '0' ?>"
           data-result-match-count="<?= $taskResultMatchCount ?>"
           data-result-match-word="<?= ViewEscape::escape($taskResultMatchWord) ?>"
           <?= $taskResultConditionGroup !== '' ? 'data-task-result-fields="' . ViewEscape::escape($taskResultConditionGroup) . '"' : '' ?>>
        <header>
            <span class="task-result-context-label">Results</span>
            <strong><?= ViewEscape::escape($taskResultLabel); ?></strong>
            <?php if ($taskResultRan !== null && $dateFormatter !== null): ?>
                <span class="task-result-context-when" data-tooltip="<?= ViewEscape::escape($dateFormatter->absolute($taskResultRunAt) . '. Current values may have changed since this run.') ?>"><?= ViewEscape::escape($taskResultRan['date'] . ', ' . $taskResultRan['time']); ?></span>
            <?php endif; ?>
            <?php foreach ($taskResultOutcomes as $taskResultOutcome): ?>
                <?= Badge::html(
                    $taskResultOutcome['text'],
                    $taskResultOutcome['tone'],
                    attributes: $taskResultOutcome['hint'] !== '' ? ['data-tooltip' => $taskResultOutcome['hint']] : [],
                ) ?>
            <?php endforeach; ?>
            <?php if ($taskResultNewerJobId !== null): ?>
                <a class="btn btn--link" href="/media?task_result_job_id=<?= (int) $taskResultNewerJobId ?>"
                   data-tooltip="A newer run over this scope is available">View Newer Results</a>
            <?php endif; ?>
        </header>
        <nav aria-label="Run actions">
            <button class="btn btn--sm btn--ghost" type="button"
                    hx-get="/partials/task-monitor/<?= $taskResultJobId ?>"
                    hx-target="#task-log-modal-anchor"
                    hx-sync="#task-log-modal-anchor:queue last"
                    hx-swap="innerHTML">Open Task Monitor</button>
            <?php if ($taskResultCanRetry): ?>
                <button class="btn btn--sm btn--ghost" type="button"
                        <?= $taskResultRetryRefused ? 'disabled data-tooltip="Library Access is read only"' : '' ?>
                        hx-post="/ui/tasks/<?= $taskResultJobId ?>/retry"
                        hx-swap="none" hx-disabled-elt="this"
                        data-hx-after-request="dashboard.retried">Run Again</button>
                <?php if ($taskResultRetryRefused): ?>
                    <a class="btn btn--sm btn--ghost" href="<?= ViewEscape::escape(LibraryAccessLink::url()) ?>"
                       data-tooltip="Library Access is read only, so Run Again is off"><?= ViewEscape::escape(LibraryAccessLink::ACTION_LABEL) ?></a>
                <?php endif; ?>
            <?php endif; ?>
            <?php foreach ($taskResultTasks as $taskResultTask): ?>
                <button class="btn btn--sm btn--ghost" type="button"
                        data-action="task-picker.configure-selection"
                        data-task-key="<?= ViewEscape::escape($taskResultTask['key']) ?>"
                        data-tooltip="<?= ViewEscape::escape('Opens ' . $taskResultTask['label'] . ' for the selected rows') ?>">
                    <i class="fa-solid <?= ViewEscape::escape($taskResultTask['icon']) ?> button-icon" aria-hidden="true"></i><?= ViewEscape::escape($taskResultTask['label']) ?>
                </button>
            <?php endforeach; ?>
            <?php if ($taskResultKeepsNames): ?>
                <button class="btn btn--sm btn--ghost" type="button"
                        data-action="title-folder-choices.keep" data-job-id="<?= $taskResultJobId ?>"
                        data-tooltip="The selected folders' names are kept on purpose, and later runs list them only when their ID changes"><?= ViewEscape::escape('Keep Names') ?></button>
                <button class="btn btn--sm btn--ghost" type="button"
                        data-action="title-folder-choices.forget" data-job-id="<?= $taskResultJobId ?>"
                        data-tooltip="Later runs list the selected folders for every difference again"><?= ViewEscape::escape('Stop Keeping') ?></button>
            <?php endif; ?>
            <?php if ($taskResultTasks !== [] || $taskResultKeepsNames): ?>
                <?= InlineStatus::html('', attributes: ['id' => 'task-result-actions-status', 'role' => 'status', 'aria-live' => 'polite']) ?>
            <?php endif; ?>
            <button class="btn btn--sm" type="button" data-action="path-nav-clear-task-results"
                    data-tooltip="Shows all files again, not only this run's">
                <?= Icon::RemoveItem->html() ?> Exit Results
            </button>
        </nav>
    </aside>
<?php endif; ?>
<div class="virtual-table-shell media-grid-shell" data-table-scroll data-grid="canvas"
     data-row-height="<?= MediaTableMetadata::VIRTUAL_SCROLL_ROW_HEIGHT_PX ?>"
     data-view="<?= ViewEscape::escape($view); ?>"
     data-tree-mode="<?= ($view === 'tree' || $view === 'folder') ? 'true' : 'false'; ?>"
     <?php if ($showsTitles): ?>data-card-size="<?= ViewEscape::escape($postersCardSize); ?>" data-albums-only="<?= ($meta['albums_only'] ?? false) ? '1' : '0'; ?>"
     data-posters-sort="<?= ViewEscape::escape(Cast::toString($state['posters_sort'] ?? '')); ?>" data-posters-dir="<?= ViewEscape::escape(Cast::toString($state['posters_dir'] ?? 'asc')); ?>"<?php endif; ?>
     <?php if ($view === 'folder' && !$showsTitles): ?>data-folder-sort="<?= ViewEscape::escape(Cast::toString($state['folder_sort'] ?? '')); ?>" data-folder-dir="<?= ViewEscape::escape(Cast::toString($state['folder_dir'] ?? 'asc')); ?>"
     data-folder-sort-label="<?= ViewEscape::escape(Cast::toString($headerLabels[Cast::toString($state['folder_sort'] ?? '')]['label'] ?? '')); ?>"<?php endif; ?>
     data-column-preset-id="<?= ViewEscape::escape(Cast::toString($state['column_preset_id'] ?? '')); ?>"
     data-total-rows="<?= Cast::toInt($meta['total_rows'] ?? 0); ?>"
     data-total-files="<?= $totalFiles; ?>"
     <?php if ($totalMatches !== null): ?>data-total-matches="<?= (int) $totalMatches; ?>"<?php endif; ?>
     <?php if (is_int($meta['all_library_matches'] ?? null)): ?>data-all-library-matches="<?= Cast::toInt($meta['all_library_matches']); ?>"<?php endif; ?>
     <?= $filterNarrows ? 'data-filter-narrows="1"' : ''; ?>
     <?= $additionalFiles !== AdditionalFiles::MatchingFiles ? 'data-additional-files="' . ViewEscape::escape($additionalFiles->value) . '"' : ''; ?>
     data-current-page="<?= Cast::toInt($meta['page'] ?? 1); ?>">
    <table class="media-table<?= $allColumnsNowrap ? ' media-table--fixed-rows' : ''; ?><?= $showsTitles ? ' media-table--posters' : ''; ?>">
        <colgroup>
            <col class="col-select">
            <?php foreach ($visibleColumnKeys as $columnIndex => $columnKey): ?>
                <?php $width = trim(Cast::toString($columnConfigByKey[$columnKey]['width'] ?? 'auto')); ?>
                <?php $widthMode = strtolower($width); ?>
                <?php
                // An Auto provider column is as wide as the header it shows, its tag included
                // while another column of its name shows, and never narrows below that header.
                // An Auto task result column is as wide as its values' kind needs, or as its
                // header where that is wider, because its name and type are the task's own.
                $shownLabel = Cast::toString($headerLabels[$columnKey]['label'] ?? '');
                $columnMeta = is_array($columnConfigByKey[$columnKey]['meta'] ?? null) ? $columnConfigByKey[$columnKey]['meta'] : [];
                $providerWidths = in_array($widthMode, ['', 'auto'], true)
                    ? MediaColumnReferenceCatalog::providerAutoWidths((string) $columnKey, $shownLabel)
                        ?? MediaColumnReferenceCatalog::taskResultAutoWidths((string) $columnKey, Cast::toString($columnMeta['type'] ?? ''), Cast::toString($columnMeta['scope'] ?? ''), $shownLabel)
                    : null;
                $defaultWidth = $providerWidths['default_width']
                    ?? (($columnConfigByKey[$columnKey]['format'] ?? '') === 'relative'
                        ? MediaColumnReferenceCatalog::openingWidthInFormat((string) $columnKey, 'relative')
                        : trim(Cast::toString($metadataByKey[$columnKey]['default_width'] ?? '')));
                $effectiveWidth = match ($widthMode) {
                    '', 'auto', 'max-content' => $defaultWidth,
                    default => $width,
                };
                $colStyle = ($effectiveWidth !== '' && strtolower($effectiveWidth) !== 'auto')
                        ? ' style="width:' . ViewEscape::escape($effectiveWidth) . ';"'
                        : '';
                $colDataWidthMode = match (true) {
                    $widthMode === 'max-content' => ' data-width-mode="fit-content"',
                    $widthMode === '', $widthMode === 'auto' => ' data-width-mode="auto"',
                    default => '',
                };
                $autoMaximum = in_array($widthMode, ['', 'auto'], true)
                    ? $providerWidths['auto_max_width'] ?? trim(Cast::toString($metadataByKey[$columnKey]['auto_max_width'] ?? ''))
                    : '';
                $colDataAutoMaximum = $autoMaximum !== ''
                    ? ' data-auto-max-width="' . ViewEscape::escape($autoMaximum) . '"'
                    : '';
                $colDataHeaderWidth = $providerWidths !== null ? ' data-header-width="' . ViewEscape::escape((string) $providerWidths['header_width']) . '"' : '';
                // An Auto File Size column gives a size bar under its numbers its whole width
                // level, which the grid's fit reads, so the column and the bar are never only as
                // wide as the widest number. A width a person set keeps its own shorter bar.
                $barWidth = in_array($widthMode, ['', 'auto'], true) ? MediaColumnReferenceCatalog::autoBarWidth((string) $columnKey) : null;
                $colDataBarWidth = $barWidth !== null ? ' data-auto-bar-width="' . ViewEscape::escape($barWidth) . '"' : '';
                ?>
                <col data-default-width="<?= ViewEscape::escape($defaultWidth); ?>" data-column-key="<?= ViewEscape::escape((string) $columnKey); ?>"<?= $colStyle; ?><?= $colDataWidthMode; ?><?= $colDataAutoMaximum; ?><?= $colDataHeaderWidth; ?><?= $colDataBarWidth; ?>>
            <?php endforeach; ?>
        </colgroup>
        <thead<?= $showsTitles ? ' class="posters-head"' : ''; ?>>
        <tr>
            <th class="col-select media-table-header-cell" data-col-type="select">
                <span class="col-select-head">
                    <input type="checkbox" id="select-all-cb" class="row-select-cb-master" data-tooltip="Select all visible rows"
                           aria-label="Select all">
                    <button type="button" class="col-select-options-btn" id="table-options-btn"
                            aria-label="Table Options" data-tooltip="Table Options"
                            aria-haspopup="dialog" aria-expanded="false" aria-controls="table-options-menu"
                            data-action="table-options.toggle">
                        <i class="<?= Icon::Options->classes() ?>" aria-hidden="true"></i>
                    </button>
                </span>
            </th>
            <?php foreach ($postersColumns as $postersColumn): ?>
                <?php $postersSorted = $postersColumn->key === Cast::toString($state['posters_sort'] ?? ''); ?>
                <th class="media-table-header-cell posters-head__cell" data-column-key="<?= ViewEscape::escape($postersColumn->key); ?>"
                    data-column-label="<?= ViewEscape::escape($postersColumn->label); ?>"<?= $postersColumn->fixed ? ' data-posters-fixed="1"' : ''; ?>
                    <?php if ($postersSorted): ?>aria-sort="<?= Cast::toString($state['posters_dir'] ?? '') === 'desc' ? 'descending' : 'ascending'; ?>"<?php endif; ?>>
                    <button type="button" class="posters-head__sort"
                            <?php if ($postersColumn->sorts): ?>data-action="posters-view.sort"<?php else: ?>aria-disabled="true"<?php endif; ?>
                            data-tooltip="<?= ViewEscape::escape($postersColumn->tooltip); ?>"><?= ViewEscape::escape($postersColumn->label); ?></button>
                </th>
            <?php endforeach; ?>
            <?php if ($showsTitles): ?>
                <th class="posters-head__end" aria-hidden="true"></th>
            <?php endif; ?>
            <?php $taskBlockEnds = MediaResultLayoutComposer::taskBlockEnds($visibleColumnKeys, $columnConfigByKey); ?>
            <?php foreach ($visibleColumnKeys as $columnIndex => $columnKey): ?>
                <?php $label = Cast::toString($headerLabels[$columnKey]['label'] ?? $columnKey); ?>
                <?php $headerTooltip = Cast::toString($headerLabels[$columnKey]['tooltip'] ?? ''); ?>
                <?php $isTaskResult = str_starts_with((string) $columnKey, 'task_result.'); ?>
                <?php // A result column is its own sort key, checked against the run it shows.?>
                <?php $sortKey = $isTaskResult ? (string) $columnKey : Cast::toString($metadataByKey[$columnKey]['sort_key'] ?? ''); ?>
                <?php $isSortable = $sortKey !== ''; ?>
                <?php
                $classes = ['media-table-header-cell'];
                if ($isSortable) {
                    $classes[] = 'is-sortable';
                    if ($sortKey === $currentSort) {
                        $classes[] = $currentDir === 'asc' ? 'is-sorted-asc' : 'is-sorted-desc';
                    }
                }
                ?>
                <?php // With pinned columns off the attribute is never emitted, so nothing
                      // is sticky and applyPinnedColumnOffsets() finds no pinned set.?>
                <?php $isPinned = $pinnedColumns && !empty($columnConfigByKey[$columnKey]['pinned']); ?>
                <?php $isWrap = !empty($columnConfigByKey[$columnKey]['wrap']); ?>
                <?php $isHighlighted = !empty($columnConfigByKey[$columnKey]['highlight']); ?>
                <?php $isTaskBlock = MediaResultLayoutComposer::belongsToTaskBlock((string) $columnKey, $columnConfigByKey[$columnKey] ?? []); ?>
                <?php $isTaskBlockEnd = isset($taskBlockEnds[(string) $columnKey]); ?>
                <?php if ($isTaskResult) {
                    $classes[] = 'task-result-col';
                } ?>
                <th
                        class="<?= ViewEscape::escape(implode(' ', $classes)); ?>"
                        data-column-key="<?= ViewEscape::escape((string) $columnKey); ?>"
                        data-column-label="<?= ViewEscape::escape($label); ?>"
                        data-sort-key="<?= ViewEscape::escape($sortKey); ?>"
                        data-sortable="<?= $isSortable ? '1' : '0'; ?>"
                        <?= $view === 'folder' && FolderColumnValues::canSort((string) $columnKey) ? 'data-folder-sort="1"' : ''; ?>
                        <?php $folderWord = $view === 'folder' ? FolderColumnValues::folderWord((string) $columnKey) : null; ?>
                        <?= $folderWord !== null ? 'data-folder-word="' . ViewEscape::escape($folderWord) . '"' : ''; ?>
                        <?= $isPinned ? 'data-pinned="1"' : ''; ?>
                        <?= $isWrap ? 'data-wrap="1"' : ''; ?>
                        <?= $isHighlighted ? 'data-highlight="1"' : ''; ?>
                        <?= $isTaskResult ? 'data-task-result="1"' : ''; ?>
                        <?= $isTaskBlock ? 'data-task-block="1"' : ''; ?>
                        <?= $isTaskBlockEnd ? 'data-task-block-end="1"' : ''; ?>
                >

                    <?php // The column's full name sits on the label rather than the cell, because the
                          // resize handle inside the cell carries its own tooltip.?>
                    <span class="media-table-header-label"<?= $headerTooltip !== '' ? ' data-tooltip="' . ViewEscape::escape($headerTooltip) . '"' : ''; ?>><?= ViewEscape::escape($label); ?></span>
                    <?php if ($isSortable): ?>
                        <span class="media-table-sort-indicator" aria-hidden="true"></span>
                    <?php endif; ?>
                    <span class="media-table-resize-handle" role="separator"
                          aria-label="Resize column; double-click to fit loaded rows"
                          data-tooltip="Drag to resize; double-click to fit loaded rows" tabindex="-1"></span>
                </th>
            <?php endforeach; ?>
        </tr>
        </thead>
        <tbody></tbody>
    </table>
    <div class="media-grid-body"><?php if ($showsTitles): ?><div class="media-grid-canvas posters-grid" aria-hidden="true"></div><?php else: ?><canvas class="media-grid-canvas" aria-hidden="true"></canvas><?php endif; ?></div>
    <script nonce="<?= ViewEscape::escape(Cast::toString($cspNonce ?? '')) ?>" type="application/json" class="media-grid-block"><?= ViewEscape::jsonElement($gridBlock) ?></script>
</div>

<div class="table-footer-bar" id="table-footer-bar">
    <div id="task-chips-area" class="task-chips-area"></div>
    <span id="table-render-time" class="table-render-time"
          data-render-diagnostics="<?= $developmentMode ? '1' : '0' ?>"></span>
    <span id="media-table-meta-summary" class="media-table-meta-summary"><?= $summaryHtml ?></span>
</div>
