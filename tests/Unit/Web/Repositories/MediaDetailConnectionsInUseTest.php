<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Core\Utils\SystemMonotonicClock;
use App\Web\Repositories\MediaDetailRepository;
use Tests\Support\ConnectionsInUseFixture;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * The detail panel keeps showing a source whose connection is off, and says whether each source's
 * connection is in use, so the Sources tab and the Overview can say that a connection that is off
 * gives the title nothing. When a title is held by a connection that is off and one that is on, the
 * panel shows the row of the one that is on, which the merge reads.
 */
final class MediaDetailConnectionsInUseTest extends LibraryMutationDatabaseTest
{
    use ConnectionsInUseFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedConnectionsInUse();
    }

    public function testAProviderRowSaysWhetherItsConnectionIsInUse(): void
    {
        self::assertSame([['Off TMDB Title', 0]], $this->providers(1));
        self::assertSame([['TMDB Title', 1]], $this->providers(2));

        $this->exec('UPDATE connections SET enabled = 1 WHERE id = 3');

        self::assertSame([['Off TMDB Title', 1]], $this->providers(1));
    }

    public function testAMediaManagerAndAMediaServerSayWhetherTheirConnectionIsInUse(): void
    {
        self::assertSame(['Off Sonarr Title', false], $this->source(1, 'media_manager_details', 'title'));
        self::assertSame(['Off Plex Studio', false], $this->source(1, 'plex_details', 'studio'));
        self::assertSame(['Sonarr Title', true], $this->source(2, 'media_manager_details', 'title'));

        $this->exec('UPDATE connections SET enabled = 1 WHERE id IN (2, 6)');

        self::assertSame(['Off Sonarr Title', true], $this->source(1, 'media_manager_details', 'title'));
        self::assertSame(['Off Plex Studio', true], $this->source(1, 'plex_details', 'studio'));
    }

    public function testATitleHeldByAConnectionThatIsOffAndOneThatIsOnShowsTheOneThatIsOn(): void
    {
        $now = '2026-11-30 00:00:00';
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, title, created_at, updated_at) VALUES (1, 7, 'sonarr', 'On Sonarr Title', '{$now}', '{$now}')");

        self::assertSame(['On Sonarr Title', true], $this->source(1, 'media_manager_details', 'title'));
    }

    /** @return list<array{0: string, 1: int}> Each provider row's title, and whether its connection is in use. */
    private function providers(int $titleId): array
    {
        $result = $this->repository()->fetchMetadataProviderDetails($titleId);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return array_map(static fn(array $row): array => [is_string($row['title'] ?? null) ? $row['title'] : '', is_int($row['connection_in_use'] ?? null) ? $row['connection_in_use'] : -1], $result->getValue());
    }

    /** @return array{0: mixed, 1: mixed} One field of a source's details, and whether its connection is in use. */
    private function source(int $titleId, string $key, string $field): array
    {
        $result = $this->repository()->fetchTitleById($titleId);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $value = $result->getValue();
        self::assertIsArray($value);
        $details = $value[$key] ?? null;
        self::assertIsArray($details);

        return [$details[$field] ?? null, $details['connection_in_use'] ?? null];
    }

    private function repository(): MediaDetailRepository
    {
        return new MediaDetailRepository(new SystemMonotonicClock(), $this->main, $this->logger, $this->factory);
    }
}
