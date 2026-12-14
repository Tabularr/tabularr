<?php
declare(strict_types=1);

use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\DetailsKept;
use App\Web\Config\Icon;
use App\Web\Config\SettingsDestination;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\DetailsKeptWords;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\Logo;
use App\Web\Presenters\NewPathNfoChoice;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ToggleSwitch;
use App\Web\Presenters\ViewEscape;
use App\Web\Setup\SetupConnections;
use App\Web\Setup\SetupStep;

/**
 * Step 1, Connections: the apps already connected and the apps that answered on this
 * computer, which `/setup/connections/discover` draws once the page is up, then the metadata
 * providers with Provider Language, which the step's commit or Save writes. A TMDB or TheTVDB
 * row also offers Details to Keep with the connection dialog's words, so the choice is made
 * before the first scan fetches every title.
 *
 * Add Connection and Edit open the Connections page's dialog over this page, so a save there
 * goes through the same checks, and the apps are drawn again after it.
 *
 * @var SetupStep $step
 * @var bool $firstRun
 * @var list<array{type: string, label: string, exists: bool, on: bool, needsOwnKey: bool, holdsKey: bool, keepsDetails: bool, detailsKept: DetailsKept, detailsDrop: string}> $providers
 * @var array{options: list<array{value: string, label: string, group: string}>, value: string} $languageChoice
 * @var array{required: array<string, string>, options: array<string, string>, readNfo: bool} $metadataChoices
 * @var array<string, array{label: string, returns_here: bool, needs_address: bool, site: string}> $connection_sign_ins
 * @var list<string> $connectedTypes The type of each connected app, which the comparison of the apps' settings shows first.
 * @var string $appsNeeded What the work of an app needs while no media manager or media server is connected, or ''
 */
