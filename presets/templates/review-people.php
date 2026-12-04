<?php

declare(strict_types=1);

use PresetSite\View\ReviewPeopleView;
use PresetSite\View\ReviewTabs;
use Site\View\Html;

/**
 * The people who signed in, with what became of what they sent.
 *
 * @var ReviewPeopleView $view
 */
$tabs = $view->tabs;
?>
<div class="wrap ps-review">
    <h1>Review</h1>
<?php require __DIR__ . '/review-tabs.php'; ?>
    <ul class="ps-queue">
<?php foreach ($view->people as $author): ?>
        <li>
            <a href="<?= Html::e(ReviewTabs::PEOPLE . '/' . $author->person->id) ?>"><?= Html::e($author->person->login) ?></a>
<?php if ($author->isBlocked): ?>
            <span class="ps-state ps-state--bad">Blocked</span>
<?php endif; ?>
<?php if ($author->isVoid): ?>
            <span class="ps-state ps-state--bad">Ratings voided</span>
<?php endif; ?>
            <span class="ps-small"><?= Html::e($author->record()) ?><?php if ($author->more() !== ''): ?>, <?= Html::e($author->more()) ?><?php endif; ?>, here last on <?= Html::e($author->person->lastDay) ?></span>
        </li>
<?php endforeach; ?>
    </ul>
<?php require __DIR__ . '/review-pager.php'; ?>
</div>
