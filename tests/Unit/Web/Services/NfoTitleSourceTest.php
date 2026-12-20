<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\Automatic\AutomaticSettings;
use App\Config\Config;
use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Models\Result;
use App\Core\Utils\DateFormatterFactory;
use App\Core\Utils\ResultHandler;
use App\Library\Merge\MediaTitleOwedMergeRepository;
use App\Library\Merge\MetadataMergeService;
use App\Library\MetadataChoices\LibraryPathChoices;
use App\Library\MetadataChoices\MetadataChoiceResolver;
use App\Library\MetadataChoices\TitleMetadataChoiceRepository;
use App\Library\Owed\OwedWorkLedger;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\NfoIds\NfoAlbumIdConflicts;
use App\MetadataProvider\NfoIds\NfoUnheldIds;
use App\MetadataProvider\Repositories\MetadataProviderConversionAbsenceRepository;
use App\Nfo\Source\NfoSource;
use App\Nfo\Storage\NfoTitleIdRepository;
use App\Web\Presenters\StatusTone;
use App\Web\Repositories\NfoDetailRepository;
use App\Web\Services\NfoTitleSource;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\MetadataProvider\FakeMetadataProviderTitles;

/** What an album's and its artist's NFO files, and a movie's, give the Sources tab. */
final class NfoTitleSourceTest extends LibraryMutationDatabaseTest
{
    /** @var array{title: list<string>, entries: array<int, list<string>>} */
    private array $own = ['title' => [], 'entries' => []];

    private const string ONE = '11111111-1111-4111-8111-111111111111';

    private const string OTHER = '99999999-9999-4999-8999-999999999999';

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (1, '/music/Band/One', 'album', 'n', 'n'), (2, '/music/Solo/Two', 'album', 'n', 'n')");
        $this->exec("INSERT INTO nfo_files (id, file_path, role_kind, media_title_id, file_size, file_mtime, state_kind, read_owed, created_at, updated_at) VALUES
            (1, '/music/Band/One/album.nfo', 'album', 1, 1, 1, 'read', 0, 'n', 'n'), (2, '/music/Band/artist.nfo', 'artist', NULL, 1, 1, 'read', 0, 'n', 'n')");
        $this->exec("INSERT INTO nfo_titles (nfo_file_id, media_title_id, is_winner, title, artist, record_label, album_type, styles_json, musicbrainz_release_group_id, created_at, updated_at)
            VALUES (1, 1, 1, 'One', 'Band', 'Northlight', 'EP', '[\"Drone\"]', '" . self::ONE . "', 'n', 'n')");
        $this->exec("INSERT INTO nfo_people (nfo_file_id, name, join_kind, created_at, updated_at) VALUES (2, 'Band', 'unknown', 'n', 'n')");
    }

    public function testAnAlbumsFileShowsItsValuesAndWhyItsArtistsFileIsNotUsed(): void
    {
        $source = $this->source()->forTitle(1);

        self::assertNotNull($source);
        self::assertSame('album.nfo', $source['file']['name']);
        self::assertSame(
            ['One', 'Band', 'Northlight', 'EP', ['Drone'], self::ONE],
            array_map(static fn(string $key): mixed => $source['details'][$key] ?? null, ['title', 'artist', 'record_label', 'album_type', 'styles', 'musicbrainz_release_group_id']),
        );
        self::assertSame(['No artist here is called Band, so artist.nfo is not used.'], array_column($source['lines'], 'text'));
        self::assertNull($this->source()->forTitle(2), 'Another folder\'s file is not this album\'s.');
        self::assertNull($this->source(reads: false)->forTitle(1));
    }

    public function testAnArtistsFileInTheAlbumFolderComesFirstAndOneThatJoinsSaysNothing(): void
    {
        $this->exec("INSERT INTO people (id, name, created_at, updated_at) VALUES (1, 'Band', 'n', 'n')");
        $this->exec("INSERT INTO nfo_files (id, file_path, role_kind, file_size, file_mtime, state_kind, read_owed, created_at, updated_at) VALUES (3, '/music/Band/One/artist.nfo', 'artist', 1, 1, 'read', 0, 'n', 'n')");
        $this->exec("INSERT INTO nfo_people (nfo_file_id, name, person_id, join_kind, is_winner, created_at, updated_at) VALUES (3, 'Band', 1, 'name', 1, 'n', 'n')");

        self::assertSame([], $this->source()->forTitle(1)['lines'] ?? null);
    }

    /** The artist's own file speaks, and the album folder's copy of it says nothing. */
    public function testACopyOfTheFileThatSpeaksSaysNothing(): void
    {
        $this->exec("INSERT INTO people (id, name, created_at, updated_at) VALUES (1, 'Band', 'n', 'n')");
        $this->exec("UPDATE nfo_people SET person_id = 1, join_kind = 'musicbrainz', is_winner = 1, musicbrainz_artist_id = '" . self::ONE . "' WHERE nfo_file_id = 2");
        $this->exec("INSERT INTO nfo_files (id, file_path, role_kind, file_size, file_mtime, state_kind, read_owed, created_at, updated_at) VALUES (3, '/music/Band/One/artist.nfo', 'artist', 1, 1, 'read', 0, 'n', 'n')");
        $this->exec("INSERT INTO nfo_people (nfo_file_id, name, person_id, join_kind, is_winner, musicbrainz_artist_id, created_at, updated_at) VALUES (3, 'Band', 1, 'musicbrainz', 0, '" . strtoupper(self::ONE) . "', 'n', 'n')");
        self::assertSame([], $this->source()->forTitle(1)['lines'] ?? null);

        $this->exec("UPDATE nfo_people SET musicbrainz_artist_id = NULL, join_kind = 'name' WHERE nfo_file_id = 3");
        self::assertSame([StatusTone::Neutral], array_column($this->source()->forTitle(1)['lines'] ?? [], 'tone'));
    }

    public function testAReleaseAnotherAlbumOfAnotherTitleNamesSaysSo(): void
    {
        $this->exec("UPDATE media_titles SET title = 'Two' WHERE id = 2");
        $this->exec("INSERT INTO nfo_files (id, file_path, role_kind, media_title_id, file_size, file_mtime, state_kind, read_owed, created_at, updated_at) VALUES (4, '/music/Solo/Two/album.nfo', 'album', 2, 1, 1, 'read', 0, 'n', 'n')");
        $this->exec("INSERT INTO nfo_titles (nfo_file_id, media_title_id, is_winner, title, musicbrainz_release_id, created_at, updated_at) VALUES (4, 2, 1, 'Two', '" . self::OTHER . "', 'n', 'n')");
        $this->exec("UPDATE nfo_titles SET musicbrainz_release_id = '" . self::OTHER . "' WHERE nfo_file_id = 1");

        self::assertSame(
            'The IDs of album.nfo are not used, because the NFO file of Two names the same MusicBrainz release, and the two albums have other titles.',
            $this->source()->forTitle(1)['lines'][0]['text'] ?? null,
        );

        $this->exec("UPDATE nfo_titles SET title = 'ONE' WHERE nfo_file_id = 4");
        self::assertSame(['No artist here is called Band, so artist.nfo is not used.'], array_column($this->source()->forTitle(1)['lines'] ?? [], 'text'), 'A copy says nothing.');
    }

    public function testIdsThatLidarrContradictsSaySo(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'lidarr-1', 'Lidarr', 'lidarr')");
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, musicbrainz_release_group_id, created_at, updated_at) VALUES (1, 1, 'lidarr', '" . self::OTHER . "', 'n', 'n')");

