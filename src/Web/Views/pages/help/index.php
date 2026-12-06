<?php
declare(strict_types=1);

use App\Web\Help\HelpIndex;
use App\Web\Help\HelpSearchHit;
use App\Web\Presenters\SearchField;
use App\Web\Presenters\ViewEscape;

/**
 * The Help page, the front door to the help: a search over every page this version ships, a note
 * on the Open Help keys, the Start Here pages, one card per help group, the website's links, and
 * Show Again for the help tips.
 *
 * There is no form and no Save button. The search box asks `GET /help/pages` as the user types, and
 * the answer takes the place of everything under the box and puts the words in the address, so
 * Back from a page shows the same results. docs/HELP_PAGES.md.
 *
 * @var HelpIndex|null $index Every page, or null when none can be read.
 * @var list<HelpSearchHit> $hits The pages the search found.
 * @var string $query The search the page opened with.
 * @var string $missingHtml The status callout shown in place of the pages when `$index` is null.
 */
?>
<div class="settings-page settings-page--wide help-page help-page--index">

    <header class="help-page-head" data-page-head>
        <h1>Help</h1>
        <p class="help-page-lede">The guides and the manual for this version of Tabularr, with no network needed.</p>
    </header>

    <div class="settings-page-main" id="help-text" tabindex="-1">
        <?php if ($index !== null): ?>
            <div class="help-index-top">
                <?= SearchField::open(fill: true) ?>
                    <input class="search-field-input" type="search" name="q"
                           value="<?= ViewEscape::escape($query) ?>"
                           placeholder="Search help" aria-label="Search the help pages"
                           autocomplete="off"
                           hx-get="/help/pages" hx-trigger="input changed delay:200ms, search"
                           hx-target="#help-pages" hx-swap="innerHTML" hx-sync="this:replace">
                <?= SearchField::close() ?>
            </div>
        <?php endif; ?>
        <div id="help-pages"><?php include __DIR__ . '/../../partials/help/index-content.php'; ?></div>
    </div>

</div>
