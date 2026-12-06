<?php
declare(strict_types=1);

use App\Web\Help\HelpSearch;
use App\Web\Help\HelpSearchHit;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\ViewEscape;

/**
 * The pages a search of the help found, the closest first, each with where it is and the line
 * that holds the words.
 *
 * @var list<HelpSearchHit> $hits
 * @var string $query
 */

$matches = count($hits);
$words = array_map(static fn(string $word): string => preg_quote($word, '/'), HelpSearch::words($query));

/** A line with each word of the search in bold. */
$marked = static function (string $text) use ($words): string {
    $html = '';
    foreach (preg_split('/(' . implode('|', $words) . ')/iu', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text] as $at => $part) {
        $html .= $at % 2 === 1 ? '<strong>' . ViewEscape::escape($part) . '</strong>' : ViewEscape::escape($part);
    }

    return $html;
};
?>
<div class="help-index" aria-live="polite">
    <?php if ($hits === []): ?>
        <?= EmptyState::line('No help page matches this search.') ?>
    <?php else: ?>
        <p class="help-index-count"><?= $matches === 1 ? '1 page matches.' : $matches . ' pages match.' ?></p>
        <div class="card card--flush">
            <ul class="help-list">
                <?php foreach ($hits as $hit): ?>
                    <li><a class="help-list-item help-list-item--hit" href="<?= ViewEscape::escape($hit->page->url()) ?>">
                        <span class="help-list-title"><?= $marked($hit->page->title) ?></span>
                        <span class="help-list-place"><?= ViewEscape::name($hit->page->sectionTitle) ?> / <?= ViewEscape::name($hit->page->groupTitle) ?></span>
                        <span class="help-list-desc"><?= $marked($hit->text) ?></span>
                    </a></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>
</div>
