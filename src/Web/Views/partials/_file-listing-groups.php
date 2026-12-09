<?php

declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The folder groups of a selection dialog's fold, each folder line followed by its files, with
 * a "Hidden by filters" mark on each file the table's filters hide. ctx-dialog-file-listing.php
 * draws one list of them, and Delete's Titles fold draws one under each title.
 *
 * Variables read from scope:
 * @param list<array{folder: string, files: list<array{name: string, hidden: bool}>}> $listingGroups From {@see \App\Web\Services\SelectionFileListing}.
 */

/** @var list<array{folder: string, files: list<array{name: string, hidden: bool}>}> $listingGroups */
$listingGroups = array_values((array) ($listingGroups ?? []));

require __DIR__ . '/_path-display.php';
/** @var callable(string): string $showPath */
?>
<?php foreach ($listingGroups as $group): ?>
    <?php $groupPath = $showPath(Cast::toString($group['folder'] ?? '')); ?>
    <div class="ctx-dialog-affected-group"<?= ValueTitle::attribute($groupPath) ?>>
        <?= Icon::FolderExpanded->html() ?>
        <span class="ctx-dialog-affected-group-name"><?= ViewEscape::shownPath($groupPath) ?></span>
    </div>
    <?php foreach ((array) ($group['files'] ?? []) as $file): ?>
        <?php $file = (array) $file; ?>
        <?php if ((bool) ($file['hidden'] ?? false)): ?>
            <div class="ctx-dialog-affected-item ctx-dialog-affected-item--hidden">
                <span class="ctx-dialog-affected-item-name"><?= ViewEscape::name(Cast::toString($file['name'] ?? '')) ?></span>
                <span class="ctx-dialog-affected-item-mark">Hidden by filters</span>
            </div>
        <?php else: ?>
            <div class="ctx-dialog-affected-item"><?= ViewEscape::name(Cast::toString($file['name'] ?? '')) ?></div>
        <?php endif; ?>
    <?php endforeach; ?>
<?php endforeach; ?>
