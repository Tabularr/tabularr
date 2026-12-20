<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\OptionLines;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\SettingsDropdown;
use App\Web\Presenters\ViewEscape;

/**
 * Authentication section of the Security settings page: the method and the account.
 * `app/settings-security` hides the three credential rows while the method is None and
 * shows the warning under the method while it holds. All variables and closures below
 * are inherited from the page.
 *
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 * @var array<string, mixed> $methodComboConfig
 * @var int $jsonFlags
 * @var bool $authEnabled
 * @var bool $hasCredential
 * @var string $username
 * @var int $passwordMin
 * @var int $passwordMax
 */
?>
<section class="settings-section" id="authentication">
    <?= $sectionHead('authentication') ?>
    <div class="card">

        <div class="settings-row" data-setting-key="security_authentication_method">
            <div class="settings-row-key">
                <strong>Authentication</strong>
                <span class="settings-row-desc">Visitors sign in this way, with the username and password below. <span class="option-name">None (Disabled)</span> asks nobody to sign in.</span>
                <div class="settings-row-extra">
                    <?= Callout::open(CalloutTone::Warning, Icon::StatusWarning, small: true, attributes: ['id' => 'security-disabled-note', 'hidden' => $authEnabled]) ?>
                        <span>
                            With <span class="option-name">None (Disabled)</span> chosen, anyone who can reach this address has full access to your
                            library and settings. To let local addresses in without a sign-in prompt,
                            choose <span class="option-name">Forms (Login Page)</span> or <span class="option-name">Basic (Browser Popup)</span> here
                            and set <?= OptionName::html('Authentication Required') ?> to
                            <span class="option-name">Disabled for Local Addresses</span> while
                            <?= OptionName::html('Network Access') ?> is <span class="option-name">Local Network Only</span>.
                        </span>
                    <?= Callout::close() ?>
                </div>
            </div>
            <div class="settings-row-value">
                <div id="authentication_method"
                     data-combo="<?= SettingsDropdown::attribute($methodComboConfig, 'security_authentication_method') ?>"></div>
            </div>
        </div>

        <?php if ($hasCredential && $authEnabled): ?>
        <div class="settings-row" data-setting-key="security.current_password" id="row-current-password">
            <div class="settings-row-key">
                <strong>Current Password</strong>
                <span class="settings-row-desc"><?= OptionLines::listHtml('Tabularr asks for it before you can:', [
                    'change the username or the password',
                    'turn sign-in off',
                    'let local addresses in without signing in',
                    'trust a new proxy while local addresses come in without signing in',
                ]) ?></span>
            </div>
            <div class="settings-row-value">
                <input type="password" class="control" id="security_current_password" name="current_password"
                       autocomplete="current-password">
            </div>
        </div>
        <?php endif; ?>

        <div class="settings-row" data-setting-key="security.username" id="row-username"<?= $authEnabled ? '' : ' hidden' ?>>
            <div class="settings-row-key">
                <strong>Username</strong>
                <span class="settings-row-desc">The account name typed to sign in. Changing it signs out every other browser.</span>
            </div>
            <div class="settings-row-value">
                <input type="text" class="control" id="security_username" name="username"
                       value="<?= ViewEscape::escape($username) ?>" autocomplete="username" autocapitalize="none"
                       autocorrect="off" spellcheck="false">
            </div>
        </div>

        <div class="settings-row" data-setting-key="security.password" id="row-password"<?= $authEnabled ? '' : ' hidden' ?>>
            <div class="settings-row-key">
                <strong>Password</strong>
                <?php if ($hasCredential): ?>
                    <span class="settings-row-desc">Leaving both password fields blank keeps the current password. Changing it signs out every other browser.</span>
                <?php endif; ?>
            </div>
            <div class="settings-row-value settings-row-value--stack">
                <input type="password" class="control" id="security_password" name="password"
                       autocomplete="new-password" aria-describedby="security-password-hint">
                <p class="field-help" id="security-password-hint"><?= (int) $passwordMin ?> to <?= (int) $passwordMax ?> characters, and an accented letter counts as two. A common password is refused.</p>
            </div>
        </div>

        <div class="settings-row" data-setting-key="security.password_confirmation" id="row-password-confirmation"<?= $authEnabled ? '' : ' hidden' ?>>
            <div class="settings-row-key">
                <strong>Password Confirmation</strong>
                <span class="settings-row-desc">Type the new password again, so a typing mistake is caught before it is saved.</span>
            </div>
            <div class="settings-row-value">
                <input type="password" class="control" id="security_password_confirmation"
                       name="password_confirmation" autocomplete="new-password">
            </div>
        </div>

    </div>
</section>
