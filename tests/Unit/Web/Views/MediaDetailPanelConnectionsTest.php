<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\ScanRequests;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\NameMark;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\Web\Presenters\MediaDetailFilePanels;
use App\Web\Presenters\MediaFolderSummary;
use App\Web\Presenters\TrackFlag;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\FakeConnectionModule;
use Tests\Support\Files\FixedWritePolicy;

/**
 * The detail band and its sheet: the links on the band, the tabs and the panes they open.
 */
final class MediaDetailPanelConnectionsTest extends TestCase
{
    /** Each linked source carries its color token, with the accent as the fallback. */
    public function testConnectionLinksCarryTheirColorAsAnInlineProperty(): void
    {
        foreach (['sonarr', 'radarr', 'lidarr', 'plex', 'jellyfin', 'emby'] as $type) {
            $detail = ['id' => 12, 'title' => 'Accent Example', 'kind' => 'movie'];
            $link = ['label' => ucfirst($type), 'type' => $type, 'url' => 'https://example.com/title', 'available' => true];
            if (in_array($type, ['plex', 'jellyfin', 'emby'], true)) {
                $detail[$type . '_link'] = $link;
            } else {
                $detail['media_manager_link'] = $link;
            }
            $band = $this->band($this->renderDetail($detail));

            self::assertStringContainsString('<a class="media-detail__connection" href="https://example.com/title"', $band);
            self::assertStringContainsString('style="--media-detail-connection: var(--' . $type . ', var(--accent))"', $band);
        }
    }

    /** A type without a color token of its own takes the accent. */
    public function testNewManagerAndServerLinksCarryTheDefaultAccentFallback(): void
    {
        FakeConnectionModule::$descriptors = [
            new ConnectionTypeDescriptor('fakemanager', ConnectionRole::MediaManager, 'Fake Manager', 4321, null, ScanRequests::All, MediaKind::Movie),
            new ConnectionTypeDescriptor('fakenewserver', ConnectionRole::MediaServer, 'Fake Server', 4322, null, ScanRequests::Off),
        ];
        try {
            ConnectionTypes::install([...ConnectionsDefinitions::MODULES, FakeConnectionModule::class]);
            $html = $this->renderDetail([
                'id' => 12,
                'title' => 'Unbranded Example',
                'media_manager_link' => ['label' => 'Fake Manager', 'type' => 'fakemanager', 'url' => 'https://example.com/manager', 'available' => true],
                'fakenewserver_link' => ['label' => 'Fake Server', 'type' => 'fakenewserver', 'url' => 'https://example.com/server', 'available' => true],
            ]);

            foreach (['fakemanager', 'fakenewserver'] as $type) {
                self::assertStringContainsString('style="--media-detail-connection: var(--' . $type . ', var(--accent))"', $html);
            }
        } finally {
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
            FakeConnectionModule::$descriptors = [];
        }
    }

    /** The title commands read their Edit Title entries from the button, in the given order. */
    public function testTheTitleCommandsCarryTheEditTitleConnections(): void
    {
        $connections = [
            ['connection_id' => 1, 'name' => 'Sonarr "Main"', 'type' => 'sonarr'],
            ['connection_id' => 5, 'name' => 'Sonarr 4K', 'type' => 'sonarr'],
        ];

        $html = $this->renderDetail(['id' => 12, 'title' => 'Show', 'kind' => 'series'], titleEditConnections: $connections);
        $none = $this->renderDetail(['id' => 12, 'title' => 'Show', 'kind' => 'series']);

        self::assertSame(1, preg_match('/data-action="title-commands.open"[^>]*data-title-edit-connections="([^"]*)"/', $html, $match));
        self::assertSame($connections, json_decode(html_entity_decode($match[1] ?? '', ENT_QUOTES), true));
        self::assertStringContainsString('data-title-edit-connections="[]"', $none);
    }

    /**
     * The title commands carry where the series' card stands on Episode Matching, which their Edit
     * submenu opens in place of setting the series' order, or the sentence that says why there is
     * none, and a title a media server with episode orders does not hold carries neither.
     */
    public function testTheTitleCommandsCarryThePlaceOfTheSeriesCardOnEpisodeMatching(): void
    {
        $place = \App\Web\Presenters\EpisodeMatchingPlace::of('needs', 'Show "A"', 2020, '10', '');
        $why = \App\Web\Presenters\EpisodeMatchingPlace::of('', 'Show', 2020, '10', '');
        $read = function (string $html): mixed {
            self::assertSame(1, preg_match('/data-action="title-commands.open"[^>]*data-title-episode-matching="([^"]*)"/', $html, $match));

            return json_decode(html_entity_decode($match[1] ?? '', ENT_QUOTES), true);
        };

        // An attribute holds the words alone, so the tooltip's name reads without its mark.
        $plain = array_map(static fn(mixed $value): mixed => is_string($value) ? NameMark::plain($value) : $value, $place->toArray());
        self::assertSame($plain, $read($this->renderDetail(['id' => 12, 'title' => 'Show', 'kind' => 'series'], titleEpisodeOrders: true, titleEpisodeMatching: $place->toArray())));
        self::assertSame(['why' => \App\Web\Presenters\EpisodeMatchingPlace::NOT_LISTED], $read($this->renderDetail(['id' => 12, 'title' => 'Show', 'kind' => 'series'], titleEpisodeOrders: true, titleEpisodeMatching: $why->toArray())));
        self::assertStringNotContainsString('data-title-episode-matching', $this->renderDetail(['id' => 12, 'title' => 'Show', 'kind' => 'series']));
    }

    /** The options button sits before the title commands, so the commands are the outermost tool. */
    public function testTheTitleCommandsAreTheOutermostTool(): void
    {
        $tools = $this->between($this->renderDetail(['id' => 12, 'title' => 'Show', 'kind' => 'series']), 'media-detail__tools', 'media-detail__tabs');

        self::assertLessThan(strpos($tools, 'data-action="title-commands.open"'), strpos($tools, 'data-action="media-panel.toggle-options"'));
    }

    /**
     * The commands' heading counts the title folder's files and the seasons or discs they fall
     * in, and a movie names files alone. The button names the title and its folder.
     */
    public function testTheTitleCommandsCountTheTitlesFolder(): void
    {
        $series = $this->button($this->renderDetail(
            ['id' => 12, 'title' => 'Show', 'kind' => 'series', 'title_path' => '/tv/Show'],
            titleFolderCounts: ['files' => 19, 'volumes' => 2],
        ));
        $album = $this->button($this->renderDetail(
            ['id' => 13, 'title' => 'Destino', 'kind' => 'album', 'title_path' => '/music/Destino'],
            titleFolderCounts: ['files' => 9, 'volumes' => 1],
        ));
        $movie = $this->button($this->renderDetail(
            ['id' => 14, 'title' => 'Film', 'kind' => 'movie', 'title_path' => '/movies/Film'],
            titleFolderCounts: ['files' => 1, 'volumes' => 0],
        ));

        self::assertStringContainsString('data-title-summary="19 files in 2 seasons"', $series);
        self::assertStringContainsString('data-title-file-count="19"', $series);
        self::assertStringContainsString('data-title-name="Show"', $series);
        self::assertStringContainsString('data-title-path="/tv/Show"', $series);
        self::assertStringContainsString('data-title-summary="9 files in 1 disc"', $album);
        self::assertStringContainsString('data-title-summary="1 file"', $movie);
    }

    /** The title folder's library refusal rides on the button, as a folder row of that path would carry it. */
    public function testTheTitleCommandsCarryTheTitleFoldersWriteRefusal(): void
    {
        $detail = ['id' => 12, 'title' => 'Show', 'kind' => 'series', 'title_path' => '/tv/Show'];

        $writable = $this->button($this->renderDetail($detail, writePolicy: FixedWritePolicy::readAndWrite()));
        $readOnly = $this->button($this->renderDetail($detail, writePolicy: FixedWritePolicy::readOnlyUnder(['/tv'])));
        $notWritable = $this->button($this->renderDetail($detail, writePolicy: FixedWritePolicy::notWritableUnder(['/tv'])));

        self::assertStringNotContainsString('data-read-only', $writable);
        self::assertStringContainsString('data-read-only="1"', $readOnly);
        self::assertStringNotContainsString('data-not-writable', $readOnly);
        self::assertStringContainsString('data-read-only="1"', $notWritable);
        self::assertStringContainsString('data-not-writable="1"', $notWritable);
    }

    /** The title commands button's opening tag. */
    private function button(string $html): string
    {
        self::assertSame(1, preg_match('/<button[^>]*data-action="title-commands.open"[^>]*>/', $html, $match));

        return $match[0] ?? '';
    }

    /** Every tab names the pane it opens, and the sheet and every pane render closed. */
    public function testEveryTabControlsAPaneThatRendersClosed(): void
    {
        $html = $this->renderDetail(self::fileWithEverything(), filePanels: self::filePanels());

        self::assertSame(1, preg_match_all('/<div class="media-detail__sheet" id="media-detail-sheet" hidden>/', $html));
        preg_match_all('/data-tab="([a-z]+)"/', $html, $tabs);
        self::assertSame(['overview', 'file', 'tracks', 'members', 'order', 'sources', 'cast', 'tags', 'links'], $tabs[1]);
        foreach ($tabs[1] as $tab) {
            self::assertStringContainsString('aria-controls="media-detail-pane-' . $tab . '"', $html);
            self::assertSame(1, preg_match('/id="media-detail-pane-' . $tab . '" role="tabpanel"[^>]*data-pane="' . $tab . '"[^>]* hidden>/', $html), $tab);
        }
    }

    /**
     * The Tracks pane draws Default in the teal and Forced in the gold, so a track with both
     * flags shows two badges that read apart.
     */
    public function testTheTracksPaneDrawsForcedApartFromDefault(): void
    {
        $panels = self::filePanels();
        $both = new MediaDetailFilePanels(
            videoLabel: $panels->videoLabel,
            audioFormats: $panels->audioFormats,
            subtitleFormats: $panels->subtitleFormats,
            fileRows: $panels->fileRows,
            containerRows: $panels->containerRows,
            videoRows: $panels->videoRows,
            videoTracks: $panels->videoTracks,
            videoTrackCount: $panels->videoTrackCount,
            audioTracks: $panels->audioTracks,
            subtitleTracks: [['label' => '#1 English', 'value' => 'SRT, 11 cues', 'flags' => [TrackFlag::Forced, TrackFlag::Default]]],
        );

        $pane = $this->between($this->renderDetail(self::fileWithEverything(), filePanels: $both), 'id="media-detail-pane-tracks"', 'id="media-detail-pane-members"');

        self::assertStringContainsString('<span class="badge badge--sm badge--accent2">Forced</span><span class="badge badge--sm badge--accent">Default</span>', $pane);
    }

    /**
     * The File pane's Modified and Added are unix epochs, which arrive as strings of digits and
     * are drawn as the instants they are, not parsed as a date and dropped.
     */
    public function testTheFilePaneDrawsItsEpochsAsTimes(): void
    {
        $panels = self::filePanels();
        $dated = new MediaDetailFilePanels(
            videoLabel: $panels->videoLabel,
            audioFormats: $panels->audioFormats,
            subtitleFormats: $panels->subtitleFormats,
            fileRows: [['label' => 'Modified', 'event' => '1700000000'], ['label' => 'Added', 'event' => '1600000000']],
            containerRows: $panels->containerRows,
            videoRows: $panels->videoRows,
            videoTracks: $panels->videoTracks,
            videoTrackCount: $panels->videoTrackCount,
            audioTracks: $panels->audioTracks,
            subtitleTracks: $panels->subtitleTracks,
        );

        $html = $this->renderDetail(self::fileWithEverything(), filePanels: $dated, dateFormatter: new DateFormatter(DateFormatter::FORMAT_ISO));
        $pane = $this->between($html, 'id="media-detail-pane-file"', 'id="media-detail-pane-tracks"');

        self::assertStringContainsString('<dt>Modified</dt><dd><time datetime="2023-11-14T22:13:20Z"', $pane);
        self::assertStringContainsString('<dt>Added</dt><dd><time datetime="2020-09-13T12:26:40Z"', $pane);
    }

    /** A title with no files, no sources and no actors has its Overview and its Tags only. */
    public function testATitleShowsOnlyTheTabsItHasContentFor(): void
    {
        $html = $this->renderDetail(['id' => 12, 'title' => 'Bare', 'kind' => 'movie']);

        preg_match_all('/data-tab="([a-z]+)"/', $html, $tabs);
        self::assertSame(['overview', 'tags'], $tabs[1]);
    }

