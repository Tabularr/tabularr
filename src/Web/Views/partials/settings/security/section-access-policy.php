<?php
declare(strict_types=1);

use App\Core\Utils\SettingsPath;
use App\Web\Config\Icon;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;
use App\Web\Security\NetworkAccess;

/**
 * Access Policy section of the Security settings page: which networks reach the app and
 * which requests have to sign in. It stays visible whatever the method, because the warning
 * under Authentication points here. All variables and closures below are inherited from the
 * page.
 *
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 * @var array<string, mixed> $networkAccessComboConfig
 * @var array<string, mixed>|null $listenScopeComboConfig Null outside a Desktop install.
 * @var array<string, mixed> $requirementComboConfig
 * @var int $jsonFlags
 * @var bool $showLocalAddressWarning
 * @var bool $showLocalExemptionOff
 * @var bool $showRemoteAccessHint
 * @var string $visitorRelay
 * @var bool $plainHttpPage
 * @var NetworkAccess $networkAccess
 * @var string $allowedHostNames
 * @var list<string> $refusedHostNames
 * @var int $olderRefusedNames
 */
?>
<section class="settings-section" id="security-access-policy">
    <?= $sectionHead('security-access-policy') ?>
    <div class="card">

        <?php if ($listenScopeComboConfig !== null): ?>
        <div class="settings-row" data-setting-key="server.listen">
            <div class="settings-row-key">
                <strong>Reachable From</strong>
                <span class="settings-row-desc">Other devices connect only under <span class="option-name">Any Device on the Network</span>, which needs every visitor from the network to sign in. A change takes effect when Tabularr restarts.</span>
            </div>
            <div class="settings-row-value">
                <div id="listen_scope"
                     data-combo="<?= ViewEscape::jsonAttribute($listenScopeComboConfig) ?>"></div>
            </div>
        </div>
        <?php endif; ?>

        <div class="settings-row" data-setting-key="security_network_access">
            <div class="settings-row-key">
                <strong>Network Access</strong>
                <span class="settings-row-desc">Requests from outside the local network are refused unless this is <span class="option-name">Anywhere</span>. <span class="option-name">Anywhere</span> takes effect only while a password is set.</span>
                <?php if ($visitorRelay !== ''): ?>
                    <div class="settings-row-extra">
                        <?= Callout::open(CalloutTone::Warning, Icon::StatusWarning, small: true, attributes: ['id' => 'security-relayed-visitors']) ?>
                            <span>
                                A password is what protects Tabularr here. <?= ViewEscape::escape($visitorRelay) ?> gives every visitor
                                the same address, so Tabularr cannot tell them apart: each one counts as local
                                for <?= OptionName::html('Network Access') ?>, and <span class="option-name">Disabled for Local Addresses</span>
                                still asks them for the password.
                            </span>
                        <?= Callout::close() ?>
                    </div>
                <?php endif; ?>
            </div>
            <div class="settings-row-value settings-row-value--stack">
                <div id="network_access"
                     data-combo="<?= ViewEscape::jsonAttribute($networkAccessComboConfig) ?>"></div>
                <p class="field-help" id="network-access-hint"<?= $showRemoteAccessHint ? '' : ' hidden' ?>>Remote access starts once a password is set.</p>
                <?php if ($plainHttpPage): ?>
                    <p class="field-help" id="security-plain-http-note"
                       data-stored-access="<?= ViewEscape::escape($networkAccess->value) ?>" hidden>Saving <span class="option-name">Anywhere</span> asks you to confirm once, because this page is served over plain HTTP and passwords from other networks would travel unencrypted.</p>
                <?php endif; ?>
            </div>
        </div>

        <div class="settings-row" data-setting-key="security_authentication_required">
            <div class="settings-row-key">
                <strong>Authentication Required</strong>
                <span class="settings-row-desc">The requests chosen here have to sign in. Disabled for Local Addresses trusts the client address, so it is only as safe as the <?= OptionName::html('Trusted Proxies') ?> setting below. This choice takes effect only while <?= OptionName::html('Network Access') ?> is Local Network Only, and it never applies to a visitor whose request reaches Tabularr through a relay that runs on this computer.</span>
                <div class="settings-row-extra">
                    <?= Callout::open(CalloutTone::Info, Icon::StatusInfo, small: true, attributes: ['id' => 'security-local-exemption-off', 'hidden' => !$showLocalExemptionOff]) ?>
                        <span>
                            Every visitor signs in, the local network too, because <?= OptionName::html('Network Access') ?>
                            is <span class="option-name">Anywhere</span>.
                        </span>
                    <?= Callout::close() ?>
                    <?= Callout::open(CalloutTone::Warning, Icon::StatusWarning, small: true, attributes: ['id' => 'security-local-address-warning', 'hidden' => !$showLocalAddressWarning]) ?>
                        <span>
                            A local-address exemption relies on the client IP. If a reverse proxy sits
                            in front of Tabularr, add it to <?= OptionName::html('Trusted Proxies') ?> under <?= OptionName::html('Network and Certificates') ?>, or keep <?= OptionName::html('Authentication Required') ?> set to <span class="option-name">Enabled</span>.
                        </span>
                    <?= Callout::close() ?>
                </div>
            </div>
            <div class="settings-row-value">
                <div id="authentication_required"
                     data-combo="<?= ViewEscape::jsonAttribute($requirementComboConfig) ?>"></div>
            </div>
        </div>

        <div class="settings-row" id="row-allowed-host-names" data-setting-key="security_allowed_host_names">
            <div class="settings-row-key">
                <strong>Allowed Host Names</strong>
                <span class="settings-row-desc">Tabularr accepts requests sent to these names, in addition to its IP addresses, this computer's own names, and the host name of <?= OptionName::html('Tabularr Address') ?> on the <?= OptionName::html(SettingsPath::General->value) ?> page. It refuses every other name. A name that you open Tabularr by while signed in is added here, and several names are separated with commas.</span>
                <?php if ($refusedHostNames !== []): ?>
                    <div class="settings-row-extra" data-settings-form-exclude>
                        <?= Callout::open(CalloutTone::Warning, Icon::StatusWarning, small: true, attributes: ['id' => 'security-refused-host-names']) ?>
                            <span>
                                Tabularr refused visits under these names. Add a name you open Tabularr by.
                                <?php foreach ($refusedHostNames as $refusedName): ?>
                                    <span class="settings-row-actions">
                                        <code><?= ViewEscape::escape($refusedName) ?></code>
                                        <button type="button" class="btn btn--xs"
                                                hx-post="/settings/security/host-names/allow"
                                                hx-vals="<?= ViewEscape::jsonAttribute(['name' => $refusedName]) ?>"
                                                hx-params="name" hx-swap="none">Add</button>
                                        <button type="button" class="btn btn--xs btn--ghost"
                                                hx-post="/settings/security/host-names/dismiss"
                                                hx-vals="<?= ViewEscape::jsonAttribute(['name' => $refusedName]) ?>"
                                                hx-params="name" hx-swap="none">Dismiss</button>
                                    </span>
                                <?php endforeach; ?>
                                <?php if ($olderRefusedNames > 0): ?>
                                    <span class="settings-row-actions"><?= ViewEscape::escape(sprintf(
                                        $olderRefusedNames === 1
                                            ? 'It also refused %d older name, which this list no longer shows.'
                                            : 'It also refused %d older names, which this list no longer shows.',
                                        $olderRefusedNames,
                                    )) ?></span>
                                <?php endif; ?>
                            </span>
                        <?= Callout::close() ?>
                    </div>
                <?php endif; ?>
            </div>
            <div class="settings-row-value">
                <input type="text" id="allowed_host_names" name="allowed_host_names"
                       class="control control--mono settings-input-path"
                       value="<?= ViewEscape::escape($allowedHostNames) ?>"
                       autocomplete="off" spellcheck="false">
            </div>
        </div>

    </div>
</section>
