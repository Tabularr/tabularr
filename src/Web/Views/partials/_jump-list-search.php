<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Presenters\SearchField;
use App\Web\Presenters\ViewEscape;

/** Renders the search field for the body inside the same jump-list root. */

$searchLabel = Cast::toString($searchLabel ?? 'Search');
?>
<div class="menu-search">
    <?= SearchField::open(small: true, fill: true) ?>
    <input type="text"
           class="search-field-input"
           placeholder="<?= ViewEscape::escape($searchLabel) ?>…"
           aria-label="<?= ViewEscape::escape($searchLabel) ?>"
           autocomplete="off"
           spellcheck="false"
           data-jump-list-search>
    <?= SearchField::close() ?>
</div>
