<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\SelectionFileListing;

/**
 * The fold of the Delete, Move, and Copy dialogs that names, by name and grouped by folder,
 * exactly the files the mode's button acts on. A file the table's filters hide, which only
 * Folders mode takes, carries a "Hidden by filters" mark, and a long list names its first
 * files and counts the rest. _file-listing-groups.php draws the groups.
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
?>
<details class="ctx-dialog-affected" data-file-listing>
    <summary class="ctx-dialog-affected-summary"><?= ViewEscape::escape($listingSummary) ?></summary>
    <div class="ctx-dialog-affected-list">
        <?php require __DIR__ . '/_file-listing-groups.php'; ?>
        <?php if ($listingMore > 0): ?>
            <div class="ctx-dialog-affected-item ctx-dialog-affected-more">and <?= ViewEscape::escape(CountFormatter::withNoun($listingMore, 'more file', 'more files')) ?></div>
        <?php endif; ?>
    </div>
</details>
