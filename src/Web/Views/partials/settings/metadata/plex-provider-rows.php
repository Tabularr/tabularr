<?php
declare(strict_types=1);

use App\MediaServer\ProviderSetup\ProviderAddress;
use App\Web\Config\Icon;
use App\Web\PlexProvider\PlexProviderNeeds;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\OptionLines;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ToggleSwitch;
use App\Web\Presenters\ViewEscape;

/**
 * The rows of the Custom Metadata Provider for Plex section, the answer of its switch too.
 *
 * The rows follow the steps a person takes: the switch, Tabularr's address as Plex reaches it, the
 * provider's address that makes, Add to Plex, and what Plex asked since. Each fact stands beside its
 * label. The secret part of the address comes from POST /settings/connections/plex-provider/reveal.
 *
 * The rows are inside the Metadata page form. Address for Plex is the setting
 * `plex_provider.host`, which waits for the page's Save button, and an empty one means the address
 * the page was opened at, which the script writes into the field as its placeholder. The switch acts
 * at once, because the rows below it only exist while it is on, so its row sends its own request,
 * carries only its own field, and is left out of the page's unsaved changes. The buttons act at once
 * too, and their texts say so. The descriptions set only Allow Changing Library Agents in semibold,
 * the permission a person goes to find on the Connections page, and every other name as plain text,
 * because a paragraph with a dozen semibold names did not read.
 *
 * @var bool $plexProviderOn
 * @var string $plexProviderHost The saved `plex_provider.host`, '' when none is saved.
 * @var list<string> $plexProviderMissing The needs {@see PlexProviderNeeds} found missing.
 */
$on = (bool) ($plexProviderOn ?? false);
/** @var list<string> $plexProviderMissing */
$plexProviderMissing = $plexProviderMissing ?? [];
$noPermission = in_array(PlexProviderNeeds::PERMISSION, $plexProviderMissing, true);

// The switch's answer draws these rows on their own, outside the page that defines the marker.
require __DIR__ . '/../_advanced.php';
/** @var callable(string ...): string $adv */
$host = (string) ($plexProviderHost ?? '');
?>
<div class="settings-row" data-setting-key="plex_provider.enabled" data-setting-section="plex-provider" data-settings-form-exclude
     hx-post="/settings/connections/plex-provider/switch" hx-target="#plex-provider-rows" hx-swap="innerHTML" hx-trigger="change" hx-params="enabled">
    <div class="settings-row-key">
        <strong id="setting-title-enabled">Tabularr Metadata Provider</strong>
        <span class="settings-row-desc"><?= OptionLines::listHtml('Tabularr opens an address that Plex can ask for what Tabularr shows of shows, seasons, episodes, and movies, such as:', [
            'titles, summaries, taglines, and genres',
            'an episode\'s directors and writers',
            'an episode\'s still image from TMDB',
        ]) ?><span class="option-lines__after">TVDB's text goes to Plex only when it was read with your own key. Anyone who has the address can read it without signing in, so its last part is kept secret, and reading it changes nothing. This switch acts at once, without the Save button.<?= $on ? '' : ' Turn it on to get the address.' ?></span></span>
    </div>
    <div class="settings-row-value settings-row-value--stack">
        <?= ToggleSwitch::setting('enabled', $on, ['aria-label' => 'Tabularr Metadata Provider']) ?>
        <?= InlineStatus::html('', attributes: ['data-plex-provider-status' => true, 'role' => 'status']) ?>
    </div>
