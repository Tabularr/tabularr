<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Web\Config\Icon;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\SelectionFileListing;

/**
 * The fold of the Delete, Move, and Copy dialogs that names, by name and grouped by folder,
 * exactly the files the mode's button acts on. A file the table's filters hide, which only
 * Folders mode takes, carries a "Hidden by filters" mark, and a long list names its first
 * files and counts the rest.
 *
 * Variables read from scope:
 * @param array{groups: list<array{folder: string, files: list<array{name: string, hidden: bool}>}>, more: int} $listing From {@see SelectionFileListing::of()}.
 * @param string $listingSummary The fold's own line, such as "15 Files" or "5 Folders".
 */

/** @var array{groups: list<array{folder: string, files: list<array{name: string, hidden: bool}>}>, more: int} $listing */
$listing = (array) ($listing ?? []);
$listingGroups = array_values((array) ($listing['groups'] ?? []));
$listingMore = Cast::toInt($listing['more'] ?? 0);
$listingSummary = Cast::toString($listingSummary ?? '');
if ($listingGroups === []) {
    return;
}

require __DIR__ . '/_path-display.php';
/** @var callable(string): string $showPath */
?>
<details class="ctx-dialog-affected" data-file-listing>
    <summary class="ctx-dialog-affected-summary"><?= ViewEscape::escape($listingSummary) ?></summary>
    <div class="ctx-dialog-affected-list">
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
        <?php if ($listingMore > 0): ?>
            <div class="ctx-dialog-affected-item ctx-dialog-affected-more">and <?= ViewEscape::escape(CountFormatter::withNoun($listingMore, 'more file', 'more files')) ?></div>
        <?php endif; ?>
    </div>
</details>
