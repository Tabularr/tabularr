<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Web\Config\AppDestination;

/**
 * The Matches list down the left side of every Metadata Matches page, in the sidebar the settings
 * pages use: Overview first, then each area's name over its views, each view with its count, and
 * Hidden as a link at the end, each view named by the term {@see MatchesViewName} defines. Below
 * 960 pixels the same list is drawn as two rows of tabs above the page, the areas with what waits
 * in each, then the current area's views.
 *
 * Each area lists first the views that wait for a person, which `waits` marks, and then the lists,
 * every row at the same spacing under the area's heading, so every area reads the same: what needs
 * the person first, then the lists, all of them part of the area. In Title Matching, No Match and
 * Moved wait, and the lists are each provider's Missing and Matched views and Set by You. A view
 * waits by what it is, not by what it holds, so its place stays while it holds nothing. A view built
 * with a tone other than quiet waits unless it says otherwise, so a waiting view added to an area
 * takes its place among the first rows by itself. No Match, the page to start with in each of the
 * three steps, is marked by `start`, which the list draws as the icon of the Needs a Match band.
 *
 * A view's count is colored by its tone while it holds something: the accent for what waits for
 * the person, on No Match of each area alike. A Missing view's count
 * takes the accent while Match Titles by Name is off and titles of a kind that needs its provider
 * lack a match, because no search fills No Match then, but it stays a list below the divider.
 * Compare Providers comes last, and its views count the side of it on screen, or the side it
 * opens on, and stay quiet, because nothing in it waits for the person, so it has no divider. A
 * group of Episode Matching that is listed only while it holds a series is left out while it
 * holds none, unless it is on screen.
 */
