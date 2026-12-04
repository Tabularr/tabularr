<?php

declare(strict_types=1);

use PresetSite\Accounts\Session;
use PresetSite\ReviewPages;
use PresetSite\Reviews\Revealed;
use PresetSite\View\ReviewReportsView;
use PresetSite\View\ReviewTabs;
use Site\View\Html;

/**
 * The presets with open reports, and the ones reports do not hide.
 *
 * @var ReviewReportsView $view
 */
$tabs = $view->tabs;
?>
<div class="wrap ps-review">
    <h1>Review</h1>
<?php require __DIR__ . '/review-tabs.php'; ?>
<?php if ($view->refusal !== null): ?>
    <p class="ps-note ps-note--bad" role="alert"><strong>Nothing was decided.</strong> <?= Html::e($view->refusal->sentence()) ?></p>
<?php endif; ?>
    <p class="ps-small">Three reports from different internet connections hide a preset until you decide. Removing it upholds its reports. An email address goes when its report is closed.</p>
<?php if ($view->presets === []): ?>
    <p class="ps-empty">Nothing is reported.</p>
<?php endif; ?>
<?php foreach ($view->presets as $preset): ?>
    <section class="ps-reported">
        <h2>
<?php if ($preset->isCommunity()): ?>
            <a href="/review/<?= Html::e($preset->id) ?>/<?= Html::e((string) $preset->number) ?>"><?= Revealed::toHtml($preset->name) ?></a>
<?php else: ?>
            <a href="/p/<?= Html::e($preset->id) ?>"><?= Html::e($preset->name === '' ? $preset->id : $preset->name) ?></a>
<?php endif; ?>
<?php if ($preset->isHidden): ?>
            <span class="ps-state ps-state--bad">Hidden</span>
<?php endif; ?>
        </h2>
        <p class="ps-small"><?php if (!$preset->isCommunity()): ?>It comes with Tabularr, so reports hide nothing.<?php elseif ($preset->author === null): ?>By a former user.<?php else: ?>By <a href="<?= Html::e(ReviewTabs::PEOPLE . '/' . $preset->author) ?>"><?= Html::e($preset->login) ?></a>.<?php endif; ?></p>
        <ul class="ps-queue">
<?php foreach ($preset->reports as $report): ?>
            <li>
                <b><?= Html::e($report['reason']?->sentence() ?? '') ?></b>
                <span class="ps-small"><?= Html::e(substr($report['madeAt'], 0, 16)) ?> UTC<?php if ($report['email'] !== ''): ?>, <?= Revealed::toHtml($report['email']) ?><?php endif; ?></span>
<?php if ($report['said'] !== ''): ?>
                <span class="ps-said"><?= Revealed::toHtml($report['said']) ?></span>
<?php endif; ?>
            </li>
<?php endforeach; ?>
        </ul>
<?php if (!$view->isReadOnly): ?>
        <form method="post" action="<?= Html::e($view->dismissUrl($preset->id)) ?>">
            <input type="hidden" name="<?= Html::e(Session::FORM) ?>" value="<?= Html::e($view->formToken()) ?>">
            <input type="hidden" name="<?= Html::e(ReviewPages::UP_TO) ?>" value="<?= Html::e((string) $preset->last()) ?>">
<?php if ($preset->isCommunity()): ?>
            <p><label class="ps-check"><input type="checkbox" name="<?= Html::e(ReviewPages::FINE) ?>" value="1"> Mark it as fine, so that reports never hide it</label></p>
<?php endif; ?>
            <div class="ps-row">
                <button class="btn" type="submit">Nothing is wrong</button>
<?php if ($preset->isCommunity()): ?>
                <a class="btn" href="/review/<?= Html::e($preset->id) ?>/remove">Remove every version</a>
<?php endif; ?>
            </div>
        </form>
<?php endif; ?>
    </section>
<?php endforeach; ?>
<?php if ($view->fine !== []): ?>
    <h2>Marked as fine</h2>
    <ul class="ps-queue">
<?php foreach ($view->fine as $preset): ?>
        <li>
            <a href="/review/<?= Html::e($preset['id']) ?>/<?= Html::e((string) $preset['number']) ?>"><?= Revealed::toHtml($preset['name']) ?></a>
<?php if (!$view->isReadOnly): ?>
            <form method="post" action="<?= Html::e($view->notFineUrl($preset['id'])) ?>">
                <input type="hidden" name="<?= Html::e(Session::FORM) ?>" value="<?= Html::e($view->formToken()) ?>">
                <button class="ps-text-btn" type="submit">Let reports hide it again</button>
            </form>
<?php endif; ?>
        </li>
<?php endforeach; ?>
    </ul>
<?php endif; ?>
</div>
