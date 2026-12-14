<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\CompareFigures;
use App\Web\Presenters\CompareSide;
use App\Web\Presenters\EpisodeOrderGroup;
use App\Web\Presenters\MatchesArea;
use App\Web\Presenters\MatchesCount;
use App\Web\Presenters\MatchesFigures;
use App\Web\Presenters\MatchesMenu;
use App\Web\Presenters\MatchesNote;
use App\Web\Presenters\MatchesOverviewModel;
use App\Web\Presenters\MatchesStep;
use App\Web\Presenters\MatchesTone;
use App\Web\Presenters\MatchesViewName;
use App\Web\Presenters\ReviewMatchesQuery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The Metadata Matches overview in every state the mockup of 2026-11-30 draws, on the counts of the
 * reference library that it drew: work at every step, the titles done, everything done, Match
 * Titles by Name off, no media server, and TMDB off. Each state says which step is suggested,
 * what the top bar counts and says, and which lines and notes each card has.
 *
 * The Suggested rule: the first area in the order Titles, Episodes, and Media Server Matching that
 * has something waiting is suggested, and nothing is while nothing waits.
 */
final class MatchesOverviewModelTest extends TestCase
{
    /**
     * The figures of the full state, `o-all`, which every other state changes.
     *
     * @param list<array{service: string, label: string, count: int}> $matched
     */
    private static function all(array $matched = []): MatchesFigures
    {
        return new MatchesFigures(
            toDecide: 11,
            notFound: ['TMDB' => 17],
            missing: [
                ['service' => 'themoviedb', 'label' => 'TMDB', 'count' => 84, 'needed' => 84, 'unneeded' => [], 'fetchFailed' => 57],
                ['service' => 'thetvdb', 'label' => 'TheTVDB', 'count' => 2738, 'needed' => 0, 'unneeded' => ['movie' => 2738], 'fetchFailed' => 0],
            ],
            titles: 46605,
            lacking: 84,
            orderGroups: ['needs' => 318, 'switch' => 133, 'not' => 1, 'unmatched' => 23, 'unfetched' => 0, 'fits' => 10273, 'hidden' => 0, 'changed' => 0],
            serverGroups: ['switch' => 40, 'needs' => 20],
            wrongFiles: 8231,
            servers: [['name' => 'Emby', 'shown' => 215923, 'wrong' => 656], ['name' => 'Jellyfin', 'shown' => 215514, 'wrong' => 4703], ['name' => 'Plex Main', 'shown' => 349378, 'wrong' => 2872]],
            matched: $matched,
        );
    }

    /**
     * The figures of o-all with the values given in place of its own.
     *
     * @param array<string, int>|null $notFound
     * @param list<array{service: string, label: string, count: int, needed: int, unneeded: array<string, int>, fetchFailed: int}>|null $missing
     * @param array<string, int>|null $orderGroups
     * @param array<string, int>|null $serverGroups
     * @param list<array{name: string, shown: int, wrong: int}>|null $servers
     */
    private static function with(
        ?bool $matchingOn = null,
        ?bool $episodesOn = null,
        ?bool $serversOn = null,
        ?int $serversConnected = null,
        ?int $toDecide = null,
        ?array $notFound = null,
        ?int $moved = null,
        ?array $missing = null,
        ?int $lacking = null,
        ?array $orderGroups = null,
        ?array $serverGroups = null,
        ?int $wrongFiles = null,
        ?array $servers = null,
        ?CompareFigures $compare = null,
        ?bool $tmdbOn = null,
        string $serversNeeded = '',
    ): MatchesFigures {
        $all = self::all();

        return new MatchesFigures(
            matchingOn: $matchingOn ?? $all->matchingOn,
            episodesOn: $episodesOn ?? $all->episodesOn,
            serversOn: $serversOn ?? $all->serversOn,
            serversConnected: $serversConnected ?? $all->serversConnected,
            toDecide: $toDecide ?? $all->toDecide,
            notFound: $notFound ?? $all->notFound,
            moved: $moved ?? $all->moved,
            hidden: $all->hidden,
            missing: $missing ?? $all->missing,
            titles: $all->titles,
            lacking: $lacking ?? $all->lacking,
            orderGroups: $orderGroups ?? $all->orderGroups,
            serverGroups: $serverGroups ?? $all->serverGroups,
            wrongFiles: $wrongFiles ?? $all->wrongFiles,
            servers: $servers ?? $all->servers,
            compare: $compare ?? $all->compare,
            tmdbOn: $tmdbOn ?? $all->tmdbOn,
            serversNeeded: $serversNeeded,
        );
    }

