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
 * `paths` and whose arrow opens the list of those paths. The list starts with a header row that
 * names its columns, and in a picker of several folders its check box checks or clears every row
 * shown. On Library Paths each row names the libraries its path belongs to in a Library column.
 * Run Task's picker has a switch between Libraries and Library Paths beside the breadcrumb, which
 * keeps every check. A crumb, a switch button and the rows carry the level they lead to or show,
 * and the library a folder was opened from, which folder-picker.js sends back when it opens the
 * next level.
 *
 * Variables read from scope:
 * @param array<int, array{name?: string, path?: string, libraryNames?: list<string>, libraryId?: int, paths?: list<string>}> $children
 * @param array<int, array{label?: string, path?: string, isCurrent?: bool, level?: string, library?: int}> $crumbs
 * @param string $parentPath Absolute path of the level being displayed; '' is the roots list.
 * @param string $level '' for a folder or the roots, and `libraries` or `library` for the levels above them.
 * @param int $libraryId The library whose paths the level shows or was opened from, or 0.
 * @param string $errorMessage Why the level could not be listed, shown under its crumbs in place
 *        of the rows, so the person goes back up from it, or '' for a level that was listed.
 * @param bool $multi Whether the picker takes several folders, which gives the header row its check box.
 * @param bool $libraryLevel Whether the picker has the Libraries level, which draws the switch.
 */

/** @var array<int, array{name?: string, path?: string, libraryNames?: list<string>, libraryId?: int, paths?: list<string>}> $children */
$children = array_values((array) ($children ?? []));
/** @var array<int, array{label?: string, path?: string, isCurrent?: bool, level?: string, library?: int}> $crumbs */
$crumbs = array_values((array) ($crumbs ?? []));
$parentPath = Cast::toString($parentPath ?? '');
$level = Cast::toString($level ?? '');
$libraryId = Cast::toInt($libraryId ?? 0);
$errorMessage = Cast::toString($errorMessage ?? '');
$multi = (bool) ($multi ?? false);
$libraryLevel = (bool) ($libraryLevel ?? false);
// Library Paths names each path's libraries in a column of its own, which the header names too.
$libraryColumn = false;
foreach ($children as $child) {
    $libraryColumn = $libraryColumn || array_key_exists('libraryNames', (array) $child);
}
// The switch shows Libraries while the level lists the libraries, one library's paths, or a
// folder opened from them, and Library Paths otherwise.
$showsLibraries = $level === 'libraries' || $level === 'library' || $libraryId > 0;
/** A library's name, or several joined as a sentence joins them. */
$libraryText = static function (array $names): string {
    $names = array_values(array_map(static fn(mixed $name): string => Cast::toString($name), $names));
    return match (count($names)) {
        0 => '',
        1 => $names[0],
        2 => $names[0] . ' and ' . $names[1],
        default => implode(', ', array_slice($names, 0, -1)) . ', and ' . $names[count($names) - 1],
    };
};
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
    <?php if ($libraryLevel): ?>
        <div class="segmented-control segmented-control--sm folder-picker__view-switch" role="group" aria-label="List the libraries or the library paths">
            <button type="button" class="segmented-control__item<?= $showsLibraries ? ' is-active' : '' ?>" data-fp-crumb
                    data-path="" data-level="libraries" data-library="0" aria-pressed="<?= $showsLibraries ? 'true' : 'false' ?>">Libraries</button>
            <button type="button" class="segmented-control__item<?= $showsLibraries ? '' : ' is-active' ?>" data-fp-crumb
                    data-path="" data-level="" data-library="0" aria-pressed="<?= $showsLibraries ? 'false' : 'true' ?>">Library Paths</button>
        </div>
    <?php endif; ?>
</div>
<div class="folder-picker__rows" data-fp-rows data-parent-path="<?= ViewEscape::path($parentPath) ?>"
     data-level="<?= ViewEscape::escape($level) ?>" data-library="<?= $libraryId ?>">
    <?php if ($errorMessage !== ''): ?>
        <?= EmptyState::line($errorMessage, Icon::ErrorAlert, error: true) ?>
    <?php elseif (empty($children)): ?>
        <?= EmptyState::line($emptyText) ?>
    <?php else: ?>
        <div class="folder-picker__head" data-fp-head>
            <?php if ($multi): ?>
                <button type="button" class="folder-picker__row-select" data-fp-select-all aria-pressed="false"
                        aria-label="<?= $level === 'libraries' ? 'Select every library in this list' : 'Select every folder in this list' ?>">
                    <i class="<?= Icon::SelectedCheck->classes() ?>"></i>
                </button>
            <?php endif; ?>
            <span class="folder-picker__head-cells">
                <span class="folder-picker__head-name"><?= $level === 'libraries' ? 'Library' : 'Folder' ?></span>
                <?php if ($libraryColumn): ?>
                    <span class="folder-picker__head-library">Library</span>
                <?php endif; ?>
                <span class="folder-picker__head-enter" aria-hidden="true"></span>
            </span>
        </div>
        <?php foreach ($children as $child): ?>
            <?php
            $childName = Cast::toString($child['name'] ?? '');
            $childPath = Cast::toString($child['path'] ?? '');
            $childLibraries = $libraryText((array) ($child['libraryNames'] ?? []));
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
                    <?php if ($libraryColumn): ?>
                        <span class="folder-picker__row-library"<?= ValueTitle::attribute($childLibraries) ?>><?= ViewEscape::name($childLibraries) ?></span>
                    <?php endif; ?>
                    <span class="folder-picker__row-enter" aria-hidden="true">
                        <i class="<?= Icon::ExpandFolder->classes() ?>"></i>
                    </span>
                </button>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
</div>
