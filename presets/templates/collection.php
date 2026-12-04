<?php

declare(strict_types=1);

use PresetSite\View\CollectionView;
use Site\View\Html;

/**
 * A collection: its presets as cards, and Copy All and Send All.
 *
 * @var CollectionView $view
 */
$collection = $view->collection;
$now        = $view->now();
?>
<section class="page-head ps-head ps-person-head">
    <div class="wrap">
        <div class="kicker caps"><a href="/">Presets</a> / <a href="/collections">Collections</a></div>
        <h1><?= Html::e($collection->name) ?></h1>
        <p class="ps-lede"><?= Html::e($collection->description) ?></p>
        <p class="ps-stats"><span><b><?= Html::e($view->countText()) ?></b></span><span><?= Html::e($view->kindsText()) ?></span><span>by <?php if ($view->authorUrl() !== ''): ?><a href="<?= Html::e($view->authorUrl()) ?>"><?= Html::e($collection->by()) ?></a><?php else: ?><b><?= Html::e($collection->by()) ?></b><?php endif; ?></span><?php if ($view->updatedText() !== ''): ?><span><?= Html::e($view->updatedText()) ?></span><?php endif; ?></p>
        <div class="ps-row ps-collection-actions">
            <button class="btn primary" type="button" data-copy="ps-bundle" data-copied="Copied"><?= Html::e(CollectionView::COPY_ALL) ?></button>
<?php $sendPath = 'collection/' . $collection->id; $sendName = 'its ' . $view->countText(); $sendLabel = CollectionView::SEND_ALL; require __DIR__ . '/send.php'; ?>
        </div>
    </div>
</section>

<div class="wrap ps-collection">
    <div class="ps-grid ps-grid--three">
<?php foreach ($view->shown() as ['preset' => $preset, 'score' => $score]): ?>
<?php require __DIR__ . '/card.php'; ?>
<?php endforeach; ?>
    </div>
    <pre id="ps-bundle" hidden><?= Html::e($view->bundle()) ?></pre>
</div>
