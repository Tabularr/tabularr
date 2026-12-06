<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Tmdb;

use App\Connections\Tmdb\TmdbEpisodeMapper;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\MetadataProviderEpisode;
use App\MetadataProvider\Models\MetadataProviderEpisodeList;
use App\MetadataProvider\Models\MetadataProviderEpisodeOrder;
use App\MetadataProvider\Models\MetadataProviderSeason;
use PHPUnit\Framework\TestCase;

/**
 * A TMDB episode group is numbered as Plex numbers it, measured on 54 groups on 2026-11-23: the
 * lists become seasons 1 and up, and a list that is mostly TMDB specials becomes season 0.
 */
final class TmdbEpisodeMapperTest extends TestCase
{
    /**
     * TMDB's community often names a type 2 group Absolute or Absolute Order, so Tabularr's own
     * Absolute over the aired seasons takes a name no group of that kind reads as, and a group
     * named as an order listed before it takes a number after its name.
     */
    public function testEachOrderOfASeriesIsNamedApartFromEveryOther(): void
    {
        $group = static fn(string $id, string $name, int $type): array => ['id' => $id, 'name' => $name, 'type' => $type, 'episode_count' => 3];
        $orders = TmdbEpisodeMapper::orders(['number_of_episodes' => 3, 'episode_groups' => ['results' => [
            $group('g1', 'Absolute Order', 2),
            $group('g2', 'Absolute', 2),
            $group('g3', 'Seasons', 7),
            $group('g4', ' seasons ', 7),
            $group('g5', 'Seasons 2', 7),
            $group('g6', 'Aired', 1),
        ]]]);

        self::assertSame(
            [['aired', 'Aired', ''], ['absolute', 'Absolute from Aired', ''], ['absolute', 'Absolute Order', 'g1'], ['absolute', 'Absolute', 'g2'],
                ['alternate', 'Seasons', 'g3'], ['alternate', 'seasons 3', 'g4'], ['alternate', 'Seasons 2', 'g5'], ['alternate', 'Aired 2', 'g6']],
            array_map(static fn(MetadataProviderEpisodeOrder $order): array => [$order->order->value, $order->name, $order->id], $orders),
        );
    }

    /** The raw `order` starts anywhere and TMDB lists the groups in any order. */
    public function testListsBecomeSeasonsFromOneInTheirOrderWhateverItsValuesAre(): void
    {
        $fromZero = self::group([self::list('Part 1', 0, [[1, 1], [1, 2]]), self::list('Part 2', 1, [[1, 3]])]);
        self::assertSame([[1, 'Part 1', 2], [2, 'Part 2', 1]], self::seasons($fromZero));
        self::assertSame(['S1E1 11', 'S1E2 12', 'S2E1 13'], self::places($fromZero));

        $gapped = self::group([self::list('Part 2', 9, [[1, 3]]), self::list('Part 1', 4, [[1, 1], [1, 2]])]);
        self::assertSame([[1, 'Part 1', 2], [2, 'Part 2', 1]], self::seasons($gapped));
        self::assertSame(['S1E1 11', 'S1E2 12', 'S2E1 13'], self::places($gapped));
    }

    /** An episode's number is its place in the list, whatever its `order` values are. */
    public function testEpisodesAreNumberedFromOneInTheirOrder(): void
    {
        $list = self::list('Season 1', 1, [[1, 3], [1, 1], [1, 2]]);
        $list['episodes'][0]['order'] = 7;
        $list['episodes'][1]['order'] = 2;
        $list['episodes'][2]['order'] = 5;

        self::assertSame(['S1E1 11', 'S1E2 12', 'S1E3 13'], self::places(self::group([$list])));
    }