    /** @return array<string, array{0: MatchesFigures, 1: ?MatchesArea, 2: int, 3: string}> */
    public static function states(): array
    {
        $titlesDone = ['toDecide' => 0, 'notFound' => ['TMDB' => 0], 'lacking' => 0];

        return [
            'o-all: work at every step suggests Titles' => [self::all(), MatchesArea::Titles, 28, 'Metadata Matches, 28 titles wait under Title Matching'],
            'o-link2: titles done suggests Episodes' => [self::with(...$titlesDone), MatchesArea::Episodes, 451, 'Metadata Matches, 451 series wait under Episode Matching'],
            'episodes done too suggests Media Server Matching' => [self::with(...$titlesDone + ['orderGroups' => ['fits' => 10748]]), MatchesArea::Servers, 60, 'Metadata Matches, 60 series wait under Media Server Matching'],
            'o-done: nothing waits, nothing is suggested' => [self::with(...$titlesDone + ['orderGroups' => ['fits' => 10748], 'serverGroups' => []]), null, 0, 'Metadata Matches, nothing waits'],
            'o-matching-off: Missing TMDB waits' => [self::with(...['matchingOn' => false, 'toDecide' => 0, 'notFound' => []]), MatchesArea::Titles, 84, 'Metadata Matches, 84 titles wait under Title Matching'],
            'o-no-server: Titles still first' => [self::with(...['serversOn' => false, 'servers' => [], 'serverGroups' => []]), MatchesArea::Titles, 28, 'Metadata Matches, 28 titles wait under Title Matching'],
            'o-tmdb-off: the wrong files are suggested' => [self::with(...['episodesOn' => false, 'toDecide' => 0, 'notFound' => [], 'orderGroups' => [], 'serverGroups' => ['needs' => 8], 'lacking' => 0, 'missing' => [['service' => 'thetvdb', 'label' => 'TheTVDB', 'count' => 2738, 'needed' => 0, 'unneeded' => ['movie' => 2738], 'fetchFailed' => 0]]]), MatchesArea::Servers, 8, 'Metadata Matches, 8 series wait under Media Server Matching'],
            'one title reads in the singular' => [self::with(...['toDecide' => 1, 'notFound' => ['TMDB' => 0]]), MatchesArea::Titles, 1, 'Metadata Matches, 1 title waits under Title Matching'],
            'a series with a file without an episode number waits under Episode Matching' => [self::with(...$titlesDone + ['orderGroups' => ['fits' => 10389, 'unnumbered' => 1]]), MatchesArea::Episodes, 1, 'Metadata Matches, 1 series waits under Episode Matching'],
            'a moved title waits under Title Matching' => [self::with(...$titlesDone + ['moved' => 2]), MatchesArea::Titles, 2, 'Metadata Matches, 2 titles wait under Title Matching'],
        ];
    }

    #[DataProvider('states')]
    public function testTheFirstAreaWithSomethingWaitingIsSuggestedAndTheTopBarCountsIt(MatchesFigures $figures, ?MatchesArea $suggested, int $count, string $name): void
    {
        $model = MatchesOverviewModel::of($figures);

        self::assertSame($suggested, $model->suggested()?->area);
        self::assertSame($count, $model->topbarCount());
        self::assertSame($name, $model->topbarName());
        self::assertSame([MatchesArea::Titles, MatchesArea::Episodes, MatchesArea::Servers], array_map(static fn(MatchesStep $step): MatchesArea => $step->area, $model->steps), 'Every area keeps its card whatever waits.');
    }

