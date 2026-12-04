<?php

declare(strict_types=1);

use PresetSite\Reviews\Revealed;
use PresetSite\View\ReviewLogView;
use PresetSite\View\ReviewTabs;
use Site\View\Html;

/**
 * The log of what was decided.
 *
 * @var ReviewLogView $view
 */
$tabs = $view->tabs;
?>
<div class="wrap ps-review">
    <h1>Review</h1>
<?php require __DIR__ . '/review-tabs.php'; ?>
    <p class="ps-small">Each decision is kept for two years. One about an account that was deleted names nobody.</p>
<?php if ($view->decisions === []): ?>
    <p class="ps-empty">Nothing was decided.</p>
<?php endif; ?>
    <ul class="ps-queue">
<?php foreach ($view->decisions as $decision): ?>
        <li>
            <b><?= Html::e($decision->what->label()) ?></b>
<?php if ($decision->preset !== null && $decision->number === null): ?>
            <a href="/p/<?= Html::e($decision->preset) ?>"><?= Revealed::toHtml($decision->name) ?></a>
<?php elseif ($decision->preset !== null): ?>
            <a href="/review/<?= Html::e($decision->preset) ?>/<?= Html::e((string) $decision->number) ?>"><?= Revealed::toHtml($decision->name) ?></a>
<?php elseif ($decision->name !== ''): ?>
            <span><?= Html::e($decision->name) ?></span>
<?php endif; ?>
<?php if ($decision->person !== null): ?>
            <a href="<?= Html::e(ReviewTabs::PEOPLE . '/' . $decision->person) ?>"><?= Html::e($decision->login) ?></a>
<?php endif; ?>
            <span class="ps-small"><?= Html::e($decision->at()) ?>. <?= Html::e($decision->reason?->sentence() ?? '') ?> <?= Html::e($decision->note) ?></span>
        </li>
<?php endforeach; ?>
    </ul>
<?php require __DIR__ . '/review-pager.php'; ?>
</div>
