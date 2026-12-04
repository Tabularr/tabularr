<?php

declare(strict_types=1);

use PresetSite\Catalog\Query;
use PresetSite\View\GalleryView;
use Site\View\Html;

/**
 * The list of presets: people's or Tabularr's own, never mixed. The server filters and sorts it, so a list
 * has an address and works without JavaScript. `site.js` swaps in `#search-results` as the visitor types.
 *
 * @var GalleryView $view
 */
$query = $view->query;
$now   = $view->now();
?>
<section class="page-head center ps-head">
    <div class="wrap">
        <div class="kicker caps">Presets</div>
        <h1><?= Html::e($view->hasTagSets() ? 'Presets for the Media Table and Title Tags' : 'Presets for the Media Table') ?></h1>
        <p>The <?= Html::e(number_format($view->total())) ?> <?= Html::e($view->hasTagSets() ? 'columns, filters, styles, and tag sets' : 'columns, filters, and styles') ?> that come with Tabularr<?php if ($view->community() > 0): ?>, and <?= Html::e(number_format($view->community())) ?> that people made<?php endif; ?>. Every preview is drawn by Tabularr <?= Html::e($view->version()) ?> itself, over a library that does not exist.</p>
        <form class="search-box ps-search" id="ps-form" role="search" action="/" method="get">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
            <input id="ps-q" name="q" type="search" value="<?= Html::e($query->text) ?>" maxlength="<?= Html::e(Query::MAX_CHARACTERS) ?>" placeholder="Search presets" aria-label="Search presets" autocomplete="off" spellcheck="false">
<?php foreach (['from' => $view->hasPeople && !$query->isPeople ? Query::TABULARR : '', 'kind' => $query->kind->value ?? '', 'category' => $query->category, 'rating' => $query->rating, 'updated' => $query->updated, 'works' => $query->works ? Query::WORKS : ''] as $name => $value): ?>
<?php if ($value !== ''): ?>
            <input type="hidden" name="<?= Html::e($name) ?>" value="<?= Html::e($value) ?>">
<?php endif; ?>
<?php endforeach; ?>
        </form>
    </div>
</section>

<div id="search-results">
<?php if ($view->lists() !== []): ?>
    <nav class="wrap ps-tabs" aria-label="Lists">
<?php foreach ($view->lists() as $entry): ?>
        <a href="<?= Html::e($entry['url']) ?>" data-search<?php if ($entry['current']): ?> aria-current="page"<?php endif; ?>><?= Html::e($entry['label']) ?> <span><?= Html::e(number_format((int) $entry['count'])) ?></span></a>
<?php endforeach; ?>
    </nav>
<?php endif; ?>
<?php if ($view->collections !== []): ?>
<section class="wrap ps-collections" aria-labelledby="ps-collections-title">
    <div class="ps-collections-head"><h2 id="ps-collections-title">Collections</h2><a href="/collections">All collections</a></div>
<?php $tiles = $view->collections; require __DIR__ . '/collection-tiles.php'; ?>
</section>
<?php endif; ?>
<div class="wrap ps-layout">
    <button class="btn ps-filter-btn" type="button" aria-controls="ps-side" aria-expanded="false" data-filters>Filters <span><?= Html::e($view->filtersText()) ?></span></button>
    <aside class="ps-side" id="ps-side">
<?php foreach (['Kind' => $view->kinds(), 'Rating' => $view->ratings(), 'Updated' => $view->updated()] as $title => $entries): ?>
<?php if ($entries !== []): ?>
        <h2><?= Html::e($title) ?></h2>
        <nav class="ps-list" aria-label="<?= Html::e($title) ?>">
<?php foreach ($entries as $entry): ?>
            <a href="<?= Html::e($entry['url']) ?>" data-search<?php if ($entry['current']): ?> aria-current="true"<?php endif; ?>><?= Html::e($entry['label']) ?><?php if ($entry['count'] !== null): ?> <span><?= Html::e(number_format($entry['count'])) ?></span><?php endif; ?></a>
<?php endforeach; ?>
        </nav>
