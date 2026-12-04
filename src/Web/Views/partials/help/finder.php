<?php
declare(strict_types=1);

use App\Web\Config\AppDestination;
use App\Web\Config\Icon;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\SearchField;
use App\Web\Presenters\ViewEscape;

/**
 * The bar of a help page in a narrow window, where the help's menu leaves: the list of every page
 * and the search, which stay on screen as the text scrolls.
 */
?>
<div class="help-finder">
    <a class="btn btn--sm" href="<?= ViewEscape::escape(AppLink::url(AppDestination::Help)) ?>"><?= Icon::AllHelpPages->html() ?> All Help Pages</a>
    <form class="help-finder-form" role="search" action="<?= ViewEscape::escape(AppLink::url(AppDestination::Help)) ?>">
        <?= SearchField::open(small: true, fill: true) ?>
            <input class="search-field-input" type="search" name="q" placeholder="Search help" aria-label="Search the help pages" autocomplete="off">
        <?= SearchField::close() ?>
    </form>
</div>
