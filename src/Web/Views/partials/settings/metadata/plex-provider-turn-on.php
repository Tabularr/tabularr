<?php
declare(strict_types=1);

use App\Core\Utils\SettingsPath;
use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Help\HelpSubject;
use App\Web\PlexProvider\PlexProviderNeeds;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\ExperimentalNotice;
use App\Web\Presenters\LearnMore;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * The dialog that asks before the Tabularr Metadata Provider is turned on, kept in a template that
 * `app/settings-plex-provider` copies into the section's dialog when the switch is turned on.
 *
 * It says what can go wrong and what the provider needs, in the order a person sets it up, and a
 * need this install does not meet yet is said after its sentence. Turn On sends the switch, and
 * Cancel turns it off again. The wording follows the guide's "Before you start" and the TheTVDB and
 * TMDB guide.
 *
 * @var list<string> $plexProviderMissing The needs {@see PlexProviderNeeds} found missing.
 */
/** @var list<string> $plexProviderMissing */
$plexProviderMissing = $plexProviderMissing ?? [];
$noPermission = in_array(PlexProviderNeeds::PERMISSION, $plexProviderMissing, true);
$noKey = in_array(PlexProviderNeeds::THETVDB_KEY, $plexProviderMissing, true);
?>
<template id="plex-provider-turn-on">
    <div class="modal-header">
        <div class="modal-header__main">
            <?= ModalChrome::titleHtml('Turn On Tabularr Metadata Provider' . ExperimentalNotice::badge(), 'fa-solid fa-server', id: 'plex-provider-title') ?>
        </div>
        <?= ModalChrome::help(HelpDialog::TurnOnTabularrMetadataProvider, $helpTopics ?? null) ?>
        <?= ModalChrome::close(attributes: ['data-action' => 'plex-provider.close']) ?>
    </div>
    <div class="modal-body">
        <p class="modal-description">Plex can ask Tabularr for what Tabularr shows of your TV shows and movies. Plex's custom metadata providers are still new, so a future version of Plex may change how they behave.</p>
        <?= Callout::html(
            OptionName::html('Plex Series') . ', or ' . OptionName::html('Plex Movie') . ' for a library of movies, must stay the primary provider of the agent, which is how ' . OptionName::html('Add to Plex') . " sets it up. Never make Tabularr the primary provider. If you do, Plex matches every item in the library again using Tabularr's IDs, and your chosen posters and the original IMDb, TMDB, and TVDB IDs are gone until you switch the library back.",
            CalloutTone::Warning,
            Icon::StatusWarning,
            small: true,
        ) ?>
        <h3 class="modal-form-section">Requirements</h3>
        <ul class="modal-points">
            <li>Plex Media Server 1.43.0 or newer.</li>
            <li>A Plex connection in Tabularr with the <?= OptionName::html('Allow Changing Library Agents') ?> permission turned on.<?= $noPermission ? ' No Plex connection here has it turned on yet.' : '' ?></li>
            <li>Plex has to reach Tabularr at the address that <?= OptionName::html('Address for Plex') ?> saves. That is not the address of this page when Plex runs in a container or on another computer.</li>
        </ul>
        <h3 class="modal-form-section">TVDB's Episode Titles and Summaries</h3>
        <p class="modal-description">TVDB lets its text be passed on only under your own key. Without it, Tabularr sends Plex everything else it shows, and Plex keeps the text that <?= OptionName::html('Plex Series') ?> has. TVDB's text needs two things:</p>
        <ol class="modal-steps">
            <li>A TVDB connection that uses your own free API key, which is under <span class="option-name"><?= ViewEscape::escape(SettingsPath::of('Dashboard', 'API Keys')) ?></span> on thetvdb.com.<?= $noKey ? ' No TVDB connection here has a key of your own yet.' : '' ?></li>
            <li>One finished run of <?= OptionName::html('Get Latest from TVDB') ?>.</li>
        </ol>
        <p class="modal-description">The key has to be a v4 API key. The subscriber PIN that comes with a paid TVDB subscription gives a legacy API key instead. <?= LearnMore::html(HelpSubject::PlexProviderNeeds->topic(), $helpTopics ?? null) ?></p>
    </div>
    <div class="modal-footer">
        <button class="btn btn--ghost" type="button" data-action="plex-provider.close">Cancel</button>
        <button class="btn btn--primary" type="button" data-action="plex-provider.turn-on">Turn On</button>
    </div>
</template>
