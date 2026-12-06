<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Web\Config\SettingsDestination;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The database storage table, GET /partials/settings/database-size.
 *
 * One row per SQLite file the app maintains, plus a total. It fills the flush card of
 * the Storage section on Settings → Database, and that card re-fetches it on the
 * `refresh` event after any action that can change the numbers, such as optimize,
 * orphan purge or restore. A size shown once at page load would keep claiming the
 * pre-VACUUM figure until the page was reloaded, which is when the user is looking
 * for proof the VACUUM did something.
 *
 * It is the shell's table (docs/SETTINGS_UI.md), because this is a list of
 * like-for-like measurements: columns line the numbers up so they can be compared, and
 * the caveats are said once, under the table. The write-ahead log and reclaimable columns
 * leave below 1200px and the size stays.
 *
 * The reclaimable column is the freelist, which is space inside the size beside it rather
 * than on top of it, so it is never added to the total. It is what Optimize would hand
 * back to the disk. A rebuilding upgrade such as v72 leaves about 1.5 GB there on a
 * large library, and without this column that growth reads as a leak.
 *
 * Variables injected by SettingsBackupController::databaseSizePartial():
 *
 * @param list<array{label: string, path: string, exists: bool, size: string, wal: string, reclaimable?: string}> $rows
 * @param string $total formatted grand total, including write-ahead logs
 * @param array{versions: int, count: string, share: string, size: string}|null $history file history measurement, its count and its formatted figures
 * @param array{files: int, count: string, size: string, oldest: string|null}|null $mediaInfoHistory snapshot measurement, its count and its formatted figures
 * @param int $mediaInfoHistoryDays the MediaInfo History setting, where 0 keeps none
 */

/** @var list<array{label: string, path: string, exists: bool, size: string, wal: string, reclaimable?: string}> $rows */
$rows = $rows ?? [];
$total = Cast::toString($total ?? '');
/** @var array{versions: int, count: string, share: string, size: string}|null $history */
$history = $history ?? null;
/** @var array{files: int, count: string, size: string, oldest: string|null}|null $mediaInfoHistory */
$mediaInfoHistory = $mediaInfoHistory ?? null;
$mediaInfoHistoryDays = Cast::toInt($mediaInfoHistoryDays ?? 0);
/** @var \App\Core\Utils\DateFormatter|null $dateFormatter */
$dateFormatter = $dateFormatter ?? null;
// The number of days the setting keeps now, which leads the measured line.
$mediaInfoDaysHtml = $mediaInfoHistoryDays > 0
    ? 'It is kept for ' . ViewEscape::escape(CountFormatter::withNoun($mediaInfoHistoryDays, 'day', 'days')) . '.'
    : 'None is kept now.';

// $showHostPath, because these are database files on the machine running the app.
require __DIR__ . '/_path-display.php';
/** @var callable(string): string $showHostPath */

$anyWal = false;
$anyReclaimable = false;
foreach ($rows as $row) {
    if ($row['wal'] !== '') {
        $anyWal = true;
    }
    if (($row['reclaimable'] ?? '') !== '') {
        $anyReclaimable = true;
    }
}
?>
<table class="data-table data-table--share data-table--lg data-table--one-line data-table--inset">
    <thead>
    <tr>
        <th class="data-table__fit">Database</th>
        <th>File</th>
        <th class="data-table__num settings-col-wide">Write-Ahead Log</th>
        <th class="data-table__num settings-col-wide">Reclaimable</th>
        <th class="data-table__num">Size</th>
    </tr>
    </thead>
    <tbody>
    <?php foreach ($rows as $row): ?>
        <tr>
            <td class="data-table__fit"><strong><?= ViewEscape::escape($row['label']) ?></strong></td>
            <?php // Every figure and path in this table is a measurement of THIS machine, so
                  // the whole lot carries the visual-suite markers. See
                  // tests/Visual/visual-helpers.js. The path takes the clipped form
                  // because its length varies with the data root, and the numbers sit
                  // in fixed columns and can be hidden.?>
            <td class="data-table__fill data-table__mono"
               <?= ValueTitle::attribute($showHostPath($row['path'])) ?> data-visual-nondeterministic="text"><?= ViewEscape::shownPath($showHostPath($row['path'])) ?></td>
            <?php if (!$row['exists']): ?>
                <td class="data-table__num settings-col-wide"></td>
                <td class="data-table__num settings-col-wide"></td>
                <td class="data-table__num data-table__muted">Not created yet</td>
            <?php else: ?>
                <td class="data-table__num settings-col-wide" data-visual-nondeterministic>
                    <?= $row['wal'] !== '' ? ViewEscape::escape($row['wal']) : '<span class="data-table__none">&mdash;</span>' ?>
                </td>
                <td class="data-table__num settings-col-wide" data-visual-nondeterministic>
                    <?= ($row['reclaimable'] ?? '') !== '' ? ViewEscape::escape($row['reclaimable'] ?? '') : '<span class="data-table__none">&mdash;</span>' ?>
                </td>
                <td class="data-table__num" data-visual-nondeterministic><?= ViewEscape::escape($row['size']) ?></td>
            <?php endif; ?>
        </tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot>
    <tr class="data-table__total">
        <td class="data-table__fit">Total on disk</td>
        <td></td>
        <td class="settings-col-wide"></td>
        <td class="settings-col-wide"></td>
        <td class="data-table__num" data-visual-nondeterministic><?= ViewEscape::escape($total) ?></td>
    </tr>
    </tfoot>