    /**
     * An episode's Episodes tab counts the series' episodes, and its pane compares the title's
     * files in the episode's library on its first open. Its Columns button comes with the
     * comparison, so the sheet's tool row holds none.
     */
    public function testAnEpisodeComparesItsSeriesEpisodesOnFirstOpen(): void
    {
        $html = $this->renderDetail(self::fileWithEverything() + ['episode_count' => 19, 'library_id' => 3], filePanels: self::filePanels());

        self::assertSame(1, preg_match('/data-tab="members">Episodes\s*<span class="tabs__count" data-band-part="tab-counts">19<\/span>/', $html));
        self::assertSame(1, preg_match('/data-pane="members" data-columns="1" hidden>\s*<div class="media-detail__lazy" data-pane-src="\/partials\/title\/12\/files\?file=7&amp;library=3&amp;kind=series">/', $html));
        self::assertStringNotContainsString('media-panel.toggle-columns', $html);
    }

    /**
     * A series' Order tab holds its .plexmatch line and its episode orders, each fetched on its
     * first open, and nothing that chooses an order, which Metadata Choices and Metadata Matches
     * hold. Its Episodes list holds none of them, and an album and a movie have no Order.
     */
    public function testASeriesHasItsEpisodeOrdersOnTheirOwnTab(): void
    {
        $html = $this->renderDetail(self::fileWithEverything(), filePanels: self::filePanels());
        $file = ['id' => 7, 'title' => 'Album', 'file_path' => '/music/Artist/Album/01.flac', 'media_title_id' => 12];

        $pane = explode('<div class="media-detail__pane', explode('data-pane="order"', $html, 2)[1] ?? '', 2)[0];

        self::assertSame(2, preg_match_all('/data-pane-src="\/partials\/title\/12\/(plexmatch|episode-orders|episode-order)"/', $pane, $parts));
        self::assertSame(['plexmatch', 'episode-orders'], $parts[1]);
        self::assertSame(2, preg_match_all('/data-pane-src="\/partials\/title\/12\/(plexmatch|episode-orders|episode-order)"/', $html));
        self::assertStringNotContainsString('data-tab="order"', $this->renderDetail($file + ['kind' => 'album', 'track_total' => 12]));
        self::assertStringNotContainsString('data-tab="order"', $this->renderDetail($file + ['kind' => 'movie']));
    }

    /** An album's member tab is Tracklist, and a movie has none. */
    public function testAnAlbumHasATracklistAndAMovieHasNoEpisodes(): void
    {
        $file = ['id' => 7, 'title' => 'Album', 'file_path' => '/music/Artist/Album/01.flac', 'media_title_id' => 12];
        $album = $this->renderDetail($file + ['kind' => 'album', 'track_total' => 12]);
        $movie = $this->renderDetail($file + ['kind' => 'movie']);

        self::assertSame(1, preg_match('/data-tab="members">Tracklist\s*<span class="tabs__count" data-band-part="tab-counts">12<\/span>/', $album));
        self::assertStringNotContainsString('data-tab="members"', $movie);
    }

    /**
     * A season folder carries its `S01` code and a season block, and Files and Tracks list and
     * total its files on their first open. Files counts every file, its subtitles and artwork
     * too, and sums the media's size and runtime, and the title's Episodes follow in the same
     * place as on one of its files.
     */
    public function testASeasonFolderShowsItsCodeItsFilesAndTheirTotals(): void
    {
        $season = new MediaFolderSummary('/media/tv/Example/Season 01', 9, 9 * 1073741824, 9 * 2400.0, 1, '2022-02-18', '2022-04-08', 'HEVC 1080p', 'EN EAC3 5.1', '', 'The first season.', 14);
        $html = $this->renderDetail(['id' => 12, 'title' => 'Example', 'kind' => 'series', 'title_path' => '/media/tv/Example'], folderSummary: $season);
        $band = $this->band($html);

        self::assertStringContainsString('<span class="media-detail__code">S01</span>', $band);
        preg_match_all('/data-tab="([a-z]+)"/', $html, $tabs);
        self::assertSame(['overview', 'file', 'tracks', 'members', 'order', 'tags'], $tabs[1]);
        self::assertSame(1, preg_match('/data-tab="file">Files\s*<span class="tabs__count" data-band-part="tab-counts">14<\/span>\s*<span class="tabs__summary" data-band-part="tab-summaries"><span class="parts parts--inline"><span>9[.0-9]* GB<\/span> <span>6h<\/span><\/span><\/span>/u', $html));
        self::assertStringContainsString('<span class="tabs__summary" data-band-part="tab-summaries"><span class="parts parts--inline"><span>HEVC 1080p</span> <span>EN EAC3 5.1</span></span></span>', $html);
        self::assertStringContainsString('data-pane-src="/partials/title/12/files?folder=%2Fmedia%2Ftv%2FExample%2FSeason+01&amp;view=files"', $html);
        self::assertStringContainsString('data-pane-src="/partials/title/12/files?folder=%2Fmedia%2Ftv%2FExample%2FSeason+01&amp;view=totals"', $html);
        self::assertStringContainsString('<h4 class="media-detail__block-title">Season 1</h4>', $html);
        self::assertStringContainsString('<span>9 episodes</span> <span>aired 2022-02-18 to 2022-04-08</span> <span>6h</span>', $html);
        self::assertStringContainsString('The first season.', $html);
    }

    /**
     * The title's own folder spans its seasons, so it has no code and no season block. Files
     * counts its files, and Episodes the title's episodes, which a file of two episodes counts
     * twice, over the title's files in its library.
     */
    public function testTheTitleFolderHasNoSeasonCode(): void
    {
        $title = new MediaFolderSummary('/media/tv/Example', 19, 1, 1.0, null, '', '', '', '');
        $html = $this->renderDetail(['id' => 12, 'title' => 'Example', 'kind' => 'series', 'title_path' => '/media/tv/Example', 'episode_count' => 20], folderSummary: $title);

        self::assertStringNotContainsString('data-copy-text="S01"', $html);
        self::assertStringNotContainsString('media-detail__block-title">Season', $html);
        self::assertSame(1, preg_match('/data-tab="file">Files\s*<span class="tabs__count" data-band-part="tab-counts">19<\/span>/', $html));
        self::assertSame(1, preg_match('/data-tab="members">Episodes\s*<span class="tabs__count" data-band-part="tab-counts">20<\/span>/', $html));
        self::assertSame(1, preg_match('/data-pane="members" data-columns="1" hidden>\s*<div class="media-detail__lazy" data-pane-src="\/partials\/title\/12\/files\?kind=series"/', $html));
    }

    /** A movie's folder has Files and no Episodes, since a movie has none. */
    public function testAMovieFolderKeepsFiles(): void
    {
        $folder = new MediaFolderSummary('/media/movies/Example (2020)', 2, 1, 1.0, null, '', '', '', '');
        $html = $this->renderDetail(['id' => 12, 'title' => 'Example', 'kind' => 'movie', 'title_path' => '/media/movies/Example (2020)'], folderSummary: $folder);

        self::assertSame(1, preg_match('/data-tab="file">Files\s*<span class="tabs__count" data-band-part="tab-counts">2<\/span>/', $html));
        self::assertStringNotContainsString('data-tab="members"', $html);
    }

    /**
     * Tags load on their pane's first open. Their tab has no count, since counting what the
     * pane lists would read every connection's tags on each title the panel opens.
     */
    public function testTagsLoadWhenTheirPaneOpens(): void
    {
        $html = $this->renderDetail(['id' => 12, 'title' => 'Show', 'kind' => 'series']);

        self::assertSame(1, preg_match('/data-pane="tags" hidden>\s*<div class="media-detail__lazy" data-pane-src="\/partials\/title\/12\/tag-groups">/', $html));
        self::assertSame(1, preg_match('/data-tab="tags">Tags\s*<\/button>/', $html));
    }

    /** Cast and the title's details load on their pane's first open, in both views. */
    public function testCastAndTheTitleDetailsLoadWhenTheirPaneOpens(): void
    {
        foreach ([['id' => 12], ['id' => 7, 'file_path' => '/movies/Movie/movie.mkv', 'media_title_id' => 12]] as $shape) {
            $html = $this->renderDetail($shape + ['title' => 'Movie', 'kind' => 'movie', 'cast_count' => 3]);

            self::assertStringContainsString('data-pane-src="/partials/title/12/cast"', $this->between($html, 'data-pane="cast"', 'data-pane="links"'));
            self::assertStringContainsString('data-pane-src="/partials/title/12/details"', $this->between($html, 'data-pane="overview"', '</section>'));
            self::assertStringNotContainsString('hx-get=', $html);
        }

        $loose = $this->renderDetail(['id' => 0, 'title' => 'Loose file', 'cast_count' => 3]);
        self::assertStringNotContainsString('data-pane-src', $loose);
        self::assertStringNotContainsString('data-tab="cast"', $loose);
    }

    /**
     * The band names the title and the location. The counts, the network and the status are
     * in Overview, and the band carries none of them.
     */
    public function testTheBandCarriesNoTitleFactsAndOverviewDoes(): void
    {
        $html = $this->renderDetail([
            'id' => 12,
            'title' => 'Example',
            'title_path' => '/media/tv/Example',
            'kind' => 'series',
            'episode_count' => 48,
            'studio' => 'Netflix',
            'status' => 'ended',
        ]);
        $band = $this->band($html);

        self::assertStringNotContainsString('48 episodes', $html);
        self::assertStringNotContainsString('Netflix', $band);
        self::assertStringNotContainsString('Ended', $band);
        self::assertStringContainsString('<span>Netflix</span> <span>Ended</span>', $this->between($html, 'data-pane="overview"', '</section>'));
    }

    /** A metadata provider's poster shows in the band with no credit of its own. */
    public function testTheBandCreditsNoMetadataProviderForItsArtwork(): void
    {
        $band = $this->band($this->renderDetail([
            'id' => 12, 'title' => 'Example', 'kind' => 'movie',
            'poster' => '/media/12/artwork?type=poster&source=provider',
        ], showPoster: true));

        self::assertStringContainsString('src="/media/12/artwork?type=poster&amp;source=provider"', $band);
        self::assertStringNotContainsString('provider-credit', $band);
    }

    /**
     * The band's bottom right names the sources the title's details came from, in the stored order,
     * each linked to its page where the panel knows one. A series from Sonarr names TheTVDB after it,
     * linked to its site as its terms ask, and the line sits outside the facts.
     */
    public function testTheBandNamesTheSourcesOfTheTitlesDetails(): void
    {
        $band = $this->band($this->renderDetail([
            'id' => 12, 'title' => 'Example', 'kind' => 'series',
            'poster' => '/media/12/artwork?type=poster&source=provider',
            'metadata_sources_json' => '{"sonarr":12,"nfo":2}',
            'media_manager_link' => ['available' => true, 'url' => 'http://sonarr.test/series/example', 'type' => 'sonarr', 'label' => 'Sonarr'],
        ], showPoster: true));

        $line = $this->between($band, 'class="media-detail__metadata-line"', '</p>');
        self::assertSame('Metadata from Sonarr, TheTVDB, and NFO Files', trim((string) preg_replace('/\s+/', ' ', strip_tags('<p ' . $line))));
        self::assertStringContainsString('href="http://sonarr.test/series/example"', $line);
        self::assertStringContainsString('href="https://thetvdb.com"', $line);
        self::assertStringNotContainsString('Metadata from', $this->between($band, 'media-detail__line--facts', 'media-detail__line--location'));
        self::assertSame(3, substr_count($line, 'class="media-detail__metadata-part"'), 'Each name is a part that never wraps inside.');
        self::assertStringContainsString('<span class="media-detail__metadata-word" data-tooltip="The sources this title&#039;s details came from, in the order of how many details each one gave.">Metadata</span> from <a class="provider-credit-link" href="http://sonarr.test/series/example" target="_blank" rel="noopener noreferrer" data-tooltip="Sonarr gave 12 of this title&#039;s details.">Sonarr</a>,</span>', $line);
        self::assertStringContainsString('and <span class="media-detail__metadata-name" data-tooltip="NFO Files gave 2 of this title&#039;s details."><bdi>NFO Files</bdi></span></span>', $line);
        self::assertStringNotContainsString('artwork from', strtolower($band));
    }

