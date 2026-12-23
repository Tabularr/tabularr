<?php

declare(strict_types=1);

namespace App\Web\Config;

use App\Config\Registry\ProviderAvailability;
use App\Connections\Registry\ConnectionNeed;
use App\Core\Utils\NameMark;
use App\Library\EpisodeGuard\ShownEpisodeKind;
use App\MediaProcessing\Subtitles\Checks\SubtitleChecks;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckSetting;
use App\MediaTable\OnlinePresets\OnlinePresetClient;
use App\MediaTable\OnlinePresets\OnlinePresets;
use App\MetadataProvider\MetadataProviderMatching;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * A feature that some people want and others do not, which Setup's Features step offers to turn
 * off before the first scan, so that a newcomer is not handed work they never asked for.
 *
 * Each feature has a switch, its first setting, and may have more settings that matter to a
 * newcomer, which dim on the step while the switch is off. The wrong episode guard instead has
 * two switches that each turn one kind of wrong episode on and off, so {@see self::switches()}
 * lists both and the feature has no other setting. The step draws every setting of every case
 * here, with its name, description, and control, and its Settings page draws the same setting
 * from the same case, so a change in one place shows in the other and both say the same thing.
 * A feature that has a page of its own names it in {@see self::page()}, and while its switch is
 * off the top bar shows no link to that page and no count, and its Pages menu leaves it out.
 * Metadata Matches is the one exception, which stays while matching is off whenever a view that
 * needs a person whether matching is on or off has something waiting, as
 * {@see \App\Web\Services\TopbarCounts::alerts()} says.
 *
 * A new feature is added as a case here, with an arm in each match below. A new setting of a
 * feature is added to its {@see self::settings()} list, and its key must be one the feature's
 * Settings page saves. Nothing else in Setup changes.
 */
enum Feature: string
{
    case NewSubtitles = 'new-subtitles';
    case TitleMatching = 'title-matching';
    case WrongEpisodes = 'wrong-episodes';
    case OnlinePresets = 'online-presets';

    /** The name the step shows above the feature's settings. */
    public function label(): string
    {
        return match ($this) {
            self::NewSubtitles => 'New Subtitles',
            self::TitleMatching => 'Title Matching',
            self::WrongEpisodes => 'Media Server Matching',
            self::OnlinePresets => 'Online Presets',
        };
    }

    /** The sentence under the feature's name on the step, which says what the feature does. */
    public function lead(): string
    {
        $matches = AppDestination::ReviewMatches->label();

        return match ($this) {
            self::NewSubtitles => 'The ' . AppDestination::NewSubtitles->label() . ' page lists each subtitle that arrives, so that you can check that it is in sync with its video before you watch.',
            self::TitleMatching => 'Tabularr finds the TVDB and TMDB record of each movie and series that no app names an ID for, and asks you on the ' . $matches . ' page about each one it is not sure of.',
            self::WrongEpisodes => 'Tabularr lists on the ' . $matches . ' page each file that a media server shows as the wrong episode, so that you can fix it before you watch.',
            self::OnlinePresets => 'The preset builders offer the presets that people share on presets.tabularr.com.',
        };
    }

    /**
     * What the feature cannot work without, which {@see ProviderAvailability::meets()} answers, or null for a
     * feature that needs no connection. While it is not met, Setup's Features step says so in
     * place of the feature's settings and leaves them as they are, so the feature works once a
     * connection is added.
     */
    public function connectionNeed(): ?ConnectionNeed
    {
        return match ($this) {
            self::WrongEpisodes => ConnectionNeed::server(),
            self::NewSubtitles, self::TitleMatching, self::OnlinePresets => null,
        };
    }

    /** {@see lead()} as HTML for the step, drawn by {@see wordsHtml()}. */
    public function leadHtml(): string
    {
        return self::wordsHtml($this->lead());
    }

    /**
     * A text of the step as HTML: the names of the pages a feature fills in bold, as the step
     * shows every other name, and the name of the presets website as a link that opens it in a
     * new tab, so a person can look at the site before turning the feature on.
     */
    public static function wordsHtml(string $text): string
    {
        $host = OnlinePresetClient::HOST;
        $names = [ViewEscape::escape($host) => '<a class="reference-link" href="' . ViewEscape::escape('https://' . $host . '/') . '" target="_blank" rel="noopener noreferrer">'
            . ViewEscape::escape($host) . '</a>'];
        foreach (self::withPages() as $feature) {
            $label = $feature->page()?->label() ?? '';
            $names[ViewEscape::escape($label)] = OptionName::html($label);
        }

        return strtr(ViewEscape::escape($text), $names);
    }

