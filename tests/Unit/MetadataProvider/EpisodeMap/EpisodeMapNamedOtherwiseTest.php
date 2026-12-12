<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\EpisodeMap;

use App\MetadataProvider\EpisodeMap\EpisodeMapRepository;
use Tests\Support\EpisodeOrderDatabaseTest;

/**
 * SONARR_NAME_DISAGREES_PLAN part 2: the count an Episode Matching card warns of, the live files of
 * a series named for another episode than the one Sonarr has them under, whose match waits for a
 * person with Sonarr Differs. A file counts once however many providers' matches say so, and a
 * file a person decided, or one whose name agrees with Sonarr's while only Sonarr's date is off,
 * which is sure, is not counted.
 */
final class EpisodeMapNamedOtherwiseTest extends EpisodeOrderDatabaseTest
{
    public function testAFileNamedForAnotherEpisodeThanSonarrsCountsOnceUntilAPersonDecides(): void
    {
        $this->matched(1020, 'themoviedb', 'review', '["Name","Sonarr Differs"]');
        $this->matched(1020, 'thetvdb', 'review', '["Name","Sonarr Differs"]');

        self::assertSame([1 => 1], self::assertSucceeded($this->repository()->namedOtherwise([1])));
    }

    public function testADecidedOrSureFileIsNotCounted(): void
    {
        $this->matched(1020, 'themoviedb', 'person', '["Name","Sonarr Differs"]');
        $this->matched(1020, 'thetvdb', 'sure', '["Name","Date","Sonarr Differs"]');

        self::assertSame([], self::assertSucceeded($this->repository()->namedOtherwise([1])));
    }

    public function testAFileNoLongerOnDiskIsNotCounted(): void
    {
        $this->matched(1020, 'themoviedb', 'review', '["Name","Sonarr Differs"]');
        $this->exec("UPDATE media_files SET deleted_at = '" . self::NOW . "'");

        self::assertSame([], self::assertSucceeded($this->repository()->namedOtherwise([1])));
    }

    private function matched(int $entryId, string $service, string $state, string $proofs): void
    {
        $this->exec("INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, provider_ids_json, proofs_json, joined, created_at, updated_at)
            VALUES ({$entryId}, '{$service}', '{$state}', 'T10', '[\"T10\"]', '{$proofs}', 1, '" . self::NOW . "', '" . self::NOW . "')");
    }

    private function repository(): EpisodeMapRepository
    {
        return new EpisodeMapRepository($this->main, $this->logger, $this->factory);
    }
}