    /** A title that stores no source draws no line. */
    public function testATitleThatStoresNoSourceDrawsNoLine(): void
    {
        $html = $this->renderDetail(['id' => 12, 'title' => 'Example', 'kind' => 'movie'], showPoster: true);

        self::assertStringNotContainsString('media-detail__metadata-line', $this->band($html));
        self::assertStringNotContainsString('media-detail__sheet-sources', $html);
    }

    /**
     * The sheet carries the Metadata line too, at its top under the tabs, where it shows as one
     * line while the band has no room for it beside the tabs.
     */
    public function testTheSheetCarriesTheMetadataLineForWhenTheBandHasNoRoom(): void
    {
        $html = $this->renderDetail([
            'id' => 12, 'title' => 'Example', 'kind' => 'series',
            'metadata_sources_json' => '{"sonarr":12,"plex":3}',
            'media_manager_link' => ['available' => true, 'url' => 'http://sonarr.test/series/example', 'type' => 'sonarr', 'label' => 'Sonarr'],
        ], showPoster: true);
        $bandLine = $this->between($this->band($html), 'class="media-detail__metadata-line"', '</p>');
        $sheet = $this->between($html, 'class="media-detail__sheet"', 'data-pane=');

        self::assertStringContainsString('<p class="media-detail__sheet-sources">', $sheet);
        $sheetLine = $this->between($sheet, 'class="media-detail__sheet-sources"', '</p>');
        self::assertSame(
            trim((string) preg_replace('/\s+/', ' ', strip_tags('<p ' . $bandLine))),
            trim((string) preg_replace('/\s+/', ' ', strip_tags('<p ' . $sheetLine))),
        );
        self::assertSame('Metadata from Sonarr, TheTVDB, and Plex', trim((string) preg_replace('/\s+/', ' ', strip_tags('<p ' . $sheetLine))));
    }

    /**
     * An ID longer than 10 characters, such as a Jellyfin item's, shows its first 10 and an
     * ellipsis in Links, and its tooltip and copy button hold the whole ID. A shorter ID shows whole.
     */
    public function testALongIdShowsItsFirstTenCharactersAndCopiesWhole(): void
    {
        $long = 'f7fb5d79583510906d6aaa90d2be9b76';
        $html = $this->renderDetail([
            'id' => 12, 'title' => 'Example', 'kind' => 'series',
            'jellyfin_link' => ['label' => 'Jellyfin', 'type' => 'jellyfin', 'url' => 'https://jellyfin/item', 'available' => true],
            'jellyfin_details' => ['remote_id' => $long, 'section_title' => 'Anime Shows'],
            'plex_link' => ['label' => 'Plex', 'type' => 'plex', 'url' => 'https://plex/item', 'available' => true],
            'plex_details' => ['remote_id' => '1247538', 'section_title' => 'Anime Shows'],
        ]);
        $links = $this->between($html, 'data-pane="links"', '</section>');

        self::assertStringContainsString('<span class="media-detail__id-number media-detail__id-number--cut" data-tooltip="' . $long . '">f7fb5d7958…</span>', $links);
        self::assertStringContainsString('data-copy-text="' . $long . '"', $links);
        self::assertStringContainsString('<span class="media-detail__id-number">1247538</span>', $links);
        self::assertStringNotContainsString('>' . $long . '<', $links);
    }

    /** A season's poster and an episode's still from a provider carry no credit, and TMDB has no data credit. */
    public function testASeasonPosterAndAStillFromAProviderCarryNoCredit(): void
    {
        $band = $this->band($this->renderDetail([
            'id' => 12, 'title' => 'Example', 'kind' => 'series',
            'poster' => '/media/12/artwork?type=poster&season=2&source=provider',
            'poster_fallback' => '/media/12/artwork?type=poster&source=provider',
            'still' => '/media/12/artwork?type=poster&season=2&episode=3&source=provider',
        ], showPoster: true));

        self::assertStringContainsString('season=2&amp;source=provider', $band);
        self::assertStringNotContainsString('provider-credit', $band);
    }

    /** A season's or an episode's poster names the title's poster to fall back to. */
    public function testASeasonsPosterFallsBackToTheTitlesPoster(): void
    {
        $band = $this->band($this->renderDetail([
            'id' => 12, 'title' => 'Example', 'kind' => 'series',
            'poster' => '/media/12/artwork?type=poster&season=2&source=provider',
            'poster_fallback' => '/media/12/artwork?type=poster',
        ], showPoster: true));

        self::assertStringContainsString('src="/media/12/artwork?type=poster&amp;season=2&amp;source=provider"', $band);
        self::assertStringContainsString('data-fallback-src="/media/12/artwork?type=poster"', $band);
    }

    /** The file's facts are in File, its tracks in Tracks, and both tabs summarize them. */
    public function testFileAndTracksHoldTheFileFactsAndSummarizeThemOnTheirTabs(): void
    {
        $html = $this->renderDetail(self::fileWithEverything(), filePanels: self::filePanels());
        $file = $this->between($html, 'data-pane="file"', 'data-pane="tracks"');
        $tracks = $this->between($html, 'data-pane="tracks"', 'data-pane="sources"');

        self::assertStringContainsString('<span class="tabs__summary" data-band-part="tab-summaries"><span class="parts parts--inline"><span>535.74 MB</span> <span>31m</span></span></span>', $html);
        self::assertStringContainsString('<span class="tabs__summary" data-band-part="tab-summaries"><span class="parts parts--inline"><span>HEVC 1080p</span> <span>English EAC3 5.1</span> <span>1 subtitle</span></span></span>', $html);

        self::assertStringContainsString('data-copy-text="S01E01.mkv"', $file);
        self::assertStringContainsString('data-copy-text="/media/tv/Example"', $file);
        self::assertStringContainsString('<dt>Format</dt><dd>Matroska, version 4</dd>', $file);
        self::assertStringContainsString('<b class="stat-tile__value">HEVC 1080p</b><span class="stat-tile__label">Video</span>', $file);

        self::assertSame(3, substr_count($tracks, '<tr data-track-kind='));
        self::assertStringContainsString('data-filter="audio"', $tracks);
        self::assertStringContainsString('EAC3, AAC', $tracks);
        self::assertStringContainsString('>Default</span>', $tracks);
        self::assertStringContainsString('>Forced</span>', $tracks);
        self::assertStringContainsString('data-action="media-panel.edit-tracks" data-file-id="7"', $tracks);
    }

    /**
     * A band chip cuts an ID longer than 10 characters with an ellipsis and holds the whole ID in
     * its tooltip, as Links does, so a 60-character ID leaves room for the title. A short ID shows whole.
     */
    public function testABandChipCutsALongIdAndShowsItWholeOnHover(): void
    {
        $long = str_repeat('tt0123456789', 5);
        $ids = $this->between($this->renderDetail(self::seriesWithLinks($long)), 'data-band-part="ids"', 'media-detail__tabs');

        self::assertStringContainsString('<span class="media-detail__id-number media-detail__id-number--cut" data-band-part="id-numbers" data-tooltip="' . $long . '">tt01234567…</span>', $ids);
        self::assertStringNotContainsString('>' . $long . '<', $ids);
        self::assertStringContainsString('<span class="media-detail__id-number" data-band-part="id-numbers">301824</span>', $ids);
    }

    /**
     * TVDB, TMDB and IMDb are named in text on the band, since a logo at a chip's size does not
     * read, and every site is a row in Links with its logo: a site with an ID of its own under
     * Sites, and one found by another site's ID under Lookups.
     */
    public function testTheBandNamesTheThreeSitesAndLinksListsEverySiteWithItsLogo(): void
    {
        $html = $this->renderDetail(self::seriesWithLinks());
        $ids = $this->between($html, 'data-band-part="ids"', 'media-detail__tabs');
        $links = $this->between($html, 'data-pane="links"', '</section>');

        self::assertStringNotContainsString('data-logo=', $ids);
        self::assertStringContainsString('data-tooltip="Open on TVDB" class="media-detail__id-site">TVDB</a>', $ids);
        self::assertStringContainsString('data-tooltip="Open on IMDb" class="media-detail__id-site">IMDb</a>', $ids);
        self::assertStringContainsString('<span class="media-detail__id-number" data-band-part="id-numbers">', $ids);
        self::assertStringNotContainsString('clipboard.copy', $ids);
        self::assertStringContainsString('data-copy-text="301824"', $links);
        self::assertStringNotContainsString('tvmaze', $ids);

        foreach (['TVDB', 'IMDb', 'TVmaze', 'Trakt', 'MDBList'] as $site) {
            self::assertStringContainsString('>' . $site . '</a>', $links);
        }
        self::assertStringContainsString('data-copy-text="5529"', $links);
        self::assertStringContainsString('<span class="logo media-detail__logo" data-logo="tvdb" aria-hidden="true"></span>', $links);
        self::assertStringContainsString('data-logo="trakt"', $links);
        $lookups = $this->between($links, '>Lookups</h5>', '</section>');
        self::assertStringNotContainsString('>TVmaze</a>', $lookups);
        self::assertStringContainsString('>Trakt</a>', $lookups);
        self::assertStringContainsString('>MDBList</a>', $lookups);
        self::assertStringContainsString('By the TVDB ID', $lookups);
        self::assertStringContainsString('>TVmaze</a>', $this->between($links, '>Sites</h5>', '>Lookups</h5>'));
    }

    /**
     * MusicBrainz links are chips on the band, the site's name and the entity with no ID, and
     * rows in Links with its logo and no ID to copy. The release group has neither.
     */
    public function testMusicBrainzLinksAreBandChipsAndRowsInLinksWithoutTheirIds(): void
    {
        $html = $this->renderDetail([
            'id' => 600,
            'title' => 'An Album',
            'kind' => 'album',
            'musicbrainz_links' => [
                ['entity' => 'release_group', 'label' => 'Release Group', 'url' => 'https://musicbrainz.org/release-group/group-id'],
                ['entity' => 'release', 'label' => 'Release', 'id' => 'release-id', 'url' => 'https://musicbrainz.org/release/release-id'],
                ['entity' => 'artist', 'label' => 'Artist', 'id' => 'artist-id', 'url' => 'https://musicbrainz.org/artist/artist-id'],
            ],
        ]);
        $band = $this->band($html);

        self::assertMatchesRegularExpression('#<a class="media-detail__id" href="https://musicbrainz.org/release/release-id"[^>]*\s+data-tooltip="Open the release on MusicBrainz"><span class="media-detail__id-site">MusicBrainz</span>Release</a>#', $band);
        self::assertStringContainsString('data-logo="musicbrainz"', $html);
        self::assertStringContainsString('data-tooltip="Open the artist on MusicBrainz"', $band);
        self::assertStringContainsString('>MusicBrainz Release</a>', $html);
        self::assertStringNotContainsString('release-id</span>', $html);
        self::assertStringNotContainsString('data-copy-text="release-id"', $html);
        self::assertStringNotContainsString('Release Group', $html);
    }

    /** Every part a band option hides carries the hook the shell hides it by. */
    public function testEveryOptionalBandPartCarriesItsHook(): void
    {
        $html = $this->renderDetail(self::fileWithEverything() + ['rating_imdb' => 8.1], filePanels: self::filePanels());
        $band = $this->band($html);

        foreach (['location-short', 'location-full', 'connections', 'ids', 'id-numbers', 'tab-summaries'] as $part) {
            self::assertStringContainsString('data-band-part="' . $part . '"', $band, $part);
        }
    }

    /**
     * Location Off hides the crumbs and keeps the library's chip, read against the rule
     * media-detail-panel.css hides them by. The chip once carried a hook the rule matched by
     * its prefix, so Off hid the library too.
     */
    public function testLocationOffHidesTheCrumbsAndKeepsTheLibrary(): void
    {
        $css = (string) file_get_contents(__DIR__ . '/../../../../web/assets/css/app/media-detail-panel.css');
        if (preg_match('/\.media-panel-shell\[data-location="off"\] \.media-detail ([^\n]+)/', $css, $rule) !== 1) {
            self::fail('The Location Off rule is missing.');
        }
        preg_match_all('/\[data-band-part(\^?)="([^"]+)"\]/', $rule[1], $hooks, PREG_SET_ORDER);
        self::assertNotSame([], $hooks);
        $hides = static function (string $attributes) use ($hooks): bool {
            if (preg_match('/data-band-part="([^"]+)"/', $attributes, $part) !== 1) {
                return false;
            }
            foreach ($hooks as [, $prefix, $value]) {
                if ($prefix === '^' ? str_starts_with($part[1], $value) : $part[1] === $value) {
                    return true;
                }
            }
            return false;
        };
        $band = $this->band($this->renderDetail(self::fileWithEverything(), filePanels: self::filePanels()));

        if (preg_match('/<span class="media-detail__library"([^>]*)><bdi>TV</', $band, $library) !== 1) {
            self::fail('The library chip is missing.');
        }
        self::assertFalse($hides($library[1]));
        self::assertSame(2, preg_match_all('/<span class="media-detail__location [^"]*"([^>]*)>/', $band, $locations));
        foreach ($locations[1] as $attributes) {
            self::assertTrue($hides($attributes), $attributes);
        }
    }

