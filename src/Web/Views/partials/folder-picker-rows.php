<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * One directory level of the folder picker: the breadcrumb and the folder rows.
 *
 * Rendered directly by FolderPickerController::childrenPartial, which
 * folder-picker.js swaps wholesale into `[data-fp-level]`, and included from
 * folder-picker.php for the initial server-rendered state. The including scope
 * has $children, $crumbs and $parentPath set.
 *
 * A row is a folder, or on the Libraries level a library, whose check box checks every path in
 * `paths` and whose arrow opens the list of those paths. The Libraries level starts with All Library
 * Paths, a row with no check box that leads back to Library Paths, the list of every library's
 * paths, as its crumb does, and keeps every check. A crumb and the rows carry the level
 * they lead to or show, and the library a folder was opened from, which folder-picker.js sends
 * back when it opens the next level.
 *
 * Variables read from scope:
 * @param array<int, array{name?: string, path?: string, libraryName?: string, libraryId?: int, paths?: list<string>}> $children
 * @param array<int, array{label?: string, path?: string, isCurrent?: bool, level?: string, library?: int}> $crumbs
 * @param string $parentPath Absolute path of the level being displayed; '' is the roots list.
 * @param string $level '' for a folder or the roots, and `libraries` or `library` for the levels above them.
 * @param int $libraryId The library whose paths the level shows or was opened from, or 0.
 * @param string $errorMessage Why the level could not be listed, shown under its crumbs in place
 *        of the rows, so the person goes back up from it, or '' for a level that was listed.
 */

/** @var array<int, array{name?: string, path?: string, libraryName?: string, libraryId?: int, paths?: list<string>}> $children */
$children = array_values((array) ($children ?? []));
/** @var array<int, array{label?: string, path?: string, isCurrent?: bool, level?: string, library?: int}> $crumbs */
$crumbs = array_values((array) ($crumbs ?? []));
$parentPath = Cast::toString($parentPath ?? '');
$level = Cast::toString($level ?? '');
$libraryId = Cast::toInt($libraryId ?? 0);
$errorMessage = Cast::toString($errorMessage ?? '');
$upPath = '';
$upLevel = '';
$upLibrary = 0;
$canGoUp = count($crumbs) > 1;
if ($canGoUp) {
    $upCrumb = $crumbs[count($crumbs) - 2];
    $upPath = Cast::toString($upCrumb['path'] ?? '');
    $upLevel = Cast::toString($upCrumb['level'] ?? '');
    $upLibrary = Cast::toInt($upCrumb['library'] ?? 0);
}
$emptyText = match ($level) {
    'libraries' => 'No library has been added yet.',
    'library' => 'Tabularr cannot reach any folder of this library.',
    default => 'This folder has no subfolders.',
};

// Defines $showPath(), the user's chosen path form, for visible text and tooltips
// only. Every data-* path attribute below stays in server form.
require __DIR__ . '/_path-display.php';
/** @var callable(string): string $showPath */
?>
<div class="folder-picker__breadcrumb" data-fp-breadcrumb>
    <button type="button" class="btn btn--sm btn--ghost btn--icon folder-picker__up" data-fp-up
            data-path="<?= ViewEscape::path($upPath) ?>" data-level="<?= ViewEscape::escape($upLevel) ?>"
            data-library="<?= $upLibrary ?>"<?= $canGoUp ? '' : ' disabled' ?>><i class="fa-solid fa-turn-up"></i>
    </button>
    <?php foreach ($crumbs as $i => $crumb): ?>
        <?php
        $crumbLabel = Cast::toString($crumb['label'] ?? '');
        $crumbPath = Cast::toString($crumb['path'] ?? '');
        $crumbIsCurrent = !empty($crumb['isCurrent']);
        $crumbLevel = Cast::toString($crumb['level'] ?? '');
        $crumbLibrary = Cast::toInt($crumb['library'] ?? 0);
        ?>
        <?php if ($i > 0): ?><span class="folder-picker__crumb-sep" aria-hidden="true">›</span><?php endif; ?>
        <?php if ($crumbIsCurrent): ?>
            <span class="folder-picker__crumb is-current"><?= ViewEscape::escape($crumbLabel) ?></span>
        <?php else: ?>
            <button type="button" class="folder-picker__crumb" data-fp-crumb
                    data-path="<?= ViewEscape::path($crumbPath) ?>" data-level="<?= ViewEscape::escape($crumbLevel) ?>"
                    data-library="<?= $crumbLibrary ?>"><?= ViewEscape::escape($crumbLabel) ?></button>
        <?php endif; ?>
    <?php endforeach; ?>
