<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider;

use App\Config\Config;
use App\Core\Database\Schema\RuntimeSchema;
use App\ImageCache\ArtworkCacheStore;
use App\ImageCache\CoverImage;
use App\Library\Identity\PeopleRepository;
use App\Library\Merge\MediaTitleOwedMergeRepository;
use App\Library\Owed\OwedWorkLedger;
use App\MetadataProvider\MetadataProviderConnectionPurge;
use App\MetadataProvider\Repositories\MetadataProviderConversionAbsenceRepository;
use App\MetadataProvider\Repositories\MetadataProviderMatchRepository;
use App\MetadataProvider\Repositories\MetadataProviderOwedFetchRepository;
use App\MetadataProvider\Repositories\MetadataProviderPassRepository;
use App\MetadataProvider\Repositories\MetadataProviderTitleRepository;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** A metadata provider connection that changes type loses its rows, seasons, episodes, names, pass record, match attempts, and owed fetches, owes their titles a merge, and leaves a person's matches. */
final class MetadataProviderConnectionPurgeTest extends LibraryMutationDatabaseTest
{
    use CreatesTemporaryDirectories;

    private ArtworkCacheStore $artwork;

    private const string NOW = '2026-11-13 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        \Tests\Support\OwedProviderFetchesView::create($this->db);
        $this->exec("ATTACH DATABASE ':memory:' AS runtime");
        foreach ([...RuntimeSchema::metadataProviderPassStatements(), ...RuntimeSchema::metadataProviderMatchStatements(), ...RuntimeSchema::metadataProviderConversionAbsenceStatements(), ...RuntimeSchema::metadataProviderOwedFetchStatements()] as $sql) {
            $this->exec($sql);
        }
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, 'tmdb-3', 'TMDB', 'themoviedb'), (4, 'tmdb-4', 'TMDB 2', 'themoviedb')");
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (1, '/tv/Show', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        foreach ([3, 4] as $connectionId) {
            $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, created_at, updated_at) VALUES (1, {$connectionId}, 'themoviedb', '10', 'source_id', '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO media_title_names (media_title_id, connection_id, kind, name, name_normalized) VALUES (1, {$connectionId}, 'alternate', 'Other', 'other')");
            $this->exec("INSERT INTO runtime.metadataprovider_passes (connection_id, fingerprint, ended_at, outcome_kind, answers, throttled_answers) VALUES ({$connectionId}, 'f', '" . self::NOW . "', 'rate_limited', 9, 9)");
            $this->exec("INSERT INTO runtime.metadataprovider_match_attempts (connection_id, media_title_id, inputs_hash, state, provider_id, score, attempted_at) VALUES ({$connectionId}, 1, 'h', 'review', '', 0.5, '" . self::NOW . "')");
            $this->exec("INSERT INTO owed_provider_fetches (connection_id, media_title_id, owed_at) VALUES ({$connectionId}, 1, '" . self::NOW . "')");
            $this->exec("INSERT INTO runtime.metadataprovider_match_candidates (connection_id, media_title_id, rank, provider_id, title, original_title, year, original_language, poster_path, overview, score, signals_json) VALUES ({$connectionId}, 1, 0, '10', 'Show', 'Show', 2020, 'en', '', '', 0.5, '{}')");
        }
        $this->exec("INSERT INTO metadataprovider_title_choices (media_title_id, service, provider_id, confirmed_at) VALUES (1, 'themoviedb', '10', '" . self::NOW . "')");
    }

    public function testATypeChangeTakesItsRowsAndNamesAndLeavesTheConfirmedMatch(): void
    {
        $purge = $this->purge();

        self::assertTrue($purge->purgeConnection(3)->isSuccess());

        self::assertSame([['connection_id' => 4]], $this->rows('SELECT connection_id FROM metadataprovider_titles'));
        self::assertSame([['connection_id' => 4]], $this->rows('SELECT connection_id FROM media_title_names'));
        self::assertSame([['connection_id' => 4]], $this->rows('SELECT connection_id FROM runtime.metadataprovider_passes'));
        self::assertSame([['connection_id' => 4]], $this->rows('SELECT connection_id FROM runtime.metadataprovider_match_attempts'));
        self::assertSame([['connection_id' => 4]], $this->rows('SELECT connection_id FROM runtime.metadataprovider_match_candidates'));
        self::assertSame([['connection_id' => 4]], $this->rows('SELECT connection_id FROM owed_provider_fetches'), 'The new type is owed no fetch of the old one.');
        self::assertCount(1, $this->rows('SELECT * FROM metadataprovider_title_choices'));
    }

    public function testATypeChangeTakesTheSameRows(): void
    {
        $purge = $this->purge();

        self::assertTrue($purge->purgeConnection(4)->isSuccess());

        self::assertSame([['connection_id' => 3]], $this->rows('SELECT connection_id FROM metadataprovider_titles'));
    }

    public function testATypeChangeTakesItsSeasonsAndEpisodesAndOwesTheTitleAMerge(): void
    {
        $this->exec("UPDATE metadataprovider_titles SET fetched_at = '" . self::NOW . "' WHERE connection_id = 3");
        $this->exec("INSERT INTO metadataprovider_volumes (media_title_id, connection_id, service, season_number, fetched_at, created_at, updated_at) VALUES (1, 3, 'themoviedb', 1, '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, fetched_at, created_at, updated_at) VALUES (1, 3, 'themoviedb', 1, 1, '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        $purge = $this->purge();

        self::assertTrue($purge->purgeConnection(3)->isSuccess());

        self::assertSame([], $this->rows('SELECT id FROM metadataprovider_volumes'));
        self::assertSame([], $this->rows('SELECT id FROM metadataprovider_entries'));
        self::assertSame([['media_title_id' => 1]], $this->rows('SELECT media_title_id FROM owed_title_merges'), 'No TMDB value outlives its connection in a canonical column.');
    }

    /** The purge runs inside the config sync's transaction, credits included. */
    public function testItDeletesCreditsInsideTheCallersTransaction(): void
    {
        $this->exec("INSERT INTO people (id, name, created_at, updated_at) VALUES (1, 'P', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, provider_connection_id, created_at, updated_at) VALUES (1, 1, 'actor', 3, '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec('BEGIN IMMEDIATE');
        $purged = $this->purge()->purgeConnection(3);
        $this->exec('COMMIT');

        self::assertTrue($purged->isSuccess(), $purged->getMessage());
        self::assertSame([], $this->rows('SELECT id FROM media_title_people'));
        self::assertSame([], $this->rows('SELECT id FROM people'));
    }

    /** No provider image outlives the connection that gave it, and other sources' images stay. */
    public function testEveryProvidersCachedImageGoesWithTheConnection(): void
    {
        $purge = $this->purge();
        foreach (['provider_1_poster', 'provider-person:2', 'provider-candidate:themoviedb:/a.jpg', 'v3_1_poster', 'person:2'] as $key) {
            $this->artwork->storeImage($key, new CoverImage('x', 'image/png'));
        }

        self::assertTrue($purge->purgeConnection(3)->isSuccess());

        self::assertSame(['person:2', 'v3_1_poster'], array_values(array_filter(
            ['person:2', 'provider-candidate:themoviedb:/a.jpg', 'provider-person:2', 'provider_1_poster', 'v3_1_poster'],
            fn(string $key): bool => $this->artwork->read($key) !== null,
        )));
    }

    private function purge(): MetadataProviderConnectionPurge
    {
        $config = self::createStub(Config::class);
        $config->method('getDataDir')->willReturn($this->createTemporaryDirectory('provider-images'));
        $this->artwork = new ArtworkCacheStore($config, $this->logger);

        return new MetadataProviderConnectionPurge(
            new MetadataProviderTitleRepository($this->main, $this->logger, $this->factory, new MediaTitleOwedMergeRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory))),
            new PeopleRepository($this->main, $this->factory, $this->logger),
            new MetadataProviderPassRepository($this->main, $this->logger, $this->factory),
            new MetadataProviderMatchRepository($this->main, $this->logger, $this->factory),
            new MetadataProviderConversionAbsenceRepository($this->main, $this->logger, $this->factory),
            $this->artwork,
            new MetadataProviderOwedFetchRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory)),
        );
    }
}