    /**
     * A library's chip gives way on a narrow band rather than run past its edge: it may shrink
     * and cut its name with an ellipsis, and it carries the whole name as its title. A chip that
     * never shrank pushed a long name out of the band at every width.
     */
    public function testALongLibraryNameIsCutInsideTheBandAndKeptWholeInItsTitle(): void
    {
        $band = $this->band($this->renderDetail(self::fileWithEverything(), filePanels: self::filePanels()));
        self::assertStringContainsString('<span class="media-detail__library" title="TV" data-title-value><bdi>TV</bdi></span>', $band);

        $css = (string) file_get_contents(__DIR__ . '/../../../../web/assets/css/app/media-detail-panel.css');
        preg_match_all('/\n\.media-detail__library \{([^}]*)\}/', $css, $rules);
        $rule = implode('', $rules[1]);
        foreach (['min-width: 0;', 'overflow: hidden;', 'text-overflow: ellipsis;', 'flex-shrink: 1;'] as $declaration) {
            self::assertStringContainsString($declaration, $rule);
        }
    }

    /** A tab's count groups its thousands, as every other count does. */
    public function testATabCountGroupsItsThousands(): void
    {
        $html = $this->renderDetail(self::fileWithEverything() + ['episode_count' => 1417], filePanels: self::filePanels());

        self::assertSame(1, preg_match('/data-tab="members">Episodes\s*<span class="tabs__count" data-band-part="tab-counts">1,417<\/span>/', $html));
    }

    /**
     * The band is replaced whole on every row, which a live region never announces, so one
     * spoke only the panes loading inside it.
     */
    public function testTheBandIsNotALiveRegion(): void
    {
        $html = $this->renderDetail(self::fileWithEverything(), filePanels: self::filePanels());

        self::assertStringContainsString('<section class="media-detail"', $html);
        self::assertStringNotContainsString('aria-live', $html);
    }

    /**
     * The title and the folder each copy themselves. The episode code is plain text, which a
     * double click selects whole, so it takes no button.
     */
    public function testTheBandCopiesTheTitleAndTheFolder(): void
    {
        $band = $this->band($this->renderDetail(self::fileWithEverything(), filePanels: self::filePanels()));

        self::assertStringContainsString('data-copy-text="Example"', $band);
        self::assertStringContainsString('<span class="media-detail__code">S01E01</span>', $band);
        self::assertStringNotContainsString('data-copy-text="S01E01"', $band);
        self::assertStringContainsString('data-copy-text="/media/tv/Example"', $band);
        self::assertSame(substr_count($band, '<span class="copy-slot'), substr_count($band, 'data-action="clipboard.copy"'));
    }

    public function testPlexAgentGuidsAreDroppedFromTheIdentityRows(): void
    {
        // The native plex:// GUIDs are internal handles and add no value; legacy
        // agent GUIDs (com.plexapp.agents...) are still shown.
        $html = $this->renderDetail([
            'id' => 14,
            'title' => 'GUID Example',
            'kind' => 'movie',
            'plex_link' => ['label' => 'Plex', 'type' => 'plex', 'url' => 'https://plex/t', 'available' => true],
            'plex_details' => ['section_title' => 'Movies', 'title' => 'A Movie', 'guid' => 'plex://movie/abc-123'],
        ]);

        self::assertStringNotContainsString('plex://movie/abc-123', $html);
        self::assertStringNotContainsString('<dt>GUID</dt>', $html);
    }

    /** Each server's body uses its item label and filters only its own internal GUIDs. */
    public function testEachMediaServerUsesItsOwnItemWordingAndGuidVisibility(): void
    {
        foreach (['plex' => 'Rating Key', 'jellyfin' => 'Item ID'] as $type => $label) {
            $html = $this->renderDetail([
                'id' => 14,
                'title' => 'Server Identity Example',
                'kind' => 'movie',
                $type . '_link' => ['label' => ucfirst($type), 'type' => $type, 'url' => 'https://example.com/item', 'available' => true],
                $type . '_details' => ['remote_id' => '12345', 'guid' => 'PLEX://movie/abc'],
            ]);

            self::assertStringContainsString('<dt>' . $label . '</dt>', $html);
            self::assertStringContainsString('12345', $html);
            if ($type === 'plex') {
                self::assertStringNotContainsString('PLEX://movie/abc', $html);
                self::assertStringNotContainsString('<dt>GUID</dt>', $html);
                continue;
            }
            self::assertStringContainsString('PLEX://movie/abc', $html);
            self::assertStringContainsString('<dt>GUID</dt>', $html);
        }
    }

    /** A server's source names its own episode order and the ids it sends for each episode of the file. */
    public function testAMediaServersSourceShowsItsEpisodeOrderAndTheFilesEpisodeIds(): void
    {
        $html = $this->renderDetail([
            'id' => 16,
            'title' => 'Episode Ids Example',
            'kind' => 'series',
            'plex_link' => ['label' => 'Plex', 'type' => 'plex', 'url' => 'https://plex/t', 'available' => true],
            'plex_details' => ['title' => 'A Show', 'episode_order' => 'The Movie Database (Seasons)'],
            'entries' => [
                ['volume' => 1, 'number' => 1, 'server_ids' => ['plex' => ['tvdb_id' => 202, 'tmdb_id' => 101, 'imdb_id' => 'tt303']]],
                ['volume' => 1, 'number' => 2, 'server_ids' => ['plex' => ['tvdb_id' => null, 'tmdb_id' => 102, 'imdb_id' => ''], 'emby' => ['tvdb_id' => 999, 'tmdb_id' => null, 'imdb_id' => '']]],
            ],
        ]);

        foreach (['Episode Order' => 'The Movie Database (Seasons)', 'Episode TVDB ID' => '202', 'Episode TMDB ID' => '101, 102', 'Episode IMDb ID' => 'tt303'] as $label => $value) {
            self::assertMatchesRegularExpression('~<dt>' . $label . '</dt>\s*<dd[^>]*>\s*' . preg_quote($value, '~') . '\s*</dd>~', $html);
        }
        self::assertStringNotContainsString('999', $html, 'Each source shows its own server.');
    }

    public function testPlexLegacyAgentGuidsAreKept(): void
    {
        $html = $this->renderDetail([
            'id' => 15,
            'title' => 'Legacy GUID Example',
            'kind' => 'movie',
            'plex_link' => ['label' => 'Plex', 'type' => 'plex', 'url' => 'https://plex/t', 'available' => true],
            'plex_details' => ['section_title' => 'Movies', 'title' => 'A Movie', 'guid' => 'com.plexapp.agents.imdb://tt1234567?lang=en'],
        ]);

        self::assertStringContainsString('com.plexapp.agents.imdb://tt1234567?lang=en', $html);
    }

    /**
     * Overview shows one source's overview at a time, the first one first, with a switch
     * between them that names each source.
     */
    public function testOverviewSwitchesBetweenTheSourcesOverviews(): void
    {
        $overview = $this->between($this->renderDetail([
            'id' => 13,
            'title' => 'Panel Headline Title',
            'kind' => 'movie',
            'media_manager_link' => ['label' => 'Radarr', 'type' => 'radarr', 'url' => 'https://radarr/t', 'available' => true],
            'plex_link' => ['label' => 'Plex', 'type' => 'plex', 'url' => 'https://plex/t', 'available' => true],
            'media_manager_details' => ['title' => 'The Radarr Title', 'summary' => 'The Radarr summary.'],
            'plex_details' => ['title' => 'The Plex Title', 'summary' => 'The Plex summary.'],
        ]), 'data-pane="overview"', 'data-pane="sources"');

        self::assertStringContainsString('data-action="media-panel.overview-source" data-source="radarr">Radarr</button>', $overview);
        self::assertStringContainsString('data-action="media-panel.overview-source" data-source="plex">Plex</button>', $overview);
        self::assertStringContainsString('data-overview-source="radarr">The Radarr summary.</p>', $overview);
        self::assertStringContainsString('data-overview-source="plex" hidden>The Plex summary.</p>', $overview);
    }

    /** The overview the merge picked is the one shown, and one no listed source holds is named Merged. */
    public function testTheMergedOverviewIsTheOneShown(): void
    {
        $detail = [
            'id' => 13,
            'title' => 'Panel Headline Title',
            'kind' => 'movie',
            'media_manager_link' => ['label' => 'Radarr', 'type' => 'radarr', 'url' => 'https://radarr/t', 'available' => true],
            'plex_link' => ['label' => 'Plex', 'type' => 'plex', 'url' => 'https://plex/t', 'available' => true],
            'media_manager_details' => ['title' => 'The Radarr Title', 'summary' => 'The Radarr summary.'],
            'plex_details' => ['title' => 'The Plex Title', 'summary' => 'The Plex summary.'],
        ];

        $overview = $this->between($this->renderDetail(['summary' => 'The Plex summary.'] + $detail), 'data-pane="overview"', 'data-pane="sources"');
        self::assertStringContainsString('data-overview-source="plex">The Plex summary.</p>', $overview);
        self::assertStringContainsString('data-overview-source="radarr" hidden>The Radarr summary.</p>', $overview);

        $overview = $this->between($this->renderDetail(['summary' => 'An unlisted source.'] + $detail), 'data-pane="overview"', 'data-pane="sources"');
        self::assertStringContainsString('data-source="merged">Merged</button>', $overview);
        self::assertStringContainsString('data-overview-source="merged">An unlisted source.</p>', $overview);
        self::assertStringContainsString('data-overview-source="radarr" hidden>', $overview);
    }

    /**
     * A source whose connection is off keeps its place on the Sources tab and the Overview, and says
     * there that Tabularr does not use its values, while a source whose connection is on says nothing.
     */
    public function testASourceWhoseConnectionIsOffSaysItsValuesAreNotUsed(): void
    {
        $line = 'This connection is turned off, so its values are not used.';
        $detail = [
            'id' => 13,
            'title' => 'Panel Headline Title',
            'kind' => 'series',
            'media_manager_link' => ['label' => 'Sonarr', 'type' => 'sonarr', 'url' => 'https://sonarr/t', 'available' => true],
            'plex_link' => ['label' => 'Plex', 'type' => 'plex', 'url' => 'https://plex/t', 'available' => true],
            'media_manager_details' => ['title' => 'The Sonarr Title', 'summary' => 'The Sonarr summary.', 'connection_in_use' => false],
            'plex_details' => ['title' => 'The Plex Title', 'connection_in_use' => true],
            'metadata_providers' => [[
                'type' => 'themoviedb', 'label' => 'TMDB', 'logo' => 'tmdb', 'url' => 'https://www.themoviedb.org/tv/1',
                'details' => ['connection_name' => 'TMDB', 'provider_id' => '1', 'title' => 'The TMDB Title', 'connection_in_use' => false],
            ]],
        ];
        $html = $this->renderDetail($detail);
        $sources = $this->between($html, 'data-pane="sources"', 'data-source-body="differences"');

        self::assertSame(2, substr_count($sources, $line), 'Sonarr and TMDB say it, and Plex does not.');
        self::assertSame(2, substr_count($sources, '<span class="media-detail__note">Turned Off</span>'));
        self::assertStringContainsString($line, $this->between($sources, 'data-source-body="sonarr"', 'data-source-body="plex"'));
        self::assertStringNotContainsString($line, $this->between($sources, 'data-source-body="plex"', 'data-source-body="tmdb"'));

        $overview = $this->between($html, 'data-pane="overview"', 'data-pane="sources"');
        self::assertStringContainsString('data-action="media-panel.overview-source" data-source="sonarr">Sonarr</button>', $overview, 'The one overview names its source, because its connection is off.');
        self::assertMatchesRegularExpression('~data-overview-source="sonarr">The Sonarr summary\.</p>\s*(?:<\?php.*?\?>\s*)?<div data-overview-source="sonarr"><div class="media-detail__source-lines"><div class="media-detail__source-line">.*' . preg_quote($line, '~') . '~s', $overview);
        self::assertDoesNotMatchRegularExpression('~class="media-detail__source-lines?"[^>]*hidden~', $overview, 'A class that sets its display never carries `hidden`, which it would override.');

        $detail['media_manager_details']['connection_in_use'] = true;
        $detail['metadata_providers'][0]['details']['connection_in_use'] = true;
        self::assertStringNotContainsString($line, $this->renderDetail($detail), 'Turned on again, no source says it.');
    }