final readonly class MatchesMenu
{
    /** The list and its tabs drawn again, which the list fetches after a decision or a scan. */
    public const string REFRESH_PATH = '/partials/metadata-matches/menu';

    /**
     * @param list<array{area: MatchesArea, url: string, waiting: int, tone: MatchesTone, opens: array{0: string, 1: string}|array{}, views: list<array{label: string, count: int, tone: MatchesTone, url: string, current: bool, view: string, group: string, has: string, waits: bool, start: bool}>}> $areas
     */
    private function __construct(
        public array $areas,
        public int $hidden,
        public bool $overview,
        public bool $hiddenCurrent,
    ) {}

    /**
     * The list with the page on screen marked: the overview when the query is null, else the
     * query's view, and its group under Episode Matching.
     */
    public static function of(MatchesFigures $figures, MatchesOverviewModel $overview, ?ReviewMatchesQuery $query): self
    {
        $here = static fn(string $view, string $group = ''): bool => $query !== null && $query->view === $view && ($group === '' || $query->group === $group);
        $titles = [
            self::view(MatchesViewName::label(ReviewMatchesQuery::NOT_FOUND), $figures->noMatch(), MatchesTone::Wait, ReviewMatchesQuery::NOT_FOUND, $here(ReviewMatchesQuery::NOT_FOUND), start: true),
            self::view(MatchesViewName::label(ReviewMatchesQuery::MOVED), $figures->moved, MatchesTone::Wait, ReviewMatchesQuery::MOVED, $here(ReviewMatchesQuery::MOVED)),
        ];
        foreach ($figures->missing as $missing) {
            $view = ReviewMatchesQuery::MISSING_PREFIX . $missing['service'];
            $titles[] = self::view(MatchesViewName::label($view, provider: $missing['label']), $missing['count'], !$figures->matchingOn && $missing['needed'] > 0 ? MatchesTone::Wait : MatchesTone::Quiet, $view, $here($view), waits: false);
        }
        foreach ($figures->matched as $matched) {
            $view = ReviewMatchesQuery::MATCHED_PREFIX . $matched['service'];
            $titles[] = self::view(MatchesViewName::label($view, provider: $matched['label']), $matched['count'], MatchesTone::Quiet, $view, $here($view));
        }
        $titles[] = self::view(MatchesViewName::label(ReviewMatchesQuery::YOURS), $figures->yours, MatchesTone::Quiet, ReviewMatchesQuery::YOURS, $here(ReviewMatchesQuery::YOURS));
        // Each No Match page opens on Wrong Order, unless only No Perfect Match holds a series.
        $half = static fn(int $switch, int $needs): string => ($switch === 0 && $needs > 0 ? EpisodeOrderGroup::Needs : EpisodeOrderGroup::Switch)->value;
        $onHalf = static fn(string $view): bool => $query !== null && $query->view === $view && EpisodeOrderGroup::tryFrom($query->group)?->offersWays() === true;
        $episodes = [];
        foreach (EpisodeOrderGroup::cases() as $group) {
            if ($group === EpisodeOrderGroup::Switch) {
                $episodes[] = self::view(MatchesViewName::NO_MATCH, $figures->episodeNoMatch(), MatchesTone::Wait, ReviewMatchesQuery::ORDERS, $onHalf(ReviewMatchesQuery::ORDERS), $half($figures->group(EpisodeOrderGroup::Switch), $figures->group(EpisodeOrderGroup::Needs)), start: true);
            }
            if ($group->offersWays()) {
                continue;
            }
            $count = $figures->group($group);
            $current = $here(ReviewMatchesQuery::ORDERS, $group->value);
            if ($group->whileFilled() && $count === 0 && !$current) {
                continue;
            }
            $tone = $group === EpisodeOrderGroup::NoEpisodeNumber ? MatchesTone::Wait : MatchesTone::Quiet;
            $episodes[] = self::view($group->label(), $count, $tone, ReviewMatchesQuery::ORDERS, $current, $group->value);
        }
        $servers = [
            self::view(MatchesViewName::NO_MATCH, $figures->serverNoMatch(), MatchesTone::Wait, ReviewMatchesQuery::WRONG, $here(ReviewMatchesQuery::WRONG), $half($figures->serverGroup(EpisodeOrderGroup::Switch), $figures->serverGroup(EpisodeOrderGroup::Needs)), start: true),
        ];
        $areas = [];
        foreach ([[MatchesArea::Titles, $titles], [MatchesArea::Episodes, $episodes], [MatchesArea::Servers, $servers]] as [$area, $views]) {
            $step = $overview->step($area);
            $areas[] = ['area' => $area, 'url' => $area->path(), 'waiting' => $step->waiting(), 'tone' => $step->tone(), 'opens' => $step->opens, 'views' => self::waitingFirst($views)];
        }
        $side = $query?->isCompare() === true ? $query->side : CompareSide::FIRST;
        $compare = [];
        foreach ([ReviewMatchesQuery::COMPARE_TITLES, ReviewMatchesQuery::COMPARE_RECORDS, ReviewMatchesQuery::COMPARE_SEASONS] as $view) {
            $compare[] = self::view(MatchesViewName::label($view, side: $side), $figures->compare?->count($side, $view) ?? 0, MatchesTone::Quiet, $view, $here($view), '', $side);
        }
        $areas[] = ['area' => MatchesArea::Compare, 'url' => MatchesArea::Compare->path(), 'waiting' => 0, 'tone' => MatchesTone::Quiet, 'opens' => $figures->compare?->opens(CompareSide::FIRST) ?? [], 'views' => $compare];

        return new self($areas, $figures->hidden, $query === null, $query?->isHidden() ?? false);
    }

    /**
     * A Suggested sentence as HTML, followed by a button that opens the view it names, such as
     * "Open Title: No Match", on the overview and in an area's heading alike, so a person need not work
     * out where the sentence means. The button names the view, because the line also shows on the
     * area's other views, and a count there would otherwise read as the count of the view on
     * screen. The sentence is escaped text, and a sentence that names no view the list holds has
     * no button.
     *
     * @param array{0: string, 1: string}|array{} $opens The view and group the sentence counts.
     */
    public function suggestionHtml(string $sentence, array $opens): string
    {
        $html = '<span class="pm-suggestion__text">' . ViewEscape::escape($sentence) . '</span>';
        foreach ($this->areas as $area) {
            foreach ($area['views'] as $view) {
                if ($opens !== [] && [$view['view'], $view['group']] === $opens) {
                    $name = $area['area']->shortName() . ': ' . $view['label'];

                    return $html . '<a class="btn btn--sm pm-suggestion__go" href="' . ViewEscape::escape($view['url']) . '"'
                        . ' data-tooltip="' . ViewEscape::escape('Opens the ' . $name . ' view of the Metadata Matches page') . '">'
                        . 'Open ' . ViewEscape::escape($name) . '</a>';
                }
            }
        }

        return $html;
    }

    /** The overview's address, the first item of the list. */
    public function overviewUrl(): string
    {
        return AppLink::url(AppDestination::ReviewMatches);
    }

    /** The address of Hidden, the link at the end of the list. */
    public function hiddenUrl(): string
    {
        return self::viewUrl(ReviewMatchesQuery::HIDDEN);
    }

    /**
     * The address that draws the list again with the same page marked, for the counts that follow
     * a decision or a scan.
     */
    public function refreshUrl(): string
    {
        $query = [];
        foreach ($this->areas as $area) {
            foreach ($area['views'] as $view) {
                if ($view['current']) {
                    $query = array_filter(['view' => $view['view'], 'group' => $view['group'], 'has' => $view['has']], static fn(string $value): bool => $value !== '');
                }
            }
        }
        if ($this->hiddenCurrent) {
            $query = ['view' => ReviewMatchesQuery::HIDDEN];
        }

        return self::REFRESH_PATH . ($query === [] ? '' : '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));
    }

    /** The area on screen, or null on the overview. */
    public function currentArea(): ?MatchesArea
    {
        foreach ($this->areas as $area) {
            foreach ($area['views'] as $view) {
                if ($view['current']) {
                    return $area['area'];
                }
            }
        }

        return $this->hiddenCurrent ? MatchesArea::Titles : null;
    }

    /**
     * The address of a view, in its area, with its group under Episode Matching and its side under Compare
     * Providers when that is not the side Compare Providers opens on.
     */
    public static function viewUrl(string $view, string $group = '', string $has = ''): string
    {
        return MatchesArea::ofView($view)->path() . '?' . http_build_query(array_filter(['view' => $view, 'group' => $group, 'has' => $has], static fn(string $value): bool => $value !== ''), '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * The view and group an area's bare address opens: the view that lists what its Suggested box
     * names, which is its first view that waits in the order the overview suggests them, or its
     * first view while nothing waits.
     *
     * @return array{0: string, 1: string}
     */
    public function firstWaiting(MatchesArea $area): array
    {
        foreach ($this->areas as $entry) {
            if ($entry['area'] !== $area || $entry['views'] === []) {
                continue;
            }
            if ($entry['opens'] !== []) {
                return $entry['opens'];
            }

            return [$entry['views'][0]['view'], $entry['views'][0]['group']];
        }

        return [ReviewMatchesQuery::NOT_FOUND, ''];
    }

    /**
     * An area's views with those that wait for a person first, each part in the order it was built,
     * so the divider the list draws after the last of them parts the area in two.
     *
     * @param list<array{label: string, count: int, tone: MatchesTone, url: string, current: bool, view: string, group: string, has: string, waits: bool, start: bool}> $views
     * @return list<array{label: string, count: int, tone: MatchesTone, url: string, current: bool, view: string, group: string, has: string, waits: bool, start: bool}>
     */
    private static function waitingFirst(array $views): array
    {
        return [
            ...array_values(array_filter($views, static fn(array $view): bool => $view['waits'])),
            ...array_values(array_filter($views, static fn(array $view): bool => !$view['waits'])),
        ];
    }

    /**
     * One view of the list. `$tone` is the color its count takes while it holds something,
     * `$waits` says whether it is a view that waits for a person, among the area's first rows,
     * which a tone other than quiet means unless it is given, and `$start` marks the page to start
     * with in the area.
     *
     * @return array{label: string, count: int, tone: MatchesTone, url: string, current: bool, view: string, group: string, has: string, waits: bool, start: bool}
     */
    private static function view(string $label, int $count, MatchesTone $tone, string $view, bool $current, string $group = '', ?CompareSide $side = null, ?bool $waits = null, bool $start = false): array
    {
        $has = $side === null || $side === CompareSide::FIRST ? '' : $side->value;

        return ['label' => $label, 'count' => $count, 'tone' => $count > 0 ? $tone : MatchesTone::Quiet, 'url' => self::viewUrl($view, $group, $has), 'current' => $current, 'view' => $view, 'group' => $group, 'has' => $has, 'waits' => $waits ?? $tone->waits(), 'start' => $start];
    }
}
