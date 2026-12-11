<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\MatchesArea;
use App\Web\Presenters\MatchesFigures;
use App\Web\Presenters\MatchesMenu;
use App\Web\Presenters\MatchesOverviewModel;
use App\Web\Presenters\MatchesViewName;
use App\Web\Presenters\ReviewMatchesQuery;
use PHPUnit\Framework\TestCase;

/**
 * Title Matching has one page that waits for a person, Title: No Match, which lists the titles
 * Tabularr could not match by itself on a provider they need, with a switch inside between the
 * titles that have candidates and the titles that have none. The Matches list names it once and
 * counts both halves, and its Suggested box opens it. The address of the page that once listed
 * the titles with candidates on its own, `view=review`, is a view the page does not have, so it
 * opens No Match and says so, as any unknown view does.
 */
final class TitleNoMatchTest extends TestCase
{
    private const array PROVIDERS = ['themoviedb', 'thetvdb'];

    public function testTheMatchesListNamesOneNoMatchPageThatCountsBothHalves(): void
    {
        $figures = new MatchesFigures(toDecide: 11, notFound: ['TMDB' => 17, 'TVDB' => 2], moved: 3, missing: [['service' => 'themoviedb', 'label' => 'TMDB', 'count' => 40, 'needed' => 30, 'unneeded' => [], 'fetchFailed' => 0]]);
        $menu = MatchesMenu::of($figures, MatchesOverviewModel::of($figures), new ReviewMatchesQuery(ReviewMatchesQuery::NOT_FOUND, providers: self::PROVIDERS));

        $titles = $menu->areas[0]['views'];
        self::assertSame(['No Match', 'Moved', 'Missing TMDB', 'Set by You'], array_column($titles, 'label'));
        self::assertSame(30, $titles[0]['count'], 'No Match counts the titles with candidates and the titles with none.');
        self::assertTrue($titles[0]['current']);
    }

    public function testTheOldAddressOfTheTitlesWithCandidatesReadsAsAnUnknownView(): void
    {
        $query = new ReviewMatchesQuery('review', providers: self::PROVIDERS);

        self::assertSame([ReviewMatchesQuery::NOT_FOUND, '', 'review'], [$query->view, $query->group, $query->asked], 'No Match opens on neither half, and the page says the address names a view it does not have.');
        self::assertSame([ReviewMatchesQuery::NOT_FOUND, 'nothing'], [(new ReviewMatchesQuery('nothing'))->view, (new ReviewMatchesQuery('nothing'))->asked]);
        self::assertTrue((new ReviewMatchesQuery(ReviewMatchesQuery::NOT_FOUND, group: ReviewMatchesQuery::NO_MATCH_CANDIDATES))->hasCandidates());
        self::assertFalse((new ReviewMatchesQuery(ReviewMatchesQuery::NOT_FOUND, group: ReviewMatchesQuery::NO_MATCH_NONE))->hasCandidates());
        self::assertSame('/metadata-matches/titles?view=notfound&group=none', $query->url(['group' => ReviewMatchesQuery::NO_MATCH_NONE]));
        self::assertSame(ReviewMatchesQuery::NOT_FOUND, (new ReviewMatchesQuery())->view, 'A query that names no view is No Match.');
        self::assertSame('', (new ReviewMatchesQuery(ReviewMatchesQuery::NOT_FOUND, group: 'other'))->group, 'A half the page does not have reads as none named.');
    }

    public function testTheLegendDefinesNoMatchAsOnePageWithItsTwoHalves(): void
    {
        $terms = array_column(MatchesViewName::legend(MatchesArea::Titles), 'meaning', 'term');

        self::assertSame(['No Match', 'Moved', 'Missing', 'Matched', 'Set by You', 'Hidden'], array_keys($terms), 'The terms come in the order of the Matches list.');
        self::assertStringContainsString('could not match the title by itself', $terms['No Match']);
        self::assertStringContainsString('With Candidates', $terms['No Match']);
        self::assertStringContainsString('No Candidates', $terms['No Match']);
        self::assertSame('No Match', MatchesViewName::label('anything'), 'A view the names do not know is No Match, the page shown in its place.');
    }

    public function testTheSuggestedBoxCountsAndOpensTheWholePage(): void
    {
        $figures = new MatchesFigures(toDecide: 11, notFound: ['TMDB' => 17, 'TVDB' => 2]);
        $step = MatchesOverviewModel::of($figures)->step(MatchesArea::Titles);
        $menu = MatchesMenu::of($figures, MatchesOverviewModel::of($figures), null);

        self::assertSame('Choose a match for the 30 titles that Tabularr could not match by itself.', $step->suggestion);
        self::assertSame([ReviewMatchesQuery::NOT_FOUND, ''], $step->opens);
        self::assertStringContainsString('>Open Title: No Match</a>', $menu->suggestionHtml($step->suggestion, $step->opens));
        $one = MatchesOverviewModel::of(new MatchesFigures(notFound: ['TMDB' => 1]))->step(MatchesArea::Titles);
        self::assertSame('Choose a match for the title that Tabularr could not match by itself.', $one->suggestion);
    }
}
