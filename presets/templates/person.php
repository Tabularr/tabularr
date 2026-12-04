<?php

declare(strict_types=1);

use PresetSite\View\PersonView;
use Site\View\Html;

/**
 * An author's page: everything one person shared and their totals.
 *
 * @var PersonView $view
 */
$now = $view->now();
?>
<section class="page-head ps-head ps-person-head">
    <div class="wrap">
        <div class="kicker caps"><a href="/">Presets</a> / People</div>
        <h1><?= Html::e($view->login) ?></h1>
        <p class="ps-stats"><span><b><?= Html::e($view->countText()) ?></b></span><span><?= Html::e($view->downloadsText()) ?></span><?php if ($view->ratingText() !== ''): ?><span><?= Html::e($view->ratingText()) ?></span><?php endif; ?><?php if ($view->sinceText() !== ''): ?><span><?= Html::e($view->sinceText()) ?></span><?php endif; ?></p>
        <p class="ps-small">A GitHub login, shown as plain text. The website keeps nothing else about a person, and never links away.</p>
    </div>
</section>

<div class="wrap">
    <div class="ps-tools">
        <span role="status"><?= Html::e($view->countText()) ?></span>
        <nav class="ps-sorts" aria-label="Order">
<?php foreach (PersonView::SORTS as $sort): ?>
            <a href="<?= Html::e($view->sortUrl($sort)) ?>"<?php if ($sort === $view->sort): ?> aria-current="true"<?php endif; ?>><?= Html::e($sort->label()) ?></a>
<?php endforeach; ?>
        </nav>
    </div>
    <div class="ps-grid ps-grid--three">
<?php foreach ($view->shown() as ['preset' => $preset, 'score' => $score]): ?>
<?php require __DIR__ . '/card.php'; ?>
<?php endforeach; ?>
    </div>
</div>
