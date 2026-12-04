<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * Marks the header id of a metadata provider a person marked a title as not on.
 *
 * With no provider row, the band's TMDB or TVDB id is the one the media manager holds, which
 * the person refused, so a plain chip would read as a match. The chip keeps the id and its link,
 * names the manager that holds it, and loses the provider's dot. An id no media manager names has
 * no source to name, so it is left out.
 */
final class DeclinedIdLinks
{
    /**
     * @param list<array{key: string, label: string, id: string, url: string, in_links_chip: bool, logo: string, found_by: string, provider_enabled: bool}> $links
     * @param array<string, string> $declined The label of each declined provider, keyed by its id scheme, such as `tmdb` => `TMDB`.
     * @param string $managerLabel The media manager's name, such as Sonarr, or '' with none.
     * @param array<string, string> $managerIds The media manager's ids, keyed by scheme.
     * @return list<array{key: string, label: string, id: string, url: string, in_links_chip: bool, logo: string, found_by: string, provider_enabled: bool, named_by: string, declined_label: string}>
     */
    public static function mark(array $links, array $declined, string $managerLabel, array $managerIds): array
    {
        $out = [];
        foreach ($links as $link) {
            $provider = $declined[$link['key']] ?? null;
            if ($provider === null) {
                $out[] = $link + ['named_by' => '', 'declined_label' => ''];
                continue;
            }
            if ($managerLabel === '' || ($managerIds[$link['key']] ?? '') !== $link['id']) {
                continue;
            }
            $out[] = ['provider_enabled' => false, 'named_by' => $managerLabel, 'declined_label' => $provider] + $link;
        }

        return $out;
    }
}
