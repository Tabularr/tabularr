<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\NfoIds;

use App\Config\AppSettingsRepository;
use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Merge\MetadataSourcePrecedence;
use App\MetadataProvider\NfoIds\NfoAlbumIdConflicts;
use App\MetadataProvider\NfoIds\NfoIdConflict;
use App\MetadataProvider\NfoIds\NfoIdConflictFlags;
use App\MetadataProvider\NfoIds\NfoIdSources;
use App\MetadataProvider\NfoIds\NfoRecordIds;
use App\MetadataProvider\Repositories\MetadataProviderSourceIdRepository;
use App\Nfo\Storage\NfoTitleIdRepository;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\LibraryMutationDatabaseTest;

/** The contradictions a title's detail panel shows, read from the sources' own rows. */
final class NfoIdSourcesTest extends LibraryMutationDatabaseTest
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'radarr-1', 'Radarr', 'radarr'), (2, 'plex-2', 'Plex', 'plex')");
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (1, '/movies/Film', 'movie', 'c', 'u'), (2, '/movies/None', 'movie', 'c', 'u')");
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, tmdb_id, created_at, updated_at) VALUES (1, 1, 'radarr', 5, 'c', 'u')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, tmdb_id, imdb_id, created_at, updated_at) VALUES (1, 2, 'plex', 'r', 5, 'tt0000005', 'c', 'u')");
        $this->exec("INSERT INTO nfo_files (id, file_path, role_kind, media_title_id, file_size, file_mtime, state_kind, read_owed, created_at, updated_at) VALUES (1, '/movies/Film/movie.nfo', 'movie', 1, 1, 1, 'read', 0, 'c', 'u')");
        $this->exec("INSERT INTO nfo_titles (nfo_file_id, media_title_id, is_winner, tmdb_id, imdb_id, created_at, updated_at) VALUES (1, 1, 1, 6, 'tt0000006', 'c', 'u')");
    }

    public function testEachIdASourceContradictsIsNamedWithThatSource(): void
    {
        self::assertSame(['tmdb 6 servarr 5', 'imdb tt0000006 plex tt0000005'], $this->conflicts(1));
        self::assertSame([], $this->conflicts(2), 'A title with no NFO file.');
        self::assertSame([], $this->conflicts(3), 'A title that is gone.');
    }

    public function testAnIdTheFoldersNameContradictsIsNamedWithTheFolder(): void
    {
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (4, '/movies/Other {tmdb-8} {tvdb-9}', 'movie', 'c', 'u'), (5, '/movies/Copied {tmdb-8}', 'movie', 'c', 'u')");
        $this->exec("INSERT INTO nfo_files (id, file_path, role_kind, media_title_id, file_size, file_mtime, state_kind, read_owed, created_at, updated_at) VALUES (4, '/movies/Other {tmdb-8} {tvdb-9}/movie.nfo', 'movie', 4, 1, 1, 'read', 0, 'c', 'u'), (5, '/movies/Copied {tmdb-8}/movie.nfo', 'movie', 5, 1, 1, 'read', 0, 'c', 'u')");
        $this->exec("INSERT INTO nfo_titles (nfo_file_id, media_title_id, is_winner, tmdb_id, tvdb_id, created_at, updated_at) VALUES (4, 4, 1, 7, 3, 'c', 'u'), (5, 5, 1, 7, NULL, 'c', 'u')");

        self::assertSame(['tvdb 3 folder 9'], $this->conflicts(4), 'An id two files name is no title’s.');
        self::assertSame([], $this->conflicts(5));
    }

    /** A provider's record on another id than the file's is named, and a match a person confirmed as such. */
    public function testAnotherRecordOfAProviderIsNamedWithTheProvider(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (4, 'tmdb-1', 'TMDB', 'themoviedb'), (6, 'tmdb-2', 'TMDB 2', 'themoviedb'), (5, 'tvdb-1', 'TheTVDB', 'thetvdb')");
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (4, '/movies/Matched', 'movie', 'c', 'u')");
        $this->exec("INSERT INTO nfo_files (id, file_path, role_kind, media_title_id, file_size, file_mtime, state_kind, read_owed, created_at, updated_at) VALUES (4, '/movies/Matched/movie.nfo', 'movie', 4, 1, 1, 'read', 0, 'c', 'u')");
        $this->exec("INSERT INTO nfo_titles (nfo_file_id, media_title_id, is_winner, tmdb_id, tvdb_id, created_at, updated_at) VALUES (4, 4, 1, 7, 70, 'c', 'u')");
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, match_source, match_scheme, tmdb_id, tvdb_id, created_at, updated_at) VALUES
            (4, 4, 'themoviedb', '8', 'user', NULL, NULL, 8, 71, 'n', 'n'), (4, 6, 'themoviedb', '9', 'user', NULL, NULL, 9, NULL, 'n', 'n'), (4, 5, 'thetvdb', '80', 'converted_id', 'plex', 'imdb', NULL, 80, 'n', 'n')");
        self::assertSame(['tmdb 7 themoviedb 8 confirmed', 'tvdb 70 thetvdb 80'], $this->conflicts(4), 'The lowest connection speaks, by its own id alone.');

        $this->exec("UPDATE metadataprovider_titles SET match_kind = 'search' WHERE connection_id = 4");
        $this->exec("UPDATE metadataprovider_titles SET match_source = 'nfo' WHERE connection_id = 5");
        self::assertSame([], $this->conflicts(4), 'A search nobody confirmed, and a record on an id of the file.');

        $this->exec("UPDATE metadataprovider_titles SET match_kind = 'folder_id', match_source = 'folder'");
        $this->exec("UPDATE media_titles SET title_path = '/movies/Matched {tmdb-8}' WHERE id = 4");
        self::assertSame(['tvdb 70 thetvdb 80', 'tmdb 7 folder 8'], $this->conflicts(4), 'A record on the folder\'s id says what the folder says.');

        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, tvdb_id, created_at, updated_at) VALUES (4, 2, 'plex', 'r4', 70, 'c', 'u')");
        self::assertSame(['tmdb 7 folder 8'], $this->conflicts(4), 'A server names the kind, and agrees.');
    }

    public function testTheFlagOfEachTitleSaysWhetherAnythingContradictsItsFile(): void
    {
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (4, '/movies/Agrees {tmdb-7}', 'movie', 'c', 'u')");
        $this->exec("INSERT INTO nfo_files (id, file_path, role_kind, media_title_id, file_size, file_mtime, state_kind, read_owed, created_at, updated_at) VALUES (4, '/movies/Agrees {tmdb-7}/movie.nfo', 'movie', 4, 1, 1, 'read', 0, 'c', 'u')");
        $this->exec("INSERT INTO nfo_titles (nfo_file_id, media_title_id, is_winner, tmdb_id, created_at, updated_at) VALUES (4, 4, 1, 7, 'c', 'u')");
        $flags = fn(): array => array_column($this->rows('SELECT media_title_id, EXISTS (SELECT 1 FROM media_title_id_conflicts c WHERE c.media_title_id = nfo_titles.media_title_id AND c.connection_id = 0) AS id_conflict FROM nfo_titles ORDER BY media_title_id'), 'id_conflict', 'media_title_id');
        $refresh = new NfoIdConflictFlags($this->main, $this->sources(), new NfoAlbumIdConflicts($this->main, $this->logger, $this->factory), $this->logger, $this->factory);

        self::assertSame(1, self::assertSucceeded($refresh->refresh([1, 2, 4])));
        self::assertSame([1 => 1, 4 => 0], $flags());
        self::assertSame(0, self::assertSucceeded($refresh->refresh([1, 2, 4])), 'Nothing differs.');

        $this->exec("UPDATE media_titles SET title_path = '/movies/Agrees {tmdb-8}' WHERE id = 4");
        $this->exec("UPDATE mediamanager_titles SET tmdb_id = 6");
        $this->exec("UPDATE mediaserver_titles SET tmdb_id = 6, imdb_id = NULL");
        self::assertSame(1, self::assertSucceeded($refresh->refresh([4])), 'Only the titles given.');
        self::assertSame([1 => 1, 4 => 1], $flags());
        self::assertSame(1, self::assertSucceeded($refresh->refresh([1, 4])));
        self::assertSame([1 => 0, 4 => 1], $flags());
    }

    public function testNothingIsShownWhereThePathReadsNoNfoFiles(): void
    {
        self::assertSame([], $this->conflicts(1, reads: false));
    }

    /** @return list<string> */
    private function conflicts(int $titleId, bool $reads = true): array
    {
        return array_map(
            static fn(NfoIdConflict $conflict): string => implode(' ', [$conflict->scheme->value, $conflict->fileId, $conflict->source, $conflict->sourceId, ...($conflict->confirmed ? ['confirmed'] : [])]),
            self::assertSucceeded($this->sources($reads)->conflicts($titleId)),
        );
    }

    private function sources(bool $reads = true): NfoIdSources
    {
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(Result::successWithArray([]));
        $libraries = FixedLibraryRegistry::of([new Library('lib', 'Lib', '', [new LibraryPath('/movies', 'movie', 1, null, false, readNfo: $reads)])]);
        return new NfoIdSources(
            new NfoTitleIdRepository($this->main, $libraries, $this->logger, $this->factory),
            new MetadataProviderSourceIdRepository($this->main, $this->logger, $this->factory),
            new MetadataSourcePrecedence($settings, new ResultHandler($this->logger)),
            new NfoRecordIds($this->main, $this->logger, $this->factory),
        );
    }
}
