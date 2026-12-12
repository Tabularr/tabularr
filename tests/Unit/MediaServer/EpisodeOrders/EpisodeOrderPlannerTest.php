<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\EpisodeOrders;

use App\Core\Models\Result;
use App\MediaServer\EpisodeOrders\EpisodeOrderPlan;
use App\MediaServer\EpisodeOrders\OrderTarget;
use App\MetadataProvider\MetadataProviderTitles;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\ExternalIdScheme;
use Tests\Support\EpisodeOrderDatabaseTest;

/**
 * Whether Set Episode Order tells the list of an order Plex reads for another show of the same
 * title and year from a short list of the series' own show. Plex keeps the IDs of the show before
 * when a person matches the item to another show of the same title and year, so only the list of
 * the order, which Plex's metadata service reads for the item's new show, tells the two apart. The
 * series, Some Show, has eight episodes at TMDB, T1 to T8, of which the files hold T1 to T5.
 */
final class EpisodeOrderPlannerTest extends EpisodeOrderDatabaseTest
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach ([1 => [1, 1], 2 => [1, 2], 3 => [2, 1], 4 => [2, 2], 5 => [3, 1], 6 => [3, 2], 7 => [4, 1], 8 => [4, 2]] as $id => [$season, $number]) {
            $this->exec("INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, provider_id, name, air_date, fetched_at, created_at, updated_at)
                VALUES (1, 0, 'themoviedb', {$season}, {$number}, 'T{$id}', 'Episode T{$id}', '2019-01-0{$id}', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        }
    }

    /**
     * TheTVDB's DVD order of a series often lists only the seasons that came out on DVD, so a person
     * who holds only the later seasons has no file among the episodes it lists. The list is still the
     * series' own, whose episodes Tabularr knows, so the order is offered and planned like any other.
     */
    public function testAShortListOfTheSeriesOwnShowThatHoldsNoneOfTheFilesIsPlanned(): void
    {
        $this->knowsFiles();
        $this->lists('tvdbDvd', ['T7', 'T8']);

        $plan = $this->plan('tvdbDvd');

        self::assertTrue($plan->isSuccess(), 'The series\' own show lists episodes Tabularr knows of the series: ' . $plan->getMessage());
    }

    public function testAListOfAnotherShowIsRefusedWithTheStepThatMatchesTheSeriesAgain(): void
    {
        $this->knowsFiles();
        $this->lists('tvdbDvd', ['O1', 'O2', 'O3', 'O4']);

        $plan = $this->plan('tvdbDvd');

        self::assertTrue($plan->isFailure());
        self::assertSame('Plex now matches this series to another show. If that show is wrong, choose Fix Match on the series in Plex.', $plan->getMessage());
    }

    /**
     * A series of which Tabularr knows the episode of one file only is guarded by the episodes the
     * provider lists for the series, which Tabularr keeps whatever files the person holds.
     */
    public function testASeriesWithOneKnownFileIsStillGuardedByTheEpisodesOfTheSeries(): void
    {
        $this->knows(101, 'T1');
        $this->lists('tvdbDvd', ['O1', 'O2', 'O3', 'O4']);

        self::assertTrue($this->plan('tvdbDvd')->isFailure(), 'The list holds no episode of the series at all.');
    }

    public function testTheSameShowInAnotherOrderIsPlanned(): void
    {
        $this->knowsFiles();
        $this->lists('tvdbDvd', ['T2', 'T1', 'T3', 'T4']);

        self::assertTrue($this->plan('tvdbDvd')->isSuccess());
    }

    /**
     * Where Tabularr keeps fewer than three episodes of the series, a list that holds none of them
     * says too little, because a list of the series' own show may leave out every one of so few, so
     * the order is planned and the check of the item's GUID before it is the only guard.
     */
    public function testASeriesOfWhichTabularrKnowsFewerThanThreeEpisodesIsNotJudgedByItsList(): void
    {
        $this->exec("DELETE FROM metadataprovider_entries WHERE provider_id NOT IN ('T1', 'T2')");
        $this->knows(101, 'T1');
        $this->knows(102, 'T2');
        $this->lists('tvdbDvd', ['O1', 'O2', 'O3', 'O4']);

        self::assertTrue($this->plan('tvdbDvd')->isSuccess());
    }

    /** Tabularr knows which TMDB episode each file of seasons one to three holds. */
    private function knowsFiles(): void
    {
        foreach ([101 => 'T1', 102 => 'T2', 201 => 'T3', 202 => 'T4', 301 => 'T5'] as $file => $id) {
            $this->knows($file, $id);
        }
    }

    /**
     * The order lists one episode at each number of season one, each with its TMDB ID.
     *
     * @param list<string> $ids
     */
    private function lists(string $orderId, array $ids): void
    {
        $this->orders->lists[$orderId] = [];
        foreach ($ids as $index => $id) {
            $guid = 'plex://listed/' . $id;
            $this->orders->lists[$orderId]['S01E0' . ($index + 1)] = $guid;
            $this->orders->listed[$guid] = ['date' => '2019-01-01', 'ids' => ['tmdb' => [$id]]];
        }
    }

    /** Tabularr is sure which TMDB episode the file's first episode is, by its name. */
    private function knows(int $fileId, string $providerId): void
    {
        $this->exec("INSERT OR REPLACE INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, provider_ids_json, proofs_json, joined, created_at, updated_at)
            VALUES ({$fileId}0, 'themoviedb', 'sure', '{$providerId}', '[\"{$providerId}\"]', '[\"Name\"]', 1, '" . self::NOW . "', '" . self::NOW . "')");
    }

    /** @return Result<EpisodeOrderPlan> */
    private function plan(string $orderId): Result
    {
        $server = $this->orderServers()->create($this->connection());
        self::assertNotNull($server);
        $target = new OrderTarget(1, 'Some Show', ['900']);
        $shows = self::assertSucceeded($this->planner()->shows($server, $target));

        return $this->planner()->plan($server, $target, $shows, $orderId);
    }

    protected function providerTitles(): MetadataProviderTitlesRegistry
    {
        $tmdb = self::createStub(MetadataProviderTitles::class);
        $tmdb->method('idScheme')->willReturn(ExternalIdScheme::Tmdb);

        return new MetadataProviderTitlesRegistry(['themoviedb' => $tmdb]);
    }
}
