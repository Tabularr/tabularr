<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\CompareFigures;
use App\Web\Presenters\CompareSide;
use App\Web\Presenters\MatchesArea;
use App\Web\Presenters\MatchesFigures;
use App\Web\Presenters\MatchesMenu;
use App\Web\Presenters\MatchesOverviewModel;
use App\Web\Presenters\ReviewMatchesQuery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every sentence a Suggested box of Metadata Matches can say ends with a button that opens the view
 * it names and says which view that is, with its area, such as "Open Title: Potential Match", on the overview and in each area's heading alike, so a
 * person never has to work out where the sentence means.
 */
final class MatchesSuggestionLinksTest extends TestCase
{
    private const array PROVIDERS = [
        ['service' => 'themoviedb', 'label' => 'TMDB', 'count' => 0, 'needed' => 0, 'unneeded' => [], 'fetchFailed' => 0],
    ];

    /**
     * One state for each sentence the overview model can say: the figures, the area the sentence
     * belongs to, and the label of the view it should open.
     *
     * @return iterable<string, array{MatchesFigures, MatchesArea, string}>
     */
    public static function suggestions(): iterable
    {
        yield 'titles to decide' => [new MatchesFigures(toDecide: 3, missing: self::PROVIDERS), MatchesArea::Titles, 'Title: Potential Match'];
        yield 'titles not found' => [new MatchesFigures(notFound: ['TMDB' => 2], missing: self::PROVIDERS), MatchesArea::Titles, 'Title: No Match'];
        yield 'one title not found' => [new MatchesFigures(notFound: ['TMDB' => 1], missing: self::PROVIDERS), MatchesArea::Titles, 'Title: No Match'];
        yield 'titles moved' => [new MatchesFigures(moved: 4, missing: self::PROVIDERS), MatchesArea::Titles, 'Title: Moved'];
        yield 'titles missing a match while matching is off' => [
            new MatchesFigures(matchingOn: false, missing: [['service' => 'themoviedb', 'label' => 'TMDB', 'count' => 5, 'needed' => 5, 'unneeded' => [], 'fetchFailed' => 0]]),
            MatchesArea::Titles,
            'Title: Missing TMDB',
        ];
        yield 'series ready to switch' => [new MatchesFigures(missing: self::PROVIDERS, orderGroups: ['switch' => 135]), MatchesArea::Episodes, 'Episode: No Match'];
        yield 'series that need a person' => [new MatchesFigures(missing: self::PROVIDERS, orderGroups: ['needs' => 7]), MatchesArea::Episodes, 'Episode: No Match'];
        yield 'series a server shows in the wrong order' => [
            new MatchesFigures(missing: self::PROVIDERS, serverGroups: ['switch' => 3], wrongFiles: 9, servers: [['name' => 'Plex', 'shown' => 100, 'wrong' => 9]]),
            MatchesArea::Servers,
            'Media Server: No Match',
        ];
        yield 'series no order a server offers matches' => [
            new MatchesFigures(missing: self::PROVIDERS, serverGroups: ['needs' => 2], wrongFiles: 9, servers: [['name' => 'Plex', 'shown' => 100, 'wrong' => 9]]),
            MatchesArea::Servers,
            'Media Server: No Match',
        ];
    }

    #[DataProvider('suggestions')]
    public function testEverySuggestionOpensTheViewItNames(MatchesFigures $figures, MatchesArea $area, string $label): void
    {
        $overview = MatchesOverviewModel::of($figures);
        $step = $overview->step($area);
        self::assertNotSame('', $step->suggestion, 'The state gives no suggestion.');
        self::assertNotSame([], $step->opens, 'The suggestion names no view.');

        // On the overview, where the menu marks no view, and on another view of the same area.
        $other = $area === MatchesArea::Titles ? ReviewMatchesQuery::HIDDEN : ReviewMatchesQuery::NEEDS_REVIEW;
        foreach ([null, new ReviewMatchesQuery($other)] as $query) {
            $html = MatchesMenu::of($figures, $overview, $query)->suggestionHtml($step->suggestion, $step->opens);

            self::assertStringContainsString(
                '<a class="btn btn--sm pm-suggestion__go" href="' . htmlspecialchars(MatchesMenu::viewUrl($step->opens[0] ?? '', $step->opens[1] ?? '')) . '"',
                $html,
            );
            self::assertMatchesRegularExpression('~>Open ' . preg_quote($label, '~') . '</a>$~', $html);
            self::assertStringContainsString(htmlspecialchars($step->suggestion), $html);
        }
    }

    /** @return iterable<string, array{CompareSide, string, string}> */
    public static function compareSuggestions(): iterable
    {
        foreach (CompareSide::cases() as $side) {
            yield $side->value . ' titles' => [$side, ReviewMatchesQuery::COMPARE_TITLES, 'Compare: Only on ' . $side->hasLabel()];
            yield $side->value . ' records' => [$side, ReviewMatchesQuery::COMPARE_RECORDS, 'Compare: Unlinked Records'];
            yield $side->value . ' seasons' => [$side, ReviewMatchesQuery::COMPARE_SEASONS, 'Compare: Different Seasons'];
        }
    }

    /** Compare Providers says its own sentence for each side, and it opens that side's view. */
    #[DataProvider('compareSuggestions')]
    public function testEveryCompareSuggestionOpensTheViewItNames(CompareSide $side, string $view, string $label): void
    {
        $compare = new CompareFigures([$side->value => [$view => 6]]);
        $figures = new MatchesFigures(missing: self::PROVIDERS, compare: $compare);
        $menu = MatchesMenu::of($figures, MatchesOverviewModel::of($figures), new ReviewMatchesQuery(ReviewMatchesQuery::COMPARE_TITLES === $view ? ReviewMatchesQuery::COMPARE_SEASONS : ReviewMatchesQuery::COMPARE_TITLES, side: $side));

        $html = $menu->suggestionHtml($compare->suggestion($side), $compare->opens($side));

        self::assertNotSame('', $compare->suggestion($side));
        self::assertStringContainsString(
            '<a class="btn btn--sm pm-suggestion__go" href="' . htmlspecialchars(MatchesMenu::viewUrl($view, '', $side === CompareSide::FIRST ? '' : $side->value)) . '"',
            $html,
        );
        self::assertMatchesRegularExpression('~>Open ' . preg_quote($label, '~') . '</a>$~', $html);
    }
}
