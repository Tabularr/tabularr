<?php
declare(strict_types=1);

use App\Backup\LibraryList\LibraryListExport;
use App\Backup\LibraryList\LibraryListTrigger;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatter;
use App\Web\Config\Icon;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The Library Lists table, GET /partials/settings/library-lists.
 *
 * One row per written library list, newest first: when it was written, the day it lists and
 * what it holds, with a download link per file. A file downloads through
 * `/ui/settings/library-lists/{folder}/{file}`, which serves only the files a list's manifest names.
 *
 * Variables injected by the controller:
 *
 * @param list<LibraryListExport> $exports
 * @param string $refusal Why the configured folder cannot hold lists, or ''.
 */

/** @var list<LibraryListExport> $exports */
$exports = $exports ?? [];
$refusal = Cast::toString($refusal ?? '');
/** @var DateFormatter|null $dateFormatter */
$dateFormatter = $dateFormatter ?? null;
/** @var ByteFormatter|null $byteFormatter */
$byteFormatter = $byteFormatter ?? null;

$fileLabel = static function (string $name): string {
    if (str_ends_with($name, '.csv')) {
        return 'Titles';
    }
    if (str_ends_with($name, '.csv.gz')) {
        return 'Files';
    }

    return ucfirst(explode('-', $name, 2)[0]);
};
?>
<?php if ($refusal !== ''): ?>
    <div class="settings-section-rows">
        <?= Callout::html(ViewEscape::escape($refusal), CalloutTone::Danger, Icon::StatusError, attributes: ['role' => 'alert']) ?>
    </div>
<?php endif; ?>
<?php if ($exports === []): ?>
    <p class="data-table-caption">No library list has been written yet. <?= OptionName::html('Export Library List') ?> writes the first one.</p>
<?php else: ?>
    <table class="data-table data-table--share data-table--lg data-table--inset">
        <thead>
        <tr>
            <th>Written</th>
            <th>Lists</th>
            <th class="data-table__num">Titles</th>
            <th class="data-table__num settings-col-standard">Files</th>
            <th class="data-table__num">Size</th>
        </tr>
        </thead>
        <tbody>
        <?php foreach ($exports as $export): ?>
            <tr id="library-list-<?= ViewEscape::escape(hash('xxh3', $export->folderName)) ?>">
                <td class="data-table__fit"><?= $dateFormatter !== null ? $dateFormatter->eventHtml($export->writtenAt) : '' ?></td>
                <td class="data-table__fill">
                    <span class="data-table__line"><?= ViewEscape::escape($export->forDate) ?>,
                        <?= $export->removedOnly ? 'removed files only' : 'every file' ?><?= $export->trigger === LibraryListTrigger::Backup ? ', with a backup' : '' ?></span>
                    <span class="settings-item-row">
                        <?php foreach ($export->fileNames as $fileName): ?>
                            <a class="btn btn--sm btn--ghost" download
                               href="/ui/settings/library-lists/<?= ViewEscape::escape(rawurlencode($export->folderName) . '/' . rawurlencode($fileName)) ?>"
                              <?= ValueTitle::attribute($fileName) ?>><?= ViewEscape::escape($fileLabel($fileName)) ?></a>
                        <?php endforeach; ?>
                    </span>
                </td>
                <td class="data-table__num"><?= ViewEscape::escape(CountFormatter::format($export->titles)) ?></td>
                <td class="data-table__num settings-col-standard"><?= ViewEscape::escape(CountFormatter::format($export->files)) ?></td>
                <td class="data-table__num"><?= ViewEscape::escape($byteFormatter !== null ? $byteFormatter->format($export->sizeBytes) : '') ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <p class="data-table-caption"><?= ViewEscape::escape(CountFormatter::withNoun(count($exports), 'library list', 'library lists')) ?> kept.</p>
<?php endif; ?>
