<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Config\Model\MediaKind;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Web\Presenters\MediaDetailTitlePanel;
use App\Web\Repositories\TitleDetailsSummary;
use PHPUnit\Framework\TestCase;

/** The title's details under the detail sheet's Overview: its facts, its library totals and its count tables. */
final class MediaDetailTitlePanelTest extends TestCase
{
    public function testASeriesNamesItsNetworkStatusSeasonsAndEpisodes(): void
    {
        $panel = $this->panel(['kind' => 'series']);

        self::assertSame([
            ['label' => 'Network', 'value' => 'Netflix'],
            ['label' => 'Status', 'value' => 'Ended'],
            ['label' => 'Released', 'value' => '2021-06-10'],
            ['label' => 'Runtime', 'value' => '29m'],
            ['label' => 'Certification', 'value' => 'TV-MA'],
            ['label' => 'Original Language', 'value' => 'English'],
        ], $panel->about);
        self::assertSame([
            ['label' => 'Seasons', 'value' => '1'],
            ['label' => 'Episodes', 'value' => '6'],
            ['label' => 'Files', 'value' => '6'],
            ['label' => 'Total size', 'value' => '3.14 GB'],
            ['label' => 'Total runtime', 'value' => '2h 55m'],
            ['label' => 'Added', 'event' => '1623283200'],
        ], $panel->library);
    }

    /** The texts the merge picked stand beside the other facts, and several countries in one row by name. */
    public function testTheMergedTextsAreFacts(): void
    {
        $about = $this->panel(['kind' => 'movie', 'original_title' => 'Le Film', 'tagline' => 'One night.', 'countries_json' => '["FR","XX"]', 'collection' => 'Night Collection'])->about;

        self::assertSame(['label' => 'Original title', 'value' => 'Le Film'], $about[0]);
        self::assertSame(['label' => 'Tagline', 'value' => 'One night.'], $about[1]);
        self::assertContains(['label' => 'Countries', 'value' => 'France, XX'], $about);
        self::assertContains(['label' => 'Collection', 'value' => 'Night Collection'], $about);
        self::assertContains(['label' => 'Country', 'value' => 'Japan'], $this->panel(['kind' => 'movie', 'countries_json' => '["JP"]'])->about);
    }

    /**
     * A movie has a studio and no seasons, and an album has a label, discs and tracks, no
     * status, and a release date without its midnight time.
     */
    public function testTheWordsFollowTheKindOfTitle(): void
    {
        $movie = $this->panel(['kind' => 'movie']);
        self::assertSame('Studio', $movie->about[0]['label']);
        self::assertNotContains('Seasons', array_column($movie->library, 'label'));

        $album = $this->panel(['kind' => 'album', 'music_label' => 'G*59 Records', 'release_date' => '2022-12-16 00:00:00']);
        self::assertSame(['label' => 'Label', 'value' => 'G*59 Records'], $album->about[0]);
        self::assertNotContains('Status', array_column($album->about, 'label'));
        self::assertContains(['label' => 'Released', 'value' => '2022-12-16'], $album->about);
        self::assertSame(['Discs', 'Tracks'], array_slice(array_column($album->library, 'label'), 0, 2));
    }

    /** A stored status reads by the name the Status column shows, and one with no name as it is. */
    public function testAStatusReadsByTheNameItsColumnShows(): void
    {
        self::assertContains(['label' => 'Status', 'value' => 'In Cinemas'], $this->panel(['kind' => 'movie', 'status' => 'inCinemas'])->about);
        self::assertSame('Returning Series', MediaDetailTitlePanel::status(' Returning Series '));
        self::assertSame('', MediaDetailTitlePanel::status(''));
    }

    /** A held album names the folder its media manager keeps the album at. */
    public function testAHeldAlbumNamesTheFolderItsMediaManagerKeepsTheAlbumAt(): void
    {
        $panel = $this->panel(['kind' => 'album', 'held_at' => '/music/BigBang/Alive', 'held_by' => 'Lidarr']);

        self::assertContains(['label' => 'Lidarr folder', 'value' => '/music/BigBang/Alive'], $panel->library);
        self::assertNotContains('Media manager folder', array_column($this->panel([])->library, 'label'));
    }

    /**
     * Unlisted files read with their reason. A file with no reason is one the media manager has
     * not listed yet while the title is owed a read, and one it does not list once reads end.
     */
    public function testUnlistedFilesReadWithTheirReason(): void
    {
        $row = static fn(bool $owedRead): array => array_values(array_filter(MediaDetailTitlePanel::fromSummary(
            new TitleDetailsSummary(1, 'series', '', '', '', '', '', '', 0.0, '', '', 3, 0, 0.0, 0, 0, [], [], [], [], [], unlisted: [
                'Sonarr' => ['no_entry' => 2, '' => 1],
                'Sonarr 4K' => ['slot_held' => 1, 'unplaced' => 1],
            ], owedRead: $owedRead),
            new ByteFormatter(),
            new LanguageUtils(),
        )->library, static fn(array $fact): bool => $fact['label'] === 'Unlisted files'));

        self::assertSame([
            ['label' => 'Unlisted files', 'value' => '2 files match no track or episode Sonarr lists and 1 file Sonarr has not listed yet'],
            ['label' => 'Unlisted files', 'value' => '1 file repeats a track, episode, or movie another listed file holds and 1 file sits at no track or episode'],
        ], $row(true));
        self::assertSame(
            ['label' => 'Unlisted files', 'value' => '2 files match no track or episode Sonarr lists and 1 file Sonarr does not list'],
            $row(false)[0],
        );
    }

