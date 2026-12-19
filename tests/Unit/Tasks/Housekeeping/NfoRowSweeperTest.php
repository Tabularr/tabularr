<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Housekeeping;

use App\Config\AppSettingsRepository;
use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Merge\MediaTitleOwedMergeRepository;
use App\Library\Merge\MediaTitleOwedMerges;
use App\Library\Merge\MetadataMergeService;
use App\Library\Merge\MetadataSourcePrecedence;
use App\Library\Owed\OwedWorkLedger;
use App\Library\Scanner\TitleMetadataParser;
use App\MetadataProvider\MetadataProviderIdChanges;
use App\Nfo\Storage\NfoFileRepository;
use App\Nfo\Storage\NfoIdChanges;
use App\Nfo\Storage\NfoJoin;
use App\Nfo\Storage\NfoTitleIdRepository;
use App\Tasks\Housekeeping\NfoRowSweeper;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\LibraryMutationDatabaseTest;

/** The sweep deletes what no library path reads any more, and keeps what a writer recorded. */
final class NfoRowSweeperTest extends LibraryMutationDatabaseTest
{
    /** @var list<list<int>> the titles owed a provider fetch, one list per write */
    private array $owed = [];

    protected function setUp(): void
    {
        parent::setUp();
        $old = (new \DateTimeImmutable(DbClock::now(), new \DateTimeZone('UTC')))->modify('-31 days')->format(DbClock::FORMAT);
        $recent = DbClock::now();
        $this->exec("INSERT INTO nfo_files (id, file_path, role_kind, file_size, file_mtime, written_hash, deleted_at, created_at, updated_at) VALUES
            (1, '/on/A/A.nfo', 'movie', 1, 1, NULL, NULL, 'c', 'u'),
            (2, '/off/B/B.nfo', 'movie', 1, 1, NULL, NULL, 'c', 'u'),
            (3, '/off/C/C.nfo', 'movie', 1, 1, x'01', NULL, 'c', 'u'),
            (4, '/on/D/D.nfo', 'movie', 1, 1, NULL, '{$old}', 'c', 'u'),
            (5, '/on/E/E.nfo', 'movie', 1, 1, NULL, '{$recent}', 'c', 'u'),
            (6, '/on/F/F.nfo', 'movie', 1, 1, x'01', '{$old}', 'c', 'u'),
            (7, '/gone/G/G.nfo', 'movie', 1, 1, NULL, NULL, 'c', 'u')");
        $this->exec("INSERT INTO nfo_titles (nfo_file_id, created_at, updated_at) VALUES (1, 'c', 'u'), (2, 'c', 'u'), (3, 'c', 'u'), (7, 'c', 'u')");
    }

    public function testOnlyWhatIsReadOrWrittenStays(): void
    {
        $swept = $this->sweeper(true)->run();

        self::assertTrue($swept->isSuccess(), $swept->getMessage());
        self::assertSame(3, $swept->getValue());
        self::assertSame([1, 3, 5, 6], array_column($this->rows('SELECT id FROM nfo_files ORDER BY id'), 'id'));
        self::assertSame([1, 3], array_column($this->rows('SELECT nfo_file_id FROM nfo_titles ORDER BY 1'), 'nfo_file_id'), 'What a file Tabularr wrote says comes last in a merge.');
        self::assertSame(0, $this->sweeper(true)->run()->getValue());
    }

    /** A file Tabularr filled tags into stays where no library reads NFO files, as one it wrote does, because its tags count last. */
    public function testAFileWithFilledTagsStays(): void
    {
        $this->exec("UPDATE nfo_files SET filled_json = '{\"\":{\"plot\":{\"source\":\"servarr\",\"text\":\"<plot>x</plot>\"}}}' WHERE id = 2");

        self::assertSame(2, $this->sweeper(true)->run()->getValue());
        self::assertSame([1, 2, 3, 5, 6], array_column($this->rows('SELECT id FROM nfo_files ORDER BY id'), 'id'));
    }

    /** A title keeps no value only a file gave that nothing reads any more. */
    public function testTheTitlesOfWhatIsSweptLoseItsValues(): void
    {
        $this->exec("INSERT INTO media_titles (id, title_path, title, kind, tmdb_id, created_at, updated_at) VALUES (1, '/off/Film (2001)', 'Film by its file', 'movie', 603, 'c', 'u')");
        $this->exec("INSERT INTO media_title_details (media_title_id, tagline) VALUES (1, 'A line')");
        $this->exec("INSERT INTO nfo_files (id, file_path, role_kind, media_title_id, file_size, file_mtime, created_at, updated_at) VALUES (9, '/off/Film (2001)/movie.nfo', 'movie', 1, 1, 1, 'c', 'u')");
        $this->exec("INSERT INTO nfo_titles (nfo_file_id, media_title_id, is_winner, title, tagline, created_at, updated_at) VALUES (9, 1, 1, 'Film by its file', 'A line', 'c', 'u')");

        self::assertTrue($this->sweeper(true)->run()->isSuccess());

        self::assertSame([['title' => 'Film', 'release_year' => 2001, 'tmdb_id' => null]], $this->rows('SELECT title, release_year, tmdb_id FROM media_titles'));
        self::assertSame([['tagline' => null]], $this->rows('SELECT tagline FROM media_title_details'));
        self::assertSame([], $this->rows('SELECT * FROM owed_title_merges'));
    }

    /** The switch of a music path turned off takes an album's values and an artist's file, and no person. */
    public function testAnAlbumsAndAnArtistsFileLeaveWithTheirPath(): void
    {
        $this->exec('PRAGMA foreign_keys = ON');
        $id = '11111111-1111-4111-8111-111111111111';
        $this->exec("INSERT INTO media_titles (id, title_path, title, artist, kind, musicbrainz_release_group_id, musicbrainz_release_id, created_at, updated_at) VALUES
            (1, '/gone/Band/Album', 'By its file', 'By its file', 'album', '{$id}', '{$id}', 'c', 'u'), (2, '/on/Band/Copy', 'Copy', 'Band', 'album', NULL, NULL, 'c', 'u')");
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES (1, 1, 'media', 'c', 'u')");
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (1, 1, '/gone/Band/Album/01.flac', '01.flac', 'flac', 1, 1, 'c')");
        $this->exec("INSERT INTO people (id, name, created_at, updated_at) VALUES (1, 'Band', 'c', 'u')");
        $this->exec("INSERT INTO nfo_files (id, file_path, role_kind, media_title_id, file_size, file_mtime, created_at, updated_at) VALUES
            (10, '/gone/Band/Album/album.nfo', 'album', 1, 1, 1, 'c', 'u'), (11, '/gone/Band/artist.nfo', 'artist', NULL, 1, 1, 'c', 'u'), (12, '/on/Band/Copy/album.nfo', 'album', 2, 1, 1, 'c', 'u')");
        $this->exec("INSERT INTO nfo_titles (nfo_file_id, media_title_id, is_winner, title, musicbrainz_release_group_id, musicbrainz_release_id, created_at, updated_at) VALUES
            (10, 1, 1, 'By its file', '{$id}', '{$id}', 'c', 'u'), (12, 2, 1, 'Copy', '{$id}', '{$id}', 'c', 'u')");
        $this->exec("INSERT INTO nfo_people (nfo_file_id, person_id, name, join_kind, is_winner, created_at, updated_at) VALUES (11, 1, 'Band', 'name', 1, 'c', 'u')");

        self::assertTrue($this->sweeper(true)->run()->isSuccess());

        self::assertSame([['title' => 'Album', 'musicbrainz_release_group_id' => null, 'musicbrainz_release_id' => null]], $this->rows('SELECT title, musicbrainz_release_group_id, musicbrainz_release_id FROM media_titles WHERE id = 1'));
        self::assertSame([['nfo_file_id' => 12]], $this->rows('SELECT nfo_file_id FROM nfo_titles WHERE nfo_file_id > 9'));
        self::assertSame([[], [['id' => 1]]], [$this->rows('SELECT id FROM nfo_people'), $this->rows('SELECT id FROM people')]);
        self::assertSame([], $this->rows('SELECT media_title_id FROM owed_title_merges'));
    }

    public function testAConfigurationThatNamesNoLibraryDeletesNothing(): void
    {
        self::assertSame(0, $this->sweeper(false)->run()->getValue());
        self::assertSame(7, $this->db->querySingle('SELECT COUNT(*) FROM nfo_files'));
        self::assertSame(4, $this->db->querySingle('SELECT COUNT(*) FROM nfo_titles'));
    }

    public function testATitleThatLosesItsFilesIdIsOwedAFetch(): void
    {
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (5, '/off/B', 'movie', 'c', 'u')");
        $this->exec('UPDATE nfo_titles SET media_title_id = 5, tmdb_id = 348 WHERE nfo_file_id = 2');

        self::assertTrue($this->sweeper(true)->run()->isSuccess());
        self::assertSame([[5]], $this->owed);
    }

    /** A row no path holds may be the refused path's, so nothing is swept until it is corrected. */
    public function testAConfigurationWithAPathThatNamesNoFolderDeletesNothing(): void
    {
        self::assertSame(0, $this->sweeper(true, refusedPaths: [['path' => ' /']])->run()->getValue());
        self::assertSame(7, $this->db->querySingle('SELECT COUNT(*) FROM nfo_files'));
    }

    /** @param list<array<string, mixed>> $refusedPaths */
    private function sweeper(bool $named, array $refusedPaths = []): NfoRowSweeper
    {
        $registry = FixedLibraryRegistry::of($named ? [new Library('lib', 'Lib', '', [
            new LibraryPath('/on', 'movie', 1, null, false, readNfo: true),
            new LibraryPath('/off', 'movie', 1, null, false),
        ], refusedPaths: $refusedPaths)] : []);
        $providers = self::createStub(MetadataProviderIdChanges::class);
        $providers->method('nfoIdsChanged')->willReturnCallback(function (array $titleIds): Result {
            $this->owed[] = array_values(array_map(RowCast::int(...), $titleIds));

            return Result::success();
        });
        $providers->method('nfoOrdersChanged')->willReturn(Result::success());

        $owed = new MediaTitleOwedMergeRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory));

        return new NfoRowSweeper(
            new NfoFileRepository($this->main, $this->logger, $this->factory),
            new NfoJoin($this->main, $this->logger, $this->factory, $owed),
            new MediaTitleOwedMerges($owed, new MetadataMergeService(
                $this->main,
                $this->factory,
                $this->precedence(),
                new ResultHandler($this->logger),
                $this->logger,
                titleParser: new TitleMetadataParser($this->logger, self::createStub(LibraryRegistry::class)),
            )),
            $registry,
            new NfoIdChanges(new NfoTitleIdRepository($this->main, $registry, $this->logger, $this->factory), $providers, $owed),
            $this->transaction,
            $this->logger,
        );
    }

    private function precedence(): MetadataSourcePrecedence
    {
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(Result::successWithArray([]));

        return new MetadataSourcePrecedence($settings, new ResultHandler($this->logger));
    }
}