    /**
     * The settings that turn the feature's work on and off: its first setting, or for the wrong
     * episode guard both of its settings, which each turn one kind of wrong episode on and off.
     * The feature is on while any of them is on.
     *
     * @return non-empty-list<FeatureSetting>
     */
    public function switches(): array
    {
        $settings = $this->settings();

        return $this === self::WrongEpisodes ? $settings : [$settings[0]];
    }

    /**
     * The page of the feature's own, which the top bar leaves out while the feature is off, or
     * null for a feature that has no page of its own. Metadata Matches is left out only while nothing
     * else waits there.
     */
    public function page(): ?AppDestination
    {
        return match ($this) {
            self::NewSubtitles => AppDestination::NewSubtitles,
            self::TitleMatching => AppDestination::ReviewMatches,
            self::WrongEpisodes, self::OnlinePresets => null,
        };
    }

    /**
     * The features that have a page of their own.
     *
     * @return list<self>
     */
    public static function withPages(): array
    {
        return array_values(array_filter(self::cases(), static fn(self $feature): bool => $feature->page() !== null));
    }

    /**
     * The features whose switches change what the top bar shows: each feature with a page of its
     * own, and the wrong episode guard, whose two switches decide whether Wrong Match in Media
     * Server counts, which the top bar counts for Metadata Matches while matching is off.
     *
     * @return list<self>
     */
    public static function shapingTheTopBar(): array
    {
        return array_values(array_filter(self::cases(), static fn(self $feature): bool => $feature->page() !== null || $feature === self::WrongEpisodes));
    }

    /** The feature whose page this is, or null for a page that belongs to no feature. */
    public static function forPage(AppDestination $page): ?self
    {
        foreach (self::cases() as $feature) {
            if ($feature->page() === $page) {
                return $feature;
            }
        }

        return null;
    }

    /** The Settings page that holds the feature's settings. */
    public function settingsPage(): SettingsDestination
    {
        return match ($this) {
            self::NewSubtitles => SettingsDestination::Scanning,
            self::TitleMatching => SettingsDestination::Metadata,
            self::WrongEpisodes => SettingsDestination::Metadata,
            self::OnlinePresets => SettingsDestination::MediaTable,
        };
    }

    /** The section of {@see self::settingsPage()} that holds them. */
    public function settingsSection(): string
    {
        return match ($this) {
            self::NewSubtitles => 'new-subtitles',
            self::TitleMatching => 'title-matching',
            self::WrongEpisodes => 'title-matching',
            self::OnlinePresets => 'presets',
        };
    }

