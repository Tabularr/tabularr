<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;

/**
 * The sentences the toast of a finished Set Episode Order in Media Servers adds, which name the pages
 * of Episode Matching and Media Server Matching the series it set are listed under now, because a
 * card stays where it is until the page is loaded again, and a person then looks for it on its new
 * page. Each page is named as the Matches menu names it with its area, such as "Episode: Matched",
 * and a half of a No Match page is named after the page in brackets, such as "Media Server: No Match
 * (Wrong Order)", because the menu has no row for a half. A series Tabularr set an order of on a
 * media server is listed under Episode: Set in Media Servers too, beside its own page, and a series
 * neither half of Media Server: No Match lists is said to be off that page, because the run was meant
 * to take it off.
 */
final class EpisodeOrderListedNow
{
    /**
     * @param array<int, EpisodeOrderGroup|null> $groups The view of Episode Matching of each series, null for none.
     * @param list<int> $setInPlex The series listed under Episode: Set in Media Servers.
     * @param array<int, EpisodeOrderGroup|null>|null $serverHalves The half of Media Server: No Match of each
     *        series, null for none, or null in place of the map when the halves could not be read, and then
     *        Media Server Matching is not named.
     * @return string '' when no series is listed anywhere and nothing is said of Media Server Matching.
     */
    public static function sentence(array $groups, array $setInPlex, ?array $serverHalves = null): string
    {
        /** @var array<string, int> $counts How many series each list of views holds, by the list's words. */
        $counts = [];
        $offServerPage = 0;
        foreach ($groups as $titleId => $group) {
            $views = $group === null ? [] : [MatchesViewName::group($group)];
            if (in_array($titleId, $setInPlex, true)) {
                $views[] = MatchesViewName::group(EpisodeOrderGroup::Changed);
            }
            $half = $serverHalves === null ? null : $serverHalves[$titleId] ?? null;
            if ($half !== null) {
                $views[] = MatchesViewName::half(MatchesArea::Servers, $half);
            } elseif ($serverHalves !== null) {
                $offServerPage++;
            }
            if ($views !== []) {
                $words = ListWords::joined($views);
                $counts[$words] = ($counts[$words] ?? 0) + 1;
            }
        }

        $listed = self::listedSentence($counts);

        return trim($listed . ' ' . self::offServerPageSentence($offServerPage, count($groups), $listed !== ''));
    }

    /**
     * The sentence that names the views the series are listed under, '' when none is.
     *
     * @param array<string, int> $counts How many series each list of views holds, by the list's words.
     */
    private static function listedSentence(array $counts): string
    {
        if ($counts === []) {
            return '';
        }
        arsort($counts);
        if (count($counts) === 1) {
            return (array_sum($counts) === 1 ? 'It is' : 'They are') . ' listed under ' . array_key_first($counts) . ' now.';
        }
        $parts = [];
        foreach ($counts as $words => $count) {
            $parts[] = $parts === []
                ? CountFormatter::withNoun($count, 'series is', 'series are') . ' listed under ' . $words . ' now'
                : CountFormatter::format($count) . ' under ' . $words;
        }

        $last = array_pop($parts);

        return implode(', ', $parts) . ', and ' . $last . '.';
    }

    /**
     * The sentence that says how many of the series neither half of Media Server: No Match lists, ''
     * when none, which speaks of "them" only after a sentence that named the series' views.
     */
    private static function offServerPageSentence(int $off, int $total, bool $afterListed): string
    {
        $page = ' listed under ' . MatchesViewName::noMatch(MatchesArea::Servers) . '.';

        return match (true) {
            $off === 0                     => '',
            $total === 1                   => 'It is not' . $page,
            $off === $total && !$afterListed => 'They are not' . $page,
            $off === $total                => ($total === 2 ? 'Neither' : 'None') . ' of them is' . $page,
            default                        => CountFormatter::withNoun($off, 'of them is not', 'of them are not') . $page,
        };
    }
}
