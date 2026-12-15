<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;
use App\Web\Security\CurrentPasswordCheck;
use App\Web\Setup\SetupSecurityStep;
use App\Web\Setup\SetupStep;

/**
 * Step 3, Security: Sign-In and Who Can Connect, posted to the Security page's save, so every
 * refusal that page makes holds here. A Who Can Connect card and a typed password set the
 * stored keys they stand for through `data-setup-sets`, and the save keeps every other key. The
 * username posts only when it changed.
 *
 * @var SetupStep $step
 * @var array{
 *     username: string,
 *     signInOn: bool,
 *     signInSaved: bool,
 *     asksCurrentPassword: bool,
 *     accountDesc: string,
 *     signInSets: array<string, string>,
 *     hidden: list<string>,
 *     choices: list<array{value: string, label: string, desc: string, iconHtml: string, checked: bool, sets: array<string, string>}>,
 *     desktop: bool,
 *     missingChoice: string,
 *     relay: string,
 *     plainHttpWarning: bool
 * } $security
 */
$accountDesc = $security['accountDesc'];
$reachDesc = $security['desktop']
    ? 'Sets Reachable From and Network Access on the Security page. A move to or from This Computer Only takes effect when Tabularr restarts.'
    : 'Sets Network Access on the Security page.';
$signInSets = $security['signInSets'] === [] ? '' : ' data-setup-sets="' . ViewEscape::jsonAttribute($security['signInSets']) . '"';
?>
<form class="setup-stack" data-setup-form data-save-url="/settings/security/save" autocomplete="off"<?= $security['plainHttpWarning'] ? ' data-setup-plain-http' : '' ?> method="post">
    <div class="setup-step-head">
        <div class="setup-step-head__text">
            <span class="setup-step-head__count"><?= ViewEscape::escape($step->countLine()) ?></span>
            <h2><?= ViewEscape::escape($step->question()) ?></h2>
            <p><?= $step->stepLeadHtml() ?></p>
        </div>
    </div>
    <?php foreach ($security['hidden'] as $field): ?>
        <input type="hidden" name="<?= ViewEscape::escape($field) ?>" value="" disabled>
    <?php endforeach; ?>

    <section class="setup-section">
        <h3 class="setup-section__title">Sign-In</h3>
        <p class="setup-section__desc"><?= ViewEscape::escape($accountDesc) ?></p>
        <div class="setup-fields">
            <div class="field">
                <label for="setup-username">Username</label>
                <input type="text" class="control" id="setup-username" name="username" value="<?= ViewEscape::escape($security['username']) ?>" autocomplete="username" data-setup-when-changed>
            </div>
            <?php if ($security['asksCurrentPassword']): ?>
                <div class="field">
                    <label for="setup-current-password">Current Password</label>
                    <p class="field-help">Needed to change the password or the username.</p>
                    <input type="password" class="control" id="setup-current-password" name="<?= ViewEscape::escape(CurrentPasswordCheck::FIELD) ?>" autocomplete="current-password">
                </div>
            <?php endif; ?>
            <div class="field">
                <label for="setup-password"><?= $security['signInOn'] ? 'New Password' : 'Password' ?></label>
                <?php // A saved password never reaches the page, so the field says one is there.?>
                <input type="password" class="control" id="setup-password" name="password" autocomplete="new-password"<?= $security['signInSaved'] ? ' placeholder="' . ViewEscape::escape(SetupSecurityStep::SAVED_SIGN_IN_HINT) . '"' : '' ?><?= $signInSets ?>>
            </div>
            <div class="field">
                <label for="setup-password-confirmation">Password Confirmation</label>
                <input type="password" class="control" id="setup-password-confirmation" name="password_confirmation" autocomplete="new-password">
            </div>
        </div>
    </section>

    <section class="setup-section">
        <h3 class="setup-section__title" id="setup-who-can-connect">Who Can Connect</h3>
        <p class="setup-section__desc"><?= ViewEscape::escape($reachDesc) ?></p>
        <?php if ($security['relay'] !== ''): ?>
            <?= Callout::open(CalloutTone::Warning, Icon::StatusWarning, small: true) ?>
                <span>A password is what protects Tabularr here. <?= ViewEscape::escape($security['relay']) ?> gives every visitor the same address, so each one counts as on your local network, and <?= OptionName::html('Local Network Only') ?> without a password serves them all.</span>
            <?= Callout::close() ?>
        <?php endif; ?>
        <div class="setup-options" role="radiogroup" aria-labelledby="setup-who-can-connect">
            <?php foreach ($security['choices'] as $choice): ?>
                <label class="choice-card choice-card--with-desc choice-card--roomy">
                    <input type="radio" name="who_can_connect" value="<?= ViewEscape::escape($choice['value']) ?>"<?= $choice['checked'] ? ' checked' : '' ?> data-setup-sets="<?= ViewEscape::jsonAttribute($choice['sets']) ?>">
                    <span class="choice-card__body">
                        <span class="icon-tile icon-tile--sm" aria-hidden="true"><?= $choice['iconHtml'] ?></span>
                        <span class="setup-option__text">
                            <span class="choice-card__title"><?= ViewEscape::escape($choice['label']) ?></span>
                            <span class="choice-card__desc"><?= ViewEscape::escape($choice['desc']) ?></span>
                        </span>
                    </span>
                </label>
            <?php endforeach; ?>
        </div>
        <?php if ($security['missingChoice'] !== ''): ?>
            <p class="setup-section__desc setup-why"><?= Icon::StatusInfo->html() ?><span><?= ViewEscape::escape($security['missingChoice']) ?></span></p>
        <?php endif; ?>
    </section>

    <?php if ($security['plainHttpWarning']): ?>
        <section class="setup-section" data-setup-when="network_access=anywhere" hidden>
            <?= Callout::open(CalloutTone::Warning, Icon::StatusWarning) ?>
                <span>Tabularr answers over plain HTTP, so a password typed on a device outside your network crosses the internet unencrypted, and anyone on the way can read it. Put Tabularr behind HTTPS, Cloudflare Tunnel, or a VPN such as Tailscale first. Saving Anywhere here asks you to confirm once.</span>
            <?= Callout::close() ?>
        </section>
    <?php endif; ?>

    <?php include __DIR__ . '/later.php'; ?>
</form>
