<?php

declare(strict_types=1);

use PresetSite\AccountPages;
use PresetSite\Accounts\Session;
use PresetSite\View\AccountView;
use Site\View\Html;

/**
 * What the site keeps of a person, with the ways to take it along and to end it.
 *
 * @var AccountView $view
 */
$person = $view->session->person;
?>
<div class="wrap ps-narrow ps-account">
    <h1>Your account</h1>
<?php if ($view->isReadOnly): ?>
    <p class="ps-note">The website is read only at the moment, so nothing here can be changed.</p>
<?php endif; ?>
<?php if ($view->block !== null): ?>
    <p class="ps-note ps-note--bad"><strong>This account cannot send, rate, or report presets.</strong> <?= Html::e($view->block['reason']?->sentence() ?? '') ?> <?= Html::e($view->block['note']) ?> To say something about it, write to contact@tabularr.com.</p>
<?php endif; ?>
<?php if ($view->void !== null): ?>
    <p class="ps-note ps-note--bad"><strong>Your ratings do not count.</strong> <?= Html::e($view->voidText()) ?> To say something about it, write to contact@tabularr.com.</p>
<?php endif; ?>
    <dl class="ps-kept">
        <dt>GitHub login</dt><dd><?= Html::e($person->login) ?></dd>
        <dt>GitHub number</dt><dd><?= Html::e((string) $person->id) ?></dd>
        <dt>GitHub account made on</dt><dd><?= Html::e($person->since) ?></dd>
        <dt>First sign-in here</dt><dd><?= Html::e($person->firstDay) ?></dd>
        <dt>Latest sign-in here</dt><dd><?= Html::e($person->lastDay) ?></dd>
        <dt>Presets you sent</dt><dd><?= Html::e(number_format($view->presets)) ?></dd>
        <dt>Presets you rated</dt><dd><?= Html::e(number_format(count($view->ratings))) ?></dd>
        <dt>Signed in on</dt><dd><?= Html::e($view->browsers()) ?></dd>
        <dt>This sign-in ends</dt><dd><?= Html::e($view->expires()) ?></dd>
    </dl>

    <h2>Sign out</h2>
    <div class="ps-row">
        <form method="post" action="<?= Html::e(AccountPages::SIGN_OUT) ?>">
            <input type="hidden" name="<?= Html::e(Session::FORM) ?>" value="<?= Html::e($view->formToken()) ?>">
            <button class="btn primary" type="submit">Sign out</button>
        </form>
<?php if (!$view->isReadOnly): ?>
        <form method="post" action="<?= Html::e(AccountPages::SIGN_OUT) ?>">
            <input type="hidden" name="<?= Html::e(Session::FORM) ?>" value="<?= Html::e($view->formToken()) ?>">
            <input type="hidden" name="<?= Html::e(AccountPages::EVERYWHERE) ?>" value="1">
            <button class="btn" type="submit">Sign out everywhere</button>
        </form>
<?php endif; ?>
    </div>

<?php if ($view->ratings !== []): ?>
    <h2>Your ratings</h2>
    <ul class="ps-yours">
<?php foreach ($view->ratings as $rating): ?>
        <li><a href="/p/<?= Html::e($rating['preset']) ?>"><?= Html::e($rating['name'] === '' ? $rating['preset'] : $rating['name']) ?></a><span class="ps-state"><?= Html::e($rating['stars']) ?> of 5</span></li>
<?php endforeach; ?>
    </ul>
    <p class="ps-small">You change one, or take it back, on the preset’s page.</p>
<?php endif; ?>

    <h2>A copy of everything</h2>
    <p>One JSON file with everything this website keeps under your account, the presets and what was decided about them included. The <a href="<?= Html::e($view->privacy) ?>">privacy page</a> says why each thing is kept and for how long.</p>
    <div class="ps-row"><a class="btn" href="<?= Html::e(AccountPages::EXPORT) ?>">Download a copy</a></div>

<?php if (!$view->isReadOnly): ?>
    <h2>Delete the account</h2>
    <p>Everything above is deleted at once. You are asked first, and choose whether your public presets go with it.</p>
    <div class="ps-row"><a class="btn" href="<?= Html::e(AccountPages::DELETE) ?>">Delete your account</a></div>
<?php endif; ?>
</div>