$appsNeeded ??= '';
?>
<div class="setup-stack" data-setup-connections data-provider-types="<?= ViewEscape::escape(implode(' ', array_column($providers, 'type'))) ?>">
    <div class="setup-step-head">
        <div class="setup-step-head__text">
            <span class="setup-step-head__count"><?= ViewEscape::escape($step->countLine()) ?></span>
            <h2><?= ViewEscape::escape($step->question()) ?></h2>
            <p>Tabularr reads titles, folders, and artwork from the apps you already run. It looks for them on this computer.</p>
        </div>
    </div>
    <div id="setup-apps"
         hx-post="/setup/connections/discover"
         hx-target="this" hx-disinherit="hx-target" hx-trigger="load, setup-apps-refresh"
         hx-swap="innerHTML">
        <?= EmptyState::loading('Looking for Plex, Sonarr, Radarr, Lidarr, Bazarr, Jellyfin, and Emby on this computer…') ?>
    </div>
    <?php // The settings post only when changed, so a change made in Settings → Metadata or Settings → Libraries while the step is open stays. The provider switches post always, because a first run adds the providers they propose.?>
    <?php $detailsFields = array_map(static fn(array $provider): string => SetupConnections::DETAILS . '[' . $provider['type'] . ']', array_values(array_filter($providers, static fn(array $provider): bool => $provider['keepsDetails']))); ?>
    <form class="setup-section" data-setup-form data-setup-changed-only="<?= ViewEscape::escape(implode(' ', ['metadata.provider_language', 'metadata.required_series_providers', 'metadata.required_movie_providers', 'library.new_paths_read_nfo', ...$detailsFields])) ?>" data-save-url="/setup/connections/save"<?= $firstRun ? ' data-setup-commit-always' : '' ?>>
        <h3 class="setup-section__title">Metadata</h3>
        <div class="card">
            <?php foreach ($providers as $provider): ?>
                <div class="setup-row" id="setup-provider-<?= ViewEscape::escape($provider['type']) ?>">
                    <span class="setup-row__mark"><?= Logo::html(ConnectionTypes::find($provider['type'])->logo ?? '', class: 'setup-row__logo') ?></span>
                    <div class="setup-row__key">
                        <span class="setup-row__label"><?= ViewEscape::escape($provider['label']) ?></span>
                        <?php if ($provider['needsOwnKey'] && !$provider['exists']): ?>
                            <span class="setup-row__desc">Needs a key of your own, because this build of Tabularr carries none. Press the <?= OptionName::html('Add') ?> <?= ViewEscape::escape($provider['label']) ?> button in this row, and enter your key in the dialog that opens.</span>
                        <?php elseif ($provider['needsOwnKey'] && !$provider['holdsKey']): ?>
                            <span class="setup-row__desc">Needs a key of your own, because this build of Tabularr carries none. Enter it in the connection's settings on the <?= AppLink::html(SettingsDestination::Connections) ?> page.</span>
                        <?php else: ?>
                            <span class="setup-row__desc"><?= $appsNeeded === '' ? 'Looks up titles, summaries, and artwork by the IDs your apps hold.' : 'Looks up titles, summaries, and artwork by the name and year of each folder.' ?><?= $provider['needsOwnKey'] ? '' : ' Ready with the key this build carries, so there is nothing to set up.' ?></span>
                        <?php endif; ?>
                    </div>
                    <div class="setup-row__value">
                        <?php if ($provider['needsOwnKey'] && !$provider['exists']): ?>
                            <button type="button" class="btn btn--secondary btn--sm" data-action="setup.add-connection" data-type="<?= ViewEscape::escape($provider['type']) ?>"><?= Icon::AddItem->html() ?> Add <?= ViewEscape::escape($provider['label']) ?></button>
                        <?php else: ?>
                            <?= ToggleSwitch::html(
                                $provider['on'],
                                ['name' => 'provider[' . $provider['type'] . ']', 'value' => '1', 'aria-label' => $provider['label']],
                                hidden: ['name' => 'provider[' . $provider['type'] . ']', 'value' => '0'],
                            ) ?>
                        <?php endif; ?>
                    </div>
                </div>
                <?php if ($provider['keepsDetails'] && !($provider['needsOwnKey'] && !$provider['exists'])): ?>
                    <?php // Details to Keep, with the connection dialog's words, set on every connection of the
                    // provider. A provider with no connection that needs its own key offers it in its dialog.
                    $detailsId = 'setup-details-' . $provider['type']; ?>
                    <?php // What Detailed Adds sits in a line of its own under the description, so the
                    // control is centered against the name and the description only and stays where it
                    // is while the list opens and closes.?>
                    <div class="setup-row setup-row--sub setup-row--adds">
                        <span class="setup-row__mark" aria-hidden="true"></span>
                        <div class="setup-row__key">
                            <span class="setup-row__label" id="<?= ViewEscape::escape($detailsId) ?>-label"><?= ViewEscape::escape($provider['label'] . ' ' . DetailsKept::SETTING) ?></span>
                            <span class="setup-row__desc" id="<?= ViewEscape::escape($detailsId) ?>-help"><?= DetailsKeptWords::choicesHtml($provider['type']) ?></span>
                        </div>
                        <div class="setup-row__value">
                            <div class="segmented-control" role="radiogroup" aria-labelledby="<?= ViewEscape::escape($detailsId) ?>-label" aria-describedby="<?= ViewEscape::escape($detailsId) ?>-help"<?= $provider['detailsDrop'] === '' ? '' : ' data-setup-details-drop="' . ViewEscape::escape($provider['detailsDrop']) . '"' ?>>
                                <?php foreach (DetailsKept::cases() as $choice): ?>
                                    <?php $choiceId = $detailsId . '-' . $choice->value; ?>
                                    <input type="radio" class="segmented-control__input" id="<?= ViewEscape::escape($choiceId) ?>" name="<?= ViewEscape::escape(SetupConnections::DETAILS . '[' . $provider['type'] . ']') ?>" value="<?= ViewEscape::escape($choice->value) ?>"<?= $provider['detailsKept'] === $choice ? ' checked' : '' ?>><label class="segmented-control__item" for="<?= ViewEscape::escape($choiceId) ?>"><?= ViewEscape::escape($choice->label()) ?></label>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <div class="setup-row__adds"><?= DetailsKeptWords::addsHtml($provider['type'], 'setup-row__desc') ?></div>
                    </div>
                <?php endif; ?>
            <?php endforeach; ?>
            <div class="setup-row">
                <span class="setup-row__mark"><?= Icon::MetadataProviderSettings->html() ?></span>
                <div class="setup-row__key">
                    <span class="setup-row__label">Provider Language</span>
                    <span class="setup-row__desc">Titles, summaries, and genres from the metadata providers arrive in this language. <?= $firstRun ? 'The first scan stores them, so set it now.' : 'A change reaches each title the next time it is looked up.' ?></span>
                </div>
                <div class="setup-row__value">
                    <div id="setup-provider-language" data-combo="<?= ViewEscape::jsonAttribute([
                        'name'              => SetupConnections::LANGUAGE,
                        'options'           => $languageChoice['options'],
                        'value'             => $languageChoice['value'],
                        'ariaLabel'         => 'Provider Language',
                        'searchable'        => true,
                        'searchPlaceholder' => 'Search languages',
                    ]) ?>"></div>
                </div>
            </div>
            <?php foreach ([
                SetupConnections::REQUIRED_PROVIDERS[0] => ['Series Matching', Icon::SeriesType, 'setup-required-series', 'The Metadata Matches page asks you to confirm a series that has no ID on the provider chosen here, or on either provider when Both is chosen, so choose the provider that your series are known by. Sonarr knows each series by its TVDB ID.'],
                SetupConnections::REQUIRED_PROVIDERS[1] => ['Movie Matching', Icon::MovieType, 'setup-required-movie', 'The Metadata Matches page asks you to confirm a movie that has no ID on the provider chosen here, or on either provider when Both is chosen, so choose the provider that your movies are known by. Radarr knows each movie by its TMDB ID.'],
            ] as $key => [$label, $mark, $rowId, $help]): ?>
                <div class="setup-row">
                    <span class="setup-row__mark"><?= $mark === Icon::SeriesType ? Icon::SeriesType->html() : Icon::MovieType->html() ?></span>
                    <div class="setup-row__key">
                        <span class="setup-row__label" id="<?= ViewEscape::escape($rowId) ?>-label"><?= ViewEscape::escape($label) ?></span>
                        <span class="setup-row__desc" id="<?= ViewEscape::escape($rowId) ?>-help"><?= ViewEscape::escape($help) ?></span>
                    </div>
                    <div class="setup-row__value">
                        <div class="segmented-control" role="radiogroup" aria-labelledby="<?= ViewEscape::escape($rowId) ?>-label" aria-describedby="<?= ViewEscape::escape($rowId) ?>-help">
                            <?php foreach ($metadataChoices['options'] as $value => $optionLabel): ?>
                                <?php $optionId = $rowId . '-' . $value; ?>
                                <input type="radio" class="segmented-control__input" id="<?= ViewEscape::escape($optionId) ?>" name="<?= ViewEscape::escape($key) ?>" value="<?= ViewEscape::escape($value) ?>"<?= ($metadataChoices['required'][$key] ?? '') === $value ? ' checked' : '' ?>><label class="segmented-control__item" for="<?= ViewEscape::escape($optionId) ?>"><?= ViewEscape::escape($optionLabel) ?></label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
            <div class="setup-row">
                <span class="setup-row__mark"><?= Icon::NfoFiles->html() ?></span>
                <div class="setup-row__key">
                    <span class="setup-row__label" id="setup-read-nfo-label"><?= ViewEscape::escape(NewPathNfoChoice::LABEL) ?></span>
                    <span class="setup-row__desc" id="setup-read-nfo-help"><?= NewPathNfoChoice::descriptionHtml() ?></span>
                </div>
                <div class="setup-row__value">
                    <?= ToggleSwitch::html(
                        $metadataChoices['readNfo'],
                        ['name' => SetupConnections::READ_NFO, 'value' => '1', 'aria-labelledby' => 'setup-read-nfo-label', 'aria-describedby' => 'setup-read-nfo-help'],
                        hidden: ['name' => SetupConnections::READ_NFO, 'value' => '0'],
                    ) ?>
                </div>
            </div>
        </div>
        <?php include __DIR__ . '/matching-settings.php'; ?>
    </form>
    <?php include __DIR__ . '/later.php'; ?>
</div>
<?php // The dialog's save answers with the Connections page's table, which this step does not
// show, so it lands here unseen and the step draws its apps again instead.?>
<div id="connection-list" hidden></div>
<?php include __DIR__ . '/../settings/connections/connection-modal.php'; ?>
<?php include __DIR__ . '/../settings/connections/dialog-data.php'; ?>