    /** What the app locked of a series or a movie is asked for under each media server that may hold it, and under nothing else. */
    public function testASeriesMediaServersSayWhatTheAppLockedThere(): void
    {
        $detail = [
            'id' => 10,
            'media_title_id' => 12,
            'title' => 'Lanternfish',
            'media_manager_link' => ['label' => 'Sonarr', 'type' => 'sonarr', 'url' => 'https://sonarr/series/a', 'available' => true],
            'plex_link' => ['label' => 'Plex', 'type' => 'plex', 'url' => 'https://plex/web/details', 'available' => true],
            'media_manager_details' => ['connection_name' => 'Sonarr', 'title' => 'Lanternfish'],
            'plex_details' => ['section_title' => 'TV', 'remote_id' => '900', 'title' => 'Lanternfish'],
        ];
        $series = $this->between($this->renderDetail($detail + ['kind' => 'series']), 'data-pane="sources"', 'data-pane="tags"');

        self::assertSame(1, substr_count($series, '/metadata-locks?source='));
        self::assertStringContainsString('data-pane-src="/partials/title/10/metadata-locks?source=plex"', $this->between($series, 'data-source-body="plex"', '</dl>'));
        $movie = $this->between($this->renderDetail(['media_manager_link' => ['label' => 'Radarr', 'type' => 'radarr', 'url' => 'https://radarr/movie/a', 'available' => true]] + $detail + ['kind' => 'movie']), 'data-pane="sources"', 'data-pane="tags"');
        self::assertStringContainsString('data-pane-src="/partials/title/10/metadata-locks?source=plex"', $this->between($movie, 'data-source-body="plex"', '</dl>'), 'A movie holds its own locks.');
        self::assertStringNotContainsString('/metadata-locks', $this->renderDetail($detail + ['kind' => 'music']));
    }

    /**
     * Sources shows one source at a time, the first one first, and Where They Differ holds
     * the fields the sources disagree on. A source that disagrees says how many fields.
     */
    public function testSourcesShowsOneSourceAtATimeAndWhereTheyDiffer(): void
    {
        $sources = $this->between($this->renderDetail([
            'id' => 10,
            'title' => 'Source-rich Example',
            'kind' => 'movie',
            'media_manager_link' => ['label' => 'Radarr', 'type' => 'radarr', 'url' => 'https://radarr/title/example', 'available' => true],
            'plex_link' => ['label' => 'Plex', 'type' => 'plex', 'url' => 'https://plex/web/details', 'available' => true],
            'media_manager_details' => [
                'connection_name' => 'Radarr Main',
                'title' => 'Example',
                'quality_profile' => 'Ultra-HD',
                'certification' => 'PG-13',
                'genres' => '["Drama","Mystery"]',
                'tag_labels' => ['Keep forever'],
            ],
            'plex_details' => [
                'section_title' => 'Movies',
                'remote_id' => '12345',
                'title' => 'Example',
                'content_rating' => 'R',
                'collections' => '["Example Collection"]',
            ],
        ]), 'data-pane="sources"', 'data-pane="links"');

        self::assertStringContainsString('<div data-source-body="radarr">', $sources);
        self::assertStringContainsString('<div data-source-body="plex" hidden>', $sources);
        self::assertStringContainsString('<div data-source-body="differences" data-show-every="0" hidden>', $sources);
        self::assertStringContainsString('Ultra-HD', $sources);
        self::assertStringContainsString('Keep forever', $sources);
        self::assertStringContainsString('Example Collection', $sources);
        self::assertStringContainsString('<dt>Rating Key</dt>', $sources);
        self::assertStringContainsString('>1 of 7 fields differ<', $sources);
        self::assertStringContainsString('<td class="media-detail__muted">Title</td>', $this->between($sources, '<tr data-same="1">', '</tr>'));
        self::assertStringContainsString('</i> Open in Radarr', $sources);
        // Two sources that disagree are a tie, and neither is the odd one.
        self::assertStringNotContainsString('media-detail__odd', $sources);
    }

    /**
     * A metadata provider is one more source after the media servers, with a link to the
     * title's page on its site, its match and its lists, and it joins Where They Differ.
     */
    public function testAMetadataProviderIsASourceWithALinkToItsPage(): void
    {
        $sources = $this->between($this->renderDetail([
            'id' => 10,
            'title' => 'Example',
            'kind' => 'movie',
            'media_manager_link' => ['label' => 'Radarr', 'type' => 'radarr', 'url' => 'https://radarr/title/example', 'available' => true],
            'media_manager_details' => ['title' => 'Example', 'year' => 2010],
            'metadata_providers' => [[
                'type' => 'themoviedb',
                'label' => 'TMDB',
                'logo' => 'tmdb',
                'url' => 'https://www.themoviedb.org/movie/603',
                'details' => [
                    'connection_name' => 'TMDB',
                    'provider_id' => '603',
                    'tmdb_id' => '603',
                    'status' => 'released',
                    'match_method' => 'Source ID',
                    'match_source' => 'Radarr',
                    'id_conflict' => true,
                    'id_conflict_note' => 'Sources disagree on the ID. Radarr names 60.',
                    'title' => 'Example',
                    'year' => 2011,
                    'genres' => ['Drama', 'Science Fiction'],
                    'episodes_at_number' => null,
                ],
            ]],
        ]), 'data-pane="sources"', 'data-pane="links"');

        self::assertStringContainsString('data-action="media-panel.source" data-source="tmdb">', $sources);
        self::assertStringContainsString('<div data-source-body="tmdb" hidden>', $sources);
        self::assertStringContainsString('<a href="https://www.themoviedb.org/movie/603"', $sources);
        self::assertStringContainsString('</i> Open in TMDB', $sources);
        self::assertSame(1, substr_count($sources, '<dt>TMDB ID</dt><dd>603</dd>'));
        self::assertStringContainsString('<dt>Status</dt><dd>Released</dd>', $sources);
        self::assertStringContainsString('<dt>Match Method</dt><dd>Source ID from Radarr</dd>', $sources);
        self::assertStringContainsString('<dt>ID Conflict</dt><dd>Sources disagree on the ID. Radarr names 60.</dd>', $sources);
        self::assertStringContainsString('<span class="badge badge--sm badge--wrap">Science Fiction</span>', $sources);
        self::assertStringNotContainsString('<dt>Episodes</dt>', $sources);
        self::assertSame(1, preg_match('#Year</td>\s*<td>2010</td>\s*<td>2011</td>#', $sources));
    }

    public function testAnNfoFilesIdASourceContradictsIsShownInThatSource(): void
    {
        $sources = $this->between($this->renderDetail([
            'id' => 10,
            'title' => 'Example',
            'kind' => 'movie',
            'media_manager_link' => ['label' => 'Radarr', 'type' => 'radarr', 'url' => 'https://radarr/title/example', 'available' => true],
            'media_manager_details' => ['title' => 'Example'],
            'plex_link' => ['label' => 'Plex', 'type' => 'plex', 'url' => 'https://plex/example', 'available' => true],
            'plex_details' => ['title' => 'Example'],
            'nfo' => ['lines' => [], 'file' => ['name' => 'movie.nfo', 'read_at' => '', 'media_file_id' => 0], 'details' => ['title' => 'Example']],
            'nfo_id_conflicts' => ['servarr' => 'Radarr line.', 'plex' => 'Plex line.', 'folder' => 'Folder line.'],
        ]), 'data-pane="sources"', 'data-pane="links"');

        self::assertSame(1, preg_match('#data-source-body="radarr".*<dt>ID Conflict</dt><dd>Radarr line\.</dd>.*data-source-body="plex".*<dt>ID Conflict</dt><dd>Plex line\.</dd>.*data-source-body="nfo".*<dt>ID Conflict</dt><dd>Folder line\.</dd>#s', $sources));
    }

    /** A provider's plot is one of the overviews, and its source says what it was asked with. */
    public function testAProvidersPlotIsAnOverviewAndItsSourceSaysWhatItWasAskedWith(): void
    {
        $html = $this->renderDetail([
            'id' => 10,
            'title' => 'Example',
            'kind' => 'movie',
            'metadata_providers' => [[
                'type' => 'themoviedb',
                'label' => 'TMDB',
                'logo' => 'tmdb',
                'url' => 'https://www.themoviedb.org/movie/603',
                'details' => ['provider_id' => '603', 'title' => 'Example', 'summary' => 'A heist goes wrong.', 'collection' => 'Heist Collection', 'asked_language' => 'es-ES', 'asked_country' => 'ES', 'own_key' => false, 'match_score' => 0.888888888888889],
            ]],
        ]);

        self::assertMatchesRegularExpression('#data-overview-source="tmdb"[^>]*>A heist goes wrong\.</p>#', $html);
        self::assertStringContainsString('<dt>Requested Language</dt><dd>es-ES</dd>', $html);
        self::assertStringContainsString('<dt>Requested Country</dt><dd>ES</dd>', $html);
        self::assertStringContainsString('<dt>Collection</dt><dd>Heist Collection</dd>', $html);
        self::assertStringContainsString('<dt>API Key</dt><dd>The one that comes with Tabularr</dd>', $html);
        // A match score is a number from 0 to 1, not a rating out of 10.
        self::assertStringContainsString('<dt>Match Score</dt><dd>0.89</dd>', $html);
    }

    /**
     * A provider's source shows the facts it keeps and its Details under its own name, in the
     * panel's facts, lists, and badges, and a long list shows its first values with the rest
     * behind a Show More.
     */
    public function testAProvidersSourceShowsItsFactsAndItsDetails(): void
    {
        $keywords = array_map(static fn(int $n): string => 'keyword ' . $n, range(1, 60));
        $sources = $this->between($this->renderDetail([
            'id' => 10,
            'title' => 'Example',
            'kind' => 'series',
            'metadata_providers' => [[
                'type' => 'themoviedb',
                'label' => 'TMDB',
                'logo' => 'tmdb',
                'url' => 'https://www.themoviedb.org/tv/9',
                'details' => [
                    'provider_id' => '9', 'title' => 'Example',
                    'facts' => [['label' => 'Vote Count', 'value' => '2,535'], ['label' => 'Next Episode', 'value' => 'S05E02']],
                    'fact_ids' => [['label' => 'Wikidata ID', 'value' => 'Q123']],
                    'fact_lists' => [['label' => 'Networks', 'values' => ['HBO', 'BBC One']]],
                    'detail_lists' => [['label' => 'Keywords', 'values' => $keywords], ['label' => 'Other Names', 'values' => ['Le Club']]],
                    'links' => [['label' => 'Homepage', 'url' => 'https://example.com/show'], ['label' => 'Facebook', 'url' => 'https://facebook.com/show']],
                ],
            ]],
        ]), 'data-pane="sources"', 'data-pane="links"');

        self::assertStringContainsString('<dt>Vote Count</dt><dd>2,535</dd>', $sources);
        self::assertStringContainsString('<dt>Next Episode</dt><dd>S05E02</dd>', $sources);
        self::assertStringContainsString('<dt>Wikidata ID</dt><dd>Q123</dd>', $sources);
        self::assertMatchesRegularExpression('#Networks</span>\s*<span class="badge badge--sm badge--wrap">HBO</span><span class="badge badge--sm badge--wrap">BBC One</span>#', $sources);
        self::assertMatchesRegularExpression('#Keywords</span>.*keyword 20</span>\s*<details class="media-detail__name-more"><summary>Show 40 More</summary>\s*<span class="badge badge--sm badge--wrap">keyword 21</span>#s', $sources);
        self::assertStringContainsString('<span class="badge badge--sm badge--wrap">Le Club</span>', $sources);
        self::assertStringNotContainsString('Le Club</span><details', $sources);
        self::assertMatchesRegularExpression('#Links</span>\s*<a class="[^"]*" href="https://example\.com/show" target="_blank" rel="noreferrer noopener">Homepage</a>#', $sources);
        self::assertStringContainsString('href="https://facebook.com/show" target="_blank" rel="noreferrer noopener">Facebook</a>', $sources);
    }