    public function testTheFullStateDrawsEveryLineOfTheMockupInItsOrder(): void
    {
        $model = MatchesOverviewModel::of(self::all());

        self::assertSame([
            ['11 titles have more than one candidate.', 'wait'],
            ['17 titles were not found on TMDB.', 'wait'],
            ['2,738 movies have no TheTVDB match.', ''],
            ['57 titles wait for an answer from TMDB.', ''],
        ], self::lines($model->step(MatchesArea::Titles)));
        self::assertSame('46,521 of 46,605 titles have every match they need.', $model->step(MatchesArea::Titles)->progressText);
        self::assertSame('Choose a match for the 28 titles that Tabularr could not match by itself.', $model->step(MatchesArea::Titles)->suggestion);
        self::assertSame([
            ['133 series have an order with every file at the same episode number that Tabularr does not number them by yet.', 'wait'],
            ['318 series have some files at another episode number in every order of TMDB and TVDB.', 'wait'],
            ['10,273 series have every file at the same episode number in the order Tabularr numbers them by.', ''],
            ['23 series wait for their match under Title Matching.', ''],
            ['1 series has no episodes yet on the provider it is matched on.', ''],
        ], self::lines($model->step(MatchesArea::Episodes)));
        self::assertSame('10,273 of 10,748 series have every file at the same episode number in Tabularr.', $model->step(MatchesArea::Episodes)->progressText);
        self::assertSame('Set the order that has every file at the same episode number in Tabularr for the 133 series that have one.', $model->step(MatchesArea::Episodes)->suggestion);
        self::assertSame([
            ['40 series are shown by a media server in an order that does not match every file, while the server offers one that does.', 'wait'],
            ['20 series have files a media server shows as the wrong episode, and no other order the server offers matches every file.', 'wait'],
        ], self::lines($model->step(MatchesArea::Servers)));
        self::assertSame('Emby shows 656 files wrong, Jellyfin shows 4,703, and Plex Main shows 2,872.', $model->step(MatchesArea::Servers)->servers);
        // Tabularr checks only which episodes a server shows wrong, and cannot tell whether it shows each other one right, so the line claims no right one and no bar fills for them.
        self::assertSame('Your media servers show 8,231 of their 780,815 episodes as the wrong episode or as no episode.', $model->step(MatchesArea::Servers)->progressText);
        self::assertSame([], $model->step(MatchesArea::Servers)->progress);
        self::assertSame([], [...$model->step(MatchesArea::Titles)->notes, ...$model->step(MatchesArea::Episodes)->notes, ...$model->step(MatchesArea::Servers)->notes]);
    }

    /** A step with nothing waiting keeps its quiet lines and its bar, which the card draws under "Nothing waiting". */
    public function testAStepWithNothingWaitingKeepsItsQuietLines(): void
    {
        $model = MatchesOverviewModel::of(self::with(...['toDecide' => 0, 'notFound' => ['TMDB' => 0], 'lacking' => 0]));
        $titles = $model->step(MatchesArea::Titles);

        self::assertSame(0, $titles->waiting());
        self::assertSame('', $titles->suggestion);
        self::assertSame([['2,738 movies have no TheTVDB match.', ''], ['57 titles wait for an answer from TMDB.', '']], self::lines($titles));
        self::assertSame('46,605 of 46,605 titles have every match they need.', $titles->progressText);
    }

    public function testMatchingOffSaysSoAndMissingWaitsInsteadOfToDecide(): void
    {
        $model = MatchesOverviewModel::of(self::with(...['matchingOn' => false, 'toDecide' => 0, 'notFound' => []]));
        $titles = $model->step(MatchesArea::Titles);

        self::assertSame([MatchesNote::MatchingOff], $titles->notes);
        self::assertSame(['84 titles have no TMDB match.', 'wait'], self::lines($titles)[0]);
        self::assertSame('Choose a match for the 84 titles that have no TMDB match.', $titles->suggestion);
        $menu = MatchesMenu::of(self::with(...['matchingOn' => false]), $model, null);
        self::assertSame(['Title: Missing TMDB' => MatchesTone::Wait, 'Title: Missing TheTVDB' => MatchesTone::Quiet], self::tones($menu, ['Title: Missing TMDB', 'Title: Missing TheTVDB']), 'A Missing view waits while matching is off only when a kind needs its provider.');
    }

    /** Without a media server the third card says once what it needs, as ProviderAvailability::unmetSentence() words it, and no note asks to connect one. */
    public function testWithoutAMediaServerTheThirdCardSaysWhatItNeeds(): void
    {
        $model = MatchesOverviewModel::of(self::with(...['serversOn' => false, 'servers' => [], 'serverGroups' => [], 'serversNeeded' => 'Needs a media server']));
        $servers = $model->step(MatchesArea::Servers);

        self::assertSame('Needs a media server', $servers->needs);
        self::assertSame([], $servers->notes);
        self::assertSame([], $servers->counts);
        self::assertSame([], $servers->progress);
        self::assertSame('Tabularr checks every episode a media server shows after each sync.', $servers->progressText);
        self::assertSame([MatchesNote::EpisodesWithoutServer], $model->step(MatchesArea::Episodes)->notes);
    }

