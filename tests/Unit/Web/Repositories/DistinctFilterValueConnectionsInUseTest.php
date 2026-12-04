<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Web\Repositories\DistinctFilterValueRepository;
use Tests\Support\ConnectionsInUseFixture;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * A filter offers only the values of connections that are on, as the merge reads them, so a
 * metadata provider, media manager, or media server connection that is turned off suggests nothing,
 * and neither do the people a provider connection that is off credited.
 */
final class DistinctFilterValueConnectionsInUseTest extends LibraryMutationDatabaseTest
{
    use ConnectionsInUseFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedConnectionsInUse();
    }

    public function testAProvidersFieldsOfferOnlyConnectionsThatAreOn(): void
    {
        self::assertSame(['TMDB Title'], $this->offered('themoviedb_title', 'title'));
        self::assertSame(['TMDB Name'], $this->offered('themoviedb_title', 'other_names'));
        self::assertSame([], $this->offered('themoviedb_details', 'facebook'));
    }

    public function testAMediaManagersAndAMediaServersFieldsOfferOnlyConnectionsThatAreOn(): void
    {
        self::assertSame(['Studio'], $this->offered('mediamanager_title', 'studio'));
        self::assertSame(['Sonarr Name', 'TMDB Name'], $this->offered('mediamanager_title', 'alternate_titles'), 'The column lists the names every source in use gave.');
        self::assertSame([], $this->offered('plex_title', 'studio'));
    }

    public function testPeopleOfferOnlyTheCreditsOfConnectionsThatAreOn(): void
    {
        self::assertSame(['Actor'], $this->offered('title', 'actors'));
        self::assertSame(['Actor'], $this->offered('title', 'person'));
        self::assertSame(['Actor'], $this->offered('people', 'person'));
        self::assertSame([], $this->offered('people', 'writer'));
    }

    /** @return list<string> */
    private function offered(string $source, string $field): array
    {
        $result = (new DistinctFilterValueRepository($this->main, $this->logger, $this->factory))->fetchDistinctFilterValues($source, $field);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $values = $result->getValue()['values'] ?? [];
        self::assertIsArray($values);

        return array_values(array_map(static fn(mixed $value): string => is_scalar($value) ? (string) $value : '', $values));
    }
}
