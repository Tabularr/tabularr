<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Utils\NameMark;
use App\Web\Presenters\EpisodeMatchingPlace;
use App\Web\Presenters\EpisodeOrderGroup;
use App\Web\Presenters\ReviewMatchesQuery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Where a button outside a series' card opens the card on Episode Matching: the view of the group
 * the series is in, with the series found by its TMDB ID, else its TheTVDB ID, else its title and
 * year, and why there is no button for a series no view lists.
 */
final class EpisodeMatchingPlaceTest extends TestCase
{
    /** Each group a view of Episode Matching lists opens that group, as the address the page reads gives it. */
    public function testEachListedGroupOpensItsViewWithTheSeriesFound(): void
    {
        foreach (EpisodeOrderGroup::cases() as $group) {
            if (!$group->isStored()) {
                continue;
            }
            $place = EpisodeMatchingPlace::of($group->value, 'Severance', 2022, '95396', '371980');

            self::assertTrue($place->listed(), $group->value);
            self::assertSame((new ReviewMatchesQuery(ReviewMatchesQuery::ORDERS, group: $group->value, search: 'tmdb-95396'))->url(), $place->url);
            self::assertStringContainsString('group=' . $group->value, $place->url);
            self::assertSame('', $place->why);
            self::assertSame(['url' => $place->url, 'tooltip' => $place->tooltip], $place->toArray());
        }
        self::assertSame(
            NameMark::fromStars('Opens Episode: No Match (Wrong Order) on the *Metadata Matches* page, with this series found by its TMDB ID, where you change its episode order on its card'),
            EpisodeMatchingPlace::of('switch', 'Severance', 2022, '95396', '')->tooltip,
        );
    }

    /** A series with no TMDB ID is found by its TheTVDB ID, and one with neither by its title and year. */
    public function testASeriesWithoutATmdbIdIsFoundByItsTvdbIdOrItsTitleAndYear(): void
    {
        $tvdb = EpisodeMatchingPlace::of('fits', 'Severance', 2022, '', '371980');
        self::assertStringContainsString('q=tvdb-371980', $tvdb->url);
        self::assertStringContainsString('found by its TVDB ID', $tvdb->tooltip);

        $named = EpisodeMatchingPlace::of('unmatched', 'Severance', 2022, '', '');
        self::assertSame((new ReviewMatchesQuery(ReviewMatchesQuery::ORDERS, group: 'unmatched', search: 'Severance 2022'))->url(), $named->url);
        self::assertStringContainsString('found by its title and year', $named->tooltip);
        self::assertStringContainsString('q=Severance', EpisodeMatchingPlace::of('hidden', 'Severance', null, '', '')->url);
    }

    /** A series in no group a view lists gets no address, and the sentence that says why. */
    #[DataProvider('unlisted')]
    public function testASeriesNoViewListsGetsTheSentenceInPlaceOfTheButton(string $group): void
    {
        $place = EpisodeMatchingPlace::of($group, 'Severance', 2022, '95396', '371980');

        self::assertFalse($place->listed());
        self::assertSame('', $place->url);
        self::assertSame(EpisodeMatchingPlace::NOT_LISTED, $place->why);
        self::assertSame(['why' => EpisodeMatchingPlace::NOT_LISTED], $place->toArray());
    }

    /** @return iterable<string, array{string}> */
    public static function unlisted(): iterable
    {
        yield 'not grouped yet' => [''];
        yield 'not counted yet' => ['uncounted'];
        yield 'an old group' => ['ended'];
        yield 'set by you lists what was set' => [EpisodeOrderGroup::Chosen->value];
        yield 'no episode number lists files' => [EpisodeOrderGroup::NoEpisodeNumber->value];
    }
}
