<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\SettingsPath;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\Progress;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The Storage section of Settings → Status: four stat tiles over the directory table.
 *
 * The tiles are the database file, the latest backup, the trash directory and when the
 * directories were measured. The table is one row per data directory with a bar drawn
 * against the largest, so the trash at hundreds of gigabytes is visible without reading
 * the numbers. Measure Now in the section header queues the same measurement the File
 * Cleanup task runs, and its status lands in the card above the tiles.
 *
 * Every value here moves without anyone touching the page, so each one carries the
 * visual suite's marker. See tests/Visual/visual-helpers.js for the three forms.
 *
 * Expects from pages/settings/status.php: `$showHostPath`, `$dateFormatter`,
 * `$sectionHead`, `$dbPath`, `$dbSizeLabel`, `$latestBackupName`,
 * `$latestBackupAt`, `$directorySizes` and `$directorySizesUnread`, which is true when the
 * stored measurement is there but does not read, so the section says that, as the Trash
 * folder's Not checked row in the Health section does, rather than that nothing was measured.
 */

/** @var callable(string): string $showHostPath */
/** @var callable(string, string=): string $sectionHead */
/** @var \App\Core\Utils\DateFormatter|null $dateFormatter */
/** @var array{measured_at: int, directories: list<array{key: string, label: string, path: string, sizeLabel: string, filesLabel: string, share: int}>}|null $directorySizes */
$directorySizes = $directorySizes ?? null;
$dbPath = Cast::toString($dbPath ?? '');
$dbSizeLabel = Cast::toString($dbSizeLabel ?? '');
$latestBackupName = Cast::toString($latestBackupName ?? '');
$latestBackupAt = Cast::toString($latestBackupAt ?? '');
$backupDir = Cast::toString($backupDir ?? '');
$directorySizesUnread = ($directorySizesUnread ?? false) === true;

$directories = $directorySizes['directories'] ?? [];
$measuredAt = $directorySizes['measured_at'] ?? 0;

// The trash tile reads the same measurement as the table, so the two cannot disagree.
$trash = null;
foreach ($directories as $directory) {
    if ($directory['label'] === 'Trash') {
        $trash = $directory;
        break;
    }
}

$storageActionsHtml = '<button data-setting-key="status.measure" data-setting-section="storage" type="button" class="btn btn--sm"'
    . ' hx-post="/settings/task-config/measure-folder-sizes"'
    . ' hx-target="#status-measure-status" hx-swap="innerHTML" hx-disabled-elt="this">'
    . '<i class="fa-solid fa-ruler" aria-hidden="true"></i> Measure Now</button>';
