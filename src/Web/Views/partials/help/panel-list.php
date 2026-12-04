<?php
declare(strict_types=1);

use App\Web\Help\HelpIndex;
use App\Web\Help\HelpSearchHit;
use App\Web\Presenters\SearchField;
use App\Web\Presenters\ViewEscape;

/**
 * Every help page in the help panel: a search box, and under it the list, or the pages the search
 * found. `app/help-panel` asks again as the reader types and swaps the part under the box.
 *
 * @var HelpIndex $index Every page.
 * @var list<HelpSearchHit> $hits The pages the search found.
 * @var string $query The search, empty for every page.
 */
?>
<div class="help-index-top">
    <?= SearchField::open(fill: true) ?>
        <input class="search-field-input" type="search" value="<?= ViewEscape::escape($query) ?>"
               placeholder="Search help" aria-label="Search the help pages" autocomplete="off" data-help-panel-search>
    <?= SearchField::close() ?>
</div>
<div data-help-panel-results>
    <?php if (trim($query) !== ''): ?>
        <?php include __DIR__ . '/hits.php'; ?>
    <?php else: ?>
        <?php include __DIR__ . '/pages.php'; ?>
    <?php endif; ?>
</div>
