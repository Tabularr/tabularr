<?php
declare(strict_types=1);

use App\Config\SettingsRegistry;
use App\Core\Progress\StageSnapshot;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\SettingsPath;
use App\Tasks\Batch\Models\ReportUnit;
use App\Tasks\Execution\History\TaskMonitorTab;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\Models\TaskResultWording;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\User\Rename\SeriesRenameGroup;
use App\Web\Config\SettingsDestination;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\Callout;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\FoundFilesChoice;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\RenumberedNote;
use App\Web\Presenters\ViewEscape;
use App\Web\Templating\AssetVersionStamp;

/**
 * The task monitor's refreshable file list: one page of rows, or the empty state.
 *
 * HTMX swaps it into `#task-monitor-inner` on every pull. The same response carries the
 * progress band, the outcome tabs and the footer with the pager out of band, so their counts
 * always come from the same pull as the rows they describe. Each row is rendered by task-monitor-row.php, which the
 * live per-row swap renders too.
 *
 * Variables injected by the controller:
 *
 * @param int $jobId The task job ID.
 * @param \App\Tasks\Jobs\TaskJob|array{} $job
 * @param array<int, array<string, mixed>> $files The page's rows.
 * @param list<array<string, mixed>> $units The page's unit rows, for a run that reports by season or
 *        title, whose rows are its units rather than its files.
 * @param array<string, mixed> $definition Task definition metadata.
 * @param string $startedAtIso Explicit-UTC start instant for the client estimate, or ''.
 * @param array{page?: int, page_size?: int, total?: int, total_pages?: int, q?: string} $paging
 * @param array<string, int> $tabCounts Keyed by TaskMonitorTab value.
 * @param TaskMonitorTab $tab The tab this page is for.
 * @param bool $dryRun Whether the run changed nothing by design.
 * @param list<array{reason: string, count: int, folder: string}> $failureGroups
 * @param int $undoCount The renames Undo would put back, or 0.
 * @param bool $undoMoves Whether Undo moves files back to the folders they came from rather than renaming them.
 * @param bool $undoPruned Whether the move list went with the pruned task history.
 * @param string $undoDetail What Undo does beside the names, or ''.
 * @param list<SeriesRenameGroup> $seriesGroups The lines above the files of each series, for a rename to an episode order.
 * @param RenumberedNote|null $renumbered What a media server does with the episodes it renumbers.
 * @param \App\MediaServer\MetadataLocks\LockedCounts|null $undoLocks What Undo Lock would unlock.
 * @param StageSnapshot|null $sideStages The run's checklist once the run is over, or while
 *        it runs when the pull asked for it, else null, as when the read failed.
 * @param bool $findingFiles Whether the run had not finished finding its files, so its rows are not shown.
 * @param int $noopsClearedDays The days after which the run's skipped and unchanged files
 *        were cleared, or 0 when they are still listed.
 * @param FoundFilesChoice|null $foundChoice The check boxes of a finished dry run that has not run
 *        for real, which its rows draw, with one line above the rows of the tabs that show them
 *        saying that a row left out is found again by the next run.
 */
$jobId = Cast::toInt($jobId ?? 0);

/** @var \App\Tasks\Jobs\TaskJob|array{} $job */
$_job = $job ?? null;
$job = $_job instanceof TaskJob ? $_job : [];
$files = is_array($files ?? null) ? $files : [];
/** @var array<int, array<string, mixed>> $files */
/** @var list<array<string, mixed>> $units */
$units = is_array($units ?? null) ? $units : [];
$definition = is_array($definition ?? null) ? $definition : [];
$paging = is_array($paging ?? null) ? $paging : [];
/** @var array{page?: int, page_size?: int, total?: int, total_pages?: int, q?: string} $paging */
$tab = ($tab ?? null) instanceof TaskMonitorTab ? $tab : TaskMonitorTab::All;
/** @var array<string, int> $tabCounts */
$tabCounts = is_array($tabCounts ?? null) ? $tabCounts : [];