    /** Wherever it stands and whatever its name, a list of specials is season 0 and the rest close up. */
    public function testAListThatIsMostlySpecialsIsSeasonZeroAndTheOthersCloseUp(): void
    {
        $list = self::group([
            self::list('Wave 1', 1, [[1, 1]]),
            self::list('Wave 2', 2, [[0, 1], [0, 2], [1, 2]]),
            self::list('Wave 3', 3, [[1, 3]]),
        ]);

        self::assertSame([[0, 'Wave 2', 3], [1, 'Wave 1', 1], [2, 'Wave 3', 1]], self::seasons($list));
        self::assertSame(['S0E1 1', 'S0E2 2', 'S0E3 12', 'S1E1 11', 'S2E1 13'], self::places($list));
    }

    public function testAListThatIsHalfSpecialsKeepsItsSeason(): void
    {
        self::assertSame([[1, 'Extended', 2]], self::seasons(self::group([self::list('Extended', 0, [[1, 1], [0, 1]])])));
    }

    /** Season 0 holds every list of specials, each numbered from 1, and no episode is lost. */
    public function testSeveralListsOfSpecialsShareSeasonZeroAndKeepEveryEpisodeAtOneNumber(): void
    {
        $list = self::group([
            self::list('Shorts 1', 0, [[0, 1], [0, 2]]),
            self::list('Wave 1', 1, [[1, 1]]),
            self::list('Shorts 2', 2, [[0, 3]]),
            self::list('Shorts 3', 3, [[0, 4], [0, 5]]),
        ]);

        self::assertSame([[0, 'Specials', 5], [1, 'Wave 1', 1]], self::seasons($list));
        self::assertSame(['S0E1 1', 'S0E1.2 3', 'S0E1.3 4', 'S0E2 2', 'S0E2.2 5', 'S1E1 11'], self::places($list));
    }

    public function testAnEmptyListIsNoSeason(): void
    {
        $list = self::group([self::list('Nothing', 0, []), self::list('Season 1', 1, [[1, 1]])]);

        self::assertSame([[1, 'Season 1', 1]], self::seasons($list));
        self::assertSame([], self::group([])->episodes);
    }

    /** One list at order 0, as TMDB's absolute groups are, counts its absolute numbers too. */
    public function testAnAbsoluteGroupAtOrderZeroCountsItsNumbers(): void
    {
        $list = TmdbEpisodeMapper::groupList(
            ['groups' => [self::list('Absolute', 0, [[1, 1], [1, 2], [2, 1]])]],
            new MetadataProviderEpisodeOrder(EpisodeOrder::Absolute, 'Absolute', 'g-1'),
        );

        self::assertSame([1, 2, 3], array_map(static fn(MetadataProviderEpisode $episode): ?int => $episode->absoluteNumber, $list->episodes));
    }

    /** @param list<array<string, mixed>> $lists */
    private static function group(array $lists): MetadataProviderEpisodeList
    {
        return TmdbEpisodeMapper::groupList(['groups' => $lists], new MetadataProviderEpisodeOrder(EpisodeOrder::Alternate, 'Seasons', 'g-1'));
    }

    /**
     * One list of a group, its episodes named by their aired season and number, whose provider id
     * is the two together.
     *
     * @param list<array{int, int}> $aired
     * @return array{name: string, order: int, episodes: list<array<string, int|string>>}
     */
    private static function list(string $name, int $order, array $aired): array
    {
        $episodes = [];
        foreach ($aired as $index => [$season, $number]) {
            $episodes[] = ['id' => $season * 10 + $number, 'name' => 'Episode', 'season_number' => $season, 'episode_number' => $number, 'order' => $index];
        }

        return ['name' => $name, 'order' => $order, 'episodes' => $episodes];
    }

    /** @return list<array{int, string, int|null}> */
    private static function seasons(MetadataProviderEpisodeList $list): array
    {
        return array_map(static fn(MetadataProviderSeason $season): array => [$season->number, $season->name, $season->episodeCount], $list->seasons);
    }

    /** @return list<string> */
    private static function places(MetadataProviderEpisodeList $list): array
    {
        return array_map(static fn(MetadataProviderEpisode $episode): string => sprintf(
            'S%dE%d%s %s',
            $episode->seasonNumber,
            $episode->episodeNumber,
            $episode->position > 1 ? '.' . $episode->position : '',
            $episode->providerId,
        ), $list->episodes);
    }
}
