<?php
declare(strict_types=1);

use App\Config\SettingsRegistry;
use App\Core\Utils\Cast;
use App\MetadataProvider\MetadataProviderMatching;
use App\Web\Config\AppDestination;
use App\Web\Config\Feature;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\MatchesArea;
use App\Web\Presenters\MatchesMenu;
use App\Web\Presenters\MatchesViewName;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ReviewMatchesQuery;
use App\Web\Presenters\ToggleSwitch;
use App\Web\Presenters\ViewEscape;

/**
 * Title Matching section of the Metadata settings page, which holds every setting of how Tabularr
 * matches a title rather than which source it prefers: whether it searches the metadata providers
 * by a title's name, which providers the Metadata Matches page asks about for each kind, and which
 * wrong matches in a media server that page lists. All variables and closures below are inherited
 * from the page. Match Titles by Name takes its description from {@see Feature::TitleMatching}, and
 * Shows Another Episode and Not Matched take theirs from {@see Feature::WrongEpisodes}, which Setup's
 * Features step draws too, and each name stays written out here, because the settings search reads
 * it from this file. Specials Shown as Another Episode is no switch of that feature, because it
 * changes which files the guard judges rather than turning a kind on or off, so Setup leaves it out
 * and its description is written here.
 *
 * Each control is named by its setting and is a field of the page form, so a change waits for
 * the page's Save button. Movie Matching and Series Matching link to Metadata Matches, so the page
 * stays reachable while its top bar link is hidden, and Match Titles by Name links to Title: No
 * Match, the page of Metadata Matches that no search fills while it is off.
 *
 * @var array<string, string> $values Stored values of the page's settings, keyed by setting.
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 * @var bool $metadata_match_titles
 * @var array<string, string> $required_providers
 * @var array<string, string> $required_provider_options
 */

$matchTitles = (bool) ($metadata_match_titles ?? true);
$episodesArea = MatchesArea::Episodes;
$serversArea = MatchesArea::Servers;
$matchSetting = Feature::TitleMatching->setting(MetadataProviderMatching::SETTING);
/** @var array<string, string> $required_providers The stored value of each required provider setting, keyed by setting. */
$required_providers = is_array($required_providers ?? null) ? $required_providers : [];
/** @var array<string, string> $required_provider_options Each choice's stored value and name. */
$requiredOptions = is_array($required_provider_options ?? null) ? $required_provider_options : [];
$on = static fn(string $key): bool => Cast::toBool($values[$key] ?? SettingsRegistry::defaultFor($key));