/** @var list<SeriesRenameGroup> $seriesGroups */
$seriesGroups = is_array($seriesGroups ?? null) ? $seriesGroups : [];
$shownSeries = null;

$resultProfile = strtolower(Cast::toString($definition['result_profile'] ?? 'mutation'));
$status = $job instanceof TaskJob ? $job->status : 'queued';
// A run that reports by season or title lists its units, and counts and pages them in their noun.
$reportUnit = $job instanceof TaskJob ? $job->reportUnit : ReportUnit::File;
$byUnit = $reportUnit->groupsFiles();
$listed = $byUnit ? $units : $files;
// The rows take the task's own word, as "folders" for a task whose rows are folders, as its
// progress line and Run for Real buttons do.
$rowWording = TaskResultWording::fromDefinitionArray($definition)->forUnit($reportUnit);
$rowNoun = $rowWording->itemNoun(1);
$rowNouns = $rowWording->itemNoun(2);
$isActive = JobLifecycle::isUnfinishedStatus($status);
// The row of the file the run is processing reads Processing while the run is unfinished.
$inFlightMediaFileId = $isActive && $job instanceof TaskJob ? ($job->currentMediaFileId ?? 0) : 0;
$runTotal = $tabCounts[TaskMonitorTab::All->value] ?? 0;
$findingFiles = ($findingFiles ?? false) === true;
$scopeFileCount = $job instanceof TaskJob ? $job->scopeFileCount : 0;

$currentPage = max(1, (int) ($paging['page'] ?? 1));
$pageSize = max(1, (int) ($paging['page_size'] ?? SettingsRegistry::TASK_MONITOR_FILES_PAGE_SIZE));
$totalRows = max(0, (int) ($paging['total'] ?? count($files)));
$totalPages = max(1, (int) ($paging['total_pages'] ?? 1));
$rangeStart = ($totalRows > 0 && count($listed) > 0) ? (($currentPage - 1) * $pageSize) + 1 : 0;
$rangeEnd = ($totalRows > 0 && count($listed) > 0) ? min($totalRows, $rangeStart + count($listed) - 1) : 0;
$searching = trim(Cast::toString($paging['q'] ?? '')) !== '';
$noopsClearedDays = max(0, Cast::toInt($noopsClearedDays ?? 0));
$showsClearedFiles = $noopsClearedDays > 0
    && in_array($tab, [TaskMonitorTab::All, TaskMonitorTab::Unchanged, TaskMonitorTab::Related, TaskMonitorTab::Skipped, TaskMonitorTab::Blocked], true);
$clearedNote = 'The list of skipped and unchanged files was cleared '
    . CountFormatter::withNoun($noopsClearedDays, 'day', 'days')
    . ' after this task finished. The files themselves were not touched.';
// An empty page says it in its empty state. A page with rows says it at the top of the list,
// where it scrolls away with the rows and leaves a short window the whole list height.
$clearedEmpty = $showsClearedFiles && empty($listed) && !$searching;
$foundChoice = ($foundChoice ?? null) instanceof FoundFilesChoice ? $foundChoice : null;
$showsFoundNote = $foundChoice !== null && !empty($listed) && in_array($tab, [TaskMonitorTab::All, TaskMonitorTab::Changed], true);
?>
<div id="tmr-page-meta"
     data-page="<?= $currentPage ?>"
     data-page-size="<?= $pageSize ?>"
     data-total="<?= $totalRows ?>"
     data-total-pages="<?= $totalPages ?>"
     data-tab="<?= ViewEscape::escape($tab->value) ?>"></div>

