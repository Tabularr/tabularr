<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\CompareSide;
use App\Web\Presenters\EpisodeOrderGroup;
use App\Web\Presenters\MatchesArea;
use App\Web\Presenters\MatchesViewName;
use App\Web\Presenters\ReviewMatchesQuery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Each view of Metadata Matches is named by a short term for the state of what it lists, and a view
 * named outside its own list carries its area's short name and a colon, such as "Title: Missing
 * TVDB", so the name reads alone.
 */
final class MatchesViewNameTest extends TestCase
{
    /** @return iterable<string, array{0: string, 1: string, 2: string, 3: ?CompareSide, 4: string, 5: string}> */
    public static function views(): iterable
    {
        yield 'potential match' => [ReviewMatchesQuery::NEEDS_REVIEW, '', '', null, 'Potential Match', 'Title: Potential Match'];
        yield 'no title match' => [ReviewMatchesQuery::NOT_FOUND, '', '', null, 'No Match', 'Title: No Match'];
        yield 'missing' => [ReviewMatchesQuery::MISSING_PREFIX . 'thetvdb', '', 'TVDB', null, 'Missing TVDB', 'Title: Missing TVDB'];
        yield 'moved' => [ReviewMatchesQuery::MOVED, '', '', null, 'Moved', 'Title: Moved'];
        yield 'matched' => [ReviewMatchesQuery::MATCHED_PREFIX . 'themoviedb', '', 'TMDB', null, 'Matched TMDB', 'Title: Matched TMDB'];
        yield 'set by you' => [ReviewMatchesQuery::YOURS, '', '', null, 'Set by You', 'Title: Set by You'];
        yield 'hidden' => [ReviewMatchesQuery::HIDDEN, '', '', null, 'Hidden', 'Title: Hidden'];
        yield 'wrong order' => [ReviewMatchesQuery::ORDERS, 'switch', '', null, 'Wrong Order', 'Episode: Wrong Order'];
        yield 'no matching order' => [ReviewMatchesQuery::ORDERS, 'needs', '', null, 'No Matching Order', 'Episode: No Matching Order'];
        yield 'missing a match' => [ReviewMatchesQuery::ORDERS, 'unmatched', '', null, 'Missing a Match', 'Episode: Missing a Match'];
        yield 'not fetched' => [ReviewMatchesQuery::ORDERS, 'unfetched', '', null, 'Not Fetched', 'Episode: Not Fetched'];
        yield 'no episodes' => [ReviewMatchesQuery::ORDERS, 'not', '', null, 'No Episodes', 'Episode: No Episodes'];
        yield 'matched series' => [ReviewMatchesQuery::ORDERS, 'fits', '', null, 'Matched', 'Episode: Matched'];
        yield 'hidden series' => [ReviewMatchesQuery::ORDERS, 'hidden', '', null, 'Hidden', 'Episode: Hidden'];
        yield 'series set by you' => [ReviewMatchesQuery::ORDERS, 'chosen', '', null, 'Set by You', 'Episode: Set by You'];
        yield 'set in media servers' => [ReviewMatchesQuery::ORDERS, 'changed', '', null, 'Set in Media Servers', 'Episode: Set in Media Servers'];
        yield 'server no match, wrong order' => [ReviewMatchesQuery::WRONG, 'switch', '', null, 'No Match', 'Media Server: No Match'];
        yield 'server no match, no matching order' => [ReviewMatchesQuery::WRONG, 'needs', '', null, 'No Match', 'Media Server: No Match'];
        yield 'only on tvdb' => [ReviewMatchesQuery::COMPARE_TITLES, '', '', CompareSide::Tvdb, 'Only on TVDB', 'Compare: Only on TVDB'];
        yield 'only on tmdb' => [ReviewMatchesQuery::COMPARE_TITLES, '', '', CompareSide::Tmdb, 'Only on TMDB', 'Compare: Only on TMDB'];
        yield 'unlinked records' => [ReviewMatchesQuery::COMPARE_RECORDS, '', '', CompareSide::Tvdb, 'Unlinked Records', 'Compare: Unlinked Records'];
        yield 'different seasons' => [ReviewMatchesQuery::COMPARE_SEASONS, '', '', CompareSide::Tmdb, 'Different Seasons', 'Compare: Different Seasons'];
    }