    /**
     * A media server that is connected but whose series Tabularr has not read yet, as before the
     * first sync after it was connected ends, is not called missing: the third card says it waits
     * for that sync and links nowhere, and Episode Matching does not say it works without one.
     */
    public function testAConnectedMediaServerNotReadYetIsNotCalledMissing(): void
    {
        $model = MatchesOverviewModel::of(self::with(...['serversOn' => false, 'serversConnected' => 2, 'servers' => [], 'serverGroups' => []]));
        $servers = $model->step(MatchesArea::Servers);

        self::assertSame([MatchesNote::ServerNotRead], $servers->notes);
        self::assertSame([], $servers->counts);
        self::assertSame([], $model->step(MatchesArea::Episodes)->notes);
        self::assertStringNotContainsString('No media server', MatchesNote::ServerNotRead->matchesNoteHtml());
        self::assertSame(['', ''], [MatchesNote::ServerNotRead->linkText(), MatchesNote::ServerNotRead->linkUrl()]);
    }

    public function testWithTmdbAndTvdbOffEpisodesSaysItNeedsOneAndEveryWrongFileIsShownWrong(): void
    {
        $model = MatchesOverviewModel::of(self::with(...['episodesOn' => false, 'tmdbOn' => false, 'orderGroups' => [], 'serverGroups' => ['needs' => 8]]));

        self::assertSame([MatchesNote::TmdbOff], $model->step(MatchesArea::Titles)->notes);
        self::assertSame([MatchesNote::EpisodesNeedTmdb], $model->step(MatchesArea::Episodes)->notes);
        self::assertSame([], $model->step(MatchesArea::Episodes)->counts);
        self::assertSame('Episode Matching shows which order of TMDB or TVDB has the files of your series at the same episode number once one of them is on.', $model->step(MatchesArea::Episodes)->progressText);
        self::assertSame([['8 series have files a media server shows as the wrong episode, and no other order the server offers matches every file.', 'wait']], self::lines($model->step(MatchesArea::Servers)));
    }

    /**
     * Title Matching says TMDB is off whenever TMDB is off, while Episode Matching still counts its
     * series by TVDB's orders, because it needs one of the two providers.
     */
    public function testWithTmdbOffAloneTitlesSaysSoAndEpisodesStillCounts(): void
    {
        $model = MatchesOverviewModel::of(self::with(...['tmdbOn' => false]));

        self::assertSame([MatchesNote::TmdbOff], $model->step(MatchesArea::Titles)->notes);
        self::assertNotSame([], $model->step(MatchesArea::Episodes)->counts);
        self::assertSame([], MatchesOverviewModel::of(self::with(...['episodesOn' => true]))->step(MatchesArea::Titles)->notes, 'With TMDB on, Title Matching has no note.');
    }

    public function testTheMatchesListColorsWhatWaitsAndMarksThePageOnScreen(): void
    {
        $figures = self::all();
        $model = MatchesOverviewModel::of($figures);
        $menu = MatchesMenu::of($figures, $model, new ReviewMatchesQuery(ReviewMatchesQuery::ORDERS, group: EpisodeOrderGroup::Switch->value));

        self::assertFalse($menu->overview);
        self::assertSame(MatchesArea::Episodes, $menu->currentArea());
        self::assertSame([
            'Title: No Match' => MatchesTone::Wait, 'Title: Moved' => MatchesTone::Quiet, 'Title: Missing TMDB' => MatchesTone::Quiet,
            'Episode: No Match' => MatchesTone::Wait, 'Episode: Matched' => MatchesTone::Quiet,
            'Media Server: No Match' => MatchesTone::Wait,
        ], self::tones($menu, ['Title: No Match', 'Title: Moved', 'Title: Missing TMDB', 'Episode: No Match', 'Episode: Matched', 'Media Server: No Match']), 'A view that holds nothing is quiet whatever its kind.');
        self::assertSame([[MatchesViewName::NO_MATCH, true]], array_values(array_map(static fn(array $view): array => [$view['label'], $view['current']], array_filter($menu->areas[1]['views'], static fn(array $view): bool => $view['current']))));
        self::assertNotContains(EpisodeOrderGroup::Changed->label(), array_column($menu->areas[1]['views'], 'label'), 'A group listed only while it holds a series is left out while it holds none.');
        self::assertSame([28, 451, 60, 0], array_column($menu->areas, 'waiting'));
        self::assertSame('/partials/metadata-matches/menu?view=orders&group=switch', $menu->refreshUrl());
    }

