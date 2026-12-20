<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\StatusTone;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\SelectionFileListing;

/**
 * The collapsible "affected items" disclosure of the Move and Copy dialogs' Folders and
 * Titles modes. Shows a one-line summary of file and folder counts that expands to list
 * the affected files, grouped by the selected folder each is under.
 *
 * Variables read from scope:
 * @param list<array{id: int, filename: string, dir: string}> $affectedFiles Standalone selected files (not inside a selected folder).
 * @param list<array{path: string, name: string, fileCount: int, files: list<string>, hidden?: list<string>}> $affectedFolders Selected folders with their live child filenames, and the names among them the table's filters hide, which carry a "Hidden by filters" mark.
 * @param string $affectedSummary The fold's own line, which names what the mode's button acts on, such as "15 Files" or "5 Folders".
 * @param array{string, string} $listingFate What becomes of the files the fold does not list, {@see SelectionFileListing::MORE_MOVE} or {@see SelectionFileListing::MORE_COPY}.
 *
 * `fileCount` is always the exact number of files in that folder, and `files` may
 * be a capped sample of the names, because the dialog lists at most a thousand files
 * so a whole-library folder does not emit one element per file. The files it does
 * not list are counted in a warning below the fold, outside it, so the count shows
 * whether the fold is open or closed.
 */

/** @var list<array{id: int, filename: string, dir: string}> $affectedFiles */
$affectedFiles = array_values((array) ($affectedFiles ?? []));
/** @var list<array{path: string, name: string, fileCount: int, files: list<string>}> $affectedFolders */
$affectedFolders = array_values((array) ($affectedFolders ?? []));
// Exact number of rows the flat "files" list stands for. $affectedFiles itself is
// capped, so counting it would under-report the selection.
$affectedFileTotal = Cast::toInt($affectedFileTotal ?? count($affectedFiles));


$folderFileTotal = 0;
foreach ($affectedFolders as $folder) {
    $folderFileTotal += Cast::toInt($folder['fileCount'] ?? 0);
}
$totalFiles = $affectedFileTotal + $folderFileTotal;
$notListed = $totalFiles - count($affectedFiles);
foreach ($affectedFolders as $folder) {
    $notListed -= count((array) ($folder['files'] ?? []));
}
$listingFate = isset($listingFate) && is_array($listingFate) && count($listingFate) === 2
    ? [Cast::toString($listingFate[0] ?? ''), Cast::toString($listingFate[1] ?? '')]
    : SelectionFileListing::MORE_MOVE;
$totalFolders = count($affectedFolders);

if ($totalFiles === 0 && $totalFolders === 0) {
    return; // Nothing resolved yet, for example still loading, so render nothing.
}

$summaryParts = [];
// Grouped: a whole-library folder puts six figures here.
$summaryParts[] = CountFormatter::withNoun($totalFiles, 'file', 'files');
if ($totalFolders > 0) {
    $summaryParts[] = CountFormatter::withNoun($totalFolders, 'folder', 'folders');
}
$summaryText = Cast::toString($affectedSummary ?? '');
if ($summaryText === '') {
    $summaryText = implode(' across ', $summaryParts);
}
?>
<details class="ctx-dialog-affected">
    <summary class="ctx-dialog-affected-summary"><?= OptionName::marked($summaryText) ?></summary>
    <div class="ctx-dialog-affected-list">
        <?php foreach ($affectedFolders as $folder): ?>
            <?php
            $folderPath = Cast::toString($folder['path'] ?? '');
            $folderName = Cast::toString($folder['name'] ?? basename($folderPath));
            $fileCount = Cast::toInt($folder['fileCount'] ?? 0);
            $files = array_values((array) ($folder['files'] ?? []));
            $hiddenNames = array_fill_keys(Cast::toStringList($folder['hidden'] ?? []), true);
            ?>
            <div class="ctx-dialog-affected-group">
                <i class="fa-solid fa-folder" aria-hidden="true"></i>
                <span class="ctx-dialog-affected-group-name"><?= ViewEscape::name($folderName) ?></span>
                <span class="ctx-dialog-affected-group-count"><?= ViewEscape::escape(CountFormatter::withNoun($fileCount, 'file', 'files')) ?></span>
            </div>
            <?php foreach ($files as $childFilename): ?>
                <?php $childFilename = Cast::toString($childFilename); ?>
                <?php if (isset($hiddenNames[$childFilename])): ?>
                    <div class="ctx-dialog-affected-item ctx-dialog-affected-item--hidden">
                        <span class="ctx-dialog-affected-item-name"><?= ViewEscape::name($childFilename) ?></span>
                        <span class="ctx-dialog-affected-item-mark">Hidden by filters</span>
                    </div>
                <?php else: ?>
                    <div class="ctx-dialog-affected-item"><?= ViewEscape::name($childFilename) ?></div>
                <?php endif; ?>
            <?php endforeach; ?>
        <?php endforeach; ?>
        <?php foreach ($affectedFiles as $file): ?>
            <div class="ctx-dialog-affected-item"><?= ViewEscape::escape(Cast::toString($file['filename'] ?? '')) ?></div>
        <?php endforeach; ?>
    </div>
</details>
<?php if ($notListed > 0): ?>
    <?= InlineStatus::markupHtml('<strong>' . OptionName::marked(SelectionFileListing::moreSentence($notListed, $listingFate)) . '</strong>', StatusTone::Warning, extra: 'ctx-dialog-affected-more') ?>
<?php endif; ?>
