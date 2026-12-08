<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;

/**
 * The sentence the toast of a finished Set Episode Order in Media Servers adds, which names the views of
 * Episode Matching the series it set are listed under now, because a card leaves a view it no
 * longer belongs to and a person looks for it under its new view. A series Tabularr set an order of
 * in Plex is listed under Set in Plex too, beside its own view.
 */
final class EpisodeOrderListedNow
{
    /**
     * @param array<int, EpisodeOrderGroup|null> $groups The view of each series, null for none.
     * @param list<int> $setInPlex The series listed under Set in Plex.
     * @return string '' when no series is listed anywhere.
     */
    public static function sentence(array $groups, array $setInPlex): string
    {
        /** @var array<string, int> $counts How many series each list of views holds, by the list's words. */
        $counts = [];
        foreach ($groups as $titleId => $group) {
            $views = $group === null ? [] : [$group->label()];
            if (in_array($titleId, $setInPlex, true)) {
                $views[] = EpisodeOrderGroup::Changed->label();
            }
            if ($views !== []) {
                $words = ListWords::joined($views);
                $counts[$words] = ($counts[$words] ?? 0) + 1;
            }
        }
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
}