<?php endif; ?>
<?php endforeach; ?>
<?php if ($view->works() !== []): ?>
        <h2>Works with</h2>
        <nav class="ps-list" aria-label="Works with">
<?php foreach ($view->works() as $entry): ?>
            <a href="<?= Html::e($entry['url']) ?>" data-search<?php if ($entry['current']): ?> aria-current="true"<?php endif; ?>><?= Html::e($entry['label']) ?></a>
<?php endforeach; ?>
        </nav>
<?php endif; ?>
        <h2>Category</h2>
        <nav class="ps-list" aria-label="Category">
<?php foreach ($view->categories() as $entry): ?>
            <a href="<?= Html::e($entry['url']) ?>" data-search<?php if ($entry['current']): ?> aria-current="true"<?php endif; ?>><?= Html::e($entry['label']) ?> <span><?= Html::e(number_format((int) $entry['count'])) ?></span></a>
<?php endforeach; ?>
        </nav>
    </aside>

    <section>
        <div class="ps-tools">
            <span role="status"><?= Html::e($view->countText()) ?></span>
<?php if ($view->chips() !== []): ?>
            <span class="ps-chips">
<?php foreach ($view->chips() as $chip): ?>
                <a class="ps-chip" href="<?= Html::e($chip['url']) ?>" data-search><?= Html::e($chip['label']) ?> <span aria-label="Take away">×</span></a>
<?php endforeach; ?>
            </span>
<?php endif; ?>
<?php if (count($view->sorts()) > 1 && !$view->isNobodysYet()): ?>
            <label>Sort by
                <select id="ps-sort" name="sort" form="ps-form">
<?php foreach ($view->sorts() as $sort): ?>
                    <option value="<?= Html::e($view->sortValue($sort)) ?>"<?php if ($sort === $query->sort): ?> selected<?php endif; ?>><?= Html::e($sort->label()) ?></option>
<?php endforeach; ?>
                </select>
            </label>
<?php endif; ?>
        </div>
<?php if ($view->hasPeople && !$query->isPeople): ?>
        <p class="ps-own-note">These are part of Tabularr itself, so they have no stars, no downloads, and no place in the list from people. Each one’s page says where to find it in Tabularr.</p>
<?php endif; ?>

<?php if ($view->isNobodysYet()): ?>
        <div class="ps-invite">
            <h2><?= Html::e($view->nobodysYetText()) ?></h2>
            <p>Tabularr’s own <?= Html::e(number_format($view->total())) ?> are under Tabularr’s own. Yours can be the first: send one, and it shows here for everyone once a person has looked it over.</p>
            <div class="ps-row"><a class="btn primary" href="/submit">Submit a preset</a><a class="btn" href="<?= Html::e($query->withList(false)->url()) ?>">See Tabularr’s own</a></div>
            <ol class="ps-how">
                <li>In Tabularr, choose <b>Export</b> in a builder’s preset menu, or <b>Share…</b>.</li>
                <li>Sign in here with GitHub and paste it.</li>
                <li>A person looks it over, and it shows here.</li>
            </ol>
        </div>
<?php elseif ($view->shown() === []): ?>
        <p class="ps-empty">No preset matches. Try fewer words, or take a filter away.</p>
<?php endif; ?>
        <div class="ps-grid">
<?php foreach ($view->shown() as ['preset' => $preset, 'score' => $score]): ?>
<?php require __DIR__ . '/card.php'; ?>
<?php endforeach; ?>
        </div>

<?php if ($view->pageUrls() !== []): ?>
        <nav class="ps-pages" aria-label="Pages">
<?php foreach ($view->pageUrls() as ['page' => $page, 'url' => $url]): ?>
<?php if ($url === ''): ?>
            <span>…</span>
<?php else: ?>
            <a href="<?= Html::e($url) ?>" data-search="top"<?php if ($page === $view->page): ?> aria-current="page"<?php endif; ?>><?= Html::e($page) ?></a>
<?php endif; ?>
<?php endforeach; ?>
        </nav>
<?php endif; ?>
    </section>
</div>
</div>