        self::assertSame(
            'The IDs of album.nfo are not used, because its MusicBrainz release group ID is not the one Lidarr gives.',
            $this->source()->forTitle(1)['lines'][0]['text'] ?? null,
        );
    }

    /** A file Tabularr wrote is said of though no path reads NFO files. */
    public function testWhatComesFromAFileTabularrWroteIsNamedWhereNoneAreRead(): void
    {
        $this->own = ['title' => ['tagline'], 'entries' => []];
        $this->exec("UPDATE nfo_files SET written_hash = x'AA', content_hash = x'AA' WHERE id = 1");
        $this->exec('UPDATE nfo_titles SET is_winner = 0 WHERE nfo_file_id = 1');

        $source = $this->source(reads: false)->forTitle(1);
        self::assertSame('Tabularr wrote album.nfo. Tagline comes from it, because no other source has it.', $source['lines'][0]['text'] ?? null);
        self::assertSame([], $source['details'] ?? null);
    }

    /** An ID the provider holds nothing under is left out, and the line says when the provider was asked. */
    public function testAnIdItsProviderHoldsNothingUnderSaysWhenItWasAsked(): void
    {
        $this->exec("ATTACH DATABASE ':memory:' AS runtime");
        foreach (RuntimeSchema::metadataProviderConversionAbsenceStatements() as $sql) {
            $this->exec($sql);
        }
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (3, '/movies/Gone (1999)', 'movie', 'n', 'n')");
        $this->exec("INSERT INTO nfo_files (id, file_path, role_kind, media_title_id, file_size, file_mtime, state_kind, read_owed, created_at, updated_at) VALUES (4, '/movies/Gone (1999)/movie.nfo', 'movie', 3, 1, 1, 'read', 0, 'n', 'n')");
        $this->exec("INSERT INTO nfo_titles (nfo_file_id, media_title_id, is_winner, title, tmdb_id, imdb_id, created_at, updated_at) VALUES (4, 3, 1, 'Gone', '4040', 'tt0000404', 'n', 'n')");
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (2, 'tmdb-1', 'TMDB', '" . FakeMetadataProviderTitles::TYPE . "')");
        $this->exec("INSERT INTO runtime.metadataprovider_conversion_absences (connection_id, conversion_key, asked_at) VALUES (2, 'movie:tmdb:4040', '2026-11-20 08:30:00')");

        self::assertSame(
            ['The TMDB ID 4040 in movie.nfo is left out, because TMDB holds nothing under it. TMDB was asked 2026-11-20 08:30:00.'],
            array_column($this->source()->forTitle(3)['lines'] ?? [], 'text'),
        );
    }

    /** A wrong block of a video of two episodes is compared with the episode it stands for, and the tags of both count. */
    public function testTheFileOfTwoEpisodesSpeaksOfEachOfThem(): void
    {
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (5, '/music/Show', 'series', 'n', 'n')");
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (51, 5, 1, 'n', 'n')");
        $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (52, 51, 5, 2, 'n', 'n'), (53, 51, 5, 3, 'n', 'n')");
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES (55, 5, 'media', 'n', 'n')");
        $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (52, 55, 5, 1, 'n'), (53, 55, 5, 2, 'n')");
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (56, 55, '/music/Show/Show S01E02-E03.mkv', 'Show S01E02-E03.mkv', 'mkv', 1, 1, 'n')");
        $this->exec("INSERT INTO nfo_files (id, file_path, role_kind, media_title_id, file_size, file_mtime, state_kind, numbers_differ, content_hash, read_owed, created_at, updated_at)
            VALUES (57, '/music/Show/Show S01E02-E03.nfo', 'episode', 5, 1, 1, 'read', 1, x'01', 0, 'n', 'n')");
        $this->exec("INSERT INTO nfo_entries (nfo_file_id, position, media_title_id, media_entry_id, numbers_fit, is_winner, volume_number, entry_number, created_at, updated_at)
            VALUES (57, 1, 5, 52, 1, 1, 1, 2, 'n', 'n'), (57, 2, 5, NULL, 0, 0, 1, 9, 'n', 'n')");

        self::assertContains(
            'The NFO file says S01E09 where its video\'s name says S01E03, so it gives no values for that episode.',
            array_column($this->source()->forTitle(5, 56)['lines'] ?? [], 'text'),
        );

        $this->exec("UPDATE nfo_files SET numbers_differ = 0, written_hash = content_hash WHERE id = 57");
        $this->own = ['title' => [], 'entries' => [52 => ['title'], 53 => ['title', 'plot']]];
        self::assertStringContainsString('Title and ', implode(' ', array_column($this->source()->forTitle(5, 56)['lines'] ?? [], 'text')));
    }

    private function merge(): MetadataMergeService
    {
        $merge = self::createStub(MetadataMergeService::class);
        $merge->method('fromOwnFiles')->willReturnCallback(fn(): Result => Result::successWithArray($this->own));

        return $merge;
    }

    private function source(bool $reads = true): NfoTitleSource
    {
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturnCallback(static fn(string $key): string => match ($key) {
            'general.date_format' => 'iso',
            'general.timezone'    => 'UTC',
            default               => 'US',
        });

        return new NfoTitleSource(
            new NfoDetailRepository($this->main, $this->logger, $this->factory),
            new NfoSource(FixedLibraryRegistry::of([new Library('lib', 'Lib', '', [new LibraryPath('/music', 'music', 2, null, false, readNfo: $reads)])]), $this->main, $this->logger, $this->factory, new ResultHandler($this->logger)),
            new MetadataChoiceResolver(new TitleMetadataChoiceRepository($this->main, $this->logger, $this->factory), $config, new LibraryPathChoices(FixedLibraryRegistry::withPaths([]))),
            new NfoAlbumIdConflicts($this->main, $this->logger, $this->factory),
            $this->merge(),
            new ResultHandler($this->logger),
            new NfoUnheldIds(
                new MetadataProviderConversionAbsenceRepository($this->main, $this->logger, $this->factory),
                new NfoTitleIdRepository($this->main, FixedLibraryRegistry::withPaths([]), $this->logger, $this->factory),
                new MediaTitleOwedMergeRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory)),
                new MetadataProviderTitlesRegistry([FakeMetadataProviderTitles::TYPE => new FakeMetadataProviderTitles()]),
            ),
            new DateFormatterFactory($config, new AutomaticSettings()),
        );
    }
}