    /** Each count table lists its five largest entries, with a share of the files, and folds the rest. */
    public function testTheCountTablesListTheLargestEntriesAndFoldTheRest(): void
    {
        $panel = $this->panel(
            ['kind' => 'series', 'file_count' => 10],
            ['audioLanguages' => ['EN' => 10, 'TL' => 6, 'JA' => 4, 'FR' => 3, 'DE' => 2, 'ES' => 1, 'IT' => 1, '' => 1]],
        );

        self::assertSame(['Video', 'Audio', 'Subtitles', 'Audio languages', 'Subtitle languages'], array_column($panel->counts, 'title'));
        $languages = $panel->counts[3];
        self::assertSame(['English', 'Tagalog', 'Japanese', 'French', 'German'], array_column($languages['rows'], 'label'));
        self::assertSame(['100%', '60%', '40%', '30%', '20%'], array_column($languages['rows'], 'share'));
        self::assertSame(3, $languages['more']);
    }

    /**
     * Added is Title Added, when the title's sources first held it, and never the app's own
     * `created_at`, which dates the database rather than the library. A title no source dates
     * has no Added row.
     */
    public function testAddedIsTheTitlesSourceDate(): void
    {
        $undated = $this->panel(['kind' => 'series', 'added_at' => null]);

        self::assertNotContains('Added', array_column($undated->library, 'label'));
    }

    /** A table with nothing to count is left out rather than drawn empty. */
    public function testAnEmptyBreakdownDrawsNoTable(): void
    {
        $panel = $this->panel(['kind' => 'album'], ['videoFormats' => [], 'subtitleFormats' => [], 'subtitleLanguages' => []]);

        self::assertSame(['Audio', 'Audio languages'], array_column($panel->counts, 'title'));
    }

    /**
     * @param array<string, mixed> $overrides title and totals columns
     * @param array<string, array<string, int>> $breakdownOverrides
     */
    private function panel(array $overrides, array $breakdownOverrides = []): MediaDetailTitlePanel
    {
        $breakdowns = $breakdownOverrides + [
            'videoFormats' => ['HEVC 1080p' => 6],
            'audioFormats' => ['EAC3' => 6],
            'subtitleFormats' => ['SRT' => 6],
            'audioLanguages' => ['EN' => 6, 'TL' => 6],
            'subtitleLanguages' => ['EN' => 6],
        ];
        $row = $overrides + [
            'id' => 28359,
            'kind' => 'series',
            'release_year' => '2021',
            'created_at' => '2026-08-13 05:17:36',
            'added_at' => 1623283200,
            'status' => 'ended',
            'release_date' => '2021-06-10',
            'original_language' => 'English',
            'certification' => 'TV-MA',
            'runtime' => 1740.0,
            'studio' => 'Netflix',
            'music_label' => '',
            'file_count' => 6,
            'total_size' => 3376302549,
            'total_duration' => 10514.1,
            'group_count' => 1,
            'member_count' => 6,
        ];

        return MediaDetailTitlePanel::fromSummary(TitleDetailsSummary::fromRow($row, $breakdowns), new ByteFormatter(), new LanguageUtils());
    }

    /**
     * Sonarr holds every series it reads from TheTVDB under its TheTVDB id, so a Sonarr series
     * that holds none is served from another source, and the panel says so where the id would be.
     */
    public function testASonarrSeriesWithNoTheTvdbIdSaysWhy(): void
    {
        self::assertSame(
            NameMark::fromStars('Sonarr serves this series from another source than TVDB, so it holds no *TVDB ID*, and Tabularr finds the series on TMDB by the TMDB ID that Sonarr holds.'),
            MediaDetailTitlePanel::managerTvdbNote(['title_id' => 7, 'tvdb_id' => null, 'tmdb_id' => 12345], MediaKind::Series, 'Sonarr'),
        );
        self::assertSame(
            NameMark::fromStars('Sonarr serves this series from another source than TVDB, so it holds no *TVDB ID*, and Tabularr finds the series on TMDB by its name.'),
            MediaDetailTitlePanel::managerTvdbNote(['title_id' => 7, 'tvdb_id' => null, 'tmdb_id' => null], MediaKind::Series, 'Sonarr'),
        );
        self::assertSame('', MediaDetailTitlePanel::managerTvdbNote(['title_id' => 7, 'tvdb_id' => 81189, 'tmdb_id' => 1396], MediaKind::Series, 'Sonarr'));
        self::assertSame('', MediaDetailTitlePanel::managerTvdbNote(['title_id' => 7, 'tvdb_id' => null, 'tmdb_id' => 603], MediaKind::Movie, 'Radarr'));
        self::assertSame('', MediaDetailTitlePanel::managerTvdbNote(['title_id' => null, 'tvdb_id' => null, 'tmdb_id' => null], MediaKind::Series, 'Media Manager'), 'A title no media manager holds says nothing.');
    }
}
