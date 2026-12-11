<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Config\Icon;
use App\Web\Presenters\EpisodeOrderGroup;
use App\Web\Presenters\MatchesArea;
use App\Web\Presenters\MatchesFigures;
use App\Web\Presenters\MatchesMenu;
use App\Web\Presenters\MatchesOverviewModel;
use App\Web\Presenters\MatchesTone;
use App\Web\Presenters\ReviewMatchesQuery;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * In the Matches list, each of Title Matching, Episode Matching, and Media Server Matching starts
 * with the pages that wait for a person, whose counts show in teal while they hold something, and
 * every row of an area sits at the same spacing under the area's heading, whose rule is the only
 * line in the area, so the lists below read as part of their area. The page to start with,
 * No Match, carries the icon of the Needs a Match band before its name, in the sidebar and in the
 * tabs below 960 pixels. Compare Providers, where nothing waits, has no such page.
 */
final class MatchesMenuStartMarkViewTest extends TestCase
{
    public function testEachAreaMarksItsNoMatchPageAndDrawsNoDivider(): void
    {
        $menu = MatchesMenu::of(self::figures(), MatchesOverviewModel::of(self::figures()), null);
        $html = self::render($menu);

        self::assertStringNotContainsString('pm-nav__divider', $html, 'No line parts an area\'s rows.');
        self::assertSame([
            MatchesArea::Titles->label()   => ['No Match'],
            MatchesArea::Episodes->label() => ['No Match'],
            MatchesArea::Servers->label()  => ['No Match'],
            MatchesArea::Compare->label()  => [],
        ], self::marked($html));
        self::assertSame(['No Match', 'Moved', 'Missing TMDB', 'Set by You'], array_column($menu->areas[0]['views'], 'label'), 'Moved stays a plain row under No Match.');
        self::assertSame(MatchesTone::Wait, $menu->areas[0]['views'][1]['tone'], 'Moved keeps its teal count while it holds titles.');
        self::assertDoesNotMatchRegularExpression('~\n\.pm-nav__divider \{|\n\.pm-switcher__divider \{~', (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/provider-match.css'), 'The divider and its space are gone from the stylesheet.');
    }

    public function testTheTabsBelow960PixelsMarkTheNoMatchPageAndDrawNoDivider(): void
    {
        foreach ([[ReviewMatchesQuery::NOT_FOUND, ''], [ReviewMatchesQuery::ORDERS, EpisodeOrderGroup::Switch->value], [ReviewMatchesQuery::WRONG, EpisodeOrderGroup::Switch->value]] as [$view, $group]) {
            $menu = MatchesMenu::of(self::figures(), MatchesOverviewModel::of(self::figures()), new ReviewMatchesQuery($view, group: $group, providers: ['themoviedb']));
            $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/review-matches-tabs.php', ['menu' => $menu]);

            self::assertStringNotContainsString('pm-switcher__divider', $html, $view);
            self::assertSame(1, substr_count($html, Icon::MatchesToDecide->classes()), $view . ' marks one tab.');
            self::assertMatchesRegularExpression('~<a class="tabs__tab is-active"[^>]*>\s*<i class="' . preg_quote(Icon::MatchesToDecide->classes(), '~') . ' pm-nav__icon" aria-hidden="true"></i>No Match <span~', $html, $view . ' marks its No Match tab.');
        }
    }

    private static function figures(): MatchesFigures
    {
        return new MatchesFigures(
            toDecide: 2,
            notFound: ['TMDB' => 1],
            moved: 1,
            missing: [['service' => 'themoviedb', 'label' => 'TMDB', 'count' => 40, 'needed' => 30, 'unneeded' => [], 'fetchFailed' => 0]],
            orderGroups: [EpisodeOrderGroup::Switch->value => 4, EpisodeOrderGroup::Needs->value => 5, EpisodeOrderGroup::NoEpisodeNumber->value => 1, EpisodeOrderGroup::Fits->value => 90],
            serverGroups: [EpisodeOrderGroup::Switch->value => 2, EpisodeOrderGroup::Needs->value => 3],
            wrongFiles: 7,
        );
    }

    /**
     * The names of the rows of each area that carry the icon before their name.
     *
     * @return array<string, list<string>>
     */
    private static function marked(string $html): array
    {
        preg_match_all('~<div class="pm-nav__group">(.*?)</div>\s*(?=<div class="pm-nav__group">|<a class="pm-nav__hidden)~s', $html, $groups);
        $marked = [];
        foreach ($groups[1] as $group) {
            preg_match('~<div class="pm-nav__heading">([^<]*)</div>~', $group, $heading);
            preg_match_all('~<span class="pm-nav__label"><i class="' . preg_quote(Icon::MatchesToDecide->classes(), '~') . ' pm-nav__icon" aria-hidden="true"></i>([^<]*)</span>~', $group, $found);
            $marked[html_entity_decode($heading[1] ?? '')] = $found[1];
        }

        return $marked;
    }

    private static function render(MatchesMenu $menu): string
    {
        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/review-matches-menu.php', ['menu' => $menu]);
    }
}
