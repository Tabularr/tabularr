<?php

declare(strict_types=1);

use App\Config\SettingsRegistry;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\NameMark;
use App\Web\Config\AppDestination;
use App\Web\Config\Icon;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\PreviewableMedia;
use App\Web\Presenters\Progress;
use App\Web\Presenters\RowMenu;
use App\Web\Presenters\SearchField;
use App\Web\Presenters\StagedFilesQuery;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The Staged Files page's content: the header with its totals, the task pills and the
 * search field with its run menu, the table, and the bulk bar.
 *
 * It is the page's body on first load and the whole of `GET /partials/staged`. The server
 * applies the task, run and search filters and the sort, and renders one page of rows, and
 * the hidden `data-staged-param` inputs carry them into the next fetch. The selection and open
 * panels live in `staged-files.js`. The Changes panel is fetched when it is first opened, and
 * a live refresh keeps what that fetch filled in. Each row's id pairs it with its own markup
 * when a live refresh patches the list. A refresh for a message that named its rows draws only
 * those and the rows the page does not hold, and an empty stand-in for each other row, which the
 * patch keeps as the page shows it, in the place the stand-in takes, with only its first-row and
 * being-accepted classes set again, because those depend on the row's place and on other runs.
 *
 * @param array{
 *     totals: array{count: int, originals: string, outputs: string, change: string, state: string, replaces: bool, added: string},
 *     installing: int,
 *     pills: list<array{taskKey: string, label: string, icon: string, count: int}>,
 *     runs: list<array{jobId: int, label: string, icon: string, trigger: string, startedAt: string, count: int}>,
 *     filter: array{task: string, job: int, search: string, runLabel: string},
 *     pagination: array{page: int, pageSize: int, total: int, totalPages: int, rangeStart: int, rangeEnd: int},
 *     sort: array{column: string, direction: string, headers: array<string, array{next: string, arrow: string, aria: string}>},
 *     rows: list<array<string, mixed>>,
 *     installingRows: list<array<string, mixed>>,
 * } $staged A row with `standIn` is one the page already shows, drawn as an empty stand-in.
 * @param DateFormatter|null $dateFormatter The per-request template global.
 */

/** @var array{totals: array{count: int, originals: string, outputs: string, change: string, state: string, replaces: bool, added: string}, installing: int, pills: list<array{taskKey: string, label: string, icon: string, count: int}>, needsLook: int, runs: list<array{jobId: int, label: string, icon: string, trigger: string, startedAt: string, count: int}>, filter: array{task: string, job: int, search: string, runLabel: string}, pagination: array{page: int, pageSize: int, total: int, totalPages: int, rangeStart: int, rangeEnd: int}, sort: array{column: string, direction: string, headers: array<string, array{next: string, arrow: string, aria: string}>}, rows: list<array<string, mixed>>, installingRows: list<array<string, mixed>>} $staged */
$formatter = ($dateFormatter ?? null) instanceof DateFormatter ? $dateFormatter : null;
$when = static fn(string $at): string => $formatter !== null ? $formatter->eventHtml($at) : ViewEscape::escape($at);
$totals = $staged['totals'];
$filter = $staged['filter'];
$paging = $staged['pagination'];
$pressed = static fn(bool $on): string => $on ? ' is-on" aria-pressed="true' : '" aria-pressed="false';
$checked = static fn(bool $on): string => $on ? ' is-selected" aria-checked="true' : '" aria-checked="false';
$sort = $staged['sort'];
// A sortable header asks for the direction the server says its click means. Its arrow shows
// only when the rows are out of the default order, the date newest first.
// A button that shares its heading with another sort says in its name that it is the one applied.
$sortButton = static function (string $column, string $label, string $tooltip, bool $shared = false) use ($sort): string {
    $head = $sort['headers'][$column];
    $name = $shared && $head['aria'] !== 'none' ? ' aria-label="' . ViewEscape::escape($label) . ', sorted"' : '';

    return '<button type="button" class="sf-sort' . ($head['arrow'] !== '' ? ' is-sorted-' . ViewEscape::escape($head['arrow']) : '') . '"'
        . ' data-action="staged.sort" data-sort="' . ViewEscape::escape($column) . '" data-dir="' . ViewEscape::escape($head['next']) . '"'
        . $name . ' data-tooltip="' . ViewEscape::escape($tooltip) . '">' . ViewEscape::escape($label) . '<span class="sf-sort-arrow" aria-hidden="true"></span></button>';
};
// The size header holds two sorts, and carries the order of the one applied.
$ariaSort = static function (string ...$columns) use ($sort): string {
    foreach ($columns as $column) {
        if ($sort['headers'][$column]['aria'] !== 'none') {
            return ' aria-sort="' . ViewEscape::escape($sort['headers'][$column]['aria']) . '"';
        }
    }

    return ' aria-sort="none"';
};
?>
<header class="sf-head" data-page-head>
    <div>
        <h1 class="sf-title">Staged Files</h1>
        <p class="sf-sub"><?= OptionName::html('Accept') ?> installs an output over its original. When a task adds a new file, such as an SRT file for a video, <?= OptionName::html('Accept') ?> puts the new file beside the original, which stays where it is. <?= OptionName::html('Reject') ?> keeps the original and moves the output to the trash, or deletes the output when no trash folder is set or the trash folder cannot be used, and its question says which before anything happens.</p>
    </div>
    <?php if ($totals['count'] > 0): ?>
        <dl class="sf-totals">
            <div class="sf-stat"><dt>Waiting</dt><dd><?= ViewEscape::escape(CountFormatter::withNoun($totals['count'], 'file', 'files')) ?></dd></div>
            <?php if ($totals['replaces']): ?>
            <div class="sf-stat"><dt>Originals</dt><dd><?= ViewEscape::escape($totals['originals']) ?></dd></div>
            <div class="sf-stat"><dt>Outputs</dt><dd><?= ViewEscape::escape($totals['outputs']) ?></dd></div>
            <div class="sf-stat sf-stat--<?= ViewEscape::escape($totals['state']) ?>"><dt>Change</dt><dd><?= ViewEscape::escape($totals['change']) ?></dd></div>
            <?php endif; ?>
            <?php if ($totals['added'] !== ''): ?>
            <div class="sf-stat" data-tooltip="The new files Accept puts beside their originals, which stay where they are"><dt>Added</dt><dd><?= ViewEscape::escape($totals['added']) ?></dd></div>
            <?php endif; ?>
        </dl>
    <?php endif; ?>