<div class="tm-rows" id="tm-rows" data-current-media-file-id="<?= ViewEscape::escape($inFlightMediaFileId) ?>" data-report-unit="<?= ViewEscape::escape($reportUnit->value) ?>">
    <?php if ($showsClearedFiles && !$clearedEmpty): ?>
        <?= Callout::open(small: true, attributes: ['id' => 'task-monitor-noops-cleared', 'role' => 'note'], extra: 'tm-cleared-note') ?><?= OptionName::marked($clearedNote) ?><?= Callout::close() ?>
    <?php endif; ?>
    <?php if ($showsFoundNote): ?>
        <?= Callout::open(small: true, attributes: ['id' => 'task-monitor-found-note', 'role' => 'note'], extra: 'tm-cleared-note') ?>A <?= ViewEscape::escape($rowNoun) ?> you uncheck here is found again by the next run, while <?= OptionName::html('Exclude Path Patterns') ?> on <?= AppLink::html(SettingsDestination::Scanning, setting: 'library.exclude.ignore_patterns', label: SettingsPath::Scanning->value) ?> keeps a file out of every run.<?= Callout::close() ?>
    <?php endif; ?>
    <?php if (empty($listed)): ?>
        <div class="task-monitor-placeholder" id="task-monitor-empty-state">
            <?= EmptyState::open(large: true, plain: true) ?>
                <?php if ($clearedEmpty): ?>
                    <?= EmptyState::textOpen() ?>
                        <span class="empty-state__title" id="task-monitor-noops-cleared">Skipped and unchanged files cleared</span>
                        <span class="empty-state__hint"><?= OptionName::marked($clearedNote) ?></span>
                    <?= EmptyState::textClose() ?>
                <?php elseif ($searching || $tab !== TaskMonitorTab::All): ?>
                    <?= EmptyState::textOpen() ?>
                        <span class="empty-state__title"><?= ViewEscape::escape($searching ? 'No ' . $rowNouns . ' match this search' : 'No ' . $rowNouns . ' in this tab') ?></span>
                        <span class="empty-state__hint">This run has <?= ViewEscape::escape(CountFormatter::withNoun($runTotal, $rowNoun, $rowNouns)) ?> in <?= OptionName::html('All') ?>.</span>
                    <?= EmptyState::textClose() ?>
                <?php elseif ($status === 'queued' || $status === 'starting'): ?>
                    <?= EmptyState::textOpen() ?>
                        <span class="empty-state__title"><?= $status === 'queued' ? 'Task queued' : 'Task starting' ?></span>
                        <span class="empty-state__hint">File discovery begins when the worker starts this task.</span>
                    <?= EmptyState::textClose() ?>
                <?php elseif ($isActive && ($runTotal === 0 || $findingFiles)): ?>
                    <?= EmptyState::textOpen() ?>
                        <?= EmptyState::busyTitle('Finding files') ?>
                        <span class="empty-state__hint">The file list appears here once the task has found its files.</span>
                    <?= EmptyState::textClose() ?>
                <?php elseif ($status === 'failed' || $status === 'canceled'): ?>
                    <?= EmptyState::textOpen() ?>
                        <span class="empty-state__title"><?= $status === 'failed' ? 'Task failed' : 'Task canceled' ?></span>
                        <span class="empty-state__hint"><?= $findingFiles ? ($status === 'failed' ? 'The task failed while it was finding files, so it has no file results.' : 'The task was canceled while it was finding files, so it has no file results.') : 'This task recorded no file results.' ?></span>
                    <?= EmptyState::textClose() ?>
                <?php else: ?>
                    <?php
                    // An empty or missing pool renders no <img> rather than a static
                    // fallback, because there is no such asset and naming one that is not
                    // on disk ships a broken image. Settings, General, Illustrations turns
                    // the robot off, and the global is missing outside the web runtime.
                    $illustrationUrl = ($showIllustrations ?? true)
                        ? SettingsRegistry::randomIllustrationUrl('task_files_not_found', (string) $jobId)
                        : '';
                    ?>
                    <?php if ($illustrationUrl !== ''): ?>
                        <span class="empty-state__art"><img class="empty-state__illustration"
                             src="<?= ViewEscape::escape(AssetVersionStamp::fromServer()->url($illustrationUrl)); ?>"
                             alt="" width="500" height="300"></span>
                    <?php endif; ?>
                    <?php if ($resultProfile === 'system'): ?>
                        <?= EmptyState::textOpen() ?>
                            <span class="empty-state__title">Task complete</span>
                            <span class="empty-state__hint">No item details are available for this task.</span>
                        <?= EmptyState::textClose() ?>
                    <?php elseif ($scopeFileCount > 0): ?>
                        <?= EmptyState::textOpen() ?>
                            <span class="empty-state__title">No files matched this task</span>
                            <span class="empty-state__hint"><?= ViewEscape::escape(CountFormatter::withNoun($scopeFileCount, 'file was', 'files were')) ?> found in the selected location, but none matched this task's input rules.</span>
                        <?= EmptyState::textClose() ?>
                    <?php else: ?>
                        <?= EmptyState::textOpen() ?>
                            <span class="empty-state__title">No files found</span>
                            <span class="empty-state__hint">No files were found in the selected location.</span>
                        <?= EmptyState::textClose() ?>
                    <?php endif; ?>
                <?php endif; ?>
            <?= EmptyState::close() ?>
        </div>
    <?php endif; ?>
    <div class="tmr-list" id="task-monitor-files-body" role="list"<?= empty($listed) ? ' hidden' : '' ?>>
        <?php foreach ($units as $unit):
            include __DIR__ . '/task-monitor-unit.php';
        endforeach; ?>
        <?php foreach ($files as $file):
            $row = $file;
            $seriesPath = Cast::toString($row['file_path'] ?? '');
            $rowSeries = array_find($seriesGroups, static fn(SeriesRenameGroup $group): bool => str_starts_with($seriesPath, $group->titlePath . '/'));
            if ($rowSeries !== null && $rowSeries !== $shownSeries):
                $series = $shownSeries = $rowSeries;
                include __DIR__ . '/task-monitor-series.php';
            endif;
            include __DIR__ . '/task-monitor-row.php';
        endforeach; ?>
    </div>