/** The provider choice of one required provider row, with its stored value checked. */
$requiredChoice = static function (string $name, string $label, string $noun) use ($required_providers, $requiredOptions): string {
    $value = Cast::toString($required_providers[$name] ?? '');
    $html = '<div class="segmented-control segmented-control--fill" role="radiogroup" aria-label="' . ViewEscape::escape($label) . '">';
    foreach ($requiredOptions as $optionValue => $optionLabel) {
        $id = ViewEscape::escape('required-' . $noun . '-' . $optionValue);
        $html .= '<input type="radio" class="segmented-control__input" id="' . $id . '" name="' . ViewEscape::escape($name) . '" value="' . ViewEscape::escape($optionValue) . '"'
            . ($optionValue === $value ? ' checked' : '') . '><label class="segmented-control__item" for="' . $id . '">' . ViewEscape::escape($optionLabel) . '</label>';
    }

    return $html . '</div>';
};
?>
<section class="settings-section" id="title-matching">
    <?= $sectionHead('title-matching') ?>
    <div class="card">
        <div class="settings-row" data-setting-key="metadata.match_titles">
            <div class="settings-row-key">
                <strong>Match Titles by Name</strong>
                <span class="settings-row-desc"><?= OptionName::marked($matchSetting === null ? '' : $matchSetting->description) ?></span>
                <span class="settings-row-desc">While Match Titles by Name is off, no title waits under <a href="<?= ViewEscape::escape(MatchesMenu::viewUrl(ReviewMatchesQuery::NOT_FOUND)) ?>"><?= ViewEscape::escape(MatchesViewName::qualified(ReviewMatchesQuery::NOT_FOUND)) ?></a>, so the number beside <?= OptionName::html('Metadata Matches') ?> in the top bar often counts the series that wait under <?= $episodesArea->linkHtml() ?> or the files under <?= $serversArea->linkHtml() ?>, which can be far more. The overview of the <?= AppLink::html(AppDestination::ReviewMatches) ?> page says which area the number counts.</span>
            </div>
            <div class="settings-row-value settings-row-value--stack">
                <?= ToggleSwitch::setting('metadata.match_titles', $matchTitles, ['aria-label' => 'Match Titles by Name']) ?>
            </div>
        </div>
        <div class="settings-row" data-setting-key="metadata.required_movie_providers">
            <div class="settings-row-key">
                <strong>Movie Matching</strong>
                <span class="settings-row-desc">
                    The <?= AppLink::html(AppDestination::ReviewMatches) ?> page asks you about a movie that has no ID on the provider chosen here, or on either provider when Both is chosen. The Sources section of Explore Library counts the movies each of those providers has not matched, and a saved change shows in both at once.
                </span>
            </div>
            <div class="settings-row-value settings-row-value--stack">
                <?= $requiredChoice(name: 'metadata.required_movie_providers', label: 'Movie Matching', noun: 'movie') ?>
            </div>
        </div>
        <div class="settings-row" data-setting-key="metadata.required_series_providers">
            <div class="settings-row-key">
                <strong>Series Matching</strong>
                <span class="settings-row-desc">
                    The <?= AppLink::html(AppDestination::ReviewMatches) ?> page asks you about a series that has no ID on the provider chosen here, or on either provider when Both is chosen. The Sources section of Explore Library counts the series each of those providers has not matched, and a saved change shows in both at once.
                </span>
            </div>
            <div class="settings-row-value settings-row-value--stack">
                <?= $requiredChoice(name: 'metadata.required_series_providers', label: 'Series Matching', noun: 'series') ?>
            </div>
        </div>
        <div class="settings-row" data-setting-key="episode_guard.another_episode">
            <div class="settings-row-key">
                <strong>Shows Another Episode</strong>
                <span class="settings-row-desc"><?= OptionName::marked(Feature::WrongEpisodes->setting('episode_guard.another_episode')->description ?? '') ?></span>
            </div>
            <div class="settings-row-value settings-row-value--stack">
                <?= ToggleSwitch::setting('episode_guard.another_episode', $on('episode_guard.another_episode'), ['aria-label' => 'Shows Another Episode']) ?>
            </div>
        </div>
        <div class="settings-row" data-setting-key="episode_guard.not_matched">
            <div class="settings-row-key">
                <strong>Not Matched</strong>
                <span class="settings-row-desc"><?= OptionName::marked(Feature::WrongEpisodes->setting('episode_guard.not_matched')->description ?? '') ?></span>
            </div>
            <div class="settings-row-value settings-row-value--stack">
                <?= ToggleSwitch::setting('episode_guard.not_matched', $on('episode_guard.not_matched'), ['aria-label' => 'Not Matched']) ?>
            </div>
        </div>
        <div class="settings-row" data-setting-key="episode_guard.specials">
            <div class="settings-row-key">
                <strong>Specials Shown as Another Episode</strong>
                <span class="settings-row-desc">
                    Counts each special that a media server shows as another episode in that server's column of the series' card on the Metadata Matches page, under Media Server: No Match, as Shows Another Episode counts a regular episode. A special counts only when Tabularr is sure which special the file holds and the server's episode ID, name, and date all disagree with it. It is off unless you turn it on, because TVDB, TMDB, and the media servers often list specials differently, and while it is off Tabularr lists no special that a media server shows.
                </span>
            </div>
            <div class="settings-row-value settings-row-value--stack">
                <?= ToggleSwitch::setting('episode_guard.specials', $on('episode_guard.specials'), ['aria-label' => 'Specials Shown as Another Episode']) ?>
            </div>
        </div>
    </div>
</section>