    #[DataProvider('views')]
    public function testEachViewIsNamedByItsStateAndOutsideItsListWithItsArea(string $view, string $group, string $provider, ?CompareSide $side, string $label, string $qualified): void
    {
        self::assertSame($label, MatchesViewName::label($view, $group, $provider, $side));
        self::assertSame($qualified, MatchesViewName::qualified($view, $group, $provider, $side));
    }

    public function testEpisodeAndMediaServerMatchingEachNameTheirWaitingPageNoMatch(): void
    {
        self::assertSame(['Episode: No Match', 'Media Server: No Match'], [MatchesViewName::noMatch(MatchesArea::Episodes), MatchesViewName::noMatch(MatchesArea::Servers)]);
        self::assertSame(['No Match', 'Wrong Order', 'No Matching Order'], array_slice(array_column(MatchesViewName::legend(MatchesArea::Servers), 'term'), 0, 3));
        self::assertSame(['No Match', 'Wrong Order', 'No Matching Order'], array_slice(array_column(MatchesViewName::legend(MatchesArea::Episodes), 'term'), 0, 3));
    }

    public function testTheAreasKeepTheirNamesAndHaveShortOnes(): void
    {
        self::assertSame(['Title Matching', 'Episode Matching', 'Media Server Matching', 'Compare Providers'], array_map(static fn(MatchesArea $area): string => $area->label(), MatchesArea::cases()));
        self::assertSame(['Title', 'Episode', 'Media Server', 'Compare'], array_map(static fn(MatchesArea $area): string => $area->shortName(), MatchesArea::cases()));
    }

    /** The legend of each area defines each term its list uses once, and no term uses "fits". */
    public function testEachAreasLegendDefinesTheTermsOfItsList(): void
    {
        $terms = static fn(MatchesArea $area): array => array_column(MatchesViewName::legend($area), 'term');

        self::assertSame(['Potential Match', 'No Match', 'Missing', 'Moved', 'Matched', 'Set by You', 'Hidden'], $terms(MatchesArea::Titles));
        self::assertSame([MatchesViewName::NO_MATCH, ...array_map(static fn(EpisodeOrderGroup $group): string => $group->label(), EpisodeOrderGroup::cases())], $terms(MatchesArea::Episodes));
        self::assertSame([MatchesViewName::NO_MATCH, 'Wrong Order', 'No Matching Order'], $terms(MatchesArea::Servers));
        self::assertSame(['Only on', 'Unlinked Records', 'Different Seasons'], $terms(MatchesArea::Compare));
        foreach (MatchesArea::cases() as $area) {
            foreach (MatchesViewName::legend($area) as $entry) {
                self::assertStringNotContainsStringIgnoringCase('fits', $entry['term'] . ' ' . $entry['meaning']);
                self::assertMatchesRegularExpression('/^[A-Z].*\.$/', $entry['meaning'], $entry['term'] . ' is defined in a whole sentence.');
            }
        }
    }

    /**
     * Media Server Matching judges each media server alone, so neither its legend nor Episode
     * Matching's sends a person from one area to the other to find out whether a series is right.
     */
    public function testEachLegendJudgesItsOwnAreaAlone(): void
    {
        $episodes = array_column(MatchesViewName::legend(MatchesArea::Episodes), 'meaning', 'term');
        $servers = array_column(MatchesViewName::legend(MatchesArea::Servers), 'meaning', 'term');

        self::assertStringContainsString('whatever a media server shows', $episodes['Matched']);
        self::assertStringNotContainsString('Episode Matching', implode(' ', $servers));
        self::assertStringNotContainsString('media server', $episodes[MatchesViewName::NO_MATCH]);
    }
}