</header>

<?php if ($totals['count'] === 0 && $staged['installing'] === 0): ?>
    <?= EmptyState::html('No files are waiting for approval.', icon: Icon::StagedFiles) ?>
    <?php return; ?>
<?php endif; ?>

<input type="hidden" name="task" value="<?= ViewEscape::escape($filter['task']) ?>" data-staged-param>
<input type="hidden" name="job" value="<?= $filter['job'] > 0 ? ViewEscape::escape($filter['job']) : '' ?>" data-staged-param>
<input type="hidden" name="page" value="<?= ViewEscape::escape($paging['page']) ?>" data-staged-param>
<input type="hidden" name="sort" value="<?= ViewEscape::escape($sort['column']) ?>" data-staged-param>
<input type="hidden" name="dir" value="<?= ViewEscape::escape($sort['direction']) ?>" data-staged-param>

<div class="list-toolbar list-toolbar--pinned">
    <div class="sf-filters" role="group" aria-label="Show the files of one task">
        <button type="button" class="chip<?= $pressed($filter['task'] === '') ?>" data-action="staged.filter-task" data-task="">
            All <b class="chip__count"><?= ViewEscape::escape(CountFormatter::format($totals['count'])) ?></b>
        </button>
        <?php foreach ($staged['pills'] as $pill): ?>
            <button type="button" class="chip<?= $pressed($filter['task'] === $pill['taskKey']) ?>" data-action="staged.filter-task" data-task="<?= ViewEscape::escape($pill['taskKey']) ?>"<?= ValueTitle::attribute($pill['label']) ?>>
                <i class="fa-solid <?= ViewEscape::escape($pill['icon']) ?>" aria-hidden="true"></i> <span class="sf-pill-name"><?= ViewEscape::escape($pill['label']) ?></span> <b class="chip__count"><?= ViewEscape::escape(CountFormatter::format($pill['count'])) ?></b>
            </button>
        <?php endforeach; ?>
        <?php if ($staged['needsLook'] > 0): ?>
            <?php // StagedFilesQuery::NEEDS_LOOK is no task id: it filters to the rows a task was unsure of.?>
            <button type="button" class="chip<?= $pressed($filter['task'] === StagedFilesQuery::NEEDS_LOOK) ?>" data-action="staged.filter-task" data-task="<?= StagedFilesQuery::NEEDS_LOOK ?>">
                <i class="<?= Icon::StagedNeedsLook->classes() ?>" aria-hidden="true"></i> Needs a look <b class="chip__count"><?= ViewEscape::escape($staged['needsLook']) ?></b>
            </button>
        <?php endif; ?>
    </div>

    <div class="list-toolbar__end">
    <?= SearchField::open(small: true) ?>
        <?php // hx-preserve keeps the field, its caret and its focus through the swap its own typing causes.?>
        <input type="search" id="staged-search" class="search-field-input" name="q" value="<?= ViewEscape::escape($filter['search']) ?>"
               placeholder="Search file names" aria-label="Search file names" data-action-input="staged.search" data-staged-param hx-preserve>
        <div class="search-field-addon sf-runs">
            <button type="button" class="search-field-toggle" data-action="staged.toggle-runs" aria-haspopup="true" aria-expanded="false">
                <i class="<?= Icon::StagedFiles->classes() ?>" aria-hidden="true"></i>
                <span data-runs-label><?= ViewEscape::escape($filter['runLabel']) ?></span>
                <i class="fa-solid fa-chevron-down sf-chevron" aria-hidden="true"></i>
            </button>
            <div class="menu menu--end sf-runs-menu" role="menu" hidden>
                <button type="button" role="menuitemradio" class="menu-item sf-run <?= $checked($filter['job'] === 0) ?>" data-action="staged.filter-run" data-job="">
                    <i class="<?= Icon::StagedFiles->classes() ?> menu-item-icon" aria-hidden="true"></i>
                    <span class="menu-item-label">All Runs</span>
                    <b class="menu-item-meta"><?= ViewEscape::escape(CountFormatter::format($totals['count'])) ?></b>
                </button>
                <?php foreach ($staged['runs'] as $run): ?>
                    <button type="button" role="menuitemradio" class="menu-item sf-run <?= $checked($filter['job'] === $run['jobId']) ?>" data-action="staged.filter-run"
                            data-job="<?= ViewEscape::escape($run['jobId']) ?>">
                        <i class="fa-solid <?= ViewEscape::escape($run['icon']) ?> menu-item-icon" aria-hidden="true"></i>
                        <span class="menu-item-label"><?= ViewEscape::escape($run['label']) ?>
                            <small class="sf-run-detail">Task #<?= ViewEscape::escape($run['jobId']) ?><?= $run['trigger'] !== '' ? ', ' . ViewEscape::escape(lcfirst($run['trigger'])) : '' ?>, <?= $when($run['startedAt']) ?></small>
                        </span>
                        <b class="menu-item-meta"><?= ViewEscape::escape(CountFormatter::format($run['count'])) ?></b>
                    </button>
                <?php endforeach; ?>
            </div>
        </div>
    <?= SearchField::close() ?>
    </div>