    /**
     * Set by You follows the Matched views with its count in gray, because a title a person
     * decided waits for nothing, and its address opens the view.
     */
    public function testYourMatchesFollowsTheMatchedViewsAndWaitsForNothing(): void
    {
        $matched = [['service' => 'themoviedb', 'label' => 'TMDB', 'count' => 46521], ['service' => 'thetvdb', 'label' => 'TVDB', 'count' => 9800]];
        $before = MatchesOverviewModel::of(self::all($matched));
        $figures = new MatchesFigures(toDecide: 11, notFound: ['TMDB' => 17], titles: 46605, matched: $matched, yours: 1284);
        $menu = MatchesMenu::of($figures, MatchesOverviewModel::of($figures), new ReviewMatchesQuery(ReviewMatchesQuery::YOURS, providers: ['themoviedb', 'thetvdb']));

        $titles = $menu->areas[0]['views'];
        self::assertSame(['Matched TMDB', 'Matched TVDB', 'Set by You'], array_slice(array_column($titles, 'label'), -3));
        self::assertSame(1284, $titles[count($titles) - 1]['count']);
        self::assertSame(['Title: Set by You' => MatchesTone::Quiet], self::tones($menu, ['Title: Set by You']));
        self::assertSame('/metadata-matches/titles?view=yours', $titles[count($titles) - 1]['url']);
        self::assertSame(MatchesArea::Titles, $menu->currentArea());
        self::assertSame($before->topbarCount(), MatchesOverviewModel::of(self::all($matched))->topbarCount());
    }

    /**
     * Each provider's Matched view closes the Titles views with its count in gray, because a
     * matched title waits for nothing, so it changes neither what waits in Titles, nor the top
     * bar's count, nor the view a bare Titles address opens.
     */
    public function testTheMatchedViewsCloseTitlesAndCountNothingAsWaiting(): void
    {
        $matched = [['service' => 'themoviedb', 'label' => 'TMDB', 'count' => 46521], ['service' => 'thetvdb', 'label' => 'TVDB', 'count' => 9800]];
        $before = MatchesOverviewModel::of(self::all());
        $figures = self::all($matched);
        $model = MatchesOverviewModel::of($figures);
        $menu = MatchesMenu::of($figures, $model, new ReviewMatchesQuery('matched-thetvdb', providers: ['themoviedb', 'thetvdb']));

        $titles = $menu->areas[0]['views'];
        self::assertSame(['No Match', 'Moved'], array_slice(array_column($titles, 'label'), 0, 2), 'The views that wait come first.');
        self::assertSame(['Matched TMDB', 'Matched TVDB'], array_slice(array_column($titles, 'label'), -3, 2));
        self::assertSame([46521, 9800], array_slice(array_column($titles, 'count'), -3, 2));
        self::assertSame(['Title: Matched TMDB' => MatchesTone::Quiet, 'Title: Matched TVDB' => MatchesTone::Quiet], self::tones($menu, ['Title: Matched TMDB', 'Title: Matched TVDB']));
        self::assertSame('/metadata-matches/titles?view=matched-themoviedb', $titles[count($titles) - 3]['url']);
        self::assertSame(MatchesArea::Titles, $menu->currentArea());
        self::assertSame($before->step(MatchesArea::Titles)->waiting(), $model->step(MatchesArea::Titles)->waiting());
        self::assertSame([$before->topbarCount(), $before->topbarName()], [$model->topbarCount(), $model->topbarName()]);
        self::assertSame([ReviewMatchesQuery::NOT_FOUND, ''], $menu->firstWaiting(MatchesArea::Titles));
        self::assertSame('/partials/metadata-matches/menu?view=matched-thetvdb', $menu->refreshUrl());
    }

