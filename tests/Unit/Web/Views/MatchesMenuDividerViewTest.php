<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Presenters\EpisodeOrderGroup;
use App\Web\Presenters\MatchesArea;
use App\Web\Presenters\MatchesFigures;
use App\Web\Presenters\MatchesMenu;
use App\Web\Presenters\MatchesOverviewModel;
use App\Web\Presenters\MatchesTone;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * In the Matches list, each of Title Matching, Episode Matching, and Media Server Matching starts
 * with the pages that wait for a person, whose counts show in teal while they hold something, and a
 * divider parts them from the lists below, so each area reads the same: what needs the person
 * first, then the lists. The divider follows what a page is, not what it holds, so it stays in its
 * place while every count is 0, and Compare Providers, where nothing waits, has none.
 */
final class MatchesMenuDividerViewTest extends TestCase
{
    public function testEachAreaPartsThePagesThatWaitFromTheLists(): void
    {
        $figures = new MatchesFigures(
            toDecide: 2,
            notFound: ['TMDB' => 1],
            moved: 1,
            missing: [['service' => 'themoviedb', 'label' => 'TMDB', 'count' => 40, 'needed' => 30, 'unneeded' => [], 'fetchFailed' => 0]],
            orderGroups: [EpisodeOrderGroup::Switch->value => 4, EpisodeOrderGroup::Needs->value => 5, EpisodeOrderGroup::NoEpisodeNumber->value => 1, EpisodeOrderGroup::Fits->value => 90],
            wrongShown: 7,
            wrongWaiting: 3,
        );
        $menu = MatchesMenu::of($figures, MatchesOverviewModel::of($figures), null);

        self::assertSame([
            MatchesArea::Titles->label()   => [['No Match', 'Moved'], ['Missing TMDB', 'Set by You']],
            MatchesArea::Episodes->label() => [[EpisodeOrderGroup::Switch->label(), EpisodeOrderGroup::Needs->label(), EpisodeOrderGroup::NoEpisodeNumber->label()], array_slice(self::labels(MatchesArea::Episodes, $menu), 3)],
            MatchesArea::Servers->label()  => [['Wrong Episodes'], ['Order Pending']],
            MatchesArea::Compare->label()  => [array_slice(self::labels(MatchesArea::Compare, $menu), 0), []],
        ], self::parted(self::render($menu)));
        foreach ($menu->areas as $area) {
            foreach ($area['views'] as $view) {
                self::assertTrue(!$view['waits'] || $view['tone'] !== MatchesTone::Quiet || $view['count'] === 0, $view['label'] . ' waits for a person, so its count shows in color while it holds something.');
            }
        }
    }

    public function testTheDividerStaysWhileNothingWaits(): void
    {
        $figures = new MatchesFigures(missing: [['service' => 'themoviedb', 'label' => 'TMDB', 'count' => 0, 'needed' => 0, 'unneeded' => [], 'fetchFailed' => 0]]);
        $parted = self::parted(self::render(MatchesMenu::of($figures, MatchesOverviewModel::of($figures), null)));

        self::assertSame([['No Match', 'Moved'], ['Missing TMDB', 'Set by You']], $parted[MatchesArea::Titles->label()]);
        self::assertSame(['Wrong Episodes'], $parted[MatchesArea::Servers->label()][0]);
    }

    /** @return list<string> */
    private static function labels(MatchesArea $area, MatchesMenu $menu): array
    {
        foreach ($menu->areas as $entry) {
            if ($entry['area'] === $area) {
                return array_column($entry['views'], 'label');
            }
        }

        return [];
    }

    /**
     * Each area's views as drawn, split at its divider: the views above it, then those below. An
     * area with no divider has all its views first.
     *
     * @return array<string, array{0: list<string>, 1: list<string>}>
     */
    private static function parted(string $html): array
    {
        preg_match_all('~<div class="pm-nav__group">(.*?)</div>\s*(?=<div class="pm-nav__group">|<a class="pm-nav__hidden)~s', $html, $groups);
        $parted = [];
        foreach ($groups[1] as $group) {
            preg_match('~<div class="pm-nav__heading">([^<]*)</div>~', $group, $heading);
            $halves = preg_split('~<hr class="pm-nav__divider">~', $group) ?: [];
            self::assertLessThanOrEqual(2, count($halves), 'An area has one divider at most.');
            $names = [];
            foreach ([0, 1] as $half) {
                preg_match_all('~<span class="pm-nav__label">([^<]*)</span>~', $halves[$half] ?? '', $found);
                $names[$half] = $found[1];
            }
            $parted[html_entity_decode($heading[1] ?? '')] = [$names[0], $names[1]];
        }

        return $parted;
    }

    private static function render(MatchesMenu $menu): string
    {
        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/review-matches-menu.php', ['menu' => $menu]);
    }
}
