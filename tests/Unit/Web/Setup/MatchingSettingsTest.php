<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Setup;

use App\Connections\Registry\ConnectionTypes;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;
use App\Web\Setup\MatchingSettings;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/** The comparison of the apps' matching settings in Setup, and the guide that holds the same answers. */
final class MatchingSettingsTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../../..';

    private const string GUIDE = self::ROOT . '/site/content/guides/connections/names-and-episode-numbers-in-each-app.md';

    /** Jellyfin and Emby decide names for themselves as Plex does, and Sonarr and Radarr differ from each other. */
    public function testEveryAppHasALineOfItsOwn(): void
    {
        self::assertSame(['plex', 'jellyfin', 'emby', 'radarr', 'sonarr', 'tabularr'], array_keys(MatchingSettings::apps()));
        foreach (array_keys(MatchingSettings::apps()) as $key) {
            if ($key !== MatchingSettings::TABULARR) {
                self::assertNotNull(ConnectionTypes::find($key), $key . ' is a connection type, so a connection of it shows its line first.');
            }
        }
        foreach (MatchingSettings::rows() as $row) {
            self::assertSame(['question', ...array_keys(MatchingSettings::apps())], array_keys($row), $row['question']);
        }
    }

    /**
     * The guide has one table per question, with a row per app, in the words Setup uses. Each row
     * is looked for under its own question, because two questions can share an answer's words.
     */
    public function testTheGuideHoldsTheSameAnswers(): void
    {
        $guide = str_replace('*', '', (string) file_get_contents(self::GUIDE));

        foreach (MatchingSettings::rows() as $row) {
            $heading = "\n### " . $row['question'] . "\n";
            self::assertStringContainsString($heading, $guide);
            $section = substr($guide, (int) strpos($guide, $heading) + strlen($heading));
            $parts = preg_split('/\n#{2,3} /', $section);
            self::assertIsArray($parts);
            $section = $parts[0];
            foreach (MatchingSettings::apps() as $key => $name) {
                self::assertStringContainsString("\n| " . $name . ' | ' . str_replace("\u{00A0}", ' ', NameMark::plain($row[$key])) . " |\n", "\n" . $section . "\n", $row['question'] . ', ' . $name);
            }
        }
    }

    /**
     * Tabularr's answer on episode numbers names every step that comes before a library path's
     * order, as `EpisodeOrderChain` resolves it, and the guide's case on wrong episode names
     * says it in the same words, so neither tells a person that a path's order wins where an
     * order of the series' own decides. The chain takes a show's own order from every media
     * server in use, so the answer names Jellyfin and Emby beside Plex.
     */
    public function testTabularrsEpisodeOrderNamesWhatComesBeforeAPathInSetupAndTheGuide(): void
    {
        $answer = MatchingSettings::rows()[1];
        self::assertSame('How episodes are numbered', $answer['question']);
        $sentences = preg_split('/(?<=\.) /', $answer[MatchingSettings::TABULARR]);
        self::assertIsArray($sentences);
        $before = $sentences[1] ?? '';
        foreach (['Sonarr', 'Plex', 'Jellyfin', 'Emby', 'NFO file'] as $step) {
            self::assertStringContainsString($step, $before, 'The order of a series in ' . $step . ' comes before a library path\'s.');
        }
        self::assertStringContainsString($before, str_replace('*', '', (string) file_get_contents(self::GUIDE)), 'The guide says what comes before a path\'s order as Setup does.');
    }

    /** A title that lists three apps leaves out the others the page covers. */
    public function testTheGuidesTitleAndSetupsHeadingListNoApps(): void
    {
        preg_match('/^title: (.+)$/m', (string) file_get_contents(self::GUIDE), $title);
        $summary = $this->render([]);
        preg_match('#<summary>(.+?)</summary>#', $summary, $heading);

        foreach ([$title[1] ?? '', $heading[1] ?? ''] as $name) {
            self::assertNotSame('', $name);
            foreach (MatchingSettings::apps() as $key => $app) {
                if ($key !== MatchingSettings::TABULARR) {
                    self::assertStringNotContainsString($app, $name, 'A name that lists some of the apps reads as if the others were left out.');
                }
            }
        }
        self::assertStringContainsString('The guide ' . ($title[1] ?? '') . ' in ', $summary, 'Setup names the guide by its title.');
    }

    /**
     * Plex 1.43 names a title's settings otherwise than its library's.
     *
     * The names are Plex's own, from its support pages on creating a library and on the agents'
     * advanced settings, and a show's or a movie's own settings.
     */
    public function testPlexsNamesAreTheOnesItsServerGives(): void
    {
        $plex = array_column(MatchingSettings::rows(), 'plex', 'question');

        self::assertSame("The \"Language\" setting in a library's settings in Plex, next to the library's name. A show or a movie has a \"Metadata language\" setting in the Advanced section of its own settings.", $plex['Which language']);
        self::assertSame("The \"Use original titles\" setting, in the Advanced section of a library's settings in Plex. A show or a movie has a \"Use original title\" setting in the Advanced section of its own settings.", $plex['Original or translated titles']);
    }

    /**
     * Jellyfin's and Emby's names are the labels their own servers show, read from the web client
     * that Jellyfin 10.11.11 and Emby 4.9.5.0 serve on the lab's media services guest.
     *
     * Jellyfin heads each downloader list "Metadata downloaders (Movies)" or "Metadata downloaders
     * (TV Shows)". Emby heads it "Movie Metadata Downloaders", calls a library's rating country
     * "Certification country" and a title's "Country", and keeps a title's language and country in
     * the Metadata Settings section at the end of its Edit Metadata dialog. Both spell "Display
     * order" with a small o, and neither keeps an episode order in a library's options.
     */
    public function testJellyfinsAndEmbysNamesAreTheOnesTheirServersShow(): void
    {
        $jellyfin = array_column(MatchingSettings::rows(), 'jellyfin', 'question');
        $emby = array_column(MatchingSettings::rows(), 'emby', 'question');

        self::assertSame('The lists of metadata downloaders in a library\'s settings in Jellyfin, such as "Metadata downloaders (Movies)". The downloader at the top of a list is asked first, and those below it only fill in what is missing.', $jellyfin['Where names come from']);
        self::assertSame('The "Display order" setting of a show, in the dialog that Edit metadata opens from the show\'s menu in Jellyfin. A library has no setting for it.', $jellyfin['How episodes are numbered']);
        self::assertSame(NameMark::fromStars('The "Preferred download language" setting in a library\'s settings in Jellyfin. A show or a movie has the same setting in the *Metadata Settings* section of the dialog that Edit metadata opens.'), $jellyfin['Which language']);
        self::assertSame(NameMark::fromStars('The "Country/Region" setting in a library\'s settings in Jellyfin. A show or a movie has the same setting in the *Metadata Settings* section of the dialog that Edit metadata opens.'), $jellyfin["Which country's age rating"]);
        self::assertStringStartsWith('Jellyfin has no setting for it.', $jellyfin['Original or translated titles']);

        self::assertStringContainsString('such as "Movie Metadata Downloaders"', $emby['Where names come from']);
        self::assertSame(NameMark::fromStars('The "Display order" setting of a show, in the dialog that *Edit Metadata* opens from the show\'s menu in Emby. A library has no setting for it.'), $emby['How episodes are numbered']);
        self::assertSame(NameMark::fromStars('The "Preferred metadata download language" setting in a library\'s settings in Emby. A show or a movie has the same setting in the *Metadata Settings* section at the end of the dialog that *Edit Metadata* opens.'), $emby['Which language']);
        self::assertSame(NameMark::fromStars('The "Certification country" setting in a library\'s settings in Emby. A show or a movie has a "Country" setting in the *Metadata Settings* section at the end of the dialog that *Edit Metadata* opens.'), $emby["Which country's age rating"]);
        self::assertSame('Emby has no setting for it.', $emby['Original or translated titles']);
    }

    /**
     * A cell says where a setting is as a person explains it: the section, the page, or the button.
     *
     * "Agent, under Advanced of a library" leaves the reader to guess what Advanced is, so each
     * place is named with its kind, and each cell is whole sentences. A line stands alone in its
     * card, so one that has no setting names the app rather than say "There is no setting for it".
     */
    public function testEveryCellNamesThePlaceAsAPersonExplainsIt(): void
    {
        foreach (MatchingSettings::rows() as $row) {
            foreach (MatchingSettings::apps() as $key => $name) {
                $cell = $row[$key];
                self::assertMatchesRegularExpression('/^\p{Lu}.*\.$/su', $cell, $row['question'] . ', ' . $key . ': a cell is whole sentences.');
                self::assertDoesNotMatchRegularExpression('/\bunder (Advanced|UI|Metadata)\b/', $cell, $row['question'] . ', ' . $key);
                self::assertStringNotContainsString('There is no setting', $cell, $row['question'] . ', ' . $key);
                if (str_contains($cell, 'Advanced')) {
                    self::assertStringContainsString('the Advanced section of', $cell, $row['question'] . ', ' . $key);
                }
                if ($key !== MatchingSettings::TABULARR) {
                    self::assertStringContainsString($name, $cell, $row['question'] . ': the line says which app it is about.');
                }
            }
        }
    }

    /**
     * Sonarr 5's Edit Series dialog changes a series' Episode Order while the series has no
     * episode files, as its "SeasonTypeHelpTextWarning" text says in every Sonarr 5 release
     * from v5.0.0.2785 on, and changes its Language at any time.
     */
    public function testSonarr5sEpisodeOrderChangesWhileASeriesHasNoFiles(): void
    {
        $sonarr = array_column(MatchingSettings::rows(), 'sonarr', 'question');

        self::assertStringNotContainsString('cannot change afterward', $sonarr['How episodes are numbered']);
        self::assertStringContainsString('only while the series has no episode files', $sonarr['How episodes are numbered']);
        self::assertStringContainsString('the Edit button on the series\' page changes', $sonarr['Which language']);
    }

    /** Radarr's wiki places Movie Info Language under UI and Certification Country under Metadata. */
    public function testRadarrsSettingsNameTheirPageAndSection(): void
    {
        $radarr = array_column(MatchingSettings::rows(), 'radarr', 'question');

        self::assertSame('The "Movie Info Language" setting, in the Language section of ' . SettingsPath::of('Settings', 'UI') . ' in Radarr.', $radarr['Which language']);
        self::assertSame('The "Certification Country" setting, in the Options section of ' . SettingsPath::of('Settings', 'Metadata') . ' in Radarr.', $radarr["Which country's age rating"]);
    }

    public function testTheConnectedAppsComeFirstAndTheOthersWait(): void
    {
        self::assertSame(
            ['first' => ['jellyfin', 'sonarr', 'tabularr'], 'others' => ['plex', 'emby', 'radarr']],
            MatchingSettings::shown(['sonarr', 'tdarr', 'jellyfin', 'sonarr']),
            'The order is the comparison\'s own, whatever the order of the connections, and a type it does not cover adds nothing.',
        );
        self::assertSame(['first' => array_keys(MatchingSettings::apps()), 'others' => []], MatchingSettings::shown([]), 'With no app connected there is none to prefer.');
        self::assertSame(['first' => array_keys(MatchingSettings::apps()), 'others' => []], MatchingSettings::shown(['lidarr']));
        self::assertSame(['first' => array_keys(MatchingSettings::apps()), 'others' => []], MatchingSettings::shown(array_keys(MatchingSettings::apps())));
    }

    public function testSetupShowsOneCardPerQuestionClosed(): void
    {
        $html = $this->render([]);

        self::assertDoesNotMatchRegularExpression('/<details[^>]* open/', $html);
        self::assertSame(count(MatchingSettings::rows()), substr_count($html, '<h4 class="setup-match__question">'));
        self::assertSame(count(MatchingSettings::rows()) * count(MatchingSettings::apps()), substr_count($html, '<dd class="setup-match__where">'));
        self::assertStringNotContainsString('<table', $html, 'Six columns do not fit the width of the step.');
        self::assertStringNotContainsString(' hidden', $html, 'With no app connected every line shows.');
        self::assertStringNotContainsString('setup.match-other-apps', $html, 'With every line showing there is nothing to show more of.');
        self::assertStringNotContainsString('hx-swap-oob', $html);
    }

    public function testSetupShowsTheConnectedAppsAndOffersTheOthers(): void
    {
        $html = $this->render(['sonarr', 'jellyfin']);

        self::assertStringContainsString('aria-expanded="false"', $html);
        self::assertStringContainsString('>Show Plex, Emby, and Radarr Too</button>', $html);
        self::assertStringContainsString('data-label-fewer="Show Only Your Apps"', $html);
        self::assertSame(count(MatchingSettings::rows()) * 3, substr_count($html, '<div class="setup-match__app" data-setup-match-other hidden>'));
        self::assertSame(count(MatchingSettings::rows()) * 3, substr_count($html, '<div class="setup-match__app">'));
        foreach (['plex', 'emby', 'radarr'] as $other) {
            self::assertMatchesRegularExpression('/data-setup-match-other hidden>\s*<dt class="setup-match__name">\s*<span class="logo setup-match__logo" data-logo="' . $other . '"/', $html);
        }
    }

    /** @param list<string> $connectedTypes */
    private function render(array $connectedTypes): string
    {
        return (new CheckedViewRenderer(self::ROOT . '/src/Web/Views'))->render('partials/setup/matching-settings.php', ['connectedTypes' => $connectedTypes]);
    }
}
