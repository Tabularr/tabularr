<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Merge;

use App\Config\AppSettingsRepository;
use App\Config\Model\MediaKind;
use App\Config\Registry\LibraryRegistry;
use App\Config\SettingsRegistry;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Merge\MediaTitleOwedMergeRepository;
use App\Library\Merge\MediaTitleOwedMerges;
use App\Library\Merge\MetadataMergeService;
use App\Library\Merge\MetadataSourcePrecedence;
use App\Library\Owed\OwedWorkLedger;
use App\Library\Scanner\TitleMetadataParser;
use Tests\Support\LibraryMutationDatabaseTest;

/** A title whose source lost its data keeps what its path and its other sources name, and nothing else. */
final class MediaTitleOwedMergesTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-11-23 00:00:00';

    private MediaTitleOwedMergeRepository $owed;

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'manager', 'Manager', 'sonarr')");
        $this->owed = new MediaTitleOwedMergeRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory));
    }

    public function testATitleKeepsOnlyWhatItsPathNamesOnceItsManagerIsGone(): void
    {
        $this->title(1, '/tv/Show (2019) {tvdb-123}', 'series');
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, title, year, tvdb_id, tmdb_id, imdb_id, tvmaze_id, created_at, updated_at)
            VALUES (1, 1, 'sonarr', 'Sonarr Name', 2018, 123, 5, 'tt5', 55, '" . self::NOW . "', '" . self::NOW . "')");
        $this->merge()->mergeTitles([1])->log(new ResultHandler($this->logger));
        $columns = 'title, release_year, tvdb_id, tmdb_id, imdb_id, tvmaze_id';
        self::assertSame([['title' => 'Sonarr Name', 'release_year' => 2018, 'tvdb_id' => 123, 'tmdb_id' => 5, 'imdb_id' => 'tt5', 'tvmaze_id' => 55]], $this->rows('SELECT ' . $columns . ' FROM media_titles'));

        $this->deleteManagerRow(1);

        self::assertSame([['title' => 'Show', 'release_year' => 2019, 'tvdb_id' => 123, 'tmdb_id' => null, 'imdb_id' => null, 'tvmaze_id' => null]], $this->rows('SELECT ' . $columns . ' FROM media_titles'));
    }

    /** The file's tags are another source, so what they name stays. */
    public function testAnAlbumKeepsWhatItsTagsNameOnceItsManagerIsGone(): void
    {
        $this->title(1, '/music/Folder Artist/Album', 'album');
        $this->album();
        $this->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (1, 1, '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (10, 1, '/music/Folder Artist/Album/01.flac', '01.flac', 'flac', 1, 1, '" . self::NOW . "')");
        $this->exec("INSERT INTO mediainfo_music_tags (media_file_id, album, album_performer, musicbrainz_release_id, created_at, updated_at) VALUES (10, 'Tagged Album', 'Tagged Artist', 'release-id', '" . self::NOW . "', '" . self::NOW . "')");
        $this->merge()->mergeTitles([1])->log(new ResultHandler($this->logger));
        self::assertSame(['Lidarr Artist', 'artist-id', 'group-id', 'release-id', 'ep'], $this->albumValues());

        $this->deleteManagerRow(1);

        self::assertSame(['Tagged Artist', null, null, 'release-id', null], $this->albumValues());
        self::assertSame([['title' => 'Tagged Album']], $this->rows('SELECT title FROM media_titles'));
    }

    public function testAnAlbumWithNoTagsTakesItsArtistFromItsFolder(): void
    {
        $this->title(1, '/music/Folder Artist/Album', 'album');
        $this->album();
        $this->file('/music/Folder Artist/Album/01.flac');
        $this->merge()->mergeTitles([1])->log(new ResultHandler($this->logger));

        $this->deleteManagerRow(1);

        self::assertSame(['Folder Artist', null, null, null, null], $this->albumValues());
    }

    /** Its tags went with its files, so what they named is not told apart from what Lidarr named. */
    public function testAMissingAlbumKeepsWhatItsTagsCouldHaveNamed(): void
    {
        $this->title(1, '/music/Folder Artist/Album', 'album');
        $this->album();
        $this->file('/music/Folder Artist/Album/01.flac');
        $this->exec("UPDATE media_files SET deleted_at = '" . self::NOW . "'");
        $this->exec("UPDATE media_titles SET musicbrainz_release_id = 'release-id', tmdb_id = 9");
        $this->merge()->mergeTitles([1])->log(new ResultHandler($this->logger));

        $this->deleteManagerRow(1);

        self::assertSame(['Lidarr Artist', 'artist-id', 'group-id', 'release-id', 'ep'], $this->albumValues());
        self::assertSame([['title' => 'Lidarr Album', 'tmdb_id' => null]], $this->rows('SELECT title, tmdb_id FROM media_titles'));
    }

    /** A loose file is its own title, so its path is a file's. */
    public function testALooseFileFallsBackToItsCleanedName(): void
    {
        $this->title(1, '/movies/My Film (2020).mkv', 'movie');
        $this->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (1, 1, '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (10, 1, '/movies/My Film (2020).mkv', 'My Film (2020).mkv', 'mkv', 1, 1, '" . self::NOW . "')");
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, title, created_at, updated_at) VALUES (1, 1, 'radarr', 'Radarr Name', '" . self::NOW . "', '" . self::NOW . "')");
        $this->merge()->mergeTitles([1])->log(new ResultHandler($this->logger));

        $this->deleteManagerRow(1);

        $parser = new TitleMetadataParser($this->logger, self::createStub(LibraryRegistry::class));
        $path = '/movies/My Film (2020).mkv';
        self::assertNotSame($parser->parse($path)->getTitle(), $parser->parse($path, $path)->getTitle());
        self::assertSame([['title' => $parser->parse($path, $path)->getTitle()]], $this->rows('SELECT title FROM media_titles'), 'As a scan names it.');
    }

    /** A title that only gained values keeps a stored one no source gives any more, until a source's data goes. */
    public function testATitleThatOnlyGainedValuesKeepsTheStoredOnes(): void
    {
        $this->title(1, '/tv/Show', 'series');
        $this->exec('UPDATE media_titles SET tvmaze_id = 55');
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, title, tvdb_id, created_at, updated_at)
            VALUES (1, 1, 'sonarr', 'Sonarr Name', 123, '" . self::NOW . "', '" . self::NOW . "')");
        $values = fn(): array => $this->rows('SELECT title, tvdb_id, tvmaze_id FROM media_titles');

        self::assertTrue($this->owed->owe([1], false)->isSuccess());
        self::assertTrue((new MediaTitleOwedMerges($this->owed, $this->merge()))->repay()->isSuccess());
        self::assertSame([['title' => 'Sonarr Name', 'tvdb_id' => 123, 'tvmaze_id' => 55]], $values());

        self::assertTrue($this->owed->owe([1])->isSuccess());
        self::assertTrue($this->owed->owe([1], false)->isSuccess(), 'What went is not forgotten for what came.');
        self::assertTrue((new MediaTitleOwedMerges($this->owed, $this->merge()))->repay()->isSuccess());
        self::assertSame([['title' => 'Sonarr Name', 'tvdb_id' => 123, 'tvmaze_id' => null]], $values());
    }

    public function testAFailedMergeLeavesTheTitleOwed(): void
    {
        $this->title(1, '/tv/Show', 'series');
        self::assertTrue($this->owed->owe([1])->isSuccess());
        $merge = self::createStub(MetadataMergeService::class);
        $merge->method('mergeTitlesAfterSourceRemoval')->willReturn(Result::databaseFailure('The process stopped.'));

        self::assertTrue((new MediaTitleOwedMerges($this->owed, $merge))->repay()->isFailure());
        self::assertSame([1 => 1], $this->owed->owed(10)->getValue());
    }

    /** It is merged again on the next run, rather than in a loop. */
    public function testATitleOwedAgainWhileItMergesStaysOwed(): void
    {
        $this->title(1, '/tv/Show', 'series');
        $this->title(2, '/tv/Other', 'series');
        self::assertTrue($this->owed->owe([1, 2])->isSuccess());
        $merge = self::createStub(MetadataMergeService::class);
        $merge->method('mergeTitlesAfterSourceRemoval')->willReturnCallback(function (): Result {
            self::assertTrue($this->owed->owe([1])->isSuccess());

            return Result::successWithInt(1);
        });
        $chunks = [];
        $repaid = (new MediaTitleOwedMerges($this->owed, $merge))->repay(static function (int $titles) use (&$chunks): bool {
            $chunks[] = $titles;

            return true;
        });

        self::assertTrue($repaid->isSuccess(), $repaid->getMessage());
        self::assertSame(2, $repaid->getValue());
        self::assertSame([2], $chunks);
        self::assertSame([1 => 2], $this->owed->owed(10)->getValue());
    }

    public function testARunThatIsToldToStopLeavesTheRestOwed(): void
    {
        for ($id = 1; $id <= SettingsRegistry::METADATA_MERGE_CHUNK + 1; $id++) {
            $this->title($id, '/tv/' . $id, 'series');
        }
        self::assertTrue($this->owed->owe(range(1, SettingsRegistry::METADATA_MERGE_CHUNK + 1))->isSuccess());
        $merge = self::createStub(MetadataMergeService::class);
        $merge->method('mergeTitlesAfterSourceRemoval')->willReturn(Result::successWithInt(1));

        self::assertTrue((new MediaTitleOwedMerges($this->owed, $merge))->repay(static fn(): bool => false)->isSuccess());
        self::assertCount(1, $this->owed->owed(10)->getValue());
    }

    private function title(int $id, string $path, string $kind): void
    {
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES ({$id}, '{$path}', '{$kind}', '" . self::NOW . "', '" . self::NOW . "')");
    }

    private function file(string $path): void
    {
        $this->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (1, 1, '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (10, 1, '{$path}', '" . basename($path) . "', 'x', 1, 1, '" . self::NOW . "')");
    }

    private function album(): void
    {
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, title, artist_title, album_type, musicbrainz_artist_id, musicbrainz_release_group_id, created_at, updated_at)
            VALUES (1, 1, 'lidarr', 'Lidarr Album', 'Lidarr Artist', 'EP', 'artist-id', 'group-id', '" . self::NOW . "', '" . self::NOW . "')");
    }

    private function deleteManagerRow(int $titleId): void
    {
        $this->exec('DELETE FROM mediamanager_titles');
        self::assertTrue($this->owed->owe([$titleId])->isSuccess());
        $repaid = (new MediaTitleOwedMerges($this->owed, $this->merge()))->repay();
        self::assertTrue($repaid->isSuccess(), $repaid->getMessage());
        self::assertSame(1, $repaid->getValue());
        self::assertSame([], $this->owed->owed(10)->getValue());
    }

    /** @return list<mixed> the artist, the three MusicBrainz ids, and the release kind in lower case */
    private function albumValues(): array
    {
        $row = $this->rows('SELECT t.artist, t.musicbrainz_artist_id, t.musicbrainz_release_group_id, t.musicbrainz_release_id, lower(d.release_kind) AS release_kind
            FROM media_titles t LEFT JOIN media_title_details d ON d.media_title_id = t.id')[0] ?? [];

        return array_values($row);
    }

    private function merge(): MetadataMergeService
    {
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(Result::successWithArray([]));
        $handler = new ResultHandler($this->logger);
        $libraries = self::createStub(LibraryRegistry::class);
        $libraries->method('getMediaKindForPath')->willReturnCallback(static fn(string $path): ?MediaKind => str_starts_with($path, '/music/') ? MediaKind::Music : null);
        $libraries->method('getTitleDepthForPath')->willReturn(2);

        return new MetadataMergeService(
            $this->main,
            $this->factory,
            new MetadataSourcePrecedence($settings, $handler),
            $handler,
            $this->logger,
            titleParser: new TitleMetadataParser($this->logger, $libraries),
        );
    }
}
