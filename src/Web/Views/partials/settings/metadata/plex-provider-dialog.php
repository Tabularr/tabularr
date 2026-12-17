<?php
declare(strict_types=1);

use App\Core\Utils\SettingsPath;
use App\MediaServer\ProviderSetup\ProviderAddress;
use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Help\HelpSubject;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\ExperimentalNotice;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\LearnMore;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * The content of the Add to Plex dialog, GET /partials/settings/plex-provider/dialog.
 *
 * It either adds the provider through a connected Plex, or lists the steps a person takes to add it
 * in Plex by hand, which Add It Manually opens for a Plex that Tabularr cannot change or for a person
 * who would rather make each change. The names in the steps are Plex Web's own, read from Plex Media
 * Server 1.43.3. The texts set in semibold only the two agent names a person types into Plex, at the
 * step that types them, and every other name as plain text, because a dialog with a dozen semibold
 * names did not read. The footer follows the dialog action rules: Back alone at the far left while
 * the steps show, and Close at the right.
 *
 * @var list<array{value: string, label: string}> $servers
 * @var bool $steps Whether the steps show first.
 */
/** @var list<array{value: string, label: string}> $servers */
$servers = $servers ?? [];
$steps = (bool) ($steps ?? false) || $servers === [];
?>
<div class="modal-header">
    <div class="modal-header__main">
        <?= ModalChrome::titleHtml('Add to Plex' . ExperimentalNotice::badge(), 'fa-solid fa-server', id: 'plex-provider-title') ?>
    </div>
    <?= ModalChrome::help(HelpDialog::AddToPlex, $helpTopics ?? null) ?>
    <?= ModalChrome::close(attributes: ['data-action' => 'plex-provider.close']) ?>
</div>
<div class="modal-body" data-plex-provider-steps="<?= $steps ? '1' : '0' ?>">
    <p class="modal-description">Tabularr becomes the second source behind Plex Series for TV shows and behind Plex Movie for movies, which keep everything they have.</p>
    <div data-plex-provider-view="app"<?= $steps ? ' hidden' : '' ?>>
        <?php if ($servers !== []): ?>
            <div class="field"<?= count($servers) === 1 ? ' hidden' : '' ?>>
                <label for="plex-provider-server-input">Plex Server</label>
                <div id="plex-provider-server" data-combo="<?= ViewEscape::jsonAttribute(['name' => 'connection', 'value' => $servers[0]['value'], 'options' => $servers]) ?>"></div>
            </div>
            <p class="field-help">Tabularr adds itself to Plex as two providers, <?= ViewEscape::escape(ProviderAddress::SHOWS_TITLE) ?> for TV shows and <?= ViewEscape::escape(ProviderAddress::MOVIES_TITLE) ?> for movies, because Plex keeps the two kinds apart. For each kind of library you check, it adds an agent of the same name, with Plex Series or Plex Movie as its primary provider and the provider of that kind behind it.</p>
            <div class="field" id="plex-provider-libraries" hx-get="/partials/settings/plex-provider/libraries" hx-include="#plex-provider-server input"
                 hx-trigger="load, change from:#plex-provider-server" hx-target="this" hx-swap="innerHTML">
                <?= EmptyState::loading('Reading the libraries…') ?>
            </div>
            <?= Callout::html('The checked libraries change to the agent Tabularr Metadata Provider (TV Shows) or Tabularr Metadata Provider (Movies). Plex shows the text from Tabularr for each title once it next refreshes that title\'s metadata. Watched marks, ratings, locked fields, posters, and collections stay, because Plex Series or Plex Movie stays the primary provider. Run Save Watch History before you change an agent, so that the marks can be put back.', CalloutTone::Warning, Icon::StatusWarning, small: true) ?>
        <?php endif; ?>
    </div>
    <div data-plex-provider-view="steps"<?= $steps ? '' : ' hidden' ?>>
        <ol class="modal-steps">
            <li>Copy the address. <button class="btn btn--sm" type="button" data-action="plex-provider.copy">Copy Address</button></li>
            <li>In Plex, open <?= ViewEscape::escape(SettingsPath::of('Settings', 'Metadata Agents')) ?>, choose Add Provider, and paste the address into URL. Plex Media Server 1.43.0 and newer has this page. For libraries of movies, add a second provider the same way, with <code><?= ViewEscape::escape(ProviderAddress::MOVIES_PATH) ?></code> typed after the address.</li>
            <li>On the same page, choose Add Agent, type <?= OptionName::html(ProviderAddress::SHOWS_TITLE) ?> into Title, choose Plex Series as its Primary metadata provider, and add the provider <?= ViewEscape::escape(ProviderAddress::SHOWS_TITLE) ?> under Additional Providers. For libraries of movies, add a second agent named <?= OptionName::html(ProviderAddress::MOVIES_TITLE) ?> the same way, with Plex Movie as its primary provider and the provider <?= ViewEscape::escape(ProviderAddress::MOVIES_TITLE) ?> under Additional Providers.</li>
            <li>In the menu of a library, choose Manage Library and then Edit Library, open Advanced, set Agent to <?= ViewEscape::escape(ProviderAddress::SHOWS_TITLE) ?>, or to <?= ViewEscape::escape(ProviderAddress::MOVIES_TITLE) ?> for a library of movies, and save the library.</li>
            <li>In the same menu, choose Manage Library and then Refresh All Metadata. Plex asks a provider only when it refreshes an item, and a scan only finds new files, so a scan alone changes nothing.</li>
        </ol>
        <p class="modal-description">When Tabularr's address changes, which Replace Address does, Plex has to be given the new one. In Plex, add the provider with the new address on the Metadata Agents page, then edit the agent <?= ViewEscape::escape(ProviderAddress::SHOWS_TITLE) ?>, add the new provider, and remove the provider with the old address. The agent <?= ViewEscape::escape(ProviderAddress::MOVIES_TITLE) ?> gets the new provider of movies the same way. Add to Plex does all of it in one step.</p>
        <?= Callout::html('Keep Plex Series, or Plex Movie for a library of movies, as the primary provider of the agent. Never make Tabularr the primary provider. If you do, Plex matches every item in the library again using Tabularr\'s IDs, and your chosen posters and the original IMDb, TMDB, and TVDB IDs are gone until you switch the library back. ' . LearnMore::html(HelpSubject::PlexAgents->topic(), $helpTopics ?? null), CalloutTone::Warning, Icon::StatusWarning, small: true) ?>
    </div>
    <?= InlineStatus::html('', attributes: ['data-plex-provider-dialog-status' => true, 'role' => 'status']) ?>
</div>
<div class="modal-footer modal-footer--split">
    <?php if ($servers !== []): ?>
        <button class="btn btn--ghost" type="button" data-action="plex-provider.toggle-steps" data-plex-provider-view="steps"<?= $steps ? '' : ' hidden' ?>><?= Icon::Back->html() ?> Back</button>
    <?php endif; ?>
    <div class="modal-footer__actions">
        <button class="btn btn--ghost" type="button" data-action="plex-provider.close">Close</button>
        <?php if ($servers !== []): ?>
            <button class="btn btn--ghost" type="button" data-action="plex-provider.toggle-steps" data-plex-provider-view="app"<?= $steps ? ' hidden' : '' ?>>Add It Manually</button>
            <button class="btn btn--primary" type="button" data-action="plex-provider.add" data-plex-provider-view="app"<?= $steps ? ' hidden' : '' ?> disabled>Add to Plex</button>
        <?php endif; ?>
    </div>
</div>
