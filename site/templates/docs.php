<?php

declare(strict_types=1);

use Site\View\DocsView;
use Site\View\Html;

/**
 * A guide, manual or API page, or a group's own page: the section menu, the article and its
 * contents column.
 *
 * @var DocsView $view
 */
$page = $view->page;
?>
<div class="docs">
<?php require __DIR__ . '/docs-nav.php'; ?>

    <article class="prose">
        <div class="crumbs"><a href="/<?= Html::e($page->section) ?>"><?= Html::e($view->sectionTitle()) ?></a><?php foreach ($view->crumbs() as $crumb): ?><span>/</span><a href="<?= Html::e($crumb->url()) ?>"><?= Html::e($crumb->title) ?></a><?php endforeach; ?></div>
        <h1><?= Html::e($page->title) ?></h1>
<?php if ($page->description !== ''): ?>
        <p class="lede"><?= Html::e($view->lede()) ?></p>
<?php endif; ?>
<?php if (!$page->isGroupPage()): ?>
        <div class="meta"><?php foreach ($view->meta() as $item): ?><span><?= Html::e($item) ?></span><?php endforeach; ?></div>
<?php endif; ?>

<?= $view->bodyHtml ?>

<?php if ($view->previous !== null || $view->next !== null): ?>
        <div class="pager">
<?php if ($view->previous !== null): ?>
            <a href="<?= Html::e($view->previous->url()) ?>"><small>Previous</small><b>&#8592; <?= Html::e($view->previous->title) ?></b></a>
<?php else: ?>
            <span></span>
<?php endif; ?>
<?php if ($view->next !== null): ?>
            <a class="next" href="<?= Html::e($view->next->url()) ?>"><small>Next</small><b><?= Html::e($view->next->title) ?> &#8594;</b></a>
<?php endif; ?>
        </div>
<?php endif; ?>
    </article>

<?php if ($view->rendered->toc !== []): ?>
    <aside class="toc">
        <h4>On this page</h4>
<?php foreach ($view->rendered->toc as $heading): ?>
        <a<?php if ($heading['level'] === 3): ?> class="sub"<?php endif; ?> href="#<?= Html::e($heading['id']) ?>"><?= Html::e($heading['text']) ?></a>
<?php endforeach; ?>
    </aside>
<?php endif; ?>
</div>