    /**
     * The feature's settings in the order the step and the Settings page draw them, its switch first.
     *
     * @return non-empty-list<FeatureSetting>
     */
    public function settings(): array
    {
        return match ($this) {
            self::NewSubtitles => [
                new FeatureSetting(
                    SubtitleChecks::ENABLED_SETTING,
                    'List New Subtitles',
                    'Lists on the New Subtitles page each subtitle that a library scan, an upload, or Bazarr adds, so that you can check that it is in sync with its video. A subtitle that Tabularr itself writes or changes is never listed. When it is off, nothing is added and the top bar shows no link to the page and no count, and the subtitles listed already keep their rows and their checks.',
                    brief: 'Lists each subtitle that a scan, an upload, or Bazarr adds. When it is off, the top bar shows no link to the page.',
                ),
                new FeatureSetting(
                    SubtitleChecks::LANGUAGES_SETTING,
                    'Languages to List',
                    NameMark::fromStars('Lists only the subtitles in these languages, so that a subtitle in any other language never reaches the page. Add a language to check its subtitles too, and the page then shows a *Language* filter.'),
                    FeatureControl::Languages,
                    'Lists only the subtitles in these languages.',
                ),
                new FeatureSetting(
                    SubtitleChecks::LIST_NO_LANGUAGE_SETTING,
                    'List Subtitles with No Language',
                    'Lists a subtitle when neither its file name nor its track says a language, whatever Languages to List holds, because Tabularr chooses the subtitles to list by the language that the file name or the track says, and reads the language of the text only once a subtitle is listed.',
                    brief: 'Lists a subtitle when neither its file name nor its track says a language, because Tabularr reads the language of its text only once it is listed.',
                ),
                new FeatureSetting(
                    SubtitleChecks::LIST_EMBEDDED_SETTING,
                    'List Embedded Subtitles',
                    NameMark::fromStars('Lists each subtitle track inside a video as well as the subtitle files, and the page then shows an *Origin* filter. It is off unless you turn it on, because most embedded subtitles are already synced.'),
                    brief: 'Lists each subtitle track inside a video too. It is off unless you turn it on, because most embedded subtitles are already synced.',
                    // Setup leaves it out, because it is off by default and editing embedded
                    // subtitles has had less testing than subtitle files.
                    inSetup: false,
                ),
                new FeatureSetting(
                    SpeechCheckSetting::KEY,
                    'Check New Subtitles Against the Audio',
                    'Checks a new subtitle against the audio track. Tabularr checks one video at a time, never during a library scan, and changes nothing until you click Sync. While List New Subtitles is off, Tabularr checks nothing by itself, whatever this setting says.',
                    FeatureControl::Choice,
                    'Checks a new subtitle against the audio track.',
                    choices: array_map(static fn(SpeechCheckSetting $choice): array => ['value' => $choice->value, 'label' => $choice->label(), 'description' => $choice->description()], SpeechCheckSetting::cases()),
                    warning: SpeechCheckSetting::WARNING,
                ),
            ],
            self::TitleMatching => [
                new FeatureSetting(
                    MetadataProviderMatching::SETTING,
                    'Match Titles by Name',
                    'Searches TVDB and TMDB by the folder name and year of each movie and series that no connected app, folder name, or NFO file names an ID for, and lists each one it is not sure of on the Metadata Matches page. When it is off, Tabularr searches neither provider by name, so such a title gets no plot, artwork, cast, or episode order from TVDB or TMDB, and the top bar shows Metadata Matches only while a title lacks a match it needs, a title was moved, a series waits for its episode order, or a media server shows a file as the wrong episode. A title that an app names an ID for is fetched as before, and a title matched earlier keeps its match.',
                    brief: 'Searches TVDB and TMDB by the folder name and year of each movie and series that no app names an ID for. When it is off, such a title gets no plot, artwork, or cast from them.',
                ),
            ],
            self::WrongEpisodes => [
                new FeatureSetting(
                    ShownEpisodeKind::Another->setting(),
                    ShownEpisodeKind::Another->label(),
                    'Files a media server shows as the wrong episode are listed on the Metadata Matches page and on the series\' Order tab, and named in notifications. A file counts only when the server\'s episode ID, name, and date all disagree with a match that Tabularr is sure of.',
                    brief: 'Lists each file that a media server shows as a different episode from the one Tabularr is sure it holds.',
                ),
                new FeatureSetting(
                    ShownEpisodeKind::Unmatched->setting(),
                    ShownEpisodeKind::Unmatched->label(),
                    'Files that a media server matched to no episode are listed and named in the same places, when Tabularr knows which episode they are.',
                    brief: 'Lists each file that a media server matched to no episode, when Tabularr knows which episode it is.',
                ),
            ],
            self::OnlinePresets => [
                new FeatureSetting(
                    OnlinePresets::SETTING,
                    'Online Presets',
                    'The Templates… button of the preset builders offers presets from presets.tabularr.com. Tabularr asks the site for its list of presets at most once a day, asks once for each preset you preview, and tells the site once more when you save one. Off deletes the saved list and asks the site nothing, except for a link you paste into Import and a preset you send from the website.',
                    brief: 'The Templates… button of the preset builders offers presets from presets.tabularr.com, whose list Tabularr reads at most once a day.',
                ),
            ],
        };
    }

    /**
     * The feature's settings that Setup's Features step shows and saves, in the order of
     * {@see self::settings()}, which leaves out each setting whose `inSetup` is false. The
     * feature's switch is always among them.
     *
     * @return non-empty-list<FeatureSetting>
     */
    public function setupSettings(): array
    {
        $settings = $this->settings();

        return [$settings[0], ...array_values(array_filter(array_slice($settings, 1), static fn(FeatureSetting $setting): bool => $setting->inSetup))];
    }

    /** The feature's setting of this key, or null for a key that is not one of its settings. */
    public function setting(string $key): ?FeatureSetting
    {
        foreach ($this->settings() as $setting) {
            if ($setting->key === $key) {
                return $setting;
            }
        }

        return null;
    }
}