</div>
<div class="folder-picker__rows" data-fp-rows data-parent-path="<?= ViewEscape::path($parentPath) ?>"
     data-level="<?= ViewEscape::escape($level) ?>" data-library="<?= $libraryId ?>">
    <?php if ($errorMessage !== ''): ?>
        <?= EmptyState::line($errorMessage, Icon::ErrorAlert, error: true) ?>
    <?php elseif (empty($children)): ?>
        <?= EmptyState::line($emptyText) ?>
    <?php else: ?>
        <?php if ($level === 'libraries'): ?>
            <div class="folder-picker__row folder-picker__row--all-paths">
                <span class="folder-picker__row-select" aria-hidden="true"></span>
                <button type="button" class="folder-picker__row-open" data-fp-crumb data-path="" data-level="" data-library="0">
                    <i class="<?= Icon::FolderPickerAllPaths->classes() ?> folder-picker__row-icon" aria-hidden="true"></i>
                    <span class="folder-picker__row-name">All Library Paths</span>
                    <span class="folder-picker__row-enter" aria-hidden="true">
                        <i class="<?= Icon::ExpandFolder->classes() ?>"></i>
                    </span>
                </button>
            </div>
        <?php endif; ?>
        <?php foreach ($children as $child): ?>
            <?php
            $childName = Cast::toString($child['name'] ?? '');
            $childPath = Cast::toString($child['path'] ?? '');
            $childLibraryName = Cast::toString($child['libraryName'] ?? '');
            ?>
            <?php if (isset($child['libraryId'])): ?>
                <?php $childPaths = array_values(array_map(strval(...), (array) ($child['paths'] ?? []))); ?>
                <div class="folder-picker__row" data-fp-library="<?= Cast::toInt($child['libraryId']) ?>"
                     data-name="<?= ViewEscape::escape($childName) ?>" data-paths="<?= ViewEscape::jsonAttribute($childPaths) ?>">
                    <button type="button" class="folder-picker__row-select" data-fp-checkbox
                            aria-label="Add the <?= ViewEscape::escape($childName) ?> library to selection"<?= $childPaths === [] ? ' disabled' : '' ?>>
                        <i class="<?= Icon::SelectedCheck->classes() ?>"></i>
                    </button>
                    <button type="button" class="folder-picker__row-open" data-fp-enter
                            aria-label="Open the <?= ViewEscape::escape($childName) ?> library">
                        <i class="<?= Icon::FolderPickerLibrary->classes() ?> folder-picker__row-icon" aria-hidden="true"></i>
                        <span class="folder-picker__row-name"<?= ValueTitle::attribute($childName) ?>><?= ViewEscape::name($childName) ?></span>
                        <?php if ($childPaths === []): ?>
                            <span class="folder-picker__row-meta">Tabularr cannot reach its folders</span>
                        <?php endif; ?>
                        <span class="folder-picker__row-enter" aria-hidden="true">
                            <i class="<?= Icon::ExpandFolder->classes() ?>"></i>
                        </span>
                    </button>
                </div>
                <?php continue; ?>
            <?php endif; ?>
            <?php
            if ($childPath === '') {
                continue;
            }
            ?>
            <div class="folder-picker__row" data-fp-folder
                 data-path="<?= ViewEscape::path($childPath) ?>" data-name="<?= ViewEscape::escape($childName) ?>"
                <?= ValueTitle::attribute($showPath($childPath)) ?>>
                <button type="button" class="folder-picker__row-select" data-fp-checkbox
                        aria-label="Add <?= ViewEscape::escape($childName) ?> to selection">
                    <i class="<?= Icon::SelectedCheck->classes() ?>"></i>
                </button>
                <button type="button" class="folder-picker__row-open" data-fp-enter
                        aria-label="Open <?= ViewEscape::escape($childName) ?>">
                    <i class="fa-solid fa-folder folder-picker__row-icon" aria-hidden="true"></i>
                    <span class="folder-picker__row-name"<?= ValueTitle::attribute($childName) ?>><?= ViewEscape::name($childName) ?></span>
                    <?php if ($childLibraryName !== ''): ?>
                        <span class="folder-picker__row-meta"<?= ValueTitle::attribute('in the ' . $childLibraryName . ' library') ?>>in the <?= ViewEscape::name($childLibraryName) ?> library</span>
                    <?php endif; ?>
                    <span class="folder-picker__row-enter" aria-hidden="true">
                        <i class="<?= Icon::ExpandFolder->classes() ?>"></i>
                    </span>
                </button>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
</div>
