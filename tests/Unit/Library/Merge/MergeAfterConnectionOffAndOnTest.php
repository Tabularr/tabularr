<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Merge;

use App\Config\AppSettingsRepository;
use App\Config\Registry\ProviderAvailability;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionDataClearRepository;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionTypeChangePurge;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Models\Result;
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
 * A title merged again after one of its connections was turned off and on again shows what it
 * showed before, with nothing left from the time the connection was off.
 *
 * The title holds a row of each kind of source the merge reads by connection: Sonarr, a media
 * manager, Jellyfin, a media server, and two TMDB connections, whose rows differ so the lower
 * connection's row is the one that shows. Each connection in turn is turned off, the title is merged,
 * the connection is turned on, and the title is merged again, and every column the merge writes is
 * compared with the first merge. The merge reads stored rows only, so no request is made.
 */
final class MergeAfterConnectionOffAndOnTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-12-03 06:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("ATTACH DATABASE ':memory:' AS runtime");
        foreach ([...RuntimeSchema::metadataProviderOwedFetchStatements(), ...RuntimeSchema::metadataProviderConversionAbsenceStatements()] as $sql) {
            $this->exec($sql);
        }
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES
            (1, 'sonarr-1', 'Sonarr', 'sonarr'), (2, 'jellyfin-2', 'Jellyfin', 'jellyfin'),
            (3, 'tmdb-3', 'TMDB', 'themoviedb'), (4, 'tmdb-4', 'TMDB Two', 'themoviedb')");
        $now = self::NOW;
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (1, '/tv/Show (2020)', 'series', '{$now}', '{$now}')");
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, title, year, original_language, tmdb_id, created_at, updated_at)
            VALUES (1, 1, 'sonarr', 'Sonarr Show', 2020, 'English', 306666, '{$now}', '{$now}')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, library_type, title, year, content_rating, studio, created_at, updated_at)
            VALUES (1, 2, 'jellyfin', 'jf-1', 'series', 'Jellyfin Show', 2020, 'TV-14', 'Jellyfin Studio', '{$now}', '{$now}')");
        foreach ([3 => ['TMDB Three', 'Tagalog', 'The tagline of three'], 4 => ['TMDB Four', 'Korean', 'The tagline of four']] as $connection => [$title, $language, $tagline]) {
            $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, title, year, original_language, tagline, tmdb_id, fetched_at, created_at, updated_at)
                VALUES (1, {$connection}, 'themoviedb', '306666', 'source_id', '{$title}', 2021, '{$language}', '{$tagline}', 306666, '{$now}', '{$now}', '{$now}')");
        }
    }

    public function testEveryConnectionTurnedOffAndOnAgainLeavesTheTitleAsItWas(): void
    {
        $this->merge();
        $before = $this->shown();
        self::assertSame('Tagalog', $before['details']['original_language'] ?? null, 'The lower TMDB connection is the one that shows.');

        foreach ([1, 2, 3, 4] as $connection) {
            $this->exec("UPDATE connections SET enabled = 0 WHERE id = {$connection}");
            $this->merge();
            $whileOff = $this->shown();
            $this->exec("UPDATE connections SET enabled = 1 WHERE id = {$connection}");
            $this->merge();

            self::assertSame($before, $this->shown(), "Connection {$connection} turned off and on again.");
            if ($connection === 3) {
                self::assertSame('Korean', $whileOff['details']['original_language'] ?? null, 'While the lower TMDB connection is off, the other one shows.');
            }
        }
    }

    public function testTwoConnectionsTurnedOffTogetherAndOnInTheOtherOrderLeaveTheTitleAsItWas(): void
    {
        $this->merge();
        $before = $this->shown();

        $this->exec('UPDATE connections SET enabled = 0 WHERE id IN (2, 3)');
        $this->merge();
        $this->exec('UPDATE connections SET enabled = 1 WHERE id = 3');
        $this->merge();
        $this->exec('UPDATE connections SET enabled = 1 WHERE id = 2');
        $this->merge();

        self::assertSame($before, $this->shown());
    }

    private function merge(): void
    {
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(Result::successWithArray([]));
        $handler = new ResultHandler($this->logger);
        $merged = (new MetadataMergeService(
            $this->main,
            $this->factory,
            new MetadataSourcePrecedence($settings, $handler),
            $handler,
            $this->logger,
            $this->idChanges(),
        ))->mergeTitles([1]);
        self::assertTrue($merged->isSuccess(), $merged->getMessage());
    }

    /**
     * Every column the merge writes for the title, without the times a row was written.
     *
     * @return array{title: array<array-key, mixed>, details: array<array-key, mixed>}
     */
    private function shown(): array
    {
        $strip = static fn(array $row): array => array_filter($row, static fn(string $key): bool => !str_ends_with($key, '_at'), ARRAY_FILTER_USE_KEY);
        $title = $this->rows('SELECT * FROM media_titles WHERE id = 1')[0] ?? [];
        $details = $this->rows('SELECT * FROM media_title_details WHERE media_title_id = 1')[0] ?? [];

        return ['title' => $strip($title), 'details' => $strip($details)];
    }

    private function idChanges(): MetadataProviderIdChanges
    {
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getEnabledConnections')->willReturn([new Connection('tmdb-3', 'TMDB', 'themoviedb', true, '', 443, true, '', 'key', '')]);

        return new MetadataProviderIdChanges(
            new ProviderAvailability($registry),
            new MetadataProviderOwedFetchRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory)),
            new ConnectionRepository($this->main, $this->factory, $this->logger, self::createStub(ConnectionTypeChangePurge::class), self::createStub(ConnectionDataClearRepository::class)),
            new ResultHandler($this->logger),
            new MetadataProviderTitlesRegistry([FakeMetadataProviderTitles::TYPE => new FakeMetadataProviderTitles()]),
            new MetadataProviderTitleRepository($this->main, $this->logger, $this->factory, new MediaTitleOwedMergeRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory))),
            new MetadataProviderConversionAbsenceRepository($this->main, $this->logger, $this->factory),
            new MediaTitleOwedMergeRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory)),
        );
    }
}
