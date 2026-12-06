<?php
declare(strict_types=1);

/**
 * The Work Folders section of the Libraries settings page: each folder a task ran on outside
 * every library, with its path, file count, last use, a link to its files and Remove.
 *
 * It renders on the page and is the swap target of Remove, which answers with it again. It
 * is absent while there is no work folder and tasks outside libraries are refused, because
 * then nothing can create one. See docs/LIBRARY_ACCESS.md "Tasks outside libraries".
 *
 * @var list<\App\Library\Libraries\WorkFolderSummary> $work_folders
 * @var bool $tasks_outside_allowed Whether "Tasks Outside Libraries" is Allowed.
 * @var string $work_folder_error A sentence to show above the list, such as a failed removal.
 * @var \App\Core\Utils\DateFormatter|null $dateFormatter Template global.
 */

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Web\Config\Icon;
use App\Web\Confirm\ConfirmLines;
use App\Web\Confirm\ScannedData;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\HeldLibrariesLink;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

$workFolders = is_array($work_folders ?? null) ? $work_folders : [];
$outsideAllowed = (bool) ($tasks_outside_allowed ?? false);
$workFolderError = Cast::toString($work_folder_error ?? '');
$dateFormatter = $dateFormatter ?? null;
// Defines $showPath(), the user's chosen path form, for visible text only.
require __DIR__ . '/../../_path-display.php';
/** @var callable(string): string $showPath */

if ($workFolders === [] && !$outsideAllowed && $workFolderError === '') {
    echo '<section id="work-folders" hidden></section>';
    return;
}

// The shell's section header. This partial defines its section itself, because Remove
// answers with the partial alone.
$shellSections = [
    'work-folders' => [
        'title'       => 'Work Folders',
        'icon'        => Icon::FolderOpen,
        'description' => 'Folders that tasks ran on outside every library. Their files are hidden from the media table.',
    ],
];
require __DIR__ . '/../_shell.php';
/** @var callable(string, string=): string $sectionHead */
?>
<section class="settings-section library-work-folders" id="work-folders">
    <?= $sectionHead('work-folders') ?>
    <div class="card card--flush">
        <?php if ($workFolderError !== ''): ?>
            <?= Callout::html(HeldLibrariesLink::html($workFolderError), CalloutTone::Danger, Icon::StatusError, attributes: ['role' => 'alert']) ?>
        <?php endif; ?>
        <?php if ($workFolders === []): ?>
            <p class="data-table-caption">No work folders yet. A task run on a folder outside every library creates one.</p>
        <?php else: ?>
            <table class="data-table data-table--share data-table--lg data-table--one-line data-table--inset">
                <thead>
                <tr>
                    <th>Name</th>
                    <th>Path</th>
                    <th class="data-table__num">Files</th>
                    <th class="data-table__num settings-col-wide">Last Used</th>
                    <th class="data-table__fit"></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($workFolders as $workFolder): ?>
                    <?php
                    $files = CountFormatter::withNoun($workFolder->fileCount, 'file', 'files');
                    $question = 'This removes the work folder "' . $workFolder->name . '" and permanently deletes the scanned data of its '
                        . $files . '. The files on disk stay.';
                    ?>
                    <tr data-work-folder-key="<?= ViewEscape::escape($workFolder->configKey) ?>">
                        <td><?= ViewEscape::escape($workFolder->name) ?></td>
                        <td class="data-table__fill data-table__mono"<?= ValueTitle::attribute($showPath($workFolder->path)) ?>><?= ViewEscape::shownPath($showPath($workFolder->path)) ?></td>
                        <td class="data-table__num"><?= ViewEscape::escape(CountFormatter::format($workFolder->fileCount)) ?></td>
                        <td class="data-table__num data-table__muted settings-col-wide"><?= $dateFormatter !== null ? $dateFormatter->eventHtml($workFolder->lastUsedAt, 'Never') : ViewEscape::escape($workFolder->lastUsedAt ?? 'Never') ?></td>
                        <td class="data-table__actions">
                            <a class="btn btn--sm btn--ghost" href="/media?work_folder_id=<?= (int) $workFolder->id ?>">Show Files</a>
                            <button type="button" class="btn btn--sm btn--ghost"
                                    hx-post="/settings/libraries/work-folders/remove"
                                    hx-vals="<?= ViewEscape::jsonAttribute(['id' => $workFolder->configKey]) ?>"
                                    hx-target="#work-folders" hx-swap="outerHTML"
                                    hx-disabled-elt="this"
                                    hx-confirm="<?= ViewEscape::escape($question) ?>"
                                    data-confirm-title="Remove Work Folder"
                                    data-confirm-variant="danger"
                                    data-confirm-ok="Remove Work Folder"
                                    data-confirm-detail="Removing takes a few seconds."
                                    data-confirm-list-label="What will be deleted:"
                                    data-confirm-list="<?= ViewEscape::jsonAttribute(ConfirmLines::of(ScannedData::ofTitles())) ?>">Remove</button>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
</section>
