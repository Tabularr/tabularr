<?php

declare(strict_types=1);

use PresetSite\AccountPages;
use PresetSite\Accounts\Session;
use PresetSite\Accounts\SignIn;
use PresetSite\ReviewPages;
use PresetSite\Reviews\Verdict;
use PresetSite\View\ReviewAskView;
use Site\View\Html;

/**
 * Asks before a preset is removed or an account is blocked.
 *
 * @var ReviewAskView $view
 */
?>
<div class="wrap ps-narrow ps-account">
    <h1><?= Html::e($view->title) ?></h1>
    <p><?= Html::e($view->text) ?></p>
<?php if (!$view->isFresh): ?>
    <p class="ps-note">This needs a sign-in that is at most 15 minutes old. GitHub may send you back at once.</p>
    <form method="post" action="<?= Html::e(AccountPages::SIGN_IN) ?>">
        <input type="hidden" name="<?= Html::e(SignIn::TO) ?>" value="<?= Html::e($view->action) ?>">
        <div class="ps-row"><button class="btn primary" type="submit">Continue on GitHub</button><a class="btn" href="<?= Html::e($view->back) ?>">Back</a></div>
    </form>
<?php else: ?>
<?php if ($view->problem() !== ''): ?>
    <p class="ps-note ps-note--bad" role="alert"><strong>Nothing was changed.</strong> <?= Html::e($view->problem()) ?></p>
<?php endif; ?>
    <form class="ps-form" method="post" action="<?= Html::e($view->action) ?>">
        <input type="hidden" name="<?= Html::e(Session::FORM) ?>" value="<?= Html::e($view->formToken()) ?>">
        <div class="ps-form-row">
            <label for="ps-reason">Reason</label>
            <select id="ps-reason" name="<?= Html::e(Verdict::REASON) ?>" required>
                <option value="">Choose one</option>
<?php foreach ($view->reasons() as $reason): ?>
                <option value="<?= Html::e($reason->value) ?>"<?php if ($reason === $view->verdict->reason): ?> selected<?php endif; ?>><?= Html::e($reason->sentence()) ?></option>
<?php endforeach; ?>
            </select>
        </div>
        <div class="ps-form-row">
            <label for="ps-note">A note the person reads</label>
            <textarea id="ps-note" name="<?= Html::e(Verdict::NOTE) ?>" rows="3" maxlength="<?= Html::e(Verdict::LENGTH) ?>"><?= Html::e($view->verdict->note) ?></textarea>
        </div>
<?php if ($view->offersAll): ?>
        <div class="ps-form-row"><label class="ps-check"><input type="checkbox" name="<?= Html::e(ReviewPages::REMOVES) ?>" value="1"> Remove the account’s public presets as well</label></div>
<?php endif; ?>
        <div class="ps-row"><button class="btn primary" type="submit"><?= Html::e($view->label) ?></button><a class="btn" href="<?= Html::e($view->back) ?>">Back</a></div>
    </form>
<?php endif; ?>
</div>
