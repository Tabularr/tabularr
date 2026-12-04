<?php

declare(strict_types=1);

use PresetSite\Reviews\Revealed;
use PresetSite\View\ReviewListView;
use Site\View\Html;

/**
 * A list of versions: those that wait, or those that were decided one way.
 *
 * @var ReviewListView $view
 */
$tabs = $view->tabs;
?>
<div class="wrap ps-review">
    <h1>Review</h1>
<?php require __DIR__ . '/review-tabs.php'; ?>
<?php if ($view->versions === []): ?>
    <p class="ps-empty"><?= Html::e($view->list->emptyText()) ?></p>
<?php endif; ?>
    <ul class="ps-queue">
<?php foreach ($view->versions as $version): ?>
        <li>
            <span class="ps-type ps-type--<?= Html::e($version->kind->cssName()) ?>"><?= Html::e($version->kind->label()) ?></span>
            <a href="<?= Html::e($version->reviewUrl()) ?>"><?= Revealed::toHtml($version->name) ?></a>
            <span class="ps-small"><?= Html::e($view->what($version)) ?>, <?= Html::e($version->login === '' ? 'a former user' : $version->login) ?>, <?= Html::e($view->when($version)) ?></span>
<?php if ($version->reason !== null): ?>
            <span class="ps-small"><?= Html::e($version->reason->sentence()) ?><?php if ($version->note !== ''): ?> <?= Html::e($version->note) ?><?php endif; ?></span>
<?php endif; ?>
        </li>
<?php endforeach; ?>
    </ul>
<?php require __DIR__ . '/review-pager.php'; ?>
</div>
