<?php

declare(strict_types=1);

use PresetSite\Accounts\Session;
use PresetSite\Reviews\Revealed;
use PresetSite\View\ReviewPersonView;
use Site\View\Html;

/**
 * One person, as the reviewer reads them.
 *
 * @var ReviewPersonView $view
 */
$tabs   = $view->tabs;
$person = $view->author->person;
?>
<div class="wrap ps-review">
    <h1><?= Html::e($person->login) ?></h1>
<?php require __DIR__ . '/review-tabs.php'; ?>
<?php if ($view->block !== null): ?>
    <p class="ps-note ps-note--bad"><strong>Blocked on <?= Html::e(substr($view->block['madeAt'], 0, 10)) ?>.</strong> <?= Html::e($view->block['reason']?->sentence() ?? '') ?> <?= Html::e($view->block['note']) ?></p>
<?php endif; ?>
    <dl class="ps-kept">
        <dt>GitHub number</dt><dd><?= Html::e((string) $person->id) ?></dd>
        <dt>GitHub account made on</dt><dd><?= Html::e($person->since) ?></dd>
        <dt>First sign-in here</dt><dd><?= Html::e($person->firstDay) ?></dd>
        <dt>Latest sign-in here</dt><dd><?= Html::e($person->lastDay) ?></dd>
        <dt>Presets</dt><dd><?= Html::e($view->author->record()) ?></dd>
<?php if ($view->author->more() !== ''): ?>
        <dt>Beside that</dt><dd><?= Html::e($view->author->more()) ?></dd>
<?php endif; ?>
    </dl>
<?php if ($view->canBlock()): ?>
    <div class="ps-row"><a class="btn" href="<?= Html::e($view->url()) ?>/block">Block this account</a></div>
<?php elseif ($view->block !== null && !$view->isReadOnly): ?>
    <form method="post" action="<?= Html::e($view->url()) ?>/unblock">
        <input type="hidden" name="<?= Html::e(Session::FORM) ?>" value="<?= Html::e($view->formToken()) ?>">
        <div class="ps-row"><button class="btn" type="submit">Unblock this account</button></div>
    </form>
<?php endif; ?>
    <h2>Presets</h2>
<?php if ($view->versions === []): ?>
    <p>None.</p>
<?php endif; ?>
    <ul class="ps-queue">
<?php foreach ($view->versions as $version): ?>
        <li>
            <span class="ps-type ps-type--<?= Html::e($version->kind->cssName()) ?>"><?= Html::e($version->kind->label()) ?></span>
            <a href="<?= Html::e($version->reviewUrl()) ?>"><?= Revealed::toHtml($version->name) ?></a>
            <span class="ps-small">Version <?= Html::e($version->number) ?>, <?= Html::e(lcfirst($version->stateText())) ?>, sent <?= Html::e($version->sent()) ?></span>
        </li>
<?php endforeach; ?>
    </ul>
    <h2>Ratings</h2>
<?php if ($view->author->isVoid): ?>
    <p class="ps-note ps-note--bad"><strong>They do not count.</strong> The account reads so on its page, and can give no more.</p>
<?php endif; ?>
<?php if ($view->ratings === []): ?>
    <p>None.</p>
<?php endif; ?>
    <ul class="ps-queue">
<?php foreach ($view->ratings as $rating): ?>
        <li><a href="/p/<?= Html::e($rating['preset']) ?>"><?= Revealed::toHtml($rating['name'] === '' ? $rating['preset'] : $rating['name']) ?></a> <span class="ps-small"><?= Html::e($rating['stars']) ?> of 5, <?= Html::e(substr($rating['ratedAt'], 0, 16)) ?> UTC</span></li>
<?php endforeach; ?>
    </ul>
<?php if ($view->canVoid()): ?>
    <form method="post" action="<?= Html::e($view->url()) ?>/<?= Html::e($view->author->isVoid ? 'unvoid' : 'void') ?>">
        <input type="hidden" name="<?= Html::e(Session::FORM) ?>" value="<?= Html::e($view->formToken()) ?>">
        <div class="ps-row"><button class="btn" type="submit"><?= Html::e($view->author->isVoid ? 'Count its ratings again' : 'Void its ratings') ?></button></div>
    </form>
<?php endif; ?>
    <h2>Decisions</h2>
<?php if ($view->decisions === []): ?>
    <p>None.</p>
<?php endif; ?>
    <ul class="ps-queue">
<?php foreach ($view->decisions as $decision): ?>
        <li><b><?= Html::e($decision->what->label()) ?></b> <span><?= Revealed::toHtml($decision->name) ?></span> <span class="ps-small"><?= Html::e($decision->at()) ?>. <?= Html::e($decision->reason?->sentence() ?? '') ?> <?= Html::e($decision->note) ?></span></li>
<?php endforeach; ?>
    </ul>
</div>