</div>

<div class="card card--flush sf-list" role="table" aria-label="Staged Files">
    <div class="list-head sf-list-head" role="row">
        <span role="columnheader" class="sf-list-head-check"><label class="checkbox-hit-area"><input type="checkbox" class="sf-check" data-action-change="staged.select-all" aria-label="Select every file shown"><span class="checkbox-hit-area__ring"></span></label></span>
        <span role="columnheader"<?= $ariaSort('file') ?>><?= $sortButton('file', 'File', 'Sort by file name') ?></span>
        <span role="columnheader" class="sf-size-head"<?= $ariaSort('size', 'percent') ?>>
            <?= $sortButton('percent', '%', "Sort by the output's size as a share of the original", shared: true) ?>
            <?= $sortButton('size', 'Size', "Sort by the original's size", shared: true) ?>
        </span>
        <span role="columnheader" class="sf-date-head"<?= $ariaSort('date') ?>><?= $sortButton('date', 'Date', 'Sort by the date the file was staged') ?></span>
        <span role="columnheader" class="sf-actions-head">Actions</span>
    </div>
    <?php
    // A row its own run is installing is in no count and on no page of the pager, so it stands
    // above the rows that wait, under a heading of its own, and every number stands over its rows.
    // The first row under the header or a heading is marked `--lead` here, which draws it without
    // the divider above it, because a rule that chose it by the element before it would have the
    // browser restyle every later row each time a row came or went before them.
    $installingCount = count($staged['installingRows']);
    if ($installingCount > 0): ?>
        <div class="sf-group sf-group--lead" id="staged-group-installing" role="row"><span role="cell" aria-colspan="5">Being installed now</span></div>
    <?php endif;
    foreach ([...$staged['installingRows'], ...$staged['rows']] as $at => $row):
        if ($installingCount > 0 && $at === $installingCount): ?>
            <div class="sf-group" id="staged-group-waiting" role="row"><span role="cell" aria-colspan="5">Waiting for approval</span></div>
        <?php endif;
        $lead = $at === 0 || ($installingCount > 0 && $at === $installingCount);
        if (isset($row['standIn'])): ?>
            <div class="sf-item<?= $lead ? ' sf-item--lead' : '' ?><?= $row['accepting'] ? ' is-accepting' : '' ?>" id="staged-row-<?= ViewEscape::escape(Cast::toInt($row['id'])) ?>" data-morph-same="sf-item--lead is-accepting"></div>
            <?php continue;
        endif;
        /** @var array{id: int, jobId: int, taskKey: string, taskLabel: string, stagedAt: string, mediaFileId: int, fileName: string, path: string, extension: string, tags: list<array{text: string, kind: string}>, isSplit: bool, originalBytes: int, outputBytes: int, size: array{added: bool, changed: bool, original: string, output: string, percent: string, diff: string, state: string, fill: float, tip: string}, acceptTip: string, outputs: list<array{index: int, name: string, path: string, copyPath: string, copyTip: string, copyLabel: string, extension: string, isPart: bool, startSeconds: float|null, lengthSeconds: float|null, start: string, length: string, size: string, missing: bool, answered: bool, placed: bool, editCues: bool, checkSpelling: bool, cues: string, cuesNote: string, subtitles: list<array{name: string, path: string, copyPath: string, copyTip: string, copyLabel: string, size: string, missing: bool}>}>, subtitleOutputs: list<array{name: string, format: string, viewUrl: string, compareUrl: string, editFileId: int, editStagedId: int, editTrack: int, checkSpelling: bool, cues: string, cuesNote: string}>, hasCues: bool, cuts: list<array{at: string, share: float, width: float, label: string}>, subtitlesTrashedWhole: list<string>, hasChanges: bool, reviewReason: string|null, reasonOnChip: bool, notes: list<string>, accepting: bool, installing: bool, trashed: bool, originalInTrash: int|null, adjustments: list<array{label: string, tip: string, kind: string, editor: string, item: string}>, rerunnable: bool} $row */
        $id = $row['id'];
        $size = $row['size'];
        $accepting = $row['accepting'] ? ' disabled' : '';
        ?>
        <?php // A row an Accept run already covers stays until the run installs it, and takes no second decision.?>
        <div class="sf-item<?= $lead ? ' sf-item--lead' : '' ?><?= $row['accepting'] ? ' is-accepting' : '' ?>" data-staged-row data-id="<?= ViewEscape::escape($id) ?>" id="staged-row-<?= ViewEscape::escape($id) ?>" data-task="<?= ViewEscape::escape($row['taskKey']) ?>" data-job="<?= ViewEscape::escape($row['jobId']) ?>"<?= $row['reviewReason'] !== null ? ' data-needs-look' : '' ?><?= $row['trashed'] ? ' data-trashed' : '' ?><?php if ($row['installing']): ?> data-installing="<?= ViewEscape::escape($row['mediaFileId']) ?>"<?php endif; ?>
             data-original-bytes="<?= ViewEscape::escape($row['originalBytes']) ?>" data-output-bytes="<?= ViewEscape::escape($row['outputBytes']) ?>"<?= RowMenu::row('staged-file', $row['fileName']) ?><?= RowMenu::paths([['path' => $row['path'], 'folder' => false]]) ?>>
            <div class="sf-row" role="row">
                <span role="cell" class="sf-check-cell"><label class="checkbox-hit-area"><input type="checkbox" class="sf-check" data-action-change="staged.select" aria-label="Select <?= ViewEscape::escape($row['fileName']) ?>"<?= $accepting ?>><span class="checkbox-hit-area__ring"></span></label></span>
                <span role="cell" class="sf-file">
                    <span class="sf-name" data-tooltip="<?= ViewEscape::escape($row['path']) ?>"><?= ViewEscape::name($row['fileName']) ?></span>
                    <span class="sf-meta">
                        <span class="sf-task-name"><?= ViewEscape::escape($row['taskLabel']) ?></span>
                        <a href="<?= ViewEscape::escape(AppLink::url(AppDestination::Staged, query: ['job' => $row['jobId']])) ?>" class="sf-run-link" data-action="staged.filter-run" data-job="<?= ViewEscape::escape($row['jobId']) ?>"
                           data-tooltip="Show only this run">Task #<?= ViewEscape::escape($row['jobId']) ?></a>
                        <?php if ($row['tags'] !== []): ?>
                            <span class="sf-tags">
                                <?php foreach ($row['tags'] as $tag): ?>
                                    <?= match ($tag['kind']) {
                                        'split' => Badge::html($tag['text'], BadgeTone::Info, icon: Icon::StagedSplit),
                                        // A reason the same for every file of the task is read under the pointer.
                                        'warn' => Badge::html($tag['text'], BadgeTone::Warning, icon: Icon::StagedNeedsLook,
                                            attributes: $row['reasonOnChip'] && $row['reviewReason'] !== null ? ['data-tooltip' => NameMark::plain($row['reviewReason'])] : []),
                                        'installing' => Badge::open(BadgeTone::Info, attributes: ['data-tooltip' => 'Its run is putting the output in place now']) . Icon::BusySpinner->html('fa-spin') . ViewEscape::escape($tag['text']) . Badge::close(),
                                        default => Badge::html($tag['text']),
                                    } ?>
                                <?php endforeach; ?>
                            </span>
                        <?php endif; ?>
                    </span>
                    <?php if ($row['reviewReason'] !== null && !$row['reasonOnChip']): ?>
                        <span class="sf-warnline"><i class="<?= Icon::StagedNeedsLook->classes() ?>" aria-hidden="true"></i> <span><?= OptionName::marked($row['reviewReason']) ?></span></span>
                    <?php endif; ?>
                    <?php foreach ($row['notes'] as $note): ?>
                        <span class="sf-noteline"><i class="<?= Icon::StatusInfo->classes() ?>" aria-hidden="true"></i> <span><?= OptionName::marked($note) ?></span></span>
                    <?php endforeach; ?>
                </span>
                <?php if ($size['added']): ?>
                <div role="cell" class="sf-size sf-size--added" data-tooltip="<?= ViewEscape::escape($size['tip']) ?>">
                    <span class="sf-size-line"><b>+<?= ViewEscape::escape($size['output']) ?></b></span>
                    <span class="sf-size-diff">Added</span>
                </div>
                <?php else: ?>
                <div role="cell" class="sf-size sf-size--<?= ViewEscape::escape($size['state']) ?>">
                    <span class="sf-size-line"><b><?= ViewEscape::escape($size['original']) ?></b><i class="<?= Icon::ChangedTo->classes() ?>" role="img" aria-label="to"></i><b><?= ViewEscape::escape($size['output']) ?></b></span>
                    <?php if ($size['changed']): ?>
                        <strong class="sf-size-percent"><?= ViewEscape::escape($size['percent']) ?></strong>
                        <div class="sf-size-bar" aria-hidden="true">
                            <?= Progress::html(Cast::toFloat($size['fill']), small: true) ?>
                            <?php if ($size['state'] === 'larger'): ?><span class="sf-size-over"></span><?php endif; ?>
                        </div>
                    <?php endif; ?>
                    <span class="sf-size-diff"><?= ViewEscape::escape($size['diff']) ?></span>
                </div>
                <?php endif; ?>
                <span role="cell" class="sf-date"><?= $when($row['stagedAt']) ?></span>
                <span role="cell" class="sf-actions">
                    <?php // The labels drop below the Full tier, so each button carries its name in aria-label.?>
                    <button type="button" class="btn btn--sm sf-toggle" data-action="staged.toggle-panel" data-panel="outputs" data-row-action="outputs" aria-expanded="false"
                            aria-label="Outputs" data-tooltip="Preview the output files">
                        <i class="<?= Icon::StagedOutputs->classes() ?>" aria-hidden="true"></i><span class="sf-btn-label">Outputs</span><i class="fa-solid fa-chevron-down sf-chevron" aria-hidden="true"></i>
                    </button>
                    <button type="button" class="btn btn--sm sf-toggle" data-action="staged.toggle-panel" data-panel="changes" data-row-action="changes" aria-expanded="false" aria-label="Changes"
                            <?= $row['hasChanges'] ? 'data-tooltip="What differs from the original"' : 'aria-disabled="true" data-tooltip="This output was not probed and its report lists nothing, so only its size is known"' ?>>
                        <i class="<?= Icon::StagedChanges->classes() ?>" aria-hidden="true"></i><span class="sf-btn-label">Changes</span><i class="fa-solid fa-chevron-down sf-chevron" aria-hidden="true"></i>
                    </button>
                    <?php // The commit is last, as in a dialog's action row, so Reject comes before Accept.?>
                    <button type="button" class="btn btn--sm btn--icon btn--danger sf-reject" data-action="staged.reject" data-row-action="reject" data-tooltip="Keep the original and remove the output" aria-label="Reject <?= ViewEscape::escape($row['fileName']) ?>"<?= $accepting ?>>
                        <i class="<?= Icon::StagedReject->classes() ?>" aria-hidden="true"></i>
                    </button>
                    <button type="button" class="btn btn--sm btn--primary sf-accept" data-action="staged.accept" data-row-action="accept" aria-label="Accept <?= ViewEscape::escape($row['fileName']) ?>"
                            data-tooltip="<?= $row['installing'] ? 'Being installed by its run' : ($row['accepting'] ? 'Being accepted' : ViewEscape::escape($row['acceptTip'])) ?>"<?= $accepting ?>>
                        <i class="<?= Icon::StagedAccept->classes() ?>" aria-hidden="true"></i><span class="sf-btn-label">Accept</span>
                    </button>
                </span>
            </div>

            <div class="sf-fold" data-panel="outputs" hidden>
                <div>
                    <h4 class="sf-fold-head">
                        <i class="<?= Icon::StagedOutputs->classes() ?>" aria-hidden="true"></i> Outputs
                        <span class="sf-spacer"></span>
                        <?php foreach ($row['adjustments'] as $adjustment): ?>
                            <button type="button" class="btn btn--sm" data-action="staged.adjust" data-id="<?= ViewEscape::escape($id) ?>"
                                    data-kind="<?= ViewEscape::escape($adjustment['kind']) ?>" data-editor="<?= ViewEscape::escape($adjustment['editor']) ?>"
                                    data-item="<?= ViewEscape::escape($adjustment['item']) ?>"
                                    data-tooltip="<?= ViewEscape::escape($adjustment['tip']) ?>">
                                <i class="<?= Icon::StagedAdjust->classes() ?>" aria-hidden="true"></i> <?= ViewEscape::escape($adjustment['label']) ?>
                            </button>
                        <?php endforeach; ?>
                        <?php if ($row['rerunnable']): ?>
                            <button type="button" class="btn btn--sm" data-action="staged.rerun"
                                    data-tooltip="Open Run Task on this file with the options of the run that staged it">
                                <i class="<?= Icon::StagedRunAgain->classes() ?>" aria-hidden="true"></i> Run Again with Other Options
                            </button>
                        <?php endif; ?>
                        <?php if (PreviewableMedia::isPreviewable($row['extension']) && $row['originalInTrash'] !== null): ?>
                            <?php // A stopped split already sent the original to the trash, so it plays from there until Accept or Reject.?>
                            <?php $originalTip = 'Play the original from the trash, ' . $row['fileName']; ?>
                            <button type="button" class="btn btn--sm" data-action="preview.open-staged" data-staged-id="<?= ViewEscape::escape($id) ?>" data-index="<?= ViewEscape::escape($row['originalInTrash']) ?>"
                                    data-ext="<?= ViewEscape::escape($row['extension']) ?>" data-label="<?= ViewEscape::escape($row['fileName']) ?>"
                                    data-tooltip="<?= ViewEscape::escape($originalTip) ?>" aria-label="<?= ViewEscape::escape($originalTip) ?>">
                                <i class="<?= Icon::StagedPlay->classes() ?>" aria-hidden="true"></i> Original
                            </button>
                        <?php elseif (PreviewableMedia::isPreviewable($row['extension'])): ?>
                            <?php $originalTip = 'Play the original, ' . $row['fileName']; ?>
                            <button type="button" class="btn btn--sm" data-action="preview.open" data-file-id="<?= ViewEscape::escape($row['mediaFileId']) ?>"
                                    data-ext="<?= ViewEscape::escape($row['extension']) ?>" data-label="<?= ViewEscape::escape($row['fileName']) ?>"
                                    data-tooltip="<?= ViewEscape::escape($originalTip) ?>" aria-label="<?= ViewEscape::escape($originalTip) ?>">
                                <i class="<?= Icon::StagedPlay->classes() ?>" aria-hidden="true"></i> Original
                            </button>
                        <?php endif; ?>
                    </h4>
                    <?php if ($row['cuts'] !== []): ?>
                        <div class="sf-timeline-wrap">
                            <div class="sf-timeline">
                                <?php foreach ($row['cuts'] as $n => $cut): ?>
                                    <div class="sf-part <?= $n % 2 === 0 ? 'sf-part--odd' : 'sf-part--even' ?>" style="width: <?= ViewEscape::escape($cut['width']) ?>%"><?= ViewEscape::escape($cut['label']) ?></div>
                                <?php endforeach; ?>
                            </div>
                            <?php foreach ($row['cuts'] as $n => $cut): ?>
                                <?php if ($n > 0): ?>
                                    <span class="sf-cut" style="left: <?= ViewEscape::escape($cut['share']) ?>%"><em>Cut at <?= ViewEscape::escape($cut['at']) ?></em></span>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                    <div class="sf-out-row sf-out-row--head">
                        <?php // The second column holds where a split's part starts, or the cue count of each subtitle output, which no split has.?>
                        <span>File</span><span><?= $row['isSplit'] ? 'Starts' : ($row['hasCues'] ? 'Cues' : '') ?></span><span>Length</span><span>Size</span><span></span>
                    </div>
                    <?php $partNumber = 0; ?>
                    <?php foreach ($row['outputs'] as $output):
                        $playable = $output['answered'] && !$output['missing'] && !$output['placed'] && PreviewableMedia::isPlayable($output['extension']);
                        // Each play button names what it plays, and its tooltip and aria-label add the file's name.
                        $play = static fn(float $offset, string $label, Icon $icon, string $tip): string => '<button type="button" class="btn btn--sm" data-action="staged.play"'
                            . ' data-id="' . ViewEscape::escape($id) . '" data-index="' . ViewEscape::escape($output['index']) . '" data-offset="' . ViewEscape::escape($offset) . '"'
                            . ' data-ext="' . ViewEscape::escape($output['extension']) . '" data-label="' . ViewEscape::escape($output['name']) . '"'
                            . ' data-tooltip="' . ViewEscape::escape($tip . ', ' . $output['name']) . '" aria-label="' . ViewEscape::escape($tip . ', ' . $output['name']) . '">'
                            . '<i class="' . $icon->classes() . '" aria-hidden="true"></i> ' . ViewEscape::escape($label) . '</button>';
                        $part = 'Part ' . ($partNumber + 1);
                        ?>
                        <div class="sf-out-row">
                            <span class="copy-slot"><span class="sf-out-name"<?= ValueTitle::attribute($output['name']) ?>><?= ViewEscape::name($output['name']) ?></span><button type="button" class="copy-slot__button" data-action="clipboard.copy"
                                    data-copy-text="<?= ViewEscape::escape($output['copyPath']) ?>" data-tooltip="<?= ViewEscape::escape($output['copyTip']) ?>" aria-label="<?= ViewEscape::escape($output['copyLabel']) ?>"><?= Icon::CopyOutline->html() ?></button></span>
                            <span><?= ViewEscape::escape($output['start'] !== '' ? $output['start'] : $output['cues']) ?></span>
                            <span><?= ViewEscape::escape($output['length']) ?></span>
                            <span<?= $output['missing'] ? ' class="sf-out-missing"' : '' ?>><?= ViewEscape::escape($output['size']) ?></span>
                            <span class="sf-out-play">
                                <?php if ($output['editCues']): ?>
                                    <?php $editTip = 'Edit the cues of ' . $output['name'] . ' in Edit Subtitles'; ?>
                                    <button type="button" class="btn btn--sm" data-action="staged.adjust" data-id="<?= ViewEscape::escape($id) ?>" data-kind="open-editor" data-editor="edit-subtitles" data-file="<?= ViewEscape::escape($output['index']) ?>"
                                            data-tooltip="<?= ViewEscape::escape($editTip) ?>" aria-label="<?= ViewEscape::escape($editTip) ?>"><i class="<?= Icon::StagedAdjust->classes() ?>" aria-hidden="true"></i> Edit Cues</button>
                                <?php endif; ?>
                                <?php if ($output['checkSpelling']): ?>
                                    <?php $spellingTip = 'Read the text of ' . $output['name'] . ' under the images it was read from'; ?>
                                    <button type="button" class="btn btn--sm" data-action="staged.adjust" data-id="<?= ViewEscape::escape($id) ?>" data-kind="open-editor" data-editor="edit-subtitles" data-step="spelling" data-file="<?= ViewEscape::escape($output['index']) ?>"
                                            data-tooltip="<?= ViewEscape::escape($spellingTip) ?>" aria-label="<?= ViewEscape::escape($spellingTip) ?>"><?= Icon::SubtitleSpelling->html() ?> Check Spelling</button>
                                <?php endif; ?>
                                <?php if ($playable && $output['isPart'] && $partNumber === 0): ?>
                                    <?= $play(0.0, $part, Icon::StagedPlay, 'Play ' . strtolower($part)) ?>
                                    <?php // Ten seconds show whether the part ends well at its cut, and fewer often fall inside the silence after the last line.?>
                                    <?= $play(max(0.0, ($output['lengthSeconds'] ?? 0.0) - 10.0), 'Last 10 s', Icon::StagedPlayEnd, 'Play the last 10 s of ' . strtolower($part) . ' before the cut') ?>
                                <?php elseif ($playable && $output['isPart']): ?>
                                    <?= $play(0.0, $part, Icon::StagedPlay, 'Play ' . strtolower($part) . ' from the cut that starts it') ?>
                                <?php elseif ($playable): ?>
                                    <?= $play(0.0, 'Output', Icon::StagedPlay, 'Play the output') ?>
                                <?php endif; ?>
                            </span>
                        </div>
                        <?php if ($output['cuesNote'] !== ''): ?>
                            <p class="sf-noteline sf-out-note"><i class="<?= Icon::StatusInfo->classes() ?>" aria-hidden="true"></i> <span><?= ViewEscape::name($output['name']) ?>: <?= OptionName::marked($output['cuesNote']) ?></span></p>
                        <?php endif; ?>
                        <?php // A part's own subtitle pieces follow it, each by the name the part's folder gives it.?>
                        <?php foreach ($output['subtitles'] as $subtitle): ?>
                            <div class="sf-out-row sf-out-row--subtitle">
                                <span class="sf-out-subtitle"><i class="<?= Icon::SubtitleFile->classes() ?>" aria-hidden="true"></i><span class="copy-slot"><span class="sf-out-name"<?= ValueTitle::attribute($subtitle['name']) ?>><?= ViewEscape::name($subtitle['name']) ?></span><button type="button" class="copy-slot__button" data-action="clipboard.copy"
                                        data-copy-text="<?= ViewEscape::escape($subtitle['copyPath']) ?>" data-tooltip="<?= ViewEscape::escape($subtitle['copyTip']) ?>" aria-label="<?= ViewEscape::escape($subtitle['copyLabel']) ?>"><?= Icon::CopyOutline->html() ?></button></span></span>
                                <span></span>
                                <span></span>
                                <span<?= $subtitle['missing'] ? ' class="sf-out-missing"' : '' ?>><?= ViewEscape::escape($subtitle['size']) ?></span>
                                <span></span>
                            </div>
                        <?php endforeach; ?>
                        <?php if ($output['isPart']) { $partNumber++; } ?>
                    <?php endforeach; ?>
                    <?php // Each subtitle track the run wrote into the video, read out of the staged video.?>
                    <?php foreach ($row['subtitleOutputs'] as $control): ?>
                        <div class="sf-out-row sf-out-row--subtitle">
                            <span class="sf-out-subtitle"><i class="<?= Icon::SubtitleFile->classes() ?>" aria-hidden="true"></i><span class="sf-out-name"<?= ValueTitle::attribute($control['name']) ?>><?= ViewEscape::name($control['name']) ?></span></span>
                            <span><?= ViewEscape::escape($control['cues']) ?></span>
                            <span></span>
                            <span></span>
                            <span class="sf-out-play">
                                <?php $viewTip = 'View the subtitle track the run wrote, ' . $control['name']; ?>
                                <button type="button" class="btn btn--sm" data-action="preview.open-subtitle-track" data-url="<?= ViewEscape::escape($control['viewUrl']) ?>" data-format="<?= ViewEscape::escape($control['format']) ?>" data-label="<?= ViewEscape::escape($control['name']) ?>"
                                        data-tooltip="<?= ViewEscape::escape($viewTip) ?>" aria-label="<?= ViewEscape::escape($viewTip) ?>">
                                    <i class="<?= Icon::previewControl(false)->classes() ?>" aria-hidden="true"></i> View
                                </button>
                                <?php if ($control['compareUrl'] !== ''): ?>
                                    <?php $compareTip = 'Compare the subtitle track the run wrote with the track it was made from, ' . $control['name']; ?>
                                    <button type="button" class="btn btn--sm" hx-get="<?= ViewEscape::escape($control['compareUrl']) ?>" hx-target="#task-log-modal-anchor" hx-swap="innerHTML"
                                            data-tooltip="<?= ViewEscape::escape($compareTip) ?>" aria-label="<?= ViewEscape::escape($compareTip) ?>">
                                        <i class="<?= Icon::CompareVersions->classes() ?>" aria-hidden="true"></i> Compare
                                    </button>
                                <?php endif; ?>
                                <?php $editTip = 'Edit the cues of the subtitle track the run wrote, ' . $control['name'] . ', in the copy that waits here'; ?>
                                <button type="button" class="btn btn--sm" data-action="subtitle-output.edit" data-staged-id="<?= (int) $control['editStagedId'] ?>" data-track="<?= (int) $control['editTrack'] ?>"
                                        data-tooltip="<?= ViewEscape::escape($editTip) ?>" aria-label="<?= ViewEscape::escape($editTip) ?>">
                                    <i class="<?= Icon::EditSubtitles->classes() ?>" aria-hidden="true"></i> Edit
                                </button>
                                <?php if ($control['checkSpelling']): ?>
                                    <?php $spellingTip = 'Read the text of ' . $control['name'] . ' under the images it was read from'; ?>
                                    <button type="button" class="btn btn--sm" data-action="subtitle-output.edit" data-step="spelling" data-staged-id="<?= (int) $control['editStagedId'] ?>" data-track="<?= (int) $control['editTrack'] ?>"
                                            data-tooltip="<?= ViewEscape::escape($spellingTip) ?>" aria-label="<?= ViewEscape::escape($spellingTip) ?>"><?= Icon::SubtitleSpelling->html() ?> Check Spelling</button>
                                <?php endif; ?>
                            </span>
                        </div>
                        <?php if ($control['cuesNote'] !== ''): ?>
                            <p class="sf-noteline sf-out-note"><i class="<?= Icon::StatusInfo->classes() ?>" aria-hidden="true"></i> <span><?= ViewEscape::name($control['name']) ?>: <?= OptionName::marked($control['cuesNote']) ?></span></p>
                        <?php endif; ?>
                    <?php endforeach; ?>
                    <?php foreach ($row['subtitlesTrashedWhole'] as $trashedName): ?>
                        <p class="sf-noteline sf-out-note"><i class="<?= Icon::StatusInfo->classes() ?>" aria-hidden="true"></i> <span><?= ViewEscape::name($trashedName) ?> cannot be cut at the parts, so it goes to the trash with the original.</span></p>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="sf-fold" data-panel="changes" hidden>
                <div data-changes-url="/partials/staged/<?= ViewEscape::escape($id) ?>/changes" data-script-filled>
                    <?= EmptyState::loading('Comparing with the original…') ?>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
    <?php if ($staged['rows'] === []): ?>
        <?= EmptyState::line($totals['count'] === 0 ? 'No files are waiting for approval.' : ($installingCount > 0 ? 'No other staged file matches this filter.' : 'No staged file matches this filter.')) ?>
    <?php endif; ?>
