<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Merge;

use App\Config\AppSettingsRepository;
use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Core\Database\SharedStrings;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Merge\MetadataMergeService;
use App\Library\Merge\MetadataSourcePrecedence;
use App\Library\Scanner\TitleMetadataParser;
use App\MetadataProvider\NfoIds\NfoAlbumIdConflicts;
use App\MetadataProvider\NfoIds\NfoIdConflictFlags;
use App\MetadataProvider\NfoIds\NfoIdSources;
use App\MetadataProvider\NfoIds\NfoRecordIds;
use App\MetadataProvider\Repositories\MetadataProviderSourceIdRepository;
use App\Nfo\Source\NfoSource;
use App\Nfo\Storage\NfoTitleIdRepository;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\LibraryMutationDatabaseTest;

/** What an album's NFO file gives the merge, what outranks it, and when none of its MusicBrainz IDs counts. */
final class MetadataMergeNfoAlbumTest extends LibraryMutationDatabaseTest
{
    private const string ARTIST = '11111111-1111-4111-8111-111111111111';

    private const string GROUP = 'abcdef22-2222-4222-8222-222222222222';

    private const string RELEASE = '33333333-3333-4333-8333-333333333333';

    private const string OTHER = '99999999-9999-4999-8999-999999999999';

    private const string IDS = "musicbrainz_artist_id = '" . self::ARTIST . "', musicbrainz_release_group_id = '" . self::GROUP . "', musicbrainz_release_id = '" . self::RELEASE . "'";

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'lidarr-1', 'Lidarr', 'lidarr'), (2, 'plex-1', 'Plex', 'plex')");
        $this->title(1, '/music/Band/Album (2001)', 'Album', 'Band');
        $this->exec('INSERT INTO shared_strings (id, kind, hash, value) VALUES (1, ' . SharedStrings::KIND_OVERVIEW . ', ' . SharedStrings::hash('At night.') . ", 'At night.')");
        $this->file(1);
    }

    public function testAnAlbumsFileFillsEveryFieldItHolds(): void
    {
        $this->says(1, "title = 'First Light', artist = 'Lanternfish', album_type = 'Album/Live', record_label = 'Northlight', summary_id = 1, year = 2002, release_date = '2002-02-03', genres_json = '[\"Drone\"]', " . self::IDS);

        $this->merged();

        self::assertSame([[
            'title' => 'First Light', 'artist' => 'Lanternfish', 'release_year' => 2002,
            'musicbrainz_artist_id' => self::ARTIST, 'musicbrainz_release_group_id' => self::GROUP, 'musicbrainz_release_id' => self::RELEASE,
        ]], $this->rows('SELECT title, artist, release_year, musicbrainz_artist_id, musicbrainz_release_group_id, musicbrainz_release_id FROM media_titles'));
        self::assertSame(
            [['release_kind' => 'Album', 'studio' => 'Northlight', 'summary_id' => 1, 'release_date' => '2002-02-03', 'genres_json' => '["Drone"]']],
            $this->rows('SELECT release_kind, studio, summary_id, release_date, genres_json FROM media_title_details'),
        );
        self::assertSame(0, $this->service()->mergeTitles([1])->getValue(), 'A second merge writes nothing.');
    }

    public function testLidarrComesFirstThenTheFileThenAServerAndTheTags(): void
    {
        $this->lidarr("title = 'Lidarr Album', album_type = 'EP'");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, title, artist_title, studio, year, created_at, updated_at) VALUES (1, 2, 'plex', 'p', 'Plex Album', 'Plex Artist', 'Plex Label', 1999, 'n', 'n')");
        $this->tags("album = 'Tag Album', album_performer = 'Tag Artist', release_type = 'single'");
        $this->says(1, "title = 'File Album', artist = 'File Artist', record_label = 'File Label', album_type = 'Album'");

        $this->merged();

        self::assertSame(
            [['title' => 'Lidarr Album', 'artist' => 'File Artist', 'studio' => 'File Label', 'release_kind' => 'EP', 'release_year' => 1999]],
            $this->rows('SELECT title, artist, studio, release_kind, release_year FROM media_titles JOIN media_title_details ON media_title_id = id'),
        );
    }

    /** A type the app has no word for gives way to the tags', which would otherwise be lost behind Other. */
    public function testATypeTheAppHasNoWordForIsNone(): void
    {
        $this->tags("release_type = 'single'");
        $this->says(1, "album_type = 'Bootleg Thing'");

        $this->merged();

        self::assertSame('Single', $this->rows('SELECT release_kind FROM media_title_details')[0]['release_kind'] ?? null);
    }

    /** @return iterable<string, array{0: string}> */
    public static function contradictions(): iterable
    {
        yield 'Lidarr names another release group' => ["INSERT INTO mediamanager_titles (media_title_id, connection_id, service, musicbrainz_release_group_id, created_at, updated_at) VALUES (1, 1, 'lidarr', '" . self::OTHER . "', 'n', 'n')"];
        yield 'Lidarr names another artist' => ["INSERT INTO mediamanager_titles (media_title_id, connection_id, service, musicbrainz_artist_id, created_at, updated_at) VALUES (1, 1, 'lidarr', '" . self::OTHER . "', 'n', 'n')"];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('contradictions')]
    public function testAFileLidarrContradictsGivesNoneOfItsIds(string $sql): void
    {
        $this->exec($sql);
        $this->says(1, "title = 'A', " . self::IDS);

        $this->merged();

        $ids = $this->ids();
        self::assertSame([], array_intersect($ids, [self::ARTIST, self::GROUP, self::RELEASE]));
        self::assertContains(self::OTHER, $ids);
        self::assertSame([['id_conflict' => 1]], $this->rows('SELECT EXISTS (SELECT 1 FROM media_title_id_conflicts c WHERE c.media_title_id = nfo_titles.media_title_id AND c.connection_id = 0) AS id_conflict FROM nfo_titles'));
    }

    public function testAFileTheTracksTagsContradictGivesNoneOfItsIds(): void
    {
        $this->tags("musicbrainz_release_group_id = '" . self::OTHER . "'");
        $this->says(1, self::IDS);

        $this->merged();

        self::assertSame([null, self::OTHER, null], $this->ids());
        self::assertSame([['id_conflict' => 1]], $this->rows('SELECT EXISTS (SELECT 1 FROM media_title_id_conflicts c WHERE c.media_title_id = nfo_titles.media_title_id AND c.connection_id = 0) AS id_conflict FROM nfo_titles'));
    }

    /** Lidarr is asked before the tags, so a file that agrees with it stands against them. */
    public function testAFileThatAgreesWithLidarrStandsAgainstTheTags(): void
    {
        $this->lidarr("musicbrainz_release_group_id = '" . self::GROUP . "'");
        $this->tags("musicbrainz_release_group_id = '" . self::OTHER . "'");
        $this->says(1, self::IDS);

        $this->merged();

        self::assertSame([self::ARTIST, self::GROUP, self::RELEASE], $this->ids());
        self::assertSame([['id_conflict' => 0]], $this->rows('SELECT EXISTS (SELECT 1 FROM media_title_id_conflicts c WHERE c.media_title_id = nfo_titles.media_title_id AND c.connection_id = 0) AS id_conflict FROM nfo_titles'));
    }

    /** The tags of a track name its release group in capitals, or several in one value, and its artist may be a guest. */
    public function testATagsSpellingAndATracksArtistContradictNothing(): void
    {
        $this->tags("musicbrainz_release_group_id = '" . strtoupper(self::OTHER) . ' / ' . strtoupper(self::GROUP) . "', musicbrainz_artist_id = '" . self::OTHER . "'");
        $this->says(1, self::IDS);

        $this->merged();

        self::assertSame([self::ARTIST, self::GROUP, self::RELEASE], $this->ids());
        self::assertSame([['id_conflict' => 0]], $this->rows('SELECT EXISTS (SELECT 1 FROM media_title_id_conflicts c WHERE c.media_title_id = nfo_titles.media_title_id AND c.connection_id = 0) AS id_conflict FROM nfo_titles'));
    }

    /** Another release of the same album is no other work. */
    public function testAReleaseTheTagsNameOtherwiseIsTheTags(): void
    {
        $this->tags("musicbrainz_release_group_id = '" . self::GROUP . "', musicbrainz_release_id = '" . self::OTHER . "'");
        $this->says(1, self::IDS);

        $this->merged();

        self::assertSame([self::ARTIST, self::GROUP, self::OTHER], $this->ids());
        self::assertSame([['id_conflict' => 0]], $this->rows('SELECT EXISTS (SELECT 1 FROM media_title_id_conflicts c WHERE c.media_title_id = nfo_titles.media_title_id AND c.connection_id = 0) AS id_conflict FROM nfo_titles'));
    }

    public function testAnIdTheFileGaveLeavesOnceLidarrContradictsIt(): void
    {
        $this->says(1, self::IDS);
        $this->merged();
        self::assertSame([self::ARTIST, self::GROUP, self::RELEASE], $this->ids());

        $this->lidarr("musicbrainz_artist_id = '" . self::OTHER . "'");
        $this->merged();

        self::assertSame([self::OTHER, null, null], $this->ids());
    }

    public function testAnIdTheFileGaveLeavesWithIt(): void
    {
        $this->live();
        $this->says(1, "title = 'A', artist = 'B', " . self::IDS);
        $this->merged();
        $this->exec('DELETE FROM nfo_titles');

        self::assertTrue($this->service()->mergeTitlesAfterSourceRemoval([1])->isSuccess());

        self::assertSame([null, null, null], $this->ids());
    }

    public function testAReleaseTwoAlbumsFilesNameIsNeithersWhereTheirTitlesDiffer(): void
    {
        $this->title(2, '/music/Band/Copy', 'Copy', 'Band');
        $this->file(2);
        $this->says(1, "title = 'Album', " . self::IDS);
        $this->says(2, "title = 'Another Album', " . self::IDS);

        $this->merged([1, 2]);

        self::assertSame([null, null, null], $this->ids());
        self::assertSame([['id_conflict' => 1], ['id_conflict' => 1]], $this->rows('SELECT EXISTS (SELECT 1 FROM media_title_id_conflicts c WHERE c.media_title_id = nfo_titles.media_title_id AND c.connection_id = 0) AS id_conflict FROM nfo_titles ORDER BY media_title_id'));
    }

    /** A FLAC and an MP3 copy of one album name one release, and spell its title as their tools do. */
    public function testTwoCopiesOfOneAlbumBothGiveTheReleasesIds(): void
    {
        $this->title(2, '/music/Band/Album', 'Album', 'Band');
        $this->file(2);
        $this->tags("album = 'It Begins Again…', musicbrainz_release_id = '" . self::RELEASE . "'");
        $this->tags("album = 'it begins again...', musicbrainz_release_id = '" . strtoupper(self::RELEASE) . "'", title: 2, file: 2);
        $this->says(1, self::IDS);
        $this->says(2, self::IDS);

        $this->merged([1]);

        self::assertSame([self::ARTIST, self::GROUP, self::RELEASE], $this->ids());
        self::assertSame([self::ARTIST, self::GROUP, self::RELEASE], $this->ids(2), 'The other copy is merged with it.');
        self::assertSame([['id_conflict' => 0], ['id_conflict' => 0]], $this->rows('SELECT EXISTS (SELECT 1 FROM media_title_id_conflicts c WHERE c.media_title_id = nfo_titles.media_title_id AND c.connection_id = 0) AS id_conflict FROM nfo_titles ORDER BY media_title_id'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function differingCopies(): iterable
    {
        yield 'the tags name other albums' => ["album = 'Album'", "album = 'Other'"];
        yield 'the tags name other releases' => ["musicbrainz_release_id = '" . self::RELEASE . "'", "musicbrainz_release_id = '" . self::OTHER . "'"];
        yield 'the tags name other release groups' => ["musicbrainz_release_group_id = '" . self::GROUP . "'", "musicbrainz_release_group_id = '" . self::OTHER . "'"];
    }

    /** Whichever album is merged first, and whichever file is read first, the answer is the same. */
    #[\PHPUnit\Framework\Attributes\DataProvider('differingCopies')]
    public function testCopiesWhoseTagsDifferGiveNoneInAnyOrder(string $first, string $second): void
    {
        foreach ([[1], [2], [1, 2], [2, 1]] as $order) {
            $this->exec('DELETE FROM mediainfo_music_tags; DELETE FROM media_files; DELETE FROM media_items; DELETE FROM nfo_titles; DELETE FROM nfo_files; DELETE FROM media_titles');
            $this->title(1, '/music/Band/Album (2001)', 'Album', 'Band');
            $this->title(2, '/music/Band/Album', 'Album', 'Band');
            foreach ($order as $titleId) {
                $this->file($titleId);
                $this->says($titleId, self::IDS);
                $this->merged([$titleId]);
            }
            foreach (array_diff([1, 2], $order) as $titleId) {
                $this->file($titleId);
                $this->says($titleId, self::IDS);
            }
            $this->tags($first);
            $this->tags($second, title: 2, file: 2);
            $this->merged([$order[0]]);

            // The artist's ID is the file's alone, and the tags give what they name.
            self::assertSame([null, null], [$this->ids()[0], $this->ids(2)[0]], implode(', ', $order));
            self::assertSame([['id_conflict' => 1], ['id_conflict' => 1]], $this->rows('SELECT EXISTS (SELECT 1 FROM media_title_id_conflicts c WHERE c.media_title_id = nfo_titles.media_title_id AND c.connection_id = 0) AS id_conflict FROM nfo_titles ORDER BY media_title_id'), implode(', ', $order));
        }
    }

    /** The first album had taken the IDs before the second one's file was there. */
    public function testAnIdTheFileGaveLeavesOnceAnotherAlbumsFileNamesItsRelease(): void
    {
        $this->says(1, self::IDS);
        $this->merged();
        self::assertSame([self::ARTIST, self::GROUP, self::RELEASE], $this->ids());

        $this->title(2, '/music/Band/Copy', 'Copy', 'Band');
        $this->file(2);
        $this->says(2, self::IDS);
        $this->merged([1, 2]);
        self::assertSame([null, null, null], $this->ids());

        $this->says(2, "musicbrainz_release_id = '" . self::OTHER . "'");
        $this->merged([1, 2]);
        self::assertSame([self::ARTIST, self::GROUP, self::RELEASE], $this->ids());
    }

    /** What another source names stays, though two files name it too. */
    public function testAnIdLidarrOrTheTagsGiveStaysWhereTwoAlbumsFilesNameTheRelease(): void
    {
        $this->tags("musicbrainz_release_id = '" . strtoupper(self::RELEASE) . "'");
        $this->lidarr("musicbrainz_release_group_id = '" . self::GROUP . "'");
        $this->says(1, self::IDS);
        $this->title(2, '/music/Band/Copy', 'Copy', 'Band');
        $this->file(2);
        $this->says(2, self::IDS);

        $this->merged([1, 2]);

        self::assertSame([null, self::GROUP, strtoupper(self::RELEASE)], $this->ids());
    }

    /** Several folders may hold editions of one album, and an artist has many albums. */
    public function testAReleaseGroupTwoAlbumsFilesNameIsBoths(): void
    {
        $this->title(2, '/music/Band/Album (Deluxe)', 'Album', 'Band');
        $this->file(2);
        $this->says(1, self::IDS);
        $this->says(2, "musicbrainz_artist_id = '" . self::ARTIST . "', musicbrainz_release_group_id = '" . self::GROUP . "', musicbrainz_release_id = '" . self::OTHER . "'");

        $this->merged([1, 2]);

        self::assertSame([self::ARTIST, self::GROUP, self::RELEASE], $this->ids());
    }

    public function testAnInstallThatReadsNoneTakesNothingOfAFile(): void
    {
        $this->says(1, "title = 'File Album', " . self::IDS);
        $this->tags("album = 'Tag Album'");

        self::assertTrue($this->service(reads: false)->mergeTitles([1])->isSuccess());

        self::assertSame([['title' => 'Tag Album', 'musicbrainz_release_group_id' => null]], $this->rows('SELECT title, musicbrainz_release_group_id FROM media_titles'));
    }

    /** @return list<string|null> the artist's, the release group's, and the release's ID of the album */
    private function ids(int $titleId = 1): array
    {
        return array_map(RowCast::nullableString(...), array_values($this->rows('SELECT musicbrainz_artist_id, musicbrainz_release_group_id, musicbrainz_release_id FROM media_titles WHERE id = ' . $titleId)[0] ?? []));
    }

    private function title(int $id, string $path, string $title, string $artist): void
    {
        $this->exec("INSERT INTO media_titles (id, title_path, title, artist, kind, created_at, updated_at) VALUES ({$id}, '{$path}', '{$title}', '{$artist}', 'album', 'n', 'n')");
    }

    private function file(int $titleId): void
    {
        $this->exec("INSERT INTO nfo_files (id, file_path, role_kind, media_title_id, file_size, file_mtime, state_kind, read_owed, created_at, updated_at) VALUES ({$titleId}, '/music/{$titleId}/album.nfo', 'album', {$titleId}, 1, 1, 'read', 0, 'n', 'n')");
        $this->exec("INSERT INTO nfo_titles (nfo_file_id, media_title_id, is_winner, created_at, updated_at) VALUES ({$titleId}, {$titleId}, 1, 'n', 'n')");
    }

    private function says(int $titleId, string $set): void
    {
        $this->exec("UPDATE nfo_titles SET {$set} WHERE media_title_id = {$titleId}");
    }

    private function lidarr(string $set): void
    {
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, created_at, updated_at) VALUES (1, 1, 'lidarr', 'n', 'n')");
        $this->exec("UPDATE mediamanager_titles SET {$set}");
    }

    private function live(int $title = 1, int $file = 1): void
    {
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES ({$file}, {$title}, 'media', 'n', 'n')");
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ({$file}, {$file}, '/music/Band/{$title}/0{$file}.flac', '0{$file}.flac', 'flac', 1, 1, 'n')");
    }

    private function tags(string $set, int $title = 1, int $file = 1): void
    {
        $this->live($title, $file);
        $this->exec("INSERT INTO mediainfo_music_tags (media_file_id, created_at, updated_at) VALUES ({$file}, 'n', 'n')");
        $this->exec("UPDATE mediainfo_music_tags SET {$set} WHERE media_file_id = {$file}");
    }

    /** @param list<int> $titleIds */
    private function merged(array $titleIds = [1]): void
    {
        $merged = $this->service()->mergeTitles($titleIds);
        self::assertTrue($merged->isSuccess(), $merged->getMessage());
    }

    private function service(bool $reads = true): MetadataMergeService
    {
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(Result::successWithArray([]));
        $libraries = FixedLibraryRegistry::of([new Library('lib', 'Lib', '', [new LibraryPath('/music', 'music', 2, null, false, readNfo: $reads)])]);
        $precedence = new MetadataSourcePrecedence($settings, new ResultHandler($this->logger));

        return new MetadataMergeService(
            $this->main,
            $this->factory,
            $precedence,
            new ResultHandler($this->logger),
            $this->logger,
            titleParser: new TitleMetadataParser($this->logger, self::createStub(LibraryRegistry::class)),
            nfoSource: new NfoSource($libraries, $this->main, $this->logger, $this->factory, new ResultHandler($this->logger)),
            nfoIdConflicts: new NfoIdConflictFlags(
                $this->main,
                new NfoIdSources(
                    new NfoTitleIdRepository($this->main, $libraries, $this->logger, $this->factory),
                    new MetadataProviderSourceIdRepository($this->main, $this->logger, $this->factory),
                    $precedence,
                    new NfoRecordIds($this->main, $this->logger, $this->factory),
                ),
                new NfoAlbumIdConflicts($this->main, $this->logger, $this->factory),
                $this->logger,
                $this->factory,
            ),
            nfoReleaseCopies: new NfoAlbumIdConflicts($this->main, $this->logger, $this->factory),
        );
    }
}