</table>
<?php
// Each history is one sentence under its description, as the page's other facts read. A size
// keeps its number and its unit on one line.
if ($history === null) {
    $historyHtml = 'Measurement unavailable';
} elseif ($history['versions'] === 0) {
    $historyHtml = 'No earlier versions are kept yet.';
} else {
    $one = $history['versions'] === 1;
    $historyHtml = ViewEscape::escape($history['count']) . ($one ? ' takes' : ' take') . ' about ' . ViewEscape::escape(str_replace(' ', "\u{00A0}", $history['size'])) . '. '
        . ($one ? 'It is ' : 'They are ') . ViewEscape::escape($history['share']) . ' of the files the database lists.';
}
if ($mediaInfoHistory === null) {
    $mediaInfoHtml = 'Measurement unavailable';
} elseif ($mediaInfoHistory['files'] === 0) {
    $mediaInfoHtml = 'No replaced files are kept yet.';
} else {
    $oldest = $mediaInfoHistory['oldest'];
    $mediaInfoHtml = ViewEscape::escape($mediaInfoHistory['count']) . ($mediaInfoHistory['files'] === 1 ? ' takes' : ' take') . ' about ' . ViewEscape::escape(str_replace(' ', "\u{00A0}", $mediaInfoHistory['size'])) . '.'
        . ($oldest === null ? '' : ' The oldest is from ' . ($dateFormatter !== null ? $dateFormatter->eventHtml($oldest) : ViewEscape::escape($oldest)) . '.');
}
?>
<div class="settings-section-rows">
    <div class="settings-row" data-setting-key="database.file_history" data-setting-section="storage">
        <div class="settings-row-key">
            <strong>File History</strong>
            <span class="settings-row-desc">The database keeps every earlier version of a file, so a file's past can be shown.
                The size is an estimate of their records and indexes, and is part of the library's size above.</span>
            <span class="settings-row-desc" data-visual-nondeterministic="text"><?= $historyHtml ?></span>
        </div>
    </div>
    <div class="settings-row" data-setting-key="database.mediainfo_history" data-setting-section="storage">
        <div class="settings-row-key">
            <strong>MediaInfo History</strong>
            <?php // The description is fixed, because the Settings search and the website's names file read it without running the view.?>
            <span class="settings-row-desc">The space that the MediaInfo of replaced files takes in the database. Tabularr keeps the MediaInfo of each replaced version of a file for the number of days that <?= OptionName::html('MediaInfo History') ?> sets on the <?= AppLink::html(SettingsDestination::Tasks, setting: 'history.mediainfo_retention_days', section: 'history') ?> page.</span>
            <span class="settings-row-desc" data-visual-nondeterministic="text"><?= $mediaInfoDaysHtml ?> <?= $mediaInfoHtml ?></span>
        </div>
    </div>
</div>
<?php if ($anyWal): ?>
    <p class="data-table-caption">
        A write-ahead log is transient, and SQLite folds it back into its database on the next checkpoint.
        The total above includes it.
    </p>
<?php endif; ?>
<?php if ($anyReclaimable): ?>
    <p class="data-table-caption">
        Reclaimable space is already inside the size beside it, so the total counts it once.
        It is space a deleted row or an upgrade that rebuilt a table left behind, which the database
        reuses as it grows. Optimize returns it to the disk.
    </p>
<?php endif; ?>
