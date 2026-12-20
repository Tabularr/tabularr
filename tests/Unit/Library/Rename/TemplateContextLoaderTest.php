<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Rename;

use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\ScanRequests;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatement;
use App\Core\Files\EpisodeTitles;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\Library\Rename\FilenameTemplateEngine;
use App\Library\Rename\TemplateContext;
use App\Library\Rename\TemplateContextLoader;
use App\Library\Rename\TemplateFieldValueSource;
use App\Library\Scanner\FilmFileRoleParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\FakeConnectionModule;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class TemplateContextLoaderTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testMissingSatellitesAndNullFieldsRemainAbsent(): void
    {
        $db = $this->openDatabase();
        $this->insertFileOnly($db, 1, 999);
        $db->exec('UPDATE media_files SET file_path = NULL, file_size = NULL');
        $context = $this->loader($db)->load([1])->getValue()[1];

        self::assertSame([null, null, null, null, false, null], [
            $context->values['title.title'], $context->values['file.folder_name'],
            $context->values['file.file_size'], $context->values['release.release_group'],
            array_key_exists('video.format', $context->values), $context->scope,
        ]);
    }

    /** The scope is the kind the title's stored kind names, so the dialog opens on its tokens. */
    public function testTheScopeIsTheKindOfTheTitle(): void
    {
        foreach (MediaKind::cases() as $kind) {
            $db = $this->openDatabase();
            $this->insertSeriesFile($db, 1, 'Show.mkv');
            $stmt = $db->prepare('UPDATE media_titles SET kind = :kind');
            self::assertInstanceOf(SqliteStatement::class, $stmt);
            $stmt->bindValue(':kind', $kind->titleKind(), SQLITE3_TEXT);
            $stmt->execute();

            self::assertSame($kind, $this->loader($db)->load([1])->getValue()[1]->scope, $kind->name);
        }
    }

    /**
     * A movie file that is not the feature carries its role: an extra by its path, a disc's own
     * clip, and a companion on an extra's item whose name no longer reads as one. A feature and a
     * series file in a folder named Extras carry none.
     */
    public function testAMovieFileThatIsNotTheFeatureCarriesItsRole(): void
    {
        $db = $this->openDatabase();
        $db->exec("INSERT INTO media_titles (id, title, title_path, kind, release_year, created_at, updated_at)
            VALUES (2, 'Metropolis', '/media/Metropolis (1927)', 'movie', 1927, '2020-01-01 00:00:00', '2020-01-01 00:00:00')");
        self::assertNotFalse($db->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES
            (20, 2, 'media', '2020-01-01 00:00:00', '2020-01-01 00:00:00'),
            (21, 2, 'extra', '2020-01-01 00:00:00', '2020-01-01 00:00:00')"));
        $this->insertFileOnly($db, 1, 20, 'Metropolis (1927)/Metropolis (1927).mkv');
        $this->insertFileOnly($db, 2, 20, 'Metropolis (1927)/Trailers/Teaser.mkv');
        $this->insertFileOnly($db, 3, 20, 'Metropolis (1927)/BDMV/STREAM/00800.m2ts');
        $this->insertFileOnly($db, 4, 21, 'Metropolis (1927)/Metropolis (1927)-trailer.en.srt');
        $this->insertSeriesFile($db, 5, 'show/Extras/Making Of.mkv');

        $roles = array_map(
            static fn(TemplateContext $context): ?string => $context->hasValue(FilenameTemplateEngine::FILM_ROLE_KEY) ? $context->print(FilenameTemplateEngine::FILM_ROLE_KEY) : null,
            $this->loader($db)->load([1, 2, 3, 4, 5])->getValue(),
        );
        ksort($roles);

        self::assertSame([1 => null, 2 => 'trailer', 3 => 'disc', 4 => 'other', 5 => null], $roles);
    }

    /**
     * A film's parts carry how many parts it has, counting the part numbers of the film's items
     * that hold a live file, and a film in one part carries nothing. Two versions of a film, such
     * as a 1080p and a 480p copy in one folder, are items of the same part number, because each
     * version has an item of its own, so they are one part and each keeps its rename.
     */
    public function testAFilmInPartsCarriesItsPartCount(): void
    {
        $db = $this->openDatabase();
        $db->exec("INSERT INTO media_titles (id, title, title_path, kind, release_year, created_at, updated_at) VALUES
            (3, 'Sherlock Jr.', '/media/Sherlock Jr. (1924)', 'movie', 1924, '2020-01-01 00:00:00', '2020-01-01 00:00:00'),
            (4, 'Nosferatu', '/media/Nosferatu (1922)', 'movie', 1922, '2020-01-01 00:00:00', '2020-01-01 00:00:00'),
            (5, 'Metropolis', '/media/Metropolis (1927)', 'movie', 1927, '2020-01-01 00:00:00', '2020-01-01 00:00:00')");
        self::assertNotFalse($db->exec("INSERT INTO media_items (id, media_title_id, part_number, kind, created_at, updated_at) VALUES
            (30, 3, 1, 'media', '2020-01-01 00:00:00', '2020-01-01 00:00:00'),
            (31, 3, 2, 'media', '2020-01-01 00:00:00', '2020-01-01 00:00:00'),
            (40, 4, 1, 'media', '2020-01-01 00:00:00', '2020-01-01 00:00:00'),
            (41, 4, 2, 'media', '2020-01-01 00:00:00', '2020-01-01 00:00:00'),
            (50, 5, 1, 'media', '2020-01-01 00:00:00', '2020-01-01 00:00:00'),
            (51, 5, 1, 'media', '2020-01-01 00:00:00', '2020-01-01 00:00:00')"));
        $this->insertFileOnly($db, 1, 30, 'Sherlock Jr. (1924)/Sherlock Jr. (1924) - cd1.mkv');
        $this->insertFileOnly($db, 2, 31, 'Sherlock Jr. (1924)/Sherlock Jr. (1924) - cd2.mkv');
        $this->insertFileOnly($db, 3, 40, 'Nosferatu (1922)/Nosferatu (1922).mkv');
        $this->insertFileOnly($db, 4, 41, 'Nosferatu (1922)/Nosferatu Part 2 (1922).mkv');
        $this->insertFileOnly($db, 5, 50, 'Metropolis (1927)/Metropolis (1927) [Bluray-1080p].mkv');
        $this->insertFileOnly($db, 6, 51, 'Metropolis (1927)/Metropolis (1927) [DVD-480p].mkv');
        $db->exec("UPDATE media_files SET deleted_at = '2020-01-02 00:00:00' WHERE id = 4");

        $parts = array_map(
            static fn(TemplateContext $context): ?int => $context->intOrNull(FilenameTemplateEngine::FILM_PARTS_KEY),
            $this->loader($db)->load([1, 2, 3, 5, 6])->getValue(),
        );
        ksort($parts);

        self::assertSame([1 => 2, 2 => 2, 3 => null, 5 => null, 6 => null], $parts);
    }

    /**
     * An episode in parts carries how many parts it has, counting the part numbers of the items
     * on its episode that hold a live file, so two files of one episode that are not parts, such
     * as a file that also holds the next episode, carry nothing.
     */
    public function testAnEpisodeInPartsCarriesItsPartCount(): void
    {
        $db = $this->openDatabase();
        $this->insertSeriesTitle($db);
        self::assertNotFalse($db->exec("INSERT INTO media_items (id, media_title_id, kind, part_number, created_at, updated_at) VALUES
            (11, 1, 'media', 2, '2020-01-01 00:00:00', '2020-01-01 00:00:00'),
            (12, 1, 'entry', 1, '2020-01-01 00:00:00', '2020-01-01 00:00:00'),
            (13, 1, 'entry', 1, '2020-01-01 00:00:00', '2020-01-01 00:00:00')"));
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, absolute_number, name, release_date)
            VALUES (2, 1, 1, 2, 2, 'Episode Title 2', '2010-01-08'), (3, 1, 1, 3, 3, 'Episode Title 3', '2010-01-15')");
        $db->exec('INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position) VALUES (1, 11, 1, 1), (2, 12, 1, 1), (3, 12, 1, 2), (3, 13, 1, 1)');
        $this->insertFileOnly($db, 1, 10, 'Show - S01E01 - pt1.mkv');
        $this->insertFileOnly($db, 2, 11, 'Show - S01E01 - pt2.mkv');
        $this->insertFileOnly($db, 3, 12, 'Show - S01E02-E03.mkv');
        $this->insertFileOnly($db, 4, 13, 'Show - S01E03.mkv');

        $parts = array_map(
            static fn(TemplateContext $context): ?int => $context->intOrNull(FilenameTemplateEngine::EPISODE_PARTS_KEY),
            $this->loader($db)->load([1, 2, 3, 4])->getValue(),
        );
        ksort($parts);
        self::assertSame([1 => 2, 2 => 2, 3 => null, 4 => null], $parts);

        $db->exec("UPDATE media_files SET deleted_at = '2020-01-02 00:00:00' WHERE id = 2");
        self::assertNull($this->loader($db)->load([1])->getValue()[1]->intOrNull(FilenameTemplateEngine::EPISODE_PARTS_KEY), 'A part whose file is gone leaves the episode whole.');
    }

    /**
     * A part whose other parts no scan has registered yet is still a part, because a run over a
     * folder no scan has read registers each file only when it reaches it, so its pt1 came
     * before the library knew of the pt2. A lone pt2 and a video beside other episodes are not.
     */
    public function testAPartWhoseOtherPartsAreOnlyOnDiskCarriesItsPartCount(): void
    {
        $folder = $this->createTemporaryDirectory('template-parts-on-disk');
        foreach (['Show - S01E01 - pt1.mkv', 'Show - S01E01 - pt2.mkv', 'Show - S01E01 - pt1.nfo', 'Show - S01E02 - pt2.mkv', 'Show - S01E03.mkv'] as $name) {
            file_put_contents($folder . '/' . $name, 'x');
        }
        $db = $this->openDatabase();
        $this->insertSeriesTitle($db);
        $db->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES
            (11, 1, 'media', '2020-01-01 00:00:00', '2020-01-01 00:00:00'),
            (12, 1, 'entry', '2020-01-01 00:00:00', '2020-01-01 00:00:00')");
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, absolute_number, name, release_date)
            VALUES (2, 1, 1, 2, 2, 'Episode Title 2', '2010-01-08'), (3, 1, 1, 3, 3, 'Episode Title 3', '2010-01-15')");
        $db->exec('INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position) VALUES (2, 11, 1, 1), (3, 12, 1, 1)');
        $this->insertFileOnly($db, 1, 10, 'Show - S01E01 - pt1.mkv', $folder);
        $this->insertFileOnly($db, 2, 11, 'Show - S01E02 - pt2.mkv', $folder);
        $this->insertFileOnly($db, 3, 12, 'Show - S01E03.mkv', $folder);

        $parts = array_map(
            static fn(TemplateContext $context): ?int => $context->intOrNull(FilenameTemplateEngine::EPISODE_PARTS_KEY),
            $this->loader($db)->load([1, 2, 3])->getValue(),
        );
        ksort($parts);
        self::assertSame([1 => 2, 2 => null, 3 => null], $parts);

        $filmFolder = $this->createTemporaryDirectory('template-film-parts-on-disk');
        foreach (['Sherlock Jr. (1924) - cd1.mkv', 'Sherlock Jr. (1924) - cd2.mkv'] as $name) {
            file_put_contents($filmFolder . '/' . $name, 'x');
        }
        $db->exec("INSERT INTO media_titles (id, title, title_path, kind, release_year, created_at, updated_at)
            VALUES (3, 'Sherlock Jr.', '" . $filmFolder . "', 'movie', 1924, '2020-01-01 00:00:00', '2020-01-01 00:00:00')");
        $db->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES (30, 3, 'media', '2020-01-01 00:00:00', '2020-01-01 00:00:00')");
        $this->insertFileOnly($db, 4, 30, 'Sherlock Jr. (1924) - cd1.mkv', $filmFolder);
        self::assertSame(2, $this->loader($db)->load([4])->getValue()[4]->intOrNull(FilenameTemplateEngine::FILM_PARTS_KEY), 'A film part whose cd2 no scan has registered is still a part.');
    }

    /** A track prints Lidarr's tokens from the album title, its artist, the disc and the track. */
    public function testATrackFillsTheMusicTokens(): void
    {
        $db = $this->openDatabase();
        $db->exec("INSERT INTO media_titles (id, title, title_path, kind, artist, release_year, created_at, updated_at)
            VALUES (1, 'Destino', '/music/Alamat/Destino', 'album', 'Alamat', 2025, '2020-01-01 00:00:00', '2020-01-01 00:00:00')");
        $db->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at)
            VALUES (10, 1, 'media', '2020-01-01 00:00:00', '2020-01-01 00:00:00')");
        $db->exec('INSERT INTO media_volumes (id, media_title_id, number, name) VALUES (1, 1, 2, NULL)');
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, name)
            VALUES (1, 1, 1, 3, 'Hapag')");
        $db->exec('INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position) VALUES (1, 10, 1, 1)');
        $this->insertFileOnly($db, 1, 10, '03 - Hapag.flac');
        $context = $this->loader($db)->load([1])->getValue()[1];

        self::assertSame(MediaKind::Music, $context->scope);
        self::assertSame(
            ['releaseyear' => 2025, 'artistname' => 'Alamat', 'albumtitle' => 'Destino', 'medium' => 2, 'track' => 3, 'tracktitle' => 'Hapag'],
            array_intersect_key($context->values, array_flip(['artistname', 'albumtitle', 'releaseyear', 'medium', 'track', 'tracktitle'])),
        );
    }

    public function testLoaderPreservesSeparatorsInMetadataAndExtractsWindowsFolderNames(): void
    {
        $db = $this->openDatabase();
        $this->insertSeriesFile($db, 1, 'Show.mkv');
        $db->exec("UPDATE media_titles SET title = 'North/South\\East'");
        $db->exec("UPDATE media_files SET file_path = 'C:\\Media\\Artist\\Show.mkv'");
        $context = $this->loader($db)->load([1])->getValue()[1];

        self::assertSame(['North/South\\East', 'Artist'], [
            $context->values['title.title'], $context->values['file.folder_name'],
        ]);
    }

    public function testCatalogFailureDoesNotProducePartialContexts(): void
    {
        $db = $this->openDatabase();
        $this->insertSeriesFile($db, 1, 'Show.mkv');
        $failure = Result::databaseFailure('Catalog unavailable');
        $fields = self::createStub(TemplateFieldValueSource::class);
        $fields->method('load')->willReturn($failure);

        self::assertSame($failure, $this->loader($db, $fields)->load([1]));
    }

    public function testLoadEmptyIdsReturnsEmpty(): void
    {
        $loader = $this->loader($this->openDatabase());
        $result = $loader->load([]);
        self::assertTrue($result->isSuccess());
        self::assertSame([], $result->getValue());
    }

    public function testCustomFormatsOmitFlagZeroAndSortByName(): void
    {
        $db = $this->openDatabase();
        $this->insertSeriesFile($db, 1, 'Show.mkv');
        $db->exec("INSERT INTO mediamanager_custom_formats (id, connection_id, remote_id, name, include_when_renaming)
            VALUES (1, 1, 10, 'HDR10', 1), (2, 1, 11, 'AMZN', 1), (3, 1, 12, 'NF', 0)");
        $db->exec("INSERT INTO mediamanager_files (id, media_file_id, remote_file_id, quality_name, created_at, updated_at, connection_id, service)
            VALUES (1, 1, 1, 'WEBDL-1080p', '2020-01-01 00:00:00', '2020-01-01 00:00:00', 1, 'sonarr')");
        $db->exec('INSERT INTO mediamanager_file_custom_formats (mediamanager_file_id, mediamanager_custom_format_id, position)
            VALUES (1, 3, 1), (1, 2, 2), (1, 1, 3)');

        $result = $this->loader($db)->load([1]);
        self::assertTrue($result->isSuccess());
        $ctx = $result->getValue()[1];
        self::assertSame('AMZN HDR10', $ctx->print('customformats'));
        self::assertSame('AMZN', $ctx->print('customformat:AMZN'));
        self::assertFalse($ctx->hasValue('customformat:NF'));
        self::assertSame('WEBDL-1080p', $ctx->print('qualityfull'));
    }

    /** Custom formats use the first media manager whose library kind maps to the title kind. */
    public function testCustomFormatsResolveAFakeMediaManagerByLibraryKind(): void
    {
        FakeConnectionModule::$descriptors = [
            new ConnectionTypeDescriptor(
                type: 'fakeserver',
                role: ConnectionRole::MediaServer,
                label: 'Fake Server',
                defaultPort: 9000,
                logo: null,
                scanRequestsDefault: ScanRequests::All,
                libraryKind: MediaKind::Music,
            ),
            new ConnectionTypeDescriptor(
                type: 'fakemanager',
                role: ConnectionRole::MediaManager,
                label: 'Fake Manager',
                defaultPort: 9001,
                logo: null,
                scanRequestsDefault: ScanRequests::Off,
                libraryKind: MediaKind::Music,
            ),
            new ConnectionTypeDescriptor(
                type: 'latermanager',
                role: ConnectionRole::MediaManager,
                label: 'Later Manager',
                defaultPort: 9002,
                logo: null,
                scanRequestsDefault: ScanRequests::Off,
                libraryKind: MediaKind::Music,
            ),
        ];
        try {
            ConnectionTypes::install([FakeConnectionModule::class]);
            $db = $this->openDatabase();
            $this->insertSeriesFile($db, 1, 'Album.flac');
            $db->exec("UPDATE media_titles SET kind = 'album'");
            $db->exec("INSERT INTO connections (id, type) VALUES
                (2, 'fakeserver'), (3, 'fakemanager'), (4, 'latermanager')");
            $db->exec("INSERT INTO mediamanager_custom_formats (id, connection_id, remote_id, name, include_when_renaming)
                VALUES (1, 2, 10, 'Wrong server', 1), (2, 3, 10, 'Album format', 1), (3, 4, 10, 'Wrong manager', 1)");
            $db->exec("INSERT INTO mediamanager_files (id, media_file_id, connection_id, service, remote_file_id)
                VALUES (1, 1, 3, 'fakemanager', 1)");
            $db->exec('INSERT INTO mediamanager_file_custom_formats (mediamanager_file_id, mediamanager_custom_format_id, position)
                VALUES (1, 2, 1)');

            $result = $this->loader($db)->load([1]);
            self::assertTrue($result->isSuccess());
            $context = $result->getValue()[1];
            self::assertSame('Album format', $context->print('customformats'));
            self::assertSame('Album format', $context->print('customformat:Album format'));
            self::assertSame('Album format', $context->print('mediamanager_file.custom_formats'));
            self::assertFalse($context->hasValue('customformat:Wrong server'));
            self::assertFalse($context->hasValue('customformat:Wrong manager'));
        } finally {
            FakeConnectionModule::$descriptors = [];
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
        }
    }

    public function testAudioLanguagesAggregateEveryStream(): void
    {
        $db = $this->openDatabase();
        $this->insertSeriesFile($db, 1, 'Show.mkv');
        $db->exec("INSERT INTO mediainfo_audio_tracks (media_file_id, stream_kind_order, stream_order, format, channels, language_normalized)
            VALUES (1, 1, 1, 'E-AC-3', 6, 'en'), (1, 2, 2, 'AAC', 2, 'ja')");
        $db->exec("INSERT INTO mediainfo_video_tracks (media_file_id, stream_kind_order, stream_order, format, encoded_library_name, bit_depth, hdr_format)
            VALUES (1, 1, NULL, 'AVC', 'x264', 8, 'HDR10')");

        $ctx = $this->loader($db)->load([1])->getValue()[1];
        self::assertSame('[EN+JA]', $ctx->print('mediainfoaudiolanguagesall'));
        self::assertSame('[EN+JA]', $ctx->print('mediainfoaudiolanguages'));
        self::assertSame('x264', $ctx->print('mediainfovideocodec'));
        self::assertSame('EAC3', $ctx->print('mediainfoaudiocodec'));
        self::assertSame('5.1', $ctx->print('mediainfoaudiochannels'));
        self::assertSame('HDR10', $ctx->print('mediainfovideodynamicrangetype'));
    }

    /**
     * MediaInfo names HDR10 by its standard, `SMPTE ST 2086`, and puts HDR10 in the format's
     * compatibility, so the dynamic range tokens read the two together, as Edit Tracks does.
     */
    public function testTheDynamicRangeTokensReadTheHdrCompatibility(): void
    {
        $db = $this->openDatabase();
        $this->insertSeriesFile($db, 1, 'Show.mkv');
        $this->insertSeriesFile($db, 2, 'Other.mkv');
        $db->exec("INSERT INTO mediainfo_video_tracks (media_file_id, stream_kind_order, stream_order, format, encoded_library_name, bit_depth, hdr_format, hdr_format_compatibility)
            VALUES (1, 1, NULL, 'HEVC', 'x265', 10, 'SMPTE ST 2086', 'HDR10'),
                   (2, 1, NULL, 'HEVC', 'x265', 10, 'Dolby Vision / SMPTE ST 2086', 'HDR10 / HDR10')");

        $contexts = $this->loader($db)->load([1, 2])->getValue();

        self::assertSame(['HDR10', 'HDR'], [$contexts[1]->print('mediainfovideodynamicrangetype'), $contexts[1]->print('mediainfovideodynamicrange')]);
        self::assertSame(['DV HDR10', 'HDR'], [$contexts[2]->print('mediainfovideodynamicrangetype'), $contexts[2]->print('mediainfovideodynamicrange')]);
    }

    public function testQualityPrefersServarrThenReleaseFacts(): void
    {
        $db = $this->openDatabase();
        $this->insertSeriesFile($db, 1, 'Show.mkv');
        $db->exec("INSERT INTO media_file_releases (media_file_id, quality_name, release_group, proper, parsed_from, parser_version, created_at, updated_at)
            VALUES (1, 'HDTV-720p', 'LAZY', 1, 'Show.mkv', 1, '2020-01-01 00:00:00', '2020-01-01 00:00:00')");

        $withoutServarr = $this->loader($db)->load([1])->getValue()[1];
        self::assertSame('HDTV-720p Proper', $withoutServarr->print('qualityfull'));
        self::assertSame('LAZY', $withoutServarr->print('releasegroup'));

        $db->exec("INSERT INTO mediamanager_files (media_file_id, remote_file_id, quality_name, release_group, created_at, updated_at, connection_id, service)
            VALUES (1, 9, 'WEBDL-1080p', 'NTb', '2020-01-01 00:00:00', '2020-01-01 00:00:00', 1, 'sonarr')");
        $withServarr = $this->loader($db)->load([1])->getValue()[1];
        self::assertSame('WEBDL-1080p Proper', $withServarr->print('qualityfull'));
        self::assertSame('NTb', $withServarr->print('releasegroup'));
    }

    /** A media manager whose connection is off gives a name nothing, so the release facts name the quality. */
    public function testAMediaManagerThatIsOffGivesTheNameNothing(): void
    {
        $db = $this->openDatabase();
        $this->insertSeriesFile($db, 1, 'Show.mkv');
        $db->exec("INSERT INTO media_file_releases (media_file_id, quality_name, release_group, parsed_from, parser_version, created_at, updated_at)
            VALUES (1, 'HDTV-720p', 'LAZY', 'Show.mkv', 1, '2020-01-01 00:00:00', '2020-01-01 00:00:00')");
        $db->exec("INSERT INTO mediamanager_files (media_file_id, remote_file_id, quality_name, release_group, created_at, updated_at, connection_id, service)
            VALUES (1, 9, 'WEBDL-1080p', 'NTb', '2020-01-01 00:00:00', '2020-01-01 00:00:00', 1, 'sonarr')");
        $db->exec("INSERT INTO mediamanager_entries (media_entry_id, connection_id, service, title) VALUES (1, 1, 'sonarr', 'Sonarr Episode')");
        $db->exec('UPDATE connections SET enabled = 0 WHERE id = 1');

        $context = $this->loader($db)->load([1])->getValue()[1];

        self::assertSame('HDTV-720p', $context->print('qualityfull'));
        self::assertSame('LAZY', $context->print('releasegroup'));
        self::assertNotSame('Sonarr Episode', $context->print('episodetitle'));
    }

    public function testExplicitLocalReleaseOverridesWinInRenameEvenWhenCleared(): void
    {
        $db = $this->openDatabase();
        $this->insertSeriesFile($db, 1, 'Show.mkv');
        $db->exec("INSERT INTO media_file_releases (media_file_id, quality_name, release_group, overrides_json, notes, parsed_from, parser_version, created_at, updated_at)
            VALUES (1, 'LOCAL', NULL, '[\"quality_name\",\"release_group\"]', 'Keep', 'Show.mkv', 1, '2020-01-01', '2020-01-01')");
        $db->exec("INSERT INTO mediamanager_files (media_file_id, remote_file_id, quality_name, release_group, created_at, updated_at, connection_id, service)
            VALUES (1, 9, 'WEBDL-1080p', 'REMOTE', '2020-01-01', '2020-01-01', 1, 'sonarr')");
        $ctx = $this->loader($db)->load([1])->getValue()[1];
        self::assertSame('LOCAL', $ctx->print('qualitytitle'));
        self::assertSame('', $ctx->print('releasegroup'));
        self::assertSame('Keep', $ctx->print('release.notes'));
    }

    /**
     * An id with no media_files row behind it is absent from the result.
     *
     * Synthesizing an empty context for it renders every token blank, which is a rename
     * to the bare extension rather than a skip.
     */
    public function testAnIdWithNoRowIsAbsentRatherThanAnEmptyContext(): void
    {
        $db = $this->openDatabase();
        $this->insertSeriesFile($db, 1, 'Show.mkv');

        $result = $this->loader($db)->load([1, 4242]);
        self::assertTrue($result->isSuccess());
        $contexts = $result->getValue();
        self::assertArrayHasKey(1, $contexts);
        self::assertArrayNotHasKey(4242, $contexts);
    }

    public function testEntryCountReportsEveryEntryTheItemCovers(): void
    {
        $db = $this->openDatabase();
        $this->insertSeriesFile($db, 1, 'Show.mkv');
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, absolute_number, name, release_date)
            VALUES (2, 1, 1, 2, 2, 'Episode Title 2', '2010-01-08')");
        $db->exec('INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position) VALUES (2, 10, 1, 2)');

        $ctx = $this->loader($db)->load([1])->getValue()[1];
        self::assertSame(2, $ctx->intOrNull('entry.count'));
        // Position 1 still decides which entry the single-episode tokens print.
        self::assertSame(1, $ctx->intOrNull('episode'));
    }

    public function testEpisodesInARowCarryTheirLastNumbersAndJoinedTitles(): void
    {
        $db = $this->openDatabase();
        $this->insertSeriesFile($db, 1, 'Show.mkv');
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, absolute_number, name, release_date)
            VALUES (2, 1, 1, 2, 2, 'Episode Title 2', '2010-01-08'), (3, 1, 1, 3, 3, 'Episode Title 3', '2010-01-15')");
        $db->exec('INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position) VALUES (2, 10, 1, 2), (3, 10, 1, 3)');

        $ctx = $this->loader($db)->load([1])->getValue()[1];

        self::assertSame(3, $ctx->intOrNull('lastepisode'));
        self::assertSame(3, $ctx->intOrNull('lastabsolute'));
        self::assertSame('Episode Title 1 + Episode Title 2 + Episode Title 3', $ctx->print('episodetitle'));
        self::assertSame('Episode Title 1 and Episode Title 2 and Episode Title 3', $ctx->print('episodecleantitle'));
        self::assertSame('Episode Title 1', $ctx->print('entry.name'));
        self::assertEquals(
            new EpisodeTitles(['Episode Title 1', 'Episode Title 2', 'Episode Title 3'], ['Episode Title 1', 'Episode Title 2', 'Episode Title 3']),
            $ctx->episodeTitles,
            'A rename hands the titles to Long Name Handling with the name it writes.',
        );
    }

    /**
     * What Sonarr 4.0.20.3012 answered on the lab on 2026-12-15 for the CleanTitle token, whose rule
     * was the same for the Standard, the Daily, and the Anime format.
     *
     * @return iterable<string, array{string, ?string, string, string}>
     */
    public static function endingsAsSonarrWritesThem(): iterable
    {
        yield 'a dot' => ['Let it R.I.P.', null, 'Let it R.I.P', 'Let it R.I.P'];
        yield 'a question mark' => ['Who?', null, 'Who', 'Who'];
        yield 'a mix with spaces' => ['Trail.?. .', null, 'Trail', 'Trail'];
        yield 'a question mark before another character stays' => ['Really?!', null, 'Really!!', 'Really!!'];
        yield 'a title of nothing else is empty' => ['. . ?', null, '', ''];
        yield 'one character of an ellipsis is no dot' => ['Wait…', null, 'Wait…', 'Wait…'];
        yield 'the start stays' => ['?What', null, '!What', '!What'];
        yield 'each title of two' => ['Let it R.I.P.', 'Let it Go.', 'Let it R.I.P + Let it Go', 'Let it R.I.P and Let it Go'];
        yield 'two titles the endings told apart are one' => ['Same?', 'Same.', 'Same', 'Same'];
        yield 'two titles of nothing else are empty' => ['...', '???', '', ''];
        yield 'one of two is nothing else' => ['???', 'Named', '+ Named', 'and Named'];
        yield 'an ampersand and a slash' => ['A & B?', 'C/D.', 'A & B + C+D', 'A and B and C D'];
    }

    #[DataProvider('endingsAsSonarrWritesThem')]
    public function testAnEpisodeTitleEndsAsSonarrWritesIt(string $first, ?string $second, string $title, string $cleanTitle): void
    {
        $db = $this->openDatabase();
        $this->insertSeriesFile($db, 1, 'Show.mkv');
        $db->exec("UPDATE media_entries SET name = '" . \SQLite3::escapeString($first) . "' WHERE id = 1");
        if ($second !== null) {
            $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, absolute_number, name, release_date)
                VALUES (2, 1, 1, 2, 2, '" . \SQLite3::escapeString($second) . "', '2010-01-08')");
            $db->exec('INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position) VALUES (2, 10, 1, 2)');
        }

        $ctx = $this->loader($db)->load([1])->getValue()[1];

        self::assertSame("x[{$title}]", FilenameTemplateEngine::render('x[{Episode Title}]', $ctx)->stem ?? '' ?: 'x[]');
        self::assertSame("x[{$cleanTitle}]", FilenameTemplateEngine::render('x[{Episode CleanTitle}]', $ctx)->stem ?? '' ?: 'x[]');
        self::assertSame($first, $ctx->print('entry.name'), 'The field token prints the title as the library holds it.');
    }

    /**
     * Sonarr's own answers for the titles of a file of one, two, and three episodes, in each of the
     * three episode formats, and the context the JavaScript engine is held to with the same names.
     *
     * @return iterable<string, array{list<string>, array<string, string>, array<string, string>}>
     */
    public static function namesOfSonarr(): iterable
    {
        $fixture = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/Fixtures/sonarr-episode-titles.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($fixture);
        /** @var list<array{titles: list<string>, names: array<string, string>, context: array<string, string>}> $cases */
        $cases = $fixture['cases'];
        self::assertGreaterThan(100, count($cases));
        foreach ($cases as $index => $case) {
            yield $index . ' ' . implode(' | ', $case['titles']) => [$case['titles'], $case['names'], $case['context']];
        }
    }

    /**
     * @param list<string> $titles
     * @param array<string, string> $names
     * @param array<string, string> $context
     */
    #[DataProvider('namesOfSonarr')]
    public function testAFileIsNamedAsSonarrNamesIt(array $titles, array $names, array $context): void
    {
        $db = $this->openDatabase();
        $this->insertSeriesFile($db, 1, 'Show.mkv');
        $db->exec("INSERT INTO mediamanager_titles (id, media_title_id, connection_id, service) VALUES (1, 1, 1, 'sonarr')");
        $db->exec("INSERT INTO connection_versions VALUES ('main', '4.0.20.3012')");
        foreach ($titles as $index => $title) {
            $number = $index + 1;
            $name = \SQLite3::escapeString($title);
            if ($number === 1) {
                $db->exec("UPDATE media_entries SET name = '{$name}' WHERE id = 1");
                continue;
            }
            $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, absolute_number, name, release_date)
                VALUES ({$number}, 1, 1, {$number}, {$number}, '{$name}', '2010-01-08')");
            $db->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position) VALUES ({$number}, 10, 1, {$number})");
        }

        $ctx = $this->loader($db)->load([1])->getValue()[1];

        self::assertSame($context, array_filter(
            $ctx->values,
            static fn(mixed $value, string $key): bool => $value !== null && preg_match('/^episode(clean)?title(:|$)/', $key) === 1,
            ARRAY_FILTER_USE_BOTH,
        ));
        foreach (['S{season:00}E{episode:00}', 'S{season:00}E{episode:00} {Air-Date}', 'S{season:00}E{episode:00} {absolute:000}'] as $format) {
            foreach ($names as $token => $expected) {
                $rendered = FilenameTemplateEngine::render($format . ' x[' . $token . ']x', $ctx)->stem ?? '';
                self::assertStringEndsWith($expected === '' ? ' xx' : " x[{$expected}]x", $rendered, $token);
            }
        }
    }

    /**
     * A range runs from the lowest episode to the highest, whatever order the item links its
     * entries in. Episode 2 is linked first here, and the file still names episodes 1 to 2.
     */
    public function testARangeStartsAtTheLowestEpisodeWhateverTheLinkOrder(): void
    {
        $db = $this->openDatabase();
        $this->insertSeriesFile($db, 1, 'Show.mkv');
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, absolute_number, name, release_date)
            VALUES (2, 1, 1, 2, 2, 'Episode Title 2', '2010-01-08')");
        $db->exec('UPDATE media_entry_items SET position = 2 WHERE media_entry_id = 1');
        $db->exec('INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position) VALUES (2, 10, 1, 1)');

        $ctx = $this->loader($db)->load([1])->getValue()[1];

        self::assertSame(1, $ctx->intOrNull('episode'));
        self::assertSame(2, $ctx->intOrNull('lastepisode'));
        self::assertSame(1, $ctx->intOrNull('absolute'));
        self::assertSame(2, $ctx->intOrNull('lastabsolute'));
    }

    public function testEpisodesWithAGapCarryNoLastNumber(): void
    {
        $db = $this->openDatabase();
        $this->insertSeriesFile($db, 1, 'Show.mkv');
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, absolute_number, name, release_date)
            VALUES (2, 1, 1, 3, 3, 'Episode Title 3', '2010-01-15')");
        $db->exec('INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position) VALUES (2, 10, 1, 2)');

        $ctx = $this->loader($db)->load([1])->getValue()[1];

        self::assertSame(2, $ctx->intOrNull('entry.count'));
        self::assertNull($ctx->intOrNull('lastepisode'));
        self::assertNull($ctx->intOrNull('lastabsolute'));
        self::assertSame([[1, 1], [1, 3]], $ctx->episodes, 'A text a person reads names both.');
        self::assertSame(['scope', 'values'], array_keys($ctx->toArray()), 'No file name spells them, so the dialog is not handed them.');
    }

    /** Episode 1 of one season and episode 2 of the next are no run, so no name of the file is a range. */
    public function testEpisodesOfTwoSeasonsCarryNoLastNumber(): void
    {
        $db = $this->openDatabase();
        $this->insertSeriesFile($db, 1, 'Show.mkv');
        $db->exec('INSERT INTO media_volumes (id, media_title_id, number) VALUES (2, 1, 2)');
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, absolute_number, name, release_date)
            VALUES (2, 2, 1, 2, 12, 'Episode Title 2', '2010-01-15')");
        $db->exec('INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position) VALUES (2, 10, 1, 2)');

        $ctx = $this->loader($db)->load([1])->getValue()[1];

        self::assertNull($ctx->intOrNull('lastepisode'));
        self::assertSame([[1, 1], [2, 2]], $ctx->episodes);
    }

    public function testASingleEntryFileReportsACountOfOne(): void
    {
        $db = $this->openDatabase();
        $this->insertSeriesFile($db, 1, 'Show.mkv');

        $ctx = $this->loader($db)->load([1])->getValue()[1];
        self::assertSame(1, $ctx->intOrNull('entry.count'));
        self::assertNull($ctx->intOrNull('lastepisode'));
        self::assertSame('Episode Title 1', $ctx->print('episodetitle'));
    }

    /**
     * Every clean title token of a title with such letters is written as its media manager writes it:
     * Sonarr 4 keeps them, and Sonarr 5, Radarr, a connection no version is known of, and a title no
     * media manager has get plain letters. The other title tokens keep theirs.
     *
     * @param string|null $version The version of the connection that holds the title, or null when nobody has seen it.
     */
    #[DataProvider('managers')]
    public function testACleanTitleHasTheLettersItsMediaManagerWrites(MediaKind $kind, ?string $holder, ?string $version, ?string $libraryManager, string $clean): void
    {
        $db = $this->openDatabase();
        $this->insertFullyPopulatedFile($db);
        $db->exec('DELETE FROM connections');
        $db->exec('DELETE FROM mediamanager_titles');
        $db->exec("UPDATE media_titles SET title = 'The Café Ðuß & Œuvre', kind = '" . $kind->titleKind() . "'");
        $db->exec("UPDATE media_title_details SET collection = 'The Café Ðuß & Œuvre'");
        $db->exec("UPDATE media_entries SET name = 'Café Ðuß & Œuvre'");
        foreach ([7 => $holder, 8 => $libraryManager] as $id => $type) {
            if ($type !== null) {
                $db->exec("INSERT INTO connections (id, config_key, type) VALUES ($id, 'c$id', '$type')");
            }
        }
        if ($holder !== null) {
            $db->exec("INSERT INTO mediamanager_titles (id, media_title_id, connection_id, service, original_title) VALUES (1, 1, 7, '$holder', 'The Café Ðuß & Œuvre')");
        }
        if ($libraryManager !== null) {
            $db->exec("INSERT INTO libraries (id, kind) VALUES (1, 'library')");
            $db->exec("INSERT INTO library_paths (id, library_id, path, media_manager_connection_id) VALUES (1, 1, '/show', 8)");
        }
        if ($version !== null) {
            $db->exec("INSERT INTO connection_versions VALUES ('" . ($holder === null ? 'c8' : 'c7') . "', '$version')");
        }
        if ($holder !== null && $libraryManager !== null) {
            $db->exec("INSERT INTO connection_versions VALUES ('c8', '4.0.20.3012')");
        }

        $values = $this->loader($db)->load([1])->getValue()[1];

        $expected = ['seriescleantitle' => "The $clean", 'seriescleantitleyear' => "The $clean 2010", 'seriescleantitlewithoutyear' => "The $clean",
            'seriescleantitlethe' => "$clean, The", 'seriescleantitletheyear' => "$clean, The 2010", 'seriescleantitlethewithoutyear' => "$clean, The",
            'moviecleantitle' => "The $clean", 'moviecleantitlethe' => "$clean, The", 'moviecleancollectionthe' => "$clean, The", 'episodecleantitle' => $clean,
            'seriestitle' => 'The Café Ðuß & Œuvre', 'movietitle' => 'The Café Ðuß & Œuvre', 'moviecollection' => 'The Café Ðuß & Œuvre', 'episodetitle' => 'Café Ðuß & Œuvre'];
        if ($holder !== null) {
            $expected += ['moviecleanoriginaltitle' => "The $clean", 'movieoriginaltitle' => 'The Café Ðuß & Œuvre'];
        }
        foreach ($expected as $token => $text) {
            self::assertSame($text, $values->print($token), $token);
        }
    }

    /** @return iterable<string, array{MediaKind, ?string, ?string, ?string, string}> */
    public static function managers(): iterable
    {
        $kept = 'Café Ðuß and Œuvre';
        $plain = 'Cafe Duss and OEuvre';
        $radarr = 'Cafe Ðuss and OEuvre';
        yield 'Sonarr 4 holds the series' => [MediaKind::Series, 'sonarr', '4.0.20.3012', null, $kept];
        yield 'Sonarr 5 holds the series' => [MediaKind::Series, 'sonarr', '5.0.0.2742', null, $plain];
        yield 'nobody has seen the version of the Sonarr that holds it' => [MediaKind::Series, 'sonarr', null, null, $plain];
        yield 'Sonarr 5 holds a series in a library of a Sonarr 4' => [MediaKind::Series, 'sonarr', '5.0.0.2742', 'sonarr', $plain];
        yield 'no Sonarr holds it yet in a library of a Sonarr 4' => [MediaKind::Series, null, '4.0.20.3012', 'sonarr', $kept];
        yield 'no media manager has the series' => [MediaKind::Series, null, null, null, $plain];
        yield 'Radarr holds the movie' => [MediaKind::Movie, 'radarr', '7.0.3.10918', null, $radarr];
        yield 'an early Radarr holds the movie' => [MediaKind::Movie, 'radarr', '4.7.5.7809', null, $radarr];
        yield 'no media manager has the movie' => [MediaKind::Movie, null, null, null, $radarr];
    }

    /**
     * Every series title token of a title is the text Sonarr 4 and Sonarr 5 wrote for it in the lab,
     * with an article, a year in the title, and signs.
     *
     * @param array<string, string> $written What Sonarr wrote for each token.
     */
    #[DataProvider('seriesTitleTokensOfSonarr')]
    public function testASeriesTitleIsWrittenAsSonarrWritesIt(string $version, int $year, string $title, array $written): void
    {
        $db = $this->openDatabase();
        $this->insertSeriesFile($db, 1, 'Show.mkv');
        $db->exec("INSERT INTO mediamanager_titles (id, media_title_id, connection_id, service) VALUES (1, 1, 1, 'sonarr')");
        $db->exec("INSERT INTO connection_versions VALUES ('main', '$version')");
        $db->exec("UPDATE media_titles SET release_year = $year, title = '" . \SQLite3::escapeString($title) . "'");
        $context = $this->loader($db)->load([1])->getValue()[1];

        foreach ($written as $token => $expected) {
            // An empty token takes the brackets around it along.
            self::assertStringEndsWith($expected === '' ? ' xx' : " x[{$expected}]x", FilenameTemplateEngine::render('S{season:00}E{episode:00} x[{' . $token . '}]x', $context)->stem ?? '', $token);
        }
    }

    /** @return iterable<string, array{string, int, string, array<string, string>}> */
    public static function seriesTitleTokensOfSonarr(): iterable
    {
        /** @var array<string, array{year: int, titles: array<string, array<string, string>>}> $versions */
        $versions = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/Fixtures/sonarr-series-title-tokens.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($versions as $version => $answers) {
            foreach ($answers['titles'] as $title => $written) {
                yield $version . ' ' . $title => [$version, $answers['year'], (string) $title, $written];
            }
        }
    }

    /** The core field list stays aligned with the values buildContext sets directly. */
    public function testEverySupportedFieldIsSetOnAFullyPopulatedFile(): void
    {
        $db = $this->openDatabase();
        $this->insertFullyPopulatedFile($db);

        $ctx = $this->loader($db)->load([1])->getValue()[1];
        $missing = [];
        foreach (TemplateContextLoader::SUPPORTED_FIELDS as $key) {
            if (!array_key_exists($key, $ctx->values)) {
                $missing[] = $key;
            }
        }
        self::assertSame([], $missing, 'SUPPORTED_FIELDS names keys buildContext() never sets.');
    }

    public function testTvMazeIdPrefersTheTitleThenTheMediaManagerRow(): void
    {
        $db = $this->openDatabase();
        $this->insertFullyPopulatedFile($db);

        self::assertSame('333', $this->loader($db)->load([1])->getValue()[1]->print('tvmazeid'));

        $db->exec('UPDATE media_titles SET tvmaze_id = NULL');
        $db->exec('UPDATE mediamanager_titles SET tvmaze_id = 5529');
        self::assertSame('5529', $this->loader($db)->load([1])->getValue()[1]->print('tvmazeid'));
    }

    public function testNoSupportedFieldIsDeclaredTwice(): void
    {
        self::assertSame(
            TemplateContextLoader::SUPPORTED_FIELDS,
            array_values(array_unique(TemplateContextLoader::SUPPORTED_FIELDS)),
        );
    }

    /**
     * The loader asks the catalog for the fields it is given, and for none when it is given
     * none, so a template that names no `{group.field}` reads no catalog field.
     */
    public function testTheCatalogIsAskedForTheFieldsGivenAlone(): void
    {
        $db = $this->openDatabase();
        $this->insertSeriesFile($db, 1, 'Show.mkv');
        $fields = $this->createMock(TemplateFieldValueSource::class);
        $fields->expects(self::once())->method('load')->with([1], ['music.album'])
            ->willReturn(Result::successWithArray([1 => ['music.album' => 'Discovery']], 'catalog fields'));

        self::assertSame('Discovery', $this->loader($db, $fields)->load([1], ['music.album'])->getValue()[1]->print('music.album'));

        $none = $this->createMock(TemplateFieldValueSource::class);
        $none->expects(self::never())->method('load');
        self::assertSame('The Series Title', $this->loader($db, $none)->load([1], [])->getValue()[1]->print('title.title'));
    }

    public function testCatalogFieldValuesAreMergedIntoTheContext(): void
    {
        $db = $this->openDatabase();
        $this->insertSeriesFile($db, 1, 'Show.mkv');
        $fields = self::createStub(TemplateFieldValueSource::class);
        $fields->method('load')->willReturn(Result::successWithArray([
            1 => [
                'music.album' => 'Discovery',
                'audio.sampling_rate' => '48000 | 96000',
                'file.folder_name' => 'wrong folder',
            ],
        ], 'catalog fields'));

        $ctx = $this->loader($db, $fields)->load([1])->getValue()[1];

        self::assertSame('Discovery', $ctx->print('music.album'));
        self::assertSame('48000 | 96000', $ctx->print('audio.sampling_rate'));
        self::assertSame('media', $ctx->print('file.folder_name'));
    }

    public function testReleaseFlagsPrintTheirNameRatherThanOneOrZero(): void
    {
        $db = $this->openDatabase();
        $this->insertSeriesFile($db, 1, 'Show.mkv');
        $db->exec("INSERT INTO media_file_releases (media_file_id, quality_name, proper, repack, parsed_from, parser_version, created_at, updated_at)
            VALUES (1, 'HDTV-720p', 1, NULL, 'Show.mkv', 1, '2020-01-01 00:00:00', '2020-01-01 00:00:00')");

        $ctx = $this->loader($db)->load([1])->getValue()[1];
        self::assertSame('Proper', $ctx->print('release.proper'));
        self::assertSame('', $ctx->print('release.repack'));
    }

    public function testFiveHundredFilesUseTheSameStatementCountAsTwenty(): void
    {
        $countTwenty = $this->prepareCountForFileCount(20);
        $countFiveHundred = $this->prepareCountForFileCount(500);
        self::assertSame($countTwenty, $countFiveHundred);
        self::assertLessThanOrEqual(8, $countFiveHundred);
        self::assertGreaterThan(0, $countFiveHundred);
    }

    /**
     * Ids are chunked, so the 501st file starts a second round of the per-chunk
     * statements. The custom-format read is the one statement outside the loop.
     */
    public function testFiveHundredAndOneFilesCostOneExtraRound(): void
    {
        $countFiveHundred = $this->prepareCountForFileCount(500);
        $countFiveHundredOne = $this->prepareCountForFileCount(501);

        $perChunk = $countFiveHundred - 1;
        self::assertSame($countFiveHundred + $perChunk, $countFiveHundredOne);
    }

    private function prepareCountForFileCount(int $count): int
    {
        $db = $this->openDatabase();
        $this->insertSeriesTitle($db);
        for ($id = 1; $id <= $count; $id++) {
            $this->insertFileOnly($db, $id, 10);
        }
        $db->prepareCount = 0;
        $loader = $this->loader($db);
        $ids = range(1, $count);
        $result = $loader->load($ids);
        self::assertTrue($result->isSuccess());
        self::assertCount($count, $result->getValue());

        return $db->prepareCount;
    }

    private function loader(SqliteConnection $db, ?TemplateFieldValueSource $fields = null): TemplateContextLoader
    {
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($db);

        return new TemplateContextLoader(
            $library,
            self::createStub(LoggerInterface::class),
            new SqliteRunnerFactory(),
            new FilmFileRoleParser(),
            $fields,
        );
    }

    private function openDatabase(): CountingSqliteForTemplateContext
    {
        $db = new CountingSqliteForTemplateContext(':memory:');
        $db->exec('PRAGMA foreign_keys = OFF');
        $db->exec('CREATE TABLE media_titles (id INTEGER PRIMARY KEY, title TEXT, title_path TEXT, kind TEXT, artist TEXT, release_year INTEGER, tvdb_id INTEGER, tmdb_id INTEGER, imdb_id TEXT, tvmaze_id INTEGER, created_at TEXT, updated_at TEXT)');
        $db->exec('CREATE TABLE media_title_details (media_title_id INTEGER PRIMARY KEY, release_date TEXT, original_language TEXT, status TEXT, duration REAL, certification TEXT, studio TEXT, collection TEXT)');
        $db->exec('CREATE TABLE media_items (id INTEGER PRIMARY KEY, media_title_id INTEGER, part_number INTEGER NOT NULL DEFAULT 1, kind TEXT, created_at TEXT, updated_at TEXT, media_title_extra_id INTEGER, video_item_id INTEGER)');
        $db->exec('CREATE TABLE media_volumes (id INTEGER PRIMARY KEY, media_title_id INTEGER, number INTEGER, name TEXT)');
        $db->exec('CREATE TABLE media_entries (id INTEGER PRIMARY KEY, media_volume_id INTEGER, media_title_id INTEGER, number INTEGER, absolute_number INTEGER, name TEXT, duration REAL, release_date TEXT)');
        $db->exec('CREATE TABLE media_entry_items (media_entry_id INTEGER, media_item_id INTEGER, media_title_id INTEGER, position INTEGER)');
        $db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, media_item_id INTEGER, library_id INTEGER, file_path TEXT, filename TEXT, file_extension TEXT, file_size INTEGER, file_mtime INTEGER, deleted_at TEXT, created_at TEXT)');
        $db->exec('CREATE TABLE mediamanager_files (id INTEGER PRIMARY KEY, media_file_id INTEGER, connection_id INTEGER, service TEXT, remote_file_id TEXT, release_group TEXT, languages_json TEXT, quality_name TEXT, quality_source TEXT, quality_resolution INTEGER, edition TEXT, created_at TEXT, updated_at TEXT)');
        $db->exec('CREATE TABLE mediamanager_file_custom_formats (mediamanager_file_id INTEGER, mediamanager_custom_format_id INTEGER, position INTEGER)');
        $db->exec('CREATE TABLE media_file_releases (media_file_id INTEGER PRIMARY KEY, source TEXT, resolution INTEGER, quality_name TEXT, streaming_service TEXT, release_group TEXT, edition TEXT, proper INTEGER DEFAULT 0, repack INTEGER DEFAULT 0, version TEXT, overrides_json TEXT DEFAULT \'[]\', notes TEXT, revision_real INTEGER, parsed_from TEXT, parser_version INTEGER, created_at TEXT, updated_at TEXT)');
        $db->exec('CREATE TABLE mediamanager_titles (id INTEGER PRIMARY KEY, media_title_id INTEGER, connection_id INTEGER, service TEXT, tvdb_id INTEGER, tmdb_id INTEGER, imdb_id TEXT, tvmaze_id INTEGER, original_title TEXT, year INTEGER, certification TEXT)');
        $db->exec('CREATE TABLE mediamanager_entries (id INTEGER PRIMARY KEY, media_entry_id INTEGER, connection_id INTEGER, service TEXT, title TEXT, release_date TEXT, absolute_number INTEGER)');
        $db->exec('CREATE TABLE mediainfo_general_tracks (media_file_id INTEGER PRIMARY KEY, format TEXT, duration REAL, file_extension TEXT)');
        $db->exec('CREATE TABLE mediainfo_video_tracks (id INTEGER PRIMARY KEY AUTOINCREMENT, media_file_id INTEGER, stream_kind_order INTEGER, stream_order INTEGER, format TEXT, codec_id TEXT, encoded_library_name TEXT, bit_depth INTEGER, hdr_format TEXT, hdr_format_compatibility TEXT, width INTEGER, height INTEGER, language TEXT, language_normalized TEXT)');
        $db->exec('CREATE TABLE mediainfo_audio_tracks (id INTEGER PRIMARY KEY AUTOINCREMENT, media_file_id INTEGER, stream_kind_order INTEGER, stream_order INTEGER, format TEXT, format_profile TEXT, codec_id TEXT, format_additional_features TEXT, format_commercial_if_any TEXT, channels INTEGER, channel_positions TEXT, language TEXT, language_normalized TEXT)');
        $db->exec('CREATE TABLE mediainfo_text_tracks (id INTEGER PRIMARY KEY AUTOINCREMENT, media_file_id INTEGER, language TEXT, language_normalized TEXT)');
        $db->exec('CREATE TABLE mediamanager_custom_formats (id INTEGER PRIMARY KEY AUTOINCREMENT, connection_id INTEGER, remote_id INTEGER, name TEXT, include_when_renaming INTEGER DEFAULT 0)');
        $db->exec('CREATE TABLE connections (id INTEGER PRIMARY KEY, config_key TEXT, type TEXT, api_key TEXT NOT NULL DEFAULT \'key\', enabled INTEGER NOT NULL DEFAULT 1, deleted_at TEXT)');
        $db->exec('CREATE TABLE connection_versions (connection_config_key TEXT PRIMARY KEY, version TEXT)');
        $db->exec('CREATE TABLE libraries (id INTEGER PRIMARY KEY, kind TEXT)');
        $db->exec('CREATE TABLE library_paths (id INTEGER PRIMARY KEY, library_id INTEGER, path TEXT, media_manager_connection_id INTEGER, deleted_at TEXT)');
        $db->exec("INSERT INTO connections (id, config_key, type) VALUES (1, 'main', 'sonarr')");

        return $db;
    }

    private function insertSeriesTitle(SqliteConnection $db): void
    {
        $db->exec("INSERT INTO media_titles (id, title, title_path, kind, release_year, created_at, updated_at)
            VALUES (1, 'The Series Title', '/show', 'series', 2010, '2020-01-01 00:00:00', '2020-01-01 00:00:00')");
        $db->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at)
            VALUES (10, 1, 'media', '2020-01-01 00:00:00', '2020-01-01 00:00:00')");
        $db->exec('INSERT INTO media_volumes (id, media_title_id, number, name) VALUES (1, 1, 1, NULL)');
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, absolute_number, name, release_date)
            VALUES (1, 1, 1, 1, 1, 'Episode Title 1', '2010-01-01')");
        $db->exec('INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position) VALUES (1, 10, 1, 1)');
    }

    private function insertSeriesFile(SqliteConnection $db, int $fileId, string $filename): void
    {
        $this->insertSeriesTitle($db);
        $this->insertFileOnly($db, $fileId, 10, $filename);
    }

    /** Every table {@see TemplateContextLoader::buildContext()} reads, filled for one file. */
    private function insertFullyPopulatedFile(SqliteConnection $db): void
    {
        $db->exec("INSERT INTO media_titles (id, title, title_path, kind, release_year, tvdb_id, tmdb_id, imdb_id, tvmaze_id, created_at, updated_at)
            VALUES (1, 'The Series Title', '/show', 'series', 2010, 111, 222, 'tt0000001', 333, '2020-01-01 00:00:00', '2020-01-01 00:00:00')");
        $db->exec("INSERT INTO media_title_details (media_title_id, release_date, original_language, status, duration, certification, studio)
            VALUES (1, '2010-01-01', 'en', 'ended', 1800.0, 'TV-14', 'A Studio')");
        $db->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at)
            VALUES (10, 1, 'media', '2020-01-01 00:00:00', '2020-01-01 00:00:00')");
        $db->exec("INSERT INTO media_volumes (id, media_title_id, number, name) VALUES (1, 1, 1, 'Season One')");
        $db->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, absolute_number, name, duration, release_date)
            VALUES (1, 1, 1, 1, 1, 'Episode Title 1', 1500.0, '2010-01-01')");
        $db->exec('INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position) VALUES (1, 10, 1, 1)');
        $this->insertFileOnly($db, 1, 10);
        $db->exec("INSERT INTO mediamanager_files (media_file_id, remote_file_id, release_group, languages_json, quality_name,
                quality_source, quality_resolution, edition, created_at, updated_at, connection_id, service)
            VALUES (1, 9, 'NTb', '[\"en\"]', 'WEBDL-1080p', 'web', 1080, 'Extended Edition',
                '2020-01-01 00:00:00', '2020-01-01 00:00:00', 1, 'sonarr')");
        $db->exec("INSERT INTO media_file_releases (media_file_id, source, resolution, quality_name, streaming_service,
                release_group, edition, proper, repack, version, parsed_from, parser_version, created_at, updated_at)
            VALUES (1, 'webdl', 1080, 'WEBDL-1080p', 'amzn', 'NTb', 'Extended Edition', 1, 1, 'v2',
                'Show.mkv', 1, '2020-01-01 00:00:00', '2020-01-01 00:00:00')");
        $db->exec("INSERT INTO mediamanager_titles (id, media_title_id, connection_id, tvdb_id, tmdb_id, imdb_id, tvmaze_id, original_title, year, certification, service)
            VALUES (1, 1, 1, 111, 222, 'tt0000001', 333, 'The Original Title', 2010, 'TV-14', 'sonarr')");
        $db->exec("INSERT INTO mediamanager_entries (id, media_entry_id, connection_id, title, release_date, absolute_number, service)
            VALUES (1, 1, 1, 'Episode Title 1', '2010-01-01', 1, 'sonarr')");
        $db->exec("INSERT INTO mediainfo_general_tracks (media_file_id, format, duration, file_extension)
            VALUES (1, 'Matroska', 1500.0, 'mkv')");
        $db->exec("INSERT INTO mediainfo_video_tracks (media_file_id, stream_kind_order, stream_order, format, codec_id,
                encoded_library_name, bit_depth, hdr_format, width, height, language, language_normalized)
            VALUES (1, 1, NULL, 'AVC', 'V_MPEG4/ISO/AVC', 'x264', 8, 'HDR10', 1920, 1080, 'en', 'en')");
        $db->exec("INSERT INTO mediainfo_audio_tracks (media_file_id, stream_kind_order, stream_order, format, format_profile,
                codec_id, channels, channel_positions, language, language_normalized)
            VALUES (1, 1, NULL, 'E-AC-3', '', 'A_EAC3', 6, '5.1', 'en', 'en')");
        $db->exec("INSERT INTO mediainfo_text_tracks (media_file_id, language, language_normalized) VALUES (1, 'en', 'en')");
    }

    private function insertFileOnly(SqliteConnection $db, int $fileId, int $itemId, string $filename = 'Show.mkv', string $folder = '/media'): void
    {
        $path = $folder . '/' . $filename;
        $stmt = $db->prepare('INSERT INTO media_files (id, media_item_id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (:id, :item, 1, :path, :name, \'mkv\', 1, 1, \'2020-01-01 00:00:00\')');
        self::assertInstanceOf(SqliteStatement::class, $stmt);
        $stmt->bindValue(':id', $fileId, SQLITE3_INTEGER);
        $stmt->bindValue(':item', $itemId, SQLITE3_INTEGER);
        $stmt->bindValue(':path', $path, SQLITE3_TEXT);
        $stmt->bindValue(':name', $filename, SQLITE3_TEXT);
        $stmt->execute();
    }
    /** Canonical values take precedence and missing metadata falls back to the media manager. */
    public function testCanonicalMetadataWinsAndMissingFieldsUseMediaManagerFallbacks(): void
    {
        $db = $this->openDatabase();
        $this->insertFullyPopulatedFile($db);
        $db->exec("UPDATE mediamanager_titles SET year = 2024, tvdb_id = 901, tmdb_id = 902, imdb_id = 'ttremote', certification = 'REMOTE'");
        $db->exec("UPDATE mediamanager_entries SET title = 'Remote episode', absolute_number = 44, release_date = '2024-02-03'");
        $result = $this->loader($db)->load([1]);
        self::assertTrue($result->isSuccess());
        $context = $result->getValue()[1];
        foreach (['seriesyear' => '2010', 'tvdbid' => '111', 'tmdbid' => '222', 'imdbid' => 'tt0000001', 'moviecertification' => 'TV-14', 'absolute' => '1', 'episodetitle' => 'Episode Title 1', 'airdate' => '2010 01 01'] as $key => $expected) {
            self::assertSame($expected, $context->print($key), $key);
        }

        $db->exec('UPDATE media_titles SET release_year = NULL, tvdb_id = NULL, tmdb_id = NULL, imdb_id = NULL');
        $db->exec('UPDATE media_title_details SET certification = NULL');
        $db->exec('UPDATE media_entries SET name = NULL, absolute_number = NULL, release_date = NULL');
        $result = $this->loader($db)->load([1]);
        self::assertTrue($result->isSuccess());
        $context = $result->getValue()[1];
        foreach (['seriesyear' => '2024', 'tvdbid' => '901', 'tmdbid' => '902', 'imdbid' => 'ttremote', 'moviecertification' => 'REMOTE', 'absolute' => '44', 'episodetitle' => 'Remote episode', 'airdate' => '2024 02 03'] as $key => $expected) {
            self::assertSame($expected, $context->print($key), $key);
        }
    }

    /**
     * The anime format needs an absolute number on every episode of the file, by Sonarr's own record
     * of each, and by the library's number for an episode Sonarr has no record of.
     */
    public function testAFileIsNumberedWhenSonarrNumbersEachOfItsEpisodes(): void
    {
        $db = $this->openDatabase();
        $this->insertFullyPopulatedFile($db);
        $numbered = fn(): bool => $this->loader($db)->load([1])->getValue()[1]->hasValue(FilenameTemplateEngine::ABSOLUTE_NUMBERS_KEY);

        $db->exec('UPDATE mediamanager_entries SET absolute_number = 44');
        self::assertTrue($numbered());
        $db->exec('UPDATE mediamanager_entries SET absolute_number = NULL');
        self::assertFalse($numbered(), 'Sonarr holds the episode without a number, though the library has one');
        $db->exec('DELETE FROM mediamanager_entries');
        self::assertTrue($numbered(), 'Sonarr has no record of the episode');
        $db->exec('UPDATE media_entries SET absolute_number = NULL');
        self::assertFalse($numbered());
    }

    /** The collection tokens read the merged collection, as Radarr's read its own, and a movie in none leaves them empty. */
    public function testTheCollectionTokensReadTheMergedCollection(): void
    {
        $db = $this->openDatabase();
        $this->insertFullyPopulatedFile($db);
        $db->exec("UPDATE media_title_details SET collection = 'The Harbor & Sons Collection!'");
        $context = $this->loader($db)->load([1])->getValue()[1];
        foreach (['moviecollection' => 'The Harbor & Sons Collection!', 'moviecollectionthe' => 'Harbor & Sons Collection!, The', 'moviecleancollectionthe' => 'Harbor and Sons Collection!, The'] as $key => $expected) {
            self::assertSame($expected, $context->print($key), $key);
        }

        foreach (['NULL', "' '"] as $none) {
            $db->exec('UPDATE media_title_details SET collection = ' . $none);
            $context = $this->loader($db)->load([1])->getValue()[1];
            foreach (['moviecollection', 'moviecollectionthe', 'moviecleancollectionthe'] as $key) {
                self::assertSame('', $context->print($key), $key);
            }
        }
    }

    /** Missing metadata stays absent in the serialized template context. */
    public function testMissingTitlesAndStreamsKeepTheirTokenValuesNull(): void
    {
        $db = $this->openDatabase();
        $this->insertFileOnly($db, 1, 999);
        $result = $this->loader($db)->load([1]);
        self::assertTrue($result->isSuccess());
        $context = $result->getValue()[1];

        foreach (['seriestitle', 'seriescleantitle', 'seriestitleyear', 'seriescleantitleyear',
            'seriestitlewithoutyear', 'seriescleantitlewithoutyear', 'seriestitlethe',
            'seriescleantitlethe', 'seriestitletheyear', 'seriescleantitletheyear',
            'seriestitlethewithoutyear', 'seriescleantitlethewithoutyear', 'seriestitlefirstcharacter',
            'mediainfovideobitdepth', 'mediainfovideodynamicrange', 'mediainfosubtitlelanguages',
        ] as $key) {
            self::assertArrayHasKey($key, $context->values);
            self::assertNull($context->values[$key], $key);
        }
        self::assertSame(0, $context->intOrNull('entry.count'));
    }

    /** Media info tokens retain language choices and compose codec labels. */
    public function testMediaInfoTokensDistinguishEnglishOnlyAudioAndSubtitleLanguages(): void
    {
        $db = $this->openDatabase();
        $this->insertFullyPopulatedFile($db);
        $result = $this->loader($db)->load([1]);
        self::assertTrue($result->isSuccess());
        $context = $result->getValue()[1];

        self::assertSame('', $context->print('mediainfoaudiolanguages'));
        self::assertSame('[EN]', $context->print('mediainfoaudiolanguagesall'));
        self::assertSame('[EN]', $context->print('mediainfosubtitlelanguages'));
        self::assertSame('x264 EAC3', $context->print('mediainfosimple'));
        self::assertSame('x264 EAC3 [EN]', $context->print('mediainfofull'));
        self::assertSame('v2', $context->print('qualityproper'));

        $db->exec("UPDATE mediainfo_audio_tracks SET language_normalized = NULL, language = 'ja'");
        $db->exec("UPDATE mediainfo_text_tracks SET language_normalized = NULL, language = 'fr'");
        $db->exec("UPDATE mediamanager_files SET edition = 'imax extended edition'");
        $result = $this->loader($db)->load([1]);
        self::assertTrue($result->isSuccess());
        $context = $result->getValue()[1];
        self::assertSame('[JA]', $context->print('mediainfoaudiolanguages'));
        self::assertSame('[FR]', $context->print('mediainfosubtitlelanguages'));
        self::assertSame('x264 EAC3 [JA] [FR]', $context->print('mediainfofull'));
        self::assertSame('IMAX Extended Edition', $context->print('editiontags'));
    }

    public function testMalformedCustomFormatsAreReportedBeforeAnEmptyTemplateValue(): void
    {
        $logger = new \Tests\Support\Logging\SpyLogger();
        $class = new \ReflectionClass(\App\Library\Rename\TemplateContextLoader::class);
        $subject = $class->newInstanceWithoutConstructor();
        $class->getProperty('logger')->setValue($subject, $logger);
        $values = [];
        $arguments = [&$values, '{broken', null, [], 812];
        $class->getMethod('putCustomFormats')->invokeArgs($subject, $arguments);
        self::assertSame(['customformats' => null, 'mediamanager_file.custom_formats' => null], $values);
        self::assertCount(1, $logger->entries);
    }

}

final class CountingSqliteForTemplateContext extends SqliteConnection
{
    public int $prepareCount = 0;

    public function prepare(string $query): SqliteStatement|false
    {
        $this->prepareCount++;

        return parent::prepare($query);
    }



}
