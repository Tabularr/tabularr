<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Web\Presenters\ViewEscape;

/**
 * The collapsible "affected items" disclosure, shared by the universal move, copy
 * and rename dialogs. Shows a one-line summary of file and folder counts that
 * expands to list every affected file, grouped by folder.
 *
 * Variables read from scope:
 * @param list<array{id: int, filename: string, dir: string}> $affectedFiles Standalone selected files (not inside a selected folder).
 * @param list<array{path: string, name: string, fileCount: int, files: list<string>}> $affectedFolders Selected folders with their live child filenames.
 *
 * `fileCount` is always the exact number of files in that folder, and `files` may
 * be a capped sample of the names, because the controller lists at most a few
 * hundred so a whole-library folder does not emit one element per file. Where the
 * two differ this renders an "and N more" line rather than a short list.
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
$summaryText = implode(' across ', $summaryParts);
?>
<details class="ctx-dialog-affected">
    <summary class="ctx-dialog-affected-summary"><?= ViewEscape::escape($summaryText) ?></summary>
    <div class="ctx-dialog-affected-list">
        <?php foreach ($affectedFolders as $folder): ?>
            <?php
            $folderPath = Cast::toString($folder['path'] ?? '');
            $folderName = Cast::toString($folder['name'] ?? basename($folderPath));
            $fileCount = Cast::toInt($folder['fileCount'] ?? 0);
            $files = array_values((array) ($folder['files'] ?? []));
            ?>
            <div class="ctx-dialog-affected-group">
                <i class="fa-solid fa-folder" aria-hidden="true"></i>
                <span class="ctx-dialog-affected-group-name"><?= ViewEscape::escape($folderName) ?></span>
                <span class="ctx-dialog-affected-group-count"><?= ViewEscape::escape(CountFormatter::withNoun($fileCount, 'file', 'files')) ?></span>
            </div>
            <?php foreach ($files as $childFilename): ?>
                <div class="ctx-dialog-affected-item"><?= ViewEscape::escape(Cast::toString($childFilename)) ?></div>
            <?php endforeach; ?>
            <?php $notShown = $fileCount - count($files); ?>
            <?php if ($notShown > 0): ?>
                <div class="ctx-dialog-affected-item ctx-dialog-affected-more">
                    and <?= ViewEscape::escape(CountFormatter::format($notShown)) ?> more
                </div>
            <?php endif; ?>
        <?php endforeach; ?>
        <?php foreach ($affectedFiles as $file): ?>
            <div class="ctx-dialog-affected-item"><?= ViewEscape::escape(Cast::toString($file['filename'] ?? '')) ?></div>
        <?php endforeach; ?>
        <?php $filesNotShown = $affectedFileTotal - count($affectedFiles); ?>
        <?php if ($filesNotShown > 0): ?>
            <div class="ctx-dialog-affected-item ctx-dialog-affected-more">
                and <?= ViewEscape::escape(CountFormatter::format($filesNotShown)) ?> more
            </div>
        <?php endif; ?>
    </div>
</details>
