<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Artwork;

use App\Config\Model\MediaKind;
use App\Connections\Registry\Connection;
use App\Connections\Tmdb\TmdbModule;
use App\Connections\Tvdb\TvdbModule;
use App\Core\Models\LogLevel;
use App\Library\Models\ArtworkFlags;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Results\ProcessOutcome;
use Tests\Support\Artwork\ArtworkTest;

/**
 * Write Artwork Files takes a title's images from TMDB and TheTVDB after every media manager and
 * media server, as the pages do, and an album's cover from the music it holds when no source has
 * one, but never copies a cover image the album folder already holds.
 *
 * Title 1 holds TMDB's poster, backdrop, and season 2 poster, and TheTVDB's poster and banner,
 * where a test seeds the providers.
 */
final class ArtworkExporterSourcesTest extends ArtworkTest
{
    private const string TMDB_ORIGINAL = 'https://image.tmdb.org/t/p/original';
    private const string TVDB_POSTER = 'https://artworks.thetvdb.com/banners/posters/1.jpg';
    private const string NOT_ANSWERED_POSTER = 'The poster was not written, because a source that may have it did not answer';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        foreach ([
            'ALTER TABLE metadataprovider_titles ADD COLUMN episodes_fetched_at TEXT',
            'ALTER TABLE metadataprovider_titles ADD COLUMN service TEXT',
            "ALTER TABLE metadataprovider_titles ADD COLUMN match_kind TEXT NOT NULL DEFAULT 'source_id'",
            'ALTER TABLE metadataprovider_titles ADD COLUMN provider_id TEXT',
            'CREATE TABLE metadataprovider_title_choices (media_title_id INTEGER, service TEXT, provider_id TEXT, confirmed_at TEXT, PRIMARY KEY (media_title_id, service))',
            'CREATE TABLE metadataprovider_volumes (media_title_id INTEGER, connection_id INTEGER, season_number INTEGER, poster_path TEXT, joined INTEGER)',
        ] as $sql) {
            self::assertTrue($this->db->exec($sql), $sql);
        }
    }

    public function testAutomaticWritesTheProvidersPosterAndBackgroundAtTheirFullSize(): void
    {
        $this->seedTitle();
        $this->seedProviders();
        $this->options->initialize(['export_fanart' => true, 'export_banner' => true]);

        $report = $this->export([$this->video()]);

        self::assertSame([self::TMDB_ORIGINAL . '/poster.jpg', self::TMDB_ORIGINAL . '/backdrop.jpg', 'https://artworks.thetvdb.com/banners/graphical/1.jpg'], $this->requests);
        self::assertFileExists($this->title . '/poster.png');
        self::assertFileExists($this->title . '/fanart.png');
        self::assertFileExists($this->title . '/banner.png');
        self::assertStringContainsString('Wrote poster.png from TMDB', $report);
        self::assertStringContainsString('Wrote banner.png from TheTVDB', $report);
    }

    /**
     * A provider's original larger than an image may be is refused without a fault: the report says
     * the request failed, the next provider's image is written, and the other kinds go on.
     */
    public function testAProvidersOriginalOverTheLimitIsRefusedAndTheNextProviderAsked(): void
    {
        $this->seedTitle();
        $this->seedProviders();
        $this->options->initialize(['export_fanart' => true]);
        $this->response = static fn(string $url): array => $url === self::TMDB_ORIGINAL . '/poster.jpg'
            ? ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'The answer was larger than 32 MB, the most Tabularr reads from this address, so it was not read.', 'errno' => 42, 'content_type' => '']
            : self::http(200, (string) base64_decode(self::PNG));

        $report = $this->export([$this->video()]);

        self::assertSame([self::TMDB_ORIGINAL . '/poster.jpg', self::TVDB_POSTER, self::TMDB_ORIGINAL . '/backdrop.jpg'], $this->requests);
        self::assertStringContainsString('Artwork request failed', $report);
        self::assertStringContainsString('Wrote poster.png from TheTVDB', $report);
        self::assertStringContainsString('Wrote fanart.png from TMDB', $report);
        self::assertSame([], [...$this->logger->messagesAt(LogLevel::Warning), ...$this->logger->messagesAt(LogLevel::Error)]);
    }

    /**
     * A provider that matched the title only by searching gives a written file nothing, because a
     * guessed match's image would stay beside the video after the guess is corrected, so the
     * provider the title was matched to by its ids writes the poster.
     */
    public function testAProviderMatchedOnlyBySearchWritesNoImage(): void
    {
        $this->seedTitle();
        $this->seedProviders();
        self::assertTrue($this->db->exec("UPDATE metadataprovider_titles SET match_kind = 'search' WHERE connection_id = 5"));

        $report = $this->export([$this->video()]);

        self::assertSame([self::TVDB_POSTER], $this->requests);
        self::assertStringContainsString('Wrote poster.png from TheTVDB', $report);
    }

    /**
     * A person's Confirm of the search match's own ID lets its image be written at once, before
     * the fetch the Confirm queues writes the row as the person's match.
     */
    public function testAProviderMatchedBySearchWritesItsImageOnceAPersonConfirmedItsId(): void
    {
        $this->seedTitle();
        $this->seedProviders();
        self::assertTrue($this->db->exec("UPDATE metadataprovider_titles SET match_kind = 'search' WHERE connection_id = 5"));
        self::assertTrue($this->db->exec("INSERT INTO metadataprovider_title_choices VALUES (1, 'themoviedb', '1001', '2026-12-15 00:00:00')"));

        $report = $this->export([$this->video()]);

        self::assertSame(self::TMDB_ORIGINAL . '/poster.jpg', $this->requests[0] ?? null);
        self::assertStringContainsString('Wrote poster.png from TMDB', $report);
    }

    /** A named provider that did not answer is not said to have no image, because it may have one. */
    public function testANamedProviderThatDoesNotAnswerIsNotSaidToHaveNoImage(): void
    {
        $this->seedTitle();
        $this->seedProviders();
        $this->options->initialize(['artwork_source' => TmdbModule::TYPE]);
        $this->response = static fn(): array => self::http(503);

        $report = $this->export([$this->video()]);

        self::assertSame([self::TMDB_ORIGINAL . '/poster.jpg'], $this->requests);
        self::assertStringContainsString(self::NOT_ANSWERED_POSTER, $report);
        self::assertStringNotContainsString('TMDB has no poster', $report);
    }

    public function testANamedProviderIsTheOnlyOneAsked(): void
    {
        $this->seedTitle();
        $this->seedProviders();
        $this->options->initialize(['artwork_source' => TvdbModule::TYPE, 'export_fanart' => true]);

        $report = $this->export([$this->video()]);

        self::assertSame([self::TVDB_POSTER], $this->requests);
        self::assertStringContainsString('Wrote poster.png from TheTVDB', $report);
        self::assertStringContainsString('TVDB has no background', $report);
    }

    /** A title a media server holds keeps that server's image, and no provider is asked. */
    public function testAMediaServersPosterComesBeforeTheProviders(): void
    {
        $this->seedTitle();
        $this->seedProviders();
        $this->link('plex', flags: ArtworkFlags::POSTER);

        $report = $this->export([$this->video()]);

        self::assertSame(['http://plex.test/library/metadata/50/thumb'], $this->requests);
        self::assertStringContainsString('Wrote poster.png from Plex', $report);
    }

    /**
     * A media server that holds the title's poster and does not answer leaves the poster unwritten,
     * because a provider's image written in its place would stay in the folder as the title's own.
     */
    public function testAMediaServerThatDoesNotAnswerWritesNoProvidersImageInItsPlace(): void
    {
        $this->seedTitle();
        $this->seedProviders();
        $this->link('plex', flags: ArtworkFlags::POSTER);
        $this->response = static fn(string $url): array => str_contains($url, 'plex.test') ? self::http(503) : self::http(200, (string) base64_decode(self::PNG));

        $report = $this->export([$this->video()]);

        self::assertSame(['http://plex.test/library/metadata/50/thumb'], $this->requests);
        self::assertSame([], glob($this->title . '/poster.*'));
        self::assertStringContainsString('Plex: Artwork request returned HTTP 503', $report);
        self::assertStringContainsString(self::NOT_ANSWERED_POSTER, $report);
        self::assertStringNotContainsString('No poster on any source', $report, 'Plex did not answer, so nobody knows whether it has a poster.');
    }

    /** An album Lidarr holds and whose Lidarr does not answer gets no cover from its own music either. */
    public function testAMediaManagerThatDoesNotAnswerWritesNoEmbeddedCoverInItsPlace(): void
    {
        $this->seedTitle(MediaKind::Music);
        $this->seedAlbumFile(2, '01 - One.flac', 1);
        $this->embeddedCover = (string) base64_decode(self::PNG);
        $this->link('lidarr', flags: ArtworkFlags::POSTER);
        $this->response = static fn(): array => self::http(503);

        $report = $this->export([$this->video('01 - One.flac', 2)]);

        self::assertSame([], glob($this->title . '/cover.*'));
        self::assertSame([], $this->ffmpegRuns);
        self::assertStringContainsString('Artwork request returned HTTP 503', $report);
    }

    public function testASeasonPosterComesFromTheProviderWithAutomaticAndWithTheProviderNamed(): void
    {
        $this->seedTitle(MediaKind::Series);
        $this->seedProviders();
        self::assertTrue($this->db->exec("INSERT INTO metadataprovider_volumes VALUES (1, 5, 2, '/season2.jpg', 1)"));
        self::assertTrue($this->db->exec('INSERT INTO media_files (id, media_item_id) VALUES (1, 10)'));
        self::assertTrue($this->db->exec('INSERT INTO media_entry_items VALUES (10, 20, 1)'));
        self::assertTrue($this->db->exec('INSERT INTO media_entries (id, media_volume_id, number, media_title_id) VALUES (20, 30, 1, 1)'));
        self::assertTrue($this->db->exec('INSERT INTO media_volumes (id, number, media_title_id) VALUES (30, 2, 1)'));

        foreach (['automatic', TmdbModule::TYPE] as $source) {
            $this->requests = [];
            @unlink($this->title . '/Season 02/Season02.png');
            $this->options->initialize(['export_poster' => false, 'export_season_posters' => true, 'artwork_source' => $source]);
            $report = $this->export([$this->video('Season 02/E01.mkv')]);
            self::assertSame([self::TMDB_ORIGINAL . '/season2.jpg'], $this->requests, $source);
            self::assertStringContainsString('Season 2: Wrote Season02.png from TMDB', $report, $source);
        }

        $this->requests = [];
        $this->options->initialize(['export_poster' => false, 'export_season_posters' => true, 'artwork_source' => TvdbModule::TYPE, 'existing_files' => 'replace']);
        self::assertStringContainsString('Season 2: TVDB has no season poster', $this->export([$this->video('Season 02/E01.mkv')]));
        self::assertSame([], $this->requests);
    }

    /** The album folder's own cover image is already its cover, so the export writes nothing. */
    public function testAnAlbumsCoverImageIsNeverWrittenAgain(): void
    {
        $this->seedTitle(MediaKind::Music);
        file_put_contents($this->title . '/folder.jpg', (string) base64_decode(self::JPEG));
        $this->seedAlbumFile(1, 'folder.jpg');
        $this->seedAlbumFile(2, '01 - One.flac', 1);
        $this->embeddedCover = (string) base64_decode(self::PNG);
        $this->options->initialize(['existing_files' => 'replace']);

        $report = $this->export([$this->video('01 - One.flac', 2)]);

        self::assertStringContainsString('Kept the album cover the folder already holds in folder.jpg', $report);
        self::assertSame([], glob($this->title . '/cover.*'));
        self::assertSame([], $this->ffmpegRuns);
    }

    /** An album whose only cover is embedded in its music gets it written as its cover file. */
    public function testAnAlbumsEmbeddedCoverIsWrittenAsItsCoverFile(): void
    {
        $this->seedTitle(MediaKind::Music);
        $this->seedAlbumFile(2, '01 - One.flac', 1);
        $this->embeddedCover = (string) base64_decode(self::PNG);

        $report = $this->export([$this->video('01 - One.flac', 2)]);

        self::assertSame(base64_decode(self::PNG), file_get_contents($this->title . '/cover.png'));
        self::assertStringContainsString('Wrote cover.png from the cover embedded in 01 - One.flac', $report);
        self::assertCount(1, $this->ffmpegRuns);
    }

    public function testAnAlbumWithNoCoverAnywhereSaysSo(): void
    {
        $this->seedTitle(MediaKind::Music);
        $this->seedAlbumFile(2, '01 - One.flac', 0);

        self::assertStringContainsString('No album cover on any source', $this->export([$this->video('01 - One.flac', 2)]));
        self::assertSame([], $this->ffmpegRuns);
    }

    private function seedProviders(): void
    {
        $this->connections['tmdb'] = new Connection('tmdb', 'TMDB', TmdbModule::TYPE, true, '', 443, true, '', 'aaaa.bbbb.cccc', '');
        $this->connections['tvdb'] = new Connection('tvdb', 'TheTVDB', TvdbModule::TYPE, true, '', 443, true, '', 'key', '');
        foreach ([
            "INSERT INTO connections (id, config_key, type) VALUES (5, 'tmdb', 'themoviedb'), (6, 'tvdb', 'thetvdb')",
            'INSERT INTO metadataprovider_titles (media_title_id, connection_id, poster_path, backdrop_path, banner_path, artwork_flags, fetched_at, episodes_fetched_at, service, match_kind, provider_id)'
                . " VALUES (1, 5, '/poster.jpg', '/backdrop.jpg', NULL, 5, '2026-11-13 12:00:00', '2026-11-13 12:00:00', 'themoviedb', 'source_id', '1001'),"
                . " (1, 6, '/banners/posters/1.jpg', NULL, '/banners/graphical/1.jpg', 3, '2026-11-13 12:00:00', NULL, 'thetvdb', 'source_id', '2001')",
        ] as $sql) {
            self::assertTrue($this->db->exec($sql), $sql);
        }
    }

    /**
     * Runs the export over the title's files and answers the title's report.
     *
     * @param list<TaskRunFile> $files
     */
    private function export(array $files): string
    {
        $task = $this->task();
        $prepared = $task->prepareDiscovery();
        self::assertTrue($prepared->isSuccess(), $prepared->getMessage());
        new \ReflectionMethod($task, 'beforeBatch')->invoke($task, new BatchContext($files));
        $result = $task->processItem($files[0]);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertNotNull($outcome->report);

        return $outcome->report->toLogLine();
    }
}
