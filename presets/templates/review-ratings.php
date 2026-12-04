<?php

declare(strict_types=1);

use PresetSite\Reviews\Revealed;
use PresetSite\View\ReviewRatingsView;
use PresetSite\View\ReviewTabs;
use Site\View\Html;

/**
 * Ratings that look as if they were made together.
 *
 * @var ReviewRatingsView $view
 */
$tabs = $view->tabs;
?>
<div class="wrap ps-review">
    <h1>Review</h1>
<?php require __DIR__ . '/review-tabs.php'; ?>
    <p class="ps-small">Each night lists the ratings of the last 30 days that look as if they were made together. Nothing is done about one by itself. Open an account to see everything it rated, and to void its ratings.</p>
<?php if ($view->bursts === []): ?>
    <p class="ps-empty">The last night listed none.</p>
<?php endif; ?>
<?php foreach ($view->bursts as $burst): ?>
    <section class="ps-reported">
        <h2>
<?php if ($burst['author'] !== null): ?>
            <a href="<?= Html::e(ReviewTabs::PEOPLE . '/' . $burst['author']->id) ?>"><?= Html::e($burst['author']->login) ?></a>
<?php else: ?>
            <a href="/p/<?= Html::e($burst['preset']) ?>"><?= Revealed::toHtml($burst['name'] === '' ? $burst['preset'] : $burst['name']) ?></a>
<?php endif; ?>
        </h2>
        <p class="ps-small"><?= Html::e($burst['kind']->sentence(count($burst['people']))) ?>. Listed <?= Html::e(substr($burst['foundAt'], 0, 16)) ?> UTC.</p>
        <ul class="ps-queue">
<?php foreach ($burst['people'] as ['person' => $person, 'isVoid' => $isVoid]): ?>
            <li>
                <a href="<?= Html::e(ReviewTabs::PEOPLE . '/' . $person->id) ?>"><?= Html::e($person->login) ?></a>
<?php if ($isVoid): ?>
                <span class="ps-state ps-state--bad">Voided</span>
<?php endif; ?>
                <span class="ps-small">GitHub account from <?= Html::e($person->since) ?>, here first on <?= Html::e($person->firstDay) ?></span>
            </li>
<?php endforeach; ?>
        </ul>
    </section>
<?php endforeach; ?>
</div>