</div>

<?php
$pagination = [
    'id'              => 'staged-files-pagination',
    'ariaLabel'       => 'Staged file pages',
    'page'            => $paging['page'],
    'perPage'         => $paging['pageSize'],
    'total'           => $paging['total'],
    'totalPages'      => $paging['totalPages'],
    'rangeStart'      => $paging['rangeStart'],
    'rangeEnd'        => $paging['rangeEnd'],
    'itemSingular'    => 'file',
    'itemPlural'      => 'files',
    'pageSizeOptions' => array_map(static fn(int $size): array => ['value' => (string) $size, 'label' => (string) $size], SettingsRegistry::STAGED_FILES_PAGE_SIZES),
    'pageSizeName'    => 'page_size',
    'pageSizeComboId' => 'staged-files-page-size',
    'pageSizeAttributes' => [
        'hx-get'     => '/partials/staged',
        'hx-target'  => '#staged-files',
        'hx-swap'    => 'innerHTML',
        'hx-include' => "#staged-files [data-staged-param], #staged-files input[name='page_size']",
        'hx-trigger' => 'change',
        'hx-vals'    => '{"page":"1"}',
    ],
    'pageAttributes' => [
        'hx-get'     => '/partials/staged',
        'hx-target'  => '#staged-files',
        'hx-swap'    => 'innerHTML',
        'hx-include' => "#staged-files [data-staged-param], #staged-files input[name='page_size']",
        'hx-vals'    => '{"page":"{page}"}',
    ],
];
require __DIR__ . '/pagination.php';
?>

<div class="bulk-bar" data-staged-bulk hidden>
    <strong data-bulk-count></strong>
    <span class="bulk-bar-note" data-bulk-size></span>
    <button type="button" class="btn" data-action="staged.clear">Clear</button>
    <span class="bulk-bar-spacer"></span>
    <button type="button" class="btn bulk-bar-danger" data-action="staged.reject-selected">
        <i class="<?= Icon::StagedReject->classes() ?>" aria-hidden="true"></i> Reject
    </button>
    <button type="button" class="btn" data-action="staged.rerun-selected" data-tooltip="Open Run Task on these files with the options of the run that staged the newest of them">
        <i class="<?= Icon::StagedRunAgain->classes() ?>" aria-hidden="true"></i> Run Again with Other Options
    </button>
    <button type="button" class="btn btn--primary" data-action="staged.accept-selected">
        <i class="<?= Icon::StagedAccept->classes() ?>" aria-hidden="true"></i> Accept
    </button>
</div>
