<?php

declare(strict_types=1);

use PresetSite\AccountPages;
use PresetSite\Accounts\Session;
use PresetSite\View\AccountView;
use Site\View\Html;

/**
 * Asks before the account is deleted.
 *
 * @var AccountView $view
 */
?>
<div class="wrap ps-narrow ps-account">
    <h1>Delete your account</h1>
    <p>This website then keeps nothing under <b><?= Html::e($view->session->person->login) ?></b>. It happens at once and cannot be undone. A backup can hold it for up to 35 days, and is used for nothing but a repair.</p>
    <p>Your ratings go too, and the scores of those presets are counted again.</p>
    <p>Your GitHub account is not touched. To take back the permission as well, look under Authorized GitHub Apps in your GitHub settings.</p>
    <form method="post" action="<?= Html::e(AccountPages::DELETE) ?>">
        <input type="hidden" name="<?= Html::e(Session::FORM) ?>" value="<?= Html::e($view->formToken()) ?>">
<?php if ($view->public > 0): ?>
        <fieldset class="ps-form-row">
            <legend>Your public presets</legend>
            <label class="ps-check"><input type="radio" name="<?= Html::e(AccountPages::PRESETS) ?>" value="delete" checked> <span><b>Delete them too</b> Their pages are gone. A copy someone already has stays theirs.</span></label>
            <label class="ps-check"><input type="radio" name="<?= Html::e(AccountPages::PRESETS) ?>" value="<?= Html::e(AccountPages::LEAVE) ?>"> <span><b>Leave them behind</b> They stay public, by a former user. You cannot change or delete them afterwards, and signing in again does not give them back.</span></label>
        </fieldset>
        <p>What you sent and is not public is deleted either way.</p>
<?php elseif ($view->presets > 0): ?>
        <p>The presets you sent are deleted with it.</p>
<?php endif; ?>
<?php if ($view->block !== null): ?>
        <p>This account is blocked. Its GitHub number, with the reason and the note, stays for as long as the block does.</p>
<?php endif; ?>
<?php if ($view->void !== null): ?>
        <p>The ratings of this account do not count. Its GitHub number stays for as long as that holds.</p>
<?php endif; ?>
        <p><label class="ps-check"><input type="checkbox" name="<?= Html::e(AccountPages::SURE) ?>" value="1" required> Delete my account and everything kept under it</label></p>
        <div class="ps-row">
            <button class="btn primary" type="submit">Delete the account</button>
            <a class="btn" href="<?= Html::e(AccountPages::ACCOUNT) ?>">Keep it</a>
        </div>
    </form>
</div>
