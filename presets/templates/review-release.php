<?php

declare(strict_types=1);

use PresetSite\Accounts\Session;
use PresetSite\Reviews\Revealed;
use PresetSite\View\ReviewReleaseView;
use PresetSite\View\ReviewTabs;
use Site\View\Html;

/**
 * What a new release does to the presets people made, and the switch to it.
 *
 * @var ReviewReleaseView $view
 */
$tabs = $view->tabs;
?>
<div class="wrap ps-review">
    <h1>Review</h1>
<?php require __DIR__ . '/review-tabs.php'; ?>
<?php if ($view->refusal !== null): ?>
    <p class="ps-note ps-note--bad" role="alert"><strong>Nothing was switched.</strong> <?= Html::e($view->refusal->sentence()) ?></p>
<?php endif; ?>
<?php if (!$view->isBehind()): ?>
    <p>The site shows every preset as Tabularr <?= Html::e($view->shown) ?> takes it, which is the release of this upload. After the next upload, the hourly job has every preset drawn by its release, and this page says what it found.</p>
<?php else: ?>
    <p>The site shows the presets people made as Tabularr <?= Html::e($view->shown) ?> took them. The upload brought Tabularr <?= Html::e($view->uploaded) ?>, and the hourly job has each one drawn by it. Visitors see nothing of that until you switch. No preset is deleted or changed, and a download stays its author’s file.</p>
<?php endif; ?>
    <dl class="ps-kept">
<?php foreach ($view->counts() as $label => $count): ?>
        <dt><?= Html::e($label) ?></dt><dd><?= Html::e(number_format($count)) ?></dd>
<?php endforeach; ?>
    </dl>
<?php if ($view->changed !== []): ?>
    <h2>What <?= Html::e($view->uploaded) ?> does not take as it was</h2>
    <ul class="ps-queue">
<?php foreach ($view->changed as $preset): ?>
        <li>
            <b><?= Html::e($preset['result']->label()) ?></b>
            <a href="/review/<?= Html::e($preset['id']) ?>/<?= Html::e($preset['number']) ?>"><?= Revealed::toHtml($preset['name']) ?></a>
            <span class="ps-small"><?= Html::e($preset['isPublic'] ? 'Public' : 'Waiting') ?></span>
<?php foreach ($preset['notes'] as $note): ?>
            <span class="ps-small"><?= Revealed::toHtml($note) ?></span>
<?php endforeach; ?>
        </li>
<?php endforeach; ?>
    </ul>
<?php endif; ?>
<?php if ($view->isBehind() && !$view->isReadOnly): ?>
    <h2>Switch</h2>
    <p>Every preset then shows its new preview. One that loses something says what, and so does one that is refused, on its page and under its author’s presets.</p>
    <form method="post" action="<?= Html::e(ReviewTabs::RELEASE) ?>">
        <input type="hidden" name="<?= Html::e(Session::FORM) ?>" value="<?= Html::e($view->formToken()) ?>">
        <div class="ps-row"><button class="btn primary" type="submit"<?php if ($view->left > 0): ?> disabled<?php endif; ?>>Switch to <?= Html::e($view->uploaded) ?></button></div>
    </form>
<?php endif; ?>
</div>