</div>
<?php if ($on): ?>
    <div class="settings-row"<?= $adv('plex_provider.host') ?> data-setting-key="plex_provider.host" data-setting-section="plex-provider">
        <div class="settings-row-key">
            <strong>Address for Plex</strong>
            <span class="settings-row-desc">The address of Tabularr that Plex connects to, with <code>http://</code> or <code>https://</code> and the port, such as <code>http://192.168.1.10:7676</code>. When it is empty, Plex is given the address this page is open at, which the empty field shows. If Plex runs elsewhere, such as in a container, enter the address Plex reaches Tabularr at. The address below and Add to Plex use the saved address, so save a change before you copy the address or add it to Plex.</span>
        </div>
        <div class="settings-row-value">
            <input class="control control--mono settings-input-path" type="text" inputmode="url" id="plex-provider-base" name="plex_provider.host" spellcheck="false" autocomplete="off"
                   aria-label="Address for Plex" data-saved-host="<?= ViewEscape::escape($host) ?>" value="<?= ViewEscape::escape($host) ?>">
        </div>
    </div>
    <div class="settings-row" data-setting-key="plex_provider.address" data-setting-section="plex-provider">
        <div class="settings-row-key">
            <strong>Address</strong>
            <span class="settings-row-desc">This is the address Tabularr saved for Plex, with its secret part. Anyone who has all of it can read what it answers. Replace Address makes a new secret part at once, and the old one stops answering.</span>
        </div>
        <div class="settings-row-value settings-row-value--stack">
            <div class="control-join has-end">
                <code class="control control--mono control--static" id="plex-provider-address" data-secret-part="/plex-provider/••••••••"></code>
                <button type="button" class="btn btn--icon control-join__end" data-action="plex-provider.reveal"
                        data-tooltip="Show address" aria-pressed="false" aria-label="Show address">
                    <i class="<?= Icon::RevealHidden->classes() ?>" aria-hidden="true"></i>
                </button>
                <button type="button" class="btn btn--icon control-join__end" data-action="plex-provider.copy"
                        data-tooltip="Copy address" aria-label="Copy address">
                    <i class="<?= Icon::CopyAction->classes() ?>" aria-hidden="true"></i>
                </button>
            </div>
            <button data-setting-key="plex_provider.replace" data-setting-section="plex-provider" type="button" class="btn btn--sm" data-action="plex-provider.replace">Replace Address</button>
        </div>
    </div>
    <div class="settings-row" data-setting-key="plex_provider.libraries" data-setting-section="plex-provider">
        <div class="settings-row-key">
            <strong>Plex Libraries</strong>
            <span class="settings-row-desc">Add to Plex adds the address to a Plex connection at once and switches the libraries you check to the agent <?= ViewEscape::escape(ProviderAddress::SHOWS_TITLE) ?> or <?= ViewEscape::escape(ProviderAddress::MOVIES_TITLE) ?>, which keeps Plex Series, or Plex Movie for a library of movies, as its primary provider. The connection needs <?= OptionName::html('Allow Changing Library Agents') ?>.<?= $noPermission ? ' No Plex connection here has it turned on yet.' : '' ?></span>
        </div>
        <div class="settings-row-value">
            <button data-setting-key="plex_provider.add" data-setting-section="plex-provider" type="button" class="btn btn--primary" data-action="plex-provider.open">
                <i class="<?= Icon::AddItem->classes() ?>" aria-hidden="true"></i> Add to Plex
            </button>
        </div>
    </div>
    <div id="plex-provider-status" class="connections-provider-status" data-live-morph hx-get="/partials/settings/plex-provider/status" hx-trigger="load, refresh" hx-target="this" hx-swap="innerHTML"></div>
    <div class="settings-row settings-row--block plex-provider-requests" id="plex-provider-requests" data-setting-key="plex_provider.requests" data-setting-section="plex-provider" data-settings-form-exclude hidden>
        <div class="settings-row-key">
            <strong>Recent Requests</strong>
            <span class="settings-row-desc">What each Plex server asked Tabularr in the last seven days, newest first, and what Tabularr answered or why it answered nothing. The Name or ID column shows the name Plex asked for, or the ID it asked by when it gave no name, and the Item in Tabularr column names a show or an episode by its title in Tabularr. No address or token is kept.</span>
        </div>
        <div class="settings-row-value settings-row-value--stack" id="plex-provider-requests-list" hx-get="/partials/settings/plex-provider/requests" hx-trigger="load" hx-target="this" hx-swap="innerHTML"></div>
    </div>
<?php endif; ?>
