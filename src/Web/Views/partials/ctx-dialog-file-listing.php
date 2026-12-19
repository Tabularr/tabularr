<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\StatusTone;
use App\Web\Services\SelectionFileListing;

/**
 * The fold of the Delete, Move, and Copy dialogs that names, by name and grouped by folder,
 * exactly the files the mode's button acts on. A file the table's filters hide, which only
 * Folders mode takes, carries a "Hidden by filters" mark, and a long list names its first
 * files and counts the rest in a warning below the fold, outside it, so the count shows whether
 * the fold is open or closed. _file-listing-groups.php draws the groups.
 *
 * Variables read from scope:
 * @param array{groups: list<array{folder: string, files: list<array{name: string, hidden: bool}>}>, more: int} $listing From {@see SelectionFileListing::of()}.
 * @param string $listingSummary The fold's own line, such as "15 Files" or "5 Folders".
 * @param array{string, string} $listingFate What becomes of the files the fold does not list, {@see SelectionFileListing::MORE_TRASH} unless the dialog names another.
 */

/** @var array{groups: list<array{folder: string, files: list<array{name: string, hidden: bool}>}>, more: int} $listing */
$listing = (array) ($listing ?? []);
$listingGroups = array_values((array) ($listing['groups'] ?? []));
$listingMore = Cast::toInt($listing['more'] ?? 0);
$listingSummary = Cast::toString($listingSummary ?? '');
$listingFate = isset($listingFate) && is_array($listingFate) && count($listingFate) === 2
    ? [Cast::toString($listingFate[0] ?? ''), Cast::toString($listingFate[1] ?? '')]
    : SelectionFileListing::MORE_TRASH;
if ($listingGroups === []) {
    return;
}
?>
<details class="ctx-dialog-affected" data-file-listing>
    <summary class="ctx-dialog-affected-summary"><?= OptionName::marked($listingSummary) ?></summary>
    <div class="ctx-dialog-affected-list">
        <?php require __DIR__ . '/_file-listing-groups.php'; ?>
    </div>
</details>
<?php if ($listingMore > 0): ?>
    <?= InlineStatus::markupHtml('<strong>' . OptionName::marked(SelectionFileListing::moreSentence($listingMore, $listingFate)) . '</strong>', StatusTone::Warning, extra: 'ctx-dialog-affected-more') ?>
<?php endif; ?>
