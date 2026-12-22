<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Merge;

use App\Config\AppSettingsRepository;
use App\Config\Registry\ProviderAvailability;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionTypeChangePurge;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Library\Merge\MediaTitleOwedMergeRepository;
use App\Library\Merge\MetadataMergeService;
use App\Library\Merge\MetadataSourcePrecedence;
use App\Library\Owed\OwedWorkLedger;
use App\MetadataProvider\MetadataProviderIdChanges;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Repositories\MetadataProviderConversionAbsenceRepository;
use App\MetadataProvider\Repositories\MetadataProviderOwedFetchRepository;
use App\MetadataProvider\Repositories\MetadataProviderTitleRepository;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\MetadataProvider\FakeMetadataProviderTitles;

/**
 * A metadata provider as a merge source: the field orders, what a search match may give, and
 * the fetch a moved id is owed.
 */
final class MetadataMergeProviderSourceTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-11-13 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        \Tests\Support\OwedProviderFetchesView::create($this->db);
        $this->exec("ATTACH DATABASE ':memory:' AS runtime");
        foreach ([...RuntimeSchema::metadataProviderOwedFetchStatements(), ...RuntimeSchema::metadataProviderConversionAbsenceStatements()] as $sql) {
            $this->exec($sql);
        }
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr-1', 'Sonarr', 'sonarr'), (3, 'tmdb-3', 'TMDB', 'themoviedb')");
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (1, '/tv/Show', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, title, year, original_language, tmdb_id, created_at, updated_at) VALUES (1, 1, 'sonarr', 'Sonarr Title', 2025, 'English', 306666, '" . self::NOW . "', '" . self::NOW . "')");
    }

    public function testTheShippedFieldOrderGivesTheProviderOriginalLanguageWhileSonarrKeepsTheTitle(): void
    {
        $this->providerRow('source_id', 'TMDB Title', 2026, 'Tagalog', 306666);

        self::assertSame(1, $this->merge()->getValue());

        $row = $this->canonical();
        self::assertSame('Tagalog', $row['original_language']);
        self::assertSame('Sonarr Title', $row['title']);
        self::assertSame(2025, $row['release_year']);
        self::assertSame(306666, $row['tmdb_id']);
    }

    public function testWithNoFieldOrderTheMainOrderKeepsSonarrsLanguage(): void
    {
        $this->providerRow('source_id', 'TMDB Title', 2026, 'Tagalog', 306666);

        $this->merge(fieldOrders: [])->log(new ResultHandler($this->logger));

        self::assertSame('English', $this->canonical()['original_language']);
    }

    public function testASearchMatchGivesNoTitleYearDateOrIdButStillItsOtherFields(): void
    {
        $this->exec('DELETE FROM mediamanager_titles');
        $this->providerRow('search', 'Searched Title', 2026, 'Tagalog', 999);
        $this->exec("UPDATE metadataprovider_titles SET release_date = '2026-04-10'");

        $this->merge()->log(new ResultHandler($this->logger));

        $row = $this->canonical();
        self::assertNull($row['title']);
        self::assertNull($row['release_year']);
        self::assertNull($row['release_date']);
        self::assertNull($row['tmdb_id']);
        self::assertSame('Tagalog', $row['original_language']);
    }

    /**
     * A date a search match gave the title before is taken off at the title's next merge, which the
     * update owes every such title, while a confirmed match's date stays.
     */
    public function testTheNextMergeTakesOffADateASearchMatchGaveBefore(): void
    {
        $this->exec('DELETE FROM mediamanager_titles');
        $this->providerRow('search', 'Searched Title', 2026, 'Tagalog', 999);
        $this->exec("UPDATE metadataprovider_titles SET release_date = '2026-04-10'");
        $this->exec("INSERT INTO media_title_details (media_title_id, release_date) VALUES (1, '2026-04-10')");

        $this->merge()->log(new ResultHandler($this->logger));
        self::assertNull($this->canonical()['release_date']);

        $this->exec("UPDATE metadataprovider_titles SET match_kind = 'user'");
        $this->merge()->log(new ResultHandler($this->logger));
        self::assertSame('2026-04-10', $this->canonical()['release_date'], 'A match a person confirmed gives its date.');
    }

    public function testAMatchOnAnNfoFilesIdGivesItsNameButNoId(): void
    {
        $this->exec('DELETE FROM mediamanager_titles');
        $this->providerRow('source_id', 'Named Title', 2026, 'Tagalog', 999);
        $this->exec("UPDATE metadataprovider_titles SET match_source = 'nfo', tvdb_id = 5, imdb_id = 'tt0000007'");

        $this->merge()->log(new ResultHandler($this->logger));

        $row = $this->canonical();
        self::assertSame('Named Title', $row['title']);
        self::assertSame(2026, $row['release_year']);
        self::assertSame([['tmdb_id' => null, 'tvdb_id' => null, 'imdb_id' => null]], $this->rows('SELECT tmdb_id, tvdb_id, imdb_id FROM media_titles'));
        self::assertSame([], $this->rows('SELECT media_title_id FROM owed_provider_fetches'));
    }

    public function testAMatchOnAnNfoFilesIdLeavesTheIdsTheTitleHas(): void
    {
        $this->exec('DELETE FROM mediamanager_titles');
        $this->exec("UPDATE media_titles SET tmdb_id = 5, tvdb_id = 6, imdb_id = 'tt0000008'");
        $this->providerRow('converted_id', 'Named Title', 2026, 'Tagalog', 999);
        $this->exec("UPDATE metadataprovider_titles SET match_source = 'nfo', tvdb_id = 7, imdb_id = 'tt0000007'");

        $this->merge()->log(new ResultHandler($this->logger));

        self::assertSame([['tmdb_id' => 5, 'tvdb_id' => 6, 'imdb_id' => 'tt0000008']], $this->rows('SELECT tmdb_id, tvdb_id, imdb_id FROM media_titles'));
    }

    public function testAManagersNewIdIsOwedWhereTheProviderRowStandsOnAnNfoFilesId(): void
    {
        $this->providerRow('source_id', 'TMDB Title', 2026, 'English', 999);
        $this->exec("UPDATE metadataprovider_titles SET match_source = 'nfo'");
        $this->exec('UPDATE mediamanager_titles SET tmdb_id = NULL, tvdb_id = 80');

        $this->merge(providerUsable: true)->log(new ResultHandler($this->logger));

        self::assertSame([['media_title_id' => 1]], $this->rows('SELECT media_title_id FROM owed_provider_fetches'));
    }

    public function testANewIdTheRecordOfAnNfoFilesMatchHoldsIsNotOwed(): void
    {
        $this->providerRow('source_id', 'TMDB Title', 2026, 'English', 306666);
        $this->exec("UPDATE metadataprovider_titles SET match_source = 'nfo', tvdb_id = 80");
        $this->exec('UPDATE mediamanager_titles SET tvdb_id = 80');

        $this->merge(providerUsable: true)->log(new ResultHandler($this->logger));

        self::assertSame([['tmdb_id' => 306666, 'tvdb_id' => 80]], $this->rows('SELECT tmdb_id, tvdb_id FROM media_titles'));
        self::assertSame([], $this->rows('SELECT media_title_id FROM owed_provider_fetches'));
    }

    public function testChangedNfoIdsOweTheTitlesWhoseRowAFileMayReplace(): void
    {
        foreach ([2 => ['search', ''], 3 => ['folder_id', 'folder'], 4 => ['source_id', 'nfo'], 5 => ['converted_id', 'plex'], 6 => ['user', '']] as $id => [$kind, $source]) {
            $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES ({$id}, '/tv/{$id}', 'series', '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, match_source, fetched_at, created_at, updated_at)
                VALUES ({$id}, 3, 'themoviedb', '{$id}', '{$kind}', '{$source}', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        }
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (7, '/tv/7', 'series', '" . self::NOW . "', '" . self::NOW . "')");

        self::assertTrue($this->idChanges(providerUsable: true)->nfoIdsChanged([2, 3, 4, 5, 6, 7])->isSuccess());

        self::assertSame([2, 3, 4, 7], array_column($this->rows('SELECT media_title_id FROM owed_provider_fetches ORDER BY media_title_id'), 'media_title_id'));
    }

    public function testChangedNfoIdsOweATitleOnItsFoldersIdOnlyForItsConflictFlag(): void
    {
        foreach ([2 => 0, 3 => 0, 4 => 0, 5 => 1, 6 => 0, 7 => 0] as $id => $flag) {
            $fetched = $id === 7 ? 'NULL' : "'" . self::NOW . "'";
            $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES ({$id}, '/tv/{$id}', 'series', '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, match_source, match_scheme, match_external_id, fetched_at, created_at, updated_at)
                VALUES ({$id}, 3, 'themoviedb', '{$id}', 'folder_id', 'folder', 'tvdb', '9{$id}', {$fetched}, '" . self::NOW . "', '" . self::NOW . "')");
            if ($flag === 1) {
                $this->exec("INSERT INTO media_title_id_conflicts (media_title_id, connection_id) VALUES ({$id}, 3)");
            }
        }

        self::assertTrue($this->idChanges(providerUsable: true)->nfoIdsChanged([2, 3, 4, 5, 6, 7], [
            2 => ['tvdb' => ['92'], 'tmdb' => ['1']],
            3 => ['tvdb' => ['93', '90']],
            4 => [],
            5 => [],
            7 => [],
        ])->isSuccess());

        self::assertSame(
            [3, 5, 6, 7],
            array_column($this->rows('SELECT media_title_id FROM owed_provider_fetches ORDER BY media_title_id'), 'media_title_id'),
            'One names another id, one has the flag, one was not told, and one has no record.',
        );
    }

    public function testAConfirmedMatchGivesItsIdentity(): void
    {
        $this->exec('DELETE FROM mediamanager_titles');
        $this->providerRow('user', 'Confirmed Title', 2026, 'Tagalog', 999);

        $this->merge()->log(new ResultHandler($this->logger));

        self::assertSame('Confirmed Title', $this->canonical()['title']);
        self::assertSame(999, $this->canonical()['tmdb_id']);
    }

    public function testAMovedIdOwesAFetchWhileAProviderIsUsable(): void
    {
        $this->merge(providerUsable: true)->log(new ResultHandler($this->logger));

        self::assertSame([['connection_id' => 3, 'media_title_id' => 1]], $this->rows('SELECT connection_id, media_title_id FROM owed_provider_fetches'));
    }

    public function testANewTitlesIdIsNotOwedToAProviderWhoseRowStandsOnIt(): void
    {
        $this->providerRow('source_id', 'TMDB Title', 2026, 'English', 306666);

        $this->merge(providerUsable: true)->log(new ResultHandler($this->logger));

        self::assertSame(306666, $this->canonical()['tmdb_id']);
        self::assertSame([], $this->rows('SELECT media_title_id FROM owed_provider_fetches'));
    }

    public function testANewTitlesIdIsOwedWhenTheProviderRowStandsOnAnother(): void
    {
        $this->providerRow('source_id', 'TMDB Title', 2026, 'English', 999);

        $this->merge(providerUsable: true)->log(new ResultHandler($this->logger));

        self::assertSame([['media_title_id' => 1]], $this->rows('SELECT media_title_id FROM owed_provider_fetches'));
    }

    public function testANewTitlesOtherIdIsNotOwedWhenTheProviderAnsweredItHoldsNothingUnderIt(): void
    {
        $this->exec("UPDATE mediamanager_titles SET tmdb_id = NULL, imdb_id = 'tt100'");
        $this->exec("INSERT INTO runtime.metadataprovider_conversion_absences (connection_id, conversion_key, asked_at) VALUES (3, 'series:imdb:tt100', '" . DbClock::now() . "')");

        $this->merge(providerUsable: true)->log(new ResultHandler($this->logger));

        self::assertSame('tt100', $this->rows('SELECT imdb_id FROM media_titles WHERE id = 1')[0]['imdb_id']);
        self::assertSame([], $this->rows('SELECT media_title_id FROM owed_provider_fetches'));
    }

    public function testTheShippedFieldOrderGivesTmdbsReleaseDateBeforeAMediaServersWhenTheManagerHasNone(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (2, 'plex-2', 'Plex', 'plex')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, originally_available_at, created_at, updated_at) VALUES (1, 2, 'plex', 'r1', '2022-12-12', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, title, release_date, tmdb_id, fetched_at, created_at, updated_at)
            VALUES (1, 3, 'themoviedb', '306666', 'source_id', 'TMDB Title', '2025-01-02', 306666, '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");

        $this->merge()->log(new ResultHandler($this->logger));
        self::assertSame('2025-01-02', $this->rows('SELECT release_date FROM media_title_details WHERE media_title_id = 1')[0]['release_date']);

        $this->exec("UPDATE mediamanager_titles SET release_date = '2024-12-26'");
        $this->merge()->log(new ResultHandler($this->logger));
        self::assertSame('2024-12-26', $this->rows('SELECT release_date FROM media_title_details WHERE media_title_id = 1')[0]['release_date'], 'The manager\'s premiere still wins.');
    }

    public function testANewTitlesIdIsNotOwedWhenTheProviderRowStandsOnAnotherTheOtherIdsConfirm(): void
    {
        $this->exec('UPDATE mediamanager_titles SET tmdb_id = 12549, tvdb_id = 274308');
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, match_source, title, tmdb_id, tvdb_id, fetched_at, created_at, updated_at)
            VALUES (1, 3, 'themoviedb', '125493', 'source_id', 'plex', 'My Treasure', 125493, 274308, '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");

        $this->merge(providerUsable: true)->log(new ResultHandler($this->logger));

        self::assertSame(12549, $this->canonical()['tmdb_id'], 'The column keeps the manager\'s id.');
        self::assertSame([], $this->rows('SELECT media_title_id FROM owed_provider_fetches'), 'The pass chose the record Sonarr\'s TheTVDB id confirms.');
    }

    public function testANewTitlesOwnIdIsNotOwedWhenTheProviderAnsweredItHoldsNothingUnderIt(): void
    {
        $this->exec("INSERT INTO runtime.metadataprovider_conversion_absences (connection_id, conversion_key, asked_at) VALUES (3, 'series:tmdb:306666', '" . DbClock::now() . "')");

        $this->merge(providerUsable: true)->log(new ResultHandler($this->logger));

        self::assertSame(306666, $this->canonical()['tmdb_id']);
        self::assertSame([], $this->rows('SELECT media_title_id FROM owed_provider_fetches'));
    }

    public function testAnIdThatMovesIsOwedEvenWhenTheProviderRowStandsOnIt(): void
    {
        $this->exec('UPDATE media_titles SET tmdb_id = 5');
        $this->providerRow('source_id', 'TMDB Title', 2026, 'English', 306666);

        $this->merge(providerUsable: true)->log(new ResultHandler($this->logger));

        self::assertSame([['media_title_id' => 1]], $this->rows('SELECT media_title_id FROM owed_provider_fetches'));
    }

    public function testAManagersLanguageOtherThanEnglishOutranksAProvidersEnglish(): void
    {
        $this->exec("UPDATE mediamanager_titles SET original_language = 'Tagalog'");
        $this->providerRow('source_id', 'TMDB Title', 2026, 'English', 306666);

        $this->merge()->log(new ResultHandler($this->logger));

        self::assertSame('Tagalog', $this->canonical()['original_language']);
    }

    public function testAManagerValueThatNamesNoLanguageLeavesAProvidersEnglish(): void
    {
        $this->exec("UPDATE mediamanager_titles SET original_language = 'Unknown'");
        $this->providerRow('source_id', 'TMDB Title', 2026, 'English', 306666);

        $this->merge()->log(new ResultHandler($this->logger));

        self::assertSame('English', $this->canonical()['original_language']);
    }

    public function testAProvidersLanguageOtherThanEnglishStillOutranksTheManagers(): void
    {
        $this->exec("UPDATE mediamanager_titles SET original_language = 'Chinese'");
        $this->providerRow('source_id', 'TMDB Title', 2026, 'Cantonese', 306666);

        $this->merge()->log(new ResultHandler($this->logger));

        self::assertSame('Cantonese', $this->canonical()['original_language']);
    }

    public function testNoFetchIsOwedWithoutAProvider(): void
    {
        $this->merge(providerUsable: false)->log(new ResultHandler($this->logger));

        self::assertSame([], $this->rows('SELECT media_title_id FROM owed_provider_fetches'));
    }

    private function providerRow(string $matchKind, string $title, int $year, string $language, int $tmdbId): void
    {
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, title, year, original_language, tmdb_id, fetched_at, created_at, updated_at)
            VALUES (1, 3, 'themoviedb', '{$tmdbId}', '{$matchKind}', '{$title}', {$year}, '{$language}', {$tmdbId}, '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
    }

    /**
     * @param array<string, list<string>>|null $fieldOrders Null reads the shipped field orders.
     * @return Result<int>
     */
    private function merge(?array $fieldOrders = null, bool $providerUsable = true): Result
    {
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturnCallback(static fn(string $key): Result => match (true) {
            $key === MetadataSourcePrecedence::FIELD_SETTING_KEY && $fieldOrders !== null => Result::successWithArray(['value' => $fieldOrders]),
            default => Result::successWithArray([]),
        });
        $handler = new ResultHandler($this->logger);

        return (new MetadataMergeService(
            $this->main,
            $this->factory,
            new MetadataSourcePrecedence($settings, $handler),
            $handler,
            $this->logger,
            $this->idChanges($providerUsable),
        ))->mergeTitles([1]);
    }

    /** The people of a title's NFO file fill in once a server's cast went, which a merge of the title does. */
    public function testALostCastOwesAMergeWhereAnNfoFileNamesPeople(): void
    {
        foreach ([2, 3] as $id) {
            $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES ({$id}, '/lib/{$id}', 'movie', 'n', 'n')");
            $this->exec("INSERT INTO nfo_files (id, file_path, role_kind, media_title_id, file_size, file_mtime, state_kind, created_at, updated_at) VALUES ({$id}, '/lib/{$id}/movie.nfo', 'movie', {$id}, 1, 1, 'read', 'n', 'n')");
            $this->exec("INSERT INTO nfo_titles (nfo_file_id, media_title_id, is_winner, people_json, created_at, updated_at) VALUES ({$id}, {$id}, 1, " . ($id === 2 ? "'{\"actor\":[{\"name\":\"A\"}]}'" : 'NULL') . ", 'n', 'n')");
        }
        $this->exec('DELETE FROM owed_title_merges');

        $this->idChanges(false)->castLost([1, 2, 3]);

        self::assertSame([['media_title_id' => 2, 'data_went' => 0]], $this->rows('SELECT media_title_id, data_went FROM owed_title_merges'));
    }

    private function idChanges(bool $providerUsable): MetadataProviderIdChanges
    {
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getEnabledConnections')->willReturn(
            $providerUsable ? [new Connection('tmdb-3', 'TMDB', 'themoviedb', true, '', 443, true, '', 'key', '')] : [],
        );

        return new MetadataProviderIdChanges(
            new ProviderAvailability($registry),
            new MetadataProviderOwedFetchRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory)),
            new ConnectionRepository($this->main, $this->factory, $this->logger, self::createStub(ConnectionTypeChangePurge::class), self::createStub(\App\Connections\Registry\ConnectionDataClearRepository::class)),
            new ResultHandler($this->logger),
            new MetadataProviderTitlesRegistry([FakeMetadataProviderTitles::TYPE => new FakeMetadataProviderTitles()]),
            new MetadataProviderTitleRepository($this->main, $this->logger, $this->factory, new MediaTitleOwedMergeRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory))),
            new MetadataProviderConversionAbsenceRepository($this->main, $this->logger, $this->factory),
            new MediaTitleOwedMergeRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory)),
        );
    }

    /** @return array<string, mixed> */
    private function canonical(): array
    {
        return $this->rows('SELECT mt.title, mt.release_year, mt.tmdb_id, mtd.release_date, mtd.original_language FROM media_titles mt LEFT JOIN media_title_details mtd ON mtd.media_title_id = mt.id WHERE mt.id = 1')[0];
    }
}