    /**
     * TheTVDB's trailers are links that open in a new tab, as the source's other links do. A
     * trailer whose address is no web address is never a link.
     */
    public function testAProvidersTrailersAreLinksThatOpenInANewTab(): void
    {
        $sources = $this->between($this->renderDetail([
            'id' => 10,
            'title' => 'Example',
            'kind' => 'series',
            'metadata_providers' => [[
                'type' => 'thetvdb',
                'label' => 'TheTVDB',
                'logo' => 'tvdb',
                'url' => 'https://thetvdb.com/series/example',
                'details' => [
                    'provider_id' => '9', 'title' => 'Example',
                    'trailers' => [
                        ['label' => 'Official Trailer (eng)', 'url' => 'https://www.youtube.com/watch?v=abc123'],
                        ['label' => 'Broken', 'url' => 'javascript:alert(1)'],
                        ['label' => 'Old Trailer: ftp://example.com/old.mp4', 'url' => ''],
                    ],
                ],
            ]],
        ]), 'data-pane="sources"', 'data-pane="links"');

        self::assertMatchesRegularExpression('#Trailers</span>\s*<a class="btn btn--link btn--xs" href="https://www\.youtube\.com/watch\?v=abc123" target="_blank" rel="noreferrer noopener">Official Trailer \(eng\)</a>#', $sources);
        self::assertStringNotContainsString('javascript:', $sources);
        self::assertStringNotContainsString('>Broken<', $sources);
        // A trailer with no web address stays text in the same list, so the tab has one Trailers list.
        self::assertMatchesRegularExpression('#Official Trailer \(eng\)</a><span class="badge[^"]*"[^>]*>Old Trailer: ftp://example\.com/old\.mp4</span>#', $sources);
        self::assertSame(1, substr_count($sources, '>Trailers</span>'));
    }

    /** Where They Differ marks the value fewer sources hold than the one most hold. */
    public function testWhereTheyDifferMarksTheValueMostSourcesDoNotHold(): void
    {
        $sources = $this->between($this->renderDetail([
            'id' => 10,
            'title' => 'Example',
            'kind' => 'movie',
            'media_manager_link' => ['label' => 'Radarr', 'type' => 'radarr', 'url' => 'https://radarr/title/example', 'available' => true],
            'plex_link' => ['label' => 'Plex', 'type' => 'plex', 'url' => 'https://plex/web/details', 'available' => true],
            'jellyfin_link' => ['label' => 'Jellyfin', 'type' => 'jellyfin', 'url' => 'https://jellyfin/details', 'available' => true],
            'media_manager_details' => ['title' => 'Example', 'certification' => 'PG-13'],
            'plex_details' => ['title' => 'Example', 'content_rating' => 'R'],
            'jellyfin_details' => ['title' => 'Example', 'content_rating' => 'R'],
        ]), 'data-source-body="differences"', 'data-pane="links"');

        self::assertSame(1, preg_match('#Content Rating</td>\s*<td class="media-detail__odd">PG-13</td>\s*<td>R</td>\s*<td>R</td>#', $sources));
    }

    public function testMediaManagerIdentityListsTheAlternateTitlesWithTheOtherNames(): void
    {
        $html = $this->renderDetail([
            'id' => 17,
            'title' => 'Variant Example',
            'kind' => 'movie',
            'media_manager_link' => ['label' => 'Radarr', 'type' => 'radarr', 'url' => 'https://radarr/t', 'available' => true],
            'media_manager_details' => [
                'connection_name' => 'Radarr Main',
                'title' => '[REC]³ Genesis',
                'sort_title' => 'rec genesis',
                'original_title' => '[REC]³ Génesis',
                'title_slug' => 'rec-genesis-2012',
                'names' => json_encode([
                    ['kind' => 'original', 'language' => null, 'name' => '[REC]³ Génesis'],
                    ['kind' => 'alternate', 'language' => null, 'name' => 'Репортаж Бытие'],
                    ['kind' => 'alternate', 'language' => null, 'name' => '[REC]³ Diriliş'],
                    ['kind' => 'translation', 'language' => 'Japanese', 'name' => 'REC レック3 ジェネシス'],
                ], JSON_THROW_ON_ERROR),
                'episode_order_name' => 'DVD Order',
                'metadata_language' => 'English',
            ],
        ]);

        foreach (['Radarr Title', 'Sort Title', 'Original Title', 'Alternate Titles', 'Translated Titles', 'Title Slug', 'Episode Order', 'Metadata Language'] as $label) {
            self::assertStringContainsString('<dt>' . $label . '</dt>', $html);
        }
        self::assertStringContainsString('<dd><div class="media-detail__name-lines"><span class="media-detail__name-line">Репортаж Бытие</span><span class="media-detail__name-line">[REC]³ Diriliş</span></div></dd>', $html);
        self::assertStringContainsString('<span class="media-detail__name-line">Japanese: REC レック3 ジェネシス</span></div></dd>', $html);
        self::assertSame(1, preg_match('/class="chip-tooltip-host media-detail__aka".*?<span class="media-detail__aka-name"><bdi>Репортаж Бытие<\/bdi><\/span>\s*<span class="media-detail__aka-name"><bdi>\[REC\]³ Diriliş<\/bdi><\/span>/su', $this->band($html)));

        $originalPos = strpos($html, '<dt>Original Title</dt>');
        $alternatePos = strpos($html, '<dt>Alternate Titles</dt>');
        $slugPos = strpos($html, '<dt>Title Slug</dt>');
        self::assertIsInt($originalPos);
        self::assertIsInt($alternatePos);
        self::assertIsInt($slugPos);
        self::assertLessThan($alternatePos, $originalPos);
        self::assertLessThan($slugPos, $alternatePos);
    }

    /** Past five names, the rest wait behind Show N More. */
    public function testALongListOfNamesShowsFiveAndKeepsTheRestBehindShowMore(): void
    {
        $names = [];
        foreach (range(1, 8) as $number) {
            $names[] = ['kind' => 'alternate', 'language' => null, 'name' => 'Name ' . $number];
        }
        $html = $this->renderDetail([
            'id' => 17,
            'title' => 'Variant Example',
            'kind' => 'movie',
            'media_manager_link' => ['label' => 'Radarr', 'type' => 'radarr', 'url' => 'https://radarr/t', 'available' => true],
            'media_manager_details' => ['title' => 'Variant Example', 'names' => json_encode($names, JSON_THROW_ON_ERROR)],
        ]);

        self::assertSame(1, preg_match('/<span class="media-detail__name-line">Name 5<\/span><details class="media-detail__name-more"><summary>Show 3 More<\/summary><span class="media-detail__name-line">Name 6<\/span>/', $html));
    }

    public function testATitleWithNoAlternateTitlesHasNoIconForThem(): void
    {
        $html = $this->renderDetail(['id' => 17, 'title' => 'Plain Example', 'kind' => 'movie']);

        self::assertStringNotContainsString('media-detail__aka', $html);
    }

    public function testMediaManagerIdentityIsOmittedWhenTheSourceKnowsNoTitleVariants(): void
    {
        $html = $this->renderDetail([
            'id' => 18,
            'title' => 'Bare Example',
            'kind' => 'movie',
            'media_manager_link' => ['label' => 'Radarr', 'type' => 'radarr', 'url' => 'https://radarr/t', 'available' => true],
            'media_manager_details' => ['connection_name' => 'Radarr Main', 'quality_profile' => 'HD', 'names' => '[]'],
        ]);

        self::assertStringNotContainsString('Alternate titles', $html);
        self::assertStringNotContainsString('Translated titles', $html);
    }

    public function testConnectionTagsKeepTheZeroLabel(): void
    {
        $html = $this->renderDetail([
            'id' => 10,
            'title' => 'Example',
            'media_manager_link' => ['label' => 'Radarr', 'type' => 'radarr', 'url' => 'https://radarr/title/example', 'available' => true],
            'media_manager_details' => ['tag_labels' => ['', '0', ' Keep forever ']],
        ]);

        self::assertStringContainsString('<span class="badge badge--sm badge--wrap">0</span>', $html);
        self::assertStringContainsString('<span class="badge badge--sm badge--wrap">Keep forever</span>', $html);
    }

    /** A title in Plex, Jellyfin and Emby links to all three, in that order. */
    public function testEveryLinkedMediaServerIsALinkAndASource(): void
    {
        $html = $this->renderDetail([
            'id' => 20,
            'title' => 'Three Server Example',
            'kind' => 'movie',
            'plex_link' => ['label' => 'Plex', 'type' => 'plex', 'url' => 'https://plex/t', 'available' => true],
            'plex_details' => ['section_title' => 'Movies', 'title' => 'Plex Name', 'remote_id' => '12345'],
            'jellyfin_link' => ['label' => 'Jellyfin', 'type' => 'jellyfin', 'url' => 'http://jf:8096/web/index.html#/details?id=0769d0280f1284aa2b709a34b4ab861f', 'available' => true],
            'jellyfin_details' => ['section_title' => 'Films', 'title' => 'Jellyfin Name', 'remote_id' => '0769d0280f1284aa2b709a34b4ab861f'],
            'emby_link' => ['label' => 'Emby', 'type' => 'emby', 'url' => 'http://emby:8097/web/index.html#!/item?id=87555', 'available' => true],
            'emby_details' => ['section_title' => 'TV shows', 'title' => 'Emby Name', 'remote_id' => '87555'],
        ]);
        $band = $this->band($html);

        self::assertSame(3, substr_count($band, '<a class="media-detail__connection"'));
        // One per server, and Where They Differ.
        self::assertSame(4, substr_count($html, 'data-action="media-panel.source" data-source="'));
        self::assertStringContainsString('<dt>Jellyfin Title</dt>', $html);
        self::assertStringContainsString('<dt>Emby Title</dt>', $html);
        self::assertStringContainsString('<dt>Item ID</dt>', $html);
        // The 32-character hex item id survives intact. A numeric cast would zero it.
        self::assertStringContainsString('0769d0280f1284aa2b709a34b4ab861f', $html);
        self::assertLessThan(strpos($band, 'var(--jellyfin'), strpos($band, 'var(--plex'));
        self::assertLessThan(strpos($band, 'var(--emby'), strpos($band, 'var(--jellyfin'));
    }

    /**
     * A rating's logo sits on its brand's own dark ground and draws its file for a dark ground in
     * either theme, so each mark looks the same in the light and the dark theme. Plex's mark, a
     * dark square, vanished into the dark theme's tile, and Sonarr's and Jellyfin's took another
     * file in each theme. A scale with no logo keeps the star, on no ground.
     */
    public function testEachRatingLogoSitsOnItsBrandsGroundInEitherTheme(): void
    {
        $html = $this->renderDetail([
            'id' => 22,
            'title' => 'Rated Example',
            'kind' => 'movie',
            'plex_link' => ['label' => 'Plex', 'type' => 'plex', 'url' => 'https://plex/t', 'available' => true],
            'plex_details' => ['section_title' => 'Movies', 'title' => 'Plex Name', 'rating_imdb' => 8.1, 'rating_audience' => 7.9],
        ]);

        foreach (['imdb' => 'IMDb', 'plex' => 'Plex'] as $logo => $label) {
            self::assertStringContainsString(
                '<span class="media-detail__rating-ground" style="--media-detail-rating-ground: var(--' . $logo . '-bg)"><span class="logo media-detail__rating-mark" data-logo="' . $logo . '" aria-hidden="true"></span></span>',
                $html,
                $label,
            );
        }

        $css = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/media-detail-panel.css');
        self::assertMatchesRegularExpression('/\.media-detail__rating-mark \{[^}]*--logo-light-display: none;[^}]*--logo-dark-display: block;/', $css);
        self::assertMatchesRegularExpression('/\.media-detail__rating-ground \{[^}]*background: var\(--media-detail-rating-ground\);/', $css);
    }

    /** `<service>_details` alone is not enough. An unlinked server is neither a link nor a source. */
    public function testAMediaServerWithoutALinkContributesNothing(): void
    {
        $html = $this->renderDetail([
            'id' => 21,
            'title' => 'Plex Only Example',
            'kind' => 'movie',
            'plex_link' => ['label' => 'Plex', 'type' => 'plex', 'url' => 'https://plex/t', 'available' => true],
            'plex_details' => ['section_title' => 'Movies', 'title' => 'Plex Name'],
            'jellyfin_link' => ['label' => '', 'type' => '', 'url' => '', 'available' => false],
            'jellyfin_details' => ['section_title' => 'Films', 'title' => 'Jellyfin Name'],
        ]);

        self::assertSame(1, substr_count($html, '<a class="media-detail__connection"'));
        self::assertStringNotContainsString('var(--jellyfin', $html);
        self::assertStringNotContainsString('Jellyfin Name', $html);
    }