?>
<section class="settings-section" id="storage" data-live-morph
         hx-get="/settings/status" hx-target="this" hx-trigger="storage-measured from:body"
         hx-select="#storage" hx-select-oob="#health,#topbar-health" hx-swap="outerHTML"
         hx-disinherit="hx-select hx-select-oob hx-target">
    <?= $sectionHead('storage', $storageActionsHtml) ?>
    <div class="card card--flush">
        <div id="status-measure-status" class="status-measure-status card__status" role="status" aria-live="polite"></div>

        <div class="settings-stat-tiles settings-stat-tiles--four">
            <div class="stat-tile">
                <div class="stat-tile__value" data-visual-nondeterministic="text"><?= ViewEscape::escape($dbSizeLabel !== '' ? $dbSizeLabel : '—') ?></div>
                <div class="stat-tile__label">Database</div>
                <div class="stat-tile__caption"<?= ValueTitle::attribute($showHostPath($dbPath)) ?> data-visual-nondeterministic="text"><?= ViewEscape::name(basename($dbPath)) ?></div>
            </div>
            <div class="stat-tile">
                <?php // The caption is the backup directory until a backup exists in it, then the backup's name.?>
                <?php if ($latestBackupName === ''): ?>
                    <div class="stat-tile__value">None found</div>
                    <div class="stat-tile__label">Latest backup</div>
                    <div class="stat-tile__caption stat-tile__caption--mono"<?= ValueTitle::attribute($showHostPath($backupDir)) ?> data-visual-nondeterministic="text"><?= ViewEscape::shownPath($showHostPath($backupDir)) ?></div>
                <?php else: ?>
                    <div class="stat-tile__value" data-visual-nondeterministic="text"><?= $dateFormatter !== null ? $dateFormatter->eventHtml($latestBackupAt) : ViewEscape::escape($latestBackupAt) ?></div>
                    <div class="stat-tile__label">Latest backup</div>
                    <div class="stat-tile__caption"<?= ValueTitle::attribute($showHostPath($backupDir)) ?> data-visual-nondeterministic="text"><?= ViewEscape::name($latestBackupName) ?></div>
                <?php endif; ?>
            </div>
            <div class="stat-tile">
                <?php if ($trash === null): ?>
                    <div class="stat-tile__value">—</div>
                    <div class="stat-tile__label">Trash</div>
                    <div class="stat-tile__caption"><?= $directorySizesUnread ? 'Its size could not be read.' : 'Not measured yet.' ?></div>
                <?php else: ?>
                    <div class="stat-tile__value" data-visual-nondeterministic="text"><?= ViewEscape::escape($trash['sizeLabel']) ?></div>
                    <div class="stat-tile__label">Trash</div>
                    <div class="stat-tile__caption" data-visual-nondeterministic="text"><?= ViewEscape::escape($trash['filesLabel']) ?></div>
                <?php endif; ?>
            </div>
            <div class="stat-tile">
                <?php if ($measuredAt > 0 && $dateFormatter !== null): ?>
                    <div class="stat-tile__value" data-visual-nondeterministic="text"><?= $dateFormatter->eventHtml($measuredAt) ?></div>
                <?php else: ?>
                    <div class="stat-tile__value"><?= $directorySizes === null && !$directorySizesUnread ? 'Never' : '—' ?></div>
                <?php endif; ?>
                <div class="stat-tile__label">Folders measured</div>
                <div class="stat-tile__caption"><?= OptionName::html('Measure Now') ?> refreshes.</div>
            </div>
        </div>

        <?php if ($directorySizesUnread): ?>
            <p class="data-table-caption">Tabularr could not read the last measurement of the data folders. The <?= OptionName::html(SettingsPath::Events->value) ?> page shows why, and <?= OptionName::html('Measure Now') ?> measures them again.</p>
        <?php elseif ($directories === []): ?>
            <?php // "Measure Now" is the button above, named rather than pointed at, because the reader wants the measurement.?>
            <p class="data-table-caption">Not measured yet. The <?= OptionName::html('Clean Up Tabularr Data') ?> task measures the data folders on its schedule, and <?= OptionName::html('Measure Now') ?> measures them at once.</p>
        <?php else: ?>
            <table class="data-table data-table--share data-table--lg data-table--one-line data-table--inset">
                <thead>
                <tr>
                    <th class="data-table__fit">Folder</th>
                    <th>Path</th>
                    <th class="settings-col-wide status-dir-bar" aria-label="Share of the largest folder"></th>
                    <th class="data-table__num">Size</th>
                    <th class="data-table__num settings-col-standard">Files</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($directories as $directory): ?>
                    <?php
                    // Blank trash means a `.trash` in every library, measured as one sum.
                    $directoryPath = $directory['path'] === '' && $directory['key'] === 'trash'
                        ? 'Inside each library'
                        : $showHostPath($directory['path']);
                    ?>
                    <tr>
                        <td class="data-table__fit"><strong><?= ViewEscape::escape($directory['label']) ?></strong></td>
                        <td class="data-table__fill data-table__mono"<?= ValueTitle::attribute($directoryPath) ?> data-visual-nondeterministic="text"><?= ViewEscape::shownPath($directoryPath) ?></td>
                        <td class="settings-col-wide status-dir-bar">
                            <?= Progress::html((float) $directory['share'], small: true, attributes: ['data-visual-nondeterministic' => 'value']) ?>
                        </td>
                        <td class="data-table__num" data-visual-nondeterministic="text"><?= ViewEscape::escape($directory['sizeLabel']) ?></td>
                        <td class="data-table__num data-table__muted settings-col-standard" data-visual-nondeterministic="text"><?= ViewEscape::escape($directory['filesLabel']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
</section>
