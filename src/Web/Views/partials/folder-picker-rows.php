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
 * Variables read from scope:
 * @param array<int, array{name?: string, path?: string}> $children
 * @param array<int, array{label?: string, path?: string, isCurrent?: bool}> $crumbs
 * @param string $parentPath Absolute path of the level being displayed; '' is the roots list.
 */

/** @var array<int, array{name?: string, path?: string}> $children */
$children = array_values((array) ($children ?? []));
/** @var array<int, array{label?: string, path?: string, isCurrent?: bool}> $crumbs */
$crumbs = array_values((array) ($crumbs ?? []));
$parentPath = Cast::toString($parentPath ?? '');
$upPath = '';
$canGoUp = count($crumbs) > 1;
if ($canGoUp) {
    $upPath = Cast::toString($crumbs[count($crumbs) - 2]['path'] ?? '');
}

// Defines $showPath(), the user's chosen path form, for visible text and tooltips
// only. Every data-* path attribute below stays in server form.
require __DIR__ . '/_path-display.php';
/** @var callable(string): string $showPath */
?>
<div class="folder-picker__breadcrumb" data-fp-breadcrumb>
    <button type="button" class="btn btn--sm btn--ghost btn--icon folder-picker__up" data-fp-up
            data-path="<?= ViewEscape::path($upPath) ?>"<?= $canGoUp ? '' : ' disabled' ?>><i class="fa-solid fa-turn-up"></i>
    </button>
    <?php foreach ($crumbs as $i => $crumb): ?>
        <?php
        $crumbLabel = Cast::toString($crumb['label'] ?? '');
        $crumbPath = Cast::toString($crumb['path'] ?? '');
        $crumbIsCurrent = !empty($crumb['isCurrent']);
        ?>
        <?php if ($i > 0): ?><span class="folder-picker__crumb-sep" aria-hidden="true">›</span><?php endif; ?>
        <?php if ($crumbIsCurrent): ?>
            <span class="folder-picker__crumb is-current"><?= ViewEscape::escape($crumbLabel) ?></span>
        <?php else: ?>
            <button type="button" class="folder-picker__crumb" data-fp-crumb
                    data-path="<?= ViewEscape::path($crumbPath) ?>"><?= ViewEscape::escape($crumbLabel) ?></button>
        <?php endif; ?>
    <?php endforeach; ?>
</div>
<div class="folder-picker__rows" data-fp-rows data-parent-path="<?= ViewEscape::path($parentPath) ?>">
    <?php if (empty($children)): ?>
        <?= EmptyState::line('This folder has no subfolders.') ?>
    <?php else: ?>
        <?php foreach ($children as $child): ?>
            <?php
            $childName = Cast::toString($child['name'] ?? '');
            $childPath = Cast::toString($child['path'] ?? '');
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
                    <span class="folder-picker__row-name"<?= ValueTitle::attribute($childName) ?>><?= ViewEscape::escape($childName) ?></span>
                    <span class="folder-picker__row-enter" aria-hidden="true">
                        <i class="<?= Icon::ExpandFolder->classes() ?>"></i>
                    </span>
                </button>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
</div>
