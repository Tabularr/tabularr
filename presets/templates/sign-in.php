<?php

declare(strict_types=1);

use PresetSite\AccountPages;
use PresetSite\Accounts\SignIn;
use PresetSite\View\SignInView;
use Site\View\Html;

/**
 * Where a person signs in, and what the site keeps when they do.
 *
 * @var SignInView $view
 */
?>
<section class="page-head center">
    <div class="wrap">
        <div class="kicker caps">Presets</div>
        <h1>Sign in with GitHub</h1>
<?php if ($view->isOpen): ?>
        <p>An account is only needed to send or rate a preset. Browsing, downloading, and reporting need none.</p>
<?php else: ?>
        <p>Accounts are not open yet. Only the operator of this website can sign in.</p>
<?php endif; ?>
        <form class="head-actions ps-go" method="post" action="<?= Html::e(AccountPages::SIGN_IN) ?>"><input type="hidden" name="<?= Html::e(SignIn::TO) ?>" value="<?= Html::e($view->leadsTo) ?>"><button class="btn primary" type="submit">Continue on GitHub</button></form>
    </div>
</section>
<div class="wrap ps-narrow">
    <h2>What this website keeps</h2>
    <ul class="ps-points">
        <li>Your GitHub login and its number, and the day your GitHub account was made.</li>
        <li>The days of your first and latest sign-in.</li>
        <li>A cookie that keeps you signed in for 30 days. It leads nowhere but here.</li>
        <li>A preset you prepare, for a day, and the presets you send, until you delete them or your account.</li>
        <li>What was decided about your presets, and why, for two years. If your account is deleted, that names nobody.</li>
        <li>If your account is blocked, its GitHub number and the reason, for as long as the block lasts, even after the account is deleted.</li>
        <li>What you rate and which presets you took, until you take a rating back or delete your account. If your ratings are found to be made to raise or lower a score, your GitHub number stays for as long as they do not count.</li>
        <li>A scrambled form of your internet address, to hold back abuse. It is kept for the day and cannot be read back once that is over.</li>
    </ul>
    <p>It asks GitHub who you are, once, and then ends that access. It keeps no name, email address, or picture, and it never sees your password.</p>
    <p>Your account page shows everything that is kept, hands you a copy, and deletes it. The <a href="<?= Html::e($view->privacy) ?>">privacy page</a> says why each thing is kept and for how long.</p>
</div>
