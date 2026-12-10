<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Library\Files\TrashLedgerSource;
use App\Library\Files\TrashLedgerState;
use App\Tasks\System\FindUnrecordedTrashSystemTask;
use App\Web\Presenters\Callout;
use App\Web\Presenters\LibraryAccessLink;
use App\Web\Presenters\SearchField;
use App\Web\Presenters\ViewEscape;

/**
 * Trashed Files section of the Trash settings page: Find Unrecorded Files, what Empty Trash would
 * delete and its button in the section header, the line that says what Find Unrecorded Files
 * found, the state, source, task and search
 * filters in the table toolbar, and the ledger under them. The card is `#trash-filters`,
 * the container every request includes, so the filters and the pager's rows-per-page
 * travel with each fetch. The table fetches `/settings/trash/table` on the `refresh`
 * event `app/settings-trash` fires after a restore. The card holds no field of the page
 * form. All variables and closures below are inherited from the page.
 *
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 * @var string $search
 * @var string $state
 * @var string $source
 * @var string $task
 * @var list<array{value: string, label: string}> $taskOptions
 * @var bool $libraryReadOnly The per-request template global.
 */

// The header's buttons and count, which app/settings-trash keeps.
$emptyTrashHtml = '<button data-setting-key="trash.find_unrecorded" data-setting-section="trashed-files" type="button" id="trash-find-unrecorded" class="btn btn--sm"'
    . ' data-all-recorded="' . ViewEscape::escape(FindUnrecordedTrashSystemTask::ALL_RECORDED) . '"'
    . ' data-tooltip="Lists the files in the trash that no record names">Find Unrecorded Files</button>'
    . '<span id="trash-empty-total" class="trash-empty-total" aria-live="polite">Counting…</span>'
    . '<button type="button" id="trash-empty" class="btn btn--sm btn--danger"'
    . ' data-setting-key="trash.empty" data-setting-section="trashed-files" disabled data-tooltip="Counting matching files">Empty Trash</button>';
?>
<section class="settings-section" id="trashed-files">
    <?= $sectionHead('trashed-files', $emptyTrashHtml) ?>
    <?= ($libraryReadOnly ?? false) ? LibraryAccessLink::callout('Restore and Empty Trash are off') : '' ?>
    <?= Callout::html('', attributes: ['id' => 'trash-find-status', 'role' => 'status', 'aria-live' => 'polite']) ?>
    <div id="trash-filters" class="card card--flush card--clip" data-settings-form-exclude>
        <input type="hidden" name="sort" value="<?= ViewEscape::escape(Cast::toString(($sortManual ?? false) ? ($sort ?? 'trashed') : '')) ?>">
        <input type="hidden" name="direction" value="<?= ViewEscape::escape(Cast::toString($direction ?? 'desc')) ?>">
        <div class="list-toolbar list-toolbar--inset list-toolbar--pinned">
            <div id="trash-filter-state" data-tooltip="State"
                 data-combo="<?= ViewEscape::jsonAttribute(['name' => 'state', 'options' => TrashLedgerState::options(), 'value' => $state, 'className' => 'combobox--sm']) ?>"
                 hx-get="/settings/trash/table" hx-target="#trash-table" hx-include="#trash-filters" hx-trigger="change"></div>
            <div id="trash-filter-source" data-tooltip="Source"
                 data-combo="<?= ViewEscape::jsonAttribute(['name' => 'source', 'options' => TrashLedgerSource::options(), 'value' => $source, 'className' => 'combobox--sm']) ?>"
                 hx-get="/settings/trash/table" hx-target="#trash-table" hx-include="#trash-filters" hx-trigger="change"></div>
            <div id="trash-filter-task" data-tooltip="Task"
                 data-combo="<?= ViewEscape::jsonAttribute(['name' => 'task', 'options' => $taskOptions, 'value' => $task, 'className' => 'combobox--sm']) ?>"
                 hx-get="/settings/trash/table" hx-target="#trash-table" hx-include="#trash-filters" hx-trigger="change"></div>
            <?= SearchField::open(small: true) ?>
            <input id="trash-filter-q" class="search-field-input" type="search" name="q" value="<?= ViewEscape::escape($search) ?>" placeholder="Search filenames and folders"
                   aria-label="Search trashed files" autocomplete="off"
                   hx-get="/settings/trash/table" hx-target="#trash-table" hx-include="#trash-filters"
                   hx-trigger="input changed delay:400ms, search">
            <?= SearchField::close() ?>
        </div>
        <p id="trash-selection-count" class="data-table-caption" aria-live="polite" hidden></p>
        <?php // data-live-morph patches each answer in place, so an action draws again only the rows that
        // changed, and app/settings-trash puts the columns and the selection back after each swap.?>
        <div id="trash-table" data-live-morph
             hx-get="/settings/trash/table"
             hx-target="this"
             hx-trigger="refresh"
             hx-include="#trash-filters"
             hx-swap="innerHTML">
            <?php require __DIR__ . '/../../trash-table.php'; ?>
        </div>
    </div>
</section>