    public function testSingleDiscAlbumOmitsTheDiscPrefixButKeepsTheTrack(): void
    {
        // Most albums are single-disc, where "Disc 1" is noise. The album's disc count tells
        // the two cases apart, and a file's own disc position of 1 is not enough on its own.
        $html = $this->renderDetail([
            'id' => 901,
            'title' => 'Single Disc Album',
            'kind' => 'album',
            'media_type' => 'music',
            'disc_position' => 1,
            'disc_total' => 1,
            'track_position' => 3,
            'track_total' => 12,
        ]);

        self::assertStringContainsString('Track 3 / 12', $html);
        self::assertStringNotContainsString('Disc 1', $html);
    }

    public function testMultiDiscAlbumStillShowsTheDiscPrefix(): void
    {
        $html = $this->renderDetail([
            'id' => 902,
            'title' => 'Double Album',
            'kind' => 'album',
            'media_type' => 'music',
            'disc_position' => 2,
            'disc_total' => 2,
            'track_position' => 5,
            'track_total' => 10,
        ]);

        self::assertStringContainsString('Disc 2, Track 5 / 10', $html);
    }

    /** Details carry no document title because the URL names the browser tab. */
    public function testDetailsDoNotCarryADocumentTitle(): void
    {
        $episode = $this->renderDetail(self::fileWithEverything(), filePanels: self::filePanels());
        $track = $this->renderDetail([
            'id' => 903,
            'title' => 'Double Album',
            'kind' => 'album',
            'media_type' => 'music',
            'file_path' => '/media/music/Double Album/2-05.flac',
            'disc_position' => 2,
            'disc_total' => 2,
            'track_position' => 5,
            'track_total' => 10,
        ]);
        $movie = $this->renderDetail(['id' => 904, 'title' => 'Alien', 'kind' => 'movie']);

        self::assertStringNotContainsString('data-document-title', $episode);
        self::assertStringNotContainsString('data-document-title', $track);
        self::assertStringNotContainsString('data-document-title', $movie);
    }

    /** The media manager comes before the media servers, with its own color. */
    public function testTheMediaManagerLinkComesBeforePlex(): void
    {
        $band = $this->band($this->renderDetail([
            'id' => 700,
            'title' => 'An Album',
            'kind' => 'album',
            'media_manager_link' => ['label' => 'Lidarr', 'type' => 'lidarr', 'url' => 'http://lidarr.test:8686/album/mb-id', 'available' => true],
            'plex_link' => ['label' => 'Plex', 'type' => 'plex', 'url' => 'http://plex.test/web/details', 'available' => true],
        ]));

        self::assertStringContainsString('href="http://lidarr.test:8686/album/mb-id"', $band);
        self::assertStringContainsString('</i>Lidarr</a>', $band);
        self::assertLessThan(strpos($band, 'var(--plex'), strpos($band, 'var(--lidarr'));
    }

    /** The year is a badge on the band, and the studio is in Overview. */
    public function testTheMovieStudioIsInOverviewAndNotOnTheBand(): void
    {
        $html = $this->renderDetail([
            'id' => 500,
            'title' => 'A Movie',
            'kind' => 'movie',
            'release_year' => 2020,
            'studio' => 'Universal Pictures',
        ]);

        self::assertStringContainsString('>2020<', $this->band($html));
        self::assertStringNotContainsString('Universal Pictures', $this->band($html));
        self::assertStringContainsString('Universal Pictures', $this->between($html, 'data-pane="overview"', '</section>'));
    }

    public function testTheAlbumMusicLabelIsNotOnTheBand(): void
    {
        $html = $this->renderDetail([
            'id' => 600,
            'title' => 'An Album',
            'kind' => 'album',
            'media_type' => 'music',
            'release_year' => 2019,
            'music_label' => 'Def Jam',
        ]);

        self::assertStringNotContainsString('Def Jam', $this->band($html));
        self::assertStringNotContainsString('fa-record-vinyl', $html);
    }

    /** An album names its artist beside the title, and its square cover, and leaves out the artist's status. */
    public function testAnAlbumNamesItsArtistAndItsCover(): void
    {
        $html = $this->renderDetail([
            'id' => 802746,
            'title' => 'LOUDESTQUIETEST$ONGBOOK',
            'title_path' => '/media/Music/$uicideboy$/LOUDESTQUIETEST$ONGBOOK (2022)',
            'poster' => '/art/poster.jpg',
            'kind' => 'album',
            'media_type' => 'music',
            'artist' => '$uicideboy$',
            'sub_type' => 'Album',
            'release_year' => 2022,
            'status' => 'continuing',
        ], showPoster: true);

        self::assertStringContainsString('data-kind="album"', $html);
        self::assertStringContainsString('<span class="media-detail__artist">$uicideboy$</span>', $html);
        self::assertStringContainsString('media-panel-poster--square', $html);
        self::assertStringContainsString('Album cover for LOUDESTQUIETEST$ONGBOOK', $html);
        self::assertStringNotContainsString('Continuing', $html);
        self::assertStringNotContainsString('id="media-detail-panel"', $html);
    }

    /**
     * A metadata provider is a source and a Links row but not a connection chip, since its
     * site has an ID chip, and that chip leads with the provider's dot while it is enabled.
     */
    public function testAnEnabledProviderDotsItsIdChipRatherThanAddingAConnectionChip(): void
    {
        $detail = self::seriesWithLinks();
        $detail['media_manager_link'] = ['label' => 'Sonarr', 'type' => 'sonarr', 'url' => 'https://sonarr/series/example', 'available' => true];
        $detail['external_links'] = [
            ['key' => 'tvdb', 'label' => 'TVDB', 'id' => '301824', 'url' => 'https://thetvdb.com/dereferrer/series/301824', 'in_links_chip' => false, 'logo' => 'tvdb', 'found_by' => '', 'provider_enabled' => true],
            ['key' => 'imdb', 'label' => 'IMDb', 'id' => 'tt2879552', 'url' => 'https://www.imdb.com/title/tt2879552/', 'in_links_chip' => false, 'logo' => 'imdb', 'found_by' => '', 'provider_enabled' => false],
        ];
        $detail['metadata_providers'] = [[
            'type' => 'tvdb',
            'label' => 'TheTVDB',
            'logo' => 'tvdb',
            'url' => 'https://thetvdb.com/series/example',
            'details' => ['connection_name' => 'TheTVDB', 'provider_id' => '301824'],
        ]];
        $html = $this->renderDetail($detail);
        $band = $this->band($html);
        $ids = $this->between($html, 'data-band-part="ids"', 'media-detail__tabs');
        $links = $this->between($html, 'data-pane="links"', '</section>');

        self::assertSame(1, substr_count($band, '<a class="media-detail__connection"'));
        self::assertStringNotContainsString('https://thetvdb.com/series/example', $band);
        self::assertStringContainsString('<span class="media-detail__id media-detail__id--provider" style="--media-detail-connection: var(--tvdb, var(--accent))">', $ids);
        self::assertSame(1, substr_count($ids, 'media-detail__id--provider'));
        self::assertStringContainsString('https://thetvdb.com/series/example', $links);
        // The Sources tab keeps the provider's dot and its source.
        $sourcesTab = $this->between($html, 'data-tab="sources"', '</button>');
        self::assertStringContainsString('var(--tvdb, var(--accent))', $sourcesTab);
        self::assertStringContainsString('data-action="media-panel.source" data-source="tvdb">', $html);
    }

    /**
     * A provider the person marked the title as not on keeps the media manager's id in the band,
     * labeled as the manager's, so it does not read as a match.
     */
    public function testADeclinedProvidersIdChipNamesTheMediaManager(): void
    {
        $detail = self::seriesWithLinks();
        $detail['external_links'] = [
            ['key' => 'tvdb', 'label' => 'TVDB', 'id' => '301824', 'url' => 'https://thetvdb.com/dereferrer/series/301824', 'in_links_chip' => false, 'logo' => 'tvdb', 'found_by' => '', 'provider_enabled' => true],
            ['key' => 'tmdb', 'label' => 'TMDB', 'id' => '256480', 'url' => 'https://www.themoviedb.org/tv/256480', 'in_links_chip' => false, 'logo' => 'tmdb', 'found_by' => '', 'provider_enabled' => false, 'named_by' => 'Sonarr', 'declined_label' => 'TMDB'],
        ];
        $ids = $this->between($this->renderDetail($detail), 'data-band-part="ids"', 'media-detail__tabs');

        self::assertStringContainsString(
            'data-tooltip="Open on TMDB. Sonarr names this ID, and you marked the title as not on TMDB, so it is not a match." class="media-detail__id-site">Sonarr&#039;s TMDB</a>',
            $ids,
        );
        self::assertStringContainsString('data-tooltip="Open on TVDB" class="media-detail__id-site">TVDB</a>', $ids, 'Another site keeps its plain label.');
    }

    /** A match whose record the provider no longer holds says so once, so the older Fetch Failure fact is left out. */
    public function testRecordGoneLeavesOutTheFetchFailureFact(): void
    {
        $provider = [
            'type' => 'themoviedb',
            'label' => 'TMDB',
            'logo' => 'tmdb',
            'url' => 'https://www.themoviedb.org/movie/949',
            'details' => ['connection_name' => 'TMDB', 'provider_id' => '949', 'failure' => 'TMDB holds no title under that ID.'],
        ];
        $detail = self::seriesWithLinks();
        $detail['metadata_providers'] = [$provider];
        self::assertStringContainsString('Fetch Failure', $this->renderDetail($detail), 'A failure with no Record Gone shows.');

        $provider['details']['gone_note'] = 'TMDB no longer has this record.';
        $detail['metadata_providers'] = [$provider];
        $html = $this->renderDetail($detail);

        self::assertStringNotContainsString('Fetch Failure', $html);
        self::assertStringNotContainsString('TMDB holds no title under that ID.', $html);
        self::assertStringContainsString('<span class="inline-status__text">TMDB no longer has this record. <span class="inline-status__advice">Use Search Match to choose another.</span></span>', $html, 'The warning color covers only what happened, and the advice follows inline in the text color.');
    }

    /**
     * A series with five sites, whose IMDb ID a test may replace.
     *
     * @return array<string, mixed>
     */
    private static function seriesWithLinks(string $imdbId = 'tt2879552'): array
    {
        return [
            'id' => 11,
            'title' => '11.22.63',
            'title_path' => '/media/tv/11.22.63',
            'kind' => 'series',
            'external_links' => [
                ['key' => 'tvdb', 'label' => 'TVDB', 'id' => '301824', 'url' => 'https://thetvdb.com/dereferrer/series/301824', 'in_links_chip' => false, 'logo' => 'tvdb', 'found_by' => ''],
                ['key' => 'imdb', 'label' => 'IMDb', 'id' => $imdbId, 'url' => 'https://www.imdb.com/title/tt2879552/', 'in_links_chip' => false, 'logo' => 'imdb', 'found_by' => ''],
                ['key' => 'tvmaze', 'label' => 'TVmaze', 'id' => '5529', 'url' => 'https://www.tvmaze.com/shows/5529', 'in_links_chip' => true, 'logo' => 'tvmaze', 'found_by' => ''],
                ['key' => 'trakt', 'label' => 'Trakt', 'id' => '', 'url' => 'https://trakt.tv/search/tvdb/301824?id_type=show', 'in_links_chip' => true, 'logo' => 'trakt', 'found_by' => 'TVDB'],
                ['key' => 'mdblist', 'label' => 'MDBList', 'id' => '', 'url' => 'https://mdblist.com/show/tt2879552', 'in_links_chip' => true, 'logo' => 'mdblist', 'found_by' => 'IMDb'],
            ],
        ];
    }

    /**
     * An episode file with a media manager, a media server, actors and sites.
     *
     * @return array<string, mixed>
     */
    private static function fileWithEverything(): array
    {
        return [
            'id' => 7,
            'title' => 'Example',
            'kind' => 'series',
            'title_path' => '/media/tv/Example',
            'file_path' => '/media/tv/Example/S01E01.mkv',
            'media_title_id' => 12,
            'library_name' => 'TV',
            'entries' => [['volume' => 1, 'number' => 1, 'name' => 'Pilot', 'release_date' => '2016-02-15', 'duration' => 1862.4, 'summary' => 'The first episode.']],
            'file_size' => 561760889,
            'duration' => 1862.4,
            'cast_count' => 3,
            'media_manager_link' => ['label' => 'Sonarr', 'type' => 'sonarr', 'url' => 'https://sonarr/series/example', 'available' => true],
            'plex_link' => ['label' => 'Plex', 'type' => 'plex', 'url' => 'https://plex/t', 'available' => true],
            'external_links' => self::seriesWithLinks()['external_links'],
        ];
    }

