<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider;

use App\Connections\Registry\ConnectionDataClearRepository;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionTypeChangePurge;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Owed\OwedWorkLedger;
use App\Library\Paths\TitlePathResolver;
use App\Library\Scanner\ScanFence;
use App\MetadataProvider\MetadataProviderScanPhases;
use App\MetadataProvider\MetadataProviderTitleSync;
use App\MetadataProvider\Models\MetadataProviderPassKind;
use App\MetadataProvider\Repositories\MetadataProviderOwedFetchRepository;
use App\MetadataProvider\Repositories\MetadataProviderSourceIdRepository;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\StubConnectionRegistry;

/** What a scan's metadata provider phase owes when its lane could not answer for the scan's titles. */
final class MetadataProviderScanPhasesTest extends LibraryMutationDatabaseTest
{
    protected function setUp(): void
    {
        parent::setUp();
        \Tests\Support\OwedProviderFetchesView::create($this->db);
        $this->exec("ATTACH DATABASE ':memory:' AS runtime");
        foreach (RuntimeSchema::metadataProviderOwedFetchStatements() as $sql) {
            $this->exec($sql);
        }
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (9, 'thetvdb', 'TheTVDB', 'thetvdb'), (10, 'themoviedb', 'TMDB', 'themoviedb')");
        foreach ([[1, '/tv/Show', 'series'], [2, '/movies/Film (1995)', 'movie'], [3, '/music/Artist/Album', 'album']] as [$id, $path, $kind]) {
            $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES ({$id}, '{$path}', '{$kind}', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        }
    }

    /**
     * Get Recent Changes from Metadata Providers runs the Refresh pass of every provider, which
     * reads each connection's change feed and fetches every title it names in the whole library.
     * A run that names the folder of a file that just arrived, as a trigger's run does, asks for
     * no title at that folder, so the run's paths change nothing it does.
     */
    public function testTheRunOfGetRecentChangesFromMetadataProvidersReadsNoPathItNames(): void
    {
        $gates = \App\Library\ValueObjects\ScanGates::fromString((string) (new \App\Tasks\Execution\TaskRegistry())->get(\Tests\Support\Tasks\TaskKeys::scan('refresh-metadata-providers'))?->getScanPreset());
        self::assertSame(['thetvdb' => MetadataProviderPassKind::Refresh, 'themoviedb' => MetadataProviderPassKind::Refresh], array_intersect_key($gates->metadataProviderPasses, ['thetvdb' => 1, 'themoviedb' => 1]));

        $sync = $this->createMock(MetadataProviderTitleSync::class);
        $sync->expects(self::once())->method('refreshChanged')->willReturn(\App\Core\Models\Result::successWithObject(new \App\MetadataProvider\MetadataProviderSyncStats()));
        $sync->expects(self::never())->method('syncTitles');
        $phases = new MetadataProviderScanPhases(
            StubConnectionRegistry::withTypes('thetvdb', 'themoviedb')->providers(),
            $sync,
            new MetadataProviderSourceIdRepository($this->main, $this->logger, $this->factory),
            new MediaIdentityRepository($this->main, $this->logger, $this->factory),
            self::createStub(TitlePathResolver::class),
            new ResultHandler($this->logger),
            new MetadataProviderOwedFetchRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory)),
            new ConnectionRepository($this->main, $this->factory, $this->logger, self::createStub(ConnectionTypeChangePurge::class), self::createStub(ConnectionDataClearRepository::class)),
        );

        $fence = ScanFence::selected(['/tv/Show']);
        $phases->run('thetvdb', $gates->metadataProviderPasses['thetvdb'], $fence->select(['/tv/Show']), $fence, self::createStub(\App\Core\Progress\WorkProgressListener::class));

        self::assertSame(['scope' => [], 'found' => [], 'wholeLibrary' => false, 'inside' => null], $phases->scopeOf(MetadataProviderPassKind::Refresh, $fence->select(['/tv/Show']), $fence), 'The folder of the run names no title of the pass.');
    }

    /** Each usable connection of the type owes the movies and series at the paths, and no album. */
    public function testOweFoundOwesTheTypesConnectionsTheMoviesAndSeriesAtThePaths(): void
    {
        $handler = new ResultHandler($this->logger);
        $phases = new MetadataProviderScanPhases(
            StubConnectionRegistry::withTypes('thetvdb', 'themoviedb')->providers(),
            self::createStub(MetadataProviderTitleSync::class),
            new MetadataProviderSourceIdRepository($this->main, $this->logger, $this->factory),
            new MediaIdentityRepository($this->main, $this->logger, $this->factory),
            self::createStub(TitlePathResolver::class),
            $handler,
            new MetadataProviderOwedFetchRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory)),
            new ConnectionRepository($this->main, $this->factory, $this->logger, self::createStub(ConnectionTypeChangePurge::class), self::createStub(ConnectionDataClearRepository::class)),
        );

        $phases->oweFound('thetvdb', ['/tv/Show', '/movies/Film (1995)', '/music/Artist/Album', '/tv/Not Indexed']);

        self::assertSame(
            [[9, 1], [9, 2]],
            array_map(
                static fn(array $row): array => [RowCast::int($row['connection_id'] ?? null), RowCast::int($row['media_title_id'] ?? null)],
                $this->rows('SELECT connection_id, media_title_id FROM owed_provider_fetches ORDER BY connection_id, media_title_id'),
            ),
        );
    }
}
