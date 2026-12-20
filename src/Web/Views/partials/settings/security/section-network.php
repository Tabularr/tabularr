<?php
declare(strict_types=1);
use App\Web\Presenters\SettingsDropdown;
use App\Web\Presenters\ViewEscape;

/**
 * Network and Certificates section of the Security settings page: the trusted proxies, the
 * allowed networks, the origins allowed to call the API and the outbound certificate check.
 * The whole section is advanced and marked by hand, because its fields are not registry keys
 * the `$adv()` helper could name.
 * It hides with CSS only, so every field stays in the form and keeps posting. All variables
 * and closures below are inherited from the page.
 *
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 * @var string $trustedProxies
 * @var string $trustedProxyPreset
 * @var string $allowedNetworks
 * @var string $apiAllowedOrigins
 * @var string $serverNetworkPreset Comma-separated, or '' when every server network is local.
 * @var string $tailscalePreset
 * @var array<string, mixed> $certificateComboConfig
 * @var int $jsonFlags
 */
?>
<section class="settings-section" id="network" data-advanced>
    <?= $sectionHead('network') ?>
    <div class="card">

        <div class="settings-row" id="row-trusted-proxies" data-setting-key="security_trusted_proxies">
            <div class="settings-row-key">
                <strong>Trusted Proxies</strong>
                <span class="settings-row-desc">Tabularr trusts what a proxy at an address or CIDR block listed here reports about a visitor: their address, the host name they used, and whether they came over HTTPS. Blank is right unless a reverse proxy sits in front of Tabularr.</span>
                <div class="settings-row-extra">
                    <button type="button" class="btn btn--sm" id="trusted-proxies-preset"
                            data-trusted-proxies-preset="<?= ViewEscape::escape($trustedProxyPreset) ?>">
                        <i class="fa-solid fa-network-wired" aria-hidden="true"></i>
                        Use Private Networks
                    </button>
                </div>
            </div>
            <div class="settings-row-value">
                <input type="text" id="trusted_proxies" name="trusted_proxies"
                       class="control control--mono settings-input-path"
                       value="<?= ViewEscape::escape($trustedProxies) ?>"
                       autocomplete="off" spellcheck="false">
            </div>
        </div>

        <div class="settings-row" id="row-allowed-networks" data-setting-key="security_allowed_networks">
            <div class="settings-row-key">
                <strong>Allowed Networks</strong>
                <span class="settings-row-desc">Under <span class="option-name">Local Network Only</span>, clients in these address blocks can reach Tabularr, and they still sign in when a password is set. Blank allows only the private address ranges.</span>
                <div class="settings-row-extra">
                    <button type="button" class="btn btn--sm" id="allowed-networks-server"
                            data-allowed-networks-preset="<?= ViewEscape::escape($serverNetworkPreset) ?>"<?= $serverNetworkPreset === '' ? ' disabled' : '' ?>>
                        <i class="fa-solid fa-server" aria-hidden="true"></i>
                        Add Server Networks
                    </button>
                    <button type="button" class="btn btn--sm" id="allowed-networks-tailscale"
                            data-allowed-networks-preset="<?= ViewEscape::escape($tailscalePreset) ?>">
                        <i class="fa-solid fa-network-wired" aria-hidden="true"></i>
                        Add Tailscale
                    </button>
                    <?php if ($serverNetworkPreset === ''): ?>
                        <p class="field-help">Every network on this server counts as local already.</p>
                    <?php endif; ?>
                </div>
            </div>
            <div class="settings-row-value">
                <input type="text" id="allowed_networks" name="allowed_networks"
                       class="control control--mono settings-input-path"
                       value="<?= ViewEscape::escape($allowedNetworks) ?>"
                       autocomplete="off" spellcheck="false">
            </div>
        </div>

        <div class="settings-row" id="row-api-allowed-origins" data-setting-key="security_api_allowed_origins">
            <div class="settings-row-key">
                <strong>Allowed Origins</strong>
                <span class="settings-row-desc">Web pages from these origins can call the API from a browser, each with an API token. Write each origin with its scheme and host, such as https://tools.example.com, and separate several with commas. Blank allows none.</span>
            </div>
            <div class="settings-row-value">
                <input type="text" id="api_allowed_origins" name="api_allowed_origins"
                       class="control control--mono settings-input-path"
                       value="<?= ViewEscape::escape($apiAllowedOrigins) ?>"
                       autocomplete="off" spellcheck="false">
            </div>
        </div>

        <div class="settings-row" data-setting-key="security_certificate_validation">
            <div class="settings-row-key">
                <strong>Certificate Validation</strong>
                <span class="settings-row-desc">HTTPS calls to an address you enter, such as a connection or a notification target, check certificates this strictly, and TMDB, TVDB, plex.tv, Discord, and ntfy.sh are always checked. Disabled for Local Addresses skips the check for a private IP address, and never for a host name.</span>
            </div>
            <div class="settings-row-value">
                <div id="certificate_validation"
                     data-combo="<?= SettingsDropdown::attribute($certificateComboConfig, 'security_certificate_validation') ?>"></div>
            </div>
        </div>

    </div>
</section>