    private static function filePanels(): MediaDetailFilePanels
    {
        return new MediaDetailFilePanels(
            videoLabel: 'HEVC 1080p',
            audioFormats: ['EAC3', 'AAC'],
            subtitleFormats: ['SRT'],
            fileRows: [['label' => 'Size', 'value' => '535.74 MB']],
            containerRows: [['label' => 'Format', 'value' => 'Matroska, version 4']],
            videoRows: [['label' => 'Codec', 'value' => 'HEVC Main@L5']],
            videoTracks: [['label' => 'HEVC 1080p', 'value' => '1920x1080', 'flags' => []]],
            videoTrackCount: 1,
            audioTracks: [['label' => '#1 English', 'value' => 'EAC3 5.1, 640 kb/s', 'flags' => [TrackFlag::Default]]],
            subtitleTracks: [['label' => '#1 English', 'value' => 'SRT, 487 cues', 'flags' => [TrackFlag::Forced]]],
        );
    }

    /** A track is released and an episode airs, and a server's counts are named for what they count. */
    public function testAnAlbumIsNotDescribedAsASeries(): void
    {
        $track = ['id' => 5, 'title' => 'Destino', 'media_title_id' => 13, 'file_path' => '/music/Destino/01.flac',
            'entries' => [['volume' => 1, 'number' => 1, 'name' => 'Destino', 'release_date' => '2013-07-16']],
            'plex_link' => ['available' => true, 'url' => 'https://example.com/plex'],
            'plex_details' => ['leaf_count' => 12, 'child_count' => 12],
            'media_manager_link' => ['available' => true, 'url' => 'https://example.com/lidarr', 'label' => 'Lidarr', 'type' => 'lidarr'],
            'media_manager_details' => ['status' => 'ended']];

        $album = $this->renderDetail($track + ['kind' => 'album']);
        $series = $this->renderDetail($track + ['kind' => 'series']);

        self::assertStringContainsString('released 2013-07-16', $album);
        self::assertStringContainsString('<dt>Tracks</dt><dd>12</dd>', $album);
        self::assertStringContainsString('<dt>Artist Status</dt><dd>Ended</dd>', $album);
        self::assertStringNotContainsString('<dt>Seasons</dt>', $album);
        self::assertStringContainsString('aired 2013-07-16', $series);
        self::assertStringContainsString('<dt>Episodes</dt><dd>12</dd>', $series);
        self::assertStringContainsString('<dt>Seasons</dt><dd>12</dd>', $series);
        self::assertStringContainsString('<dt>Status</dt><dd>Ended</dd>', $series);
    }

    /** The band's markup alone, without the sheet. */
    private function band(string $html): string
    {
        return $this->between($html, '<div class="media-detail__band">', 'media-detail__sheet');
    }

    /** The markup from the first `$from` to the next `$to`, or to the end. */
    private function between(string $html, string $from, string $to): string
    {
        $start = strpos($html, $from);
        self::assertIsInt($start, $from . ' is missing.');
        $end = strpos($html, $to, $start + strlen($from));

        return substr($html, $start, $end === false ? null : $end - $start);
    }

    /** The Sources tab marks a title's first source and says what it left empty, and no other source. */
    public function testTheSourcesTabMarksTheFirstSource(): void
    {
        $detail = [
            'media_title_id' => 2,
            'kind' => 'movie',
            'media_manager_link' => ['available' => true, 'url' => 'http://radarr/movie/603', 'label' => 'Radarr', 'type' => 'radarr'],
            'metadata_providers' => [[
                'type' => 'themoviedb', 'label' => 'TMDB', 'logo' => 'tmdb', 'url' => 'https://www.themoviedb.org/movie/603',
                'details' => ['provider_id' => '603', 'title' => 'Example'],
            ]],
        ];
        $panel = new \App\Web\Presenters\MetadataChoicesPanel(2, 'First Source: TMDB', 'TMDB', 'themoviedb', true, true, 'Radarr', 'no tagline, so that comes from Radarr');

        $html = str_replace(["\u{00A0}", '&nbsp;'], ' ', $this->renderDetail($detail, metadataChoices: $panel));
        self::assertSame(1, substr_count($html, '>First Source</span>'));
        self::assertStringContainsString('TMDB is this title&#039;s first source. It has no tagline, so that comes from Radarr.', $html);
        self::assertStringNotContainsString('has no match for it', $html);
        self::assertStringContainsString('data-action="metadata-choices.open" data-title-id="2"', $html);

        $manager = new \App\Web\Presenters\MetadataChoicesPanel(2, 'First Source: Radarr', 'Radarr', 'servarr', true, false, 'TMDB', '');
        self::assertMatchesRegularExpression('/data-source="radarr">.*?First Source/s', $this->renderDetail($detail, metadataChoices: $manager));
        self::assertStringNotContainsString('First Source', $this->renderDetail($detail));
    }

    /**
     * The first source's note takes no row of the sheet of its own: it stands in the head row of the
     * source, before the source's own button, with its Metadata Choices button, and the head row of
     * another source holds no note.
     */
    public function testTheFirstSourceNoteSitsInTheHeadRowBeforeTheOpenButton(): void
    {
        $detail = [
            'media_title_id' => 2,
            'kind' => 'movie',
            'metadata_providers' => [[
                'type' => 'themoviedb', 'label' => 'TMDB', 'logo' => 'tmdb', 'url' => 'https://www.themoviedb.org/movie/603',
                'details' => ['provider_id' => '603', 'title' => 'Example'],
            ]],
        ];
        $panel = new \App\Web\Presenters\MetadataChoicesPanel(2, 'First Source: TMDB', 'TMDB', 'themoviedb', true, true, 'Radarr', '');

        $html = str_replace(["\u{00A0}", '&nbsp;'], ' ', $this->renderDetail($detail, metadataChoices: $panel));
        $head = $this->between($html, '<div data-source-body="tmdb"', '<dl class="media-detail__facts');

        self::assertMatchesRegularExpression('~<div class="media-detail__block-head">.*?<span class="media-detail__head-note">.*?first source\..*?data-action="metadata-choices\.open".*?</span>\s*<a href="https://www\.themoviedb\.org/movie/603"[^>]*>.*?Open in TMDB.*?</div>~s', $head);
        self::assertStringNotContainsString('class="callout', $head);
        self::assertSame(1, substr_count($html, 'media-detail__head-note'));
    }

    /** The Overview speaks only when the first source holds nothing of the title. */
    public function testTheOverviewSaysWhenTheFirstSourceHoldsNothing(): void
    {
        $panel = new \App\Web\Presenters\MetadataChoicesPanel(2, 'First Source: TMDB', 'TMDB', 'themoviedb', false, true, 'Radarr', '');

        $html = str_replace(["\u{00A0}", '&nbsp;'], ' ', $this->renderDetail(['media_title_id' => 2, 'kind' => 'movie'], metadataChoices: $panel));

        self::assertStringContainsString('TMDB is this title&#039;s first source and has no match for it, so Radarr&#039;s values show.', $html);
        self::assertStringContainsString('<button type="button" class="btn btn--link" data-action="metadata-matches.open" data-title-id="2">Find a Match</button>', $html);
    }

    /**
     * The Overview keeps no Metadata Matches section, which is a dialog of its own. A provider
     * that holds the title's record says Matched inside its source toggle, a provider whose
     * confirmed record is gone says nothing, and Metadata Matches… stands beside the toggles for a
     * movie or a series.
     */
    public function testTheOverviewShowsMatchedInTheToggleAndOpensMetadataMatches(): void
    {
        $detail = [
            'id' => 12,
            'title' => 'Example',
            'kind' => 'series',
            'media_manager_link' => ['label' => 'Sonarr', 'type' => 'sonarr', 'url' => 'https://sonarr/t', 'available' => true],
            'media_manager_details' => ['title' => 'Example', 'summary' => 'The Sonarr summary.'],
            'metadata_providers' => [
                [
                    'type' => 'thetvdb', 'label' => 'TVDB', 'logo' => 'tvdb', 'url' => 'https://thetvdb.com/series/1',
                    'details' => ['provider_id' => '1', 'summary' => 'The TVDB summary.', 'fetched_at' => '2026-11-30 10:00:00'],
                ],
                [
                    'type' => 'themoviedb', 'label' => 'TMDB', 'logo' => 'tmdb', 'url' => 'https://www.themoviedb.org/tv/2',
                    'details' => ['provider_id' => '2', 'summary' => 'The TMDB summary.', 'fetched_at' => '2026-11-30 10:00:00', 'gone_note' => 'TMDB no longer has this record.'],
                ],
            ],
        ];
        $overview = $this->between($this->renderDetail($detail), 'data-pane="overview"', 'data-pane="sources"');

        self::assertStringNotContainsString('Metadata Matches</h5>', $overview);
        self::assertStringNotContainsString('/provider-match"', $overview);
        self::assertMatchesRegularExpression('~data-source="tvdb">TVDB <span class="badge[^"]*badge--success[^"]*">Matched</span></button>~', $overview);
        self::assertMatchesRegularExpression('~data-source="tmdb">TMDB</button>~', $overview, 'A gone record is no match.');
        self::assertMatchesRegularExpression('~data-source="sonarr">Sonarr</button>~', $overview, 'A media manager is no metadata provider.');
        self::assertMatchesRegularExpression('~</span>\s*<button type="button" class="btn btn--link media-detail__matches-link" data-action="metadata-matches.open" data-title-id="12">Metadata Matches…</button>~', $overview);

        $album = $this->between($this->renderDetail(['kind' => 'music'] + $detail), 'data-pane="overview"', 'data-pane="sources"');
        self::assertStringNotContainsString('metadata-matches.open', $album, 'An album has no metadata provider match.');
    }

    /** The title commands say whether the title is a movie or a series, which Metadata Matches… needs. */
    public function testTheTitleCommandsSayWhetherTheTitleHasMetadataMatches(): void
    {
        self::assertStringContainsString('data-title-matches="1"', $this->button($this->renderDetail(['id' => 12, 'title' => 'Show', 'kind' => 'series'])));
        self::assertStringContainsString('data-title-matches="1"', $this->button($this->renderDetail(['id' => 12, 'title' => 'Film', 'kind' => 'movie'])));
        self::assertStringContainsString('data-title-matches="0"', $this->button($this->renderDetail(['id' => 12, 'title' => 'Album', 'kind' => 'music'])));
    }

    /**
     * Render the detail partial with deterministic presentation settings.
     *
     * @param array<string, mixed> $detail
     * @param list<array{connection_id: int, name: string, type: string}> $titleEditConnections
     * @param array{files: int, volumes: int} $titleFolderCounts
     * @param array{url: string, tooltip: string}|array{why: string}|null $titleEpisodeMatching
     */
    private function renderDetail(
        array $detail,
        bool $showPoster = false,
        ?MediaDetailFilePanels $filePanels = null,
        array $titleEditConnections = [],
        ?MediaFolderSummary $folderSummary = null,
        array $titleFolderCounts = ['files' => 0, 'volumes' => 0],
        ?FixedWritePolicy $writePolicy = null,
        ?DateFormatter $dateFormatter = null,
        ?\App\Web\Presenters\MetadataChoicesPanel $metadataChoices = null,
        bool $titleEpisodeOrders = false,
        ?array $titleEpisodeMatching = null,
    ): string {
        $prepared = \App\Web\Services\MediaDetailTextLists::fromDetail($detail)->log(new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()), __METHOD__);
        self::assertTrue($prepared->isSuccess());
        $detailTextLists = $prepared->getValue();
        $byteFormatter = new \App\Core\Utils\ByteFormatter();
        $headerBackground = '';
        $fallbackBackground = '';

        ob_start();
        try {
            include __DIR__ . '/../../../../src/Web/Views/partials/media-detail-panel.php';
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }

    /** At the app's smallest width a value beside each of three labels has no room left at all. */
    public function testASourcesFactsTakeFewerPairsToARowInANarrowWindow(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/media-detail-panel.css');

        foreach (['1200px' => 2, '960px' => 1] as $width => $pairs) {
            self::assertSame(1, preg_match('/@media \(width < ' . $width . '\) \{\s*\.media-detail__facts--three \{\s*grid-template-columns: ([^;]+);/', $css, $columns));
            self::assertSame($pairs, substr_count($columns[1] ?? '', 'max-content'));
        }
    }
}