    public function testAnAreaAddressOpensItsFirstViewThatWaits(): void
    {
        $figures = self::with(...['toDecide' => 0, 'notFound' => ['TMDB' => 4], 'serverGroups' => []]);
        $menu = MatchesMenu::of($figures, MatchesOverviewModel::of($figures), null);

        self::assertTrue($menu->overview);
        self::assertSame([ReviewMatchesQuery::NOT_FOUND, ''], $menu->firstWaiting(MatchesArea::Titles));
        self::assertSame([ReviewMatchesQuery::ORDERS, EpisodeOrderGroup::Switch->value], $menu->firstWaiting(MatchesArea::Episodes), 'An area opens on the view its Suggested box names, though No Match comes first in the list.');
        self::assertSame([ReviewMatchesQuery::WRONG, EpisodeOrderGroup::Switch->value], $menu->firstWaiting(MatchesArea::Servers), 'With nothing waiting, an area opens its first view, No Match on Wrong Order.');
    }

    /**
     * Compare Providers follows the three steps in the Matches list, its views counted for the side
     * on screen, quiet whatever they hold, and each address keeping the side, with the overview's
     * own side when the overview is on screen.
     */
    public function testCompareProvidersFollowsTheStepsWithTheCountsOfTheSideOnScreen(): void
    {
        $figures = self::with(...['compare' => new CompareFigures([
            'tvdb' => [ReviewMatchesQuery::COMPARE_TITLES => 15, ReviewMatchesQuery::COMPARE_RECORDS => 240, ReviewMatchesQuery::COMPARE_SEASONS => 911],
            'tmdb' => [ReviewMatchesQuery::COMPARE_TITLES => 2714, ReviewMatchesQuery::COMPARE_RECORDS => 1405, ReviewMatchesQuery::COMPARE_SEASONS => 1034],
        ])]);
        $model = MatchesOverviewModel::of($figures);

        $first = MatchesMenu::of($figures, $model, null);
        self::assertSame(MatchesArea::Compare, $first->areas[3]['area']);
        self::assertSame([['Only on TVDB', 15], ['Unlinked Records', 240], ['Different Seasons', 911]], array_map(static fn(array $view): array => [$view['label'], $view['count']], $first->areas[3]['views']));
        self::assertSame([MatchesTone::Quiet, MatchesTone::Quiet, MatchesTone::Quiet], array_column($first->areas[3]['views'], 'tone'), 'Nothing in Compare Providers waits.');
        self::assertSame(0, $first->areas[3]['waiting']);
        self::assertSame('/metadata-matches/compare?view=compare-records', $first->areas[3]['views'][1]['url']);

        $tmdb = MatchesMenu::of($figures, $model, new ReviewMatchesQuery(ReviewMatchesQuery::COMPARE_SEASONS, side: CompareSide::Tmdb));
        self::assertSame([2714, 1405, 1034], array_column($tmdb->areas[3]['views'], 'count'));
        self::assertSame('/metadata-matches/compare?view=compare-titles&has=tmdb', $tmdb->areas[3]['views'][0]['url']);
        self::assertSame(MatchesArea::Compare, $tmdb->currentArea());
        self::assertSame('/partials/metadata-matches/menu?view=compare-seasons&has=tmdb', $tmdb->refreshUrl());
        self::assertSame([ReviewMatchesQuery::COMPARE_TITLES, ''], $tmdb->firstWaiting(MatchesArea::Compare));
        self::assertSame([28, 451, 60, 0], array_column($tmdb->areas, 'waiting'), 'The top bar and the tabs count nothing for Compare Providers.');
    }

    /** @return list<array{0: string, 1: string}> */
    private static function lines(MatchesStep $step): array
    {
        return array_map(static fn(MatchesCount $count): array => [$count->sentence(), $count->tone->value], $step->shownCounts());
    }

    /**
     * @param list<string> $labels
     * @return array<string, MatchesTone>
     */
    private static function tones(MatchesMenu $menu, array $labels): array
    {
        $tones = [];
        foreach ($menu->areas as $area) {
            foreach ($area['views'] as $view) {
                $name = $area['area']->shortName() . ': ' . $view['label'];
                if (in_array($name, $labels, true)) {
                    $tones[$name] = $view['tone'];
                }
            }
        }

        return $tones;
    }
}
