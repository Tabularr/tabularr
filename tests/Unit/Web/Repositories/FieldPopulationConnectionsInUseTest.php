<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Core\Cache\CacheVersionRepository;
use App\Core\Cache\VersionedCache;
use App\Core\Database\DatabaseEpoch;
use App\Core\Utils\ResultHandler;
use App\Web\Repositories\FieldPopulationRepository;
use Tests\Support\ConnectionsInUseFixture;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * A column reads as filled only where a connection that is on fills it, as the merge reads the
 * sources, so a field that only a metadata provider, media manager, or media server connection that
 * is turned off holds, or only the credits of a provider connection that is off, reads as empty.
 */
final class FieldPopulationConnectionsInUseTest extends LibraryMutationDatabaseTest
{
    use ConnectionsInUseFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedConnectionsInUse();
    }

    public function testAFieldOnlyConnectionsThatAreOffFillReadsAsEmpty(): void
    {
        $provider = $this->population('themoviedb_title');
        self::assertSame([true, false], [$provider['themoviedb_title.title'], $provider['themoviedb_title.tagline']]);
        self::assertFalse($this->population('themoviedb_details')['themoviedb_details.facebook']);
        $manager = $this->population('mediamanager_title');
        self::assertSame([true, false], [$manager['mediamanager_title.studio'], $manager['mediamanager_title.certification']]);
        self::assertFalse($this->population('plex_title')['plex_title.studio']);
    }

    public function testCreditsOfAProviderConnectionThatIsOffDoNotFillAPeopleColumn(): void
    {
        $title = $this->population('title');
        self::assertSame([true, false], [$title['title.actors'], $title['title.writers']]);
        $people = $this->population('people');
        self::assertSame([true, false], [$people['people.actor'], $people['people.writer']]);
    }

    /** @return array<string, bool> */
    private function population(string $group): array
    {
        $cache = new VersionedCache(
            new CacheVersionRepository($this->main, $this->logger, $this->factory),
            $this->logger,
            new DatabaseEpoch(sys_get_temp_dir() . '/field-population-in-use-epoch-never-written'),
        );
        $result = (new FieldPopulationRepository($this->main, $this->logger, new ResultHandler($this->logger), $this->factory, $cache))->groupFieldPopulation($group);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }
}
