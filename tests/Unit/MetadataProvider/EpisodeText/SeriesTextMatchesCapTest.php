<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\EpisodeText;

use App\Config\SettingsRegistry;
use App\Core\Utils\Cast;
use App\MetadataProvider\EpisodeText\SeriesTextRepository;
use Tests\Support\SeriesTextDatabaseTest;

/**
 * The provider's answer of a whole series reads the episode matches of every season it is asked for
 * at once, for the directors, the writers, and the stills, and the cap on those matches holds for each
 * season alone, as {@see SettingsRegistry::PLEX_PROVIDER_EPISODES_PER_ANSWER} says. A cap on all the
 * seasons together would leave the crew and stills out of the later seasons of a long series while
 * their text is sent.
 */
final class SeriesTextMatchesCapTest extends SeriesTextDatabaseTest
{
    private const int TITLE = 7;

    /**
     * Three seasons of 1,000 episodes, each matched to TMDB and to TheTVDB, are 6,000 matches, three
     * times the cap of 2,000, and every one of them is read.
     */
    public function testTheCapHoldsForEachSeasonAndNotForTheSeasonsTogether(): void
    {
        $this->longSeries(3, 1000);

        $matches = $this->repository()->matches(self::TITLE, [1, 2, 3], ['themoviedb', 'thetvdb'], SettingsRegistry::PLEX_PROVIDER_EPISODES_PER_ANSWER)->getValue();

        self::assertCount(6000, $matches);
        self::assertSame([1 => 2000, 2 => 2000, 3 => 2000], $this->perSeason($matches));
        self::assertContains(1000, array_map(static fn(array $match): int => $match['season'] === 3 ? $match['number'] : 0, $matches), 'The last episode of the last season keeps its matches.');
    }

    /** A season past the cap keeps its lowest numbers up to the cap, and the other seasons keep theirs. */
    public function testASeasonPastTheCapKeepsItsLowestNumbers(): void
    {
        $this->longSeries(3, 40);

        $matches = $this->repository()->matches(self::TITLE, [1, 2, 3], ['themoviedb', 'thetvdb'], 25)->getValue();

        self::assertSame([1 => 50, 2 => 50, 3 => 50], $this->perSeason($matches));
        self::assertSame([25], array_values(array_unique(array_filter(array_column($matches, 'number'), static fn(int $number): bool => $number >= 25))), 'Each season keeps its numbers up to 25 and none past it.');
    }

    private function repository(): SeriesTextRepository
    {
        return new SeriesTextRepository($this->main, $this->factory, $this->logger);
    }

    /** A series of this many seasons of this many episodes, each episode matched to TMDB and to TheTVDB. */
    private function longSeries(int $seasons, int $episodes): void
    {
        $now = self::NOW;
        $title = self::TITLE;
        $this->series($title, '/tv/Long Show', 7777, 8888);
        $this->exec("WITH RECURSIVE s(n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM s WHERE n < {$seasons})
            INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) SELECT {$title} * 1000 + n, {$title}, n, '{$now}', '{$now}' FROM s");
        $this->exec("WITH RECURSIVE e(n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM e WHERE n < {$episodes})
            INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at)
            SELECT 900000 + v.number * 10000 + e.n, v.id, {$title}, e.n, '{$now}', '{$now}' FROM media_volumes v CROSS JOIN e WHERE v.media_title_id = {$title}");
        foreach (['themoviedb', 'thetvdb'] as $service) {
            $this->exec("INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, joined, created_at, updated_at)
                SELECT id, '{$service}', 'sure', CAST(id AS TEXT), 1, '{$now}', '{$now}' FROM media_entries WHERE media_title_id = {$title}");
        }
    }

    /**
     * @param list<array{season: int, number: int, service: string, ids: list<string>}> $matches
     * @return array<int, int>
     */
    private function perSeason(array $matches): array
    {
        $counts = [];
        foreach ($matches as $match) {
            $counts[$match['season']] = Cast::toInt($counts[$match['season']] ?? 0) + 1;
        }
        ksort($counts);

        return $counts;
    }
}
