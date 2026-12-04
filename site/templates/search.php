<?php

declare(strict_types=1);

use Site\Search\SearchQuery;
use Site\View\Html;
use Site\View\SearchView;

/**
 * The search page. The server renders the results, so a result list has an address and works
 * without JavaScript. `site.js` swaps in `#search-results` as the visitor types.
 *
 * @var SearchView $view
 */
?>
<section class="page-head center">
    <div class="wrap">
        <div class="kicker caps">Search</div>
        <h1>Search the docs</h1>
        <p>Guides, the manual, the API reference, and the changelog, in one box.</p>
    </div>
</section>

<div class="wrap">
    <div class="search">
        <form class="search-box" role="search" action="/search" method="get">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
            <input id="q" name="q" type="search" value="<?= Html::e($view->query->text) ?>" maxlength="<?= Html::e(SearchQuery::MAX_CHARACTERS) ?>" aria-label="Search the docs" autocomplete="off" spellcheck="false" autofocus>
<?php if ($view->section !== ''): ?>
            <input type="hidden" name="section" value="<?= Html::e($view->section) ?>">
<?php endif; ?>
            <kbd>Esc</kbd>
        </form>

        <div id="search-results">
            <nav class="search-sections" aria-label="Section">
<?php foreach ($view->sections() as $key => $entry): ?>
                <a href="<?= Html::e($view->url($key)) ?>" data-search<?php if ($key === $view->section): ?> aria-current="true"<?php endif; ?>><?= Html::e($entry['label']) ?><?php if (!$view->query->isEmpty()): ?><span><?= Html::e(number_format($entry['count'])) ?></span><?php endif; ?></a>
<?php endforeach; ?>
                <span class="search-count"><?= Html::e($view->countText()) ?></span>
            </nav>
            <ul class="search-results">
<?php foreach ($view->results->hits as $hit): ?>
                <li>
                    <a href="<?= Html::e($hit['url']) ?>">
                        <div class="hit-where"><span class="hit-section"><?= Html::e(SearchView::sectionLabel($hit['section'])) ?></span><?= Html::e($hit['place']) ?></div>
                        <b><?= $view->titleHtml($hit) ?></b>
<?php if ($hit['text'] !== ''): ?>
                        <p><?= $view->snippetHtml($hit) ?></p>
<?php endif; ?>
                    </a>
                </li>
<?php endforeach; ?>
<?php if (!$view->query->isEmpty() && $view->results->hits === []): ?>
                <li class="search-empty"><?= Html::e($view->emptyText()) ?></li>
<?php endif; ?>
            </ul>
<?php if ($view->isCut()): ?>
            <p class="search-more">The first <?= Html::e(count($view->results->hits)) ?> are shown. Add a word to narrow the list.</p>
<?php endif; ?>
<?php if ($view->presetsUrl() !== null): ?>
            <p class="search-presets"><a href="<?= Html::e($view->presetsUrl()) ?>">Look for “<?= Html::e($view->query->text) ?>” in presets</a></p>
<?php endif; ?>
        </div>
    </div>
</div>
