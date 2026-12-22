<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Artwork;

use App\Config\Model\MediaKind;
use App\Connections\Registry\Connection;
use App\Connections\Tmdb\TmdbModule;
use App\Connections\Tvdb\TvdbModule;
use App\Core\Files\FileTransfer;
use App\Core\Files\TransferOptions;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Library\Models\ArtworkFlags;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Results\ProcessOutcome;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Artwork\ArtworkTest;
use Tests\Support\FileTransferFactory;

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
        self::assertDirectoryDoesNotExist($this->title . '/.tmp', 'The work folder outlived the images, its .ignore file with it.');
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
        self::assertStringContainsString('TMDB: Artwork request failed', $report);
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
        self::assertStringContainsString('TMDB: Artwork request failed', $report);
        self::assertStringContainsString('The poster was not written, because TMDB, which may have it, did not answer', $report);
        self::assertStringNotContainsString('TMDB has no poster', $report);
    }

    /** With Automatic, each provider that did not answer has its own line, and the last line names them all. */
    public function testEveryProviderThatDoesNotAnswerIsNamed(): void
    {
        $this->seedTitle();
        $this->seedProviders();
        $this->response = static fn(): array => self::http(503);

        $report = $this->export([$this->video()]);

        self::assertSame([self::TMDB_ORIGINAL . '/poster.jpg', self::TVDB_POSTER], $this->requests);
        self::assertStringContainsString('TMDB: Artwork request failed', $report);
        self::assertStringContainsString('TheTVDB: Artwork request failed', $report);
        self::assertStringContainsString('The poster was not written, because TMDB and TheTVDB, which may have it, did not answer', $report);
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
        self::assertStringContainsString('The poster was not written, because Plex, which may have it, did not answer', $report);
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

        self::assertStringContainsString('Kept the existing folder.jpg, because no other source has an album cover', $report);
        self::assertSame([], glob($this->title . '/cover.*'));
        self::assertSame([], $this->ffmpegRuns);
    }

    /**
     * With Skip, a cover or folder image already in the album folder is the album's cover whatever
     * its name, its letter case, or its format, so Lidarr's cover is not written beside it.
     */
    #[DataProvider('albumCoverFiles')]
    public function testSkipKeepsTheAlbumsOwnCoverFileAndWritesNoneBesideIt(string $name): void
    {
        $this->seedTitle(MediaKind::Music);
        $this->link('lidarr', flags: ArtworkFlags::POSTER);
        file_put_contents($this->title . '/' . $name, 'the album cover');

        $report = $this->export([$this->video('01 - One.flac', 2)]);

        self::assertSame([], $this->requests, 'Nothing is asked for a cover that is not written.');
        self::assertStringContainsString('Kept the existing ' . $name, $report);
        self::assertSame(['01 - One.flac', $name], $this->filesInTheTitle());
        self::assertSame('the album cover', file_get_contents($this->title . '/' . $name));
    }

    /** @return iterable<string, array{string}> */
    public static function albumCoverFiles(): iterable
    {
        foreach (['folder.jpg', 'folder.jpeg', 'folder.png', 'Folder.jpg'] as $name) {
            yield $name => [$name];
        }
    }

    /** An image of another name is no cover of the album, and a movie's folder.jpg is not its poster file. */
    public function testOnlyAnAlbumsCoverNamesCountAsItsCover(): void
    {
        $this->seedTitle(MediaKind::Music);
        $this->link('lidarr', flags: ArtworkFlags::POSTER);
        file_put_contents($this->title . '/back.jpg', 'the back');
        self::assertStringContainsString('Wrote cover.png', $this->export([$this->video('01 - One.flac', 2)]));

        unlink($this->title . '/cover.png');
        self::assertTrue($this->db->exec('DELETE FROM mediamanager_titles'));
        $this->seedTitle();
        $this->link('radarr', flags: ArtworkFlags::POSTER);
        file_put_contents($this->title . '/folder.jpg', 'a folder image');
        self::assertStringContainsString('Wrote poster.png', $this->export([$this->video()]));
        self::assertSame('a folder image', file_get_contents($this->title . '/folder.jpg'));
    }

    /** Replace moves every cover the folder holds to the trash, so the album ends with the one it wrote. */
    public function testReplaceLeavesTheAlbumOneCover(): void
    {
        $this->seedTitle(MediaKind::Music);
        $this->link('lidarr', flags: ArtworkFlags::POSTER);
        $this->options->initialize(['existing_files' => 'replace']);
        file_put_contents($this->title . '/folder.jpg', 'the old cover');

        self::assertStringContainsString('Would replace folder.jpg with cover.png from Lidarr', $this->export([$this->video('01 - One.flac', 2)], dryRun: true));
        self::assertStringContainsString('Replaced folder.jpg with cover.png from Lidarr', $this->export([$this->video('01 - One.flac', 2)]));

        self::assertSame(['01 - One.flac', 'cover.png'], $this->filesInTheTitle());
        self::assertSame('the old cover', file_get_contents($this->root . '/trash/folder.jpg.trashed'));

        unlink($this->root . '/trash/folder.jpg.trashed');
        file_put_contents($this->title . '/folder.jpg', 'a second cover');
        self::assertStringContainsString('Replaced cover.png and folder.jpg with cover.png from Lidarr', $this->export([$this->video('01 - One.flac', 2)]));
        self::assertSame(['01 - One.flac', 'cover.png'], $this->filesInTheTitle());
    }

    /** Replace When Different keeps a folder.jpg that is the source's own image, and replaces another. */
    public function testReplaceWhenDifferentComparesTheAlbumsOwnCoverFile(): void
    {
        $this->seedTitle(MediaKind::Music);
        $this->link('lidarr', flags: ArtworkFlags::POSTER);
        $this->options->initialize(['existing_files' => 'different']);
        file_put_contents($this->title . '/folder.png', (string) base64_decode(self::PNG));

        self::assertStringContainsString('Kept the existing folder.png, because it is the same image', $this->export([$this->video('01 - One.flac', 2)]));
        self::assertSame(['01 - One.flac', 'folder.png'], $this->filesInTheTitle());

        file_put_contents($this->title . '/folder.png', 'another picture');
        self::assertStringContainsString('Replaced folder.png with cover.png from Lidarr', $this->export([$this->video('01 - One.flac', 2)]));
        self::assertSame(['01 - One.flac', 'cover.png'], $this->filesInTheTitle());
    }

    /**
     * A cover image in the folder that no scan has recorded yet is the album's cover too, so Replace
     * does not trash it for the copy embedded in the music.
     */
    public function testReplaceNeverTradesTheFoldersCoverForTheEmbeddedOne(): void
    {
        $this->seedTitle(MediaKind::Music);
        file_put_contents($this->title . '/folder.jpg', 'the album cover');
        $this->seedAlbumFile(2, '01 - One.flac', 1);
        $this->embeddedCover = (string) base64_decode(self::PNG);
        $this->options->initialize(['existing_files' => 'replace']);

        $report = $this->export([$this->video('01 - One.flac', 2)]);

        self::assertStringContainsString('Kept the existing folder.jpg, because no other source has an album cover', $report);
        self::assertSame(['01 - One.flac', 'folder.jpg'], $this->filesInTheTitle());
        self::assertSame([], $this->ffmpegRuns);
    }

    /** With no source's cover to write, Replace keeps every cover the folder holds and names each one. */
    public function testReplaceWithNoNewCoverKeepsAndNamesEveryCoverInTheFolder(): void
    {
        $this->seedTitle(MediaKind::Music);
        $this->link('lidarr', flags: ArtworkFlags::POSTER);
        $this->response = static fn(): array => self::http(404);
        $this->options->initialize(['existing_files' => 'replace']);
        file_put_contents($this->title . '/cover.jpg', 'one cover');
        file_put_contents($this->title . '/folder.jpg', 'another cover');

        $report = $this->export([$this->video('01 - One.flac', 2)]);

        self::assertStringContainsString('Kept the existing cover.jpg and folder.jpg, because no other source has an album cover', $report);
        self::assertSame(['01 - One.flac', 'cover.jpg', 'folder.jpg'], $this->filesInTheTitle());
    }

    /**
     * A failure partway leaves both covers the new one would replace: one when the second cannot go
     * to the trash, and one when the new cover cannot take its name.
     */
    #[DataProvider('failuresPartway')]
    public function testAFailurePartwayLeavesBothCoversInTheFolder(string $refusedSource): void
    {
        $this->seedTitle(MediaKind::Music);
        $this->link('lidarr', flags: ArtworkFlags::POSTER);
        $this->options->initialize(['existing_files' => 'replace']);
        file_put_contents($this->title . '/cover.jpg', 'one cover');
        file_put_contents($this->title . '/folder.jpg', 'another cover');

        $report = $this->export([$this->video('01 - One.flac', 2)], transfer: $this->transferRefusing($refusedSource));

        self::assertStringContainsString('refused by the test', $report);
        self::assertSame(['01 - One.flac', 'cover.jpg', 'folder.jpg'], $this->filesInTheTitle());
        self::assertSame('one cover', file_get_contents($this->title . '/cover.jpg'));
        self::assertSame('another cover', file_get_contents($this->title . '/folder.jpg'));
        self::assertStringNotContainsString('still in the trash', $report);
    }

    /** @return iterable<string, array{string}> */
    public static function failuresPartway(): iterable
    {
        yield 'the second cover cannot go to the trash' => ['folder.jpg'];
        yield 'the new cover cannot take its name' => ['.cover.png.tabularr-part'];
    }

    /** A cover that cannot come back from the trash is named, because the folder no longer holds it. */
    public function testACoverThatCannotBePutBackIsSaidToBeInTheTrash(): void
    {
        $this->seedTitle(MediaKind::Music);
        $this->link('lidarr', flags: ArtworkFlags::POSTER);
        $this->options->initialize(['existing_files' => 'replace']);
        file_put_contents($this->title . '/folder.jpg', 'the old cover');

        $report = $this->export([$this->video('01 - One.flac', 2)], transfer: $this->transferRefusing('.cover.png.tabularr-part', 'folder.jpg.trashed'));

        self::assertStringContainsString('folder.jpg could not be put back, so it is still in the trash', $report);
        self::assertSame('the old cover', file_get_contents($this->root . '/trash/folder.jpg.trashed'));
    }

    /** A folder that cannot be listed may hold a cover, so nothing is asked for and nothing is written into it. */
    public function testAFolderThatCannotBeListedGetsNoCover(): void
    {
        $this->seedTitle(MediaKind::Music);
        $this->link('lidarr', flags: ArtworkFlags::POSTER);
        $file = $this->video('01 - One.flac', 2);
        unlink($this->title . '/01 - One.flac');
        rmdir($this->title);

        $report = $this->export([$file]);

        self::assertStringContainsString('The album cover was not written, because the folder Title could not be read', $report);
        self::assertSame([], $this->requests);
    }

    /** A disc folder's image is that disc's own, so the album's run neither counts it nor moves it. */
    public function testAnImageInADiscFolderIsLeftAlone(): void
    {
        $this->seedTitle(MediaKind::Music);
        $this->link('lidarr', flags: ArtworkFlags::POSTER);
        $this->options->initialize(['existing_files' => 'replace']);
        $file = $this->video('CD 1/01 - One.flac', 2);
        file_put_contents($this->title . '/CD 1/folder.jpg', 'the disc');

        self::assertStringContainsString('Wrote cover.png from Lidarr', $this->export([$file]));

        self::assertSame(['CD 1', 'cover.png'], $this->filesInTheTitle());
        self::assertSame('the disc', file_get_contents($this->title . '/CD 1/folder.jpg'));
    }

    /** A cover ffmpeg cannot read from a damaged music file is named with its file, not called absent. */
    public function testADamagedEmbeddedCoverIsNamedWithItsFile(): void
    {
        $this->seedTitle(MediaKind::Music);
        $this->seedAlbumFile(2, '01 - Damaged.mp3', 1);
        $this->ffmpegError = "[mp3float @ 0x5591a39aae80] Header missing\nStream map '' matches no streams.";

        // The warning on the Events page comes once, and the result names the file every time.
        foreach ([1, 2] as $run) {
            $report = $this->export([$this->video('01 - Damaged.mp3', 2)]);
            self::assertStringContainsString('The cover embedded in 01 - Damaged.mp3 was not read, because FFmpeg could not read the file', $report, 'Run ' . $run);
            self::assertStringNotContainsString('on any source', $report);
            self::assertStringNotContainsString('did not answer', $report);
        }
        self::assertSame([], glob($this->title . '/cover.*'));
    }

    /** An embedded picture in a format that is no image Tabularr reads is named with its file too. */
    public function testAnEmbeddedCoverThatIsNoImageIsNamedWithItsFile(): void
    {
        $this->seedTitle(MediaKind::Music);
        $this->seedAlbumFile(2, '01 - One.flac', 1);
        $this->embeddedCover = 'no picture';

        $report = $this->export([$this->video('01 - One.flac', 2)]);

        self::assertStringContainsString('The cover embedded in 01 - One.flac was not read, because it is not a JPEG, PNG, GIF, WebP, or AVIF image', $report);
        self::assertStringNotContainsString('on any source', $report);
    }

    /** A music file MediaInfo says has a cover but that holds no picture leaves the album with none. */
    public function testAnEmbeddedCoverWithNoPictureIsNoCover(): void
    {
        $this->seedTitle(MediaKind::Music);
        $this->seedAlbumFile(2, '01 - One.flac', 1);

        self::assertStringContainsString('No album cover on any source', $this->export([$this->video('01 - One.flac', 2)]));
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

    /** A transfer that works on the disk and refuses to move or rename a file of one of the names. */
    private function transferRefusing(string ...$names): FileTransfer
    {
        $real = FileTransferFactory::sameDevice();
        $transfer = self::createStub(FileTransfer::class);
        $transfer->method('createDirectory')->willReturnCallback(static fn(string $directory): Result => $real->createDirectory($directory));
        $transfer->method('writeFile')->willReturnCallback(static fn(string $path, string $bytes, TransferOptions $options): Result => $real->writeFile($path, $bytes, $options));
        $refuses = static fn(string $path): bool => in_array(basename($path), $names, true);
        $transfer->method('move')->willReturnCallback(static fn(string $from, string $to, TransferOptions $options): Result => $refuses($from) ? Result::fileSystemFailure('refused by the test') : $real->move($from, $to, $options));
        $transfer->method('rename')->willReturnCallback(static fn(string $from, string $to): Result => $refuses($from) ? Result::fileSystemFailure('refused by the test') : $real->rename($from, $to));
        $transfer->method('removeEmptyWaitingFolder')->willReturnCallback(static fn(string $directory): bool => $real->removeEmptyWaitingFolder($directory));

        return $transfer;
    }

    /** @return list<string> The names in the title folder, its work folders included. */
    private function filesInTheTitle(): array
    {
        return array_values(array_diff(scandir($this->title) ?: [], ['.', '..']));
    }

    /**
     * Runs the export over the title's files and answers the title's report.
     *
     * @param list<TaskRunFile> $files
     */
    private function export(array $files, bool $dryRun = false, ?FileTransfer $transfer = null): string
    {
        $task = $this->task($dryRun, $transfer);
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