</div>

<?php
$pagination = [
    'id' => 'tmr-pagination',
    'ariaLabel' => 'Task file pages',
    'page' => $currentPage,
    'perPage' => $pageSize,
    'total' => $totalRows,
    'totalPages' => $totalPages,
    'rangeStart' => $rangeStart,
    'rangeEnd' => $rangeEnd,
    'itemSingular' => $rowNoun,
    'itemPlural' => $rowNouns,
    'pageSizeOptions' => array_map(static fn(int $size): array => ['value' => (string) $size, 'label' => (string) $size], SettingsRegistry::TASK_MONITOR_FILES_PAGE_SIZES),
    'pageSizeName' => 'page_size',
    'pageSizeComboId' => 'tmr-per-page-combo',
    'pageAttributes' => ['data-action' => 'task-monitor.go-to-page', 'data-page' => '{page}'],
];

// The progress band, the tabs, the failures box, the footer with the pager and the Undo card
// ride along out of band, so every count on screen comes from this one pull. Once the run is over the
// Stages and Run cards ride along too, in their final states.
$oob = true;
require __DIR__ . '/task-monitor-state.php';
require __DIR__ . '/task-monitor-progress.php';
require __DIR__ . '/task-monitor-tabs.php';
$failedCount = $tabCounts[TaskMonitorTab::Failed->value] ?? 0;
$failedItems = TaskResultWording::fromDefinitionArray($definition)->forUnit($reportUnit)->items($failedCount);
require __DIR__ . '/task-monitor-failures.php';
require __DIR__ . '/task-monitor-footer.php';
require __DIR__ . '/task-monitor-renumbered-side.php';
require __DIR__ . '/task-monitor-undo.php';
require __DIR__ . '/task-monitor-undo-lock.php';
if ($job instanceof TaskJob) {
    require __DIR__ . '/task-monitor-side-run.php';
}
// The Stages card goes out in its final states once the run is over, and while it runs only
// when the controller read it, for a pull made while push is down.
if ($job instanceof TaskJob && ($sideStages ?? null) instanceof StageSnapshot) {
    $runOver = !$isActive;
    require __DIR__ . '/task-monitor-side-stages.php';
}
